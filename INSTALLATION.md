# Installation und Inbetriebnahme

## 1. Auf GitHub hochladen

1. Auf GitHub ein neues Repository anlegen, z. B. `Alarmanlage`.
2. Den **Inhalt** dieses Ordners hochladen, nicht den Ordner selbst. Im Hauptverzeichnis des Repositorys muss `library.json` liegen, daneben die Ordner `Alarmzentrale`, `Anwesenheit`, `Anwesenheitssimulation`, `libs` und `tests`.
   - Im Browser: Repository öffnen, „Add file“, dann „Upload files“, alle Dateien und Ordner aus dem ZIP hineinziehen und „Commit changes“.
3. Trag die Repository-Adresse optional in `library.json` unter `"url"` ein.

## 2. In Symcon installieren

1. Symcon-Konsole öffnen: **Kerninstanzen → Modules** (Module Control).
2. Auf **Hinzufügen** klicken und die Repository-Adresse eintragen, z. B. `https://github.com/DEINNAME/Alarmanlage`.
   - Ein privates Repository braucht ein GitHub-Token in der Adresse: `https://DEINNAME:TOKEN@github.com/DEINNAME/Alarmanlage`.
3. Symcon lädt die Bibliothek. Danach stehen unter **Instanz hinzufügen** die Module „Alarmzentrale“, „Anwesenheit“ und „Anwesenheitssimulation“ bereit (Hersteller „Alarmanlage“).

Updates spielst du später ein, indem du die Dateien auf GitHub ersetzt und im Module Control **Aktualisieren** wählst.

## 3. FRITZ!Box-Modul (Nall-chan) vorbereiten

1. Instanz **FritzBox Hosts** öffnen.
2. **Erzeuge Variable pro Netzwerkgerät** aktivieren.
3. In der Liste **Statusvariablen** die fünf Handys auf „Benutzt“ setzen.
4. **Aktualisierungsintervall** auf 10 bis 15 Sekunden stellen. Weniger als 10 Sekunden belastet die FRITZ!Box unnötig.
5. Auf allen fünf Handys für das Heim-WLAN die **private WLAN-Adresse** (iPhone) bzw. die **zufällige MAC** (Android) ausschalten. Danach die MAC-Adresse im Handy oder in der FRITZ!Box ablesen.

## 4. Instanzen anlegen (in dieser Reihenfolge)

### Anwesenheitssimulation
- **Lichter:** die Schaltvariablen der Lichter eintragen (`STATE` bzw. `LEVEL` des Aktors).
- **Beginn:** „Sonnenuntergang“ wählen und deine Sonnenuntergang-Variable eintragen, als Timestamp oder als Text wie „16:28“. Dazu einen Versatz in Minuten, z. B. −20. Alternativ „Bei Dunkelheit“ mit deiner Variable „es ist Tag“ oder eine feste Uhrzeit.
- **Es ist Tag (optional):** deine Tag-Variable. Solange sie `true` ist, bleiben die Lichter aus.
- **Ende:** z. B. 23:15.
- **Alexa: Musik und Hundebellen (optional):** Echo-Instanzen aus Echo Remote 2 eintragen, je Gerät Haken „Musik“ und/oder „Hund“. Musik-Art und Sender/Playlist/Routine wählen, Lautstärke einstellen. Für das Bellen in der Alexa-App eine Routine anlegen: „Wenn du sagst: Hund bellen“ → Aktion **Töne › Tiere › Hund**. Mit den Knöpfen „Musik 30 s testen“ und „Hundebellen testen“ prüfen.

### Kamera (optional)
- Instanz **Kamera** anlegen.
- **Hikvision:** IP-Adresse (z. B. `192.168.178.50`), Kanal 1, Benutzer und Passwort der Kamera. Wartezeit nach dem Anfahren eines Presets (Standard 3 s) und optional ein Preset, auf das die Kamera danach zurückfährt (z. B. 3 = Haustür).
- **Telegram:** leer lassen, dann gelten Bot-Token und Chat-IDs der Alarmzentrale.
- Unten Preset eintragen und **Bild per Telegram senden** drücken: Die Kamera fährt hin und schickt ein Bild.
- In der App kannst du mit **Kamera aktiv** alles ein- und ausschalten.
- **Klingel:** „Bilder beim Klingeln“ an, Preset für die Haustür (z. B. 3), Anzahl Bilder und Abstand einstellen.

