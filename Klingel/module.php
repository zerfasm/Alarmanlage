<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/SettingsTrait.php';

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

    private const CLIENT_SOCKET = '{3CFF0FD9-E306-41DB-9B5A-9D06D38576C3}';

    public function Create()
    {
        parent::Create();
        $this->RequireParent(self::CLIENT_SOCKET);

        $this->RegisterAttributeString('SettingsSeed', '{}');
        $this->RegisterAttributeString('Buffer', '');
        $this->RegisterAttributeInteger('LastRing', 0);

        $this->RegisterPropertyString('Host', '');
        $this->RegisterPropertyString('Number', '');
        $this->RegisterPropertyString('Extension', '');
        $this->RegisterPropertyBoolean('MatchCall', true);
        $this->RegisterPropertyBoolean('MatchRing', true);
        $this->RegisterPropertyInteger('CameraInstance', 0);
        $this->RegisterPropertyInteger('Lockout', 30);

        $this->RegisterVariableBoolean('Klingel', 'Klingel', '~Alert', 10);
        $this->RegisterVariableInteger('LetzteKlingel', 'Letztes Klingeln', '~UnixTimestamp', 20);
        $this->RegisterVariableString('LetzterAnruf', 'Letzter Eintrag Anrufmonitor', '', 30);

        $this->RegisterTimer('Reset', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Reset\', 0);');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->MaintainSettings(300);
        $this->WriteAttributeString('Buffer', '');
        $this->ConfigureSocket();
        $this->SetStatus(trim($this->ReadPropertyString('Number')) === '' && trim($this->ReadPropertyString('Extension')) === '' ? 104 : 102);
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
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

    /** Für Tests und Skripte: so tun, als hätte es geklingelt. */
    public function Ring(): bool
    {
        return $this->OnRing('Test');
    }

    private function HandleLine(string $line): void
    {
        $this->SendDebug('Anrufmonitor', $line, 0);
        $f = explode(';', $line);
        $type = $f[1] ?? '';
        if ($type === 'CALL' || $type === 'RING') {
            $this->SetValue('LetzterAnruf', $line);
        }
        if ($this->Matches($f)) {
            $this->OnRing($type . ' ' . ($type === 'CALL' ? ($f[4] ?? '') : ($f[3] ?? '')));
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
            return $number === '' || $this->SameNumber($f[4] ?? '', $number);
        }
        if ($type === 'RING' && $this->ReadPropertyBoolean('MatchRing') && $number !== '') {
            // Anrufer (Feld 3), falls die Türsprechanlage diese Box anruft
            return $this->SameNumber($f[3] ?? '', $number);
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

    private function OnRing(string $how): bool
    {
        $now = time();
        if ($now - $this->ReadAttributeInteger('LastRing') < max(0, $this->Cfg('Lockout'))) {
            $this->SendDebug('Klingel', 'innerhalb der Sperrzeit, ignoriert', 0);
            return false;
        }
        $this->WriteAttributeInteger('LastRing', $now);
        $this->SetValue('Klingel', true);
        $this->SetValue('LetzteKlingel', $now);
        $this->SetTimerInterval('Reset', 10 * 1000);
        $this->SendDebug('Klingel', $how, 0);

        $cam = $this->ReadPropertyInteger('CameraInstance');
        if ($cam > 0 && IPS_InstanceExists($cam) && function_exists('ACAM_Doorbell')) {
            try {
                return (bool) ACAM_Doorbell($cam);
            } catch (Throwable $e) {
                $this->LogMessage('Kamera: ' . $e->getMessage(), KL_WARNING);
            }
        }
        return true;
    }

    /** Client Socket auf die FRITZ!Box, Port 1012, einstellen (nur wenn eine Adresse eingetragen ist). */
    private function ConfigureSocket(): void
    {
        $host = trim($this->ReadPropertyString('Host'));
        if ($host === '') {
            return;
        }
        $parent = (int) (IPS_GetInstance($this->InstanceID)['ConnectionID'] ?? 0);
        if ($parent <= 0 || !IPS_InstanceExists($parent) || IPS_GetInstance($parent)['ModuleInfo']['ModuleID'] !== self::CLIENT_SOCKET) {
            return;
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
    }

    protected function SettingDefinitions(): array
    {
        return [
            'Lockout' => ['int', 'Einstellung: Klingel-Sperrzeit', $this->SettingSlider(0, 300, 5, ' s', 'clock')]
        ];
    }
}
