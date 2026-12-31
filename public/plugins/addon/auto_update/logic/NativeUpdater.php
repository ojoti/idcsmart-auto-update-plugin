<?php
namespace addon\auto_update\logic;

use app\common\logic\CacheLogic;
use app\common\logic\UpgradeSystemLogic;
use think\cache\driver\File;

class NativeUpdater
{
    const VERSION = '/^\d{1,5}(?:\.\d{1,5}){2,3}$/D';
    const PATCH = '/^patch-\d{1,5}(?:\.\d{1,5}){2,3}-\d{1,12}$/D';

    public function local()
    {
        $config = configuration(['system_version', 'system_patch_version', 'system_version_type', 'system_version_type_last']);
        return [
            'version' => (string) $config['system_version'],
            'patch' => (string) $config['system_patch_version'],
            'channel' => $config['system_version_type'],
            'patch_channel' => $config['system_version_type_last'],
        ];
    }

    public function supportsInstall()
    {
        return is_callable([UpgradeSystemLogic::class, 'isAutomaticPackageUrl']);
    }

    public function supportsSystem()
    {
        // An official update may replace the entry point with a web-only version.
        $file = WEB_ROOT . 'upgrade/upgrade.php';
        return $this->supportsInstall() && is_readable($file) && strpos((string) file_get_contents($file, false, null, 0, 512),
            'IDCSMART_UPGRADE_LIBRARY') !== false;
    }

    protected function engine()
    {
        return new UpgradeSystemLogic();
    }

    public function check()
    {
        $logic = $this->engine();
        $local = $this->local();
        $report = ['local' => $local, 'latest' => '', 'pending' => [], 'system_error' => '', 'patch_error' => ''];
        try {
            $result = $logic->getSystemVersion();
            $data = $result['data'] ?? [];
            if (($result['status'] ?? 0) != 200 || !empty($data['last_version_check'])
                || !preg_match(self::VERSION, $local['version'])
                || !preg_match(self::VERSION, $data['last_version'] ?? '')) {
                throw new \UnexpectedValueException();
            }
            // The native response also contains the license. Never persist the full result.
            $report['latest'] = $data['last_version'];
        } catch (\Throwable $e) {
            $report['system_error'] = '系统版本检测失败，请检查更新源和 HTTPS 连接。';
        }
        $report['has_update'] = !$report['system_error'] && version_compare($report['latest'], $local['version'], '>');
        try {
            $result = $logic->getPatchVersion();
            $data = $result['data'] ?? [];
            if (($result['status'] ?? 0) != 200 || ($data['current_version'] ?? '') !== $local['version']
                || !is_array($data['pending_patches'] ?? null)) {
                throw new \UnexpectedValueException();
            }
            $pending = [];
            foreach ($data['pending_patches'] as $item) {
                $id = $item['patch_version'] ?? '';
                if (!preg_match(self::PATCH, $id) || isset($pending[$id]) || !empty($item['is_installed'])) {
                    throw new \UnexpectedValueException();
                }
                $pending[$id] = [
                    'patch_version' => $id,
                    'description' => mb_substr(strip_tags((string) ($item['description'] ?? '')), 0, 240, 'UTF-8'),
                    'date' => (string) ($item['date'] ?? ''),
                ];
            }
            ksort($pending, SORT_NATURAL);
            $report['pending'] = array_values($pending);
        } catch (\Throwable $e) {
            $report['patch_error'] = '补丁列表检测失败，请检查更新源和 HTTPS 连接。';
        }
        return $report;
    }

    public function preflight(array $expected)
    {
        if (PHP_SAPI !== 'cli' || !function_exists('curl_init') || !class_exists('ZipArchive')) {
            throw new \DomainException('命令行 PHP 需要 cURL 和 ZIP 扩展。');
        }
        CacheLogic::clearConfigCache();
        if ($this->local() !== $expected) {
            throw new \DomainException('版本或通道已变更，请重新检测。');
        }
        $history = configuration('system_patch_history');
        if ($history !== '' && !is_array(json_decode($history, true))) {
            throw new \DomainException('本地补丁记录异常，请核查安装历史。');
        }
        $patchDir = IDCSMART_ROOT . 'runtime/auto_update_patches/';
        if (is_dir($patchDir) && array_diff(scandir($patchDir), ['.', '..'])) {
            throw new \DomainException('存在未清理的补丁临时文件，请核查上次安装。');
        }
        $dir = WEB_ROOT . 'upgrade/';
        $progress = $dir . 'progress.log';
        if (glob($dir . '*.zip') || (is_file($progress)
            && (json_decode(file_get_contents($progress), true)['progress'] ?? '') !== '100%')) {
            throw new \DomainException('存在手动升级包或未完成的升级，请先在系统升级页核查。');
        }
        if (!is_writable(IDCSMART_ROOT) || !is_writable($dir)) {
            throw new \DomainException('站点根目录或升级目录不可写。');
        }
    }

