<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/SettingsTrait.php';
require_once __DIR__ . '/../libs/LockTrait.php';

/**
 * Anwesenheit über das WLAN: UniFi-Controller (ab v1.9) oder FRITZ!Box (Modul "FritzBox" von Nall-chan).
 *
 * Quelle "UniFi": Das Modul fragt den UniFi-Controller regelmäßig nach den verbundenen Geräten
 * (offizielle Network-API mit API-Schlüssel, ersatzweise Anmeldung mit lokalem Benutzer).
 * Die FRITZ!Box kann als Reserve eingetragen bleiben: Sie zählt nur, solange UniFi nicht antwortet.
 *
 * Quelle "FRITZ!Box": Liest je Person die Online-Variable des Hosts (Ident "MAC" + MAC ohne Trennzeichen)
 * aus einer Instanz "FritzBox Hosts" oder "FritzBox WLAN".
 *
 * Eine Person gilt erst nach der Karenzzeit als abwesend, damit ein schlafendes Handy keinen Fehlstart auslöst.
 * Eine "Ankunft" wird nur gemeldet, wenn die Person vorher wirklich abwesend war (nur über das WLAN).
 *
 * Geofence (ab v1.9): Pro Person optional eine Ja/Nein-Variable "zuhause" (z. B. aus dem Modul EgiGeoZone
 * oder OwnTracks). Meldet sie "zuhause", gilt die Person trotz fehlendem WLAN weiter als zuhause,
 * aber längstens die eingestellte Überbrückungszeit ab dem Verschwinden aus dem WLAN. Danach entscheidet
 * das WLAN allein (z. B. beim Nachbarn innerhalb des Radius).
 *
 * Anreise (ab v1.9.11): Eine zweite, große Zone der Geofence-App (z. B. "Anreise", 10-20 km) meldet über
 * denselben WebHook, dass eine zählende Person der Wohnung auf dem Heimweg ist. Ausgang "Person nähert sich"
 * (z. B. zum Vorheizen). Endet bei Ankunft, Verlassen der Zone oder nach der Höchstdauer. Entschärft nichts.
 *
 * Protokoll (ab v1.8.7): eigenes Protokoll mit allen Ereignissen sekundengenau, auch kurze
 * WLAN-Aussetzer innerhalb der Karenzzeit. Wer kommt/geht, "alle weg" und "erste Person zurück"
 * gehen zusätzlich an jede Alarmzentrale, die diese Anwesenheit-Instanz nutzt.
 */
class Anwesenheit extends IPSModule
{
    use SettingsTrait;
    use LockTrait;

    /** Meldungen an die Alarmzentrale, die erst nach dem Lösen der Sperre verschickt werden (ab v1.9.5). */
    private array $alarmQueue = [];

    private const SOURCE_FRITZ = 0;
    private const SOURCE_UNIFI = 1;
    private const UNIFI_API = '/proxy/network/integration/v1';
    private const WEBHOOK_CONTROL = '{015A6EB8-D6E5-4B93-B496-0D3F77AE9FE1}';
    private const CONNECT_CONTROL = '{9486D575-BE8C-4ED8-B5B5-20930E26DE6F}';

