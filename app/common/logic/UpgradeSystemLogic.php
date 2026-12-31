<?php 
namespace app\common\logic;

use think\captcha\Captcha;
use think\facade\Cache;

/**
 * @title 系统升级逻辑类
 * @desc 系统升级逻辑类
 * @use app\common\logic\UpgradeSystemLogic
 */
class UpgradeSystemLogic
{
    public $upgrade_log = "https://license.soft13.idcsmart.com/upgrade/rc/upgrade.php";//更新服务器地址,存放升级版本记录

    public $upload_dir = IDCSMART_ROOT.'public/upgrade/';//客户升级包目录

    public $root_dir = IDCSMART_ROOT; //站点代码的根目录

    public $progress_log = IDCSMART_ROOT . "public/upgrade/progress_log.log"; //记录进度

    private $auth_url = "https://license.soft13.idcsmart.com";//授权地址

    private $upgrade_path = "rc_stable";

    public $patch_dir = '';

    public $patch_log = '';

    private $patch_path = '';

    public function __construct(){
        // public/upgrade/upgrade.php 是独立入口。当前版本迁移已执行后再次进入时，
        // 可能不会经过该入口原有的应用初始化流程，此时 configuration() 等
        // app/common.php 函数尚未加载。补丁逻辑自身兜底初始化，兼容升级过程
        // 中入口脚本已加载、随后才被新版本文件覆盖的场景。
        if (!function_exists('configuration')) {
            $App = new \think\App(IDCSMART_ROOT);
            $App->debug(defined('APP_DEBUG') && APP_DEBUG);
            $App->initialize();
        }

        $systemVersionType = configuration('system_version_type');

        $this->upgrade_path = $systemVersionType=='beta' ? 'rc' : $this->upgrade_path;

        $this->upgrade_log = "https://license.soft13.idcsmart.com/upgrade/{$this->upgrade_path}/upgrade.php";
        $this->patch_dir = IDCSMART_ROOT . (PHP_SAPI === 'cli' ? 'runtime/auto_update_patches/' : 'public/upgrade/patches/');
        $systemVersionTypeLast = configuration('system_version_type_last');
        $this->patch_path = ($systemVersionTypeLast == 'beta') ? 'rc_beta_patch' : 'rc_stable_patch';
        $this->patch_log = "https://license.soft13.idcsmart.com/app/api/patch/list?path={$this->patch_path}&type=v10";
    }

    /**
     * 时间 2022-07-21
     * @title 获取系统版本
     * @desc 获取系统版本
     * @author theworld
     * @version v1
     * @return string version - 当前系统版本 
     * @return string last_version - 最新系统版本 
     * @return string last_version_check - 最新系统版本检测结果 
     * @return int is_download - 更新包是否下载完毕:0否1是 
     * @return string license - 授权码
     * @return string service_due_time - 服务到期时间
     * @return string due_time - 授权到期时间
     * @return string system_version_type - 系统升级版本beta内测版stable正式版
     * @return string system_version_type_last - 最后一次系统升级版本beta内测版stable正式版
     * @return int expire - 是否即将到期0未到期1即将到期2已到期
     */
    public function getSystemVersion()
    {

        $lastVersion = $this->getLastVersion();
        if (isset($lastVersion['status']) && $lastVersion['status'] == 400){
            $lastVersion = configuration('system_version');
            $lastVersionCheck = 'no_response';
        }else{
            if(!is_dir($this->upload_dir)){
                mkdir($this->upload_dir);
            }
            $handler = opendir($this->upload_dir);
            while( ($filename = readdir($handler)) !== false ) {
                if ($filename == "." && $filename == "..")continue;
                if (preg_match('/'.$lastVersion.'\.zip$/i', $filename) && file_exists($this->upload_dir.$filename.'.md5'))$isDownload = 1;
            }
        }

        $expire = 0;
        if(strtotime(configuration('idcsmart_due_time'))>0){
            if((strtotime(configuration('idcsmart_due_time'))-time())>0){
                if((strtotime(configuration('idcsmart_due_time'))-time())<30*24*3600){
                    $expire = 1;
                }
            }else{
                $expire = 2;
            }
        }
        $data = [
            'version' => configuration('system_version'),
            'last_version' => $lastVersion,
            'last_version_check' => $lastVersionCheck ?? '',
            'is_download' => $isDownload ?? 0,
            'license' => !empty(configuration('system_license')) ? configuration('system_license') : '',
            'service_due_time' => configuration('idcsmart_service_due_time'),
            'due_time' => configuration('idcsmart_due_time'),
            'system_version_type' => configuration('system_version_type'),
            'system_version_type_last' => configuration('system_version_type_last'),
            'expire' => $expire,
        ];
        return ['status' => 200, 'data' => $data];
    }

    /**
     * 时间 2024-06-05
     * @title 更改系统升级版本
     * @desc 更改系统升级版本
     * @author theworld
     * @version v1
     * @param string param.system_version_type - 系统升级版本beta内测版stable正式版 required
     * @return int status - 状态码,200成功,400失败
     * @return string msg - 提示信息
     */
    public function updateSystemVersionType($param)
    {
        if(!isset($param['system_version_type']) || !in_array($param['system_version_type'], ['beta', 'stable'])){
            return ['status' => 400, 'msg' => lang('param_error')];
        }

        updateConfiguration('system_version_type', $param['system_version_type']);

        return ['status' => 200, 'msg' => lang('update_success')];
    }

