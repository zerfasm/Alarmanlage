<?php

/**
 * Szenario-Tests der Alarmanlage gegen eine Symcon-Nachbildung.
 * Aufruf:  php tests/ScenarioTest.php
 */

namespace Sim;

date_default_timezone_set('Europe/Berlin');
error_reporting(E_ALL & ~E_USER_WARNING);

require __DIR__ . '/SymconStub.php';
loadModule(__DIR__ . '/../Anwesenheit/module.php');
loadModule(__DIR__ . '/../Anwesenheitssimulation/module.php');
loadModule(__DIR__ . '/../Alarmzentrale/module.php');

const S = ['Unscharf', 'Ausgangsverzögerung', 'Abwesend scharf', 'Nacht scharf', 'Urlaub scharf', 'Eingangsverzögerung', 'Alarm'];
const MAC = ['Mike' => 'A483E7129C01', 'Frau' => 'F099B6442A7D', 'Sohn' => '5CE91E7A30B2', 'Mutter' => '8A4FC219D605', 'Vater' => 'D2610B9E47A8'];

$failures = 0;
$passed = 0;

function check(bool $cond, string $what): void
{
    global $failures, $passed;
    if ($cond) {
        $passed++;
        echo "  ok    $what\n";
    } else {
        $failures++;
        echo "  FEHLER $what\n";
    }
}

final class World
{
    public int $fritz;
    public array $phone = [];
    public array $sensor = [];
    public array $maint = [];
    public array $shutter = [];
    public int $button;
    public array $lights = [];
    public int $hint;
    public Anwesenheit $pres;
    public Anwesenheitssimulation $sim;
    public Alarmzentrale $alarm;
    public int $presId;
    public int $simId;
    public int $alarmId;
    public int $ccu;

    public function __construct(string $start, array $alarmProps = [], array $home = ['Mike', 'Frau', 'Sohn'])
    {
        Kernel::reset(\strtotime($start));
        $this->fritz = Kernel::createInstance(0, 'FritzBox Hosts', '{FB-HOSTS}');
        foreach (MAC as $name => $mac) {
            $this->phone[$name] = Kernel::createVariable($this->fritz, 'MAC' . $mac, $name, VARIABLETYPE_BOOLEAN, in_array($name, $home, true));
            Kernel::$fritzActive[$mac] = in_array($name, $home, true);
        }
        $this->ccu = Kernel::createInstance(0, 'HomeMatic Socket', '{HM-SOCKET}');

        $devices = [
            'Haustür'        => ['type' => 1, 'night' => true, 'delayed' => true, 'shutter' => false],
            'Wohnzimmer'     => ['type' => 0, 'night' => true, 'delayed' => false, 'shutter' => false],
            'Küche'          => ['type' => 0, 'night' => true, 'delayed' => false, 'shutter' => false],
            'Schlafzimmer 1' => ['type' => 0, 'night' => true, 'delayed' => false, 'shutter' => true],
            'Schlafzimmer 2' => ['type' => 0, 'night' => true, 'delayed' => false, 'shutter' => true]
        ];
        $rows = [];
        $n = 0;
        foreach ($devices as $name => $d) {
            $address = sprintf('000A1B2C3D4E%02d', $n++);
            $ch1 = Kernel::createInstance(0, $name . ' Kontakt', '{HM-DEVICE}', ['Address' => $address . ':1']);
            $ch0 = Kernel::createInstance(0, $name . ' Wartung', '{HM-DEVICE}', ['Address' => $address . ':0']);
            $this->sensor[$name] = Kernel::createVariable($ch1, 'STATE', 'Status', VARIABLETYPE_INTEGER, 0);
            $this->maint[$name] = [
                'LOW_BAT'  => Kernel::createVariable($ch0, 'LOW_BAT', 'Batterie', VARIABLETYPE_BOOLEAN, false),
                'UNREACH'  => Kernel::createVariable($ch0, 'UNREACH', 'Erreichbar', VARIABLETYPE_BOOLEAN, false),
                'SABOTAGE' => Kernel::createVariable($ch0, 'SABOTAGE', 'Sabotage', VARIABLETYPE_BOOLEAN, false)
            ];
            $shutterId = 0;
            if ($d['shutter']) {
                $blind = Kernel::createInstance(0, $name . ' Rollladen', '{HM-DEVICE}', ['Address' => 'BROLL' . $n . ':4']);
                $shutterId = $this->shutter[$name] = Kernel::createVariable($blind, 'LEVEL', 'Level', VARIABLETYPE_FLOAT, 1.0);
            }
            $rows[] = ['Name' => $name, 'VariableID' => $this->sensor[$name], 'Type' => $d['type'], 'Away' => true, 'Night' => $d['night'], 'Delayed' => $d['delayed'], 'ShutterID' => $shutterId];
        }
        $btn = Kernel::createInstance(0, 'Taster Diele', '{HM-DEVICE}', ['Address' => 'WRC2:1']);
        $this->button = Kernel::createVariable($btn, 'PRESS_LONG', 'Lang', VARIABLETYPE_BOOLEAN, false);
        foreach (['Wohnzimmer', 'Küche', 'Flur OG'] as $l) {
            $this->lights[$l] = Kernel::createVariable(0, '', 'Licht ' . $l, VARIABLETYPE_BOOLEAN, false, '', true);
        }
        $this->hint = Kernel::createVariable(0, '', 'Licht Flur EG', VARIABLETYPE_BOOLEAN, false, '', true);

        // Anwesenheit
        $this->presId = Kernel::createInstance(0, 'Anwesenheit', '{688A72E7-3376-4949-9015-9C6B933466FC}');
        $this->pres = new Anwesenheit($this->presId);
        $this->pres->Create();
        $persons = [];
        foreach (MAC as $name => $mac) {
            $persons[] = ['Name' => $name, 'MAC' => implode(':', str_split($mac, 2)), 'CountsPresence' => in_array($name, ['Mike', 'Frau', 'Sohn'], true), 'MayOperate' => true];
        }
        $this->pres->_setProperty('HostInstance', $this->fritz);
        $this->pres->_setProperty('Persons', json_encode($persons));
        $this->pres->_setProperty('MaxDataAge', 0);
        $this->pres->ApplyChanges();

        // Simulation
        $this->simId = Kernel::createInstance(0, 'Simulation', '{60E14EA3-04D7-4B5F-B54B-AC039885D98B}');
        $this->sim = new Anwesenheitssimulation($this->simId);
        $this->sim->Create();
        $this->sim->_setProperty('Lights', json_encode(array_map(fn ($id) => ['Name' => '', 'VariableID' => $id], array_values($this->lights))));
        $this->sim->_setProperty('StartMode', 0);
        $this->sim->ApplyChanges();

        // Alarmzentrale
        $this->alarmId = Kernel::createInstance(0, 'Alarmzentrale', '{C84C57CF-6DD8-43D0-9B4E-DDB2B2D12434}');
        $this->alarm = new Alarmzentrale($this->alarmId);
        $this->alarm->Create();
        $props = array_merge([
            'PresenceInstance'   => $this->presId,
            'SimulationInstance' => $this->simId,
            'CCUInstance'        => $this->ccu,
            'Sensors'            => json_encode($rows),
            'Buttons'            => json_encode([['Name' => 'Diele', 'VariableID' => $this->button, 'Action' => 0]]),
            'HintLight'          => $this->hint,
            'PushInstance'       => Kernel::createInstance(0, 'Kachel-Visualisierung', '{VISU}')
        ], $alarmProps);
        foreach ($props as $k => $v) {
            $this->alarm->_setProperty($k, $v);
        }
        $this->alarm->ApplyChanges();
        Kernel::flush();
    }

