<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/SettingsTrait.php';
require_once __DIR__ . '/../libs/FolderTrait.php';
require_once __DIR__ . '/../libs/EchoTrait.php';
require_once __DIR__ . '/../libs/LockTrait.php';

/**
 * Anwesenheitssimulation nur mit Lichtern.
 *
 * Jedes Licht bekommt zufällige Brenndauern und Pausen innerhalb eines Zeitfensters.
 * Pro Minute wird höchstens ein Licht geschaltet, damit nie zwei Räume gleichzeitig
 * an- oder ausgehen. Im Urlaubsmodus ist das Zeitfenster länger und zufälliger.
 *
 * Optional im selben Zeitfenster: Musik über Alexa (Echo Remote 2) mit zufälligen Spiel- und
 * Pausenzeiten und ab und zu Hundebellen auf einem zufälligen Echo. Statt Alexa kann jeweils
 * ein eigenes Skript aufgerufen werden.
 */
class Anwesenheitssimulation extends IPSModule
{
    use SettingsTrait;
    use FolderTrait;
    use EchoTrait;
    use LockTrait;

    private const MUSIC_TUNEIN = 0;
    private const MUSIC_PRESET = 1;
    private const MUSIC_PLAYLIST = 2;
    private const MUSIC_ROUTINE = 3;
    private const MUSIC_SCRIPT = 4;
    private const BARK_ROUTINE = 0;
    private const BARK_SCRIPT = 1;

