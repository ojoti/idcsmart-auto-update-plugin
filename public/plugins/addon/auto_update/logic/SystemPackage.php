<?php
namespace addon\auto_update\logic;

use app\common\logic\UpgradeSystemLogic;

class SystemPackage
{
    public function withDownload($manifest, $target, callable $install)
    {
        if (!preg_match(NativeUpdater::VERSION, $target)) {
            throw new \DomainException('系统版本号无效。');
        }
        $url = $this->packageUrl($this->fetch($manifest), $target);
        $expected = strtolower(trim($this->fetch($url . '.md5')));
        if (!preg_match('/^[a-f0-9]{32}$/D', $expected)) {
            throw new \DomainException('无法获取有效的系统包校验文件。');
        }

        // upgradeStart scans every ZIP in upload_dir, so only expose the verified package.
        $dir = IDCSMART_ROOT . 'runtime/auto_update_' . bin2hex(random_bytes(12)) . '/';
        if (!mkdir($dir, 0700)) {
            throw new \DomainException('不能创建系统包临时目录。');
        }
        $file = $dir . $target . '.zip';
        try {
            $this->fetch($url, $file);
            if (md5_file($file) !== $expected || file_put_contents($file . '.md5', $expected) !== 32) {
                throw new \DomainException('系统包完整性校验失败。');
            }
            $this->verifyArchive($file, $target);
            $install($dir);
        } finally {
            foreach ([$file, $file . '.md5'] as $path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            }
            @rmdir($dir);
        }
    }

    private function packageUrl($manifest, $target)
    {
        foreach (array_reverse(explode("\n", trim($manifest))) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $row = str_getcsv(trim($line));
            if (($row[2] ?? '') === 'beta_test') {
                continue;
            }
            if (($row[1] ?? '') !== $target || empty($row[3]) || !preg_match('/\.zip$/iD', $row[3])) {
                break;
            }
            return $row[3];
        }
        throw new \DomainException('系统更新清单已变化或包地址无效。');
    }

    protected function fetch($url, $destination = null)
    {
        if (!UpgradeSystemLogic::isAutomaticPackageUrl($url)) {
            throw new \DomainException('系统包必须来自官方 HTTPS 地址。');
        }
        $stream = $destination ? fopen($destination, 'xb') : fopen('php://temp', 'w+b');
        if (!$stream) {
            throw new \DomainException('无法写入系统包临时文件。');
        }
        $ch = curl_init($url);
        try {
            $limit = $destination ? 1024 * 1024 * 1024 : 2 * 1024 * 1024;
            curl_setopt_array($ch, [
                CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => $destination ? 900 : 20,
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_FAILONERROR => true,
                CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use ($stream, $limit) {
                    if (ftell($stream) + strlen($chunk) > $limit) {
                        return 0;
                    }
                    return fwrite($stream, $chunk);
                },
            ]);
            if (!curl_exec($ch) || curl_getinfo($ch, CURLINFO_HTTP_CODE) !== 200) {
                throw new \DomainException('官方更新源下载失败，请检查 HTTPS 连接及磁盘空间。');
            }
            if (!$destination) {
                rewind($stream);
                return stream_get_contents($stream);
            }
        } finally {
            curl_close($ch);
            fclose($stream);
        }
    }

    private function verifyArchive($file, $target)
    {
        $zip = new \ZipArchive();
        if ($zip->open($file) !== true) {
            throw new \DomainException('无法打开系统更新包。');
        }
        try {
            $markers = [];
            $bytes = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->statIndex($i);
                $name = $entry['name'];
                if (idcsmart_safe_zip_entry_name($name) !== $name) {
                    throw new \DomainException('系统包包含无效路径。');
                }
                if (preg_match('/\.version$/i', $name)) {
                    $markers[] = $name;
                }
                $bytes += $entry['size'];
            }
            $log = $zip->getFromName($target . '/public/upgrade/upgrade.log');
            $rows = explode("\n", trim((string) $log));
            $last = str_getcsv(trim(end($rows)));
            if ($markers !== [$target . '.version'] || ($last[1] ?? '') !== $target) {
                throw new \DomainException('包内版本号或数据库升级清单与目标不符。');
            }
            if (disk_free_space(IDCSMART_ROOT) < $bytes + 64 * 1024 * 1024) {
                throw new \DomainException('磁盘空间不足，无法展开系统包。');
            }
        } finally {
            $zip->close();
        }
    }
}
