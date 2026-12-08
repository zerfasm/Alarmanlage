<?php

declare(strict_types=1);

/**
 * Alarmanruf über die Symcon-VoIP-Instanz (IP-Telefon an der FRITZ!Box).
 *
 * Anrufkette: Die Zielnummern werden nacheinander angerufen, in mehreren Durchgängen.
 * Nimmt jemand ab, hört er die Ansage (Text-to-Speech oder eigene WAV-Datei), mehrmals.
 * Mit der Taste 1 bestätigt er den Alarm, dann endet die Kette. Ohne Bestätigung (z. B. Mailbox)
 * geht es mit der nächsten Nummer weiter. Unscharf schalten beendet die Kette ebenfalls.
 *
 * Die ausgehende Rufnummer legt das IP-Telefon in der FRITZ!Box fest, auf dem die VoIP-Instanz angemeldet ist.
 * Tastendrücke (DTMF) und "Ansage fertig" kommen nur über das Verarbeitungsskript der VoIP-Instanz an:
 * dort ALARM_VoIPEvent($id, $_IPS['EVENT'], $_IPS['CONNECTION'], $_IPS['DATA'] ?? '') aufrufen.
 */
trait CallTrait
{
    /** Vom Verarbeitungsskript der VoIP-Instanz: Ereignisse weiterreichen (DTMF, PlayFinish, Connect, Disconnect). */
    public function VoIPEvent(string $Event, int $Connection, string $Data): bool
    {
        $job = $this->CallJob();
        if (($job['conn'] ?? -1) !== $Connection) {
            return false;
        }
        switch ($Event) {
            case 'DTMF':
                if (trim($Data) === trim($this->Cfg('CallAckKey'))) {
                    $this->CallAcknowledged($job);
                }
                return true;
            case 'PlayFinish':
                $job['playEnd'] = time();
                $this->WriteAttributeString('CallJob', json_encode($job));
                return true;
        }
        return true;
    }

    /** Formular-Knopf: Testanruf bei der ersten Zielnummer (mit Ansage "Test"). */
    public function TestCall(): string
    {
        $problem = $this->CallProblem();
        if ($problem !== '') {
            return $problem;
        }
        $numbers = $this->CallNumbers();
        $hints = $this->CallHints();
        $this->StartCallChain('TEST, ' . date('H:i'), [$numbers[0]], 1, true);
        $job = $this->CallJob();
        if (($job['error'] ?? '') !== '') {
            array_unshift($hints, 'Wählen fehlgeschlagen: ' . $job['error']);
        } elseif (($job['wave'] ?? '') === '') {
            $hints[] = 'Keine Ansage: Text-to-Speech-Instanz wählen oder WAV-Datei eintragen (Meldungen-Log prüfen).';
        }
        $text = 'Testanruf bei ' . $numbers[0]['name'] . ' (' . $numbers[0]['number'] . ') gestartet.';
        if ($hints !== []) {
            $text .= "\n\nAchtung:\n- " . implode("\n- ", $hints);
        }
        return $text;
    }

