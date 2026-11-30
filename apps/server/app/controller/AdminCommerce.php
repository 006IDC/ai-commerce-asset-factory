<?php

declare(strict_types=1);

namespace app\controller;

use app\BaseController;
use app\service\commerce\CommercePlatformConfiguration;
use app\service\commerce\CommerceWorkspaceReadModel;
use think\Response;
use think\facade\Db;
use think\facade\Session;
use Throwable;

final class AdminCommerce extends BaseController
{
    public function index(
        CommerceWorkspaceReadModel $readModel,
        CommercePlatformConfiguration $configuration,
    ): Response {
        $admin = Db::name('admin_users')->where('id', (int) Session::get('admin_user_id'))->find();
        $moduleReady = true;
        $moduleMessage = '';
        try {
            $commerce = $readModel->adminDashboard();
        } catch (Throwable) {
            $moduleReady = false;
            $moduleMessage = '抖店经营数据表尚未完成升级，当前页面仅能显示外部配置状态。';
            $commerce = [
                'configuration' => $configuration->status(),
                'counts' => [],
                'configuration_items' => [],
                'connections' => [],
                'sync_runs' => [],
                'selection_runs' => [],
                'publications' => [],
            ];
        }

        return $this->render('admin/commerce', compact('admin', 'commerce', 'moduleReady', 'moduleMessage') + [
            'pageTitle' => '抖店经营',
        ]);
    }
}
