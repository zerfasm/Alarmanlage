<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/SettingsTrait.php';
require_once __DIR__ . '/../libs/EchoTrait.php';
require_once __DIR__ . '/../libs/CallTrait.php';
require_once __DIR__ . '/../libs/FolderTrait.php';
require_once __DIR__ . '/../libs/LockTrait.php';
require_once __DIR__ . '/../libs/LogTrait.php';
require_once __DIR__ . '/../libs/PinTrait.php';

/**
 * Alarmzentrale mit Anwesenheitserkennung.
 *
 * Zustände: Unscharf, Ausgangsverzögerung, Abwesend scharf, Nacht scharf,
 * Urlaub scharf, Eingangsverzögerung, Alarm. Ausgänge "Alarm" und "Abwesend" für
 * eigene Ereignisse. Ab v1.9.12 fährt die Alarmzentrale optional die Rollläden der
 * Liste "Rollläden bei Abwesend": schließen bei Abwesend scharf (Schalter) und nach
 * dem Entschärfen wieder hoch, wenn Tag-Variable und Wochenplan „oben“ sagen.
 *
 * Optional sagt Alexa (Echo Remote 2) Moduswechsel, Scharf/Unscharf, Countdown und Alarm an.
 */
class Alarmzentrale extends IPSModule
{
    use SettingsTrait;
    use EchoTrait;
    use CallTrait;
    use FolderTrait;
    use LockTrait;
    use LogTrait;
    use PinTrait;

    // Batteriemonitor (Bibliothek Meldezentrale): Modul-ID, Abfrageabstand, Störung nach so vielen Sekunden ohne Daten
    private const BATTERY_MODULE = '{275B0407-7363-43DE-81D0-46F7DB84F3DC}';
    private const BATTERY_POLL = 300;
    private const BATTERY_FAIL = 600;

    private const S_DISARMED = 0;
    private const S_EXIT = 1;
    private const S_AWAY = 2;
    private const S_NIGHT = 3;
    private const S_VACATION = 4;
    private const S_ENTRY = 5;
    private const S_ALARM = 6;

    private const M_OFF = 0;
    private const M_AWAY = 1;
    private const M_NIGHT = 2;
    private const M_VACATION = 3;

    private const STATE_NAMES = ['Unscharf', 'Ausgangsverzögerung', 'Abwesend scharf', 'Nacht scharf', 'Urlaub scharf', 'Eingangsverzögerung', 'Alarm'];
    private const MODE_NAMES = ['Unscharf', 'Abwesend', 'Nacht', 'Urlaub'];

    public function Create()
    {
        parent::Create();

        $this->RegisterAttributeString('SettingsSeed', '{}');
        $this->RegisterAttributeString('CameraHint', '');
        $this->RegisterAttributeString('FolderLayout', '');
        $this->RegisterPropertyBoolean('HintLightEnabled', true);
        $this->RegisterPropertyInteger('HintBlinkInterval', 3);

        // Darstellung (v1.7)
        $this->RegisterPropertyBoolean('UseFolders', true);
        // Ab v1.9.21 bei neuen Instanzen aus: Einstellungen gehören in die Konsole.
        $this->RegisterPropertyBoolean('ShowSettings', false);

        // Verknüpfungen
        $this->RegisterPropertyInteger('PresenceInstance', 0);
        $this->RegisterPropertyInteger('SimulationInstance', 0);
        // Bis v1.9.22: interne Kamera-Instanz. Steht nicht mehr im Formular, dient nur noch dem Hinweis beim Update
        // und Klingeln ohne eingetragene Alarmzentrale, die über dieselbe Kamera zugeordnet waren.
        $this->RegisterPropertyInteger('CameraInstance', 0);
        // Kameraanbindung: 0 = aus (bis v1.9.22: internes Kamera-Modul), 1 = Hikvision-Modul ("HikvisionPTZ")
        $this->RegisterPropertyInteger('CameraSource', 0);
        $this->RegisterPropertyInteger('CameraExternal', 0);
        $this->RegisterPropertyInteger('CameraDoor', 1);
        $this->RegisterAttributeInteger('ExtArmedID', 0);
        $this->RegisterAttributeString('ExtJobs', '[]');
        // Ab v1.9.18: Bilder der externen Kamera per Telegram
        $this->RegisterPropertyBoolean('CameraTelegram', true);
        $this->RegisterPropertyInteger('CameraPhotos', 5);
        $this->RegisterPropertyInteger('CameraPhotoInterval', 5);
        $this->RegisterAttributeString('ExtPhotoJob', '{}');
        // Ab v1.9.22: Klingel über die externe Kamera (0 = nichts, 1 = nur Bilder, 2 = Video und Bilder)
        $this->RegisterPropertyInteger('CameraBell', 2);
        $this->RegisterPropertyBoolean('CameraBellTelegram', true);
        $this->RegisterPropertyInteger('CameraBellPhotos', 5);
        $this->RegisterAttributeString('ExtVersionHint', '');
        $this->RegisterPropertyInteger('CCUInstance', 0);
        // Ab v1.9.6: mehrere Wohnungen = mehrere Alarmzentralen. Name in Mitteilungen und Ansagen.
        $this->RegisterPropertyString('MessageLabel', '');
        $this->RegisterPropertyInteger('MessageLabelMode', 0);
        $this->RegisterPropertyInteger('VacationVariable', 0);
        $this->RegisterPropertyInteger('SeasonVariable', 0);
        $this->RegisterPropertyString('SeasonAllowed', 'Sommer');

        // Rollläden bei Abwesend (ab v1.9.12): nach Ankunft wieder hoch, wenn Tag und Wochenplan es erlauben
        $this->RegisterPropertyString('AwayShutters', '[]');
        $this->RegisterPropertyInteger('ShutterDayVariable', 0);
        $this->RegisterPropertyInteger('ShutterSchedule', 0);
        $this->RegisterPropertyString('ShutterScheduleUp', 'hoch, oben, auf, offen, Tag');
        $this->RegisterPropertyBoolean('ShutterOpenArrival', true);
        $this->RegisterPropertyBoolean('ShutterCloseAway', false);
        $this->RegisterPropertyInteger('ShutterOpenLevel', 100);
        $this->RegisterPropertyInteger('ShutterCloseLevel', 0);

        // Melder und Taster
        $this->RegisterPropertyString('Sensors', '[]');
        $this->RegisterPropertyString('Buttons', '[]');
        $this->RegisterPropertyBoolean('MonitorSabotage', true);
        $this->RegisterPropertyBoolean('MonitorBattery', true);
        // Ab v1.9.13: "Batterie leer" erst melden, wenn LOWBAT so lange ununterbrochen true ist (0 = sofort).
        $this->RegisterPropertyInteger('BatteryDelay', 60);
        // Ab v2.0.3: Batteriemonitor (Bibliothek "Meldezentrale", Präfix MZB) statt eigener LOWBAT-Prüfung, 0 = eigene Prüfung.
        $this->RegisterPropertyInteger('BatteryInstance', 0);
        $this->RegisterPropertyBoolean('MonitorUnreach', true);
        $this->RegisterPropertyBoolean('WarnOnArm', true);
        $this->RegisterPropertyBoolean('SabotageAlwaysAlarm', true);
        // Ab v1.9.5: Taster darf entschärfen 0 = immer, 1 = nur mit berechtigtem Handy im WLAN, 2 = nur nachts die Haustür freigeben
        $this->RegisterPropertyInteger('ButtonDisarmMode', 0);
        // Ab v1.9.7: Türfreigabe für Gäste ("Nur Türfreigabe" in der Anwesenheit), Anlage bleibt scharf.
        $this->RegisterPropertyBoolean('DoorRelease', true);
        $this->RegisterPropertyInteger('DoorReleaseMode', 0);
        $this->RegisterPropertyInteger('DoorReleaseMinutes', 5);
        $this->RegisterPropertyBoolean('DoorReleaseVacation', true);
        $this->RegisterPropertyBoolean('MonitorInternet', true);
        $this->RegisterPropertyString('InternetHost', 'api.telegram.org');

        // Protokoll
        $this->RegisterPropertyInteger('LogSize', 50);
        $this->RegisterPropertyInteger('LogDays', 14);
        $this->RegisterPropertyBoolean('LogDetails', true);
        $this->RegisterPropertyBoolean('LogPresence', true);
        $this->RegisterPropertyBoolean('LogSensors', true);
        $this->RegisterPropertyBoolean('LogMessages', true);
        $this->RegisterPropertyBoolean('LogCamera', true);
        $this->RegisterPropertyBoolean('LogBell', true);
        $this->RegisterPropertyBoolean('LogSimulation', true);

        // Zeiten
        $this->RegisterPropertyInteger('ExitDelay', 60);
        $this->RegisterPropertyInteger('EntryDelay', 30);
        $this->RegisterPropertyInteger('ArrivalWindow', 5);
        $this->RegisterPropertyInteger('AlarmDuration', 180);
        $this->RegisterPropertyInteger('ShutterThreshold', 15);
        // Ab v1.9.14: Lüften. Fährt der Rollladen beim Öffnen des Fensters automatisch auf Lüftungsposition,
        // zählt er noch so viele Sekunden lang als unten (der Rollladen war beim Öffnen ja unten).
        $this->RegisterPropertyInteger('ShutterGrace', 30);
        $this->RegisterPropertyInteger('MaxFalseTriggers', 3);
        // Ab v1.9.21: Die Sperre endet nach so vielen Minuten von selbst (0 = erst beim Entschärfen).
        $this->RegisterPropertyInteger('LockMinutes', 30);

        // Automatik
        $this->RegisterPropertyBoolean('AutoArmAway', true);
        $this->RegisterPropertyBoolean('AlarmCall', true);
        $this->RegisterPropertyBoolean('AlarmNotify', true);

        // Alarmanruf (ab v1.6)
        $this->RegisterPropertyInteger('CallVoIP', 0);
        $this->RegisterPropertyString('CallPrefix', '');
        $this->RegisterPropertyString('CallNumbers', '');
        $this->RegisterPropertyInteger('CallTTS', 0);
        $this->RegisterPropertyString('CallWaveFile', '');
        $this->RegisterPropertyString('CallText', 'Achtung, Alarm! Auslöser: {melder}. Zum Bestätigen die Taste {taste} drücken.');
        $this->RegisterPropertyString('CallAckKey', '1');
        $this->RegisterPropertyInteger('CallRounds', 2);
        $this->RegisterPropertyInteger('CallRingSeconds', 30);
        $this->RegisterPropertyInteger('CallRepeat', 3);
        $this->RegisterPropertyBoolean('BlockByOperator', true);
        $this->RegisterPropertyInteger('OpenWindowWait', 5);
        $this->RegisterPropertyBoolean('SuppressIfPresent', true);
        $this->RegisterPropertyBoolean('DepartureHint', true);
        $this->RegisterPropertyBoolean('AutoDisarmArrival', false);
        $this->RegisterPropertyBoolean('NightAuto', true);
        $this->RegisterPropertyString('NightStart', '{"hour":23,"minute":0,"second":0}');
        $this->RegisterPropertyString('NightEnd', '{"hour":6,"minute":0,"second":0}');
        $this->RegisterPropertyBoolean('WeekendSeparate', false);
        $this->RegisterPropertyString('WeekendStart', '{"hour":0,"minute":30,"second":0}');
        $this->RegisterPropertyString('WeekendEnd', '{"hour":8,"minute":0,"second":0}');
        $this->RegisterPropertyBoolean('NightPrewarn', true);
        $this->RegisterPropertyBoolean('GuestBlocksNight', false);

        // Licht
        $this->RegisterPropertyInteger('HintLight', 0);
        $this->RegisterPropertyBoolean('AlarmAllLights', true);

        // Benachrichtigung
        $this->RegisterPropertyBoolean('UsePush', true);
        $this->RegisterPropertyInteger('PushType', 0);
        $this->RegisterPropertyInteger('PushInstance', 0);
        $this->RegisterPropertyInteger('PushTarget', 0);
        $this->RegisterPropertyBoolean('UseTelegram', false);
        $this->RegisterPropertyString('TelegramToken', '');
        $this->RegisterPropertyString('TelegramChatIDs', '');
        $this->RegisterPropertyBoolean('UsePushover', false);
        $this->RegisterPropertyString('PushoverToken', '');
        $this->RegisterPropertyString('PushoverUser', '');
        $this->RegisterPropertyBoolean('NotifyInfo', true);
        // Je Meldeweg: bei Alarm (auch Warnungen) / bei Hinweisen (ab v1.9.4)
        $this->RegisterPropertyBoolean('PushAlarm', true);
        $this->RegisterPropertyBoolean('PushInfo', true);
        $this->RegisterPropertyBoolean('TelegramAlarm', true);
        $this->RegisterPropertyBoolean('TelegramInfo', true);
        $this->RegisterPropertyBoolean('PushoverAlarm', true);
        $this->RegisterPropertyBoolean('PushoverInfo', true);
        $this->RegisterPropertyBoolean('EntryPush', true);
        $this->RegisterPropertyBoolean('AlexaDisarm', true);
        $this->RegisterPropertyInteger('AlexaArmMode', 0);
        // Ab v1.9.21: Darf Alexa (mit Sprachcode) auch dann entschärfen, wenn eine PIN gesetzt ist?
        $this->RegisterPropertyBoolean('PinAllowAlexa', false);

        // Alexa-Ansagen (Echo Remote 2)
        $this->RegisterPropertyString('AnnounceDevices', '[]');
        $this->RegisterPropertyInteger('AnnounceType', 0);
        $this->RegisterPropertyInteger('AnnounceScript', 0);
        $this->RegisterPropertyBoolean('AnnounceEnabled', true);
        // Ab v2.0.12: Lautstärke mitschicken: 0 nie (einmal am Echo einstellen), 1 nur bei Alarm, 2 bei jeder Ansage
        $this->RegisterPropertyInteger('AnnounceSendVolume', 0);
        $this->RegisterPropertyInteger('AnnounceVolume', 40);
        $this->RegisterPropertyInteger('AnnounceAlarmVolume', 80);
        $this->RegisterPropertyInteger('AnnounceRestore', 20);
        $this->RegisterPropertyBoolean('AnnounceScheduled', false);
        $this->RegisterPropertyBoolean('AnnounceExit', true);
        $this->RegisterPropertyBoolean('AnnounceArmed', true);
        $this->RegisterPropertyBoolean('AnnounceDisarmed', true);
        $this->RegisterPropertyBoolean('AnnounceOpen', true);
        $this->RegisterPropertyBoolean('AnnounceEntry', true);
        $this->RegisterPropertyBoolean('AnnounceAlarm', true);
        $this->RegisterPropertyString('TextExit', 'Alarmanlage {modus} wird in {sekunden} Sekunden scharf.');
        $this->RegisterPropertyString('TextArmed', 'Alarmanlage ist scharf, Modus {modus}.');
        $this->RegisterPropertyString('TextDisarmed', 'Alarmanlage ist ausgeschaltet.');
        $this->RegisterPropertyString('TextOpen', 'Achtung, noch offen: {melder}.');
        $this->RegisterPropertyString('TextEntry', 'Bitte Alarmanlage entschärfen.');
        $this->RegisterPropertyString('TextAlarm', 'Alarm! Einbruch erkannt: {melder}.');

        // Laufzeitdaten
        $this->RegisterAttributeInteger('ArmedFrom', self::S_DISARMED);
        $this->RegisterAttributeInteger('CountdownEnd', 0);
        $this->RegisterAttributeString('EntrySensor', '');
        $this->RegisterAttributeString('Excluded', '[]');
        $this->RegisterAttributeString('ShutterDown', '{}');
        $this->RegisterAttributeString('VentOpened', '{}');
        $this->RegisterAttributeString('TriggerCounts', '{}');
        $this->RegisterAttributeString('Locked', '[]');
        $this->RegisterAttributeString('LockedAt', '{}');
        $this->RegisterAttributeString('Log', '[]');
        $this->RegisterAttributeString('LogPurged', '');
        $this->RegisterAttributeString('Faults', '[]');
        $this->RegisterAttributeBoolean('NightActive', false);
        $this->RegisterAttributeBoolean('NightWarned', false);
        $this->RegisterAttributeBoolean('BlinkOn', false);
        $this->RegisterAttributeBoolean('BlinkActive', false);
        $this->RegisterAttributeBoolean('PendingArmActive', false);
        $this->RegisterAttributeString('EchoRestore', '{}');
        $this->RegisterAttributeString('CallJob', '{}');
        // Ab v1.9.5
        $this->RegisterAttributeBoolean('NightBySchedule', false);
        $this->RegisterAttributeInteger('AlarmEnd', 0);
        $this->RegisterAttributeInteger('PendingArmEnd', 0);
        $this->RegisterAttributeInteger('DoorReleaseUntil', 0);
        $this->RegisterAttributeBoolean('DoorReleaseUsed', false);
        $this->RegisterAttributeString('MaintMap', '{}');
        $this->RegisterAttributeInteger('InternetFails', 0);
        $this->RegisterAttributeInteger('InternetChecked', 0);
        $this->RegisterAttributeString('FaultNotified', '{}');
        $this->RegisterAttributeString('BatterySince', '{}');
        // Letzter Stand aus dem Batteriemonitor: instance, checked, failSince, error, states (Seriennummer -> low|watch|ok)
        $this->RegisterAttributeString('BatteryModule', '{}');
        $this->RegisterPinAttributes();

        $this->CreateProfiles();

        foreach (['ExitDone', 'EntryDone', 'EntryPoll', 'AlarmDone', 'Countdown', 'Blink', 'Schedule', 'Watchdog', 'PendingArm', 'EchoRestore', 'EchoRetry', 'Call', 'ExtCamera', 'ExtArm', 'ExtPhoto', 'ArrivalCheck'] as $timer) {
            $this->RegisterTimer($timer, 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'T_' . $timer . '\', 0);');
        }
        $this->RegisterTimer('ConsoleSettings', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'T_ConsoleSettings\', 0);');
        $this->RegisterTimer('FormSync', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'T_FormSync\', 0);');
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
    }

    public function GetConfigurationForm()
    {
        $form = (string) file_get_contents(__DIR__ . '/form.json');
        $form = str_replace('"%KAMERAHINWEIS%"', $this->FormerCameraUnused() ? 'true' : 'false', $form);
        return str_replace('"%PIN%"', json_encode($this->PinText()), $form);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        // Ab v1.7: Variablen liegen in Ordnern. Zum Anlegen und Aktualisieren kurz zurück unter die
        // Instanz holen (IDs bleiben gleich), danach wieder einsortieren.
        // Ab v1.9.5 nur, wenn sich der Aufbau geändert hat (neue Version, neue Einstellung, Ordner an/aus).
        $ready = IPS_GetKernelRunlevel() === KR_READY;
        $layout = [$this->ReadPropertyBoolean('UseFolders'), $this->ReadPropertyBoolean('ShowSettings'), $this->LibraryVersion()];
        $rearrange = $ready && $this->FolderLayoutNeedsUpdate($layout);
        if ($rearrange) {
            $this->GatherFromFolders();
        }
        $this->RegisterMainVariables();
        $this->MaintainSettings(300);
        if ($rearrange) {
            $this->ArrangeFolders($this->ReadPropertyBoolean('UseFolders'), $this->ReadPropertyBoolean('ShowSettings'));
            $this->FolderLayoutDone($layout);
        }
        $this->ShowVolumeSettings();
        $this->MigrateConsoleSettings();

        foreach ($this->GetMessageList() as $sender => $messages) {
            foreach ($messages as $message) {
                if ($sender !== 0) {
                    $this->UnregisterMessage($sender, $message);
                }
            }
        }
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }

        // Batteriemonitor nach dem Übernehmen beim nächsten Watchdog (höchstens 60 s) neu abfragen.
        $battery = $this->BatteryModuleData();
        $battery['checked'] = 0;
        $this->WriteAttributeString('BatteryModule', json_encode($battery));

        // Wartungskanäle (Sabotage, Batterie, Funk) einmal suchen und merken (ab v1.9.5, spart Zeit bei vielen Geräten).
        $this->BuildMaintenanceMap();
        foreach ($this->GetSensors() as $s) {
            $this->RegisterMessage($s['vid'], VM_UPDATE);
            if ($s['shutter'] > 0) {
                $this->RegisterMessage($s['shutter'], VM_UPDATE);
            }
            $this->RememberShutter($s);
            foreach ($this->Maintenance($s['vid']) as $m) {
                $this->RegisterMessage($m['vid'], VM_UPDATE);
            }
        }
        foreach ($this->GetButtons() as $b) {
            $this->RegisterMessage($b['vid'], VM_UPDATE);
        }
        foreach (['Anwesend', 'AnzahlZuhause'] as $ident) {
            $vid = $this->PresenceVar($ident);
            if ($vid > 0) {
                $this->RegisterMessage($vid, VM_UPDATE);
            }
        }
        $vacation = $this->ReadPropertyInteger('VacationVariable');
        if ($vacation > 0 && IPS_VariableExists($vacation)) {
            $this->RegisterMessage($vacation, VM_UPDATE);
        }

        // Laufende Minutentakte nicht neu beginnen, sonst verschiebt jedes Übernehmen den Nacht-Zeitplan (ab v2.0.7).
        foreach (['Schedule', 'Watchdog'] as $timer) {
            if ($this->GetTimerInterval($timer) !== 60 * 1000) {
                $this->SetTimerInterval($timer, 60 * 1000);
            }
        }

