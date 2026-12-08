#!/usr/bin/php
<?php
require_once('Globals.php');

use MikoPBX\Core\Asterisk\AGI;
use MikoPBX\Core\System\Util;
use MikoPBX\Core\System\Processes;
use Modules\ModuleQualityAssessment\bin\ConnectorDB;
use Modules\ModuleQualityAssessment\Lib\MikoPBXVersion;
use Modules\ModuleQualityAssessment\Models\ModuleQualityAssessment;
use Modules\ModuleQualityAssessment\Lib\YandexSynthesize;

include_once dirname(__DIR__).'/vendor/keinos/mb_levenshtein/mb_levenshtein.php';

/**
 * Splits a phrase into lower-case words without punctuation.
 *
 * @param string $text
 * @return array
 */
function qaSplitWords(string $text): array
{
    $text  = mb_strtolower((string)preg_replace('/[[:punct:]]/u', ' ', $text));
    $words = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY);
    return is_array($words) ? $words : [];
}

// A short timeout: the AGI holds the call while waiting for the worker.
$settings = ConnectorDB::invoke('getSettings', [], true, 5);
$engines  = [ModuleQualityAssessment::TTS_TINKOFF, ModuleQualityAssessment::TTS_YANDEX];
if(!is_array($settings) || !in_array($settings['ttsEngine'] ?? '', $engines, true)){
    exit(1);
}
set_time_limit(60);

$agi = new AGI();
$agi->answer();
$agi->set_variable('AGIEXITONHANGUP', 'yes');
$agi->set_variable('AGISIGHUP', 'yes');
$agi->set_variable('__ENDCALLONANSWER', 'yes');

$tmpDir = '/tmp';

$di = MikoPBXVersion::getDefaultDi();
if ($di) {
    $dirsConfig = $di->getShared('config');
    $tmpDir     = $dirsConfig->path('core.tempDir') . '/stt';
    Util::mwMkdir($tmpDir, true);
}

$fName       = $tmpDir.'/data-'.microtime(true).'.wav';
$oldFilename = '';

// Recordings must not stay in the temp dir whichever way the script ends:
// normal end, exit() after a match, or SIGHUP sent by Asterisk on hangup.
register_shutdown_function(static function () use (&$fName, &$oldFilename) {
    foreach ([$fName, $oldFilename] as $file) {
        if ($file !== '' && file_exists($file)) {
            @unlink($file);
        }
    }
});
if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGHUP, static function () {
        // exit() runs the shutdown function above; the default SIGHUP action would not.
        exit(0);
    });
}

$channel        = $agi->request['agi_callerid'];
$linkedId       = $agi->get_variable('IMPORT('.$channel.',CHANNEL(linkedid))', true);
$backFilename   = $agi->get_variable('IMPORT('.$channel.',f_num)', true);

$agi->verbose('src.channel: '.$agi->request['agi_callerid'] . ", f_num: ".$backFilename. ', moduleDir: '.dirname(__DIR__), 0);
$agi->exec('MixMonitor', $fName);
try {
    while (true) {
        $waitResult = $agi->exec('WaitForSilence', '1000');
        // result=-2: the application is not loaded in Asterisk, -1: hangup or error.
        // Any of them must stop the loop, otherwise it spins without waiting.
        if (!is_array($waitResult) || (int)($waitResult['result'] ?? -1) < 0) {
            $agi->verbose('WaitForSilence failed, result: '.($waitResult['result'] ?? 'none').'. Is app_waitforsilence.so loaded?', 0);
            break;
        }
        $linkedId       = $agi->get_variable('IMPORT('.$channel.',CHANNEL(linkedid))', true);
        if(empty($linkedId)){
            break;
        }
        $newFilename = $agi->get_variable('IMPORT('.$channel.',f_num)', true);
        if($newFilename !== $backFilename){
            // Идет обработка другого вопроса или канал был завершен.
            $agi->verbose('END... src.channel: '.$agi->request['agi_callerid'] . ", new_f_num: ".$newFilename, 0);
            break;
        }
        $agi->exec('StopMixMonitor', '');
        $oldFilename = $fName;
        $fName = $tmpDir."/data-$linkedId-".microtime(true).'.wav';
        $agi->exec('MixMonitor', $fName);

        // Check the finished part ($oldFilename), not the recording that has just started:
        // a part of about one second is only the silence WaitForSilence waited for.
        $soxPath  = Util::which('soxi');
        $soxOut   = [];
        Processes::mwExec("$soxPath -D ".escapeshellarg($oldFilename), $soxOut);
        $duration = (float)trim((string)($soxOut[0] ?? '0'));
        if ($duration <= 1.2) {
            @unlink($oldFilename);
        }else{
            $agi->verbose('src.channel: '.$agi->request['agi_callerid'] . ", new_f_num: ".$newFilename, 0);
            $text = '';
            if($settings['ttsEngine'] === ModuleQualityAssessment::TTS_TINKOFF){
                // Keys go through the environment, never through the shell command line.
                putenv('VOICEKIT_API_KEY='.($settings['tinkoffApiKey'] ?? ''));
                putenv('VOICEKIT_SECRET_KEY='.($settings['tinkoffSecretKey'] ?? ''));
                $command  = escapeshellarg(dirname(__DIR__).'/bin/recognize')
                    .' -e LINEAR16 -r 8000 -c 1 -i '.escapeshellarg($oldFilename);
                $srcText  = trim((string)shell_exec($command));
                putenv('VOICEKIT_API_KEY');
                putenv('VOICEKIT_SECRET_KEY');
                $textData = json_decode($srcText, true);
                foreach ((is_array($textData) ? ($textData['results'] ?? []) : []) as $data){
                    $text.= trim((string)($data['alternatives'][0]['transcript'] ?? '')). " ";
                }
            }elseif ($settings['ttsEngine'] === ModuleQualityAssessment::TTS_YANDEX){
                $folderId       = (string)($settings['yandexFolderId'] ?? '');
                $ya = new YandexSynthesize($tmpDir, (string)($settings['yandexApiKey'] ?? ''), $folderId);
                $text = mb_strtolower($ya->getTextFromSpeech($oldFilename));
            }
            $agi->verbose('Result TTS: '.$text, 0);
            @unlink($oldFilename);
            $costs = [
                (string)($settings['pressed5'] ?? '') => 5,
                (string)($settings['pressed4'] ?? '') => 4,
                (string)($settings['pressed3'] ?? '') => 3,
                (string)($settings['pressed2'] ?? '') => 2,
                (string)($settings['pressed1'] ?? '') => 1,
            ];
            foreach (qaSplitWords($text) as $word){
                foreach ($costs as $costArr => $value){
                    // An empty control phrase yields no words and is skipped.
                    foreach (qaSplitWords((string)$costArr) as $cost) {
                        // Digits and 1-2 letter words must match exactly, otherwise "4" matches "5"
                        // and "да" matches "два"; longer words allow one edit ("две" matches "два").
                        $exact       = ctype_digit($cost) || mb_strlen($cost) < 3 || mb_strlen($word) < 3;
                        $maxDistance = $exact ? 0 : 1;
                        $sim = mb_levenshtein($word, $cost);
                        if($sim <= $maxDistance){
                            $agi->verbose("Get cost: $cost, val:$value, word: $word".PHP_EOL, 0);
                            $am = Util::getAstManager('off');
                            $am->Redirect($channel, '', $value, 'ivr-quality', '1');
                            $agi->hangup();
                            exit(0);
                        }
                    }
                }
            }
        }
    }
} catch (\Throwable $err) {
    $agi->verbose($err->getMessage().' '.$err->getTraceAsString(), 0);
}