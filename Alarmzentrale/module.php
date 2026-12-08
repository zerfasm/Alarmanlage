<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/SettingsTrait.php';
require_once __DIR__ . '/../libs/EchoTrait.php';
require_once __DIR__ . '/../libs/CallTrait.php';

/**
 * Alarmzentrale mit Anwesenheitserkennung.
 *
 * Zustände: Unscharf, Ausgangsverzögerung, Abwesend scharf, Nacht scharf,
 * Urlaub scharf, Eingangsverzögerung, Alarm. Der Anruf über die FRITZ!Box und die
 * Rollläden werden außerhalb des Moduls über die Boolean-Ausgänge "Alarm" und
 * "Abwesend" geschaltet.
 *
 * Optional sagt Alexa (Echo Remote 2) Moduswechsel, Scharf/Unscharf, Countdown und Alarm an.
 */
class Alarmzentrale extends IPSModule
{
    use SettingsTrait;
    use EchoTrait;
    use CallTrait;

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
        $this->RegisterPropertyBoolean('HintLightEnabled', true);

        // Verknüpfungen
        $this->RegisterPropertyInteger('PresenceInstance', 0);
        $this->RegisterPropertyInteger('SimulationInstance', 0);
        $this->RegisterPropertyInteger('CameraInstance', 0);
        $this->RegisterPropertyInteger('CCUInstance', 0);
        $this->RegisterPropertyInteger('VacationVariable', 0);
        $this->RegisterPropertyInteger('SeasonVariable', 0);
        $this->RegisterPropertyString('SeasonAllowed', 'Sommer');

        // Melder und Taster
        $this->RegisterPropertyString('Sensors', '[]');
        $this->RegisterPropertyString('Buttons', '[]');
        $this->RegisterPropertyBoolean('MonitorSabotage', true);
        $this->RegisterPropertyBoolean('MonitorBattery', true);
        $this->RegisterPropertyBoolean('MonitorUnreach', true);
        $this->RegisterPropertyBoolean('WarnOnArm', true);
        $this->RegisterPropertyBoolean('SabotageAlwaysAlarm', true);

        // Protokoll
        $this->RegisterPropertyInteger('LogSize', 50);
        $this->RegisterPropertyBoolean('LogDetails', true);

        // Zeiten
        $this->RegisterPropertyInteger('ExitDelay', 60);
        $this->RegisterPropertyInteger('EntryDelay', 30);
        $this->RegisterPropertyInteger('ArrivalWindow', 5);
        $this->RegisterPropertyInteger('AlarmDuration', 180);
        $this->RegisterPropertyInteger('ShutterThreshold', 15);
        $this->RegisterPropertyInteger('MaxFalseTriggers', 3);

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
        $this->RegisterPropertyBoolean('NightAuto', true);
        $this->RegisterPropertyString('NightStart', '{"hour":23,"minute":0,"second":0}');
        $this->RegisterPropertyString('NightEnd', '{"hour":6,"minute":0,"second":0}');
        $this->RegisterPropertyBoolean('WeekendSeparate', false);
        $this->RegisterPropertyString('WeekendStart', '{"hour":0,"minute":30,"second":0}');
        $this->RegisterPropertyString('WeekendEnd', '{"hour":8,"minute":0,"second":0}');
        $this->RegisterPropertyBoolean('NightPrewarn', true);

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

        // Alexa-Ansagen (Echo Remote 2)
        $this->RegisterPropertyString('AnnounceDevices', '[]');
        $this->RegisterPropertyInteger('AnnounceType', 0);
        $this->RegisterPropertyInteger('AnnounceScript', 0);
        $this->RegisterPropertyBoolean('AnnounceEnabled', true);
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
        $this->RegisterAttributeString('TriggerCounts', '{}');
        $this->RegisterAttributeString('Locked', '[]');
        $this->RegisterAttributeString('Log', '[]');
        $this->RegisterAttributeString('Faults', '[]');
        $this->RegisterAttributeBoolean('NightActive', false);
        $this->RegisterAttributeBoolean('NightWarned', false);
        $this->RegisterAttributeBoolean('BlinkOn', false);
        $this->RegisterAttributeBoolean('PendingArmActive', false);
        $this->RegisterAttributeString('EchoRestore', '{}');
        $this->RegisterAttributeString('CallJob', '{}');

        $this->CreateProfiles();

        $this->RegisterVariableInteger('Modus', 'Modus', 'ALARM.Modus', 10);
        $this->EnableAction('Modus');
        $this->RegisterVariableInteger('Zustand', 'Zustand', 'ALARM.Zustand', 20);
        $this->RegisterVariableInteger('Countdown', 'Countdown', 'ALARM.Sekunden', 30);
        $this->RegisterVariableBoolean('Alarm', 'Ausgang Alarm', '~Alert', 40);
        $this->RegisterVariableBoolean('Abwesend', 'Ausgang Abwesend', '~Switch', 50);
        $this->RegisterVariableBoolean('Alarmanruf', 'Ausgang Alarmanruf', '~Alert', 45);
        $this->RegisterVariableString('Ausloesegrund', 'Auslösegrund', '', 60);
        $this->RegisterVariableString('OffeneMelder', 'Offene Melder', '', 70);
        $this->RegisterVariableString('GesperrteMelder', 'Gesperrte Melder', '', 80);
        $this->RegisterVariableBoolean('Stoerung', 'Störung', '~Alert', 90);
        $this->RegisterVariableString('StoerungText', 'Störung Details', '', 91);
        $this->RegisterVariableBoolean('Gastmodus', 'Gastmodus (keine Automatik)', '~Switch', 100);
        $this->EnableAction('Gastmodus');
        $this->RegisterVariableInteger('TrotzdemScharf', 'Trotzdem scharf schalten', 'ALARM.TrotzdemScharf', 110);
        $this->EnableAction('TrotzdemScharf');
        $this->RegisterVariableInteger('Quittieren', 'Quittieren', 'ALARM.Quittieren', 120);
        $this->EnableAction('Quittieren');
        $this->RegisterVariableString('LetztesEreignis', 'Letztes Ereignis', '', 190);
        $this->RegisterVariableString('Protokoll', 'Protokoll', '~HTMLBox', 200);
        $this->RegisterVariableInteger('ProtokollLeeren', 'Protokoll leeren', 'ALARM.ProtokollLeeren', 210);
        $this->EnableAction('ProtokollLeeren');