        if (count($this->GetSensors()) === 0) {
            $this->SetStatus(201);
        } elseif ($this->ReadPropertyInteger('PresenceInstance') === 0) {
            $this->SetStatus(202);
        } else {
            $this->SetStatus(102);
        }
        // NightActive wird hier bewusst nicht mehr gesetzt (bis v1.9.4): Ein Speichern oder Neustart in der Minute
        // des Nachtwechsels hat sonst das Scharf- bzw. Unscharfschalten verschluckt. Der Zeitplan holt es nach.
        $this->WithLock('Zustand', function () {
            $this->RecoverRunningTimers();
            $this->UpdateOpenSensors();
            $this->EvaluateFaults();
        });
        $this->WarnFormerCamera();
        $this->SyncExternalCamera();
        if ($this->ReadAttributeString('ExtJobs') !== '[]') {
            $this->SetTimerInterval('ExtCamera', 100);
        }
        $this->PurgeLog(true);
        $this->RenderLog();
    }

    /**
     * Ab v1.9.5: Nach einem Neustart von Symcon sind laufende Zeiten weg. Ausgangs- und Eingangsverzögerung,
     * Alarmdauer, verzögertes Scharfschalten und Anrufkette werden hier aus dem gespeicherten Stand fortgesetzt
     * (oder, wenn sie inzwischen abgelaufen wären, sofort abgeschlossen).
     */
    private function RecoverRunningTimers(): void
    {
        $now = time();
        $state = $this->GetVar('Zustand');
        $left = $this->ReadAttributeInteger('CountdownEnd') - $now;
        if ($state === self::S_EXIT && $this->GetTimerInterval('ExitDone') === 0) {
            if ($left <= 0) {
                $this->AddLog('Nach Neustart: Ausgangsverzögerung war abgelaufen, schalte scharf', 'arm');
                $this->OnExitDone();
            } else {
                $this->AddLog('Nach Neustart: Ausgangsverzögerung läuft weiter (' . $left . ' s)', 'arm');
                $this->StartCountdown($left);
                $this->SetTimerInterval('ExitDone', $left * 1000);
            }
        } elseif ($state === self::S_ENTRY && $this->GetTimerInterval('EntryDone') === 0) {
            if ($left <= 0) {
                $this->AddLog('Nach Neustart: Eingangsverzögerung war abgelaufen', 'alarm');
                $this->OnEntryDone();
            } else {
                $this->AddLog('Nach Neustart: Eingangsverzögerung läuft weiter (' . $left . ' s)', 'alarm');
                $this->StartCountdown($left);
                $this->SetTimerInterval('EntryDone', $left * 1000);
                $this->SetTimerInterval('EntryPoll', 3 * 1000);
                $this->StartBlink();
            }
        } elseif ($state === self::S_ALARM && $this->GetTimerInterval('AlarmDone') === 0) {
            $rest = $this->ReadAttributeInteger('AlarmEnd') - $now;
            if ($rest <= 0) {
                $this->OnAlarmDone();
            } else {
                $this->SetTimerInterval('AlarmDone', $rest * 1000);
            }
        }
        if ($this->ReadAttributeBoolean('PendingArmActive') && $this->GetTimerInterval('PendingArm') === 0) {
            $rest = $this->ReadAttributeInteger('PendingArmEnd') - $now;
            if ($rest <= 0) {
                $this->OnPendingArm();
            } else {
                $this->SetTimerInterval('PendingArm', $rest * 1000);
            }
        }
        $job = $this->CallJob();
        if (($job['active'] ?? false) && $this->GetTimerInterval('Call') === 0) {
            // Verbindungen überleben keinen Neustart: aktuelle Nummer neu wählen.
            $job['phase'] = 'dial';
            $job['conn'] = -1;
            $this->WriteAttributeString('CallJob', json_encode($job));
            $this->AddLog('Nach Neustart: Alarmanruf läuft weiter', 'alarm');
            $this->SetTimerInterval('Call', 1000);
        }
        if ($this->ReadAttributeString('EchoRestore') !== '{}' && $this->GetTimerInterval('EchoRestore') === 0) {
            $this->SetTimerInterval('EchoRestore', 5 * 1000);
        }
    }

    /** Version aus library.json; nur bei einem Update werden die Ordner neu sortiert. */
    private function LibraryVersion(): string
    {
        $lib = json_decode((string) @file_get_contents(__DIR__ . '/../library.json'), true);
        return is_array($lib) ? (string) ($lib['version'] ?? '') . '.' . (string) ($lib['build'] ?? '') : '';
    }

    /**
     * Variablen für Bedienung, Status, Ausgänge und Protokoll. Ab v1.7 in ApplyChanges statt Create,
     * weil Symcon Create bei jedem Start aufruft und RegisterVariable eine Variable in einem Ordner nicht findet.
     */
    private function RegisterMainVariables(): void
    {
        $this->RegisterVar('int', 'Modus', 'Modus', 'ALARM.Modus', 10, true);
        $this->RegisterVar('int', 'Zustand', 'Zustand', 'ALARM.Zustand', 20);
        $this->RegisterVar('int', 'Countdown', 'Countdown', 'ALARM.Sekunden', 30);
        $this->RegisterVar('bool', 'Alarm', 'Ausgang Alarm', '~Alert', 40);
        $this->RegisterVar('bool', 'Alarmanruf', 'Ausgang Alarmanruf', '~Alert', 45);
        $this->RegisterVar('bool', 'Abwesend', 'Ausgang Abwesend', '~Switch', 50);
        $this->RegisterVar('string', 'Ausloesegrund', 'Auslösegrund', '', 60);
        $this->RegisterVar('string', 'OffeneMelder', 'Offene Melder', '', 70);
        $this->RegisterVar('string', 'GesperrteMelder', 'Gesperrte Melder', '', 80);
        $this->RegisterVar('bool', 'Stoerung', 'Störung', '~Alert', 90);
        $this->RegisterVar('string', 'StoerungText', 'Störung Details', '', 91);
        $this->RegisterVar('bool', 'Gastmodus', 'Gastmodus (keine Automatik)', '~Switch', 100, true);
        $this->RegisterVar('int', 'TrotzdemScharf', 'Trotzdem scharf schalten', 'ALARM.TrotzdemScharf', 110, true);
        $this->RegisterVar('int', 'Quittieren', 'Quittieren', 'ALARM.Quittieren', 120, true);
        // Ab v1.9.7: Haustür für einen Gast freigeben, ohne zu entschärfen (Ausgang Abwesend bleibt).
        $this->RegisterVar('int', 'TuerFreigabe', 'Haustür freigeben (bleibt scharf)', 'ALARM.TuerFreigabe', 125, true);
        // Ab v1.9.2: Schloss für den Symcon-Alexa-Skill. Abschließen = scharf, Aufschließen = unscharf
        // (Alexa fragt dafür den Sprach-PIN ab, der in der Alexa-App beim Gerät eingerichtet wird).
        $this->RegisterVar('bool', 'AlexaSchloss', 'Alarmanlage (Alexa)', '~Lock', 130, true);
        $this->MaintainPinVariable();
        // v1.8.4 hatte einen zusätzlichen Knopf "Alarmanlage entschärfen": doppelt zu Quittieren, wieder entfernt.
        if (@IPS_GetObjectIDByIdent('Entschaerfen', $this->InstanceID) !== false) {
            $this->UnregisterVariable('Entschaerfen');
        }
        $this->RegisterVar('string', 'LetztesEreignis', 'Letztes Ereignis', '', 190);
        $this->RegisterVar('string', 'Protokoll', 'Protokoll', '~HTMLBox', 200);
        $this->RegisterVar('int', 'ProtokollLeeren', 'Protokoll leeren', 'ALARM.ProtokollLeeren', 210, true);
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        $this->WithLock('Zustand', function () use ($TimeStamp, $SenderID, $Message, $Data) {
            $this->HandleMessage($TimeStamp, $SenderID, $Message, $Data);
        });
    }

    private function HandleMessage($TimeStamp, $SenderID, $Message, $Data): void
    {
        if ($Message === IPS_KERNELSTARTED) {
            $this->ApplyChanges();
            return;
        }
        if ($Message !== VM_UPDATE) {
            return;
        }
        $value = $Data[0];
        $changed = (bool) $Data[1];

        if ($SenderID === $this->PresenceVar('Anwesend')) {
            if ($changed) {
                $this->OnPresenceChanged((bool) $value);
            }
            return;
        }
        if ($SenderID === $this->ReadPropertyInteger('VacationVariable')) {
            if ($changed) {
                $this->OnVacationVariable((bool) $value);
            }
            return;
        }
        if ($SenderID === $this->PresenceVar('AnzahlZuhause')) {
            if ($changed && (int) $value > 0 && (int) $value < (int) $Data[2]) {
                $this->OnSomeoneLeft();
            } elseif ($changed && (int) $Data[2] > 0 && (int) $value > (int) $Data[2]) {
                // Noch jemand kommt an, während "Jemand zuhause" schon an ist (die erste Person hat nicht entschärft).
                $this->AutoDisarmOnArrival();
            }
            return;
        }
        foreach ($this->GetButtons() as $b) {
            if ($b['vid'] === $SenderID && $value) {
                $this->OnButton($b);
                return;
            }
        }
        $sensors = $this->GetSensors();
        foreach ($sensors as $s) {
            if ($s['vid'] === $SenderID) {
                if ($changed) {
                    $this->OnSensor($s, $this->IsOpenValue($value));
                }
                return;
            }
        }
        foreach ($sensors as $s) {
            if ($s['shutter'] === $SenderID && $changed) {
                $this->RememberShutter($s, $Data[2] ?? null);
                $this->OnShutter($s);
            }
        }
        foreach ($sensors as $s) {
            foreach ($this->Maintenance($s['vid']) as $m) {
                if ($m['vid'] === $SenderID && $changed) {
                    if ($m['kind'] === 'sabotage' && $this->IsSabotageValue($m, $value)) {
                        $this->OnSabotage($s);
                    }
                    $this->EvaluateFaults();
                    return;
                }
            }
        }
    }

    /** Während Ausgang, Eingangsverzögerung und Alarm nichts übernehmen, sondern danach. */
    protected function FormSyncBusy(): bool
    {
        return in_array($this->GetVar('Zustand'), [self::S_EXIT, self::S_ENTRY, self::S_ALARM], true);
    }

    public function RequestAction($Ident, $Value)
    {
        if ($Ident === 'T_FormSync') {
            // Ruft ApplyChanges auf, daher ohne Sperre (ab v2.0.7).
            $this->OnFormSync();
            return;
        }
        // Ab v1.9.17: Aufrufe an die externe Kamera ohne Zustands-Sperre, sie warten auf die Antwort der Kamera.
        if ($Ident === 'T_ExtCamera') {
            $this->OnExternalJobs();
            return;
        }
        if ($Ident === 'T_ExtPhoto') {
            $this->OnExternalPhoto();
            return;
        }
        if ($Ident === 'T_ConsoleSettings') {
            // Übernimmt Formularwerte und ruft ApplyChanges auf, daher auch ohne Sperre.
            $this->OnConsoleSettings();
            return;
        }
        if ($Ident === 'T_ExtArm') {
            $this->OnExternalArm();
            return;
        }
        if ($Ident === 'T_Watchdog') {
            // Ab v2.0.3: ohne Zustands-Sperre, der Batteriemonitor fragt dabei eventuell die CCU.
            $this->RefreshBatteryModule(false);
        }
        $this->WithLock('Zustand', function () use ($Ident, $Value) {
            $this->HandleRequest((string) $Ident, $Value);
        });
    }

    private function HandleRequest(string $Ident, $Value): void
    {
        if ($Ident === 'PinEingabe') {
            $this->OnPin((string) $Value);
            return;
        }
        if ($this->PinAllows($Ident, $Value)) {
            $this->Operate($Ident, $Value);
        }
    }

    private function Operate(string $Ident, $Value): void
    {
        switch ($Ident) {
            case 'Modus':
                $this->SetMode((int) $Value);
                break;
            case 'Gastmodus':
                $this->SetVar('Gastmodus', (bool) $Value);
                $this->AddLog('Gastmodus ' . ($Value ? 'an' : 'aus'));
                break;
            case 'TrotzdemScharf':
                $this->ArmAnyway();
                break;
            case 'Quittieren':
                $this->Acknowledge();
                break;
            case 'TuerFreigabe':
                $this->ReleaseDoor();
                break;
            case 'AlexaSchloss':
                $this->OnAlexaLock((bool) $Value);
                break;

            case 'T_ExitDone':
                $this->OnExitDone();
                break;
            case 'T_EntryDone':
                $this->OnEntryDone();
                break;
            case 'T_EntryPoll':
                $this->OnEntryPoll();
                break;
            case 'T_AlarmDone':
                $this->OnAlarmDone();
                break;
            case 'T_Countdown':
                $this->OnCountdown();
                break;
            case 'T_Blink':
                $this->OnBlink();
                break;
            case 'T_Schedule':
                $this->OnSchedule();
                break;
            case 'T_Watchdog':
                $this->CheckInternet();
                $this->EvaluateFaults();
                break;
            case 'T_ArrivalCheck':
                $this->OnArrivalCheck();
                break;
            case 'T_PendingArm':
                $this->OnPendingArm();
                break;
            case 'T_EchoRestore':
                $this->EchoRestoreVolumes();
                break;
            case 'T_EchoRetry':
                $this->OnEchoRetry();
                break;
            case 'T_Call':
                $this->OnCallTick();
                break;
            case 'ProtokollLeeren':
                $this->WithLock('Protokoll', fn () => $this->WriteAttributeString('Log', '[]'), 5000);
                $this->AddLog('Protokoll geleert', 'info');
                break;
            default:
                if (!$this->HandleSettingAction($Ident, $Value)) {
                    throw new Exception('Ungültiger Ident: ' . $Ident);
                }
                $this->OnSettingChanged($Ident);
        }
    }

    // ---------------------------------------------------------------- öffentliche Funktionen

    /**
     * ID einer Variable der Alarmzentrale über ihren Ident, auch wenn sie in einem Ordner liegt (ab v1.7).
     * Ersatz für IPS_GetObjectIDByIdent($Ident, <Alarmzentrale>), das nur direkt unter der Instanz sucht.
     */
    public function GetVariableID(string $Ident): int
    {
        return $this->FindVar($Ident);
    }

    /**
     * Ab v1.9.6: Name dieser Wohnung für Mitteilungen, z. B. "Erdgeschoss". Leer, wenn er gerade nicht
     * vorangestellt wird (nur eine Alarmzentrale bei "automatisch", oder "nie").
     * Wird von der Klingel benutzt.
     */
    public function GetLabel(): string
    {
        return $this->LabelActive() ? $this->LabelName() : '';
    }

    /** Modus setzen: 0 Unscharf, 1 Abwesend, 2 Nacht, 3 Urlaub. */
    public function SetMode(int $Mode): bool
    {
        return $this->WithLock('Zustand', function () use ($Mode) {
            switch ($Mode) {
                case self::M_OFF:
                    $this->CommandOff('App');
                    return true;
                case self::M_AWAY:
                case self::M_NIGHT:
                case self::M_VACATION:
                    return $this->Arm($Mode, 'App');
            }
            return false;
        });
    }

    /**
     * Alarm quittieren bzw. unscharf schalten (wie der Taster). Wirkt in jedem Zustand:
     * in der Eingangsverzögerung (Abwesend/Urlaub) sofort unscharf, kein Alarm, kein Anruf;
     * bei laufendem Alarm Alarm aus, Anrufkette beendet, unscharf.
     * Aus der Nacht heraus wird in der Eingangsverzögerung nur die Haustür freigegeben (Nacht bleibt scharf).
     */
    public function Acknowledge(): bool
    {
        return $this->WithLock('Zustand', fn () => $this->DoAcknowledge());
    }

    private function DoAcknowledge(): bool
    {
        $state = $this->GetVar('Zustand');
        $this->AddLog('Quittieren gedrückt (App), Zustand: ' . self::STATE_NAMES[$state], 'disarm');
        if ($state === self::S_DISARMED) {
            // Nichts zu tun, aber sicherheitshalber Hinweislicht, Countdown und Anruf aus.
            $this->StopBlink();
            $this->StopCountdown();
            $this->StopCallChain('quittiert');
            return true;
        }
        $this->CommandOff('App');
        $now = $this->GetVar('Zustand');
        if (in_array($state, [self::S_ENTRY, self::S_ALARM], true)) {
            // Bestätigung aufs Handy, damit man sieht, dass es angekommen ist.
            $this->Notify('warn', 'Quittiert', $now === self::S_NIGHT
                ? 'Haustür freigegeben, Nacht bleibt scharf.'
                : 'Alarmanlage unscharf. Kein Alarm, kein Anruf.');
        }
        return true;
    }

    /**
     * Ab v1.9.7: Haustür freigeben, ohne zu entschärfen (Knopf "Haustür freigeben", z. B. für den Nachbarn,
     * der ein Paket hineinstellt). Läuft gerade die Eingangsverzögerung, wird sie beendet; sonst ist die
     * Haustür ab jetzt für die eingestellte Zeit frei. Zustand und "Ausgang Abwesend" bleiben, wie sie sind.
     */
    public function ReleaseDoor(): bool
    {
        return $this->WithLock('Zustand', fn () => $this->DoReleaseDoor());
    }

    private function DoReleaseDoor(): bool
    {
        $state = $this->GetVar('Zustand');
        $base = $state === self::S_ENTRY ? $this->ReadAttributeInteger('ArmedFrom') : $state;
        if (!$this->Cfg('DoorRelease')) {
            $this->AddLog('Haustür freigeben (App): abgelehnt, „Türfreigabe für Gäste“ ist aus', 'disarm');
            $this->Notify('info', 'Türfreigabe abgelehnt', 'Die Türfreigabe für Gäste ist ausgeschaltet.');
            return false;
        }
        if ($state === self::S_ALARM) {
            $this->AddLog('Haustür freigeben (App): abgelehnt, Alarm läuft (bitte quittieren)', 'disarm');
            $this->Notify('warn', 'Türfreigabe abgelehnt', 'Alarm läuft. Zum Beenden ' . $this->AckHint() . '.');
            return false;
        }
        if (!in_array($base, [self::S_AWAY, self::S_NIGHT, self::S_VACATION], true)) {
            $this->AddLog('Haustür freigeben (App): nicht nötig, Anlage ist ' . self::STATE_NAMES[$state], 'disarm');
            return true;
        }
        if ($base === self::S_VACATION && !$this->Cfg('DoorReleaseVacation')) {
            $this->AddLog('Haustür freigeben (App): abgelehnt, im Urlaub abgeschaltet', 'disarm');
            $this->Notify('info', 'Türfreigabe abgelehnt', 'Im Urlaubsmodus ist die Türfreigabe abgeschaltet.');
            return false;
        }
        $guests = $this->GuestsOnline();
        $how = 'App' . (count($guests) > 0 ? ', Gast im WLAN: ' . implode(', ', $guests) : '');
        if ($state === self::S_ENTRY) {
            $this->EndEntryGuest('', $how);
            return true;
        }
        $until = $this->StartDoorRelease();
        $this->AddLog('Türfreigabe (' . $how . '): Haustür frei bis ' . date('H:i', $until) . ', ' . self::STATE_NAMES[$base] . ' bleibt', 'disarm');
        $this->Notify('info', 'Haustür freigegeben', 'Haustür frei bis ' . date('H:i', $until) . '. Anlage bleibt scharf.');
        return true;
    }

    /** Scharf schalten, obwohl noch ein Handy im WLAN ist (vergessenes Handy). */
    public function ArmAnyway(): bool
    {
        return $this->WithLock('Zustand', fn () => $this->DoArmAnyway());
    }

    private function DoArmAnyway(): bool
    {
        $names = '';
        $pid = $this->ReadPropertyInteger('PresenceInstance');
        if ($pid > 0 && IPS_InstanceExists($pid) && function_exists('APRES_MarkForgotten')) {
            $names = APRES_MarkForgotten($pid);
        }
        $this->AddLog('Trotzdem scharf geschaltet' . ($names !== '' ? ', als vergessen markiert: ' . $names : ''), 'arm');
        return $this->Arm(self::M_AWAY, 'App (trotzdem)');
    }

    public function GetStatus(): string
    {
        return json_encode([
            'state'    => $this->GetVar('Zustand'),
            'mode'     => $this->GetVar('Modus'),
            'alarm'    => $this->GetVar('Alarm'),
            'away'     => $this->GetVar('Abwesend'),
            'reason'   => $this->GetVar('Ausloesegrund'),
            'excluded' => json_decode($this->ReadAttributeString('Excluded'), true),
            'locked'   => json_decode($this->ReadAttributeString('Locked'), true),
            'counts'   => json_decode($this->ReadAttributeString('TriggerCounts'), true),
            'camera'   => $this->ReadAttributeInteger('ExtArmedID')
        ]);
    }

    /**
     * Ab v2.0.3: Batterien aller Melder jetzt prüfen und als Text ausgeben. Zeigt je Melder, was der Batteriemonitor
     * sagt und was in der LOWBAT-Variable von Symcon steht (mit Datum der letzten Änderung).
     */
    public function CheckBatteries(): string
    {
        $this->RefreshBatteryModule(true);
        $this->WithLock('Zustand', function () {
            $this->EvaluateFaults();
        });
        $useModule = $this->ReadPropertyInteger('BatteryInstance') > 0;
        $data = $this->BatteryModuleData();
        $lines = [$useModule ? 'Quelle: Batteriemonitor' : 'Quelle: eigene Prüfung (LOWBAT-Variablen in Symcon)'];
        if (!$this->Cfg('MonitorBattery')) {
            $lines[] = 'Achtung: „Batterie überwachen“ ist ausgeschaltet, es wird nichts gemeldet.';
        }
        if ($useModule && ($data['error'] ?? '') !== '') {
            $lines[] = 'Achtung: ' . $data['error'];
        }
        $words = ['low' => 'schwach', 'watch' => 'beobachten', 'ok' => 'OK'];
        foreach ($this->GetSensors() as $s) {
            $parts = [];
            if ($useModule) {
                $state = $this->BatteryModuleState($s['vid']);
                $parts[] = 'Batteriemonitor: ' . ($state === '' ? 'nicht gelistet, eigene Prüfung gilt' : ($words[$state] ?? $state));
            }
            foreach ($this->Maintenance($s['vid']) as $m) {
                if ($m['kind'] === 'battery') {
                    $parts[] = 'Symcon-Variable ' . $m['ident'] . ' #' . $m['vid'] . ': ' . (GetValue($m['vid']) ? 'schwach' : 'OK')
                        . ' seit ' . date('d.m.Y H:i', IPS_GetVariable($m['vid'])['VariableChanged']);
                }
            }
            $lines[] = $s['name'] . ': ' . (count($parts) > 0 ? implode('; ', $parts) : 'keine Batterie-Variable gefunden');
        }
        return implode("\n", $lines);
    }

    public function TestNotification(): bool
    {
        $this->Notify('alarm', 'TEST Alarmanlage', 'TEST: Dies ist eine Testnachricht der Alarmzentrale.');
        return true;
    }

    /**
     * Eintrag im Ereignisprotokoll, z. B. von der Klingel-, der Anwesenheit-Instanz oder eigenen Skripten.
     * Kategorie: alarm, arm, disarm, fault, resolved, camera, presence, sensor, message, bell, simulation, info.
     */
    public function LogEvent(string $Text, string $Category): bool
    {
        $this->AddLog($Text, in_array($Category, ['alarm', 'arm', 'disarm', 'fault', 'resolved', 'camera', 'presence', 'sensor', 'message', 'bell', 'simulation', 'info'], true) ? $Category : 'info');
        return true;
    }

    /** Ab v1.9.22: true = Kameraanbindung steht auf Hikvision-Modul (für die Klingel). */
    public function CameraExternal(): bool
    {
        return $this->CameraIsExternal();
    }

    /**
     * Ab v1.9.22, von der Klingel: Das Hikvision-Modul nimmt auf, unabhängig vom Modus.
     * false = Kameraanbindung ist aus.
     */
    public function Doorbell(string $Text): bool
    {
        if (!$this->CameraIsExternal()) {
            return false;
        }
        if ($this->Cfg('CameraBell') !== 0) {
            $this->QueueExternal('bell', 'Klingel', 0, $this->WithLabel($Text));
        }
        return true;
    }

    /** Formular-Knopf und Skripte: Text über die eingestellten Echos (oder dein Skript) sagen. */
    public function Say(string $Text): bool
    {
        return $this->Speak($Text, $this->Cfg('AnnounceVolume'), 'test');
    }

    // ---------------------------------------------------------------- Scharf / Unscharf

    private function Arm(int $mode, string $source, bool $auto = false): bool
    {
        $state = $this->GetVar('Zustand');
        if ($state === self::S_ENTRY || $state === self::S_ALARM) {
            $this->AddLog('Scharfschalten abgelehnt (' . $source . '): erst quittieren', 'arm');
            return false;
        }
        $target = [self::M_AWAY => self::S_AWAY, self::M_NIGHT => self::S_NIGHT, self::M_VACATION => self::S_VACATION][$mode] ?? -1;
        if ($target < 0) {
            return false;
        }
        if ($this->GetVar('Modus') === $mode && ($state === $target || ($state === self::S_EXIT && $mode !== self::M_NIGHT))) {
            return true;
        }

        if ($mode === self::M_AWAY && $this->ExternalVacation()) {
            $openVacation = $this->OpenSensors(self::M_VACATION);
            if (count($openVacation) === 0) {
                $mode = self::M_VACATION;
                $target = self::S_VACATION;
                $source .= ', Urlaub laut Variable';
            } else {
                $this->AddLog('Urlaub laut Variable, aber offen: ' . implode(', ', array_column($openVacation, 'name')) . '. Abwesend statt Urlaub');
            }
            if ($this->GetVar('Modus') === $mode && ($state === $target || $state === self::S_EXIT)) {
                return true;
            }
        }

        $open = $this->OpenSensors($mode);
        $names = implode(', ', array_column($open, 'name'));
        if ($mode === self::M_VACATION && count($open) > 0) {
            $this->Notify('info', 'Urlaub nicht scharf', 'Nicht scharf geschaltet, bitte erst schließen: ' . $names);
            $this->AddLog('Urlaub abgelehnt, offen: ' . $names, 'arm');
            $this->SetVar('Modus', $this->GetVar('Modus'));
            return false;
        }

        $this->SetPendingArm(0);
        // Nur eine vom Zeitplan geschaltete Nacht beendet der Zeitplan am Morgen auch wieder (ab v1.9.5 auch nachträglich).
        $this->WriteAttributeBoolean('NightBySchedule', $mode === self::M_NIGHT && $this->IsScheduled($source));
        $this->WriteAttributeString('Excluded', json_encode(array_column($open, 'vid')));
        $this->WriteAttributeInteger('DoorReleaseUntil', 0);
        $this->ClearLocks();
        $this->SetAlarmOutput(false);
        $this->SetVar('Modus', $mode);

        if ($mode === self::M_NIGHT) {
            $this->StopCountdown();
            $this->SetVar('Abwesend', false);
            $this->Simulation('Stop');
            $this->SetState(self::S_NIGHT);
            $this->AddLog('Nacht scharf (' . $source . ')' . ($names !== '' ? ', offen und ausgenommen bis geschlossen: ' . $names : ''), 'arm');
            if ($names !== '') {
                $this->Notify('info', 'Nachtmodus aktiv', 'Hinweis: ' . $names . ' offen. Wird überwacht, sobald geschlossen.');
            }
            $this->Announce('Armed', ['modus' => self::MODE_NAMES[$mode]], $names, $this->IsScheduled($source));
        } else {
            $this->SetState(self::S_EXIT);
            $this->StartCountdown($this->Cfg('ExitDelay'));
            $this->SetTimerInterval('ExitDone', max(1, $this->Cfg('ExitDelay')) * 1000);
            $this->AddLog(self::MODE_NAMES[$mode] . ' wird scharf (' . $source . ')' . ($names !== '' ? ', ohne: ' . $names : ''), 'arm');
            if ($names !== '') {
                $this->Notify('info', 'Scharf ohne Fenster', 'Scharf ohne: ' . $names . '. Wird überwacht, sobald geschlossen.');
            }
            $this->Announce('Exit', ['modus' => self::MODE_NAMES[$mode], 'sekunden' => (string) $this->Cfg('ExitDelay')], $names, $this->IsScheduled($source));
        }
        $this->UpdateOpenSensors();
        $this->WarnFaultsOnArm();
        return true;
    }

    /** Beim Scharfschalten an leere Batterien, Funkstörungen und Sabotage erinnern (scharf wird trotzdem). */
    private function WarnFaultsOnArm(): void
    {
        if (!$this->Cfg('WarnOnArm')) {
            return;
        }
        $this->EvaluateFaults();
        $faults = json_decode($this->ReadAttributeString('Faults'), true) ?: [];
        if (count($faults) === 0) {
            return;
        }
        $this->AddLog('Scharf trotz Störung: ' . implode(', ', $faults), 'fault');
        $this->Notify('warn', 'Scharf trotz Störung', 'Achtung: ' . implode(', ', $faults) . '.');
    }

    private function OnExitDone(): void
    {
        $this->SetTimerInterval('ExitDone', 0);
        $this->StopCountdown();
        if ($this->GetVar('Zustand') !== self::S_EXIT) {
            return;
        }
        $vacation = $this->GetVar('Modus') === self::M_VACATION;
        $this->SetState($vacation ? self::S_VACATION : self::S_AWAY);
        $this->SetVar('Abwesend', true);
        $this->ShuttersOnAway();
        $this->Simulation('Start', $vacation);
        $this->AddLog(($vacation ? 'Urlaub' : 'Abwesend') . ' scharf', 'arm');
        $this->Notify('info', 'Alarmanlage scharf', ($vacation ? 'Urlaub' : 'Abwesend') . ' scharf geschaltet.');
        $this->Announce('Armed', ['modus' => $vacation ? 'Urlaub' : 'Abwesend']);
    }

    /** Unscharf-Befehl von App oder Taster. In der Eingangsverzögerung aus der Nacht: nur Eingang freigeben. */
    private function CommandOff(string $source): void
    {
        $state = $this->GetVar('Zustand');
        if ($state === self::S_ENTRY && $this->ReadAttributeInteger('ArmedFrom') === self::S_NIGHT) {
            $this->EndEntryAuthorized('', $source);
            return;
        }
        $this->Disarm($source);
    }

    private function Disarm(string $source): void
    {
        $wasArmed = $this->GetVar('Zustand') !== self::S_DISARMED;
        $wasAway = (bool) $this->GetVar('Abwesend');
        foreach (['ExitDone', 'EntryDone', 'EntryPoll', 'AlarmDone', 'ArrivalCheck'] as $timer) {
            $this->SetTimerInterval($timer, 0);
        }
        $this->SetPendingArm(0);
        $this->WriteAttributeBoolean('NightBySchedule', false);
        $this->WriteAttributeInteger('DoorReleaseUntil', 0);
        $this->StopCountdown();
        $this->StopBlink();
        $this->SetAlarmOutput(false);
        $this->StopCallChain('unscharf geschaltet');
        $this->SetVar('Abwesend', false);
        $this->SetVar('Modus', self::M_OFF);
        $this->SetState(self::S_DISARMED);
        $this->Simulation('RestoreLights');
        $this->Simulation('Stop');
        $this->WriteAttributeString('Excluded', '[]');
        $this->ClearLocks();
        $this->UpdateOpenSensors();
        if ($wasArmed) {
            $this->AddLog('Unscharf (' . $source . ')', 'disarm');
            $this->Announce('Disarmed', [], '', $this->IsScheduled($source));
        }
        if ($wasAway) {
            $this->ShuttersOnReturn();
        }
    }

    // ---------------------------------------------------------------- Rollläden bei Abwesend (v1.9.12)

    /** Liste „Rollläden bei Abwesend“: LEVEL-Variable und Name. */
    private function AwayShutters(): array
    {
        $list = [];
        foreach (json_decode($this->ReadPropertyString('AwayShutters'), true) ?: [] as $row) {
            $vid = (int) ($row['LevelID'] ?? 0);
            if ($vid <= 0 || !IPS_VariableExists($vid)) {
                continue;
            }
            $name = trim((string) ($row['Name'] ?? ''));
            if ($name === '') {
                $name = IPS_GetParent($vid) > 0 ? IPS_GetName(IPS_GetParent($vid)) : IPS_GetName($vid);
            }
            $list[] = ['vid' => $vid, 'name' => $name];
        }
        return $list;
    }

    private function ShutterPercent(int $vid): float
    {
        $level = (float) GetValue($vid);
        return $this->ShutterScaleIsPercent($vid) ? $level : $level * 100;
    }

    private function MoveShutter(int $vid, int $percent): bool
    {
        $value = $this->ShutterScaleIsPercent($vid) ? (float) $percent : $percent / 100.0;
        if (IPS_GetVariable($vid)['VariableType'] === VARIABLETYPE_INTEGER) {
            $value = (int) round($value);
        }
        try {
            return @RequestAction($vid, $value) !== false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Abwesend scharf: Rollläden der Liste schließen (nur wenn eingeschaltet, sonst macht das dein eigenes Ereignis). */
    private function ShuttersOnAway(): void
    {
        $shutters = $this->AwayShutters();
        if (!$this->Cfg('ShutterCloseAway') || count($shutters) === 0) {
            return;
        }
        $level = max(0, min(100, $this->Cfg('ShutterCloseLevel')));
        $moved = [];
        $failed = [];
        foreach ($shutters as $sh) {
            if ($this->ShutterPercent($sh['vid']) <= $level + 1) {
                continue;
            }
            if ($this->MoveShutter($sh['vid'], $level)) {
                $moved[] = $sh['name'];
            } else {
                $failed[] = $sh['name'];
            }
        }
        if (count($moved) > 0) {
            $this->AddLog('Rollläden runter auf ' . $level . ' % (Abwesend): ' . implode(', ', $moved), 'shutter');
        }
        if (count($failed) > 0) {
            $this->AddLog('Rollladen ließ sich nicht fahren: ' . implode(', ', $failed), 'fault');
        }
    }

    /** Nach dem Entschärfen aus Abwesend/Urlaub: Rollläden der Liste hoch, wenn Tag und Wochenplan „oben“ sagen. */
    private function ShuttersOnReturn(): void
    {
        $shutters = $this->AwayShutters();
        if (!$this->Cfg('ShutterOpenArrival') || count($shutters) === 0) {
            return;
        }
        [$allowed, $why] = $this->ShutterUpAllowed();
        if (!$allowed) {
            $this->AddLog('Rollläden bleiben unten: ' . $why, 'shutter');
            return;
        }
        $level = max(0, min(100, $this->Cfg('ShutterOpenLevel')));
        $moved = [];
        $failed = [];
        foreach ($shutters as $sh) {
            if ($this->ShutterPercent($sh['vid']) >= $level - 1) {
                continue; // schon oben (oder höher)
            }
            if ($this->MoveShutter($sh['vid'], $level)) {
                $moved[] = $sh['name'];
            } else {
                $failed[] = $sh['name'];
            }
        }
        if (count($moved) > 0) {
            $this->AddLog('Rollläden hoch auf ' . $level . ' % (' . $why . '): ' . implode(', ', $moved), 'shutter');
        } elseif (count($failed) === 0) {
            $this->AddLog('Rollläden sind schon oben', 'info');
        }
        if (count($failed) > 0) {
            $this->AddLog('Rollladen ließ sich nicht fahren: ' . implode(', ', $failed), 'fault');
        }
    }

    /**
     * Dürfen die Rollläden jetzt hoch? Jede verknüpfte Bedingung muss „oben“ sagen:
     * Tag-Variable true, Wochenplan mit aktueller Aktion „hoch/oben/…“ (oder Bool-Variable true).
     * Ohne Verknüpfung: nur außerhalb der Nachtzeit der Alarmanlage.
     * @return array{0: bool, 1: string}
     */
    private function ShutterUpAllowed(): array
    {
        $reasons = [];
        $day = $this->ReadPropertyInteger('ShutterDayVariable');
        if ($day > 0 && IPS_VariableExists($day)) {
            if (!(bool) GetValue($day)) {
                return [false, 'es ist Nacht (' . IPS_GetName($day) . ' = aus)'];
            }
            $reasons[] = 'es ist Tag';
        }
        $plan = $this->ReadPropertyInteger('ShutterSchedule');
        if ($plan > 0) {
            if (IPS_VariableExists($plan)) {
                if (!(bool) GetValue($plan)) {
                    return [false, 'Plan sagt unten (' . IPS_GetName($plan) . ' = aus)'];
                }
                $reasons[] = 'Plan sagt oben';
            } else {
                $action = $this->ScheduleActionName($plan);
                if ($action === null) {
                    $this->AddLog('Wochenplan für Rollläden nicht lesbar (Ereignis ' . $plan . ' fehlt oder ist kein Wochenplan)', 'fault');
                    return [false, 'Wochenplan nicht lesbar'];
                }
                if (!$this->IsShutterUpAction($action)) {
                    return [false, 'Wochenplan steht auf „' . $action . '“'];
                }
                $reasons[] = 'Wochenplan „' . $action . '“';
            }
        }
        if (count($reasons) === 0) {
            if ($this->InNight(time())) {
                return [false, 'Nachtzeit der Alarmanlage'];
            }
            $reasons[] = 'außerhalb der Nachtzeit';
        }
        return [true, implode(', ', $reasons)];
    }

    private function IsShutterUpAction(string $action): bool
    {
        $name = mb_strtolower($action);
        foreach (explode(',', $this->ReadPropertyString('ShutterScheduleUp')) as $word) {
            $word = mb_strtolower(trim($word));
            if ($word !== '' && strpos($name, $word) !== false) {
                return true;
            }
        }
        return false;
    }

    /** Name der Aktion, die im Wochenplan jetzt gilt (letzter Schaltpunkt davor, notfalls aus den Vortagen). */
    private function ScheduleActionName(int $eid): ?string
    {
        if (!IPS_EventExists($eid)) {
            return null;
        }
        $event = IPS_GetEvent($eid);
        if ((int) ($event['EventType'] ?? -1) !== 2) {
            return null;
        }
        $names = [];
        foreach ($event['ScheduleActions'] ?? [] as $a) {
            $names[(int) $a['ID']] = (string) $a['Name'];
        }
        $now = time();
        for ($back = 0; $back < 8; $back++) {
            $midnight = strtotime('today', $now) - $back * 86400;
            $midnight = strtotime(date('Y-m-d', $midnight + 43200) . ' 00:00:00');
            $bit = 1 << ((int) date('N', $midnight) - 1);
            $limit = $back === 0 ? $now - $midnight : 86400;
            $best = null;
            $bestSec = -1;
            foreach ($event['ScheduleGroups'] ?? [] as $group) {
                if ((((int) $group['Days']) & $bit) === 0) {
                    continue;
                }
                foreach ($group['Points'] ?? [] as $point) {
                    $st = $point['Start'];
                    $sec = (int) $st['Hour'] * 3600 + (int) $st['Minute'] * 60 + (int) $st['Second'];
                    if ($sec <= $limit && $sec > $bestSec) {
                        $bestSec = $sec;
                        $best = (int) $point['ActionID'];
                    }
                }
            }
            if ($best !== null) {
                return $names[$best] ?? ('Aktion ' . $best);
            }
        }
        return null;
    }

    // ---------------------------------------------------------------- Melder

    private function OnSensor(array $s, bool $open): void
    {
        $this->ReleaseLocks($s['vid']);
        $this->UpdateOpenSensors();
        $current = $this->GetVar('Zustand');
        if ($current !== self::S_DISARMED && $this->Cfg('LogSensors')) {
            // Nur solange scharf (auch Ausgangs-/Eingangsverzögerung und Alarm), sonst wird das Protokoll voll.
            $this->AddLog($s['name'] . ($open ? ' geöffnet' : ' geschlossen') . ' (' . self::STATE_NAMES[$current] . ')', 'sensor');
        }
        if ($open && $s['delayed']) {
            // Haustür: Das Hikvision-Modul legt (wenn dort eingeschaltet) immer Bilder im Ordner ab, unabhängig vom Modus.
            $this->Camera('archive', $s['name'] . ' geöffnet', $s['preset'], $s['name']);
        }
        $excluded = json_decode($this->ReadAttributeString('Excluded'), true) ?: [];
        if (in_array($s['vid'], $excluded, true)) {
            if (!$open) {
                $excluded = array_values(array_diff($excluded, [$s['vid']]));
                $this->WriteAttributeString('Excluded', json_encode($excluded));
                $this->AddLog($s['name'] . ' geschlossen, wird wieder überwacht');
            }
            return;
        }
        if (!$open) {
            $this->ForgetVent($s['vid']);
            return;
        }

        $state = $this->GetVar('Zustand');
        $base = $state === self::S_ENTRY ? $this->ReadAttributeInteger('ArmedFrom') : $state;
        if (!in_array($base, [self::S_AWAY, self::S_NIGHT, self::S_VACATION], true) || $state === self::S_ALARM) {
            return;
        }
        if (!$this->SensorActiveIn($s, $base)) {
            return;
        }
        if (in_array($s['vid'], json_decode($this->ReadAttributeString('Locked'), true) ?: [], true)) {
            $this->SendDebug('Gesperrt', $s['name'], 0);
            $this->AddLog($s['name'] . ' geöffnet: kein Alarm, Melder ist gesperrt (zu oft ausgelöst)');
            return;
        }
        if ($base === self::S_NIGHT && $s['shutter'] > 0) {
            [$down, $why] = $this->ShutterDownAtOpening($s);
            if ($down) {
                $this->SendDebug('Rollladen unten', $s['name'] . ' geöffnet, kein Alarm (' . $why . ')', 0);
                $this->AddLog($s['name'] . ' geöffnet: kein Alarm, Rollladen unten bzw. auf Schlitz' . ($why !== '' ? ' (' . $why . ')' : ''));
                $vent = json_decode($this->ReadAttributeString('VentOpened'), true) ?: [];
                $vent[(string) $s['vid']] = time();
                $this->WriteAttributeString('VentOpened', json_encode($vent));
                return;
            }
            // Ab v1.9.14: im Protokoll steht, warum das Fenster trotz Rollladen Alarm auslöst.
            $this->AddLog($s['name'] . ' geöffnet: Rollladen zählt nicht als unten (' . $why . ')', 'alarm');
        } elseif ($base === self::S_NIGHT && !$s['door'] && !$s['delayed']) {
            // Ab v1.9.16: Fenster ohne Rollladen-Variable, damit man im Protokoll sieht, warum keine Ausnahme galt.
            $this->AddLog($s['name'] . ' geöffnet: kein Rollladen eingetragen, keine Rollladen-Ausnahme', 'alarm');
        }

        if ($s['delayed']) {
            if ($state === self::S_ENTRY) {
                return;
            }
            if (in_array($base, [self::S_AWAY, self::S_VACATION], true)) {
                $this->Camera('door', $s['name'] . ' geöffnet (' . self::STATE_NAMES[$base] . '), ' . date('H:i'), $s['preset'], $s['name']);
            }
            if ($base !== self::S_VACATION) {
                $who = $this->AuthorizedArrival();
                if ($who !== '') {
                    $this->EntryAuthorized($base, $who, 'WLAN');
                    return;
                }
            }
            // Ab v1.9.7: Türfreigabe für Gäste. Anlage bleibt scharf, nur die Haustür ist eine Zeit lang frei.
            $until = $this->ReadAttributeInteger('DoorReleaseUntil');
            if ($until > time()) {
                $this->WriteAttributeBoolean('DoorReleaseUsed', true);
                $this->AddLog($s['name'] . ' geöffnet: Türfreigabe bis ' . date('H:i', $until) . ', ' . self::STATE_NAMES[$base] . ' bleibt', 'disarm');
                return;
            }
            $guest = $this->GuestRelease($base);
            if ($guest !== '') {
                $until = $this->StartDoorRelease(true);
                $this->AddLog('Türfreigabe durch ' . $guest . ' (zu Gast, WLAN): ' . $s['name'] . ' frei bis ' . date('H:i', $until) . ', ' . self::STATE_NAMES[$base] . ' bleibt', 'disarm');
                $this->Notify('info', 'Türfreigabe', $guest . ' (zu Gast) hat ' . $s['name'] . ' geöffnet. Anlage bleibt scharf.');
                return;
            }
            $this->StartEntry($s);
            return;
        }
        $this->TriggerAlarm($s['name'], $s['vid']);
    }

    private function OnShutter(array $s): void
    {
        if ($this->GetVar('Zustand') !== self::S_NIGHT || $this->ShutterClosed($s) || !$this->IsOpenValue(GetValue($s['vid']))) {
            return;
        }
        $excluded = json_decode($this->ReadAttributeString('Excluded'), true) ?: [];
        if (!in_array($s['vid'], $excluded, true)) {
            $excluded[] = $s['vid'];
            $this->WriteAttributeString('Excluded', json_encode($excluded));
            $vent = json_decode($this->ReadAttributeString('VentOpened'), true) ?: [];
            $openedAt = (int) ($vent[(string) $s['vid']] ?? 0);
            if ($openedAt > 0 && time() - $openedAt <= max(0, $this->Cfg('ShutterGrace'))) {
                // Ab v1.9.14: Rollladen fährt direkt nach dem Öffnen hoch (Lüftungsposition): gewollt, keine Mitteilung.
                $this->AddLog($s['name'] . ' wird gelüftet, Rollladen auf ' . round($this->ShutterPercent($s['shutter'])) . ' %: ausgenommen bis geschlossen');
                return;
            }
            $this->AddLog($s['name'] . ' offen, Rollladen oben: ausgenommen bis geschlossen');
            $this->Notify('info', 'Fenster offen', $s['name'] . ' offen, Rollladen oben. Wird überwacht, sobald geschlossen.');
        }
    }

    private function OnSabotage(array $s): void
    {
        if (!$this->Cfg('MonitorSabotage')) {
            return;
        }
        $state = $this->GetVar('Zustand');
        if ($state === self::S_ALARM) {
            $this->AddLog('Sabotage an ' . $s['name'] . ' (Alarm läuft bereits)', 'alarm');
            return;
        }
        if (in_array($state, [self::S_AWAY, self::S_NIGHT, self::S_VACATION, self::S_ENTRY], true) || $this->Cfg('SabotageAlwaysAlarm')) {
            $this->TriggerAlarm('Sabotage ' . $s['name'], -$s['vid']);
        } else {
            $this->AddLog('Sabotage an ' . $s['name'], 'fault');
            $this->Notify('info', 'Sabotage', 'Sabotage gemeldet: ' . $s['name']);
        }
    }

    private function OnButton(array $b): void
    {
        switch ($b['action']) {
            case 0:
                $blocked = $this->ButtonDisarmBlocked();
                if ($blocked !== '') {
                    $this->AddLog('Taster ' . $b['name'] . ': Entschärfen abgelehnt (' . $blocked . ')', 'disarm');
                    $this->Notify('warn', 'Taster abgelehnt', 'Taster ' . $b['name'] . ' gedrückt, aber nicht entschärft: ' . $blocked . '.');
                    break;
                }
                $this->CommandOff('Taster ' . $b['name']);
                break;
            case 1:
                $this->Arm(self::M_NIGHT, 'Taster ' . $b['name']);
                break;
            case 2:
                $this->Arm(self::M_AWAY, 'Taster ' . $b['name']);
                break;
            case 3:
                $this->Arm(self::M_VACATION, 'Taster ' . $b['name']);
                break;
        }
    }

    /**
     * Ab v1.9.5: Darf der Taster gerade entschärfen? Leer = ja, sonst der Grund.
     * Einstellung "Taster entschärft": 0 immer, 1 nur mit berechtigtem Handy im WLAN, 2 nur nachts die Haustür freigeben.
     * Unscharf und Ausgangsverzögerung abbrechen geht immer (dabei wird nichts entschärft, was scharf ist).
     */
    private function ButtonDisarmBlocked(): string
    {
        $state = $this->GetVar('Zustand');
        if ($state === self::S_DISARMED || $state === self::S_EXIT) {
            return '';
        }
        switch ($this->Cfg('ButtonDisarmMode')) {
            case 1:
                if ($this->OperatorInWlan()) {
                    return '';
                }
                $pid = $this->ReadPropertyInteger('PresenceInstance');
                if ($pid > 0 && IPS_InstanceExists($pid) && function_exists('APRES_Refresh') && $this->PresenceValue('Verbindung') !== false) {
                    @APRES_Refresh($pid);
                    if ($this->OperatorInWlan()) {
                        return '';
                    }
                }
                return 'kein berechtigtes Handy im WLAN';
            case 2:
                if ($state === self::S_ENTRY && $this->ReadAttributeInteger('ArmedFrom') === self::S_NIGHT) {
                    return '';
                }
                return 'der Taster gibt nur nachts die Haustür frei';
        }
        return '';
    }

    // ---------------------------------------------------------------- Eingangsverzögerung

    private function StartEntry(array $s): void
    {
        $from = $this->GetVar('Zustand');
        $this->WriteAttributeInteger('ArmedFrom', $from);
        $this->WriteAttributeString('EntrySensor', json_encode(['name' => $s['name'], 'vid' => $s['vid']]));
        $this->SetState(self::S_ENTRY);
        $delay = max(1, $this->Cfg('EntryDelay'));
        // Ab v1.9.1: Eine berechtigte Person ist gerade ins Umfeld gekommen (Geofence), ihr Handy aber noch
        // nicht im WLAN. Dann gilt die Wartezeit der Anwesenheit statt der kurzen Eingangsverzögerung.
        // Entschärft wird trotzdem nur, wenn das WLAN kommt (oder per Quittieren).
        $zone = $from === self::S_VACATION ? ['', 0] : $this->ExpectedArrival();
        // Ab v1.9.5 höchstens 10 Minuten: Die lange Wartezeit gilt für jeden, der in dieser Zeit die Tür öffnet.
        $zone[1] = min(600, $zone[1]);
        $extra = '';
        if ($zone[1] > $delay) {
            $extra = ', ' . $zone[0] . ' im Umfeld: Wartezeit bis ' . date('H:i:s', time() + $zone[1]) . ' statt ' . $delay . ' s';
            $delay = $zone[1];
        }
        $this->StartCountdown($delay);
        $this->SetTimerInterval('EntryDone', $delay * 1000);
        $this->SetTimerInterval('EntryPoll', 3 * 1000);
        $this->StartBlink();
        $this->AddLog($s['name'] . ' geöffnet, Eingangsverzögerung ' . $delay . ' s' . $extra, 'alarm');
        if ($this->Cfg('EntryPush')) {
            // Tippen auf die Mitteilung öffnet direkt "Quittieren".
            $this->Notify('warn', $s['name'] . ' geöffnet', 'Alarm in ' . $delay . ' s. Zum Entschärfen ' . $this->AckHint() . '.', $this->AckTarget());
        }
        $this->Announce('Entry', ['melder' => $s['name'], 'sekunden' => (string) $delay]);
    }

    private function OnEntryPoll(): void
    {
        if ($this->GetVar('Zustand') !== self::S_ENTRY) {
            $this->SetTimerInterval('EntryPoll', 0);
            return;
        }
        $from = $this->ReadAttributeInteger('ArmedFrom');
        $guests = $this->Cfg('DoorRelease') && ($from !== self::S_VACATION || $this->Cfg('DoorReleaseVacation'));
        if ($from === self::S_VACATION && !$guests) {
            return;
        }
        $pid = $this->ReadPropertyInteger('PresenceInstance');
        // Bei gestörter WLAN-Quelle nicht alle 3 s aktiv nachfragen (jeder Versuch hängt bis zum Timeout).
        if ($pid > 0 && IPS_InstanceExists($pid) && function_exists('APRES_Refresh') && $this->PresenceValue('Verbindung') !== false) {
            @APRES_Refresh($pid);
        }
        if ($from !== self::S_VACATION) {
            $who = $this->AuthorizedArrival();
            if ($who !== '') {
                $this->EndEntryAuthorized($who, 'WLAN');
                return;
            }
        }
        $guest = $this->GuestRelease($from);
        if ($guest !== '') {
            $this->EndEntryGuest($guest, 'WLAN');
        }
    }

    private function OnEntryDone(): void
    {
        $this->SetTimerInterval('EntryDone', 0);
        $this->SetTimerInterval('EntryPoll', 0);
        $this->StopCountdown();
        $this->StopBlink();
        if ($this->GetVar('Zustand') !== self::S_ENTRY) {
            return;
        }
        $from = $this->ReadAttributeInteger('ArmedFrom');
        $sensor = json_decode($this->ReadAttributeString('EntrySensor'), true) ?: ['name' => 'Haustür', 'vid' => 0];

        if ($from === self::S_AWAY && $this->Cfg('SuppressIfPresent') && $this->PresenceValue('Anwesend') === true && $this->ResidentHomeByWlan()) {
            $this->Notify('info', 'Kein Alarm', $sensor['name'] . ' geöffnet, aber jemand ist zuhause. Anlage unscharf.');
            $this->Disarm('jemand ist zuhause');
            return;
        }
        $this->SetState($from);
        $this->TriggerAlarm($sensor['name'], (int) $sensor['vid']);
    }

    /** Berechtigte Ankunft direkt beim Öffnen der Tür (ohne Countdown). */
    private function EntryAuthorized(int $base, string $who, string $how): void
    {
        if ($base === self::S_NIGHT) {
            $this->AddLog('Haustür freigegeben: ' . $who . ' (' . $how . ')', 'disarm');
            $this->Notify('info', 'Haustür freigegeben', $who . ' ist zuhause, Haustür freigegeben.');
            return;
        }
        $this->Disarm($who . ' (' . $how . ')');
        $this->Notify('info', 'Alarmanlage unscharf', $who . ' ist zuhause, Anlage unscharf.');
    }

    /** Berechtigte Person während der Eingangsverzögerung erkannt oder Taster/App. */
    private function EndEntryAuthorized(string $who, string $how): void
    {
        $from = $this->ReadAttributeInteger('ArmedFrom');
        $this->SetTimerInterval('EntryDone', 0);
        $this->SetTimerInterval('EntryPoll', 0);
        $this->StopCountdown();
        $this->StopBlink();
        $label = $who !== '' ? $who . ' (' . $how . ')' : $how;
        if ($from === self::S_NIGHT) {
            $this->SetState(self::S_NIGHT);
            $this->AddLog('Eingang quittiert: ' . $label . ', Nacht bleibt scharf', 'disarm');
            $this->Notify('info', 'Haustür freigegeben', ($who !== '' ? $who . ' ist zuhause' : 'Eingang quittiert per ' . $how) . ', Haustür freigegeben.');
            return;
        }
        $this->Disarm($label);
        $this->Notify('info', 'Alarmanlage unscharf', 'Unscharf: ' . $label);
    }

    /**
     * Ab v1.9.7: Gast ("nur Türfreigabe") erkannt oder Knopf "Haustür freigeben" in der Eingangsverzögerung.
     * Countdown aus, zurück in den scharfen Zustand von vorher, Haustür eine Zeit lang frei. Nicht entschärft.
     */
    private function EndEntryGuest(string $who, string $how): void
    {
        $from = $this->ReadAttributeInteger('ArmedFrom');
        $this->SetTimerInterval('EntryDone', 0);
        $this->SetTimerInterval('EntryPoll', 0);
        $this->StopCountdown();
        $this->StopBlink();
        $this->SetState($from);
        $until = $this->StartDoorRelease(true);
        $label = $who !== '' ? 'durch ' . $who . ' (zu Gast, ' . $how . ')' : '(' . $how . ')';
        $this->AddLog('Türfreigabe ' . $label . ': Eingangsverzögerung beendet, Haustür frei bis ' . date('H:i', $until) . ', ' . self::STATE_NAMES[$from] . ' bleibt', 'disarm');
        $this->Notify('info', 'Türfreigabe', ($who !== '' ? $who . ' (zu Gast) ist an der Haustür' : 'Haustür freigegeben per ' . $how) . '. Kein Alarm, Anlage bleibt scharf.');
    }

    /** $opened: Die Haustür ist dabei schon offen gewesen (Ankunft eines Bewohners danach zählt wie Haustür + Handy). */
    private function StartDoorRelease(bool $opened = false): int
    {
        $until = time() + max(1, $this->Cfg('DoorReleaseMinutes')) * 60;
        $this->WriteAttributeInteger('DoorReleaseUntil', $until);
        $this->WriteAttributeBoolean('DoorReleaseUsed', $opened);
        return $until;
    }

    /**
     * Ab v1.9.7: Gibt ein Gast ("Nur Türfreigabe" in der Anwesenheit) gerade die Haustür frei? Name oder leer.
     * Standard: nur wenn sein Handy innerhalb des Ankunftsfensters ins WLAN gekommen ist. Das WLAN ist für
     * beide Wohnungen dasselbe, "im WLAN" heißt also nur "in seiner eigenen Wohnung". Auf Wunsch (Modus 1)
     * reicht es, dass das Handy im WLAN ist (bequem, aber dann löst die Haustür nie aus, solange er zuhause ist).
     */
    private function GuestRelease(int $base): string
    {
        if (!$this->Cfg('DoorRelease') || ($base === self::S_VACATION && !$this->Cfg('DoorReleaseVacation'))) {
            return '';
        }
        $since = time() - max(1, $this->Cfg('ArrivalWindow')) * 60;
        $always = $this->Cfg('DoorReleaseMode') === 1;
        foreach ($this->GetPersons() as $p) {
            if (!empty($p['doorOnly']) && $p['online'] && !$p['forgotten'] && ($always || (int) $p['lastArrival'] >= $since)) {
                return (string) $p['name'];
            }
        }
        return '';
    }

    /** Namen der Gäste ("Nur Türfreigabe"), deren Handy gerade im WLAN ist. */
    private function GuestsOnline(): array
    {
        $names = [];
        foreach ($this->GetPersons() as $p) {
            if (!empty($p['doorOnly']) && $p['online']) {
                $names[] = (string) $p['name'];
            }
        }
        return $names;
    }

    // ---------------------------------------------------------------- Alarm

    /** Name zum Schlüssel einer Sperre: Variable des Melders, negativ = dessen Sabotagekontakt. */
    private function LockName(int $key): string
    {
        foreach ($this->GetSensors() as $s) {
            if ($s['vid'] === abs($key)) {
                return ($key < 0 ? 'Sabotage ' : '') . $s['name'];
            }
        }
        return '';
    }

    private function ShowLocked(array $locked): void
    {
        $this->SetVar('GesperrteMelder', implode(', ', array_filter(array_map(fn ($key) => $this->LockName((int) $key), $locked))));
    }

    /** Beim Scharf- und Unscharfschalten beginnt die Zählung neu. */
    private function ClearLocks(): void
    {
        $this->WriteAttributeString('TriggerCounts', '{}');
        $this->WriteAttributeString('Locked', '[]');
        $this->WriteAttributeString('LockedAt', '{}');
        $this->SetVar('GesperrteMelder', '');
    }

    /**
     * Ab v1.9.21: Gesperrte Melder nach "LockMinutes" wieder überwachen (0 = erst beim Entschärfen).
     * $current = Melder, der gerade schaltet; für ihn braucht es keinen Hinweis "steht offen".
     */
    private function ReleaseLocks(int $current = 0): void
    {
        $locked = json_decode($this->ReadAttributeString('Locked'), true) ?: [];
        $minutes = $this->Cfg('LockMinutes');
        if (count($locked) === 0 || $minutes <= 0) {
            return;
        }
        $since = json_decode($this->ReadAttributeString('LockedAt'), true) ?: [];
        $counts = json_decode($this->ReadAttributeString('TriggerCounts'), true) ?: [];
        $free = [];
        foreach ($locked as $key) {
            // Sperre aus der Zeit vor v1.9.21 hat keinen Beginn: Sie zählt ab jetzt.
            $since[(string) $key] = (int) ($since[(string) $key] ?? time());
            if (time() - $since[(string) $key] >= $minutes * 60) {
                $free[] = $key;
                unset($since[(string) $key], $counts[(string) $key]);
            }
        }
        $this->WriteAttributeString('LockedAt', json_encode((object) $since));
        if (count($free) === 0) {
            return;
        }
        $locked = array_values(array_diff($locked, $free));
        $this->WriteAttributeString('Locked', json_encode($locked));
        $this->WriteAttributeString('TriggerCounts', json_encode((object) $counts));
        $this->ShowLocked($locked);
        foreach ($free as $key) {
            $name = $this->LockName($key);
            if ($name === '') {
                continue;
            }
            $this->AddLog($name . ': Sperre nach ' . $minutes . ' min beendet, wird wieder überwacht', 'fault');
            if ($key > 0 && $key !== $current && IPS_VariableExists($key) && $this->IsOpenValue(GetValue($key))) {
                $this->Notify('warn', 'Melder steht offen', $name . ' wird wieder überwacht, steht aber offen. Bitte nachsehen.');
            }
        }
    }

    private function TriggerAlarm(string $name, int $key): void
    {
        $this->ReleaseLocks(abs($key));
        $counts = json_decode($this->ReadAttributeString('TriggerCounts'), true) ?: [];
        $locked = json_decode($this->ReadAttributeString('Locked'), true) ?: [];
        $max = $this->Cfg('MaxFalseTriggers');
        $count = (int) ($counts[(string) $key] ?? 0);

        if ($max > 0 && $count >= $max) {
            if (!in_array($key, $locked, true)) {
                $locked[] = $key;
                $this->WriteAttributeString('Locked', json_encode($locked));
                $since = json_decode($this->ReadAttributeString('LockedAt'), true) ?: [];
                $since[(string) $key] = time();
                $this->WriteAttributeString('LockedAt', json_encode($since));
                $this->ShowLocked($locked);
                $minutes = $this->Cfg('LockMinutes');
                $until = $minutes > 0 ? 'bis ' . date('H:i', time() + $minutes * 60) : 'bis zum Entschärfen';
                $this->AddLog($name . ' nach ' . $max . ' Auslösungen gesperrt ' . $until, 'fault');
                $this->Notify('info', 'Melder gesperrt', $name . ' hat ' . $max . '-mal ausgelöst und wird ' . $until . ' ignoriert.');
            }
            return;
        }
        $counts[(string) $key] = $count + 1;
        $this->WriteAttributeString('TriggerCounts', json_encode($counts));

        $from = $this->GetVar('Zustand');
        if ($from === self::S_ENTRY) {
            $from = $this->ReadAttributeInteger('ArmedFrom');
        }
        $this->WriteAttributeInteger('ArmedFrom', $from);
        $this->WriteAttributeInteger('DoorReleaseUntil', 0);
        $this->SetState(self::S_ALARM);
        $reason = $name . ', ' . date('H:i');
        $this->SetVar('Ausloesegrund', $reason);
        $this->SetAlarmOutput(true);
        if ($this->Cfg('AlarmAllLights')) {
            $this->Simulation('AllLightsOn');
        }
        $duration = max(10, $this->Cfg('AlarmDuration'));
        $this->WriteAttributeInteger('AlarmEnd', time() + $duration);
        $this->SetTimerInterval('AlarmDone', $duration * 1000);
        $this->AddLog('ALARM: ' . $reason, 'alarm');
        // Ab v1.9.5 zuerst der Anruf: Mitteilungen können bei gestörtem Internet je Weg einige Sekunden hängen.
        $this->StartCallChain($reason);
        $this->AlarmPictures($name, abs($key), 'ALARM: ' . $reason);
        $this->Notify('alarm', 'ALARM', 'ALARM: ' . $reason);
        $this->Announce('Alarm', ['melder' => $name]);
    }

    /** Setzt "Ausgang Alarm" und, wenn der Schalter "Alarmanruf" an ist, auch "Ausgang Alarmanruf". */
    private function SetAlarmOutput(bool $on): void
    {
        $this->SetVar('Alarm', $on);
        $call = $on && $this->Cfg('AlarmCall');
        if ($this->GetVar('Alarmanruf') !== $call) {
            $this->SetVar('Alarmanruf', $call);
        }
    }

    private function OnAlarmDone(): void
    {
        $this->SetTimerInterval('AlarmDone', 0);
        if ($this->GetVar('Zustand') !== self::S_ALARM) {
            return;
        }
        $this->SetAlarmOutput(false);
        $this->Simulation('RestoreLights');
        $from = $this->ReadAttributeInteger('ArmedFrom');
        $this->SetState($from);
        $this->AddLog('Alarmdauer vorbei, wieder ' . self::STATE_NAMES[$from], 'alarm');
        if ($from === self::S_EXIT) {
            // Sabotage-Alarm während der Ausgangsverzögerung: Scharfschalten jetzt abschließen.
            $this->OnExitDone();
        }
    }

    // ---------------------------------------------------------------- Automatik

    private function OnPresenceChanged(bool $present): void
    {
        if ($present) {
            if ($this->ReadAttributeBoolean('PendingArmActive')) {
                $this->SetPendingArm(0);
                $this->AddLog('Automatisches Scharfschalten abgebrochen: jemand zuhause');
            }
            $this->AutoDisarmOnArrival();
            return;
        }
        $this->TryAutoArm();
    }

    /**
     * Ab v1.9.9: Eine zur Anwesenheit zählende Person ist zurück. Dann wird "Abwesend scharf" ohne Türöffnen
     * entschärft, denn oft ist man schon im Haus, bevor das WLAN das Handy erkennt.
     * Ab v1.9.21 nur noch mit zwei Nachweisen derselben Person im Ankunftsfenster: Handy frisch im WLAN UND
     * Geofence-Meldung "zuhause". Fehlt der Geofence noch, wird bis zum Ende des Fensters nachgesehen. Nicht im Urlaub, nicht nachts, nicht im Gastmodus, nie bei
     * laufendem Alarm (der muss quittiert werden). Gäste ("Nur Türfreigabe") und als vergessen markierte
     * Handys zählen nicht. Nur die eigene Anwesenheit-Instanz (also die eigene Wohnung) zählt.
     */
    private function AutoDisarmOnArrival(): void
    {
        if ($this->DisarmAfterDoorRelease()) {
            return;
        }
        if (!$this->Cfg('AutoDisarmArrival')) {
            return;
        }
        $state = $this->GetVar('Zustand');
        $base = $state === self::S_ENTRY ? $this->ReadAttributeInteger('ArmedFrom') : $state;
        if (!in_array($base, [self::S_AWAY, self::S_VACATION, self::S_ALARM], true)) {
            return; // unscharf, Nacht, Ausgangsverzögerung: nichts zu tun
        }
        [$confirmed, $open, $geoOnly] = $this->ResidentArrivals();
        $who = implode(', ', array_merge($confirmed, array_keys($open), $geoOnly));
        if ($who === '') {
            if ($base === self::S_AWAY && $state !== self::S_ALARM) {
                $this->AddLog('Anwesenheit erkannt, aber keine frische WLAN-Ankunft (z. B. nach Neustart): bleibt scharf', 'disarm');
            }
            return;
        }
        if ($state === self::S_ALARM) {
            $this->AddLog($who . ' angekommen, Alarm läuft: nicht automatisch entschärft (bitte quittieren)', 'disarm');
            $this->Notify('warn', 'Alarm läuft', $who . ' ist angekommen. Der Alarm wird nicht automatisch beendet: bitte ' . $this->AckHint() . '.', $this->AckTarget());
            return;
        }
        if ($base === self::S_VACATION) {
            $this->AddLog($who . ' angekommen, Urlaubsmodus: nicht automatisch entschärft', 'disarm');
            $this->Notify('info', 'Urlaub bleibt scharf', $who . ' ist angekommen. Im Urlaubsmodus wird nicht automatisch entschärft.');
            return;
        }
        if ($this->GetVar('Gastmodus')) {
            $this->AddLog($who . ' angekommen, Gastmodus an: nicht automatisch entschärft', 'disarm');
            return;
        }
        if (count($confirmed) > 0) {
            $this->DisarmOnArrival(implode(', ', $confirmed));
            return;
        }
        if (count($open) > 0) {
            if ($state === self::S_AWAY) {
                $this->AddLog(implode(', ', array_keys($open)) . ' im WLAN, aber keine aktuelle Geofence-Meldung „zuhause“: bleibt scharf. Grund: ' . $this->GeofenceReasons(array_keys($open)) . $this->SharedLoginNote(array_keys($open)), 'disarm');
            }
            // Die Geofence-Meldung kommt oft etwas später als das WLAN: bis zum Ende des Ankunftsfensters nachsehen.
            $this->SetTimerInterval('ArrivalCheck', 5 * 1000);
            return;
        }
        $this->AddLog(implode(', ', $geoOnly) . ' angekommen (nur Geofence): entschärft nicht allein, bleibt scharf', 'disarm');
    }

    /**
     * Ab v2.0.4: Ein Gast hat die Haustür geöffnet (Türfreigabe), kurz danach kommt das Handy eines Bewohners ins
     * WLAN. Ohne Gast liefe jetzt die Eingangsverzögerung und das Handy würde entschärfen (Haustür + Handy).
     * Die Türfreigabe beendet sie aber, darum gilt dieselbe Regel hier, solange die Freigabe läuft.
     * Nur Abwesend: nachts, im Urlaub und bei Alarm bleibt alles wie bisher.
     */
    private function DisarmAfterDoorRelease(): bool
    {
        if ($this->GetVar('Zustand') !== self::S_AWAY || $this->GetVar('Gastmodus')
            || !$this->ReadAttributeBoolean('DoorReleaseUsed') || $this->ReadAttributeInteger('DoorReleaseUntil') <= time()) {
            return false;
        }
        $who = $this->AuthorizedArrival();
        if ($who === '') {
            return false;
        }
        $this->EntryAuthorized(self::S_AWAY, $who, 'WLAN, Haustür kurz vorher geöffnet');
        return true;
    }

    /** Ab v2.0.4: Namen mit dem Grund, warum der Geofence nicht als Nachweis zählt, z. B. "Frau (Erkennung „Nur WLAN“ …)". */
    private function GeofenceReasons(array $names): string
    {
        $out = [];
        foreach ($this->GetPersons() as $p) {
            if (in_array((string) $p['name'], $names, true)) {
                $note = empty($p['sharedLogin']) ? (string) ($p['geofenceNote'] ?? '') : '';
                $out[] = $p['name'] . ($note !== '' ? ' (' . $note . ')' : '');
            }
        }
        return implode(', ', $out);
    }

    /** Hinweis, wenn die Geofence-Meldung nur mit der alten gemeinsamen Anmeldung kam. */
    private function SharedLoginNote(array $names): string
    {
        foreach ($this->GetPersons() as $p) {
            if (!empty($p['sharedLogin']) && in_array((string) $p['name'], $names, true)) {
                return ' (die Geofence-Meldung kam mit der gemeinsamen Anmeldung und zählt nicht, bitte in der App die eigene Adresse eintragen)';
            }
        }
        return '';
    }

    private function DisarmOnArrival(string $who): void
    {
        $this->Disarm('Ankunft: ' . $who);
        $this->Notify('info', 'Alarmanlage unscharf', $who . ' ist zuhause, Anlage unscharf.');
    }

    /** Nach einer WLAN-Ankunft ohne Geofence-Meldung: kommt sie noch innerhalb des Ankunftsfensters? */
    private function OnArrivalCheck(): void
    {
        $state = $this->GetVar('Zustand');
        $base = $state === self::S_ENTRY ? $this->ReadAttributeInteger('ArmedFrom') : $state;
        if ($base !== self::S_AWAY || !$this->Cfg('AutoDisarmArrival') || $this->GetVar('Gastmodus')) {
            $this->SetTimerInterval('ArrivalCheck', 0);
            return;
        }
        [$confirmed, $open] = $this->ResidentArrivals();
        if (count($confirmed) > 0) {
            $this->SetTimerInterval('ArrivalCheck', 0);
            $this->DisarmOnArrival(implode(', ', $confirmed));
        } elseif (count($open) === 0) {
            $this->SetTimerInterval('ArrivalCheck', 0);
            $names = $this->ResidentsHome();
            $this->AddLog('Ankunftsfenster vorbei, keine Geofence-Meldung „zuhause“ zur WLAN-Ankunft: bleibt scharf' . (count($names) > 0 ? '. Grund: ' . $this->GeofenceReasons($names) : ''), 'disarm');
            if (count($names) > 0 && $state === self::S_AWAY) {
                // Ab v2.0.4: Sonst merkt niemand, dass die Anlage trotz Anwesenheit scharf ist, bis ein Fenster Alarm auslöst.
                $this->Notify('warn', 'Noch scharf', 'Zuhause laut WLAN: ' . implode(', ', $names) . '. Die Anlage ist aber noch ' . self::STATE_NAMES[$state] . ', ein Fenster würde Alarm auslösen. Zum Entschärfen ' . $this->AckHint() . '.', $this->AckTarget());
            }
        }
    }

    /**
     * Zählende Personen, die im Ankunftsfenster angekommen sind:
     * [mit WLAN und Geofence bestätigte Namen, Name => WLAN-Ankunft ohne aktuelle Geofence-Meldung, Namen "Nur Geofence"].
     */
    private function ResidentArrivals(): array
    {
        $since = time() - max(1, $this->Cfg('ArrivalWindow')) * 60;
        $confirmed = [];
        $open = [];
        $geoOnly = [];
        foreach ($this->GetPersons() as $p) {
            if (empty($p['counts']) || !empty($p['doorOnly']) || !empty($p['forgotten']) || empty($p['online'])
                || (int) ($p['lastArrival'] ?? 0) < $since) {
                continue;
            }
            if (!empty($p['geoOnly'])) {
                $geoOnly[] = (string) $p['name'];
            } elseif ((int) ($p['geofenceAt'] ?? 0) >= $since) {
                $confirmed[] = (string) $p['name'];
            } else {
                $open[(string) $p['name']] = (int) $p['lastArrival'];
            }
        }
        return [$confirmed, $open, $geoOnly];
    }

    /** Zur Anwesenheit zählende Personen, deren Handy gerade im WLAN ist. */
    private function ResidentsHome(): array
    {
        $names = [];
        foreach ($this->GetPersons() as $p) {
            if (!empty($p['counts']) && empty($p['doorOnly']) && empty($p['forgotten']) && empty($p['geoOnly']) && !empty($p['online'])) {
                $names[] = (string) $p['name'];
            }
        }
        return $names;
    }

    /** Jemand ist gegangen, laut WLAN sind noch andere zuhause: Hinweis für ein vergessenes Handy. */
    private function OnSomeoneLeft(): void
    {
        if (!$this->Cfg('DepartureHint') || $this->GetVar('Zustand') !== self::S_DISARMED || $this->GetVar('Gastmodus')) {
            return;
        }
        $names = [];
        foreach ($this->GetPersons() as $p) {
            if ($p['counts'] && !$p['away'] && !$p['forgotten']) {
                $names[] = $p['name'];
            }
        }
        if (count($names) === 0) {
            return;
        }
        $this->AddLog('Jemand ist gegangen, laut WLAN noch zuhause: ' . implode(', ', $names));
        $this->Notify('info', 'Noch nicht scharf', 'Laut WLAN noch zuhause: ' . implode(', ', $names) . '. Falls ein Handy vergessen wurde: in der App „Trotzdem scharf schalten“ tippen.');
    }

    private function TryAutoArm(): void
    {
        if (!$this->Cfg('AutoArmAway') || $this->GetVar('Gastmodus')) {
            return;
        }
        if (!in_array($this->GetVar('Zustand'), [self::S_DISARMED, self::S_NIGHT], true)) {
            return;
        }
        if ($this->PresenceValue('Verbindung') === false) {
            $this->AddLog('Automatik ausgesetzt: ' . $this->PresenceSourceText());
            return;
        }
        if ($this->Cfg('BlockByOperator') && $this->PresenceValue('BerechtigtImWLAN') === true) {
            $names = [];
            foreach ($this->GetPersons() as $p) {
                if ($p['online'] && !$p['forgotten'] && $p['mayOperate']) {
                    $names[] = $p['name'];
                }
            }
            $text = 'Nicht scharf geschaltet: Handy ' . implode(', ', $names) . ' ist noch im WLAN. In der App „Trotzdem scharf schalten“ tippen, falls es vergessen wurde.';
            $this->AddLog('Automatik blockiert: ' . implode(', ', $names) . ' im WLAN');
            $this->Notify('info', 'Nicht scharf geschaltet', $text);
            return;
        }
        $open = $this->OpenSensors(self::M_AWAY);
        $wait = $this->Cfg('OpenWindowWait');
        if (count($open) > 0 && $wait > 0) {
            $names = implode(', ', array_column($open, 'name'));
            $this->SetPendingArm($wait * 60);
            $this->AddLog('Niemand zuhause, offen: ' . $names . '. Scharf in ' . $wait . ' min');
            $this->Notify('info', 'Fenster offen', $names . ' offen. Scharf in ' . $wait . ' min ohne diese Fenster. Abbrechen: in der App unscharf wählen oder Gastmodus.');
            return;
        }
        $this->Arm(self::M_AWAY, 'Automatik: niemand zuhause', true);
    }

    private function SetPendingArm(int $seconds): void
    {
        $this->SetTimerInterval('PendingArm', $seconds * 1000);
        $this->WriteAttributeBoolean('PendingArmActive', $seconds > 0);
        $this->WriteAttributeInteger('PendingArmEnd', $seconds > 0 ? time() + $seconds : 0);
    }

    private function OnPendingArm(): void
    {
        $this->SetPendingArm(0);
        if ($this->GetVar('Gastmodus') || $this->PresenceValue('Anwesend') === true) {
            return;
        }
        if (in_array($this->GetVar('Zustand'), [self::S_DISARMED, self::S_NIGHT], true)) {
            $this->Arm(self::M_AWAY, 'Automatik: niemand zuhause', true);
        }
    }

    private function OnSchedule(): void
    {
        $this->ReleaseLocks();
        $this->PurgeLog();
        $now = time();
        $in = $this->InNight($now);
        $was = $this->ReadAttributeBoolean('NightActive');
        $auto = $this->Cfg('NightAuto');

        $state = $this->GetVar('Zustand');
        // Alarm oder Eingangsverzögerung aus der Nacht heraus: danach geht es zurück in "Nacht scharf".
        $night = $state === self::S_NIGHT || (in_array($state, [self::S_ENTRY, self::S_ALARM], true) && $this->ReadAttributeInteger('ArmedFrom') === self::S_NIGHT);

        if ($in && !$was) {
            $this->WriteAttributeBoolean('NightActive', true);
            $this->WriteAttributeBoolean('NightWarned', false);
            if ($auto && $state === self::S_DISARMED && $this->PresenceValue('Anwesend') !== false) {
                if ($this->GetVar('Gastmodus') && $this->Cfg('GuestBlocksNight')) {
                    $this->AddLog('Nacht-Zeitplan: Gastmodus an, nicht scharf geschaltet', 'arm');
                } else {
                    $this->Arm(self::M_NIGHT, 'Zeitplan');
                }
            } elseif ($auto && $night) {
                // Schon von Hand Nacht scharf: Der Zeitplan beendet diese Nacht am Morgen.
                $this->WriteAttributeBoolean('NightBySchedule', true);
            }
        } elseif (!$in && $was) {
            $this->WriteAttributeBoolean('NightActive', false);
            if ($auto && $night) {
                $this->WriteAttributeBoolean('NightBySchedule', true);
            }
        }
        // Ab v1.9.5: Nacht vorbei, aber (wieder) Nacht scharf, z. B. weil um das Nachtende ein Alarm lief oder
        // das Nachtende verstellt wurde: jetzt nachholen. Eine tagsüber von Hand geschaltete Nacht bleibt.
        if (!$in && $auto && $this->ReadAttributeBoolean('NightBySchedule') && $this->GetVar('Zustand') === self::S_NIGHT) {
            $this->Disarm('Zeitplan: Nacht vorbei');
        }

        if ($auto && !$in && $this->Cfg('NightPrewarn') && !$this->ReadAttributeBoolean('NightWarned')) {
            $start = $this->NextNightStart($now);
            if ($start > $now && $start - $now <= 300 && $this->PresenceValue('Anwesend') !== false) {
                $this->WriteAttributeBoolean('NightWarned', true);
                $open = $this->OpenSensors(self::M_NIGHT);
                if (count($open) > 0) {
                    $this->Notify('info', 'Nachtmodus in 5 min', 'Nachtmodus in 5 min, offen: ' . implode(', ', array_column($open, 'name')) . '.');
                }
            }
        }
    }

    /** Liegt $now in einer Nacht (Beginn heute oder gestern)? */
    private function InNight(int $now): bool
    {
        foreach ([0, -1] as $offset) {
            [$start, $end] = $this->NightInterval(strtotime('today', $now) + $offset * 86400);
            if ($now >= $start && $now < $end) {
                return true;
            }
        }
        return false;
    }

    private function NextNightStart(int $now): int
    {
        foreach ([0, 1] as $offset) {
            [$start] = $this->NightInterval(strtotime('today', $now) + $offset * 86400);
            if ($start > $now) {
                return $start;
            }
        }
        return 0;
    }

    /**
     * Beginn und Ende der Nacht, die am Abend des Tages $midnight beginnt.
     * Wochenende (optional): die Nächte Fr/Sa und Sa/So. Ein Beginn vor 12:00 (z. B. 00:30)
     * gehört zur Nacht des Vorabends.
     */
    private function NightInterval(int $midnight): array
    {
        $weekday = (int) date('N', $midnight + 43200);
        $weekend = $this->Cfg('WeekendSeparate') && ($weekday === 5 || $weekday === 6);
        $startOfDay = $this->Cfg($weekend ? 'WeekendStart' : 'NightStart');
        $endOfDay = $this->Cfg($weekend ? 'WeekendEnd' : 'NightEnd');
        $start = $this->At($midnight, $startOfDay < 12 * 3600 ? 1 : 0, $startOfDay);
        $end = $this->At($midnight, 0, $endOfDay);
        while ($end <= $start) {
            $end = strtotime('+1 day', $end);
        }
        return [$start, $end];
    }

    private function At(int $midnight, int $dayOffset, int $secondsOfDay): int
    {
        return mktime(intdiv($secondsOfDay, 3600), intdiv($secondsOfDay % 3600, 60), 0, (int) date('n', $midnight), (int) date('j', $midnight) + $dayOffset, (int) date('Y', $midnight));
    }

    // ---------------------------------------------------------------- Mehrere Wohnungen (ab v1.9.6)

    private const MODULE_ALARM = '{C84C57CF-6DD8-43D0-9B4E-DDB2B2D12434}';

    /** Eigenschaft einer anderen Instanz, ohne Fehler, wenn es sie (noch) nicht gibt. */
    private function OtherProperty(int $id, string $name, $default)
    {
        try {
            $value = @IPS_GetProperty($id, $name);
            return $value === false || $value === null ? $default : $value;
        } catch (Throwable $e) {
            return $default;
        }
    }

    /** Alle anderen Alarmzentralen. */
    private function OtherAlarmInstances(): array
    {
        return array_values(array_filter(IPS_GetInstanceListByModuleID(self::MODULE_ALARM), fn ($id) => $id !== $this->InstanceID));
    }

    /**
     * Name der Wohnung: Feld "Name in Mitteilungen", sonst der Instanzname. Heißt die Instanz nur
     * "Alarmzentrale", wird der Name des übergeordneten Objekts genommen (z. B. Kategorie "Erdgeschoss").
     */
    private function LabelName(): string
    {
        $label = trim($this->ReadPropertyString('MessageLabel'));
        if ($label !== '') {
            return $label;
        }
        $name = trim(IPS_GetName($this->InstanceID));
        if ($name === '' || preg_match('/^alarmzentrale\s*\d*$/i', $name)) {
            $parent = IPS_GetParent($this->InstanceID);
            if ($parent > 0 && IPS_ObjectExists($parent)) {
                return trim(IPS_GetName($parent));
            }
        }
        return $name;
    }

    /** Name voranstellen? 0 = automatisch (sobald es mehr als eine Alarmzentrale gibt), 1 = immer, 2 = nie. */
    private function LabelActive(): bool
    {
        switch ($this->ReadPropertyInteger('MessageLabelMode')) {
            case 1:
                return $this->LabelName() !== '';
            case 2:
                return false;
            default:
                return $this->LabelName() !== '' && count($this->OtherAlarmInstances()) > 0;
        }
    }

    /** "Erdgeschoss: Alarmanlage scharf", wenn der Name vorangestellt wird. */
    private function WithLabel(string $text): string
    {
        if (!$this->LabelActive()) {
            return $text;
        }
        $label = $this->LabelName();
        return mb_stripos($text, $label) === 0 ? $text : $label . ': ' . $text;
    }

    /**
     * Ansagetext mit Wohnung. Bei "automatisch" nur, wenn ein Echo dieser Ansagen auch bei einer anderen
     * Alarmzentrale eingetragen ist (gemeinsame Ansage), bei "immer" stets. Steht {wohnung} im Text, nichts zusätzlich.
     */
    private function SpeechLabel(string $text, string $template): string
    {
        if ($text === '' || strpos($template, '{wohnung}') !== false) {
            return $text;
        }
        $mode = $this->ReadPropertyInteger('MessageLabelMode');
        if ($mode === 2 || $this->LabelName() === '') {
            return $text;
        }
        if ($mode === 0 && !$this->SharesEcho()) {
            return $text;
        }
        return $this->LabelName() . ': ' . $text;
    }

    /** Ist einer unserer Ansage-Echos auch bei einer anderen Alarmzentrale eingetragen? */
    private function SharesEcho(): bool
    {
        $mine = $this->EchoDevices('AnnounceDevices');
        if (count($mine) === 0) {
            return false;
        }
        foreach ($this->OtherAlarmInstances() as $id) {
            $list = json_decode((string) $this->OtherProperty($id, 'AnnounceDevices', '[]'), true);
            foreach (is_array($list) ? $list : [] as $row) {
                if (in_array((int) ($row['InstanceID'] ?? 0), $mine, true)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Was diese Alarmzentrale mit einer anderen teilt, obwohl es nur eine bedienen darf (Texte für die Störung). */
    private function SharedWithOthers(): array
    {
        $result = [];
        $mySensors = [];
        foreach (json_decode($this->ReadPropertyString('Sensors'), true) ?: [] as $row) {
            $mySensors[(int) ($row['VariableID'] ?? 0)] = trim((string) ($row['Name'] ?? ''));
        }
        foreach (json_decode($this->ReadPropertyString('Buttons'), true) ?: [] as $row) {
            $mySensors[(int) ($row['VariableID'] ?? 0)] = trim((string) ($row['Name'] ?? ''));
        }
        unset($mySensors[0]);
        $single = [
            'HintLight'          => 'Hinweislicht',
            'PresenceInstance'   => 'Anwesenheit-Instanz',
            'SimulationInstance' => 'Simulation'
        ];
        foreach ($this->OtherAlarmInstances() as $id) {
            $other = IPS_GetName($id) . ' (#' . $id . ')';
            $shared = [];
            foreach (['Sensors', 'Buttons'] as $prop) {
                $list = json_decode((string) $this->OtherProperty($id, $prop, '[]'), true);
                foreach (is_array($list) ? $list : [] as $row) {
                    $vid = (int) ($row['VariableID'] ?? 0);
                    if ($vid > 0 && array_key_exists($vid, $mySensors)) {
                        $shared[] = $mySensors[$vid] !== '' ? $mySensors[$vid] : (IPS_VariableExists($vid) ? IPS_GetName($vid) : '#' . $vid);
                    }
                }
            }
            foreach ($single as $prop => $what) {
                $mine = $this->ReadPropertyInteger($prop);
                if ($mine > 0 && (int) $this->OtherProperty($id, $prop, 0) === $mine) {
                    $shared[] = $what;
                }
            }
            if (count($shared) > 0) {
                $result[] = 'Auch in Alarmzentrale ' . $other . ' eingetragen: ' . implode(', ', array_unique($shared)) . ' (je Wohnung eigene Melder, Hinweislicht und Anwesenheit; in Visus nur Links)';
            }
        }
        return $result;
    }

    // ---------------------------------------------------------------- Störungen

    private function EvaluateFaults(): void
    {
        $faults = [];
        $ccu = $this->ReadPropertyInteger('CCUInstance');
        if ($ccu > 0 && (!IPS_InstanceExists($ccu) || IPS_GetInstance($ccu)['InstanceStatus'] !== 102)) {
            $faults[] = 'RaspberryMatic nicht erreichbar';
        }
        if ($this->PresenceValue('Verbindung') === false) {
            $faults[] = $this->PresenceSourceText();
        }
        // Ab v1.9.6 sind mehrere Alarmzentralen erlaubt (je Wohnung eine). Störung nur, wenn sie sich etwas teilen,
        // das nur eine bedienen darf: dieselben Melder/Taster, Hinweislicht, Anwesenheit oder Simulation.
        foreach ($this->SharedWithOthers() as $text) {
            $faults[] = $text;
        }
        if ($this->Cfg('MonitorInternet') && $this->ReadAttributeInteger('InternetFails') >= 2) {
            $faults[] = 'Internet nicht erreichbar (Telegram, Pushover, Alexa und Alarmanruf betroffen)';
        }
        // Ab v1.9.13: Batterie entprellt. Klassische Homematic-Geräte melden LOWBAT bei schwacher Batterie oft nur kurz
        // (Spannungseinbruch beim Senden, Kälte). Gemeldet wird erst nach BatteryDelay Minuten ununterbrochen true.
        $batterySince = json_decode($this->ReadAttributeString('BatterySince'), true) ?: [];
        $batteryKeep = [];
        $batteryDelay = max(0, $this->Cfg('BatteryDelay')) * 60;
        // Ab v2.0.3: Ist ein Batteriemonitor verknüpft, gilt sein Ergebnis statt der LOWBAT-Variable.
        $batteryModule = $this->Cfg('MonitorBattery') && $this->ReadPropertyInteger('BatteryInstance') > 0;
        if ($batteryModule) {
            $failSince = (int) ($this->BatteryModuleData()['failSince'] ?? 0);
            if ($failSince > 0 && time() - $failSince >= self::BATTERY_FAIL) {
                $faults[] = 'Batteriemonitor liefert keine Daten (Batterien werden nicht aktuell geprüft)';
            }
        }
        foreach ($this->GetSensors() as $s) {
            $moduleState = $batteryModule ? $this->BatteryModuleState($s['vid']) : '';
            if ($moduleState === 'low') {
                $key = 'M' . $this->DeviceSerial($s['vid']);
                $batteryKeep[$key] = (int) ($batterySince[$key] ?? time());
                if (time() - $batteryKeep[$key] >= $batteryDelay) {
                    $faults[] = 'Batterie leer: ' . $s['name'];
                }
            }
            foreach ($this->Maintenance($s['vid']) as $m) {
                $value = GetValue($m['vid']);
                if ($m['kind'] === 'battery') {
                    if (!$this->Cfg('MonitorBattery') || !$value || $moduleState !== '') {
                        continue;
                    }
                    $key = (string) $m['vid'];
                    $since = (int) ($batterySince[$key] ?? 0);
                    if ($since <= 0) {
                        $since = time();
                        if ($batteryDelay > 0) {
                            $this->SendDebug('Batterie', $s['name'] . ': LOWBAT true (#' . $m['vid'] . '), Meldung nach ' . ($batteryDelay / 60) . ' min', 0);
                        }
                    }
                    $batteryKeep[$key] = $since;
                    if (time() - $since >= $batteryDelay) {
                        $faults[] = 'Batterie leer: ' . $s['name'];
                    }
                } elseif ($m['kind'] === 'unreach' && $this->Cfg('MonitorUnreach') && $value) {
                    $faults[] = 'Nicht erreichbar: ' . $s['name'];
                } elseif ($m['kind'] === 'sabotage' && $this->Cfg('MonitorSabotage') && $this->IsSabotageValue($m, $value)) {
                    $faults[] = 'Sabotage: ' . $s['name'];
                }
            }
        }
        $this->WriteAttributeString('BatterySince', json_encode($batteryKeep));
        $faults = array_values(array_unique($faults));
        $old = json_decode($this->ReadAttributeString('Faults'), true) ?: [];
        $new = array_values(array_diff($faults, $old));
        $this->WriteAttributeString('Faults', json_encode($faults));
        $this->SetVar('Stoerung', count($faults) > 0);
        $this->SetVar('StoerungText', implode("\n", $faults));
        $gone = array_values(array_diff($old, $faults));
        if (count($gone) > 0) {
            $this->AddLog('Störung behoben: ' . implode(', ', $gone), 'resolved');
        }
        if (count($new) > 0) {
            $this->AddLog('Störung: ' . implode(', ', $new), 'fault');
            // Ab v1.9.5: Funk- und Internetstörungen höchstens einmal pro Stunde melden (flatternde Verbindung).
            $notified = json_decode($this->ReadAttributeString('FaultNotified'), true) ?: [];
            $send = [];
            foreach ($new as $fault) {
                $flaps = str_starts_with($fault, 'Nicht erreichbar') || str_starts_with($fault, 'Internet');
                // Ab v1.9.13: dieselbe leere Batterie höchstens einmal pro Tag melden.
                $window = str_starts_with($fault, 'Batterie leer') ? 86400 : ($flaps ? 3600 : 0);
                if ($window === 0 || (int) ($notified[$fault] ?? 0) <= time() - $window) {
                    $send[] = $fault;
                    $notified[$fault] = time();
                }
            }
            $notified = array_filter($notified, fn ($t) => $t > time() - 2 * 86400);
            $this->WriteAttributeString('FaultNotified', json_encode($notified));
            if (count($send) > 0) {
                $this->Notify('info', 'Störung Alarmanlage', implode(', ', $send));
            }
        }
    }

    /** Gemerkter Stand des Batteriemonitors; gehört er zu einer anderen Instanz, beginnt er leer. */
    private function BatteryModuleData(): array
    {
        $data = json_decode($this->ReadAttributeString('BatteryModule'), true);
        $id = $this->ReadPropertyInteger('BatteryInstance');
        if (!is_array($data) || (int) ($data['instance'] ?? 0) !== $id) {
            $data = [];
        }
        return $data + ['instance' => $id, 'checked' => 0, 'failSince' => 0, 'error' => '', 'states' => []];
    }

    /**
     * Zustand eines Melders laut Batteriemonitor: low, watch, ok. '' = Gerät dort nicht gelistet, dann gilt die eigene
     * Prüfung. 'unknown' = noch nie Daten bekommen, dann wird vorerst nichts gemeldet.
     */
    private function BatteryModuleState(int $vid): string
    {
        $states = $this->BatteryModuleData()['states'];
        if (count($states) === 0) {
            return 'unknown';
        }
        $serial = $this->DeviceSerial($vid);
        return $serial !== '' ? (string) ($states[$serial] ?? '') : '';
    }

    /** Seriennummer des Homematic-Geräts, zu dem die Variable gehört ('' = kein Homematic-Gerät). */
    private function DeviceSerial(int $vid): string
    {
        $parent = IPS_VariableExists($vid) ? IPS_GetParent($vid) : 0;
        if ($parent <= 0 || !IPS_InstanceExists($parent)) {
            return '';
        }
        try {
            $address = (string) @IPS_GetProperty($parent, 'Address');
        } catch (Throwable $e) {
            return '';
        }
        return explode(':', $address)[0];
    }

    /**
     * Ab v2.0.3: Stand des Batteriemonitors holen (alle 5 Minuten, $force = sofort). Bewusst nicht in EvaluateFaults:
     * Der Abruf kann auf die CCU warten und darf Scharfschalten und Alarm nicht aufhalten. Bei Fehlern bleibt der
     * letzte Stand stehen, eine Störung kommt erst nach 10 Minuten.
     */
    private function RefreshBatteryModule(bool $force): void
    {
        $id = $this->ReadPropertyInteger('BatteryInstance');
        if ($id <= 0 || (!$force && !$this->Cfg('MonitorBattery'))) {
            return;
        }
        $data = $this->BatteryModuleData();
        if (!$force && $data['failSince'] === 0 && time() - (int) $data['checked'] < self::BATTERY_POLL) {
            return;
        }
        $ccu = $this->ReadPropertyInteger('CCUInstance');
        if ($ccu > 0 && IPS_InstanceExists($ccu) && IPS_GetInstance($ccu)['InstanceStatus'] !== 102) {
            // Ohne CCU nimmt der Batteriemonitor die LOWBAT-Variablen, die veraltet sein können: letzten Stand behalten.
            return;
        }
        $states = [];
        $error = '';
        if (!IPS_InstanceExists($id) || IPS_GetInstance($id)['ModuleInfo']['ModuleID'] !== self::BATTERY_MODULE) {
            $error = 'Die gewählte Instanz #' . $id . ' ist kein Batteriemonitor (Bibliothek Meldezentrale).';
        } elseif (!function_exists('MZB_GetBatteries')) {
            $error = 'Die Bibliothek Meldezentrale ist nicht installiert.';
        } else {
            try {
                $rows = json_decode((string) @MZB_GetBatteries($id), true);
                foreach (is_array($rows) ? $rows : [] as $row) {
                    if (is_array($row) && ($row['serial'] ?? '') !== '' && in_array($row['state'] ?? '', ['low', 'watch', 'ok'], true)) {
                        $states[(string) $row['serial']] = $row['state'];
                    }
                }
                if (count($states) === 0) {
                    $error = 'Der Batteriemonitor liefert keine Geräte.';
                }
            } catch (Throwable $e) {
                $error = 'Der Batteriemonitor antwortet mit einem Fehler: ' . $e->getMessage();
            }
        }
        $data['checked'] = time();
        $data['error'] = $error;
        if ($error === '') {
            $data['failSince'] = 0;
            $data['states'] = $states;
        } else {
            $data['failSince'] = $data['failSince'] > 0 ? $data['failSince'] : time();
            $this->SendDebug('Batterie', $error, 0);
        }
        $this->WriteAttributeString('BatteryModule', json_encode($data));
    }

    /**
     * Ab v1.9.5: Internet prüfen (alle 2 Minuten, Watchdog). Ohne Internet gehen weder Telegram noch Pushover,
     * Alexa oder der Alarmanruf über die FRITZ!Box. Störung erst nach zwei Fehlversuchen hintereinander.
     */
    private function CheckInternet(): void
    {
        if (!$this->Cfg('MonitorInternet')) {
            $this->WriteAttributeInteger('InternetFails', 0);
            return;
        }
        if (time() - $this->ReadAttributeInteger('InternetChecked') < 110) {
            return;
        }
        $this->WriteAttributeInteger('InternetChecked', time());
        $host = trim($this->ReadPropertyString('InternetHost'));
        $host = $host !== '' ? $host : 'api.telegram.org';
        [$code] = $this->Curl(preg_match('#^https?://#i', $host) ? $host : 'https://' . $host, [
            CURLOPT_NOBODY         => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT        => 5
        ]);
        $this->WriteAttributeInteger('InternetFails', $code > 0 ? 0 : $this->ReadAttributeInteger('InternetFails') + 1);
    }

    // ---------------------------------------------------------------- Countdown, Hinweislicht

    private function StartCountdown(int $seconds): void
    {
        $this->WriteAttributeInteger('CountdownEnd', time() + $seconds);
        $this->SetVar('Countdown', $seconds);
        $this->SetTimerInterval('Countdown', 1000);
    }

    private function StopCountdown(): void
    {
        $this->SetTimerInterval('Countdown', 0);
        $this->SetVar('Countdown', 0);
    }

    private function OnCountdown(): void
    {
        $left = max(0, $this->ReadAttributeInteger('CountdownEnd') - time());
        $this->SetVar('Countdown', $left);
        if ($left === 0) {
            $this->SetTimerInterval('Countdown', 0);
        }
    }

    /**
     * Hinweislicht während der Eingangsverzögerung. Blinktakt einstellbar (Standard 3 s), 0 = Dauerlicht.
     * Homematic-Funk verträgt kein Schalten im Sekundentakt: die Zentrale arbeitet die Befehle sonst
     * verspätet ab, und das Licht blinkt weiter, obwohl die Anlage schon aus ist.
     */
    private function StartBlink(): void
    {
        if ($this->ReadPropertyInteger('HintLight') <= 0 || !$this->Cfg('HintLightEnabled')) {
            return;
        }
        $this->WriteAttributeBoolean('BlinkActive', true);
        $interval = $this->Cfg('HintBlinkInterval');
        if ($interval <= 0) {
            $this->WriteAttributeBoolean('BlinkOn', true);
            $this->SwitchLight($this->ReadPropertyInteger('HintLight'), true);
            return;
        }
        $this->SetTimerInterval('Blink', max(2, $interval) * 1000);
        $this->OnBlink();
    }

    private function StopBlink(): void
    {
        $this->SetTimerInterval('Blink', 0);
        if ($this->ReadAttributeBoolean('BlinkOn') || $this->ReadAttributeBoolean('BlinkActive')) {
            $this->WriteAttributeBoolean('BlinkOn', false);
            $this->WriteAttributeBoolean('BlinkActive', false);
            $this->SwitchLight($this->ReadPropertyInteger('HintLight'), false);
        }
    }

    private function OnBlink(): void
    {
        if ($this->GetVar('Zustand') !== self::S_ENTRY || !$this->Cfg('HintLightEnabled')) {
            // Blinken gehört nur zur Eingangsverzögerung: in jedem anderen Zustand sofort aus.
            $this->SetTimerInterval('Blink', 0);
            $this->WriteAttributeBoolean('BlinkOn', true);
            $this->StopBlink();
            return;
        }
        $on = !$this->ReadAttributeBoolean('BlinkOn');
        $this->WriteAttributeBoolean('BlinkOn', $on);
        $this->SwitchLight($this->ReadPropertyInteger('HintLight'), $on);
    }

    // ---------------------------------------------------------------- Hilfsfunktionen

    private function SetState(int $state): void
    {
        $this->SetVar('Zustand', $state);
        $this->SendDebug('Zustand', self::STATE_NAMES[$state], 0);
        $this->SyncAlexaLock();
        $this->SyncExternalCamera();
    }

    // ---------------------------------------------------------------- Alexa (v1.9.2)

    /**
     * Sprachbefehl über den Symcon-Alexa-Skill (Gerätetyp "Schloss").
     * Abschließen: scharf (Modus nach Einstellung). Aufschließen: wie Quittieren / Unscharf.
     * Den Sprach-PIN fürs Aufschließen verlangt Alexa selbst, er wird in der Alexa-App eingerichtet.
     */
    private function OnAlexaLock(bool $lock): void
    {
        if ($lock) {
            $mode = $this->Cfg('AlexaArmMode');
            if ($mode !== self::M_AWAY && $mode !== self::M_NIGHT) {
                $mode = $this->InNight(time()) ? self::M_NIGHT : self::M_AWAY;
            }
            $this->AddLog('Alexa: scharf schalten (' . ($mode === self::M_NIGHT ? 'Nacht' : 'Abwesend') . ')', 'arm');
            $this->Arm($mode, 'Alexa');
        } elseif (!$this->Cfg('AlexaDisarm')) {
            $this->AddLog('Alexa: Ausschalten abgelehnt (Ausschalten per Alexa ist abgeschaltet)', 'disarm');
            $this->Notify('info', 'Alexa', 'Ausschalten per Alexa ist abgeschaltet. Bitte in der App oder am Taster entschärfen.');
        } else {
            $this->AddLog('Alexa: ausschalten (mit Sprach-PIN), Zustand: ' . self::STATE_NAMES[$this->GetVar('Zustand')], 'disarm');
            if ($this->GetVar('Zustand') !== self::S_DISARMED) {
                $this->CommandOff('Alexa');
            }
        }
        $this->SyncAlexaLock();
    }

    /** Das Schloss zeigt immer den echten Zustand: abgeschlossen, solange nicht unscharf. */
    private function SyncAlexaLock(): void
    {
        $vid = $this->FindVar('AlexaSchloss');
        if ($vid === 0) {
            return;
        }
        $locked = $this->GetVar('Zustand') !== self::S_DISARMED;
        if (GetValue($vid) !== $locked) {
            $this->SetVar('AlexaSchloss', $locked);
        }
    }

    private function GetSensors(): array
    {
        $list = json_decode($this->ReadPropertyString('Sensors'), true);
        $result = [];
        foreach (is_array($list) ? $list : [] as $row) {
            $vid = (int) ($row['VariableID'] ?? 0);
            if ($vid <= 0 || !IPS_VariableExists($vid)) {
                continue;
            }
            $result[] = [
                'name'    => trim((string) ($row['Name'] ?? '')) !== '' ? trim((string) $row['Name']) : IPS_GetName($vid),
                'vid'     => $vid,
                'door'    => (int) ($row['Type'] ?? 0) === 1,
                'away'    => (bool) ($row['Away'] ?? true),
                'night'   => (bool) ($row['Night'] ?? true),
                'delayed' => (bool) ($row['Delayed'] ?? false),
                'shutter' => (int) ($row['ShutterID'] ?? 0),
                'preset'  => max(0, (int) ($row['Preset'] ?? 0)),
                'camera'  => (int) ($row['Camera'] ?? 0)
            ];
        }
        return $result;
    }

    private function GetButtons(): array
    {
        $list = json_decode($this->ReadPropertyString('Buttons'), true);
        $result = [];
        foreach (is_array($list) ? $list : [] as $row) {
            $vid = (int) ($row['VariableID'] ?? 0);
            if ($vid > 0 && IPS_VariableExists($vid)) {
                $result[] = ['name' => (string) ($row['Name'] ?? ''), 'vid' => $vid, 'action' => (int) ($row['Action'] ?? 0)];
            }
        }
        return $result;
    }

    private function SensorActiveIn(array $s, int $state): bool
    {
        if ($state === self::S_NIGHT) {
            return $s['night'];
        }
        return $s['away'] || $state === self::S_VACATION;
    }

    /** Offene Melder, die im Modus überwacht würden (Nacht: Schlafzimmer mit Rollladen unten zählen nicht). */
    private function OpenSensors(int $mode): array
    {
        $state = [self::M_AWAY => self::S_AWAY, self::M_NIGHT => self::S_NIGHT, self::M_VACATION => self::S_VACATION][$mode] ?? self::S_AWAY;
        $open = [];
        foreach ($this->GetSensors() as $s) {
            if (!$this->SensorActiveIn($s, $state) || !$this->IsOpenValue(GetValue($s['vid']))) {
                continue;
            }
            if ($state === self::S_NIGHT && $this->ShutterClosed($s)) {
                continue;
            }
            $open[] = $s;
        }
        return $open;
    }

    private function UpdateOpenSensors(): void
    {
        $names = [];
        foreach ($this->GetSensors() as $s) {
            if ($this->IsOpenValue(GetValue($s['vid']))) {
                $names[] = $s['name'];
            }
        }
        $this->SetVar('OffeneMelder', count($names) > 0 ? implode(', ', $names) : 'keine');
    }

    private function IsOpenValue($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (float) $value != 0.0;
        }
        return false;
    }

    /** Urlaub laut deiner eigenen Urlaubsvariable (optional). */
    private function ExternalVacation(): bool
    {
        $vid = $this->ReadPropertyInteger('VacationVariable');
        return $vid > 0 && IPS_VariableExists($vid) && (bool) GetValue($vid);
    }

    /** Deine Urlaubsvariable hat sich geändert: Abwesend und Urlaub direkt umschalten, ohne neue Ausgangsverzögerung. */
    private function OnVacationVariable(bool $vacation): void
    {
        $state = $this->GetVar('Zustand');
        if ($vacation && $state === self::S_AWAY) {
            $this->SetVar('Modus', self::M_VACATION);
            $this->SetState(self::S_VACATION);
            $this->Simulation('Start', true);
            $this->AddLog('Urlaub laut Variable: von Abwesend auf Urlaub');
            $this->Announce('Armed', ['modus' => 'Urlaub']);
        } elseif (!$vacation && $state === self::S_VACATION) {
            $this->SetVar('Modus', self::M_AWAY);
            $this->SetState(self::S_AWAY);
            $this->Simulation('Start', false);
            $this->AddLog('Urlaub laut Variable beendet: von Urlaub auf Abwesend');
            $this->Announce('Armed', ['modus' => 'Abwesend']);
        }
    }

    /**
     * Darf die Schlafzimmer-Ausnahme gerade gelten? Ohne Jahreszeit-Variable immer.
     * Erlaubte Werte als Liste, z. B. "Sommer, Frühling" oder "2,3". Verglichen wird mit dem Wert
     * der Variable und, bei Zahlen mit Profil, mit dem Text der Profil-Zuordnung.
     */
    private function SeasonAllowsException(): bool
    {
        $vid = $this->ReadPropertyInteger('SeasonVariable');
        if ($vid <= 0 || !IPS_VariableExists($vid)) {
            return true;
        }
        $allowed = array_filter(array_map(fn ($t) => mb_strtolower(trim($t)), explode(',', $this->ReadPropertyString('SeasonAllowed'))), fn ($t) => $t !== '');
        $value = GetValue($vid);
        $tokens = [mb_strtolower(trim((string) (is_bool($value) ? (int) $value : $value)))];
        $var = IPS_GetVariable($vid);
        $profile = $var['VariableCustomProfile'] !== '' ? $var['VariableCustomProfile'] : $var['VariableProfile'];
        if ($profile !== '' && IPS_VariableProfileExists($profile)) {
            foreach (IPS_GetVariableProfile($profile)['Associations'] ?? [] as $a) {
                if ((float) $a['Value'] == (float) $value) {
                    $tokens[] = mb_strtolower(trim((string) $a['Name']));
                }
            }
        }
        return count(array_intersect($tokens, $allowed)) > 0;
    }

    /** Ab v1.9.16: aktueller Wert der Jahreszeit-Variable und die erlaubten Jahreszeiten, fürs Protokoll. */
    private function SeasonText(): string
    {
        $vid = $this->ReadPropertyInteger('SeasonVariable');
        if ($vid <= 0 || !IPS_VariableExists($vid)) {
            return 'keine Jahreszeit-Variable';
        }
        $value = GetValue($vid);
        $text = (string) (is_bool($value) ? (int) $value : $value);
        $var = IPS_GetVariable($vid);
        $profile = $var['VariableCustomProfile'] !== '' ? $var['VariableCustomProfile'] : $var['VariableProfile'];
        if ($profile !== '' && IPS_VariableProfileExists($profile)) {
            foreach (IPS_GetVariableProfile($profile)['Associations'] ?? [] as $a) {
                if ((float) $a['Value'] == (float) $value && trim((string) $a['Name']) !== '') {
                    $text = trim((string) $a['Name']) . ' (' . $text . ')';
                    break;
                }
            }
        }
        $allowed = trim($this->ReadPropertyString('SeasonAllowed'));
        return IPS_GetName($vid) . ' = ' . $text . ', erlaubt: ' . ($allowed !== '' ? $allowed : 'nichts eingetragen');
    }

    /** Rollladen unten oder in Schlitzstellung: Level kleiner oder gleich Schwellwert. */
    private function ShutterClosed(array $s): bool
    {
        if ($s['shutter'] <= 0 || !IPS_VariableExists($s['shutter']) || !$this->SeasonAllowsException()) {
            return false;
        }
        return $this->ShutterPercent($s['shutter']) <= $this->Cfg('ShutterThreshold');
    }

    /**
     * Ab v1.9.14: War der Rollladen beim Öffnen des Fensters unten? Fährt dein Ereignis den Rollladen beim Öffnen
     * auf Lüftungsposition, kann der Level schon oben stehen, wenn die Alarmzentrale den Kontakt bearbeitet.
     * Daher zählt der Rollladen auch dann als unten, wenn er in den letzten ShutterGrace Sekunden noch unten war.
     * Liefert [unten?, Grund].
     */
    private function ShutterDownAtOpening(array $s): array
    {
        $vid = $s['shutter'];
        if ($vid <= 0 || !IPS_VariableExists($vid)) {
            return [false, 'Rollladen-Variable fehlt'];
        }
        $threshold = $this->Cfg('ShutterThreshold');
        $percent = $this->ShutterPercent($vid);
        if (!$this->SeasonAllowsException()) {
            return [false, 'Ausnahme laut Jahreszeit-Variable gerade nicht erlaubt: ' . $this->SeasonText()];
        }
        if ($percent <= $threshold) {
            return [true, ''];
        }
        $grace = max(0, $this->Cfg('ShutterGrace'));
        $info = json_decode($this->ReadAttributeString('ShutterDown'), true) ?: [];
        $row = $info[(string) $vid] ?? null;
        if ($grace > 0 && is_array($row)) {
            // Fall 1: Die Alarmzentrale hat die Fahrt schon gesehen, der Rollladen war vor kurzem noch unten.
            if ((int) ($row['downAt'] ?? 0) >= time() - $grace) {
                return [true, 'war vor ' . (time() - (int) $row['downAt']) . ' s noch unten, jetzt ' . round($percent) . ' %'];
            }
            // Fall 2: Die Fahrt ist noch nicht bei der Alarmzentrale angekommen, der zuletzt bekannte Level war unten.
            $var = IPS_GetVariable($vid);
            $changedAt = (int) ($var['VariableChanged'] ?? $var['VariableUpdated'] ?? 0);
            if ((float) ($row['level'] ?? 101) <= $threshold && $changedAt >= time() - $grace) {
                return [true, 'war eben noch unten, jetzt ' . round($percent) . ' %'];
            }
        }
        $raw = GetValue($vid);
        return [false, 'Rollladen ' . round($percent) . ' % (Wert ' . (is_float($raw) ? round($raw, 3) : $raw) . ' in ' . IPS_GetName($vid) . '), unten gilt bis ' . $threshold . ' %'];
    }

    /** Ab v1.9.14: letzten Level merken und wann der Rollladen zuletzt unten war. */
    private function RememberShutter(array $s, $old = null): void
    {
        $vid = $s['shutter'];
        if ($vid <= 0 || !IPS_VariableExists($vid)) {
            return;
        }
        $threshold = $this->Cfg('ShutterThreshold');
        $info = json_decode($this->ReadAttributeString('ShutterDown'), true) ?: [];
        $row = $info[(string) $vid] ?? ['level' => 101, 'downAt' => 0];
        $percent = $this->ShutterPercent($vid);
        if ($old !== null && is_numeric($old)) {
            $oldPercent = $this->ShutterScaleIsPercent($vid, $old) ? (float) $old : (float) $old * 100;
            if ($oldPercent <= $threshold && $percent > $threshold) {
                $row['downAt'] = time();
            }
        }
        $row['level'] = $percent;
        $info[(string) $vid] = $row;
        $this->WriteAttributeString('ShutterDown', json_encode($info));
    }

    private function ForgetVent(int $vid): void
    {
        $vent = json_decode($this->ReadAttributeString('VentOpened'), true) ?: [];
        if (isset($vent[(string) $vid])) {
            unset($vent[(string) $vid]);
            $this->WriteAttributeString('VentOpened', json_encode($vent));
        }
    }

    /**
     * Steht der Level in Prozent (0..100) oder als Anteil (0..1, Homematic)? Maßgeblich ist der Bereich des Profils.
     * Ab v1.9.16: Hat die Variable kein Profil oder eines ohne Bereich (Min = Max = 0), zählt ein Wert über 1
     * als Prozent. Vorher wurde z. B. eine Float-Variable "Position" mit 20 als 2000 % gelesen und löste Alarm aus.
     */
    private function ShutterScaleIsPercent(int $vid, $value = null): bool
    {
        $var = IPS_GetVariable($vid);
        $profile = $var['VariableCustomProfile'] !== '' ? $var['VariableCustomProfile'] : $var['VariableProfile'];
        if ($profile !== '' && IPS_VariableProfileExists($profile)) {
            $p = IPS_GetVariableProfile($profile);
            if ((float) $p['MaxValue'] > 1.0) {
                return true;
            }
            if ((float) $p['MaxValue'] > 0.0) {
                return false;
            }
        }
        if ($var['VariableType'] === VARIABLETYPE_INTEGER) {
            return true;
        }
        $value = $value ?? GetValue($vid);
        return is_numeric($value) && (float) $value > 1.0;
    }

    /** Wartungsvariablen aller Melder einmal suchen und im Attribut merken (ab v1.9.5). */
    private function BuildMaintenanceMap(): void
    {
        $map = [];
        foreach ($this->GetSensors() as $s) {
            $map[(string) $s['vid']] = $this->FindMaintenance($s['vid']);
        }
        $this->WriteAttributeString('MaintMap', json_encode($map));
    }

    /** Gemerkte Wartungsvariablen eines Melders; fehlt der Eintrag, wird gesucht. */
    private function Maintenance(int $vid): array
    {
        $map = json_decode($this->ReadAttributeString('MaintMap'), true);
        if (!is_array($map) || !array_key_exists((string) $vid, $map)) {
            return $this->FindMaintenance($vid);
        }
        return array_values(array_filter($map[(string) $vid], fn ($m) => IPS_VariableExists((int) $m['vid'])));
    }

    /** Sucht Sabotage-, Batterie- und Erreichbarkeitsvariablen des Geräts (gleicher Kanal und Kanal 0). */
    private function FindMaintenance(int $vid): array
    {
        $result = [];
        $parent = IPS_GetParent($vid);
        if ($parent <= 0 || !IPS_InstanceExists($parent)) {
            return $result;
        }
        $instances = [$parent];
        try {
            $address = (string) @IPS_GetProperty($parent, 'Address');
        } catch (Throwable $e) {
            $address = '';
        }
        if ($address !== '' && strpos($address, ':') !== false) {
            $base = explode(':', $address)[0];
            $moduleID = IPS_GetInstance($parent)['ModuleInfo']['ModuleID'];
            foreach (IPS_GetInstanceListByModuleID($moduleID) as $id) {
                if ($id === $parent) {
                    continue;
                }
                try {
                    $other = (string) @IPS_GetProperty($id, 'Address');
                } catch (Throwable $e) {
                    $other = '';
                }
                if ($other === $base . ':0') {
                    $instances[] = $id;
                }
            }
        }
        $map = ['SABOTAGE' => 'sabotage', 'ERROR_SABOTAGE' => 'sabotage', 'ERROR' => 'sabotage', 'LOW_BAT' => 'battery', 'LOWBAT' => 'battery', 'UNREACH' => 'unreach'];
        foreach ($instances as $instance) {
            foreach ($map as $ident => $kind) {
                $id = @IPS_GetObjectIDByIdent($ident, $instance);
                if ($id !== false && $id > 0 && IPS_VariableExists($id)) {
                    $result[] = ['vid' => $id, 'kind' => $kind, 'ident' => $ident];
                }
            }
        }
        return $result;
    }

    private function IsSabotageValue(array $m, $value): bool
    {
        if ($m['ident'] === 'ERROR') {
            return (int) $value === 7;
        }
        return (bool) $value;
    }

    /** Berechtigte Person, deren Handy im Ankunftsfenster ins WLAN gekommen ist. "Nur Geofence" reicht dafür nicht. */
    private function AuthorizedArrival(): string
    {
        $since = time() - max(1, $this->Cfg('ArrivalWindow')) * 60;
        foreach ($this->GetPersons() as $p) {
            if ($p['mayOperate'] && !$p['forgotten'] && $p['online'] && empty($p['geoOnly']) && $p['lastArrival'] >= $since) {
                return $p['name'];
            }
        }
        return '';
    }

    /** Ist gerade ein berechtigtes Handy im WLAN? Personen "Nur Geofence" zählen hier nicht. */
    private function OperatorInWlan(): bool
    {
        foreach ($this->GetPersons() as $p) {
            if ($p['mayOperate'] && !$p['forgotten'] && $p['online'] && empty($p['geoOnly'])) {
                return true;
            }
        }
        return false;
    }

    /** Ist laut WLAN jemand zuhause, der zur Anwesenheit zählt? Personen "Nur Geofence" zählen hier nicht. */
    private function ResidentHomeByWlan(): bool
    {
        foreach ($this->GetPersons() as $p) {
            if ($p['counts'] && !$p['away'] && !$p['forgotten'] && empty($p['geoOnly'])) {
                return true;
            }
        }
        return false;
    }

    /** Berechtigte Person im Umfeld, deren WLAN-Ankunft erwartet wird: [Name, Restsekunden] (Restsekunden 0 = keine). */
    private function ExpectedArrival(): array
    {
        $best = ['', 0];
        foreach ($this->GetPersons() as $p) {
            $left = (int) ($p['zoneUntil'] ?? 0) - time();
            if (!empty($p['mayOperate']) && empty($p['forgotten']) && $left > $best[1]) {
                $best = [(string) $p['name'], $left];
            }
        }
        return $best;
    }

    private function GetPersons(): array
    {
        $pid = $this->ReadPropertyInteger('PresenceInstance');
        if ($pid <= 0 || !IPS_InstanceExists($pid) || !function_exists('APRES_GetPersons')) {
            return [];
        }
        $list = json_decode(APRES_GetPersons($pid), true);
        return is_array($list) ? $list : [];
    }

    private function PresenceVar(string $ident): int
    {
        $pid = $this->ReadPropertyInteger('PresenceInstance');
        if ($pid <= 0 || !IPS_InstanceExists($pid)) {
            return 0;
        }
        $vid = @IPS_GetObjectIDByIdent($ident, $pid);
        return ($vid === false) ? 0 : (int) $vid;
    }

    /** Text für die Störung der WLAN-Quelle der Anwesenheit (FRITZ!Box oder UniFi). */
    private function PresenceSourceText(): string
    {
        $vid = $this->PresenceVar('Quelle');
        $text = $vid > 0 ? trim((string) GetValue($vid)) : '';
        return $text !== '' && str_contains($text, 'nicht erreichbar') ? $text : 'FRITZ!Box nicht erreichbar';
    }

    /** Wert einer Variable der Anwesenheit, oder null wenn nicht vorhanden. */
    private function PresenceValue(string $ident): ?bool
    {
        $vid = $this->PresenceVar($ident);
        return $vid > 0 ? (bool) GetValue($vid) : null;
    }

    private function Simulation(string $action, bool $vacation = false): void
    {
        $sid = $this->ReadPropertyInteger('SimulationInstance');
        if ($sid <= 0 || !IPS_InstanceExists($sid)) {
            return;
        }
        try {
            switch ($action) {
                case 'Start':
                    ASIM_Start($sid, $vacation);
                    break;
                case 'Stop':
                    ASIM_Stop($sid);
                    break;
                case 'AllLightsOn':
                    ASIM_AllLightsOn($sid);
                    break;
                case 'RestoreLights':
                    ASIM_RestoreLights($sid);
                    break;
            }
        } catch (Throwable $e) {
            $this->LogMessage('Simulation: ' . $e->getMessage(), KL_WARNING);
        }
    }

    private function SwitchLight(int $vid, bool $on): void
    {
        if ($vid <= 0 || !IPS_VariableExists($vid)) {
            return;
        }
        $type = IPS_GetVariable($vid)['VariableType'];
        $value = $type === VARIABLETYPE_BOOLEAN ? $on : ($type === VARIABLETYPE_FLOAT ? ($on ? 1.0 : 0.0) : ($on ? 100 : 0));
        try {
            RequestAction($vid, $value);
        } catch (Throwable $e) {
            $this->LogMessage('Hinweislicht: ' . $e->getMessage(), KL_WARNING);
        }
    }

    // ---------------------------------------------------------------- Benachrichtigung, Protokoll

    private function Notify(string $level, string $title, string $text, int $pushTarget = 0): void
    {
        if ($level === 'info' && !$this->Cfg('NotifyInfo')) {
            return;
        }
        if ($level === 'alarm' && !$this->Cfg('AlarmNotify')) {
            return;
        }
        $alarm = $level === 'alarm';
        $warn = $level === 'warn';
        $title = $this->WithLabel($title);
        // Alarm und Warnungen (Eingangsverzögerung, Quittiert, Scharf trotz Störung) laufen über "bei Alarm",
        // alles andere über "bei Hinweisen". Je Meldeweg einzeln schaltbar.
        $group = ($alarm || $level === 'warn') ? 'Alarm' : 'Info';
        $sent = [];
        $tried = false;

        if ($this->Cfg('UsePush') && $this->Cfg('Push' . $group)) {
            $tried = true;
            $visu = $this->ReadPropertyInteger('PushInstance');
            $target = $pushTarget > 0 ? $pushTarget : ($this->ReadPropertyInteger('PushTarget') > 0 ? $this->ReadPropertyInteger('PushTarget') : $this->InstanceID);
            if ($visu > 0 && IPS_InstanceExists($visu)) {
                try {
                    if ($this->ReadPropertyInteger('PushType') === 0) {
                        VISU_PostNotificationEx($visu, mb_strimwidth($title, 0, 32, '…'), mb_substr($text, 0, 256), $alarm ? 'Alert' : ($warn ? 'Warning' : 'Information'), $alarm ? 'siren' : ($warn ? 'bell' : ''), $target);
                    } else {
                        WFC_PushNotification($visu, mb_strimwidth($title, 0, 32, '…'), mb_substr($text, 0, 256), $alarm ? 'alarm' : ($warn ? 'bell' : ''), $target);
                    }
                    $sent[] = 'App';
                } catch (Throwable $e) {
                    $this->LogMessage('Push fehlgeschlagen: ' . $e->getMessage(), KL_WARNING);
                    $this->AddLog('Push an die App fehlgeschlagen: ' . $e->getMessage(), 'fault');
                }
            } else {
                $this->AddLog('Push an die App nicht möglich: keine Visualisierung gewählt', 'fault');
            }
        }

        if ($this->TelegramReady() && $this->Cfg('Telegram' . $group)) {
            $tried = true;
            // Ab v1.9.5 nur Hinweise lautlos; Warnungen (z. B. Eingangsverzögerung) mit Ton.
            $error = $this->SendTelegramText($title . "\n" . $text, $level === 'info');
            if ($error === '') {
                $sent[] = 'Telegram';
            } else {
                $this->AddLog('Telegram fehlgeschlagen (' . $error . '): ' . $title, 'fault');
            }
        }

        if ($this->Cfg('UsePushover') && $this->ReadPropertyString('PushoverToken') !== '' && $this->Cfg('Pushover' . $group)) {
            $tried = true;
            $data = [
                'token'    => $this->ReadPropertyString('PushoverToken'),
                'user'     => $this->ReadPropertyString('PushoverUser'),
                'title'    => $title,
                'message'  => $text,
                'priority' => $alarm ? '2' : ($warn ? '1' : '0')
            ];
            if ($alarm) {
                $data['retry'] = '60';
                $data['expire'] = '3600';
                $data['sound'] = 'siren';
            }
            $error = $this->HttpPost('https://api.pushover.net/1/messages.json', $data);
            if ($error === '') {
                $sent[] = 'Pushover';
            } else {
                $this->AddLog('Pushover fehlgeschlagen (' . $error . '): ' . $title, 'fault');
            }
        }
        if ($alarm && !$tried) {
            $this->AddLog('Alarm-Mitteilung „' . $title . '“ ging an keinen Meldeweg (bei Push/Telegram/Pushover ist „bei Alarm“ aus oder nichts eingerichtet)', 'fault');
        }
        if (count($sent) > 0) {
            $this->AddLog('„' . $title . '“ an ' . implode(', ', $sent) . ': ' . mb_strimwidth($text, 0, 140, '…'), 'message');
        }
    }

    // ---------------------------------------------------------------- Alexa-Ansagen

    /**
     * Ansage zu einem Ereignis (Exit, Armed, Disarmed, Entry, Alarm), wenn eingeschaltet.
     * Platzhalter im Text: {modus}, {sekunden}, {melder}, {zeit}. Offene Melder werden angehängt.
     */
    private function Announce(string $event, array $vars, string $openNames = '', bool $scheduled = false): void
    {
        if (!$this->Cfg('AnnounceEnabled') || !$this->Cfg('Announce' . $event)) {
            return;
        }
        if ($scheduled && !$this->Cfg('AnnounceScheduled')) {
            return;
        }
        $text = $this->FillText($this->Cfg('Text' . $event), $vars);
        if ($openNames !== '' && $this->Cfg('AnnounceOpen')) {
            $text = trim($text . ' ' . $this->FillText($this->Cfg('TextOpen'), ['melder' => $openNames]));
        }
        $text = $this->SpeechLabel($text, $this->Cfg('Text' . $event));
        // Ein später wiederholtes „in 60 Sekunden“ wäre falsch.
        $repeat = strpos($this->Cfg('Text' . $event), '{sekunden}') === false;
        $this->Speak($text, $event === 'Alarm' ? $this->Cfg('AnnounceAlarmVolume') : $this->Cfg('AnnounceVolume'), $event, $repeat);
    }

    private function FillText(string $text, array $vars): string
    {
        $vars += ['zeit' => date('H:i'), 'wohnung' => $this->LabelName()];
        foreach ($vars as $key => $value) {
            $text = str_replace('{' . $key . '}', (string) $value, $text);
        }
        return trim($text);
    }

    /**
     * Text auf allen Ansage-Echos sagen.
     *
     * Ab v2.0.11 geht eine Ansage als EINE Anfrage an Amazon, egal auf wie vielen Echos, samt Lautstärke und
     * Zurückstellen. Vorher waren es je Echo bis zu drei, das löste „Too Many Requests (429)“ aus.
     * Bremst Amazon trotzdem, wird die Ansage später wiederholt (Timer EchoRetry).
     *
     * @param bool  $repeat  darf bei 429 später wiederholt werden
     * @param array $only    nur diese Echos (Wiederholung), leer = alle eingetragenen
     * @param int   $attempt bisherige Wiederholungen
     */
    private function Speak(string $text, int $volume, string $event, bool $repeat = true, array $only = [], int $attempt = 0): bool
    {
        if ($text === '') {
            return false;
        }
        $this->SendDebug('Ansage', $text, 0);
        $script = $this->ReadPropertyInteger('AnnounceScript');
        if ($script > 0) {
            $ok = $this->RunUserScript($script, ['ACTION' => 'announce', 'EVENT' => $event, 'TEXT' => $text, 'VOLUME' => $volume, 'SENDER' => 'Alarmzentrale', 'LABEL' => $this->LabelName()]);
            $this->AddLog($ok ? 'Ansage über dein Skript: „' . $text . '“' : 'Ansage-Skript fehlgeschlagen: „' . $text . '“', $ok ? 'message' : 'fault');
            return $ok;
        }
        if ($event !== 'test') {
            // Eine neue Ansage ersetzt eine noch wartende ältere.
            $this->DropEchoRetry();
        }
        $devices = array_values(array_unique($this->EchoDevices('AnnounceDevices')));
        if (count($only) > 0) {
            $devices = array_values(array_intersect($devices, $only));
        }
        if ($this->ReadPropertyInteger('AnnounceSendVolume') < ($event === 'Alarm' ? 1 : 2)) {
            $volume = 0; // keine Lautstärke-Befehle, der Echo spricht so laut, wie er eingestellt ist
        }
        $gong = $this->ReadPropertyInteger('AnnounceType') === 1;
        $restore = $this->Cfg('AnnounceRestore');
        $name = fn (int $id) => IPS_GetName($id);
        $done = [];
        $failed = [];
        $later = [];
        foreach ($this->EchoGroups($devices) as $group) {
            // Ab v1.9.6: Spricht der Echo gerade eine Ansage der anderen Wohnung, kurz warten (nicht bei Alarm).
            $clash = false;
            foreach ($group as $device) {
                $clash = $this->EchoWaitTurn($device, $text, $event === 'Alarm' ? 0 : 10) || $clash;
            }
            $options = [];
            if (!$gong && $volume > 0 && $restore > 0 && !$clash) {
                $options['volume'] = min(100, $volume);
            } else {
                // Gong-Ankündigungen kennen keine Lautstärke, „nie zurückstellen“ und Überschneidungen regelt das Modul selbst.
                foreach ($group as $device) {
                    $this->EchoTempVolume($device, $volume, $restore);
                }
            }
            $ok = $this->EchoCall($gong ? 'AnnouncementEx' : 'TextToSpeechEx', $group[0], $text, $group, $options);
            $this->EchoSpoken($group, $text, $ok, $volume > 0);
            $names = implode(', ', array_map($name, $group));
            if ($ok) {
                $done[] = $names;
            } elseif ($repeat && $this->echoRetry) {
                $later = array_merge($later, $group);
                $error = $this->echoError;
            } else {
                $failed[] = $names . ($this->echoError !== '' ? ': ' . $this->echoError : '');
            }
        }
        if (count($done) > 0) {
            $this->AddLog('Ansage auf ' . implode(', ', $done) . ': „' . $text . '“', 'message');
        }
        if (count($later) > 0) {
            $names = implode(', ', array_map($name, $later));
            $wait = $this->QueueEchoRetry($text, $volume, $event, $later, $attempt);
            if ($wait > 0) {
                $this->AddLog('Ansage auf ' . $names . ' verschoben, neuer Versuch in ' . $wait . ' s: ' . $error, 'message');
            } else {
                $failed[] = $names . ': ' . $error;
            }
        }
        if (count($failed) > 0) {
            $this->AddLog('Ansage fehlgeschlagen auf ' . implode(', ', $failed) . ' (Echo Remote)', 'fault');
        }
        return count($done) > 0;
    }

    /** Ab v2.0.12: Lautstärke-Regler nur zeigen, wenn die Lautstärke mitgeschickt wird; sonst bewirken sie nichts. */
    private function ShowVolumeSettings(): void
    {
        $mode = $this->ReadPropertyInteger('AnnounceSendVolume');
        $visible = $this->ReadPropertyBoolean('UseFolders') || $this->ReadPropertyBoolean('ShowSettings');
        foreach (['CfgAnnounceVolume' => 2, 'CfgAnnounceAlarmVolume' => 1, 'CfgAnnounceRestore' => 1] as $ident => $needed) {
            $vid = $this->FindVar($ident);
            $show = $visible && $mode >= $needed;
            if ($vid > 0 && IPS_GetObject($vid)['ObjectIsHidden'] === $show) {
                IPS_SetHidden($vid, !$show);
            }
        }
    }

    /** Ab v2.0.11: Ansage für später vormerken. Rückgabe: Wartezeit in Sekunden, 0 = kein weiterer Versuch. */
    private function QueueEchoRetry(string $text, int $volume, string $event, array $devices, int $attempt): int
    {
        $waits = $event === 'Alarm' ? [10, 20, 40] : [20, 60];
        // Ein Test oder eine Ansage aus einem Skript verdrängt keine wartende Ansage der Alarmanlage.
        if (!isset($waits[$attempt]) || $this->GetBuffer('EchoRetry') !== '') {
            return 0;
        }
        $this->SetBuffer('EchoRetry', json_encode([
            'text' => $text, 'volume' => $volume, 'event' => $event, 'devices' => $devices,
            'attempt' => $attempt + 1, 'state' => $this->GetVar('Zustand')
        ]));
        $this->SetTimerInterval('EchoRetry', $waits[$attempt] * 1000);
        return $waits[$attempt];
    }

    private function DropEchoRetry(): void
    {
        $this->SetTimerInterval('EchoRetry', 0);
        $this->SetBuffer('EchoRetry', '');
    }

    /** Verschobene Ansage wiederholen, aber nur, wenn sie noch stimmt (Zustand unverändert, Ansagen noch an). */
    private function OnEchoRetry(): void
    {
        $job = json_decode($this->GetBuffer('EchoRetry'), true);
        $this->DropEchoRetry();
        if (!is_array($job)) {
            return;
        }
        $event = (string) $job['event'];
        if ($event !== 'test' && ($job['state'] !== $this->GetVar('Zustand') || !$this->Cfg('AnnounceEnabled') || !$this->Cfg('Announce' . $event))) {
            $this->SendDebug('Ansage', 'Verschobene Ansage verfällt: ' . $job['text'], 0);
            return;
        }
        $this->Speak((string) $job['text'], (int) $job['volume'], $event, true, $job['devices'], (int) $job['attempt']);
    }

    private function IsScheduled(string $source): bool
    {
        return strpos($source, 'Zeitplan') === 0;
    }

    /** Ergebnis: '' = ok, sonst Fehlertext. Enthält $data eine Datei, geht alles als multipart/form-data raus. */
    private function HttpPost(string $url, array $data, int $timeout = 8): string
    {
        [$code] = $this->Curl($url, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => count(array_filter($data, 'is_object')) > 0 ? $data : http_build_query($data),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT        => $timeout
        ]);
        if ($code === 0 || $code >= 400) {
            $this->LogMessage('Benachrichtigung fehlgeschlagen (' . parse_url($url, PHP_URL_HOST) . ', HTTP ' . $code . ')', KL_WARNING);
            return $code === 0 ? 'keine Verbindung' : 'HTTP ' . $code . ($code === 401 || $code === 404 ? ', Token prüfen' : ($code === 400 || $code === 403 ? ', Chat-ID prüfen' : ''));
        }
        return '';
    }

    /**
     * Ereignisprotokoll. Kategorien: alarm, arm (scharf), disarm (unscharf), fault (Störung), camera,
     * presence (Person kommt/geht, von der Anwesenheit-Instanz), sensor (Fenster/Tür auf/zu, solange scharf),
     * message (verschickte Mitteilungen und Alexa-Ansagen), bell (Klingel), simulation (an/aus), resolved (Störung behoben), info.
     * "info" wird nur angezeigt, wenn "Protokoll mit Details" an ist; presence, sensor, message, camera, bell und simulation
     * haben je einen eigenen Schalter. Störungen und "behoben" stehen immer drin.
     */
    private function AddLog(string $text, string $category = 'info'): void
    {
        // Eigene kurze Sperre: Einträge kommen auch von Anwesenheit, Klingel und Simulation (ab v1.9.5 ohne Verlust).
        $this->WithLock('Protokoll', function () use ($text, $category) {
            $log = json_decode($this->ReadAttributeString('Log'), true) ?: [];
            array_unshift($log, [time(), $text, $category]);
            $log = $this->RecentLog(array_slice($log, 0, 200));
            $this->WriteAttributeString('Log', json_encode($log));
            $this->SendDebug('Protokoll', $text, 0);
            if (!in_array($category, ['info', 'presence', 'sensor', 'message', 'bell', 'simulation', 'camera', 'resolved'], true)) {
                $this->SetVar('LetztesEreignis', date('d.m. H:i', time()) . ' ' . $text);
            }
            $this->RenderLog();
        }, 5000);
    }

    private function RenderLog(): void
    {
        $styles = [
            'alarm'  => ['Alarm', '#FF2E7E'],
            'arm'    => ['Scharf', '#1D2BD8'],
            'disarm' => ['Unscharf', '#0B7A55'],
            'fault'  => ['Störung', '#E08A00'],
            'camera' => ['Kamera', '#7A5AF8'],
            'presence' => ['Anwesenheit', '#0E9AA7'],
            'resolved' => ['Behoben', '#0B7A55'],
            'sensor' => ['Melder', '#9A5B00'],
            'message' => ['Mitteilung', '#5B6B8C'],
            'bell'   => ['Klingel', '#C2185B'],
            'simulation' => ['Simulation', '#6D8B00'],
            'shutter' => ['Rollladen', '#3F6E8C'],
            'info'   => ['Info', '#8A8A8A']
        ];
        $details = $this->Cfg('LogDetails');
        $hidden = [];
        $switches = ['presence' => 'LogPresence', 'sensor' => 'LogSensors', 'message' => 'LogMessages', 'camera' => 'LogCamera', 'bell' => 'LogBell', 'simulation' => 'LogSimulation'];
        foreach ($switches as $cat => $cfg) {
            if (!$this->Cfg($cfg)) {
                $hidden[] = $cat;
            }
        }
        $max = max(10, $this->Cfg('LogSize'));
        $font = $this->LogFont();
        $html = '<table style="width:100%;border-collapse:collapse">';
        $shown = 0;
        foreach (json_decode($this->ReadAttributeString('Log'), true) ?: [] as $row) {
            $category = (string) ($row[2] ?? 'info');
            if ((!$details && $category === 'info') || in_array($category, $hidden, true)) {
                continue;
            }
            if ($shown++ >= $max) {
                break;
            }
            [$label, $color] = $styles[$category] ?? $styles['info'];
            $html .= '<tr style="border-left:4px solid ' . $color . '">'
                . '<td style="' . $font . 'white-space:nowrap;padding:3px 8px;opacity:.7">' . date('d.m. H:i', (int) $row[0]) . '</td>'
                . '<td style="' . $font . 'white-space:nowrap;padding:3px 8px 3px 0;color:' . $color . ';font-weight:600">' . $label . '</td>'
                . '<td style="' . $font . 'padding:3px 0">' . htmlspecialchars((string) $row[1]) . '</td></tr>';
        }
        $html .= '</table>';
        $this->SetVar('Protokoll', $html);
    }

    // ---------------------------------------------------------------- Kamera

    /**
     * Meldet ein Ereignis an das Hikvision-Modul, wenn die Kameraanbindung an ist. $sensor = Name des Melders.
     */
    private function Camera(string $kind, string $caption, int $preset, string $sensor): void
    {
        if ($this->CameraIsExternal()) {
            $this->QueueExternal($kind, $sensor, $preset, $this->WithLabel($caption));
            return;
        }
        $this->SendDebug('Kamera', $kind . ' nicht gemeldet: Kameraanbindung ist aus', 0);
    }

    /**
     * Ab v1.9.15: Bilder bei Alarm nur, wenn die Kamera den auslösenden Melder sieht. Spalte "Bilder bei Alarm":
     * 0 = automatisch (Melder mit Kamera-Preset oder Haken "Verzögert", also die Haustür), 1 = immer, 2 = nie.
     */
    private function AlarmPictures(string $name, int $vid, string $caption): void
    {
        foreach ($this->GetSensors() as $s) {
            if ($s['vid'] !== $vid) {
                continue;
            }
            if ($s['camera'] === 1 || ($s['camera'] !== 2 && ($s['preset'] > 0 || $s['delayed']))) {
                $this->Camera('alarm', $caption, $s['preset'], $s['name']);
            } elseif ($this->CameraIsExternal()) {
                $this->AddLog('Keine Kamerabilder: ' . $name . ' ist nicht im Blick der Kamera (Melder, Spalte "Bilder bei Alarm")', 'camera');
            }
            return;
        }
        // Melder nicht mehr in der Liste (z. B. während der Eingangsverzögerung geändert): lieber Bilder als keine.
        $this->Camera('alarm', $caption, 0, $name);
    }

    // ---------------------------------------------------------------- Externe Kamera (Modul "HikvisionPTZ", ab v1.9.17)

    private const HIKVISION_MODULE = '{3EA937A7-E47C-400F-87E1-3785DE78AF28}';

    /** Bis v1.9.22 war die interne Kamera zuständig, und seit deren Ausbau (v2.0.0) ist noch nichts Neues gewählt. */
    private function FormerCameraUnused(): bool
    {
        return $this->ReadPropertyInteger('CameraInstance') > 0 && !$this->CameraIsExternal();
    }

    /** Nach dem Update einmal ins Protokoll, damit fehlende Kamerabilder nicht erst beim Alarm auffallen. */
    private function WarnFormerCamera(): void
    {
        if ($this->ReadAttributeString('CameraHint') === '2.0.0') {
            return;
        }
        $this->WriteAttributeString('CameraHint', '2.0.0');
        if ($this->FormerCameraUnused()) {
            $this->AddLog('Keine Kamerabilder mehr: Das interne Kamera-Modul gibt es ab Version 2.0.0 nicht mehr. Bitte unter Verknüpfungen die Kameraanbindung auf "Hikvision-Modul" stellen und die Kamera auswählen.', 'fault');
        }
    }

    private function CameraIsExternal(): bool
    {
        return $this->Cfg('CameraSource') === 1;
    }

    /** Leer = die Instanz ist nutzbar, sonst der Grund für das Protokoll. */
    private function ExternalBlocker(int $id): string
    {
        if ($id <= 0) {
            return 'keine Hikvision-Instanz ausgewählt (Verknüpfungen, Feld "Externe Kamera")';
        }
        if (!IPS_InstanceExists($id)) {
            return 'die ausgewählte Instanz ' . $id . ' gibt es nicht mehr';
        }
        if (strcasecmp(IPS_GetInstance($id)['ModuleInfo']['ModuleID'], self::HIKVISION_MODULE) !== 0) {
            return 'die ausgewählte Instanz ' . $id . ' ist keine HikvisionPTZ-Instanz';
        }
        if (!function_exists('HIKPTZ_FireTrigger') || !function_exists('HIKPTZ_SetArmed') || !function_exists('HIKPTZ_UpdateSnapshot')) {
            return 'das Hikvision-Modul ist nicht geladen oder zu alt (nötig: Version 3.0)';
        }
        return '';
    }

    /**
     * Aufnahme vormerken. Der Aufruf selbst läuft im eigenen Timer, damit Anruf, Mitteilungen und Ansage
     * nicht auf die Kamera warten.
     */
    private function QueueExternal(string $kind, string $sensor, int $preset, string $caption): void
    {
        // Haustür: 0 = nur bei Alarm, 1 = beim Öffnen im Modus Abwesend/Urlaub, 2 = bei jedem Öffnen.
        // Bei 2 kommt "archive" schon vor "door", deshalb löst "door" die Aufnahme nur bei 1 aus.
        // Ab v1.9.22 meldet "archive" jedes Öffnen auch ohne Video: Ob es dann Bilder im Ordner gibt, steht im Hikvision-Modul.
        $door = $this->Cfg('CameraDoor');
        if ($kind === 'door' && $door === 0) {
            return;
        }
        $job = [
            'kind' => $kind === 'archive' ? 'door' : $kind, 'name' => $sensor, 'preset' => $preset, 'caption' => $caption,
            'record' => $kind === 'alarm' || ($kind === 'archive' && $door === 2) || ($kind === 'door' && $door === 1) || ($kind === 'bell' && $this->Cfg('CameraBell') === 2),
            'fire' => $kind !== 'door' || $door === 1,
            // Telegram bei Alarm und bei der Haustür im Modus Abwesend/Urlaub, nie unscharf.
            // Beim Klingeln immer, wenn eingeschaltet.
            'photo' => $kind === 'bell' ? $this->Cfg('CameraBellTelegram') : $kind !== 'archive'
        ];
        $this->WithLock('ExterneKamera', function () use ($job) {
            $jobs = json_decode($this->ReadAttributeString('ExtJobs'), true) ?: [];
            foreach ($jobs as $i => $other) {
                // Haustür scharf geöffnet: "archive" und "door" kommen direkt nacheinander und werden ein Auftrag.
                if ($job['kind'] === 'door' && ($other['kind'] ?? '') === 'door' && $other['name'] === $job['name'] && !$other['photo']) {
                    $job['record'] = $job['record'] || $other['record'];
                    $job['fire'] = true;
                    unset($jobs[$i]);
                }
            }
            $jobs = array_values($jobs);
            $jobs[] = $job;
            $this->WriteAttributeString('ExtJobs', json_encode($jobs));
            $this->SetTimerInterval('ExtCamera', 100);
        }, 5000);
    }

    private function OnExternalJobs(): void
    {
        $jobs = $this->WithLock('ExterneKamera', function () {
            $this->SetTimerInterval('ExtCamera', 0);
            $jobs = json_decode($this->ReadAttributeString('ExtJobs'), true) ?: [];
            $this->WriteAttributeString('ExtJobs', '[]');
            return $jobs;
        }, 5000);
        $id = $this->ReadPropertyInteger('CameraExternal');
        foreach ($jobs as $job) {
            $name = (string) $job['name'];
            $preset = (int) $job['preset'];
            $kind = (string) ($job['kind'] ?? 'alarm');
            $record = (bool) ($job['record'] ?? true);
            $error = $this->ExternalBlocker($id);
            $usable = $error === '';
            if (!($job['fire'] ?? true)) {
                // Haustür bei "jedem Öffnen": Die Aufnahme läuft schon, es fehlen nur noch die Bilder per Telegram.
                if ($usable) {
                    $this->StartExternalPhotos($job);
                }
                continue;
            }
            if ($usable) {
                try {
                    if (!$this->FireExternal($id, $kind, $name, $preset, $record)) {
                        $error = 'das Hikvision-Modul hat den Auslöser abgelehnt';
                    }
                } catch (Throwable $e) {
                    $error = $e->getMessage();
                }
            }
            if ($kind === 'door' && !$record && !($job['photo'] ?? false)) {
                // Nur Bilder im Ordner: steht im Protokoll des Hikvision-Moduls
                $this->SendDebug('Externe Kamera', $name . ' geöffnet' . ($error !== '' ? ', ' . $error : ''), 0);
            } elseif ($error !== '') {
                $this->AddLog('Externe Kamera: keine Aufnahme für ' . $name . ', ' . $error, 'fault');
            } else {
                $this->AddLog('Externe Kamera ausgelöst: ' . $name . ($preset > 0 ? ' (Preset ' . $preset . ')' : ''), 'camera');
            }
            if ($usable && ($job['photo'] ?? false)) {
                $this->StartExternalPhotos($job);
            }
        }
    }

    /** Auslösen, auch wenn das Hikvision-Modul selbst nicht scharf ist (z. B. Sabotage unscharf oder Klingel). */
    private function FireExternal(int $id, string $kind, string $name, int $preset, bool $record): bool
    {
        if (function_exists('HIKPTZ_FireEvent')) {
            return HIKPTZ_FireEvent($id, $kind, $name, $preset, $record);
        }
        // Hikvision-Modul 3.0: kennt nur Aufnahmen mit Video
        if ($this->ReadAttributeString('ExtVersionHint') !== date('Y-m-d')) {
            $this->WriteAttributeString('ExtVersionHint', date('Y-m-d'));
            $this->AddLog('Externe Kamera: Das Hikvision-Modul ist älter als Version 3.1. Bilder aus dem Video und die Ordner für Haustür und Klingel fehlen, bitte aktualisieren.', 'fault');
        }
        return $record ? HIKPTZ_FireTrigger($id, $name, $preset, false, $name) : true;
    }

    // ---- Bilder der externen Kamera per Telegram (ab v1.9.18)

    /** Neue Bilderserie; eine laufende wird ersetzt, die Kamera ist dann schon zum neuen Melder unterwegs. */
    private function StartExternalPhotos(array $job): void
    {
        $bell = ($job['kind'] ?? '') === 'bell';
        if (!$bell && !$this->Cfg('CameraTelegram')) {
            return;
        }
        if (!$this->TelegramReady()) {
            $this->SendDebug('Externe Kamera', 'keine Bilder per Telegram: Telegram ist aus oder nicht eingerichtet', 0);
            return;
        }
        $count = max(1, $this->Cfg($bell ? 'CameraBellPhotos' : 'CameraPhotos'));
        $priority = ($job['kind'] ?? '') === 'alarm' ? 2 : 1;
        $started = $this->WithLock('ExterneKamera', function () use ($job, $count, $priority) {
            $current = json_decode($this->ReadAttributeString('ExtPhotoJob'), true) ?: [];
            if ((int) ($current['left'] ?? 0) > 0 && (int) ($current['priority'] ?? 1) > $priority) {
                return false;
            }
            $this->WriteAttributeString('ExtPhotoJob', json_encode([
                'caption' => (string) $job['caption'], 'left' => $count, 'total' => $count,
                'preset' => (int) $job['preset'], 'priority' => $priority, 'hash' => '', 'tries' => 0
            ]));
            // Ab v1.9.22 erstes Bild sofort: Steht die Kamera schon richtig, ist die Person noch zu sehen.
            $this->SetTimerInterval('ExtPhoto', 100);
            return true;
        }, 5000);
        if (!$started) {
            $this->AddLog('Keine Telegram-Bilder: ' . $job['caption'] . ' (die Bilder zum Alarm haben Vorrang)', 'camera');
        }
    }

    private function OnExternalPhoto(): void
    {
        $job = $this->WithLock('ExterneKamera', function () {
            $job = json_decode($this->ReadAttributeString('ExtPhotoJob'), true) ?: [];
            if ((int) ($job['left'] ?? 0) <= 0) {
                $this->SetTimerInterval('ExtPhoto', 0);
                return null;
            }
            $job['left']--;
            $this->WriteAttributeString('ExtPhotoJob', json_encode($job));
            // Nach dem ersten Bild kann die Kamera noch schwenken, dann frühestens nach 3 s weiter.
            $interval = max(1, $this->Cfg('CameraPhotoInterval'), $job['left'] === $job['total'] - 1 && (int) ($job['preset'] ?? 0) > 0 ? 3 : 1);
            $this->SetTimerInterval('ExtPhoto', $job['left'] > 0 ? $interval * 1000 : 0);
            return $job;
        }, 5000);
        if ($job === null) {
            return;
        }
        $first = $job['left'] === $job['total'] - 1;
        $caption = $job['caption'] . ($job['total'] > 1 ? ' (' . ($job['total'] - $job['left']) . '/' . $job['total'] . ')' : '');
        [$image, $error] = $this->ExternalSnapshot();
        if ($image === '') {
            if ($first) {
                $this->AddLog('Externe Kamera: kein Bild für Telegram, ' . $error, 'fault');
                $this->SendTelegramText($caption . "\nKamerabild nicht abrufbar.", false);
            }
            return;
        }
        // Ab v1.9.22 kommen die Bilder aus dem laufenden Video. Gibt es noch kein neues, in einer Sekunde wieder nachsehen.
        $hash = md5($image);
        $again = $this->WithLock('ExterneKamera', function () use ($job, $hash) {
            $current = json_decode($this->ReadAttributeString('ExtPhotoJob'), true) ?: [];
            if (($current['caption'] ?? '') !== $job['caption'] || (int) $current['left'] !== $job['left']) {
                return false;
            }
            $same = $hash === ($current['hash'] ?? '') && (int) ($current['tries'] ?? 0) < 5;
            if ($same) {
                $current['left']++;
                $current['tries'] = (int) ($current['tries'] ?? 0) + 1;
                $this->SetTimerInterval('ExtPhoto', 1000);
            } else {
                $current['tries'] = 0;
            }
            $current['hash'] = $hash;
            $this->WriteAttributeString('ExtPhotoJob', json_encode($current));
            return $same;
        }, 5000);
        if ($again) {
            return;
        }
        $error = $this->SendTelegramPhoto($image, $caption);
        if ($first) {
            // Nur einmal je Serie, sonst steht bei 10 Bildern 10-mal dasselbe im Protokoll.
            if ($error === '') {
                $this->AddLog('Kamerabild per Telegram: ' . $job['caption'], 'camera');
            } else {
                $this->AddLog('Telegram-Bild fehlgeschlagen (' . $error . '): ' . $job['caption'], 'fault');
            }
        }
    }

    /** Frischen Schnappschuss vom Hikvision-Modul holen. Ergebnis: [Bild, Fehlertext]. */
    private function ExternalSnapshot(): array
    {
        $id = $this->ReadPropertyInteger('CameraExternal');
        $error = $this->ExternalBlocker($id);
        if ($error !== '') {
            return ['', $error];
        }
        try {
            // Aktualisiert das Medienobjekt. Bei false wird es nicht benutzt, es wäre ein altes Bild.
            $ok = HIKPTZ_UpdateSnapshot($id);
            $media = @IPS_GetObjectIDByIdent('SnapshotMedia', $id);
            if ($media === false) {
                return ['', 'im Hikvision-Modul ist "Schnappschuss-Bild anlegen" aus'];
            }
            if (!$ok) {
                return ['', 'die Kamera hat keinen Schnappschuss geliefert'];
            }
            $image = (string) base64_decode((string) IPS_GetMediaContent($media), true);
        } catch (Throwable $e) {
            return ['', $e->getMessage()];
        }
        return strncmp($image, "\xFF\xD8", 2) === 0 ? [$image, ''] : ['', 'der Schnappschuss ist kein JPEG-Bild'];
    }

    /** Bild an alle Chats. Ergebnis: '' = ok, sonst Fehlertext. */
    private function SendTelegramPhoto(string $image, string $caption): string
    {
        $url = 'https://api.telegram.org/bot' . $this->ReadPropertyString('TelegramToken') . '/sendPhoto';
        $error = '';
        foreach ($this->TelegramChats() as $chat) {
            $e = $this->HttpPost($url, ['chat_id' => $chat, 'caption' => mb_substr($caption, 0, 1000), 'photo' => new \CURLStringFile($image, 'kamera.jpg', 'image/jpeg')], 15);
            $error = $error !== '' ? $error : $e;
        }
        return $error;
    }

    /**
     * Welche Hikvision-Instanz jetzt scharf sein soll: ihre ID, 0 = keine, -1 = extern gewählt, aber nicht nutzbar.
     * Scharf heißt Abwesend, Nacht oder Urlaub, auch während Eingangsverzögerung und Alarm daraus.
     */
    private function ExternalArmTarget(): int
    {
        if (!$this->CameraIsExternal()) {
            return 0;
        }
        $state = $this->GetVar('Zustand');
        if ($state === self::S_ENTRY || $state === self::S_ALARM) {
            $state = $this->ReadAttributeInteger('ArmedFrom');
        }
        if (!in_array($state, [self::S_AWAY, self::S_NIGHT, self::S_VACATION], true)) {
            return 0;
        }
        $id = $this->ReadPropertyInteger('CameraExternal');
        return $this->ExternalBlocker($id) === '' ? $id : -1;
    }

    /** Bei jedem Zustandswechsel: Scharf/Unscharf an das Hikvision-Modul weitergeben, wenn sich etwas ändert. */
    private function SyncExternalCamera(): void
    {
        if ($this->ExternalArmTarget() !== $this->ReadAttributeInteger('ExtArmedID')) {
            $this->SetTimerInterval('ExtArm', 100);
        }
    }

    private function OnExternalArm(): void
    {
        $this->SetTimerInterval('ExtArm', 0);
        // Eigene Sperre: schnelles Scharf und wieder Unscharf muss in dieser Reihenfolge bei der Kamera ankommen.
        $this->WithLock('ExterneKameraScharf', function () {
            $last = $this->ReadAttributeInteger('ExtArmedID');
            $target = $this->ExternalArmTarget();
            if ($target === $last) {
                return;
            }
            $this->WriteAttributeInteger('ExtArmedID', $target);
            if ($last > 0 && $this->ExternalBlocker($last) === '') {
                if ($this->ExternalUsedElsewhere($last)) {
                    $this->AddLog('Externe Kamera bleibt scharf: eine andere Alarmzentrale ist noch scharf', 'camera');
                } else {
                    $this->ExternalSetArmed($last, false);
                }
            }
            if ($target > 0) {
                $this->ExternalSetArmed($target, true);
            } elseif ($target < 0) {
                $this->AddLog('Externe Kamera nicht scharf: ' . $this->ExternalBlocker($this->ReadPropertyInteger('CameraExternal')), 'fault');
            }
        }, 120000);
    }

    private function ExternalSetArmed(int $id, bool $armed): void
    {
        $text = $armed ? 'scharf' : 'unscharf';
        try {
            if (HIKPTZ_SetArmed($id, $armed)) {
                $this->AddLog('Externe Kamera ' . $text, 'camera');
            } else {
                $this->AddLog('Externe Kamera ' . $text . ', aber nicht alle Erkennungen ließen sich schalten (Kamera erreichbar? Details im Meldungen-Log)', 'fault');
            }
        } catch (Throwable $e) {
            $this->AddLog('Externe Kamera konnte nicht ' . $text . ' geschaltet werden: ' . $e->getMessage(), 'fault');
        }
    }

    /** Zwei Wohnungen, eine Kamera: erst unscharf, wenn keine andere Alarmzentrale sie mehr braucht. */
    private function ExternalUsedElsewhere(int $id): bool
    {
        foreach (IPS_GetInstanceListByModuleID('{C84C57CF-6DD8-43D0-9B4E-DDB2B2D12434}') as $other) {
            if ($other === $this->InstanceID || !function_exists('ALARM_GetStatus')) {
                continue;
            }
            try {
                $status = json_decode((string) @ALARM_GetStatus($other), true);
            } catch (Throwable $e) {
                continue;
            }
            if ((int) ($status['camera'] ?? 0) === $id) {
                return true;
            }
        }
        return false;
    }

    private function TelegramReady(): bool
    {
        return $this->Cfg('UseTelegram') && $this->ReadPropertyString('TelegramToken') !== '' && count($this->TelegramChats()) > 0;
    }

    private function TelegramChats(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $this->ReadPropertyString('TelegramChatIDs')))));
    }

    /** Ergebnis: '' = an alle Chats gesendet, sonst der erste Fehler. */
    private function SendTelegramText(string $text, bool $silent): string
    {
        $url = 'https://api.telegram.org/bot' . $this->ReadPropertyString('TelegramToken') . '/sendMessage';
        $error = '';
        foreach ($this->TelegramChats() as $chat) {
            $e = $this->HttpPost($url, ['chat_id' => $chat, 'text' => $text, 'disable_notification' => $silent ? 'true' : 'false']);
            $error = $error !== '' ? $error : $e;
        }
        return $error;
    }

    /** Ein HTTP-Aufruf mit cURL. Ergebnis: [HTTP-Code, Inhalt]. */
    private function Curl(string $url, array $options): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, $options);
        $result = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$code, is_string($result) ? $result : ''];
    }

    private function CreateProfiles(): void
    {
        $this->IntegerProfile('ALARM.Modus', '', [
            [0, 'Unscharf', 'LockOpen', 0x0B7A55],
            [1, 'Abwesend', 'Lock', 0xFF2E7E],
            [2, 'Nacht', 'Moon', 0x1D2BD8],
            [3, 'Urlaub', 'Airplane', 0x9A5B00]
        ]);
        $this->IntegerProfile('ALARM.Zustand', '', [
            [0, 'Unscharf', 'LockOpen', 0x0B7A55],
            [1, 'Ausgangsverzögerung', 'Clock', 0xFFC261],
            [2, 'Abwesend scharf', 'Lock', 0x06222E],
            [3, 'Nacht scharf', 'Moon', 0x1D2BD8],
            [4, 'Urlaub scharf', 'Lock', 0x06222E],
            [5, 'Eingangsverzögerung', 'Clock', 0xFFC261],
            [6, 'ALARM', 'Alert', 0xFF2E7E]
        ]);
        $this->IntegerProfile('ALARM.Quittieren', '', [[1, 'Quittieren / Unscharf', 'Ok', 0x0B7A55]]);
        if (IPS_VariableProfileExists('ALARM.Entschaerfen')) {
            @IPS_DeleteVariableProfile('ALARM.Entschaerfen');
        }
        $this->IntegerProfile('ALARM.TuerFreigabe', '', [[1, 'Haustür freigeben', 'Door', 0x1D2BD8]]);
        $this->IntegerProfile('ALARM.FreigabeModus', '', [
            [0, 'Nach WLAN-Ankunft oder per Knopf', 'Network', -1],
            [1, 'Solange Gast-Handy im WLAN', 'Warning', -1]
        ]);
        $this->IntegerProfile('ALARM.TrotzdemScharf', '', [[1, 'Trotzdem scharf schalten', 'Lock', 0xFF2E7E]]);
        $this->IntegerProfile('ALARM.ProtokollLeeren', '', [[1, 'Protokoll leeren', 'Close', -1]]);
        $this->IntegerProfile('ALARM.TasterModus', '', [
            [0, 'Immer entschärfen', 'LockOpen', -1],
            [1, 'Nur mit Handy im WLAN', 'Network', -1],
            [2, 'Nur nachts Haustür freigeben', 'Moon', -1]
        ]);
        $this->IntegerProfile('ALARM.AlexaModus', '', [
            [0, 'Je nach Nachtzeit', 'Clock', -1],
            [1, 'Abwesend', 'Lock', -1],
            [2, 'Nacht', 'Moon', -1]
        ]);
        $this->IntegerProfile('ALARM.KameraQuelle', '', [
            [0, 'Aus', 'Cross', -1],
            [1, 'Hikvision-Modul', 'Camera', -1]
        ]);
        $this->IntegerProfile('ALARM.KameraTuer', '', [
            [0, 'Nur bei Alarm', 'Alert', -1],
            [1, 'Beim Öffnen (Abwesend/Urlaub)', 'Lock', -1],
            [2, 'Bei jedem Öffnen', 'Door', -1]
        ]);
        $this->IntegerProfile('ALARM.KameraKlingel', '', [
            [0, 'Nichts', 'Cross', -1],
            [1, 'Nur Bilder', 'Camera', -1],
            [2, 'Video und Bilder', 'Video', -1]
        ]);
        foreach (['ALARM.Minuten' => ' min', 'ALARM.Prozent' => ' %', 'ALARM.Anzahl' => ''] as $name => $suffix) {
            if (!IPS_VariableProfileExists($name)) {
                IPS_CreateVariableProfile($name, VARIABLETYPE_INTEGER);
                IPS_SetVariableProfileText($name, '', $suffix);
                IPS_SetVariableProfileValues($name, 0, $name === 'ALARM.Prozent' ? 100 : 0, 1);
            }
        }
        if (!IPS_VariableProfileExists('ALARM.Sekunden')) {
            IPS_CreateVariableProfile('ALARM.Sekunden', VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileText('ALARM.Sekunden', '', ' s');
            IPS_SetVariableProfileIcon('ALARM.Sekunden', 'Clock');
        }
    }

    private function IntegerProfile(string $name, string $icon, array $associations): void
    {
        if (!IPS_VariableProfileExists($name)) {
            IPS_CreateVariableProfile($name, VARIABLETYPE_INTEGER);
        }
        if ($icon !== '') {
            IPS_SetVariableProfileIcon($name, $icon);
        }
        foreach ($associations as $a) {
            IPS_SetVariableProfileAssociation($name, $a[0], $a[1], $a[2], $a[3]);
        }
    }

    // ---------------------------------------------------------------- Ordner (v1.7)

    protected function FolderDefinitions(): array
    {
        return [
            'Status'           => ['Status', '', 200, 'dummy'],
            'Ausgaenge'        => ['Ausgänge', '', 210, 'dummy'],
            'Protokoll'        => ['Protokoll', '', 220, 'dummy'],
            'Einstellungen'    => ['Einstellungen', '', 230, 'dummy'],
            'Scharfschalten'   => ['Scharfschalten', 'Einstellungen', 10, 'dummy'],
            'Nacht'            => ['Nacht', 'Einstellungen', 20, 'dummy'],
            'Ueberwachung'     => ['Überwachung & Licht', 'Einstellungen', 30, 'dummy'],
            'Benachrichtigung' => ['Benachrichtigung', 'Einstellungen', 40, 'dummy'],
            'Alarmanruf'       => ['Alarmanruf', 'Einstellungen', 50, 'dummy'],
            'Ansagen'          => ['Alexa-Ansagen', 'Einstellungen', 60, 'dummy'],
            'Ansagetexte'      => ['Ansagetexte', 'Einstellungen', 70, 'dummy'],
            'Alexa'            => ['Alexa-Sprachsteuerung', 'Einstellungen', 80, 'dummy'],
            'Rolllaeden'       => ['Rollläden bei Abwesend', 'Einstellungen', 25, 'dummy']
        ];
    }

    /** Modus, Gastmodus, Trotzdem scharf und Quittieren bleiben direkt an der Alarmzentrale. */
    protected function FolderAssignments(): array
    {
        return [
            'Zustand' => 'Status',
            'Countdown' => 'Status',
            'Ausloesegrund' => 'Status',
            'OffeneMelder' => 'Status',
            'GesperrteMelder' => 'Status',
            'Stoerung' => 'Status',
            'StoerungText' => 'Status',
            'LetztesEreignis' => 'Status',
            'Alarm' => 'Ausgaenge',
            'Alarmanruf' => 'Ausgaenge',
            'Abwesend' => 'Ausgaenge',
            'Protokoll' => 'Protokoll',
            'ProtokollLeeren' => 'Protokoll',
            'CfgLogSize' => 'Protokoll',
            'CfgLogDays' => 'Protokoll',
            'CfgLogDetails' => 'Protokoll',
            'CfgLogPresence' => 'Protokoll',
            'CfgLogSensors' => 'Protokoll',
            'CfgLogMessages' => 'Protokoll',
            'CfgLogCamera' => 'Protokoll',
            'CfgLogBell' => 'Protokoll',
            'CfgLogSimulation' => 'Protokoll',
            'CfgAutoArmAway' => 'Scharfschalten',
            'CfgBlockByOperator' => 'Scharfschalten',
            'CfgDepartureHint' => 'Scharfschalten',
            'CfgAutoDisarmArrival' => 'Scharfschalten',
            'CfgSuppressIfPresent' => 'Scharfschalten',
            'CfgExitDelay' => 'Scharfschalten',
            'CfgEntryDelay' => 'Scharfschalten',
            'CfgArrivalWindow' => 'Scharfschalten',
            'CfgOpenWindowWait' => 'Scharfschalten',
            'CfgAlarmDuration' => 'Scharfschalten',
            'CfgMaxFalseTriggers' => 'Scharfschalten',
            'CfgLockMinutes' => 'Scharfschalten',
            'CfgButtonDisarmMode' => 'Scharfschalten',
            'CfgDoorRelease' => 'Scharfschalten',
            'CfgDoorReleaseMode' => 'Scharfschalten',
            'CfgDoorReleaseMinutes' => 'Scharfschalten',
            'CfgDoorReleaseVacation' => 'Scharfschalten',
            'CfgNightAuto' => 'Nacht',
            'CfgNightStart' => 'Nacht',
            'CfgNightEnd' => 'Nacht',
            'CfgWeekendSeparate' => 'Nacht',
            'CfgWeekendStart' => 'Nacht',
            'CfgWeekendEnd' => 'Nacht',
            'CfgNightPrewarn' => 'Nacht',
            'CfgShutterThreshold' => 'Nacht',
            'CfgShutterGrace' => 'Nacht',
            'CfgGuestBlocksNight' => 'Nacht',
            'CfgMonitorSabotage' => 'Ueberwachung',
            'CfgMonitorBattery' => 'Ueberwachung',
            'CfgBatteryDelay' => 'Ueberwachung',
            'CfgMonitorUnreach' => 'Ueberwachung',
            'CfgWarnOnArm' => 'Ueberwachung',
            'CfgSabotageAlwaysAlarm' => 'Ueberwachung',
            'CfgMonitorInternet' => 'Ueberwachung',
            'CfgHintLightEnabled' => 'Ueberwachung',
            'CfgHintBlinkInterval' => 'Ueberwachung',
            'CfgCameraSource' => 'Ueberwachung',
            'CfgCameraDoor' => 'Ueberwachung',
            'CfgCameraTelegram' => 'Ueberwachung',
            'CfgCameraPhotos' => 'Ueberwachung',
            'CfgCameraPhotoInterval' => 'Ueberwachung',
            'CfgCameraBell' => 'Ueberwachung',
            'CfgCameraBellTelegram' => 'Ueberwachung',
            'CfgCameraBellPhotos' => 'Ueberwachung',
            'CfgAlarmAllLights' => 'Ueberwachung',
            'CfgAlarmNotify' => 'Benachrichtigung',
            'CfgNotifyInfo' => 'Benachrichtigung',
            'CfgEntryPush' => 'Benachrichtigung',
            'CfgUsePush' => 'Benachrichtigung',
            'CfgUseTelegram' => 'Benachrichtigung',
            'CfgUsePushover' => 'Benachrichtigung',
            'CfgPushAlarm' => 'Benachrichtigung',
            'CfgPushInfo' => 'Benachrichtigung',
            'CfgTelegramAlarm' => 'Benachrichtigung',
            'CfgTelegramInfo' => 'Benachrichtigung',
            'CfgPushoverAlarm' => 'Benachrichtigung',
            'CfgPushoverInfo' => 'Benachrichtigung',
            'CfgAlarmCall' => 'Alarmanruf',
            'CfgCallText' => 'Alarmanruf',
            'CfgCallAckKey' => 'Alarmanruf',
            'CfgCallRounds' => 'Alarmanruf',
            'CfgCallRingSeconds' => 'Alarmanruf',
            'CfgCallRepeat' => 'Alarmanruf',
            'CfgAnnounceEnabled' => 'Ansagen',
            'CfgAnnounceVolume' => 'Ansagen',
            'CfgAnnounceAlarmVolume' => 'Ansagen',
            'CfgAnnounceRestore' => 'Ansagen',
            'CfgAnnounceScheduled' => 'Ansagen',
            'CfgAnnounceExit' => 'Ansagen',
            'CfgAnnounceArmed' => 'Ansagen',
            'CfgAnnounceDisarmed' => 'Ansagen',
            'CfgAnnounceOpen' => 'Ansagen',
            'CfgAnnounceEntry' => 'Ansagen',
            'CfgAnnounceAlarm' => 'Ansagen',
            'CfgTextExit' => 'Ansagetexte',
            'CfgTextArmed' => 'Ansagetexte',
            'CfgTextDisarmed' => 'Ansagetexte',
            'CfgTextOpen' => 'Ansagetexte',
            'CfgTextEntry' => 'Ansagetexte',
            'CfgTextAlarm' => 'Ansagetexte',
            'CfgAlexaArmMode' => 'Alexa',
            'CfgAlexaDisarm' => 'Alexa',
            'CfgShutterOpenArrival' => 'Rolllaeden',
            'CfgShutterCloseAway' => 'Rolllaeden',
            'CfgShutterOpenLevel' => 'Rolllaeden',
            'CfgShutterCloseLevel' => 'Rolllaeden'
        ];
    }

    /** Namen bis v1.6 ("Einstellung: …"); nur unveränderte Namen werden gekürzt. */
    protected function FolderRenames(): array
    {
        return [
            'CfgAlarmCall' => [['Einstellung: Alarmanruf'], 'Alarmanruf'],
            'CfgAlarmNotify' => [['Einstellung: Benachrichtigung bei Alarm'], 'Bei Alarm benachrichtigen'],
            'CfgCallText' => [['Alarmanruf: Ansagetext'], 'Ansagetext'],
            'CfgCallAckKey' => [['Alarmanruf: Bestätigungstaste'], 'Bestätigungstaste'],
            'CfgCallRounds' => [['Alarmanruf: Durchgänge'], 'Durchgänge'],
            'CfgCallRingSeconds' => [['Alarmanruf: Klingeln je Nummer'], 'Klingeln je Nummer'],
            'CfgCallRepeat' => [['Alarmanruf: Ansage wiederholen'], 'Ansage wiederholen'],
            'CfgAutoArmAway' => [['Einstellung: Abwesend automatisch scharf'], 'Abwesend automatisch scharf'],
            'CfgBlockByOperator' => [['Einstellung: Handy mit Bedienrecht blockiert Automatik'], 'Handy mit Bedienrecht blockiert Automatik'],
            'CfgDepartureHint' => [['Einstellung: Hinweis vergessenes Handy'], 'Hinweis vergessenes Handy'],
            'CfgSuppressIfPresent' => [['Einstellung: kein Haustür-Alarm, wenn jemand zuhause'], 'Kein Haustür-Alarm, wenn jemand zuhause'],
            'CfgNightAuto' => [['Einstellung: Nacht nach Uhrzeit'], 'Nacht nach Uhrzeit'],
            'CfgNightStart' => [['Einstellung: Nacht ab'], 'Nacht ab'],
            'CfgNightEnd' => [['Einstellung: Nacht bis'], 'Nacht bis'],
            'CfgWeekendSeparate' => [['Einstellung: eigene Wochenendzeiten'], 'Eigene Wochenendzeiten'],
            'CfgWeekendStart' => [['Einstellung: Wochenende Nacht ab'], 'Wochenende Nacht ab'],
            'CfgWeekendEnd' => [['Einstellung: Wochenende Nacht bis'], 'Wochenende Nacht bis'],
            'CfgNightPrewarn' => [['Einstellung: Hinweis 5 min vor Nacht'], 'Hinweis 5 min vor Nacht'],
            'CfgExitDelay' => [['Einstellung: Ausgangsverzögerung'], 'Ausgangsverzögerung'],
            'CfgEntryDelay' => [['Einstellung: Eingangsverzögerung'], 'Eingangsverzögerung'],
            'CfgArrivalWindow' => [['Einstellung: Ankunftsfenster WLAN'], 'Ankunftsfenster WLAN'],
            'CfgAlarmDuration' => [['Einstellung: Alarmdauer'], 'Alarmdauer'],
            'CfgOpenWindowWait' => [['Einstellung: Fenster offen, scharf nach'], 'Fenster offen, scharf nach'],
            'CfgShutterThreshold' => [['Einstellung: Rollladen unten bis'], 'Rollladen unten bis'],
            'CfgMaxFalseTriggers' => [['Einstellung: Sperre nach Auslösungen'], 'Sperre nach Auslösungen'],
            'CfgHintLightEnabled' => [['Einstellung: Hinweislicht'], 'Hinweislicht'],
            'CfgAlarmAllLights' => [['Einstellung: bei Alarm alle Lichter an'], 'Bei Alarm alle Lichter an'],
            'CfgMonitorSabotage' => [['Einstellung: Sabotage überwachen'], 'Sabotage überwachen'],
            'CfgMonitorBattery' => [['Einstellung: Batterie überwachen'], 'Batterie überwachen'],
            'CfgBatteryDelay' => [['Einstellung: Batterie leer melden nach'], 'Batterie leer melden nach'],
            'CfgMonitorUnreach' => [['Einstellung: Funkverbindung überwachen'], 'Funkverbindung überwachen'],
            'CfgWarnOnArm' => [['Einstellung: Warnung bei Störung beim Scharfschalten'], 'Warnung bei Störung beim Scharfschalten'],
            'CfgSabotageAlwaysAlarm' => [['Einstellung: Sabotage löst auch unscharf Alarm aus'], 'Sabotage löst auch unscharf Alarm aus'],
            'CfgLogSize' => [['Einstellung: Protokoll Einträge'], 'Einträge'],
            'CfgLogDetails' => [['Einstellung: Protokoll mit Details'], 'Mit Details'],
            'CfgNotifyInfo' => [['Einstellung: Hinweise senden'], 'Hinweise senden'],
            'CfgUsePush' => [['Einstellung: Push an die App'], 'Push an die App'],
            'CfgUseTelegram' => [['Einstellung: Telegram'], 'Telegram'],
            'CfgUsePushover' => [['Einstellung: Pushover'], 'Pushover'],
            'CfgAnnounceEnabled' => [['Einstellung: Alexa-Ansagen'], 'Alexa-Ansagen'],
            'CfgAnnounceVolume' => [['Einstellung: Ansage Lautstärke'], 'Lautstärke'],
            'CfgAnnounceAlarmVolume' => [['Einstellung: Ansage Lautstärke bei Alarm'], 'Lautstärke bei Alarm'],
            'CfgAnnounceRestore' => [['Einstellung: Lautstärke zurück nach'], 'Lautstärke zurück nach'],
            'CfgAnnounceScheduled' => [['Einstellung: Ansage auch bei Nacht-Zeitplan'], 'Auch bei Nacht-Zeitplan'],
            'CfgAnnounceExit' => [['Einstellung: Ansage Ausgangsverzögerung'], 'Ausgangsverzögerung'],
            'CfgAnnounceArmed' => [['Einstellung: Ansage scharf / Moduswechsel'], 'Scharf / Moduswechsel'],
            'CfgAnnounceDisarmed' => [['Einstellung: Ansage unscharf'], 'Unscharf'],
            'CfgAnnounceOpen' => [['Einstellung: Ansage offene Fenster'], 'Offene Fenster'],
            'CfgAnnounceEntry' => [['Einstellung: Ansage Bitte entschärfen'], 'Bitte entschärfen'],
            'CfgAnnounceAlarm' => [['Einstellung: Ansage Alarm'], 'Alarm'],
            'CfgTextExit' => [['Text: Ausgangsverzögerung'], 'Ausgangsverzögerung'],
            'CfgTextArmed' => [['Text: scharf / Moduswechsel'], 'Scharf / Moduswechsel'],
            'CfgTextDisarmed' => [['Text: unscharf'], 'Unscharf'],
            'CfgTextOpen' => [['Text: offene Fenster'], 'Offene Fenster'],
            'CfgTextEntry' => [['Text: Bitte entschärfen'], 'Bitte entschärfen'],
            'CfgTextAlarm' => [['Text: Alarm'], 'Alarm']
        ];
    }

    protected function FolderSettingsKey(): string
    {
        return 'Einstellungen';
    }

    protected function FolderHasAction(string $ident): bool
    {
        return strpos($ident, 'Cfg') === 0 || $ident === 'ProtokollLeeren';
    }

    /** Ab v1.9.21: Wen die Anlage anruft, legt nur noch das Formular fest. */
    protected function ConsoleSettings(): array
    {
        return ['CallNumbers' => 'Alarmanruf', 'CallPrefix' => 'Alarmanruf'];
    }

    protected function SettingDefinitions(): array
    {
        return [
            'AlarmCall'         => ['bool', 'Alarmanruf', '~Switch'],
            'AlarmNotify'       => ['bool', 'Bei Alarm benachrichtigen', '~Switch'],
            'CallText'          => ['string', 'Ansagetext', ''],
            'CallAckKey'        => ['string', 'Bestätigungstaste', ''],
            'CallRounds'        => ['int', 'Durchgänge', $this->SettingSlider(1, 10, 1, ''), ['noMax' => true]],
            'CallRingSeconds'   => ['int', 'Klingeln je Nummer', $this->SettingSlider(10, 120, 5, ' s', 'clock')],
            'CallRepeat'        => ['int', 'Ansage wiederholen', $this->SettingSlider(1, 10, 1, ''), ['noMax' => true]],
            'AutoArmAway'       => ['bool', 'Abwesend automatisch scharf', '~Switch'],
            'BlockByOperator'   => ['bool', 'Handy mit Bedienrecht blockiert Automatik', '~Switch'],
            'DepartureHint'     => ['bool', 'Hinweis vergessenes Handy', '~Switch'],
            'AutoDisarmArrival' => ['bool', 'Bei Ankunft automatisch entschärfen', '~Switch'],
            'SuppressIfPresent' => ['bool', 'Kein Haustür-Alarm, wenn jemand zuhause', '~Switch'],
            'NightAuto'         => ['bool', 'Nacht nach Uhrzeit', '~Switch'],
            'NightStart'        => ['time', 'Nacht ab', $this->SettingTime()],
            'NightEnd'          => ['time', 'Nacht bis', $this->SettingTime()],
            'WeekendSeparate'   => ['bool', 'Eigene Wochenendzeiten', '~Switch'],
            'WeekendStart'      => ['time', 'Wochenende Nacht ab', $this->SettingTime()],
            'WeekendEnd'        => ['time', 'Wochenende Nacht bis', $this->SettingTime()],
            'NightPrewarn'      => ['bool', 'Hinweis 5 min vor Nacht', '~Switch'],
            'ExitDelay'         => ['int', 'Ausgangsverzögerung', $this->SettingSlider(0, 600, 5, ' s', 'clock')],
            'EntryDelay'        => ['int', 'Eingangsverzögerung', $this->SettingSlider(5, 600, 5, ' s', 'clock')],
            'ArrivalWindow'     => ['int', 'Ankunftsfenster WLAN', $this->SettingSlider(1, 60, 1, ' min', 'clock')],
            'AlarmDuration'     => ['int', 'Alarmdauer', $this->SettingSlider(10, 1800, 10, ' s', 'clock')],
            'OpenWindowWait'    => ['int', 'Fenster offen, scharf nach', $this->SettingSlider(0, 60, 1, ' min', 'clock')],
            'ShutterThreshold'  => ['int', 'Rollladen unten bis', $this->SettingSlider(0, 100, 1, ' %')],
            'ShutterGrace'      => ['int', 'Lüften: Rollladen zählt nach Hochfahren noch als unten', $this->SettingSlider(0, 300, 5, ' s', 'clock')],
            'ShutterOpenArrival' => ['bool', 'Nach Ankunft hochfahren (wenn Tag und Wochenplan oben)', '~Switch'],
            'ShutterCloseAway'  => ['bool', 'Bei Abwesend schließen', '~Switch'],
            'ShutterOpenLevel'  => ['int', 'Hochfahren auf', $this->SettingSlider(0, 100, 5, ' %')],
            'ShutterCloseLevel' => ['int', 'Schließen auf', $this->SettingSlider(0, 100, 5, ' %')],
            'MaxFalseTriggers'  => ['int', 'Sperre nach Auslösungen', $this->SettingSlider(0, 10, 1, '')],
            'LockMinutes'       => ['int', 'Sperre aufheben nach (0 = beim Entschärfen)', $this->SettingSlider(0, 240, 5, ' min', 'clock')],
            'HintLightEnabled'  => ['bool', 'Hinweislicht', '~Switch'],
            'HintBlinkInterval' => ['int', 'Hinweislicht Blinktakt (0 = Dauerlicht)', $this->SettingSlider(0, 10, 1, ' s', 'Bulb')],
            'AlarmAllLights'    => ['bool', 'Bei Alarm alle Lichter an', '~Switch'],
            'MonitorSabotage'   => ['bool', 'Sabotage überwachen', '~Switch'],
            'MonitorBattery'    => ['bool', 'Batterie überwachen', '~Switch'],
            'BatteryDelay'      => ['int', 'Batterie leer melden nach (0 = sofort)', $this->SettingSlider(0, 1440, 15, ' min', 'Battery')],
            'MonitorUnreach'    => ['bool', 'Funkverbindung überwachen', '~Switch'],
            'CameraSource'      => ['int', 'Kameraanbindung', 'ALARM.KameraQuelle'],
            'CameraDoor'        => ['int', 'Externe Kamera: Haustür aufnehmen', 'ALARM.KameraTuer'],
            'CameraTelegram'    => ['bool', 'Externe Kamera: Bilder per Telegram', '~Switch'],
            'CameraPhotos'      => ['int', 'Externe Kamera: Telegram-Bilder pro Ereignis', $this->SettingSlider(1, 100, 1, ' Bilder'), ['noMax' => true]],
            'CameraPhotoInterval' => ['int', 'Externe Kamera: Abstand der Telegram-Bilder', $this->SettingSlider(1, 30, 1, ' s', 'clock')],
            'CameraBell'        => ['int', 'Externe Kamera: beim Klingeln', 'ALARM.KameraKlingel'],
            'CameraBellTelegram' => ['bool', 'Externe Kamera: Klingel-Bilder per Telegram', '~Switch'],
            'CameraBellPhotos'  => ['int', 'Externe Kamera: Telegram-Bilder pro Klingeln', $this->SettingSlider(1, 100, 1, ' Bilder'), ['noMax' => true]],
            'WarnOnArm'         => ['bool', 'Warnung bei Störung beim Scharfschalten', '~Switch'],
            'SabotageAlwaysAlarm' => ['bool', 'Sabotage löst auch unscharf Alarm aus', '~Switch'],
            'MonitorInternet'   => ['bool', 'Internet überwachen', '~Switch'],
            'ButtonDisarmMode'  => ['int', 'Taster entschärft', 'ALARM.TasterModus'],
            'DoorRelease'       => ['bool', 'Türfreigabe für Gäste', '~Switch'],
            'DoorReleaseMode'   => ['int', 'Gast gibt Haustür frei', 'ALARM.FreigabeModus'],
            'DoorReleaseMinutes' => ['int', 'Haustür frei für', $this->SettingSlider(1, 30, 1, ' min', 'clock')],
            'DoorReleaseVacation' => ['bool', 'Türfreigabe auch im Urlaub', '~Switch'],
            'GuestBlocksNight'  => ['bool', 'Gastmodus sperrt auch Nacht-Zeitplan', '~Switch'],
            'LogSize'           => ['int', 'Einträge', $this->SettingSlider(10, 200, 10, '')],
            'LogDays'           => ['int', 'Einträge löschen nach (0 = nie)', $this->SettingSlider(0, 365, 1, ' Tage')],
            'LogDetails'        => ['bool', 'Mit Details', '~Switch'],
            'LogPresence'       => ['bool', 'Anwesenheit (kommt/geht)', '~Switch'],
            'LogSensors'        => ['bool', 'Fenster und Türen (solange scharf)', '~Switch'],
            'LogMessages'       => ['bool', 'Mitteilungen und Ansagen', '~Switch'],
            'LogCamera'         => ['bool', 'Kamera (Bilder, Schwenk, Ablage)', '~Switch'],
            'LogBell'           => ['bool', 'Klingel', '~Switch'],
            'LogSimulation'     => ['bool', 'Anwesenheitssimulation an/aus', '~Switch'],
            'NotifyInfo'        => ['bool', 'Hinweise senden', '~Switch'],
            'EntryPush'         => ['bool', 'Mitteilung bei Eingangsverzögerung', '~Switch'],
            'AlexaArmMode'      => ['int', 'Alexa schaltet scharf als', 'ALARM.AlexaModus'],
            'AlexaDisarm'       => ['bool', 'Ausschalten per Alexa (mit Sprach-PIN) erlaubt', '~Switch'],
            'UsePush'           => ['bool', 'Push an die App', '~Switch'],
            'UseTelegram'       => ['bool', 'Telegram', '~Switch'],
            'UsePushover'       => ['bool', 'Pushover', '~Switch'],
            'PushAlarm'         => ['bool', 'App: bei Alarm', '~Switch'],
            'PushInfo'          => ['bool', 'App: bei Hinweisen', '~Switch'],
            'TelegramAlarm'     => ['bool', 'Telegram: bei Alarm', '~Switch'],
            'TelegramInfo'      => ['bool', 'Telegram: bei Hinweisen', '~Switch'],
            'PushoverAlarm'     => ['bool', 'Pushover: bei Alarm', '~Switch'],
            'PushoverInfo'      => ['bool', 'Pushover: bei Hinweisen', '~Switch'],
            'AnnounceEnabled'   => ['bool', 'Alexa-Ansagen', '~Switch'],
            'AnnounceVolume'    => ['int', 'Lautstärke', $this->SettingSlider(0, 100, 5, ' %')],
            'AnnounceAlarmVolume' => ['int', 'Lautstärke bei Alarm', $this->SettingSlider(0, 100, 5, ' %')],
            'AnnounceRestore'   => ['int', 'Lautstärke zurück nach', $this->SettingSlider(0, 300, 5, ' s', 'clock')],
            'AnnounceScheduled' => ['bool', 'Auch bei Nacht-Zeitplan', '~Switch'],
            'AnnounceExit'      => ['bool', 'Ausgangsverzögerung', '~Switch'],
            'AnnounceArmed'     => ['bool', 'Scharf / Moduswechsel', '~Switch'],
            'AnnounceDisarmed'  => ['bool', 'Unscharf', '~Switch'],
            'AnnounceOpen'      => ['bool', 'Offene Fenster', '~Switch'],
            'AnnounceEntry'     => ['bool', 'Bitte entschärfen', '~Switch'],
            'AnnounceAlarm'     => ['bool', 'Alarm', '~Switch'],
            'TextExit'          => ['string', 'Ausgangsverzögerung', ''],
            'TextArmed'         => ['string', 'Scharf / Moduswechsel', ''],
            'TextDisarmed'      => ['string', 'Unscharf', ''],
            'TextOpen'          => ['string', 'Offene Fenster', ''],
            'TextEntry'         => ['string', 'Bitte entschärfen', ''],
            'TextAlarm'         => ['string', 'Alarm', '']
        ];
    }

    private function OnSettingChanged(string $ident): void
    {
        $vid = $this->VarID($ident);
        $parent = IPS_GetParent($vid);
        $this->AddLog('Einstellung geändert: ' . ($parent !== $this->InstanceID ? IPS_GetName($parent) . ' / ' : '') . IPS_GetName($vid));
        if (in_array($ident, ['CfgNightStart', 'CfgNightEnd', 'CfgWeekendStart', 'CfgWeekendEnd', 'CfgWeekendSeparate', 'CfgNightAuto'], true)) {
            $this->WriteAttributeBoolean('NightActive', $this->InNight(time()));
        }
        if ($ident === 'CfgAlarmCall' && !$this->Cfg('AlarmCall') && $this->GetVar('Alarmanruf')) {
            $this->SetVar('Alarmanruf', false);
            $this->AddLog('Alarmanruf abgeschaltet');
        }
        if ($ident === 'CfgAlarmCall' && !$this->Cfg('AlarmCall')) {
            $this->StopCallChain('Schalter Alarmanruf aus');
        }
        if ($ident === 'CfgHintLightEnabled' && !$this->Cfg('HintLightEnabled')) {
            $this->StopBlink();
        }
        if ($ident === 'CfgCameraSource') {
            // Umschalten im scharfen Zustand: externe Kamera sofort mit scharf bzw. wieder unscharf schalten.
            $this->SyncExternalCamera();
        }
    }
}
