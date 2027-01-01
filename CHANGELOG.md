# Changelog – Alarmanlage für IP-Symcon

Neueste Version oben. Ältere Versionen (bis 1.9.22) stehen in INSTALLATION.md bei den Update-Hinweisen.

## 2.0.13 – 01.01.2027

Grundlage: 2.0.12.

### Behoben
- **Mögliche doppelte Ansage nach einer Zeitüberschreitung:** Wiederholt wird nur noch, wenn Amazon sicher abgelehnt hat (429). Bei einer Zeitüberschreitung, auch direkt nach einem 429, oder einem Fehler ohne Grund wird nicht wiederholt. *Warum:* Die Ansage könnte dann schon gesprochen sein.

### Nach dem Update einstellen
- Nichts.

### Geänderte Dateien
- `libs/EchoTrait.php`, `library.json`, `CHANGELOG.md`, `INSTALLATION.md`, `tests/ScenarioTest.php`, `tests/SymconGlobal.php`

## 2.0.12 – 01.01.2027

Grundlage: 2.0.11.

### Geändert
- **Ansagen schicken keine Lautstärke mehr mit:** An Alexa geht nur noch der Text. *Warum:* Die Lautstärke stellt man einmal am Echo ein, sie muss nicht bei jeder Ansage neu gesetzt und zurückgestellt werden.
- Die drei Lautstärke-Einstellungen der Ansagen sind in der App ausgeblendet, solange sie nichts bewirken.

### Neu
- Auswahl **„Lautstärke mitschicken“**: Nie (Standard), Nur bei Alarm, Bei jeder Ansage (wie in 2.0.11). Bei Sprachausgabe steckt die Lautstärke in derselben Anfrage wie der Text.

### Gut zu wissen
- Bei „Nie“ ist auch die Alarm-Ansage nur so laut, wie der Echo eingestellt ist.
- Musik und Hundebellen der Anwesenheitssimulation behalten ihre eigene Lautstärke.

### Nach dem Update einstellen
- Lautstärke an jedem Ansage-Echo einmal einstellen, am Gerät oder in der Alexa-App.

### Geänderte Dateien
- `libs/EchoTrait.php`, `Alarmzentrale/module.php`, `Alarmzentrale/form.json`, `library.json`, `CHANGELOG.md`, `README.md`, `INSTALLATION.md`, `tests/ScenarioTest.php`

## 2.0.11 – 01.01.2027

Grundlage: 2.0.10.

### Behoben
- **„Too Many Requests (429)“ von alexa.amazon.de:** Eine Ansage geht jetzt als eine einzige Anfrage an Amazon, egal auf wie vielen Echos, samt Lautstärke und Zurückstellen. *Warum:* Bisher schickte die Alarmzentrale je Echo eine Ansage und dazu bis zu zwei Lautstärke-Befehle. Bei drei Echos waren das bis zu neun Anfragen kurz hintereinander, Amazon bremst dann.
- **Lautstärke blieb nach einer Ablehnung erhöht:** Lehnt Amazon das Zurückstellen mit 429 ab, wird es nach 30 s wiederholt (höchstens dreimal).

### Neu
- **Bremst Amazon trotzdem, wird die Ansage wiederholt:** nach 20 s und 60 s, bei Alarm nach 10, 20 und 40 s. Das Protokoll nennt den Grund. Hat sich der Zustand inzwischen geändert, verfällt sie. Texte mit `{sekunden}` werden nicht wiederholt, die Zeit wäre falsch.
- **Keine rote Warnung mehr** im Meldungsfenster, wenn Amazon eine Anfrage dieses Moduls kurz abgelehnt hat. Erst wenn alle Versuche scheitern, steht eine Störung im Protokoll.

### Gut zu wissen
- Die Grenze gilt für das ganze Amazon-Konto. Eigene Skripte und Ereignisse, die Echo Remote nutzen, zählen mit und melden 429 weiterhin selbst.
- Bei „Ankündigung mit Gong“ wird die Lautstärke weiter je Echo gesetzt, das kann Echo Remote dort nicht gemeinsam. Am wenigsten Anfragen macht „Sprachausgabe“.
- „Lautstärke zurückstellen nach“ wirkt bei Sprachausgabe nur noch, wenn sich zwei Ansagen überschneiden, und bei 0 (nie zurückstellen). Sonst wird direkt nach der Ansage zurückgestellt.

