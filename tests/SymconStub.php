<?php

/**
 * Kleine Nachbildung der IP-Symcon-Laufzeit für Tests der Module ohne Symcon.
 * Die Module werden in den Namensraum "Sim" geladen, damit time(), date() und
 * strtotime() eine steuerbare Uhr verwenden.
 */

namespace Sim;

class_alias('\Throwable', 'Sim\Throwable');

class Exception extends \Exception
{
}

const VARIABLETYPE_BOOLEAN = 0;
const VARIABLETYPE_INTEGER = 1;
const VARIABLETYPE_FLOAT = 2;
const VARIABLETYPE_STRING = 3;
const OBJECTTYPE_INSTANCE = 1;
const OBJECTTYPE_VARIABLE = 2;
const OBJECTTYPE_EVENT = 4;
const VM_UPDATE = 10603;
const IPS_KERNELSTARTED = 10001;
const KR_READY = 10103;
const KL_WARNING = 10206;
const KL_NOTIFY = 10203;
const KL_MESSAGE = 10201;
const VARIABLE_PRESENTATION_SLIDER = '{6B9CAEEC-5958-C223-30F7-BD36569FC57A}';
const VARIABLE_PRESENTATION_DATE_TIME = '{497C4845-27FA-6E4F-AE37-5D951D3BDBF9}';

final class Kernel
{
    public static int $now = 0;
    public static int $nextId = 10000;
    public static array $objects = [];
    public static array $modules = [];
    public static array $profiles = [];
    public static array $queue = [];
    public static array $notifications = [];
    public static array $pushTargets = [];
    public static array $actions = [];
    public static array $fritzActive = [];
    public static array $log = [];
    public static array $echo = [];
    /** Nächste Antworten von Amazon je Echo-Aufruf: 'ok', '429' (endgültig), '429ok' (Echo Remote schafft es selbst), 'fehler', 'still'. */
    public static array $echoAnswers = [];
    public static array $scripts = [];
    /** HTTP-Nachbildung: Aufrufe werden protokolliert; Antwort je URL-Anfang aus $httpReplies ([Code, Inhalt]). */
    public static array $http = [];
    public static array $httpReplies = [];
    public static array $media = [];
    public static int $moves = 0;
    public static array $semaphores = [];
    public static int $runlevel = KR_READY;

    public static function reset(int $now): void
    {
        self::$now = $now;
        self::$nextId = 10000;
        self::$objects = [];
        self::$modules = [];
        self::$profiles = [];
        self::$queue = [];
        self::$notifications = [];
        self::$actions = [];
        self::$fritzActive = [];
        self::$log = [];
        self::$echo = [];
        self::$echoAnswers = [];
        self::$scripts = [];
        self::$http = [];
        self::$httpReplies = [];
        self::$media = [];
        self::$moves = 0;
        self::$semaphores = [];
        self::$runlevel = KR_READY;
        @unlink(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'alarmanlage_echo.json');
    }

    public static function newId(): int
    {
        return self::$nextId++;
    }

    public static function createInstance(int $parent, string $name, string $moduleID = '{TEST}', array $props = []): int
    {
        $id = self::newId();
        self::$objects[$id] = ['type' => OBJECTTYPE_INSTANCE, 'parent' => $parent, 'ident' => '', 'name' => $name, 'moduleID' => $moduleID, 'props' => $props, 'status' => 102];
        return $id;
    }

    public static function createVariable(int $parent, string $ident, string $name, int $type, $value, string $profile = '', bool $action = false): int
    {
        $id = self::newId();
        self::$objects[$id] = ['type' => OBJECTTYPE_VARIABLE, 'parent' => $parent, 'ident' => $ident, 'name' => $name, 'vtype' => $type, 'value' => $value, 'profile' => $profile, 'custom' => '', 'updated' => self::$now, 'action' => $action];
        return $id;
    }

    public static function setValue(int $id, $value): void
    {
        $o = &self::$objects[$id];
        $old = $o['value'];
        $o['value'] = $value;
        $o['updated'] = self::$now;
        if ($old !== $value) {
            $o['vchanged'] = self::$now;
        }
        self::$queue[] = [$id, VM_UPDATE, [$value, $old !== $value, $old]];
    }

