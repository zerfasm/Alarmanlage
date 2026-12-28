<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/SettingsTrait.php';
require_once __DIR__ . '/../libs/FolderTrait.php';
require_once __DIR__ . '/../libs/LockTrait.php';
require_once __DIR__ . '/../libs/CertTrait.php';

/**
 * Alarmkamera: schickt Kamerabilder per Telegram.
 *
 * Die Alarmzentrale meldet Ereignisse (Alarm, Haustür im Modus Abwesend/Urlaub) mit dem
 * Kamera-Preset des Melders. Bei einer Hikvision-PTZ-Kamera fährt das Modul zuerst das Preset
 * an (ISAPI), wartet kurz und schickt dann eine Bilderserie an die Telegram-Chats.
 * Andere Kameras gehen über eine Snapshot-URL oder ein Medienobjekt (ohne Schwenken).
 * Mit der Variable "Kamera aktiv" lässt sich alles ein- und ausschalten.
 * Ab v1.5 meldet die Instanz "Klingel" das Klingeln (FRITZ!Box-Anrufmonitor), dann kommen ebenfalls Bilder.
 */
class Kamera extends IPSModule
{
    use SettingsTrait;
    use FolderTrait;
    use LockTrait;
    use CertTrait;

    public function Create()
    {
        parent::Create();

        // Darstellung (Ordner, v1.8)
        $this->RegisterPropertyBoolean('UseFolders', true);
        // Ab v1.9.21 bei neuen Instanzen aus: Einstellungen gehören in die Konsole.
        $this->RegisterPropertyBoolean('ShowSettings', false);

        $this->RegisterAttributeString('SettingsSeed', '{}');
        $this->RegisterAttributeString('Job', '{}');
        $this->RegisterAttributeString('QueuedJob', '{}');
        $this->RegisterAttributeString('FolderLayout', '');
        $this->RegisterAttributeString('ArchiveJob', '{}');
        $this->RegisterAttributeString('BellArchiveJob', '{}');
        $this->RegisterAttributeString('LastCleanup', '');
        $this->RegisterAttributeString('CertPins', '{}');
        $this->RegisterAttributeBoolean('Initialized', false);

        // Kamera
        $this->RegisterPropertyString('Host', '');
        $this->RegisterPropertyInteger('Channel', 1);
        $this->RegisterPropertyString('User', '');
        $this->RegisterPropertyString('Password', '');
        $this->RegisterPropertyString('SnapshotURL', '');
        $this->RegisterPropertyInteger('Media', 0);
        $this->RegisterPropertyInteger('PtzWait', 3);
        $this->RegisterPropertyInteger('HomePreset', 0);

        // Telegram (leer = Zugangsdaten der Alarmzentrale verwenden)
        $this->RegisterPropertyString('TelegramToken', '');
        $this->RegisterPropertyString('TelegramChatIDs', '');

        // Einstellungen (auch als Variablen)
        $this->RegisterPropertyBoolean('OnAlarm', true);
        $this->RegisterPropertyBoolean('OnDoor', true);
        $this->RegisterPropertyBoolean('OnBell', true);
        $this->RegisterPropertyInteger('BellPreset', 0);
        $this->RegisterPropertyInteger('BellCount', 3);
        $this->RegisterPropertyInteger('BellInterval', 3);

        // Bilder im Ordner ablegen (bei jedem Öffnen der Haustür)
        $this->RegisterPropertyBoolean('ArchiveEnabled', false);
        $this->RegisterPropertyString('ArchiveDir', 'D:\\Pictures\\Cams\\Eingang_EG\\');
        $this->RegisterPropertyString('ArchiveFolderFormat', 'Y-m-d');
        $this->RegisterPropertyInteger('ArchiveCount', 3);
        $this->RegisterPropertyInteger('ArchiveInterval', 2);
        $this->RegisterPropertyInteger('ArchiveKeepDays', 3);
        $this->RegisterAttributeBoolean('KeepDaysChecked', false);
        $this->RegisterPropertyBoolean('BellArchiveEnabled', false);
        $this->RegisterPropertyString('BellArchiveDir', 'D:\\Pictures\\Cams\\Klingel\\');
        $this->RegisterPropertyInteger('BellArchiveCount', 3);
        $this->RegisterPropertyInteger('BellArchiveInterval', 2);
        $this->RegisterPropertyInteger('Count', 3);
        $this->RegisterPropertyInteger('Interval', 5);

        $this->RegisterVariableBoolean('Aktiv', 'Kamera aktiv', '~Switch', 10);
        $this->EnableAction('Aktiv');
        $this->RegisterVariableString('Status', 'Status', '', 20);
        $this->RegisterVariableString('LetztesArchivbild', 'Letztes abgelegtes Bild', '', 30);

        $this->RegisterTimer('Snapshot', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Snapshot\', 0);');
        $this->RegisterTimer('Archive', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Archive\', 0);');
        $this->RegisterTimer('ConsoleSettings', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'T_ConsoleSettings\', 0);');
        $this->RegisterTimer('BellArchive', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'BellArchive\', 0);');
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
        $this->KeepArchiveOnUpdate();
        $this->MaintainSettings(300);
        if ($rearrange) {
            $this->ArrangeFolders($this->ReadPropertyBoolean('UseFolders'), $this->ReadPropertyBoolean('ShowSettings'));
            $this->FolderLayoutDone($layout);
        }
        $this->MigrateConsoleSettings();
        // Ab v1.9.5: Nach einem Neustart laufende Bilderserien fortsetzen.
        foreach (['Job' => 'Snapshot', 'ArchiveJob' => 'Archive', 'BellArchiveJob' => 'BellArchive'] as $attribute => $timer) {
            $job = json_decode($this->ReadAttributeString($attribute), true) ?: [];
            if ((int) ($job['left'] ?? 0) > 0 && $this->GetTimerInterval($timer) === 0) {
                $this->SetTimerInterval($timer, 1000);
            }
        }
        if (!$this->ReadAttributeBoolean('Initialized')) {
            // Neue Instanz: Kamera ist aktiv, bis du sie ausschaltest.
            $this->WriteAttributeBoolean('Initialized', true);
            $this->SetVar('Aktiv', true);
        }
        $this->SetStatus($this->CameraConfigured() ? 102 : 104);
        if ($ready) {
            $this->WarnSharedArchive();
        }
    }