### Nach dem Update einstellen
- Nichts.

### Geänderte Dateien
- `libs/EchoTrait.php`, `Alarmzentrale/module.php`, `Alarmzentrale/form.json`, `library.json`, `CHANGELOG.md`, `README.md`, `INSTALLATION.md`, `tests/ScenarioTest.php`, `tests/SymconStub.php`, `tests/SymconGlobal.php`

## 2.0.10 – 30.12.2026

Grundlage: 2.0.9.

### Behoben
- **Hinweis zur Geofence-Adresse der zweiten Wohnung** kam bei jedem Übernehmen und jedem Update. Er steht jetzt nur noch beim ersten Einrichten oder bei einer Änderung im Protokoll. *Warum:* Eine eigene Adresse je Wohnung ist gewollt und kein Problem.

### Nach dem Update einstellen
- Nichts.

### Geänderte Dateien
- `Anwesenheit/module.php`, `library.json`, `CHANGELOG.md`, `README.md`, `INSTALLATION.md`, `tests/ScenarioTest.php`

## 2.0.9 – 30.12.2026

Grundlage: 2.0.8.

### Neu
- **Falsches „Zone verlassen“ wird zurückgenommen:** Bleibt das Handy nach dem Aufruf 10 min durchgehend im WLAN, gilt die Person wieder als „im Umfeld“, mit Eintrag im Protokoll. *Warum:* Meldet das Handy einen falschen Standort, fehlte danach die Geofence-Überbrückung. Ein längerer WLAN-Aussetzer hätte die Person als gegangen gezählt und die Anlage scharf geschaltet, obwohl jemand zuhause ist.

### Gut zu wissen
- Beim echten Gehen ändert sich nichts: Das WLAN ist lange vor Ablauf der 10 min weg.
- Geht die Person nach einer Rücknahme, ohne dass die App es neu meldet, gilt sie erst nach der Überbrückung (Standard 20 min) als gegangen.
- Bei Überbrückung 0 (unbegrenzt) wird nichts zurückgenommen, sonst könnte jemand dauerhaft als zuhause gelten.
- Entschärfen bei Ankunft: Es zählt weiter nur ein echtes „betreten“. Personen mit eigener Geofence-Variable oder „Nur Geofence“: unverändert.

### Nach dem Update einstellen
- Nichts.

### Geänderte Dateien
- `Anwesenheit/module.php`, `library.json`, `CHANGELOG.md`, `README.md`, `INSTALLATION.md`, `tests/ScenarioTest.php`

## 2.0.8 – 30.12.2026

Grundlage: 2.0.7.

### Behoben
- **Schrift im Protokoll wechselte:** Die Protokolle von Alarmzentrale und Anwesenheit geben ihre Schrift jetzt selbst an. *Warum:* Bisher nahm der Browser je nach Ansicht die Schrift der Visualisierung oder seine eigene mit Serifen.
- **Hinweis zur Geofence-Variable kam bei jedem Übernehmen für jede Person:** Er steht jetzt nur noch einmal im Protokoll, für alle Personen zusammen. Die vorhandenen Wiederholungen werden beim Update entfernt, andere Einträge bleiben. *Warum:* Er verdrängte die wichtigen Einträge.

### Nach dem Update einstellen
- Nichts.

### Geänderte Dateien
- `libs/LogTrait.php`, `Alarmzentrale/module.php`, `Anwesenheit/module.php`, `library.json`, `CHANGELOG.md`, `README.md`, `INSTALLATION.md`, `tests/ScenarioTest.php`

## 2.0.7 – 30.12.2026

Grundlage: 2.0.6.

### Behoben
- **Formular und Einstellungs-Variable zeigten verschiedene Werte:** Wurde eine Einstellung in der App geändert, blieb im Formular der alte Wert stehen (z. B. Karenzzeit 1 im Formular, wirksam 7). „Übernehmen“ mit dem unveränderten alten Wert tat nichts. Jetzt wird jede Änderung in der App nach etwa 5 s ins Formular übernommen. Gilt für alle Einstellungen in Alarmzentrale, Anwesenheit, Anwesenheitssimulation und Klingel. *Warum:* Man sah im Formular nicht, was wirklich gilt.
- **„Übernehmen“ verschob den Nacht-Zeitplan** um bis zu eine Minute, weil der Minutentakt neu begann. Er läuft jetzt weiter.

