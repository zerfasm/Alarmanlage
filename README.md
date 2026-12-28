# Alarmanlage mit Anwesenheitserkennung für IP-Symcon

Bibliothek für IP-Symcon 9 mit fünf Modulen:

| Modul | Präfix | Aufgabe |
| --- | --- | --- |
| **Alarmzentrale** | `ALARM` | Zustandsautomat, Melder, Ein- und Ausgangsverzögerung, Nachtzeiten, Rollladen-Ausnahme, Sperre, Störungen, Push |
| **Anwesenheit** | `APRES` | Personen mit Handy-MAC über den UniFi-Controller (ab v1.9) oder das FRITZ!Box-Modul von Nall-chan, Geofence als zweite Quelle, Karenzzeit, Ankunft, „Handy vergessen“ |
| **Anwesenheitssimulation** | `ASIM` | Lichter zufällig schalten, Urlaubsmodus, bei Alarm alle Lichter an |
| **Kamera** (ab v1.4, optional) | `ACAM` | Kamerabilder per Telegram bei Alarm und Haustür, Hikvision-PTZ fährt vorher das Preset des Melders an, mit eigenem Ein/Aus-Schalter |
| **Klingel** (ab v1.5, optional) | `AKLG` | erkennt das Klingeln über den FRITZ!Box-Anrufmonitor (ausgehende Rufnummer der Türsprechanlage, auch an einer zweiten Box als IP-Client) und lässt die Kamera Bilder schicken |

Den Alarmanruf macht die Alarmzentrale ab v1.6 selbst (siehe „Alarmanruf“). Die Rollläden kann ab v1.9.12 die Alarmzentrale fahren (siehe „Rollläden bei Abwesend“), oder du baust sie selbst. Dafür liefert die Alarmzentrale Boolean-Ausgänge:

- **Ausgang Alarm** (`Alarm`): `true` bei Einbruch oder Sabotage (Sabotage ab v1.4 auch unscharf, abschaltbar), `false` nach Ablauf der Alarmdauer oder beim Quittieren. Zeigt immer an, dass Alarm ist.
- **Ausgang Alarmanruf** (`Alarmanruf`, ab v1.3): wie „Ausgang Alarm“, aber nur, wenn der Schalter **„Alarmanruf“** (Einstellungen › Alarmanruf) an ist. Darauf startest du deinen Anruf. Schalter aus: Push, Lichter und Ansagen laufen weiter, nur der Anruf-Ausgang bleibt `false`. Wird der Schalter während eines Alarms ausgeschaltet, geht der Ausgang sofort auf `false`.
- **Ausgang Abwesend** (`Abwesend`): `true`, sobald „Abwesend scharf“ oder „Urlaub scharf“ erreicht ist (nach der Ausgangsverzögerung), `false` beim Unscharfschalten. Darauf fahren deine Rollläden.

Zusätzlich nennt die Variable **Auslösegrund** (`Ausloesegrund`) den Kontakt und die Uhrzeit, z. B. „Haustür, 02:14“. Die kannst du in deine Anruf-Ansage übernehmen.

## Zustände

| Wert | Zustand | Was überwacht wird |
| --- | --- | --- |
| 0 | Unscharf | nur Sabotage (Alarm, abschaltbar: dann nur Meldung) und Störungen |
| 1 | Ausgangsverzögerung | Countdown, danach Abwesend oder Urlaub |
| 2 | Abwesend scharf | alle Melder mit Haken „Abwesend“, Simulation läuft |
| 3 | Nacht scharf | alle Melder mit Haken „Nacht“, Schlafzimmerfenster über den Rollladen ausgenommen |
| 4 | Urlaub scharf | alle Melder, keine Freigabe über WLAN, längere Simulation |
| 5 | Eingangsverzögerung | Haustür offen, Countdown, FRITZ!Box wird alle 3 s abgefragt, Hinweislicht blinkt |
| 6 | Alarm | Ausgang Alarm `true`, Push, alle Lichter an, nach der Alarmdauer wieder scharf |

Die Variable **Modus** (0 Unscharf, 1 Abwesend, 2 Nacht, 3 Urlaub) ist in der App schaltbar.

## So verhält sich die Anlage

**Abwesend automatisch:** Ist keine Person mit „Zählt zur Anwesenheit“ mehr im WLAN, wartet die Anwesenheit die Karenzzeit ab (Standard 10 min) und die Alarmzentrale schaltet scharf.

- Ist dabei ein Handy mit „Darf bedienen“ im WLAN, zum Beispiel das deiner Eltern, wird nicht scharf geschaltet. Es kommt nur ein Push.
- Steht ein Fenster offen, kommt ein Push. Nach 5 min wird ohne dieses Fenster scharf geschaltet. Das Fenster wird überwacht, sobald es geschlossen ist.
- Ist die FRITZ!Box nicht erreichbar, passiert automatisch nichts.

**Handy vergessen:** Geht jemand und laut WLAN ist noch jemand zuhause, kommt ein Hinweis. Mit **Trotzdem scharf schalten** in der App wird sofort scharf geschaltet. Die Handys im WLAN werden dabei als „zuhause vergessen“ markiert. Sie zählen nicht zur Anwesenheit und geben die Haustür nicht frei, bis sie das WLAN einmal verlassen haben und neu ankommen.

**Nacht nach Uhrzeit:** Beginn und Ende stellst du frei ein, optional mit eigenen Zeiten für die Nächte Fr/Sa und Sa/So.

- Zum Beginn wird nur scharf geschaltet, wenn jemand zuhause ist. Ein offenes Fenster ergibt dann nur einen Hinweis.
- Zum Ende wird unscharf geschaltet.
- Verlässt nachts die letzte Person das Haus, wechselt die Anlage auf Abwesend.
- Geschaltet wird nur beim Wechsel der Uhrzeit. Schaltest du nachts von Hand unscharf, bleibt die Anlage unscharf.
- Ab v1.9.5 wird das Unscharfschalten am Morgen nachgeholt, wenn um das Nachtende gerade ein Alarm oder eine Eingangsverzögerung lief oder das Nachtende nachts verstellt wurde. Ein „Änderungen übernehmen“ oder Neustart in der Minute des Nachtwechsels verschluckt nichts mehr. Eine tagsüber von Hand geschaltete Nacht bleibt wie bisher.
- Schalter „Gastmodus sperrt auch Nacht-Zeitplan“ (ab v1.9.5, Standard aus): Mit Gastmodus wird nachts dann nicht automatisch scharf geschaltet.

**Schlafzimmerfenster:** Hinterlegst du beim Fensterkontakt die `LEVEL`-Variable des Rollladens, gilt im Nachtmodus:

- Steht der Rollladen bei einem Level kleiner oder gleich dem Schwellwert (Standard 15 %, also auch auf Schlitz), löst das Fenster nicht aus.
- **Lüften (ab v1.9.14):** Fährt dein eigenes Ereignis den Rollladen beim Öffnen des Fensters auf eine Lüftungsposition (z. B. 20 %), zählt der Rollladen noch eine einstellbare Zeit als unten (Einstellung „Lüften: Rollladen zählt nach Hochfahren noch als unten“, Standard 30 s, 0 = aus). Das Fenster löst dann nicht aus, egal ob die Rollladen-Meldung vor oder nach dem Fensterkontakt ankommt, und ist bis zum Schließen ausgenommen, ohne Mitteilung „Rollladen oben“. Löst ein Fenster mit Rollladen trotzdem aus, steht der Grund im Protokoll (Level und Schwelle oder Jahreszeit). Ab v1.9.16 nennt der Eintrag auch den Wert der Jahreszeit-Variable und die erlaubten Jahreszeiten, z. B. „Jahreszeit = Winter, erlaubt: Sommer“, sowie Wert und Name der Rollladen-Variable. Eine Positions-Variable in Prozent ohne Profil (z. B. Float 0–100) wird ab v1.9.16 richtig gelesen.
- Fährt der Rollladen bei offenem Fenster hoch, kommt ein Hinweis. Das Fenster wird überwacht, sobald es geschlossen ist.

**Heimkehr nachts:** Ein Handy gilt nur als „angekommen“, wenn es vorher länger als die Karenzzeit weg war. Ein schlafendes Handy, das sich kurz neu verbindet, öffnet also nichts.

- Kam ein berechtigtes Handy in den letzten 5 min an, ist die Haustür ohne Countdown frei. Nachts bleibt die Anlage für alle Fenster scharf, Abwesend wird unscharf.
- Sonst läuft die Eingangsverzögerung. Erscheint das Handy oder wird der Taster gedrückt, gilt dasselbe. Ohne beides löst nach 30 s der Alarm aus.
- **Taster entschärft** (ab v1.9.5): „Immer“ (Standard, wie bisher), „Nur mit berechtigtem Handy im WLAN“ oder „Nur nachts die Haustür freigeben“. Hängt der Taster innen an der Haustür, empfiehlt sich „Nur mit Handy im WLAN“: Sonst kann auch ein Einbrecher in der Eingangsverzögerung entschärfen. Ein abgelehnter Tastendruck steht im Protokoll und kommt als Warnung aufs Handy.

**Sperre:** Löst ein Melder in einer Scharf-Phase öfter als eingestellt aus (Standard 3), wird er ignoriert, damit ein defekter Melder nicht ständig Alarm gibt. Ab v1.9.21 endet die Sperre nach einer einstellbaren Zeit von selbst (Einstellung „Sperre aufheben nach“, Standard 30 min, 0 = erst beim Entschärfen). Du bekommst einen Push, und der Melder erscheint in „Gesperrte Melder“. Steht er am Ende der Sperre offen, kommt eine Warnung. Beachte: Solange ein Melder gesperrt ist, schützt er nicht, und eine Sperre lässt sich auch absichtlich herbeiführen. Sind deine Melder zuverlässig, stell „Sperre nach Auslösungen“ auf 0 (nie sperren).