### Klingel (optional, ab v1.5)
- An der **zweiten FRITZ!Box** (der mit der Türsprechanlage) den Anrufmonitor einschalten: an einem Telefon, das an dieser Box angemeldet ist, `#96*5*` wählen. Ausschalten geht mit `#96*4*`.
- Instanz **Klingel** anlegen. Symcon legt dazu einen Client Socket an.
- **IP-Adresse** der zweiten FRITZ!Box eintragen (z. B. `192.168.178.2`). Das Modul stellt den Client Socket auf Port 1012 ein.
- **Ausgehende Rufnummer** der Türsprechanlage eintragen. Welche Nummer die Box meldet, siehst du nach einmal Klingeln in der Variable „Letzter Eintrag Anrufmonitor“ (4. Feld nach `CALL`). Optional die Nebenstelle (3. Feld).
- **Kamera-Instanz** auswählen, dann **Klingeln testen** drücken.

### Anwesenheit
- **FRITZ!Box Hosts-Instanz** auswählen.
- **Personen und Handys:**

| Person | Zählt zur Anwesenheit | Darf bedienen |
| --- | --- | --- |
| Mike | ja | ja |
| Frau | ja | ja |
| Sohn | ja | ja |
| Mutter | nein | ja |
| Vater | nein | ja |

- **Karenzzeit:** 10 Minuten.

### Alarmzentrale
- **Verknüpfungen:** die Anwesenheit, die Simulation und den **HomeMatic Socket** der RaspberryMatic auswählen.
  - Optional deine **Urlaubsvariable**. Ist sie `true`, wird statt Abwesend als Urlaub scharf geschaltet.
  - Optional deine **Jahreszeit-Variable** und die erlaubten Jahreszeiten für die Schlafzimmer-Ausnahme, z. B. `Sommer, Frühling`. Du kannst die Texte deines Profils oder die Zahlenwerte eintragen.
- **Melder:** je Kontakt die Variable `STATE` wählen.
  - Haustür: Art „Tür“, Haken „Verzögert“.
  - Alle Kontakte: Haken „Abwesend“ und „Nacht“.
  - Die beiden Schlafzimmer: zusätzlich unter „Rollladen“ die `LEVEL`-Variable des Rollladenaktors.
- **Taster:** z. B. `PRESS_LONG` des Tasters in der Diele mit „Unscharf / Quittieren“ und einen Taster im Schlafzimmer mit „Nacht scharf“.
- **Zeiten:** Schwellwert Rollladen einstellen. Fahr den Rollladen auf Schlitz, lies den Wert von `LEVEL` ab und trag etwas mehr ein. Zeigt `LEVEL` zum Beispiel 0,12, also 12 %, nimmst du 15 %.
- **Automatik:** Nacht ab / bis eintragen, bei Bedarf eigene Wochenendzeiten.
- **Licht:** Hinweislicht (z. B. Flur EG) und „Bei Alarm alle Lichter an“.
- **Benachrichtigung:**
  - Kachel-Visualisierung auswählen.
  - Für Telegram Bot-Token und Chat-IDs eintragen, für Pushover App-Token und User-Key.
  - Zum Schluss **Test-Nachricht senden** drücken.
- **Kamera-Preset je Melder (optional):** unter Melder in der Spalte „Kamera-Preset“ die Nummer des Hikvision-Presets eintragen, das den Melder zeigt (z. B. Wohnzimmerfenster 1, Schlafzimmerfenster 2, Haustür 3). 0 = Kamera nicht fahren.
- **Verknüpfungen:** die Kamera-Instanz auswählen (siehe unten).
- **Melder:** Sabotage, Batterie und Funkverbindung überwachen, „Sabotage löst immer Alarm aus“ und „Beim Scharfschalten warnen“ sind standardmäßig an.
- **Alexa-Ansagen (optional):** die Echo-Instanzen aus Echo Remote 2 eintragen, auf denen angesagt werden soll (z. B. Flur und Wohnzimmer, besser nicht das Schlafzimmer). Lautstärke und Alarm-Lautstärke einstellen, Texte bei Bedarf anpassen, dann **Ansage testen** drücken.

