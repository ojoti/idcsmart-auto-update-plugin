<?php
namespace addon\auto_update\logic;

use think\facade\Db;

class UpdateStore
{
    const TABLE = 'addon_auto_update';

    public function install()
    {
        $table = Db::name(self::TABLE)->getTable();
        Db::execute("CREATE TABLE IF NOT EXISTS `{$table}` (
            `id` tinyint unsigned NOT NULL PRIMARY KEY,
            `state` mediumtext NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        Db::name(self::TABLE)->replace()->insert(['id' => 1, 'state' => '{}']);
    }

    public function uninstall()
    {
        $this->exclusive(function () {
            $table = Db::name(self::TABLE)->getTable();
            Db::execute("DROP TABLE IF EXISTS `{$table}`");
        });
    }

    public function load()
    {
        $state = json_decode((string) Db::name(self::TABLE)->where('id', 1)->value('state'), true);
        if (!is_array($state)) {
            throw new \RuntimeException('无法读取自动更新状态');
        }
        return $state;
    }

    public function save(array $state)
    {
        $json = json_encode($state, JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new \RuntimeException('无法保存自动更新状态');
        }
        Db::name(self::TABLE)->where('id', 1)->update(['state' => $json]);
    }

    public function enabled()
    {
        return (bool) Db::name('plugin')->where('module', 'addon')
            ->where('name', 'AutoUpdate')->where('status', 1)->count();
    }

    public function exclusive(callable $work)
    {
        $dir = IDCSMART_ROOT . 'runtime/';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('运行目录不可写');
        }
        $lock = @fopen($dir . 'auto_update.lock', 'c');
        if (!$lock) {
            throw new \RuntimeException('无法创建更新锁');
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new \DomainException('已有更新任务正在执行，请稍后再试。');
            }
            return $work();
        } finally {
            fclose($lock);
        }
    }
}
