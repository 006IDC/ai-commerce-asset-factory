<?php

declare(strict_types=1);

namespace app\service;

use InvalidArgumentException;
use think\facade\Db;

final class AdminPromptManagementService
{
    private const BUSINESS_NAMES = [
        'listing_bundle' => '商品套图',
        'free_create' => '自由创作',
        'listing_copy' => '上架文案',
    ];

    public function dashboard(): array
    {
        $businesses = [];
        foreach (self::BUSINESS_NAMES as $code => $name) {
            $prompts = $this->corePrompts($code);
            $businesses[] = [
                'code' => $code,
                'name' => $name,
                'prompt_status' => $prompts === [] ? '待配置' : '使用中',
                'prompt_count' => count($prompts),
            ];
        }
        return ['businesses' => $businesses];
    }

    public function business(string $productCode, int $selectedTemplateId = 0): array
    {
        if (!isset(self::BUSINESS_NAMES[$productCode])) {
            throw new InvalidArgumentException('生成业务不存在。');
        }
        $prompts = $this->corePrompts($productCode);
        $selected = $prompts[0] ?? null;
        foreach ($prompts as $prompt) {
            if ((int) $prompt['id'] === $selectedTemplateId) {
                $selected = $prompt;
            }
        }
        return [
            'product' => ['code' => $productCode, 'display_name' => self::BUSINESS_NAMES[$productCode]],
            'visible_prompts' => $prompts,
            'selected_prompt' => $selected,
        ];
    }

    public function corePrompt(string $productCode, int $templateId): array
    {
        foreach ($this->corePrompts($productCode) as $prompt) {
            if ((int) $prompt['id'] === $templateId) {
                return $prompt;
            }
        }
        throw new InvalidArgumentException('该提示词不属于当前生成业务。');
    }

    public function corePrompts(string $productCode): array
    {
        $definitions = match ($productCode) {
            'listing_bundle' => array_map(static fn (string $type): array => [
                'template_code' => 'builtin.image.' . $type,
                'description' => '直接决定' . asset_type_label($type) . '的最终生成请求。',
                'impact_scope' => '商品套图 · ' . asset_type_label($type),
            ], array_keys(asset_type_options())),
            'listing_copy' => [[
                'template_code' => 'builtin.system.listing_copy',
                'description' => '把已确认商品事实和字段来源组成一次完整的上架文案请求。',
                'impact_scope' => '商品资料 · 上架文案草稿',
            ]],
            default => [[
                'template_code' => 'builtin.system.free_runtime',
                'description' => '把用户描述、画幅、语言和参考图要求组成一次直接生成请求。',
                'impact_scope' => '自由创作图片',
            ]],
        };
        $result = [];
        foreach ($definitions as $definition) {
            $template = Db::name('prompt_templates')->where('code', $definition['template_code'])->find();
            if ($template) {
                $result[] = $template + [
                    'product_code' => $productCode,
                    'product_name' => self::BUSINESS_NAMES[$productCode] ?? $productCode,
                    'display_description' => $definition['description'],
                    'impact_scope' => $definition['impact_scope'],
                    'display_status' => (string) ($template['status'] ?? '') === 'active' ? '使用中' : '已停用',
                ];
            }
        }
        return $result;
    }

    public function productForTemplate(int $templateId): ?string
    {
        foreach (array_keys(self::BUSINESS_NAMES) as $code) {
            foreach ($this->corePrompts($code) as $prompt) {
                if ((int) $prompt['id'] === $templateId) {
                    return $code;
                }
            }
        }
        return null;
    }
}
