<?php
/**
 * Marstek Venus E - minutlicher Cron-Lauf (wird von cron/cron.01min aufgerufen)
 *
 * 1. Vervollstaendigt die Konfiguration, falls nach einem Update Schluessel
 *    fehlen. Einmalig, nicht bei jedem Lauf.
 * 2. Holt die Spotpreise bei aWATTar in den Zwischenspeicher. Das geschieht
 *    NUR hier - der Miniserver-Endpunkt marstek.php liest die Datei bloss
 *    noch. Siehe marstek_spot_fetch() in der Bibliothek.
 * 3. Fragt den Status aller konfigurierten Geraete ab (Cache-schonend) ->
 *    fuellt den SOC-Tagesverlauf auch dann, wenn Loxone ein Geraet nicht pollt,
 *    und haelt MQTT aktuell.
 * 4. Schreibt die Tagesbilanz fort (in marstek_energy enthalten).
 * 5. Auto-Fallback: kam laenger als die eingestellte Zeit kein Passiv-Sollwert
 *    mehr (z. B. Loxone ausgefallen), geht das Geraet zurueck in den Auto-Modus.
 * 6. Setzt den Herzschlag. Das ist die einzige Stelle, an der er entsteht:
 *    alles, was ZWEI Momentaufnahmen braucht, ist aus einem Seitenaufruf
 *    grundsaetzlich nicht erreichbar. Der Endpunkt liest ihn, der Takt
 *    schreibt ihn.
 *
 * ===================================================================
 * WARUM DIE SPERRE
 * ===================================================================
 *
 * Ein Durchgang dauert normalerweise Bruchteile einer Sekunde. Sind die
 * Geraete aber nicht erreichbar - Sicherung gefallen, WLAN weg, Speicher im
 * Standby -, laeuft jede Abfrage in ihre Zeitgrenze:
 *
 *   marstek_rpc(): 2 Versuche x 2 Wege (Unicast und Rundruf) x 3 s = 12 s,
 *   und das mehrfach je Geraet (ES.GetStatus, Bat.GetStatus, ...), dazu
 *   Modbus TCP mit 2 Versuchen x 3 s.
 *
 * Nachgemessen mit vier nicht erreichbaren Geraeten:
 *
 *     ein Durchgang von cron.php: 104 Sekunden
 *
 * und mit einem einzigen nicht erreichbaren Geraet immer noch 38 Sekunden.
 *
 * Der Cron startet aber jede Minute neu. Ohne Sperre laegen nach einer
 * Viertelstunde ein Dutzend Durchgaenge uebereinander, jeder mit offenen
 * Sockets - das legt am Ende nicht das Plugin lahm, sondern den LoxBerry.
 *
 * flock() mit LOCK_NB: laeuft schon einer, endet dieser hier sofort. Kein
 * Warten, kein Aufstauen. Die Sperrdatei bleibt liegen, das ist richtig so -
 * massgeblich ist die Sperre auf dem Dateiverbund, und die gibt das
 * Betriebssystem beim Ende des Prozesses von selbst frei, auch wenn er
 * abgeschossen wird.
 */

/*
 * WARUM DIESE DATEI IN bin/ LIEGT UND NICHT MEHR IN webfrontend/html/
 *
 * Aufgerufen wird sie ausschliesslich vom Minutencron, und zwar ueber die
 * PHP-Kommandozeile - nicht ueber HTTP. Im HTML-Verzeichnis war sie darueber
 * hinaus fuer jeden im Heimnetz abrufbar, und ein Aufruf stoesst einen
 * vollstaendigen Durchgang an: Abruf bei aWATTar, Statusabfrage aller
 * Geraete, MQTT-Meldung - und ueber den Auto-Fallback kann ein Speicher in
 * den Auto-Modus wechseln. Die Sperre weiter unten begrenzt zwar das
 * Stapeln, verhindert den Aufruf aber nicht.
 *
 * marstek_lib.php bleibt im HTML-Verzeichnis: dort liegt auch marstek.php,
 * der Endpunkt fuer den Miniserver. LoxBerry ersetzt die Marke bei der
 * Installation durch den Plugin-HTML-Pfad; laeuft dieses Skript aus dem
 * ausgepackten Archiv heraus, steht sie noch unveraendert da, und der Pfad
 * wird relativ zu dieser Datei gebildet.
 */