### Geändert
- Das Feld der Anwesenheit heißt im Formular jetzt wie der Regler: „Karenzzeit (abwesend nach)“. *Warum:* Es ist ein und dieselbe Zeit.

### Gut zu wissen
- Alarmzentrale: kein Abgleich während Ausgangs-/Eingangsverzögerung und Alarm. Simulation: erst, wenn sie aus ist.

### Nach dem Update einstellen
- Es gilt weiter der bisher wirksame Wert (der Regler), das Formular passt sich an. Zeiten im Formular einmal ansehen und bei Bedarf ändern.

### Geänderte Dateien
- `libs/SettingsTrait.php`, `Alarmzentrale/module.php`, `Alarmzentrale/form.json`, `Anwesenheit/module.php`, `Anwesenheit/form.json`, `Anwesenheitssimulation/module.php`, `Klingel/module.php`, `library.json`, `CHANGELOG.md`, `README.md`, `INSTALLATION.md`, `tests/ScenarioTest.php`

## 2.0.6 – 30.12.2026

Grundlage: 2.0.5.

### Behoben
- **„… im Umfeld“ als Geofence-Variable eingetragen:** Ein solcher Eintrag wird nicht mehr beachtet, es zählen die Aufrufe der App. Das Protokoll weist beim Übernehmen darauf hin. *Warum:* „… im Umfeld“ ist eine Ausgabe dieser Instanz. Das Modul las damit seinen eigenen Wert, und der Stand blieb für immer stehen („zuhause“ trotz „Zone verlassen“ oder „weg“ trotz „Zone betreten“, dann auch kein Entschärfen bei Ankunft).

### Unverändert
- Geofence-Variablen aus anderen Modulen: zuhause/weg wie in 2.0.5 nach der neueren Angabe.

### Nach dem Update einstellen
- Nichts. Empfohlen: Anwesenheit › Personenliste › Spalte „Geofence-Variable“ leeren, wenn dort „… im Umfeld“ steht.

### Geänderte Dateien
- `Anwesenheit/module.php`, `Anwesenheit/form.json`, `library.json`, `CHANGELOG.md`, `README.md`, `INSTALLATION.md`, `tests/ScenarioTest.php`

## 2.0.5 – 30.12.2026

Grundlage: 2.0.4.

### Behoben
- **„Zone verlassen“ zählte nicht, wenn bei der Person noch eine Geofence-Variable eingetragen war:** Ab jetzt zählt die neuere Angabe, also der letzte Aufruf der App oder die letzte Änderung der Variable. *Warum:* Die Variable hatte immer Vorrang. Blieb sie auf „zuhause“ stehen, wurde der Aufruf „verlassen“ nur protokolliert, und die Person galt bis zum Ende der Geofence-Überbrückung (Standard 20 min) statt nur bis zum Ende der Karenzzeit als zuhause. Ebenso zählte „betreten“ nicht.

### Unverändert
- Karenzzeit, Überbrückung und Ankunft nur über das WLAN. Personen ohne Geofence-Variable oder ohne App-Aufrufe: wie bisher. Wird ein alter Wert nur erneut in die Variable geschrieben, gilt er nicht als neuer.

### Nach dem Update einstellen
- Nichts. Empfohlen: Anwesenheit › Personenliste › Spalte „Geofence-Variable“ leeren, wenn die App direkt an die Anwesenheit meldet.

### Geänderte Dateien
- `Anwesenheit/module.php`, `Anwesenheit/form.json`, `library.json`, `CHANGELOG.md`, `README.md`, `INSTALLATION.md`, `tests/ScenarioTest.php`

## 2.0.4 – 30.12.2026

Grundlage: 2.0.3.

### Behoben
- **Bewohner kommt zusammen mit einem Gast nach Hause:** Öffnet ein Gast („Nur Türfreigabe“) die Haustür und kommt das Handy eines Bewohners danach ins WLAN, solange die Türfreigabe läuft (Standard 5 min), wird Abwesend jetzt unscharf. *Warum:* Ohne Gast läuft beim Türöffnen die Eingangsverzögerung, und das Handy entschärft (Haustür + Handy). Die Türfreigabe hat diese Verzögerung übersprungen. Der Bewohner war zuhause, die Anlage blieb scharf, und das nächste Fenster löste Alarm aus.