    public function v(int $id) { return Kernel::$objects[$id]['value']; }
    public function a(string $ident) { return GetValue(IPS_GetObjectIDByIdent($ident, $this->alarmId)); }
    public function p(string $ident) { return GetValue(IPS_GetObjectIDByIdent($ident, $this->presId)); }
    public function state(): string { return S[$this->a('Zustand')]; }
    public function set(int $id, $value): void { SetValue($id, $value); Kernel::flush(); }
    public function phone(string $name, bool $online): void { Kernel::$fritzActive[MAC[$name]] = $online; $this->set($this->phone[$name], $online); }
    public function open(string $sensor): void { $this->set($this->sensor[$sensor], 1); }
    public function close(string $sensor): void { $this->set($this->sensor[$sensor], 0); }
    public function press(): void { $this->set($this->button, true); }
    public function notified(string $needle): bool
    {
        foreach (Kernel::$notifications as $n) {
            if (mb_stripos($n, $needle) !== false) {
                return true;
            }
        }
        return false;
    }
}

function scenario(string $title): void
{
    Kernel::$notifications = [];
    echo "\n$title\n";
}

// ---------------------------------------------------------------- 1 Nacht per Uhrzeit, Schlafzimmer auf Schlitz
scenario('1. Nachtmodus per Uhrzeit, Schlafzimmerfenster offen bei Rollladen auf Schlitz');
$w = new World('2026-12-07 22:58:00');
check($w->state() === 'Unscharf', 'vor 23:00 unscharf');
$w->set($w->shutter['Schlafzimmer 1'], 0.12);
$w->set($w->shutter['Schlafzimmer 2'], 0.12);
$w->open('Schlafzimmer 1');
Kernel::advance(180);
check($w->state() === 'Nacht scharf', 'um 23:00 Nacht scharf (jemand zuhause)');
check(!$w->notified('offen'), 'kein Hinweis für Schlafzimmer 1, Rollladen steht auf Schlitz');
$w->open('Schlafzimmer 2');
check($w->state() === 'Nacht scharf' && $w->a('Alarm') === false, 'Schlafzimmer 2 geöffnet bei Schlitz 12 %: kein Alarm');
$w->set($w->shutter['Schlafzimmer 2'], 0.5);
check($w->notified('Rollladen oben'), 'Rollladen fährt hoch bei offenem Fenster: Hinweis');
check($w->a('Alarm') === false, 'kein Alarm beim Hochfahren');
$w->close('Schlafzimmer 2');
$w->open('Schlafzimmer 2');
check($w->state() === 'Alarm' && $w->a('Alarm') === true, 'nach Schließen und erneutem Öffnen mit Rollladen oben: Alarm');
check(str_starts_with($w->a('Ausloesegrund'), 'Schlafzimmer 2'), 'Auslösegrund nennt den Kontakt: ' . $w->a('Ausloesegrund'));
Kernel::advance(181);
check($w->state() === 'Nacht scharf' && $w->a('Alarm') === false, 'nach Alarmdauer wieder Nacht scharf, Ausgang Alarm false');
Kernel::advance(7 * 3600);
check($w->state() === 'Unscharf', 'um 06:00 automatisch unscharf');