$mv_htmldir = 'REPLACELBPHTMLDIR';
$mv_gesucht = array();
if (strpos($mv_htmldir, 'REPLACE') === 0 || !is_file($mv_htmldir . '/marstek_lib.php')) {
    /* RUECKFALL nach dem Ablageort - NEU in 1.1.5, BERICHTIGT 25.09.2026.
     *
     * bin/ und webfrontend/html/ liegen installiert in GETRENNTEN Baeumen
     * (<home>/bin/plugins/<ordner>/ und <home>/webfrontend/html/plugins/<ordner>/),
     * im ausgepackten Archiv nebeneinander. Welcher Fall vorliegt, sagt der
     * Ablageort selbst. Bis 1.1.15 stand hier zusaetzlich
     * getenv('LBHOMEDIR') . '/webfrontend/html/plugins/...' - bei leerem
     * LBHOMEDIR ein Pfad ab der Laufwerkswurzel, und er kam VOR dem Kandidaten
     * aus dem Ablageort: eine marstek_lib.php dort wurde geladen (in WSL
     * gemessen, Pruefung-MarstekVenus-1.1.16, Fall C5). */
    $mv_gesucht[] = $mv_htmldir;
    if (basename(dirname(__DIR__)) === 'plugins' && basename(dirname(dirname(__DIR__))) === 'bin') {
        $mv_htmldir = dirname(dirname(dirname(__DIR__))) . '/webfrontend/html/plugins/' . basename(__DIR__);
    } else {
        $mv_htmldir = dirname(__DIR__) . '/webfrontend/html';   // ausgepacktes Archiv
    }
}
if (!is_file($mv_htmldir . '/marstek_lib.php')) {
    $mv_gesucht[] = $mv_htmldir;
    fwrite(STDERR, "marstek_lib.php nicht gefunden (gesucht in "
        . implode(', ', $mv_gesucht) . ")\n");
    exit(1);
}
require_once $mv_htmldir . '/marstek_lib.php';

/* Ein unbekannter Schalter beendet den Lauf mit Antwort, statt einen vollen
 * Durchgang zu starten. NEU in 1.1.5.
 *
 * Gemessen an 1.1.4: "php cron.php --quatsch" lief vollstaendig durch und
 * endete mit Rueckgabewert 0 - Preise geholt, Geraete abgefragt, per MQTT
 * veroeffentlicht, und ueber den Auto-Fallback kann dabei ein Speicher in
 * den Auto-Modus wechseln. Derselbe Fall wie Zendure 25.08.2026, wo
 * "--selftest" statt "--selbsttest" stillschweigend in der Dienstschleife
 * landete.
 */
$mv_erlaubt = array('--selbsttest', '--einmal', '--mqtt-leeren', '--haus-lesen');
/* Gruppe 22 (1.1.27, M14): auch ein Argument OHNE "--" ("test", "-h") beendet mit rc 2. Bis 1.1.26 liefen
 * sie an der Pruefung vorbei in den vollen Durchgang (Pruefbericht: rc 0). */
foreach ($argv as $mv_i => $mv_a) {
    if ($mv_i === 0) {
        continue;
    }
    if (!in_array($mv_a, $mv_erlaubt, true)) {
        fwrite(STDERR, 'Unbekannter Schalter: ' . $mv_a . ' - erlaubt sind '
            . implode(' ', $mv_erlaubt) . "\n");
        exit(2);
    }
}

/* --selbsttest: der Rechenkern, ohne Geraet, ohne Netz, ohne Schreibzugriff
 * auf die Konfiguration. Die Freigabepruefung sucht genau diesen Schalter;
 * bis 1.1.4 stand ihre Zeile deshalb dauerhaft auf einem Strich
 * ("unter bin/ wertet keine Datei --selbsttest aus"). */
if (in_array('--selbsttest', $argv, true)) {
    exit(marstek_selbsttest());
}

/* --mqtt-leeren: aus uninstall/uninstall - die zurueckbehaltenen Themen der
 * Linie leeren (marstek_mqtt_leeren()). Kein Abruf, keine Sperre, keine Datei.
 * NEU 25.09.2026; bis 1.1.15 blieben sie nach der Deinstallation im Broker
 * (gemessen, Fall U1). */
if (in_array('--mqtt-leeren', $argv, true)) {
    marstek_keine_wurzel_abbruch('cron.php');
    $mv_rc = marstek_mqtt_leeren();
    // Gruppe 22 (1.1.27, V5/E-E12): haus/speicher mit Ruecklesen abraeumen - nur, wenn diese Installation
    // Anbieter ist oder war (Merkdatei neben dem Ordner); fremde Themen nie.
    marstek_haus_deinstallation();
    exit($mv_rc);
}

/* --haus-lesen (Geraetetest 1.1.27): der abgekoppelte Leser der Haus-Themen - vom Minutenlauf gestartet
 * (marstek_haus_abnehmer_starten()), eigene Sperre haus_lesen.lock, wartet bis zu 65 s am Broker, bis jeder
 * gewartete Zaehler einmal live kam, und schreibt haus_quellen.json. Waehrend einer Aktualisierung nichts. */
if (in_array('--haus-lesen', $argv, true)) {
    marstek_keine_wurzel_abbruch('cron.php');
    if (marstek_takt_pausiert()) {
        exit(0);
    }
    marstek_haus_leser_lauf(65);
    exit(0);
}