**PIN für die Visualisierung (ab v1.9.21, optional):** Im Formular der Alarmzentrale unten lässt sich eine PIN setzen (4 bis 12 Ziffern). Dann gibt es an der Alarmzentrale das Feld **„PIN eingeben“** (`PinEingabe`).

- Solange die Anlage scharf ist, brauchen Quittieren, Unscharf, ein anderer Modus, „Trotzdem scharf schalten“ und „Haustür freigeben“ die PIN: Knopf antippen, dann innerhalb von 60 s die PIN eingeben. Die PIN allein quittiert. Scharf schalten und Abbrechen in der Ausgangsverzögerung gehen ohne PIN.
- Einstellungen und „Protokoll leeren“ sind mit PIN gesperrt, solange die Anlage scharf ist.
- Nach 5 falschen Eingaben ist das Feld 5 min gesperrt, und es kommt eine Warnung aufs Handy.
- Gespeichert wird nur ein Prüfwert (Hash), die Eingabe steht in keiner Variable und keinem Protokoll.
- Taster, automatisches Entschärfen, Haustür mit Handy und deine Skripte (`ALARM_SetMode`, `ALARM_Acknowledge` …) brauchen keine PIN. Aufschließen per Alexa ist mit PIN gesperrt, außer du erlaubst es im Formular.
- Ohne PIN ändert sich nichts.

**Störungen:** Die Anlage meldet leere Batterien (`LOW_BAT`/`LOWBAT`), nicht erreichbare Geräte (`UNREACH`) und Sabotage (`SABOTAGE`, `ERROR_SABOTAGE` oder `ERROR` = 7). Sabotage löst ab v1.4 auch im unscharfen Zustand Alarm aus (Schalter „Sabotage löst auch unscharf Alarm aus“). Während der Ausgangsverzögerung gibt es ebenfalls Alarm, danach wird die Anlage fertig scharf. Beim Scharfschalten warnt die Anlage per Push, wenn gerade eine Störung besteht (z. B. „Batterie leer: Küche“); scharf wird sie trotzdem. Diese Warnung kommt auch, wenn „Hinweise senden“ aus ist. Sie meldet auch, wenn die RaspberryMatic (HomeMatic Socket) oder die FRITZ!Box nicht erreichbar ist. Die Wartungsvariablen werden automatisch gefunden, auch im Kanal 0 des Geräts (ab v1.9.5 einmal beim Übernehmen, danach gemerkt). Ab v1.9.5 prüft die Anlage alle 2 Minuten das Internet (Prüfadresse Standard `api.telegram.org`, Schalter „Internet überwachen“) und meldet nach zwei Fehlversuchen „Internet nicht erreichbar“. Funk- und Internetstörungen kommen höchstens einmal pro Stunde als Mitteilung, auch wenn die Verbindung flattert (im Protokoll steht jeder Wechsel). Ab v1.9.13 ist „Batterie leer“ entprellt: Die Störung kommt erst, wenn `LOWBAT` eine einstellbare Zeit ununterbrochen true ist (Einstellung „Batterie leer melden nach“, Standard 60 min, 0 = sofort). Kurze Ausreißer, wie sie klassische Homematic-Geräte mit schwacher Batterie beim Senden oder bei Kälte melden, erscheinen dann gar nicht. Dieselbe leere Batterie kommt höchstens einmal pro Tag als Mitteilung.

**Neustart von Symcon (ab v1.9.5):** Läuft gerade eine Ausgangs- oder Eingangsverzögerung, ein Alarm, ein verzögertes Scharfschalten oder die Anrufkette, macht die Anlage nach dem Neustart mit der Restzeit weiter. Ist die Zeit inzwischen abgelaufen, wird der Schritt sofort abgeschlossen (z. B. scharf geschaltet oder Alarm beendet).

**Gleichzeitige Abläufe (ab v1.9.5):** Symcon arbeitet Timer, Melder, App und andere Module parallel ab. Alle Module sperren deshalb ihre Zustandswechsel kurz gegeneinander. Bekommt ein Ablauf die Sperre nicht binnen 20 s, läuft er trotzdem (Warnung im Meldungen-Log), damit nie ein Alarm verschluckt wird.

## Deine eigenen Variablen verknüpfen (optional)

| Variable | Wo eintragen | Wirkung |
| --- | --- | --- |
| **Urlaub** (Boolean) | Alarmzentrale → Verknüpfungen | Ist sie `true`, wird statt Abwesend als **Urlaub** scharf geschaltet: strenger, längere Simulation. Ändert sie sich, während die Anlage scharf ist, wechselt die Anlage direkt zwischen Abwesend und Urlaub, ohne neue Ausgangsverzögerung. Steht ein Fenster offen, bleibt es bei Abwesend, mit Hinweis im Protokoll. |
| **Jahreszeit** (Zahl mit Profil oder Text) | Alarmzentrale → Verknüpfungen | Die Schlafzimmer-Ausnahme mit Rollladen auf Schlitz gilt nur in den erlaubten Jahreszeiten, z. B. `Sommer, Frühling`. Du kannst den Text der Profil-Zuordnung oder den Zahlenwert eintragen, z. B. `0,1`. Ohne Variable gilt die Ausnahme immer. |
| **Es ist Tag** (Boolean) | Simulation | Solange sie `true` ist, bleiben die Lichter aus. Mit Beginn „Bei Dunkelheit“ startet die Simulation, sobald sie `false` wird. |
| **Sonnenuntergang** (Timestamp oder Text wie `16:28`) | Simulation | Beginn „Sonnenuntergang“ plus Versatz in Minuten, z. B. −20 für 20 Minuten früher. |

## Einstellungen über Variablen

Alle Zeiten und Schalter gibt es zusätzlich als Variablen unter der jeweiligen Instanz. Ihr Ident beginnt mit `Cfg`. Du kannst sie in der App, per Skript oder in der Konsole ändern.

**Nur in der Konsole (ab v1.9.21):** Zielnummern und Vorwahl des Alarmanrufs, die Bildordner und das Format der Tagesordner. Ihre früheren Variablen (`CfgCallNumbers`, `CfgCallPrefix`, `CfgArchiveDir`, `CfgBellArchiveDir`, `CfgArchiveFolderFormat`) werden beim Update entfernt, ihr letzter Wert wird ins Formular übernommen. Empfänger von Telegram und Pushover standen schon immer nur im Formular.

**Ordner in der Alarmzentrale (ab v1.7):** Damit die Alarmzentrale übersichtlich bleibt, liegen ihre Variablen in Ordnern. Direkt an der Instanz bleiben nur Modus, Gastmodus, Trotzdem scharf, Quittieren und, wenn eine PIN gesetzt ist, „PIN eingeben“.

| Ordner | Inhalt |
| --- | --- |
| Status | Zustand, Countdown, Auslösegrund, Offene Melder, Gesperrte Melder, Störung, Störung Details, Letztes Ereignis |
| Ausgänge | Ausgang Alarm, Ausgang Alarmanruf, Ausgang Abwesend |
| Protokoll | Protokoll, Protokoll leeren, Einträge, Einträge löschen nach, Mit Details |
| Einstellungen › Scharfschalten | Automatik, Handy blockiert, vergessenes Handy, Haustür-Ausnahme, Aus- und Eingangsverzögerung, Ankunftsfenster, Fenster offen, Alarmdauer, Sperre, Sperre aufheben nach |
| Einstellungen › Nacht | Nacht nach Uhrzeit, Nachtzeiten, Wochenendzeiten, Hinweis vorher, Rollladen-Schwelle |
| Einstellungen › Rollläden bei Abwesend | Nach Ankunft hochfahren, Hochfahren auf, Bei Abwesend schließen, Schließen auf |
| Einstellungen › Überwachung & Licht | Sabotage, Batterie, Funk, Warnung beim Scharfschalten, Sabotage unscharf, Hinweislicht, alle Lichter, Kameraanbindung |
| Einstellungen › Benachrichtigung | bei Alarm, Hinweise, Push, Telegram, Pushover |
| Einstellungen › Alarmanruf | Schalter, Ansagetext, Taste, Durchgänge, Klingelzeit, Wiederholung |
| Einstellungen › Alexa-Ansagen | Ein/Aus, Lautstärken, welche Ereignisse angesagt werden |
| Einstellungen › Ansagetexte | die sechs Ansagetexte |

- Die Variablen werden **verschoben, nicht neu angelegt**. IDs, Ereignisse und Links bleiben.
- Bedienbar bleiben sie über ein kleines, verstecktes Skript „Aktion für Ordner-Variablen“ an der Alarmzentrale. Bitte nicht löschen; es wird beim Übernehmen neu angelegt. Hast du einer Variable selbst eine Aktion gegeben, bleibt deine.
- Formular › Darstellung: **„Einstellungen in der App zeigen“** blendet den Einstellungsordner ein oder aus (per Skript bleibt alles änderbar). Ab v1.9.21 ist das bei neuen Instanzen von Alarmzentrale und Kamera aus. **„Variablen in Ordnern bündeln“** aus: alles wieder direkt an der Instanz wie bis v1.6.

**Ordner in Simulation und Kamera (ab v1.8):** Auch hier liegen die Einstellungen im Ordner „Einstellungen“. Direkt an der Instanz bleiben nur die Bedienung und der Status.

