<?php

declare(strict_types=1);

namespace app\service;

use app\support\LocalizedCopy;
use think\facade\Db;

final class PromptTemplateService
{
    public const SCENE_IMAGE = 'image_generation';
    public const SCENE_FREE = 'free_creation';
    public const SCENE_SYSTEM = 'system_prompt';
    public const SCENE_ANALYSIS = 'product_analysis';
    public const SCENE_DETAIL_REPORT = 'detail_report';
    public const SCENE_DETAIL_PAGE = 'detail_page';
    public const SCENE_VIDEO = 'video_generation';

    private function catalog(): PromptTemplateCatalog
    {
        return new PromptTemplateCatalog();
    }

    public function platforms(): array { return $this->catalog()->platforms(); }
    public function assetTypes(): array { return $this->catalog()->assetTypes(); }
    public function freeCategories(): array { return []; }
    public function videoMotionPresets(): array { return []; }
    public function systemTypes(): array { return $this->catalog()->systemTypes(); }

    public function buildImagePrompt(array $sku, string $platform, string $assetType, bool $hasReference, int $variantIndex = 1, int $variantTotal = 1, string $language = 'zh-CN', string $taskBrief = ''): string
    {
        $options = generation_image_ratio_options();
        $ratio = (string) ($sku['preferred_image_ratio'] ?? '1:1');
        $dimensions = $options[$ratio] ?? $options['1:1'] ?? $options['auto'];
        $template = trim((string) ($this->resolveTemplateRow(self::SCENE_IMAGE, $platform, $assetType)['content'] ?? ''));
        if ($template === '') {
            $template = $this->catalog()->builtInImageContent($assetType);
        }
        return (new PromptRenderer())->render($template, [
            '{product_name}' => trim((string) ($sku['name'] ?? '')),
            '{category}' => trim((string) ($sku['category'] ?? '')),
            '{confirmed_facts}' => trim((string) ($sku['product_description'] ?? '')),
            '{selling_points}' => implode('；', decode_json_list($sku['selling_points'] ?? '[]')),
            '{task_brief}' => trim($taskBrief) !== '' ? trim($taskBrief) : '无额外要求',
            '{platform}' => platform_label($platform),
            '{platform_guidance}' => $this->catalog()->platformGuidance($platform),
            '{language}' => generation_language_label($language),
            '{language_requirement}' => LocalizedCopy::promptRule($language),
            '{image_ratio}' => $ratio === 'auto' ? '智能' : $ratio,
            '{output_width}' => (string) $dimensions['width'],
            '{output_height}' => (string) $dimensions['height'],
            '{reference_requirement}' => $hasReference
                ? '已提供商品参考图。保持商品身份、外观、颜色、结构、包装、Logo 和可见细节一致，不得原样返回参考图。'
                : '没有参考图，仅依据已确认商品事实生成。',
            '{variation_requirement}' => $variantTotal > 1
                ? "这是第 {$variantIndex}/{$variantTotal} 张，同批图片避免简单重复。"
                : '',
        ]);
    }

    public function buildFreeGenerationPrompt(string $userPrompt, int $width, int $height, int $variantIndex, int $variantTotal, bool $hasReference, int $referenceCount = 0, string $language = 'zh-CN'): string
    {
        return $this->systemPrompt('free_runtime', [
            '{user_prompt}' => trim($userPrompt),
            '{output_width}' => (string) $width,
            '{output_height}' => (string) $height,
            '{ratio}' => $this->ratioLabel($width, $height),
            '{language}' => generation_language_label($language),
            '{language_requirement}' => LocalizedCopy::promptRule($language),
            '{reference_requirement}' => $hasReference
                ? "已提供 {$referenceCount} 张参考图，保持用户要求的主体特征，不得原样返回。"
                : '未提供参考图。',
            '{variation_requirement}' => $variantTotal > 1
                ? "这是第 {$variantIndex}/{$variantTotal} 张，同批图片避免简单重复。"
                : '',
        ]);
    }

    public function buildImageReferenceRetryPrompt(string $prompt): string
    {
        return $prompt . "\n上一次结果过度接近参考图。请保持商品身份与真实外观，但明确重做场景、光影、构图和商业化表达，不得原样返回参考图。";
    }

    public function resolveTemplateRow(string $scene, string $platform, string $assetType): ?array
    {
        $rows = Db::name('prompt_templates')->where('scene', $scene)->where('status', 'active')
            ->whereIn('platform', [$platform, '*'])->whereIn('asset_type', [$assetType, '*'])
            ->order('is_default', 'desc')->order('id', 'desc')->select()->toArray();
        $best = null;
        $bestRank = -1;
        foreach ($rows as $row) {
            $rank = ((string) $row['platform'] === $platform ? 2 : 0) + ((string) $row['asset_type'] === $assetType ? 1 : 0);
            if ($rank > $bestRank) {
                $best = $row;
                $bestRank = $rank;
            }
        }
        return $best;
    }

    public function builtInDefinitions(): array { return $this->catalog()->builtInDefinitions(); }
    public function builtInDefinition(string $code): ?array { return $this->catalog()->builtInDefinition($code); }

    public function systemPrompt(string $type, array $values = []): string
    {
        $row = $this->resolveTemplateRow(self::SCENE_SYSTEM, '*', $type);
        $template = trim((string) ($row['content'] ?? ''));
        if ($template === '') {
            $template = $this->catalog()->builtInSystemContent($type);
        }
        return (new PromptRenderer())->render($template, $values);
    }

    public function publicFreeTemplates(): array { return []; }
    public function activeFreeTemplate(int $id): ?array { return null; }

    private function ratioLabel(int $width, int $height): string
    {
        $a = max(1, $width);
        $b = max(1, $height);
        while ($b !== 0) {
            [$a, $b] = [$b, $a % $b];
        }
        return (int) ($width / max(1, $a)) . ':' . (int) ($height / max(1, $a));
    }
}
