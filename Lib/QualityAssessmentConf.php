<?php
/*
 * MikoPBX - free phone system for small business
 * Copyright © 2017-2023 Alexey Portnov and Nikolay Beketov
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along with this program.
 * If not, see <https://www.gnu.org/licenses/>.
 */

namespace Modules\ModuleQualityAssessment\Lib;

use MikoPBX\Common\Models\SoundFiles;
use MikoPBX\Core\System\PBX;
use MikoPBX\Core\System\Processes;
use MikoPBX\Core\System\Util;
use MikoPBX\Core\Workers\Cron\WorkerSafeScriptsCore;
use MikoPBX\Modules\Config\ConfigClass;
use MikoPBX\PBXCoreREST\Lib\PBXApiResult;
use Modules\ModuleQualityAssessment\bin\ConnectorDB;
use Modules\ModuleQualityAssessment\Models\ModuleQualityAssessment;
use Modules\ModuleQualityAssessment\Models\QuestionsList;
use Modules\ModuleQualityAssessment\Lib\RestAPI\Controllers\ApiController;
use Modules\ModuleTemplate\Lib\TemplateConf;

class QualityAssessmentConf extends ConfigClass
{
    /**
     * Asterisk modules the dialplan of this module depends on.
     */
    private const ASTERISK_MODULES = ['func_talkdetect.so', 'app_waitforsilence.so'];

    /**
     * Receive information about mikopbx main database changes
     *
     * @param mixed $data
     */
    public function modelsEventChangeData($data): void
    {
        if (in_array($data['model'], [ModuleQualityAssessment::class, QuestionsList::class], true ) ){
            PBX::dialplanReload();
        }
    }

    /**
     * Returns module workers to start it at WorkerSafeScriptCore
     *
     * @return array
     */
    public function getModuleWorkers(): array
    {
        return [
            [
                'type'           => WorkerSafeScriptsCore::CHECK_BY_BEANSTALK,
                'worker'         => ConnectorDB::class,
            ],
        ];
    }

    /**
     * REST API модуля.
     * @return array[]
     */
    public function getPBXCoreRESTAdditionalRoutes(): array
    {
        return [
            [ApiController::class, 'getResultsAction', '/pbxcore/api/module-quality-assessment/v1/results/{changeTime}', 'get', '/', false],
        ];
    }

    /**
     *  Process CoreAPI requests under root rights
     *
     * @param array $request
     *
     * @return PBXApiResult An object containing the result of the API call.
     */
    public function moduleRestAPICallback(array $request): PBXApiResult
    {
        $res    = new PBXApiResult();
        $res->processor = __METHOD__;
        $action = strtoupper((string)($request['action'] ?? ''));
        switch ($action) {
            case 'CHECK':
                $templateMain = new QualityAssessmentMain();
                $res          = $templateMain->checkModuleWorkProperly();
                break;
            case 'RELOAD':
                $templateMain = new QualityAssessmentMain();
                $templateMain->startAllServices(true);
                $res->success = true;
                break;
            default:
                $res->success    = false;
                $res->messages[] = 'API action not found in moduleRestAPICallback ModuleQualityAssessment';
        }

        return $res;
    }

    /**
     * Prepares additional parameters for each incoming context
     * and incoming route after dial command in an extensions.conf file
     * @see https://docs.mikopbx.com/mikopbx-development/module-developement/module-class#generateincomingroutafterdialcontext
     *
     *
     * @param string $uniqId
     *
     * @return string
     */
    public function generateIncomingRoutAfterDialContext(string $uniqId): string
    {
        return 'same => n,Goto(quality-start,s,1)';
    }

    /**
     * Prepares additional parameters for each outgoing route context
     * after dial call in the extensions.conf file
     * @see https://docs.mikopbx.com/mikopbx-development/module-developement/module-class#generateoutroutafterdialcontext
     *
     * @param array $rout
     *
     * @return string
     */
    public function generateOutRoutContext(array $rout): string
    {
        return 'same => n,Set(DOPTIONS=${DOPTIONS}F(quality-start,s,1))'."\n\t";
    }

