#!/bin/bash
# Marstek Venus E - preupgrade: Konfiguration + Log sichern
# [upgrade_daten] Argumente des Installers festhalten - unten sichert der gemeinsame Baustein
# [upgrade_daten] upgrade_daten.sh (neben diesem Skript) den ganzen Datenordner.
UPGD_ORDNER="$3"; UPGD_WURZEL="$5"
[ -f "$(dirname "$0")/upgrade_daten.sh" ] || { echo "<FAIL> Der Baustein upgrade_daten.sh fehlt neben $(basename "$0") - das Paket ist unvollstaendig, nichts angefasst."; exit 2; }
# [upgrade_daten] Einstellungen und Dienstmerker festhalten; nach einem abgebrochenen Update zuerst dessen Stand herstellen.
. "$(dirname "$0")/upgrade_daten.sh" && upgrade_daten_anfang "$UPGD_ORDNER" "$UPGD_WURZEL" "$(dirname "$0")"

ARGV1=$1
ARGV3=$3
ARGV5=$5
# Rueckfall, falls sudo die Umgebung ausgeraeumt hat (env_reset).
# Das fuenfte Argument ist das Wurzelverzeichnis und traegt immer.
LBHOMEDIR="${LBHOMEDIR:-$5}"
PFOLDER="${ARGV3:-marstekvenus}"
# 05.11.2026: ein Ordnername mit "/" oder "." waere ein Pfad hinaus (dieselbe Formel wie MGiSmart und Govee).
case "$PFOLDER" in
    ''|.|..|*/*) echo "<FAIL> Unbrauchbarer Ordnername '$PFOLDER' - nichts angefasst."; exit 2 ;;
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
    echo "<WARNING> Es wurde nichts gesichert."
    exit 2
fi
# ---------------------------------------------------------------------------
# ZUERST die Marke "Aktualisierung laeuft" (I1, Durchgang 30.09.2026).
#
# Sie ist das einzige Zeichen, an dem preinstall.sh und postinstall.sh ein
# Update von einer Neuinstallation unterscheiden (Entscheidung 1, kein
# Altersvergleich). Bis 1.1.17 gab es sie nicht, und die Linie konnte beides
# nicht auseinanderhalten: eine Neuinstallation spielte die Zweitschrift der
# frueheren Anlage ein. Der Minutentakt pausiert, solange sie liegt (hoechstens
# eine Stunde, bin/cron.php). Sie liegt NEBEN dem Datenordner - ein
# "rm -rf <ordner>/" des Installers trifft den Nachbarn mit dem Punkt nicht.
# Laesst sie sich nicht anlegen, bricht das Upgrade ab: sonst legte
# preinstall.sh die eben gesicherten Einstellungen beiseite.
# ---------------------------------------------------------------------------
MARKE="$BASE/data/plugins/$PFOLDER.upgrade_laeuft"
mkdir -p "$BASE/data/plugins" 2>/dev/null
date +%s > "$MARKE" 2>/dev/null
if [ -s "$MARKE" ]; then
    echo "<OK> Aktualisierung vermerkt - der Minutentakt pausiert bis zum Ende der Installation."
else
    echo "<FAIL> Die Marke $MARKE liess sich nicht anlegen."
    echo "<FAIL> Ohne sie hielte die Installation das Update fuer eine Neuinstallation und legte die"
    echo "<FAIL> Einstellungen beiseite. Das Upgrade wird abgebrochen."
    exit 2
fi
# ---------- Update-Schutz (05.11.2026, Bauart Govee 0.9.34) ----------
# plugininstall.pl bricht nur bei Rueckgabewert >1 vor purge_installation ab. Die Kopie entsteht als <Ziel>.neu.<pid>, traegt 0600,
# BEVOR Inhalt hineinkommt, wird mit cmp verglichen und erst dann per mv an ihren Platz gestellt: eine heile Sicherung bleibt heil.
ZS_FEHL=""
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
zs_schluss() {   # Fehlschlag gesammelt: Marke weg, Abbruch vor purge_installation
    [ -n "$ZS_FEHL" ] || return 0
    echo "<FAIL> Nicht gesichert:$ZS_FEHL - die Aktualisierung wird abgebrochen, damit der Purge die Originale nicht loescht."
    echo "<FAIL> Die bisherige Fassung bleibt installiert. Bitte Platz und Rechte unter config/plugins und data/plugins pruefen."
    rm -f "$MARKE" 2>/dev/null
    rm -rf "${NEU:?}" 2>/dev/null
    exit 2
}

# Gruppe 1 (1.1.25): die Befehlsbruecke anhalten, bevor der Installer bin/ und data/ austauscht (Regeln/06,
# vb_g1_bruecke_bericht.md Abschnitt 6). Nach der Marke: der Minutentakt startet sie in der Luecke nicht neu.
# postupgrade.sh startet sie danach, wenn der Haken an ist (ein Sollmerker ist nicht noetig).
BBSH="$BASE/bin/plugins/$PFOLDER/befehlsbruecke.sh"
if [ -f "$BBSH" ]; then
    if timeout 40 bash "$BBSH" stop >/dev/null 2>&1; then
        echo "<OK> Befehlsbruecke fuer das Update angehalten."
    else
        echo "<WARNING> Die Befehlsbruecke liess sich nicht anhalten - der Installer tauscht sie trotzdem aus."
    fi
fi

# Die Sicherung liegt NEBEN dem Ordner. Zwei Gruende, beide gemessen an
# sbin/plugininstall.pl (Zweig master, 23.08.2026):
#   1. $1 ist NICHT der Arbeitsordner, sondern eine zehnstellige
#      Zufallskennung aus &generate(10). "cp ... $1/datei" schrieb bisher in
#      einen Unterordner, den niemand angelegt hat - es ist nie etwas
#      gesichert worden, und die Meldung sagte das Gegenteil.
#   2. Der Installer loescht zwischen preupgrade und postinstall
#      config/plugins/<x>/, bin/, data/, templates/ und beide webfrontend/
#      (&purge_installation im Upgrade-Zweig, :886 -> :1629 ff.). Nur der
#      Nachbar mit dem Punkt bleibt stehen.
#
# I3 (Durchgang 30.09.2026): ein ALTER Bestand geht vorher nach .alt, und der
# neue entsteht unter .neu und wird erst am Ende umbenannt. Bis 1.1.17 legte
# "mkdir -p" in einen liegengebliebenen Bestand hinein - gemessen (U5): ein
# Protokoll vom 01.07. aus einem frueheren Vorgang erschien nach dem Upgrade
# als das aktuelle. Entscheidung 1: bei einem Upgrade wird nie ein Bestand aus
# einem frueheren Vorgang eingespielt.
SICHER="$BASE/data/plugins/$PFOLDER.upgrade_sicherung"
NEU="$SICHER.neu"
if [ -e "$SICHER" ] || [ -L "$SICHER" ]; then
    rm -rf "${SICHER:?}.alt" 2>/dev/null
    if mv -f "$SICHER" "$SICHER.alt" 2>/dev/null; then
        echo "<WARNING> Eine Update-Sicherung aus einem frueheren Vorgang lag noch. Sie wird nicht eingespielt und liegt jetzt unter $SICHER.alt (die Deinstallation raeumt sie ab)."
    else
        rm -rf "${SICHER:?}" 2>/dev/null
        if [ -e "$SICHER" ]; then
            echo "<FAIL> Die alte Update-Sicherung $SICHER liess sich weder beiseitelegen noch entfernen."
            echo "<FAIL> Sie wuerde nach dem Upgrade eingespielt. Das Upgrade wird abgebrochen."
            rm -f "$MARKE" 2>/dev/null
            exit 2
        fi
        echo "<WARNING> Eine Update-Sicherung aus einem frueheren Vorgang lag noch und wurde entfernt."
    fi
fi
rm -rf "${NEU:?}" 2>/dev/null
if ! mkdir -p "$NEU" 2>/dev/null || ! chmod 0700 "$NEU" 2>/dev/null; then
    echo "<FAIL> Der Ordner $NEU liess sich nicht anlegen - es wurde nichts gesichert. Das Upgrade wird abgebrochen."
    rm -f "$MARKE" 2>/dev/null
    exit 2
fi

# Seit 1.1.6. Altlast aus 1.0.4 und frueher: dort lag cron/cron.01min als VERZEICHNIS im
# Archiv, und plugininstall.pl legte es als Verzeichnis
# system/cron/cron.01min/<name>/ an. Seit 1.0.5 ist cron.01min eine Datei -
# aber der Installer raeumt beim Update nur mit "rm -fv" (ohne -r) ab, das
# Verzeichnis bleibt stehen, und "cp -r" kopiert die neue Cron-Datei HINEIN.
# LoxBerry ruft jeden Eintrag im Cron-Ordner direkt auf; ein Verzeichnis
# scheitert still (beide Ausgaben nach /dev/null). Gemessen am 05.09.2026 an
# einer Anlage, auf der 1.0.x installiert war: der minuetliche Cron lief seit
# dem 23.07.2026 kein einziges Mal (kein cron.err, kein herzschlag.json).
# Dieses Skript laeuft als loxberry - dem das Verzeichnis gehoert - und VOR
# dem Kopieren der Cron-Datei (plugininstall.pl der LoxBerry-Fassung 4.0.0.15: preupgrade :845,
# Cron-Kopie :990). Der zweite Argument ist der Plugin-NAME aus plugin.cfg;
# unter ihm legt der Installer die Cron-Datei ab.
PNAME="${2:-marstekvenus}"
CRONALT="$BASE/system/cron/cron.01min/$PNAME"
# 1.1.39 (fremder Pruefer M1): der Plugin-Name aus $2 bildet den Pfad, den rm -r trifft - dieselbe Formel wie beim
# Ordnernamen. Ein unbrauchbarer Name laesst das Cron-Verzeichnis unangesehen (gemeldet, nicht zurechtgebogen).
MV_PNAME_OK=1
case "$PNAME" in
    ''|.|..|*/*) MV_PNAME_OK=0; echo "<WARNING> Unbrauchbarer Plugin-Name '$PNAME' - das Cron-Verzeichnis wurde nicht angesehen." ;;