### Neu
- **Mitteilung „Noch scharf“:** Ist „Bei Ankunft automatisch entschärfen“ an und kommt zur WLAN-Ankunft eines Bewohners bis zum Ende des Ankunftsfensters keine gültige Geofence-Meldung, kommt eine Mitteilung statt nur eines Protokolleintrags. *Warum:* Sonst merkt niemand, dass die Anlage trotz Anwesenheit scharf ist.
- **Grund im Protokoll:** „bleibt scharf“ nennt je Person, warum der Geofence nicht zählt: Erkennung „Nur WLAN“, eingetragene Geofence-Variable mit Vorrang, „Geofence nutzen“ aus oder Uhrzeit des letzten Aufrufs. Geo-Aufrufe, die nicht ausgewertet werden, sagen das im Protokoll der Anwesenheit. *Warum:* Bisher sah „Zone betreten“ gültig aus, obwohl der Aufruf nicht zählte.

### Unverändert
- Nur WLAN ohne geöffnete Haustür entschärft nicht. Urlaub, Nacht, Gastmodus und laufender Alarm: wie bisher. Gäste entschärfen nie.

### Nach dem Update einstellen
- Nichts. Steht im Protokoll ein Grund, dort nachsehen: Anwesenheit › Personenliste (Spalten „Erkennung“ und Geofence-Variable) oder Geofence-Adresse in der App.

### Geänderte Dateien
- `Alarmzentrale/module.php`, `Anwesenheit/module.php`, `library.json`, `CHANGELOG.md`, `README.md`, `INSTALLATION.md`, `tests/ScenarioTest.php`

## 2.0.3 – 30.12.2026

Grundlage: 2.0.2.

### Neu
- **Batteriemonitor statt eigener Batterieprüfung** (Alarmzentrale › Melder, Feld „Batteriemonitor“, Standard leer): Ist die Instanz „Batteriemonitor“ aus der Bibliothek Meldezentrale ausgewählt, entscheidet sie, ob die Batterie eines Melders schwach ist. *Warum:* Die eigene Prüfung liest nur die Variable `LOWBAT`/`LOW_BAT` in Symcon. Bleibt diese auf „schwach“ stehen, obwohl die CCU keine Servicemeldung hat, kam „Batterie leer“ immer wieder, auch bei jedem Scharfschalten. Der Batteriemonitor richtet sich nach den Servicemeldungen der CCU.
- **Knopf „Batterien jetzt prüfen“** (Alarmzentrale, unten; `ALARM_CheckBatteries`): zeigt je Melder das Ergebnis des Batteriemonitors und den Wert der Symcon-Variable mit Datum. *Warum:* Man sieht sofort, woher eine Meldung kommt.

### Gut zu wissen
- Abfrage alle 5 Minuten im Hintergrund, Scharfschalten und Alarm warten nie darauf. „Beobachten“ ist keine Störung. „Batterie leer erst melden nach“ (Standard 60 min) und „Batterie überwachen“ gelten weiter.
- Liefert der Batteriemonitor 10 Minuten keine Daten, kommt eine Störung, der letzte Stand bleibt. Ist die CCU nicht erreichbar, bleibt ebenfalls der letzte Stand.
- Geräte, die der Batteriemonitor nicht führt (dort ausgeblendet oder kein Homematic), prüft die Alarmzentrale weiter selbst.

### Nach dem Update einstellen
- Alarmzentrale › Melder › „Batteriemonitor“ auswählen, Übernehmen. Bei mehreren Wohnungen in jeder Alarmzentrale, alle dürfen denselben Batteriemonitor nutzen. Bleibt das Feld leer, ändert sich nichts.

### Geänderte Dateien
- `Alarmzentrale/module.php`, `Alarmzentrale/form.json`, `library.json`, `CHANGELOG.md`, `README.md`, `INSTALLATION.md`, `tests/ScenarioTest.php`, `tests/SymconGlobal.php`

## 2.0.2 – 28.12.2026

Grundlage: 2.0.1.

