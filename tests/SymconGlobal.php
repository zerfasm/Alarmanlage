<?php

/**
 * Modulfunktionen liegen in Symcon im globalen Namensraum (function_exists prüft dort).
 */

// Archiv: merkt sich, welche Variablen mitgeschrieben werden
final class ArchiveSim
{
    public static array $pending = [];
    public static array $sets = [];
    public static function on(int $vid): bool { return self::$pending[$vid] ?? false; }
}
function AC_GetLoggingStatus($id, $vid) { return ArchiveSim::on($vid); }
function AC_SetLoggingStatus($id, $vid, $on) { ArchiveSim::$pending[$vid] = $on; ArchiveSim::$sets[] = [$vid, $on]; return true; }

function APRES_GetPersons($id) { return \Sim\Kernel::$modules[$id]->GetPersons(); }
function APRES_Refresh($id) { return \Sim\Kernel::$modules[$id]->Refresh(); }
function APRES_MarkForgotten($id) { return \Sim\Kernel::$modules[$id]->MarkForgotten(); }
function APRES_ClearLog($id) { return \Sim\Kernel::$modules[$id]->ClearLog(); }
function ASIM_Start($id, $v) { return \Sim\Kernel::$modules[$id]->Start($v); }
function ASIM_Stop($id) { return \Sim\Kernel::$modules[$id]->Stop(); }
function ASIM_AllLightsOn($id) { return \Sim\Kernel::$modules[$id]->AllLightsOn(); }
function ASIM_RestoreLights($id) { return \Sim\Kernel::$modules[$id]->RestoreLights(); }
function VISU_PostNotificationEx($id, $title, $text, $icon, $sound, $target) { \Sim\Kernel::$notifications[] = $title . ': ' . $text;  \Sim\Kernel::$pushTargets[] = $target; return 1; }
function WFC_PushNotification($id, $title, $text, $sound, $target) { \Sim\Kernel::$notifications[] = $title . ': ' . $text; return true; }
function FB_GetSpecificHostEntry($id, $mac)
{
    $key = strtoupper(str_replace(':', '', $mac));
    return ['NewActive' => (\Sim\Kernel::$fritzActive[$key] ?? false) ? 1 : 0];
}


// Echo Remote 2: jeder Aufruf wird protokolliert, SetVolume schreibt die Variable EchoVolume.
function echo_stub(string $fn, int $id, array $args)
{
    \Sim\Kernel::$echo[] = $fn . '(' . $id . ($args ? ', ' . implode(', ', array_map('strval', $args)) : '') . ')';
    $url = 'https://alexa.example.com/api/' . ($fn === 'SetVolume' ? 'np/command?deviceType=X' : 'behaviors/preview');
    switch (array_shift(\Sim\Kernel::$echoAnswers) ?? 'ok') {
        case '429':
            trigger_error("\nWarning: \nNotice: Too Many Requests (429): " . $url . ' in Echo IO/module.php on line 839', E_USER_WARNING);
            // wie das Original: SetVolume meldet trotz 429 Erfolg
            return $fn === 'SetVolume';
        case '429ok':
            trigger_error("\nNotice: Too Many Requests (429): " . $url, E_USER_WARNING);
            return true;
        case '429zeit':
            trigger_error("Too Many Requests (429): " . $url . "\nNotice: Error: (28) Operation timed out", E_USER_WARNING);
            return false;
        case 'fehler':
            trigger_error('Error: (28) Operation timed out', E_USER_WARNING);
            return false;
        case 'still':
            return false;
    }
    return true;
}
function ECHOREMOTE_SetVolume($id, $volume)
{
    $vid = @\Sim\IPS_GetObjectIDByIdent('EchoVolume', $id);
    if ($vid !== false) {
        \Sim\Kernel::$objects[$vid]['value'] = $volume;
    }
    return echo_stub('SetVolume', $id, [$volume]);
}
function ECHOREMOTE_TuneIn($id, $station) { return echo_stub('TuneIn', $id, [$station]); }
function ECHOREMOTE_TuneInPreset($id, $preset) { return echo_stub('TuneInPreset', $id, [$preset]); }
function ECHOREMOTE_PlayAmazonPrimePlaylist($id, $asin) { return echo_stub('PlayAmazonPrimePlaylist', $id, [$asin]); }
function ECHOREMOTE_StartAlexaRoutine($id, $utterance) { return echo_stub('StartAlexaRoutine', $id, [$utterance]); }
function ECHOREMOTE_Pause($id) { return echo_stub('Pause', $id, []); }
// Eine Anfrage für mehrere Echos; 'volume' setzt Echo Remote für die Ansage und stellt selbst zurück.
function ECHOREMOTE_TextToSpeechEx(int $id, string $text, array $list, array $options): bool { return echo_stub('TextToSpeechEx', $id, [$text, implode('+', $list), 'volume=' . ($options['volume'] ?? '-')]); }
function ECHOREMOTE_AnnouncementEx(int $id, string $text, array $list, array $options): bool { return echo_stub('AnnouncementEx', $id, [$text, implode('+', $list)]); }
function ASIM_TestBark($id) { return \Sim\Kernel::$modules[$id]->TestBark(); }
function ALARM_Say($id, $text) { return \Sim\Kernel::$modules[$id]->Say($text); }