// ---------------------------------------------------------------- 2 Frau kommt heim, Handy schon in der Einfahrt
scenario('2. Frau kommt nachts heim, Handy verbindet sich in der Einfahrt');
$w = new World('2026-12-07 22:59:30', [], ['Mike', 'Sohn']);
Kernel::advance(60);
check($w->state() === 'Nacht scharf', 'Nacht scharf');
Kernel::advance(3600);
$w->phone('Frau', true);
Kernel::advance(45);
$w->open('Haustür');
check($w->state() === 'Nacht scharf', 'Haustür auf: kein Countdown, bleibt Nacht scharf');
check($w->notified('Frau ist zuhause'), 'Push: Frau ist zuhause, Haustür freigegeben');
$w->close('Haustür');
$w->open('Küche');
check($w->state() === 'Alarm', 'Fenster bleiben scharf: Küche löst Alarm aus');

// ---------------------------------------------------------------- 3 Handy kommt erst an der Tür
scenario('3. Handy verbindet sich erst während der Eingangsverzögerung');
$w = new World('2026-12-07 22:59:30', [], ['Mike', 'Sohn']);
Kernel::advance(3600);
$w->open('Haustür');
check($w->state() === 'Eingangsverzögerung', 'Haustür auf: Eingangsverzögerung');
Kernel::advance(2);
check(in_array($w->hint, array_column(Kernel::$actions, 0), true), 'Hinweislicht wird geschaltet');
Kernel::$fritzActive[MAC['Frau']] = true;
Kernel::advance(9);
check($w->state() === 'Nacht scharf', 'aktive FRITZ!Box-Abfrage erkennt Handy: zurück auf Nacht scharf');
check($w->v($w->hint) === false, 'Hinweislicht wieder aus');
check($w->a('Alarm') === false, 'kein Alarm');

// ---------------------------------------------------------------- 4 Akku leer, Taster
scenario('4. Akku leer: Eingang per Taster quittiert');
$w = new World('2026-12-07 22:59:30', [], ['Mike', 'Sohn']);
Kernel::advance(3600);
$w->open('Haustür');
Kernel::advance(15);
$w->press();
check($w->state() === 'Nacht scharf', 'Taster in der Eingangsverzögerung: Nacht bleibt scharf');
Kernel::advance(60);
check($w->a('Alarm') === false, 'kein Alarm nach Ablauf der Zeit');

// ---------------------------------------------------------------- 5 Fremder
scenario('5. Fremder ohne Handy');
$w = new World('2026-12-07 22:59:30');
Kernel::advance(3 * 3600);
$w->open('Haustür');
Kernel::advance(31);
check($w->state() === 'Alarm' && $w->a('Alarm') === true, 'nach 30 s Alarm, Ausgang Alarm true');
check(str_starts_with($w->a('Ausloesegrund'), 'Haustür'), 'Auslösegrund: ' . $w->a('Ausloesegrund'));
check($w->notified('ALARM'), 'Alarm-Push gesendet');
check(count(array_filter($w->lights, fn ($id) => $w->v($id) === true)) === 3, 'alle Lichter an');
$w->press();
check($w->state() === 'Unscharf' && $w->a('Alarm') === false, 'Taster quittiert: unscharf');

// ---------------------------------------------------------------- 6 Sperre nach Fehlauslösungen
scenario('6. Sperre nach 3 Auslösungen in Folge');
$w = new World('2026-12-07 22:59:30', ['AlarmDuration' => 10]);
Kernel::advance(60);
for ($i = 1; $i <= 3; $i++) {
    $w->open('Wohnzimmer');
    check($w->state() === 'Alarm', "Auslösung $i: Alarm");
    Kernel::advance(11);
    $w->close('Wohnzimmer');
}
$w->open('Wohnzimmer');
check($w->state() === 'Nacht scharf', '4. Auslösung: Melder gesperrt, kein Alarm');
check($w->a('GesperrteMelder') === 'Wohnzimmer', 'Gesperrte Melder: Wohnzimmer');
check($w->notified('gesperrt') || $w->notified('ignoriert'), 'Push über Sperre');
$w->open('Küche');
check($w->state() === 'Alarm', 'anderer Melder löst weiter aus');
$w->press();
check($w->a('GesperrteMelder') === '', 'nach Entschärfen Sperre aufgehoben');

// ---------------------------------------------------------------- 7 Alle weg: automatisch scharf
scenario('7. Alle Handys weg: automatisch Abwesend scharf');
$w = new World('2026-12-07 08:00:00', [], ['Mike', 'Frau']);
$w->phone('Mike', false);
$w->phone('Frau', false);
Kernel::advance(9 * 60);
check($w->state() === 'Unscharf', 'vor Ablauf der Karenzzeit noch unscharf');
Kernel::advance(70);
check($w->state() === 'Ausgangsverzögerung', 'nach 10 min Ausgangsverzögerung');
Kernel::advance(61);
check($w->state() === 'Abwesend scharf', 'Abwesend scharf');
check($w->a('Abwesend') === true, 'Ausgang Abwesend true (Rollläden)');
check(GetValue(IPS_GetObjectIDByIdent('Aktiv', $w->simId)) === true, 'Lichtsimulation läuft');
Kernel::advance(3600);
$w->phone('Mike', true);
Kernel::advance(20);
$w->open('Haustür');
check($w->state() === 'Unscharf' && $w->a('Abwesend') === false, 'Mike kommt heim, Tür auf: unscharf, Ausgang Abwesend false');