### Neu
- **Standort im Protokoll der Anwesenheit:** Jeder Geo-Aufruf einer bekannten Person nennt Breitengrad, Längengrad und Genauigkeit, wenn die App sie mitschickt, z. B. „Zone „Zuhause“ verlassen, Standort 50.1235, 7.6543 (auf 25 m genau)“. *Warum:* Bei „verlassen“, obwohl man zuhause ist, sieht man so, welchen Ort das Handy gemeldet hat.
- **Schalter „Gemeldeten Standort ins Protokoll schreiben“** (Anwesenheit › Geofence, Standard an). *Warum:* Standorte sind persönliche Daten. Sie stehen nur im Protokoll der Anwesenheit, auf 4 Nachkommastellen (etwa 10 m) gerundet, und gehen nicht an Alarmzentrale, Telegram oder Push. Sie verschwinden mit den übrigen Einträgen (Standard 14 Tage).
- **Verlauf im Archiv:** „Jemand zuhause“, „Person nähert sich“ und je Person zuhause, „… im WLAN“ und „… im Umfeld“ (Geofence) werden automatisch im Archiv von Symcon mitgeschrieben. Schalter unter Anwesenheit › Protokoll, Standard an. *Warum:* Der Verlauf ist in der Variablenansicht sichtbar, und WLAN und Geofence lassen sich vergleichen. Der Standort kommt nicht ins Archiv, weil es Werte dauerhaft behält.
- **Neue Variable „… im WLAN“ je Person** (nicht bei „Nur Geofence“). *Warum:* Den WLAN-Stand gab es bisher nur im Protokoll.

### Geändert
- **Geofence-Adressen je Person** enthalten jetzt die Platzhalter `${realLatitude}`, `${realLongitude}` und `${accuracy}` von EgiGeoZone. *Warum:* Ohne sie schickt die App keinen Standort mit. Ist der Schalter aus, fehlen sie.

### Nach dem Update einstellen
- In EgiGeoZone auf jedem Handy die Adressen aus „Geofence-Adressen je Person“ neu eintragen. Der Schlüssel bleibt gleich. Alte Adressen gehen weiter, nur ohne Standort.
- Archiv: nichts. Der Verlauf beginnt mit dem Update.

## 2.0.1 – 28.12.2026

Grundlage: 2.0.0.

### Geändert
- **Beispieladresse in den Tests:** In `tests/ScenarioTest.php` steht für die zweite FRITZ!Box jetzt die erfundene Adresse 192.168.10.2. *Warum:* Das GitHub-Repository ist öffentlich, daher überall nur erfundene Beispiele aus 192.168.10.x. An den Modulen selbst ist nichts geändert.

### Nach dem Update einstellen
- Nichts.

## 2.0.0 – 28.12.2026

Grundlage: 1.9.22.

### Geändert
- **Internes Kamera-Modul ausgebaut** (Ordner `Kamera`, Funktionen `ACAM_…`). *Warum:* Alarm, Haustür, Klingel und Telegram-Bilder laufen seit 1.9.22 vollständig über das Hikvision-Modul. Die Kamera wird nur noch an einer Stelle eingestellt.
- **Kameraanbindung** hat nur noch „Aus“ und „Hikvision-Modul“. *Warum:* „Intern“ gibt es nicht mehr.
- **Hinweis beim Update:** War bisher die interne Kamera im Einsatz, stehen eine Störung im Protokoll und ein Hinweis im Formular der Alarmzentrale. *Warum:* Fehlende Bilder sollen nicht erst beim Alarm auffallen.
- **Klingel** meldet nur noch an die Alarmzentrale. Das Feld „Interne Kamera-Instanz“ ist weg.

### Entfallen
- Kameras ohne Hikvision-Modul (Snapshot-URL, Medienobjekt), Schalter „Kamera aktiv“, eigener Telegram-Bot der Kamera.

### Nach dem Update einstellen
- Stand die Kameraanbindung schon auf „Extern“: nichts.
- Sonst: Alarmzentrale › Verknüpfungen: „Kameraanbindung“ auf „Hikvision-Modul“, darunter die Kamera auswählen.
- **Vor** dem Update die alte Kamera-Instanz löschen und auf GitHub den Ordner `Kamera` entfernen (Schritte in INSTALLATION.md, „Version 2.0.0“).