    /**
     * 时间 2022-07-21
     * @title 获取更新内容
     * @desc 获取更新内容
     * @author theworld
     * @version v1
     * @return string warning - 必读内容 
     * @return string content - 更新内容 
     */
    public function getUpgradeContent()
    {
        $version = configuration('system_version');
        $last_version = $this->getHistoryVersion();
        $str = $warning = '';
        if (version_compare($last_version['last'],$version,'>=')){ //2.1.0 1.2.6
            $arr = $this->diffVersion($last_version['last'],$version);
            $arr = array_reverse($arr);
            /**
             * 增加历史更新
             */
            array_shift($arr);
            $str = file_get_contents($this->auth_url . "/upgrade/{$this->upgrade_path}/{$last_version['last']}.php");
            $warning = file_get_contents($this->auth_url . "/upgrade/{$this->upgrade_path}/{$last_version['last']}_warning.php");
            if($arr)
            {
                $str .= '<h1>历史更新</h1>';
                foreach ($arr as $v){
                    if(in_array($v, $last_version['all_version'])){
                        $str .= file_get_contents($this->auth_url . "/upgrade/{$this->upgrade_path}/{$v}.php");
                    }
                }
            }
        }
        return ['status' => 200, 'data'=>['warning' => mb_convert_encoding(iconv('utf-8', 'gbk//IGNORE', $warning), 'utf-8', 'GBK'), 'content' => mb_convert_encoding(iconv('utf-8', 'gbk//IGNORE', $str), 'utf-8', 'GBK')]];
    }

    /**
     * 时间 2022-07-21
     * @title 更新下载
     * @desc 更新下载
     * @author theworld
     * @version v1
     * @return int status - 状态码,200成功,400失败
     * @return string msg - 提示信息
     */
    public function upgradeDownload()
    {
        $autoUpdateLock = $this->manualUpdateLock();
        if ($autoUpdateLock === false) {
            return ['status' => 400, 'msg' => lang('patch_installing')];
        }
        //获取最新记录,且非空
        $res = $this->getUpgradeLog();
        if (isset($res['status']) && $res['status'] == 400){
            return ['status' => 400, 'msg' => $res['msg']];
        }
        $arr = explode(',',$res['last']);
        if (empty($arr)){
            return ['status' => 400, 'msg' => lang('get_new_version_failed')];
        }
        $lastVersion = $arr[1]; // 最新版本号
        $url = $arr[3]; // 升级包地址 .zip
        if(!version_compare($lastVersion, configuration('system_version'), '>')) {
            return ['status' => 400, 'msg' => lang('version_is_last')];
        }

        $is_download = 0;
        $handler = opendir($this->upload_dir);
        while( ($filename = readdir($handler)) !== false ) {
            if ($filename == "." && $filename == "..")continue;
            if (preg_match('/'.$lastVersion.'\.zip$/i', $filename) && file_exists($this->upload_dir.$filename.'.md5'))$is_download = 1;
        }
        if ($is_download)return ['status'=>200, 'msg'=>lang('package_has_downloaded')];

        ini_set('max_execution_time', 3600);
        cache('upgrade_system_start',time(),3600);
        session_write_close();

        $this->autoInstallPreUpgradePatches($lastVersion);

        $progress_log = [];

        // 检测根目录权限
        if (!is_readable($this->root_dir) || !$this->newIsWriteable($this->root_dir)){
            return ['status' => 400, 'msg' => lang('root_cannot_read_write')];
        }
        // 检测升级目录权限
        if (!is_readable($this->upload_dir) || !$this->newIsWriteable($this->upload_dir)){
            return['status' => 400, 'msg' => lang('upgrade_cannot_read_write')];
        }

        //2、下载更新包
        ini_set('max_execution_time', 3600);
        $downloadResult = $this->downloadZip($url);
        if ($downloadResult['status'] != 200){
            die;
        }
        $filename = $downloadResult['data'];
        //获取解压后的更新包名称
        $url = trim($url);
        $package_name = str_replace('.zip',"",basename($url));

        return ['status'=>200, 'msg'=>lang('download_sucesss')];
    }

    /**
     * 时间 2022-07-21
     * @title 获取系统最新版本
     * @desc 获取系统最新版本
     * @author theworld
     * @version v1
     * @return string - - 最新版本
     */
    private function getLastVersion()
    {
        $data = $this->getUpgradeLog();
        if (isset($data['status']) && $data['status'] == 400){
            return $data;
        }
        $arr = explode(',',$data['last']);
        return $arr[1];
    }

    /**
     * 时间 2022-07-21
     * @title 获取历史版本
     * @desc 获取历史版本
     * @author theworld
     * @version v1
     * @return string last - 最新版本
     * @return array all_version - 全部版本
     */
    private function getHistoryVersion()
    {
        $data = $this->getUpgradeLog();
        if (isset($data['status']) && $data['status'] == 400){
            return $data;
        }
        $arr = explode(',',$data['last']);
        foreach ($data['arr'] as $key => $value) {
            $value = explode(',', $value);
            $data['arr'][$key] = $value[1];
        }
        return ['last' => $arr[1], 'all_version' => $data['arr']];
    }

    /**
     * 时间 2022-07-21
     * @title 获取远程升级版本记录,换行记录,且获取最新的非空记录
     * @desc 获取远程升级版本记录,换行记录,且获取最新的非空记录
     * @author theworld
     * @version v1
     * @return int status - 状态码,200成功,400失败
     * @return string msg - 提示信息
     * @return string last - 最新版本
     * @return array arr - 全部版本
     */
    private function getUpgradeLog()
    {

        // 日志记录格式：时间,版本号,备注,更新包地址
        // 注意：换行存储
        // 20200601,1.0.0,20200601更新,http://license.soft13.idcsmart.com/upgrade/1.0.0.zip
        // 20200602,1.0.1,20200602更新,http://license.soft13.idcsmart.com/upgrade/1.0.1.zip

        //设置超时时间10s
        $timeout = [
            'http' => [
                'timeout' => 10
            ]
        ];
        $ctx = stream_context_create($timeout);
        //获取升级版本记录信息
        $handle = @fopen($this->upgrade_log, 'r',false,$ctx);
        if (!$handle){
            return ['status' => 400 , 'msg' => lang('open_remote_file_failed')];
        }
        $content = stream_get_contents($handle);
        $meta = stream_get_meta_data($handle);
        fclose($handle);
        if (!empty($meta['timed_out']) || $content === false) {
            return ['status' => 400, 'msg' => lang('open_remote_file_failed')];
        }
        $arr = explode("\n",$content);
        //过滤空值
        $fun = function ($value){
            if (empty($value)){
                return false;
            }else{
                return true;
            }
        };
        $arr = array_filter($arr,$fun);
        $this->recurseGetLastVersion($last,$arr);
        if (!$last) {
            return ['status' => 400, 'msg' => lang('get_new_version_failed')];
        }
        return ['last' => $last, 'arr' => $arr];
    }

