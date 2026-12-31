<?php
namespace addon\auto_update;

use addon\auto_update\logic\UpdateService;
use addon\auto_update\logic\UpdateStore;
use app\common\lib\Plugin;

class AutoUpdate extends Plugin
{
    public $info = [
        'name' => 'AutoUpdate',
        'title' => '自动更新',
        'description' => '定时检测系统与补丁，在指定时段按策略执行更新并记录结果。',
        'author' => 'AutoUpdate',
        'version' => '1.0.0',
    ];

    public function install()
    {
        (new UpdateStore())->install();
        return true;
    }

    public function uninstall()
    {
        (new UpdateStore())->uninstall();
        return true;
    }

    public function upgrade()
    {
        return true;
    }

    public function fiveMinuteCron($param = [])
    {
        if (PHP_SAPI !== 'cli') {
            return;
        }
        try {
            (new UpdateService())->run();
        } catch (\Throwable $e) {
            if (isset($param['output'])) {
                $param['output']->writeln('自动更新任务未完成，请检查运行目录权限和插件记录。');
            }
        }
    }
}