    /** Nachrichten zustellen, bis keine mehr anstehen (wie der Symcon-Kernel, nur der Reihe nach). */
    public static function flush(): void
    {
        $guard = 0;
        while (count(self::$queue) > 0 && $guard++ < 10000) {
            [$sender, $message, $data] = array_shift(self::$queue);
            foreach (self::$modules as $module) {
                if ($module->_listens($sender, $message)) {
                    $module->MessageSink(self::$now, $sender, $message, $data);
                }
            }
        }
    }

    /** Uhr vorstellen, fällige Timer in Sekundenschritten ausführen. */
    public static function advance(int $seconds): void
    {
        for ($i = 0; $i < $seconds; $i++) {
            self::$now++;
            foreach (self::$modules as $module) {
                $module->_runDueTimers();
            }
            self::flush();
        }
    }
}

class IPSModule
{
    protected int $InstanceID;
    private array $properties = [];
    private array $pending = [];
    private array $attributes = [];
    private array $timers = [];
    private array $messages = [];
    public int $status = 0;

    public function __construct(int $InstanceID)
    {
        $this->InstanceID = $InstanceID;
        Kernel::$modules[$InstanceID] = $this;
    }

    public function Create()
    {
    }

    public function ApplyChanges()
    {
        $this->properties = array_merge($this->properties, $this->pending);
        $this->pending = [];
    }

    public function _getProperty(string $name) { return $this->properties[$name]; }
    public function _setAttribute(string $name, $value): void { $this->attributes[$name] = $value; }
    public function _getAttribute(string $name) { return $this->attributes[$name]; }
    protected function RequireParent($moduleID) {}
    public function _id(): int { return $this->InstanceID; }
    public function _status() { return $this->status; }
    public function _value(string $ident) { return method_exists($this, 'GetVar') ? $this->GetVar($ident) : $this->GetValue($ident); }
    public function _vid(string $ident): int { return method_exists($this, 'VarID') ? $this->VarID($ident) : $this->GetIDForIdent($ident); }

    public function _setProperty(string $name, $value): void
    {
        $this->pending[$name] = $value;
    }

    public function _listens(int $sender, int $message): bool
    {
        return in_array($message, $this->messages[$sender] ?? [], true);
    }

    public function _timer(string $name): array
    {
        return $this->timers[$name];
    }

    public function _runDueTimers(): void
    {
        foreach (array_keys($this->timers) as $name) {
            $t = $this->timers[$name];
            if ($t['interval'] > 0 && Kernel::$now >= $t['next']) {
                $this->timers[$name]['next'] = Kernel::$now + intdiv($t['interval'], 1000);
                if (preg_match("/'([A-Za-z_]+)', 0\\);$/", $t['script'], $m)) {
                    $this->RequestAction($m[1], 0);
                    Kernel::flush();
                }
            }
        }
    }

    // Wie Symcon: Beim erneuten Create (Neustart) bleiben gespeicherte Eigenschaften und Attribute erhalten.
    protected function RegisterPropertyInteger($name, $default) { $this->properties[$name] ??= $default; }
    protected function RegisterPropertyString($name, $default) { $this->properties[$name] ??= $default; }
    protected function RegisterPropertyBoolean($name, $default) { $this->properties[$name] ??= $default; }
    protected function RegisterPropertyFloat($name, $default) { $this->properties[$name] ??= $default; }
    protected function ReadPropertyInteger($name) { return (int) $this->properties[$name]; }
    protected function ReadPropertyString($name) { return (string) $this->properties[$name]; }
    protected function ReadPropertyBoolean($name) { return (bool) $this->properties[$name]; }

    protected function RegisterAttributeInteger($name, $default) { $this->attributes[$name] ??= $default; }
    protected function RegisterAttributeString($name, $default) { $this->attributes[$name] ??= $default; }
    protected function RegisterAttributeBoolean($name, $default) { $this->attributes[$name] ??= $default; }
    protected function ReadAttributeInteger($name) { return (int) $this->attributes[$name]; }
    protected function ReadAttributeString($name) { return (string) $this->attributes[$name]; }
    protected function ReadAttributeBoolean($name) { return (bool) $this->attributes[$name]; }
    protected function WriteAttributeInteger($name, $value) { $this->attributes[$name] = (int) $value; }
    protected function WriteAttributeString($name, $value) { $this->attributes[$name] = (string) $value; }
    protected function WriteAttributeBoolean($name, $value) { $this->attributes[$name] = (bool) $value; }