    /**
     * 时间 2022-07-21
     * @title 获取更新下载进度
     * @desc 获取更新下载进度
     * @author theworld
     * @version v1
     * @return string data.progress - 下载百分比 
     * @return string data.moment_size - 已下载大小,MB
     * @return string data.origin_size - 文件总大小,MB
     * @return int status - 状态码,200成功,400失败
     * @return string msg - 提示信息
     */
    public function getUpgradeDownloadProgress()
    {
        $file_name = Cache::get('file_name');
        if(empty($file_name)){
            return ['status'=>400, 'msg'=>lang('upgrade_download_not_exist')];
        }
        $origin_size = Cache::get('origin_size');
        if(!file_exists($this->upload_dir . $file_name)){
            return ['status'=>400, 'msg'=>lang('upgrade_download_not_exist')];
        }
        $moment_size = filesize($this->upload_dir . $file_name);
        $moment_size = bcdiv($moment_size,1024*1024,2);

        $data['progress'] = bcmul(bcdiv($moment_size,$origin_size,4),100,2) . "%";
        $data['moment_size'] = $moment_size;
        $data['origin_size'] = $origin_size;

        return ['status'=>200, 'data'=>$data];
    }

    /**
     * 时间 2022-07-21
     * @title 获取授权信息
     * @desc 获取授权信息
     * @author theworld
     * @version v1
     * @return int status - 状态码,200成功,400失败
     * @return string msg - 提示信息
     */
    public function getAuth()
    {
        if(mt_rand(0, 100)%2==1){
            $res = get_idcsamrt_auth();
        }else{
            $res = $this->keep_pass();
        }
        if($res){
            return ['status' => 200, 'msg' => lang('get_idcsamrt_auth_success')];
        }else{
            return ['status' => 400, 'msg' => lang('get_idcsamrt_auth_failed')];
        }
    }

    /**
     * 时间 2022-07-21
     * @title 更换授权码
     * @desc 更换授权码
     * @author theworld
     * @version v1
     * @param string param.license - 授权码 required
     * @return int status - 状态码,200成功,400失败
     * @return string msg - 提示信息
     */
    public function updateLicense($param)
    {
        $oldLicense = configuration('system_license');
        updateConfiguration('system_license', $param['license']);
        if(mt_rand(0, 100)%3==1){
            $res = get_idcsamrt_auth();
        }else{
            $res = $this->keep_pass();
        }
        if($res){
            return ['status' => 200, 'msg' => lang('replace_idcsamrt_auth_success')];
        }else{
            updateConfiguration('system_license', $oldLicense);
            return ['status' => 400, 'msg' => lang('replace_idcsamrt_auth_failed')];
        }
    }

    /**
     * 时间 2022-07-21
     * @title 下载zip包
     * @desc 下载zip包
     * @author theworld
     * @version v1
     * @param string url - 下载地址
     * @return int status - 状态码,200成功,400失败
     * @return string msg - 提示信息
     */
    private function downloadZip($url)
    {
        $url = urldecode($url);
        $fname = basename($url);
        $str_name = pathinfo($fname);
        $time = date("Ymd",time());
        $file_name = $time . rand(1000,9999) . '^' . $str_name['filename'] . '.zip';
        $dir = $this->upload_dir . $file_name;
        if (!file_exists($this->upload_dir)){
            mkdir($this->upload_dir,0777,true);
        }
        if(file_exists($dir)){
            chmod($dir,0777);
        }
        
        //下载更新包
        $url = dirname($url) . '/' .$str_name['filename'] . '.zip';
        $url2 = dirname($url) . '/' .$str_name['filename'] . '.zip.md5';
        $origin_size = get_headers($url,1);
        $origin_size = $origin_size['Content-Length']??0;
        $origin_size = bcdiv($origin_size,1024*1024,2)??number_format(0,2);

        Cache::set('file_name', $file_name, 3600*24);
        Cache::set('origin_size', $origin_size, 3600*24);


        $ch = curl_init($url);
        //设置抓取的url
        $dir = $this->upload_dir . $file_name;
        $fp = fopen($dir, "wb");
        curl_setopt($ch, CURLOPT_FILE, $fp);
        curl_setopt($ch, CURLOPT_HEADER, 0);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        $content = curl_exec($ch);
        curl_close($ch);
        fclose($fp);
        $url = trim($url);
        $package_name = str_replace('.zip',"",basename($url));

        $md5 = file_get_contents($url2);
        file_put_contents($dir.'.md5', $md5);
        #保存校验版本号
        session('upgrade.system_version',$package_name);
        if ($content){
            if (file_exists($this->upload_dir . $str_name['filename'])){
                $this->deleteDir($this->upload_dir . $str_name['filename'] );
            }
            return ['status' => 200 , 'msg' => lang('download_sucesss')];
        }else{
            #清理失败文件
            $this->deleteUpgrdeFile($file_name,$package_name);
            return ['status' => 400 , 'msg' => lang('download_failed')];
        }
    }

    /**
     * 时间 2022-07-21
     * @title 清理异常文件
     * @desc 清理异常文件
     * @author theworld
     * @version v1
     * @param string file_name - 压缩包
     * @param string package_name - 解压目录
     */
    private function deleteUpgrdeFile($file_name,$package_name)
    {
        $check_version = session('upgrade.system_version');
        #无验证数据不执行，防止服务器上面数据被错误删除
        if (empty($check_version))return false;
        #删除压缩包
        if (!empty($file_name) && file_exists($this->upload_dir . $file_name) && strpos($file_name,$check_version) !== false) {
            @unlink($this->upload_dir . $file_name);
        }
        #删除解压目录
        if (!empty($package_name) && file_exists($this->upload_dir . $package_name) && strpos($package_name,$check_version) !== false) {
            chmod($this->upload_dir . $package_name, 0777);
            $this->deleteDir($this->upload_dir . $package_name);
        }
    }

