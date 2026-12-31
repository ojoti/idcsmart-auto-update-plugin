<?php
// Offline regression tests. All upgrade paths point to a new, disposable directory.
namespace app\common\logic {
    function configuration($key) { return $GLOBALS['localConfig'][$key] ?? ''; }
    function lang($key) { return $key; }
}

namespace addon\auto_update\logic {
    function configuration($key) {
        return is_array($key) ? array_intersect_key($GLOBALS['localConfig'], array_flip($key))
            : \app\common\logic\configuration($key);
    }
}

namespace {
    use addon\auto_update\logic\NativeUpdater;
    use addon\auto_update\logic\SystemPackage;
    use addon\auto_update\logic\UpdateService;
    use addon\auto_update\logic\UpdateStore;
    use app\common\logic\UpgradeSystemLogic;

    if (PHP_SAPI !== 'cli') {
        exit;
    }
    date_default_timezone_set('Asia/Shanghai');
    define('IDCSMART_ROOT', str_replace('\\', '/', sys_get_temp_dir()) . '/au_' . bin2hex(random_bytes(8)) . '/');
    define('WEB_ROOT', IDCSMART_ROOT . 'public/');
    define('DIR_ADMIN', 'admin');
    define('IDCSMART_UPGRADE_LIBRARY', true);
    $root = dirname(__DIR__) . '/';
    $loader = require $root . 'vendor/autoload.php';
    $loader->addPsr4('addon\\', $root . 'public/plugins/addon/');
    require $root . 'app/common.php';
    require $root . 'public/upgrade/upgrade.php';
    $count = 0;
    function check($value, $message) {
        global $count;
        if (!$value) {
            throw new \RuntimeException($message);
        }
        ++$count;
    }
    function rejects($callback, $message) {
        try {
            $callback();
        } catch (\DomainException $e) {
            check(true, $message);
            return;
        }
        check(false, $message);
    }
    class MemoryStore extends UpdateStore {
        public $data = [];
        public $enabled = true;
        public function enabled() { return $this->enabled; }
        public function load() { return $this->data; }
        public function save(array $state) { $this->data = $state; }
    }
    class FixtureUpdater extends NativeUpdater {
        public $checks = 0;
        public $actions = [];
        public $fail = '';
        public $interrupted;
        public $store;
        public function supportsSystem() { return true; }
        protected function engine() {
            ++$this->checks;
            $logic = new UpgradeSystemLogic();
            $logic->patch_log = IDCSMART_ROOT . 'patch.json';
            $logic->upgrade_log = IDCSMART_ROOT . 'version.csv';
            return $logic;
        }
        public function preflight(array $expected) {}
        public function installPatch($target) {
            $this->actions[] = $target;
            $this->interrupted = $this->store->data;
            if ($this->fail === $target) {
                throw new \RuntimeException('unredacted internal failure');
            }
            $GLOBALS['localConfig']['system_patch_version'] = $target;
            $installed = json_decode($GLOBALS['localConfig']['system_patch_history'], true);
            $installed[] = $target;
            $GLOBALS['localConfig']['system_patch_history'] = json_encode($installed);
        }
        public function installSystem($current, $target, $serverAddr) {
            $this->actions[] = $target;
            $GLOBALS['localConfig']['system_version'] = $target;
        }
    }
    class FixturePackage extends SystemPackage {
        public $manifest;
        public $checksum;
        protected function fetch($url, $destination = null) {
            if ($url === 'manifest') return $this->manifest;
            if ($destination) return copy(IDCSMART_ROOT . 'fixture.zip', $destination);
            return $this->checksum;
        }
    }
    class FixtureInstaller extends \UpgradeSystem {
        public function upgradeSql() { return 'migration boundary'; }
    }

