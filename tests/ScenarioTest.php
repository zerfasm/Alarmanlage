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
loadModule(__DIR__ . '/../Kamera/module.php');
loadModule(__DIR__ . '/../Klingel/module.php');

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
    public ?Kamera $cam = null;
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
    public function a(string $ident) { return $this->alarm->_value($ident); }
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

// ---------------------------------------------------------------- 30 Bedienbarkeit in der Visualisierung
/** Liegt das Objekt unter der Instanz, auch in Ordnern (ab v1.7)? */
function underInstance(int $id, int $instance): bool
{
    for ($p = Kernel::$objects[$id]['parent']; $p > 0; $p = Kernel::$objects[$p]['parent'] ?? 0) {
        if ($p === $instance) {
            return true;
        }
    }
    return false;
}

scenario('30. Einstellungen sind in der Visualisierung bedienbar (v1.3)');
$w = new World('2026-12-07 20:00:00');
$bad = [];
$sliders = 0;
$times = 0;
foreach (['Alarmzentrale' => $w->alarmId, 'Anwesenheit' => $w->presId, 'Simulation' => $w->simId] as $label => $instance) {
    foreach (Kernel::$objects as $id => $o) {
        if (!underInstance($id, $instance) || strpos($o['ident'], 'Cfg') !== 0) {
            continue;
        }
        if (!$o['action'] && empty($o['customAction'])) {
            $bad[] = $label . '/' . $o['ident'] . ' ohne Aktion';
        }
        $pr = $o['presentation'] ?? null;
        if ($o['vtype'] === VARIABLETYPE_INTEGER && $pr === null) {
            $assoc = Kernel::$profiles[$o['profile']]['Associations'] ?? [];
            if (count($assoc) < 2) {
                $bad[] = $label . '/' . $o['ident'] . ' Zahl ohne bedienbare Darstellung (' . $o['profile'] . ')';
            }
        }
        if (is_array($pr) && $pr['PRESENTATION'] === VARIABLE_PRESENTATION_SLIDER) {
            $sliders++;
            if (!($pr['MIN'] < $pr['MAX']) || $o['value'] < $pr['MIN'] || $o['value'] > $pr['MAX']) {
                $bad[] = $label . '/' . $o['ident'] . ' Bereich ' . $pr['MIN'] . '..' . $pr['MAX'] . ', Wert ' . $o['value'];
            }
        }
        if (is_array($pr) && $pr['PRESENTATION'] === VARIABLE_PRESENTATION_DATE_TIME) {
            $times++;
            if ($pr['DATE'] !== 0 || $pr['TIME'] !== 1) {
                $bad[] = $label . '/' . $o['ident'] . ' Uhrzeit-Darstellung falsch';
            }
        }
        if ($o['profile'] === '~UnixTimestampTime') {
            $bad[] = $label . '/' . $o['ident'] . ' noch mit ~UnixTimestampTime';
        }
    }
}
check($bad === [], 'alle Einstell-Variablen haben Aktion und bedienbare Darstellung' . ($bad ? ': ' . implode('; ', $bad) : ''));
check($sliders === 39 && $times === 6, "Zahlen als Schieberegler ($sliders), Uhrzeiten als Uhrzeit-Auswahl ($times)");
$w->alarm->RequestAction('CfgExitDelay', 5000);
check($w->a('CfgExitDelay') === 600, 'zu großer Wert wird auf das Maximum begrenzt');
$w->sim->RequestAction('CfgSunsetOffset', -30);
check(GetValue($w->sim->_vid('CfgSunsetOffset')) === -30, 'Versatz zum Sonnenuntergang darf negativ sein');
$w->alarm->RequestAction('CfgNightStart', \mktime(22, 15, 0, 1, 1, 1970));
check(\date('H:i', $w->a('CfgNightStart')) === '22:15' && \date('Y-m-d', $w->a('CfgNightStart')) === '2026-12-07', 'Uhrzeit aus der Auswahl (beliebiges Datum) wird als 22:15 übernommen');
$w->alarm->RequestAction('CfgNightEnd', '5:45');
check(\date('H:i', $w->a('CfgNightEnd')) === '05:45', 'Uhrzeit als Text "5:45" per Skript');
Kernel::flush();
Kernel::advance(2 * 3600 + 15 * 60 + 30);
check($w->state() === 'Nacht scharf', 'Nacht ab 22:15 wirkt');

scenario('31. Update von v1.2: Werte bleiben, Darstellung wird umgestellt');
$w = new World('2026-12-07 12:00:00');
$night = $w->alarm->_vid('CfgNightStart');
$exit = $w->alarm->_vid('CfgExitDelay');
Kernel::$objects[$night]['profile'] = '~UnixTimestampTime';
Kernel::$objects[$night]['presentation'] = null;
Kernel::$objects[$exit]['profile'] = 'ALARM.Sekunden';
Kernel::$objects[$exit]['presentation'] = null;
$w->alarm->RequestAction('CfgNightStart', \mktime(21, 30, 0));
$w->alarm->RequestAction('CfgExitDelay', 90);
$w->alarm->_setAttribute('FolderLayout', ''); // wie nach einem Update (neue Version in library.json)
$w->alarm->ApplyChanges();
check(\date('H:i', $w->a('CfgNightStart')) === '21:30' && $w->a('CfgExitDelay') === 90, 'eigene Werte bleiben nach dem Update erhalten');
check((Kernel::$objects[$night]['presentation']['PRESENTATION'] ?? '') === VARIABLE_PRESENTATION_DATE_TIME && (Kernel::$objects[$exit]['presentation']['PRESENTATION'] ?? '') === VARIABLE_PRESENTATION_SLIDER, 'vorhandene Variablen bekommen die neue Darstellung');

scenario('32. Schalter Alarmanruf');
$w = new World('2026-12-07 12:00:00');
check($w->a('CfgAlarmCall') === true && $w->a('Alarmanruf') === false, 'Schalter Alarmanruf standardmäßig an, Ausgang aus');
$w->alarm->RequestAction('Modus', 2);
$w->open('Küche');
check($w->a('Alarm') === true && $w->a('Alarmanruf') === true, 'Alarm bei aktivem Schalter: Ausgang Alarmanruf true');
$w->press();
check($w->a('Alarm') === false && $w->a('Alarmanruf') === false, 'Entschärfen setzt beide Ausgänge zurück');
$w->close('Küche');
$w->alarm->RequestAction('CfgAlarmCall', false);
Kernel::$notifications = [];
$w->alarm->RequestAction('Modus', 2);
$w->open('Küche');
check($w->state() === 'Alarm' && $w->a('Alarm') === true && $w->a('Alarmanruf') === false, 'Schalter aus: Alarm ja, aber kein Alarmanruf');
check(count(Kernel::$notifications) > 0, 'Push läuft trotzdem weiter');
$w->press();
$w->close('Küche');
$w->alarm->RequestAction('CfgAlarmCall', true);
$w->alarm->RequestAction('Modus', 2);
$w->open('Küche');
check($w->a('Alarmanruf') === true, 'Schalter wieder an: Anruf-Ausgang wird gesetzt');
$w->alarm->RequestAction('CfgAlarmCall', false);
check($w->a('Alarmanruf') === false && $w->a('Alarm') === true, 'Abschalten während Alarm nimmt nur den Anruf-Ausgang zurück');

// ---------------------------------------------------------------- v1.4
const JPEG = "\xFF\xD8\xFF\xE0testbild";
function telegramPhotos(): array { return array_values(array_filter(Kernel::$http, fn ($h) => str_contains($h['url'], '/sendPhoto'))); }
function telegramTexts(): array { return array_values(array_filter(Kernel::$http, fn ($h) => str_contains($h['url'], '/sendMessage'))); }
/** Welt mit Kamera-Instanz; Telegram-Daten kommen aus der Alarmzentrale. */
function cameraWorld(string $start, array $camProps = [], array $home = ['Mike', 'Frau', 'Sohn']): World
{
    $w = new World($start, ['UseTelegram' => true, 'TelegramToken' => '123:ABC', 'TelegramChatIDs' => '111, 222'], $home);
    $camId = Kernel::createInstance(0, 'Kamera', '{9E3B6C41-7A2D-4F58-B1C3-5D8E2A7F0B64}');
    $w->cam = new Kamera($camId);
    $w->cam->Create();
    foreach (array_merge(['SnapshotURL' => 'http://192.168.178.50/snapshot.jpg', 'User' => 'admin', 'Password' => 'geheim'], $camProps) as $k => $v) {
        $w->cam->_setProperty($k, $v);
    }
    $w->cam->ApplyChanges();
    $w->alarm->_setProperty('CameraInstance', $camId);
    $w->alarm->ApplyChanges();
    return $w;
}

scenario('33. Kamerabild per Telegram bei Alarm');
$w = cameraWorld('2026-12-07 12:00:00');
Kernel::$httpReplies = ['http://192.168.178.50/' => [200, JPEG]];
$w->alarm->RequestAction('Modus', 2);
Kernel::$http = [];
$w->open('Küche');
check(count(telegramPhotos()) === 0, 'Alarm wartet nicht auf die Kamera');
Kernel::advance(1);
$photos = telegramPhotos();
check(count($photos) === 2, 'erstes Bild sofort an beide Chats');
$fields = $photos[0]['options'][CURLOPT_POSTFIELDS];
check($fields['chat_id'] === '111' && str_starts_with($fields['caption'], 'ALARM: Küche') && $fields['photo'] instanceof \CURLStringFile && $fields['photo']->data === JPEG, 'Bild mit Bildunterschrift "ALARM: Küche" und JPEG-Inhalt');
$cam = array_values(array_filter(Kernel::$http, fn ($h) => str_starts_with($h['url'], 'http://192.168.178.50/')));
check(($cam[0]['options'][CURLOPT_USERPWD] ?? '') === 'admin:geheim', 'Kamera mit Benutzer und Passwort abgefragt');
Kernel::advance(5);
Kernel::advance(5);
check(count(telegramPhotos()) === 6 && str_ends_with(telegramPhotos()[5]['options'][CURLOPT_POSTFIELDS]['caption'], '(3/3)'), '3 Bilder im Abstand von 5 s');
Kernel::advance(30);
check(count(telegramPhotos()) === 6, 'danach keine weiteren Bilder');
check(str_contains($w->a('Protokoll'), 'Kamerabild per Telegram'), 'Kamerabild im Protokoll');

scenario('34. Kamerabild bei Haustür im Abwesend-Modus, abschaltbar');
$w = cameraWorld('2026-12-07 08:00:00', ['Count' => 1], ['Mike']);
Kernel::$httpReplies = ['http://192.168.178.50/' => [200, JPEG]];
$w->alarm->RequestAction('Modus', 1);
Kernel::advance(61);
check($w->state() === 'Abwesend scharf', 'Abwesend scharf');
Kernel::$http = [];
$w->open('Haustür');
Kernel::advance(1);
check(count(telegramPhotos()) === 2 && str_starts_with(telegramPhotos()[0]['options'][CURLOPT_POSTFIELDS]['caption'], 'Haustür geöffnet (Abwesend scharf)'), 'Haustür geöffnet: Bild an Telegram');
$w->press();
$w->close('Haustür');
$w->alarm->RequestAction('Modus', 2);
Kernel::$http = [];
$w->open('Haustür');
Kernel::advance(31);
check(count(array_filter(telegramPhotos(), fn ($h) => str_starts_with($h['options'][CURLOPT_POSTFIELDS]['caption'], 'Haustür'))) === 0, 'im Nachtmodus kein Haustür-Bild (nur bei Alarm)');
$w->press();
$w->close('Haustür');
$w->cam->RequestAction('CfgOnDoor', false);
$w->alarm->RequestAction('Modus', 1);
Kernel::advance(61);
Kernel::$http = [];
$w->open('Haustür');
Kernel::advance(1);
check(count(telegramPhotos()) === 0, 'Schalter "Kamerabild bei Haustür" aus: kein Bild');
$w->press();
$w->close('Haustür');
$w->alarm->RequestAction('Modus', 2);
Kernel::$httpReplies = ['http://192.168.178.50/' => [401, 'Unauthorized']];
Kernel::$http = [];
$w->open('Küche');
Kernel::advance(1);
check(count(telegramPhotos()) === 0 && count(array_filter(telegramTexts(), fn ($h) => str_contains($h['options'][CURLOPT_POSTFIELDS], 'nicht+abrufbar'))) === 2, 'Kamera nicht erreichbar: Text "Kamerabild nicht abrufbar" statt Bild');
$w->press();
$w->close('Küche');
$w->cam->_setProperty('SnapshotURL', '');
$w->cam->_setProperty('Media', 4711);
Kernel::$media[4711] = JPEG;
$w->cam->ApplyChanges();
check(str_starts_with($w->cam->Test(0), 'Bild gesendet'), 'Knopf "Bild per Telegram senden" mit Medienobjekt');
$w->cam->RequestAction('Aktiv', false);
$w->alarm->RequestAction('Modus', 2);
Kernel::$http = [];
$w->open('Küche');
Kernel::advance(20);
check($w->state() === 'Alarm' && count(telegramPhotos()) === 0, 'Schalter "Kamera aktiv" aus: Alarm ohne Bilder');
$w->press();
$w->close('Küche');
$w->cam->RequestAction('Aktiv', true);
$w->cam->_setProperty('TelegramToken', '999:XYZ');
$w->cam->_setProperty('TelegramChatIDs', '333');
$w->cam->ApplyChanges();
$w->alarm->RequestAction('Modus', 2);
Kernel::$http = [];
$w->open('Küche');
Kernel::advance(1);
check(count(telegramPhotos()) === 1 && str_contains(telegramPhotos()[0]['url'], 'bot999:XYZ') && telegramPhotos()[0]['options'][CURLOPT_POSTFIELDS]['chat_id'] === '333', 'eigener Bot und Chat in der Kamera-Instanz haben Vorrang');

scenario('35. Batterie und Funk: Meldung und Warnung beim Scharfschalten');
$w = new World('2026-12-07 08:00:00');
Kernel::$notifications = [];
$w->set($w->maint['Küche']['LOW_BAT'], true);
check($w->a('Stoerung') === true && count(array_filter(Kernel::$notifications, fn ($n) => str_contains($n, 'Batterie leer: Küche'))) === 1, 'leere Batterie: Störung und Push');
$w->set($w->maint['Wohnzimmer']['UNREACH'], true);
check(str_contains($w->a('StoerungText'), 'Nicht erreichbar: Wohnzimmer'), 'Funkstörung wird gemeldet');
$w->alarm->RequestAction('CfgNotifyInfo', false);
Kernel::$notifications = [];
$w->alarm->RequestAction('Modus', 2);
check($w->state() === 'Nacht scharf', 'wird trotzdem scharf');
check(count(array_filter(Kernel::$notifications, fn ($n) => str_starts_with($n, 'Scharf trotz Störung') && str_contains($n, 'Batterie leer: Küche') && str_contains($n, 'Nicht erreichbar: Wohnzimmer'))) === 1, 'Warnung beim Scharfschalten (auch wenn Hinweise aus sind)');
$w->press();
$w->alarm->RequestAction('CfgWarnOnArm', false);
$w->alarm->RequestAction('CfgMonitorUnreach', false);
Kernel::$notifications = [];
$w->alarm->RequestAction('Modus', 2);
check(count(array_filter(Kernel::$notifications, fn ($n) => str_starts_with($n, 'Scharf trotz Störung'))) === 0, 'Warnung abschaltbar');
$w->set($w->maint['Küche']['LOW_BAT'], false);
check(!str_contains($w->a('StoerungText'), 'Wohnzimmer') && $w->a('Stoerung') === false, 'Funküberwachung abschaltbar, Batterie wieder ok: keine Störung');

scenario('36. Sabotage löst auch unscharf Alarm aus (abschaltbar)');
$w = new World('2026-12-07 12:00:00');
check($w->state() === 'Unscharf', 'unscharf');
$w->set($w->maint['Küche']['SABOTAGE'], true);
check($w->state() === 'Alarm' && $w->a('Alarm') === true && $w->a('Alarmanruf') === true && str_starts_with($w->a('Ausloesegrund'), 'Sabotage Küche'), 'Sabotage unscharf: Alarm mit Anruf');
Kernel::advance(181);
check($w->state() === 'Unscharf' && $w->a('Alarm') === false, 'nach der Alarmdauer wieder unscharf');
$w->set($w->maint['Küche']['SABOTAGE'], false);
$w->alarm->RequestAction('CfgSabotageAlwaysAlarm', false);
Kernel::$notifications = [];
$w->set($w->maint['Küche']['SABOTAGE'], true);
check($w->state() === 'Unscharf' && count(array_filter(Kernel::$notifications, fn ($n) => str_contains($n, 'Sabotage'))) >= 1, 'Schalter aus: unscharf nur Meldung');
$w->set($w->maint['Küche']['SABOTAGE'], false);
$w->alarm->RequestAction('CfgSabotageAlwaysAlarm', true);
$w->close('Haustür');
$w->alarm->RequestAction('Modus', 1);
check($w->state() === 'Ausgangsverzögerung', 'Ausgangsverzögerung läuft');
$w->set($w->maint['Wohnzimmer']['SABOTAGE'], true);
check($w->state() === 'Alarm', 'Sabotage in der Ausgangsverzögerung: Alarm');
Kernel::advance(181);
check($w->state() === 'Abwesend scharf' && $w->a('Abwesend') === true, 'nach der Alarmdauer wird Abwesend fertig scharf');
$w = new World('2026-12-07 12:00:00');
$sabId = Kernel::createVariable(IPS_GetParent($w->maint['Küche']['SABOTAGE']), 'ERROR_SABOTAGE', 'Sabotage', VARIABLETYPE_BOOLEAN, false);
$w->alarm->ApplyChanges();
$w->set($sabId, true);
check($w->state() === 'Alarm', 'auch ERROR_SABOTAGE wird erkannt');

scenario('37. Ereignisprotokoll');
$w = new World('2026-12-07 08:00:00', [], ['Mike']);
$w->alarm->RequestAction('Modus', 2);
$w->press();
$w->alarm->RequestAction('Modus', 2);
$w->open('Küche');
$log = $w->a('Protokoll');
check(str_contains($log, 'Nacht scharf (App)') && str_contains($log, 'Unscharf (Taster Diele)') && str_contains($log, 'ALARM: Küche'), 'wer und wann: App, Taster, Auslöser');
check(str_contains($log, '>Alarm<') && str_contains($log, '>Scharf<') && str_contains($log, '>Unscharf<'), 'Einträge farbig nach Art markiert');
check(str_starts_with($w->a('LetztesEreignis'), '07.12. 08:00 ALARM: Küche'), 'Letztes Ereignis als eigene Variable');
$w->alarm->RequestAction('CfgUsePush', false);
check(str_contains($w->a('Protokoll'), 'Einstellung geändert'), 'mit Details: Einstellungsänderung sichtbar');
$w->alarm->RequestAction('CfgLogDetails', false);
check(!str_contains($w->a('Protokoll'), 'Einstellung geändert') && str_contains($w->a('Protokoll'), 'ALARM: Küche'), 'ohne Details: nur wichtige Ereignisse');
$w->alarm->RequestAction('CfgLogSize', 10);
for ($i = 0; $i < 8; $i++) { $w->press(); $w->alarm->RequestAction('Modus', 2); }
check(substr_count($w->a('Protokoll'), '<tr') === 10, 'Anzahl der Einträge einstellbar (10)');
$w->alarm->RequestAction('ProtokollLeeren', 1);
check(substr_count($w->a('Protokoll'), '<tr') <= 1, 'Protokoll leeren');

scenario('38. Hikvision-PTZ: Preset je Melder anfahren, dann Bild');
$w = cameraWorld('2026-12-07 12:00:00', ['SnapshotURL' => '', 'Host' => '192.168.178.60', 'HomePreset' => 3, 'TelegramChatIDs' => '111']);
$rows = json_decode((fn () => $this->ReadPropertyString('Sensors'))->call($w->alarm), true);
foreach ($rows as &$row) {
    $row['Preset'] = ['Haustür' => 3, 'Wohnzimmer' => 1, 'Schlafzimmer 1' => 2, 'Schlafzimmer 2' => 2][$row['Name']] ?? 0;
}
unset($row);
$w->alarm->_setProperty('Sensors', json_encode($rows));
$w->alarm->ApplyChanges();
Kernel::$httpReplies = ['http://192.168.178.60/ISAPI/Streaming/' => [200, JPEG]];
$w->alarm->RequestAction('Modus', 2);
Kernel::$http = [];
$w->open('Wohnzimmer');
Kernel::advance(1);
$goto = array_values(array_filter(Kernel::$http, fn ($h) => str_contains($h['url'], '/PTZCtrl/')));
check(count($goto) === 1 && $goto[0]['url'] === 'http://192.168.178.60/ISAPI/PTZCtrl/channels/1/presets/1/goto' && $goto[0]['options'][CURLOPT_CUSTOMREQUEST] === 'PUT' && $goto[0]['options'][CURLOPT_USERPWD] === 'admin:geheim', 'Alarm Wohnzimmer: Kamera fährt Preset 1 an (ISAPI, PUT, mit Anmeldung)');
check(count(telegramPhotos()) === 0, 'noch kein Bild während die Kamera fährt');
Kernel::advance(3);
$pics = array_values(array_filter(Kernel::$http, fn ($h) => str_contains($h['url'], '/picture')));
check(count(telegramPhotos()) === 1 && $pics[0]['url'] === 'http://192.168.178.60/ISAPI/Streaming/channels/101/picture', 'nach 3 s Bild vom Hikvision-Stream 101 an Telegram');
Kernel::advance(10);
$goto = array_values(array_filter(Kernel::$http, fn ($h) => str_contains($h['url'], '/PTZCtrl/')));
check(count(telegramPhotos()) === 3 && str_contains(end($goto)['url'], '/presets/3/goto'), '3 Bilder, danach zurück auf Preset 3 (Haustür)');
check(str_contains($w->a('Protokoll'), '(Preset 1)'), 'Preset im Protokoll');
$w->press();
$w->close('Wohnzimmer');
Kernel::$http = [];
$w->alarm->RequestAction('Modus', 2);
$w->open('Küche');
Kernel::advance(1);
check(count(array_filter(Kernel::$http, fn ($h) => str_contains($h['url'], '/PTZCtrl/'))) === 0 && count(telegramPhotos()) === 1, 'Melder ohne Preset: Bild ohne Fahren');
$w->press();
Kernel::advance(20);
Kernel::$http = [];
check(str_starts_with($w->cam->Test(2), 'Bild gesendet') && str_contains(Kernel::$http[0]['url'], '/presets/2/goto'), 'Knopf "Preset anfahren und Bild senden"');