    /** Wie Symcon ab 8.0: $profile ist ein Profilname oder ein Darstellungs-Array; bei vorhandener Variable wird die Darstellung aktualisiert. */
    private function registerVariable(string $ident, string $name, int $type, $default, $profile): int
    {
        // Wie Symcon: Parameter, die eine Darstellung nicht kennt, sind ein Fehler.
        $known = [
            VARIABLE_PRESENTATION_SLIDER    => ['MIN', 'MAX', 'STEP_SIZE', 'GRADIENT_TYPE', 'CUSTOM_GRADIENT', 'USAGE_TYPE', 'PREFIX', 'SUFFIX', 'PERCENTAGE', 'THOUSANDS_SEPARATOR', 'DIGITS', 'DECIMAL_SEPARATOR', 'ICON', 'INTERVALS_ACTIVE', 'INTERVALS'],
            VARIABLE_PRESENTATION_DATE_TIME => ['DATE', 'MONTH_TEXT', 'DAY_OF_THE_WEEK', 'TIME']
        ];
        if (is_array($profile)) {
            $unknown = array_diff(array_keys($profile), ['PRESENTATION'], $known[$profile['PRESENTATION']]);
            if ($unknown !== []) {
                throw new Exception('Der Parameter ' . implode(', ', $unknown) . ' ist für diese Darstellung nicht definiert (' . $ident . ')');
            }
        }
        $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
        if ($id === false) {
            $id = Kernel::createVariable($this->InstanceID, $ident, $name, $type, $default, is_string($profile) ? $profile : '');
        }
        Kernel::$objects[$id]['profile'] = is_string($profile) ? $profile : '';
        Kernel::$objects[$id]['presentation'] = is_array($profile) ? $profile : null;
        return $id;
    }

    protected function RegisterVariableBoolean($ident, $name, $profile = '', $pos = 0) { return $this->registerVariable($ident, $name, VARIABLETYPE_BOOLEAN, false, $profile); }
    protected function RegisterVariableInteger($ident, $name, $profile = '', $pos = 0) { return $this->registerVariable($ident, $name, VARIABLETYPE_INTEGER, 0, $profile); }
    protected function RegisterVariableFloat($ident, $name, $profile = '', $pos = 0) { return $this->registerVariable($ident, $name, VARIABLETYPE_FLOAT, 0.0, $profile); }
    protected function RegisterVariableString($ident, $name, $profile = '', $pos = 0) { return $this->registerVariable($ident, $name, VARIABLETYPE_STRING, '', $profile); }

    protected function MaintainVariable($ident, $name, $type, $profile, $pos, $keep)
    {
        if ($keep) {
            $defaults = [false, 0, 0.0, ''];
            $this->registerVariable($ident, $name, $type, $defaults[$type], $profile);
        } else {
            $this->UnregisterVariable($ident);
        }
    }

    protected function UnregisterVariable($ident)
    {
        $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
        if ($id !== false) {
            unset(Kernel::$objects[$id]);
        }
    }

    protected function EnableAction($ident) { Kernel::$objects[$this->GetIDForIdent($ident)]['action'] = true; }

    protected function GetIDForIdent($ident)
    {
        $id = IPS_GetObjectIDByIdent($ident, $this->InstanceID);
        return $id;
    }

    protected function SetValue($ident, $value)
    {
        Kernel::setValue($this->GetIDForIdent($ident), $value);
        return true;
    }

    protected function GetValue($ident)
    {
        return Kernel::$objects[$this->GetIDForIdent($ident)]['value'];
    }

    protected function RegisterTimer($name, $interval, $script)
    {
        $this->timers[$name] = ['interval' => $interval, 'next' => 0, 'script' => $script];
    }

    protected function SetTimerInterval($name, $interval)
    {
        $this->timers[$name]['interval'] = $interval;
        $this->timers[$name]['next'] = Kernel::$now + intdiv($interval, 1000);
    }

    protected function GetTimerInterval($name)
    {
        return $this->timers[$name]['interval'];
    }

    protected function RegisterMessage($sender, $message)
    {
        $this->messages[$sender][] = $message;
        $this->messages[$sender] = array_values(array_unique($this->messages[$sender]));
    }

