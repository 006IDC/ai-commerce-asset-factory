<?php

declare(strict_types=1);

use app\service\PromptTemplateService;

/**
 * Synthetic, deterministic inputs used to freeze complete business prompts.
 * No production or merchant content belongs in this fixture.
 *
 * @return array<string, string>
 */
function buildPromptSnapshotSamples(PromptTemplateService $prompts): array
{
    $baseSku = [
        'name' => '原木三层花架',
        'category' => '家居收纳花架',
        'selling_points' => '["三层分区收纳","实木纹理清晰","带脚轮便于移动"]',
        'product_description' => '原木色三层花架，适合阳台和客厅收纳盆栽。',
        'preferred_image_ratio' => '1:1',
        'materials' => '实木',
        'appearance' => '原木色三层阶梯式结构，底部带脚轮',
        'target_audience' => '有阳台绿植收纳需求的家庭用户',
        'use_scenarios' => '["阳台","客厅","室内绿植角"]',
        'core_functions' => '["分层收纳盆栽","方便移动"]',
        'uncertain_points' => '["具体尺寸待商户确认"]',
        'prohibited_claims' => '["不宣称未确认承重"]',
        'brand_notes' => '参考图未见品牌标识',
        'reference_images_json' => '[]',
    ];
    $multiReferenceSku = $baseSku;
    $multiReferenceSku['preferred_image_ratio'] = '4:5';
    $multiReferenceSku['reference_images_json'] = '[{"filename":"synthetic-a.webp"},{"filename":"synthetic-b.webp"}]';

    return [
        'product_main_zh_cn_square_single_reference' => $prompts->buildImagePrompt(
            $baseSku,
            'taobao',
            'main',
            true,
            1,
            1,
            'zh-CN',
            '使用冷白背景，保留原木质感。'
        ),
        'listing_feature_zh_tw_portrait_multi_reference' => $prompts->buildImagePrompt(
            $multiReferenceSku,
            'douyin',
            'feature',
            true,
            2,
            3,
            'zh-TW',
            '突出三層分區與移動便利。'
        ),
        'product_main_en_landscape_no_reference' => $prompts->buildImagePrompt(
            array_replace($baseSku, ['preferred_image_ratio' => '16:9']),
            'amazon',
            'main',
            false,
            1,
            1,
            'en-US',
            'Bright commercial product presentation with a complete subject.'
        ),
        'free_zh_cn_square_no_reference' => $prompts->buildFreeGenerationPrompt(
            '透明玻璃杯在冷白摄影棚中的商业静物图',
            1024,
            1024,
            1,
            1,
            false,
            0,
            'zh-CN'
        ),
        'free_zh_tw_portrait_multi_reference' => $prompts->buildFreeGenerationPrompt(
            '以參考主體製作縱向商業海報，完整保留外觀',
            1024,
            1536,
            2,
            3,
            true,
            2,
            'zh-TW'
        ),
    ];
}