    public function installPatch($target)
    {
        $result = $this->engine()->upgradePatch(['patch_version' => $target]);
        $this->refreshCaches();
        $history = json_decode(configuration('system_patch_history'), true);
        if (($result['status'] ?? 0) != 200 || !is_array($history) || !in_array($target, $history, true)) {
            throw new \DomainException('补丁安装未通过验证，请核查补丁依赖、下载及系统日志。');
        }
    }

    public function installSystem($current, $target, $serverAddr)
    {
        if (PHP_SAPI !== 'cli' || !$this->supportsSystem() || !function_exists('zip_open')) {
            throw new \DomainException('当前环境不支持命令行升级，请在系统升级页处理。');
        }
        if (!preg_match(self::VERSION, $target) || !version_compare($target, $current, '>')
            || explode('.', $current)[0] !== explode('.', $target)[0]) {
            throw new \DomainException('不允许自动跨主版本升级或降级。');
        }
        $site = parse_url(configuration('website_url'));
        if (empty($site['host']) || !in_array($site['scheme'] ?? '', ['http', 'https'], true)
            || !filter_var($serverAddr, FILTER_VALIDATE_IP)) {
            throw new \DomainException('请核对系统设置中的网站地址和服务器地址。');
        }
        $logic = $this->engine();
        $package = new SystemPackage();
        $package->withDownload($logic->upgrade_log, $target, function ($dir) use ($current, $target, $site, $serverAddr) {
            $local = $this->local();
            $this->preflight($local);
            if ($local['version'] !== $current || $local['channel'] !== 'stable' || $local['patch_channel'] !== 'stable') {
                throw new \DomainException('下载期间版本或通道发生变化。');
            }
            if (!defined('IDCSMART_UPGRADE_LIBRARY')) {
                define('IDCSMART_UPGRADE_LIBRARY', true);
            }
            require_once WEB_ROOT . 'upgrade/upgrade.php';
            $server = $_SERVER;
            try {
                // The native migration and plugin updater use the installed site's web context.
                $_SERVER['HTTP_HOST'] = $site['host'] . (isset($site['port']) ? ':' . $site['port'] : '');
                $_SERVER['HTTPS'] = $site['scheme'] === 'https' ? 'on' : 'off';
                $_SERVER['SERVER_ADDR'] = $serverAddr;
                $installer = new \UpgradeSystem();
                $installer->upload_dir = $dir;
                $result = json_decode($installer->upgradeStart(), true);
                $this->refreshCaches();
                if (($result['status'] ?? 0) != 200 || $this->local()['version'] !== $target) {
                    throw new \DomainException('系统升级未完成，请检查文件、迁移及升级日志。');
                }
                if (($result['data']['patch_result']['status'] ?? 0) != 200) {
                    throw new \DomainException('系统已升级，目标版本补丁未全部安装。');
                }
            } finally {
                $_SERVER = $server;
            }
        });
    }

    private function refreshCaches()
    {
        CacheLogic::clearConfigCache();
        // cron.php uses runtime_cli, while the admin UI reads runtime/cache.
        $options = config('cache.stores.file');
        if (config('cache.default') === 'file' && empty($options['path'])) {
            $options['path'] = IDCSMART_ROOT . 'runtime/cache';
            $web = new File(app(), $options);
            foreach ([CacheLogic::CACHE_CONFIGURATION, CacheLogic::CACHE_PLUGIN_LIST, CacheLogic::CACHE_PLUGIN_HOOKS] as $key) {
                $web->delete($key);
            }
        }
    }
}