// ---------------------------------------------------------------- 8 Schlafendes Handy
scenario('8. Handy schläft kurz: keine Scharfschaltung, keine falsche Ankunft');
$w = new World('2026-12-07 22:59:30', [], ['Mike']);
Kernel::advance(60);
$w->phone('Mike', false);
Kernel::advance(4 * 60);
$w->phone('Mike', true);
check($w->state() === 'Nacht scharf', 'kurzes Wegfallen ändert nichts');
$w->open('Haustür');
check($w->state() === 'Eingangsverzögerung', 'Wiederverbinden zählt nicht als Ankunft: Tür startet Countdown');

// ---------------------------------------------------------------- 9 Eltern im Haus blockieren Automatik
scenario('9. Nur die Eltern zuhause: kein automatisches Scharfschalten');
$w = new World('2026-12-07 10:00:00', [], ['Mike', 'Mutter']);
$w->phone('Mike', false);
Kernel::advance(11 * 60);
check($w->state() === 'Unscharf', 'bleibt unscharf, Handy der Mutter im WLAN');
check($w->notified('Mutter'), 'Push nennt das Handy der Mutter');

// ---------------------------------------------------------------- 10 Handy vergessen: trotzdem scharf
scenario('10. Sohn hat Handy vergessen: trotzdem scharf schalten');
$w = new World('2026-12-07 10:00:00', [], ['Mike', 'Sohn']);
$w->phone('Mike', false);
Kernel::advance(11 * 60);
check($w->state() === 'Unscharf' && $w->notified('Sohn'), 'Automatik wartet, Push nennt Sohn');
$w->alarm->RequestAction('TrotzdemScharf', 1);
Kernel::flush();
Kernel::advance(61);
check($w->state() === 'Abwesend scharf', 'trotzdem scharf: Abwesend scharf');
$w->open('Haustür');
check($w->state() === 'Eingangsverzögerung', 'vergessenes Handy gibt die Tür nicht frei');
Kernel::advance(31);
check($w->state() === 'Alarm', 'ohne Freigabe Alarm (kein "jemand ist zuhause")');

// ---------------------------------------------------------------- 11 Fenster offen beim Abwesend-Scharfschalten
scenario('11. Niemand zuhause, Küche offen: scharf ohne Küche nach 5 min');
$w = new World('2026-12-07 08:00:00', [], ['Mike']);
$w->open('Küche');
$w->phone('Mike', false);
Kernel::advance(10 * 60 + 5);
check($w->state() === 'Unscharf' && $w->notified('Küche offen'), 'Push: Küche offen, scharf in 5 min');
Kernel::advance(5 * 60 + 62);
check($w->state() === 'Abwesend scharf', 'nach 5 min scharf ohne Küche');
$w->close('Küche');
$w->open('Küche');
check($w->state() === 'Alarm', 'Küche geschlossen und wieder geöffnet: Alarm');

// ---------------------------------------------------------------- 12 Urlaub
scenario('12. Urlaub mit offenem Fenster abgelehnt, sonst scharf ohne WLAN-Freigabe');
$w = new World('2026-12-07 08:00:00');
$w->open('Wohnzimmer');
$w->alarm->RequestAction('Modus', 3);
Kernel::flush();
check($w->state() === 'Unscharf' && $w->notified('erst schließen'), 'Urlaub abgelehnt, Push');
$w->close('Wohnzimmer');
$w->alarm->RequestAction('Modus', 3);
Kernel::advance(61);
check($w->state() === 'Urlaub scharf' && $w->a('Abwesend') === true, 'Urlaub scharf, Ausgang Abwesend true');
check(GetValue(IPS_GetObjectIDByIdent('Urlaub', $w->simId)) === true, 'Simulation im Urlaubsmodus');
$w->open('Haustür');
check($w->state() === 'Eingangsverzögerung', 'Urlaub: Haustür immer mit Countdown');

// ---------------------------------------------------------------- 13 FRITZ!Box weg
scenario('13. FRITZ!Box nicht erreichbar: Störung, keine Automatik');
$w = new World('2026-12-07 08:00:00', [], ['Mike']);
Kernel::$objects[$w->fritz]['status'] = 104;
$w->phone('Mike', false);
Kernel::advance(15 * 60);
check($w->state() === 'Unscharf', 'keine automatische Scharfschaltung');
check($w->a('Stoerung') === true && str_contains($w->a('StoerungText'), 'FRITZ!Box'), 'Störung FRITZ!Box gemeldet');
Kernel::$objects[$w->ccu]['status'] = 200;
Kernel::advance(61);
check(str_contains($w->a('StoerungText'), 'RaspberryMatic'), 'Störung RaspberryMatic gemeldet');

// ---------------------------------------------------------------- 14 Sabotage und Batterie
scenario('14. Sabotage scharf = Alarm, Batterie = Störung');
$w = new World('2026-12-07 22:59:30');
Kernel::advance(60);
$w->set($w->maint['Küche']['LOW_BAT'], true);
check($w->a('Stoerung') === true && str_contains($w->a('StoerungText'), 'Batterie leer: Küche'), 'Batterie leer: Störung');
check($w->state() === 'Nacht scharf', 'Batterie löst keinen Alarm aus');
$w->set($w->maint['Wohnzimmer']['SABOTAGE'], true);
check($w->state() === 'Alarm' && str_starts_with($w->a('Ausloesegrund'), 'Sabotage Wohnzimmer'), 'Sabotage scharf: Alarm');