    public function Create()
    {
        parent::Create();

        // Darstellung (Ordner, v1.8)
        $this->RegisterPropertyBoolean('UseFolders', true);
        $this->RegisterPropertyBoolean('ShowSettings', true);

        $this->RegisterAttributeString('SettingsSeed', '{}');

        $this->RegisterPropertyString('Lights', '[]');
        $this->RegisterPropertyInteger('StartMode', 1);
        $this->RegisterPropertyString('StartTime', '{"hour":18,"minute":0,"second":0}');
        $this->RegisterPropertyInteger('SunsetVariable', 0);
        $this->RegisterPropertyInteger('DayVariable', 0);
        $this->RegisterPropertyInteger('SunsetOffset', 0);
        $this->RegisterPropertyString('EndTime', '{"hour":23,"minute":15,"second":0}');
        $this->RegisterPropertyInteger('RandomMinutes', 20);
        $this->RegisterPropertyInteger('MinOn', 10);
        $this->RegisterPropertyInteger('MaxOn', 45);
        $this->RegisterPropertyInteger('MinOff', 5);
        $this->RegisterPropertyInteger('MaxOff', 30);
        $this->RegisterPropertyInteger('VacationBefore', 30);
        $this->RegisterPropertyInteger('VacationAfter', 60);
        $this->RegisterPropertyInteger('VacationRandom', 45);

        // Alexa: Musik und Hundebellen
        $this->RegisterPropertyString('EchoDevices', '[]');
        $this->RegisterPropertyBoolean('AudioVacationOnly', false);
        $this->RegisterPropertyBoolean('MusicEnabled', false);
        $this->RegisterPropertyInteger('MusicType', self::MUSIC_TUNEIN);
        $this->RegisterPropertyString('MusicValue', '');
        $this->RegisterPropertyInteger('MusicScript', 0);
        $this->RegisterPropertyInteger('MusicVolume', 25);
        $this->RegisterPropertyInteger('MusicMinOn', 20);
        $this->RegisterPropertyInteger('MusicMaxOn', 60);
        $this->RegisterPropertyInteger('MusicMinOff', 15);
        $this->RegisterPropertyInteger('MusicMaxOff', 60);
        $this->RegisterPropertyBoolean('BarkEnabled', false);
        $this->RegisterPropertyInteger('BarkType', self::BARK_ROUTINE);
        $this->RegisterPropertyString('BarkValue', 'Hund bellen');
        $this->RegisterPropertyInteger('BarkScript', 0);
        $this->RegisterPropertyInteger('BarkVolume', 50);
        $this->RegisterPropertyInteger('BarkMinGap', 20);
        $this->RegisterPropertyInteger('BarkMaxGap', 75);

        $this->RegisterAttributeString('Plan', '{}');
        $this->RegisterAttributeString('LightState', '{}');
        $this->RegisterAttributeBoolean('AlarmLights', false);
        $this->RegisterAttributeString('AudioState', '{}');
        $this->RegisterAttributeString('EchoRestore', '{}');
        $this->RegisterAttributeString('FolderLayout', '');
        $this->RegisterAttributeString('TestMusic', '{}');

        if (!IPS_VariableProfileExists('ASIM.Minuten')) {
            IPS_CreateVariableProfile('ASIM.Minuten', VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileText('ASIM.Minuten', '', ' min');
        }
        if (!IPS_VariableProfileExists('ASIM.Beginn')) {
            IPS_CreateVariableProfile('ASIM.Beginn', VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileAssociation('ASIM.Beginn', 0, 'Feste Uhrzeit', 'Clock', -1);
            IPS_SetVariableProfileAssociation('ASIM.Beginn', 1, 'Sonnenuntergang', 'Sun', -1);
        }
        IPS_SetVariableProfileAssociation('ASIM.Beginn', 2, 'Bei Dunkelheit (Tag-Variable)', 'Moon', -1);
        if (!IPS_VariableProfileExists('ASIM.Prozent')) {
            IPS_CreateVariableProfile('ASIM.Prozent', VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileText('ASIM.Prozent', '', ' %');
            IPS_SetVariableProfileValues('ASIM.Prozent', 0, 100, 5);
        }
        if (!IPS_VariableProfileExists('ASIM.MusikArt')) {
            IPS_CreateVariableProfile('ASIM.MusikArt', VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileAssociation('ASIM.MusikArt', self::MUSIC_TUNEIN, 'TuneIn-Sender', 'Music', -1);
            IPS_SetVariableProfileAssociation('ASIM.MusikArt', self::MUSIC_PRESET, 'TuneIn-Favorit Nr.', 'Music', -1);
            IPS_SetVariableProfileAssociation('ASIM.MusikArt', self::MUSIC_PLAYLIST, 'Amazon-Playlist (ASIN)', 'Music', -1);
            IPS_SetVariableProfileAssociation('ASIM.MusikArt', self::MUSIC_ROUTINE, 'Alexa-Routine', 'Speaker', -1);
            IPS_SetVariableProfileAssociation('ASIM.MusikArt', self::MUSIC_SCRIPT, 'Eigenes Skript', 'Script', -1);
        }
        if (!IPS_VariableProfileExists('ASIM.BellenArt')) {
            IPS_CreateVariableProfile('ASIM.BellenArt', VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileAssociation('ASIM.BellenArt', self::BARK_ROUTINE, 'Alexa-Routine', 'Speaker', -1);
            IPS_SetVariableProfileAssociation('ASIM.BellenArt', self::BARK_SCRIPT, 'Eigenes Skript', 'Script', -1);
        }
        $this->RegisterVariableBoolean('Aktiv', 'Simulation aktiv', '~Switch', 10);
        $this->EnableAction('Aktiv');
        $this->RegisterVariableBoolean('Urlaub', 'Urlaubsmodus', '~Switch', 20);
        $this->EnableAction('Urlaub');
        $this->RegisterVariableString('Status', 'Status', '', 30);

        $this->RegisterTimer('Tick', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Tick\', 0);');
        $this->RegisterTimer('FormSync', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'T_FormSync\', 0);');
        $this->RegisterTimer('EchoRestore', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'EchoRestore\', 0);');
        $this->RegisterTimer('TestMusicStop', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'TestMusicStop\', 0);');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        // Ab v1.8: Einstellungen liegen in Ordnern; zum Aktualisieren kurz zurückholen (IDs bleiben).
        // Ab v1.9.5 nur, wenn sich der Aufbau geändert hat.
        $ready = IPS_GetKernelRunlevel() === KR_READY;
        $lib = json_decode((string) @file_get_contents(__DIR__ . '/../library.json'), true);
        $layout = [$this->ReadPropertyBoolean('UseFolders'), $this->ReadPropertyBoolean('ShowSettings'), (string) ($lib['version'] ?? '') . '.' . (string) ($lib['build'] ?? '')];
        $rearrange = $ready && $this->FolderLayoutNeedsUpdate($layout);
        if ($rearrange) {
            $this->GatherFromFolders();
        }
        $this->MaintainSettings(300);
        if ($rearrange) {
            $this->ArrangeFolders($this->ReadPropertyBoolean('UseFolders'), $this->ReadPropertyBoolean('ShowSettings'));
            $this->FolderLayoutDone($layout);
        }
        $this->WriteAttributeString('Plan', '{}');
        if (count($this->GetLights()) === 0) {
            $this->SetStatus(201);
        } else {
            $this->SetStatus(102);
        }
        $this->SetTimerInterval('Tick', $this->GetVar('Aktiv') ? 60 * 1000 : 0);
    }

    /** ApplyChanges würfelt den Lichterplan neu, deshalb erst nach der Simulation übernehmen. */
    protected function FormSyncBusy(): bool
    {
        return (bool) $this->GetVar('Aktiv');
    }

    public function RequestAction($Ident, $Value)
    {
        if ($Ident === 'T_FormSync') {
            // Ruft ApplyChanges auf, daher ohne Sperre (ab v2.0.7).
            $this->OnFormSync();
            return;
        }
        // Ab v1.9.5 gesperrt: Minutentakt, Start/Stop von der Alarmzentrale und Bedienung laufen sonst gleichzeitig.
        $this->WithLock('Simulation', function () use ($Ident, $Value) {
            $this->HandleRequest((string) $Ident, $Value);
        });
    }

    private function HandleRequest(string $Ident, $Value): void
    {
        switch ($Ident) {
            case 'TestMusicStop':
                $this->SetTimerInterval('TestMusicStop', 0);
                $this->StopMusic(json_decode($this->ReadAttributeString('TestMusic'), true) ?: []);
                $this->WriteAttributeString('TestMusic', '{}');
                break;
            case 'Aktiv':
                if ($Value) {
                    $this->Start($this->GetVar('Urlaub'));
                } else {
                    $this->Stop();
                }
                break;
            case 'Urlaub':
                $this->SetVar('Urlaub', (bool) $Value);
                $this->WriteAttributeString('Plan', '{}');
                break;
            case 'Tick':
                $this->Tick();
                break;
            case 'EchoRestore':
                $this->EchoRestoreVolumes();
                break;
            default:
                if (!$this->HandleSettingAction($Ident, $Value)) {
                    throw new Exception('Ungültiger Ident: ' . $Ident);
                }
                $this->OnSettingChanged($Ident);
        }
    }

    public function Start(bool $Vacation): bool
    {
        return $this->WithLock('Simulation', fn () => $this->DoStart($Vacation));
    }

    private function DoStart(bool $Vacation): bool
    {
        if (!$this->GetVar('Aktiv') || $this->GetVar('Urlaub') !== $Vacation) {
            $this->ToAlarm('Anwesenheitssimulation an' . ($Vacation ? ' (Urlaub)' : ''));
        }
        $this->SetVar('Aktiv', true);
        $this->SetVar('Urlaub', $Vacation);
        $this->WriteAttributeString('Plan', '{}');
        $this->SetTimerInterval('Tick', 60 * 1000);
        $this->Tick();
        return true;
    }

    public function Stop(): bool
    {
        return $this->WithLock('Simulation', fn () => $this->DoStop());
    }

    private function DoStop(): bool
    {
        if ($this->GetVar('Aktiv')) {
            $this->ToAlarm('Anwesenheitssimulation aus');
        }
        $this->SetVar('Aktiv', false);
        $this->SetTimerInterval('Tick', 0);
        $this->AllOwnLightsOff();
        $this->StopAudio();
        $this->EchoRestoreVolumes();
        $this->WriteAttributeString('Plan', '{}');
        $this->SetVar('Status', 'Aus');
        return true;
    }

    /** An/Aus ins Protokoll der Alarmzentrale, die diese Simulation nutzt. */
    private function ToAlarm(string $text): void
    {
        if (!function_exists('ALARM_LogEvent')) {
            return;
        }
        foreach (IPS_GetInstanceListByModuleID('{C84C57CF-6DD8-43D0-9B4E-DDB2B2D12434}') as $id) {
            try {
                if ((int) @IPS_GetProperty($id, 'SimulationInstance') === $this->InstanceID) {
                    ALARM_LogEvent($id, $text, 'simulation');
                }
            } catch (Throwable $e) {
                $this->SendDebug('Protokoll', $e->getMessage(), 0);
            }
        }
    }

    /** Bei Alarm: alle Lichter der Liste einschalten. */
    public function AllLightsOn(): bool
    {
        return $this->WithLock('Simulation', fn () => $this->DoAllLightsOn());
    }

    private function DoAllLightsOn(): bool
    {
        $this->WriteAttributeBoolean('AlarmLights', true);
        $this->StopAudio();
        foreach ($this->GetLights() as $vid) {
            $this->Switch($vid, true);
        }
        $this->SetVar('Status', 'Alarm: alle Lichter an');
        return true;
    }

    /** Nach dem Alarm: Lichter wieder ausschalten, die Simulation läuft danach normal weiter. */
    public function RestoreLights(): bool
    {
        return $this->WithLock('Simulation', fn () => $this->DoRestoreLights());
    }

    private function DoRestoreLights(): bool
    {
        if (!$this->ReadAttributeBoolean('AlarmLights')) {
            return true;
        }
        $this->WriteAttributeBoolean('AlarmLights', false);
        foreach ($this->GetLights() as $vid) {
            $this->Switch($vid, false);
        }
        $this->WriteAttributeString('LightState', '{}');
        $this->WriteAttributeString('Plan', '{}');
        if ($this->GetVar('Aktiv')) {
            $this->Tick();
        }
        return true;
    }

    /**
     * Formular-Knopf: Musik 30 Sekunden lang testen (mit der eingestellten Lautstärke).
     * Ab v1.9.5 stoppt ein Timer die Musik, die Konsole wartet nicht mehr 30 Sekunden.
     */
    public function TestMusic(): bool
    {
        $device = $this->RandomDevice('Music');
        if ($device === 0 && $this->Cfg('MusicType') !== self::MUSIC_SCRIPT) {
            echo 'Kein Echo-Gerät mit Haken "Musik" eingetragen.';
            return false;
        }
        $audio = ['device' => $device, 'type' => $this->Cfg('MusicType'), 'previousVolume' => $this->EchoCurrentVolume($device)];
        $ok = $this->StartMusic($device);
        $this->WriteAttributeString('TestMusic', json_encode($audio));
        $this->SetTimerInterval('TestMusicStop', 30 * 1000);
        echo $ok ? 'Musik läuft, stoppt in 30 Sekunden.' : 'Musik konnte nicht gestartet werden (Meldungen-Log prüfen).';
        return $ok;
    }

    /** Formular-Knopf: einmal Hundebellen auslösen. */
    public function TestBark(): bool
    {
        return $this->Bark();
    }

    /** Für Tests und das Formular: aktueller Stand von Musik und Bellen. */
    public function GetAudioState(): string
    {
        return $this->ReadAttributeString('AudioState');
    }

    /** Für Tests und das Formular: Plan des Tages als Text. */
    public function GetPlan(): string
    {
        return $this->ReadAttributeString('Plan');
    }

    private function Tick(): void
    {
        if (!$this->GetVar('Aktiv') || $this->ReadAttributeBoolean('AlarmLights')) {
            return;
        }
        $now = time();
        $plan = $this->EnsurePlan($now);
        $states = json_decode($this->ReadAttributeString('LightState'), true) ?: [];
        $lights = $this->GetLights();

        $day = $this->ReadPropertyInteger('DayVariable');
        $isDay = $day > 0 && IPS_VariableExists($day) && (bool) GetValue($day);
        if ($now < $plan['start'] || $now >= $plan['end'] || $isDay) {
            foreach ($lights as $vid) {
                if (!empty($states[$vid]['on'])) {
                    $this->Switch($vid, false);
                    $states[$vid]['on'] = false;
                    break;
                }
            }
            $this->WriteAttributeString('LightState', json_encode($states));
            $this->StopAudio();
            $this->SetVar('Status', $isDay ? 'Wartet, es ist Tag' : sprintf('Wartet, Fenster heute %s bis %s', date('H:i', $plan['start']), date('H:i', $plan['end'])));
            return;
        }

        $factor = $this->GetVar('Urlaub') ? 1.5 : 1.0;
        foreach ($lights as $vid) {
            if (!isset($states[$vid])) {
                $states[$vid] = ['on' => false, 'next' => $now + mt_rand(0, 20) * 60];
            }
        }
        foreach ($lights as $vid) {
            $s = $states[$vid];
            if ($s['next'] <= $now) {
                $on = !$s['on'];
                $this->Switch($vid, $on);
                if ($on) {
                    $minutes = mt_rand($this->Cfg('MinOn'), max($this->Cfg('MinOn'), $this->Cfg('MaxOn')));
                } else {
                    $minutes = mt_rand($this->Cfg('MinOff'), max($this->Cfg('MinOff'), $this->Cfg('MaxOff')));
                }
                $states[$vid] = ['on' => $on, 'next' => $now + (int) round($minutes * $factor * 60)];
                break;
            }
        }
        $this->WriteAttributeString('LightState', json_encode($states));
        $audio = $this->HandleAudio($now, $factor);
        $count = count(array_filter($states, fn ($s) => !empty($s['on'])));
        $this->SetVar('Status', sprintf('Läuft bis %s, %d Licht(er) an', date('H:i', $plan['end']), $count) . $audio);
    }

    // ---------------------------------------------------------------- Alexa: Musik und Hundebellen

    /** Musik und Bellen im laufenden Zeitfenster. Gibt einen kurzen Zusatz für den Status zurück. */
    private function HandleAudio(int $now, float $factor): string
    {
        if ($this->Cfg('AudioVacationOnly') && !$this->GetVar('Urlaub')) {
            $this->StopAudio();
            return '';
        }
        $audio = json_decode($this->ReadAttributeString('AudioState'), true) ?: [];
        $audio += ['music' => false, 'device' => 0, 'nextMusic' => 0, 'nextBark' => 0];
        $text = '';

        $musicPossible = $this->Cfg('MusicEnabled') && ($this->Cfg('MusicType') === self::MUSIC_SCRIPT || count($this->EchoDevices('EchoDevices', 'Music')) > 0);
        if (!$musicPossible) {
            if ($audio['music']) {
                $this->StopMusic($audio);
                $audio['music'] = false;
            }
            $audio['nextMusic'] = 0;
        } else {
            if ($audio['nextMusic'] === 0) {
                // Erster Start im Fenster: nach einer kurzen zufälligen Pause
                $audio['nextMusic'] = $now + mt_rand(1, max(1, $this->Cfg('MusicMinOff'))) * 60;
            }
            if ($now >= $audio['nextMusic']) {
                if ($audio['music']) {
                    $this->StopMusic($audio);
                    $audio['music'] = false;
                    $minutes = mt_rand($this->Cfg('MusicMinOff'), max($this->Cfg('MusicMinOff'), $this->Cfg('MusicMaxOff')));
                } else {
                    $audio['device'] = $this->RandomDevice('Music');
                    $audio['type'] = $this->Cfg('MusicType');
                    $audio['previousVolume'] = $this->EchoCurrentVolume((int) $audio['device']);
                    $audio['music'] = $this->StartMusic((int) $audio['device']);
                    $minutes = mt_rand($this->Cfg('MusicMinOn'), max($this->Cfg('MusicMinOn'), $this->Cfg('MusicMaxOn')));
                }
                $audio['nextMusic'] = $now + max(60, (int) round($minutes * $factor * 60));
            }
            $text .= $audio['music'] ? ', Musik an' : '';
        }

        $barkPossible = $this->Cfg('BarkEnabled') && ($this->Cfg('BarkType') === self::BARK_SCRIPT || count($this->EchoDevices('EchoDevices', 'Bark')) > 0);
        if (!$barkPossible) {
            $audio['nextBark'] = 0;
        } else {
            if ($audio['nextBark'] === 0 || $now >= $audio['nextBark']) {
                if ($audio['nextBark'] !== 0) {
                    $this->Bark((int) ($audio['music'] ? $audio['device'] : 0));
                }
                $gap = mt_rand($this->Cfg('BarkMinGap'), max($this->Cfg('BarkMinGap'), $this->Cfg('BarkMaxGap')));
                $audio['nextBark'] = $now + max(60, $gap * 60);
            }
            $text .= ', Hund ab ' . date('H:i', $audio['nextBark']);
        }

        $this->WriteAttributeString('AudioState', json_encode($audio));
        return $text;
    }

    /** Musik aus (falls sie von uns kam) und Zeiten zurücksetzen. */
    private function StopAudio(): void
    {
        $audio = json_decode($this->ReadAttributeString('AudioState'), true) ?: [];
        if (!empty($audio['music'])) {
            $this->StopMusic($audio);
        }
        $this->WriteAttributeString('AudioState', '{}');
    }

    private function StartMusic(int $device): bool
    {
        $type = $this->Cfg('MusicType');
        $value = $this->Cfg('MusicValue');
        $volume = $this->Cfg('MusicVolume');
        if ($type === self::MUSIC_SCRIPT) {
            return $this->RunUserScript($this->ReadPropertyInteger('MusicScript'), ['ACTION' => 'music_start', 'DEVICE' => $device, 'VALUE' => $value, 'VOLUME' => $volume, 'SENDER' => 'Anwesenheitssimulation']);
        }
        if ($device === 0) {
            return false;
        }
        $this->EchoForgetVolume($device);
        if ($volume > 0) {
            $this->EchoCall('SetVolume', $device, min(100, $volume));
        }
        switch ($type) {
            case self::MUSIC_PRESET:
                return $this->EchoCall('TuneInPreset', $device, (int) $value);
            case self::MUSIC_PLAYLIST:
                return $this->EchoCall('PlayAmazonPrimePlaylist', $device, $value);
            case self::MUSIC_ROUTINE:
                return $this->EchoCall('StartAlexaRoutine', $device, $value);
            default:
                return $this->EchoCall('TuneIn', $device, $value);
        }
    }

    /** $audio: Stand mit device, type und previousVolume aus dem Start. */
    private function StopMusic(array $audio): void
    {
        $device = (int) ($audio['device'] ?? 0);
        if ((int) ($audio['type'] ?? $this->Cfg('MusicType')) === self::MUSIC_SCRIPT) {
            $this->RunUserScript($this->ReadPropertyInteger('MusicScript'), ['ACTION' => 'music_stop', 'DEVICE' => $device, 'VALUE' => $this->Cfg('MusicValue'), 'VOLUME' => 0, 'SENDER' => 'Anwesenheitssimulation']);
            return;
        }
        if ($device === 0) {
            return;
        }
        $this->EchoCall('Pause', $device);
        if (isset($audio['previousVolume']) && $audio['previousVolume'] !== null) {
            $this->EchoCall('SetVolume', $device, (int) $audio['previousVolume']);
        }
    }

    /** Einmal bellen auf einem zufälligen Echo. Läuft auf dem Gerät gerade Musik, bleibt dessen Lautstärke. */
    private function Bark(int $musicDevice = 0): bool
    {
        $value = $this->Cfg('BarkValue');
        $volume = $this->Cfg('BarkVolume');
        $device = $this->RandomDevice('Bark');
        if ($this->Cfg('BarkType') === self::BARK_SCRIPT) {
            return $this->RunUserScript($this->ReadPropertyInteger('BarkScript'), ['ACTION' => 'bark', 'DEVICE' => $device, 'VALUE' => $value, 'VOLUME' => $volume, 'SENDER' => 'Anwesenheitssimulation']);
        }
        if ($device === 0) {
            return false;
        }
        if ($device !== $musicDevice) {
            $this->EchoTempVolume($device, $volume, 30);
        }
        return $this->EchoCall('StartAlexaRoutine', $device, $value);
    }

    private function RandomDevice(string $flag): int
    {
        $devices = $this->EchoDevices('EchoDevices', $flag);
        return count($devices) > 0 ? $devices[mt_rand(0, count($devices) - 1)] : 0;
    }

    private function EnsurePlan(int $now): array
    {
        $plan = json_decode($this->ReadAttributeString('Plan'), true);
        $day = date('Y-m-d', $now);
        if (is_array($plan) && isset($plan['day']) && ($plan['day'] === $day || $now < $plan['end'])) {
            return $plan;
        }
        $vacation = $this->GetVar('Urlaub');
        $random = $this->Cfg($vacation ? 'VacationRandom' : 'RandomMinutes') * 60;
        $midnight = strtotime('today', $now);

        $start = $midnight + $this->Cfg('StartTime');
        if ($this->Cfg('StartMode') === 2) {
            // Bei Dunkelheit: ab Mittag erlaubt, geschaltet wird nur, wenn die Tag-Variable false ist.
            $start = $midnight + 12 * 3600;
        } elseif ($this->Cfg('StartMode') === 1) {
            $sunset = $this->SunsetSeconds();
            if ($sunset !== null) {
                $start = $midnight + $sunset + $this->Cfg('SunsetOffset') * 60;
            }
        }
        $end = $midnight + $this->Cfg('EndTime');
        if ($end <= $start) {
            $end += 86400;
        }
        if ($vacation) {
            $start -= $this->Cfg('VacationBefore') * 60;
            $end += $this->Cfg('VacationAfter') * 60;
        }
        $start += mt_rand(-$random, $random);
        $end += mt_rand(-$random, $random);
        if ($end <= $start + 1800) {
            $end = $start + 1800;
        }
        $plan = ['day' => $day, 'start' => $start, 'end' => $end];
        $this->WriteAttributeString('Plan', json_encode($plan));
        return $plan;
    }

    /**
     * Uhrzeit des Sonnenuntergangs in Sekunden seit Mitternacht, aus deiner Variable:
     * Unix-Timestamp (wie die Standort-Instanz von Symcon) oder Text wie "16:28" bzw. "16:28:00".
     */
    private function SunsetSeconds(): ?int
    {
        $vid = $this->ReadPropertyInteger('SunsetVariable');
        if ($vid <= 0 || !IPS_VariableExists($vid)) {
            return null;
        }
        $value = GetValue($vid);
        if (is_string($value)) {
            if (preg_match('/(\d{1,2})[:.](\d{2})/', $value, $m)) {
                return ((int) $m[1]) * 3600 + ((int) $m[2]) * 60;
            }
            if (!is_numeric($value)) {
                return null;
            }
        }
        $ts = (int) $value;
        if ($ts <= 0) {
            return null;
        }
        if ($ts < 86400) {
            return $ts;
        }
        return ((int) date('G', $ts)) * 3600 + ((int) date('i', $ts)) * 60;
    }

    private function AllOwnLightsOff(): void
    {
        $states = json_decode($this->ReadAttributeString('LightState'), true) ?: [];
        foreach ($states as $vid => $s) {
            if (!empty($s['on'])) {
                $this->Switch((int) $vid, false);
            }
        }
        $this->WriteAttributeString('LightState', '{}');
    }

    private function GetLights(): array
    {
        $list = json_decode($this->ReadPropertyString('Lights'), true);
        $result = [];
        foreach (is_array($list) ? $list : [] as $row) {
            $vid = (int) ($row['VariableID'] ?? 0);
            if ($vid > 0 && IPS_VariableExists($vid)) {
                $result[] = $vid;
            }
        }
        return $result;
    }

    private function Switch(int $vid, bool $on): void
    {
        if (!IPS_VariableExists($vid)) {
            return;
        }
        switch (IPS_GetVariable($vid)['VariableType']) {
            case VARIABLETYPE_BOOLEAN:
                $value = $on;
                break;
            case VARIABLETYPE_INTEGER:
                $value = $on ? 100 : 0;
                break;
            case VARIABLETYPE_FLOAT:
                $value = $on ? 1.0 : 0.0;
                break;
            default:
                return;
        }
        try {
            RequestAction($vid, $value);
        } catch (Throwable $e) {
            $this->LogMessage('Licht ' . $vid . ' konnte nicht geschaltet werden: ' . $e->getMessage(), KL_WARNING);
        }
    }

    // ---------------------------------------------------------------- Ordner (v1.8)

    protected function FolderDefinitions(): array
    {
        return [
            'Einstellungen' => ['Einstellungen', '', 200, 'dummy'],
            'Zeiten' => ['Zeiten', 'Einstellungen', 10, 'dummy'],
            'Lichter' => ['Lichter', 'Einstellungen', 20, 'dummy'],
            'Urlaub' => ['Urlaub', 'Einstellungen', 30, 'dummy'],
            'Musik' => ['Musik', 'Einstellungen', 40, 'dummy'],
            'Hundebellen' => ['Hundebellen', 'Einstellungen', 50, 'dummy']
        ];
    }

    protected function FolderAssignments(): array
    {
        return [
            'CfgStartMode' => 'Zeiten',
            'CfgStartTime' => 'Zeiten',
            'CfgSunsetOffset' => 'Zeiten',
            'CfgEndTime' => 'Zeiten',
            'CfgRandomMinutes' => 'Zeiten',
            'CfgMinOn' => 'Lichter',
            'CfgMaxOn' => 'Lichter',
            'CfgMinOff' => 'Lichter',
            'CfgMaxOff' => 'Lichter',
            'CfgVacationBefore' => 'Urlaub',
            'CfgVacationAfter' => 'Urlaub',
            'CfgVacationRandom' => 'Urlaub',
            'CfgAudioVacationOnly' => 'Urlaub',
            'CfgMusicEnabled' => 'Musik',
            'CfgMusicType' => 'Musik',
            'CfgMusicValue' => 'Musik',
            'CfgMusicVolume' => 'Musik',
            'CfgMusicMinOn' => 'Musik',
            'CfgMusicMaxOn' => 'Musik',
            'CfgMusicMinOff' => 'Musik',
            'CfgMusicMaxOff' => 'Musik',
            'CfgBarkEnabled' => 'Hundebellen',
            'CfgBarkType' => 'Hundebellen',
            'CfgBarkValue' => 'Hundebellen',
            'CfgBarkVolume' => 'Hundebellen',
            'CfgBarkMinGap' => 'Hundebellen',
            'CfgBarkMaxGap' => 'Hundebellen'
        ];
    }

    /** Namen bis v1.7 ("Einstellung: …"); nur unveränderte Namen werden gekürzt. */
    protected function FolderRenames(): array
    {
        return [
            'CfgStartMode' => [['Einstellung: Beginn (0 Uhrzeit, 1 Sonnenuntergang)'], 'Beginn (0 Uhrzeit, 1 Sonnenuntergang)'],
            'CfgStartTime' => [['Einstellung: Beginn Uhrzeit'], 'Beginn Uhrzeit'],
            'CfgSunsetOffset' => [['Einstellung: Versatz zum Sonnenuntergang'], 'Versatz zum Sonnenuntergang'],
            'CfgEndTime' => [['Einstellung: Ende'], 'Ende'],
            'CfgRandomMinutes' => [['Einstellung: Zufall Beginn und Ende (±)'], 'Zufall Beginn und Ende (±)'],
            'CfgMinOn' => [['Einstellung: Licht an mindestens'], 'Licht an mindestens'],
            'CfgMaxOn' => [['Einstellung: Licht an höchstens'], 'Licht an höchstens'],
            'CfgMinOff' => [['Einstellung: Pause mindestens'], 'Pause mindestens'],
            'CfgMaxOff' => [['Einstellung: Pause höchstens'], 'Pause höchstens'],
            'CfgVacationBefore' => [['Einstellung: Urlaub früher beginnen um'], 'Früher beginnen um'],
            'CfgVacationAfter' => [['Einstellung: Urlaub später enden um'], 'Später enden um'],
            'CfgVacationRandom' => [['Einstellung: Urlaub Zufall (±)'], 'Zufall (±)'],
            'CfgAudioVacationOnly' => [['Einstellung: Musik und Hund nur im Urlaub'], 'Musik und Hund nur im Urlaub'],
            'CfgMusicEnabled' => [['Einstellung: Musik über Alexa'], 'Musik über Alexa'],
            'CfgMusicType' => [['Einstellung: Musik Art'], 'Art'],
            'CfgMusicValue' => [['Einstellung: Musik Sender, Playlist oder Routine'], 'Sender, Playlist oder Routine'],
            'CfgMusicVolume' => [['Einstellung: Musik Lautstärke'], 'Lautstärke'],
            'CfgMusicMinOn' => [['Einstellung: Musik an mindestens'], 'An mindestens'],
            'CfgMusicMaxOn' => [['Einstellung: Musik an höchstens'], 'An höchstens'],
            'CfgMusicMinOff' => [['Einstellung: Musik Pause mindestens'], 'Pause mindestens'],
            'CfgMusicMaxOff' => [['Einstellung: Musik Pause höchstens'], 'Pause höchstens'],
            'CfgBarkEnabled' => [['Einstellung: Hundebellen'], 'Hundebellen'],
            'CfgBarkType' => [['Einstellung: Hundebellen Art'], 'Art'],
            'CfgBarkValue' => [['Einstellung: Hundebellen Routine'], 'Routine'],
            'CfgBarkVolume' => [['Einstellung: Hundebellen Lautstärke'], 'Lautstärke'],
            'CfgBarkMinGap' => [['Einstellung: Hundebellen Abstand mindestens'], 'Abstand mindestens'],
            'CfgBarkMaxGap' => [['Einstellung: Hundebellen Abstand höchstens'], 'Abstand höchstens']
        ];
    }

    protected function FolderSettingsKey(): string
    {
        return 'Einstellungen';
    }

    protected function SettingDefinitions(): array
    {
        return [
            'StartMode'      => ['int', 'Beginn (0 Uhrzeit, 1 Sonnenuntergang)', 'ASIM.Beginn'],
            'StartTime'      => ['time', 'Beginn Uhrzeit', $this->SettingTime()],
            'SunsetOffset'   => ['sint', 'Versatz zum Sonnenuntergang', $this->SettingSlider(-180, 180, 5, ' min', 'clock')],
            'EndTime'        => ['time', 'Ende', $this->SettingTime()],
            'RandomMinutes'  => ['int', 'Zufall Beginn und Ende (±)', $this->SettingSlider(0, 120, 1, ' min', 'clock')],
            'MinOn'          => ['int', 'Licht an mindestens', $this->SettingSlider(1, 240, 1, ' min', 'clock')],
            'MaxOn'          => ['int', 'Licht an höchstens', $this->SettingSlider(1, 240, 1, ' min', 'clock')],
            'MinOff'         => ['int', 'Pause mindestens', $this->SettingSlider(1, 240, 1, ' min', 'clock')],
            'MaxOff'         => ['int', 'Pause höchstens', $this->SettingSlider(1, 240, 1, ' min', 'clock')],
            'VacationBefore' => ['int', 'Früher beginnen um', $this->SettingSlider(0, 240, 5, ' min', 'clock')],
            'VacationAfter'  => ['int', 'Später enden um', $this->SettingSlider(0, 240, 5, ' min', 'clock')],
            'VacationRandom' => ['int', 'Zufall (±)', $this->SettingSlider(0, 120, 1, ' min', 'clock')],
            'AudioVacationOnly' => ['bool', 'Musik und Hund nur im Urlaub', '~Switch'],
            'MusicEnabled'   => ['bool', 'Musik über Alexa', '~Switch'],
            'MusicType'      => ['int', 'Art', 'ASIM.MusikArt'],
            'MusicValue'     => ['string', 'Sender, Playlist oder Routine', ''],
            'MusicVolume'    => ['int', 'Lautstärke', $this->SettingSlider(0, 100, 5, ' %')],
            'MusicMinOn'     => ['int', 'An mindestens', $this->SettingSlider(1, 240, 1, ' min', 'clock')],
            'MusicMaxOn'     => ['int', 'An höchstens', $this->SettingSlider(1, 240, 1, ' min', 'clock')],
            'MusicMinOff'    => ['int', 'Pause mindestens', $this->SettingSlider(1, 240, 1, ' min', 'clock')],
            'MusicMaxOff'    => ['int', 'Pause höchstens', $this->SettingSlider(1, 240, 1, ' min', 'clock')],
            'BarkEnabled'    => ['bool', 'Hundebellen', '~Switch'],
            'BarkType'       => ['int', 'Art', 'ASIM.BellenArt'],
            'BarkValue'      => ['string', 'Routine', ''],
            'BarkVolume'     => ['int', 'Lautstärke', $this->SettingSlider(0, 100, 5, ' %')],
            'BarkMinGap'     => ['int', 'Abstand mindestens', $this->SettingSlider(1, 240, 1, ' min', 'clock')],
            'BarkMaxGap'     => ['int', 'Abstand höchstens', $this->SettingSlider(1, 240, 1, ' min', 'clock')]
        ];
    }

    private function OnSettingChanged(string $ident): void
    {
        if (strpos($ident, 'CfgMusic') === 0 || strpos($ident, 'CfgBark') === 0 || $ident === 'CfgAudioVacationOnly') {
            // Musik/Bellen-Einstellung: Lichtplan bleibt, laufende Musik wird beim nächsten Tick neu bewertet
            if (in_array($ident, ['CfgMusicEnabled', 'CfgMusicType', 'CfgMusicValue', 'CfgAudioVacationOnly'], true)) {
                $this->StopAudio();
            }
            return;
        }
        $this->WriteAttributeString('Plan', '{}');
    }
}
