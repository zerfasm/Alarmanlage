<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/SettingsTrait.php';

/**
 * Anwesenheit über die FRITZ!Box (Modul "FritzBox" von Nall-chan).
 *
 * Liest je Person die Online-Variable des Hosts (Ident "MAC" + MAC ohne Trennzeichen)
 * aus einer Instanz "FritzBox Hosts" oder "FritzBox WLAN". Eine Person gilt erst nach
 * der Karenzzeit als abwesend, damit ein schlafendes Handy keinen Fehlstart auslöst.
 * Eine "Ankunft" wird nur gemeldet, wenn die Person vorher wirklich abwesend war.
 */
class Anwesenheit extends IPSModule
{
    use SettingsTrait;

    public function Create()
    {
        parent::Create();

        $this->RegisterAttributeString('SettingsSeed', '{}');

        $this->RegisterPropertyInteger('HostInstance', 0);
        $this->RegisterPropertyInteger('HostInstance2', 0);
        $this->RegisterPropertyString('Persons', '[]');
        $this->RegisterPropertyInteger('AwayDelay', 10);
        $this->RegisterPropertyInteger('MaxDataAge', 10);

        $this->RegisterAttributeString('PersonState', '{}');

        $this->RegisterProfileOK('APRES.Verbindung');
        if (!IPS_VariableProfileExists('APRES.Minuten')) {
            IPS_CreateVariableProfile('APRES.Minuten', VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileText('APRES.Minuten', '', ' min');
        }

        $this->RegisterVariableBoolean('Anwesend', 'Jemand zuhause', '~Presence', 10);
        $this->RegisterVariableInteger('AnzahlZuhause', 'Personen zuhause', '', 20);
        $this->RegisterVariableBoolean('BerechtigtImWLAN', 'Berechtigtes Handy im WLAN', '~Switch', 30);
        $this->RegisterVariableString('LetzteAnkunft', 'Letzte Ankunft', '', 40);
        $this->RegisterVariableInteger('LetzteAnkunftZeit', 'Letzte Ankunft Zeit', '~UnixTimestamp', 41);
        $this->RegisterVariableBoolean('Verbindung', 'FRITZ!Box erreichbar', 'APRES.Verbindung', 50);

        $this->RegisterTimer('Evaluate', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Evaluate\', 0);');
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->MaintainSettings(300);

        foreach ($this->GetMessageList() as $sender => $messages) {
            foreach ($messages as $message) {
                if ($sender !== 0) {
                    $this->UnregisterMessage($sender, $message);
                }
            }
        }

        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }

        $persons = $this->GetPersonList();
        $keep = [];
        $pos = 100;
        foreach ($persons as $p) {
            $ident = 'P' . $p['mac'];
            $keep[] = $ident;
            $this->MaintainVariable($ident, $p['name'], VARIABLETYPE_BOOLEAN, '~Presence', $pos++, true);
            foreach ($this->FindHostVariables($p['mac']) as $vid) {
                $this->RegisterMessage($vid, VM_UPDATE);
            }
        }
        foreach (IPS_GetChildrenIDs($this->InstanceID) as $child) {
            $obj = IPS_GetObject($child);
            if ($obj['ObjectType'] === OBJECTTYPE_VARIABLE && preg_match('/^P[0-9A-F]{12}$/', $obj['ObjectIdent']) && !in_array($obj['ObjectIdent'], $keep, true)) {
                $this->UnregisterVariable($obj['ObjectIdent']);
            }
        }

        if ($this->ReadPropertyInteger('HostInstance') === 0) {
            $this->SetStatus(201);
            $this->SetTimerInterval('Evaluate', 0);
            return;
        }
        $this->SetStatus(102);
        $this->SetTimerInterval('Evaluate', 15 * 1000);
        $this->Evaluate([]);
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        switch ($Message) {
            case IPS_KERNELSTARTED:
                $this->ApplyChanges();
                break;
            case VM_UPDATE:
                $this->Evaluate([]);
                break;
        }
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'Evaluate':
                $this->Evaluate([]);
                break;
            default:
                if (!$this->HandleSettingAction($Ident, $Value)) {
                    throw new Exception('Ungültiger Ident: ' . $Ident);
                }
                $this->OnSettingChanged($Ident);
        }
    }

    /**
     * Fragt die FRITZ!Box aktiv nach allen Personen ab (für die Eingangsverzögerung).
     */
    public function Refresh(): bool
    {
        $override = [];
        $instance = $this->ReadPropertyInteger('HostInstance');
        if (function_exists('FB_GetSpecificHostEntry') && $instance > 0 && IPS_InstanceExists($instance)) {
            $state = $this->GetState();
            foreach ($this->GetPersonList() as $p) {
                if (!empty($state[$p['mac']]['online'])) {
                    continue;
                }
                try {
                    $entry = @FB_GetSpecificHostEntry($instance, $this->FormatMac($p['mac']));
                } catch (Throwable $e) {
                    $entry = false;
                }
                if (is_array($entry)) {
                    $active = $entry['NewActive'] ?? ($entry['Active'] ?? null);
                    if ($active !== null) {
                        $override[$p['mac']] = (bool) (int) $active;
                    }
                }
            }
        }
        $this->Evaluate($override);
        return true;
    }

    /**
     * Liefert alle Personen mit Zustand als JSON.
     */
    public function GetPersons(): string
    {
        $state = $this->GetState();
        $result = [];
        foreach ($this->GetPersonList() as $p) {
            $s = $state[$p['mac']] ?? $this->EmptyState();
            $result[] = [
                'name'        => $p['name'],
                'mac'         => $p['mac'],
                'counts'      => $p['counts'],
                'mayOperate'  => $p['mayOperate'],
                'online'      => $s['online'],
                'away'        => $s['away'],
                'forgotten'   => $s['forgotten'],
                'lastArrival' => $s['lastArrival']
            ];
        }
        return json_encode($result);
    }

    /**
     * Markiert alle Handys, die gerade im WLAN sind, als "zuhause vergessen".
     * Sie zählen nicht zur Anwesenheit und geben die Haustür nicht frei,
     * bis sie das WLAN einmal verlassen haben und neu ankommen.
     */
    public function MarkForgotten(): string
    {
        $state = $this->GetState();
        $names = [];
        foreach ($this->GetPersonList() as $p) {
            $s = $state[$p['mac']] ?? $this->EmptyState();
            if (!$s['away']) {
                $s['forgotten'] = true;
                $names[] = $p['name'];
            }
            $state[$p['mac']] = $s;
        }
        $this->WriteAttributeString('PersonState', json_encode($state));
        $this->Evaluate([]);
        return implode(', ', $names);
    }

    public function IsConnectionOK(): bool
    {
        return $this->CheckConnection();
    }

    private function Evaluate(array $override): void
    {
        $persons = $this->GetPersonList();
        $state = $this->GetState();
        $now = time();
        $ok = $this->CheckConnection();
        $this->SetValueIfChanged('Verbindung', $ok);
        $delay = max(0, $this->Cfg('AwayDelay')) * 60;

        $present = 0;
        $operatorOnline = false;
        foreach ($persons as $p) {
            $mac = $p['mac'];
            $initial = !isset($state[$mac]);
            $s = $state[$mac] ?? $this->EmptyState();
            $online = $override[$mac] ?? $this->ReadOnline($mac);

            if ($ok) {
                if ($initial) {
                    $s['online'] = $online;
                    $s['away'] = !$online;
                    $s['offlineSince'] = $online ? 0 : $now;
                } elseif ($online) {
                    if (!$s['online'] && $s['away']) {
                        $s['lastArrival'] = $now;
                        $s['forgotten'] = false;
                        if ($p['mayOperate']) {
                            $this->SetValue('LetzteAnkunft', $p['name']);
                            $this->SetValue('LetzteAnkunftZeit', $now);
                        }
                        $this->SendDebug('Ankunft', $p['name'], 0);
                    }
                    $s['online'] = true;
                    $s['away'] = false;
                    $s['offlineSince'] = 0;
                } else {
                    if ($s['online']) {
                        $s['offlineSince'] = $now;
                    }
                    $s['online'] = false;
                    if (!$s['away'] && $s['offlineSince'] > 0 && ($now - $s['offlineSince']) >= $delay) {
                        $s['away'] = true;
                        $s['forgotten'] = false;
                        $this->SendDebug('Abwesend', $p['name'], 0);
                    }
                }
            }
            $state[$mac] = $s;

            $home = !$s['away'] && !$s['forgotten'];
            $this->SetValueIfChanged('P' . $mac, $home);
            if ($home && $p['counts']) {
                $present++;
            }
            if ($s['online'] && !$s['forgotten'] && $p['mayOperate']) {
                $operatorOnline = true;
            }
        }
        $this->WriteAttributeString('PersonState', json_encode($state));

        if ($ok) {
            $this->SetValueIfChanged('AnzahlZuhause', $present);
            $this->SetValueIfChanged('Anwesend', $present > 0);
            $this->SetValueIfChanged('BerechtigtImWLAN', $operatorOnline);
        }
    }

    private function CheckConnection(): bool
    {
        $instance = $this->ReadPropertyInteger('HostInstance');
        if ($instance === 0 || !IPS_InstanceExists($instance)) {
            return false;
        }
        if (IPS_GetInstance($instance)['InstanceStatus'] !== 102) {
            return false;
        }
        $maxAge = $this->Cfg('MaxDataAge') * 60;
        if ($maxAge > 0) {
            $newest = 0;
            foreach (IPS_GetChildrenIDs($instance) as $child) {
                if (IPS_VariableExists($child)) {
                    $newest = max($newest, IPS_GetVariable($child)['VariableUpdated']);
                }
            }
            if ($newest > 0 && (time() - $newest) > $maxAge) {
                return false;
            }
        }
        return true;
    }

    private function ReadOnline(string $mac): bool
    {
        foreach ($this->FindHostVariables($mac) as $vid) {
            if ((bool) GetValue($vid)) {
                return true;
            }
        }
        return false;
    }

    private function FindHostVariables(string $mac): array
    {
        $result = [];
        foreach (['HostInstance', 'HostInstance2'] as $prop) {
            $instance = $this->ReadPropertyInteger($prop);
            if ($instance > 0 && IPS_InstanceExists($instance)) {
                $vid = @IPS_GetObjectIDByIdent('MAC' . $mac, $instance);
                if ($vid !== false && $vid > 0) {
                    $result[] = $vid;
                }
            }
        }
        return $result;
    }

    private function GetPersonList(): array
    {
        $list = json_decode($this->ReadPropertyString('Persons'), true);
        $result = [];
        foreach (is_array($list) ? $list : [] as $row) {
            $mac = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', (string) ($row['MAC'] ?? '')));
            if (strlen($mac) !== 12) {
                continue;
            }
            $result[] = [
                'name'       => trim((string) ($row['Name'] ?? '')) !== '' ? trim((string) $row['Name']) : $mac,
                'mac'        => $mac,
                'counts'     => (bool) ($row['CountsPresence'] ?? true),
                'mayOperate' => (bool) ($row['MayOperate'] ?? true)
            ];
        }
        return $result;
    }

    private function GetState(): array
    {
        $state = json_decode($this->ReadAttributeString('PersonState'), true);
        return is_array($state) ? $state : [];
    }

    private function EmptyState(): array
    {
        return ['online' => false, 'away' => true, 'forgotten' => false, 'offlineSince' => 0, 'lastArrival' => 0];
    }

    private function FormatMac(string $mac): string
    {
        return implode(':', str_split($mac, 2));
    }

    private function SetValueIfChanged(string $ident, $value): void
    {
        $vid = @$this->GetIDForIdent($ident);
        if ($vid === false || $vid === 0) {
            return;
        }
        if ($this->GetValue($ident) !== $value) {
            $this->SetValue($ident, $value);
        }
    }

    private function RegisterProfileOK(string $name): void
    {
        if (!IPS_VariableProfileExists($name)) {
            IPS_CreateVariableProfile($name, VARIABLETYPE_BOOLEAN);
            IPS_SetVariableProfileAssociation($name, false, 'Störung', 'Warning', 0xFF2E7E);
            IPS_SetVariableProfileAssociation($name, true, 'OK', 'Ok', 0x0B7A55);
        }
    }

    protected function SettingDefinitions(): array
    {
        return [
            'AwayDelay'  => ['int', 'Einstellung: Karenzzeit (abwesend nach)', $this->SettingSlider(1, 120, 1, ' min', 'clock')],
            'MaxDataAge' => ['int', 'Einstellung: Störung, wenn FRITZ!Box-Daten älter als', $this->SettingSlider(0, 120, 1, ' min', 'clock')]
        ];
    }

    private function OnSettingChanged(string $ident): void
    {
        $this->Evaluate([]);
    }
}