## 5. Einstellungen in der App

Jede Instanz legt zusätzlich Variablen „Einstellung: …“ an, z. B. Karenzzeit, Ein- und Ausgangsverzögerung, Nachtzeiten, Rollladen-Schwellwert, Sperre, Alarmwege, Hinweislicht und Automatik. Leg die, die du ändern willst, in deiner Kachel-Visualisierung ab, z. B. in einer eigenen Kategorie „Einstellungen Alarmanlage“ mit Links.

- Ein Wert aus der App hat Vorrang.
- Änderst du später den Wert im Formular und speicherst, wird der Formularwert übernommen.
- Die Liste aller Variablen steht in der README unter „Einstellungen über Variablen“.

## 6. Deine eigenen Skripte: Anruf und Rollläden

Leg je ein **ausgelöstes Ereignis** an.

**Anruf:** Ereignis auf **Ausgang Alarmanruf**, Auslöser „bei Änderung“ auf `true`. Mit dem Schalter **„Einstellung: Alarmanruf“** (in der Visualisierung oder im Formular unter Automatik) schaltest du den Anruf ein und aus. Als Aktion dein Skript mit dem FRITZ!Box-Anruf. Den Grund liest du so:

```php
$grund = GetValue(IPS_GetObjectIDByIdent('Ausloesegrund', 12345)); // 12345 = ID der Alarmzentrale
```

**Rollläden:** Ereignis auf **Ausgang Abwesend**. Bei `true` fahren die Rollläden runter, bei `false` optional wieder hoch.

## 7. In die App bringen

Leg die Instanz **Alarmzentrale** in deiner Kachel-Visualisierung an. Wichtig sind diese Variablen:

- **Modus:** Unscharf, Abwesend, Nacht, Urlaub.
- **Zustand** und **Countdown**.
- **Trotzdem scharf schalten** und **Quittieren**.
- **Gastmodus:** sperrt die Automatik, solange Gäste ohne erfasstes Handy da sind.
- **Offene Melder**, **Gesperrte Melder**, **Störung**, **Letztes Ereignis**, **Protokoll** und **Protokoll leeren**.

Push-Nachrichten öffnen beim Antippen die Alarmzentrale. Ein anderes Ziel kannst du unter „Beim Antippen öffnen“ wählen.

## 8. Probelauf (bitte einmal komplett durchspielen)