    protected function UnregisterMessage($sender, $message)
    {
        $this->messages[$sender] = array_values(array_diff($this->messages[$sender] ?? [], [$message]));
    }

    protected function GetMessageList()
    {
        return $this->messages;
    }

    protected function ReloadForm() {}
    protected function Translate($text) { return $text; }
    protected function SetStatus($status) { $this->status = $status; }
    private array $buffers = [];
    protected function GetBuffer($n) { return $this->buffers[$n] ?? ''; }
    protected function SetBuffer($n, $d) { $this->buffers[$n] = (string) $d; return true; }
    protected function SendDebug($m, $d, $f) { Kernel::$log[] = '[' . $m . '] ' . $d; }
    protected function LogMessage($m, $t) { Kernel::$log[] = 'LOG ' . $m; }
}

// ------------------------------------------------------------------ Uhr

function time(): int { return Kernel::$now; }
function date(string $format, ?int $ts = null): string { return \date($format, $ts ?? Kernel::$now); }
function strtotime(string $s, ?int $base = null) { return \strtotime($s, $base ?? Kernel::$now); }

// ------------------------------------------------------------------ Symcon-Funktionen

function IPS_GetKernelRunlevel() { return Kernel::$runlevel; }
function IPS_InstanceExists($id) { return isset(Kernel::$objects[$id]) && Kernel::$objects[$id]['type'] === OBJECTTYPE_INSTANCE; }
function IPS_VariableExists($id) { return isset(Kernel::$objects[$id]) && Kernel::$objects[$id]['type'] === OBJECTTYPE_VARIABLE; }
function IPS_GetInstance($id) { $o = Kernel::$objects[$id]; return ['InstanceStatus' => $o['status'], 'ConnectionID' => $o['parentIO'] ?? 0, 'ModuleInfo' => ['ModuleID' => $o['moduleID']]]; }
function IPS_GetInstanceList() { return array_keys(array_filter(Kernel::$objects, fn ($o) => $o['type'] === OBJECTTYPE_INSTANCE)); }
function IPS_SetProperty($id, $name, $value) { if (isset(Kernel::$modules[$id])) { Kernel::$modules[$id]->_setProperty($name, $value); return true; } Kernel::$objects[$id]['props'][$name] = $value; Kernel::$objects[$id]['changed'] = true; return true; }
function IPS_HasChanges($id) { return !empty(Kernel::$objects[$id]['changed']); }
function IPS_ApplyChanges($id) { if (isset(Kernel::$modules[$id])) { Kernel::$modules[$id]->ApplyChanges(); return true; } Kernel::$objects[$id]['changed'] = false; Kernel::$objects[$id]['applied'] = (Kernel::$objects[$id]['applied'] ?? 0) + 1; return true; }
function IPS_GetVariable($id) { $o = Kernel::$objects[$id]; return ['VariableType' => $o['vtype'], 'VariableProfile' => $o['profile'], 'VariableCustomProfile' => $o['custom'], 'VariableUpdated' => $o['updated'], 'VariableChanged' => $o['vchanged'] ?? $o['updated'], 'VariableCustomAction' => $o['customAction'] ?? 0]; }
function IPS_GetObject($id) { $o = Kernel::$objects[$id]; return ['ObjectType' => $o['type'], 'ObjectIdent' => $o['ident'], 'ObjectName' => $o['name'], 'ObjectIsHidden' => $o['hidden'] ?? false, 'ObjectPosition' => $o['position'] ?? 0]; }

