<?php

declare(strict_types=1);

/**
 * Ordner für die Variablen einer Instanz (ab v1.7, Alarmzentrale).
 *
 * Die Variablen werden in Unterordner (Dummy-Instanzen) unter der Instanz
 * VERSCHOBEN, nicht neu angelegt: Ihre IDs bleiben gleich, Ereignisse und Links laufen weiter.
 *
 * Weil RegisterVariable* nur direkt unter der Instanz sucht, holt ApplyChanges die Variablen
 * zuerst zurück (GatherFromFolders), legt sie an bzw. aktualisiert sie und sortiert sie danach
 * wieder ein (ArrangeFolders). Im Betrieb findet FindVar() (SettingsTrait) sie im Ordner.
 *
 * Variablen in einem Ordner haben als Aktion ein kleines Skript (Ident "OrdnerAktion"), das die
 * Bedienung an die Instanz weiterreicht, denn eine eigene Aktion kann in Symcon nur ein Skript sein.
 */
trait FolderTrait
{
    /** Ordner: Kurzname => [Name, übergeordneter Ordner ('' = Instanz), Position, 'dummy' oder 'category']. */
    abstract protected function FolderDefinitions(): array;

    /** Variablen-Ident => Ordner-Kurzname. Die Reihenfolge ergibt die Position im Ordner. */
    abstract protected function FolderAssignments(): array;

    /** Variablen-Ident => frühere Standardnamen; nur so benannte Variablen bekommen den neuen Namen. */
    protected function FolderRenames(): array
    {
        return [];
    }

    /** Ordner, der mit "Einstellungen in der App zeigen" aus- und eingeblendet wird. */
    protected function FolderSettingsKey(): string
    {
        return '';
    }

    /**
     * Ab v1.9.5: Müssen die Variablen zurückgeholt und neu einsortiert werden? Nur wenn sich der Aufbau
     * geändert hat ($layout: Ordner an/aus, Einstellungen zeigen, Version) oder eine Variable nicht dort ist,
     * wo sie hingehört. Sonst spart das bei jedem "Änderungen übernehmen" rund 160 Verschiebungen.
     * Das Modul braucht dafür das Attribut "FolderLayout" (String).
     */
    protected function FolderLayoutNeedsUpdate(array $layout): bool
    {
        if ($this->ReadAttributeString('FolderLayout') !== $this->FolderLayoutHash($layout)) {
            return true;
        }
        $use = (bool) ($layout[0] ?? true);
        if ($use) {
            foreach ($this->FolderDefinitions() as $folder => $definition) {
                $id = $this->FolderID($folder);
                if ($id === 0 || ((IPS_GetObject($id)['ObjectType'] === 0) !== ($definition[3] === 'category'))) {
                    return true;
                }
            }
        }
        foreach (array_keys($this->FolderAssignments()) as $ident) {
            $here = @IPS_GetObjectIDByIdent($ident, $this->InstanceID) !== false;
            if ($use ? $this->FolderVarID($ident) === 0 : !$here) {
                return true;
            }
        }
        return false;
    }

    protected function FolderLayoutDone(array $layout): void
    {
        $this->WriteAttributeString('FolderLayout', $this->FolderLayoutHash($layout));
    }

    private function FolderLayoutHash(array $layout): string
    {
        return md5(json_encode([$layout, $this->FolderDefinitions(), $this->FolderAssignments(), $this->FolderRenames(), $this->SettingDefinitions()]));
    }

    /** ID einer Variable in ihrem Ordner, 0 = nicht dort. */
    protected function FolderVarID(string $ident): int
    {
        $folder = $this->FolderAssignments()[$ident] ?? '';
        if ($folder === '') {
            return 0;
        }
        $fid = $this->FolderID($folder);
        if ($fid === 0) {
            return 0;
        }
        $id = @IPS_GetObjectIDByIdent($ident, $fid);
        return $id === false ? 0 : $id;
    }

