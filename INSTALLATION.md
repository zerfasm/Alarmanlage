# Installation und Inbetriebnahme

## 1. Auf GitHub hochladen

1. Auf GitHub ein neues Repository anlegen, z. B. `Alarmanlage`.
2. Den **Inhalt** dieses Ordners hochladen, nicht den Ordner selbst. Im Hauptverzeichnis des Repositorys muss `library.json` liegen, daneben die Ordner `Alarmzentrale`, `Anwesenheit`, `Anwesenheitssimulation`, `Klingel`, `libs` und `tests`. Beim Update immer alle Ordner hochladen, sonst fehlen Änderungen. Den alten Ordner `Kamera` ab v2.0.0 im Repository löschen (siehe „Version 2.0.0“ in den Update-Hinweisen).
   - Im Browser: Repository öffnen, „Add file“, dann „Upload files“, alle Dateien und Ordner aus dem ZIP hineinziehen und „Commit changes“.
3. Trag die Repository-Adresse optional in `library.json` unter `"url"` ein.

## 2. In Symcon installieren

1. Symcon-Konsole öffnen: **Kerninstanzen → Modules** (Module Control).
2. Auf **Hinzufügen** klicken und die Repository-Adresse eintragen, z. B. `https://github.com/DEINNAME/Alarmanlage`.
   - Ein privates Repository braucht ein GitHub-Token in der Adresse: `https://DEINNAME:TOKEN@github.com/DEINNAME/Alarmanlage`.
3. Symcon lädt die Bibliothek. Danach stehen unter **Instanz hinzufügen** die Module „Alarmzentrale“, „Anwesenheit“ und „Anwesenheitssimulation“ bereit (Hersteller „Alarmanlage“).

Updates spielst du später ein, indem du die Dateien auf GitHub ersetzt und im Module Control **Aktualisieren** wählst.

## 3a. UniFi und Geofence vorbereiten (ab v1.9, empfohlen, wenn das WLAN über UniFi läuft)

**UniFi-Controller (API-Schlüssel):**
1. UniFi Network öffnen › **Einstellungen › Control Plane › Integrationen** › **API-Schlüssel erstellen**. Namen z. B. „Symcon“, Schlüssel kopieren (er wird nur einmal angezeigt). Das gibt es ab **UniFi Network 10.1**.
2. Gibt es den Punkt „Integrationen“ nicht (ältere Version): in UniFi einen **lokalen Benutzer** mit Nur-Lesen-Rechten anlegen und in der Anwesenheit „Lokaler Benutzer“ wählen.
3. Port: **UniFi OS Server 11443** (dein Fall), UniFi-Konsole wie UDM oder Cloud Key 443.
4. Auf allen Handys für das Heim-WLAN die **zufällige MAC** (Android: WLAN › Netzwerk › Datenschutz › „Geräte-MAC verwenden“) ausschalten.
5. **Fingerabdruck (ab v1.9.21):** in der Anwesenheit im Bereich UniFi **„Fingerabdruck speichern“** drücken und den angezeigten Wert einmal mit dem Zertifikat vergleichen, das dein Browser beim Öffnen des Controllers zeigt. Danach sendet Symcon den Schlüssel nur noch an genau dieses Gerät. Wechselt der Controller sein Zertifikat (z. B. nach einer Neuinstallation), meldet das Modul eine Störung, dann den Knopf erneut drücken.
6. **Gäste (ab v1.9.21):** Geräte im Gäste-WLAN zählen nicht. Die Handys der Familie müssen also im normalen WLAN sein.
7. **„Nur diese WLANs“ (optional, ab v1.9.21):** Namen der WLANs, die zählen sollen, mit Komma getrennt. Das geht nur mit „Lokaler Benutzer“ (Punkt 2), mit API-Schlüssel liefert UniFi keinen WLAN-Namen. Dann zeigt die Instanz einen Fehler.

**Geofence mit EgiGeoZone (Android), ab v1.9.3 direkt in die Anwesenheit:**

Ein Zusatzmodul ist nicht nötig. Die Anwesenheit hat einen eigenen WebHook, und **jeder Aufruf steht im Anwesenheitsprotokoll** (auch abgelehnte, mit Grund; ohne Gerätekennung; ab v2.0.2 mit gerundetem Standort, abschaltbar). Das offizielle Modul „EgiGeoZone“ kannst du löschen: Es liest nur Daten aus der Adresse (GET), die App schickt aber per POST. Darum wurde dort nie eine Variable angelegt.

1. Symcon › Anwesenheit › Bereich **Geofence**: „WebHook aktiv“ an, „Änderungen übernehmen“, Formular neu öffnen. Unten im Bereich **„Geofence-Adressen je Person“** steht für jede Person die fertige Adresse mit eigenem Schlüssel (ab v1.9.21). Benutzer und Passwort sind nicht mehr nötig.
2. Handy, App **EgiGeoZone** › Server/Profil:
   - **URL Zone betreten:** Adresse dieser Person mit `…&event=enter`, z. B. `https://DEINE-CONNECT-ADRESSE/hook/alarmanlage-geo?key=SCHLÜSSEL&event=enter`
   - **URL Zone verlassen:** Adresse dieser Person mit `…&event=exit`
   - **Standort (ab v2.0.2):** Die Adressen im Formular enden auf `&realLatitude=${realLatitude}&realLongitude=${realLongitude}&accuracy=${accuracy}`. Genau so übernehmen, EgiGeoZone setzt beim Aufruf die Werte ein. Ohne diesen Teil kommt kein Standort mit.
   - Methode **POST**, Benutzer und Passwort leer.
   - Auf jedes Handy gehört nur die Adresse der eigenen Person. Behandle sie wie ein Passwort. Handy verloren? In Symcon den Schlüssel dieser Person erneuern, die anderen Handys laufen weiter.
3. Zone **„Zuhause“**: Mittelpunkt dein Haus, **Radius etwa 100 m** (das ist die Entfernung). Ein Alias ist egal. Nur wenn du mehrere Zonen hast, trägst du in Symcon bei „Nur diese Zone“ den Zonennamen ein.
4. Android: für EgiGeoZone die **Akku-Optimierung ausschalten**, Standort **„Immer zulassen“**.
5. **Prüfen:** Die Adresse mit `…&event=exit` im Browser öffnen. Es erscheint „OK: Max nicht im Umfeld“, und im Protokoll steht „Geo-Aufruf … verlassen“. Danach einmal wirklich rausgehen und zurückkommen. Steht nichts im Protokoll, kommt der Aufruf nicht bei Symcon an (Adresse/Connect prüfen). Steht „abgelehnt“ oder „ohne Zuordnung“ drin, steht der Grund gleich dabei.

**Umstellen von v1.9.20 oder älter:** Die bisherige gemeinsame Anmeldung (Benutzer/Passwort, `person=`) geht nach dem Update erst einmal weiter, damit kein Handy ausfällt. Hat dein Passwort weniger als 12 Zeichen, gilt es noch 30 Tage. Stell in dieser Zeit ein Handy nach dem anderen auf seine eigene Adresse um. Das Formular zeigt, wer noch nicht umgestellt ist. Zum Schluss den Haken **„Gemeinsame Anmeldung noch erlauben“** ausschalten.

Alternativ geht weiterhin eine Ja/Nein-Variable aus einem anderen Modul (z. B. OwnTracks), die du bei der Person in „Geofence-Variable“ einträgst. Ab v2.0.5 zählt die neuere Angabe: letzter Aufruf der App oder letzte Änderung der Variable. Meldet die App direkt an die Anwesenheit, lass die Spalte leer.

## 3b. Anreise-Zone: „Person nähert sich“, z. B. Heizung vorheizen (ab v1.9.11)

Die Anwesenheit hat den Ausgang **„Person nähert sich“** (Ja/Nein) und daneben **„Nähert sich“** (Namen, z. B. „Max, Erika“). Er geht an, wenn eine Person, die **zur Anwesenheit dieser Wohnung zählt**, eine zweite, große Geofence-Zone betritt und noch nicht zuhause ist. Damit schaltest du in einem eigenen Ereignis die Heizung hoch. Die Alarmanlage wird dadurch **nicht** entschärft, „Jemand zuhause“ ändert sich nicht.

**Einrichten (EgiGeoZone, auf jedem Handy der Bewohner):**
1. Neue Zone **„Anreise“** anlegen: Mittelpunkt dein Haus, **Radius etwa 15 000 m** (15 km).
2. Die App schickt den Zonennamen mit. Darum reicht dasselbe Server-Profil wie für „Zuhause“, wenn die Zone genau „Anreise“ heißt.
3. Sicherer (falls der Name nicht ankommt): für die Zone ein **eigenes Server-Profil** anlegen:
   - **URL Zone betreten** und **URL Zone verlassen:** die beiden Adressen „Anreise-Zone“ dieser Person aus dem Formular (ab v1.9.21 unter „Geofence-Adressen je Person“). Sie enthalten zusätzlich `&zone=Anreise`.
   - Methode POST, Benutzer und Passwort leer. Im Keller die Adressen der Keller-Anwesenheit nehmen.
4. Symcon › Anwesenheit › Geofence: **„Name der Anreise-Zone“** steht auf `Anreise` (leer = Funktion aus). **„endet spätestens nach“** Standard **60 min** (0 = ohne Zeitlimit; auch in der App unter Einstellungen).
5. Steht in „Nur diese Zone“ z. B. `Zuhause`, ist das egal: die Anreise-Zone wird trotzdem erkannt.

**Wann an, wann aus:**
| Ereignis | „Person nähert sich“ |
| --- | --- |
| Bewohner (zählt zur Anwesenheit) betritt die Anreise-Zone, ist nicht zuhause | **an**, Name in „Nähert sich“ |
| ist schon zuhause (z. B. App meldet beim Einrichten „betreten“) | bleibt aus |
| Gast („Nur Türfreigabe“) oder Person ohne „Zählt zur Anwesenheit“ | bleibt aus (Mama/Papa heizen nur den Keller vor) |
| Person kommt an (WLAN, bzw. Geofence bei „Nur Geofence“) | **aus** |
| Person verlässt die Anreise-Zone wieder (dreht um) | **aus** |
| Höchstdauer abgelaufen, ohne anzukommen | **aus** |
Bei mehreren Personen bleibt der Ausgang an, solange noch eine unterwegs ist. Alles steht im Anwesenheitsprotokoll (Kategorie **Anreise**, auch ohne WLAN-Details).

**Wie groß, wie lange?** Bei 15 km bist du je nach Strecke etwa 15 bis 25 min vor der Haustür. Android meldet große Zonen meist zuverlässig, aber oft ein paar Minuten verspätet. Heizkörper schaffen in 20 bis 30 min spürbar 2 bis 3 Grad, das passt. Eine **Fußbodenheizung** braucht mehrere Stunden, da bringt die Anreise-Zone wenig; dort lieber nach Zeitplan heizen und die Anreise nur für einen Raum mit Heizkörper (z. B. Bad) nutzen. Fährst du oft innerhalb der 15 km herum (Einkaufen, Arbeit), geht der Ausgang auch dann an; die Höchstdauer schaltet ihn wieder ab. Dann den Radius kleiner wählen (10 km).

**Beispiel-Ereignis:** Auslöser „Bei Änderung“ auf „Person nähert sich“, Bedingung Wert = true, Aktion Thermostat-Solltemperatur auf z. B. 21 °C. Zweites Ereignis „Jemand zuhause“ wird false › Absenktemperatur.

## 3. FRITZ!Box-Modul (Nall-chan) vorbereiten (als Quelle oder als Reserve für UniFi)

Als Reserve taugt die FRITZ!Box nur, wenn sie die Handys zuverlässig als aktiv sieht. Läuft das WLAN nur über UniFi und zeigt die FRITZ!Box (Heimnetz › Netzwerk) die Handys nicht verlässlich als aktiv, die Reserve in der Anwesenheit ausschalten. Ab v1.9.10 bleiben Handys, die die FRITZ!Box gar nicht kennt, während der Reserve auf dem letzten Stand.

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