/* Ohne Wurzel oder aus einem ausgepackten Archiv: NICHTS tun. NEU 25.09.2026.
 * Bis 1.1.15 holte ein Archiv-cron.php mit LBHOMEDIR (am Geraet in
 * /etc/environment) den offenen Sollwert der Anlage nach und schickte ihn an
 * den Speicher, und es schrieb deren Herzschlag (Faelle B1 bis B3, B7). */
marstek_keine_wurzel_abbruch('cron.php');

/* I2 (Durchgang 30.09.2026): waehrend einer Aktualisierung NICHTS tun.
 *
 * preupgrade.sh legt data/plugins/<ordner>.upgrade_laeuft als Erstes an,
 * postinstall.sh entfernt sie. Dazwischen liegt die Luecke, in der der
 * Installer config/, data/ und bin/ dieses Plugins abraeumt und neu kopiert -
 * rund eine Minute mit dem apt-Lauf. In WSL gemessen (Installer-Pruefer,
 * Befunde 2, 6, 7): ein Takt in dieser Luecke heilte aus der Zweitschrift
 * (Fehlalarm in der Ereignisliste nach fast jedem Update), schrieb blanke
 * Vorgaben in die Zweitschrift und holte bei einer Neuinstallation den
 * offenen Sollwert der frueheren Anlage nach. Die Marke gilt hoechstens eine
 * Stunde (marstek_takt_pausiert()), eine vergessene haelt den Takt nicht auf.
 * Der Endpunkt nimmt in der Luecke weiter Sollwerte an: preinstall.sh hat
 * die Konfiguration schon vor der Cron-Kopie zurueckgespielt. */
if (marstek_takt_pausiert()) {
    exit(0);
}

$sperre = marstek_tmpdir() . '/cron.lock';
// Geraetetest 1.1.27: 'e' = close-on-exec - der abgekoppelte Leser erbt die Sperre des Takts nicht.
$fp = @fopen($sperre, 'ce');
if ($fp === false) {
    // Ohne Sperre lieber gar nicht laufen, als sich zu stapeln.
    marstek_log('Cron: Sperrdatei ' . $sperre . ' nicht anlegbar - Durchgang uebersprungen.');
    fwrite(STDERR, "Sperrdatei $sperre nicht anlegbar\n");
    exit(1);
}
if (!flock($fp, LOCK_EX | LOCK_NB)) {
    // Kein Fehler, sondern der Normalfall bei nicht erreichbaren Geraeten.
    // Nur gebremst protokollieren, sonst laeuft das Log voll.
    $merker = marstek_tmpdir() . '/cron.overlap';
    if (!is_file($merker) || time() - filemtime($merker) > 3600) {
        @touch($merker);
        marstek_log('Cron: ein Durchgang laeuft noch - dieser wird uebersprungen. '
                  . 'Das deutet auf nicht erreichbare Geraete hin.');
    }
    fclose($fp);
    exit(0);
}

// Ab hier laeuft genau ein Durchgang.
//
// Dieser Merker sagt der Bibliothek, dass sie den SOC-Verlauf fortschreiben
// darf. Der Miniserver-Endpunkt setzt ihn nicht: der Endpunkt liest, der Takt
// schreibt. Sonst laegen rund 360 Schreibvorgaenge je Tag und Geraet auf der
// Speicherkarte, ausgeloest von einem Aufruf, der nur lesen sollte.
$GLOBALS['marstek_ist_takt'] = true;

// Fehlende Schluessel EINMAL nachtragen. Das ist der Zustand jeder
// bestehenden Anlage nach einem Update - und der einzige Fall, den eine
// Neuinstallation nie durchlaeuft.
marstek_cfg_vervollstaendigen();

// Gruppe 1 (1.1.25): die Abo-Datei fuer Gateway Fassung 1 nachfuehren (Regeln/07: ein Plugin mit einstellbarem
// Praefix fuehrt seine mqtt_subscriptions.cfg selbst nach; geschrieben wird nur, wenn sie abweicht).
marstek_mqtt_abo_datei_pflegen();
meld_glocke(null, marstek_paths()['datadir'], marstek_paths()['lbhome'] . '/libs/phplib/loxberry_log.php');     // was der Webserver nicht annahm

