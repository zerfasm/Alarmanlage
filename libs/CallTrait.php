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
        // Ab v1.9.5 gesperrt: Taste 1 und der Anruftakt dürfen sich nicht gegenseitig den Auftrag überschreiben.
        return $this->WithLock('Zustand', fn () => $this->HandleVoIPEvent($Event, $Connection, $Data));
    }

    private function HandleVoIPEvent(string $Event, int $Connection, string $Data): bool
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
        return $this->WithLock('Zustand', fn () => $this->DoTestCall());
    }

    private function DoTestCall(): string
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

    /** Vorwahl-Code der FRITZ!Box (z. B. *122#). Alles andere (z. B. eine eigene Rufnummer) wird ignoriert. */
    private function CallPrefix(): string
    {
        $prefix = preg_replace('/\s+/', '', $this->Cfg('CallPrefix'));
        return preg_match('/^\*\d{2,4}#$/', $prefix) ? $prefix : '';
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
        $prefix = trim($this->Cfg('CallPrefix'));
        if ($prefix !== '' && $this->CallPrefix() === '') {
            $hints[] = 'Feld "Ausgehende Rufnummer" enthält "' . $prefix . '". Dort gehört nur ein Vorwahl-Code wie *122# hin, keine Rufnummer. Der Eintrag wird ignoriert. Die eigene Nummer stellst du in der FRITZ!Box beim IP-Telefon unter "Ausgehende Anrufe" ein.';
        }
        $tts = $this->ReadPropertyInteger('CallTTS');
        if (trim($this->ReadPropertyString('CallWaveFile')) === '' && $tts > 0 && IPS_InstanceExists($tts)) {
            $ttsStatus = (int) (IPS_GetInstance($tts)['InstanceStatus'] ?? 102);
            if ($ttsStatus !== 102) {
                $hints[] = 'Die Text-to-Speech-Instanz #' . $tts . ' ist nicht aktiv (Status ' . $ttsStatus . '). Dort aktivieren und eine deutsche Stimme wählen.';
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

    /**
     * "Mike 0171 1234567, 0160 7654321" -> [['name' => 'Mike', 'number' => '01711234567'], ...]
     * Ab v1.9.5 braucht der Name einen Buchstaben und ein Leerzeichen bzw. ":" vor der Nummer,
     * damit "Mike2 0171 …" die 2 nicht in die Nummer zieht.
     */
    private function CallNumbers(): array
    {
        $result = [];
        foreach (preg_split('/[,;\n]+/', $this->Cfg('CallNumbers')) ?: [] as $entry) {
            $entry = trim($entry);
            if (!preg_match('/^(?:(.*\pL.*?)[\s:=]+)?(\+?[\d*#][\d\s\/\-*#]{1,})$/u', $entry, $m)) {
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
                $dial = $this->CallPrefix() . $target['number'];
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
                    // erst im nächsten Takt abspielen: direkt nach dem Abnehmen steht der Sprachkanal oft noch nicht
                    $job['phase'] = 'talk';
                    $job['plays'] = 0;
                    $job['since'] = $now;
                    $job['playEnd'] = 0;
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
                if ($job['plays'] === 0) {
                    if ($now - $job['since'] >= 1) {
                        $job = $this->CallPlay($voip, $job);
                    }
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
                $ok = @VoIP_PlayWave($voip, $job['conn'], $job['wave']);
                if ($ok === false) {
                    $this->AddLog('Anruf: Ansage konnte nicht abgespielt werden (' . (error_get_last()['message'] ?? 'VoIP_PlayWave') . ')', 'info');
                }
            } catch (Throwable $e) {
                $this->LogMessage('Ansage: ' . $e->getMessage(), KL_WARNING);
                $this->AddLog('Anruf: Ansage-Fehler: ' . $e->getMessage(), 'info');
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
        $target = IPS_GetKernelDir() . 'media' . DIRECTORY_SEPARATOR . 'alarmanruf_' . $this->InstanceID . '.wav';
        $own = trim($this->ReadPropertyString('CallWaveFile'));
        if ($own !== '') {
            return $this->WaveForVoIP($own, $target);
        }
        $tts = $this->ReadPropertyInteger('CallTTS');
        if ($tts <= 0 || !IPS_InstanceExists($tts) || !function_exists('TTS_GenerateFile')) {
            $this->AddLog('Anruf: keine Ansage (keine Text-to-Speech-Instanz gewählt)', 'info');
            return '';
        }
        $text = $this->FillText($this->Cfg('CallText'), ['melder' => $reason, 'taste' => $this->Cfg('CallAckKey')]);
        // Ab v1.9.6: bei mehreren Wohnungen sagt der Anruf, welche (außer {wohnung} steht schon im Text).
        if ($this->LabelActive() && strpos($this->Cfg('CallText'), '{wohnung}') === false) {
            $text = $this->LabelName() . '. ' . $text;
        }
        $file = IPS_GetKernelDir() . 'media' . DIRECTORY_SEPARATOR . 'alarmanruf_' . $this->InstanceID . '_tts.wav';
        try {
            if (TTS_GenerateFile($tts, $text, $file, 6)) {
                return $this->WaveForVoIP($file, $target);
            }
            $this->AddLog('Anruf: Text-to-Speech konnte keine Ansage erzeugen', 'info');
        } catch (Throwable $e) {
            $this->LogMessage('Text-to-Speech: ' . $e->getMessage(), KL_WARNING);
            $this->AddLog('Anruf: Text-to-Speech-Fehler: ' . $e->getMessage(), 'info');
        }
        return '';
    }

    /**
     * Bringt eine WAV-Datei in das einzige Format, das VoIP_PlayWave abspielt: PCM, 8000 Hz, 16 Bit, mono,
     * mit schlichtem 44-Byte-Kopf (Text-to-Speech liefert oft andere Raten oder Zusatzblöcke).
     */
    private function WaveForVoIP(string $source, string $target): string
    {
        $data = is_file($source) ? (string) @file_get_contents($source) : '';
        if (strlen($data) < 12 || substr($data, 0, 4) !== 'RIFF' || substr($data, 8, 4) !== 'WAVE') {
            $this->AddLog('Anruf: Ansage-Datei fehlt oder ist keine WAV-Datei: ' . $source, 'info');
            return '';
        }
        $fmt = null;
        $pcm = null;
        for ($pos = 12; $pos + 8 <= strlen($data);) {
            $id = substr($data, $pos, 4);
            $size = unpack('V', substr($data, $pos + 4, 4))[1];
            if ($id === 'fmt ') {
                $fmt = unpack('vformat/vchannels/Vrate/Vbyterate/vblock/vbits', substr($data, $pos + 8, 16));
                if ($fmt['format'] === 0xFFFE && $size >= 40) {
                    $fmt['format'] = unpack('v', substr($data, $pos + 32, 2))[1]; // WAVE_FORMAT_EXTENSIBLE
                }
            } elseif ($id === 'data') {
                $pcm = substr($data, $pos + 8, $size);
            }
            $pos += 8 + $size + ($size % 2);
        }
        if ($fmt === null || $pcm === null || !in_array($fmt['format'], [1, 3], true) || !in_array($fmt['bits'], [8, 16, 24, 32], true) || $fmt['channels'] < 1 || $fmt['rate'] < 1) {
            $this->AddLog('Anruf: Ansage-Format wird nicht unterstützt (' . ($fmt === null ? 'kein fmt' : 'Format ' . $fmt['format'] . ', ' . $fmt['bits'] . ' Bit') . ')', 'info');
            return '';
        }
        $info = $fmt['rate'] . ' Hz, ' . $fmt['bits'] . ' Bit, ' . ($fmt['channels'] === 1 ? 'mono' : $fmt['channels'] . ' Kanäle');
        if ($fmt['format'] !== 1 || $fmt['rate'] !== 8000 || $fmt['bits'] !== 16 || $fmt['channels'] !== 1) {
            // Abtastwerte lesen, auf mono mischen, auf 8000 Hz umrechnen
            $bytes = intdiv($fmt['bits'], 8);
            $frame = $bytes * $fmt['channels'];
            $frames = intdiv(strlen($pcm), $frame);
            $mono = [];
            for ($i = 0; $i < $frames; $i++) {
                $sum = 0.0;
                for ($c = 0; $c < $fmt['channels']; $c++) {
                    $o = $i * $frame + $c * $bytes;
                    if ($fmt['format'] === 3) {
                        $v = $bytes === 4 ? unpack('g', substr($pcm, $o, 4))[1] : 0.0;
                    } elseif ($bytes === 1) {
                        $v = (ord($pcm[$o]) - 128) / 128;
                    } elseif ($bytes === 2) {
                        $v = unpack('s', substr($pcm, $o, 2))[1] / 32768;
                    } elseif ($bytes === 3) {
                        $x = ord($pcm[$o]) | (ord($pcm[$o + 1]) << 8) | (ord($pcm[$o + 2]) << 16);
                        $v = ($x >= 0x800000 ? $x - 0x1000000 : $x) / 8388608;
                    } else {
                        $v = unpack('l', substr($pcm, $o, 4))[1] / 2147483648;
                    }
                    $sum += $v;
                }
                $mono[] = $sum / $fmt['channels'];
            }
            $step = $fmt['rate'] / 8000;
            $count = (int) floor(($frames - 1) / $step) + 1;
            $out = '';
            for ($j = 0; $j < $count && $frames > 0; $j++) {
                $x = $j * $step;
                $k = (int) $x;
                $a = $mono[$k];
                $b = $mono[min($k + 1, $frames - 1)];
                $v = $a + ($b - $a) * ($x - $k);
                $out .= pack('v', (int) round(max(-1.0, min(1.0, $v)) * 32767) & 0xFFFF);
            }
            $pcm = $out;
        }
        $wave = 'RIFF' . pack('V', 36 + strlen($pcm)) . 'WAVE'
            . 'fmt ' . pack('VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16)
            . 'data' . pack('V', strlen($pcm)) . $pcm;
        if (@file_put_contents($target, $wave) === false) {
            $this->AddLog('Anruf: Ansage-Datei kann nicht geschrieben werden: ' . $target, 'info');
            return '';
        }
        $this->AddLog('Anruf: Ansage bereit (' . round(strlen($pcm) / 16000, 1) . ' s, Quelle ' . $info . ')', 'info');
        return $target;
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