        foreach (['ExitDone', 'EntryDone', 'EntryPoll', 'AlarmDone', 'Countdown', 'Blink', 'Schedule', 'Watchdog', 'PendingArm', 'EchoRestore', 'Call'] as $timer) {
            $this->RegisterTimer($timer, 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'T_' . $timer . '\', 0);');
        }
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->MaintainSettings(300);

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

        foreach ($this->GetSensors() as $s) {
            $this->RegisterMessage($s['vid'], VM_UPDATE);
            if ($s['shutter'] > 0) {
                $this->RegisterMessage($s['shutter'], VM_UPDATE);
            }
            foreach ($this->FindMaintenance($s['vid']) as $m) {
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

        $this->SetTimerInterval('Schedule', 60 * 1000);
        $this->SetTimerInterval('Watchdog', 60 * 1000);

        if (count($this->GetSensors()) === 0) {
            $this->SetStatus(201);
        } elseif ($this->ReadPropertyInteger('PresenceInstance') === 0) {
            $this->SetStatus(202);
        } else {
            $this->SetStatus(102);
        }
        $this->WriteAttributeBoolean('NightActive', $this->InNight(time()));
        $this->UpdateOpenSensors();
        $this->EvaluateFaults();
        $this->RenderLog();
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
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
            }
            return;
        }
        foreach ($this->GetButtons() as $b) {
            if ($b['vid'] === $SenderID && $value) {
                $this->OnButton($b);
                return;
            }
        }
        foreach ($this->GetSensors() as $s) {
            if ($s['vid'] === $SenderID) {
                if ($changed) {
                    $this->OnSensor($s, $this->IsOpenValue($value));
                }
                return;
            }
        }
        foreach ($this->GetSensors() as $s) {
            if ($s['shutter'] === $SenderID && $changed) {
                $this->OnShutter($s);
            }
        }
        foreach ($this->GetSensors() as $s) {
            foreach ($this->FindMaintenance($s['vid']) as $m) {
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

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'Modus':
                $this->SetMode((int) $Value);
                break;
            case 'Gastmodus':
                $this->SetValue('Gastmodus', (bool) $Value);
                $this->AddLog('Gastmodus ' . ($Value ? 'an' : 'aus'));
                break;
            case 'TrotzdemScharf':
                $this->ArmAnyway();
                break;
            case 'Quittieren':
                $this->Acknowledge();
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
                $this->EvaluateFaults();
                break;
            case 'T_PendingArm':
                $this->OnPendingArm();
                break;
            case 'T_EchoRestore':
                $this->EchoRestoreVolumes();
                break;
            case 'T_Call':
                $this->OnCallTick();
                break;
            case 'ProtokollLeeren':
                $this->WriteAttributeString('Log', '[]');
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

    /** Modus setzen: 0 Unscharf, 1 Abwesend, 2 Nacht, 3 Urlaub. */
    public function SetMode(int $Mode): bool
    {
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
    }

    /** Alarm quittieren bzw. unscharf schalten (wie der Taster). */
    public function Acknowledge(): bool
    {
        $this->CommandOff('App');
        return true;
    }

    /** Scharf schalten, obwohl noch ein Handy im WLAN ist (vergessenes Handy). */
    public function ArmAnyway(): bool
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
            'state'    => $this->GetValue('Zustand'),
            'mode'     => $this->GetValue('Modus'),
            'alarm'    => $this->GetValue('Alarm'),
            'away'     => $this->GetValue('Abwesend'),
            'reason'   => $this->GetValue('Ausloesegrund'),
            'excluded' => json_decode($this->ReadAttributeString('Excluded'), true),
            'locked'   => json_decode($this->ReadAttributeString('Locked'), true),
            'counts'   => json_decode($this->ReadAttributeString('TriggerCounts'), true)
        ]);
    }

    public function TestNotification(): bool
    {
        $this->Notify('alarm', 'TEST Alarmanlage', 'TEST: Dies ist eine Testnachricht der Alarmzentrale.');
        return true;
    }

    /** Eintrag im Ereignisprotokoll, z. B. von der Kamera-Instanz oder eigenen Skripten. Kategorie: alarm, arm, disarm, fault, camera, info. */
    public function LogEvent(string $Text, string $Category): bool
    {
        $this->AddLog($Text, in_array($Category, ['alarm', 'arm', 'disarm', 'fault', 'camera', 'info'], true) ? $Category : 'info');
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
        $state = $this->GetValue('Zustand');
        if ($state === self::S_ENTRY || $state === self::S_ALARM) {
            $this->AddLog('Scharfschalten abgelehnt (' . $source . '): erst quittieren', 'arm');
            return false;
        }
        $target = [self::M_AWAY => self::S_AWAY, self::M_NIGHT => self::S_NIGHT, self::M_VACATION => self::S_VACATION][$mode] ?? -1;
        if ($target < 0) {
            return false;
        }
        if ($this->GetValue('Modus') === $mode && ($state === $target || ($state === self::S_EXIT && $mode !== self::M_NIGHT))) {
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
            if ($this->GetValue('Modus') === $mode && ($state === $target || $state === self::S_EXIT)) {
                return true;
            }
        }

        $open = $this->OpenSensors($mode);
        $names = implode(', ', array_column($open, 'name'));
        if ($mode === self::M_VACATION && count($open) > 0) {
            $this->Notify('info', 'Urlaub nicht scharf', 'Nicht scharf geschaltet, bitte erst schließen: ' . $names);
            $this->AddLog('Urlaub abgelehnt, offen: ' . $names, 'arm');
            $this->SetValue('Modus', $this->GetValue('Modus'));
            return false;
        }

        $this->SetPendingArm(0);
        $this->WriteAttributeString('Excluded', json_encode(array_column($open, 'vid')));
        $this->WriteAttributeString('TriggerCounts', '{}');
        $this->WriteAttributeString('Locked', '[]');
        $this->SetValue('GesperrteMelder', '');
        $this->SetAlarmOutput(false);
        $this->SetValue('Modus', $mode);

        if ($mode === self::M_NIGHT) {
            $this->StopCountdown();
            $this->SetValue('Abwesend', false);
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
        if ($this->GetValue('Zustand') !== self::S_EXIT) {
            return;
        }
        $vacation = $this->GetValue('Modus') === self::M_VACATION;
        $this->SetState($vacation ? self::S_VACATION : self::S_AWAY);
        $this->SetValue('Abwesend', true);
        $this->Simulation('Start', $vacation);
        $this->AddLog(($vacation ? 'Urlaub' : 'Abwesend') . ' scharf', 'arm');
        $this->Notify('info', 'Alarmanlage scharf', ($vacation ? 'Urlaub' : 'Abwesend') . ' scharf geschaltet.');
        $this->Announce('Armed', ['modus' => $vacation ? 'Urlaub' : 'Abwesend']);
    }

    /** Unscharf-Befehl von App oder Taster. In der Eingangsverzögerung aus der Nacht: nur Eingang freigeben. */
    private function CommandOff(string $source): void
    {
        $state = $this->GetValue('Zustand');
        if ($state === self::S_ENTRY && $this->ReadAttributeInteger('ArmedFrom') === self::S_NIGHT) {
            $this->EndEntryAuthorized('', $source);
            return;
        }
        $this->Disarm($source);
    }

    private function Disarm(string $source): void
    {
        $wasArmed = $this->GetValue('Zustand') !== self::S_DISARMED;
        foreach (['ExitDone', 'EntryDone', 'EntryPoll', 'AlarmDone'] as $timer) {
            $this->SetTimerInterval($timer, 0);
        }
        $this->SetPendingArm(0);
        $this->StopCountdown();
        $this->StopBlink();
        $this->SetAlarmOutput(false);
        $this->StopCallChain('unscharf geschaltet');
        $this->SetValue('Abwesend', false);
        $this->SetValue('Modus', self::M_OFF);
        $this->SetState(self::S_DISARMED);
        $this->Simulation('RestoreLights');
        $this->Simulation('Stop');
        $this->WriteAttributeString('Excluded', '[]');
        $this->WriteAttributeString('TriggerCounts', '{}');
        $this->WriteAttributeString('Locked', '[]');
        $this->SetValue('GesperrteMelder', '');
        $this->UpdateOpenSensors();
        if ($wasArmed) {
            $this->AddLog('Unscharf (' . $source . ')', 'disarm');
            $this->Announce('Disarmed', [], '', $this->IsScheduled($source));
        }
    }

    // ---------------------------------------------------------------- Melder

    private function OnSensor(array $s, bool $open): void
    {
        $this->UpdateOpenSensors();
        if ($open && $s['delayed']) {
            // Haustür: Kamera legt (wenn eingeschaltet) immer Bilder im Ordner ab, unabhängig vom Modus.
            $this->Camera('archive', $s['name'] . ' geöffnet', $s['preset']);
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
            return;
        }

        $state = $this->GetValue('Zustand');
        $base = $state === self::S_ENTRY ? $this->ReadAttributeInteger('ArmedFrom') : $state;
        if (!in_array($base, [self::S_AWAY, self::S_NIGHT, self::S_VACATION], true) || $state === self::S_ALARM) {
            return;
        }
        if (!$this->SensorActiveIn($s, $base)) {
            return;
        }
        if (in_array($s['vid'], json_decode($this->ReadAttributeString('Locked'), true) ?: [], true)) {
            $this->SendDebug('Gesperrt', $s['name'], 0);
            return;
        }
        if ($base === self::S_NIGHT && $this->ShutterClosed($s)) {
            $this->SendDebug('Rollladen unten', $s['name'] . ' geöffnet, kein Alarm', 0);
            return;
        }

        if ($s['delayed']) {
            if ($state === self::S_ENTRY) {
                return;
            }
            if (in_array($base, [self::S_AWAY, self::S_VACATION], true)) {
                $this->Camera('door', $s['name'] . ' geöffnet (' . self::STATE_NAMES[$base] . '), ' . date('H:i'), $s['preset']);
            }
            if ($base !== self::S_VACATION) {
                $who = $this->AuthorizedArrival();
                if ($who !== '') {
                    $this->EntryAuthorized($base, $who, 'WLAN');
                    return;
                }
            }
            $this->StartEntry($s);
            return;
        }
        $this->TriggerAlarm($s['name'], $s['vid']);
    }

    private function OnShutter(array $s): void
    {
        if ($this->GetValue('Zustand') !== self::S_NIGHT || $this->ShutterClosed($s) || !$this->IsOpenValue(GetValue($s['vid']))) {
            return;
        }
        $excluded = json_decode($this->ReadAttributeString('Excluded'), true) ?: [];
        if (!in_array($s['vid'], $excluded, true)) {
            $excluded[] = $s['vid'];
            $this->WriteAttributeString('Excluded', json_encode($excluded));
            $this->AddLog($s['name'] . ' offen, Rollladen oben: ausgenommen bis geschlossen');
            $this->Notify('info', 'Fenster offen', $s['name'] . ' offen, Rollladen oben. Wird überwacht, sobald geschlossen.');
        }
    }

    private function OnSabotage(array $s): void
    {
        if (!$this->Cfg('MonitorSabotage')) {
            return;
        }
        $state = $this->GetValue('Zustand');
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

    // ---------------------------------------------------------------- Eingangsverzögerung

    private function StartEntry(array $s): void
    {
        $from = $this->GetValue('Zustand');
        $this->WriteAttributeInteger('ArmedFrom', $from);
        $this->WriteAttributeString('EntrySensor', json_encode(['name' => $s['name'], 'vid' => $s['vid']]));
        $this->SetState(self::S_ENTRY);
        $delay = max(1, $this->Cfg('EntryDelay'));
        $this->StartCountdown($delay);
        $this->SetTimerInterval('EntryDone', $delay * 1000);
        $this->SetTimerInterval('EntryPoll', 3 * 1000);
        $this->StartBlink();
        $this->AddLog($s['name'] . ' geöffnet, Eingangsverzögerung ' . $delay . ' s', 'alarm');
        $this->Announce('Entry', ['melder' => $s['name'], 'sekunden' => (string) $delay]);
    }

    private function OnEntryPoll(): void
    {
        if ($this->GetValue('Zustand') !== self::S_ENTRY) {
            $this->SetTimerInterval('EntryPoll', 0);
            return;
        }
        $from = $this->ReadAttributeInteger('ArmedFrom');
        if ($from === self::S_VACATION) {
            return;
        }
        $pid = $this->ReadPropertyInteger('PresenceInstance');
        if ($pid > 0 && IPS_InstanceExists($pid) && function_exists('APRES_Refresh')) {
            @APRES_Refresh($pid);
        }
        $who = $this->AuthorizedArrival();
        if ($who !== '') {
            $this->EndEntryAuthorized($who, 'WLAN');
        }
    }

    private function OnEntryDone(): void
    {
        $this->SetTimerInterval('EntryDone', 0);
        $this->SetTimerInterval('EntryPoll', 0);
        $this->StopCountdown();
        $this->StopBlink();
        if ($this->GetValue('Zustand') !== self::S_ENTRY) {
            return;
        }
        $from = $this->ReadAttributeInteger('ArmedFrom');
        $sensor = json_decode($this->ReadAttributeString('EntrySensor'), true) ?: ['name' => 'Haustür', 'vid' => 0];

        if ($from === self::S_AWAY && $this->Cfg('SuppressIfPresent') && $this->PresenceValue('Anwesend') === true) {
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

    // ---------------------------------------------------------------- Alarm

    private function TriggerAlarm(string $name, int $key): void
    {
        $counts = json_decode($this->ReadAttributeString('TriggerCounts'), true) ?: [];
        $locked = json_decode($this->ReadAttributeString('Locked'), true) ?: [];
        $max = $this->Cfg('MaxFalseTriggers');
        $count = (int) ($counts[(string) $key] ?? 0);

        if ($max > 0 && $count >= $max) {
            if (!in_array($key, $locked, true)) {
                $locked[] = $key;
                $this->WriteAttributeString('Locked', json_encode($locked));
                $lockedNames = array_filter(array_map(fn ($s) => in_array($s['vid'], $locked, true) ? $s['name'] : null, $this->GetSensors()));
                $this->SetValue('GesperrteMelder', implode(', ', $lockedNames));
                $this->AddLog($name . ' nach ' . $max . ' Auslösungen gesperrt bis zum Entschärfen', 'fault');
                $this->Notify('info', 'Melder gesperrt', $name . ' hat ' . $max . '-mal ausgelöst und wird bis zum Entschärfen ignoriert.');
            }
            return;
        }
        $counts[(string) $key] = $count + 1;
        $this->WriteAttributeString('TriggerCounts', json_encode($counts));

        $from = $this->GetValue('Zustand');
        if ($from === self::S_ENTRY) {
            $from = $this->ReadAttributeInteger('ArmedFrom');
        }
        $this->WriteAttributeInteger('ArmedFrom', $from);
        $this->SetState(self::S_ALARM);
        $reason = $name . ', ' . date('H:i');
        $this->SetValue('Ausloesegrund', $reason);
        $this->SetAlarmOutput(true);
        if ($this->Cfg('AlarmAllLights')) {
            $this->Simulation('AllLightsOn');
        }
        $this->SetTimerInterval('AlarmDone', max(10, $this->Cfg('AlarmDuration')) * 1000);
        $this->AddLog('ALARM: ' . $reason, 'alarm');
        $this->Camera('alarm', 'ALARM: ' . $reason, $this->SensorPreset(abs($key)));
        $this->Notify('alarm', 'ALARM', 'ALARM: ' . $reason);
        $this->StartCallChain($reason);
        $this->Announce('Alarm', ['melder' => $name]);
    }

    /** Setzt "Ausgang Alarm" und, wenn der Schalter "Alarmanruf" an ist, auch "Ausgang Alarmanruf". */
    private function SetAlarmOutput(bool $on): void
    {
        $this->SetValue('Alarm', $on);
        $call = $on && $this->Cfg('AlarmCall');
        if ($this->GetValue('Alarmanruf') !== $call) {
            $this->SetValue('Alarmanruf', $call);
        }
    }

    private function OnAlarmDone(): void
    {
        $this->SetTimerInterval('AlarmDone', 0);
        if ($this->GetValue('Zustand') !== self::S_ALARM) {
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
            return;
        }
        $this->TryAutoArm();
    }

    /** Jemand ist gegangen, laut WLAN sind noch andere zuhause: Hinweis für ein vergessenes Handy. */
    private function OnSomeoneLeft(): void
    {
        if (!$this->Cfg('DepartureHint') || $this->GetValue('Zustand') !== self::S_DISARMED || $this->GetValue('Gastmodus')) {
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
        if (!$this->Cfg('AutoArmAway') || $this->GetValue('Gastmodus')) {
            return;
        }
        if (!in_array($this->GetValue('Zustand'), [self::S_DISARMED, self::S_NIGHT], true)) {
            return;
        }
        if ($this->PresenceValue('Verbindung') === false) {
            $this->AddLog('Automatik ausgesetzt: FRITZ!Box nicht erreichbar');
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
    }

    private function OnPendingArm(): void
    {
        $this->SetPendingArm(0);
        if ($this->GetValue('Gastmodus') || $this->PresenceValue('Anwesend') === true) {
            return;
        }
        if (in_array($this->GetValue('Zustand'), [self::S_DISARMED, self::S_NIGHT], true)) {
            $this->Arm(self::M_AWAY, 'Automatik: niemand zuhause', true);
        }
    }

    private function OnSchedule(): void
    {
        $now = time();
        $in = $this->InNight($now);
        $was = $this->ReadAttributeBoolean('NightActive');
        $auto = $this->Cfg('NightAuto');

        if ($in && !$was) {
            $this->WriteAttributeBoolean('NightActive', true);
            $this->WriteAttributeBoolean('NightWarned', false);
            if ($auto && $this->GetValue('Zustand') === self::S_DISARMED && $this->PresenceValue('Anwesend') !== false) {
                $this->Arm(self::M_NIGHT, 'Zeitplan');
            }
        } elseif (!$in && $was) {
            $this->WriteAttributeBoolean('NightActive', false);
            if ($auto && $this->GetValue('Zustand') === self::S_NIGHT) {
                $this->Disarm('Zeitplan: Nacht vorbei');
            }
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

    // ---------------------------------------------------------------- Störungen

    private function EvaluateFaults(): void
    {
        $faults = [];
        $ccu = $this->ReadPropertyInteger('CCUInstance');
        if ($ccu > 0 && (!IPS_InstanceExists($ccu) || IPS_GetInstance($ccu)['InstanceStatus'] !== 102)) {
            $faults[] = 'RaspberryMatic nicht erreichbar';
        }
        if ($this->PresenceValue('Verbindung') === false) {
            $faults[] = 'FRITZ!Box nicht erreichbar';
        }
        foreach ($this->GetSensors() as $s) {
            foreach ($this->FindMaintenance($s['vid']) as $m) {
                $value = GetValue($m['vid']);
                if ($m['kind'] === 'battery' && $this->Cfg('MonitorBattery') && $value) {
                    $faults[] = 'Batterie leer: ' . $s['name'];
                } elseif ($m['kind'] === 'unreach' && $this->Cfg('MonitorUnreach') && $value) {
                    $faults[] = 'Nicht erreichbar: ' . $s['name'];
                } elseif ($m['kind'] === 'sabotage' && $this->Cfg('MonitorSabotage') && $this->IsSabotageValue($m, $value)) {
                    $faults[] = 'Sabotage: ' . $s['name'];
                }
            }
        }
        $faults = array_values(array_unique($faults));
        $old = json_decode($this->ReadAttributeString('Faults'), true) ?: [];
        $new = array_values(array_diff($faults, $old));
        $this->WriteAttributeString('Faults', json_encode($faults));
        $this->SetValue('Stoerung', count($faults) > 0);
        $this->SetValue('StoerungText', implode("\n", $faults));
        if (count($new) > 0) {
            $this->AddLog('Störung: ' . implode(', ', $new), 'fault');
            $this->Notify('info', 'Störung Alarmanlage', implode(', ', $new));
        }
    }

    // ---------------------------------------------------------------- Countdown, Hinweislicht

    private function StartCountdown(int $seconds): void
    {
        $this->WriteAttributeInteger('CountdownEnd', time() + $seconds);
        $this->SetValue('Countdown', $seconds);
        $this->SetTimerInterval('Countdown', 1000);
    }

    private function StopCountdown(): void
    {
        $this->SetTimerInterval('Countdown', 0);
        $this->SetValue('Countdown', 0);
    }

    private function OnCountdown(): void
    {
        $left = max(0, $this->ReadAttributeInteger('CountdownEnd') - time());
        $this->SetValue('Countdown', $left);
        if ($left === 0) {
            $this->SetTimerInterval('Countdown', 0);
        }
    }

    private function StartBlink(): void
    {
        if ($this->ReadPropertyInteger('HintLight') > 0 && $this->Cfg('HintLightEnabled')) {
            $this->SetTimerInterval('Blink', 1000);
        }
    }

    private function StopBlink(): void
    {
        $this->SetTimerInterval('Blink', 0);
        if ($this->ReadAttributeBoolean('BlinkOn')) {
            $this->WriteAttributeBoolean('BlinkOn', false);
            $this->SwitchLight($this->ReadPropertyInteger('HintLight'), false);
        }
    }

    private function OnBlink(): void
    {
        $on = !$this->ReadAttributeBoolean('BlinkOn');
        $this->WriteAttributeBoolean('BlinkOn', $on);
        $this->SwitchLight($this->ReadPropertyInteger('HintLight'), $on);
    }

    // ---------------------------------------------------------------- Hilfsfunktionen

    private function SetState(int $state): void
    {
        $this->SetValue('Zustand', $state);
        $this->SendDebug('Zustand', self::STATE_NAMES[$state], 0);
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
                'preset'  => max(0, (int) ($row['Preset'] ?? 0))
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
        $this->SetValue('OffeneMelder', count($names) > 0 ? implode(', ', $names) : 'keine');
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

    /** Rollladen unten oder in Schlitzstellung: Level kleiner oder gleich Schwellwert. */
    /** Urlaub laut deiner eigenen Urlaubsvariable (optional). */
    private function ExternalVacation(): bool
    {
        $vid = $this->ReadPropertyInteger('VacationVariable');
        return $vid > 0 && IPS_VariableExists($vid) && (bool) GetValue($vid);
    }

    /** Deine Urlaubsvariable hat sich geändert: Abwesend und Urlaub direkt umschalten, ohne neue Ausgangsverzögerung. */
    private function OnVacationVariable(bool $vacation): void
    {
        $state = $this->GetValue('Zustand');
        if ($vacation && $state === self::S_AWAY) {
            $this->SetValue('Modus', self::M_VACATION);
            $this->SetState(self::S_VACATION);
            $this->Simulation('Start', true);
            $this->AddLog('Urlaub laut Variable: von Abwesend auf Urlaub');
            $this->Announce('Armed', ['modus' => 'Urlaub']);
        } elseif (!$vacation && $state === self::S_VACATION) {
            $this->SetValue('Modus', self::M_AWAY);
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

    private function ShutterClosed(array $s): bool
    {
        if ($s['shutter'] <= 0 || !IPS_VariableExists($s['shutter']) || !$this->SeasonAllowsException()) {
            return false;
        }
        $level = (float) GetValue($s['shutter']);
        $percent = $this->ShutterScaleIsPercent($s['shutter']) ? $level : $level * 100;
        return $percent <= $this->Cfg('ShutterThreshold');
    }

    private function ShutterScaleIsPercent(int $vid): bool
    {
        $var = IPS_GetVariable($vid);
        $profile = $var['VariableCustomProfile'] !== '' ? $var['VariableCustomProfile'] : $var['VariableProfile'];
        if ($profile !== '' && IPS_VariableProfileExists($profile)) {
            return IPS_GetVariableProfile($profile)['MaxValue'] > 1.0;
        }
        return $var['VariableType'] === VARIABLETYPE_INTEGER;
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

    private function AuthorizedArrival(): string
    {
        $since = time() - max(1, $this->Cfg('ArrivalWindow')) * 60;
        foreach ($this->GetPersons() as $p) {
            if ($p['mayOperate'] && !$p['forgotten'] && $p['online'] && $p['lastArrival'] >= $since) {
                return $p['name'];
            }
        }
        return '';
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

    private function TimeOfDay(string $json): int
    {
        $t = json_decode($json, true);
        if (!is_array($t)) {
            return 0;
        }
        return ((int) ($t['hour'] ?? 0)) * 3600 + ((int) ($t['minute'] ?? 0)) * 60;
    }

    // ---------------------------------------------------------------- Benachrichtigung, Protokoll

    private function Notify(string $level, string $title, string $text): void
    {
        if ($level === 'info' && !$this->Cfg('NotifyInfo')) {
            return;
        }
        if ($level === 'alarm' && !$this->Cfg('AlarmNotify')) {
            return;
        }
        $alarm = $level === 'alarm';

        if ($this->Cfg('UsePush')) {
            $visu = $this->ReadPropertyInteger('PushInstance');
            $target = $this->ReadPropertyInteger('PushTarget') > 0 ? $this->ReadPropertyInteger('PushTarget') : $this->InstanceID;
            if ($visu > 0 && IPS_InstanceExists($visu)) {
                try {
                    if ($this->ReadPropertyInteger('PushType') === 0) {
                        VISU_PostNotificationEx($visu, mb_substr($title, 0, 32), mb_substr($text, 0, 256), $alarm ? 'Alert' : 'Information', $alarm ? 'siren' : '', $target);
                    } else {
                        WFC_PushNotification($visu, mb_substr($title, 0, 32), mb_substr($text, 0, 256), $alarm ? 'alarm' : '', $target);
                    }
                } catch (Throwable $e) {
                    $this->LogMessage('Push fehlgeschlagen: ' . $e->getMessage(), KL_WARNING);
                }
            }
        }

        if ($this->TelegramReady()) {
            $this->SendTelegramText($title . "\n" . $text, !$alarm);
        }

        if ($this->Cfg('UsePushover') && $this->ReadPropertyString('PushoverToken') !== '') {
            $data = [
                'token'    => $this->ReadPropertyString('PushoverToken'),
                'user'     => $this->ReadPropertyString('PushoverUser'),
                'title'    => $title,
                'message'  => $text,
                'priority' => $alarm ? '2' : '0'
            ];
            if ($alarm) {
                $data['retry'] = '60';
                $data['expire'] = '3600';
                $data['sound'] = 'siren';
            }
            $this->HttpPost('https://api.pushover.net/1/messages.json', $data);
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
        $this->Speak($text, $event === 'Alarm' ? $this->Cfg('AnnounceAlarmVolume') : $this->Cfg('AnnounceVolume'), $event);
    }

    private function FillText(string $text, array $vars): string
    {
        $vars += ['zeit' => date('H:i')];
        foreach ($vars as $key => $value) {
            $text = str_replace('{' . $key . '}', (string) $value, $text);
        }
        return trim($text);
    }

    private function Speak(string $text, int $volume, string $event): bool
    {
        if ($text === '') {
            return false;
        }
        $this->SendDebug('Ansage', $text, 0);
        $script = $this->ReadPropertyInteger('AnnounceScript');
        if ($script > 0) {
            return $this->RunUserScript($script, ['ACTION' => 'announce', 'EVENT' => $event, 'TEXT' => $text, 'VOLUME' => $volume, 'SENDER' => 'Alarmzentrale']);
        }
        $ok = false;
        $function = $this->ReadPropertyInteger('AnnounceType') === 1 ? 'Announcement' : 'TextToSpeech';
        foreach ($this->EchoDevices('AnnounceDevices') as $device) {
            $this->EchoTempVolume($device, $volume, $this->Cfg('AnnounceRestore'));
            $ok = $this->EchoCall($function, $device, $text) || $ok;
        }
        return $ok;
    }

    private function IsScheduled(string $source): bool
    {
        return strpos($source, 'Zeitplan') === 0;
    }

    private function HttpPost(string $url, array $data): void
    {
        [$code] = $this->Curl($url, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($data),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10
        ]);
        if ($code === 0 || $code >= 400) {
            $this->LogMessage('Benachrichtigung fehlgeschlagen (' . parse_url($url, PHP_URL_HOST) . ', HTTP ' . $code . ')', KL_WARNING);
        }
    }

    /**
     * Ereignisprotokoll. Kategorien: alarm, arm (scharf), disarm (unscharf), fault (Störung), camera, info.
     * "info" wird nur angezeigt, wenn "Protokoll mit Details" an ist.
     */
    private function AddLog(string $text, string $category = 'info'): void
    {
        $log = json_decode($this->ReadAttributeString('Log'), true) ?: [];
        array_unshift($log, [time(), $text, $category]);
        $log = array_slice($log, 0, 200);
        $this->WriteAttributeString('Log', json_encode($log));
        $this->SendDebug('Protokoll', $text, 0);
        if ($category !== 'info') {
            $this->SetValue('LetztesEreignis', date('d.m. H:i', time()) . ' ' . $text);
        }
        $this->RenderLog();
    }

    private function RenderLog(): void
    {
        $styles = [
            'alarm'  => ['Alarm', '#FF2E7E'],
            'arm'    => ['Scharf', '#1D2BD8'],
            'disarm' => ['Unscharf', '#0B7A55'],
            'fault'  => ['Störung', '#E08A00'],
            'camera' => ['Kamera', '#7A5AF8'],
            'info'   => ['Info', '#8A8A8A']
        ];
        $details = $this->Cfg('LogDetails');
        $max = max(10, $this->Cfg('LogSize'));
        $html = '<table style="width:100%;border-collapse:collapse">';
        $shown = 0;
        foreach (json_decode($this->ReadAttributeString('Log'), true) ?: [] as $row) {
            $category = (string) ($row[2] ?? 'info');
            if (!$details && $category === 'info') {
                continue;
            }
            if ($shown++ >= $max) {
                break;
            }
            [$label, $color] = $styles[$category] ?? $styles['info'];
            $html .= '<tr style="border-left:4px solid ' . $color . '">'
                . '<td style="white-space:nowrap;padding:3px 8px;opacity:.7">' . date('d.m. H:i', (int) $row[0]) . '</td>'
                . '<td style="white-space:nowrap;padding:3px 8px 3px 0;color:' . $color . ';font-weight:600">' . $label . '</td>'
                . '<td style="padding:3px 0">' . htmlspecialchars((string) $row[1]) . '</td></tr>';
        }
        $html .= '</table>';
        $this->SetValue('Protokoll', $html);
    }

    // ---------------------------------------------------------------- Kamera (eigene Instanz)

    /** Meldet ein Ereignis an die verknüpfte Kamera-Instanz (die entscheidet, ob sie Bilder schickt). */
    private function Camera(string $kind, string $caption, int $preset): void
    {
        $cid = $this->ReadPropertyInteger('CameraInstance');
        if ($cid <= 0 || !IPS_InstanceExists($cid) || !function_exists('ACAM_Event')) {
            return;
        }
        try {
            ACAM_Event($cid, $kind, $caption, $preset, $this->InstanceID);
        } catch (Throwable $e) {
            $this->LogMessage('Kamera: ' . $e->getMessage(), KL_WARNING);
        }
    }

    private function SensorPreset(int $vid): int
    {
        foreach ($this->GetSensors() as $s) {
            if ($s['vid'] === $vid) {
                return $s['preset'];
            }
        }
        return 0;
    }

    private function TelegramReady(): bool
    {
        return $this->Cfg('UseTelegram') && $this->ReadPropertyString('TelegramToken') !== '' && count($this->TelegramChats()) > 0;
    }

    private function TelegramChats(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $this->ReadPropertyString('TelegramChatIDs')))));
    }

    private function SendTelegramText(string $text, bool $silent): void
    {
        $url = 'https://api.telegram.org/bot' . $this->ReadPropertyString('TelegramToken') . '/sendMessage';
        foreach ($this->TelegramChats() as $chat) {
            $this->HttpPost($url, ['chat_id' => $chat, 'text' => $text, 'disable_notification' => $silent ? 'true' : 'false']);
        }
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
        $this->IntegerProfile('ALARM.TrotzdemScharf', '', [[1, 'Trotzdem scharf schalten', 'Lock', 0xFF2E7E]]);
        $this->IntegerProfile('ALARM.ProtokollLeeren', '', [[1, 'Protokoll leeren', 'Close', -1]]);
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

    protected function SettingDefinitions(): array
    {
        return [
            'AlarmCall'         => ['bool', 'Einstellung: Alarmanruf', '~Switch'],
            'AlarmNotify'       => ['bool', 'Einstellung: Benachrichtigung bei Alarm', '~Switch'],
            'CallNumbers'       => ['string', 'Alarmanruf: Zielnummern', ''],
            'CallPrefix'        => ['string', 'Alarmanruf: ausgehende Rufnummer (Vorwahl FRITZ!Box)', ''],
            'CallText'          => ['string', 'Alarmanruf: Ansagetext', ''],
            'CallAckKey'        => ['string', 'Alarmanruf: Bestätigungstaste', ''],
            'CallRounds'        => ['int', 'Alarmanruf: Durchgänge', $this->SettingSlider(1, 10, 1, ''), ['noMax' => true]],
            'CallRingSeconds'   => ['int', 'Alarmanruf: Klingeln je Nummer', $this->SettingSlider(10, 120, 5, ' s', 'clock')],
            'CallRepeat'        => ['int', 'Alarmanruf: Ansage wiederholen', $this->SettingSlider(1, 10, 1, ''), ['noMax' => true]],
            'AutoArmAway'       => ['bool', 'Einstellung: Abwesend automatisch scharf', '~Switch'],
            'BlockByOperator'   => ['bool', 'Einstellung: Handy mit Bedienrecht blockiert Automatik', '~Switch'],
            'DepartureHint'     => ['bool', 'Einstellung: Hinweis vergessenes Handy', '~Switch'],
            'SuppressIfPresent' => ['bool', 'Einstellung: kein Haustür-Alarm, wenn jemand zuhause', '~Switch'],
            'NightAuto'         => ['bool', 'Einstellung: Nacht nach Uhrzeit', '~Switch'],
            'NightStart'        => ['time', 'Einstellung: Nacht ab', $this->SettingTime()],
            'NightEnd'          => ['time', 'Einstellung: Nacht bis', $this->SettingTime()],
            'WeekendSeparate'   => ['bool', 'Einstellung: eigene Wochenendzeiten', '~Switch'],
            'WeekendStart'      => ['time', 'Einstellung: Wochenende Nacht ab', $this->SettingTime()],
            'WeekendEnd'        => ['time', 'Einstellung: Wochenende Nacht bis', $this->SettingTime()],
            'NightPrewarn'      => ['bool', 'Einstellung: Hinweis 5 min vor Nacht', '~Switch'],
            'ExitDelay'         => ['int', 'Einstellung: Ausgangsverzögerung', $this->SettingSlider(0, 600, 5, ' s', 'clock')],
            'EntryDelay'        => ['int', 'Einstellung: Eingangsverzögerung', $this->SettingSlider(5, 600, 5, ' s', 'clock')],
            'ArrivalWindow'     => ['int', 'Einstellung: Ankunftsfenster WLAN', $this->SettingSlider(1, 60, 1, ' min', 'clock')],
            'AlarmDuration'     => ['int', 'Einstellung: Alarmdauer', $this->SettingSlider(10, 1800, 10, ' s', 'clock')],
            'OpenWindowWait'    => ['int', 'Einstellung: Fenster offen, scharf nach', $this->SettingSlider(0, 60, 1, ' min', 'clock')],
            'ShutterThreshold'  => ['int', 'Einstellung: Rollladen unten bis', $this->SettingSlider(0, 100, 1, ' %')],
            'MaxFalseTriggers'  => ['int', 'Einstellung: Sperre nach Auslösungen', $this->SettingSlider(0, 10, 1, '')],
            'HintLightEnabled'  => ['bool', 'Einstellung: Hinweislicht', '~Switch'],
            'AlarmAllLights'    => ['bool', 'Einstellung: bei Alarm alle Lichter an', '~Switch'],
            'MonitorSabotage'   => ['bool', 'Einstellung: Sabotage überwachen', '~Switch'],
            'MonitorBattery'    => ['bool', 'Einstellung: Batterie überwachen', '~Switch'],
            'MonitorUnreach'    => ['bool', 'Einstellung: Funkverbindung überwachen', '~Switch'],
            'WarnOnArm'         => ['bool', 'Einstellung: Warnung bei Störung beim Scharfschalten', '~Switch'],
            'SabotageAlwaysAlarm' => ['bool', 'Einstellung: Sabotage löst auch unscharf Alarm aus', '~Switch'],
            'LogSize'           => ['int', 'Einstellung: Protokoll Einträge', $this->SettingSlider(10, 200, 10, '')],
            'LogDetails'        => ['bool', 'Einstellung: Protokoll mit Details', '~Switch'],
            'NotifyInfo'        => ['bool', 'Einstellung: Hinweise senden', '~Switch'],
            'UsePush'           => ['bool', 'Einstellung: Push an die App', '~Switch'],
            'UseTelegram'       => ['bool', 'Einstellung: Telegram', '~Switch'],
            'UsePushover'       => ['bool', 'Einstellung: Pushover', '~Switch'],
            'AnnounceEnabled'   => ['bool', 'Einstellung: Alexa-Ansagen', '~Switch'],
            'AnnounceVolume'    => ['int', 'Einstellung: Ansage Lautstärke', $this->SettingSlider(0, 100, 5, ' %')],
            'AnnounceAlarmVolume' => ['int', 'Einstellung: Ansage Lautstärke bei Alarm', $this->SettingSlider(0, 100, 5, ' %')],
            'AnnounceRestore'   => ['int', 'Einstellung: Lautstärke zurück nach', $this->SettingSlider(0, 300, 5, ' s', 'clock')],
            'AnnounceScheduled' => ['bool', 'Einstellung: Ansage auch bei Nacht-Zeitplan', '~Switch'],
            'AnnounceExit'      => ['bool', 'Einstellung: Ansage Ausgangsverzögerung', '~Switch'],
            'AnnounceArmed'     => ['bool', 'Einstellung: Ansage scharf / Moduswechsel', '~Switch'],
            'AnnounceDisarmed'  => ['bool', 'Einstellung: Ansage unscharf', '~Switch'],
            'AnnounceOpen'      => ['bool', 'Einstellung: Ansage offene Fenster', '~Switch'],
            'AnnounceEntry'     => ['bool', 'Einstellung: Ansage Bitte entschärfen', '~Switch'],
            'AnnounceAlarm'     => ['bool', 'Einstellung: Ansage Alarm', '~Switch'],
            'TextExit'          => ['string', 'Text: Ausgangsverzögerung', ''],
            'TextArmed'         => ['string', 'Text: scharf / Moduswechsel', ''],
            'TextDisarmed'      => ['string', 'Text: unscharf', ''],
            'TextOpen'          => ['string', 'Text: offene Fenster', ''],
            'TextEntry'         => ['string', 'Text: Bitte entschärfen', ''],
            'TextAlarm'         => ['string', 'Text: Alarm', '']
        ];
    }

    private function OnSettingChanged(string $ident): void
    {
        $this->AddLog('Einstellung geändert: ' . IPS_GetName($this->GetIDForIdent($ident)));
        if (in_array($ident, ['CfgNightStart', 'CfgNightEnd', 'CfgWeekendStart', 'CfgWeekendEnd', 'CfgWeekendSeparate', 'CfgNightAuto'], true)) {
            $this->WriteAttributeBoolean('NightActive', $this->InNight(time()));
        }
        if ($ident === 'CfgAlarmCall' && !$this->Cfg('AlarmCall') && $this->GetValue('Alarmanruf')) {
            $this->SetValue('Alarmanruf', false);
            $this->AddLog('Alarmanruf abgeschaltet');
        }
        if ($ident === 'CfgAlarmCall' && !$this->Cfg('AlarmCall')) {
            $this->StopCallChain('Schalter Alarmanruf aus');
        }
        if ($ident === 'CfgHintLightEnabled' && !$this->Cfg('HintLightEnabled')) {
            $this->StopBlink();
        }
    }
}