    /**
     * 时间 2022-07-21
     * @title 递归删除目录
     * @desc 递归删除目录
     * @author theworld
     * @version v1
     * @param string path - 目标目录
     * @param array out - 排除目录
     */
    private function deleteDir($path,$out=[]) {

        if (is_dir($path)) {
            //扫描一个目录内的所有目录和文件并返回数组
            $dirs = scandir($path);

            foreach ($dirs as $dir) {
                if (!in_array($dir,$out)){
                    //排除目录中的当前目录(.)和上一级目录(..)
                    if ($dir != '.' && $dir != '..') {
                        //如果是目录则递归子目录，继续操作
                        $sonDir = $path.'/'.$dir;
                        if (is_dir($sonDir)) {
                            //递归删除
                            $this->deleteDir($sonDir);

                            //目录内的子目录和文件删除后删除空目录
                            @rmdir($sonDir);
                        } else {

                            //如果是文件直接删除
                            @unlink($sonDir);
                        }
                    }
                }
            }
            @rmdir($path);
        }
    }

    /**
     * 时间 2022-07-21
     * @title 递归获取最后版本
     * @desc 递归获取最后版本
     * @author theworld
     * @version v1
     * @param string last - 最新版本
     * @param array arr - 全部版本
     */
    private function recurseGetLastVersion(&$last,$arr=[])
    {
        do {
            $last = array_pop($arr);
            $row = explode(',', (string) $last);
        } while ($last !== null && ($row[2] ?? '') === 'beta_test');
        if (empty($row[1]) || !isset($row[2])) {
            $last = null;
        }
    }

    /**
     * 时间 2022-07-21
     * @title 版本对比
     * @desc 版本对比
     * @author theworld
     * @version v1
     * @param string last_version - 最新版本
     * @param array version - 全部版本
     * @return array - - 低于最新版本的版本
     */
    private function diffVersion($last_version,$version)
    {
        $a = explode('.',$last_version);
        $b = explode('.',$version);
        $arr = [];
        $num1 = $a[0] * 100 + $a[1] * 10 + $a[2];
        $num2 = $b[0] * 100 + $b[1] * 10 + $b[2];
        while ($num1 >= $num2){
            $hundred = floor($num2/100);
            $ten = floor(($num2-100*$hundred)/10);
            $unit = floor($num2-100*$hundred-10 * $ten);
            $version = $hundred . '.' . $ten . '.' . $unit;
            $arr[] = $version;
            $num2++;
        }
        return $arr;
    }

    /**
     * 时间 2022-07-21
     * @title 检查目录/文件是否可写
     * @desc 检查目录/文件是否可写
     * @author theworld
     * @version v1
     * @param string file - 目录/文件
     * @return bool
     */
    private function newIsWriteable($file) {
        if (is_dir($file)){
            $dir = $file;
            if ($fp = @fopen("$dir/test.txt", 'w')) {
                @fclose($fp);
                @unlink("$dir/test.txt");
                $writeable = true;
            } else {
                $writeable = false;
            }
        } else {
            if ($fp = @fopen($file, 'a+')) {
                @fclose($fp);
                $writeable = true;
            } else {
                $writeable = false;
            }
        }

        return $writeable;
    }

    public function upgradeData()
    {
        $systemVersion = configuration('system_version');

        $file_name = IDCSMART_ROOT . "/public/upgrade/upgrade.log";
        $content = file_get_contents(IDCSMART_ROOT . '/public/upgrade/upgrade.log');
        $upgradeVersion = explode("\n", $content);
        foreach ($upgradeVersion as $key => $value) {
            $value = explode(',', $value);
            $upgradeVersion[$key] = $value[1];
        }
        foreach ($upgradeVersion as $value) {
            if(version_compare($systemVersion, $value, '<') && file_exists(IDCSMART_ROOT.'app/upgrade/'.$value.'.php')){
                require_once IDCSMART_ROOT.'app/upgrade/'.$value.'.php';
            }
        }
    }