### Kamera über das Hikvision-Modul (optional)
1. Das Modul **Hikvision PTZ** (ab Version 3.1) muss installiert sein, seine Instanz läuft und die Presets sind eingelesen.
2. Alarmzentrale › Verknüpfungen: **Kameraanbindung** auf „Hikvision-Modul“ stellen, unter **Externe Kamera** die HikvisionPTZ-Instanz wählen, Übernehmen.
3. **Haustür aufnehmen** wählen: nur bei Alarm, beim Öffnen im Modus Abwesend/Urlaub (Standard) oder bei jedem Öffnen.
4. Im Hikvision-Modul, Panel *Scharfschaltung und Aufnahme*:
   - „Bei Alarm aufnehmen“ an, Aufnahmeziel „Dieser PC“, Ordner und ffmpeg-Pfad eintragen, Bilder pro Alarm und Abstand einstellen. Als „Aufnahmedauer nach dem letzten Ereignis“ sind 60 s sinnvoll, 30 s sind beim Klingeln knapp.
   - „Woher die Bilder kommen“ auf „Aus dem laufenden Video“ lassen. Ist der Rechner zu schwach, „nur Schlüsselbilder“ wählen.
   - **Haustür:** „bei jedem Öffnen Bilder ablegen“ an, wenn du auch unscharf Bilder willst, dazu Ordner (z. B. `D:\Pictures\Cams\Eingang_EG\`), Anzahl und Abstand.
   - **Klingel:** Ordner (z. B. `D:\Pictures\Cams\Klingel\`), Anzahl, Abstand und das Preset der Haustür.
   - **„Löschen nach“** gilt für alle Ordner. In den Ordnern für Haustür und Klingel löscht es auch alte Bilder des früheren internen Kamera-Moduls (`Haustuer_…`, `Klingel_…`).
   - Im Panel **Auslöser aus IP-Symcon** die Tür- und Fensterkontakte **entfernen**, sonst wird doppelt ausgelöst. Auslöser für Dinge, die die Alarmzentrale nicht kennt, können bleiben.
   - Eigene Skripte oder Ereignisse, die dort „Scharf“ schalten, abschalten. Das macht jetzt die Alarmzentrale.
   - Bei den Erkennungen für die Scharfschaltung beachten: Sie sind auch im Modus **Nacht** an.
   - „Schnappschuss-Bild anlegen“ an lassen, darüber kommen die Bilder per Telegram (ab v1.9.18). Bot-Token und Chat-IDs gelten die der Alarmzentrale, Telegram muss dort eingeschaltet sein.
5. Soll die Kamera nach einer Aufnahme zurückfahren, im Hikvision-Modul die **Park-Aktion** einschalten, am besten auf das Preset der Haustür. Dann ist die Person schon auf dem ersten Bild.
6. Instanz **Klingel**: „Alarmzentrale dieser Wohnung“ eintragen. In der Alarmzentrale einstellen, was beim Klingeln passiert (Standard: Video und Bilder, 5 Bilder per Telegram).
7. Testen: Abwesend scharf, im Protokoll steht „Externe Kamera scharf“. Wohnzimmerfenster öffnen: „Externe Kamera ausgelöst: … (Preset 1)“, Video und Bilder liegen im Aufnahmeordner unter `<Tag>\<Meldername>\`.

### Klingel (optional)

Die Kamera schickt Bilder, wenn jemand klingelt. Welcher Weg passt, hängt davon ab, wohin die Klingeltaste in der FRITZ!Box weiterleitet (Telefonie › Telefoniegeräte › Türsprechanlage › „Klingeln weiterleiten an“):

| Klingeltaste leitet weiter an | Weg | Beispiel |
| --- | --- | --- |
| eine **Rufnummer** (extern) | **A: Anrufmonitor** | Taste 12 „Eltern“ → 03023125002 |
| eine **Rufgruppe** oder ein Telefon (nur intern) | **B: Symcon als IP-Telefon (VoIP)** | Taste 11 „Max“ → Rufgruppe |

Interne Anrufe meldet die FRITZ!Box nicht im Anrufmonitor, deshalb braucht eine Rufgruppe den Weg B. Beide Wege lassen sich zusammen nutzen und schicken ihren eigenen Text.

Zuerst die Instanz **Klingel** anlegen (siehe A, Schritt 2) und dort die **Alarmzentrale dieser Wohnung** auswählen. In der Alarmzentrale unter Verknüpfungen einstellen, was beim Klingeln passiert und wie viele Bilder Telegram schickt. Preset, Ordner und Anzahl der abgelegten Bilder stellst du im Hikvision-Modul unter „Klingel“ ein.

#### A: Klingel über den Anrufmonitor (Taste ruft eine Rufnummer an)

1. **Anrufmonitor einschalten** an der FRITZ!Box, an der die **Türsprechanlage** eingerichtet ist (z. B. 192.168.10.99, eine zweite Box als IP-Client). Dazu an einem Telefon, das **an dieser Box** angemeldet ist, `#96*5*` wählen und auflegen. Ein Telefon an einer anderen Box schaltet nur deren Anrufmonitor ein. Ist dort kein Telefon angemeldet, kurz ein DECT-Mobilteil oder ein analoges Telefon anschließen oder die FRITZ!App Fon mit dieser Box verbinden. Die Einstellung bleibt danach erhalten. Ausschalten geht mit `#96*4*`.
2. **Eigenen Client Socket anlegen:** Instanz hinzufügen › **Client Socket**, Name z. B. „Client Socket Klingel“, Host = IP der Box mit Türsprechanlage (z. B. `192.168.10.99`), Port `1012`, „Öffnen“ an. Danach Instanz hinzufügen › **Klingel**. Fragt Symcon nach der übergeordneten Instanz, diesen neuen Socket wählen. Später geht das in der Klingel-Instanz über **„Gateway ändern“**.
3. **Klingel-Instanz einstellen:**
   - **IP-Adresse** der Box mit Türsprechanlage (z. B. `192.168.10.99`). Das Modul hält seinen Socket damit auf dieser IP und Port 1012.
   - **Rufnummer(n) der Türsprechanlage:** die Nummer bei „Ausgehende Rufe über“ in den Einstellungen der Türsprechanlage (z. B. `03023125001`). Mehrere Nummern mit Komma trennen.
   - Haken **CALL** und **RING** an lassen, **Nebenstelle** leer lassen.
   - **Text: Klingel über Anrufmonitor**, z. B. `Klingel Eltern, {zeit}`.
   - **Nummer unbekannt?** (ab v1.9.21) Unten **„Einrichtung starten“** drücken und innerhalb von 10 Minuten klingeln. So lange zeigt „Letzter Eintrag Anrufmonitor“ jeden Anruf. Bei `CALL` ist die gesuchte Nummer das 4. Feld nach dem Datum, bei `RING` das 3. Danach speichert das Modul nur noch Zeilen der Türsprechanlage.
4. **Testen:** Die Klingeltaste drücken. In „Letzter Eintrag Anrufmonitor“ erscheint eine Zeile wie `08.12.26 10:47:00;CALL;1;11;03023125001;03023125002;SIP0;`, die Variable „Klingel“ wird kurz `true`, und die Bilder kommen in Telegram.
5. **Telefonierst du sonst auch über diese Rufnummer?** Dann löst jeder normale ausgehende Anruf ebenfalls Bilder aus. Trag in diesem Fall bei **Nebenstelle** das 3. Feld aus der `CALL`-Zeile der Türsprechanlage ein, im Beispiel oben `11`.

#### B: Klingel über Symcon als IP-Telefon (Taste ruft eine Rufgruppe an)

Symcon klingelt in der Rufgruppe einfach mit, nimmt aber nie ab. Deine Telefone und die FRITZ!App Fon (mit dem Bild der Türsprechanlage) bleiben wie bisher.

1. **IP-Telefon in der FRITZ!Box anlegen**, und zwar an der Box mit der Türsprechanlage: Telefonie › Telefoniegeräte › **Neues Gerät einrichten** › Telefon (mit und ohne Anrufbeantworter) › **LAN/WLAN (IP-Telefon)**, Name `Symcon`. **Benutzername** und **Kennwort** notieren. Bei den Rufnummern für ankommende Anrufe möglichst **keine** externe Nummer anhaken. Sonst klingelt Symcon auch bei normalen Anrufen und schickt Bilder.
2. **Rufgruppe erweitern:** In der Türsprechanlage bei der Taste auf **„Rufgruppe bearbeiten“** klicken und das Gerät **Symcon** hinzufügen.
3. **VoIP-Instanz in Symcon anlegen:** Instanz hinzufügen › **VoIP**.
   - **Server / Registrar:** IP der Box (z. B. `192.168.10.99`).
   - **Benutzername** und **Kennwort** aus Schritt 1.
   - **Standardaktion:** **„Keine“**, damit Symcon nie abnimmt.
   - Speichern. Die Instanz muss sich anmelden, in der FRITZ!Box steht das IP-Telefon dann als „registriert“.
4. **Verarbeitungsskript:** ein neues Skript anlegen und in der VoIP-Instanz als Verarbeitungsskript auswählen. `12345` durch die ID deiner Klingel-Instanz ersetzen:

   ```php
   <?php
   if ($_IPS['SENDER'] == 'VoIP' && $_IPS['EVENT'] == 'Incoming') {
       AKLG_Ring(12345);
   }
   ```

   Nutzt du auch den Alarmanruf über dieselbe VoIP-Instanz oder hast du zwei Wohnungen mit je einer Klingel, nimm stattdessen das Skript aus Abschnitt 6. Es macht beides und meldet nur die richtige Klingel (ab v1.9.6).

5. **Text: Klingel über Skript** in der Klingel-Instanz, z. B. `Klingel Max, {zeit}`.
6. **Testen:** die Taste drücken. Deine Telefone klingeln wie immer, die Bilder kommen mit deinem Text.

Hast du mehrere Rufgruppen-Tasten, die sich unterscheiden sollen, nimm für jede ein eigenes IP-Telefon und eine eigene VoIP-Instanz und schreib im Skript `AKLG_RingText(12345, 'eigener Text, {zeit}');`.

#### Texte

`{zeit}` wird durch die Uhrzeit ersetzt. Beide Texte stehen auch als Variable in der App („Text: Klingel über Anrufmonitor“, „Text: Klingel über Skript“). Die letzte Meldung zeigt „Letzte Klingel-Meldung“. Nach einem Klingeln gilt eine Sperrzeit (Standard 30 s), damit nicht doppelt Bilder kommen.

#### Wenn es nicht klappt

| Was du siehst | Ursache | Lösung |
| --- | --- | --- |
| Client Socket rot, Meldung „Verbindung verweigert“ (Code -32603) | Anrufmonitor an dieser Box aus | `#96*5*` an einem Telefon **dieser** Box wählen (Weg A, Schritt 1) |
| Klingel zeigt Fehler „Client Socket gehört auch zu einer anderen Instanz“ | Klingel hängt am Socket des FRITZ!Box-Moduls | eigenen Socket anlegen und über „Gateway ändern“ wählen (Weg A, Schritt 2). Den fremden Socket verstellt das Modul nicht. |
| Im Debug der Klingel (Käfer-Symbol) kommt beim Klingeln nichts | Socket zeigt auf die falsche Box | Socket muss auf die Box **mit der Türsprechanlage** zeigen |
| „Letzter Eintrag Anrufmonitor“ bleibt leer, kein Bild | Rufnummer passt nicht | „Einrichtung starten“ drücken, klingeln, Nummer aus „Letzter Eintrag Anrufmonitor“ übernehmen: bei `CALL` das 4. Feld, bei `RING` das 3. Feld |
| Eine Taste geht, die andere nicht | Taste ruft nur intern eine Rufgruppe an | Weg B |
| Knopf „Klingeln testen“ schickt kein Bild | Kamera oder Telegram | Alarmzentrale: Kameraanbindung „Hikvision-Modul“, Kamera ausgewählt, „beim Klingeln“ nicht auf „Nichts“, Knopf „Test-Nachricht senden“. Bei mehreren Wohnungen in der Klingel die Alarmzentrale eintragen |

### Anwesenheit
- **WLAN-Quelle:** „UniFi-Controller“ (ab v1.9) oder „FRITZ!Box“.
- **UniFi** (Bereich aufklappen): Adresse des Controllers, Port 11443, Anmeldung „API-Schlüssel“, Schlüssel einfügen, Site „default“, Abfrage alle 15 s. Haken **FRITZ!Box als Reserve** an lassen. **„Fingerabdruck speichern“** drücken (ab v1.9.21). Dann „Änderungen übernehmen“ und **UniFi jetzt testen**: Es zeigt, wie viele Geräte verbunden sind und welches Handy gefunden wurde.
- **FRITZ!Box** (Bereich aufklappen): **FRITZ!Box Hosts-Instanz** auswählen. Bei UniFi als Quelle ist das nur die Reserve: Sie zählt erst, wenn UniFi länger als 1 Minute nicht antwortet, und dann allein (nie gemischt).
- **Personen und Handys:**

| Person | Geofence „zuhause“ | Zählt zur Anwesenheit | Darf bedienen |
| --- | --- | --- | --- |
| Max | Variable aus EgiGeoZone | ja | ja |
| Frau | Variable aus EgiGeoZone | ja | ja |
| Sohn | Variable aus EgiGeoZone | ja | ja |
| Mutter | leer | nein | ja |
| Vater | leer | nein | ja |

- **Karenzzeit:** 10 Minuten.
- **Geofence** (ab v1.9): „Geofence nutzen“ an, **Überbrückung** z. B. 20 Minuten (0 = unbegrenzt), **Wartezeit nach Ankunft im Umfeld** 5 Minuten. Ist das Handy aus dem WLAN, meldet der Geofence aber „zuhause“, zählt die Person weiter als zuhause, längstens 20 Minuten ab dem Verschwinden aus dem WLAN. Danach entscheidet das WLAN allein, z. B. wenn du beim Nachbarn bist. Meldet der Geofence „weg“, gilt wie bisher nur die Karenzzeit. Ankommen geht immer nur über das WLAN, nie über den Geofence (außer bei Personen mit Erkennung „Nur Geofence“, ab v1.9.9, siehe 4c). Ab v1.9.10 überbrückt der Geofence **nicht** nach einem Ausfall der WLAN-Quelle: Fehlt ein Handy, wenn UniFi wieder Daten liefert, gilt die Person sofort als gegangen (Karenzzeit ab den letzten gültigen Daten).
- **Protokoll** (ab v1.8.7): Standard passt. Die Variable „Protokoll“ der Anwesenheit am besten in die App holen (oder im Browser-WebFront ansehen), dort siehst du jedes Kommen, Gehen und jeden WLAN-Aussetzer mit Sekunden.

### Alarmzentrale
- **Verknüpfungen:** die Anwesenheit, die Simulation und den **HomeMatic Socket** der RaspberryMatic auswählen.
  - Optional deine **Urlaubsvariable**. Ist sie `true`, wird statt Abwesend als Urlaub scharf geschaltet.
  - Optional deine **Jahreszeit-Variable** und die erlaubten Jahreszeiten für die Schlafzimmer-Ausnahme, z. B. `Sommer, Frühling`. Du kannst die Texte deines Profils oder die Zahlenwerte eintragen.
- **Melder:** je Kontakt die Variable `STATE` wählen.
  - Haustür: Art „Tür“, Haken „Verzögert“.
  - Alle Kontakte: Haken „Abwesend“ und „Nacht“.
  - Die beiden Schlafzimmer: zusätzlich unter „Rollladen“ die `LEVEL`-Variable des Rollladenaktors.
- **Taster:** z. B. `PRESS_LONG` des Tasters in der Diele mit „Unscharf / Quittieren“ und einen Taster im Schlafzimmer mit „Nacht scharf“. Hängt der Unscharf-Taster innen an der Haustür, unter „Taster mit Aktion Unscharf entschärft“ besser „Nur mit berechtigtem Handy im WLAN“ wählen (ab v1.9.5).
- **Zeiten:** Schwellwert Rollladen einstellen. Fahr den Rollladen auf Schlitz, lies den Wert von `LEVEL` ab und trag etwas mehr ein. Zeigt `LEVEL` zum Beispiel 0,12, also 12 %, nimmst du 15 %. Fährt dein Ereignis den Rollladen beim Öffnen des Fensters auf eine Lüftungsposition, reicht ab v1.9.14 die Einstellung „Lüften“ (Standard 30 s): Der Rollladen zählt so lange nach dem Hochfahren noch als unten. Bleibt der Rollladen nach dem Schließen auf der Lüftungsposition stehen (z. B. 20 %), stell den Schwellwert etwas darüber (z. B. 25 %), sonst gibt das nächste Öffnen Alarm.
- **Automatik:** Nacht ab / bis eintragen, bei Bedarf eigene Wochenendzeiten.
- **Licht:** Hinweislicht (z. B. Flur EG) und „Bei Alarm alle Lichter an“.
- **PIN (optional, ab v1.9.21):** ganz unten im Formular unter „PIN für die Visualisierung“. Empfohlen, wenn die App auf einem Wandtablett läuft oder mehrere Leute sie öffnen können. Bedienung siehe README, Abschnitt „So verhält sich die Anlage“.
- **Darstellung (ab v1.9.21):** „Einstellungen in der App zeigen“ ist bei neuen Instanzen aus. Willst du Zeiten und Schalter in der App ändern, Haken setzen.
- **Benachrichtigung:**
  - Kachel-Visualisierung auswählen.
  - Für Telegram Bot-Token und Chat-IDs eintragen, für Pushover App-Token und User-Key. Pushover ist optional: ohne Token bleibt es einfach aus.
  - Unter jedem Weg (App, Telegram, Pushover) stehen zwei Haken: **bei Alarm und Warnungen** und **bei Hinweisen**. Standard: beide an. Beispiel: Alarm per App und Pushover, Hinweise nur per Telegram. Dieselben Schalter gibt es in der App unter Einstellungen › Benachrichtigung.
  - Zum Schluss **Test-Nachricht senden** drücken.
- **Kamera-Preset je Melder (optional):** unter Melder in der Spalte „Kamera-Preset“ die Nummer des Hikvision-Presets eintragen, das den Melder zeigt (z. B. Wohnzimmerfenster 1, Schlafzimmerfenster 2, Haustür 3). 0 = Kamera nicht fahren.
- **Bilder bei Alarm (ab v1.9.15):** Spalte daneben. „Automatisch“ = Bilder nur bei Meldern mit Kamera-Preset und bei der Haustür (Verzögert). Fenster, die die Kamera nicht sieht (z. B. Kind), lässt du auf Preset 0. „Ja“ = immer Bilder (z. B. feste Kamera ohne Presets), „Nein“ = nie.
- **Verknüpfungen:** Kameraanbindung und Kamera auswählen (siehe „Kamera über das Hikvision-Modul“).
- **Melder:** Sabotage, Batterie und Funkverbindung überwachen, „Sabotage löst immer Alarm aus“ und „Beim Scharfschalten warnen“ sind standardmäßig an. „Batterie leer“ kommt ab v1.9.13 erst, wenn die Batterie 60 Minuten ununterbrochen leer meldet (einstellbar, 0 = sofort).
- **Alexa-Ansagen (optional):** die Echo-Instanzen aus Echo Remote 2 eintragen, auf denen angesagt werden soll (z. B. Flur und Wohnzimmer, besser nicht das Schlafzimmer). Lautstärke einmal am Echo oder in der Alexa-App einstellen, Texte bei Bedarf anpassen, dann **Ansage testen** drücken.

## 4a. Alexa-Sprachsteuerung (ab v1.9.2)

Scharf schalten per Sprache ohne Code, ausschalten nur mit **Sprachcode**. Den Code fragt Alexa selbst ab. Er bleibt bei Alexa und wird nie an Symcon geschickt. Das geht, weil die Alarmanlage für Alexa als **Schloss** erscheint, und Alexa schließt Schlösser nur mit Sprachcode auf.

1. In Symcon muss **Connect** laufen und der **Symcon-Skill** in der Alexa-App aktiviert sein (wie für deine anderen Geräte).
2. Konsole › Instanz **Alexa** (Amazon Alexa) öffnen › Liste **Schloss** › Hinzufügen: Name **„Alarmanlage“**, Variable = **Alarmanlage (Alexa)** der Alarmzentrale. Übernehmen.
3. Alexa-App › **Geräte** › „Geräte suchen“ (oder „Alexa, suche Geräte“). Das Schloss „Alarmanlage“ erscheint.
4. Alexa-App › Geräte › **Alarmanlage** › Einstellungen (Zahnrad) › **„Per Sprache entriegeln“** einschalten und einen **4-stelligen Sprachcode** festlegen. Ohne diesen Schritt lässt Alexa das Ausschalten gar nicht zu.
5. In der Alarmzentrale unter Einstellungen › **Alexa-Sprachsteuerung**: „Alexa schaltet scharf als“ (Standard: in der Nachtzeit Nacht, sonst Abwesend) und „Ausschalten per Alexa erlauben“ (Standard an). Ist in der Alarmzentrale eine **PIN** gesetzt (ab v1.9.21), sperrt sie auch das Ausschalten per Alexa. Soll der Sprachcode weiter genügen, im Formular „Auch dann per Alexa ausschalten …“ anhaken.

Sprachbefehle:
- „Alexa, schließe die Alarmanlage ab“ (oder „sperre die Alarmanlage“): scharf. Bei Abwesend läuft die normale Ausgangsverzögerung.
- „Alexa, schließe die Alarmanlage auf“ (oder „entsperre die Alarmanlage“): Alexa fragt nach dem Sprachcode, dann unscharf. Ein laufender Alarm wird damit quittiert.
- „Alexa, ist die Alarmanlage abgeschlossen?“: zeigt, ob scharf.

Hinweise: Nach drei falschen Codes schaltet Alexa „Per Sprache entriegeln“ ab, dann in der Alexa-App wieder einschalten. Jeder, der den Code kennt und am Echo spricht, kann entschärfen, auch durch ein gekipptes Fenster. Den Code also nicht laut sagen, wenn Fremde in der Nähe sind. Im Protokoll steht „Alexa: scharf schalten“ bzw. „Alexa: ausschalten (mit Sprach-PIN)“.

Probelauf: tagsüber „Alexa, schließe die Alarmanlage ab“ › Ausgangsverzögerung, dann Abwesend scharf. „Alexa, schließe die Alarmanlage auf“ › Code nennen › unscharf.

## 4b. Zwei Wohnungen / mehrere Instanzen (ab v1.9.6)

Für zwei getrennte Wohnungen (z. B. **Erdgeschoss** und **Keller** mit eigenem Eingang) legst du die Module einfach **je Wohnung einmal** an. Jede Wohnung ist dann eine eigene Alarmanlage: eigener Modus, eigene Eingangsverzögerung, eigener Alarm, eigenes Protokoll. Scharf im Keller heißt nicht scharf im Erdgeschoss.

**Aufbau im Objektbaum (Vorschlag):**

```
Alarmanlage
├── Erdgeschoss   (Kategorie)
│   ├── Alarmzentrale
│   ├── Anwesenheit
│   ├── Anwesenheitssimulation (optional)
│   └── Klingel (optional)
└── Keller        (Kategorie)
    ├── Alarmzentrale
    ├── Anwesenheit
    └── Klingel (optional)
```

Heißt die Instanz nur „Alarmzentrale“, nimmt das Modul den Namen der Kategorie darüber als Wohnungsnamen. Sicherer ist das Feld **Alarmzentrale › Mehrere Wohnungen › „Name der Wohnung in Mitteilungen“**, z. B. `Erdgeschoss` bzw. `Keller`.

**Schritt für Schritt für die zweite Wohnung:**

1. **Anwesenheit Keller** anlegen: dieselbe WLAN-Quelle (UniFi bzw. FRITZ!Box-Hosts) wie im Erdgeschoss, aber nur die Personen dieser Wohnung (Papa, Mama).
2. **Alarmzentrale Keller** anlegen und unter „Verknüpfungen“ die **Anwesenheit Keller** wählen. Eigene Melder (Kellertür als „Verzögert“, Kellerfenster), eigene Taster, eigenes **Hinweislicht**.
3. Optional **Simulation**, **Klingel** und eine Kamera (Hikvision-Modul) für den Keller. Simulation und Kamera in der Alarmzentrale Keller verknüpfen, in der Klingel die Alarmzentrale Keller eintragen.
4. **Mitteilungen:** Push-Visu, Telegram-Chats und Alarmanruf-Nummern je Wohnung eintragen. Wer beide Wohnungen mitbekommen soll, steht in beiden.
5. **App:** Jede Alarmzentrale als **Link** in die Visu hängen (nie eine Kopie anlegen).

**Was getrennt ist und was du teilen darfst:**

| Teil | Je Wohnung eigen | Gemeinsam erlaubt |
| --- | --- | --- |
| Melder, Taster, Hinweislicht | ja, Pflicht | nein: Störung „Auch in Alarmzentrale … eingetragen“ |
| Anwesenheit, Simulation | ja, Pflicht | nein: ebenfalls Störung |
| WLAN-Quelle (UniFi/FRITZ!Box) | | ja |
| Echo für Ansagen | Standard: jede Wohnung ihr eigener | ja, dann **gemeinsame Ansage** |
| Kamera | empfohlen | ja (Bildunterschrift nennt die Wohnung) |
| VoIP-Instanz (Anruf/Klingel) | | ja, mit dem Skript aus Abschnitt 6 |
| Telegram-Bot, Pushover, Push-Visu | | ja |

**Wohnungsname in Mitteilungen:** Sobald es zwei Alarmzentralen gibt, steht der Name vorn: „Keller: ALARM“, „Erdgeschoss: Alarmanlage scharf“, auch in Telegram, Pushover, unter Kamerabildern und am Anfang des Alarmanrufs („Keller. Achtung, Alarm! …“). Einstellbar unter **Mehrere Wohnungen › „Name voranstellen“**: Automatisch (Standard), Immer, Nie. Das Protokoll jeder Alarmzentrale gehört nur zu ihrer Wohnung und bleibt ohne Namen. In allen Texten (Ansagen, Anruftext) gibt es den Platzhalter **`{wohnung}`**, z. B. „Alarmanlage {wohnung} ist aus.“; dann wird nichts zusätzlich vorangestellt.

**Ansagen getrennt oder gemeinsam:**
- **Getrennt (Standard):** Jede Alarmzentrale trägt nur die Echos ihrer Wohnung ein. Die Ansagen kommen ohne Wohnungsnamen, nur dort.
- **Gemeinsam:** Tragt einen Echo (z. B. Echo Flur EG) in **beiden** Alarmzentralen ein. Dann sagt er beide Wohnungen an, jeweils mit Namen („Keller: Alarmanlage ist scharf …“). Sprechen beide gleichzeitig, wartet die zweite Ansage, bis die erste fertig ist (höchstens 10 s, Alarm-Ansagen warten nie). Die Lautstärke geht danach sicher auf den alten Wert zurück, auch wenn beide Wohnungen und die Simulation denselben Echo nutzen.

**Personen, die beide Wohnungen schalten dürfen (wichtig):**
Bedienen per **App, Alexa und Taster** geht für jeden, der Zugriff auf die App bzw. den Taster hat. Dafür muss niemand in der Personenliste stehen. Die Personenliste der Anwesenheit sagt etwas anderes: „Dieses Handy im WLAN heißt: Person ist **in dieser Wohnung** zuhause“. Da beide Wohnungen dasselbe WLAN haben, kann das Modul nicht unterscheiden, ob Papa unten oder oben ist. Wer in beiden Anwesenheiten mit „Darf bedienen“ steht,
- **blockiert in beiden Wohnungen das automatische Scharfschalten** (Papa ist zuhause im Keller, also wird das Erdgeschoss nie automatisch scharf, nur Push „Nicht scharf geschaltet“),
- und **gibt in beiden Wohnungen die Haustür frei**, wenn er nach Hause kommt.

Deshalb: **Jede Person nur in der Anwesenheit ihrer eigenen Wohnung eintragen.** Soll Papa das Erdgeschoss mitbedienen, gib ihm die Alarmzentrale Erdgeschoss in seiner App (Link) oder den Alexa-Sprachcode. Steht jemand trotzdem in beiden Listen mit „Darf bedienen“ oder „Zählt zur Anwesenheit“, schreibt die Anwesenheit beim Speichern einen Hinweis ins Protokoll und ins Formular.

**Richtig eintragen, kurz (ab v1.9.8 prüft das Modul es):**

| Person | Anwesenheit Erdgeschoss | Anwesenheit Keller |
|---|---|---|
| Max, Erika, Tim | Zählt zur Anwesenheit + Darf bedienen | nur „Nur Türfreigabe (Gast)“ |
| Papa, Mama | nur „Nur Türfreigabe (Gast)“ | Zählt zur Anwesenheit + Darf bedienen |

Stehen alle Personen einer Liste ohne „Zählt zur Anwesenheit“ oder als Gast, zeigt die Anwesenheit einzelne Personen als „Anwesend“, aber „Personen zuhause“ bleibt 0 und die Alarmzentrale schaltet automatisch scharf. Dann steht beim Speichern „ACHTUNG: In dieser Anwesenheit zählt niemand zur Anwesenheit“ im Protokoll.

**Türfreigabe für die Nachbarwohnung (ab v1.9.7):**
Papa oder Mama sollen die Haustür vom Erdgeschoss aufmachen dürfen (z. B. um ein Paket hineinzustellen), und umgekehrt ihr die Kellertür. Die Anlage bleibt dabei **scharf**, **„Ausgang Abwesend“ bleibt an** (deine Rollläden bleiben also wie gewohnt unten), und die Eltern blockieren kein automatisches Scharfschalten.

1. In der **Anwesenheit Erdgeschoss** Papa und Mama mit ihrer MAC-Adresse eintragen und nur **„Nur Türfreigabe (Gast)“** anhaken. „Zählt zur Anwesenheit“ und „Darf bedienen“ werden dann nicht beachtet (kein Hinweis „steht auch in …“ mehr).
2. In der **Anwesenheit Keller** genauso die Personen aus dem Erdgeschoss mit „Nur Türfreigabe (Gast)“.
3. In beiden Alarmzentralen unter **„Türfreigabe für Gäste (andere Wohnung)“** einstellen (Standard passt meistens):
   - **Türfreigabe für Gäste**: an.
   - **Der Gast gibt die Haustür frei**:
     - *Wenn sein Handy im Ankunftsfenster ins WLAN kam, sonst per Knopf* (**empfohlen**). Hintergrund: Das WLAN ist für beide Wohnungen dasselbe. Ist Papas Handy seit Stunden im WLAN, sitzt er unten in seiner Wohnung, das sagt nichts darüber, ob er gerade an eurer Tür steht. Automatisch frei ist die Tür deshalb nur, wenn er gerade erst nach Hause gekommen ist (Ankunftsfenster, Standard 5 min), z. B. weil er das Paket gleich mit hochbringt. In allen anderen Fällen tippt er in der App auf **„Haustür freigeben“** (vorher oder während die Eingangsverzögerung läuft).
     - *Immer, solange sein Handy im WLAN ist*: bequemer, aber dann löst eure Haustür **nie** aus, solange die Eltern zuhause sind, auch nicht bei einem Einbrecher.
   - **Haustür danach frei für** (Standard 5 min): In dieser Zeit darf die Haustür beliebig oft auf- und zugehen (rein, Paket abstellen, raus).
   - **Auch im Urlaubsmodus** (Standard an): Gerade im Urlaub nehmen die Nachbarn Pakete an.
4. Den Eltern die Alarmzentrale Erdgeschoss als **Link** in ihre App hängen, damit sie den Knopf **„Haustür freigeben (bleibt scharf)“** haben (er liegt direkt an der Alarmzentrale, neben „Quittieren“). Wichtig: **nicht „Quittieren“** drücken lassen, das entschärft die Anlage und schaltet „Ausgang Abwesend“ aus.

So wirkt es:
- Freigegeben wird **nur die Haustür** (Melder mit „Verzögert“). Alle Fenster und andere Türen bleiben scharf und lösen wie gewohnt sofort aus.
- Läuft gerade die Eingangsverzögerung, endet sie: Hinweislicht aus, Countdown weg, Zustand wieder „Abwesend scharf“ (bzw. Nacht/Urlaub).
- Kommt jemand aus der eigenen Wohnung (z. B. du) während einer Türfreigabe nach Hause, wird wie immer entschärft.
- Die Simulation läuft weiter, das Hikvision-Modul macht wie gewohnt seine Haustür-Bilder.
- Protokoll: „Türfreigabe durch Papa (zu Gast, WLAN): Haustür frei bis 10:35, Abwesend scharf bleibt“ bzw. „Türfreigabe (App, Gast im WLAN: Papa, Mama): …“. Dazu ein Hinweis aufs Handy „Papa (zu Gast) hat Haustür geöffnet. Anlage bleibt scharf.“ Kommen und Gehen der Gäste steht nur im Protokoll der Anwesenheit (mit „nur Türfreigabe“), nicht in der Alarmzentrale.
- Der Knopf wird abgelehnt, wenn gerade ein Alarm läuft (dann „Quittieren“), wenn die Türfreigabe aus ist oder im Urlaub abgeschaltet.
- „Trotzdem scharf schalten“ markiert Gäste-Handys nicht als vergessen.

**Geofence:** Die erste Anwesenheit nutzt `/hook/alarmanlage-geo`, die zweite bekommt automatisch `/hook/alarmanlage-geo-<ID>` (steht im Formular unter Geofence). In der EgiGeoZone-App der Eltern die Adresse der Keller-Anwesenheit eintragen. Eigene Namen gehen auch (Feld „Name des WebHooks“, z. B. `alarmanlage-geo-kg`).

**Klingel bei zwei Wohnungen (eine Türsprechanlage, zwei Tasten):**
- **Klingel Erdgeschoss** (Taste Max über Rufgruppe, Weg B): Feld „Rufnummer(n)“ **leer**, dafür **VoIP-Instanz** wählen. **Alarmzentrale Erdgeschoss** eintragen.
- **Klingel Keller** (Taste Eltern über Anrufmonitor, Weg A): Rufnummer, über die die Türsprechanlage nach draußen wählt (z. B. `03023125001`), **Alarmzentrale Keller** wählen. Beide Klingeln dürfen am selben Client Socket hängen.
- Das VoIP-Abarbeitungsskript aus **Abschnitt 6** nehmen (`AKLG_VoIPRing`). Das alte Skript mit `AKLG_Ring` würde beide Klingeln melden.
- Klingeln steht nur im Protokoll der eigenen Wohnung; Bilder bekommen den Wohnungsnamen („Erdgeschoss: Klingel Max, 07:12“).

**Alexa-Sprachsteuerung:** Je Wohnung ein eigenes Schloss in der Alexa-Instanz mit eigenem Namen, z. B. „Alarmanlage Erdgeschoss“ und „Alarmanlage Keller“, jeweils mit der Variable **Alarmanlage (Alexa)** der passenden Alarmzentrale.

**Probelauf zwei Wohnungen:**

| # | Test | Erwartet |
| --- | --- | --- |
| 1 | Keller: Modus Abwesend | nach 60 s „Keller: Alarmanlage scharf“; Erdgeschoss bleibt unscharf |
| 2 | Erdgeschoss: Haustür öffnen | nichts im Keller |
| 3 | Keller: Kellertür öffnen | nur das Hinweislicht im Keller blinkt, Push „Keller: Kellertür geöffnet“ |
| 4 | Keller: Quittieren | Keller unscharf, Erdgeschoss unverändert |
| 5 | Taste Eltern an der Türsprechanlage | Klingel Keller meldet, Protokoll Keller |
| 6 | Taste Max | Klingel Erdgeschoss meldet, Bild „Erdgeschoss: …“ |
| 7 | Beide Alarmzentralen: Störung | „Störung Details“ leer (keine geteilten Melder) |
| 8 | Erdgeschoss Abwesend scharf, Papas Handy im WLAN: Haustür öffnen | Eingangsverzögerung startet (Papa war schon lange zuhause) |
| 9 | Papa tippt „Haustür freigeben“ | Countdown weg, „Abwesend scharf“ bleibt, „Ausgang Abwesend“ bleibt an, Rollläden bleiben unten |
| 10 | Haustür innerhalb von 5 min nochmal auf und zu | kein Countdown, Protokoll „Türfreigabe bis …“ |
| 11 | Wohnzimmerfenster öffnen (während Türfreigabe) | sofort Alarm (nur die Haustür ist frei) |
| 12 | Umgekehrt: Keller Abwesend, du öffnest die Kellertür und tippst „Haustür freigeben“ | Keller bleibt scharf |

## 4c. Bei Ankunft automatisch entschärfen und Erkennung je Person (ab v1.9.9)

### Bei Ankunft automatisch entschärfen
Alarmzentrale › Scharfschalten (bzw. App › Einstellungen › Scharfschalten): **„Bei Ankunft automatisch entschärfen“**, ab v1.9.21 Standard **aus**.

Steht die Anlage auf **Abwesend scharf** und kommt das Handy einer Person mit **„Zählt zur Anwesenheit“** frisch ins WLAN **und** meldet ihr Geofence „zuhause“ betreten, beides innerhalb des Ankunftsfensters (Standard 5 min), wird die Anlage **sofort unscharf, ohne dass eine Tür geöffnet wird**. Die Reihenfolge ist egal. Die Geofence-Meldung muss mit dem eigenen Schlüssel der Person kommen (oder aus ihrer Geofence-Variable), die alte gemeinsame Anmeldung zählt dafür nicht. Protokoll „Unscharf (Ankunft: Mama)“, Mitteilung „Mama ist zuhause, Anlage unscharf.“, Unscharf-Ansage wie gewohnt, „Ausgang Abwesend“ geht aus.

Entschärft wird **nicht**:
| Fall | Was passiert |
| --- | --- |
| nur WLAN-Ankunft, keine aktuelle Geofence-Meldung (ab v1.9.21) | bleibt scharf, Protokoll „im WLAN, aber keine aktuelle Geofence-Meldung“ mit Grund, nach dem Ankunftsfenster Mitteilung „Noch scharf“ (ab v2.0.4). Ausnahme: Hat ein Gast gerade die Haustür geöffnet, wird entschärft |
| nur Geofence, auch bei Personen mit „Nur Geofence“ (ab v1.9.21) | bleibt scharf, Protokoll |
| Urlaub scharf | bleibt scharf, Protokoll + Hinweis „Urlaub bleibt scharf“ |
| Nacht scharf | nichts (nachts ist ohnehin jemand zuhause) |
| Gastmodus an | bleibt scharf, Protokoll |
| Alarm läuft | Alarm läuft weiter, Warnung „bitte Quittieren antippen“ (Alarm wird nie still beendet) |
| Gast („Nur Türfreigabe“), Person ohne „Zählt zur Anwesenheit“ (z. B. Mutter/Vater im EG) | nichts |
| Handy als „zuhause vergessen“ markiert („Trotzdem scharf“) | nichts, bis es einmal weg war und neu ankommt |
| keine frische Ankunft (z. B. nach Neustart oder neu eingetragener Person, Handy schon im WLAN) | bleibt scharf, Protokoll |

- Läuft gerade die **Eingangsverzögerung** (Abwesend), entschärft die Ankunft von WLAN und Geofence sofort. Kommt nur das WLAN, gilt die normale Regel „Haustür + Handy“.
- Es zählt nur die **eigene** Anwesenheit-Instanz: Mama/Papa entschärfen den Keller, nicht das Erdgeschoss (dort sind sie „Nur Türfreigabe“).
- **Nachteil:** Wer das entsperrte Handy einer Bewohnerin hat, bringt beide Merkmale mit und entschärft. Wer das nicht will, lässt die Einstellung aus; dann gilt Haustür + Handy.
- **Nach dem Update auf v1.9.21** bleibt eine bestehende Einstellung so, wie sie war. Stand sie auf „an“, bleibt sie an, verlangt jetzt aber beide Meldungen.

### Erkennung je Person
Anwesenheit › Personenliste, neue Spalte **„Erkennung“**:
| Auswahl | Bedeutung |
| --- | --- |
| **WLAN mit Geofence** (Standard, wie bisher) | zuhause über das WLAN; ein eingetragener Geofence überbrückt nur WLAN-Lücken und meldet „im Umfeld“ |
| **Nur WLAN** | Geofence dieser Person wird ignoriert |
| **Nur Geofence (ohne WLAN)** | zuhause/weg allein nach Geofence-Variable bzw. Geofence-WebHook; WLAN egal, MAC darf leer bleiben; gilt auch, wenn „Geofence nutzen“ aus ist |

Bestehende Einträge stehen automatisch auf „WLAN mit Geofence“, es ändert sich nichts.

Bei „Nur Geofence“ gilt die Karenzzeit auch für den Geofence („weg“ erst nach z. B. 10 min). Alle Geofence-Wechsel stehen im Anwesenheitsprotokoll (Kategorie Geofence), Ankunft als „Frau angekommen (Geofence „zuhause“ betreten, ohne WLAN)“.

**Achtung:** Ein Geofence ist nur auf etwa **100 m** genau und **trennt die beiden Wohnungen nicht**. Wer „Nur Geofence“ hat und zur Anwesenheit zählt, macht die Wohnung „bewohnt“ (keine Scharf-Automatik), sobald er in die Nähe kommt, auch beim Vorbeifahren oder beim Nachbarn. Entschärft wird dadurch ab v1.9.21 nichts mehr: Diese Person muss quittieren. Und ohne Netz am Handy kommt die Geofence-Meldung zu spät oder gar nicht. Empfehlung: „Nur Geofence“ nur für jemanden, dessen Handy im WLAN unzuverlässig ist.

### Probelauf
| # | Test | Erwartet |
| --- | --- | --- |
| 1 | Einstellung an, Keller Abwesend scharf, Mama kommt wirklich nach Hause (Geofence und WLAN) | Keller „Unscharf (Ankunft: Mama)“, Push; Erdgeschoss bleibt scharf |
| 2 | Einstellung an, Erdgeschoss Abwesend scharf, Max schaltet nur das WLAN 15 min aus und wieder ein | bleibt scharf, Protokoll „im WLAN, aber keine aktuelle Geofence-Meldung“ |
| 3 | Urlaub scharf, Handy kommt | bleibt Urlaub scharf |
| 4 | Einstellung aus, Handy kommt | bleibt scharf, Haustür + Handy entschärft wie bisher |

## 5. Einstellungen in der App

Jede Instanz legt zusätzlich Einstellungs-Variablen an, z. B. Karenzzeit, Ein- und Ausgangsverzögerung, Nachtzeiten, Rollladen-Schwellwert, Sperre, Alarmwege, Hinweislicht und Automatik. In der Alarmzentrale liegen sie ab v1.7 im Ordner **Einstellungen** mit Unterordnern (Scharfschalten, Nacht, Überwachung & Licht, Benachrichtigung, Alarmanruf, Alexa-Ansagen, Ansagetexte). Status, Ausgänge und Protokoll haben eigene Ordner. In der App wird jeder Ordner zu einer Kachel.

Ab v1.9.21 ist der Ordner **Einstellungen** bei neuen Instanzen der Alarmzentrale in der App ausgeblendet (Formular › Darstellung › „Einstellungen in der App zeigen“). Rufnummern lassen sich nur noch im Formular ändern.

- Ein Wert aus der App hat Vorrang.
- Änderst du später den Wert im Formular und speicherst, wird der Formularwert übernommen.
- Die Liste aller Variablen steht in der README unter „Einstellungen über Variablen“.

## 6. Alarmanruf einrichten (ab v1.6)

Die Alarmzentrale ruft selbst an. Du brauchst eine **VoIP-Instanz** (IP-Telefon an der FRITZ!Box) und eine **Text-to-Speech-Instanz**.

1. **VoIP-Instanz:** Du hast schon eine für die Klingel (Taste 11). Die kannst du mitbenutzen. Sie muss an einer FRITZ!Box angemeldet sein, die nach draußen telefonieren darf (Internet-Rufnummer).
   - Alternativ eine zweite VoIP-Instanz als eigenes IP-Telefon anlegen (FRITZ!Box › Telefonie › Telefoniegeräte › Neues Gerät › Telefon (mit und ohne Anrufbeantworter) › LAN/WLAN (IP-Telefon)). Benutzername und Kennwort in der Instanz eintragen.
   - Im IP-Telefon der FRITZ!Box **„Ausgehende Anrufe“** auf die gewünschte Rufnummer stellen. Eingehende Anrufe für dieses Telefon kannst du abschalten.
2. **Text-to-Speech-Instanz** anlegen (Objektbaum › Instanz hinzufügen › „Text to Speech“, Windows-Stimme Deutsch).
3. **Abarbeitungsskript der VoIP-Instanz** (Standardaktion „Kein(e)“): ein Skript mit diesem Inhalt anlegen und in der VoIP-Instanz unter **Abarbeitungsskript** auswählen. Es ersetzt das Skript aus dem Klingel-Abschnitt (Weg B) und findet Klingel und Alarmzentrale selbst, du musst keine IDs eintragen:

```php
<?php
// Abarbeitungsskript der VoIP-Instanz: Klingel + Alarmanruf (ab v1.9.6 auch für zwei Wohnungen)
if ($_IPS['SENDER'] != 'VoIP') {
    return;
}
$voip = (int) $_IPS['INSTANCE'];
if ($_IPS['EVENT'] == 'Incoming') {
    // Meldet nur die Klingel, bei der diese VoIP-Instanz eingetragen ist (bei nur einer Klingel: die eine)
    foreach (IPS_GetInstanceListByModuleID('{CD23C559-729E-44C1-A6DB-2C69C34EEE19}') as $id) {
        AKLG_VoIPRing($id, $voip);
    }
}
// Taste 1 usw. nur an die Alarmzentrale(n), die über diese VoIP-Instanz anrufen
foreach (IPS_GetInstanceListByModuleID('{C84C57CF-6DD8-43D0-9B4E-DDB2B2D12434}') as $id) {
    if ((int) IPS_GetProperty($id, 'CallVoIP') == $voip) {
        ALARM_VoIPEvent($id, (string) $_IPS['EVENT'], (int) ($_IPS['CONNECTION'] ?? -1), (string) ($_IPS['DATA'] ?? ''));
    }
}
```

   Ohne dieses Skript hört die Anlage die Taste 1 nicht, und der Anruf geht weiter bis zum Ende der Kette. Wird das Skript gelöscht, steht im Meldungen-Log „Skript #… existiert nicht“, und der Testanruf meldet das im Popup (ab v1.6.1).
4. **Alarmzentrale › Alarmanruf:** VoIP-Instanz, Text-to-Speech-Instanz und Zielnummern eintragen, z. B. `Max 0171 1234567, Frau 0160 7654321`.
5. **Ausgehende Rufnummer wählen (optional):** **Keine Rufnummer eintragen**, nur den Code. In der FRITZ!Box unter Telefonie › Eigene Rufnummern steht in der Spalte **„Vorwahl“** je Nummer ein Code, z. B. `*122#`. Diesen Code ins Feld „Ausgehende Rufnummer“ eintragen. Leer = die Nummer aus Schritt 1. Gilt die Liste der Box, an der das IP-Telefon angemeldet ist.
6. **Testanruf** klicken. Dein Handy klingelt, du hörst „TEST“ und den Text. Taste 1 drücken, es wird aufgelegt. Im Protokoll steht „Alarmanruf bestätigt“.
7. **Dein bisheriges Anruf-Ereignis** auf „Ausgang Alarmanruf“ deaktivieren, sonst wird doppelt angerufen.

| Problem | Lösung |
| --- | --- |
| „Keine VoIP-Instanz ausgewählt“ | VoIP-Instanz im Formular wählen |
| Meldungen-Log: „Fehler beim Verarbeiten von Ereignis (…): Skript #… existiert nicht“ | Abarbeitungsskript der VoIP-Instanz wurde gelöscht. Neu anlegen (Schritt 3) und in der VoIP-Instanz auswählen |
| Protokoll: „abgelehnt oder besetzt“ direkt nach dem Wählen | FRITZ!Box lässt das IP-Telefon nicht nach draußen: „Ausgehende Anrufe“ im IP-Telefon prüfen, Vorwahl-Code prüfen, Nummer mit Ortsvorwahl eintragen |
| Es klingelt nicht | VoIP-Instanz Status prüfen (angemeldet?). Darf das IP-Telefon nach draußen telefonieren? Vorwahl-Code richtig? |
| Falsche Nummer wird angezeigt | „Ausgehende Anrufe“ im IP-Telefon der FRITZ!Box oder Vorwahl-Code prüfen |
| Taste 1 beendet nichts | Zeile `ALARM_VoIPEvent` im Verarbeitungsskript fehlt. Im Debug der VoIP-Instanz siehst du, ob die Taste ankommt |
| Stille statt Ansage | Text-to-Speech-Instanz gewählt und **aktiv** (eine deutsche Stimme eingestellt)? Im Protokoll nach „Ansage“ schauen |

## 7. Deine eigenen Skripte: Rollläden (und eigener Anruf)

Leg je ein **ausgelöstes Ereignis** an.

**Eigener Anruf (nur falls du nicht den eingebauten nimmst):** Ereignis auf **Ausgang Alarmanruf**, Auslöser „bei Änderung“ auf `true`. Mit dem Schalter **„Alarmanruf“** (Ordner Einstellungen › Alarmanruf oder im Formular) schaltest du den Anruf ein und aus. Als Aktion dein Skript mit dem FRITZ!Box-Anruf. Den Grund liest du so:

```php
$grund = GetValue(ALARM_GetVariableID(12345, 'Ausloesegrund')); // 12345 = ID der Alarmzentrale
```

**Rollläden:** Ab v1.9.12 geht das auch ohne eigenes Skript, siehe 7a. Wer sein eigenes Ereignis behält: Ereignis auf **Ausgang Abwesend**, bei `true` fahren die Rollläden runter.

## 7a. Rollläden bei Abwesend: nach Ankunft wieder hoch (ab v1.9.12)

Bisher fuhren die Rollläden bei Abwesend runter (dein Ereignis am Ausgang „Abwesend“) und blieben nach der Heimkehr unten. Jetzt fährt die Alarmzentrale sie wieder hoch, aber nur, wenn sie laut Tag/Nacht und Wochenplan oben wären.

Alarmzentrale › Formular › **„Rollläden bei Abwesend“**:

1. **Rollläden:** dieselben Rollläden eintragen, die dein Ereignis bei Abwesend schließt, jeweils die Variable `LEVEL` des Rollladenaktors (Name optional).
2. **„es ist Tag“:** deine Tag-Variable wählen (true = Tag).
3. **Wochenplan:** dein Wochenplan-Ereignis wählen. Hoch geht es nur, wenn die gerade gültige Aktion „oben“ bedeutet. Welche Aktionsnamen das sind, steht im Feld darunter (Standard `hoch, oben, auf, offen, Tag`, Teil des Namens genügt, z. B. „Rollladen hoch“). Statt eines Wochenplans geht auch eine Bool-Variable (true = oben).
4. **„Nach Ankunft bzw. Entschärfen hochfahren“** (Standard an) und „Hochfahren auf“ (Standard 100 %).

Wann fahren sie hoch? Beim Entschärfen aus Abwesend oder Urlaub, egal ob automatisch bei Ankunft, per App, Taster oder Alexa. Alle verknüpften Bedingungen müssen „oben“ sagen: Tag-Variable an **und** Wochenplan auf „hoch“. Ist nichts verknüpft, fahren sie nur außerhalb der Nachtzeit der Alarmanlage hoch. Rollläden, die schon oben sind, werden nicht angefahren. Abwesend → Nacht fährt nichts hoch. Jede Entscheidung steht im Protokoll (Kategorie „Rollladen“), z. B. „Rollläden bleiben unten: Wochenplan steht auf „Rollladen runter““.

**Optional auch das Schließen im Modul:** Schalter **„Bei Abwesend scharf selbst schließen“** (Standard aus) und „Schließen auf“ (Standard 0 %). Dann kannst du dein eigenes Ereignis am Ausgang „Abwesend“ löschen, und Runter und Hoch laufen über dieselbe Liste. Lässt du ihn aus, schließt weiter dein Ereignis.

Die Schalter und Prozentwerte liegen auch als Variablen unter Einstellungen › „Rollläden bei Abwesend“.

## 8. In die App bringen

Leg die Instanz **Alarmzentrale** in deiner Kachel-Visualisierung an. Wichtig sind diese Variablen:

- **Modus:** Unscharf, Abwesend, Nacht, Urlaub.
- **Zustand** und **Countdown**.
- **Trotzdem scharf schalten** und **Quittieren**.
- **PIN eingeben**, wenn du eine PIN gesetzt hast (ab v1.9.21): Knopf antippen, dann PIN eingeben. Die PIN allein quittiert.
- **Gastmodus:** sperrt die Automatik, solange Gäste ohne erfasstes Handy da sind. Den Nacht-Zeitplan sperrt er nur, wenn „Gastmodus sperrt auch Nacht-Zeitplan“ an ist (ab v1.9.5).
- Die Ordner **Status** (Offene Melder, Gesperrte Melder, Störung, Letztes Ereignis …), **Ausgänge**, **Protokoll** und **Einstellungen** erscheinen als eigene Kacheln (ab v1.7).

Push-Nachrichten öffnen beim Antippen die Alarmzentrale. Ein anderes Ziel kannst du unter „Beim Antippen öffnen“ wählen.

## 9. Probelauf (bitte einmal komplett durchspielen)

| # | Test | Erwartet |
| --- | --- | --- |
| 1 | App: Modus Nacht, Küchenfenster öffnen | Alarm, Ausgang Alarm und Ausgang Alarmanruf `true`, dein Anruf startet, Push |
| 2 | Taster Diele lang drücken | Unscharf, Ausgang Alarm `false` |
| 3 | Nacht, Schlafzimmer-Rollladen auf Schlitz, Fenster öffnen | kein Alarm |
| 4 | Rollladen später hochfahren, Fenster bleibt offen | Hinweis „Rollladen oben“, kein Alarm |
| 4a | Nacht, Rollladen unten, Fenster öffnen, dein Ereignis fährt den Rollladen auf 20 % | kein Alarm, keine Mitteilung, Protokoll „wird gelüftet“ |
| 5 | Fenster schließen, erneut öffnen | Alarm |
| 6 | Nacht, Haustür öffnen, nichts tun | Countdown 30 s, Flurlicht blinkt, danach Alarm |
| 7 | Nacht, „Frau“ schaltet das WLAN am Handy 15 min aus, dann wieder ein, danach Haustür öffnen | kein Countdown, Push „Frau ist zuhause“ |
| 8 | Alle verlassen das Haus | nach 10 min Ausgangsverzögerung, dann Abwesend scharf, Rollläden fahren |
| 9 | Ein Handy zuhause lassen und gehen | Hinweis, „Trotzdem scharf schalten“ in der App schaltet scharf |
| 10 | Urlaub mit offenem Fenster wählen | abgelehnt mit Push |
| 11 | Batterie eines Kontakts entnehmen | Störung (Sabotage bzw. nicht erreichbar) |
| 12 | Test-Nachricht senden | Push, Telegram und Pushover kommen an |
| 13 | In der App Einstellungen › Scharfschalten › „Eingangsverzögerung“ auf 10 s, Nacht, Haustür öffnen | Alarm nach 10 s |
| 14 | Jahreszeit auf Winter, Nacht, Schlafzimmer-Rollladen auf Schlitz, Fenster öffnen | Alarm (Ausnahme gilt nur in den erlaubten Jahreszeiten) |
| 15 | Urlaubsvariable auf `true`, alle gehen | Urlaub scharf statt Abwesend |
| 16 | Alarmzentrale: Knopf „Ansage testen“ | Echos sagen „Test der Alarmanlage“ in der am Echo eingestellten Lautstärke |
| 17 | App: Modus Abwesend | Ansage „wird in 60 Sekunden scharf“, nach Ablauf „ist scharf, Modus Abwesend“ |
| 18 | Simulation: Beginn testweise auf jetzt, Musik und Hund an | Musik startet nach einigen Minuten, ab und zu bellt ein Echo; beim Stoppen Musik aus |
| 19 | Klingel: Knopf „Klingeln testen“ drücken | Klingel-Bilder kommen in Telegram an |
| 20 | Abwesend scharf, Haustür öffnen | Kamera fährt auf Haustür, Video und Bilder im Ordner, 5 Bilder in Telegram |
| 21 | Unscharf, Deckel eines Kontakts abnehmen (Sabotage) | Alarm, Anruf, Kamerabilder nur bei Meldern im Blick der Kamera |
| 22 | Batterie eines Kontakts entnehmen, dann Nacht wählen | Push „Scharf trotz Störung“ |
| 23 | An der Haustür klingeln | Kamera fährt aufs Klingel-Preset, 5 Bilder mit Abstand in Telegram |
| 24 | Hikvision-Modul: „Haustür: bei jedem Öffnen Bilder ablegen“ an, Haustür öffnen (unscharf) | Bilder im Haustür-Ordner, kein Telegram |
| 25 | Hikvision-Modul: Klingel-Ordner eintragen, klingeln | Bilder in Telegram und im Klingel-Ordner |
| 26 | Abwesend scharf, Haustür öffnen, in der Eingangsverzögerung Symcon-Dienst neu starten | Nach dem Start läuft der Countdown mit Restzeit weiter, danach Alarm (oder vorher quittieren) |
| 27 | Netzwerkkabel der FRITZ!Box zum Internet ziehen, 5 min warten | Störung „Internet nicht erreichbar“ im Protokoll |
| 28 | Abwesend scharf, Haustür öffnen | Telegram-Nachricht „Haustür geöffnet“ kommt mit Ton |

**Version 2.0.13: Keine doppelte Ansage nach einer Zeitüberschreitung.** Nach dem Update ist nichts einzustellen. Wichtig: Entweder die Lautsprechergruppe **oder** die einzelnen Echos eintragen. Steht ein Echo einzeln und zusätzlich in der Gruppe, spricht er doppelt.

**Version 2.0.12: Ansagen ohne Lautstärke-Befehle.** Nach dem Update die Lautstärke an jedem Ansage-Echo einmal einstellen (am Gerät oder in der Alexa-App). Sie gilt dann auch für die Alarm-Ansage. Soll der Alarm lauter sein: Alarmzentrale › Alexa-Ansagen › „Lautstärke mitschicken“ auf „Nur bei Alarm“.

**Version 2.0.11: Alexa-Ansagen mit weniger Anfragen an Amazon.** Nach dem Update ist nichts einzustellen. Alle Ansage-Echos bekommen die Ansage in einer gemeinsamen Anfrage. Lehnt Amazon trotzdem ab („429“), steht im Protokoll „verschoben, neuer Versuch in … s“. Kommt das weiter oft vor: eigene Skripte und Ereignisse prüfen, die Echo Remote nutzen, sie zählen für dasselbe Amazon-Konto mit.

**Version 2.0.10: Weniger Wiederholungen im Protokoll.** Nach dem Update ist nichts einzustellen.

**Version 2.0.9: Falsches „Zone verlassen“ wird zurückgenommen.** Nach dem Update ist nichts einzustellen. Bleibt das Handy nach „Zone verlassen“ 10 min durchgehend im WLAN, steht im Protokoll „zurückgenommen“, und „im Umfeld“ geht wieder an. Kommt das oft vor: Standort- und Akku-Einstellungen der App prüfen.

**Version 2.0.8: Einheitliche Schrift im Protokoll, Hinweis nur einmal.** Nach dem Update ist nichts einzustellen.

**Version 2.0.7: Formular und Regler zeigen denselben Wert.** Nach dem Update gilt weiter der Wert, der bisher wirksam war (der Regler). Er steht nach einigen Sekunden auch im Formular. Bitte die Zeiten im Formular einmal ansehen und bei Bedarf ändern, danach „Übernehmen“.

**Version 2.0.6: „… im Umfeld“ als Geofence-Variable eingetragen.** Diese Variable schreibt das Modul selbst. Ist sie in der Spalte „Geofence-Variable“ eingetragen, wird der Eintrag jetzt nicht beachtet, und das Protokoll weist beim Übernehmen darauf hin. Empfohlen: Spalte leeren.

**Version 2.0.5: Gehen wird trotz alter Geofence-Variable erkannt.** Nach dem Update ist nichts einzustellen. Empfohlen: Anwesenheit › Personenliste › Spalte „Geofence-Variable“ bei allen leeren, deren App direkt an die Anwesenheit meldet. Probe: weggehen, nach „Zone verlassen“ und WLAN weg steht nach der Karenzzeit „gegangen“ im Protokoll, ohne „Geofence meldet zuhause“.

**Version 2.0.4: Bewohner kommt mit einem Gast nach Hause.** Nach dem Update ist nichts einzustellen. Probe: Keller Abwesend scharf, Max (Gast) öffnet die Kellertür, Mama kommt innerhalb der Türfreigabe ins WLAN: Keller wird unscharf. Bleibt die Anlage nach einer Ankunft scharf, kommt „Noch scharf“ als Mitteilung, und das Protokoll nennt den Grund.

**Version 2.0.3: Batteriemonitor statt eigener Batterieprüfung.** Hilft, wenn „Batterie leer“ kommt, obwohl die CCU nichts meldet. Voraussetzung: Bibliothek „Meldezentrale“ mit einer Instanz „Batteriemonitor“. Nach dem Update:

1. Alarmzentrale öffnen › **Melder** › Feld **„Batteriemonitor“**: die Instanz auswählen, Übernehmen. Bei mehreren Wohnungen in jeder Alarmzentrale dieselbe Instanz wählen.
2. Unten **„Batterien jetzt prüfen“** drücken. Je Melder stehen dort das Ergebnis des Batteriemonitors und der Wert der Symcon-Variable. Steht beim Melder „Batteriemonitor: OK“ und „Symcon-Variable … schwach“, war die Variable die Ursache der Fehlmeldung.
3. Zurück zur eigenen Prüfung: Feld leeren, Übernehmen.

**Version 2.0.2: Standort im Protokoll der Anwesenheit.** Jeder Geo-Aufruf nennt den gemeldeten Standort und seine Genauigkeit. Nach dem Update:

1. Anwesenheit öffnen › **Geofence-Adressen je Person**: Adressen kopieren und in EgiGeoZone neu eintragen (Schlüssel bleibt gleich).
2. Beim nächsten „betreten“ oder „verlassen“ steht der Standort im Protokoll. Steht dort „Mitte der Zone laut App“, hat die App nur den Mittelpunkt der Zone geschickt: Dann ist in der App das Feld für Fhem/Geofancy ausgefüllt. Dort leeren und die beiden Adressen für Betreten und Verlassen benutzen.
3. Nicht gewünscht: Haken **Geofence › „Gemeldeten Standort ins Protokoll schreiben“** aus. Schon geschriebene Einträge löscht „Protokoll leeren“.
4. **Archiv:** Anwesenheit, WLAN und Geofence je Person werden ab jetzt mitgeschrieben (neu: Variable „… im WLAN“). Verlauf: Variable im Objektbaum öffnen, Graph. Nicht gewünscht: Anwesenheit › **Protokoll**, Haken „… im Archiv von Symcon mitschreiben“ aus.

**Version 2.0.0: Internes Kamera-Modul ausgebaut.** Bilder und Videos macht nur noch das Hikvision-Modul (ab Version 3.1). Reihenfolge:

1. **Noch mit 1.9.22:** Alarmzentrale › Verknüpfungen: Kameraanbindung auf „Extern“, bei „Externe Kamera“ die Hikvision-Instanz wählen, „Interne Kamera-Instanz“ leeren, Übernehmen. In der Klingel die „Alarmzentrale dieser Wohnung“ eintragen, „Interne Kamera-Instanz“ leeren, Übernehmen. Bei mehreren Wohnungen in jeder.
2. Klingeln und Haustür öffnen: Bilder kommen an.
3. Die alte Instanz **Kamera** im Objektbaum löschen.
4. Auf GitHub den Ordner `Kamera` löschen (Ordner öffnen, oben rechts „…“, „Delete directory“, „Commit changes“). Hochladen allein entfernt ihn nicht. Danach die Dateien der 2.0.0 hochladen.
5. In Symcon unter Modules die Alarmanlage aktualisieren, danach in Alarmzentrale und Klingel „Änderungen übernehmen“.

Was sich ändert:
- „Kameraanbindung“ hat nur noch **Aus** und **Hikvision-Modul**. Stand sie auf „Extern“, bleibt alles wie es ist. Stand sie auf „Intern“, ist die Kamera nach dem Update **aus**. Dann stehen eine Störung im Protokoll und ein Hinweis im Formular.
- Entfallen sind Kameras ohne Hikvision-Modul (Snapshot-URL, Medienobjekt), der Schalter „Kamera aktiv“ (dafür Kameraanbindung auf „Aus“), ein eigener Telegram-Bot der Kamera und alle Skript-Funktionen `ACAM_…`.
- Schon abgelegte Bilder bleiben auf der Festplatte.

**Version 1.9.22: Externe Kamera macht alles allein.** Betrifft nur Kameraanbindung „Extern“. Bilder kommen aus dem laufenden Video, die Klingel läuft über das Hikvision-Modul, die interne Kamera bleibt still. Reihenfolge:

1. **Hikvision PTZ 3.1** installieren, danach Alarmanlage 1.9.22. In beiden Instanzen „Änderungen übernehmen“.
2. Hikvision-Modul und Klingel nach Abschnitt 4 „Kamera über das Hikvision-Modul“ einstellen (Punkte 4 bis 6). Ordner, Anzahl und Abstand aus der internen Kamera von Hand übertragen.
3. „Löschen nach“ im Hikvision-Modul prüfen, **bevor** du die alten Bildordner einträgst. Ältere Bilder darin werden gelöscht.
4. Hatte die interne Kamera einen eigenen Bot-Token, gilt jetzt der der Alarmzentrale.
5. Probelauf, erst danach die interne Kamera-Instanz löschen.

| # | Test | Erwartet |
| --- | --- | --- |
| A | Unscharf klingeln | Erstes Telegram-Bild nach wenigen Sekunden, Bilder im Klingel-Ordner, ein Video unter `<Tag>\Klingel\` |
| B | Unscharf Haustür öffnen | Bilder im Haustür-Ordner, kein Video, kein Telegram |
| C | Abwesend scharf, Haustür öffnen | Video, Bilder im Ordner und per Telegram, die Person ist zu sehen |
| D | Während einer Aufnahme klingeln | sofort Klingel-Bilder, das nächste Video schließt ohne Lücke an |
| E | Video ansehen | läuft flüssig |
| F | Ordner der internen Kamera | keine neuen Dateien `Klingel_…` oder `Haustuer_…` |

**Version 1.9.21: Sicherheit und Datenschutz.** Nach dem Update in jeder Instanz einmal „Änderungen übernehmen“ und diese Punkte durchgehen:

1. **Bei Ankunft automatisch entschärfen** (Alarmzentrale): Braucht jetzt WLAN und Geofence derselben Person. Für neue Instanzen ab Werk aus, bei dir bleibt der bisherige Wert. Wer die Funktion nicht braucht, schaltet sie aus.
2. **Geofence** (Anwesenheit): Jedes Handy auf seine eigene Adresse umstellen (Abschnitt 3a), danach „Gemeinsame Anmeldung noch erlauben“ aus. Ein Passwort mit weniger als 12 Zeichen gilt noch 30 Tage.
3. **UniFi:** „Fingerabdruck speichern“ drücken. Gäste-WLAN zählt nicht mehr.
4. **Kamera:** nach Möglichkeit `https://` eintragen und „Fingerabdruck speichern“. Nur-Basic-Kameras gehen nicht mehr über http. „Tagesordner behalten“ prüfen: Dein bisheriger Wert bleibt, auch „nie löschen“. Vor dem Verkürzen Bilder sichern, ältere Tagesordner werden dann gelöscht.
5. **Alarmzentrale:** bei Bedarf PIN setzen, „Sperre aufheben nach“ (30 min) prüfen, „Einstellungen in der App zeigen“ ausschalten, wenn andere die App benutzen. Zielnummern und Bildordner stehen nur noch im Formular, deine Werte werden übernommen. Bitte einmal kontrollieren.
6. **Protokolle:** Einträge über 14 Tage werden gelöscht („Einträge löschen nach“, 0 = nur nach Anzahl). Standort und Gerätekennung werden aus alten Einträgen entfernt.
7. **Klingel:** speichert nur noch Zeilen der Türsprechanlage. Hast du „Letzter Eintrag Anrufmonitor“ im Symcon-Archiv aufgezeichnet, lösch die alten Werte dort selbst.

Probelauf für 1.9.21:

| # | Test | Erwartet |
| --- | --- | --- |
| A | Handy-Browser (WLAN aus): eigene Geofence-Adresse mit `event=exit` öffnen | „OK“, im Anwesenheitsprotokoll stehen nur Person, Zone und Richtung |
| B | Handy 15 min ins Gäste-WLAN | Person gilt nach der Karenzzeit als gegangen |
| C | „UniFi jetzt testen“ und „Bild per Telegram senden“ nach dem Speichern der Fingerabdrücke | beides klappt weiter |
| D | „Bei Ankunft automatisch entschärfen“ an, Abwesend scharf, WLAN am Handy 15 min aus und wieder an | bleibt scharf, Protokoll nennt die fehlende Geofence-Meldung |
| E | PIN gesetzt, Nacht scharf, „Quittieren“ antippen | bleibt scharf; nach PIN-Eingabe unscharf |
| F | Nacht, Alarmdauer kurz, ein Fenster viermal öffnen | nach dem 3. Alarm „gesperrt bis …“, nach 30 min wieder überwacht |
| G | Normales Telefonat führen | „Letzter Eintrag Anrufmonitor“ ändert sich nicht |
| H | Klingeln | Eintrag erscheint, Bilder kommen |

**Version 1.9.20: Fehler beim Anlegen behoben.** Die Meldung „Der Parameter ICON ist für diese Darstellung nicht definiert“ kommt nicht mehr. Betroffen waren die Uhrzeit-Einstellungen in Alarmzentrale und Anwesenheitssimulation. Einstellungen bleiben erhalten.

**Version 1.9.19: Neutrale Beispiele.** Namen, Rufnummern und Adressen in Anleitung, Formularen und Tests sind frei erfunden. An der Funktion ändert sich nichts.

**Version 1.9.18: Telegram-Bilder auch bei externer Kamera.** Bei „Extern“ schickt die Alarmzentrale bei Alarm und Haustür Bilder per Telegram (Schalter, Anzahl und Abstand unter Verknüpfungen, Standard an, 5 Bilder, 5 s). Am Hikvision-Modul ist nichts zu ändern.

**Version 1.9.17: Kameraanbindung Intern oder Extern.** Neuer Auswahlschalter in der Alarmzentrale unter Verknüpfungen. Nach dem Update steht er auf „Intern“, es ändert sich also nichts, bis du umstellst. Einrichtung siehe „Externe Kamera über das Hikvision-Modul“ in Abschnitt 4.

**Version 1.9.15: Kamerabilder nur von Meldern im Blick der Kamera.** Löst ein Fenster oder eine Tür Alarm aus, die die Kamera nicht sieht, macht sie keine Bilder mehr. **Nach dem Update prüfen:** Alarmzentrale › Melder: Haustür, Schlafen und Wohnen brauchen ein Kamera-Preset (die Haustür mit Haken „Verzögert“ geht auch ohne), alle anderen Preset 0. Bei einer festen Kamera ohne Presets in der neuen Spalte „Bilder bei Alarm“ bei den sichtbaren Meldern „Ja“ wählen, sonst kommen bei Alarm nur noch Bilder von der Haustür. Klingel- und Haustür-Bilder (Telegram und Ordner) bleiben unverändert.

**Version 1.9.11: Anreise-Zone.** Neuer Ausgang „Person nähert sich“ (und „Nähert sich“ mit Namen) in der Anwesenheit, gesteuert über eine zweite Geofence-Zone „Anreise“ (Abschnitt 3b). Entschärft nichts. Neue Felder unter Geofence: „Name der Anreise-Zone“ (Standard `Anreise`) und „endet spätestens nach“ (60 min). Ohne zweite Zone in der App ändert sich nichts.

**Version 1.9.10: Nach einem UniFi-Ausfall.** Liefert die WLAN-Quelle nach einer Lücke wieder Daten (UniFi war weg, nur die FRITZ!Box-Reserve lief oder Symcon war aus), gilt ein Handy, das dann fehlt, **sofort als gegangen**, ohne Geofence-Überbrückung. Die Karenzzeit zählt ab den letzten gültigen Daten; war die Lücke kürzer als die Karenzzeit, läuft nur der Rest. Protokoll: „UniFi liefert wieder Daten (letzte gültige Daten 13:59, 5 h 11 min Lücke). Nicht im WLAN: Erika …“ und „Erika gegangen (Handy zuletzt 13:59 im WLAN gesehen, nach dem Ausfall der WLAN-Quelle nicht wieder im WLAN, ohne Geofence-Überbrückung)“. Sicherung: Fehlen nach der Rückkehr **alle**, die vorher zuhause waren, sind die ersten Daten des frisch gestarteten Controllers vermutlich unvollständig; dann läuft die normale Karenzzeit (Hinweis im Protokoll). **FRITZ!Box-Reserve:** Handys, die die FRITZ!Box gar nicht als Host kennt, bleiben während der Reserve auf dem letzten Stand statt „WLAN weg“ (Hinweis je Person im Protokoll). Kennt die FRITZ!Box die Handys zwar, sieht sie aber nicht zuverlässig (WLAN nur über UniFi), schalte die Reserve aus: Anwesenheit › Einstellungen › „FRITZ!Box als Reserve, wenn UniFi ausfällt“. Nichts weiter einzustellen.

**Version 1.9.6: Zwei Wohnungen.** Alle Module laufen sauber mehrfach (je Wohnung eine Alarmzentrale, Anwesenheit, Simulation, Kamera, Klingel), siehe Abschnitt 4b. Mitteilungen, Kamerabilder und Alarmanruf nennen die Wohnung, sobald es zwei Alarmzentralen gibt (Mehrere Wohnungen › Name voranstellen). Eine zweite Alarmzentrale ist keine Störung mehr, nur noch geteilte Melder, Hinweislicht, Anwesenheit oder Simulation. Gemeinsamer Echo: Ansagen warten aufeinander, die Lautstärke bleibt nie hängen. Zweite Anwesenheit bekommt eine eigene Geofence-Adresse. Klingel: neue Felder „VoIP-Instanz“ und „Alarmzentrale“, **neues VoIP-Abarbeitungsskript in Abschnitt 6** (nur nötig, wenn du eine zweite Klingel oder Alarmzentrale anlegst). Bei nur einer Wohnung ändert sich nichts.

**Version 1.9.5: Befunde aus der Prüfung.** Nichts einzurichten, alle neuen Schalter stehen so, dass sich das Verhalten nur bei Fehlern ändert. Behoben: Nach einem Alarm oder einer Eingangsverzögerung ums Nachtende bleibt die Anlage nicht mehr den ganzen Tag „Nacht scharf“; Speichern in der Minute des Nachtwechsels verschluckt nichts mehr. Die Anrufkette startet vor den Mitteilungen, Quittieren beendet sie zuverlässig. Alle Module sperren gleichzeitige Abläufe gegeneinander. Nach einem Neustart laufen Verzögerungen, Alarmdauer und Anrufkette mit Restzeit weiter. Warnungen kommen in Telegram mit Ton. Eine laufende Alarm-Bilderserie wird vom Klingeln nicht mehr abgebrochen. Geofence-WebHook nach 5 Fehlversuchen 15 min gesperrt, Wartezeit im Umfeld höchstens 10 min. Neu einstellbar: „Taster entschärft“ (Formular › Melder und Taster), „Gastmodus sperrt auch Nacht-Zeitplan“ (Nacht), „Internet überwachen“ (Überwachung). „Musik testen“ blockiert die Konsole nicht mehr. Haustür-Bilder einer Serie bleiben im Tagesordner ihres Beginns. Speichern ohne Änderung schiebt keine Variablen mehr hin und her.

**Version 1.9.4: Meldewege je Art.** Je Weg (App, Telegram, Pushover) eigener Schalter „bei Alarm“ und „bei Hinweisen“ (Formular › Benachrichtigung und App › Einstellungen › Benachrichtigung). „Bei Alarm“ umfasst auch Warnungen (Eingangsverzögerung, Quittiert, Scharf trotz Störung). Standard: alles an, es ändert sich also nichts. Geht ein Alarm an keinen Weg, steht eine Störung im Protokoll.

**Version 1.9.3: Geofence-WebHook in der Anwesenheit.** EgiGeoZone ruft die Anwesenheit direkt auf (Abschnitt 3a), jeder Aufruf steht im Protokoll („Geo-Aufruf“, auch ohne WLAN-Details). Neue Spalte „Geofence-Gerät“ (Zuordnung über die Geräte-ID der App statt `person=`). Die Variable „… im Umfeld“ entsteht beim ersten Aufruf.

**Version 1.9.2: Alexa-Sprachsteuerung.** Neue Variable „Alarmanlage (Alexa)“ (Schloss) direkt an der Alarmzentrale, neuer Einstellungsordner „Alexa-Sprachsteuerung“. Einrichtung in Abschnitt 4a.

**Version 1.9.1: Im Umfeld.** Pro Person mit Geofence neue Variable „… im Umfeld“ (für eigene Ereignisse, z. B. Hoflicht). Neue Einstellung **Wartezeit nach Ankunft im Umfeld** (Standard 5 min, 0 = aus): Kommst du ins Umfeld und öffnest die Haustür, bevor dein Handy im WLAN ist, läuft diese Wartezeit statt der 30 s Eingangsverzögerung. Entschärft wird nur über das WLAN (oder Quittieren). Kommt kein WLAN, löst die Tür nach Ablauf aus wie bisher. **Überbrückung 0** bedeutet jetzt unbegrenzt (weg erst, wenn WLAN weg und Geofence „weg“). Neue Variable „Ankunft erwartet (im Umfeld)“. Probelauf: Abwesend scharf, mit WLAN aus nach Hause kommen, Tür öffnen › Protokoll „Wartezeit bis …“, dann WLAN an › unscharf.

**Version 1.9: Anwesenheit über UniFi und Geofence.** Neue WLAN-Quelle UniFi-Controller (Abschnitt 3a). Nach dem Update bleibt die Anwesenheit auf FRITZ!Box, bis du als Quelle „UniFi“ wählst. Die Variable „FRITZ!Box erreichbar“ heißt jetzt „WLAN-Quelle erreichbar“ (gleiche ID), neu ist „WLAN-Quelle“ (zeigt UniFi bzw. FRITZ!Box (Reserve)). Neue Einstellungen: UniFi abfragen alle, FRITZ!Box als Reserve, Geofence nutzen, Geofence-Überbrückung. Im Anwesenheitsprotokoll neu: **Geofence** (lila).

Probelauf Geofence: Handy-WLAN aus, im Haus bleiben › nach 10 min weiter zuhause, Protokoll „Geofence meldet zuhause … längstens bis …“. Zum Nachbarn gehen › nach 20 min „gegangen (… Geofence-Überbrückung 20 min abgelaufen)“. Wegfahren › „Geofence „zuhause“ verlassen“, gegangen nach der Karenzzeit.

**Update auf Version 1.8.1:** Der Ordner „Einstellungen“ war eine Kategorie, und die zeigt die Kachel-Visualisierung unter einer Instanz nicht an. Er wird beim Update automatisch zu einem Dummy-Ordner wie Status und Protokoll. Unterordner, Variablen, IDs, Werte und ein eigener Name bleiben. Falls er danach noch fehlt: Instanz öffnen und „Änderungen übernehmen“.

**Version 1.8.8: Protokoll vollständig.** Neu im Protokoll der Alarmzentrale: Fenster/Türen auf und zu (nur solange scharf), verschickte Mitteilungen und Alexa-Ansagen, Kameraschwenk und Ordner-Ablage, Klingeln, Simulation an/aus und „Störung behoben“. Fehler (Telegram, Push, Ansage, Kamera) stehen immer drin. Jede Gruppe lässt sich unter Einstellungen › Protokoll einzeln abschalten. Nichts weiter einzustellen.

**Version 1.8.7: Anwesenheit im Protokoll.** Die Anwesenheit-Instanz schreibt ein eigenes Protokoll (neue Variable „Protokoll“ und „Protokoll leeren“): Handy kommt ins WLAN, verlässt es, kurze Aussetzer mit Dauer, gegangen nach Karenzzeit, FRITZ!Box-Störungen. Ins Protokoll der Alarmzentrale kommen nur Kommen/Gehen, „Niemand mehr zuhause“ und „erste Person zurück“. Nach dem Update steht bei jeder Person einmal eine Zeile „Start“. Nichts weiter einzustellen.

**Version 1.8.6: Nur EINE Alarmzentrale je Wohnung.** Die Alarmzentrale in einer Visualisierung immer als **Link** einhängen (Objekt hinzufügen › Link), nie eine Kopie anlegen. Zwei Instanzen mit denselben Meldern reagieren beide auf die Haustür und schalten dasselbe Hinweislicht; Quittieren an der einen lässt die andere weiterblinken und Alarm auslösen. Ab v1.9.6 ist eine zweite Alarmzentrale für eine zweite Wohnung erlaubt (Abschnitt 4b); als Störung gemeldet wird nur noch, wenn sie dieselben Melder, dasselbe Hinweislicht, dieselbe Anwesenheit oder Simulation nutzt („Auch in Alarmzentrale … eingetragen“).

**Version 1.8.5: Hinweislicht für Homematic.** „Quittieren / Unscharf“ ist schon ein Knopf mit einem Tipp. Er wirkt in jedem Zustand (Eingangsverzögerung, Alarm, scharf): sofort unscharf, Licht aus, kein Anruf. Der zusätzliche Knopf „Alarmanlage entschärfen“ aus 1.8.4 war doppelt und wird beim Update automatisch entfernt. Hinweislicht: Blinktakt einstellbar (Einstellungen › Überwachung & Licht, Standard 3 s, 0 = Dauerlicht). Homematic verträgt kein Schalten im Sekundentakt, die Zentrale arbeitet die Befehle sonst verspätet ab und das Licht blinkt nach. Für Homematic Dauerlicht (0) oder mindestens 3 s.

**Version 1.8.3: Quittieren während der Eingangsverzögerung.** „Quittieren“ (oder Modus „Unscharf“) wirkt in jedem Zustand: In der Eingangsverzögerung aus Abwesend/Urlaub ist die Anlage sofort unscharf, das Hinweislicht geht aus, es folgen kein Alarm, kein Anruf und keine Alarmansage. Aus der Nacht heraus wird nur die Haustür freigegeben. Neu: Jeder Tipp auf Quittieren steht im Protokoll („Quittieren gedrückt …“), danach kommt eine Bestätigung aufs Handy („Quittiert“). Beim Öffnen der Haustür im scharfen Zustand kommt eine Mitteilung „Alarm in 30 s“; Antippen öffnet direkt „Quittieren“ (abschaltbar: Einstellungen › Benachrichtigung › „Mitteilung bei Eingangsverzögerung“). Das Hinweislicht blinkt nur noch in der Eingangsverzögerung und schaltet sich sonst selbst aus. In der Kachel-Visu: Kachel „Quittieren“ antippen und **„Quittieren / Unscharf“ auswählen**; kommt keine Bestätigung, ist der Befehl nicht angekommen.

**Version 1.8.2: Haustür-Bilder kommen nicht im Ordner an?** Anders als die Klingel läuft die Haustür über die Alarmzentrale. Nötig sind: (1) In der Alarmzentrale ist die Kamera im Feld „Kamera-Instanz“ ausgewählt, (2) die Haustür ist in der Melderliste als „Verzögert“ angehakt, (3) in der Kamera ist unter Einstellungen › Alarm & Haustür „Im Ordner ablegen (jedes Öffnen)“ an und ein Bildordner eingetragen. Neu: Knöpfe „Haustür-Ablage testen“ / „Klingel-Ablage testen“ in der Kamera-Instanz legen sofort ein Bild ab oder sagen, was fehlt. Ist der Schalter an und es klappt trotzdem nicht, steht der Grund in der Status-Variable der Kamera; fehlt die Kamera-Verknüpfung, steht ein Hinweis im Protokoll der Alarmzentrale (einmal am Tag). Details im Debug-Fenster der Kamera und der Alarmzentrale.

**Update auf Version 1.8:** Anwesenheitssimulation und Kamera sind genauso aufgeräumt wie die Alarmzentrale: Die Einstellungen liegen im Ordner „Einstellungen“ mit Unterordnern (Simulation: Zeiten, Lichter, Urlaub, Musik, Hundebellen; Kamera: Alarm & Haustür, Klingel, Ablage allgemein). Direkt an der Instanz bleiben „aktiv“, Status und bei der Kamera das letzte Bild. Nur verschoben, IDs und Werte bleiben. Zurück wie vorher: Formular › Darstellung › „Einstellungen in Ordnern bündeln“ aus.

**Update auf Version 1.7:** Die Variablen der Alarmzentrale werden beim Update in Ordner einsortiert (Status, Ausgänge, Protokoll, Einstellungen mit Unterordnern). Sie werden nur verschoben: IDs, Werte, deine Ereignisse (z. B. auf „Ausgang Alarmanruf“) und Links bleiben. Die Einstellungen heißen kürzer, z. B. „Nacht ab“ statt „Einstellung: Nacht ab“; selbst umbenannte Variablen behalten deinen Namen. Danach einmal kurz prüfen:
1. Konsole: Unter der Alarmzentrale liegen die Ordner. Falls nicht, Instanz öffnen und „Änderungen übernehmen“.
2. App: Eine Einstellung ändern (z. B. Eingangsverzögerung), im Protokoll steht „Einstellung geändert: Scharfschalten / …“.
3. Eigene Skripte, die eine Variable der Alarmzentrale mit `IPS_GetObjectIDByIdent` suchen, auf `ALARM_GetVariableID` umstellen (Skripte mit fester ID laufen weiter).
Gefällt es dir nicht: Formular › Darstellung › „Variablen in Ordnern bündeln“ aus, dann ist alles wieder wie vorher.

**Update auf Version 1.6.3:** Die Ansage wird vor dem Anruf automatisch in das Format umgewandelt, das die VoIP-Instanz abspielt (8 kHz, 16 Bit, mono), egal was Text-to-Speech oder deine WAV-Datei liefert. Sie startet 1 s nach dem Abnehmen. Der Testanruf warnt, wenn die Text-to-Speech-Instanz nicht aktiv ist. Im Protokoll steht „Ansage bereit (… s)“ oder der Grund, warum keine Ansage kommt.

**Update auf Version 1.6.2:** Im Feld „Ausgehende Rufnummer“ wird nur noch ein Vorwahl-Code wie `*122#` angenommen. Steht dort eine Rufnummer, wird sie ignoriert und der Testanruf warnt. Die eigene Nummer legst du in der FRITZ!Box beim IP-Telefon unter „Ausgehende Anrufe“ fest.

**Update auf Version 1.6.1:** Der Testanruf meldet Einrichtungsfehler im Popup (VoIP-Instanz nicht aktiv, Abarbeitungsskript fehlt oder ohne `ALARM_VoIPEvent`, keine Ansage). Jeder Anrufschritt (wählt, angenommen, abgelehnt, nicht abgenommen) steht im Protokoll. Neues Abarbeitungsskript ohne IDs in Abschnitt 6.

**Update auf Version 1.6:** Der Alarmanruf ist eingebaut (Abschnitt 6). Er ist erst aktiv, wenn du VoIP-Instanz und Zielnummern einträgst. Neuer Schalter „Einstellung: Benachrichtigung bei Alarm“ (Standard an). Deine Einstellungen bleiben erhalten.

**Update auf Version 1.5.5:** Klingel-Bilder können zusätzlich in einem eigenen Ordner abgelegt werden (Kamera-Instanz › „Bilder im Ordner ablegen“ › Klingel). Standardmäßig aus.

**Update auf Version 1.5.4:** Kamera kann bei jedem Öffnen der Haustür Bilder in einem Ordner ablegen, je Tag ein Unterordner, mit automatischem Aufräumen. Standardmäßig aus, in der Kamera-Instanz unter „Bilder im Ordner ablegen“ einschalten.

**Update auf Version 1.5.3:** Kamera: Anzahl der Bilder (Alarm/Haustür und Klingeln) ohne Obergrenze. Im Formular und per Skript beliebig, der Regler in der App geht bis 100. Hinweis: Telegram lässt etwa ein Bild pro Sekunde und Chat zu, bei kleinem Abstand und vielen Bildern kann Telegram bremsen.

**Update auf Version 1.5.2:** eigene Telegram-Texte je Klingelweg, ausführliche Klingel-Anleitung (Abschnitt „Klingel“). Dein VoIP-Skript bleibt unverändert. Danach in der Klingel-Instanz die beiden Texte eintragen, z. B. „Klingel Eltern, {zeit}“ und „Klingel Max, {zeit}“.

**Update auf Version 1.5.1:** Klingel: mehrere Rufnummern möglich, jede Zeile des Anrufmonitors wird angezeigt, ein fremder Client Socket wird nicht mehr verstellt.

**Update auf Version 1.5:** Dateien auf GitHub ersetzen, im Module Control aktualisieren. Deine Einstellungen bleiben erhalten. Neu: Instanz „Klingel“ anlegen (siehe oben) und in der Kamera die Klingel-Einstellungen prüfen.

**Update auf Version 1.4:** Dateien auf GitHub ersetzen, im Module Control aktualisieren. Deine Einstellungen bleiben erhalten, die neuen Einstellungen werden mit ihren Startwerten angelegt. Neu einzurichten ist nur die Kamera: eigene Instanz „Kamera“ anlegen, in der Alarmzentrale unter Verknüpfungen auswählen und die Presets je Melder eintragen. **Achtung:** Sabotage löst jetzt auch unscharf Alarm aus, also auch deinen Anruf. Wenn du beim Batteriewechsel einen Deckel öffnest, vorher „Einstellung: Sabotage löst auch unscharf Alarm aus“ ausschalten.

**Update auf Version 1.3:** Dateien auf GitHub ersetzen, im Module Control aktualisieren. Deine Einstellungen bleiben erhalten. **Wichtig:** Dein Anruf-Ereignis bitte von „Ausgang Alarm“ auf den neuen „Ausgang Alarmanruf“ umstellen, sonst wirkt der neue Schalter „Einstellung: Alarmanruf“ nicht. Die Einstellungs-Variablen bekommen automatisch eine bedienbare Darstellung (Schieberegler bzw. Uhrzeit-Auswahl). Falls eine Variable noch nicht bedienbar ist, öffne die Instanz einmal und klicke auf „Änderungen übernehmen“. Hattest du bei einer Einstellungs-Variable selbst eine eigene Darstellung oder ein eigenes Profil gesetzt, gilt weiterhin deine.

**Update von Version 1.0 oder 1.1:** Dateien auf GitHub ersetzen, im Module Control aktualisieren. Die Instanzen behalten ihre Konfiguration, die neuen Einstellungs-Variablen werden beim nächsten Speichern bzw. Neustart mit den Formularwerten angelegt.

Für die Tests 1 und 6 kannst du vorher in deinem Anruf-Skript eine Abfrage einbauen, damit beim Probelauf niemand angerufen wird.