scenario('39. Klingel über den Anrufmonitor der zweiten FRITZ!Box: mehrere Bilder mit Abstand');
$w = cameraWorld('2026-12-08 07:20:00', ['SnapshotURL' => '', 'Host' => '192.168.178.60', 'BellPreset' => 3, 'BellCount' => 4, 'BellInterval' => 2, 'TelegramChatIDs' => '111']);
Kernel::$httpReplies = ['http://192.168.178.60/ISAPI/Streaming/' => [200, JPEG]];
$socket = Kernel::createInstance(0, 'Client Socket', '{3CFF0FD9-E306-41DB-9B5A-9D06D38576C3}', ['Host' => '', 'Port' => 0, 'Open' => false]);
$bellId = Kernel::createInstance(0, 'Klingel', '{CD23C559-729E-44C1-A6DB-2C69C34EEE19}');
Kernel::$objects[$bellId]['parentIO'] = $socket;
$bell = new Klingel($bellId);
$bell->Create();
$bell->_setProperty('Host', '192.168.178.2');
$bell->_setProperty('Number', '+49 30 1234567');
$bell->_setProperty('CameraInstance', $w->cam->_id());
$bell->ApplyChanges();
check(Kernel::$objects[$socket]['props'] === ['Host' => '192.168.178.2', 'Port' => 1012, 'Open' => true] && Kernel::$objects[$socket]['applied'] === 1, 'Client Socket auf die zweite FRITZ!Box, Port 1012 eingestellt');
$cm = fn (string $line) => $bell->ReceiveData(json_encode(['DataID' => '{018EF6B5-AB94-40C6-AA53-46943E824ACF}', 'Buffer' => $line]));
Kernel::$http = [];
$cm("08.12.26 07:20:00;CALL;0;11;0309999999;01711234567;SIP1;\r\n");
Kernel::advance(1);
check(count(telegramPhotos()) === 0 && $bell->_value('Klingel') === false, 'anderer Anruf von der Box: kein Bild');
$cm("08.12.26 07:20:05;CALL;1;11;030123");
$cm("4567;**9;SIP0;\r\n");
check($bell->_value('Klingel') === true && str_contains($bell->_value('LetzterAnruf'), '0301234567'), 'Klingel erkannt an der ausgehenden Rufnummer (auch wenn die Zeile in zwei Teilen kommt)');
Kernel::advance(1);
$goto = array_values(array_filter(Kernel::$http, fn ($h) => str_contains($h['url'], '/PTZCtrl/')));
check(count($goto) === 1 && str_contains($goto[0]['url'], '/presets/3/goto'), 'Kamera fährt auf das Klingel-Preset 3');
Kernel::advance(3);
check(count(telegramPhotos()) === 1 && str_starts_with(telegramPhotos()[0]['options'][CURLOPT_POSTFIELDS]['caption'], 'Es klingelt an der Haustür, 07:20 (1/4)'), 'erstes Klingel-Bild "Es klingelt an der Haustür"');
$t1 = telegramPhotos()[0]['time'];
Kernel::advance(10);
$times = array_column(telegramPhotos(), 'time');
check(count($times) === 4 && $times[1] - $t1 === 2 && $times[3] - $t1 === 6, '4 Bilder im Abstand von 2 s');
check(str_contains($w->a('Protokoll'), 'Es klingelt an der Haustür'), 'Klingeln im Protokoll der Alarmzentrale');
Kernel::$http = [];
$cm("08.12.26 07:20:30;CALL;2;11;0301234567;**9;SIP0;\n");
Kernel::advance(15);
check(count(telegramPhotos()) === 0, 'Sperrzeit 30 s: zweites Klingeln gleich danach ohne neue Bilder');
Kernel::advance(30);
$w->cam->RequestAction('CfgOnBell', false);
$cm("08.12.26 07:21:30;CALL;3;11;0301234567;**9;SIP0;\n");
Kernel::advance(15);
check(count(telegramPhotos()) === 0, 'Schalter "Bilder beim Klingeln" aus: keine Bilder');
$w->cam->RequestAction('CfgOnBell', true);
$bell->_setProperty('Number', '');
$bell->_setProperty('Extension', '');
$bell->_setProperty('MatchCall', true);
$bell->ApplyChanges();
Kernel::advance(31);
Kernel::$http = [];
$cm("08.12.26 07:22:30;RING;4;0301234567;0309999999;SIP0;\n");
Kernel::advance(15);
check(count(telegramPhotos()) === 0, 'ohne eingetragene Rufnummer wird nichts erkannt');
$bell->_setProperty('Number', '030 1234567');
$bell->ApplyChanges();
$cm("08.12.26 07:23:00;RING;5;0301234567;0309999999;SIP0;\n");
Kernel::advance(15);
check(count(telegramPhotos()) === 4, 'auch erkannt, wenn die Türsprechanlage diese Box anruft (RING)');

scenario('40. Klingel: mehrere Rufnummern, interne Klingeltaste als Anrufer');
$w = cameraWorld('2026-12-08 10:47:00', ['Count' => 1, 'BellCount' => 1]);
Kernel::$httpReplies = ['http://192.168.178.50/' => [200, JPEG]];
$bellId = Kernel::createInstance(0, 'Klingel', '{CD23C559-729E-44C1-A6DB-2C69C34EEE19}');
$bell = new Klingel($bellId);
$bell->Create();
$bell->_setProperty('Number', '026029924991, 12');
$bell->_setProperty('CameraInstance', $w->cam->_id());
$bell->ApplyChanges();
$cm = fn (string $line) => $bell->ReceiveData(json_encode(['DataID' => '{018EF6B5-AB94-40C6-AA53-46943E824ACF}', 'Buffer' => $line]));
Kernel::$http = [];
$cm("08.12.26 10:47:00;DISCONNECT;0;0;\n");
check($bell->_value('LetzterAnruf') === '08.12.26 10:47:00;DISCONNECT;0;0;', 'jede Zeile des Anrufmonitors wird angezeigt');
$cm("08.12.26 10:47:05;RING;1;**12;026026867572;SIP0;\n");
Kernel::advance(1);
check($bell->_value('Klingel') === true && count(telegramPhotos()) === 2, 'Anrufer "**12" (Klingeltaste 12) erkannt');

scenario('41. Klingel ändert keinen fremden Client Socket (z. B. vom FRITZ!Box-Modul)');
Kernel::reset(\strtotime('2026-12-08 10:50:00'));
$shared = Kernel::createInstance(0, 'Client Socket 7530 (FritzBox IO)', '{3CFF0FD9-E306-41DB-9B5A-9D06D38576C3}', ['Host' => '192.168.2.1', 'Port' => 1012, 'Open' => true]);
$fbio = Kernel::createInstance(0, 'FritzBox IO', '{FB-IO}');
Kernel::$objects[$fbio]['parentIO'] = $shared;
$bellId = Kernel::createInstance(0, 'Klingel', '{CD23C559-729E-44C1-A6DB-2C69C34EEE19}');
Kernel::$objects[$bellId]['parentIO'] = $shared;
$bell = new Klingel($bellId);
$bell->Create();
$bell->_setProperty('Host', '192.168.2.99');
$bell->_setProperty('Number', '026029924991');
$bell->ApplyChanges();
check(Kernel::$objects[$shared]['props']['Host'] === '192.168.2.1' && $bell->_status() === 201, 'geteilter Socket bleibt auf 192.168.2.1, Klingel zeigt Fehler 201');
$own = Kernel::createInstance(0, 'Client Socket Klingel', '{3CFF0FD9-E306-41DB-9B5A-9D06D38576C3}', ['Host' => '', 'Port' => 0, 'Open' => false]);
Kernel::$objects[$bellId]['parentIO'] = $own;
$bell->ApplyChanges();
check(Kernel::$objects[$own]['props']['Host'] === '192.168.2.99' && Kernel::$objects[$own]['props']['Port'] === 1012 && $bell->_status() === 102, 'eigener Socket wird auf 192.168.2.99:1012 gestellt');

scenario('42. Klingel: eigener Text je Taste (Anrufmonitor = Eltern, VoIP-Skript = Mike)');
$w = cameraWorld('2026-12-08 12:45:00', ['Count' => 1, 'BellCount' => 1, 'TelegramChatIDs' => '111']);
Kernel::$httpReplies = ['http://192.168.178.50/' => [200, JPEG]];
$bellId = Kernel::createInstance(0, 'Klingel', '{CD23C559-729E-44C1-A6DB-2C69C34EEE19}');
$bell = new Klingel($bellId);
$bell->Create();
$bell->_setProperty('Number', '026029924991');
$bell->_setProperty('TextMonitor', 'Klingel Eltern, {zeit}');
$bell->_setProperty('TextScript', 'Klingel Mike, {zeit}');
$bell->_setProperty('CameraInstance', $w->cam->_id());
$bell->ApplyChanges();
Kernel::$http = [];
$bell->ReceiveData(json_encode(['Buffer' => "08.12.26 12:45:00;CALL;1;11;026029924991;026026867572;SIP0;\n"]));
Kernel::advance(1);
check(count(telegramPhotos()) === 1 && telegramPhotos()[0]['options'][CURLOPT_POSTFIELDS]['caption'] === 'Klingel Eltern, 12:45', 'Taste 12 über Anrufmonitor: "Klingel Eltern, 12:45"');
Kernel::advance(40);
Kernel::$http = [];
$bell->Ring();
Kernel::advance(1);
check(count(telegramPhotos()) === 1 && telegramPhotos()[0]['options'][CURLOPT_POSTFIELDS]['caption'] === 'Klingel Mike, 12:45' && $bell->_value('LetzteMeldung') === 'Klingel Mike, 12:45', 'Taste 11 über VoIP-Skript (AKLG_Ring): "Klingel Mike, 12:45"');
Kernel::advance(40);
$bell->RequestAction('CfgTextScript', 'Jemand für Mike an der Tür');
Kernel::$http = [];
$bell->Ring();
Kernel::advance(1);
check(telegramPhotos()[0]['options'][CURLOPT_POSTFIELDS]['caption'] === 'Jemand für Mike an der Tür', 'Text in der App änderbar');
Kernel::advance(40);
Kernel::$http = [];
$bell->RingText('Paketbote');
Kernel::advance(1);
check(telegramPhotos()[0]['options'][CURLOPT_POSTFIELDS]['caption'] === 'Paketbote', 'AKLG_RingText mit eigenem Text');

scenario('43. Kamera: Anzahl der Bilder ohne Obergrenze');
$w = cameraWorld('2026-12-08 13:10:00', ['Count' => 1, 'TelegramChatIDs' => '111']);
$w->cam->RequestAction('CfgCount', 250);
$w->cam->RequestAction('CfgBellCount', 40);
check(GetValue($w->cam->_vid('CfgCount')) === 250 && GetValue($w->cam->_vid('CfgBellCount')) === 40, 'Bilder pro Ereignis 250, beim Klingeln 40: keine Begrenzung');
$w->cam->RequestAction('CfgCount', 0);
check(GetValue($w->cam->_vid('CfgCount')) === 1, 'mindestens 1 Bild');
$w->cam->RequestAction('CfgInterval', 500);
check(GetValue($w->cam->_vid('CfgInterval')) === 30, 'andere Regler (Abstand) bleiben begrenzt');

scenario('44. Haustür-Bilder im Ordner ablegen (immer), Tagesordner und Aufräumen');
$dir = sys_get_temp_dir() . '/alarm-archiv-' . getmypid();
@mkdir($dir . '/2026-10-01', 0777, true);
file_put_contents($dir . '/2026-10-01/alt.jpg', JPEG);
@mkdir($dir . '/Eigene Sachen', 0777, true);
file_put_contents($dir . '/Eigene Sachen/foto.jpg', JPEG);
$w = cameraWorld('2026-12-08 14:15:00', ['ArchiveEnabled' => true, 'ArchiveDir' => $dir . '/', 'ArchiveCount' => 3, 'ArchiveInterval' => 2, 'ArchiveKeepDays' => 30, 'OnDoor' => true, 'Count' => 1]);
Kernel::$httpReplies = ['http://192.168.178.50/' => [200, JPEG]];
check($w->state() === 'Unscharf', 'Anlage unscharf');
Kernel::$http = [];
$w->open('Haustür');
Kernel::advance(6);
$files = glob($dir . '/2026-12-08/*.jpg');
check(count($files) === 3 && basename($files[0]) === 'Haustuer_14-15-00_1.jpg' && file_get_contents($files[0]) === JPEG, 'unscharf: 3 Bilder in ' . basename($dir) . '/2026-12-08/Haustuer_14-15-00_1..3.jpg');
check(count(telegramPhotos()) === 0, 'unscharf: kein Telegram (wie bisher nur Abwesend/Urlaub)');
check(!is_dir($dir . '/2026-10-01') && is_file($dir . '/Eigene Sachen/foto.jpg'), 'Aufräumen: Tagesordner älter als 30 Tage gelöscht, fremder Ordner bleibt');
$w->close('Haustür');
$w->cam->RequestAction('CfgArchiveFolderFormat', 'd.m.Y');
Kernel::advance(20);
$w->open('Haustür');
Kernel::advance(6);
check(count(glob($dir . '/08.12.2026/*.jpg')) === 3, 'Ordnerformat d.m.Y: 08.12.2026');
$w->close('Haustür');
$w->cam->RequestAction('CfgArchiveEnabled', false);
Kernel::advance(20);
$w->open('Haustür');
Kernel::advance(6);
check(count(glob($dir . '/08.12.2026/*.jpg')) === 3, 'Schalter aus: nichts abgelegt');
$w->close('Haustür');
$w->cam->RequestAction('CfgArchiveEnabled', true);
$w->cam->RequestAction('CfgArchiveFolderFormat', 'Y-m-d');
$w->alarm->RequestAction('Modus', 1);
Kernel::advance(61);
Kernel::$http = [];
$w->open('Haustür');
Kernel::advance(6);
check(count(telegramPhotos()) === 2 && count(glob($dir . '/2026-12-08/*.jpg')) === 6, 'Abwesend: Telegram wie bisher und zusätzlich im Ordner');
array_map('unlink', glob($dir . '/*/*'));
array_map('rmdir', glob($dir . '/*'));
@rmdir($dir);

scenario('45. Klingel-Bilder: per Telegram und zusätzlich im eigenen Ordner');
$base = sys_get_temp_dir() . '/alarm-klingel-' . getmypid();
@mkdir($base . '/Klingel/2026-09-01', 0777, true);
file_put_contents($base . '/Klingel/2026-09-01/alt.jpg', JPEG);
$w = cameraWorld('2026-12-08 14:30:00', [
    'ArchiveEnabled' => true, 'ArchiveDir' => $base . '/Haustuer', 'ArchiveKeepDays' => 30,
    'BellArchiveEnabled' => true, 'BellArchiveDir' => $base . '/Klingel\\', 'BellArchiveCount' => 4, 'BellArchiveInterval' => 1,
    'BellCount' => 2, 'BellInterval' => 3, 'TelegramChatIDs' => '111'
]);
Kernel::$httpReplies = ['http://192.168.178.50/' => [200, JPEG]];
$bellId = Kernel::createInstance(0, 'Klingel', '{CD23C559-729E-44C1-A6DB-2C69C34EEE19}');
$bell = new Klingel($bellId);
$bell->Create();
$bell->_setProperty('TextScript', 'Klingel Mike, {zeit}');
$bell->_setProperty('CameraInstance', $w->cam->_id());
$bell->ApplyChanges();
Kernel::$http = [];
$bell->Ring();
Kernel::advance(6);
$files = glob($base . '/Klingel/2026-12-08/*.jpg');
check(count(telegramPhotos()) === 2 && telegramPhotos()[0]['options'][CURLOPT_POSTFIELDS]['caption'] === 'Klingel Mike, 14:30 (1/2)', 'Telegram wie gehabt: 2 Bilder "Klingel Mike"');
check(count($files) === 4 && basename($files[0]) === 'Klingel_14-30-00_1.jpg', 'zusätzlich 4 Bilder in Klingel/2026-12-08/Klingel_14-30-00_1..4.jpg');
check(!is_dir($base . '/Haustuer/2026-12-08'), 'Haustür-Ordner bleibt leer (getrennte Ordner)');
check(!is_dir($base . '/Klingel/2026-09-01'), 'Aufräumen gilt auch für den Klingel-Ordner');
Kernel::advance(40);
$w->cam->RequestAction('CfgOnBell', false);
Kernel::$http = [];
$bell->Ring();
Kernel::advance(6);
check(count(telegramPhotos()) === 0 && count(glob($base . '/Klingel/2026-12-08/*.jpg')) === 8, 'Telegram beim Klingeln aus: wird trotzdem abgelegt');
Kernel::advance(40);
$w->cam->RequestAction('CfgBellArchiveEnabled', false);
$bell->Ring();
Kernel::advance(6);
check(count(glob($base . '/Klingel/2026-12-08/*.jpg')) === 8, 'Schalter Klingel-Ordner aus: nichts abgelegt');
array_map('unlink', glob($base . '/*/*/*'));
array_map('rmdir', glob($base . '/*/*'));
array_map('rmdir', glob($base . '/*'));
@rmdir($base);


// ---------------------------------------------------------------- 46 Alarmanruf über VoIP
scenario('46. Alarmanruf: Anrufkette, Bestätigung mit Taste 1');
\VoipSim::reset();
function callWorld(): World
{
    $w = new World('2026-12-07 22:59:30');
    $props = ['CallVoIP' => Kernel::createInstance(0, 'VoIP', '{VOIP}'), 'CallTTS' => Kernel::createInstance(0, 'Text to Speech', '{TTS}')] + $GLOBALS['callProps'];
    foreach ($props as $k => $v) {
        $w->alarm->_setProperty($k, $v);
    }
    $w->alarm->ApplyChanges();
    Kernel::flush();
    return $w;
}
$callProps = ['CallPrefix' => '*122#', 'CallNumbers' => 'Mike 0171 1234567, Frau 0160/7654321', 'CallRingSeconds' => 20, 'CallRepeat' => 2, 'CallRounds' => 2];
$w = callWorld();
Kernel::advance(3 * 3600);
$w->open('Wohnzimmer');
check($w->state() === 'Alarm' && $w->notified('ALARM'), 'Alarm und Benachrichtigung');
check(\VoipSim::$dialed === ['*122#01711234567'], 'wählt Mike mit Vorwahl *122# (ausgehende Rufnummer)');
check(str_contains(\VoipSim::$tts[0][0] ?? '', 'Auslöser: Wohnzimmer') && str_contains(\VoipSim::$tts[0][0], 'Taste 1') && \VoipSim::$tts[0][2] === 6, 'Ansage per Text-to-Speech mit Auslöser und Taste: ' . (\VoipSim::$tts[0][0] ?? ''));
Kernel::advance(21);
check(count(\VoipSim::$dialed) === 2 && \VoipSim::$dialed[1] === '*122#01607654321', 'Mike geht nicht ran: nach 20 s Frau');
check(\VoipSim::$conns[1]['Disconnected'] === true, 'erster Anruf aufgelegt');
\VoipSim::$answer['01607654321'] = true;
Kernel::advance(2);
check(count(\VoipSim::$plays) === 1 && \VoipSim::$plays[0][0] === 2, 'Frau nimmt ab: Ansage läuft');
$w->alarm->VoIPEvent('PlayFinish', 2, '');
Kernel::advance(1);
check(count(\VoipSim::$plays) === 2, 'Ansage wird wiederholt');
$w->alarm->VoIPEvent('DTMF', 2, '5');
check(\VoipSim::$conns[2]['Disconnected'] === false, 'falsche Taste: läuft weiter');
$w->alarm->VoIPEvent('DTMF', 2, '1');
Kernel::advance(30);
check(\VoipSim::$conns[2]['Disconnected'] === true && count(\VoipSim::$dialed) === 2, 'Taste 1: aufgelegt, Kette beendet');
check($w->notified('Frau hat den Alarm am Telefon bestätigt'), 'Hinweis "bestätigt"');
check($w->state() === 'Alarm', 'Alarm selbst läuft weiter (nur der Anruf ist bestätigt)');

scenario('47. Alarmanruf: niemand erreichbar, Durchgänge, Unscharf beendet');
\VoipSim::reset();
$w = callWorld();
Kernel::advance(3 * 3600);
$w->open('Küche');
Kernel::advance(4 * 21 + 2);
check(\VoipSim::$dialed === ['*122#01711234567', '*122#01607654321', '*122#01711234567', '*122#01607654321'], '2 Durchgänge über beide Nummern');
check(count(\VoipSim::$dialed) === 4 && $w->notified('niemand hat mit Taste 1 bestätigt'), 'danach Ende mit Hinweis');
Kernel::advance(60);
check(count(\VoipSim::$dialed) === 4, 'kein weiterer Anruf');
\VoipSim::reset();
$w = callWorld();
Kernel::advance(3 * 3600);
$w->open('Küche');
Kernel::advance(5);
$w->press();
Kernel::advance(60);
check($w->state() === 'Unscharf' && count(\VoipSim::$dialed) === 1 && \VoipSim::$conns[1]['Disconnected'], 'Unscharf: Anruf aufgelegt, keine weiteren');

scenario('48. Schalter: Anruf aus / Benachrichtigung aus, Testanruf');
\VoipSim::reset();
$w = callWorld();
$w->alarm->RequestAction('CfgAlarmCall', false);
$w->alarm->RequestAction('CfgAlarmNotify', false);
Kernel::$notifications = [];
Kernel::advance(3 * 3600);
$w->open('Küche');
check($w->state() === 'Alarm' && count(\VoipSim::$dialed) === 0, 'Anruf aus: kein Anruf');
check(!$w->notified('ALARM'), 'Benachrichtigung aus: keine Alarm-Nachricht');
check($w->a('Alarm') === true && $w->a('Alarmanruf') === false, 'Ausgang Alarm true, Ausgang Alarmanruf false');
$w->press();
$w->alarm->RequestAction('CfgAlarmCall', true);
$w->alarm->RequestAction('CfgCallNumbers', 'Sohn 0152 111222');
$msg = $w->alarm->TestCall();
check(\VoipSim::$dialed === ['*122#0152111222'] && str_contains($msg, 'Sohn'), 'Testanruf nutzt Zielnummer aus der Variable: ' . $msg);
check(str_contains(\VoipSim::$tts[0][0], 'TEST'), 'Testansage');