esac
if [ "$MV_PNAME_OK" = 1 ] && [ -d "$CRONALT" ]; then
    if rm -r "$CRONALT" 2>/dev/null; then
        echo "<OK> Altes Cron-Verzeichnis entfernt (Altlast aus 1.0.4 und frueher); der minuetliche Cron laeuft nach diesem Update wieder."
    else
        echo "<WARNING> Altes Cron-Verzeichnis $CRONALT liess sich nicht entfernen - der minuetliche Cron laeuft dann NICHT. Als root: rm -r $CRONALT, danach das Plugin erneut installieren."
    fi
fi

# I6 (Durchgang 30.09.2026): gesichert wird nach LESBARKEIT, nicht nach
# Groesse. Bis 1.1.17 genuegte "-s": eine abgeschnittene marstek.json (120 B)
# wurde als "<OK> Konfiguration gesichert." gemeldet und nach dem Upgrade als
# Konfiguration eingespielt (gemessen U4, U4b). Jetzt liegt sie als
# marstek.json.kaputt in der Sicherung - eingespielt wird sie nicht; die
# Zweitschrift heilt danach, wenn es eine gibt.
MV_PHP="$(command -v php 2>/dev/null)"
mv_lesbar() {
    [ -s "$1" ] || return 1
    [ -n "$MV_PHP" ] || return 0
    "$MV_PHP" -r '$d = json_decode((string) @file_get_contents($argv[1]), true); exit(is_array($d) && $d !== array() ? 0 : 1);' "$1" >/dev/null 2>&1
}
CF="$BASE/config/plugins/$PFOLDER/marstek.json"
if [ -f "$CF" ]; then
    if mv_lesbar "$CF"; then
        if cp -p "$CF" "$NEU/marstek.json" && chmod 600 "$NEU/marstek.json" 2>/dev/null \
           && cmp -s "$CF" "$NEU/marstek.json"; then
            echo "<OK> Konfiguration gesichert (als lesbar geprueft)."
        else
            echo "<WARNING> Die Konfiguration liess sich nicht sichern."
            rm -f "$NEU/marstek.json" 2>/dev/null
            ZS_FEHL="$ZS_FEHL marstek.json"
        fi
    else
        cp -p "$CF" "$NEU/marstek.json.kaputt" 2>/dev/null
        chmod 600 "$NEU/marstek.json.kaputt" 2>/dev/null
        echo "<WARNING> Die Konfiguration $CF ist nicht lesbar (abgeschnitten oder leer). Sie wird NICHT eingespielt und liegt nach dem Update als marstek.json.kaputt im Konfigurationsordner (dort steht womoeglich das alte Aktionstoken); liegt eine Zweitschrift daneben, stellt postinstall.sh die Einstellungen daraus wieder her."
    fi