function ALARM_LogEvent($id, $text, $category) { return \Sim\Kernel::$modules[$id]->LogEvent($text, $category); }

// ---- VoIP / Text-to-Speech (Alarmanruf)
final class VoipSim
{
    public static array $answer = [];   // Nummer => true (nimmt ab) / false
    public static array $dialed = [];
    public static array $conns = [];
    public static array $plays = [];
    public static array $tts = [];
    public static function reset(): void { self::$answer = self::$dialed = self::$conns = self::$plays = self::$tts = []; }
}
function VoIP_Connect($id, $number)
{
    VoipSim::$dialed[] = $number;
    $conn = count(VoipSim::$conns) + 1;
    VoipSim::$conns[$conn] = ['Number' => $number, 'Connected' => false, 'Disconnected' => false];
    return $conn;
}
function VoIP_GetConnection($id, $conn)
{
    $c = VoipSim::$conns[$conn];
    // nimmt beim ersten Nachsehen ab, wenn so geplant
    if (!$c['Disconnected'] && (VoipSim::$answer[ltrim(preg_replace('/^\*12\d#/', '', $c['Number']))] ?? false)) {
        VoipSim::$conns[$conn]['Connected'] = $c['Connected'] = true;
    }
    return $c;
}
function VoIP_PlayWave($id, $conn, $file) { VoipSim::$plays[] = [$conn, $file]; return true; }
function VoIP_Disconnect($id, $conn) { VoipSim::$conns[$conn]['Disconnected'] = true; return true; }
function TTS_GenerateFile($id, $text, $file, $format)
{
    VoipSim::$tts[] = [$text, $file, $format];
    // wie Windows-TTS: 22050 Hz, 16 Bit, stereo, fmt mit 18 Byte und Zusatzblock, 2 s Sinus
    $rate = 22050;
    $pcm = '';
    for ($i = 0; $i < 2 * $rate; $i++) {
        $v = (int) (sin($i / $rate * 2 * M_PI * 440) * 16000);
        $pcm .= pack('vv', $v & 0xFFFF, $v & 0xFFFF);
    }
    $wav = 'RIFF' . pack('V', 4 + 26 + 12 + 8 + strlen($pcm)) . 'WAVE'
        . 'fmt ' . pack('VvvVVvvv', 18, 1, 2, $rate, $rate * 4, 4, 16, 0)
        . 'LIST' . pack('V', 4) . 'INFO'
        . 'data' . pack('V', strlen($pcm)) . $pcm;
    @mkdir(dirname($file), 0750, true);
    file_put_contents($file, $wav);
    return true;
}
function IPS_GetKernelDir() { return sys_get_temp_dir() . DIRECTORY_SEPARATOR; }
function ALARM_TestCall($id) { return \Sim\Kernel::$modules[$id]->TestCall(); }
function ALARM_VoIPEvent($id, $e, $c, $d) { return \Sim\Kernel::$modules[$id]->VoIPEvent($e, $c, $d); }
function APRES_TestUniFi($id) { return \Sim\Kernel::$modules[$id]->TestUniFi(); }
function APRES_RenewGeoKey($id, $person) { return \Sim\Kernel::$modules[$id]->RenewGeoKey($person); }
function CC_GetUrl($id) { return "https://abc123.ipmagic.de"; }
function ALARM_GetLabel($id) { return \Sim\Kernel::$modules[$id]->GetLabel(); }
function AKLG_VoIPRing($id, $voip) { return \Sim\Kernel::$modules[$id]->VoIPRing($voip); }
function ALARM_GetStatus($id) { return \Sim\Kernel::$modules[$id]->GetStatus(); }