| Instanz | direkt an der Instanz | Einstellungen › Unterordner |
| --- | --- | --- |
| Anwesenheitssimulation | Simulation aktiv, Urlaubsmodus, Status | Zeiten, Lichter, Urlaub (mit „Musik und Hund nur im Urlaub“), Musik, Hundebellen |
| Kamera | Kamera aktiv, Status, Letztes abgelegtes Bild | Alarm & Haustür (Telegram und Ablage), Klingel (Telegram und Ablage), Ablage allgemein (Bilder behalten) |

Die Schalter unter „Darstellung“ im Formular und das versteckte Aktionsskript gibt es dort genauso.

- `IPS_GetObjectIDByIdent('…', <Alarmzentrale>)` findet Variablen in Ordnern nicht. Nimm stattdessen `ALARM_GetVariableID(<Alarmzentrale>, '…')` oder für Änderungen `IPS_RequestAction(<Alarmzentrale>, '…', Wert)`.

- Die **Variable hat Vorrang**.
- Der Wert im **Formular ist der Startwert**. Er wird übernommen, wenn die Variable neu angelegt wird oder wenn du ihn im Formular änderst und speicherst.
- Ein Wert, den du in der App gesetzt hast, bleibt beim Speichern erhalten, solange du den Formularwert nicht änderst.

| Instanz | Ident | Einstellung | Einheit |
| --- | --- | --- | --- |
| Anwesenheit | `CfgAwayDelay` | Karenzzeit (abwesend nach) | min |
| Anwesenheit | `CfgMaxDataAge` | Störung, wenn FRITZ!Box-Daten älter als | min |
| Alarmzentrale | `CfgExitDelay` / `CfgEntryDelay` | Ausgangs- und Eingangsverzögerung | s |
| Alarmzentrale | `CfgArrivalWindow` | Ankunftsfenster WLAN | min |
| Alarmzentrale | `CfgAlarmDuration` | Alarmdauer | s |
| Alarmzentrale | `CfgOpenWindowWait` | Fenster offen: scharf ohne Fenster nach | min |
| Alarmzentrale | `CfgShutterThreshold` | Rollladen gilt als unten bis | % |
| Alarmzentrale | `CfgShutterGrace` | Lüften: Rollladen zählt nach dem Hochfahren noch als unten (ab v1.9.14, Standard 30 s, 0 = aus) | 0–300 s |
| Alarmzentrale | `CfgMaxFalseTriggers` | Sperre nach Auslösungen (0 = nie) | Anzahl |
| Alarmzentrale | `CfgLockMinutes` | Sperre aufheben nach (ab v1.9.21, Standard 30, 0 = erst beim Entschärfen) | 0–240 min |
| Alarmzentrale | `CfgNightStart` / `CfgNightEnd` | Nacht ab / bis | Uhrzeit |
| Alarmzentrale | `CfgWeekendSeparate`, `CfgWeekendStart` / `CfgWeekendEnd` | Wochenendzeiten | Schalter, Uhrzeit |
| Alarmzentrale | `CfgAutoArmAway`, `CfgNightAuto` | Automatik Abwesend, Nacht nach Uhrzeit | Schalter |
| Alarmzentrale | `CfgBlockByOperator`, `CfgDepartureHint`, `CfgSuppressIfPresent`, `CfgNightPrewarn` | weitere Automatik-Schalter | Schalter |
| Alarmzentrale | `CfgCameraSource` | Kameraanbindung (ab v1.9.17): 0 Intern, 1 Extern (Hikvision-Modul) | Auswahl |
| Alarmzentrale | `CfgCameraDoor` | Externe Kamera, Haustür aufnehmen: 0 nur bei Alarm, 1 beim Öffnen (Abwesend/Urlaub), 2 bei jedem Öffnen | Auswahl |
| Alarmzentrale | `CfgCameraTelegram`, `CfgCameraPhotos`, `CfgCameraPhotoInterval` | Externe Kamera: Bilder per Telegram (ab v1.9.18), Anzahl, Abstand | Schalter, Schieberegler |
| Alarmzentrale | `CfgCameraBell`, `CfgCameraBellTelegram`, `CfgCameraBellPhotos` | Externe Kamera beim Klingeln (ab v1.9.22): 0 nichts, 1 nur Bilder, 2 Video und Bilder; per Telegram; Anzahl | Auswahl, Schalter, Schieberegler |
| Alarmzentrale | `CfgHintLightEnabled`, `CfgAlarmAllLights` | Hinweislicht, alle Lichter bei Alarm | Schalter |
| Alarmzentrale | `CfgMonitorSabotage`, `CfgMonitorBattery`, `CfgMonitorUnreach` | Sabotage, Batterie, Funkverbindung überwachen | Schalter |
| Alarmzentrale | `CfgBatteryDelay` | Batterie leer melden nach (ab v1.9.13, Standard 60 min, 0 = sofort) | 0–1440 min |
| Alarmzentrale | `CfgSabotageAlwaysAlarm`, `CfgWarnOnArm` | Sabotage auch unscharf Alarm, Warnung bei Störung beim Scharfschalten | Schalter |
| Kamera | `Aktiv` | Kamera aktiv (alles ein/aus) | Schalter |
| Kamera | `CfgOnAlarm`, `CfgOnDoor` | Bilder bei Alarm, bei Haustür (Abwesend/Urlaub) | Schalter |
| Kamera | `CfgCount`, `CfgInterval` | Bilder pro Ereignis (ohne Obergrenze), Abstand (1–30 s) | Schieberegler |
| Kamera | `CfgOnBell`, `CfgBellCount`, `CfgBellInterval` | Bilder beim Klingeln, Anzahl (ohne Obergrenze), Abstand (1–30 s) | Schalter, Schieberegler |
| Kamera | `CfgArchiveEnabled` | Haustür-Bilder im Ordner ablegen | Schalter |
| Kamera | `CfgArchiveCount`, `CfgArchiveInterval`, `CfgArchiveKeepDays` | Bilder pro Öffnen, Abstand (beides ohne Obergrenze), Tagesordner behalten (Standard ab v1.9.21: 3 Tage, 0 = immer, gilt für Haustür und Klingel) | Schieberegler |
| Kamera | `CfgBellArchiveEnabled`, `CfgBellArchiveCount`, `CfgBellArchiveInterval` | Klingel-Bilder im eigenen Ordner ablegen, Anzahl, Abstand | Schalter, Schieberegler |
| Klingel | `CfgLockout` | Sperrzeit nach dem Klingeln (0–300 s) | Schieberegler |
| Klingel | `CfgTextMonitor`, `CfgTextScript` | Telegram-Text bei Erkennung über Anrufmonitor bzw. über `AKLG_Ring` aus einem Skript, `{zeit}` = Uhrzeit | Text |
| Alarmzentrale | `CfgLogSize`, `CfgLogDetails` | Protokoll: Anzahl Einträge, mit Details | Schieberegler, Schalter |
| Alarmzentrale, Anwesenheit | `CfgLogDays` | Protokoll: Einträge löschen nach (ab v1.9.21, Standard 14, 0 = nur nach Anzahl) | 0–365 Tage |
| Alarmzentrale | `CfgUsePush`, `CfgUseTelegram`, `CfgUsePushover`, `CfgNotifyInfo` | Alarmwege, Hinweise senden | Schalter |
| Alarmzentrale | `CfgPushAlarm`, `CfgPushInfo`, `CfgTelegramAlarm`, `CfgTelegramInfo`, `CfgPushoverAlarm`, `CfgPushoverInfo` | je Weg: bei Alarm / bei Hinweisen | Schalter |
| Simulation | `CfgStartMode`, `CfgStartTime`, `CfgEndTime` | Beginn (Uhrzeit, Sonnenuntergang oder Dunkelheit), Ende | Auswahl, Uhrzeit |
| Simulation | `CfgSunsetOffset` | Versatz zum Sonnenuntergang (auch negativ) | min |
| Simulation | `CfgRandomMinutes`, `CfgMinOn`, `CfgMaxOn`, `CfgMinOff`, `CfgMaxOff` | Zufall, Brenndauern, Pausen | min |
| Simulation | `CfgVacationBefore`, `CfgVacationAfter`, `CfgVacationRandom` | Urlaubsmodus | min |
| Simulation | `CfgAudioVacationOnly` | Musik und Hund nur im Urlaub | an/aus |
| Simulation | `CfgMusicEnabled`, `CfgMusicType`, `CfgMusicValue`, `CfgMusicVolume` | Musik an/aus, Art, Sender/Playlist/Routine, Lautstärke | an/aus, Auswahl, Text, % |
| Simulation | `CfgMusicMinOn`, `CfgMusicMaxOn`, `CfgMusicMinOff`, `CfgMusicMaxOff` | Spielzeit und Pause | min |
| Simulation | `CfgBarkEnabled`, `CfgBarkType`, `CfgBarkValue`, `CfgBarkVolume` | Hundebellen an/aus, Art, Routine, Lautstärke | an/aus, Auswahl, Text, % |
| Simulation | `CfgBarkMinGap`, `CfgBarkMaxGap` | Abstand zwischen zwei Bellern | min |
| Zentrale | `CfgAnnounceEnabled`, `CfgAnnounceVolume`, `CfgAnnounceAlarmVolume`, `CfgAnnounceRestore` | Ansagen an/aus, Lautstärke, Lautstärke bei Alarm, zurückstellen nach | an/aus, %, % , s |
| Zentrale | `CfgAnnounceScheduled`, `CfgAnnounceExit`, `CfgAnnounceArmed`, `CfgAnnounceDisarmed`, `CfgAnnounceOpen`, `CfgAnnounceEntry`, `CfgAnnounceAlarm` | welche Ereignisse angesagt werden | an/aus |
| Zentrale | `CfgTextExit`, `CfgTextArmed`, `CfgTextDisarmed`, `CfgTextOpen`, `CfgTextEntry`, `CfgTextAlarm` | Ansagetexte | Text |

