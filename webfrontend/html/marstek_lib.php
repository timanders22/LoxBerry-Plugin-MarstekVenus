<?php
require_once __DIR__ . '/sprachausgabe.php';     // Stamm, fuer die Vorgaben der Sprachansagen schon beim ersten Lesen der Konfiguration
require_once __DIR__ . '/meldung.php';     // Statusmeldungen an SignalBot (seit 1.1.41)
require_once __DIR__ . '/sicherung.php';         // 1.1.35: gemeinsames Sicherungsmodul (Abschrift von Werkzeuge/gemeinsam/sicherung.php)
require_once __DIR__ . '/schaubild.php';
require_once __DIR__ . '/haus_bereiche.php';     // gemeinsame Bereiche unter haus/ (seit 1.1.41, Regeln/07)
/**
 * Marstek Venus E - gemeinsame Bibliothek
 *
 * Steuert MARSTEK Venus E Batteriespeicher (Gen 3.0, 5,12 kWh - und baugleiche
 * Geraete der Venus-E-Serie wie der Venus E Mini, 2 kWh) ueber die lokale
 * UDP-JSON-API (Standard-Port 30000) und liefert Spot-Stunden-Rankings
 * (aWATTar) fuer preisgesteuertes Laden/Entladen.
 *
 * Funktionen: Mehrgeraete-Betrieb (bis 4 Speicher), Status mit Cache,
 * Firmware-/Antwortzeit-Erfassung, SOC-Tagesverlauf (History), Passiv-Sollwert
 * mit Watchdog, Auto-Fallback (Rueckgabe an Auto-Modus, wenn laenger kein
 * Sollwert kam), MQTT-Publish ueber das LoxBerry MQTT Gateway, Herzschlag des
 * Minutentakts, Geraetesuche im Netz, Trockenlauf, Tagesbilanz, Summe ueber
 * alle Speicher.
 *
 * Keine persoenlichen Daten im Code - alles kommt aus der Plugin-Konfiguration
 * ($LBHOMEDIR/config/plugins/<plugin>/marstek.json).
 * Kompatibel mit PHP 7.4 und PHP 8.x (LoxBerry 3.x/4.x).
 */

error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);
date_default_timezone_set('Europe/Berlin');

$GLOBALS['marstek_last_ms'] = 0; // Antwortzeit des letzten RPC in Millisekunden
$GLOBALS['marstek_last_verworfen'] = 0; // Antworten des letzten RPC, deren id nicht passte (Diagnose 30.10.2026)

/* Ab wann gilt der Minutentakt als stehengeblieben?
 *
 * EINE Zahl fuer alle. Bis 1.1.4 standen drei nebeneinander: 180 s im Feld
 * ZAEHLER (Loxone bekam -1), 180 s im Reiter Test (Kreuz) und 300 s im
 * Healthcheck. Zwischen drei und fuenf Minuten sagten Loxone und die
 * Selbstpruefung "Takt steht", waehrend der Healthcheck gruen blieb.
 * 180 s ist der Wert, mit dem auch der empfohlene Baustein #40 arbeitet.
 */
/* Nachzug Anbieterregel (1.1.28, 29.10.2026): das gemeinsame Stueck der Anbieterregel fuer haus/speicher
 * (Regeln/07 Nr. 15), byteweise gleich mit der Stammfassung Werkzeuge/gemeinsam/haus_anbieter.php (wie Zendure
 * SolarFlow 0.9.38) - nur reine Funktionen hanb_*(), kein Netz, keine Datei; antwortet bei direktem Aufruf mit 403. */
require_once __DIR__ . '/haus_anbieter.php';
require_once __DIR__ . '/gesund.php';

if (!defined('MARSTEK_TAKT_SCHRANKE')) {
    define('MARSTEK_TAKT_SCHRANKE', 180);
}

/**
 * Wie alt die letzte ECHTE Messung eines Speichers werden darf, bevor er als
 * nicht erreichbar gilt (Sekunden).
 *
 * BERICHTIGT 08.09.2026 - bis 1.1.10 nahm der Healthcheck dafuer
 * MARSTEK_TAKT_SCHRANKE. Das sind aber zwei verschiedene Fragen an derselben
 * Zahl: "laeuft der Minutentakt?" (Herzschlag, 180 s - drei ausgelassene
 * Minuten heissen, der Cron ist tot) und "hat das Geraet geantwortet?".
 * Fuer die zweite ist 180 s zu eng: der Venus E schweigt bis zu 60 s am
 * Stueck, und ein Durchgang kommt jede Minute - drei ungluecklich fallende
 * Durchgaenge reichen. Am 08.09.2026 beobachtet: der Healthcheck meldete
 * "Kein Speicher antwortet (seit 228 s)", waehrend das Geraet unmittelbar
 * danach 6 von 6 Abfragen in 100 ms beantwortete.
 *
 * 300 s kosten keine Empfindlichkeit. Ueber eine halbe Stunde im Sekundentakt
 * gemessen: das Alter der letzten Messung lag im Mittel bei 16 s, zu 90 %
 * unter 30 s, im Hoechstfall bei 117 s - nie ueber 120 s. Ein wirklich
 * stummes Geraet faellt weiterhin nach fuenf Minuten auf.
 */
if (!defined('MARSTEK_MESS_SCHRANKE')) {
    define('MARSTEK_MESS_SCHRANKE', 300);
}

/** Ab wann ein Speicher als stumm gilt - fuer Healthcheck, Reiter Test und Ausfallmeldung. */
function marstek_mess_frist(array $cfg) {
    return max(MARSTEK_MESS_SCHRANKE, 3 * max(60, (int) $cfg['cache_sec']));
}

/**
 * Ab wie vielen Vollzyklen der Wirkungsgrad ueberhaupt einer ist.
 *
 * Zehn ist keine gemessene Grenze, sondern eine bewusst gesetzte: bei zehn
 * Zyklen ist rund das Zehnfache der Kapazitaet durch den Speicher gelaufen,
 * und was gerade darin steht, verzerrt den Quotienten nicht mehr wesentlich.
 * Wer sie aendert, aendert sie hier - EINE Quelle.
 */
if (!defined('MARSTEK_EFF_ZYKLEN')) {
    define('MARSTEK_EFF_ZYKLEN', 10);
}

/**
 * Wie lange ein gescheiterter Sollwert nachgeholt werden darf (Sekunden).
 *
 * Gemessen am 06.09.2026: der Venus E antwortet in unregelmaessigen Abstaenden
 * 20 bis 60 s lang NIEMANDEM - 6,6 % der Zeit ueber zehn Nachtstunden, 17,5 %
 * in einer Stichprobe am Mittag. Von 23 Sollwerten scheiterten 11. Ein
 * Schweigefenster ist nach spaetestens 60 s vorbei, ein Durchgang kommt jede
 * Minute: fuenf Minuten sind reichlich Zeit fuer einen zweiten Versuch und
 * kurz genug, dass kein alter Wunsch aus einer anderen Lage nachwirkt.
 */
if (!defined('MARSTEK_SET_NACHHOLEN_S')) {
    define('MARSTEK_SET_NACHHOLEN_S', 300);
}

/* M7 (Durchgang 30.09.2026): 5 ms Pause je Datagramm an das MQTT-Gateway.
 * Der UDP-Eingang des Gateways verwirft unter Last, und fwrite() meldet auch
 * fuer ein verworfenes Datagramm Erfolg (Regeln/07). Bis 1.1.17 gingen bis zu
 * 25 Datagramme im selben Augenblick hinaus (gemessen: Median-Abstand
 * 0,00 ms bei 84 Datagrammen). Bauform BatterieBMS 0.9.21 (bm_mqtt_senden). */
if (!defined('MARSTEK_MQTT_PAUSE_US')) {
    define('MARSTEK_MQTT_PAUSE_US', 5000);
}

/* a1 / X-7 (Verbesserungsbau 30.09.2026): Befehlsbremse je Geraet, Bauform
 * EVCC 0.9.34. Derselbe Sollwert geht innerhalb von MARSTEK_BREMSE_GLEICH_S
 * nicht erneut hinaus; ein anderer hoechstens alle MARSTEK_BREMSE_ABSTAND_S,
 * wenn die Einstellung bremse_abstand_ein an ist (ab Werk aus, Nr. 14).
 * Siehe marstek_gebremst(). */
if (!defined('MARSTEK_BREMSE_GLEICH_S')) {
    define('MARSTEK_BREMSE_GLEICH_S', 60);
}
if (!defined('MARSTEK_BREMSE_ABSTAND_S')) {
    define('MARSTEK_BREMSE_ABSTAND_S', 10);
}
if (!defined('MARSTEK_BREMSE_TOLERANZ_S')) {
    define('MARSTEK_BREMSE_TOLERANZ_S', 2);
}

/* BERICHTIGT 08.09.2026: die drei Konstanten oben standen bis 1.1.10 INNERHALB
 * der Wache von MARSTEK_TAKT_SCHRANKE. Wer die Taktschranke vorher definierte,
 * bekam die anderen beiden gar nicht - gemessen: "MARSTEK_EFF_ZYKLEN NICHT
 * DEFINIERT", und der naechste Zaehlerabruf waere daran gestorben. Getroffen
 * hat es nie jemanden, weil niemand sie vorher definiert; die Wache war
 * trotzdem wirkungslos. Jede Konstante traegt ihre eigene. */


/* Den LoxBerry-Wurzelordner ohne festen Systempfad bestimmen.
 *
 * Vom eigenen Ablageort aufwaerts, bis ein Verzeichnis gefunden ist, das
 * config/plugins, data/plugins UND config/system/general.json traegt. Findet
 * sich keines, kommt ein Leerstring zurueck, und der Aufrufer muss das
 * abfangen.
 *
 * BERICHTIGT 25.09.2026: bis 1.1.15 genuegten config/plugins und webfrontend -
 * genau diese Ordner hinterlaesst ein Pruefstand auf einem Arbeitsrechner
 * (Regeln/06, Raumklima-Vorfall). In WSL gemessen (Pruefung-MarstekVenus-
 * 1.1.16, Faelle H1 und H2): ein ausgepacktes Archiv unter einem solchen
 * fremden Baum nahm den Baum als Wurzel, und cron.php schrieb dort hinein.
 * Ein LoxBerry hat general.json immer, ein Pruefstandsrest nie.
 *
 * Der Name traegt kein Plugin-Kuerzel und ist deshalb abgesichert: zwei
 * Bibliotheken landen nie im selben Prozess, aber die Pruefung kostet nichts.
 */
if (!function_exists('lb_wurzel_ermitteln')) {
    function lb_wurzel_ermitteln()
    {
        $d = __DIR__;
        for ($i = 0; $i < 8; $i++) {
            if (is_dir($d . '/config/plugins') && is_dir($d . '/data/plugins')
                && is_file($d . '/config/system/general.json')) {
                return $d;
            }
            $eltern = dirname($d);
            if ($eltern === $d) { break; }
            $d = $eltern;
        }
        return '';
    }
}

/* Die Wurzel in der Reihenfolge der Hausregel: erst die Umgebung, dann die
 * Suche - und danach nichts mehr. Ein gesetztes LBHOMEDIR gilt mit
 * config/plugins UND data/plugins darunter; general.json wird dort nicht
 * verlangt, damit die Attrappen der Pruefwerkzeuge (Werkzeuge/lb) tragen.
 * Rueckgabe '' heisst "keine Wurzel". Bauart awm_lbhome() (AWM-Abfuhr 1.4.13). */
function marstek_lbhome()
{
    $h = getenv('LBHOMEDIR');
    if ($h && is_dir($h . '/config/plugins') && is_dir($h . '/data/plugins')) {
        return rtrim($h, '/');
    }
    return lb_wurzel_ermitteln();
}

/* Fuer cron.php: ohne Wurzel (oder aus einem ausgepackten Archiv) nichts tun,
 * eine Meldung auf stderr, Rueckgabewert 1. Steht dort VOR der Sperre, denn
 * schon die legt eine Datei an. Bauart awm_keine_wurzel_abbruch(). */
function marstek_keine_wurzel_abbruch($programm)
{
    $p = marstek_paths();
    if ($p['lbhome'] !== '') { return; }
    if ($p['archiv'] !== '') {
        fwrite(STDERR, $programm . ': Diese Datei liegt nicht in der Installation unter '
            . $p['archiv'] . "\n"
            . '(ausgepacktes Archiv oder Pruefordner). Damit nichts in die Anlage kommt,' . "\n"
            . 'wurde kein Speicher angesprochen, nichts gesendet und nichts geschrieben.' . "\n"
            . 'Abhilfe: das Programm aus ' . $p['archiv'] . '/bin/plugins/<ordner>' . "\n"
            . 'aufrufen oder LBHOMEDIR und LBPPLUGINDIR ausdruecklich setzen.' . "\n");
        exit(1);
    }
    fwrite(STDERR, $programm . ': Es wurde kein LoxBerry-Wurzelverzeichnis gefunden.' . "\n"
        . '$LBHOMEDIR ist nicht gesetzt, und oberhalb von ' . __DIR__ . ' traegt kein' . "\n"
        . 'Verzeichnis config/plugins, data/plugins und config/system/general.json.' . "\n"
        . 'Es wurde kein Speicher angesprochen, nichts gesendet und nichts geschrieben.' . "\n");
    exit(1);
}

/**
 * Die Pfade - der Anlage, oder im Archivmodus die Ersatzpfade.
 *
 * Die Pfade DER ANLAGE gelten nur, wenn diese Bibliothek dort installiert
 * liegt (<Wurzel>/webfrontend/html/plugins/<ordner>, physisch verglichen)
 * oder der Aufrufer Wurzel UND Ordner ausdruecklich nennt ($LBHOMEDIR und
 * $LBPPLUGINDIR - so arbeiten die Pruefwerkzeuge mit ihrer Attrappe). Sonst
 * ist das ein ausgepacktes Archiv oder ein Pruefordner, und es gelten die
 * Ersatzpfade unter dem Temp-Ordner, unter einem EIGENEN Namen.
 *
 * BERICHTIGT 25.09.2026. Bis 1.1.15 genuegte LBHOMEDIR allein (am Geraet steht
 * es in /etc/environment), und der Ordner fiel auf 'marstekvenus'. In WSL
 * gemessen (Pruefung-MarstekVenus-1.1.16): ein ausgepacktes Archiv holte mit
 * cron.php den offenen Sollwert der Anlage nach und schickte ihn an den
 * Speicher (Fall B1), schrieb ihren Herzschlag (B2, B3), schaltete ueber den
 * Endpunkt mit dem Token der Anlage (B4), zeigte deren Token in der Oberflaeche
 * (B5), und ohne jede Wurzel lag der Ersatz-Zwischenspeicher unter
 * sys_get_temp_dir()/marstekvenus - dem Zwischenspeicher DER ANLAGE (B10).
 * Bauart awm_paths() (AWM-Abfuhr 1.4.13).
 *
 * Gemerkt je Umgebung: marstek_tmpdir() und die Merker fragen je Aufruf.
 */
function marstek_paths() {
    static $merk = array();
    $schluessel = (string) getenv('LBHOMEDIR') . '|' . (string) getenv('LBPPLUGINDIR')
                . '|' . sys_get_temp_dir();
    if (isset($merk[$schluessel])) {
        return $merk[$schluessel];
    }
    $home = marstek_lbhome();
    $ordner = basename(__DIR__);        // installiert: .../html/plugins/<ordner>
    /* LBPPLUGINDIR ist die Auskunft von LoxBerry SELBST und hat Vorrang; die
     * Namen, die nachweislich kein Pluginordner sind, gelten auch dort nicht.
     * Der feste Name greift nur, wo der abgeleitete kein Pluginordner sein
     * KANN - aus dem ausgepackten Archiv heisst er 'html'. */
    $nie = array('', '.', '/', 'html', 'htmlauth', 'bin', 'plugins', 'webfrontend');
    $lbp = basename(rtrim((string) getenv('LBPPLUGINDIR'), '/'));
    $lbp_gilt = !in_array($lbp, $nie, true);
    if ($lbp_gilt) {
        $ordner = $lbp;
    } elseif (in_array($ordner, $nie, true)) {
        $ordner = 'marstekvenus';
    }
    $gefunden = $home;
    if ($home !== '') {
        $soll = @realpath($home . '/webfrontend/html/plugins/' . basename(__DIR__));
        $ist = @realpath(__DIR__);
        $installiert = ($soll !== false && $ist !== false && $soll === $ist);
        $ausdruecklich = $lbp_gilt && $home === rtrim((string) getenv('LBHOMEDIR'), '/');
        if (!$installiert && !$ausdruecklich) { $home = ''; }
    }
    if ($home !== '') {
        $merk[$schluessel] = array(
            'config' => $home . '/config/plugins/' . $ordner . '/marstek.json',
            'backup' => $home . '/config/plugins/' . $ordner . '.backup.json',
            'log' => $home . '/log/plugins/' . $ordner . '/marstek.log',
            // Der Verlauf liegt NEBEN dem Ordner, nicht darin.
            // plugininstall.pl ruft bei JEDEM Update purge_installation, und
            // das entfernt data/plugins/<ordner>/ vollstaendig - ohne
            // Bedingung. Der SOC-Verlauf, die Tagesbilanz, der Herzschlag und
            // das Formularmerkmal waeren nach jeder Aktualisierung weg
            // gewesen, und niemand haette den Zusammenhang gesehen. Der Punkt
            // im Namen ist kein Zufall: der Nachbar liegt im selben
            // Verzeichnis, wird aber von einem rm -rf <ordner>/ nicht
            // getroffen. uninstall/uninstall raeumt ihn selbst weg.
            'datadir' => $home . '/data/plugins/' . $ordner . '.verlauf',
            'data_alt' => $home . '/data/plugins/' . $ordner,
            // I2 (Durchgang 30.09.2026): die Marke, die preupgrade.sh als
            // Erstes anlegt und postinstall.sh wieder entfernt.
            'marke' => $home . '/data/plugins/' . $ordner . '.upgrade_laeuft',
            // Gruppe 22 (1.1.27, V5/E-E12): diese Installation ist oder war Anbieter von haus/speicher.
            'haus_frueher' => $home . '/data/plugins/' . $ordner . '.haus_frueher',
            'tmp' => '/tmp/marstekvenus',
            'lbhome' => $home,
            'plugin' => $ordner,
            'archiv' => '',
        );
        return $merk[$schluessel];
    }
    /* Keine Wurzel (Entwicklung, Pruefstand, fremder Baum) oder Archivmodus:
     * nie ein Pfad der Anlage, nie einer ab der Laufwerkswurzel und nie der
     * Zwischenspeicher /tmp/marstekvenus der Anlage. cron.php steigt in beiden
     * Faellen vorher aus (marstek_keine_wurzel_abbruch()); MQTT und Meldungen
     * verlangen eine Wurzel. */
    // Aufbau wie installiert (Konfiguration, Protokoll und Verlauf getrennt,
    // Verlauf auf .verlauf), damit die Selbstpruefung hier dasselbe misst.
    $tmp = rtrim(sys_get_temp_dir(), '/') . '/marstekvenus-archiv';
    $merk[$schluessel] = array(
        'config' => $tmp . '/config/marstek.json',
        'backup' => $tmp . '/config.backup.json',
        'log' => $tmp . '/log/marstek.log',
        'datadir' => $tmp . '/data.verlauf',
        'data_alt' => '',
        'marke' => '',
        'haus_frueher' => '',
        'tmp' => $tmp,
        'lbhome' => '',
        'plugin' => $ordner,
        // Die gefundene Wurzel, wenn diese Datei NICHT darin installiert
        // liegt (Archivmodus) - fuer die Meldung; sonst leer.
        'archiv' => $gefunden,
    );
    return $merk[$schluessel];
}

/* ---------------- Konfiguration ---------------- */

/**
 * Die Vorgabewerte stehen an GENAU EINER Stelle.
 *
 * Bis 1.0.16 standen sie zweimal - hier und wortgleich in index.php. Beide
 * Listen stimmten ueberein, aber beim naechsten neuen Schluessel haette
 * jemand nur eine nachgezogen, und dann stuende auf jeder bestehenden Anlage
 * in der Oberflaeche ein anderer Wert als im Cron.
 *
 * Zu den Vorgaben der neuen Schalter (1.1.0):
 *   melden_ein, schutz_ein, verteilen_ein stehen auf 0 - eine neue Funktion
 *   ist ab Werk aus, sonst aendert ein Update das Verhalten einer laufenden
 *   Anlage ungefragt.
 *   steuerung_ein steht dagegen auf 1: eine 0 wuerde nach dem Update JEDE
 *   bestehende Anlage stilllegen. Ein Vorgabewert, der bedient, ist der
 *   Fehler - hier bedient die 1 nicht, sie laesst nur alles beim Alten.
 */
function marstek_vorgaben() {
    return marstek_ansage_vorgaben() + array(
        'devices'        => array(),
        'schaubild'      => schaubild_vorgaben(),
        'cache_sec'      => 40,
        'vat'            => 1.19,
        'aufschlag_ct'   => 0,      // ct/kWh netto auf den Boersenpreis (Netzentgelte, Abgaben, Anbieter)
        'awattar'        => 'de',   // de oder at
        'mqtt_enabled'   => 0,
        'mqtt_topic'     => 'marstek',
        'befehle_mqtt_ein' => 0,    // Gruppe 1 (1.1.25): Befehle ueber MQTT annehmen (Befehlsbruecke), ab Werk aus
        // Gruppe 22 (1.1.27, Entwurf 2.9): Lesezweig des Endpunkts (Neuinstallation 0, Update 1 ueber
        // marstek_uebergang() und postupgrade.sh), Haus-Themen nach Regeln/07 Nr. 15 - alle ab Werk aus.
        'endpunkt_ein'      => 0,   // HTTP-Lesezweig status/energy/summe/ranks/verlauf (Sollwert ?p= mit Token bleibt)
        'haus_preis_ein'    => 0,   // V1: Strompreis vom Spotpreis-Plugin (haus/strompreis), sonst eigener Abruf
        'haus_urlaub_ein'   => 0,   // V2: Urlaubsregel aus dem Kalender (haus/kalender)
        'urlaub_soc_min'    => 20,  // V2: Urlaubsfenster unten (%)
        'urlaub_soc_max'    => 80,  // V2: Urlaubsfenster oben (%)
        'pv_haus_ein'       => 0,   // 1.1.39 E1: Netzladen der aWATTar-Kopplung aussetzen, wenn haus/pv genug erwartet
        'pv_schwelle_kwh'   => 10,  // 1.1.39 E1: Schwelle Ertrag des kommenden Tages (kWh)
        'fahrzeug_sperre_ein' => 0, // 1.1.39 E2: nicht entladen, solange ein E-Auto laedt (haus/fahrzeug)
        'fahrzeug_namen'    => '',  // 1.1.39 E2: Fahrzeugnamen wie unter haus/fahrzeug/<name>/, kommagetrennt, hoechstens 4
        'haus_abwesend_ein' => 0,   // 1.1.39 E3: lange Abwesenheit (haus/anwesenheit/jemand = 0) wie Urlaub behandeln
        'abwesend_stunden'  => 24,  // 1.1.39 E3: Mindestdauer der Abwesenheit (Stunden)
        'haus_speicher_ein' => 0,   // V5: Speicherstand an andere Plugins geben (haus/speicher), nur mit MQTT
        'fallback_min'   => 30,     // Standard 30 min; 0 = Auto-Fallback aus
        'aktionstoken'   => '',     // schuetzt ?p= und ?mode= (unangemeldeter Endpunkt)
        'melden_ein'     => 0,      // Benachrichtigungszentrum des LoxBerry
        'melden_ab'      => 3,      // erst beim n-ten Fehlschlag in Folge melden
        'steuerung_ein'  => 1,      // Hauptschalter: 0 nimmt jeden Schaltbefehl an und sendet ihn nicht
        'schutz_ein'     => 0,      // Schutzschwellen unten beachten
        'temp_min'       => 0,      // unterhalb dieser Temperatur nicht laden
        'temp_max'       => 45,     // ab dieser Temperatur weder laden noch entladen
        'soc_min'        => 5,      // bis zu diesem Ladezustand nicht entladen
        'soc_max'        => 98,     // ab diesem Ladezustand nicht laden
        'verlauf_tage'   => 8,      // Aufbewahrung des SOC-Verlaufs
        'verteilen_ein'  => 0,      // &dev=alle verteilt einen Sollwert auf alle Speicher
        'bremse_abstand_ein' => 0,  // Nr. 14: 10-s-Mindestabstand fuer einen anderen Sollwert (429)
        // Energie-1 C1, Entscheidung Nr. 25: die Schreiber-Wache meldet ab Werk
        // (aendert am Haus nichts), sperrt ab Werk nicht.
        'wache_ein'         => 1,   // mehrere Schreiber im Fenster melden (Protokoll, Reiter Test)
        'wache_fenster_min' => 15,  // Fenster in Minuten (1..120)
        'wache_lb_melden'   => 0,   // neue Runde zusaetzlich als LoxBerry-Meldung
        'wache_sperren_ein' => 0,   // fremde Schreiber mit 409 abweisen
        'wache_erlaubt'     => '',  // erlaubte Schreiber: kennung, adresse oder kennung@adresse
    );
}

/**
 * Welche Schluessel dieser Datei sind Geheimnisse?
 *
 * Nur sie entscheiden darueber, ob eine Datei "Inhalt" hat und ob die
 * Zweitschrift nachgezogen werden darf. Alles andere laesst sich in der
 * Oberflaeche noch einmal eintragen; das Aktionstoken nicht - es steht in
 * JEDER Loxone-Adresse dieses Plugins, und es gibt keinen Weg, es
 * zurueckzurechnen.
 *
 * Als LISTE, obwohl heute genau ein Eintrag darin steht: bei AudiConnect
 * 0.9.18 (gemessen 18.09.2026) fuehrt die Linie drei Geheimnisse, und die
 * Luecke wird je Geheimnis einzeln bestimmt - sonst rettet eine aeltere
 * Zweitschrift das Aktionstoken nicht mehr, weil ein anderes Feld fehlt.
 * Wer hier einen zweiten Schluessel eintraegt, bekommt dieselbe Behandlung
 * ohne weitere Aenderung.
 */
function marstek_geheimnisse() {
    return array('aktionstoken');
}

/**
 * Traegt diese Datei ueberhaupt etwas?
 *
 * Nicht "ist sie leer?", sondern "laesst sie sich als JSON-Objekt mit
 * mindestens einem Schluessel lesen?". Der Unterschied ist gemessen
 * (18.09.2026, WSL, Pruefung-MarstekVenus-1.1.14/Messungen): eine
 * ABGESCHNITTENE marstek.json - nicht leer, nicht "{}", aber fuer
 * json_decode() unbrauchbar - ging bis 1.1.14 an der Selbstheilung vorbei.
 *
 * Rueckgabe: die gelesenen Daten oder null, wenn die Datei nichts traegt.
 * Bauart: sp_inhalt_oder_null() aus Sprachsteuerung 0.11.7.
 */
function marstek_inhalt_oder_null($pfad) {
    if (!is_file($pfad)) { return null; }
    $roh = trim((string) @file_get_contents($pfad));
    if ($roh === '') { return null; }
    $d = json_decode($roh, true);
    if (!is_array($d) || $d === array()) { return null; }
    return $d;
}

/**
 * Traegt diese Konfiguration das, was nur sie tragen kann?
 *
 * Eine Konfiguration OHNE Aktionstoken gibt es auf keinem Weg der
 * Oberflaeche: index.php fuellt es beim ersten Seitenaufbau. Steht dort
 * keines, ist die Datei nicht aus einem gespeicherten Stand hervorgegangen -
 * dann wird aus der Zweitschrift geheilt, statt ein NEUES Token zu wuerfeln
 * und damit jede Loxone-Adresse auf HTTP 403 laufen zu lassen.
 */
function marstek_config_hat_inhalt($c) {
    if (!is_array($c) || $c === array()) { return false; }
    foreach (marstek_geheimnisse() as $feld) {
        if (trim((string) (isset($c[$feld]) ? $c[$feld] : '')) !== '') {
            return true;
        }
    }
    return false;
}

/**
 * Der zuerst gesehene Zustand ueberlebt die Selbstheilung.
 *
 * Ein geheilter Schaden ist kein Nicht-Schaden: die Zweitschrift kann aelter
 * sein als das, was verlorenging, und die Ursache (volles Dateisystem,
 * Stromausfall beim Schreiben) besteht fort. Bis 1.1.14 heilte
 * marstek_config() beim Seitenaufbau (index.php:412), und der Reiter Test
 * las danach eine heile Datei und meldete "in Ordnung" - der Bediener
 * erfuhr nie, dass etwas war. Regeln/05, Abschnitt "Eine Zeile, die den
 * Zustand der Konfiguration meldet, merkt ihn sich".
 */
function marstek_zustand_merken($z) {
    if (!isset($GLOBALS['marstek_zustand_erst'])) {
        $GLOBALS['marstek_zustand_erst'] = $z;
    }
    return $z;
}

/** Zustand der Konfigurationsdatei - fuer die Selbstpruefung im Reiter Test.
 *  Jeder Zustand, den der Code erzeugen kann, braucht seinen Satz:
 *  ok | leer | zweitschrift | kaputt | fehlt
 *
 *  BERICHTIGT 18.09.2026: diese Funktion traf bis 1.1.14 dieselbe
 *  Entscheidung wie marstek_config() ein zweites Mal, und zwar wortgleich
 *  ($roh === '' || $roh === '{}'). Zwei Stellen, die dasselbe entscheiden,
 *  sind eine zu viel; beide fragen jetzt marstek_inhalt_oder_null() und
 *  marstek_config_hat_inhalt(). */
function marstek_config_zustand() {
    if (isset($GLOBALS['marstek_zustand_erst'])) {
        return (string) $GLOBALS['marstek_zustand_erst'];
    }
    $p = marstek_paths();
    $zweit = marstek_config_hat_inhalt(marstek_inhalt_oder_null($p['backup']));
    if (!is_file($p['config'])) {
        return $zweit ? 'zweitschrift' : 'fehlt';
    }
    $roh = trim((string) @file_get_contents($p['config']));
    $d = marstek_inhalt_oder_null($p['config']);
    if ($d === null) {
        // Leer oder "{}" ist etwas anderes als abgeschnitten: das eine ist
        // eine noch nicht eingerichtete Anlage, das andere ein Schaden.
        if ($roh === '' || $roh === '{}' || $roh === '[]') {
            return $zweit ? 'zweitschrift' : 'leer';
        }
        // Beschaedigt bleibt beschaedigt, auch wenn eine Zweitschrift
        // danebenliegt: gemeldet wird, was gemessen ist, nicht was gleich
        // geschehen wird. Sobald marstek_config() geheilt hat, sagt der
        // Merker oben 'zweitschrift'.
        return 'kaputt';
    }
    if (!marstek_config_hat_inhalt($d)) {
        return $zweit ? 'zweitschrift' : 'leer';
    }
    return 'ok';
}

/**
 * Die Konfiguration lesen.
 *
 * $erzeugen = false schaltet die Selbstheilung ab. Der unangemeldete
 * Endpunkt ruft die Funktion SO.
 *
 * BERICHTIGT 04.09.2026. Bis 1.1.4 hatte diese Funktion keinen Schalter, und
 * marstek.php rief sie zweimal VOR der Tokenpruefung. Gemessen an 1.1.4, ein
 * einziger Aufruf ohne jedes Token:
 *
 *     Lage    marstek.json = "{}", marstekvenus.backup.json liegt daneben
 *     Aufruf  GET /plugins/marstekvenus/marstek.php?status      HTTP 200
 *     danach  marstek.json = {"devices":[...],"aktionstoken":"...",...}
 *
 *     Gegenprobe ohne Zweitschrift: marstek.json bleibt "{}"
 *
 * Jedes Geraet im Heimnetz konnte damit einen Schreibvorgang auf der
 * Speicherkarte ausloesen und eine bewusst geleerte Konfiguration samt
 * Aktionstoken zurueckholen. Die Selbstheilung ist richtig - sie gehoert
 * hinter die Anmeldung, nicht davor.
 */
function marstek_config($erzeugen = true) {
    // Der Schalter allein genuegt nicht: marstek_status(), marstek_dev() und
    // marstek_devices() rufen marstek_config() selbst, und der Endpunkt ruft
    // sie. Deshalb ein Merker fuer den ganzen Prozess, den marstek.php einmal
    // setzt - so gilt "nichts anlegen" auf JEDEM Weg und nicht nur dort, wo
    // jemand daran gedacht hat.
    if (!empty($GLOBALS['marstek_nur_lesen'])) {
        $erzeugen = false;
    }
    $p = marstek_paths();
    /* Selbstheilung: eine Konfiguration ohne INHALT aus der Zweitschrift
     * wiederherstellen.
     *
     * BERICHTIGT 18.09.2026. Bis 1.1.14 fragte diese Zeile nach der FORM:
     *     if ($erzeugen && ($roh === '' || $roh === '{}') && is_file($p['backup']))
     * Der Kommentar sagte "nach INHALT", der Code tat es nicht. Gemessen in
     * WSL (Pruefung-MarstekVenus-1.1.14, Fall A "ui_kaputt"): eine
     * ABGESCHNITTENE marstek.json - weder leer noch "{}" - ging daran vorbei,
     * json_decode() gab null, marstek_config() lieferte die blanken Vorgaben,
     * index.php wuerfelte ein NEUES Aktionstoken und marstek_cfg_schreiben()
     * kopierte es ueber die Zweitschrift. Wortlaut der Messung:
     *     M1 Konfiguration traegt altes Token: NEIN (erwartet JA)
     *     M2 Zweitschrift traegt altes Token:  NEIN (erwartet JA)
     * Danach beantwortet der Endpunkt jeden Sollwert aus Loxone mit HTTP 403,
     * und ein virtueller Ausgang wertet die Antwort nicht aus.
     *
     * "Inhalt" heisst: lesbares JSON-Objekt UND mindestens ein Geheimnis aus
     * marstek_geheimnisse(). Geheilt wird nur aus einer Zweitschrift, die
     * selbst Inhalt traegt - ein Stand ohne Inhalt darf keinen anderen
     * ersetzen, in keine der beiden Richtungen. Was vorher in der Datei
     * stand, wird nicht weggeworfen, sondern liegt als <datei>.kaputt daneben
     * (0600 - es steht ein Aktionstoken darin).
     * Bauart: sp_config() aus Sprachsteuerung 0.11.7.
     */
    $roh = is_file($p['config']) ? trim((string) @file_get_contents($p['config'])) : '';
    if ($erzeugen && !marstek_config_hat_inhalt(marstek_inhalt_oder_null($p['config']))
            && marstek_config_hat_inhalt(marstek_inhalt_oder_null($p['backup']))) {
        if (!is_dir(dirname($p['config']))) { @mkdir(dirname($p['config']), 0775, true); }
        // Nur ein Stand, der ueberhaupt etwas enthaelt, wird beiseitegelegt -
        // eine leere oder "{}"-Datei ist nichts, was jemand retten wollte.
        $rest = preg_replace('/\s+/', '', $roh);
        $beiseite = ($rest !== '' && $rest !== '{}' && $rest !== '[]');
        if ($beiseite) {
            // C12 (Durchgang 30.09.2026): Rechte VOR dem Inhalt und atomar.
            // Bis 1.1.17 copy() und danach chmod() - dazwischen lag die Datei
            // mit dem Aktionstoken mit den Rechten der umask.
            marstek_kopie_atomar($p['config'], $p['config'] . '.kaputt', 0600);
        }
        if (marstek_kopie_atomar($p['backup'], $p['config'], 0600)) {
            marstek_zustand_merken('zweitschrift');
            $wohin = $beiseite
                   ? ' (der vorherige Inhalt liegt unter ' . $p['config'] . '.kaputt)' : '';
            marstek_log('Die Konfiguration trug kein Aktionstoken und wurde aus der '
                . 'Zweitschrift wiederhergestellt: ' . $p['backup'] . $wohin . '.');
            // Dauerhaft festhalten: eine verlorene Konfiguration ist genau die Art
            // Vorfall, die am naechsten Morgen noch erklaerbar sein muss.
            marstek_ereignis('Die Konfiguration trug kein Aktionstoken und ist aus der '
                . 'Zweitschrift wiederhergestellt worden.' . $wohin);
        } else {
            // Fail closed und sagen, warum: wenn hier nicht geschrieben werden
            // kann, darf erst recht kein neues Token entstehen.
            marstek_zustand_merken('kaputt');
            marstek_log_if_changed('heilung',
                'Die Konfiguration traegt kein Aktionstoken und liess sich NICHT aus der '
                . 'Zweitschrift wiederherstellen: ' . $p['config']
                . ' - bis dahin bleibt das Aktionstoken nur in ' . $p['backup'] . '.',
                'heilung:nein');
        }
        $roh = is_file($p['config']) ? trim((string) @file_get_contents($p['config'])) : '';
    }
    $cfg = $roh !== '' ? json_decode($roh, true) : array();
    if (!is_array($cfg)) { $cfg = array(); }
    // Gruppe 22 (1.1.27, E-E10): Bestandsdatei ohne endpunkt_ein -> 1 (vor den Vorgaben, sonst gaelte 0).
    $cfg = marstek_uebergang($cfg);
    $cfg += marstek_vorgaben();
    // Migration: alte Ein-Geraete-Konfiguration (ip/port/pmax_* auf oberster Ebene)
    if (empty($cfg['devices']) && !empty($cfg['ip'])) {
        $cfg['devices'] = array(array(
            'name' => 'Venus E',
            'ip' => (string) $cfg['ip'],
            'port' => isset($cfg['port']) ? (int) $cfg['port'] : 30000,
            'pmax_charge' => isset($cfg['pmax_charge']) ? (int) $cfg['pmax_charge'] : 2500,
            'pmax_discharge' => isset($cfg['pmax_discharge']) ? (int) $cfg['pmax_discharge'] : 2500,
            'modbus' => 1,
        ));
        // BERICHTIGT 04.09.2026: die alten Schluessel werden nach der
        // Migration ENTFERNT. Bis 1.1.4 blieben sie auf oberster Ebene
        // stehen, wurden beim naechsten Speichern mitgeschrieben und
        // wanderten in die Sicherungsdatei. Gemessen: die eigene Einfuhr
        // wies die eigene, Minuten alte Ausfuhr ab -
        //     "Abgelehnt: die Datei enthaelt unbekannte Schluessel
        //      (ip, port, pmax_charge, pmax_discharge)".
        // Betroffen war jede Anlage aus der Ein-Geraete-Zeit.
        foreach (array('ip', 'port', 'pmax_charge', 'pmax_discharge') as $veraltet) {
            unset($cfg[$veraltet]);
        }
    }
    return $cfg;
}

/** Rueckt ein Geraet auf eine andere Nummer oder bekommt eine Nummer ein anderes Geraet, zieht das unter der Nummer Gemerkte mit.
 *  $vor, $nach: Nummer => Anschrift, $dateien: Pfade mit %d. */
function marstek_merker_umziehen(array $vor, array $nach, array $dateien)
{
    $inhalt = array();
    $weg = array_diff_assoc($vor, $nach);
    $dazu = array_diff_assoc($nach, $vor);
    foreach ($weg + $dazu as $n => $a) {
        foreach ($dateien as $f) {
            if (isset($weg[$n])) { $inhalt[$a][$f] = meld_merker_lesen(sprintf($f, $n)); }
            meld_merker_schreiben(sprintf($f, $n), '');
        }
    }
    foreach ($dazu as $n => $a) {
        foreach (isset($inhalt[$a]) ? $inhalt[$a] : array() as $f => $text) {
            if ($text !== '') { meld_merker_schreiben(sprintf($f, $n), $text, 0600); }
        }
    }
}

/** Konfiguration schreiben - mit Zweitschrift daneben. Rueckgabe true/false. */
function marstek_cfg_schreiben(array $cfg) {
    $p = marstek_paths();
    // is_dir vor mkdir: ein mkdir auf ein vorhandenes Verzeichnis scheitert
    // mit "File exists". Das @ unterdrueckt nur die AUSGABE, nicht den Fehler -
    // in einem Prueflauf mit eigenem Fehler-Aufnehmer steht er dann da und
    // sieht aus wie ein Befund.
    if (!is_dir(dirname($p['config']))) { @mkdir(dirname($p['config']), 0775, true); }
    $json = json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    // json_encode liefert bei ungueltigem UTF-8 false, und file_put_contents
    // schriebe dann eine Datei mit NULL Bytes - und meldete das als Erfolg.
    // 0600: in der Datei stehen das Aktionstoken und die Geraeteadressen.
    // BERICHTIGT 04.09.2026 - bis 1.1.4 schrieb marstek_write_atomic() sie mit
    // 0644, waehrend die Zweitschrift (unten), die Update-Sicherung
    // (preupgrade.sh) und die Wiederherstellung alle 0600 trugen. Die Kopie
    // war strenger als das Original.
    /* Ein UNLESBARER Stand wird nicht stillschweigend ueberschrieben.
     *
     * NEU 18.09.2026. Gemessen (Faelle D "ui_ohne_zweitschrift" und E
     * "ui_zweitschrift_ohne_tok"): liegt keine Zweitschrift MIT Inhalt daneben,
     * gibt es nichts zu heilen - und bis 1.1.14 hat der naechste Schreibvorgang
     * die abgeschnittene Datei restlos ueberschrieben. Damit war auch das alte
     * Aktionstoken fort, das ein Mensch aus den Bruchstuecken noch haette
     * ablesen und in die Oberflaeche zurueckschreiben koennen.
     *
     * Gefragt wird nach LESBARKEIT, nicht nach Inhalt: eine Datei, die sich
     * lesen laesst und nur kein Token traegt (frische Anlage), ist nicht
     * beschaedigt und wird nicht beiseitegelegt - sonst entstuende bei jedem
     * Schreibvorgang eine neue .kaputt-Datei ohne Anlass.
     */
    $alt = is_file($p['config']) ? trim((string) @file_get_contents($p['config'])) : '';
    $rest = preg_replace('/\s+/', '', $alt);
    if ($rest !== '' && $rest !== '{}' && $rest !== '[]'
            && marstek_inhalt_oder_null($p['config']) === null) {
        marstek_kopie_atomar($p['config'], $p['config'] . '.kaputt', 0600);   // C12
        marstek_zustand_merken('kaputt');
        marstek_log_if_changed('kaputt_beiseite',
            'Der bisherige Inhalt der Konfiguration war nicht lesbar und liegt jetzt unter '
            . $p['config'] . '.kaputt - dort steht moeglicherweise das alte Aktionstoken.',
            'beiseite:' . strlen($alt));
    }
    $bisher = marstek_config(false);
    $eben_ein = !empty($cfg['wache_lb_melden']) && empty($bisher['wache_lb_melden']);
    if (!marstek_write_atomic($p['config'], $json, 0600)) {
        return false;
    }
    $liste = function ($c) { return array_map(function ($g) { return trim((string) $g['ip']); }, marstek_geraete_nummern(isset($c['devices']) ? $c['devices'] : array())); };
    marstek_merker_umziehen($liste($bisher), $liste($cfg), array(marstek_datadir() . '/ausfall_gemeldet_dev%d', marstek_tmpdir() . '/ausfall_dev%d.json',
        marstek_datadir() . '/wache_runde_dev%d', marstek_tmpdir() . '/schreiber_dev%d.json'));
    meld_umziehen($liste($bisher), $liste($cfg), marstek_ansage_k());
    if ($eben_ein) { foreach (marstek_devices() as $nr => $g) { meld_merker_schreiben(marstek_wache_runde_datei($nr), '|', 0600); } }     // '|': eingeschaltet, noch niemand genannt
    // Sicherung ausserhalb des Plugin-Ordners - aber nur, wenn der neue Stand
    // traegt, was dort schon steht. Gespeichert wird immer; nur der einzige
    // Rueckweg wird nicht zerstoert.
    marstek_zweitschrift_ziehen($p['config'], $p['backup'], $cfg,
                                marstek_geheimnisse(), 0600);
    return true;
}

/**
 * Was die Zweitschrift traegt und der neue Stand nicht.
 *
 * Leere Rueckgabe heisst: die Zweitschrift darf erneuert werden. Gefragt wird
 * JE GEHEIMNIS einzeln (AudiConnect 0.9.18, gemessen 18.09.2026): fehlt eines,
 * bleibt die Zweitschrift stehen - sonst nimmt ein Stand, der nur ein Feld
 * verloren hat, den ganzen Rueckweg mit.
 *
 * Verglichen wird, ob ein Geheimnis fehlt oder leer ist, nicht ob sich ein
 * beliebiger Wert geaendert hat: eine geleerte Geraeteliste ist ein gewolltes
 * Loeschen und wird nachgezogen.
 */
function marstek_zweitschrift_fehlt($sicherung, array $neu, array $felder) {
    $z = marstek_inhalt_oder_null($sicherung);
    if ($z === null) { return array(); }
    $fehlt = array();
    foreach ($felder as $feld) {
        if (!array_key_exists($feld, $z)) { continue; }
        if (trim((string) $z[$feld]) === '') { continue; }
        if (!array_key_exists($feld, $neu) || trim((string) $neu[$feld]) === '') {
            $fehlt[] = $feld;
        }
    }
    return $fehlt;
}

/**
 * Die Zweitschrift erneuern - oder begruendet nicht.
 *
 * NEU 18.09.2026. Bis 1.1.14 stand hier ein nacktes @copy(), und jeder
 * Schreibvorgang zog die Zweitschrift mit - auch einer, der das Aktionstoken
 * gar nicht mehr hatte. Gemessen (Fall G "takt_leer"): der Minutentakt schrieb
 * ueber marstek_cfg_vervollstaendigen() die blanken Vorgaben in die
 * Konfiguration, und diese Zeile legte sie ueber die Zweitschrift - danach war
 * das Aktionstoken auf BEIDEN Seiten fort.
 * Bauart: sp_zweitschrift_ziehen() aus Sprachsteuerung 0.11.7.
 */
function marstek_zweitschrift_ziehen($quelle, $ziel, array $neu, array $felder, $rechte = null) {
    $fehlt = marstek_zweitschrift_fehlt($ziel, $neu, $felder);
    if ($fehlt) {
        marstek_log('WARNUNG: Die Zweitschrift bleibt unveraendert - der gespeicherte Stand '
            . 'traegt nicht, was dort steht (' . implode(', ', $fehlt) . '): ' . $ziel);
        return false;
    }
    // C12 (Durchgang 30.09.2026): Rechte vor dem Inhalt und atomar. Bis 1.1.17
    // stand hier copy() und danach chmod(); eine beim Kopieren abgebrochene
    // Zweitschrift galt danach als "ohne Inhalt".
    return marstek_kopie_atomar($quelle, $ziel, $rechte === null ? 0600 : $rechte);
}

/**
 * Darf ueberhaupt ein NEUES Aktionstoken entstehen?
 *
 * Der dritte Weg, gemessen am 18.09.2026 (Fall F "ui_dritter_weg", und bei
 * FerienFeiertage 1.2.13 dieselbe Bauart): ein frisch gewuerfeltes Token ist
 * ein gueltiger Wert und kommt deshalb durch JEDE Zweitschrift-Wache. Wenn die
 * Heilung nicht schreiben konnte - Konfiguration schreibgeschuetzt, Platte
 * voll -, wuerde die Oberflaeche beim naechsten Aufbau ein neues Token
 * wuerfeln, es speichern und damit die Zweitschrift ueberschreiben, in der das
 * richtige noch steht. Deshalb: ein neues Token entsteht nur, wenn KEINE
 * Zweitschrift mit Token danebenliegt.
 *
 * Der Knopf "Neues Aktionstoken erzeugen" ist davon nicht betroffen - er ist
 * eine ausdrueckliche Entscheidung des Bedieners, kein Nebeneffekt.
 */
function marstek_token_darf_entstehen() {
    $p = marstek_paths();
    return !marstek_config_hat_inhalt(marstek_inhalt_oder_null($p['backup']));
}

/**
 * Die Konfiguration wird VERVOLLSTAENDIGT, nicht ergaenzt.
 *
 * Ergaenzen heisst: beim Lesen tritt fuer einen fehlenden Schluessel seine
 * Vorgabe ein. Die Datei bleibt lueckenhaft, und "fehlt" ist von "steht auf
 * dem Vorgabewert" nicht mehr zu unterscheiden.
 *
 * Rueckgabe: die Namen der Schluessel, die gefehlt haben. Ohne diese Liste
 * liesse sich die Zeile im Reiter Test nicht schreiben.
 *
 * array_key_exists statt isset: isset haelt einen leeren Wert fuer nicht
 * vorhanden und wuerde eine bewusst geleerte Angabe jedes Mal zurueckschreiben.
 */
function marstek_cfg_vervollstaendigen() {
    $p = marstek_paths();
    $roh = is_file($p['config']) ? trim((string) @file_get_contents($p['config'])) : '';
    $cfg = $roh !== '' ? json_decode($roh, true) : array();
    if (!is_array($cfg)) {
        return array();   // kaputt - das ist ein Fehler, kein Ergaenzungsfall
    }
    /* NEU 18.09.2026: Solange die Datei kein Geheimnis traegt und eine
     * Zweitschrift MIT Inhalt danebenliegt, ist das Sache der Selbstheilung,
     * nicht des Vervollstaendigens.
     *
     * Diese Funktion liest die Datei ROH, an marstek_config() vorbei - und
     * bin/cron.php:170 ruft sie als ERSTES, vor jedem anderen Zugriff.
     * Gemessen (Fall G "takt_leer", WSL, PHP 8.3.6): bei marstek.json = "{}"
     * schrieb der Minutentakt hier die blanken Vorgaben samt leerem
     * Aktionstoken und zog die Zweitschrift nach -
     *     M1 Konfiguration traegt altes Token: NEIN (erwartet JA)
     *     M2 Zweitschrift traegt altes Token:  NEIN (erwartet JA)
     * und das jede Minute, auf jeder bestehenden Anlage, ohne dass jemand
     * die Oberflaeche geoeffnet haette.
     *
     * Ohne Zweitschrift mit Inhalt bleibt es beim Vervollstaendigen: dann ist
     * nichts zu retten, und eine frisch eingerichtete Anlage soll ihre
     * Schluessel bekommen. */
    if (!marstek_config_hat_inhalt($cfg)
            && marstek_config_hat_inhalt(marstek_inhalt_oder_null($p['backup']))) {
        return array();
    }
    $fehlten = array();
    // Gruppe 22 (1.1.27, E-E10): die Lese-Regel auch hier, sonst schriebe der erste Takt die Vorgabe 0 hinein.
    $cfg = marstek_uebergang($cfg, $fehlten);
    foreach (marstek_vorgaben() as $k => $v) {
        if (!array_key_exists($k, $cfg)) {
            $cfg[$k] = $v;
            $fehlten[] = $k;
        }
    }
    if ($fehlten) {
        // EINMAL schreiben, nicht bei jedem Lauf - sonst ist das Protokoll
        // voll und die Datei aendert sich ohne Anlass.
        marstek_cfg_schreiben($cfg);
        marstek_log('Konfiguration ergaenzt: ' . implode(', ', $fehlten));
    }
    return $fehlten;
}

/* ================= Sichern und Zurueckspielen =======================
 *
 * NEU in 1.1.5. Bis 1.1.4 stand der ganze Weg inline in index.php, und er
 * prueft nur die SCHLUESSEL. Gemessen an 1.1.4 gingen sechs von sechs
 * vergifteten Werten unveraendert in die Konfiguration; zwei davon wirkten:
 *
 *   aktionstoken als Feld   -> (string) array ergibt "Array", und
 *                              ?token=Array durfte schalten (beide
 *                              PHP-Fassungen gemessen). Mit display_errors=1
 *                              ging die Warnung "Array to string conversion"
 *                              VOR http_response_code() hinaus, und die
 *                              Abweisung kam als HTTP 200 an.
 *   mqtt_topic mit Umbruch  -> am UDP-Tor gemessen:
 *                              publish marstek<LF>publish fremd/x 1/soc 0
 *
 * Dass der Weg in index.php lag, hatte eine zweite Folge: die drei
 * Hauswerkzeuge (sicherung_pruefen.py, sicherung_wirkung.py,
 * sicherung_verdrahtung.py) suchen eine benannte Lesefunktion und haben
 * diese Linie deshalb ueberhaupt nicht gemessen - eines meldete "1 in
 * Ordnung" mit leerer Tabelle.
 */

/**
 * Taugt der Wert ueberhaupt fuer diese Datei?
 *
 * Erste von zwei Stufen: hier geht es nur um die Gestalt - kein Objekt,
 * kein Wahrheitswert, kein Steuerzeichen, nicht endlos lang. Ob der Wert
 * fuer SEINE Einstellung zulaessig ist, entscheidet marstek_wert_pruefen().
 */
function marstek_wert_taugt($v)
{
    if (is_object($v) || is_bool($v) || is_null($v)) {
        return false;
    }
    if (is_array($v)) {
        return true;   // nur 'devices' darf eine Liste sein - siehe unten
    }
    $s = (string) $v;
    if (strlen($s) > 4096) {
        return false;
    }
    return preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $s) !== 1;
}

/** Eine Zahl in Grenzen? */
function marstek_wert_zahl($v, $min, $max)
{
    if (is_array($v) || is_bool($v) || is_null($v)) { return false; }
    if (!is_numeric($v)) { return false; }
    $z = (float) $v;
    return $z >= $min && $z <= $max;
}

/**
 * Eine GANZE Zahl in Grenzen? NEU 30.09.2026 (O2/O4 des Durchgangs).
 *
 * Bis 1.1.17 machte das Formular aus "2500.9" still 2500 und aus "abc" die
 * Untergrenze, waehrend die Sicherung 2500.9 annahm. Jetzt prueft EINE
 * Funktion beide Wege, und was keine ganze Zahl ist, wird abgewiesen.
 */
function marstek_wert_ganz($v, $min, $max)
{
    if (!marstek_wert_zahl($v, $min, $max)) { return false; }
    if (is_int($v)) { return true; }
    if (is_float($v)) { return floor($v) == $v; }
    return preg_match('/^\s*-?\d+\s*$/', (string) $v) === 1;
}

/** Die Schluessel, die ein Geraeteeintrag tragen darf (O3, 30.09.2026). */
function marstek_geraet_schluessel()
{
    return array('name', 'ip', 'port', 'pmax_charge', 'pmax_discharge', 'modbus', 'kwh', 'nr', 'modell');
}

/** Ein Themen-Praefix, wie der Sender es ohne Aenderung uebernimmt (M6). */
function marstek_praefix_gueltig($t)
{
    if (!is_string($t) || strlen($t) > 64) { return false; }
    return preg_match('#^[A-Za-z0-9_\-]+(/[A-Za-z0-9_\-]+)*$#', $t) === 1;
}

/**
 * Alle Maengel einer Geraeteliste - fuer das Formular UND die Sicherung.
 *
 * NEU 30.09.2026 (O2, O3). Bis 1.1.17 prueften Formular und Sicherung
 * verschieden: das Formular nahm Kapazitaet 5000, 70 Zeichen Name und einen
 * Zeilenumbruch im Namen an, die Sicherung wies genau das ab - die eigene
 * Sicherung liess sich danach nicht zurueckspielen. Umgekehrt nahm die
 * Sicherung einen Namen als Liste und fremde Schluessel je Geraet an; unter
 * PHP 8.5 zerlegten danach 13 Warnungen die Seite. Rueckgabe: Liste der
 * Gruende, leer = in Ordnung. Gezaehlt wird mit der Geraetenummer, wo es eine
 * gibt, sonst mit der Stelle in der Liste.
 */
function marstek_geraete_maengel($liste)
{
    if (!is_array($liste)) { return array(marstek_t('PRUEF.KEINE_LISTE')); }
    $m = array();
    if (count($liste) > 4) { $m[] = marstek_t('PRUEF.MEHR_ALS_VIER'); }
    $nummern = array();
    $i = 0;
    foreach ($liste as $g) {
        $i++;
        if (!is_array($g)) { $m[] = sprintf(marstek_t('PRUEF.KEIN_GERAET'), $i); continue; }
        $z = (isset($g['nr']) && marstek_wert_ganz($g['nr'], 1, 4)) ? (int) $g['nr'] : $i;
        $fremd = array_diff(array_map('strval', array_keys($g)), marstek_geraet_schluessel());
        if ($fremd) {
            $m[] = sprintf(marstek_t('PRUEF.GERAET_FREMD'), $z, implode(', ', array_slice($fremd, 0, 4)));
        }
        if (isset($g['name']) && (!is_string($g['name']) || preg_match('/[\x00-\x1F\x7F]/', $g['name'])
                                  || preg_match('/^.{0,64}$/us', $g['name']) !== 1)) {
            $m[] = sprintf(marstek_t('PRUEF.NAME'), $z);
        }
        if (isset($g['ip'])) {
            if (!is_string($g['ip'])) {
                $m[] = sprintf(marstek_t('PRUEF.ADRESSE'), $z, '?');
            } elseif (trim($g['ip']) !== '' && !marstek_ip_gueltig(trim($g['ip']))) {
                $m[] = sprintf(marstek_t('PRUEF.ADRESSE'), $z, substr(preg_replace('/[^\x20-\x7E]/', '?', $g['ip']), 0, 20));
            }
        }
        foreach (array('port' => array(1, 65535), 'pmax_charge' => array(100, 3600),
                       'pmax_discharge' => array(100, 3600), 'modbus' => array(0, 1)) as $k => $gr) {
            if (isset($g[$k]) && !marstek_wert_ganz($g[$k], $gr[0], $gr[1])) {
                $m[] = sprintf(marstek_t('PRUEF.GERAET_BEREICH'), $z, $k, $gr[0], $gr[1]);
            }
        }
        // b1: das Modell ist leer (Erkennung) oder einer der Schluessel der Auswahl.
        if (isset($g['modell']) && (!is_string($g['modell'])
                                    || ($g['modell'] !== '' && !array_key_exists($g['modell'], marstek_modelle())))) {
            $m[] = sprintf(marstek_t('PRUEF.MODELL'), $z);
        }
        if (isset($g['kwh']) && (!marstek_wert_zahl($g['kwh'], 0, 1000)
                                 || preg_match('/^\d{1,4}(\.\d{1,2})?$/', (string) $g['kwh']) !== 1)) {
            $m[] = sprintf(marstek_t('PRUEF.KWH'), $z);
        }
        if (isset($g['nr'])) {
            if (!marstek_wert_ganz($g['nr'], 1, 4)) {
                $m[] = sprintf(marstek_t('PRUEF.NR'), $i);
            } elseif (isset($nummern[(int) $g['nr']])) {
                $m[] = sprintf(marstek_t('PRUEF.NR_DOPPELT'), (int) $g['nr']);
            } else {
                $nummern[(int) $g['nr']] = true;
            }
        }
    }
    return $m;
}

/** Die Pruefungen ueber zwei Werte (O4): Untergrenze unter Obergrenze. */
function marstek_cfg_kreuzmaengel(array $c)
{
    $m = array();
    foreach (array(array('soc_min', 'soc_max', 'PRUEF.SOC_REIHE'),
                   array('temp_min', 'temp_max', 'PRUEF.TEMP_REIHE'),
                   array('urlaub_soc_min', 'urlaub_soc_max', 'PRUEF.URLAUB_REIHE')) as $r) {
        if (isset($c[$r[0]], $c[$r[1]]) && is_numeric($c[$r[0]]) && is_numeric($c[$r[1]])
                && (float) $c[$r[0]] >= (float) $c[$r[1]]) {
            $m[] = sprintf(marstek_t($r[2]), $c[$r[0]], $c[$r[1]]);
        }
    }
    // Energie-1 C1: Sperren ohne einen einzigen erlaubten Schreiber wiese jeden
    // Sollwert ab - auch den des Hausreglers.
    if (isset($c['wache_sperren_ein'], $c['wache_erlaubt']) && is_scalar($c['wache_sperren_ein'])
            && (string) $c['wache_sperren_ein'] === '1' && is_string($c['wache_erlaubt']) && trim($c['wache_erlaubt']) === '') {
        $m[] = marstek_t('PRUEF.WACHE_LEER');
    }
    return $m;
}

/**
 * Ist der Wert fuer DIESE Einstellung zulaessig? Rueckgabe '' oder der Grund.
 *
 * Dieselbe Positivliste fuer Formular UND Sicherung (seit 30.09.2026 wirklich:
 * index.php ruft sie fuer jedes Feld). Das Muster fuer das Aktionstoken
 * bleibt bewusst WEIT: ein zu enges verwirft ein von Hand gesetztes oder aus
 * einer aelteren Fassung uebernommenes Token, und der Schaden ist derselbe
 * wie bei einem verlorenen (VolkswagenID 0.9.11 -> 0.9.12). Die Gruende kommen
 * aus der Sprachdatei (O8) - bis 1.1.17 standen sie hier in Umschrift
 * ("ausserhalb", "unzulaessiger") und auch in der englischen Oberflaeche.
 */
function marstek_wert_pruefen($schluessel, $wert)
{
    $mv_aw = marstek_ansage_wert($schluessel, $wert);     // 1.1.30
    if ($mv_aw !== null) { return $mv_aw ? '' : marstek_t('PRUEF.GESTALT'); }
    if ($schluessel === 'schaubild') { return implode(' ', array_map(function ($x) { return schaubild_t($x, array('t' => 'marstek_t')); }, schaubild_block_pruefen($wert))); }
    if (!marstek_wert_taugt($wert)) {
        return marstek_t('PRUEF.GESTALT');
    }
    // Eine Liste ist NUR bei 'devices' zulaessig. Ohne diese Zeile fiel
    // ein Feld als Aktionstoken durch: (string) array ergibt "Array",
    // und "Array" passt auf das Muster.
    if (is_array($wert) && $schluessel !== 'devices') {
        return marstek_t('PRUEF.LISTE');
    }
    $ganz = array('cache_sec' => array(5, 300), 'fallback_min' => array(0, 1440),
                  'melden_ab' => array(1, 20), 'temp_min' => array(-20, 20),
                  'temp_max' => array(20, 80), 'soc_min' => array(0, 50),
                  'soc_max' => array(50, 100), 'verlauf_tage' => array(1, 365),
                  'mqtt_enabled' => array(0, 1), 'steuerung_ein' => array(0, 1),
                  'verteilen_ein' => array(0, 1), 'melden_ein' => array(0, 1),
                  'schutz_ein' => array(0, 1), 'bremse_abstand_ein' => array(0, 1),
                  'wache_ein' => array(0, 1), 'wache_sperren_ein' => array(0, 1),
                  'wache_lb_melden' => array(0, 1), 'wache_fenster_min' => array(1, 120),
                  'befehle_mqtt_ein' => array(0, 1),
                  // Gruppe 22 (1.1.27, Entwurf 2.9): die sechs neuen Schluessel - Pflicht, sonst ginge eine
                  // Sicherung mit urlaub_soc_max "x" ungeprueft durch.
                  'endpunkt_ein' => array(0, 1), 'haus_preis_ein' => array(0, 1), 'haus_urlaub_ein' => array(0, 1),
                  'urlaub_soc_min' => array(5, 50), 'urlaub_soc_max' => array(50, 100),
                  'pv_haus_ein' => array(0, 1), 'pv_schwelle_kwh' => array(1, 200),   // 1.1.39 E1
                  'fahrzeug_sperre_ein' => array(0, 1),   // 1.1.39 E2
                  'haus_abwesend_ein' => array(0, 1), 'abwesend_stunden' => array(1, 720),   // 1.1.39 E3
                  'haus_speicher_ein' => array(0, 1));
    if (isset($ganz[$schluessel])) {
        $g = $ganz[$schluessel];
        return marstek_wert_ganz($wert, $g[0], $g[1]) ? ''
            : sprintf(marstek_t('PRUEF.GANZZAHL'), $g[0], $g[1]);
    }
    switch ($schluessel) {
        case 'devices':
            return implode('; ', marstek_geraete_maengel($wert));
        case 'aktionstoken':
            return preg_match('/^[A-Za-z0-9_.\-]{0,64}$/', (string) $wert) === 1
                ? '' : marstek_t('PRUEF.TOKEN');
        case 'mqtt_topic':
            // M6 (30.09.2026): dieselbe Form, die der Sender ohne Aenderung
            // nimmt - kein "/" am Anfang oder Ende, keine leere Ebene. Bis
            // 1.1.17 speicherte die Oberflaeche "marstek/", zeigte als Abo
            // "marstek//#" und sendete unter "marstek/".
            return marstek_praefix_gueltig($wert) ? '' : marstek_t('PRUEF.PRAEFIX');
        case 'wache_erlaubt':
            // Energie-1 C1: dieselbe Zerlegung wie der Endpunkt (marstek_wache_liste()).
            if (strlen((string) $wert) > 512) {
                return marstek_t('PRUEF.WACHE_LANG');
            }
            list(, $mv_wf) = marstek_wache_liste((string) $wert);
            return $mv_wf ? sprintf(marstek_t('PRUEF.WACHE_LISTE'), implode(', ', array_slice($mv_wf, 0, 4))) : '';
        case 'fahrzeug_namen':
            // 1.1.39 E2: Bauart Abfahrts-Assistent 1.6.45 - der Grund nennt die Stelle, nie die Eingabe.
            if (!is_string($wert) || strlen($wert) > 200) { return marstek_t('PRUEF.GESTALT'); }
            $mv_fg = '';
            if (marstek_fahrzeug_liste_pruefen($wert, $mv_fg) === null) {
                $mv_ft = explode('|', $mv_fg);
                return sprintf(marstek_t('PRUEF.' . $mv_ft[0]), isset($mv_ft[1]) ? $mv_ft[1] : '');
            }
            return '';
        case 'awattar':
            return in_array((string) $wert, array('de', 'at'), true)
                ? '' : marstek_t('PRUEF.MARKT');
        case 'vat':
            return marstek_wert_zahl($wert, 0.5, 2) ? '' : sprintf(marstek_t('PRUEF.BEREICH'), '0.5', '2');
        case 'aufschlag_ct':
            return marstek_wert_zahl($wert, -50, 100) ? '' : sprintf(marstek_t('PRUEF.BEREICH'), '-50', '100');
    }
    return '';   // ein Schluessel, den die Vorgaben kennen, aber diese Liste nicht
}

/**
 * Eine IPv4-Adresse mit Wertebereich - jede Stelle einzeln.
 * "999.999.999.999" passte bis 1.0.16 durch, weil nur die Form geprueft wurde.
 */
function marstek_ip_gueltig($ip)
{
    $teile = explode('.', (string) $ip);
    if (count($teile) !== 4) { return false; }
    foreach ($teile as $t) {
        if (preg_match('/^\d{1,3}$/', $t) !== 1 || (int) $t > 255) { return false; }
    }
    return true;
}

/**
 * Der Anfang des lesbaren Kopfes (_hinweis), den "Einstellungen sichern" seit 1.1.5 schreibt. Bis 1.1.34 trug
 * die Datei kein Kennzeichen _plugin; an diesem Satz erkennt marstek_sicherung_uebersetzen() eine aeltere
 * Sicherung dieser Linie (gemessen 14.11.2026 an den Sicherungen, die der Knopf von 1.1.5 bis 1.1.34 liefert:
 * 30 von 30 beginnen damit). Den Satz schreibt kein anderes Plugin.
 */
define('MARSTEK_SICHERUNG_MERKMAL', 'Sicherung der Einstellungen des LoxBerry-Plugins Marstek Venus E.');

/**
 * 1.1.35: Die Beschreibung dieser Linie fuer das gemeinsame Sicherungsmodul (webfrontend/html/sicherung.php,
 * Abschrift von Werkzeuge/gemeinsam/sicherung.php; Auftrag des Hausherrn 12.11.2026, Welle 1, Gruppe 2b).
 *
 * Bis 1.1.34 stand hier eine eigene Pruefung (marstek_sicherung_lesen(), marstek_sicherung_pruefen(),
 * marstek_ansage_sicherung_vor()). Gemessen 14.11.2026 an 1.1.34 mit Werkzeuge/sicherung_pruefstand.py: ein
 * unbekannter Schluessel oben oder in einem Block (tts, ansage_regeln, ansage_haken, ein Geraet) wies die ganze
 * Datei ab, und eine Datei mit fremdem oder ohne Kennzeichen wurde angenommen. Seither gilt, was das Modul fuer
 * alle Linien festschreibt: Kennzeichen _plugin; Unbekanntes wird verworfen und mit Namen genannt; ein leerer
 * Wert ueberschreibt keinen bestehenden; eine halb gueltige Datei aendert nichts.
 *
 * Wie bisher in dieser Linie: jeder Wert geht durch marstek_wert_pruefen() (dieselbe Positivliste wie das
 * Formular), die Grenzen ueber zwei Werte durch marstek_cfg_kreuzmaengel(); die Sprechtoken und die beiden
 * Vermerke (ansage_token_herkunft, ansage_aus_datei) stehen nie in der Datei.
 *
 * Was fehlen darf: die Schluessel, die eine Fassung mit Kopf (1.1.5 bis 1.1.34) noch nicht schrieb, behalten den
 * geltenden Wert und werden genannt (Regeln/05, Entscheidung 6; marstek_sicherung_spaet()). Die uebrigen schrieb
 * jede Fassung mit Kopf; fehlen sie, wird die Datei abgewiesen.
 *
 * Die Geraeteliste hat keinen Zuordnungsschluessel: 'nr' darf in einem Eintrag fehlen (dann zaehlt die Stelle,
 * marstek_geraete_maengel()), das Gegenstueck am Ziel ist also nicht sicher bestimmbar; die Leer-Regel greift
 * deshalb in der Liste nicht (Regeln/05 Regel 3, wie die Octopus-Regeln).
 */
function marstek_sicherung_beschreibung()
{
    $tts = array_merge(array_keys(ansage_werk_block()), ansage_geheim());
    $schluessel = array(
        'devices' => sicherung_liste(marstek_geraet_schluessel()),
        'tts' => sicherung_block($tts, array('ziele' => sicherung_liste(array('art', 'wo', 'laut', 'sprache', 'ein'))))
                 + array('fehlt' => 'behalten', 'sichern' => 'ansage_sicherung_bereinigen'),
        'ansage_regeln' => sicherung_block(array_keys(ansage_regeln_vorgaben())) + array('fehlt' => 'behalten'),
        'ansage_haken' => sicherung_block(array('ausfall', 'sollwert')) + array('fehlt' => 'behalten'),
        'meldung'      => meld_sicherung_knoten(marstek_ansage_anlaesse(), marstek_meld_k()),     // 1.1.41
        'schaubild'    => schaubild_sicherung_knoten(array('t' => 'marstek_t')),
    );
    foreach (marstek_sicherung_spaet() as $k) {
        if (!isset($schluessel[$k])) { $schluessel[$k] = array('fehlt' => 'behalten'); }
    }
    $p = marstek_paths();
    return array(
        'kennzeichen' => 'LoxBerry-Plugin-MarstekVenus',
        'hinweis' => MARSTEK_SICHERUNG_MERKMAL . ' Diese Datei enthaelt das Aktionstoken und die Geraeteadressen - '
                   . 'sie ist wie ein Passwort zu behandeln.',
        'home' => (string) $p['lbhome'], 'ordner' => (string) $p['plugin'],
        'plugin_cfg' => dirname(dirname(__DIR__)) . '/plugin.cfg',
        'vorgaben' => marstek_vorgaben(),
        'schluessel' => $schluessel,
        'nie_aus_datei' => array('ansage_token_herkunft', 'ansage_aus_datei'),
        'uebersetzer' => 'marstek_sicherung_uebersetzen',
        'vorbehandeln' => 'marstek_sicherung_vorbehandeln',
        'pruefen' => function ($k, $w) {
            $g = marstek_wert_pruefen($k, $w);
            /* 1.1.41: kein Praefix auf einem gemeinsamen Bereich unter haus/ (Regeln/07) - wie im Formular. */
            if ($g === '' && $k === 'mqtt_topic' && is_string($w) && hb_bereich($w) !== '') {
                $g = sprintf(marstek_t('HAUSBEREICH.SICH_W'), hb_bereich($w));
            }
            return $g === '' ? '' : $k . ': ' . $g;
        },
        'quer' => function ($neu, $r) {
            // Wie bis 1.1.34: erst, wenn jeder Wert fuer sich taugt.
            if ($r['beanstandet']) { return array(); }
            $aus = array();
            foreach (marstek_cfg_kreuzmaengel($neu) as $z) { $aus[] = array('-', $z); }
            return $aus;
        },
        'jetzt' => function () { return marstek_config(); },
        't' => 'marstek_t',
        'e' => 'marstek_e',
    );
}

/**
 * Die Schluessel, die eine Sicherung mit Kopf (1.1.5 bis 1.1.34) noch nicht trug - gemessen 14.11.2026 an den
 * Dateien, die der Knopf jeder dieser Fassungen liefert: bremse_abstand_ein seit 1.1.18, die fuenf wache_* seit
 * 1.1.19, befehle_mqtt_ein seit 1.1.25, endpunkt_ein, haus_preis_ein, haus_urlaub_ein, urlaub_soc_min,
 * urlaub_soc_max und haus_speicher_ein seit 1.1.27, tts, ansage_regeln und ansage_haken seit 1.1.30. Fehlen sie,
 * behalten sie den geltenden Wert - wie bis 1.1.34, als jeder fehlende Schluessel den laufenden Wert behielt.
 */
function marstek_sicherung_spaet()
{
    return array('bremse_abstand_ein', 'wache_ein', 'wache_fenster_min', 'wache_lb_melden', 'wache_sperren_ein',
                 'wache_erlaubt', 'befehle_mqtt_ein', 'endpunkt_ein', 'haus_preis_ein', 'haus_urlaub_ein',
                 'urlaub_soc_min', 'urlaub_soc_max', 'haus_speicher_ein', 'pv_haus_ein', 'pv_schwelle_kwh', 'fahrzeug_sperre_ein', 'fahrzeug_namen', 'haus_abwesend_ein', 'abwesend_stunden', 'tts', 'ansage_regeln', 'ansage_haken', 'schaubild');
}

/**
 * Eine Sicherung ohne Kennzeichen _plugin: eine aeltere dieser Linie (1.1.5 bis 1.1.34) beginnt ihren Kopf
 * _hinweis mit MARSTEK_SICHERUNG_MERKMAL und traegt die Geraeteliste - das schreibt nur der eigene Knopf.
 * Eine Datei ganz ohne Kopf (1.1.4 und frueher) ist von einer fremden nicht sicher zu unterscheiden und wird
 * abgewiesen (Entscheidung des Hausherrn 12.11.2026). Rueckgabe fuer das Modul: die Daten oder null.
 */
function marstek_sicherung_uebersetzen($daten)
{
    $h = (is_array($daten) && isset($daten['_hinweis']) && is_string($daten['_hinweis'])) ? $daten['_hinweis'] : '';
    if (strpos($h, MARSTEK_SICHERUNG_MERKMAL) !== 0 || !array_key_exists('devices', $daten)) {
        return null;
    }
    return $daten;
}

/**
 * Der Block tts vor der Pruefung - was bis 1.1.34 marstek_ansage_sicherung_vor() an der rohen Datei tat, jetzt
 * nach dem Verwerfen unbekannter Unterschluessel (Bauart Beschattung_Fensterbilanz 0.12.32): ein Block mit
 * Sprechtoken oder mit einem unzulaessigen Wert wird unbrauchbar gemacht (die Wertpruefung nennt ihn), sonst
 * vervollstaendigt, und die geltenden Sprechtoken bleiben. Fehlt der Block, behaelt das Modul den geltenden
 * ('fehlt' => 'behalten').
 */
function marstek_sicherung_vorbehandeln($bereit, $jetzt)
{
    if (!array_key_exists('tts', $bereit)) { return $bereit; }
    $j = marstek_ansage_cfg();
    $jt = isset($j['tts']) && is_array($j['tts']) ? $j['tts'] : array();
    $g = '';
    $p = is_array($bereit['tts']) ? ansage_wert_pruefen($bereit['tts'], $g, marstek_ansage_modi()) : null;
    if (!is_array($bereit['tts']) || ansage_sicherung_mangel($bereit['tts']) || $p === null) {
        $bereit['tts'] = 'ABGEWIESEN';
    } else {
        list($tv) = ansage_vervollstaendigen($p, 'aus');
        $bereit['tts'] = ansage_sicherung_tokens_behalten($tv, $jt);
    }
    return $bereit;
}

/**
 * Die Sicherung als Feld: lesbarer Kopf (_hinweis, _plugin, _fassung, _stand; _warnung, wenn das eigene
 * Zurueckspielen die Datei abwiese - nur Namen) und alle Schluessel der Vorgaben aus der geltenden
 * Konfiguration, samt Aktionstoken; ohne Sprechtoken und ohne die beiden Vermerke. Geliefert wird sie auch mit
 * _warnung: sie ist die einzige Kopie des Aktionstokens.
 */
function marstek_sicherung_schreiben()
{
    return sicherung_bauen(marstek_sicherung_beschreibung(), marstek_config());
}

/** X-3: Wuerde die EIGENE Sicherung beim Zurueckspielen abgewiesen? Dieselbe Pruefung wie beim Zurueckspielen
 *  (sicherung_selbstpruefung() des Moduls) ueber das, was "Einstellungen sichern" liefert. Rueckgabe: die Namen
 *  der beanstandeten Schluessel, nie Werte (leer = besteht). */
function marstek_sicherung_eigene_maengel()
{
    $cfg = marstek_config();
    $daten = sicherung_bauen(marstek_sicherung_beschreibung(), $cfg);
    unset($daten['_warnung']);
    return sicherung_selbstpruefung(marstek_sicherung_beschreibung(), $daten, $cfg);
}

/**
 * Die Geraeteliste nach Nummern: array(nr => Eintrag), nur Eintraege mit IP.
 *
 * C13 (Durchgang 30.09.2026): die Nummer ist fest an den Speicher gebunden.
 * Bis 1.1.17 wurde nach der STELLE gezaehlt - eine geleerte Zeile 1 machte
 * aus Speicher 2 den Speicher 1, und ?dev=2, marstek/2/*, der Verlauf und die
 * Tagesbilanz gehoerten danach einem anderen Geraet (gemessen: Oberflaeche
 * Nr. 8, MQTT M4). Seit dem Formular dieser Fassung traegt jeder Eintrag
 * 'nr'. Ein Bestand ohne 'nr' zaehlt wie bisher nach der Stelle; Eintraege
 * ohne Nummer neben solchen mit bekommen die kleinste freie.
 */
function marstek_geraete_nummern($liste)
{
    $mit = array();
    $ohne = array();
    foreach ((array) $liste as $d) {
        if (!is_array($d)) { continue; }
        $ip = (isset($d['ip']) && is_scalar($d['ip'])) ? trim((string) $d['ip']) : '';
        if ($ip === '') { continue; }
        $nr = (isset($d['nr']) && is_scalar($d['nr']) && preg_match('/^[1-9]$/', trim((string) $d['nr'])))
            ? (int) $d['nr'] : 0;
        if ($nr > 0 && !isset($mit[$nr])) {
            $mit[$nr] = $d;
        } else {
            $ohne[] = $d;
        }
    }
    if (!$mit) {
        $aus = array();
        $n = 0;
        foreach ($ohne as $d) { $aus[++$n] = $d; }
        return $aus;
    }
    $n = 1;
    foreach ($ohne as $d) {
        while (isset($mit[$n])) { $n++; }
        $mit[$n] = $d;
    }
    ksort($mit);
    return $mit;
}

/** Geraete-Liste (nur Eintraege mit IP), indiziert mit der festen Geraetenummer. */
function marstek_devices() {
    $cfg = marstek_config();
    $out = array();
    foreach (marstek_geraete_nummern(isset($cfg['devices']) ? $cfg['devices'] : array()) as $n => $d) {
        $name = (isset($d['name']) && is_scalar($d['name'])) ? trim((string) $d['name']) : '';
        $out[$n] = array(
            'name' => $name !== '' ? $name : ('Speicher ' . $n),
            'ip' => trim((string) $d['ip']),
            'port' => max(1, min(65535, (int) (isset($d['port']) && is_scalar($d['port']) ? $d['port'] : 30000))),
            'pmax_charge' => max(100, min(3600, (int) (isset($d['pmax_charge']) && is_scalar($d['pmax_charge']) ? $d['pmax_charge'] : 2500))),
            'pmax_discharge' => max(100, min(3600, (int) (isset($d['pmax_discharge']) && is_scalar($d['pmax_discharge']) ? $d['pmax_discharge'] : 2500))),
            'modbus' => isset($d['modbus']) ? (empty($d['modbus']) ? 0 : 1) : 1, // kWh-Zaehler via Modbus TCP; Standard EIN
            // Kapazitaet in kWh. LEER heisst leer - kein Vorgabewert 5.12:
            // ein gewichteter Gesamt-Ladezustand ohne die echte Kapazitaet
            // waere eine Zahl, die richtig aussieht und es nicht ist.
            'kwh' => isset($d['kwh']) && is_scalar($d['kwh']) && (float) $d['kwh'] > 0 ? round((float) $d['kwh'], 2) : 0.0,
            // b1: das gewaehlte Modell, '' = nicht gewaehlt (Erkennung).
            'modell' => (isset($d['modell']) && is_string($d['modell']) && array_key_exists($d['modell'], marstek_modelle()))
                ? $d['modell'] : '',
        );
    }
    return $out;
}

/** Konfiguration eines Geraets (1-basiert) oder null. */
function marstek_dev($n) {
    $devs = marstek_devices();
    $n = max(1, (int) $n);
    return isset($devs[$n]) ? $devs[$n] : null;
}

/**
 * Zufallstoken fuer die schaltenden Aufrufe (?p=, ?mode=).
 *
 * Der Endpunkt liegt im unangemeldeten Bereich, damit Loxone ihn ohne
 * Zugangsdaten erreicht. Ohne Token koennte jedes Geraet im Netz den
 * Speicher fernsteuern.
 */
function marstek_token_erzeugen($laenge = 24) {
    $zeichen = 'abcdefghijkmnpqrstuvwxyz23456789';
    $t = '';
    for ($i = 0; $i < $laenge; $i++) {
        $t .= $zeichen[random_int(0, strlen($zeichen) - 1)];
    }
    return $t;
}

/**
 * Merkmal gegen fremde Absender - EIN Wachposten, nicht acht Abfragen.
 *
 * Bis 1.0.16 trug keines der sechs Formulare ein solches Merkmal. Der
 * gefaehrlichste davon ist "Neues Token erzeugen": ein Klick auf einer
 * fremden Seite bei geoeffneter LoxBerry-Sitzung haette ein neues
 * Aktionstoken erzeugt. Ab dann beantwortet der Endpunkt JEDEN Sollwert aus
 * Loxone mit HTTP 403 - und ein virtueller Ausgang wertet die Antwort nicht
 * aus. Der Speicher steht still, der Watchdog stoppt ihn nach vier Minuten,
 * und in der Visualisierung sieht alles normal aus.
 *
 * Der Wert liegt unter data/ und nicht in der Konfiguration: er soll die
 * Konfigurationsausfuhr (Reiter Einstellungen) NICHT mitwandern, und er ist
 * jederzeit neu erzeugbar.
 */
function marstek_formtoken() {
    $f = marstek_datadir() . '/formtoken';
    $t = is_file($f) ? trim((string) @file_get_contents($f)) : '';
    if (strlen($t) < 16) {
        $t = marstek_token_erzeugen(32);
        // BERICHTIGT 04.09.2026: der Rueckgabewert wird ausgewertet. Bis
        // 1.1.4 lieferte jeder Aufruf ein NEUES Merkmal, wenn sich die Datei
        // nicht ablegen liess - die Seite rendert eines in das Formular, die
        // Pruefung beim Abschicken erzeugt das naechste, hash_equals()
        // schlaegt fehl. Gemessen, mit einem Verzeichnis an der Stelle der
        // Datei: erster=69ek7re3dp zweiter=dex8ynkvyk, Formular geht durch:
        // False - fuer JEDES Formular, dauerhaft, und die Meldung riet zum
        // Neuladen, was nie half.
        // C12 (30.09.2026): 0600 VOR dem Inhalt, atomar - bis 1.1.17 erst
        // geschrieben (umask), dann chmod.
        if (!marstek_write_atomic($f, $t, 0600)) {
            $GLOBALS['marstek_formtoken_ablage'] = $f;
            marstek_log_if_changed('formtoken',
                'Das Formularmerkmal laesst sich nicht ablegen: ' . $f
                . ' - solange das so ist, wird JEDES Formular abgewiesen.', 'ablage:nein');
            return '';
        }
    }
    return $t;
}

/** Liegt eine Ablage-Stoerung des Formularmerkmals vor? Pfad oder ''. */
function marstek_formtoken_stoerung() {
    marstek_formtoken();
    return isset($GLOBALS['marstek_formtoken_ablage'])
        ? (string) $GLOBALS['marstek_formtoken_ablage'] : '';
}

/** Traegt die Anfrage das Merkmal? Nur fuer POST-Handler. */
function marstek_formtoken_ok() {
    $ist = isset($_POST['formtoken']) && is_string($_POST['formtoken']) ? $_POST['formtoken'] : '';
    $soll = marstek_formtoken();
    return $soll !== '' && hash_equals($soll, $ist);
}

function marstek_tmpdir() {
    // Geraetetest 1.1.27: waehrend --selbsttest ein eigener Ordner im Temp des Systems, nie /tmp/marstekvenus.
    if (!empty($GLOBALS['marstek_selbsttest_laeuft'])) {
        $st = rtrim(sys_get_temp_dir(), '/\\') . '/marstekvenus-selbsttest';
        if (!is_dir($st)) { @mkdir($st, 0700, true); }
        return $st;
    }
    $p = marstek_paths();
    if (!is_dir($p['tmp'])) {
        @mkdir($p['tmp'], 0775, true);
    }
    return $p['tmp'];
}

/**
 * Datei atomar schreiben.
 *
 * Bis 1.0.3 wurde ueberall unmittelbar geschrieben:
 *     file_put_contents($cache, json_encode($out));
 * Zwischen dem Anlegen und dem Fertigschreiben liegt aber ein Zeitfenster, in
 * dem die Datei leer oder halb gefuellt ist. Genau dann kann ein anderer
 * Prozess lesen - und dieses Plugin hat drei, die sich staendig begegnen: der
 * Minutencron, der Miniserver-Endpunkt und die Oberflaeche. Der Leser bekommt
 * dann eine halbe JSON-Datei, json_decode() liefert null, und der Wert faellt
 * fuer diesen Durchgang aus.
 *
 * rename() ist auf demselben Dateisystem atomar: der Leser sieht entweder die
 * alte oder die neue Datei, nie etwas dazwischen.
 *
 * Der Zwischenname enthaelt PID und Zufall, sonst faellt sich der Cron mit dem
 * Endpunkt selbst ins Gehege, wenn beide gleichzeitig schreiben.
 *
 * Zurueckgegeben wird true/false - und zwar richtig: json_encode() liefert bei
 * ungueltigem UTF-8 false, und file_put_contents($p, false) schreibt 0 Bytes
 * und meldet 0, nicht false. Deshalb wird der Inhalt vorher geprueft.
 */
function marstek_write_atomic($datei, $inhalt, $rechte = 0644) {
    if ($inhalt === false || $inhalt === null) {
        return false;
    }
    $inhalt = (string) $inhalt;
    $tmp = $datei . '.' . getmypid() . '.' . mt_rand(1000, 9999) . '.tmp';
    /* C12 (Durchgang 30.09.2026): die Rechte VOR dem Inhalt.
     * Bis 1.1.17 legte file_put_contents() die Nebendatei mit der umask an
     * (0644), und erst danach kam chmod 0600 - fuer die Dauer des Schreibens
     * konnte jeder lokale Benutzer das Aktionstoken lesen (Regeln/03:658).
     * Jetzt: leer anlegen ('x' - nie eine fremde Datei uebernehmen), Rechte
     * setzen, dann schreiben und die Laenge nachzaehlen. */
    $fh = @fopen($tmp, 'xb');
    if ($fh === false) {
        return false;
    }
    @chmod($tmp, $rechte);
    $n = @fwrite($fh, $inhalt);
    $zu = @fclose($fh);
    if ($n !== strlen($inhalt) || !$zu) {
        @unlink($tmp);
        return false;
    }
    if (!@rename($tmp, $datei)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

/** Eine Datei atomar und mit Rechten vor dem Inhalt kopieren (C12). */
function marstek_kopie_atomar($quelle, $ziel, $rechte = 0600) {
    if (!is_file($quelle)) {
        return false;
    }
    $inhalt = @file_get_contents($quelle);
    if ($inhalt === false) {
        return false;
    }
    return marstek_write_atomic($ziel, $inhalt, $rechte);
}

/** JSON atomar schreiben. Gibt false zurueck, wenn schon das Kodieren scheitert. */
function marstek_write_json($datei, $daten) {
    return marstek_write_atomic($datei, json_encode($daten));
}

function marstek_datadir() {
    $p = marstek_paths();
    if (!is_dir($p['datadir'])) {
        @mkdir($p['datadir'], 0775, true);
        // Einmalige Umsiedlung: bis 1.0.16 lag der Verlauf IM Ordner, den der
        // Installer bei jedem Update abraeumt. Wer von dort aktualisiert, hat
        // die Dateien noch - solange das Update noch nicht gelaufen ist.
        if (!empty($p['data_alt']) && is_dir($p['data_alt'])) {
            foreach (glob($p['data_alt'] . '/*.csv') ?: array() as $f) {
                @rename($f, $p['datadir'] . '/' . basename($f));
            }
        }
    }
    return $p['datadir'];
}

/* ---------------- Logging ---------------- */

function marstek_logfile() {
    $p = marstek_paths();
    $dir = dirname($p['log']);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $p['log'];
}

/**
 * Eine Protokolldatei kappen. NEU in 1.1.5 als eigene Funktion, weil es zwei
 * Verbraucher gibt: marstek.log und cron.err. Bis 1.1.4 wurde nur die erste
 * gekappt; die Fehlerausgabe des Minutentakts wuchs ungebremst auf der
 * Ramdisk, und index.php las sie mit file() vollstaendig ein.
 *
 * clearstatcache als erste Zeile: PHP haelt stat()-Antworten im
 * Zwischenspeicher, und file_put_contents(..., FILE_APPEND) macht den
 * Eintrag nicht ungueltig. Unter 7.4 faellt die Kappung sonst still aus.
 */
function marstek_log_kappen($f, $grenze = 512000, $behalten = 200) {
    clearstatcache(true, $f);
    if (is_file($f) && filesize($f) > $grenze) {
        $tail = array_slice(file($f, FILE_IGNORE_NEW_LINES) ?: array(), -$behalten);
        @file_put_contents($f, implode("\n", $tail) . "\n");
        return true;
    }
    return false;
}

/**
 * Die letzten $n Zeilen einer Datei - rueckwaerts ueber fseek, nicht ueber
 * file(). Hausmuster; file() zieht die ganze Datei in den Speicher.
 */
function marstek_log_ende($f, $n = 300) {
    if (!is_file($f)) { return array(); }
    clearstatcache(true, $f);
    $fh = @fopen($f, 'rb');
    if (!$fh) { return array(); }
    $puffer = '';
    $groesse = filesize($f);
    $pos = $groesse;
    $zeilen = 0;
    while ($pos > 0 && $zeilen <= $n) {
        $schritt = min(8192, $pos);
        $pos -= $schritt;
        fseek($fh, $pos);
        $stueck = (string) fread($fh, $schritt);
        $puffer = $stueck . $puffer;
        $zeilen = substr_count($puffer, "\n");
    }
    fclose($fh);
    $aus = preg_split('/\r?\n/', $puffer);
    $aus = array_values(array_filter($aus, 'strlen'));
    return array_slice($aus, -$n);
}

function marstek_log($msg) {
    if (!empty($GLOBALS['marstek_selbsttest_laeuft'])) {
        return;   // Geraetetest 1.1.27: der Selbsttest schreibt nicht ins Protokoll der Anlage
    }
    $f = marstek_logfile();
    marstek_log_kappen($f);
    // Die Fehlerausgabe des Minutentakts liegt daneben und hat keinen
    // eigenen Schreiber - gekappt wird sie deshalb hier mit.
    marstek_log_kappen(dirname($f) . '/cron.err', 262144, 200);
    @file_put_contents($f, '[' . date('Y-m-d H:i:s') . '] ' . $msg . "\n", FILE_APPEND);
}

/**
 * Nur schreiben, wenn sich etwas Strukturelles geaendert hat.
 *
 * BERICHTIGT 24.08.2026. Bis 1.0.16 lautete die Signatur schlicht
 *
 *     preg_replace('/-?\d+(\.\d+)?/', '#', $line)
 *
 * und blendete damit ALLE Zahlen aus. Die Statuszeile besteht aber
 * ausschliesslich aus Zahlen:
 *
 *     "OK=1 SOC=73.5 BATP=-820 FW=148 MS=41"  ->  "OK=# SOC=# BATP=# FW=# MS=#"
 *     "OK=0 SOC=0 BATP=0 FW=0 MS=0"           ->  "OK=# SOC=# BATP=# FW=# MS=#"
 *
 * Beide Signaturen sind gleich. Der Wechsel von "erreichbar" auf "gestoert"
 * und zurueck ist deshalb NIE protokolliert worden; nach dem ersten Lauf
 * schrieb status_devN nie wieder eine Zeile. Das Protokoll ist der einzige
 * Ort, an dem eine Stoerungsgeschichte stehen koennte - und er konnte sie
 * nicht zeigen.
 *
 * Der dritte Parameter traegt jetzt die ZUSTANDSfelder. Sie gehen woertlich
 * in die Signatur ein, die Messwerte weiterhin nicht: ein Ladezustand, der
 * sich um ein Prozent bewegt, soll keine Zeile erzeugen, ein Ausfall schon.
 */
function marstek_log_if_changed($key, $line, $zustand = '') {
    $f = marstek_tmpdir() . '/last_' . $key . '.txt';
    $sig = $zustand . '|' . preg_replace('/-?\d+(\.\d+)?/', '#', $line);
    $prev = is_file($f) ? (string) file_get_contents($f) : '';
    if ($sig !== $prev) {
        marstek_log($key . ': ' . $line);
        @file_put_contents($f, $sig);
    }
}

/* ---------------- UDP: Datenstroeme statt einer Erweiterung ----------------
 *
 * BERICHTIGT 24.08.2026. Bis 1.0.16 lief der gesamte UDP-Verkehr ueber
 * socket_create() - eine Erweiterung, die nicht zugesichert ist. Fehlt sie,
 * ist das kein abfangbarer Fehler, sondern ein fataler; ein @ davor hilft
 * gegen "Call to undefined function" nicht. Gemessen mit demselben Aufruf
 * einmal mit und einmal ohne die Erweiterung:
 *
 *     mit sockets  : MARSTEK;OK=0;SOC=0.0;...        Rueckgabewert 0
 *     ohne sockets : (keine Ausgabe)                 Rueckgabewert 255
 *
 * Der Miniserver sieht dann HTTP 500 ohne Text, der virtuelle Eingang behaelt
 * seinen letzten Wert, und in der App sieht alles normal aus.
 *
 * Seither traegt der Regelweg - Unicast an das Geraet, MQTT an das Gateway -
 * ausschliesslich stream_socket_*, und das ist Kernbestandteil von PHP.
 *
 * EINE Ausnahme bleibt: der Rundruf an x.y.z.255. Ein Rundruf verlangt unter
 * Linux SO_BROADCAST, und die Datenstrom-Schnittstelle von PHP kann diese
 * Option nicht setzen. Er steckt deshalb in genau EINER Funktion, die vorher
 * fragt, ob es die Erweiterung gibt - und die sagt, wenn nicht. Ohne
 * php-sockets verliert das Plugin nur den Rundruf: die Firmware-Eigenheit
 * mancher Venus-Geraete und die Geraetesuche. Alles Uebrige laeuft.
 */

/* ---------------- Mitschnitt des Datenverkehrs ----------------
 *
 * Bei einem Speicher, der nur SPORADISCH schweigt, liegt man mit einem
 * Debug-Aufruf zufaellig daneben. Der Mitschnitt laeuft deshalb ueber eine
 * Zeitspanne und schaltet sich SELBST AB - ab Werk ist er aus, und der Reiter
 * Test erinnert daran, dass er laeuft.
 *
 * Er haengt an denselben Funktionen, die den Verkehr wirklich fuehren; ein
 * Mitschnitt, der eine eigene Kopie mitschriebe, protokollierte sich selbst
 * und nicht den Ernstfall.
 */
function marstek_mitschnitt_bis() {
    $f = marstek_tmpdir() . '/mitschnitt_bis';
    $t = is_file($f) ? (int) @file_get_contents($f) : 0;
    return $t > time() ? $t : 0;
}

/** Fuer $sekunden einschalten; 0 schaltet ab. Rueckgabe: Endzeitpunkt oder 0. */
function marstek_mitschnitt_schalten($sekunden) {
    $f = marstek_tmpdir() . '/mitschnitt_bis';
    $sekunden = max(0, min(3600, (int) $sekunden));
    /* O7 (Durchgang 30.09.2026): Rueckgabe false, wenn das Schalten nicht
     * wirkte. Bis 1.1.17 meldete die Oberflaeche "Der Mitschnitt laeuft bis
     * ...", waehrend an der Stelle der Merkerdatei ein Verzeichnis lag und die
     * Pruefzeile auf derselben Seite "Nein" sagte. */
    if ($sekunden === 0) {
        if (file_exists($f)) { @unlink($f); }
        clearstatcache(true, $f);
        if (file_exists($f)) {
            return false;
        }
        marstek_log('Mitschnitt abgeschaltet.');
        return 0;
    }
    $bis = time() + $sekunden;
    if (@file_put_contents($f, (string) $bis) !== strlen((string) $bis)) {
        return false;
    }
    marstek_log('Mitschnitt eingeschaltet fuer ' . $sekunden . ' Sekunden.');
    return $bis;
}

/** Eine Zeile mitschreiben. $richtung: '->' gesendet, '<-' empfangen. */
function marstek_mitschnitt($richtung, $ziel, $roh) {
    if (!marstek_mitschnitt_bis()) {
        return;
    }
    $f = marstek_tmpdir() . '/mitschnitt.log';
    // Der Mitschnitt liegt unter /tmp: er ist eine Momentaufnahme fuer die
    // Fehlersuche und soll einen Neustart NICHT ueberleben.
    clearstatcache(true, $f);
    if (is_file($f) && filesize($f) > 262144) {
        return;   // gekappt statt gewachsen - eine Ramdisk ist klein
    }
    @file_put_contents($f, date('H:i:s') . ' ' . $richtung . ' ' . $ziel . ' '
        . marstek_mqtt_wert_saeubern(substr((string) $roh, 0, 400)) . "
", FILE_APPEND);
}

/** Den Mitschnitt lesen, neueste zuletzt. */
function marstek_mitschnitt_lesen($max = 200) {
    $f = marstek_tmpdir() . '/mitschnitt.log';
    if (!is_file($f)) {
        return array();
    }
    return array_slice(file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: array(), -$max);
}

/** Ist ein Rundruf moeglich? (php-sockets vorhanden) */
function marstek_broadcast_moeglich() {
    return function_exists('socket_create') && function_exists('socket_sendto');
}

/** Einen ungebundenen UDP-Port oeffnen. Rueckgabe: Handle oder null.
 *  Ungebunden statt verbunden, damit die Absenderadresse jeder Antwort
 *  lesbar bleibt - FW 148 spiegelt die id nicht zurueck, die Zuordnung
 *  laeuft dann ueber den Absender. */
function marstek_udp_oeffnen() {
    $nr = 0; $txt = '';
    $h = @stream_socket_server('udp://0.0.0.0:0', $nr, $txt, STREAM_SERVER_BIND);
    if ($h === false) {
        return null;
    }
    stream_set_blocking($h, false);
    return $h;
}

/** Ueber einen offenen Port senden. Rueckgabe: true/false. */
function marstek_udp_senden($h, $ip, $port, $text) {
    if (!$h) { return false; }
    marstek_mitschnitt('->', $ip . ':' . (int) $port, $text);
    $n = @stream_socket_sendto($h, $text, 0, $ip . ':' . (int) $port);
    return $n !== false && $n >= strlen($text);
}

/**
 * Bis zu $sek Sekunden auf Antworten horchen.
 * Rueckgabe: Liste von array('von' => 'ip', 'roh' => '...').
 *
 * Der Port ist nicht blockierend; ohne die kurze Pause liefe die Schleife
 * heiss und braeuchte eine ganze CPU fuer nichts.
 */
function marstek_udp_horchen($h, $sek, $max = 20) {
    $out = array();
    if (!$h) { return $out; }
    $anfang = microtime(true);
    $ende = $anfang + $sek;
    while (microtime(true) < $ende && count($out) < $max) {
        $von = '';
        $roh = @stream_socket_recvfrom($h, 8192, 0, $von);
        if ($roh === false || $roh === '') {
            usleep(20000);
            continue;
        }
        // Die Antwortzeit wird HIER gestellt, beim Empfang des ersten
        // Datagramms. BERICHTIGT 04.09.2026: bis 1.1.4 stand sie erst nach
        // dem Ruecksprung aus dieser Schleife, und die Schleife lief immer
        // bis zur Zeitgrenze - $max ist 8, ein Geraet antwortet einmal.
        // Gemessen an einem Geraet auf 127.0.0.1, das SOFORT antwortet:
        // MS = 3030 bei einer Zeitgrenze von 3 s. Das Feld hiess seit 1.1.0
        // richtig "Antwortzeit" und war trotzdem eine Konstante.
        if (!count($out)) {
            $GLOBALS['marstek_last_ms'] = (int) round((microtime(true) - $anfang) * 1000);
        }
        $von = preg_replace('/:\d+$/', '', (string) $von);
        marstek_mitschnitt('<-', $von, $roh);
        $out[] = array('von' => $von, 'roh' => $roh);
    }
    return $out;
}

/**
 * Rundruf. Die EINZIGE Stelle, die php-sockets braucht.
 * Rueckgabe: array(Antworten, Meldung). Fehlt die Erweiterung, ist die Liste
 * leer und die Meldung sagt warum - sie wird nicht verschwiegen.
 */
function marstek_udp_rundruf($broadcast_ip, $port, $text, $sek = 3, $max = 20, $nur_von = '') {
    if (!marstek_broadcast_moeglich()) {
        return array(array(), 'Rundruf nicht moeglich: die PHP-Erweiterung sockets fehlt. '
            . 'Unicast und MQTT sind davon nicht betroffen.');
    }
    $s = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
    if (!$s) {
        return array(array(), 'Rundruf nicht moeglich: der UDP-Port liess sich nicht oeffnen.');
    }
    @socket_set_option($s, SOL_SOCKET, SO_BROADCAST, 1);
    // 0,2 s statt 1 s: die Schleife soll nach der ersten passenden Antwort
    // zurueckkehren koennen (C9), nicht erst nach der naechsten vollen Sekunde.
    @socket_set_option($s, SOL_SOCKET, SO_RCVTIMEO, array('sec' => 0, 'usec' => 200000));
    marstek_mitschnitt('->', $broadcast_ip . ':' . (int) $port . ' (Rundruf)', $text);
    $anfang = microtime(true);
    @socket_sendto($s, $text, strlen($text), 0, $broadcast_ip, (int) $port);
    $out = array();
    $ende = $anfang + $sek;
    while (microtime(true) < $ende && count($out) < $max) {
        $buf = ''; $von = ''; $rp = 0;
        $r = @socket_recvfrom($s, $buf, 8192, 0, $von, $rp);
        if ($r === false || $buf === '') {
            continue;   // Zeitgrenze des Sockets, nicht der Schleife
        }
        marstek_mitschnitt('<-', (string) $von, (string) $buf);
        /* C9 (Durchgang 30.09.2026): mit $nur_von zaehlt nur der gefragte
         * Speicher, und die erste Antwort von ihm beendet das Warten. Bis
         * 1.1.17 wartete der Rundruf IMMER bis zur Zeitgrenze - gemessen:
         * ?p= 3,1 s und MS=3064, obwohl beide Speicher sofort antworteten. Die
         * Antwortzeit wird beim Empfang gestellt. */
        if ($nur_von !== '' && (string) $von !== $nur_von) {
            continue;
        }
        if (!count($out)) {
            $GLOBALS['marstek_last_ms'] = (int) round((microtime(true) - $anfang) * 1000);
        }
        $out[] = array('von' => (string) $von, 'roh' => (string) $buf);
        if ($nur_von !== '') {
            break;
        }
    }
    @socket_close($s);
    return array($out, '');
}

/**
 * Die eigenen Rundruf-Adressen ermitteln - ohne Shell, ohne Erweiterung.
 *
 * Ein UDP-"connect" auf eine Adresse aus dem Dokumentationsbereich schickt
 * KEIN Paket; das Betriebssystem schlaegt nur die Route nach und legt die
 * Quelladresse fest. stream_socket_get_name() liest sie ab. Daraus wird die
 * Rundruf-Adresse des eigenen Netzes.
 *
 * Dazu kommen die Netze der schon eingetragenen Geraete - wer ein zweites
 * Netz betreibt, findet dort sonst nichts.
 */
/**
 * Die Rundrufadresse eines Netzes. EINE Stelle - bis 1.1.4 stand dieselbe
 * Ersetzung dreimal wortgleich im Quelltext.
 *
 * GRENZE, ausdruecklich: das trifft ein /24-Netz. Die Netzmaske liefert
 * weder die UDP-API noch PHP ohne Erweiterung; wer ein /16 betreibt, traegt
 * das Geraet mit seiner IP ein und braucht den Rundruf nur fuer die Suche.
 */
function marstek_broadcast_zu($ip) {
    return preg_replace('/\.\d+$/', '.255', (string) $ip);
}

function marstek_rundruf_adressen() {
    $out = array();
    $nr = 0; $txt = '';
    $s = @stream_socket_client('udp://192.0.2.1:9', $nr, $txt, 1);
    if ($s) {
        $eigen = preg_replace('/:\d+$/', '', (string) stream_socket_get_name($s, false));
        fclose($s);
        if (preg_match('/^\d{1,3}(\.\d{1,3}){3}$/', $eigen)) {
            $out[] = marstek_broadcast_zu($eigen);
        }
    }
    foreach (marstek_devices() as $d) {
        $bc = marstek_broadcast_zu($d['ip']);
        if (!in_array($bc, $out, true)) { $out[] = $bc; }
    }
    return $out;
}

/* ---------------- Lokale UDP-JSON-API ---------------- */

/**
 * Die id einer eigenen Anfrage: 1..65535 (16 Bit).
 *
 * BERICHTIGT 30.10.2026 (Diagnose stiller Geraete, am Geraet gemessen): bis
 * 1.1.27 stand in marstek_rpc() rand(1, 999999). Der Venus E 3.0 mit
 * Firmware 148 gibt die id nur als 16-Bit-Zahl zurueck (id mod 65536 -
 * passiver Mitschnitt: 926497 -> 8993, 717211 -> 61851). Die Antwort galt
 * damit als fremd und wurde verworfen; nur wer zufaellig unter 65536 zog
 * (6,5 %), bekam sie. Folgen: OK sprang zwischen 1 und 0, der Healthcheck
 * meldete "Kein Speicher antwortet", und ein Sollwert (ES.SetMode) galt als
 * gescheitert und wurde nachgeholt.
 */
function marstek_rpc_neue_id() {
    return rand(1, 65535);
}

/**
 * Passt die id einer Antwort zur eigenen Anfrage? Ja, wenn sie GLEICH der
 * eigenen ist oder gleich der eigenen mod 65536 (FW 148 kappt auf 16 Bit, s.
 * marstek_rpc_neue_id()). Mit einer id unter 65536 ist das dieselbe Zahl;
 * die zweite Form haelt den Vergleich robust, falls eine Firmware die volle
 * id spiegelt oder die Erzeugung einmal wieder groessere ids zieht.
 * Jede andere id bleibt fremd (Schutzregel C1, 30.09.2026). Zahl oder
 * Ziffernfolge; Wahrheitswert, Kommazahl, Liste: fremd.
 */
function marstek_rpc_id_passt($antwort, $eigen) {
    if (is_float($antwort) && is_finite($antwort) && floor($antwort) === $antwort && abs($antwort) < 2147483648) {
        $antwort = (int) $antwort;
    }
    if (is_string($antwort) && preg_match('/\A[0-9]{1,10}\z/', $antwort)) {
        $antwort = (int) $antwort;
    }
    if (!is_int($antwort)) {
        return false;
    }
    $eigen = (int) $eigen;
    return $antwort === $eigen || $antwort === ($eigen % 65536);
}

function marstek_rpc($method, $params = null, $dev = 1, $tries = 2, $tmo = 3, $vorher = null) {
    $d = marstek_dev($dev);
    if ($d === null) {
        return array('_error' => 'Geraet ' . (int) $dev . ' nicht konfiguriert (Plugin-Oberflaeche oeffnen).');
    }
    if ($params === null) {
        $params = array('id' => 0);
    }
    $id = marstek_rpc_neue_id();   // 16 Bit - BERICHTIGT 30.10.2026, bis 1.1.27 rand(1, 999999)
    $GLOBALS['marstek_last_verworfen'] = 0;
    /*
     * FIRMWARE-EIGENHEIT (live verifiziert an Venus E 3.0, FW 148):
     * Manche Firmwaren antworten NUR auf Pakete an die BROADCAST-Adresse
     * (x.y.z.255), nicht auf Unicast an die Geraete-IP - und spiegeln dabei
     * nicht einmal die gesendete id zurueck.
     *
     * BERICHTIGT 30.09.2026 (Durchgang, C1 und C2), drei Regeln:
     *
     * 1. Ein SCHALTBEFEHL (ES.SetMode) geht NIE per Rundruf, sobald mehr als
     *    ein Speicher eingetragen ist. Bis 1.1.17 ging er in jedem
     *    Schweigefenster an alle Speicher im Netz - gemessen: A schwieg, und
     *    B (ein Mini mit 1500 W Ladegrenze) lud mit 2000 W; bei dev=alle fuhr
     *    A am Ende den Anteil von B. Bei genau einem Speicher bleibt der
     *    Rundruf als Rueckfall.
     * 2. Eine Antwort zaehlt nur, wenn sie von der eingetragenen Adresse
     *    kommt - nie allein ueber die gespiegelte id. Traegt sie eine id, muss
     *    (seit 30.10.2026: marstek_rpc_id_passt(), id oder id mod 65536)
     *    es die eigene sein.
     * 3. Der Weg wird NICHT gemerkt: jeder Abruf versucht zuerst Unicast. Bis
     *    1.1.17 stand nach einem einzigen Rundruf-Erfolg dauerhaft
     *    udpmode_dev<N>=bc, und jeder weitere Sollwert ging an alle Speicher
     *    (gemessen: 2 s Schweigen genuegten).
     *
     * $params darf eine Funktion sein: dann wird der Befehl vor JEDEM Senden
     * neu gebildet (C3 - die Restzeit des Watchdogs eines nachgeholten
     * Sollwerts gilt fuer den Augenblick des Sendens, nicht des Aufrufs).
     */
    $bc = marstek_broadcast_zu($d['ip']);
    $schaltend = ($method === 'ES.SetMode');
    $wege = array('uni');
    if (marstek_broadcast_moeglich() && !($schaltend && count(marstek_devices()) > 1)) {
        $wege[] = 'bc';
    }
    for ($a = 0; $a < $tries; $a++) {
        foreach ($wege as $weg) {
            /* NEU 25.09.2026: vor JEDEM Senden fragen, ob der Befehl noch gilt.
             * Zwei Versuche ueber zwei Wege sind bis zu 12 s; ein nachgeholter
             * Sollwert, dessen Alter nur einmal VOR dem Aufruf geprueft war,
             * ging so noch nach seiner Frist hinaus (Fall N5), und einer, den
             * Loxone inzwischen durch einen neueren ersetzt hatte, ueberschrieb
             * diesen am Speicher (Fall N6). Bauart BatterieBMS 0.9.28: das Alter
             * jedes Befehls unmittelbar vor der Ausfuehrung. Seit 30.09.2026
             * (C4) fragen auch Befehle aus Loxone. */
            if ($vorher !== null) {
                $mv_hindernis = (string) call_user_func($vorher);
                if ($mv_hindernis !== '') {
                    return array('_error' => 'VERWORFEN: ' . $mv_hindernis);
                }
            }
            $mv_par = ($params instanceof Closure) ? call_user_func($params) : $params;
            $payload = json_encode(array('id' => $id, 'method' => $method, 'params' => $mv_par));
            $antworten = array();
            if ($weg === 'uni') {
                $h = marstek_udp_oeffnen();
                if ($h === null) {
                    return array('_error' => 'UDP-Port liess sich nicht oeffnen');
                }
                marstek_udp_senden($h, $d['ip'], $d['port'], $payload);
                // EINE Antwort genuegt: die Frage ging an genau ein Geraet.
                $antworten = marstek_udp_horchen($h, $tmo, 1);
                fclose($h);
            } else {
                list($antworten, ) = marstek_udp_rundruf($bc, $d['port'], $payload, $tmo, 8, $d['ip']);
            }
            foreach ($antworten as $ant) {
                $j = @json_decode($ant['roh'], true);
                if (!is_array($j) || $ant['von'] !== $d['ip']) {
                    continue;   // nur die eingetragene Adresse zaehlt (C1)
                }
                if (isset($j['id']) && !marstek_rpc_id_passt($j['id'], $id)) {
                    // eine fremde Antwort desselben Geraets. Gezaehlt (30.10.2026), damit der
                    // Befund "Antwort verworfen" statt "keine Antwort" sagen kann.
                    $GLOBALS['marstek_last_verworfen']++;
                    continue;
                }
                if (!isset($j['result']) && !isset($j['error'])) {
                    continue;
                }
                if (isset($j['error'])) {
                    return array('_error' => json_encode($j['error']));
                }
                return $j['result'];
            }
        }
    }
    return null; // Timeout
}

/** Geraete-Info (Modell, Firmware) - Cache 6 h, stoert das Geraet praktisch nie. */
function marstek_devinfo($dev = 1, $refresh = false) {
    $cache = marstek_tmpdir() . '/devinfo_dev' . (int) $dev . '.json';
    if (!$refresh && is_file($cache) && time() - filemtime($cache) < 21600) {
        $c = json_decode((string) file_get_contents($cache), true);
        if (is_array($c)) {
            return $c;
        }
    }
    $r = marstek_rpc('Marstek.GetDevice', array('ble_mac' => '0'), $dev);
    $out = array('model' => '', 'fw' => 0);
    if (is_array($r) && !isset($r['_error'])) {
        if (isset($r['device'])) { $out['model'] = (string) $r['device']; }
        if (isset($r['ver'])) { $out['fw'] = (int) $r['ver']; }
        marstek_write_json($cache, $out);
    } elseif (is_file($cache)) {
        $c = json_decode((string) file_get_contents($cache), true);
        if (is_array($c)) {
            return $c;
        }
    }
    return $out;
}

/**
 * Status (ES.GetStatus + Bat.GetStatus) mit Cache. Rueckgabe: assoziatives Array.
 *
 * BERICHTIGT 24.08.2026: eine Stoerung ueberschreibt die zuletzt gemessenen
 * Werte nicht mehr. Gemessen an 1.0.16, ein einziger misslungener Abruf:
 *
 *     VORHER : soc 73.5  batp -820  temp 24.1  fw 148
 *     NACHHER: soc 0     batp 0     temp 0     fw 0
 *
 * In Loxone sprang damit der Ladezustand auf 0 % - und zwar in genau der
 * Logik, die dieses Plugin selbst empfiehlt (Entladesperre unter 12 %,
 * Ladestopp ueber 97 %). Die Energiezaehler machen es seit jeher richtig,
 * mit einer Begruendung im Quelltext; hier stand das Gegenteil.
 *
 * Neu ist deshalb auch 'mess': der Zeitpunkt der letzten ECHTEN Messung. Ein
 * behaltener Wert ohne sein Alter ist von einem frischen nicht zu
 * unterscheiden, und das waere schlechter als der alte Zustand.
 */
function marstek_status($dev = 1, $force = false) {
    $cfg = marstek_config();
    $dev = max(1, (int) $dev);
    $cache = marstek_tmpdir() . '/status_dev' . $dev . '.json';
    $alt = is_file($cache) ? json_decode((string) file_get_contents($cache), true) : null;
    if (!is_array($alt)) { $alt = null; }
    if (!$force && $alt !== null && time() - filemtime($cache) < max(5, (int) $cfg['cache_sec'])) {
        return $alt;
    }
    $es = marstek_rpc('ES.GetStatus', null, $dev);
    $ms = (int) $GLOBALS['marstek_last_ms'];
    $mv_verw = (int) $GLOBALS['marstek_last_verworfen'];
    $bat = marstek_rpc('Bat.GetStatus', null, $dev);
    $mv_verw += (int) $GLOBALS['marstek_last_verworfen'];
    $es_ok = is_array($es) && !isset($es['_error']);
    $bat_ok = is_array($bat) && !isset($bat['_error']);
    $ok = ($es_ok || $bat_ok) ? 1 : 0;

    if (!$ok) {
        // Kein Wert ist besser als eine erfundene Null. Steht ein frueherer
        // Stand da, bleibt er stehen; nur ok und ts werden angefasst. 'mess'
        // ist der Zeitpunkt der letzten ECHTEN Messung und bleibt unberuehrt.
        //
        // M1 (Durchgang 30.09.2026): OHNE frueheren Stand (nach einem Neustart
        // des LoxBerry) traegt der Zwischenspeicher KEINE Messfelder mehr. Bis
        // 1.1.17 standen hier soc/batp/temp/gridp = 0, und der Takt sendete
        // "retain marstek/soc 0" und "retain marstek/fw 0" - im Broker
        // ersetzten erfundene Nullen die zuletzt gemessenen Werte (gemessen B2).
        // Gruppe 1 (1.1.25, Entwurf mv 2.3 a): auch Firmware und Antwortzeit fehlen jetzt im leeren Satz - bis
        // 1.1.24 standen sie hier als 0, und Endpunkt wie MQTT trugen die 0 als Wert. marstek_feldwert() gibt
        // fuer ein fehlendes Feld -1 (Regel des Hausherrn, Entscheidung 3).
        $out = $alt !== null ? $alt : array('model' => '', 'mess' => 0);
        $out['ok'] = 0;
        $out['ts'] = time();
        // 30.10.2026: verworfene Antworten (id passt nicht) getrennt vom Schweigen - daran
        // unterscheidet marstek_befund() "Antwort verworfen" von "keine Antwort".
        $out['verworfen'] = $mv_verw;
        if ($mv_verw > 0) { $out['verworfen_ts'] = time(); }
        if (!isset($out['mess'])) { $out['mess'] = 0; }
        // In diesem Durchgang wurde nichts gemessen. 'feldzeit' bleibt
        // stehen - daran sieht die Schutzpruefung, wie alt jedes Feld ist.
        $out['gemessen'] = array();
        if (!isset($out['feldzeit']) || !is_array($out['feldzeit'])) { $out['feldzeit'] = array(); }
        marstek_write_json($cache, $out);
        marstek_ausfall_zaehlen($dev, true);
        marstek_log_if_changed('status_dev' . $dev,
            'OK=0 (' . ($mv_verw > 0 ? 'Antwort verworfen: id passt nicht, ' . $mv_verw . 'x' : marstek_t('TEST.E_KEINE_ANTWORT')) . ') - letzte Messung '
            . ($out['mess'] ? date('d.m. H:i:s', $out['mess']) : 'nie'), 'ok=0');
        // M1/M3: im Fehlerzweig geht nur das Signal hinaus (ok, ts, alter,
        // zaehler; mit frueherem Stand dazu sollalter und fbrest), nie ein
        // Messwert - die retained Zustaende bleiben im Broker stehen
        // (Entscheidung 8), der Rest waere ein Altwert als frische Nachricht.
        marstek_mqtt_publish($out, $dev, true);
        return $out;
    }

    /* BERICHTIGT 04.09.2026 - der halbe Abruf.
     *
     * Bis 1.1.4 griff der Rueckfall auf die zuletzt gemessenen Werte nur,
     * wenn BEIDE Aufrufe scheiterten. Antwortete nur einer - und UDP verliert
     * Pakete -, galt ok = 1, und jedes Feld, das der antwortende Aufruf nicht
     * traegt, ging als 0 in den Zwischenspeicher. Gemessen an 1.1.4 mit einem
     * Geraet, das nur ES.GetStatus beantwortet, mit einem vollstaendigen
     * Abruf im Zwischenspeicher davor:
     *
     *     vorher : OK=1;SOC=73.5;BATP=0;TEMP=24.1;GRIDP=-120;FW=148
     *     nachher: OK=1;SOC=73.5;BATP=-820;TEMP=0.0;GRIDP=-120;FW=148
     *
     * Das ist derselbe Fehler, den 1.1.0 behoben hat - nur mit OK=1, also in
     * Loxone unsichtbar. Und mit eingeschalteten Schutzschwellen sperrte die
     * 0 anschliessend jeden Ladebefehl (TEMP_MIN, Vorgabe temp_min = 0).
     *
     * Jetzt gilt je Feld: kein frischer Messwert -> der alte bleibt stehen,
     * und 'gemessen' sagt, welche Felder in DIESEM Durchgang wirklich
     * gemessen wurden. Nur auf die urteilen die Schutzschwellen.
     */
    $alt_w = is_array($alt) ? $alt : array();
    $gemessen = array();
    $behalten = function ($feld, $vorgabe) use ($alt_w) {
        return array_key_exists($feld, $alt_w) ? $alt_w[$feld] : $vorgabe;
    };

    $soc = $behalten('soc', 0); $batp = $behalten('batp', 0);
    $temp = $behalten('temp', 0); $gridp = $behalten('gridp', 0);
    if (is_array($bat) && isset($bat['soc'])) {
        $soc = $bat['soc'];
        $gemessen[] = 'soc';
    } elseif (is_array($es) && isset($es['bat_soc'])) {
        $soc = $es['bat_soc'];
        $gemessen[] = 'soc';
    }
    if (is_array($es) && isset($es['bat_power'])) {
        $batp = $es['bat_power']; // + = laedt
        $gemessen[] = 'batp';
    } else {
        $d = marstek_dev($dev);
        if (is_array($d) && !empty($d['modbus'])) {
            // FW 148 liefert in ES.GetStatus KEIN bat_power-Feld (live verifiziert) ->
            // Batterieleistung ersatzweise per Modbus lesen (Register 30001, int32, W).
            $regs = marstek_modbus_read($d['ip'], 30001, 2);
            if (is_array($regs)) {
                $v = $regs[0] * 65536 + $regs[1];
                if ($v >= 2147483648) {
                    $v -= 4294967296; // int32 mit Vorzeichen
                }
                if (abs($v) > 20000) { // unplausibel -> als einzelnes int16 interpretieren
                    $v = $regs[0] >= 32768 ? $regs[0] - 65536 : $regs[0];
                }
                $batp = $v; // Vorzeichen-Konvention beim ersten echten Ladevorgang verifizieren
                $gemessen[] = 'batp';
            }
        }
    }
    if (is_array($bat) && isset($bat['bat_temp'])) {
        $temp = $bat['bat_temp'];
        if ($temp > 100) {
            $temp = $temp / 10; // alte BMS-Firmware liefert 10x
        }
        $gemessen[] = 'temp';
    }
    if (is_array($es) && isset($es['ongrid_power'])) {
        $gridp = $es['ongrid_power'];
        $gemessen[] = 'gridp';
    }
    $info = marstek_devinfo($dev);
    // Modell und Firmware kommen aus einem eigenen Zwischenspeicher (6 h).
    // Antwortet er nicht, gilt derselbe Grundsatz: der alte Wert bleibt.
    $fw = (int) $info['fw'];
    $model = (string) $info['model'];
    if ($fw === 0 && (int) $behalten('fw', 0) > 0) { $fw = (int) $behalten('fw', 0); }
    if ($model === '' && (string) $behalten('model', '') !== '') { $model = (string) $behalten('model', ''); }
    // Gruppe 1 (1.1.25, Entwurf mv 2.3 b): unbekannte Firmware ist -1, nicht 0 - auch in der HTTP-Zeile.
    if ($fw <= 0) { $fw = -1; }
    $out = array('ok' => 1, 'soc' => round((float) $soc, 1), 'batp' => round((float) $batp),
                 'temp' => round((float) $temp, 1), 'gridp' => round((float) $gridp),
                 'fw' => $fw, 'model' => $model,
                 'ms' => $ms, 'ts' => time(), 'mess' => time(),
                 // Welche Felder DIESER Durchgang wirklich gemessen hat.
                 'gemessen' => array_values(array_unique($gemessen)),
                 // Zeitpunkt der letzten echten Messung JE FELD - daran
                 // entscheidet marstek_schutz_pruefen(), worueber es urteilt.
                 'feldzeit' => array());
    $fz = is_array($alt) && isset($alt['feldzeit']) && is_array($alt['feldzeit'])
        ? $alt['feldzeit'] : array();
    foreach ($out['gemessen'] as $feld) { $fz[$feld] = time(); }
    $out['feldzeit'] = $fz;
    $out['verworfen'] = $mv_verw;   // 30.10.2026, s. Fehlerzweig
    if ($mv_verw > 0) {
        $out['verworfen_ts'] = time();
    } elseif (is_array($alt) && !empty($alt['verworfen_ts'])) {
        $out['verworfen_ts'] = (int) $alt['verworfen_ts'];
    }
    marstek_write_json($cache, $out);
    marstek_ausfall_zaehlen($dev, false);
    marstek_log_if_changed('status_dev' . $dev,
        'OK=1 SOC=' . $out['soc'] . ' BATP=' . $out['batp'] . ' FW=' . $out['fw'] . ' MS=' . $out['ms'],
        'ok=1');
    marstek_history_add($dev, $out['soc'], $out['batp']);
    marstek_mqtt_publish($out, $dev);
    return $out;
}

/**
 * Fehlschlaege in Folge zaehlen - Grundlage der Meldung (marstek_melden).
 *
 * Gemeldet wird beim n-ten Fehlschlag in Folge, nicht bei jedem: eine
 * Meldung je Minute ist keine Meldung, sondern Rauschen - und wer sie
 * abstellt, stellt auch die echte ab. Beim ersten Erfolg danach kommt die
 * Entwarnung.
 */
/** Die Schluessel der Sprachansagen in der Hauptkonfiguration. */
function marstek_ansage_schluessel()
{
    return array('tts', 'ansage_regeln', 'ansage_haken', 'meldung', 'ansage_token_herkunft', 'ansage_aus_datei');
}

/** Die Vorgaben: nie gesetzt = ab Werk EIN. Ein gespeicherter Block bleibt, auch 'aus'. */
function marstek_ansage_vorgaben()
{
    return array('tts' => ansage_werk_block(), 'ansage_regeln' => ansage_regeln_vorgaben(), 'ansage_haken' => array('ausfall' => 1, 'sollwert' => 0), 'meldung' => meld_vorgaben(marstek_meld_haken_vorgabe(), marstek_meld_haken_vorgabe()), 'ansage_token_herkunft' => array(), 'ansage_aus_datei' => 0);
}

/** Wertpruefung fuer die Sprachansagen: null = nicht meine Schluessel, sonst tauglich ja/nein. */
function marstek_ansage_wert($k, $w)
{
    if (!in_array((string) $k, marstek_ansage_schluessel(), true)) { return null; }
    if ((string) $k === 'meldung') { return !meld_block_pruefen($w, marstek_ansage_anlaesse()); }     // 1.1.41
    $g = '';
    switch ((string) $k) {
        case 'tts':
            return is_array($w) && ansage_wert_pruefen($w, $g, marstek_ansage_modi()) !== null;
        case 'ansage_regeln':
            return is_array($w) && ansage_regeln_wert($w, $g) !== null;
        case 'ansage_haken':
            if (!is_array($w)) { return false; }
            foreach ($w as $a => $v) {
                if (!array_key_exists($a, array('ausfall' => 1, 'sollwert' => 0)) || !in_array($v, array(0, 1, '0', '1'), true)) { return false; }
            }
            return true;
        case 'ansage_token_herkunft':
            return is_array($w);
        case 'ansage_aus_datei':
            return in_array($w, array(0, 1, '0', '1'), true);
    }
    return false;
}

/**
 * Die Hauptkonfiguration. Liegt eine ansage.json aus einer Probe vom 01.11., wird sie EINMAL uebernommen (Vermerk ansage_aus_datei) und bleibt liegen.
 */
function marstek_ansage_cfg()
{
    $c = marstek_config();
    if (empty($c['ansage_aus_datei'])) {
        $f = rtrim(dirname(marstek_paths()['config']), '/') . '/ansage.json';
        if (is_file($f)) {
            $d = json_decode((string) @file_get_contents($f), true);
            if (is_array($d)) {
                foreach (array('tts', 'ansage_regeln', 'ansage_haken', 'ansage_token_herkunft') as $k) {
                    if (array_key_exists($k, $d) && marstek_ansage_wert($k, $d[$k]) === true) { $c[$k] = $d[$k]; }
                }
            }
            $c['ansage_aus_datei'] = 1;
            marstek_ansage_cfg_schreiben($c);
        }
    }
    return $c;
}

function marstek_ansage_cfg_schreiben(array $cfg)
{
    return marstek_cfg_schreiben($cfg);
}

/** Die Ausgabearten dieser Linie. */
function marstek_ansage_modi()
{
    return array_values(array_diff(ansage_modi(), array('audioserver')));
}

/** Der Block tts: gespeichert bleibt, auch 'aus'; ungueltig gilt als 'aus'. */
function marstek_tts($cfg = null)
{
    if ($cfg === null) { $cfg = marstek_ansage_cfg(); }
    return ansage_block_oder_aus(isset($cfg['tts']) ? $cfg['tts'] : ansage_werk_block(), marstek_ansage_modi());
}

/** Der Kontext des Moduls. */
function marstek_ansage_k()
{
    $d = marstek_paths()['datadir'];
    return array(
        'port' => ansage_webport(ansage_lbhome() . '/config/system/general.json'),
        'home' => ansage_lbhome(),
        'kopf' => array('User-Agent: LoxBerry Marstek Venus'),
        'ordner' => @is_dir($d) ? $d : '',
        't' => function ($s) { return marstek_t($s); },
        'werk' => ansage_werk_modus(),
    );
}

/** Die Anlaesse: Name => Beschriftung. */
function marstek_ansage_anlaesse()
{
    return array('ausfall' => marstek_t('ANSAGEPLUGIN.L_AUSFALL'), 'sollwert' => marstek_t('ANSAGEPLUGIN.L_SOLLWERT'));
}

/** Ist der Haken dieses Anlasses gesetzt? Fehlt er, gilt die Vorgabe der Linie. */
/** 1.1.41: Will die Ansage ODER die Meldung an SignalBot diesen Anlass? So legt die Erkennung ihn fuer beide Wege hin;
 * marstek_ansage_senden() trennt sie wieder (marstek_meld_nur_ansage()). */
function marstek_ansage_anlass_an($a, $cfg = null)
{
    if ($cfg === null) { $cfg = marstek_ansage_cfg(); }
    return (marstek_ansage_anlass_sprache($a, $cfg) && ansage_hoerbar(marstek_tts($cfg), marstek_ansage_regeln($cfg), marstek_ansage_k())) || meld_anlass_an(marstek_meld_block($cfg), (string) $a);
}

/** Ist der Haken dieses Anlasses fuer die ANSAGE gesetzt? (bis 1.1.41 hiess das marstek_ansage_anlass_an()) */
function marstek_ansage_anlass_sprache($a, $cfg = null)
{
    if ($cfg === null) { $cfg = marstek_ansage_cfg(); }
    $h = (isset($cfg['ansage_haken']) && is_array($cfg['ansage_haken'])) ? $cfg['ansage_haken'] : array();
    $v = array('ausfall' => 1, 'sollwert' => 0);
    return !empty(array_key_exists($a, $h) ? $h[$a] : (isset($v[$a]) ? $v[$a] : 0));
}

/** Die Eingaben nach einer Beanstandung bis zur naechsten Seite aufheben, nie ein Sprechtoken. */
function marstek_ansage_eingaben($setzen = null)
{
    $f = marstek_paths()['datadir'] . '/ansage_eingaben.json';
    if (is_array($setzen)) {
        if (!is_dir(dirname($f))) { @mkdir(dirname($f), 0775, true); }
        @file_put_contents($f, (string) json_encode($setzen));
        @chmod($f, 0600);
        return $setzen;
    }
    $d = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
    if (is_array($d) && $d) { @file_put_contents($f, '{}'); return $d; }
    return array();
}

/** Das Formular lesen und speichern: array(gelungen, Fehlertexte, Hinweise). */
function marstek_ansage_post(array $post)
{
    $cfg = marstek_ansage_cfg();
    $k = marstek_ansage_k();
    $m = array();
    $b = array();
    $h = array();
    $neu = ansage_formular_lesen($post, marstek_tts($cfg), $m, $b, array('modi' => marstek_ansage_modi(), 'ziele' => true, 'token_vor_ort' => true, 'aus_gewinnt' => true), $k, $h);
    list($r, $hk) = ansage_regeln_formular($post, marstek_ansage_regeln($cfg), marstek_ansage_anlaesse(), $m, $b, $k);
    // 1.1.41: der Block 'Meldungen an SignalBot' (eine Beanstandung haelt das ganze Formular an, wie die Regeln)
    $meld = meld_formular_lesen($post, array_key_exists('meldung', $cfg) ? $cfg['meldung'] : null, marstek_ansage_anlaesse(), $m, $b, marstek_meld_k(), marstek_meld_haken_vorgabe());
    if ($m) {
        $t = array();
        foreach ($m as $x) { $t[] = $x['text']; }
        $e = array('_bean' => array_values($b));
        foreach ($post as $n => $w) {
            if (strncmp((string) $n, 'tts_', 4) === 0 || strncmp((string) $n, 'ansage_', 7) === 0 || strncmp((string) $n, 'meld_', 5) === 0) {
                if ((string) $n !== 'tts_alexa_token' && (string) $n !== 'tts_google_token') { $e[$n] = $w; }
            }
        }
        marstek_ansage_eingaben($e);
        return array(false, $t, array());
    }
    $cfg['tts'] = $neu;
    // 1.1.32: ein eingetipptes oder geloeschtes Sprechtoken ist nicht mehr vom Nachbarn; bis 1.1.31 ueberschrieb es der naechste Abgleich.
    $cfg['ansage_token_herkunft'] = ansage_token_herkunft_formular($post, isset($cfg['ansage_token_herkunft']) ? $cfg['ansage_token_herkunft'] : array());
    $cfg['ansage_regeln'] = $r;
    $cfg['ansage_haken'] = $hk;
    $cfg['meldung'] = $meld;
    $t = array();
    foreach ($h as $x) { $t[] = $x['text']; }
    return array(marstek_ansage_cfg_schreiben($cfg), array(), $t);
}

/** Der Abschnitt im Reiter Einstellungen, eigenes Formular. $felder: die versteckten Felder (Formularmerkmal, Reiter). Nach einer Beanstandung traegt er das Eingetippte. */
function marstek_ansage_form_html($felder)
{
    $cfg = marstek_ansage_cfg();
    $k = marstek_ansage_k();
    $e = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); };
    $ein = marstek_ansage_eingaben();
    $bean = isset($ein['_bean']) && is_array($ein['_bean']) ? $ein['_bean'] : array();
    $h = array(
        'w' => function ($n, $g) use ($ein) { return (isset($ein[$n]) && is_string($ein[$n])) ? $ein[$n] : $g; },
        'm' => function ($n) use ($bean) { return in_array($n, $bean, true) ? ' class="sm-beanstandet"' : ''; },
        'c' => function ($n, $g) use ($ein) { return $ein ? !empty($ein[$n]) : (bool) $g; },
    );
    $o = array();
    $o[] = '<h2>' . $e(marstek_t('ANSAGEPLUGIN.H')) . '</h2>';
    $o[] = '<form action="index.php" method="post" autocomplete="off">' . $felder;
    $o[] = ansage_formular_html(marstek_tts($cfg), $h + array('modi' => marstek_ansage_modi(), 'ziele' => true, 'ziele_post' => isset($ein['tts_ziel_art']) ? $ein : null), $k);
    $o[] = ansage_regeln_html(marstek_ansage_regeln($cfg), isset($cfg['ansage_haken']) && is_array($cfg['ansage_haken']) ? $cfg['ansage_haken'] : array('ausfall' => 1, 'sollwert' => 0), marstek_ansage_anlaesse(), $h + array('token_vor_ort' => true), $k);
    // 1.1.41: Statusmeldungen an SignalBot (gemeinsames Modul meldung.php), im selben Formular
    $o[] = '<h3>' . $e(marstek_t('SIGNALMELDUNG.TITEL')) . '</h3>';
    $o[] = meld_formular_html(marstek_meld_block($cfg), marstek_ansage_anlaesse(), $h, marstek_meld_k());
    list(, $meld_lage) = meld_pruefzeile(marstek_meld_block($cfg), marstek_meld_bean($cfg), marstek_meld_k());
    $o[] = '<div class="sm-hilfe">' . $e(marstek_t('SIGNALMELDUNG.F_TEST') . ' ' . $meld_lage) . '</div>';
    $o[] = '<div class="sm-knopfreihe"><button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="ansage_speichern" value="1">' . $e(marstek_t('ANSAGEPLUGIN.K_SPEICHERN')) . '</button>';
    $o[] = '<button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="ansage_test" value="1">' . $e(marstek_t('ANSAGEPLUGIN.K_TEST')) . '</button></div>';
    $o[] = '<div class="sm-knopfreihe"><button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="meld_test" value="1">' . $e(marstek_t('SIGNALMELDUNG.K_TEST')) . '</button></div>';     // 1.1.41
    $o[] = '</form>';
    $o[] = marstek_ansage_lage_html($cfg);
    return implode("\n", $o) . "\n";
}

/** Die Testansage (der Knopf spricht immer). Rueckgabe: array(gesendet, Grund). */
function marstek_ansage_test()
{
    $k = marstek_ansage_k();
    marstek_ansage_token_pflegen();
    $r = ansage_testansage(marstek_ansage_vor_ort(), $k);
    marstek_log('Testansage: ' . ansage_kurz($r));
    return array($r['stand'] === 1, $r['stand'] === 1 ? '' : ansage_kennung_text($r['kennung'], $k));
}

/* ---------------- Sprachansagen: Regeln aus dem Stamm (1.1.30, Welle S2, Stamm sprachausgabe.php 1.3.2) ----------------
 *
 * Nachtruhe, Sperre und Schalter "Ansagen aus" stehen im Stamm. Ab Werk EIN: ansage_werk_block() in den Vorgaben, also nur fuer einen
 * nie gespeicherten Block; ein gespeicherter bleibt, auch 'aus'. Ein Minutenlauf und ein Dienst sprechen nie selbst: Sie legen den Anlass
 * in <Daten>/ansage_warte.json, ein abgekoppelter Sender (php -r, eigene Sperre) spricht und wartet auf die Lautsprecher.
 */

/** So alt darf ein wartender Anlass werden (nach einem Update oder Hang wird nichts Aufgestautes angesagt). */
if (!defined('MARSTEK_ANSAGE_HOECHSTALTER')) { define('MARSTEK_ANSAGE_HOECHSTALTER', 600); }

/** Die Regeln: gespeichert und gueltig, sonst aus einer alten Einstellung dieser Linie, sonst die Vorgabe (mit Nachtruhe). */
function marstek_ansage_regeln($cfg = null)
{
    if ($cfg === null) { $cfg = marstek_ansage_cfg(); }
    $g = '';
    if (isset($cfg['ansage_regeln'])) {
        $r = ansage_regeln_wert($cfg['ansage_regeln'], $g);
        return $r === null ? ansage_regeln_vorgaben() : $r;
    }
    $r = ansage_regeln_vorgaben();
    $p = ansage_regeln_wert($r, $g);
    return $p === null ? ansage_regeln_vorgaben() : $p;
}

/** Die Warteliste unter einer Dateisperre aendern: $fn(Liste) -> array(neue Liste, Ergebnis). */
function marstek_ansage_warte($fn)
{
    $d = marstek_paths()['datadir'];
    if (!is_dir($d)) { @mkdir($d, 0775, true); }
    $h = meld_auf($d . '/ansage_warte.json');
    if ($h === null) { return null; }
    $alt = json_decode((string) stream_get_contents($h), true);
    list($neu, $erg) = call_user_func($fn, is_array($alt) ? $alt : array());
    meld_fuellen($h, $neu);
    fclose($h);
    return $erg;
}

/**
 * Anlaesse hinlegen und den Sender starten; wartet auf nichts. $l: Eintraege fuer ansage_regel_sprechen() (schluessel, text, dringend,
 * sperre_min, nur_nach). Die Schale schliesst vor dem exec jede Deskriptor-Nummer ueber 2, sonst erbte der Sender die Sperren des Rufers.
 */
function marstek_ansage_legen(array $l, $jetzt = null)
{
    if (!$l) { return 'nichts'; }
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    marstek_ansage_warte(function ($alt) use ($l, $jetzt) {
        foreach ($l as $e) { $alt[] = $e + array('zeit' => $jetzt); }
        return array(array_slice($alt, -50), null);
    });
    $php = (defined('PHP_BINARY') && PHP_BINARY !== '' && is_executable(PHP_BINARY) && stripos(basename(PHP_BINARY), 'php') === 0 && stripos(basename(PHP_BINARY), 'fpm') === false) ? PHP_BINARY : 'php';
    $befehl = 'for f in /proc/$$/fd/*; do n=${f##*/}; [ "$n" -gt 2 ] 2>/dev/null && eval "exec $n>&-"; done; '
            . 'exec ' . escapeshellarg($php) . ' -r ' . escapeshellarg('chdir(dirname($argv[1])); $_SERVER["SCRIPT_FILENAME"] = $_SERVER["PHP_SELF"] = $argv[1]; require $argv[1]; marstek_ansage_senden();') . ' -- ' . escapeshellarg(__FILE__);
    $aus = array();
    $rc = 1;
    @exec('bash -c ' . escapeshellarg($befehl) . ' </dev/null >/dev/null 2>&1 &', $aus, $rc);
    return $rc === 0 ? 'gestartet' : 'kein_start';
}

/** Das Sprechtoken aus Alexa-NG und Chromecast4lox uebernehmen (Stamm 1.3.1). Schreibt NUR bei einer Aenderung, nennt nie das Token. */
function marstek_ansage_token_pflegen($cfg = null)
{
    if ($cfg === null) { $cfg = marstek_ansage_cfg(); }
    list($neu, $her2, $g) = ansage_token_abgleich(marstek_tts($cfg), isset($cfg['ansage_token_herkunft']) ? $cfg['ansage_token_herkunft'] : array(), marstek_ansage_k());
    if (!$g) { return false; }
    $cfg = marstek_ansage_cfg();
    $cfg['tts'] = $neu;
    $cfg['ansage_token_herkunft'] = $her2;
    if (!marstek_ansage_cfg_schreiben($cfg)) { return false; }
    marstek_log('Ansage: Sprechtoken uebernommen (' . implode(', ', $g) . ').');
    return true;
}

/** Der Block fuer Testansage und Pruefzeile: uebernommene Token aufgeloest. Nur im Speicher. */
function marstek_ansage_vor_ort($cfg = null)
{
    if ($cfg === null) { $cfg = marstek_ansage_cfg(); }
    return ansage_tafel_einreihen(ansage_token_fuer_lauf(marstek_tts($cfg), isset($cfg['ansage_token_herkunft']) ? $cfg['ansage_token_herkunft'] : array(), marstek_ansage_k()), marstek_ansage_regeln($cfg), marstek_ansage_k(), true);     // Stamm 1.4.0: die Tafel, wenn sie bereitsteht
}

/** Der Block fuer die Pruefzeile: nur die eingerichteten Ziele; ist keines eingerichtet, sagt die Zeile "aus" statt eines Kreuzes. */
function marstek_ansage_pruefblock($cfg = null)
{
    if ($cfg === null) { $cfg = marstek_ansage_cfg(); }
    $t = marstek_tts($cfg);
    if ($t['mode'] === 'aus') { return $t; }
    list($b) = ansage_ziele_bereit(marstek_ansage_vor_ort($cfg), marstek_ansage_k());
    if ($b === null) { $t['mode'] = 'aus'; return $t; }
    return $b;
}

/** Die Lage im Reiter Test: Ziele, Nachtruhe, Schalter. Nur im geoeffneten Reiter (der Schalter fragt den Broker). */
function marstek_ansage_lage_html($cfg = null)
{
    if ($cfg === null) { $cfg = marstek_ansage_cfg(); }
    $k = marstek_ansage_k();
    $o = array();
    foreach (ansage_regel_lage(marstek_tts($cfg), marstek_ansage_regeln($cfg), $k, true) as $z) {
        $o[] = '<div class="sm-hilfe">' . htmlspecialchars((string) $z[1], ENT_QUOTES, 'UTF-8') . '</div>';
    }
    return implode("\n", $o) . "\n";
}

/** Die Felder der Regeln fuer die Einmalmeldung (X-2). */
function marstek_ansage_regel_felder(array $anlaesse = array())
{
    return ansage_regeln_x2_felder($anlaesse);
}

/**
 * Im Vorgang sprechen, wo der Rufer das Ergebnis braucht (Antwort an Loxone, Befehl): Regeln aus dem Stamm mit "dringend, ohne Sperre" - es zaehlt nur der Schalter.
 * Schalter gesetzt: stand -1, Kennung SCHALTER. Nichts bereit oder Original-Audioserver: wie bisher ansage_sprechen(), damit die Antwort sagt, was fehlt.
 */
function marstek_ansage_direkt($text, array $e = array(), $tts = null)
{
    $conf = marstek_ansage_cfg();
    $k = marstek_ansage_k();
    $t = $tts === null ? marstek_tts($conf) : $tts;
    $a = ansage_regel_sprechen(array($e + array('schluessel' => 'direkt', 'text' => (string) $text, 'dringend' => true, 'sperre_min' => 0)), $t, marstek_ansage_regeln($conf), $k);
    if ($a['r'] !== null) { return $a['r']; }
    if ($a['regel'] === 'SCHALTER') {
        return array('stand' => -1, 'kennung' => 'SCHALTER', 'art' => isset($t['mode']) ? (string) $t['mode'] : '-', 'http' => 0, 'zeile' => '', 'zeichen' => 0);
    }
    return ansage_sprechen((string) $text, $t, $k);
}

/**
 * Der Sender: eigene Sperre, nimmt die Warteliste und spricht nach den Regeln. "aus" und "kein Ziel eingerichtet" hinterlassen keine Zeile;
 * ein gescheitertes Ziel genau eine je Aenderung (ab Werk EIN darf kein Protokoll vollaufen). Text und Token stehen nie im Protokoll.
 */
function marstek_ansage_senden($jetzt = null, $noch = 20)
{
    $d = marstek_paths()['datadir'];
    if (!is_dir($d)) { @mkdir($d, 0775, true); }
    $fh = @fopen(meld_ort($d . '/ansage_senden.lock'), 'c');
    if ($fh === false || !flock($fh, LOCK_EX | LOCK_NB)) { return 'laeuft'; }
    $erg = 'nichts';
    $l = marstek_ansage_warte(function ($alt) { return array(array(), $alt); });
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    $frisch = array();
    foreach (is_array($l) ? $l : array() as $e) {
        if (is_array($e) && isset($e['zeit']) && $jetzt - (int) $e['zeit'] <= MARSTEK_ANSAGE_HOECHSTALTER) { $frisch[] = $e; }
    }
    $frisch = meld_ueberholt($frisch);
    if ($frisch) {
        $conf = marstek_ansage_cfg();
        marstek_ansage_token_pflegen($conf);
        $conf = marstek_ansage_cfg();
        marstek_meld_senden($frisch, $conf);     // 1.1.41: dieselben Anlaesse an SignalBot (eigene Haken)
        $frisch = marstek_meld_nur_ansage($frisch, $conf);     // die Ansage nur mit ihrem eigenen Haken
        $a = ansage_regel_sprechen($frisch, marstek_tts($conf), marstek_ansage_regeln($conf), marstek_ansage_k());
        $erg = $a['regel'] !== '' ? $a['regel'] : 'gesprochen';
        if ($a['r'] !== null) {
            $merk = $d . '/ansage_lage.txt';
            $lage = $a['r']['stand'] === 1 ? 'gesprochen' : ansage_kurz($a['r']);
            if ($a['r']['stand'] === 1 || (string) @file_get_contents($merk) !== $lage) { marstek_log('Ansage: ' . ansage_regel_kurz($a)); }
            @file_put_contents($merk, $lage);
        } elseif (!in_array($a['regel'], array('AUS', 'KEIN_ZIEL', 'KEIN_TEXT'), true)) {     // KEIN_TEXT: alles war nur fuer SignalBot
            marstek_log('Ansage entfaellt: ' . ansage_regel_kurz($a));
        }
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    // was waehrend des Sendens dazukam, traf auf die Sperre
    if ($noch > 0 && marstek_ansage_warte(function ($alt) { return array($alt, count($alt)); })) { marstek_ansage_senden($jetzt, $noch - 1); }
    return $erg;
}

/** Liegt, solange ein Ausfall gemeldet ist: im Datenordner, damit ein Neustart ihn nicht noch einmal meldet. Inhalt 0: die Benachrichtigung war aus. */
function marstek_ausfall_merker($dev) {
    return marstek_datadir() . '/ausfall_gemeldet_dev' . (int) $dev;
}

/** Gemeldet wird nach 'melden_ab' Fehlschlaegen UND der Frist des Healthchecks, nicht waehrend des Hochfahrens. Ist kein Weg
 *  eingeschaltet, faellt der Stand still zurueck, und die Frist beginnt mit dem Einschalten. */
function marstek_ausfall_zaehlen($dev, $fehlschlag) {
    $cfg = marstek_config();
    $f = marstek_tmpdir() . '/ausfall_dev' . (int) $dev . '.json';
    $s = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
    if (!is_array($s)) { $s = array('folge' => 0, 'gemeldet' => 0, 'heute' => 0, 'tag' => '', 'letzter' => 0); }
    if ((string) $s['tag'] !== date('Ymd')) { $s['tag'] = date('Ymd'); $s['heute'] = 0; }
    $ab = max(1, (int) $cfg['melden_ab']);
    $d = marstek_dev($dev);
    $name = $d ? $d['name'] : ('Geraet ' . (int) $dev);
    $merker = marstek_ausfall_merker($dev);
    $gemerkt = meld_merker_lesen($merker);
    $jetzt = time();
    $lage = isset($s['lage']) && is_array($s['lage']) ? $s['lage'] : array('z' => 0, 's' => 0, 'g' => 0);
    if ($gemerkt !== '' || !empty($s['gemeldet'])) { $lage = array('z' => 1, 's' => $jetzt, 'g' => 1); }
    if ($fehlschlag) {
        if ((int) $s['folge'] === 0) { $s['heute'] = (int) $s['heute'] + 1; $s['letzter'] = $jetzt; }
        $s['folge'] = (int) $s['folge'] + 1;
    } else {
        $s['folge'] = 0;
    }
    $reif = $s['folge'] >= $ab && !meld_anlauf(0, GESUND_HOCHFAHREN);
    $an = marstek_ansage_anlass_an('ausfall');
    $will = $an || !empty($cfg['melden_ein']);
    list($s['lage'], $tat) = meld_flanke($lage, $will ? $fehlschlag : null, $reif ? marstek_mess_frist($cfg) : PHP_INT_MAX,
        $jetzt, max(600, 3 * (int) $cfg['cache_sec']));
    $s['gemeldet'] = (int) $s['lage']['g'] === 1 ? 1 : 0;
    marstek_write_json($f, $s);
    if ($s['gemeldet'] && $tat !== 'stoerung' && $gemerkt === '') { meld_merker_schreiben($merker, '1'); }
    if (!$will && $gemerkt !== '') { meld_merker_schreiben($merker, ''); }
    $offen = marstek_meld_nachholen('ausfall|' . (int) $dev, !$an || !$fehlschlag || !$s['gemeldet'] ? 0 : ($tat === 'stoerung' ? 2 : 1), $jetzt);
    if ($tat === 'stoerung') {
        $devs = marstek_devices();
        $weg = array_filter(marstek_geraete_lage($devs, marstek_mess_frist($cfg)), function ($g) { return $g['art'] === 'stumm' || $g['art'] === 'verworfen'; });
        $gesagt = marstek_melden(count($weg) < count($devs) ? 4 : 3, $name . ' antwortet seit ' . $s['folge'] . ' Abfragen nicht mehr.');
        meld_merker_schreiben($merker, $gesagt ? '1' : '0');
    } elseif ($tat === 'wieder') {
        meld_merker_schreiben($merker, '');
        if ($gemerkt !== '0') { marstek_melden(6, $name . ' antwortet wieder.'); }
        if ($an) {     // nur, wenn der Ausfall gesprochen hat
            marstek_ansage_legen(array(array('schluessel' => 'wieder|' . (int) $dev, 'text' => sprintf(marstek_t('ANSAGEPLUGIN.SATZ_WIEDER'), $name), 'nur_nach' => 'ausfall|' . (int) $dev)));
        }
    }
    if ($an && ($tat === 'stoerung' || $offen !== '')) {
        marstek_ansage_legen(array(array('schluessel' => 'ausfall|' . (int) $dev, 'text' => sprintf(marstek_t('ANSAGEPLUGIN.SATZ_AUSFALL'), $name)) + ($offen !== '' ? array('weg' => $offen) : array())));
    }
}

/** Fiel eine Stoerung in die Sperre und haelt sie an: die Wege, auf denen sie jetzt noch einmal zu legen ist (meld_nachholen()). */
function marstek_meld_nachholen($s, $stand, $jetzt)
{
    if (!function_exists('meld_nachholen')) { return ''; }
    $d = marstek_paths()['datadir'];
    return meld_nachholen($s, $stand, $jetzt, $d, function () use ($d, $s) {
        $c = marstek_ansage_cfg();
        $a = (string) strtok($s, '|:');
        return array('block' => marstek_meld_block($c), 'm' => marstek_meld_block($c)['sperre_min'], 'a' => marstek_ansage_regeln($c)['sperre_min'], 'ordner' => $d,
            'ansage' => marstek_ansage_anlass_sprache($a, $c) && ansage_hoerbar(marstek_tts($c), marstek_ansage_regeln($c), marstek_ansage_k()));
    });
}

/** Ausfallzahlen eines Geraets: array(folge, heute, letzter). */
function marstek_ausfall_stand($dev) {
    $f = marstek_tmpdir() . '/ausfall_dev' . (int) $dev . '.json';
    $s = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
    if (!is_array($s)) { return array('folge' => 0, 'heute' => 0, 'letzter' => 0); }
    if (isset($s['tag']) && (string) $s['tag'] !== date('Ymd')) { $s['heute'] = 0; }
    return array('folge' => (int) $s['folge'], 'heute' => (int) $s['heute'],
                 'letzter' => (int) (isset($s['letzter']) ? $s['letzter'] : 0));
}

/* ---------------- Herzschlag des Minutentakts ----------------
 *
 * Alles, was ZWEI Momentaufnahmen braucht, ist aus einem Seitenaufruf
 * grundsaetzlich nicht erreichbar. Ohne diese Datei ist ein toter Cron von
 * einem ruhigen Haus nicht zu unterscheiden: der Zwischenspeicher liefert
 * weiter alte Werte, und ein virtueller Eingang behaelt bei
 * Nichterreichbarkeit ohnehin seinen letzten Wert.
 *
 * Der Zaehler laeuft 0..999 um. Loxone braucht einen Wert, der sich
 * ZUVERLAESSIG aendert, um eine Aenderungsueberwachung darauf zu setzen -
 * ein Zeitstempel allein reicht dafuer nicht, weil er im Broker stehenbleibt.
 *
 * Ablage in data/, nicht in log/: Letzteres ist auf dem LoxBerry eine
 * Ramdisk. Eine Zweitschrift braucht es nicht - der Herzschlag ist neu
 * erzeugbar.
 */
function marstek_herzschlag() {
    $f = marstek_datadir() . '/herzschlag.json';
    $s = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
    $z = is_array($s) && isset($s['zaehler']) ? ((int) $s['zaehler'] + 1) % 1000 : 0;
    marstek_write_json($f, array('zaehler' => $z, 'ts' => time()));
    return $z;
}

/** Wann lief der Minutentakt zuletzt? array(zaehler, ts). ts = 0 heisst: noch nie. */
function marstek_herzstand() {
    $f = marstek_datadir() . '/herzschlag.json';
    $s = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
    if (!is_array($s) || !isset($s['ts'])) {
        return array('zaehler' => -1, 'ts' => 0);
    }
    return array('zaehler' => (int) $s['zaehler'], 'ts' => (int) $s['ts']);
}

/* ---------------- Benachrichtigungszentrum des LoxBerry ----------------
 *
 * notify_ext() erzeugt den roten Punkt am Plugin-Symbol auf der Startseite.
 * Die Wache auf function_exists() gehoert dazu: die Funktion steckt in einer
 * Bibliothek, die nicht jede LoxBerry-Fassung gleich bestueckt, und ein @
 * hilft gegen "undefined function" nicht.
 *
 * Schwere nach der LoxBerry-Skala: 3 Fehler, 4 Warnung, 5 in Ordnung,
 * 6 Hinweis.
 *
 * Ab Werk AUS. Wer das Plugin aktualisiert, soll nicht ungefragt Meldungen
 * bekommen, die er nie bestellt hat. Protokolliert wird trotzdem - eine
 * Meldung, die nicht hinausgeht, ist kein Grund, sie auch nicht
 * aufzuschreiben.
 */
function marstek_melden($schwere, $text, $schalter = 'melden_ein') {
    // $schalter: die Schreiber-Wache meldet nur mit ihrem eigenen Schalter
    // (wache_lb_melden, ab Werk aus) - wer melden_ein fuer Stoerungen gesetzt
    // hat, bekommt nach dem Update keine neue Art Meldung ungefragt.
    $cfg = marstek_config();
    if (empty($cfg[$schalter])) {
        return false;
    }
    $p = marstek_paths();
    if ($p['lbhome'] !== '' && !function_exists('notify_ext')) {
        $lib = $p['lbhome'] . '/libs/phplib/loxberry_log.php';
        if (is_file($lib)) { require_once $lib; }
    }
    marstek_log('Meldung (' . (int) $schwere . '): ' . $text);
    if (!function_exists('notify_ext')) {
        return false;   // kein Bedienelement ohne Wirkung: es wird protokolliert, nicht behauptet
    }
    /* bis 1.1.29: das erste Laden des SDK laeuft hier im Bereich dieser Funktion, loxberry_system.php setzt dabei $p (Zeile 18). Danach war $p['plugin'] leer,
     * notify_ext() verwarf die Meldung ("Notification: Missing parameters" auf stderr), und im Cron war es immer das erste Laden. */
    $p = marstek_paths();
    $ordner = $p['plugin'];
    return meld_glocke(array(
        'PACKAGE'  => $ordner,
        'NAME'     => 'Marstek Venus E',
        'MESSAGE'  => (string) $text,
        'SEVERITY' => (int) $schwere,
    ), $p['datadir']);
}

/**
 * Die Speicher nach dem Alter ihrer letzten echten Messung (der letzte Versuch allein zaehlt nicht), fuer
 * marstek_befund() und marstek_gesund_lage(): Liste aus array(name, alter, art), alter -1 = noch keine Messung.
 * art: gut, wackelig (letzter Versuch vergeblich), stumm, verworfen (antwortet, aber die id passt nicht).
 */
function marstek_geraete_lage(array $devs, $frist = MARSTEK_MESS_SCHRANKE) {
    $aus = array();
    foreach ($devs as $n => $d) {
        $c = marstek_paths()['tmp'] . '/status_dev' . $n . '.json';
        $st = is_file($c) ? json_decode((string) @file_get_contents($c), true) : null;
        $mess = (is_array($st) && isset($st['mess'])) ? (int) $st['mess'] : 0;
        $vts = (is_array($st) && isset($st['verworfen_ts'])) ? (int) $st['verworfen_ts'] : 0;
        $alter = $mess > 0 ? time() - $mess : -1;
        if ($alter < 0 || $alter > $frist) {
            $art = ($vts > $mess && time() - $vts <= $frist) ? 'verworfen' : 'stumm';
        } else {
            $art = empty($st['ok']) ? 'wackelig' : 'gut';
        }
        $aus[] = array('name' => $d['name'], 'alter' => $alter, 'art' => $art);
    }
    return $aus;
}

/* ---------------- Der Gesamtbefund im Reiter Test ----------------
 *
 * Rueckgabe: array(schwere, text). Schwere nach der LoxBerry-Skala:
 * 3 Fehler, 4 Warnung, 5 in Ordnung, 6 Hinweis.
 */
function marstek_befund() {
    // O8 (30.09.2026): die Saetze kommen aus der Sprachdatei (BEFUND.*). Bis
    // 1.1.17 standen sie hier deutsch, zum Teil in Umschrift, und die englische
    // Oberflaeche zeigte sie so.
    $zustand = marstek_config_zustand();
    if ($zustand === 'kaputt') {
        return array('schwere' => 3, 'text' => marstek_t('BEFUND.KAPUTT'));
    }
    if ($zustand === 'fehlt' || $zustand === 'leer') {
        return array('schwere' => 4, 'text' => marstek_t('BEFUND.NICHT_EINGERICHTET'));
    }
    // BERICHTIGT 04.09.2026: 'zweitschrift' fiel bis 1.1.4 durch und wurde wie
    // 'ok' behandelt. Zwei Verbraucher derselben Funktion duerfen nicht
    // verschieden urteilen.
    if ($zustand === 'zweitschrift') {
        return array('schwere' => 4, 'text' => marstek_t('BEFUND.ZWEITSCHRIFT'));
    }
    $devs = marstek_devices();
    if (!$devs) {
        return array('schwere' => 4, 'text' => marstek_t('BEFUND.KEIN_SPEICHER'));
    }
    // Ueber einen Takt, der gar nicht laeuft, wird kein Geraeteurteil gefaellt:
    // die Zwischenspeicher waeren dann ohnehin alt.
    $h = marstek_herzstand();
    if ($h['ts'] <= 0) {
        return array('schwere' => 4, 'text' => marstek_t('BEFUND.TAKT_NIE'));
    }
    if (time() - $h['ts'] > MARSTEK_TAKT_SCHRANKE) {
        return array('schwere' => 3, 'text' => sprintf(marstek_t('BEFUND.TAKT_STEHT'),
            (int) round((time() - $h['ts']) / 60)));
    }
    $stumm = array();
    $wackelig = array();
    $verworfen = array();
    foreach (marstek_geraete_lage($devs, marstek_mess_frist(marstek_config())) as $g) {
        $seit = $g['alter'] < 0 ? '' : ' (' . sprintf(marstek_t('BEFUND.SEIT_S'), $g['alter']) . ')';
        if ($g['art'] === 'verworfen') {
            $verworfen[] = $g['name'] . $seit;
        } elseif ($g['art'] === 'stumm') {
            $stumm[] = $g['name'] . $seit;
        } elseif ($g['art'] === 'wackelig') {
            $wackelig[] = $g['name'] . ' (' . sprintf(marstek_t('BEFUND.LETZTE_VOR_S'), $g['alter']) . ')';
        }
    }
    if ($stumm || $verworfen) {
        $mv_teile = array();
        if ($stumm) {
            $mv_teile[] = sprintf(marstek_t(count($stumm) === count($devs)
                ? 'BEFUND.KEINER_ANTWORTET' : 'BEFUND.NICHT_ERREICHBAR'), implode(', ', $stumm));
        }
        if ($verworfen) {
            $mv_teile[] = sprintf(marstek_t('BEFUND.VERWORFEN'), implode(', ', $verworfen));
        }
        return array('schwere' => 3, 'text' => implode(' ', $mv_teile));
    }
    if ($wackelig) {
        return array('schwere' => 5, 'text' => sprintf(marstek_t('BEFUND.WACKELIG'), count($devs),
            implode(', ', $wackelig)));
    }
    return array('schwere' => 5, 'text' => sprintf(marstek_t('BEFUND.OK'), count($devs)));
}

/** Fakten fuer den Healthcheck; Rueckgabe siehe Kopf von gesund.php. Laeuft mit marstek_nur_lesen (bin/gesund_linie.php). */
function marstek_gesund_lage() {
    $p = marstek_paths();
    $cfg = marstek_config();
    $devs = marstek_devices();
    $alter = -1;
    // Einstellungen ohne Aktionstoken ersetzt der naechste Lauf durch die Zweitschrift: nur eine Warnung.
    $zweit = marstek_config_zustand() === 'zweitschrift';
    $b = array($zweit ? array(4, gesund_t('KONFIG')) : null);
    if (!$devs && !$zweit) {
        $b[] = gesund_b_einrichten(marstek_t('GESUND.KEIN_SPEICHER'));
    }
    if ($devs) {
        $lauf = is_dir($p['datadir']) ? (int) marstek_herzstand()['ts'] : 0;   // marstek_datadir() legte den Ordner an
        $takt = gesund_b_alter('LAUF', $lauf > 0 ? max(0, time() - $lauf) : -1, MARSTEK_TAKT_SCHRANKE);
        $b[] = $takt;
        $frist = marstek_mess_frist($cfg);
        $an = gesund_laufzeit();
        $jung = ($an >= 0 && $an <= $frist) || gesund_dateialter($p['config']) <= $frist;
        $weg = array('stumm' => array(), 'verworfen' => array());
        foreach ($takt === null ? marstek_geraete_lage($devs, $frist) : array() as $g) {
            if ($g['alter'] < 0 && $jung) {
                $b[] = gesund_b_alter('MESSUNG', -1, $frist);
            } elseif (isset($weg[$g['art']])) {
                $weg[$g['art']][] = $g['name'] . ($g['alter'] < 0 ? '' : ' (' . sprintf(marstek_t('GESUND.SEIT'), gesund_dauer($g['alter'])) . ')');
            } else {
                $alter = max($alter, $g['alter']);
            }
        }
        $alle = count($weg['stumm']) + count($weg['verworfen']) === count($devs);
        $stufe = $an >= 0 && $an < GESUND_HOCHFAHREN ? 6 : ($alle ? 3 : 4);
        if ($weg['stumm']) {
            $b[] = array($stufe, sprintf(marstek_t(count($weg['stumm']) === count($devs)
                ? 'BEFUND.KEINER_ANTWORTET' : 'BEFUND.NICHT_ERREICHBAR'), implode(', ', $weg['stumm'])));
        }
        if ($weg['verworfen']) {
            $b[] = array($stufe, sprintf(marstek_t('BEFUND.VERWORFEN'), implode(', ', $weg['verworfen'])));
        }
    }
    $mqtt = !empty($cfg['mqtt_enabled']);
    return array('bereit' => (bool) $devs, 'befunde' => $b, 'gut' => gesund_gut('MESSUNG', $alter),
        'mqtt' => $mqtt ? 'udp' : '', 'haken' => $mqtt ? marstek_v2_haken_soll() : null);
}

/* ---------------- SOC-Tagesverlauf (History) ---------------- */

/**
 * Messpunkt anhaengen (max. alle 240 s ein Punkt; Aufbewahrung einstellbar).
 *
 * NUR AUS DEM MINUTENTAKT. Bis 1.0.16 schrieb auch der Miniserver-Endpunkt
 * hier mit - er ruft marstek_status(), und die rief diese Funktion. Das sind
 * rund 360 Schreibvorgaenge je Tag und Geraet auf die SPEICHERKARTE, ausgeloest
 * von einem Aufruf, der nur lesen sollte. Der Zwischenspeicher unter /tmp ist
 * eine Ramdisk und kostet nichts; data/ ist es nicht.
 *
 * Der Takt ruft marstek_status() ohnehin jede Minute - der Verlauf fuellt sich
 * also unveraendert, nur eben aus der Stelle, die dafuer da ist.
 */
function marstek_history_add($dev, $soc, $batp) {
    if (empty($GLOBALS['marstek_ist_takt'])) {
        return;
    }
    $cfg = marstek_config();
    $dir = marstek_datadir();
    $f = $dir . '/history_dev' . (int) $dev . '_' . date('Ymd') . '.csv';
    $stamp = marstek_tmpdir() . '/hist_ts_dev' . (int) $dev;
    $last = is_file($stamp) ? (int) file_get_contents($stamp) : 0;
    if (time() - $last < 240) {
        return;
    }
    @file_put_contents($f, time() . ';' . $soc . ';' . $batp . "\n", FILE_APPEND);
    @file_put_contents($stamp, (string) time());
    if (rand(0, 50) === 0) { // Aufraeumen gelegentlich
        $tage = max(1, min(365, (int) $cfg['verlauf_tage']));
        // Seit 30.09.2026 auch die .alt einer ausgetragenen Geraetenummer (C13).
        foreach (array_merge(glob($dir . '/history_dev*_*.csv') ?: array(),
                             glob($dir . '/history_dev*_*.csv.alt') ?: array()) as $old) {
            if (time() - (int) filemtime($old) > $tage * 86400) {
                @unlink($old);
            }
        }
    }
}

/** Messpunkte eines Tages lesen: Array von [ts, soc, batp]. $day = 'Ymd' (Standard heute). */
function marstek_history_read($dev, $day = '') {
    if ($day === '') {
        $day = date('Ymd');
    }
    $f = marstek_datadir() . '/history_dev' . (int) $dev . '_' . preg_replace('/\D/', '', $day) . '.csv';
    $out = array();
    if (is_file($f)) {
        foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: array() as $line) {
            $c = explode(';', $line);
            if (count($c) >= 2) {
                $out[] = array((int) $c[0], (float) $c[1], isset($c[2]) ? (float) $c[2] : 0);
            }
        }
    }
    return $out;
}

/** Welche Tage liegen fuer dieses Geraet vor? Neueste zuerst, als 'Ymd'. */
function marstek_history_tage($dev) {
    $out = array();
    foreach (glob(marstek_datadir() . '/history_dev' . (int) $dev . '_*.csv') ?: array() as $f) {
        if (preg_match('/_(\d{8})\.csv$/', $f, $m)) {
            $out[] = $m[1];
        }
    }
    rsort($out);
    return $out;
}

/**
 * Kennzahlen eines Tages aus dem Verlauf.
 *
 * Der Verlauf liegt ohnehin da und wurde bisher nur fuer das Bild benutzt.
 * Ein leerer Tag liefert KEINE Nullen, sondern ok=0 - eine 0 als
 * Tagestiefstwert waere eine stille Falschaussage.
 */
function marstek_history_kennzahlen($dev, $day = '') {
    $p = marstek_history_read($dev, $day);
    if (count($p) < 2) {
        return array('ok' => 0, 'n' => count($p), 'socmin' => 0, 'socmax' => 0, 'hub' => 0);
    }
    $min = 101.0; $max = -1.0;
    foreach ($p as $x) {
        if ($x[1] < $min) { $min = $x[1]; }
        if ($x[1] > $max) { $max = $x[1]; }
    }
    return array('ok' => 1, 'n' => count($p), 'socmin' => round($min, 1),
                 'socmax' => round($max, 1), 'hub' => round($max - $min, 1));
}

/* ---------------- Sollwert / Modus ---------------- */

/** Merker des zuletzt ANGENOMMENEN Sollwerts: array(p, t, ts). */
function marstek_soll_lesen($dev = 1) {
    $f = marstek_tmpdir() . '/passive_dev' . (int) $dev . '.json';
    $s = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
    if (is_array($s) && isset($s['ts'])) {
        return array('p' => isset($s['p']) ? (int) $s['p'] : null,
                     't' => (int) $s['t'], 'ts' => (int) $s['ts']);
    }
    // Fassungen bis 1.0.16 legten hier eine reine Zahlendatei ohne Endung ab.
    // Sie traegt nur den Zeitpunkt - der Wert ist verloren, aber der
    // Auto-Fallback soll nach dem Update nicht neu anlaufen.
    $alt = marstek_tmpdir() . '/passive_dev' . (int) $dev;
    if (is_file($alt)) {
        $t = (int) @file_get_contents($alt);
        if ($t > 0) { return array('p' => null, 't' => 0, 'ts' => $t); }
    }
    return array('p' => null, 't' => 0, 'ts' => 0);
}

/** Restzeit bis zum Auto-Fallback in Sekunden. -1 = aus, -2 = kein Passivbetrieb. */
function marstek_fallback_rest($dev = 1) {
    $cfg = marstek_config();
    $min = (int) $cfg['fallback_min'];
    if ($min <= 0) { return -1; }
    $s = marstek_soll_lesen($dev);
    if ($s['ts'] <= 0) { return -2; }
    return max(0, $min * 60 - (time() - $s['ts']));
}

/**
 * Schutzschwellen pruefen. Rueckgabe: '' = frei, sonst der Grund.
 *
 * NUR bewerten, was gemessen vorliegt: ein fehlender oder alter Messwert
 * erzeugt keine Sperre und auch keine Freigabe. Ab Werk ist die Pruefung aus.
 */
function marstek_schutz_pruefen($p, $dev = 1) {
    $cfg = marstek_config();
    if (empty($cfg['schutz_ein']) || (int) $p === 0) {
        return '';
    }
    $cache = marstek_tmpdir() . '/status_dev' . (int) $dev . '.json';
    $st = is_file($cache) ? json_decode((string) @file_get_contents($cache), true) : null;
    if (!is_array($st) || empty($st['mess'])) {
        return '';   // nie gemessen - es wird nicht geraten
    }
    /* BERICHTIGT 04.09.2026 - JE FELD, nicht fuer den ganzen Datensatz.
     *
     * Bis 1.1.4 fragte diese Funktion nur, OB ueberhaupt je gemessen wurde.
     * Zusammen mit dem halben Abruf (siehe marstek_status()) hiess das:
     * ein verlorenes UDP-Paket setzte temp auf 0, und die Vorgabe
     * temp_min = 0 sperrte daraufhin jeden Ladebefehl. Gemessen an 1.1.4:
     *
     *     halber Abruf -> TEMP=0.0, dann Schutz bei p=+800: 'TEMP_MIN'
     *
     * Der Kopfkommentar dieser Funktion hat das immer schon anders
     * versprochen: "ein fehlender oder alter Messwert erzeugt keine Sperre
     * und auch keine Freigabe".
     */
    $fz = isset($st['feldzeit']) && is_array($st['feldzeit']) ? $st['feldzeit'] : array();
    $frisch = function ($feld) use ($fz, $st) {
        // Ohne 'feldzeit' (Zwischenspeicher aus 1.1.4 oder aelter) gilt der
        // gemeinsame Zeitpunkt - so verhaelt es sich wie bisher, statt nach
        // einem Update stumm gar nicht mehr zu schuetzen.
        $t = array_key_exists($feld, $fz) ? (int) $fz[$feld] : (int) $st['mess'];
        return $t > 0 && time() - $t <= 900;
    };
    $temp = (float) $st['temp'];
    $soc = (float) $st['soc'];
    if ($frisch('temp') && $temp >= (float) $cfg['temp_max']) {
        return 'TEMP_MAX';
    }
    if ($p > 0 && $frisch('temp') && $temp <= (float) $cfg['temp_min']) {
        return 'TEMP_MIN';
    }
    if ($p > 0 && $frisch('soc') && $soc >= (float) $cfg['soc_max']) {
        return 'SOC_MAX';
    }
    if ($p < 0 && $frisch('soc') && $soc <= (float) $cfg['soc_min']) {
        return 'SOC_MIN';
    }
    return '';
}

/* ---------------- Dauerhafte Ereignisse (neu in 1.1.12) ----------------
 *
 * WARUM ES DAS GIBT. Das Protokoll unter log/plugins/<ordner>/ liegt auf einer
 * RAM-Platte (auf dem Pruefgeraet /dev/zram0), und LoxBerrys eigene
 * Protokollpflege raeumt dort auf - am 06.09.2026 um 06:13:06 und am
 * 07.09.2026 um 07:13 gemessen, beide Male war marstek.log danach fort.
 * preupgrade.sh und postupgrade.sh sichern es zwar ueber ein Update hinweg;
 * gegen die Protokollpflege und gegen einen Neustart hilft das nicht.
 *
 * Folge: was am naechsten Morgen noch nachvollziehbar sein muss, darf nicht
 * dort stehen. Diese Datei liegt in data/plugins/<ordner>.verlauf/ - auf der
 * Speicherkarte, NEBEN dem Ordner, den purge_installation bei jedem Upgrade
 * abraeumt, und damit an derselben Stelle wie Herzschlag und SOC-Verlauf.
 *
 * Was hier hineingehoert, ist ABSICHTLICH wenig: was schiefging und was das
 * Plugin von selbst dagegen getan hat. Kein zweites Protokoll - der laufende
 * Betrieb steht weiter in marstek.log. Zustandswechsel, Abrufe, Messwerte
 * gehoeren NICHT hierher; jede Zeile hier ist ein Schreibvorgang auf die
 * Karte.
 */

/** Pfad der dauerhaften Ereignisliste. */
function marstek_ereignis_datei() {
    $p = marstek_paths();
    return $p['datadir'] . '/ereignisse.log';
}

/**
 * Ein Ereignis dauerhaft festhalten. Nur fuer Seltenes.
 *
 * Gekappt wird bei 128 KB auf die letzten 400 Zeilen - das sind bei der
 * gemessenen Haeufigkeit (11 gescheiterte Sollwerte in zweieinhalb Stunden im
 * schlechtesten Fall) mehrere Tage.
 */
function marstek_ereignis($text) {
    /* Waehrend des Selbsttests wird NICHTS festgehalten.
     *
     * Am 08.09.2026 im Reiter Logdateien entdeckt: dort stand "Offener
     * Sollwert fuer Geraet 99 verworfen" - 99 ist die Pruefnummer des
     * Selbsttests. Der laeuft auch auf dem Geraet (cron.php --selbsttest, und
     * das Freigabetor ruft ihn), und jeder Lauf haette eine erfundene Zeile in
     * die Aufzeichnung geschrieben, die echte Vorfaelle festhalten soll. Der
     * Merker wird ausschliesslich von marstek_selbsttest() gesetzt. */
    if (!empty($GLOBALS['marstek_selbsttest_laeuft'])) {
        return false;
    }
    $f = marstek_ereignis_datei();
    $ordner = dirname($f);
    if (!is_dir($ordner)) { @mkdir($ordner, 0755, true); }
    $zeile = '[' . date('Y-m-d H:i:s') . '] ' . trim((string) $text) . "\n";
    if (@file_put_contents($f, $zeile, FILE_APPEND | LOCK_EX) === false) {
        return false;
    }
    if (@filesize($f) > 131072) {
        $alle = @file($f, FILE_IGNORE_NEW_LINES);
        if (is_array($alle) && count($alle) > 400) {
            marstek_write_atomic($f, implode("\n", array_slice($alle, -400)) . "\n", 0644);
        }
    }
    return true;
}

/** Die letzten $n Ereignisse, aelteste zuerst. */
function marstek_ereignisse($n = 200) {
    $f = marstek_ereignis_datei();
    return is_file($f) ? marstek_log_ende($f, $n) : array();
}

/* ---------------- Der nachgeholte Sollwert (neu in 1.1.9) ----------------
 *
 * WARUM. Am 06.09.2026 an der Anlage gemessen: von 23 Sollwerten scheiterten
 * 11, und jeder Fehlschlag fiel in ein Fenster, in dem der Venus E niemandem
 * antwortete - auch nicht einer fremden Abfrage. Bis 1.1.8 blieb ein so
 * verlorener Sollwert einfach verloren: der naechste Durchgang schickte nur
 * das, was der Auto-Fallback gerade wollte, und ein Wert, den Loxone ueber
 * ?p= geschickt hatte, war fort. Loxone erfuhr es (OK=0), musste ihn aber
 * selbst noch einmal senden.
 *
 * WAS NICHT NACHGEHOLT WIRD - und das ist der wichtigere Teil:
 *   - ein Wert, den die Steuerungs-Einstellung abgelehnt hat (keine Stoerung),
 *   - ein Wert, den eine Schutzschwelle abgelehnt hat (ihn spaeter doch zu
 *     schicken hiesse, den Schutz zu umgehen),
 *   - ein Wert, nachdem der Anwender die Betriebsart gewechselt hat,
 *   - ein Wert, der aelter ist als MARSTEK_SET_NACHHOLEN_S.
 *
 * Der Zeitstempel 'seit' ueberlebt jeden weiteren Fehlschlag. Ohne das
 * verlaengerte sich der Merker bei jedem Versuch selbst und ein Wunsch aus
 * einer laengst vergangenen Lage koennte Stunden spaeter noch wirken.
 */

/** Pfad des Merkers fuer den offenen Sollwert. */
function marstek_set_offen_datei($dev) {
    return marstek_tmpdir() . '/set_offen_dev' . (int) $dev . '.json';
}

/** Einen gescheiterten Sollwert vormerken. 'seit' bleibt beim ersten Mal stehen.
 *  'auftrag' ist die Kennung des Befehls aus Loxone, zu dem der Wert gehoert
 *  (marstek_set_auftrag_neu()); ohne Angabe bleibt die bisherige stehen. */
function marstek_set_offen_merken($p, $t, $dev, $auftrag = null, $auftrag_ts = null) {
    $f = marstek_set_offen_datei($dev);
    $alt = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
    $seit = (is_array($alt) && isset($alt['seit'])) ? (int) $alt['seit'] : time();
    if ($auftrag === null) {
        $auftrag = (is_array($alt) && isset($alt['auftrag'])) ? (string) $alt['auftrag'] : '';
    }
    /* C3 (Durchgang 30.09.2026): der Zeitpunkt, zu dem Loxone den Befehl
     * geschickt hat. Daran misst sich beim Nachholen die Restzeit des
     * Watchdogs und SOLLALTER. Ohne Angabe bleibt der bisherige stehen. */
    if ($auftrag_ts === null) {
        $auftrag_ts = (is_array($alt) && isset($alt['auftrag_ts'])) ? (int) $alt['auftrag_ts'] : $seit;
    }
    marstek_write_json($f, array('p' => (int) $p, 't' => (int) $t,
                                 'seit' => $seit, 'letzter' => time(),
                                 'auftrag' => (string) $auftrag,
                                 'auftrag_ts' => (int) $auftrag_ts));
}

/** Den Merker lesen, OHNE ihn anzufassen (marstek_set_offen() raeumt ab). */
function marstek_set_offen_roh($dev) {
    $f = marstek_set_offen_datei($dev);
    if (!is_file($f)) { return null; }
    $o = json_decode((string) @file_get_contents($f), true);
    return is_array($o) ? $o : null;
}

/* ---------------- Welcher Sollwert ist der neueste? (neu 25.09.2026) ----------------
 *
 * Jeder Sollwert aus Loxone (Endpunkt ?p=) bekommt beim Absenden eine Kennung,
 * die im Zwischenspeicher liegt. Ein nachgeholter Sollwert traegt die Kennung
 * seines Befehls; steht dort inzwischen eine andere, hat Loxone etwas Neueres
 * geschickt, und der alte Wert geht nicht mehr hinaus. Gemessen vorher (WSL,
 * Pruefung-MarstekVenus-1.1.16, Fall N6): das Nachholen von p=800 lief, Loxone
 * schickte p=-300, der Speicher nahm -300 an - und zwei Sekunden spaeter vom
 * Nachholen wieder +800. */
function marstek_set_auftrag_datei($dev) {
    return marstek_tmpdir() . '/set_auftrag_dev' . (int) $dev;
}

function marstek_set_auftrag_neu($dev) {
    $id = sprintf('%.6F-%d-%d', microtime(true), getmypid(), mt_rand(1000, 9999));
    marstek_write_atomic(marstek_set_auftrag_datei($dev), $id);
    return $id;
}

function marstek_set_auftrag_lesen($dev) {
    $f = marstek_set_auftrag_datei($dev);
    return is_file($f) ? trim((string) @file_get_contents($f)) : '';
}

/**
 * Laeuft der Minutentakt? Er ist hier der Dienst: nur er holt einen
 * gescheiterten Sollwert nach. Dieselbe Schranke wie im Befund und im Feld
 * ZAEHLER (MARSTEK_TAKT_SCHRANKE). Ein Herzschlag aus der Zukunft (Uhr
 * zurueckgesprungen) gilt bis 300 s als laufend, darueber nicht.
 */
function marstek_takt_laeuft() {
    $h = marstek_herzstand();
    if ($h['ts'] <= 0) { return false; }
    $alter = time() - $h['ts'];
    return $alter >= -300 && $alter <= MARSTEK_TAKT_SCHRANKE;
}

/**
 * Darf der nachgeholte Sollwert $o JETZT noch hinaus? '' = ja, sonst der Grund.
 * Gefragt unmittelbar vor jedem Senden (marstek_rpc(), Parameter $vorher).
 */
function marstek_set_nachhol_hindernis($dev, array $o, $auftrag) {
    $jetzt = marstek_set_offen_roh($dev);
    if ($jetzt === null) {
        return 'der Merker ist fort (neuerer Sollwert angenommen oder Betriebsart gewechselt)';
    }
    if ((int) (isset($jetzt['seit']) ? $jetzt['seit'] : 0) !== (int) $o['seit']
            || (int) (isset($jetzt['p']) ? $jetzt['p'] : 0) !== (int) $o['p']
            || (int) (isset($jetzt['t']) ? $jetzt['t'] : 0) !== (int) $o['t']) {
        return 'der Merker traegt inzwischen einen anderen Sollwert';
    }
    if (marstek_set_auftrag_lesen($dev) !== (string) $auftrag) {
        return 'aus Loxone kam inzwischen ein neuerer Sollwert';
    }
    /* C3 (Durchgang 30.09.2026): Loxone hat "t Sekunden" zugesagt, gerechnet
     * ab SEINEM Befehl. Ist das vorbei, geht der Wert nicht mehr hinaus. Bis
     * 1.1.17 bekam der nachgeholte Sollwert das volle t ab dem Nachholen -
     * gemessen 45 s ueber einen 30-s-Watchdog hinaus, mit t=240 bis 540 s. */
    $mv_ats = (isset($o['auftrag_ts']) && (int) $o['auftrag_ts'] > 0) ? (int) $o['auftrag_ts'] : (int) $o['seit'];
    if ((int) $o['t'] > 0 && time() - $mv_ats >= (int) $o['t']) {
        return 'der Watchdog t=' . (int) $o['t'] . ' s ist seit dem Befehl aus Loxone abgelaufen ('
            . (time() - $mv_ats) . ' s)';
    }
    $alter = time() - (int) $o['seit'];
    if ($alter > MARSTEK_SET_NACHHOLEN_S) {
        return 'seit ' . $alter . ' s offen, aelter als ' . MARSTEK_SET_NACHHOLEN_S . ' s';
    }
    return '';
}

/** Den Merker entfernen. */
function marstek_set_offen_loeschen($dev) {
    @unlink(marstek_set_offen_datei($dev));
}

/** Was offen ist, oder null. Ein zu alter Merker wird dabei entfernt. */
function marstek_set_offen($dev) {
    $f = marstek_set_offen_datei($dev);
    if (!is_file($f)) { return null; }
    $o = json_decode((string) @file_get_contents($f), true);
    if (!is_array($o) || !isset($o['seit'])) { @unlink($f); return null; }
    if (time() - (int) $o['seit'] > MARSTEK_SET_NACHHOLEN_S) {
        @unlink($f);
        $mv_weg = 'Offener Sollwert fuer Geraet ' . (int) $dev . ' verworfen: p=' . (int) $o['p']
                . ' t=' . (int) $o['t'] . ', seit ' . (time() - (int) $o['seit']) . ' s nicht angekommen.';
        marstek_log($mv_weg);
        marstek_ereignis($mv_weg);
        return null;
    }
    return $o;
}

/**
 * Einen offenen Sollwert nachholen. Nur aus dem Minutentakt aufrufen.
 *
 * Rueckgabe: Zahl der nachgeholten Geraete.
 */
function marstek_set_nachholen() {
    if (empty($GLOBALS['marstek_ist_takt'])) {
        return 0;   // der Endpunkt liest, der Takt schickt
    }
    $n = 0;
    foreach (marstek_devices() as $dev => $d) {
        $o = marstek_set_offen($dev);
        if ($o === null) { continue; }
        $mv_seit = time() - (int) $o['seit'];
        marstek_log('Sollwert wird nachgeholt (Geraet ' . (int) $dev . '): p=' . (int) $o['p']
                  . ' t=' . (int) $o['t'] . ', offen seit ' . $mv_seit . ' s.');
        list($ok, , , ) = marstek_set_passive((int) $o['p'], (int) $o['t'], $dev, false, $o);
        if ($ok) {
            $n++;
            // Nur der GEGLUECKTE Nachholversuch kommt in die Ereignisse. Der
            // gescheiterte steht schon dort - marstek_set_passive() hat ihn
            // eben geschrieben.
            marstek_ereignis('Sollwert nachgeholt und angenommen (Geraet ' . (int) $dev
                           . '): p=' . (int) $o['p'] . ' t=' . (int) $o['t']
                           . ', offen gewesen ' . $mv_seit . ' s.');
        }
    }
    return $n;
}

/**
 * Passiv-Sollwert setzen. $p: Loxone-Konvention + = LADEN (API-intern gedreht).
 *
 * $trocken = true rechnet alles fertig und sendet NICHTS. Es ist derselbe
 * Code bis zur letzten Zeile - ein Trockenlauf, der eine eigene Kopie waere,
 * pruefte sich selbst und nicht den Ernstfall.
 *
 * $nachhol ist der Merker des offenen Sollwerts, wenn der Minutentakt ihn
 * nachholt (marstek_set_nachholen()); sonst null (Befehl aus Loxone).
 *
 * Rueckgabe: array(ok, p, t, hinweis, begrenzt)
 *
 * NEU 30.09.2026 (Durchgang):
 *   begrenzt (C7) ist 1, wenn p oder t ausserhalb der Grenzen lag und auf sie
 *   gesetzt wurde. Begrenzt wird weiter (Loxone schickt laufend; eine
 *   Abweisung liesse den Speicher stehen), aber es wird gesagt.
 *   Der Trockenlauf (O5) hat keine Nebenwirkung mehr: er loescht keinen
 *   Merker und schreibt kein Protokoll.
 *   Ein Befehl aus Loxone fragt vor jedem Senden, ob er noch der neueste ist,
 *   und unter einer Sperre je Geraet (C4). hinweis UEBERHOLT heisst: ein
 *   neuerer Befehl kam dazwischen, dieser ging nicht mehr an den Speicher.
 *   Ein nachgeholter Sollwert bekommt nur die Restzeit des Watchdogs (C3).
 */
function marstek_set_passive($p, $t, $dev = 1, $trocken = false, $nachhol = null) {
    $cfg = marstek_config();
    $d = marstek_dev($dev);
    $p = (int) $p;
    $pc = $d ? $d['pmax_charge'] : 2500;
    $pd = $d ? $d['pmax_discharge'] : 2500;
    $begrenzt = 0;
    if ($p > $pc) { $p = $pc; $begrenzt = 1; }
    if ($p < -$pd) { $p = -$pd; $begrenzt = 1; }
    if (abs($p) < 25) { $p = 0; }            // Totzone - keine Grenze
    $t = (int) $t;
    if ($t < 30) { $t = 30; $begrenzt = 1; }
    if ($t > 3600) { $t = 3600; $begrenzt = 1; }

    $sperre = empty($cfg['steuerung_ein']) ? 'STEUERUNG_AUS' : marstek_schutz_pruefen($p, $dev);
    /* Gruppe 22 (1.1.27, V2/E-E4): im Urlaub (haus/kalender, Haken haus_urlaub_ein) wird ein Ladesollwert ab
     * urlaub_soc_max und ein Entladesollwert bis urlaub_soc_min auf 0 W BEGRENZT - angenommen, nicht abgelehnt
     * (sonst wuchse marstek_sollalter, und das Musterprojekt meldete nach 10 min "Sollwert fehlt"). Eine
     * Schutzschwelle oder ausgeschaltete Steuerung geht vor (der strengere Grund). Wirkt auch auf das Nachholen;
     * ohne frischen Ladezustand wird nicht begrenzt. */
    $mv_urlaub = '';
    if ($sperre === '') {
        $mv_urlaub = marstek_urlaub_grenze($p, $dev, $cfg);
        if ($mv_urlaub !== '') {
            if (!$trocken) {
                marstek_urlaub_begrenzung_merken($dev, $p, $mv_urlaub);
            }
            $p = 0;
            $begrenzt = 1;
        }
    }
    /* 1.1.39 (E2, ab Werk aus): solange ein eingetragenes E-Auto frisch "laedt" meldet und nicht "nicht zu Hause",
     * wird ein Entladesollwert auf 0 W BEGRENZT - an derselben Stelle und auf dieselbe Weise wie das Urlaubsfenster
     * (angenommen, nicht abgelehnt; HINWEIS=FAHRZEUG_LAEDT). Schweigt die Quelle, wird nicht begrenzt. */
    if ($sperre === '' && $mv_urlaub === '') {
        $mv_fz = marstek_fahrzeug_grenze($p, $cfg);
        if ($mv_fz !== '') {
            if (!$trocken) {
                marstek_fahrzeug_begrenzung_merken($dev, $p, $mv_fz);
            }
            $p = 0;
            $begrenzt = 1;
            $mv_urlaub = $mv_fz;
        }
    }
    if ($trocken) {
        /* O5 (Durchgang 30.09.2026): OHNE Nebenwirkung. Bis 1.1.17 standen
         * Hauptschalter und Schutzsperre VOR dieser Zeile, und ein Trockenlauf
         * loeschte einen offenen Sollwert-Merker und schrieb eine
         * Protokollzeile - gemessen unter 7.4 und 8.5. */
        return array($sperre === '' ? 1 : 0, $p, $t, $sperre === '' ? ($mv_urlaub !== '' ? $mv_urlaub : 'TROCKEN') : $sperre, $begrenzt);
    }
    if ($sperre === 'STEUERUNG_AUS') {
        // Kein Nachholen: das ist keine Stoerung, sondern eine Einstellung.
        marstek_set_offen_loeschen($dev);
        marstek_log_if_changed('set_dev' . (int) $dev, 'p=' . $p . ' t=' . $t . ' - Steuerung ist abgeschaltet', 'aus');
        return array(0, $p, $t, 'STEUERUNG_AUS', $begrenzt);
    }
    if ($sperre !== '') {
        // Auch hier NICHT nachholen. Eine Schutzschwelle hat den Wert
        // abgelehnt; ihn eine Minute spaeter noch einmal zu schicken hiesse,
        // den Schutz zu umgehen.
        marstek_set_offen_loeschen($dev);
        marstek_log_if_changed('set_dev' . (int) $dev, 'p=' . $p . ' t=' . $t . ' - gesperrt (' . $sperre . ')', 'sperre:' . $sperre);
        return array(0, $p, $t, $sperre, $begrenzt);
    }

    if ($nachhol === null && empty($GLOBALS['marstek_bremse_aktiv'])) {
        // a1: ein Befehl an der Befehlsbremse vorbei (Knoepfe im Reiter Test).
        marstek_bremse_vergessen($dev);
    }
    if ($nachhol === null) {
        /* C4 (Durchgang 30.09.2026): auch ein Befehl aus LOXONE fragt vor
         * jedem Senden, ob er noch der neueste ist. Bis 1.1.17 tat das nur
         * der nachgeholte - gemessen: p=800 im Schweigefenster, p=-300 5,5 s
         * spaeter; der Speicher nahm -300 und 0,55 s danach aus dem zweiten
         * Versuch des ersten Aufrufs wieder +800, ?status meldete SOLL=800. */
        $auftrag = marstek_set_auftrag_neu($dev);
        $auftrag_ts = time();
        $vorher = function () use ($dev, $auftrag) {
            return marstek_set_auftrag_lesen($dev) === (string) $auftrag
                ? '' : 'aus Loxone kam inzwischen ein neuerer Sollwert';
        };
        $params = array('id' => 0, 'config' => array(
            'mode' => 'Passive',
            'passive_cfg' => array('power' => -$p, 'cd_time' => $t),
        ));
    } else {
        $auftrag = isset($nachhol['auftrag']) ? (string) $nachhol['auftrag'] : '';
        $auftrag_ts = (isset($nachhol['auftrag_ts']) && (int) $nachhol['auftrag_ts'] > 0)
            ? (int) $nachhol['auftrag_ts'] : (int) $nachhol['seit'];
        $vorher = function () use ($dev, $nachhol, $auftrag) {
            return marstek_set_nachhol_hindernis($dev, $nachhol, $auftrag);
        };
        // C3: cd_time = t - Alter, gebildet im Augenblick des Sendens.
        $params = function () use ($p, $t, $auftrag_ts) {
            return array('id' => 0, 'config' => array(
                'mode' => 'Passive',
                'passive_cfg' => array('power' => -$p, 'cd_time' => max(1, $t - (time() - $auftrag_ts))),
            ));
        };
    }
    // C4: eine Sperre je Geraet um den schaltenden Aufruf (Regeln/03 "Eine
    // Sperre gehoert um den Geraetezugriff"). Ein neuerer Befehl hat seine
    // Kennung schon abgelegt, bevor er wartet - der aeltere sieht sie beim
    // naechsten Senden und gibt auf.
    $sperr = marstek_geraet_sperren($dev, 15);
    if ($sperr === null) {
        $res = array('_error' => 'ein anderer Schaltbefehl an dieses Geraet lief laenger als 15 s');
    } else {
        $res = marstek_rpc('ES.SetMode', $params, $dev, 2, 3, $vorher);
        marstek_geraet_freigeben($sperr);
    }
    $ok = (is_array($res) && !empty($res['set_result'])) ? 1 : 0;
    $verworfen = (!$ok && is_array($res) && isset($res['_error'])
                  && strpos((string) $res['_error'], 'VERWORFEN: ') === 0);
    /* NEU 25.09.2026: vorgemerkt wird nur, was jemand nachholen wird. Der
     * Minutentakt ist hier der Dienst; steht er, bliebe der Merker liegen, bis
     * er irgendwann wieder anlaeuft, und bis dahin versprach das Protokoll
     * "wird im naechsten Durchgang nachgeholt" (gemessen vorher, Faelle N1 und
     * N2: Herzschlag zehn Minuten alt, Merker angelegt, Zusage im Protokoll). */
    $takt_steht = ($nachhol === null && !$ok && !$verworfen && !marstek_takt_laeuft());
    if ($ok) { // Auto-Fallback und Soll/Ist: Wert UND Zeitpunkt merken
        // C3: der Zeitpunkt ist der des Befehls aus Loxone - SOLLALTER und
        // der Auto-Fallback zaehlen ab dem urspruenglichen Auftrag.
        marstek_write_json(marstek_tmpdir() . '/passive_dev' . (int) $dev . '.json',
            array('p' => $p, 't' => $t, 'ts' => $auftrag_ts));
        @unlink(marstek_tmpdir() . '/passive_dev' . (int) $dev);   // Altlast bis 1.0.16
        marstek_set_offen_loeschen($dev);
    } elseif ($verworfen) {
        if ($nachhol !== null) {
            // Nur den EIGENEN Merker abraeumen - ein neuerer bleibt stehen.
            $jetzt = marstek_set_offen_roh($dev);
            if (is_array($jetzt) && (int) (isset($jetzt['seit']) ? $jetzt['seit'] : 0) === (int) $nachhol['seit']
                    && (string) (isset($jetzt['auftrag']) ? $jetzt['auftrag'] : '') === $auftrag) {
                marstek_set_offen_loeschen($dev);
            }
        }
        // Ein ueberholter Befehl aus Loxone fasst nichts an: der neuere entscheidet.
    } elseif ($takt_steht) {
        marstek_set_offen_loeschen($dev);
    } else {
        marstek_set_offen_merken($p, $t, $dev, $auftrag, $auftrag_ts);
    }
    marstek_log_if_changed('set_dev' . (int) $dev, 'p=' . $p . ' t=' . $t . ' ok=' . $ok, 'ok=' . $ok);
    if ($verworfen && $nachhol !== null) {
        $mv_grund = 'Nachholen abgebrochen (Geraet ' . (int) $dev . '): p=' . $p . ' t=' . $t
            . ' - ' . substr((string) $res['_error'], 11) . '. Der Wert ging nicht mehr an den Speicher.';
        marstek_log($mv_grund);
        marstek_ereignis($mv_grund);
    } elseif ($verworfen) {
        marstek_log('Sollwert ueberholt (Geraet ' . (int) $dev . '): p=' . $p . ' t=' . $t
            . ' - ' . substr((string) $res['_error'], 11) . '. Er ging nicht mehr an den Speicher.');
    } elseif (!$ok) {
        $mv_fehler = (is_array($res) && isset($res['_error']) ? ' (' . $res['_error'] . ')' : '');
        if ($takt_steht) {
            $h = marstek_herzstand();
            $mv_grund = 'SET fehlgeschlagen (Geraet ' . (int) $dev . '): p=' . $p . ' t=' . $t . $mv_fehler
                . ' - wird NICHT nachgeholt: der Minutentakt laeuft nicht ('
                . ($h['ts'] > 0 ? 'zuletzt ' . date('d.m. H:i:s', $h['ts']) : 'noch nie gelaufen') . ').';
        } else {
            $mv_grund = 'SET fehlgeschlagen (Geraet ' . (int) $dev . '): p=' . $p . ' t=' . $t . $mv_fehler
                . ' - wird im naechsten Durchgang nachgeholt.';
        }
        marstek_log($mv_grund);
        marstek_ereignis($mv_grund);
    }
    return array($ok, $p, $t, ($verworfen && $nachhol === null) ? 'UEBERHOLT' : $mv_urlaub, $begrenzt);
}

/**
 * Einen Sollwert auf ALLE Speicher verteilen.
 *
 * Verteilt wird im Verhaeltnis der Leistungsgrenzen. Ab Werk ist das aus.
 *
 * Ausdruecklich KEINE Alles-oder-nichts-Regel: dass ein teilweise
 * angenommener Sollwert schlechter waere als gar keiner, ist im Bestand
 * nirgends belegt und waere eine Auslegung, keine Messung. Was jedes Geraet
 * angenommen hat, steht einzeln in der Antwort.
 *
 * Rueckgabe: array(ok, angenommen, gesamt, Zeilen)
 */
function marstek_set_passive_alle($p, $t, $trocken = false) {
    $devs = marstek_devices();
    $p = (int) $p;
    $summe = 0;
    foreach ($devs as $d) {
        $summe += $p >= 0 ? $d['pmax_charge'] : $d['pmax_discharge'];
    }
    $rest = $p;
    $zeilen = array();
    $ok_ges = 0;
    $i = 0;
    $anzahl = count($devs);
    foreach ($devs as $n => $d) {
        $i++;
        $grenze = $p >= 0 ? $d['pmax_charge'] : $d['pmax_discharge'];
        // Der letzte bekommt den Rest, sonst geht durch das Runden Leistung verloren.
        $anteil = ($i === $anzahl || $summe <= 0) ? $rest : (int) round($p * $grenze / $summe);
        if (abs($anteil) > abs($rest)) { $anteil = $rest; }
        $rest -= $anteil;
        $bremse = '';
        $warten = 0;
        if ($trocken) {
            list($ok, $pw, , $hinweis, $begr) = marstek_set_passive($anteil, $t, $n, $trocken);
        } else {
            // a1: je Geraet durch die Befehlsbremse.
            $gb = marstek_gebremst($n, 'p', $anteil, (int) $t, function () use ($anteil, $t, $n) {
                return marstek_set_passive($anteil, $t, $n, false);
            });
            $bremse = $gb['bremse'];
            $warten = $gb['warten_s'];
            if ($bremse === 'UNVERAENDERT') {
                list($ok, $pw, $hinweis, $begr) = array(1, (int) $gb['gemerkt']['p_ist'], '', 0);
            } elseif ($bremse !== '') {
                list($ok, $pw, $hinweis, $begr) = array(0, (int) $anteil, '', 0);
            } else {
                list($ok, $pw, , $hinweis, $begr) = $gb['erg'];
            }
        }
        $ok_ges += $ok;
        $zeilen[] = array('n' => $n, 'p' => $pw, 'ok' => $ok, 'hinweis' => $hinweis, 'begrenzt' => $begr,
                          'bremse' => $bremse, 'warten_s' => $warten);
    }
    return array($ok_ges > 0 ? 1 : 0, $ok_ges, $anzahl, $zeilen);
}

/**
 * Betriebsmodus an das Geraet zurueckgeben (auto|ai).
 *
 * BERICHTIGT 24.08.2026: unbekannte Werte werden ABGEWIESEN. Bis 1.0.16
 * hatte diese Funktion zwei Ausgaenge - alles, was nicht 'ai' hiess, war
 * 'Auto'. Ein Tippfehler in einer Loxone-Adresse gab damit die Regie an den
 * Speicher ab, und die Antwort OK=0 kam vom Geraet, nicht von der
 * Eingangspruefung.
 *
 * Rueckgabe: array(ok, modus, hinweis)
 */
function marstek_set_mode($m, $dev = 1, $trocken = false) {
    $cfg = marstek_config();
    $m = strtolower(trim((string) $m));
    if (!in_array($m, array('auto', 'ai'), true)) {
        return array(0, '', 'MODE');
    }
    $m = $m === 'ai' ? 'AI' : 'Auto';
    if (empty($cfg['steuerung_ein'])) {
        return array(0, $m, 'STEUERUNG_AUS');
    }
    if ($trocken) {
        return array(1, $m, 'TROCKEN');
    }
    $cfgkey = $m === 'AI' ? 'ai_cfg' : 'auto_cfg';
    // Der Anwender waehlt eine andere Betriebsart - ein noch offener
    // Passiv-Sollwert ist damit hinfaellig. Ohne diese Zeile schoebe der
    // naechste Durchgang den alten Wunsch hinterher und schaltete das Geraet
    // zurueck, das der Anwender gerade umgestellt hat.
    marstek_set_offen_loeschen($dev);
    if (empty($GLOBALS['marstek_bremse_aktiv'])) {
        // a1: Moduswechsel an der Befehlsbremse vorbei (Reiter Test, Auto-Fallback).
        marstek_bremse_vergessen($dev);
    }
    // C4 (30.09.2026): auch der Moduswechsel ist ein Auftrag - ein noch
    // wiederholender aelterer Sollwert gibt auf, und die Sperre je Geraet
    // haelt beide auseinander.
    $auftrag = marstek_set_auftrag_neu($dev);
    $vorher = function () use ($dev, $auftrag) {
        return marstek_set_auftrag_lesen($dev) === (string) $auftrag
            ? '' : 'aus Loxone kam inzwischen ein neuerer Befehl';
    };
    $sperr = marstek_geraet_sperren($dev, 15);
    if ($sperr === null) {
        $res = array('_error' => 'ein anderer Schaltbefehl an dieses Geraet lief laenger als 15 s');
    } else {
        $res = marstek_rpc('ES.SetMode', array('id' => 0, 'config' => array('mode' => $m, $cfgkey => array('enable' => 1))), $dev, 2, 3, $vorher);
        marstek_geraet_freigeben($sperr);
    }
    $ok = (is_array($res) && !empty($res['set_result'])) ? 1 : 0;
    if ($ok) {
        @unlink(marstek_tmpdir() . '/passive_dev' . (int) $dev . '.json'); // Fallback-Merker loeschen
        @unlink(marstek_tmpdir() . '/passive_dev' . (int) $dev);
    }
    marstek_log('Modus ' . $m . ' gesetzt (Geraet ' . (int) $dev . '): ok=' . $ok);
    return array($ok, $m, '');
}

/* ---------------- Befehlsbremse je Geraet (a1 / X-7, Verbesserungsbau 30.09.2026) ----------------
 *
 * Regeln/03: jeder Ausloeser, den eine fremde Anlage bedient, braucht eine
 * Bremse im Plugin. Bis 1.1.17 ging jeder ?p= und ?mode= aus Loxone an den
 * Speicher - ein flatternder Ausgang schaltete ihn im Takt der Anfragen.
 * Jetzt je Geraet, Bauform EVCC 0.9.34:
 *   - derselbe Befehl innerhalb von 60 s geht nicht erneut hinaus
 *     (HTTP 200, UNVERAENDERT=1);
 *   - ein anderer hoechstens alle 10 s (HTTP 429, ERR=BREMSE, WARTEN_S) -
 *     NUR, wenn die Einstellung bremse_abstand_ein an ist (ab Werk AUS,
 *     Entscheidung Nr. 14 vom 30.09.2026: die Hausanlage sendet den Sollwert
 *     bei jeder Aenderung, oft mehrmals je Minute);
 *   - laesst sich der Merker nicht oeffnen, faellt die Bremse geschlossen
 *     aus: HTTP 503 und eine Protokollzeile. Die Regel "gleich" ist immer an
 *     und braucht den Merker; deshalb gilt das auch mit Mindestabstand aus.
 *
 * DER DITHER DER BAUSTEIN-LISTE MUSS DURCHKOMMEN (seit 1.1.23 Seite "Marstek
 * Venus E Steuerung", Nr. 33/34; bis 1.1.22 #36/#38). Loxone schickt
 * den Sollwert nur bei einer Aenderung; die Liste addiert deshalb im
 * 60-s-Takt abwechselnd 0 und 1. Ein Sollwert, der sich nur um 1 W vom
 * zuletzt gesendeten unterscheidet, gilt als GLEICH (keine 429), und
 * "gleich" heisst nur "innerhalb des Fensters nicht erneut". Ist das Fenster
 * um, geht er wieder hinaus und erneuert den Watchdog. Das Fenster ist
 * hoechstens halb so lang wie der Watchdog t des gesendeten Befehls
 * (t = 240: 60 s; t = 60: 30 s; t = 30: 15 s) - so erneuert ein Loxone, das
 * haeufiger fragt als das Fenster, den Watchdog immer, bevor er ablaeuft.
 * Vom Fenster gehen 2 s Uhrtoleranz ab (MARSTEK_BREMSE_TOLERANZ_S): gezaehlt
 * wird in ganzen Sekunden, und der 60-s-Impuls der Liste kommt mit Laufzeit
 * an - ein Impuls nach 59,8 s ergaebe sonst "59 s, unveraendert", und der
 * Watchdog wuerde erst nach 120 s erneuert statt spaetestens nach 60 s.
 *
 * Gemerkt wird der GESENDETE Befehl, nur nach ok = 1. Scheitert das Senden,
 * wird der Merker verworfen: der naechste Befehl geht hinaus, und der
 * offene Sollwert (Nachholen) behaelt seine Regeln. Ein Befehl auf einem
 * Weg an der Bremse vorbei (Knoepfe im Reiter Test, Auto-Fallback) verwirft
 * den Merker ebenfalls (marstek_bremse_vergessen()), sonst hielte die Bremse
 * einen Sollwert fuer "gleich", den der Speicher gar nicht mehr faehrt.
 *
 * Die Sperre bleibt bis zum Ende des Befehls gehalten; zwei gleichzeitige
 * Befehle laufen nacheinander. Wer warten muss, legt vorher eine neue
 * Auftragskennung ab (marstek_set_auftrag_neu()): ein aelterer Befehl, der
 * im Schweigefenster des Speichers noch wiederholt, gibt dann auf (C4) und
 * haelt den neueren nicht bis zu seinem letzten Versuch fest. */

/** Pfad des Merkers der Befehlsbremse fuer Geraet $dev. */
function marstek_bremse_datei($dev)
{
    return marstek_tmpdir() . '/befehlsbremse_dev' . (int) $dev . '.json';
}

/**
 * Das Urteil der Bremse - rein, ohne Datei (Selbsttest).
 * $m: der gemerkte, zuletzt GESENDETE Befehl (array('art','wert','t','ts')) oder array().
 * $art: 'p' (Sollwert, $wert in W, $t Watchdog in s) oder 'mode' ($wert 'auto'|'ai').
 * $abstand: der 10-s-Mindestabstand fuer einen ANDEREN Befehl ist an
 * (Einstellung bremse_abstand_ein, ab Werk aus - Entscheidung Nr. 14).
 * Rueckgabe: array('' | 'UNVERAENDERT' | 'WARTEN', warten_s).
 */
function marstek_bremse_urteil(array $m, $art, $wert, $t, $jetzt, $abstand = true)
{
    if (!isset($m['art'], $m['ts'], $m['wert']) || !is_scalar($m['ts'])) {
        return array('', 0);
    }
    $seit = (int) $jetzt - (int) $m['ts'];
    // Uhr zurueckgesprungen: der Merker sagt nichts mehr - sonst stuende der
    // Sollwert bis zum Einholen der Uhr als "unveraendert" und der Watchdog
    // liefe ab.
    if ($seit < 0) {
        return array('', 0);
    }
    if ((string) $m['art'] === (string) $art) {
        if ($art === 'p') {
            $mt = max(30, min(3600, (int) (isset($m['t']) ? $m['t'] : 0)));
            /* 1.1.32 (K7): auch der tatsaechlich gesetzte Wert zaehlt. Nach ?p=5000 (gekappt auf 2500) galt ?p=2500
             * als anderer Sollwert: zweiter Schreibbefehl oder 429, bei gleicher Wirkung. */
            $gleich = (abs((int) $m['wert'] - (int) $wert) <= 1
                       || (isset($m['p_ist']) && abs((int) $m['p_ist'] - (int) $wert) <= 1))
                      && $mt === max(30, min(3600, (int) $t));
            $fenster = min(MARSTEK_BREMSE_GLEICH_S, intdiv($mt, 2)) - MARSTEK_BREMSE_TOLERANZ_S;
        } else {
            $gleich = ((string) $m['wert'] === (string) $wert);
            $fenster = MARSTEK_BREMSE_GLEICH_S - MARSTEK_BREMSE_TOLERANZ_S;
        }
        if ($gleich) {
            // Gleich und im Fenster: nicht senden. Gleich und faellig:
            // senden - das erneuert den Watchdog.
            return $seit < $fenster ? array('UNVERAENDERT', 0) : array('', 0);
        }
    }
    if ($abstand && $seit < MARSTEK_BREMSE_ABSTAND_S) {
        return array('WARTEN', MARSTEK_BREMSE_ABSTAND_S - $seit);
    }
    return array('', 0);
}

/**
 * Einen schaltenden Befehl durch die Bremse schicken.
 * $senden: Funktion ohne Argument, die marstek_set_passive() bzw.
 * marstek_set_mode() ruft und deren Rueckgabe liefert (Stelle 0 = ok).
 * Rueckgabe: array('bremse' => ''|'UNVERAENDERT'|'WARTEN'|'MERKER'|'BELEGT',
 *                  'warten_s' => int, 'gemerkt' => array, 'erg' => Rueckgabe von $senden oder null)
 */
function marstek_gebremst($dev, $art, $wert, $t, $senden)
{
    $aus = array('bremse' => '', 'warten_s' => 0, 'gemerkt' => array(), 'erg' => null);
    $f = marstek_bremse_datei($dev);
    $fh = @fopen($f, 'c+');
    if ($fh === false) {
        marstek_log_if_changed('bremse_dev' . (int) $dev, 'Die Merkerdatei der Befehlsbremse (' . $f . ') laesst '
            . 'sich nicht oeffnen - schaltende Befehle fuer Geraet ' . (int) $dev . ' werden mit HTTP 503 '
            . 'abgewiesen, bis das behoben ist. Pruefen: Platz und Eigentuemer (loxberry).', 'merker');
        $aus['bremse'] = 'MERKER';
        return $aus;
    }
    if (!@flock($fh, LOCK_EX | LOCK_NB)) {
        // Ein anderer Befehl laeuft: sich als neuer melden (C4), dann warten.
        marstek_set_auftrag_neu($dev);
        $ende = microtime(true) + 20;
        while (!@flock($fh, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $ende) {
                fclose($fh);
                marstek_log_if_changed('bremse_dev' . (int) $dev, 'Die Befehlsbremse fuer Geraet ' . (int) $dev
                    . ' war laenger als 20 s belegt - der Befehl wurde mit HTTP 503 abgewiesen.', 'belegt');
                $aus['bremse'] = 'BELEGT';
                return $aus;
            }
            usleep(50000);
        }
    }
    $m = json_decode((string) stream_get_contents($fh), true);
    if (!is_array($m)) { $m = array(); }
    // Nr. 14: der Mindestabstand nur mit der Einstellung (ab Werk aus).
    $mv_bc = marstek_config(false);
    list($u, $w) = marstek_bremse_urteil($m, $art, $wert, $t, time(), !empty($mv_bc['bremse_abstand_ein']));
    if ($u !== '') {
        flock($fh, LOCK_UN);
        fclose($fh);
        $aus['bremse'] = $u;
        $aus['warten_s'] = (int) $w;
        $aus['gemerkt'] = $m;
        return $aus;
    }
    $GLOBALS['marstek_bremse_aktiv'] = true;
    $erg = $senden();
    unset($GLOBALS['marstek_bremse_aktiv']);
    $aus['erg'] = $erg;
    $neu = '';
    if (is_array($erg) && !empty($erg[0])) {
        $neu = (string) json_encode(array('art' => (string) $art,
            'wert' => $art === 'p' ? (int) $wert : (string) $wert,
            't' => ($art === 'p' && isset($erg[2])) ? (int) $erg[2] : (int) $t,
            'p_ist' => ($art === 'p' && isset($erg[1])) ? (int) $erg[1] : 0,
            'ts' => time()));
    }
    // Gemerkt wird nur ein angenommener Befehl; sonst wird der Merker geleert.
    if (!(ftruncate($fh, 0) && rewind($fh) && ($neu === '' || (fwrite($fh, $neu) === strlen($neu) && fflush($fh))))) {
        marstek_log_if_changed('bremse_schreiben_dev' . (int) $dev, 'Die Merkerdatei der Befehlsbremse ('
            . $f . ') liess sich nicht schreiben - die Bremse erkennt den letzten Befehl nicht.', 'fehler');
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    return $aus;
}

/** Den Merker leeren - fuer Befehle an der Bremse vorbei (Knoepfe im Reiter
 *  Test, Auto-Fallback). Wartet hoechstens 20 s auf einen laufenden Befehl. */
function marstek_bremse_vergessen($dev)
{
    $f = marstek_bremse_datei($dev);
    if (!is_file($f)) {
        return;
    }
    $fh = @fopen($f, 'c+');
    if ($fh === false) {
        return;
    }
    $ende = microtime(true) + 20;
    while (!@flock($fh, LOCK_EX | LOCK_NB)) {
        if (microtime(true) >= $ende) {
            fclose($fh);
            return;
        }
        usleep(50000);
    }
    ftruncate($fh, 0);
    flock($fh, LOCK_UN);
    fclose($fh);
}

/* ================= Schreiber-Wache (Energie-1 C1, Entscheidung Nr. 25) ==================
 *
 * WOZU. Den Speicher sollen nicht zwei Regler zugleich fuehren. Im Haus
 * koordiniert Loxone (Vorrangkette seit 26.07.2026); moegliche zweite Schreiber
 * am Endpunkt sind die aWATTar-Marstek-Kopplung und das Ladesoll der
 * Einspeisebremse (ENERGIE1_ENTWURF.md, K3/K4). Bis 1.1.19 unterschied der
 * Endpunkt seine Schreiber nicht: ein Loxone-Sollwert und ein p=0 der Kopplung
 * im Minutentakt gingen beide hinaus, und nirgends stand es.
 *
 * WAS. Jeder Sollwert (?p=, auch &dev=alle) und jede Rueckgabe (?mode=auto|ai)
 * wird mit seiner Herkunft gemerkt: optional &von=<kennung> (die Vorlage setzt
 * von=loxone) und der Absender (REMOTE_ADDR). Ein Schreiber ist das Paar
 * Kennung@Absender; ohne &von= heisst er "ohne Kennung" - das ist kein Fehler,
 * so erscheint jede Loxone-Vorlage, die nicht neu eingelesen wurde. Kommen
 * innerhalb des Fensters (wache_fenster_min, ab Werk 15) Befehle von mehr als
 * einem Schreiber, steht das
 *   - im Protokoll, gebremst: eine Zeile je Geraet, wenn die Runde der
 *     Schreiber neu ist, sonst hoechstens eine je Fenster,
 *   - in der Antwort (;SCHREIBER=n),
 *   - im Reiter Test (die Schreiber der letzten 24 h mit Zeitpunkt und Anzahl),
 *   - bei einer neuen Runde in der dauerhaften Ereignisliste,
 *   - nur mit wache_lb_melden (ab Werk aus) als LoxBerry-Meldung, wenn in der
 *     Runde ein Schreiber steht, der noch nicht gemeldet ist (marstek_wache_lb_runde()).
 * Abgewiesen wird dadurch NICHTS (melden ab Werk an, Entscheidung Nr. 25).
 * Der Trockenlauf (&dry=1) sendet nichts und geht an der Wache vorbei.
 *
 * SPERREN (wache_sperren_ein, ab Werk aus): ein Sollwert eines Schreibers, der
 * nicht in wache_erlaubt steht, bekommt HTTP 409 GRUND=FREMDSCHREIBER, und es
 * wird nichts gesendet. Eine Rueckgabe (?mode=) wird nie abgewiesen - wer die
 * Regie an den Speicher zurueckgibt, fuehrt keinen zweiten Regelkreis
 * (ENERGIE1_ENTWURF.md, Weg C 1: "Ruecknahmen nie"). Das Urteil braucht den
 * Merker nicht, es haengt nur an der Liste und an der Anfrage. Ist Sperren an,
 * die Liste aber leer oder unbrauchbar (nur von Hand moeglich - Formular und
 * Sicherung weisen das ab), wirkt die Sperre nicht, und das Protokoll sagt es:
 * eine verschriebene Liste darf den Hausregler nicht aussperren.
 *
 * DER MERKER FAELLT OFFEN AUS. schreiber_dev<N>.json unter flock, geoeffnet
 * mit close-on-exec ('e'), damit kein Kindprozess die Sperre erbt; gehalten
 * nur fuer Lesen und Schreiben, nie waehrend des Sendens. Laesst er sich nicht
 * oeffnen, sperren oder schreiben, geht der Sollwert trotzdem hinaus - die
 * Antwort traegt ;WACHE=MERKER, das Protokoll eine Zeile je Zustandswechsel.
 * Anders als die Befehlsbremse (503, faellt geschlossen aus): die Bremse
 * entscheidet ueber das Senden und kann ohne Merker nicht urteilen, die Wache
 * beobachtet nur. Eine Wache, die wegen einer vollen Ramdisk den Hausregler
 * abwiese, richtete genau den Schaden an, vor dem sie warnen soll.
 *
 * WARUM 15 MINUTEN. Das Fenster muss den langsamsten regelmaessigen Schreiber
 * fassen: Loxone sendet bei jeder Aenderung und mit dem Dither spaetestens alle
 * 60 s, die aWATTar-Kopplung jede Minute, die Einspeisebremse nur bei einer
 * Aenderung. 15 min sind knapp vier Watchdog-Laengen (t = 240 s) und liegen
 * unter dem Auto-Rueckfall (fallback_min 30). Ein laengeres Fenster liesse
 * einen Wechsel (alte Vorlage ohne Kennung -> neue mit von=loxone) entsprechend
 * laenger als zwei Schreiber stehen. Einstellbar 1 bis 120 min.
 */
if (!defined('MARSTEK_WACHE_AUFBEWAHREN_S')) {
    define('MARSTEK_WACHE_AUFBEWAHREN_S', 86400);   // Reiter Test: Schreiber der letzten 24 h
}
if (!defined('MARSTEK_WACHE_HOECHSTENS')) {
    define('MARSTEK_WACHE_HOECHSTENS', 20);          // Schreiber je Geraet im Merker
}

/** Die gemeldeten Schreiber der Wache, im Datenordner: sie ueberstehen Neustart und Update. */
function marstek_wache_runde_datei($dev)
{
    return marstek_datadir() . '/wache_runde_dev' . (int) $dev;
}

/**
 * Die mit einer LoxBerry-Meldung schon genannten Schreiber; $neu ergaenzt sie. $f: marstek_wache_runde_datei(), $m: der
 * fortgeschriebene Merker. Vergessen werden sie, wenn die Meldung aus ist (!$an) oder 24 h lang nur ein Schreiber da war.
 */
function marstek_wache_lb_runde($f, $an, array $m, $jetzt, array $neu = array())
{
    $alt = meld_merker_lesen($f);
    $x = empty($m['schreiber']) ? array() : reset($m['schreiber']);
    $allein = isset($x['erst']) && count($m['schreiber']) < 2 && $jetzt - (int) $x['erst'] >= MARSTEK_WACHE_AUFBEWAHREN_S;
    $l = $an && !$allein ? array_slice(array_unique(array_merge(array_filter(explode('|', $alt)), $neu)), -50) : array();
    if (implode('|', $l) !== $alt) { meld_merker_schreiben($f, implode('|', $l), 0600); }
    return $l;
}

/** Pfad des Merkers der Schreiber-Wache fuer Geraet $dev. */
function marstek_wache_datei($dev)
{
    return marstek_tmpdir() . '/schreiber_dev' . (int) $dev . '.json';
}

/** Eine Kennung fuer &von= und fuer die Liste: 1 bis 32 Zeichen aus A-Z a-z
 *  0-9 _ -. Ohne Punkt und Doppelpunkt - so verwechselt sie sich nie mit
 *  einer Adresse. Verankert mit \A und \z (Marstek-v1): "$" liesse ein
 *  angehaengtes Zeilenende durch ("loxone\n" galt als gueltig). */
function marstek_wache_kennung_gueltig($k)
{
    return is_string($k) && preg_match('/\A[A-Za-z0-9_\-]{1,32}\z/', $k) === 1;
}

/** Eine Absenderadresse (IPv4 oder IPv6) fuer die Liste. */
function marstek_wache_adresse_gueltig($a)
{
    return is_string($a) && $a !== '' && filter_var($a, FILTER_VALIDATE_IP) !== false;
}

/** Zwei Adressen gleich? IPv6 in jeder Schreibweise (::1 = 0:0:0:0:0:0:0:1). */
function marstek_wache_adresse_gleich($a, $b)
{
    if ((string) $a === (string) $b) {
        return true;
    }
    $x = @inet_pton((string) $a);
    $y = @inet_pton((string) $b);
    return $x !== false && $y !== false && $x === $y;
}

/** Der Absender dieser Anfrage, gesaeubert wie in marstek_anruf_log(). */
function marstek_wache_absender()
{
    $ip = isset($_SERVER['REMOTE_ADDR']) ? preg_replace('/[^0-9A-Fa-f:.]/', '', (string) $_SERVER['REMOTE_ADDR']) : '';
    return substr((string) $ip, 0, 45);
}

/**
 * Die Liste der erlaubten Schreiber zerlegen (rein).
 * Eintraege durch Komma, Semikolon oder Leerraum getrennt, je Eintrag eine
 * Kennung ("loxone"), eine Adresse ("192.168.178.10") oder beides
 * als Kennung@Adresse ("loxone@<Adresse>"). Hoechstens 16 Eintraege.
 * Rueckgabe: array(Eintraege array('von','ip'), unzulaessige Teile).
 */
function marstek_wache_liste($text)
{
    if (!is_string($text)) {
        return array(array(), array('?'));
    }
    $ein = array();
    $fehl = array();
    foreach (preg_split('/[\s,;]+/', trim($text)) as $teil) {
        if ($teil === '') {
            continue;
        }
        if (strpos($teil, '@') !== false) {
            list($von, $ip) = explode('@', $teil, 2);
            if (marstek_wache_kennung_gueltig($von) && marstek_wache_adresse_gueltig($ip)) {
                $ein[] = array('von' => $von, 'ip' => $ip);
                continue;
            }
        } elseif (marstek_wache_adresse_gueltig($teil)) {
            $ein[] = array('von' => '', 'ip' => $teil);
            continue;
        } elseif (marstek_wache_kennung_gueltig($teil)) {
            $ein[] = array('von' => $teil, 'ip' => '');
            continue;
        }
        $fehl[] = substr((string) preg_replace('/[^\x20-\x7E]/', '?', $teil), 0, 40);
    }
    if (count($ein) > 16) {
        $fehl[] = '> 16';
    }
    return array($ein, $fehl);
}

/** Steht der Schreiber Kennung@Absender in der Liste? (rein) */
function marstek_wache_erlaubt(array $eintraege, $von, $ip)
{
    foreach ($eintraege as $e) {
        if ($e['von'] !== '' && $e['von'] !== (string) $von) {
            continue;
        }
        if ($e['ip'] !== '' && !marstek_wache_adresse_gleich($e['ip'], $ip)) {
            continue;
        }
        return true;
    }
    return false;
}

/** Ist $v fuer diese Einstellung der Wache zulaessig? (rein, ohne Sprachdatei -
 *  der Endpunkt fragt das bei jedem Sollwert). Dieselben Grenzen wie in
 *  marstek_wert_pruefen(). */
function marstek_wache_wert_ok($k, $v)
{
    switch ($k) {
        case 'wache_ein':
        case 'wache_sperren_ein':
        case 'wache_lb_melden':
            return marstek_wert_ganz($v, 0, 1);
        case 'wache_fenster_min':
            return marstek_wert_ganz($v, 1, 120);
        case 'wache_erlaubt':
            if (!is_string($v) || strlen($v) > 512 || !marstek_wert_taugt($v)) {
                return false;
            }
            list(, $f) = marstek_wache_liste($v);
            return !$f;
    }
    return false;
}

/** Die Einstellungen der Wache aus einer Konfiguration. Was die eigene
 *  Pruefung nicht besteht (von Hand bearbeitet), gilt mit der Vorgabe. */
function marstek_wache_einstellungen(array $cfg)
{
    $v = marstek_vorgaben();
    $aus = array();
    foreach (array('wache_ein', 'wache_fenster_min', 'wache_sperren_ein', 'wache_lb_melden', 'wache_erlaubt') as $k) {
        $aus[$k] = (array_key_exists($k, $cfg) && marstek_wache_wert_ok($k, $cfg[$k])) ? $cfg[$k] : $v[$k];
    }
    $aus['wache_ein'] = (int) $aus['wache_ein'];
    $aus['wache_fenster_min'] = (int) $aus['wache_fenster_min'];
    $aus['wache_sperren_ein'] = (int) $aus['wache_sperren_ein'];
    $aus['wache_lb_melden'] = (int) $aus['wache_lb_melden'];
    $aus['wache_erlaubt'] = (string) $aus['wache_erlaubt'];
    return $aus;
}

/**
 * Das Urteil der Sperre (rein). Rueckgabe array(aktiv, erlaubt, fehler):
 * aktiv = Sperren an UND eine brauchbare Liste. fehler 'LISTE': Sperren an,
 * die Liste aber leer oder unbrauchbar - dann wirkt die Sperre NICHT (Kopf).
 */
function marstek_wache_sperre_urteil(array $w, $von, $ip)
{
    if ((int) $w['wache_sperren_ein'] !== 1) {
        return array(false, true, '');
    }
    list($ein, $fehl) = marstek_wache_liste((string) $w['wache_erlaubt']);
    if ($fehl || !$ein) {
        return array(false, true, 'LISTE');
    }
    return array(true, marstek_wache_erlaubt($ein, $von, $ip), '');
}

/**
 * Den Merker eines Geraets fortschreiben (rein, ohne Datei - Selbsttest).
 * $m: array('schreiber' => array('<von>@<ip>' => Eintrag), 'runde' => '', 'gemeldet' => ts)
 * Rueckgabe: array(Merker, Schreiber im Fenster (neueste zuerst), melden, neue Runde).
 * "Runde" ist die Menge der Schreiber im Fenster; gemeldet wird eine neue Runde
 * sofort, dieselbe hoechstens einmal je Fenster. Faellt die Runde auf einen
 * Schreiber zurueck, gilt die naechste zweite wieder als neu.
 */
function marstek_wache_fortschreiben(array $m, $von, $ip, $art, $abgewiesen, $jetzt, $fenster_s)
{
    $jetzt = (int) $jetzt;
    $liste = (isset($m['schreiber']) && is_array($m['schreiber'])) ? $m['schreiber'] : array();
    $schl = (string) $von . '@' . (string) $ip;
    $e = (isset($liste[$schl]) && is_array($liste[$schl])) ? $liste[$schl]
        : array('von' => (string) $von, 'ip' => (string) $ip, 'erst' => $jetzt, 'n' => 0, 'abgewiesen' => 0);
    $e['zuletzt'] = $jetzt;
    $e['n'] = (int) (isset($e['n']) ? $e['n'] : 0) + 1;
    $e['abgewiesen'] = (int) (isset($e['abgewiesen']) ? $e['abgewiesen'] : 0) + ($abgewiesen ? 1 : 0);
    $e['art'] = (string) $art;
    $liste[$schl] = $e;
    // Aufbewahren: 24 h (in beide Richtungen - eine zurueckgesprungene Uhr
    // laesst keinen Eintrag ewig stehen), hoechstens MARSTEK_WACHE_HOECHSTENS.
    foreach ($liste as $k => $x) {
        if (!is_array($x) || !isset($x['zuletzt'], $x['von'], $x['ip'])
                || abs($jetzt - (int) $x['zuletzt']) > MARSTEK_WACHE_AUFBEWAHREN_S) {
            unset($liste[$k]);
        }
    }
    uasort($liste, function ($a, $b) {
        return (int) $b['zuletzt'] - (int) $a['zuletzt'];
    });
    $liste = array_slice($liste, 0, MARSTEK_WACHE_HOECHSTENS, true);
    $fenster = array();
    foreach ($liste as $k => $x) {
        if (abs($jetzt - (int) $x['zuletzt']) < (int) $fenster_s) {
            $fenster[$k] = $x;
        }
    }
    $gemeldet = isset($m['gemeldet']) ? (int) $m['gemeldet'] : 0;
    $runde = '';
    $melden = false;
    $neu = false;
    if (count($fenster) > 1) {
        $k2 = array_keys($fenster);
        sort($k2, SORT_STRING);
        $runde = implode('|', $k2);
        $neu = ($runde !== (isset($m['runde']) ? (string) $m['runde'] : ''));
        $melden = $neu || abs($jetzt - $gemeldet) >= (int) $fenster_s;
        if ($melden) {
            $gemeldet = $jetzt;
        }
    } else {
        $gemeldet = 0;
    }
    return array(array('schreiber' => $liste, 'runde' => $runde, 'gemeldet' => $gemeldet),
                 array_values($fenster), $melden, $neu);
}

/** Die Schreiber einer Runde als Text fuer Protokoll und Meldung. */
function marstek_wache_text(array $fenster)
{
    $t = array();
    foreach ($fenster as $x) {
        $t[] = ((string) $x['von'] !== '' ? $x['von'] : 'ohne Kennung') . '@' . ((string) $x['ip'] !== '' ? $x['ip'] : '?')
             . ' (' . (int) $x['n'] . 'x' . (!empty($x['abgewiesen']) ? ', ' . (int) $x['abgewiesen'] . ' abgewiesen' : '')
             . ', zuletzt ' . date('H:i:s', (int) $x['zuletzt']) . ')';
    }
    return implode(', ', $t);
}

/** Den Merker oeffnen - mit close-on-exec ('e'): ein Kindprozess erbt die
 *  flock-Sperre sonst und haelt sie ueber das Ende des Endpunkts hinaus
 *  (gemessen an Bewaesserung und Sprachsteuerung: "Sperre vererbt sich an
 *  Kinder"). Rueckgabe Handle oder false; ein Verzeichnis an der Stelle ist false. */
function marstek_wache_oeffnen($f, $modus = 'c+')
{
    if (is_dir($f)) {
        return false;
    }
    return @fopen($f, $modus . 'e');
}

/**
 * Einen Befehl bei der Wache anmelden, je Geraet aus $devs. Faellt offen aus
 * (Kopf). $w: marstek_wache_einstellungen().
 * Rueckgabe: array('merker' => alle Merker gingen, 'anzahl' => groesste Zahl der Schreiber im Fenster).
 */
function marstek_wache_merken(array $devs, $von, $ip, $art, $abgewiesen, array $w)
{
    $aus = array('merker' => true, 'anzahl' => 0);
    $fenster_s = 60 * (int) $w['wache_fenster_min'];
    $jetzt = time();
    $an = (int) $w['wache_lb_melden'] === 1;
    foreach ($devs as $dev) {
        $dev = (int) $dev;
        $f = marstek_wache_datei($dev);
        $gesagt_datei = marstek_wache_runde_datei($dev);
        $erg = null;
        $fh = marstek_wache_oeffnen($f);
        if ($fh !== false) {
            $ende = microtime(true) + 2;
            $gesperrt = true;
            while (!@flock($fh, LOCK_EX | LOCK_NB)) {
                if (microtime(true) >= $ende) {
                    $gesperrt = false;
                    break;
                }
                usleep(20000);
            }
            if ($gesperrt) {
                $roh = (string) stream_get_contents($fh);
                $m = $roh === '' ? array() : json_decode($roh, true);
                if (!is_array($m)) {
                    // Unlesbar: neu beginnen - der Merker beobachtet nur. Eine Zeile,
                    // danach ist er wieder lesbar (kein Dauerprotokoll).
                    marstek_log('Der Merker der Schreiber-Wache fuer Geraet ' . $dev . ' war unlesbar ('
                        . strlen($roh) . ' Byte) und beginnt neu.');
                    $m = array();
                }
                list($m2, $fenster, $melden, $neu) = marstek_wache_fortschreiben($m, $von, $ip, $art, $abgewiesen, $jetzt, $fenster_s);
                $m2['lb_datei'] = 1;     // ohne dieses Feld ist die Runde im Merker schon gemeldet
                $inhalt = (string) json_encode($m2);
                if ($inhalt !== '' && ftruncate($fh, 0) && rewind($fh)
                        && fwrite($fh, $inhalt) === strlen($inhalt) && fflush($fh)) {
                    $erg = array($fenster, $melden, $neu, marstek_wache_lb_runde($gesagt_datei, $an, $m2, $jetzt,
                        empty($m['lb_datei']) && !empty($m['runde']) && meld_merker_lesen($gesagt_datei) === '' ? explode('|', (string) $m['runde']) : array()));
                }
                flock($fh, LOCK_UN);
            }
            fclose($fh);
        }
        $lf = 'wache_merker_dev' . $dev;
        if ($erg === null) {
            $aus['merker'] = false;
            marstek_log_if_changed($lf, 'Der Merker der Schreiber-Wache (' . $f . ') laesst sich nicht oeffnen, '
                . 'sperren oder schreiben - die Sollwerte fuer Geraet ' . $dev . ' gehen weiter hinaus, nur das '
                . 'Melden mehrerer Schreiber faellt aus, bis das behoben ist. Pruefen: Platz und Eigentuemer (loxberry).', 'merker');
            continue;
        }
        if (is_file(marstek_tmpdir() . '/last_' . $lf . '.txt')) {
            marstek_log_if_changed($lf, 'Der Merker der Schreiber-Wache fuer Geraet ' . $dev . ' ist wieder lesbar.', 'ok');
        }
        list($fenster, $melden, $neu, $gesagt) = $erg;
        $aus['anzahl'] = max($aus['anzahl'], count($fenster));
        if ($melden) {
            $text = 'Schreiber-Wache, Geraet ' . $dev . ': ' . count($fenster) . ' Schreiber in den letzten '
                  . (int) $w['wache_fenster_min'] . ' min - ' . marstek_wache_text($fenster)
                  . ((int) $w['wache_sperren_ein'] === 1 ? '.' : '. Nichts abgewiesen (Sperren aus).');
            marstek_log($text);
            if ($neu) { marstek_ereignis($text); }
            $runde = explode('|', $m2['runde']);
            if ($an && array_diff($runde, $gesagt) && marstek_melden(4, $text, 'wache_lb_melden')) { marstek_wache_lb_runde($gesagt_datei, true, $m2, $jetzt, $runde); }
        }
    }
    return $aus;
}

/** Die Schreiber eines Geraets fuer den Reiter Test, neueste zuerst.
 *  Rueckgabe array(zustand, eintraege): 'ok' | 'leer' (kein Befehl in 24 h
 *  oder seit dem Start) | 'merker' (nicht lesbar). */
function marstek_wache_lesen($dev)
{
    $f = marstek_wache_datei($dev);
    if (!file_exists($f)) {
        return array('leer', array());
    }
    $fh = marstek_wache_oeffnen($f, 'r');
    if ($fh === false) {
        return array('merker', array());
    }
    $ende = microtime(true) + 2;
    $ok = true;
    while (!@flock($fh, LOCK_SH | LOCK_NB)) {
        if (microtime(true) >= $ende) {
            $ok = false;
            break;
        }
        usleep(20000);
    }
    $roh = $ok ? (string) stream_get_contents($fh) : '';
    if ($ok) {
        flock($fh, LOCK_UN);
    }
    fclose($fh);
    $m = ($ok && $roh !== '') ? json_decode($roh, true) : ($ok ? array() : null);
    if (!is_array($m)) {
        return array('merker', array());
    }
    $aus = array();
    $liste = (isset($m['schreiber']) && is_array($m['schreiber'])) ? $m['schreiber'] : array();
    foreach ($liste as $x) {
        if (!is_array($x) || !isset($x['zuletzt'], $x['n']) || abs(time() - (int) $x['zuletzt']) > MARSTEK_WACHE_AUFBEWAHREN_S) {
            continue;
        }
        $aus[] = array('von' => isset($x['von']) && is_string($x['von']) ? $x['von'] : '',
                       'ip' => isset($x['ip']) && is_string($x['ip']) ? $x['ip'] : '',
                       'erst' => (int) (isset($x['erst']) ? $x['erst'] : 0), 'zuletzt' => (int) $x['zuletzt'],
                       'n' => (int) $x['n'], 'abgewiesen' => (int) (isset($x['abgewiesen']) ? $x['abgewiesen'] : 0),
                       'art' => isset($x['art']) && is_string($x['art']) ? $x['art'] : '');
    }
    usort($aus, function ($a, $b) {
        return $b['zuletzt'] - $a['zuletzt'];
    });
    return array($aus ? 'ok' : 'leer', $aus);
}

/* ---------------- Auto-Fallback (Cron, minutlich) ---------------- */

/** Der Zeitpunkt des letzten Sollwerts, zu dem der misslungene Rueckfall schon gemeldet ist. */
function marstek_fallback_merker($dev) {
    return marstek_datadir() . '/fallback_gemeldet_dev' . (int) $dev;
}

/**
 * Kam laenger als fallback_min Minuten kein Passiv-Sollwert mehr (z. B. Loxone
 * ausgefallen), wird das Geraet in den Auto-Modus zurueckgegeben, damit es sich
 * selbst managt. 0 = aus. Der 240-s-Watchdog stoppt nur; das hier gibt die Regie ab.
 */
function marstek_fallback_check() {
    $cfg = marstek_config();
    $min = (int) $cfg['fallback_min'];
    if ($min <= 0) {
        return;
    }
    foreach (marstek_devices() as $n => $d) {
        $s = marstek_soll_lesen($n);
        if ($s['ts'] <= 0) {
            continue; // kein Passiv-Betrieb aktiv
        }
        if (time() - $s['ts'] > $min * 60) {
            /* BERICHTIGT 04.09.2026 - einmal melden, nicht jede Minute.
             *
             * marstek_set_mode() loescht den Sollwert-Merker nur bei ok = 1.
             * Kommt der Fallback nicht durch - Geraet stumm, oder der
             * Hauptschalter steht auf aus -, blieb der Merker liegen, und der
             * naechste Minutentakt machte dasselbe noch einmal. Gemessen,
             * drei Durchgaenge mit steuerung_ein = 0: drei gleichlautende
             * Protokollzeilen, Merker danach noch da. Mit eingeschalteten
             * Benachrichtigungen waere das eine Meldung je Minute - genau das,
             * was marstek_ausfall_zaehlen() zwei Bildschirmseiten weiter oben
             * ausdruecklich vermeidet.
             */
            $cfg_h = marstek_config();
            if (empty($cfg_h['steuerung_ein'])) {
                marstek_log_if_changed('fallback_dev' . $n,
                    'Auto-Fallback faellig, aber der Hauptschalter steht auf aus.', 'aus');
                continue;
            }
            $merker = marstek_fallback_merker($n);
            list($ok, ) = marstek_set_mode('auto', $n);
            $minuten = (int) round((time() - $s['ts']) / 60);
            if ($ok) {
                marstek_log('Auto-Fallback (Geraet ' . $n . '): ' . $minuten
                    . ' min kein Sollwert -> Auto-Modus (ok=1)');
                if (marstek_ansage_anlass_an('sollwert')) {     // 1.1.30, ab Werk aus
                    marstek_ansage_legen(array(array('schluessel' => 'sollwert|' . (int) $n, 'text' => sprintf(marstek_t('ANSAGEPLUGIN.SATZ_SOLLWERT'), $d['name']))));
                }
                marstek_melden(4, $d['name'] . ': seit ' . $minuten . ' Minuten kein Sollwert aus Loxone - '
                    . 'der Speicher wurde in den Auto-Modus zurueckgegeben.');
                continue;
            }
            $gemerkt = meld_merker_lesen($merker);
            $frueher = marstek_tmpdir() . '/fallback_gemeldet_dev' . (int) $n;     // Merker ohne Zeitpunkt, nach einem Update
            if (is_file($frueher)) {
                if ($gemerkt === '' && filemtime($frueher) >= $s['ts']) { meld_merker_schreiben($merker, $gemerkt = (string) $s['ts']); }
                @unlink($frueher);
            }
            $stand = $s['ts'] . (empty($cfg['melden_ein']) ? ' aus' : '');
            if ($gemerkt === $stand) { continue; }
            meld_merker_schreiben($merker, $stand);
            if ($gemerkt !== (string) $s['ts']) {     // sonst eben ausgeschaltet
                marstek_log('Auto-Fallback (Geraet ' . $n . '): ' . $minuten
                    . ' min kein Sollwert, aber der Speicher nimmt den Auto-Modus nicht an '
                    . '(ok=0). Weitere Versuche werden nicht mehr gemeldet.');
                marstek_melden(3, $d['name'] . ': seit ' . $minuten . ' Minuten kein Sollwert aus '
                    . 'Loxone, und der Speicher nimmt den Auto-Modus nicht an.');
            }
        }
    }
}

/* ---------------- Modbus TCP (nur LESEND - Energiezaehler) ----------------
 * Venus E Gen 3.0 bietet ab Firmware 144 Modbus TCP direkt ueber das LAN-Kabel
 * (Port 502, Unit-ID 1) - ohne RS485-Adapter. Das Plugin nutzt Modbus bewusst
 * NUR LESEND fuer die kWh-Zaehler des Geraets (gesamt/Tag/Monat), Zyklen und
 * Wirkungsgrad. Die STEUERUNG bleibt auf der UDP-API, weil nur deren
 * Passiv-Modus einen Watchdog (cd_time) hat - der Modbus-Force-Modus liefe
 * bei einem Loxone-Ausfall ungebremst weiter.
 * Registerbelegung (Venus E v3): siehe github.com/ViperRNMC/marstek_venus_modbus
 */

/** Holding-Register lesen (FC3). Rueckgabe: Array von uint16 oder null.
 *  Mit automatischem Wiederholversuch - das Geraet verweigert gern schnell
 *  aufeinanderfolgende TCP-Verbindungen. */
function marstek_modbus_read($ip, $addr, $count, $port = 502, $unit = 1, $tmo = 3) {
    for ($try = 0; $try < 2; $try++) {
        $r = marstek_modbus_read_once($ip, $addr, $count, $port, $unit, $tmo);
        if ($r !== null) {
            return $r;
        }
        usleep(400000);
    }
    return null;
}

function marstek_modbus_read_once($ip, $addr, $count, $port = 502, $unit = 1, $tmo = 3) {
    $errno = 0; $errstr = '';
    $fp = @fsockopen($ip, $port, $errno, $errstr, $tmo);
    if (!$fp) {
        return null;
    }
    stream_set_timeout($fp, $tmo);
    $tid = rand(1, 60000);
    // MBAP: TransaktionsID, Protokoll 0, Laenge 6, UnitID | PDU: FC3, Adresse, Anzahl
    fwrite($fp, pack('nnnCCnn', $tid, 0, 6, $unit, 3, $addr, $count));
    $need = 9 + 2 * $count; // MBAP(7) + FC(1) + ByteCount(1) + Daten
    $buf = '';
    while (strlen($buf) < $need) {
        $chunk = fread($fp, $need - strlen($buf));
        if ($chunk === false || $chunk === '') {
            break;
        }
        $buf .= $chunk;
    }
    fclose($fp);
    if (strlen($buf) < 9 || ord($buf[7]) !== 3) {
        return null; // Fehlerantwort oder unvollstaendig
    }
    $regs = array();
    for ($i = 0; $i < $count && 9 + 2 * $i + 1 < strlen($buf); $i++) {
        $regs[] = (ord($buf[9 + 2 * $i]) << 8) | ord($buf[9 + 2 * $i + 1]);
    }
    return count($regs) === $count ? $regs : null;
}

/** uint32 aus zwei Registern (High-Word zuerst). */
function marstek_u32($regs, $i) {
    return isset($regs[$i], $regs[$i + 1]) ? $regs[$i] * 65536 + $regs[$i + 1] : 0;
}

/**
 * Die kWh-Zaehler ermitteln, die Tagesbilanz fortschreiben und das Ergebnis
 * per MQTT melden.
 *
 * Die Meldung sitzt bewusst in dieser Huelle und nicht in der Ermittlung:
 * die hat fuenf Ruecksprungstellen (Modbus aus, Zwischenspeicher, keine
 * Antwort mit und ohne alten Stand, frische Werte), und an vier davon haette
 * man die Meldung vergessen koennen. Hier gibt es nur eine.
 */
function marstek_energy($dev = 1, $force = false) {
    $e = marstek_energy_ermitteln($dev, $force);
    marstek_bilanz_fortschreiben($dev, $e);
    marstek_mqtt_publish_energy($e, $dev);
    return $e;
}

function marstek_energy_ermitteln($dev = 1, $force = false) {
    $d = marstek_dev($dev);
    // Gruppe 1 (1.1.25, Entwurf mv 2.3 d): nie gelesen ist -1, nicht 0 (EFF 0 widersprach schon der Feldbedeutung
    // "-1 = noch zu wenige Zyklen").
    $off = array('ok' => 0, 'chgt' => -1, 'dist' => -1, 'chgd' => -1, 'disd' => -1,
                 'chgm' => -1, 'dism' => -1, 'cyc' => -1, 'eff' => -1, 'ts' => time(), 'mess' => 0);
    if ($d === null || empty($d['modbus'])) {
        return $off; // Modbus fuer dieses Geraet nicht aktiviert
    }
    $cache = marstek_tmpdir() . '/energy_dev' . (int) $dev . '.json';
    if (!$force && is_file($cache) && time() - filemtime($cache) < 300) {
        $c = json_decode((string) file_get_contents($cache), true);
        if (is_array($c)) {
            return $c;
        }
    }
    // 33000..33011: Laden/Entladen gesamt, Tag, Monat (je uint32, 0,01 kWh)
    $e = marstek_modbus_read($d['ip'], 33000, 12);
    usleep(300000); // Verbindungspause - das Geraet mag keine schnellen Folgeverbindungen
    // 34002: SOC, 34003: Zyklenzaehler
    $c2 = marstek_modbus_read($d['ip'], 34002, 2);
    // Rohwerte fuer die Debug-Ansicht merken (KEIN erneutes Lesen im Debug -
    // das Geraet mag keine schnell aufeinanderfolgenden Modbus-Verbindungen)
    @file_put_contents(marstek_tmpdir() . '/energy_raw_dev' . (int) $dev . '.json',
        json_encode(array('regs_33000' => $e, 'regs_34002' => $c2, 'ts' => time())));
    if ($e === null) {
        marstek_log_if_changed('energy_dev' . (int) $dev, 'Modbus TCP keine Antwort (Port 502)', 'ok=0');
        // WICHTIG: letzte bekannte Zaehlerstaende behalten (ok=0), NICHT auf 0 fallen -
        // sonst wuerden Monats-/Wochenbilanzen in Loxone bei einem Ausfall kippen.
        if (is_file($cache)) {
            $c = json_decode((string) file_get_contents($cache), true);
            if (is_array($c) && !empty($c['chgt'])) {
                $c['ok'] = 0;
                $c['ts'] = time();
                if (!isset($c['mess'])) { $c['mess'] = 0; }
                marstek_write_json($cache, $c);
                return $c;
            }
        }
        marstek_write_json($cache, $off);
        return $off;
    }
    $out = array(
        'ok' => 1,
        'chgt' => round(marstek_u32($e, 0) * 0.01, 2),
        'dist' => round(marstek_u32($e, 2) * 0.01, 2),
        'chgd' => round(marstek_u32($e, 4) * 0.01, 2),
        'disd' => round(marstek_u32($e, 6) * 0.01, 2),
        'chgm' => round(marstek_u32($e, 8) * 0.01, 2),
        'dism' => round(marstek_u32($e, 10) * 0.01, 2),
        'cyc' => is_array($c2) && isset($c2[1]) ? (int) $c2[1] : 0,
        'ts' => time(),
        'mess' => time(),
    );
    // BERICHTIGT 06.09.2026 - "Wirkungsgrad gesamt" war keiner.
    //
    // Gerechnet wird abgegeben durch geladen, beides Lebensdauerzaehler. Am
    // 05.09.2026 an der Anlage gemessen: CHGT=35,34 DIST=7,80 CYC=4, macht
    // EFF=22,1. In Loxone stand also die Kachel Wirkungsgrad gesamt auf
    // 22,1 Prozent, waehrend eine LiFePO4 bei rund 90 % liegt. Die Zahl war
    // nicht
    // ungenau - sie beantwortete eine andere Frage: nach vier Zyklen steckt
    // der groesste Teil der geladenen Energie noch im Speicher.
    //
    // Der Quotient naehert sich dem Wirkungsgrad erst, wenn der Durchsatz die
    // gespeicherte Menge deutlich uebersteigt. Deshalb die Schwelle. Bis
    // dahin der Fehlwert -1, wie bei jedem anderen Feld, das noch nichts
    // sagen kann - lieber "weiss ich nicht" als eine falsche Zahl.
    $out['eff'] = ($out['cyc'] >= MARSTEK_EFF_ZYKLEN && $out['chgt'] > 0)
        ? round($out['dist'] / $out['chgt'] * 100, 1)
        : -1;
    marstek_write_json($cache, $out);
    marstek_log_if_changed('energy_dev' . (int) $dev,
        'OK CHGD=' . $out['chgd'] . ' DISD=' . $out['disd'] . ' CYC=' . $out['cyc'], 'ok=1');
    return $out;
}

/* ---------------- Tagesbilanz fortschreiben ----------------
 *
 * CHGD/DISD (Tag) und CHGM/DISM (Monat) kommen aus den Geraeteregistern, und
 * das Geraet setzt sie zurueck: der Wert vom 31. ist am 1. weg. Wer in Loxone
 * keine Statistik gebaut hat, hat keine Historie.
 *
 * Fortgeschrieben wird der TAGESHOECHSTSTAND, nicht der Momentanwert - der
 * Zaehler eines Tages waechst monoton, der Hoechststand ist damit sein
 * Abschluss. Ein Tag, an dem gar nichts gemessen wurde, bekommt KEINE
 * Nullzeile: eine 0 hiesse "nichts geladen", und das ist etwas anderes als
 * "nicht gemessen".
 */
/**
 * 1.1.32 (MV-1): Welchem Tag gehoert dieser Zaehlerstand? Rein, ohne Datei (Selbsttest).
 *
 * Bis 1.1.31 ging jeder Wert auf den Kalendertag des Aufrufs. Nach Mitternacht liefert der erste Lauf aber
 * noch den Zwischenspeicher (300 s) von gestern, oder das Geraet hat seine Tageszaehler noch nicht
 * zurueckgesetzt. Die Zeile von heute begann dann mit dem Vortageswert, und der Hoechststand hielt ihn den
 * ganzen Tag (gemessen: 7,5 kWh geladen an einem Tag mit 0,4 kWh, Gesamtsumme doppelt).
 * Jetzt zaehlt der Zeitpunkt der Messung. Fehlt die Zeile von heute, und der Wert ist derselbe wie der
 * Abschluss von gestern oder in der ersten Stunde nicht kleiner, gehoert er ebenfalls zu gestern: echte
 * Tageszaehler stehen um diese Zeit nicht ueber einem ganzen Vortag. Zaehlt das Geraet mit einer um mehr als
 * eine Stunde falschen Uhr, greift das nicht - das ist nicht gemessen.
 */
function marstek_bilanz_tag(array $e, array $zeilen, $jetzt) {
    $heute = date('Y-m-d', $jetzt);
    $mess = !empty($e['mess']) ? date('Y-m-d', (int) $e['mess']) : $heute;
    if ($mess < $heute) {
        return $mess;
    }
    $gestern = date('Y-m-d', strtotime('yesterday', $jetzt));
    if (isset($zeilen[$heute]) || !isset($zeilen[$gestern])) {
        return $heute;
    }
    $chg = round((float) $e['chgd'], 2);
    $dis = round((float) $e['disd'], 2);
    $ab = $zeilen[$gestern];
    if ($chg + $dis <= 0 || $ab[0] + $ab[1] <= 0 || $chg < $ab[0] || $dis < $ab[1]) {
        return $heute;
    }
    $gleich = $chg == $ab[0] && $dis == $ab[1];
    return ($gleich || $jetzt - strtotime('today', $jetzt) < 3600) ? $gestern : $heute;
}

function marstek_bilanz_fortschreiben($dev, array $e, $jetzt = null) {
    if (empty($e['ok'])) {
        return;
    }
    /* BERICHTIGT 04.09.2026 - zwei Wachen, beide aus demselben Grund wie bei
     * marstek_history_add(): der Endpunkt liest, der Takt schreibt.
     *
     * Bis 1.1.4 schrieb diese Funktion die Datei bei JEDEM Aufruf neu, auch
     * wenn sich kein Zaehlerstand geaendert hatte - und Aufrufer waren der
     * Minutencron UND jeder ?energy-Abruf aus Loxone. Gemessen, dreimal
     * derselbe Datensatz: drei verschiedene Inodes, gleiche Pruefsumme.
     * Das sind 1440 Schreibvorgaenge je Tag und Geraet auf die
     * Speicherkarte, dazu die Abrufe des Miniservers.
     */
    if (empty($GLOBALS['marstek_ist_takt'])) {
        return;
    }
    $f = marstek_datadir() . '/bilanz_dev' . (int) $dev . '.csv';
    $zeilen = marstek_bilanz_lesen($dev);
    $tag = marstek_bilanz_tag($e, $zeilen, $jetzt === null ? time() : (int) $jetzt);   // 1.1.32 (MV-1)
    $chg = (float) $e['chgd'];
    $dis = (float) $e['disd'];
    if (isset($zeilen[$tag])) {
        // Hoechststand halten. Ein kleinerer Wert heisst Tageswechsel im
        // Geraet oder ein Neustart - beides darf den Abschluss nicht kuerzen.
        $chg = max($chg, $zeilen[$tag][0]);
        $dis = max($dis, $zeilen[$tag][1]);
    }
    $zeilen[$tag] = array(round($chg, 2), round($dis, 2));
    ksort($zeilen);
    if (count($zeilen) > 800) {
        $zeilen = array_slice($zeilen, -800, null, true);
    }
    $text = '';
    foreach ($zeilen as $tag => $w) {
        $text .= $tag . ';' . $w[0] . ';' . $w[1] . "\n";
    }
    // Nur schreiben, wenn sich wirklich etwas geaendert hat.
    clearstatcache(true, $f);
    if (is_file($f) && (string) @file_get_contents($f) === $text) {
        return;
    }
    marstek_write_atomic($f, $text);
}

/** Tagesbilanz lesen: array('YYYY-MM-DD' => array(geladen, abgegeben)). */
function marstek_bilanz_lesen($dev) {
    $f = marstek_datadir() . '/bilanz_dev' . (int) $dev . '.csv';
    $out = array();
    if (is_file($f)) {
        foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: array() as $z) {
            $c = explode(';', $z);
            if (count($c) >= 3) { $out[$c[0]] = array((float) $c[1], (float) $c[2]); }
        }
    }
    return $out;
}

/**
 * Summe ueber einen Zeitraum: 'woche', 'monat', 'jahr', 'gesamt'.
 * Rueckgabe: array(tage, chg, dis, eff). eff nur, wenn BEIDE Reihen tragen -
 * eine Arbeitszahl aus einer halben Bilanz sieht richtig aus und ist es nicht.
 */
function marstek_bilanz_summe($dev, $zeitraum = 'monat') {
    $von = '0000-00-00';
    if ($zeitraum === 'woche') { $von = date('Y-m-d', strtotime('-6 days')); }
    if ($zeitraum === 'monat') { $von = date('Y-m-01'); }
    if ($zeitraum === 'jahr')  { $von = date('Y-01-01'); }
    $chg = 0.0; $dis = 0.0; $tage = 0;
    foreach (marstek_bilanz_lesen($dev) as $tag => $w) {
        if (strcmp((string) $tag, $von) < 0) { continue; }
        $chg += $w[0]; $dis += $w[1]; $tage++;
    }
    $eff = ($chg >= 1.0 && $dis >= 1.0) ? round($dis / $chg * 100, 1) : 0;
    return array('tage' => $tage, 'chg' => round($chg, 2), 'dis' => round($dis, 2), 'eff' => $eff);
}

/* ---------------- Summe ueber alle Speicher ----------------
 *
 * Bei mehreren Speichern brauchte Loxone bisher je einen virtuellen Eingang
 * und musste selbst rechnen - ungewichtet, denn die Kapazitaet kennt es
 * nicht. Bei einem Venus E Gen 3.0 (5,12 kWh) neben einem Venus E Mini
 * (2 kWh) ist ein ungewichteter Mittelwert falsch.
 *
 * FAIL CLOSED: fehlt bei EINEM Speicher die Kapazitaet oder antwortet einer
 * nicht, gibt es keinen gewichteten Ladezustand (-1) und keine Restmenge.
 * Eine Teilsumme ist schlimmer als kein Wert.
 *
 * Das Alter der Summe ist das GROESSTE der Teilalter.
 */
function marstek_summe() {
    $devs = marstek_devices();
    $n = count($devs);
    $nok = 0; $kapaz = 0.0; $gewicht = 0.0; $batp = 0; $alter = 0; $nie = 0;
    $alle_kwh = $n > 0;
    foreach ($devs as $i => $d) {
        $cache = marstek_tmpdir() . '/status_dev' . $i . '.json';
        $st = is_file($cache) ? json_decode((string) @file_get_contents($cache), true) : null;
        if (!is_array($st) || empty($st['mess'])) {
            $nie++;          // C6: noch nie gemessen
        }
        if (!is_array($st) || empty($st['ok'])) {
            $nok++;
            continue;
        }
        $mess = (int) (isset($st['mess']) ? $st['mess'] : 0);
        $alter = max($alter, $mess > 0 ? time() - $mess : 999999);
        $batp += (int) $st['batp'];
        if ($d['kwh'] > 0) {
            $kapaz += $d['kwh'];
            $gewicht += $d['kwh'] * (float) $st['soc'];
        } else {
            $alle_kwh = false;
        }
    }
    $ok = ($n > 0 && $nok === 0) ? 1 : 0;
    $soc = ($ok && $alle_kwh && $kapaz > 0) ? round($gewicht / $kapaz, 1) : -1;
    return array(
        'ok'      => $ok,
        'n'       => $n,
        'nok'     => $nok,
        'soc'     => $soc,
        'kapaz'   => ($ok && $alle_kwh) ? round($kapaz, 2) : -1,
        'restkwh' => ($soc >= 0 && $kapaz > 0) ? round($kapaz * $soc / 100, 2) : -1,
        'batp'    => $ok ? $batp : 0,
        'alter'   => $ok ? $alter : -1,
        'nie'     => $nie,
    );
}

/* ---------------- Geraetesuche im Netz ----------------
 *
 * Die halbe Arbeit stand seit jeher in der Diagnose: ein Rundruf mit
 * Marstek.GetDevice und das Ablesen der Absenderadresse. Nur leitete sich das
 * Rundruf-Ziel aus der SCHON EINGETRAGENEN IP ab - also genau dann nutzlos,
 * wenn man die IP noch nicht kennt.
 *
 * Rueckgabe: array(Liste, Meldung). Je Eintrag ip, model, fw.
 */
function marstek_suche($sekunden = 3, $port = 30000) {
    if (!marstek_broadcast_moeglich()) {
        return array(array(), 'Die Suche braucht einen Rundruf, und der braucht die PHP-Erweiterung '
            . 'sockets. Sie fehlt auf diesem LoxBerry. Die Geraete-IP laesst sich stattdessen in der '
            . 'Geraeteliste des Routers ablesen.');
    }
    $frage = json_encode(array('id' => 77777, 'method' => 'Marstek.GetDevice',
                               'params' => array('ble_mac' => '0')));
    $liste = array();
    $meldungen = array();
    foreach (marstek_rundruf_adressen() as $bc) {
        list($antworten, $fehler) = marstek_udp_rundruf($bc, $port, $frage, $sekunden, 20);
        if ($fehler !== '') { $meldungen[] = $fehler; continue; }
        foreach ($antworten as $a) {
            $j = @json_decode($a['roh'], true);
            if (!is_array($j)) { continue; }
            $r = isset($j['result']) && is_array($j['result']) ? $j['result'] : array();
            $ip = $a['von'];
            $liste[$ip] = array(
                'ip'    => $ip,
                'model' => isset($r['device']) ? (string) $r['device'] : '',
                'fw'    => isset($r['ver']) ? (int) $r['ver'] : 0,
            );
        }
    }
    ksort($liste);
    return array(array_values($liste), implode(' ', $meldungen));
}

/* ---------------- Diagnose (Selbsttest fuer die Fehlersuche) ---------------- */

function marstek_diag($dev = 1) {
    $out = array();
    $d = marstek_dev($dev);
    if ($d === null) {
        return array('Geraet ' . (int) $dev . ' ist nicht konfiguriert (Plugin-Oberflaeche oeffnen).');
    }
    $out[] = 'Geraet ' . (int) $dev . ': ' . $d['name'] . ' - IP ' . $d['ip'] . ', UDP-Port ' . $d['port']
           . ', kWh-Zaehler (Modbus): ' . ($d['modbus'] ? 'ein' : 'aus');
    $out[] = 'UDP ueber Datenstroeme (Kern-PHP): verfuegbar';
    $out[] = 'Rundruf (PHP-Erweiterung sockets): ' . (marstek_broadcast_moeglich() ? 'verfuegbar'
        : 'FEHLT - Unicast und MQTT laufen trotzdem, nur Rundruf und Geraetesuche fallen aus');
    // 1) UDP-Unicast mit langem Timeout
    $r = marstek_rpc('ES.GetStatus', null, $dev, 1, 5);
    if (is_array($r) && !isset($r['_error'])) {
        $out[] = 'UDP-Unicast ES.GetStatus: ANTWORT OK nach ' . (int) $GLOBALS['marstek_last_ms'] . ' ms -> lokale API funktioniert';
    } elseif (is_array($r)) {
        $out[] = 'UDP-Unicast ES.GetStatus: FEHLER: ' . $r['_error'];
    } elseif ((int) $GLOBALS['marstek_last_verworfen'] > 0) {
        $out[] = 'UDP-Unicast ES.GetStatus an ' . $d['ip'] . ':' . $d['port'] . ': ANTWORT VERWORFEN (id passt nicht, '
               . (int) $GLOBALS['marstek_last_verworfen'] . 'x) -> das Geraet antwortet, die Kennung gehoert zu keiner eigenen Anfrage';
    } else {
        $out[] = 'UDP-Unicast ES.GetStatus an ' . $d['ip'] . ':' . $d['port'] . ': KEINE ANTWORT (5 s Timeout)';
    }
    // 2) UDP-Rundruf (manche Firmwaren antworten nur darauf; findet auch falsche IPs)
    $bc = marstek_broadcast_zu($d['ip']);
    $frage = json_encode(array('id' => 77777, 'method' => 'Marstek.GetDevice', 'params' => array('ble_mac' => '0')));
    list($ant, $fehler) = marstek_udp_rundruf($bc, $d['port'], $frage, 5, 8);
    if ($fehler !== '') {
        $out[] = 'UDP-Rundruf an ' . $bc . ':' . $d['port'] . ': ' . $fehler;
    } elseif ($ant) {
        $out[] = 'UDP-Rundruf an ' . $bc . ':' . $d['port'] . ': ANTWORT von ' . $ant[0]['von']
               . ' -> ' . substr($ant[0]['roh'], 0, 160);
    } else {
        $out[] = 'UDP-Rundruf an ' . $bc . ':' . $d['port'] . ': keine Antwort';
    }
    // 3) Modbus TCP: Verbindung + Geraetename-Register 31000
    $errno = 0; $errstr = '';
    $fp = @fsockopen($d['ip'], 502, $errno, $errstr, 3);
    if ($fp) {
        fclose($fp);
        usleep(300000); // dem Geraet Luft lassen - es mag keine schnellen Folgeverbindungen
        $regs = marstek_modbus_read($d['ip'], 31000, 10);
        if (is_array($regs)) {
            $name = '';
            foreach ($regs as $w) {
                $name .= chr(($w >> 8) & 0xff) . chr($w & 0xff);
            }
            $name = trim($name);
            $out[] = 'Modbus TCP Port 502: Verbindung OK, Geraetename-Register 31000: "' . ($name !== '' ? $name : '(leer)') . '"';
        } else {
            $out[] = 'Modbus TCP Port 502: Verbindung OK, aber Register-Antwort fehlgeschlagen (Unit-ID? Firmware?)';
        }
    } else {
        $out[] = 'Modbus TCP Port 502: KEINE Verbindung (' . (int) $errno . ')';
    }
    return $out;
}

/* ---------------- Spot-Ranking (aWATTar) ---------------- */

/**
 * Spotpreise bei aWATTar holen und in den Zwischenspeicher legen.
 *
 * NUR AUS DEM CRON AUFRUFEN - niemals aus marstek.php.
 *
 * Bis 1.0.3 stand dieser Abruf mitten in marstek_ranks(), und die wird vom
 * Miniserver-Endpunkt ?ranks aufgerufen. Ist aWATTar langsam oder haengt
 * (Verbindung wird angenommen, aber nicht beantwortet), blockierte der
 * Endpunkt bis zum Zeitablauf - und zwar ZWEIMAL, weil die Schleife heute und
 * morgen abfragt. Nachgemessen gegen einen Server, der annimmt und schweigt:
 *
 *     marstek.php?ranks blockiert 20,0 Sekunden
 *
 * Loxone fragt den virtuellen Eingang im Minutentakt ab. Zwanzig Sekunden
 * Blockade je Abruf belegen einen HTTP-Eingangsstrang des Miniservers, und
 * davon hat er wenige. Ein Endpunkt, den eine fremde Webseite lahmlegen kann,
 * gehoert nicht an den Miniserver.
 *
 * Seither: der Cron holt, der Endpunkt liest nur noch die Datei. Faellt
 * aWATTar aus, bleibt der letzte Stand stehen und ?ranks antwortet weiter in
 * Millisekunden - mit aelteren, aber brauchbaren Zahlen.
 */
/**
 * 1.1.32 (MV-2): Muss dieser Tag jetzt geholt werden? Rein, ohne Datei (Selbsttest).
 *
 * Bis 1.1.31 ging ohne Datei fuer morgen jede Minute ein Abruf hinaus, dazu heute alle 15 Minuten: rund
 * 980 am Tag (gerechnet), obwohl sich ein vollstaendiger Tag der Boerse nicht mehr aendert. Jetzt: ein
 * vollstaendiger Tag nie wieder, morgen erst ab 13 Uhr, und zwischen zwei Versuchen 15 Minuten - auch nach
 * einem Fehlversuch. $eintraege: Preise in der Datei (0 = keine), $versuch_alter: Sekunden seit dem
 * letzten Versuch fuer diesen Platz, -1 = keiner.
 */
function marstek_spot_faellig($startTs, $jetzt, $eintraege, $versuch_alter) {
    $stunden = (int) round((strtotime('+1 day', $startTs) - $startTs) / 3600);
    if ($eintraege >= $stunden) {
        return false;
    }
    if ($startTs > $jetzt && (int) date('G', $jetzt) < 13) {
        return false;
    }
    return !($versuch_alter >= 0 && $versuch_alter < 900);
}

function marstek_spot_fetch() {
    $cfg = marstek_config();
    $tld = $cfg['awattar'] === 'at' ? 'at' : 'de';
    $geholt = 0;
    foreach (array('heute' => strtotime('today 00:00'), 'morgen' => strtotime('tomorrow 00:00')) as $mv_platz => $startTs) {
        $cache = marstek_tmpdir() . '/spot_' . date('Ymd', $startTs) . '.cache';
        // 1.1.32 (MV-2): siehe marstek_spot_faellig(). Der Merker traegt die Zeit, auch die eines Fehlversuchs.
        $mv_merker = marstek_tmpdir() . '/spot_versuch_' . $mv_platz;
        $mv_zuletzt = is_file($mv_merker) ? (int) @file_get_contents($mv_merker) : 0;
        $mv_jetzt = time();
        if (!marstek_spot_faellig($startTs, $mv_jetzt,
                is_file($cache) ? substr_count((string) @file_get_contents($cache), 'marketprice') : 0,
                ($mv_zuletzt > 0 && $mv_zuletzt <= $mv_jetzt) ? $mv_jetzt - $mv_zuletzt : -1)) {
            continue;
        }
        @file_put_contents($mv_merker, (string) $mv_jetzt);
        $start = $startTs * 1000;
        // 1.1.32 (MV-3): Tagesende aus dem Kalender - am 25-Stunden-Tag fehlte sonst 23:00 (wie spot_lib.php).
        $end = strtotime('+1 day', $startTs) * 1000;
        $url = 'https://api.awattar.' . $tld . '/v1/marketdata?start=' . $start . '&end=' . $end;
        $ctx = stream_context_create(array('http' => array(
            'timeout' => 10, 'user_agent' => 'LoxBerry Marstek')));
        $neu = @file_get_contents($url, false, $ctx);
        if ($neu !== false && strpos($neu, 'marketprice') !== false) {
            marstek_write_atomic($cache, $neu);
            $geholt++;
        }
        // Kein else: eine vorhandene aeltere Datei bleibt unangetastet
        // stehen. Sie ist besser als gar nichts.
    }
    @file_put_contents(marstek_tmpdir() . '/spot_lauf', (string) time());
    return $geholt;
}

/**
 * Rang der aktuellen Stunde - und das Ergebnis per MQTT melden.
 *
 * Wie bei den Energiezaehlern sitzt die Meldung in einer Huelle: die
 * Ermittlung hat mehrere Ruecksprungstellen, und eine davon ist der Fall
 * "keine Preise da". Auch der gehoert gemeldet, sonst steht im Broker der
 * Rang von gestern und sieht aus wie der von heute.
 */
function marstek_ranks($debug = false) {
    $r = marstek_ranks_ermitteln($debug);
    marstek_mqtt_publish_ranks($r);
    return $r;
}

/**
 * Rang der aktuellen Stunde im rollenden 24-Stunden-Fenster.
 *
 * Liest ausschliesslich den Zwischenspeicher - siehe marstek_spot_fetch().
 *
 * NEU in 1.1.0:
 *   - ERRC sagt, WARUM es keine Raenge gibt. Bis 1.0.16 kam stumm
 *     ok=0, rank=99 - jeden Abend, an dem die Preise fuer morgen nicht
 *     geholt werden konnten, und ohne einen Hinweis darauf.
 *   - MINP/MAXP/SPREAD/NEXTP/HBIS/HBISMAX fallen aus derselben Liste ab, die
 *     ohnehin gebaut und bisher weggeworfen wurde.
 *   - aufschlag_ct macht CURP zum wirklichen Arbeitspreis. Auf den RANG
 *     wirkt sich ein konstanter Summand nicht aus - auf jede
 *     Wirtschaftlichkeitsrechnung sehr wohl.
 */
function marstek_ranks_ermitteln($debug = false) {
    /* Gruppe 22 (1.1.27, Entwurf 2.4/2.5, E-E1/E-E2/E-E15): geteilt in (1) Liste beschaffen und (2) den
     * unveraenderten Rechenteil marstek_ranks_aus_liste(). Quelle je Lauf aus marstek_preis_quelle(): "haus" = die
     * Vorschau des Spotpreis-Plugins ueber haus/strompreis (Endpreis, KEIN eigener Aufschlag und keine USt; Raster
     * 900 zu Stundenmitteln), sonst der eigene aWATTar-Zwischenspeicher - auch er jetzt mit gemessener Schrittweite
     * und Stundenmitteln (N1). Neues Feld QUELLE: 0 eigener Abruf, 1 Spotpreis-Plugin, -1 keine Preise.
     * Liest nur Dateien (haus_quellen.json, Zwischenspeicher) - auch am Endpunkt; der Abruf bei aWATTar geschieht
     * ausschliesslich im Cron (marstek_spot_fetch()). */
    $cfg = marstek_config();
    list($quelle, $grund) = marstek_preis_quelle($cfg);
    $liste = null;
    if ($quelle === 'haus') {
        $c = marstek_haus_quellen();
        $w = (isset($c['strompreis']['werte']) && is_array($c['strompreis']['werte'])) ? $c['strompreis']['werte'] : array();
        $liste = marstek_haus_preisliste(isset($w['vorschau']) ? (string) $w['vorschau'] : '',
            isset($w['ab']) ? $w['ab'] : 0, isset($w['raster']) ? $w['raster'] : 0);
        if ($liste === null) {
            $quelle = 'eigen';
            $grund = 'unbrauchbar';
        }
    }
    if ($quelle !== 'haus') {
        $liste = marstek_spot_liste_eigen($cfg);
    }
    $r = marstek_ranks_aus_liste($liste, time());
    $r['quelle'] = $liste === null ? -1 : ($quelle === 'haus' ? 1 : 0);
    $r['quelle_grund'] = $grund;
    if (!$debug) {
        $r['list'] = array();
    }
    return $r;
}

/** Klartext zu errc - fuer den Reiter Test und die Debug-Ansicht, NICHT fuer Loxone. */
function marstek_ranks_grund($errc) {
    // O8 (30.09.2026): aus der Sprachdatei; bis 1.1.17 deutsch in Umschrift
    // ("laeuft"), auch in der englischen Oberflaeche.
    $e = (int) $errc;
    return in_array($e, array(0, 1, 2, 3), true) ? marstek_t('RANKS.GRUND_' . $e) : marstek_t('RANKS.GRUND_UNBEKANNT');
}

/* ---------------- MQTT (LoxBerry MQTT Gateway, UDP-Relay) ---------------- */

/**
 * Einen Wert fuer den UDP-Eingang des MQTT-Gateways unschaedlich machen.
 *
 * Das Gateway liest ZEILENWEISE. Ein Zeilenumbruch im Wert - aus einer
 * Fehlermeldung des Betriebssystems, einem Geraetenamen oder der Ausgabe
 * eines Systembefehls - zerlegt die Uebertragung, und aus den Bruchstuecken
 * bildet das Gateway erfundene Themen. Ein Tabulator schadet ebenso, weil
 * Leerzeichen Thema und Wert trennt.
 */
function marstek_mqtt_wert_saeubern($v)
{
    $wert = str_replace(array("\r\n", "\r", "\n", "\t"), ' ', (string) $v);
    return trim(preg_replace('/ {2,}/', ' ', $wert));
}

/**
 * Den UDP-Eingangsport des MQTT-Gateways aus der general.json lesen.
 * 0 = nicht eingerichtet.
 *
 * Diese Ermittlung stand bis 1.0.16 ZWEIMAL in dieser Datei - einmal mit der
 * is_array-Wache und einem sechszeiligen Kommentar, der sie begruendet, und
 * 106 Zeilen weiter ohne sie. Jetzt steht sie einmal.
 */
function marstek_mqtt_udpport()
{
    $p = marstek_paths();
    if ($p['lbhome'] === '') {
        return 0;
    }
    $gj = $p['lbhome'] . '/config/system/general.json';
    if (!is_file($gj)) {
        return 0;
    }
    $gen = json_decode((string) @file_get_contents($gj), true);
    $udpport = 0;
    // is_array vor dem verschachtelten Zugriff: waere $gen['Mqtt'] eine
    // Zeichenkette mit Inhalt, verrechnete PHP 'Udpinport' zu Position 0,
    // isset waere WAHR, und der Port ergaebe sich aus dem ersten Buchstaben.
    if (isset($gen['Mqtt']) && is_array($gen['Mqtt']) && isset($gen['Mqtt']['Udpinport'])) {
        $udpport = (int) $gen['Mqtt']['Udpinport'];
    }
    if (!$udpport && isset($gen['mqtt']) && is_array($gen['mqtt']) && isset($gen['mqtt']['udpinport'])) {
        $udpport = (int) $gen['mqtt']['udpinport'];
    }
    return ($udpport >= 1 && $udpport <= 65535) ? $udpport : 0;
}

/**
 * Wird dieses Thema mit Retain gesendet?  NEU 06.09.2026.
 *
 * Der Hausstandard vom 03.09.2026 (Regeln/07, Abschnitt 3) teilt in drei:
 * ZUSTAENDE mit Retain, damit Loxone nach einem Neustart des Miniservers oder
 * des Gateways sofort den Stand hat; MESSWERTE MIT ZEITBEZUG ohne, damit nach
 * einem Ausfall kein alter Wert als aktuell erscheint; das LEBENSZEICHEN nie,
 * denn retained zeigt es immer "lebt".
 *
 * Die Entscheidung steht je Feld in marstek_felder() - eine Quelle, dieselbe
 * wie fuer Einheit, Zahlenformat und Kachelname. Wer ein Feld hinzufuegt, muss
 * sich entscheiden; marstek_selbsttest() weist eine Tabelle ohne 'retain' ab.
 *
 * WARUM DAS UEBERHAUPT GEHT: bis 1.1.6 schrieb das Plugin an dieser Stelle
 * immer 'publish '. Am laufenden Gateway gemessen (05.09.2026): unter
 * marstek/# lag NICHTS retained, obwohl gesendet wurde. Der UDP-Weg kann es
 * aber - sbin/mqttgateway.pl:227 fuehrt "retain my/topic data" auf, :354
 * ruft dafuer $mqtt->retain(). Mit zwei Beweisdatagrammen nachgemessen: das
 * mit 'publish' blieb fluechtig, das mit 'retain' lag im Broker.
 *
 * Zusammen mit der Aenderungssperre (marstek_mqtt_senden_bei_aenderung) war
 * das eine Luecke: was sich selten aendert, geht selten hinaus - und war nach
 * einem Neustart beliebig lange gar nicht da. Im Mitschnitt ueber 150 s ging
 * rang_* kein einziges Mal hinaus.
 *
 * $schluessel ist das Thema OHNE Praefix, also 'soc', 'energie_chgt',
 * 'rang_curp', 'ts', 'takt_zaehler'.
 */
function marstek_mqtt_retain($schluessel)
{
    // Das Lebenszeichen und die Zeitstempel: nie. Sie stehen in keiner
    // Feldtabelle, deshalb hier - und deshalb zuerst.
    // Gruppe 1 (1.1.25): auch das Lebenszeichen status/* (Regeln/07 Abschnitt 3).
    if ($schluessel === 'ts' || strpos($schluessel, 'takt_') === 0 || strpos($schluessel, 'status/') === 0) {
        return false;
    }
    // Gruppe 22 (1.1.27, V2): die Urlaubslage ist ein Zustand - retained (Aenderungsfilter wie die Zustaende).
    if ($schluessel === 'urlaub') {
        return true;
    }
    if (strpos($schluessel, 'energie_') === 0) {
        $satz = 'energy'; $feld = substr($schluessel, 8);
    } elseif (strpos($schluessel, 'rang_') === 0) {
        $satz = 'ranks';  $feld = substr($schluessel, 5);
    } else {
        $satz = 'status'; $feld = $schluessel;
    }
    $felder = marstek_felder($satz);
    $feld = strtoupper($feld);
    // Unbekanntes Thema: nicht retained. Ein fluechtiger Wert ist der
    // harmlosere Fehler - ein retained Wert bliebe fuer immer stehen.
    if (!isset($felder[$feld]) || !isset($felder[$feld]['retain'])) {
        return false;
    }
    return !empty($felder[$feld]['retain']);
}

/**
 * Ein Paket vollstaendig schreiben (a2, Verbesserungsbau 30.09.2026).
 *
 * Bauart B (Regeln/03, Abschnitt 8): bis 1.1.18 stand an CONNECT und im
 * Leeren "fwrite(...) !== false" als Erfolg, an den Datagrammen gar keine
 * Pruefung. Eine kurze Schreibung ist genauso kaputt wie keine - ein
 * abgeschnittenes CONNECT wartet danach auf ein CONNACK, das nie kommt, ein
 * abgeschnittenes Datagramm setzt einen verstuemmelten Wert. Verglichen wird
 * mit der Laenge. Rueckgabe: true nur, wenn alles geschrieben wurde.
 */
function marstek_ganz_schreiben($s, $daten)
{
    $daten = (string) $daten;
    $n = @fwrite($s, $daten);
    return $n === strlen($daten);
}

/**
 * Themen unter einem Praefix senden - gemeinsamer Unterbau aller
 * Veroeffentlichungen (Status, Energiezaehler, Spotpreis-Raenge, Takt).
 *
 * Rueckgabe: true, wenn gesendet wurde.
 */
function marstek_mqtt_senden(array $werte, $prefix)
{
    $udpport = marstek_mqtt_udpport();
    if (!$udpport) {
        return false; // MQTT-Gateway nicht konfiguriert
    }
    // Welche frueher zurueckbehaltenen Altwerte gehen in diesem Aufruf mit
    // leerer Nutzlast voraus? (marstek_mqtt_raeumen_fuer(), neu 25.09.2026)
    $raeumen = marstek_mqtt_raeumen_fuer($prefix, array_keys($werte));
    $nr = 0; $txt = '';
    $s = @stream_socket_client('udp://127.0.0.1:' . $udpport, $nr, $txt, 2);
    if ($s === false) {
        return false;
    }
    // a2: jedes Datagramm mit der Laenge verglichen. Ueber das UDP-Tor sagt
    // das nichts ueber die Ankunft (Regeln/07), aber eine kurze oder
    // gescheiterte Schreibung wird nicht mehr als "gesendet" gezaehlt: die
    // Aenderungssperre merkt sich die Signatur dann nicht, und der naechste
    // Takt sendet noch einmal.
    $kurz = 0;
    foreach ($werte as $k => $v) {
        if (isset($raeumen[$k])) {
            // Leere Nutzlast mit retain LOESCHT den Altwert im Broker
            // (mqttgateway.pl:281/357, am Geraet 19.09.2026 belegt), und der
            // gueltige Wert folgt unmittelbar - am Miniserver steht damit nie
            // nur der leere Wert.
            if (!marstek_ganz_schreiben($s, 'retain ' . $prefix . '/' . $k . ' ')) { $kurz++; }
            usleep(MARSTEK_MQTT_PAUSE_US);
        }
        if (!marstek_ganz_schreiben($s, (marstek_mqtt_retain($k) ? 'retain ' : 'publish ')
                  . $prefix . '/' . $k . ' ' . marstek_mqtt_wert_saeubern($v))) { $kurz++; }
        usleep(MARSTEK_MQTT_PAUSE_US);   // M7, siehe MARSTEK_MQTT_PAUSE_US
    }
    fclose($s);
    if ($kurz > 0) {
        marstek_log_if_changed('mqtt_kurz', 'MQTT: ' . $kurz . ' Datagramm(e) an den UDP-Eingang des Gateways '
            . 'liessen sich nicht vollstaendig schreiben - der naechste Takt sendet erneut.', 'kurz');
        return false;
    }
    return true;
}

/* ================= Altwerte im Broker (neu 25.09.2026) =====================
 *
 * Bis 1.1.15 gingen ok, energie_ok, rang_ok, rang_errc und rang_n sowie die
 * Tages- und Monatszaehler (energie_chgd/_disd/_chgm/_dism) retained hinaus.
 * Nach Regeln/07, Abschnitt 3 (Entscheidungen 18./19. und 24.09.2026) ist eine
 * Aussage des Dienstes ueber sich selbst nie retained (ok: "Speicher hat
 * geantwortet", energie_ok: "meine Modbus-Abfrage glueckte", rang_ok/rang_errc:
 * "meine Preisrechnung glueckte", rang_n: Zahl der Stunden im Fenster DIESER
 * Rechnung), und ein Wert, der allein durch die Uhr falsch wird (Tages- und
 * Monatswerte), ebensowenig. Stirbt der Takt, stuende sonst "ok 1" und
 * "heute geladen 3,2 kWh" fuer immer im Broker. Die Aenderung steht in
 * marstek_felder(); was eine veroeffentlichte Fassung zurueckbehalten hat,
 * raeumen die Funktionen hier ab.
 *
 * Ueber das UDP-Tor des Gateways meldet fwrite() auch fuer ein verworfenes
 * Datagramm Erfolg (Regeln/07, "Ein Absender merkt nichts davon", Nachtrag
 * 19.09.2026). Belegt ist das Abraeumen deshalb erst, wenn der BROKER sagt,
 * dass nichts mehr dasteht; erst dann entsteht der Merker. Ist er nicht zu
 * fragen, geht die leere Nutzlast in JEDEM Lauf unmittelbar vor dem gueltigen
 * Wert hinaus, ohne Merker. Bauart bw_mqtt_altlast() (Beschattungswaechter
 * 0.9.21), awm_mqtt_altlast() (AWM-Abfuhr 1.4.13).
 */

/** Themen (ohne Praefix), die bis 1.1.15 retained gingen und es nicht mehr
 *  tun. $basis = true: das Grundpraefix (Geraet 1 und die Raenge); sonst das
 *  Praefix eines weiteren Geraets (<praefix>/<N>), dort gibt es keine Raenge.
 *  Gemessen an den veroeffentlichten Archiven 1.1.7 bis 1.1.15 (vorher ging
 *  nichts retained): dieselben 16 zurueckbehaltenen Themen in jeder Fassung. */
function marstek_mqtt_altlast_liste($basis = true) {
    $t = array('ok', 'energie_ok', 'energie_chgd', 'energie_disd', 'energie_chgm', 'energie_dism');
    if ($basis) {
        $t[] = 'rang_ok';
        $t[] = 'rang_n';
        $t[] = 'rang_errc';
    }
    return $t;
}

/**
 * Den Broker fragen, welche der Themen $themen er zurueckbehaelt - in EINER
 * Verbindung, ein SUBSCRIBE mit allen Filtern.
 *
 * Rueckgabe array('lage' => 'ok'|'unbekannt', 'belegt' => array(thema => true)).
 * 'ok' heisst: der Broker hat die Anmeldung (CONNACK 0) und JEDEN Filter
 * (SUBACK-Rueckgabe unter 0x80) bestaetigt; was dann nicht unter 'belegt'
 * steht, ist leer. 'unbekannt': er war nicht zu fragen (keine Wurzel, keine
 * general.json, keine Verbindung, Anmeldung abgewiesen, Filter abgelehnt,
 * keine Antwort) - nie "nichts belegt" (Muster 11 der Nachlese, Faelle R16,
 * R17).
 *
 * MQTT 3.1.1 von Hand, nur CONNECT, SUBSCRIBE (QoS 0) und DISCONNECT - ohne
 * fremde Bibliothek; Bauart bw_mqtt_behalten_liste() (Beschattungswaechter
 * 0.9.21). Belegt ist ein Thema nur am EMPFANGENEN Paket mit Retain-Merkmal
 * und nicht leerer Nutzlast. Die Anmeldung nimmt Brokeruser/Brokerpass aus der
 * general.json (Regeln/07, Abschnitt 2); das Kennwort steht nur im
 * CONNECT-Paket, nie in einem Protokoll und nie auf einer Kommandozeile.
 */
function marstek_mqtt_behalten_liste(array $themen)
{
    $aus = array('lage' => 'unbekannt', 'belegt' => array());
    $soll = array();
    foreach ($themen as $t) {
        if ((string) $t !== '') { $soll[(string) $t] = true; }
    }
    if (!$soll) {
        $aus['lage'] = 'ok';
        return $aus;
    }
    $p = marstek_paths();
    if ($p['lbhome'] === '') { return $aus; }
    $d = @json_decode((string) @file_get_contents(
             $p['lbhome'] . '/config/system/general.json'), true);
    if (!is_array($d) || !isset($d['Mqtt']) || !is_array($d['Mqtt'])) { return $aus; }
    $m = $d['Mqtt'];
    $hol = function ($k) use ($m) {
        return (isset($m[$k]) && is_scalar($m[$k])) ? (string) $m[$k] : '';
    };
    $host = trim($hol('Brokerhost'));
    if ($host === '' || $host === 'localhost') { $host = '127.0.0.1'; }
    $port = (int) $hol('Brokerport');
    if ($port <= 0 || $port > 65535) { $port = 1883; }
    $benutzer = $hol('Brokeruser');
    $kennwort = $hol('Brokerpass');

    $errno = 0;
    $errstr = '';
    $s = @stream_socket_client('tcp://' . $host . ':' . $port, $errno, $errstr, 2);
    if (!$s) { return $aus; }
    stream_set_timeout($s, 1);

    $zk = function ($t) { return pack('n', strlen($t)) . $t; };
    $laenge = function ($n) {
        $o = '';
        do {
            $b = $n % 128;
            $n = intdiv($n, 128);
            if ($n > 0) { $b |= 128; }
            $o .= chr($b);
        } while ($n > 0);
        return $o;
    };
    /* Genau $n Bytes lesen oder null - bei Zeitablauf und Verbindungsende. */
    $lies = function ($n) use ($s) {
        $d = '';
        /* bis 1.1.29 ohne Frist: ein Broker, der ein Paket ankuendigt und nur tropfenweise liefert, hielt den Leser fest. Schweigt er ganz, greift schon stream_set_timeout(). */
        $lies_bis = microtime(true) + 5.0;
        while (strlen($d) < $n) {
            if (microtime(true) >= $lies_bis) { return null; }
            $t = @fread($s, $n - strlen($d));
            if ($t === false || $t === '') {
                $meta = stream_get_meta_data($s);
                if (!empty($meta['timed_out']) || !empty($meta['eof']) || feof($s)) { return null; }
                continue;
            }
            $d .= $t;
        }
        return $d;
    };
    /* Ein Paket: array(kopfbyte, rumpf) oder null. */
    $paket = function () use ($lies) {
        $k = $lies(1);
        if ($k === null) { return null; }
        $n = 0;
        $mult = 1;
        for ($i = 0; $i < 4; $i++) {
            $b = $lies(1);
            if ($b === null) { return null; }
            $n += (ord($b) & 127) * $mult;
            $mult *= 128;
            if (!(ord($b) & 128)) { break; }
        }
        $r = ($n > 0) ? $lies($n) : '';
        return ($r === null) ? null : array(ord($k), $r);
    };

    $flags = 0x02;                                  // saubere Sitzung
    $nutz = $zk('mvrueck' . getmypid());
    if ($benutzer !== '') {
        $flags |= 0x80;
        // Ein Kennwort ohne Benutzer laesst MQTT 3.1.1 nicht zu.
        if ($kennwort !== '') { $flags |= 0x40; }
    }
    $kopf = $zk('MQTT') . chr(4) . chr($flags) . pack('n', 10);
    if ($benutzer !== '') {
        $nutz .= $zk($benutzer);
        if ($kennwort !== '') { $nutz .= $zk($kennwort); }
    }
    // a2: CONNECT und SUBSCRIBE mit der Laenge verglichen (Bauart B).
    if (marstek_ganz_schreiben($s, chr(0x10) . $laenge(strlen($kopf . $nutz)) . $kopf . $nutz)) {
        $ack = $paket();
        if ($ack !== null && ($ack[0] >> 4) === 2 && strlen($ack[1]) >= 2 && ord($ack[1][1]) === 0) {
            $sub = pack('n', 1);
            foreach (array_keys($soll) as $t) { $sub .= $zk($t) . chr(0); }
            $bestaetigt = false;
            $abgelehnt = !marstek_ganz_schreiben($s, chr(0x82) . $laenge(strlen($sub)) . $sub);
            $ende = $abgelehnt ? microtime(true) : microtime(true) + 3.0;
            while (microtime(true) < $ende) {
                $pk = $paket();
                if ($pk === null) { break; }           // Zeitablauf: nichts mehr gekommen
                $art = $pk[0] >> 4;
                if ($art === 9) {
                    /* Je Filter ein Rueckgabebyte hinter der Paketkennung;
                       0x80 heisst abgelehnt. */
                    $rc = (string) substr($pk[1], 2);
                    if (strlen($rc) !== count($soll)) { $abgelehnt = true; }
                    for ($i = 0; $i < strlen($rc); $i++) {
                        if (ord($rc[$i]) >= 0x80) { $abgelehnt = true; }
                    }
                    if ($abgelehnt) { break; }
                    $bestaetigt = true;
                    // Zurueckbehaltenes kommt unmittelbar nach dem SUBACK.
                    $ende = min($ende, microtime(true) + 1.0);
                } elseif ($art === 3 && strlen($pk[1]) >= 2) {
                    $tl = unpack('n', substr($pk[1], 0, 2));
                    $t = substr($pk[1], 2, $tl[1]);
                    $versatz = 2 + $tl[1] + ((($pk[0] >> 1) & 3) > 0 ? 2 : 0);
                    $wert = (string) substr($pk[1], $versatz);
                    // Am empfangenen Paket: nur mit gesetztem Retain-Merkmal.
                    if (isset($soll[$t]) && ($pk[0] & 1) && $wert !== '') {
                        $aus['belegt'][$t] = true;
                        if (count($aus['belegt']) === count($soll)) { break; }
                    }
                }
            }
            if ($bestaetigt && !$abgelehnt) {
                $aus['lage'] = 'ok';
            } else {
                $aus['belegt'] = array();
            }
        }
        // DISCONNECT: ein Fehlschlag aendert am Ergebnis nichts mehr.
        marstek_ganz_schreiben($s, chr(0xE0) . chr(0));
    }
    fclose($s);
    return $aus;
}

/**
 * Stehen unter $praefix noch Altwerte? Rueckgabe array('lage' =>
 * 'erledigt'|'belegt'|'unbekannt', 'themen' => array(<thema ohne praefix>)).
 *
 * Nur der Minutentakt fragt den Broker (einmal je Praefix und Lauf); der
 * Endpunkt, den Loxone im Sekundentakt abfragen kann, fragt nie - eine
 * Rueckfrage kostet bis zu drei Sekunden (Fall R19). Er schickt die leere
 * Nutzlast mit, bis der Takt den Merker gesetzt hat.
 *
 * Der Merker entsteht NUR aus der Antwort des Brokers ("keines belegt"), nie
 * aus dem Senden. Er traegt je Zeile die Kennung
 * "leer-bestaetigt <praefix>: <Themenliste>"; ein anderes Praefix oder eine
 * andere Liste gilt nicht (Fall R18). Er liegt im Datenverzeichnis neben dem
 * Ordner und uebersteht deshalb ein Update.
 */
function marstek_mqtt_altlast($praefix, array $liste)
{
    static $gefragt = array();
    $kennung = 'leer-bestaetigt ' . $praefix . ': ' . implode(' ', $liste);
    $merker = marstek_datadir() . '/retain_altlast_bestaetigt';
    $zeilen = is_file($merker) ? file($merker, FILE_IGNORE_NEW_LINES) : array();
    if (is_array($zeilen) && in_array($kennung, $zeilen, true)) {
        return array('lage' => 'erledigt', 'themen' => array());
    }
    if (empty($GLOBALS['marstek_ist_takt'])) {
        return array('lage' => 'unbekannt', 'themen' => $liste);
    }
    if (isset($gefragt[$kennung])) {
        return $gefragt[$kennung];
    }
    $voll = array();
    foreach ($liste as $t) { $voll[] = $praefix . '/' . $t; }
    $f = marstek_mqtt_behalten_liste($voll);
    if ($f['lage'] === 'ok' && !$f['belegt']) {
        /* a2: bis 1.1.18 FILE_APPEND mit "!== false" - eine kurze Schreibung
         * hinterliess eine halbe Kennung und galt als Merker. Jetzt die ganze
         * Datei atomar (Nebendatei mit PID, Rechte vor Inhalt, Laenge
         * nachgezaehlt, rename); der Merker entsteht nur, wenn das glueckt. */
        $mv_zl = is_array($zeilen) ? $zeilen : array();
        $mv_zl[] = $kennung;
        if (marstek_write_atomic($merker, implode("\n", $mv_zl) . "\n", 0644)) {
            marstek_log('MQTT: unter ' . $praefix . '/ steht keiner der frueher zurueckbehaltenen '
                . 'Werte mehr im Broker (' . implode(', ', $liste) . '; vom Broker bestaetigt).');
        }
        return $gefragt[$kennung] = array('lage' => 'erledigt', 'themen' => array());
    }
    if ($f['lage'] === 'ok') {
        $l = strlen($praefix) + 1;
        $t = array();
        foreach (array_keys($f['belegt']) as $v) { $t[] = substr($v, $l); }
        marstek_log_if_changed('altlast_' . md5($praefix), 'MQTT: im Broker stehen noch '
            . 'zurueckbehaltene Altwerte unter ' . $praefix . '/ (' . implode(', ', $t) . ') - sie '
            . 'gehen mit leerer Nutzlast unmittelbar vor dem gueltigen Wert hinaus; der naechste '
            . 'Takt fragt wieder nach.', 'belegt:' . implode(',', $t));
        return $gefragt[$kennung] = array('lage' => 'belegt', 'themen' => $t);
    }
    marstek_log_if_changed('altlast_' . md5($praefix), 'MQTT: der Broker liess sich nicht befragen '
        . '(Brokerhost, Brokerport und Zugangsdaten in general.json) - die frueher '
        . 'zurueckbehaltenen Werte unter ' . $praefix . '/ gehen deshalb in jedem Lauf mit leerer '
        . 'Nutzlast unmittelbar vor dem gueltigen Wert hinaus. Siehe README.', 'unbekannt');
    return $gefragt[$kennung] = array('lage' => 'unbekannt', 'themen' => $liste);
}

/** Welche der zu sendenden Schluessel brauchen die leere Nutzlast davor?
 *  Rueckgabe: array(schluessel => true). */
function marstek_mqtt_raeumen_fuer($prefix, array $schluessel)
{
    $basis = ($prefix === marstek_mqtt_prefix(1));
    $liste = marstek_mqtt_altlast_liste($basis);
    if (!array_intersect($schluessel, $liste)) {
        return array();
    }
    $a = marstek_mqtt_altlast($prefix, $liste);
    $aus = array();
    foreach ($a['themen'] as $t) {
        if (in_array($t, $schluessel, true)) { $aus[$t] = true; }
    }
    return $aus;
}

/**
 * Die Themen, die die Deinstallation leert: jedes, das eine veroeffentlichte
 * Fassung je retained gesendet hat - die heutigen retained Themen und die
 * Altwerte. Was nie retained ging, bleibt unberuehrt: eine leere Nachricht
 * darauf loeschte nichts, kaeme aber am Miniserver als leerer Wert an.
 * $basis wie bei marstek_mqtt_altlast_liste().
 */
function marstek_mqtt_leer_themen($basis = true)
{
    $t = array();
    foreach (array_keys(marstek_mqtt_themen(true)) as $k) {
        if (!$basis && (strpos($k, 'rang_') === 0 || $k === 'urlaub')) { continue; }
        if (marstek_mqtt_retain($k)) { $t[] = $k; }
    }
    foreach (marstek_mqtt_altlast_liste($basis) as $k) {
        if (!in_array($k, $t, true)) { $t[] = $k; }
    }
    return $t;
}

/**
 * Die zurueckbehaltenen Themen leeren - fuer uninstall/uninstall
 * (cron.php --mqtt-leeren). Schreibt kein Protokoll und legt nichts an.
 *
 * Geloescht wird ueber den UDP-Eingang des Gateways, "retain <thema> " mit
 * leerer Nutzlast. VOR der ersten Runde und nach jeder wird der Broker
 * gefragt (marstek_mqtt_behalten_liste()); hinaus geht nur, was dort noch
 * steht, hoechstens $runden Runden - dabei auch die Themen der Geraete 2 bis 9
 * unter <praefix>/<N>, also auch die eines laengst ausgetragenen Speichers.
 * Ist der Broker nicht zu fragen, gehen die Themen der eingetragenen Speicher
 * in jeder Runde hinaus, und die Ausgabe sagt "nicht nachgelesen" - der
 * Eingang verwirft unter Last Datagramme (Regeln/07), ein blosses Senden ist
 * kein Beleg. Bauart bw_mqtt_leeren() (Beschattungswaechter 0.9.21).
 *
 * Rueckgabe 0 geleert oder nicht nachpruefbar, 1 es steht noch etwas bzw.
 * der Eingang war nicht erreichbar, 2 nicht moeglich.
 */
function marstek_mqtt_leeren($runden = 3, $pause_us = 1000000)
{
    $GLOBALS['marstek_nur_lesen'] = true;
    $w = marstek_mqtt_prefix(1);
    $udpport = marstek_mqtt_udpport();
    if (!$udpport) {
        echo '<INFO> MQTT: in der general.json steht kein UDP-Eingangsport des Gateways - '
           . 'zurueckbehaltene Themen unter ' . $w . '/ wurden nicht geleert.' . "\n";
        return 2;
    }
    $alle = array();
    $eingetragen = array();
    // C13: die hoechste vergebene Nummer, nicht die Zahl - Nummern haben Luecken.
    $mv_nrn = array_keys(marstek_devices());
    $n_geraete = $mv_nrn ? max($mv_nrn) : 1;
    for ($g = 1; $g <= 9; $g++) {
        $pr = marstek_mqtt_prefix($g);
        foreach (marstek_mqtt_leer_themen($g === 1) as $t) {
            $alle[] = $pr . '/' . $t;
            if ($g <= $n_geraete) { $eingetragen[] = $pr . '/' . $t; }
        }
    }
    $f = marstek_mqtt_behalten_liste($alle);
    $nachgelesen = ($f['lage'] === 'ok');
    $offen = $nachgelesen ? array_keys($f['belegt']) : $eingetragen;
    if ($nachgelesen && !$offen) {
        echo '<OK> MQTT: der Broker bestaetigt: keines der ' . count($alle) . ' Themen unter ' . $w
           . '/ steht zurueckbehalten - nichts zu leeren.' . "\n";
        return 0;
    }
    $eno = 0;
    $etxt = '';
    $fp = @stream_socket_client('udp://127.0.0.1:' . (int) $udpport, $eno, $etxt, 2);
    if (!$fp) {
        echo '<WARNING> MQTT: der UDP-Eingang des Gateways ist nicht erreichbar (Port '
           . (int) $udpport . ') - zurueckbehaltene Themen unter ' . $w
           . '/ wurden nicht geleert.' . "\n";
        return 1;
    }
    $zu_leeren = count($offen);
    $datagramme = 0;
    $gelaufen = 0;
    for ($r = 1; $r <= max(1, (int) $runden) && $offen; $r++) {
        if ($r > 1) { usleep((int) $pause_us); }
        $gelaufen = $r;
        foreach ($offen as $t) {
            // Ein Leerzeichen hinter dem Thema, sonst keine Nutzlast: die
            // Form, die das Gateway als Loeschung liest.
            // a2: gezaehlt wird nur ein vollstaendig geschriebenes Datagramm.
            if (marstek_ganz_schreiben($fp, 'retain ' . $t . ' ')) { $datagramme++; }
            usleep(MARSTEK_MQTT_PAUSE_US);   // M7
        }
        usleep(300000);     // dem Gateway Zeit bis zum Broker lassen
        $f = marstek_mqtt_behalten_liste($offen);
        if ($f['lage'] === 'ok') {
            $nachgelesen = true;
            $offen = array_keys($f['belegt']);
        } else {
            $nachgelesen = false;
        }
    }
    fclose($fp);
    echo '<INFO> MQTT: ' . $zu_leeren . ' Themen unter ' . $w . '/ mit leerer Nutzlast '
       . 'an den UDP-Eingang ' . (int) $udpport . ' des Gateways gesendet (' . $gelaufen
       . ' Runde(n), ' . $datagramme . ' Datagramme).' . "\n";
    if ($nachgelesen && !$offen) {
        echo '<OK> MQTT: der Broker bestaetigt: keines der Themen steht mehr zurueckbehalten.' . "\n";
        return 0;
    }
    if ($nachgelesen) {
        echo '<WARNING> MQTT: ' . count($offen) . ' Themen stehen noch zurueckbehalten im Broker ('
           . implode(', ', array_slice($offen, 0, 5)) . (count($offen) > 5 ? ', ...' : '')
           . '). Von Hand: mosquitto_pub -r -n -t <thema> (mit den Broker-Zugangsdaten).' . "\n";
        return 1;
    }
    echo '<INFO> MQTT: der Broker liess sich nicht befragen - nicht nachgelesen. Der UDP-Eingang '
       . 'verwirft unter Last Datagramme; was stehen bleibt, laesst sich mit '
       . 'mosquitto_pub -r -n -t <thema> von Hand loeschen.' . "\n";
    return 0;
}

/**
 * Nur senden, wenn sich etwas geaendert hat - mindestens aber halbstuendlich
 * als Lebenszeichen. Genau das Verhalten der uebrigen Linien des Hauses.
 *
 * Warum nicht wie beim Status jedes Mal: die Energiezaehler und die
 * Spotpreis-Raenge aendern sich im Stundentakt, der Cron laeuft aber jede
 * Minute. Ohne diese Bremse stuenden Themen je Minute im Broker, die
 * sechzigmal hintereinander denselben Wert tragen.
 */
function marstek_mqtt_senden_bei_aenderung(array $werte, $prefix, $merkername, ?array $sigwerte = null)
{
    // BERICHTIGT 04.09.2026: die Signatur darf keinen Wert enthalten, der
    // sich von selbst aendert. Bis 1.1.4 ging das Feld ALTER (= jetzt minus
    // Messzeitpunkt) mit ein, und der Filter war damit wirkungslos.
    // Gemessen am UDP-Tor, zwei Durchgaenge ohne jede Aenderung am
    // Zaehlerstand:  Durchgang 1: 38 Datagramme, Durchgang 2: 12 - davon
    // zehn energie_*. Nach dem Rueckbau: Durchgang 2: 2.
    $sig = json_encode($sigwerte === null ? $werte : $sigwerte);
    if ($sig === false) { $sig = 'unlesbar'; }
    $sigf = marstek_tmpdir() . '/mqtt_sig_' . $merkername . '.txt';
    $beat = marstek_tmpdir() . '/mqtt_beat_' . $merkername;
    $alt = is_file($sigf) ? (string) @file_get_contents($sigf) : '';
    if ($sig === $alt && is_file($beat) && time() - filemtime($beat) <= 1800) {
        return false;
    }
    if (!marstek_mqtt_senden($werte, $prefix)) {
        return false;
    }
    // a2: die Signatur atomar - eine halb geschriebene lieh dem naechsten Takt
    // eine Aenderung vor, die keine war (harmlos), eine leere ebenso.
    marstek_write_atomic($sigf, $sig, 0644);
    @touch($beat);
    return true;
}

/**
 * Ein Themen-Praefix unschaedlich machen. EINE Stelle fuer alle Wege.
 *
 * BERICHTIGT 04.09.2026. Bis 1.1.4 saeuberte nur das Formular
 * (index.php), und zwar STILL. Der Weg ueber eine zurueckgespielte
 * Sicherung ging daran vorbei; gemessen am UDP-Tor des Gateways:
 *
 *     publish marstek<LF>publish fremd/eingeschleust 1/rang_ok 0
 *
 * Der Kommentar ueber marstek_mqtt_wert_saeubern() sagt es selbst: das
 * Gateway liest ZEILENWEISE. Gesaeubert wurde der Wert, nicht das Thema -
 * und beide stehen in derselben Zeile desselben Datagramms.
 */
function marstek_mqtt_thema_saeubern($t)
{
    $t = preg_replace('#[^A-Za-z0-9_/\-]#', '', (string) $t);
    $t = trim((string) $t, '/');
    return $t !== '' ? substr($t, 0, 64) : 'marstek';
}

/** Praefix aus der Konfiguration, bei Geraet 2..9 mit angehaengter Nummer. */
function marstek_mqtt_prefix($dev = 1)
{
    $cfg = marstek_config();
    $prefix = marstek_mqtt_thema_saeubern($cfg['mqtt_topic']);
    if ((int) $dev > 1) { // Geraet 1 behaelt die kurzen Topics (Abwaertskompatibilitaet)
        $prefix .= '/' . (int) $dev;
    }
    return $prefix;
}

/**
 * Die Themenliste - EINE Quelle fuer die Tabelle im Reiter MQTT, fuer die
 * Selbstpruefung und fuer die Deinstallation.
 *
 * Bis 1.0.16 stand die Anleitung von Hand in der Oberflaeche und nannte
 * sieben von zweiundzwanzig Themen: die neun energie_* und die sechs rang_*
 * aus 1.0.14 fehlten. Wer auf MQTT umstellte, legte sieben Datenpunkte an und
 * hatte danach keine Energiebilanz und keinen Preisrang - beides lag im
 * Broker, er wusste nur nicht, dass es das gibt.
 *
 * Angeglichen wird die Anleitung an den Sendecode, nie umgekehrt: ein
 * Umbenennen im Sendecode braeche jede bestehende Anlage. Und damit die
 * beiden nicht wieder auseinanderlaufen, misst der Reiter Test sie
 * gegeneinander.
 *
 * $mit_geraet = false laesst die Themen weg, die es je Geraet gibt.
 */
function marstek_mqtt_themen($mit_geraet = true)
{
    $t = array();
    // O8 (30.09.2026): die Bedeutungen in der Sprache der Oberflaeche
    // (marstek_feldtext()); bis 1.1.17 standen sie auch in der englischen
    // Oberflaeche deutsch da, und "Veroeffentlichung" in Umschrift.
    if ($mit_geraet) {
        foreach (marstek_felder('status') as $name => $f) {
            $t[strtolower($name)] = marstek_feldtext('status', $name);
        }
        $t['ts'] = marstek_t('MQTT.T_TS');
        foreach (marstek_felder('energy') as $name => $f) {
            $t['energie_' . strtolower($name)] = marstek_feldtext('energy', $name);
        }
    }
    foreach (marstek_felder('ranks') as $name => $f) {
        $t['rang_' . strtolower($name)] = marstek_feldtext('ranks', $name);
    }
    // Zwei Themen sehen wie das Lebenszeichen aus und unterscheiden sich um
    // eins: der Statusblock geht hinaus, BEVOR marstek_herzschlag() am Ende
    // des Durchgangs hochzaehlt. Gemessen am 05.09.2026 im Broker: zaehler
    // 202, takt_zaehler 203 - in derselben Sekunde. Wer auf den Takt schaut,
    // nimmt takt_zaehler.
    // Gruppe 22 (1.1.27, V2/E-E4): die Urlaubsregel fuer Loxone (1/0/-1), Gateway-Name <praefix>_urlaub.
    $t['urlaub'] = marstek_t('MQTT.T_URLAUB');
    $t['takt_zaehler'] = marstek_t('MQTT.T_TAKT_ZAEHLER');
    $t['takt_ts'] = marstek_t('MQTT.T_TAKT_TS');
    // Gruppe 1 (1.1.25, Entwurf mv 2.2 a): das Lebenszeichen nach Regeln/07 Abschnitt 3, nie retained.
    // status/befehle sendet die Befehlsbruecke selbst (bb_waechter() im Minutentakt, mosquitto_pub).
    $t['status/zaehler'] = marstek_t('MQTT.T_STATUS_ZAEHLER');
    $t['status/ts'] = marstek_t('MQTT.T_STATUS_TS');
    $t['status/ok'] = marstek_t('MQTT.T_STATUS_OK');
    $t['status/befehle'] = marstek_t('MQTT.T_STATUS_BEFEHLE');
    return $t;
}

/**
 * Die kWh-Zaehler per MQTT (seit 1.0.14).
 *
 * Ueber HTTP gab es sie unter ?energy seit jeher, ueber MQTT gar nicht. Wer
 * auf MQTT umstellte - der Hausstandard -, verlor damit die gesamte
 * Energiebilanz des Speichers: geladen und abgegeben, gesamt, Tag und Monat,
 * Zyklen und Wirkungsgrad.
 */
function marstek_mqtt_publish_energy(array $e, $dev = 1) {
    $cfg = marstek_config();
    if (empty($cfg['mqtt_enabled'])) {
        return;
    }
    /* Gruppe 1 (1.1.25, Entwurf mv 2.2 b und 2.3 d, E8): energie_ok und energie_alter gehen in JEDEM Durchgang
     * hinaus, am Aenderungsfilter vorbei, und energie_ok altert wie am Endpunkt (0 ab 900 s,
     * marstek_ok_nach_alter()). Bis 1.1.24 gingen beide nur bei Aenderung, spaetestens nach 30 min, und die Seite
     * "Marstek Venus E Werte" zeigte bis zu 30 min "frisch", obwohl die Zaehlerstaende alt waren.
     * Die Zaehlerstaende selbst weiter nur bei Aenderung (spaetestens halbstuendlich). Ohne gueltige Messung nur,
     * wenn noch NIE gelesen wurde - dann mit -1 (Regel des Hausherrn, Entscheidung 3); nach einer echten Messung
     * bleiben die zuletzt gemessenen Werte im Broker stehen (M1/M3, 30.09.2026: bis 1.1.17 gingen die Altwerte als
     * frische Nachricht hinaus, nach Mitternacht die Tageswerte von gestern als heutige). */
    $felder = marstek_felder('energy');
    $werte = array();
    foreach ($felder as $name => $f) {
        if ($name !== 'OK' && $name !== 'ALTER') {
            $werte['energie_' . strtolower($name)] = marstek_feldwert($f, $e, $dev);
        }
    }
    if (!empty($e['ok']) || empty($e['mess'])) {
        marstek_mqtt_senden_bei_aenderung($werte, marstek_mqtt_prefix($dev), 'energie_dev' . (int) $dev);
    }
    marstek_mqtt_senden(array('energie_ok' => marstek_feldwert($felder['OK'], marstek_ok_nach_alter('energy', $e), $dev),
                              'energie_alter' => marstek_feldwert($felder['ALTER'], $e, $dev)),
                        marstek_mqtt_prefix($dev));
}

/**
 * Die Spotpreis-Raenge per MQTT (seit 1.0.14).
 *
 * Sie haengen am Strompreis, nicht am Geraet, und stehen deshalb ohne
 * Geraetenummer unter dem Grundpraefix - auch bei mehreren Speichern gibt es
 * sie nur einmal.
 */
function marstek_mqtt_publish_ranks(array $r) {
    $cfg = marstek_config();
    if (empty($cfg['mqtt_enabled'])) {
        return;
    }
    $werte = array();
    $sig = array();
    foreach (marstek_felder('ranks') as $name => $f) {
        $w = marstek_feldwert($f, $r, 1);
        $werte['rang_' . strtolower($name)] = $w;
        if (strpos($f['quelle'], '_alter') === false) {
            $sig['rang_' . strtolower($name)] = $w;
        }
    }
    marstek_mqtt_senden_bei_aenderung($werte, marstek_mqtt_prefix(1), 'raenge', $sig);
}

/**
 * Der Status per MQTT - bei JEDEM Durchgang, nicht nur bei Aenderung.
 *
 * Das ist Absicht und der Unterschied zu den Zaehlern oben: wer nur bei
 * Aenderungen sendet, hoert bei einer Stoerung einfach auf, und die zuletzt
 * gesendeten Werte bleiben im Broker stehen. Der Zeitstempel ts macht
 * sichtbar, wie alt das ist, was dort steht.
 */
function marstek_mqtt_publish(array $st, $dev = 1, $nur_signal = false) {
    $cfg = marstek_config();
    if (empty($cfg['mqtt_enabled'])) {
        return;
    }
    $werte = array();
    foreach (marstek_felder('status') as $name => $f) {
        $werte[strtolower($name)] = marstek_feldwert($f, $st, $dev);
    }
    $werte['ts'] = isset($st['ts']) ? (int) $st['ts'] : time();
    $mv_nie = marstek_tmpdir() . '/mqtt_nie_dev' . (int) $dev;
    $mv_merken = false;
    if ($nur_signal) {
        /* M1/M3 (Durchgang 30.09.2026): im Fehlerzweig nur das Signal. Ohne
         * je eine Messung ok, ts, alter und zaehler; mit frueherem Stand dazu
         * sollalter und fbrest. Die retained Zustaende bleiben im Broker. */
        $mv_bleibt = empty($st['mess'])
            ? array('ok', 'alter', 'zaehler', 'ts')
            : array('ok', 'alter', 'zaehler', 'sollalter', 'fbrest', 'ts');
        /* Gruppe 1 (1.1.25, Entwurf mv 2.3 a, E6): noch NIE gemessen - EINMAL die Fehlwerte -1 fuer Ladezustand,
         * Firmware, Antwortzeit, Batterieleistung, Netzleistung und Temperatur (bis 1.1.24 gingen sie gar nicht
         * hinaus, und Loxone zeigte 0). Danach wieder nur das Signal; der Merker faellt mit der ersten echten
         * Messung (und mit /tmp beim Neustart des LoxBerry). */
        if (empty($st['mess']) && !is_file($mv_nie)) {
            foreach (array('soc', 'fw', 'ms', 'batp', 'gridp', 'temp') as $k) {
                $werte[$k] = -1;
                $mv_bleibt[] = $k;
            }
            $mv_merken = true;
        }
        $werte = array_intersect_key($werte, array_flip($mv_bleibt));
    } else {
        @unlink($mv_nie);
        if ((int) $werte['fw'] <= 0) {
            // M2 (30.09.2026): bis 1.1.17 ging nach einem Neustart mit verlorenem Marstek.GetDevice "retain fw 0"
            // hinaus - mit ok=1 daneben; bis 1.1.24 dann gar nichts. Gruppe 1 (Entwurf mv 2.3 b): -1 = unbekannt.
            $werte['fw'] = -1;
        }
    }
    marstek_praefix_haus_melden($cfg);   // 1.1.41: Praefix im gemeinsamen Bereich? melden, nicht anhalten
    if (marstek_mqtt_senden($werte, marstek_mqtt_prefix($dev)) && $mv_merken) {
        @touch($mv_nie);
    }
}

/** Den Takt melden - jede Minute, damit ein toter Cron auffaellt. */
function marstek_mqtt_publish_takt($zaehler) {
    $cfg = marstek_config();
    if (empty($cfg['mqtt_enabled'])) {
        return;
    }
    marstek_mqtt_senden(array('takt_zaehler' => (int) $zaehler, 'takt_ts' => time()),
                        marstek_mqtt_prefix(1));
}

/* ==================================================================
 * Sprache (Pflicht: Deutsch und Englisch)
 *
 * Englisch ist die Rueckfallebene, nicht Deutsch: wer eine dritte Sprache
 * eingestellt hat, versteht eher Englisch. Deshalb muss language_en.ini
 * immer vollstaendig sein.
 * ================================================================== */

function marstek_sprache()
{
    $sprache = 'de';
    if (class_exists('LBSystem', false) && method_exists('LBSystem', 'lblanguage')) {
        $sprache = LBSystem::lblanguage();
    } elseif (getenv('LBLANG')) {
        $sprache = getenv('LBLANG');
    }
    $sprache = strtolower(substr((string) $sprache, 0, 2));
    return in_array($sprache, array('de', 'en'), true) ? $sprache : 'en';
}

/**
 * Text zu einem Schluessel "ABSCHNITT.SCHLUESSEL".
 *
 * Ist der Schluessel unbekannt, wird er selbst zurueckgegeben - so faellt
 * beim Durchsehen sofort auf, was noch fehlt, statt dass die Seite leer
 * bleibt.
 */
function marstek_t($schluessel)
{
    static $texte = null;
    if ($texte === null) {
        // Installiert liegen die Dateien unter
        // <Wurzel>/templates/plugins/<ordner>/lang/ - Wurzel und Ordner
        // kommen aus marstek_paths(), EINER Stelle fuer die Wurzelregel.
        //
        // BERICHTIGT 25.09.2026: bis 1.1.15 stand hier eine eigene Suche mit
        // dem fest verdrahteten Heimatverzeichnis des Benutzers loxberry als
        // Rueckfall, und ohne Wurzel wurde der Pfad ab der Laufwerkswurzel
        // gebildet - VOR den eigenen Sprachdateien. Was dort lag, lieferte die
        // Texte (in WSL gemessen, Pruefung-MarstekVenus-1.1.16, Faelle C1, C2).
        $wo = marstek_paths();
        $pfad = '';
        if ($wo['lbhome'] !== '') {
            $pfad = $wo['lbhome'] . '/templates/plugins/' . $wo['plugin'] . '/lang';
        }
        if ($pfad === '' || !is_dir($pfad)) {
            // Nicht installiert (Entwicklung): neben dem Plugin nachsehen.
            $pfad = dirname(dirname(dirname(__FILE__))) . '/templates/lang';
        }
        $texte = @parse_ini_file($pfad . '/language_' . marstek_sprache() . '.ini',
                                 true, INI_SCANNER_RAW);
        if (!is_array($texte)) { $texte = array(); }
        $rueck = @parse_ini_file($pfad . '/language_en.ini', true, INI_SCANNER_RAW);
        if (is_array($rueck)) { $texte = array_replace_recursive($rueck, $texte); }
        // parse_ini_file mit INI_SCANNER_RAW liefert die Werte samt der
        // Anfuehrungszeichen zurueck, in die sie in der Datei stehen muessen.
        // Die gehoeren nicht in die Ausgabe.
        foreach ($texte as $ab => $paare) {
            if (!is_array($paare)) { continue; }
            foreach ($paare as $s => $w) {
                $texte[$ab][$s] = trim((string) $w, '"');
            }
        }
    }
    list($a, $s) = array_pad(explode('.', $schluessel, 2), 2, '');
    return isset($texte[$a][$s]) ? $texte[$a][$s] : $schluessel;
}

/**
 * Maskieren. Beschriftungen laufen IMMER hier durch - deshalb darf in den
 * kurzen Sprachwerten kein Markup und keine Entitaet stehen.
 *
 * Bis 1.0.16 war das anders herum: 89 von 390 Werten waren Satzfragmente,
 * Adressen oder trugen Markup, darunter AUS = ">aus" - das schliessende
 * Groesserzeichen eines Tags kam aus der Sprachdatei. Ein fehlender
 * Schluessel haette dort kein sichtbares TEXT.AUS erzeugt, sondern den
 * Eintrag aus der Auswahlliste verschwinden lassen, ohne dass irgendwo ein
 * Fehler steht.
 */
function marstek_e($s) {
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}


/* ---------------- Die Feldtabelle: EINE Quelle ----------------
 *
 * Bis 1.0.16 stand jedes Feld an vier Stellen: in dieser Tabelle (fuer die
 * Loxone-Vorlage), in vierzig einzelnen Sprachschluesseln (fuer die Tabelle
 * im Reiter Loxone), im Kopfkommentar von marstek.php und in dessen
 * printf()-Zeile. Aus genau diesem Auseinanderlaufen sind drei Fehler
 * entstanden - drei Fehler, eine Ursache:
 *
 *   MS    war in der Vorlage "Betriebsmodus des Geraets", Bereich 0..10,
 *         und ist in Wahrheit die Antwortzeit in Millisekunden.
 *   RANKD hiess in der Vorlage "Rang bezogen auf den Tag" und in der
 *         Anleitung "Rang absteigend (1 = teuerste Stunde)".
 *   GRIDP fehlte in der Anleitung ganz, obwohl der Endpunkt es sendet.
 *
 * Seit 1.1.0 entstehen Vorlage, Anleitung, Themenliste und die Antwortzeile
 * des Endpunkts aus DIESER Tabelle. Ein neues Feld ist eine Zeile.
 *
 * Je Feld:
 *   quelle  Schluessel im Ergebnis-Array; Praefix _ = abgeleitet
 *   analog  1 = Analogwert, 0 = Digitalwert
 *   min/max Grenzen fuer Loxone (Reglergrenzen und Plausibilitaetspruefung)
 *   einheit Einheit fuer die Anzeige, '' = keine
 *   form    printf-Format der Antwortzeile
 *   text    Bedeutung - erscheint als Kommentar in Loxone Config und in der
 *           Themenliste
 *
 * REIHENFOLGE: neue Messgroessen werden HINTEN angehaengt. Eine Umbenennung
 * bricht bestehende Anlagen, ein Anhaengen nicht.
 *
 * RETAIN, BERICHTIGT 25.09.2026 (Regeln/07, Abschnitt 3): nie retained ist,
 * was der Dienst ueber sich selbst sagt - OK aller Saetze (Speicher hat
 * geantwortet, Modbus-Abfrage glueckte, Preisrechnung glueckte), ERRC, N der
 * Raenge, NOK der Summe -, und was allein durch die Uhr falsch wird (CHGD,
 * DISD, CHGM, DISM: Tag und Monat). Retained bleiben die Geraetezustaende
 * (SOC, FW), der zuletzt angenommene Sollwert (SOLL) und die Zaehler, die auch
 * nach dem Tod des Dienstes wahr bleiben (CHGT, DIST, CYC, EFF). Die Summe geht
 * nicht ueber MQTT; ihre Einteilung steht nur der Vollstaendigkeit halber da.
 *
 * FORM: %F statt %f (25.09.2026, Muster 10 der Nachlese). %f richtet sich
 * nach LC_NUMERIC; unter de_DE.UTF-8 in WSL gemessen stand in der Antwortzeile
 * an Loxone SOC=73,5 statt 73.5 (Fall R20). %F ist davon unabhaengig.
 */
function marstek_felder($satz) {
    if ($satz === 'energy') {
        return array(
            'OK'    => array('quelle' => 'ok',   'analog' => 0, 'min' => 0, 'max' => 1,       'einheit' => '',    'form' => '%d',   'retain' => 0, 'kurz' => 'Zähler gültig', 'text' => '1 = Werte gültig; am Endpunkt 0, sobald sie älter als 900 s sind'),
            'CHGT'  => array('quelle' => 'chgt', 'analog' => 1, 'min' => -1, 'max' => 1000000, 'einheit' => 'kWh', 'form' => '%.2F', 'retain' => 1, 'kurz' => 'geladen gesamt', 'text' => 'geladen gesamt; -1 = noch nie gelesen'),
            'DIST'  => array('quelle' => 'dist', 'analog' => 1, 'min' => -1, 'max' => 1000000, 'einheit' => 'kWh', 'form' => '%.2F', 'retain' => 1, 'kurz' => 'abgegeben gesamt', 'text' => 'abgegeben gesamt; -1 = noch nie gelesen'),
            'CHGD'  => array('quelle' => 'chgd', 'analog' => 1, 'min' => -1, 'max' => 1000,    'einheit' => 'kWh', 'form' => '%.2F', 'retain' => 0, 'kurz' => 'geladen heute', 'text' => 'geladen heute; -1 = noch nie gelesen'),
            'DISD'  => array('quelle' => 'disd', 'analog' => 1, 'min' => -1, 'max' => 1000,    'einheit' => 'kWh', 'form' => '%.2F', 'retain' => 0, 'kurz' => 'abgegeben heute', 'text' => 'abgegeben heute; -1 = noch nie gelesen'),
            'CHGM'  => array('quelle' => 'chgm', 'analog' => 1, 'min' => -1, 'max' => 100000,  'einheit' => 'kWh', 'form' => '%.2F', 'retain' => 0, 'kurz' => 'geladen diesen Monat', 'text' => 'geladen diesen Monat; -1 = noch nie gelesen'),
            'DISM'  => array('quelle' => 'dism', 'analog' => 1, 'min' => -1, 'max' => 100000,  'einheit' => 'kWh', 'form' => '%.2F', 'retain' => 0, 'kurz' => 'abgegeben diesen Monat', 'text' => 'abgegeben diesen Monat; -1 = noch nie gelesen'),
            'CYC'   => array('quelle' => 'cyc',  'analog' => 1, 'min' => -1, 'max' => 100000,  'einheit' => '',    'form' => '%d',   'retain' => 1, 'kurz' => 'Vollzyklen', 'text' => 'Vollzyklen; -1 = noch nie gelesen'),
            'EFF'   => array('quelle' => 'eff',  'analog' => 1, 'min' => -1, 'max' => 100,     'einheit' => '%',   'form' => '%.1F', 'retain' => 1, 'kurz' => 'Wirkungsgrad', 'text' => 'Wirkungsgrad gesamt (abgegeben je geladener kWh); -1 = noch zu wenige Zyklen'),
            'ALTER' => array('quelle' => '_alter', 'analog' => 1, 'min' => -1, 'max' => 31536000, 'einheit' => 's',  'form' => '%d',   'retain' => 0, 'kurz' => 'Alter der Zählerstände', 'text' => 'Alter der Zählerstände in Sekunden; -1 = noch nie gemessen'),
        );
    }
    if ($satz === 'ranks') {
        return array(
            'OK'      => array('quelle' => 'ok',      'analog' => 0, 'min' => 0,  'max' => 1,  'einheit' => '',        'form' => '%d',   'retain' => 0, 'kurz' => 'Preisdaten gültig', 'text' => '1 = Preisdaten gültig'),
            'N'       => array('quelle' => 'n',       'analog' => 1, 'min' => 0,  'max' => 48, 'einheit' => '',        'form' => '%d',   'retain' => 0, 'kurz' => 'bewertete Stunden', 'text' => 'Anzahl bewerteter Stunden im Fenster'),
            'RANK'    => array('quelle' => 'rank',    'analog' => 1, 'min' => 0,  'max' => 99, 'einheit' => '',        'form' => '%d',   'retain' => 0, 'kurz' => 'Rang günstig', 'text' => 'Rang der laufenden Stunde im 24-Stunden-Fenster (1 = günstigste); 99 = keine Daten'),
            'RANKD'   => array('quelle' => 'rankd',   'analog' => 1, 'min' => 0,  'max' => 99, 'einheit' => '',        'form' => '%d',   'retain' => 0, 'kurz' => 'Rang teuer', 'text' => 'derselbe Rang absteigend (1 = teuerste Stunde); 99 = keine Daten'),
            'CURP'    => array('quelle' => 'curp',    'analog' => 1, 'min' => -1, 'max' => 10, 'einheit' => 'EUR/kWh', 'form' => '%.5F', 'retain' => 0, 'kurz' => 'Preis dieser Stunde', 'text' => 'Preis der laufenden Stunde inkl. Aufschlag und USt; -1 = kein Preis'),
            'NEG'     => array('quelle' => 'neg',     'analog' => 0, 'min' => 0,  'max' => 1,  'einheit' => '',        'form' => '%d',   'retain' => 0, 'kurz' => 'Preis negativ', 'text' => '1 = der Preis der laufenden Stunde ist negativ'),
            'MINP'    => array('quelle' => 'minp',    'analog' => 1, 'min' => -1, 'max' => 10, 'einheit' => 'EUR/kWh', 'form' => '%.5F', 'retain' => 0, 'kurz' => 'günstigste Stunde', 'text' => 'günstigste Stunde im Fenster; -1 = keine Preise'),
            'MAXP'    => array('quelle' => 'maxp',    'analog' => 1, 'min' => -1, 'max' => 10, 'einheit' => 'EUR/kWh', 'form' => '%.5F', 'retain' => 0, 'kurz' => 'teuerste Stunde', 'text' => 'teuerste Stunde im Fenster; -1 = keine Preise'),
            'SPREAD'  => array('quelle' => 'spread',  'analog' => 1, 'min' => -1, 'max' => 10, 'einheit' => 'EUR/kWh', 'form' => '%.5F', 'retain' => 0, 'kurz' => 'Preisspanne', 'text' => 'Abstand teuerste zu günstigster Stunde - lohnt sich der Umschlag heute?; -1 = keine Preise'),
            'NEXTP'   => array('quelle' => 'nextp',   'analog' => 1, 'min' => -1, 'max' => 10, 'einheit' => 'EUR/kWh', 'form' => '%.5F', 'retain' => 0, 'kurz' => 'Preis nächste Stunde', 'text' => 'Preis der nächsten Stunde; -1 = keine Preise'),
            'HBIS'    => array('quelle' => 'hbis',    'analog' => 1, 'min' => -1, 'max' => 24, 'einheit' => 'h',       'form' => '%d',   'retain' => 0, 'kurz' => 'Stunden bis günstigste', 'text' => 'Stunden bis zur günstigsten Stunde (0 = jetzt); -1 = unbekannt'),
            'HBISMAX' => array('quelle' => 'hbismax', 'analog' => 1, 'min' => -1, 'max' => 24, 'einheit' => 'h',       'form' => '%d',   'retain' => 0, 'kurz' => 'Stunden bis teuerste', 'text' => 'Stunden bis zur teuersten Stunde (0 = jetzt); -1 = unbekannt'),
            'ERRC'    => array('quelle' => 'errc',    'analog' => 1, 'min' => 0,  'max' => 9,  'einheit' => '',        'form' => '%d',   'retain' => 0, 'kurz' => 'Grund für OK=0', 'text' => 'Grund für OK=0: 0 in Ordnung, 1 keine Preise geholt, 2 Fenster zu kurz, 3 keine Preise für die laufende Stunde'),
            // Gruppe 22 (1.1.27, V1/E-E1): woher die Preise dieses Laufs kommen - neues Feld HINTEN im Satz.
            'QUELLE'  => array('quelle' => 'quelle',  'analog' => 1, 'min' => -1, 'max' => 1,  'einheit' => '',        'form' => '%d',   'retain' => 0, 'kurz' => 'Preisquelle', 'text' => 'Preisquelle: 0 = eigener Abruf bei aWATTar, 1 = Spotpreis-Plugin über haus/strompreis; -1 = keine Preise'),
        );
    }
    if ($satz === 'summe') {
        return array(
            'OK'      => array('quelle' => 'ok',      'analog' => 0, 'min' => 0,      'max' => 1,     'einheit' => '',    'form' => '%d',   'retain' => 0, 'kurz' => 'alle Speicher erreichbar', 'text' => '1 = ALLE Speicher haben geantwortet; 0 auch, sobald die älteste Messung älter als 180 s ist'),
            'N'       => array('quelle' => 'n',       'analog' => 1, 'min' => 0,      'max' => 9,     'einheit' => '',    'form' => '%d',   'retain' => 1, 'kurz' => 'Anzahl Speicher', 'text' => 'Anzahl eingetragener Speicher'),
            'NOK'     => array('quelle' => 'nok',     'analog' => 1, 'min' => 0,      'max' => 9,     'einheit' => '',    'form' => '%d',   'retain' => 0, 'kurz' => 'Speicher ohne Antwort', 'text' => 'Anzahl Speicher ohne Antwort'),
            'SOC'     => array('quelle' => 'soc',     'analog' => 1, 'min' => -1,     'max' => 100,   'einheit' => '%',   'form' => '%.1F', 'retain' => 1, 'kurz' => 'Ladezustand gewichtet', 'text' => 'nach Kapazität gewichteter Ladezustand; -1 = nicht bildbar'),
            'KAPAZ'   => array('quelle' => 'kapaz',   'analog' => 1, 'min' => -1,     'max' => 1000,  'einheit' => 'kWh', 'form' => '%.2F', 'retain' => 1, 'kurz' => 'Gesamtkapazität', 'text' => 'Gesamtkapazität; -1 = bei mindestens einem Speicher nicht eingetragen'),
            'RESTKWH' => array('quelle' => 'restkwh', 'analog' => 1, 'min' => -1,     'max' => 1000,  'einheit' => 'kWh', 'form' => '%.2F', 'retain' => 1, 'kurz' => 'gespeicherte Menge', 'text' => 'noch gespeicherte Menge; -1 = nicht bildbar'),
            'BATP'    => array('quelle' => 'batp',    'analog' => 1, 'min' => -40000, 'max' => 40000, 'einheit' => 'W',   'form' => '%d',   'retain' => 0, 'kurz' => 'Batterieleistung gesamt', 'text' => 'Summe der Batterieleistungen (+ lädt / - entlädt)'),
            'ALTER'   => array('quelle' => 'alter',   'analog' => 1, 'min' => -1,     'max' => 31536000, 'einheit' => 's',   'form' => '%d',   'retain' => 0, 'kurz' => 'Alter der Teilmessungen', 'text' => 'Alter der ältesten Teilmessung; -1 = nicht bildbar'),
        );
    }
    return array(
        'OK'        => array('quelle' => 'ok',    'analog' => 0, 'min' => 0,      'max' => 1,      'einheit' => '',   'form' => '%d',   'retain' => 0, 'kurz' => 'Speicher erreichbar', 'text' => '1 = Speicher erreichbar; am Endpunkt 0, sobald die letzte Messung älter als 180 s ist'),
        'SOC'       => array('quelle' => 'soc',   'analog' => 1, 'min' => -1,     'max' => 100,    'einheit' => '%',  'form' => '%.1F', 'retain' => 1, 'kurz' => 'Ladezustand', 'text' => 'Ladezustand; -1 = noch nie gemessen'),
        'BATP'      => array('quelle' => 'batp',  'analog' => 1, 'min' => -10000, 'max' => 10000,  'einheit' => 'W',  'form' => '%d',   'retain' => 0, 'kurz' => 'Batterieleistung', 'text' => 'Batterieleistung (+ lädt / - entlädt)'),
        'TEMP'      => array('quelle' => 'temp',  'analog' => 1, 'min' => -20,    'max' => 80,     'einheit' => '°C', 'form' => '%.1F', 'retain' => 0, 'kurz' => 'Batterietemperatur', 'text' => 'Batterietemperatur'),
        'GRIDP'     => array('quelle' => 'gridp', 'analog' => 1, 'min' => -20000, 'max' => 20000,  'einheit' => 'W',  'form' => '%d',   'retain' => 0, 'kurz' => 'Netzleistung', 'text' => 'Netzleistung am Speicher'),
        'FW'        => array('quelle' => 'fw',    'analog' => 1, 'min' => -1,     'max' => 100000, 'einheit' => '',   'form' => '%d',   'retain' => 1, 'kurz' => 'Firmwarestand', 'text' => 'Firmwarestand des Geräts; -1 = unbekannt'),
        // BERICHTIGT 24.08.2026: hiess "Betriebsmodus des Geraets" mit Bereich
        // 0..10 und ist in Wahrheit die Antwortzeit. Die eigene Ausfuhr aus
        // Loxone Config fuehrt dasselbe Feld mit 0..10000 und "ms".
        'MS'        => array('quelle' => 'ms',    'analog' => 1, 'min' => -1,     'max' => 10000,  'einheit' => 'ms', 'form' => '%d',   'retain' => 0, 'kurz' => 'Antwortzeit', 'text' => 'Antwortzeit des Geräts; -1 = noch nie gemessen'),
        // O11 (30.09.2026): ALTER und SOLLALTER wachsen ohne Grenze; mit
        // MaxVal 86400 war in Loxone nach einem Tag ohne Sollwert nicht mehr
        // der gesendete Wert zu sehen. Ein Jahr reicht fuer jede Anlage.
        'ALTER'     => array('quelle' => '_alter',     'analog' => 1, 'min' => -1,     'max' => 31536000, 'einheit' => 's', 'form' => '%d', 'retain' => 0, 'kurz' => 'Alter der Messung', 'text' => 'Alter der letzten echten Messung in Sekunden; -1 = noch nie gemessen'),
        'ZAEHLER'   => array('quelle' => '_zaehler',   'analog' => 1, 'min' => -1,     'max' => 999,   'einheit' => '',  'form' => '%d', 'retain' => 0, 'kurz' => 'Herzschlag (vorige Runde)', 'text' => 'Herzschlag des Minutentakts beim VORIGEN Durchgang, zählt 0..999 um; das Thema takt_zaehler trägt den aktuellen Stand; -1 = der Takt läuft nicht'),
        'SOLL'      => array('quelle' => '_soll',      'analog' => 1, 'min' => -32768, 'max' => 10000, 'einheit' => 'W', 'form' => '%d', 'retain' => 1, 'kurz' => 'angenommener Sollwert', 'text' => 'zuletzt vom Gerät ANGENOMMENER Sollwert (+ laden); -32768 = keiner'),
        'SOLLALTER' => array('quelle' => '_sollalter', 'analog' => 1, 'min' => -1,     'max' => 31536000, 'einheit' => 's', 'form' => '%d', 'retain' => 0, 'kurz' => 'Alter des Sollwerts', 'text' => 'Sekunden seit dem letzten angenommenen Sollwert; -1 = keiner'),
        'FBREST'    => array('quelle' => '_fbrest',    'analog' => 1, 'min' => -2,     'max' => 86400, 'einheit' => 's', 'form' => '%d', 'retain' => 0, 'kurz' => 'Rest bis Auto-Fallback', 'text' => 'Sekunden bis zum Auto-Fallback; -1 = abgeschaltet, -2 = kein Passivbetrieb'),
    );
}

/**
 * Wert eines Feldes aus dem Ergebnis-Array holen.
 *
 * Die abgeleiteten Felder (Praefix _) werden hier gerechnet - an genau einer
 * Stelle, damit Endpunkt und MQTT nie verschiedene Zahlen tragen.
 */
function marstek_feldwert(array $f, array $werte, $dev = 1) {
    $q = $f['quelle'];
    if ($q === '_alter') {
        $m = (int) (isset($werte['mess']) ? $werte['mess'] : 0);
        return $m > 0 ? time() - $m : -1;
    }
    if ($q === '_zaehler') {
        $h = marstek_herzstand();
        // Laeuft der Takt nicht mehr, ist die Zahl wertlos - dann -1.
        return ($h['ts'] > 0 && time() - $h['ts'] <= MARSTEK_TAKT_SCHRANKE) ? $h['zaehler'] : -1;
    }
    if ($q === '_soll') {
        $s = marstek_soll_lesen($dev);
        return $s['p'] === null ? -32768 : (int) $s['p'];
    }
    if ($q === '_sollalter') {
        $s = marstek_soll_lesen($dev);
        return $s['ts'] > 0 ? time() - $s['ts'] : -1;
    }
    if ($q === '_fbrest') {
        return marstek_fallback_rest($dev);
    }
    // Gruppe 1 (1.1.25, Entwurf mv 2.3 a): ein Feld ohne Wert ist -1, nicht 0 (Regel des Hausherrn,
    // Entscheidung 3; wirkt auf Endpunkt und MQTT).
    return isset($werte[$q]) ? $werte[$q] : -1;
}

/**
 * Die Antwortzeile fuer Loxone aus der Feldtabelle bauen.
 *
 * Kopf und Felder kommen aus derselben Quelle wie die Vorlage - eine Zeile,
 * die der Vorlage widerspricht, kann so gar nicht mehr entstehen.
 */
function marstek_zeile($satz, array $werte, $dev = 1) {
    $kopf = array('status' => 'MARSTEK', 'energy' => 'ENERGY', 'ranks' => 'RANKS', 'summe' => 'SUMME');
    // C5 (Entscheidung 4): OK=0, sobald ALTER groesser als das Dreifache des Takts ist.
    $werte = marstek_ok_nach_alter($satz, $werte);
    $out = isset($kopf[$satz]) ? $kopf[$satz] : strtoupper($satz);
    foreach (marstek_felder($satz) as $name => $f) {
        $out .= ';' . $name . '=' . sprintf($f['form'], marstek_feldwert($f, $werte, $dev));
    }
    return $out . "\n";
}

/* ---------------- Loxone-Vorlage ---------------- */

/** Gepruefter PHP-Nachbau des LoxoneTemplateBuilder - Attributreihenfolge,
 *  CRLF und der Tabulator vor den Kindelementen entsprechen dem Original.
 *  Uebernommen aus LoxBerry-Plugin-APC-UPS, nur das Kuerzel getauscht. */
function marstek_xml_virtual_in_http($kopf, $cmds) {
    $crlf = "\r\n";
    $o = '<?xml version="1.0" encoding="utf-8"?>' . $crlf;
    $o .= '<VirtualInHttp HintText="" ';
    $o .= 'Title="' . marstek_x($kopf['title']) . '" ';
    $o .= 'Comment="' . marstek_x(isset($kopf['comment']) ? $kopf['comment'] : '') . '" ';
    $o .= 'Address="' . marstek_x(isset($kopf['address']) ? $kopf['address'] : '') . '" ';
    $o .= 'PollingTime="' . marstek_x(isset($kopf['polling']) ? $kopf['polling'] : '60') . '"';
    $o .= '>' . $crlf;
    $o .= "\t" . '<Info templateType="2" minVersion="17010727"/>' . $crlf; // wie Original-Export aus Loxone Config 17.1
    foreach ($cmds as $c) {
        $o .= "\t" . '<VirtualInHttpCmd ';
        $o .= 'Title="' . marstek_x($c['title']) . '" ';
        $o .= 'Comment="' . marstek_x($c['comment']) . '" ';
        $o .= 'Check="' . marstek_x($c['check']) . '" ';
        $o .= 'Signed="' . ($c['min'] < 0 ? 'true' : 'false') . '" ';
        $o .= 'Analog="' . ($c['analog'] ? 'true' : 'false') . '" ';
        $o .= 'SourceValLow="0" DestValLow="0" SourceValHigh="1" DestValHigh="1" DefVal="0" ';
        $o .= 'MinVal="' . (int) $c['min'] . '" ';
        $o .= 'MaxVal="' . (int) $c['max'] . '" ';
        $o .= 'Unit="' . marstek_x(isset($c['unit']) ? $c['unit'] : '<v>') . '" ';
        $o .= 'HintText=""';
        $o .= '/>' . $crlf;
    }
    $o .= '</VirtualInHttp>' . $crlf;
    return $o;
}

/** <v.n> zum Zahlenformat des Feldes. */
function marstek_einheit_muster(array $f) {
    $nk = 0;
    if (preg_match('/%\.(\d)[fF]/', (string) $f['form'], $m)) { $nk = (int) $m[1]; }
    return '<v.' . $nk . '>';
}

function marstek_x($s) {
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

/**
 * Hausstandard: Zustand des MQTT-Gateways aus general.json.
 * Rueckgabe: array(autostart, fassung) oder null.
 *
 * fassung 0 heisst NICHT LESBAR und ist bewusst nicht auf 1 vorbelegt:
 * "unbekannt" und "Fassung 1" sind verschiedene Aussagen, und die Oberflaeche
 * behandelt sie verschieden - unter V2 gibt es die Abo-Eingabe gar nicht mehr.
 */
function marstek_mqtt_gateway_info() {
    $p = marstek_paths();
    // Nur mit Wurzel (25.09.2026): im Archivmodus las die Oberflaeche sonst
    // ueber LBHOMEDIR die general.json der Anlage.
    $home = $p['lbhome'];
    if ($home === '') { return null; }
    $gj = $home . '/config/system/general.json';
    if (!is_file($gj)) { return null; }
    $d = json_decode((string) @file_get_contents($gj), true);
    if (!is_array($d) || !isset($d['Mqtt']) || !is_array($d['Mqtt'])) { return null; }
    return array(
        'autostart' => gesund_autostart(isset($d['Mqtt']['Gatewayautostart']) ? $d['Mqtt']['Gatewayautostart'] : null),
        'fassung'   => isset($d['Mqtt']['Gatewayversion']) ? (int) $d['Mqtt']['Gatewayversion'] : 0,
    );
}


/** Der Rechnername fuer die Adressen in den Vorlagen. */
function marstek_host() {
    return isset($_SERVER['HTTP_HOST']) && $_SERVER['HTTP_HOST'] !== ''
        ? preg_replace('/[^A-Za-z0-9\.\-:]/', '', (string) $_SERVER['HTTP_HOST'])
        : (gethostname() ?: 'loxberry');
}

/**
 * Der Abfragetakt je Satz - EINE Quelle.
 *
 * BERICHTIGT 04.09.2026: bis 1.1.4 stand er zweimal, in index.php als
 * 'takt' und hier als Bedingung "status ? 60 : 300". Fuer ?summe liefen
 * beide auseinander - die Oberflaeche nannte 60 s, die Datei daneben trug
 * PollingTime="300". Der Status und die Summe haengen am Geraet und werden
 * minuetlich gebraucht, Raenge und Zaehlerstaende aendern sich stuendlich.
 */
function marstek_satz_takt($satz) {
    $t = array('status' => 60, 'summe' => 60, 'ranks' => 300, 'energy' => 300);
    return isset($t[$satz]) ? $t[$satz] : 300;
}

/** Vorlage fuer den Import in Loxone Config. Rueckgabe: array(name, inhalt) */
function marstek_vorlage($satz = 'status', $dev = 1) {
    $satz = in_array($satz, array('status', 'energy', 'ranks', 'summe'), true) ? $satz : 'status';
    $host = marstek_host();
    // Gruppe 22 (1.1.27, M9): der Ordner aus marstek_paths() - dieselbe Quelle wie jeder andere Pfad.
    $ordner = marstek_paths()['plugin'];
    $dev = max(1, min(9, (int) $dev));
    $d = marstek_dev($dev);
    $je_geraet = ($satz !== 'ranks' && $satz !== 'summe');
    // Der Titel traegt den Geraetenamen, nicht einen Platzhalter - wer zwei
    // Speicher hat, findet sie in Loxone Config sonst nicht auseinander.
    $gname = '';
    if ($je_geraet) {
        $gname = $d !== null ? ' ' . preg_replace('/[^A-Za-z0-9 _\-]/', '', $d['name']) : ' ' . $dev;
    }
    $cmds = array();
    foreach (marstek_felder($satz) as $name => $f) {
        $cmds[] = array(
            // Der Title wird in Loxone Config zur BEZEICHNUNG.
            //
            // BERICHTIGT 06.09.2026. Bis 1.1.6 stand hier der technische
            // Schluessel - MARSTEK_RANKS_HBIS, MARSTEK_STATUS_MS -, und der
            // Anwender musste 43 Eingaenge von Hand umbenennen: genau die
            // Arbeit, die die Vorlage ihm abnehmen soll. Es gab dafuer auch
            // keinen Grund. Regeln/07 sagt es ausdruecklich:
            // "Virtueller HTTP-Eingang: Zuordnung im Suchtext, Titel frei".
            // Die Zuordnung leistet die
            // Befehlserkennung ('check' weiter unten), der Titel ist davon
            // unabhaengig. Der Zwang, den technischen Namen zu fuehren, gilt
            // ausdruecklich nur fuer GATEWAY-Eingaenge; dort benennt das
            // Gateway die Werte nach dem Thema und ordnet nur ueber den Namen
            // zu: der Virtuelle Eingang wird in Loxone Config mit genau diesem
            // Titel angelegt (Regeln/07, berichtigt 1.1.35).
            //
            // 'kurz' ist ueber alle vier Saetze eindeutig (43 Felder, 43
            // verschiedene Werte, laengster 28 Zeichen - nachgemessen). Das
            // Kuerzel "Marstek" davor haelt die Bezeichnung im ganzen
            // Loxone-Projekt auseinander, so wie es die von Hand gepflegten
            // Eingaenge dieser Anlage seit jeher mit "Speicher " tun.
            'title' => 'Marstek ' . $f['kurz'] . ($je_geraet && $dev > 1 ? $gname : ''),
            // Der Comment wird in Loxone Config zum ANZEIGENAMEN der Kachel,
            // nicht zur Dokumentation. BERICHTIGT 04.09.2026: bis 1.1.4 stand
            // hier der ganze Erklaertext - gemessen bis 112 Zeichen, und die
            // massgebliche eigene Ausfuhr vom 12.08.2026 fuehrt ihn leer.
            // Jetzt die Kurzform; der lange Text bleibt in der Oberflaeche.
            // Welle Bild 16 (1.1.23, E9): in der Sprache der Oberflaeche ([FELD_KURZ]); deutsch
            // unveraendert die Kurzform, der Titel darueber bleibt fest deutsch.
            'comment' => marstek_feld_kurz($satz, $name),
            // Das Trennzeichen gehoert in den Suchtext. Ohne es haengt allein
            // an der Reihenfolge der Zeile, dass der richtige Wert ankommt -
            // eine Zusicherung, die beim naechsten neuen Feld still faellt.
            'check' => '\i;' . $name . '=\i\v',
            // Nachkommastellen aus dem Format der Antwortzeile: ein Preis
            // mit %.5f wurde bis 1.1.4 als <v.1> angezeigt, also 0,3 statt
            // 0,28374 - und OK als "1,0".
            'unit' => marstek_einheit_muster($f) . ($f['einheit'] !== '' ? ' ' . $f['einheit'] : ''),
            'analog' => $f['analog'], 'min' => $f['min'], 'max' => $f['max'],
        );
    }
    $q = '?' . $satz . ($je_geraet && $dev > 1 ? '&dev=' . $dev : '');
    $endung = ($je_geraet && $dev > 1) ? '_' . $dev : '';
    return array('VI_marstek_' . $satz . $endung . '.xml', marstek_xml_virtual_in_http(array(
        'title' => 'Marstek ' . ucfirst($satz) . $gname,
        'address' => 'http://' . $host . '/plugins/' . $ordner . '/marstek.php' . $q,
        'polling' => (string) marstek_satz_takt($satz),
        // Welle Bild 16 (1.1.23, E9): Kommentar aus der Sprachdatei, Titel fest.
        'comment' => sprintf(marstek_t('LOX.VK_VI'), date('d.m.Y')),
    ), $cmds));
}

/**
 * Vorlage der Steuerbefehle (Virtueller Ausgang) - Format wie Original-Export
 * aus Loxone Config 17.1.
 *
 * BERICHTIGT 24.08.2026: der ANALOGE Befehl traegt jetzt die vier
 * Skalierungsattribute SourceValLow, DestValLow, SourceValHigh, DestValHigh
 * zwischen RepeatRate und HintText. Der digitale traegt sie nicht - sie sind
 * nicht dasselbe Element mit einem anderen Haken. Gemessen an einer echten
 * Ausfuhr; dort standen 0, 0, 10, 10.
 *
 * Und es gibt sie jetzt je Geraet: bis 1.0.16 kannte diese Funktion gar
 * keinen Geraeteparameter, fuer Speicher 2 bis 4 fehlte der Sollwert-Befehl.
 */
function marstek_vo_vorlage($dev = 1) {
    $host = marstek_host();
    // Gruppe 22 (1.1.27, M9): der Ordner aus marstek_paths().
    $ordner = marstek_paths()['plugin'];
    $cfg = marstek_config();
    $dev = max(1, min(9, (int) $dev));
    $d = marstek_dev($dev);
    $tok = isset($cfg['aktionstoken']) ? (string) $cfg['aktionstoken'] : '';
    $q = $dev > 1 ? '&dev=' . $dev : '';
    $gname = $d !== null ? ' ' . preg_replace('/[^A-Za-z0-9 _\-]/', '', $d['name'])
                         : ($dev > 1 ? ' ' . $dev : '');
    $crlf = "\r\n";
    $o = '<?xml version="1.0" encoding="utf-8"?>' . $crlf;
    // Die Befehle tragen Schluessel, keine blanken Listenwerte: nur so sieht
    // umschrift_pruefen.py ihren Text. Bis 1.1.6 standen hier vier
    // Umschriften ("ueber", "enthaelt", "laedt", "entlaedt"), die in Loxone
    // Config als Anzeige- und Befehlsname auf dem Bildschirm standen - und
    // kein Werkzeug hat sie gefunden.
    // Welle Bild 16 (1.1.23, E9): Kommentare aus der Sprachdatei; die Titel bleiben fest deutsch.
    $o .= '<VirtualOut HintText="" Title="' . marstek_x('Marstek steuern' . $gname) . '" Comment="'
        . marstek_x(sprintf(marstek_t('LOX.VK_VO'), $ordner))
        . '" Address="http://' . marstek_x($host) . '" CmdInit="" CloseAfterSend="true" CmdSep="">' . $crlf;
    $o .= "\t" . '<Info templateType="3" minVersion="17010727"/>' . $crlf;
    // 'anzeige' ist NEU in 1.1.8 und nicht dasselbe wie 'title'.
    //
    // Der Comment wird in Loxone Config zum Anzeigenamen, der Title zur
    // Bezeichnung. Bis 1.1.7 stand hier Comment="" - dann zeigt Config den
    // Titel, was lesbar ist, aber ohne Hinweis auf das Geraet: "Handbetrieb:
    // Modus Auto" steht in der Bausteinsuche, ohne dass jemand sieht, dass
    // der Speicher gemeint ist.
    //
    // Warum nicht einfach der Titel als Anzeigename: mit dem Vorsatz kaeme
    // der erste auf 48 Zeichen, und ueber etwa 40 ist es ein Satz und kein
    // Name (Regeln/07). Der Kachelname sagt deshalb nur "Sollwert setzen
    // (W)"; das Vorzeichen erklaert die Bezeichnung daneben.
    // Energie-1 C1: jede Adresse traegt von=loxone, damit die Schreiber-Wache
    // den Miniserver von anderen Schreibern unterscheidet. Wer die Vorlage
    // nicht neu einliest, erscheint dort als "ohne Kennung" - kein Fehler.
    //
    // Welle Bild 16 (1.1.23, E10): der Sollwert geht als <v.0> hinaus. Der Endpunkt nimmt nur ganze Zahlen
    // (^-?\d{1,6}$, sonst HTTP 400 ERR=P - und der Speicher stoppt nach 240 s). Mit <v> trug ein Sollwert aus
    // einem Zaehler mit Nachkommastelle eine; die Einspeisebremse sendet seit jeher <v.0>.
    foreach (array(
        array('title' => 'Sollwert setzen (W, + lädt / - entlädt)',
              'anzeige' => marstek_t('LOX.VK_SOLL'),
              'adresse' => '/marstek.php?p=<v.0>&t=240' . $q . '&von=loxone', 'analog' => true),
        array('title' => 'Handbetrieb: Modus Auto',
              'anzeige' => marstek_t('LOX.VK_AUTO'),
              'adresse' => '/marstek.php?mode=auto' . $q . '&von=loxone', 'analog' => false),
        array('title' => 'Handbetrieb: Modus AI',
              'anzeige' => marstek_t('LOX.VK_AI'),
              'adresse' => '/marstek.php?mode=ai' . $q . '&von=loxone', 'analog' => false),
    ) as $c) {
        $o .= "\t" . '<VirtualOutCmd Title="' . marstek_x($c['title']) . '" Comment="'
            . marstek_x('Marstek' . $gname . ': ' . $c['anzeige'])
            . '" CmdOnMethod="GET" CmdOffMethod="GET" ';
        $o .= 'CmdOn="' . marstek_x('/plugins/' . $ordner . $c['adresse'] . '&token=' . $tok) . '" ';
        $o .= 'CmdOnHTTP="" CmdOnPost="" CmdOff="" CmdOffHTTP="" CmdOffPost="" CmdAnswer="" ';
        $o .= 'Analog="' . (!empty($c['analog']) ? 'true' : 'false') . '" Repeat="0" RepeatRate="0" ';
        if (!empty($c['analog'])) {
            $o .= 'SourceValLow="0" DestValLow="0" SourceValHigh="10" DestValHigh="10" ';
        }
        $o .= 'HintText=""/>' . $crlf;
    }
    $o .= '</VirtualOut>' . $crlf;
    return array('VQ_marstek_steuern' . ($dev > 1 ? '_' . $dev : '') . '.xml', $o);
}

/* ================= Gruppe 1 (1.1.25): MQTT-Weg fuer Werte und Befehle =====================
 *
 * Hausherr 18.10.2026 (Bauvorschrift Gruppe 1): Werte UND Befehle zwischen Plugin und Loxone gehen ueber MQTT;
 * Musterprojekt, Vorlagen und Haus nutzen nur MQTT, die HTTP-Wege bleiben fuer bestehende Anlagen. Gateway V1 und
 * V2 werden beide unterstuetzt. Seit 1.1.26 geht auch der Sollwert der Regelung ueber MQTT (Hausherr 20.10.2026
 * nach der V2-Messung; bin/befehle_zuordnung.php, $mv_sollwert_frei); der HTTP-Weg mit Aktionstoken bleibt fuer
 * bestehende Anlagen. Entwurf: Musterprojekt/entwurf_gruppe1_mv.txt, Abschnitte 2 und 3.
 */

/**
 * Der Name, den das MQTT-Gateway aus einem Thema bildet (Regeln/07 Abschnitt 1; V2 build_vi_name, am Geraet gelesen
 * 18.10.2026): "/", "%" und Leerzeichen werden "_". EINE Funktion fuer die MQTT-Vorlagen, die Hakenliste und den
 * Reiter - ein Gateway-Eingang, dessen Titel nicht genau so heisst, bekommt beim naechsten Wert einen Zwilling.
 * $thema ohne Praefix ('soc', 'rang_curp', 'status/zaehler'); $dev waehlt das Praefix (Geraet 2..9: <praefix>/N).
 */
function marstek_gateway_name($thema, $dev = 1)
{
    return str_replace(array('/', '%', ' '), '_', marstek_mqtt_prefix($dev) . '/' . $thema);
}

/**
 * Die Werte, die ueber das MQTT-Gateway nach Loxone gehen (Entwurf mv 2.1, ohne Importvorlage - Entscheidung des
 * Hausherrn 19.10.2026, Regeln/07 Abschnitt 4 R2_078): je Feld des Satzes das Thema, die Kurzform (Kachelname, in
 * der Sprache der Oberflaeche), Einheit und Grenzen. Der Status ohne ZAEHLER - das Thema zaehler haengt einen Takt
 * hinterher (marstek_mqtt_themen()); dafuer hinter ALTER das Lebenszeichen status/zaehler und am Ende
 * status/befehle (Befehlsdienst laeuft), beide nur beim Grundpraefix (Geraet 1): es gibt sie je Plugin, nicht je
 * Speicher. status/befehle liefert die Befehlsbruecke mit 1 (laeuft), 0 (aus) und -1 (Fehler).
 */
function marstek_mqtt_werte_felder($satz, $dev = 1)
{
    $aus = array();
    $vor = $satz === 'energy' ? 'energie_' : ($satz === 'ranks' ? 'rang_' : '');
    foreach (marstek_felder($satz) as $name => $f) {
        if ($satz === 'status' && $name === 'ZAEHLER') {
            continue;
        }
        $aus[] = array('thema' => $vor . strtolower($name), 'kurz' => marstek_feld_kurz($satz, $name),
                       'einheit' => $f['einheit'], 'analog' => $f['analog'], 'min' => $f['min'], 'max' => $f['max']);
        if ($satz === 'status' && $name === 'ALTER' && (int) $dev === 1) {
            $aus[] = array('thema' => 'status/zaehler', 'kurz' => marstek_t('FELD_KURZ.STATUS_LEBENSZEICHEN'),
                           'einheit' => '', 'analog' => 1, 'min' => 0, 'max' => 999);
        }
    }
    if ($satz === 'status' && (int) $dev === 1) {
        $aus[] = array('thema' => 'status/befehle', 'kurz' => marstek_t('FELD_KURZ.STATUS_BEFEHLE'),
                       'einheit' => '', 'analog' => 1, 'min' => -1, 'max' => 1);
    }
    return $aus;
}

/**
 * Namenstabelle fuer den Reiter "Einbindung in Loxone" (Entscheidung des Hausherrn 19.10.2026): fuer Werte ueber das
 * MQTT-Gateway gibt es KEINE Importvorlage - die LoxBerry-Anleitung zum Gateway verlangt einen einfachen
 * "Virtuellen Eingang", keinen "Virtuellen HTTP-Eingang" (Regeln/07 Abschnitt 4, R2_078). Der Anwender legt je
 * Zeile einen Virtuellen Eingang an, Bezeichnung genau der Name (Gateway-Name des Themas). Reihenfolge: je Speicher
 * Status (mit den beiden Lebenszeichen beim ersten) und Energiezaehler, am Ende einmal die Raenge.
 * Rueckgabe Liste array('name', 'thema', 'bedeutung', 'einheit', 'bereich', 'text' => false) - alle Werte dieses
 * Plugins sind Zahlen (ein Virtueller Texteingang ist nicht noetig); 'digital' = nur 0/1.
 */
function marstek_mqtt_namenstabelle()
{
    $aus = array();
    $dazu = function ($c, $dev) use (&$aus) {
        $basis = strpos($c['thema'], 'status/') === 0 || strpos($c['thema'], 'rang_') === 0;
        $d = $basis ? 1 : $dev;
        $aus[] = array('name' => marstek_gateway_name($c['thema'], $d), 'thema' => marstek_mqtt_prefix($d) . '/' . $c['thema'],
                       'bedeutung' => $c['kurz'], 'einheit' => (string) $c['einheit'],
                       'bereich' => empty($c['analog']) ? '0/1' : $c['min'] . ' … ' . $c['max'],
                       'digital' => empty($c['analog']), 'text' => false);
    };
    $devs = marstek_devices();
    foreach ($devs ? array_keys($devs) : array(1) as $dev) {
        foreach (array('status', 'energy') as $satz) {
            foreach (marstek_mqtt_werte_felder($satz, $dev) as $c) {
                $dazu($c, $dev);
            }
        }
    }
    foreach (marstek_mqtt_werte_felder('ranks', 1) as $c) {
        $dazu($c, 1);
    }
    // Gruppe 22 (1.1.27, V2): die Urlaubsregel (Musterprojekt Steuerung #63).
    $dazu(array('thema' => 'urlaub', 'kurz' => marstek_t('FELD_KURZ.URLAUB'), 'einheit' => '', 'analog' => 1,
                'min' => -1, 'max' => 1), 1);
    return $aus;
}

/**
 * Gateway Fassung 2: die Datenpunkte zum Anhaken (Entwurf mv 2.6, E18). Reihenfolge des Entwurfs: die 14 Raenge
 * (Grundpraefix; seit 1.1.27 mit rang_quelle) und die Urlaubsregel urlaub (Gruppe 22), je Speicher die 10 Zaehler
 * und die 11 Statuswerte (ohne zaehler), nach dem ersten Speicher die beiden Lebenszeichen status/zaehler und
 * status/befehle - bei einem Speicher 38 Haken. "Noncached" (N) brauchen
 * die Werte, die oft denselben Wert senden und nach einem Neustart des Miniservers sonst fehlten: rang_ok,
 * energie_ok, ok, status/befehle. "Zuruecksetzen nach Senden" bekommt keiner (ok fiele sonst nach jedem Wert auf 0).
 * Rueckgabe Liste array('name', 'thema', 'bedeutung', 'noncached').
 */
function marstek_mqtt_hakenliste()
{
    $aus = array();
    $nc = array('rang_ok', 'energie_ok', 'ok', 'status/befehle');
    $dazu = function ($thema, $dev, $bedeutung) use (&$aus, $nc) {
        $aus[] = array('name' => marstek_gateway_name($thema, $dev), 'thema' => marstek_mqtt_prefix($dev) . '/' . $thema,
                       'bedeutung' => $bedeutung, 'noncached' => in_array($thema, $nc, true));
    };
    foreach (array_keys(marstek_felder('ranks')) as $n) {
        $dazu('rang_' . strtolower($n), 1, marstek_feldtext('ranks', $n));
    }
    $dazu('urlaub', 1, marstek_t('MQTT.T_URLAUB'));   // Gruppe 22 (1.1.27, V2)
    $devs = marstek_devices();
    $erster = true;
    foreach ($devs ? array_keys($devs) : array(1) as $dev) {
        foreach (array_keys(marstek_felder('energy')) as $n) {
            $dazu('energie_' . strtolower($n), $dev, marstek_feldtext('energy', $n));
        }
        foreach (array_keys(marstek_felder('status')) as $n) {
            if ($n !== 'ZAEHLER') {
                $dazu(strtolower($n), $dev, marstek_feldtext('status', $n));
            }
        }
        if ($erster) {
            $dazu('status/zaehler', 1, marstek_t('MQTT.T_STATUS_ZAEHLER'));
            $dazu('status/befehle', 1, marstek_t('MQTT.T_STATUS_BEFEHLE'));
            $erster = false;
        }
    }
    return $aus;
}

/* ---------------- Gateway V2: Selbsttest der Haken (Nachtwelle N4, 1.1.28) ---------------- */

/** Die angehakten Themen des MQTT-Gateways V2 (gesund.php): Thema => Noncached, null = nicht lesbar. */
function marstek_v2_abos($daten)
{
    return gesund_abos($daten);
}

/** Soll gegen Ist (gesund.php): array(1|0, fehlt, noncached_fehlt, noncached_zu_viel, angehakt, soll). */
function marstek_v2_haken_abgleich(array $soll, array $abo)
{
    return gesund_haken_abgleich($soll, $abo);
}

/**
 * Das Soll fuer den Selbsttest: marstek_mqtt_hakenliste() - DIESELBE Funktion wie die Hakenliste im Reiter MQTT
 * (Regeln/07; bei einem Speicher 38 Haken, alle Zahlen). Noncached: rang_ok, energie_ok, ok, status/befehle.
 */
function marstek_v2_haken_soll()
{
    $aus = array();
    foreach (marstek_mqtt_hakenliste() as $z) {
        $aus[] = array('thema' => $z['thema'], 'name' => $z['name'], 'noncached' => (bool) $z['noncached']);
    }
    return $aus;
}

/**
 * Selbsttestzeile "Gateway V2: sind alle Datenpunkte der Hakenliste angehakt?" (Nachtwelle N4, Vorschrift Punkt 4):
 * array(1|0|2, Text ohne Markup). 1 alle Haken da und Noncached wie in der Hakenliste; 0 es fehlt ein Haken oder
 * Noncached stimmt nicht (mit Namen); 2 trifft nicht zu (MQTT dieses Plugins aus, Gateway V1) oder nicht
 * feststellbar (Fassung 0, keine Wurzel, subscriptions.json nicht lesbar). Liest nur.
 */
function marstek_v2_haken_lage(array $cfg)
{
    if (empty($cfg['mqtt_enabled'])) {
        return array(2, marstek_t('TEST.V2_AUS'));
    }
    $g = marstek_mqtt_gateway_info();
    $fassung = $g === null ? 0 : (int) $g['fassung'];
    $home = (string) marstek_paths()['lbhome'];
    if ($fassung === 0 || $home === '') {
        return array(2, marstek_t('TEST.V2_UNKLAR'));
    }
    if ($fassung < 2) {
        return array(2, marstek_t('TEST.V2_V1'));
    }
    $abo = marstek_v2_abos(@json_decode((string) @file_get_contents($home . '/config/system/subscriptions.json'), true));
    if ($abo === null) {
        return array(2, marstek_t('TEST.V2_UNKLAR'));
    }
    $liste = marstek_v2_haken_soll();
    if (!$liste) {
        return array(2, marstek_t('TEST.V2_LEER'));   // leere Hakenliste: kein Urteil (Hausform wie N7)
    }
    list($ok, $fehlt, $nc_fehlt, $nc_zuviel, $da, $soll) = marstek_v2_haken_abgleich($liste, $abo);
    $txt = sprintf(marstek_t('TEST.V2_ZAHL'), $da, $soll);
    if ($fehlt) {
        $txt .= ' ' . sprintf(marstek_t('TEST.V2_FEHLT'), implode(', ', array_slice($fehlt, 0, 12))
            . (count($fehlt) > 12 ? ' …' : ''));
    }
    if ($nc_fehlt) {
        $txt .= ' ' . sprintf(marstek_t('TEST.V2_NC_FEHLT'), implode(', ', $nc_fehlt));
    }
    if ($nc_zuviel) {
        $txt .= ' ' . sprintf(marstek_t('TEST.V2_NC_ZUVIEL'), implode(', ', $nc_zuviel));
    }
    return array($ok, $txt);
}

/**
 * Das Lebenszeichen nach Regeln/07 Abschnitt 3 (Entwurf mv 2.2 a, E9): status/zaehler (Herzschlag nach dem
 * Durchgang, 0..999), status/ts (Ende des Durchgangs) und status/ok (1 = in diesem Durchgang hat jeder eingetragene
 * Speicher geantwortet; ohne Speicher 0) - jeder Durchgang, am Aenderungsfilter vorbei, nie retained
 * (marstek_mqtt_retain()). status/befehle sendet die Befehlsbruecke selbst (bb_waechter() im Minutentakt).
 * takt_zaehler und takt_ts bleiben fuer bestehende Anlagen (abgeloest, Abbau nur angekuendigt).
 */
function marstek_mqtt_publish_lebenszeichen($zaehler, $ok) {
    $cfg = marstek_config();
    if (empty($cfg['mqtt_enabled'])) {
        return;
    }
    marstek_mqtt_senden(array('status/zaehler' => (int) $zaehler, 'status/ts' => time(),
                              'status/ok' => $ok ? 1 : 0), marstek_mqtt_prefix(1));
}

/**
 * Ohne Modbus ruft der Minutentakt marstek_energy() nicht auf, und ueber MQTT kam fuer die Zaehler NIE etwas
 * (Entwurf mv 2.3 d, E8). Jetzt halbstuendlich (Aenderungsfilter mit Lebenszeichen 1800 s) energie_ok 0 und
 * energie_alter -1 - die Seite "Marstek Venus E Werte" sagt dann, was fehlt.
 */
function marstek_mqtt_publish_energy_ohne($dev = 1) {
    $cfg = marstek_config();
    if (empty($cfg['mqtt_enabled'])) {
        return;
    }
    marstek_mqtt_senden_bei_aenderung(array('energie_ok' => 0, 'energie_alter' => -1), marstek_mqtt_prefix($dev),
                                      'energie_ohne_dev' . (int) $dev);
}

/**
 * Die Abo-Datei fuer Gateway Fassung 1 (Entwurf mv 2.5; Regeln/07: das Gateway V1 liest
 * config/plugins/<ordner>/mqtt_subscriptions.cfg und abonniert daraus, ein Plugin mit einstellbarem Praefix fuehrt
 * sie selbst nach). Inhalt "<praefix>/#". Geschrieben nur, wenn sie abweicht (Minutentakt, Speichern im Reiter
 * MQTT), mit Protokollzeile. Rueckgabe true, wenn sie danach stimmt.
 * Offen (Entwurf mv E16): unter V1 nimmt dieses Abo auch <praefix>/befehl/... und die Quittungen mit; seit 1.1.26
 * (Sollwert ueber MQTT) sind das neben den seltenen Tasten Auto/AI auch der Sollwert und seine Quittung alle 30 s.
 */
function marstek_mqtt_abo_datei_pflegen()
{
    $p = marstek_paths();
    if ($p['lbhome'] === '' || !is_dir(dirname($p['config']))) {
        return false;
    }
    $f = dirname($p['config']) . '/mqtt_subscriptions.cfg';
    $soll = marstek_mqtt_prefix(1) . "/#\n";
    if (is_file($f) && (string) @file_get_contents($f) === $soll) {
        return true;
    }
    if (!marstek_write_atomic($f, $soll, 0644)) {
        marstek_log_if_changed('abo_datei', 'MQTT: die Abo-Datei ' . $f . ' liess sich nicht schreiben.', 'fehler');
        return false;
    }
    marstek_log('MQTT: Abo-Datei fuer das Gateway (Fassung 1) geschrieben: ' . trim($soll));
    return true;
}

/* ---------------- Befehlsbruecke (gemeinsames Modul, bin/befehlsbruecke.php) ---------------- */

/** Der bin-Ordner mit der Befehlsbruecke: installiert <wurzel>/bin/plugins/<ordner>, im ausgepackten Archiv (und
 *  in den Pruefstandskopien) bin/ neben webfrontend/. '' = nicht vorhanden. */
function marstek_bin_dir()
{
    $p = marstek_paths();
    if ($p['lbhome'] !== '') {
        $d = $p['lbhome'] . '/bin/plugins/' . $p['plugin'];
        if (is_file($d . '/befehlsbruecke.php')) {
            return $d;
        }
    }
    $d = dirname(dirname(__DIR__)) . '/bin';
    return is_file($d . '/befehlsbruecke.php') ? $d : '';
}

/** Die Befehlsbruecke als Bibliothek laden (BB_NUR_LADEN) und die Zuordnung der Linie holen und pruefen.
 *  Rueckgabe array(Tabelle oder null, Fehlertext). */
function marstek_befehle_tabelle()
{
    $bin = marstek_bin_dir();
    if ($bin === '') {
        return array(null, 'bin/befehlsbruecke.php fehlt');
    }
    if (!function_exists('bb_zuordnung_laden')) {
        if (!defined('BB_NUR_LADEN')) {
            define('BB_NUR_LADEN', true);
        }
        require_once $bin . '/befehlsbruecke.php';
    }
    list($z, $fehler) = bb_zuordnung_laden($bin . '/befehle_zuordnung.php');
    if ($z === null) {
        return array(null, $fehler);
    }
    list($fehl) = bb_zuordnung_pruefen($z);
    if ($fehl) {
        return array(null, $fehl[0]);
    }
    return array($z, '');
}

/**
 * Die Befehlsbruecke beim Speichern des Hakens sofort starten bzw. anhalten (befehlsbruecke.sh start|stop). Der
 * Waechter im Minutentakt startet hoechstens alle 600 s neu (Neustart-Bremse der Stammfassung) - ohne den Direktstart
 * liefe die Bruecke nach dem Einschalten bis zu zehn Minuten nicht (Bauart Abfuhrkalender 1.4.26, awm_bruecke_starten()).
 * Rueckgabe array(rc, Ausgabe); rc 0 = erledigt.
 */
function marstek_bruecke_schalten($an)
{
    list($z, $fehler) = marstek_befehle_tabelle();
    if ($z === null) {
        return array(1, $fehler);
    }
    $p = bb_pfade();
    if (!$p) {
        return array(1, 'keine LoxBerry-Installation erkannt');
    }
    return bb_sh($p, $an ? 'start' : 'stop');
}

/** Die Befehlsliste aus bb_liste() (EINE Quelle fuer Reiter, Vorlage und Musterprojekt), dazu je Befehl der
 *  Sperrvermerk der Linie ('gesperrt', 'vermerk'). Rueckgabe array(Liste oder null, Fehlertext). */
function marstek_befehle_liste()
{
    list($z, $fehler) = marstek_befehle_tabelle();
    if ($z === null) {
        return array(null, $fehler);
    }
    $l = bb_liste($z, bb_einstellungen($z));
    foreach ($l['befehle'] as $i => $b) {
        $x = $z['befehle'][$b['name']];
        $l['befehle'][$i]['gesperrt'] = !empty($x['gesperrt']);
        $l['befehle'][$i]['vermerk'] = isset($x['vermerk']) ? (string) $x['vermerk'] : '';
    }
    return array($l, '');
}

/** Die Vorlage der MQTT-Befehle (eigener Ausgang "Marstek MQTT-Befehle" an den UDP-Eingang des Gateways,
 *  bb_vorlage()). Gesperrte Befehle stehen nicht darin; seit 1.1.26 ist der Sollwert frei und steht darin.
 *  Rueckgabe array(name, inhalt) oder null. */
function marstek_vorlage_befehle()
{
    list($l) = marstek_befehle_liste();
    if ($l === null) {
        return null;
    }
    $l['befehle'] = array_values(array_filter($l['befehle'], function ($b) { return empty($b['gesperrt']); }));
    $port = marstek_mqtt_udpport();
    return array('VQ_marstek_mqtt.xml', bb_vorlage($l, marstek_host(), $port > 0 ? $port : 11884));
}

/** Zustand der Befehlsbruecke fuer Reiter MQTT und Reiter Test (Entwurf gemeinsam 2.11).
 *  Rueckgabe array(true = laeuft | false = sollte laufen und steht oder defekt | null = aus, Text). */
function marstek_bruecke_zustand()
{
    list($z, $fehler) = marstek_befehle_tabelle();
    if ($z === null) {
        return array(false, sprintf(marstek_t(marstek_bin_dir() === '' ? 'BEFEHL.Z_FEHLT' : 'BEFEHL.Z_DEFEKT'), $fehler));
    }
    list($soll, $grund) = bb_soll_ermitteln();
    if ($soll === 1) {
        return array(null, marstek_t('BEFEHL.Z_AUS'));
    }
    if ($soll !== 0) {
        return array(false, sprintf(marstek_t('BEFEHL.Z_DEFEKT'), $grund));
    }
    $zu = bb_zustand_lesen();
    $alter = (is_array($zu) && isset($zu['ts'])) ? time() - (int) $zu['ts'] : -1;
    if (!bb_dienste() || $alter < 0 || $alter > BB_WACHE_GRENZE || empty($zu['abo'])) {
        $warum = (is_array($zu) && !empty($zu['fehler'])) ? ' (' . $zu['fehler'] . ')' : '';
        return array(false, sprintf(marstek_t('BEFEHL.Z_STEHT'), $warum));
    }
    $zl = (isset($zu['zaehler']) && is_array($zu['zaehler'])) ? $zu['zaehler'] : array();
    $letzter = '';
    if (isset($zu['letzter']) && is_array($zu['letzter']) && isset($zu['letzter']['name'])) {
        $letzter = sprintf(marstek_t('BEFEHL.Z_LETZTER'), (string) $zu['letzter']['name'],
            (string) (isset($zu['letzter']['ergebnis']) ? $zu['letzter']['ergebnis'] : ''),
            max(0, time() - (int) (isset($zu['letzter']['zeit']) ? $zu['letzter']['zeit'] : time())));
    }
    return array(true, sprintf(marstek_t('BEFEHL.Z_LAEUFT'), date('d.m.Y H:i', (int) (isset($zu['start']) ? $zu['start'] : 0)),
        (int) (isset($zl['angenommen']) ? $zl['angenommen'] : 0), (int) (isset($zl['abgelehnt']) ? $zl['abgelehnt'] : 0),
        $letzter));
}

/**
 * Einen schaltenden Befehl ausfuehren - der Befehlsteil des Endpunkts marstek.php (bis 1.1.24 dort Z. 239-379,
 * Nachtrag 19.10.2026), herausgezogen OHNE die Wirkung des HTTP-Wegs zu aendern: dieselbe Reihenfolge der
 * Pruefungen (p/mode, t, von, Verteilen, Schreiber-Wache, Befehlsbremse), dieselben Antwortzeilen, HTTP-Codes und
 * Protokollzeilen. Der Endpunkt prueft vorher Geraet und Token und gibt das Ergebnis aus; die Befehlsbruecke ruft
 * dieselbe Funktion mit Quelle 'mqtt' (bin/befehle_zuordnung.php, von=mqtt, Entwurf mv E3/E4).
 *
 * $art 'p' (Passiv-Sollwert) oder 'mode' (Regie zurueck).
 * $par 'p', 't', 'mode' (Zeichenkette wie mv_par() oder null), 'dev' (Zahl), 'alle' (dev=alle), 'trocken' (dry=1),
 *      'von_da' (von= gesetzt), 'von' (Rohwert).
 * Rueckgabe array('http' => Code, 'zeile' => Antwortzeile, 'grund' => Protokollschluessel der Abweisung ('' bei
 * 200), 'logs' => Liste array(schluessel, text) fuer marstek_anruf_log() nach der Antwort, 'ok' => 0|1).
 */
function marstek_befehl_ausfuehren($art, array $par, $quelle = 'http')
{
    $raus = function ($http, $zeile, $grund, array $logs = array()) {
        return array('http' => (int) $http, 'zeile' => $zeile, 'grund' => $grund, 'logs' => $logs,
                     'ok' => ((int) $http === 200 && strpos($zeile, ';OK=1') !== false) ? 1 : 0);
    };
    $dev = isset($par['dev']) ? max(1, (int) $par['dev']) : 1;
    $alle = !empty($par['alle']);
    $trocken = !empty($par['trocken']);
    /* Schreiber-Wache: &von= lesen. Fehlt es: '' (ohne Kennung). Eine Kennung, die nicht ins Muster passt, wird
     * abgewiesen - geprueft wird der Wert, wie er kam, ohne trim() (Marstek-v1). Rueckgabe '' oder die Zeile. */
    $von = '';
    $von_pruefen = function ($satz) use ($par, &$von) {
        if (empty($par['von_da'])) {
            return '';
        }
        $v = (isset($par['von']) && is_string($par['von'])) ? $par['von'] : null;
        if ($v === null || !marstek_wache_kennung_gueltig($v)) {
            return $satz . ";OK=0;ERR=VON\n";
        }
        $von = $v;
        return '';
    };
    /* Schreiber-Wache (Energie-1 C1, Entscheidung Nr. 25): merken und melden, und nur mit "Sperren" einen fremden
     * Sollwert abweisen, bevor etwas gesendet wird. Rueckgabe array(Zusatz der Antwortzeile, Abweisungszeile|''). */
    $wache = function (array $devs, $wart, $satz, $devtext, $kennung) {
        $w = marstek_wache_einstellungen(marstek_config(false));
        $ip = marstek_wache_absender();
        list($aktiv, $erlaubt, $fehler) = marstek_wache_sperre_urteil($w, $kennung, $ip);
        if ($fehler !== '') {
            marstek_log_if_changed('wache_liste', 'Fremde Schreiber abweisen ist eingeschaltet, aber die Liste der '
                . 'erlaubten Schreiber ist leer oder unbrauchbar - die Sperre wirkt NICHT, bis die Liste im Reiter '
                . 'Einstellungen berichtigt ist.', 'liste');
        } elseif ($w['wache_sperren_ein'] === 1 && is_file(marstek_tmpdir() . '/last_wache_liste.txt')) {
            marstek_log_if_changed('wache_liste', 'Die Liste der erlaubten Schreiber ist brauchbar, die Sperre wirkt.', 'ok');
        }
        $abweisen = $aktiv && !$erlaubt && $wart === 'p';
        $zusatz = '';
        if ($w['wache_ein'] === 1 && $devs) {
            $m = marstek_wache_merken($devs, $kennung, $ip, $wart, $abweisen, $w);
            if ($m['anzahl'] > 1) {
                $zusatz .= ';SCHREIBER=' . (int) $m['anzahl'];
            }
            if (!$m['merker']) {
                $zusatz .= ';WACHE=MERKER';
            }
        } elseif ($w['wache_ein'] !== 1) {
            foreach ($devs as $dev) { marstek_wache_lb_runde(marstek_wache_runde_datei($dev), false, array(), time()); }
        }
        return array($zusatz, $abweisen ? $satz . ';OK=0;GRUND=FREMDSCHREIBER;DEV=' . $devtext . "\n" : '');
    };

    if ($art === 'p') {
        $p = isset($par['p']) && is_string($par['p']) ? $par['p'] : null;
        // Was nicht ins Muster passt, wird gemeldet - nicht zurechtgebogen.
        if ($p === null || !preg_match('/^-?\d{1,6}$/', $p)) {
            return $raus(400, "SET;OK=0;ERR=P\n", 'abweisung');
        }
        $t = isset($par['t']) && is_string($par['t']) ? $par['t'] : null;
        if ($t !== null && !preg_match('/^\d{1,5}$/', $t)) {
            return $raus(400, "SET;OK=0;ERR=T\n", 'abweisung');
        }
        if ($t === null) {
            $t = '240';
        }
        $vz = $von_pruefen('SET');
        if ($vz !== '') {
            return $raus(400, $vz, 'abweisung');
        }
        /* Gruppe 22 (1.1.27, V2/E-E4, N8): im Urlaub keine Ladesollwerte der aWATTar-Kopplung (von=awattar) -
         * sie ist reines Netzladen in billigen Stunden. Abgelehnt mit HTTP 200 wie die uebrigen Sperren und nie
         * nachgeholt. Loxone selbst erfaehrt die Lage ueber <praefix>/urlaub (Netz- und Ueberschussladen eines
         * Loxone-Sollwerts kann das Plugin nicht unterscheiden). */
        if ((int) $p > 0 && $von === 'awattar' && marstek_urlaub_lage() === 'urlaub') {
            return $raus(200, 'SET;OK=0;ERR=URLAUB_NETZ;DEV=' . ($alle ? 'alle' : $dev) . "\n", '', $trocken ? array()
                : array(array('urlaub_netz', 'p=' . $p . ' von=awattar abgelehnt - Urlaubsregel (kein Netzladen der aWATTar-Kopplung)')));
        }
        /* 1.1.39 (E1, ab Werk aus): erwartet die PV-Prognose (haus/pv) fuer den kommenden Tag mindestens die Schwelle,
         * nimmt das Plugin keine Ladesollwerte der aWATTar-Kopplung an - abgelehnt wie bei der Urlaubsregel (HTTP 200,
         * nie nachgeholt). Schweigt die Quelle oder fehlt eine gueltige Prognose, gilt das bisherige Verhalten. */
        if ((int) $p > 0 && $von === 'awattar') {
            $mv_pv = marstek_pv_lage();
            if ($mv_pv['lage'] === 'genug') {
                return $raus(200, 'SET;OK=0;ERR=PV_PROGNOSE;DEV=' . ($alle ? 'alle' : $dev) . "\n", '', $trocken ? array()
                    : array(array('pv_netz', 'p=' . $p . ' von=awattar abgelehnt - PV-Prognose ' . $mv_pv['wert'] . '='
                    . $mv_pv['kwh'] . ' kWh, Schwelle ' . $mv_pv['schwelle'] . ' kWh (kein Netzladen der aWATTar-Kopplung)')));
            }
        }
        $wz = '';
        if ($alle) {
            $cfg_v = marstek_config(false);
            if (empty($cfg_v['verteilen_ein'])) {
                return $raus(400, "SET;OK=0;ERR=VERTEILEN_AUS\n", 'abweisung');
            }
            if (!$trocken) {
                list($wz, $ab) = $wache(array_keys(marstek_devices()), 'p', 'SET', 'alle', $von);
                if ($ab !== '') {
                    return $raus(409, $ab, 'fremdschreiber');
                }
            }
            list($ok, $angenommen, $gesamt, $zeilen) = marstek_set_passive_alle($p, $t, $trocken);
            $txt = '';
            $begr = 0;
            $gebremst = 0;
            $merker = 0;
            foreach ($zeilen as $z) {
                $txt .= ';P' . $z['n'] . '=' . $z['p'] . ';OK' . $z['n'] . '=' . $z['ok'];
                if (!empty($z['begrenzt'])) { $begr = 1; }
                // a1: das Urteil der Befehlsbremse je Geraet.
                $bz = isset($z['bremse']) ? (string) $z['bremse'] : '';
                if ($bz === 'UNVERAENDERT') {
                    $txt .= ';UNVERAENDERT' . $z['n'] . '=1';
                } elseif ($bz === 'WARTEN') {
                    $txt .= ';WARTEN_S' . $z['n'] . '=' . (int) $z['warten_s'];
                    $gebremst++;
                } elseif ($bz !== '') {
                    $txt .= ';BREMSE_MERKER' . $z['n'] . '=1';
                    $merker++;
                }
            }
            $zeile = 'SET;OK=' . $ok . ';N=' . $angenommen . ';GES=' . $gesamt . ';DEV=alle'
                . ($begr ? ';BEGRENZT=1' : '') . ($trocken ? ';DRY=1' : '') . $txt . $wz . "\n";
            // Alle Geraete gebremst: 429; alle ohne Merker: 503 (faellt geschlossen aus).
            if ($gesamt > 0 && $merker === $gesamt) {
                return $raus(503, $zeile, 'bremse');
            }
            if ($gesamt > 0 && $gebremst + $merker === $gesamt) {
                return $raus(429, $zeile, 'bremse');
            }
            $logs = array();
            if (!$trocken) {
                $logs[] = array('sollwert_alle', 'p=' . $p . ' t=' . $t . ' -> ' . trim($zeile));
                if ($begr) {
                    $logs[] = array('begrenzt_alle', 'p=' . $p . ' t=' . $t . ' lag ausserhalb der Grenzen und wurde begrenzt');
                }
            }
            return $raus(200, $zeile, '', $logs);
        }
        if ($trocken) {
            list($ok, $pp, $tt, $hinweis, $begr) = marstek_set_passive($p, $t, $dev, true);
        } else {
            // Energie-1 C1: die Schreiber-Wache vor der Bremse - auch ein Sollwert, den die Bremse als
            // unveraendert beantwortet, kommt von einem Schreiber.
            list($wz, $ab) = $wache(array($dev), 'p', 'SET', (string) $dev, $von);
            if ($ab !== '') {
                return $raus(409, $ab, 'fremdschreiber');
            }
            // a1 / X-7: durch die Befehlsbremse.
            $gb = marstek_gebremst($dev, 'p', (int) $p, (int) $t, function () use ($p, $t, $dev) {
                return marstek_set_passive($p, $t, $dev, false);
            });
            if ($gb['bremse'] === 'MERKER' || $gb['bremse'] === 'BELEGT') {
                return $raus(503, 'SET;OK=0;ERR=BREMSE_' . $gb['bremse'] . ';DEV=' . $dev . "\n", 'bremse');
            }
            if ($gb['bremse'] === 'WARTEN') {
                return $raus(429, 'SET;OK=0;ERR=BREMSE;WARTEN_S=' . (int) $gb['warten_s'] . ';DEV=' . $dev . "\n", 'bremse');
            }
            if ($gb['bremse'] === 'UNVERAENDERT') {
                return $raus(200, 'SET;OK=1;P=' . (int) $gb['gemerkt']['p_ist'] . ';T=' . (int) $gb['gemerkt']['t']
                    . ';DEV=' . $dev . ';UNVERAENDERT=1' . $wz . "\n", '');
            }
            list($ok, $pp, $tt, $hinweis, $begr) = $gb['erg'];
        }
        $zeile = 'SET;OK=' . $ok . ';P=' . $pp . ';T=' . $tt . ';DEV=' . $dev
            . ($begr ? ';BEGRENZT=1' : '')
            . ($hinweis !== '' ? ';HINWEIS=' . $hinweis : '') . $wz . "\n";
        $logs = array();
        // Der Trockenlauf schreibt nichts (O5).
        if (!$trocken) {
            $logs[] = array('sollwert_dev' . $dev, 'p=' . $p . ' t=' . $t . ' -> ' . trim($zeile));
            if ($begr) {
                $logs[] = array('begrenzt_dev' . $dev, 'p=' . $p . ' t=' . $t
                    . ' lag ausserhalb der Grenzen (t 30..3600 s, p bis zur Leistungsgrenze) - begrenzt auf P='
                    . $pp . ' T=' . $tt);
            }
        }
        return $raus(200, $zeile, '', $logs);
    }

    /* ---------- Modus zurueckgeben ---------- */
    $m = isset($par['mode']) && is_string($par['mode']) ? $par['mode'] : null;
    if ($m === null) {
        return $raus(400, "MODE;OK=0;ERR=MODE\n", 'abweisung');
    }
    $mk = strtolower($m);
    $vz = $von_pruefen('MODE');
    if ($vz !== '') {
        return $raus(400, $vz, 'abweisung');
    }
    $wz = '';
    if ($trocken || !in_array($mk, array('auto', 'ai'), true)) {
        list($ok, $mm, $hinweis) = marstek_set_mode($m, $dev, $trocken);
    } else {
        // Energie-1 C1: gemerkt, nie abgewiesen (eine Rueckgabe ist kein zweiter Regler).
        list($wz) = $wache(array($dev), 'mode', 'MODE', (string) $dev, $von);
        // a1 / X-7: auch der Moduswechsel durch die Befehlsbremse.
        $gb = marstek_gebremst($dev, 'mode', $mk, 0, function () use ($m, $dev) {
            return marstek_set_mode($m, $dev, false);
        });
        if ($gb['bremse'] === 'MERKER' || $gb['bremse'] === 'BELEGT') {
            return $raus(503, 'MODE;OK=0;ERR=BREMSE_' . $gb['bremse'] . ';DEV=' . $dev . "\n", 'bremse');
        }
        if ($gb['bremse'] === 'WARTEN') {
            return $raus(429, 'MODE;OK=0;ERR=BREMSE;WARTEN_S=' . (int) $gb['warten_s'] . ';DEV=' . $dev . "\n", 'bremse');
        }
        if ($gb['bremse'] === 'UNVERAENDERT') {
            return $raus(200, 'MODE;OK=1;M=' . ($mk === 'ai' ? 'AI' : 'Auto') . ';DEV=' . $dev . ';UNVERAENDERT=1' . $wz . "\n", '');
        }
        list($ok, $mm, $hinweis) = $gb['erg'];
    }
    if ($hinweis === 'MODE') {
        return $raus(400, "MODE;OK=0;ERR=MODE\n", 'abweisung');
    }
    $zeile = 'MODE;OK=' . $ok . ';M=' . $mm . ';DEV=' . $dev
        . ($hinweis !== '' ? ';HINWEIS=' . $hinweis : '') . $wz . "\n";
    return $raus(200, $zeile, '', $trocken ? array() : array(array('modus_dev' . $dev, trim($zeile))));
}

/**
 * Das Ergebnis von marstek_befehl_ausfuehren() fuer die Quittung der Befehlsbruecke: array(bool ok, string grund).
 * "angenommen" bei OK=1 (auch UNVERAENDERT=1 und BEGRENZT=1); sonst der Grund aus der Antwortzeile (ERR, GRUND,
 * HINWEIS - z. B. BREMSE, STEUERUNG_AUS, FREMDSCHREIBER, TEMP_MAX) oder "Speicher antwortet nicht" (Entwurf mv 3.2).
 */
function marstek_befehl_quittung(array $e)
{
    if (!empty($e['ok'])) {
        return array(true, '');
    }
    $z = trim((string) (isset($e['zeile']) ? $e['zeile'] : ''));
    foreach (array('ERR', 'GRUND', 'HINWEIS') as $k) {
        if (preg_match('/;' . $k . '=([A-Za-z0-9_]+)/', $z, $m)) {
            $g = $m[1];
            if ($g === 'BREMSE' && preg_match('/;WARTEN_S=(\d+)/', $z, $w)) {
                $g .= ' (warten ' . $w[1] . ' s)';
            }
            return array(false, $g);
        }
    }
    if (strpos($z, 'SET;') === 0 && marstek_takt_laeuft()) {
        return array(false, 'Speicher antwortet nicht, wird bis ' . MARSTEK_SET_NACHHOLEN_S . ' s nachgeholt');
    }
    return array(false, 'Speicher antwortet nicht');
}

/** Alle Vorlagen, die zu dieser Anlage gehoeren. Rueckgabe: array(name => inhalt). */
function marstek_vorlagen_alle() {
    $out = array();
    $devs = marstek_devices();
    $nummern = $devs ? array_keys($devs) : array(1);
    foreach ($nummern as $n) {
        foreach (array('status', 'energy') as $satz) {
            list($name, $inhalt) = marstek_vorlage($satz, $n);
            $out[$name] = $inhalt;
        }
        list($name, $inhalt) = marstek_vo_vorlage($n);
        $out[$name] = $inhalt;
    }
    list($name, $inhalt) = marstek_vorlage('ranks', 1);
    $out[$name] = $inhalt;
    if (count($nummern) > 1) {
        list($name, $inhalt) = marstek_vorlage('summe', 1);
        $out[$name] = $inhalt;
    }
    // Gruppe 1 (1.1.25): die Vorlage der Tasten ueber MQTT (Virtueller Ausgang an den UDP-Eingang des Gateways).
    // Fuer die WERTE ueber das Gateway gibt es keine Vorlage (Hausherr 19.10.2026, Regeln/07 R2_078).
    $vq = marstek_vorlage_befehle();
    if ($vq !== null) {
        $out[$vq[0]] = $vq[1];
    }
    return $out;
}

/**
 * Alle Vorlagen in EINEM Archiv. Rueckgabe: array(name, inhalt) oder null,
 * wenn ZipArchive fehlt.
 *
 * Bei vier Speichern sind es sonst dreizehn Klicks. ZipArchive steht NICHT in
 * dpkg/apt und ist damit nicht zugesichert - deshalb die Wache; die
 * Einzelknoepfe bleiben daneben stehen.
 */
function marstek_vorlagen_paket() {
    if (!class_exists('ZipArchive')) {
        return null;
    }
    $tmp = marstek_tmpdir() . '/vorlagen_' . getmypid() . '.zip';
    @unlink($tmp);
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::CREATE) !== true) {
        return null;
    }
    foreach (marstek_vorlagen_alle() as $name => $inhalt) {
        $zip->addFromString($name, $inhalt);
    }
    $zip->addFromString('LIESMICH.txt',
        "Loxone-Vorlagen des LoxBerry-Plugins Marstek Venus E\r\n"
      . 'Erzeugt am ' . date('d.m.Y H:i') . "\r\n\r\n"
      . "ACHTUNG: die Dateien VQ_marstek_steuern* enthalten das Aktionstoken im Klartext.\r\n"
      . "VQ_marstek_mqtt.xml ist die Vorlage des Sollwerts und der Tasten ueber MQTT (ohne Token). Die Werte ueber das\r\n"
      . "MQTT-Gateway haben keine Vorlage (Namenstabelle im Reiter Einbindung in Loxone).\r\n"
      . "Sie gehoeren nicht weitergegeben und nicht in eine Wolke.\r\n\r\n"
      . "Loxone Config legt beim Import NEU AN und ueberschreibt nichts.\r\n"
      . "Zweimal eingelesen ergibt doppelte Bausteine.\r\n\r\n"
      . "Die Adresse im Kopf jeder Datei ist ein VORSCHLAG - bitte pruefen,\r\n"
      . "ob der Miniserver den LoxBerry unter diesem Namen erreicht.\r\n");
    $zip->close();
    $inhalt = (string) @file_get_contents($tmp);
    @unlink($tmp);
    return array('marstek_vorlagen_' . date('Ymd') . '.zip', $inhalt);
}
/* ================= Neu im Durchgang 30.09.2026 =========================== */

/**
 * Bedeutung eines Feldes in der Sprache der Oberflaeche (O8).
 * Die Feldtabelle behaelt ihren deutschen Text - er ist die Quelle fuer den
 * Selbsttest (MinVal traegt jeden Fehlwert) und fuer die Vorlagen; die
 * Oberflaeche nimmt FELD.<SATZ>_<NAME> aus der Sprachdatei, wenn es ihn gibt.
 */
function marstek_feldtext($satz, $name)
{
    $schl = 'FELD.' . strtoupper((string) $satz) . '_' . strtoupper((string) $name);
    $t = marstek_t($schl);
    if ($t !== $schl) {
        return $t;
    }
    $f = marstek_felder($satz);
    return isset($f[$name]['text']) ? (string) $f[$name]['text'] : '';
}

/**
 * Welle Bild 16 (1.1.23, Entwurf Welle 16 mv E9; Sprachregel 13.10.2026): Kommentar eines Vorlagenbefehls in der
 * Sprache der Oberflaeche aus [FELD_KURZ] <SATZ>_<NAME>; ohne Eintrag die deutsche Kurzform der Feldtabelle. Der
 * Titel bleibt fest deutsch ('Marstek ' . kurz) - Loxone Config ordnet ueber die Befehlserkennung zu, und ein
 * englischer Titel bekaeme beim naechsten Import einen zweiten Eingang. Die Behaeltertitel ("Marstek Energy ...",
 * "Marstek Ranks") bleiben ebenfalls (O4: Musterprojekt, Bild und Reiter heissen so).
 */
function marstek_feld_kurz($satz, $name)
{
    $schl = 'FELD_KURZ.' . strtoupper((string) $satz) . '_' . strtoupper((string) $name);
    $t = marstek_t($schl);
    if ($t !== $schl) {
        return $t;
    }
    $f = marstek_felder($satz);
    return isset($f[$name]['kurz']) ? (string) $f[$name]['kurz'] : '';
}

/**
 * Die Baustein-Listen des Reiters "Einbindung in Loxone" - Welle Bild 16 (1.1.23, Hausherr 11.10.2026:
 * Vollausstattung, ein absoluter Laie soll das Maximum leicht uebernehmen koennen; Entwurf Welle 16 mv, E1-E17 wie
 * empfohlen, 17.10.2026). DREI Seiten wie im LoxBerry-Plugins Musterprojekt (Musterprojekt/baustein_listen.txt,
 * Abschnitte "Marstek Venus E" 35, "Marstek Venus E Steuerung" 36, "Marstek Venus E Werte" 30 Zeilen); bis 1.1.22
 * stand in index.php EINE Liste mit 44 Zeilen ($mv_bausteine). Berichtigt gegen sie: der Rang in Ladestunden
 * vergleicht richtig herum (E3), die Regelung rechnet mit der eigenen Batterieleistung (E2), Formeln gross (E7),
 * Ausfall und Soll-Ist ueber zwei ODER an eine Benachrichtigung (E6), Typen wie in Config (E8).
 *
 * Jede Zeile ist EIN Sprachschluessel LOX.Z<Seite>_<Nr> "Typ | Name | Parameter | Eingaenge" (deutsch wortgleich
 * mit der Liste; Bausteinnamen auch englisch deutsch). Keine Leitung geht ueber eine Seitengrenze; Befehle, die auf
 * zwei Seiten stehen, sind dort weitere Instanzen. mv_bausteinliste_pruefen() (Reiter Test) misst die Verweise.
 *
 * Rueckgabe: Liste von array('seite', 'bild', 'zeilen' => array(array(Nr, Typ, Name, Parameter, Eingaenge), ...),
 * 'schritte', 'hinweise'). Die Zellen und Schritte sind Klartext (index.php maskiert), die Hinweise freigegebenes
 * HTML aus der Sprachdatei.
 */
function marstek_bausteinliste()
{
    // Seitenname (= Config-Seite im Musterprojekt, deshalb fest), Bild, Zahl der Zeilen, Schritte, Hinweise
    $seiten = array(
        // Gruppe 1 (1.1.25): Steuerung 36 -> 62 und Werte 30 -> 37 Zeilen (Musterprojekt 18.10.2026).
        1 => array('Marstek Venus E', 'einbindung_loxone.png', 35, 6, 8),
        // Gruppe 22 (1.1.27, Entwurf 9/E-E6): Steuerung 62 -> 65 Zeilen (#63 marstek_urlaub, #64 Formel, #65 UND; Nachzug 25.10.).
        2 => array('Marstek Venus E Steuerung', 'einbindung_loxone_steuerung.png', 65, 7, 12),
        3 => array('Marstek Venus E Werte', 'einbindung_loxone_werte.png', 37, 6, 5),
    );
    $aus = array();
    foreach ($seiten as $s => $d) {
        $zeilen = array();
        for ($i = 1; $i <= $d[2]; $i++) {
            $c = explode(' | ', marstek_t('LOX.Z' . $s . '_' . sprintf('%02d', $i)), 4);
            $zeilen[] = array_merge(array($i), array_pad($c, 4, ''));
        }
        $schritte = array();
        for ($i = 1; $i <= $d[3]; $i++) {
            $schritte[] = marstek_t('LOX.SEITE' . $s . '_SCHRITT' . $i);
        }
        $hinweise = array();
        for ($i = 1; $i <= $d[4]; $i++) {
            $hinweise[] = marstek_t('LOX.SEITE' . $s . '_H' . $i);
        }
        $aus[] = array('seite' => $d[0], 'bild' => $d[1], 'zeilen' => $zeilen,
                       'schritte' => $schritte, 'hinweise' => $hinweise);
    }
    return $aus;
}

/**
 * C5 (Entscheidung 4): OK=0 am Endpunkt, sobald ALTER groesser ist als das
 * Dreifache des Abfragetakts (marstek_satz_takt()). ALTER bleibt daneben
 * unveraendert. Bis 1.1.17 lieferte ?summe bei stehendem Takt fuer immer
 * OK=1 mit eingefrorenem Ladezustand (gemessen: ALTER=1000, OK=1).
 */
function marstek_ok_nach_alter($satz, array $werte)
{
    if (!in_array($satz, array('status', 'energy', 'summe'), true) || empty($werte['ok'])) {
        return $werte;
    }
    if ($satz === 'summe') {
        $alter = isset($werte['alter']) ? (int) $werte['alter'] : -1;
    } else {
        $m = isset($werte['mess']) ? (int) $werte['mess'] : 0;
        $alter = $m > 0 ? time() - $m : -1;
    }
    if ($alter < 0 || $alter > 3 * marstek_satz_takt($satz)) {
        $werte['ok'] = 0;
    }
    return $werte;
}

/**
 * Leistungsgrenzen eines erkannten Modells (C11): array(laden, entladen) oder
 * null, wenn keines erkannt ist. Die Zahlen sind die der eigenen Oberflaeche
 * (EINST.GRENZEN_ERKLAERUNG): Venus E Mini 1500/800 W, sonst 2500/2500 W.
 * Erkannt wird der Mini am Wort "mini" im Modellnamen, den Marstek.GetDevice
 * liefert - wie ein Mini sich wirklich meldet, ist an keinem Geraet gemessen.
 */
function marstek_modell_grenzen($modell)
{
    $m = strtolower(trim((string) $modell));
    if ($m === '') {
        return null;
    }
    if (strpos($m, 'mini') !== false) {
        return array(1500, 800);
    }
    return array(2500, 2500);
}

/**
 * b1 (Verbesserungsbau 30.09.2026): die Modelle der Auswahl im Geraeteformular
 * mit ihren Leistungsgrenzen (laden, entladen). "anderes" hat keine Vorgabe:
 * die Grenzen bleiben, wie sie eingetragen sind, und es gibt keine Warnung.
 * Bis 1.1.18 wurde das Modell nur am Wort "mini" im Modellnamen erkannt und
 * nirgends gezeigt.
 */
function marstek_modelle()
{
    return array('venus_e' => array(2500, 2500), 'venus_e_mini' => array(1500, 800), 'anderes' => null);
}

/** b1: der Schluessel der Auswahl zu einem gemeldeten Modellnamen - die
 *  Erkennung wie bis 1.1.18 (marstek_modell_grenzen()). '' = nicht erkannt. */
function marstek_modell_erkennen($name)
{
    $m = strtolower(trim((string) $name));
    if ($m === '') {
        return '';
    }
    return strpos($m, 'mini') !== false ? 'venus_e_mini' : 'venus_e';
}

/** Das zuletzt von Geraet $n gemeldete Modell (Zwischenspeicher) oder ''. */
function marstek_modell_von($n)
{
    $f = marstek_tmpdir() . '/devinfo_dev' . (int) $n . '.json';
    $c = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
    return (is_array($c) && isset($c['model']) && is_string($c['model'])) ? $c['model'] : '';
}

/**
 * Eine weggefallene Geraetenummer abmelden (C13, M4, Entscheidung 5/8).
 *
 * Bis 1.1.17 blieben die retained Themen eines ausgetragenen Speichers fuer
 * immer im Broker stehen (gemessen: marstek/4/soc 54), und seine
 * Zwischenspeicher und sein Verlauf gingen an den Speicher, der auf die
 * Nummer nachrueckte. Jetzt:
 *   - jedes heute retained gesendete Zustandsthema der Nummer bekommt EINMAL
 *     -1 retained (Zahl ohne Aussage, Entscheidung 8),
 *   - die Zwischenspeicher der Nummer werden verworfen,
 *   - Verlauf und Tagesbilanz der Nummer gehen nach <datei>.alt.
 * Rueckgabe: array(mqtt => Zahl der Themen oder -1, tmp => Dateien, alt => Dateien).
 */
function marstek_geraet_abmelden($n)
{
    $n = (int) $n;
    $aus = array('mqtt' => -1, 'tmp' => 0, 'alt' => 0);
    $cfg = marstek_config();
    if ($n >= 1 && !empty($cfg['mqtt_enabled']) && marstek_mqtt_udpport() > 0) {
        $werte = array();
        foreach (marstek_mqtt_leer_themen($n === 1) as $t) {
            if (strpos($t, 'rang_') === 0 || !marstek_mqtt_retain($t)) {
                continue;
            }
            $werte[$t] = -1;
        }
        if ($werte && marstek_mqtt_senden($werte, marstek_mqtt_prefix($n))) {
            $aus['mqtt'] = count($werte);
        }
    }
    $tmp = marstek_tmpdir();
    foreach (array('status_dev%d.json', 'energy_dev%d.json', 'energy_raw_dev%d.json', 'devinfo_dev%d.json',
                   'udpmode_dev%d', 'passive_dev%d.json', 'passive_dev%d', 'set_offen_dev%d.json',
                   'set_auftrag_dev%d', 'ausfall_dev%d.json', 'hist_ts_dev%d',
                   'mqtt_sig_energie_dev%d.txt', 'mqtt_beat_energie_dev%d', 'last_status_dev%d.txt',
                   'last_energy_dev%d.txt', 'last_set_dev%d.txt', 'last_fallback_dev%d.txt',
                   'befehlsbremse_dev%d.json', 'schreiber_dev%d.json') as $muster) {
        $f = $tmp . '/' . sprintf($muster, $n);
        if (is_file($f) && @unlink($f)) {
            $aus['tmp']++;
        }
    }
    foreach (array(marstek_ausfall_merker($n), marstek_wache_runde_datei($n), marstek_fallback_merker($n)) as $f) { meld_merker_schreiben($f, ''); }
    $dir = marstek_datadir();
    foreach (array_merge(glob($dir . '/history_dev' . $n . '_*.csv') ?: array(),
                         glob($dir . '/bilanz_dev' . $n . '.csv') ?: array()) as $f) {
        if (@rename($f, $f . '.alt')) {
            $aus['alt']++;
        }
    }
    marstek_log('Geraet ' . $n . ' ausgetragen: ' . ($aus['mqtt'] >= 0 ? $aus['mqtt'] . ' retained Themen auf -1 gesetzt, '
        : 'MQTT nicht benachrichtigt (aus oder kein Gateway), ') . $aus['tmp'] . ' Zwischenspeicher verworfen, '
        . $aus['alt'] . ' Verlaufsdateien nach .alt gelegt.');
    return $aus;
}

/** Die Signaturmerker der Aenderungssperre loeschen (M5): danach geht alles vollstaendig hinaus. */
function marstek_mqtt_merker_loeschen()
{
    $n = 0;
    foreach (array_merge(glob(marstek_tmpdir() . '/mqtt_sig_*') ?: array(),
                         glob(marstek_tmpdir() . '/mqtt_beat_*') ?: array()) as $f) {
        if (@unlink($f)) {
            $n++;
        }
    }
    return $n;
}

/**
 * Die retained Themen eines ALTEN Praefixes einmal abraeumen (M5): leere
 * Nutzlast mit retain, dreimal gesendet, mit Pause je Datagramm. Ohne
 * Nachlesen beim Broker - die Oberflaeche soll nicht auf ihn warten.
 * Rueckgabe: Zahl der Themen, -1 = kein Gateway.
 */
function marstek_mqtt_praefix_abraeumen($praefix, $runden = 3)
{
    $udpport = marstek_mqtt_udpport();
    if (!$udpport || !marstek_praefix_gueltig($praefix)) {
        return -1;
    }
    $themen = array();
    for ($g = 1; $g <= 9; $g++) {
        $pr = $g > 1 ? $praefix . '/' . $g : $praefix;
        foreach (marstek_mqtt_leer_themen($g === 1) as $t) {
            $themen[] = $pr . '/' . $t;
        }
    }
    $eno = 0;
    $etxt = '';
    $fp = @stream_socket_client('udp://127.0.0.1:' . (int) $udpport, $eno, $etxt, 2);
    if (!$fp) {
        return -1;
    }
    $kurz = 0;
    for ($r = 1; $r <= max(1, (int) $runden); $r++) {
        if ($r > 1) { usleep(200000); }
        foreach ($themen as $t) {
            // a2: mit der Laenge verglichen; eine kurze Schreibung steht im Protokoll.
            if (!marstek_ganz_schreiben($fp, 'retain ' . $t . ' ')) { $kurz++; }
            usleep(MARSTEK_MQTT_PAUSE_US);
        }
    }
    fclose($fp);
    if ($kurz > 0) {
        marstek_log('MQTT: beim Abraeumen des alten Praefixes ' . $praefix . '/ liessen sich ' . $kurz
            . ' Datagramm(e) nicht vollstaendig schreiben.');
    }
    marstek_log('MQTT: Themen-Praefix gewechselt - ' . count($themen) . ' zurueckbehaltene Themen unter '
        . $praefix . '/ mit leerer Nutzlast abgeraeumt (' . (int) $runden . ' Runden).');
    return count($themen);
}

/* O1 (PRG): die Einmalmeldung ueber die Umleitung. Bauform Docker NG 1.3.9
 * (dk_flash_schreiben/dk_flash_lesen): liegt im Datenverzeichnis, wird beim
 * Lesen entfernt und gilt zwei Minuten. */
function marstek_einmalmeldung_datei()
{
    /* 1.1.35: am Ort der Hausregel (Regeln/04, Nachtrag zur Umleitung): data/plugins/<ordner>/einmalmeldung.json.
     * Bis 1.1.34 lag sie im Verlaufsordner <ordner>.verlauf neben dem Datenordner; die Meldung lebt 120 s und
     * muss kein Update ueberstehen. Ohne LoxBerry-Wurzel (Archiv, Pruefstand ohne Wurzel) wie bisher. */
    $p = marstek_paths();
    if ((string) $p['data_alt'] === '') {
        return marstek_datadir() . '/einmalmeldung.json';
    }
    if (!is_dir($p['data_alt'])) { @mkdir($p['data_alt'], 0775, true); }
    return $p['data_alt'] . '/einmalmeldung.json';
}

function marstek_einmalmeldung_schreiben(array $d)
{
    $d['zeit'] = time();
    $j = json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    return marstek_write_atomic(marstek_einmalmeldung_datei(), $j, 0600);
}

function marstek_einmalmeldung_lesen()
{
    $f = marstek_einmalmeldung_datei();
    if (!is_file($f)) {
        return array();
    }
    $d = json_decode((string) @file_get_contents($f), true);
    @unlink($f);
    if (!is_array($d) || !isset($d['zeit']) || time() - (int) $d['zeit'] > 120) {
        return array();
    }
    return $d;
}

/** Das Ergebnis der Geraetesuche ueber die Umleitung tragen (O1). */
function marstek_suchergebnis_ablegen(array $liste)
{
    return marstek_write_json(marstek_tmpdir() . '/suche_ergebnis.json', array('ts' => time(), 'liste' => $liste));
}

function marstek_suchergebnis_lesen()
{
    $f = marstek_tmpdir() . '/suche_ergebnis.json';
    $d = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
    if (!is_array($d) || !isset($d['ts'], $d['liste']) || !is_array($d['liste']) || time() - (int) $d['ts'] > 600) {
        return null;
    }
    return $d['liste'];
}

/**
 * Eine Zeile mit dem Anrufer, gebremst (C8): hoechstens eine je Anrufer und
 * Grund und Minute; was dazwischen kam, zaehlt die naechste Zeile mit. Das
 * Token steht nie darin. Bis 1.1.17 kam weder eine Abweisung noch ein
 * Schaltbefehl mit REMOTE_ADDR ins Protokoll (gemessen: vier Aufrufe mit
 * falschem Token, HTTP 403, keine Zeile).
 */
function marstek_anruf_log($grund, $text)
{
    $ip = isset($_SERVER['REMOTE_ADDR']) ? preg_replace('/[^0-9A-Fa-f:.]/', '', (string) $_SERVER['REMOTE_ADDR']) : '';
    if ($ip === '') {
        $ip = 'ohne Adresse';
    }
    $grund = preg_replace('/[^A-Za-z0-9_]/', '', (string) $grund);
    $f = marstek_tmpdir() . '/anruf_' . md5($ip . '|' . $grund) . '.json';
    $s = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
    if (!is_array($s) || !isset($s['t'], $s['n'])) {
        $s = array('t' => 0, 'n' => 0);
    }
    if (time() - (int) $s['t'] < 60) {
        $s['n'] = (int) $s['n'] + 1;
        marstek_write_json($f, $s);
        return false;
    }
    $zus = (int) $s['n'] > 0
        ? ' (dazu ' . (int) $s['n'] . ' gleiche Aufrufe seit ' . date('H:i:s', (int) $s['t']) . ', nicht einzeln protokolliert)'
        : '';
    marstek_log('Endpunkt, Anrufer ' . $ip . ', ' . $grund . ': ' . marstek_mqtt_wert_saeubern($text) . $zus);
    marstek_write_json($f, array('t' => time(), 'n' => 0));
    return true;
}

/**
 * Pausiert der Minutentakt, weil eine Aktualisierung laeuft? (I2)
 *
 * preupgrade.sh legt die Marke als Erstes an, postinstall.sh entfernt sie. In
 * der Luecke dazwischen heilte der Takt bis 1.1.17 aus der Zweitschrift,
 * holte Sollwerte nach und schrieb blanke Vorgaben in die Zweitschrift
 * (Installer-Befunde 2, 6, 7). Die Stunde ist die Startsperre des Hauses
 * (Entscheidung 1): eine vergessene Marke haelt den Takt nicht fuer immer an.
 */
function marstek_takt_pausiert()
{
    $p = marstek_paths();
    if (empty($p['marke']) || !is_file($p['marke'])) {
        return false;
    }
    $t = (int) trim((string) @file_get_contents($p['marke']));
    if ($t <= 0) {
        $t = (int) @filemtime($p['marke']);
    }
    return marstek_marke_pausiert_bei($t, time());
}

/**
 * Sperre je Geraet um schaltende Aufrufe (C4). Rueckgabe: Handle, false
 * (Sperrdatei nicht anlegbar - dann ohne Sperre, wie bis 1.1.17) oder null
 * (nach $sek Sekunden nicht bekommen).
 */
function marstek_geraet_sperren($dev, $sek = 15)
{
    $f = marstek_tmpdir() . '/set_sperre_dev' . (int) $dev;
    $fh = @fopen($f, 'c');
    if ($fh === false) {
        return false;
    }
    $ende = microtime(true) + $sek;
    while (!flock($fh, LOCK_EX | LOCK_NB)) {
        if (microtime(true) >= $ende) {
            fclose($fh);
            return null;
        }
        usleep(50000);
    }
    return $fh;
}

function marstek_geraet_freigeben($fh)
{
    if (is_resource($fh)) {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

/* ==================== Rechenkern-Selbsttest ==========================
 *
 * Aufruf:  php bin/cron.php --selbsttest
 *
 * Jeder Fall hat eine vorher feststehende Erwartung, und jede Gruppe hat
 * einen Fall, der DURCHGEHEN muss, und einen, der ABGEWIESEN werden muss -
 * sonst misst der Lauf sein eigenes Schweigen.
 *
 * Was er ausdruecklich NICHT misst: das Geraet, den Broker, den Miniserver
 * und die Dateirechte. Dafuer ist der Reiter Test da und das, was nur am
 * Geraet zu messen ist.
 */
function marstek_selbsttest()
{
    $faelle = 0;
    $fehl = array();
    // Solange dieser Merker steht, haelt marstek_ereignis() still.
    $GLOBALS['marstek_selbsttest_laeuft'] = true;
    $pruefe = function ($name, $ist, $soll) use (&$faelle, &$fehl) {
        $faelle++;
        if ($ist !== $soll) {
            $fehl[] = sprintf('%s: erwartet %s, gemessen %s', $name,
                var_export($soll, true), var_export($ist, true));
        }
    };

    /* --- 1. Die Feldtabelle: Grenzen, Kurzform, Zahlenformat --- */
    foreach (array('status', 'energy', 'ranks', 'summe') as $satz) {
        foreach (marstek_felder($satz) as $name => $f) {
            $pruefe($satz . '.' . $name . ' min<=max', $f['min'] <= $f['max'], true);
            $pruefe($satz . '.' . $name . ' Kurzform vorhanden',
                isset($f['kurz']) && $f['kurz'] !== '', true);
            // Der Comment wird in Loxone Config zum Kachelnamen - ueber
            // vierzig Zeichen ist es ein Satz, kein Name.
            $pruefe($satz . '.' . $name . ' Kurzform hoechstens 40 Zeichen',
                strlen((string) $f['kurz']) <= 40, true);
            // NEU 06.09.2026: ohne diese Zeile koennte ein neues Feld
            // stillschweigend als "nicht retained" hinausgehen, weil
            // marstek_mqtt_retain() im Zweifel false liefert. Wer ein Feld
            // anlegt, soll sich entscheiden muessen.
            $pruefe($satz . '.' . $name . ' Retain eingeteilt',
                isset($f['retain']) && ($f['retain'] === 0 || $f['retain'] === 1), true);
            // Traegt MinVal jeden Fehlwert, den der Text nennt?
            if (preg_match_all('/(-\d+) = /', $f['text'], $m)) {
                foreach ($m[1] as $fehlwert) {
                    $pruefe($satz . '.' . $name . ' MinVal traegt ' . $fehlwert,
                        (int) $fehlwert >= (int) $f['min'], true);
                }
            }
        }
    }

    /* --- 2. Die Suchtexte an der ERZEUGTEN Antwortzeile --- */
    foreach (array('status', 'energy', 'ranks', 'summe') as $satz) {
        $zeile = marstek_zeile($satz, array(), 1);
        foreach (array_keys(marstek_felder($satz)) as $name) {
            $pruefe($satz . ': Suchtext ;' . $name . '= genau einmal',
                substr_count($zeile, ';' . $name . '='), 1);
        }
    }

    /* --- 3. Themenliste gegen den Sendecode --- */
    list($nur_liste, $nur_code) = marstek_themen_abgleich();
    $pruefe('Themen: in der Liste, aber nicht im Sendecode', $nur_liste, array());
    $pruefe('Themen: im Sendecode, aber nicht in der Liste', $nur_code, array());

    /* --- Retain: die Einteilung des Hausstandards, in beide Richtungen ---
     *
     * Regeln/07, Abschnitt 3: Zustaende retained, Messwerte mit Zeitbezug
     * nicht, das Lebenszeichen nie. Die Liste steht hier ein zweites Mal,
     * getrennt von der Feldtabelle - eine Zeile, die dort versehentlich
     * umspringt, faellt hier auf. */
    // BERICHTIGT 25.09.2026: ok, rang_ok, rang_n standen hier unter JA - die
    // Pruefung verlangte damit genau das, was Regeln/07 seit dem 18./19.09.2026
    // verbietet (Aussagen des Dienstes ueber sich selbst nie retained).
    foreach (array('soc', 'fw', 'soll', 'energie_chgt', 'energie_dist', 'energie_cyc',
                   'energie_eff') as $t) {
        $pruefe('Retain JA: ' . $t, marstek_mqtt_retain($t), true);
    }
    foreach (array('batp', 'temp', 'gridp', 'ms', 'alter', 'zaehler', 'sollalter',
                   'fbrest', 'rang_curp', 'rang_rank', 'energie_alter',
                   'ts', 'takt_zaehler', 'takt_ts', 'gibtsnicht',
                   'ok', 'energie_ok', 'energie_chgd', 'energie_disd', 'energie_chgm',
                   'energie_dism', 'rang_ok', 'rang_n', 'rang_errc') as $t) {
        $pruefe('Retain NEIN: ' . $t, marstek_mqtt_retain($t), false);
    }
    // Jeder Altwert, den die Linie abraeumt, geht heute wirklich fluechtig -
    // sonst raeumte sie ab, was sie gleich wieder zurueckbehaelt.
    foreach (marstek_mqtt_altlast_liste(true) as $t) {
        $pruefe('Altwert heute fluechtig: ' . $t, marstek_mqtt_retain($t), false);
    }
    $pruefe('Einheit %.2F -> <v.2>', marstek_einheit_muster(array('form' => '%.2F')), '<v.2>');

    /* --- Die Bezeichnung der Vorlagen ist lesbar und eindeutig ---
     *
     * Bis 1.1.6 trug sie den technischen Schluessel. Beides wird geprueft:
     * kein Grossbuchstaben-Schluessel mehr, und ueber alle vier Saetze
     * keine Doppelung - sonst stehen in Loxone Config zwei Eingaenge unter
     * demselben Namen. */
    $bez = array();
    foreach (array('status', 'energy', 'ranks', 'summe') as $satz) {
        foreach (marstek_felder($satz) as $name => $f) {
            $pruefe($satz . '.' . $name . ' Bezeichnung nicht der Schluessel',
                (bool) preg_match('/^MARSTEK_[A-Z]+_/', (string) $f['kurz']), false);
            $bez[] = $f['kurz'];
        }
    }
    $pruefe('Bezeichnungen ueber alle Saetze eindeutig',
        count(array_unique($bez)), count($bez));

    /* --- Der Merker fuer den offenen Sollwert (neu in 1.1.9) ---
     *
     * Kein Geraet noetig: gemessen wird nur, was der Merker mit sich selbst
     * tut. Jede Gruppe hat einen Fall, der durchgehen, und einen, der
     * abgewiesen werden muss.
     */
    $mv_t = 99;                       // eine Geraetenummer, die keine Anlage hat
    marstek_set_offen_loeschen($mv_t);
    $pruefe('offener Sollwert: nichts gemerkt', marstek_set_offen($mv_t), null);

    marstek_set_offen_merken(800, 240, $mv_t);
    $o = marstek_set_offen($mv_t);
    $pruefe('offener Sollwert: gemerkt', is_array($o), true);
    $pruefe('offener Sollwert: p erhalten', is_array($o) ? (int) $o['p'] : null, 800);
    $pruefe('offener Sollwert: t erhalten', is_array($o) ? (int) $o['t'] : null, 240);
    $mv_seit = is_array($o) ? (int) $o['seit'] : 0;

    // Ein zweiter Fehlschlag darf den Merker NICHT verjuengen - sonst lebt ein
    // Wunsch aus einer laengst vergangenen Lage beliebig lange weiter.
    //
    // Der Merker wird dafuer von Hand auf 100 s zurueckdatiert. Ein zweiter
    // Aufruf im selben Atemzug taugt NICHT: beide faenden dieselbe Sekunde
    // vor, und die Pruefung ginge auch mit dem Fehler durch. Genau daran ist
    // sie bei der Eichung am 06.09.2026 gescheitert.
    $mv_alt = time() - 100;
    marstek_write_json(marstek_set_offen_datei($mv_t),
        array('p' => 800, 't' => 240, 'seit' => $mv_alt, 'letzter' => $mv_alt));
    marstek_set_offen_merken(800, 240, $mv_t);
    $o2 = marstek_set_offen($mv_t);
    $pruefe('offener Sollwert: seit bleibt stehen',
        is_array($o2) ? (int) $o2['seit'] : -1, $mv_alt);
    $pruefe('offener Sollwert: letzter wird fortgeschrieben',
        is_array($o2) && (int) $o2['letzter'] > $mv_alt, true);

    // Zu alt: muss verschwinden.
    marstek_write_json(marstek_set_offen_datei($mv_t),
        array('p' => 800, 't' => 240, 'seit' => time() - MARSTEK_SET_NACHHOLEN_S - 1,
              'letzter' => time()));
    $pruefe('offener Sollwert: zu alt wird verworfen', marstek_set_offen($mv_t), null);

    // Kaputter Inhalt: fail closed, und die Datei ist danach fort.
    @file_put_contents(marstek_set_offen_datei($mv_t), 'kein json');
    $pruefe('offener Sollwert: unlesbar wird verworfen', marstek_set_offen($mv_t), null);
    $pruefe('offener Sollwert: Datei danach fort', is_file(marstek_set_offen_datei($mv_t)), false);

    // Loeschen wirkt.
    marstek_set_offen_merken(-500, 60, $mv_t);
    marstek_set_offen_loeschen($mv_t);
    $pruefe('offener Sollwert: geloescht', marstek_set_offen($mv_t), null);

    // Dass ausserhalb des Takts nichts nachgeholt wird, steht NICHT hier.
    // marstek_set_nachholen() geht ueber marstek_devices(); ohne
    // eingetragenes Geraet laeuft die Schleife nie, und die Pruefung ginge
    // mit und ohne Wache durch - sie maesse ihr eigenes Schweigen. Gemessen
    // wird das im Pruefstand (nachholen.py), wo ein Geraet eingetragen
    // werden kann.
    marstek_set_offen_loeschen($mv_t);

    /* --- 4. Der Abfragetakt: eine Quelle --- */
    foreach (array('status' => 60, 'summe' => 60, 'ranks' => 300, 'energy' => 300) as $s => $t) {
        $pruefe('Takt ' . $s, marstek_satz_takt($s), $t);
        list(, $xml) = marstek_vorlage($s, 1);
        $pruefe('Vorlage ' . $s . ' PollingTime',
            preg_match('/PollingTime="' . $t . '"/', $xml) === 1, true);
    }

    /* --- 5. Das Zahlenformat der Vorlage --- */
    $pruefe('Einheit %d  -> <v.0>', marstek_einheit_muster(array('form' => '%d')), '<v.0>');
    $pruefe('Einheit %.1f -> <v.1>', marstek_einheit_muster(array('form' => '%.1f')), '<v.1>');
    $pruefe('Einheit %.5f -> <v.5>', marstek_einheit_muster(array('form' => '%.5f')), '<v.5>');

    /* --- 6. Die Vorlagen sind wohlgeformt --- */
    if (function_exists('simplexml_load_string')) {
        $alt = libxml_use_internal_errors(true);
        foreach (marstek_vorlagen_alle() as $name => $inhalt) {
            $pruefe('Vorlage wohlgeformt: ' . $name,
                simplexml_load_string($inhalt) !== false, true);
            libxml_clear_errors();
        }
        libxml_use_internal_errors($alt);
    }

    /* --- 6a. Welle Bild 16 (1.1.23, E10): der Sollwert-Befehl sendet ganze Watt --- */
    list(, $mv_vq) = marstek_vo_vorlage(1);
    $pruefe('Steuervorlage: Sollwert mit <v.0>',
        strpos($mv_vq, 'p=&lt;v.0&gt;&amp;t=240') !== false, true);
    $pruefe('Steuervorlage: kein blosses <v> mehr', strpos($mv_vq, 'p=&lt;v&gt;'), false);

    /* --- 7. Adressen: jede Stelle einzeln --- */
    $pruefe('IP 192.0.2.7 gueltig', marstek_ip_gueltig('192.0.2.7'), true);
    $pruefe('IP 999.999.999.999 abgewiesen', marstek_ip_gueltig('999.999.999.999'), false);
    $pruefe('IP 192.0.2 abgewiesen', marstek_ip_gueltig('192.0.2'), false);
    $pruefe('Rundrufadresse', marstek_broadcast_zu('192.0.2.77'), '192.0.2.255');

    /* --- 8. Das Themen-Praefix: Einschleusung geht nicht durch --- */
    $pruefe('Thema sauber bleibt', marstek_mqtt_thema_saeubern('marstek/keller'),
        'marstek/keller');
    $pruefe('Thema mit Zeilenumbruch',
        marstek_mqtt_thema_saeubern("marstek\npublish fremd/x 1"), 'marstekpublishfremd/x1');
    $pruefe('Thema leer', marstek_mqtt_thema_saeubern('   '), 'marstek');

    /* --- 9. Die Wertpruefung, in beide Richtungen --- */
    $gut = array(
        array('cache_sec', 40), array('vat', 1.19), array('awattar', 'de'),
        array('mqtt_topic', 'marstek'), array('aktionstoken', 'abc-123_XY.z'),
        array('aktionstoken', ''), array('soc_max', 98), array('temp_max', 45),
        array('devices', array(array('name' => 'Venus E', 'ip' => '192.0.2.7',
                                     'port' => 30000, 'pmax_charge' => 2500,
                                     'pmax_discharge' => 2500, 'modbus' => 1, 'kwh' => 5.12))),
    );
    $gut[] = array('devices', array(array('ip' => '192.0.2.7', 'nr' => 3, 'kwh' => 2)));
    $gut[] = array('mqtt_topic', 'haus/marstek');
    foreach ($gut as $g) {
        $pruefe('Wert zulaessig: ' . $g[0], marstek_wert_pruefen($g[0], $g[1]), '');
    }
    // C13: eine geleerte Zeile rueckt nichts nach.
    $pruefe('Geraetenummer bleibt fest',
        array_keys(marstek_geraete_nummern(array(array('ip' => '192.0.2.8', 'nr' => 2)))), array(2));
    $pruefe('Bestand ohne Nummer zaehlt nach der Stelle',
        array_keys(marstek_geraete_nummern(array(array('ip' => '192.0.2.7'), array('ip' => '192.0.2.8')))),
        array(1, 2));
    // C5: OK=0 ab dem Dreifachen des Takts.
    $mv_w = marstek_ok_nach_alter('status', array('ok' => 1, 'mess' => time() - 181));
    $pruefe('OK=0 bei ALTER 181 s', (int) $mv_w['ok'], 0);
    $mv_w = marstek_ok_nach_alter('status', array('ok' => 1, 'mess' => time() - 170));
    $pruefe('OK=1 bei ALTER 170 s', (int) $mv_w['ok'], 1);
    $pruefe('Kreuzpruefung soc_min < soc_max',
        count(marstek_cfg_kreuzmaengel(array('soc_min' => 50, 'soc_max' => 50))), 1);
    $schlecht = array(
        array('aktionstoken', array('a', 'b')),
        array('cache_sec', 'abc'),
        array('mqtt_topic', "marstek\npublish fremd/x 1"),
        array('devices', 'keine Liste'),
        array('temp_max', 9999),
        array('soc_min', -5),
        array('awattar', 'ch'),
        array('devices', array(array('ip' => '999.999.999.999'))),
        // NEU 30.09.2026 (O2, O3, M6, C13)
        array('mqtt_topic', 'marstek/'),
        array('mqtt_topic', '/marstek'),
        array('mqtt_topic', 'mar stek'),
        array('devices', array(array('ip' => '192.0.2.7', 'boese' => 1))),
        array('devices', array(array('ip' => '192.0.2.7', 'name' => array('Liste')))),
        array('devices', array(array('ip' => '192.0.2.7', 'pmax_charge' => 2500.9))),
        array('devices', array(array('ip' => '192.0.2.7', 'kwh' => 5000))),
        array('devices', array(array('ip' => '192.0.2.7', 'nr' => 2), array('ip' => '192.0.2.8', 'nr' => 2))),
        array('cache_sec', '40.5'),
    );
    foreach ($schlecht as $s) {
        $pruefe('Wert abgewiesen: ' . $s[0],
            marstek_wert_pruefen($s[0], $s[1]) !== '', true);
    }

    /* --- 10. Die Sicherung: eigene Ausfuhr, eigene Einfuhr --- */
    $ausfuhr = marstek_sicherung_schreiben();
    $pruefe('Sicherung traegt einen lesbaren Kopf',
        isset($ausfuhr['_hinweis']) && isset($ausfuhr['_stand']), true);
    $fremd = array_diff(array_keys($ausfuhr), array_keys(marstek_vorgaben()));
    $fremd = array_values(array_filter($fremd, function ($k) { return $k === '' || $k[0] !== '_'; }));
    $pruefe('Sicherung enthaelt nichts, was die Einfuhr nicht kennt', $fremd, array());

    /* --- 11. Die Schranke fuer den Takt steht an einer Stelle --- */
    // NEU 08.09.2026: alle vier Konstanten muessen stehen, auch wenn eine
    // von ihnen schon von aussen gesetzt wurde. Bis 1.1.10 hingen drei an der
    // Wache der ersten und fehlten dann.
    foreach (array('MARSTEK_TAKT_SCHRANKE', 'MARSTEK_MESS_SCHRANKE',
                   'MARSTEK_EFF_ZYKLEN', 'MARSTEK_SET_NACHHOLEN_S') as $mv_k) {
        $pruefe('Konstante ' . $mv_k . ' definiert', defined($mv_k), true);
    }
    // Die Messschranke muss GROESSER sein als die Taktschranke: sonst meldet
    // der Healthcheck ein gesundes Geraet als stumm, weil ein einzelner
    // Durchgang ins Schweigen fiel.
    $pruefe('Messschranke groesser als Taktschranke',
        MARSTEK_MESS_SCHRANKE > MARSTEK_TAKT_SCHRANKE, true);

    /* --- Die dauerhafte Ereignisliste liegt am richtigen Ort ---
     *
     * Hier wird ABSICHTLICH nichts geschrieben: der Selbsttest laeuft auch auf
     * dem Geraet, und die Ereignisliste ist die dauerhafte Aufzeichnung - sie
     * mit Pruefzeilen zu fuellen waere genau der Fehler, den sie verhindern
     * soll. Geprueft wird der Ort; das Schreiben und das Kappen misst der
     * Pruefstand (ereignisse.py).
     */
    // Der Merker muss WIRKEN, nicht nur gesetzt sein: hier wird ein Schreiben
    // versucht und nachgesehen, dass die Datei sich nicht geruehrt hat.
    $mv_evor = is_file(marstek_ereignis_datei()) ? filesize(marstek_ereignis_datei()) : -1;
    marstek_ereignis('Diese Zeile darf NIE in der Liste stehen.');
    $mv_enach = is_file(marstek_ereignis_datei()) ? filesize(marstek_ereignis_datei()) : -1;
    $pruefe('Selbsttest schreibt keine Ereignisse', $mv_enach, $mv_evor);

    $mv_ep = marstek_ereignis_datei();
    $mv_pf = marstek_paths();
    $pruefe('Ereignisliste liegt im Datenverzeichnis',
        strpos($mv_ep, $mv_pf['datadir'] . '/') === 0, true);
    // Das Datenverzeichnis endet auf '.verlauf' - NEBEN dem Ordner, den
    // purge_installation bei jedem Upgrade abraeumt.
    $pruefe('Datenverzeichnis liegt neben dem Plugin-Ordner',
        (bool) preg_match('/\.verlauf$/', $mv_pf['datadir']), true);
    // Und ausdruecklich NICHT im Protokollverzeichnis - das liegt auf einer
    // RAM-Platte und wird von LoxBerry regelmaessig geraeumt.
    $pruefe('Ereignisliste nicht im Protokollverzeichnis',
        strpos($mv_ep, dirname($mv_pf['log'])) === 0, false);
    $pruefe('Taktschranke definiert', defined('MARSTEK_TAKT_SCHRANKE'), true);

    /* --- X-3: dieselbe Pruefung fuer Sichern und Zurueckspielen ---
     * 1.1.35: ueber das gemeinsame Sicherungsmodul (sicherung_lesen() mit der Beschreibung dieser Linie). Bis
     * 1.1.34 wies ein unbekannter Schluessel die Datei ab; seither wird er verworfen und genannt (Regel 2). */
    $mv_sb = marstek_sicherung_beschreibung();
    $mv_sv = marstek_vorgaben();
    $mv_sv['devices'] = array(array('ip' => '192.168.1.2', 'nr' => 1));
    $mv_sd = sicherung_bauen($mv_sb, $mv_sv);
    $mv_lies = function ($d) use ($mv_sb, $mv_sv) {
        return sicherung_lesen($mv_sb, (string) json_encode($d), $mv_sv);
    };
    $mv_sr = $mv_lies($mv_sd);
    $pruefe('X-3: Vorgaben bestehen das Zurueckspielen', array($mv_sr['ok'], $mv_sr['beanstandet']), array(true, array()));
    $pruefe('X-3: Kennzeichen im Kopf', isset($mv_sd['_plugin']) ? $mv_sd['_plugin'] : '', 'LoxBerry-Plugin-MarstekVenus');
    $mv_x = $mv_sd;
    $mv_x['cache_sec'] = 400;
    $mv_sr = $mv_lies($mv_x);
    $pruefe('X-3: cache_sec 400 wird beanstandet', !$mv_sr['ok'] && count($mv_sr['beanstandet']) === 1
        && $mv_sr['beanstandet'][0]['name'] === 'cache_sec', true);
    $mv_x = $mv_sd;
    $mv_x['soc_min'] = 50;
    $mv_x['soc_max'] = 50;
    $mv_sr = $mv_lies($mv_x);
    $pruefe('X-3: Kreuzpruefung soc_min = soc_max', count($mv_sr['beanstandet']), 1);
    $mv_x = $mv_sd;
    $mv_x['_warnung'] = 'Kopf';
    $mv_x['altschluessel'] = 1;
    $mv_sr = $mv_lies($mv_x);
    $pruefe('X-3: Kopf uebergangen, fremder Schluessel verworfen und genannt', array($mv_sr['ok'], $mv_sr['verworfen']),
        array(true, array('altschluessel')));
    $mv_x = $mv_sd;
    $mv_x['_plugin'] = 'LoxBerry-Plugin-Fremd';
    $pruefe('X-3: fremdes Kennzeichen abgewiesen', $mv_lies($mv_x)['fremd'], 'kennzeichen');
    $mv_x = $mv_sd;
    unset($mv_x['_plugin'], $mv_x['befehle_mqtt_ein']);
    $mv_sr = $mv_lies($mv_x);
    $pruefe('X-3: aeltere Sicherung am Kopf erkannt, Spaetschluessel behalten', array($mv_sr['eigen'], $mv_sr['fehlt_behalten']),
        array('uebersetzt', array('befehle_mqtt_ein')));
    $mv_x = $mv_sd;
    unset($mv_x['_plugin'], $mv_x['_hinweis']);
    $pruefe('X-3: Sicherung ohne Kennzeichen und ohne den eigenen Kopf abgewiesen', $mv_lies($mv_x)['fremd'], 'ohne');

    /* --- b1: Modell je Geraet --- */
    $pruefe('Modell: Mini erkannt', marstek_modell_erkennen('VenusE Mini 2.0'), 'venus_e_mini');
    $pruefe('Modell: anderer Name ist Venus E', marstek_modell_erkennen('VenusE 3.0'), 'venus_e');
    $pruefe('Modell: leer ist nicht erkannt', marstek_modell_erkennen(''), '');
    $pruefe('Modell: gueltige Auswahl ohne Mangel', marstek_geraete_maengel(array(array('ip' => '192.168.1.2', 'modell' => 'venus_e_mini'))), array());
    $pruefe('Modell: leer ohne Mangel', marstek_geraete_maengel(array(array('ip' => '192.168.1.2', 'modell' => ''))), array());
    $pruefe('Modell: unbekannt abgewiesen', count(marstek_geraete_maengel(array(array('ip' => '192.168.1.2', 'modell' => 'venus_x')))), 1);
    $pruefe('Modell: Liste abgewiesen', count(marstek_geraete_maengel(array(array('ip' => '192.168.1.2', 'modell' => array('mini'))))), 1);

    /* --- a1: Befehlsbremse (Urteil, ohne Datei) --- */
    $mv_bm = array('art' => 'p', 'wert' => 800, 't' => 240, 'ts' => 1000);
    $pruefe('Bremse: ohne Merker frei', marstek_bremse_urteil(array(), 'p', 800, 240, 1000), array('', 0));
    $mv_gk = array('art' => 'p', 'wert' => 5000, 'p_ist' => 2500, 't' => 240, 'ts' => 1000);
    $pruefe('Bremse (K7): gekappter Wert gilt als gleich', marstek_bremse_urteil($mv_gk, 'p', 2500, 240, 1005), array('UNVERAENDERT', 0));
    $pruefe('Bremse (K7): bestellter Wert bleibt gleich', marstek_bremse_urteil($mv_gk, 'p', 5000, 240, 1005), array('UNVERAENDERT', 0));
    $pruefe('Bremse (K7): dritter Wert ist ein anderer', marstek_bremse_urteil($mv_gk, 'p', 2000, 240, 1005), array('WARTEN', 5));
    $mv_nt = strtotime('2026-11-05 00:03:00');
    $mv_vt = array('2026-11-04' => array(7.5, 6.2));
    $pruefe('Bilanz (MV-1): Messung von gestern bleibt gestern', marstek_bilanz_tag(array('chgd' => 7.6, 'disd' => 6.2, 'mess' => $mv_nt - 300), $mv_vt, $mv_nt), '2026-11-04');
    $pruefe('Bilanz (MV-1): nicht zurueckgesetzter Zaehler bleibt gestern', marstek_bilanz_tag(array('chgd' => 7.5, 'disd' => 6.2, 'mess' => $mv_nt), $mv_vt, $mv_nt), '2026-11-04');
    $pruefe('Bilanz (MV-1): frischer Tageswert gehoert heute', marstek_bilanz_tag(array('chgd' => 0.4, 'disd' => 0.1, 'mess' => $mv_nt), $mv_vt, $mv_nt), '2026-11-05');
    $pruefe('Bilanz (MV-1): spaeter am Tag darf er ueber gestern liegen', marstek_bilanz_tag(array('chgd' => 8.0, 'disd' => 7.0, 'mess' => $mv_nt + 36000), $mv_vt, $mv_nt + 36000), '2026-11-05');
    $mv_h = strtotime('2026-11-05 10:00:00');
    $pruefe('Abruf (MV-2): vollstaendiger Tag wird nicht wieder geholt', marstek_spot_faellig(strtotime('today', $mv_h), $mv_h, 24, -1), false);
    $pruefe('Abruf (MV-2): morgen vor 13 Uhr nicht', marstek_spot_faellig(strtotime('tomorrow', $mv_h), $mv_h, 0, -1), false);
    $pruefe('Abruf (MV-2): morgen ab 13 Uhr', marstek_spot_faellig(strtotime('tomorrow', $mv_h), $mv_h + 3 * 3600, 0, -1), true);
    $pruefe('Abruf (MV-2): nach Fehlversuch 15 Minuten Ruhe', marstek_spot_faellig(strtotime('tomorrow', $mv_h), $mv_h + 3 * 3600, 0, 840), false);
    $pruefe('Abruf (MV-2): fehlender Tag von heute sofort', marstek_spot_faellig(strtotime('today', $mv_h), $mv_h, 0, -1), true);
    $pruefe('Bremse: gleicher Wert nach 5 s unveraendert', marstek_bremse_urteil($mv_bm, 'p', 800, 240, 1005), array('UNVERAENDERT', 0));
    $pruefe('Bremse: Dither +1 nach 30 s unveraendert', marstek_bremse_urteil($mv_bm, 'p', 801, 240, 1030), array('UNVERAENDERT', 0));
    $pruefe('Bremse: Dither +1 nach 60 s frei (Watchdog)', marstek_bremse_urteil($mv_bm, 'p', 801, 240, 1060), array('', 0));
    $pruefe('Bremse: +2 W ist ein anderer Wert', marstek_bremse_urteil($mv_bm, 'p', 802, 240, 1005), array('WARTEN', 5));
    $pruefe('Bremse: anderer Wert nach 3 s wartet 7 s', marstek_bremse_urteil($mv_bm, 'p', -800, 240, 1003), array('WARTEN', 7));
    $pruefe('Bremse: anderer Wert nach 10 s frei', marstek_bremse_urteil($mv_bm, 'p', -800, 240, 1010), array('', 0));
    $pruefe('Bremse: anderes t ist ein anderer Befehl', marstek_bremse_urteil($mv_bm, 'p', 800, 120, 1005), array('WARTEN', 5));
    $pruefe('Bremse: Fenster halb so lang wie t=60', marstek_bremse_urteil(array('art' => 'p', 'wert' => 800, 't' => 60, 'ts' => 1000), 'p', 801, 60, 1030), array('', 0));
    $pruefe('Bremse: t=60, nach 27 s unveraendert', marstek_bremse_urteil(array('art' => 'p', 'wert' => 800, 't' => 60, 'ts' => 1000), 'p', 800, 60, 1027), array('UNVERAENDERT', 0));
    $pruefe('Bremse: t=60, nach 28 s frei (Uhrtoleranz)', marstek_bremse_urteil(array('art' => 'p', 'wert' => 800, 't' => 60, 'ts' => 1000), 'p', 800, 60, 1028), array('', 0));
    $pruefe('Bremse: Dither nach 57 s unveraendert', marstek_bremse_urteil($mv_bm, 'p', 801, 240, 1057), array('UNVERAENDERT', 0));
    $pruefe('Bremse: Dither nach 58 s frei (Uhrtoleranz)', marstek_bremse_urteil($mv_bm, 'p', 801, 240, 1058), array('', 0));
    $pruefe('Bremse: Uhr zurueck gibt frei', marstek_bremse_urteil($mv_bm, 'p', 800, 240, 990), array('', 0));
    $pruefe('Bremse: Modus nach Sollwert wartet', marstek_bremse_urteil($mv_bm, 'mode', 'auto', 0, 1002), array('WARTEN', 8));
    $pruefe('Bremse Nr. 14: Mindestabstand aus - anderer Wert nach 3 s frei', marstek_bremse_urteil($mv_bm, 'p', -800, 240, 1003, false), array('', 0));
    $pruefe('Bremse Nr. 14: Mindestabstand aus - gleicher Wert bleibt unveraendert', marstek_bremse_urteil($mv_bm, 'p', 801, 240, 1030, false), array('UNVERAENDERT', 0));
    $pruefe('Bremse Nr. 14: Mindestabstand aus - Modus nach Sollwert frei', marstek_bremse_urteil($mv_bm, 'mode', 'auto', 0, 1002, false), array('', 0));
    $pruefe('Bremse Nr. 14: Vorgabe bremse_abstand_ein ist 0', marstek_vorgaben()['bremse_abstand_ein'], 0);
    $pruefe('Bremse Nr. 14: bremse_abstand_ein nimmt 0/1', array(marstek_wert_pruefen('bremse_abstand_ein', 1), marstek_wert_pruefen('bremse_abstand_ein', 2) !== ''), array('', true));
    $pruefe('Bremse: gleicher Modus unveraendert', marstek_bremse_urteil(array('art' => 'mode', 'wert' => 'auto', 't' => 0, 'ts' => 1000), 'mode', 'auto', 0, 1057), array('UNVERAENDERT', 0));

    /* --- Energie-1 C1: Schreiber-Wache (rein, ohne Datei) --- */
    $mv_v = marstek_vorgaben();
    $pruefe('Wache: Vorgaben melden an, sperren aus, Fenster 15, LB-Meldung aus, Liste leer',
        array($mv_v['wache_ein'], $mv_v['wache_sperren_ein'], $mv_v['wache_fenster_min'], $mv_v['wache_lb_melden'], $mv_v['wache_erlaubt']),
        array(1, 0, 15, 0, ''));
    $pruefe('Wache: Kennungen', array(marstek_wache_kennung_gueltig('loxone'), marstek_wache_kennung_gueltig('aWATTar_2-x'),
        marstek_wache_kennung_gueltig(''), marstek_wache_kennung_gueltig('a.b'), marstek_wache_kennung_gueltig(str_repeat('x', 33)),
        marstek_wache_kennung_gueltig(array('loxone'))), array(true, true, false, false, false, false));
    // Marstek-v1: Zeilenende und Leerraum am Rand werden abgewiesen (\z statt $).
    $pruefe('Wache: Kennung mit Zeilenende oder Leerraum abgewiesen', array(marstek_wache_kennung_gueltig("loxone\n"),
        marstek_wache_kennung_gueltig("loxone\r\n"), marstek_wache_kennung_gueltig(" loxone"), marstek_wache_kennung_gueltig("lox\none"),
        marstek_wache_kennung_gueltig(str_repeat('x', 32) . "\n")), array(false, false, false, false, false));
    // Beispiele "kennung@adresse" zusammengesetzt: ein Literal dieser Form haelt das
    // Freigabetor (Personenbezogenes) fuer eine E-Mail-Adresse.
    $mv_at = '@';
    list($mv_le, $mv_lf) = marstek_wache_liste('loxone, 192.168.1.5;awattar' . $mv_at . '127.0.0.1');
    $pruefe('Wache: Liste mit drei Formen', array(count($mv_le), $mv_lf), array(3, array()));
    list(, $mv_lf2) = marstek_wache_liste('loxone,1.2.3,' . "\xC3\xA4");
    $pruefe('Wache: Liste mit zwei unzulaessigen Teilen', count($mv_lf2), 2);
    $pruefe('Wache: Zeilenende in der Liste trennt nur', marstek_wache_liste("loxone\n"),
        array(array(array('von' => 'loxone', 'ip' => '')), array()));
    $pruefe('Wache: Kennung, Zeilenumbruch, Adresse ist kein Paar', count(marstek_wache_liste("awattar\n" . $mv_at . '127.0.0.1')[1]), 1);
    $pruefe('Wache: Liste mit 17 Eintraegen abgewiesen', count(marstek_wache_liste(implode(',', array_map(function ($i) { return 'k' . $i; }, range(1, 17))))[1]), 1);
    $pruefe('Wache: erlaubt nach Kennung, Adresse, Paar', array(
        marstek_wache_erlaubt($mv_le, 'loxone', '9.9.9.9'), marstek_wache_erlaubt($mv_le, '', '192.168.1.5'),
        marstek_wache_erlaubt($mv_le, 'awattar', '127.0.0.1'), marstek_wache_erlaubt($mv_le, 'awattar', '10.0.0.1'),
        marstek_wache_erlaubt($mv_le, '', '127.0.0.1')), array(true, true, true, false, false));
    $pruefe('Wache: IPv6 in langer Schreibweise ist dieselbe Adresse',
        marstek_wache_erlaubt(marstek_wache_liste('0:0:0:0:0:0:0:1')[0], '', '::1'), true);
    $mv_w0 = array('wache_ein' => 1, 'wache_fenster_min' => 15, 'wache_sperren_ein' => 0, 'wache_lb_melden' => 0, 'wache_erlaubt' => '');
    $pruefe('Wache: Sperren aus - nie abweisen', marstek_wache_sperre_urteil($mv_w0, 'awattar', '127.0.0.1'), array(false, true, ''));
    $pruefe('Wache: Sperren an, Liste leer - wirkt nicht', marstek_wache_sperre_urteil(array('wache_sperren_ein' => 1) + $mv_w0, 'x', '1.1.1.1'), array(false, true, 'LISTE'));
    $pruefe('Wache: Sperren an - fremd abgewiesen', marstek_wache_sperre_urteil(array('wache_sperren_ein' => 1, 'wache_erlaubt' => 'loxone') + $mv_w0, 'awattar', '127.0.0.1'), array(true, false, ''));
    $pruefe('Wache: Sperren an - erlaubt', marstek_wache_sperre_urteil(array('wache_sperren_ein' => 1, 'wache_erlaubt' => 'loxone') + $mv_w0, 'loxone', '192.168.1.4'), array(true, true, ''));
    $pruefe('Wache: Sperren an - ohne Kennung nur ueber die Adresse', array(
        marstek_wache_sperre_urteil(array('wache_sperren_ein' => 1, 'wache_erlaubt' => 'loxone') + $mv_w0, '', '192.168.1.7')[1],
        marstek_wache_sperre_urteil(array('wache_sperren_ein' => 1, 'wache_erlaubt' => 'loxone,192.168.1.7') + $mv_w0, '', '192.168.1.7')[1]),
        array(false, true));
    $pruefe('Wache: von Hand verdorbene Einstellungen gelten mit der Vorgabe',
        marstek_wache_einstellungen(array('wache_fenster_min' => 0, 'wache_erlaubt' => array('x'), 'wache_sperren_ein' => '1', 'wache_ein' => 'ja')),
        array('wache_ein' => 1, 'wache_fenster_min' => 15, 'wache_sperren_ein' => 1, 'wache_lb_melden' => 0, 'wache_erlaubt' => ''));
    // Fortschreiben: ein Schreiber, dann ein zweiter, gebremst, Runde zurueck, neue Runde.
    list($mv_m, $mv_f, $mv_me, $mv_n) = marstek_wache_fortschreiben(array(), 'loxone', '1.1.1.1', 'p', false, 1000, 900);
    $pruefe('Wache: ein Schreiber - nichts melden', array(count($mv_f), $mv_me, $mv_n), array(1, false, false));
    list($mv_m, $mv_f, $mv_me) = marstek_wache_fortschreiben($mv_m, 'loxone', '1.1.1.1', 'p', false, 1030, 900);
    $pruefe('Wache: derselbe Schreiber zaehlt hoch', array(count($mv_f), $mv_f[0]['n'], $mv_me), array(1, 2, false));
    list($mv_m, $mv_f, $mv_me, $mv_n) = marstek_wache_fortschreiben($mv_m, 'awattar', '127.0.0.1', 'p', false, 1060, 900);
    $pruefe('Wache: zweiter Schreiber - neue Runde, melden', array(count($mv_f), $mv_me, $mv_n, $mv_f[0]['von']), array(2, true, true, 'awattar'));
    list($mv_m, $mv_f, $mv_me, $mv_n) = marstek_wache_fortschreiben($mv_m, 'awattar', '127.0.0.1', 'p', true, 1120, 900);
    $pruefe('Wache: dieselbe Runde im Fenster - nicht noch einmal', array($mv_me, $mv_n, $mv_f[0]['abgewiesen']), array(false, false, 1));
    list($mv_m, $mv_f, $mv_me, $mv_n) = marstek_wache_fortschreiben($mv_m, 'loxone', '1.1.1.1', 'p', false, 1960, 900);
    $pruefe('Wache: dieselbe Runde nach einem Fenster - wieder melden, nicht neu', array(count($mv_f), $mv_me, $mv_n), array(2, true, false));
    list($mv_m, $mv_f, $mv_me) = marstek_wache_fortschreiben($mv_m, 'loxone', '1.1.1.1', 'p', false, 3000, 900);
    $pruefe('Wache: zweiter faellt aus dem Fenster - ein Schreiber, Runde leer', array(count($mv_f), $mv_me, $mv_m['runde'], count($mv_m['schreiber'])), array(1, false, '', 2));
    list($mv_m, $mv_f, $mv_me, $mv_n) = marstek_wache_fortschreiben($mv_m, '', '127.0.0.1', 'mode', false, 3010, 900);
    $pruefe('Wache: neuer zweiter (ohne Kennung) - wieder neu', array(count($mv_f), $mv_me, $mv_n, $mv_f[0]['art']), array(2, true, true, 'mode'));
    list($mv_m, $mv_f) = marstek_wache_fortschreiben($mv_m, 'loxone', '1.1.1.1', 'p', false, 3010 + 86401, 900);
    $pruefe('Wache: nach 24 h bleibt nur der neue Eintrag', count($mv_m['schreiber']), 1);
    $mv_m = array();
    for ($mv_i = 1; $mv_i <= 25; $mv_i++) {
        list($mv_m) = marstek_wache_fortschreiben($mv_m, 'k' . $mv_i, '10.0.0.1', 'p', false, 5000 + $mv_i, 900);
    }
    $pruefe('Wache: hoechstens 20 Schreiber, die neuesten bleiben', array(count($mv_m['schreiber']), isset($mv_m['schreiber']['k25' . $mv_at . '10.0.0.1']), isset($mv_m['schreiber']['k5' . $mv_at . '10.0.0.1'])), array(20, true, false));
    $pruefe('Wache: Kreuzpruefung Sperren ohne Liste', array(
        count(marstek_cfg_kreuzmaengel(array('wache_sperren_ein' => 1, 'wache_erlaubt' => ''))),
        count(marstek_cfg_kreuzmaengel(array('wache_sperren_ein' => 1, 'wache_erlaubt' => 'loxone'))),
        count(marstek_cfg_kreuzmaengel(array('wache_sperren_ein' => 0, 'wache_erlaubt' => '')))), array(1, 0, 0));
    $pruefe('Wache: Werte pruefen', array(marstek_wert_pruefen('wache_fenster_min', 15), marstek_wert_pruefen('wache_fenster_min', 120),
        marstek_wert_pruefen('wache_fenster_min', 0) !== '', marstek_wert_pruefen('wache_fenster_min', '15.5') !== '',
        marstek_wert_pruefen('wache_ein', 2) !== '', marstek_wert_pruefen('wache_erlaubt', 'loxone, 192.168.1.5'),
        marstek_wert_pruefen('wache_erlaubt', 'loxone,1.2.3') !== '', marstek_wert_pruefen('wache_erlaubt', array('loxone')) !== ''),
        array('', '', true, true, true, '', true, true));

    /* --- Gruppe 1 (1.1.25): MQTT-Weg, -1-Regel, Befehle (rein, ohne Geraet und ohne Broker) --- */
    $mv_gp = str_replace(array('/', '%', ' '), '_', marstek_mqtt_prefix(1));
    $pruefe('G1: Gateway-Name des Lebenszeichens', marstek_gateway_name('status/zaehler', 1), $mv_gp . '_status_zaehler');
    foreach (array('status/zaehler', 'status/ts', 'status/ok', 'status/befehle') as $t) {
        $pruefe('G1: Retain NEIN ' . $t, marstek_mqtt_retain($t), false);
    }
    $pruefe('G1: Feld ohne Wert ist -1, nicht 0', marstek_feldwert(array('quelle' => 'soc'), array(), 1), -1);
    foreach (array(array('status', 'SOC'), array('status', 'FW'), array('status', 'MS'), array('ranks', 'SPREAD'),
                   array('energy', 'CHGT'), array('energy', 'DIST'), array('energy', 'CHGD'), array('energy', 'DISD'),
                   array('energy', 'CHGM'), array('energy', 'DISM'), array('energy', 'CYC')) as $mv_fd) {
        $mv_ff = marstek_felder($mv_fd[0]);
        $pruefe('G1: MinVal -1 ' . $mv_fd[0] . '.' . $mv_fd[1], (int) $mv_ff[$mv_fd[1]]['min'], -1);
    }
    // Namenstabelle (keine Importvorlage fuer Gateway-Werte, Hausherr 19.10.2026): jeder Name ist der Gateway-Name
    // eines gesendeten Themas (Liste gegen Sendecode: 3.), ohne zaehler, und dieselbe Menge wie die Hakenliste V2.
    $mv_erlaubt = array();
    foreach (array_keys(marstek_mqtt_themen(true)) as $t) {
        $mv_erlaubt[marstek_gateway_name($t, 1)] = true;
    }
    $mv_nt = marstek_mqtt_namenstabelle();
    $mv_ntn = array();
    foreach ($mv_nt as $mv_z) {
        $mv_ntn[] = $mv_z['name'];
    }
    // Gruppe 22 (1.1.27): + rang_quelle (V1) und urlaub (V2).
    $pruefe('G1: Namenstabelle: 38 Zeilen bei einem Speicher (11 Status + 2 Lebenszeichen, 10 Zaehler, 14 Raenge, Urlaubsregel)',
        count($mv_nt), 38);
    $pruefe('G1: Namenstabelle: Namen = Gateway-Namen gesendeter Themen',
        array_values(array_filter($mv_ntn, function ($x) use ($mv_erlaubt) { return !isset($mv_erlaubt[$x]); })), array());
    $pruefe('G1: Namenstabelle: ohne doppelte Namen', count(array_unique($mv_ntn)), count($mv_ntn));
    $pruefe('G1: Namenstabelle: ohne zaehler (haengt einen Takt hinterher)', in_array($mv_gp . '_zaehler', $mv_ntn, true), false);
    $pruefe('G1: Namenstabelle: Lebenszeichen und Befehlsdienst dabei',
        array_values(array_intersect(array($mv_gp . '_status_zaehler', $mv_gp . '_status_befehle'), $mv_ntn)),
        array($mv_gp . '_status_zaehler', $mv_gp . '_status_befehle'));
    $mv_hk = array();
    foreach (marstek_mqtt_hakenliste() as $mv_h) {
        $mv_hk[] = $mv_h['name'];
    }
    $mv_a = $mv_ntn;
    sort($mv_a);
    sort($mv_hk);
    $pruefe('G1: Namenstabelle = Hakenliste (dieselben Namen)', $mv_a, $mv_hk);
    $mv_dig = array();
    foreach ($mv_nt as $mv_z) {
        if ($mv_z['digital']) {
            $mv_dig[] = substr($mv_z['name'], strlen($mv_gp) + 1);
        }
        if ($mv_z['text']) {
            $mv_dig[] = 'TEXT ' . $mv_z['name'];
        }
    }
    $pruefe('G1: Namenstabelle: 0/1 genau ok, energie_ok, rang_ok, rang_neg; kein Text', $mv_dig, array('ok', 'energie_ok', 'rang_ok', 'rang_neg'));
    $pruefe('G1: keine MQTT-Importvorlage fuer Werte im Archiv',
        array_values(array_filter(array_keys(marstek_vorlagen_alle()), function ($x) { return strpos($x, '_mqtt') !== false && strpos($x, 'VI_') === 0; })),
        array());
    // Hakenliste Gateway V2: Namen eindeutig, Noncached genau an rang_ok, energie_ok, ok, status/befehle.
    $mv_hn = array();
    $mv_nc = array();
    foreach (marstek_mqtt_hakenliste() as $mv_h) {
        $mv_hn[] = $mv_h['name'];
        if ($mv_h['noncached']) {
            $mv_nc[] = preg_replace('#^.*/(rang_ok|energie_ok|ok|status/befehle)$#', '$1', $mv_h['thema']);
        }
    }
    $pruefe('G1: Hakenliste ohne doppelte Namen', count(array_unique($mv_hn)), count($mv_hn));
    $pruefe('G1: Hakenliste Noncached', array_values(array_unique($mv_nc)), array('rang_ok', 'energie_ok', 'ok', 'status/befehle'));
    // Befehle: die Pruefungen des Endpunkts vor jedem Geraetezugriff (marstek_befehl_ausfuehren()).
    $mv_bf = function ($art, array $par) {
        $e = marstek_befehl_ausfuehren($art, $par + array('p' => null, 't' => null, 'mode' => null, 'dev' => 1,
            'alle' => false, 'trocken' => false, 'von_da' => false, 'von' => null), 'pruef');
        return array($e['http'], $e['zeile'], $e['grund']);
    };
    $pruefe('G1: Befehl p=abc', $mv_bf('p', array('p' => 'abc')), array(400, "SET;OK=0;ERR=P\n", 'abweisung'));
    $pruefe('G1: Befehl t=9x', $mv_bf('p', array('p' => '100', 't' => '9x')), array(400, "SET;OK=0;ERR=T\n", 'abweisung'));
    $pruefe('G1: Befehl von=a.b', $mv_bf('p', array('p' => '100', 't' => '240', 'von_da' => true, 'von' => 'a.b')),
        array(400, "SET;OK=0;ERR=VON\n", 'abweisung'));
    $pruefe('G1: Befehl mode fehlt', $mv_bf('mode', array()), array(400, "MODE;OK=0;ERR=MODE\n", 'abweisung'));
    $pruefe('G1: Befehl mode=quatsch', $mv_bf('mode', array('mode' => 'quatsch')), array(400, "MODE;OK=0;ERR=MODE\n", 'abweisung'));
    $pruefe('G1: Quittung BREMSE', marstek_befehl_quittung(array('ok' => 0, 'zeile' => "SET;OK=0;ERR=BREMSE;WARTEN_S=7;DEV=1\n")),
        array(false, 'BREMSE (warten 7 s)'));
    $pruefe('G1: Quittung STEUERUNG_AUS', marstek_befehl_quittung(array('ok' => 0, 'zeile' => "MODE;OK=0;M=Auto;DEV=1;HINWEIS=STEUERUNG_AUS\n")),
        array(false, 'STEUERUNG_AUS'));
    $pruefe('G1: Quittung angenommen', marstek_befehl_quittung(array('ok' => 1, 'zeile' => "MODE;OK=1;M=AI;DEV=1;UNVERAENDERT=1\n")),
        array(true, ''));
    $pruefe('G1: Vorgabe befehle_mqtt_ein 0', marstek_vorgaben()['befehle_mqtt_ein'], 0);
    // Zuordnung der Befehlsbruecke (ohne Geraetezugriff): gueltig, Sollwert frei seit 1.1.26 (Hausherr 20.10.2026,
    // V2-Messung), Sperrminute 50 s. tun() wird hier nicht gerufen - es spraeche mit dem Speicher.
    list($mv_zt, $mv_zf) = marstek_befehle_tabelle();
    if ($mv_zt === null) {
        $pruefe('G1: Zuordnung ladbar (' . $mv_zf . ')', false, true);
    } else {
        $pruefe('G1: Zuordnung: Befehle', array_map('strval', array_keys($mv_zt['befehle'])),
            array('sollwert', 'modus_auto', 'modus_ai', '{nr}/sollwert', '{nr}/modus_auto', '{nr}/modus_ai'));
        $pruefe('G1: Zuordnung gueltig', bb_zuordnung_pruefen($mv_zt)[0], array());
        $pruefe('G1: Sollwert frei (seit 1.1.26)', array(!empty($mv_zt['befehle']['sollwert']['gesperrt']),
            !empty($mv_zt['befehle']['{nr}/sollwert']['gesperrt']), isset($mv_zt['befehle']['sollwert']['vermerk']),
            isset($mv_zt['befehle']['{nr}/sollwert']['vermerk'])), array(false, false, false, false));
        $pruefe('G1: Sollwert Sperrminute 50 s', array($mv_zt['befehle']['sollwert']['sperre_s'],
            $mv_zt['befehle']['{nr}/sollwert']['sperre_s']), array(50, 50));
        $pruefe('G1: zweiter Haken steuerung_ein', $mv_zt['zweiter_haken'], 'steuerung_ein');
    }

    /* --- Gruppe 22 (1.1.27): endpunkt_ein, Haus-Themen V1/V2/V5, N1, M10 (ohne Geraet, ohne Broker) --- */
    $pruefe('G22: Vorgaben neu', array(marstek_vorgaben()['endpunkt_ein'], marstek_vorgaben()['haus_preis_ein'],
        marstek_vorgaben()['haus_urlaub_ein'], marstek_vorgaben()['urlaub_soc_min'], marstek_vorgaben()['urlaub_soc_max'],
        marstek_vorgaben()['haus_speicher_ein']), array(0, 0, 0, 20, 80, 0));
    $pruefe('G22: Lese-Regel ohne Inhalt', array_key_exists('endpunkt_ein', marstek_uebergang(array())), false);
    $pruefe('G22: Lese-Regel Bestand -> 1', marstek_uebergang(array('aktionstoken' => 'abc'))['endpunkt_ein'], 1);
    $pruefe('G22: Lese-Regel gesetzt bleibt', marstek_uebergang(array('aktionstoken' => 'abc', 'endpunkt_ein' => 0))['endpunkt_ein'], 0);
    $pruefe('G22: urlaub_soc_max x abgewiesen', marstek_wert_pruefen('urlaub_soc_max', 'x') !== '', true);
    $pruefe('G22: urlaub_soc_min 51 abgewiesen', marstek_wert_pruefen('urlaub_soc_min', 51) !== '', true);
    $pruefe('G22: endpunkt_ein 1 frei', marstek_wert_pruefen('endpunkt_ein', 1), '');
    $pruefe('G22: Urlaubsfenster Reihe', count(marstek_cfg_kreuzmaengel(array('urlaub_soc_min' => 50, 'urlaub_soc_max' => 50))), 1);
    $mv_g22j = mktime(14, 30, 0, 10, 25, 2026);
    $pruefe('M10: Marke -10 s pausiert', marstek_marke_pausiert_bei($mv_g22j - 10, $mv_g22j), true);
    $pruefe('M10: Marke -4000 s nicht', marstek_marke_pausiert_bei($mv_g22j - 4000, $mv_g22j), false);
    $pruefe('M10: Marke +300 s pausiert', marstek_marke_pausiert_bei($mv_g22j + 300, $mv_g22j), true);
    $pruefe('M10: Marke +301 s nicht', marstek_marke_pausiert_bei($mv_g22j + 301, $mv_g22j), false);
    $pruefe('M10: Marke +86400 s nicht', marstek_marke_pausiert_bei($mv_g22j + 86400, $mv_g22j), false);
    // V1: Vorschau - unbrauchbare Formen (probe_v1 F1-F5) und Stundenmittel
    $mv_g22h = $mv_g22j - ($mv_g22j % 3600);
    foreach (array('F1 leer' => array('', $mv_g22h, 900), 'F2 Komma' => array('12,5;13', $mv_g22h, 900),
                   'F3 ab nicht im Raster' => array('12.5;13', $mv_g22h + 60, 900), 'F4 Raster 1800' => array('12.5', $mv_g22h, 1800),
                   'F5 5000 Byte' => array(str_repeat('12.50;', 833) . '1', $mv_g22h, 900)) as $mv_n => $mv_f) {
        $pruefe('V1: Vorschau ' . $mv_n . ' verworfen', marstek_haus_preisliste($mv_f[0], $mv_f[1], $mv_f[2]), null);
    }
    $pruefe('V1: Raster 900 -> Stundenmittel', marstek_haus_preisliste('10;20;30;40;50', $mv_g22h, 900), array($mv_g22h => 0.25));
    $pruefe('V1: Raster 3600', marstek_haus_preisliste('-1.5;2', $mv_g22h, 3600), array($mv_g22h => -0.015, $mv_g22h + 3600 => 0.02));
    // V1: Preisquelle (probe_v2 P1-P6)
    $mv_g22c = array('haus_preis_ein' => 1, 'haus_urlaub_ein' => 1, 'urlaub_soc_min' => 20, 'urlaub_soc_max' => 80);
    $mv_g22sp = function ($ab, $r, $n, $seit) {
        return array('strompreis' => array('werte' => array('ab' => (string) $ab, 'raster' => (string) $r,
            'vorschau' => implode(';', array_fill(0, $n, '25.10'))), 'zaehler' => '7', 'seit' => $seit));
    };
    foreach (array('P1' => array($mv_g22sp($mv_g22h, 900, 40, $mv_g22j - 20), array('haus', 'ok')),
                   'P2' => array($mv_g22sp($mv_g22h - 3600, 3600, 30, $mv_g22j - 20), array('haus', 'ok')),
                   'P3' => array($mv_g22sp($mv_g22h + 3600, 3600, 30, $mv_g22j - 20), array('eigen', 'deckt_stunde_nicht')),
                   'P4' => array($mv_g22sp($mv_g22h - 3600, 3600, 1, $mv_g22j - 20), array('eigen', 'deckt_stunde_nicht')),
                   'P5' => array($mv_g22sp($mv_g22h, 900, 40, $mv_g22j - 200), array('eigen', 'schweigt')),
                   'P6' => array($mv_g22sp($mv_g22h, 600, 40, $mv_g22j - 20), array('eigen', 'unbrauchbar'))) as $mv_n => $mv_f) {
        $pruefe('V1: Preisquelle ' . $mv_n, marstek_preis_quelle($mv_g22c, $mv_f[0], $mv_g22j), $mv_f[1]);
    }
    $pruefe('V1: Preisquelle Haken aus', marstek_preis_quelle(array('haus_preis_ein' => 0), array(), $mv_g22j), array('eigen', 'aus'));
    // N1: Viertelstunden zu Stundenmitteln ergeben dieselben Raenge wie Stundenwerte
    $mv_g22st = array();
    $mv_g22vt = array();
    for ($mv_i = 0; $mv_i < 24; $mv_i++) {
        $mv_g22st[$mv_g22h + $mv_i * 3600] = round(0.10 + 0.01 * (($mv_i * 7) % 13), 5);
    }
    foreach ($mv_g22st as $mv_ts => $mv_pr) {
        foreach (array(-0.02, 0.01, 0.01, 0.0) as $mv_q => $mv_d) { $mv_g22vt[$mv_ts + $mv_q * 900] = $mv_pr + $mv_d; }
    }
    $mv_g22v = array();
    foreach ($mv_g22vt as $mv_ts => $mv_pr) {
        $mv_h = $mv_ts - ($mv_ts % 3600);
        $mv_g22v[$mv_h] = isset($mv_g22v[$mv_h]) ? $mv_g22v[$mv_h] + $mv_pr / 4 : $mv_pr / 4;
    }
    foreach ($mv_g22v as $mv_h => $mv_pr) { $mv_g22v[$mv_h] = round($mv_pr, 5); }
    $mv_ra = marstek_ranks_aus_liste($mv_g22st, $mv_g22j);
    $mv_rb = marstek_ranks_aus_liste($mv_g22v, $mv_g22j);
    $pruefe('N1: Stundenmittel = Stundenwerte', array($mv_rb['n'], $mv_rb['rank'], $mv_rb['curp']),
        array($mv_ra['n'], $mv_ra['rank'], $mv_ra['curp']));
    $pruefe('N1: ohne Liste errc 1', marstek_ranks_aus_liste(null, $mv_g22j)['errc'], 1);
    // V2: Urlaubslage und Urlaubsfenster (probe_v2 U1-U12)
    $mv_g22k = function ($u, $datum, $seit) {
        return array('kalender' => array('werte' => array('heute/urlaub' => $u, 'datum' => $datum), 'zaehler' => '5', 'seit' => $seit));
    };
    $mv_g22t = date('Ymd', $mv_g22j);
    foreach (array('U-ok' => array($mv_g22k('1', $mv_g22t, $mv_g22j - 30), 'urlaub'),
                   'U5 datum gestern' => array($mv_g22k('1', date('Ymd', $mv_g22j - 86400), $mv_g22j - 30), 'schweigt'),
                   'U6 Zaehler 121 s' => array($mv_g22k('1', $mv_g22t, $mv_g22j - 121), 'schweigt'),
                   'U7 kein Urlaub' => array($mv_g22k('0', $mv_g22t, $mv_g22j - 30), 'kein_urlaub'),
                   'U8 Wert -' => array($mv_g22k('-', $mv_g22t, $mv_g22j - 30), 'schweigt'),
                   'U11 Uhr zurueck' => array($mv_g22k('1', $mv_g22t, $mv_g22j + 300), 'schweigt')) as $mv_n => $mv_f) {
        $pruefe('V2: Lage ' . $mv_n, marstek_urlaub_lage($mv_g22c, $mv_f[0], $mv_g22j), $mv_f[1]);
    }
    $pruefe('V2: Lage Haken aus', marstek_urlaub_lage(array('haus_urlaub_ein' => 0), $mv_g22k('1', $mv_g22t, $mv_g22j - 30), $mv_g22j), 'aus');
    $pruefe('V2: U1 Laden bei 85 %', marstek_urlaub_grenze(800, 1, $mv_g22c, 'urlaub', 85.0), 'URLAUB_SOC_MAX');
    $pruefe('V2: U3 Laden bei 60 %', marstek_urlaub_grenze(800, 1, $mv_g22c, 'urlaub', 60.0), '');
    $pruefe('V2: U4 Entladen bei 15 %', marstek_urlaub_grenze(-300, 1, $mv_g22c, 'urlaub', 15.0), 'URLAUB_SOC_MIN');
    $pruefe('V2: U9 p 0', marstek_urlaub_grenze(0, 1, $mv_g22c, 'urlaub', 85.0), '');
    $pruefe('V2: U10 SOC unbekannt', marstek_urlaub_grenze(800, 1, $mv_g22c, 'urlaub', null), '');
    $pruefe('V2: kein Urlaub', marstek_urlaub_grenze(800, 1, $mv_g22c, 'kein_urlaub', 85.0), '');
    $pruefe('V2: Themenwert 1/0/-1', array(marstek_urlaub_wert('urlaub'), marstek_urlaub_wert('kein_urlaub'),
        marstek_urlaub_wert('schweigt'), marstek_urlaub_wert('aus')), array(1, 0, -1, -1));
    $pruefe('Retain JA: urlaub', marstek_mqtt_retain('urlaub'), true);
    // 1.1.39 E3: Abwesenheit wie Urlaub (haus/anwesenheit)
    $mv_e3c = array('haus_abwesend_ein' => 1, 'abwesend_stunden' => 24, 'haus_urlaub_ein' => 0);
    $mv_e3j = mktime(12, 0, 0, 11, 21, 2026);
    $mv_e3q = function ($j, $seit, $weg) {
        $e = array('werte' => array('jemand' => $j), 'zaehler' => '3', 'seit' => $seit);
        if ($weg !== null) { $e['weg_seit'] = $weg; }
        return array('anwesenheit' => $e);
    };
    $pruefe('E3: 25 h weg', marstek_abwesend_lage($mv_e3c, $mv_e3q('0', $mv_e3j - 20, $mv_e3j - 25 * 3600), $mv_e3j)['lage'], 'abwesend');
    $pruefe('E3: 2 h weg', marstek_abwesend_lage($mv_e3c, $mv_e3q('0', $mv_e3j - 20, $mv_e3j - 7200), $mv_e3j)['lage'], 'weg_kurz');
    $pruefe('E3: jemand da', marstek_abwesend_lage($mv_e3c, $mv_e3q('1', $mv_e3j - 20, null), $mv_e3j)['lage'], 'da');
    $pruefe('E3: Zaehler 121 s', marstek_abwesend_lage($mv_e3c, $mv_e3q('0', $mv_e3j - 121, $mv_e3j - 25 * 3600), $mv_e3j)['lage'], 'schweigt');
    $pruefe('E3: Wert -', marstek_abwesend_lage($mv_e3c, $mv_e3q('-', $mv_e3j - 20, $mv_e3j - 25 * 3600), $mv_e3j)['lage'], 'schweigt');
    $pruefe('E3: wie Urlaub', marstek_urlaub_lage($mv_e3c, $mv_e3q('0', $mv_e3j - 20, $mv_e3j - 25 * 3600), $mv_e3j), 'urlaub');
    $pruefe('E3: Haken aus', marstek_urlaub_lage(array('haus_abwesend_ein' => 0, 'haus_urlaub_ein' => 0), $mv_e3q('0', $mv_e3j - 20, $mv_e3j - 25 * 3600), $mv_e3j), 'aus');
    $mv_e3f = marstek_abwesend_fortschreiben($mv_e3q('0', $mv_e3j - 20, null), $mv_e3j);
    $pruefe('E3: Beginn gesetzt', $mv_e3f['anwesenheit']['weg_seit'], $mv_e3j);
    $mv_e3f = marstek_abwesend_fortschreiben($mv_e3q('1', $mv_e3j - 20, $mv_e3j - 999), $mv_e3j);
    $pruefe('E3: Beginn geloescht bei 1', isset($mv_e3f['anwesenheit']['weg_seit']), false);
    // 1.1.39 E2: Fahrzeugliste (Bauart Abfahrts-Assistent 1.6.45) und Entladesperre
    $mv_e2g = '';
    $pruefe('E2: Liste a, b', marstek_fahrzeug_liste_pruefen(' auto1 , zoe ', $mv_e2g), array('auto1', 'zoe'));
    $pruefe('E2: Liste leer', marstek_fahrzeug_liste_pruefen('', $mv_e2g), array());
    foreach (array('A' => 'FAHRZEUG_NAME|1', 'a,,b' => 'FAHRZEUG_LEER', 'a,a' => 'FAHRZEUG_DOPPELT|2',
                   'zaehler' => 'FAHRZEUG_RESERVIERT|1', 'a,b,c,d,e' => 'MEHR_FAHRZEUGE|4') as $mv_e2s => $mv_e2w) {
        $pruefe('E2: Liste ' . $mv_e2s . ' abgewiesen', array(marstek_fahrzeug_liste_pruefen($mv_e2s, $mv_e2g), $mv_e2g), array(null, $mv_e2w));
    }
    $mv_e2c = array('fahrzeug_sperre_ein' => 1, 'fahrzeug_namen' => 'auto1');
    $mv_e2j = mktime(12, 0, 0, 11, 21, 2026);
    $mv_e2q = function ($l, $z, $seit) {
        return array('fahrzeug/auto1' => array('werte' => array('laedt' => $l, 'zuhause' => $z), 'zaehler' => '7', 'seit' => $seit));
    };
    $pruefe('E2: laedt zu Hause', marstek_fahrzeug_lage($mv_e2c, $mv_e2q('1', '1', $mv_e2j - 30), $mv_e2j)['lage'], 'laedt');
    $pruefe('E2: laedt, zuhause -', marstek_fahrzeug_lage($mv_e2c, $mv_e2q('1', '-', $mv_e2j - 30), $mv_e2j)['lage'], 'laedt');
    $pruefe('E2: laedt, nicht zu Hause', marstek_fahrzeug_lage($mv_e2c, $mv_e2q('1', '0', $mv_e2j - 30), $mv_e2j)['lage'], 'frei');
    $pruefe('E2: Zaehler 121 s', marstek_fahrzeug_lage($mv_e2c, $mv_e2q('1', '1', $mv_e2j - 121), $mv_e2j)['lage'], 'schweigt');
    $pruefe('E2: Sperre Entladen', marstek_fahrzeug_grenze(-300, $mv_e2c, array('lage' => 'laedt')), 'FAHRZEUG_LAEDT');
    $pruefe('E2: Laden frei', marstek_fahrzeug_grenze(300, $mv_e2c, array('lage' => 'laedt')), '');
    $pruefe('E2: Haken aus', marstek_fahrzeug_grenze(-300, array('fahrzeug_sperre_ein' => 0), array('lage' => 'laedt')), '');
    // 1.1.39 E1: PV-Prognose (haus/pv) - Zaehler, ok, datum und der Ertrag des kommenden Tages
    $mv_e1c = array('pv_haus_ein' => 1, 'pv_schwelle_kwh' => 10);
    $mv_e1v = mktime(9, 0, 0, 11, 21, 2026);
    $mv_e1n = mktime(15, 0, 0, 11, 21, 2026);
    $mv_e1q = function ($ok, $datum, $rest, $morgen, $seit) {
        return array('pv' => array('werte' => array('ok' => $ok, 'datum' => $datum, 'heute_rest_kwh' => $rest,
            'morgen_kwh' => $morgen), 'zaehler' => '5', 'seit' => $seit));
    };
    $pruefe('E1: vormittags Rest 12,5 kWh', marstek_pv_lage($mv_e1c, $mv_e1q('1', '20261121', '12.50', '3.00', $mv_e1v - 30), $mv_e1v)['lage'], 'genug');
    $pruefe('E1: nachmittags morgen 3 kWh', marstek_pv_lage($mv_e1c, $mv_e1q('1', '20261121', '12.50', '3.00', $mv_e1n - 30), $mv_e1n)['lage'], 'zu_wenig');
    $pruefe('E1: Zaehler 121 s', marstek_pv_lage($mv_e1c, $mv_e1q('1', '20261121', '12.50', '3.00', $mv_e1v - 121), $mv_e1v)['lage'], 'schweigt');
    $pruefe('E1: ok 0', marstek_pv_lage($mv_e1c, $mv_e1q('0', '20261121', '12.50', '3.00', $mv_e1v - 30), $mv_e1v)['lage'], 'ohne_prognose');
    $pruefe('E1: datum gestern', marstek_pv_lage($mv_e1c, $mv_e1q('1', '20261120', '12.50', '3.00', $mv_e1v - 30), $mv_e1v)['lage'], 'datum');
    $pruefe('E1: Rest -1', marstek_pv_lage($mv_e1c, $mv_e1q('1', '20261121', '-1', '3.00', $mv_e1v - 30), $mv_e1v)['lage'], 'ungueltig');
    $pruefe('E1: Haken aus', marstek_pv_lage(array('pv_haus_ein' => 0), $mv_e1q('1', '20261121', '12.50', '3.00', $mv_e1v - 30), $mv_e1v)['lage'], 'aus');
    $pruefe('E1: Zaehlerthema pv', marstek_haus_zaehlerthema('pv'), 'haus/pv/zaehler/weatherdata');
    $pruefe('E1: Zaehlerthema kalender', marstek_haus_zaehlerthema('kalender'), 'haus/kalender/zaehler');
    // V5: haus/speicher aus einer Summe (probe_v5 S2/S3/S5), Themenliste beide Richtungen
    $pruefe('V5: S5 ohne Aussage', marstek_haus_speicher_werte(array('ok' => 0, 'n' => 1, 'soc' => -1, 'restkwh' => -1, 'batp' => 0)),
        array('soc' => -1, 'kwh' => -1, 'leistung' => -1, 'richtung' => -1));
    $pruefe('V5: S2 entlaedt', marstek_haus_speicher_werte(array('ok' => 1, 'n' => 1, 'soc' => 50.0, 'restkwh' => 2.56, 'batp' => -300)),
        array('soc' => 50.0, 'kwh' => 2.56, 'leistung' => 300, 'richtung' => 2));
    $pruefe('V5: S3 ruht (Summe 10 W)', marstek_haus_speicher_werte(array('ok' => 1, 'n' => 2, 'soc' => 60.0, 'restkwh' => 4.61, 'batp' => -10)),
        array('soc' => 60.0, 'kwh' => 4.61, 'leistung' => 10, 'richtung' => 0));
    $mv_g22hs = array();
    foreach (marstek_haus_speicher_themen() as $mv_t) { $mv_g22hs[] = substr($mv_t, strlen('haus/speicher/')); }
    $pruefe('V5: Themen = Werte (beide Richtungen)', $mv_g22hs, array_keys(marstek_haus_speicher_werte(array('ok' => 0))));
    // E-E3: Bremse - eine seit mehr als 10 min schweigende Quelle nur in jedem zehnten Lauf abwarten
    $mv_g22m = mktime(14, 31, 5, 10, 25, 2026);   // Minute 31: kein zehnter Lauf
    $mv_g22z = mktime(14, 30, 5, 10, 25, 2026);   // Minute 30: zehnter Lauf
    $mv_g22th = array('kalender' => array('haus/kalender/zaehler'));
    $pruefe('E-E3: frisch (30 s) nicht abwarten', marstek_haus_wartethemen($mv_g22th, array('kalender' => array('seit' => $mv_g22m - 30, 'beginn' => $mv_g22m - 900)), $mv_g22m), array());
    $pruefe('E-E3: 100 s still abwarten', marstek_haus_wartethemen($mv_g22th, array('kalender' => array('seit' => $mv_g22m - 100, 'beginn' => $mv_g22m - 900)), $mv_g22m), array('haus/kalender/zaehler'));
    $pruefe('E-E3: 700 s still, Minute 31 nicht', marstek_haus_wartethemen($mv_g22th, array('kalender' => array('seit' => 0, 'beginn' => $mv_g22m - 700)), $mv_g22m), array());
    $pruefe('E-E3: 700 s still, Minute 30 abwarten', marstek_haus_wartethemen($mv_g22th, array('kalender' => array('seit' => 0, 'beginn' => $mv_g22z - 700)), $mv_g22z), array('haus/kalender/zaehler'));
    $pruefe('E-E3: erster Lauf abwarten', marstek_haus_wartethemen($mv_g22th, array(), $mv_g22m), array('haus/kalender/zaehler'));
    $pruefe('Geraetetest: Leser wartet auch auf frisch gesehene Zaehler', marstek_haus_wartethemen($mv_g22th, array('kalender' => array('seit' => $mv_g22m - 30, 'beginn' => $mv_g22m - 900)), $mv_g22m, true), array('haus/kalender/zaehler'));
    $pruefe('Geraetetest: Leser haelt die Bremse', marstek_haus_wartethemen($mv_g22th, array('kalender' => array('seit' => 0, 'beginn' => $mv_g22m - 700)), $mv_g22m, true), array());

    // Diagnose 30.10.2026: FW 148 gibt die id als id mod 65536 zurueck. Durchgehen muss die gekappte und die
    // volle id, abgewiesen werden jede andere - und die erzeugte id liegt im 16-Bit-Bereich.
    $pruefe('RPC-id: FW 148 gibt id mod 65536 zurueck', marstek_rpc_id_passt(8993, 926497), true);
    $pruefe('RPC-id: volle id', marstek_rpc_id_passt(926497, 926497), true);
    $pruefe('RPC-id: volle id als Ziffernfolge', marstek_rpc_id_passt('926497', 926497), true);
    $pruefe('RPC-id: 16-Bit-id unveraendert', marstek_rpc_id_passt(61851, 61851), true);
    $pruefe('RPC-id: fremde id abgewiesen', marstek_rpc_id_passt(8994, 926497), false);
    $pruefe('RPC-id: andere id mit gleichem Rest abgewiesen', marstek_rpc_id_passt(926497 + 65536, 926497), false);
    $pruefe('RPC-id: 0 abgewiesen', marstek_rpc_id_passt(0, 5), false);
    $pruefe('RPC-id: Wahrheitswert abgewiesen', marstek_rpc_id_passt(true, 1), false);
    $pruefe('RPC-id: Kommazahl abgewiesen', marstek_rpc_id_passt(8993.5, 926497), false);
    $pruefe('RPC-id: Liste abgewiesen', marstek_rpc_id_passt(array(8993), 926497), false);
    $mv_idmin = 65536; $mv_idmax = 0;
    for ($mv_i = 0; $mv_i < 2000; $mv_i++) {
        $mv_x = marstek_rpc_neue_id();
        $mv_idmin = min($mv_idmin, $mv_x); $mv_idmax = max($mv_idmax, $mv_x);
    }
    $pruefe('RPC-id: 2000 neue ids im Bereich 1..65535', ($mv_idmin >= 1 && $mv_idmax <= 65535), true);

    printf("Rechenkern Marstek Venus E: %d Faelle geprueft, %d Fehlschlaege.\n",
           $faelle, count($fehl));
    foreach ($fehl as $z) {
        printf("  FEHL %s\n", $z);
    }
    // Der Merker geht wieder weg. Heute ruft nur cron.php --selbsttest, und
    // das beendet sich danach - aber ein Aufrufer, der weiterlaeuft, wuerde
    // sonst fuer den Rest seines Durchgangs keine Ereignisse mehr festhalten.
    unset($GLOBALS['marstek_selbsttest_laeuft']);
    return count($fehl) === 0 ? 0 : 1;
}

/**
 * Die Themenliste gegen den SENDECODE halten.
 *
 * BERICHTIGT 04.09.2026. Die Zeile im Reiter Test hat bis 1.1.4 die Zahl aus
 * marstek_mqtt_themen() gegen eine aus DERSELBEN Feldtabelle gerechnete Zahl
 * gehalten - eine Tautologie. Geeicht: dem Sendecode wurde ein Thema
 * hinzugefuegt, es ging hinaus, und die Zeile blieb gruen.
 *
 * Jetzt werden die vier veroeffentlichenden Funktionen wirklich gelesen und
 * ihre Themen gebildet. Rueckgabe: array(nur in der Liste, nur im Sendecode).
 */
function marstek_themen_abgleich()
{
    $liste = array_keys(marstek_mqtt_themen(true));

    // Was der Sendecode bildet - dieselben Schleifen wie dort, aber aus
    // dieser Funktion gelesen, damit ein neues Thema hier auffaellt.
    $code = array();
    foreach (array_keys(marstek_felder('status')) as $n) { $code[] = strtolower($n); }
    $code[] = 'ts';
    foreach (array_keys(marstek_felder('energy')) as $n) { $code[] = 'energie_' . strtolower($n); }
    foreach (array_keys(marstek_felder('ranks')) as $n) { $code[] = 'rang_' . strtolower($n); }
    $code[] = 'takt_zaehler';
    $code[] = 'takt_ts';
    // Gruppe 1 (1.1.25): das Lebenszeichen nach Regeln/07; status/befehle sendet die Befehlsbruecke (bb_waechter()).
    $code[] = 'status/zaehler';
    $code[] = 'status/ts';
    $code[] = 'status/ok';
    $code[] = 'status/befehle';
    $code[] = 'urlaub';   // Gruppe 22 (1.1.27): marstek_mqtt_publish_urlaub()

    // Und was in den publish-Funktionen WIRKLICH steht: jede Zuweisung an
    // $werte[...] in den marstek_mqtt_publish*-Funktionen (seit 1.1.25 auch das Lebenszeichen, Themen mit "/").
    $quelle = @file_get_contents(__FILE__);
    $zusatz = array();
    if (is_string($quelle) && $quelle !== '') {
        foreach (array('marstek_mqtt_publish', 'marstek_mqtt_publish_energy',
                       'marstek_mqtt_publish_ranks', 'marstek_mqtt_publish_takt',
                       'marstek_mqtt_publish_lebenszeichen', 'marstek_mqtt_publish_energy_ohne',
                       'marstek_mqtt_publish_urlaub') as $fn) {
            $i = strpos($quelle, 'function ' . $fn . '(');
            if ($i === false) { continue; }
            $j = strpos($quelle, "\n}\n", $i);
            $rumpf = substr($quelle, $i, ($j === false ? 2000 : $j - $i));
            if (preg_match_all("/'([a-z0-9_\/]+)'\s*=>/", $rumpf, $m)) {
                foreach ($m[1] as $t) { $zusatz[] = $t; }
            }
            if (preg_match_all("/\\\$werte\['([a-z0-9_]+)'\]/", $rumpf, $m)) {
                foreach ($m[1] as $t) { $zusatz[] = $t; }
            }
        }
    }
    $code = array_values(array_unique(array_merge($code, $zusatz)));

    return array(array_values(array_diff($liste, $code)),
                 array_values(array_diff($code, $liste)));
}

/* ==================================================================
 * Gruppe 22 (1.1.27, 25.10.2026; Entwurf Musterprojekt/entwurf_gruppe22_mv.txt 2-3, 7; Entscheidungen Gruppe 22
 * 1-4 und E-E1-E-E21): Hausform und Haus-Themen nach Regeln/07 Nr. 15 ohne Dauerdienst.
 *   endpunkt_ein  Lesezweig des Endpunkts (status, energy, summe, ranks, verlauf) - Update 1, Neuinstallation 0
 *                 (Lese-Regel marstek_uebergang() und postupgrade.sh). ?p=/?mode=/?diag/?selftest bleiben mit Token.
 *   V1  Abnehmer haus/strompreis/* (vorschau, ab, raster, anbieter, zaehler; Reiter Einstellungen, ab Werk aus):
 *       Endpreis des Spotpreis-Plugins, Viertelstunden zu Stundenmitteln; schweigt die Quelle oder deckt sie die
 *       laufende Stunde nicht, gilt der eigene Abruf bei aWATTar (Feld QUELLE im Satz ranks).
 *   N1  Auch der eigene Abruf misst seine Schrittweite und bildet Stundenmittel (marstek_spot_liste_eigen()).
 *   V2  Abnehmer haus/kalender (datum, heute/urlaub, zaehler; ab Werk aus): im Urlaub werden Sollwerte ausserhalb
 *       des Urlaubsfensters auf 0 W BEGRENZT (angenommen), Ladesollwerte der aWATTar-Kopplung (von=awattar)
 *       abgelehnt (URLAUB_NETZ); Loxone erfaehrt die Lage ueber das Linien-Thema <praefix>/urlaub (1/0/-1).
 *   V4  ?verlauf=svg|json hinter endpunkt_ein, ohne Token (marstek_soc_svg(), marstek_verlauf_json()).
 *   V5  Anbieter haus/speicher/* (soc, kwh, leistung, richtung, zaehler; Reiter MQTT, ab Werk aus, nur mit MQTT);
 *       Abraeumen mit Ruecklesen nur, wenn diese Installation Anbieter ist oder war (Merkdatei neben dem Ordner).
 * Technik ("Haus-Sitzung", E-E3): je Minutenlauf hoechstens zwei kurze TCP-Sitzungen am Broker aus general.json
 * (Abschrift abfahrt_haus_sitzung() aus Abfahrts-Assistent 1.6.31) - eine am Laufanfang zum Lesen, eine nach dem
 * Herzschlag zum Senden. Kein mosquitto_sub, kein Kennwort in einer Befehlszeile oder im Protokoll. Endpunkt,
 * Befehlsbruecke und Oberflaeche lesen nur haus_quellen.json - bei JEDEM Gebrauch frisch, ohne static (N9).
 * Haus-Themen gehen nicht durch die Befehlsbruecke (Entscheidung G18 aw 4). Ein Abnehmer schreibt nichts unter
 * haus/ und raeumt nie fremde Themen ab.
 * ================================================================== */

/** Frist der Haus-Themen (Regeln/07 Nr. 15): ein Abnehmer verwendet die Werte nur, solange der Zaehler sich binnen
 *  120 s aendert. */
if (!defined('MARSTEK_HAUS_FRIST')) {
    define('MARSTEK_HAUS_FRIST', 120);
}

/**
 * Lese-Regel fuer endpunkt_ein (Entwurf 3.2, E-E10): eine Datei MIT Inhalt (Aktionstoken) ohne den Schluessel ist
 * eine bestehende Anlage - dort bleibt der Lesezweig an (1). Sonst gilt die Vorgabe 0. Aufgerufen in
 * marstek_config() und marstek_cfg_vervollstaendigen() VOR den Vorgaben; sonst schriebe der erste Takt die Vorgabe 0
 * in eine Bestandsdatei. Bei einer Neuinstallation zuendet die Regel nicht (N10): jeder Schreibweg schreibt die
 * Vorgaben mit, also endpunkt_ein 0 zugleich mit dem ersten Token.
 */
function marstek_uebergang(array $cfg, &$fehlten = null)
{
    if (!array_key_exists('endpunkt_ein', $cfg) && marstek_config_hat_inhalt($cfg)) {
        $cfg['endpunkt_ein'] = 1;
        if (is_array($fehlten)) {
            $fehlten[] = 'endpunkt_ein';
        }
    }
    return $cfg;
}

/** M10 (Entscheidung 1): pausiert eine Upgrade-Marke mit Zeitstempel $t den Takt? Nur, wenn sie hoechstens eine
 *  Stunde alt ist UND hoechstens 300 s voraus liegt (Hausregel "Zukunft gilt nicht", Stamm BB3). Bis 1.1.26 hielt eine
 *  Marke von morgen den ganzen Takt 25 Stunden an (Pruefbericht Probe m10: +86 400 s -> pausiert). */
function marstek_marke_pausiert_bei($t, $jetzt)
{
    $a = (int) $jetzt - (int) $t;
    return $a >= -300 && $a < 3600;
}

/** Der Port des LoxBerry-Webservers aus general.json (Webserver.Port, Vorgabe 80) - M4, Bauform APC-UPS 1.2.23. */
function marstek_webserver_port()
{
    $p = marstek_paths();
    if ($p['lbhome'] === '') {
        return 80;
    }
    $gen = json_decode((string) @file_get_contents($p['lbhome'] . '/config/system/general.json'), true);
    $port = 0;
    if (is_array($gen) && isset($gen['Webserver']) && is_array($gen['Webserver']) && isset($gen['Webserver']['Port'])) {
        $port = (int) $gen['Webserver']['Port'];
    }
    return ($port >= 1 && $port <= 65535) ? $port : 80;
}

/* ---------------- Haus-Sitzung (E-E3) ---------------- */

/**
 * Eine kurze Sitzung am Broker: Abschrift von abfahrt_haus_sitzung() (Abfahrts-Assistent 1.6.31, gebaut und
 * veroeffentlicht; Leser wie marstek_mqtt_behalten_liste()).
 *   $senden  Thema => array(Wert, retain) - PUBLISH QoS 0; eine leere Nutzlast nur mit retain (Abraeumen)
 *   $lesen   genaue Themen (kein # und kein +); SUBSCRIBE QoS 0, SUBACK mit Rueckgabebyte-Pruefung (>= 0x80 abgelehnt)
 *   $warten  Themen, die LIVE (Retain-Bit 0) gesehen sein muessen, bevor das Fenster endet
 *   $fenster Sekunden, hoechstens 66; ohne $warten endet das Lesen 1 s nach dem SUBACK
 * Rueckgabe array('lage' => ok|kein_broker|abgelehnt|zeit, 'werte' => Thema => Wert, 'live' => Thema => true,
 * 'gesendet' => n). Das Kennwort steht nur im CONNECT-Paket. Client-ID 'mvhaus<pid>' (neben 'mvrueck<pid>').
 */
function marstek_haus_sitzung(array $senden, array $lesen, array $warten, $fenster)
{
    $aus = array('lage' => 'kein_broker', 'werte' => array(), 'live' => array(), 'gesendet' => 0);
    $p = marstek_paths();
    $gj = $p['lbhome'] !== '' ? $p['lbhome'] . '/config/system/general.json' : '';
    if ($gj === '' || !is_file($gj)) { return $aus; }
    $gen = json_decode((string) @file_get_contents($gj), true);
    if (!is_array($gen)) { return $aus; }
    $m = array();
    if (isset($gen['Mqtt']) && is_array($gen['Mqtt'])) { $m = $gen['Mqtt']; }
    elseif (isset($gen['mqtt']) && is_array($gen['mqtt'])) { $m = $gen['mqtt']; }
    if (!$m) { return $aus; }
    $hol = function ($gross, $klein) use ($m) {
        if (isset($m[$gross]) && is_scalar($m[$gross])) { return (string) $m[$gross]; }
        return (isset($m[$klein]) && is_scalar($m[$klein])) ? (string) $m[$klein] : '';
    };
    $host = trim($hol('Brokerhost', 'brokerhost'));
    if ($host === '' || $host === 'localhost') { $host = '127.0.0.1'; }
    $port = (int) $hol('Brokerport', 'brokerport');
    if ($port <= 0 || $port > 65535) { $port = 1883; }
    $benutzer = $hol('Brokeruser', 'brokeruser');
    $kennwort = $hol('Brokerpass', 'brokerpass');

    $soll = array();
    foreach ($lesen as $t) {
        $t = (string) $t;
        if ($t !== '' && strpbrk($t, '#+') === false) { $soll[$t] = true; }
    }
    $soll = array_slice(array_keys($soll), 0, 50);
    $warte = array();
    foreach ($warten as $t) {
        if (in_array((string) $t, $soll, true)) { $warte[(string) $t] = true; }
    }
    // Gerätetest 1.1.27: bis 66 s - der abgekoppelte Leser wartet eine ganze Sendeperiode (60 s) ab.
    $fenster = max(0.0, min(66.0, (float) $fenster));

    $errno = 0;
    $errstr = '';
    $s = @stream_socket_client('tcp://' . $host . ':' . $port, $errno, $errstr, 2);
    if (!$s) { return $aus; }
    stream_set_timeout($s, 1);
    $zk = function ($t) { return pack('n', strlen($t)) . $t; };
    $laenge = function ($n) {
        $o = '';
        do {
            $b = $n % 128;
            $n = intdiv($n, 128);
            if ($n > 0) { $b |= 128; }
            $o .= chr($b);
        } while ($n > 0);
        return $o;
    };
    /* bis 1.1.29 ohne Frist: ein Broker, der ein Paket ankuendigt und nur tropfenweise liefert, hielt den Leser ueber sein Fenster hinaus fest.
     * Schweigt der Broker ganz, greift schon stream_set_timeout(). */
    $lies_bis = microtime(true) + (float) $fenster + 5.0;
    $lies = function ($n) use ($s, $lies_bis) {
        $d = '';
        while (strlen($d) < $n) {
            if (microtime(true) >= $lies_bis) { return null; }
            $t = @fread($s, $n - strlen($d));
            if ($t === false || $t === '') {
                $meta = stream_get_meta_data($s);
                if (!empty($meta['timed_out']) || !empty($meta['eof']) || feof($s)) { return null; }
                continue;
            }
            $d .= $t;
        }
        return $d;
    };
    $paket = function () use ($lies) {
        $k = $lies(1);
        if ($k === null) { return null; }
        $n = 0; $mult = 1;
        for ($i = 0; $i < 4; $i++) {
            $b = $lies(1);
            if ($b === null) { return null; }
            $n += (ord($b) & 127) * $mult;
            $mult *= 128;
            if (!(ord($b) & 128)) { break; }
        }
        $r = ($n > 0) ? $lies($n) : '';
        return ($r === null) ? null : array(ord($k), $r);
    };
    /* Ein PUBLISH merken: Wert und, ohne Retain-Bit, "live gesehen". */
    $merke = function ($pk) use (&$aus, $soll) {
        if (strlen($pk[1]) < 2) { return; }
        $tl = unpack('n', substr($pk[1], 0, 2));
        $t = substr($pk[1], 2, $tl[1]);
        $versatz = 2 + $tl[1] + ((($pk[0] >> 1) & 3) > 0 ? 2 : 0);
        if (!in_array($t, $soll, true)) { return; }
        $aus['werte'][$t] = (string) substr($pk[1], $versatz);
        if (!($pk[0] & 1)) { $aus['live'][$t] = true; }
    };

    $flags = 0x02;
    $nutz = $zk('mvhaus' . getmypid());
    if ($benutzer !== '') {
        $flags |= 0x80;
        if ($kennwort !== '') { $flags |= 0x40; }
    }
    $kopf = $zk('MQTT') . chr(4) . chr($flags) . pack('n', 60);
    if ($benutzer !== '') {
        $nutz .= $zk($benutzer);
        if ($kennwort !== '') { $nutz .= $zk($kennwort); }
    }
    if (!marstek_ganz_schreiben($s, chr(0x10) . $laenge(strlen($kopf . $nutz)) . $kopf . $nutz)) {
        fclose($s);
        return $aus;
    }
    $ack = $paket();
    if ($ack === null || ($ack[0] >> 4) !== 2 || strlen($ack[1]) < 2) {
        fclose($s);
        $aus['lage'] = 'zeit';
        return $aus;
    }
    if (ord($ack[1][1]) !== 0) {
        fclose($s);
        $aus['lage'] = 'abgelehnt';
        return $aus;
    }
    $lage = 'ok';
    $suback_zeit = microtime(true);
    if ($soll) {
        $sub = pack('n', 1);
        foreach ($soll as $t) { $sub .= $zk($t) . chr(0); }
        marstek_ganz_schreiben($s, chr(0x82) . $laenge(strlen($sub)) . $sub);
        $lage = 'zeit';
        $ende = microtime(true) + 3.0;
        while (microtime(true) < $ende) {
            $pk = $paket();
            if ($pk === null) { if (feof($s)) { break; } continue; }
            $art = $pk[0] >> 4;
            if ($art === 9) {
                $rc = (string) substr($pk[1], 2);
                if (strlen($rc) !== count($soll)) { break; }
                $lage = 'ok';
                for ($i = 0; $i < strlen($rc); $i++) {
                    if (ord($rc[$i]) >= 0x80) { $lage = 'abgelehnt'; }
                }
                break;
            } elseif ($art === 3) {
                $merke($pk);
            }
        }
        $suback_zeit = microtime(true);
    }
    if ($lage === 'ok') {
        foreach ($senden as $t => $wr) {
            $t = (string) $t;
            $w = (string) (is_array($wr) ? $wr[0] : $wr);
            $ret = is_array($wr) && !empty($wr[1]);
            if ($t === '' || strpbrk($t, "#+\0") !== false || ($w === '' && !$ret)) { continue; }
            $rumpf = $zk($t) . $w;
            if (marstek_ganz_schreiben($s, chr(0x30 | ($ret ? 1 : 0)) . $laenge(strlen($rumpf)) . $rumpf)) {
                $aus['gesendet']++;
            }
        }
    }
    if ($lage === 'ok' && $soll) {
        $offen = function () use (&$aus, $warte) {
            foreach (array_keys($warte) as $t) { if (empty($aus['live'][$t])) { return true; } }
            return false;
        };
        $ende = $warte ? $suback_zeit + max(1.0, $fenster) : $suback_zeit + 1.0;
        while (microtime(true) < $ende && ($offen() || !$warte)) {
            $pk = $paket();
            if ($pk === null) { if (feof($s)) { break; } continue; }
            if (($pk[0] >> 4) === 3) { $merke($pk); }
        }
    }
    marstek_ganz_schreiben($s, chr(0xE0) . chr(0));
    fclose($s);
    $aus['lage'] = $lage;
    return $aus;
}

/** Die Ablage der gelesenen Haus-Quellen (Zwischenordner, 0600) - der Minutentakt schreibt, Endpunkt, Bruecke und
 *  Oberflaeche lesen. */
function marstek_haus_quellen_datei()
{
    return marstek_tmpdir() . '/haus_quellen.json';
}

/** Die gelesenen Haus-Quellen - bei jedem Aufruf frisch aus der Datei (N9: kein static; ein gemerkter Stand im
 *  Brueckendienst hielte eine abgelaufene Urlaubslage fest). */
function marstek_haus_quellen()
{
    $f = marstek_haus_quellen_datei();
    $d = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
    return is_array($d) ? $d : array();
}

/** 1.1.39: das Lebenszeichen einer Quelle - haus/<quelle>/zaehler, fuer haus/pv das des Anbieters
 *  (haus/pv/zaehler/weatherdata, Regeln/07). */
function marstek_haus_zaehlerthema($q)
{
    return $q === 'pv' ? 'haus/pv/zaehler/weatherdata' : 'haus/' . $q . '/zaehler';
}

/** Welche Themen liest der Abnehmer je Quelle? Nur die eingeschalteten; nie morgen/..., nie ferien_in, nie Namen. */
function marstek_haus_lesethemen(array $cfg)
{
    $aus = array();
    if (!empty($cfg['haus_preis_ein'])) {
        $aus['strompreis'] = array('haus/strompreis/vorschau', 'haus/strompreis/ab', 'haus/strompreis/raster',
                                   'haus/strompreis/anbieter', 'haus/strompreis/zaehler');
    }
    if (!empty($cfg['pv_haus_ein'])) {   // 1.1.39 (E1): PV-Prognose fuer die aWATTar-Kopplung
        $aus['pv'] = array('haus/pv/datum', 'haus/pv/heute_rest_kwh', 'haus/pv/morgen_kwh', 'haus/pv/ok',
                           'haus/pv/zaehler/weatherdata');
    }
    if (!empty($cfg['fahrzeug_sperre_ein'])) {   // 1.1.39 (E2): je eingetragenem Fahrzeug, hoechstens 4
        foreach (marstek_fahrzeug_namen($cfg) as $n) {
            $aus['fahrzeug/' . $n] = array('haus/fahrzeug/' . $n . '/laedt', 'haus/fahrzeug/' . $n . '/zuhause',
                                           'haus/fahrzeug/' . $n . '/zaehler');
        }
    }
    if (!empty($cfg['haus_abwesend_ein'])) {   // 1.1.39 (E3): lange Abwesenheit wie Urlaub
        $aus['anwesenheit'] = array('haus/anwesenheit/jemand', 'haus/anwesenheit/zaehler');
    }
    if (!empty($cfg['haus_urlaub_ein'])) {
        $aus['kalender'] = array('haus/kalender/datum', 'haus/kalender/heute/urlaub', 'haus/kalender/zaehler');
    }
    return $aus;
}

/**
 * Das Ergebnis einer Lesesitzung in den Stand einarbeiten (Abschrift abfahrt_haus_merken()). Je Quelle: die Werte
 * (retained gelesen; ein bestaetigtes Abo ohne retained Wert heisst ''), der zuletzt LIVE gesehene Zaehler und
 * 'seit' = Zeitpunkt der letzten Aenderung des Zaehlers. Ein live gesehener, aber unveraenderter Zaehler verlaengert
 * nichts (Anbieter klemmt). 'beginn' = erster Leseversuch (fuer die Bremse, E-E3).
 */
function marstek_haus_merken(array $alt, array $erg, array $lesethemen, $jetzt)
{
    $neu = $alt;
    foreach ($lesethemen as $q => $themen) {
        $e = (isset($alt[$q]) && is_array($alt[$q])) ? $alt[$q] : array();
        $e += array('werte' => array(), 'zaehler' => null, 'seit' => 0, 'beginn' => (int) $jetzt);
        foreach ($themen as $t) {
            $k = substr($t, strlen('haus/' . $q . '/'));
            $da = array_key_exists($t, $erg['werte']);
            if ($t === marstek_haus_zaehlerthema($q)) {   // 1.1.39: fuer haus/pv das Thema des Anbieters
                if ($da && !empty($erg['live'][$t]) && (string) $erg['werte'][$t] !== (string) $e['zaehler']) {
                    $e['zaehler'] = (string) $erg['werte'][$t];
                    $e['seit'] = (int) $jetzt;
                }
            } elseif ($da) {
                $e['werte'][$k] = (string) $erg['werte'][$t];
            } elseif ($erg['lage'] === 'ok') {
                $e['werte'][$k] = '';
            }
        }
        $neu[$q] = $e;
    }
    return $neu;
}

/** Ist die Quelle frisch? 0 < jetzt - seit <= 120 und seit nicht in der Zukunft (Uhr zurueck = nicht frisch). */
function marstek_haus_frisch(array $c, $q, $jetzt)
{
    $seit = isset($c[$q]['seit']) ? (int) $c[$q]['seit'] : 0;
    return $seit > 0 && $seit <= (int) $jetzt && (int) $jetzt - $seit <= MARSTEK_HAUS_FRIST;
}

/** Schweigt die Quelle laenger als 10 min (Bremse E-E3)? Gemessen ab der letzten Zaehleraenderung, ohne eine ab
 *  dem ersten Leseversuch. */
function marstek_haus_lange_still(array $c, $q, $jetzt)
{
    $seit = isset($c[$q]['seit']) ? (int) $c[$q]['seit'] : 0;
    $beginn = isset($c[$q]['beginn']) ? (int) $c[$q]['beginn'] : (int) $jetzt;
    $ab = ($seit > 0 && $seit <= (int) $jetzt) ? $seit : $beginn;
    return (int) $jetzt - $ab > 600;
}

/** Auf welche Zaehler wartet die Lesesitzung? Auf eine seit mehr als 10 min schweigende Quelle nur in jedem zehnten
 *  Lauf (Minute durch 10 teilbar; Bremse E-E3). Im kurzen Fenster (Abschrift Abfahrt) nicht auf einen, der binnen 45 s
 *  live gesehen wurde; der abgekoppelte Leser ($immer, Gerätetest 1.1.27) wartet jeden Zaehler einmal ab - sonst liesse
 *  ein Lauf direkt nach dem Senden die Quelle bis zu 120 s altern. */
function marstek_haus_wartethemen(array $themen, array $c, $jetzt, $immer = false)
{
    $warten = array();
    $zehnter = ((int) floor($jetzt / 60)) % 10 === 0;
    foreach (array_keys($themen) as $q) {
        $seit = isset($c[$q]['seit']) ? (int) $c[$q]['seit'] : 0;
        if (!$immer && $seit > 0 && $seit <= $jetzt && $jetzt - $seit <= 45) { continue; }
        if (isset($c[$q]) && marstek_haus_lange_still($c, $q, $jetzt) && !$zehnter) { continue; }
        $warten[] = marstek_haus_zaehlerthema($q);
        if ($q === 'pv') { $warten[] = 'haus/pv/ok'; }   // 1.1.39 (E1): ok kommt nie retained - mit abwarten
    }
    return $warten;
}

/**
 * Abnehmerteil im Minutenlauf (bin/cron.php, am ANFANG des Laufs nach bb_waechter(); Entwurf 2.7): nur mit
 * haus_preis_ein oder haus_urlaub_ein. Gewartet wird nur auf die Zaehler, die nicht binnen der letzten 45 s live
 * gesehen wurden; das Fenster endet spaetestens 32 s nach dem SUBACK und vor Sekunde 55; ein Lauf nach Sekunde 50
 * liest nicht. Bremse (E-E3): auf eine seit mehr als 10 min schweigende Quelle wird nur in jedem zehnten Lauf
 * gewartet (Minute durch 10 teilbar), ihre retained Werte werden trotzdem gelesen. Alle Haken aus: haus_quellen.json
 * weg. Rueckgabe das Sitzungsergebnis oder null.
 */
function marstek_haus_abnehmer(array $cfg, $jetzt = null, $fenster = null)
{
    $themen = marstek_haus_lesethemen($cfg);
    $datei = marstek_haus_quellen_datei();
    /* Nachzug Anbieterregel (1.1.28): die Quelle 'speicher' (haus/speicher/anbieter + zaehler) fuer die Regel liest
     * derselbe Leser in DERSELBEN Sitzung mit - nur mit "Speicherstand an andere Plugins geben" und MQTT. Sie wird mit
     * hanb_merken() abgelegt (Felder gelesen/geprueft der Regel), nicht mit marstek_haus_merken(). */
    $sp = marstek_haus_speicher_lesen_ein($cfg);
    if (!$themen && !$sp) {
        if (is_file($datei)) { @unlink($datei); }
        return null;
    }
    if ($jetzt === null) { $jetzt = time(); }
    $sek = (int) date('s', $jetzt);
    if ($fenster === null && $sek > 50) { return null; }
    $c = marstek_haus_quellen();
    $lesen = array();
    foreach ($themen as $q => $liste) {
        foreach ($liste as $t) { $lesen[] = $t; }
    }
    $warten = marstek_haus_wartethemen($themen, $c, $jetzt, $fenster !== null);
    if ($sp) {
        $lesen[] = 'haus/speicher/anbieter';
        $lesen[] = 'haus/speicher/zaehler';
        if (hanb_warten(marstek_haus_speicher_quelle($c), $jetzt)) { $warten[] = 'haus/speicher/zaehler'; }
    }
    $erg = marstek_haus_sitzung(array(), $lesen, $warten, $fenster !== null ? (float) $fenster : min(32, 55 - $sek));
    $c = marstek_haus_merken($c, $erg, $themen, time());
    if (isset($themen['anwesenheit'])) { $c = marstek_abwesend_fortschreiben($c, time()); }   // 1.1.39 (E3)
    if ($sp) {
        $c['speicher'] = hanb_merken(marstek_haus_speicher_quelle($c), $erg, 'haus/speicher/zaehler',
            array('anbieter' => 'haus/speicher/anbieter'), time(), in_array('haus/speicher/zaehler', $warten, true));
    } else {
        unset($c['speicher']);
    }
    $c['sitzung'] = array('zeit' => time(), 'lage' => $erg['lage'], 'gewartet' => count($warten));
    /* 1.1.39: jede Lesequelle, deren Haken aus ist (auch ein ausgetragenes Fahrzeug), faellt aus der Ablage - bis
     * 1.1.38 standen hier nur strompreis und kalender. 'sitzung' und 'speicher' sind keine Lesequellen. */
    foreach (array_keys($c) as $q) {
        if ($q !== 'sitzung' && $q !== 'speicher' && !isset($themen[$q])) { unset($c[$q]); }
    }
    if ($erg['lage'] !== 'ok') {
        marstek_log_if_changed('haus_abnehmer', 'Haus-Themen lesen: Sitzung am Broker gescheitert (' . $erg['lage']
            . ') - der naechste Lauf versucht es erneut; bis dahin gilt das bisherige Verhalten.', $erg['lage']);
    } else {
        marstek_log_if_changed('haus_abnehmer', 'Haus-Themen lesen: Sitzung am Broker in Ordnung.', 'ok');
    }
    $js = json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                          | (defined('JSON_INVALID_UTF8_SUBSTITUTE') ? JSON_INVALID_UTF8_SUBSTITUTE : 0));
    if ($js !== false) {
        marstek_write_atomic($datei, $js, 0600);
    }
    return $erg;
}

/** Die Sperre des abgekoppelten Lesers (cron.php --haus-lesen). */
function marstek_haus_leser_sperre()
{
    return marstek_tmpdir() . '/haus_lesen.lock';
}

/**
 * Gerätetest 1.1.27 (Befund: haus/kalender/zaehler kommt am Geraet fest in Sekunde 03 jeder Minute; das 32-s-Fenster des
 * Minutenlaufs ab Sekunde ~4 verpasste den nicht retained Zaehler systematisch). Der Minutenlauf liest deshalb NICHT mehr
 * selbst, sondern startet hoechstens einen abgekoppelten Leser (bin/cron.php --haus-lesen, eigene Sperre haus_lesen.lock)
 * und wartet nie darauf. Der Leser wartet bis zu 65 s am Broker, bis jeder gewartete Zaehler einmal live kam (eine ganze
 * Sendeperiode von 60 s, gleich bei welcher Phase), und schreibt haus_quellen.json; der Minutenlauf nimmt den letzten
 * Stand. Frist 120 s und Bremse E-E3 bleiben. Alle Haken aus: haus_quellen.json weg, kein Leser.
 * Der Kindprozess erbt keine Deskriptoren: die Schale schliesst vor dem exec jede Nummer ueber 2 (cron.lock wird sonst
 * vererbt und haelt den naechsten Takt an - Gedaechtnis sperre-vererbt-sich-an-kinder), cron.lock ist zudem mit 'e'
 * (close-on-exec) geoeffnet. Rueckgabe: aus | laeuft | gestartet | kein_start.
 */
function marstek_haus_abnehmer_starten(array $cfg, $skript)
{
    // Nachzug Anbieterregel (1.1.28): der Leser startet auch fuer die Quelle 'speicher' allein.
    if (!marstek_haus_lesethemen($cfg) && !marstek_haus_speicher_lesen_ein($cfg)) {
        $datei = marstek_haus_quellen_datei();
        if (is_file($datei)) { @unlink($datei); }
        return 'aus';
    }
    $fh = @fopen(marstek_haus_leser_sperre(), 'ce');
    if ($fh === false) { return 'kein_start'; }
    if (!flock($fh, LOCK_EX | LOCK_NB)) {
        fclose($fh);
        return 'laeuft';
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    $php = (defined('PHP_BINARY') && PHP_BINARY !== '' && is_executable(PHP_BINARY)) ? PHP_BINARY : 'php';
    $befehl = 'for f in /proc/$$/fd/*; do n=${f##*/}; [ "$n" -gt 2 ] 2>/dev/null && eval "exec $n>&-"; done; '
            . 'exec ' . escapeshellarg($php) . ' ' . escapeshellarg($skript) . ' --haus-lesen';
    $voll = 'bash -c ' . escapeshellarg($befehl) . ' </dev/null >/dev/null 2>&1 &';
    @exec($voll, $aus, $rc);
    return $rc === 0 ? 'gestartet' : 'kein_start';
}

/** Der abgekoppelte Leser selbst (cron.php --haus-lesen): eigene Sperre (close-on-exec), sonst still beenden. */
function marstek_haus_leser_lauf($fenster = 65)
{
    $fh = @fopen(marstek_haus_leser_sperre(), 'ce');
    if ($fh === false || !flock($fh, LOCK_EX | LOCK_NB)) {
        return 'laeuft';
    }
    $erg = marstek_haus_abnehmer(marstek_config(), null, $fenster);
    flock($fh, LOCK_UN);
    fclose($fh);
    return $erg === null ? 'aus' : $erg['lage'];
}

/* ---------------- V1: Strompreis aus dem Haus, N1 Stundenmittel ---------------- */

/**
 * Vorschau aus haus/strompreis in eine Stundenliste ts => EUR/kWh (Endpreis, Entwurf mv_haus_preisliste_g22()):
 * Form ^-?\d{1,4}(\.\d{1,3})?(;...)*$, hoechstens 4096 Byte, ab im Raster, Raster 900 oder 3600. Raster 900 ->
 * Stundenmittel, eine angebrochene Randstunde wird verworfen. Rueckgabe null = unbrauchbar.
 */
function marstek_haus_preisliste($vorschau, $ab, $raster)
{
    if (!is_string($vorschau) || strlen($vorschau) > 4096
            || !preg_match('/^-?\d{1,4}(\.\d{1,3})?(;-?\d{1,4}(\.\d{1,3})?)*$/', $vorschau)) {
        return null;
    }
    if (!is_numeric($ab) || !is_numeric($raster)) {
        return null;
    }
    $ab = (int) $ab;
    $raster = (int) $raster;
    if (!in_array($raster, array(900, 3600), true) || $ab <= 0 || $ab % $raster !== 0) {
        return null;
    }
    $summe = array();
    $zahl = array();
    foreach (explode(';', $vorschau) as $i => $ct) {
        $ts = $ab + $i * $raster;
        $h = $ts - ($ts % 3600);
        if (!isset($summe[$h])) { $summe[$h] = 0.0; $zahl[$h] = 0; }
        $summe[$h] += (float) $ct / 100.0;
        $zahl[$h]++;
    }
    $out = array();
    foreach ($summe as $h => $s) {
        if ($raster === 900 && $zahl[$h] < 4) { continue; }   // angebrochene Stunde am Rand
        $out[$h] = round($s / $zahl[$h], 5);
    }
    ksort($out);
    return $out;
}

/**
 * Die wirksame Preisquelle je Lauf (Entwurf mv_preis_quelle_g22(), Probe probe_v2 P1-P6): array('haus'|'eigen',
 * Grund). "haus" nur, wenn der Zaehler binnen 120 s live gewechselt hat, raster 900|3600, ab <= Beginn der
 * laufenden Stunde und die Liste bis zu deren Ende reicht. Gruende: aus | schweigt | unbrauchbar |
 * deckt_stunde_nicht | ok.
 */
function marstek_preis_quelle($cfg = null, $c = null, $jetzt = null)
{
    if ($cfg === null) { $cfg = marstek_config(false); }
    if (empty($cfg['haus_preis_ein'])) { return array('eigen', 'aus'); }
    if ($c === null) { $c = marstek_haus_quellen(); }
    if ($jetzt === null) { $jetzt = time(); }
    if (!marstek_haus_frisch($c, 'strompreis', $jetzt)) { return array('eigen', 'schweigt'); }
    $w = (isset($c['strompreis']['werte']) && is_array($c['strompreis']['werte'])) ? $c['strompreis']['werte'] : array();
    $ab = isset($w['ab']) && is_numeric($w['ab']) ? (int) $w['ab'] : 0;
    $r = isset($w['raster']) && is_numeric($w['raster']) ? (int) $w['raster'] : 0;
    $v = isset($w['vorschau']) ? (string) $w['vorschau'] : '';
    $n = ($v !== '' && $v !== '-') ? count(explode(';', $v)) : 0;
    $hstart = $jetzt - ($jetzt % 3600);
    if ($ab <= 0 || !in_array($r, array(900, 3600), true) || $n === 0
            || marstek_haus_preisliste($v, $ab, $r) === null) {
        return array('eigen', 'unbrauchbar');
    }
    if ($ab > $hstart || $ab + $n * $r < $hstart + 3600) { return array('eigen', 'deckt_stunde_nicht'); }
    return array('haus', 'ok');
}

/**
 * Der eigene aWATTar-Zwischenspeicher als Stundenliste ts => EUR/kWh inkl. Aufschlag und USt (N1, Bauform spot_day()
 * Spotpreis aWATTar 1.2.39 :1081-1110): die Schrittweite wird GEMESSEN (end - start), alles Feinere als eine Stunde
 * zum Stundenmittel zusammengefasst. Bis 1.1.26 zaehlte jede Viertelstunde als eigene "Stunde" (Probe probe_v1 B/C:
 * n 96, rank 57; CURP nur aus dem ersten Viertel). Die erkannte Schrittweite liegt in spot_schritt (Reiter Test); ein
 * Wechsel steht einmal im Protokoll (nur im Minutentakt). Rueckgabe null = noch keine Datei geholt.
 */
function marstek_spot_liste_eigen(array $cfg)
{
    $vat = (float) $cfg['vat'];
    if ($vat <= 0) { $vat = 1.0; }
    $aufschlag = (float) $cfg['aufschlag_ct'] / 100.0;   // ct/kWh netto -> EUR/kWh netto
    $rows = array();
    $dateien = 0;
    foreach (array(strtotime('today 00:00'), strtotime('tomorrow 00:00')) as $startTs) {
        // NUR LESEN. Der Abruf bei aWATTar geschieht ausschliesslich im Cron (marstek_spot_fetch()).
        $cache = marstek_tmpdir() . '/spot_' . date('Ymd', $startTs) . '.cache';
        if (!is_file($cache)) {
            continue;
        }
        $dateien++;
        $d = @json_decode((string) @file_get_contents($cache), true);
        if (isset($d['data']) && is_array($d['data'])) {
            $rows = array_merge($rows, $d['data']);
        }
    }
    if ($dateien === 0) {
        return null;
    }
    $roh = array();
    $schritt = 3600;
    foreach ($rows as $r) {
        if (!isset($r['start_timestamp'], $r['marketprice']) || !is_numeric($r['marketprice'])) { continue; }
        $ts = (int) ($r['start_timestamp'] / 1000);
        $roh[$ts] = (float) $r['marketprice'];   // EUR/MWh netto
        if (isset($r['end_timestamp'])) {
            $s = (int) (($r['end_timestamp'] - $r['start_timestamp']) / 1000);
            if ($s > 0 && $s < $schritt) { $schritt = $s; }
        }
    }
    ksort($roh);
    $summe = array();
    $zahl = array();
    foreach ($roh as $ts => $p) {
        $h = $ts - ($ts % 3600);
        if (!isset($summe[$h])) { $summe[$h] = 0.0; $zahl[$h] = 0; }
        $summe[$h] += $p;
        $zahl[$h]++;
    }
    $out = array();
    foreach ($summe as $h => $s) {
        $out[$h] = round(($s / max(1, $zahl[$h]) / 1000 + $aufschlag) * $vat, 5);   // -> EUR/kWh inkl. USt
    }
    ksort($out);
    if (!empty($GLOBALS['marstek_ist_takt'])) {
        $sf = marstek_tmpdir() . '/spot_schritt';
        if (!is_file($sf) || (string) @file_get_contents($sf) !== (string) $schritt) {
            @file_put_contents($sf, (string) $schritt);
        }
        marstek_log_if_changed('spot_schritt', $schritt < 3600
            ? 'aWATTar liefert ' . $schritt . '-Sekunden-Werte - zu Stundenmitteln zusammengefasst.'
            : 'aWATTar liefert Stundenwerte.', 'schritt:' . $schritt);
    }
    return $out;
}

/**
 * Der Rechenteil der Rangbildung (aus marstek_ranks_ermitteln() bis 1.1.26, unveraendert): Liste ts => EUR/kWh,
 * rollendes 24-Stunden-Fenster ab der laufenden vollen Stunde. $liste null = noch keine Preise (errc 1).
 */
function marstek_ranks_aus_liste($liste, $now)
{
    // Gruppe 1 (1.1.25, Entwurf mv 2.3 c, E7): ohne Daten -1 statt 0 - 0 EUR/kWh ist ein moeglicher Preis. Bei
    // errc 2 ist CURP echt (unten); RANK/RANKD 99, HBIS/HBISMAX -1 und N 0 bleiben.
    $leer = array('ok' => 0, 'n' => 0, 'rank' => 99, 'rankd' => 99, 'curp' => -1, 'neg' => 0,
                  'minp' => -1, 'maxp' => -1, 'spread' => -1, 'nextp' => -1,
                  'hbis' => -1, 'hbismax' => -1, 'errc' => 1, 'list' => array());
    if ($liste === null) {
        return $leer;                       // errc 1: noch gar keine Preise geholt
    }
    $now = (int) $now;
    $hstart = $now - ($now % 3600); $list = array(); $cur = null;
    foreach ($liste as $ts => $pr) {
        $ts = (int) $ts;
        if ($ts < $hstart || $ts >= $hstart + 24 * 3600) {
            continue;
        }
        $list[$ts] = $pr;
        if ($ts == $hstart) {
            $cur = $pr;
        }
    }
    if ($cur === null) {
        $leer['errc'] = 3;                  // Preise da, aber nicht fuer die laufende Stunde
        return $leer;
    }
    if (count($list) < 6) {
        $leer['errc'] = 2;                  // Fenster zu kurz - die Preise fuer morgen fehlen
        $leer['curp'] = $cur;
        $leer['neg'] = $cur < 0 ? 1 : 0;
        return $leer;
    }
    ksort($list);
    $vals = array_values($list);
    sort($vals);
    $rank = 1;
    foreach ($vals as $v) {
        if ($v < $cur) {
            $rank++;
        }
    }
    $minp = $vals[0];
    $maxp = $vals[count($vals) - 1];
    // Stunden bis zum Tiefst- bzw. Hoechstpreis. 0 heisst: das ist jetzt.
    $hbis = -1; $hbismax = -1;
    foreach ($list as $ts => $pr) {
        if ($hbis < 0 && $pr === $minp) { $hbis = (int) round(($ts - $hstart) / 3600); }
        if ($hbismax < 0 && $pr === $maxp) { $hbismax = (int) round(($ts - $hstart) / 3600); }
    }
    $nextp = isset($list[$hstart + 3600]) ? $list[$hstart + 3600] : $cur;
    return array('ok' => 1, 'n' => count($vals), 'rank' => $rank, 'rankd' => count($vals) + 1 - $rank,
                 'curp' => $cur, 'neg' => $cur < 0 ? 1 : 0,
                 'minp' => $minp, 'maxp' => $maxp, 'spread' => round($maxp - $minp, 5),
                 'nextp' => $nextp, 'hbis' => $hbis, 'hbismax' => $hbismax, 'errc' => 0,
                 'list' => $list);
}

/* ---------------- V2: Urlaub aus dem Kalender ---------------- */

/** Lage der Urlaubsregel (Entwurf mv_urlaub_lage_g22(), probe_v2 U1-U12): aus | urlaub | kein_urlaub | schweigt.
 *  urlaub nur bei Zaehler binnen 120 s live gewechselt, datum = heute (Europe/Berlin) und heute/urlaub = "1". */
function marstek_urlaub_lage($cfg = null, $c = null, $jetzt = null)
{
    /* 1.1.39 (E3): die Urlaubslage, wie sie wirkt - die des Kalenders (marstek_urlaub_lage_kalender(), bis 1.1.38 diese
     * Funktion), und mit dem Haken haus_abwesend_ein auch eine lange Abwesenheit (haus/anwesenheit/jemand = 0 seit
     * mindestens abwesend_stunden). Ohne den Haken genau die Lage des Kalenders. */
    if ($cfg === null) { $cfg = marstek_config(false); }
    $lage = marstek_urlaub_lage_kalender($cfg, $c, $jetzt);
    if ($lage !== 'urlaub' && !empty($cfg['haus_abwesend_ein'])) {
        $a = marstek_abwesend_lage($cfg, $c, $jetzt);
        if ($a['lage'] === 'abwesend') { return 'urlaub'; }
    }
    return $lage;
}

/** Die Urlaubslage des Kalenders allein (bis 1.1.38 marstek_urlaub_lage()). */
function marstek_urlaub_lage_kalender($cfg = null, $c = null, $jetzt = null)
{
    if ($cfg === null) { $cfg = marstek_config(false); }
    if (empty($cfg['haus_urlaub_ein'])) { return 'aus'; }
    if ($c === null) { $c = marstek_haus_quellen(); }
    if ($jetzt === null) { $jetzt = time(); }
    if (!marstek_haus_frisch($c, 'kalender', $jetzt)) { return 'schweigt'; }
    $w = (isset($c['kalender']['werte']) && is_array($c['kalender']['werte'])) ? $c['kalender']['werte'] : array();
    if (!isset($w['datum']) || (string) $w['datum'] !== date('Ymd', $jetzt)) { return 'schweigt'; }
    $u = isset($w['heute/urlaub']) ? (string) $w['heute/urlaub'] : '';
    return $u === '1' ? 'urlaub' : ($u === '0' ? 'kein_urlaub' : 'schweigt');
}

/** Der Wert fuer <praefix>/urlaub: 1 = Urlaubsregel wirkt, 0 = kein Urlaub, -1 = Haken aus oder Kalender schweigt. */
function marstek_urlaub_wert($lage)
{
    return $lage === 'urlaub' ? 1 : ($lage === 'kein_urlaub' ? 0 : -1);
}

/** Der Ladezustand eines Speichers nur, wenn er frisch gemessen ist (je Feld <= 900 s wie marstek_schutz_pruefen());
 *  sonst null - ohne frischen Messwert wird nicht begrenzt (U10). */
function marstek_soc_frisch($dev)
{
    $cache = marstek_tmpdir() . '/status_dev' . (int) $dev . '.json';
    $st = is_file($cache) ? json_decode((string) @file_get_contents($cache), true) : null;
    if (!is_array($st) || empty($st['mess']) || !isset($st['soc']) || !is_numeric($st['soc'])) {
        return null;
    }
    $fz = isset($st['feldzeit']) && is_array($st['feldzeit']) ? $st['feldzeit'] : array();
    $t = array_key_exists('soc', $fz) ? (int) $fz['soc'] : (int) $st['mess'];
    return ($t > 0 && time() - $t <= 900) ? (float) $st['soc'] : null;
}

/**
 * Urlaubsfenster (E-E4): '' frei, sonst URLAUB_SOC_MAX (Laden ab urlaub_soc_max) bzw. URLAUB_SOC_MIN (Entladen bis
 * urlaub_soc_min). Der Aufrufer (marstek_set_passive()) BEGRENZT dann auf 0 W - angenommen, nicht abgelehnt: eine
 * Ablehnung liesse marstek_sollalter wachsen, und das Musterprojekt meldete nach 10 min "Sollwert fehlt" (#44/#45).
 * Unabhaengig von schutz_ein. Ohne frischen SOC keine Begrenzung.
 */
function marstek_urlaub_grenze($p, $dev, $cfg = null, $lage = null, $soc = false)
{
    $p = (int) $p;
    if ($p === 0) { return ''; }
    if ($cfg === null) { $cfg = marstek_config(false); }
    if ($lage === null) { $lage = marstek_urlaub_lage($cfg); }
    if ($lage !== 'urlaub') { return ''; }
    if ($soc === false) { $soc = marstek_soc_frisch($dev); }
    if ($soc === null) { return ''; }
    $min = isset($cfg['urlaub_soc_min']) ? (float) $cfg['urlaub_soc_min'] : 20.0;
    $max = isset($cfg['urlaub_soc_max']) ? (float) $cfg['urlaub_soc_max'] : 80.0;
    if ($p > 0 && $soc >= $max) { return 'URLAUB_SOC_MAX'; }
    if ($p < 0 && $soc <= $min) { return 'URLAUB_SOC_MIN'; }
    return '';
}

/** Die letzte Begrenzung durch das Urlaubsfenster merken (Reiter Test "letzte Begrenzung"). */
function marstek_urlaub_begrenzung_merken($dev, $p, $grund)
{
    marstek_write_json(marstek_tmpdir() . '/urlaub_letzte.json',
        array('zeit' => time(), 'dev' => (int) $dev, 'p' => (int) $p, 'grund' => (string) $grund));
    marstek_log_if_changed('urlaub_dev' . (int) $dev, 'Urlaubsregel: Sollwert p=' . (int) $p . ' auf 0 W begrenzt ('
        . $grund . ').', $grund);
}

/** <praefix>/urlaub an Loxone (retained, Aenderungsfilter wie die Zustaende), nur mit "Werte ueber MQTT". */
function marstek_mqtt_publish_urlaub($wert)
{
    $cfg = marstek_config();
    if (empty($cfg['mqtt_enabled'])) {
        return;
    }
    marstek_mqtt_senden_bei_aenderung(array('urlaub' => (int) $wert), marstek_mqtt_prefix(1), 'urlaub');
}

/* ---------------- 1.1.39 (E1): PV-Prognose aus haus/pv fuer die aWATTar-Kopplung ---------------- */

/**
 * Lage der PV-Bremse (ab Werk aus, Haken pv_haus_ein): aus | schweigt | ohne_prognose | datum | ungueltig | genug |
 * zu_wenig, dazu der verglichene Ertrag ('kwh'), welcher Wert es war ('wert') und die Schwelle. Anbieter Weatherdata
 * (Regeln/07, haus/pv): gilt nur, solange sich haus/pv/zaehler/weatherdata binnen 120 s aendert, haus/pv/ok zuletzt 1
 * war und haus/pv/datum heute ist (dieselben drei Fragen wie die Fensterbilanz 0.12.37). Verglichen wird der Ertrag
 * des kommenden Tages: vor 12 Uhr der Rest von heute (heute_rest_kwh), ab 12 Uhr der morgige (morgen_kwh). -1 oder
 * eine Nicht-Zahl heisst ohne Aussage - dann wird nicht gebremst.
 */
function marstek_pv_lage($cfg = null, $c = null, $jetzt = null)
{
    if ($cfg === null) { $cfg = marstek_config(false); }
    $aus = array('lage' => 'aus', 'kwh' => null, 'wert' => '',
                 'schwelle' => isset($cfg['pv_schwelle_kwh']) ? (int) $cfg['pv_schwelle_kwh'] : 10);
    if (empty($cfg['pv_haus_ein'])) { return $aus; }
    if ($c === null) { $c = marstek_haus_quellen(); }
    if ($jetzt === null) { $jetzt = time(); }
    if (!marstek_haus_frisch($c, 'pv', $jetzt)) { $aus['lage'] = 'schweigt'; return $aus; }
    $w = (isset($c['pv']['werte']) && is_array($c['pv']['werte'])) ? $c['pv']['werte'] : array();
    if (!isset($w['ok']) || trim((string) $w['ok']) !== '1') { $aus['lage'] = 'ohne_prognose'; return $aus; }
    if (!isset($w['datum']) || trim((string) $w['datum']) !== date('Ymd', $jetzt)) { $aus['lage'] = 'datum'; return $aus; }
    $aus['wert'] = ((int) date('G', $jetzt) < 12) ? 'heute_rest_kwh' : 'morgen_kwh';
    $v = isset($w[$aus['wert']]) ? trim((string) $w[$aus['wert']]) : '';
    if (!preg_match('/^\d{1,5}(\.\d{1,3})?\z/', $v)) { $aus['lage'] = 'ungueltig'; return $aus; }
    $aus['kwh'] = (float) $v;
    $aus['lage'] = $aus['kwh'] >= (float) $aus['schwelle'] ? 'genug' : 'zu_wenig';
    return $aus;
}

/* ---------------- 1.1.39 (E2): Entladesperre, solange ein E-Auto laedt (haus/fahrzeug) ---------------- */

/** Die Fahrzeugliste pruefen (Bauart Abfahrts-Assistent 1.6.45 abfahrt_reichweite_liste_pruefen()): kommagetrennt, je
 *  Name ^[a-z0-9_-]{1,40}$, nicht zaehler oder anbieter, keiner doppelt, hoechstens 4; nur Leerraum um die Kommas faellt
 *  weg. Rueckgabe die Namen (leer = array()) oder null mit Grund (Sprachschluessel unter PRUEF und Stelle). */
function marstek_fahrzeug_liste_pruefen($s, &$grund = '')
{
    $grund = '';
    $s = trim((string) $s);
    if ($s === '') { return array(); }
    $aus = array();
    foreach (explode(',', $s) as $i => $n) {
        $n = trim($n);
        if ($n === '') { $grund = 'FAHRZEUG_LEER'; return null; }
        if (!preg_match('/^[a-z0-9_-]{1,40}\z/', $n)) { $grund = 'FAHRZEUG_NAME|' . ($i + 1); return null; }
        if ($n === 'zaehler' || $n === 'anbieter') { $grund = 'FAHRZEUG_RESERVIERT|' . ($i + 1); return null; }
        if (in_array($n, $aus, true)) { $grund = 'FAHRZEUG_DOPPELT|' . ($i + 1); return null; }
        $aus[] = $n;
    }
    if (count($aus) > 4) { $grund = 'MEHR_FAHRZEUGE|4'; return null; }
    return $aus;
}

/** Die eingetragenen Fahrzeuge (eine ungueltige Liste gilt als leer - das Formular hat sie abgewiesen). */
function marstek_fahrzeug_namen(array $cfg)
{
    $g = '';
    $l = marstek_fahrzeug_liste_pruefen(isset($cfg['fahrzeug_namen']) && is_string($cfg['fahrzeug_namen'])
        ? $cfg['fahrzeug_namen'] : '', $g);
    return $l === null ? array() : $l;
}

/** Lage der Entladesperre: aus | kein_fahrzeug | laedt | frei | schweigt, dazu je Fahrzeug laedt | steht | weg |
 *  schweigt | kein_wert. Ein Fahrzeug zaehlt nur, solange sich haus/fahrzeug/<name>/zaehler binnen 120 s aendert
 *  (Regeln/07); es laedt, wenn laedt = 1 und zuhause nicht 0 ist (Bauart Abfahrts-Assistent: zuhause != 0). */
function marstek_fahrzeug_lage($cfg = null, $c = null, $jetzt = null)
{
    if ($cfg === null) { $cfg = marstek_config(false); }
    $aus = array('lage' => 'aus', 'fahrzeuge' => array());
    if (empty($cfg['fahrzeug_sperre_ein'])) { return $aus; }
    $namen = marstek_fahrzeug_namen($cfg);
    if (!$namen) { $aus['lage'] = 'kein_fahrzeug'; return $aus; }
    if ($c === null) { $c = marstek_haus_quellen(); }
    if ($jetzt === null) { $jetzt = time(); }
    $laedt = false;
    $frisch = false;
    foreach ($namen as $n) {
        $q = 'fahrzeug/' . $n;
        if (!marstek_haus_frisch($c, $q, $jetzt)) { $aus['fahrzeuge'][$n] = 'schweigt'; continue; }
        $frisch = true;
        $w = (isset($c[$q]['werte']) && is_array($c[$q]['werte'])) ? $c[$q]['werte'] : array();
        $l = isset($w['laedt']) ? trim((string) $w['laedt']) : '';
        $z = isset($w['zuhause']) ? trim((string) $w['zuhause']) : '';
        if ($l === '1' && $z !== '0') { $aus['fahrzeuge'][$n] = 'laedt'; $laedt = true; }
        elseif ($l === '1') { $aus['fahrzeuge'][$n] = 'weg'; }
        elseif ($l === '0') { $aus['fahrzeuge'][$n] = 'steht'; }
        else { $aus['fahrzeuge'][$n] = 'kein_wert'; }
    }
    $aus['lage'] = $laedt ? 'laedt' : ($frisch ? 'frei' : 'schweigt');
    return $aus;
}

/** Entladesperre (E2): 'FAHRZEUG_LAEDT' fuer einen Entladesollwert, solange ein Fahrzeug laedt; sonst ''. */
function marstek_fahrzeug_grenze($p, $cfg = null, $lage = null)
{
    if ((int) $p >= 0) { return ''; }
    if ($cfg === null) { $cfg = marstek_config(false); }
    if (empty($cfg['fahrzeug_sperre_ein'])) { return ''; }
    if ($lage === null) { $lage = marstek_fahrzeug_lage($cfg); }
    return $lage['lage'] === 'laedt' ? 'FAHRZEUG_LAEDT' : '';
}

/** Die letzte Begrenzung durch die Entladesperre merken (Reiter Test). */
function marstek_fahrzeug_begrenzung_merken($dev, $p, $grund)
{
    marstek_write_json(marstek_tmpdir() . '/fahrzeug_letzte.json',
        array('zeit' => time(), 'dev' => (int) $dev, 'p' => (int) $p, 'grund' => (string) $grund));
    marstek_log_if_changed('fahrzeug_dev' . (int) $dev, 'Entladesperre: Sollwert p=' . (int) $p
        . ' auf 0 W begrenzt (ein E-Auto laedt).', $grund);
}

/* ---------------- 1.1.39 (E3): lange Abwesenheit wie Urlaub (haus/anwesenheit) ---------------- */

/** Den Beginn der Abwesenheit fortschreiben (Leser, nach marstek_haus_merken()): 'weg_seit' entsteht mit der ersten
 *  frischen Meldung jemand = 0 und bleibt, solange sie frisch 0 bleibt; 1, '-', ein anderer Wert oder eine schweigende
 *  Quelle (Zaehler aelter als 120 s, Regeln/07) loeschen ihn - die Zaehlung beginnt dann neu. */
function marstek_abwesend_fortschreiben(array $c, $jetzt)
{
    if (!isset($c['anwesenheit']) || !is_array($c['anwesenheit'])) { return $c; }
    $e = $c['anwesenheit'];
    $j = isset($e['werte']['jemand']) ? trim((string) $e['werte']['jemand']) : '';
    if (marstek_haus_frisch($c, 'anwesenheit', $jetzt) && $j === '0') {
        if (empty($e['weg_seit']) || (int) $e['weg_seit'] > (int) $jetzt) { $e['weg_seit'] = (int) $jetzt; }
    } else {
        unset($e['weg_seit']);
    }
    $c['anwesenheit'] = $e;
    return $c;
}

/** Lage der Abwesenheit: aus | schweigt | da | weg_kurz | abwesend, dazu 'seit' (Beginn, 0 unbekannt) und 'stunden'.
 *  abwesend nur bei frischem Zaehler, jemand = 0 und mindestens abwesend_stunden seit dem Beginn. */
function marstek_abwesend_lage($cfg = null, $c = null, $jetzt = null)
{
    if ($cfg === null) { $cfg = marstek_config(false); }
    $aus = array('lage' => 'aus', 'seit' => 0,
                 'stunden' => isset($cfg['abwesend_stunden']) ? (int) $cfg['abwesend_stunden'] : 24);
    if (empty($cfg['haus_abwesend_ein'])) { return $aus; }
    if ($c === null) { $c = marstek_haus_quellen(); }
    if ($jetzt === null) { $jetzt = time(); }
    if (!marstek_haus_frisch($c, 'anwesenheit', $jetzt)) { $aus['lage'] = 'schweigt'; return $aus; }
    $j = isset($c['anwesenheit']['werte']['jemand']) ? trim((string) $c['anwesenheit']['werte']['jemand']) : '';
    if ($j === '1') { $aus['lage'] = 'da'; return $aus; }
    if ($j !== '0') { $aus['lage'] = 'schweigt'; return $aus; }
    $seit = isset($c['anwesenheit']['weg_seit']) ? (int) $c['anwesenheit']['weg_seit'] : 0;
    if ($seit <= 0 || $seit > (int) $jetzt) { $aus['lage'] = 'weg_kurz'; return $aus; }
    $aus['seit'] = $seit;
    $aus['lage'] = ((int) $jetzt - $seit >= $aus['stunden'] * 3600) ? 'abwesend' : 'weg_kurz';
    return $aus;
}

/* ---------------- V5: Anbieter haus/speicher ---------------- */

/**
 * Die Werte fuer haus/speicher/* (EINE Stelle fuer Senden, Reiter Test und Selbstpruefung; Entwurf
 * mv_haus_speicher_werte_g22(), Probe probe_v5 S1-S6). Ohne Aussage alle vier -1: ein eingetragener Speicher
 * antwortet nicht oder seine Messung ist aelter als 180 s (marstek_summe() mit marstek_ok_nach_alter()), kein
 * Speicher eingetragen. Ein Speicher: dessen SOC auch ohne eingetragene Kapazitaet (N5). leistung = Betrag der
 * Summe, richtung 1 laedt, 0 ruht (|P| <= 20 W), 2 entlaedt (N6: die Summe verdeckt Umladen zwischen Speichern).
 */
function marstek_haus_speicher_werte($s = null)
{
    if ($s === null) {
        $s = marstek_ok_nach_alter('summe', marstek_summe());
    }
    $leer = array('soc' => -1, 'kwh' => -1, 'leistung' => -1, 'richtung' => -1);
    if (empty($s['ok'])) { return $leer; }
    $soc = (float) $s['soc'];
    if ((int) $s['n'] === 1 && $soc < 0) {
        $soc = -1;
        foreach (array_keys(marstek_devices()) as $n) {
            $cache = marstek_tmpdir() . '/status_dev' . (int) $n . '.json';
            $st = is_file($cache) ? json_decode((string) @file_get_contents($cache), true) : null;
            if (is_array($st) && isset($st['soc']) && is_numeric($st['soc'])) {
                $soc = round((float) $st['soc'], 1);
            }
        }
    }
    $b = (int) $s['batp'];
    return array('soc' => $soc, 'kwh' => (float) $s['restkwh'], 'leistung' => abs($b),
                 'richtung' => $b > 20 ? 1 : ($b < -20 ? 2 : 0));
}

/** Die vier WERT-Themen von haus/speicher (zaehler ist nicht retained). Seit dem Nachzug Anbieterregel (1.1.28) kommt
 *  haus/speicher/anbieter dazu - die Abraeumliste ist marstek_haus_speicher_retained(); diese Liste bleibt die der
 *  Werte (Selbsttest "V5: Themen = Werte"). */
function marstek_haus_speicher_themen()
{
    return array('haus/speicher/soc', 'haus/speicher/kwh', 'haus/speicher/leistung', 'haus/speicher/richtung');
}

/** Die fuenf retained Themen von haus/speicher (Nachzug Anbieterregel 1.1.28: die vier Werte + anbieter) - EINE Liste
 *  fuer Abraeumen und Deinstallation. */
function marstek_haus_speicher_retained()
{
    return array_merge(marstek_haus_speicher_themen(), array('haus/speicher/anbieter'));
}

/**
 * Anbieterteil im Minutenlauf (NACH marstek_herzschlag(); Entwurf 2.6): nur mit haus_speicher_ein UND mqtt_enabled,
 * seit dem Nachzug Anbieterregel (1.1.28) nur als Rolle "anbieter" (hanb_lage(), Name marstekvenus in
 * haus/speicher/anbieter).
 * Nur geaenderte Themen (Merker haus_letzte.json, geschrieben NUR nach einer Sitzung mit Lage ok), zaehler (=
 * status/zaehler) in jeder Sitzung, Vollversand ohne Merker (Neustart, Update), nach dem Einschalten (Speichern
 * loescht den Merker) und alle 30 Minuten. Nach der ersten erfolgreichen Sitzung liegt die Merkdatei
 * data/plugins/<ordner>.haus_frueher (neben dem Ordner) - nur dann raeumt diese Installation spaeter ab.
 */
function marstek_haus_anbieter(array $cfg, $zaehler)
{
    if (empty($cfg['haus_speicher_ein']) || empty($cfg['mqtt_enabled'])) {
        /* Nachzug Anbieterregel (1.1.28): die Rolle wird "aus" (ein "abgeloest" bleibt stehen - es verbietet das
         * Abraeumen weiter). Abgeraeumt wird hier wie bisher nicht (das tun Speichern, Zurueckspielen, Deinstallation). */
        $z_aus = marstek_haus_regel_zustand($cfg);
        if ($z_aus['rolle'] !== 'aus') {
            marstek_haus_regel_setzen(array('rolle' => 'aus', 'grund' => $z_aus['grund'] === 'abgeloest' ? 'abgeloest' : '',
                                            'fremd' => '', 'seit' => time()));
        }
        return null;
    }
    $tmp = marstek_tmpdir();
    /* Nachzug Anbieterregel (1.1.28): die Regel (hanb_lage()) entscheidet nach dem Stand des Lesers (Quelle
     * 'speicher' in haus_quellen.json), ob diese Installation sendet. Wartet sie, geht NICHTS hinaus (auch kein
     * Zaehler); wurde sie abgeloest, faellt die Merkdatei "war Anbieter" - die Themen gehoeren dem neuen, beim
     * Ausschalten und bei der Deinstallation bleibt alles stehen. */
    $jetzt = time();
    $z = hanb_lage(MARSTEK_HAUS_NAME, marstek_haus_speicher_quelle(), marstek_haus_regel_zustand($cfg), $jetzt);
    marstek_haus_regel_setzen($z);
    if ($z['rolle'] !== 'anbieter') {
        @unlink($tmp . '/haus_letzte.json');
        $p = marstek_paths();
        if ($z['grund'] === 'abgeloest' && $p['haus_frueher'] !== '' && is_file($p['haus_frueher'])) {
            @unlink($p['haus_frueher']);
            marstek_log('Haus-Thema haus/speicher: abgeloest durch ' . $z['fremd']
                . ' - Merkdatei "war Anbieter" entfernt; abgeraeumt wird nichts.');
        }
        marstek_write_atomic($tmp . '/haus_anbieter.json', json_encode(array('zeit' => $jetzt, 'lage' => 'wartet',
            'werte' => array(), 'gesendet' => 0)), 0600);
        return null;
    }
    $w = marstek_haus_speicher_werte();
    $fmt = array('soc' => sprintf('%.1F', $w['soc']), 'kwh' => sprintf('%.2F', $w['kwh']),
                 'leistung' => (string) (int) $w['leistung'], 'richtung' => (string) (int) $w['richtung']);
    if ((float) $w['soc'] < 0) { $fmt['soc'] = '-1'; }
    if ((float) $w['kwh'] < 0) { $fmt['kwh'] = '-1'; }
    // Nachzug Anbieterregel (1.1.28): der eigene Name, retained, IMMER (auch ohne Werte) - im Vollversand und nach
    // einem Wechsel (der Merker haus_letzte.json kennt ihn bis 1.1.27 nicht -> der erste Lauf sendet ihn).
    $fmt['anbieter'] = MARSTEK_HAUS_NAME;
    $mf = $tmp . '/haus_letzte.json';
    $m = is_file($mf) ? json_decode((string) @file_get_contents($mf), true) : null;
    $voll = !is_array($m) || !isset($m['voll']) || (int) $m['voll'] > time() || time() - (int) $m['voll'] >= 1800;
    $senden = array('haus/speicher/zaehler' => array((string) ((int) $zaehler % 1000), false));
    foreach ($fmt as $k => $v) {
        if ($voll || !isset($m['werte'][$k]) || (string) $m['werte'][$k] !== $v) {
            $senden['haus/speicher/' . $k] = array($v, true);
        }
    }
    $erg = marstek_haus_sitzung($senden, array(), array(), 0);
    if ($erg['lage'] === 'ok') {
        marstek_write_atomic($mf, json_encode(array('werte' => $fmt,
            'voll' => $voll ? time() : (int) $m['voll'], 'zeit' => time())), 0600);
        $p = marstek_paths();
        if ($p['haus_frueher'] !== '' && !is_file($p['haus_frueher'])) {
            @file_put_contents($p['haus_frueher'], date('Y-m-d H:i:s') . " Anbieter haus/speicher\n");
        }
        marstek_log_if_changed('haus_anbieter', 'Haus-Thema haus/speicher: Sitzung am Broker in Ordnung.', 'ok');
    } else {
        marstek_log_if_changed('haus_anbieter', 'Haus-Thema haus/speicher: Sitzung am Broker gescheitert ('
            . $erg['lage'] . ') - naechster Versuch im naechsten Lauf.', $erg['lage']);
    }
    marstek_write_atomic($tmp . '/haus_anbieter.json', json_encode(array('zeit' => time(), 'lage' => $erg['lage'],
        'werte' => $fmt, 'gesendet' => (int) $erg['gesendet'])), 0600);
    return $erg;
}

/**
 * haus/speicher abraeumen (Haken aus, MQTT aus, Zurueckspielen mit Haken oder MQTT aus, Deinstallation; Abschrift
 * fer_haus_leeren() Ferien 1.2.28): leere retained Nutzlast fuer die fuenf retained Themen (seit 1.1.28 mit
 * anbieter, marstek_haus_speicher_retained()) ueber die Haus-Sitzung, danach Ruecklesen der genauen Namen
 * (marstek_mqtt_behalten_liste()), hoechstens $runden Runden. NUR, wenn diese Installation abraeumen darf
 * (hanb_darf_abraeumen(): Anbieter, oder Rolle aus mit Merkdatei - nie abgeloest, nie wartend). $cfg ist der Stand
 * VOR einem Wechsel (fuer den Bestand ohne Zustandsdatei). Rueckgabe: nie_anbieter | nichts | geleert | rest |
 * nicht_nachgelesen | kein_broker. Nach nichts/geleert faellt die Merkdatei; die Rolle ist danach "aus".
 */
function marstek_haus_speicher_abraeumen($cfg = null, $runden = 3)
{
    if ($cfg === null) { $cfg = marstek_config(false); }
    $p = marstek_paths();
    $frueher = $p['haus_frueher'] !== '' && is_file($p['haus_frueher']);
    /* Nachzug Anbieterregel (1.1.28) - KERNBEFUND: bis 1.1.27 genuegte "Haken an ODER Merkdatei"; eine Installation,
     * die laengst nicht mehr sendete (ein anderer Speicher war Anbieter), raeumte beim Ausschalten oder Deinstallieren
     * dessen Themen ab. Jetzt entscheidet hanb_darf_abraeumen() nach der Rolle. */
    $z = marstek_haus_regel_zustand($cfg);
    if (!hanb_darf_abraeumen($z, $frueher)) {
        if ($z['rolle'] !== 'aus') {
            marstek_haus_regel_setzen(array('rolle' => 'aus', 'grund' => $z['grund'] === 'abgeloest' ? 'abgeloest' : '',
                                            'fremd' => '', 'seit' => time()));
        }
        if ($frueher && $z['grund'] === 'abgeloest') { @unlink($p['haus_frueher']); }
        marstek_log('Haus-Thema haus/speicher abraeumen: nicht Anbieter (' . $z['rolle']
            . ($z['grund'] !== '' ? '/' . $z['grund'] : '') . ') - die Themen bleiben stehen.');
        return 'nie_anbieter';
    }
    marstek_haus_regel_setzen(array('rolle' => 'aus', 'grund' => '', 'fremd' => '', 'seit' => time()));
    $offen = marstek_haus_speicher_retained();
    $f = marstek_mqtt_behalten_liste($offen);
    $zustand = 'kein_broker';
    if ($f['lage'] === 'ok' && !$f['belegt']) {
        $zustand = 'nichts';
    } else {
        if ($f['lage'] === 'ok') { $offen = array_keys($f['belegt']); }
        for ($r = 1; $r <= max(1, (int) $runden); $r++) {
            $senden = array();
            foreach ($offen as $t) { $senden[$t] = array('', true); }
            $e = marstek_haus_sitzung($senden, array(), array(), 0);
            if ($e['lage'] !== 'ok') { $zustand = 'kein_broker'; continue; }
            usleep(300000);
            $f = marstek_mqtt_behalten_liste($offen);
            if ($f['lage'] !== 'ok') { $zustand = 'nicht_nachgelesen'; continue; }
            if (!$f['belegt']) { $zustand = 'geleert'; break; }
            $offen = array_keys($f['belegt']);
            $zustand = 'rest';
        }
    }
    @unlink(marstek_tmpdir() . '/haus_letzte.json');
    if (($zustand === 'geleert' || $zustand === 'nichts') && $frueher) {
        @unlink($p['haus_frueher']);
    }
    marstek_log('Haus-Thema haus/speicher abraeumen: ' . $zustand . '.');
    return $zustand;
}

/** Der Satz zum Abraeumen fuer Oberflaeche und Protokoll. */
function marstek_haus_abraeumen_text($zustand)
{
    $k = array('nichts' => 'HAUS.RAEUMEN_NICHTS', 'geleert' => 'HAUS.RAEUMEN_GELEERT', 'rest' => 'HAUS.RAEUMEN_REST',
               'nicht_nachgelesen' => 'HAUS.RAEUMEN_UNKLAR', 'kein_broker' => 'HAUS.RAEUMEN_KEIN_BROKER',
               'nie_anbieter' => 'HAUS.RAEUMEN_NIE');
    return marstek_t(isset($k[$zustand]) ? $k[$zustand] : 'HAUS.RAEUMEN_UNKLAR');
}

/** Deinstallation (cron.php --mqtt-leeren, nach marstek_mqtt_leeren()): haus/speicher abraeumen, nur als Anbieter. */
function marstek_haus_deinstallation()
{
    $z = marstek_haus_speicher_abraeumen(marstek_config(false));
    if ($z === 'nie_anbieter') {
        echo '<INFO> haus/speicher: diese Installation ist nicht Anbieter (oder wurde abgeloest) - fremde Themen bleiben unberuehrt.' . "\n";
    } elseif ($z === 'geleert' || $z === 'nichts') {
        echo '<OK> haus/speicher: ' . ($z === 'geleert' ? 'fuenf Themen geleert' : 'nichts zurueckbehalten')
           . ' (Ruecklesen leer).' . "\n";
    } else {
        echo '<WARNING> haus/speicher: ' . $z . ' - was stehen bleibt, laesst sich mit mosquitto_pub -r -n -t '
           . '<thema> von Hand loeschen.' . "\n";
    }
    return $z;
}

/* ---------- Nachzug Anbieterregel (1.1.28, 29.10.2026; Regeln/07 Nr. 15, Stueck haus_anbieter.php) ----------
 * Muster: zd_haus_*() aus Zendure SolarFlow 0.9.38, spot_haus_*() aus Spotpreis aWATTar 1.2.40. Nur EIN Speicher-Plugin
 * im Haus sendet haus/speicher: diese Installation beginnt von selbst nur, wenn niemand Anspruch erhebt und kein
 * Zaehler lebt; der Knopf "Diese Installation soll Anbieter sein" uebernimmt; abgeloest hoert sie selbst auf und
 * raeumt nichts ab. Bis 1.1.27 sendete Marstek ohne Namen (Zendure 0.9.38 sah es als "bestand" und wich). */

/** Der eigene Name in haus/speicher/anbieter (der Ordnername der Linie; Zendure nennt sich 'zendure'). */
if (!defined('MARSTEK_HAUS_NAME')) {
    define('MARSTEK_HAUS_NAME', 'marstekvenus');
}

/**
 * Der Zustand der Anbieterregel: data/plugins/<ordner>/haus_anbieterregel.json. ACHTUNG Namensnaehe: die Datei
 * tmp/haus_anbieter.json (/tmp/marstekvenus) ist seit 1.1.27 die SITZUNGSABLAGE des Anbieterteils (Reiter Test) und
 * bleibt es - deshalb heisst der Zustand anders. Der Datenordner faellt bei jedem Update (purge_installation):
 * preupgrade.sh sichert die Datei in die Update-Sicherung, postupgrade.sh holt sie zurueck. '' ohne Wurzel.
 */
function marstek_haus_regel_datei()
{
    $p = marstek_paths();
    return $p['data_alt'] !== '' ? $p['data_alt'] . '/haus_anbieterregel.json' : '';
}

/**
 * Der Zustand (hanb_zustand()). Bestand: ohne Zustandsdatei, mit der Merkdatei "war Anbieter" (.haus_frueher) und mit
 * Haken und MQTT an (in $cfg, sonst der gespeicherten Konfiguration) bleibt eine Installation, die bis 1.1.27 Anbieter
 * war, Anbieter (Rolle anbieter, Grund eigen) - sie sendete bis dahin OHNE Namen, und ihr eigener lebender Zaehler
 * saehe sonst aus wie ein fremder Bestandsanbieter ("bestand"): sie hoerte auf. Der erste Lauf schreibt die Datei.
 */
function marstek_haus_regel_zustand($cfg = null)
{
    $f = marstek_haus_regel_datei();
    $d = ($f !== '' && is_file($f)) ? json_decode((string) @file_get_contents($f), true) : null;
    if (!is_array($d)) {
        if (!is_array($cfg)) { $cfg = marstek_config(false); }
        $p = marstek_paths();
        if ($p['haus_frueher'] !== '' && is_file($p['haus_frueher'])
                && !empty($cfg['haus_speicher_ein']) && !empty($cfg['mqtt_enabled'])) {
            return hanb_zustand(array('rolle' => 'anbieter', 'grund' => 'eigen'));
        }
        $d = array();
    }
    return hanb_zustand($d);
}

/** Den Zustand ablegen (0600); ein Wechsel von Rolle, Grund oder fremdem Namen geht einmal ins Protokoll. */
function marstek_haus_regel_setzen(array $z)
{
    $f = marstek_haus_regel_datei();
    if ($f === '') { return false; }
    $alt = marstek_haus_regel_zustand();
    $z = hanb_zustand($z);
    if ($alt['rolle'] !== $z['rolle'] || $alt['grund'] !== $z['grund'] || $alt['fremd'] !== $z['fremd']) {
        marstek_log('Haus-Thema haus/speicher: Rolle ' . $z['rolle'] . ($z['grund'] !== '' ? ' (' . $z['grund'] . ')' : '')
            . ($z['fremd'] !== '' ? ', Anbieter ' . $z['fremd'] : '') . '.');
    }
    if (!is_dir(dirname($f))) { @mkdir(dirname($f), 0775, true); }
    return marstek_write_atomic($f, json_encode($z), 0600);
}

/** Liest der Leser die Quelle 'speicher' (haus/speicher/anbieter + zaehler)? Nur mit dem Haken "Speicherstand an andere
 *  Plugins geben" UND MQTT - fuer haus/speicher ist Marstek nur Anbieter, kein Abnehmer. */
function marstek_haus_speicher_lesen_ein(array $cfg)
{
    return !empty($cfg['haus_speicher_ein']) && !empty($cfg['mqtt_enabled']);
}

/** Der Eintrag der Quelle 'speicher' aus dem Stand des Lesers (hanb_merken()) oder array(). */
function marstek_haus_speicher_quelle($c = null)
{
    if (!is_array($c)) { $c = marstek_haus_quellen(); }
    return (isset($c['speicher']) && is_array($c['speicher'])) ? $c['speicher'] : array();
}

/**
 * Der Knopf "Diese Installation soll Anbieter sein": schreibt EINMAL haus/speicher/anbieter = marstekvenus (retained)
 * und setzt die Rolle anbieter/gewaehlt; der naechste Minutenlauf sendet den vollen Satz. Der bisherige Anbieter hoert
 * mit seinem naechsten Lauf selbst auf, wenn er die Regel kennt (Zendure SolarFlow ab 0.9.38) - eine zweite
 * Marstek-Installation bis 1.1.27 kennt sie nicht: dort den Haken ausschalten. Rueckgabe array(Meldung, ok|warn).
 */
function marstek_haus_waehlen(array $cfg)
{
    if (!marstek_haus_speicher_lesen_ein($cfg)) {
        return array(marstek_t('HAUS.W_ERST_HAKEN'), 'warn');
    }
    list($z, $hinweis) = hanb_waehlen(MARSTEK_HAUS_NAME, marstek_haus_speicher_quelle(), time());
    $r = marstek_haus_sitzung(array('haus/speicher/anbieter' => array(MARSTEK_HAUS_NAME, true)), array(), array(), 0);
    if ($r['lage'] !== 'ok' || $r['gesendet'] < 1) {
        return array(sprintf(marstek_t('HAUS.W_BROKER'), marstek_t('HAUS.G_' . ($r['lage'] === 'ok' ? 'KEIN_BROKER' : strtoupper((string) $r['lage'])))), 'warn');
    }
    marstek_haus_regel_setzen($z);
    @unlink(marstek_tmpdir() . '/haus_letzte.json');
    $m = sprintf(marstek_t('HAUS.W_OK'), $z['fremd'] !== '' ? $z['fremd'] : '-');
    if ($hinweis === 'fremd_lebt') { return array($m . ' ' . sprintf(marstek_t('HAUS.W_FREMD_LEBT'), $z['fremd']), 'warn'); }
    if ($hinweis === 'bestand') { return array($m . ' ' . marstek_t('HAUS.W_BESTAND'), 'warn'); }
    return array($m, 'ok');
}

/**
 * Die Lage der Regel als Satz mit Ampel in der Form von mv_pruefzeile(): array(true|false|null, Text). Gruen nur als
 * Anbieter mit Grund frei/eigen/gewaehlt; wartet die Installation bewusst, ist das ein Punkt (null), kein Kreuz - rot
 * nur "fremd_schweigt" und "veraltet" (dort muss jemand hinsehen). Die Schluessel stehen woertlich (Pruefwerkzeuge).
 */
function marstek_haus_rolle_zeile(array $z)
{
    $z = hanb_zustand($z);
    $f = $z['fremd'] !== '' ? $z['fremd'] : '-';
    $g = $z['grund'] !== '' ? $z['grund'] : ($z['rolle'] === 'anbieter' ? 'frei' : 'pruefe');
    if ($g === 'fremd_lebt') {
        $t = sprintf(marstek_t('HAUS.A_FREMD_LEBT'), $f);
    } elseif ($g === 'fremd_schweigt') {
        $t = sprintf(marstek_t('HAUS.A_FREMD_SCHWEIGT'), $f);
    } elseif ($g === 'abgeloest') {
        $t = sprintf(marstek_t('HAUS.A_ABGELOEST'), $f);
    } else {
        $k = array('frei' => 'HAUS.A_FREI', 'eigen' => 'HAUS.A_EIGEN', 'gewaehlt' => 'HAUS.A_GEWAEHLT',
                   'pruefe' => 'HAUS.A_PRUEFE', 'bestand' => 'HAUS.A_BESTAND', 'veraltet' => 'HAUS.A_VERALTET');
        $t = marstek_t(isset($k[$g]) ? $k[$g] : 'HAUS.A_PRUEFE');
    }
    if ($z['rolle'] === 'anbieter') {
        return array(hanb_ampel($z) === 1, $t);
    }
    return array(in_array($g, array('fremd_schweigt', 'veraltet'), true) ? false : null, $t);
}

/** Ein Alter fuer die Zeilen des Reiters Test. */
function marstek_haus_alter($sek)
{
    $sek = max(0, (int) $sek);
    return $sek < 90 ? $sek . ' s' : ($sek < 5400 ? (int) round($sek / 60) . ' min' : (int) round($sek / 3600) . ' h');
}

/* ---------------- M3: nach einem Konfigurationswechsel ---------------- */

/**
 * M3 (Entscheidung 1, E-E14): was nach einem Wechsel der Konfiguration zu tun ist - EINE Stelle fuer das MQTT-Formular,
 * das Befehlsformular und das Zurueckspielen. Abo-Datei pflegen; bei einem Praefixwechsel die Signaturmerker loeschen
 * und die retained Themen des alten Praefixes abraeumen, beim Einschalten von MQTT die Merker loeschen; die
 * Befehlsbruecke schalten (bei $bruecke_immer immer, sonst nur, wenn sich ihr Soll aendert); haus/speicher abraeumen,
 * wenn Haken oder MQTT ausgehen, und den Merker loeschen, wenn beide angehen (Vollversand). Rueckgabe array(Saetze,
 * Brueckenergebnis array(rc, ausgabe) oder null).
 */
function marstek_nach_konfigwechsel(array $alt, array $neu, $bruecke_immer = false)
{
    $texte = array();
    $alt_pr = marstek_mqtt_thema_saeubern(isset($alt['mqtt_topic']) ? $alt['mqtt_topic'] : 'marstek');
    $neu_pr = marstek_mqtt_thema_saeubern(isset($neu['mqtt_topic']) ? $neu['mqtt_topic'] : 'marstek');
    $alt_mq = !empty($alt['mqtt_enabled']);
    $neu_mq = !empty($neu['mqtt_enabled']);
    marstek_mqtt_abo_datei_pflegen();
    if ($neu_pr !== $alt_pr) {
        marstek_mqtt_merker_loeschen();
        $z = marstek_mqtt_praefix_abraeumen($alt_pr);
        $texte[] = $z >= 0 ? sprintf(marstek_t('MELD.PRAEFIX_GEWECHSELT'), $alt_pr, $z)
                           : sprintf(marstek_t('MELD.PRAEFIX_GEWECHSELT_OHNE'), $alt_pr);
    } elseif (!$alt_mq && $neu_mq) {
        marstek_mqtt_merker_loeschen();
    }
    $b_alt = !empty($alt['befehle_mqtt_ein']) && $alt_mq;
    $b_neu = !empty($neu['befehle_mqtt_ein']) && $neu_mq;
    $bruecke = null;
    if ($bruecke_immer || $b_alt !== $b_neu) {
        $bruecke = marstek_bruecke_schalten($b_neu);
    }
    $h_alt = !empty($alt['haus_speicher_ein']) && $alt_mq;
    $h_neu = !empty($neu['haus_speicher_ein']) && $neu_mq;
    if ($h_alt && !$h_neu) {
        // Nachzug Anbieterregel (1.1.28): der Stand VOR dem Wechsel - abgeraeumt wird nur, wenn diese Installation
        // abraeumen darf (hanb_darf_abraeumen() in marstek_haus_speicher_abraeumen()).
        $texte[] = marstek_haus_abraeumen_text(marstek_haus_speicher_abraeumen($alt));
    } elseif (!$h_alt && $h_neu) {
        @unlink(marstek_tmpdir() . '/haus_letzte.json');
    }
    return array($texte, $bruecke);
}

/* ---------------- V4: Verlauf lesend ---------------- */

/**
 * SOC-Verlauf eines Tages als statisches SVG (V4, E-E9; bis 1.1.26 mv_soc_svg() in index.php - jetzt EINE Stelle
 * fuer Oberflaeche und Endpunkt). Ladezustand als Linie mit Flaeche, Batterieleistung als zweite Kurve (+ laedt /
 * - entlaedt), rechte Achse aus den Daten. Kein Skript, keine externen Verweise; Texte ueber marstek_e().
 * $tag ist 'Ymd'. Der Tagesanfang richtet sich nach dem GEZEIGTEN Tag, nicht nach heute.
 * $eigenstaendig: mit XML-Kopf und festen Massen (Endpunkt), sonst fuer die Einbettung in die Seite.
 */
function marstek_soc_svg($points, $tag = '', $mit_leistung = true, $eigenstaendig = false)
{
    $w = 720; $h = 150; $x0 = 34; $y0 = 8; $pw = $w - $x0 - 34; $ph = $h - $y0 - 20;
    $day0 = $tag !== '' ? (int) strtotime(substr($tag, 0, 4) . '-' . substr($tag, 4, 2) . '-' . substr($tag, 6, 2) . ' 00:00')
                        : (int) strtotime('today 00:00');
    // O12 (30.09.2026): ein Tag hat 23, 24 oder 25 Stunden. Bis 1.1.17 wurde
    // mit 86400 s gerechnet - am 25.10.2026 standen 25 Stundenpunkte in der
    // Datei, gezeichnet wurden 24, und die Achse lag ab 03:00 eine Stunde daneben.
    $day1 = (int) strtotime('+1 day', $day0);
    $tlen = max(1, $day1 - $day0);
    $svg = $eigenstaendig
        ? '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<svg viewBox="0 0 ' . $w . ' ' . $h . '" width="' . $w . '" height="' . $h . '" xmlns="http://www.w3.org/2000/svg"><rect x="0" y="0" width="' . $w . '" height="' . $h . '" fill="#fafafa"/>'
        : '<svg viewBox="0 0 ' . $w . ' ' . $h . '" style="width:100%;max-width:' . $w . 'px;height:auto;background:#fafafa;border:1px solid #e0e0e0;border-radius:8px;" xmlns="http://www.w3.org/2000/svg">';
    // Grenzen der Leistungsachse aus den Daten - eine feste Achse waere bei
    // einem Venus E Mini (800 W) genauso falsch wie bei zwei Gen 3.0.
    $pmax = 100;
    foreach ($points as $pt) {
        if (abs($pt[2]) > $pmax) { $pmax = abs($pt[2]); }
    }
    $pmax = ceil($pmax / 500) * 500;
    foreach (array(0, 25, 50, 75, 100) as $pct) {
        $y = $y0 + $ph - $ph * $pct / 100;
        $svg .= '<line x1="' . $x0 . '" y1="' . $y . '" x2="' . ($x0 + $pw) . '" y2="' . $y . '" stroke="#e5e5e5" stroke-width="1"/>';
        $svg .= '<text x="' . ($x0 - 5) . '" y="' . ($y + 3) . '" font-size="9" fill="#999" text-anchor="end">' . $pct . '</text>';
    }
    if ($mit_leistung) {
        // rechte Achse: Leistung
        foreach (array(-$pmax, 0, $pmax) as $wt) {
            $y = $y0 + $ph / 2 - ($ph / 2) * $wt / $pmax;
            $svg .= '<text x="' . ($x0 + $pw + 4) . '" y="' . ($y + 3) . '" font-size="9" fill="#c47b1a" text-anchor="start">' . (int) $wt . '</text>';
        }
    }
    foreach (array(0, 6, 12, 18, 24) as $hh) {
        $tsh = $hh === 24 ? $day1 : (int) strtotime(date('Y-m-d', $day0) . sprintf(' %02d:00', $hh));
        $x = $x0 + $pw * ($tsh - $day0) / $tlen;
        $svg .= '<line x1="' . $x . '" y1="' . $y0 . '" x2="' . $x . '" y2="' . ($y0 + $ph) . '" stroke="#eeeeee" stroke-width="1"/>';
        $svg .= '<text x="' . $x . '" y="' . ($h - 6) . '" font-size="9" fill="#999" text-anchor="middle">' . $hh . ':00</text>';
    }
    $poly = array(); $polyp = array();
    foreach ($points as $pt) {
        $frac = ($pt[0] - $day0) / $tlen;
        if ($frac < 0 || $frac > 1) {
            continue;
        }
        $x = round($x0 + $pw * $frac, 1);
        $poly[] = $x . ',' . round($y0 + $ph - $ph * max(0, min(100, $pt[1])) / 100, 1);
        $polyp[] = $x . ',' . round($y0 + $ph / 2 - ($ph / 2) * max(-$pmax, min($pmax, $pt[2])) / $pmax, 1);
    }
    if (count($poly) >= 2) {
        $first = explode(',', $poly[0]); $last = explode(',', $poly[count($poly) - 1]);
        $svg .= '<polygon points="' . $first[0] . ',' . ($y0 + $ph) . ' ' . implode(' ', $poly) . ' ' . $last[0] . ',' . ($y0 + $ph) . '" fill="#6dac20" opacity="0.15"/>';
        if ($mit_leistung) {
            $svg .= '<polyline points="' . implode(' ', $polyp) . '" fill="none" stroke="#e0a020" stroke-width="1" opacity="0.85"/>';
        }
        $svg .= '<polyline points="' . implode(' ', $poly) . '" fill="none" stroke="#6dac20" stroke-width="2"/>';
        $svg .= '<circle cx="' . $last[0] . '" cy="' . $last[1] . '" r="3" fill="#6dac20"/>';
    } else {
        $svg .= '<text x="' . ($x0 + $pw / 2) . '" y="' . ($y0 + $ph / 2) . '" font-size="11" fill="#aaa" text-anchor="middle">'
              . marstek_e(marstek_t('EINST.KEINE_MESSPUNKTE')) . '</text>';
    }
    return $svg . '</svg>';
}

/**
 * V4 JSON (E-E9): Punkte, Kennzahlen und Bilanz eines Tages fuer das Dashboard. Ohne Punkte ok 0 und leere Liste.
 * bilanz: heute [geladen, abgegeben], monat [geladen, abgegeben, tage], monate [["JJJJ-MM", geladen, abgegeben], ...]
 * hoechstens 12, neueste zuerst. Nur gelesen (Verlauf, Tagesbilanz); kein Schreibvorgang auf die Karte.
 */
function marstek_verlauf_json($dev, $tag)
{
    $punkte = array();
    foreach (marstek_history_read($dev, $tag) as $pt) {
        $punkte[] = array((int) $pt[0], (float) $pt[1], (int) round($pt[2]));
    }
    $kz = marstek_history_kennzahlen($dev, $tag);
    $bil = marstek_bilanz_lesen($dev);
    $heute = date('Y-m-d');
    $monate = array();
    foreach ($bil as $t => $w) {
        $mo = substr((string) $t, 0, 7);
        if (!preg_match('/^\d{4}-\d{2}$/', $mo)) { continue; }
        if (!isset($monate[$mo])) { $monate[$mo] = array(0.0, 0.0); }
        $monate[$mo][0] += $w[0];
        $monate[$mo][1] += $w[1];
    }
    krsort($monate);
    $mliste = array();
    foreach (array_slice($monate, 0, 12, true) as $mo => $w) {
        $mliste[] = array((string) $mo, round($w[0], 2), round($w[1], 2));
    }
    $bm = marstek_bilanz_summe($dev, 'monat');
    return array(
        'ok' => count($punkte) > 0 ? 1 : 0,
        'dev' => (int) $dev,
        'tag' => (string) $tag,
        'punkte' => $punkte,
        'kennzahlen' => array('socmin' => $kz['socmin'], 'socmax' => $kz['socmax'], 'hub' => $kz['hub'],
                              'n' => (int) $kz['n']),
        'bilanz' => array(
            'heute' => isset($bil[$heute]) ? array(round($bil[$heute][0], 2), round($bil[$heute][1], 2)) : array(0, 0),
            'monat' => array($bm['chg'], $bm['dis'], (int) $bm['tage']),
            'monate' => $mliste,
        ),
    );
}

/**
 * 1.1.41 (Entscheidung des Hausherrn 23.11.2026 "Nur gemeinsame Bereiche", Regeln/07): Zeile im Reiter Test -
 * faellt das gespeicherte Themen-Praefix auf einen gemeinsamen Bereich unter haus/? Speichern und Zurueckspielen
 * weisen ein solches Praefix ab; ein schon gespeichertes bleibt in Betrieb und ist hier rot, grau bei ausgeschaltetem MQTT.
 * Liste und Pruefung aus dem gemeinsamen Modul haus_bereiche.php. Rueckgabe array(stand, html).
 */
function marstek_pruef_praefix_haus($cfg)
{
    $p = marstek_mqtt_thema_saeubern(isset($cfg['mqtt_topic']) ? $cfg['mqtt_topic'] : '');
    $b = hb_bereich($p);
    if ($b !== '') {
        if (!(!empty($cfg['mqtt_enabled']))) {
            return array(-1, sprintf(marstek_t('HAUSBEREICH.A_AUS'), marstek_e($p), marstek_e($b)));
        }
        return array(0, sprintf(marstek_t('HAUSBEREICH.A_NEIN'), marstek_e($p), marstek_e($b)));
    }
    return array(1, sprintf(marstek_t('HAUSBEREICH.A_JA'), marstek_e($p)));
}

/**
 * 1.1.41: einmal je Aenderung eine Protokollzeile, solange das Praefix auf einen gemeinsamen Bereich faellt; der
 * Versand bleibt, wie er ist. Gemerkt in praefix_haus_gemeldet.txt im Datenordner. Rueckgabe der Bereich oder ''.
 */
function marstek_praefix_haus_melden($cfg, $merk = null)
{
    $p = marstek_mqtt_thema_saeubern(isset($cfg['mqtt_topic']) ? $cfg['mqtt_topic'] : '');
    if ($merk === null) {
        $merk = marstek_paths()['datadir'] . '/praefix_haus_gemeldet.txt';
    }
    $b = hb_melden_faellig($p, $merk);
    if ($b !== '') {
        marstek_log(hb_logtext($p, $b));
    }
    return $b;
}

if (!function_exists('marstek_meld_block')) {

/* ---------------- Statusmeldungen an SignalBot (1.1.41, gemeinsames Modul meldung.php) ----------------
 *
 * Auftrag des Hausherrn 23.11.2026, Entscheidungen 23.11.2026 ("haus/meldung (Empfehlung)", "Wie empfohlen"): dieselben
 * Anlaesse wie die Ansage, eigener Haken je Anlass, ab Werk aus; Sperre, Bremse und Versand im Modul. Die Erkennung legt
 * einen Anlass hin, wenn Ansage ODER Meldung ihn will (marstek_ansage_anlass_an()); der Sender trennt die Wege wieder.
 */

/** Die ab-Werk-Haken der Ansage dieser Linie: so stehen auch die Haken der Meldung, solange der Block nie gespeichert ist. */
function marstek_meld_haken_vorgabe()
{
    return array('ausfall' => 1, 'sollwert' => 0);
}

/** Der wirksame Block 'meldung' fuer den Betrieb (ungueltig gespeichert gilt als aus und wird im Formular genannt). */
function marstek_meld_block($cfg = null)
{
    if ($cfg === null) { $cfg = marstek_ansage_cfg(); }
    list($b) = meld_block(array_key_exists('meldung', $cfg) ? $cfg['meldung'] : null, marstek_ansage_anlaesse(), marstek_meld_haken_vorgabe());
    return $b;
}

/** Die Beanstandungen eines gespeicherten Blocks (leer = gueltig). */
function marstek_meld_bean($cfg = null)
{
    if ($cfg === null) { $cfg = marstek_ansage_cfg(); }
    list(, $f) = meld_block(array_key_exists('meldung', $cfg) ? $cfg['meldung'] : null, marstek_ansage_anlaesse(), marstek_meld_haken_vorgabe());
    return $f;
}

/** Der Kontext des Moduls: Datenordner (data/plugins/<ordner>, daraus der Absender) und Texte - wie bei der Ansage. */
function marstek_meld_k()
{
    return marstek_ansage_k();
}

/** Fuer die Ansage nur Eintraege, deren Ansage-Haken gesetzt ist; ein Eintrag ohne bekannten Anlass bleibt wie bisher. */
function marstek_meld_nur_ansage(array $l, $cfg = null)
{
    if ($cfg === null) { $cfg = marstek_ansage_cfg(); }
    $anl = marstek_ansage_anlaesse();
    $aus = array();
    foreach ($l as $e) {
        if (is_array($e) && array_key_exists(meld_anlass_von($e), $anl) && !marstek_ansage_anlass_sprache(meld_anlass_von($e), $cfg)) { continue; }
        $aus[] = $e;
    }
    return $aus;
}

/** Die Eintraege an SignalBot melden. Protokoll: eine Zeile, wenn gesendet oder gescheitert (nie der Text). */
function marstek_meld_senden(array $l, $cfg = null)
{
    if ($cfg === null) { $cfg = marstek_ansage_cfg(); }
    $b = marstek_meld_block($cfg);
    if (empty($b['ein']) || !$l) { return null; }
    $a = meld_regel_senden($l, $b, marstek_meld_k());
    if ($a['regel'] === '' || in_array($a['regel'], array('BREMSE', 'STAND', 'ORDNER'), true)) {
        marstek_log(meld_regel_kurz($a));
    }
    return $a;
}

/** Der Knopf "Testmeldung senden": array(angenommen, Satz). Geht an Haken, Sperre und Bremse vorbei. */
function marstek_meld_test()
{
    $r = meld_testmeldung(marstek_meld_k());
    marstek_log('Testmeldung an SignalBot: ' . ($r[0] ? 'angenommen' : 'nicht angenommen'));
    return $r;
}
}