fi
# log/plugins/<x>/ ueberlebt ein Update ohnehin - die Kopie traegt den Fall,
# dass das Protokoll dazwischen verlorengeht (RAM-Platte, Protokollpflege).
# postupgrade.sh fuegt sie VOR die Zeilen aus der Luecke, statt sie zu
# ersetzen (I5).
if [ -f "$BASE/log/plugins/$PFOLDER/marstek.log" ]; then
    cp -p "$BASE/log/plugins/$PFOLDER/marstek.log" "$NEU/marstek.log" 2>/dev/null
fi
# Nachzug Anbieterregel (1.1.28, 29.10.2026): der Zustand der Anbieterregel fuer haus/speicher liegt IM Datenordner
# (data/plugins/<ordner>/haus_anbieterregel.json - nicht zu verwechseln mit /tmp/marstekvenus/haus_anbieter.json, der
# Sitzungsablage), und den leert der Installer beim Update. Ohne Sicherung begaenne die Rolle neu: ein gewaehlter
# Anbieter vergaesse seine Wahl, ein abgeloester seinen Grund. postupgrade.sh holt sie zurueck.
if [ -f "$BASE/data/plugins/$PFOLDER/haus_anbieterregel.json" ]; then
    if ! zs_hinlegen "$BASE/data/plugins/$PFOLDER/haus_anbieterregel.json" "$NEU/haus_anbieterregel.json"; then
        echo "<WARNING> haus_anbieterregel.json liess sich nicht sichern."
        ZS_FEHL="$ZS_FEHL haus_anbieterregel.json"
    fi
