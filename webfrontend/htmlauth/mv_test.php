<?php
/**
 * Marstek Venus E - Selbstpruefung fuer den Reiter Test
 *
 * Je Zeile eine Frage, die sich OHNE Loxone beantworten laesst. Ein Kreuz
 * heisst: nachweislich nicht in Ordnung. Ein Punkt ist ein Hinweis: die Zeile
 * betrifft diese Anlage nicht, oder sie konnte es von hier aus NICHT
 * FESTSTELLEN (Regeln/04 - so haelt es der Code seit jeher, etwa beim
 * Endpunktaufruf). BERICHTIGT 30.09.2026: bis 1.1.17 stand hier und in der
 * Hilfe (K39) "Unklarheit ist ein Kreuz" - der Text, nicht der Code war falsch.
 *
 * Drei Bedingungen, alle aus schon vorhandenen Hausregeln:
 *
 *  - Der Endpunktaufruf wird zwischengespeichert (300 s), sonst ruft sich der
 *    Webserver bei jedem Klick selbst auf. Und er hat DREI Ausgaenge:
 *    geantwortet und plausibel, geantwortet und falsch, NICHT FESTSTELLBAR.
 *    "Ich kann es nicht messen" darf nicht wie "in Ordnung" aussehen.
 *  - Jede Zeile, die ueber eine Menge urteilt, prueft zuerst, ob die Menge
 *    leer ist - und ueber einen Takt, der gar nicht laeuft, wird kein
 *    Geraeteurteil gefaellt.
 *  - Die Zeilen, die die eigene Datei lesen, melden die ZAHL DER ANGESEHENEN
 *    STELLEN. Eine Null ist dann kein "in Ordnung", sondern ein Hinweis, dass
 *    nichts gemessen wurde.
 *
 * Zwei Dateien, ein Prozess: hier steht keine Funktion, die es in
 * marstek_lib.php oder index.php schon gibt.
 */

/** Schreiber-Wache: ein Schreiber als "Kennung @ Absender" fuer den Reiter Test. */
function mv_schreiber_name(array $x)
{
    return ($x['von'] !== '' ? $x['von'] : marstek_t('TEST.OHNE_KENNUNG')) . ' @ ' . ($x['ip'] !== '' ? $x['ip'] : '?');
}

/** Eine Zeile der Selbstpruefung. $ok: true = Haken, false = Kreuz, null = Hinweis. */
function mv_pruefzeile($frage, $ok, $bemerkung = '')
{
    if ($ok === true) {
        $zeichen = '<span class="sm-ja">&#10004;</span>';
    } elseif ($ok === false) {
        $zeichen = '<span class="sm-nein">&#10008;</span>';
    } else {
        $zeichen = '<span class="sm-hinw">&#8226;</span>';
    }
    echo '<tr><td style="width:28px;text-align:center;">' . $zeichen . '</td><td style="width:38%;">'
       . htmlspecialchars((string) $frage, ENT_QUOTES, 'UTF-8') . '</td><td>'
       . htmlspecialchars((string) $bemerkung, ENT_QUOTES, 'UTF-8') . '</td></tr>';
}

/**
 * Den eigenen Endpunkt WIRKLICH aufrufen - ueber 127.0.0.1, nicht durch
 * Nachdenken. Das ist die einzige Zeile, die die getrennten Baeume findet:
 * html/ und htmlauth/ liegen installiert in verschiedenen Verzeichnissen, und
 * eine Lesepruefung sieht das nicht.
 *
 * Rueckgabe: array(zustand, text). zustand: 'ok' | 'falsch' | 'unbekannt'.
 */
function mv_endpunkt_probe($plugindir, $token)
{
    // O8 (30.09.2026): der Zwischenspeicher haelt Zustand und Rohantwort, der
    // Satz entsteht beim Anzeigen in der Sprache der Oberflaeche. Bis 1.1.17
    // lag der deutsche Satz im Zwischenspeicher und stand so auch in der
    // englischen Oberflaeche.
    $cache = marstek_tmpdir() . '/selbsttest_endpunkt.json';
    $c = null;
    $alt = -1;
    if (is_file($cache) && time() - filemtime($cache) < 300) {
        $c = json_decode((string) @file_get_contents($cache), true);
        if (is_array($c) && isset($c['zustand'])) {
            $alt = time() - (int) filemtime($cache);
        } else {
            $c = null;
        }
    }
    if ($c === null) {
        // Gruppe 22 (1.1.27, M4): der Port des Webservers aus general.json (Webserver.Port, Vorgabe 80).
        $url = 'http://127.0.0.1:' . marstek_webserver_port() . '/plugins/' . rawurlencode($plugindir)
             . '/marstek.php?selftest=1&token=' . rawurlencode($token);
        $ctx = stream_context_create(array('http' => array(
            'timeout' => 3, 'ignore_errors' => true, 'user_agent' => 'LoxBerry Marstek Selbsttest')));
        $antwort = @file_get_contents($url, false, $ctx);
        if ($antwort === false) {
            $c = array('zustand' => 'unbekannt', 'roh' => '');
        } elseif (strpos($antwort, 'SELFTEST;OK=1') !== false) {
            $c = array('zustand' => 'ok', 'roh' => trim(substr($antwort, 0, 60)));
        } else {
            $c = array('zustand' => 'falsch', 'roh' => trim(substr((string) $antwort, 0, 120)));
        }
        marstek_write_json($cache, $c);
    }
    $roh = isset($c['roh']) ? (string) $c['roh'] : '';
    if ($c['zustand'] === 'ok') {
        $text = sprintf(marstek_t('TEST.ENDPUNKT_OK'), $roh);
    } elseif ($c['zustand'] === 'falsch') {
        $text = sprintf(marstek_t('TEST.ENDPUNKT_FALSCH'), $roh);
    } else {
        $text = marstek_t('TEST.ENDPUNKT_UNBEKANNT');
    }
    if ($alt >= 0) {
        $text .= ' ' . sprintf(marstek_t('TEST.ENDPUNKT_ALTER'), $alt);
    }
    return array((string) $c['zustand'], $text);
}

/**
 * Die eigene Oberflaeche auszaehlen: Reiterleiste, Bereiche und Positivliste.
 * Alle drei stehen ausgeschrieben und koennen deshalb auseinanderlaufen -
 * genau dafuer gibt es diese Zeile.
 *
 * Rueckgabe: array(leiste, bereiche, positivliste, formulare, mit_token)
 */