    /** ID eines Ordners, 0 = nicht vorhanden. */
    protected function FolderID(string $folder): int
    {
        $definitions = $this->FolderDefinitions();
        if (!isset($definitions[$folder])) {
            return 0;
        }
        $parent = $definitions[$folder][1] === '' ? $this->InstanceID : $this->FolderID($definitions[$folder][1]);
        if ($parent === 0) {
            return 0;
        }
        $id = @IPS_GetObjectIDByIdent('Ordner' . $folder, $parent);
        return $id === false ? 0 : $id;
    }

    /** Alle Variablen aus den Ordnern zurück direkt unter die Instanz holen (IDs bleiben). */
    protected function GatherFromFolders(): void
    {
        foreach (array_keys($this->FolderAssignments()) as $ident) {
            if (@IPS_GetObjectIDByIdent($ident, $this->InstanceID) !== false) {
                continue;
            }
            $id = $this->FolderVarID($ident);
            if ($id > 0) {
                IPS_SetParent($id, $this->InstanceID);
            }
        }
    }

    /**
     * Variablen in die Ordner einsortieren ($use = true) oder unter der Instanz lassen und
     * leere Ordner entfernen ($use = false). $showSettings blendet den Einstellungsordner ein.
     */
    protected function ArrangeFolders(bool $use, bool $showSettings): void
    {
        $script = $this->FolderActionScript($use);
        $renames = $this->FolderRenames();
        if ($use) {
            // Oberordner zuerst, damit ein alter Ordner der falschen Art (Kategorie) umgestellt wird.
            $keys = array_keys($this->FolderDefinitions());
            usort($keys, fn ($a, $b) => $this->FolderDepth($a) <=> $this->FolderDepth($b));
            foreach ($keys as $folder) {
                $this->EnsureFolder($folder);
            }
        }
        $positions = [];
        $failed = [];
        foreach ($this->FolderAssignments() as $ident => $folder) {
            $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
            if ($id === false) {
                continue;
            }
            if (isset($renames[$ident]) && in_array(IPS_GetName($id), $renames[$ident][0], true)) {
                IPS_SetName($id, $renames[$ident][1]);
            }
            $custom = IPS_GetVariable($id)['VariableCustomAction'] ?? 0;
            if (!$use) {
                if ($script > 0 && $custom === $script) {
                    IPS_SetVariableCustomAction($id, 0);
                }
                continue;
            }
            $fid = $this->EnsureFolder($folder);
            // Lässt Symcon das Verschieben nicht zu, bleibt die Variable einfach an der Instanz.
            if (!@IPS_SetParent($id, $fid)) {
                $failed[] = $ident;
                continue;
            }
            $positions[$folder] = ($positions[$folder] ?? 0) + 10;
            IPS_SetPosition($id, $positions[$folder]);
            // Nur Variablen mit Aktion (Einstellungen, Protokoll leeren) und ohne eigene Aktion von dir.
            if ($this->FolderHasAction($ident) && ($custom === 0 || $custom === $script)) {
                IPS_SetVariableCustomAction($id, $script);
            }
        }
        if (count($failed) > 0) {
            $this->LogMessage('Nicht in Ordner verschoben (bleiben an der Instanz): ' . implode(', ', $failed), KL_WARNING);
            $this->RemoveEmptyFolders();
        }
        if ($use) {
            $key = $this->FolderSettingsKey();
            if ($key !== '' && ($fid = $this->FolderID($key)) > 0) {
                IPS_SetHidden($fid, !$showSettings);
            }
        } else {
            $this->RemoveEmptyFolders();
            if ($script > 0) {
                IPS_DeleteScript($script, true);
            }
        }
    }

    /** Hat die Variable eine Aktion (Bedienung in der App)? */
    protected function FolderHasAction(string $ident): bool
    {
        return strpos($ident, 'Cfg') === 0;
    }

