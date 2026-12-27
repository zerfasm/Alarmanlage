<?php

declare(strict_types=1);

/**
 * Ab v1.9.21: Optionale PIN für die Bedienung der Alarmzentrale in der Visualisierung.
 *
 * Ohne PIN bleibt alles wie bisher. Mit PIN brauchen Quittieren, ein anderer Modus, "Trotzdem scharf" und
 * "Haustür freigeben" die PIN, solange die Anlage scharf ist: Der Tipp auf den Knopf wird 60 s lang gemerkt und
 * mit der Eingabe in "PIN eingeben" ausgeführt. Die PIN allein (ohne Knopf vorher) quittiert.
 * Einstellungen lassen sich dann nur im unscharfen Zustand ändern.
 *
 * Gespeichert wird nur ein Hash. Die Eingabe steht weder in einer Variable noch im Protokoll.
 * Taster, Handy-Ankunft und die Funktionen ALARM_… für eigene Skripte brauchen keine PIN.
 */
trait PinTrait
{
    private static int $PIN_WAIT = 60;
    private static int $PIN_TRIES = 5;
    private static int $PIN_LOCK = 300;

    private function RegisterPinAttributes(): void
    {
        $this->RegisterAttributeString('PinHash', '');
        $this->RegisterAttributeString('PinPending', '{}');
        $this->RegisterAttributeInteger('PinFails', 0);
        $this->RegisterAttributeInteger('PinLockedUntil', 0);
    }

    /** PIN setzen oder ändern (4 bis 12 Ziffern). Knopf im Formular, nur in der Konsole. */
    public function SetPin(string $Pin): string
    {
        $pin = trim($Pin);
        if (!preg_match('/^\d{4,12}$/', $pin)) {
            return 'Nicht gespeichert: Die PIN braucht 4 bis 12 Ziffern.';
        }
        $this->StorePin(password_hash($pin, PASSWORD_DEFAULT));
        $this->AddLog('PIN für die Bedienung gesetzt', 'info');
        return 'PIN gespeichert. In der Visualisierung gibt es jetzt das Feld „PIN eingeben“ direkt an der Alarmzentrale.';
    }

    /** PIN löschen: Bedienung wieder ohne PIN. */
    public function RemovePin(): string
    {
        $this->StorePin('');
        $this->AddLog('PIN für die Bedienung gelöscht', 'info');
        return 'PIN gelöscht. Entschärfen und Quittieren gehen wieder ohne PIN.';
    }

    private function StorePin(string $hash): void
    {
        $this->WithLock('Zustand', function () use ($hash) {
            $this->WriteAttributeString('PinHash', $hash);
            $this->WriteAttributeString('PinPending', '{}');
            $this->WriteAttributeInteger('PinFails', 0);
            $this->WriteAttributeInteger('PinLockedUntil', 0);
            $this->MaintainPinVariable();
        });
        $this->ReloadForm();
    }

    private function PinActive(): bool
    {
        return $this->ReadAttributeString('PinHash') !== '';
    }

    /** Das Eingabefeld gibt es nur, wenn eine PIN gesetzt ist. */
    private function MaintainPinVariable(): void
    {
        if ($this->PinActive()) {
            $this->RegisterVar('string', 'PinEingabe', 'PIN eingeben (Quittieren / Unscharf)', '', 122, true);
        } elseif (@IPS_GetObjectIDByIdent('PinEingabe', $this->InstanceID) !== false) {
            $this->UnregisterVariable('PinEingabe');
        }
    }

    private function PinText(): string
    {
        return $this->PinActive()
            ? 'PIN ist gesetzt. Entschärfen und Quittieren in der Visualisierung brauchen die PIN.'
            : 'Keine PIN gesetzt: Wer die Visualisierung öffnen kann, kann auch entschärfen.';
    }

    /** Ziel für einen Tipp auf die Mitteilung: PIN-Feld, sonst Quittieren. */
    private function AckTarget(): int
    {
        return $this->FindVar($this->PinActive() ? 'PinEingabe' : 'Quittieren');
    }