// ---------------------------------------------------------------- 15 Wochenendzeiten
scenario('15. Eigene Zeiten am Wochenende');
$props = ['WeekendSeparate' => true, 'WeekendStart' => '{"hour":0,"minute":30,"second":0}', 'WeekendEnd' => '{"hour":8,"minute":0,"second":0}'];
$w = new World('2026-12-11 22:59:00', $props);
Kernel::advance(120);
check($w->state() === 'Unscharf', 'Freitag 23:00: noch unscharf (Wochenende ab 00:30)');
Kernel::advance(90 * 60);
check($w->state() === 'Nacht scharf', 'Samstag 00:31: Nacht scharf');
Kernel::advance((int) (6.5 * 3600));
check($w->state() === 'Nacht scharf', 'Samstag 07:01: noch Nacht scharf');
Kernel::advance(3600);
check($w->state() === 'Unscharf', 'Samstag 08:01: unscharf');

// ---------------------------------------------------------------- 16 Niemand zuhause zur Nachtzeit
scenario('16. Nachtzeit, aber niemand zuhause: bleibt Abwesend');
$w = new World('2026-12-07 20:00:00', [], ['Mike']);
$w->phone('Mike', false);
Kernel::advance(15 * 60);
check($w->state() === 'Abwesend scharf', 'abends weg: Abwesend scharf');
Kernel::advance(3 * 3600);
check($w->state() === 'Abwesend scharf', '23:00 ohne Anwesenheit: bleibt Abwesend scharf');

// ---------------------------------------------------------------- 17 Nacht, letzter geht
scenario('17. Nacht scharf, letzte Person verlässt das Haus: Abwesend');
$w = new World('2026-12-07 22:59:30', [], ['Mike']);
Kernel::advance(60);
$w->phone('Mike', false);
Kernel::advance(11 * 60 + 61);
check($w->state() === 'Abwesend scharf', 'von Nacht auf Abwesend gewechselt');

// ---------------------------------------------------------------- 18 Lichtsimulation
scenario('18. Lichtsimulation: nur im Zeitfenster, danach alle Lichter aus');
$w = new World('2026-12-07 17:00:00');
$w->sim->_setProperty('StartTime', '{"hour":18,"minute":0,"second":0}');
$w->sim->_setProperty('EndTime', '{"hour":23,"minute":0,"second":0}');
$w->sim->_setProperty('RandomMinutes', 0);
$w->sim->ApplyChanges();
$w->sim->Start(false);
Kernel::$actions = [];
Kernel::advance(55 * 60);
check(count(Kernel::$actions) === 0, 'vor 18:00 kein Licht geschaltet');
Kernel::advance(5 * 3600);
$lightIds = array_values($w->lights);
$switches = array_values(array_filter(Kernel::$actions, fn ($a) => in_array($a[0], $lightIds, true)));
check(count($switches) >= 6, 'zwischen 18:00 und 23:00 mehrfach geschaltet (' . count($switches) . ' Schaltungen)');
Kernel::advance(10 * 60);
check(count(array_filter($w->lights, fn ($id) => $w->v($id) === true)) === 0, 'nach 23:00 alle Lichter aus');
$w->sim->Stop();

// ---------------------------------------------------------------- 19 Einstellungen über Variablen
scenario('19. Einstellungen über Variablen (Vorrang vor dem Formular)');
$w = new World('2026-12-07 20:00:00', [], ['Mike']);
check($w->a('CfgEntryDelay') === 30 && $w->a('CfgShutterThreshold') === 15, 'Variablen mit Formularwerten angelegt');
check(\date('H:i', $w->a('CfgNightStart')) === '23:00', 'Nacht ab als Uhrzeit-Variable: 23:00');
$w->alarm->RequestAction('CfgExitDelay', 20);
$w->alarm->ApplyChanges();
check($w->a('CfgExitDelay') === 20, 'Wert aus der App bleibt beim Speichern ohne Formularänderung');
$w->alarm->_setProperty('EntryDelay', 45);
$w->alarm->ApplyChanges();
check($w->a('CfgEntryDelay') === 45, 'geänderter Formularwert wird übernommen');
$w->alarm->RequestAction('CfgEntryDelay', 10);
$w->alarm->RequestAction('CfgNightStart', \mktime(21, 0, 0));
Kernel::flush();
Kernel::advance(3600 + 60);
check($w->state() === 'Nacht scharf', 'Nacht ab 21:00 über Variable');
$w->open('Haustür');
Kernel::advance(11);
check($w->state() === 'Alarm', 'Eingangsverzögerung 10 s über Variable');
$w->press();
$w->alarm->RequestAction('CfgUsePush', false);
Kernel::$notifications = [];
$w->alarm->RequestAction('Modus', 2);
$w->open('Küche');
check($w->state() === 'Alarm' && count(Kernel::$notifications) === 0, 'Push über Variable abgeschaltet');

scenario('20. Karenzzeit über Variable');
$w = new World('2026-12-07 08:00:00', [], ['Mike']);
check($w->p('CfgAwayDelay') === 10, 'Karenzzeit-Variable mit 10 min angelegt');
$w->pres->RequestAction('CfgAwayDelay', 2);
$w->phone('Mike', false);
Kernel::advance(2 * 60 + 20);
check($w->state() === 'Ausgangsverzögerung', 'nach 2 min Karenzzeit automatisch scharf');

