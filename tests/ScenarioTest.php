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
loadModule(__DIR__ . '/../Klingel/module.php');

const S = ['Unscharf', 'Ausgangsverzögerung', 'Abwesend scharf', 'Nacht scharf', 'Urlaub scharf', 'Eingangsverzögerung', 'Alarm'];
const MAC = ['Max' => '00005E005301', 'Frau' => '00005E005302', 'Sohn' => '00005E005303', 'Mutter' => '00005E005304', 'Vater' => '00005E005305'];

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
    public int $hik = 0;
    public int $presId;
    public int $simId;
    public int $alarmId;
    public int $ccu;

    public function __construct(string $start, array $alarmProps = [], array $home = ['Max', 'Frau', 'Sohn'])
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
            $persons[] = ['Name' => $name, 'MAC' => implode(':', str_split($mac, 2)), 'CountsPresence' => in_array($name, ['Max', 'Frau', 'Sohn'], true), 'MayOperate' => true];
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
Kernel::advance(60);
$w->set($w->shutter['Schlafzimmer 2'], 0.5);
check($w->notified('Rollladen oben'), 'Rollladen fährt (später als die Lüften-Zeit) hoch bei offenem Fenster: Hinweis');
check($w->a('Alarm') === false, 'kein Alarm beim Hochfahren');
$w->close('Schlafzimmer 2');
Kernel::advance(60);
$w->open('Schlafzimmer 2');
check($w->state() === 'Alarm' && $w->a('Alarm') === true, 'nach Schließen und erneutem Öffnen mit Rollladen oben: Alarm');
check(str_starts_with($w->a('Ausloesegrund'), 'Schlafzimmer 2'), 'Auslösegrund nennt den Kontakt: ' . $w->a('Ausloesegrund'));
Kernel::advance(181);
check($w->state() === 'Nacht scharf' && $w->a('Alarm') === false, 'nach Alarmdauer wieder Nacht scharf, Ausgang Alarm false');
Kernel::advance(7 * 3600);
check($w->state() === 'Unscharf', 'um 06:00 automatisch unscharf');

// ---------------------------------------------------------------- 2 Frau kommt heim, Handy schon in der Einfahrt
scenario('2. Frau kommt nachts heim, Handy verbindet sich in der Einfahrt');
$w = new World('2026-12-07 22:59:30', [], ['Max', 'Sohn']);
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
$w = new World('2026-12-07 22:59:30', [], ['Max', 'Sohn']);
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
$w = new World('2026-12-07 22:59:30', [], ['Max', 'Sohn']);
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
$w = new World('2026-12-07 08:00:00', [], ['Max', 'Frau']);
$w->phone('Max', false);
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
$w->phone('Max', true);
Kernel::advance(20);
$w->open('Haustür');
check($w->state() === 'Unscharf' && $w->a('Abwesend') === false, 'Max kommt heim, Tür auf: unscharf, Ausgang Abwesend false');

// ---------------------------------------------------------------- 8 Schlafendes Handy
scenario('8. Handy schläft kurz: keine Scharfschaltung, keine falsche Ankunft');
$w = new World('2026-12-07 22:59:30', [], ['Max']);
Kernel::advance(60);
$w->phone('Max', false);
Kernel::advance(4 * 60);
$w->phone('Max', true);
check($w->state() === 'Nacht scharf', 'kurzes Wegfallen ändert nichts');
$w->open('Haustür');
check($w->state() === 'Eingangsverzögerung', 'Wiederverbinden zählt nicht als Ankunft: Tür startet Countdown');

// ---------------------------------------------------------------- 9 Eltern im Haus blockieren Automatik
scenario('9. Nur die Eltern zuhause: kein automatisches Scharfschalten');
$w = new World('2026-12-07 10:00:00', [], ['Max', 'Mutter']);
$w->phone('Max', false);
Kernel::advance(11 * 60);
check($w->state() === 'Unscharf', 'bleibt unscharf, Handy der Mutter im WLAN');
check($w->notified('Mutter'), 'Push nennt das Handy der Mutter');

// ---------------------------------------------------------------- 10 Handy vergessen: trotzdem scharf
scenario('10. Sohn hat Handy vergessen: trotzdem scharf schalten');
$w = new World('2026-12-07 10:00:00', [], ['Max', 'Sohn']);
$w->phone('Max', false);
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
$w = new World('2026-12-07 08:00:00', [], ['Max']);
$w->open('Küche');
$w->phone('Max', false);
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
$w = new World('2026-12-07 08:00:00', [], ['Max']);
Kernel::$objects[$w->fritz]['status'] = 104;
$w->phone('Max', false);
Kernel::advance(15 * 60);
check($w->state() === 'Unscharf', 'keine automatische Scharfschaltung');
check($w->a('Stoerung') === true && str_contains($w->a('StoerungText'), 'FRITZ!Box'), 'Störung FRITZ!Box gemeldet');
Kernel::$objects[$w->ccu]['status'] = 200;
Kernel::advance(61);
check(str_contains($w->a('StoerungText'), 'RaspberryMatic'), 'Störung RaspberryMatic gemeldet');

// ---------------------------------------------------------------- 14 Sabotage und Batterie
scenario('14. Sabotage scharf = Alarm, Batterie = Störung');
$w = new World('2026-12-07 22:59:30');
$w->alarm->RequestAction('CfgBatteryDelay', 0); // sofort melden (Entprellung: Szenario 91)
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
$w = new World('2026-12-07 20:00:00', [], ['Max']);
$w->phone('Max', false);
Kernel::advance(15 * 60);
check($w->state() === 'Abwesend scharf', 'abends weg: Abwesend scharf');
Kernel::advance(3 * 3600);
check($w->state() === 'Abwesend scharf', '23:00 ohne Anwesenheit: bleibt Abwesend scharf');

// ---------------------------------------------------------------- 17 Nacht, letzter geht
scenario('17. Nacht scharf, letzte Person verlässt das Haus: Abwesend');
$w = new World('2026-12-07 22:59:30', [], ['Max']);
Kernel::advance(60);
$w->phone('Max', false);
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
$w = new World('2026-12-07 20:00:00', [], ['Max']);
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
$w = new World('2026-12-07 08:00:00', [], ['Max']);
check($w->p('CfgAwayDelay') === 10, 'Karenzzeit-Variable mit 10 min angelegt');
$w->pres->RequestAction('CfgAwayDelay', 2);
$w->phone('Max', false);
Kernel::advance(2 * 60 + 20);
check($w->state() === 'Ausgangsverzögerung', 'nach 2 min Karenzzeit automatisch scharf');

// ---------------------------------------------------------------- 21 Deine Urlaubsvariable
scenario('21. Eigene Urlaubsvariable: Abwesend wird als Urlaub scharf');
$w = new World('2026-12-07 08:00:00', [], ['Max']);
$urlaub = Kernel::createVariable(0, '', 'Urlaub', VARIABLETYPE_BOOLEAN, true);
$w->alarm->_setProperty('VacationVariable', $urlaub);
$w->alarm->ApplyChanges();
$w->phone('Max', false);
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
check(str_contains($w->a('Protokoll'), 'Jahreszeit-Variable gerade nicht erlaubt: Jahreszeit = Winter (3), erlaubt: Sommer, Frühling'), 'Protokoll nennt Wert der Jahreszeit und erlaubte Jahreszeiten (v1.9.16)');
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
$w->alarm->_setProperty('AnnounceSendVolume', 2);
$w->alarm->_setProperty('AnnounceDevices', json_encode([['Name' => 'Flur', 'InstanceID' => $flur]]));
$w->alarm->ApplyChanges();
$w->alarm->RequestAction('Modus', 1);
check(count(echoCalls('TextToSpeechEx(' . $flur . ', Alarmanlage Abwesend wird in 60 Sekunden scharf., ' . $flur . ', volume=40)')) === 1, 'Ansage: Abwesend wird in 60 Sekunden scharf');
check(count(Kernel::$echo) === 1, 'eine einzige Anfrage samt Lautstärke 40 %');
Kernel::advance(65);
check(count(Kernel::$echo) === 2 && echoVolume($flur) === 30, 'keine zusätzliche Anfrage zum Zurückstellen');
check(count(echoCalls('Alarmanlage ist scharf, Modus Abwesend.')) === 1, 'Ansage: scharf, Modus Abwesend');
$w->open('Haustür');
check(count(echoCalls('Bitte Alarmanlage entschärfen.')) === 1, 'Haustür auf: Bitte entschärfen');
Kernel::advance(31);
check($w->state() === 'Alarm', 'Alarm nach Eingangsverzögerung');
check(count(echoCalls('Alarm! Einbruch erkannt: Haustür.')) === 1, 'Ansage bei Alarm nennt den Melder');
check(count(echoCalls('Haustür., ' . $flur . ', volume=80)')) === 1, 'Alarm-Ansage mit 80 %');
Kernel::advance(30);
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
check($sliders === 50 && $times === 6, "Zahlen als Schieberegler ($sliders), Uhrzeiten als Uhrzeit-Auswahl ($times)");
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
/** Ändert Zeilen der Melderliste: $change liefert je Zeile die neuen Felder. */
function sensorRows(World $w, callable $change): void
{
    $rows = array_map(fn ($row) => array_merge($row, $change($row)), json_decode($w->alarm->_getProperty('Sensors'), true));
    $w->alarm->_setProperty('Sensors', json_encode($rows));
    $w->alarm->ApplyChanges();
}
/** Welt mit Hikvision-Modul und eingerichtetem Telegram; $props = Eigenschaften der Alarmzentrale. */
function cameraWorld(string $start, array $props = [], array $home = ['Max', 'Frau', 'Sohn']): World
{
    \HikSim::reset();
    $w = new World($start, ['UseTelegram' => true, 'TelegramToken' => '123:ABC', 'TelegramChatIDs' => '111'], $home);
    $w->hik = Kernel::createInstance(0, 'Hikvision', '{3EA937A7-E47C-400F-87E1-3785DE78AF28}');
    $media = Kernel::newId();
    Kernel::$objects[$media] = ['type' => 5, 'parent' => $w->hik, 'ident' => 'SnapshotMedia', 'name' => 'Schnappschuss'];
    Kernel::$media[$media] = "\xFF\xD8alt";
    foreach (array_merge(['CameraSource' => 1, 'CameraExternal' => $w->hik], $props) as $k => $v) {
        $w->alarm->_setProperty($k, $v);
    }
    // Die Test-Kamera sieht die Küche (Spalte "Bilder bei Alarm" = Ja, ab v1.9.15).
    sensorRows($w, fn ($row) => $row['Name'] === 'Küche' ? ['Camera' => 1] : []);
    return $w;
}

scenario('35. Batterie und Funk: Meldung und Warnung beim Scharfschalten');
$w = new World('2026-12-07 08:00:00');
$w->alarm->RequestAction('CfgBatteryDelay', 0);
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
$w = new World('2026-12-07 08:00:00', [], ['Max']);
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

scenario('39. Klingel über den Anrufmonitor der zweiten FRITZ!Box: Klingeln geht an das Hikvision-Modul');
$w = cameraWorld('2026-12-08 07:20:00', ['CameraBellPhotos' => 4, 'CameraPhotoInterval' => 2]);
$socket = Kernel::createInstance(0, 'Client Socket', '{3CFF0FD9-E306-41DB-9B5A-9D06D38576C3}', ['Host' => '', 'Port' => 0, 'Open' => false]);
$bellId = Kernel::createInstance(0, 'Klingel', '{CD23C559-729E-44C1-A6DB-2C69C34EEE19}');
Kernel::$objects[$bellId]['parentIO'] = $socket;
$bell = new Klingel($bellId);
$bell->Create();
$bell->_setProperty('Host', '192.168.10.2');
$bell->_setProperty('Number', '+49 30 1234567');
$bell->ApplyChanges();
check(Kernel::$objects[$socket]['props'] === ['Host' => '192.168.10.2', 'Port' => 1012, 'Open' => true] && Kernel::$objects[$socket]['applied'] === 1, 'Client Socket auf die zweite FRITZ!Box, Port 1012 eingestellt');
$cm = fn (string $line) => $bell->ReceiveData(json_encode(['DataID' => '{018EF6B5-AB94-40C6-AA53-46943E824ACF}', 'Buffer' => $line]));
Kernel::$http = [];
$cm("08.12.26 07:20:00;CALL;0;11;0309999999;01711234567;SIP1;\r\n");
Kernel::advance(1);
check(count(telegramPhotos()) === 0 && $bell->_value('Klingel') === false, 'anderer Anruf von der Box: kein Bild');
$cm("08.12.26 07:20:05;CALL;1;11;030123");
$cm("4567;**9;SIP0;\r\n");
check($bell->_value('Klingel') === true && str_contains($bell->_value('LetzterAnruf'), '0301234567'), 'Klingel erkannt an der ausgehenden Rufnummer (auch wenn die Zeile in zwei Teilen kommt)');
Kernel::advance(1);
check(hikCalls() === ["FireEvent($w->hik, bell, Klingel, 0, true)"], 'Hikvision-Modul bekommt das Klingeln (Preset stellt es selbst ein)');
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
$w->alarm->RequestAction('CfgCameraBell', 0);
hikCalls();
$cm("08.12.26 07:21:30;CALL;3;11;0301234567;**9;SIP0;\n");
Kernel::advance(15);
check(count(telegramPhotos()) === 0 && hikCalls() === [], 'Einstellung „Nichts“ beim Klingeln: keine Bilder');
$w->alarm->RequestAction('CfgCameraBell', 2);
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
$w = cameraWorld('2026-12-08 10:47:00', ['CameraBellPhotos' => 1]);
$bellId = Kernel::createInstance(0, 'Klingel', '{CD23C559-729E-44C1-A6DB-2C69C34EEE19}');
$bell = new Klingel($bellId);
$bell->Create();
$bell->_setProperty('Number', '03023125001, 12');
$bell->ApplyChanges();
$cm = fn (string $line) => $bell->ReceiveData(json_encode(['DataID' => '{018EF6B5-AB94-40C6-AA53-46943E824ACF}', 'Buffer' => $line]));
Kernel::$http = [];
$cm("08.12.26 10:47:00;DISCONNECT;0;0;\n");
check($bell->_value('LetzterAnruf') === '', 'andere Zeilen des Anrufmonitors werden nicht gespeichert (ab v1.9.21)');
$cm("08.12.26 10:47:05;RING;1;**12;03023125002;SIP0;\n");
Kernel::advance(1);
check($bell->_value('Klingel') === true && count(telegramPhotos()) === 1, 'Anrufer "**12" (Klingeltaste 12) erkannt');

scenario('41. Klingel ändert keinen fremden Client Socket (z. B. vom FRITZ!Box-Modul)');
Kernel::reset(\strtotime('2026-12-08 10:50:00'));
$shared = Kernel::createInstance(0, 'Client Socket 7530 (FritzBox IO)', '{3CFF0FD9-E306-41DB-9B5A-9D06D38576C3}', ['Host' => '192.168.10.1', 'Port' => 1012, 'Open' => true]);
$fbio = Kernel::createInstance(0, 'FritzBox IO', '{FB-IO}');
Kernel::$objects[$fbio]['parentIO'] = $shared;
$bellId = Kernel::createInstance(0, 'Klingel', '{CD23C559-729E-44C1-A6DB-2C69C34EEE19}');
Kernel::$objects[$bellId]['parentIO'] = $shared;
$bell = new Klingel($bellId);
$bell->Create();
$bell->_setProperty('Host', '192.168.10.99');
$bell->_setProperty('Number', '03023125001');
$bell->ApplyChanges();
check(Kernel::$objects[$shared]['props']['Host'] === '192.168.10.1' && $bell->_status() === 201, 'geteilter Socket bleibt auf 192.168.10.1, Klingel zeigt Fehler 201');
$own = Kernel::createInstance(0, 'Client Socket Klingel', '{3CFF0FD9-E306-41DB-9B5A-9D06D38576C3}', ['Host' => '', 'Port' => 0, 'Open' => false]);
Kernel::$objects[$bellId]['parentIO'] = $own;
$bell->ApplyChanges();
check(Kernel::$objects[$own]['props']['Host'] === '192.168.10.99' && Kernel::$objects[$own]['props']['Port'] === 1012 && $bell->_status() === 102, 'eigener Socket wird auf 192.168.10.99:1012 gestellt');

scenario('42. Klingel: eigener Text je Taste (Anrufmonitor = Eltern, VoIP-Skript = Max)');
$w = cameraWorld('2026-12-08 12:45:00', ['CameraBellPhotos' => 1]);
$bellId = Kernel::createInstance(0, 'Klingel', '{CD23C559-729E-44C1-A6DB-2C69C34EEE19}');
$bell = new Klingel($bellId);
$bell->Create();
$bell->_setProperty('Number', '03023125001');
$bell->_setProperty('TextMonitor', 'Klingel Eltern, {zeit}');
$bell->_setProperty('TextScript', 'Klingel Max, {zeit}');
$bell->ApplyChanges();
Kernel::$http = [];
$bell->ReceiveData(json_encode(['Buffer' => "08.12.26 12:45:00;CALL;1;11;03023125001;03023125002;SIP0;\n"]));
Kernel::advance(1);
check(count(telegramPhotos()) === 1 && telegramPhotos()[0]['options'][CURLOPT_POSTFIELDS]['caption'] === 'Klingel Eltern, 12:45', 'Taste 12 über Anrufmonitor: "Klingel Eltern, 12:45"');
Kernel::advance(40);
Kernel::$http = [];
$bell->Ring();
Kernel::advance(1);
check(count(telegramPhotos()) === 1 && telegramPhotos()[0]['options'][CURLOPT_POSTFIELDS]['caption'] === 'Klingel Max, 12:45' && $bell->_value('LetzteMeldung') === 'Klingel Max, 12:45', 'Taste 11 über VoIP-Skript (AKLG_Ring): "Klingel Max, 12:45"');
Kernel::advance(40);
$bell->RequestAction('CfgTextScript', 'Jemand für Max an der Tür');
Kernel::$http = [];
$bell->Ring();
Kernel::advance(1);
check(telegramPhotos()[0]['options'][CURLOPT_POSTFIELDS]['caption'] === 'Jemand für Max an der Tür', 'Text in der App änderbar');
Kernel::advance(40);
Kernel::$http = [];
$bell->RingText('Paketbote');
Kernel::advance(1);
check(telegramPhotos()[0]['options'][CURLOPT_POSTFIELDS]['caption'] === 'Paketbote', 'AKLG_RingText mit eigenem Text');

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
$callProps = ['CallPrefix' => '*122#', 'CallNumbers' => 'Max 0171 1234567, Frau 0160/7654321', 'CallRingSeconds' => 20, 'CallRepeat' => 2, 'CallRounds' => 2];
$w = callWorld();
Kernel::advance(3 * 3600);
$w->open('Wohnzimmer');
check($w->state() === 'Alarm' && $w->notified('ALARM'), 'Alarm und Benachrichtigung');
check(\VoipSim::$dialed === ['*122#01711234567'], 'wählt Max mit Vorwahl *122# (ausgehende Rufnummer)');
check(str_contains(\VoipSim::$tts[0][0] ?? '', 'Auslöser: Wohnzimmer') && str_contains(\VoipSim::$tts[0][0], 'Taste 1') && \VoipSim::$tts[0][2] === 6, 'Ansage per Text-to-Speech mit Auslöser und Taste: ' . (\VoipSim::$tts[0][0] ?? ''));
Kernel::advance(21);
check(count(\VoipSim::$dialed) === 2 && \VoipSim::$dialed[1] === '*122#01607654321', 'Max geht nicht ran: nach 20 s Frau');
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
$w->alarm->_setProperty('CallNumbers', 'Sohn 0152 111222');
$w->alarm->ApplyChanges();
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
$w->alarm->_setProperty('CallPrefix', '03023125003');
$w->alarm->ApplyChanges();
$msg = $w->alarm->TestCall();
check(\VoipSim::$dialed === ['01711234567'], 'wählt nur die Zielnummer: ' . implode(',', \VoipSim::$dialed));
check(str_contains($msg, 'keine Rufnummer'), 'Popup warnt vor Rufnummer im Vorwahl-Feld');
Kernel::advance(60);
\VoipSim::reset();
$w->alarm->_setProperty('CallPrefix', '*122#');
$w->alarm->ApplyChanges();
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
check(count($before) === 114 && @IPS_GetObjectIDByIdent('OrdnerStatus', $aid) === false, 'vorher: 114 Variablen direkt unter der Alarmzentrale');
Kernel::$objects[$before['CfgNightStart']]['name'] = 'Einstellung: Nacht ab';
Kernel::$objects[$before['CfgExitDelay']]['name'] = 'Meine Ausgangszeit';
Kernel::$objects[$before['CfgUsePushover']]['customAction'] = 77777;

$w->alarm->_setProperty('UseFolders', true);
$w->alarm->ApplyChanges();
$after = [];
foreach (array_keys($before) as $ident) {
    $after[$ident] = $w->alarm->_vid($ident);
}
check($after === $before, 'alle 106 Variablen haben dieselbe ID wie vorher');
$names = array_map(fn ($id) => Kernel::$objects[$id]['name'], $direct());
sort($names);
check($names === ['Aktion für Ordner-Variablen (nicht löschen)', 'Alarmanlage (Alexa)', 'Ausgänge', 'Einstellungen', 'Gastmodus (keine Automatik)', 'Haustür freigeben (bleibt scharf)', 'Modus', 'Protokoll', 'Quittieren', 'Status', 'Trotzdem scharf schalten'], 'direkt an der Alarmzentrale: 6 Bedienelemente, 4 Ordner, Aktionsskript: ' . implode(', ', $names));
$folderOf = fn (string $ident) => IPS_GetName(IPS_GetParent($after[$ident]));
check($folderOf('Zustand') === 'Status' && $folderOf('Alarmanruf') === 'Ausgänge' && $folderOf('ProtokollLeeren') === 'Protokoll' && $folderOf('CfgLogSize') === 'Protokoll', 'Status, Ausgänge, Protokoll richtig einsortiert');
check($folderOf('CfgNightStart') === 'Nacht' && $folderOf('CfgCallRounds') === 'Alarmanruf' && $folderOf('CfgTextAlarm') === 'Ansagetexte' && $folderOf('CfgMonitorSabotage') === 'Überwachung & Licht', 'Einstellungen in Unterordnern');
$settings = IPS_GetObjectIDByIdent('OrdnerEinstellungen', $aid);
check(Kernel::$objects[$settings]['type'] === OBJECTTYPE_INSTANCE && count(IPS_GetChildrenIDs($settings)) === 9, 'Einstellungen ist ein Dummy-Ordner mit 9 Unterordnern (Kachel-Visu zeigt keine Kategorie unter einer Instanz)');
$cfgCount = 0;
foreach ($after as $ident => $id) {
    $cfgCount += strpos($ident, 'Cfg') === 0 ? 1 : 0;
}
check($cfgCount === 95, '95 Einstellungen');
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
check(count($back) === 114 && @IPS_GetObjectIDByIdent('OrdnerEinstellungen', $aid) === false && @IPS_GetObjectIDByIdent('OrdnerAktion', $aid) === false, 'Ordner abschalten: alles zurück, Ordner und Skript entfernt');
check(empty(Kernel::$objects[$after['CfgExitDelay']]['customAction']) && Kernel::$objects[$after['CfgUsePushover']]['customAction'] === 77777 && $restart->_vid('CfgExitDelay') === $before['CfgExitDelay'], 'IDs gleich, eigene Aktion bleibt');
visuAction($after['CfgExitDelay'], 40);
check($w->a('CfgExitDelay') === 40, 'ohne Ordner wieder direkt bedienbar');



