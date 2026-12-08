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

namespace Modules\ModuleQualityAssessment\bin;

use MikoPBX\Core\Workers\WorkerBase;
use MikoPBX\Core\System\BeanstalkClient;
use MikoPBX\PBXCoreREST\Lib\PBXApiResult;
use Modules\ModuleQualityAssessment\Lib\Logger;
use Modules\ModuleQualityAssessment\Models\ModuleQualityAssessment;
use Modules\ModuleQualityAssessment\Models\QuestionResults;

require_once 'Globals.php';

class ConnectorDB extends WorkerBase
{
    /**
     * Methods that may be called over the Beanstalk RPC (see invoke()).
     */
    private const RPC_METHODS = ['getSettings', 'getResults', 'saveQuality'];

    /**
     * QuestionResults fields that saveQuality() accepts.
     */
    private const RESULT_FIELDS = ['quality', 'f_num', 'filename', 'linkedid', 'callerid', 'changeTime'];

    private Logger $logger;

    /**
     * Старт работы листнера.
     *
     * @param $argv
     */
    public function start($argv):void
    {
        $this->logger   = new Logger('ConnectorDB', 'ModuleQualityAssessment');
        $this->logger->writeInfo('Starting...');
        $beanstalk      = new BeanstalkClient(self::class);
        $beanstalk->subscribe(self::class, [$this, 'onEvents']);
        $beanstalk->subscribe($this->makePingTubeName(self::class), [$this, 'pingCallBack']);
        while ($this->needRestart === false) {
            $beanstalk->wait();
            $this->logger->rotate();
        }
    }

    /**
     * Получение запросов на идентификацию номера телефона.
     * @param $tube
     * @return void
     */
    public function onEvents($tube): void
    {
        try {
            $data = json_decode($tube->getBody(), true, 512, JSON_THROW_ON_ERROR);
        }catch (\Throwable $e){
            return;
        }
        if(($data['action']??'') === 'invoke'){
            $res_data = serialize([]);
            $funcName = (string)($data['function']??'');
            $args     = $data['args']??[];
            if(!is_array($args)){
                $args = [];
            }
            if(in_array($funcName, self::RPC_METHODS, true)){
                try {
                    $res_data = serialize($this->$funcName(...array_values($args)));
                } catch (\Throwable $e) {
                    // Always answer below, so the caller does not wait for the timeout.
                    if (isset($this->logger)) {
                        $this->logger->writeError("RPC $funcName failed: ".$e->getMessage());
                    }
                }
            }
            if(isset($data['need-ret'])){
                $tube->reply($res_data);
            }
        }
    }

    /**
     * Сохранение резульата опроса.
     * @param $result
     * @return void
     */
    public function saveQuality($result):void
    {
        if (!is_array($result)) {
            return;
        }
        $qResult = new QuestionResults();
        foreach (self::RESULT_FIELDS as $key){
            if (array_key_exists($key, $result)) {
                $qResult->writeAttribute($key, $result[$key]);
            }
        }
        $qResult->save();
    }

    /**
     * Возвращает результат обзвона, только изменненые данные.
     * @param $changeTime
     * @return array
     */
    public function getResults($changeTime):array
    {
        $res = new PBXApiResult();
        $res->success = true;
        $filter = [
            'conditions' => 'changeTime > :changeTime:',
            'limit' => 1000,
            'bind' => [
                'changeTime' => $changeTime,
            ],
            'order' => 'changeTime'
        ];
        $res->data['results'] = QuestionResults::find($filter)->toArray();
        return $res->getResult();

    }

    /**
     * Выполнение меодов worker, запущенного в другом процессе.
     * @param string $function
     * @param array $args
     * @param bool $retVal
     * @param int $timeout Seconds to wait for the answer when $retVal is true.
     * @return array|bool|mixed
     */
    public static function invoke(string $function, array $args = [], bool $retVal = true, int $timeout = 20){
        $req = [
            'action'   => 'invoke',
            'function' => $function,
            'args'     => $args
        ];
        $client = new BeanstalkClient(self::class);
        try {
            if($retVal){
                $req['need-ret'] = true;
                $result = $client->request(json_encode($req, JSON_THROW_ON_ERROR), $timeout);
            }else{
                $client->publish(json_encode($req, JSON_THROW_ON_ERROR));
                return true;
            }
            if (!is_string($result) || $result === '') {
                // Timeout or no answer from the worker.
                return [];
            }
            $object = unserialize($result, ['allowed_classes' => [PBXApiResult::class]]);
        } catch (\Throwable $e) {
            $object = [];
        }
        return $object;
    }

    /**
     * Возвращает настройки модуля.
     * @return void
     */
    public function getSettings():array
    {
        $settings = ModuleQualityAssessment::findFirst();
        if(!$settings){
            $settings = new ModuleQualityAssessment();
        }
        return $settings->toArray();
    }

}


if(isset($argv) && count($argv) !== 1){
    ConnectorDB::startWorker($argv??[]);
}