// Objektbaum (Ordner ab v1.7)
function IPS_SetParent($id, $parent)
{
    $ident = Kernel::$objects[$id]['ident'];
    foreach (Kernel::$objects as $other => $o) {
        if ($other !== $id && $ident !== '' && $o['parent'] === $parent && $o['ident'] === $ident) {
            throw new \Exception('Ident ' . $ident . ' gibt es unter ' . $parent . ' schon');
        }
    }
    Kernel::$objects[$id]['parent'] = $parent;
    Kernel::$moves++;
    return true;
}
function IPS_CreateInstance($guid) { return Kernel::createInstance(0, 'Unnamed Object', $guid); }
function IPS_CreateCategory() { $id = Kernel::newId(); Kernel::$objects[$id] = ['type' => 0, 'parent' => 0, 'ident' => '', 'name' => 'Unnamed Object']; return $id; }
function IPS_CreateScript($type) { $id = Kernel::newId(); Kernel::$objects[$id] = ['type' => 3, 'parent' => 0, 'ident' => '', 'name' => 'Unnamed Object', 'content' => '']; return $id; }
function IPS_SetIdent($id, $ident) { Kernel::$objects[$id]['ident'] = $ident; return true; }
function IPS_SetName($id, $name) { Kernel::$objects[$id]['name'] = $name; return true; }
function IPS_SetPosition($id, $pos) { Kernel::$objects[$id]['position'] = $pos; return true; }
function IPS_SetHidden($id, $hidden) { Kernel::$objects[$id]['hidden'] = $hidden; return true; }
function IPS_SetScriptContent($id, $content) { Kernel::$objects[$id]['content'] = $content; return true; }
function IPS_SetVariableCustomAction($id, $script) { Kernel::$objects[$id]['customAction'] = $script; return true; }
function IPS_DeleteVariable($id) { unset(Kernel::$objects[$id]); return true; }
function IPS_DeleteInstance($id) { unset(Kernel::$objects[$id]); return true; }
function IPS_DeleteCategory($id) { unset(Kernel::$objects[$id]); return true; }
function IPS_DeleteScript($id, $file) { unset(Kernel::$objects[$id]); return true; }
/** Bedienung in der App: eigene Aktion (Skript) oder RequestAction der Instanz darüber. */
function visuAction(int $vid, $value): void
{
    $o = Kernel::$objects[$vid];
    $script = $o['customAction'] ?? 0;
    if ($script > 0) {
        // Inhalt des Aktionsskripts ausführen
        $_IPS = ['SELF' => $script, 'VARIABLE' => $vid, 'VALUE' => $value];
        eval('namespace Sim; ' . preg_replace('/^<\?php\s*/', '', Kernel::$objects[$script]['content']));
    } else {
        if (empty($o['action'])) {
            throw new \Exception('Variable ' . $vid . ' hat keine Aktion');
        }
        Kernel::$modules[$o['parent']]->RequestAction($o['ident'], $value);
    }
    Kernel::flush();
}
function IPS_RequestAction($id, $ident, $value) { Kernel::$modules[$id]->RequestAction($ident, $value); return true; }
function IPS_MediaExists($id) { return isset(Kernel::$media[$id]); }
function IPS_GetMediaContent($id) { return base64_encode(Kernel::$media[$id]); }

// cURL-Nachbildung (die Module rufen curl_* unqualifiziert auf und landen im Namensraum Sim)
// Webhook-Ausgaben (in der Kommandozeile ohne Wirkung)
function http_response_code($code = 0) { return 200; }
function header($line, $replace = true, $code = 0) {}

function curl_init($url) { return (object) ['url' => $url, 'options' => []]; }
function curl_setopt_array($ch, $options) { $ch->options = $options; return true; }
function curl_exec($ch)
{
    Kernel::$http[] = ['url' => $ch->url, 'options' => $ch->options, 'time' => Kernel::$now];
    foreach (Kernel::$httpReplies as $prefix => $reply) {
        if (strpos($ch->url, $prefix) === 0) {
            $ch->code = $reply[0];
            $ch->errno = $reply[3] ?? 0;
            if (isset($reply[2]) && isset($ch->options[CURLOPT_HEADERFUNCTION])) {
                foreach ($reply[2] as $line) {
                    ($ch->options[CURLOPT_HEADERFUNCTION])($ch, $line . "\r\n");
                }
            }
            return $reply[1];
        }
    }
    $ch->code = 200;
    return '{"ok":true}';
}
function curl_getinfo($ch, $opt) { return $opt === CURLINFO_CERTINFO ? [] : ($ch->code ?? 0); }
function curl_errno($ch) { return $ch->errno ?? 0; }
function curl_close($ch) {}