    public function Create()
    {
        parent::Create();

        $this->RegisterAttributeString('SettingsSeed', '{}');

        $this->RegisterPropertyInteger('Source', self::SOURCE_FRITZ);
        $this->RegisterPropertyString('UniFiHost', '');
        $this->RegisterPropertyInteger('UniFiPort', 11443);
        $this->RegisterPropertyInteger('UniFiAuth', 0);
        $this->RegisterPropertyString('UniFiApiKey', '');
        $this->RegisterPropertyString('UniFiUser', '');
        $this->RegisterPropertyString('UniFiPassword', '');
        $this->RegisterPropertyString('UniFiSite', 'default');
        $this->RegisterPropertyInteger('UniFiInterval', 15);
        $this->RegisterPropertyBoolean('FritzReserve', true);

        $this->RegisterPropertyInteger('HostInstance', 0);
        $this->RegisterPropertyInteger('HostInstance2', 0);
        $this->RegisterPropertyString('Persons', '[]');
        $this->RegisterPropertyInteger('AwayDelay', 10);
        $this->RegisterPropertyInteger('MaxDataAge', 10);
        $this->RegisterPropertyBoolean('UseGeofence', true);
        $this->RegisterPropertyInteger('GeofenceBridge', 20);
        $this->RegisterPropertyInteger('ZoneArrivalWait', 5);
        $this->RegisterPropertyBoolean('GeoHookEnabled', true);
        $this->RegisterPropertyString('GeoHookName', 'alarmanlage-geo');
        $this->RegisterPropertyString('GeoUser', '');
        $this->RegisterPropertyString('GeoPassword', '');
        $this->RegisterPropertyString('GeoZone', '');
        $this->RegisterAttributeString('HookGeo', '{}');
        $this->RegisterAttributeString('HookRegistered', '');
        $this->RegisterAttributeString('HookFails', '{}');
        // Ab v1.9.11: Anreise-Zone ("Person nähert sich")
        $this->RegisterPropertyString('ApproachZone', 'Anreise');
        $this->RegisterPropertyInteger('ApproachTimeout', 60);
        $this->RegisterAttributeString('Approach', '{}');

        $this->RegisterPropertyInteger('LogSize', 100);
        $this->RegisterPropertyBoolean('LogWlan', true);
        $this->RegisterPropertyBoolean('LogToAlarm', true);

        $this->RegisterAttributeString('PersonState', '{}');
        $this->RegisterAttributeString('Log', '[]');
        $this->RegisterAttributeInteger('LastConnection', -1);
        $this->RegisterAttributeString('LastSource', '');
        // Ab v1.9.10: Zeitpunkt der letzten Auswertung mit Daten der eigentlichen Quelle (nicht Reserve)
        $this->RegisterAttributeInteger('LastPrimaryData', 0);
        $this->RegisterAttributeString('UniFiOnline', '[]');
        $this->RegisterAttributeInteger('UniFiLastOK', 0);
        $this->RegisterAttributeString('UniFiError', '');
        $this->RegisterAttributeString('UniFiSiteId', '');
        $this->RegisterAttributeString('UniFiCookie', '');
        $this->RegisterAttributeString('UniFiCsrf', '');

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
        $this->RegisterVariableBoolean('Verbindung', 'WLAN-Quelle erreichbar', 'APRES.Verbindung', 50);
        $this->RegisterVariableString('Quelle', 'WLAN-Quelle', '', 51);
        $this->RegisterVariableBoolean('AnkunftErwartet', 'Ankunft erwartet (im Umfeld)', '~Switch', 45);
        $this->RegisterVariableBoolean('NaehertSich', 'Person nähert sich', '~Switch', 46);
        $this->RegisterVariableString('NaehertSichWer', 'Nähert sich', '', 47);
        $this->RegisterVariableString('Protokoll', 'Protokoll', '~HTMLBox', 60);
        if (!IPS_VariableProfileExists('APRES.ProtokollLeeren')) {
            IPS_CreateVariableProfile('APRES.ProtokollLeeren', VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileAssociation('APRES.ProtokollLeeren', 1, 'Protokoll leeren', 'Close', -1);
        }
        $this->RegisterVariableInteger('ProtokollLeeren', 'Protokoll leeren', 'APRES.ProtokollLeeren', 61);
        $this->EnableAction('ProtokollLeeren');

        $this->RegisterTimer('Evaluate', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Evaluate\', 0);');
        $this->RegisterTimer('Poll', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Poll\', 0);');
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->MaintainSettings(300);
        $this->RenderLog();

        // Update von v1.8.x: Variablen gibt es schon, nur Name anpassen bzw. neu anlegen
        $vid = @$this->GetIDForIdent('Verbindung');
        if ($vid > 0 && IPS_GetName($vid) === 'FRITZ!Box erreichbar') {
            IPS_SetName($vid, 'WLAN-Quelle erreichbar');
        }
        $this->RegisterVariableString('Quelle', 'WLAN-Quelle', '', 51);
        $this->RegisterVariableBoolean('AnkunftErwartet', 'Ankunft erwartet (im Umfeld)', '~Switch', 45);
        $this->RegisterVariableBoolean('NaehertSich', 'Person nähert sich', '~Switch', 46);
        $this->RegisterVariableString('NaehertSichWer', 'Nähert sich', '', 47);

        foreach ($this->GetMessageList() as $sender => $messages) {
            foreach ($messages as $message) {
                if ($sender !== 0) {
                    $this->UnregisterMessage($sender, $message);
                }
            }
        }

        // Zugangsdaten geändert: neu anmelden bzw. Site neu suchen
        $this->WriteAttributeString('UniFiSiteId', '');
        $this->WriteAttributeString('UniFiCookie', '');

        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }
        $this->MaintainHook();
        if (trim($this->ReadPropertyString('ApproachZone')) === '' && $this->ReadApproach() !== []) {
            $this->WriteApproach([]);
            $this->AddLog('Anreise-Zone abgeschaltet: „Person nähert sich“ aus', 'approach');
        }
        foreach ($this->SharedPersons() as $hint) {
            $this->AddLog($hint, 'fault');
        }
        $noCount = $this->NoResidentHint();
        if ($noCount !== '') {
            $this->AddLog($noCount, 'fault');
        }

        $persons = $this->GetPersonList();
        $keep = [];
        $pos = 100;
        foreach ($persons as $p) {
            $ident = 'P' . $p['mac'];
            $keep[] = $ident;
            $this->MaintainVariable($ident, $p['name'], VARIABLETYPE_BOOLEAN, '~Presence', $pos++, true);
            foreach ($p['geoOnly'] ? [] : $this->FindHostVariables($p['mac']) as $vid) {
                $this->RegisterMessage($vid, VM_UPDATE);
            }
            if ($p['geofence'] > 0) {
                $this->RegisterMessage($p['geofence'], VM_UPDATE);
            }
            if ($p['geofence'] > 0 || $this->HookState($p['mac']) !== null) {
                // "im Umfeld": für eigene Ereignisse (Hoflicht, Heizung), folgt dem Geofence
                $keep[] = 'U' . $p['mac'];
                $this->MaintainVariable('U' . $p['mac'], $p['name'] . ' im Umfeld', VARIABLETYPE_BOOLEAN, '~Presence', 200 + $pos, true);
            }
        }
        foreach (IPS_GetChildrenIDs($this->InstanceID) as $child) {
            $obj = IPS_GetObject($child);
            if ($obj['ObjectType'] === OBJECTTYPE_VARIABLE && preg_match('/^[PU][0-9A-F]{12}$/', $obj['ObjectIdent']) && !in_array($obj['ObjectIdent'], $keep, true)) {
                $this->UnregisterVariable($obj['ObjectIdent']);
            }
        }

        if ($this->IsUniFi()) {
            if (!$this->UniFiConfigured()) {
                $this->SetStatus(202);
                $this->SetTimerInterval('Evaluate', 0);
                $this->SetTimerInterval('Poll', 0);
                return;
            }
            $this->SetStatus(102);
            $this->SetTimerInterval('Evaluate', 15 * 1000);
            $this->SetPollTimer();
            $this->PollUniFi();
            return;
        }

        $this->SetTimerInterval('Poll', 0);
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
            case 'Poll':
                $this->PollUniFi();
                break;
            case 'ProtokollLeeren':
                $this->ClearLog();
                break;
            default:
                if (!$this->HandleSettingAction($Ident, $Value)) {
                    throw new Exception('Ungültiger Ident: ' . $Ident);
                }
                $this->OnSettingChanged($Ident);
        }
    }

    /**
     * Fragt sofort nach (für die Eingangsverzögerung): UniFi bzw. die FRITZ!Box aktiv.
     */
    public function Refresh(): bool
    {
        if ($this->IsUniFi() && $this->UniFiConfigured()) {
            $this->FetchAndStoreUniFi();
            [, $label] = $this->ActiveSource();
            if ($label === 'UniFi') {
                $this->Evaluate([]);
                return true;
            }
        }
        $override = [];
        $instance = $this->ReadPropertyInteger('HostInstance');
        if (function_exists('FB_GetSpecificHostEntry') && $instance > 0 && IPS_InstanceExists($instance)) {
            $state = $this->GetState();
            foreach ($this->GetPersonList() as $p) {
                if (!empty($state[$p['mac']]['online']) || $p['geoOnly']) {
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
     * Testet die Verbindung zum UniFi-Controller und zeigt, welche Handys gerade verbunden sind.
     */
    public function TestUniFi(): string
    {
        if (!$this->UniFiConfigured()) {
            return 'Bitte Adresse des UniFi-Controllers und API-Schlüssel (bzw. Benutzer und Passwort) eintragen und „Änderungen übernehmen“ drücken.';
        }
        [$ok, $macs, $error, $total] = $this->FetchUniFi();
        if (!$ok) {
            return 'UniFi-Abfrage fehlgeschlagen: ' . $error;
        }
        $this->StoreUniFi($macs);
        $lines = ['UniFi OK: ' . $total . ' Geräte verbunden.'];
        foreach ($this->GetPersonList() as $p) {
            if ($p['geoOnly']) {
                $lines[] = $p['name'] . ': nur Geofence, WLAN wird nicht beachtet';
                continue;
            }
            $lines[] = $p['name'] . ' (' . $this->FormatMac($p['mac']) . '): ' . (in_array($p['mac'], $macs, true) ? 'im WLAN' : 'nicht verbunden');
        }
        if (count($this->GetPersonList()) > 0 && count(array_intersect(array_column($this->GetPersonList(), 'mac'), $macs)) === 0) {
            $lines[] = 'Hinweis: Kein Handy gefunden. Prüfe die MAC-Adressen und ob am Handy die „private/zufällige WLAN-Adresse“ für dein WLAN ausgeschaltet ist.';
        }
        $this->Evaluate([]);
        return implode("\n", $lines);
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
                'doorOnly'    => $p['doorOnly'],
                'online'      => $s['online'],
                'away'        => $s['away'],
                'forgotten'   => $s['forgotten'],
                'lastArrival' => $s['lastArrival'],
                'geofence'    => $this->ReadGeofence($p),
                'zoneUntil'   => (int) ($s['zoneUntil'] ?? 0) > time() ? (int) $s['zoneUntil'] : 0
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
        $names = $this->WithLock('Anwesenheit', fn () => $this->DoMarkForgotten());
        $this->FlushAlarmQueue();
        return $names;
    }

    private function DoMarkForgotten(): string
    {
        $state = $this->GetState();
        $names = [];
        foreach ($this->GetPersonList() as $p) {
            $s = $state[$p['mac']] ?? $this->EmptyState();
            // Gäste ("nur Türfreigabe") blockieren nichts, also auch nicht als vergessen markieren.
            if (!$s['away'] && !$p['doorOnly']) {
                $s['forgotten'] = true;
                $names[] = $p['name'];
            }
            $state[$p['mac']] = $s;
        }
        $this->WriteAttributeString('PersonState', json_encode($state));
        if (count($names) > 0) {
            $this->AddLog('„Trotzdem scharf“: als zuhause vergessen markiert (zählen nicht, bis sie neu ins WLAN kommen): ' . implode(', ', $names), 'info');
        }
        $this->Evaluate([]);
        return implode(', ', $names);
    }

    /** Protokoll der Anwesenheit leeren (Knopf im Formular und Variable "Protokoll leeren"). */
    public function ClearLog(): bool
    {
        $this->WriteAttributeString('Log', '[]');
        $this->AddLog('Protokoll geleert', 'info');
        return true;
    }

    public function IsConnectionOK(): bool
    {
        return $this->ActiveSource()[0];
    }

    /**
     * Ab v1.9.5 gesperrt: Timer, Variablen-Ereignisse, aktive Abfrage und WebHook laufen sonst gleichzeitig
     * und überschreiben sich den Personenstand. Meldungen an die Alarmzentrale gehen erst nach dem Lösen raus.
     */
    private function Evaluate(array $override): void
    {
        $this->WithLock('Anwesenheit', fn () => $this->EvaluateLocked($override));
        $this->FlushAlarmQueue();
    }

    private function FlushAlarmQueue(): void
    {
        if ($this->InLock('Anwesenheit')) {
            return;
        }
        $queue = $this->alarmQueue;
        $this->alarmQueue = [];
        foreach ($queue as $text) {
            $this->SendToAlarm($text);
        }
    }

    private function EvaluateLocked(array $override): void
    {
        $persons = $this->GetPersonList();
        $state = $this->GetState();
        $now = time();
        [$ok, $label] = $this->ActiveSource();
        $this->SetValueIfChanged('Verbindung', $ok);
        $this->SetValueIfChanged('Quelle', $ok ? $label : $this->SourceName() . ' nicht erreichbar');
        $this->LogConnection($ok, $label);
        $delay = max(0, $this->Cfg('AwayDelay')) * 60;
        $bridge = max(0, $this->Cfg('GeofenceBridge')) * 60; // 0 = unbegrenzt
        $wait = max(0, $this->Cfg('ZoneArrivalWait')) * 60;
        $expected = false;
        $wasPresent = $this->GetValue('Anwesend');
        $reserve = $ok && $label === 'FRITZ!Box (Reserve)';
        $primary = $ok && !$reserve;
        $lastPrimary = $this->ReadAttributeInteger('LastPrimaryData');
        $recovering = $primary && $this->IsRecovery($persons, $state, $override, $label, $lastPrimary, $now);

        $present = 0;
        $operatorOnline = false;
        $arrived = [];
        foreach ($persons as $p) {
            $mac = $p['mac'];
            $name = $p['name'];
            $initial = !isset($state[$mac]);
            $s = $state[$mac] ?? $this->EmptyState();
            $active = isset($override[$mac]) ? ' (aktive Abfrage)' : '';
            $geoOnly = $p['geoOnly'];
            if ($geoOnly) {
                // Ab v1.9.9 "Nur Geofence": zuhause = Geofence meldet "zuhause", WLAN egal.
                // Kein Überbrücken, keine "Ankunft erwartet": der Geofence IST die Anwesenheit.
                $raw = $this->ReadGeofence($p);
                $online = $raw === true;
                $geo = null;
                $active = '';
                if (array_key_exists('geo', $s) && $s['geo'] !== null && $raw !== null && $s['geo'] !== $raw) {
                    $this->AddLog($name . ' (nur Geofence): Geofence ' . ($raw ? '„zuhause“ betreten' : '„zuhause“ verlassen'), 'geo');
                }
            } else {
                $online = $override[$mac] ?? $this->ReadOnline($mac, $label);
                $geo = $p['detect'] === 0 && $this->Cfg('UseGeofence') ? $this->ReadGeofence($p) : null;
                $raw = $geo;
            }
            // Ab v1.9.10: Die FRITZ!Box-Reserve wertet nur Handys aus, die sie als Host kennt.
            // Unbekannte Handys bleiben auf dem letzten Stand, statt als "WLAN weg" zu zählen.
            $frozen = false;
            if ($reserve && !$geoOnly && !$initial && !isset($override[$mac]) && count($this->FindHostVariables($mac)) === 0) {
                $frozen = true;
                if (empty($s['reserveUnknown'])) {
                    $s['reserveUnknown'] = true;
                    $this->AddLog($name . ': Handy ist in der FRITZ!Box (Reserve) nicht bekannt, bleibt bis zur Rückkehr von UniFi auf dem letzten Stand (' . (!$s['away'] ? 'zuhause' : 'weg') . ')', 'info');
                }
            } elseif (!$reserve) {
                $s['reserveUnknown'] = false;
            }

            // Geofence-Wechsel protokollieren (nur Details)
            $changed = $geo !== null && array_key_exists('geo', $s) && $s['geo'] !== null && $s['geo'] !== $geo;
            if ($changed && !($geo && $s['away'] && $ok)) {
                $this->AddLog($name . ': Geofence ' . ($geo ? '„zuhause“ betreten' : '„zuhause“ verlassen'), 'geo');
            }
            // Ins Umfeld gekommen, aber noch nicht im WLAN: Ankunft erwartet (nie entschärfen ohne WLAN)
            if ($changed && $geo && $s['away'] && $ok) {
                if ($wait > 0 && !$s['forgotten']) {
                    $s['zoneUntil'] = $now + $wait;
                    $this->AddLog($name . ' im Umfeld (Geofence betreten), Ankunft erwartet bis ' . date('H:i', $now + $wait), 'geo');
                    if ($p['mayOperate']) {
                        $this->ToAlarm($name . ' im Umfeld, Ankunft erwartet bis ' . date('H:i', $now + $wait));
                    }
                } else {
                    $this->AddLog($name . ' im Umfeld (Geofence betreten)', 'geo');
                }
            }
            if ($geo !== true) {
                $s['zoneUntil'] = 0;
            }
            $s['geo'] = $raw;
            $this->SetValueIfChanged('U' . $mac, $raw === true);

            if ($ok && !$frozen) {
                if ($initial) {
                    $s['online'] = $online;
                    $s['away'] = !$online;
                    $s['offlineSince'] = $online ? 0 : $now;
                    if ($p['doorOnly']) {
                        $this->AddLog($name . ' (nur Türfreigabe): Start, Handy ' . ($online ? 'im WLAN' : 'nicht im WLAN') . ', zählt nicht zur Anwesenheit', 'info');
                    } elseif ($geoOnly) {
                        $where = $raw === null ? 'noch kein Geofence-Stand (Variable eintragen oder WebHook abwarten), gilt als weg' : ($raw ? 'Geofence „zuhause“' : 'Geofence „weg“');
                        $this->AddLog($name . ' (nur Geofence): Start, ' . $where . ', ' . $this->RoleText($p, $online), 'geo');
                    } else {
                        $this->AddLog($name . ': Start, ' . ($online ? 'Handy im WLAN' : 'Handy nicht im WLAN') . ', ' . $this->RoleText($p, $online), 'info');
                    }
                } elseif ($online) {
                    if (!$s['online'] && $s['away']) {
                        $gone = (int) ($s['offlineSince'] ?? 0) > 0 ? ', war ' . $this->Duration($now - (int) $s['offlineSince']) . ' weg' : '';
                        $s['lastArrival'] = $now;
                        $s['forgotten'] = false;
                        if ($p['mayOperate']) {
                            $this->SetValue('LetzteAnkunft', $name);
                            $this->SetValue('LetzteAnkunftZeit', $now);
                        }
                        $this->SendDebug('Ankunft', $name, 0);
                        $zone = (int) ($s['zoneUntil'] ?? 0) > 0 ? ', ' . $this->Duration(max(0, $now - ((int) $s['zoneUntil'] - $wait))) . ' nach Betreten des Umfelds' : '';
                        $this->AddLog($name . ($p['doorOnly'] ? ' (nur Türfreigabe)' : '') . ' angekommen (' . ($geoOnly ? 'Geofence „zuhause“ betreten, ohne WLAN' : 'Handy im WLAN') . $active . $gone . $zone . ')', 'arrive');
                        if (!$p['doorOnly']) {
                            $arrived[] = $p;
                        }
                    } elseif (!$s['online']) {
                        // Wieder da, bevor die Karenzzeit abgelaufen war: zählte die ganze Zeit als zuhause.
                        $gap = (int) ($s['offlineSince'] ?? 0) > 0 ? $now - (int) $s['offlineSince'] : 0;
                        $how = !empty($s['bridging']) ? 'Geofence hat überbrückt' : 'kurzer Aussetzer';
                        if ($geoOnly) {
                            $this->AddLog($name . ': Geofence wieder „zuhause“ nach ' . $this->Duration($gap) . ' (innerhalb der Karenzzeit, zählte weiter als zuhause)', 'geo');
                        } else {
                            $this->AddLog($name . ': Handy wieder im WLAN' . $active . ' nach ' . $this->Duration($gap) . ' (' . $how . ', zählte weiter als zuhause)', 'gap');
                        }
                    }
                    $s['online'] = true;
                    $s['away'] = false;
                    $s['offlineSince'] = 0;
                    $s['bridging'] = false;
                    $s['zoneUntil'] = 0;
                    $s['stale'] = false;
                } else {
                    if ($recovering && !$geoOnly && !$s['away']) {
                        // Ab v1.9.10: Die Quelle liefert nach einem Ausfall wieder Daten und das Handy fehlt.
                        // Es kann irgendwann während des Ausfalls gegangen sein: Karenzzeit ab den letzten
                        // gültigen Daten rechnen und den Geofence nicht überbrücken lassen (sein Stand ist ebenso alt).
                        $old = (int) ($s['offlineSince'] ?? 0);
                        $s['offlineSince'] = $old > 0 ? min($old, $lastPrimary) : $lastPrimary;
                        $s['stale'] = true;
                        $s['bridging'] = false;
                        $left = $delay - ($now - $s['offlineSince']);
                        if ($left > 0) {
                            $this->AddLog($name . ': Handy nach dem Ausfall der WLAN-Quelle nicht im WLAN (zuletzt gesehen ' . $this->When($lastPrimary) . '), gilt als gegangen in ' . $this->Duration($left) . ', wenn es nicht zurückkommt. Keine Geofence-Überbrückung', 'wlan');
                        }
                    } elseif ($s['online']) {
                        $s['offlineSince'] = $now;
                        if (!$s['away']) {
                            $this->AddLog($name . ($geoOnly ? ': Geofence meldet „weg“' : ': Handy nicht mehr im WLAN') . ', gilt als gegangen in ' . $this->Duration($delay) . ', wenn es nicht zurückkommt', $geoOnly ? 'geo' : 'wlan');
                        }
                    }
                    $s['online'] = false;
                    $since = (int) ($s['offlineSince'] ?? 0);
                    $elapsed = $now - $since;
                    $stale = !empty($s['stale']);
                    if (!$s['away'] && $since > 0 && $elapsed >= $delay) {
                        if ($geo === true && !$stale && ($bridge === 0 || $elapsed < $bridge)) {
                            // WLAN weg, aber der Geofence sagt "zuhause": weiter zuhause (begrenzt, 0 = bis Geofence "weg")
                            if (empty($s['bridging'])) {
                                $s['bridging'] = true;
                                $until = $bridge === 0 ? 'bis der Geofence „weg“ meldet' : 'längstens bis ' . date('H:i', $since + $bridge);
                                $this->AddLog($name . ': Handy seit ' . date('H:i', $since) . ' nicht im WLAN, Geofence meldet zuhause. Zählt weiter als zuhause, ' . $until, 'geo');
                            }
                        } else {
                            $s['away'] = true;
                            $wasForgotten = $s['forgotten'];
                            $s['forgotten'] = false;
                            $this->SendDebug('Abwesend', $name, 0);
                            if ($stale) {
                                $why = ', nach dem Ausfall der WLAN-Quelle nicht wieder im WLAN, ohne Geofence-Überbrückung';
                            } elseif ($geo === true) {
                                $why = ', Geofence-Überbrückung ' . $this->Duration($bridge) . ' abgelaufen';
                            } elseif (!empty($s['bridging'])) {
                                $why = ', Geofence meldet weg';
                            } else {
                                $why = ', Karenzzeit ' . $this->Duration($delay);
                            }
                            $s['bridging'] = false;
                            $s['stale'] = false;
                            if ($stale) {
                                $where = 'Handy zuletzt ' . $this->When($since) . ' im WLAN gesehen';
                            } else {
                                $where = $geoOnly ? 'Geofence seit ' . date('H:i', $since) . ' „weg“' : 'Handy seit ' . date('H:i', $since) . ' nicht im WLAN';
                            }
                            $text = $name . ' gegangen (' . $where . $why . ')';
                            $this->AddLog($text, 'leave');
                            if (!$wasForgotten && !$p['doorOnly']) {
                                if ($stale) {
                                    $this->ToAlarm($name . ' gegangen (nach Ausfall der WLAN-Quelle nicht im WLAN, zuletzt gesehen ' . $this->When($since) . ')');
                                } else {
                                    $this->ToAlarm($name . ' gegangen (' . ($geoOnly ? 'Geofence „weg“ seit ' : 'seit ') . date('H:i', $since) . ($geoOnly ? ')' : ' nicht im WLAN)'));
                                }
                            }
                        }
                    }
                }
            }
            // Wartezeit im Umfeld abgelaufen, ohne dass das Handy ins WLAN kam
            $zoneUntil = (int) ($s['zoneUntil'] ?? 0);
            if ($zoneUntil > 0 && $now >= $zoneUntil) {
                $s['zoneUntil'] = 0;
                if ($s['away']) {
                    $this->AddLog($name . ' war im Umfeld, aber nicht angekommen (kein WLAN bis ' . date('H:i', $zoneUntil) . ')', 'geo');
                    if ($p['mayOperate']) {
                        $this->ToAlarm($name . ' war im Umfeld, aber nicht angekommen (kein WLAN bis ' . date('H:i', $zoneUntil) . ')');
                    }
                }
            } elseif ($zoneUntil > $now && $p['mayOperate']) {
                $expected = true;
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
        $this->UpdateApproach($persons, $state, $now);
        if ($primary) {
            $this->WriteAttributeInteger('LastPrimaryData', $now);
        }

        if ($ok) {
            // Ins Protokoll der Alarmzentrale vor dem Umschalten von "Jemand zuhause", damit die Reihenfolge stimmt.
            foreach ($arrived as $p) {
                $first = !$wasPresent && $p['counts'] && $present > 0;
                $this->ToAlarm($p['name'] . ' angekommen' . ($first ? ' (erste Person zurück)' : ''));
            }
            if ($wasPresent && $present === 0) {
                // Ab v1.9.8: Handys, die im WLAN sind, aber nicht zählen, nennen (sonst sieht es wie ein Fehler aus)
                $notCounting = [];
                foreach ($persons as $p) {
                    $s = $state[$p['mac']] ?? $this->EmptyState();
                    if (!$p['counts'] && !$s['away'] && !$s['forgotten']) {
                        $notCounting[] = $p['name'] . ($p['doorOnly'] ? ' (nur Türfreigabe)' : '');
                    }
                }
                $this->AddLog('Niemand mehr zuhause' . (count($notCounting) > 0 ? ' (im WLAN, zählen aber nicht zur Anwesenheit: ' . implode(', ', $notCounting) . ')' : ''), 'leave');
                $this->ToAlarm('Niemand mehr zuhause');
            }
            $this->SetValueIfChanged('AnzahlZuhause', $present);
            $this->SetValueIfChanged('Anwesend', $present > 0);
            $this->SetValueIfChanged('BerechtigtImWLAN', $operatorOnline);
        }
        $this->SetValueIfChanged('AnkunftErwartet', $expected);
    }

    /**
     * Ab v1.9.10: Liefert die eigentliche Quelle (UniFi bzw. FRITZ!Box) nach einer Lücke wieder Daten?
     * Lücke = Ausfall, Zeit mit FRITZ!Box-Reserve oder Symcon war aus (länger als 2 min bzw. 3 Abfragen).
     * Sicherung: Ist danach KEINES der zuletzt anwesenden Handys im WLAN, sind die ersten Daten
     * vermutlich unvollständig (Controller frisch gestartet). Dann normal mit Karenzzeit weiter.
     */
    private function IsRecovery(array $persons, array $state, array $override, string $label, int $lastPrimary, int $now): bool
    {
        $limit = max(120, $this->IsUniFi() ? 3 * max(5, $this->Cfg('UniFiInterval')) : 0);
        if ($lastPrimary <= 0 || ($now - $lastPrimary) <= $limit) {
            return false;
        }
        $wereHome = 0;
        $missing = [];
        foreach ($persons as $p) {
            $s = $state[$p['mac']] ?? null;
            if ($p['geoOnly'] || $s === null || $s['away'] || $s['forgotten']) {
                continue;
            }
            $wereHome++;
            if (!($override[$p['mac']] ?? $this->ReadOnline($p['mac'], $label))) {
                $missing[] = $p['name'];
            }
        }
        if (count($missing) === 0) {
            return false;
        }
        $gap = 'letzte gültige Daten ' . $this->When($lastPrimary) . ', ' . $this->Duration($now - $lastPrimary) . ' Lücke';
        if (count($missing) === $wereHome) {
            $this->AddLog($label . ' liefert wieder Daten (' . $gap . '), aber keines der zuletzt anwesenden Handys ist im WLAN. Daten vermutlich noch unvollständig: normale Karenzzeit für ' . implode(', ', $missing), 'info');
            return false;
        }
        $this->AddLog($label . ' liefert wieder Daten (' . $gap . '). Nicht im WLAN: ' . implode(', ', $missing) . '. Karenzzeit zählt ab den letzten gültigen Daten, keine Geofence-Überbrückung', 'info');
        return true;
    }

    /** Uhrzeit, bei anderem Tag mit Datum. */
    private function When(int $ts): string
    {
        return date('Y-m-d', $ts) === date('Y-m-d') ? date('H:i', $ts) : date('d.m. H:i', $ts);
    }

    /**
     * Störung der WLAN-Quelle (Anwesenheit eingefroren), Ende der Störung und Wechsel
     * zwischen UniFi und FRITZ!Box-Reserve protokollieren.
     */
    private function LogConnection(bool $ok, string $label): void
    {
        $last = $this->ReadAttributeInteger('LastConnection');
        $lastLabel = $this->ReadAttributeString('LastSource');
        $now = $ok ? 1 : 0;
        if ($last === $now && ($lastLabel === $label || $lastLabel === '' || !$ok)) {
            if ($ok && $lastLabel !== $label) {
                $this->WriteAttributeString('LastSource', $label);
            }
            return;
        }
        $this->WriteAttributeInteger('LastConnection', $now);
        $this->WriteAttributeString('LastSource', $label);
        $error = $this->ReadAttributeString('UniFiError');
        $unifiError = ($this->IsUniFi() && $error !== '') ? ' (' . $error . ')' : '';
        if ($last < 0 && $ok) {
            if ($label === 'FRITZ!Box (Reserve)') {
                $this->AddLog('UniFi nicht erreichbar' . $unifiError . ', FRITZ!Box springt als Reserve ein', 'fault');
            }
            return;
        }
        if (!$ok) {
            $this->AddLog('Störung: ' . $this->SourceName() . ' nicht erreichbar oder Daten zu alt' . $unifiError . '. Anwesenheit bleibt auf dem letzten Stand', 'fault');
            return;
        }
        if ($label === 'FRITZ!Box (Reserve)') {
            $this->AddLog('UniFi nicht erreichbar' . $unifiError . ', FRITZ!Box springt als Reserve ein', 'fault');
        } elseif ($last === 0) {
            $this->AddLog($label . '-Daten wieder in Ordnung, Anwesenheit wird wieder ausgewertet', 'info');
        } else {
            $this->AddLog('UniFi wieder erreichbar, Anwesenheit wieder über UniFi', 'info');
        }
    }

    // ---------------------------------------------------------------- Protokoll

    /**
     * Kategorien: arrive (angekommen), leave (gegangen / niemand zuhause), wlan (Handy aus dem WLAN, Karenzzeit läuft),
     * gap (kurzer Aussetzer: Handy kam innerhalb der Karenzzeit zurück), geo (Geofence), fault (Störung der WLAN-Quelle), info.
     */
    private function AddLog(string $text, string $category): void
    {
        $this->WithLock('Protokoll', function () use ($text, $category) {
            $log = json_decode($this->ReadAttributeString('Log'), true) ?: [];
            array_unshift($log, [time(), $text, $category]);
            $log = array_slice($log, 0, 500);
            $this->WriteAttributeString('Log', json_encode($log));
            $this->SendDebug('Protokoll', $text, 0);
            $this->RenderLog();
        }, 5000);
    }

    private function RenderLog(): void
    {
        $styles = [
            'arrive' => ['Kommt', '#0B7A55'],
            'leave'  => ['Geht', '#1D2BD8'],
            'wlan'   => ['WLAN weg', '#8A8A8A'],
            'gap'    => ['Aussetzer', '#E08A00'],
            'geo'    => ['Geofence', '#7A4FD8'],
            'hook'   => ['Geo-Aufruf', '#7A4FD8'],
            'approach' => ['Anreise', '#D9822B'],
            'fault'  => ['Störung', '#FF2E7E'],
            'info'   => ['Info', '#8A8A8A']
        ];
        $wlan = $this->Cfg('LogWlan');
        $max = max(10, $this->Cfg('LogSize'));
        $html = '<table style="width:100%;border-collapse:collapse">';
        $shown = 0;
        foreach (json_decode($this->ReadAttributeString('Log'), true) ?: [] as $row) {
            $category = (string) ($row[2] ?? 'info');
            if (!$wlan && in_array($category, ['wlan', 'gap', 'geo'], true)) {
                continue;
            }
            if ($shown++ >= $max) {
                break;
            }
            [$label, $color] = $styles[$category] ?? $styles['info'];
            $html .= '<tr style="border-left:4px solid ' . $color . '">'
                . '<td style="white-space:nowrap;padding:3px 8px;opacity:.7">' . date('d.m. H:i:s', (int) $row[0]) . '</td>'
                . '<td style="white-space:nowrap;padding:3px 8px 3px 0;color:' . $color . ';font-weight:600">' . $label . '</td>'
                . '<td style="padding:3px 0">' . htmlspecialchars((string) $row[1]) . '</td></tr>';
        }
        $html .= '</table>';
        $this->SetValueIfChanged('Protokoll', $html);
    }

    /** Wichtige Ereignisse zusätzlich ins Protokoll jeder Alarmzentrale, die diese Instanz nutzt. */
    private function ToAlarm(string $text): void
    {
        if ($this->InLock('Anwesenheit')) {
            $this->alarmQueue[] = $text;
            return;
        }
        $this->SendToAlarm($text);
    }

    private function SendToAlarm(string $text): void
    {
        if (!$this->Cfg('LogToAlarm') || !function_exists('ALARM_LogEvent')) {
            return;
        }
        foreach (IPS_GetInstanceListByModuleID('{C84C57CF-6DD8-43D0-9B4E-DDB2B2D12434}') as $id) {
            try {
                if ((int) @IPS_GetProperty($id, 'PresenceInstance') === $this->InstanceID) {
                    ALARM_LogEvent($id, $text, 'presence');
                }
            } catch (Throwable $e) {
                $this->SendDebug('Protokoll', 'Alarmzentrale ' . $id . ': ' . $e->getMessage(), 0);
            }
        }
    }

    private function Duration(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds . ' s';
        }
        if ($seconds < 3600) {
            $m = intdiv($seconds, 60);
            $r = $seconds % 60;
            return $m . ' min' . ($r > 0 && $m < 10 ? ' ' . $r . ' s' : '');
        }
        $h = intdiv($seconds, 3600);
        $m = intdiv($seconds % 3600, 60);
        if ($h >= 48) {
            return intdiv($h, 24) . ' Tage';
        }
        return $h . ' h' . ($m > 0 ? ' ' . $m . ' min' : '');
    }

    // ---------------------------------------------------------------- Quelle

    private function IsUniFi(): bool
    {
        return $this->ReadPropertyInteger('Source') === self::SOURCE_UNIFI;
    }

    private function SourceName(): string
    {
        if (!$this->IsUniFi()) {
            return 'FRITZ!Box';
        }
        return $this->FritzReserveUsable() ? 'UniFi und FRITZ!Box-Reserve' : 'UniFi';
    }

    private function FritzReserveUsable(): bool
    {
        return $this->Cfg('FritzReserve') && $this->ReadPropertyInteger('HostInstance') > 0;
    }

    /**
     * Welche Quelle gerade zählt: [ok, Bezeichnung]. Bei UniFi springt die FRITZ!Box nur ein,
     * wenn UniFi länger nicht geantwortet hat (3 Abfragen, mindestens 60 s). Gemischt wird nie.
     */
    private function ActiveSource(): array
    {
        if (!$this->IsUniFi()) {
            return [$this->CheckFritz(), 'FRITZ!Box'];
        }
        if ($this->UniFiFresh()) {
            return [true, 'UniFi'];
        }
        if ($this->FritzReserveUsable() && $this->CheckFritz()) {
            return [true, 'FRITZ!Box (Reserve)'];
        }
        return [false, 'UniFi'];
    }

    private function UniFiFresh(): bool
    {
        if (!$this->UniFiConfigured()) {
            return false;
        }
        $last = $this->ReadAttributeInteger('UniFiLastOK');
        $maxAge = max(60, 3 * max(5, $this->Cfg('UniFiInterval')));
        return $last > 0 && (time() - $last) <= $maxAge;
    }

    private function CheckFritz(): bool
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

    private function ReadOnline(string $mac, string $label): bool
    {
        if ($label === 'UniFi') {
            $online = json_decode($this->ReadAttributeString('UniFiOnline'), true);
            return is_array($online) && in_array($mac, $online, true);
        }
        foreach ($this->FindHostVariables($mac) as $vid) {
            if ((bool) GetValue($vid)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Geofence der Person: true = zuhause, false = weg, null = unbekannt.
     * Eingetragene Variable hat Vorrang, sonst der letzte Aufruf des eigenen WebHooks (ab v1.9.3).
     */
    private function ReadGeofence(array $p): ?bool
    {
        $vid = (int) ($p['geofence'] ?? 0);
        if ($vid > 0 && IPS_VariableExists($vid)) {
            return (bool) GetValue($vid);
        }
        return $this->HookState((string) $p['mac']);
    }

    // ---------------------------------------------------------------- Geofence-WebHook (v1.9.3)

    private function HookState(string $mac): ?bool
    {
        $hook = json_decode($this->ReadAttributeString('HookGeo'), true);
        if (!is_array($hook) || !isset($hook[$mac])) {
            return null;
        }
        return (bool) $hook[$mac][0];
    }

    private function HookPath(): string
    {
        $name = trim((string) preg_replace('/[^A-Za-z0-9_\-]/', '', $this->ReadPropertyString('GeoHookName')));
        return '/hook/' . ($name !== '' ? $name : 'alarmanlage-geo');
    }

    /** Ab v1.9.6: die tatsächlich eingetragene Adresse (bei einer zweiten Wohnung ggf. mit Instanz-ID). */
    private function ActiveHookPath(): string
    {
        $registered = $this->ReadAttributeString('HookRegistered');
        return $registered !== '' ? $registered : $this->HookPath();
    }

    /** Volle Adresse für die App (über Connect), leer wenn Connect nicht gefunden. */
    private function HookUrl(): string
    {
        foreach (IPS_GetInstanceListByModuleID(self::CONNECT_CONTROL) as $cc) {
            if (function_exists('CC_GetUrl')) {
                $url = (string) @CC_GetUrl($cc);
                if ($url !== '') {
                    return rtrim($url, '/') . $this->ActiveHookPath();
                }
            }
        }
        return '';
    }

    /** WebHook beim WebHook Control eintragen bzw. austragen (klassischer Weg, läuft ab Symcon 5). */
    private function MaintainHook(): void
    {
        $ids = IPS_GetInstanceListByModuleID(self::WEBHOOK_CONTROL);
        if (count($ids) === 0) {
            return;
        }
        $wanted = $this->ReadPropertyBoolean('GeoHookEnabled') ? $this->HookPath() : '';
        $hooks = json_decode((string) IPS_GetProperty($ids[0], 'Hooks'), true);
        $hooks = is_array($hooks) ? $hooks : [];
        $new = [];
        $found = false;
        foreach ($hooks as $h) {
            if ((int) ($h['TargetID'] ?? 0) === $this->InstanceID) {
                if ($h['Hook'] === $wanted && !$found) {
                    $found = true;
                    $new[] = $h;
                }
                continue; // alte/geänderte Hooks dieser Instanz entfernen
            }
            $new[] = $h;
        }
        // Ab v1.9.6: Gehört der Name schon einer anderen Instanz (z. B. der Anwesenheit der anderen Wohnung)?
        $taken = fn (string $hook) => count(array_filter($new, fn ($h) => $h['Hook'] === $hook && (int) ($h['TargetID'] ?? 0) !== $this->InstanceID)) > 0;
        if ($wanted !== '' && $taken($wanted)) {
            $owner = 0;
            foreach ($new as $h) {
                if ($h['Hook'] === $wanted) {
                    $owner = (int) $h['TargetID'];
                }
            }
            if ($wanted === '/hook/alarmanlage-geo' && !$taken($wanted . '-' . $this->InstanceID)) {
                // Standardname: zweite Wohnung bekommt automatisch eine eigene Adresse
                $wanted .= '-' . $this->InstanceID;
                $this->AddLog('Geofence-Adresse /hook/alarmanlage-geo gehört schon Instanz #' . $owner . ' (andere Wohnung). Diese Anwesenheit nutzt ' . $wanted, 'info');
            } else {
                $this->LogMessage('WebHook ' . $wanted . ' gehört schon Objekt ' . $owner . ', bitte anderen Namen wählen', KL_WARNING);
                $this->AddLog('Geofence-Adresse ' . $wanted . ' gehört schon Instanz #' . $owner . ', bitte unter Geofence einen anderen Namen wählen', 'fault');
                $wanted = '';
            }
            foreach ($new as $i => $h) {
                if ((int) ($h['TargetID'] ?? 0) === $this->InstanceID && $h['Hook'] !== $wanted) {
                    unset($new[$i]);
                }
            }
            $new = array_values($new);
            $found = count(array_filter($new, fn ($h) => $h['Hook'] === $wanted && (int) ($h['TargetID'] ?? 0) === $this->InstanceID)) > 0;
        }
        if ($wanted !== '' && !$found) {
            $new[] = ['Hook' => $wanted, 'TargetID' => $this->InstanceID];
        }
        if ($new !== $hooks) {
            IPS_SetProperty($ids[0], 'Hooks', json_encode($new));
            IPS_ApplyChanges($ids[0]);
        }
        $this->WriteAttributeString('HookRegistered', $wanted);
    }

    /**
     * Aufruf der Geofence-App (EgiGeoZone, aber auch andere): GET oder POST, Parameter im Formular-Body,
     * als JSON oder in der Adresse. Jeder Aufruf landet im Protokoll, auch fehlerhafte.
     * Zuordnung: Parameter person=Name (in der Adresse) oder Geräte-ID (Spalte "Geofence-Gerät").
     * Richtung: event=enter/exit (in der Adresse) oder entry=1/0 bzw. enter/exit/trigger aus der App.
     */
    protected function ProcessHookData()
    {
        $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $data = array_merge(is_array($_POST) ? $_POST : [], is_array($_GET) ? $_GET : []);
        $raw = @file_get_contents('php://input');
        if (is_string($raw) && $raw !== '') {
            $json = json_decode($raw, true);
            if (is_array($json)) {
                $data = array_merge($json, $data);
            } elseif (count($_POST) === 0) {
                parse_str($raw, $form);
                $data = array_merge(is_array($form) ? $form : [], $data);
            }
        }
        $shown = $data;
        unset($shown['password'], $shown['pw']);
        $detail = $method . ' ' . $this->ShortParams($shown);

        $user = (string) $this->ReadPropertyString('GeoUser');
        $pass = (string) $this->ReadPropertyString('GeoPassword');
        if ($user === '' || $pass === '') {
            http_response_code(403);
            echo 'Bitte im Modul Anwesenheit Benutzer und Passwort für den Geofence eintragen.';
            $this->AddLog('Geofence-Aufruf abgelehnt: im Modul sind Benutzer/Passwort nicht eingetragen (' . $detail . ')', 'fault');
            return;
        }
        // Ab v1.9.5: Nach 5 Fehlversuchen in 10 Minuten ist der WebHook 15 Minuten gesperrt (gegen Passwort-Raten).
        $fails = json_decode($this->ReadAttributeString('HookFails'), true) ?: [];
        $now = time();
        if ((int) ($fails['until'] ?? 0) > $now) {
            http_response_code(429);
            echo 'Zu viele Fehlversuche, bitte später erneut.';
            return;
        }
        // Zeitkonstanter Vergleich, damit sich das Passwort nicht über die Antwortzeit erraten lässt.
        if (!hash_equals($user, (string) ($_SERVER['PHP_AUTH_USER'] ?? '')) || !hash_equals($pass, (string) ($_SERVER['PHP_AUTH_PW'] ?? ''))) {
            header('WWW-Authenticate: Basic Realm="Alarmanlage Geofence"');
            http_response_code(401);
            echo 'Anmeldung erforderlich';
            if ((int) ($fails['first'] ?? 0) < $now - 600) {
                $fails = ['n' => 0, 'first' => $now, 'until' => 0];
            }
            $fails['n'] = (int) ($fails['n'] ?? 0) + 1;
            $sent = isset($_SERVER['PHP_AUTH_USER']) ? 'Benutzer „' . $_SERVER['PHP_AUTH_USER'] . '“ oder Passwort falsch' : 'ohne Anmeldung';
            if ($fails['n'] >= 5) {
                $fails['until'] = $now + 900;
                $this->AddLog('Geofence-WebHook 15 min gesperrt: ' . $fails['n'] . ' Fehlversuche in 10 min (zuletzt ' . $sent . ')', 'fault');
            } elseif ($fails['n'] <= 2) {
                // Nur die ersten Fehlversuche einzeln, damit Fehlaufrufe das Protokoll nicht fluten.
                $this->AddLog('Geofence-Aufruf abgelehnt: ' . $sent . ' (' . $detail . ')', 'fault');
            }
            $this->WriteAttributeString('HookFails', json_encode($fails));
            return;
        }
        if (($fails['n'] ?? 0) > 0) {
            $this->WriteAttributeString('HookFails', '{}');
        }

        // Person
        $person = null;
        $wantedName = trim((string) ($data['person'] ?? ''));
        $device = trim((string) ($data['device'] ?? ($data['geraet'] ?? '')));
        foreach ($this->GetPersonList() as $p) {
            if ($wantedName !== '' && strcasecmp($wantedName, $p['name']) === 0) {
                $person = $p;
                break;
            }
            if ($wantedName === '' && $device !== '' && $p['geoDevice'] !== '' && strcasecmp($device, $p['geoDevice']) === 0) {
                $person = $p;
                break;
            }
        }
        if ($person === null) {
            http_response_code(200);
            echo 'Nicht zugeordnet: person=Name in der Adresse angeben oder Geräte-ID in der Personenliste eintragen.';
            $this->AddLog('Geofence-Aufruf ohne Zuordnung (' . ($wantedName !== '' ? 'Person „' . $wantedName . '“ unbekannt' : 'Gerät „' . $device . '“ keiner Person zugeordnet') . '): ' . $detail, 'fault');
            return;
        }

        // Ab v1.9.11: Anreise-Zone ("Person nähert sich"), unabhängig von "Nur diese Zone"
        if ($this->IsApproachCall($data)) {
            $this->HandleApproachCall($person, $data, $detail);
            return;
        }

        // Zone (optional prüfen)
        $zone = trim((string) ($data['name'] ?? ($data['zone'] ?? '')));
        $wantedZone = trim($this->ReadPropertyString('GeoZone'));
        if ($wantedZone !== '' && $zone !== '' && strcasecmp($wantedZone, $zone) !== 0) {
            echo 'Andere Zone, ignoriert.';
            $this->AddLog('Geofence-Aufruf ' . $person['name'] . ': Zone „' . $zone . '“ ist nicht „' . $wantedZone . '“, ignoriert (' . $detail . ')', 'hook');
            return;
        }

        // Richtung
        $inside = $this->HookDirection($data);
        if ($inside === null) {
            http_response_code(200);
            echo 'Betreten/Verlassen nicht erkannt: event=enter bzw. event=exit an die Adresse anhängen.';
            $this->AddLog('Geofence-Aufruf ' . $person['name'] . ': Betreten/Verlassen nicht erkannt (' . $detail . ')', 'fault');
            return;
        }

        $first = $this->WithLock('Anwesenheit', function () use ($person, $inside) {
            $hook = json_decode($this->ReadAttributeString('HookGeo'), true);
            $hook = is_array($hook) ? $hook : [];
            $first = !isset($hook[$person['mac']]);
            $hook[$person['mac']] = [$inside, time()];
            $this->WriteAttributeString('HookGeo', json_encode($hook));
            return $first;
        });
        $this->AddLog('Geofence-Aufruf ' . $person['name'] . ': Zone ' . ($zone !== '' ? '„' . $zone . '“ ' : '') . ($inside ? 'betreten' : 'verlassen') . ' (' . $detail . ')', 'hook');
        echo 'OK: ' . $person['name'] . ' ' . ($inside ? 'im Umfeld' : 'nicht im Umfeld');
        if ($first) {
            $this->MaintainVariable('U' . $person['mac'], $person['name'] . ' im Umfeld', VARIABLETYPE_BOOLEAN, '~Presence', 250, true);
        }
        // Jeder Aufruf ist ein echtes Ereignis: auch der erste zählt als Wechsel (z. B. Ankunft erwartet).
        $this->WithLock('Anwesenheit', function () use ($person, $inside) {
            $state = $this->GetState();
            if (isset($state[$person['mac']]) && (!array_key_exists('geo', $state[$person['mac']]) || $state[$person['mac']]['geo'] === null)) {
                $state[$person['mac']]['geo'] = !$inside;
                $this->WriteAttributeString('PersonState', json_encode($state));
            }
        });
        $this->Evaluate([]);
    }

    // ---------------------------------------------------------------- Anreise / Person nähert sich (v1.9.11)

    /** Gehört der Aufruf zur Anreise-Zone? Zonenname aus der App (name) oder in der Adresse (zone=…). */
    private function IsApproachCall(array $data): bool
    {
        $wanted = trim($this->ReadPropertyString('ApproachZone'));
        if ($wanted === '') {
            return false;
        }
        foreach (['name', 'zone', 'bereich'] as $key) {
            if (isset($data[$key]) && is_scalar($data[$key]) && strcasecmp(trim((string) $data[$key]), $wanted) === 0) {
                return true;
            }
        }
        return false;
    }

    private function HandleApproachCall(array $person, array $data, string $detail): void
    {
        $name = $person['name'];
        $zone = trim($this->ReadPropertyString('ApproachZone'));
        $inside = $this->HookDirection($data);
        if ($inside === null) {
            http_response_code(200);
            echo 'Betreten/Verlassen nicht erkannt: event=enter bzw. event=exit an die Adresse anhängen.';
            $this->AddLog('Geofence-Aufruf ' . $name . ' (Anreise-Zone „' . $zone . '“): Betreten/Verlassen nicht erkannt (' . $detail . ')', 'fault');
            return;
        }
        $this->AddLog('Geofence-Aufruf ' . $name . ': Anreise-Zone „' . $zone . '“ ' . ($inside ? 'betreten' : 'verlassen') . ' (' . $detail . ')', 'hook');
        $answer = $this->WithLock('Anwesenheit', function () use ($person, $inside, $name) {
            $now = time();
            $state = $this->GetState();
            $approach = $this->ReadApproach();
            $mac = $person['mac'];
            if ($inside) {
                $s = $state[$mac] ?? null;
                if (!$person['counts']) {
                    $this->AddLog($name . ' in der Anreise-Zone, zählt aber nicht zur Anwesenheit dieser Wohnung' . ($person['doorOnly'] ? ' (nur Türfreigabe)' : '') . ': „Person nähert sich“ bleibt unverändert', 'approach');
                    $answer = 'OK: ' . $name . ' zählt hier nicht, ignoriert';
                } elseif ($s !== null && !$s['away'] && !$s['forgotten']) {
                    $this->AddLog($name . ' in der Anreise-Zone, ist aber schon zuhause: ignoriert', 'approach');
                    $answer = 'OK: ' . $name . ' ist zuhause, ignoriert';
                } elseif (isset($approach[$mac])) {
                    $answer = 'OK: ' . $name . ' nähert sich (schon gemeldet)';
                } else {
                    $limit = max(0, $this->Cfg('ApproachTimeout')) * 60;
                    $approach[$mac] = [$now, $limit > 0 ? $now + $limit : 0];
                    $this->AddLog($name . ' nähert sich (Anreise-Zone betreten): „Person nähert sich“ an' . ($limit > 0 ? ', längstens bis ' . date('H:i', $now + $limit) : ''), 'approach');
                    $answer = 'OK: ' . $name . ' nähert sich';
                }
            } elseif (isset($approach[$mac])) {
                $this->AddLog($name . ' hat die Anreise-Zone verlassen (nach ' . $this->Duration($now - (int) $approach[$mac][0]) . '), nähert sich nicht mehr', 'approach');
                unset($approach[$mac]);
                $answer = 'OK: ' . $name . ' nähert sich nicht mehr';
            } else {
                $answer = 'OK: ' . $name . ' außerhalb der Anreise-Zone';
            }
            $this->WriteApproach($approach);
            $this->UpdateApproach($this->GetPersonList(), $state, $now);
            return $answer;
        });
        echo $answer;
    }

    private function ReadApproach(): array
    {
        $approach = json_decode($this->ReadAttributeString('Approach'), true);
        return is_array($approach) ? $approach : [];
    }

    private function WriteApproach(array $approach): void
    {
        $this->WriteAttributeString('Approach', json_encode((object) $approach));
    }

    /**
     * Ausgang "Person nähert sich": an, solange mindestens eine zählende Person der Wohnung in der Anreise-Zone
     * gemeldet und noch nicht zuhause ist. Aus bei Ankunft (WLAN bzw. Erkennung der Person), nach der Höchstdauer
     * oder wenn die Person nicht mehr in der Liste steht bzw. nicht mehr zählt.
     */
    private function UpdateApproach(array $persons, array $state, int $now): void
    {
        $approach = $this->ReadApproach();
        $byMac = [];
        foreach ($persons as $p) {
            $byMac[$p['mac']] = $p;
        }
        $changed = false;
        foreach ($approach as $mac => [$since, $until]) {
            $p = $byMac[$mac] ?? null;
            $s = $state[$mac] ?? null;
            if ($p === null || !$p['counts']) {
                $this->AddLog(($p['name'] ?? 'Unbekannte Person') . ': „Person nähert sich“ beendet (zählt nicht mehr zur Anwesenheit bzw. nicht mehr in der Liste)', 'approach');
            } elseif ($s !== null && !$s['away'] && !$s['forgotten']) {
                $this->AddLog($p['name'] . ' angekommen: „Person nähert sich“ beendet (Anreise ' . $this->Duration(max(0, $now - (int) $since)) . ')', 'approach');
            } elseif ((int) $until > 0 && $now >= (int) $until) {
                $this->AddLog($p['name'] . ' nach ' . $this->Duration((int) $until - (int) $since) . ' in der Anreise-Zone noch nicht angekommen: „Person nähert sich“ beendet (Höchstdauer)', 'approach');
            } else {
                continue;
            }
            unset($approach[$mac]);
            $changed = true;
        }
        if ($changed) {
            $this->WriteApproach($approach);
        }
        $names = [];
        foreach (array_keys($approach) as $mac) {
            $names[] = $byMac[$mac]['name'] ?? (string) $mac;
        }
        $this->SetValueIfChanged('NaehertSich', count($names) > 0);
        $this->SetValueIfChanged('NaehertSichWer', implode(', ', $names));
    }

    /** true = betreten, false = verlassen, null = nicht erkannt. */
    private function HookDirection(array $data): ?bool
    {
        foreach (['event', 'trigger', 'transition', 'zustand', 'action'] as $key) {
            if (isset($data[$key]) && is_scalar($data[$key])) {
                $v = strtolower(trim((string) $data[$key]));
                if (in_array($v, ['enter', 'entry', 'entered', 'betreten', 'in', 'arrive', '1', 'true'], true)) {
                    return true;
                }
                if (in_array($v, ['exit', 'leave', 'left', 'exited', 'verlassen', 'out', '0', 'false'], true)) {
                    return false;
                }
            }
        }
        if (isset($data['entry']) && is_scalar($data['entry']) && trim((string) $data['entry']) !== '') {
            return (int) $data['entry'] > 0 || strtolower((string) $data['entry']) === 'true';
        }
        if (isset($data['enter'])) {
            return true;
        }
        if (isset($data['exit'])) {
            return false;
        }
        return null;
    }

    private function ShortParams(array $data): string
    {
        $parts = [];
        foreach ($data as $k => $v) {
            $parts[] = $k . '=' . (is_scalar($v) ? (string) $v : json_encode($v));
        }
        $text = implode(', ', $parts);
        return $text === '' ? 'ohne Daten' : (strlen($text) > 300 ? substr($text, 0, 300) . ' …' : $text);
    }

    public function GetConfigurationForm()
    {
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        $url = $this->HookUrl();
        $text = $url !== ''
            ? 'Adresse für die App: ' . $url . '?person=NAME&event=enter (Zone betreten) bzw. …&event=exit (Zone verlassen). NAME = Name der Person aus der Liste, z. B. Max.'
            : 'Adresse für die App: deine Connect-Adresse + ' . $this->ActiveHookPath() . '?person=NAME&event=enter bzw. &event=exit (Connect-Adresse: Kern-Instanzen › Connect).';
        $approachZone = trim($this->ReadPropertyString('ApproachZone'));
        if ($approachZone !== '') {
            $base = $url !== '' ? $url : 'Connect-Adresse + ' . $this->ActiveHookPath();
            $text .= "\n\nAnreise-Zone „" . $approachZone . '“ (Zone in der App genau so nennen, oder eigenes Server-Profil mit dieser Adresse): ' . $base . '?person=NAME&zone=' . rawurlencode($approachZone) . '&event=enter bzw. …&event=exit';
        }
        if ($this->ReadPropertyBoolean('GeoHookEnabled') && $this->ReadAttributeString('HookRegistered') === '') {
            $text = 'ACHTUNG: Die Geofence-Adresse ' . $this->HookPath() . ' ist schon an eine andere Instanz vergeben. Bitte einen anderen Namen eintragen und speichern.';
        }
        foreach ($this->SharedPersons() as $hint) {
            $text .= "\n\n" . $hint;
        }
        $noCount = $this->NoResidentHint();
        if ($noCount !== '') {
            $text .= "\n\n" . $noCount;
        }
        array_walk_recursive($form, function (&$value) use ($text) {
            if ($value === '%HOOKURL%') {
                $value = $text;
            }
        });
        return json_encode($form);
    }

    // ---------------------------------------------------------------- UniFi

    private function UniFiConfigured(): bool
    {
        if (trim($this->ReadPropertyString('UniFiHost')) === '') {
            return false;
        }
        if ($this->ReadPropertyInteger('UniFiAuth') === 0) {
            return trim($this->ReadPropertyString('UniFiApiKey')) !== '';
        }
        return trim($this->ReadPropertyString('UniFiUser')) !== '' && $this->ReadPropertyString('UniFiPassword') !== '';
    }

    private function SetPollTimer(): void
    {
        $this->SetTimerInterval('Poll', $this->IsUniFi() && $this->UniFiConfigured() ? max(5, $this->Cfg('UniFiInterval')) * 1000 : 0);
    }

    /** Basisadresse, z. B. https://192.168.10.10:11443 (UniFi OS Server) oder https://192.168.10.1 (Konsole, Port 443). */
    private function UniFiBase(): string
    {
        $host = trim($this->ReadPropertyString('UniFiHost'));
        $host = preg_replace('#^https?://#i', '', $host);
        $host = rtrim((string) $host, '/');
        if (!preg_match('/:\d+$/', $host)) {
            $port = $this->ReadPropertyInteger('UniFiPort');
            if ($port > 0 && $port !== 443) {
                $host .= ':' . $port;
            }
        }
        return 'https://' . $host;
    }

    private function PollUniFi(): void
    {
        if (!$this->IsUniFi() || !$this->UniFiConfigured()) {
            return;
        }
        $this->FetchAndStoreUniFi();
        $this->Evaluate([]);
    }

    private function FetchAndStoreUniFi(): bool
    {
        [$ok, $macs, $error] = $this->FetchUniFi();
        if ($ok) {
            $this->StoreUniFi($macs);
            return true;
        }
        $this->WriteAttributeString('UniFiError', $error);
        $this->SendDebug('UniFi', 'Fehler: ' . $error, 0);
        return false;
    }

    private function StoreUniFi(array $macs): void
    {
        $this->WriteAttributeString('UniFiOnline', json_encode(array_values($macs)));
        $this->WriteAttributeInteger('UniFiLastOK', time());
        $this->WriteAttributeString('UniFiError', '');
    }

    /** Verbundene Geräte abfragen. Ergebnis: [ok, MAC-Liste (ohne Trenner, groß), Fehlertext, Anzahl]. */
    private function FetchUniFi(): array
    {
        try {
            if ($this->ReadPropertyInteger('UniFiAuth') === 0) {
                $macs = $this->FetchUniFiApiKey();
            } else {
                $macs = $this->FetchUniFiLogin();
            }
        } catch (Throwable $e) {
            return [false, [], $e->getMessage(), 0];
        }
        $this->SendDebug('UniFi', count($macs) . ' Geräte verbunden', 0);
        return [true, $macs, '', count($macs)];
    }

    /** Offizielle Network-API (ab UniFi Network 10.1) mit API-Schlüssel. */
    private function FetchUniFiApiKey(): array
    {
        $headers = ['X-API-KEY: ' . trim($this->ReadPropertyString('UniFiApiKey')), 'Accept: application/json'];
        $base = $this->UniFiBase() . self::UNIFI_API;
        $siteId = $this->ReadAttributeString('UniFiSiteId');
        if ($siteId === '') {
            [$code, $body] = $this->Http('GET', $base . '/sites?limit=100', $headers);
            $this->CheckHttp($code, 'Sites');
            $data = json_decode($body, true)['data'] ?? null;
            if (!is_array($data) || count($data) === 0) {
                throw new Exception('Controller liefert keine Site');
            }
            $wanted = strtolower(trim($this->ReadPropertyString('UniFiSite')));
            $siteId = (string) ($data[0]['id'] ?? '');
            foreach ($data as $site) {
                if (in_array($wanted, [strtolower((string) ($site['internalReference'] ?? '')), strtolower((string) ($site['name'] ?? '')), strtolower((string) ($site['id'] ?? ''))], true)) {
                    $siteId = (string) $site['id'];
                    break;
                }
            }
            $this->WriteAttributeString('UniFiSiteId', $siteId);
        }
        $macs = [];
        $offset = 0;
        for ($page = 0; $page < 20; $page++) {
            [$code, $body] = $this->Http('GET', $base . '/sites/' . rawurlencode($siteId) . '/clients?offset=' . $offset . '&limit=100', $headers);
            if ($code === 404) {
                $this->WriteAttributeString('UniFiSiteId', '');
            }
            $this->CheckHttp($code, 'Clients');
            $json = json_decode($body, true);
            if (!is_array($json) || !isset($json['data']) || !is_array($json['data'])) {
                throw new Exception('unerwartete Antwort des Controllers');
            }
            foreach ($json['data'] as $client) {
                $mac = $this->NormalizeMac((string) ($client['macAddress'] ?? ''));
                if ($mac !== '') {
                    $macs[] = $mac;
                }
            }
            $count = count($json['data']);
            $offset += $count;
            if ($count === 0 || $offset >= (int) ($json['totalCount'] ?? 0)) {
                break;
            }
        }
        return array_values(array_unique($macs));
    }

    /** Ersatz für ältere Versionen: Anmeldung mit lokalem UniFi-Benutzer, Liste stat/sta. */
    private function FetchUniFiLogin(): array
    {
        $site = trim($this->ReadPropertyString('UniFiSite'));
        $url = $this->UniFiBase() . '/proxy/network/api/s/' . rawurlencode($site !== '' ? $site : 'default') . '/stat/sta';
        for ($try = 0; $try < 2; $try++) {
            if ($this->ReadAttributeString('UniFiCookie') === '') {
                $this->UniFiLogin();
            }
            $headers = ['Accept: application/json', 'Cookie: ' . $this->ReadAttributeString('UniFiCookie')];
            if ($this->ReadAttributeString('UniFiCsrf') !== '') {
                $headers[] = 'X-CSRF-Token: ' . $this->ReadAttributeString('UniFiCsrf');
            }
            [$code, $body] = $this->Http('GET', $url, $headers);
            if ($code === 401 && $try === 0) {
                $this->WriteAttributeString('UniFiCookie', '');
                continue;
            }
            $this->CheckHttp($code, 'Clients');
            $json = json_decode($body, true);
            if (!is_array($json) || !isset($json['data']) || !is_array($json['data'])) {
                throw new Exception('unerwartete Antwort des Controllers');
            }
            $macs = [];
            foreach ($json['data'] as $client) {
                $mac = $this->NormalizeMac((string) ($client['mac'] ?? ''));
                if ($mac !== '') {
                    $macs[] = $mac;
                }
            }
            return array_values(array_unique($macs));
        }
        throw new Exception('Anmeldung abgelehnt (Benutzer/Passwort prüfen)');
    }

    private function UniFiLogin(): void
    {
        $body = json_encode(['username' => $this->ReadPropertyString('UniFiUser'), 'password' => $this->ReadPropertyString('UniFiPassword'), 'remember' => true]);
        [$code, , $responseHeaders] = $this->Http('POST', $this->UniFiBase() . '/api/auth/login', ['Content-Type: application/json', 'Accept: application/json'], $body);
        $this->CheckHttp($code, 'Anmeldung');
        $cookies = [];
        $csrf = '';
        foreach ($responseHeaders as $line) {
            if (preg_match('/^set-cookie:\s*([^=;\s]+=[^;]*)/i', $line, $m)) {
                $cookies[] = trim($m[1]);
            } elseif (preg_match('/^x-csrf-token:\s*(\S+)/i', $line, $m)) {
                $csrf = $m[1];
            }
        }
        if (count($cookies) === 0) {
            throw new Exception('Anmeldung ohne Sitzung (Benutzer/Passwort prüfen)');
        }
        $this->WriteAttributeString('UniFiCookie', implode('; ', $cookies));
        $this->WriteAttributeString('UniFiCsrf', $csrf);
    }

    private function CheckHttp(int $code, string $what): void
    {
        if ($code >= 200 && $code < 300) {
            return;
        }
        if ($code === 0) {
            throw new Exception('keine Verbindung zu ' . $this->UniFiBase() . ' (Adresse und Port prüfen)');
        }
        if ($code === 401 || $code === 403) {
            throw new Exception('Zugang abgelehnt, HTTP ' . $code . ' (' . ($this->ReadPropertyInteger('UniFiAuth') === 0 ? 'API-Schlüssel' : 'Benutzer/Passwort') . ' prüfen)');
        }
        if ($code === 404) {
            throw new Exception($what . ': Schnittstelle nicht gefunden, HTTP 404 (Port prüfen; API-Schlüssel braucht UniFi Network ab 10.1, sonst Anmeldung mit Benutzer wählen)');
        }
        throw new Exception($what . ': HTTP ' . $code);
    }

    /** HTTP-Aufruf. Ergebnis: [Code, Inhalt, Antwort-Kopfzeilen]. Eigene Zertifikate im Heimnetz werden akzeptiert. */
    private function Http(string $method, string $url, array $headers, string $body = ''): array
    {
        $responseHeaders = [];
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$responseHeaders) {
                $responseHeaders[] = trim($line);
                return strlen($line);
            }
        ];
        if ($method === 'POST') {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, $options);
        $result = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$code, is_string($result) ? $result : '', $responseHeaders];
    }

    private function NormalizeMac(string $mac): string
    {
        $mac = strtoupper((string) preg_replace('/[^0-9A-Fa-f]/', '', $mac));
        return strlen($mac) === 12 ? $mac : '';
    }

    // ---------------------------------------------------------------- Hilfen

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

    /**
     * Ab v1.9.6, zwei Wohnungen: Personen, die auch in einer anderen Anwesenheit-Instanz stehen.
     * Das WLAN ist für beide Wohnungen dasselbe: Das Handy ist also in BEIDEN Wohnungen "im WLAN".
     * "Darf bedienen" in beiden heißt dann: Es blockiert die Automatik beider Wohnungen und gibt beide
     * Haustüren frei. "Zählt zur Anwesenheit" in beiden heißt: Beide Wohnungen gelten als bewohnt.
     */
    private function SharedPersons(): array
    {
        $hints = [];
        $mine = [];
        foreach ($this->GetPersonList() as $p) {
            $mine[$p['mac']] = $p;
        }
        if (count($mine) === 0) {
            return [];
        }
        foreach (IPS_GetInstanceListByModuleID('{688A72E7-3376-4949-9015-9C6B933466FC}') as $id) {
            if ($id === $this->InstanceID) {
                continue;
            }
            try {
                $list = json_decode((string) @IPS_GetProperty($id, 'Persons'), true);
            } catch (Throwable $e) {
                $list = [];
            }
            foreach (is_array($list) ? $list : [] as $row) {
                $mac = $this->NormalizeMac((string) ($row['MAC'] ?? ''));
                if (!isset($mine[$mac])) {
                    continue;
                }
                $p = $mine[$mac];
                $what = [];
                $otherDoorOnly = (bool) ($row['DoorOnly'] ?? false);
                if ($p['mayOperate'] && !$otherDoorOnly && (bool) ($row['MayOperate'] ?? true)) {
                    $what[] = '„Darf bedienen“ blockiert dann in beiden Wohnungen das automatische Scharfschalten und gibt beide Haustüren frei';
                }
                if ($p['counts'] && !$otherDoorOnly && (bool) ($row['CountsPresence'] ?? true)) {
                    $what[] = '„Zählt zur Anwesenheit“ lässt beide Wohnungen als bewohnt gelten';
                }
                if (count($what) > 0) {
                    // Ab v1.9.8 eindeutig: Der Hinweis steht in BEIDEN Instanzen, also beide beim Namen nennen.
                    $hints[] = 'Hinweis: ' . $p['name'] . ' steht in dieser Anwesenheit („' . IPS_GetName($this->InstanceID) . '“, #' . $this->InstanceID . ') und auch in „' . IPS_GetName($id) . '“ (#' . $id . '), beide Male als Bewohner. Das WLAN ist für beide Wohnungen dasselbe. ' . implode('; ', $what) . '. '
                        . 'So richtig: In der Anwesenheit der Wohnung, in der ' . $p['name'] . ' WOHNT, „Zählt zur Anwesenheit“ und „Darf bedienen“ anlassen. Nur in der Anwesenheit der ANDEREN Wohnung bei ' . $p['name'] . ' „Nur Türfreigabe (Gast)“ anhaken (oder die Person dort weglassen). Nicht in beiden ändern, sonst zählt ' . $p['name'] . ' nirgends.';
                }
            }
        }
        return $hints;
    }

    /** Ab v1.9.8: Rolle einer Person für das Protokoll (zählt / nur bedienen / Gast / nichts). */
    private function RoleText(array $p, bool $online): string
    {
        if ($p['doorOnly']) {
            return 'nur Türfreigabe (Gast), zählt nicht zur Anwesenheit';
        }
        if ($p['counts']) {
            return $online ? 'zählt als zuhause' : 'zählt als abwesend';
        }
        return $p['mayOperate']
            ? 'zählt nicht zur Anwesenheit (nur „Darf bedienen“)'
            : 'zählt nicht zur Anwesenheit und darf nicht bedienen (beide Haken aus)';
    }

    /**
     * Ab v1.9.8: Warnung, wenn in der Personenliste niemand zur Anwesenheit zählt.
     * Dann gilt die Wohnung immer als leer, auch wenn alle Handys im WLAN sind.
     */
    private function NoResidentHint(): string
    {
        $persons = $this->GetPersonList();
        if (count($persons) === 0 || count(array_filter($persons, fn ($p) => $p['counts'])) > 0) {
            return '';
        }
        $names = array_map(fn ($p) => $p['name'] . ($p['doorOnly'] ? ' (Nur Türfreigabe)' : ' (Haken „Zählt zur Anwesenheit“ aus)'), $persons);
        return 'ACHTUNG: In dieser Anwesenheit zählt niemand zur Anwesenheit: ' . implode(', ', $names) . '. „Jemand zuhause“ bleibt deshalb immer aus und „Personen zuhause“ 0, auch wenn die Handys im WLAN sind, und die Alarmzentrale schaltet automatisch scharf. Bei den Bewohnern dieser Wohnung „Zählt zur Anwesenheit“ und „Darf bedienen“ anhaken und „Nur Türfreigabe (Gast)“ ausschalten.';
    }

    private function GetPersonList(): array
    {
        $list = json_decode($this->ReadPropertyString('Persons'), true);
        $result = [];
        foreach (is_array($list) ? $list : [] as $row) {
            $mac = $this->NormalizeMac((string) ($row['MAC'] ?? ''));
            // Ab v1.9.9: Erkennung je Person. 0 = WLAN mit Geofence (wie bisher, Geofence nur wenn eingetragen
            // und "Geofence nutzen" an), 1 = nur WLAN, 2 = nur Geofence (ohne WLAN).
            $detect = (int) ($row['Detection'] ?? 0);
            $detect = in_array($detect, [0, 1, 2], true) ? $detect : 0;
            $name = trim((string) ($row['Name'] ?? ''));
            if ($mac === '' && $detect === 2 && $name !== '') {
                // "Nur Geofence" braucht keine MAC: fester Schlüssel aus dem Namen
                $mac = strtoupper(substr(md5('geo:' . $name), 0, 12));
            }
            if ($mac === '') {
                continue;
            }
            // Ab v1.9.7: "Nur Türfreigabe" (Gast, z. B. aus der anderen Wohnung): zählt nie zur Anwesenheit,
            // darf nicht bedienen, blockiert nichts. Die Alarmzentrale gibt mit dem Handy nur die Haustür frei.
            $doorOnly = (bool) ($row['DoorOnly'] ?? false);
            $result[] = [
                'name'       => trim((string) ($row['Name'] ?? '')) !== '' ? trim((string) $row['Name']) : $mac,
                'mac'        => $mac,
                'counts'     => !$doorOnly && (bool) ($row['CountsPresence'] ?? true),
                'mayOperate' => !$doorOnly && (bool) ($row['MayOperate'] ?? true),
                'doorOnly'   => $doorOnly,
                'geofence'   => (int) ($row['GeofenceID'] ?? 0),
                'geoDevice'  => trim((string) ($row['GeoDevice'] ?? '')),
                'detect'     => $detect,
                'geoOnly'    => $detect === 2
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
        return ['online' => false, 'away' => true, 'forgotten' => false, 'offlineSince' => 0, 'lastArrival' => 0, 'bridging' => false, 'zoneUntil' => 0];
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
            'AwayDelay'      => ['int', 'Einstellung: Karenzzeit (abwesend nach)', $this->SettingSlider(1, 120, 1, ' min', 'clock')],
            'UniFiInterval'  => ['int', 'Einstellung: UniFi abfragen alle', $this->SettingSlider(5, 300, 5, ' s', 'clock')],
            'FritzReserve'   => ['bool', 'Einstellung: FRITZ!Box als Reserve, wenn UniFi ausfällt', '~Switch'],
            'UseGeofence'    => ['bool', 'Einstellung: Geofence nutzen', '~Switch'],
            'GeofenceBridge' => ['int', 'Einstellung: Geofence überbrückt WLAN-Ausfall längstens (0 = unbegrenzt)', $this->SettingSlider(0, 240, 5, ' min', 'clock')],
            'ZoneArrivalWait' => ['int', 'Einstellung: Wartezeit nach Ankunft im Umfeld (0 = aus)', $this->SettingSlider(0, 10, 1, ' min', 'clock')],
            'ApproachTimeout' => ['int', 'Einstellung: „Person nähert sich“ endet spätestens nach (0 = ohne Zeitlimit)', $this->SettingSlider(0, 480, 15, ' min', 'clock')],
            'MaxDataAge'     => ['int', 'Einstellung: Störung, wenn FRITZ!Box-Daten älter als', $this->SettingSlider(0, 120, 1, ' min', 'clock')],
            'LogSize'    => ['int', 'Einstellung: Protokoll Einträge', $this->SettingSlider(10, 500, 10, '')],
            'LogWlan'    => ['bool', 'Einstellung: Protokoll mit WLAN-Aussetzern', '~Switch'],
            'LogToAlarm' => ['bool', 'Einstellung: Kommen/Gehen ins Protokoll der Alarmzentrale', '~Switch']
        ];
    }

    private function OnSettingChanged(string $ident): void
    {
        if (strpos($ident, 'CfgLog') === 0) {
            $this->RenderLog();
            return;
        }
        if ($ident === 'CfgUniFiInterval') {
            $this->SetPollTimer();
        }
        $this->Evaluate([]);
    }
}
