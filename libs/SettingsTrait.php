<?php

declare(strict_types=1);

/**
 * Einstellungen als Variablen mit Aktion.
 *
 * Jede Einstellung hat eine Eigenschaft im Formular und eine Variable mit dem Ident "Cfg" + Eigenschaft.
 * Der Formularwert ist der Startwert: Er wird in die Variable geschrieben, wenn sie neu angelegt wird
 * oder wenn sich der Wert im Formular ändert. Danach gilt immer die Variable, sie lässt sich in der
 * App, per Skript (RequestAction) oder in der Konsole ändern.
 * Ab v2.0.7 wird eine solche Änderung kurz danach auch ins Formular übernommen, beide zeigen denselben Wert.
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

    /** Darstellung für Uhrzeit-Einstellungen: nur Stunden und Minuten, in der Visualisierung wählbar. Kennt keinen Parameter ICON. */
    protected function SettingTime(): array
    {
        return [
            'PRESENTATION'    => VARIABLE_PRESENTATION_DATE_TIME,
            'DATE'            => 0,
            'MONTH_TEXT'      => false,
            'DAY_OF_THE_WEEK' => false,
            'TIME'            => 1
        ];
    }

    /**
     * ID einer eigenen Variable, auch wenn sie in einem Ordner liegt (FolderTrait der Alarmzentrale).
     * 0 = nicht vorhanden.
     */
    protected function FindVar(string $ident): int
    {
        $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
        if ($id !== false) {
            return $id;
        }
        if (method_exists($this, 'FolderVarID')) {
            return $this->FolderVarID($ident);
        }
        return 0;
    }

    protected function VarID(string $ident): int
    {
        $id = $this->FindVar($ident);
        if ($id === 0) {
            throw new Exception('Variable ' . $ident . ' nicht gefunden');
        }
        return $id;
    }

    /** Wie $this->GetValue(), findet die Variable aber auch in einem Ordner. */
    protected function GetVar(string $ident)
    {
        return GetValue($this->VarID($ident));
    }

    /** Wie $this->SetValue(), findet die Variable aber auch in einem Ordner. */
    protected function SetVar(string $ident, $value): void
    {
        $id = $this->VarID($ident);
        if (IPS_GetParent($id) === $this->InstanceID) {
            $this->SetValue($ident, $value);
        } else {
            SetValue($id, $value);
        }
    }

    /**
     * Wie RegisterVariable*, lässt eine Variable in einem Ordner aber unberührt
     * (RegisterVariable sucht nur direkt unter der Instanz und würde ein Duplikat anlegen).
     */
    protected function RegisterVar(string $type, string $ident, string $name, $profile, int $position, bool $action = false): void
    {
        $id = $this->FindVar($ident);
        if ($id !== 0 && IPS_GetParent($id) !== $this->InstanceID) {
            return;
        }
        switch ($type) {
            case 'bool':
                $this->RegisterVariableBoolean($ident, $name, $profile, $position);
                break;
            case 'string':
                $this->RegisterVariableString($ident, $name, $profile, $position);
                break;
            default:
                $this->RegisterVariableInteger($ident, $name, $profile, $position);
        }
        if ($action) {
            $this->EnableAction($ident);
        }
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
            $existed = $this->FindVar($ident) !== 0;
            switch ($type) {
                case 'bool':
                    $this->RegisterVar('bool', $ident, $name, $profile, $position++, true);
                    $form = $this->ReadPropertyBoolean($prop);
                    break;
                case 'string':
                    $this->RegisterVar('string', $ident, $name, $profile, $position++, true);
                    $form = $this->ReadPropertyString($prop);
                    break;
                case 'time':
                    $this->RegisterVar('int', $ident, $name, $profile, $position++, true);
                    $form = $this->TimeJsonToSeconds($this->ReadPropertyString($prop));
                    break;
                default:
                    $this->RegisterVar('int', $ident, $name, $profile, $position++, true);
                    $form = $this->ReadPropertyInteger($prop);
            }
            if (!$existed || !array_key_exists($prop, $seed) || $seed[$prop] !== $form) {
                $this->SetVar($ident, $type === 'time' ? $this->SecondsToTimestamp($form) : $form);
                $seed[$prop] = $form;
            }
        }
        $this->WriteAttributeString('SettingsSeed', json_encode($seed));
        $this->ScheduleFormSync();
    }

    /** Ab v2.0.7: Gerade ungünstig für ApplyChanges (z. B. Countdown läuft)? Dann später abgleichen. */
    protected function FormSyncBusy(): bool
    {
        return false;
    }

    /** Einstellungen, deren Variable vom Formular abweicht: Eigenschaft => Wert fürs Formular. */
    private function SettingsNotInForm(): array
    {
        $result = [];
        foreach ($this->SettingDefinitions() as $prop => [$type]) {
            $value = $this->Cfg($prop);
            switch ($type) {
                case 'bool':
                    $form = $this->ReadPropertyBoolean($prop);
                    break;
                case 'string':
                    $form = $this->ReadPropertyString($prop);
                    break;
                case 'time':
                    $form = $this->TimeJsonToSeconds($this->ReadPropertyString($prop));
                    break;
                default:
                    $form = $this->ReadPropertyInteger($prop);
            }
            if ($value !== $form) {
                $result[$prop] = $type === 'time' ? json_encode(['hour' => intdiv($value, 3600), 'minute' => intdiv($value % 3600, 60), 'second' => 0]) : $value;
            }
        }
        return $result;
    }

    /** Einige Sekunden warten, damit mehrere Änderungen hintereinander nur einmal übernommen werden. */
    private function ScheduleFormSync(): void
    {
        $this->SetTimerInterval('FormSync', count($this->SettingsNotInForm()) > 0 ? 5000 : 0);
    }

    /**
     * Timer (ab v2.0.7): in der App geänderte Einstellungen ins Formular übernehmen. Es gilt immer die Variable, am
     * Verhalten ändert sich dadurch nichts. Muss außerhalb jeder Sperre laufen, ruft ApplyChanges auf.
     */
    protected function OnFormSync(): void
    {
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }
        if ($this->FormSyncBusy() || IPS_HasChanges($this->InstanceID)) {
            $this->SetTimerInterval('FormSync', 60000);
            return;
        }
        $this->SetTimerInterval('FormSync', 0);
        $changed = $this->SettingsNotInForm();
        if (count($changed) === 0) {
            return;
        }
        // Vorher merken, dass diese Formularwerte schon übernommen sind: ApplyChanges fasst die Variablen dann nicht an.
        $seed = json_decode($this->ReadAttributeString('SettingsSeed'), true);
        $seed = is_array($seed) ? $seed : [];
        $definitions = $this->SettingDefinitions();
        foreach ($changed as $prop => $value) {
            $seed[$prop] = $definitions[$prop][0] === 'time' ? $this->TimeJsonToSeconds($value) : $value;
            IPS_SetProperty($this->InstanceID, $prop, $value);
        }
        $this->WriteAttributeString('SettingsSeed', json_encode($seed));
        IPS_ApplyChanges($this->InstanceID);
        // Ließ sich ein Wert nicht übernehmen, nicht endlos wiederholen. Neue Änderungen bekommen einen neuen Anlauf.
        $left = $this->SettingsNotInForm();
        $this->SetTimerInterval('FormSync', count($left) > 0 && $left !== $changed ? 5000 : 0);
    }

    /**
     * Ab v1.9.21: Texte, die es früher auch als Variable gab und die nur noch im Formular änderbar sind
     * (Rufnummern, Bildordner): Eigenschaft => früherer Ordner der Variable.
     */
    protected function ConsoleSettings(): array
    {
        return [];
    }

    /** Alte Variable einer solchen Einstellung, 0 = schon übernommen. */
    private function LegacySettingID(string $prop): int
    {
        $id = @IPS_GetObjectIDByIdent('Cfg' . $prop, $this->InstanceID);
        if ($id === false) {
            $folder = $this->FolderID($this->ConsoleSettings()[$prop]);
            $id = $folder > 0 ? @IPS_GetObjectIDByIdent('Cfg' . $prop, $folder) : false;
        }
        return $id === false ? 0 : $id;
    }

    /**
     * Entfernt die alten Variablen. Steht darin ein anderer Wert als im Formular, trägt ihn vorher ein Timer ins
     * Formular ein (OnConsoleSettings). Bis dahin gilt weiter die Variable, es geht also kein Wert verloren.
     */
    protected function MigrateConsoleSettings(): void
    {
        $seed = json_decode($this->ReadAttributeString('SettingsSeed'), true);
        $seed = is_array($seed) ? $seed : [];
        $ready = IPS_GetKernelRunlevel() === KR_READY;
        $wait = false;
        foreach (array_keys($this->ConsoleSettings()) as $prop) {
            $id = $this->LegacySettingID($prop);
            if ($id === 0) {
                continue;
            }
            $form = $this->ReadPropertyString($prop);
            // Formular seit der letzten Übernahme geändert: Dann gilt wie bisher das Formular.
            $formNewer = array_key_exists($prop, $seed) && $seed[$prop] !== $form;
            if ($ready && ($formNewer || (string) GetValue($id) === $form)) {
                IPS_DeleteVariable($id);
                unset($seed[$prop]);
            } else {
                $wait = true;
            }
        }
        $this->WriteAttributeString('SettingsSeed', json_encode($seed));
        $this->SetTimerInterval('ConsoleSettings', $wait ? 2000 : 0);
    }

    /** Timer: Werte der alten Variablen ins Formular übernehmen. Muss außerhalb jeder Sperre laufen. */
    protected function OnConsoleSettings(): void
    {
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }
        $this->SetTimerInterval('ConsoleSettings', 0);
        $moved = [];
        foreach (array_keys($this->ConsoleSettings()) as $prop) {
            $id = $this->LegacySettingID($prop);
            if ($id > 0 && (string) GetValue($id) !== $this->ReadPropertyString($prop)) {
                IPS_SetProperty($this->InstanceID, $prop, (string) GetValue($id));
                $moved[] = $prop;
            }
        }
        if (count($moved) > 0) {
            $this->LogMessage('Nur noch im Formular änderbar, Wert aus der Variable übernommen: ' . implode(', ', $moved), KL_NOTIFY);
            IPS_ApplyChanges($this->InstanceID);
        } else {
            $this->MigrateConsoleSettings();
        }
    }

    /** Aktueller Wert einer Einstellung (Uhrzeiten als Sekunden seit Mitternacht). */
    protected function Cfg(string $prop)
    {
        if (isset($this->ConsoleSettings()[$prop])) {
            $id = $this->LegacySettingID($prop);
            return $id > 0 ? (string) GetValue($id) : $this->ReadPropertyString($prop);
        }
        $definitions = $this->SettingDefinitions();
        $type = $definitions[$prop][0];
        $value = $this->GetVar('Cfg' . $prop);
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
                $this->SetVar($ident, (bool) $value);
                break;
            case 'string':
                $this->SetVar($ident, trim((string) $value));
                break;
            case 'time':
                $this->SetVar($ident, $this->NormalizeTimeValue($value));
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
                $this->SetVar($ident, $value);
        }
        $this->ScheduleFormSync();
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
