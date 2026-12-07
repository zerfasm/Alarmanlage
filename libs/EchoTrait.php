<?php

declare(strict_types=1);

/**
 * Hilfen für Alexa über das Modul "Echo Remote 2" (Funktionen ECHOREMOTE_*).
 *
 * Ist Echo Remote nicht installiert, passiert nichts außer einem Eintrag im Meldungsfenster.
 * Lautstärken werden vor einer Ansage gemerkt und nach einer Wartezeit zurückgestellt.
 *
 * Das Modul braucht dafür: Attribut "EchoRestore" (String '{}') und Timer "EchoRestore",
 * dessen Aufruf EchoRestoreVolumes() auslöst.
 */
trait EchoTrait
{
    /** Ruft ECHOREMOTE_<Funktion>(Gerät, ...) auf. false, wenn Gerät oder Modul fehlt oder ein Fehler kam. */
    protected function EchoCall(string $function, int $device, ...$args): bool
    {
        if ($device <= 0 || !IPS_InstanceExists($device)) {
            return false;
        }
        $full = 'ECHOREMOTE_' . $function;
        if (!function_exists($full)) {
            $this->LogMessage('Echo Remote ist nicht installiert (' . $full . ' fehlt)', KL_WARNING);
            return false;
        }
        try {
            return $full($device, ...$args) !== false;
        } catch (Throwable $e) {
            $this->LogMessage('Alexa ' . $function . ' auf ' . $device . ': ' . $e->getMessage(), KL_WARNING);
            return false;
        }
    }

    /** Aktuelle Lautstärke laut Variable "EchoVolume" der Echo-Instanz, oder null. */
    protected function EchoCurrentVolume(int $device): ?int
    {
        if ($device <= 0 || !IPS_InstanceExists($device)) {
            return null;
        }
        $vid = @IPS_GetObjectIDByIdent('EchoVolume', $device);
        if ($vid === false || !IPS_VariableExists($vid)) {
            return null;
        }
        return (int) GetValue($vid);
    }

    /** Lautstärke vorübergehend setzen; die alte wird gemerkt und nach $restoreSeconds zurückgestellt. */
    protected function EchoTempVolume(int $device, int $volume, int $restoreSeconds): void
    {
        if ($volume <= 0) {
            return;
        }
        $restore = json_decode($this->ReadAttributeString('EchoRestore'), true) ?: [];
        $key = (string) $device;
        if ($restoreSeconds > 0 && !array_key_exists($key, $restore)) {
            $current = $this->EchoCurrentVolume($device);
            if ($current !== null && $current !== $volume) {
                $restore[$key] = $current;
            }
        }
        $this->EchoCall('SetVolume', $device, min(100, $volume));
        $this->WriteAttributeString('EchoRestore', json_encode($restore));
        if ($restoreSeconds > 0 && count($restore) > 0) {
            $this->SetTimerInterval('EchoRestore', $restoreSeconds * 1000);
        }
    }

    /** Gemerkte Lautstärken zurückstellen. */
    protected function EchoRestoreVolumes(): void
    {
        $this->SetTimerInterval('EchoRestore', 0);
        $restore = json_decode($this->ReadAttributeString('EchoRestore'), true) ?: [];
        $this->WriteAttributeString('EchoRestore', '{}');
        foreach ($restore as $device => $volume) {
            $this->EchoCall('SetVolume', (int) $device, (int) $volume);
        }
    }

    /** Ein Gerät nicht mehr zurückstellen (z. B. weil gerade Musik mit eigener Lautstärke läuft). */
    protected function EchoForgetVolume(int $device): void
    {
        $restore = json_decode($this->ReadAttributeString('EchoRestore'), true) ?: [];
        unset($restore[(string) $device]);
        $this->WriteAttributeString('EchoRestore', json_encode($restore));
    }

    /** Liste [Name, InstanceID, ...] aus einer Formular-Liste; nur vorhandene Instanzen, optional gefiltert nach Spalte. */
    protected function EchoDevices(string $property, string $flag = ''): array
    {
        $list = json_decode($this->ReadPropertyString($property), true);
        $result = [];
        foreach (is_array($list) ? $list : [] as $row) {
            $id = (int) ($row['InstanceID'] ?? 0);
            if ($id > 0 && IPS_InstanceExists($id) && ($flag === '' || !empty($row[$flag]))) {
                $result[] = $id;
            }
        }
        return $result;
    }

    /** Eigenes Skript mit Werten in $_IPS aufrufen. */
    protected function RunUserScript(int $script, array $values): bool
    {
        if ($script <= 0 || !IPS_ScriptExists($script)) {
            return false;
        }
        try {
            IPS_RunScriptEx($script, $values);
            return true;
        } catch (Throwable $e) {
            $this->LogMessage('Skript ' . $script . ': ' . $e->getMessage(), KL_WARNING);
            return false;
        }
    }
}