    /**
     * Ab v1.9.21 gilt für neue Kameras "3 Tage behalten" statt "nie löschen". Eine vorhandene Kamera behält beim
     * Update ihren bisherigen Wert, sonst würde die neue Vorgabe ungefragt ältere Bilder löschen.
     */
    private function KeepArchiveOnUpdate(): void
    {
        if ($this->ReadAttributeBoolean('KeepDaysChecked')) {
            return;
        }
        $this->WriteAttributeBoolean('KeepDaysChecked', true);
        $seed = json_decode($this->ReadAttributeString('SettingsSeed'), true) ?: [];
        if (!array_key_exists('ArchiveKeepDays', $seed)) {
            return; // neue Instanz
        }
        // Formularwert als übernommen merken: Die Variable bleibt, wie sie ist.
        $seed['ArchiveKeepDays'] = $this->ReadPropertyInteger('ArchiveKeepDays');
        $this->WriteAttributeString('SettingsSeed', json_encode($seed));
        if ($this->Cfg('ArchiveKeepDays') === 0) {
            $this->LogMessage('Abgelegte Bilder werden weiterhin nie gelöscht. Empfohlen sind wenige Tage: Einstellung „Bilder behalten“. Achtung: Ältere Tagesordner werden dann gelöscht.', KL_NOTIFY);
        }
    }

    private function KeepText(): string
    {
        $days = $this->Cfg('ArchiveKeepDays');
        return ($days > 0
            ? 'Zurzeit gilt: Tagesordner werden nach ' . $days . ' Tagen gelöscht.'
            : 'Zurzeit gilt: Bilder werden NIE gelöscht. Bilder von Besuchern solltest du nur so lange behalten, wie du sie brauchst.')
            . ' Verkürzt du die Zeit, werden ältere Tagesordner beim nächsten Bild gelöscht. Sichere vorher, was du behalten willst.';
    }

    public function GetConfigurationForm()
    {
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        $texts = ['%CERT%' => $this->ConnectionText(), '%KEEP%' => $this->KeepText()];
        array_walk_recursive($form, function (&$value) use ($texts) {
            if (is_string($value) && isset($texts[$value])) {
                $value = $texts[$value];
            }
        });
        return json_encode($form);
    }

    /** Zertifikat der Kamera lesen und seinen Fingerabdruck speichern (Knopf im Formular, nur bei https). */
    public function SaveCertificate(): string
    {
        $text = $this->StoreCertificates($this->CameraUrls());
        $this->ReloadForm();
        return $text;
    }

    /** Gespeicherten Fingerabdruck löschen: Das Zertifikat wird dann nicht mehr geprüft. */
    public function RemoveCertificate(): string
    {
        $this->WriteAttributeString('CertPins', '{}');
        $this->ReloadForm();
        return 'Fingerabdruck gelöscht. Das Zertifikat wird nicht mehr geprüft.';
    }

    /** Adressen, zu denen dieses Modul Verbindungen zur Kamera aufbaut. */
    private function CameraUrls(): array
    {
        return array_values(array_filter([$this->Base(), trim($this->ReadPropertyString('SnapshotURL'))]));
    }

    /** Hinweis im Formular zur Verbindung mit der Kamera. */
    private function ConnectionText(): string
    {
        $urls = $this->CameraUrls();
        if (count($urls) === 0) {
            return 'Tipp: Kann die Kamera https, trag die Adresse mit https:// ein und drücke „Fingerabdruck speichern“.';
        }
        $text = $this->CertText($urls);
        foreach ($urls as $url) {
            if ($this->CertHost($url) === '') {
                $text .= ($text !== '' ? "\n\n" : '') . 'Verbindung ohne https: Bilder laufen unverschlüsselt durchs Heimnetz. Das Passwort wird nur mit Digest-Anmeldung benutzt, nie im Klartext (Basic). Kann die Kamera https, trag die Adresse mit https:// ein und drücke „Fingerabdruck speichern“.';
                break;
            }
        }
        return $text;
    }