    private function keep_pass()
    {
        $host = 'license.soft13.idcsmart.com'; // HTTPS服务器地址  
        $port = 443; // HTTPS端口  
        $path = '/app/api/auth_rc'; // 请求路径

        $license = configuration('system_license');//系统授权码
        if(empty($license)){
            return false;
        }
        if(!empty($_SERVER) && isset($_SERVER['SERVER_ADDR']) && !empty($_SERVER['SERVER_ADDR']) && isset($_SERVER['HTTP_HOST']) && !empty($_SERVER['HTTP_HOST'])){
            
        }else{
            return false;
        }
        $ip = $_SERVER['SERVER_ADDR'];//服务器地址
        $arr = parse_url($_SERVER['HTTP_HOST']);
        $domain = isset($arr['host'])? ($arr['host'].(isset($arr['port']) ? (':'.$arr['port']) : '')) :$arr['path'];
        $type = 'finance';
        
        $version = configuration('system_version');//系统当前版本
        $data = [
            'ip' => $ip,
            'domain' => $domain,
            'type' => $type,
            'license' => $license,
            'install_version' => $version,
            'request_time' => time(),
        ];
        $post_data = http_build_query($data);

        $method = 'POST';  
        $headers = [  
            "Host: $host",  
            "Content-Type: application/x-www-form-urlencoded",  
            "Content-Length: " . strlen($post_data),  
            "Connection: close",  
        ];
          
        // 创建socket连接到HTTPS服务器  
        $socket = stream_socket_client("ssl://$host:$port", $errno, $errstr, 30, STREAM_CLIENT_CONNECT, stream_context_create([  
            'ssl' => [  
                'verify_peer' => true,  
                'verify_peer_name' => true,  
                'allow_self_signed' => true,  
            ],  
        ]));  
          
        if (!$socket) {  
            return false; 
        } else {  
            // 发送HTTP请求  
            $request = "$method $path HTTP/1.1\r\n";  
            foreach ($headers as $header) {  
                $request .= "$header\r\n";  
            }  
            $request .= "\r\n$post_data";  
          
            fwrite($socket, $request);  
          
            // 读取响应  
            $response = '';  
            while (!feof($socket)) {  
                $response .= fgets($socket, 1024);  
            }  
          
            fclose($socket);  
          
            // 解析响应  
            list($headers, $body) = explode("\r\n\r\n", $response, 2);  
          
            $body = explode("\r\n", $body);
            foreach ($body as $key => $value) {
                if($key%2==0){
                    unset($body[$key]);
                }
            }
            $body = implode('', array_values($body));

            $result = json_decode($body, true);

            if(isset($result['status']) && $result['status']==200){
                $ConfigurationModel = new \app\common\model\ConfigurationModel();
                $ConfigurationModel->saveConfiguration(['setting' => 'idcsmartauthinfo', 'value' => $result['data']]);
                $ConfigurationModel->saveConfiguration(['setting' => 'idcsmart_service_due_time', 'value' => $result['due_time']]);
                $ConfigurationModel->saveConfiguration(['setting' => 'idcsmart_due_time', 'value' => $result['auth_due_time']]);
                return true;
            }else if(isset($result['status'])){
                $ConfigurationModel = new \app\common\model\ConfigurationModel();
                $ConfigurationModel->saveConfiguration(['setting' => 'idcsmartauthinfo', 'value' => '']);
                return false;
            }else{
                return false;
            } 
        }
    }

    /**
     * @title 系统升级前自动安装前置补丁
     * @desc 在下载升级包前，将适用于当前主版本且未安装的补丁按序安装
     *       失败不中断流程，结果记录到活动日志
     * @param string $targetVersion 目标升级版本号
     */
    private function autoInstallPreUpgradePatches($targetVersion)
    {
        $currentVersion = configuration('system_version');
        return $this->autoInstallPatchesForVersion($currentVersion, $targetVersion, 'pre');
    }

    /**
     * @title 系统升级完成后自动安装目标版本补丁
     * @desc 在升级完成后，将适用于目标主版本且未安装的补丁按序安装
     *       失败不中断流程，结果记录到活动日志
     * @param string $targetVersion 目标升级版本号
     */
    public function autoInstallTargetVersionPatches($targetVersion)
    {
        return $this->autoInstallPatchesForVersion($targetVersion, $targetVersion, 'post');
    }

    /**
     * @title 自动安装指定主版本的未安装补丁
     * @param string $version 补丁适用的主版本
     * @param string $logTarget 日志中展示的目标版本
     * @param string $scene pre升级前 post升级后
     * @return array
     */
    private function autoInstallPatchesForVersion($version, $logTarget, $scene)
    {
        $isPre = $scene === 'pre';
        $skipLang = $isPre ? 'pre_upgrade_patch_skip' : 'post_upgrade_patch_skip';
        $startLang = $isPre ? 'pre_upgrade_patch_start' : 'post_upgrade_patch_start';
        $successLang = $isPre ? 'pre_upgrade_patch_success' : 'post_upgrade_patch_success';
        $failLang = $isPre ? 'pre_upgrade_patch_fail' : 'post_upgrade_patch_fail';
        $summaryLang = $isPre ? 'pre_upgrade_patch_summary' : 'post_upgrade_patch_summary';

        try {
            $patchData = $this->getPatchVersion();
            if (!isset($patchData['status']) || $patchData['status'] != 200) {
                $msg = isset($patchData['msg']) ? $patchData['msg'] : 'get patch list failed';
                active_log(lang($skipLang, ['{msg}' => $msg]), 'system', 0);
                return ['status' => 400, 'msg' => $msg, 'success_count' => 0, 'fail_count' => 0];
            }
            $allPatches = $patchData['data']['all_patches'] ?? [];
            $pending = $this->getPendingPatchesForVersion($allPatches, $version);
            if (empty($pending)) {
                return ['status' => 200, 'msg' => '', 'success_count' => 0, 'fail_count' => 0];
            }
            active_log(lang($startLang, ['{target}' => $logTarget, '{count}' => count($pending)]), 'system', 0);
            $successCount = 0;
            $failCount    = 0;
            $failedPatch  = '';
            $failedMsg    = '';
            foreach ($pending as $patch) {
                $patchVersion = $patch['patch_version'];
                try {
                    $result = $this->upgradePatch(['patch_version' => $patchVersion]);
                    if (isset($result['status']) && $result['status'] == 200) {
                        $successCount++;
                        active_log(lang($successLang, ['{patch}' => $patchVersion]), 'system', 0);
                    } else {
                        $failCount++;
                        $failedPatch = $patchVersion;
                        $failedMsg = isset($result['msg']) ? $result['msg'] : '';
                        active_log(lang($failLang, ['{patch}' => $patchVersion, '{msg}' => $failedMsg]), 'system', 0);
                        break;
                    }
                } catch (\Exception $e) {
                    $failCount++;
                    $failedPatch = $patchVersion;
                    $failedMsg = $e->getMessage();
                    active_log(lang($failLang, ['{patch}' => $patchVersion, '{msg}' => $failedMsg]), 'system', 0);
                    break;
                }
            }
            active_log(lang($summaryLang, ['{success}' => $successCount, '{fail}' => $failCount]), 'system', 0);
            return [
                'status'        => $failCount > 0 ? 400 : 200,
                'msg'           => $failedMsg,
                'success_count' => $successCount,
                'fail_count'    => $failCount,
                'failed_patch'  => $failedPatch,
            ];
        } catch (\Exception $e) {
            active_log(lang($skipLang, ['{msg}' => $e->getMessage()]), 'system', 0);
            return ['status' => 400, 'msg' => $e->getMessage(), 'success_count' => 0, 'fail_count' => 0];
        }
    }

