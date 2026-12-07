<?php

declare(strict_types=1);

/**
 * Einstellungen als Variablen mit Aktion.
 *
 * Jede Einstellung hat eine Eigenschaft im Formular und eine Variable mit dem Ident "Cfg" + Eigenschaft.
 * Der Formularwert ist der Startwert: Er wird in die Variable geschrieben, wenn sie neu angelegt wird
 * oder wenn sich der Wert im Formular ändert. Danach gilt immer die Variable, sie lässt sich in der
 * App, per Skript (RequestAction) oder in der Konsole ändern.
 *
 * Typen: 'int' (ab 0), 'sint' (auch negativ), 'bool', 'string', 'time' (Uhrzeit, Variable mit Profil ~UnixTimestampTime).
 */
trait SettingsTrait
{
    /** Muss vom Modul geliefert werden: Eigenschaft => [Typ, Name, Profil]. */
    abstract protected function SettingDefinitions(): array;

    protected function MaintainSettings(int $position): void
    {
        $seed = json_decode($this->ReadAttributeString('SettingsSeed'), true);
        $seed = is_array($seed) ? $seed : [];
        foreach ($this->SettingDefinitions() as $prop => [$type, $name, $profile]) {
            $ident = 'Cfg' . $prop;
            $existed = @IPS_GetObjectIDByIdent($ident, $this->InstanceID) !== false;
            switch ($type) {
                case 'bool':
                    $this->RegisterVariableBoolean($ident, $name, $profile, $position++);
                    $form = $this->ReadPropertyBoolean($prop);
                    break;
                case 'string':
                    $this->RegisterVariableString($ident, $name, $profile, $position++);
                    $form = $this->ReadPropertyString($prop);
                    break;
                case 'time':
                    $this->RegisterVariableInteger($ident, $name, $profile, $position++);
                    $form = $this->TimeJsonToSeconds($this->ReadPropertyString($prop));
                    break;
                default:
                    $this->RegisterVariableInteger($ident, $name, $profile, $position++);
                    $form = $this->ReadPropertyInteger($prop);
            }
            $this->EnableAction($ident);
            if (!$existed || !array_key_exists($prop, $seed) || $seed[$prop] !== $form) {
                $this->SetValue($ident, $type === 'time' ? $this->SecondsToTimestamp($form) : $form);
                $seed[$prop] = $form;
            }
        }
        $this->WriteAttributeString('SettingsSeed', json_encode($seed));
    }

    /** Aktueller Wert einer Einstellung (Uhrzeiten als Sekunden seit Mitternacht). */
    protected function Cfg(string $prop)
    {
        $definitions = $this->SettingDefinitions();
        $type = $definitions[$prop][0];
        $value = $this->GetValue('Cfg' . $prop);
        switch ($type) {
            case 'bool':
                return (bool) $value;
            case 'string':
                return (string) $value;
            case 'time':
                return ((int) date('G', (int) $value)) * 3600 + ((int) date('i', (int) $value)) * 60;
            default:
                return (int) $value;
        }
    }

    /** Für RequestAction: true, wenn der Ident eine Einstellung war und gesetzt wurde. */
    protected function HandleSettingAction(string $ident, $value): bool
    {
        if (strpos($ident, 'Cfg') !== 0) {
            return false;
        }
        $prop = substr($ident, 3);
        $definitions = $this->SettingDefinitions();
        if (!isset($definitions[$prop])) {
            return false;
        }
        switch ($definitions[$prop][0]) {
            case 'bool':
                $this->SetValue($ident, (bool) $value);
                break;
            case 'string':
                $this->SetValue($ident, trim((string) $value));
                break;
            case 'sint':
                $this->SetValue($ident, (int) $value);
                break;
            default:
                $this->SetValue($ident, max(0, (int) $value));
        }
        return true;
    }

    private function TimeJsonToSeconds(string $json): int
    {
        $t = json_decode($json, true);
        if (!is_array($t)) {
            return 0;
        }
        return ((int) ($t['hour'] ?? 0)) * 3600 + ((int) ($t['minute'] ?? 0)) * 60;
    }

    private function SecondsToTimestamp(int $seconds): int
    {
        return mktime(intdiv($seconds, 3600), intdiv($seconds % 3600, 60), 0);
    }
}
