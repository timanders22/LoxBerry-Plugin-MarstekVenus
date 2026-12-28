# LoxBerry-Plugin: Marstek Venus E

Bindet **MARSTEK Venus E** Batteriespeicher lokal — ohne Cloud — an Loxone an.
Unterstützt werden bis zu **4 Geräte** der Venus-E-Serie: Venus E Gen 3.0
(5,12 kWh) und der **Venus E Mini** (2 kWh), gemischt möglich.

Loxone ist der Energiemanager: Das Plugin liefert Status (SOC, Leistung,
Temperatur, Firmware, Antwortzeit) und ein Spot-Stunden-Ranking (aWATTar), der
Miniserver entscheidet und sendet Leistungs-Sollwerte im Passiv-Modus — mit
doppeltem Sicherheitsnetz: Der Watchdog im Sollwert stoppt den Speicher, wenn
Loxone ausfällt, und der optionale **Auto-Fallback** gibt danach die Regie an
den Auto-Modus des Geräts zurück.

Kompatibel mit LoxBerry 3.x und **LoxBerry 4** (reines PHP, läuft mit PHP 7.4 und 8.x).

## Neu in 1.1.46

- **Behoben – Ausfall nach wenigen Minuten Schweigen gemeldet:** Der Venus E lässt immer wieder einzelne Abfragen unbeantwortet. Fielen drei davon hintereinander, meldete das Plugin den Speicher nach zwei bis drei Minuten als ausgefallen und kurz danach als wieder da. Jetzt gilt für die Meldung dieselbe Frist wie im Healthcheck: mindestens fünf Minuten ohne Antwort, und so viele Fehlschläge in Folge wie eingestellt. Schweigt einer von mehreren Speichern, ist die Meldung wie im Healthcheck eine Warnung.
- **Behoben – Fehlalarm nach dem Start des LoxBerry:** In den ersten zehn Minuten nach dem Hochfahren wird kein Ausfall gemeldet, weil WLAN und Speicher dann oft selbst noch starten. Besteht der Ausfall danach noch, kommt die Meldung.
- **Behoben – Meldungen nach einem Neustart doppelt:** Ein gemeldeter Ausfall wird nach einem Neustart des LoxBerry nicht noch einmal gemeldet, und „antwortet wieder“ kommt auch dann, wenn der Speicher erst nach dem Neustart zurück ist. Wurde der Ausfall nicht gemeldet, weil die Benachrichtigungen aus waren, kommt auch keine Entwarnung. Dasselbe gilt für die Meldung der Schreiber-Wache.
- **Behoben – Rückgabe in den Auto-Modus misslingt:** Kommt kein Sollwert mehr aus Loxone und nimmt der Speicher auch den Auto-Modus nicht an, wird das bei jedem solchen Vorfall einmal gemeldet. Bisher blieb die Meldung nach dem ersten Vorfall aus, bis eine Rückgabe gelang oder der LoxBerry neu startete.
- **Mehrere Schreiber:** Die wählbare LoxBerry-Meldung der Schreiber-Wache kommt nur noch, wenn ein weiterer Schreiber dazukommt. Bisher kam sie bei jeder Unterbrechung derselben Runde erneut. Vergessen werden die Schreiber erst, wenn einen Tag lang nur einer davon Befehle geschickt hat. Schalten Sie die Meldung ein, während schon mehrere Schreiber Befehle schicken, kommt sie jetzt auch; bisher blieb sie aus.
- Lässt sich der Datenordner nicht beschreiben, etwa weil die Speicherkarte voll ist, kommen Ausfall, Entwarnung und die Meldung der Schreiber-Wache trotzdem nur einmal.
- **Ansagen und SignalBot:** Hat sich eine Störung schon erledigt, bevor die Meldung hinausgeht, wird sie nicht mehr gesendet. Was während einer laufenden Ansage dazukommt, geht gleich danach hinaus und bleibt nicht liegen. Tritt dieselbe Störung nach einer Entwarnung bald wieder ein und hält an, kommt die zweite Meldung, sobald die eingestellte Sperre („Dieselbe Meldung frühestens wieder nach“) vorbei ist; bisher blieb sie aus. Wird eine Meldung eingeschaltet, während die Störung schon besteht, kommt sie nach der üblichen Wartezeit einmal; bisher blieb sie aus. Ist der MQTT-Broker gerade nicht erreichbar, geht die Meldung an SignalBot hinaus, sobald er wieder da ist; bisher ging sie verloren.
- **Speicher mit neuer Nummer:** Bekommt ein Speicher eine andere Nummer, weil darüber ein Eintrag entfernt oder eingefügt wurde, geht seine Meldung mit: Sie kommt nicht noch einmal, und eine noch wartende geht nicht verloren. Steht unter einer Nummer ein anderer Speicher, gilt die Störung des früheren nicht mehr als seine. Das gilt auch für die Schreiber-Wache.
- **Healthcheck bei voller oder gesperrter Speicherkarte:** Lassen sich Daten- oder Konfigurationsordner des Plugins nicht beschreiben, nennt der Healthcheck das jetzt als Warnung.
- **LoxBerry-Benachrichtigung geht nicht mehr verloren:** Nimmt der Webserver des LoxBerry sie gerade nicht an, etwa kurz nach einem Stromausfall, versucht es das Plugin später erneut. Sie zählt im LoxBerry jetzt als Meldung dieses Plugins; bisher zählte sie als Meldung des Systems. Danach richtet sich, ob der LoxBerry dazu eine E-Mail schickt.

## Neu in 1.1.45

- **Healthcheck in allen Plugins gleich:** Der Healthcheck läuft jetzt über ein gemeinsames Modul. Die Meldungen gibt es in Deutsch und Englisch, ein Fehler nennt den Namen des Plugins, und bricht die Selbstprüfung ab, steht das da statt eines Fragezeichens. Fehlende Haken im MQTT-Gateway V2 stehen jetzt als Hinweis dabei. Antwortet einer von mehreren Speichern nicht, ist das jetzt eine Warnung; ein Fehler ist es erst, wenn kein Speicher mehr antwortet oder der Minutentakt steht.
- Fehlt in der `general.json` die Angabe, ob das MQTT-Gateway von selbst startet (LoxBerry 3.0), gilt es jetzt wie bei LoxBerry selbst als eingeschaltet. Bisher meldete das Plugin dort zu Unrecht, das Gateway sei aus.
- Wird eine abgebrochene Aktualisierung wiederholt, etwa nach einem Stromausfall, kommen Einstellungen und Daten auf den Stand davor zurück.
- Springt die Uhr des LoxBerry während einer Aktualisierung zurück, ruht der Hintergrundlauf trotzdem bis zu ihrem Ende. Bisher konnte er mitten in der Aktualisierung anlaufen.

## Neu in 1.1.44

- **Neuer Reiter „Schaubild“:** Er zeigt den Energiefluss zwischen Hausnetz und Speichern, den Ladestand mit den Schutzgrenzen, den Verlauf von Ladestand und Leistung über 24 Stunden und den Strompreis der nächsten 24 Stunden. Sollwert und Betriebsart lassen sich dort je Speicher vorgeben, die Schutzgrenzen im Verlauf ziehen; das Schalten ist ab Werk aus. Ein Probelauf nennt vorher, was gesendet würde und was es aufhielte, und die Seite führt die letzten 20 Befehle auf.
- Beschriftungen sind mit ihrem Eingabefeld verbunden: Ein Klick auf den Text setzt den Cursor in das Feld, und ein Vorleseprogramm nennt es.
- Kommt ein Eingabewert als Liste statt als Text, antwortet das Plugin mit „400“ und einer Erklärung statt mit einer PHP-Meldung.
- Reiter *Test*: Ist ein Eintrag der Sprachausgabe ungültig, nennt die Prüfzeile ihn samt Grund. Bisher stand dort nur, dass die Ansage aus ist.

## Neu in 1.1.43