// ---------------------------------------------------------------- 21 Deine Urlaubsvariable
scenario('21. Eigene Urlaubsvariable: Abwesend wird als Urlaub scharf');
$w = new World('2026-12-07 08:00:00', [], ['Mike']);
$urlaub = Kernel::createVariable(0, '', 'Urlaub', VARIABLETYPE_BOOLEAN, true);
$w->alarm->_setProperty('VacationVariable', $urlaub);
$w->alarm->ApplyChanges();
$w->phone('Mike', false);
Kernel::advance(11 * 60 + 61);
check($w->state() === 'Urlaub scharf', 'niemand zuhause, Urlaubsvariable true: Urlaub scharf');
check(GetValue(IPS_GetObjectIDByIdent('Urlaub', $w->simId)) === true, 'Simulation im Urlaubsmodus');
$w->set($urlaub, false);
check($w->state() === 'Abwesend scharf', 'Urlaubsvariable false: direkt Abwesend scharf, ohne neue Ausgangsverzögerung');
$w->set($urlaub, true);
check($w->state() === 'Urlaub scharf', 'Urlaubsvariable wieder true: Urlaub scharf');

// ---------------------------------------------------------------- 22 Tag-Variable
scenario('22. Lichtsimulation bei Dunkelheit über die Tag-Variable');
$w = new World('2026-12-07 12:30:00');
$tag = Kernel::createVariable(0, '', 'Es ist Tag', VARIABLETYPE_BOOLEAN, true);
$w->sim->_setProperty('DayVariable', $tag);
$w->sim->_setProperty('StartMode', 2);
$w->sim->_setProperty('EndTime', '{"hour":23,"minute":0,"second":0}');
$w->sim->_setProperty('RandomMinutes', 0);
$w->sim->ApplyChanges();
$w->sim->Start(false);
Kernel::$actions = [];
Kernel::advance(3 * 3600);
check(count(Kernel::$actions) === 0, 'solange es Tag ist, kein Licht');
$w->set($tag, false);
Kernel::advance(2 * 3600);
$lightIds = array_values($w->lights);
check(count(array_filter(Kernel::$actions, fn ($a) => in_array($a[0], $lightIds, true))) > 0, 'bei Dunkelheit werden Lichter geschaltet');
$w->sim->Stop();

// ---------------------------------------------------------------- 23 Jahreszeit
scenario('23. Schlafzimmer-Ausnahme nur in erlaubten Jahreszeiten');
IPS_CreateVariableProfile('Jahreszeit', VARIABLETYPE_INTEGER);
foreach (['Frühling', 'Sommer', 'Herbst', 'Winter'] as $i => $name) {
    IPS_SetVariableProfileAssociation('Jahreszeit', $i, $name, '', -1);
}
$profiles = Kernel::$profiles;
$w = new World('2026-12-07 22:59:30', ['SeasonAllowed' => 'Sommer, Frühling']);
Kernel::$profiles = array_merge(Kernel::$profiles, $profiles);
$saison = Kernel::createVariable(0, '', 'Jahreszeit', VARIABLETYPE_INTEGER, 3, 'Jahreszeit');
$w->alarm->_setProperty('SeasonVariable', $saison);
$w->alarm->ApplyChanges();
$w->set($w->shutter['Schlafzimmer 1'], 0.12);
Kernel::advance(60);
check($w->state() === 'Nacht scharf', 'Nacht scharf (Winter)');
$w->open('Schlafzimmer 1');
check($w->state() === 'Alarm', 'Winter: Schlafzimmerfenster löst trotz Schlitz Alarm aus');
$w->press();
$w->close('Schlafzimmer 1');
$w->set($saison, 1);
$w->alarm->RequestAction('Modus', 2);
$w->open('Schlafzimmer 1');
check($w->state() === 'Nacht scharf', 'Sommer: Fenster bei Schlitz erlaubt');
$w->press();
$w->close('Schlafzimmer 1');
$w->alarm->_setProperty('SeasonAllowed', '0,1');
$w->alarm->ApplyChanges();
$w->alarm->RequestAction('Modus', 2);
$w->open('Schlafzimmer 1');
check($w->state() === 'Nacht scharf', 'Jahreszeit auch als Zahlenwert einstellbar (0,1)');

// ---------------------------------------------------------------- 24 Sonnenuntergang
scenario('24. Beginn der Lichtsimulation nach deiner Sonnenuntergang-Variable');
foreach (['Timestamp' => [VARIABLETYPE_INTEGER, \strtotime('2026-12-07 16:20:00')], 'Text' => [VARIABLETYPE_STRING, '16:20']] as $kind => [$type, $value]) {
    $w = new World('2026-12-07 12:00:00');
    $sun = Kernel::createVariable(0, '', 'Sonnenuntergang', $type, $value);
    $w->sim->_setProperty('SunsetVariable', $sun);
    $w->sim->_setProperty('StartMode', 1);
    $w->sim->_setProperty('SunsetOffset', -20);
    $w->sim->_setProperty('RandomMinutes', 0);
    $w->sim->ApplyChanges();
    $w->sim->Start(false);
    $plan = json_decode($w->sim->GetPlan(), true);
    check(\date('H:i', $plan['start']) === '16:00', $kind . ': Beginn 16:20 minus 20 min = ' . \date('H:i', $plan['start']));
    $w->sim->Stop();
}

