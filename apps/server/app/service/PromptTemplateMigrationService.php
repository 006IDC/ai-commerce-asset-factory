<?php

declare(strict_types=1);

namespace app\service;

use app\support\Web;
use think\facade\Db;

/**
 * Install/upgrade-only prompt seeding and historical body repair.
 * Runtime prompt consumers must never call this service.
 */
final class PromptTemplateMigrationService
{
    private const IMAGE_SAFE_AREA_BOUNDARY = '所有新生成的标题、卖点、标签和可读文字必须完整放在最终画面中心安全区内，四边至少保留画面宽高各 8% 的内边距；不得贴边、越界、被截断、只显示半个字或让文字落入可能裁切区域。';
    private const FEATURE_TITLE_SAFE_AREA_BOUNDARY = '卖点图的标题还必须避开商品主体和安全裁切区。';
    private const DETAIL_REPORT_OUTPUT_FORMAT = '只返回一个 JSON 对象，不要 Markdown。字段类型必须严格遵守：product_name、category、materials、appearance、target_audience、product_description、brand_notes、assistant_reply 都是字符串；search_terms、use_scenarios、selling_points、core_functions、uncertain_points、prohibited_claims 都是字符串数组。search_terms 提供 3 至 5 个适合商品检索的中文关键词。screen_plan 必须是恰好 10 项的对象数组，每项的 key、title、headline、body、headline_zh、body_zh、visual_direction 都是字符串，index 是整数。headline 和 body 使用目标画面语言；headline_zh 和 body_zh 是对应的简体中文核对译文。不得虚构品牌、尺寸、材质、认证、功效、配件、价格或承诺，不能确认的信息放入 uncertain_points。';
    private const ANALYSIS_OUTPUT_FORMAT = '只返回 JSON，不要 Markdown。使用这个格式：{"name":"具体商品名称","category":"便于检索的商品类目","search_terms":["3至5个商品检索词"],"selling_points":["具体卖点"],"product_description":"自然、具体、可编辑的中文商品摘要","foundation":{"materials":"材质或工艺","appearance":"主体轮廓、颜色、结构、包装和可见设计细节","primary_colors":["商品主色"],"visible_components":["可见部件或配套物"],"target_audience":"目标人群","use_scenarios":["使用场景"],"core_functions":["核心功能"],"uncertain_points":["需要商户核对的信息"],"prohibited_claims":["不应宣称的参数、功效或承诺"],"brand_notes":"可见品牌标识或包装文字"}}。输出一份信息丰富、可编辑的商品草稿；少量信息不能确认时，把不确定点写入 uncertain_points，不要因此留空其他字段或拒绝识别。不得虚构品牌、尺寸、认证、销量、绝对化功效或图片中不存在的配件。';

