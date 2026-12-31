<?php
namespace addon\auto_update\controller;

use addon\auto_update\logic\UpdateService;
use app\admin\model\AuthRuleModel;
use app\event\controller\PluginAdminBaseController;

class AdminIndexController extends PluginAdminBaseController
{
    private $rules;

    public function status()
    {
        return $this->executeAction(__FUNCTION__, 'GET');
    }

    public function check()
    {
        return $this->executeAction(__FUNCTION__, 'POST');
    }

    public function settings()
    {
        return $this->executeAction(__FUNCTION__, 'PUT');
    }

    private function executeAction($action, $method)
    {
        $admin = get_admin_id();
        if (!$admin || $this->request->method() !== $method || !$this->allowed($admin, $action)) {
            return json(['status' => 403, 'msg' => lang('permission_denied')]);
        }
        try {
            $service = new UpdateService();
            if ($action === 'check') {
                $service->run($admin);
            } elseif ($action === 'settings') {
                $service->configure($this->request->put(), $admin, $_SERVER['SERVER_ADDR'] ?? '');
            }
            $data = $service->status();
            $data['can_manage'] = $this->allowed($admin, 'settings');
            $data['can_check'] = $this->allowed($admin, 'check');
            return json(['status' => 200, 'data' => $data]);
        } catch (\DomainException $e) {
            return json(['status' => 400, 'msg' => $e->getMessage()]);
        } catch (\Throwable $e) {
            return json(['status' => 400, 'msg' => '自动更新服务异常，请检查插件数据表和运行目录权限。']);
        }
    }

    private function allowed($admin, $action)
    {
        if ($admin === 1) {
            return true;
        }
        if ($this->rules === null) {
            $this->rules = (new AuthRuleModel())->getAdminAuthRule($admin);
        }
        $required = [self::class . '::status', self::class . '::' . $action];
        if ($action === 'settings') {
            $required[] = 'app\admin\controller\UpgradeSystemController::upgradeDownload';
            $required[] = 'app\admin\controller\UpgradeSystemController::patchUpgrade';
        }
        return !array_diff($required, $this->rules);
    }
}