scenario('49. Testanruf meldet Einrichtungsfehler (v1.6.1)');
\VoipSim::reset();
$w = callWorld();
$voip = $w->alarm->_getProperty('CallVoIP');
Kernel::$objects[$voip]['props']['ScriptID'] = 50221;
$msg = $w->alarm->TestCall();
check(str_contains($msg, '#50221') && str_contains($msg, 'existiert nicht'), 'gelöschtes Abarbeitungsskript wird gemeldet');
$sid = Kernel::newId();
Kernel::$objects[$sid] = ['type' => 3, 'parent' => 0, 'ident' => '', 'name' => 'VoIP', 'content' => '<?php AKLG_Ring(1);'];
Kernel::$objects[$voip]['props']['ScriptID'] = $sid;
Kernel::advance(60);
\VoipSim::reset();
$msg = $w->alarm->TestCall();
check(str_contains($msg, 'fehlt die Zeile ALARM_VoIPEvent'), 'Skript ohne ALARM_VoIPEvent wird gemeldet');
Kernel::$objects[$sid]['content'] = '<?php ALARM_VoIPEvent($id, $_IPS["EVENT"], $_IPS["CONNECTION"], "");';
Kernel::advance(60);
\VoipSim::reset();
$msg = $w->alarm->TestCall();
check(!str_contains($msg, 'Achtung'), 'alles richtig: keine Warnung: ' . $msg);
Kernel::$objects[$voip]['status'] = 104;
$msg = $w->alarm->TestCall();
check(str_contains($msg, 'nicht aktiv'), 'VoIP-Instanz nicht aktiv wird gemeldet');
Kernel::$objects[$voip]['status'] = 102;
Kernel::advance(60);
\VoipSim::reset();
Kernel::advance(2);
$w->alarm->TestCall();
$c = array_key_last(\VoipSim::$conns);
\VoipSim::$conns[$c]['Disconnected'] = true;
Kernel::advance(2);
check(str_contains($w->alarm->_value('Protokoll'), 'abgelehnt oder besetzt'), 'Abgelehnter Anruf steht im Protokoll');


scenario('50. Eigene Rufnummer im Vorwahl-Feld wird ignoriert (v1.6.2)');
\VoipSim::reset();
$w = callWorld();
$w->alarm->RequestAction('CfgCallPrefix', '026026867023');
$msg = $w->alarm->TestCall();
check(\VoipSim::$dialed === ['01711234567'], 'wählt nur die Zielnummer: ' . implode(',', \VoipSim::$dialed));
check(str_contains($msg, 'keine Rufnummer'), 'Popup warnt vor Rufnummer im Vorwahl-Feld');
Kernel::advance(60);
\VoipSim::reset();
$w->alarm->RequestAction('CfgCallPrefix', '*122#');
$msg = $w->alarm->TestCall();
check(\VoipSim::$dialed === ['*122#01711234567'] && !str_contains($msg, 'keine Rufnummer'), 'Vorwahl-Code *122# bleibt');


scenario('51. Ansage wird ins VoIP-Format umgewandelt (v1.6.3)');
\VoipSim::reset();
$w = callWorld();
$w->alarm->TestCall();
$file = \VoipSim::$tts[0][1] ?? '';
$out = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'media' . DIRECTORY_SEPARATOR . 'alarmanruf_' . $w->alarm->_id() . '.wav';
$h = is_file($out) ? unpack('a4riff/Vsize/a4wave/a4fmt/Vfsize/vformat/vch/Vrate/Vbr/vblock/vbits/a4data/Vdsize', file_get_contents($out, false, null, 0, 44)) : [];
check(($h['rate'] ?? 0) === 8000 && $h['bits'] === 16 && $h['ch'] === 1 && $h['fsize'] === 16 && $h['data'] === 'data', 'Ausgabe: 8000 Hz, 16 Bit, mono, 44-Byte-Kopf');
check(abs(($h['dsize'] ?? 0) - 32000) <= 4, '2 s Ansage = 32000 Byte: ' . ($h['dsize'] ?? 0));
\VoipSim::$answer['01711234567'] = true;
Kernel::advance(1);
check(count(\VoipSim::$plays) === 0, 'direkt beim Abnehmen noch keine Ansage');
Kernel::advance(1);
check(count(\VoipSim::$plays) === 1 && \VoipSim::$plays[0][1] === $out, 'eine Sekunde später: Ansage mit umgewandelter Datei');
check(str_contains($w->alarm->_value('Protokoll'), 'Quelle 22050 Hz, 16 Bit, 2 Kanäle'), 'Protokoll nennt das Quellformat');


\VoipSim::reset();
$w = callWorld();
Kernel::$objects[$w->alarm->_getProperty('CallTTS')]['status'] = 104;
$msg = $w->alarm->TestCall();
check(str_contains($msg, 'Text-to-Speech-Instanz') && str_contains($msg, 'nicht aktiv'), 'TTS-Instanz inaktiv wird gemeldet');


scenario('52. Variablen in Ordnern (v1.7): verschoben, IDs bleiben, in der App bedienbar');
// Ausgangslage wie bis v1.6: alles direkt unter der Instanz, alte Namen, eigene Aktion auf einer Variable
$w = new World('2026-12-08 16:00:00', ['UseFolders' => false]);
$aid = $w->alarmId;
$direct = fn () => array_values(array_filter(array_keys(Kernel::$objects), fn ($id) => Kernel::$objects[$id]['parent'] === $aid));
$before = [];
foreach ($direct() as $id) {
    $before[Kernel::$objects[$id]['ident']] = $id;
}
check(count($before) === 100 && @IPS_GetObjectIDByIdent('OrdnerStatus', $aid) === false, 'vorher: 100 Variablen direkt unter der Alarmzentrale');
Kernel::$objects[$before['CfgNightStart']]['name'] = 'Einstellung: Nacht ab';
Kernel::$objects[$before['CfgExitDelay']]['name'] = 'Meine Ausgangszeit';
Kernel::$objects[$before['CfgUsePushover']]['customAction'] = 77777;

$w->alarm->_setProperty('UseFolders', true);
$w->alarm->ApplyChanges();
$after = [];
foreach (array_keys($before) as $ident) {
    $after[$ident] = $w->alarm->_vid($ident);
}
check($after === $before, 'alle 100 Variablen haben dieselbe ID wie vorher');
$names = array_map(fn ($id) => Kernel::$objects[$id]['name'], $direct());
sort($names);
check($names === ['Aktion für Ordner-Variablen (nicht löschen)', 'Alarmanlage (Alexa)', 'Ausgänge', 'Einstellungen', 'Gastmodus (keine Automatik)', 'Haustür freigeben (bleibt scharf)', 'Modus', 'Protokoll', 'Quittieren', 'Status', 'Trotzdem scharf schalten'], 'direkt an der Alarmzentrale: 6 Bedienelemente, 4 Ordner, Aktionsskript: ' . implode(', ', $names));
$folderOf = fn (string $ident) => IPS_GetName(IPS_GetParent($after[$ident]));
check($folderOf('Zustand') === 'Status' && $folderOf('Alarmanruf') === 'Ausgänge' && $folderOf('ProtokollLeeren') === 'Protokoll' && $folderOf('CfgLogSize') === 'Protokoll', 'Status, Ausgänge, Protokoll richtig einsortiert');
check($folderOf('CfgNightStart') === 'Nacht' && $folderOf('CfgCallNumbers') === 'Alarmanruf' && $folderOf('CfgTextAlarm') === 'Ansagetexte' && $folderOf('CfgMonitorSabotage') === 'Überwachung & Licht', 'Einstellungen in Unterordnern');
$settings = IPS_GetObjectIDByIdent('OrdnerEinstellungen', $aid);
check(Kernel::$objects[$settings]['type'] === OBJECTTYPE_INSTANCE && count(IPS_GetChildrenIDs($settings)) === 8, 'Einstellungen ist ein Dummy-Ordner mit 8 Unterordnern (Kachel-Visu zeigt keine Kategorie unter einer Instanz)');
$cfgCount = 0;
foreach ($after as $ident => $id) {
    $cfgCount += strpos($ident, 'Cfg') === 0 ? 1 : 0;
}
check($cfgCount === 81, '81 Einstellungen');
check(Kernel::$objects[$after['CfgNightStart']]['name'] === 'Nacht ab' && Kernel::$objects[$after['CfgExitDelay']]['name'] === 'Meine Ausgangszeit', 'Präfix "Einstellung:" entfällt, eigener Name bleibt');
check(Kernel::$objects[$after['CfgUsePushover']]['customAction'] === 77777, 'eigene Aktion auf einer Variable bleibt');

visuAction($after['CfgExitDelay'], 20);
check($w->a('CfgExitDelay') === 20 && str_contains($w->a('Protokoll'), 'Einstellung geändert: Scharfschalten / Meine Ausgangszeit'), 'Einstellung im Ordner in der App geändert (über das Aktionsskript)');
visuAction($after['CfgNightStart'], '23:15');
check(date('H:i', $w->a('CfgNightStart')) === '23:15', 'Uhrzeit im Ordner änderbar');
visuAction($before['Modus'], 1);
check($w->state() === 'Ausgangsverzögerung' && GetValue($after['Zustand']) === 1, 'Bedienung direkt an der Instanz, Status im Ordner wird geschrieben');
Kernel::advance(25);
check($w->state() === 'Abwesend scharf' && GetValue($after['Abwesend']) === true, 'nach 20 s scharf, Ausgang Abwesend im Ordner true');
visuAction($after['ProtokollLeeren'], 0);
check(str_contains($w->a('Protokoll'), 'Protokoll geleert'), 'Protokoll leeren aus dem Ordner');

// Formular speichern und Neustart: keine Duplikate, IDs bleiben
$count = count(Kernel::$objects);
$w->alarm->ApplyChanges();
check(GetValue($after['CfgExitDelay']) === 20, 'Werte bleiben beim Übernehmen erhalten');
// Neustart (in der Nachbildung ohne gespeicherte Attribute, daher nur Objekte prüfen)
$restart = new Alarmzentrale($aid);
Kernel::$runlevel = 10102; // Symcon startet noch
$restart->Create();
$restart->ApplyChanges();
check(count(Kernel::$objects) === $count && IPS_GetParent($after['CfgNightStart']) !== $aid, 'beim Start: Variablen bleiben in den Ordnern, keine Duplikate');
Kernel::$runlevel = KR_READY;
$restart->MessageSink(time(), 0, IPS_KERNELSTARTED, []);
$w->alarm = $restart;
check(count(Kernel::$objects) === $count, 'erneutes Übernehmen und Neustart: keine doppelten Variablen oder Ordner');
$same = true;
foreach ($before as $ident => $id) {
    $same = $same && $restart->_vid($ident) === $id;
}
check($same && $folderOf('CfgNightStart') === 'Nacht', 'IDs und Ordner nach Neustart unverändert');

$restart->_setProperty('ShowSettings', false);
$restart->ApplyChanges();
check(Kernel::$objects[$settings]['hidden'] === true && @IPS_GetObjectIDByIdent('OrdnerStatus', $aid) !== false, 'Einstellungen in der App ausblenden: nur der Einstellungsordner wird versteckt');
visuAction($after['CfgAlarmDuration'], 300);
check($w->a('CfgAlarmDuration') === 300, 'ausgeblendet trotzdem änderbar');

$restart->_setProperty('UseFolders', false);
$restart->ApplyChanges();
$back = array_map(fn ($id) => Kernel::$objects[$id]['ident'], $direct());
check(count($back) === 100 && @IPS_GetObjectIDByIdent('OrdnerEinstellungen', $aid) === false && @IPS_GetObjectIDByIdent('OrdnerAktion', $aid) === false, 'Ordner abschalten: alles zurück, Ordner und Skript entfernt');
check(empty(Kernel::$objects[$after['CfgExitDelay']]['customAction']) && Kernel::$objects[$after['CfgUsePushover']]['customAction'] === 77777 && $restart->_vid('CfgExitDelay') === $before['CfgExitDelay'], 'IDs gleich, eigene Aktion bleibt');
visuAction($after['CfgExitDelay'], 40);
check($w->a('CfgExitDelay') === 40, 'ohne Ordner wieder direkt bedienbar');



scenario('53. Simulation und Kamera: Einstellungen in Ordnern (v1.8)');
$w = cameraWorld('2026-12-08 16:00:00');
foreach (['Simulation' => [$w->sim, $w->simId, 27, ['Aktiv', 'Urlaub', 'Status'], ['CfgSunsetOffset' => 'Zeiten', 'CfgMusicVolume' => 'Musik', 'CfgBarkValue' => 'Hundebellen', 'CfgAudioVacationOnly' => 'Urlaub', 'CfgMaxOff' => 'Lichter'], 'CfgMusicVolume', 'Einstellung: Musik Lautstärke', 'Lautstärke'],
          'Kamera' => [$w->cam, $w->cam->_id(), 17, ['Aktiv', 'Status', 'LetztesArchivbild'], ['CfgCount' => 'Alarm & Haustür', 'CfgBellArchiveDir' => 'Klingel', 'CfgArchiveKeepDays' => 'Ablage allgemein'], 'CfgBellArchiveDir', 'Einstellung: Bildordner Klingel', 'Bildordner']] as $label => [$mod, $iid, $nCfg, $directIdents, $expect, $renIdent, $oldName, $newName]) {
    // Ausgangslage wie bis v1.7: Ordner aus, alter Name
    $mod->_setProperty('UseFolders', false);
    $mod->ApplyChanges();
    $kids = fn () => array_values(array_filter(array_keys(Kernel::$objects), fn ($id) => Kernel::$objects[$id]['parent'] === $iid && Kernel::$objects[$id]['type'] === OBJECTTYPE_VARIABLE));
    $before = [];
    foreach ($kids() as $id) {
        $before[Kernel::$objects[$id]['ident']] = $id;
    }
    Kernel::$objects[$before[$renIdent]]['name'] = $oldName;
    check(count($before) === $nCfg + 3, $label . ': vorher ' . count($before) . ' Variablen direkt an der Instanz');
    $mod->_setProperty('UseFolders', true);
    $mod->ApplyChanges();
    $direct = array_map(fn ($id) => Kernel::$objects[$id]['ident'], $kids());
    sort($direct);
    $sortedExpect = $directIdents;
    sort($sortedExpect);
    $same = true;
    foreach ($before as $ident => $id) {
        $same = $same && $mod->_vid($ident) === $id;
    }
    check($direct === $sortedExpect && $same, $label . ': direkt nur ' . implode(', ', $directIdents) . ', alle IDs gleich');
    $ok = true;
    foreach ($expect as $ident => $folder) {
        $ok = $ok && IPS_GetName(IPS_GetParent($before[$ident])) === $folder && IPS_GetName(IPS_GetParent(IPS_GetParent($before[$ident]))) === 'Einstellungen';
    }
    check($ok && Kernel::$objects[$before[$renIdent]]['name'] === $newName, $label . ': Einstellungen › Unterordner, Name gekürzt');
    $count = count(Kernel::$objects);
    $mod->ApplyChanges();
    check(count(Kernel::$objects) === $count, $label . ': erneutes Übernehmen ohne Duplikate');
}
visuAction($before['CfgArchiveKeepDays'], 14);
check($w->cam->_value('CfgArchiveKeepDays') === 14, 'Kamera: Einstellung im Ordner in der App änderbar');
visuAction($w->sim->_vid('CfgMusicVolume'), 45);
check($w->sim->_value('CfgMusicVolume') === 45, 'Simulation: Einstellung im Ordner in der App änderbar');
visuAction($w->sim->_vid('Aktiv'), true);
check($w->sim->_value('Aktiv') === true, 'Simulation aktiv bleibt direkt bedienbar');
$w->sim->_setProperty('ShowSettings', false);
$w->sim->ApplyChanges();
check(Kernel::$objects[IPS_GetObjectIDByIdent('OrdnerEinstellungen', $w->simId)]['hidden'] === true, 'Simulation: Einstellungen ausblendbar');


scenario('54. Update von v1.7/v1.8: Kategorie "Einstellungen" wird Dummy-Ordner (v1.8.1)');
$w = new World('2026-12-08 16:00:00');
$aid = $w->alarmId;
$old = IPS_GetObjectIDByIdent('OrdnerEinstellungen', $aid);
Kernel::$objects[$old]['type'] = 0; // so hat v1.7/v1.8 ihn angelegt
unset(Kernel::$objects[$old]['moduleID']);
Kernel::$objects[$old]['name'] = 'Meine Einstellungen';
$subs = IPS_GetChildrenIDs($old);
$exit = $w->alarm->_vid('CfgExitDelay');
$w->alarm->ApplyChanges();
$new = IPS_GetObjectIDByIdent('OrdnerEinstellungen', $aid);
check(Kernel::$objects[$new]['type'] === OBJECTTYPE_INSTANCE && !isset(Kernel::$objects[$old]), 'Kategorie durch Dummy-Ordner ersetzt');
$kids = IPS_GetChildrenIDs($new);
sort($kids);
sort($subs);
check($kids === $subs && count($kids) === 8 && Kernel::$objects[$new]['name'] === 'Meine Einstellungen', 'Unterordner (gleiche IDs) und eigener Name übernommen');
check($w->alarm->_vid('CfgExitDelay') === $exit && IPS_GetName(IPS_GetParent($exit)) === 'Scharfschalten', 'Einstellungs-Variablen unverändert');
visuAction($exit, 25);
check($w->a('CfgExitDelay') === 25, 'weiter in der App änderbar');

scenario('55. Haustür-Ablage: Test-Knopf und sichtbare Gründe (v1.8.2)');
$dir = sys_get_temp_dir() . '/alarm-diag-' . getmypid();
$w = cameraWorld('2026-12-08 17:00:00', ['ArchiveEnabled' => false, 'ArchiveDir' => $dir . '\\']);
Kernel::$httpReplies = ['http://192.168.178.50/' => [200, JPEG]];
check(str_contains($w->cam->TestArchive('door'), 'Schalter "Im Ordner ablegen (jedes Öffnen)" ist aus'), 'Test-Knopf nennt den ausgeschalteten Schalter');
$w->cam->RequestAction('CfgArchiveEnabled', true);
$msg = $w->cam->TestArchive('door');
check(str_starts_with($msg, 'Testbild gespeichert') && count(glob($dir . '/2026-12-08/Haustuer_*.jpg')) === 1, 'Test-Knopf legt ein Haustür-Bild ab: ' . $msg);
$w->cam->RequestAction('CfgArchiveDir', '');
$w->open('Haustür');
Kernel::advance(3);
check(str_contains($w->cam->_value('Status'), 'kein Bildordner'), 'Schalter an, aber kein Ordner: Grund im Status der Kamera');
$w->close('Haustür');
$w->alarm->_setProperty('CameraInstance', 0);
$w->alarm->ApplyChanges();
Kernel::advance(20);
$w->open('Haustür');
check(str_contains($w->a('Protokoll'), 'keine Kamera-Instanz verknüpft'), 'Alarmzentrale ohne Kamera-Verknüpfung: Hinweis im Protokoll');
array_map('unlink', glob($dir . '/*/*'));
array_map('rmdir', glob($dir . '/*'));
@rmdir($dir);


scenario('56. Quittieren in der Eingangsverzögerung (Abwesend/Urlaub): sofort unscharf, nichts folgt (v1.8.3)');
foreach ([false, true] as $vac) {
    $w = new World('2026-12-08 17:00:00', [], []);
    $call = 0;
    $w->alarm->RequestAction('Modus', $vac ? 3 : 1);
    Kernel::advance(61);
    check($w->state() === ($vac ? 'Urlaub scharf' : 'Abwesend scharf'), ($vac ? 'Urlaub' : 'Abwesend') . ' scharf');
    Kernel::$pushTargets = [];
    $w->open('Haustür');
    check($w->state() === 'Eingangsverzögerung', 'Haustür: Eingangsverzögerung');
    check($w->notified('Quittieren'), 'Mitteilung mit Hinweis auf Quittieren');
    check(in_array($w->alarm->_vid('Quittieren'), Kernel::$pushTargets, true), 'Antippen der Mitteilung öffnet Quittieren');
    Kernel::advance(6);
    Kernel::$notifications = [];
    visuAction($w->alarm->_vid('Quittieren'), 1);
    Kernel::flush();
    check($w->state() === 'Unscharf' && $w->v($w->hint) === false, 'Quittieren: sofort unscharf, Hinweislicht aus');
    check($w->notified('Quittiert'), 'Bestätigung aufs Handy');
    $echo = count(Kernel::$echo);
    Kernel::advance(300);
    check($w->a('Alarm') === false && $w->a('Alarmanruf') === false && !$w->notified('ALARM: '), 'kein Alarm, kein Anruf, kein Alarm-Push');
    check($w->v($w->hint) === false, 'Hinweislicht bleibt aus');
    check(str_contains($w->a('Protokoll'), 'Quittieren gedrückt'), 'Protokoll zeigt den Tipp auf Quittieren');
}
// Blink-Timer läuft weiter, obwohl der Zustand keine Eingangsverzögerung ist: schaltet sich selbst aus.
$w = new World('2026-12-08 17:00:00');
IPS_SetProperty($w->alarmId, 'HintLight', $w->hint);
$w->alarm->RequestAction('T_Blink', 0);
check($w->v($w->hint) === false, 'verirrtes Blinken außerhalb der Eingangsverzögerung: Licht aus');


scenario('57. Quittieren mit einem Tipp, Hinweislicht für Homematic (v1.8.5)');
$w = new World('2026-12-08 18:00:00', [], []);
$w->alarm->RequestAction('Modus', 3);
Kernel::advance(61);
Kernel::$actions = [];
$w->open('Haustür');
Kernel::advance(10);
$switches = count(array_filter(Kernel::$actions, fn ($a) => $a[0] === $w->hint));
check($switches >= 3 && $switches <= 5, 'Blinktakt 3 s: in 10 s nur ' . $switches . ' Schaltbefehle (vorher 10)');
visuAction($w->alarm->_vid('Quittieren'), 1);
Kernel::flush();
check($w->state() === 'Unscharf' && $w->v($w->hint) === false, 'ein Tipp: sofort unscharf, Hinweislicht aus');
Kernel::advance(300);
check($w->a('Alarm') === false && !$w->notified('ALARM: '), 'kein Alarm, kein Anruf');
$w = new World('2026-12-08 18:00:00', [], []);
$w->alarm->RequestAction('CfgHintBlinkInterval', 0);
$w->alarm->RequestAction('Modus', 1);
Kernel::advance(61);
Kernel::$actions = [];
$w->open('Haustür');
Kernel::advance(20);
check($w->v($w->hint) === true && count(array_filter(Kernel::$actions, fn ($a) => $a[0] === $w->hint)) === 1, 'Blinktakt 0: Dauerlicht, ein einziger Schaltbefehl');
$w->alarm->RequestAction('CfgHintLightEnabled', false);
check($w->v($w->hint) === false, 'Schalter Hinweislicht aus: Licht sofort aus');


