<?php

/**
 * Modulfunktionen liegen in Symcon im globalen Namensraum (function_exists prüft dort).
 */

function APRES_GetPersons($id) { return \Sim\Kernel::$modules[$id]->GetPersons(); }
function APRES_Refresh($id) { return \Sim\Kernel::$modules[$id]->Refresh(); }
function APRES_MarkForgotten($id) { return \Sim\Kernel::$modules[$id]->MarkForgotten(); }
function ASIM_Start($id, $v) { return \Sim\Kernel::$modules[$id]->Start($v); }
function ASIM_Stop($id) { return \Sim\Kernel::$modules[$id]->Stop(); }
function ASIM_AllLightsOn($id) { return \Sim\Kernel::$modules[$id]->AllLightsOn(); }
function ASIM_RestoreLights($id) { return \Sim\Kernel::$modules[$id]->RestoreLights(); }
function VISU_PostNotificationEx($id, $title, $text, $icon, $sound, $target) { \Sim\Kernel::$notifications[] = $title . ': ' . $text; return 1; }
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
function ECHOREMOTE_TextToSpeech($id, $text) { return echo_stub('TextToSpeech', $id, [$text]); }
function ECHOREMOTE_Announcement($id, $text) { return echo_stub('Announcement', $id, [$text]); }
function ASIM_TestBark($id) { return \Sim\Kernel::$modules[$id]->TestBark(); }
function ALARM_Say($id, $text) { return \Sim\Kernel::$modules[$id]->Say($text); }

function ACAM_Event($id, $kind, $caption, $preset, $source) { return \Sim\Kernel::$modules[$id]->Event($kind, $caption, $preset, $source); }
function ACAM_Capture($id, $caption, $preset) { return \Sim\Kernel::$modules[$id]->Capture($caption, $preset); }
function ACAM_Test($id, $preset) { return \Sim\Kernel::$modules[$id]->Test($preset); }
function ALARM_LogEvent($id, $text, $category) { return \Sim\Kernel::$modules[$id]->LogEvent($text, $category); }
function ACAM_Doorbell($id) { return \Sim\Kernel::$modules[$id]->Doorbell(); }
function ACAM_DoorbellText($id, $t) { return \Sim\Kernel::$modules[$id]->DoorbellText($t); }
function ACAM_CleanupArchive($id, $f) { return \Sim\Kernel::$modules[$id]->CleanupArchive($f); }