fi
zs_schluss
if mv -f "$NEU" "$SICHER" 2>/dev/null; then
    :
else
    echo "<FAIL> Die Update-Sicherung liess sich nicht von $NEU nach $SICHER umbenennen. Das Upgrade wird abgebrochen."
    rm -f "$MARKE" 2>/dev/null
    exit 2
fi
# befehle/ ueberlebt das Update bewusst nicht: die Befehlsbruecke legt den Ordner samt Optionsdatei beim
# Start neu an (Regeln/06, Entscheidung des Hausherrn 15.11.2026). Alles andere im Datenordner traegt der
# Baustein unten ueber das Update.
UPGD_OHNE="befehle"
# [upgrade_daten] Gemeinsamer Baustein (Werkzeuge/gemeinsam/upgrade_daten.sh): den ganzen Datenordner
# [upgrade_daten] neben den Ordner sichern; misslingt das, bricht die Aktualisierung mit Rueckgabe 2 ab.
if [ -f "$(dirname "$0")/upgrade_daten.sh" ] && . "$(dirname "$0")/upgrade_daten.sh"; then
    upgrade_daten_sichern "$UPGD_ORDNER" "$UPGD_WURZEL" || exit 2
else
    echo "<FAIL> Der Baustein upgrade_daten.sh fehlt neben $(basename "$0") - die Aktualisierung wird abgebrochen,"
    echo "<FAIL> die bisherige Fassung bleibt installiert."
    exit 2
fi
exit 0