    /**
     * Ab v1.9.6, zwei Wohnungen mit je eigener Kamera: Legen beide in denselben Bildordner ab, mischen sich
     * die Bilder, und "Bilder behalten" der einen räumt auch die der anderen auf. Nur ein Hinweis.
     */
    private function WarnSharedArchive(): void
    {
        $mine = [];
        foreach (['door' => 'ArchiveEnabled', 'bell' => 'BellArchiveEnabled'] as $kind => $switch) {
            if ($this->Cfg($switch) && $this->BaseDir($kind) !== '') {
                $mine[] = mb_strtolower($this->BaseDir($kind));
            }
        }
        foreach (IPS_GetInstanceListByModuleID('{9E3B6C41-7A2D-4F58-B1C3-5D8E2A7F0B64}') as $id) {
            if ($id === $this->InstanceID) {
                continue;
            }
            foreach (['ArchiveDir', 'BellArchiveDir'] as $prop) {
                try {
                    $dir = mb_strtolower(rtrim(trim((string) @IPS_GetProperty($id, $prop)), '\\/'));
                } catch (Throwable $e) {
                    $dir = '';
                }
                if ($dir !== '' && in_array($dir, $mine, true)) {
                    $this->LogMessage('Bildordner ' . $dir . ' wird auch von Kamera ' . IPS_GetName($id) . ' (#' . $id . ') benutzt. Für jede Wohnung einen eigenen Ordner eintragen, z. B. …\\Eingang_KG\\', KL_WARNING);
                }
            }
        }
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'Aktiv':
                $this->SetVar('Aktiv', (bool) $Value);
                if (!$Value) {
                    // Ab v1.9.5 stoppen auch wartende Serien und die Ablage im Ordner.
                    $this->WithLock('Kamera', function () {
                        foreach (['Snapshot', 'Archive', 'BellArchive'] as $timer) {
                            $this->SetTimerInterval($timer, 0);
                        }
                        $this->WriteAttributeString('Job', '{"done":true}');
                        $this->WriteAttributeString('QueuedJob', '{}');
                        $this->WriteAttributeString('ArchiveJob', '{}');
                        $this->WriteAttributeString('BellArchiveJob', '{}');
                    });
                }
                $this->SetVar('Status', $Value ? 'aktiv' : 'ausgeschaltet');
                break;
            case 'T_ConsoleSettings':
                $this->OnConsoleSettings();
                break;
            case 'Snapshot':
                $this->OnSnapshot();
                break;
            case 'Archive':
                $this->OnArchive('door');
                break;
            case 'BellArchive':
                $this->OnArchive('bell');
                break;
            default:
                if (!$this->HandleSettingAction($Ident, $Value)) {
                    throw new Exception('Ungültiger Ident: ' . $Ident);
                }
        }
    }

    // ---------------------------------------------------------------- öffentliche Funktionen

    /**
     * Ab v1.9.22: Alarmzentrale, die diese Kamera eingetragen hat, aber auf "Extern" steht. Dann macht dieses Modul
     * nichts von selbst (keine Bilder, kein Schwenk). 0 = normaler Betrieb, auch wenn eine zweite Alarmzentrale "Intern" nutzt.
     */
    private function ExternalAlarm(): int
    {
        if (!function_exists('ALARM_CameraExternal')) {
            return 0;
        }
        $external = 0;
        foreach (IPS_GetInstanceListByModuleID('{C84C57CF-6DD8-43D0-9B4E-DDB2B2D12434}') as $id) {
            try {
                if ((int) @IPS_GetProperty($id, 'CameraInstance') !== $this->InstanceID) {
                    continue;
                }
                if (!ALARM_CameraExternal($id)) {
                    return 0;
                }
                $external = $id;
            } catch (Throwable $e) {
                $this->SendDebug('Kamera', $e->getMessage(), 0);
            }
        }
        return $external;
    }

    /**
     * Von der Alarmzentrale: Ereignis "alarm" oder "door". Startet eine Bilderserie, wenn die Kamera
     * aktiv und das Ereignis eingeschaltet ist. $Source = Alarmzentrale (für Telegram-Daten und Protokoll).
     */
    public function Event(string $Kind, string $Caption, int $Preset, int $Source): bool
    {
        if ($Kind === 'archive') {
            $this->SendDebug('Haustür', 'Meldung von der Alarmzentrale: ' . $Caption, 0);
        }
        if (!$this->GetVar('Aktiv')) {
            $this->SendDebug('Ereignis ' . $Kind, 'ignoriert: Kamera ausgeschaltet (Schalter "Kamera aktiv")', 0);
            if ($Kind === 'alarm') {
                $this->Report($Source, 'Keine Kamerabilder: Kamera ist ausgeschaltet (Schalter "Kamera aktiv")', 'info');
            }
            return false;
        }
        if ($Kind === 'archive') {
            return $this->StartArchive('door', $Preset);
        }
        if (($Kind === 'alarm' && !$this->Cfg('OnAlarm')) || ($Kind === 'door' && !$this->Cfg('OnDoor'))) {
            return false;
        }
        return $this->StartSeries($Caption, $Preset, $Source, 0, 0, $Kind === 'alarm' ? 2 : 1);
    }

    /** Von der Klingel-Instanz: Bilder schicken, wenn jemand klingelt (unabhängig vom Modus der Alarmanlage). */
    public function Doorbell(): bool
    {
        return $this->DoorbellText('Es klingelt an der Haustür, ' . date('H:i'));
    }

    /** Wie Doorbell, aber mit eigenem Text als Bildunterschrift (z. B. "Klingel Max"). */
    public function DoorbellText(string $Text): bool
    {
        $alarm = $this->ExternalAlarm();
        if ($alarm > 0 && function_exists('ALARM_Doorbell')) {
            return (bool) ALARM_Doorbell($alarm, $Text);
        }
        if (!$this->GetVar('Aktiv')) {
            return false;
        }
        // Im Ordner ablegen (Beweissicherung) und per Telegram schicken laufen unabhängig voneinander.
        $saved = $this->StartArchive('bell', $this->ReadPropertyInteger('BellPreset'));
        if (!$this->Cfg('OnBell')) {
            return $saved;
        }
        return $this->StartSeries($Text, $this->ReadPropertyInteger('BellPreset'), 0, $this->Cfg('BellCount'), $this->Cfg('BellInterval')) || $saved;
    }

    /** Für eigene Skripte: Bilderserie mit Bildunterschrift, optional nach dem Anfahren eines Presets. */
    public function Capture(string $Caption, int $Preset): bool
    {
        if (!$this->GetVar('Aktiv')) {
            return false;
        }
        return $this->StartSeries($Caption, $Preset, 0);
    }

    /** Hikvision: Preset anfahren (z. B. 1 = Wohnen, 2 = Schlafen, 3 = Haustür). */
    public function GotoPreset(int $Preset): bool
    {
        return $this->PtzGoto($Preset, 'von Hand oder Skript');
    }

    /** Formular-Knopf: ein Bild per Telegram senden, vorher optional ein Preset anfahren. */
    public function Test(int $Preset): string
    {
        if (!$this->CameraConfigured()) {
            return 'Keine Kamera eingetragen (IP-Adresse, Snapshot-URL oder Medienobjekt).';
        }
        if (count($this->TelegramChats(0)) === 0 || $this->TelegramToken(0) === '') {
            return 'Telegram fehlt: Bot-Token und Chat-ID hier oder in der Alarmzentrale eintragen.';
        }
        if ($Preset > 0) {
            if (!$this->PtzGoto($Preset)) {
                return 'Kamera konnte Preset ' . $Preset . ' nicht anfahren. IP, Benutzer, Passwort und Preset-Nummer prüfen.';
            }
            IPS_Sleep(max(1, $this->ReadPropertyInteger('PtzWait')) * 1000);
        }
        $image = $this->FetchSnapshot();
        if ($image === '') {
            return 'Kamerabild nicht abrufbar. IP bzw. URL, Benutzer und Passwort prüfen.';
        }
        $error = $this->SendPhoto($image, 'TEST Kamera Alarmanlage' . ($Preset > 0 ? ', Preset ' . $Preset : '') . ', ' . date('H:i'), 0);
        if ($error !== '') {
            return 'Telegram hat das Bild abgelehnt (' . $error . '). Bot-Token und Chat-ID prüfen.';
        }
        return 'Bild gesendet (' . round(strlen($image) / 1024) . ' KB).';
    }

    // ---------------------------------------------------------------- Bilderserie

    /**
     * Neue Telegram-Bilderserie. Ab v1.9.5 mit Vorrang: Eine laufende Alarm-Serie (Vorrang 2) wird von
     * Klingel, Haustür oder eigenen Skripten (Vorrang 1) nicht mehr abgebrochen, die neue Serie wartet
     * und startet danach (es wartet höchstens eine, die neueste).
     */
    private function StartSeries(string $caption, int $preset, int $source, int $count = 0, int $interval = 0, int $priority = 1): bool
    {
        if ($this->ExternalAlarm() > 0) {
            $this->SendDebug('Bilderserie', 'keine Bilder: Kameraanbindung der Alarmzentrale steht auf Extern', 0);
            return false;
        }
        if (!$this->CameraConfigured() || $this->TelegramToken($source) === '' || count($this->TelegramChats($source)) === 0) {
            return false;
        }
        $source = $this->AlarmInstance($source);
        $count = max(1, $count > 0 ? $count : $this->Cfg('Count'));
        $preset = $this->Base() !== '' ? max(0, $preset) : 0;
        $job = [
            'id' => uniqid('', true), 'left' => $count, 'total' => $count, 'caption' => $caption, 'preset' => $preset,
            'moved' => false, 'source' => $source, 'interval' => $interval, 'priority' => $priority
        ];
        $this->WithLock('Kamera', function () use ($job) {
            $current = json_decode($this->ReadAttributeString('Job'), true) ?: [];
            if ((int) ($current['left'] ?? 0) > 0 && (int) ($current['priority'] ?? 1) > $job['priority']) {
                $this->WriteAttributeString('QueuedJob', json_encode($job));
                $this->SendDebug('Bilderserie', 'wartet, bis die Alarm-Serie fertig ist: ' . $job['caption'], 0);
                return;
            }
            $this->WriteAttributeString('Job', json_encode($job));
            // Erstes Bild gleich danach im Timer-Thread, damit Alarm, Push und Ansage nicht auf die Kamera warten.
            $this->SetTimerInterval('Snapshot', 100);
        });
        return true;
    }

    /** Ändert einen Auftrag nur, wenn er noch derselbe ist (ein neuer könnte ihn inzwischen ersetzt haben). */
    private function UpdateJob(string $attribute, string $id, callable $change): ?array
    {
        return $this->WithLock('Kamera', function () use ($attribute, $id, $change) {
            $job = json_decode($this->ReadAttributeString($attribute), true) ?: [];
            if (($job['id'] ?? '') !== $id) {
                return null;
            }
            $job = $change($job);
            $this->WriteAttributeString($attribute, json_encode($job));
            return $job;
        });
    }

    /** Auf "Extern" umgestellt, während noch eine Serie läuft: abbrechen, ohne die Kamera zurückzufahren. */
    private function StopIfExternal(string $attribute, string $timer): bool
    {
        if ($this->ExternalAlarm() === 0) {
            return false;
        }
        $this->WithLock('Kamera', function () use ($attribute, $timer) {
            $this->SetTimerInterval($timer, 0);
            $this->WriteAttributeString($attribute, '{}');
            if ($attribute === 'Job') {
                $this->WriteAttributeString('QueuedJob', '{}');
            }
        });
        return true;
    }

    private function OnSnapshot(): void
    {
        if ($this->StopIfExternal('Job', 'Snapshot')) {
            return;
        }
        // Schritt bestimmen (gesperrt), Bild holen und senden (ohne Sperre, dauert)
        $step = $this->WithLock('Kamera', function () {
            $job = json_decode($this->ReadAttributeString('Job'), true) ?: [];
            $left = (int) ($job['left'] ?? 0);
            if ($left <= 0 || !$this->GetVar('Aktiv')) {
                $this->SetTimerInterval('Snapshot', 0);
                $this->PromoteQueuedJob();
                return null;
            }
            $job['id'] = (string) ($job['id'] ?? uniqid('', true));
            if ((int) ($job['preset'] ?? 0) > 0 && !($job['moved'] ?? false)) {
                // PTZ-Kamera erst auf den Melder fahren, dann nach der Wartezeit das erste Bild.
                $job['moved'] = true;
                $this->WriteAttributeString('Job', json_encode($job));
                $this->SetTimerInterval('Snapshot', max(1, $this->ReadPropertyInteger('PtzWait')) * 1000);
                return ['move', $job, 0];
            }
            $number = (int) $job['total'] - $left + 1;
            $job['left'] = $left - 1;
            $this->WriteAttributeString('Job', json_encode($job));
            $interval = (int) ($job['interval'] ?? 0) > 0 ? (int) $job['interval'] : $this->Cfg('Interval');
            $this->SetTimerInterval('Snapshot', $job['left'] > 0 ? max(1, $interval) * 1000 : 0);
            return ['shot', $job, $number];
        });
        if ($step === null) {
            return;
        }
        [$what, $job, $number] = $step;
        $source = (int) ($job['source'] ?? 0);
        $preset = (int) ($job['preset'] ?? 0);
        if ($what === 'move') {
            $this->PtzGoto($preset, (string) $job['caption']);
            return;
        }

        $image = $this->FetchSnapshot();
        $caption = $job['caption'] . ((int) $job['total'] > 1 ? ' (' . $number . '/' . $job['total'] . ')' : '');
        if ($image === '') {
            if ($number === 1) {
                $this->SetVar('Status', 'Bild nicht abrufbar, ' . date('d.m. H:i'));
                $this->Report($source, 'Kamerabild nicht abrufbar', 'fault');
                $this->SendText($caption . "\nKamerabild nicht abrufbar.", $source);
            }
        } else {
            $error = $this->SendPhoto($image, $caption, $source);
            $this->SetVar('Status', ($error === '' ? 'Bild gesendet ' : 'Telegram-Fehler ') . date('d.m. H:i'));
            if ($error !== '' && !($job['failed'] ?? false)) {
                // Nur einmal je Serie, sonst steht bei 10 Bildern 10-mal dasselbe im Protokoll.
                $this->UpdateJob('Job', $job['id'], function ($j) {
                    $j['failed'] = true;
                    return $j;
                });
                $this->Report($source, 'Telegram-Bild fehlgeschlagen (' . $error . '): ' . $job['caption'], 'fault');
            }
            if ($number === 1 && $error === '') {
                $this->Report($source, 'Kamerabild per Telegram: ' . $job['caption'] . ($preset > 0 ? ' (Preset ' . $preset . ')' : ''), 'camera');
            }
        }
        if ($job['left'] === 0) {
            $next = $this->WithLock('Kamera', fn () => $this->PromoteQueuedJob());
            if (!$next && ($job['moved'] ?? false) && $this->ReadPropertyInteger('HomePreset') > 0) {
                $this->PtzGoto($this->ReadPropertyInteger('HomePreset'), '', true);
            }
        }
    }

    /** Wartende Serie starten (nur unter der Sperre aufrufen). true = es gab eine. */
    private function PromoteQueuedJob(): bool
    {
        $queued = json_decode($this->ReadAttributeString('QueuedJob'), true) ?: [];
        $current = json_decode($this->ReadAttributeString('Job'), true) ?: [];
        if ((int) ($queued['left'] ?? 0) <= 0 || (int) ($current['left'] ?? 0) > 0) {
            return false;
        }
        $this->WriteAttributeString('QueuedJob', '{}');
        $this->WriteAttributeString('Job', json_encode($queued));
        $this->SetTimerInterval('Snapshot', 1000);
        return true;
    }

    // ---------------------------------------------------------------- Bilder im Ordner ablegen

    /** Einstellungen je Art: "door" = Haustür geöffnet, "bell" = Klingel. */
    private const ARCHIVE = [
        'door' => ['enabled' => 'ArchiveEnabled', 'dir' => 'ArchiveDir', 'count' => 'ArchiveCount', 'interval' => 'ArchiveInterval', 'job' => 'ArchiveJob', 'timer' => 'Archive', 'prefix' => 'Haustuer_'],
        'bell' => ['enabled' => 'BellArchiveEnabled', 'dir' => 'BellArchiveDir', 'count' => 'BellArchiveCount', 'interval' => 'BellArchiveInterval', 'job' => 'BellArchiveJob', 'timer' => 'BellArchive', 'prefix' => 'Klingel_']
    ];

    /** Bilderserie für den Ordner. Läuft unabhängig von der Telegram-Serie. */
    private function StartArchive(string $kind, int $preset): bool
    {
        $k = self::ARCHIVE[$kind];
        $reason = $this->ArchiveBlocker($kind);
        if ($reason !== '') {
            $this->SendDebug('Ablage ' . $kind, 'keine Bilder: ' . $reason, 0);
            if ($this->Cfg($k['enabled'])) {
                // Schalter ist an, trotzdem geht es nicht: sichtbar machen.
                $this->SetVar('Status', ($kind === 'door' ? 'Haustür' : 'Klingel') . ': ' . $reason . ', ' . date('d.m. H:i'));
            }
            return false;
        }
        $this->SendDebug('Ablage ' . $kind, 'starte ' . max(1, $this->Cfg($k['count'])) . ' Bilder nach ' . $this->BaseDir($kind), 0);
        $count = max(1, $this->Cfg($k['count']));
        $preset = $this->Base() !== '' ? max(0, $preset) : 0;
        $this->WithLock('Kamera', function () use ($k, $count, $preset) {
            $this->WriteAttributeString($k['job'], json_encode(['id' => uniqid('', true), 'left' => $count, 'total' => $count, 'preset' => $preset, 'moved' => false, 'start' => time()]));
            $this->SetTimerInterval($k['timer'], 100);
        });
        return true;
    }

    /** Leer = Ablage möglich, sonst der Grund, warum nicht. */
    private function ArchiveBlocker(string $kind): string
    {
        $k = self::ARCHIVE[$kind];
        if (!$this->Cfg($k['enabled'])) {
            return 'Schalter "Im Ordner ablegen' . ($kind === 'door' ? ' (jedes Öffnen)' : '') . '" ist aus';
        }
        if ($this->ExternalAlarm() > 0) {
            return 'Kameraanbindung der Alarmzentrale steht auf Extern, die Bilder macht das Hikvision-Modul';
        }
        if (!$this->CameraConfigured()) {
            return 'keine Kamera eingetragen';
        }
        if ($this->BaseDir($kind) === '') {
            return 'kein Bildordner eingetragen';
        }
        return '';
    }

    /**
     * Für den Test-Knopf: legt sofort eine Haustür- ("door") bzw. Klingel-Serie ("bell") ab, so als wäre
     * die Tür geöffnet worden bzw. hätte es geklingelt. Gibt zurück, was passiert oder was fehlt.
     */
    public function TestArchive(string $Kind): string
    {
        $Kind = $Kind === 'bell' ? 'bell' : 'door';
        if (!$this->GetVar('Aktiv')) {
            return 'Kamera ist ausgeschaltet (Schalter "Kamera aktiv").';
        }
        $reason = $this->ArchiveBlocker($Kind);
        if ($reason !== '') {
            return 'Keine Ablage: ' . $reason . '.';
        }
        $image = $this->FetchSnapshot();
        if ($image === '') {
            return 'Kamerabild nicht abrufbar. IP bzw. URL, Benutzer und Passwort prüfen.';
        }
        $folder = $this->DayFolder($Kind, time());
        if (!$this->SaveImage($Kind, $image, time(), 0)) {
            return 'Bild konnte nicht gespeichert werden in ' . $folder . '. Gibt es das Laufwerk, und darf der Symcon-Dienst dort schreiben?';
        }
        return 'Testbild gespeichert: ' . $this->GetVar('LetztesArchivbild');
    }

    private function OnArchive(string $kind): void
    {
        $k = self::ARCHIVE[$kind];
        if ($this->StopIfExternal($k['job'], $k['timer'])) {
            return;
        }
        $step = $this->WithLock('Kamera', function () use ($k) {
            $job = json_decode($this->ReadAttributeString($k['job']), true) ?: [];
            $left = (int) ($job['left'] ?? 0);
            if ($left <= 0) {
                $this->SetTimerInterval($k['timer'], 0);
                return null;
            }
            $job['id'] = (string) ($job['id'] ?? uniqid('', true));
            if ((int) ($job['preset'] ?? 0) > 0 && !($job['moved'] ?? false)) {
                $job['moved'] = true;
                $this->WriteAttributeString($k['job'], json_encode($job));
                $this->SetTimerInterval($k['timer'], max(1, $this->ReadPropertyInteger('PtzWait')) * 1000);
                return ['move', $job, 0];
            }
            $number = (int) $job['total'] - $left + 1;
            $job['left'] = $left - 1;
            $this->WriteAttributeString($k['job'], json_encode($job));
            $this->SetTimerInterval($k['timer'], $job['left'] > 0 ? max(1, $this->Cfg($k['interval'])) * 1000 : 0);
            return ['shot', $job, $number];
        });
        if ($step === null) {
            return;
        }
        [$what, $job, $number] = $step;
        if ($what === 'move') {
            $this->PtzGoto((int) $job['preset'], ($kind === 'door' ? 'Haustür' : 'Klingel') . ', Bilder für den Ordner');
            return;
        }

        $image = $this->FetchSnapshot();
        $ok = $image !== '' && $this->SaveImage($kind, $image, (int) $job['start'], $number);
        if ($image === '') {
            $this->SendDebug('Ablage ' . $kind, 'Bild ' . $number . ': Kamerabild nicht abrufbar', 0);
            $this->SetVar('Status', 'Kein Kamerabild für den Ordner, ' . date('d.m. H:i'));
        }
        $job = $this->UpdateJob($k['job'], $job['id'], function ($j) use ($ok) {
            $key = $ok ? 'saved' : 'missing';
            $j[$key] = (int) ($j[$key] ?? 0) + 1;
            return $j;
        }) ?? $job;
        if ((int) $job['left'] === 0) {
            $label = $kind === 'door' ? 'Haustür' : 'Klingel';
            $saved = (int) ($job['saved'] ?? 0);
            $missing = (int) ($job['missing'] ?? 0);
            if ($saved > 0) {
                $this->Report(0, $label . ': ' . $saved . ' Bild' . ($saved === 1 ? '' : 'er') . ' abgelegt in ' . $this->DayFolder($kind, (int) $job['start'])
                    . ($missing > 0 ? ', ' . $missing . ' fehlgeschlagen' : ''), $missing > 0 ? 'fault' : 'camera');
            } else {
                $this->Report(0, $label . ': kein Bild abgelegt (' . $this->GetVar('Status') . ')', 'fault');
            }
            if (($job['moved'] ?? false) && $this->ReadPropertyInteger('HomePreset') > 0) {
                $this->PtzGoto($this->ReadPropertyInteger('HomePreset'), '', true);
            }
            $this->CleanupArchive(false);
        }
    }

    /**
     * Legt das Bild ab: <Ordner>\<Datum im Ordnerformat>\Haustuer_<HH-MM-SS>_<Nr>.jpg bzw. Klingel_…
     * Ab v1.9.5 landet eine Serie im Tagesordner ihres Beginns (auch über Mitternacht), und eine Datei
     * mit gleichem Namen (zwei Öffnungen in derselben Sekunde) wird nicht überschrieben.
     */
    private function SaveImage(string $kind, string $image, int $start, int $number): bool
    {
        $folder = $this->DayFolder($kind, $start);
        if ($folder === '' || (!is_dir($folder) && !@mkdir($folder, 0750, true))) {
            $this->LogMessage('Bildordner nicht anlegbar: ' . $folder, KL_WARNING);
            $this->SetVar('Status', 'Ordner nicht anlegbar, ' . date('d.m. H:i'));
            return false;
        }
        $ext = strncmp($image, "\x89PNG", 4) === 0 ? 'png' : 'jpg';
        $base = $folder . DIRECTORY_SEPARATOR . self::ARCHIVE[$kind]['prefix'] . date('H-i-s', $start) . '_' . $number;
        $file = $base . '.' . $ext;
        for ($i = 2; is_file($file) && $i < 100; $i++) {
            $file = $base . '-' . $i . '.' . $ext;
        }
        if (@file_put_contents($file, $image) === false) {
            $this->LogMessage('Bild nicht speicherbar: ' . $file, KL_WARNING);
            $this->SetVar('Status', 'Bild nicht speicherbar, ' . date('d.m. H:i'));
            return false;
        }
        $this->SetVar('LetztesArchivbild', $file);
        return true;
    }

    private function BaseDir(string $kind): string
    {
        return rtrim(trim($this->Cfg(self::ARCHIVE[$kind]['dir'])), '\\/');
    }

    private function DayFolder(string $kind, int $time): string
    {
        $base = $this->BaseDir($kind);
        $format = trim($this->Cfg('ArchiveFolderFormat'));
        if ($base === '') {
            return '';
        }
        $name = str_replace(['\\', '/', ':', '*', '?', '"', '<', '>', '|'], '-', date($format !== '' ? $format : 'Y-m-d', $time));
        return $base . DIRECTORY_SEPARATOR . $name;
    }

    /**
     * Löscht Tagesordner, die älter als "Bilder behalten" sind (0 = nie). Gelöscht werden nur Ordner,
     * deren Name genau zum Ordnerformat passt, und darin nur jpg/png. Läuft höchstens einmal am Tag.
     */
    public function CleanupArchive(bool $Force): int
    {
        $days = $this->Cfg('ArchiveKeepDays');
        if ($days <= 0) {
            return 0;
        }
        if (!$Force && $this->ReadAttributeString('LastCleanup') === date('Y-m-d')) {
            return 0;
        }
        $this->WriteAttributeString('LastCleanup', date('Y-m-d'));
        $deleted = 0;
        foreach (array_unique([$this->BaseDir('door'), $this->BaseDir('bell')]) as $base) {
            if ($base !== '' && is_dir($base)) {
                $deleted += $this->CleanupDir($base, $days);
            }
        }
        if ($deleted > 0) {
            $this->SendDebug('Aufräumen', $deleted . ' Tagesordner gelöscht', 0);
        }
        return $deleted;
    }

    private function CleanupDir(string $base, int $days): int
    {
        $format = trim($this->Cfg('ArchiveFolderFormat')) ?: 'Y-m-d';
        $limit = strtotime('today') - $days * 86400;
        $deleted = 0;
        foreach (scandir($base) ?: [] as $entry) {
            $path = $base . DIRECTORY_SEPARATOR . $entry;
            if ($entry === '.' || $entry === '..' || !is_dir($path)) {
                continue;
            }
            $day = $this->FolderDate($entry, $format);
            if ($day === null || $day >= $limit) {
                continue;
            }
            foreach (scandir($path) ?: [] as $file) {
                if (preg_match('/\.(jpe?g|png)$/i', $file)) {
                    @unlink($path . DIRECTORY_SEPARATOR . $file);
                }
            }
            if (@rmdir($path)) {
                $deleted++;
            }
        }
        return $deleted;
    }

    /** Datum eines Tagesordners (Mitternacht) oder null, wenn der Name nicht zum Format passt. */
    private function FolderDate(string $name, string $format): ?int
    {
        $parsed = \DateTime::createFromFormat('!' . $format, $name);
        if ($parsed === false) {
            return null;
        }
        $day = strtotime(date('Y-m-d', $parsed->getTimestamp()) . ' 00:00:00');
        $check = str_replace(['\\', '/', ':', '*', '?', '"', '<', '>', '|'], '-', date($format, $day));
        return $check === $name ? $day : null;
    }

    /** Eintrag im Protokoll der Alarmzentrale. */
    private function Report(int $source, string $text, string $category): void
    {
        $this->SendDebug('Kamera', $text, 0);
        $source = $this->AlarmInstance($source);
        if ($source > 0 && function_exists('ALARM_LogEvent')) {
            try {
                @ALARM_LogEvent($source, $text, $category);
            } catch (Throwable $e) {
                $this->SendDebug('Kamera', 'Protokoll: ' . $e->getMessage(), 0);
            }
        }
    }

    // ---------------------------------------------------------------- Kamera

    private function CameraConfigured(): bool
    {
        return trim($this->ReadPropertyString('SnapshotURL')) !== '' || $this->Base() !== '' || $this->ReadPropertyInteger('Media') > 0;
    }

    /** "192.168.178.50" oder "http(s)://..." -> Basis-URL ohne Schrägstrich am Ende. */
    private function Base(): string
    {
        $host = rtrim(trim($this->ReadPropertyString('Host')), '/');
        if ($host === '') {
            return '';
        }
        return preg_match('#^https?://#i', $host) ? $host : 'http://' . $host;
    }

    /**
     * Hikvision ISAPI: PTZ-Kamera auf ein Preset fahren. $why erscheint im Protokoll der Alarmzentrale
     * ('' = kein Eintrag bei Erfolg), $home = Rückfahrt in die Grundstellung (nur Info-Eintrag).
     */
    private function PtzGoto(int $preset, string $why = '', bool $home = false): bool
    {
        if ($this->Base() === '' || $preset <= 0) {
            return false;
        }
        $url = $this->Base() . '/ISAPI/PTZCtrl/channels/' . max(1, $this->ReadPropertyInteger('Channel')) . '/presets/' . $preset . '/goto';
        [$code, , $errno] = $this->Curl($url, $this->Auth($url, [
            CURLOPT_CUSTOMREQUEST  => 'PUT',
            CURLOPT_POSTFIELDS     => '',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT        => 5
        ]));
        if ($code !== 200) {
            $this->LogMessage('PTZ-Preset ' . $preset . ' fehlgeschlagen (HTTP ' . $code . ')', KL_WARNING);
            $this->Report(0, 'Kamera konnte Preset ' . $preset . ' nicht anfahren (' . $this->CameraError($url, $code, $errno) . ')' . ($why !== '' ? ': ' . $why : ''), 'fault');
            return false;
        }
        if ($home) {
            $this->Report(0, 'Kamera zurück in Grundstellung (Preset ' . $preset . ')', 'info');
        } elseif ($why !== '') {
            $this->Report(0, 'Kamera schwenkt auf Preset ' . $preset . ': ' . $why, 'camera');
        }
        return true;
    }

    private function HttpText(int $code): string
    {
        if ($code === 0) {
            return 'keine Antwort';
        }
        if ($code === 401 || $code === 403) {
            return 'HTTP ' . $code . ', Benutzer/Passwort prüfen';
        }
        return 'HTTP ' . $code;
    }

    /** Fehlertext für Aufrufe an die Kamera. */
    private function CameraError(string $url, int $code, int $errno): string
    {
        if ($this->CertMismatch($errno)) {
            return $this->CertMismatchText();
        }
        $text = $this->HttpText($code);
        return $code === 401 && $this->CertHost($url) === '' ? $text . '. Kann die Kamera nur Basic-Anmeldung, geht das nur über https' : $text;
    }

    /** Holt ein JPEG/PNG aus dem Medienobjekt, von der Snapshot-URL oder von der Hikvision. Leer = kein Bild. */
    private function FetchSnapshot(): string
    {
        $media = $this->ReadPropertyInteger('Media');
        if ($media > 0 && IPS_MediaExists($media)) {
            $data = base64_decode((string) @IPS_GetMediaContent($media), true);
            if (is_string($data) && $this->IsImage($data)) {
                return $data;
            }
        }
        $url = trim($this->ReadPropertyString('SnapshotURL'));
        if ($url === '' && $this->Base() !== '') {
            // Hikvision ISAPI: Hauptstream des Kanals, z. B. Kanal 1 = 101
            $url = $this->Base() . '/ISAPI/Streaming/channels/' . (max(1, $this->ReadPropertyInteger('Channel')) * 100 + 1) . '/picture';
        }
        if ($url === '') {
            return '';
        }
        [$code, $body, $errno] = $this->Curl($url, $this->Auth($url, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT        => 5
        ]));
        if ($code !== 200 || !$this->IsImage($body)) {
            $this->LogMessage('Kamerabild nicht abrufbar (' . $this->CameraError($url, $code, $errno) . ')', KL_WARNING);
            if ($this->CertMismatch($errno)) {
                $this->Report(0, 'Kamerabild nicht abrufbar: ' . $this->CertMismatchText(), 'fault');
            }
            return '';
        }
        return $body;
    }

    private function IsImage(string $data): bool
    {
        return strncmp($data, "\xFF\xD8", 2) === 0 || strncmp($data, "\x89PNG", 4) === 0;
    }

    /** Anmeldung und Zertifikatsprüfung. Basic (Passwort im Klartext) ist nur über https erlaubt. */
    private function Auth(string $url, array $options): array
    {
        $https = $this->CertHost($url) !== '';
        $options[CURLOPT_HTTPAUTH] = $https ? CURLAUTH_ANY : CURLAUTH_ANYSAFE;
        if ($https) {
            $options[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTPS;
            $options += $this->CertOptions($url);
        }
        if ($this->ReadPropertyString('User') !== '') {
            $options[CURLOPT_USERPWD] = $this->ReadPropertyString('User') . ':' . $this->ReadPropertyString('Password');
        }
        $options[CURLOPT_SSL_VERIFYPEER] = false;
        $options[CURLOPT_SSL_VERIFYHOST] = 0;
        return $options;
    }

    // ---------------------------------------------------------------- Telegram

    private function TelegramToken(int $source): string
    {
        $token = trim($this->ReadPropertyString('TelegramToken'));
        if ($token === '') {
            $alarm = $this->AlarmInstance($source);
            $token = $alarm > 0 ? trim((string) @IPS_GetProperty($alarm, 'TelegramToken')) : '';
        }
        return $token;
    }

    private function TelegramChats(int $source): array
    {
        $chats = trim($this->ReadPropertyString('TelegramChatIDs'));
        if ($chats === '') {
            $alarm = $this->AlarmInstance($source);
            $chats = $alarm > 0 ? (string) @IPS_GetProperty($alarm, 'TelegramChatIDs') : '';
        }
        return array_values(array_filter(array_map('trim', explode(',', $chats))));
    }

    /** Die Alarmzentrale, deren Telegram-Daten gelten: die übergebene oder die erste, die diese Kamera nutzt. */
    private function AlarmInstance(int $source): int
    {
        if ($source > 0 && IPS_InstanceExists($source)) {
            return $source;
        }
        foreach (IPS_GetInstanceListByModuleID('{C84C57CF-6DD8-43D0-9B4E-DDB2B2D12434}') as $id) {
            if ((int) @IPS_GetProperty($id, 'CameraInstance') === $this->InstanceID) {
                return $id;
            }
        }
        return 0;
    }

    /** Schickt das Bild an alle Chats. Ergebnis: '' = alles ok, sonst der Fehler. */
    private function SendPhoto(string $image, string $caption, int $source): string
    {
        $error = '';
        $url = 'https://api.telegram.org/bot' . $this->TelegramToken($source) . '/sendPhoto';
        $png = strncmp($image, "\x89PNG", 4) === 0;
        $name = $png ? 'kamera.png' : 'kamera.jpg';
        $mime = $png ? 'image/png' : 'image/jpeg';
        foreach ($this->TelegramChats($source) as $chat) {
            $temp = '';
            if (class_exists('\CURLStringFile')) {
                $file = new \CURLStringFile($image, $name, $mime);
            } else {
                $temp = (string) tempnam(sys_get_temp_dir(), 'acam');
                file_put_contents($temp, $image);
                $file = new \CURLFile($temp, $mime, $name);
            }
            [$code] = $this->Curl($url, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => ['chat_id' => $chat, 'caption' => mb_substr($caption, 0, 1000), 'photo' => $file],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 15
            ]);
            if ($temp !== '') {
                @unlink($temp);
            }
            if ($code === 0 || $code >= 400) {
                $this->LogMessage('Telegram-Bild fehlgeschlagen (HTTP ' . $code . ')', KL_WARNING);
                $error = $this->HttpText($code);
            }
        }
        return $error;
    }

    private function SendText(string $text, int $source): void
    {
        $url = 'https://api.telegram.org/bot' . $this->TelegramToken($source) . '/sendMessage';
        foreach ($this->TelegramChats($source) as $chat) {
            [$code] = $this->Curl($url, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => http_build_query(['chat_id' => $chat, 'text' => $text]),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 10
            ]);
            if ($code === 0 || $code >= 400) {
                $this->Report($source, 'Telegram-Text fehlgeschlagen (' . $this->HttpText($code) . ')', 'fault');
                return;
            }
        }
    }

    /** Ein HTTP-Aufruf mit cURL. Ergebnis: [HTTP-Code, Inhalt, cURL-Fehlernummer]. */
    private function Curl(string $url, array $options): array
    {
        $ch = curl_init($url);
        if (!curl_setopt_array($ch, $options)) {
            // Lieber keine Verbindung als eine ohne die gewünschte Prüfung.
            curl_close($ch);
            return [0, '', 0];
        }
        $result = curl_exec($ch);
        $errno = curl_errno($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$code, is_string($result) ? $result : '', $errno];
    }

    // ---------------------------------------------------------------- Ordner (v1.8)

    protected function FolderDefinitions(): array
    {
        return [
            'Einstellungen' => ['Einstellungen', '', 200, 'dummy'],
            'AlarmTuer' => ['Alarm & Haustür', 'Einstellungen', 10, 'dummy'],
            'Klingel' => ['Klingel', 'Einstellungen', 20, 'dummy'],
            'Ablage' => ['Ablage allgemein', 'Einstellungen', 30, 'dummy']
        ];
    }

    protected function FolderAssignments(): array
    {
        return [
            'CfgOnAlarm' => 'AlarmTuer',
            'CfgOnDoor' => 'AlarmTuer',
            'CfgCount' => 'AlarmTuer',
            'CfgInterval' => 'AlarmTuer',
            'CfgArchiveEnabled' => 'AlarmTuer',
            'CfgArchiveCount' => 'AlarmTuer',
            'CfgArchiveInterval' => 'AlarmTuer',
            'CfgOnBell' => 'Klingel',
            'CfgBellCount' => 'Klingel',
            'CfgBellInterval' => 'Klingel',
            'CfgBellArchiveEnabled' => 'Klingel',
            'CfgBellArchiveCount' => 'Klingel',
            'CfgBellArchiveInterval' => 'Klingel',
            'CfgArchiveKeepDays' => 'Ablage'
        ];
    }

    /** Namen bis v1.7 ("Einstellung: …"); nur unveränderte Namen werden gekürzt. */
    protected function FolderRenames(): array
    {
        return [
            'CfgOnAlarm' => [['Einstellung: Bilder bei Alarm'], 'Bilder bei Alarm'],
            'CfgOnDoor' => [['Einstellung: Bilder bei Haustür (Abwesend/Urlaub)'], 'Bilder bei Haustür (Abwesend/Urlaub)'],
            'CfgOnBell' => [['Einstellung: Bilder beim Klingeln'], 'Bilder beim Klingeln'],
            'CfgBellCount' => [['Einstellung: Bilder beim Klingeln, Anzahl'], 'Anzahl (Telegram)'],
            'CfgBellInterval' => [['Einstellung: Bilder beim Klingeln, Abstand'], 'Abstand (Telegram)'],
            'CfgArchiveEnabled' => [['Einstellung: Haustür-Bilder im Ordner ablegen'], 'Im Ordner ablegen (jedes Öffnen)'],
            'CfgArchiveCount' => [['Einstellung: Ordner-Bilder pro Öffnen'], 'Bilder pro Öffnen'],
            'CfgArchiveInterval' => [['Einstellung: Ordner-Bilder Abstand'], 'Abstand'],
            'CfgArchiveKeepDays' => [['Einstellung: Bilder behalten (0 = immer)'], 'Bilder behalten (0 = immer)'],
            'CfgBellArchiveEnabled' => [['Einstellung: Klingel-Bilder im Ordner ablegen'], 'Im Ordner ablegen'],
            'CfgBellArchiveCount' => [['Einstellung: Klingel-Ordner-Bilder pro Klingeln'], 'Bilder pro Klingeln'],
            'CfgBellArchiveInterval' => [['Einstellung: Klingel-Ordner-Bilder Abstand'], 'Abstand'],
            'CfgCount' => [['Einstellung: Bilder pro Ereignis'], 'Bilder pro Ereignis'],
            'CfgInterval' => [['Einstellung: Abstand der Bilder'], 'Abstand der Bilder']
        ];
    }

    protected function FolderSettingsKey(): string
    {
        return 'Einstellungen';
    }

    /** Ab v1.9.21: Wohin Bilder geschrieben (und wo sie gelöscht) werden, legt nur noch das Formular fest. */
    protected function ConsoleSettings(): array
    {
        return ['ArchiveDir' => 'AlarmTuer', 'BellArchiveDir' => 'Klingel', 'ArchiveFolderFormat' => 'Ablage'];
    }

    protected function SettingDefinitions(): array
    {
        return [
            'OnAlarm'  => ['bool', 'Bilder bei Alarm', '~Switch'],
            'OnDoor'   => ['bool', 'Bilder bei Haustür (Abwesend/Urlaub)', '~Switch'],
            'OnBell'   => ['bool', 'Bilder beim Klingeln', '~Switch'],
            'BellCount' => ['int', 'Anzahl (Telegram)', $this->SettingSlider(1, 100, 1, ' Bilder'), ['noMax' => true]],
            'BellInterval' => ['int', 'Abstand (Telegram)', $this->SettingSlider(1, 30, 1, ' s', 'clock')],
            'ArchiveEnabled' => ['bool', 'Im Ordner ablegen (jedes Öffnen)', '~Switch'],
            'ArchiveCount'   => ['int', 'Bilder pro Öffnen', $this->SettingSlider(1, 100, 1, ' Bilder'), ['noMax' => true]],
            'ArchiveInterval' => ['int', 'Abstand', $this->SettingSlider(1, 60, 1, ' s', 'clock'), ['noMax' => true]],
            'ArchiveKeepDays' => ['int', 'Bilder behalten (0 = immer)', $this->SettingSlider(0, 365, 1, ' Tage'), ['noMax' => true]],
            'BellArchiveEnabled' => ['bool', 'Im Ordner ablegen', '~Switch'],
            'BellArchiveCount'   => ['int', 'Bilder pro Klingeln', $this->SettingSlider(1, 100, 1, ' Bilder'), ['noMax' => true]],
            'BellArchiveInterval' => ['int', 'Abstand', $this->SettingSlider(1, 60, 1, ' s', 'clock'), ['noMax' => true]],
            'Count'    => ['int', 'Bilder pro Ereignis', $this->SettingSlider(1, 100, 1, ' Bilder'), ['noMax' => true]],
            'Interval' => ['int', 'Abstand der Bilder', $this->SettingSlider(1, 30, 1, ' s', 'clock')]
        ];
    }
}