    public function synchronizeBuiltIns(PromptTemplateService $prompts): int
    {
        $changed = 0;
        $duplicateCodes = [
            'builtin.detail_report.douyin',
            'builtin.detail_report.taobao',
            'builtin.detail_report.xiaohongshu',
        ];
        $changed += Db::name('prompt_templates')
            ->whereIn('code', $duplicateCodes)
            ->where('is_system', 1)
            ->where('is_customized', 0)
            ->delete();

        foreach ($prompts->builtInDefinitions() as $definition) {
            $existing = Db::name('prompt_templates')->where('code', $definition['code'])->find();
            if ($existing) {
                if ((int) ($existing['is_system'] ?? 0) === 1
                    && (int) ($existing['is_customized'] ?? 0) === 0
                    && ((string) $existing['name'] !== (string) $definition['name']
                        || (string) $existing['content'] !== (string) $definition['content'])) {
                    Db::name('prompt_templates')->where('id', (int) $existing['id'])->update([
                        'name' => (string) $definition['name'],
                        'content' => (string) $definition['content'],
                        'updated_at' => Web::now(),
                    ]);
                    $changed++;
                }
                continue;
            }
            $now = Web::now();
            Db::name('prompt_templates')->insert($definition + [
                'status' => 'active',
                'is_default' => 1,
                'is_system' => 1,
                'is_customized' => 0,
                'created_by_admin_id' => null,
                'updated_by_admin_id' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $changed++;
        }

        return $changed;
    }

    public function flattenStructuredPromptTemplates(): int
    {
        $updated = 0;
        foreach ([
            PromptTemplateService::SCENE_ANALYSIS => self::ANALYSIS_OUTPUT_FORMAT,
            PromptTemplateService::SCENE_DETAIL_REPORT => self::DETAIL_REPORT_OUTPUT_FORMAT,
        ] as $scene => $format) {
            foreach (Db::name('prompt_templates')->where('scene', $scene)->field('id,content')->select()->toArray() as $row) {
                $content = (string) ($row['content'] ?? '');
                if (!str_contains($content, '{output_schema}')) {
                    continue;
                }
                Db::name('prompt_templates')->where('id', (int) $row['id'])->update([
                    'content' => str_replace('{output_schema}', $format, $content),
                    'updated_at' => Web::now(),
                ]);
                $updated++;
            }
        }
        return $updated;
    }

    public function restoreLegacyImageSafeAreaBoundary(PromptTemplateService $prompts): int
    {
        $codes = [];
        foreach ($prompts->builtInDefinitions() as $definition) {
            $code = (string) ($definition['code'] ?? '');
            if (str_starts_with($code, 'builtin.image.')) {
                $codes[] = $code;
            }
        }
        $updated = 0;
        foreach (Db::name('prompt_templates')->whereIn('code', $codes)->where('is_system', 1)->field('id,code,content')->select()->toArray() as $row) {
            $content = rtrim((string) ($row['content'] ?? ''));
            if ($content === '') {
                continue;
            }
            $boundaries = [];
            if (!str_contains($content, '8% 的内边距')) {
                $boundaries[] = self::IMAGE_SAFE_AREA_BOUNDARY;
            }
            if ((string) ($row['code'] ?? '') === 'builtin.image.feature'
                && !str_contains($content, '避开商品主体和安全裁切区')) {
                $boundaries[] = self::FEATURE_TITLE_SAFE_AREA_BOUNDARY;
            }
            if ($boundaries === []) {
                continue;
            }
            Db::name('prompt_templates')->where('id', (int) $row['id'])->update([
                'content' => $content . "\n" . implode("\n", $boundaries),
                'updated_at' => Web::now(),
            ]);
            $updated++;
        }
        return $updated;
    }

    public function retireFreeRuntimeProductRestriction(): int
    {
        $needle = '不得虚构品牌、参数、认证、功效、价格或水印。';
        $updated = 0;
        foreach (Db::name('prompt_templates')->where('code', 'builtin.system.free_runtime')->where('is_system', 1)->field('id,content')->select()->toArray() as $row) {
            $content = trim(str_replace($needle, '', (string) ($row['content'] ?? '')));
            if ($content === trim((string) ($row['content'] ?? ''))) {
                continue;
            }
            $content = preg_replace("/\n{3,}/", "\n\n", $content) ?? $content;
            Db::name('prompt_templates')->where('id', (int) $row['id'])->update([
                'content' => $content,
                'updated_at' => Web::now(),
            ]);
            $updated++;
        }
        return $updated;
    }

    public function retireRemovedPromptRows(): int
    {
        return Db::name('prompt_templates')->whereIn('code', [
            'builtin.system.image_retry_reference',
            'builtin.system.detail_retry',
            'builtin.system.canvas_retry_global',
            'builtin.system.canvas_retry_regional',
            'builtin.system.canvas_background',
            'builtin.system.canvas_scene',
            'builtin.system.canvas_cleanup',
            'builtin.system.canvas_composition',
            'builtin.system.canvas_style',
            'builtin.system.canvas_lighting',
            'builtin.system.canvas_cutout',
            'builtin.system.canvas_enhance',
            'builtin.system.canvas_custom',
            'builtin.system.canvas_resize_extend',
            'builtin.system.canvas_resize_crop',
            'builtin.system.canvas_resize_contain',
            'builtin.system.content_safety',
        ])->delete();
    }
}
