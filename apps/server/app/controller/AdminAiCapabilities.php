<?php

declare(strict_types=1);

namespace app\controller;

use app\BaseController;
use app\service\AiCapability;
use app\service\AiCapabilityAssignmentService;
use app\service\AiModelCatalogService;
use app\service\Sub2ApiModelSyncService;
use app\support\Audit;
use app\support\Web;
use think\Response;
use think\facade\Db;
use think\facade\Session;
use Throwable;

final class AdminAiCapabilities extends BaseController
{
    public function settings(
        AiModelCatalogService $catalog,
        AiCapabilityAssignmentService $assignments,
        Sub2ApiModelSyncService $sync
    ): Response {
        $admin = $this->admin();
        $tab = trim((string) $this->request->get('tab', 'models'));
        $tab = in_array($tab, ['models', 'pool', 'functions'], true) ? $tab : 'models';
        $selectedCapability = trim((string) $this->request->get('capability', ''));
        if (!AiCapability::exists($selectedCapability)) {
            $selectedCapability = (string) (array_key_first(AiCapability::definitions()) ?? '');
        }
        return $this->render('admin/ai_settings', [
            'admin' => $admin,
            'tab' => $tab,
            'selectedCapability' => $selectedCapability,
            'catalogData' => $catalog->dashboard(),
            'assignmentData' => $assignments->dashboard(),
            'lastSuccessfulSync' => $sync->lastSuccessfulBatch(),
            'pageTitle' => '模型与价格',
        ]);
    }

    public function model(int $id, AiModelCatalogService $catalog): Response
    {
        $admin = $this->admin();
        $model = $catalog->model($id);
        if (!$model) {
            return Web::redirect('/admin/ai-settings?tab=models', '模型不存在。', 'error');
        }
        return $this->render('admin/ai_model_detail', compact('admin', 'model') + [
            'definitions' => AiCapability::definitions(),
            'pageTitle' => (string) $model['display_name'],
        ]);
    }

    public function sync(Sub2ApiModelSyncService $sync): Response
    {
        $admin = $this->admin();
        try {
            $result = $sync->sync((int) $admin['id']);
            Audit::log('admin', (int) $admin['id'], 'ai_catalog.sync', 'ai_model_sync_batch', (int) $result['batch_id'], $this->request->ip(), [
                'discovered_count' => count((array) $result['discovered_aliases']),
                'new_count' => count((array) $result['new_aliases']),
                'missing_count' => count((array) $result['missing_aliases']),
                'sensitive_fields_copied' => false,
            ]);
            return Web::redirect('/admin/ai-settings?tab=models', '模型目录已同步；同步不会自动开放模型。');
        } catch (Throwable $exception) {
            return Web::redirect('/admin/ai-settings?tab=models', $exception->getMessage(), 'error');
        }
    }

    public function updateModel(int $id, AiModelCatalogService $catalog): Response
    {
        $admin = $this->admin();
        try {
            $catalog->update($id, (array) $this->request->post(), (int) $admin['id']);
            return Web::redirect('/admin/ai-models/' . $id, '模型业务信息已保存。');
        } catch (Throwable $exception) {
            return Web::redirect('/admin/ai-models/' . $id, $exception->getMessage(), 'error');
        }
    }

    public function archiveModel(int $id, AiModelCatalogService $catalog): Response
    {
        $admin = $this->admin();
        try {
            $catalog->archive($id, (int) $admin['id']);
            return Web::redirect('/admin/ai-settings?tab=models', '模型已归档，历史任务与账务记录保留。');
        } catch (Throwable $exception) {
            return Web::redirect('/admin/ai-models/' . $id, $exception->getMessage(), 'error');
        }
    }

    public function saveAssignments(AiCapabilityAssignmentService $assignments): Response
    {
        $admin = $this->admin();
        $returnCapability = trim((string) $this->request->post('return_capability', ''));
        $returnUrl = '/admin/ai-settings?tab=functions'
            . (AiCapability::exists($returnCapability) ? '&capability=' . rawurlencode($returnCapability) : '');
        try {
            $assignments->saveRoutes((array) $this->request->post('routes', []), (int) $admin['id']);
            return Web::redirect($returnUrl, '功能分配已保存。');
        } catch (Throwable $exception) {
            return Web::redirect($returnUrl, $exception->getMessage(), 'error');
        }
    }

    public function savePrices(AiCapabilityAssignmentService $assignments): Response
    {
        $admin = $this->admin();
        $returnCapability = trim((string) $this->request->post('return_capability', ''));
        $returnUrl = '/admin/ai-settings?tab=functions'
            . (AiCapability::exists($returnCapability) ? '&capability=' . rawurlencode($returnCapability) : '');
        try {
            $updated = $assignments->savePrices((array) $this->request->post('prices', []));
            return Web::redirect($returnUrl, "价格已保存，共处理 {$updated} 项。");
        } catch (Throwable $exception) {
            return Web::redirect($returnUrl, $exception->getMessage(), 'error');
        }
    }

    private function admin(): array
    {
        return Db::name('admin_users')->where('id', (int) Session::get('admin_user_id'))->find();
    }
}