scenario('58. Zweite Alarmzentrale: Störung nur, wenn sie dieselben Melder oder dasselbe Hinweislicht nutzt (v1.9.6, vorher v1.8.6)');
$w = new World('2026-12-08 18:00:00');
check($w->a('Stoerung') === false, 'eine Alarmzentrale: keine Störung');
$copyId = Kernel::createInstance(0, 'Alarmzentrale Kopie', '{C84C57CF-6DD8-43D0-9B4E-DDB2B2D12434}');
$copy = new Alarmzentrale($copyId);
$copy->Create();
$copy->_setProperty('Sensors', $w->alarm->_getProperty('Sensors'));
$copy->_setProperty('HintLight', $w->hint);
$copy->ApplyChanges();
$w->alarm->RequestAction('T_Watchdog', 0);
check($w->a('Stoerung') === true && str_contains($w->a('StoerungText'), 'Auch in Alarmzentrale Alarmzentrale Kopie') && str_contains($w->a('StoerungText'), 'Haustür') && str_contains($w->a('StoerungText'), 'Hinweislicht'), 'Kopie mit denselben Meldern: Störung nennt Melder und Hinweislicht');
check(str_contains($w->a('Protokoll'), 'Auch in Alarmzentrale'), 'Hinweis im Protokoll');
$copy->_setProperty('Sensors', '[]');
$copy->_setProperty('HintLight', 0);
$copy->ApplyChanges();
$w->alarm->RequestAction('T_Watchdog', 0);
check($w->a('Stoerung') === false, 'zweite Alarmzentrale mit eigenen Meldern (andere Wohnung): keine Störung');


scenario('59. Anwesenheit im Protokoll: eigenes Protokoll mit WLAN-Aussetzern, Kommen/Gehen bei der Alarmzentrale (v1.8.7)');
$w = new World('2026-12-09 10:00:00');
$pl = fn () => $w->p('Protokoll');
check(str_contains($pl(), 'Mike: Start, Handy im WLAN'), 'Start: Ausgangslage je Person im Anwesenheit-Protokoll');
check(!str_contains($w->a('Protokoll'), 'Start, Handy'), 'Startzeilen nicht im Alarmzentrale-Protokoll');
// Kurzer Aussetzer: 3 min weg, Karenzzeit 10 min
$w->phone('Mike', false);
check(str_contains($pl(), 'Mike: Handy nicht mehr im WLAN, gilt als gegangen in 10 min'), 'Handy weg: Zeile mit Karenzzeit');
Kernel::advance(180);
$w->phone('Mike', true);
check(str_contains($pl(), 'Mike: Handy wieder im WLAN nach 3 min') && str_contains($pl(), 'Aussetzer'), 'zurück nach 3 min: als Aussetzer protokolliert');
check(preg_match('/\d\d\.\d\d\. \d\d:\d\d:\d\d/', $pl()) === 1, 'Anwesenheit-Protokoll mit Sekunden');
check(!str_contains($w->a('Protokoll'), 'Aussetzer') && !str_contains($w->a('Protokoll'), 'Mike gegangen'), 'Aussetzer nicht bei der Alarmzentrale');
// Richtig gegangen
$w->phone('Mike', false);
Kernel::advance(11 * 60);
check(str_contains($pl(), 'Mike gegangen (Handy seit 10:03 nicht im WLAN, Karenzzeit 10 min)'), 'nach Karenzzeit: gegangen, mit Uhrzeit, seit wann weg');
check(str_contains($w->a('Protokoll'), 'Mike gegangen (seit 10:03 nicht im WLAN)') && str_contains($w->a('Protokoll'), 'Anwesenheit'), 'Alarmzentrale: Mike gegangen, Kategorie Anwesenheit');
$last = $w->a('LetztesEreignis');
check(!str_contains($last, 'gegangen'), 'Letztes Ereignis bleibt bei Alarm-Ereignissen');
// Alle weg
$w->phone('Frau', false);
$w->phone('Sohn', false);
Kernel::advance(11 * 60);
check(str_contains($pl(), 'Niemand mehr zuhause') && str_contains($w->a('Protokoll'), 'Niemand mehr zuhause'), 'alle weg: in beiden Protokollen');
check($w->state() !== 'Unscharf', 'Anlage schaltet wie bisher automatisch scharf: ' . $w->state());
Kernel::advance(2 * 3600);
$w->phone('Frau', true);
Kernel::advance(20);
check(str_contains($pl(), 'Frau angekommen (Handy im WLAN, war 2 h'), 'Ankunft mit Dauer der Abwesenheit');
$html = $w->a('Protokoll');
check(str_contains($html, 'Frau angekommen (erste Person zurück)'), 'Alarmzentrale: erste Person zurück');
$w->phone('Sohn', true);
check(str_contains($w->a('Protokoll'), 'Sohn angekommen') && !str_contains($w->a('Protokoll'), 'Sohn angekommen (erste'), 'zweite Person: ohne "erste Person zurück"');
// Schalter
$w->alarm->RequestAction('CfgLogPresence', false);
check(!str_contains($w->a('Protokoll'), 'angekommen'), 'Alarmzentrale: Anwesenheit ausblendbar');
$w->alarm->RequestAction('CfgLogPresence', true);
$w->pres->RequestAction('CfgLogWlan', false);
check(!str_contains($pl(), 'Aussetzer') && str_contains($pl(), 'Frau angekommen'), 'Anwesenheit ohne WLAN-Details: nur Kommen/Gehen');
$w->pres->RequestAction('CfgLogToAlarm', false);
$w->phone('Mike', true);
check(str_contains($pl(), 'Mike angekommen') && !str_contains($w->a('Protokoll'), 'Mike angekommen'), 'Weitergabe an die Alarmzentrale abschaltbar');
APRES_ClearLog($w->presId);
check(!str_contains($pl(), 'angekommen') && str_contains($pl(), 'Protokoll geleert'), 'Protokoll leeren');
// FRITZ!Box-Störung
$w = new World('2026-12-09 10:00:00');
$w->pres->_setProperty('MaxDataAge', 5);
$w->pres->ApplyChanges();
Kernel::advance(6 * 60);
check(str_contains($w->p('Protokoll'), 'Störung: FRITZ!Box'), 'alte FRITZ!Box-Daten: Störung im Anwesenheit-Protokoll');
$w->phone('Mike', true);
check(str_contains($w->p('Protokoll'), 'FRITZ!Box-Daten wieder in Ordnung'), 'neue Daten: wieder in Ordnung');


scenario('60. Protokoll vollständig: Melder, Mitteilungen, Ansagen, Kamera, Klingel, Störung behoben, Simulation (v1.8.8)');
$w = cameraWorld('2026-12-09 12:00:00', ['SnapshotURL' => '', 'Host' => '192.168.178.60', 'HomePreset' => 3, 'TelegramChatIDs' => '111', 'Count' => 1], ['Mike']);
$log = fn () => $w->a('Protokoll');
$rows = json_decode((fn () => $this->ReadPropertyString('Sensors'))->call($w->alarm), true);
foreach ($rows as &$row) {
    $row['Preset'] = $row['Name'] === 'Küche' ? 2 : 0;
}
unset($row);
$w->alarm->_setProperty('Sensors', json_encode($rows));
$flur = echoDevice('Echo Flur', 30);
$w->alarm->_setProperty('AnnounceDevices', json_encode([['Name' => 'Flur', 'InstanceID' => $flur]]));
$w->alarm->ApplyChanges();
Kernel::$httpReplies = ['http://192.168.178.60/ISAPI/' => [200, JPEG]];
// Melder nur solange scharf
$w->open('Wohnzimmer');
$w->close('Wohnzimmer');
check(!str_contains($log(), 'Wohnzimmer geöffnet'), 'unscharf: Fenster auf/zu steht nicht im Protokoll');
$w->alarm->RequestAction('Modus', 2);
check(str_contains($log(), 'Anwesenheitssimulation') === false, 'Nacht: keine Simulation');
check(str_contains($log(), 'Ansage auf Echo Flur'), 'Ansage im Protokoll mit Gerät');
$w->set($w->shutter['Schlafzimmer 1'], 0.1);
$w->open('Schlafzimmer 1');
check(str_contains($log(), 'Schlafzimmer 1 geöffnet (Nacht scharf)'), 'scharf: Fenster geöffnet mit Zustand');
check(str_contains($log(), 'Schlafzimmer 1 geöffnet: kein Alarm, Rollladen unten'), 'Vermerk, warum kein Alarm');
$w->close('Schlafzimmer 1');
check(str_contains($log(), 'Schlafzimmer 1 geschlossen (Nacht scharf)'), 'scharf: geschlossen');
// Alarm: Mitteilungen, Kamera-Schwenk, Telegram-Fehler
Kernel::$httpReplies['https://api.telegram.org/'] = [401, '{"ok":false}'];
$w->open('Küche');
Kernel::advance(1);
check(str_contains($log(), '„ALARM“ an App: ALARM: Küche'), 'Mitteilung: was an welchen Weg ging');
check(str_contains($log(), 'Telegram fehlgeschlagen (HTTP 401, Token prüfen): ALARM'), 'Telegram-Fehler mit Hinweis');
check(str_contains($log(), 'Kamera schwenkt auf Preset 2: ALARM: Küche'), 'Kamera-Schwenk im Protokoll');
Kernel::advance(5);
check(str_contains($log(), 'Telegram-Bild fehlgeschlagen (HTTP 401, Benutzer/Passwort prüfen): ALARM: Küche'), 'Telegram-Bild fehlgeschlagen im Protokoll');
check(substr_count($log(), 'Telegram-Bild fehlgeschlagen') === 1, 'nur einmal je Bilderserie');
check(str_contains($log(), 'Kamera zurück in Grundstellung (Preset 3)'), 'Rückfahrt in Grundstellung (Info)');
unset(Kernel::$httpReplies['https://api.telegram.org/']);
// PTZ-Fehler
Kernel::$httpReplies = ['http://192.168.178.60/ISAPI/PTZCtrl/' => [401, ''], 'http://192.168.178.60/ISAPI/' => [200, JPEG]];
ACAM_GotoPreset($w->cam->_id(), 1);
check(str_contains($log(), 'Kamera konnte Preset 1 nicht anfahren (HTTP 401, Benutzer/Passwort prüfen)'), 'fehlgeschlagener Schwenk im Protokoll');
Kernel::$httpReplies = ['http://192.168.178.60/ISAPI/' => [200, JPEG]];
// Ablage im Ordner
$dir = sys_get_temp_dir() . '/alarm-log60-' . getmypid();
$w->cam->RequestAction('CfgArchiveDir', $dir);
$w->cam->RequestAction('CfgArchiveEnabled', true);
$w->cam->RequestAction('CfgArchiveCount', 2);
$w->alarm->RequestAction('Quittieren', 1);
$w->open('Haustür');
Kernel::advance(10);
check(str_contains($log(), 'Haustür: 2 Bilder abgelegt in ' . $dir), 'Haustür-Bilder im Ordner: Anzahl und Ort');
array_map('unlink', glob($dir . '/*/*.jpg'));
array_map('rmdir', glob($dir . '/*'));
@rmdir($dir);
// Klingel
$bellId = Kernel::createInstance(0, 'Klingel', '{CD23C559-729E-44C1-A6DB-2C69C34EEE19}');
$bell = new Klingel($bellId);
$bell->Create();
$bell->_setProperty('TextScript', 'Klingel Mike, {zeit}');
$bell->ApplyChanges();
$bell->Ring();
check(str_contains($log(), 'Klingel Mike, ' . date('H:i')), 'Klingeln im Protokoll');
// Störung behoben
$w->set($w->maint['Wohnzimmer']['UNREACH'], true);
check(str_contains($log(), 'Störung: Nicht erreichbar: Wohnzimmer'), 'Störung');
$w->set($w->maint['Wohnzimmer']['UNREACH'], false);
check(str_contains($log(), 'Störung behoben: Nicht erreichbar: Wohnzimmer') && str_contains($log(), 'Behoben'), 'Störung behoben (grün)');
// Simulation an/aus
$w->phone('Mike', false);
$w->alarm->RequestAction('Modus', 1);
Kernel::advance(61);
check(str_contains($log(), 'Anwesenheitssimulation an'), 'Simulation an');
$w->alarm->RequestAction('Modus', 0);
check(str_contains($log(), 'Anwesenheitssimulation aus'), 'Simulation aus');
// Schalter je Gruppe, Fehler bleiben
foreach (['CfgLogSensors' => 'geöffnet (', 'CfgLogMessages' => '„ALARM“ an App', 'CfgLogCamera' => 'Kamera schwenkt', 'CfgLogBell' => 'Klingel Mike', 'CfgLogSimulation' => '>Anwesenheitssimulation an<'] as $cfg => $needle) {
    $w->alarm->RequestAction($cfg, false);
    check(!str_contains($log(), $needle), $cfg . ' aus: ausgeblendet');
    $w->alarm->RequestAction($cfg, true);
}
$w->alarm->RequestAction('CfgLogMessages', false);
$w->alarm->RequestAction('CfgLogCamera', false);
check(str_contains($log(), 'Telegram fehlgeschlagen') && str_contains($log(), 'Kamera konnte Preset 1 nicht'), 'Fehler stehen immer drin');
check(!str_contains($w->a('LetztesEreignis'), 'Klingel') && !str_contains($w->a('LetztesEreignis'), 'Simulation'), 'Letztes Ereignis bleibt bei den wichtigen Ereignissen');


// ---------------------------------------------------------------- v1.9: UniFi und Geofence
const UNI = 'https://192.168.2.10:11443/proxy/network/integration/v1';

/** UniFi-Antworten aus der Liste der verbundenen Personen bauen (plus ein paar fremde Geräte). */
function unifiOnline(array $names, int $extra = 3, int $code = 200): void
{
    $clients = [];
    foreach ($names as $n) {
        $clients[] = ['type' => 'WIRELESS', 'id' => 'c-' . $n, 'name' => $n, 'macAddress' => strtolower(implode(':', str_split(MAC[$n], 2)))];
    }
    for ($i = 0; $i < $extra; $i++) {
        $clients[] = ['type' => 'WIRED', 'id' => 'x' . $i, 'name' => 'Gerät ' . $i, 'macAddress' => sprintf('02:00:00:00:00:%02x', $i)];
    }
    Kernel::$httpReplies = [
        UNI . '/sites?' => [$code, json_encode(['offset' => 0, 'limit' => 100, 'count' => 2, 'totalCount' => 2, 'data' => [
            ['id' => 'site-other', 'internalReference' => 'gast', 'name' => 'Gast'],
            ['id' => 'site-1', 'internalReference' => 'default', 'name' => 'Default']
        ]])],
        UNI . '/sites/site-1/clients' => [$code, json_encode(['offset' => 0, 'limit' => 100, 'count' => count($clients), 'totalCount' => count($clients), 'data' => $clients])]
    ];
}

function unifiWorld(string $start, array $home = ['Mike', 'Frau', 'Sohn'], array $props = []): World
{
    $w = new World($start, [], $home);
    unifiOnline($home);
    foreach (array_merge(['Source' => 1, 'UniFiHost' => '192.168.2.10', 'UniFiApiKey' => 'geheim123'], $props) as $k => $v) {
        $w->pres->_setProperty($k, $v);
    }
    $w->pres->ApplyChanges();
    Kernel::flush();
    return $w;
}

function geofence(World $w, array $names): array
{
    $ids = [];
    $persons = [];
    foreach (MAC as $name => $mac) {
        $row = ['Name' => $name, 'MAC' => implode(':', str_split($mac, 2)), 'CountsPresence' => in_array($name, ['Mike', 'Frau', 'Sohn'], true), 'MayOperate' => true];
        if (in_array($name, $names, true)) {
            $dev = Kernel::createInstance(0, $name, '{EGIGEOZONE-DEVICE}');
            $ids[$name] = $row['GeofenceID'] = Kernel::createVariable($dev, 'Zuhause', 'Zuhause', VARIABLETYPE_BOOLEAN, true);
        }
        $persons[] = $row;
    }
    $w->pres->_setProperty('Persons', json_encode($persons));
    $w->pres->ApplyChanges();
    Kernel::flush();
    return $ids;
}

scenario('61. UniFi als Quelle (API-Schlüssel): FRITZ!Box-Aussetzer zählen nicht mehr (v1.9)');
$w = unifiWorld('2026-12-10 10:00:00');
$pl = fn () => $w->p('Protokoll');
$req = array_values(array_filter(Kernel::$http, fn ($h) => str_contains($h['url'], '/clients')));
check(count($req) > 0 && in_array('X-API-KEY: geheim123', $req[0]['options'][CURLOPT_HTTPHEADER], true), 'Abfrage mit X-API-KEY');
check(str_contains($req[0]['url'], '/sites/site-1/clients'), 'Site "default" über internalReference gefunden');
check($req[0]['options'][CURLOPT_SSL_VERIFYPEER] === false, 'eigenes Zertifikat des Controllers wird akzeptiert');
check($w->p('Quelle') === 'UniFi' && $w->p('Verbindung') === true, 'Quelle UniFi, erreichbar');
check($w->p('Anwesend') === true && $w->p('AnzahlZuhause') === 3, 'drei Personen zuhause laut UniFi');
// FRITZ!Box meldet Mike kurz weg: egal
$w->phone('Mike', false);
Kernel::advance(11 * 60);
check($w->p('P' . MAC['Mike']) === true && !str_contains($pl(), 'Mike: Handy nicht mehr'), 'FRITZ!Box-Aussetzer werden ignoriert, Mike bleibt zuhause');
// Mike geht wirklich (UniFi)
unifiOnline(['Frau', 'Sohn']);
Kernel::advance(20);
check(str_contains($pl(), 'Mike: Handy nicht mehr im WLAN'), 'UniFi: Mike nicht mehr verbunden');
Kernel::advance(10 * 60);
check($w->p('P' . MAC['Mike']) === false && str_contains($pl(), 'Mike gegangen'), 'nach Karenzzeit gegangen');
unifiOnline(['Mike', 'Frau', 'Sohn']);
Kernel::advance(20);
check(str_contains($pl(), 'Mike angekommen (Handy im WLAN'), 'Ankunft über UniFi');
// Seiten: mehr als 100 Geräte
$big = [];
for ($i = 0; $i < 100; $i++) {
    $big[] = ['macAddress' => sprintf('02:00:00:00:01:%02x', $i)];
}
Kernel::$httpReplies = [
    UNI . '/sites/site-1/clients?offset=0' => [200, json_encode(['offset' => 0, 'limit' => 100, 'count' => 100, 'totalCount' => 101, 'data' => $big])],
    UNI . '/sites/site-1/clients?offset=100' => [200, json_encode(['offset' => 100, 'limit' => 100, 'count' => 1, 'totalCount' => 101, 'data' => [['macAddress' => implode(':', str_split(MAC['Mike'], 2))]]])]
];
$out = APRES_TestUniFi($w->presId);
check(str_contains($out, 'UniFi OK: 101 Geräte') && str_contains($out, 'Mike (A4:83:E7:12:9C:01): im WLAN') && str_contains($out, 'Frau (F0:99:B6:44:2A:7D): nicht verbunden'), 'Test-Knopf: zweite Seite gelesen, je Person sichtbar');
// Status ohne Zugangsdaten
$w->pres->_setProperty('UniFiApiKey', '');
$w->pres->ApplyChanges();
check($w->pres->_status() === 202, 'ohne API-Schlüssel: Hinweis im Status');

scenario('62. UniFi fällt aus: FRITZ!Box springt als Reserve ein, ohne Mischung (v1.9)');
$w = unifiWorld('2026-12-10 10:00:00', ['Mike']);
$pl = fn () => $w->p('Protokoll');
unifiOnline(['Mike'], 0, 0);
Kernel::advance(30);
check($w->p('Quelle') === 'UniFi', 'ein, zwei Fehlversuche: noch UniFi (kein Hin und Her)');
Kernel::advance(60);
check($w->p('Quelle') === 'FRITZ!Box (Reserve)' && $w->p('Verbindung') === true, 'nach über 60 s: FRITZ!Box als Reserve');
check(str_contains($pl(), 'UniFi nicht erreichbar (keine Verbindung zu https://192.168.2.10:11443') && str_contains($pl(), 'FRITZ!Box springt als Reserve ein'), 'Wechsel mit Grund im Protokoll');
check($w->p('P' . MAC['Mike']) === true, 'Mike laut FRITZ!Box weiter zuhause');
unifiOnline(['Mike']);
Kernel::advance(20);
check($w->p('Quelle') === 'UniFi' && str_contains($pl(), 'UniFi wieder erreichbar'), 'UniFi zurück: wieder UniFi');
// Ohne Reserve: Störung, keine Automatik
$w->pres->RequestAction('CfgFritzReserve', false);
unifiOnline([], 0, 401);
Kernel::advance(90);
check($w->p('Verbindung') === false && str_contains($pl(), 'Störung: UniFi nicht erreichbar') && str_contains($pl(), 'API-Schlüssel prüfen'), 'Reserve aus: Störung mit Grund (Schlüssel)');
Kernel::advance(15 * 60);
check($w->state() === 'Unscharf' && str_contains($w->a('StoerungText'), 'UniFi nicht erreichbar'), 'keine Automatik, Störung bei der Alarmzentrale: ' . $w->a('StoerungText'));