// ---------------------------------------------------------------- 25 Musik und Hundebellen
function echoDevice(string $name, int $volume = 30): int
{
    $id = Kernel::createInstance(0, $name, '{ECHO-REMOTE}');
    Kernel::createVariable($id, 'EchoVolume', 'Lautstärke', VARIABLETYPE_INTEGER, $volume);
    return $id;
}
function echoVolume(int $id): int { return GetValue(IPS_GetObjectIDByIdent('EchoVolume', $id)); }
function echoCalls(string $needle): array { return array_values(array_filter(Kernel::$echo, fn ($c) => str_contains($c, $needle))); }

scenario('25. Simulation spielt Musik über Alexa und lässt ab und zu einen Hund bellen');
mt_srand(7);
$w = new World('2026-12-07 17:00:00');
$wz = echoDevice('Echo Wohnzimmer', 30);
$ku = echoDevice('Echo Küche', 30);
$w->sim->_setProperty('RandomMinutes', 0);
$w->sim->_setProperty('EchoDevices', json_encode([
    ['Name' => 'Wohnzimmer', 'InstanceID' => $wz, 'Music' => true, 'Bark' => false],
    ['Name' => 'Küche', 'InstanceID' => $ku, 'Music' => false, 'Bark' => true]
]));
$w->sim->_setProperty('MusicEnabled', true);
$w->sim->_setProperty('MusicValue', 's25217');
$w->sim->_setProperty('MusicVolume', 25);
$w->sim->_setProperty('BarkEnabled', true);
$w->sim->ApplyChanges();
$w->sim->Start(false);
Kernel::advance(55 * 60);
check(count(Kernel::$echo) === 0, 'vor dem Zeitfenster (18:00) keine Musik und kein Bellen');
Kernel::advance(3 * 3600);
check(count(echoCalls('TuneIn(' . $wz . ', s25217)')) > 0, 'Musik: TuneIn-Sender auf dem Echo Wohnzimmer');
check(count(echoCalls('TuneIn(' . $ku)) === 0, 'Echo Küche ohne Haken Musik spielt keine Musik');
check(count(echoCalls('SetVolume(' . $wz . ', 25)')) > 0, 'Musik mit eingestellter Lautstärke 25 %');
check(count(echoCalls('Pause(' . $wz)) > 0, 'Musik macht zwischendurch Pause');
check(count(echoCalls('StartAlexaRoutine')) >= 2, 'Hund bellt mehrmals (Routine "Hund bellen"): ' . count(echoCalls('StartAlexaRoutine')) . '-mal');
check(count(echoCalls('Hund bellen')) === count(echoCalls('StartAlexaRoutine')), 'Bellen nutzt den Sprachbefehl der Routine');
check(count(echoCalls('SetVolume(' . $ku . ', 50)')) > 0 && echoVolume($ku) === 30, 'Bellen auf der Küche mit 50 %, danach wieder 30 %');
Kernel::advance(3 * 3600);
check(str_contains($w->sim->GetAudioState(), '{}') || $w->sim->GetAudioState() === '{}', 'nach Fensterende (23:15) Musik aus');
check(echoVolume($wz) === 30, 'Lautstärke Wohnzimmer nach der Musik wieder 30 %');
$count = count(Kernel::$echo);
Kernel::advance(3600);
check(count(Kernel::$echo) === $count, 'nach Fensterende keine Ansteuerung mehr');

scenario('26. Musik stoppt bei Entschärfen und kann per Variable abgeschaltet werden');
mt_srand(3);
$w = new World('2026-12-07 18:30:00', [], []);
$wz = echoDevice('Echo Wohnzimmer', 30);
$w->sim->_setProperty('RandomMinutes', 0);
$w->sim->_setProperty('EchoDevices', json_encode([['Name' => 'WZ', 'InstanceID' => $wz, 'Music' => true, 'Bark' => false]]));
$w->sim->_setProperty('MusicEnabled', true);
$w->sim->_setProperty('MusicType', 1);
$w->sim->_setProperty('MusicValue', '3');
$w->sim->_setProperty('MusicMinOn', 120);
$w->sim->_setProperty('MusicMaxOn', 120);
$w->sim->ApplyChanges();
$w->sim->Start(false);
Kernel::advance(20 * 60);
check(count(echoCalls('TuneInPreset(' . $wz . ', 3)')) === 1, 'TuneIn-Favorit 3 läuft');
$w->sim->Stop();
check(count(echoCalls('Pause(' . $wz)) === 1 && echoVolume($wz) === 30, 'Simulation gestoppt (z. B. beim Heimkommen): Pause, Lautstärke zurück');
$w->sim->Start(false);
Kernel::advance(20 * 60);
$w->sim->RequestAction('CfgMusicEnabled', false);
check(count(echoCalls('Pause(' . $wz)) === 2, 'Einstell-Variable Musik aus: Musik stoppt sofort');
$before = count(Kernel::$echo);
Kernel::advance(3600);
check(count(Kernel::$echo) === $before, 'danach keine Musik mehr');
$w->sim->RequestAction('CfgBarkEnabled', true);
$w->sim->RequestAction('CfgAudioVacationOnly', true);
Kernel::advance(3 * 3600);
check(count(Kernel::$echo) === $before, 'nur im Urlaub: ohne Urlaubsmodus kein Bellen');
$w->sim->Stop();