// ---- Hikvision-Modul "HikvisionPTZ" (externe Kamera, ab v1.9.17): Aufrufe werden protokolliert.
final class HikSim
{
    public static array $calls = [];
    public static bool $armResult = true;
    public static string $throw = '';
    public static int $snapshots = 0;
    public static int $frozen = 0;
    public static bool $snapshotOk = true;
    public static function reset(): void { self::$calls = []; self::$armResult = true; self::$throw = ''; self::$snapshots = 0; self::$frozen = 0; self::$snapshotOk = true; }
}
/** Wie im echten Modul: legt das Bild im Medienobjekt mit dem Ident SnapshotMedia ab, bei Fehler bleibt das alte Bild stehen. */
function HIKPTZ_UpdateSnapshot(int $id): bool
{
    // $frozen: so oft kommt noch das vorige Bild (Video hat noch kein neues geliefert)
    if (HikSim::$frozen > 0) {
        HikSim::$frozen--;
        return true;
    }
    HikSim::$snapshots++;
    $media = @\Sim\IPS_GetObjectIDByIdent('SnapshotMedia', $id);
    if ($media === false || !HikSim::$snapshotOk) {
        return false;
    }
    \Sim\Kernel::$media[$media] = "\xFF\xD8\xFF\xE0hik" . HikSim::$snapshots;
    return true;
}
function HIKPTZ_SetArmed(int $id, bool $armed): bool
{
    HikSim::$calls[] = 'SetArmed(' . $id . ', ' . ($armed ? 'true' : 'false') . ')';
    if (HikSim::$throw !== '') {
        throw new \Exception(HikSim::$throw);
    }
    return HikSim::$armResult;
}
function HIKPTZ_FireTrigger(int $id, string $name, int $preset, bool $onlyArmed, string $folder): bool
{
    HikSim::$calls[] = 'FireTrigger(' . $id . ', ' . $name . ', ' . $preset . ', ' . ($onlyArmed ? 'true' : 'false') . ', ' . $folder . ')';
    if (HikSim::$throw !== '') {
        throw new \Exception(HikSim::$throw);
    }
    return true;
}
/** Ab Hikvision-Modul 3.1. */
function HIKPTZ_FireEvent(int $id, string $kind, string $name, int $preset, bool $record): bool
{
    HikSim::$calls[] = 'FireEvent(' . $id . ', ' . $kind . ', ' . $name . ', ' . $preset . ', ' . ($record ? 'true' : 'false') . ')';
    if (HikSim::$throw !== '') {
        throw new \Exception(HikSim::$throw);
    }
    return true;
}
function ALARM_CameraExternal($id) { return \Sim\Kernel::$modules[$id]->CameraExternal(); }
/** Batteriemonitor der Bibliothek Meldezentrale (ab v2.0.3): Zeilen wie MZB_GetBatteries. */
final class BatterySim
{
    public static array $states = [];
    public static int $calls = 0;
    public static string $throw = '';
    public static function reset(array $states): void { self::$states = $states; self::$calls = 0; self::$throw = ''; }
}
function MZB_GetBatteries(int $id)
{
    BatterySim::$calls++;
    if (BatterySim::$throw !== '') {
        throw new \Exception(BatterySim::$throw);
    }
    $rows = [];
    foreach (BatterySim::$states as $serial => $state) {
        $rows[] = ['serial' => (string) $serial, 'label' => 'Gerät', 'state' => $state, 'lowbat' => $state === 'low'];
    }
    return json_encode($rows);
}
function ALARM_Doorbell($id, $text) { return \Sim\Kernel::$modules[$id]->Doorbell($text); }