Per Skript, zum Beispiel Eingangsverzögerung auf 20 Sekunden:

```php
IPS_RequestAction(12345, 'CfgEntryDelay', 20); // 12345 = ID der Alarmzentrale
```

Nicht als Variable gibt es nur die Verknüpfungen, die Listen der Melder, Taster, Personen und Lichter sowie Rufnummern, Bildordner und die Zugangsdaten für Telegram und Pushover. Die bleiben im Formular.

## Alarmanruf (ab v1.6)

Bei Alarm ruft die Alarmzentrale über eine **Symcon-VoIP-Instanz** an. Diese ist als IP-Telefon an der FRITZ!Box angemeldet.

- **Anruf und Benachrichtigung getrennt schaltbar:** „Alarmanruf“ und „Bei Alarm benachrichtigen“ (Ordner Einstellungen) (App oder Formular).
- **Zielnummern:** beliebig viele, in Reihenfolge, mit Namen, z. B. `Max 0171 1234567, Frau 0160 7654321`. Ab v1.9.21 nur noch im Formular änderbar.
- **Ausgehende Rufnummer:** Vorwahl der FRITZ!Box für diesen Anruf, z. B. `*122#` (FRITZ!Box › Telefonie › Eigene Rufnummern, Spalte „Vorwahl“). Leer = Standardnummer des IP-Telefons.
- **Anrufkette:** Nummer 1 klingelt (Standard 30 s), sonst Nummer 2 usw. Danach weitere Durchgänge (Standard 2).
- **Ansage:** per Text-to-Speech, z. B. „Achtung, Alarm! Auslöser: Küche, 02:14. Zum Bestätigen die Taste 1 drücken.“ Oder eine eigene WAV-Datei. Wird wiederholt (Standard 3-mal).
- **Bestätigen mit Taste 1:** Die Kette endet, alle bekommen den Hinweis „Max hat den Alarm am Telefon bestätigt“. Eine Mailbox drückt keine Taste, deshalb geht es dann weiter mit der nächsten Nummer.
- **Unscharf schalten** oder Schalter „Alarmanruf“ aus beendet die Kette sofort.
- **Testanruf:** Knopf im Formular, ruft die erste Zielnummer mit der Ansage „TEST“ an.

Der **Ausgang Alarmanruf** bleibt wie bisher erhalten. Nutzt du den eingebauten Anruf, schalte dein eigenes Anruf-Ereignis ab, sonst klingelt es doppelt.

## Benachrichtigung

- **Push an die Symcon-App:** über `VISU_PostNotificationEx` der Kachel-Visualisierung, wahlweise `WFC_PushNotification` für das alte WebFront. Das braucht ein gültiges Abo und ein in Symcon registriertes Handy.
- **Telegram:** Bot-Token und Chat-IDs.
- **Pushover (optional):** Ein Alarm geht mit Priorität 2 raus und wird wiederholt, bis jemand bestätigt.
- **Warnungen mit Ton (ab v1.9.5):** Eingangsverzögerung, „Quittiert“, „Scharf trotz Störung“ und „Taster abgelehnt“ kommen in Telegram mit Ton, in der App mit Warn-Symbol und bei Pushover mit hoher Priorität. Nur Hinweise sind lautlos. Beim Alarm startet zuerst die Anrufkette, dann gehen die Mitteilungen raus (je Weg höchstens 8 s Wartezeit).
- **Welcher Weg was meldet (ab v1.9.4):** Je Weg zwei Schalter, „bei Alarm“ (auch Warnungen: Eingangsverzögerung, Quittiert, Scharf trotz Störung) und „bei Hinweisen“ (alles andere). Standard: alles an. Der Hauptschalter „Bei Alarm benachrichtigen“ und „Hinweise senden“ gelten weiter für alle Wege. Geht ein Alarm an keinen Weg, steht „ging an keinen Meldeweg“ als Störung im Protokoll. Kamera- und Klingelbilder laufen unabhängig davon weiter über Telegram.

### Kamerabild per Telegram (ab v1.4)

Das macht die eigene Instanz **Kamera** (wie die Anwesenheitssimulation in der Alarmzentrale unter Verknüpfungen auswählen). Mit ihrer Variable **Kamera aktiv** schaltest du die Bilder ein und aus.

Bei Alarm und beim Öffnen der Haustür im Modus Abwesend oder Urlaub schickt sie Bilder an die Telegram-Chats, standardmäßig 3 Bilder im Abstand von 5 s. Bei der Haustür kommen die Bilder auch dann, wenn die Tür über dein Handy im WLAN freigegeben wird, so siehst du, wer kommt.

**Hikvision-PTZ:** IP-Adresse, Kanal, Benutzer und Passwort eintragen. In der Alarmzentrale bekommt jeder Melder in der Spalte **Kamera-Preset** die Nummer des Presets, das ihn zeigt (z. B. 1 = Wohnen, 2 = Schlafen, 3 = Haustür, 0 = nicht fahren). Bei Auslösung fährt die Kamera das Preset an (`PUT /ISAPI/PTZCtrl/channels/1/presets/<Nr>/goto`), wartet die eingestellte Zeit (Standard 3 s) und holt dann das Bild (`/ISAPI/Streaming/channels/101/picture`). Optional fährt sie danach auf ein Grund-Preset zurück. Anmeldung per Digest, über `https://` auch per Basic. Ab v1.9.21 schickt das Modul das Passwort über unverschlüsseltes `http://` nie mehr als Basic, also nie im Klartext.

**Zertifikat prüfen (ab v1.9.21):** Kann die Kamera `https`, trag die Adresse mit `https://` ein und drücke **„Fingerabdruck speichern“**. Das Modul vergleicht das Zertifikat dann bei jeder Verbindung, bevor es Zugangsdaten sendet. Passt es nicht, wird nichts gesendet, und der Grund steht im Protokoll. Ohne gespeicherten Fingerabdruck warnt das Formular.

**Bilder nur von Meldern im Blick der Kamera (ab v1.9.15):** Bei Alarm (auch Sabotage) gibt es nur Bilder, wenn die Kamera den auslösenden Melder sieht. Das steuert in der Alarmzentrale unter Melder die Spalte **Bilder bei Alarm**: „Automatisch“ (Standard) heißt Bilder bei Meldern mit Kamera-Preset und bei der Haustür (Haken „Verzögert“), „Ja“ immer, „Nein“ nie. Bei allen anderen Meldern bleibt die Kamera stehen, im Protokoll steht „Keine Kamerabilder: Kind ist nicht im Blick der Kamera“. Feste Kamera ohne Presets: bei den Meldern, die sie sieht, „Ja“ wählen.

**Klingel (ab v1.5):** Die Instanz **Klingel** hängt an einem Client Socket zum Anrufmonitor (Port 1012) der FRITZ!Box, an der die Türsprechanlage eingerichtet ist. Klingelt jemand, ruft die Türsprechanlage über ihre ausgehende Rufnummer an. Diese Zeile (`CALL;…;Nebenstelle;Rufnummer;…`) erkennt das Modul und die Kamera schickt Bilder, unabhängig davon, ob die Anlage scharf ist: standardmäßig 3 Bilder im Abstand von 3 s, optional nach dem Anfahren eines eigenen Klingel-Presets. Rufnummern werden nur nach Ziffern verglichen, `+49 30 1234567` und `0301234567` sind gleich. Nach einem Klingeln gilt eine Sperrzeit (Standard 30 s). Interne Klingeltasten, die nur eine Rufgruppe anrufen, meldet die FRITZ!Box nicht im Anrufmonitor. Dafür meldest du Symcon als IP-Telefon an der Box an (Instanz **VoIP**), nimmst es in die Rufgruppe auf und rufst im Verarbeitungsskript der VoIP-Instanz bei `$_IPS['EVENT'] == 'Incoming'` die Funktion `AKLG_Ring` auf. Die Schritt-für-Schritt-Anleitung für beide Wege steht in INSTALLATION.md im Abschnitt „Klingel“. Ab v1.5.2 hat jeder Weg seinen eigenen Telegram-Text („Text: Klingel über Anrufmonitor“, „Text: Klingel über Skript“), z. B. „Klingel Eltern“ und „Klingel Max“. Gespeichert werden ab v1.9.21 nur Zeilen, die zur Türsprechanlage passen, nicht mehr alle Telefonate des Haushalts. Zum Finden der Rufnummer gibt es den Knopf **„Einrichtung starten“**: 10 Minuten lang zeigt „Letzter Eintrag Anrufmonitor“ dann jeden Anruf. Im Debug sind fremde Rufnummern gekürzt. Die Variable **Klingel** ist 10 s lang `true`, damit kannst du auch eigene Ereignisse auslösen.

