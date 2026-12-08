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
 * Typen: 'int' (ab 0), 'sint' (auch negativ), 'bool', 'string', 'time' (Uhrzeit).
 *
 * Darstellung (ab v1.3): Zahlen bekommen einen Schieberegler (SettingSlider) mit sinnvollem Bereich,
 * Uhrzeiten die Darstellung "Datum/Uhrzeit" nur mit Uhrzeit. Beides ist in der Kachel-Visualisierung
 * bedienbar. Vorher hatten die Zahlen-Profile keinen Bereich (Min = Max = 0) und ~UnixTimestampTime
 * ließ sich in der Kachel-Visualisierung nicht ändern.
 */
trait SettingsTrait
{
    /** Muss vom Modul geliefert werden: Eigenschaft => [Typ, Name, Profil oder Darstellung]. */
    abstract protected function SettingDefinitions(): array;

    /** Schieberegler für Zahlen-Einstellungen (in der Kachel-Visualisierung bedienbar). */
    protected function SettingSlider(int $min, int $max, int $step, string $suffix, string $icon = ''): array
    {
        $presentation = [
            'PRESENTATION' => VARIABLE_PRESENTATION_SLIDER,
            'MIN'          => $min,
            'MAX'          => $max,
            'STEP_SIZE'    => $step,
            'SUFFIX'       => $suffix,
            'USAGE_TYPE'   => 5,
            'DIGITS'       => 0
        ];
        if ($icon !== '') {
            $presentation['ICON'] = $icon;
        }
        return $presentation;
    }

    /** Darstellung für Uhrzeit-Einstellungen: nur Stunden und Minuten, in der Visualisierung wählbar. */
    protected function SettingTime(): array
    {
        return [
            'PRESENTATION'    => VARIABLE_PRESENTATION_DATE_TIME,
            'DATE'            => 0,
            'MONTH_TEXT'      => false,
            'DAY_OF_THE_WEEK' => false,
            'TIME'            => 1,
            'ICON'            => 'clock'
        ];
    }

    protected function MaintainSettings(int $position): void
    {
        $seed = json_decode($this->ReadAttributeString('SettingsSeed'), true);
        $seed = is_array($seed) ? $seed : [];
        foreach ($this->SettingDefinitions() as $prop => [$type, $name, $profile]) {
            if ($type === 'time' && ($profile === '' || $profile === '~UnixTimestampTime')) {
                $profile = $this->SettingTime();
            }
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
        [$type, , $profile] = $definitions[$prop];
        switch ($type) {
            case 'bool':
                $this->SetValue($ident, (bool) $value);
                break;
            case 'string':
                $this->SetValue($ident, trim((string) $value));
                break;
            case 'time':
                $this->SetValue($ident, $this->NormalizeTimeValue($value));
                break;
            default:
                $value = (int) round((float) $value);
                if ($type !== 'sint') {
                    $value = max(0, $value);
                }
                if (is_array($profile) && isset($profile['MIN'], $profile['MAX'])) {
                    // 4. Eintrag ['noMax' => true]: der Regler hat ein Ende, der Wert aber keine Obergrenze (z. B. per Skript).
                    $max = ($definitions[$prop][3]['noMax'] ?? false) ? PHP_INT_MAX : (int) $profile['MAX'];
                    $value = min($max, max((int) $profile['MIN'], $value));
                }
                $this->SetValue($ident, $value);
        }
        return true;
    }

    /**
     * Uhrzeit aus der Visualisierung oder einem Skript: Zeitstempel oder Text "HH:MM".
     * Gespeichert wird immer ein Zeitstempel von heute mit dieser Uhrzeit.
     */
    private function NormalizeTimeValue($value): int
    {
        if (is_string($value) && preg_match('/^\s*(\d{1,2}):(\d{2})/', $value, $m)) {
            return $this->SecondsToTimestamp(((int) $m[1] % 24) * 3600 + ((int) $m[2] % 60) * 60);
        }
        $value = (int) $value;
        return $this->SecondsToTimestamp(((int) date('G', $value)) * 3600 + ((int) date('i', $value)) * 60);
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
        return mktime(intdiv($seconds, 3600), intdiv($seconds % 3600, 60), 0, (int) date('n'), (int) date('j'), (int) date('Y'));
    }
}