scenario('27. Eigenes Skript statt Echo Remote');
mt_srand(5);
$w = new World('2026-12-07 18:30:00');
$script = Kernel::newId();
Kernel::$objects[$script] = ['type' => 3, 'parent' => 0, 'ident' => '', 'name' => 'Mein Sonos-Skript'];
$w->sim->_setProperty('RandomMinutes', 0);
$w->sim->_setProperty('MusicEnabled', true);
$w->sim->_setProperty('MusicType', 4);
$w->sim->_setProperty('MusicScript', $script);
$w->sim->_setProperty('MusicValue', 'Playlist Abend');
$w->sim->_setProperty('BarkEnabled', true);
$w->sim->_setProperty('BarkType', 1);
$w->sim->_setProperty('BarkScript', $script);
$w->sim->ApplyChanges();
$w->sim->Start(false);
Kernel::advance(4 * 3600);
$actions = array_map(fn ($s) => $s[1]['ACTION'], Kernel::$scripts);
check(in_array('music_start', $actions, true) && in_array('music_stop', $actions, true), 'Skript bekommt music_start und music_stop');
check(in_array('bark', $actions, true), 'Skript bekommt bark');
check(Kernel::$scripts[0][1]['VALUE'] === 'Playlist Abend' || in_array('Playlist Abend', array_column(array_column(Kernel::$scripts, 1), 'VALUE'), true), 'Skript bekommt den eingestellten Wert');
check(count(Kernel::$echo) === 0, 'kein Echo-Aufruf bei eigenem Skript');

// ---------------------------------------------------------------- 28 Alexa-Ansagen
scenario('28. Alexa sagt Scharf, Unscharf, Countdown und Alarm an');
$w = new World('2026-12-07 10:00:00', ['NightAuto' => false, 'AutoArmAway' => false, 'SuppressIfPresent' => false]);
$flur = echoDevice('Echo Flur', 30);
$w->alarm->_setProperty('AnnounceDevices', json_encode([['Name' => 'Flur', 'InstanceID' => $flur]]));
$w->alarm->ApplyChanges();
$w->alarm->RequestAction('Modus', 1);
check(count(echoCalls('TextToSpeech(' . $flur . ', Alarmanlage Abwesend wird in 60 Sekunden scharf.)')) === 1, 'Ansage: Abwesend wird in 60 Sekunden scharf');
check(count(echoCalls('SetVolume(' . $flur . ', 40)')) === 1, 'Ansage mit Lautstärke 40 %');
Kernel::advance(25);
check(echoVolume($flur) === 30, 'nach 20 s Lautstärke zurück auf 30 %');
Kernel::advance(40);
check(count(echoCalls('Alarmanlage ist scharf, Modus Abwesend.')) === 1, 'Ansage: scharf, Modus Abwesend');
$w->open('Haustür');
check(count(echoCalls('Bitte Alarmanlage entschärfen.')) === 1, 'Haustür auf: Bitte entschärfen');
Kernel::advance(31);
check($w->state() === 'Alarm', 'Alarm nach Eingangsverzögerung');
check(count(echoCalls('Alarm! Einbruch erkannt: Haustür.')) === 1, 'Ansage bei Alarm nennt den Melder');
check(count(echoCalls('SetVolume(' . $flur . ', 80)')) === 1, 'Alarm-Ansage mit 80 %');
$w->press();
check(count(echoCalls('Alarmanlage ist ausgeschaltet.')) === 1, 'Ansage: ausgeschaltet');
$w->close('Haustür');
$w->open('Küche');
$w->alarm->RequestAction('Modus', 2);
check(count(echoCalls('Alarmanlage ist scharf, Modus Nacht. Achtung, noch offen: Küche.')) === 1, 'Moduswechsel Nacht mit offenem Fenster angesagt');
$w->alarm->RequestAction('CfgAnnounceVolume', 15);
$w->alarm->RequestAction('CfgTextDisarmed', 'Willkommen zuhause.');
$w->alarm->RequestAction('Modus', 0);
check(count(echoCalls('Willkommen zuhause.')) === 1 && count(echoCalls('SetVolume(' . $flur . ', 15)')) === 1, 'Text und Lautstärke über Einstell-Variablen geändert');
$w->alarm->RequestAction('CfgAnnounceEnabled', false);
$before = count(Kernel::$echo);
$w->alarm->RequestAction('Modus', 2);
check(count(Kernel::$echo) === $before, 'Ansagen per Variable abgeschaltet: still');

scenario('29. Nacht-Zeitplan schaltet ohne Ansage (niemand wird geweckt)');
$w = new World('2026-12-07 22:59:30');
$sz = echoDevice('Echo Schlafzimmer', 10);
$w->alarm->_setProperty('AnnounceDevices', json_encode([['Name' => 'SZ', 'InstanceID' => $sz]]));
$w->alarm->ApplyChanges();
Kernel::advance(60);
check($w->state() === 'Nacht scharf', 'Nacht scharf per Zeitplan');
Kernel::advance(7 * 3600);
check($w->state() === 'Unscharf', 'morgens unscharf per Zeitplan');
check(count(Kernel::$echo) === 0, 'keine Ansage beim Zeitplan');
$w->alarm->RequestAction('CfgAnnounceScheduled', true);
Kernel::advance(17 * 3600 + 120);
check(count(echoCalls('Modus Nacht')) === 1, 'mit Einstellung "auch bei Zeitplan" wird angesagt');

echo "\n$passed bestanden, $failures fehlgeschlagen\n";
exit($failures > 0 ? 1 : 0);
