<?php

declare(strict_types=1);

namespace app\controller;

use app\BaseController;
use app\service\AdminPromptManagementService;
use app\service\PromptTemplateService;
use app\support\Audit;
use app\support\Web;
use think\Response;
use think\facade\Db;
use think\facade\Session;
use Throwable;

final class AdminPrompts extends BaseController
{
    public function index(AdminPromptManagementService $management): Response
    {
        $admin = $this->admin();
        $data = $management->dashboard();
        $productCode = trim((string) $this->request->get('product', '')) ?: 'listing_bundle';
        try {
            $business = $management->business($productCode, max(0, (int) $this->request->get('template', 0)));
        } catch (Throwable) {
            return Response::create('/admin/prompts?product=listing_bundle', 'redirect');
        }
        return $this->render('admin/prompt_business', compact('admin', 'business', 'data') + [
            'pageTitle' => '提示词管理 · ' . (string) $business['product']['display_name'],
        ]);
    }

    public function saveCore(string $code, int $id, AdminPromptManagementService $management): Response
    {
        $admin = $this->admin();
        try {
            $prompt = $management->corePrompt($code, $id);
            $content = trim((string) $this->request->post('content', ''));
            if (mb_strlen($content) < 20 || mb_strlen($content) > 20000) {
                throw new \RuntimeException('提示词模板应为 20 到 20000 个字符。');
            }
            Db::name('prompt_templates')->where('id', $id)->update([
                'content' => $content, 'status' => 'active', 'is_default' => 1,
                'is_customized' => (int) ($prompt['is_system'] ?? 0) === 1 ? 1 : (int) ($prompt['is_customized'] ?? 0),
                'updated_by_admin_id' => (int) $admin['id'], 'updated_at' => Web::now(),
            ]);
            Audit::log('admin', (int) $admin['id'], 'prompt_template.update', 'prompt_template', $id, $this->request->ip(), [
                'product_code' => $code, 'content_hash' => hash('sha256', $content),
            ]);
            return Web::redirect('/admin/prompts?product=' . rawurlencode($code) . '&template=' . $id, '提示词模板已保存，后续新任务立即读取。');
        } catch (Throwable $exception) {
            return Web::redirect('/admin/prompts?product=' . rawurlencode($code) . '&template=' . $id, $exception->getMessage(), 'error');
        }
    }

    public function restore(int $id, PromptTemplateService $prompts, AdminPromptManagementService $management): Response
    {
        $admin = $this->admin();
        $template = Db::name('prompt_templates')->where('id', $id)->where('is_system', 1)->find();
        $definition = $template ? $prompts->builtInDefinition((string) $template['code']) : null;
        $productCode = $management->productForTemplate($id) ?: 'listing_bundle';
        if (!$template || !$definition) {
            return Web::redirect('/admin/prompts?product=' . $productCode, '找不到该模板的系统默认内容。', 'error');
        }
        Db::name('prompt_templates')->where('id', $id)->update([
            'name' => (string) $definition['name'], 'content' => (string) $definition['content'],
            'is_customized' => 0, 'updated_by_admin_id' => (int) $admin['id'], 'updated_at' => Web::now(),
        ]);
        Audit::log('admin', (int) $admin['id'], 'prompt_template.restore_default', 'prompt_template', $id, $this->request->ip());
        return Web::redirect('/admin/prompts?product=' . rawurlencode($productCode) . '&template=' . $id, '模板已恢复系统默认内容。');
    }

    private function admin(): array
    {
        return Db::name('admin_users')->where('id', (int) Session::get('admin_user_id'))->find();
    }
}
