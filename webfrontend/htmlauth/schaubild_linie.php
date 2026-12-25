<?php
/** Schaubild der Linie: was gezeigt und bedient wird. Zeichnen, Pruefen und Senden macht schaubild.php. */
if (!function_exists('marstek_config')) {
    $mv_bild_ort = basename(dirname(__DIR__)) === 'plugins' ? dirname(__DIR__, 3) . '/html/plugins/' . basename(__DIR__) : dirname(__DIR__) . '/html';
    require_once $mv_bild_ort . '/marstek_lib.php';
}
if (PHP_SAPI !== 'cli' && realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) { http_response_code(403); exit; }

if (!function_exists('marstek_schaubild')) {

/** Verlauf der letzten 24 Stunden: Liste von array(Zeit, Ladestand, Leistung); fehlende Werte sind null. */
function marstek_schaubild_verlauf($nr)
{
    $aus = array();
    $ab = time() - 86400;
    foreach (array(date('Ymd', $ab), date('Ymd')) as $tag) {
        $f = marstek_paths()['datadir'] . '/history_dev' . (int) $nr . '_' . $tag . '.csv';
        foreach (is_file($f) ? (@file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: array()) : array() as $z) {
            $c = explode(';', $z);
            if (count($c) < 2 || !is_numeric($c[0]) || (int) $c[0] < $ab) { continue; }
            $aus[] = array((int) $c[0], is_numeric($c[1]) ? (float) $c[1] : null, isset($c[2]) && is_numeric($c[2]) ? (float) $c[2] : null);
        }
    }
    return $aus;
}

function marstek_schaubild_zustand($batp)
{
    if ($batp === null) { return ''; }
    if (abs($batp) <= 20) { return marstek_t('BILD.RUHT'); }
    return sprintf(marstek_t($batp > 0 ? 'BILD.LAEDT' : 'BILD.ENTLAEDT'), schaubild_zahl(abs($batp), 0, marstek_schaubild_linie()));
}

function marstek_schaubild_adresse($frage, $nr, array $c)
{
    return trim((string) $c['aktionstoken']) === '' ? '' : 'http://' . marstek_host() . '/plugins/' . marstek_paths()['plugin'] . '/marstek.php?' . $frage
        . ($nr > 1 ? '&dev=' . (int) $nr : '') . '&token=' . rawurlencode((string) $c['aktionstoken']) . '&von=loxone';
}

function marstek_schaubild()
{
    $merk = isset($GLOBALS['marstek_nur_lesen']) ? $GLOBALS['marstek_nur_lesen'] : null;
    $GLOBALS['marstek_nur_lesen'] = true;
    try {
        return marstek_schaubild_bauen();
    } finally {
        if ($merk === null) { unset($GLOBALS['marstek_nur_lesen']); } else { $GLOBALS['marstek_nur_lesen'] = $merk; }
    }
}

function marstek_schaubild_bauen()
{
    $L = marstek_schaubild_linie();
    $c = marstek_config(false);
    $geraete = marstek_devices();
    $alt_ab = 3 * max(60, (int) $c['cache_sec']);
    $schutz = !empty($c['schutz_ein']);
    $plaetze = array(1 => array(array(76, 50)), 2 => array(array(16, 50), array(84, 50)), 3 => array(array(16, 24), array(84, 24), array(50, 84)), 4 => array(array(16, 24), array(84, 24), array(16, 78), array(84, 78)));
    $platz = isset($plaetze[count($geraete)]) ? $plaetze[count($geraete)] : array();
    $haus = array('id' => 'haus', 'name' => marstek_t('BILD.HAUSNETZ'), 'platz' => count($geraete) === 1 ? array(24, 50) : array(50, count($geraete) === 3 ? 34 : 50), 'symbol' => 'haus', 'einheit' => 'W', 'wert' => null, 'unter' => '');
    $knoten = array();
    $kanten = array();
    $ringe = array();
    $soc = array();
    $watt = array();
    $karten = array();
    $regler = array();
    $weg = array();
    $stand = null;
    $summe = null;
    foreach ($geraete as $nr => $g) {
        $f = marstek_paths()['tmp'] . '/status_dev' . (int) $nr . '.json';
        $w = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
        $w = is_array($w) ? $w : array();
        $zeit = isset($w['mess']) ? (int) $w['mess'] : 0;
        $ok = !empty($w['ok']) && time() - $zeit <= $alt_ab;
        $zahl = function ($k) use ($w, $zeit) { return $zeit > 0 && isset($w[$k]) && is_numeric($w[$k]) && (!isset($w['feldzeit']) || isset($w['feldzeit'][$k])) ? $w[$k] + 0 : null; };
        if ($zeit > 0) { $stand = max((int) $stand, $zeit); }
        if (!$ok) { $weg[] = $g['name']; }
        $s = $zahl('soc');
        $batp = $ok ? $zahl('batp') : null;
        if ($batp !== null) { $summe = (float) $summe + $batp; }
        $text = $ok ? marstek_schaubild_zustand($batp) : marstek_t('BILD.WEG');
        if (isset($platz[count($knoten)])) {
            $knoten[] = array('id' => 'speicher' . $nr, 'name' => $g['name'], 'platz' => $platz[count($knoten)], 'symbol' => 'speicher', 'wert' => $s, 'einheit' => '%', 'unter' => $text, 'art' => $ok ? 'gut' : 'grau');
            $kanten[] = array('von' => 'haus', 'nach' => 'speicher' . $nr, 'wert' => $batp, 'einheit' => 'W');
        }
        $ringe[] = array('name' => $g['name'], 'wert' => $s, 'einheit' => '%', 'min' => 0, 'max' => 100, 'unter' => $text, 'art' => $s === null || !$ok ? 'grau' : ($schutz && $s <= (int) $c['soc_min'] ? 'warn' : 'gut'),
            'marken' => $schutz ? array(array('name' => marstek_t('BILD.SCHUTZ_UNTEN'), 'wert' => (int) $c['soc_min']), array('name' => marstek_t('BILD.SCHUTZ_OBEN'), 'wert' => (int) $c['soc_max'])) : array());
        $p1 = array();
        $p2 = array();
        foreach (marstek_schaubild_verlauf($nr) as $p) { $p1[] = array($p[0], $p[1]); $p2[] = array($p[0], $p[2]); }
        if ($p1) { $soc[] = array('name' => $g['name'], 'punkte' => $p1); $watt[] = array('name' => $g['name'], 'punkte' => $p2); }

        $so = marstek_soll_lesen($nr);
        $soll = $so['p'] !== null && time() - $so['ts'] <= $so['t'] ? $so['p'] : null;
        $werte = array(array(marstek_t('BILD.SOLL'), schaubild_mit($soll, array('einheit' => 'W'), $L)), array(marstek_t('BILD.TEMP'), schaubild_mit($zahl('temp'), array('einheit' => '°C', 'stellen' => 1), $L)));
        $vor = $nr > 1 ? $nr . '/' : '';
        $rk = array('sollwert_' . $nr);
        $regler[] = array('id' => 'sollwert_' . $nr, 'name' => marstek_t('BILD.R_SOLL'), 'befehl' => $vor . 'sollwert', 'min' => -$g['pmax_discharge'], 'max' => $g['pmax_charge'], 'schritt' => 50, 'einheit' => 'W', 'wert' => $soll, 'anfang' => 0,
            'hilfe' => marstek_t('BILD.H_SOLL'), 'frage' => sprintf(marstek_t('BILD.F_SOLL'), $g['name']), 'http' => marstek_schaubild_adresse('p={w}&t=240', $nr, $c));
        foreach (count($geraete) <= 2 ? array('auto', 'ai') : array('auto') as $m) {
            $rk[] = $m . '_' . $nr;
            $regler[] = array('id' => $m . '_' . $nr, 'name' => marstek_t($m === 'auto' ? 'BILD.R_AUTO' : 'BILD.R_AI'), 'befehl' => $vor . 'modus_' . $m, 'rueckmeldung' => false,
                'frage' => sprintf(marstek_t('BILD.F_MODUS'), $g['name']), 'http' => marstek_schaubild_adresse('mode=' . $m, $nr, $c));
        }
        $karten[] = array('name' => $g['name'], 'text' => $text, 'lage' => !$ok ? 'weg' : ($batp !== null && abs($batp) > 20 ? 'an' : 'aus'), 'werte' => $werte, 'regler' => $rk);
    }
    if ($summe !== null) {
        $haus['wert'] = abs($summe);
        $haus['unter'] = abs($summe) <= 20 ? '' : marstek_t($summe > 0 ? 'BILD.GIBT' : 'BILD.NIMMT');
    }

    $eins = count($geraete) === 1 ? reset($geraete) : null;
    $preise = array();
    $r = marstek_ranks_ermitteln(true);
    foreach ($r['list'] as $ts => $eur) {
        $preise[] = array('name' => date('G', $ts) === '0' ? schaubild_wochentag($ts, $L) : date('G', $ts), 'text' => schaubild_wochentag($ts, $L) . ' ' . date('H:i', $ts), 'wert' => $eur * 100, 'jetzt' => $ts <= time() && time() < $ts + 3600,
            'art' => $eur === $r['minp'] ? 'gut' : ($eur === $r['maxp'] ? 'warn' : ''));
    }
    $teile = array(
        array('art' => 'fluss', 'id' => 'fluss', 'titel' => marstek_t('BILD.T_FLUSS'), 'text' => marstek_t('BILD.X_FLUSS'), 'leer' => marstek_t('BILD.LEER_GERAET'), 'schwelle' => 20,
            'knoten' => $knoten ? array_merge(array($haus), $knoten) : array(), 'kanten' => $kanten),
        array('art' => 'ring', 'id' => 'ladestand', 'titel' => marstek_t('BILD.T_RING'), 'ringe' => $ringe, 'leer' => marstek_t('BILD.LEER_GERAET')),
        array('art' => 'verlauf', 'id' => 'soc', 'titel' => marstek_t('BILD.T_SOC'), 'text' => marstek_t($schutz ? 'BILD.X_SOC' : 'BILD.X_SOC_AUS'), 'einheit' => '%', 'min' => 0, 'max' => 100, 'reihen' => $soc, 'leer' => marstek_t('BILD.LEER_VERLAUF'),
            'linien' => array(array('name' => marstek_t('BILD.SCHUTZ_UNTEN'), 'wert' => (int) $c['soc_min'], 'art' => $schutz ? 'warn' : 'grau', 'regler' => 'soc_min'),
                              array('name' => marstek_t('BILD.SCHUTZ_OBEN'), 'wert' => (int) $c['soc_max'], 'art' => $schutz ? 'warn' : 'grau', 'regler' => 'soc_max'))),
        array('art' => 'verlauf', 'id' => 'leistung', 'titel' => marstek_t('BILD.T_WATT'), 'text' => marstek_t('BILD.X_WATT'), 'einheit' => 'W', 'reihen' => $watt, 'leer' => marstek_t('BILD.LEER_VERLAUF'),
            'linien' => $eins ? array(array('name' => marstek_t('BILD.MAX_LADEN'), 'wert' => $eins['pmax_charge'], 'art' => 'grau'), array('name' => marstek_t('BILD.MAX_ENTLADEN'), 'wert' => -$eins['pmax_discharge'], 'art' => 'grau')) : array()),
        array('art' => 'balken', 'id' => 'preise', 'titel' => marstek_t('BILD.T_PREISE'), 'text' => marstek_t('BILD.X_PREISE'), 'einheit' => 'ct/kWh', 'stellen' => 1, 'balken' => $preise, 'leer' => marstek_t('BILD.LEER_PREISE')));
    if ($karten) { $teile[] = array('art' => 'karten', 'id' => 'geraete', 'titel' => marstek_t('BILD.T_GERAETE'), 'karten' => $karten); }
    $regler[] = array('id' => 'soc_min', 'name' => marstek_t('BILD.R_SOC_MIN'), 'einstellung' => true, 'art' => 'ganz', 'min' => 0, 'max' => 50, 'einheit' => '%', 'wert' => (int) $c['soc_min']);
    $regler[] = array('id' => 'soc_max', 'name' => marstek_t('BILD.R_SOC_MAX'), 'einstellung' => true, 'art' => 'ganz', 'min' => 50, 'max' => 100, 'einheit' => '%', 'wert' => (int) $c['soc_max']);
    return array('stand' => $stand, 'alt_ab' => $alt_ab, 'hinweis' => $weg ? sprintf(marstek_t('BILD.M_WEG'), implode(', ', $weg)) : '', 'teile' => $teile, 'regler' => $regler);
}

function marstek_schaubild_speichern($block)
{
    $c = marstek_config();
    $c['schaubild'] = $block;
    return marstek_cfg_schreiben($c) ? true : marstek_t('MELD.SPEICHERN_FEHLGESCHLAGEN');
}

function marstek_schaubild_einstellen($id, $wert)
{
    if (!in_array($id, array('soc_min', 'soc_max'), true)) { return marstek_t('PRUEF.GESTALT'); }
    $c = marstek_config();
    $c[$id] = (int) $wert;
    $g = marstek_wert_pruefen($id, $c[$id]);
    if ($g !== '') { return $g; }
    foreach (marstek_cfg_kreuzmaengel($c) as $x) { return $x; }
    return marstek_cfg_schreiben($c) ? true : marstek_t('MELD.SPEICHERN_FEHLGESCHLAGEN');
}

/** Die Befehle der Bruecke je Speicher ausgeschrieben, damit sperre() den Speicher kennt; Quelle ist die Oberflaeche. */
function marstek_schaubild_befehle()
{
    $bin = marstek_bin_dir();
    if ($bin === '') { return array(); }
    $z = require $bin . '/befehle_zuordnung.php';
    foreach (array_keys(marstek_devices()) as $nr) {
        foreach (array('sollwert', 'modus_auto', 'modus_ai') as $b) {
            $z['befehle'][($nr > 1 ? $nr . '/' : '') . $b] = array('tun' => function ($w, $t) use ($b, $nr) {
                return marstek_befehl_quittung(marstek_befehl_ausfuehren($b === 'sollwert' ? 'p' : 'mode', array('p' => (string) (int) $w, 't' => '240', 'mode' => substr($b, 6),
                    'dev' => (int) $nr, 'alle' => false, 'trocken' => false, 'von_da' => true, 'von' => 'schaubild'), 'web'));
            }) + $z['befehle'][$b];
        }
    }
    return $z;
}

function marstek_schaubild_sperre($befehl, $wert)
{
    $c = marstek_config(false);
    if (empty($c['steuerung_ein'])) { return marstek_t('BILD.G_STEUERUNG'); }
    if (substr($befehl, -8) !== 'sollwert') { return ''; }
    list($aktiv, $erlaubt) = marstek_wache_sperre_urteil(marstek_wache_einstellungen($c), 'schaubild', marstek_wache_absender());
    if ($aktiv && !$erlaubt) { return marstek_t('BILD.G_WACHE'); }
    $e = marstek_set_passive((int) $wert, 240, strpos($befehl, '/') === false ? 1 : (int) $befehl, true);
    $satz = array('TEMP_MAX' => array('BILD.G_TEMP_MAX', 'temp_max'), 'TEMP_MIN' => array('BILD.G_TEMP_MIN', 'temp_min'), 'SOC_MAX' => array('BILD.G_SOC_MAX', 'soc_max'), 'SOC_MIN' => array('BILD.G_SOC_MIN', 'soc_min'),
        'URLAUB_SOC_MAX' => array('BILD.G_URLAUB_MAX', 'urlaub_soc_max'), 'URLAUB_SOC_MIN' => array('BILD.G_URLAUB_MIN', 'urlaub_soc_min'), 'FAHRZEUG_LAEDT' => array('BILD.G_FAHRZEUG', ''));
    if (!isset($satz[$e[3]])) { return ''; }
    return $satz[$e[3]][1] === '' ? marstek_t($satz[$e[3]][0]) : sprintf(marstek_t($satz[$e[3]][0]), $c[$satz[$e[3]][1]]);
}

function marstek_schaubild_linie()
{
    return array(
        't' => 'marstek_t',
        'titel' => 'Marstek Venus E',
        'bild' => 'marstek_schaubild',
        'cfg' => function () { return marstek_config(false); },
        'speichern' => 'marstek_schaubild_speichern',
        'einstellen' => 'marstek_schaubild_einstellen',
        'befehle' => 'marstek_schaubild_befehle',
        'sperre' => 'marstek_schaubild_sperre',
    );
}

}
return marstek_schaubild_linie();
