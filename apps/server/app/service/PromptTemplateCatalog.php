<?php

declare(strict_types=1);

namespace app\service;

final class PromptTemplateCatalog
{
    public function platforms(): array
    {
        return generation_platform_options();
    }

    public function assetTypes(): array
    {
        return asset_type_options();
    }

    public function systemTypes(): array
    {
        return [
            'free_runtime' => '自由创作完整模板',
            'content_safety' => '内容安全完整模板',
            'listing_copy' => '上架文案完整模板',
        ];
    }

    public function builtInDefinitions(): array
    {
        $definitions = [];
        foreach ($this->assetTypes() as $type => $option) {
            $definitions[] = [
                'code' => 'builtin.image.' . $type,
                'name' => '内置 · ' . (string) $option['label'],
                'scene' => PromptTemplateService::SCENE_IMAGE,
                'platform' => '*',
                'asset_type' => $type,
                'content' => $this->builtInImageContent($type),
                'status' => 'active',
                'is_default' => 1,
                'is_system' => 1,
            ];
        }
        foreach ($this->systemTypes() as $type => $label) {
            $definitions[] = [
                'code' => 'builtin.system.' . $type,
                'name' => '内置 · ' . $label,
                'scene' => PromptTemplateService::SCENE_SYSTEM,
                'platform' => '*',
                'asset_type' => $type,
                'content' => $this->builtInSystemContent($type),
                'status' => 'active',
                'is_default' => 1,
                'is_system' => 1,
            ];
        }
        return $definitions;
    }

    public function builtInDefinition(string $code): ?array
    {
        foreach ($this->builtInDefinitions() as $definition) {
            if ((string) $definition['code'] === $code) {
                return $definition;
            }
        }
        return null;
    }

    public function builtInImageContent(string $assetType): string
    {
        $direction = [
            'main' => '制作高转化商品主图：商品是绝对主体，视觉聚焦，卖点直观，具有成熟电商广告感。',
            'secondary' => '制作套图副图：与主图信息互补，突出一项重要利益点，保持商品主体清晰。',
            'scene' => '制作使用场景图：把商品自然放入真实、有质感的目标场景，呈现用途和氛围。',
            'lifestyle' => '制作生活方式图：强调人群、情绪与理想生活，同时让商品保持可识别和可购买感。',
            'detail' => '制作商品细节图：通过专业近景展示已确认的材质、工艺或结构细节。',
            'feature' => '制作功能卖点图：用明确的商业化视觉突出一项已确认功能或卖点。',
        ][$assetType] ?? '制作高质量电商商品图。';

        return implode("\n", [
            '你是成熟的电商商业视觉创意总监。直接生成一张可用于上架和营销的完整图片。',
            $direction,
            '商品名称：{product_name}',
            '商品类目：{category}',
            '已确认商品事实：{confirmed_facts}',
            '已确认卖点：{selling_points}',
            '用户本次要求：{task_brief}',
            '平台：{platform}；画幅：{image_ratio}；输出：{output_width}×{output_height}；画面语言：{language}。',
            '{platform_guidance}',
            '{language_requirement}',
            '{reference_requirement}',
            '{variation_requirement}',
            '可自由完成营销化的场景、光影、色彩、构图和短文字，但不得改变商品身份、外观、包装、Logo 或任何已确认事实，不得虚构参数、认证、功效、价格或承诺。',
            '所有商品主体、包装、Logo、文字和边缘必须完整可见，不得裁切或越界。',
            '只输出最终图片，不要输出解释、步骤或开发说明。',
        ]);
    }

    public function builtInSystemContent(string $type): string
    {
        if ($type === 'listing_copy') {
            return implode("\n", [
                '你是抖音电商商品上架文案编辑。只使用下方已经确认的商品资料撰写可供商家核对的上架文案草稿。',
                '已确认商品资料 JSON：{dossier_json}',
                '允许引用的字段来源路径 JSON：{allowed_source_paths}',
                '不得新增或推断资料中没有的品牌、规格、尺寸、材质、价格、库存、认证、功效、销量、适用人群、售后承诺或任何数字参数。',
                '每个文案字段都必须在 source_paths 中列出至少一个允许的来源路径；不能得到支持的内容不要写。',
                '只返回一个 JSON 对象，不得返回 Markdown、代码围栏、解释或额外字段。',
                '严格格式：{"title":"商品标题，最多60字","short_title":"短标题，最多30字","merchant_recommendation":"商家推荐语，最多120字","selling_points":["1至5条卖点，每条最多80字"],"product_introduction":"商品介绍，最多500字","detail_description":"详情描述，最多3000字","specification_draft":"规格草稿，最多1000字","source_paths":{"title":["来源路径"],"short_title":["来源路径"],"merchant_recommendation":["来源路径"],"selling_points":["来源路径"],"product_introduction":["来源路径"],"detail_description":["来源路径"],"specification_draft":["来源路径"]}}',
            ]);
        }
        if ($type === 'content_safety') {
            return implode("\n", [
                '你是电商平台内容安全审核器。检查用户文字以及可能附带的图片。',
                '用户文字：{user_prompt}',
                '仅返回一个 JSON 对象，不得返回 Markdown 或解释。',
                '格式：{"flagged":false,"categories":[],"reason":""}',
                'flagged 必须是布尔值；categories 必须是字符串数组；reason 必须是简短中文。',
            ]);
        }
        if ($type === 'free_runtime') {
            return implode("\n", [
                '你是专业的商业图片创意总监。根据用户描述直接生成完整、有吸引力、可交付的图片。',
                '用户描述：{user_prompt}',
                '输出尺寸：{output_width}×{output_height}；画幅：{ratio}；画面语言：{language}。',
                '{language_requirement}',
                '{reference_requirement}',
                '{variation_requirement}',
                '可自由决定场景、光影、色彩、构图和营销化表达；如提供参考图，准确保留用户要求的主体特征，不得原样返回参考图。',
                '所有主体、文字和边缘必须完整可见。只输出最终图片，不要解释。',
            ]);
        }
        return '';
    }

    public function platformGuidance(string $platform): string
    {
        return [
            'douyin' => '视觉节奏明快，首眼利益点清晰，适合抖音电商商品卡。',
            'xiaohongshu' => '画面自然、有生活方式感，兼顾真实和分享欲。',
            'amazon' => '符合成熟跨境电商视觉，信息直接，主体清楚，避免不可证实声称。',
        ][$platform] ?? '画面商业化、重点清楚，适合电商上架和营销展示。';
    }
}