| # | Test | Erwartet |
| --- | --- | --- |
| 1 | App: Modus Nacht, Küchenfenster öffnen | Alarm, Ausgang Alarm und Ausgang Alarmanruf `true`, dein Anruf startet, Push |
| 2 | Taster Diele lang drücken | Unscharf, Ausgang Alarm `false` |
| 3 | Nacht, Schlafzimmer-Rollladen auf Schlitz, Fenster öffnen | kein Alarm |
| 4 | Rollladen hochfahren, Fenster bleibt offen | Hinweis „Rollladen oben“, kein Alarm |
| 5 | Fenster schließen, erneut öffnen | Alarm |
| 6 | Nacht, Haustür öffnen, nichts tun | Countdown 30 s, Flurlicht blinkt, danach Alarm |
| 7 | Nacht, deine Frau schaltet das WLAN am Handy 15 min aus, dann wieder ein, danach Haustür öffnen | kein Countdown, Push „Frau ist zuhause“ |
| 8 | Alle verlassen das Haus | nach 10 min Ausgangsverzögerung, dann Abwesend scharf, Rollläden fahren |
| 9 | Ein Handy zuhause lassen und gehen | Hinweis, „Trotzdem scharf schalten“ in der App schaltet scharf |
| 10 | Urlaub mit offenem Fenster wählen | abgelehnt mit Push |
| 11 | Batterie eines Kontakts entnehmen | Störung (Sabotage bzw. nicht erreichbar) |
| 12 | Test-Nachricht senden | Push, Telegram und Pushover kommen an |
| 13 | In der App „Einstellung: Eingangsverzögerung“ auf 10 s, Nacht, Haustür öffnen | Alarm nach 10 s |
| 14 | Jahreszeit auf Winter, Nacht, Schlafzimmer-Rollladen auf Schlitz, Fenster öffnen | Alarm (Ausnahme gilt nur in den erlaubten Jahreszeiten) |
| 15 | Urlaubsvariable auf `true`, alle gehen | Urlaub scharf statt Abwesend |
| 16 | Alarmzentrale: Knopf „Ansage testen“ | Echos sagen „Test der Alarmanlage“, Lautstärke danach wieder wie vorher |
| 17 | App: Modus Abwesend | Ansage „wird in 60 Sekunden scharf“, nach Ablauf „ist scharf, Modus Abwesend“ |
| 18 | Simulation: Beginn testweise auf jetzt, Musik und Hund an | Musik startet nach einigen Minuten, ab und zu bellt ein Echo; beim Stoppen Musik aus |
| 19 | Kamera: Preset 1 eintragen, Knopf „Bild per Telegram senden“ | Kamera schwenkt auf Wohnen, Bild kommt in Telegram an |
| 20 | Abwesend scharf, Haustür öffnen | Kamera fährt auf Haustür, 3 Bilder in Telegram |
| 21 | Unscharf, Deckel eines Kontakts abnehmen (Sabotage) | Alarm, Anruf, Kamerabilder |
| 22 | Batterie eines Kontakts entnehmen, dann Nacht wählen | Push „Scharf trotz Störung“ |
| 23 | An der Haustür klingeln | Kamera fährt aufs Klingel-Preset, 3 Bilder mit Abstand in Telegram |

**Update auf Version 1.5:** Dateien auf GitHub ersetzen, im Module Control aktualisieren. Deine Einstellungen bleiben erhalten. Neu: Instanz „Klingel“ anlegen (siehe oben) und in der Kamera die Klingel-Einstellungen prüfen.

**Update auf Version 1.4:** Dateien auf GitHub ersetzen, im Module Control aktualisieren. Deine Einstellungen bleiben erhalten, die neuen Einstellungen werden mit ihren Startwerten angelegt. Neu einzurichten ist nur die Kamera: eigene Instanz „Kamera“ anlegen, in der Alarmzentrale unter Verknüpfungen auswählen und die Presets je Melder eintragen. **Achtung:** Sabotage löst jetzt auch unscharf Alarm aus, also auch deinen Anruf. Wenn du beim Batteriewechsel einen Deckel öffnest, vorher „Einstellung: Sabotage löst auch unscharf Alarm aus“ ausschalten.

**Update auf Version 1.3:** Dateien auf GitHub ersetzen, im Module Control aktualisieren. Deine Einstellungen bleiben erhalten. **Wichtig:** Dein Anruf-Ereignis bitte von „Ausgang Alarm“ auf den neuen „Ausgang Alarmanruf“ umstellen, sonst wirkt der neue Schalter „Einstellung: Alarmanruf“ nicht. Die Einstellungs-Variablen bekommen automatisch eine bedienbare Darstellung (Schieberegler bzw. Uhrzeit-Auswahl). Falls eine Variable noch nicht bedienbar ist, öffne die Instanz einmal und klicke auf „Änderungen übernehmen“. Hattest du bei einer Einstellungs-Variable selbst eine eigene Darstellung oder ein eigenes Profil gesetzt, gilt weiterhin deine.

**Update von Version 1.0 oder 1.1:** Dateien auf GitHub ersetzen, im Module Control aktualisieren. Die Instanzen behalten ihre Konfiguration, die neuen Einstellungs-Variablen werden beim nächsten Speichern bzw. Neustart mit den Formularwerten angelegt.

Für die Tests 1 und 6 kannst du vorher in deinem Anruf-Skript eine Abfrage einbauen, damit beim Probelauf niemand angerufen wird.
