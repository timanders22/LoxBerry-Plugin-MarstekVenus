#!/bin/bash
# Marstek Venus E - postupgrade: Konfiguration + Log wiederherstellen
# [upgrade_daten] Argumente des Installers festhalten und den Baustein laden; am Ende raeumt er den Stand
# [upgrade_daten] fuer den Abbruchfall ab.
UPGD_ORDNER="$3"; UPGD_WURZEL="$5"
[ -f "$(dirname "$0")/upgrade_daten.sh" ] && . "$(dirname "$0")/upgrade_daten.sh"

ARGV1=$1
ARGV3=$3
ARGV5=$5
# Rueckfall, falls sudo die Umgebung ausgeraeumt hat (env_reset).
# Das fuenfte Argument ist das Wurzelverzeichnis und traegt immer.
LBHOMEDIR="${LBHOMEDIR:-$5}"
PFOLDER="${ARGV3:-marstekvenus}"
# 1.1.39 (fremder Pruefer M1/M3): ein Ordnername mit "/" oder "." waere ein Pfad hinaus - dieselbe Formel wie
# preupgrade.sh, Hausstandard in allen Hakenskripten (Fensterbilanz 0.12.37, Alexa-NG 1.0.22). Vor jedem mkdir, cp und rm.
case "$PFOLDER" in
    ''|.|..|*/*) echo "<WARNING> Unbrauchbarer Ordnername '$PFOLDER' - nichts nachgesehen, nichts zurueckgespielt."; exit 1 ;;
esac
BASE="${ARGV5:-$LBHOMEDIR}"
# Die Wurzel: $5 (vom Installer) oder $LBHOMEDIR, wenn dort config/plugins
# und data/plugins liegen - sonst vom eigenen Ablageort AUFWAERTS SUCHEN, bis
# ein Verzeichnis config/plugins, data/plugins UND config/system/general.json
# traegt. Kein fest verdrahteter Systempfad danach, keine feste Ebenenzahl.
# BERICHTIGT 25.09.2026: bis 1.1.15 stand hier nur BASE="${5:-$LBHOMEDIR}"
# ohne jede Pruefung; ohne beides wurden die Pfade ab der Laufwerkswurzel
# gebildet (/config/plugins/..., /data/plugins/...), und das Skript meldete
# trotzdem <OK> (in WSL gemessen, Pruefung-MarstekVenus-1.1.16, Faelle H3 bis
# H5, C8 bis C10). Ohne Wurzel wird GEWARNT statt vollzogen. Bauart AWM-Abfuhr
# 1.4.13.
mv_wurzel_suchen() {
    mv_v=$(cd "$1" 2>/dev/null && pwd -P) || return 1
    mv_i=0
    while [ -n "$mv_v" ] && [ "$mv_v" != "/" ] && [ "$mv_i" -lt 8 ]; do
        if [ -d "$mv_v/config/plugins" ] && [ -d "$mv_v/data/plugins" ] \
           && [ -f "$mv_v/config/system/general.json" ]; then
            echo "$mv_v"
            return 0
        fi
        mv_v=$(dirname "$mv_v")
        mv_i=$((mv_i + 1))
    done
    return 1
}
if [ -z "$BASE" ] || [ ! -d "$BASE/config/plugins" ] || [ ! -d "$BASE/data/plugins" ]; then
    BASE=$(mv_wurzel_suchen "$(dirname "$(readlink -f "$0")")") || BASE=""
fi
if [ -z "$BASE" ]; then
    echo "<WARNING> Es wurde kein LoxBerry-Wurzelverzeichnis gefunden: weder als"
    echo "<WARNING> fuenftes Argument noch in \$LBHOMEDIR, und oberhalb von"
    echo "<WARNING> $(dirname "$(readlink -f "$0")") traegt kein Verzeichnis"
    echo "<WARNING> config/plugins, data/plugins und config/system/general.json."
    echo "<WARNING> Es wurde nichts zurueckgespielt."
    exit 1
fi
# Dort hat preupgrade.sh gesichert - NEBEN dem Ordner, weil der
# Installer data/plugins/<x>/ zwischen beiden Skripten loescht.
SICHER="$BASE/data/plugins/$PFOLDER.upgrade_sicherung"
# Gruppe 22 (1.1.27, M1; Bauform Abfahrts-Assistent 1.6.31 abf_marke_weg): die Marke von preupgrade.sh
# (data/plugins/<ordner>.upgrade_laeuft) faellt erst HIER - per trap, also auch, wenn das Skript vorzeitig
# endet. Der Rueckgabewert bleibt der des Skripts. Die Zeile vor dem Brueckenstart unten bleibt als Rueckfall
# (befehlsbruecke.sh lehnt den Start waehrend einer frischen Marke ab).
MARKE="$BASE/data/plugins/$PFOLDER.upgrade_laeuft"
mv_marke_weg() {
    mv_rc=$?
    rm -f "$MARKE" 2>/dev/null
    if [ -e "$MARKE" ]; then
        echo "<WARNING> Die Marke $MARKE liess sich nicht entfernen - bitte von Hand loeschen; bis dahin ruht der Minutentakt hoechstens eine Stunde."
    fi
    exit $mv_rc
}
trap mv_marke_weg EXIT
mkdir -p "$BASE/config/plugins/$PFOLDER" 2>/dev/null
# Dieselbe Frage wie in postinstall.sh: mindestens ein Speicher mit Adresse.
mv_eingerichtet() {
    [ -s "$1" ] || return 1
    php -r '$d = json_decode((string) @file_get_contents($argv[1]), true);
        if (!is_array($d)) { exit(1); }
        if (isset($d["ip"]) && is_string($d["ip"]) && trim($d["ip"]) !== "") { exit(0); }
        foreach ((isset($d["devices"]) && is_array($d["devices"])) ? $d["devices"] : array() as $g) {
            if (is_array($g) && isset($g["ip"]) && is_string($g["ip"]) && trim($g["ip"]) !== "") { exit(0); }
        }
        exit(1);' "$1" 2>/dev/null
}
MV_VORHER=0; mv_eingerichtet "$BASE/config/plugins/$PFOLDER/marstek.json" && MV_VORHER=1
MV_GESICHERT=0; mv_eingerichtet "$SICHER/marstek.json" && MV_GESICHERT=1
BK="$BASE/config/plugins/$PFOLDER.backup.json"
CF="$BASE/config/plugins/$PFOLDER/marstek.json"
MV_PHP="$(command -v php 2>/dev/null)"
# Lesbares JSON mit Aktionstoken? (Begruendung bei der Zweitschrift unten; seit 1.1.27 hier oben, weil die Kopie
# aus der Update-Sicherung dieselbe Frage stellt.)
mv_hat_token() {
    [ -f "$1" ] || return 1
    if [ -n "$MV_PHP" ]; then
        "$MV_PHP" -r '$d = json_decode((string) @file_get_contents($argv[1]), true); exit(is_array($d) && isset($d["aktionstoken"]) && trim((string) $d["aktionstoken"]) !== "" ? 0 : 1);' "$1" >/dev/null 2>&1
        return $?
    fi
    # Ohne PHP bleibt nur die Form. Das ist schwaecher - und der Grund, warum
    # die Entscheidung im Plugin selbst noch einmal faellt.
    [ -s "$1" ] && [ "$(cat "$1" 2>/dev/null)" != "{}" ]
}
# Gruppe 22 (1.1.27, M1 + E2): die Update-Sicherung nur zurueckspielen, wenn sie vom eingespielten Stand ABWEICHT
# und Inhalt (Aktionstoken) traegt - dann atomar wie preinstall.sh (Nebendatei, 0600 vor dem Inhalt, cmp, mv -f).
# Bis 1.1.26 stand hier ein bedingungsloses "cp -p" ueber die Konfiguration: ein Takt im Fenster nach
# postinstall verlor seine Ergaenzung (Pruefbericht Probe m1). Die Bedingung des Fremden ("! mv_hat_token CF")
# waere zu eng - sie verloere den Fall, dass postinstall aus der aelteren Zweitschrift geholt hat (E2).
if [ -f "$SICHER/marstek.json" ] && ! cmp -s "$SICHER/marstek.json" "$CF" && mv_hat_token "$SICHER/marstek.json"; then
    T="$CF.postupgrade.$$"
    if ( umask 077 && : > "$T" ) 2>/dev/null && chmod 600 "$T" && cat "$SICHER/marstek.json" > "$T" \
       && cmp -s "$SICHER/marstek.json" "$T" && mv -f "$T" "$CF"; then
        echo "<INFO> Konfiguration aus der Update-Sicherung uebernommen (sie wich vom eingespielten Stand ab)."
    else
        rm -f "$T" 2>/dev/null
        echo "<WARNING> Die Konfiguration liess sich nicht aus der Update-Sicherung uebernehmen - es gilt der eingespielte Stand."
    fi
fi
# Entschieden wird nach INHALT, nicht nach Form.
#
# BERICHTIGT 18.09.2026. Bis 1.1.14 stand hier
#     if [ -f "$BK" ] && { [ ! -s "$CF" ] || [ "$(cat "$CF")" = "{}" ]; }
# also dieselbe Formfrage wie in marstek_lib.php - "nicht leer" und "nicht {}".
# Eine ABGESCHNITTENE marstek.json ist weder das eine noch das andere und blieb
# stehen. Gemessen in WSL (Pruefung-MarstekVenus-1.1.14, Fall I "hook_kaputt"):
#     M1 Konfiguration traegt altes Token: NEIN (erwartet JA)
# Die Frage lautet: steht in der Datei ein Aktionstoken, das sich auch lesen
# laesst? Genau das kann nur die Zweitschrift zurueckbringen; alles andere
# traegt der Bediener in der Oberflaeche noch einmal ein.
# Gefragt wird nach LESBARKEIT, nicht nach einer Zeichenkette: eine
# abgeschnittene Datei ENTHAELT das alte Token und ist trotzdem unbrauchbar.
# Ein grep-Muster faerbte die Messung am 18.09.2026 zunaechst gruen, obwohl
# nichts wiederhergestellt wurde. Deshalb antwortet PHP - es liegt auf jedem
# LoxBerry, und genau dieser Leser entscheidet spaeter auch im Plugin.
# (mv_hat_token steht seit 1.1.27 weiter oben.)
# 1.1.39 (fremder Pruefer M4): die Zweitschrift kommt ueber eine Nebendatei zurueck - zs_hinlegen() wortgleich wie in
# preupgrade.sh (0600 vor dem Inhalt, cmp, dann mv -f). Bis 1.1.38 kopierte "cp -p" direkt an den Platz; brach die
# Kopie ab (Platte voll), lag dort eine halbe Datei.
zs_hinlegen() {   # $1 Quelle, $2 Ziel
    [ -d "$2" ] && return 1
    zs_neu="$2.neu.$$"
    rm -f "$zs_neu" 2>/dev/null
    if { : > "$zs_neu"; } 2>/dev/null && chmod 600 "$zs_neu" 2>/dev/null \
       && cp "$1" "$zs_neu" 2>/dev/null && cmp -s "$1" "$zs_neu" \
       && mv -f "$zs_neu" "$2" 2>/dev/null; then
        return 0
    fi
    rm -f "$zs_neu" 2>/dev/null
    return 1
}
if mv_hat_token "$BK" && ! mv_hat_token "$CF"; then
    # Der verdraengte Stand bleibt lesbar - es kann etwas darin stehen, das
    # nur der Bediener wiederherstellen kann.
    if [ -s "$CF" ]; then
        cp -p "$CF" "$CF.kaputt" 2>/dev/null
        chmod 600 "$CF.kaputt" 2>/dev/null
        echo "<INFO> Der vorherige Inhalt der Konfiguration liegt unter $CF.kaputt."
    fi
    if zs_hinlegen "$BK" "$CF"; then
        chmod 600 "$CF" 2>/dev/null
        echo "<OK> Die Konfiguration trug kein lesbares Aktionstoken und wurde aus der Zweitschrift wiederhergestellt."
    else
        echo "<WARNING> Die Konfiguration liess sich nicht aus der Zweitschrift $BK zurueckholen - die Zweitschrift bleibt unveraendert liegen."
    fi
fi
# Gruppe 22 (1.1.27, Entwurf 3.2, E-E10): bestehende Anlage -> der HTTP-Lesezweig bleibt erreichbar
# (endpunkt_ein=1), in Datei und Zweitschrift, nur wenn sie Inhalt tragen und der Schluessel fehlt. Nebendatei .neu
# (umask 077, JSON wie marstek_cfg_schreiben()), Gegenprobe (Schluessel 1, Token unveraendert), mv -f, 0600.
# Scheitert es, gilt die Lese-Regel marstek_uebergang() im Plugin - das Ergebnis ist dasselbe.
mv_endpunkt_nachtragen() {
    [ -n "$MV_PHP" ] || return 1
    mv_hat_token "$1" || return 1
    "$MV_PHP" -r '$d = json_decode((string) @file_get_contents($argv[1]), true); exit(is_array($d) && !array_key_exists("endpunkt_ein", $d) ? 0 : 1);' "$1" >/dev/null 2>&1 || return 1
    N="$1.neu"
    if ! ( umask 077 && "$MV_PHP" -r '$d = json_decode((string) @file_get_contents($argv[1]), true);
            $d["endpunkt_ein"] = 1;
            $j = json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($j === false || @file_put_contents($argv[2], $j) !== strlen($j)) { exit(1); }' "$1" "$N" ) 2>/dev/null; then
        rm -f "$N" 2>/dev/null
        return 2
    fi
    if ! "$MV_PHP" -r '$a = json_decode((string) @file_get_contents($argv[1]), true); $n = json_decode((string) @file_get_contents($argv[2]), true);
            exit(is_array($a) && is_array($n) && isset($n["endpunkt_ein"]) && $n["endpunkt_ein"] === 1
                 && isset($n["aktionstoken"]) && $n["aktionstoken"] === $a["aktionstoken"] ? 0 : 1);' "$1" "$N" >/dev/null 2>&1; then
        rm -f "$N" 2>/dev/null
        return 2
    fi
    chmod 600 "$N" 2>/dev/null && mv -f "$N" "$1" || { rm -f "$N" 2>/dev/null; return 2; }
    chmod 600 "$1" 2>/dev/null
    return 0
}
for MV_D in "$CF" "$BK"; do
    mv_endpunkt_nachtragen "$MV_D"
    case $? in
        0) echo "<INFO> Konfiguration ergaenzt: endpunkt_ein=1 (bestehende Anlage - der HTTP-Lesezweig bleibt erreichbar; abschalten im Reiter Einbindung): $(basename "$MV_D")" ;;
        2) echo "<WARNING> endpunkt_ein liess sich nicht nachtragen ($(basename "$MV_D")) - es gilt die Lese-Regel des Plugins (bestehende Anlage = an)." ;;
    esac
done
# I5 (Durchgang 30.09.2026): das gesicherte Protokoll wird VOR die Zeilen
# aus der Luecke gesetzt, nicht darueber kopiert. Bis 1.1.17 ersetzte es das
# laufende Protokoll immer - gemessen (U1, U6): die Zeilen aus der Luecke,
# darunter ein nachgeholter Sollwert, waren danach fort. Beginnt das laufende
# Protokoll schon mit dem gesicherten (log/ ueberlebt ein Update in der Regel),
# fehlt nichts, und es bleibt, wie es ist.
LOGD="$BASE/log/plugins/$PFOLDER"
LOGF="$LOGD/marstek.log"
if [ -f "$SICHER/marstek.log" ]; then
    mkdir -p "$LOGD"
    if [ ! -s "$LOGF" ]; then
        cp -p "$SICHER/marstek.log" "$LOGF"
    elif cmp -s -n "$(stat -c %s "$SICHER/marstek.log" 2>/dev/null || echo 0)" "$SICHER/marstek.log" "$LOGF"; then
        :
    else
        T="$LOGF.postupgrade.$$"
        if cat "$SICHER/marstek.log" "$LOGF" > "$T" 2>/dev/null && mv -f "$T" "$LOGF"; then
            :
        else
            rm -f "$T" 2>/dev/null
            echo "<WARNING> Das gesicherte Protokoll liess sich nicht vor das laufende setzen: $LOGF"
        fi
    fi
fi

# Altlast aus 1.0.4 und frueher: cron.php lag im HTML-Verzeichnis und war damit
# fuer jeden im Heimnetz per HTTP abrufbar - ein Aufruf stiess einen ganzen
# Durchgang an (aWATTar, Statusabfrage, MQTT, Auto-Fallback). Seit 1.0.5 liegt
# die Datei unter bin/ und wird nur noch vom Cron ueber die Kommandozeile
# aufgerufen.
#
# Diese Zeilen stehen hier, weil sie nichts kosten und der Zweck des Umzugs
# sonst davon abhinge, dass das Update das alte HTML-Verzeichnis restlos
# ersetzt.
ALT="$BASE/webfrontend/html/plugins/$PFOLDER/cron.php"
if [ -f "$ALT" ]; then
    rm -f "$ALT"
    echo "<OK> Alte, ueber HTTP erreichbare cron.php entfernt."
fi


# Das Schlusswort zur Konfiguration steht hier nur, wenn postinstall.sh es
# hierher verwiesen hat: dort stand noch kein Speicher in marstek.json, in
# der Update-Sicherung aber schon.
if [ $MV_VORHER = 0 ] && [ $MV_GESICHERT = 1 ]; then
    if mv_eingerichtet "$CF"; then
        echo "<OK> Aktualisierung abgeschlossen, Einstellungen uebernommen."
    else
        echo "<WARNING> Die Einstellungen liessen sich nicht aus der Update-Sicherung zurueckholen."
        echo "<WARNING> Bitte Plugin-Oberflaeche oeffnen und konfigurieren."
    fi
fi

# I6 (Durchgang 30.09.2026): eine vor dem Update UNLESBARE Konfiguration hat
# preupgrade.sh als marstek.json.kaputt gesichert. Sie wird nie eingespielt,
# aber auch nicht mit der Update-Sicherung weggeworfen - aus den Bruchstuecken
# laesst sich das alte Aktionstoken womoeglich noch ablesen (Bauform
# marstek_cfg_schreiben(), die ebenfalls <datei>.kaputt ablegt).
if [ -f "$SICHER/marstek.json.kaputt" ]; then
    if cp -p "$SICHER/marstek.json.kaputt" "$CF.kaputt" 2>/dev/null && chmod 600 "$CF.kaputt" 2>/dev/null; then
        echo "<WARNING> Die vor dem Update unlesbare Konfiguration liegt unter $CF.kaputt - dort steht womoeglich das alte Aktionstoken."
    fi
fi

# Nachzug Anbieterregel (1.1.28, 29.10.2026): den Zustand der Anbieterregel (haus/speicher) aus der Update-Sicherung
# zurueckholen - nur, wenn im neuen Datenordner noch keiner liegt. Der Minutentakt ruht bis zum Ende dieses Skripts
# (Marke oben), es schreibt also niemand dazwischen.
MV_HREGEL="$BASE/data/plugins/$PFOLDER/haus_anbieterregel.json"
if [ -f "$SICHER/haus_anbieterregel.json" ] && [ ! -e "$MV_HREGEL" ]; then
    mkdir -p "$BASE/data/plugins/$PFOLDER" 2>/dev/null
    if cp -p "$SICHER/haus_anbieterregel.json" "$MV_HREGEL" 2>/dev/null && chmod 600 "$MV_HREGEL" 2>/dev/null; then
        echo "<OK> Zustand der Anbieterregel (haus/speicher) aus der Update-Sicherung zurueckgeholt."
    else
        echo "<WARNING> Der Zustand der Anbieterregel (haus/speicher) liess sich nicht zurueckholen - die Rolle beginnt neu."
    fi
fi

# Der Nachbar hat seinen Zweck erfuellt. Was neben dem Ordner liegt,
# raeumt niemand sonst weg - und er traegt die Zugangsdaten mit.
#
# Aber nur, wenn die Rueckholung nach INHALT gelungen ist. Bis 1.1.14 fiel
# er ohne Bedingung, auch wenn das Zurueckkopieren oben gescheitert war -
# dann gab es weder Konfiguration noch Sicherung (Pruefung-MarstekVenus-1.1.15,
# Fall e2). Liegen bleibt er, wenn seine marstek.json einen Speicher oder ein
# Aktionstoken traegt, die im Konfigordner aber weder das eine noch das andere.
mv_inhalt() { mv_eingerichtet "$1" || mv_hat_token "$1"; }
if [ -d "$SICHER" ] && mv_inhalt "$SICHER/marstek.json" && ! cmp -s "$SICHER/marstek.json" "$CF" \
   && ! mv_inhalt "$CF"; then
    echo "<WARNING> Die Update-Sicherung bleibt liegen - ihre Konfiguration ist nicht angekommen:"
    echo "<WARNING>   $SICHER"
else
    rm -rf "$SICHER" 2>/dev/null
fi
# Gruppe 22 (1.1.27, M1): die Marke faellt hier (und im trap oben als Rueckfall) - vor dem Brueckenstart.
rm -f "$BASE/data/plugins/$PFOLDER.upgrade_laeuft" 2>/dev/null

# Gruppe 1 (1.1.25): die Befehlsbruecke wieder starten - startet nur mit Haken "Befehle ueber MQTT annehmen"
# und nie als root; sonst holt es der Minutentakt (bb_waechter()) binnen einer Minute nach.
BBSH="$BASE/bin/plugins/$PFOLDER/befehlsbruecke.sh"
if [ -f "$BBSH" ]; then
    MV_BB=$(timeout 40 bash "$BBSH" start 2>&1)
    case "$MV_BB" in
        *gestartet*|*laeuft*) echo "<OK> $MV_BB" ;;
        *) echo "<INFO> Befehlsbruecke: $MV_BB (der Minutentakt versucht es erneut)" ;;
    esac
fi
# [upgrade_daten] Alles ist zurueckgespielt: den Stand fuer den Abbruchfall abraeumen.
if command -v upgrade_daten_fertig >/dev/null 2>&1; then upgrade_daten_fertig "$UPGD_ORDNER" "$UPGD_WURZEL"; fi
exit 0