    /** Hinweise zur Einrichtung, die den Anruf stören (VoIP nicht aktiv, Verarbeitungsskript fehlt, keine Ansage). */
    private function CallHints(): array
    {
        $hints = [];
        $voip = $this->ReadPropertyInteger('CallVoIP');
        $status = (int) (IPS_GetInstance($voip)['InstanceStatus'] ?? 102);
        if ($status !== 102) {
            $hints[] = 'Die VoIP-Instanz #' . $voip . ' ist nicht aktiv (Status ' . $status . '). Ist das IP-Telefon in der FRITZ!Box angemeldet?';
        }
        // Verarbeitungsskript der VoIP-Instanz: ohne gültiges Skript kommen Taste 1 und "Ansage fertig" nicht an
        $config = json_decode((string) @IPS_GetConfiguration($voip), true) ?: [];
        foreach ($config as $key => $value) {
            if (!is_int($value) || stripos((string) $key, 'script') === false) {
                continue;
            }
            if ($value <= 0) {
                $hints[] = 'In der VoIP-Instanz ist kein Verarbeitungsskript gewählt, Taste ' . $this->Cfg('CallAckKey') . ' wird nicht erkannt (INSTALLATION.md, Abschnitt 6).';
            } elseif (!IPS_ScriptExists($value)) {
                $hints[] = 'Das Verarbeitungsskript #' . $value . ' der VoIP-Instanz existiert nicht mehr. Neues Skript anlegen und in der VoIP-Instanz auswählen (INSTALLATION.md, Abschnitt 6).';
            } elseif (stripos((string) @IPS_GetScriptContent($value), 'ALARM_VoIPEvent') === false) {
                $hints[] = 'Im Verarbeitungsskript #' . $value . ' fehlt die Zeile ALARM_VoIPEvent(' . $this->InstanceID . ', ...), Taste ' . $this->Cfg('CallAckKey') . ' wird nicht erkannt.';
            }
        }
        $own = trim($this->ReadPropertyString('CallWaveFile'));
        if ($own !== '' && !is_file($own)) {
            $hints[] = 'Die WAV-Datei ' . $own . ' wurde nicht gefunden.';
        }
        return $hints;
    }

    /** Leerer Text = alles bereit, sonst was fehlt. */
    private function CallProblem(): string
    {
        $voip = $this->ReadPropertyInteger('CallVoIP');
        if ($voip <= 0 || !IPS_InstanceExists($voip)) {
            return 'Keine VoIP-Instanz ausgewählt.';
        }
        if (count($this->CallNumbers()) === 0) {
            return 'Keine Zielnummer eingetragen.';
        }
        return '';
    }

    /** "Mike 0171 1234567, 0160 7654321" -> [['name' => 'Mike', 'number' => '01711234567'], ...] */
    private function CallNumbers(): array
    {
        $result = [];
        foreach (preg_split('/[,;\n]+/', $this->Cfg('CallNumbers')) ?: [] as $entry) {
            $entry = trim($entry);
            if (!preg_match('/^(.*?)(\+?[\d*#][\d\s\/\-*#]{1,})$/u', $entry, $m)) {
                continue;
            }
            $number = preg_replace('/[^\d+*#]/', '', $m[2]);
            $name = trim($m[1], " :=-\t");
            $result[] = ['name' => $name !== '' ? $name : $number, 'number' => $number];
        }
        return $result;
    }

    private function CallJob(): array
    {
        return json_decode($this->ReadAttributeString('CallJob'), true) ?: [];
    }

    /** Startet die Anrufkette (läuft im Timer "Call", Takt 1 s). */
    private function StartCallChain(string $reason, ?array $numbers = null, ?int $rounds = null, bool $test = false): bool
    {
        if (!$test && (!$this->Cfg('AlarmCall') || $this->CallProblem() !== '')) {
            return false;
        }
        if (!$test && ($this->CallJob()['active'] ?? false)) {
            return true;
        }
        $numbers = $numbers ?? $this->CallNumbers();
        $wave = $this->CallWave($reason);
        $this->WriteAttributeString('CallJob', json_encode([
            'active'  => true,
            'numbers' => $numbers,
            'idx'     => 0,
            'round'   => 0,
            'rounds'  => max(1, $rounds ?? $this->Cfg('CallRounds')),
            'phase'   => 'dial',
            'conn'    => -1,
            'since'   => 0,
            'plays'   => 0,
            'playEnd' => 0,
            'wave'    => $wave,
            'length'  => $this->WaveSeconds($wave),
            'reason'  => $reason,
            'test'    => $test
        ]));
        $this->AddLog(($test ? 'Testanruf' : 'Alarmanruf') . ' gestartet: ' . implode(', ', array_column($numbers, 'name')), 'alarm');
        $this->SetTimerInterval('Call', 1000);
        $this->OnCallTick();
        return true;
    }

    private function StopCallChain(string $why): void
    {
        $job = $this->CallJob();
        $this->SetTimerInterval('Call', 0);
        if (!($job['active'] ?? false)) {
            return;
        }
        $this->CallHangUp($job);
        $this->WriteAttributeString('CallJob', '{}');
        $this->AddLog('Alarmanruf beendet: ' . $why, 'alarm');
    }