    /**
     * Generates additional contexts for the queue.
     *
     * @return string The generated extension contexts.
     */
    public function extensionGenContexts(): string
    {
        $files = $this->getQuestionFiles();

        $conf = PHP_EOL."[quality-start]".PHP_EOL;
        $conf .= 'exten => _.!,1,NoOp(--- Quality assessment ---)' . PHP_EOL."\t";
        $conf .= 'same => n,ExecIf($["${FROM_DID}x" != "x" && "${M_DIALSTATUS}" != "ANSWER"]?return)'.PHP_EOL."\t";
        foreach ($files[QuestionsList::ROLE_START]??[] as $file){
            $conf .= "same => n,Playback($file)" . PHP_EOL."\t";
        }
        // q_num walks over the playable questions; f_num_N keeps the question's own number,
        // so a skipped question (no sound file) does not shift the f_num stored with the result.
        $ch = 1;
        foreach ($files[QuestionsList::ROLE_QUESTION]??[] as $questionNum => $file){
            $conf .= "same => n,Set(filename_{$ch}={$file})".PHP_EOL."\t";
            $conf .= "same => n,Set(f_num_{$ch}={$questionNum})".PHP_EOL."\t";
            $ch++;
        }
        $conf .= 'same => n,Set(q_num=0)'.PHP_EOL."\t";
        $conf .= 'same => n,Set(f_num=0)'.PHP_EOL."\t";
        $conf .= 'same => n,Goto(ivr-quality,s,1)'.PHP_EOL.PHP_EOL;

        $conf .= "[tts-spy-leg]".PHP_EOL;
        $conf .= "exten => s,1,Set(DENOISE(rx)=on)".PHP_EOL."\t";
        $conf .= "same => n,AGI({$this->moduleDir}/agi-bin/stt-agi.php)".PHP_EOL.PHP_EOL;

        $conf .= "[ivr-quality]".PHP_EOL;
        $conf .= 'exten => s,1,NoOP( start ivr quality )' . PHP_EOL."\t";
        $conf .= 'same => n,Set(q_num=$[${q_num} + 1])' . PHP_EOL."\t";
        $conf .= 'same => n,Set(filename=${filename_${q_num}})' . PHP_EOL."\t";
        $conf .= 'same => n,Set(f_num=${f_num_${q_num}})' . PHP_EOL."\t";
        $conf .= 'same => n,GotoIf($["x${filename}" == "x"]?ivr-quality,bye,1);' . PHP_EOL."\t";

        if ($this->isSpeechRecognitionEnabled()) {
            // Speech recognition starts after the question, so the question is played in full.
            $conf .= 'same => n,Playback(${filename})' . PHP_EOL."\t";
            // ChanSpy options go inside the application data: for type "app" Originate ignores arg3.
            // E - leave when the caller hangs up, q - no beep in the recording. No "b": after the
            // conversation the caller is not in a bridge any more, so "b" would never spy on it.
            $conf .= 'same => n,Originate(Local/s@tts-spy-leg,app,ChanSpy,${CHANNEL}\,Eq,2,ac(${CHANNEL}))' . PHP_EOL."\t";
        } else {
            // DTMF only: the caller may press the rating without waiting for the end of the question.
            // No spy leg: stt-agi.php would exit at once without a recognition service.
            $conf .= 'same => n,Background(${filename})' . PHP_EOL."\t";
        }

        $conf .= 'same => n,WaitExten(10)' . PHP_EOL;
        $conf .= 'exten => _[1-5],1,NoOP( quality is ${EXTEN})' . PHP_EOL."\t";
        $conf .= "same => n,AGI({$this->moduleDir}/agi-bin/quality_agi.php)" . PHP_EOL."\t";
        $conf .= 'same => n,Goto(ivr-quality,s,1)' . PHP_EOL;
        $conf .= 'exten => _[06-9t],1,Goto(ivr-quality,s,1)' . PHP_EOL;
        $conf .= 'exten => bye,1,NoOp' . PHP_EOL."\t";
        foreach ($files[QuestionsList::ROLE_END]??[] as $file){
            $conf .= "same => n,Playback($file)" . PHP_EOL."\t";
        }
        $conf .= 'same => n,Hangup()' . PHP_EOL.PHP_EOL;
        return $conf;
    }

    /**
     * Asterisk restarts with modules.conf written before the module was enabled,
     * so the required Asterisk modules are loaded again after every PBX start.
     *
     * @return void
     */
    public function onAfterPbxStarted(): void
    {
        $this->loadAsteriskModules();
    }