**Bilder im Ordner ablegen (ab v1.5.4):** Bei **jedem** Öffnen der Haustür (Melder mit Haken „Verzögert“), auch unscharf, legt die Kamera Bilder auf dem Symcon-Rechner ab: `<Ordner>\<Tagesordner>\Haustuer_<HH-MM-SS>_<Nr>.jpg`, z. B. `D:\Pictures\Cams\Eingang_EG\2026-12-08\Haustuer_14-15-00_1.jpg`. Ordner, Format des Tagesordners (PHP-Datumsformat: `Y-m-d`, `d.m.Y`, `Y\m` …), Anzahl und Abstand sind einstellbar (Ordner und Format ab v1.9.21 nur im Formular). Mit „Tagesordner behalten“ werden ältere Tagesordner einmal am Tag gelöscht (Standard ab v1.9.21: 3 Tage, 0 = nie). Bestehende Kameras behalten beim Update ihren bisherigen Wert. Neue Ordner legt das Modul so an, dass andere Benutzer des Rechners sie nicht öffnen können (Rechte 0750, wirkt unter Linux und macOS; unter Windows gelten die Rechte des übergeordneten Ordners). Gelöscht werden nur Ordner, deren Name genau zum Format passt, und darin nur jpg/png-Dateien. Ab v1.5.5 gibt es das Gleiche für die **Klingel** mit eigenem Schalter, eigenem Ordner (z. B. `D:\Pictures\Cams\Klingel\`), eigener Anzahl und eigenem Abstand. Die Dateien heißen `Klingel_<HH-MM-SS>_<Nr>.jpg`. Das Schicken per Telegram beim Klingeln läuft unabhängig davon weiter. Tagesordner-Format und Aufräumen gelten für beide Ordner. Unabhängig davon schickt Telegram bei der Haustür weiterhin nur im Modus Abwesend/Urlaub. Der Schalter „Kamera aktiv“ schaltet auch das Ablegen ab.

**Andere Kameras:** Snapshot-URL (JPEG) oder ein **Medienobjekt** in Symcon (z. B. vom Image Grabber), ohne Schwenken.

Bot-Token und Chat-IDs nimmt die Kamera von der Alarmzentrale, außer du trägst in der Kamera-Instanz eigene ein. Ist die Kamera nicht erreichbar, kommt stattdessen der Text „Kamerabild nicht abrufbar“. Die Bilder werden im Hintergrund geholt, Alarm, Push und Ansage warten nicht darauf. Mit dem Knopf **Bild per Telegram senden** (wahlweise mit Preset) prüfst du die Einstellungen.

### Externe Kamera über das Hikvision-Modul (ab v1.9.17)

In der Alarmzentrale unter Verknüpfungen (und in der App unter Einstellungen › Überwachung & Licht) gibt es den Auswahlschalter **Kameraanbindung**:

- **Intern** (Standard): wie bisher über die Instanz Kamera dieser Bibliothek.
- **Extern (Hikvision-Modul):** Alarm und Haustür gehen nur noch an die ausgewählte HikvisionPTZ-Instanz (Modul „Hikvision PTZ“, ab v1.9.22 Version 3.1), ab v1.9.22 auch die Klingel. Das interne Kamera-Modul bekommt davon nichts, es entstehen keine doppelten Bilder.

| Ereignis | Aufruf bei „Extern“ |
| --- | --- |
| Abwesend, Nacht oder Urlaub ist scharf (nach der Ausgangsverzögerung) | `HIKPTZ_SetArmed(…, true)` |
| Unscharf | `HIKPTZ_SetArmed(…, false)` |
| Alarm oder Sabotage | `HIKPTZ_FireEvent(…, 'alarm', Meldername, Preset, true)`, Ordner = Name des Melders |
| Haustür geöffnet | `HIKPTZ_FireEvent(…, 'door', Meldername, Preset, Video)`. Video je nach Einstellung „Haustür aufnehmen“: nur bei Alarm, beim Öffnen im Modus Abwesend/Urlaub (Standard) oder bei jedem Öffnen |
| Klingeln (ab v1.9.22) | `HIKPTZ_FireEvent(…, 'bell', 'Klingel', 0, Video)` |

Die Spalten **Kamera-Preset** und **Bilder bei Alarm** der Melder gelten für beide Anbindungen. Anzahl und Abstand der Bilder, Video, Ordner und Aufräumen stellst du im Hikvision-Modul ein.

**Eine Kamera, ein Modul (ab v1.9.22):** Bei „Extern“ macht das interne Kamera-Modul nichts mehr: keine Bilder, keinen Ordner, keinen Schwenk, auch nicht beim Klingeln. Seine Instanz darf eingetragen bleiben oder gelöscht werden. Nur wenn eine zweite Alarmzentrale dieselbe Instanz noch auf „Intern“ nutzt, arbeitet es weiter. Das Hikvision-Modul nimmt die Bilder aus dem laufenden Video, statt sie einzeln bei der Kamera abzurufen.

**Haustür im Ordner:** Jedes Öffnen wird dem Hikvision-Modul gemeldet. Ob es ohne Video Bilder ablegt, steht dort unter „Haustür: bei jedem Öffnen Bilder ablegen“ (Standard aus).

**Klingel (ab v1.9.22):** Einstellung „beim Klingeln“: Nichts, Nur Bilder oder Video und Bilder (Standard), unabhängig davon, ob die Anlage scharf ist. Telegram hat dafür einen eigenen Schalter und eine eigene Anzahl (Standard 5). In der Instanz Klingel die **„Alarmzentrale dieser Wohnung“** eintragen.

**Bilder per Telegram:** Die verschickt die Alarmzentrale: bei Alarm und bei der Haustür im Modus Abwesend/Urlaub (nicht bei „Nur bei Alarm“) und beim Klingeln, bei Alarm nur für Melder im Blick der Kamera. Das erste Bild kommt sofort, bei einem Preset folgt das zweite frühestens nach 3 s (Schwenk). Anzahl (Standard 5, ohne Obergrenze) und Abstand (Standard 5 s) sind unabhängig von den Bildern im Ordner. Läuft gerade eine Alarm-Serie, haben ihre Bilder Vorrang vor Haustür und Klingel. Im Hikvision-Modul muss „Schnappschuss-Bild anlegen“ an sein (Standard). Es gelten Bot-Token und Chat-IDs der Alarmzentrale.

Fehlt die Instanz oder antwortet die Kamera nicht, laufen Alarm, Anruf und Mitteilungen normal weiter, der Grund steht als Störung im Protokoll. Teilen sich zwei Alarmzentralen eine Hikvision-Instanz, wird sie erst unscharf, wenn beide unscharf sind.

### Ereignisprotokoll (ab v1.4)

Die Variable **Protokoll** zeigt die letzten Ereignisse mit Datum, Uhrzeit und farbiger Art: Alarm (rot), Scharf (blau), Unscharf (grün), Störung (orange), Kamera (lila), Anwesenheit (türkis, ab v1.8.7) und Info (grau). Bei scharf und unscharf steht dabei, wer oder was es war: „App“, „Taster Diele“, „Max (WLAN)“, „Zeitplan“ oder „Automatik“. Welche Person die App bedient hat, verrät Symcon dem Modul leider nicht. Der Schalter „Protokoll mit Details“ blendet Info-Einträge wie Einstellungsänderungen aus. Einträge werden ab v1.9.21 nach 14 Tagen gelöscht (einstellbar, 0 = nur nach Anzahl). **Letztes Ereignis** zeigt den neuesten wichtigen Eintrag in einer Zeile, **Protokoll leeren** löscht die Liste.

### Was zusätzlich im Protokoll steht (ab v1.8.8)

Jede Gruppe hat einen eigenen Schalter (Einstellungen › Protokoll bzw. Formular › Protokoll), Standard an:

- **Melder** (braun): Fenster und Türen auf/zu, nur solange die Anlage scharf ist (auch Ausgangs-/Eingangsverzögerung und Alarm), z. B. „Schlafzimmer 1 geöffnet (Nacht scharf)“. Dazu ein Vermerk, wenn ein Öffnen bewusst keinen Alarm auslöst (Rollladen unten/Schlitz, Melder gesperrt).
- **Mitteilung** (graublau): was an App, Telegram oder Pushover ging („„ALARM“ an App, Telegram: …“) und jede Alexa-Ansage mit Gerät.
- **Kamera** (lila): Bilder per Telegram (auch Klingelbilder), Schwenk auf Preset mit Grund, Rückfahrt in die Grundstellung (Info), Haustür-/Klingelbilder im Ordner mit Anzahl und Ort.
- **Klingel** (pink): „Klingel Max, 07:20 (VoIP)“ bzw. Anrufmonitor.
- **Simulation** (oliv): Anwesenheitssimulation an/aus.

Immer drin, ohne Schalter: Störungen, **Behoben** (grün, „Störung behoben: …“) und alles, was fehlgeschlagen ist: Push, Telegram (mit Hinweis „Token prüfen“ bzw. „Chat-ID prüfen“), Pushover, Ansage, Kameraschwenk, Telegram-Bild (einmal je Serie), Ablage im Ordner.

### Anwesenheit über UniFi und Geofence (ab v1.9)

**Quelle UniFi:** Die Anwesenheit fragt den UniFi-Controller alle 15 s (einstellbar) nach den verbundenen Geräten, über die offizielle Network-API mit API-Schlüssel (`X-API-KEY`, `/proxy/network/integration/v1/sites/{site}/clients`, ab UniFi Network 10.1) oder ersatzweise mit einem lokalen Benutzer (`/api/auth/login`, `stat/sta`). Eigene Zertifikate im Heimnetz werden akzeptiert. Ab v1.9.21 lässt sich ihr **Fingerabdruck speichern** (Knopf im Formular): Das Modul vergleicht ihn dann bei jeder Verbindung, bevor es Schlüssel oder Passwort sendet. Nach einem Zertifikatswechsel am Controller den Knopf erneut drücken, bis dahin gilt UniFi als nicht erreichbar.

**Gäste und WLAN-Namen (ab v1.9.21):** Geräte im Gäste-WLAN zählen nicht mehr. Meldet der Controller bei keinem Gerät, ob es ein Gast ist, steht das im Formular. Mit **„Nur diese WLANs“** zählen nur Geräte in den eingetragenen Netzen. Das geht nur mit der Anmeldung „Lokaler Benutzer“, weil die Schnittstelle mit API-Schlüssel keinen WLAN-Namen liefert. Mit API-Schlüssel zeigt die Instanz dann einen Fehler, statt still alles zu zählen.

 Antwortet UniFi länger als 3 Abfragen (mindestens 60 s) nicht, springt die FRITZ!Box als **Reserve** ein, wenn eingetragen und eingeschaltet. Es zählt immer nur eine Quelle, nie beide gemischt. Ohne Reserve friert die Anwesenheit wie bisher ein und die Alarmzentrale meldet „UniFi nicht erreichbar“ und schaltet nicht automatisch.

**Geofence:** Ab v1.9.3 über den eigenen WebHook der Anwesenheit (`/hook/alarmanlage-geo`, GET oder POST, Formular oder JSON). Ab v1.9.21 hat **jede Person ihren eigenen Schlüssel**. Die fertigen Adressen stehen im Formular unter „Geofence-Adressen je Person“. Ein Schlüssel gilt nur für diese Person und lässt sich dort einzeln erneuern. Die frühere gemeinsame Anmeldung (Benutzer/Passwort, Person über `person=Name` oder die Geräte-ID in der Spalte „Geofence-Gerät“) geht für den Übergang weiter, braucht aber mindestens 12 Zeichen. Ein kürzeres vorhandenes Passwort gilt nach dem Update noch 30 Tage. Richtung über `event=enter|exit` in der Adresse oder `entry=1|0` von EgiGeoZone. Optional nur eine bestimmte Zone (`name`). Meldungen mit Zeitstempel, die älter als 10 min sind, sowie wiederholte Meldungen werden verworfen. Jeder Aufruf steht im Anwesenheitsprotokoll (Kategorie „Geo-Aufruf“), aber nur mit Person, Zone und Richtung. Standort und Gerätekennung werden nicht gespeichert. Nach 5 falschen Anmeldungen ist nur dieser Absender 15 min gesperrt. Alternativ pro Person eine Ja/Nein-Variable „zuhause“ aus einem anderen Modul (hat Vorrang). Regeln:
- Handy aus dem WLAN, Geofence „weg“ (oder keine Variable): gegangen nach der Karenzzeit, wie bisher.
- Handy aus dem WLAN, Geofence „zuhause“: zählt weiter als zuhause, längstens die **Überbrückungszeit** (Standard 20 min) ab dem Verschwinden aus dem WLAN. Danach entscheidet das WLAN allein. So gilt man beim Nachbarn im Radius nicht ewig als zuhause.
- Verlässt man während der Überbrückung den Geofence, ist man sofort gegangen (wenn die Karenzzeit schon um ist).
- **Ankommen** geht nur über das WLAN (außer bei „Nur Geofence“). Der Geofence allein öffnet nie die Haustür-Freigabe und entschärft nichts.
- Der Radius wird in der App eingestellt, nicht im Modul.
- **Nach einem Ausfall der WLAN-Quelle (ab v1.9.10):** Liefert UniFi (bzw. die FRITZ!Box als Quelle) nach einer Lücke von mehr als 2 min wieder Daten, gilt ein Handy, das dann fehlt, sofort als gegangen: Karenzzeit ab den letzten gültigen Daten, keine Geofence-Überbrückung (der Geofence-Stand ist genauso alt). Fehlen alle, die zuhause waren, gilt zur Sicherheit die normale Karenzzeit. Während der FRITZ!Box-Reserve bleiben Handys, die die FRITZ!Box nicht als Host kennt, auf dem letzten Stand.
- **Überbrückung 0 = unbegrenzt** (ab v1.9.1): Dann gilt man erst als weg, wenn das WLAN weg ist **und** der Geofence „weg“ meldet. Achtung: Bleibt die Geofence-App bei „zuhause“ hängen (z. B. Handy zuhause ausgegangen), schaltet die Anlage nie automatisch scharf.

**Im Umfeld und erwartete Ankunft (ab v1.9.1):**
- Pro Person mit Geofence gibt es die Variable **„… im Umfeld“** (Ident `U` + MAC). Sie folgt dem Geofence und ist für eigene Ereignisse gedacht, z. B. Hoflicht oder Heizung.
- Kommt eine Person, die bedienen darf, ins Umfeld, während sie als abwesend gilt, steht „**Ankunft erwartet**“ für die **Wartezeit nach Ankunft im Umfeld** (Standard 5 min, 0 = aus). Wird in dieser Zeit die Haustür geöffnet, läuft die restliche Wartezeit statt der normalen Eingangsverzögerung (nur Abwesend und Nacht, nie Urlaub).
- Entschärft wird **nie** über den Geofence: Erst wenn das Handy ins WLAN kommt, wird wie bisher entschärft. Kommt es nicht, löst die Tür nach Ablauf aus, und im Protokoll steht „war im Umfeld, aber nicht angekommen“.
- Handy leer: weder WLAN noch Geofence, also wie bisher: normale Eingangsverzögerung, mit „Quittieren“ in der App oder am Taster entschärfen.

Einstellungen (auch als Variablen an der Instanz, in der App änderbar): UniFi abfragen alle, FRITZ!Box als Reserve, Geofence nutzen, Geofence überbrückt längstens (0 = unbegrenzt), Wartezeit nach Ankunft im Umfeld (0 = aus).

**Anreise / „Person nähert sich“ (ab v1.9.11):**
- Zweite, große Zone in der Geofence-App (Standardname `Anreise`, etwa 10 bis 20 km), Aufruf über denselben WebHook. Erkannt am Zonennamen der App (`name`) oder an `zone=Anreise` in der Adresse, unabhängig von „Nur diese Zone“.
- Ausgang **„Person nähert sich“** (Ident `NaehertSich`) und **„Nähert sich“** (`NaehertSichWer`, Namen). An, wenn eine zählende Person der Wohnung (kein Gast) die Zone betritt und nicht zuhause ist. Aus bei Ankunft, beim Verlassen der Zone oder nach der Höchstdauer (`CfgApproachTimeout`, Standard 60 min, 0 = ohne Zeitlimit).
- Nur ein Ausgang für eigene Ereignisse (z. B. Heizung): entschärft nichts, ändert weder „Jemand zuhause“ noch „Ankunft erwartet“. Protokoll-Kategorie „Anreise“.

### Anwesenheitsprotokoll (ab v1.8.7)

Die Anwesenheit-Instanz hat eine eigene Variable **Protokoll**, sekundengenau und mit allen Einzelheiten: **Kommt** (grün, Handy nach echter Abwesenheit im WLAN, mit Dauer der Abwesenheit), **Geht** (blau, Karenzzeit abgelaufen, mit Uhrzeit, seit wann das Handy weg ist, und „Niemand mehr zuhause“), **WLAN weg** (grau, Handy hat das WLAN verlassen, Karenzzeit läuft), **Aussetzer** (orange, Handy kam vor Ablauf der Karenzzeit zurück, mit Dauer, ab v1.9 auch „Geofence hat überbrückt“), **Geofence** (lila, ab v1.9: Zone betreten/verlassen, WLAN weg aber Geofence zuhause mit Uhrzeit „längstens bis“) und **Störung** (rot, WLAN-Quelle nicht erreichbar oder Daten zu alt, Wechsel auf die FRITZ!Box-Reserve mit Grund). Viele Aussetzer bei einer Person deuten auf ein WLAN-Problem oder Energiesparen am Handy hin; Aussetzer knapp unter der Karenzzeit zeigen, dass die Karenzzeit zu knapp ist. Einstellungen: Anzahl Einträge (bis 500), „mit WLAN-Aussetzern“, löschen nach Tagen (ab v1.9.21, Standard 14), Protokoll leeren.

Ins Protokoll der Alarmzentrale kommt nur das Wichtige, in Türkis als **Anwesenheit**: „Max gegangen (seit 10:03 nicht im WLAN)“, „Niemand mehr zuhause“, „Frau angekommen (erste Person zurück)“. So steht es direkt neben „Abwesend wird scharf“ oder „Unscharf (Max (WLAN))“. Abschaltbar in der Alarmzentrale (Protokoll › „Anwesenheit (kommt/geht)“) oder in der Anwesenheit („Kommen/Gehen ins Protokoll der Alarmzentrale“). „Letztes Ereignis“ bleibt bei Alarm, scharf/unscharf und Störungen.

Mit dem Haken „Auch Hinweise senden“ legst du fest, ob auch Hinweise wie „Frau ist zuhause“ oder „Fenster offen“ verschickt werden. Alarme gehen immer raus.

## Alexa (Echo Remote 2)

Beide Teile brauchen das Modul **Echo Remote 2** aus dem Module Store. Statt Alexa kannst du jeweils ein eigenes Skript eintragen, dann ruft das Modul nur dein Skript auf (z. B. für Sonos oder eine andere Sprachausgabe).

### Musik und Hundebellen in der Anwesenheitssimulation

- Läuft nur im Zeitfenster der Simulation und nicht, solange deine Tag-Variable `true` ist. Optional nur im Urlaubsmodus.
- **Musik:** auf einem zufälligen Echo mit Haken „Musik“. Art wählbar: TuneIn-Sender (`ECHOREMOTE_TuneIn`), TuneIn-Favorit (`TuneInPreset`), Amazon-Playlist (`PlayAmazonPrimePlaylist`), Alexa-Routine (`StartAlexaRoutine`) oder eigenes Skript. Spielzeit und Pause sind zufällig zwischen den eingestellten Minuten. Die Lautstärke wird beim Start gesetzt und beim Stoppen auf den alten Wert zurückgestellt.
- **Hundebellen:** in zufälligen Abständen auf einem zufälligen Echo mit Haken „Hund“, mit eigener Lautstärke (danach zurück). Dafür legst du in der Alexa-App eine Routine an: Auslöser „Wenn du sagst: Hund bellen“, Aktion **Töne › Tiere › Hund**. Den Sprachbefehl trägst du im Modul ein.
- Musik aus: am Ende des Zeitfensters, bei Tag, beim Stoppen der Simulation (also beim Entschärfen) und bei Alarm.
- Eigenes Skript bekommt `$_IPS['ACTION']` (`music_start`, `music_stop` oder `bark`), `$_IPS['DEVICE']` (Echo-Instanz oder 0), `$_IPS['VALUE']` und `$_IPS['VOLUME']`.

### Ansagen der Alarmzentrale

| Ereignis | Standardtext |
| --- | --- |
| Ausgangsverzögerung | Alarmanlage {modus} wird in {sekunden} Sekunden scharf. |
| Scharf und Moduswechsel | Alarmanlage ist scharf, Modus {modus}. |
| Unscharf | Alarmanlage ist ausgeschaltet. |
| Offene Fenster (wird angehängt) | Achtung, noch offen: {melder}. |
| Eingangsverzögerung | Bitte Alarmanlage entschärfen. |
| Alarm | Alarm! Einbruch erkannt: {melder}. |

- Jedes Ereignis einzeln schaltbar, Texte frei änderbar (Platzhalter `{modus}`, `{sekunden}`, `{melder}`, `{zeit}`).
- Lautstärke für Ansagen und eigene, lautere Lautstärke für Alarm. Vorher wird die aktuelle Lautstärke aus der Variable `EchoVolume` gemerkt und nach der eingestellten Zeit zurückgestellt.
- Wahlweise Sprachausgabe (`TextToSpeech`) oder Ankündigung mit Gong (`Announcement`).
- Schaltet der Nacht-Zeitplan (abends scharf, morgens unscharf), bleibt Alexa standardmäßig still, damit niemand geweckt wird. Einschaltbar mit „Ansage auch bei Nacht-Zeitplan“.
- Eigenes Skript bekommt `$_IPS['TEXT']`, `$_IPS['VOLUME']` und `$_IPS['EVENT']` (Exit, Armed, Disarmed, Entry, Alarm, test).
- Tipp: Echo im Schlafzimmer nicht für „Bitte entschärfen“ eintragen, sonst weckt die Heimkehr deiner Frau nachts das Haus.

## Alexa-Sprachsteuerung (ab v1.9.2)

Die Variable **Alarmanlage (Alexa)** (`AlexaSchloss`, Profil `~Lock`) wird in der Symcon-Alexa-Instanz als **Schloss** eingetragen. Abschließen schaltet scharf (Einstellung „Alexa schaltet scharf als“: je nach Nachtzeit, immer Abwesend oder immer Nacht). Aufschließen schaltet unscharf bzw. quittiert einen Alarm. Den 4-stelligen **Sprachcode** dafür verlangt Alexa selbst („Per Sprache entriegeln“ in der Alexa-App). Ausschalten per Alexa lässt sich ganz abschalten. Das Schloss zeigt immer den echten Zustand: abgeschlossen, solange die Anlage nicht unscharf ist. Einrichtung: INSTALLATION.md, Abschnitt 4a.

## Mehrere Wohnungen (ab v1.9.6)

Jedes Modul kann mehrfach angelegt werden, z. B. je eine Alarmzentrale, Anwesenheit, Simulation, Kamera und Klingel für Erdgeschoss und Keller. Die Instanzen teilen nichts außer den gemeinsamen Variablenprofilen (`ALARM.*`, `APRES.*`, `ASIM.*`, die für alle gleich sind). Sperren, Timer, Attribute, Ordner, Ansage-Dateien und Protokolle sind je Instanz getrennt.

- **Wohnungsname:** Feld „Name der Wohnung in Mitteilungen“ (leer = Instanzname, bei „Alarmzentrale“ der Name der Kategorie darüber). Bei „Name voranstellen: Automatisch“ steht er vor Push, Telegram, Pushover, Kamerabild-Texten und dem Alarmanruf, sobald es mehr als eine Alarmzentrale gibt; vor Ansagen nur, wenn derselbe Echo bei beiden eingetragen ist. Platzhalter `{wohnung}` in allen Texten.
- **Störung** nur, wenn zwei Alarmzentralen dieselben Melder, Taster, dasselbe Hinweislicht, dieselbe Anwesenheit oder Simulation eintragen.
- **Gemeinsamer Echo:** Die ursprüngliche Lautstärke wird für alle Instanzen gemeinsam gemerkt (Datei `alarmanlage_echo.json` im Symcon-Verzeichnis) und erst zurückgestellt, wenn die letzte fertig ist. Ansagen der anderen Wohnung werden höchstens 8 s abgewartet, Alarm-Ansagen nie.
- **Geofence:** Ist `/hook/alarmanlage-geo` schon vergeben, nimmt die zweite Anwesenheit `/hook/alarmanlage-geo-<ID>`.
- **Personen in beiden Wohnungen:** Das WLAN ist gemeinsam. Wer in beiden Anwesenheiten „Darf bedienen“ hat, blockiert in beiden die Automatik und gibt beide Haustüren frei; die Anwesenheit weist darauf hin. Jede Person nur in ihrer Wohnung eintragen, bedienen per App/Alexa/Taster geht trotzdem.
- **Klingel:** Felder „VoIP-Instanz“ und „Alarmzentrale“; im VoIP-Skript `AKLG_VoIPRing($id, $_IPS['INSTANCE'])`. Protokoll nur bei der eigenen Alarmzentrale.

Anleitung: INSTALLATION.md, Abschnitt 4b.

## Türfreigabe für Gäste (ab v1.9.7)

Personenliste der Anwesenheit, Spalte **„Nur Türfreigabe (Gast)“**: für Personen der anderen Wohnung. Sie zählen nie zur Anwesenheit, blockieren keine Automatik, werden bei „Trotzdem scharf“ nicht als vergessen markiert und melden Kommen/Gehen nicht an die Alarmzentrale. In der Alarmzentrale (Bereich „Türfreigabe für Gäste“) geben sie nur die Haustür (Melder „Verzögert“) frei, **ohne zu entschärfen**: Zustand und „Ausgang Abwesend“ bleiben, alle anderen Melder bleiben scharf.

- Automatisch: Gast-Handy kam innerhalb des Ankunftsfensters ins WLAN (Standard). Wahlweise „solange Gast-Handy im WLAN“ (unsicher, weil das WLAN gemeinsam ist).
- Per Knopf **„Haustür freigeben (bleibt scharf)“** (Variable `TuerFreigabe`, direkt an der Alarmzentrale) oder `ALARM_ReleaseDoor`: beendet eine laufende Eingangsverzögerung bzw. gibt die Haustür ab jetzt frei.
- Danach ist die Haustür „Haustür frei für“ Minuten frei (Standard 5). Scharf-/Unscharfschalten und Alarm beenden die Freigabe. Einstellbar auch „Auch im Urlaubsmodus“ (Standard an).

### Prüfung der Personenliste (ab v1.9.8)

Zählt in einer Anwesenheit **niemand** zur Anwesenheit (alle ohne Haken „Zählt zur Anwesenheit“ oder alle „Nur Türfreigabe“), steht beim Speichern eine **ACHTUNG**-Meldung im Protokoll und im Formular: Die Wohnung gilt dann immer als leer, auch wenn alle Handys im WLAN sind. Die Startzeile je Person nennt ihre Rolle (zählt / nur bedienen / Gast / beide Haken aus), und „Niemand mehr zuhause“ nennt Handys, die im WLAN sind, aber nicht zählen. Der Hinweis „steht auch in …“ nennt beide Instanzen und sagt, dass nur in der Liste der **anderen** Wohnung geändert wird.

### Bei Ankunft automatisch entschärfen, Erkennung je Person (ab v1.9.9)

Schalter **„Bei Ankunft automatisch entschärfen“** (ab v1.9.21 Standard **aus**): Abwesend scharf wird unscharf, auch ohne Türöffnen, wenn eine Person mit „Zählt zur Anwesenheit“ frisch ins WLAN kommt **und** ihr Geofence „zuhause“ meldet, beides innerhalb des Ankunftsfensters (Standard 5 min). Fehlt eines davon, bleibt die Anlage scharf, und das Protokoll nennt den Grund. „Nur Geofence“ entschärft nie allein. Meldungen über die alte gemeinsame Anmeldung zählen dafür nicht. Nicht im Urlaub, nachts, im Gastmodus, bei laufendem Alarm (dann Hinweis „bitte quittieren“), nicht für Gäste und vergessene Handys. Personenliste der Anwesenheit, Spalte **„Erkennung“**: WLAN mit Geofence (Standard) / Nur WLAN / Nur Geofence (ohne WLAN, ca. 100 m genau, trennt die Wohnungen nicht). Details in INSTALLATION.md, Abschnitt 4c. Fehlgeschlagene Alexa-Ansagen nennen jetzt den Grund im Protokoll.

### Rollläden bei Abwesend (ab v1.9.12)

Liste **„Rollläden bei Abwesend“** (LEVEL-Variablen) in der Alarmzentrale. Nach dem Entschärfen aus Abwesend/Urlaub (auch automatisch bei Ankunft) fahren sie hoch, wenn deine Variable „es ist Tag“ an ist **und** dein Wochenplan gerade auf einer „hoch“-Aktion steht (Aktionsnamen einstellbar, statt Wochenplan auch Bool-Variable). Ohne Verknüpfung: nur außerhalb der Nachtzeit. Optional schließt das Modul sie bei Abwesend scharf auch selbst (Schalter, Standard aus). Details in INSTALLATION.md, Abschnitt 7a.

## Öffentliche Funktionen

```php
ALARM_SetMode(int $InstanzID, int $Modus);   // 0 Unscharf, 1 Abwesend, 2 Nacht, 3 Urlaub
ALARM_Acknowledge(int $InstanzID);            // Quittieren / Unscharf (wie Taster)
ALARM_ArmAnyway(int $InstanzID);              // Trotzdem scharf schalten
ALARM_ReleaseDoor(int $InstanzID);            // Haustür freigeben, Anlage bleibt scharf (ab v1.9.7)
ALARM_SetPin(int $InstanzID, string $PIN);    // PIN für die Visualisierung setzen, 4 bis 12 Ziffern (ab v1.9.21)
ALARM_RemovePin(int $InstanzID);              // PIN löschen (ab v1.9.21)
ALARM_GetStatus(int $InstanzID);              // JSON mit Zustand, Sperren, Zählern
ALARM_TestNotification(int $InstanzID);       // Test-Push auf allen Wegen
ALARM_Say(int $InstanzID, string $Text);      // Text über die Ansage-Echos sagen
ALARM_GetVariableID(int $InstanzID, string $Ident); // ID einer Variable, auch im Ordner (ab v1.7)
ALARM_GetLabel(int $InstanzID);                     // Name der Wohnung, wenn er vorangestellt wird, sonst '' (ab v1.9.6)

APRES_GetPersons(int $InstanzID);             // JSON aller Personen mit Zustand
APRES_Refresh(int $InstanzID);                // UniFi bzw. FRITZ!Box sofort abfragen
APRES_TestUniFi(int $InstanzID);              // UniFi testen: Anzahl Geräte, welches Handy verbunden ist (ab v1.9)
APRES_MarkForgotten(int $InstanzID);          // Handys im WLAN als vergessen markieren
APRES_ClearLog(int $InstanzID);               // Anwesenheitsprotokoll leeren (ab v1.8.7)
APRES_RenewGeoKey(int $InstanzID, string $Person); // neuer Geofence-Schlüssel für eine Person, der alte gilt nicht mehr (ab v1.9.21)
APRES_SaveCertificate(int $InstanzID);        // Fingerabdruck des UniFi-Zertifikats speichern (ab v1.9.21)
APRES_RemoveCertificate(int $InstanzID);      // Fingerabdruck löschen (ab v1.9.21)

ASIM_Start(int $InstanzID, bool $Urlaub);
ASIM_Stop(int $InstanzID);
ASIM_AllLightsOn(int $InstanzID);
ASIM_RestoreLights(int $InstanzID);
ASIM_TestMusic(int $InstanzID);               // Musik 30 s testen
ASIM_TestBark(int $InstanzID);                // einmal bellen

ALARM_LogEvent(int $InstanzID, string $Text, string $Art); // eigener Protokolleintrag (alarm, arm, disarm, fault, camera, info)
ALARM_Doorbell(int $InstanzID, string $Text); // Klingeln an die externe Kamera, false = Kameraanbindung ist Intern (ab v1.9.22)
ALARM_CameraExternal(int $InstanzID);         // true = Kameraanbindung steht auf Extern (ab v1.9.22)
ALARM_TestCall(int $InstanzID);               // Testanruf bei der ersten Zielnummer (ab v1.6)
ALARM_VoIPEvent(int $InstanzID, string $Ereignis, int $Verbindung, string $Daten); // aus dem VoIP-Verarbeitungsskript

ACAM_Capture(int $InstanzID, string $Text, int $Preset);   // Bilderserie per Telegram (Preset 0 = nicht fahren)
ACAM_GotoPreset(int $InstanzID, int $Preset);              // Hikvision-Preset anfahren
ACAM_Test(int $InstanzID, int $Preset);                    // ein Testbild senden
ACAM_Doorbell(int $InstanzID);                             // Klingel-Bilder schicken
ACAM_SaveCertificate(int $InstanzID);                      // Fingerabdruck des Kamera-Zertifikats speichern (ab v1.9.21)
ACAM_RemoveCertificate(int $InstanzID);                    // Fingerabdruck löschen (ab v1.9.21)

AKLG_Ring(int $InstanzID);                                 // Klingeln (Text "bei Skript"), z. B. aus dem VoIP-Skript
AKLG_RingText(int $InstanzID, string $Text);               // Klingeln mit eigenem Text
AKLG_StartSetup(int $InstanzID);                           // 10 min lang alle Anrufe anzeigen, um die Rufnummer zu finden (ab v1.9.21)
AKLG_VoIPRing(int $InstanzID, int $VoIPInstanz);           // aus dem VoIP-Skript: meldet nur, wenn diese VoIP-Instanz eingetragen ist (ab v1.9.6)
ACAM_DoorbellText(int $InstanzID, string $Text);           // Klingel-Bilder mit eigenem Text
```

## Tests

Im Ordner `tests` liegt eine kleine Nachbildung der Symcon-Laufzeit mit 111 Szenarien (918 Prüfungen), darunter Klingel und Bilder aus dem Video bei externer Kamera, darunter Schlüssel und Sperre beim Geofence, Gäste-WLAN, PIN, darunter externe Kamera über das Hikvision-Modul, darunter Kamerabilder nur von Meldern im Blick der Kamera, darunter Lüften nachts mit Rollladen auf Lüftungsposition, darunter Rollläden nach Ankunft (Tag/Wochenplan), darunter zwei Wohnungen mit je eigener Alarmzentrale, darunter der Geofence-WebHook, darunter Alexa (Schloss), darunter „im Umfeld“ mit verlängerter Eingangsverzögerung, darunter UniFi (API-Schlüssel und Benutzer), FRITZ!Box-Reserve, Geofence-Überbrückung, Variablen in Ordnern, Alarmanruf mit Taste 1, Heimkehr nachts, Fremder, Rollladen auf Schlitz, Sperre, vergessenes Handy, Urlaub, Wochenendzeiten, FRITZ!Box-Ausfall, Sabotage, Musik, Hundebellen und Alexa-Ansagen. Aufruf auf einem Rechner mit PHP 8:

```
php tests/ScenarioTest.php
```

Die Tests ersetzen nicht den Probelauf in deinem Haus. Er ist in `INSTALLATION.md` beschrieben.

## Grenzen

- Eine MAC-Adresse lässt sich fälschen. Ein Handy im WLAN allein beweist also nicht, dass eine berechtigte Person da ist. Was es trotzdem bewirkt:
  - **Öffnen der Haustür kurz nach der WLAN-Ankunft** (oder Ankunft in der Eingangsverzögerung): Aus Abwesend wird ganz entschärft, also auch die Fenster. Nachts wird nur die Haustür freigegeben, im Urlaub nichts.
  - **„Kein Haustür-Alarm, wenn schon jemand zuhause ist“** (abschaltbar) verlässt sich ebenfalls auf das WLAN.
  - **Automatisch ohne Türöffnen** entschärft die Anlage ab v1.9.21 nur, wenn zusätzlich eine aktuelle Geofence-Meldung derselben Person vorliegt. Ab Werk ist das aus.
  - Wer mehr Sicherheit will: starkes WLAN-Passwort, Gäste nur ins Gäste-WLAN, bei längerer Abwesenheit den Modus Urlaub nehmen.
- Die PIN schützt nur die Bedienung in der Visualisierung. Wer an die Symcon-Konsole, an die Taster oder an die Skripte kommt, braucht sie nicht.
- Auf den Handys muss für das Heimnetz die private bzw. zufällige WLAN-Adresse ausgeschaltet sein.
- Der Rollladenaktor kennt nur die Position, die er selbst gefahren hat. Ein von außen hochgeschobener Rollladen wird nicht erkannt.
- Es gibt keine Sirene. Bei Alarm wirken die Lichter, die Alexa-Ansage, die Push-Nachrichten und dein Anruf.
- Die Echo-Remote-Funktionen hängen an Amazons inoffizieller Schnittstelle. Fällt sie aus, laufen Alarm, Licht und Push trotzdem, nur Alexa bleibt still (Eintrag im Meldungsfenster).
- Einstellungs-Variablen nutzen ab v1.3 Darstellungen (Symcon 8+): Zahlen als Schieberegler mit festem Bereich, Uhrzeiten als Uhrzeit-Auswahl. So lassen sie sich in der Kachel-Visualisierung ändern. Werte außerhalb des Bereichs werden auf Minimum bzw. Maximum begrenzt. Per Skript geht eine Uhrzeit als Zeitstempel oder als Text, z. B. `RequestAction($id, '22:30')`. Die übrigen Anzeige-Variablen haben weiter klassische Profile (`ALARM.*`, `APRES.*`, `ASIM.*`). Das Modul ist nicht in einem echten Symcon 9 getestet, nur gegen die Nachbildung in `tests`. Falls eine Variable in der Kachel-Visualisierung nicht wie gewünscht aussieht, stellst du die Darstellung je Variable dort um.
