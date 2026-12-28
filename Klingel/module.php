<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/SettingsTrait.php';
require_once __DIR__ . '/../libs/LockTrait.php';

/**
 * Klingel über den FRITZ!Box-Anrufmonitor (Callmonitor, TCP-Port 1012).
 *
 * Hängt an einem Client Socket zu der FRITZ!Box, an der die Türsprechanlage eingerichtet ist
 * (auch eine zweite Box als IP-Client). Beim Klingeln ruft die Türsprechanlage über eine
 * bestimmte Rufnummer an; diese Rufnummer erkennt das Modul im Anrufmonitor und meldet
 * das Klingeln an die Kamera-Instanz (Bild per Telegram).
 *
 * Zeilen des Anrufmonitors:
 *   Datum;CALL;ID;Nebenstelle;eigene Rufnummer;angerufene Nummer;Leitung;
 *   Datum;RING;ID;Anrufer;eigene Rufnummer;Leitung;
 */
class Klingel extends IPSModule
{
    use SettingsTrait;
    use LockTrait;

    private const SETUP_SECONDS = 600;
    private const CLIENT_SOCKET = '{3CFF0FD9-E306-41DB-9B5A-9D06D38576C3}';

    public function Create()
    {
        parent::Create();
        $this->RequireParent(self::CLIENT_SOCKET);

        $this->RegisterAttributeString('SettingsSeed', '{}');
        $this->RegisterAttributeString('Buffer', '');
        $this->RegisterAttributeInteger('LastRing', 0);
        // Ab v1.9.21: bis dahin zeigt das Modul alle Anrufe, um die Nummer der Türsprechanlage zu finden (0 = aus)
        $this->RegisterAttributeInteger('SetupUntil', 0);

        $this->RegisterPropertyString('Host', '');
        $this->RegisterPropertyString('Number', '');
        $this->RegisterPropertyString('Extension', '');
        $this->RegisterPropertyBoolean('MatchCall', true);
        $this->RegisterPropertyBoolean('MatchRing', true);
        $this->RegisterPropertyInteger('CameraInstance', 0);
        // Ab v1.9.6: VoIP-Instanz (IP-Telefon), deren Anrufe diese Klingel meldet (0 = keine, alter Weg AKLG_Ring)
        $this->RegisterPropertyInteger('VoIPInstance', 0);
        // Ab v1.9.6: Alarmzentrale für Protokoll und Wohnungsname (0 = die mit derselben Kamera, sonst alle)
        $this->RegisterPropertyInteger('AlarmInstance', 0);
        $this->RegisterPropertyInteger('Lockout', 30);
        $this->RegisterPropertyString('TextMonitor', 'Es klingelt an der Haustür, {zeit}');
        $this->RegisterPropertyString('TextScript', 'Es klingelt an der Haustür, {zeit}');

        $this->RegisterVariableBoolean('Klingel', 'Klingel', '~Alert', 10);
        $this->RegisterVariableInteger('LetzteKlingel', 'Letztes Klingeln', '~UnixTimestamp', 20);
        $this->RegisterVariableString('LetzterAnruf', 'Letzter Eintrag Anrufmonitor', '', 30);
        $this->RegisterTimer('Setup', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Setup\', 0);');
        $this->RegisterVariableString('LetzteMeldung', 'Letzte Klingel-Meldung', '', 25);

        $this->RegisterTimer('Reset', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Reset\', 0);');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->MaintainSettings(300);
        $this->WriteAttributeString('Buffer', '');
        $this->MaintainSetup();
        if (!$this->ConfigureSocket()) {
            $this->SetStatus(201);
            return;
        }
        $none = trim($this->ReadPropertyString('Number')) === '' && trim($this->ReadPropertyString('Extension')) === '' && $this->ReadPropertyInteger('VoIPInstance') <= 0;
        $this->SetStatus($none ? 104 : 102);
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'Setup':
                $this->MaintainSetup();
                break;
            case 'Reset':
                $this->SetTimerInterval('Reset', 0);
                $this->SetValue('Klingel', false);
                break;
            default:
                if (!$this->HandleSettingAction($Ident, $Value)) {
                    throw new Exception('Ungültiger Ident: ' . $Ident);
                }
        }
    }

    /** Daten vom Client Socket (Anrufmonitor der FRITZ!Box). */
    public function ReceiveData($JSONString)
    {
        $data = json_decode($JSONString, true);
        $buffer = $this->ReadAttributeString('Buffer') . mb_convert_encoding((string) ($data['Buffer'] ?? ''), 'ISO-8859-1', 'UTF-8');
        $lines = preg_split('/\r?\n/', $buffer);
        $rest = (string) array_pop($lines);
        $this->WriteAttributeString('Buffer', strlen($rest) > 1000 ? '' : $rest);
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line !== '') {
                $this->HandleLine($line);
            }
        }
        return '';
    }

    /** Für Skripte (z. B. VoIP-Verarbeitungsskript) und den Test-Knopf: Klingeln mit dem Text "bei Skript". */
    public function Ring(): bool
    {
        return $this->OnRing('Skript', $this->Cfg('TextScript'));
    }

    /**
     * Ab v1.9.6, aus dem Abarbeitungsskript der VoIP-Instanz: AKLG_VoIPRing($id, $_IPS['INSTANCE']).
     * Meldet nur, wenn hier genau diese VoIP-Instanz eingetragen ist. So klingelt bei zwei Wohnungen
     * nur die richtige Klingel. Ist keine eingetragen, meldet die Klingel nur, wenn sie die einzige ist (wie bisher).
     */
    public function VoIPRing(int $VoIPInstance): bool
    {
        $mine = $this->ReadPropertyInteger('VoIPInstance');
        if ($mine > 0 ? $mine !== $VoIPInstance : count(IPS_GetInstanceListByModuleID('{CD23C559-729E-44C1-A6DB-2C69C34EEE19}')) > 1) {
            $this->SendDebug('VoIP', 'Anruf auf VoIP-Instanz ' . $VoIPInstance . ' gehört nicht zu dieser Klingel', 0);
            return false;
        }
        return $this->OnRing('VoIP', $this->Cfg('TextScript'));
    }

    /** Für Skripte: Klingeln mit eigenem Text, z. B. AKLG_RingText($id, 'Klingel Max'). Platzhalter {zeit}. */
    public function RingText(string $Text): bool
    {
        return $this->OnRing('Skript', $Text);
    }

    /**
     * Ab v1.9.21: Einrichtungsmodus, 10 Minuten lang. Nur in dieser Zeit steht jeder Anruf in "Letzter Eintrag
     * Anrufmonitor", damit du beim Klingeln siehst, welche Rufnummer die Türsprechanlage benutzt.
     */
    public function StartSetup(): string
    {
        $until = time() + self::SETUP_SECONDS;
        $this->WriteAttributeInteger('SetupUntil', $until);
        $this->SetValue('LetzterAnruf', 'Einrichtung bis ' . date('H:i', $until) . ': jetzt klingeln');
        $this->SetTimerInterval('Setup', self::SETUP_SECONDS * 1000);
        return 'Einrichtung läuft bis ' . date('H:i', $until) . '. Bitte jetzt klingeln und dann „Letzter Eintrag Anrufmonitor“ ansehen.';
    }

    /** Einrichtung fortsetzen oder beenden. Danach (und einmal beim Update) verschwindet ein Eintrag, der nicht zur Türsprechanlage passt. */
    private function MaintainSetup(): void
    {
        $left = $this->ReadAttributeInteger('SetupUntil') - time();
        if ($left > 0) {
            $this->SetTimerInterval('Setup', $left * 1000);
            return;
        }
        $this->SetTimerInterval('Setup', 0);
        $this->WriteAttributeInteger('SetupUntil', 0);
        $last = (string) $this->GetValue('LetzterAnruf');
        if ($last !== '' && !$this->Matches(explode(';', $last))) {
            $this->SetValue('LetzterAnruf', '');
        }
    }

    /** Zeile ohne die Rufnummern anderer Leute. $caller = Anrufer bei RING zeigen (Einrichtung). */
    private function MaskLine(array $f, bool $caller): string
    {
        $type = $f[1] ?? '';
        $field = ['CALL' => 5, 'RING' => $caller ? 0 : 3, 'CONNECT' => 4][$type] ?? 0;
        if ($field > 0 && isset($f[$field])) {
            // Interne Nummern wie 11 oder **612 bleiben, sonst nur die ersten drei Ziffern.
            $digits = preg_replace('/\D/', '', $f[$field]);
            if (strlen($digits) > 4) {
                $f[$field] = substr($digits, 0, 3) . '…';
            }
        }
        return implode(';', $f);
    }

    private function HandleLine(string $line): void
    {
        $f = explode(';', $line);
        $type = $f[1] ?? '';
        $match = $this->Matches($f);
        $this->SendDebug('Anrufmonitor', $match ? $line : $this->MaskLine($f, false), 0);
        // Ab v1.9.21 werden nur Zeilen gespeichert, die zur Türsprechanlage passen, alle anderen nur in der Einrichtung.
        if ($match) {
            $this->SetValue('LetzterAnruf', $line);
        } elseif ($this->ReadAttributeInteger('SetupUntil') > time() && in_array($type, ['CALL', 'RING'], true)) {
            $this->SetValue('LetzterAnruf', $this->MaskLine($f, true));
        }
        if ($match) {
            $this->OnRing($type . ' ' . ($type === 'CALL' ? ($f[4] ?? '') : ($f[3] ?? '')), $this->Cfg('TextMonitor'));
        }
    }

    private function Matches(array $f): bool
    {
        $type = $f[1] ?? '';
        $number = trim($this->ReadPropertyString('Number'));
        $extension = trim($this->ReadPropertyString('Extension'));
        if ($number === '' && $extension === '') {
            return false;
        }
        if ($type === 'CALL' && $this->ReadPropertyBoolean('MatchCall')) {
            // Nebenstelle (Feld 3) und eigene, ausgehende Rufnummer (Feld 4)
            if ($extension !== '' && trim($f[3] ?? '') !== $extension) {
                return false;
            }
            return $number === '' || $this->AnyNumber($f[4] ?? '', $number);
        }
        if ($type === 'RING' && $this->ReadPropertyBoolean('MatchRing') && $number !== '') {
            // Anrufer (Feld 3), falls die Türsprechanlage diese Box anruft
            return $this->AnyNumber($f[3] ?? '', $number);
        }
        return false;
    }

    /** Mehrere Rufnummern mit Komma getrennt, z. B. "03023125001, 11, 12" (11/12 = interne Nummern der Klingeltasten). */
    private function AnyNumber(string $value, string $numbers): bool
    {
        foreach (array_filter(array_map('trim', explode(',', $numbers))) as $number) {
            if ($this->SameNumber($value, $number)) {
                return true;
            }
        }
        return false;
    }

    /** Vergleicht nur die Ziffern; "+49 30 1234567", "0049301234567" und "0301234567" sind gleich. */
    private function SameNumber(string $a, string $b): bool
    {
        $a = $this->Digits($a);
        $b = $this->Digits($b);
        if ($a === '' || $b === '') {
            return false;
        }
        if ($a === $b) {
            return true;
        }
        $len = min(strlen($a), strlen($b));
        return $len >= 6 && substr($a, -$len) === substr($b, -$len);
    }

    private function Digits(string $number): string
    {
        $digits = preg_replace('/\D/', '', $number);
        $digits = preg_replace('/^00?49/', '', (string) $digits);
        return ltrim((string) $digits, '0');
    }

    /**
     * Alarmzentrale(n) dieser Klingel: die eingetragene, sonst die mit derselben Kamera-Instanz,
     * sonst (wie bis v1.9.5) alle.
     */
    private function AlarmInstances(): array
    {
        $all = IPS_GetInstanceListByModuleID('{C84C57CF-6DD8-43D0-9B4E-DDB2B2D12434}');
        $own = $this->ReadPropertyInteger('AlarmInstance');
        if ($own > 0 && in_array($own, $all, true)) {
            return [$own];
        }
        $cam = $this->ReadPropertyInteger('CameraInstance');
        if ($cam > 0) {
            $match = [];
            foreach ($all as $id) {
                try {
                    if ((int) @IPS_GetProperty($id, 'CameraInstance') === $cam) {
                        $match[] = $id;
                    }
                } catch (Throwable $e) {
                }
            }
            if (count($match) > 0) {
                return $match;
            }
        }
        return $all;
    }

    /** Ab v1.9.6: "Keller: " vor dem Text, wenn genau eine Alarmzentrale zugeordnet ist und sie den Namen voranstellt. */
    private function WithLabel(string $text): string
    {
        $ids = $this->AlarmInstances();
        if (count($ids) !== 1 || !function_exists('ALARM_GetLabel')) {
            return $text;
        }
        try {
            $label = (string) ALARM_GetLabel($ids[0]);
        } catch (Throwable $e) {
            $label = '';
        }
        return $label === '' || mb_stripos($text, $label) === 0 ? $text : $label . ': ' . $text;
    }

    /** Klingeln ins Protokoll der Alarmzentrale(n) schreiben. */
    private function ToAlarm(string $text): void
    {
        if (!function_exists('ALARM_LogEvent')) {
            return;
        }
        foreach ($this->AlarmInstances() as $id) {
            try {
                ALARM_LogEvent($id, $text, 'bell');
            } catch (Throwable $e) {
                $this->SendDebug('Protokoll', $e->getMessage(), 0);
            }
        }
    }

    /**
     * Ab v1.9.22: Steht die Kameraanbindung der Alarmzentrale auf "Extern", nimmt das Hikvision-Modul auf.
     * true = erledigt, das interne Kamera-Modul bekommt nichts.
     */
    private function ExternalCamera(string $text): bool
    {
        if (!function_exists('ALARM_Doorbell') || !function_exists('ALARM_CameraExternal')) {
            return false;
        }
        $external = [];
        foreach ($this->AlarmInstances() as $id) {
            try {
                if (ALARM_CameraExternal($id)) {
                    $external[] = $id;
                }
            } catch (Throwable $e) {
                $this->SendDebug('Kamera', $e->getMessage(), 0);
            }
        }
        if (count($external) > 1) {
            // Mehrere Wohnungen: nicht raten, welche Kamera gemeint ist.
            $this->LogMessage('Klingel-Bilder: Bitte in der Klingel die "Alarmzentrale dieser Wohnung" eintragen, es kommen mehrere in Frage', KL_WARNING);
            return false;
        }
        if (count($external) === 0) {
            return false;
        }
        try {
            return (bool) ALARM_Doorbell($external[0], $text);
        } catch (Throwable $e) {
            $this->LogMessage('Kamera: ' . $e->getMessage(), KL_WARNING);
            return true;
        }
    }

    private function OnRing(string $how, string $text): bool
    {
        $text = trim(str_replace('{zeit}', date('H:i'), $text));
        if ($text === '') {
            $text = 'Es klingelt an der Haustür, ' . date('H:i');
        }
        $now = time();
        // Ab v1.9.5 gesperrt: Anrufmonitor und VoIP melden dasselbe Klingeln oft fast gleichzeitig.
        $first = $this->WithLock('Klingel', function () use ($now) {
            if ($now - $this->ReadAttributeInteger('LastRing') < max(0, $this->Cfg('Lockout'))) {
                return false;
            }
            $this->WriteAttributeInteger('LastRing', $now);
            return true;
        }, 5000);
        if (!$first) {
            $this->SendDebug('Klingel', 'innerhalb der Sperrzeit, ignoriert', 0);
            return false;
        }
        $this->SetValue('Klingel', true);
        $this->SetValue('LetzteKlingel', $now);
        $this->SetValue('LetzteMeldung', $text);
        $this->SetTimerInterval('Reset', 10 * 1000);
        $this->SendDebug('Klingel', $how . ': ' . $text, 0);
        $this->ToAlarm($text . ' (' . $how . ')');

        if ($this->ExternalCamera($text)) {
            return true;
        }
        $cam = $this->ReadPropertyInteger('CameraInstance');
        if ($cam > 0 && IPS_InstanceExists($cam) && function_exists('ACAM_DoorbellText')) {
            try {
                return (bool) ACAM_DoorbellText($cam, $this->WithLabel($text));
            } catch (Throwable $e) {
                $this->LogMessage('Kamera: ' . $e->getMessage(), KL_WARNING);
            }
        }
        return true;
    }

    /**
     * Client Socket auf die FRITZ!Box, Port 1012, einstellen (nur wenn eine Adresse eingetragen ist).
     * Einen Socket, an dem noch andere Instanzen hängen (z. B. das FRITZ!Box-Modul), fasst das Modul
     * nicht an. Dann ist das Ergebnis false und die Instanz zeigt einen Fehler.
     */
    private function ConfigureSocket(): bool
    {
        $host = trim($this->ReadPropertyString('Host'));
        if ($host === '') {
            return true;
        }
        $parent = (int) (IPS_GetInstance($this->InstanceID)['ConnectionID'] ?? 0);
        if ($parent <= 0 || !IPS_InstanceExists($parent) || IPS_GetInstance($parent)['ModuleInfo']['ModuleID'] !== self::CLIENT_SOCKET) {
            return true;
        }
        $current = (string) @IPS_GetProperty($parent, 'Host');
        if ($current !== $host) {
            foreach (IPS_GetInstanceList() as $id) {
                if ($id !== $this->InstanceID && (int) (IPS_GetInstance($id)['ConnectionID'] ?? 0) === $parent) {
                    $this->LogMessage('Der Client Socket ' . $parent . ' wird auch von ' . IPS_GetName($id) . ' benutzt und bleibt auf ' . $current . '. Bitte für die Klingel einen eigenen Client Socket anlegen.', KL_WARNING);
                    return false;
                }
            }
        }
        try {
            $changed = false;
            foreach (['Host' => $host, 'Port' => 1012, 'Open' => true] as $name => $value) {
                if (IPS_GetProperty($parent, $name) !== $value) {
                    IPS_SetProperty($parent, $name, $value);
                    $changed = true;
                }
            }
            if ($changed && IPS_HasChanges($parent)) {
                IPS_ApplyChanges($parent);
            }
        } catch (Throwable $e) {
            $this->LogMessage('Client Socket nicht eingestellt: ' . $e->getMessage(), KL_WARNING);
        }
        return true;
    }

    protected function SettingDefinitions(): array
    {
        return [
            'Lockout'     => ['int', 'Einstellung: Klingel-Sperrzeit', $this->SettingSlider(0, 300, 5, ' s', 'clock')],
            'TextMonitor' => ['string', 'Text: Klingel über Anrufmonitor', ''],
            'TextScript'  => ['string', 'Text: Klingel über Skript (AKLG_Ring)', '']
        ];
    }
}