    /**
     * Process after enable action in web interface
     *
     * @return void
     */
    public function onAfterModuleEnable(): void
    {
        $this->startAllServices(true);
    }

    /**
     * Process after enable action in web interface
     *
     * @return void
     */
    public function onAfterModuleDisable(): void
    {
        $this->startAllServices(false);
    }

    /**
     * Returns true when a speech recognition service is chosen in the module settings.
     *
     * @return bool
     */
    private function isSpeechRecognitionEnabled(): bool
    {
        $settings = ModuleQualityAssessment::findFirst();
        $engine   = $settings ? (string)$settings->ttsEngine : '';
        return in_array(
            $engine,
            [ModuleQualityAssessment::TTS_TINKOFF, ModuleQualityAssessment::TTS_YANDEX],
            true
        );
    }

    /**
     * Возвращает список файлов вопросов.
     * @return array
     */
    private function getQuestionFiles(): array
    {
        $files = [];
        // Sound files do not need the settings record; without it TTS is simply off.
        $settings = ModuleQualityAssessment::findFirst();
        $useTts   = $settings && (int)$settings->useTts === 1;
        $ys       = null;
        if ($useTts) {
            $ys = new YandexSynthesize("{$this->moduleDir}/db/tts", (string)$settings->yandexApiKey);
        }
        unset($settings);

        $questionNum   = 0;
        $questionsData = QuestionsList::find(['columns' => 'textQuestions,soundFileId,role','order' => 'priority']);
        foreach ($questionsData as $questionData) {
            $role = '' . $questionData->role;
            if ($role === QuestionsList::ROLE_QUESTION) {
                // The question's own number, counted even if it gets skipped below.
                $questionNum++;
            }
            // A sound file chosen for the question wins; TTS is used for questions without one.
            $filename  = '';
            $soundFile = null;
            if ((int)$questionData->soundFileId > 0) {
                $soundFile = SoundFiles::findFirstById($questionData->soundFileId);
            }
            if ($soundFile && file_exists((string)$soundFile->path)) {
                $filename = (string)$soundFile->path;
            } elseif ($ys !== null) {
                $filename = (string)$ys->makeSpeechFromText((string)$questionData->textQuestions);
            }
            if ($filename === '' || !file_exists($filename)) {
                continue;
            }
            $file = Util::trimExtensionForFile($filename);
            if ($role === QuestionsList::ROLE_QUESTION) {
                $files[$role][$questionNum] = $file;
            } else {
                $files[$role][] = $file;
            }
        }
        return $files;
    }

    /**
     * Start or restart module workers
     *
     * @param bool $moduleEnabled
     */
    public function startAllServices(bool $moduleEnabled): void
    {
        $workersToRestart = $this->getModuleWorkers();
        if ( !$moduleEnabled) {
            foreach ($workersToRestart as $moduleWorker) {
                Processes::processPHPWorker($moduleWorker['worker'], 'stop', 'stop');
            }
        }else{
            foreach ($workersToRestart as $moduleWorker) {
                Processes::processPHPWorker($moduleWorker['worker'], 'start', 'start');
            }
            $this->loadAsteriskModules();
        }
        PBX::dialplanReload();
    }

    /**
     * Генератор modules.conf
     *
     * @return string
     */
    public function generateModulesConf(): string
    {
        $conf = '';
        foreach (self::ASTERISK_MODULES as $module) {
            $conf .= "load => $module".PHP_EOL;
        }
        return $conf;
    }

    /**
     * Loads the required Asterisk modules into the running Asterisk.
     * The core regenerates modules.conf only when Asterisk restarts,
     * so after the module is enabled they are not loaded yet.
     *
     * @return void
     */
    private function loadAsteriskModules(): void
    {
        $asterisk = Util::which('asterisk');
        foreach (self::ASTERISK_MODULES as $module) {
            // "module load" exits with 0 even on failure and also fails for an already
            // loaded module, so the result is checked with "module show like".
            Processes::mwExec("$asterisk -rx ".escapeshellarg("module load $module"));
            $out = [];
            Processes::mwExec("$asterisk -rx ".escapeshellarg("module show like $module"), $out);
            if (strpos(implode("\n", $out), $module) === false) {
                Util::sysLogMsg(__METHOD__, "Asterisk module $module is not loaded: ".implode(' ', $out), LOG_ERR);
            }
        }
    }
}