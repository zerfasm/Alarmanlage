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

    /** Ab v2.0.11: Der letzte Fehlschlag von EchoCall ist vorübergehend (Amazon bremst, 429), ein neuer Versuch lohnt sich. */
    protected bool $echoRetry = false;

    /**
     * Ruft ECHOREMOTE_<Funktion>(Gerät, ...) auf. false, wenn Gerät oder Modul fehlt oder ein Fehler kam.
     *
     * Ab v2.0.11 werden Warnungen aus Echo Remote hier abgefangen: Sonst steht jede kurze Bremse von Amazon
     * („Too Many Requests (429)“) rot im Meldungsfenster, auch wenn Echo Remote es 3 s später selbst geschafft hat.
     */
    protected function EchoCall(string $function, int $device, ...$args): bool
    {
        $this->echoError = '';
        $this->echoRetry = false;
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
        $messages = '';
        set_error_handler(function (int $level, string $text) use (&$messages): bool {
            if (error_reporting() & $level) { // mit @ unterdrückte Meldungen zählen nicht
                $messages .= ' ' . $text;
            }
            return true;
        });
        $reporting = error_reporting(E_ALL); // auch erkennen, wenn der Aufrufer dieses Moduls selbst @ benutzt
        try {
            $ok = $full($device, ...$args) !== false;
        } catch (Throwable $e) {
            $ok = false;
            $messages .= ' ' . $e->getMessage();
        } finally {
            error_reporting($reporting);
            restore_error_handler();
        }
        $messages = trim((string) preg_replace('/\s+/u', ' ', strip_tags($messages)));
        $limited = preg_match('/too many|rate exceeded|\b429\b/i', $messages) === 1;
        // ECHOREMOTE_SetVolume meldet auch dann Erfolg, wenn Amazon den Befehl (/api/np/command) mit 429 abgelehnt hat.
        if ($ok && $limited && strpos($messages, '/api/np/command') !== false) {
            $ok = false;
        }
        if ($messages !== '') {
            $this->SendDebug('Alexa ' . $function, $messages, 0);
        }
        if ($ok) {
            if ($messages !== '' && !$limited) {
                $this->LogMessage('Alexa ' . $function . ' auf ' . $device . ': ' . mb_strimwidth($messages, 0, 300, '…'), KL_WARNING);
            }
            return true;
        }
        // Ab v2.0.13 nur wiederholen, wenn Amazon sicher abgelehnt hat. Bei Zeitüberschreitung (auch nach einem 429 im
        // ersten Versuch von Echo Remote) oder ohne Grund könnte die Ansage schon gesprochen sein und käme doppelt.
        $limited = $limited && preg_match('/Error: ?\\(\\d+\\)|timed out/i', $messages) !== 1;
        $this->echoRetry = $limited;
        if ($limited) {
            $this->echoError = 'Amazon nimmt gerade keine weiteren Anfragen an (429)';
        } elseif ($messages !== '') {
            $this->echoError = mb_strimwidth($messages, 0, 300, '…');
        } else {
            $this->echoError = 'Echo Remote meldet Fehler (Echo offline, Amazon-Anmeldung im Echo-IO abgelaufen oder Amazon hat die Anfrage abgelehnt)';
        }
        $this->LogMessage('Alexa ' . $function . ' auf ' . $device . ': ' . $this->echoError, $limited ? KL_NOTIFY : KL_WARNING);
        return false;
    }

    /** Ab v2.0.11: Echos nach ihrem Echo-IO (Amazon-Konto) gruppieren; je Gruppe genügt eine gemeinsame Anfrage. */
    protected function EchoGroups(array $devices): array
    {
        $groups = [];
        foreach ($devices as $device) {
            $groups[(int) IPS_GetInstance($device)['ConnectionID']][] = $device;
        }
        return array_values($groups);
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
        $tries = (int) $this->GetBuffer('EchoRestoreTries');
        $again = [];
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
            if ($target === null || $this->EchoCall('SetVolume', (int) $device, $target) || !$this->echoRetry || $tries >= 3) {
                continue;
            }
            // Ab v2.0.11: Amazon bremst. Alte Lautstärke weiter merken und gleich noch einmal versuchen, sonst bliebe der Echo laut.
            $again[$key] = $target;
            $this->EchoShared(function (array &$map) use ($key, $target) {
                $map[$key] ??= ['volume' => null, 'owners' => [], 'speakUntil' => 0];
                $map[$key]['volume'] ??= $target;
                $map[$key]['owners'][(string) $this->InstanceID] = time() + 30;
                return null;
            });
        }
        $this->SetBuffer('EchoRestoreTries', count($again) > 0 ? (string) ($tries + 1) : '0');
        if (count($again) > 0) {
            $this->WriteAttributeString('EchoRestore', json_encode($again));
            $this->SetTimerInterval('EchoRestore', 30 * 1000);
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
     * Schätzung noch (ca. 3 s plus 0,08 s je Zeichen), wartet die Ansage höchstens $maxWait Sekunden.
     *
     * Ab v2.0.11 Rückgabe: true, wenn der Echo trotzdem noch mit eigener Lautstärke spricht oder gerade eine vorübergehende Lautstärke hat.
     * Dann darf Echo Remote die Lautstärke nicht selbst zurückstellen (es würde die erhöhte als „alt“ lesen).
     */
    protected function EchoWaitTurn(int $device, string $text, int $maxWait): bool
    {
        $key = (string) $device;
        [$wait, $clash] = $this->EchoShared(function (array &$map) use ($key, $text, $maxWait) {
            $map[$key] ??= ['volume' => null, 'owners' => [], 'speakUntil' => 0];
            $busy = max(0, (int) ($map[$key]['speakUntil'] ?? 0) - time());
            // Nur auf die ANDERE Instanz warten; die eigenen Ansagen folgen wie bisher direkt aufeinander.
            $other = (int) ($map[$key]['speaker'] ?? 0) !== $this->InstanceID;
            $wait = $other && $busy <= $maxWait ? $busy : 0;
            $map[$key]['speaker'] = $this->InstanceID;
            $map[$key]['speakUntil'] = time() + $wait + self::EchoSeconds($text);
            // Nur eine Ansage mit eigener Lautstärke stört, sonst ist die gelesene Lautstärke die richtige.
            return [$wait, ($busy > $wait && ($map[$key]['raised'] ?? true)) || ($map[$key]['volume'] ?? null) !== null];
        });
        if ($wait > 0) {
            $this->SendDebug('Ansage', 'Echo ' . $device . ' spricht noch, warte ' . $wait . ' s', 0);
            IPS_Sleep($wait * 1000);
        }
        return $clash;
    }

    /** Ab v2.0.11: nach der Anfrage festhalten, bis wann die Echos sprechen (die Anfrage selbst kann einige Sekunden dauern). */
    protected function EchoSpoken(array $devices, string $text, bool $ok, bool $raised): void
    {
        $this->EchoShared(function (array &$map) use ($devices, $text, $ok, $raised) {
            foreach ($devices as $device) {
                if (isset($map[(string) $device])) {
                    $map[(string) $device]['speakUntil'] = $ok ? time() + self::EchoSeconds($text) : 0;
                    $map[(string) $device]['raised'] = $raised;
                }
            }
            return null;
        });
    }

    private static function EchoSeconds(string $text): int
    {
        return 3 + (int) ceil(mb_strlen($text) * 0.08);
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
