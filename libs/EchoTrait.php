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
    /** Ab v1.9.9: Grund des letzten Fehlschlags von EchoCall (für das Protokoll). */
    protected string $echoError = '';

    /** Ruft ECHOREMOTE_<Funktion>(Gerät, ...) auf. false, wenn Gerät oder Modul fehlt oder ein Fehler kam. */
    protected function EchoCall(string $function, int $device, ...$args): bool
    {
        $this->echoError = '';
        if ($device <= 0 || !IPS_InstanceExists($device)) {
            $this->echoError = 'Echo-Instanz ' . $device . ' gibt es nicht';
            return false;
        }
        $full = 'ECHOREMOTE_' . $function;
        if (!function_exists($full)) {
            $this->echoError = 'Echo Remote ist nicht installiert';
            $this->LogMessage('Echo Remote ist nicht installiert (' . $full . ' fehlt)', KL_WARNING);
            return false;
        }
        try {
            if ($full($device, ...$args) !== false) {
                return true;
            }
            $this->echoError = 'Echo Remote meldet Fehler (Echo offline, Amazon-Anmeldung im Echo-IO abgelaufen oder Amazon hat die Anfrage abgelehnt)';
            return false;
        } catch (Throwable $e) {
            $this->echoError = $e->getMessage();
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

    /**
     * Lautstärke vorübergehend setzen; die alte wird gemerkt und nach $restoreSeconds zurückgestellt.
     *
     * Ab v1.9.6 merkt sich das Modul die ursprüngliche Lautstärke je Echo für ALLE Instanzen gemeinsam
     * (zwei Wohnungen mit demselben Echo, Alarmzentrale und Simulation). Sonst merkt sich die zweite Ansage
     * die schon erhöhte Lautstärke der ersten als "alt" und der Echo bliebe laut. Zurückgestellt wird,
     * wenn die letzte Instanz fertig ist.
     */
    protected function EchoTempVolume(int $device, int $volume, int $restoreSeconds): void
    {
        if ($volume <= 0) {
            return;
        }
        $restore = json_decode($this->ReadAttributeString('EchoRestore'), true) ?: [];
        $key = (string) $device;
        if ($restoreSeconds > 0) {
            $original = $this->EchoShared(function (array &$map) use ($device, $key, $volume, $restoreSeconds) {
                $map[$key] ??= ['volume' => null, 'owners' => [], 'speakUntil' => 0];
                if ($map[$key]['volume'] === null) {
                    $current = $this->EchoCurrentVolume($device);
                    $map[$key]['volume'] = ($current !== null && $current !== $volume) ? $current : null;
                }
                if ($map[$key]['volume'] !== null) {
                    $map[$key]['owners'][(string) $this->InstanceID] = time() + $restoreSeconds;
                }
                return $map[$key]['volume'];
            });
            if ($original !== null) {
                $restore[$key] = $original;
            }
        }
        $this->EchoCall('SetVolume', $device, min(100, $volume));
        $this->WriteAttributeString('EchoRestore', json_encode($restore));
        if ($restoreSeconds > 0 && count($restore) > 0) {
            $this->SetTimerInterval('EchoRestore', $restoreSeconds * 1000);
        }
    }

    /** Gemerkte Lautstärken zurückstellen (nur, wenn keine andere Instanz den Echo gerade noch braucht). */
    protected function EchoRestoreVolumes(): void
    {
        $this->SetTimerInterval('EchoRestore', 0);
        $restore = json_decode($this->ReadAttributeString('EchoRestore'), true) ?: [];
        $this->WriteAttributeString('EchoRestore', '{}');
        foreach ($restore as $device => $volume) {
            $key = (string) $device;
            $target = $this->EchoShared(function (array &$map) use ($key, $volume) {
                if (!isset($map[$key])) {
                    return (int) $volume; // gemerkt vor v1.9.6
                }
                unset($map[$key]['owners'][(string) $this->InstanceID]);
                // Instanzen, die seit über 10 min hätten zurückstellen müssen (gelöscht, abgestürzt), zählen nicht mehr.
                $map[$key]['owners'] = array_filter($map[$key]['owners'], fn ($until) => (int) $until > time() - 600);
                if (count($map[$key]['owners']) > 0) {
                    return null;
                }
                $original = $map[$key]['volume'];
                $map[$key]['volume'] = null;
                return $original === null ? null : (int) $original;
            });
            if ($target !== null) {
                $this->EchoCall('SetVolume', (int) $device, $target);
            }
        }
    }

    /** Ein Gerät nicht mehr zurückstellen (z. B. weil gerade Musik mit eigener Lautstärke läuft). */
    protected function EchoForgetVolume(int $device): void
    {
        $restore = json_decode($this->ReadAttributeString('EchoRestore'), true) ?: [];
        $key = (string) $device;
        unset($restore[$key]);
        $this->WriteAttributeString('EchoRestore', json_encode($restore));
        $this->EchoShared(function (array &$map) use ($key) {
            if (isset($map[$key])) {
                unset($map[$key]['owners'][(string) $this->InstanceID]);
                if (count($map[$key]['owners']) === 0) {
                    $map[$key]['volume'] = null;
                }
            }
            return null;
        });
    }

    /**
     * Ab v1.9.6: Zwei Wohnungen mit demselben Echo sollen sich nicht ins Wort fallen. Spricht der Echo laut
     * Schätzung noch (ca. 1 s plus 0,08 s je Zeichen), wartet die Ansage höchstens $maxWait Sekunden.
     */
    protected function EchoWaitTurn(int $device, string $text, int $maxWait): void
    {
        $key = (string) $device;
        $wait = $this->EchoShared(function (array &$map) use ($key, $text, $maxWait) {
            $map[$key] ??= ['volume' => null, 'owners' => [], 'speakUntil' => 0];
            // Nur auf die ANDERE Instanz warten; die eigenen Ansagen folgen wie bisher direkt aufeinander.
            $other = (int) ($map[$key]['speaker'] ?? 0) !== $this->InstanceID;
            $busy = $other ? max(0, (int) ($map[$key]['speakUntil'] ?? 0) - time()) : 0;
            $wait = $busy <= $maxWait ? $busy : 0;
            $map[$key]['speaker'] = $this->InstanceID;
            $map[$key]['speakUntil'] = time() + $wait + 1 + (int) ceil(mb_strlen($text) * 0.08);
            return $wait;
        });
        if ($wait > 0) {
            $this->SendDebug('Ansage', 'Echo ' . $device . ' spricht noch, warte ' . $wait . ' s', 0);
            IPS_Sleep($wait * 1000);
        }
    }

    /** Gemeinsamer Speicher aller Instanzen der Bibliothek für die Echos (Datei im Symcon-Verzeichnis, gesperrt). */
    private function EchoShared(callable $work)
    {
        $file = IPS_GetKernelDir() . 'alarmanlage_echo.json';
        $locked = IPS_SemaphoreEnter('Alarmanlage.Echo', 3000);
        try {
            $map = is_file($file) ? (json_decode((string) @file_get_contents($file), true) ?: []) : [];
            $before = $map;
            $result = $work($map);
            if ($map !== $before) {
                @file_put_contents($file, json_encode($map));
            }
            return $result;
        } finally {
            if ($locked) {
                IPS_SemaphoreLeave('Alarmanlage.Echo');
            }
        }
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