scenario('63. Geofence überbrückt WLAN-Aussetzer, aber nur begrenzt (v1.9)');
$w = unifiWorld('2026-12-10 10:00:00', ['Mike']);
$geo = geofence($w, ['Mike']);
$pl = fn () => $w->p('Protokoll');
// a) WLAN weg, Geofence zuhause: nach Karenzzeit (10) noch zuhause, nach 20 min gegangen (Nachbar)
unifiOnline([]);
Kernel::advance(11 * 60);
check($w->p('P' . MAC['Mike']) === true && str_contains($pl(), 'Geofence meldet zuhause. Zählt weiter als zuhause, längstens bis 10:20'), 'nach Karenzzeit: Geofence hält Mike zuhause, mit Uhrzeit');
check($w->state() === 'Unscharf', 'Anlage bleibt unscharf');
Kernel::advance(10 * 60);
check($w->p('P' . MAC['Mike']) === false && str_contains($pl(), 'Mike gegangen (Handy seit 10:00 nicht im WLAN, Geofence-Überbrückung 20 min abgelaufen)'), 'nach 20 min entscheidet das WLAN allein');
check($w->state() !== 'Unscharf', 'danach automatisch scharf: ' . $w->state());
// b) Ankunft nur über das WLAN
$w->alarm->RequestAction('Modus', 0);
SetValue($geo['Mike'], false);
Kernel::flush();
SetValue($geo['Mike'], true);
Kernel::flush();
Kernel::advance(30);
check($w->p('P' . MAC['Mike']) === false && str_contains($pl(), 'Mike im Umfeld (Geofence betreten), Ankunft erwartet bis'), 'Geofence allein meldet keine Ankunft, nur „im Umfeld“');
unifiOnline(['Mike']);
Kernel::advance(20);
check($w->p('P' . MAC['Mike']) === true && str_contains($pl(), 'Mike angekommen'), 'Ankunft über das WLAN');
// c) Aussetzer 15 min mit Geofence: kein Gehen, als überbrückt protokolliert
unifiOnline([]);
Kernel::advance(15 * 60);
unifiOnline(['Mike']);
Kernel::advance(20);
check($w->p('P' . MAC['Mike']) === true && str_contains($pl(), 'Geofence hat überbrückt') && !str_contains($pl(), 'Mike angekommen (Handy im WLAN, war 15'), 'nach 15 min zurück: überbrückt, keine neue Ankunft');
// d) Geofence verlassen während der Überbrückung: sofort gegangen
unifiOnline([]);
Kernel::advance(12 * 60);
SetValue($geo['Mike'], false);
Kernel::flush();
check($w->p('P' . MAC['Mike']) === false && str_contains($pl(), 'Geofence meldet weg)'), 'Geofence verlassen nach Karenzzeit: sofort gegangen');
// e) Geofence weg beim Gehen: normale Karenzzeit
unifiOnline(['Mike']);
Kernel::advance(20);
unifiOnline([]);
Kernel::advance(11 * 60);
check($w->p('P' . MAC['Mike']) === false && str_contains($pl(), 'Karenzzeit 10 min)'), 'Geofence sagt weg: wie bisher nach der Karenzzeit');
// f) Einstellungen: Überbrückungszeit und Geofence aus
unifiOnline(['Mike']);
Kernel::advance(20);
SetValue($geo['Mike'], true);
Kernel::flush();
$w->pres->RequestAction('CfgGeofenceBridge', 45);
unifiOnline([]);
Kernel::advance(40 * 60);
check($w->p('P' . MAC['Mike']) === true, 'Überbrückung 45 min einstellbar: nach 40 min noch zuhause');
Kernel::advance(6 * 60);
check($w->p('P' . MAC['Mike']) === false, 'nach 45 min gegangen');
unifiOnline(['Mike']);
Kernel::advance(20);
$w->pres->RequestAction('CfgUseGeofence', false);
unifiOnline([]);
Kernel::advance(11 * 60);
check($w->p('P' . MAC['Mike']) === false, 'Geofence aus: nur WLAN');
$persons = json_decode(APRES_GetPersons($w->presId), true);
check(count($persons) === 5, 'GetPersons liefert alle Personen');

scenario('64. UniFi mit lokalem Benutzer statt API-Schlüssel (ältere Versionen) (v1.9)');
$base = 'https://192.168.2.10:11443';
$sta = fn (array $names) => [200, json_encode(['meta' => ['rc' => 'ok'], 'data' => array_map(fn ($n) => ['mac' => strtolower(implode(':', str_split(MAC[$n], 2)))], $names)])];
$w = new World('2026-12-10 10:00:00', [], ['Mike']);
Kernel::$httpReplies = [
    $base . '/api/auth/login' => [200, '{}', ['HTTP/1.1 200 OK', 'Set-Cookie: TOKEN=abc123; path=/; HttpOnly', 'X-CSRF-Token: csrf9']],
    $base . '/proxy/network/api/s/default/stat/sta' => $sta(['Mike'])
];
foreach (['Source' => 1, 'UniFiHost' => 'https://192.168.2.10/', 'UniFiAuth' => 1, 'UniFiUser' => 'symcon', 'UniFiPassword' => 'pw'] as $k => $v) {
    $w->pres->_setProperty($k, $v);
}
$w->pres->ApplyChanges();
$sta1 = array_values(array_filter(Kernel::$http, fn ($h) => str_contains($h['url'], 'stat/sta')));
check(count($sta1) === 1 && in_array('Cookie: TOKEN=abc123', $sta1[0]['options'][CURLOPT_HTTPHEADER], true), 'Anmeldung, dann Abfrage mit Sitzungs-Cookie');
check($w->p('Quelle') === 'UniFi' && $w->p('P' . MAC['Mike']) === true, 'Mike über stat/sta zuhause');
Kernel::$httpReplies[$base . '/proxy/network/api/s/default/stat/sta'] = [401, '{}'];
$logins = count(array_filter(Kernel::$http, fn ($h) => str_contains($h['url'], 'auth/login')));
Kernel::advance(15);
check(count(array_filter(Kernel::$http, fn ($h) => str_contains($h['url'], 'auth/login'))) === $logins + 1, 'Sitzung abgelaufen (401): meldet sich neu an');

scenario('65. Im Umfeld: eigene Variable, Ankunft erwartet verlängert die Eingangsverzögerung, Überbrückung 0 = unbegrenzt (v1.9.1)');
$w = unifiWorld('2026-12-10 18:00:00', ['Mike']);
$geo = geofence($w, ['Mike']);
$pl = fn () => $w->p('Protokoll');
$umfeld = fn () => $w->p('U' . MAC['Mike']);
check($umfeld() === true, 'Variable „Mike im Umfeld“ folgt dem Geofence');
check(@IPS_GetObjectIDByIdent('U' . MAC['Frau'], $w->presId) === false, 'ohne Geofence keine Umfeld-Variable');
// Mike geht, Anlage wird scharf
unifiOnline([]);
SetValue($geo['Mike'], false);
Kernel::flush();
check($umfeld() === false, 'Geofence verlassen: nicht mehr im Umfeld');
Kernel::advance(12 * 60);
check($w->state() === 'Abwesend scharf', 'Abwesend scharf');
// a) Mike kommt ins Umfeld, Tür nach 1 min, WLAN nach 2 min: entschärft, kein Alarm
Kernel::advance(3600);
SetValue($geo['Mike'], true);
Kernel::flush();
check($w->p('AnkunftErwartet') === true && $umfeld() === true && str_contains($pl(), 'Mike im Umfeld (Geofence betreten), Ankunft erwartet bis 19:17'), 'im Umfeld: Ankunft erwartet bis (Wartezeit 5 min)');
check($w->state() === 'Abwesend scharf' && $w->p('P' . MAC['Mike']) === false, 'Geofence entschärft nichts und macht nicht anwesend');
check(str_contains($w->a('Protokoll'), 'Mike im Umfeld, Ankunft erwartet'), 'auch im Protokoll der Alarmzentrale');
Kernel::advance(60);
$w->open('Haustür');
check($w->state() === 'Eingangsverzögerung' && str_contains($w->a('Protokoll'), 'Mike im Umfeld: Wartezeit bis 19:17:00 statt 30 s'), 'Haustür: Wartezeit statt 30 s');
$w->close('Haustür');
Kernel::advance(60);
check($w->state() === 'Eingangsverzögerung', 'nach 60 s (länger als 30 s): noch kein Alarm');
unifiOnline(['Mike']);
Kernel::advance(10);
check($w->state() === 'Unscharf' && $w->a('Alarm') === false, 'WLAN kommt: entschärft wie bisher');
check(str_contains($pl(), 'Mike angekommen (Handy im WLAN, war 1 h') && str_contains($pl(), 'nach Betreten des Umfelds'), 'Ankunft mit Zeit seit Betreten des Umfelds');
check($w->p('AnkunftErwartet') === false, 'Ankunft erwartet wieder aus');
// b) Im Umfeld, aber kein WLAN: nach Ablauf Alarm, Protokoll "nicht angekommen"
unifiOnline([]);
SetValue($geo['Mike'], false);
Kernel::flush();
Kernel::advance(12 * 60);
check($w->state() === 'Abwesend scharf', 'wieder scharf');
SetValue($geo['Mike'], true);
Kernel::flush();
Kernel::advance(30);
$w->open('Haustür');
$w->close('Haustür');
Kernel::advance(4 * 60);
check($w->state() === 'Eingangsverzögerung', 'Wartezeit läuft noch');
Kernel::advance(60);
check($w->state() === 'Alarm', 'kein WLAN bis Ablauf: Alarm wie bisher');
check(str_contains($pl(), 'Mike war im Umfeld, aber nicht angekommen (kein WLAN bis'), 'Protokoll: war im Umfeld, nicht angekommen');
$w->alarm->RequestAction('Quittieren', 1);
// c) Urlaub: keine Verlängerung (dort entschärft das WLAN ohnehin nicht)
unifiOnline([]);
SetValue($geo['Mike'], false);
Kernel::flush();
$w->alarm->RequestAction('Modus', 3);
Kernel::advance(12 * 60);
SetValue($geo['Mike'], true);
Kernel::flush();
$before = substr_count($w->a('Protokoll'), 'Wartezeit bis');
check($w->state() === 'Urlaub scharf', 'Urlaub scharf');
$w->open('Haustür');
check($w->state() === 'Eingangsverzögerung' && substr_count($w->a('Protokoll'), 'Wartezeit bis') === $before && str_contains($w->a('Protokoll'), 'Eingangsverzögerung 30 s'), 'Urlaub: normale Eingangsverzögerung 30 s');
$w->alarm->RequestAction('Quittieren', 1);
// d) Wartezeit 0 = aus
$w->pres->RequestAction('CfgZoneArrivalWait', 0);
SetValue($geo['Mike'], false);
Kernel::flush();
SetValue($geo['Mike'], true);
Kernel::flush();
check($w->p('AnkunftErwartet') === false && str_contains($pl(), 'Mike im Umfeld (Geofence betreten)'), 'Wartezeit 0: nur Umfeld, keine erwartete Ankunft');
// e) Überbrückung 0 = unbegrenzt
unifiOnline(['Mike']);
Kernel::advance(20);
$w->pres->RequestAction('CfgGeofenceBridge', 0);
unifiOnline([]);
Kernel::advance(3 * 3600);
check($w->p('P' . MAC['Mike']) === true && str_contains($pl(), 'Zählt weiter als zuhause, bis der Geofence „weg“ meldet'), 'Überbrückung 0: nach 3 h noch zuhause');
SetValue($geo['Mike'], false);
Kernel::flush();
check($w->p('P' . MAC['Mike']) === false && str_contains($pl(), 'Geofence meldet weg)'), 'Geofence weg: sofort gegangen');

scenario('66. Alexa: abschließen = scharf, aufschließen (Sprach-PIN in Alexa) = unscharf (v1.9.2)');
$w = new World('2026-12-10 14:00:00', [], ['Mike']);
$lock = fn () => GetValue($w->alarm->_vid('AlexaSchloss'));
check($lock() === false && IPS_GetVariable($w->alarm->_vid('AlexaSchloss'))['VariableProfile'] === '~Lock', 'Schloss-Variable mit ~Lock (für die Alexa-Gerätesuche), unscharf = offen');
// tagsüber: Abwesend
$w->alarm->RequestAction('AlexaSchloss', true);
check($w->state() === 'Ausgangsverzögerung' && $lock() === true && str_contains($w->a('Protokoll'), 'Alexa: scharf schalten (Abwesend)'), 'tagsüber abschließen: Abwesend mit Ausgangsverzögerung');
Kernel::advance(120);
check($w->state() === 'Abwesend scharf' && $lock() === true, 'Abwesend scharf, Schloss zu');
$w->alarm->RequestAction('AlexaSchloss', false);
check($w->state() === 'Unscharf' && $lock() === false && str_contains($w->a('Protokoll'), 'Alexa: ausschalten (mit Sprach-PIN)'), 'aufschließen: unscharf');
// Ausschalten per Alexa verboten
$w->alarm->RequestAction('AlexaSchloss', true);
Kernel::advance(120);
$w->alarm->RequestAction('CfgAlexaDisarm', false);
$w->alarm->RequestAction('AlexaSchloss', false);
check($w->state() === 'Abwesend scharf' && $lock() === true && str_contains($w->a('Protokoll'), 'Ausschalten per Alexa ist abgeschaltet'), 'Ausschalten abgeschaltet: bleibt scharf, Schloss bleibt zu');
$w->alarm->RequestAction('CfgAlexaDisarm', true);
// App schaltet unscharf: Schloss folgt
$w->alarm->RequestAction('Modus', 0);
check($lock() === false, 'Schloss folgt dem Zustand (App unscharf)');
// Alarm: aufschließen quittiert
$w->alarm->RequestAction('AlexaSchloss', true);
Kernel::advance(120);
$w->open('Wohnzimmer');
check($w->state() === 'Alarm' && $lock() === true, 'Alarm, Schloss zu');
$w->alarm->RequestAction('AlexaSchloss', false);
check($w->state() === 'Unscharf' && $w->a('Alarm') === false, 'Alarm per Alexa (mit PIN) beendet');
$w->close('Wohnzimmer');
// nachts: Nacht (Mike zuhause)
$w = new World('2026-12-10 23:30:00', [], ['Mike']);
$w->alarm->RequestAction('AlexaSchloss', true);
Kernel::advance(5);
check($w->state() === 'Nacht scharf' && str_contains($w->a('Protokoll'), 'Alexa: scharf schalten (Nacht)'), 'in der Nachtzeit abschließen: Nacht scharf');
// fester Modus
$w->alarm->RequestAction('Modus', 0);
$w->alarm->RequestAction('CfgAlexaArmMode', 1);
$w->alarm->RequestAction('AlexaSchloss', true);
check($w->state() === 'Ausgangsverzögerung', 'Modus fest auf Abwesend: auch nachts Abwesend');