function mv_oberflaeche_zaehlen()
{
    // BEIDE Dateien. Bis zur ersten Fassung dieser Zeile las sie nur
    // index.php und meldete "12 von 12 Formularen" - die fuenf Formulare
    // dieses Reiters waren gar nicht gezaehlt. Eine Pruefung, die einen Teil
    // der Menge nicht ansieht, ist kein Nachweis, sondern ein blinder Fleck.
    $s = '';
    foreach (array(__DIR__ . '/index.php', __FILE__) as $datei) {
        if (is_file($datei)) {
            $s .= (string) @file_get_contents($datei);
        }
    }
    if ($s === '') {
        return array(0, 0, 0, 0, 0);
    }
    // Setzt der Server das sm-active? Ohne serverseitiges sm-active ist die
    // Seite ohne JavaScript leer - und hausstandard_pruefen.py ist an genau
    // dieser Stelle blind, weil die Klasse zusammengesetzt ist. Wer eine
    // Pruefung blind macht, ERSETZT sie (VORLAGE_hausstandard.css.html).
    $GLOBALS['mv_smactive'] = array(
        preg_match_all('/class="sm-tab<\?=[^>]*sm-active/', $s),
        preg_match_all('/class="sm-seite<\?=[^>]*sm-active/', $s),
    );
    preg_match_all('/data-ziel="(tab-[a-z]+)"/', $s, $a);
    preg_match_all('/id="(tab-[a-z]+)"/', $s, $b);
    preg_match('/\$mv_reiter_liste = array\((.*?)\);/s', $s, $c);
    $liste = array();
    if (isset($c[1])) {
        preg_match_all("/'(tab-[a-z]+)'/", $c[1], $d);
        $liste = $d[1];
    }
    /* O13 (30.09.2026): je Formular GEPAART - jedes Formular-Element muss
     * bis zu seinem Ende das Merkmal tragen. Bis 1.1.17 wurden beide Zahlen getrennt ueber die
     * ganze Datei gezaehlt; ein Formular ohne Merkmal neben einem mit
     * doppeltem ergab einen Haken, und die Suchmuster zaehlten sich selbst
     * mit. Gezaehlt wird im Quelltext, nicht am ausgelieferten HTML - die
     * Zeile sagt das. Die Muster sind zusammengesetzt, damit diese Datei
     * nicht sich selbst zaehlt. */
    $mv_auf = '<' . 'form';
    $mv_zu = '</' . 'form>';
    $mv_mk = 'name="form' . 'token"';
    $formulare = 0;
    $mit_token = 0;
    foreach (array_slice(explode($mv_auf, $s), 1) as $mv_teil) {
        if (!preg_match('/^[\s>]/', $mv_teil)) {
            continue;   // "<formular" o. ae. ist kein Formular
        }
        $formulare++;
        $mv_bis = strpos($mv_teil, $mv_zu);
        if (strpos($mv_bis === false ? $mv_teil : substr($mv_teil, 0, $mv_bis), $mv_mk) !== false) {
            $mit_token++;
        }
    }
    return array(count(array_unique($a[1])), count(array_unique($b[1])), count(array_unique($liste)),
                 $formulare, $mit_token);
}

/**
 * Die Themenliste gegen den Sendecode halten.
 *
 * marstek_mqtt_themen() ist die Anleitung im Reiter MQTT, veroeffentlicht
 * wird an anderer Stelle. Nichts mass die beiden gegeneinander - und genau so
 * sind in 1.0.14 fuenfzehn Themen entstanden, die in der Anleitung fehlten.
 *
 * Gemessen wird gegen die Feldtabelle, aus der beide Seiten entstehen: kommt
 * je Feld genau ein Thema heraus, tragen Anleitung und Sendecode dieselbe
 * Liste.
 */
function mv_themen_pruefen()
{
    /* BERICHTIGT 04.09.2026. Bis 1.1.4 rechnete diese Zeile die erwartete
     * Zahl aus DERSELBEN Feldtabelle, aus der marstek_mqtt_themen() entsteht -
     * eine Tautologie. Geeicht: dem Sendecode wurde ein Thema hinzugefuegt,
     * es ging am UDP-Tor gemessen wirklich hinaus, und die Zeile blieb
     * gruen. Der Text im Reiter MQTT sagte dem Anwender derweil, hier
     * wuerden beide Seiten gegeneinander gemessen.
     *
     * marstek_themen_abgleich() liest die vier veroeffentlichenden
     * Funktionen und gibt zurueck, was nur in der Liste und was nur im
     * Sendecode steht. */
    list($nur_liste, $nur_code) = marstek_themen_abgleich();
    return array(count(marstek_mqtt_themen(true)), $nur_liste, $nur_code);
}

/**
 * Verweist jede Zeile der Baustein-Listen nur auf kleinere Nummern derselben Seite?
 *
 * Gemessen an der GERENDERTEN Tabelle, nicht am Quelltext: die Nummern
 * stehen in Sprachwerten ("#25, #26"), und zwischen Quelltext und Anzeige
 * liegen die Sprachdateien.
 *
 * Rueckgabe: array(Zahl der Zeilen, Fehlerliste).
 */
function mv_bausteinliste_pruefen()
{
    /* Welle Bild 16 (1.1.23): drei Seiten aus marstek_bausteinliste() statt der einen Liste $mv_bausteine, die
     * bis 1.1.22 hier aus dem Quelltext von index.php gelesen wurde. Gemessen wird weiter am Text, den die
     * Oberflaeche zeigt (Sprachdatei): jeder Verweis "#n" einer Zeile zeigt auf eine KLEINERE Nummer DERSELBEN
     * Seite (keine Leitung ueber eine Seitengrenze), und kein UND/ODER hat mehr als zwei Eingaenge.
     * Gruppe 1 (1.1.25): die Liste des Musterprojekts verweist seit dem 18.10.2026 auch VORWAERTS (Steuerung #27 auf
     * #38, #36 auf #40 und #44) und im Kreis (#50 auf Ausgang V von #51, der Summierer der Spot-Ersparnis). Geprueft
     * wird deshalb: jeder Verweis zeigt auf eine VORHANDENE Zeile derselben Seite und nie auf die eigene. */
    if (!function_exists('marstek_bausteinliste')) {
        return array(0, array('marstek_bausteinliste() fehlt - diese Zeile misst nichts'));
    }
    $fehler = array();
    $n = 0;
    foreach (marstek_bausteinliste() as $s) {
        $anzahl = count($s['zeilen']);
        foreach ($s['zeilen'] as $z) {
            $n++;
            $nr = (int) $z[0];
            if ($z[1] === '' || $z[2] === '' || strpos($z[1], 'LOX.') === 0) {
                $fehler[] = sprintf('%s #%d: Zeile fehlt in der Sprachdatei', $s['seite'], $nr);
                continue;
            }
            if (preg_match_all('/#(\d+)/', (string) $z[4], $t)) {
                foreach ($t[1] as $verweis) {
                    if ((int) $verweis === $nr) {
                        $fehler[] = sprintf('%s #%d verweist auf #%s', $s['seite'], $nr, $verweis);
                    } elseif ((int) $verweis < 1 || (int) $verweis > $anzahl) {
                        $fehler[] = sprintf('%s #%d verweist auf #%s, das es nicht gibt', $s['seite'], $nr, $verweis);
                    }
                }
            }
            // Ein UND oder ODER hat zwei Eingaenge - nicht drei.
            if (in_array($z[1], array('UND', 'ODER', 'AND', 'OR'), true) && substr_count((string) $z[4], '#') > 2) {
                $fehler[] = sprintf('%s #%d: ein %s mit mehr als zwei Eingaengen', $s['seite'], $nr, $z[1]);
            }
        }
    }
    return array($n, $fehler);
}

/**
 * Gruppe 1 (1.1.25): die Einrichtungspruefung der Befehlsbruecke (dasselbe wie "befehlsbruecke.php --pruefen",
 * hier im selben Prozess ueber bb_pruefen()). Rueckgabe array(true|false, Text).
 */
function mv_bruecke_pruefen()
{
    list(, $fehler) = marstek_befehle_tabelle();
    if (!function_exists('bb_pruefen')) {
        return array(false, $fehler);
    }
    ob_start();
    $rc = bb_pruefen();
    $aus = (string) ob_get_clean();
    $zeilen = array_values(array_filter(explode("\n", $aus), 'strlen'));
    $fehl = array_values(array_filter($zeilen, function ($l) { return strpos($l, '[FEHL]') === 0; }));
    return array($rc === 0 && !$fehl, sprintf(marstek_t('TEST.BRUECKE_PRUEFEN_TEXT'), count($zeilen), count($fehl),
        $fehl ? ': ' . trim(substr($fehl[0], 6)) : ''));
}

/**
 * Gruppe 1 (1.1.25): ist jeder Name der Namenstabelle (Schritt 2 des Reiters "Einbindung in Loxone") der
 * Gateway-Name eines Themas, das das Plugin veroeffentlicht (marstek_mqtt_themen(), die ihrerseits gegen den
 * Sendecode gehalten wird - Zeile "Themen"), und traegt die Hakenliste fuer Gateway Fassung 2 dieselben Namen?
 * Ein Eingang, der nicht genau so heisst, bekaeme in Loxone beim ersten Wert einen Zwilling. Fuer Werte ueber das
 * Gateway gibt es keine Importvorlage (Hausherr 19.10.2026). Rueckgabe array(true|false, Text).
 */