    /**
     * 时间 2024-06-01
     * @title 获取补丁版本信息
     * @desc 获取当前补丁版本及可用补丁列表
     * @author theworld
     * @version v1
     * @return int status - 状态码,200成功,400失败
     * @return string data.current_version - 当前主版本号
     * @return string data.current_patch - 当前已安装的最新补丁号
     * @return array data.installed_patches - 已安装补丁列表
     * @return array data.available_patches - 可用补丁列表
     */
    public function getPatchVersion()
    {
        $patchLog = $this->getPatchLog();
        if (isset($patchLog['status']) && $patchLog['status'] == 400) {
            return ['status' => 400, 'msg' => $patchLog['msg']];
        }

        $currentVersion = configuration('system_version');
        $installedHistory = json_decode(configuration('system_patch_history') ?: '[]', true);
        if (!is_array($installedHistory)) {
            $installedHistory = [];
        }
        $currentPatch = configuration('system_patch_version') ?: '';

        $availablePatches = [];
        $pendingPatches = [];
        $allPatches = [];
        foreach ($patchLog['list'] as $patch) {
            $patchVersion = $patch['patch_version'];
            $isInstalled = in_array($patchVersion, $installedHistory) ? 1 : 0;
            $allPatches[] = [
                'patch_version'    => $patchVersion,
                'description'      => $patch['description'],
                'date'             => $patch['date'],
                'base_version_min' => $patch['base_version_min'],
                'base_version_max' => $patch['base_version_max'],
                'is_installed'     => $isInstalled,
            ];
            if (!$this->isPatchApplicable($patch, $currentVersion)) {
                continue;
            }
            $availablePatch = [
                'patch_version'    => $patchVersion,
                'description'      => $patch['description'],
                'date'             => $patch['date'],
                'base_version_min' => $patch['base_version_min'],
                'base_version_max' => $patch['base_version_max'],
                'is_installed'     => $isInstalled,
            ];
            $availablePatches[] = $availablePatch;
            if (!$isInstalled) {
                $pendingPatches[] = $availablePatch;
            }
        }

        $this->sortPatchList($availablePatches);
        $this->sortPatchList($pendingPatches);
        $this->sortPatchList($allPatches);

        return [
            'status' => 200,
            'data'   => [
                'current_version'   => $currentVersion,
                'current_patch'     => $currentPatch,
                'installed_patches' => $installedHistory,
                'available_patches' => $availablePatches,
                'pending_patches'   => $pendingPatches,
                'pending_count'     => count($pendingPatches),
                'has_pending_patch' => empty($pendingPatches) ? 0 : 1,
                'all_patches'       => array_reverse($allPatches),
            ]
        ];
    }

    /**
     * 时间 2024-06-01
     * @title 获取补丁更新内容
     * @desc 从授权服务器拉取指定补丁的更新说明
     * @author theworld
     * @version v1
     * @param array param.patch_version - 补丁版本号 required
     * @return int status - 状态码,200成功,400失败
     * @return string data.content - 更新内容
     */
    public function getPatchContent($param)
    {
        if (empty($param['patch_version'])) {
            return ['status' => 400, 'msg' => lang('param_error')];
        }
        $patchVersion = $param['patch_version'];
        if (!preg_match('/^patch-[\d.]+-\d+$/', $patchVersion)) {
            return ['status' => 400, 'msg' => lang('param_error')];
        }
        $url      = $this->auth_url . "/app/api/patch/info?patch_version={$patchVersion}&path={$this->patch_path}&type=v10";
        $response = @file_get_contents($url);
        if ($response === false) {
            return ['status' => 400, 'msg' => lang('open_remote_file_failed')];
        }
        $result = json_decode($response, true);
        if (empty($result) || $result['status'] != 200) {
            return ['status' => 400, 'msg' => lang('get_new_version_failed')];
        }
        return ['status' => 200, 'data' => ['content' => $result['data']['content'] ?? '']];
    }

    /**
     * 时间 2024-06-01
     * @title 补丁升级
     * @desc 下载补丁包，解压后直接覆盖文件，并执行数据库迁移（如有）
     * @author theworld
     * @version v1
     * @param array param.patch_version - 补丁版本号 required
     * @return int status - 状态码,200成功,400失败
     * @return string msg - 提示信息
     */
    public function upgradePatch($param, $forceInstall = false)
    {
        $autoUpdateLock = $this->manualUpdateLock();
        if ($autoUpdateLock === false) {
            return ['status' => 400, 'msg' => lang('patch_installing')];
        }
        if (empty($param['patch_version'])) {
            return ['status' => 400, 'msg' => lang('param_error')];
        }
        $patchVersion = $param['patch_version'];
        if (!preg_match('/^patch-[\d.]+-\d+$/', $patchVersion)) {
            return ['status' => 400, 'msg' => lang('param_error')];
        }

        $lockDir = IDCSMART_ROOT . 'runtime/';
        if (!is_dir($lockDir) && !mkdir($lockDir, 0755, true) && !is_dir($lockDir)) {
            return ['status' => 400, 'msg' => lang('upgrade_cannot_read_write')];
        }
        $lockHandle = @fopen($lockDir . 'patch_upgrade.lock', 'c');
        if (empty($lockHandle)) {
            return ['status' => 400, 'msg' => lang('upgrade_cannot_read_write')];
        }
        if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
            fclose($lockHandle);
            return ['status' => 400, 'msg' => lang('patch_installing')];
        }