    private function AckHint(): string
    {
        return $this->PinActive() ? 'die PIN eingeben' : '„Quittieren“ antippen';
    }

    /** Scharf im Sinn der PIN: Während der Ausgangsverzögerung geht Abbrechen noch ohne. */
    private function PinArmed(): bool
    {
        return $this->PinActive() && !in_array($this->GetVar('Zustand'), [self::S_DISARMED, self::S_EXIT], true);
    }

    /**
     * Bedienung aus der Visualisierung prüfen. false = noch nicht ausführen.
     * Bei den Knöpfen wird die Aktion gemerkt, bei Einstellungen abgelehnt.
     */
    private function PinAllows(string $ident, $value): bool
    {
        if (!$this->PinArmed()) {
            return true;
        }
        if ($ident === 'AlexaSchloss') {
            if ($value || $this->ReadPropertyBoolean('PinAllowAlexa')) {
                return true;
            }
            $this->AddLog('Aufschließen über Alexa abgelehnt: Es ist eine PIN gesetzt', 'disarm');
            $this->SyncAlexaLock();
            return false;
        }
        if (in_array($ident, ['Modus', 'Quittieren', 'TrotzdemScharf', 'TuerFreigabe'], true)) {
            $pending = json_decode($this->ReadAttributeString('PinPending'), true) ?: [];
            $this->WriteAttributeString('PinPending', json_encode(['ident' => $ident, 'value' => (int) $value, 'until' => time() + self::$PIN_WAIT]));
            if ((int) ($pending['until'] ?? 0) < time()) {
                $this->AddLog('Bedienung in der App: wartet auf die PIN', 'disarm');
                $this->Notify('info', 'PIN nötig', 'Bitte innerhalb von ' . self::$PIN_WAIT . ' s die PIN eingeben.', $this->AckTarget());
            }
            return false;
        }
        if ($ident === 'ProtokollLeeren' || strpos($ident, 'Cfg') === 0) {
            $this->AddLog('Änderung in der App abgelehnt: Mit PIN erst entschärfen, dann Einstellungen ändern', 'disarm');
            return false;
        }
        return true;
    }

    /** Eingabe in "PIN eingeben". */
    private function OnPin(string $input): void
    {
        if (!$this->PinActive()) {
            return;
        }
        $now = time();
        if ($this->ReadAttributeInteger('PinLockedUntil') > $now) {
            $this->AddLog('PIN-Eingabe gesperrt bis ' . date('H:i', $this->ReadAttributeInteger('PinLockedUntil')), 'disarm');
            return;
        }
        if (!password_verify(trim($input), $this->ReadAttributeString('PinHash'))) {
            $fails = $this->ReadAttributeInteger('PinFails') + 1;
            if ($fails < self::$PIN_TRIES) {
                $this->WriteAttributeInteger('PinFails', $fails);
                $this->AddLog('Falsche PIN (' . $fails . ' von ' . self::$PIN_TRIES . ')', 'disarm');
                return;
            }
            $this->WriteAttributeInteger('PinFails', 0);
            $this->WriteAttributeInteger('PinLockedUntil', $now + self::$PIN_LOCK);
            $this->AddLog('Falsche PIN (' . $fails . ' von ' . self::$PIN_TRIES . '): Eingabe ' . intdiv(self::$PIN_LOCK, 60) . ' min gesperrt', 'fault');
            $this->Notify('warn', 'PIN gesperrt', $fails . '-mal falsche PIN. Eingabe gesperrt bis ' . date('H:i', $now + self::$PIN_LOCK) . '.');
            return;
        }
        $this->WriteAttributeInteger('PinFails', 0);
        $pending = json_decode($this->ReadAttributeString('PinPending'), true) ?: [];
        $this->WriteAttributeString('PinPending', '{}');
        if ((int) ($pending['until'] ?? 0) >= $now) {
            $this->Operate((string) $pending['ident'], (int) $pending['value']);
        } else {
            $this->Operate('Quittieren', 1);
        }
    }
}
