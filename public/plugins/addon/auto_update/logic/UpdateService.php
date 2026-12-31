<?php
namespace addon\auto_update\logic;

class UpdateService
{
    const DEFAULTS = ['enabled' => 1, 'interval' => 6, 'mode' => 'check', 'hour' => 3];
    const MODES = ['check' => '仅检测', 'patch' => '自动安装补丁', 'system' => '自动安装补丁和系统更新'];

    private $store;
    private $updater;

    public function __construct(UpdateStore $store = null, NativeUpdater $updater = null)
    {
        $this->store = $store ?: new UpdateStore();
        $this->updater = $updater ?: new NativeUpdater();
    }

    private function state()
    {
        if (!$this->store->enabled()) {
            throw new \DomainException('自动更新插件未启用。');
        }
        return $this->store->load() + [
            'settings' => self::DEFAULTS, 'report' => null, 'history' => [],
            'last_window' => '', 'hold' => '', 'server_addr' => '',
        ];
    }

    public function status()
    {
        $state = $this->state();
        $settings = $state['settings'];
        $local = $this->updater->local();
        $report = $state['report'];
        if ($report && $report['local'] !== $local) {
            $report = null;
        }
        $now = time();
        $next = $report ? $report['time'] + $settings['interval'] * 3600 : $now;
        if ($settings['mode'] !== 'check' && !$state['hold']) {
            $window = strtotime('today') + $settings['hour'] * 3600;
            if ($state['last_window'] === date('Y-m-d') || $now >= $window + 3600) {
                $window = strtotime('+1 day', $window);
            }
            $next = min($next, $window);
        }
        return [
            'settings' => $settings, 'local' => $local, 'report' => $report,
            'history' => $state['history'], 'hold' => $state['hold'],
            'next' => $settings['enabled'] ? max($now, $next) : 0,
            'timezone' => date_default_timezone_get(),
            'install_supported' => $this->updater->supportsInstall(),
            'system_supported' => $this->updater->supportsSystem(),
        ];
    }

    public function configure(array $input, $adminId, $serverAddr)
    {
        $mode = $input['mode'] ?? '';
        $interval = $input['interval'] ?? null;
        $hour = $input['hour'] ?? null;
        $enabled = $input['enabled'] ?? null;
        if (!in_array($mode, array_keys(self::MODES), true)
            || !in_array($interval, [1, 3, 6, 12, 24], true)
            || !is_int($hour) || $hour < 0 || $hour > 23
            || !in_array($enabled, [0, 1], true)) {
            throw new \DomainException('请检查检测周期、安装时段和更新策略。');
        }
        $install = $enabled && $mode !== 'check';
        if ($install && ($input['confirm'] ?? false) !== true) {
            throw new \DomainException('请先确认已安排文件和数据库备份。');
        }
        if ($install && !$this->updater->supportsInstall()) {
            throw new \DomainException('当前系统缺少自动安装校验，请检查安装说明。');
        }
        if ($install && $mode === 'system' && (!$this->updater->supportsSystem()
            || !filter_var($serverAddr, FILTER_VALIDATE_IP))) {
            throw new \DomainException('缺少命令行升级支持或服务器地址，请检查安装说明。');
        }
        $settings = compact('enabled', 'interval', 'mode', 'hour');
        $this->store->exclusive(function () use ($settings, $install, $adminId, $serverAddr) {
            $state = $this->state();
            $state['settings'] = $settings;
            $state['server_addr'] = $install && $settings['mode'] === 'system' ? $serverAddr : '';
            if ($install) {
                $state['hold'] = '';
            }
            $policy = $settings['enabled'] ? self::MODES[$settings['mode']] : '暂停定时任务';
            $this->record($state, '设置', '管理员 #' . $adminId . '：' . $policy);
            $this->store->save($state);
        });
    }

    // A manual check never consumes the scheduled installation window.
    public function run($adminId = 0, $now = null)
    {
        $now = $now ?? time();
        return $this->store->exclusive(function () use ($adminId, $now) {
            $state = $this->state();
            $config = $state['settings'];
            $today = date('Y-m-d', $now);
            $window = !$adminId && PHP_SAPI === 'cli' && $config['mode'] !== 'check'
                && !$state['hold'] && $state['last_window'] !== $today
                && (int) date('G', $now) === $config['hour'];
            if (!$adminId && (!$config['enabled'] || (!$window && $state['report']
                && $now < $state['report']['time'] + $config['interval'] * 3600
                && $state['report']['local'] === $this->updater->local()))) {
                return;
            }

            $report = $this->updater->check();
            $report['time'] = $now;
            $state['report'] = $report;
            $errors = array_filter([$report['system_error'], $report['patch_error']]);
            $message = $report['system_error'] ?: ('系统 ' . $report['local']['version']
                . '，远程 ' . $report['latest']);
            $message .= '；' . ($report['patch_error'] ?: '待安装补丁 ' . count($report['pending']) . ' 个');
            $this->record($state, $adminId ? '手动检测 #' . $adminId : '定时检测', $message, (bool) $errors);
            if ($window) {
                $state['last_window'] = $today;
            }
            $this->store->save($state);
            if (!$window || $errors) {
                return;
            }

            $local = $report['local'];
            $upgrade = $config['mode'] === 'system' && $report['has_update'];
            if (!$upgrade && !$report['pending']) {
                return;
            }
            if ($local['channel'] !== 'stable' || $local['patch_channel'] !== 'stable') {
                $this->record($state, '跳过安装', '系统与补丁均须使用正式版通道。', true);
                $this->store->save($state);
                return;
            }
            try {
                if (!$this->updater->supportsInstall() || ($upgrade && !$this->updater->supportsSystem())) {
                    throw new \DomainException('升级器已变化，请核查命令行升级适配后再恢复安装。');
                }
                $this->updater->preflight($local);
                foreach ($report['pending'] as $patch) {
                    $target = $patch['patch_version'];
                    $this->begin($state, $target);
                    $this->updater->installPatch($target);
                    array_shift($state['report']['pending']);
                    $state['report']['local'] = $this->updater->local();
                    $this->record($state, '安装补丁', $target . ' 安装成功');
                }
                if ($upgrade) {
                    $target = $report['latest'];
                    $this->begin($state, $target);
                    $this->updater->installSystem($local['version'], $target, $state['server_addr']);
                    $state['report'] = null;
                    $this->record($state, '升级系统', $local['version'] . ' → ' . $target . ' 升级成功');
                }
                $state['hold'] = '';
            } catch (\Throwable $e) {
                $reason = $e instanceof \DomainException ? $e->getMessage() : '更新执行异常，请检查系统升级日志。';
                $state['hold'] = (isset($target) ? $target . '：' : '') . $reason;
                $this->record($state, '安装暂停', $state['hold'], true);
            }
            $this->store->save($state);
        });
    }

    private function begin(array &$state, $target)
    {
        if (!$this->store->enabled()) {
            throw new \DomainException('插件已停用。');
        }
        // Persist before writes: a killed process must not replay a partial migration.
        $state['hold'] = $target . ' 正在安装或上次安装中断，请核查升级记录。';
        $this->store->save($state);
    }

    private function record(array &$state, $action, $message, $failed = false)
    {
        array_unshift($state['history'], [
            'time' => time(), 'action' => $action, 'message' => $message, 'failed' => $failed,
        ]);
        $state['history'] = array_slice($state['history'], 0, 50);
    }
}
