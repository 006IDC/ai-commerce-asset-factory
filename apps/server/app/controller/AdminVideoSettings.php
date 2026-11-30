<?php

declare(strict_types=1);

namespace app\controller;

use app\BaseController;
use app\service\SystemSettings;
use app\service\VideoGateway;
use app\support\Audit;
use app\support\Web;
use think\Response;
use think\facade\Db;
use think\facade\Session;

final class AdminVideoSettings extends BaseController
{
    public function index(VideoGateway $gateway): Response
    {
        $admin = $this->admin();
        $configuration = $gateway->adminSettings();
        return $this->render('admin/video_settings', compact('admin', 'configuration') + ['pageTitle' => '视频创作设置']);
    }

    public function save(SystemSettings $settings): Response
    {
        $admin = $this->admin();
        if (($admin['role'] ?? '') !== 'super_admin') {
            return Web::redirect('/admin/video-settings', '只有超级管理员可以修改视频设置。', 'error');
        }
        $enabled = $this->request->post('enabled', '') === '1';
        $protocol = trim((string) $this->request->post('protocol', 'minimax_h3_v2'));
        $base = rtrim(trim((string) $this->request->post('base_url', '')), '/');
        $h3CreatePath = trim((string) $this->request->post('h3_create_path', '/v2/video_generation'));
        $h3QueryPath = trim((string) $this->request->post('h3_query_path', '/v2/query/video_generation/{task_id}'));
        $key = trim((string) $this->request->post('service_key', ''));
        $model = trim((string) $this->request->post('model', 'MiniMax-H3'));
        $max = trim((string) $this->request->post('max_references', '9'));
        $price768 = trim((string) $this->request->post('price_768p', '0'));
        $price2k = trim((string) $this->request->post('price_2k', '0'));
        $priceOpenAi720 = trim((string) $this->request->post('price_openai_720p', '0'));
        $priceOpenAi1024 = trim((string) $this->request->post('price_openai_1024p', '0'));
        $timeout = trim((string) $this->request->post('timeout_seconds', '60'));
        if ($base !== '' && !VideoGateway::validBaseUrl($base)) {
            return Web::redirect('/admin/video-settings', '请填写使用标准 443 端口的 HTTPS 地址，或本机 HTTP 地址。', 'error');
        }
        if (!in_array($protocol, ['minimax_h3_v2', 'openai_videos'], true)
            || !VideoGateway::validPath($h3CreatePath, false) || !VideoGateway::validPath($h3QueryPath, true)) {
            return Web::redirect('/admin/video-settings', '视频协议或 H3 接口路径无效。', 'error');
        }
        if (!VideoGateway::validModel($model)) {
            return Web::redirect('/admin/video-settings', '模型名称无效，请填写网关配置的模型名称。', 'error');
        }
        if (!preg_match('/^[1-9]$/', $max) || !self::validPrice($price768) || !self::validPrice($price2k)
            || !self::validPrice($priceOpenAi720) || !self::validPrice($priceOpenAi1024)
            || !ctype_digit($timeout) || (int) $timeout < 15 || (int) $timeout > 300) {
            return Web::redirect('/admin/video-settings', '参考图上限、价格或超时设置无效。', 'error');
        }
        if ($key !== '' && (strlen($key) > 4096 || preg_match('/[\x00-\x20\x7f]/', $key))) {
            return Web::redirect('/admin/video-settings', '密钥格式无效。', 'error');
        }
        $oldBase = rtrim(trim($settings->get('video_base_url')), '/');
        $existingKey = trim($settings->get('video_service_key'));
        if ($enabled && (($protocol === 'minimax_h3_v2' && $price768 === '0' && $price2k === '0')
            || ($protocol === 'openai_videos' && $priceOpenAi720 === '0' && $priceOpenAi1024 === '0'))) {
            return Web::redirect('/admin/video-settings', '启用前请至少设置一种分辨率的正数价格。', 'error');
        }
        $identityChanged = $protocol !== $settings->get('video_protocol') || $base !== $oldBase
            || $model !== $settings->get('video_model')
            || $h3CreatePath !== $settings->get('video_h3_create_path')
            || $h3QueryPath !== $settings->get('video_h3_query_path')
            || ($key !== '' && !hash_equals($existingKey, $key));
        if ($identityChanged && $settings->get('video_gateway_enabled') === '1') {
            return Web::redirect('/admin/video-settings', '请先单独关闭新视频任务，再修改协议、地址、模型、路径或密钥。', 'error');
        }
        if ($identityChanged && Db::name('generation_jobs')->where('platform', 'video_create')
            ->whereIn('status', ['pending_gateway', 'queued', 'running', 'manual_review'])->count() > 0) {
            return Web::redirect('/admin/video-settings', '仍有待处理视频任务。请先完成或核对这些任务，再修改协议、地址、模型、路径或密钥。', 'error');
        }
        if ($base !== '' && $key === '' && ($base !== $oldBase || $existingKey === '')) {
            return Web::redirect('/admin/video-settings', '使用独立网关地址时，必须设置该网关的独立密钥。', 'error');
        }
        if ($enabled && $base === '' && ($settings->get('sub2api_enabled') !== '1'
            || trim($settings->get('sub2api_service_key')) === ''
            || !VideoGateway::validBaseUrl($settings->get('sub2api_base_url')))) {
            return Web::redirect('/admin/video-settings', '复用现有网关前，请先完成通用网关的启用与连接配置。', 'error');
        }
        $values = [
            'video_gateway_enabled' => $enabled ? '1' : '0',
            'video_protocol' => $protocol,
            'video_base_url' => $base,
            'video_h3_create_path' => $h3CreatePath,
            'video_h3_query_path' => $h3QueryPath,
            'video_model' => $model,
            'video_max_references' => $max,
            'video_768p_credits_per_second' => $price768,
            'video_2k_credits_per_second' => $price2k,
            'video_openai_720p_credits_per_second' => $priceOpenAi720,
            'video_openai_1024p_credits_per_second' => $priceOpenAi1024,
            'video_timeout_seconds' => $timeout,
        ];
        if ($key !== '') {
            $values['video_service_key'] = $key;
        }
        try {
            $changed = $settings->setMany($values, (int) $admin['id']);
        } catch (\Throwable) {
            return Web::redirect('/admin/video-settings', '保存失败，请稍后重试。', 'error');
        }
        Audit::log('admin', (int) $admin['id'], 'video.settings.update', 'system_settings', null, $this->request->ip(), [
            'changed_keys' => $changed, 'key_updated' => $key !== '', 'enabled' => $enabled,
        ]);
        return Web::redirect('/admin/video-settings', '视频创作设置已保存。');
    }

    private static function validPrice(string $price): bool
    {
        return (bool) preg_match('/^(0|[1-9]\d{0,5})$/', $price) && (int) $price <= 1000000;
    }

    private function admin(): array
    {
        return Db::name('admin_users')->where('id', (int) Session::get('admin_user_id'))->find();
    }
}