        try {
            $installedHistory = json_decode(configuration('system_patch_history') ?: '[]', true);
            if (!is_array($installedHistory)) {
                $installedHistory = [];
            }
            if (in_array($patchVersion, $installedHistory)) {
                return ['status' => 400, 'msg' => lang('patch_already_installed')];
            }

            // 获取远程补丁清单，找到下载地址
            $patchLog = $this->getPatchLog();
            if (isset($patchLog['status']) && $patchLog['status'] == 400) {
                return ['status' => 400, 'msg' => $patchLog['msg']];
            }
            $patchInfo = null;
            foreach ($patchLog['list'] as $p) {
                if ($p['patch_version'] === $patchVersion) {
                    $patchInfo = $p;
                    break;
                }
            }
            if (!$patchInfo) {
                return ['status' => 400, 'msg' => lang('get_new_version_failed')];
            }

            // 准备临时目录
            if (!is_dir($this->patch_dir)) {
                mkdir($this->patch_dir, 0755, true);
            }
            if (!$this->newIsWriteable($this->patch_dir)) {
                return ['status' => 400, 'msg' => lang('upgrade_cannot_read_write')];
            }

            ini_set('max_execution_time', 3600);
            session_write_close();

            // 下载补丁包到临时文件
            $url = trim($patchInfo['url']);
            if (PHP_SAPI === 'cli' && !self::isAutomaticPackageUrl($url)) {
                return ['status' => 400, 'msg' => lang('download_failed')];
            }
            $md5Url = $url . '.md5';
            $zipPath = $this->patch_dir . $patchVersion . '.zip';

            $ch = curl_init($url);
            $fp = fopen($zipPath, 'wb');
            curl_setopt($ch, CURLOPT_FILE, $fp);
            curl_setopt($ch, CURLOPT_HEADER, 0);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
            curl_setopt($ch, CURLOPT_TIMEOUT, 300);
            curl_setopt($ch, CURLOPT_FAILONERROR, true);
            $downloadOk = curl_exec($ch);
            curl_close($ch);
            fclose($fp);

            if (!$downloadOk) {
                @unlink($zipPath);
                return ['status' => 400, 'msg' => lang('download_failed')];
            }

            // MD5完整性校验
            $md5Content = @file_get_contents($md5Url, false, stream_context_create([
                'http' => ['timeout' => 15, 'follow_location' => PHP_SAPI === 'cli' ? 0 : 1],
            ]));
            if (PHP_SAPI === 'cli' && !preg_match('/^[a-f0-9]{32}$/iD', trim((string) $md5Content))) {
                @unlink($zipPath);
                return ['status' => 400, 'msg' => lang('download_failed')];
            }
            if ($md5Content !== false) {
                $expectedMd5 = strtolower(trim($md5Content));
                if (!empty($expectedMd5) && $expectedMd5 !== md5_file($zipPath)) {
                    @unlink($zipPath);
                    return ['status' => 400, 'msg' => lang('download_failed')];
                }
            }

            // 解压补丁包
            $extractDir = $this->patch_dir;
            if (!is_dir($extractDir)) {
                mkdir($extractDir, 0755, true);
            }
            $zip = new \ZipArchive();
            if ($zip->open($zipPath) !== true) {
                @unlink($zipPath);
                return ['status' => 400, 'msg' => lang('patch_extract_failed')];
            }
            $zip->close();
            $safeResult = idcsmart_safe_unzip($zipPath, $extractDir);
            if ($safeResult['status'] != 200) {
                @unlink($zipPath);
                return ['status' => 400, 'msg' => lang('patch_extract_failed')];
            }
            @unlink($zipPath); // 解压完成后立即删除临时zip

            // 解析补丁元数据
            $metaFile = $extractDir . $patchVersion . '/patch_meta.json';
            if (!file_exists($metaFile)) {
                $this->cleanPatchExtractDir($extractDir);
                return ['status' => 400, 'msg' => lang('patch_meta_not_found')];
            }
            $meta = json_decode(file_get_contents($metaFile), true);
            if (empty($meta)) {
                $this->cleanPatchExtractDir($extractDir);
                return ['status' => 400, 'msg' => lang('patch_meta_invalid')];
            }

            // 验证版本适用性（forceInstall 仅保留给已有内部调用）
            $currentVersion = configuration('system_version');
            if (!$forceInstall && (
                version_compare($currentVersion, $meta['base_version_min'], '<') ||
                version_compare($currentVersion, $meta['base_version_max'], '>')
            )) {
                $this->cleanPatchExtractDir($extractDir);
                return ['status' => 400, 'msg' => lang('patch_version_not_match')];
            }

            // 验证前置补丁
            if (!empty($meta['required_patch']) && !in_array($meta['required_patch'], $installedHistory)) {
                $this->cleanPatchExtractDir($extractDir);
                return ['status' => 400, 'msg' => lang('patch_required_not_installed') . '：' . $meta['required_patch']];
            }

            // 覆盖文件（递归扫描 files/ 目录，路径校验在内部执行）
            $applyResult = $this->applyPatchFiles($extractDir . $patchVersion);
            if ($applyResult !== true) {
                $this->cleanPatchExtractDir($extractDir);
                return ['status' => 400, 'msg' => $applyResult];
            }

            // 执行数据库迁移（约定路径存在即执行）
            $migrationFile = $extractDir . $patchVersion . '/upgrade/' . $patchVersion . '.php';
            if (file_exists($migrationFile)) {
                require_once $migrationFile;
            }

            // 清理临时目录
            $this->cleanPatchExtractDir($extractDir);

            // 更新安装历史
            $this->updatePatchHistory($patchVersion, true);

            return ['status' => 200, 'msg' => lang('patch_upgrade_success')];
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    public static function isAutomaticPackageUrl($url)
    {
        return is_string($url) && preg_match('~^https://(?:[a-z0-9-]+\.)*idcsmart\.com/[^\s?#\\\\]+$~iD', $url) === 1;
    }

    // The caller keeps the shared handle alive, including nested pre/post-upgrade patches.
    private function manualUpdateLock()
    {
        $path = IDCSMART_ROOT . 'runtime/auto_update.lock';
        if (PHP_SAPI === 'cli' || !is_file($path)) {
            return null;
        }
        $handle = @fopen($path, 'r');
        return $handle && flock($handle, LOCK_SH | LOCK_NB) ? $handle : false;
    }

    /**
     * 时间 2024-06-01
     * @title 获取远程补丁清单
     * @desc 格式：时间,补丁版本号,描述,下载URL,最低适用主版本,最高适用主版本
     * @author theworld
     * @version v1
     * @return int status - 状态码,200成功,400失败
     * @return array list - 补丁列表
     */
    private function getPatchLog()
    {
        $timeout = ['http' => ['timeout' => 10, 'follow_location' => PHP_SAPI === 'cli' ? 0 : 1]];
        $ctx = stream_context_create($timeout);
        $handle = @fopen($this->patch_log, 'r', false, $ctx);
        if (!$handle) {
            return ['status' => 400, 'msg' => lang('open_remote_file_failed')];
        }
        $content = stream_get_contents($handle);
        $meta = stream_get_meta_data($handle);
        fclose($handle);
        $data = json_decode($content,true);
        if (!empty($meta['timed_out']) || (isset($data['status']) && $data['status'] != 200)
            || !is_array($data['data'] ?? null)) {
            return ['status' => 400, 'msg' => lang('get_new_version_failed')];
        }
        foreach ($data['data'] as $patch) {
            if (!isset($patch['patch_version'], $patch['base_version_min'], $patch['base_version_max'], $patch['url'])) {
                return ['status' => 400, 'msg' => lang('get_new_version_failed')];
            }
        }
        return ['status' => 200, 'list' => $data['data']];
    }

    /**
     * 时间 2024-06-01
     * @title 检查补丁是否适用当前主版本
     * @author theworld
     * @version v1
     * @param array patch - 补丁信息
     * @param string currentVersion - 当前主版本号
     * @return bool
     */
    private function isPatchApplicable($patch, $currentVersion)
    {
        return version_compare($currentVersion, $patch['base_version_min'], '>=')
            && version_compare($currentVersion, $patch['base_version_max'], '<=');
    }

    /**
     * @title 获取适用于指定主版本的未安装补丁
     * @param array $patches 补丁列表
     * @param string $version 主版本号
     * @return array
     */
    private function getPendingPatchesForVersion($patches, $version)
    {
        $pending = [];
        foreach ($patches as $patch) {
            if (!empty($patch['is_installed'])) {
                continue;
            }
            if ($this->isPatchApplicable($patch, $version)) {
                $pending[] = $patch;
            }
        }
        $this->sortPatchList($pending);
        return $pending;
    }

    /**
     * @title 按补丁版本自然顺序排序
     * @param array $patches 补丁列表
     * @return void
     */
    private function sortPatchList(&$patches)
    {
        usort($patches, function ($a, $b) {
            return strnatcasecmp($a['patch_version'], $b['patch_version']);
        });
    }

    /**
     * 时间 2024-06-01
     * @title 验证补丁文件路径安全性
     * @desc 防止绝对路径和路径穿越攻击
     * @author theworld
     * @version v1
     * @param string path - 文件路径
     * @return bool
     */
    private function validatePatchPath($path)
    {
        if (strpos($path, '/') === 0 || strpos($path, '\\') === 0) {
            return false;
        }
        if (strpos($path, '..') !== false) {
            return false;
        }
        $realRoot = realpath($this->root_dir);
        if ($realRoot === false) {
            return false;
        }
        $dir = dirname($this->root_dir . $path);
        $realDir = realpath($dir);
        if ($realDir !== false && strpos($realDir, $realRoot) !== 0) {
            return false;
        }
        return true;
    }

    /**
     * 时间 2024-06-01
     * @title 应用补丁文件
     * @desc 递归扫描解压目录中的 files/ 子目录，路径安全校验后覆盖到站点根目录
     * @author theworld
     * @version v1
     * @param string extractDir - 解压目录
     * @return true|string - 成功返回true，失败返回错误信息
     */
    private function applyPatchFiles($extractDir)
    {
        $filesDir = rtrim(str_replace('\\', '/', $extractDir . '/files/'), '/') . '/';
        if (!is_dir($filesDir)) {
            return true;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($filesDir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );

        foreach ($iterator as $file) {
            $srcPath = str_replace('\\', '/', $file->getPathname());
            $relativePath = substr($srcPath, strlen($filesDir));

            $adminApplication = defined('DIR_ADMIN') ? DIR_ADMIN : 'admin';
            if ($adminApplication != 'admin' && strpos($relativePath, 'public/admin/') === 0) {
                $relativePath = str_replace(
                    'public/admin/',
                    'public/' . $adminApplication . '/',
                    $relativePath
                );
            }

            if (!$this->validatePatchPath($relativePath)) {
                return lang('patch_file_path_invalid') . ': ' . $relativePath;
            }

            $dstPath = $this->root_dir . $relativePath;
            $dstDir = dirname($dstPath);
            if (!is_dir($dstDir)) {
                mkdir($dstDir, 0755, true);
            }

            if (!copy($srcPath, $dstPath)) {
                return lang('patch_file_copy_failed') . ': ' . $relativePath;
            }
        }
        return true;
    }

    /**
     * 时间 2024-06-01
     * @title 更新补丁安装历史记录
     * @author theworld
     * @version v1
     * @param string patchVersion - 补丁版本号
     * @param bool install - true安装 false回滚
     */
    private function updatePatchHistory($patchVersion, $install)
    {
        $history = json_decode(configuration('system_patch_history') ?: '[]', true);
        if (!is_array($history)) {
            $history = [];
        }
        if ($install) {
            if (!in_array($patchVersion, $history)) {
                $history[] = $patchVersion;
            }
            updateConfiguration('system_patch_version', $patchVersion);
        }
        updateConfiguration('system_patch_history', json_encode($history));
    }

    /**
     * 时间 2024-06-01
     * @title 清理补丁临时解压目录
     * @author theworld
     * @version v1
     * @param string dir - 目标目录
     */
    private function cleanPatchExtractDir($dir)
    {
        if (is_dir($dir)) {
            $this->deleteDir($dir);
        }
    }
}