function mv_namenstabelle_pruefen()
{
    $erlaubt = array();
    $devs = marstek_devices();
    foreach (array_keys(marstek_mqtt_themen(true)) as $t) {
        foreach ($devs ? array_keys($devs) : array(1) as $dev) {
            $basis = (strpos($t, 'rang_') === 0 || strpos($t, 'status/') === 0);
            $erlaubt[marstek_gateway_name($t, $basis ? 1 : $dev)] = true;
        }
    }
    $namen = array();
    $ohne = array();
    foreach (marstek_mqtt_namenstabelle() as $z) {
        $namen[] = $z['name'];
        if (!isset($erlaubt[$z['name']])) {
            $ohne[] = $z['name'];
        }
    }
    if ($ohne) {
        return array(false, sprintf(marstek_t('TEST.NAMEN_FEHLT'), implode(', ', array_slice($ohne, 0, 5))));
    }
    $haken = array();
    foreach (marstek_mqtt_hakenliste() as $h) {
        $haken[] = $h['name'];
    }
    $a = $namen;
    sort($a);
    sort($haken);
    if ($a !== $haken || count(array_unique($namen)) !== count($namen)) {
        return array(false, sprintf(marstek_t('TEST.NAMEN_HAKEN'), count($namen), count($haken)));
    }
    return array($namen !== array(), sprintf(marstek_t('TEST.NAMEN_TEXT'), count($namen)));
}

/** Jede erzeugbare Vorlage durch den Parser schicken. Rueckgabe: array(gut, gesamt, fehler). */
function mv_vorlagen_pruefen()
{
    $gut = 0; $gesamt = 0; $fehler = array();
    /* 1.1.39 (fremder Pruefer M5): SimpleXML liegt auf Debian im Paket php-xml, das dpkg/apt nicht nachzieht. Ohne die
     * Erweiterung brach hier der ganze Reiter Test mit "Call to undefined function" ab (gemessen in WSL mit PHP ohne
     * xml-Erweiterungen). Jetzt der dritte Ausgang "nicht feststellbar" (gesamt -1) - Wache wie Raumklima 0.11.40. */
    if (!function_exists('simplexml_load_string')) {
        return array(0, -1, array());
    }
    $alt = libxml_use_internal_errors(true);
    foreach (marstek_vorlagen_alle() as $name => $inhalt) {
        $gesamt++;
        if (simplexml_load_string($inhalt) !== false) {
            $gut++;
        } else {
            $fehler[] = $name;
        }
        libxml_clear_errors();
    }
    libxml_use_internal_errors($alt);
    return array($gut, $gesamt, $fehler);
}

/**
 * Der Reiter Test.
 *
 * $aktiv sagt, ob der Reiter gerade offen ist. Die teuren Zeilen - der
 * Endpunktaufruf - laufen NUR dann: index.php rendert alle fuenf Reiter in
 * das HTML, und eine Selbstpruefung, die etwas kostet, liefe sonst bei jedem
 * Seitenaufbau mit.
 */
