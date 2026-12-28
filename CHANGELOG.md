# Changelog – Alarmanlage für IP-Symcon

Neueste Version oben. Ältere Versionen (bis 1.9.22) stehen in INSTALLATION.md bei den Update-Hinweisen.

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
