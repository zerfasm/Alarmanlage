<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/SettingsTrait.php';
require_once __DIR__ . '/../libs/LockTrait.php';
require_once __DIR__ . '/../libs/LogTrait.php';
require_once __DIR__ . '/../libs/CertTrait.php';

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
    use LogTrait;
    use CertTrait;

    /** Meldungen an die Alarmzentrale, die erst nach dem Lösen der Sperre verschickt werden (ab v1.9.5). */
    private array $alarmQueue = [];

    private const SOURCE_FRITZ = 0;
    private const SOURCE_UNIFI = 1;
    private const MIN_PASSWORD = 12;
    private const MAX_SENDERS = 50;
    private const MAX_REPORT_AGE = 600;

    /** So lange muss das Handy nach „verlassen“ durchgehend im WLAN sein, damit die Meldung zurückgenommen wird (s). */
    private const REVOKE_EXIT_AFTER = 600;
    private const SSID_ERROR = '„Nur diese WLANs“ geht nicht mit API-Schlüssel, weil UniFi dort kein WLAN je Gerät angibt. Bitte Anmeldung „Lokaler Benutzer“ wählen oder das Feld leeren.';
    private const NO_GUEST_INFO = 'Der Controller liefert keine Angabe, welche Geräte Gäste sind. Geräte im Gäste-WLAN lassen sich deshalb nicht ausschließen.';
    private const UNIFI_API = '/proxy/network/integration/v1';
    private const LOCATION_PARAMS = '&realLatitude=${realLatitude}&realLongitude=${realLongitude}&accuracy=${accuracy}';
    private const ARCHIVE_CONTROL = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';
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
        // Ab v1.9.21: nur Geräte in diesen WLANs zählen (leer = alle außer Gäste)
        $this->RegisterPropertyString('UniFiSSIDs', '');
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
        // Ab v1.9.21: gemeinsame Anmeldung nur noch als Übergang, jede Person hat einen eigenen Schlüssel
        $this->RegisterPropertyBoolean('GeoSharedLogin', true);
        $this->RegisterPropertyString('GeoZone', '');
        // Ab v2.0.2: gemeldeten Standort ins Protokoll dieser Instanz schreiben (nirgends sonst)
        $this->RegisterPropertyBoolean('GeoLogLocation', true);
        $this->RegisterAttributeString('HookGeo', '{}');
        $this->RegisterAttributeString('GeoSelfHint', '-');
        $this->RegisterAttributeString('HookRegistered', '');
        $this->RegisterAttributeString('HookFails', '{}');
        // Ab v1.9.21
        $this->RegisterAttributeString('CertPins', '{}');
        $this->RegisterAttributeString('GeoKeys', '{}');
        $this->RegisterAttributeInteger('GeoShortUntil', -1);
        $this->RegisterAttributeString('GeoShortHash', '');
        $this->RegisterAttributeString('GeoSharedSeen', '{}');
        $this->RegisterAttributeString('HookLast', '{}');
        $this->RegisterAttributeString('HookNoise', '{}');
        // Ab v1.9.11: Anreise-Zone ("Person nähert sich")
        $this->RegisterPropertyString('ApproachZone', 'Anreise');
        $this->RegisterPropertyInteger('ApproachTimeout', 60);
        $this->RegisterAttributeString('Approach', '{}');

        // Ab v2.0.2: Anwesenheits-, WLAN- und Geofence-Variablen ins Archiv von Symcon
        $this->RegisterPropertyBoolean('ArchiveVariables', true);
        $this->RegisterAttributeString('ArchiveSeen', '{}');

        $this->RegisterPropertyInteger('LogSize', 100);
        $this->RegisterPropertyInteger('LogDays', 14);
        $this->RegisterPropertyBoolean('LogWlan', true);
        $this->RegisterPropertyBoolean('LogToAlarm', true);

        $this->RegisterAttributeString('PersonState', '{}');
        $this->RegisterAttributeString('Log', '[]');
        $this->RegisterAttributeString('LogPurged', '');
        $this->RegisterAttributeBoolean('LogCleaned', false);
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
        // Ab v1.9.21: letzte Abfrage: liefert der Controller eine Gast-Angabe, welche Handys zählen nicht (MAC => Grund)
        $this->RegisterAttributeString('UniFiFilter', '{}');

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
        $this->RegisterTimer('FormSync', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'T_FormSync\', 0);');
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $existing = !in_array($this->ReadAttributeString('SettingsSeed'), ['', '{}', '[]'], true);
        $this->MaintainSettings(300);
        $this->MaintainGeoKeys();
        $this->CleanOldLog();
        $this->PurgeLog(true);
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
        $this->PrepareSharedLogin($existing);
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
            if (!$p['geoOnly']) {
                $keep[] = 'W' . $p['mac'];
                $this->MaintainVariable('W' . $p['mac'], $p['name'] . ' im WLAN', VARIABLETYPE_BOOLEAN, '~Switch', 150 + $pos, true);
            }
            if ($p['geofence'] > 0) {
                $this->RegisterMessage($p['geofence'], VM_UPDATE);
            }
            if ($p['geofence'] > 0 || $p['geoSelf'] || $this->HookState($p['mac']) !== null) {
                // "im Umfeld": für eigene Ereignisse (Hoflicht, Heizung), folgt dem Geofence
                $keep[] = 'U' . $p['mac'];
                $this->MaintainVariable('U' . $p['mac'], $p['name'] . ' im Umfeld', VARIABLETYPE_BOOLEAN, '~Presence', 200 + $pos, true);
            }
        }
        foreach (IPS_GetChildrenIDs($this->InstanceID) as $child) {
            $obj = IPS_GetObject($child);
            if ($obj['ObjectType'] === OBJECTTYPE_VARIABLE && preg_match('/^[PUW][0-9A-F]{12}$/', $obj['ObjectIdent']) && !in_array($obj['ObjectIdent'], $keep, true)) {
                $this->UnregisterVariable($obj['ObjectIdent']);
            }
        }
        $this->HintOwnZoneVariables($persons);
        $this->MaintainArchive();

        if ($this->IsUniFi()) {
            if (!$this->UniFiConfigured()) {
                $this->SetStatus(202);
                $this->SetTimerInterval('Evaluate', 0);
                $this->SetTimerInterval('Poll', 0);
                return;
            }
            if ($this->SsidFilterUnusable()) {
                // Nicht still alle Geräte zählen: Quelle gilt als gestört, bis die Einstellung stimmt.
                $this->SetStatus(203);
                $this->SetTimerInterval('Evaluate', 0);
                $this->SetTimerInterval('Poll', 0);
                $this->WriteAttributeString('UniFiError', self::SSID_ERROR);
                $this->Evaluate([]);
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

    /**
     * Ab v2.0.8: Hinweis auf „… im Umfeld“ als Geofence-Variable nur einmal für alle Personen, nicht bei jedem
     * Übernehmen. Ältere gleiche Hinweise werden dabei aus dem Protokoll entfernt.
     */
    private function HintOwnZoneVariables(array $persons): void
    {
        $names = implode(', ', array_column(array_filter($persons, fn ($p) => $p['geoSelf']), 'name'));
        if ($this->ReadAttributeString('GeoSelfHint') === $names) {
            return;
        }
        $this->WriteAttributeString('GeoSelfHint', $names);
        $this->WithLock('Protokoll', function () {
            $log = json_decode($this->ReadAttributeString('Log'), true) ?: [];
            $rest = array_values(array_filter($log, fn ($row) => !str_contains((string) ($row[1] ?? ''), 'Als Geofence-Variable ist die eigene Ausgabe')));
            if (count($rest) !== count($log)) {
                $this->WriteAttributeString('Log', json_encode($rest));
                $this->RenderLog();
            }
        }, 5000);
        if ($names !== '') {
            $this->AddLog($names . ': Als Geofence-Variable ist die eigene Ausgabe „… im Umfeld“ eingetragen. Das stört nicht, es zählen die Aufrufe der App. Die Spalte „Geofence-Variable“ kann geleert werden', 'info');
        }
    }

    /**
     * Ab v2.0.2: Archivierung der Anwesenheits-, WLAN- und Geofence-Variablen einschalten. Jede Variable nur einmal:
     * Wer eine im Archiv von Hand abschaltet, bekommt sie nicht wieder eingeschaltet. Schalter aus: nur die
     * Variablen abschalten, die das Modul selbst eingeschaltet hat. ArchiveSeen: ID => vom Modul eingeschaltet.
     */
    private function MaintainArchive(): void
    {
        $archive = IPS_GetInstanceListByModuleID(self::ARCHIVE_CONTROL)[0] ?? 0;
        if ($archive === 0 || !function_exists('AC_SetLoggingStatus')) {
            return;
        }
        $wanted = $this->ReadPropertyBoolean('ArchiveVariables');
        $old = json_decode($this->ReadAttributeString('ArchiveSeen'), true) ?: [];
        $seen = [];
        $changed = false;
        try {
            foreach (IPS_GetChildrenIDs($this->InstanceID) as $vid) {
                if (!preg_match('/^(Anwesend|NaehertSich|[PUW][0-9A-F]{12})$/', IPS_GetObject($vid)['ObjectIdent'])) {
                    continue;
                }
                if (!$wanted) {
                    if (!empty($old[$vid]) && AC_GetLoggingStatus($archive, $vid)) {
                        AC_SetLoggingStatus($archive, $vid, false);
                        $changed = true;
                    }
                    continue;
                }
                $seen[$vid] = $old[$vid] ?? false;
                if (!isset($old[$vid]) && !AC_GetLoggingStatus($archive, $vid)) {
                    AC_SetLoggingStatus($archive, $vid, true);
                    $seen[$vid] = $changed = true;
                }
            }
            if ($changed) {
                IPS_ApplyChanges($archive);
            }
            $this->WriteAttributeString('ArchiveSeen', json_encode((object) $seen));
        } catch (Throwable $e) {
            $this->LogMessage('Archivierung nicht umgestellt: ' . $e->getMessage(), KL_WARNING);
        }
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
        if ($Ident === 'T_FormSync') {
            // Ruft ApplyChanges auf, daher ohne Sperre (ab v2.0.7).
            $this->OnFormSync();
            return;
        }
        switch ($Ident) {
            case 'Evaluate':
                $this->Evaluate([]);
                $this->PurgeLog();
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
        [$ok, $macs, $error, $total, $filter] = $this->FetchUniFi();
        if (!$ok) {
            return 'UniFi-Abfrage fehlgeschlagen: ' . $error;
        }
        $this->StoreUniFi($macs, $filter);
        $excluded = $filter['excluded'];
        $lines = ['UniFi OK: ' . $total . ' Geräte verbunden' . (count($excluded) > 0 ? ', davon ' . count($excluded) . ' nicht gezählt (Gast oder anderes WLAN)' : '') . '.'];
        if (!$filter['guestInfo']) {
            $lines[] = self::NO_GUEST_INFO;
        }
        foreach ($this->GetPersonList() as $p) {
            if ($p['geoOnly']) {
                $lines[] = $p['name'] . ': nur Geofence, WLAN wird nicht beachtet';
                continue;
            }
            $lines[] = $p['name'] . ' (' . $this->FormatMac($p['mac']) . '): ' . (in_array($p['mac'], $macs, true) ? 'im WLAN' : (isset($excluded[$p['mac']]) ? 'verbunden, zählt aber nicht: ' . $excluded[$p['mac']] : 'nicht verbunden'));
        }
        if (count($this->GetPersonList()) > 0 && count(array_intersect(array_column($this->GetPersonList(), 'mac'), array_merge($macs, array_map('strval', array_keys($excluded))))) === 0) {
            $lines[] = 'Hinweis: Kein Handy gefunden. Prüfe die MAC-Adressen und ob am Handy die „private/zufällige WLAN-Adresse“ für dein WLAN ausgeschaltet ist.';
        }
        $this->Evaluate([]);
        return implode("\n", $lines);
    }

    /** Zertifikat des UniFi-Controllers lesen und seinen Fingerabdruck speichern (Knopf im Formular). */
    public function SaveCertificate(): string
    {
        if (trim($this->ReadPropertyString('UniFiHost')) === '') {
            return 'Bitte zuerst die Adresse des Controllers eintragen und „Änderungen übernehmen“ drücken.';
        }
        $text = $this->StoreCertificates([$this->UniFiBase()]);
        $this->ReloadForm();
        return $text;
    }

    /** Gespeicherten Fingerabdruck löschen: Das Zertifikat wird dann nicht mehr geprüft. */
    public function RemoveCertificate(): string
    {
        $this->WriteAttributeString('CertPins', '{}');
        $this->ReloadForm();
        return 'Fingerabdruck gelöscht. Das Zertifikat wird nicht mehr geprüft.';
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
                'geoOnly'     => $p['geoOnly'],
                'geofenceAt'  => $this->GeofenceHomeSince($p),
                'sharedLogin' => $this->GeofenceByShared($p),
                'geofenceNote' => $this->GeofenceNote($p),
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

            // Ab v2.0.9: „verlassen“ zurücknehmen, wenn das Handy danach durchgehend im WLAN bleibt
            $s['onlineSince'] = $online && $primary && !$frozen ? ((int) ($s['onlineSince'] ?? 0) ?: $now) : 0;
            // Nicht bei unbegrenzter Überbrückung (0): Ginge die Person dann ohne neue Meldung, bliebe sie für immer zuhause.
            if ($bridge > 0 && !$geoOnly && $geo === false && !$s['away'] && !$s['forgotten'] && $this->RevokeExit($p, (int) $s['onlineSince'], $now)) {
                $geo = $raw = $s['geo'] = true;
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
                            if ($this->EndRevokedExit($mac)) {
                                $s['geo'] = false;
                                $this->SetValueIfChanged('U' . $mac, false);
                            }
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
            if (!$p['geoOnly']) {
                $this->SetValueIfChanged('W' . $mac, (bool) $s['online']);
            }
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
            $log = $this->RecentLog(array_slice($log, 0, 500));
            $this->WriteAttributeString('Log', json_encode($log));
            $this->SendDebug('Protokoll', $text, 0);
            $this->RenderLog();
        }, 5000);
    }

    /**
     * Ab v1.9.21 einmal beim Update: Bis v1.9.20 standen alle Angaben der Geofence-App im Protokoll, je nach App
     * auch Standort und Gerätekennung. Sie werden aus den vorhandenen Einträgen entfernt.
     */
    private function CleanOldLog(): void
    {
        if ($this->ReadAttributeBoolean('LogCleaned')) {
            return;
        }
        $this->WriteAttributeBoolean('LogCleaned', true);
        $this->WithLock('Protokoll', function () {
            $log = json_decode($this->ReadAttributeString('Log'), true) ?: [];
            foreach ($log as &$row) {
                if (strpos((string) ($row[1] ?? ''), 'Geofence-Aufruf') === 0) {
                    $row[1] = preg_replace(['/Gerät „.*?“ keiner Person/us', '/[ (:]*\b(GET|POST|HEAD|PUT) .*$/us'], ['Gerät keiner Person', ''], (string) $row[1]);
                }
            }
            unset($row);
            $this->WriteAttributeString('Log', json_encode($log));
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
        $font = $this->LogFont();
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
                . '<td style="' . $font . 'white-space:nowrap;padding:3px 8px;opacity:.7">' . date('d.m. H:i:s', (int) $row[0]) . '</td>'
                . '<td style="' . $font . 'white-space:nowrap;padding:3px 8px 3px 0;color:' . $color . ';font-weight:600">' . $label . '</td>'
                . '<td style="' . $font . 'padding:3px 0">' . htmlspecialchars((string) $row[1]) . '</td></tr>';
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
        if ($this->SsidFilterUnusable()) {
            return [false, 'UniFi'];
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
     * Ab v2.0.5 zählt die neuere Angabe: eingetragene Variable (letzte Änderung) oder letzter Aufruf des eigenen
     * WebHooks. Vorher hatte die Variable immer Vorrang, auch wenn sie seit Tagen stehen geblieben war.
     */
    private function ReadGeofence(array $p): ?bool
    {
        $vid = (int) ($p['geofence'] ?? 0);
        if ($this->GeofenceVariableCounts($p)) {
            return (bool) GetValue($vid);
        }
        return $this->HookState((string) $p['mac']);
    }

    /**
     * Ab v2.0.5: Zählt die eingetragene Geofence-Variable (true) oder der WebHook (false)? Verglichen wird mit der
     * letzten ÄNDERUNG der Variable: wird ein alter Wert nur wiederholt geschrieben, ist er nicht neuer.
     */
    private function GeofenceVariableCounts(array $p): bool
    {
        $vid = (int) ($p['geofence'] ?? 0);
        if ($vid <= 0 || !IPS_VariableExists($vid)) {
            return false;
        }
        $hook = json_decode($this->ReadAttributeString('HookGeo'), true);
        return !isset($hook[$p['mac']]) || (int) $hook[$p['mac']][1] < (int) IPS_GetVariable($vid)['VariableChanged'];
    }

    /**
     * Ab v1.9.21: Zeitpunkt der Geofence-Meldung "zuhause", solange sie gilt, sonst 0. Zweiter Nachweis für
     * "Bei Ankunft automatisch entschärfen". Zählt nur, wenn der Geofence dieser Person genutzt wird.
     */
    private function GeofenceHomeSince(array $p): int
    {
        if ($p['geoOnly'] || $p['detect'] !== 0 || !$this->Cfg('UseGeofence') || $this->ReadGeofence($p) !== true) {
            return 0;
        }
        $since = 0;
        if ($p['geofence'] > 0 && IPS_VariableExists($p['geofence']) && GetValue($p['geofence'])) {
            $since = (int) IPS_GetVariable($p['geofence'])['VariableUpdated'];
        }
        $hook = json_decode($this->ReadAttributeString('HookGeo'), true);
        // Eine Meldung mit der alten gemeinsamen Anmeldung beweist nicht, von wem sie kommt.
        if (!empty($hook[$p['mac']][0]) && ($hook[$p['mac']][2] ?? false) === true) {
            $since = max($since, (int) $hook[$p['mac']][1]);
        }
        return $since;
    }

    /** Ab v2.0.4: Warum Geofence-Aufrufe dieser Person nicht ausgewertet werden, '' = sie werden ausgewertet. */
    private function GeofenceUnused(array $p): string
    {
        if ($p['detect'] === 1) {
            return 'Erkennung steht auf „Nur WLAN“, Geofence zählt nicht';
        }
        if (!$p['geoOnly'] && !$this->Cfg('UseGeofence')) {
            return '„Geofence nutzen“ ist aus';
        }
        if ($this->GeofenceVariableCounts($p)) {
            return 'es zählt die eingetragene Geofence-Variable #' . $p['geofence'] . ', sie steht auf „' . (GetValue($p['geofence']) ? 'zuhause' : 'weg') . '“';
        }
        return '';
    }

    /** Ab v2.0.4: Stand des Geofence für das Protokoll der Alarmzentrale (ohne Standort). */
    private function GeofenceNote(array $p): string
    {
        $unused = $this->GeofenceUnused($p);
        if ($unused !== '') {
            return $unused;
        }
        $hook = json_decode($this->ReadAttributeString('HookGeo'), true);
        if (!isset($hook[$p['mac']])) {
            return 'noch nie ein Geofence-Aufruf';
        }
        return 'letzter Geofence-Aufruf ' . $this->When((int) $hook[$p['mac']][1]) . ' „' . ($hook[$p['mac']][0] ? 'betreten' : 'verlassen') . '“' . (!empty($hook[$p['mac']][3]) ? ' (zurückgenommen, Handy blieb im WLAN)' : '');
    }

    /** Kam die letzte WebHook-Meldung "zuhause" mit der alten gemeinsamen Anmeldung? Dann zählt sie nicht als Nachweis. */
    private function GeofenceByShared(array $p): bool
    {
        $hook = json_decode($this->ReadAttributeString('HookGeo'), true);
        return !$this->GeofenceVariableCounts($p) && !empty($hook[$p['mac']][0]) && ($hook[$p['mac']][2] ?? false) !== true;
    }

    // ---------------------------------------------------------------- Geofence-WebHook (v1.9.3)

    private function HookState(string $mac): ?bool
    {
        $hook = json_decode($this->ReadAttributeString('HookGeo'), true);
        if (!is_array($hook) || !isset($hook[$mac])) {
            return null;
        }
        return $hook[$mac][0] || !empty($hook[$mac][3]);
    }

    /**
     * Ab v2.0.9: Die App hat „verlassen“ gemeldet (z. B. wegen eines falschen Standorts), das Handy war danach aber
     * 10 min durchgehend im WLAN. Dann ist die Person zuhause und der Geofence gilt wieder als „zuhause“, er kann
     * also WLAN-Lücken überbrücken. Nicht sofort, denn beim echten Gehen kommt „verlassen“ oft vor dem WLAN-Verlust.
     * Die Meldung selbst bleibt gespeichert: Als Nachweis für das Entschärfen bei Ankunft zählt weiter nur ein
     * echtes „betreten“ (GeofenceHomeSince).
     */
    private function RevokeExit(array $p, int $onlineSince, int $now): bool
    {
        if ($onlineSince <= 0 || $this->GeofenceVariableCounts($p)) {
            return false;
        }
        $hook = json_decode($this->ReadAttributeString('HookGeo'), true);
        $row = $hook[$p['mac']] ?? null;
        if ($row === null || $row[0] || !empty($row[3]) || $now - max($onlineSince, (int) $row[1]) < self::REVOKE_EXIT_AFTER) {
            return false;
        }
        $hook[$p['mac']][3] = true;
        $this->WriteAttributeString('HookGeo', json_encode($hook));
        $this->AddLog($p['name'] . ': „Zone verlassen“ von ' . date('H:i', (int) $row[1]) . ' zurückgenommen, Handy danach ' . $this->Duration(self::REVOKE_EXIT_AFTER) . ' durchgehend im WLAN. Gilt wieder als im Umfeld', 'geo');
        return true;
    }

    /** Person ist gegangen: Rücknahme beenden, damit das nächste „betreten“ wieder als Wechsel zählt. */
    private function EndRevokedExit(string $mac): bool
    {
        $hook = json_decode($this->ReadAttributeString('HookGeo'), true);
        if (empty($hook[$mac][3])) {
            return false;
        }
        unset($hook[$mac][3]);
        $this->WriteAttributeString('HookGeo', json_encode($hook));
        return true;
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
                // Ab v2.0.10 nur beim ersten Mal bzw. bei einer Änderung, nicht bei jedem Übernehmen
                if ($this->ReadAttributeString('HookRegistered') !== $wanted) {
                    $this->AddLog('Geofence-Adresse /hook/alarmanlage-geo gehört schon Instanz #' . $owner . ' (andere Wohnung). Diese Anwesenheit nutzt ' . $wanted, 'info');
                }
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
     * Aufruf der Geofence-App. Ab v1.9.21 hat jede Person einen eigenen Schlüssel (key=… in der Adresse), der nur
     * für diese Person gilt. Die gemeinsame Anmeldung mit Benutzer und Passwort geht für vorhandene Handys
     * weiter, solange sie im Formular erlaubt ist. Ins Protokoll kommen nur Person, Zone und Richtung, ab v2.0.2 dazu der
     * gerundete Standort (abschaltbar).
     */
    protected function ProcessHookData()
    {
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

        [$person, $personal] = $this->AuthorizeHook($data);
        if ($person === null) {
            return; // Antwort und Protokoll sind schon geschrieben
        }
        if (!$personal) {
            $this->NoteSharedLogin($person);
        } else {
            $this->ForgetSharedLogin($person);
        }
        if (!$this->HookIsCurrent($person, $data)) {
            return;
        }

        // Ab v1.9.11: Anreise-Zone ("Person nähert sich"), unabhängig von "Nur diese Zone"
        if ($this->IsApproachCall($data)) {
            $this->HandleApproachCall($person, $data);
            return;
        }

        // Zone (optional prüfen)
        $zone = $this->HookZone($data);
        $wantedZone = trim($this->ReadPropertyString('GeoZone'));
        if ($wantedZone !== '' && $zone !== '' && strcasecmp($wantedZone, $zone) !== 0) {
            echo 'Andere Zone, ignoriert.';
            $this->AddLog('Geofence-Aufruf ' . $person['name'] . ': Zone „' . $this->ShortZone($zone) . '“ ist nicht „' . $wantedZone . '“, ignoriert' . $this->LocationText($data), 'hook');
            return;
        }

        // Richtung
        $inside = $this->HookDirection($data);
        if ($inside === null) {
            http_response_code(200);
            echo 'Betreten/Verlassen nicht erkannt: event=enter bzw. event=exit an die Adresse anhängen.';
            $this->AddLog('Geofence-Aufruf ' . $person['name'] . ': Betreten/Verlassen nicht erkannt' . $this->LocationText($data), 'fault');
            return;
        }

        $first = $this->WithLock('Anwesenheit', function () use ($person, $inside, $personal) {
            $hook = json_decode($this->ReadAttributeString('HookGeo'), true);
            $hook = is_array($hook) ? $hook : [];
            $first = !isset($hook[$person['mac']]);
            $hook[$person['mac']] = [$inside, time(), $personal];
            $this->WriteAttributeString('HookGeo', json_encode($hook));
            return $first;
        });
        // Erst nach dem Speichern: der gerade eingegangene Aufruf ist neuer als eine eingetragene Variable (ab v2.0.5)
        $unused = $this->GeofenceUnused($person);
        $this->AddLog('Geofence-Aufruf ' . $person['name'] . ': Zone ' . ($zone !== '' ? '„' . $this->ShortZone($zone) . '“ ' : '') . ($inside ? 'betreten' : 'verlassen') . $this->LocationText($data) . ($unused !== '' ? '. Wird nicht ausgewertet: ' . $unused : ''), 'hook');
        echo 'OK: ' . $person['name'] . ' ' . ($inside ? 'im Umfeld' : 'nicht im Umfeld');
        if ($first) {
            $this->MaintainVariable('U' . $person['mac'], $person['name'] . ' im Umfeld', VARIABLETYPE_BOOLEAN, '~Presence', 250, true);
            $this->MaintainArchive();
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

    private function HandleApproachCall(array $person, array $data): void
    {
        $name = $person['name'];
        $zone = trim($this->ReadPropertyString('ApproachZone'));
        $inside = $this->HookDirection($data);
        if ($inside === null) {
            http_response_code(200);
            echo 'Betreten/Verlassen nicht erkannt: event=enter bzw. event=exit an die Adresse anhängen.';
            $this->AddLog('Geofence-Aufruf ' . $name . ' (Anreise-Zone „' . $zone . '“): Betreten/Verlassen nicht erkannt' . $this->LocationText($data), 'fault');
            return;
        }
        $this->AddLog('Geofence-Aufruf ' . $name . ': Anreise-Zone „' . $zone . '“ ' . ($inside ? 'betreten' : 'verlassen') . $this->LocationText($data), 'hook');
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

    /** Zonenname aus dem Aufruf. */
    private function HookZone(array $data): string
    {
        $zone = $data['name'] ?? ($data['zone'] ?? '');
        return is_scalar($zone) ? trim((string) $zone) : '';
    }

    private function ShortZone(string $zone): string
    {
        return mb_strlen($zone) > 40 ? mb_substr($zone, 0, 40) . '…' : $zone;
    }

    /**
     * Ab v2.0.2: gemeldeter Standort als Zusatz für den Protokolleintrag, '' wenn keiner mitkam oder abgeschaltet.
     * Auf 4 Nachkommastellen gerundet (etwa 10 m). Nur für zugeordnete Personen und nur für das eigene Protokoll,
     * nie an ToAlarm() geben: von dort geht es zur Alarmzentrale.
     */
    private function LocationText(array $data): string
    {
        if (!$this->ReadPropertyBoolean('GeoLogLocation')) {
            return '';
        }
        $data = array_change_key_case($data, CASE_LOWER);
        // Erst die Namen, die sicher das Handy meinen (EgiGeoZone: real…, Geofency: current…)
        $pairs = [
            ['reallatitude', 'reallongitude'], ['currentlatitude', 'currentlongitude'], ['latitude', 'longitude'],
            ['lat', 'lon'], ['lat', 'lng'], ['lat', 'long'], ['breitengrad', 'laengengrad'], ['breitengrad', 'längengrad']
        ];
        foreach ($pairs as [$latKey, $lonKey]) {
            $lat = $this->HookNumber($data, $latKey);
            $lon = $this->HookNumber($data, $lonKey);
            // 0/0 schicken Apps, wenn sie keinen Standort haben
            if ($lat === null || $lon === null || abs($lat) > 90 || abs($lon) > 180 || ($lat == 0 && $lon == 0)) {
                continue;
            }
            $place = number_format($lat, 4, '.', '') . ', ' . number_format($lon, 4, '.', '');
            // Die feste Meldung von EgiGeoZone (Feld "Fhem Geofancy") und Geofency nennt hier die Mitte der Zone
            if ($latKey === 'latitude' && isset($data['id'], $data['device'], $data['entry'])) {
                return ', Mitte der Zone laut App ' . $place . ' (Standort des Handys nicht mitgeschickt)';
            }
            foreach (['accuracy', 'location_accuracy', 'horizontalaccuracy', 'acc', 'genauigkeit'] as $key) {
                $accuracy = $this->HookNumber($data, $key);
                if ($accuracy !== null && $accuracy > 0 && $accuracy < 1000000) {
                    return ', Standort ' . $place . ' (auf ' . max(1, (int) round($accuracy)) . ' m genau)';
                }
            }
            return ', Standort ' . $place . ' (Genauigkeit nicht gemeldet)';
        }
        return '';
    }

    /** Zahl aus dem Aufruf (Punkt oder Komma), null bei leer, nicht ersetztem Platzhalter oder Text. */
    private function HookNumber(array $data, string $key): ?float
    {
        $value = $data[$key] ?? null;
        $value = is_scalar($value) && !is_bool($value) ? str_replace(',', '.', trim((string) $value)) : '';
        return is_numeric($value) && is_finite((float) $value) ? (float) $value : null;
    }

    // ---------------------------------------------------------------- Zugang zum WebHook (v1.9.21)

    /**
     * Wer ruft auf? Ergebnis: [Person oder null, mit eigenem Schlüssel]. Bei null ist die Antwort schon geschrieben.
     * Ein gültiger Schlüssel gilt immer, auch wenn der Absender wegen Fehlversuchen gesperrt ist.
     */
    private function AuthorizeHook(array $data): array
    {
        $wantedName = is_scalar($data['person'] ?? null) ? trim((string) $data['person']) : '';
        $key = is_scalar($data['key'] ?? null) ? trim((string) $data['key']) : '';
        if ($key !== '') {
            $person = $this->PersonByKey($key);
            if ($person !== null) {
                if ($wantedName !== '' && strcasecmp($wantedName, $person['name']) !== 0) {
                    http_response_code(403);
                    echo 'Dieser Schlüssel gilt nicht für die angegebene Person.';
                    $this->LogRejected('Geofence-Aufruf abgelehnt: Schlüssel von ' . $person['name'] . ' mit anderem Namen benutzt', 10);
                    return [null, false];
                }
                return [$person, true];
            }
        }

        $sender = $this->HookSender();
        if ($this->SenderLocked($sender)) {
            http_response_code(429);
            echo 'Zu viele Fehlversuche, bitte später erneut.';
            return [null, false];
        }
        $hasLogin = isset($_SERVER['PHP_AUTH_USER']) && (string) $_SERVER['PHP_AUTH_USER'] !== '';
        if ($key === '' && !$hasLogin) {
            if ($this->SharedLoginError() === '') {
                header('WWW-Authenticate: Basic Realm="Alarmanlage Geofence"');
            }
            http_response_code(401);
            echo 'Schlüssel fehlt: die vollständige Adresse aus der Instanz Anwesenheit verwenden.';
            // Zählt nicht als Fehlversuch: Apps und Browser fragen oft erst ohne Anmeldung an.
            $this->LogRejected('Geofence-Aufruf abgelehnt: ohne Schlüssel und ohne Anmeldung', 1);
            return [null, false];
        }
        if ($key === '') {
            $error = $this->SharedLoginError();
            if ($error !== '') {
                http_response_code(403);
                echo $error;
                $this->LogRejected('Geofence-Aufruf abgelehnt: ' . $error, 2);
                return [null, false];
            }
            // Zeitkonstanter Vergleich, damit sich das Passwort nicht über die Antwortzeit erraten lässt.
            $userOk = hash_equals($this->ReadPropertyString('GeoUser'), (string) $_SERVER['PHP_AUTH_USER']);
            $passOk = hash_equals($this->ReadPropertyString('GeoPassword'), (string) ($_SERVER['PHP_AUTH_PW'] ?? ''));
            if ($userOk && $passOk) {
                $this->ClearFails($sender);
                return [$this->PersonFromData($data, $wantedName), false];
            }
            header('WWW-Authenticate: Basic Realm="Alarmanlage Geofence"');
        }
        http_response_code(401);
        echo $key !== '' ? 'Schlüssel unbekannt' : 'Anmeldung erforderlich';
        $this->CountFail($sender, $key !== '' ? 'Schlüssel unbekannt' : 'Benutzer oder Passwort falsch');
        return [null, false];
    }

    /** Gemeinsame Anmeldung: Person über person=Name oder die Geräte-ID der Personenliste. */
    private function PersonFromData(array $data, string $wantedName): ?array
    {
        $device = $data['device'] ?? ($data['geraet'] ?? '');
        $device = is_scalar($device) ? trim((string) $device) : '';
        foreach ($this->GetPersonList() as $p) {
            if ($wantedName !== '' ? strcasecmp($wantedName, $p['name']) === 0 : ($device !== '' && $p['geoDevice'] !== '' && strcasecmp($device, $p['geoDevice']) === 0)) {
                return $p;
            }
        }
        http_response_code(200);
        echo 'Nicht zugeordnet: die Adresse mit dem Schlüssel der Person verwenden.';
        if ($wantedName === '') {
            $this->SendDebug('Geofence', 'Geräte-ID ohne Zuordnung: ' . $device, 0);
        }
        $this->LogRejected('Geofence-Aufruf ohne Zuordnung (' . ($wantedName !== '' ? 'Name nicht in der Personenliste' : 'Gerät keiner Person zugeordnet, Geräte-ID steht im Debug') . ')', 5);
        return null;
    }

    /** Schlüssel je Person: MAC => [Name, Schlüssel]. */
    private function GeoKeys(): array
    {
        $keys = json_decode($this->ReadAttributeString('GeoKeys'), true);
        return is_array($keys) ? $keys : [];
    }

    /** Beim Übernehmen: neue Personen bekommen einen Schlüssel, vorhandene behalten ihren (auch mit neuer MAC). */
    private function MaintainGeoKeys(): void
    {
        $old = $this->GeoKeys();
        $byName = [];
        foreach ($old as [$name, $key]) {
            $byName[mb_strtolower($name)] = $key;
        }
        $new = [];
        $used = [];
        foreach ($this->GetPersonList() as $p) {
            $key = $old[$p['mac']][1] ?? ($byName[mb_strtolower($p['name'])] ?? '');
            if ($key === '' || in_array($key, $used, true)) {
                $key = $this->NewGeoKey();
            }
            $used[] = $key;
            $new[$p['mac']] = [$p['name'], $key];
        }
        if ($new !== $old) {
            $this->WriteAttributeString('GeoKeys', json_encode((object) $new));
        }
    }

    private function NewGeoKey(): string
    {
        return bin2hex(random_bytes(24));
    }

    private function PersonByKey(string $key): ?array
    {
        $keys = $this->GeoKeys();
        $found = null;
        foreach ($this->GetPersonList() as $p) {
            $own = (string) ($keys[$p['mac']][1] ?? '');
            if ($own !== '' && hash_equals($own, $key)) {
                $found = $p;
            }
        }
        return $found;
    }

    /** Neuen Schlüssel für eine Person erzeugen (Name aus der Personenliste), der alte gilt sofort nicht mehr. */
    public function RenewGeoKey(string $Person): string
    {
        foreach ($this->GetPersonList() as $p) {
            if (strcasecmp(trim($Person), $p['name']) !== 0) {
                continue;
            }
            $keys = $this->GeoKeys();
            $keys[$p['mac']] = [$p['name'], $this->NewGeoKey()];
            $this->WriteAttributeString('GeoKeys', json_encode((object) $keys));
            $this->AddLog('Neuer Geofence-Schlüssel für ' . $p['name'] . ', der alte gilt nicht mehr', 'info');
            $this->ReloadForm();
            return 'Neuer Schlüssel für ' . $p['name'] . '. Bitte die neuen Adressen in der App auf dem Handy eintragen.';
        }
        return 'Person nicht gefunden. Bitte erst „Änderungen übernehmen“ drücken.';
    }

    /** Darf die gemeinsame Anmeldung benutzt werden? Leer = ja, sonst der Grund. */
    private function SharedLoginError(): string
    {
        $pass = $this->ReadPropertyString('GeoPassword');
        if (!$this->ReadPropertyBoolean('GeoSharedLogin') || $this->ReadPropertyString('GeoUser') === '' || $pass === '') {
            return 'Die gemeinsame Anmeldung ist nicht eingerichtet. Bitte die Adresse mit dem Schlüssel der Person verwenden.';
        }
        if (mb_strlen($pass) < self::MIN_PASSWORD && $this->ReadAttributeInteger('GeoShortUntil') <= time()) {
            return 'Das gemeinsame Passwort ist kürzer als ' . self::MIN_PASSWORD . ' Zeichen und gilt nicht mehr. Bitte die Adresse mit dem Schlüssel der Person verwenden.';
        }
        return '';
    }

    /**
     * Einmal beim Update auf v1.9.21: Ein vorhandenes kurzes Passwort gilt noch 30 Tage, damit die Handys nicht
     * sofort ausfallen. Neue Instanzen und später geänderte Passwörter brauchen mindestens 12 Zeichen.
     */
    private function PrepareSharedLogin(bool $existing): void
    {
        $pass = $this->ReadPropertyString('GeoPassword');
        $short = $pass !== '' && mb_strlen($pass) < self::MIN_PASSWORD;
        $until = $this->ReadAttributeInteger('GeoShortUntil');
        if ($until < 0) {
            $until = $existing && $short ? time() + 30 * 86400 : 0;
            $this->WriteAttributeInteger('GeoShortUntil', $until);
            $this->WriteAttributeString('GeoShortHash', $until > 0 ? password_hash($pass, PASSWORD_DEFAULT) : '');
            if ($until > 0) {
                $this->AddLog('Das gemeinsame Geofence-Passwort ist zu kurz und gilt nur noch bis ' . date('d.m.Y', $until) . '. Bitte jedem Handy seine Adresse mit eigenem Schlüssel geben', 'fault');
            }
        } elseif ($until > 0 && !password_verify($pass, $this->ReadAttributeString('GeoShortHash'))) {
            $this->WriteAttributeInteger('GeoShortUntil', 0);
            $this->WriteAttributeString('GeoShortHash', '');
        }
    }

    /** Merken, welche Handys noch die gemeinsame Anmeldung benutzen; höchstens einmal am Tag im Protokoll. */
    private function NoteSharedLogin(array $person): void
    {
        $seen = json_decode($this->ReadAttributeString('GeoSharedSeen'), true) ?: [];
        $last = (int) ($seen[$person['mac']] ?? 0);
        if (time() - $last < 86400) {
            return;
        }
        $seen[$person['mac']] = time();
        $this->WriteAttributeString('GeoSharedSeen', json_encode((object) $seen));
        $this->AddLog($person['name'] . ': Handy benutzt noch die gemeinsame Geofence-Anmeldung. Bitte die eigene Adresse aus der Instanz Anwesenheit in der App eintragen', 'info');
    }

    private function ForgetSharedLogin(array $person): void
    {
        $seen = json_decode($this->ReadAttributeString('GeoSharedSeen'), true) ?: [];
        if (isset($seen[$person['mac']])) {
            unset($seen[$person['mac']]);
            $this->WriteAttributeString('GeoSharedSeen', json_encode((object) $seen));
        }
    }

    /**
     * Absender des Aufrufs. Über Symcon Connect kommt jeder Aufruf vom eigenen Rechner, der echte Absender ist dann
     * der letzte Eintrag in X-Forwarded-For. Von anderen Adressen wird die Kopfzeile nicht beachtet, weil sie jeder
     * frei setzen kann. IPv6 wird auf das Netz (/64) gekürzt.
     */
    private function HookSender(): string
    {
        $remote = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        $forwarded = trim((string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
        if ($forwarded !== '' && preg_match('/^(::ffff:)?127\.|^::1$/i', $remote)) {
            $parts = explode(',', $forwarded);
            $last = trim((string) end($parts));
            if (preg_match('/^\[(.+)\](:\d+)?$/', $last, $m) || preg_match('/^(\d+\.\d+\.\d+\.\d+):\d+$/', $last, $m)) {
                $last = $m[1];
            }
            if (filter_var($last, FILTER_VALIDATE_IP) !== false) {
                $remote = $last;
            }
        }
        $bin = @inet_pton($remote);
        if ($bin === false) {
            return 'unbekannt';
        }
        if (strlen($bin) === 16) {
            if (strncmp($bin, str_repeat("\0", 10) . "\xff\xff", 12) === 0) {
                return (string) inet_ntop(substr($bin, 12));
            }
            return inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8)) . '/64';
        }
        return (string) inet_ntop($bin);
    }

    /** Fehlversuche je Absender: Adresse => [Anzahl, erster Versuch, gesperrt bis]. Abgelaufenes fällt weg. */
    private function HookFails(): array
    {
        $now = time();
        $fails = json_decode($this->ReadAttributeString('HookFails'), true);
        $result = [];
        foreach (is_array($fails) ? $fails : [] as $sender => $f) {
            if (is_array($f) && count($f) === 3 && ((int) $f[2] > $now || ((int) $f[2] === 0 && (int) $f[1] >= $now - 600))) {
                $result[(string) $sender] = $f;
            }
        }
        return $result;
    }

    private function SenderLocked(string $sender): bool
    {
        return (int) ($this->HookFails()[$sender][2] ?? 0) > time();
    }

    private function ClearFails(string $sender): void
    {
        $this->WithLock('GeofenceZugang', function () use ($sender) {
            $fails = $this->HookFails();
            unset($fails[$sender]);
            $this->WriteAttributeString('HookFails', json_encode((object) $fails));
        }, 5000);
    }

    /** Nach 5 Fehlversuchen in 10 Minuten ist dieser Absender 15 Minuten gesperrt, alle anderen nicht. */
    private function CountFail(string $sender, string $what): void
    {
        $f = $this->WithLock('GeofenceZugang', function () use ($sender) {
            $now = time();
            $fails = $this->HookFails();
            $f = $fails[$sender] ?? [0, $now, 0];
            $f[0]++;
            if ($f[0] >= 5) {
                $f[2] = $now + 900;
            }
            unset($fails[$sender]);
            // Begrenzter Speicher: zuerst fällt der älteste nicht gesperrte Absender weg.
            while (count($fails) >= self::MAX_SENDERS) {
                $open = array_filter($fails, fn ($x) => (int) $x[2] === 0);
                unset($fails[array_key_first(count($open) > 0 ? $open : $fails)]);
            }
            $fails[$sender] = $f;
            $this->WriteAttributeString('HookFails', json_encode((object) $fails));
            return $f;
        }, 5000);
        $this->SendDebug('Geofence', 'Fehlversuch von ' . $sender . ': ' . $what, 0);
        if ($f[2] > 0) {
            $this->LogRejected('Geofence-WebHook: ein Absender ist nach ' . $f[0] . ' Fehlversuchen in 10 min für 15 min gesperrt (zuletzt ' . $what . ')', 10);
        } elseif ($f[0] <= 2) {
            // Nur die ersten Fehlversuche einzeln, damit Fehlaufrufe das Protokoll nicht fluten.
            $this->LogRejected('Geofence-Aufruf abgelehnt: ' . $what, 10);
        }
    }

    /** Abgelehnte Aufrufe protokollieren, je Text höchstens $perHour Mal pro Stunde. */
    private function LogRejected(string $text, int $perHour): void
    {
        $hour = intdiv(time(), 3600);
        $noise = json_decode($this->ReadAttributeString('HookNoise'), true);
        if (!is_array($noise) || ($noise['hour'] ?? 0) !== $hour) {
            $noise = ['hour' => $hour, 'n' => []];
        }
        $id = substr(md5($text), 0, 8);
        $n = (int) ($noise['n'][$id] ?? 0);
        if ($n >= $perHour) {
            return;
        }
        $noise['n'][$id] = $n + 1;
        $this->WriteAttributeString('HookNoise', json_encode($noise));
        $this->AddLog($text, 'fault');
    }

    /**
     * Schickt die App einen Zeitstempel mit, werden Meldungen verworfen, die älter als 10 Minuten sind oder schon
     * verarbeitet bzw. von einer neueren Meldung überholt wurden. Ohne lesbaren Zeitstempel geht das nicht.
     */
    private function HookIsCurrent(array $person, array $data): bool
    {
        $ts = $this->HookTimestamp($data);
        if ($ts === null) {
            return true;
        }
        if (abs(time() - $ts) > self::MAX_REPORT_AGE) {
            http_response_code(200);
            echo 'Meldung ist zu alt oder die Uhr des Handys geht falsch, ignoriert.';
            $this->AddLog('Geofence-Aufruf ' . $person['name'] . ': Meldung von ' . date('d.m. H:i', $ts) . ' ist zu alt (oder Uhr am Handy falsch), ignoriert' . $this->LocationText($data), 'fault');
            return false;
        }
        $direction = $this->HookDirection($data);
        if ($direction === null) {
            return true;
        }
        $zone = $person['mac'] . '|' . ($this->IsApproachCall($data) ? 'anreise' : mb_strtolower($this->ShortZone($this->HookZone($data))));
        $repeated = $this->WithLock('GeofenceZugang', function () use ($zone, $ts, $direction) {
            $last = json_decode($this->ReadAttributeString('HookLast'), true) ?: [];
            foreach ($last as $k => $row) {
                if ($row[0] < time() - 2 * self::MAX_REPORT_AGE) {
                    unset($last[$k]); // so alte Meldungen fallen schon über das Alter heraus
                }
            }
            $old = $last[$zone] ?? null;
            if ($old !== null && ($ts < $old[0] || ($ts === $old[0] && $old[1] === $direction))) {
                return true;
            }
            $last[$zone] = [$ts, $direction];
            $this->WriteAttributeString('HookLast', json_encode((object) $last));
            return false;
        }, 5000);
        if ($repeated) {
            http_response_code(200);
            echo 'Meldung schon verarbeitet oder überholt, ignoriert.';
            $this->AddLog('Geofence-Aufruf ' . $person['name'] . ': Meldung schon verarbeitet oder überholt, ignoriert' . $this->LocationText($data), 'hook');
            return false;
        }
        return true;
    }

    /** Zeitstempel der App (Sekunden, Millisekunden, ISO- oder deutsches Datum mit Uhrzeit), sonst null. */
    private function HookTimestamp(array $data): ?int
    {
        foreach (['timestamp', 'tst', 'datetime', 'date', 'time'] as $field) {
            $value = is_scalar($data[$field] ?? null) ? trim((string) $data[$field]) : '';
            if (preg_match('/^\d{10}$/', $value)) {
                return (int) $value;
            }
            if (preg_match('/^\d{13}$/', $value)) {
                return intdiv((int) $value, 1000);
            }
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2})(?:[.,]\d+)?)?\s*(Z|[+-]?\d{2}:?\d{2})?$/i', $value, $m)) {
                [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
            } elseif (preg_match('/^(\d{2})\.(\d{2})\.(\d{4}),? (\d{2}):(\d{2})(?::(\d{2}))?$/', $value, $m)) {
                [$y, $mo, $d] = [(int) $m[3], (int) $m[2], (int) $m[1]];
            } else {
                continue;
            }
            $h = (int) $m[4];
            $min = (int) $m[5];
            $s = (int) ($m[6] ?? 0);
            $utc = gmmktime($h, $min, $s, $mo, $d, $y);
            // Ein "+" in der Adresse kommt als Leerzeichen an.
            $zone = str_replace(':', '', strtoupper((string) ($m[7] ?? '')));
            if (!in_array($zone, ['', 'Z', '0000', '+0000', '-0000'], true)) {
                $minutes = (int) substr($zone, -4, 2) * 60 + (int) substr($zone, -2);
                return $utc - ($zone[0] === '-' ? -1 : 1) * $minutes * 60;
            }
            // Ohne Zeitzone (oder pauschal 0): Apps meinen mal Ortszeit, mal UTC. Es gilt, was näher an jetzt liegt.
            $local = mktime($h, $min, $s, $mo, $d, $y);
            return abs(time() - $local) <= abs(time() - $utc) ? $local : $utc;
        }
        return null;
    }

    public function GetConfigurationForm()
    {
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        $text = 'Jede Person hat ihre eigene Adresse mit eigenem Schlüssel. Sie steht unten im Bereich „Geofence-Adressen je Person“ zum Kopieren in die App. Der Schlüssel gilt nur für diese Person und gehört nur auf ihr Handy.';
        $shared = $this->SharedLoginHint();
        if ($shared !== '') {
            $text .= "\n\n" . $shared;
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
        $texts = ['%HOOKURL%' => $text, '%UNIFIFILTER%' => $this->UniFiFilterText(), '%CERT%' => trim($this->ReadPropertyString('UniFiHost')) !== '' ? $this->CertText([$this->UniFiBase()]) : 'Nach dem Eintragen der Adresse „Fingerabdruck speichern“ drücken, damit das Zertifikat des Controllers geprüft wird.'];
        array_walk_recursive($form, function (&$value) use ($texts) {
            if (is_string($value) && isset($texts[$value])) {
                $value = $texts[$value];
            }
        });
        array_unshift($form['actions'], $this->GeoAddressPanel());
        return json_encode($form);
    }

    /** Bereich mit den fertigen Adressen je Person (Textfelder zum Kopieren) und dem Knopf für einen neuen Schlüssel. */
    private function GeoAddressPanel(): array
    {
        $url = $this->HookUrl();
        $base = $url !== '' ? $url : 'https://DEINE-CONNECT-ADRESSE' . $this->ActiveHookPath();
        $approachZone = trim($this->ReadPropertyString('ApproachZone'));
        $keys = $this->GeoKeys();
        $items = [['type' => 'Label', 'caption' => 'In der App eintragen (z. B. EgiGeoZone, Methode POST, Benutzer und Passwort leer). Wer eine Adresse kennt, kann für diese Person Meldungen schicken: nicht weitergeben. Handy verloren? Unten einen neuen Schlüssel erzeugen.']];
        $names = [];
        foreach ($this->GetPersonList() as $i => $p) {
            $key = (string) ($keys[$p['mac']][1] ?? '');
            if ($key === '') {
                continue;
            }
            $names[] = ['caption' => $p['name'], 'value' => $p['name']];
            $rows = ['Zone „Zuhause“ betreten' => '&event=enter', 'Zone „Zuhause“ verlassen' => '&event=exit'];
            if ($approachZone !== '' && $p['counts']) {
                $rows['Anreise-Zone „' . $approachZone . '“ betreten'] = '&zone=' . rawurlencode($approachZone) . '&event=enter';
                $rows['Anreise-Zone „' . $approachZone . '“ verlassen'] = '&zone=' . rawurlencode($approachZone) . '&event=exit';
            }
            // EgiGeoZone ersetzt die Platzhalter beim Aufruf. Ohne sie schickt die App keinen Standort mit (v2.0.2).
            $location = $this->ReadPropertyBoolean('GeoLogLocation') ? self::LOCATION_PARAMS : '';
            $n = 0;
            foreach ($rows as $what => $params) {
                $items[] = ['type' => 'ValidationTextBox', 'name' => 'GeoUrl' . $i . '_' . $n++, 'caption' => $p['name'] . ': ' . $what, 'width' => '900px', 'value' => $base . '?key=' . $key . $params . $location];
            }
        }
        if (count($names) === 0) {
            $items[] = ['type' => 'Label', 'caption' => 'Noch keine Personen. Bitte in der Liste eintragen und „Änderungen übernehmen“ drücken.'];
        } else {
            $items[] = ['type' => 'RowLayout', 'items' => [
                ['type' => 'Select', 'name' => 'KeyPerson', 'caption' => 'Person', 'options' => $names, 'value' => $names[0]['value']],
                ['type' => 'Button', 'caption' => 'Neuen Schlüssel erzeugen (alter gilt dann nicht mehr)', 'onClick' => 'echo APRES_RenewGeoKey($id, $KeyPerson);']
            ]];
        }
        return ['type' => 'ExpansionPanel', 'caption' => 'Geofence-Adressen je Person', 'items' => $items];
    }

    /** Hinweise zur alten gemeinsamen Anmeldung (Übergang) für das Formular. */
    private function SharedLoginHint(): string
    {
        $pass = $this->ReadPropertyString('GeoPassword');
        if ($this->ReadPropertyString('GeoUser') === '' || $pass === '' || !$this->ReadPropertyBoolean('GeoSharedLogin')) {
            return '';
        }
        $until = $this->ReadAttributeInteger('GeoShortUntil');
        if (mb_strlen($pass) >= self::MIN_PASSWORD) {
            $text = 'ACHTUNG: Die gemeinsame Anmeldung ist noch erlaubt. Wer sie kennt, kann für jede Person melden. Stell jedes Handy auf seine eigene Adresse um und schalte dann den Haken „Gemeinsame Anmeldung noch erlauben“ aus.';
        } elseif ($until > time()) {
            $text = 'ACHTUNG: Das gemeinsame Passwort hat weniger als ' . self::MIN_PASSWORD . ' Zeichen und gilt nur noch bis ' . date('d.m.Y', $until) . '. Stell bis dahin jedes Handy auf seine eigene Adresse um.';
        } else {
            return 'ACHTUNG: Das gemeinsame Passwort hat weniger als ' . self::MIN_PASSWORD . ' Zeichen und wird nicht angenommen. Bitte die eigenen Adressen je Person verwenden oder ein längeres Passwort eintragen.';
        }
        $names = [];
        $seen = json_decode($this->ReadAttributeString('GeoSharedSeen'), true) ?: [];
        foreach ($this->GetPersonList() as $p) {
            if (isset($seen[$p['mac']])) {
                $names[] = $p['name'];
            }
        }
        return $text . (count($names) > 0 ? ' Noch nicht umgestellt: ' . implode(', ', $names) . '.' : '') . ' Meldungen mit der gemeinsamen Anmeldung zählen nicht für „Bei Ankunft automatisch entschärfen“.';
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

    /** Eingetragene WLAN-Namen aus "Nur diese WLANs". */
    private function SsidFilter(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $this->ReadPropertyString('UniFiSSIDs'))), fn ($s) => $s !== ''));
    }

    /** Die offizielle API (API-Schlüssel) nennt kein WLAN je Gerät, der Filter geht nur mit lokalem Benutzer. */
    private function SsidFilterUnusable(): bool
    {
        return $this->IsUniFi() && $this->ReadPropertyInteger('UniFiAuth') === 0 && count($this->SsidFilter()) > 0;
    }

    /** Hinweis im Formular: welche Geräte nicht zählen und was die gewählte Schnittstelle dafür liefert. */
    private function UniFiFilterText(): string
    {
        if ($this->SsidFilterUnusable()) {
            return 'ACHTUNG: ' . self::SSID_ERROR . ' Bis dahin wird die Anwesenheit nicht ausgewertet.';
        }
        $text = 'Geräte im Gäste-WLAN zählen nie (ab v1.9.21). „Nur diese WLANs“ geht nur mit der Anmeldung „Lokaler Benutzer“, weil UniFi mit API-Schlüssel nicht angibt, in welchem WLAN ein Gerät ist. Die FRITZ!Box als Reserve kennt weder Gäste noch WLAN-Namen.';
        $filter = json_decode($this->ReadAttributeString('UniFiFilter'), true);
        if (is_array($filter) && ($filter['guestInfo'] ?? true) === false) {
            $text = 'ACHTUNG: ' . self::NO_GUEST_INFO . "\n\n" . $text;
        }
        return $text;
    }

    /**
     * Warum zählt dieses Gerät nicht? Leer = es zählt. Felder: offizielle API access.type = GUEST,
     * stat/sta is_guest bzw. _is_guest_by_uap und essid (WLAN-Name).
     */
    private function ClientExcluded(array $client, array $ssids): string
    {
        if (strtoupper((string) ($client['access']['type'] ?? '')) === 'GUEST' || !empty($client['is_guest']) || !empty($client['_is_guest_by_uap'])) {
            return 'Gäste-WLAN';
        }
        if (count($ssids) > 0) {
            $ssid = (string) ($client['essid'] ?? '');
            if (!in_array($ssid, $ssids, true)) {
                return $ssid !== '' ? 'anderes WLAN „' . $ssid . '“' : 'kein WLAN-Name (z. B. Kabel)';
            }
        }
        return '';
    }

    /** Geräteliste einer Antwort auswerten: MACs, die zählen, und die ausgeschlossenen mit Grund. */
    private function CollectClients(array $clients, string $macField, array &$macs, array &$filter): void
    {
        $ssids = $this->SsidFilter();
        foreach ($clients as $client) {
            $mac = is_array($client) ? $this->NormalizeMac((string) ($client[$macField] ?? '')) : '';
            if ($mac === '') {
                continue;
            }
            $wired = !empty($client['is_wired']) || !in_array(strtoupper((string) ($client['type'] ?? 'WIRELESS')), ['WIRELESS', ''], true);
            if (!$wired && !isset($client['access']['type']) && !array_key_exists('is_guest', $client) && !array_key_exists('_is_guest_by_uap', $client)) {
                $filter['guestInfo'] = false;
            }
            $why = $this->ClientExcluded($client, $ssids);
            if ($why === '') {
                $macs[] = $mac;
            } else {
                $filter['excluded'][$mac] = $why;
            }
        }
    }

    private function SetPollTimer(): void
    {
        $this->SetTimerInterval('Poll', $this->IsUniFi() && $this->UniFiConfigured() && !$this->SsidFilterUnusable() ? max(5, $this->Cfg('UniFiInterval')) * 1000 : 0);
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
        [$ok, $macs, $error, , $filter] = $this->FetchUniFi();
        if ($ok) {
            $this->StoreUniFi($macs, $filter);
            return true;
        }
        $this->WriteAttributeString('UniFiError', $error);
        $this->SendDebug('UniFi', 'Fehler: ' . $error, 0);
        return false;
    }

    private function StoreUniFi(array $macs, array $filter): void
    {
        $old = json_decode($this->ReadAttributeString('UniFiFilter'), true) ?: [];
        // Nur Handys der Personenliste merken, keine fremden Geräte
        $mine = [];
        foreach ($this->GetPersonList() as $p) {
            $why = $filter['excluded'][$p['mac']] ?? '';
            if ($why === '' || $p['geoOnly']) {
                continue;
            }
            $mine[$p['mac']] = $why;
            if (($old['excluded'][$p['mac']] ?? '') !== $why) {
                $this->AddLog($p['name'] . ': Handy ist verbunden, zählt aber nicht (' . $why . ')', 'fault');
            }
        }
        if (!$filter['guestInfo'] && ($old['guestInfo'] ?? true)) {
            $this->AddLog(self::NO_GUEST_INFO, 'fault');
        }
        $this->WriteAttributeString('UniFiFilter', json_encode(['guestInfo' => $filter['guestInfo'], 'excluded' => (object) $mine]));
        $this->WriteAttributeString('UniFiOnline', json_encode(array_values($macs)));
        $this->WriteAttributeInteger('UniFiLastOK', time());
        $this->WriteAttributeString('UniFiError', '');
    }

    /**
     * Verbundene Geräte abfragen. Ergebnis: [ok, MAC-Liste (ohne Trenner, groß), Fehlertext, Anzahl verbunden,
     * ['guestInfo' => Gast-Angabe vorhanden, 'excluded' => [MAC => Grund]]]. Gäste und andere WLANs sind nicht in der MAC-Liste.
     */
    private function FetchUniFi(): array
    {
        $filter = ['guestInfo' => true, 'excluded' => []];
        try {
            if ($this->SsidFilterUnusable()) {
                throw new Exception(self::SSID_ERROR);
            }
            if ($this->ReadPropertyInteger('UniFiAuth') === 0) {
                $macs = $this->FetchUniFiApiKey($filter);
            } else {
                $macs = $this->FetchUniFiLogin($filter);
            }
        } catch (Throwable $e) {
            return [false, [], $e->getMessage(), 0, $filter];
        }
        $total = count($macs) + count($filter['excluded']);
        $this->SendDebug('UniFi', $total . ' Geräte verbunden, ' . count($filter['excluded']) . ' nicht gezählt', 0);
        return [true, $macs, '', $total, $filter];
    }

    /** Offizielle Network-API (ab UniFi Network 10.1) mit API-Schlüssel. */
    private function FetchUniFiApiKey(array &$filter): array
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
            $this->CollectClients($json['data'], 'macAddress', $macs, $filter);
            $count = count($json['data']);
            $offset += $count;
            if ($count === 0 || $offset >= (int) ($json['totalCount'] ?? 0)) {
                break;
            }
        }
        return array_values(array_unique($macs));
    }

    /** Ersatz für ältere Versionen: Anmeldung mit lokalem UniFi-Benutzer, Liste stat/sta. */
    private function FetchUniFiLogin(array &$filter): array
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
            $this->CollectClients($json['data'], 'mac', $macs, $filter);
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

    /** HTTP-Aufruf. Ergebnis: [Code, Inhalt, Antwort-Kopfzeilen]. Das Zertifikat wird mit dem gespeicherten Fingerabdruck verglichen. */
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
        if (!curl_setopt_array($ch, $options + $this->CertOptions($url))) {
            curl_close($ch);
            throw new Exception('Verbindung nicht möglich, cURL kennt eine Einstellung nicht (Zertifikatsprüfung)');
        }
        $result = curl_exec($ch);
        $errno = curl_errno($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($this->CertMismatch($errno)) {
            throw new Exception($this->CertMismatchText());
        }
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

    /** Ab v2.0.6: Ist das die Variable „… im Umfeld“, die diese Instanz selbst schreibt? */
    private function IsOwnZoneVariable(int $vid): bool
    {
        return $vid > 0 && IPS_VariableExists($vid) && IPS_GetParent($vid) === $this->InstanceID
            && preg_match('/^U[0-9A-F]{12}$/', (string) IPS_GetObject($vid)['ObjectIdent']) === 1;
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
            // Ab v2.0.6: „… im Umfeld“ dieser Instanz ist eine Ausgabe. Als Geofence-Variable eingetragen, läse sich das
            // Modul selbst und der Stand bliebe für immer stehen.
            $geofence = (int) ($row['GeofenceID'] ?? 0);
            $geoSelf = $this->IsOwnZoneVariable($geofence);
            $result[] = [
                'name'       => trim((string) ($row['Name'] ?? '')) !== '' ? trim((string) $row['Name']) : $mac,
                'mac'        => $mac,
                'counts'     => !$doorOnly && (bool) ($row['CountsPresence'] ?? true),
                'mayOperate' => !$doorOnly && (bool) ($row['MayOperate'] ?? true),
                'doorOnly'   => $doorOnly,
                'geofence'   => $geoSelf ? 0 : $geofence,
                'geoSelf'    => $geoSelf,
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
            'LogDays'    => ['int', 'Einstellung: Protokoll Einträge löschen nach (0 = nie)', $this->SettingSlider(0, 365, 1, ' Tage')],
            'LogWlan'    => ['bool', 'Einstellung: Protokoll mit WLAN-Aussetzern', '~Switch'],
            'LogToAlarm' => ['bool', 'Einstellung: Kommen/Gehen ins Protokoll der Alarmzentrale', '~Switch']
        ];
    }

    private function OnSettingChanged(string $ident): void
    {
        if (strpos($ident, 'CfgLog') === 0) {
            $this->PurgeLog(true);
            $this->RenderLog();
            return;
        }
        if ($ident === 'CfgUniFiInterval') {
            $this->SetPollTimer();
        }
        $this->Evaluate([]);
    }
}