function mv_test_seite($ft, $plugindir, array $cfg, array $devices, $suchergebnis, $suchmeldung, $aktiv = true)
{
    // Der Maskierhelfer liegt in der Bibliothek. Bis 1.1.4 gab es ihn
    // dreimal: hier als Closure, in index.php als globale Funktion e() und
    // in marstek_lib.php als marstek_e().
    ?>
<h2><?= marstek_e(marstek_t('TEST.H_SELBSTPRUEFUNG')) ?></h2>
<div class="sm-hinweis"><?= marstek_t('TEST.SELBSTPRUEFUNG_ERKLAERUNG') ?></div>
<?php if (!$aktiv) { ?>
<div class="sm-alert sm-info"><?= marstek_e(marstek_t('TEST.REITER_OEFFNEN')) ?></div>
<?php } else {
    $befund = marstek_befund();
    $zustand = marstek_config_zustand();
    $h = marstek_herzstand();
    ?>
<table class="sm-tbl">
<?php
    // --- Gesamtbefund (dieselbe Funktion, die Healthcheck und Meldung benutzen)
    mv_pruefzeile(marstek_t('TEST.Z_BEFUND'),
        (int) $befund['schwere'] >= 5 ? true : ((int) $befund['schwere'] === 4 ? null : false),
        $befund['text']);

    // --- Konfiguration
    $ztexte = array(
        'ok' => marstek_t('TEST.KONFIG_OK'),
        'leer' => marstek_t('TEST.KONFIG_LEER'),
        'fehlt' => marstek_t('TEST.KONFIG_FEHLT'),
        'zweitschrift' => marstek_t('TEST.KONFIG_ZWEITSCHRIFT'),
        'kaputt' => marstek_t('TEST.KONFIG_KAPUTT'),
    );
    mv_pruefzeile(marstek_t('TEST.Z_KONFIG'), $zustand === 'ok',
        isset($ztexte[$zustand]) ? $ztexte[$zustand] : $zustand);

    $vorgaben = marstek_vorgaben();
    $mv_cdat = marstek_paths()['config'];
    $roh = is_file($mv_cdat) ? json_decode((string) @file_get_contents($mv_cdat), true) : null;
    $vorhanden = 0;
    if (is_array($roh)) {
        foreach (array_keys($vorgaben) as $k) {
            if (array_key_exists($k, $roh)) { $vorhanden++; }
        }
    }
    mv_pruefzeile(marstek_t('TEST.Z_KONFIG_VOLL'), $vorhanden === count($vorgaben),
        sprintf(marstek_t('TEST.KONFIG_VOLL_TEXT'), $vorhanden, count($vorgaben)));

    // --- Minutentakt
    if ($h['ts'] <= 0) {
        mv_pruefzeile(marstek_t('TEST.Z_TAKT'), false, marstek_t('TEST.TAKT_NIE'));
    } else {
        $alter = time() - $h['ts'];
        mv_pruefzeile(marstek_t('TEST.Z_TAKT'), $alter <= 180,
            sprintf(marstek_t('TEST.TAKT_TEXT'), date('d.m.Y H:i:s', $h['ts']), $alter, $h['zaehler']));
    }

    // --- Geraete. Ueber eine leere Menge wird nicht geurteilt.
    if (!$devices) {
        mv_pruefzeile(marstek_t('TEST.Z_GERAETE'), false, marstek_t('TEST.KEIN_GERAET'));
    } else {
        mv_pruefzeile(marstek_t('TEST.Z_GERAETE'), true, sprintf(marstek_t('TEST.GERAETE_ANZAHL'), count($devices)));
        if ($h['ts'] <= 0) {
            mv_pruefzeile(marstek_t('TEST.Z_ANTWORTEN'), null, marstek_t('TEST.ANTWORTEN_OHNE_TAKT'));
        } else {
            foreach ($devices as $n => $d) {
                $c = marstek_tmpdir() . '/status_dev' . $n . '.json';
                $st = is_file($c) ? json_decode((string) @file_get_contents($c), true) : null;
                if (!is_array($st)) {
                    mv_pruefzeile($d['name'], null, marstek_t('TEST.NOCH_NICHT_ABGEFRAGT'));
                } else {
                    $mess = (int) (isset($st['mess']) ? $st['mess'] : 0);
                    mv_pruefzeile($d['name'], !empty($st['ok']),
                        (!empty($st['ok']) ? sprintf(marstek_t('TEST.GERAET_OK'), $st['soc'], (int) $st['ms'])
                                           : marstek_t('TEST.GERAET_STUMM'))
                        . ($mess > 0 ? ' - ' . sprintf(marstek_t('TEST.LETZTE_MESSUNG'), date('d.m. H:i:s', $mess)) : ''));
                }
            }
        }
        // Kapazitaet - nur ein Hinweis, kein Kreuz: sie ist fuer den
        // Regelbetrieb nicht noetig, nur fuer die Summe.
        if (count($devices) > 1) {
            $ohne = array();
            foreach ($devices as $d) {
                if ($d['kwh'] <= 0) { $ohne[] = $d['name']; }
            }
            mv_pruefzeile(marstek_t('TEST.Z_KAPAZITAET'), $ohne ? null : true,
                $ohne ? sprintf(marstek_t('TEST.KAPAZITAET_FEHLT'), implode(', ', $ohne))
                      : marstek_t('TEST.KAPAZITAET_OK'));
        }
    }

    // --- Ausfaelle. Die Zahl faellt aus dem Zaehler ab, der ohnehin die
    //     Grundlage der Meldung ist - sie kostet keine weitere Messung.
    if ($devices && $h['ts'] > 0) {
        $ausfaelle = 0;
        $letzter = 0;
        foreach (array_keys($devices) as $n) {
            $a = marstek_ausfall_stand($n);
            $ausfaelle += $a['heute'];
            $letzter = max($letzter, $a['letzter']);
        }
        mv_pruefzeile(marstek_t('TEST.Z_AUSFAELLE'), $ausfaelle === 0 ? true : null,
            $ausfaelle === 0 ? marstek_t('TEST.AUSFAELLE_KEINE')
                             : sprintf(marstek_t('TEST.AUSFAELLE_TEXT'), $ausfaelle,
                                       $letzter > 0 ? date('H:i:s', $letzter) : '-'));
    }

    // --- Token und Endpunkt
    mv_pruefzeile(marstek_t('TEST.Z_TOKEN'), !empty($cfg['aktionstoken']),
        !empty($cfg['aktionstoken']) ? marstek_t('TEST.TOKEN_OK') : marstek_t('TEST.TOKEN_FEHLT'));
    if (!empty($cfg['aktionstoken'])) {
        list($ez, $et) = mv_endpunkt_probe($plugindir, (string) $cfg['aktionstoken']);
        mv_pruefzeile(marstek_t('TEST.Z_ENDPUNKT'),
            $ez === 'ok' ? true : ($ez === 'unbekannt' ? null : false), $et);
    }

    // --- Rundruf
    mv_pruefzeile(marstek_t('TEST.Z_SOCKETS'), marstek_broadcast_moeglich() ? true : null,
        marstek_broadcast_moeglich() ? marstek_t('TEST.SOCKETS_DA') : marstek_t('TEST.SOCKETS_FEHLT'));

    // --- MQTT
    $gw = marstek_mqtt_gateway_info();
    $port = marstek_mqtt_udpport();
    if (empty($cfg['mqtt_enabled'])) {
        mv_pruefzeile(marstek_t('TEST.Z_MQTT'), null, marstek_t('TEST.MQTT_AUS'));
    } else {
        mv_pruefzeile(marstek_t('TEST.Z_MQTT'), $port > 0,
            $port > 0 ? sprintf(marstek_t('TEST.MQTT_PORT'), $port) : marstek_t('TEST.MQTT_KEIN_PORT'));
        mv_pruefzeile(marstek_t('TEST.Z_GATEWAY'),
            $gw === null ? null : ($gw['autostart'] ? true : false),
            $gw === null ? marstek_t('TEST.GATEWAY_UNBEKANNT')
                         : ($gw['autostart'] ? sprintf(marstek_t('TEST.GATEWAY_OK'), $gw['fassung'] > 0 ? $gw['fassung'] : '?')
                                             : marstek_t('TEST.GATEWAY_KEIN_AUTOSTART')));
    }
    list($n_themen, $n_nur_liste, $n_nur_code) = mv_themen_pruefen();
    mv_pruefzeile(marstek_t('TEST.Z_THEMEN'),
        $n_themen > 0 && !$n_nur_liste && !$n_nur_code,
        ($n_nur_liste || $n_nur_code)
            ? sprintf(marstek_t('TEST.THEMEN_ABWEICHUNG'),
                implode(', ', array_slice($n_nur_liste, 0, 6)) ?: '-',
                implode(', ', array_slice($n_nur_code, 0, 6)) ?: '-')
            : sprintf(marstek_t('TEST.THEMEN_TEXT'), $n_themen, $n_themen));

    // --- Gruppe 1 (1.1.25): Befehlsbruecke und Namenstabelle
    list($mv_bz_ok, $mv_bz_text) = marstek_bruecke_zustand();
    mv_pruefzeile(marstek_t('TEST.Z_BRUECKE'), $mv_bz_ok, $mv_bz_text);
    // 1.1.41: faellt das Themen-Praefix auf einen gemeinsamen Bereich unter haus/ (Regeln/07)?
    $mv_hb = marstek_pruef_praefix_haus($cfg);
    mv_pruefzeile(marstek_t('HAUSBEREICH.F_TEST'),
                  $mv_hb[0] === 1 ? true : ($mv_hb[0] === 0 ? false : null), $mv_hb[1]);
    list($mv_bp_ok, $mv_bp_text) = mv_bruecke_pruefen();
    mv_pruefzeile(marstek_t('TEST.Z_BRUECKE_PRUEFEN'), $mv_bp_ok, $mv_bp_text);
    list($mv_vm_ok, $mv_vm_text) = mv_namenstabelle_pruefen();
    mv_pruefzeile(marstek_t('TEST.Z_NAMEN'), $mv_vm_ok, $mv_vm_text);
    // Nachtwelle N4 (1.1.28): stehen unter MQTT-Gateway V2 die Haken der Hakenliste mit dem richtigen Noncached?
    // Liest config/system/subscriptions.json; unter V1 und bei ausgeschaltetem MQTT ein Hinweis.
    list($mv_v2s, $mv_v2t) = marstek_v2_haken_lage($cfg);
    mv_pruefzeile(marstek_t('TEST.Z_V2_HAKEN'), $mv_v2s === 2 ? null : ($mv_v2s === 1), $mv_v2t);

    // --- Vorlagen
    list($v_gut, $v_ges, $v_fehler) = mv_vorlagen_pruefen();
    if ($v_ges < 0) {
        mv_pruefzeile(marstek_t('TEST.Z_VORLAGEN'), null, marstek_t('TEST.VORLAGEN_KEIN_XML'));   // 1.1.39 (M5)
    } else {
    mv_pruefzeile(marstek_t('TEST.Z_VORLAGEN'), $v_ges > 0 && $v_gut === $v_ges,
        $v_ges === 0 ? marstek_t('TEST.VORLAGEN_KEINE')
                     : sprintf(marstek_t('TEST.VORLAGEN_TEXT'), $v_gut, $v_ges)
                       . ($v_fehler ? ' - ' . implode(', ', $v_fehler) : ''));
    }

    list($mv_bg, $mv_bs) = schaubild_pruefzeile(require __DIR__ . '/schaubild_linie.php');
    mv_pruefzeile(marstek_t('SCHAUBILD.PRUEFUNG'), (bool) $mv_bg, $mv_bs);

    // --- Die eigene Oberflaeche
    list($leiste, $bereiche, $liste, $formulare, $mit_token) = mv_oberflaeche_zaehlen();
    mv_pruefzeile(marstek_t('TEST.Z_REITER'),
        $leiste > 0 && $leiste === $bereiche && $leiste === $liste,
        sprintf(marstek_t('TEST.REITER_TEXT'), $leiste, $bereiche, $liste));
    mv_pruefzeile(marstek_t('TEST.Z_FORMULARE'),
        $formulare > 0 && $formulare === $mit_token,
        sprintf(marstek_t('TEST.FORMULARE_TEXT'), $mit_token, $formulare));

    // Setzt der Server das sm-active - an der Leiste UND an den Bereichen?
    list($sa_leiste, $sa_bereiche) = isset($GLOBALS['mv_smactive'])
        ? $GLOBALS['mv_smactive'] : array(0, 0);
    mv_pruefzeile(marstek_t('TEST.Z_SMACTIVE'),
        $sa_leiste > 0 && $sa_leiste === $leiste && $sa_bereiche === $bereiche,
        sprintf(marstek_t('TEST.SMACTIVE_TEXT'), $sa_leiste, $leiste, $sa_bereiche, $bereiche));

    // Ist der eigene Cron-Eintrag da - und ist er eine DATEI? LoxBerry
    // fuehrt in diesen Ordnern nur Dateien aus; ein gleichnamiges
    // Verzeichnis aus einer aelteren Fassung blockiert dieselbe Stelle.
    $mv_home = marstek_paths()['lbhome'];
    if ($mv_home === '') {
        mv_pruefzeile(marstek_t('TEST.Z_CRON'), null, marstek_t('TEST.CRON_UNBEKANNT'));
    } else {
        $mv_cron = $mv_home . '/system/cron/cron.01min/' . $plugindir;
        $mv_andere = array();
        foreach (array('cron.03min', 'cron.05min', 'cron.10min', 'cron.15min',
                       'cron.30min', 'cron.hourly') as $mv_o) {
            if (file_exists($mv_home . '/system/cron/' . $mv_o . '/' . $plugindir)) {
                $mv_andere[] = $mv_o;
            }
        }
        mv_pruefzeile(marstek_t('TEST.Z_CRON'), is_file($mv_cron),
            (is_file($mv_cron) ? marstek_t('TEST.CRON_DA')
                : (is_dir($mv_cron) ? marstek_t('TEST.CRON_VERZEICHNIS')
                                    : marstek_t('TEST.CRON_FEHLT')))
            . ($mv_andere ? ' ' . sprintf(marstek_t('TEST.CRON_RESTE'),
                                          implode(', ', $mv_andere)) : ''));
    }

    // Verweist jede Zeile der Baustein-Liste nur auf KLEINERE Nummern?
    // Die Kaskade in 1.1.5 hat alles ab #27 verschoben; ohne diese Zeile
    // faellt ein vergessener Verweis erst dem Anwender auf.
    list($bl_zeilen, $bl_fehler) = mv_bausteinliste_pruefen();
    mv_pruefzeile(marstek_t('TEST.Z_BAUSTEINLISTE'),
        $bl_zeilen > 0 && !$bl_fehler,
        $bl_fehler ? implode('; ', array_slice($bl_fehler, 0, 4))
                   : sprintf(marstek_t('TEST.BAUSTEINLISTE_TEXT'), $bl_zeilen));

    // --- Mitschnitt. Er soll nicht aus Versehen stehenbleiben.
    $mbis = marstek_mitschnitt_bis();
    mv_pruefzeile(marstek_t('TEST.Z_MITSCHNITT'), $mbis ? null : true,
        $mbis ? sprintf(marstek_t('TEST.MITSCHNITT_LAEUFT'), date('H:i:s', $mbis))
              : marstek_t('TEST.MITSCHNITT_AUS'));

    // --- Spotpreise
    $r = marstek_ranks_ermitteln(false);
    mv_pruefzeile(marstek_t('TEST.Z_SPOT'), !empty($r['ok']),
        !empty($r['ok']) ? sprintf(marstek_t('TEST.SPOT_OK'), $r['n'], $r['rank'], $r['curp'])
                         : marstek_ranks_grund($r['errc']));

    // --- Gruppe 22 (1.1.27): Preisquelle (V1), Urlaubsregel (V2), haus/speicher (V5), HTTP-Lesezweig (E-E10).
    //     Alles aus Dateien (haus_quellen.json, haus_anbieter.json, Konfiguration) - keine Sitzung im Webserver.
    $mv_hc = marstek_config(false);
    $mv_hq = marstek_haus_quellen();
    list($mv_pq, $mv_pg) = marstek_preis_quelle($mv_hc, $mv_hq);
    if ($mv_pq === 'haus') {
        $mv_pw = $mv_hq['strompreis']['werte'];
        $mv_pn = count(explode(';', (string) $mv_pw['vorschau']));
        mv_pruefzeile(marstek_t('TEST.Z_PREISQUELLE'), true, sprintf(marstek_t('TEST.PREISQUELLE_HAUS'),
            preg_replace('/[^a-z]/', '', (string) (isset($mv_pw['anbieter']) ? $mv_pw['anbieter'] : '')), (int) $mv_pw['raster'],
            $mv_pn, date('d.m. H:i', (int) $mv_pw['ab']), marstek_haus_alter(time() - (int) $mv_hq['strompreis']['seit'])));
    } else {
        $mv_ps = is_file(marstek_tmpdir() . '/spot_schritt') ? (int) @file_get_contents(marstek_tmpdir() . '/spot_schritt') : 0;
        $mv_pgt = marstek_t('TEST.PREISQUELLE_GRUND_' . strtoupper($mv_pg));
        if ($mv_pg === 'schweigt') {
            $mv_seit = isset($mv_hq['strompreis']['seit']) ? (int) $mv_hq['strompreis']['seit'] : 0;
            $mv_pgt = $mv_seit > 0 ? sprintf(marstek_t('TEST.PREISQUELLE_SCHWEIGT_SEIT'), marstek_haus_alter(time() - $mv_seit))
                                   : marstek_t('TEST.PREISQUELLE_SCHWEIGT_NIE');
        }
        mv_pruefzeile(marstek_t('TEST.Z_PREISQUELLE'), $mv_pg === 'aus' ? true : null,
            sprintf(marstek_t('TEST.PREISQUELLE_EIGEN'), $mv_pgt)
            . ($mv_ps > 0 && $mv_ps < 3600 ? ' ' . sprintf(marstek_t('TEST.PREISQUELLE_SCHRITT'), $mv_ps) : ''));
    }
    $mv_ul = marstek_urlaub_lage_kalender($mv_hc, $mv_hq);   // 1.1.39 (E3): die Zeile zeigt den Kalender, die Abwesenheit hat ihre eigene
    if ($mv_ul === 'aus') {
        mv_pruefzeile(marstek_t('TEST.Z_URLAUB'), true, marstek_t('TEST.URLAUB_AUS'));
    } elseif ($mv_ul === 'urlaub') {
        mv_pruefzeile(marstek_t('TEST.Z_URLAUB'), true, sprintf(marstek_t('TEST.URLAUB_JA'),
            (int) $mv_hc['urlaub_soc_min'], (int) $mv_hc['urlaub_soc_max']));
    } elseif ($mv_ul === 'kein_urlaub') {
        mv_pruefzeile(marstek_t('TEST.Z_URLAUB'), true, marstek_t('TEST.URLAUB_NEIN'));
    } else {
        $mv_ks = isset($mv_hq['kalender']['seit']) ? (int) $mv_hq['kalender']['seit'] : 0;
        mv_pruefzeile(marstek_t('TEST.Z_URLAUB'), null, $mv_ks > 0 && time() - $mv_ks <= MARSTEK_HAUS_FRIST
            ? marstek_t('TEST.URLAUB_DATUM') : ($mv_ks > 0 ? sprintf(marstek_t('TEST.URLAUB_SCHWEIGT_SEIT'), marstek_haus_alter(time() - $mv_ks))
            : marstek_t('TEST.URLAUB_SCHWEIGT_NIE')));
    }
    $mv_ub = is_file(marstek_tmpdir() . '/urlaub_letzte.json')
        ? json_decode((string) @file_get_contents(marstek_tmpdir() . '/urlaub_letzte.json'), true) : null;
    if ($mv_ul !== 'aus' && is_array($mv_ub) && isset($mv_ub['zeit'])) {
        mv_pruefzeile(marstek_t('TEST.Z_URLAUB_LETZTE'), null, sprintf(marstek_t('TEST.URLAUB_LETZTE'),
            date('d.m. H:i:s', (int) $mv_ub['zeit']), (int) $mv_ub['dev'], (int) $mv_ub['p'],
            preg_replace('/[^A-Z_]/', '', (string) $mv_ub['grund'])));
    }
    // 1.1.39 (E1): PV-Prognose aus haus/pv fuer die aWATTar-Kopplung
    $mv_pvl = marstek_pv_lage($mv_hc, $mv_hq);
    if ($mv_pvl['lage'] === 'aus') {
        mv_pruefzeile(marstek_t('TEST.Z_PV'), true, marstek_t('TEST.PV_AUS'));
    } elseif ($mv_pvl['lage'] === 'genug' || $mv_pvl['lage'] === 'zu_wenig') {
        mv_pruefzeile(marstek_t('TEST.Z_PV'), true, sprintf(marstek_t($mv_pvl['lage'] === 'genug' ? 'TEST.PV_GENUG' : 'TEST.PV_ZU_WENIG'),
            $mv_pvl['wert'], number_format((float) $mv_pvl['kwh'], 2, '.', ''), (int) $mv_pvl['schwelle']));
    } else {
        mv_pruefzeile(marstek_t('TEST.Z_PV'), null, marstek_t('TEST.PV_' . strtoupper($mv_pvl['lage'])));
    }
    // 1.1.39 (E2): Entladesperre beim E-Auto-Laden (haus/fahrzeug)
    $mv_fzl = marstek_fahrzeug_lage($mv_hc, $mv_hq);
    if ($mv_fzl['lage'] === 'aus') {
        mv_pruefzeile(marstek_t('TEST.Z_FAHRZEUG'), true, marstek_t('TEST.FAHRZEUG_AUS'));
    } elseif ($mv_fzl['lage'] === 'kein_fahrzeug') {
        mv_pruefzeile(marstek_t('TEST.Z_FAHRZEUG'), null, marstek_t('TEST.FAHRZEUG_KEINES'));
    } else {
        $mv_fzt = array();
        foreach ($mv_fzl['fahrzeuge'] as $mv_fzn => $mv_fzs) {
            $mv_fzt[] = $mv_fzn . ': ' . marstek_t('TEST.FAHRZEUG_' . strtoupper($mv_fzs));
        }
        mv_pruefzeile(marstek_t('TEST.Z_FAHRZEUG'), $mv_fzl['lage'] === 'schweigt' ? null : true,
            sprintf(marstek_t('TEST.FAHRZEUG_LAGE_' . strtoupper($mv_fzl['lage'])), implode(', ', $mv_fzt)));
    }
    $mv_fzb = is_file(marstek_tmpdir() . '/fahrzeug_letzte.json')
        ? json_decode((string) @file_get_contents(marstek_tmpdir() . '/fahrzeug_letzte.json'), true) : null;
    if ($mv_fzl['lage'] !== 'aus' && is_array($mv_fzb) && isset($mv_fzb['zeit'])) {
        mv_pruefzeile(marstek_t('TEST.Z_FAHRZEUG_LETZTE'), null, sprintf(marstek_t('TEST.FAHRZEUG_LETZTE'),
            date('d.m. H:i:s', (int) $mv_fzb['zeit']), (int) $mv_fzb['dev'], (int) $mv_fzb['p'],
            preg_replace('/[^A-Z_]/', '', (string) $mv_fzb['grund'])));
    }
    // 1.1.39 (E3): lange Abwesenheit wie Urlaub (haus/anwesenheit)
    $mv_abl = marstek_abwesend_lage($mv_hc, $mv_hq);
    $mv_abs = $mv_abl['seit'] > 0 ? date('d.m. H:i', (int) $mv_abl['seit']) : '-';
    if ($mv_abl['lage'] === 'aus') {
        mv_pruefzeile(marstek_t('TEST.Z_ABWESEND'), true, marstek_t('TEST.ABWESEND_AUS'));
    } elseif ($mv_abl['lage'] === 'da') {
        mv_pruefzeile(marstek_t('TEST.Z_ABWESEND'), true, marstek_t('TEST.ABWESEND_DA'));
    } elseif ($mv_abl['lage'] === 'weg_kurz') {
        mv_pruefzeile(marstek_t('TEST.Z_ABWESEND'), true, sprintf(marstek_t('TEST.ABWESEND_KURZ'), $mv_abs, (int) $mv_abl['stunden']));
    } elseif ($mv_abl['lage'] === 'abwesend') {
        mv_pruefzeile(marstek_t('TEST.Z_ABWESEND'), true, sprintf(marstek_t('TEST.ABWESEND_JA'), $mv_abs, (int) $mv_abl['stunden'],
            (int) $mv_hc['urlaub_soc_min'], (int) $mv_hc['urlaub_soc_max']));
    } else {
        mv_pruefzeile(marstek_t('TEST.Z_ABWESEND'), null, marstek_t('TEST.ABWESEND_SCHWEIGT'));
    }
    if (empty($mv_hc['haus_speicher_ein'])) {
        mv_pruefzeile(marstek_t('TEST.Z_HAUS_SPEICHER'), true, marstek_t('TEST.HAUS_SPEICHER_AUS'));
    } elseif (empty($mv_hc['mqtt_enabled'])) {
        mv_pruefzeile(marstek_t('TEST.Z_HAUS_SPEICHER'), false, marstek_t('TEST.HAUS_SPEICHER_OHNE_MQTT'));
    } else {
        $mv_hw = marstek_haus_speicher_werte();
        $mv_ha = is_file(marstek_tmpdir() . '/haus_anbieter.json')
            ? json_decode((string) @file_get_contents(marstek_tmpdir() . '/haus_anbieter.json'), true) : null;
        $mv_hal = is_array($mv_ha) && isset($mv_ha['zeit'])
            ? sprintf(marstek_t('TEST.HAUS_SPEICHER_SITZUNG'), date('H:i:s', (int) $mv_ha['zeit']),
                      preg_replace('/[^a-z_]/', '', (string) $mv_ha['lage']))
            : marstek_t('TEST.HAUS_SPEICHER_NOCH_NIE');
        /* Nachzug Anbieterregel (1.1.28): erst die Rolle (marstek_haus_rolle_zeile()); wartet die Installation,
         * steht nur die Lage der Regel da - ein bewusstes Warten ist ein Punkt, kein Kreuz. */
        $mv_hz = marstek_haus_regel_zustand($mv_hc);
        list($mv_hzs, $mv_hzt) = marstek_haus_rolle_zeile($mv_hz);
        if ($mv_hz['rolle'] !== 'anbieter') {
            mv_pruefzeile(marstek_t('TEST.Z_HAUS_SPEICHER'), $mv_hzs, $mv_hzt);
        } else {
            mv_pruefzeile(marstek_t('TEST.Z_HAUS_SPEICHER'),
                $mv_hzs === true && is_array($mv_ha) && isset($mv_ha['lage']) && $mv_ha['lage'] === 'ok',
                $mv_hzt . ' ' . sprintf(marstek_t('TEST.HAUS_SPEICHER_AN'), $mv_hw['soc'], $mv_hw['kwh'], $mv_hw['leistung'],
                $mv_hw['richtung']) . ' ' . $mv_hal);
        }
    }
    mv_pruefzeile(marstek_t('TEST.Z_LESEZWEIG'), true, marstek_t(!empty($mv_hc['endpunkt_ein'])
        ? 'TEST.LESEZWEIG_AN' : 'TEST.LESEZWEIG_AUS'));

    // --- Schreiber-Wache (Energie-1 C1, Entscheidung Nr. 25). Die Einstellungen
    //     frisch aus der Datei: $cfg traegt nach einer Beanstandung die
    //     abgewiesene Eingabe (X-2). Ueber eine leere Menge wird nicht geurteilt.
    $mv_w = marstek_wache_einstellungen(marstek_config());
    $mv_wfs = 60 * $mv_w['wache_fenster_min'];
    $mv_wliste = array();
    if ($mv_w['wache_ein'] !== 1) {
        mv_pruefzeile(marstek_t('TEST.Z_WACHE'), null, marstek_t('TEST.WACHE_AUS'));
    } elseif (!$devices) {
        mv_pruefzeile(marstek_t('TEST.Z_WACHE'), null, marstek_t('TEST.KEIN_GERAET'));
    }
    foreach ($devices as $mv_n => $mv_d) {
        list($mv_wz, $mv_we) = marstek_wache_lesen($mv_n);
        $mv_wliste[$mv_n] = $mv_we;
        if ($mv_w['wache_ein'] !== 1) {
            continue;
        }
        $mv_wf = array();
        foreach ($mv_we as $mv_x) {
            if (abs(time() - $mv_x['zuletzt']) < $mv_wfs) {
                $mv_wf[] = mv_schreiber_name($mv_x);
            }
        }
        $mv_wfrage = sprintf(marstek_t('TEST.Z_WACHE_GERAET'), $mv_d['name']);
        if ($mv_wz === 'merker') {
            mv_pruefzeile($mv_wfrage, false, marstek_t('TEST.WACHE_MERKER'));
        } elseif (!$mv_wf) {
            mv_pruefzeile($mv_wfrage, null, sprintf(marstek_t('TEST.WACHE_KEINE'), $mv_w['wache_fenster_min']));
        } elseif (count($mv_wf) === 1) {
            mv_pruefzeile($mv_wfrage, true, sprintf(marstek_t('TEST.WACHE_EINER'), $mv_w['wache_fenster_min'], $mv_wf[0]));
        } else {
            mv_pruefzeile($mv_wfrage, null, sprintf(marstek_t('TEST.WACHE_MEHRERE'), count($mv_wf),
                $mv_w['wache_fenster_min'], implode(', ', $mv_wf)));
        }
    }
    list(, , $mv_wsf) = marstek_wache_sperre_urteil($mv_w, '', '');
    if ($mv_w['wache_sperren_ein'] !== 1) {
        mv_pruefzeile(marstek_t('TEST.Z_WACHE_SPERRE'), null, marstek_t('TEST.WACHE_SPERRE_AUS'));
    } elseif ($mv_wsf !== '') {
        mv_pruefzeile(marstek_t('TEST.Z_WACHE_SPERRE'), false, marstek_t('TEST.WACHE_SPERRE_LISTE'));
    } else {
        mv_pruefzeile(marstek_t('TEST.Z_WACHE_SPERRE'), true, sprintf(marstek_t('TEST.WACHE_SPERRE_AN'), $mv_w['wache_erlaubt']));
    }
    ?>
</table>

<h3 class="sm-h3"><?= marstek_e(marstek_t('TEST.H_SCHREIBER')) ?></h3>
<div class="sm-hilfe"><?= marstek_e(sprintf(marstek_t('TEST.SCHREIBER_ERKLAERUNG'), $mv_w['wache_fenster_min'])) ?></div>
<table class="sm-tbl">
<tr><th><?= marstek_e(marstek_t('TEST.SP_GERAET')) ?></th><th><?= marstek_e(marstek_t('TEST.SP_KENNUNG')) ?></th><th><?= marstek_e(marstek_t('TEST.SP_ABSENDER')) ?></th><th><?= marstek_e(marstek_t('TEST.SP_ZUERST')) ?></th><th><?= marstek_e(marstek_t('TEST.SP_ZULETZT')) ?></th><th><?= marstek_e(marstek_t('TEST.SP_ANZAHL')) ?></th><th><?= marstek_e(marstek_t('TEST.SP_ABGEWIESEN')) ?></th><th><?= marstek_e(marstek_t('TEST.SP_FENSTER')) ?></th></tr>
<?php
    $mv_wzeilen = 0;
    foreach ($mv_wliste as $mv_n => $mv_we) {
        foreach ($mv_we as $mv_x) {
            $mv_wzeilen++;
            echo '<tr><td>' . marstek_e($devices[$mv_n]['name']) . '</td><td>'
               . marstek_e($mv_x['von'] !== '' ? $mv_x['von'] : marstek_t('TEST.OHNE_KENNUNG')) . '</td><td>'
               . marstek_e($mv_x['ip'] !== '' ? $mv_x['ip'] : '?') . '</td><td>'
               . marstek_e($mv_x['erst'] > 0 ? date('d.m. H:i:s', $mv_x['erst']) : '-') . '</td><td>'
               . marstek_e(date('d.m. H:i:s', $mv_x['zuletzt'])) . '</td><td>' . (int) $mv_x['n'] . '</td><td>'
               . (int) $mv_x['abgewiesen'] . '</td><td>'
               . marstek_e(abs(time() - $mv_x['zuletzt']) < $mv_wfs ? marstek_t('TEST.JA') : marstek_t('TEST.NEIN')) . '</td></tr>';
        }
    }
    if ($mv_wzeilen === 0) {
        echo '<tr><td colspan="8">' . marstek_e(marstek_t('TEST.SCHREIBER_KEINE')) . '</td></tr>';
    }
    ?>
</table>
<?php } ?>

<h2><?= marstek_e(marstek_t('TEST.H_KNOEPFE')) ?></h2>
<div class="sm-legende">
<span><i class="sm-punkt sm-b-lesen"></i> <?= marstek_e(marstek_t('LEGENDE.LESEN')) ?></span>
<span><i class="sm-punkt sm-b-technik"></i> <?= marstek_e(marstek_t('LEGENDE.TECHNIK')) ?></span>
<span><i class="sm-punkt sm-b-aktion"></i> <?= marstek_e(marstek_t('LEGENDE.AKTION')) ?></span>
</div>

<h3 class="sm-h3"><?= marstek_e(marstek_t('TEST.H_SUCHE')) ?></h3>
<div class="sm-hilfe"><?= marstek_e(marstek_t('TEST.SUCHE_ERKLAERUNG')) ?></div>
<div class="sm-knopfreihe">
  <form action="index.php" method="post">
    <input data-role="none" type="hidden" name="formtoken" value="<?= marstek_e($ft) ?>">
    <input data-role="none" type="hidden" name="activetab" value="tab-test">
    <button data-role="none" class="sm-btn sm-b-lesen" type="submit" name="suchen" value="1"><?= marstek_e(marstek_t('TEST.K_SUCHEN')) ?></button>
  </form>
</div>
<?php if ($suchmeldung !== '') { ?><div class="sm-alert sm-warn"><?= marstek_e($suchmeldung) ?></div><?php } ?>
<?php if (is_array($suchergebnis)) {
    if (!$suchergebnis) { ?>
<div class="sm-alert sm-info"><?= marstek_e(marstek_t('TEST.SUCHE_LEER')) ?></div>
<?php } else { ?>
<table class="sm-tbl">
<tr><th><?= marstek_e(marstek_t('TEST.SP_IP')) ?></th><th><?= marstek_e(marstek_t('TEST.SP_MODELL')) ?></th><th><?= marstek_e(marstek_t('TEST.SP_FW')) ?></th><th style="width:200px;"></th></tr>
<?php foreach ($suchergebnis as $g) { ?>
<tr><td><span class="sm-mono"><?= marstek_e($g['ip']) ?></span></td><td><?= marstek_e($g['model']) ?></td><td><?= (int) $g['fw'] ?></td>
<td><form action="index.php" method="post" style="margin:0;">
<input data-role="none" type="hidden" name="formtoken" value="<?= marstek_e($ft) ?>">
<input data-role="none" type="hidden" name="activetab" value="tab-test">
<input data-role="none" type="hidden" name="modell" value="<?= marstek_e($g['model']) ?>">
<button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="uebernehmen" value="<?= marstek_e($g['ip']) ?>" style="min-width:180px;"><?= marstek_e(marstek_t('TEST.K_UEBERNEHMEN')) ?></button>
</form></td></tr>
<?php } ?>
</table>
<?php } } ?>

<h3 class="sm-h3"><?= marstek_e(marstek_t('TEST.H_TECHNIK')) ?></h3>
<?php $mv_tok = rawurlencode((string) $cfg['aktionstoken']);
// Gruppe 22 (1.1.27, E-E11): die Lesesaetze (status, energy, ranks, summe, verlauf) nur, wenn der Lesezweig an ist.
$mv_ep = !empty($cfg['endpunkt_ein']);
if (!$mv_ep) { ?>
<div class="sm-hilfe"><?= marstek_e(marstek_t('TEST.LESEZWEIG_LINKS_AUS')) ?></div>
<?php }
$mv_testdevs = $devices ? $devices : array(1 => array('name' => 'Venus E', 'modbus' => 1));
foreach ($mv_testdevs as $n => $d) {
    $q = $n > 1 ? '&amp;dev=' . (int) $n : ''; ?>
<div class="sm-small" style="margin-top:10px;"><b><?= marstek_e($d['name']) ?></b><?= $n > 1 ? ' <span class="sm-mono">&amp;dev=' . (int) $n . '</span>' : '' ?></div>
<div class="sm-knopfreihe">
<?php if ($mv_ep) { ?>
<a class="sm-btn sm-b-technik" href="/plugins/<?= marstek_e($plugindir) ?>/marstek.php?status&amp;debug=1<?= $q ?>&amp;token=<?= $mv_tok ?>" target="_blank"><?= marstek_e(marstek_t('TEST.K_STATUS')) ?></a>
<a class="sm-btn sm-b-technik" href="/plugins/<?= marstek_e($plugindir) ?>/marstek.php?verlauf=svg&amp;dev=<?= (int) $n ?>" target="_blank"><?= marstek_e(marstek_t('TEST.K_VERLAUF_SVG')) ?></a>
<a class="sm-btn sm-b-technik" href="/plugins/<?= marstek_e($plugindir) ?>/marstek.php?verlauf=json&amp;dev=<?= (int) $n ?>" target="_blank"><?= marstek_e(marstek_t('TEST.K_VERLAUF_JSON')) ?></a>
<?php } ?>
<?php if ($mv_ep && !empty($d['modbus'])) { ?>
<a class="sm-btn sm-b-technik" href="/plugins/<?= marstek_e($plugindir) ?>/marstek.php?energy&amp;debug=1<?= $q ?>&amp;token=<?= $mv_tok ?>" target="_blank"><?= marstek_e(marstek_t('TEST.K_ENERGY')) ?></a>
<?php } ?>
<a class="sm-btn sm-b-technik" href="/plugins/<?= marstek_e($plugindir) ?>/marstek.php?diag=1<?= $q ?>&amp;token=<?= $mv_tok ?>" target="_blank"><?= marstek_e(marstek_t('TEST.K_DIAG')) ?></a>
</div>
<?php } ?>
<div class="sm-knopfreihe" style="margin-top:10px;">
<?php if ($mv_ep) { ?>
<a class="sm-btn sm-b-technik" href="/plugins/<?= marstek_e($plugindir) ?>/marstek.php?ranks&amp;debug=1&amp;token=<?= $mv_tok ?>" target="_blank"><?= marstek_e(marstek_t('TEST.K_RANKS')) ?></a>
<?php } ?>
<?php if ($mv_ep && count($devices) > 1) { ?>
<a class="sm-btn sm-b-technik" href="/plugins/<?= marstek_e($plugindir) ?>/marstek.php?summe&amp;debug=1&amp;token=<?= $mv_tok ?>" target="_blank"><?= marstek_e(marstek_t('TEST.K_SUMME')) ?></a>
<?php } ?>
</div>

<h3 class="sm-h3"><?= marstek_e(marstek_t('TEST.H_TROCKEN')) ?></h3>
<div class="sm-hilfe"><?= marstek_e(marstek_t('TEST.TROCKEN_ERKLAERUNG')) ?></div>
<div class="sm-knopfreihe">
<?php foreach ($mv_testdevs as $n => $d) { $q = $n > 1 ? '&amp;dev=' . (int) $n : ''; ?>
<a class="sm-btn sm-b-technik" href="/plugins/<?= marstek_e($plugindir) ?>/marstek.php?p=800&amp;t=120&amp;dry=1<?= $q ?>&amp;token=<?= $mv_tok ?>" target="_blank"><?= marstek_e(sprintf(marstek_t('TEST.K_TROCKEN_LADEN'), $d['name'])) ?></a>
<?php } ?>
</div>

<h3 class="sm-h3"><?= marstek_e(marstek_t('TEST.H_SCHALTEN')) ?></h3>
<div class="sm-warnung"><?= marstek_e(marstek_t('TEST.SCHALTEN_WARNUNG')) ?></div>
<?php foreach ($mv_testdevs as $n => $d) { $q = $n > 1 ? '&amp;dev=' . (int) $n : ''; ?>
<div class="sm-small" style="margin-top:10px;"><b><?= marstek_e($d['name']) ?></b></div>
<div class="sm-knopfreihe">
<?php /* O6 (30.09.2026): POST mit Merkmal statt eines Verweises mit dem
       * Token in der Adresse - F5 im Ergebnisreiter schaltete bis 1.1.17 den
       * Speicher erneut. Danach leitet index.php auf den Reiter Test um. */
    foreach (array('leerlauf' => 'TEST.K_LEERLAUF', 'entladen' => 'TEST.K_ENTLADEN',
                   'laden' => 'TEST.K_LADEN', 'auto' => 'TEST.K_AUTO') as $mv_was => $mv_kn) { ?>
  <form action="index.php" method="post">
    <input data-role="none" type="hidden" name="formtoken" value="<?= marstek_e($ft) ?>">
    <input data-role="none" type="hidden" name="activetab" value="tab-test">
    <input data-role="none" type="hidden" name="schalt_dev" value="<?= (int) $n ?>">
    <button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="schalten" value="<?= marstek_e($mv_was) ?>"><?= marstek_e(marstek_t($mv_kn)) ?></button>
  </form>
<?php } ?>
</div>
<?php } ?>

<h3 class="sm-h3"><?= marstek_e(marstek_t('TEST.H_MITSCHNITT')) ?></h3>
<div class="sm-hilfe"><?= marstek_e(marstek_t('TEST.MITSCHNITT_ERKLAERUNG')) ?></div>
<div class="sm-knopfreihe">
  <form action="index.php" method="post">
    <input data-role="none" type="hidden" name="formtoken" value="<?= marstek_e($ft) ?>">
    <input data-role="none" type="hidden" name="activetab" value="tab-test">
    <button data-role="none" class="sm-btn sm-b-technik" type="submit" name="mitschnitt" value="600"><?= marstek_e(marstek_t('TEST.K_MITSCHNITT_AN')) ?></button>
  </form>
  <form action="index.php" method="post">
    <input data-role="none" type="hidden" name="formtoken" value="<?= marstek_e($ft) ?>">
    <input data-role="none" type="hidden" name="activetab" value="tab-test">
    <button data-role="none" class="sm-btn sm-b-technik" type="submit" name="mitschnitt" value="0"><?= marstek_e(marstek_t('TEST.K_MITSCHNITT_AUS')) ?></button>
  </form>
</div>
<?php $mv_mit = marstek_mitschnitt_lesen(200);
if ($mv_mit) { ?>
<div class="sm-log" style="max-height:300px;"><?= marstek_e(implode("
", $mv_mit)) ?></div>
<?php } ?>

<div class="sm-hilfe" style="margin-top:14px;"><?= marstek_t('TEST.KNOEPFE_ERKLAERUNG') ?></div>
<?php
}