    mkdir(IDCSMART_ROOT . 'runtime', 0700, true);
    mkdir(WEB_ROOT . 'upgrade', 0700, true);
    try {
        $localConfig = [
            'system_version' => '10.7.4', 'system_patch_version' => 'patch-10.7.4-1',
            'system_patch_history' => '["patch-10.7.4-1"]', 'system_license' => 'PRIVATE-LICENSE',
            'system_version_type' => 'stable', 'system_version_type_last' => 'stable',
        ];
        $url = 'https://license.soft13.idcsmart.com/upgrade/10.7.10.zip';
        check(UpgradeSystemLogic::isAutomaticPackageUrl($url), 'official HTTPS package');
        check(!UpgradeSystemLogic::isAutomaticPackageUrl('http://license.soft13.idcsmart.com/package.zip'), 'reject insecure source');
        check(!UpgradeSystemLogic::isAutomaticPackageUrl('https://example.org/package.zip'), 'reject unofficial source');
        $manifest = "20261201,10.7.10,release,{$url}\n20261202,10.7.11,beta_test,unused.zip\n";
        file_put_contents(IDCSMART_ROOT . 'version.csv', $manifest);
        $patches = [];
        foreach ([10, 2, 1, 7] as $number) {
            $patches[] = ['patch_version' => 'patch-10.7.4-' . $number, 'description' => '<p>Example</p>',
                'date' => '2026-12-01', 'url' => $url, 'base_version_min' => '10.7.0',
                'base_version_max' => $number === 7 ? '10.7.3' : '10.7.4'];
        }
        $patchFile = IDCSMART_ROOT . 'patch.json';
        file_put_contents($patchFile, json_encode(['status' => 200, 'data' => $patches]));
        $store = new MemoryStore();
        $updater = new FixtureUpdater();
        $updater->store = $store;
        $service = new UpdateService($store, $updater);
        $now = strtotime('2026-12-01 03:15');
        $service->run(0, $now);
        $report = $service->status()['report'];
        check($report['has_update'] && $report['latest'] === '10.7.10', 'semantic comparison and beta exclusion');
        check(array_column($report['pending'], 'patch_version') === ['patch-10.7.4-2', 'patch-10.7.4-10'], 'filter and sort patches');
        check(strpos(json_encode($store->data), 'PRIVATE-LICENSE') === false, 'do not log credentials');
        check(!$updater->actions, 'defaults check only');
        $service->run(0, $now + 300);
        check($updater->checks === 1, 'interval throttling');
        $settings = ['mode' => 'system', 'hour' => 3, 'interval' => 24, 'enabled' => 1];
        rejects(function () use ($service, $settings) { $service->configure($settings, 1, '127.0.0.1'); }, 'backup confirmation');
        $settings['confirm'] = true;
        rejects(function () use ($service, $settings) {
            $service->configure(['hour' => 24] + $settings, 1, '127.0.0.1');
        }, 'hour validation');
        $service->configure($settings, 1, '127.0.0.1');
        $service->run(9, $now + 600);
        check(!$updater->actions && !$store->data['last_window'], 'manual check is read-only');
        $updater->fail = 'patch-10.7.4-2';
        $service->run(0, $now + 900);
        check($updater->actions === [$updater->fail] && $store->data['hold'], 'stop on first failure');
        check(strpos(json_encode($store->data), 'unredacted') === false, 'do not expose exceptions');
        $store->data = $updater->interrupted;
        $service->run(0, $now + 86400);
        check(count($updater->actions) === 1, 'do not replay interrupted work');
        $updater->fail = '';
        $updater->actions = [];
        $service->configure($settings, 1, '127.0.0.1');
        $service->run(0, $now + 86400 + 300);
        check($updater->actions === ['patch-10.7.4-2', 'patch-10.7.4-10', '10.7.10'], 'patches before system');
        $service->run(0, $now + 86400 + 600);
        check(count($updater->actions) === 3, 'one installation window per day');
        $localConfig['system_version'] = '10.7.4';
        $localConfig['system_patch_history'] = '[]';
        $localConfig['system_version_type'] = 'beta';
        $service->run(0, $now + 2 * 86400);
        check(count($updater->actions) === 3, 'beta only checks');
        $localConfig['system_version_type'] = 'stable';
        file_put_contents($patchFile, '{"status":400,"data":[]}');
        $service->run(0, $now + 3 * 86400);
        check(count($updater->actions) === 3 && $store->data['report']['patch_error'], 'failed source blocks upgrade');
        file_put_contents($patchFile, json_encode(['status' => 200, 'data' => [$patches[0]]]));
        $service->configure(['mode' => 'patch'] + $settings, 1, '');
        $service->run(0, $now + 4 * 86400);
        check(array_slice($updater->actions, 3) === ['patch-10.7.4-10'], 'patch only');
        $service->configure(['enabled' => 0] + $settings, 1, '');
        $before = $updater->checks;
        $service->run(0, $now + 5 * 86400);
        check($before === $updater->checks, 'disabled scheduler');
        for ($i = 0; $i < 55; $i++) {
            $service->configure(['enabled' => 0] + $settings, 1, '');
        }
        check(count($store->data['history']) === 50, 'bounded history');
        $store->enabled = false;
        rejects(function () use ($service) { $service->run(1); }, 'disabled plugin');
        $store->enabled = true;
        $store->exclusive(function () use ($service) {
            rejects(function () use ($service) { $service->run(1); }, 'concurrent run excluded');
        });

        $fixture = IDCSMART_ROOT . 'fixture.zip';
        $zip = new \ZipArchive();
        $zip->open($fixture, \ZipArchive::CREATE);
        $zip->addFromString('10.7.10.version', '');
        $zip->addFromString('10.7.10/public/upgrade/upgrade.log', "20261201,10.7.10,release,10.7.10.sql\n");
        $zip->close();
        $package = new FixturePackage();
        $package->manifest = $manifest;
        $package->checksum = md5_file($fixture);
        $package->withDownload('manifest', '10.7.10', function ($dir) {
            $installer = new FixtureInstaller();
            $installer->upload_dir = $dir;
            check($installer->upgradeStart() === 'migration boundary', 'native verified package extraction');
        });
        check(is_file(WEB_ROOT . 'upgrade/upgrade.log'), 'native extraction path');
        $package->checksum = str_repeat('0', 32);
        rejects(function () use ($package) {
            $package->withDownload('manifest', '10.7.10', function () { throw new \RuntimeException('bad package used'); });
        }, 'checksum mismatch');
        $package->checksum = md5_file($fixture);
        $package->manifest = str_replace('10.7.10', '10.7.12', $manifest);
        rejects(function () use ($package) {
            $package->withDownload('manifest', '10.7.12', function () { throw new \RuntimeException('wrong version used'); });
        }, 'wrong package marker');
        check(!glob(IDCSMART_ROOT . 'runtime/auto_update_*'), 'private download cleanup');
        echo "OK: {$count} checks\n";
    } finally {
        foreach (['runtime/auto_update.lock', 'public/upgrade/progress.log', 'public/upgrade/upgrade.log',
            'version.csv', 'patch.json', 'fixture.zip'] as $file) {
            if (is_file(IDCSMART_ROOT . $file)) unlink(IDCSMART_ROOT . $file);
        }
        rmdir(WEB_ROOT . 'upgrade');
        rmdir(WEB_ROOT);
        rmdir(IDCSMART_ROOT . 'runtime');
        rmdir(IDCSMART_ROOT);
    }
}