    private function OnCallTick(): void
    {
        $job = $this->CallJob();
        if (!($job['active'] ?? false)) {
            $this->SetTimerInterval('Call', 0);
            return;
        }
        $voip = $this->ReadPropertyInteger('CallVoIP');
        $now = time();
        switch ($job['phase']) {
            case 'dial':
                $target = $job['numbers'][$job['idx']];
                // Vorwahl der FRITZ!Box (z. B. *122#) wählt die ausgehende Rufnummer für diesen Anruf
                $dial = preg_replace('/\s+/', '', $this->Cfg('CallPrefix')) . $target['number'];
                $job['error'] = '';
                try {
                    $conn = @VoIP_Connect($voip, $dial);
                    $job['conn'] = is_numeric($conn) ? (int) $conn : -1;
                    if ($job['conn'] < 0) {
                        $job['error'] = 'VoIP_Connect lieferte keine Verbindung';
                    }
                } catch (Throwable $e) {
                    $job['conn'] = -1;
                    $job['error'] = $e->getMessage();
                }
                $job['phase'] = 'ring';
                $job['since'] = $now;
                $this->AddLog('Anruf ' . $target['name'] . ': wähle ' . $dial . ($job['error'] !== '' ? ' – Fehler: ' . $job['error'] : ''), 'info');
                if ($job['error'] !== '') {
                    $this->LogMessage('Alarmanruf: ' . $job['error'], KL_WARNING);
                }
                break;

            case 'ring':
                $c = $this->CallConnection($voip, $job['conn']);
                if ($c['Connected'] ?? false) {
                    $this->AddLog('Anruf ' . $job['numbers'][$job['idx']]['name'] . ': angenommen, Ansage läuft', 'info');
                    $job['phase'] = 'talk';
                    $job['plays'] = 0;
                    $job = $this->CallPlay($voip, $job);
                } elseif ($job['conn'] < 0) {
                    $job = $this->CallNext($job, 'Wählen fehlgeschlagen');
                } elseif ($c['Disconnected'] ?? false) {
                    $job = $this->CallNext($job, 'abgelehnt oder besetzt (aufgelegt nach ' . ($now - $job['since']) . ' s)');
                } elseif ($now - $job['since'] >= max(5, $this->Cfg('CallRingSeconds'))) {
                    $job = $this->CallNext($job, 'nicht abgenommen');
                }
                break;

            case 'talk':
                $c = $this->CallConnection($voip, $job['conn']);
                if ($c['Disconnected'] ?? true) {
                    $job = $this->CallNext($job, 'aufgelegt ohne Bestätigung');
                    break;
                }
                $done = $job['playEnd'] > 0 || $now - $job['since'] >= $job['length'] + 2;
                if ($done) {
                    if ($job['plays'] < max(1, $this->Cfg('CallRepeat'))) {
                        $job = $this->CallPlay($voip, $job);
                    } elseif ($now - $job['since'] >= 8 || $job['playEnd'] > 0 && $now - $job['playEnd'] >= 8) {
                        // nach der letzten Ansage noch kurz auf die Taste warten
                        $job = $this->CallNext($job, 'nicht bestätigt');
                    }
                }
                break;
        }
        if ($job !== []) {
            $this->WriteAttributeString('CallJob', json_encode($job));
        }
    }

    private function CallConnection(int $voip, int $conn): array
    {
        if ($conn < 0) {
            return ['Disconnected' => true];
        }
        try {
            return (array) VoIP_GetConnection($voip, $conn);
        } catch (Throwable $e) {
            return ['Disconnected' => true];
        }
    }

    private function CallPlay(int $voip, array $job): array
    {
        $job['plays']++;
        $job['since'] = time();
        $job['playEnd'] = 0;
        if ($job['wave'] !== '') {
            try {
                VoIP_PlayWave($voip, $job['conn'], $job['wave']);
            } catch (Throwable $e) {
                $this->LogMessage('Ansage: ' . $e->getMessage(), KL_WARNING);
            }
        }
        return $job;
    }