scenario('53. Simulation: Einstellungen in Ordnern (v1.8)');
$w = new World('2026-12-08 16:00:00');
foreach (['Simulation' => [$w->sim, $w->simId, 27, ['Aktiv', 'Urlaub', 'Status'], ['CfgSunsetOffset' => 'Zeiten', 'CfgMusicVolume' => 'Musik', 'CfgBarkValue' => 'Hundebellen', 'CfgAudioVacationOnly' => 'Urlaub', 'CfgMaxOff' => 'Lichter'], 'CfgMusicVolume', 'Einstellung: Musik Lautstärke', 'Lautstärke']] as $label => [$mod, $iid, $nCfg, $directIdents, $expect, $renIdent, $oldName, $newName]) {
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
check($kids === $subs && count($kids) === 9 && Kernel::$objects[$new]['name'] === 'Meine Einstellungen', 'Unterordner (gleiche IDs) und eigener Name übernommen');
check($w->alarm->_vid('CfgExitDelay') === $exit && IPS_GetName(IPS_GetParent($exit)) === 'Scharfschalten', 'Einstellungs-Variablen unverändert');
visuAction($exit, 25);
check($w->a('CfgExitDelay') === 25, 'weiter in der App änderbar');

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
check(str_contains($pl(), 'Max: Start, Handy im WLAN'), 'Start: Ausgangslage je Person im Anwesenheit-Protokoll');
check(!str_contains($w->a('Protokoll'), 'Start, Handy'), 'Startzeilen nicht im Alarmzentrale-Protokoll');
// Kurzer Aussetzer: 3 min weg, Karenzzeit 10 min
$w->phone('Max', false);
check(str_contains($pl(), 'Max: Handy nicht mehr im WLAN, gilt als gegangen in 10 min'), 'Handy weg: Zeile mit Karenzzeit');
Kernel::advance(180);
$w->phone('Max', true);
check(str_contains($pl(), 'Max: Handy wieder im WLAN nach 3 min') && str_contains($pl(), 'Aussetzer'), 'zurück nach 3 min: als Aussetzer protokolliert');
check(preg_match('/\d\d\.\d\d\. \d\d:\d\d:\d\d/', $pl()) === 1, 'Anwesenheit-Protokoll mit Sekunden');
check(!str_contains($w->a('Protokoll'), 'Aussetzer') && !str_contains($w->a('Protokoll'), 'Max gegangen'), 'Aussetzer nicht bei der Alarmzentrale');
// Richtig gegangen
$w->phone('Max', false);
Kernel::advance(11 * 60);
check(str_contains($pl(), 'Max gegangen (Handy seit 10:03 nicht im WLAN, Karenzzeit 10 min)'), 'nach Karenzzeit: gegangen, mit Uhrzeit, seit wann weg');
check(str_contains($w->a('Protokoll'), 'Max gegangen (seit 10:03 nicht im WLAN)') && str_contains($w->a('Protokoll'), 'Anwesenheit'), 'Alarmzentrale: Max gegangen, Kategorie Anwesenheit');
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
$w->phone('Max', true);
check(str_contains($pl(), 'Max angekommen') && !str_contains($w->a('Protokoll'), 'Max angekommen'), 'Weitergabe an die Alarmzentrale abschaltbar');
APRES_ClearLog($w->presId);
check(!str_contains($pl(), 'angekommen') && str_contains($pl(), 'Protokoll geleert'), 'Protokoll leeren');
// FRITZ!Box-Störung
$w = new World('2026-12-09 10:00:00');
$w->pres->_setProperty('MaxDataAge', 5);
$w->pres->ApplyChanges();
Kernel::advance(6 * 60);
check(str_contains($w->p('Protokoll'), 'Störung: FRITZ!Box'), 'alte FRITZ!Box-Daten: Störung im Anwesenheit-Protokoll');
$w->phone('Max', true);
check(str_contains($w->p('Protokoll'), 'FRITZ!Box-Daten wieder in Ordnung'), 'neue Daten: wieder in Ordnung');


scenario('60. Protokoll vollständig: Melder, Mitteilungen, Ansagen, Kamera, Klingel, Störung behoben, Simulation (v1.8.8)');
$w = cameraWorld('2026-12-09 12:00:00', ['CameraPhotos' => 2, 'CameraPhotoInterval' => 1], ['Max']);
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
// Alarm: Mitteilungen, Kamera, Telegram-Fehler
Kernel::$httpReplies['https://api.telegram.org/'] = [401, '{"ok":false}'];
$w->open('Küche');
Kernel::advance(1);
check(str_contains($log(), '„ALARM“ an App: ALARM: Küche'), 'Mitteilung: was an welchen Weg ging');
check(str_contains($log(), 'Telegram fehlgeschlagen (HTTP 401, Token prüfen): ALARM'), 'Telegram-Fehler mit Hinweis');
check(str_contains($log(), 'Externe Kamera ausgelöst: Küche (Preset 2)'), 'Kamera mit Preset im Protokoll');
Kernel::advance(5);
check(str_contains($log(), 'Telegram-Bild fehlgeschlagen (HTTP 401, Token prüfen): ALARM: Küche'), 'Telegram-Bild fehlgeschlagen im Protokoll');
check(substr_count($log(), 'Telegram-Bild fehlgeschlagen') === 1, 'nur einmal je Bilderserie');
unset(Kernel::$httpReplies['https://api.telegram.org/']);
$w->alarm->RequestAction('Quittieren', 1);
// Klingel
$bellId = Kernel::createInstance(0, 'Klingel', '{CD23C559-729E-44C1-A6DB-2C69C34EEE19}');
$bell = new Klingel($bellId);
$bell->Create();
$bell->_setProperty('TextScript', 'Klingel Max, {zeit}');
$bell->ApplyChanges();
$bell->Ring();
check(str_contains($log(), 'Klingel Max, ' . date('H:i')), 'Klingeln im Protokoll');
// Störung behoben
$w->set($w->maint['Wohnzimmer']['UNREACH'], true);
check(str_contains($log(), 'Störung: Nicht erreichbar: Wohnzimmer'), 'Störung');
$w->set($w->maint['Wohnzimmer']['UNREACH'], false);
check(str_contains($log(), 'Störung behoben: Nicht erreichbar: Wohnzimmer') && str_contains($log(), 'Behoben'), 'Störung behoben (grün)');
// Simulation an/aus
$w->phone('Max', false);
$w->alarm->RequestAction('Modus', 1);
Kernel::advance(61);
check(str_contains($log(), 'Anwesenheitssimulation an'), 'Simulation an');
$w->alarm->RequestAction('Modus', 0);
check(str_contains($log(), 'Anwesenheitssimulation aus'), 'Simulation aus');
// Schalter je Gruppe, Fehler bleiben
foreach (['CfgLogSensors' => 'geöffnet (', 'CfgLogMessages' => '„ALARM“ an App', 'CfgLogCamera' => 'Externe Kamera ausgelöst', 'CfgLogBell' => '(Skript)', 'CfgLogSimulation' => '>Anwesenheitssimulation an<'] as $cfg => $needle) {
    $w->alarm->RequestAction($cfg, false);
    check(!str_contains($log(), $needle), $cfg . ' aus: ausgeblendet');
    $w->alarm->RequestAction($cfg, true);
}
$w->alarm->RequestAction('CfgLogMessages', false);
$w->alarm->RequestAction('CfgLogCamera', false);
check(str_contains($log(), 'Telegram fehlgeschlagen') && str_contains($log(), 'Telegram-Bild fehlgeschlagen'), 'Fehler stehen immer drin');
check(!str_contains($w->a('LetztesEreignis'), 'Klingel') && !str_contains($w->a('LetztesEreignis'), 'Simulation'), 'Letztes Ereignis bleibt bei den wichtigen Ereignissen');


// ---------------------------------------------------------------- v1.9: UniFi und Geofence
const UNI = 'https://192.168.10.10:11443/proxy/network/integration/v1';

/** UniFi-Antworten aus der Liste der verbundenen Personen bauen (plus ein paar fremde Geräte). */
function unifiOnline(array $names, int $extra = 3, int $code = 200): void
{
    $clients = [];
    foreach ($names as $n) {
        $clients[] = ['type' => 'WIRELESS', 'id' => 'c-' . $n, 'name' => $n, 'macAddress' => strtolower(implode(':', str_split(MAC[$n], 2))), 'access' => ['type' => 'DEFAULT']];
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

function unifiWorld(string $start, array $home = ['Max', 'Frau', 'Sohn'], array $props = []): World
{
    $w = new World($start, [], $home);
    unifiOnline($home);
    foreach (array_merge(['Source' => 1, 'UniFiHost' => '192.168.10.10', 'UniFiApiKey' => 'geheim123'], $props) as $k => $v) {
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
        $row = ['Name' => $name, 'MAC' => implode(':', str_split($mac, 2)), 'CountsPresence' => in_array($name, ['Max', 'Frau', 'Sohn'], true), 'MayOperate' => true];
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
// FRITZ!Box meldet Max kurz weg: egal
$w->phone('Max', false);
Kernel::advance(11 * 60);
check($w->p('P' . MAC['Max']) === true && !str_contains($pl(), 'Max: Handy nicht mehr'), 'FRITZ!Box-Aussetzer werden ignoriert, Max bleibt zuhause');
// Max geht wirklich (UniFi)
unifiOnline(['Frau', 'Sohn']);
Kernel::advance(20);
check(str_contains($pl(), 'Max: Handy nicht mehr im WLAN'), 'UniFi: Max nicht mehr verbunden');
Kernel::advance(10 * 60);
check($w->p('P' . MAC['Max']) === false && str_contains($pl(), 'Max gegangen'), 'nach Karenzzeit gegangen');
unifiOnline(['Max', 'Frau', 'Sohn']);
Kernel::advance(20);
check(str_contains($pl(), 'Max angekommen (Handy im WLAN'), 'Ankunft über UniFi');
// Seiten: mehr als 100 Geräte
$big = [];
for ($i = 0; $i < 100; $i++) {
    $big[] = ['macAddress' => sprintf('02:00:00:00:01:%02x', $i)];
}
Kernel::$httpReplies = [
    UNI . '/sites/site-1/clients?offset=0' => [200, json_encode(['offset' => 0, 'limit' => 100, 'count' => 100, 'totalCount' => 101, 'data' => $big])],
    UNI . '/sites/site-1/clients?offset=100' => [200, json_encode(['offset' => 100, 'limit' => 100, 'count' => 1, 'totalCount' => 101, 'data' => [['macAddress' => implode(':', str_split(MAC['Max'], 2))]]])]
];
$out = APRES_TestUniFi($w->presId);
check(str_contains($out, 'UniFi OK: 101 Geräte') && str_contains($out, 'Max (00:00:5E:00:53:01): im WLAN') && str_contains($out, 'Frau (00:00:5E:00:53:02): nicht verbunden'), 'Test-Knopf: zweite Seite gelesen, je Person sichtbar');
// Status ohne Zugangsdaten
$w->pres->_setProperty('UniFiApiKey', '');
$w->pres->ApplyChanges();
check($w->pres->_status() === 202, 'ohne API-Schlüssel: Hinweis im Status');

scenario('62. UniFi fällt aus: FRITZ!Box springt als Reserve ein, ohne Mischung (v1.9)');
$w = unifiWorld('2026-12-10 10:00:00', ['Max']);
$pl = fn () => $w->p('Protokoll');
unifiOnline(['Max'], 0, 0);
Kernel::advance(30);
check($w->p('Quelle') === 'UniFi', 'ein, zwei Fehlversuche: noch UniFi (kein Hin und Her)');
Kernel::advance(60);
check($w->p('Quelle') === 'FRITZ!Box (Reserve)' && $w->p('Verbindung') === true, 'nach über 60 s: FRITZ!Box als Reserve');
check(str_contains($pl(), 'UniFi nicht erreichbar (keine Verbindung zu https://192.168.10.10:11443') && str_contains($pl(), 'FRITZ!Box springt als Reserve ein'), 'Wechsel mit Grund im Protokoll');
check($w->p('P' . MAC['Max']) === true, 'Max laut FRITZ!Box weiter zuhause');
unifiOnline(['Max']);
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
$w = unifiWorld('2026-12-10 10:00:00', ['Max']);
$geo = geofence($w, ['Max']);
$pl = fn () => $w->p('Protokoll');
// a) WLAN weg, Geofence zuhause: nach Karenzzeit (10) noch zuhause, nach 20 min gegangen (Nachbar)
unifiOnline([]);
Kernel::advance(11 * 60);
check($w->p('P' . MAC['Max']) === true && str_contains($pl(), 'Geofence meldet zuhause. Zählt weiter als zuhause, längstens bis 10:20'), 'nach Karenzzeit: Geofence hält Max zuhause, mit Uhrzeit');
check($w->state() === 'Unscharf', 'Anlage bleibt unscharf');
Kernel::advance(10 * 60);
check($w->p('P' . MAC['Max']) === false && str_contains($pl(), 'Max gegangen (Handy seit 10:00 nicht im WLAN, Geofence-Überbrückung 20 min abgelaufen)'), 'nach 20 min entscheidet das WLAN allein');
check($w->state() !== 'Unscharf', 'danach automatisch scharf: ' . $w->state());
// b) Ankunft nur über das WLAN
$w->alarm->RequestAction('Modus', 0);
SetValue($geo['Max'], false);
Kernel::flush();
SetValue($geo['Max'], true);
Kernel::flush();
Kernel::advance(30);
check($w->p('P' . MAC['Max']) === false && str_contains($pl(), 'Max im Umfeld (Geofence betreten), Ankunft erwartet bis'), 'Geofence allein meldet keine Ankunft, nur „im Umfeld“');
unifiOnline(['Max']);
Kernel::advance(20);
check($w->p('P' . MAC['Max']) === true && str_contains($pl(), 'Max angekommen'), 'Ankunft über das WLAN');
// c) Aussetzer 15 min mit Geofence: kein Gehen, als überbrückt protokolliert
unifiOnline([]);
Kernel::advance(15 * 60);
unifiOnline(['Max']);
Kernel::advance(20);
check($w->p('P' . MAC['Max']) === true && str_contains($pl(), 'Geofence hat überbrückt') && !str_contains($pl(), 'Max angekommen (Handy im WLAN, war 15'), 'nach 15 min zurück: überbrückt, keine neue Ankunft');
// d) Geofence verlassen während der Überbrückung: sofort gegangen
unifiOnline([]);
Kernel::advance(12 * 60);
SetValue($geo['Max'], false);
Kernel::flush();
check($w->p('P' . MAC['Max']) === false && str_contains($pl(), 'Geofence meldet weg)'), 'Geofence verlassen nach Karenzzeit: sofort gegangen');
// e) Geofence weg beim Gehen: normale Karenzzeit
unifiOnline(['Max']);
Kernel::advance(20);
unifiOnline([]);
Kernel::advance(11 * 60);
check($w->p('P' . MAC['Max']) === false && str_contains($pl(), 'Karenzzeit 10 min)'), 'Geofence sagt weg: wie bisher nach der Karenzzeit');
// f) Einstellungen: Überbrückungszeit und Geofence aus
unifiOnline(['Max']);
Kernel::advance(20);
SetValue($geo['Max'], true);
Kernel::flush();
$w->pres->RequestAction('CfgGeofenceBridge', 45);
unifiOnline([]);
Kernel::advance(40 * 60);
check($w->p('P' . MAC['Max']) === true, 'Überbrückung 45 min einstellbar: nach 40 min noch zuhause');
Kernel::advance(6 * 60);
check($w->p('P' . MAC['Max']) === false, 'nach 45 min gegangen');
unifiOnline(['Max']);
Kernel::advance(20);
$w->pres->RequestAction('CfgUseGeofence', false);
unifiOnline([]);
Kernel::advance(11 * 60);
check($w->p('P' . MAC['Max']) === false, 'Geofence aus: nur WLAN');
$persons = json_decode(APRES_GetPersons($w->presId), true);
check(count($persons) === 5, 'GetPersons liefert alle Personen');

scenario('64. UniFi mit lokalem Benutzer statt API-Schlüssel (ältere Versionen) (v1.9)');
$base = 'https://192.168.10.10:11443';
$sta = fn (array $names) => [200, json_encode(['meta' => ['rc' => 'ok'], 'data' => array_map(fn ($n) => ['mac' => strtolower(implode(':', str_split(MAC[$n], 2)))], $names)])];
$w = new World('2026-12-10 10:00:00', [], ['Max']);
Kernel::$httpReplies = [
    $base . '/api/auth/login' => [200, '{}', ['HTTP/1.1 200 OK', 'Set-Cookie: TOKEN=abc123; path=/; HttpOnly', 'X-CSRF-Token: csrf9']],
    $base . '/proxy/network/api/s/default/stat/sta' => $sta(['Max'])
];
foreach (['Source' => 1, 'UniFiHost' => 'https://192.168.10.10/', 'UniFiAuth' => 1, 'UniFiUser' => 'symcon', 'UniFiPassword' => 'pw'] as $k => $v) {
    $w->pres->_setProperty($k, $v);
}
$w->pres->ApplyChanges();
$sta1 = array_values(array_filter(Kernel::$http, fn ($h) => str_contains($h['url'], 'stat/sta')));
check(count($sta1) === 1 && in_array('Cookie: TOKEN=abc123', $sta1[0]['options'][CURLOPT_HTTPHEADER], true), 'Anmeldung, dann Abfrage mit Sitzungs-Cookie');
check($w->p('Quelle') === 'UniFi' && $w->p('P' . MAC['Max']) === true, 'Max über stat/sta zuhause');
Kernel::$httpReplies[$base . '/proxy/network/api/s/default/stat/sta'] = [401, '{}'];
$logins = count(array_filter(Kernel::$http, fn ($h) => str_contains($h['url'], 'auth/login')));
Kernel::advance(15);
check(count(array_filter(Kernel::$http, fn ($h) => str_contains($h['url'], 'auth/login'))) === $logins + 1, 'Sitzung abgelaufen (401): meldet sich neu an');

scenario('65. Im Umfeld: eigene Variable, Ankunft erwartet verlängert die Eingangsverzögerung, Überbrückung 0 = unbegrenzt (v1.9.1)');
$w = unifiWorld('2026-12-10 18:00:00', ['Max']);
$geo = geofence($w, ['Max']);
$pl = fn () => $w->p('Protokoll');
$umfeld = fn () => $w->p('U' . MAC['Max']);
check($umfeld() === true, 'Variable „Max im Umfeld“ folgt dem Geofence');
check(@IPS_GetObjectIDByIdent('U' . MAC['Frau'], $w->presId) === false, 'ohne Geofence keine Umfeld-Variable');
// Max geht, Anlage wird scharf
unifiOnline([]);
SetValue($geo['Max'], false);
Kernel::flush();
check($umfeld() === false, 'Geofence verlassen: nicht mehr im Umfeld');
Kernel::advance(12 * 60);
check($w->state() === 'Abwesend scharf', 'Abwesend scharf');
// a) Max kommt ins Umfeld, Tür nach 1 min, WLAN nach 2 min: entschärft, kein Alarm
Kernel::advance(3600);
SetValue($geo['Max'], true);
Kernel::flush();
check($w->p('AnkunftErwartet') === true && $umfeld() === true && str_contains($pl(), 'Max im Umfeld (Geofence betreten), Ankunft erwartet bis 19:17'), 'im Umfeld: Ankunft erwartet bis (Wartezeit 5 min)');
check($w->state() === 'Abwesend scharf' && $w->p('P' . MAC['Max']) === false, 'Geofence entschärft nichts und macht nicht anwesend');
check(str_contains($w->a('Protokoll'), 'Max im Umfeld, Ankunft erwartet'), 'auch im Protokoll der Alarmzentrale');
Kernel::advance(60);
$w->open('Haustür');
check($w->state() === 'Eingangsverzögerung' && str_contains($w->a('Protokoll'), 'Max im Umfeld: Wartezeit bis 19:17:00 statt 30 s'), 'Haustür: Wartezeit statt 30 s');
$w->close('Haustür');
Kernel::advance(60);
check($w->state() === 'Eingangsverzögerung', 'nach 60 s (länger als 30 s): noch kein Alarm');
unifiOnline(['Max']);
Kernel::advance(10);
check($w->state() === 'Unscharf' && $w->a('Alarm') === false, 'WLAN kommt: entschärft wie bisher');
check(str_contains($pl(), 'Max angekommen (Handy im WLAN, war 1 h') && str_contains($pl(), 'nach Betreten des Umfelds'), 'Ankunft mit Zeit seit Betreten des Umfelds');
check($w->p('AnkunftErwartet') === false, 'Ankunft erwartet wieder aus');
// b) Im Umfeld, aber kein WLAN: nach Ablauf Alarm, Protokoll "nicht angekommen"
unifiOnline([]);
SetValue($geo['Max'], false);
Kernel::flush();
Kernel::advance(12 * 60);
check($w->state() === 'Abwesend scharf', 'wieder scharf');
SetValue($geo['Max'], true);
Kernel::flush();
Kernel::advance(30);
$w->open('Haustür');
$w->close('Haustür');
Kernel::advance(4 * 60);
check($w->state() === 'Eingangsverzögerung', 'Wartezeit läuft noch');
Kernel::advance(60);
check($w->state() === 'Alarm', 'kein WLAN bis Ablauf: Alarm wie bisher');
check(str_contains($pl(), 'Max war im Umfeld, aber nicht angekommen (kein WLAN bis'), 'Protokoll: war im Umfeld, nicht angekommen');
$w->alarm->RequestAction('Quittieren', 1);
// c) Urlaub: keine Verlängerung (dort entschärft das WLAN ohnehin nicht)
unifiOnline([]);
SetValue($geo['Max'], false);
Kernel::flush();
$w->alarm->RequestAction('Modus', 3);
Kernel::advance(12 * 60);
SetValue($geo['Max'], true);
Kernel::flush();
$before = substr_count($w->a('Protokoll'), 'Wartezeit bis');
check($w->state() === 'Urlaub scharf', 'Urlaub scharf');
$w->open('Haustür');
check($w->state() === 'Eingangsverzögerung' && substr_count($w->a('Protokoll'), 'Wartezeit bis') === $before && str_contains($w->a('Protokoll'), 'Eingangsverzögerung 30 s'), 'Urlaub: normale Eingangsverzögerung 30 s');
$w->alarm->RequestAction('Quittieren', 1);
// d) Wartezeit 0 = aus
$w->pres->RequestAction('CfgZoneArrivalWait', 0);
SetValue($geo['Max'], false);
Kernel::flush();
SetValue($geo['Max'], true);
Kernel::flush();
check($w->p('AnkunftErwartet') === false && str_contains($pl(), 'Max im Umfeld (Geofence betreten)'), 'Wartezeit 0: nur Umfeld, keine erwartete Ankunft');
// e) Überbrückung 0 = unbegrenzt
unifiOnline(['Max']);
Kernel::advance(20);
$w->pres->RequestAction('CfgGeofenceBridge', 0);
unifiOnline([]);
Kernel::advance(3 * 3600);
check($w->p('P' . MAC['Max']) === true && str_contains($pl(), 'Zählt weiter als zuhause, bis der Geofence „weg“ meldet'), 'Überbrückung 0: nach 3 h noch zuhause');
SetValue($geo['Max'], false);
Kernel::flush();
check($w->p('P' . MAC['Max']) === false && str_contains($pl(), 'Geofence meldet weg)'), 'Geofence weg: sofort gegangen');

scenario('66. Alexa: abschließen = scharf, aufschließen (Sprach-PIN in Alexa) = unscharf (v1.9.2)');
$w = new World('2026-12-10 14:00:00', [], ['Max']);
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
// nachts: Nacht (Max zuhause)
$w = new World('2026-12-10 23:30:00', [], ['Max']);
$w->alarm->RequestAction('AlexaSchloss', true);
Kernel::advance(5);
check($w->state() === 'Nacht scharf' && str_contains($w->a('Protokoll'), 'Alexa: scharf schalten (Nacht)'), 'in der Nachtzeit abschließen: Nacht scharf');
// fester Modus
$w->alarm->RequestAction('Modus', 0);
$w->alarm->RequestAction('CfgAlexaArmMode', 1);
$w->alarm->RequestAction('AlexaSchloss', true);
check($w->state() === 'Ausgangsverzögerung', 'Modus fest auf Abwesend: auch nachts Abwesend');

scenario('67. Eigener Geofence-WebHook: EgiGeoZone ruft die Anwesenheit direkt auf, alles im Protokoll (v1.9.3)');
function hook(World $w, array $post, array $get = [], ?string $user = 'geo', ?string $pw = 'geheim-geheim', string $remote = '192.168.10.20', ?string $forwarded = null): string
{
    $_SERVER['REQUEST_METHOD'] = 'POST';
    unset($_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'], $_SERVER['HTTP_X_FORWARDED_FOR']);
    $_SERVER['REMOTE_ADDR'] = $remote;
    if ($forwarded !== null) {
        $_SERVER['HTTP_X_FORWARDED_FOR'] = $forwarded;
    }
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
$w = unifiWorld('2026-12-10 13:00:00', ['Max']);
$wh = Kernel::createInstance(0, 'WebHook Control', '{015A6EB8-D6E5-4B93-B496-0D3F77AE9FE1}', ['Hooks' => json_encode([['Hook' => '/hook/egigeozone', 'TargetID' => 4711]])]);
$w->pres->ApplyChanges();
$hooks = json_decode(IPS_GetProperty($wh, 'Hooks'), true);
check(count($hooks) === 2 && $hooks[1] === ['Hook' => '/hook/alarmanlage-geo', 'TargetID' => $w->presId] && $hooks[0]['Hook'] === '/hook/egigeozone', 'WebHook /hook/alarmanlage-geo eingetragen, fremder Hook bleibt');
$w->pres->ApplyChanges();
check(count(json_decode(IPS_GetProperty($wh, 'Hooks'), true)) === 2, 'kein doppelter Eintrag');
$pl = fn () => $w->p('Protokoll');
$egi = fn (int $entry) => ['name' => 'Zuhause', 'id' => '1', 'device' => 'a1b2c3d4e5', 'entry' => (string) $entry, 'date' => date('Y-m-d\TH:i:s') . ' 0000', 'latitude' => '50.1', 'longitude' => '7.6'];
// ohne Benutzer/Passwort im Modul
$out = hook($w, $egi(0), ['person' => 'Max']);
check(str_contains($pl(), 'Geofence-Aufruf abgelehnt: Die gemeinsame Anmeldung ist nicht eingerichtet') && !str_contains($pl(), 'a1b2c3d4e5'), 'ohne Zugangsdaten im Modul: abgelehnt, ohne Gerätekennung im Protokoll');
$w->pres->_setProperty('GeoUser', 'geo');
$w->pres->_setProperty('GeoPassword', 'geheim-geheim');
$w->pres->ApplyChanges();
// falsches Passwort
hook($w, $egi(0), ['person' => 'Max'], 'geo', 'falsch');
check(str_contains($pl(), 'Geofence-Aufruf abgelehnt: Benutzer oder Passwort falsch'), 'falsches Passwort im Protokoll');
hook($w, $egi(0), ['person' => 'Max'], null);
check(str_contains($pl(), 'abgelehnt: ohne Schlüssel und ohne Anmeldung'), 'ohne Anmeldung im Protokoll');
// nicht zuordenbar
hook($w, $egi(0));
check(str_contains($pl(), 'Geofence-Aufruf ohne Zuordnung (Gerät keiner Person zugeordnet') && !str_contains($pl(), 'a1b2c3d4e5') && str_contains(implode("\n", Kernel::$log), 'a1b2c3d4e5'), 'unbekanntes Gerät: Geräte-ID nur im Debug, nicht im Protokoll');
hook($w, $egi(0), ['person' => 'Mieke']);
check(str_contains($pl(), 'Name nicht in der Personenliste'), 'falscher Name im Protokoll');
check(@IPS_GetObjectIDByIdent('U' . MAC['Max'], $w->presId) === false, 'noch keine Umfeld-Variable');
// richtig: Max verlässt die Zone (POST-Daten wie EgiGeoZone, Person in der Adresse)
$out = hook($w, $egi(0), ['person' => 'Max']);
check(str_starts_with($out, 'OK: Max nicht im Umfeld') && str_contains($pl(), 'Geofence-Aufruf Max: Zone „Zuhause“ verlassen') && str_contains($pl(), 'Mitte der Zone laut App 50.1000, 7.6000 (Standort des Handys nicht mitgeschickt)') && !str_contains($pl(), 'latitude'), 'Zone verlassen erkannt (entry=0 im POST), Koordinaten als Mitte der Zone bezeichnet');
check($w->p('U' . MAC['Max']) === false, 'Umfeld-Variable angelegt: nicht im Umfeld');
unifiOnline([]);
Kernel::advance(11 * 60);
check($w->p('P' . MAC['Max']) === false && $w->state() !== 'Unscharf', 'WLAN weg + Zone verlassen: gegangen, Anlage wird scharf');
Kernel::advance(120);
// Betreten über event=enter in der Adresse (falls die App kein entry schickt)
$out = hook($w, ['name' => 'Zuhause', 'device' => 'a1b2c3d4e5'], ['person' => 'max', 'event' => 'enter']);
check($w->p('U' . MAC['Max']) === true && $w->p('AnkunftErwartet') === true && str_contains($pl(), 'Max im Umfeld (Geofence betreten), Ankunft erwartet'), 'event=enter: im Umfeld, Ankunft erwartet');
check($w->state() === 'Abwesend scharf' && $w->p('P' . MAC['Max']) === false, 'Geofence-Aufruf entschärft nichts');
$w->open('Haustür');
check(str_contains($w->a('Protokoll'), 'Max im Umfeld: Wartezeit bis'), 'Haustür: Wartezeit gilt auch mit WebHook');
unifiOnline(['Max']);
Kernel::advance(10);
check($w->state() === 'Unscharf', 'WLAN kommt: entschärft');
$w->close('Haustür');
// Zuordnung über Geräte-ID, Zone filtern, Richtung unklar
$persons = json_decode($w->pres->_getProperty('Persons'), true);
foreach ($persons as &$row) {
    if ($row['Name'] === 'Max') {
        $row['GeoDevice'] = 'A1B2C3D4E5';
    }
}
unset($row);
$w->pres->_setProperty('Persons', json_encode($persons));
$w->pres->_setProperty('GeoZone', 'Zuhause');
$w->pres->ApplyChanges();
Kernel::advance(5);
$out = hook($w, $egi(0));
check(str_starts_with($out, 'OK: Max') && str_contains($pl(), 'Geofence-Aufruf Max: Zone „Zuhause“ verlassen'), 'Zuordnung über Geräte-ID (ohne person=)');
hook($w, array_merge($egi(1), ['name' => 'Büro']));
check(str_contains($pl(), 'Zone „Büro“ ist nicht „Zuhause“, ignoriert') && $w->p('U' . MAC['Max']) === false, 'andere Zone wird ignoriert');
hook($w, ['device' => 'a1b2c3d4e5', 'name' => 'Zuhause']);
check(str_contains($pl(), 'Betreten/Verlassen nicht erkannt'), 'ohne Richtung: Hinweis im Protokoll');
$w->pres->RequestAction('CfgLogWlan', false);
check(str_contains($pl(), 'Geo-Aufruf') && str_contains($pl(), 'Betreten/Verlassen nicht erkannt'), 'Aufrufe stehen auch ohne WLAN-Details im Protokoll');
// Geofence-Variable ändert sich nach dem letzten Aufruf: sie zählt (ab v2.0.5 die neuere Angabe)
Kernel::advance(1);
$geo = geofence($w, ['Max']);
check($w->p('U' . MAC['Max']) === true, 'neuere Variable zählt vor dem älteren Aufruf');
// Formular zeigt die Adresse
$form = json_encode(json_decode($w->pres->GetConfigurationForm(), true), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
check(str_contains($form, '/hook/alarmanlage-geo?key=') && str_contains($form, '&event=enter') && !str_contains($form, '%HOOKURL%'), 'Formular zeigt die Hook-Adresse');
$cc = Kernel::createInstance(0, 'Connect', '{9486D575-BE8C-4ED8-B5B5-20930E26DE6F}');
$form = json_encode(json_decode($w->pres->GetConfigurationForm(), true), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
check(str_contains($form, 'https://abc123.ipmagic.de/hook/alarmanlage-geo?key='), 'mit Connect: volle Adresse');
// Hook abschalten
$w->pres->_setProperty('GeoHookEnabled', false);
$w->pres->ApplyChanges();
check(count(json_decode(IPS_GetProperty($wh, 'Hooks'), true)) === 1, 'WebHook aus: wieder ausgetragen');

scenario('68. Meldewege je Art einstellbar: welcher Weg bei Alarm, welcher bei Hinweisen (v1.9.4)');
$w = new World('2026-12-10 12:00:00', ['UseTelegram' => true, 'TelegramToken' => '123:ABC', 'TelegramChatIDs' => '111', 'UsePushover' => true, 'PushoverToken' => 'tok', 'PushoverUser' => 'usr']);
$pushover = fn () => array_values(array_filter(Kernel::$http, fn ($h) => str_contains($h['url'], 'pushover')));
$w->alarm->RequestAction('CfgBatteryDelay', 0);
// ab v1.9.13 dieselbe Batterie nur einmal pro Tag: vorher einen Tag weiterspulen
$info = function () use ($w) { Kernel::advance(86400 + 60); $w->set($w->maint['Küche']['LOW_BAT'], true); };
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
Kernel::$fritzActive[MAC['Max']] = true; // Handy verbindet sich gerade, aktive Abfrage findet es
$w->press();
check($w->state() === 'Unscharf', 'mit Handy im WLAN: entschärft');
$w = new World('2026-12-07 22:59:30', ['ButtonDisarmMode' => 2], ['Max']);
Kernel::advance(60);
$w->press();
check($w->state() === 'Nacht scharf', 'Modus 2: Nacht scharf bleibt beim Tastendruck');
$w->set($w->button, false);
Kernel::$fritzActive[MAC['Max']] = false;
$w->phone('Max', false);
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

scenario('77. Geofence-WebHook: Sperre nach Fehlversuchen, Wartezeit begrenzt (v1.9.5, M5)');
$w = unifiWorld('2026-12-10 13:00:00', ['Max']);
Kernel::createInstance(0, 'WebHook Control', '{015A6EB8-D6E5-4B93-B496-0D3F77AE9FE1}', ['Hooks' => '[]']);
$w->pres->_setProperty('GeoUser', 'geo');
$w->pres->_setProperty('GeoPassword', 'geheim-geheim');
$w->pres->ApplyChanges();
for ($i = 0; $i < 5; $i++) {
    hook($w, ['entry' => '1'], ['person' => 'Max'], 'geo', 'falsch' . $i);
}
$pl = $w->p('Protokoll');
check(substr_count($pl, 'Geofence-Aufruf abgelehnt') === 2 && str_contains($pl, 'nach 5 Fehlversuchen in 10 min für 15 min gesperrt'), 'nur die ersten 2 Fehlversuche einzeln, nach 5 gesperrt');
$out = hook($w, ['entry' => '0'], ['person' => 'Max']);
check(str_contains($out, 'Zu viele Fehlversuche'), 'gesperrt: auch richtige Anmeldung wird 15 min abgewiesen');
Kernel::advance(901);
$out = hook($w, ['entry' => '0'], ['person' => 'Max']);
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

scenario('79. Kleinigkeiten: Sabotage gesperrt angezeigt, Zielnummern, Musiktest (v1.9.5, C2-C6)');
$w = new World('2026-12-07 12:00:00', ['MaxFalseTriggers' => 1]);
$w->alarm->RequestAction('Modus', 2);
Kernel::flush();
$w->set($w->maint['Küche']['SABOTAGE'], true);
Kernel::advance(181); // Alarmdauer vorbei, wieder Nacht scharf
$w->set($w->maint['Küche']['SABOTAGE'], false);
$w->set($w->maint['Küche']['SABOTAGE'], true);
check(str_contains($w->a('GesperrteMelder'), 'Sabotage Küche'), 'gesperrter Sabotage-Melder steht in „Gesperrte Melder“: ' . $w->a('GesperrteMelder'));
$w->alarm->_setProperty('CallNumbers', 'Max2 0171 1234567, 0160 7654321, Oma: 030 12345');
$w->alarm->ApplyChanges();
$numbers = (fn () => $this->CallNumbers())->call($w->alarm);
check($numbers === [['name' => 'Max2', 'number' => '01711234567'], ['name' => '01607654321', 'number' => '01607654321'], ['name' => 'Oma', 'number' => '03012345']], 'Name mit Ziffer und Nummer mit Leerzeichen richtig getrennt');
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
$w->pres->_setProperty('Persons', json_encode(array_map(fn ($n) => ['Name' => $n, 'MAC' => implode(':', str_split(MAC[$n], 2)), 'CountsPresence' => true, 'MayOperate' => true], ['Max', 'Frau', 'Sohn'])));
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
$w->alarm->_setProperty('AnnounceSendVolume', 2);
$k->alarm->_setProperty('AnnounceSendVolume', 2);
$eg = echoDevice('Echo EG', 30);
$kg = echoDevice('Echo KG', 25);
$w->alarm->_setProperty('AnnounceDevices', json_encode([['Name' => 'EG', 'InstanceID' => $eg]]));
$w->alarm->ApplyChanges();
$k->alarm->_setProperty('AnnounceDevices', json_encode([['Name' => 'KG', 'InstanceID' => $kg]]));
$k->alarm->ApplyChanges();
$k->alarm->RequestAction('Modus', 1);
check(count(echoCalls('TextToSpeechEx(' . $kg . ', Alarmanlage Abwesend wird in 60 Sekunden scharf., ' . $kg . ', volume=40)')) === 1, 'getrennte Echos: Ansage ohne Wohnung, nur auf dem Echo im Keller');
check(count(echoCalls('TextToSpeechEx(' . $eg)) === 0, 'Echo im Erdgeschoss bleibt still');
$k->alarm->RequestAction('Modus', 0);
Kernel::advance(30);
// Gemeinsame Ansage: beide tragen auch den Echo EG ein
$k->alarm->_setProperty('AnnounceDevices', json_encode([['Name' => 'KG', 'InstanceID' => $kg], ['Name' => 'EG', 'InstanceID' => $eg]]));
$k->alarm->ApplyChanges();
Kernel::$echo = [];
$k->alarm->RequestAction('Modus', 1);
check(count(Kernel::$echo) === 1 && count(echoCalls('TextToSpeechEx(' . $kg . ', Keller: Alarmanlage Abwesend wird in 60 Sekunden scharf., ' . $kg . '+' . $eg . ', volume=40)')) === 1, 'gemeinsamer Echo: Ansage auf beiden Echos mit „Keller:“');
$w->alarm->RequestAction('Modus', 1);
check(count(echoCalls('TextToSpeechEx(' . $eg . ', Erdgeschoss: Alarmanlage Abwesend wird')) === 1, 'Erdgeschoss sagt auf dem gemeinsamen Echo „Erdgeschoss:“ an');
check(count(array_filter(Kernel::$log, fn ($l) => str_contains($l, 'spricht noch, warte'))) === 1, 'zweite Wohnung wartet, bis der Echo die erste Ansage gesprochen hat');
Kernel::advance(40);
check(echoVolume($eg) === 30, 'Lautstärke danach wieder auf 30 % (nicht auf der Ansagelautstärke hängen geblieben)');
check(echoVolume($kg) === 25, 'Echo im Keller wieder auf 25 %');
// Platzhalter {wohnung}
$k->alarm->RequestAction('CfgTextDisarmed', 'Alarmanlage {wohnung} ist aus.');
$k->alarm->RequestAction('Modus', 0);
check(count(echoCalls('Alarmanlage Keller ist aus., ' . $kg . '+' . $eg)) === 1, 'Platzhalter {wohnung} im Text: kein doppelter Name');

scenario('83. Zwei Wohnungen: Klingel, Kamera, Geofence-Adresse und Personen in beiden Listen (v1.9.6)');
$w = cameraWorld('2026-12-18 10:00:00', []);
$w->alarm->_setProperty('MessageLabel', 'Erdgeschoss');
$w->alarm->ApplyChanges();
$k = new Keller($w);
$voipEG = Kernel::createInstance(0, 'VoIP EG', '{VOIP}');
$socket = Kernel::createInstance(0, 'Client Socket', '{3CFF0FD9-E306-41DB-9B5A-9D06D38576C3}', ['Host' => '192.168.10.99', 'Port' => 1012, 'Open' => true]);
$bellEG = new Klingel($eId = Kernel::createInstance(0, 'Klingel EG', '{CD23C559-729E-44C1-A6DB-2C69C34EEE19}'));
Kernel::$objects[$eId]['parentIO'] = $socket;
$bellEG->Create();
$bellEG->_setProperty('VoIPInstance', $voipEG);
$bellEG->_setProperty('AlarmInstance', $w->alarmId);
$bellEG->_setProperty('TextScript', 'Klingel Max, {zeit}');
$bellEG->ApplyChanges();
$bellKG = new Klingel($kId = Kernel::createInstance(0, 'Klingel KG', '{CD23C559-729E-44C1-A6DB-2C69C34EEE19}'));
Kernel::$objects[$kId]['parentIO'] = $socket;
$bellKG->Create();
$bellKG->_setProperty('Number', '03023125001');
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
check(str_contains($w->a('Protokoll'), 'Klingel Max') && !str_contains($k->a('Protokoll'), 'Klingel Max'), 'Klingeln EG steht nur im Protokoll EG');
$photos = telegramPhotos();
check(count($photos) > 0 && str_starts_with((string) $photos[0]['options'][CURLOPT_POSTFIELDS]['caption'], 'Erdgeschoss: Klingel Max'), 'Kamerabild mit „Erdgeschoss: Klingel Max“');
Kernel::advance(40);
$bellKG->ReceiveData(json_encode(['DataID' => '{018EF6B5-AB94-40C6-AA53-46943E824ACF}', 'Buffer' => "18.12.26 10:01:00;CALL;0;12;03023125001;03023125002;SIP1;\r\n"]));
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
$k->pres->ApplyChanges();
check(substr_count((string) GetValue(IPS_GetObjectIDByIdent('Protokoll', $k->presId)), 'andere Wohnung). Diese Anwesenheit nutzt') === 1, 'Hinweis dazu nur einmal, nicht bei jedem Übernehmen');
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
$w = new World('2026-12-18 10:00:00', ['NightAuto' => false], ['Max', 'Mutter', 'Vater']);
$w->pres->_setProperty('Persons', $guestRows());
$w->pres->ApplyChanges();
$k = new Keller($w, ['NightAuto' => false, 'AutoArmAway' => false]);
$k->pres->ApplyChanges();
check(!str_contains($k->pres->_value('Protokoll'), 'Vater steht auch in') && !str_contains($w->pres->_value('Protokoll'), 'Mutter steht auch in'), 'Gast in der anderen Wohnung: kein Hinweis „steht auch in“');
$list = json_decode($w->pres->GetPersons(), true);
$mother = array_values(array_filter($list, fn ($p) => $p['name'] === 'Mutter'))[0];
check($mother['doorOnly'] === true && $mother['counts'] === false && $mother['mayOperate'] === false, 'Nur Türfreigabe übersteuert „zählt“ und „darf bedienen“');
check($w->p('AnzahlZuhause') === 1, 'nur Max zählt (Gäste im WLAN zählen nicht)');
$w->phone('Max', false);
Kernel::advance(11 * 60);
check($w->p('Anwesend') === false && $w->p('BerechtigtImWLAN') === false, 'Max weg: niemand zuhause, Gäste-Handys blockieren nichts');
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
// Max kommt während der Freigabe heim: entschärft wie immer
$w->phone('Max', true);
$w->open('Haustür');
check($w->state() === 'Unscharf', 'Bewohner kommt während einer Türfreigabe: entschärft wie gewohnt');
$w->close('Haustür');
// Trotzdem scharf markiert Gäste nicht als vergessen
$w->alarm->RequestAction('TrotzdemScharf', 1);
$list = json_decode($w->pres->GetPersons(), true);
$forgot = array_column($list, 'forgotten', 'name');
check($forgot['Max'] === true && $forgot['Mutter'] === false, '„Trotzdem scharf“: Max vergessen markiert, Gast nicht');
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
// Kellerseite: dieselbe Einstellung andersrum (Max als Gast im Keller)
$k->pres->_setProperty('Persons', json_encode([
    ['Name' => 'Mutter', 'MAC' => implode(':', str_split(MAC['Mutter'], 2)), 'CountsPresence' => true, 'MayOperate' => true],
    ['Name' => 'Max', 'MAC' => implode(':', str_split(MAC['Max'], 2)), 'CountsPresence' => false, 'MayOperate' => false, 'DoorOnly' => true]
]));
$k->pres->ApplyChanges();
$k->alarm->RequestAction('Modus', 1);
Kernel::advance(61);
$w->set($k->door, 1);
$k->alarm->RequestAction('TuerFreigabe', 1);
check($k->state() === 'Abwesend scharf' && $k->a('Abwesend') === true && str_contains($k->a('Protokoll'), 'Gast im WLAN: Max'), 'umgekehrt: Max öffnet die Kellertür, Keller bleibt Abwesend scharf');

scenario('85. Zwei Wohnungen: Bewohner versehentlich ohne Haken bzw. als Gast (v1.9.8)');
$row = fn (string $n, bool $c, bool $o, bool $d = false) => ['Name' => $n, 'MAC' => implode(':', str_split(MAC[$n], 2)), 'CountsPresence' => $c, 'MayOperate' => $o, 'DoorOnly' => $d];
$w = new World('2026-12-18 10:00:00', ['NightAuto' => false], ['Max', 'Frau']);
$w->pres->_setProperty('Persons', json_encode([$row('Max', false, false), $row('Frau', true, true, true)]));
$w->pres->_setAttribute('PersonState', '{}');
$w->pres->ApplyChanges();
$pl = fn () => (string) $w->pres->_value('Protokoll');
check($w->p('P' . MAC['Max']) === true && $w->p('AnzahlZuhause') === 0 && $w->p('BerechtigtImWLAN') === false, 'nachgestellt: Handy im WLAN, Person „Anwesend“, aber Summe 0 (Haken fehlen)');
check(str_contains($pl(), 'ACHTUNG: In dieser Anwesenheit zählt niemand zur Anwesenheit') && str_contains($pl(), 'Max (Haken „Zählt zur Anwesenheit“ aus)') && str_contains($pl(), 'Frau (Nur Türfreigabe)'), 'Warnung im Protokoll, wenn niemand zählt, mit Grund je Person');
check(str_contains($pl(), 'Max: Start, Handy im WLAN, zählt nicht zur Anwesenheit und darf nicht bedienen'), 'Startzeile sagt nicht mehr „zählt als zuhause“, wenn die Haken fehlen');
check(str_contains(json_encode(json_decode((string) $w->pres->GetConfigurationForm(), true), JSON_UNESCAPED_UNICODE), 'zählt niemand zur Anwesenheit'), 'Warnung auch im Formular');
$w->pres->_setProperty('Persons', json_encode([$row('Max', true, true), $row('Frau', true, true, true)]));
$w->pres->ApplyChanges();
Kernel::advance(20);
check($w->p('AnzahlZuhause') === 1 && $w->p('Anwesend') === true && $w->p('BerechtigtImWLAN') === true, 'Haken richtig gesetzt: Max zählt wieder');
$before = substr_count($pl(), 'zählt niemand zur Anwesenheit');
$w->pres->ApplyChanges();
check(substr_count($pl(), 'zählt niemand zur Anwesenheit') === $before, 'keine Warnung, sobald jemand zählt');
$w->phone('Max', false);
Kernel::advance(11 * 60);
check(str_contains($pl(), 'Niemand mehr zuhause (im WLAN, zählen aber nicht zur Anwesenheit: Frau (nur Türfreigabe))'), '„Niemand mehr zuhause“ nennt Handys, die im WLAN sind, aber nicht zählen');
// Hinweis bei Person in beiden Listen nennt beide Instanzen und sagt, wo was zu ändern ist
$k = new Keller($w, ['NightAuto' => false]);
$k->pres->_setProperty('Persons', json_encode([$row('Max', true, true), $row('Vater', true, true)]));
$k->pres->ApplyChanges();
$kp = (string) $k->pres->_value('Protokoll');
check(str_contains($kp, 'Max steht in dieser Anwesenheit') && str_contains($kp, '#' . $k->presId) && str_contains($kp, '#' . $w->presId) && str_contains($kp, 'Nicht in beiden ändern'), 'Hinweis „steht auch in“ nennt beide Instanzen und warnt, nicht in beiden zu ändern');

/** Handy ins WLAN bzw. aus dem WLAN, der Geofence der Person meldet dasselbe (Heimkehr und Gehen wie im Alltag). */
function phoneAndGeo(World $w, array $geo, string $name, bool $home): void
{
    if (isset($geo[$name])) {
        $w->set($geo[$name], $home);
    }
    $w->phone($name, $home);
}

scenario('86. Bei Ankunft automatisch entschärfen, ohne Türöffnen (v1.9.9)');
$w = new World('2026-12-18 10:00:00', ['NightAuto' => false], ['Max', 'Frau']);
check($w->alarm->_value('CfgAutoDisarmArrival') === false, 'Einstellung „Bei Ankunft automatisch entschärfen“ ist ab Werk aus (ab v1.9.21)');
$w->alarm->RequestAction('CfgAutoDisarmArrival', true);
$geo = geofence($w, ['Max', 'Frau', 'Sohn']);
$log = fn () => (string) $w->a('Protokoll');
$leaveAll = function () use ($w, $geo) {
    foreach (['Max', 'Frau', 'Sohn', 'Mutter', 'Vater'] as $n) {
        phoneAndGeo($w, $geo, $n, false);
    }
    Kernel::advance(11 * 60);
    Kernel::advance(61);
};
$leaveAll();
check($w->state() === 'Abwesend scharf', 'alle weg: Abwesend scharf');
Kernel::$notifications = [];
Kernel::advance(3600);
phoneAndGeo($w, $geo, 'Frau', true);
Kernel::advance(20);
check($w->state() === 'Unscharf' && $w->a('Abwesend') === false, 'Frau kommt ins WLAN (schon im Haus, keine Tür): unscharf, Ausgang Abwesend false');
check(str_contains($log(), 'Unscharf (Ankunft: Frau)'), 'Protokoll: „Unscharf (Ankunft: Frau)“');
check($w->notified('Frau ist zuhause'), 'Mitteilung wie beim WLAN-Entschärfen');
phoneAndGeo($w, $geo, 'Max', true);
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
phoneAndGeo($w, $geo, 'Sohn', true);
Kernel::advance(2);
check($w->state() === 'Unscharf' && $w->a('Alarm') === false, 'Sohn kommt während der Eingangsverzögerung ins WLAN: unscharf, kein Alarm');
$w->close('Haustür');

// Alarm läuft: nicht stillschweigend entschärfen
$leaveAll();
$w->open('Wohnzimmer');
check($w->state() === 'Alarm', 'Wohnzimmerfenster: Alarm');
Kernel::$notifications = [];
phoneAndGeo($w, $geo, 'Max', true);
Kernel::advance(20);
check($w->state() === 'Alarm' && $w->a('Alarm') === true, 'Max kommt während des Alarms: Alarm läuft weiter');
check(str_contains($log(), 'Max angekommen, Alarm läuft: nicht automatisch entschärft') && $w->notified('bitte „Quittieren“'), 'Protokoll und Mitteilung: bitte quittieren');
$w->alarm->RequestAction('Quittieren', 1);
$w->close('Wohnzimmer');

// Urlaub
$leaveAll();
$w->alarm->RequestAction('Modus', 0);
$w->alarm->RequestAction('Modus', 3);
Kernel::advance(61);
check($w->state() === 'Urlaub scharf', 'Urlaub scharf');
phoneAndGeo($w, $geo, 'Frau', true);
Kernel::advance(20);
check($w->state() === 'Urlaub scharf' && str_contains($log(), 'Frau angekommen, Urlaubsmodus: nicht automatisch entschärft'), 'Urlaub: Ankunft entschärft nicht automatisch');
$w->alarm->RequestAction('Quittieren', 1);

// Gastmodus
$leaveAll();
$w->alarm->RequestAction('Modus', 1);
Kernel::advance(61);
$w->alarm->RequestAction('Gastmodus', true);
phoneAndGeo($w, $geo, 'Max', true);
Kernel::advance(20);
check($w->state() === 'Abwesend scharf' && str_contains($log(), 'Max angekommen, Gastmodus an'), 'Gastmodus an: keine Automatik, bleibt scharf');
$w->alarm->RequestAction('Gastmodus', false);
$w->alarm->RequestAction('Quittieren', 1);

// Vergessenes Handy (Trotzdem scharf) entschärft nicht
phoneAndGeo($w, $geo, 'Max', false);
Kernel::advance(11 * 60);
phoneAndGeo($w, $geo, 'Sohn', true);
Kernel::advance(20);
$w->alarm->RequestAction('Modus', 0);
$w->alarm->RequestAction('TrotzdemScharf', 1);
Kernel::advance(61);
Kernel::advance(15 * 60);
check($w->state() === 'Abwesend scharf', 'Trotzdem scharf mit Sohns Handy im WLAN: bleibt Abwesend scharf (vergessenes Handy zählt nicht)');
$w->alarm->RequestAction('Quittieren', 1);

// Einstellung aus: wie bisher (erst Tür + Handy)
phoneAndGeo($w, $geo, 'Sohn', false);
Kernel::advance(11 * 60);
$w->alarm->RequestAction('CfgAutoDisarmArrival', false);
$w->alarm->RequestAction('Modus', 1);
Kernel::advance(61);
check($w->state() === 'Abwesend scharf', 'Abwesend scharf, Einstellung aus');
phoneAndGeo($w, $geo, 'Max', true);
Kernel::advance(20);
check($w->state() === 'Abwesend scharf', 'Einstellung aus: Ankunft allein entschärft nicht');
$w->open('Haustür');
check($w->state() === 'Unscharf', 'Einstellung aus: Haustür + Handy entschärft wie bisher');
$w->close('Haustür');

// Zwei Wohnungen: nur die eigene Anwesenheit zählt
$w = new World('2026-12-18 10:00:00', ['NightAuto' => false], ['Max', 'Frau']);
$w->pres->_setProperty('Persons', json_encode(array_map(fn ($n) => ['Name' => $n, 'MAC' => implode(':', str_split(MAC[$n], 2)), 'CountsPresence' => true, 'MayOperate' => true], ['Max', 'Frau'])
    + [2 => ['Name' => 'Mutter', 'MAC' => implode(':', str_split(MAC['Mutter'], 2)), 'CountsPresence' => false, 'MayOperate' => false, 'DoorOnly' => true]]));
$w->pres->ApplyChanges();
$k = new Keller($w, ['NightAuto' => false]);
$w->alarm->RequestAction('CfgAutoDisarmArrival', true);
$k->alarm->RequestAction('CfgAutoDisarmArrival', true);
$geo = [];
foreach ([$w->pres, $k->pres] as $pres) {
    $rows = json_decode($pres->_getProperty('Persons'), true);
    foreach ($rows as &$row) {
        $geo[$row['Name']] ??= Kernel::createVariable(0, '', 'Geofence ' . $row['Name'], VARIABLETYPE_BOOLEAN, false);
        $row['GeofenceID'] = $geo[$row['Name']];
    }
    unset($row);
    $pres->_setProperty('Persons', json_encode($rows));
    $pres->ApplyChanges();
}
Kernel::flush();
foreach (['Max', 'Frau', 'Mutter', 'Vater'] as $n) {
    $w->phone($n, false);
}
Kernel::advance(11 * 60);
$k->alarm->RequestAction('Modus', 1); // Eltern waren schon weg, als die KG-Instanz angelegt wurde
Kernel::advance(61);
check($w->state() === 'Abwesend scharf' && $k->state() === 'Abwesend scharf', 'EG und KG Abwesend scharf');
Kernel::advance(3600);
phoneAndGeo($w, $geo, 'Mutter', true);
Kernel::advance(20);
check($k->state() === 'Unscharf' && str_contains((string) $k->a('Protokoll'), 'Unscharf (Ankunft: Mutter)'), 'Mama kommt heim: KG unscharf');
check($w->state() === 'Abwesend scharf', 'EG bleibt Abwesend scharf (Mama ist dort nur Gast)');
phoneAndGeo($w, $geo, 'Vater', true);
Kernel::advance(20);
check($k->state() === 'Unscharf' && $w->state() === 'Abwesend scharf', 'Papa danach: KG bleibt unscharf, EG bleibt scharf');
phoneAndGeo($w, $geo, 'Max', true);
Kernel::advance(20);
check($w->state() === 'Unscharf' && str_contains((string) $w->a('Protokoll'), 'Unscharf (Ankunft: Max)'), 'Max kommt heim: EG unscharf');

scenario('87. Erkennung je Person: WLAN mit Geofence, nur WLAN, nur Geofence ohne WLAN (v1.9.9)');
$w = new World('2026-12-18 10:00:00', ['NightAuto' => false], ['Max', 'Sohn']);
$w->alarm->RequestAction('CfgAutoDisarmArrival', true);
$geoDev = Kernel::createInstance(0, 'Frau', '{EGIGEOZONE-DEVICE}');
$frauGeo = Kernel::createVariable($geoDev, 'Zuhause', 'Zuhause', VARIABLETYPE_BOOLEAN, false);
$sohnDev = Kernel::createInstance(0, 'Sohn', '{EGIGEOZONE-DEVICE}');
$sohnGeo = Kernel::createVariable($sohnDev, 'Zuhause', 'Zuhause', VARIABLETYPE_BOOLEAN, true);
$m = fn (string $n) => implode(':', str_split(MAC[$n], 2));
$w->pres->_setProperty('Persons', json_encode([
    ['Name' => 'Max', 'MAC' => $m('Max'), 'CountsPresence' => true, 'MayOperate' => true],
    ['Name' => 'Sohn', 'MAC' => $m('Sohn'), 'CountsPresence' => true, 'MayOperate' => true, 'Detection' => 1, 'GeofenceID' => $sohnGeo],
    ['Name' => 'Frau', 'MAC' => '', 'CountsPresence' => true, 'MayOperate' => true, 'Detection' => 2, 'GeofenceID' => $frauGeo]
]));
$w->pres->_setAttribute('PersonState', '{}');
$w->pres->ApplyChanges();
Kernel::flush();
$pl = fn () => (string) $w->pres->_value('Protokoll');
$frauKey = strtoupper(substr(md5('geo:Frau'), 0, 12));
check(@IPS_GetObjectIDByIdent('P' . $frauKey, $w->presId) !== false, '„Nur Geofence“ ohne MAC: Person wird trotzdem angelegt');
check($w->p('P' . $frauKey) === false && $w->p('AnzahlZuhause') === 2, 'Frau laut Geofence weg, Max und Sohn zuhause');
check(str_contains($pl(), 'Frau (nur Geofence): Start, Geofence „weg“'), 'Startzeile nennt „nur Geofence“');
// Frau ist ohne WLAN-Handy nie zuhause, auch wenn ihr Handy im WLAN wäre: kein Einfluss (keine MAC)
// Nur WLAN: Sohns Geofence sagt zuhause, WLAN weg -> trotzdem gegangen (keine Überbrückung)
$w->phone('Sohn', false);
Kernel::advance(11 * 60);
check($w->p('P' . MAC['Sohn']) === false && str_contains($pl(), 'Sohn gegangen') && !str_contains($pl(), 'Sohn: Handy seit'), '„Nur WLAN“: Geofence überbrückt nicht, Sohn gilt als gegangen');
// Max geht: Abwesend scharf
$w->phone('Max', false);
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
check($w->state() === 'Abwesend scharf' && str_contains((string) $w->a('Protokoll'), 'Frau angekommen (nur Geofence): entschärft nicht allein'), '„Nur Geofence“ entschärft nie allein: bleibt scharf, Protokoll nennt den Grund');
$w->open('Haustür');
check($w->state() === 'Eingangsverzögerung', '„Nur Geofence“ gibt auch die Haustür nicht frei');
Kernel::advance(31);
check($w->state() === 'Alarm', '„Nur Geofence“ zuhause unterdrückt den Haustür-Alarm nicht');
$w->close('Haustür');
$w->alarm->RequestAction('Quittieren', 1);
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
// Standard (WLAN mit Geofence) wie bisher: Max kommt per WLAN
$w->phone('Max', true);
Kernel::advance(20);
check($w->p('P' . MAC['Max']) === true, 'Standard-Erkennung per WLAN unverändert');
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
unifiOnline(['Max', 'Sohn']);
Kernel::advance(20);
check($w->p('P' . MAC['Frau']) === false, 'UniFi zurück, Frau fehlt: sofort gegangen');
check(str_contains($pl(), 'UniFi liefert wieder Daten (letzte gültige Daten 13:01') && str_contains($pl(), 'Nicht im WLAN: Frau'), 'Protokoll nennt Lücke und fehlende Handys');
check(str_contains($pl(), 'Frau gegangen (Handy zuletzt 13:01 im WLAN gesehen, nach dem Ausfall der WLAN-Quelle nicht wieder im WLAN, ohne Geofence-Überbrückung)'), 'Grund im Protokoll: Ausfall, ohne Geofence-Überbrückung');
check(!str_contains($pl(), 'Frau: Handy seit') && !str_contains($pl(), 'Zählt weiter als zuhause'), 'Geofence überbrückt nicht');
check(str_contains((string) $w->a('Protokoll'), 'Frau gegangen (nach Ausfall der WLAN-Quelle nicht im WLAN, zuletzt gesehen 13:01)'), 'Alarmzentrale bekommt den Grund');
check($w->p('P' . MAC['Max']) === true && $w->p('P' . MAC['Sohn']) === true, 'Max und Sohn bleiben zuhause');
// b) kurzer Ausfall (4 min, ohne Reserve): Karenzzeit ab den letzten Daten, ohne Geofence
$w->pres->RequestAction('CfgFritzReserve', false);
unifiOnline(['Max', 'Sohn', 'Frau']);
Kernel::advance(20);
SetValue($geo['Frau'], true);
Kernel::flush();
unifiOnline([], 0, 0);
Kernel::advance(4 * 60);
check($w->p('Verbindung') === false, 'kurzer Ausfall: Störung');
unifiOnline(['Max', 'Sohn']);
Kernel::advance(20);
check($w->p('P' . MAC['Frau']) === true && str_contains($pl(), 'Frau: Handy nach dem Ausfall der WLAN-Quelle nicht im WLAN') && str_contains($pl(), 'Keine Geofence-Überbrückung'), 'kurzer Ausfall: Rest der Karenzzeit läuft');
Kernel::advance(7 * 60);
check($w->p('P' . MAC['Frau']) === false && str_contains($pl(), 'ohne Geofence-Überbrückung)'), 'nach Restzeit gegangen, Geofence hat nicht verlängert');
// c) Sicherung: nach dem Ausfall fehlen ALLE, die zuhause waren -> Daten unvollständig, normale Karenzzeit
unifiOnline(['Max', 'Sohn', 'Frau']);
Kernel::advance(20);
unifiOnline([], 0, 0);
Kernel::advance(10 * 60);
unifiOnline([]);
Kernel::advance(20);
check(str_contains($pl(), 'aber keines der zuletzt anwesenden Handys ist im WLAN. Daten vermutlich noch unvollständig'), 'alle fehlen: Hinweis, keine Sofort-Abgänge');
check($w->p('AnzahlZuhause') === 3, 'alle bleiben vorerst zuhause');
unifiOnline(['Max', 'Sohn', 'Frau']);
Kernel::advance(60);
check($w->p('AnzahlZuhause') === 3 && !str_contains($pl(), 'Max gegangen'), 'Handys tauchen wieder auf: niemand gegangen');
// d) normaler WLAN-Weg ohne Ausfall: Geofence überbrückt wie bisher
unifiOnline(['Max', 'Sohn']);
Kernel::advance(11 * 60);
check($w->p('P' . MAC['Frau']) === true && str_contains($pl(), 'Geofence meldet zuhause. Zählt weiter als zuhause'), 'ohne Ausfall: Geofence-Überbrückung unverändert');


scenario('89. Anreise-Zone: Ausgang „Person nähert sich“ (z. B. Heizung vorheizen), entschärft nichts (v1.9.11)');
$w = unifiWorld('2026-12-18 07:00:00', ['Max', 'Frau', 'Sohn']);
$wh = Kernel::createInstance(0, 'WebHook Control', '{015A6EB8-D6E5-4B93-B496-0D3F77AE9FE1}', ['Hooks' => '[]']);
$m = fn (string $n) => implode(':', str_split(MAC[$n], 2));
$w->pres->_setProperty('Persons', json_encode([
    ['Name' => 'Max', 'MAC' => $m('Max'), 'CountsPresence' => true, 'MayOperate' => true],
    ['Name' => 'Frau', 'MAC' => $m('Frau'), 'CountsPresence' => true, 'MayOperate' => true],
    ['Name' => 'Sohn', 'MAC' => $m('Sohn'), 'CountsPresence' => true, 'MayOperate' => true],
    ['Name' => 'Mutter', 'MAC' => $m('Mutter'), 'CountsPresence' => false, 'MayOperate' => true, 'DoorOnly' => true]
]));
$w->pres->_setProperty('GeoUser', 'geo');
$w->pres->_setProperty('GeoPassword', 'geheim-geheim');
$w->pres->ApplyChanges();
Kernel::flush();
$pl = fn () => (string) $w->p('Protokoll');
check(@IPS_GetObjectIDByIdent('NaehertSich', $w->presId) !== false && $w->p('NaehertSich') === false && $w->p('NaehertSichWer') === '', 'Ausgang „Person nähert sich“ angelegt, aus');
$form = json_encode(json_decode((string) $w->pres->GetConfigurationForm(), true), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
check(str_contains($form, 'Anreise-Zone „Anreise“') && preg_match('~/hook/alarmanlage-geo\?key=[0-9a-f]{48}&zone=Anreise&event=enter~', $form) === 1, 'Formular zeigt die Adresse für die Anreise-Zone');
// Max ist zuhause: Anreise-Zone (z. B. beim ersten Einrichten) wird ignoriert
$out = hook($w, ['name' => 'Anreise', 'entry' => '1', 'device' => 'a1'], ['person' => 'Max']);
check($w->p('NaehertSich') === false && str_contains($out, 'ist zuhause') && str_contains($pl(), 'Max in der Anreise-Zone, ist aber schon zuhause: ignoriert'), 'wer zuhause ist, nähert sich nicht');
check(@IPS_GetObjectIDByIdent('U' . MAC['Max'], $w->presId) === false, 'Anreise-Zone setzt nicht „im Umfeld“ (Heim-Geofence unberührt)');
// alle gehen
unifiOnline([]);
Kernel::advance(11 * 60);
Kernel::advance(61);
check($w->p('Anwesend') === false && $w->state() === 'Abwesend scharf', 'alle weg: Abwesend scharf');
// Max fährt heim: betritt die Anreise-Zone (EgiGeoZone schickt den Zonennamen)
Kernel::advance(3 * 3600);
$out = hook($w, ['name' => 'Anreise', 'entry' => '1', 'device' => 'a1'], ['person' => 'Max']);
check($w->p('NaehertSich') === true && $w->p('NaehertSichWer') === 'Max' && str_contains($out, 'Max nähert sich'), 'Anreise-Zone betreten: „Person nähert sich“ an, Name im Ausgang');
check(str_contains($pl(), 'Geofence-Aufruf Max: Anreise-Zone „Anreise“ betreten') && str_contains($pl(), 'Max nähert sich (Anreise-Zone betreten): „Person nähert sich“ an, längstens bis 11:12'), 'Protokoll: Aufruf und Anreise mit Höchstdauer');
check($w->state() === 'Abwesend scharf' && $w->p('Anwesend') === false && $w->p('AnkunftErwartet') === false, 'entschärft nichts, Anwesenheit und „Ankunft erwartet“ unverändert');
// Frau ebenfalls, über zone= in der Adresse (eigenes Profil), App schickt eigenen Zonennamen nicht
hook($w, ['entry' => '1'], ['person' => 'Frau', 'zone' => 'anreise']);
check($w->p('NaehertSichWer') === 'Max, Frau', 'zweite Person: zone=… in der Adresse genügt, Groß/klein egal');
// Gast (nur Türfreigabe) löst nichts aus
$out = hook($w, ['entry' => '1'], ['person' => 'Mutter', 'zone' => 'Anreise']);
check($w->p('NaehertSichWer') === 'Max, Frau' && str_contains($pl(), 'Mutter in der Anreise-Zone, zählt aber nicht zur Anwesenheit dieser Wohnung (nur Türfreigabe)'), 'Gast: kein „Person nähert sich“');
// doppelte Meldung ändert nichts
hook($w, ['name' => 'Anreise', 'entry' => '1'], ['person' => 'Max']);
check(substr_count($pl(), 'Max nähert sich (Anreise-Zone betreten)') === 1, 'doppelte Meldung: kein zweiter Eintrag');
// Frau dreht um und verlässt die Zone
Kernel::advance(10 * 60);
$out = hook($w, ['entry' => '0'], ['person' => 'Frau', 'zone' => 'Anreise']);
check($w->p('NaehertSichWer') === 'Max' && $w->p('NaehertSich') === true && str_contains($pl(), 'Frau hat die Anreise-Zone verlassen (nach 10 min), nähert sich nicht mehr'), 'Zone verlassen: Person fällt raus, Ausgang bleibt wegen Max an');
// Max kommt an (WLAN): Ausgang aus
Kernel::advance(10 * 60);
unifiOnline(['Max']);
Kernel::advance(20);
check($w->p('NaehertSich') === false && $w->p('NaehertSichWer') === '' && str_contains($pl(), 'Max angekommen: „Person nähert sich“ beendet (Anreise 20 min'), 'Ankunft im WLAN: „Person nähert sich“ aus');
// Höchstdauer: Sohn betritt die Zone, kommt nicht heim
$out = hook($w, ['name' => 'Anreise', 'entry' => '1'], ['person' => 'Sohn']);
check($w->p('NaehertSich') === true, 'Sohn nähert sich');
Kernel::advance(59 * 60);
check($w->p('NaehertSich') === true, 'vor Ablauf noch an');
Kernel::advance(2 * 60);
check($w->p('NaehertSich') === false && str_contains($pl(), 'Sohn nach 1 h in der Anreise-Zone noch nicht angekommen: „Person nähert sich“ beendet (Höchstdauer)'), 'nach Höchstdauer (60 min) aus');
// Höchstdauer als Einstellung (0 = ohne Zeitlimit)
$w->pres->RequestAction('CfgApproachTimeout', 0);
hook($w, ['name' => 'Anreise', 'entry' => '0'], ['person' => 'Sohn']);
hook($w, ['name' => 'Anreise', 'entry' => '1'], ['person' => 'Sohn']);
Kernel::advance(5 * 3600);
check($w->p('NaehertSich') === true, '0 = ohne Zeitlimit: nach 5 h noch an');
// "Nur diese Zone" (Heim-Zone) blockiert die Anreise-Zone nicht, Heim-Zone wirkt weiter
$w->pres->_setProperty('GeoZone', 'Zuhause');
$w->pres->ApplyChanges();
Kernel::flush();
hook($w, ['name' => 'Anreise', 'entry' => '0'], ['person' => 'Sohn']);
check($w->p('NaehertSich') === false, 'mit „Nur diese Zone“: Anreise-Zone wird trotzdem ausgewertet');
hook($w, ['name' => 'Zuhause', 'entry' => '1'], ['person' => 'Sohn']);
check($w->p('U' . MAC['Sohn']) === true && $w->p('NaehertSich') === false, 'Heim-Zone setzt weiter „im Umfeld“, nicht „nähert sich“');
// Anreise-Zone abschalten
hook($w, ['name' => 'Anreise', 'entry' => '1'], ['person' => 'Frau']);
check($w->p('NaehertSich') === true, 'Frau nähert sich');
$w->pres->_setProperty('ApproachZone', '');
$w->pres->ApplyChanges();
Kernel::flush();
check($w->p('NaehertSich') === false && str_contains($pl(), 'Anreise-Zone abgeschaltet'), 'Name leer: Funktion aus, Ausgang aus');
hook($w, ['name' => 'Anreise', 'entry' => '1'], ['person' => 'Frau']);
check($w->p('NaehertSich') === false, 'abgeschaltet: Aufruf zählt nicht als Anreise');

scenario('90. Rollläden bei Abwesend: nach Ankunft hoch nur bei Tag und laut Wochenplan (v1.9.12)');
// Donnerstag, 10:00. Nachtzeit der Alarmanlage 23-6 Uhr (Standard).
$w = new World('2026-12-17 10:00:00', [], ['Max', 'Frau']);
$sz1 = $w->shutter['Schlafzimmer 1'];
$sz2 = $w->shutter['Schlafzimmer 2'];
$w->alarm->_setProperty('AwayShutters', json_encode([['Name' => '', 'LevelID' => $sz1], ['Name' => 'SZ 2', 'LevelID' => $sz2]]));
$w->alarm->ApplyChanges();
$w->alarm->RequestAction('CfgAutoDisarmArrival', true);
$geo = geofence($w, ['Max', 'Frau', 'Sohn']);
$log = fn () => (string) $w->a('Protokoll');
$leaveAll = function () use ($w, $geo) {
    foreach (['Max', 'Frau', 'Sohn', 'Mutter', 'Vater'] as $n) {
        phoneAndGeo($w, $geo, $n, false);
    }
    Kernel::advance(11 * 60);
    Kernel::advance(61);
};
$back = function (string $who = 'Frau') use ($w, $geo) {
    phoneAndGeo($w, $geo, $who, true);
    Kernel::advance(20);
};
check($w->alarm->_value('CfgShutterOpenArrival') === true && $w->alarm->_value('CfgShutterCloseAway') === false, 'Standard: hochfahren an, selbst schließen aus');
// Maxs eigenes Ereignis schließt (hier nachgestellt), Modul fährt nach Ankunft hoch
$leaveAll();
check($w->state() === 'Abwesend scharf' && $w->v($sz1) === 1.0, 'Abwesend scharf; Modul schließt nicht selbst (Schalter aus)');
SetValue($sz1, 0.0); SetValue($sz2, 0.1); Kernel::flush();
Kernel::advance(3600);
$back();
check($w->state() === 'Unscharf' && $w->v($sz1) === 1.0 && $w->v($sz2) === 1.0, 'Ankunft 11 Uhr ohne Verknüpfung: beide hoch (außerhalb der Nachtzeit)');
check(str_contains($log(), 'Rollläden hoch auf 100 % (außerhalb der Nachtzeit): Schlafzimmer 1 Rollladen, SZ 2'), 'Protokoll nennt Grund und Rollläden (Name leer = Gerätename)');

// Modul schließt selbst
$w->alarm->RequestAction('CfgShutterCloseAway', true);
$w->alarm->RequestAction('CfgShutterCloseLevel', 10);
$leaveAll();
check(abs($w->v($sz1) - 0.1) < 0.001 && abs($w->v($sz2) - 0.1) < 0.001 && str_contains($log(), 'Rollläden runter auf 10 % (Abwesend)'), 'Schalter an: bei Abwesend scharf auf 10 % geschlossen');

// Tag-Variable: Nacht -> bleiben unten
$day = Kernel::createVariable(0, '', 'es ist Tag', VARIABLETYPE_BOOLEAN, false);
$w->alarm->_setProperty('ShutterDayVariable', $day);
$w->alarm->ApplyChanges();
Kernel::flush();
$back();
check($w->state() === 'Unscharf' && abs($w->v($sz1) - 0.1) < 0.001 && str_contains($log(), 'Rollläden bleiben unten: es ist Nacht (es ist Tag = aus)'), 'Tag-Variable aus: bleiben unten');
SetValue($day, true); Kernel::flush();
$leaveAll();
$back();
check($w->v($sz1) === 1.0 && str_contains($log(), 'Rollläden hoch auf 100 % (es ist Tag)'), 'Tag-Variable an: hoch');

// Wochenplan: Mo-Fr 06:30 hoch, Sa/So 09:00 hoch, täglich 18:00 runter
$plan = Kernel::newId();
Kernel::$objects[$plan] = ['type' => OBJECTTYPE_EVENT, 'parent' => 0, 'ident' => '', 'name' => 'Rollladen Wochenplan', 'event' => [
    'EventType' => 2,
    'ScheduleActions' => [['ID' => 0, 'Name' => 'Rollladen runter'], ['ID' => 1, 'Name' => 'Rollladen hoch']],
    'ScheduleGroups' => [
        ['ID' => 0, 'Days' => 31, 'Points' => [['ID' => 0, 'Start' => ['Hour' => 6, 'Minute' => 30, 'Second' => 0], 'ActionID' => 1], ['ID' => 1, 'Start' => ['Hour' => 18, 'Minute' => 0, 'Second' => 0], 'ActionID' => 0]]],
        ['ID' => 1, 'Days' => 96, 'Points' => [['ID' => 0, 'Start' => ['Hour' => 9, 'Minute' => 0, 'Second' => 0], 'ActionID' => 1], ['ID' => 1, 'Start' => ['Hour' => 18, 'Minute' => 0, 'Second' => 0], 'ActionID' => 0]]]
    ]
]];
$w->alarm->_setProperty('ShutterSchedule', $plan);
$w->alarm->ApplyChanges();
Kernel::flush();
$leaveAll();
$back();
check($w->v($sz1) === 1.0 && str_contains($log(), 'Rollläden hoch auf 100 % (es ist Tag, Wochenplan „Rollladen hoch“)'), 'Tag + Wochenplan hoch: hoch');
// 18:30, Tag-Variable noch an (Dämmerung später), Wochenplan runter -> bleiben unten
$leaveAll();
Kernel::advance(strtotime('2026-12-17 18:30:00') - time());
$back();
check(abs($w->v($sz1) - 0.1) < 0.001 && str_contains($log(), 'Rollläden bleiben unten: Wochenplan steht auf „Rollladen runter“'), '18:30 Wochenplan runter: bleiben unten, obwohl Tag');
// Samstag 07:30: Wochenende erst 09:00 hoch -> letzter Punkt Freitag 18:00 runter
$leaveAll();
Kernel::advance(strtotime('2026-12-19 07:30:00') - time());
$back();
check(abs($w->v($sz1) - 0.1) < 0.001 && str_contains($log(), 'Wochenplan steht auf „Rollladen runter“'), 'Samstag 07:30 (Wochenende ab 9 Uhr): Vortag gilt, bleiben unten');
$leaveAll();
Kernel::advance(strtotime('2026-12-19 09:30:00') - time());
$back();
check($w->v($sz1) === 1.0, 'Samstag 09:30: hoch');

// Abwesend -> Nacht per App fährt nichts hoch
$leaveAll();
$w->alarm->RequestAction('Modus', 2);
Kernel::flush();
check($w->state() === 'Nacht scharf' && abs($w->v($sz1) - 0.1) < 0.001, 'Abwesend → Nacht: Rollläden bleiben unten');
$w->alarm->RequestAction('Quittieren', 1);
Kernel::flush();
check($w->state() === 'Unscharf' && abs($w->v($sz1) - 0.1) < 0.001, 'danach aus Nacht entschärft: kein Hochfahren (war nicht mehr Abwesend)');
SetValue($sz1, 1.0); Kernel::flush();
$back(); // Frau wieder da, damit „alle weg“ erneut scharf schaltet

// Bool-Variable statt Wochenplan
$planVar = Kernel::createVariable(0, '', 'Rollladen Plan oben', VARIABLETYPE_BOOLEAN, false);
$w->alarm->_setProperty('ShutterSchedule', $planVar);
$w->alarm->ApplyChanges();
Kernel::flush();
$leaveAll();
$back();
check($w->state() === 'Unscharf' && abs($w->v($sz1) - 0.1) < 0.001 && str_contains($log(), 'Plan sagt unten (Rollladen Plan oben = aus)'), 'Bool-Variable als Plan: aus = unten');

// Schalter aus: nichts
SetValue($planVar, true); Kernel::flush();
$w->alarm->RequestAction('CfgShutterOpenArrival', false);
$leaveAll();
$back();
check(abs($w->v($sz1) - 0.1) < 0.001, 'Schalter „Nach Ankunft hochfahren“ aus: bleiben unten');

scenario('91. Batterie leer entprellt: kurze LOWBAT-Ausreißer werden nicht gemeldet (v1.9.13)');
$w = new World('2026-12-19 08:00:00');
$bat = fn () => count(array_filter(Kernel::$notifications, fn ($n) => str_contains($n, 'Batterie leer: Küche')));
check((int) $w->alarm->_getProperty('BatteryDelay') === 60, 'Standard: 60 min');
Kernel::$notifications = [];
$w->set($w->maint['Küche']['LOW_BAT'], true);
Kernel::advance(20 * 60);
$w->set($w->maint['Küche']['LOW_BAT'], false);
Kernel::advance(5 * 60);
check($w->a('Stoerung') === false && $bat() === 0, 'LOWBAT 20 min true, dann wieder ok: keine Störung, keine Meldung');
$w->set($w->maint['Küche']['LOW_BAT'], true);
Kernel::advance(59 * 60);
check($w->a('Stoerung') === false && $bat() === 0, 'Zeit startet nach Ausreißer neu: nach 59 min noch nichts');
Kernel::advance(2 * 60);
check($w->a('Stoerung') === true && str_contains($w->a('StoerungText'), 'Batterie leer: Küche') && $bat() === 1, 'nach 60 min ununterbrochen: Störung und eine Meldung');
$w->set($w->maint['Küche']['LOW_BAT'], false);
$w->set($w->maint['Küche']['LOW_BAT'], true);
Kernel::advance(65 * 60);
check($w->a('Stoerung') === true && $bat() === 1, 'Batterie flackert erneut: Störung wieder da, aber keine zweite Meldung am selben Tag');
$w->set($w->maint['Küche']['LOW_BAT'], false);
Kernel::advance(25 * 3600);
$w->set($w->maint['Küche']['LOW_BAT'], true);
Kernel::advance(61 * 60);
check($bat() === 2, 'nach einem Tag wieder gemeldet');
$w->set($w->maint['Küche']['LOW_BAT'], false);
$w->alarm->RequestAction('CfgBatteryDelay', 0);
Kernel::$notifications = [];
Kernel::advance(25 * 3600);
$w->set($w->maint['Küche']['LOW_BAT'], true);
check($w->a('Stoerung') === true && $bat() === 1, '0 = sofort melden');

scenario('92. Lüften nachts: Rollladen fährt beim Öffnen auf Lüftungsposition, kein Fehlalarm (v1.9.14)');
$w = new World('2026-12-20 01:00:00');
$log = fn () => $w->a('Protokoll');
$sz = $w->shutter['Schlafzimmer 1'];
$w->set($sz, 0.0);
$w->alarm->RequestAction('Modus', 2);
Kernel::advance(120);
check($w->state() === 'Nacht scharf', 'Nacht scharf, Rollladen unten (0 %)');
check((int) $w->a('CfgShutterGrace') === 30, 'Standard: 30 s');
Kernel::$notifications = [];
// a) Fenster auf, danach fährt dein Ereignis den Rollladen auf 20 %
$w->open('Schlafzimmer 1');
Kernel::advance(3);
$w->set($sz, 0.2);
check($w->state() === 'Nacht scharf' && $w->a('Alarm') === false, 'Fenster auf, Rollladen fährt auf 20 %: kein Alarm');
check(!$w->notified('Rollladen oben'), 'keine Mitteilung „Rollladen oben“ beim Lüften');
check(str_contains($log(), 'Schlafzimmer 1 wird gelüftet, Rollladen auf 20 %: ausgenommen bis geschlossen'), 'Protokoll: wird gelüftet');
$w->set($w->sensor['Schlafzimmer 1'], 2); // Drehgriff von gekippt auf offen
check($w->state() === 'Nacht scharf', 'Griff weiter auf „offen“: kein Alarm');
Kernel::advance(600);
$w->close('Schlafzimmer 1');
check(str_contains($log(), 'Schlafzimmer 1 geschlossen, wird wieder überwacht'), 'nach dem Schließen wieder überwacht');
$w->set($sz, 0.0);
Kernel::advance(120);
// b) Rollladen-Meldung kommt VOR dem Fensterkontakt an (Status-Emulation / Reihenfolge)
$w->set($sz, 0.2);
Kernel::advance(2);
$w->open('Schlafzimmer 1');
check($w->state() === 'Nacht scharf', 'Rollladen schon auf 20 % gemeldet, war 2 s vorher unten: kein Alarm');
check(str_contains($log(), 'war vor 2 s noch unten, jetzt 20 %'), 'Protokoll nennt den Grund');
$w->close('Schlafzimmer 1');
$w->set($sz, 0.0);
Kernel::advance(120);
// c) Level steht schon auf 20 %, die Rollladen-Nachricht ist aber noch nicht bearbeitet
Kernel::$objects[$sz]['value'] = 0.2;
Kernel::$objects[$sz]['updated'] = Kernel::$objects[$sz]['vchanged'] = Kernel::$now;
$w->open('Schlafzimmer 1');
check($w->state() === 'Nacht scharf', 'Fensterkontakt vor der Rollladen-Nachricht bearbeitet: kein Alarm');
check(str_contains($log(), 'war eben noch unten, jetzt 20 %'), 'Protokoll: war eben noch unten');
SetValue($sz, 0.2); Kernel::flush();
$w->close('Schlafzimmer 1');
// d) Rollladen steht schon lange auf 20 %: Öffnen ist Alarm, Grund im Protokoll
Kernel::advance(300);
$w->open('Schlafzimmer 1');
check($w->state() === 'Alarm', 'Rollladen seit 5 min auf 20 % (über 15 %): Alarm wie bisher');
check(str_contains($log(), 'Schlafzimmer 1 geöffnet: Rollladen zählt nicht als unten (Rollladen 20 % (Wert 0.2 in Level), unten gilt bis 15 %)'), 'Protokoll nennt Level und Schwelle');
$w->alarm->RequestAction('Modus', 0);
$w->close('Schlafzimmer 1');
// e) Lüften-Zeit 0 = aus: altes Verhalten
$w->set($sz, 0.0);
$w->alarm->RequestAction('CfgShutterGrace', 0);
$w->alarm->RequestAction('Modus', 2);
Kernel::advance(120);
$w->set($sz, 0.2);
$w->open('Schlafzimmer 1');
check($w->state() === 'Alarm', 'Lüften-Zeit 0: Rollladen schon oben gemeldet -> Alarm');

scenario('93. Kamerabilder bei Alarm nur von Meldern im Blick der Kamera (v1.9.15)');
$w = cameraWorld('2026-12-21 12:00:00', ['CameraPhotos' => 1, 'CameraDoor' => 0]);
$presets = ['Wohnzimmer' => 1, 'Schlafzimmer 1' => 2];
sensorRows($w, function ($row) use ($presets) {
    return ['Preset' => $presets[$row['Name']] ?? 0, 'Camera' => 0];
});
// Löst im Modus Nacht bzw. Abwesend aus und zählt Bilder und Schwenks.
$trigger = function (string $name, int $mode = 2) use ($w): array {
    $w->alarm->RequestAction('Modus', 0);
    Kernel::advance(60);
    $w->alarm->RequestAction('Modus', $mode);
    Kernel::advance(120);
    Kernel::$http = [];
    hikCalls();
    $w->open($name);
    $alarm = $w->state() === 'Alarm';
    Kernel::advance(10);
    $w->close($name);
    return [$alarm, count(telegramPhotos()), count(array_filter(hikCalls(), fn ($c) => str_starts_with($c, 'FireEvent')))];
};
check($trigger('Küche') === [true, 0, 0], 'Fenster ohne Preset (wie „Kind“): Alarm, aber Kamera wird gar nicht angesprochen');
check(str_contains($w->a('Protokoll'), 'Keine Kamerabilder: Küche ist nicht im Blick der Kamera'), 'Grund steht im Protokoll');
check(array_slice($trigger('Wohnzimmer'), 0, 2) === [true, 1], 'Wohnen mit Preset: Bild');
$w->set($w->shutter['Schlafzimmer 1'], 1.0);
Kernel::advance(120);
check(array_slice($trigger('Schlafzimmer 1'), 0, 2) === [true, 1], 'Schlafen mit Preset: Bild');
// Haustür ohne Preset (nur Haken "Verzögert"): Alarm nach der Eingangsverzögerung
$w->alarm->RequestAction('Modus', 0);
Kernel::advance(60);
$w->alarm->RequestAction('Modus', 2);
Kernel::advance(120);
Kernel::$http = [];
$w->open('Haustür');
Kernel::advance(300);
check(str_contains($w->a('Ausloesegrund'), 'Haustür') && count(telegramPhotos()) === 1, 'Haustür ohne Preset: Bild bei Alarm');
$w->close('Haustür');
sensorRows($w, fn ($row) => ['Camera' => ['Küche' => 1, 'Wohnzimmer' => 2][$row['Name']] ?? 0]);
check(array_slice($trigger('Küche'), 0, 2) === [true, 1], 'Spalte „Ja“: Bild auch ohne Preset');
check($trigger('Wohnzimmer') === [true, 0, 0], 'Spalte „Nein“: kein Bild trotz Preset');
// Sabotage richtet sich nach demselben Melder
sensorRows($w, fn ($row) => ['Camera' => 0]);
foreach (['Küche' => 0, 'Wohnzimmer' => 1] as $name => $expected) {
    $w->alarm->RequestAction('Modus', 0);
    Kernel::advance(60);
    Kernel::$http = [];
    $w->set($w->maint[$name]['SABOTAGE'], true);
    Kernel::advance(10);
    check($w->state() === 'Alarm' && count(telegramPhotos()) === $expected, 'Sabotage ' . $name . ': ' . $expected . ' Bild(er)');
    $w->set($w->maint[$name]['SABOTAGE'], false);
}

scenario('94. Rollladen-Position in Prozent ohne Profil (Float 0..100) wird richtig gelesen (v1.9.16)');
$w = new World('2026-12-22 00:00:00');
$log = fn () => $w->a('Protokoll');
$w->alarm->RequestAction('CfgShutterThreshold', 25);
$pos = Kernel::createVariable(0, '', 'Position Kind', VARIABLETYPE_FLOAT, 20.0);
$posInt = Kernel::createVariable(0, '', 'Position Int', VARIABLETYPE_INTEGER, 20);
IPS_CreateVariableProfile('Ohne.Bereich', VARIABLETYPE_INTEGER);
Kernel::$objects[$posInt]['custom'] = 'Ohne.Bereich';
$rows = json_decode($w->alarm->_getProperty('Sensors'), true);
$rows[3]['ShutterID'] = $pos;
$rows[4]['ShutterID'] = $posInt;
$w->alarm->_setProperty('Sensors', json_encode($rows));
$w->alarm->ApplyChanges();
$w->alarm->RequestAction('Modus', 2);
Kernel::advance(120);
check($w->state() === 'Nacht scharf', 'Nacht scharf, Schwelle 25 %');
$w->open('Schlafzimmer 1');
check($w->state() === 'Nacht scharf', 'Float-Position 20 (ohne Profil) = 20 %: kein Alarm');
$w->open('Schlafzimmer 2');
check($w->state() === 'Nacht scharf', 'Int-Position 20 mit Profil ohne Bereich = 20 %: kein Alarm');
$w->close('Schlafzimmer 1');
$w->close('Schlafzimmer 2');
$w->set($pos, 0.2);
Kernel::advance(120);
$w->open('Schlafzimmer 1');
check($w->state() === 'Nacht scharf', 'Float ohne Profil, Wert 0.2 (Homematic-Art) = 20 %: kein Alarm');
$w->close('Schlafzimmer 1');
$w->set($pos, 60.0);
Kernel::advance(120);
$w->open('Schlafzimmer 1');
check($w->state() === 'Alarm', 'Position 60 %: Alarm');
check(str_contains($log(), 'Rollladen 60 % (Wert 60 in Position Kind), unten gilt bis 25 %'), 'Protokoll nennt Wert, Variable und Schwelle');
$w->alarm->RequestAction('Modus', 0);
$w->close('Schlafzimmer 1');
$w->alarm->RequestAction('Modus', 2);
Kernel::advance(120);
$w->open('Küche');
check(str_contains($log(), 'Küche geöffnet: kein Rollladen eingetragen'), 'Fenster ohne Rollladen: Vermerk im Protokoll');

/** Wie cameraWorld, die Kamera sieht Wohnzimmer, Schlafzimmer 1 und Haustür (Presets 1 bis 3). */
function externalWorld(string $start): array
{
    $w = cameraWorld($start);
    $presets = ['Wohnzimmer' => 1, 'Schlafzimmer 1' => 2, 'Haustür' => 3];
    sensorRows($w, fn ($row) => ['Preset' => $presets[$row['Name']] ?? 0, 'Camera' => 0]);
    return [$w, $w->hik];
}
/** Aufrufe an das Hikvision-Modul seit dem letzten Nachsehen. */
function hikCalls(): array { $c = \HikSim::$calls; \HikSim::$calls = []; return $c; }

scenario('95. Externe Kamera (Hikvision-Modul): Scharf/Unscharf und Aufnahme bei Alarm (v1.9.17)');
[$w, $hik] = externalWorld('2026-12-23 12:00:00');
Kernel::advance(5);
check(hikCalls() === [], 'unscharf: kein Aufruf');
$w->alarm->RequestAction('Modus', 1);
Kernel::advance(30);
check(hikCalls() === [], 'Ausgangsverzögerung: Hikvision noch nicht scharf');
Kernel::advance(40);
check($w->state() === 'Abwesend scharf' && hikCalls() === ["SetArmed($hik, true)"], 'Abwesend scharf: SetArmed(true) genau einmal');
Kernel::$http = [];
$w->open('Wohnzimmer');
check(hikCalls() === [], 'Alarm wartet nicht auf die Kamera');
Kernel::advance(2);
check(hikCalls() === ["FireEvent($hik, alarm, Wohnzimmer, 1, true)"], 'Alarm Wohnzimmer: Auslöser mit Art, Name, Preset und Video');
check(str_contains($w->a('Protokoll'), 'Externe Kamera ausgelöst: Wohnzimmer (Preset 1)'), 'Eintrag im Protokoll');
$w->close('Wohnzimmer');
Kernel::advance(200);
check($w->state() === 'Abwesend scharf' && hikCalls() === [], 'Alarm vorbei, wieder scharf: kein erneutes SetArmed');
$w->open('Küche');
Kernel::advance(2);
check($w->state() === 'Alarm' && hikCalls() === [], 'Melder nicht im Blick der Kamera: keine Aufnahme');
check(str_contains($w->a('Protokoll'), 'Keine Kamerabilder: Küche ist nicht im Blick der Kamera'), 'Grund steht im Protokoll');
$w->close('Küche');
$w->alarm->RequestAction('Modus', 0);
Kernel::advance(2);
check(hikCalls() === ["SetArmed($hik, false)"], 'unscharf: SetArmed(false)');
$w->set($w->maint['Wohnzimmer']['SABOTAGE'], true);
Kernel::advance(2);
check($w->state() === 'Alarm' && hikCalls() === ["FireEvent($hik, alarm, Wohnzimmer, 1, true)"], 'Sabotage unscharf: Aufnahme im Ordner des Melders, Hikvision bleibt unscharf');
$w->set($w->maint['Wohnzimmer']['SABOTAGE'], false);
$w->alarm->RequestAction('Modus', 0);
$w->alarm->RequestAction('Modus', 2);
Kernel::advance(2);
check(hikCalls() === ["SetArmed($hik, true)"], 'Nacht scharf: SetArmed(true)');
$w->alarm->RequestAction('Modus', 0);
$w->alarm->RequestAction('Modus', 2);
Kernel::advance(2);
check(hikCalls() === [], 'aus und sofort wieder scharf: kein unnötiges Umschalten');

scenario('96. Externe Kamera: Haustür, Klingel, Ausschalten, fehlende Instanz (v1.9.17)');
[$w, $hik] = externalWorld('2026-12-23 12:00:00');
$w->alarm->RequestAction('CfgSuppressIfPresent', false);
$fire = "FireEvent($hik, door, Haustür, 3, true)";
$pics = "FireEvent($hik, door, Haustür, 3, false)";
$alarm = "FireEvent($hik, alarm, Haustür, 3, true)";
$w->open('Haustür');
Kernel::advance(2);
$w->close('Haustür');
check(hikCalls() === [$pics], 'Standard: Haustür unscharf geöffnet, nur Bilder für den Ordner, kein Video');
$w->alarm->RequestAction('Modus', 1);
Kernel::advance(70);
hikCalls();
Kernel::$http = [];
$w->open('Haustür');
Kernel::advance(2);
check(hikCalls() === [$fire], 'Haustür im Modus Abwesend: Aufnahme gleich beim Öffnen');
Kernel::advance(40);
check($w->state() === 'Alarm' && hikCalls() === [$alarm], 'nach der Eingangsverzögerung: Aufnahme wird bei Alarm verlängert, Hikvision bleibt scharf');
$w->close('Haustür');
$w->alarm->RequestAction('CfgCameraDoor', 2);
$w->alarm->RequestAction('Modus', 0);
Kernel::advance(2);
hikCalls();
$w->open('Haustür');
Kernel::advance(2);
$w->close('Haustür');
check(hikCalls() === [$fire], 'bei jedem Öffnen: Aufnahme auch unscharf');
$w->alarm->RequestAction('Modus', 1);
Kernel::advance(70);
hikCalls();
$w->open('Haustür');
Kernel::advance(2);
check(hikCalls() === [$fire], 'bei jedem Öffnen und scharf: nur ein Auslöser');
$w->close('Haustür');
$w->alarm->RequestAction('CfgCameraDoor', 0);
$w->alarm->RequestAction('Modus', 0);
$w->alarm->RequestAction('Modus', 1);
Kernel::advance(70);
hikCalls();
$w->open('Haustür');
Kernel::advance(2);
check(hikCalls() === [$pics], 'nur bei Alarm: beim Öffnen noch kein Video');
Kernel::advance(40);
check(hikCalls() === [$alarm], 'nur bei Alarm: Aufnahme bei Alarm');
$w->close('Haustür');
// Klingel: ab v1.9.22 ebenfalls über das Hikvision-Modul
\ALARM_Doorbell($w->alarmId, 'Klingel Max');
Kernel::advance(10);
check(hikCalls() === ["FireEvent($hik, bell, Klingel, 0, true)"], 'Klingel geht an das Hikvision-Modul');
// Umschalten im scharfen Zustand
$w->alarm->RequestAction('Modus', 0);
$w->alarm->RequestAction('Modus', 2);
Kernel::advance(2);
hikCalls();
$w->alarm->RequestAction('CfgCameraSource', 0);
Kernel::advance(2);
check(hikCalls() === ["SetArmed($hik, false)"], 'ausgeschaltet: Hikvision wieder unscharf');
Kernel::$http = [];
$w->open('Wohnzimmer');
Kernel::advance(10);
check(hikCalls() === [] && telegramPhotos() === [], 'Kameraanbindung aus: Alarm ohne Kamera');
$w->close('Wohnzimmer');
$w->alarm->RequestAction('Modus', 0);
$w->alarm->RequestAction('CfgCameraSource', 1);
// Kamera antwortet nicht
\HikSim::$armResult = false;
$w->alarm->RequestAction('Modus', 2);
Kernel::advance(2);
check(str_contains($w->a('Protokoll'), 'Externe Kamera scharf, aber nicht alle Erkennungen'), 'SetArmed meldet Fehler: Störung im Protokoll');
\HikSim::$throw = 'Testfehler';
$w->open('Wohnzimmer');
Kernel::advance(2);
check($w->state() === 'Alarm' && str_contains($w->a('Protokoll'), 'keine Aufnahme für Wohnzimmer, Testfehler'), 'Fehler im Hikvision-Modul: Alarm läuft, Grund im Protokoll');
\HikSim::reset();
$w->close('Wohnzimmer');
$w->alarm->RequestAction('Modus', 0);
Kernel::advance(2);
hikCalls();
// Instanz gelöscht
IPS_DeleteInstance($hik);
$w->alarm->RequestAction('Modus', 2);
Kernel::advance(2);
check($w->state() === 'Nacht scharf' && str_contains($w->a('Protokoll'), 'Externe Kamera nicht scharf: die ausgewählte Instanz'), 'Instanz fehlt: Anlage scharf, Hinweis im Protokoll');
$w->open('Wohnzimmer');
Kernel::advance(2);
check($w->state() === 'Alarm' && hikCalls() === [] && str_contains($w->a('Protokoll'), 'keine Aufnahme für Wohnzimmer, die ausgewählte Instanz'), 'Instanz fehlt bei Alarm: kein Fehler, Hinweis im Protokoll');
$w->alarm->RequestAction('Modus', 0);
Kernel::advance(2);
// Falsche Instanz
$w->alarm->_setProperty('CameraExternal', $w->simId);
$w->alarm->ApplyChanges();
$w->alarm->RequestAction('Modus', 2);
Kernel::advance(2);
check(str_contains($w->a('Protokoll'), 'ist keine HikvisionPTZ-Instanz'), 'falsche Instanz ausgewählt: Hinweis');

scenario('97. Zwei Alarmzentralen an einer externen Kamera: unscharf erst, wenn beide unscharf sind (v1.9.17)');
[$w, $hik] = externalWorld('2026-12-23 12:00:00');
$otherId = Kernel::createInstance(0, 'Alarmzentrale KG', '{C84C57CF-6DD8-43D0-9B4E-DDB2B2D12434}');
$other = new Alarmzentrale($otherId);
$other->Create();
$other->_setProperty('CameraSource', 1);
$other->_setProperty('CameraExternal', $hik);
$other->ApplyChanges();
$w->alarm->RequestAction('Modus', 2);
$other->RequestAction('Modus', 2);
Kernel::advance(2);
hikCalls();
$other->RequestAction('Modus', 0);
Kernel::advance(2);
check(hikCalls() === [], 'KG unscharf, EG noch scharf: Kamera bleibt scharf');
$w->alarm->RequestAction('Modus', 0);
Kernel::advance(2);
check(hikCalls() === ["SetArmed($hik, false)"], 'beide unscharf: Kamera unscharf');

scenario('98. Externe Kamera: Bilder per Telegram bei Alarm und Haustür (v1.9.18)');
[$w, $hik] = externalWorld('2026-12-23 12:00:00');
$w->alarm->RequestAction('CfgSuppressIfPresent', false);
$w->alarm->_setProperty('TelegramChatIDs', '111');
$w->alarm->ApplyChanges();
$bytes = fn () => array_map(fn ($h) => $h['options'][CURLOPT_POSTFIELDS]['photo']->data, telegramPhotos());
$captions = fn () => array_map(fn ($h) => $h['options'][CURLOPT_POSTFIELDS]['caption'], telegramPhotos());
$arm = function () use ($w): void {
    $w->alarm->RequestAction('Modus', 0);
    Kernel::advance(20);
    $w->alarm->RequestAction('Modus', 1);
    Kernel::advance(70);
    Kernel::$http = [];
    \HikSim::reset();
};
$arm();
$w->open('Wohnzimmer');
Kernel::advance(2);
check($bytes() === ["\xFF\xD8\xFF\xE0hik1"], 'erstes Bild sofort (v1.9.22), frisch und nicht das alte');
Kernel::advance(3);
check(count(telegramPhotos()) === 1, 'danach im eingestellten Abstand');
Kernel::advance(30);
check(count(array_unique($bytes())) === 5 && \HikSim::$snapshots === 5, '5 verschiedene Bilder, danach Schluss');
check(str_starts_with($captions()[0], 'ALARM: Wohnzimmer') && str_ends_with($captions()[4], '(5/5)'), 'Bildunterschrift: ' . $captions()[4]);
check(str_contains($w->a('Protokoll'), 'Kamerabild per Telegram: ALARM: Wohnzimmer'), 'Eintrag im Protokoll');
$w->close('Wohnzimmer');
$arm();
$w->open('Küche');
Kernel::advance(20);
check($w->state() === 'Alarm' && telegramPhotos() === [], 'Melder nicht im Blick der Kamera: kein Bild');
$w->close('Küche');
// Haustür: Standard, jedes Öffnen, nur bei Alarm
$w->alarm->RequestAction('CfgCameraPhotos', 1);
foreach ([1 => 1, 2 => 1, 0 => 0] as $mode => $expected) {
    $w->alarm->RequestAction('CfgCameraDoor', $mode);
    $arm();
    $w->open('Haustür');
    Kernel::advance(20);
    check(count(telegramPhotos()) === $expected && hikCalls() === ["FireEvent($hik, door, Haustür, 3, " . ($mode === 0 ? 'false' : 'true') . ')'], 'Haustür-Einstellung ' . $mode . ', Abwesend: ' . $expected . ' Bild beim Öffnen, höchstens eine Aufnahme');
    Kernel::advance(20);
    check($w->state() === 'Alarm' && count(telegramPhotos()) === $expected + 1, 'danach Bild zum Alarm');
    $w->close('Haustür');
}
$w->alarm->RequestAction('CfgCameraDoor', 2);
$w->alarm->RequestAction('Modus', 0);
Kernel::advance(20);
Kernel::$http = [];
hikCalls();
$w->open('Haustür');
Kernel::advance(20);
$w->close('Haustür');
check(count(hikCalls()) === 1 && telegramPhotos() === [], 'Haustür unscharf bei „jedem Öffnen“: Aufnahme, aber kein Telegram');
// Fehlerfälle
$arm();
\HikSim::$snapshotOk = false;
$w->open('Wohnzimmer');
Kernel::advance(20);
check(telegramPhotos() === [] && str_contains($w->a('Protokoll'), 'kein Bild für Telegram, die Kamera hat keinen Schnappschuss geliefert'), 'Kamera liefert nichts: kein altes Bild, Grund im Protokoll');
check(count(array_filter(telegramTexts(), fn ($h) => str_contains(urldecode($h['options'][CURLOPT_POSTFIELDS]), 'Kamerabild nicht abrufbar'))) === 1, 'dafür ein Text per Telegram');
$w->close('Wohnzimmer');
$arm();
$old = Kernel::$httpReplies;
Kernel::$httpReplies = ['https://api.telegram.org/bot123:ABC/sendPhoto' => [400, '']] + $old;
$w->open('Wohnzimmer');
Kernel::advance(20);
check(str_contains($w->a('Protokoll'), 'Telegram-Bild fehlgeschlagen (HTTP 400'), 'Telegram lehnt ab: Störung im Protokoll');
Kernel::$httpReplies = $old;
$w->close('Wohnzimmer');
$w->alarm->RequestAction('CfgCameraTelegram', false);
$arm();
$w->open('Wohnzimmer');
Kernel::advance(20);
check(count(hikCalls()) === 1 && telegramPhotos() === [], 'Schalter aus: nur Aufnahme');
$w->close('Wohnzimmer');
$w->alarm->RequestAction('CfgCameraTelegram', true);
unset(Kernel::$objects[IPS_GetObjectIDByIdent('SnapshotMedia', $hik)]);
$arm();
$w->open('Wohnzimmer');
Kernel::advance(20);
check(str_contains($w->a('Protokoll'), 'Schnappschuss-Bild anlegen'), 'Schnappschuss im Hikvision-Modul aus: Hinweis nennt die Einstellung');

// ---------------------------------------------------------------- v1.9.21: Sicherheit und Datenschutz
scenario('99. Automatisch entschärfen nur mit WLAN und Geofence derselben Person (v1.9.21)');
$armed = function (array $names = ['Max', 'Frau', 'Sohn']) use (&$w, &$geo): void {
    $w = new World('2026-12-18 10:00:00', ['NightAuto' => false]);
    $w->alarm->RequestAction('CfgAutoDisarmArrival', true);
    $geo = geofence($w, $names);
    foreach (['Max', 'Frau', 'Sohn', 'Mutter', 'Vater'] as $n) {
        phoneAndGeo($w, $geo, $n, false);
    }
    Kernel::advance(11 * 60);
    Kernel::advance(61);
    Kernel::advance(3600);
};
$log = function () use (&$w): string { return (string) $w->a('Protokoll'); };
$armed();
check($w->state() === 'Abwesend scharf', 'alle weg: Abwesend scharf');
$w->phone('Max', true);
Kernel::advance(20);
check($w->state() === 'Abwesend scharf' && $w->a('Abwesend') === true, 'nur WLAN: bleibt scharf');
check(str_contains($log(), 'Max im WLAN, aber keine aktuelle Geofence-Meldung „zuhause“: bleibt scharf'), 'Protokoll nennt die fehlende Geofence-Meldung');
$w->set($geo['Frau'], true);
Kernel::advance(20);
check($w->state() === 'Abwesend scharf', 'Geofence einer anderen Person zählt nicht');
$w->set($geo['Max'], true);
Kernel::advance(6);
check($w->state() === 'Unscharf' && str_contains($log(), 'Unscharf (Ankunft: Max)'), 'Geofence derselben Person kommt etwas später: unscharf');
$armed();
$w->set($geo['Max'], true);
Kernel::advance(20);
check($w->state() === 'Abwesend scharf' && $w->p('AnkunftErwartet') === true, 'nur Geofence: bleibt scharf');
$w->phone('Max', true);
Kernel::advance(6);
check($w->state() === 'Unscharf', 'erst Geofence, dann WLAN: unscharf');
$armed();
$w->set($geo['Max'], true);
Kernel::advance(6 * 60);
$w->phone('Max', true);
Kernel::advance(20);
check($w->state() === 'Abwesend scharf', 'Geofence-Meldung älter als das Ankunftsfenster: bleibt scharf');
$armed();
$w->phone('Max', true);
Kernel::advance(5 * 60 + 10);
check(str_contains($log(), 'Ankunftsfenster vorbei, keine Geofence-Meldung'), 'Fenster ohne Geofence vorbei: Protokolleintrag');
$w->set($geo['Max'], true);
Kernel::advance(60);
check($w->state() === 'Abwesend scharf', 'danach entschärft auch der Geofence nicht mehr');
phoneAndGeo($w, $geo, 'Frau', true);
Kernel::advance(6);
check($w->state() === 'Unscharf' && str_contains($log(), 'Unscharf (Ankunft: Frau)'), 'zweite Person mit WLAN und Geofence entschärft, obwohl „Jemand zuhause“ schon an war');
$armed(['Frau']);
$w->phone('Max', true);
Kernel::advance(20);
check($w->state() === 'Abwesend scharf' && str_contains($log(), 'Max im WLAN, aber keine aktuelle Geofence-Meldung'), 'Person ganz ohne Geofence: bleibt scharf');
$armed();
$w->pres->RequestAction('CfgUseGeofence', false);
phoneAndGeo($w, $geo, 'Max', true);
Kernel::advance(20);
check($w->state() === 'Abwesend scharf', '„Geofence nutzen“ aus: bleibt scharf');
// Bestehende Installation: Einstellungs-Variable gibt es schon (an), neue Vorgabe im Formular ändert sie nicht von selbst
$w = new World('2026-12-18 10:00:00', ['AutoDisarmArrival' => true]);
$w->alarm->ApplyChanges();
check($w->alarm->_value('CfgAutoDisarmArrival') === true, 'bestehende Installation mit gespeichertem „an“: bleibt an');

scenario('100. UniFi: Geräte im Gäste-WLAN zählen nicht, „Nur diese WLANs“ (v1.9.21)');
/** Antwort der offiziellen API: $guests sind über das Gäste-WLAN verbunden. */
function unifiGuests(array $names, array $guests, bool $access = true): void
{
    unifiOnline(array_merge($names, $guests));
    $key = UNI . '/sites/site-1/clients';
    $json = json_decode(Kernel::$httpReplies[$key][1], true);
    foreach ($json['data'] as &$c) {
        if (in_array($c['name'], $guests, true)) {
            $c['access'] = ['type' => 'GUEST', 'authorized' => true];
        }
        if (!$access) {
            unset($c['access']);
        }
    }
    unset($c);
    Kernel::$httpReplies[$key][1] = json_encode($json);
}
$formText = fn (World $w) => json_encode(json_decode((string) $w->pres->GetConfigurationForm(), true), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
$w = unifiWorld('2026-12-18 10:00:00', ['Max', 'Frau']);
$pl = fn () => (string) $w->p('Protokoll');
check($w->p('AnzahlZuhause') === 2 && !str_contains($formText($w), '%UNIFIFILTER%') && !str_contains($formText($w), 'ACHTUNG: Der Controller'), 'normales WLAN zählt, Formular ohne Warnung');
unifiGuests(['Max'], ['Frau']);
Kernel::advance(20);
check(str_contains($pl(), 'Frau: Handy ist verbunden, zählt aber nicht (Gäste-WLAN)'), 'Handy wechselt ins Gäste-WLAN: Protokoll nennt den Grund');
Kernel::advance(11 * 60);
check($w->p('P' . MAC['Frau']) === false && $w->p('P' . MAC['Max']) === true, 'API-Schlüssel: Gäste-WLAN zählt nicht als zuhause');
check(substr_count($pl(), 'Frau: Handy ist verbunden, zählt aber nicht') === 1, 'Hinweis nur einmal');
$out = APRES_TestUniFi($w->presId);
check(str_contains($out, 'davon 1 nicht gezählt') && str_contains($out, 'verbunden, zählt aber nicht: Gäste-WLAN'), 'Test-Knopf zeigt den Grund');
unifiGuests(['Max'], [], false);
Kernel::advance(20);
check(str_contains($formText($w), 'ACHTUNG: Der Controller liefert keine Angabe, welche Geräte Gäste sind') && str_contains($pl(), 'keine Angabe, welche Geräte Gäste sind'), 'keine Gast-Angabe in der Antwort: Warnung im Formular und Protokoll');
// "Nur diese WLANs" mit API-Schlüssel: nicht still alles zulassen
unifiOnline(['Max', 'Frau']);
$w->pres->_setProperty('UniFiSSIDs', 'Heimnetz');
$w->pres->ApplyChanges();
Kernel::advance(60);
check($w->pres->_status() === 203 && $w->p('Verbindung') === false, 'WLAN-Filter mit API-Schlüssel: Fehlerstatus, Quelle gilt als gestört');
check(str_contains($formText($w), 'ACHTUNG: „Nur diese WLANs“ geht nicht mit API-Schlüssel') && $w->p('P' . MAC['Frau']) === false, 'Formular erklärt es, niemand kommt dadurch an');
// lokaler Benutzer: Gäste und fremde WLANs
$base = 'https://192.168.10.10:11443';
$row = fn (string $n, array $x) => ['mac' => strtolower(implode(':', str_split(MAC[$n], 2)))] + $x;
$w = new World('2026-12-18 10:00:00', [], ['Max']);
Kernel::$httpReplies = [
    $base . '/api/auth/login' => [200, '{}', ['HTTP/1.1 200 OK', 'Set-Cookie: TOKEN=abc123; path=/; HttpOnly']],
    $base . '/proxy/network/api/s/default/stat/sta' => [200, json_encode(['data' => [
        $row('Max', ['essid' => 'Heimnetz', 'is_guest' => false]),
        $row('Frau', ['essid' => 'Gast', 'is_guest' => true]),
        $row('Sohn', ['essid' => 'Werkstatt', 'is_guest' => false]),
        $row('Mutter', ['essid' => 'Gast', 'is_guest' => false, '_is_guest_by_uap' => true]),
        $row('Vater', ['is_wired' => true, 'is_guest' => false])
    ]])]
];
foreach (['Source' => 1, 'UniFiHost' => '192.168.10.10', 'UniFiAuth' => 1, 'UniFiUser' => 'symcon', 'UniFiPassword' => 'pw'] as $k => $v) {
    $w->pres->_setProperty($k, $v);
}
$w->pres->_setAttribute('PersonState', '{}');
$w->pres->ApplyChanges();
$home = fn () => array_values(array_filter(array_keys(MAC), fn ($n) => $w->p('P' . MAC[$n]) === true));
check($home() === ['Max', 'Sohn', 'Vater'], 'lokaler Benutzer: Gäste (is_guest, _is_guest_by_uap) zählen nicht');
$w->pres->_setProperty('UniFiSSIDs', 'Heimnetz, Garten');
$w->pres->_setAttribute('PersonState', '{}');
$w->pres->ApplyChanges();
check($w->pres->_status() === 102 && $home() === ['Max'], '„Nur diese WLANs“: nur das eingetragene WLAN zählt');
$out = APRES_TestUniFi($w->presId);
check(str_contains($out, 'anderes WLAN „Werkstatt“') && str_contains($out, 'kein WLAN-Name'), 'Test-Knopf nennt das andere WLAN');

scenario('101. Geofence: eigener Schlüssel je Person, alte und wiederholte Meldungen, Übergang (v1.9.21)');
/** Schlüssel einer Person aus der Adresse im Formular lesen, wie beim Kopieren in die App. */
function geoKey(World $w, string $name): string
{
    foreach (json_decode((string) $w->pres->GetConfigurationForm(), true)['actions'][0]['items'] as $item) {
        if (str_starts_with($item['caption'] ?? '', $name . ': ') && preg_match('/key=([0-9a-f]+)/', $item['value'] ?? '', $m)) {
            return $m[1];
        }
    }
    return '';
}
function hookWorld(array $props = []): World
{
    $w = unifiWorld('2026-12-18 10:00:00', ['Max', 'Frau']);
    Kernel::createInstance(0, 'WebHook Control', '{015A6EB8-D6E5-4B93-B496-0D3F77AE9FE1}', ['Hooks' => '[]']);
    foreach ($props as $k => $v) {
        $w->pres->_setProperty($k, $v);
    }
    $w->pres->ApplyChanges();
    Kernel::flush();
    return $w;
}
$geoState = fn (World $w, string $n) => json_decode($w->pres->_getAttribute('HookGeo'), true)[MAC[$n]][0] ?? null;
$w = hookWorld();
$pl = fn () => (string) $w->p('Protokoll');
$max = geoKey($w, 'Max');
$frau = geoKey($w, 'Frau');
check(strlen($max) === 48 && strlen($frau) === 48 && $max !== $frau, 'jede Person hat einen eigenen zufälligen Schlüssel im Formular');
$out = hook($w, [], ['key' => $max, 'event' => 'exit'], null);
check(str_starts_with($out, 'OK: Max') && $geoState($w, 'Max') === false, 'Adresse mit Schlüssel reicht, ohne Benutzer und Passwort');
$out = hook($w, [], ['key' => $max, 'person' => 'Frau', 'event' => 'exit'], null);
check(str_contains($out, 'gilt nicht für') && $geoState($w, 'Frau') === null, 'Schlüssel von Max gilt nicht für Frau');
$out = hook($w, [], ['key' => str_repeat('0', 48), 'person' => 'Max', 'event' => 'enter'], null);
check(str_contains($out, 'Schlüssel unbekannt') && $geoState($w, 'Max') === false, 'falscher Schlüssel wird abgelehnt');
check(!str_contains($pl(), $max), 'Schlüssel steht nicht im Protokoll');
$w->pres->ApplyChanges();
check(geoKey($w, 'Max') === $max, 'Schlüssel bleibt beim Übernehmen gleich');
APRES_RenewGeoKey($w->presId, 'Max');
$new = geoKey($w, 'Max');
check($new !== $max && $new !== '' && geoKey($w, 'Frau') === $frau, 'neuer Schlüssel nur für Max');
check(str_contains(hook($w, [], ['key' => $max, 'event' => 'enter'], null), 'Schlüssel unbekannt'), 'alter Schlüssel gilt sofort nicht mehr');
// Zeitstempel
Kernel::advance(1000);
$send = fn (string $event, string $field, $value) => hook($w, [$field => (string) $value], ['key' => $new, 'event' => $event], null);
check(str_contains($send('enter', 'timestamp', time() - 601), 'zu alt') && $geoState($w, 'Max') === false, 'Meldung älter als 10 min wird verworfen');
check(str_contains($pl(), 'ist zu alt'), 'und steht im Protokoll');
$t0 = time() - 60;
check(str_starts_with($send('enter', 'timestamp', $t0), 'OK') && $geoState($w, 'Max') === true, 'aktuelle Meldung gilt');
check(str_starts_with($send('exit', 'tst', $t0 + 30), 'OK') && $geoState($w, 'Max') === false, 'neuere Meldung gilt');
check(str_contains($send('enter', 'timestamp', $t0), 'schon verarbeitet') && $geoState($w, 'Max') === false, 'wiederholte Meldung wird ignoriert');
check(str_starts_with($send('enter', 'timestamp', ($t0 + 40) . '000'), 'OK'), 'Millisekunden werden erkannt');
Kernel::advance(60);
check(str_starts_with($send('exit', 'date', date('Y-m-d\\TH:i:s') . ' 0000'), 'OK'), 'ISO-Zeit als Ortszeit (Plus als Leerzeichen angekommen)');
Kernel::advance(60);
check(str_starts_with($send('enter', 'date', \gmdate('Y-m-d\\TH:i:s\\Z', time())), 'OK'), 'ISO-Zeit in UTC');
Kernel::advance(60);
check(str_starts_with($send('exit', 'date', date('Y-m-d\\TH:i:s') . '+01:00'), 'OK'), 'ISO-Zeit mit Zeitzone');
check(str_contains($send('enter', 'date', date('Y-m-d\\TH:i:s') . '-05:00'), 'zu alt'), 'andere Zeitzone wird umgerechnet');
Kernel::advance(60);
check(str_starts_with($send('enter', 'date', date('d.m.Y H:i:s')), 'OK'), 'deutsches Datum');
check(str_starts_with($send('exit', 'time', '10:15'), 'OK') && str_starts_with($send('enter', 'time', ''), 'OK'), 'nicht lesbarer Zeitstempel: Meldung gilt wie ohne');
// neue Instanz: kurzes gemeinsames Passwort wird nicht angenommen
$short = ['GeoUser' => 'geo', 'GeoPassword' => 'geheim'];
$w = hookWorld($short);
$out = hook($w, ['entry' => '0'], ['person' => 'Max'], 'geo', 'geheim');
check(str_contains($out, 'kürzer als 12 Zeichen') && $geoState($w, 'Max') === null, 'neue Instanz: Passwort unter 12 Zeichen gilt nicht');
// Update einer vorhandenen Installation mit kurzem Passwort: 30 Tage Übergang
$w = new World('2026-12-18 10:00:00');
Kernel::createInstance(0, 'WebHook Control', '{015A6EB8-D6E5-4B93-B496-0D3F77AE9FE1}', ['Hooks' => '[]']);
$pl = fn () => (string) $w->p('Protokoll');
foreach ($short as $k => $v) {
    $w->pres->_setProperty($k, $v);
}
$w->pres->_setAttribute('GeoShortUntil', -1);
$w->pres->ApplyChanges();
$form = fn () => json_encode(json_decode((string) $w->pres->GetConfigurationForm(), true), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
check(str_contains($pl(), 'gilt nur noch bis 17.01.2027') && str_contains($form(), 'gilt nur noch bis 17.01.2027'), 'Update: kurzes Passwort gilt noch 30 Tage, Datum im Protokoll und Formular');
$out = hook($w, ['entry' => '1'], ['person' => 'Max'], 'geo', 'geheim');
check(str_starts_with($out, 'OK: Max') && str_contains($pl(), 'Max: Handy benutzt noch die gemeinsame Geofence-Anmeldung') && str_contains($form(), 'Noch nicht umgestellt: Max'), 'Übergang: altes Handy geht weiter, mit Hinweis');
$persons = array_column(json_decode(APRES_GetPersons($w->presId), true), null, 'name');
check($persons['Max']['geofence'] === true && $persons['Max']['geofenceAt'] === 0, 'gemeinsame Anmeldung zählt nicht als Nachweis zum Entschärfen');
hook($w, ['entry' => '1'], ['key' => geoKey($w, 'Max')], null);
$persons = array_column(json_decode(APRES_GetPersons($w->presId), true), null, 'name');
check($persons['Max']['geofenceAt'] === time() && !str_contains($form(), 'Noch nicht umgestellt'), 'eigener Schlüssel zählt, Hinweis verschwindet');
Kernel::$now += 30 * 86400 + 1;
check(str_contains(hook($w, ['entry' => '1'], ['person' => 'Max'], 'geo', 'geheim'), 'kürzer als 12 Zeichen'), 'nach 30 Tagen gilt das kurze Passwort nicht mehr');
check(str_starts_with(hook($w, ['entry' => '1'], ['key' => geoKey($w, 'Max')], null), 'OK'), 'der eigene Schlüssel schon');
$w = hookWorld(['GeoUser' => 'geo', 'GeoPassword' => 'geheim-geheim', 'GeoSharedLogin' => false]);
check(!str_starts_with(hook($w, ['entry' => '1'], ['person' => 'Max']), 'OK'), 'gemeinsame Anmeldung abgeschaltet: abgelehnt');

scenario('102. Geofence: Sperre je Absender (v1.9.21)');
$w = hookWorld(['GeoUser' => 'geo', 'GeoPassword' => 'geheim-geheim']);
$pl = fn () => (string) $w->p('Protokoll');
$fails = fn () => json_decode($w->pres->_getAttribute('HookFails'), true);
$bad = fn (string $remote, ?string $fwd = null) => hook($w, ['entry' => '1'], ['person' => 'Max'], 'geo', 'falsch', $remote, $fwd);
$good = fn (string $remote, ?string $fwd = null) => hook($w, ['entry' => '1'], ['person' => 'Max'], 'geo', 'geheim-geheim', $remote, $fwd);
for ($i = 0; $i < 20; $i++) {
    hook($w, ['entry' => '1'], ['person' => 'Max'], null);
}
check($fails() === [] && substr_count($pl(), 'ohne Schlüssel und ohne Anmeldung') === 1, 'Aufrufe ohne Anmeldung zählen nicht und stehen nur einmal pro Stunde im Protokoll');
check(str_starts_with($good('192.168.10.20'), 'OK'), 'danach geht der Aufruf mit Anmeldung');
for ($i = 0; $i < 5; $i++) {
    $bad('198.51.100.7');
}
check(str_contains($good('198.51.100.7'), 'Zu viele Fehlversuche'), 'dieser Absender ist gesperrt');
check(str_starts_with($good('192.168.10.20'), 'OK'), 'andere Absender sind nicht gesperrt');
check(str_starts_with(hook($w, ['entry' => '1'], ['key' => geoKey($w, 'Max')], null, null, '198.51.100.7'), 'OK'), 'gültiger Schlüssel geht auch beim gesperrten Absender');
Kernel::advance(901);
check(str_starts_with($good('198.51.100.7'), 'OK'), 'nach 15 min ist die Sperre vorbei');
// Symcon Connect: Loopback, der letzte Eintrag in X-Forwarded-For zählt
for ($i = 0; $i < 5; $i++) {
    $bad('127.0.0.1', '10.0.0.' . $i . ', 203.0.113.9');
}
check(array_keys($fails()) === ['203.0.113.9'], 'über Connect zählt der letzte Eintrag der Kopfzeile');
check(str_contains($good('127.0.0.1', '203.0.113.9'), 'Zu viele') && str_starts_with($good('::1', '203.0.113.10'), 'OK'), 'über Connect ist nur dieser Absender gesperrt');
for ($i = 0; $i < 5; $i++) {
    $bad('198.51.100.8', '203.0.113.' . (100 + $i));
}
check(isset($fails()['198.51.100.8']) && !isset($fails()['203.0.113.100']), 'Kopfzeile von anderen Adressen wird nicht beachtet');
$bad('127.0.0.1', 'unsinn');
check(isset($fails()['127.0.0.1']), 'ungültiger Eintrag: Absender bleibt die Verbindung selbst');
$bad('2001:db8:1:2:aaaa::1');
$bad('2001:db8:1:2:bbbb::1');
check(($fails()['2001:db8:1:2::/64'][0] ?? 0) === 2, 'IPv6 wird je Netz (/64) gezählt');
for ($i = 1; $i <= 80; $i++) {
    $bad('198.51.101.' . $i);
}
check(count($fails()) === 50 && isset($fails()['203.0.113.9']), 'höchstens 50 Absender gespeichert, gesperrte bleiben erhalten');
$w->pres->_setAttribute('HookFails', '{"n":5,"first":1,"until":9999999999}');
check(str_starts_with($good('192.168.10.20'), 'OK'), 'alte gemeinsame Sperre aus v1.9.20 wird ignoriert');

scenario('104. PIN für Entschärfen und Quittieren (v1.9.21)');
$w = new World('2026-12-27 12:00:00', ['EntryDelay' => 30, 'ExitDelay' => 10], []);
$tap = function (string $ident, $value) use (&$w) { visuAction($w->alarm->_vid($ident), $value); };
check(@IPS_GetObjectIDByIdent('PinEingabe', $w->alarmId) === false, 'ohne PIN: kein Eingabefeld');
check(str_contains($w->alarm->SetPin('123'), 'Nicht gespeichert') && str_contains($w->alarm->SetPin('12a4'), 'Nicht gespeichert'), 'zu kurz oder keine Ziffern: abgelehnt');
$w->alarm->SetPin('48151');
check(!str_contains((string) $w->alarm->_getAttribute('PinHash'), '48151') && password_verify('48151', $w->alarm->_getAttribute('PinHash')), 'nur ein Hash ist gespeichert');
$tap('CfgExitDelay', 10);
$tap('Modus', 1);
check($w->state() === 'Ausgangsverzögerung', 'scharf schalten geht ohne PIN');
$tap('Modus', 0);
check($w->state() === 'Unscharf', 'Abbrechen in der Ausgangsverzögerung geht ohne PIN');
$tap('Modus', 1);
Kernel::advance(11);
$tap('Quittieren', 1);
$tap('Modus', 0);
$tap('TuerFreigabe', 1);
check($w->state() === 'Abwesend scharf' && $w->alarm->_getAttribute('DoorReleaseUntil') === 0, 'scharf: Quittieren, Unscharf und Türfreigabe warten auf die PIN');
$tap('CfgEntryDelay', 300);
$tap('ProtokollLeeren', 1);
check($w->a('CfgEntryDelay') === 30 && str_contains($w->a('Protokoll'), 'Mit PIN erst entschärfen'), 'Einstellungen und Protokoll sind im scharfen Zustand gesperrt');
$tap('AlexaSchloss', false);
check($w->state() === 'Abwesend scharf' && $w->a('AlexaSchloss') === true, 'Alexa-Schloss entschärft mit PIN nicht');
Kernel::advance(61);
$tap('Modus', 2);
$tap('PinEingabe', '48151');
check($w->state() === 'Nacht scharf', 'PIN führt den zuletzt gedrückten Knopf aus');
$tap('PinEingabe', ' 48151 ');
check($w->state() === 'Unscharf' && $w->a('PinEingabe') === '', 'PIN allein quittiert, das Feld bleibt leer');
$tap('Modus', 1);
Kernel::advance(11);
for ($i = 0; $i < 5; $i++) {
    $tap('PinEingabe', '0000');
}
$tap('PinEingabe', '48151');
check($w->state() === 'Abwesend scharf' && str_contains($w->a('Protokoll'), 'Eingabe 5 min gesperrt'), 'nach 5 falschen Eingaben gesperrt, auch für die richtige PIN');
check(!str_contains(json_encode(Kernel::$log) . $w->a('Protokoll'), '48151') && !str_contains($w->a('Protokoll'), '0000'), 'Eingaben stehen in keinem Protokoll');
Kernel::advance(301);
$tap('PinEingabe', '48151');
check($w->state() === 'Unscharf', 'nach 5 min geht es wieder');
$tap('Modus', 1);
Kernel::advance(11);
$w->alarm->SetMode(0);
check($w->state() === 'Unscharf', 'eigene Skripte (ALARM_SetMode) brauchen keine PIN');
$w->alarm->RemovePin();
$tap('Modus', 1);
Kernel::advance(11);
$tap('Quittieren', 1);
check($w->state() === 'Unscharf' && @IPS_GetObjectIDByIdent('PinEingabe', $w->alarmId) === false, 'PIN gelöscht: wieder wie vorher');

scenario('105. Rufnummern nur in der Konsole, Werte bleiben beim Update (v1.9.21)');
$w = new World('2026-12-27 12:00:00');
$w->alarm->_setProperty('CallNumbers', 'Max 0171 1234567');
$w->alarm->ApplyChanges();
check($w->alarm->GetVariableID('CfgCallNumbers') === 0, 'keine Variable mehr für die Nummern');
// Stand bis v1.9.20 nachstellen: Variable mit anderem Wert als im Formular, im Ordner bzw. direkt an der Instanz
$legacy = function (int $iid, string $folder, string $prop, string $value, string $seed) {
    $vid = Kernel::newId();
    Kernel::$objects[$vid] = ['type' => OBJECTTYPE_VARIABLE, 'parent' => $folder === '' ? $iid : IPS_GetObjectIDByIdent($folder, IPS_GetObjectIDByIdent('OrdnerEinstellungen', $iid)),
        'ident' => 'Cfg' . $prop, 'name' => $prop, 'value' => $value, 'vtype' => 3, 'profile' => '', 'custom' => '', 'updated' => 0];
    $mod = Kernel::$modules[$iid];
    $mod->_setAttribute('SettingsSeed', json_encode([$prop => $seed] + json_decode($mod->_getAttribute('SettingsSeed'), true)));
    return $vid;
};
$old = $legacy($w->alarmId, 'OrdnerAlarmanruf', 'CallNumbers', 'Oma 030 12345', 'Max 0171 1234567');
$w->alarm->ApplyChanges();
$numbers = fn () => (fn () => $this->Cfg('CallNumbers'))->call($w->alarm);
check($numbers() === 'Oma 030 12345', 'bis zur Übernahme gilt die alte Variable');
Kernel::advance(3);
check(IPS_GetProperty($w->alarmId, 'CallNumbers') === 'Oma 030 12345', 'Werte stehen jetzt im Formular');
check(!IPS_VariableExists($old) && $numbers() === 'Oma 030 12345', 'alte Variablen sind weg, die Werte gelten weiter');
$thrown = false;
try {
    $w->alarm->RequestAction('CfgCallNumbers', '0900 1');
} catch (\Throwable $e) {
    $thrown = true;
}
check($thrown && $numbers() === 'Oma 030 12345', 'Bedienung per RequestAction wird abgelehnt');

/** Drei Alarme und ein vierter Versuch: Danach ist der Melder gesperrt (Nacht scharf, 23:00). */
function lockedWorld(array $props = []): World
{
    $w = new World('2026-12-07 22:59:30', ['AlarmDuration' => 10] + $props);
    Kernel::advance(60);
    for ($i = 0; $i < 3; $i++) {
        $w->open('Wohnzimmer');
        Kernel::advance(11);
        $w->close('Wohnzimmer');
    }
    $w->open('Wohnzimmer');
    return $w;
}

scenario('106. Melder-Sperre endet nach einstellbarer Zeit (v1.9.21)');
$w = lockedWorld();
check(IPS_GetProperty($w->alarmId, 'LockMinutes') === 30 && $w->a('GesperrteMelder') === 'Wohnzimmer', 'Vorgabe 30 min, Melder ist gesperrt');
check($w->notified('ignoriert') && str_contains($w->a('Protokoll'), 'gesperrt bis 23:'), 'Mitteilung und Protokoll nennen das Ende der Sperre');
$w->close('Wohnzimmer');
Kernel::advance(29 * 60);
$w->open('Wohnzimmer');
check($w->state() === 'Nacht scharf', 'nach 29 min noch gesperrt');
$w->close('Wohnzimmer');
Kernel::advance(120);
check($w->a('GesperrteMelder') === '' && str_contains($w->a('Protokoll'), 'Sperre nach 30 min beendet'), 'nach 30 min von selbst aufgehoben');
$w->open('Wohnzimmer');
check($w->state() === 'Alarm', 'Melder löst wieder Alarm aus');
Kernel::advance(11);
check(json_decode($w->alarm->GetStatus(), true)['counts'][(string) $w->sensor['Wohnzimmer']] === 1, 'die Zählung beginnt neu');

$w = lockedWorld();
Kernel::advance(31 * 60);
check($w->state() === 'Nacht scharf' && $w->notified('steht aber offen'), 'steht der Melder am Ende der Sperre offen, kommt eine Warnung');

$w = lockedWorld(['LockMinutes' => 0]);
Kernel::advance(3 * 3600);
$w->close('Wohnzimmer');
$w->open('Wohnzimmer');
check($w->state() === 'Nacht scharf' && $w->a('GesperrteMelder') === 'Wohnzimmer', '0 = wie bisher gesperrt bis zum Entschärfen');

$w = lockedWorld();
$w->alarm->_setAttribute('LockedAt', '{}');
Kernel::advance(60);
check($w->a('GesperrteMelder') === 'Wohnzimmer', 'Sperre aus v1.9.20 (ohne Beginn) zählt ab dem Update');
Kernel::advance(31 * 60);
check($w->a('GesperrteMelder') === '', 'und endet dann ebenfalls');

scenario('107. Protokolle: alte Geofence-Angaben entfernen, nach Tagen löschen (v1.9.21)');
$w = hookWorld(['GeoUser' => 'geo', 'GeoPassword' => 'geheim-geheim']);
$old = 'POST device=a1b2c3d4e5, latitude=50.1, longitude=7.6';
$w->pres->_setAttribute('LogCleaned', false);
$w->pres->_setAttribute('Log', json_encode([
    [time() - 60, 'Geofence-Aufruf Max: Zone „Zuhause“ betreten (' . $old . ')', 'hook'],
    [time() - 90, 'Geofence-Aufruf ohne Zuordnung (Gerät „a1b2c3d4e5“ keiner Person zugeordnet): ' . $old, 'fault'],
    [time() - 120, 'Max kommt', 'arrive'],
    [time() - 15 * 86400, 'Frau geht', 'leave']
]));
$w->pres->ApplyChanges();
$log = $w->pres->_getAttribute('Log');
check(!str_contains($log, 'a1b2c3d4e5') && !str_contains($log, '50.1'), 'Gerätekennung und Standort sind aus alten Einträgen entfernt');
$texts = array_column(json_decode($log, true), 1);
check(in_array('Geofence-Aufruf Max: Zone „Zuhause“ betreten', $texts, true) && in_array('Geofence-Aufruf ohne Zuordnung (Gerät keiner Person zugeordnet)', $texts, true) && in_array('Max kommt', $texts, true), 'Person, Zone und Richtung bleiben');
check(!in_array('Frau geht', $texts, true) && IPS_GetProperty($w->presId, 'LogDays') === 14, 'Vorgabe 14 Tage: ältere Einträge sind gelöscht');
hook($w, ['entry' => '1', 'device' => 'a1b2c3d4e5', 'latitude' => '50.1'], ['key' => geoKey($w, 'Max')], null);
check(!str_contains($w->pres->_getAttribute('Log'), 'a1b2c3d4e5') && !str_contains($w->pres->_getAttribute('Log'), '50.1') && !str_contains($w->pres->_getAttribute('Log'), geoKey($w, 'Max')), 'neue Aufrufe ohne Gerätekennung und Schlüssel, halber Standort wird nicht geschrieben');
$w->alarm->LogEvent('Alter Eintrag', 'info');
Kernel::$now += 14 * 86400 + 3600;
Kernel::advance(60);
check(!str_contains($w->alarm->_getAttribute('Log'), 'Alter Eintrag') && !str_contains($w->a('Protokoll'), 'Alter Eintrag'), 'auch die Alarmzentrale löscht nach 14 Tagen, ohne dass etwas passieren muss');
check(!str_contains($w->pres->_getAttribute('Log'), 'Max kommt'), 'die Anwesenheit ebenso');
$w->alarm->RequestAction('CfgLogDays', 0);
$w->alarm->LogEvent('Bleibt', 'info');
Kernel::$now += 40 * 86400;
Kernel::advance(60);
check(str_contains($w->alarm->_getAttribute('Log'), 'Bleibt'), '0 = nur nach Anzahl');

scenario('108. Klingel speichert nur Anrufe der Türsprechanlage, Einrichtung zeitlich begrenzt (v1.9.21)');
$w = cameraWorld('2026-12-27 10:00:00', []);
$bellId = Kernel::createInstance(0, 'Klingel', '{CD23C559-729E-44C1-A6DB-2C69C34EEE19}');
$bell = new Klingel($bellId);
$bell->Create();
$bell->ApplyChanges();
$cm = fn (string $line) => $bell->ReceiveData(json_encode(['DataID' => '{018EF6B5-AB94-40C6-AA53-46943E824ACF}', 'Buffer' => $line . "\n"]));
$last = fn () => $bell->_value('LetzterAnruf');
Kernel::$log = [];
$cm('27.12.26 10:00:01;CALL;0;10;03023125002;01701234567;SIP0;');
$cm('27.12.26 10:00:02;RING;1;040987654321;03023125002;SIP0;');
$cm('27.12.26 10:00:03;CONNECT;1;10;040987654321;');
check($last() === '', 'Telefonate des Haushalts werden nicht gespeichert');
$debug = json_encode(Kernel::$log, JSON_UNESCAPED_UNICODE);
check(!str_contains($debug, '1701234567') && !str_contains($debug, '987654321') && str_contains($debug, '017…'), 'Debug-Ausgabe: fremde Nummern gekürzt');
check(str_contains($bell->StartSetup(), '10:10') && str_contains($last(), 'jetzt klingeln'), 'Einrichtung läuft 10 Minuten');
$cm('27.12.26 10:01:00;CALL;0;12;03023125001;01701234567;SIP0;');
$cm('27.12.26 10:01:05;DISCONNECT;0;0;');
check($last() === '27.12.26 10:01:00;CALL;0;12;03023125001;017…;SIP0;', 'Einrichtung zeigt die eigene Nummer der Türsprechanlage, die gewählte gekürzt');
$cm('27.12.26 10:02:00;RING;1;**12;03023125001;SIP0;');
check(str_contains($last(), 'RING;1;**12;'), 'und den Anrufer, falls die Türsprechanlage hier anruft');
Kernel::advance(601);
check($last() === '', 'nach der Einrichtung ist der Eintrag gelöscht');
$cm('27.12.26 10:12:00;CALL;0;10;03023125002;01701234567;SIP0;');
check($last() === '', 'danach wird wieder nichts gespeichert');
$bell->_setProperty('Number', '03023125001');
$bell->ApplyChanges();
$cm('27.12.26 10:13:00;CALL;0;12;03023125001;01701234567;SIP0;');
check(str_contains($last(), '03023125001') && $bell->_value('Klingel') === true, 'passende Zeile wird gespeichert und klingelt');
$bell->ApplyChanges();
check($last() !== '', 'passender Eintrag bleibt beim Übernehmen');
SetValue($bell->_vid('LetzterAnruf'), '26.12.26 09:00:00;RING;1;040987654321;03023125002;SIP0;');
$bell->ApplyChanges();
check($last() === '', 'fremder Eintrag aus v1.9.20 wird beim Update gelöscht');

scenario('110. Klingel bei externer Kamera: Hikvision-Modul nimmt auf (v1.9.22)');
[$w, $hik] = externalWorld('2026-12-28 10:00:00');
$w->alarm->_setProperty('TelegramChatIDs', '111');
$w->alarm->ApplyChanges();
$captions = fn () => array_map(fn ($h) => $h['options'][CURLOPT_POSTFIELDS]['caption'], telegramPhotos());
$bellId = Kernel::createInstance(0, 'Klingel', '{CD23C559-729E-44C1-A6DB-2C69C34EEE19}');
$bell = new Klingel($bellId);
$bell->Create();
$bell->_setProperty('Number', '03023125001');
$bell->ApplyChanges();
$ring = function () use ($bell): void {
    Kernel::advance(40);
    Kernel::$http = [];
    hikCalls();
    $bell->ReceiveData(json_encode(['DataID' => '{018EF6B5-AB94-40C6-AA53-46943E824ACF}', 'Buffer' => "28.12.26 10:00:05;CALL;1;11;03023125001;030999;SIP1;\n"]));
    Kernel::flush();
};
$w->alarm->RequestAction('CfgCameraBellPhotos', 3);
$ring();
check(hikCalls() === [], 'Klingeln wartet nicht auf die Kamera');
Kernel::advance(2);
check(hikCalls() === ["FireEvent($hik, bell, Klingel, 0, true)"], 'Klingeln unscharf: Video und Bilder über das Hikvision-Modul');
check(count(telegramPhotos()) === 1, 'erstes Klingel-Bild sofort per Telegram');
Kernel::advance(30);
check(count(telegramPhotos()) === 3 && str_starts_with($captions()[0], 'Es klingelt an der Haustür'), 'eigene Anzahl Klingel-Bilder: ' . $captions()[2]);
$w->alarm->RequestAction('CfgCameraBell', 1);
$ring();
Kernel::advance(2);
check(hikCalls() === ["FireEvent($hik, bell, Klingel, 0, false)"], 'Einstellung „Nur Bilder“: kein Video');
$w->alarm->RequestAction('CfgCameraBellTelegram', false);
$ring();
Kernel::advance(10);
check(count(hikCalls()) === 1 && telegramPhotos() === [], 'Klingel ohne Telegram: nur Ordner');
$w->alarm->RequestAction('CfgCameraBell', 0);
$ring();
Kernel::advance(10);
check(hikCalls() === [] && telegramPhotos() === [], 'Einstellung „Nichts“: weder Aufnahme noch Telegram');
$w->alarm->RequestAction('CfgCameraBell', 2);
$w->alarm->RequestAction('CfgCameraBellTelegram', true);
$bell->_setProperty('AlarmInstance', $w->alarmId);
$bell->ApplyChanges();
// Zweite Alarmzentrale auch extern, Klingel nicht zugeordnet: nicht raten
$otherId = Kernel::createInstance(0, 'Alarmzentrale KG', '{C84C57CF-6DD8-43D0-9B4E-DDB2B2D12434}');
$other = new Alarmzentrale($otherId);
$other->Create();
$other->_setProperty('CameraSource', 1);
$other->_setProperty('CameraExternal', $hik);
$other->ApplyChanges();
$ring();
Kernel::advance(10);
check(count(hikCalls()) === 1, 'zwei Wohnungen, Klingel zugeordnet: genau eine Aufnahme');
$bell->_setProperty('AlarmInstance', 0);
$bell->ApplyChanges();
$ring();
Kernel::advance(10);
check(hikCalls() === [] && str_contains(implode("\n", Kernel::$log), 'Alarmzentrale dieser Wohnung'), 'nicht zugeordnet: keine Aufnahme, Hinweis nennt das Feld');

scenario('111. Externe Kamera: Bilder aus dem Video, Vorrang (v1.9.22)');
[$w, $hik] = externalWorld('2026-12-28 10:00:00');
$w->alarm->_setProperty('TelegramChatIDs', '111');
$w->alarm->ApplyChanges();
$bytes = fn () => array_map(fn ($h) => $h['options'][CURLOPT_POSTFIELDS]['photo']->data, telegramPhotos());
$captions = fn () => array_map(fn ($h) => $h['options'][CURLOPT_POSTFIELDS]['caption'], telegramPhotos());
$w->alarm->RequestAction('CfgCameraPhotos', 4);
$w->alarm->RequestAction('CfgCameraPhotoInterval', 1);
$w->alarm->RequestAction('Modus', 2);
Kernel::advance(2);
Kernel::$http = [];
$w->open('Wohnzimmer');
Kernel::advance(1);
Kernel::advance(1);
check(count($bytes()) === 1, 'erstes Bild sofort');
Kernel::advance(1);
check(count($bytes()) === 1, 'Preset: zweites Bild erst nach dem Schwenk');
\HikSim::$frozen = 3;
Kernel::advance(20);
check(count($bytes()) === 4 && count(array_unique($bytes())) === 4, 'noch kein neues Bild im Video: wartet, schickt kein Bild doppelt');
$w->close('Wohnzimmer');
$w->alarm->RequestAction('Modus', 0);
$w->alarm->RequestAction('Modus', 2);
$w->alarm->RequestAction('CfgCameraPhotoInterval', 5);
Kernel::advance(2);
Kernel::$http = [];
$w->open('Wohnzimmer');
Kernel::advance(6);
$w->alarm->Doorbell('Klingel Max');
Kernel::advance(30);
check(count($captions()) === 4 && count(array_filter($captions(), fn ($c) => str_starts_with($c, 'ALARM'))) === 4, 'Klingeln während der Alarm-Serie: Alarm-Bilder laufen weiter');
check(str_contains($w->a('Protokoll'), 'die Bilder zum Alarm haben Vorrang'), 'Grund steht im Protokoll');
$w->close('Wohnzimmer');
$w->alarm->RequestAction('Modus', 0);

scenario('112. Update ohne internes Kamera-Modul: Hinweis, alte Verknüpfungen stören nicht (v2.0.0)');
// Wie nach dem Update: alte Kamera-Instanz ist weg, ihre ID steht noch in Alarmzentrale und Klingel
$former = 54321;
$w = cameraWorld('2026-12-28 12:00:00', ['CameraSource' => 0, 'CameraInstance' => $former]);
$w->alarm->_setAttribute('CameraHint', '');
$w->alarm->ApplyChanges();
$note = 'Das interne Kamera-Modul gibt es ab Version 2.0.0 nicht mehr';
$formHint = function (Alarmzentrale $alarm): bool {
    $items = json_decode($alarm->GetConfigurationForm(), true)['elements'][0]['items'];
    return array_values(array_filter($items, fn ($i) => str_starts_with($i['caption'] ?? '', 'Achtung: Es gibt keine Kamerabilder')))[0]['visible'];
};
check(substr_count($w->a('Protokoll'), $note) === 1 && $formHint($w->alarm) === true, 'stand auf Intern: Störung im Protokoll und Hinweis im Formular');
$w->alarm->ApplyChanges();
check(substr_count($w->a('Protokoll'), $note) === 1, 'nur einmal im Protokoll');
$w->alarm->RequestAction('Modus', 2);
$w->open('Küche');
Kernel::advance(10);
check($w->state() === 'Alarm' && hikCalls() === [] && telegramPhotos() === [], 'Alarm läuft ohne Kamera normal');
$w->close('Küche');
$w->alarm->RequestAction('Modus', 0);
$w->alarm->RequestAction('CfgCameraSource', 1);
check($formHint($w->alarm) === false, 'auf Hikvision-Modul gestellt: Hinweis im Formular ist weg');
$fresh = new World('2026-12-28 12:00:00');
check(!str_contains($fresh->a('Protokoll'), $note) && $formHint($fresh->alarm) === false, 'nie eine Kamera gehabt: kein Hinweis');
$w = cameraWorld('2026-12-28 12:00:00', ['CameraInstance' => $former]);
$w->alarm->_setAttribute('CameraHint', '');
$w->alarm->ApplyChanges();
check(!str_contains($w->a('Protokoll'), $note), 'stand schon auf Extern: kein Hinweis');
// Klingel ohne eingetragene Alarmzentrale findet ihre Wohnung weiter über die alte Kamera-ID
$other = new Alarmzentrale($otherId = Kernel::createInstance(0, 'Alarmzentrale KG', '{C84C57CF-6DD8-43D0-9B4E-DDB2B2D12434}'));
$other->Create();
$other->_setProperty('CameraSource', 1);
$other->_setProperty('CameraExternal', $w->hik);
$other->ApplyChanges();
$bell = new Klingel($bellId = Kernel::createInstance(0, 'Klingel', '{CD23C559-729E-44C1-A6DB-2C69C34EEE19}'));
$bell->Create();
$bell->_setProperty('CameraInstance', $former);
$bell->ApplyChanges();
hikCalls();
check($bell->Ring() === true, 'Klingeln wird gemeldet');
Kernel::advance(2);
check(hikCalls() === ["FireEvent($w->hik, bell, Klingel, 0, true)"], 'zwei Wohnungen: Zuordnung über die frühere Kamera bleibt, genau eine Aufnahme');

scenario('113. Gemeldeter Standort im Protokoll der Anwesenheit (v2.0.2)');
$w = hookWorld();
$key = geoKey($w, 'Max');
$call = function (array $data) use (&$w, $key): string {
    Kernel::advance(5);
    // Wechsel auf "Geofence" im Protokoll überspringen: den Aufruf selbst heraussuchen
    $before = $w->pres->_getAttribute('Log');
    hook($w, [], ['key' => $key] + $data, null);
    $new = array_slice(json_decode($w->pres->_getAttribute('Log'), true), 0, count(json_decode($w->pres->_getAttribute('Log'), true)) - count(json_decode($before, true)));
    foreach ($new as $row) {
        if (str_starts_with($row[1], 'Geofence-Aufruf')) {
            return $row[1];
        }
    }
    return '';
};
$urls = fn () => array_column(json_decode((string) $w->pres->GetConfigurationForm(), true)['actions'][0]['items'], 'value');
check(str_ends_with($urls()[0], '&event=enter&realLatitude=${realLatitude}&realLongitude=${realLongitude}&accuracy=${accuracy}'), 'Adresse im Formular enthält die Platzhalter von EgiGeoZone');
check($call(['event' => 'exit', 'realLatitude' => '50.12345678', 'realLongitude' => '7.65432109', 'accuracy' => '24.6']) === 'Geofence-Aufruf Max: Zone verlassen, Standort 50.1235, 7.6543 (auf 25 m genau)', 'EgiGeoZone: Standort auf 4 Stellen gerundet, mit Genauigkeit');
check(!str_contains($w->pres->_getAttribute('Log') . $w->p('Protokoll') . implode("\n", Kernel::$log), '50.12345'), 'genauer Standort steht nirgends');
check(str_contains($w->p('Protokoll'), 'Standort 50.1235, 7.6543'), 'steht in der Protokoll-Variable');
check(str_ends_with($call(['event' => 'enter', 'latitude' => '50.2', 'longitude' => '7.2', 'realLatitude' => '50.3', 'realLongitude' => '7.3']), 'betreten, Standort 50.3000, 7.3000 (Genauigkeit nicht gemeldet)'), 'Standort des Handys hat Vorrang vor der Zone');
foreach ([['lat', 'lon', 'acc'], ['LAT', 'LNG', 'Accuracy'], ['currentLatitude', 'currentLongitude', 'location_accuracy'], ['Breitengrad', 'Laengengrad', 'Genauigkeit']] as [$a, $b, $c]) {
    check(str_ends_with($call(['event' => 'exit', $a => '-50,1', $b => '7,2', $c => '12']), 'Standort -50.1000, 7.2000 (auf 12 m genau)'), "Schreibweise $a/$b/$c");
}
foreach (['leer' => ['', ''], 'Platzhalter nicht ersetzt' => ['${realLatitude}', '${realLongitude}'], '0/0' => ['0', '0'], 'außerhalb' => ['91', '7'], 'Text' => ['<b>x</b>', '7'], 'Liste' => [['50'], ['7']], 'unendlich' => ['1e999', '7']] as $what => [$a, $b]) {
    check(str_ends_with($call(['event' => 'enter', 'realLatitude' => $a, 'realLongitude' => $b, 'accuracy' => '0']), 'betreten'), "unbrauchbarer Standort ($what): Aufruf zählt, Eintrag ohne Standort");
}
$pos = ['lat' => '50.4', 'lon' => '7.4', 'acc' => '30'];
$text = 'Standort 50.4000, 7.4000 (auf 30 m genau)';
check(str_contains($call($pos), 'nicht erkannt, ' . $text), 'auch ohne erkannte Richtung');
check(str_contains($call($pos + ['zone' => 'Anreise', 'event' => 'enter']), 'Anreise-Zone „Anreise“ betreten, ' . $text), 'auch bei der Anreise-Zone');
check(str_contains($call($pos + ['event' => 'exit', 'timestamp' => (string) (time() - 3600)]), 'ist zu alt (oder Uhr am Handy falsch), ignoriert, ' . $text), 'auch bei veralteter Meldung');
$stamp = $pos + ['event' => 'exit', 'timestamp' => (string) time()];
$call($stamp);
check(str_contains($call($stamp), 'überholt, ignoriert, ' . $text), 'auch bei wiederholter Meldung');
$w->pres->_setProperty('GeoZone', 'Zuhause');
$w->pres->ApplyChanges();
check(str_contains($call($pos + ['event' => 'exit', 'zone' => 'Büro']), 'ist nicht „Zuhause“, ignoriert, ' . $text), 'auch bei anderer Zone');
hook($w, [], ['key' => str_repeat('0', 48), 'event' => 'exit', 'lat' => '51.9', 'lon' => '7.9'], null);
check(!str_contains($w->pres->_getAttribute('Log'), '51.9'), 'abgelehnter Aufruf: kein Standort');
unifiOnline([]);
Kernel::advance(40 * 60);
check(str_contains($w->a('Protokoll'), 'Max gegangen') && !str_contains($w->a('Protokoll') . $w->alarm->_getAttribute('Log'), 'Standort 5'), 'Alarmzentrale erfährt nur Kommen und Gehen, keinen Standort');
$w->pres->_setProperty('GeoLogLocation', false);
$w->pres->ApplyChanges();
check($call($pos + ['event' => 'enter']) === 'Geofence-Aufruf Max: Zone betreten', 'Schalter aus: kein Standort im Protokoll');
check(str_ends_with($urls()[0], '&event=enter'), 'Schalter aus: Adressen ohne Platzhalter');

scenario('114. Anwesenheit, WLAN und Geofence im Archiv (v2.0.2)');
$w = hookWorld();
$names = function () use (&$w): array {
    $on = [];
    foreach (IPS_GetChildrenIDs($w->presId) as $id) {
        if (\ArchiveSim::on($id)) {
            $on[] = IPS_GetObject($id)['ObjectIdent'];
        }
    }
    sort($on);
    return $on;
};
check($names() === [], 'kein Archiv vorhanden: nichts passiert, kein Fehler');
Kernel::createInstance(0, 'Archive', '{43192F0B-135B-4CE7-A0A7-1475603F3060}');
$vid = fn (string $ident) => IPS_GetObjectIDByIdent($ident, $w->presId);
\ArchiveSim::$pending[$vid('Anwesend')] = true; // hat der Benutzer selbst eingeschaltet
$w->pres->ApplyChanges();
$expect = ['Anwesend', 'NaehertSich'];
foreach (json_decode($w->pres->GetPersons(), true) as $p) {
    array_push($expect, 'P' . $p['mac'], 'W' . $p['mac']);
}
sort($expect);
check($names() === $expect, 'eingeschaltet: Jemand zuhause, nähert sich, je Person zuhause und WLAN, sonst nichts (kein Protokoll)');
hook($w, [], ['key' => geoKey($w, 'Max'), 'event' => 'exit'], null);
check(in_array('U' . MAC['Max'], $names(), true), 'Geofence-Variable „im Umfeld“ kommt beim ersten Aufruf dazu');
check($w->p('W' . MAC['Max']) === true && $w->p('U' . MAC['Max']) === false, 'im WLAN, Geofence „weg“: beide Werte getrennt sichtbar');
unifiOnline(['Frau']);
Kernel::advance(60);
check($w->p('W' . MAC['Max']) === false && $w->p('P' . MAC['Max']) === true, 'WLAN weg, zählt in der Karenzzeit noch als zuhause');
\ArchiveSim::$pending[$vid('W' . MAC['Max'])] = false;
$count = count(\ArchiveSim::$sets);
$w->pres->ApplyChanges();
check(!\ArchiveSim::on($vid('W' . MAC['Max'])) && count(\ArchiveSim::$sets) === $count, 'von Hand abgeschaltet: bleibt aus');
$w->pres->_setProperty('ArchiveVariables', false);
$w->pres->ApplyChanges();
check($names() === ['Anwesend'], 'Schalter aus: nur die selbst eingeschalteten werden abgeschaltet');
$w->pres->_setProperty('ArchiveVariables', true);
$w->pres->ApplyChanges();
check(in_array('W' . MAC['Max'], $names(), true) && in_array('U' . MAC['Max'], $names(), true), 'Schalter wieder an: alle wieder im Archiv');

scenario('115. Batteriemonitor der Meldezentrale statt eigener Batterieprüfung (v2.0.3)');
$w = new World('2026-12-29 08:00:00');
$serial = fn (string $name) => explode(':', IPS_GetProperty(IPS_GetParent($w->sensor[$name]), 'Address'))[0];
$all = fn (array $change = []) => array_merge(array_fill_keys(array_map($serial, array_keys($w->sensor)), 'ok'), $change);
$low = fn (string $name) => str_contains((string) $w->a('StoerungText'), 'Batterie leer: ' . $name);
$w->set($w->maint['Küche']['LOW_BAT'], true);
Kernel::advance(62 * 60);
check($low('Küche'), 'ohne Verknüpfung wie bisher: LOWBAT-Variable steht dauerhaft auf true, Störung');
Kernel::$notifications = [];
$w->alarm->RequestAction('Modus', 2);
check(count(array_filter(Kernel::$notifications, fn ($n) => str_contains($n, 'Scharf trotz Störung'))) === 1, 'Fehlmeldung nachgestellt: „Scharf trotz Störung“ beim Scharfschalten');
$w->alarm->RequestAction('Modus', 0);

\BatterySim::reset($all());
$mzb = Kernel::createInstance(0, 'Batteriemonitor', '{275B0407-7363-43DE-81D0-46F7DB84F3DC}');
$w->alarm->_setProperty('BatteryInstance', $mzb);
$w->alarm->ApplyChanges();
Kernel::advance(61);
check($w->a('Stoerung') === false, 'Batteriemonitor sagt OK: Störung weg, obwohl die Symcon-Variable weiter true ist');
Kernel::$notifications = [];
Kernel::advance(3 * 3600);
$w->alarm->RequestAction('Modus', 2);
check(count(array_filter(Kernel::$notifications, fn ($n) => str_contains($n, 'Batterie') || str_contains($n, 'trotz'))) === 0, 'scharf ohne Batterie-Warnung');
$calls = \BatterySim::$calls;
$w->alarm->RequestAction('Modus', 0);
$w->alarm->RequestAction('Modus', 2);
$w->set($w->maint['Wohnzimmer']['LOW_BAT'], true);
check(\BatterySim::$calls === $calls, 'Scharfschalten und Ereignisse fragen den Batteriemonitor nicht ab (kein Warten auf die CCU)');
$w->set($w->maint['Wohnzimmer']['LOW_BAT'], false);
Kernel::advance(3600);
check(\BatterySim::$calls - $calls >= 11 && \BatterySim::$calls - $calls <= 13, 'Abfrage alle 5 Minuten');
$w->alarm->RequestAction('Modus', 0);

\BatterySim::$states = $all([$serial('Haustür') => 'low', $serial('Wohnzimmer') => 'watch']);
Kernel::$notifications = [];
Kernel::advance(50 * 60);
check(!$low('Haustür'), 'Batteriemonitor meldet schwach: „melden nach 60 min“ gilt auch hier');
Kernel::advance(17 * 60);
check($low('Haustür') && !$low('Wohnzimmer') && !$low('Küche'), 'danach Störung nur für das schwache Gerät, „beobachten“ ist keine');
check(count(array_filter(Kernel::$notifications, fn ($n) => str_contains($n, 'Batterie leer: Haustür'))) === 1, 'eine Mitteilung');
$text = $w->alarm->CheckBatteries();
check(str_contains($text, 'Haustür: Batteriemonitor: schwach') && str_contains($text, 'Küche: Batteriemonitor: OK; Symcon-Variable LOW_BAT #' . $w->maint['Küche']['LOW_BAT'] . ': schwach seit 29.12.2026 08:00'), 'Knopf „Batterien jetzt prüfen“ zeigt beide Quellen');

\BatterySim::$throw = 'kaputt';
Kernel::advance(9 * 60);
check($low('Haustür') && !str_contains($w->a('StoerungText'), 'Batteriemonitor'), 'kurzer Ausfall: letzter Stand bleibt, keine Störung');
Kernel::advance(9 * 60);
check(str_contains($w->a('StoerungText'), 'Batteriemonitor liefert keine Daten') && !$low('Küche'), 'längerer Ausfall: Störung, aber keine Rückkehr zur falschen Batteriemeldung');
\BatterySim::reset($all());
Kernel::advance(61);
check($w->a('Stoerung') === false, 'Batteriemonitor wieder da, alle OK: Störung weg');

Kernel::$objects[$w->ccu]['status'] = 201;
$calls = \BatterySim::$calls;
\BatterySim::$states = $all([$serial('Küche') => 'low']);
Kernel::advance(2 * 3600);
check(\BatterySim::$calls === $calls && !$low('Küche'), 'CCU weg: letzter Stand bleibt, die veraltete Variable zählt nicht');
Kernel::$objects[$w->ccu]['status'] = 102;

$states = $all();
unset($states[$serial('Küche')]);
\BatterySim::$states = $states;
Kernel::advance(70 * 60);
check($low('Küche'), 'Gerät im Batteriemonitor nicht gelistet: eigene Prüfung gilt für dieses Gerät');
$w->alarm->RequestAction('CfgMonitorBattery', false);
Kernel::advance(61);
$calls = \BatterySim::$calls;
Kernel::advance(3600);
check($w->a('Stoerung') === false && \BatterySim::$calls === $calls, '„Batterie überwachen“ aus: keine Störung, keine Abfrage');
$w->alarm->RequestAction('CfgMonitorBattery', true);
$w->alarm->_setProperty('BatteryInstance', $w->ccu);
$w->alarm->ApplyChanges();
check(str_contains($w->alarm->CheckBatteries(), 'ist kein Batteriemonitor'), 'falsche Instanz gewählt: klarer Hinweis');
$w->alarm->_setProperty('BatteryInstance', 0);
$w->alarm->ApplyChanges();
Kernel::advance(62 * 60);
check($low('Küche'), 'Feld wieder leer: eigene Prüfung wie bisher');

// ---------------------------------------------------------------- v2.0.4: Bewohner kommt mit einem Gast nach Hause
scenario('116. Gast öffnet die Haustür, Bewohnerin kommt gleich danach ins WLAN: unscharf (v2.0.4)');
/** Kellerwohnung: Mutter und Vater wohnen dort, die anderen sind „Nur Türfreigabe“ und im gemeinsamen WLAN. */
function guestHome(array $mother = [], array $cfg = []): World
{
    $w = unifiWorld('2026-12-18 09:00:00', ['Max', 'Frau', 'Sohn', 'Mutter', 'Vater']);
    Kernel::createInstance(0, 'WebHook Control', '{015A6EB8-D6E5-4B93-B496-0D3F77AE9FE1}', ['Hooks' => '[]']);
    $rows = [];
    foreach (MAC as $n => $mac) {
        $own = in_array($n, ['Mutter', 'Vater'], true);
        $rows[] = array_merge(['Name' => $n, 'MAC' => implode(':', str_split($mac, 2)), 'CountsPresence' => $own, 'MayOperate' => $own, 'DoorOnly' => !$own], $n === 'Mutter' ? $mother : []);
    }
    $w->pres->_setProperty('Persons', json_encode($rows));
    $w->pres->ApplyChanges();
    Kernel::flush();
    foreach (array_merge(['CfgAutoDisarmArrival' => true, 'CfgDoorReleaseMode' => 1], $cfg) as $k => $v) {
        $w->alarm->RequestAction($k, $v);
    }
    hook($w, [], ['key' => geoKey($w, 'Vater'), 'event' => 'enter'], null);
    unifiOnline(['Max', 'Frau', 'Sohn']);
    Kernel::advance(45 * 60);
    return $w;
}
$all = ['Max', 'Frau', 'Sohn', 'Mutter'];
$alog = function () use (&$w): string { return (string) $w->a('Protokoll'); };
foreach ([true, false] as $auto) {
    $w = guestHome(['Detection' => 1], ['CfgAutoDisarmArrival' => $auto]);
    check($w->state() === 'Abwesend scharf', 'alle Bewohner weg: Abwesend scharf');
    $w->open('Haustür');
    check($w->state() === 'Abwesend scharf' && str_contains($alog(), 'Türfreigabe durch'), 'Gast öffnet die Haustür: bleibt scharf');
    Kernel::advance(60);
    unifiOnline($all);
    Kernel::advance(20);
    check($w->state() === 'Unscharf' && $w->a('Abwesend') === false && str_contains($alog(), 'Unscharf (Mutter (WLAN, Haustür kurz vorher geöffnet))'), 'Bewohnerin kommt während der Türfreigabe ins WLAN: unscharf (Automatik ' . ($auto ? 'an' : 'aus') . ')');
    unifiOnline(array_merge($all, ['Vater']));
    Kernel::advance(6 * 60);
    $w->open('Wohnzimmer');
    check($w->state() === 'Unscharf', 'Fenster danach geöffnet: kein Alarm');
}
$w = guestHome(['Detection' => 1], ['CfgAutoDisarmArrival' => false]);
unifiOnline($all);
Kernel::advance(20);
check($w->state() === 'Abwesend scharf', 'Haustür blieb zu, nur WLAN: bleibt scharf');
$w = guestHome(['Detection' => 1], ['CfgAutoDisarmArrival' => false]);
$w->alarm->ReleaseDoor();
Kernel::advance(30);
unifiOnline($all);
Kernel::advance(20);
check($w->state() === 'Abwesend scharf', 'Tür nur per Knopf freigegeben, nicht geöffnet: bleibt scharf');
$w = guestHome(['Detection' => 1], ['CfgAutoDisarmArrival' => false]);
$w->open('Haustür');
Kernel::advance(5 * 60 + 10);
unifiOnline($all);
Kernel::advance(20);
check($w->state() === 'Abwesend scharf', 'Bewohnerin erst nach Ende der Türfreigabe: bleibt scharf');
$w = guestHome(['Detection' => 1], ['CfgAutoDisarmArrival' => false]);
$w->alarm->RequestAction('Gastmodus', true);
$w->open('Haustür');
Kernel::advance(30);
unifiOnline($all);
Kernel::advance(20);
check($w->state() === 'Abwesend scharf', 'Gastmodus an: bleibt scharf');
$w = guestHome(['Detection' => 1]);
$w->alarm->RequestAction('Modus', 3);
Kernel::advance(180);
$w->open('Haustür');
Kernel::advance(30);
unifiOnline($all);
Kernel::advance(20);
check($w->state() === 'Urlaub scharf', 'Urlaub: bleibt scharf (' . $w->state() . ')');
$w = guestHome(['Detection' => 1]);
$w->open('Haustür');
unifiOnline(['Max', 'Frau']);
Kernel::advance(11 * 60);
$w->close('Haustür');
$w->open('Haustür');
unifiOnline(['Max', 'Frau', 'Sohn']);
Kernel::advance(20);
check($w->state() === 'Abwesend scharf', 'weiterer Gast kommt: entschärft nicht');

scenario('117. Bleibt trotz Anwesenheit scharf: Protokoll nennt den Grund, Mitteilung (v2.0.4)');
$w = guestHome(['Detection' => 1]);
Kernel::$notifications = [];
unifiOnline($all);
Kernel::advance(20);
check(str_contains($alog(), 'bleibt scharf. Grund: Mutter (Erkennung steht auf „Nur WLAN“'), '„Nur WLAN“ als Grund im Protokoll');
hook($w, [], ['key' => geoKey($w, 'Mutter'), 'event' => 'enter'], null);
check(str_contains((string) $w->p('Protokoll'), 'Geofence-Aufruf Mutter: Zone betreten. Wird nicht ausgewertet: Erkennung steht auf „Nur WLAN“'), 'Geo-Aufruf sagt, dass er nicht zählt');
check(!$w->notified('Noch scharf'), 'innerhalb des Ankunftsfensters noch keine Mitteilung');
Kernel::advance(5 * 60 + 10);
check($w->notified('Zuhause laut WLAN: Mutter'), 'Fenster vorbei: Mitteilung „Noch scharf“');
unifiOnline(array_merge($all, ['Vater']));
Kernel::advance(20);
check(str_contains($alog(), 'Grund: Vater (letzter Geofence-Aufruf 09:00 „betreten“)'), 'alte Geofence-Meldung mit Uhrzeit im Protokoll');
$gv = 0;
$w = guestHome();
$gv = Kernel::createVariable(0, '', 'Mutter zuhause', VARIABLETYPE_BOOLEAN, false);
$rows = json_decode(IPS_GetProperty($w->presId, 'Persons'), true);
foreach ($rows as &$r) {
    if ($r['Name'] === 'Mutter') {
        $r['GeofenceID'] = $gv;
    }
}
unset($r);
$w->pres->_setProperty('Persons', json_encode($rows));
$w->pres->ApplyChanges();
unifiOnline($all);
Kernel::advance(20);
check(str_contains($alog(), 'Mutter (es zählt die eingetragene Geofence-Variable #' . $gv . ', sie steht auf „weg“)'), 'stehen gebliebene Geofence-Variable als Grund');
$w = guestHome();
Kernel::$notifications = [];
unifiOnline($all);
Kernel::advance(20);
check(str_contains($alog(), 'Mutter (noch nie ein Geofence-Aufruf)'), 'kein Aufruf als Grund');
hook($w, [], ['key' => geoKey($w, 'Mutter'), 'event' => 'enter'], null);
Kernel::advance(6);
check($w->state() === 'Unscharf', 'WLAN mit Geofence, Meldung kommt nach: unscharf wie bisher');
Kernel::advance(6 * 60);
check(!$w->notified('Noch scharf'), 'dann keine Mitteilung');

scenario('118. Stehen gebliebene Geofence-Variable: der neuere App-Aufruf zählt (v2.0.5)');
$w = hookWorld();
$pl = fn () => (string) $w->p('Protokoll');
$gv = [];
$rows = json_decode(IPS_GetProperty($w->presId, 'Persons'), true);
foreach ($rows as &$r) {
    if (in_array($r['Name'], ['Max', 'Frau'], true)) {
        $gv[$r['Name']] = $r['GeofenceID'] = Kernel::createVariable(0, '', $r['Name'] . ' zuhause', VARIABLETYPE_BOOLEAN, true);
    }
}
unset($r);
$w->pres->_setProperty('Persons', json_encode($rows));
$w->pres->ApplyChanges();
Kernel::flush();
Kernel::advance(60 * 60);
check($w->p('U' . MAC['Frau']) === true, 'ohne Aufruf zählt die Variable');
hook($w, [], ['key' => geoKey($w, 'Frau'), 'event' => 'exit'], null);
check(str_contains($pl(), 'Frau: Geofence „zuhause“ verlassen') && !str_contains($pl(), 'Wird nicht ausgewertet'), 'Aufruf „verlassen“ zählt, obwohl die Variable auf „zuhause“ steht');
check($w->p('U' . MAC['Frau']) === false, '„im Umfeld“ geht aus');
SetValue($gv['Frau'], true);
Kernel::flush();
check($w->p('U' . MAC['Frau']) === false, 'derselbe alte Wert noch einmal geschrieben zählt nicht als neuer');
Kernel::advance(107);
unifiOnline(['Max']);
Kernel::advance(11 * 60);
check($w->p('P' . MAC['Frau']) === false && str_contains($pl(), 'Frau gegangen') && str_contains($pl(), 'Karenzzeit 10 min)'), 'gegangen nach der Karenzzeit statt nach 20 min');
check(!str_contains($pl(), 'Frau: Handy seit'), 'keine Geofence-Überbrückung');
hook($w, [], ['key' => geoKey($w, 'Frau'), 'event' => 'enter'], null);
check(str_contains($pl(), 'Frau im Umfeld (Geofence betreten), Ankunft erwartet'), 'Aufruf „betreten“ zählt ebenfalls');
Kernel::advance(60);
SetValue($gv['Frau'], false);
Kernel::flush();
check($w->p('U' . MAC['Frau']) === false, 'ändert sich die Variable später, zählt wieder sie');
unifiOnline(['Frau']);
Kernel::advance(11 * 60);
check($w->p('P' . MAC['Max']) === true && str_contains($pl(), 'Max: Handy seit'), 'ohne Aufruf überbrückt die Variable wie bisher');

scenario('119. Eigene Ausgabe „… im Umfeld“ als Geofence-Variable eingetragen (v2.0.6)');
$w = hookWorld(['GeoUser' => 'geo', 'GeoPassword' => 'geheim-geheim']);
$pl = fn () => (string) $w->p('Protokoll');
hook($w, [], ['key' => geoKey($w, 'Max'), 'event' => 'enter'], null);
$own = IPS_GetObjectIDByIdent('U' . MAC['Max'], $w->presId);
$rows = json_decode(IPS_GetProperty($w->presId, 'Persons'), true);
foreach ($rows as &$r) {
    if ($r['Name'] === 'Max') {
        $r['GeofenceID'] = $own;
    }
}
unset($r);
$w->pres->_setProperty('Persons', json_encode($rows));
$w->pres->ApplyChanges();
Kernel::flush();
check(str_contains($pl(), 'Max: Als Geofence-Variable ist die eigene Ausgabe'), 'Hinweis im Protokoll');
check(IPS_VariableExists($own) && $w->p('U' . MAC['Max']) === true, 'Variable bleibt, Stand laut App');
Kernel::advance(3600);
hook($w, [], ['key' => geoKey($w, 'Max'), 'event' => 'exit'], null);
check($w->p('U' . MAC['Max']) === false, '„verlassen“ schaltet „im Umfeld“ aus');
unifiOnline(['Frau']);
Kernel::advance(11 * 60);
check($w->p('P' . MAC['Max']) === false && !str_contains($pl(), 'Max: Handy seit'), 'gegangen nach der Karenzzeit, keine Überbrückung');
hook($w, [], ['key' => geoKey($w, 'Max'), 'event' => 'enter'], null);
$max = array_values(array_filter(json_decode(APRES_GetPersons($w->presId), true), fn ($p) => $p['name'] === 'Max'))[0];
check($w->p('U' . MAC['Max']) === true && $max['geofenceAt'] === Kernel::$now, '„betreten“ zählt, auch als Nachweis bei der Ankunft');

// Ab v2.0.8: Hinweis nur einmal, alte Wiederholungen verschwinden, feste Schrift
$hint = fn () => substr_count($pl(), 'Als Geofence-Variable ist die eigene Ausgabe');
$w->pres->ApplyChanges();
$w->pres->ApplyChanges();
check($hint() === 1, 'Hinweis nur einmal trotz mehrfachem Übernehmen');
$log = json_decode($w->pres->_getAttribute('Log'), true);
$before = count($log);
for ($i = 0; $i < 6; $i++) {
    array_unshift($log, [Kernel::$now, 'Max: Als Geofence-Variable ist die eigene Ausgabe „… im Umfeld“ dieser Instanz eingetragen.', 'info']);
}
$w->pres->_setAttribute('Log', json_encode($log));
$w->pres->_setAttribute('GeoSelfHint', '-');
$w->pres->ApplyChanges();
check($hint() === 1 && count(json_decode($w->pres->_getAttribute('Log'), true)) === $before, 'Update entfernt nur die Wiederholungen');
foreach (['Anwesenheit' => $pl(), 'Alarmzentrale' => (string) $w->a('Protokoll')] as $which => $html) {
    check(substr_count($html, '<td ') > 0 && substr_count($html, '<td ') === substr_count($html, "<td style=\"font-family:'Segoe UI'"), $which . ': jede Zelle mit fester Schrift');
}
foreach ($rows as &$r) {
    $r['GeofenceID'] = 0;
}
unset($r);
$w->pres->_setProperty('Persons', json_encode($rows));
$w->pres->ApplyChanges();
check($hint() === 0, 'Spalte geleert: Hinweis verschwindet');

scenario('120. Formular und Einstellungs-Variable zeigen denselben Wert (v2.0.7)');
$w = unifiWorld('2026-12-10 10:00:00', ['Max']);
$w->pres->_setProperty('AwayDelay', 1);
$w->pres->ApplyChanges();
check($w->p('CfgAwayDelay') === 1, 'Formular 1: Übernehmen setzt die Variable');
$w->pres->RequestAction('CfgAwayDelay', 7);
Kernel::advance(2);
$w->pres->RequestAction('CfgGeofenceBridge', 15);
Kernel::advance(4);
check(IPS_GetProperty($w->presId, 'AwayDelay') === 1, 'erst abwarten, ob noch etwas verstellt wird');
Kernel::advance(2);
check(IPS_GetProperty($w->presId, 'AwayDelay') === 7 && IPS_GetProperty($w->presId, 'GeofenceBridge') === 15, 'in der App geändert: steht kurz danach im Formular');
check($w->p('CfgAwayDelay') === 7 && $w->pres->_timer('FormSync')['interval'] === 0, 'Wert gilt unverändert, danach Ruhe');
$w->pres->_setProperty('AwayDelay', 1);
$w->pres->ApplyChanges();
check($w->p('CfgAwayDelay') === 1, 'wieder 1 im Formular: Variable folgt (blieb bis 2.0.6 auf 7)');
// Bestand vor dem Update: Formular 1, Variable 7, beide schon auseinander
$seed = json_decode($w->pres->_getAttribute('SettingsSeed'), true);
SetValue(IPS_GetObjectIDByIdent('CfgAwayDelay', $w->presId), 7);
$w->pres->_setAttribute('SettingsSeed', json_encode(['AwayDelay' => 1] + $seed));
$w->pres->ApplyChanges();
Kernel::advance(6);
check(IPS_GetProperty($w->presId, 'AwayDelay') === 7 && $w->p('CfgAwayDelay') === 7, 'nach dem Update zeigt das Formular den Wert, der wirklich gilt');
// Alarmzentrale: Uhrzeit, Schalter, Text, und nicht mitten im Countdown
$w->alarm->RequestAction('CfgNightStart', '22:15');
$w->alarm->RequestAction('CfgNightAuto', false);
$w->alarm->RequestAction('Modus', 1);
Kernel::advance(20);
check($w->state() === 'Ausgangsverzögerung' && IPS_GetProperty($w->alarmId, 'NightAuto') === true, 'während der Ausgangsverzögerung noch nicht: ' . $w->state());
Kernel::advance(120);
check($w->state() === 'Abwesend scharf', 'Scharfschalten läuft normal zu Ende');
check(IPS_GetProperty($w->alarmId, 'NightAuto') === false && json_decode(IPS_GetProperty($w->alarmId, 'NightStart'), true) === ['hour' => 22, 'minute' => 15, 'second' => 0], 'danach Schalter und Uhrzeit im Formular');
check($w->state() === 'Abwesend scharf' && (fn () => $this->Cfg('NightStart'))->call($w->alarm) === 22 * 3600 + 15 * 60, 'Zustand und Werte unverändert');
// alle Einstellungen aller Module: nach dem Abgleich ist nichts mehr offen
foreach (Kernel::$modules as $mod) {
    if (method_exists($mod, 'OnFormSync')) {
        check((fn () => $this->SettingsNotInForm())->call($mod) === [], get_class($mod) . ': Formular und Variablen gleich');
    }
}

scenario('121. Falsches „Zone verlassen“ wird zurückgenommen, wenn das Handy im WLAN bleibt (v2.0.9)');
$w = hookWorld();
$pl = fn () => (string) $w->p('Protokoll');
$key = geoKey($w, 'Max');
$um = fn () => $w->p('U' . MAC['Max']);
$da = fn () => $w->p('P' . MAC['Max']);
$proof = fn () => array_values(array_filter(json_decode(APRES_GetPersons($w->presId), true), fn ($p) => $p['name'] === 'Max'))[0]['geofenceAt'];
hook($w, [], ['key' => $key, 'event' => 'enter'], null);
Kernel::advance(3600);
hook($w, [], ['key' => $key, 'event' => 'exit'], null);
Kernel::advance(9 * 60);
check($um() === false && $da() === true, '9 min nach „verlassen“ im WLAN: noch nicht zurückgenommen, zählt als zuhause');
Kernel::advance(80);
check($um() === true && str_contains($pl(), 'zurückgenommen, Handy danach 10 min durchgehend im WLAN'), 'nach 10 min zurückgenommen, mit Eintrag');
check($proof() === 0, 'kein Nachweis fürs Entschärfen bei Ankunft');
Kernel::advance(3600);
check(substr_count($pl(), 'zurückgenommen') === 1, 'nur ein Eintrag');
// WLAN-Lücke danach: überbrückt
unifiOnline(['Frau']);
Kernel::advance(15 * 60);
check($da() === true, 'WLAN-Lücke von 15 min wird überbrückt');
unifiOnline(['Max', 'Frau']);
Kernel::advance(60);
// wirklich gegangen, App meldet nichts: nach der Überbrückung weg, „betreten“ zählt danach als Wechsel
unifiOnline(['Frau']);
Kernel::advance(21 * 60);
check($da() === false && $um() === false, 'ohne neue Meldung nach 20 min gegangen, „im Umfeld“ aus');
hook($w, [], ['key' => $key, 'event' => 'enter'], null);
check($um() === true && $proof() === Kernel::$now && str_contains($pl(), 'Max im Umfeld (Geofence betreten), Ankunft erwartet'), 'nächstes „betreten“ zählt wieder voll');
unifiOnline(['Max', 'Frau']);
Kernel::advance(60);
// echtes Gehen: verlassen, 2 min später WLAN weg
hook($w, [], ['key' => $key, 'event' => 'exit'], null);
Kernel::advance(120);
unifiOnline(['Frau']);
Kernel::advance(11 * 60);
check($da() === false && $um() === false && substr_count($pl(), 'zurückgenommen') === 1, 'echtes Gehen: gegangen nach der Karenzzeit, keine Rücknahme');
unifiOnline(['Max', 'Frau']);
Kernel::advance(60);
// WLAN nicht durchgehend: Zeit zählt ab der Rückkehr
hook($w, [], ['key' => $key, 'event' => 'exit'], null);
Kernel::advance(6 * 60);
unifiOnline(['Frau']);
Kernel::advance(60);
unifiOnline(['Max', 'Frau']);
Kernel::advance(6 * 60);
check($um() === false, 'WLAN zwischendurch weg: 10 min beginnen neu');
Kernel::advance(5 * 60);
check($um() === true, 'dann zurückgenommen');
// Ausfall der WLAN-Quelle zählt nicht als „im WLAN“
hook($w, [], ['key' => $key, 'event' => 'exit'], null);
Kernel::advance(3 * 60);
unifiOnline(['Max', 'Frau'], 3, 500);
Kernel::advance(12 * 60);
check($um() === false, 'während UniFi ausfällt: keine Rücknahme');
unifiOnline(['Max', 'Frau']);
$w->pres->RequestAction('CfgGeofenceBridge', 0);
Kernel::advance(15 * 60);
check($um() === false && $da() === true, 'Überbrückung unbegrenzt: keine Rücknahme');

scenario('122. Alexa: wenige Anfragen an Amazon, 429 wird abgefangen und wiederholt (v2.0.11)');
$echoWorld = function (array $props = []) {
    $w = new World('2027-01-01 10:00:00', ['NightAuto' => false, 'AutoArmAway' => false, 'SuppressIfPresent' => false] + $props + ['AnnounceSendVolume' => 2]);
    $ids = [echoDevice('Echo A', 30), echoDevice('Echo B', 25), echoDevice('Echo C', 20)];
    foreach ($ids as $id) {
        Kernel::$objects[$id]['parentIO'] = 4711;
    }
    $w->alarm->_setProperty('AnnounceDevices', json_encode(array_map(fn ($id) => ['Name' => '', 'InstanceID' => $id], $ids)));
    $w->alarm->ApplyChanges();
    return [$w, $ids];
};
$warnings = [];
set_error_handler(function ($level, $text) use (&$warnings) { if (preg_match('/Too Many|timed out/', $text)) { $warnings[] = $text; } return true; });

[$w, $ids] = $echoWorld();
$w->alarm->RequestAction('Modus', 1);
check(count(Kernel::$echo) === 1 && str_contains(Kernel::$echo[0], implode('+', $ids)), 'drei Echos: eine Anfrage statt drei Ansagen und sechs Lautstärken');
Kernel::advance(61);
check(count(Kernel::$echo) === 2, 'scharf: wieder nur eine Anfrage');

// 429, das Echo Remote selbst löst
[$w, $ids] = $echoWorld();
Kernel::$echoAnswers = ['429ok'];
$w->alarm->RequestAction('Modus', 2);
Kernel::advance(120);
check(count(Kernel::$echo) === 1 && str_contains($w->a('Protokoll'), 'Ansage auf Echo A, Echo B, Echo C') && !str_contains($w->a('Protokoll'), '429'), 'Echo Remote hat es selbst wiederholt: angesagt, keine Meldung, kein zweites Mal');

// 429 endgültig bei „scharf“, wie in ExitDone
[$w, $ids] = $echoWorld();
Kernel::$echoAnswers = ['ok', '429', '429', 'ok'];
$w->alarm->RequestAction('Modus', 1);
Kernel::advance(61);
check($w->state() === 'Abwesend scharf' && str_contains($w->a('Protokoll'), 'verschoben, neuer Versuch in 20 s: Amazon nimmt gerade keine weiteren Anfragen an (429)'), 'ExitDone mit 429: trotzdem scharf, Ansage verschoben');
Kernel::advance(20);
check(count(echoCalls('ist scharf')) === 2 && str_contains($w->a('Protokoll'), 'neuer Versuch in 60 s'), 'zweiter Versuch nach 20 s, dann 60 s Pause');
Kernel::advance(61);
check(count(echoCalls('ist scharf')) === 3 && str_contains($w->a('Protokoll'), 'Ansage auf Echo A, Echo B, Echo C: „Alarmanlage ist scharf'), 'dritter Versuch klappt');
check(!str_contains($w->a('Protokoll'), 'fehlgeschlagen'), 'keine Störung im Protokoll');
Kernel::advance(600);
check(count(echoCalls('ist scharf')) === 3, 'danach keine weitere Wiederholung');

// dauerhaft 429: Aufgeben mit Störung
[$w, $ids] = $echoWorld();
Kernel::$echoAnswers = array_fill(0, 20, '429');
$w->alarm->RequestAction('Modus', 2);
Kernel::advance(600);
check(count(Kernel::$echo) === 3 && str_contains($w->a('Protokoll'), 'Ansage fehlgeschlagen auf Echo A, Echo B, Echo C: Amazon nimmt'), 'dauerhaft 429: nach drei Versuchen Schluss, Störung im Protokoll');

// veraltet: inzwischen unscharf
[$w, $ids] = $echoWorld();
Kernel::$echoAnswers = ['429'];
$w->alarm->RequestAction('Modus', 2);
$w->alarm->RequestAction('CfgAnnounceDisarmed', false);
$w->alarm->RequestAction('Modus', 0);
Kernel::advance(300);
check(count(Kernel::$echo) === 1, 'inzwischen unscharf: verschobenes „ist scharf“ verfällt');

// „in 60 Sekunden“ wird nicht wiederholt
[$w, $ids] = $echoWorld();
Kernel::$echoAnswers = ['429'];
$w->alarm->RequestAction('Modus', 1);
Kernel::advance(50);
check(count(Kernel::$echo) === 1, 'Text mit Sekundenangabe wird nicht später wiederholt');

// Alarm wird schneller und öfter wiederholt
[$w, $ids] = $echoWorld();
$w->alarm->RequestAction('Modus', 2);
Kernel::advance(60);
Kernel::$echoAnswers = ['429', '429', '429', 'ok'];
$w->open('Küche');
Kernel::advance(75);
check(count(echoCalls('Einbruch erkannt')) === 4 && count(echoCalls('volume=80')) === 4, 'Alarm: nach 10, 20 und 40 s wiederholt, mit Alarm-Lautstärke');

// anderer Fehler: keine Wiederholung (die Ansage könnte schon gesprochen sein)
[$w, $ids] = $echoWorld();
Kernel::$echoAnswers = ['fehler'];
$w->alarm->RequestAction('Modus', 2);
Kernel::advance(300);
check(count(Kernel::$echo) === 1 && str_contains($w->a('Protokoll'), 'timed out'), 'Zeitüberschreitung: Störung mit Grund, keine doppelte Ansage');

// Zwei eigene Ansagen kurz nacheinander: Lautstärke darf nicht auf dem erhöhten Wert hängen bleiben
[$w, $ids] = $echoWorld();
$w->alarm->RequestAction('Modus', 2);
Kernel::advance(2);
$w->alarm->RequestAction('Modus', 0);
check(count(echoCalls('volume=-')) === 1 && count(echoCalls(', 40)')) === 3, 'Echo spricht noch: Lautstärke regelt das Modul, nicht Echo Remote');
Kernel::$echoAnswers = ['429'];
Kernel::advance(21);
check(echoVolume($ids[1]) === 25, 'Lautstärke nach 20 s zurück');
$before = count(Kernel::$echo);
Kernel::advance(31);
check(count(Kernel::$echo) === $before + 1 && count(echoCalls('SetVolume(' . $ids[0] . ', 30)')) === 2, 'Zurückstellen mit 429 abgelehnt: nach 30 s erneut, nur dieser Echo');
Kernel::advance(300);
check(count(Kernel::$echo) === $before + 1, 'danach Ruhe');

// Gong
[$w, $ids] = $echoWorld(['AnnounceType' => 1]);
$w->alarm->RequestAction('Modus', 2);
check(count(echoCalls('AnnouncementEx(')) === 1 && count(echoCalls('SetVolume')) === 3, 'Gong: eine Ankündigung für alle, Lautstärke einzeln');

// Zwei Amazon-Konten
[$w, $ids] = $echoWorld();
Kernel::$objects[$ids[2]]['parentIO'] = 4712;
$w->alarm->RequestAction('Modus', 2);
check(count(Kernel::$echo) === 2, 'zwei Echo-IO: je eine Anfrage');
restore_error_handler();
check($warnings === [], 'keine PHP-Warnung gelangt ins Meldungsfenster');

scenario('123. Ansagen ohne Lautstärke-Befehle (Standard ab v2.0.12)');
foreach ([0 => 'TextToSpeechEx', 1 => 'AnnouncementEx'] as $type => $function) {
    [$w, $ids] = $echoWorld(['AnnounceSendVolume' => 0, 'AnnounceType' => $type]);
    $w->alarm->RequestAction('Modus', 2);
    Kernel::advance(3);
    $w->open('Küche');
    Kernel::advance(3);
    $w->alarm->RequestAction('Modus', 0);
    Kernel::advance(120);
    check(count(Kernel::$echo) === 3 && count(echoCalls($function)) === 3, $function . ': scharf, Alarm, unscharf = drei Anfragen, auch wenn sie sich überschneiden');
    check(count(echoCalls('SetVolume')) === 0 && count(echoCalls('volume=4')) + count(echoCalls('volume=8')) === 0, 'kein Lautstärke-Befehl, auch nicht bei Alarm');
}
$w = new World('2027-01-01 10:00:00');
check((fn () => $this->ReadPropertyInteger('AnnounceSendVolume'))->call($w->alarm) === 0, 'Standard ist nie');
$hidden = function (string $ident) use (&$w) { return IPS_GetObject($w->alarm->GetVariableID($ident))['ObjectIsHidden']; };
check($hidden('CfgAnnounceVolume') && $hidden('CfgAnnounceAlarmVolume') && $hidden('CfgAnnounceRestore') && !$hidden('CfgAnnounceEnabled'), 'wirkungslose Regler ausgeblendet');
$w->alarm->_setProperty('AnnounceSendVolume', 2);
$w->alarm->ApplyChanges();
check(!$hidden('CfgAnnounceVolume') && !$hidden('CfgAnnounceAlarmVolume'), 'Haken an: Regler wieder da');

[$w, $ids] = $echoWorld(['AnnounceSendVolume' => 1]);
$w->alarm->RequestAction('Modus', 2);
Kernel::advance(2);
$w->open('Küche');
Kernel::advance(60);
$w->alarm->RequestAction('Modus', 0);
Kernel::advance(60);
check(count(Kernel::$echo) === 3 && count(echoCalls('volume=80')) === 1 && count(echoCalls('volume=-')) === 2, 'Nur bei Alarm: Alarm laut in einer Anfrage, auch kurz nach „ist scharf“, sonst nur Text');
check(!$hidden('CfgAnnounceAlarmVolume') && $hidden('CfgAnnounceVolume'), 'Nur bei Alarm: nur der Alarm-Regler sichtbar');

scenario('124. Keine doppelten Ansagen (v2.0.13)');
foreach (['429zeit' => 'Zeitüberschreitung nach 429', 'still' => 'Fehler ohne Grund', 'fehler' => 'Zeitüberschreitung', '429ok' => '429, zweiter Versuch von Echo Remote klappt'] as $answer => $what) {
    [$w, $ids] = $echoWorld(['AnnounceSendVolume' => 0]);
    Kernel::$echoAnswers = [$answer];
    $w->alarm->RequestAction('Modus', 2);
    Kernel::advance(300);
    check(count(Kernel::$echo) === 1, $what . ': keine Wiederholung');
}
// kompletter Ablauf: jede Ansage genau einmal
[$w, $ids] = $echoWorld(['AnnounceSendVolume' => 0]);
$w->alarm->RequestAction('Modus', 1);
$w->alarm->RequestAction('Modus', 1);
Kernel::advance(61);
$w->alarm->RequestAction('Modus', 1);
$w->alarm->RequestAction('T_ExitDone', 0);
$w->open('Haustür');
$w->close('Haustür');
$w->open('Haustür');
Kernel::advance(31);
$w->open('Küche');
$w->close('Küche');
$w->open('Küche');
$w->press();
$w->press();
Kernel::advance(300);
$once = ['in 60 Sekunden scharf', 'ist scharf', 'Bitte Alarmanlage entschärfen', 'Einbruch erkannt', 'ist ausgeschaltet'];
check(count(Kernel::$echo) === 5 && array_map(fn ($t) => count(echoCalls($t)), $once) === [1, 1, 1, 1, 1], 'Scharf, Haustür, Alarm, unscharf mit doppeltem Drücken und mehreren Meldern: jede Ansage genau einmal');
// zwei Amazon-Konten, nur eines abgelehnt
[$w, $ids] = $echoWorld(['AnnounceSendVolume' => 0]);
Kernel::$objects[$ids[2]]['parentIO'] = 4712;
Kernel::$echoAnswers = ['ok', '429'];
$w->alarm->RequestAction('Modus', 2);
Kernel::advance(300);
check(count(Kernel::$echo) === 3 && count(echoCalls(', ' . $ids[0] . '+' . $ids[1])) === 1 && count(echoCalls('scharf, Modus Nacht., ' . $ids[2])) === 2, 'wiederholt wird nur der abgelehnte Echo');
// derselbe Echo zweimal in der Liste
$w->alarm->_setProperty('AnnounceDevices', json_encode([['Name' => 'A', 'InstanceID' => $ids[0]], ['Name' => 'B', 'InstanceID' => $ids[0]]]));
$w->alarm->ApplyChanges();
Kernel::$echo = [];
$w->alarm->RequestAction('Modus', 0);
check(count(Kernel::$echo) === 1 && str_contains(Kernel::$echo[0], ', ' . $ids[0] . ', volume'), 'derselbe Echo doppelt eingetragen: spricht einmal');
// zwei Alarmzentralen mit derselben Gruppe, beide erst abgelehnt
$w = new World('2027-01-01 10:00:00', ['NightAuto' => false, 'AutoArmAway' => false, 'SuppressIfPresent' => false, 'MessageLabel' => 'Erdgeschoss']);
$k = new Keller($w, ['NightAuto' => false, 'AutoArmAway' => false, 'SuppressIfPresent' => false]);
$group = echoDevice('Ansagen Gruppe', 30);
foreach ([$w->alarm, $k->alarm] as $a) {
    $a->_setProperty('AnnounceDevices', json_encode([['Name' => 'Gruppe', 'InstanceID' => $group]]));
    $a->ApplyChanges();
}
Kernel::$echoAnswers = ['429', '429'];
$w->alarm->RequestAction('Modus', 2);
$k->alarm->RequestAction('Modus', 2);
Kernel::advance(300);
check(count(Kernel::$echo) === 4 && count(echoCalls('Erdgeschoss: Alarmanlage ist scharf')) === 2 && count(echoCalls('Keller: Alarmanlage ist scharf')) === 2, 'zwei Alarmzentralen, eine Gruppe, beide abgelehnt: je Wohnung genau eine Wiederholung, mit Namen');

echo "\n$passed bestanden, $failures fehlgeschlagen\n";
exit($failures > 0 ? 1 : 0);