    private function EnsureFolder(string $folder): int
    {
        $id = $this->FolderID($folder);
        if ($id > 0) {
            $wantCategory = $this->FolderDefinitions()[$folder][3] === 'category';
            $isCategory = IPS_GetObject($id)['ObjectType'] === 0;
            if ($wantCategory === $isCategory) {
                return $id;
            }
            return $this->ConvertFolder($folder, $id);
        }
        [$name, $parentKey, $position, $kind] = $this->FolderDefinitions()[$folder];
        $parent = $parentKey === '' ? $this->InstanceID : $this->EnsureFolder($parentKey);
        $id = $kind === 'category' ? IPS_CreateCategory() : IPS_CreateInstance('{485D0419-BE97-4548-AA9C-C083EB82E61E}');
        IPS_SetParent($id, $parent);
        IPS_SetIdent($id, 'Ordner' . $folder);
        IPS_SetName($id, $name);
        IPS_SetPosition($id, $position);
        return $id;
    }

    /**
     * v1.8.1: Kategorie "Einstellungen" wird zur Dummy-Instanz, weil die Kachel-Visualisierung
     * eine Kategorie unter einer Instanz nicht anzeigt. Inhalt, Name, Position und Sichtbarkeit wandern mit.
     */
    private function ConvertFolder(string $folder, int $old): int
    {
        $kind = $this->FolderDefinitions()[$folder][3];
        $new = $kind === 'category' ? IPS_CreateCategory() : IPS_CreateInstance('{485D0419-BE97-4548-AA9C-C083EB82E61E}');
        $info = IPS_GetObject($old);
        IPS_SetParent($new, IPS_GetParent($old));
        IPS_SetName($new, $info['ObjectName']);
        IPS_SetPosition($new, $info['ObjectPosition']);
        IPS_SetHidden($new, $info['ObjectIsHidden']);
        foreach (IPS_GetChildrenIDs($old) as $child) {
            IPS_SetParent($child, $new);
        }
        if ($info['ObjectType'] === 0) {
            IPS_DeleteCategory($old);
        } else {
            IPS_DeleteInstance($old);
        }
        IPS_SetIdent($new, 'Ordner' . $folder);
        return $new;
    }

    private function RemoveEmptyFolders(): void
    {
        // Unterordner zuerst
        $keys = array_keys($this->FolderDefinitions());
        usort($keys, fn ($a, $b) => $this->FolderDepth($b) <=> $this->FolderDepth($a));
        foreach ($keys as $folder) {
            $id = $this->FolderID($folder);
            if ($id > 0 && count(IPS_GetChildrenIDs($id)) === 0) {
                if ($this->FolderDefinitions()[$folder][3] === 'category') {
                    IPS_DeleteCategory($id);
                } else {
                    IPS_DeleteInstance($id);
                }
            }
        }
    }

    private function FolderDepth(string $folder): int
    {
        $parent = $this->FolderDefinitions()[$folder][1] ?? '';
        return $parent === '' ? 0 : 1 + $this->FolderDepth($parent);
    }

    /** Aktionsskript für die Variablen in den Ordnern; wird bei Bedarf (neu) angelegt. */
    private function FolderActionScript(bool $create): int
    {
        $id = @IPS_GetObjectIDByIdent('OrdnerAktion', $this->InstanceID);
        if ($id === false) {
            if (!$create) {
                return 0;
            }
            $id = IPS_CreateScript(0);
            IPS_SetParent($id, $this->InstanceID);
            IPS_SetIdent($id, 'OrdnerAktion');
            IPS_SetName($id, 'Aktion für Ordner-Variablen (nicht löschen)');
            IPS_SetHidden($id, true);
            IPS_SetPosition($id, 999);
        }
        $content = "<?php\n"
            . "// Von der Alarmanlage angelegt (ab v1.7). Variablen in den Ordnern sind über dieses Skript\n"
            . "// bedienbar: Es reicht die Änderung an die Instanz weiter. Wird bei Bedarf neu angelegt.\n"
            . "IPS_RequestAction(IPS_GetParent(\$_IPS['SELF']), IPS_GetObject(\$_IPS['VARIABLE'])['ObjectIdent'], \$_IPS['VALUE']);\n";
        if (IPS_GetScriptContent($id) !== $content) {
            IPS_SetScriptContent($id, $content);
        }
        return $id;
    }
}