    /** Nächste Nummer bzw. nächster Durchgang; nach dem letzten Durchgang Ende. */
    private function CallNext(array $job, string $why): array
    {
        $target = $job['numbers'][$job['idx']];
        $this->AddLog('Anruf ' . $target['name'] . ': ' . $why, 'info');
        $this->CallHangUp($job);
        $job['idx']++;
        if ($job['idx'] >= count($job['numbers'])) {
            $job['idx'] = 0;
            $job['round']++;
        }
        if ($job['round'] >= $job['rounds']) {
            $this->SetTimerInterval('Call', 0);
            $this->WriteAttributeString('CallJob', '{}');
            $this->AddLog(($job['test'] ? 'Testanruf' : 'Alarmanruf') . ' beendet, niemand hat bestätigt', 'alarm');
            if (!$job['test']) {
                $this->Notify('info', 'Alarmanruf', 'Alarmanruf beendet, niemand hat mit Taste ' . $this->Cfg('CallAckKey') . ' bestätigt.');
            }
            return [];
        }
        $job['phase'] = 'dial';
        $job['conn'] = -1;
        $job['since'] = time();
        return $job;
    }

    private function CallAcknowledged(array $job): void
    {
        $target = $job['numbers'][$job['idx']] ?? ['name' => '?'];
        $this->CallHangUp($job);
        $this->SetTimerInterval('Call', 0);
        $this->WriteAttributeString('CallJob', '{}');
        $this->AddLog('Alarmanruf bestätigt von ' . $target['name'], 'alarm');
        if (!$job['test']) {
            $this->Notify('info', 'Alarmanruf bestätigt', $target['name'] . ' hat den Alarm am Telefon bestätigt.');
        }
    }

    private function CallHangUp(array $job): void
    {
        if (($job['conn'] ?? -1) >= 0) {
            try {
                @VoIP_Disconnect($this->ReadPropertyInteger('CallVoIP'), $job['conn']);
            } catch (Throwable $e) {
            }
        }
    }

    /** Ansage-Datei: eigene WAV-Datei oder per Text-to-Speech erzeugt (8 kHz, 16 Bit, mono). */
    private function CallWave(string $reason): string
    {
        $own = trim($this->ReadPropertyString('CallWaveFile'));
        if ($own !== '') {
            return $own;
        }
        $tts = $this->ReadPropertyInteger('CallTTS');
        if ($tts <= 0 || !IPS_InstanceExists($tts) || !function_exists('TTS_GenerateFile')) {
            $this->AddLog('Anruf: keine Ansage (keine Text-to-Speech-Instanz gewählt)', 'info');
            return '';
        }
        $text = $this->FillText($this->Cfg('CallText'), ['melder' => $reason, 'taste' => $this->Cfg('CallAckKey')]);
        $file = IPS_GetKernelDir() . 'media' . DIRECTORY_SEPARATOR . 'alarmanruf_' . $this->InstanceID . '.wav';
        try {
            if (TTS_GenerateFile($tts, $text, $file, 6)) {
                return $file;
            }
            $this->AddLog('Anruf: Text-to-Speech konnte keine Ansage erzeugen', 'info');
        } catch (Throwable $e) {
            $this->LogMessage('Text-to-Speech: ' . $e->getMessage(), KL_WARNING);
            $this->AddLog('Anruf: Text-to-Speech-Fehler: ' . $e->getMessage(), 'info');
        }
        return '';
    }

    /** Länge einer WAV-Datei in Sekunden (8 kHz, 16 Bit, mono = 16000 Byte/s); ohne Datei 10 s Klingeln am Ohr. */
    private function WaveSeconds(string $file): int
    {
        if ($file === '' || !is_file($file)) {
            return 10;
        }
        $header = (string) @file_get_contents($file, false, null, 0, 44);
        $rate = strlen($header) >= 32 ? unpack('V', substr($header, 28, 4))[1] : 16000;
        return max(2, (int) ceil((filesize($file) - 44) / max(1, $rate)));
    }
}