scenario('67. Eigener Geofence-WebHook: EgiGeoZone ruft die Anwesenheit direkt auf, alles im Protokoll (v1.9.3)');
function hook(World $w, array $post, array $get = [], ?string $user = 'geo', ?string $pw = 'geheim'): string
{
    $_SERVER['REQUEST_METHOD'] = 'POST';
    unset($_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW']);
    if ($user !== null) {
        $_SERVER['PHP_AUTH_USER'] = $user;
        $_SERVER['PHP_AUTH_PW'] = $pw;
    }
    $_POST = $post;
    $_GET = $get;
    ob_start();
    (fn () => $this->ProcessHookData())->call($w->pres);
    Kernel::flush();
    return (string) ob_get_clean();
}
$w = unifiWorld('2026-12-10 13:00:00', ['Mike']);
$wh = Kernel::createInstance(0, 'WebHook Control', '{015A6EB8-D6E5-4B93-B496-0D3F77AE9FE1}', ['Hooks' => json_encode([['Hook' => '/hook/egigeozone', 'TargetID' => 4711]])]);
$w->pres->ApplyChanges();
$hooks = json_decode(IPS_GetProperty($wh, 'Hooks'), true);
check(count($hooks) === 2 && $hooks[1] === ['Hook' => '/hook/alarmanlage-geo', 'TargetID' => $w->presId] && $hooks[0]['Hook'] === '/hook/egigeozone', 'WebHook /hook/alarmanlage-geo eingetragen, fremder Hook bleibt');
$w->pres->ApplyChanges();
check(count(json_decode(IPS_GetProperty($wh, 'Hooks'), true)) === 2, 'kein doppelter Eintrag');
$pl = fn () => $w->p('Protokoll');
$egi = fn (int $entry) => ['name' => 'Zuhause', 'id' => '1', 'device' => 'a1b2c3d4e5', 'entry' => (string) $entry, 'date' => '2026-12-10T13:00:00 0000', 'latitude' => '50.1', 'longitude' => '7.6'];
// ohne Benutzer/Passwort im Modul
$out = hook($w, $egi(0), ['person' => 'Mike']);
check(str_contains($pl(), 'Geofence-Aufruf abgelehnt: im Modul sind Benutzer/Passwort nicht eingetragen') && str_contains($pl(), 'device=a1b2c3d4e5'), 'ohne Zugangsdaten im Modul: abgelehnt, mit Inhalt im Protokoll');
$w->pres->_setProperty('GeoUser', 'geo');
$w->pres->_setProperty('GeoPassword', 'geheim');
$w->pres->ApplyChanges();
// falsches Passwort
hook($w, $egi(0), ['person' => 'Mike'], 'geo', 'falsch');
check(str_contains($pl(), 'Geofence-Aufruf abgelehnt: Benutzer „geo“ oder Passwort falsch'), 'falsches Passwort im Protokoll');
hook($w, $egi(0), ['person' => 'Mike'], null);
check(str_contains($pl(), 'abgelehnt: ohne Anmeldung'), 'ohne Anmeldung im Protokoll');
// nicht zuordenbar
hook($w, $egi(0));
check(str_contains($pl(), 'Geofence-Aufruf ohne Zuordnung (Gerät „a1b2c3d4e5“ keiner Person zugeordnet)'), 'unbekanntes Gerät: Geräte-ID steht im Protokoll');
hook($w, $egi(0), ['person' => 'Mieke']);
check(str_contains($pl(), 'Person „Mieke“ unbekannt'), 'falscher Name im Protokoll');
check(@IPS_GetObjectIDByIdent('U' . MAC['Mike'], $w->presId) === false, 'noch keine Umfeld-Variable');
// richtig: Mike verlässt die Zone (POST-Daten wie EgiGeoZone, Person in der Adresse)
$out = hook($w, $egi(0), ['person' => 'Mike']);
check(str_starts_with($out, 'OK: Mike nicht im Umfeld') && str_contains($pl(), 'Geofence-Aufruf Mike: Zone „Zuhause“ verlassen (POST name=Zuhause'), 'Zone verlassen erkannt (entry=0 im POST), Antwort sichtbar');
check($w->p('U' . MAC['Mike']) === false, 'Umfeld-Variable angelegt: nicht im Umfeld');
unifiOnline([]);
Kernel::advance(11 * 60);
check($w->p('P' . MAC['Mike']) === false && $w->state() !== 'Unscharf', 'WLAN weg + Zone verlassen: gegangen, Anlage wird scharf');
Kernel::advance(120);
// Betreten über event=enter in der Adresse (falls die App kein entry schickt)
$out = hook($w, ['name' => 'Zuhause', 'device' => 'a1b2c3d4e5'], ['person' => 'mike', 'event' => 'enter']);
check($w->p('U' . MAC['Mike']) === true && $w->p('AnkunftErwartet') === true && str_contains($pl(), 'Mike im Umfeld (Geofence betreten), Ankunft erwartet'), 'event=enter: im Umfeld, Ankunft erwartet');
check($w->state() === 'Abwesend scharf' && $w->p('P' . MAC['Mike']) === false, 'Geofence-Aufruf entschärft nichts');
$w->open('Haustür');
check(str_contains($w->a('Protokoll'), 'Mike im Umfeld: Wartezeit bis'), 'Haustür: Wartezeit gilt auch mit WebHook');
unifiOnline(['Mike']);
Kernel::advance(10);
check($w->state() === 'Unscharf', 'WLAN kommt: entschärft');
$w->close('Haustür');
// Zuordnung über Geräte-ID, Zone filtern, Richtung unklar
$persons = json_decode($w->pres->_getProperty('Persons'), true);
foreach ($persons as &$row) {
    if ($row['Name'] === 'Mike') {
        $row['GeoDevice'] = 'A1B2C3D4E5';
    }
}
unset($row);
$w->pres->_setProperty('Persons', json_encode($persons));
$w->pres->_setProperty('GeoZone', 'Zuhause');
$w->pres->ApplyChanges();
$out = hook($w, $egi(0));
check(str_starts_with($out, 'OK: Mike') && str_contains($pl(), 'Geofence-Aufruf Mike: Zone „Zuhause“ verlassen'), 'Zuordnung über Geräte-ID (ohne person=)');
hook($w, array_merge($egi(1), ['name' => 'Büro']));
check(str_contains($pl(), 'Zone „Büro“ ist nicht „Zuhause“, ignoriert') && $w->p('U' . MAC['Mike']) === false, 'andere Zone wird ignoriert');
hook($w, ['device' => 'a1b2c3d4e5', 'name' => 'Zuhause']);
check(str_contains($pl(), 'Betreten/Verlassen nicht erkannt'), 'ohne Richtung: Hinweis im Protokoll');
$w->pres->RequestAction('CfgLogWlan', false);
check(str_contains($pl(), 'Geo-Aufruf') && str_contains($pl(), 'Betreten/Verlassen nicht erkannt'), 'Aufrufe stehen auch ohne WLAN-Details im Protokoll');
// Geofence-Variable hat Vorrang
$geo = geofence($w, ['Mike']);
check($w->p('U' . MAC['Mike']) === true, 'eingetragene Variable hat Vorrang vor dem WebHook');
// Formular zeigt die Adresse
$form = json_encode(json_decode($w->pres->GetConfigurationForm(), true), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
check(str_contains($form, '/hook/alarmanlage-geo?person=NAME&event=enter') && !str_contains($form, '%HOOKURL%'), 'Formular zeigt die Hook-Adresse');
$cc = Kernel::createInstance(0, 'Connect', '{9486D575-BE8C-4ED8-B5B5-20930E26DE6F}');
$form = json_encode(json_decode($w->pres->GetConfigurationForm(), true), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
check(str_contains($form, 'https://abc123.ipmagic.de/hook/alarmanlage-geo?person=NAME&event=enter'), 'mit Connect: volle Adresse');
// Hook abschalten
$w->pres->_setProperty('GeoHookEnabled', false);
$w->pres->ApplyChanges();
check(count(json_decode(IPS_GetProperty($wh, 'Hooks'), true)) === 1, 'WebHook aus: wieder ausgetragen');

scenario('68. Meldewege je Art einstellbar: welcher Weg bei Alarm, welcher bei Hinweisen (v1.9.4)');
$w = new World('2026-12-10 12:00:00', ['UseTelegram' => true, 'TelegramToken' => '123:ABC', 'TelegramChatIDs' => '111', 'UsePushover' => true, 'PushoverToken' => 'tok', 'PushoverUser' => 'usr']);
$pushover = fn () => array_values(array_filter(Kernel::$http, fn ($h) => str_contains($h['url'], 'pushover')));
$info = fn () => $w->set($w->maint['Küche']['LOW_BAT'], true);
// Standard: alles wie bisher
Kernel::$http = [];
Kernel::$notifications = [];
$info();
check(count(Kernel::$notifications) === 1 && count(telegramTexts()) === 1 && count($pushover()) === 1, 'Standard: Hinweis an App, Telegram und Pushover (wie bisher)');
$w->set($w->maint['Küche']['LOW_BAT'], false);
// Hinweise nur noch per Telegram, Alarm nur App + Pushover
foreach (['CfgPushInfo' => false, 'CfgPushoverInfo' => false, 'CfgTelegramAlarm' => false] as $k => $v) {
    $w->alarm->RequestAction($k, $v);
}
Kernel::$http = [];
Kernel::$notifications = [];
$info();
check(count(Kernel::$notifications) === 0 && count($pushover()) === 0 && str_contains($w->a('Protokoll'), '„Störung Alarmanlage“ an Telegram:'), 'Hinweis nur per Telegram');
$w->set($w->maint['Küche']['LOW_BAT'], false);
Kernel::$http = [];
Kernel::$notifications = [];
$w->alarm->RequestAction('Modus', 2);
$w->open('Küche');
check($w->state() === 'Alarm', 'Alarm');
check($w->notified('ALARM') && str_contains($w->a('Protokoll'), '„ALARM“ an App, Pushover:'), 'Alarm per App und Pushover, nicht per Telegram');
$po = $pushover();
check(count($po) === 1 && str_contains($po[0]['options'][CURLOPT_POSTFIELDS], 'priority=2'), 'Alarm per Pushover mit Priorität 2');
$w->press();
$w->close('Küche');
$w->close('Wohnzimmer');
// Ohne Pushover (nicht eingerichtet): Alarm nur über die übrigen Wege, kein Fehler
$w->alarm->RequestAction('CfgUsePushover', false);
$w->alarm->RequestAction('CfgTelegramAlarm', true);
Kernel::$http = [];
Kernel::$notifications = [];
$w->alarm->RequestAction('Modus', 2);
$w->open('Wohnzimmer');
check($w->notified('ALARM') && count($pushover()) === 0 && str_contains($w->a('Protokoll'), '„ALARM“ an App, Telegram:'), 'ohne Pushover: Alarm per App und Telegram');
check(!str_contains($w->a('Protokoll'), 'keinen Meldeweg'), 'kein Fehler, solange ein Weg meldet');
$w->press();
$w->close('Küche');
$w->close('Wohnzimmer');
// Alle Wege bei Alarm aus: Fehler im Protokoll
$w->alarm->RequestAction('CfgPushAlarm', false);
$w->alarm->RequestAction('CfgTelegramAlarm', false);
Kernel::$notifications = [];
$w->alarm->RequestAction('Modus', 2);
$w->open('Küche');
check(!$w->notified('ALARM') && str_contains($w->a('Protokoll'), 'ging an keinen Meldeweg'), 'kein Weg bei Alarm: Störung im Protokoll');
check(count(array_filter(Kernel::$objects, fn ($o) => ($o['ident'] ?? '') === 'CfgPushoverInfo')) >= 1, 'Schalter gibt es als Variablen (App)');

// ================================================================ v1.9.5: Befunde aus der Prüfung vom 13.12.

scenario('69. Nacht-Zeitplan nach Zustand: Alarm ums Nachtende, Speichern um 23:00, Nachtende verstellt (v1.9.5, K1)');
$w = new World('2026-12-07 22:59:30');
Kernel::advance(60);
check($w->state() === 'Nacht scharf', 'Nacht scharf per Zeitplan');
Kernel::advance(7 * 3600 - 60 - 90); // 05:59
$w->open('Küche');
check($w->state() === 'Alarm', 'Alarm um 05:59');
Kernel::advance(200); // Alarmdauer endet nach 06:00
Kernel::advance(70);
check($w->state() === 'Unscharf' && str_contains($w->a('Protokoll'), 'Zeitplan: Nacht vorbei'), 'nach dem Alarm wird die Nacht nachträglich beendet: unscharf');
$w->press();
$w = new World('2026-12-07 22:59:50');
Kernel::advance(15);
$w->alarm->ApplyChanges(); // "Änderungen übernehmen" um 23:00:05
Kernel::flush();
Kernel::advance(120);
check($w->state() === 'Nacht scharf', 'Speichern in der Minute des Nachtbeginns verschluckt das Scharfschalten nicht mehr');
$w->alarm->RequestAction('CfgNightEnd', '23:01');
Kernel::flush();
Kernel::advance(70);
check($w->state() === 'Unscharf', 'Nachtende nachts vorverlegt: Zeitplan-Nacht wird beendet');
$w = new World('2026-12-08 10:00:00');
$w->alarm->RequestAction('Modus', 2);
Kernel::flush();
Kernel::advance(600);
check($w->state() === 'Nacht scharf', 'tagsüber von Hand Nacht: bleibt (wie bisher)');
$w = new World('2026-12-07 22:30:00');
$w->alarm->RequestAction('Modus', 2);
Kernel::flush();
Kernel::advance(8 * 3600);
check($w->state() === 'Unscharf', 'abends von Hand Nacht vor 23:00: morgens trotzdem unscharf (wie bisher)');

scenario('70. Alarmanruf startet vor den Mitteilungen, kurze Timeouts (v1.9.5, K2)');
\VoipSim::reset();
$w = callWorld();
$w->alarm->_setProperty('UseTelegram', true);
$w->alarm->_setProperty('TelegramToken', '123:ABC');
$w->alarm->_setProperty('TelegramChatIDs', '111');
$w->alarm->ApplyChanges();
Kernel::advance(3 * 3600);
Kernel::$http = [];
$w->open('Wohnzimmer');
$log = $w->a('Protokoll');
// Protokoll: neueste zuerst
check(strpos($log, '„ALARM“ an') !== false && strpos($log, '„ALARM“ an') < strpos($log, 'Alarmanruf gestartet'), 'erst Anruf gestartet, dann Mitteilungen verschickt');
$t = telegramTexts();
check(count($t) >= 1 && ($t[0]['options'][CURLOPT_CONNECTTIMEOUT] ?? 0) === 3 && ($t[0]['options'][CURLOPT_TIMEOUT] ?? 0) === 8, 'Mitteilungen mit 3 s Verbindungs- und 8 s Gesamt-Timeout');
$w->press();
check(!($w->alarm->_getAttribute('CallJob') !== '{}'), 'Quittieren beendet die Anrufkette');

scenario('71. Sperre gegen gleichzeitige Abläufe (v1.9.5, K3)');
$w = new World('2026-12-07 12:00:00');
$key = 'Alarmanlage.Zustand.' . $w->alarmId;
Kernel::$semaphores[$key] = true; // ein anderer Ablauf hält die Sperre und hängt
$w->alarm->RequestAction('Modus', 2);
$w->open('Küche');
check($w->state() === 'Alarm' && in_array('LOG Sperre Zustand nach 20 s nicht frei, Ablauf läuft trotzdem weiter', Kernel::$log, true), 'Sperre belegt: Alarm kommt trotzdem, Warnung im Meldungen-Log');
unset(Kernel::$semaphores[$key]);
$w->press();
check(count(Kernel::$semaphores) === 0, 'alle Sperren wieder frei');
// Taste 1 und Anruftakt: Bestätigung bleibt bestätigt
\VoipSim::reset();
$w = callWorld();
Kernel::advance(3 * 3600);
\VoipSim::$answer['01711234567'] = true;
$w->open('Wohnzimmer');
Kernel::advance(3);
$w->alarm->VoIPEvent('DTMF', 1, '1');
Kernel::advance(5);
check($w->alarm->_getAttribute('CallJob') === '{}' && count(\VoipSim::$dialed) === 1, 'nach Taste 1 bleibt die Kette beendet');

scenario('72. Neustart während Ausgangsverzögerung, Eingangsverzögerung und Alarm (v1.9.5, K4)');
$w = new World('2026-12-07 12:00:00', [], []);
$w->alarm->RequestAction('Modus', 1);
Kernel::flush();
Kernel::advance(20);
$restart = function (World $w) {
    $w->alarm->Create(); // Symcon-Start: Timer stehen wieder auf 0
    $w->alarm->ApplyChanges();
    Kernel::flush();
};
$restart($w);
check($w->state() === 'Ausgangsverzögerung' && $w->alarm->_timer('ExitDone')['interval'] === 40000, 'nach Neustart läuft die Ausgangsverzögerung mit Restzeit 40 s weiter');
Kernel::advance(41);
check($w->state() === 'Abwesend scharf', 'danach Abwesend scharf');
$w->open('Haustür');
Kernel::advance(10);
$restart($w);
check($w->state() === 'Eingangsverzögerung' && $w->alarm->_timer('EntryDone')['interval'] === 20000, 'Eingangsverzögerung läuft mit Restzeit weiter');
Kernel::advance(21);
check($w->state() === 'Alarm', 'Alarm nach Ablauf');
Kernel::advance(60);
$w->alarm->Create();
Kernel::advance(300); // Symcon war 5 min aus
$w->alarm->ApplyChanges();
Kernel::flush();
check($w->state() === 'Abwesend scharf' && $w->a('Alarm') === false, 'Alarmdauer während des Neustarts abgelaufen: Alarm aus, wieder Abwesend scharf');

scenario('73. Warnungen in Telegram mit Ton, Hinweise lautlos (v1.9.5, M1)');
$w = new World('2026-12-07 12:00:00', ['UseTelegram' => true, 'TelegramToken' => '123:ABC', 'TelegramChatIDs' => '111'], []);
Kernel::$http = [];
$w->alarm->RequestAction('Modus', 1);
Kernel::advance(61);
$w->open('Haustür');
$silent = fn (string $needle) => array_values(array_map(fn ($h) => str_contains($h['options'][CURLOPT_POSTFIELDS], 'disable_notification=true'), array_filter(telegramTexts(), fn ($h) => str_contains(urldecode($h['options'][CURLOPT_POSTFIELDS]), $needle))));
check($silent('Haustür geöffnet') === [false], 'Eingangsverzögerung mit Ton');
check($silent('Alarmanlage scharf') === [true], 'Hinweis „scharf“ lautlos');
$w->press();

scenario('74. Taster entschärft nur mit Handy im WLAN bzw. nur nachts (v1.9.5, M2)');
$w = new World('2026-12-07 12:00:00', ['ButtonDisarmMode' => 1], []);
$w->alarm->RequestAction('Modus', 1);
Kernel::advance(61);
$w->open('Haustür');
$w->press();
check($w->state() === 'Eingangsverzögerung' && $w->notified('Taster abgelehnt'), 'Modus 1, kein Handy im WLAN: Taster entschärft nicht');
$w->set($w->button, false);
Kernel::$fritzActive[MAC['Mike']] = true; // Handy verbindet sich gerade, aktive Abfrage findet es
$w->press();
check($w->state() === 'Unscharf', 'mit Handy im WLAN: entschärft');
$w = new World('2026-12-07 22:59:30', ['ButtonDisarmMode' => 2], ['Mike']);
Kernel::advance(60);
$w->press();
check($w->state() === 'Nacht scharf', 'Modus 2: Nacht scharf bleibt beim Tastendruck');
$w->set($w->button, false);
Kernel::$fritzActive[MAC['Mike']] = false;
$w->phone('Mike', false);
$w->open('Haustür');
$w->press();
check($w->state() === 'Nacht scharf' && str_contains($w->a('Protokoll'), 'Eingang quittiert'), 'Modus 2: nachts Haustür freigeben geht');
$w = new World('2026-12-07 12:00:00', [], []);
$w->alarm->RequestAction('Modus', 1);
Kernel::advance(61);
$w->open('Haustür');
$w->press();
check($w->state() === 'Unscharf', 'Standard (0): Taster entschärft wie bisher');

scenario('75. Gastmodus sperrt auf Wunsch auch den Nacht-Zeitplan (v1.9.5, M3)');
$w = new World('2026-12-07 22:58:00');
$w->alarm->RequestAction('Gastmodus', true);
Kernel::advance(180);
check($w->state() === 'Nacht scharf', 'Standard: Nacht wird trotz Gastmodus scharf (wie bisher)');
$w = new World('2026-12-07 22:58:00', ['GuestBlocksNight' => true]);
$w->alarm->RequestAction('Gastmodus', true);
Kernel::advance(180);
check($w->state() === 'Unscharf' && str_contains($w->a('Protokoll'), 'Gastmodus an, nicht scharf'), 'mit Schalter: Gastmodus sperrt den Nacht-Zeitplan');

scenario('76. Klingel überschreibt die Alarm-Bilderserie nicht mehr (v1.9.5, M4)');
$w = cameraWorld('2026-12-07 12:00:00', ['Count' => 4, 'Interval' => 5, 'BellCount' => 2, 'BellInterval' => 2]);
Kernel::$httpReplies = ['http://192.168.178.50/' => [200, JPEG]];
$w->alarm->RequestAction('Modus', 2);
Kernel::$http = [];
$w->open('Küche');
Kernel::advance(2);
$w->cam->DoorbellText('Klingel Mike');
Kernel::advance(40);
$captions = array_map(fn ($h) => $h['options'][CURLOPT_POSTFIELDS]['caption'], array_values(array_filter(telegramPhotos(), fn ($h) => $h['options'][CURLOPT_POSTFIELDS]['chat_id'] === '111')));
check(count($captions) === 6 && str_contains($captions[3], '(4/4)') && str_starts_with($captions[4], 'Klingel Mike (1/2)'), 'erst alle 4 Alarmbilder, dann die 2 Klingelbilder');
$w->press();

scenario('77. Geofence-WebHook: Sperre nach Fehlversuchen, Wartezeit begrenzt (v1.9.5, M5)');
$w = unifiWorld('2026-12-10 13:00:00', ['Mike']);
Kernel::createInstance(0, 'WebHook Control', '{015A6EB8-D6E5-4B93-B496-0D3F77AE9FE1}', ['Hooks' => '[]']);
$w->pres->_setProperty('GeoUser', 'geo');
$w->pres->_setProperty('GeoPassword', 'geheim');
$w->pres->ApplyChanges();
for ($i = 0; $i < 5; $i++) {
    hook($w, ['entry' => '1'], ['person' => 'Mike'], 'geo', 'falsch' . $i);
}
$pl = $w->p('Protokoll');
check(substr_count($pl, 'Geofence-Aufruf abgelehnt') === 2 && str_contains($pl, 'WebHook 15 min gesperrt'), 'nur die ersten 2 Fehlversuche einzeln, nach 5 gesperrt');
$out = hook($w, ['entry' => '0'], ['person' => 'Mike']);
check(str_contains($out, 'Zu viele Fehlversuche'), 'gesperrt: auch richtige Anmeldung wird 15 min abgewiesen');
Kernel::advance(901);
$out = hook($w, ['entry' => '0'], ['person' => 'Mike']);
check(str_starts_with($out, 'OK'), 'nach 15 min geht es wieder');
$w->pres->RequestAction('CfgZoneArrivalWait', 30);
check($w->pres->_value('CfgZoneArrivalWait') === 10, 'Wartezeit im Umfeld höchstens 10 min');

scenario('78. Wartungskanäle gemerkt, Internet überwacht, Funkstörung nur einmal pro Stunde gemeldet (v1.9.5, M6/M7)');
$w = new World('2026-12-07 12:00:00');
$map = json_decode($w->alarm->_getAttribute('MaintMap'), true);
check(count($map) === 5 && count($map[(string) $w->sensor['Küche']]) === 3, 'Wartungsvariablen je Melder einmal gesucht und gemerkt');
Kernel::$httpReplies = ['https://api.telegram.org' => [0, '']];
Kernel::advance(5 * 60);
check(str_contains($w->a('StoerungText'), 'Internet nicht erreichbar') && $w->notified('Internet nicht erreichbar'), 'Internet weg: Störung nach zwei Fehlversuchen');
Kernel::$httpReplies = [];
Kernel::advance(3 * 60);
check(!str_contains($w->a('StoerungText'), 'Internet'), 'Internet wieder da: Störung behoben');
Kernel::$notifications = [];
for ($i = 0; $i < 3; $i++) {
    $w->set($w->maint['Wohnzimmer']['UNREACH'], true);
    $w->set($w->maint['Wohnzimmer']['UNREACH'], false);
}
check(count(array_filter(Kernel::$notifications, fn ($n) => str_contains($n, 'Nicht erreichbar'))) === 1, 'flatternde Funkverbindung: nur eine Mitteilung');

scenario('79. Kleinigkeiten: Sabotage gesperrt angezeigt, Zielnummern, Bilddateien, Kamera aus, Musiktest (v1.9.5, C2-C6)');
$w = new World('2026-12-07 12:00:00', ['MaxFalseTriggers' => 1]);
$w->alarm->RequestAction('Modus', 2);
Kernel::flush();
$w->set($w->maint['Küche']['SABOTAGE'], true);
Kernel::advance(181); // Alarmdauer vorbei, wieder Nacht scharf
$w->set($w->maint['Küche']['SABOTAGE'], false);
$w->set($w->maint['Küche']['SABOTAGE'], true);
check(str_contains($w->a('GesperrteMelder'), 'Sabotage Küche'), 'gesperrter Sabotage-Melder steht in „Gesperrte Melder“: ' . $w->a('GesperrteMelder'));
$w->alarm->RequestAction('CfgCallNumbers', 'Mike2 0171 1234567, 0160 7654321, Oma: 02602 12345');
$numbers = (fn () => $this->CallNumbers())->call($w->alarm);
check($numbers === [['name' => 'Mike2', 'number' => '01711234567'], ['name' => '01607654321', 'number' => '01607654321'], ['name' => 'Oma', 'number' => '0260212345']], 'Name mit Ziffer und Nummer mit Leerzeichen richtig getrennt');
$dir = sys_get_temp_dir() . '/alarm-archiv-c4-' . getmypid();
$w = cameraWorld('2026-12-08 23:59:58', ['ArchiveEnabled' => true, 'ArchiveDir' => $dir, 'ArchiveCount' => 2, 'ArchiveInterval' => 3]);
Kernel::$httpReplies = ['http://192.168.178.50/' => [200, JPEG]];
$w->open('Haustür');
Kernel::advance(6);
check(count(glob($dir . '/2026-12-08/*.jpg')) === 2 && !is_dir($dir . '/2026-12-09'), 'Serie über Mitternacht bleibt im Tagesordner ihres Beginns');
(fn () => $this->SaveImage('door', JPEG, \strtotime('2026-12-08 23:59:58'), 1))->call($w->cam);
check(count(glob($dir . '/2026-12-08/*.jpg')) === 3, 'gleicher Dateiname: kein Überschreiben (Haustuer_…_1-2.jpg)');
$w->close('Haustür');
Kernel::advance(40);
$w->open('Haustür');
$w->cam->RequestAction('Aktiv', false);
$before = count(glob($dir . '/2026-12-09/*.jpg'));
Kernel::advance(10);
check(count(glob($dir . '/2026-12-09/*.jpg')) === $before, 'Kamera aus stoppt auch die laufende Ablage');
$w = new World('2026-12-07 12:00:00');
$wz = echoDevice('Echo Wohnzimmer', 30);
$w->sim->_setProperty('EchoDevices', json_encode([['Name' => '', 'InstanceID' => $wz, 'Music' => true, 'Bark' => false]]));
$w->sim->_setProperty('MusicValue', 'SWR3');
$w->sim->ApplyChanges();
$t0 = Kernel::$now;
ob_start();
$w->sim->TestMusic();
ob_end_clean();
check(Kernel::$now === $t0 && count(echoCalls('Pause')) === 0, 'Musiktest kehrt sofort zurück');
Kernel::advance(31);
check(count(echoCalls('Pause')) === 1, 'nach 30 s stoppt die Musik per Timer');

scenario('80. Speichern ohne Änderung verschiebt keine Variablen (v1.9.5, C7)');
$w = new World('2026-12-07 12:00:00');
$moves = Kernel::$moves;
$w->alarm->ApplyChanges();
$w->alarm->_setProperty('EntryDelay', 40);
$w->alarm->ApplyChanges();
check(Kernel::$moves === $moves && $w->a('CfgEntryDelay') === 40, 'kein Hin- und Herschieben, Formularwert trotzdem übernommen');
$w->alarm->_setProperty('ShowSettings', false);
$w->alarm->ApplyChanges();
check(Kernel::$objects[IPS_GetObjectIDByIdent('OrdnerEinstellungen', $w->alarmId)]['hidden'] === true, 'Darstellung geändert: Ordner werden neu eingerichtet');
check(count(array_filter(Kernel::$log, fn ($l) => str_starts_with($l, 'SEMAPHORE'))) === 0, 'in allen Szenarien wurde keine Sperre doppelt betreten');


// ---------------------------------------------------------------- v1.9.6 Zwei Wohnungen
/** Zweite Wohnung "Keller" zur Welt: eigene Anwesenheit (Mutter, Vater), Kellertür, Hinweislicht, Alarmzentrale. */
final class Keller
{
    public int $catId;
    public int $presId;
    public Anwesenheit $pres;
    public int $alarmId;
    public Alarmzentrale $alarm;
    public int $door;
    public int $hint;

    public function __construct(World $w, array $alarmProps = [], array $persons = ['Mutter' => [true, true], 'Vater' => [true, true]])
    {
        $this->catId = IPS_CreateCategory();
        IPS_SetName($this->catId, 'Keller');
        $ch = Kernel::createInstance(0, 'Kellertür Kontakt', '{HM-DEVICE}', ['Address' => 'KELLER01:1']);
        $this->door = Kernel::createVariable($ch, 'STATE', 'Status', VARIABLETYPE_INTEGER, 0);
        $this->hint = Kernel::createVariable(0, '', 'Licht Flur KG', VARIABLETYPE_BOOLEAN, false, '', true);
        $this->presId = Kernel::createInstance($this->catId, 'Anwesenheit Keller', '{688A72E7-3376-4949-9015-9C6B933466FC}');
        $this->pres = new Anwesenheit($this->presId);
        $this->pres->Create();
        $rows = [];
        foreach ($persons as $name => [$counts, $operate]) {
            $rows[] = ['Name' => $name, 'MAC' => implode(':', str_split(MAC[$name], 2)), 'CountsPresence' => $counts, 'MayOperate' => $operate];
        }
        $this->pres->_setProperty('HostInstance', $w->fritz);
        $this->pres->_setProperty('Persons', json_encode($rows));
        $this->pres->_setProperty('MaxDataAge', 0);
        $this->pres->ApplyChanges();
        $this->alarmId = Kernel::createInstance($this->catId, 'Alarmzentrale', '{C84C57CF-6DD8-43D0-9B4E-DDB2B2D12434}');
        $this->alarm = new Alarmzentrale($this->alarmId);
        $this->alarm->Create();
        $props = array_merge([
            'PresenceInstance' => $this->presId,
            'Sensors'          => json_encode([['Name' => 'Kellertür', 'VariableID' => $this->door, 'Type' => 1, 'Away' => true, 'Night' => true, 'Delayed' => true, 'ShutterID' => 0]]),
            'HintLight'        => $this->hint,
            'PushInstance'     => Kernel::createInstance(0, 'Kachel-Visualisierung KG', '{VISU}')
        ], $alarmProps);
        foreach ($props as $k => $v) {
            $this->alarm->_setProperty($k, $v);
        }
        $this->alarm->ApplyChanges();
        Kernel::flush();
    }

    public function a(string $ident) { return $this->alarm->_value($ident); }
    public function state(): string { return S[$this->a('Zustand')]; }
}

scenario('81. Zwei Wohnungen: getrennte Zustände, Wohnungsname in Mitteilungen (v1.9.6)');
$w = new World('2026-12-18 10:00:00', ['NightAuto' => false, 'AutoArmAway' => false, 'SuppressIfPresent' => false, 'MessageLabel' => 'Erdgeschoss']);
$w->pres->_setProperty('Persons', json_encode(array_map(fn ($n) => ['Name' => $n, 'MAC' => implode(':', str_split(MAC[$n], 2)), 'CountsPresence' => true, 'MayOperate' => true], ['Mike', 'Frau', 'Sohn'])));
$w->pres->ApplyChanges();
check($w->alarm->GetLabel() === '', 'nur eine Alarmzentrale: kein Name vorangestellt (automatisch)');
$k = new Keller($w, ['NightAuto' => false, 'AutoArmAway' => false, 'SuppressIfPresent' => false]);
check($k->alarm->GetLabel() === 'Keller', 'Instanz heißt "Alarmzentrale": Name kommt von der Kategorie darüber (Keller)');
check($w->alarm->GetLabel() === 'Erdgeschoss', 'zweite Alarmzentrale da: Erdgeschoss wird vorangestellt');
$w->alarm->RequestAction('T_Watchdog', 0);
$k->alarm->RequestAction('T_Watchdog', 0);
check($w->a('Stoerung') === false && $k->a('Stoerung') === false, 'eigene Melder, Hinweislicht und Anwesenheit: keine Störung');
Kernel::$notifications = [];
$k->alarm->RequestAction('Modus', 1);
Kernel::advance(61);
check($k->state() === 'Abwesend scharf' && $w->state() === 'Unscharf', 'Keller scharf, Erdgeschoss bleibt unscharf');
check($w->notified('Keller: Alarmanlage scharf') && !$w->notified('Erdgeschoss: Alarmanlage scharf'), 'Push: „Keller: Alarmanlage scharf“');
Kernel::$notifications = [];
$w->open('Haustür');
check($w->state() === 'Unscharf' && $k->state() === 'Abwesend scharf' && count(Kernel::$notifications) === 0, 'Haustür EG auf: Keller merkt nichts');
$w->close('Haustür');
$w->set($k->door, 1);
check($k->state() === 'Eingangsverzögerung' && $w->state() === 'Unscharf', 'Kellertür: Eingangsverzögerung nur im Keller');
check($w->v($k->hint) === true && $w->v($w->hint) === false, 'nur das Hinweislicht im Keller blinkt');
Kernel::advance(31);
check($k->state() === 'Alarm' && $k->a('Alarm') === true && $w->a('Alarm') === false, 'Alarm nur im Keller');
check($w->notified('Keller: ALARM'), 'Alarm-Push mit Wohnung: „Keller: ALARM“');
$k->alarm->RequestAction('Quittieren', 1);
check($k->state() === 'Unscharf', 'Quittieren im Keller entschärft den Keller');
$w->alarm->_setProperty('MessageLabelMode', 2);
$w->alarm->ApplyChanges();
Kernel::$notifications = [];
$w->alarm->TestNotification();
check($w->notified('TEST Alarmanlage') && !$w->notified('Erdgeschoss:'), 'Einstellung "Nie": ohne Wohnung');
$w->alarm->_setProperty('MessageLabelMode', 1);
$w->alarm->_setProperty('MessageLabel', '');
$w->alarm->ApplyChanges();
check($w->alarm->GetLabel() === 'Alarmzentrale', 'Einstellung "Immer", ohne eigenen Namen: Instanzname');
$w->alarm->_setProperty('MessageLabelMode', 0);
$w->alarm->_setProperty('MessageLabel', 'Erdgeschoss');
$w->alarm->ApplyChanges();

scenario('82. Zwei Wohnungen: Ansagen getrennt oder gemeinsam auf demselben Echo (v1.9.6)');
$w = new World('2026-12-18 10:00:00', ['NightAuto' => false, 'AutoArmAway' => false, 'SuppressIfPresent' => false, 'MessageLabel' => 'Erdgeschoss']);
$k = new Keller($w, ['NightAuto' => false, 'AutoArmAway' => false, 'SuppressIfPresent' => false]);
$eg = echoDevice('Echo EG', 30);
$kg = echoDevice('Echo KG', 25);
$w->alarm->_setProperty('AnnounceDevices', json_encode([['Name' => 'EG', 'InstanceID' => $eg]]));
$w->alarm->ApplyChanges();
$k->alarm->_setProperty('AnnounceDevices', json_encode([['Name' => 'KG', 'InstanceID' => $kg]]));
$k->alarm->ApplyChanges();
$k->alarm->RequestAction('Modus', 1);
check(count(echoCalls('TextToSpeech(' . $kg . ', Alarmanlage Abwesend wird in 60 Sekunden scharf.)')) === 1, 'getrennte Echos: Ansage ohne Wohnung, nur auf dem Echo im Keller');
check(count(echoCalls('TextToSpeech(' . $eg)) === 0, 'Echo im Erdgeschoss bleibt still');
$k->alarm->RequestAction('Modus', 0);
Kernel::advance(30);
// Gemeinsame Ansage: beide tragen auch den Echo EG ein
$k->alarm->_setProperty('AnnounceDevices', json_encode([['Name' => 'KG', 'InstanceID' => $kg], ['Name' => 'EG', 'InstanceID' => $eg]]));
$k->alarm->ApplyChanges();
Kernel::$echo = [];
$k->alarm->RequestAction('Modus', 1);
check(count(echoCalls('TextToSpeech(' . $eg . ', Keller: Alarmanlage Abwesend wird in 60 Sekunden scharf.)')) === 1 && count(echoCalls('TextToSpeech(' . $kg . ', Keller: Alarmanlage')) === 1, 'gemeinsamer Echo: Ansage auf beiden Echos mit „Keller:“');
check(echoVolume($eg) === 40, 'Echo EG kurz auf Ansagelautstärke');
$w->alarm->RequestAction('Modus', 1);
check(count(echoCalls('TextToSpeech(' . $eg . ', Erdgeschoss: Alarmanlage Abwesend wird')) === 1, 'Erdgeschoss sagt auf dem gemeinsamen Echo „Erdgeschoss:“ an');
check(count(array_filter(Kernel::$log, fn ($l) => str_contains($l, 'spricht noch, warte'))) === 1, 'zweite Wohnung wartet, bis der Echo die erste Ansage gesprochen hat');
Kernel::advance(40);
check(echoVolume($eg) === 30, 'Lautstärke danach wieder auf 30 % (nicht auf der Ansagelautstärke hängen geblieben)');
check(echoVolume($kg) === 25, 'Echo im Keller wieder auf 25 %');
// Platzhalter {wohnung}
$k->alarm->RequestAction('CfgTextDisarmed', 'Alarmanlage {wohnung} ist aus.');
$k->alarm->RequestAction('Modus', 0);
check(count(echoCalls('TextToSpeech(' . $eg . ', Alarmanlage Keller ist aus.)')) === 1, 'Platzhalter {wohnung} im Text: kein doppelter Name');

scenario('83. Zwei Wohnungen: Klingel, Kamera, Geofence-Adresse und Personen in beiden Listen (v1.9.6)');
$w = cameraWorld('2026-12-18 10:00:00', ['SnapshotURL' => 'http://192.168.178.50/snapshot.jpg', 'TelegramChatIDs' => '111']);
$w->alarm->_setProperty('MessageLabel', 'Erdgeschoss');
$w->alarm->ApplyChanges();
Kernel::$httpReplies = ['http://192.168.178.50/' => [200, JPEG]];
$k = new Keller($w);
$voipEG = Kernel::createInstance(0, 'VoIP EG', '{VOIP}');
$socket = Kernel::createInstance(0, 'Client Socket', '{3CFF0FD9-E306-41DB-9B5A-9D06D38576C3}', ['Host' => '192.168.2.99', 'Port' => 1012, 'Open' => true]);
$bellEG = new Klingel($eId = Kernel::createInstance(0, 'Klingel EG', '{CD23C559-729E-44C1-A6DB-2C69C34EEE19}'));
Kernel::$objects[$eId]['parentIO'] = $socket;
$bellEG->Create();
$bellEG->_setProperty('VoIPInstance', $voipEG);
$bellEG->_setProperty('CameraInstance', $w->cam->_id());
$bellEG->_setProperty('TextScript', 'Klingel Mike, {zeit}');
$bellEG->ApplyChanges();
$bellKG = new Klingel($kId = Kernel::createInstance(0, 'Klingel KG', '{CD23C559-729E-44C1-A6DB-2C69C34EEE19}'));
Kernel::$objects[$kId]['parentIO'] = $socket;
$bellKG->Create();
$bellKG->_setProperty('Number', '026029924991');
$bellKG->_setProperty('AlarmInstance', $k->alarmId);
$bellKG->_setProperty('TextMonitor', 'Klingel Eltern, {zeit}');
$bellKG->ApplyChanges();
check($bellEG->_status() === 102 && $bellKG->_status() === 102, 'Klingel EG nur mit VoIP-Instanz ist eingerichtet (kein Fehler 104)');
Kernel::$http = [];
foreach ([$eId, $kId] as $id) {
    AKLG_VoIPRing($id, $voipEG);
}
Kernel::advance(1);
check($bellEG->_value('Klingel') === true && $bellKG->_value('Klingel') === false, 'Anruf auf der VoIP-Instanz EG: nur die Klingel EG meldet');
check(str_contains($w->a('Protokoll'), 'Klingel Mike') && !str_contains($k->a('Protokoll'), 'Klingel Mike'), 'Klingeln EG steht nur im Protokoll EG');
$photos = telegramPhotos();
check(count($photos) > 0 && str_starts_with((string) $photos[0]['options'][CURLOPT_POSTFIELDS]['caption'], 'Erdgeschoss: Klingel Mike'), 'Kamerabild mit „Erdgeschoss: Klingel Mike“');
Kernel::advance(40);
$bellKG->ReceiveData(json_encode(['DataID' => '{018EF6B5-AB94-40C6-AA53-46943E824ACF}', 'Buffer' => "18.12.26 10:01:00;CALL;0;12;026029924991;026026867572;SIP1;\r\n"]));
check($bellKG->_value('Klingel') === true && str_contains($k->a('Protokoll'), 'Klingel Eltern') && !str_contains($w->a('Protokoll'), 'Klingel Eltern'), 'Taste Eltern (Anrufmonitor): nur Klingel KG, nur Protokoll Keller');
// Kamerabilder bei Alarm mit Wohnung
Kernel::$http = [];
$w->alarm->RequestAction('Modus', 2);
$w->open('Küche');
Kernel::advance(10);
$photos = telegramPhotos();
check(count($photos) > 0 && str_starts_with((string) $photos[0]['options'][CURLOPT_POSTFIELDS]['caption'], 'Erdgeschoss: '), 'Alarmbild mit „Erdgeschoss:“ in der Bildunterschrift');
$w->press();
// Geofence-Adresse: zweite Anwesenheit bekommt eine eigene
$wh = Kernel::createInstance(0, 'WebHook Control', '{015A6EB8-D6E5-4B93-B496-0D3F77AE9FE1}', ['Hooks' => '[]']);
$w->pres->ApplyChanges();
$k->pres->ApplyChanges();
$hooks = json_decode(IPS_GetProperty($wh, 'Hooks'), true);
check(count($hooks) === 2 && $hooks[0] === ['Hook' => '/hook/alarmanlage-geo', 'TargetID' => $w->presId] && $hooks[1] === ['Hook' => '/hook/alarmanlage-geo-' . $k->presId, 'TargetID' => $k->presId], 'Geofence: Keller bekommt automatisch /hook/alarmanlage-geo-' . $k->presId);
check(str_contains(json_encode(json_decode((string) $k->pres->GetConfigurationForm(), true), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), '/hook/alarmanlage-geo-' . $k->presId), 'Formular zeigt die Adresse der zweiten Wohnung');
$k->pres->ApplyChanges();
check(count(json_decode(IPS_GetProperty($wh, 'Hooks'), true)) === 2, 'erneutes Speichern: kein doppelter Eintrag');
// Mutter/Vater stehen in der Welt auch in der EG-Anwesenheit, beide "darf bedienen"
check(str_contains($k->pres->_value('Protokoll'), 'Vater steht in dieser Anwesenheit') && str_contains($k->pres->_value('Protokoll'), 'blockiert dann in beiden Wohnungen'), 'Person in beiden Wohnungen mit „darf bedienen“: Hinweis im Protokoll');
// Echo-Lautstärke: Alarmzentrale und Simulation teilen sich einen Echo
check(count(array_filter(Kernel::$log, fn ($l) => str_starts_with($l, 'SEMAPHORE'))) === 0, 'keine Sperre doppelt betreten');

scenario('84. Türfreigabe für Gäste aus der anderen Wohnung, Anlage bleibt scharf (v1.9.7)');
$guestRows = function (array $extra = []) {
    $rows = [];
    foreach (MAC as $n => $mac) {
        $guest = in_array($n, ['Mutter', 'Vater'], true);
        // Gäste absichtlich mit "darf bedienen" und "zählt": "Nur Türfreigabe" muss beides übersteuern.
        $rows[] = ['Name' => $n, 'MAC' => implode(':', str_split($mac, 2)), 'CountsPresence' => true, 'MayOperate' => true, 'DoorOnly' => $guest];
    }
    return json_encode($rows);
};
$w = new World('2026-12-18 10:00:00', ['NightAuto' => false], ['Mike', 'Mutter', 'Vater']);
$w->pres->_setProperty('Persons', $guestRows());
$w->pres->ApplyChanges();
$k = new Keller($w, ['NightAuto' => false, 'AutoArmAway' => false]);
$k->pres->ApplyChanges();
check(!str_contains($k->pres->_value('Protokoll'), 'Vater steht auch in') && !str_contains($w->pres->_value('Protokoll'), 'Mutter steht auch in'), 'Gast in der anderen Wohnung: kein Hinweis „steht auch in“');
$list = json_decode($w->pres->GetPersons(), true);
$mother = array_values(array_filter($list, fn ($p) => $p['name'] === 'Mutter'))[0];
check($mother['doorOnly'] === true && $mother['counts'] === false && $mother['mayOperate'] === false, 'Nur Türfreigabe übersteuert „zählt“ und „darf bedienen“');
check($w->p('AnzahlZuhause') === 1, 'nur Mike zählt (Gäste im WLAN zählen nicht)');
$w->phone('Mike', false);
Kernel::advance(11 * 60);
check($w->p('Anwesend') === false && $w->p('BerechtigtImWLAN') === false, 'Mike weg: niemand zuhause, Gäste-Handys blockieren nichts');
Kernel::advance(61);
check($w->state() === 'Abwesend scharf' && $w->a('Abwesend') === true, 'automatisch Abwesend scharf, obwohl Mutter und Vater im WLAN sind');
// Paket: Mutter ist schon lange zuhause (kein neues Ankommen) -> Standard: Haustür startet die Eingangsverzögerung
$w->open('Haustür');
check($w->state() === 'Eingangsverzögerung', 'Gast lange im WLAN, Standard: Eingangsverzögerung läuft (Dauer-WLAN gibt nicht frei)');
Kernel::$notifications = [];
$w->alarm->RequestAction('TuerFreigabe', 1);
check($w->state() === 'Abwesend scharf' && $w->a('Abwesend') === true && $w->a('Alarm') === false, 'Knopf „Haustür freigeben“: Eingangsverzögerung beendet, Abwesend bleibt, Ausgang Abwesend bleibt an');
check(str_contains($w->a('Protokoll'), 'Türfreigabe (App, Gast im WLAN: Mutter, Vater): Eingangsverzögerung beendet') && $w->v($w->hint) === false, 'Protokoll nennt die Gäste im WLAN, Hinweislicht aus');
check($w->notified('Anlage bleibt scharf') && !$w->notified('unscharf'), 'Mitteilung: Anlage bleibt scharf');
Kernel::advance(40);
check($w->state() === 'Abwesend scharf' && $w->a('Alarm') === false, 'kein Alarm nach Ablauf der Eingangsverzögerung');
$w->close('Haustür');
Kernel::advance(60);
$w->open('Haustür');
check($w->state() === 'Abwesend scharf' && str_contains($w->a('Protokoll'), 'Haustür geöffnet: Türfreigabe bis'), 'Haustür innerhalb der Freigabezeit erneut auf (Gast geht wieder): kein Countdown');
$w->close('Haustür');
$w->open('Wohnzimmer');
check($w->state() === 'Alarm', 'andere Melder bleiben scharf: Wohnzimmerfenster löst sofort aus');
$w->alarm->RequestAction('TuerFreigabe', 1);
check($w->state() === 'Alarm' && str_contains($w->a('Protokoll'), 'abgelehnt, Alarm läuft'), 'Türfreigabe während Alarm abgelehnt');
$w->close('Wohnzimmer');
$w->alarm->RequestAction('Quittieren', 1);
$w->alarm->RequestAction('Modus', 1);
Kernel::advance(61);
// Vorab freigeben (vor dem Öffnen)
$w->alarm->RequestAction('TuerFreigabe', 1);
check($w->state() === 'Abwesend scharf' && str_contains($w->a('Protokoll'), 'Haustür frei bis'), 'Knopf vor dem Öffnen: Haustür ab jetzt frei, Anlage bleibt scharf');
$w->open('Haustür');
check($w->state() === 'Abwesend scharf', 'Haustür auf: kein Countdown');
$w->close('Haustür');
Kernel::advance(6 * 60);
$w->open('Haustür');
check($w->state() === 'Eingangsverzögerung', 'nach Ablauf der Freigabezeit: wieder Eingangsverzögerung');
$w->alarm->RequestAction('Quittieren', 1);
$w->close('Haustür');
$w->alarm->RequestAction('Modus', 1);
// Gast kommt während der Eingangsverzögerung neu ins WLAN (war vorher weg)
$w->phone('Vater', false);
Kernel::advance(11 * 60);
$w->open('Haustür');
check($w->state() === 'Eingangsverzögerung', 'Vater noch unterwegs: Eingangsverzögerung');
$w->phone('Vater', true);
Kernel::advance(3);
check($w->state() === 'Abwesend scharf' && str_contains($w->a('Protokoll'), 'Türfreigabe durch Vater (zu Gast, WLAN): Eingangsverzögerung beendet'), 'Gast-Handy kommt in der Eingangsverzögerung ins WLAN: Türfreigabe, bleibt scharf');
$w->close('Haustür');
$w->alarm->RequestAction('Quittieren', 1);
$w->alarm->RequestAction('Modus', 1);
Kernel::advance(61);
// Gast kommt nach Hause (neu im WLAN) und bringt gleich das Paket rüber
$w->phone('Mutter', false);
Kernel::advance(11 * 60);
$w->phone('Mutter', true);
Kernel::advance(60);
Kernel::$notifications = [];
$w->open('Haustür');
check($w->state() === 'Abwesend scharf' && $w->a('Abwesend') === true && str_contains($w->a('Protokoll'), 'Türfreigabe durch Mutter (zu Gast, WLAN): Haustür frei bis'), 'Gast kam im Ankunftsfenster ins WLAN: Tür frei ohne Countdown, bleibt scharf');
check($w->notified('Mutter (zu Gast) hat Haustür geöffnet'), 'Mitteilung „Mutter (zu Gast) hat Haustür geöffnet“');
check(str_contains($w->pres->_value('Protokoll'), 'Mutter (nur Türfreigabe) angekommen'), 'Anwesenheits-Protokoll kennzeichnet den Gast');
check(str_contains($w->alarm->_value('Protokoll'), 'Mutter angekommen') === false, 'Kommen/Gehen des Gastes steht nicht im Protokoll der Alarmzentrale');
$w->close('Haustür');
// Mike kommt während der Freigabe heim: entschärft wie immer
$w->phone('Mike', true);
$w->open('Haustür');
check($w->state() === 'Unscharf', 'Bewohner kommt während einer Türfreigabe: entschärft wie gewohnt');
$w->close('Haustür');
// Trotzdem scharf markiert Gäste nicht als vergessen
$w->alarm->RequestAction('TrotzdemScharf', 1);
$list = json_decode($w->pres->GetPersons(), true);
$forgot = array_column($list, 'forgotten', 'name');
check($forgot['Mike'] === true && $forgot['Mutter'] === false, '„Trotzdem scharf“: Mike vergessen markiert, Gast nicht');
Kernel::advance(61);
// Modus 1: Handy im WLAN reicht
$w->alarm->RequestAction('CfgDoorReleaseMode', 1);
Kernel::advance(10 * 60);
$w->open('Haustür');
check($w->state() === 'Abwesend scharf' && str_contains($w->a('Protokoll'), 'Türfreigabe durch'), 'Einstellung „solange Gast-Handy im WLAN“: Dauer-WLAN gibt frei');
$w->close('Haustür');
// Urlaub, Türfreigabe im Urlaub abgeschaltet
$w->alarm->RequestAction('Quittieren', 1);
$w->alarm->RequestAction('CfgDoorReleaseVacation', false);
$w->alarm->RequestAction('Modus', 3);
Kernel::advance(61);
$w->open('Haustür');
check($w->state() === 'Eingangsverzögerung', 'Urlaub mit „auch im Urlaub“ aus: Gast gibt nicht frei');
$w->alarm->RequestAction('TuerFreigabe', 1);
check($w->state() === 'Eingangsverzögerung' && str_contains($w->a('Protokoll'), 'im Urlaub abgeschaltet'), 'Knopf im Urlaub abgelehnt');
$w->alarm->RequestAction('Quittieren', 1);
$w->close('Haustür');
// Schalter aus
$w->alarm->RequestAction('CfgDoorRelease', false);
$w->alarm->RequestAction('Modus', 1);
Kernel::advance(61);
$w->open('Haustür');
check($w->state() === 'Eingangsverzögerung', 'Türfreigabe für Gäste aus: Haustür wie bisher');
$w->alarm->RequestAction('Quittieren', 1);
$w->close('Haustür');
// Kellerseite: dieselbe Einstellung andersrum (Mike als Gast im Keller)
$k->pres->_setProperty('Persons', json_encode([
    ['Name' => 'Mutter', 'MAC' => implode(':', str_split(MAC['Mutter'], 2)), 'CountsPresence' => true, 'MayOperate' => true],
    ['Name' => 'Mike', 'MAC' => implode(':', str_split(MAC['Mike'], 2)), 'CountsPresence' => false, 'MayOperate' => false, 'DoorOnly' => true]
]));
$k->pres->ApplyChanges();
$k->alarm->RequestAction('Modus', 1);
Kernel::advance(61);
$w->set($k->door, 1);
$k->alarm->RequestAction('TuerFreigabe', 1);
check($k->state() === 'Abwesend scharf' && $k->a('Abwesend') === true && str_contains($k->a('Protokoll'), 'Gast im WLAN: Mike'), 'umgekehrt: Mike öffnet die Kellertür, Keller bleibt Abwesend scharf');

scenario('85. Zwei Wohnungen: Bewohner versehentlich ohne Haken bzw. als Gast (v1.9.8)');
$row = fn (string $n, bool $c, bool $o, bool $d = false) => ['Name' => $n, 'MAC' => implode(':', str_split(MAC[$n], 2)), 'CountsPresence' => $c, 'MayOperate' => $o, 'DoorOnly' => $d];
$w = new World('2026-12-18 10:00:00', ['NightAuto' => false], ['Mike', 'Frau']);
$w->pres->_setProperty('Persons', json_encode([$row('Mike', false, false), $row('Frau', true, true, true)]));
$w->pres->_setAttribute('PersonState', '{}');
$w->pres->ApplyChanges();
$pl = fn () => (string) $w->pres->_value('Protokoll');
check($w->p('P' . MAC['Mike']) === true && $w->p('AnzahlZuhause') === 0 && $w->p('BerechtigtImWLAN') === false, 'nachgestellt: Handy im WLAN, Person „Anwesend“, aber Summe 0 (Haken fehlen)');
check(str_contains($pl(), 'ACHTUNG: In dieser Anwesenheit zählt niemand zur Anwesenheit') && str_contains($pl(), 'Mike (Haken „Zählt zur Anwesenheit“ aus)') && str_contains($pl(), 'Frau (Nur Türfreigabe)'), 'Warnung im Protokoll, wenn niemand zählt, mit Grund je Person');
check(str_contains($pl(), 'Mike: Start, Handy im WLAN, zählt nicht zur Anwesenheit und darf nicht bedienen'), 'Startzeile sagt nicht mehr „zählt als zuhause“, wenn die Haken fehlen');
check(str_contains(json_encode(json_decode((string) $w->pres->GetConfigurationForm(), true), JSON_UNESCAPED_UNICODE), 'zählt niemand zur Anwesenheit'), 'Warnung auch im Formular');
$w->pres->_setProperty('Persons', json_encode([$row('Mike', true, true), $row('Frau', true, true, true)]));
$w->pres->ApplyChanges();
Kernel::advance(20);
check($w->p('AnzahlZuhause') === 1 && $w->p('Anwesend') === true && $w->p('BerechtigtImWLAN') === true, 'Haken richtig gesetzt: Mike zählt wieder');
$before = substr_count($pl(), 'zählt niemand zur Anwesenheit');
$w->pres->ApplyChanges();
check(substr_count($pl(), 'zählt niemand zur Anwesenheit') === $before, 'keine Warnung, sobald jemand zählt');
$w->phone('Mike', false);
Kernel::advance(11 * 60);
check(str_contains($pl(), 'Niemand mehr zuhause (im WLAN, zählen aber nicht zur Anwesenheit: Frau (nur Türfreigabe))'), '„Niemand mehr zuhause“ nennt Handys, die im WLAN sind, aber nicht zählen');
// Hinweis bei Person in beiden Listen nennt beide Instanzen und sagt, wo was zu ändern ist
$k = new Keller($w, ['NightAuto' => false]);
$k->pres->_setProperty('Persons', json_encode([$row('Mike', true, true), $row('Vater', true, true)]));
$k->pres->ApplyChanges();
$kp = (string) $k->pres->_value('Protokoll');
check(str_contains($kp, 'Mike steht in dieser Anwesenheit') && str_contains($kp, '#' . $k->presId) && str_contains($kp, '#' . $w->presId) && str_contains($kp, 'Nicht in beiden ändern'), 'Hinweis „steht auch in“ nennt beide Instanzen und warnt, nicht in beiden zu ändern');

scenario('86. Bei Ankunft automatisch entschärfen, ohne Türöffnen (v1.9.9)');
$w = new World('2026-12-18 10:00:00', ['NightAuto' => false], ['Mike', 'Frau']);
$log = fn () => (string) $w->a('Protokoll');
$leaveAll = function () use ($w) {
    foreach (['Mike', 'Frau', 'Sohn', 'Mutter', 'Vater'] as $n) {
        $w->phone($n, false);
    }
    Kernel::advance(11 * 60);
    Kernel::advance(61);
};
check($w->alarm->_value('CfgAutoDisarmArrival') === true, 'Einstellung „Bei Ankunft automatisch entschärfen“ ist standardmäßig an');
$leaveAll();
check($w->state() === 'Abwesend scharf', 'alle weg: Abwesend scharf');
Kernel::$notifications = [];
Kernel::advance(3600);
$w->phone('Frau', true);
Kernel::advance(20);
check($w->state() === 'Unscharf' && $w->a('Abwesend') === false, 'Frau kommt ins WLAN (schon im Haus, keine Tür): unscharf, Ausgang Abwesend false');
check(str_contains($log(), 'Unscharf (Ankunft: Frau)'), 'Protokoll: „Unscharf (Ankunft: Frau)“');
check($w->notified('Frau ist zuhause'), 'Mitteilung wie beim WLAN-Entschärfen');
$w->phone('Mike', true);
Kernel::advance(20);
check($w->state() === 'Unscharf', 'zweite Person: bleibt unscharf');

// Gast bzw. nicht zählende Person entschärft nicht
$leaveAll();
check($w->state() === 'Abwesend scharf', 'wieder Abwesend scharf');
$w->phone('Mutter', true);
Kernel::advance(20);
check($w->state() === 'Abwesend scharf', 'Mutter (darf bedienen, zählt nicht zur Anwesenheit) entschärft nicht automatisch');
$w->phone('Mutter', false);
Kernel::advance(11 * 60);

// Eingangsverzögerung läuft, Handy kommt
$w->open('Haustür');
check($w->state() === 'Eingangsverzögerung', 'Haustür auf: Eingangsverzögerung');
$w->phone('Sohn', true);
Kernel::advance(2);
check($w->state() === 'Unscharf' && $w->a('Alarm') === false, 'Sohn kommt während der Eingangsverzögerung ins WLAN: unscharf, kein Alarm');
$w->close('Haustür');

// Alarm läuft: nicht stillschweigend entschärfen
$leaveAll();
$w->open('Wohnzimmer');
check($w->state() === 'Alarm', 'Wohnzimmerfenster: Alarm');
Kernel::$notifications = [];
$w->phone('Mike', true);
Kernel::advance(20);
check($w->state() === 'Alarm' && $w->a('Alarm') === true, 'Mike kommt während des Alarms: Alarm läuft weiter');
check(str_contains($log(), 'Mike angekommen, Alarm läuft: nicht automatisch entschärft') && $w->notified('bitte „Quittieren“'), 'Protokoll und Mitteilung: bitte quittieren');
$w->alarm->RequestAction('Quittieren', 1);
$w->close('Wohnzimmer');

// Urlaub
$leaveAll();
$w->alarm->RequestAction('Modus', 0);
$w->alarm->RequestAction('Modus', 3);
Kernel::advance(61);
check($w->state() === 'Urlaub scharf', 'Urlaub scharf');
$w->phone('Frau', true);
Kernel::advance(20);
check($w->state() === 'Urlaub scharf' && str_contains($log(), 'Frau angekommen, Urlaubsmodus: nicht automatisch entschärft'), 'Urlaub: Ankunft entschärft nicht automatisch');
$w->alarm->RequestAction('Quittieren', 1);

// Gastmodus
$leaveAll();
$w->alarm->RequestAction('Modus', 1);
Kernel::advance(61);
$w->alarm->RequestAction('Gastmodus', true);
$w->phone('Mike', true);
Kernel::advance(20);
check($w->state() === 'Abwesend scharf' && str_contains($log(), 'Mike angekommen, Gastmodus an'), 'Gastmodus an: keine Automatik, bleibt scharf');
$w->alarm->RequestAction('Gastmodus', false);
$w->alarm->RequestAction('Quittieren', 1);

// Vergessenes Handy (Trotzdem scharf) entschärft nicht
$w->phone('Mike', false);
Kernel::advance(11 * 60);
$w->phone('Sohn', true);
Kernel::advance(20);
$w->alarm->RequestAction('Modus', 0);
$w->alarm->RequestAction('TrotzdemScharf', 1);
Kernel::advance(61);
Kernel::advance(15 * 60);
check($w->state() === 'Abwesend scharf', 'Trotzdem scharf mit Sohns Handy im WLAN: bleibt Abwesend scharf (vergessenes Handy zählt nicht)');
$w->alarm->RequestAction('Quittieren', 1);

// Einstellung aus: wie bisher (erst Tür + Handy)
$w->phone('Sohn', false);
Kernel::advance(11 * 60);
$w->alarm->RequestAction('CfgAutoDisarmArrival', false);
$w->alarm->RequestAction('Modus', 1);
Kernel::advance(61);
check($w->state() === 'Abwesend scharf', 'Abwesend scharf, Einstellung aus');
$w->phone('Mike', true);
Kernel::advance(20);
check($w->state() === 'Abwesend scharf', 'Einstellung aus: Ankunft allein entschärft nicht');
$w->open('Haustür');
check($w->state() === 'Unscharf', 'Einstellung aus: Haustür + Handy entschärft wie bisher');
$w->close('Haustür');

// Zwei Wohnungen: nur die eigene Anwesenheit zählt
$w = new World('2026-12-18 10:00:00', ['NightAuto' => false], ['Mike', 'Frau']);
$w->pres->_setProperty('Persons', json_encode(array_map(fn ($n) => ['Name' => $n, 'MAC' => implode(':', str_split(MAC[$n], 2)), 'CountsPresence' => true, 'MayOperate' => true], ['Mike', 'Frau'])
    + [2 => ['Name' => 'Mutter', 'MAC' => implode(':', str_split(MAC['Mutter'], 2)), 'CountsPresence' => false, 'MayOperate' => false, 'DoorOnly' => true]]));
$w->pres->ApplyChanges();
$k = new Keller($w, ['NightAuto' => false]);
foreach (['Mike', 'Frau', 'Mutter', 'Vater'] as $n) {
    $w->phone($n, false);
}
Kernel::advance(11 * 60);
$k->alarm->RequestAction('Modus', 1); // Eltern waren schon weg, als die KG-Instanz angelegt wurde
Kernel::advance(61);
check($w->state() === 'Abwesend scharf' && $k->state() === 'Abwesend scharf', 'EG und KG Abwesend scharf');
Kernel::advance(3600);
$w->phone('Mutter', true);
Kernel::advance(20);
check($k->state() === 'Unscharf' && str_contains((string) $k->a('Protokoll'), 'Unscharf (Ankunft: Mutter)'), 'Mama kommt heim: KG unscharf');
check($w->state() === 'Abwesend scharf', 'EG bleibt Abwesend scharf (Mama ist dort nur Gast)');
$w->phone('Vater', true);
Kernel::advance(20);
check($k->state() === 'Unscharf' && $w->state() === 'Abwesend scharf', 'Papa danach: KG bleibt unscharf, EG bleibt scharf');
$w->phone('Mike', true);
Kernel::advance(20);
check($w->state() === 'Unscharf' && str_contains((string) $w->a('Protokoll'), 'Unscharf (Ankunft: Mike)'), 'Mike kommt heim: EG unscharf');

scenario('87. Erkennung je Person: WLAN mit Geofence, nur WLAN, nur Geofence ohne WLAN (v1.9.9)');
$w = new World('2026-12-18 10:00:00', ['NightAuto' => false], ['Mike', 'Sohn']);
$geoDev = Kernel::createInstance(0, 'Frau', '{EGIGEOZONE-DEVICE}');
$frauGeo = Kernel::createVariable($geoDev, 'Zuhause', 'Zuhause', VARIABLETYPE_BOOLEAN, false);
$sohnDev = Kernel::createInstance(0, 'Sohn', '{EGIGEOZONE-DEVICE}');
$sohnGeo = Kernel::createVariable($sohnDev, 'Zuhause', 'Zuhause', VARIABLETYPE_BOOLEAN, true);
$m = fn (string $n) => implode(':', str_split(MAC[$n], 2));
$w->pres->_setProperty('Persons', json_encode([
    ['Name' => 'Mike', 'MAC' => $m('Mike'), 'CountsPresence' => true, 'MayOperate' => true],
    ['Name' => 'Sohn', 'MAC' => $m('Sohn'), 'CountsPresence' => true, 'MayOperate' => true, 'Detection' => 1, 'GeofenceID' => $sohnGeo],
    ['Name' => 'Frau', 'MAC' => '', 'CountsPresence' => true, 'MayOperate' => true, 'Detection' => 2, 'GeofenceID' => $frauGeo]
]));
$w->pres->_setAttribute('PersonState', '{}');
$w->pres->ApplyChanges();
Kernel::flush();
$pl = fn () => (string) $w->pres->_value('Protokoll');
$frauKey = strtoupper(substr(md5('geo:Frau'), 0, 12));
check(@IPS_GetObjectIDByIdent('P' . $frauKey, $w->presId) !== false, '„Nur Geofence“ ohne MAC: Person wird trotzdem angelegt');
check($w->p('P' . $frauKey) === false && $w->p('AnzahlZuhause') === 2, 'Frau laut Geofence weg, Mike und Sohn zuhause');
check(str_contains($pl(), 'Frau (nur Geofence): Start, Geofence „weg“'), 'Startzeile nennt „nur Geofence“');
// Frau ist ohne WLAN-Handy nie zuhause, auch wenn ihr Handy im WLAN wäre: kein Einfluss (keine MAC)
// Nur WLAN: Sohns Geofence sagt zuhause, WLAN weg -> trotzdem gegangen (keine Überbrückung)
$w->phone('Sohn', false);
Kernel::advance(11 * 60);
check($w->p('P' . MAC['Sohn']) === false && str_contains($pl(), 'Sohn gegangen') && !str_contains($pl(), 'Sohn: Handy seit'), '„Nur WLAN“: Geofence überbrückt nicht, Sohn gilt als gegangen');
// Mike geht: Abwesend scharf
$w->phone('Mike', false);
Kernel::advance(11 * 60);
Kernel::advance(61);
check($w->state() === 'Abwesend scharf', 'alle weg: Abwesend scharf');
Kernel::$notifications = [];
// Frau kommt heim, nur Geofence
$w->set($frauGeo, true);
Kernel::advance(20);
check($w->p('P' . $frauKey) === true && $w->p('Anwesend') === true, 'Geofence „zuhause“: Frau zuhause, ohne WLAN');
check(str_contains($pl(), 'Frau angekommen (Geofence „zuhause“ betreten, ohne WLAN'), 'Protokoll Anwesenheit: Ankunft per Geofence');
check(str_contains($pl(), 'Frau (nur Geofence): Geofence „zuhause“ betreten'), 'Geofence-Wechsel als Kategorie geo im Protokoll');
check($w->state() === 'Unscharf' && str_contains((string) $w->a('Protokoll'), 'Unscharf (Ankunft: Frau)'), 'zusammen mit „Bei Ankunft automatisch entschärfen“: unscharf');
// Frau geht: Karenzzeit gilt auch für den Geofence
$w->set($frauGeo, false);
Kernel::advance(5 * 60);
check($w->p('P' . $frauKey) === true && str_contains($pl(), 'Frau: Geofence meldet „weg“, gilt als gegangen in'), 'Geofence „weg“: erst nach der Karenzzeit gegangen');
$w->set($frauGeo, true);
Kernel::advance(20);
check(str_contains($pl(), 'Frau: Geofence wieder „zuhause“'), 'zurück innerhalb der Karenzzeit: zählte weiter als zuhause');
$w->set($frauGeo, false);
Kernel::advance(11 * 60);
check($w->p('P' . $frauKey) === false && str_contains($pl(), 'Frau gegangen (Geofence seit'), 'nach Karenzzeit: Frau gegangen (Geofence)');
Kernel::advance(61);
check($w->state() === 'Abwesend scharf', 'danach wieder automatisch Abwesend scharf');
// Standard (WLAN mit Geofence) wie bisher: Mike kommt per WLAN
$w->phone('Mike', true);
Kernel::advance(20);
check($w->state() === 'Unscharf' && str_contains((string) $w->a('Protokoll'), 'Unscharf (Ankunft: Mike)'), 'Standard-Erkennung per WLAN unverändert');
check(str_contains(json_encode(json_decode((string) $w->pres->GetConfigurationForm(), true), JSON_UNESCAPED_UNICODE), 'nur auf etwa 100 m genau'), 'Formular warnt: Geofence ca. 100 m, trennt die Wohnungen nicht');

scenario('88. Nach UniFi-Ausfall: fehlende Handys sofort gegangen, Reserve nur für bekannte Hosts (v1.9.10)');
$w = unifiWorld('2026-12-18 13:00:00');
$geo = geofence($w, ['Frau']);
$pl = fn () => (string) $w->p('Protokoll');
check($w->p('AnzahlZuhause') === 3, 'Start: drei zuhause');
// Frau ist der FRITZ!Box unbekannt (Handy nur an den UniFi-Access-Points)
unset(Kernel::$objects[$w->phone['Frau']]);
unifiOnline([], 0, 0);
Kernel::advance(2 * 60);
check($w->p('Quelle') === 'FRITZ!Box (Reserve)', 'UniFi weg: Reserve springt ein');
check(str_contains($pl(), 'Frau: Handy ist in der FRITZ!Box (Reserve) nicht bekannt, bleibt bis zur Rückkehr von UniFi auf dem letzten Stand (zuhause)') && !str_contains($pl(), 'Frau: Handy nicht mehr im WLAN'), 'Reserve: unbekanntes Handy bleibt auf dem letzten Stand, kein „WLAN weg“');
Kernel::advance(6 * 3600);
check($w->p('P' . MAC['Frau']) === true, 'auch nach 6 h Reserve: Frau unverändert');
// 19:10 UniFi wieder da, Frau fehlt, ihr Geofence steht (veraltet) auf zuhause
unifiOnline(['Mike', 'Sohn']);
Kernel::advance(20);
check($w->p('P' . MAC['Frau']) === false, 'UniFi zurück, Frau fehlt: sofort gegangen');
check(str_contains($pl(), 'UniFi liefert wieder Daten (letzte gültige Daten 13:01') && str_contains($pl(), 'Nicht im WLAN: Frau'), 'Protokoll nennt Lücke und fehlende Handys');
check(str_contains($pl(), 'Frau gegangen (Handy zuletzt 13:01 im WLAN gesehen, nach dem Ausfall der WLAN-Quelle nicht wieder im WLAN, ohne Geofence-Überbrückung)'), 'Grund im Protokoll: Ausfall, ohne Geofence-Überbrückung');
check(!str_contains($pl(), 'Frau: Handy seit') && !str_contains($pl(), 'Zählt weiter als zuhause'), 'Geofence überbrückt nicht');
check(str_contains((string) $w->a('Protokoll'), 'Frau gegangen (nach Ausfall der WLAN-Quelle nicht im WLAN, zuletzt gesehen 13:01)'), 'Alarmzentrale bekommt den Grund');
check($w->p('P' . MAC['Mike']) === true && $w->p('P' . MAC['Sohn']) === true, 'Mike und Sohn bleiben zuhause');
// b) kurzer Ausfall (4 min, ohne Reserve): Karenzzeit ab den letzten Daten, ohne Geofence
$w->pres->RequestAction('CfgFritzReserve', false);
unifiOnline(['Mike', 'Sohn', 'Frau']);
Kernel::advance(20);
SetValue($geo['Frau'], true);
Kernel::flush();
unifiOnline([], 0, 0);
Kernel::advance(4 * 60);
check($w->p('Verbindung') === false, 'kurzer Ausfall: Störung');
unifiOnline(['Mike', 'Sohn']);
Kernel::advance(20);
check($w->p('P' . MAC['Frau']) === true && str_contains($pl(), 'Frau: Handy nach dem Ausfall der WLAN-Quelle nicht im WLAN') && str_contains($pl(), 'Keine Geofence-Überbrückung'), 'kurzer Ausfall: Rest der Karenzzeit läuft');
Kernel::advance(7 * 60);
check($w->p('P' . MAC['Frau']) === false && str_contains($pl(), 'ohne Geofence-Überbrückung)'), 'nach Restzeit gegangen, Geofence hat nicht verlängert');
// c) Sicherung: nach dem Ausfall fehlen ALLE, die zuhause waren -> Daten unvollständig, normale Karenzzeit
unifiOnline(['Mike', 'Sohn', 'Frau']);
Kernel::advance(20);
unifiOnline([], 0, 0);
Kernel::advance(10 * 60);
unifiOnline([]);
Kernel::advance(20);
check(str_contains($pl(), 'aber keines der zuletzt anwesenden Handys ist im WLAN. Daten vermutlich noch unvollständig'), 'alle fehlen: Hinweis, keine Sofort-Abgänge');
check($w->p('AnzahlZuhause') === 3, 'alle bleiben vorerst zuhause');
unifiOnline(['Mike', 'Sohn', 'Frau']);
Kernel::advance(60);
check($w->p('AnzahlZuhause') === 3 && !str_contains($pl(), 'Mike gegangen'), 'Handys tauchen wieder auf: niemand gegangen');
// d) normaler WLAN-Weg ohne Ausfall: Geofence überbrückt wie bisher
unifiOnline(['Mike', 'Sohn']);
Kernel::advance(11 * 60);
check($w->p('P' . MAC['Frau']) === true && str_contains($pl(), 'Geofence meldet zuhause. Zählt weiter als zuhause'), 'ohne Ausfall: Geofence-Überbrückung unverändert');

echo "\n$passed bestanden, $failures fehlgeschlagen\n";
exit($failures > 0 ? 1 : 0);