function IPS_GetVariablePresentation($id) { return Kernel::$objects[$id]['presentation'] ?? []; }
function IPS_GetName($id) { return Kernel::$objects[$id]['name']; }
function IPS_GetParent($id) { return Kernel::$objects[$id]['parent']; }
function IPS_ObjectExists($id) { return isset(Kernel::$objects[$id]); }
function IPS_EventExists($id) { return isset(Kernel::$objects[$id]) && Kernel::$objects[$id]['type'] === OBJECTTYPE_EVENT; }
function IPS_GetEvent($id) { return Kernel::$objects[$id]['event']; }
function IPS_GetChildrenIDs($id) { return array_keys(array_filter(Kernel::$objects, fn ($o) => $o['parent'] === $id)); }
function IPS_GetObjectIDByIdent($ident, $parent)
{
    foreach (Kernel::$objects as $id => $o) {
        if ($o['parent'] === $parent && $o['ident'] === $ident) {
            return $id;
        }
    }
    trigger_error('Ident ' . $ident . ' nicht gefunden', E_USER_WARNING);
    return false;
}
function IPS_GetProperty($id, $name)
{
    if (isset(Kernel::$modules[$id])) {
        return Kernel::$modules[$id]->_getProperty($name);
    }
    if (!array_key_exists($name, Kernel::$objects[$id]['props'] ?? [])) {
        throw new \Exception('Property not found');
    }
    return Kernel::$objects[$id]['props'][$name];
}
function IPS_GetInstanceListByModuleID($moduleID) { return array_keys(array_filter(Kernel::$objects, fn ($o) => ($o['moduleID'] ?? '') === $moduleID)); }
function IPS_VariableProfileExists($name) { return isset(Kernel::$profiles[$name]); }
function IPS_CreateVariableProfile($name, $type) { Kernel::$profiles[$name] = ['MaxValue' => 0, 'type' => $type]; }
function IPS_SetVariableProfileAssociation($name, $value, $text, $icon, $color) { Kernel::$profiles[$name]['Associations'][] = ['Value' => $value, 'Name' => $text]; }
function IPS_SetVariableProfileIcon($name, $icon) {}
function IPS_DeleteVariableProfile($name) { unset(Kernel::$profiles[$name]); return true; }
function IPS_SetVariableProfileText($name, $prefix, $suffix) {}
function IPS_SetVariableProfileValues($name, $min, $max, $step) { Kernel::$profiles[$name]['MaxValue'] = $max; }
function IPS_GetVariableProfile($name) { return Kernel::$profiles[$name]; }
function GetValue($id) { return Kernel::$objects[$id]['value']; }
function SetValue($id, $value) { Kernel::setValue($id, $value); return true; }
function RequestAction($id, $value) { Kernel::$actions[] = [$id, $value]; Kernel::setValue($id, $value); }

function IPS_ScriptExists($id) { return isset(Kernel::$objects[$id]) && (Kernel::$objects[$id]['type'] ?? 0) === 3; }
function IPS_GetConfiguration($id) { return json_encode(Kernel::$objects[$id]['props'] ?? []); }
function IPS_GetScriptContent($id) { return Kernel::$objects[$id]['content'] ?? ''; }
function IPS_RunScriptEx($id, $values) { Kernel::$scripts[] = [$id, $values]; return true; }
// Sperren (ab v1.9.5). In der Nachbildung läuft alles nacheinander: Ein zweites Betreten wäre ein Fehler im Modul.
function IPS_SemaphoreEnter($name, $ms)
{
    if (isset(Kernel::$semaphores[$name])) {
        Kernel::$log[] = 'SEMAPHORE doppelt betreten: ' . $name;
        return false;
    }
    Kernel::$semaphores[$name] = true;
    return true;
}
function IPS_SemaphoreLeave($name) { unset(Kernel::$semaphores[$name]); return true; }
function IPS_Sleep($ms) { Kernel::advance(intdiv($ms, 1000)); }

require_once __DIR__ . '/SymconGlobal.php';

/** Lädt eine module.php in den Namensraum Sim. */
function loadModule(string $file): void
{
    $code = file_get_contents($file);
    $code = preg_replace('/^<\?php\s*/', '', $code);
    $code = preg_replace('/declare\(strict_types=1\);/', '', $code, 1);
    static $loaded = [];
    $code = preg_replace_callback("/require_once __DIR__ \\. '([^']+)';/", function ($m) use ($file, &$loaded) {
        $path = realpath(dirname($file) . $m[1]);
        if (!isset($loaded[$path])) {
            $loaded[$path] = true;
            loadModule($path);
        }
        return '';
    }, $code);
    // __DIR__ zeigt im eval-Code sonst auf tests/
    $code = str_replace('__DIR__', var_export(dirname(realpath($file)), true), $code);
    eval('namespace Sim; ' . $code);
}