// Gruppe 1 (1.1.25): der Waechter der Befehlsbruecke (Nachtrag 19.10.2026: Linien mit PHP-Minutentakt rufen
// bb_waechter()). Frueh im Durchgang, damit eine ausgefallene Bruecke nicht erst nach einem langen Geraeteabruf
// (bis 104 s bei stummen Speichern) zurueckkommt. befehlsbruecke.sh schliesst die geerbten Deskriptoren - die
// Sperre dieses Takts (cron.lock) erbt der Dienst nicht (Brueckenfall F12J). Der Waechter misst das Erzeugnis
// (zustand.json), sendet <praefix>/status/befehle (nie retained) und startet hoechstens alle 600 s neu.
$mv_bb = __DIR__ . '/befehlsbruecke.php';
if (is_file($mv_bb)) {
    if (!defined('BB_NUR_LADEN')) {
        define('BB_NUR_LADEN', true);
    }
    require_once $mv_bb;
    list($mv_bbs, $mv_bbt) = bb_waechter();
    if ($mv_bbs === -1) {
        marstek_log_if_changed('befehlsbruecke', 'Befehlsbruecke: ' . $mv_bbt, 'fehler');
    }
}

/* Gruppe 22 (1.1.27, Entwurf 2.7, E-E3): Abnehmerteil der Haus-Sitzung - haus/strompreis (V1) und haus/kalender
 * (V2), nur mit einem der Haken (sonst keine Verbindung). Fenster hoechstens 32 s, Bremse fuer eine seit 10 min
 * schweigende Quelle. Danach die Urlaubslage an Loxone (<praefix>/urlaub, retained, Aenderungsfilter). */
$mv_cfg_h = marstek_config();
// Geraetetest 1.1.27: der Abnehmer liest abgekoppelt (cron.php --haus-lesen, bis 65 s, eigene Sperre); dieser Lauf
// startet hoechstens einen Leser, wartet nie darauf und nimmt den letzten Stand aus haus_quellen.json.
marstek_haus_abnehmer_starten($mv_cfg_h, __FILE__);
marstek_mqtt_publish_urlaub(marstek_urlaub_wert(marstek_urlaub_lage($mv_cfg_h)));

// Gruppe 22 (V1/E-E2): liefert das Spotpreis-Plugin brauchbare Preise, holt dieser Lauf nicht bei aWATTar.
list($mv_pq) = marstek_preis_quelle($mv_cfg_h);
if ($mv_pq !== 'haus') {
    marstek_spot_fetch();
}

// Raenge einmal je Durchgang bilden - das meldet sie zugleich per MQTT
// (seit 1.0.14). Ohne diesen Aufruf kaemen sie nur dann in den Broker, wenn
// Loxone zufaellig ?ranks abfragt; wer auf MQTT umstellt, tut genau das nicht
// mehr. Der Abruf ist billig: er liest nur die Datei, die marstek_spot_fetch()
// eben abgelegt hat, und geht selbst nicht ins Netz.
marstek_ranks();

// Gruppe 1 (1.1.25): status/ok des Lebenszeichens - hat in diesem Durchgang jeder eingetragene Speicher
// geantwortet? (Zwischenspeicher, gealtert wie am Endpunkt; ohne Speicher 0)
$mv_ok_alle = (bool) marstek_devices();
foreach (marstek_devices() as $n => $d) {
    $mv_st = marstek_status($n); // nutzt den Status-Cache; pollt also nicht haeufiger als noetig
    $mv_sto = marstek_ok_nach_alter('status', is_array($mv_st) ? $mv_st : array());
    if (empty($mv_sto['ok'])) {
        $mv_ok_alle = false;
    }
    if (!empty($d['modbus'])) {
        marstek_energy($n); // kWh-Zaehler via Modbus TCP (Cache 300 s), schreibt die
                            // Tagesbilanz fort und meldet per MQTT
    } else {
        // Gruppe 1 (Entwurf mv 2.3 d, E8): ohne Modbus halbstuendlich energie_ok 0 und energie_alter -1.
        marstek_mqtt_publish_energy_ohne($n);
    }
}
// Erst nachholen, dann den Auto-Fallback pruefen: ein nachgeholter Sollwert
// setzt 'passive_dev<N>.json' neu, und daran rechnet der Fallback seine Frist.
// Umgekehrt schoebe der Fallback seinen eigenen Wert dazwischen.
marstek_set_nachholen();
marstek_fallback_check();

// Der Herzschlag steht am ENDE: er sagt "ein Durchgang ist vollstaendig
// durchgelaufen", nicht "einer hat angefangen". Ein Durchgang, der in der
// Mitte abbricht, soll den Takt nicht als gesund ausweisen.
$mv_z = marstek_herzschlag();
marstek_mqtt_publish_takt($mv_z);
// Gruppe 1 (1.1.25): das Lebenszeichen nach Regeln/07 (status/zaehler, status/ts, status/ok).
marstek_mqtt_publish_lebenszeichen($mv_z, $mv_ok_alle);
// Gruppe 22 (1.1.27, V5/E-E12): Anbieterteil der Haus-Sitzung - haus/speicher/* nur mit dem Haken UND MQTT.
marstek_haus_anbieter(marstek_config(), $mv_z);

flock($fp, LOCK_UN);
fclose($fp);
echo "OK\n";