- Gemeinsames Sprachmodul 1.5.1 (Beitrag von Liver64, AWM-Abfuhr PR #4): Ist das Plugin Sonos4Lox auf demselben LoxBerry installiert und sind dort Zonen eingerichtet, wird die Sonos-Zone (Sprachausgabe und weitere Ausgabeziele) aus einer Liste gewählt statt von Hand eingetippt. Ohne Sonos4Lox bleibt das Eingabefeld. Ein gespeicherter Zonenname, den Sonos4Lox nicht mehr kennt, bleibt erhalten und wählbar.
- Interne Verweise in Kommentaren vereinheitlicht; am Verhalten ändert sich nichts.
- In der Oberfläche fehlte an einzelnen Stellen das Leerzeichen zwischen zwei Angaben, weil PHP den Zeilenumbruch hinter `?>` verschluckt (etwa „Zustandaus“ statt „Zustand aus“); berichtigt.

## Neu in 1.1.41

- **Themen-Präfix auf einem gemeinsamen Bereich (Entscheidung des Hausherrn 23.11.2026 „Nur gemeinsame Bereiche“):** Ein MQTT-Präfix, das einer der gemeinsamen Bereiche unter `haus/` ist oder darin beginnt (`haus/<bereich>` bzw. `haus/<bereich>/…` für abfahrt, abfuhr, alarm, ansage, anwesenheit, energie, fahrzeug, kalender, klima, pv, raumklima, sonne, speicher, strompreis, szene, tag, tuer, usv, wetter), weisen Speichern im Reiter *MQTT* und das Zurückspielen einer Sicherung jetzt mit Namen ab: Dort liefern die Plugins einander Zustände ohne eigenes Präfix. `haus` allein und andere Präfixe unter `haus/` (etwa `haus/fenster`) bleiben erlaubt; Groß und Klein zählen wie bei MQTT. Ist ein solches Präfix schon gespeichert, ändert sich am Betrieb nichts – das Plugin sendet weiter darunter, nennt es einmal im Protokoll, und der Reiter *Test* zeigt die Zeile „Liegt das Themen-Präfix außerhalb der gemeinsamen Bereiche unter haus/?“ rot. Liste und Texte kommen aus dem gemeinsamen Modul `haus_bereiche.php`.
- **Statusmeldungen an SignalBot (Auftrag des Hausherrn 23.11.2026):** Im Reiter *Einstellungen* steht unter den Sprachansagen der neue Block „Meldungen an SignalBot“, ab Werk aus. Eingeschaltet schickt das Plugin dieselben Anlässe, die es ansagen kann – je Anlass eigener Haken, auch ohne eingerichtete Ansage – als Nachricht über MQTT an das Plugin SignalBot (Thema `haus/meldung/<ordner>`, nie retained; SignalBot ab 0.9.44 mit „Meldungen unter haus/meldung annehmen“ und diesem Ordner unter „Meldungen anderer Plugins annehmen von“). Dieselbe Meldung frühestens wieder nach der eingestellten Sperre (Vorgabe 60 Minuten), „wieder da“ nur nach einer gemeldeten Störung, höchstens 10 Nachrichten je Stunde, darüber eine Sammelzeile; die Nachtruhe stellt SignalBot. Ein Text, der wie ein Zugangsdatum aussieht, geht nicht hinaus. Der Knopf „Testmeldung senden“ prüft den Weg mit Quittung, die Zeile darunter nennt die letzte. Gemeinsames Modul `meldung.php`, Texte im Abschnitt `[SIGNALMELDUNG]`.
- Gemeinsames Sicherungsmodul auf 1.3.0 nachgezogen (Einheitlichkeit, wie in der Welle Lade-Beanstandungen); am Verhalten von „Einstellungen sichern“ und „Einstellungen zurückspielen“ ändert sich nichts.

## Neu in 1.1.40

- Gemeinsames Sprachmodul 1.5.0 (Entscheidung des Hausherrn 22.11.2026): Die Nachtruhe der Ansagen kann an Nicht-Schultagen (Samstag, Sonntag, Feiertage, Ferien) später enden. Neues Feld „Nachtruhe an Nicht-Schultagen bis“ bei „Wann gesprochen wird“, ab Werk leer: Dann gilt die Zeit, die im Plugin Ferien und Feiertage eingestellt ist (MQTT-Thema `haus/ansage/nachtruhe_frei_bis`); ohne sie endet die Nachtruhe wie an Schultagen. Ob heute ein Schultag ist, sagt `haus/kalender/heute/frei` (nur bei `haus/kalender/datum` = heute); ohne diese Aussage zählen nur Samstag und Sonntag. Dringende Ansagen übergehen die Nachtruhe wie bisher. Ohne Vorgabe und ohne eigene Zeit ändert sich nichts.
- Reiter Test: neue Zeile zum Ende der Nachtruhe an Nicht-Schultagen (Quelle der Zeit, Art des heutigen Tages).

## Neu in 1.1.39

- Die Kopfzeile zeigt jetzt die installierte Fassung, einheitlich in allen Plugins.
- **Behoben – Installation und Deinstallation:** `postinstall.sh` und `postupgrade.sh` weisen jetzt wie `preupgrade.sh` einen Ordnernamen ab, der leer ist, `.` oder `..` lautet oder einen Schrägstrich enthält; `preinstall.sh` prüft in derselben Form wie die übrigen Plugins dieser Reihe. Die Deinstallation prüft den Ordnernamen jetzt vor dem ersten Löschen und weist zusätzlich `system` ab; bis 1.1.38 stand die Prüfung erst am Ende, nach dem Löschen von Zweitschrift, Verlauf, Update-Sicherung und Befehlsordner. Den Plugin-Namen, unter dem `preupgrade.sh` und `postinstall.sh` ein altes Cron-Verzeichnis aus 1.0.4 entfernen, prüfen beide in derselben Form. Den Ordnernamen gibt der Installer vor; im üblichen Ablauf trat das nie ein. Gemessen in einer Nachstellung auf dem Arbeitsrechner (WSL): bis 1.1.38 löschte die Deinstallation mit dem Ordnernamen `../plugins/fremd` Zweitschrift, Verlauf, Update-Sicherung und Befehlsordner eines anderen Plugins, `postupgrade.sh` mit `..` löschte `webfrontend/html/cron.php` und startete `bin/befehlsbruecke.sh` außerhalb des Plugins, und `preupgrade.sh` mit dem Plugin-Namen `../../../opfer` löschte das Verzeichnis `opfer` unter der LoxBerry-Wurzel. Am Gerät nicht gemessen.
- **Behoben – Zweitschrift bei einer Aktualisierung:** `postinstall.sh` und `postupgrade.sh` holen die Konfiguration jetzt über eine Nebendatei aus der Zweitschrift (Rechte 0600 vor dem Inhalt, Vergleich, dann umbenennen), wie `preupgrade.sh` beim Sichern. Bis 1.1.38 kopierten beide direkt an den Platz; brach die Kopie ab, lag dort eine halbe Datei, und `postupgrade.sh` meldete trotzdem „wiederhergestellt“. Gemessen in WSL mit begrenzter Dateigröße: bis 1.1.38 standen danach 1 024 von 3 087 Byte in der Konfiguration, jetzt bleibt sie unverändert, und die Meldung sagt, dass die Zweitschrift nicht zurückkam. Am Gerät nicht gemessen.
- **Behoben – Reiter Test ohne php-xml:** Fehlt die PHP-Erweiterung SimpleXML (Debian-Paket php-xml, das dieses Plugin nicht nachzieht), zeigt die Zeile „Vorlagen wohlgeformt“ jetzt „nicht feststellbar“. Bis 1.1.38 brach dort der Reiter Test mit „Call to undefined function simplexml_load_string()“ ab, sobald ein Speicher eingetragen war. Gemessen in WSL mit PHP 8.3 ohne die xml-Erweiterungen; erzeugt werden die Vorlagen auch ohne sie.
- **Geändert – Protokoll leeren nur mit Haken:** Der Knopf „Protokoll leeren“ verlangt jetzt den Haken „Ja, das Protokoll leeren“, wie in den übrigen Plugins dieser Reihe; ohne ihn bleibt das Protokoll, und die Meldung sagt es.
- **Behoben – Vorlagen nur für eingetragene Speicher:** Eine Importvorlage entsteht nur noch für eine eingetragene Gerätenummer, jede andere wird mit Meldung abgewiesen. Bis 1.1.38 ergaben „abc“ und 0 still die Vorlage für Speicher 1, 12 die für Speicher 9, und eine nicht eingetragene Nummer wie 7 bekam eine Vorlage für einen Speicher, den es nicht gibt (gemessen unter PHP 7.4 und 8.4). Der Knopf „Sollwert (HTTP, mit Aktionstoken)“ nimmt jetzt den ersten eingetragenen Speicher statt fest Nummer 1.
- **Berichtigt – Hilfe, Abschnitt Datenschutz:** Die Hilfe nennt jetzt die Orte, an denen Einstellungen und Aktionstoken liegen, wie dieses README seit 1.1.5; bis 1.1.38 stand dort noch „ausschließlich in … marstek.json“.
- **Neu – PV-Prognose für die aWATTar-Kopplung (ab Werk aus):** Erwartet die PV-Prognose aus `haus/pv` (Anbieter Weatherdata ab 0.9.10) für den kommenden Tag mindestens die eingestellte Schwelle in kWh, lehnt das Plugin Ladesollwerte der aWATTar-Kopplung (`von=awattar`) mit `ERR=PV_PROGNOSE` ab – an derselben Stelle und auf dieselbe Weise wie die Urlaubsregel. Vor 12 Uhr zählt der Rest des Tages (`haus/pv/heute_rest_kwh`), ab 12 Uhr der morgige Tag (`haus/pv/morgen_kwh`). Die Prognose gilt nur, solange sich `haus/pv/zaehler/weatherdata` binnen zwei Minuten ändert, `haus/pv/ok` 1 meldet und `haus/pv/datum` heute ist; sonst gilt das bisherige Verhalten. Ein Ladesollwert aus Loxone bleibt unberührt. Gelesen wird mit dem vorhandenen abgekoppelten Leser der Haus-Themen. Haken im Reiter Einstellungen, Abschnitt Spotpreise; der Reiter Test zeigt die Lage. Gemessen mit einer Broker-Attrappe auf dem Arbeitsrechner (PHP 7.4 und 8.4); mit Weatherdata und einem echten Broker nicht gemessen.
- **Neu – Entladesperre beim E-Auto-Laden (ab Werk aus):** Solange eines der eingetragenen Fahrzeuge (höchstens 4, Name wie unter `haus/fahrzeug/<name>/` gemeldet) mit frischem Zähler `laedt` = 1 meldet und nicht `zuhause` = 0, wird ein Entladesollwert auf 0 W begrenzt (`HINWEIS=FAHRZEUG_LAEDT`) – an derselben Stelle wie das Urlaubsfenster, damit der Speicher nicht in das Auto entlädt. Schweigt die Quelle, wird nicht gesperrt. Im Auto- oder AI-Modus regelt der Speicher selbst; die Sperre wirkt nur auf Sollwerte. Haken im Reiter Einstellungen, Abschnitt Schutz. Gemessen mit einer Broker-Attrappe (PHP 7.4 und 8.4); mit einem Fahrzeug-Plugin nicht gemessen.
- **Neu – Abwesenheit wie Urlaub (ab Werk aus):** Meldet `haus/anwesenheit/jemand` (Anbieter BLE-Scanner NG) ohne Unterbrechung mindestens die eingestellten Stunden 0, gilt das Urlaubsfenster wie im Urlaub, auch ohne die Urlaubsregel aus dem Kalender; `marstek/urlaub` meldet dann 1. Eine 1, `-`, eine schweigende Quelle oder ein Neustart beginnen die Zählung neu. Haken im Reiter Einstellungen, Abschnitt Schutz. Gemessen mit einer Broker-Attrappe (PHP 7.4 und 8.4); mit BLE-Scanner NG nicht gemessen.
- **Geprüft, nicht geändert – Kappung der Ereignisliste:** Ob die Ereignisliste beim Kappen eine veraltete Dateigröße aus dem Zwischenspeicher von PHP liest, wurde in 5 000 Aufrufen in einem Prozess gemessen, auch mit einer Abfrage derselben Datei vor jedem Aufruf: unter PHP 7.4 und 8.4 keine verpasste Kappung, weil die Abfrage des Ordners davor den Zwischenspeicher verdrängt. Eine Abschrift ohne diese Abfrage verpasste unter PHP 7.4 zwei Kappungen; deshalb unverändert, aber vermerkt.

## Neu in 1.1.38

- **Geändert – Takt ruht während des Updates schon in der Schale:** Der Minutentakt endet bei laufender Aktualisierung jetzt, bevor ein Programm startet. Bis 1.1.37 hielt erst das aufgerufene Skript an; Daten gingen dabei nicht verloren. Ist die Marke eine Stunde oder älter, liegt sie in der Zukunft oder enthält sie keine Unixzeit, gilt sie nicht, damit eine abgebrochene Aktualisierung den Takt nicht dauerhaft stilllegt. Alle Plugins dieser Reihe fragen die Marke mit demselben Block ab. Es wirkt schon beim Update auf diese Fassung, denn der Installer legt die Takte der neuen Fassung vor der Lücke an, und das `preupgrade.sh` der neuen Fassung legt die Marke an. Gemessen in einer Nachstellung des Update-Ablaufs auf dem Arbeitsrechner (WSL); am Gerät nicht gemessen.
- **Geändert – Befehlsbrücke 1.0.3:** Während einer Aktualisierung legen Wächter und Start der Befehlsbrücke nichts mehr an. Bis 1.0.2 entstanden in der Lücke `befehle/`, die Optionsdateien und die Sperrdatei, bevor die Marke den Start abwies. Gemessen in einer Nachstellung auf dem Arbeitsrechner (WSL); am Gerät nicht gemessen.
- **Gemeinsames Sprachmodul 1.4.4:** Das Modul bringt einen gemeinsamen Weg mit, die Einstellungen der Sprachausgabe in der Konfiguration zu prüfen: unbekannte Einträge verwerfen, jeden ungültigen Eintrag einzeln nennen und alles mit denselben Sätzen melden. Dieses Plugin ruft diesen Weg nicht auf; an seinem Verhalten ändert sich dadurch nichts. Gemessen auf dem Arbeitsrechner: Abschrift byte-gleich mit der Stammfassung 1.4.4, Abschnitt [ANSAGE] der Sprachdateien um die drei Sätze dieses Wegs ergänzt und gleich der Textdatei 1.4.4 (317 Schlüssel), Syntax unter PHP 7.4 und 8.4; am Gerät nicht gemessen.

## Neu in 1.1.37

- **Einstellungen sichern und zurückspielen mit dem gemeinsamen Sicherungsmodul 1.2.11 statt 1.2.9:** Neu in 1.2.10 ist, dass ein leerer Wert auch in einem Teil der Sicherung, der nur aus einem einzelnen Wert besteht (etwa einem Zugangsschlüssel in einer eigenen Datei), einen gesetzten Wert nicht mehr überschreibt; er bleibt stehen und wird in der Meldung genannt. Dieses Plugin führt keinen solchen Teil; an seinem Verhalten ändert sich dadurch nichts. Gemessen mit dem Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4 (3 Vorfassungen zurückgespielt). Am Gerät nicht gemessen.
- **Sicherungsmodul 1.2.11:** Wandelt ein Plugin beim Zurückspielen eine Sicherung aus einer Textdatei um, sagt die Meldung das jetzt mit einem gemeinsamen Satz, und Mängel darin werden in allen Plugins mit denselben Bezeichnungen genannt. Dieses Plugin wandelt keine Textdateien um; an seinem Verhalten ändert sich dadurch nichts. Gemessen mit dem Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4. Am Gerät nicht gemessen.

## Neu in 1.1.36

- **Verhalten geändert – Einstellungen sichern und zurückspielen mit dem gemeinsamen Sicherungsmodul 1.2.9 statt 1.2.2:**
  - Eine Sicherungsdatei, die ein Editor mit einer unsichtbaren Markierung am Anfang (UTF-8-BOM) gespeichert hat, wird jetzt gelesen wie ohne sie. Bis 1.1.35 wurde sie als nicht lesbare Sicherung abgewiesen.
  - Einträge der geltenden Einstellungen, die diese Fassung nicht kennt (etwa aus einer Bearbeitung von Hand), fallen beim Zurückspielen weiter weg, werden jetzt aber mit ihrem Namen genannt, nie mit ihrem Wert. Bis 1.1.35 fielen sie still weg.
  - Jede unbekannte Einstellung wird in der Meldung genau einmal genannt.
  - Die übrigen Neuerungen der Modulfassungen bis 1.2.9 betreffen Fähigkeiten, die dieses Plugin nicht nutzt; an ihm ändert sich dadurch nichts.
- **Knopf „Dokumentation“:** `plugin.cfg` nennt jetzt `WEBSITE=` mit diesem Repository; LoxBerry übernimmt die Adresse bei der Installation und zeigt sie in der Plugin-Verwaltung als Knopf.
- Sicherungen der früheren Fassungen werden weiter angenommen wie bisher; gemessen mit dem Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4, der über einen Webserver die echten Knöpfe drückt und 3 Vorfassungen zurückspielt. Am Gerät nicht gemessen.

## Neu in 1.1.35

- **Verhalten geändert – Einstellungen sichern und zurückspielen nach der gemeinsamen Vorlage:** Die Knöpfe im Reiter *Einstellungen* arbeiten jetzt mit demselben Sicherungsmodul (1.2.2) wie die übrigen Plugins dieser Reihe. Für den Anwender ändert sich:
  - Die Sicherungsdatei trägt im Kopf das Kennzeichen des Plugins (`_plugin`) und die Fassung (`_fassung`). Eine Datei eines anderen Plugins und eine Datei ohne Kennzeichen werden als Ganzes abgewiesen; es ändert sich dann nichts. Sicherungen dieses Plugins von 1.1.5 bis 1.1.34 tragen noch kein Kennzeichen; sie werden an ihrem Kopf `_hinweis` erkannt und weiter angenommen, und die Meldung sagt das. Sicherungen bis 1.1.4 hatten gar keinen Kopf; sie lassen sich von einer fremden Datei nicht sicher unterscheiden und werden seit dieser Fassung abgewiesen (bis 1.1.34 wurden sie angenommen).
  - Eine Einstellung, die diese Fassung nicht kennt, wird nicht übernommen und mit ihrem Namen gemeldet, nie mit ihrem Wert – oben in der Datei, in den Blöcken der Sprachansagen und je Gerät. Die übrigen Einstellungen werden zurückgespielt. Bis 1.1.34 wies ein unbekannter Name die ganze Datei ab.
  - Ein leerer Wert in der Sicherung überschreibt keinen bestehenden; der bisherige Wert bleibt, und die Meldung nennt den Namen. Bisher galt das nur für das Aktionstoken. In der Geräteliste gilt das nicht, weil ein Gerät dort nicht sicher seinem Gegenstück zugeordnet werden kann (die Nummer darf fehlen).
  - Einstellungen, die erst nach 1.1.5 dazukamen (Befehlsbremse, Schreiber-Wache, Befehle über MQTT, HTTP-Lesezweig, Haus-Themen, Urlaubsfenster, Sprachansagen), behalten ihren geltenden Wert, wenn sie in einer älteren Sicherung fehlen; die Meldung nennt sie. **Fehlt dagegen eine Einstellung, die jede Sicherung seit 1.1.5 trägt** (etwa die Geräteliste oder das Aktionstoken), wird die Datei abgewiesen und es ändert sich nichts. Bis 1.1.34 behielt jede fehlende Einstellung still ihren bisherigen Wert.
  - Eine halb gültige Datei ändert weiterhin nichts, und alle Beanstandungen werden genannt.
- **Verhalten geändert – Zurückspielen nur mit Haken:** Zwischen dem Feld für die Sicherungsdatei und dem Knopf „Einstellungen zurückspielen“ steht ein Haken „Ja, die geltenden Einstellungen durch die Sicherung ersetzen“, ab Werk aus. Ohne ihn wird die Datei nicht gelesen und nichts geändert, und die Meldung sagt es. Haken, Text und die Prüfung der hochgeladenen Datei (über das Formular gekommen, höchstens 256 KB) kommen aus dem gemeinsamen Sicherungsmodul und sind in allen Plugins dieser Reihe gleich.
- **Meldung nach dem Zurückspielen:** Sie sagt jetzt, dass der Minutentakt die zurückgespielten Einstellungen bei seinem nächsten Lauf liest, und – wenn sich „Befehle über MQTT annehmen“ dadurch ändert – ob die Befehlsbrücke gestartet oder angehalten wurde. Die Zweitschrift neben dem Konfigordner wird danach nachgemessen; weicht sie ab, sagt die Meldung es.
- **Einmalmeldung am Ort der Hausregel:** Die Meldung über die Umleitung nach einem Knopfdruck liegt jetzt unter `data/plugins/<Ordner>/einmalmeldung.json`, nicht mehr im Verlaufsordner daneben.
- **Einbindung in Loxone, Seite „Marstek Venus E“, Schritt 3:** Der Satz, das MQTT-Gateway lege bei einem umbenannten Eingang einen zweiten an, ist berichtigt: Die Eingänge werden in Loxone Config mit genau dem Titel aus der Tabelle angelegt; das Gateway ordnet nur über den Namen zu.
- Gemessen mit dem Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4, der über einen Webserver die echten Knöpfe drückt, und mit Sicherungen aller 33 Vorfassungen im Arbeitsordner (1.1.2 bis 1.1.34: 30 mit Kopf angenommen, 3 ohne Kopf abgewiesen); am Gerät nicht gemessen.

## Neu in 1.1.34

- Gemeinsames Sprachmodul 1.4.3: Als LoxBerry-Wurzel aus `LBHOMEDIR` gilt für die Sprachausgabe nur noch ein Ordner mit `config/plugins`, `data/plugins` und `config/system/general.json`; bis 1.4.2 genügte `config/system`, und ein Prüfstand oder Rest mit diesem Ordner wurde wie ein LoxBerry gelesen. Auf einem LoxBerry ändert sich nichts.

## Neu in 1.1.33

- Gemeinsames Sprachmodul 1.4.2: Wird eine Ansage bewusst nicht gesprochen (gerade eben schon gesagt, gesperrt oder Ruhezeit), steht das im Protokoll jetzt so – und nicht mehr als Fehler.

## Neu in 1.1.32

- **Update:** Scheitert die Sicherung oder die Marke, bricht das Update ab und die bisherige Fassung bleibt.
- **Sprechtoken:** Ein von Hand eingetragenes Alexa- oder Google-Token wird nicht mehr vom Token des Nachbar-Plugins überschrieben.
- **Tagesbilanz:** Der erste Lauf nach Mitternacht trägt den Vortageswert nicht mehr in den neuen Tag; Wochen-, Monats- und Gesamtsummen stimmen ab jetzt. Bereits falsch gespeicherte Tage bleiben, wie sie sind.
- **Preisabruf:** Der eigene aWATTar-Abruf fragt einen vollständigen Tag nicht erneut, morgen erst ab 13 Uhr und dann höchstens alle 15 Minuten; am 25-Stunden-Tag fehlt die letzte Stunde nicht mehr.
- **Befehlsbremse:** Nach einem gekappten Sollwert gilt der tatsächlich gesetzte Wert als derselbe Befehl.
- **Formular:** Ein beanstandeter Tafel- oder HomePod-Name bleibt zur Korrektur im Feld stehen.

## Neu in 1.1.31

* **Ansagen auch auf den offenen Dashboard-Tafeln, ab Werk an.** Mit Dashboard ab 0.9.40 und einer offenen Tafel kommt jede Ansage dieses Plugins auch dort an: Gong, Sprache und der Text groß. Ohne Dashboard oder ohne offene Tafel wird das Ziel ohne Fehler übergangen. Ausschalten: Reiter *Einstellungen*, Haken „Auch auf offenen Dashboard-Tafeln ansagen“; ein gespeichertes Aus bleibt. Es gelten dieselben Regeln wie für die Lautsprecher.
* **Berichtigt:** Auf einem englischen LoxBerry steht in den Testzeilen nicht mehr das deutsche „keine Antwort“.
* **Gemeinsame Sprachausgabe 1.4.0.** Einstellungen und ein gespeichertes Aus bleiben, wie sie sind; am Gerät ist nichts einzurichten.

## Neu in 1.1.30

**Ab dieser Fassung sind die Sprachansagen ab Werk an, auch nach einem Update, wenn Sie die Ausgabeart nie gespeichert haben.** Eine gespeicherte Einstellung bleibt, wie sie ist, auch „aus“. **Ausschalten:** Reiter *Einstellungen*, Abschnitt *Sprachansagen*, Ausgabeart **„aus“** wählen und speichern; das bleibt auch nach jedem weiteren Update aus.

* **Was angesagt wird:** Speicher antwortet nicht und wieder da; „kein Sollwert aus Loxone“ gibt es als Haken, ab Werk aus.
* **Wohin:** ab Werk zugleich Loxone Music Server (braucht seine Adresse), Google-Lautsprecher über Chromecast4lox (braucht dort ein Standardgerät oder hier den Namen) und Amazon Echo über Alexa-NG. Ein Ziel, das nicht bereitsteht, wird ohne Fehler übergangen; der Abschnitt *Sprachansagen* sagt, was ihm fehlt. Das Sprechtoken der beiden Plugins müssen Sie nicht abschreiben: Es wird übernommen, in der Konfiguration gespeichert und nachgezogen; ein von Hand eingetragenes bleibt.
* **Wann nicht:** Nachtruhe 22 bis 7 Uhr (einstellbar, wird nicht nachgeholt; Dringendes spricht trotzdem), dieselbe Ansage höchstens einmal in 30 Minuten (einstellbar) und solange Loxone das retained MQTT-Thema `haus/ansage/ruhe` auf 1 setzt (das gilt auch für Dringendes). Die Testansage spricht immer. Ausgabeart, Ziele und Regeln reisen in der Sicherung mit, das Sprechtoken nie.
* **Der Minutenlauf wartet nicht auf Lautsprecher:** Gesprochen wird in einem eigenen Vorgang.
* **Berichtigt:** Der Leser der Haus-Themen hat jetzt auch beim Lesen eines Pakets eine feste Frist. Meldungen im LoxBerry-Benachrichtigungszentrum gingen aus dem regelmäßigen Lauf verloren, das ist behoben.


## Neu in 1.1.29

Bilder der Einbindung erneuert: Das Bild der Seite „Marstek Venus E Steuerung“ zeigt die neu angeordnete Seite. Sonst keine Änderung gegen 1.1.28.

## Neu in 1.1.28

Pflegefassung der Nachtwelle (29.10.2026) mit dem Nachzug der Anbieterregel für `haus/speicher`:

* **Befehlsbrücke 1.0.2** (gemeinsame Stammfassung). Die Vorlage der MQTT-Befehle (`VQ_marstek_mqtt.xml`) kommt jetzt wie die Ausfuhren der Loxone
  Config mit Windows-Zeilenenden (CRLF). Titel, Adresse und Befehle sind unverändert, ein Neuimport ist
  nicht nötig.
* **Reiter Test, neue Zeile „Gateway V2: sind alle Datenpunkte der Hakenliste angehakt?“** Unter MQTT-Gateway V2
  liest das Plugin `config/system/subscriptions.json` und nennt jeden Datenpunkt der Hakenliste (Reiter MQTT),
  der dort nicht angehakt ist, und jeden, bei dem „Noncached“ nicht stimmt (`rang_ok`, `energie_ok`, `ok` und `status/befehle` brauchen es, die übrigen nicht).
  Unter Gateway V1 und bei ausgeschalteter MQTT-Veröffentlichung heißt die Zeile „trifft nicht zu“.
* **Kopf, Zeile MQTT:** Groß steht weiter der Schalter dieses Plugins, klein darunter jetzt der Autostart des
  MQTT-Gateways (ein/aus, „nicht feststellbar“ ohne MQTT-Abschnitt in der LoxBerry-Konfiguration) – wie in
  den übrigen Plugins.
* **Anbieterregel für `haus/speicher`** (gemeinsames Stück `haus_anbieter.php`, wie Zendure SolarFlow 0.9.38):
  Nur EIN Speicher-Plugin im Haus sendet den Speicherstand an andere Plugins. Neu ist
  `haus/speicher/anbieter` = `marstekvenus` (retained, immer, auch ohne Werte). Ist schon ein anderes Plugin
  Anbieter, wartet diese Installation; der neue Knopf „Diese Installation soll Anbieter sein“ (Reiter MQTT)
  übernimmt. Wird Marstek so abgelöst, hört es selbst auf und räumt die Themen des anderen beim Ausschalten oder
  Deinstallieren **nicht** mehr ab (bis 1.1.27 geschah das auch dann, wenn inzwischen ein anderer sendete).
  Wer bisher schon Anbieter war, bleibt es. Beim Abräumen sind es jetzt fünf Themen (mit `anbieter`).
* **Behoben: Antworten des Speichers wurden verworfen** (Fehler bis 1.1.27). Das Plugin fragte mit einer
  Kennung (`id`) bis 999 999; der Venus E mit Firmware 148 gibt sie nur als 16-Bit-Zahl zurück (id mod 65536).
  Das Plugin hielt die Antwort deshalb für fremd und verwarf rund 93 % – `OK` sprang zwischen 1 und 0, der
  Healthcheck meldete „Kein Speicher antwortet“, und ein Sollwert galt als gescheitert und wurde nachgeholt.
  Jetzt liegt die `id` im Bereich 1–65535, und eine Antwort mit der vollen `id` oder der `id` mod 65536 gilt als
  passend; jede andere bleibt fremd. Verworfene Antworten zählt das Plugin getrennt: Healthcheck, Reiter Test
  und Protokoll sagen dann „Antwort verworfen (id passt nicht)“ statt „Kein Speicher antwortet“.

## Neu in 1.1.27

Gruppe 22 (Hausherr 25.10.2026): Korrekturen aus der Prüfung der Fremdbefunde, Hausform und drei Haus-Themen
nach Regeln/07 Nr. 15 – alle neuen Haken **ab Werk aus**.

* **Strompreis aus dem Haus** (Reiter Einstellungen, „Strompreis vom Spotpreis-Plugin übernehmen“): Marstek liest
  `haus/strompreis/*` (Vorschau der Endpreise, Raster 900 oder 3600 s) und bildet daraus seine Ränge –
  Viertelstunden als Stundenmittel, ohne eigenen Aufschlag. Schweigt das Spotpreis-Plugin länger als zwei Minuten
  oder deckt es die laufende Stunde nicht, holt das Plugin wie bisher selbst bei aWATTar. Neues Feld `QUELLE`
  hinten im Satz `ranks` (MQTT `rang_quelle`: 0 eigener Abruf, 1 Spotpreis-Plugin, -1 keine Preise). Auch der
  eigene Abruf fasst Viertelstunden jetzt zu Stundenmitteln zusammen (bis 1.1.26 zählte jede Viertelstunde als
  eigene „Stunde“).
* **Urlaubsregel aus dem Kalender** (Reiter Einstellungen, Abschnitt Schutz; liest `haus/kalender` des Plugins
  Ferien und Feiertage): im Urlaub werden Sollwerte außerhalb des Urlaubsfensters (ab Werk 20–80 %) auf 0 W
  begrenzt, Ladesollwerte der aWATTar-Kopplung abgelehnt (`ERR=URLAUB_NETZ`), und Loxone erfährt es über das neue
  Thema `marstek/urlaub` (1/0/-1, Musterprojekt „Marstek Venus E Steuerung“ Nr. 63/64).
* **Speicherstand an andere Plugins** (Reiter MQTT): `haus/speicher/soc`, `kwh`, `leistung`, `richtung` und
  `zaehler` – über eine kurze Sitzung direkt am Broker; beim Ausschalten und bei der Deinstallation mit Rücklesen
  abgeräumt, nur wenn diese Installation Anbieter ist oder war.
* **Verlauf für das Dashboard:** `marstek.php?verlauf=svg|json&dev=n[&tag=JJJJMMTT]` (lesend, ohne Token).
* **HTTP-Lesezweig hinter einem Haken** (Reiter Einbindung, „Bestehende Anlagen“): `status`, `energy`, `summe`,
  `ranks` und `verlauf` antworten nur mit „HTTP-Lesezweig für Loxone annehmen“ – bei einem Update an, bei einer
  Neuinstallation aus (sonst HTTP 403 `ERR=ENDPUNKT_AUS`). Sollwert und Modus (`?p=`, `?mode=` mit Token),
  Selbsttest und Diagnose bleiben.
* **Korrekturen:** Upgrade-Marke fällt erst in postupgrade, die Sicherung wird dort nur bei Abweichung und atomar
  zurückgespielt; eine Marke aus der Zukunft hält den Takt nicht mehr an; `cron.01min` legt den Protokollordner
  an und läuft auch ohne ihn; `mosquitto-clients` in der Paketliste; Zurückspielen einer Sicherung räumt den alten
  Präfix ab und schaltet die Befehlsbrücke wie das Speichern; Fehler nicht mehr in der Seite (Downloads sauber);
  Reiter Test mit dem Port des Webservers; Schalter des Endpunkts am Wert; unbekannte Argumente an `cron.php`
  enden mit rc 2; Hilfelink auf die eigene Wikiseite.
* Befehlsbrücke 1.0.1 (gemeinsame Stammfassung). Baustein-Liste „Marstek Venus E Steuerung“ jetzt 65 Zeilen,
  Preise in den Statustexten in EUR/kWh, Vermerke „Noncached“.

## Neu in 1.1.26

**Sollwert über MQTT freigegeben** (Hausherr 20.10.2026, nach einer Nachtmessung mit Gateway Fassung 2: kein
Verlust am UDP-Eingang 11884).

* Der Sollwert geht wie die Tasten über MQTT: `publish marstek/befehl/sollwert <v.0>` am gemeinsamen Ausgang
  „LoxBerry MQTT-Gateway“ (Musterprojekt Seite „Marstek Venus E Steuerung“, Nr. 35). Er braucht die Haken
  „Befehle über MQTT annehmen“ (Reiter MQTT) und „Steuerung aktiv“ (Reiter Einstellungen). Die Vorlage
  `VQ_marstek_mqtt.xml` enthält ihn jetzt (Knopf „Sollwert und Tasten Auto/AI (MQTT-Befehle)“).
* Mit Gateway Fassung 1 verliert der UDP-Eingang unter Last Datagramme. Der 30-s-Takt fängt das ab: Der Speicher
  bleibt erst nach sieben verlorenen Sollwerten in Folge stehen.
* Der HTTP-Weg (Vorlage „Marstek steuern Venus E“ mit Aktionstoken) bleibt für bestehende Anlagen erhalten.
* Im Reiter Test erscheint der Sollwert über MQTT als Schreiber „mqtt“. Wer unter „Fremde Schreiber abweisen“
  nur „loxone“ zulässt, muss „mqtt“ ergänzen, sonst werden Sollwerte über MQTT als FREMDSCHREIBER abgewiesen.
* Baustein-Liste „Marstek Venus E Steuerung“ wortgleich zum Musterprojekt (Stand 20.10.2026, Nr. 35, 36, 45).

## Neu in 1.1.25

Gruppe 1 – Umstellung auf MQTT (Hausherr 18.10.2026: Werte UND Befehle zwischen Plugin und Loxone gehen über
MQTT; das LoxBerry-Plugins Musterprojekt nutzt nur noch MQTT; die HTTP-Wege bleiben für bestehende Anlagen).

* **Namenstabelle** im Reiter **Einbindung in Loxone**, Schritt 2: für die Werte über das MQTT-Gateway gibt es
  **keine Importvorlage** (Entscheidung des Hausherrn 19.10.2026; die LoxBerry-Anleitung zum MQTT-Gateway verlangt
  einen einfachen „Virtuellen Eingang“). Die Tabelle nennt je Wert den Gateway-Namen zum Kopieren (`marstek_soc`,
  `marstek_rang_curp`, `marstek_status_zaehler` …), Bedeutung, Einheit/Bereich und Zahl/Text; daraus legt man in
  Loxone Config je Wert einen Virtuellen Eingang an („Als Digitaleingang verwenden“ nicht aktivieren). Der
  LoxBerry-Benutzer am Miniserver braucht Rechte auf die Eingänge. Wer die Seiten aus dem LoxBerry-Plugins
  Musterprojekt kopiert, bekommt die Eingänge mit. Importierbar bleiben die Vorlage der Tasten Auto/AI
  (`VQ_marstek_mqtt.xml`, Virtueller Ausgang an UDP 11884) und die HTTP-Vorlagen für bestehende Anlagen.
* **Gateway Fassung 1 und 2:** Schritt 3 nennt je Fassung, was zu tun ist – unter Fassung 1 das Abo
  `marstek/#` (das Plugin meldet es zusätzlich über `config/plugins/marstekvenus/mqtt_subscriptions.cfg`),
  unter Fassung 2 die Hakenliste (seit 1.1.27 38 Datenpunkte bei einem Speicher, vier davon „Noncached“).
* **Lebenszeichen** nach Hausstandard: `marstek/status/zaehler`, `status/ts` und `status/ok` jede Minute, nie
  retained. `takt_zaehler`/`takt_ts` bleiben für bestehende Anlagen (abgelöst; ein Abbau wird angekündigt).
* **Befehle über MQTT** (gemeinsame Befehlsbrücke, `bin/befehlsbruecke.php`/`.sh`, Zuordnung
  `bin/befehle_zuordnung.php`): `marstek/befehl/modus_auto` und `marstek/befehl/modus_ai` (Nutzlast `1`),
  Speicher 2 bis 9 unter `marstek/befehl/<nr>/…`. Quittung auf `…/quittung` („angenommen“ oder „abgelehnt:
  <Grund>“, nie retained), Lebenszeichen `marstek/status/befehle` (1 läuft, 0 aus, -1 Fehler). Neuer Haken
  **„Befehle über MQTT annehmen“** im Reiter MQTT, **ab Werk aus**; die Tasten greifen ein und brauchen
  zusätzlich „Steuerung aktiv“. Die Brücke startet und endet mit dem Minutentakt, das Update hält sie an, die
  Deinstallation beendet sie samt Zugangsdaten. Die Verarbeitung von `?p=` und `?mode=` steht dafür in einer
  Funktion, die Endpunkt und Brücke gemeinsam nutzen – am HTTP-Weg ändert sich nichts.
* **Sollwert:** In 1.1.25 blieb er noch beim HTTP-Weg; die Brücke kannte ihn schon (`marstek/befehl/sollwert`,
  Sperrminute 50 s), aber gesperrt. Seit 1.1.26 ist er über MQTT freigegeben (siehe oben).
* **-1 statt 0, wo kein Wert da ist** (auch in der HTTP-Zeile): Ränge ohne Preise (`CURP`, `MINP`, `MAXP`,
  `SPREAD`, `NEXTP`), nie gelesene Energiezähler, unbekannte Firmware; über MQTT einmal -1 für Ladezustand,
  Firmware, Antwortzeit, Leistungen und Temperatur, solange noch nie gemessen wurde. In den HTTP-Vorlagen tragen
  die betroffenen Befehle MinVal -1. Wer in Loxone auf „0 = kein Preis“ prüft, prüft jetzt auf -1.
* **Energiezähler über MQTT:** `energie_ok` und `energie_alter` jede Minute (`energie_ok` fällt nach 900 s auf
  0 wie am Endpunkt); ohne Modbus halbstündlich `energie_ok 0` und `energie_alter -1` statt nie etwas.
* **Bestehende HTTP-Anlagen und -1:** Die HTTP-Vorlagen tragen an elf Befehlen jetzt MinVal -1. Schon
  importierte Eingänge behalten MinVal 0 und zeigen bei „kein Wert“ weiter 0 – wer -1 sehen will, stellt MinVal
  am Eingang in Loxone Config auf -1.
* **Baustein-Listen** wortgleich zum Musterprojekt (Stand 18.10.2026): Seite „Marstek Venus E“ mit MQTT-Namen
  und Lebenszeichen (Validierung 600 s), Seite „Marstek Venus E Steuerung“ 36 → 62 Zeilen (Sendetakt 30 s,
  Meldung „Sollwert kommt nicht an“, Wallbox-Abzug, Spot-Ersparnis mit Wochenbericht), Seite „Marstek Venus E
  Werte“ 30 → 37 Zeilen (Monatsbilanz als Push); drei neue Bilder.
* **Umstellen:** Wer auf MQTT umstellt, legt die Virtuellen Eingänge nach der Namenstabelle an (die HTTP-Behälter
  vorher löschen, sonst doppelte Bausteine). Wer bei HTTP bleibt, muss nichts tun.

## Neu in 1.1.24

Textnachzug zum Musterprojekt, Reiter **Einbindung in Loxone**, Seite „Marstek Venus E Werte“:

* Nr. 3 „Marstek Rang günstig“ und Nr. 4 „Marstek Rang teuer“ beschreiben jetzt, was die Befehle liefern: den
  Rang der laufenden Stunde in den nächsten 24 Stunden (1 = günstigste bzw. 1 = teuerste Stunde, 99 = keine
  Preise). Bisher las sich die Zelle wie ein Ein/Aus-Wert („1 = günstigste Stunde“). Nr. 4 ist wie Nr. 3 eine
  weitere Instanz der Seite „Marstek Venus E Steuerung“ und dient hier nur der Anzeige.
* **Kein Neuimport nötig** und im eigenen Projekt nichts zu ändern – nur die Beschreibung in der Tabelle ist
  berichtigt. Vorlagen, Bilder, Endpunkt und Regelung sind unverändert.

## Neu in 1.1.23

Einbindung in Loxone in Vollausstattung: drei Seiten aus dem LoxBerry-Plugins Musterprojekt mit drei
Bildern und je einer Schritt-für-Schritt-Anleitung („So übernehmen Sie diese Seite“). Sie ersetzen die
eine Baustein-Liste mit 44 Zeilen.

* **Seite „Marstek Venus E“** (35 Zeilen): alle 12 Statuswerte, Ausfall- und Soll-Ist-Meldung über zwei ODER an
  eine Benachrichtigung (die Soll-Ist-Prüfung nur bei frischem Sollwert und erst nach 900 s), drei Status,
  Zähler für Speicher, Tasten Auto und AI.
* **Seite „Marstek Venus E Steuerung“** (36 Zeilen): Hauptschalter „Speicher-Regelung ein“ (ab Werk aus),
  PV-Überschuss laden, ins Haus entladen, günstige Stunden aus dem Netz laden, teure Stunden entladen;
  „Senden erlaubt“ treibt Analogspeicher und Dither – bei ausgeschalteter Regelung sendet Loxone nichts mehr.
* **Seite „Marstek Venus E Werte“** (30 Zeilen): alle 13 Rangwerte und 10 Zählerwerte, vier Status, Meldung
  „Spotpreise fehlen seit 2 Stunden“.
* **Berichtigt – wer nach der bisherigen Liste gebaut hat, bitte ansehen:**
  * **Rang in Ladestunden** vergleicht jetzt richtig herum: „Kleiner oder gleich“ mit dem Rang an I1 und der
    Anzahl an I2. Bis 1.1.22 stand dort „I1 = #5, I2 = RANK“ (Anzahl ≤ Rang) – damit lud das Spotpreis-Laden in
    den teuersten statt in den günstigsten Stunden. In Loxone die beiden Eingänge tauschen.
  * **Regelung mit der eigenen Batterieleistung:** „Überschuss ohne Speicher“ = Batterieleistung minus
    Netzleistung, Lade- und Entladewunsch daraus mit 100 W bzw. 50 W Abstand. Aus der Einspeisung allein
    pendelte der Sollwert im Zwei-Minuten-Takt zwischen Überschuss und 0 W (gerechnet, nicht am Gerät gemessen).
  * Formeln groß geschrieben (MAX, MIN, ABS) – klein meldet Config „Ungültige Formel“.
  * Analogwertvalidierung: Haken bei ‚En‘ im Eigenschaftsfenster entfernen (Config legt En negiert an); der
    Satz „unbeschaltet zeigt En Aus“ ist gestrichen.
  * Die Texte nennen die Befehlstitel der Vorlage („Marstek Herzschlag (vorige Runde)“) statt der Schlüssel
    MARSTEK_STATUS_…, die es seit 1.1.7 nicht mehr gibt; Typen wie in Config (Schalter, Schieberegler,
    Kleiner oder gleich, Größer oder gleich). Schritt 1: HTTP und MQTT sind gleichwertig, das Musterprojekt
    nutzt HTTP.
* **Steuervorlage:** der Befehl „Sollwert setzen (W, + lädt / - entlädt)“ sendet `p=<v.0>` statt `p=<v>`
  (ganze Watt; der Endpunkt nimmt nur ganze Zahlen und weist sonst mit HTTP 400 ab). Wirkt erst nach neuem
  Import von `VQ_marstek_steuern.xml` – oder am vorhandenen Befehl in Loxone Config `<v>` von Hand in `<v.0>`
  ändern.
* **Vorlagen:** die Kommentare der Befehle und Behälter stehen in der Sprache der Oberfläche; Titel und
  Befehlserkennung bleiben fest deutsch bzw. unverändert – kein neuer Import nötig.
* Die Selbstprüfung im Reiter Test misst die drei Listen (Verweise nur rückwärts auf derselben Seite, UND/ODER
  mit zwei Eingängen); der Rechenkern (`--selbsttest`) prüft `<v.0>` im Sollwert-Befehl.
* Englische Oberfläche: die Bausteinnamen stehen deutsch wie im Musterprojekt.
* Gerendert unter PHP 7.4, 8.4 und 8.5, nicht am Gerät angesehen.

## Neu in 1.1.22

Baustein-Liste in der Schreibweise des Leitungswerkzeugs.

* **Baustein-Liste (Reiter Einbindung in Loxone):** Die Logikbausteine nennen ihre Quellen mit
  Eingang: `I1 = #12, I2 = #13` statt „#12, #13“, `I1 = #31, I2 = NEG (negiert)` statt „#31, NEG
  negiert“. Der Folgebaustein steht jetzt in der Spalte „Baustein“: `Formel → Virtueller Ausgang`
  (#38), `Einschaltverzögerung → Benachrichtigung` (#40). Gleiche Bausteine, gleiche Verbindungen.
* **Taktüberwachung (#41): Analogwertvalidierung statt „Änderungsüberwachung“** – diesen Baustein
  gibt es in Loxone Config nicht. Tmc 180 s wie die bisherige Schwelle, Min 0, Max 999;
  `MARSTEK_STATUS_ZAEHLER` an V, an En eine Konstante 1; der Ausgang E (error) geht an die
  Benachrichtigung. Steht der Minutentakt, liefert das Plugin -1 und löst damit ebenfalls aus.
* Nur Oberfläche; gerendert unter PHP 7.4, 8.4 und 8.5, nicht am Gerät angesehen.

## Neu in 1.1.21

Kopf wie alle Hausplugins: Statusübersicht über den Reitern, Zusammenfassung oben im ersten Reiter.

* **Statusübersicht über den Reitern** als Tabelle: Dienst (keiner, Cron jede Minute), Zahl der
  eingerichteten Speicher, Verbindung („n von m OK“), letzte echte Messung mit Alter und MQTT ein/aus –
  aus dem Zwischenspeicher, ohne Aufruf am Speicher. Die Kästen je Speicher darunter bleiben, wie sie sind.
* **Zusammenfassung** des Plugins in einem grünen Kasten oben im Reiter Einstellungen.
* Nur Oberfläche; gerendert unter PHP 7.4, 8.4 und 8.5, nicht am Gerät angesehen.

**In Loxone:** nichts zu tun.

## Neu in 1.1.20

Nachzug aus der Verbesserungsliste (`Pruefung-Durchgang-2026-09-29/VERBESSERUNGEN_OFFEN.md`, Entscheidung 19).
Gemessen an einer Speicher-Attrappe unter PHP 7.4, 8.3 und 8.5; nicht am Speicher.

* **Schreiber-Kennung genauer geprüft:** `&von=<kennung>` hat 1–32 Zeichen
  `A–Z a–z 0–9 _ -`, ohne Leerraum oder Zeilenende; sonst HTTP 400 `ERR=VON`, und es
  wird nichts gesendet. Bisher wurde eine Kennung mit angehängtem Leerzeichen oder
  Zeilenende still gekürzt und angenommen. Die Loxone-Vorlage setzt die Kennung
  ohne Leerraum; eine von Hand eingetragene Adresse mit `&von=loxone ` (Leerzeichen
  am Ende) bitte berichtigen.

## Neu in 1.1.19

Energie-1 Teil C1 (Verbesserungsliste `Pruefung-Durchgang-2026-09-29/VERBESSERUNGEN_OFFEN.md`, Entscheidung 25).
Gemessen an einer Speicher-Attrappe unter PHP 7.4, 8.3 und 8.5; nicht am Speicher.

* **Schreiber-Wache:** Sollwerte (`?p=`, `?mode=`) dürfen eine Kennung tragen
  (`&von=<kennung>`, 1–32 Zeichen; eine ungültige Kennung ergibt 400 `ERR=VON`).
  Kommen innerhalb von 15 Minuten (einstellbar) Sollwerte von mehr als einem
  Schreiber an denselben Speicher, meldet das Plugin es – im Protokoll, im
  Reiter Test („Schreiber der letzten 24 Stunden“) und in der Antwort
  (`;SCHREIBER=n`). Abgewiesen wird dabei nichts. Eine LoxBerry-Meldung ist
  zuschaltbar (ab Werk aus).
* **Fremde Schreiber abweisen** (ab Werk aus): Liste erlaubter Schreiber
  (Kennung, Adresse oder `kennung@adresse`); andere bekommen 409
  `GRUND=FREMDSCHREIBER`, und es wird nichts gesendet. `mode` wird nie
  abgewiesen. Erst einschalten, wenn die Liste im Reiter Test eine Weile nur den
  Miniserver zeigt.
* Die Loxone-Vorlage setzt `&von=loxone`. In einer bestehenden Einbindung genügt
  es, `&von=loxone` an die beiden Befehle anzuhängen (ein Neuimport legt doppelte
  Bausteine an); ohne Kennung erscheint der Miniserver als „ohne Kennung“.
* Ist der Merker der Wache unbrauchbar, geht der Sollwert trotzdem
  (`;WACHE=MERKER`, Protokollzeile). Kein neues MQTT-Thema.

## Neu in 1.1.18

Verbesserungen aus dem Durchgang vom 30.09.2026 (Verbesserungsliste
`Pruefung-Durchgang-2026-09-29/VERBESSERUNGEN_OFFEN.md`). Gemessen an einer
Speicher-Attrappe unter PHP 7.4, 8.3 und 8.5; nicht am Gerät.

**Befehlsbremse je Speicher**

* Derselbe Befehl (Sollwert ±1 W, gleiches `t`) geht innerhalb von 60 s nur
  einmal an den Speicher; weitere Aufrufe antworten mit `UNVERAENDERT=1` und
  senden nichts. Das schont den Speicher. Der Dither der Baustein-Liste
  erneuert den Watchdog weiter spätestens alle 60 s (gemessen: 0-mal
  abgelaufen).
* **Neue Einstellung „Mindestabstand 10 s“ (ab Werk aus):** Eingeschaltet wird
  ein anderer Sollwert oder Modus innerhalb von 10 s mit HTTP 429 und
  `WARTEN_S` abgewiesen. Ab Werk aus, weil eine Logik, die den Sollwert bei
  jeder Änderung schickt, sonst Werte verlöre.
* Gilt für `?p=`, `?mode=` und `&dev=alle` (je Speicher). Lässt sich der Merker
  der Bremse nicht öffnen, antwortet der Endpunkt mit 503.

**Oberfläche**

* Modell je Speicher als Auswahlfeld (Venus E / Venus E Mini / anderes). Es
  belegt die Leistungsgrenzen vor (Mini 1500/800 W); die Warnung über der
  Modellgrenze folgt dem gewählten Modell. Ohne Wahl gilt die Erkennung wie
  bisher.
* Nach einer Beanstandung stehen die eingetippten Werte wieder im Formular
  (Einstellungen und MQTT), das beanstandete Feld ist markiert.
* „Einstellungen sichern“ warnt gelb, wenn die eigene Sicherung das
  Zurückspielen nicht bestehen würde.

**Betrieb**

* Die MQTT-Schreibwege prüfen die Länge: eine gekürzte Schreibung oder ein zu
  langes Paket gilt als Fehlschlag und steht im Protokoll.

## Neu in 1.1.17

Durchgang vom 30.09.2026 mit vier Prüfern (Code, Oberfläche, Installer, MQTT).
Gemessen an einer Attrappe mit zwei Speichern (Venus E und Mini) und an einer
Broker-Attrappe unter PHP 7.4, 8.3 und 8.5; nicht am Gerät. Befunde mit
Datei:Zeile: `Pruefung-Durchgang-2026-09-29/MarstekVenus_BEFUNDE_UND_VERBESSERUNGEN.md`.
Die Abschnitte zu älteren Fassungen darunter beschreiben den damaligen Stand.

**Sollwerte**

* **Kein Sollwert mehr an einen fremden Speicher.** Schwieg ein Speicher kurz,
  ging der Befehl per Rundruf an alle Speicher im Netz, und zwar dauerhaft.
  An der Attrappe lud so ein Mini mit 2000 W. Jetzt gehen Schaltbefehle bei
  mehr als einem Speicher nie per Rundruf; eine Antwort zählt nur von der
  eingetragenen Adresse, und jeder Abruf versucht zuerst Unicast.
* Ein nachgeholter Sollwert verlängert den Watchdog nicht mehr: Er geht mit
  der Restzeit hinaus oder wird verworfen, wenn seine Zeit abgelaufen ist.
* Ein älterer Befehl kann einen neueren nicht mehr überholen.
* Werte außerhalb der Grenzen (`t` 30–3600 s, `p` bis zur Leistungsgrenze)
  werden weiter begrenzt, die Antwort sagt es jetzt mit `BEGRENZT=1`.
* Jede Abweisung und jeder Schaltbefehl steht gebremst mit dem Anrufer im
  Protokoll.
* „Übernehmen“ aus der Gerätesuche belegt die Grenzen des Modells vor (Mini
  1500/800 W). Über der Modellgrenze warnt die Seite.

**Endpunkt**

* `?status`, `?summe` und `?energy` antworten mit HTTP 503, solange noch nie
  gemessen wurde oder kein Speicher eingetragen ist.
* `OK=0`, sobald die Werte älter als das Dreifache des Takts sind.
* Bei einem schweigenden Speicher antwortet `?status` aus dem Stand des Takts
  in 0,1 s statt nach bis zu 24 s.

**MQTT**

* Nach einem Neustart mit schweigendem Speicher gehen keine erfundenen Nullen
  mehr retained hinaus (SOC, Firmware, Energiezähler); bei einer Störung geht
  nur das Signal hinaus, nicht die alten Werte.
* **Gerätenummern bleiben fest.** Wird ein Speicher entfernt, rücken die
  übrigen nicht mehr nach; die Themen des entfernten Speichers bekommen
  einmal `-1`.
* Ein Präfixwechsel räumt das alte Präfix ab und sendet unter dem neuen alles
  vollständig. Präfixe mit `/` am Rand, Leerzeichen oder Umlauten werden
  abgewiesen statt still umgeschrieben.
* 5 ms Pause zwischen den Nachrichten eines Stoßes.

**Oberfläche**

* Nach jedem Knopf leitet die Seite um; F5 würfelt kein neues Token mehr.
* Eingaben werden abgewiesen statt still verbogen. Formular und Sicherung
  prüfen gleich, die eigene Sicherung lässt sich immer zurückspielen. Eine
  Sicherung mit leerem Token lässt das laufende Token in Kraft.
* **Baustein-Liste:** #8 Export ist jetzt `max(0;-I1)`, #9 Bezug `max(0;I1)`.
  Bisher waren die Vorzeichen vertauscht; wer die Liste nachgebaut hat, bitte
  prüfen.
* Die Schaltknöpfe im Reiter Test senden per Formular; Neuladen schickt nichts
  erneut. Der Trockenlauf hat keine Nebenwirkung mehr.
* Die englische Oberfläche ist vollständig englisch; am Tag der Zeitumstellung
  zeigt die Tageskurve 25 bzw. 23 Stunden.

**Installation**

* Eine Neuinstallation übernimmt Token und Speicher einer früheren
  Installation nicht mehr (neu: `preinstall.sh`, Reste nach `.alt`). Bisher
  konnte ein Takt während der Installation einen alten Sollwert an den
  Speicher schicken.
* Während eines Updates pausiert der Takt; der Endpunkt nimmt Sollwerte aus
  Loxone trotzdem an.
* Eine abgeschnittene Konfiguration meldet beim Update eine Warnung und bleibt
  als `.kaputt` liegen.

## Neu in 1.1.16

**Ein nachgeholter Sollwert geht nicht mehr hinaus, wenn er zu alt ist oder Loxone inzwischen
etwas Neueres geschickt hat.** Scheitert ein Sollwert, weil der Speicher gerade schweigt, holt
der Minutentakt ihn bis fünf Minuten lang nach. Das Alter wurde bisher einmal vor dem Nachholen
geprüft; die Übertragung versucht es danach aber bis zu viermal über zwölf Sekunden. Jetzt wird
unmittelbar vor **jedem** Senden gefragt, ob der Wert noch gilt: nicht älter als fünf Minuten, und
kein neuerer Sollwert aus Loxone unterwegs oder angenommen. Vorher in WSL gegen eine
Speicher-Attrappe gemessen: ein Nachholen von +800 W lief, Loxone schickte −300 W, der Speicher nahm
−300 W an — und zwei Sekunden später vom Nachholen wieder +800 W. Das Protokoll sagt jetzt
„Nachholen abgebrochen … Der Wert ging nicht mehr an den Speicher.“

**Kein Nachhol-Versprechen mehr, wenn der Minutentakt steht.** Nur der Minutentakt holt nach. Lief
er nicht (Herzschlag älter als drei Minuten), merkte sich der Endpunkt einen gescheiterten Sollwert
trotzdem vor und schrieb „wird im nächsten Durchgang nachgeholt“. Jetzt heißt es „wird NICHT
nachgeholt: der Minutentakt läuft nicht (zuletzt …)“, und es bleibt nichts liegen. Läuft der Takt
nach langer Pause wieder an, verwirft er ältere Merker wie bisher.

**MQTT: was das Plugin über sich selbst sagt, geht nicht mehr zurückbehalten hinaus.** `ok`
(„der Speicher hat geantwortet“), `energie_ok`, `rang_ok` und `rang_errc` sind Aussagen des
Plugins über die eigene Abfrage; stirbt der Minutentakt, stünde sonst „in Ordnung“ für immer im
Broker. Ebenso nicht mehr zurückbehalten: die Tages- und Monatszähler (`energie_chgd`,
`energie_disd`, `energie_chgm`, `energie_dism`) und `rang_n` — sie werden allein durch die Uhr
falsch. Zurückbehalten bleiben `soc`, `fw`, `soll`, `energie_chgt`, `energie_dist`,
`energie_cyc`, `energie_eff`. Wer die Themen in Loxone benutzt, muss nichts ändern; nach einem
Neustart von Broker oder Gateway fehlen die flüchtigen Werte bis zum nächsten Takt (Status jede
Minute, Zähler und Ränge bei Änderung, spätestens nach 30 Minuten).

Alte zurückbehaltene Werte werden abgeräumt: der Minutentakt fragt den Broker (Anmeldung mit
Brokeruser/Brokerpass aus der `general.json`, das Kennwort steht nur im Anmeldepaket), ob unter
diesen Themen noch etwas steht; wenn ja, geht die leere Nutzlast unmittelbar vor dem gültigen Wert
hinaus, und gefragt wird wieder, bis der Broker „leer“ meldet. Erst dann liegt der Merker
`data/plugins/<ordner>.verlauf/retain_altlast_bestaetigt`. **Grenze:** lässt sich der Broker nicht
befragen (falsche Zugangsdaten, anderer Rechner, Filter abgelehnt), gibt es keinen Merker; dann
geht die leere Nutzlast in **jedem** Lauf vor diesen Themen hinaus, und der Takt versucht die
Rückfrage jede Minute (höchstens wenige Sekunden). Der Endpunkt `?status` fragt den Broker nie.

**Die Deinstallation leert die zurückbehaltenen Themen** (auch die eines längst ausgetragenen
zweiten bis neunten Speichers), höchstens drei Runden, jede vom Broker nachgelesen. Lässt sich
der Broker nicht befragen, sagt das Protokoll „nicht nachgelesen“; was dann stehen bleibt, löscht
`mosquitto_pub -r -n -t <thema>`. Geleert wird nur unter dem eingestellten Präfix.

**Ein ausgepacktes Archiv fasst die Anlage nicht mehr an.** Die LoxBerry-Wurzel wird nur noch
anerkannt, wenn darunter `config/system/general.json` liegt; die Pfade der Anlage gelten nur, wenn
die Bibliothek dort installiert liegt oder `LBHOMEDIR` **und** `LBPPLUGINDIR` gesetzt sind. Vorher
gemessen: `cron.php` aus einem ausgepackten Archiv holte mit bloßem `LBHOMEDIR` (wie es am Gerät in
`/etc/environment` steht) den offenen Sollwert der Anlage nach und schickte ihn an den Speicher,
und der Endpunkt des Archivs schaltete mit dem Token der Anlage. Jetzt bricht `cron.php` dort mit
Meldung ab, und ohne Wurzel liegt der Ersatz-Zwischenspeicher unter `<tmp>/marstekvenus-archiv`
statt im Zwischenspeicher der Anlage. Sprachdateien, Bibliothekssuche (Oberfläche, Healthcheck,
Minutentakt) und die Fassungsangabe greifen ohne Wurzel nicht mehr auf Pfade ab `/` oder auf
`/home/loxberry/loxberry` zu. `preupgrade.sh`, `postinstall.sh`, `postupgrade.sh` und `uninstall`
suchen die Wurzel nach derselben Regel und warnen ohne sie, statt ab `/` zu arbeiten — vorher
löschte `uninstall` in einem fremden Baum dessen Zweitschrift und Verlauf.

**Die Deinstallation beendet nur noch den eigenen Minutentakt**, argumentweise erkannt (`php` und
genau `bin/plugins/<ordner>/cron.php`, kein weiteres Argument, Besitzer `loxberry`), und prüft vor
dem harten Signal noch einmal. Vorher beendete sie auch `tail -f …/cron.php`, einen Einmallauf mit
`--einmal` und — mit `kill -9` — einen Prozess, der die Nummer inzwischen gewechselt hatte.

**Kleineres.** `postinstall.sh` spielt die Zweitschrift nur zurück, wenn sie Inhalt trägt (lesbares
JSON mit Aktionstoken), und nur über eine Konfiguration ohne Inhalt; eine abgeschnittene
`marstek.json` liegt danach als `.kaputt` daneben. Vorher wurde `{}` kopiert und als
„wiederhergestellt“ gemeldet, und eine abgeschnittene Datei blieb stehen. Die Zahlen der
Antwortzeile an Loxone (`?status`, `?energy`, `?ranks`, `?summe`) entstehen mit `%F`, unabhängig
von der Locale (unter `de_DE.UTF-8` gemessen stand dort `SOC=73,5`).

Alles in WSL gemessen (`Pruefung-MarstekVenus-1.1.16/`: 78 Fälle, vorher 55 rot, nachher 0; jede
Korrektur einzeln zurückgebaut), nicht am Gerät.

## Neu in 1.1.15

**Nach einem Update fordert die Installation nicht mehr dazu auf, die Oberfläche zu
öffnen und zu konfigurieren, wenn die Einstellungen übernommen sind.** Bis 1.1.14
stand dieser Rat am Ende jeder Installation. Jetzt meldet `postinstall.sh`
„Einstellungen übernommen", sobald nach dem Zurückspielen mindestens ein Speicher
mit Adresse eingetragen ist. Fehlt die Zweitschrift, holt erst `postupgrade.sh` die
Einstellungen aus der Update-Sicherung zurück und meldet dort, ob es gelang; scheitert
es, erscheint der Rat als Warnung.

**Die Update-Sicherung bleibt liegen, wenn das Zurückholen scheitert.** `postupgrade.sh`
räumte sie bisher ohne Bedingung ab; nach einem gescheiterten Zurückkopieren gab es dann
weder Konfiguration noch Sicherung. Jetzt wird sie nur gelöscht, wenn die Konfiguration
danach einen Speicher oder ein Aktionstoken trägt; sonst nennt eine Warnung ihren Pfad.
In WSL nachgestellt (`Pruefung-MarstekVenus-1.1.15/`), nicht am Gerät.

## Neu in 1.1.14

**Eine abgeschnittene Konfigurationsdatei kostete das Aktionstoken — und damit
jede Loxone-Adresse.** Die Selbstheilung entschied nach der *Form* der Datei
(„ist sie leer oder `{}`?"), nicht nach ihrem *Inhalt*. Eine halb geschriebene
`marstek.json` — nach einem Stromausfall, bei voller Speicherkarte oder nach
einer Handbearbeitung — ist aber weder leer noch `{}`: sie ging an der Heilung
vorbei, `json_decode()` gab `null`, die Oberfläche würfelte ein **neues**
Aktionstoken und legte es über die Zweitschrift. Danach beantwortet der
Endpunkt jeden Sollwert aus Loxone mit HTTP 403 — und ein virtueller Ausgang
wertet die Antwort nicht aus: der Speicher steht still, und in der
Visualisierung sieht alles normal aus.

Gemessen am 18.09.2026 in einer LoxBerry-Nachbildung, zwölf Lagen, unter
PHP 8.3.6 und PHP 7.4.33 mit gleichem Ergebnis. Vorher 16 Abweichungen von der
Erwartung, nachher keine.

Was sich geändert hat:

* **„Inhalt" heißt jetzt: lesbares JSON-Objekt *und* vorhandenes
  Aktionstoken.** Geheilt wird nur aus einer Zweitschrift, die selbst Inhalt
  trägt. Der verdrängte Stand wird nicht weggeworfen, sondern liegt als
  `marstek.json.kaputt` daneben (Rechte 0600 — es kann das alte Token darin
  stehen).
* **Die Zweitschrift wird nicht mehr blind nachgezogen.** Ein Stand, der das
  Aktionstoken nicht trägt, ersetzt sie nicht; gespeichert wird trotzdem, nur
  der Rückweg bleibt stehen, und das Protokoll sagt es.
* **Der Minutentakt schrieb mit.** `bin/cron.php` vervollständigt die
  Konfiguration als Erstes und las die Datei dabei an der Heilung vorbei — bei
  `marstek.json` = `{}` schrieb er die blanken Vorgaben samt leerem
  Aktionstoken und zog die Zweitschrift nach, jede Minute, auf jeder
  bestehenden Anlage. Das Vervollständigen tritt jetzt zurück, solange eine
  Zweitschrift mit Inhalt danebenliegt.
* **Ein neues Aktionstoken entsteht nur, wenn keine Zweitschrift mit Token
  danebenliegt.** Ein frisch gewürfeltes Token ist ein gültiger Wert und käme
  sonst durch jede Wache hindurch — gemessen an einer schreibgeschützten
  Konfiguration, die sich nicht heilen ließ. Der Knopf *Neues Aktionstoken
  erzeugen* ist davon nicht betroffen: er ist eine ausdrückliche Entscheidung
  des Bedieners.
* **`postupgrade.sh` fragt dieselbe Frage.** Der Rückholentscheid nach einem
  Update prüfte ebenfalls nur die Form; er fragt jetzt, ob sich in der Datei
  ein Aktionstoken *lesen* lässt.
* **Der Reiter *Test* verschweigt den Schaden nicht mehr.** Bis 1.1.13 heilte
  der Seitenaufbau die Datei, und die Selbstprüfung las danach eine heile
  Datei und meldete „in Ordnung". Der zuerst gesehene Zustand überlebt jetzt
  die Heilung.

Der Zustandsbericht der Konfigurationsdatei und die Heilung entscheiden nicht
mehr getrennt: beide fragen dieselben zwei Funktionen.

**Für bestehende Anlagen ändert sich nichts an den Adressen, Einstellungen
oder Themen.** Wer eine `marstek.json.kaputt` neben seiner Konfiguration
findet, hatte einen solchen Vorfall; im Protokoll steht die Zeile dazu.

## Neu in 1.1.12

**Was schiefging, steht jetzt auf der Speicherkarte.** Das Protokoll unter
`log/plugins/marstekvenus/` liegt auf einer RAM-Platte, und LoxBerrys eigene
Protokollpflege räumt dort auf — am 06.09.2026 um 06:13:06 und am 07.09.2026
um 07:13 gemessen, beide Male war `marstek.log` danach fort. `preupgrade.sh`
und `postupgrade.sh` sichern es zwar über ein Update hinweg; gegen die
Protokollpflege und gegen einen Neustart hilft das nicht. Genau die Zeilen,
die einen Vorfall vom Vorabend erklären, fehlten am nächsten Morgen.

Deshalb gibt es jetzt eine zweite, kurze Liste in
`data/plugins/marstekvenus.verlauf/ereignisse.log` — auf der Karte, **neben**
dem Ordner, den der Installer bei jedem Update abräumt, an derselben Stelle
wie Herzschlag und SOC-Verlauf. Sie steht im Reiter *Logdateien* ganz oben.

**Was hineinkommt, ist absichtlich wenig:** ein Sollwert, der nicht ankam; ein
nachgeholter, der angenommen wurde; ein verworfener; eine aus der Zweitschrift
wiederhergestellte Konfiguration. Sonst nichts. Es ist kein zweites Protokoll
— der laufende Betrieb steht weiter in `marstek.log`. Zustandswechsel, Abrufe
und Messwerte gehören nicht hinein: jede Zeile hier ist ein Schreibvorgang auf
die Speicherkarte.

Die Liste wird bei 128 KB auf die letzten 400 Zeilen gekappt — bei der
gemessenen Häufigkeit (im schlechtesten Fall elf gescheiterte Sollwerte in
zweieinhalb Stunden) reicht das für mehrere Tage. Der Knopf *Protokoll leeren*
fasst sie nicht an.

Der Rechenkern-Selbsttest zählt 358 statt 355 Fälle. Er schreibt dabei
**nicht** in die Liste: er läuft auch auf dem Gerät, und die dauerhafte
Aufzeichnung mit Prüfzeilen zu füllen wäre genau der Fehler, den sie
verhindern soll. Das Schreiben und das Kappen misst der Prüfstand.

## Neu in 1.1.11

**Der Healthcheck meldete ein gesundes Gerät als stumm.** Seit 1.1.9 urteilt
er nach dem Alter der letzten echten Messung — richtig, aber mit der falschen
Schranke: er nahm die des Minutentakts (180 s). Das sind zwei verschiedene
Fragen an derselben Zahl. „Läuft der Minutentakt?" ist nach drei ausgelassenen
Minuten mit Ja oder Nein zu beantworten. „Hat das Gerät geantwortet?" nicht:
der Venus E schweigt bis zu 60 Sekunden am Stück, und ein Durchgang kommt jede
Minute — drei unglücklich fallende Durchgänge reichen. Am 08.09.2026
beobachtet: „Kein Speicher antwortet (seit 228 s)", während das Gerät
unmittelbar danach 6 von 6 Abfragen in 100 ms beantwortete.

Die Schranke für die Erreichbarkeit steht jetzt eigenständig auf **300
Sekunden**. Das kostet keine Empfindlichkeit: über eine halbe Stunde im
Zehnsekundentakt gemessen lag das Alter der letzten Messung im Mittel bei
16 s, zu 90 % unter 30 s und im Höchstfall bei 117 s. Ein wirklich stummes
Gerät fällt weiterhin nach fünf Minuten auf.

**Drei Konstanten standen in der falschen Klammer.** `MARSTEK_EFF_ZYKLEN` und
`MARSTEK_SET_NACHHOLEN_S` lagen seit 1.1.9 innerhalb der Wache von
`MARSTEK_TAKT_SCHRANKE`; wer die Taktschranke von außen definierte, bekam die
anderen beiden gar nicht. Getroffen hat es niemanden — das tut sonst niemand —,
aber die Wache war damit wirkungslos. Jede Konstante trägt jetzt ihre eigene,
und der Selbsttest prüft alle vier.

Der Rechenkern-Selbsttest zählt 355 statt 350 Fälle.

## Neu in 1.1.10

**Auf einer Installation meldete das Plugin keine Fassungsnummer.**
`marstek_fassung()` suchte sie in Dateien — und die `plugin.cfg` gibt es dort
nicht: `plugininstall.pl` liest sie aus dem Auspackordner und löscht sie
danach. Im Arbeitsordner fiel das nie auf, weil dort der Archivfall der
Kandidatenliste immer trifft.

Gefragt wird jetzt zuerst LoxBerry selbst — `LBSystem::pluginversion()` liest
die Plugin-Datenbank. Die Dateikandidaten bleiben darunter stehen; sie tragen
den Auspackordner und werden für den Prüfstand gebraucht.

## Neu in 1.1.9

Beides folgt aus derselben Messung an der Anlage: **der Venus E antwortet in
unregelmäßigen Abständen 20 bis 45 Sekunden lang niemandem** — nicht dem
Plugin, nicht einer fremden Abfrage. Gemessen am 05./06.09.2026: 6,6 % der
Zeit über zehn Nachtstunden (7 318 Abfragen), 17,5 % in einer Stichprobe am
Mittag (280 Abfragen). Es liegt nicht am Plugin; Modbus, der Sollwert und der
Doppelaufruf aus dem Minutentakt sind einzeln gemessen und einzeln ausgeschlossen.

**Ein verlorener Sollwert wird jetzt nachgeholt.** Von 23 Sollwerten
scheiterten 11, weil sie in so ein Fenster fielen. Bis 1.1.8 war ein solcher
Wert verloren: Loxone erfuhr es (`OK=0`), musste ihn aber selbst noch einmal
senden. Jetzt merkt sich das Plugin den Wert und schickt ihn im nächsten
Durchgang erneut, bis zu fünf Minuten lang.

**Ausdrücklich nicht nachgeholt wird** ein Wert, den die Steuerungs-Einstellung
oder eine Schutzschwelle abgelehnt hat — ihn eine Minute später doch zu
schicken hieße, den Schutz zu umgehen. Ebenso wird der offene Wert verworfen,
sobald der Anwender die Betriebsart wechselt: sonst schöbe der nächste
Durchgang den alten Wunsch hinterher und stellte das Gerät zurück, das gerade
umgestellt wurde. Der Zeitstempel altert dabei mit — ein Wunsch aus einer
vergangenen Lage kann nicht beliebig lange nachwirken.

**Der Healthcheck schlägt keinen falschen Alarm mehr.** Bis 1.1.8 sah er nur
auf den *letzten* Abruf. Fiel der in ein Schweigefenster, stand dort
„Kein Speicher antwortet. Lokale API aktiviert? Gerät im Standby?" — obwohl
das Gerät Sekunden später wieder auf jede Abfrage antwortete (am 06.09.2026
gemessen: ein roter Lauf, unmittelbar danach zehn grüne). Maßgeblich ist jetzt,
wie alt die letzte **echte** Messung ist. Bis drei Minuten bleibt es grün, mit
einem Satz dazu, dass der letzte Abruf ins Leere ging; danach ist es eine
Störung.

Der Selbsttest prüft 350 statt 340 Fälle.

## Neu in 1.1.8

Drei Kleinigkeiten aus der Nachschau zu 1.1.7.

**Die drei Steuerbefehle haben einen Anzeigenamen.** Bis 1.1.7 stand dort
nichts, und Loxone Config zeigte ersatzweise die Bezeichnung — lesbar, aber
ohne Hinweis auf das Gerät: „Handbetrieb: Modus Auto" stand in der
Bausteinsuche, ohne dass jemand sah, dass der Speicher gemeint ist. Jetzt
heißt die Kachel „Marstek Venus E Keller: Handbetrieb Auto". Die
**Bezeichnungen und die Adressen sind unverändert** — ein geänderter Titel
legte beim erneuten Import neue Ausgänge neben die alten.

**`marstek/zaehler` und `marstek/takt_zaehler` sind auseinandergehalten.**
Beide sahen wie das Lebenszeichen aus und unterschieden sich um eins: der
Statusblock geht hinaus, bevor der Herzschlag am Ende des Durchgangs
hochzählt (im Broker gemessen: `zaehler 202`, `takt_zaehler 203`, in derselben
Sekunde). Die Namenstabelle sagt das jetzt, und sie nennt `takt_zaehler` als
den maßgeblichen.

**Ein Wort in den Eingangsvorlagen:** „ueberschreibt“ heißt jetzt
„überschreibt“. Es steht im Anzeigenamen, den Loxone Config für die Vorlage
zeigt, und war der Umschrift-Prüfung entgangen, weil der Text über drei
Zeilen zusammengesetzt ist — das Muster sieht nur das erste Stück. Gefunden
hat es `vorlagen_pruefen.py`, das die fertige Vorlage misst statt des
Quelltextes.

**Die Aussage über das Protokoll ist vollständig.** Sie stimmte — das
Protokoll übersteht ein Update —, verschwieg aber, dass `log/plugins/` auf
einer RAM-Platte liegt und LoxBerrys Protokollpflege dort regelmäßig aufräumt.
Am 06.09.2026 gemessen, drei Stunden nach einem geglückten Update.

## Neu in 1.1.7

Die erste Fassung dieser Linie, die **am Gerät** geprüft wurde. Fünf Befunde,
alle aus der Messung an der laufenden Anlage vom 05.09.2026.

**1. Das Plugin sendet jetzt Zustände mit Retain.** Bis 1.1.6 ging alles ohne;
am laufenden Broker gemessen lag unter `marstek/#` **nichts** gespeichert,
obwohl gesendet wurde. Nach einem Neustart des Miniservers oder des Gateways
stand damit kein einziger Wert an. Zusammen mit der Änderungssperre aus 1.1.5
war das eine echte Lücke: was sich selten ändert, geht selten hinaus — im
Mitschnitt über 150 s ging `marstek/rang_*` kein einziges Mal hinaus und wäre
nach einem Neustart beliebig lange gar nicht dagewesen.

Der Hausstandard teilt in drei, und das Plugin folgt ihm jetzt je Thema:

| Sorte | Retain | Beispiele |
|---|---|---|
| Zustände | ja | `ok`, `soll`, `fw`, `soc`, die kWh-Zähler, `cyc` |
| Messwerte mit Zeitbezug | nein | `batp`, `temp`, `gridp`, `ms`, die Preise |
| Lebenszeichen | nie | `takt_zaehler`, `takt_ts`, `ts`, `alter`, `fbrest` |

Von 38 Themen sind 22 retained. Welches, steht jetzt in der Namenstabelle im
Reiter MQTT. (Dass der Weg das überhaupt kann, ist gemessen: das
LoxBerry-Gateway kennt neben `publish` auch `retain` auf demselben UDP-Tor.)

**2. Die erzeugten Loxone-Vorlagen tragen lesbare Bezeichnungen.** Bis 1.1.6
hieß ein Eingang in Loxone Config `MARSTEK_RANKS_HBIS` oder
`MARSTEK_STATUS_MS` — 43 Stück, die der Anwender von Hand umbenennen musste.
Jetzt steht dort „Marstek Stunden bis günstigste" und „Marstek Antwortzeit".
Die Zuordnung leistet weiterhin die Befehlserkennung, nicht der Name; an den
ankommenden Werten ändert sich nichts.

**3. Vier Wörter in ASCII-Umschrift standen in Loxone Config auf dem
Bildschirm** — „Steuerbefehle **ueber** das Plugin", „Sollwert setzen (W, +
**laedt** / − **entlaedt**)". Sie sind berichtigt, zusammen mit 32 weiteren in
den Feldtexten. Das Hauswerkzeug hat sie nicht gefunden, weil es nur die
Sprachdateien liest; es sieht jetzt auch die Texte, aus denen die Vorlagen
gebaut werden.

**4. `EFF` hieß „Wirkungsgrad gesamt" und war keiner.** Gerechnet wird
abgegeben durch geladen, beides Lebensdauerzähler. Gemessen am 05.09.2026:
35,34 kWh geladen, 7,80 abgegeben, **4 Vollzyklen** — macht 22,1 %, während
eine LiFePO4 bei rund 90 % liegt. Nach vier Zyklen steckt der größte Teil der
geladenen Energie noch im Speicher; der Quotient beantwortete eine andere
Frage. Der Wert wird jetzt erst ab zehn Vollzyklen gemeldet, davor der
Fehlwert −1.

**5. Der Rechenkern-Selbsttest** (`php bin/cron.php --selbsttest`) prüft
340 statt 229 Fälle: die Retain-Einteilung in beide Richtungen, dass jedes
Feld überhaupt eingeteilt ist, und dass keine zwei Felder dieselbe
Bezeichnung tragen.

### Am Gerät bestätigt

Diese Fassung ist die erste, hinter der eine Messung an der laufenden Anlage
steht. Bestätigt wurden dabei: der Rückfall auf die letzten Messwerte aus
1.1.5 (im Protokoll: `OK=0 (keine Antwort) - letzte Messung 05.09. 21:06:08`),
die echten Antwortzeiten (`ms` 64 und 102 statt der Zeitgrenze), der
Doppelt-senden-Filter (Statusblock zweimal, Energieblock einmal, Ränge gar
nicht in 150 s), die Rechte 0600 auf Konfiguration und Zweitschrift, der
Herzschlag (5 Takte in 5 Minuten, kein ausgelassener Durchgang), und die
Deutung der Modbus-Register 33000..33011 und 34002.

## Neu in 1.1.6

**Auf Anlagen, die mit 1.0.4 oder früher begonnen haben, lief der
minütliche Cron seit dem Update auf 1.0.5 nicht mehr.** Bis 1.0.4 lag
`cron/cron.01min` als Verzeichnis im Archiv, und LoxBerry legte es als
Verzeichnis `system/cron/cron.01min/marstekvenus/` an. Seit 1.0.5 ist es eine
Datei — aber der LoxBerry-Installer räumt beim Update nur die Datei ab, nie ein
Verzeichnis, und kopiert die neue Cron-Datei *hinein*. LoxBerry ruft jeden
Eintrag im Cron-Ordner direkt auf; ein Verzeichnis scheitert still. Gemessen
am 05.09.2026: kein `cron.err`, kein `herzschlag.json`, kein SOC-Verlauf, keine
kWh-Zähler, kein Auto-Fallback — seit dem 23.07.2026, bei jeder Fassung
dazwischen. `preupgrade.sh` räumt das Verzeichnis seit 1.1.6 vor dem Kopieren weg
(`<OK>`-Zeile im Installationsprotokoll), und `postinstall.sh` misst nach der
Installation nach, ob an dieser Stelle eine Datei liegt, und warnt sonst mit
`<WARNING>` und dem Handgriff für root. Wer nach dem Update in
`log/plugins/marstekvenus/` ein leeres `cron.err` und ein frisches
`herzschlag.json` sieht, hat den Beleg.

## Neu in 1.1.5

Diese Fassung behebt einunddreißig Befunde aus einer erneuten Durchsicht der
veröffentlichten 1.1.4. Vier davon wirkten im laufenden Betrieb.

**1. Ein verlorenes UDP-Paket setzte die Temperatur auf 0 — und die
Schutzschwelle sperrte daraufhin das Laden.** Der Rückfall auf die zuletzt
gemessenen Werte aus 1.1.0 griff nur, wenn *beide* Abfragen scheiterten.
Antwortete nur eine — und UDP verliert Pakete —, galt `OK=1`, und jedes Feld,
das die antwortende Abfrage nicht trägt, ging als 0 in den Zwischenspeicher.
Gemessen, mit einem vollständigen Abruf davor:

```
vorher : OK=1;SOC=73.5;BATP=0;TEMP=24.1;GRIDP=-120;FW=148
nachher: OK=1;SOC=73.5;BATP=-820;TEMP=0.0;GRIDP=-120;FW=148
```

Mit eingeschalteten Schutzschwellen sperrte die 0 anschließend jeden
Ladebefehl (`TEMP_MIN`, Vorgabe `temp_min = 0`) — bei `OK=1`, also in Loxone
unsichtbar. Jetzt gilt je Feld: kein frischer Messwert, alter Wert bleibt
stehen, und die Schutzschwellen urteilen nur über Felder, die in diesem
Durchgang wirklich gemessen wurden.

**2. Der unangemeldete Endpunkt schrieb.** Ein einziges `?status` ohne Token
stellte die Konfiguration samt Aktionstoken aus der Zweitschrift wieder her
(gemessen, mit Gegenprobe ohne Zweitschrift). Der Endpunkt legt jetzt nichts
mehr an; die Selbstheilung gehört hinter die Anmeldung.

**3. Beim Zurückspielen einer Sicherung wurden nur die Schlüssel geprüft, nie
die Werte.** Sechs von sechs vergifteten Werten gingen unverändert in die
Konfiguration. Zwei wirkten: ein Aktionstoken als Liste ließ `?token=Array`
schalten (beide PHP-Fassungen gemessen), und ein Themen-Präfix mit
Zeilenumbruch schleuste eine zweite `publish`-Zeile in jedes Datagramm an das
MQTT-Gateway. Der Weg liegt jetzt in der Bibliothek
(`marstek_sicherung_lesen()`), prüft jeden Wert gegen dieselbe Positivliste
wie das Formular und schreibt bei einem Durchfall **gar nichts**.

**4. `?debug=1` war ohne Token erreichbar** und umging den Zwischenspeicher:
gemessen 30 Sekunden je Aufruf gegen ein stummes Gerät, dreimal
hintereinander, während `?status` warm 0 Sekunden brauchte. Genau mit dieser
Begründung ist `?diag` seit 1.1.0 tokenpflichtig; `?debug` steht jetzt mit in
der Liste, und `?debug=0` schaltet nichts mehr ein.

### Was sich sonst geändert hat

- **Ein Cron-Durchgang dauerte neun Sekunden**, auch wenn das Gerät sofort
  antwortete: die Horchschleife wartete immer die volle Zeitgrenze ab. Damit
  war auch das Feld `MS` keine Antwortzeit, sondern eine Konstante (gemessen
  3030 ms bei 3 s Zeitgrenze an einem Gerät auf `127.0.0.1`).
- **Der Doppelt-senden-Filter der Energiezähler griff nicht**, weil das Feld
  `ALTER` in seine Signatur einging: zehn Themen je Minute statt nur bei
  Änderung (28 → 12 Datagramme statt 28 → 2; per Rückbau geeicht).
- **`bin/cron.php` hatte keinen Rückfall für die installierte Lage.** Blieb
  der Platzhalter unersetzt, fand es die Bibliothek nicht — `bin/healthcheck`
  daneben schon.
- **Die Tagesbilanz wurde bei jedem Durchgang neu geschrieben**, auch ohne
  Änderung, und zwar auch bei jedem `?energy`-Abruf aus Loxone.
- **Der Auto-Fallback meldete jede Minute weiter**, wenn er nicht durchkam.
- **Eine Anlage aus der Ein-Geräte-Zeit konnte ihre eigene Sicherung nicht
  zurückspielen** (`ip`, `port`, `pmax_*` blieben nach der Migration stehen).
- **Ließ sich das Formularmerkmal nicht ablegen**, wies die Oberfläche jedes
  Formular ab, ohne dass irgendwo stand, warum.
- Die Konfigurationsdatei bekommt **0600** wie alle ihre Kopien.
- Die Baustein-Liste: `#27` verlangte drei Eingänge an einem UND (aufgelöst in
  eine Kaskade), und die Soll/Ist-Meldung `#44` bekommt eine Schwelle davor —
  ohne sie meldete sie im Auto-Modus dauerhaft eine Störung, weil
  `MARSTEK_STATUS_SOLL` dann den Fehlwert `-32768` trägt. Zwei
  Vergleicher-Parameter trugen denselben Text, obwohl sie das Gegenteil
  bedeuten.
- Der Reiter „Einbindung in Loxone" hat **sieben feste Schritte**; bis 1.1.4
  begann die Zählung bei „Schritt 2", und die Zahl der Kästen hing an der
  Gerätezahl.
- Der `Comment` der erzeugten Vorlagen wird in Loxone Config zum Kachelnamen
  und ist jetzt kurz (bis 1.1.4 bis zu 112 Zeichen); die Nachkommastellen
  kommen aus dem Zahlenformat des Feldes.
- Der Reiter Test misst **wirklich**, ob Themenliste und Sendecode
  übereinstimmen — bis 1.1.4 verglich die Zeile zwei Rechnungen aus derselben
  Quelle und konnte gar nicht rot werden. Dazu drei neue Zeilen: das
  serverseitige `sm-active`, der eigene Cron-Eintrag und die
  Rückwärtsverweise der Baustein-Liste.
- `php bin/cron.php --selbsttest` prüft den Rechenkern (229 Fälle) und weist
  unbekannte Schalter ab, statt einen vollen Durchgang zu starten.
- `cron.err` wird gekappt, und beide Protokolle werden vom Ende gelesen.

## Neu in 1.1.4

Der Reiter MQTT unterscheidet die beiden Gateway-Fassungen. Ist
`Mqtt.Gatewayversion` in `config/system/general.json` nicht lesbar, stehen
beide Fälle nebeneinander, mit einem eigenen Satz dazu — vorher galt
stillschweigend der Wortlaut für Fassung 1, und der schickt jeden
V2-Anwender zu einem Eingabefeld, das der Kern dort abschaltet.

## Neu in 1.1.0

Diese Fassung behebt zweiundzwanzig Befunde aus einer zeilenweisen Durchsicht
und bringt die Funktionen dazu. Fünf Befunde wirkten im laufenden Betrieb:

**1. Eine Störung zog die Messwerte auf null.** Gemessen an 1.0.16, ein
einziger misslungener Abruf:

```
VORHER : soc 73.5  batp -820  temp 24.1  fw 148
NACHHER: soc 0     batp 0     temp 0     fw 0
```

In Loxone sprang damit der Ladezustand auf 0 % — und zwar in genau der Logik,
die dieses Plugin selbst empfiehlt (Entladesperre unter 12 %, Ladestopp über
97 %). Jetzt bleiben die zuletzt gemessenen Werte stehen, `OK` fällt auf 0,
und das **neue Feld `ALTER`** sagt, wie alt sie sind. Beides zusammen — sonst
wäre ein eingefrorener Wert von einem frischen nicht zu unterscheiden.

**2. Der Ausfall stand in keinem Protokoll.** Die Signaturbildung blendete vor
dem Vergleich *alle Zahlen* aus, und die Statuszeile besteht nur aus Zahlen:
`OK=1 …` und `OK=0 …` ergaben dieselbe Signatur. Nach dem ersten Lauf schrieb
das Plugin nie wieder eine Statuszeile. Zustandsfelder gehen jetzt wörtlich in
die Signatur ein, Messwerte weiterhin nicht.

**3. Eine krumme Zeile verwarf das ganze Formular.** Eine unvollständige IP in
Zeile 2 warf Gerätename, Status-Cache, Auto-Fallback und Markt gleich mit weg.
Jetzt wird die betroffene Zeile übergangen, alles Übrige gespeichert und die
Beanstandung daneben gemeldet.

**4. `?p=abc` schickte einen Sollwert 0 W an das Gerät, `?mode=quatsch` stellte
es auf Auto.** Ein Tippfehler in einer Loxone-Adresse gab damit die Regie an
den Speicher ab. Jetzt wird abgewiesen statt zurechtgebogen: `SET;OK=0;ERR=P`
beziehungsweise `MODE;OK=0;ERR=MODE`, ohne das Gerät anzufassen.

**5. Ohne die PHP-Erweiterung `sockets` antwortete der Endpunkt mit einer
leeren Seite** (HTTP 500, Rückgabewert 255). Der gesamte UDP-Verkehr hing an
`socket_create()`, und deren Fehlen ist kein abfangbarer Fehler, sondern ein
fataler; ein `@` davor hilft dagegen nicht. Der Regelweg — Unicast an das Gerät,
MQTT an das Gateway — läuft jetzt über `stream_socket_*` aus dem PHP-Kern. Nur
der Rundruf braucht die Erweiterung noch; fehlt sie, fallen ausschließlich
Rundruf und Gerätesuche aus, und der Reiter Test sagt das ausdrücklich.

### Neue Funktionen

| Funktion | Was sie bringt |
|---|---|
| **Herzschlag des Minutentakts** (`ZAEHLER`, `takt_zaehler`) | Ein toter Cron war bisher von einem ruhigen Haus nicht zu unterscheiden. Der Zähler läuft 0…999 um; bleibt er stehen, sind alle übrigen Werte eingefroren. `-1`, wenn der Takt nicht läuft. |
| **`bin/healthcheck`** | Roter Punkt am Plugin-Symbol auf der LoxBerry-Startseite — und, ohne eine Zeile Zusatzarbeit, das Ergebnis zusätzlich **retained** unter `<rechnername>/healthcheck/…` im Broker. |
| **Benachrichtigungszentrum** | Meldet beim n-ten Fehlschlag in Folge, frühestens nach fünf Minuten ohne Antwort und nicht in den ersten zehn Minuten nach dem Start des LoxBerry, und gibt beim ersten Erfolg Entwarnung. Ab Werk **aus**. |
| **Soll/Ist-Quittung** (`SOLL`, `SOLLALTER`, `FBREST`) | Beantwortet die wichtigste Betriebsfrage: Nimmt der Speicher den Sollwert an und setzt er ihn um? `FBREST` macht den Auto-Fallback sichtbar, bevor er zuschlägt. |
| **Mehr aus den Spotpreisen** (`MINP`, `MAXP`, `SPREAD`, `NEXTP`, `HBIS`, `HBISMAX`, `ERRC`) | Alles aus derselben Liste, die ohnehin gebaut und bisher weggeworfen wurde. `HBIS` sagt, in wie vielen Stunden es am billigsten ist. `ERRC` sagt, **warum** es keine Ränge gibt — bis 1.0.16 kam stumm `RANK=99`. |
| **Aufschlag in ct/kWh** | Netzentgelte, Abgaben und Anbieteraufschlag. Damit ist `CURP` der Preis, den Sie wirklich zahlen. Auf den Rang wirkt sich ein gleichbleibender Summand nicht aus. |
| **Summe über alle Speicher** (`?summe`) | Ladezustand **nach Kapazität gewichtet** — bei einem Gen 3.0 neben einem Mini ist ein ungewichteter Mittelwert falsch. Fail closed: fehlt bei einem die Kapazität oder antwortet einer nicht, kommt `-1` statt einer Teilsumme. |
| **Tagesbilanz** | Das Gerät setzt seine Tages- und Monatszähler zurück; der Wert vom 31. ist am 1. weg. Das Plugin schreibt die Tagesabschlüsse jetzt selbst fort. Ein Tag ohne Messung bekommt **keine** Nullzeile. |
| **Gerätesuche im Netz** | Rundruf in das eigene Netz, Liste der Antworten mit Adresse, Modell und Firmware, je Zeile ein Knopf „in die Geräteliste übernehmen“. Ersetzt den Gang in die Geräteliste des Routers. |
| **Trockenlauf** (`&dry=1`) | Rechnet einen Sollwert vollständig fertig — Grenzen, Totzone, Vorzeichen, Watchdog, Schutzschwellen — und sendet ihn **nicht**. Derselbe Programmcode wie im Ernstfall, nur ohne die letzte Zeile — und seit dem Durchgang vom 30.09.2026 ohne Nebenwirkung: kein offener Sollwert wird verworfen, keine Protokollzeile geschrieben. |
| **Schutzschwellen** | Temperatur- und SOC-Grenzen, die einen Sollwert abweisen. Bewertet wird **nur, was gemessen vorliegt**; ein fehlender oder über 15 Minuten alter Wert erzeugt weder Sperre noch Freigabe. Ab Werk aus. |
| **Hauptschalter „Steuerung aktiv“** | Den Speicher vorübergehend in Ruhe lassen, ohne alle Loxone-Adressen anzufassen. |
| **Sollwert auf alle Speicher verteilen** (`&dev=alle`) | Im Verhältnis der Leistungsgrenzen. Ab Werk aus. |
| **Verlauf: Tagesauswahl, zweite Kurve, CSV** | Die Messpunkte lagen schon acht Tage da und waren nach Mitternacht unerreichbar. Die Batterieleistung stand seit jeher in der dritten Spalte und wurde vom Bild ignoriert. |
| **Konfiguration sichern und zurückspielen** | Zwei Knöpfe im Reiter Einstellungen. Die Datei trägt das Aktionstoken — ohne es wäre sie nach dem Zurückspielen wertlos. |
| **Alle Vorlagen als Archiv** | Bei vier Speichern sonst dreizehn Klicks. |
| **Selbstprüfung im Reiter Test** | Achtzehn Zeilen, die **ohne Loxone** beantworten, ob die Einrichtung trägt — bis hin zu einem echten Aufruf des eigenen Endpunkts über 127.0.0.1. |

### Was sich für bestehende Anlagen ändert

* **Die Statuszeile ist länger geworden.** Angehängt sind `ALTER`, `ZAEHLER`,
  `SOLL`, `SOLLALTER`, `FBREST`. Vorhandene virtuelle Eingänge suchen weiter
  ihre eigenen Felder und laufen unverändert.
* **Die empfohlene Befehlserkennung trägt jetzt ein Semikolon**
  (`\i;SOC=\i\v` statt `\iSOC=\i\v`). Bestehende Eingänge müssen **nicht**
  geändert werden — ohne das Trennzeichen hängt es aber allein an der
  Reihenfolge der Zeile, dass der richtige Wert ankommt, und das ist eine
  Zusicherung, die beim nächsten neuen Feld still fällt.
* **`?diag` ist tokenpflichtig geworden.** Ein Durchgang dauert bei einem
  stummen Gerät gemessene 24 Sekunden und schickt Rundrufe ins Netz.
* **`MS` heißt jetzt richtig „Antwortzeit“** und hat den Bereich 0…10000
  statt 0…10. Wer die Vorlage neu einliest, bekommt den brauchbaren Eingang.
* **Verlauf, Tagesbilanz und Herzschlag liegen jetzt NEBEN dem Plugin-Ordner**
  (`data/plugins/<ordner>.verlauf`). Der Installer räumt
  `data/plugins/<ordner>/` bei **jedem** Update vollständig ab — dort hätte die
  neue Tagesbilanz keine Woche überlebt. Vorhandene Verlaufsdateien werden beim
  ersten Start einmalig hinübergezogen.

## Funktionen

- Status, Passiv-Sollwert (+ = laden, − = entladen) und Modus-Rückgabe über die
  lokale UDP-JSON-API (Port 30000), mit Cache zum Schutz der Geräte
- **Mehrgeräte-Betrieb**: bis zu 4 Speicher, Auswahl per `&dev=N` (Standard 1),
  je Gerät eigene Leistungsgrenzen und Kapazität (wichtig beim Venus E Mini)
- **SOC-Tagesverlauf** als Grafik in der Plugin-Oberfläche, mit Tagesauswahl,
  Batterieleistung als zweiter Kurve und CSV-Ausfuhr
- **Firmware-, Antwortzeit- und Altersanzeige** im Status
- **Auto-Fallback**: kommt X Minuten kein Sollwert mehr, wechselt das Gerät
  selbsttätig in den Auto-Modus (0 = aus); `FBREST` zählt sichtbar herunter
- **Modbus TCP (optional, nur lesend)**: Venus E Gen 3.0 ab Firmware 144 direkt
  über das LAN-Kabel (Port 502, kein RS485-Adapter) — liefert die kWh-Zähler des
  Geräts, Zyklenzähler und Wirkungsgrad (`?energy`). Die Steuerung bleibt
  bewusst auf der UDP-API, weil nur deren Passiv-Modus einen Watchdog hat
- Spot-Stunden-Ranking der nächsten 24 h (aWATTar DE/AT, USt-Faktor und
  Aufschlag einstellbar)
- MQTT über das LoxBerry MQTT Gateway — Status, Energiezähler (`energie_*`),
  Spotpreis-Ränge (`rang_*`), der Takt und das Lebenszeichen (`status/*`), mit
  eigenen MQTT-Vorlagen und Hakenliste für Gateway Fassung 2 (Weg des Musterprojekts seit 1.1.25)
- **Befehle über MQTT** (Befehlsbrücke, seit 1.1.25): Sollwert (seit 1.1.26) und
  Tasten Auto/AI unter `marstek/befehl/…` mit Quittung; Haken „Befehle über MQTT
  annehmen“, ab Werk aus; der HTTP-Weg mit Aktionstoken bleibt für bestehende Anlagen
- Anschluss an den LoxBerry-Healthcheck und an das Benachrichtigungszentrum
- Die **Konfiguration** übersteht Plugin-Updates (Zweitschrift außerhalb des
  Plugin-Ordners; `preinstall.sh` spielt sie bei einer Aktualisierung schon vor
  der Cron-Kopie aus der Update-Sicherung zurück, und der Minutentakt pausiert,
  bis `postinstall.sh` durch ist). Eine **Neuinstallation** beginnt leer:
  Zweitschrift, Verlauf und Update-Sicherung einer früheren Installation legt
  `preinstall.sh` nach `<name>.alt` und meldet das einmal; die Deinstallation
  räumt sie ab.
- Das **Protokoll** übersteht ein Update — `preupgrade.sh` sichert es,
  `postupgrade.sh` setzt die gesicherten Zeilen vor die Zeilen aus dem Update,
  statt sie zu ersetzen —, eine Neuinstallation aber nicht.
  **Dauerhaft ist es trotzdem nicht:** `log/plugins/` liegt auf einer
  RAM-Platte (auf dem Prüfgerät `/dev/zram0`), und LoxBerrys eigene
  Protokollpflege räumt dort auf. Am 06.09.2026 gemessen: drei Stunden nach
  einem geglückten Update war `marstek.log` fort, im Systemprotokoll steht
  dazu `Loxberry Log Maintenance cleaned up logfile 06.09.2026 06:13:06`. Wer
  einen Verlauf über Tage braucht, nimmt die Tagesbilanz unter
  `data/plugins/<ordner>.verlauf/` — die liegt auf der Speicherkarte

## Voraussetzungen

- Lokale API an jedem Gerät einmalig aktivieren (Marstek-App bzw.
  https://rweijnen.github.io/marstek-venus-monitor/ per Bluetooth), UDP-Port 30000.
- Aktuelle Geräte-Firmware (die lokale API reift mit den Updates).
- **Firmware-Eigenheit**: Manche Firmwaren (z. B. Venus E 3.0 mit FW 148)
  antworten nur auf **Rundruf**-Pakete statt auf Unicast — das Plugin erkennt
  und nutzt das automatisch. Der Rundruf ist die einzige Stelle, die die
  PHP-Erweiterung `sockets` braucht; sie steht in `dpkg/apt` und wird bei der
  Installation nachgezogen. Jeder Abruf versucht zuerst Unicast; der Rundruf
  ist nur Rückfall, und eine Antwort zählt nur von der eingetragenen Adresse.
  **Bei mehreren eingetragenen Speichern gehen Schaltbefehle nie per Rundruf** —
  ein Speicher, der nur auf Rundruf antwortet, lässt sich dann nicht schalten
  (bis 1.1.17 ging ein Sollwert in jedem Schweigefenster an alle Speicher im
  Netz).

## Endpunkte (für Loxone)

| Aufruf | Zweck |
|---|---|
| `?status[&dev=N]` | `MARSTEK;OK=..;SOC=..;BATP=..;TEMP=..;GRIDP=..;FW=..;MS=..;ALTER=..;ZAEHLER=..;SOLL=..;SOLLALTER=..;FBREST=..` |
| `?ranks` | `RANKS;OK=..;N=..;RANK=..;RANKD=..;CURP=..;NEG=..;MINP=..;MAXP=..;SPREAD=..;NEXTP=..;HBIS=..;HBISMAX=..;ERRC=..` |
| `?energy[&dev=N]` | `ENERGY;OK=..;CHGT=..;DIST=..;CHGD=..;DISD=..;CHGM=..;DISM=..;CYC=..;EFF=..;ALTER=..` (Modbus TCP, je Gerät zu aktivieren) |
| `?summe` | `SUMME;OK=..;N=..;NOK=..;SOC=..;KAPAZ=..;RESTKWH=..;BATP=..;ALTER=..` |
| `?p=WATT&t=SEK&token=T[&dev=N\|&dev=alle][&von=K][&dry=1]` | Passiv-Sollwert (+ = laden, − = entladen, 0 = Leerlauf; t = Watchdog). `t` gilt von 30 bis 3600 s, `p` bis zur Leistungsgrenze des Speichers; darüber wird begrenzt, und die Antwort trägt `BEGRENZT=1`. Befehlsbremse je Speicher (siehe unten) |
| `?mode=auto\|ai&token=T[&dev=N][&von=K][&dry=1]` | Regie an den Speicher zurückgeben; ebenfalls gebremst |
| `?selftest=1&token=T` | prüft nur das Token, ohne den Speicher anzufassen |
| `?diag=1&token=T` | Diagnose: Unicast, Rundruf, Modbus einzeln |
| `?debug=1&token=T` | Rohdaten. Tokenpflichtig seit 1.1.5: der Schalter umgeht den Zwischenspeicher, gemessen 30 s je Aufruf gegen ein stummes Gerät |

**`OK` am Endpunkt** ist `0`, sobald `ALTER` größer ist als das Dreifache des
Abfragetakts (Status und Summe 180 s, Energie 900 s); `ALTER` steht daneben.
**Ohne eingetragenen Speicher oder ohne je eine Messung** antworten `?status`
und `?summe` mit HTTP 503 und dem Grund in der Zeile (`GRUND=KEIN_SPEICHER`,
`GRUND=NIE_GEMESSEN`). Läuft der Minutentakt, beantwortet `?status` aus dessen
Zwischenspeicher, ohne den Speicher selbst zu fragen.

**Befehlsbremse** (je Speicher, für `?p=` und `?mode=`, nicht für `&dry=1`):
derselbe Befehl – ein Sollwert, der sich nur um 1 W unterscheidet, und
dasselbe `t` gelten als derselbe, das ist der Dither der Baustein-Liste
(Seite „Marstek Venus E Steuerung“, Nr. 33/34) – geht innerhalb von 60 s nicht erneut hinaus; die Antwort ist
HTTP 200 mit `UNVERAENDERT=1`. Spätestens nach 58 s (bei kleinem `t` nach der
Hälfte von `t`, abzüglich 2 s) geht er wieder hinaus und erneuert den
Watchdog. Mit der Einstellung „Mindestabstand 10 s für einen anderen
Sollwert“ (Reiter Einstellungen, **ab Werk aus**) bekommt ein anderer Befehl
innerhalb von 10 s HTTP 429 mit `ERR=BREMSE;WARTEN_S=n`. Lässt sich der Merker unter `/tmp/marstekvenus` nicht
öffnen, antwortet der Endpunkt mit HTTP 503 (`ERR=BREMSE_MERKER`).
Bei `&dev=alle` gilt die Bremse je Speicher (`UNVERAENDERT<N>=1`,
`WARTEN_S<N>=n`). Die Knöpfe im Reiter Test gehen an der Bremse vorbei.

**Schreiber-Wache** (Reiter Einstellungen, Abschnitt „Schreiber-Wache“): den
Speicher soll nur einer führen – im Haus Loxone. `?p=` und `?mode=` tragen
optional `&von=<kennung>` (1–32 Zeichen `A–Z a–z 0–9 _ -`; die Loxone-Vorlage
setzt `von=loxone`, eine ungültige Kennung bekommt HTTP 400 `ERR=VON`).
Gemerkt wird je Speicher das Paar Kennung@Absenderadresse; ein Aufruf ohne
`&von=` erscheint als „ohne Kennung“ – so erscheint jede Vorlage, die nicht
neu eingelesen wurde, und das ist kein Fehler.
- **Melden (ab Werk an):** Kommen innerhalb des Zeitfensters (ab Werk 15 min,
  einstellbar 1–120) Befehle von mehr als einem Schreiber, steht das im
  Protokoll (eine Zeile, wenn die Runde der Schreiber neu ist, sonst
  höchstens eine je Fenster), in der Antwort (`;SCHREIBER=n`) und im Reiter
  Test (Schreiber der letzten 24 h mit erstem und letztem Aufruf und Anzahl).
  Eine neue Runde geht zusätzlich in die Ereignisliste. Eine LoxBerry-Meldung
  kommt nur mit „Neue Schreiber zusätzlich an das Benachrichtigungszentrum
  melden“ (ab Werk aus) und nur, wenn ein Schreiber dabei ist, der noch nicht
  genannt wurde. **Abgewiesen wird dadurch nichts.**
- **Sperren (ab Werk aus):** Mit „Fremde Schreiber abweisen“ bekommt ein
  Sollwert eines Schreibers, der nicht in „Erlaubte Schreiber“ steht
  (Kennung, Adresse oder `kennung@adresse`, durch Komma getrennt), HTTP 409
  `GRUND=FREMDSCHREIBER`, und es wird nichts gesendet. Eine Rückgabe
  (`?mode=auto|ai`) wird nie abgewiesen. Sperren ohne einen erlaubten
  Schreiber weist das Formular (und das Zurückspielen) ab.
- Der Merker liegt unter `/tmp/marstekvenus/schreiber_dev<N>.json`. Lässt er
  sich nicht nutzen, geht der Sollwert trotzdem hinaus (Antwort
  `;WACHE=MERKER`, eine Protokollzeile) – die Wache beobachtet nur und darf
  den Hausregler nie aufhalten. `&dry=1` geht an der Wache vorbei.
- Neues MQTT-Thema gibt es dafür keines.

Alle Ausgaben sind abwärtskompatibel zu Ein-Geräte-Installationen — ohne
`&dev=` wird immer Gerät 1 angesprochen. Die Gerätenummer hängt am Speicher,
nicht an der Stelle in der Liste: eine geleerte Zeile lässt die übrigen auf
ihrer Nummer. **Welche Felder ein Satz trägt, steht
seit 1.1.0 an genau einer Stelle** (`marstek_felder()`); Antwortzeile,
Loxone-Vorlage, MQTT-Themenliste und die Tabellen in der Oberfläche entstehen
daraus. Eine Zeile, die der Vorlage widerspricht, kann so nicht mehr entstehen.

## Oberfläche

Fünf Reiter: **Einstellungen** (Gerätetabelle mit Modell, Kapazität, Leistungsgrenzen,
Status-Cache, Auto-Fallback, Verlaufsdauer, Hauptschalter, Schutzschwellen,
Benachrichtigungen, aWATTar-Markt, USt-Faktor und Aufschlag, Sicherung),
**MQTT** (Haken, Präfix, Abo-Hinweis je nach Gateway-Fassung und die Tabelle
**aller** veröffentlichten Themen), **Einbindung in Loxone** (Schritt für
Schritt, mit drei Baustein-Listen samt Bild und Anleitung und Gegenprobe), **Test**
(Selbstprüfung, Gerätesuche, technische Auskunft, Trockenlauf, Schalten) und
**Logdateien** (Protokoll und die Fehlerausgabe des Minutentakts). Über den
Reitern: Statuszeile und Verlaufsgrafik je Gerät.

Die Bausteine der drei Baustein-Listen stehen fertig verbunden auf den Seiten
„Marstek Venus E“, „Marstek Venus E Steuerung“ und „Marstek Venus E Werte“ im
[LoxBerry-Plugins Musterprojekt](https://github.com/timanders22/LoxBerry-Plugins-Musterprojekt),
einer gemeinsamen Projektdatei mit allen Plugin-Seiten und Vorlagen. Jede Liste hat im Reiter eine
Schritt-für-Schritt-Anleitung und ein Bild der Seite.

## Datenschutz

Es sind **keine persönlichen Daten** im Plugin enthalten. IP-Adressen,
Einstellungen und das Aktionstoken bleiben auf dem LoxBerry; externe
Verbindungen gibt es nur zur aWATTar-Preis-API (ohne Kennung).

Sie liegen dabei an **drei** Orten (nach einer Neuinstallation über Resten an einem vierten), alle mit Rechten 0600 — das ist Absicht
und in 1.1.5 richtiggestellt, denn bis dahin stand hier „ausschließlich in
der lokalen Konfiguration":

| Ort | wozu |
|---|---|
| `config/plugins/marstekvenus/marstek.json` | die Konfiguration selbst |
| `config/plugins/marstekvenus.backup.json` | die Zweitschrift; sie liegt **neben** dem Ordner, den der Installer bei jedem Update abräumt |
| `data/plugins/marstekvenus.upgrade_sicherung/` | nur **während** eines Updates; `postupgrade.sh` entfernt sie danach |
| `config/plugins/marstekvenus.backup.json.alt` | nur nach einer Neuinstallation über Resten: die Zweitschrift der früheren Installation, von `preinstall.sh` beiseitegelegt |

`uninstall/uninstall` räumt alle weg, dazu die `.alt` von Verlauf und
Update-Sicherung, und sagt das auch.

## Ältere Fassungen

**1.0.16** hat den Aktualisierungsweg berichtigt: `preupgrade.sh` schrieb seine
Sicherung bis dahin in einen Ordner, den niemand angelegt hatte — es ist nie
etwas gesichert worden, und die Meldung sagte das Gegenteil. Seither liegt sie
unter `data/plugins/<ordner>.upgrade_sicherung`, also **neben** dem Ordner, den
der Installer zwischen `preupgrade` und `postinstall` abräumt.

**1.0.14** brachte Energiezähler und Spotpreis-Ränge auch über MQTT. Sie standen
bis dahin nur in den HTTP-Antworten; wer auf MQTT umstellte, verlor die gesamte
Energiebilanz des Speichers.

**1.0.13** machte das Token prüfbar, ohne den Speicher anzufassen
(`?selftest=1`).

**1.0.5** hat `cron.php` von `webfrontend/html/` nach `bin/` verlegt. Im
HTML-Verzeichnis war die Datei für jeden im Heimnetz abrufbar, und ein Aufruf
stieß einen vollständigen Durchgang an.

**1.0.4** behob fünf gemessene Befunde: der Endpunkt hing an aWATTar (20,0 s
Blockade), der Cron stapelte sich (104 s je Durchgang bei vier stummen
Geräten), die Zwischenspeicher wurden nicht atomar geschrieben (240 557
unvollständige Lesevorgänge im Testlauf, danach 0), zwei fest verdrahtete
`/tmp`-Pfade, und `$q` wurde benutzt, bevor es gesetzt war.

## Fassung 1.1.3 — der Stat-Zwischenspeicher
Die Protokollkappung stand in `webfrontend/html/marstek_lib.php:398`
(512 000 Byte, Protokoll) und `webfrontend/html/marstek_lib.php:504`
(262 144 Byte, Mitschnitt) — in 1.1.4 waren die beiden Zahlen in diesem
Satz vertauscht. PHP merkt sich aber die Antworten
von `stat()`: innerhalb **eines** Prozesses sieht `filesize()` die erste
Größe und danach nie wieder eine neue — `file_put_contents(…, FILE_APPEND)`
macht den Eintrag nicht ungültig. Die Kappung fällt dann still aus.

Gemessen am 29.08.2026, 20 000 Zeilen im selben Prozess:

| | ohne `clearstatcache` | mit |
|---|---|---|
| PHP 7.4.33 | 1 220 000 Byte, **nicht gekappt** | 220 332 Byte, gekappt |
| PHP 8.4.24 | 220 332 Byte, gekappt | 220 332 Byte, gekappt |

Die beiden PHP-Fassungen verhalten sich also verschieden — und LoxBerry 3.x
fährt 7.4. Wer nur unter 8.4 misst, sieht den Fehler nie. Folgen hatte das
hier nicht: die Aufrufer sind kurzlebig, und ein **frischer** Prozess kappt
richtig. Eine Funktion darf aber nicht davon abhängen, wer sie wie oft ruft.

Abhilfe: `clearstatcache(true, …)` **vor** dem Tor; der zweite Parameter
beschränkt das Leeren auf diese eine Datei. Dasselbe Muster tragen Robonect,
Saugroboter, SignalBot, Octopus, Sprachsteuerung und WärmepumpeCloud schon
länger — es ist am 29.08.2026 im ganzen Bestand nachgezogen worden.

## Lizenz

MIT — siehe [LICENSE](LICENSE).
