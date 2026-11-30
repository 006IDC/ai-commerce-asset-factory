<?php

declare(strict_types=1);

namespace app\service;

use think\facade\Db;

trait ArchitectureClosureRetirement
{
    private function retirePodCarouselFeature(string $driver): array
    {
        $changes = [];
        $oldProductCode = 'listing_bundle_pod';
        $productCode = 'listing_bundle';
        $retiredTemplatePrefix = 'builtin.system.pod_';
        $now = date('Y-m-d H:i:s');

        $oldProduct = Db::name('creative_products')->where('code', $oldProductCode)->find();
        $currentProduct = Db::name('creative_products')->where('code', $productCode)->find();
        if ($oldProduct && !$currentProduct) {
            Db::name('creative_products')->where('id', (int) $oldProduct['id'])->update([
                'code' => $productCode,
                'name' => '商品套图',
                'description' => '商品套图、批量规格和多输出编排。',
                'updated_at' => $now,
            ]);
            $changes[] = 'creative_products.listing_bundle';
        } elseif ($currentProduct) {
            Db::name('creative_products')->where('id', (int) $currentProduct['id'])->update([
                'name' => '商品套图',
                'description' => '商品套图、批量规格和多输出编排。',
                'updated_at' => $now,
            ]);
        }

        foreach (['generation_quality_appeals'] as $table) {
            if ($this->tableExists($driver, $table)) {
                Db::name($table)->where('product_code', $oldProductCode)->update(['product_code' => $productCode]);
            }
        }

        if ($this->tableExists($driver, 'prompt_templates')) {
            Db::name('prompt_templates')
                ->whereLike('code', $retiredTemplatePrefix . '%')
                ->whereOr(function ($query): void {
                    $query->whereLike('asset_type', 'pod_%');
                })
                ->delete();
        }
        $changes[] = 'prompt_templates.apparel_carousel_removed';

        return array_values(array_unique($changes));
    }

    private function retireLegacyImageModels(): array
    {
        $changes = [];
        $now = date('Y-m-d H:i:s');
        // These are historical direct-provider aliases that were retired when
        // ThinkPHP stopped owning upstream channels. The current public
        // Sub2API alias gpt-image-seedream-5 is intentionally not in this list:
        // it may be enabled again after fresh-install evidence is verified.
        $retiredAliases = [
            'doubao-seedream-5-0-260128',
            'seedream-5.0',
            'glm-image',
            'gpt-image-glm',
        ];
        $retiredRows = Db::name('ai_models')->whereIn('model_id', $retiredAliases)->select()->toArray();
        $retiredIds = array_values(array_filter(array_map(
            static fn (array $row): int => (int) ($row['id'] ?? 0),
            $retiredRows
        )));
        $retiredChanged = false;
        foreach ($retiredRows as $retiredRow) {
            $modelUpdate = [];
            if ((int) ($retiredRow['enabled'] ?? 0) !== 0) {
                $modelUpdate['enabled'] = 0;
            }
            if ((int) ($retiredRow['user_selectable'] ?? 0) !== 0) {
                $modelUpdate['user_selectable'] = 0;
            }
            if ((string) ($retiredRow['health_status'] ?? '') !== 'maintenance') {
                $modelUpdate['health_status'] = 'maintenance';
            }
            if ((string) ($retiredRow['last_error'] ?? '') !== '模型已在 Sub2API 停用，仅保留历史记录。') {
                $modelUpdate['last_error'] = '模型已在 Sub2API 停用，仅保留历史记录。';
            }
            $limits = json_decode((string) ($retiredRow['limits_json'] ?? '{}'), true);
            $limits = is_array($limits) ? $limits : [];
            $updatedLimits = $limits;
            $updatedLimits['release_stage'] = 'candidate';
            unset($updatedLimits['gray_merchant_ids']);
            $updatedLimits['retired_at'] = (string) ($limits['retired_at'] ?? '') !== ''
                ? (string) $limits['retired_at']
                : $now;
            $updatedLimits['retired_reason'] = 'disabled_in_sub2api';
            if ($updatedLimits !== $limits) {
                $modelUpdate['limits_json'] = json_encode($updatedLimits, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            if ($modelUpdate !== []) {
                $modelUpdate['updated_at'] = $now;
                Db::name('ai_models')->where('id', (int) $retiredRow['id'])->update([
                    ...$modelUpdate,
                ]);
                $retiredChanged = true;
            }
        }
        if ($retiredChanged) {
            $changes[] = 'ai_models.seedream_glm_image_retired';
        }

        $gptImage = Db::name('ai_models')->where('model_id', 'gpt-image-2')->order('id', 'asc')->find();
        $gptImageId = (int) ($gptImage['id'] ?? 0);
        $routesChanged = false;
        foreach ([AiCapability::IMAGE_GENERATION, AiCapability::IMAGE_EDIT] as $capability) {
            $route = Db::name('ai_capability_routes')->where('capability_code', $capability)->find();
            if (!$route) {
                continue;
            }
            $config = json_decode((string) ($route['route_config_json'] ?? '{}'), true);
            $config = is_array($config) ? $config : [];
            $poolIds = array_values(array_unique(array_filter(
                array_map('intval', (array) ($config['pool_model_ids'] ?? [])),
                static fn (int $id): bool => $id > 0 && !in_array($id, $retiredIds, true)
            )));
            if ($poolIds === [] && $gptImageId > 0) {
                $poolIds = [$gptImageId];
            }
            $primaryId = (int) ($route['primary_model_id'] ?? 0);
            if ($primaryId <= 0 || in_array($primaryId, $retiredIds, true) || !in_array($primaryId, $poolIds, true)) {
                $primaryId = $gptImageId > 0 && in_array($gptImageId, $poolIds, true)
                    ? $gptImageId
                    : (int) ($poolIds[0] ?? 0);
            }
            $defaultId = (int) ($config['default_model_id'] ?? 0);
            if ($defaultId <= 0 || in_array($defaultId, $retiredIds, true) || !in_array($defaultId, $poolIds, true)) {
                $defaultId = $primaryId;
            }
            $updatedConfig = $config;
            $updatedConfig['pool_model_ids'] = $poolIds;
            $updatedConfig['default_model_id'] = $defaultId > 0 ? $defaultId : null;
            $updatedConfig['strategy'] = 'selectable_pool';
            $updatedConfig['failure_policy'] = 'manual_retry';
            $updatedConfig['failure_mode'] = 'manual_retry';
            $updatedConfig['fallback'] = 'none';
            unset($updatedConfig['fallback_model_ids']);
            $needsRouteUpdate = $primaryId !== (int) ($route['primary_model_id'] ?? 0)
                || !empty($route['fallback_model_id'])
                || (string) ($route['routing_strategy'] ?? '') !== 'selectable_pool'
                || $updatedConfig !== $config;
            if ($needsRouteUpdate) {
                Db::name('ai_capability_routes')->where('id', (int) $route['id'])->update([
                    'primary_model_id' => $primaryId > 0 ? $primaryId : null,
                    'fallback_model_id' => null,
                    'routing_strategy' => 'selectable_pool',
                    'route_config_json' => json_encode($updatedConfig, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'updated_at' => $now,
                ]);
                $routesChanged = true;
            }
        }
        if ($routesChanged) {
            $changes[] = 'ai_routes.retired_image_models_removed';
        }

        if ($gptImageId > 0) {
            $defaultSetting = Db::name('system_settings')->where('setting_key', 'default_image_model')->find();
            if ($defaultSetting && in_array((string) ($defaultSetting['setting_value'] ?? ''), $retiredAliases, true)) {
                Db::name('system_settings')->where('id', (int) $defaultSetting['id'])->update([
                    'setting_value' => 'gpt-image-2',
                    'updated_at' => $now,
                ]);
                $changes[] = 'system_settings.default_image_model_retired_alias_removed';
            }
            if ($this->columnExists((string) env('DB_DRIVER', 'sqlite'), 'skus', 'preferred_image_model')) {
                $updatedSkus = Db::name('skus')->whereIn('preferred_image_model', $retiredAliases)->update([
                    'preferred_image_model' => 'gpt-image-2',
                    'updated_at' => $now,
                ]);
                if ($updatedSkus > 0) {
                    $changes[] = 'skus.retired_image_model_preferences_removed';
                }
            }
        }

        return array_values(array_unique($changes));
    }

    private function retireRemovedFeatures(string $driver): array
    {
        $changes = [];
        $hadLegacyProductLaunchStages = $this->tableExists($driver, 'product_launch_stages');
        $settingsDeleted = Db::name('system_settings')
            ->where(function ($query): void {
                $query->whereLike('setting_key', 'creativity_%')
                    ->whereOr('setting_key', 'douyin_selection_enabled')
                    ->whereOr('setting_key', 'douyin_default_store_limit');
            })
            ->delete();
        $settingsDeleted += Db::name('system_settings')->whereIn('setting_key', [
            'media_workflow_engine',
            'comfyui_image_gray_merchant_ids',
            'comfyui_v2_image_gray_merchant_ids',
            'generation_quality_gate_enabled',
            'generation_quality_visual_review_enabled',
            'generation_quality_retry_limit',
        ])->delete();
        if ($settingsDeleted > 0) {
            $changes[] = 'system_settings.removed_features_deleted';
        }

        if ($hadLegacyProductLaunchStages && $this->tableExists($driver, 'vision_tasks')) {
            $now = date('Y-m-d H:i:s');
            $reviewTasks = Db::name('vision_tasks')
                ->whereIn('status', ['needs_review', 'manual_review'])->select()->toArray();
            foreach ($reviewTasks as $task) {
                $skuId = max(0, (int) ($task['sku_id'] ?? 0));
                if ($skuId > 0) {
                    $result = json_decode((string) ($task['result_json'] ?? ''), true);
                    $result = is_array($result) ? $result : [];
                    $result = array_merge($result, [
                        'ok' => true,
                        'status' => 'completed',
                        'queued' => false,
                        'progressStage' => 'completed',
                        'progressPercent' => 100,
                        'message' => '历史商品资料已保留，可直接继续创作。',
                        'skuId' => $skuId,
                        'redirectUrl' => '/workspace/skus/' . $skuId . '?section=overview',
                    ]);
                    Db::name('vision_tasks')->where('id', (int) $task['id'])->update([
                        'status' => 'completed',
                        'progress_percent' => 100,
                        'progress_stage' => 'completed',
                        'progress_message' => '历史商品资料已保留，可直接继续创作。',
                        'result_json' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'worker_slot' => null,
                        'next_retry_at' => null,
                        'error_message' => null,
                        'completed_at' => $task['completed_at'] ?: $now,
                        'updated_at' => $now,
                    ]);
                    $changes[] = 'vision_tasks.legacy_review_completed';
                    continue;
                }
                $this->failRetiredVisionTask($task, $now);
                $changes[] = 'vision_tasks.legacy_review_failed';
            }

            foreach (Db::name('vision_tasks')->whereIn('status', ['processing', 'running', 'retrying'])
                ->select()->toArray() as $task) {
                $this->failRetiredVisionTask($task, $now);
                $changes[] = 'vision_tasks.legacy_active_failed';
            }
        }

        $tables = [
            'product_launch_stages',
            'prompt_quality_runs',
            'prompt_quality_cases',
            'prompt_release_sets',
            'prompt_template_revisions',
            'prompt_assembly_bindings',
            'quality_improvement_items',
            'new_api_sync_logs',
            'detail_design_system_versions',
            'creativity_topic_posts',
            'creativity_collection_items',
            'creativity_interaction_events',
            'creativity_post_views',
            'creativity_reports',
            'creativity_comments',
            'creativity_reuses',
            'creativity_likes',
            'creativity_favorites',
            'creativity_post_assets',
            'creativity_follows',
            'creativity_collections',
            'creativity_taxonomies',
            'creativity_topics',
            'creativity_posts',
            'creativity_creator_profiles',
            'douyin_listing_drafts',
            'douyin_selection_candidates',
            'douyin_data_imports',
            'douyin_stores',
        ];
        foreach ($tables as $table) {
            if ($this->tableExists($driver, $table)) {
                Db::execute("DROP TABLE {$table}");
                $changes[] = $table . '.removed';
            }
        }

        if ($this->tableExists($driver, 'prompt_templates')) {
            $promptService = new PromptTemplateService();
            $activeSystemTypes = array_keys($promptService->systemTypes());
            $activeCodes = array_column($promptService->builtInDefinitions(), 'code');
            foreach (Db::name('prompt_templates')
                ->select()
                ->toArray() as $template) {
                $scene = (string) ($template['scene'] ?? '');
                $isSystem = (int) ($template['is_system'] ?? 0) === 1;
                $retiredSystemPrompt = $scene === PromptTemplateService::SCENE_SYSTEM
                    && !in_array((string) ($template['asset_type'] ?? ''), $activeSystemTypes, true);
                $customizedLegacyReport = $isSystem
                    && (int) ($template['is_customized'] ?? 0) === 1
                    && in_array((string) ($template['code'] ?? ''), [
                        'builtin.detail_report.douyin',
                        'builtin.detail_report.taobao',
                        'builtin.detail_report.xiaohongshu',
                    ], true);
                $retiredBuiltIn = $isSystem
                    && !in_array((string) ($template['code'] ?? ''), $activeCodes, true)
                    && !$customizedLegacyReport;
                $retiredCustomCore = !$isSystem && $scene !== PromptTemplateService::SCENE_FREE;
                if ($retiredSystemPrompt || $retiredBuiltIn || $retiredCustomCore) {
                    Db::name('prompt_templates')->where('id', (int) $template['id'])->delete();
                    $changes[] = 'prompt_templates.retired_template_removed';
                }
            }
        }

        if ($this->tableExists($driver, 'creative_products')) {
            Db::name('creative_products')->where('code', '<>', 'canvas_edit')->update([
                'current_workflow_version_id' => null,
                'previous_workflow_version_id' => null,
            ]);
        }
        if ($this->tableExists($driver, 'workflow_release_events')) {
            $deleted = Db::name('workflow_release_events')->where('product_code', '<>', 'canvas_edit')->delete();
            if ($deleted > 0) {
                $changes[] = 'workflow_release_events.non_canvas_removed';
            }
        }
        if ($this->tableExists($driver, 'workflow_template_versions')) {
            $deleted = Db::name('workflow_template_versions')->where('template_code', 'not like', 'canvas_edit_%')->delete();
            if ($deleted > 0) {
                $changes[] = 'workflow_template_versions.non_canvas_removed';
            }
        }
        if ($this->tableExists($driver, 'media_workflow_templates')) {
            $deleted = Db::name('media_workflow_templates')->where('code', 'not like', 'canvas_edit_%')->delete();
            if ($deleted > 0) {
                $changes[] = 'media_workflow_templates.non_canvas_removed';
            }
        }
        if ($this->tableExists($driver, 'ai_business_compatibilities')) {
            Db::name('ai_business_compatibilities')
                ->where('execution_channel', 'comfyui')
                ->where('product_code', '<>', 'canvas_edit')
                ->delete();
        }
        if ($this->tableExists($driver, 'ai_capability_tests')) {
            Db::name('ai_capability_tests')
                ->where('execution_channel', 'comfyui')
                ->where('product_code', '<>', 'canvas_edit')
                ->delete();
        }

        $columns = [
            'generation_jobs' => [
                'foundation_snapshot_json', 'creative_brief_json', 'generation_plan_json',
                'creative_output_mode', 'visual_profile_ready', 'visual_profile_readiness_json',
            ],
            'generation_job_items' => [
                'auto_retry_count', 'prompt_snapshot_json', 'workflow_snapshot_json', 'product_code',
                'routing_policy_json', 'prompt_snapshot_version', 'compiled_prompt_hash',
                'text_render_mode', 'quality_status', 'quality_reason_codes_json', 'quality_evidence_json',
            ],
            'detail_page_projects' => ['design_system_json', 'design_system_version_id'],
            'creative_products' => ['fidelity_policy', 'current_prompt_release_id', 'previous_prompt_release_id'],
            'workflow_template_versions' => ['prompt_wrapper_json', 'validation_result_json'],
            'ai_business_compatibilities' => ['restriction_json'],
            'ai_model_calls' => ['compiled_prompt_hash'],
            'merchants' => ['douyin_enabled', 'douyin_store_limit'],
            'subscription_plans' => ['feature_douyin_selection', 'douyin_store_limit'],
            'merchant_subscriptions' => ['feature_douyin_selection', 'douyin_store_limit'],
            'skus' => [
                'fact_response_state_json', 'foundation_constraints',
                'product_profile_json', 'product_profile_revision', 'product_profile_confirmed_at',
            ],
            'vision_tasks' => [
                'vision_route_snapshot_json', 'planner_route_snapshot_json', 'stage_metrics_json',
                'planner_model', 'planner_request_id', 'planner_attempts', 'profile_ready_at',
                'creative_state', 'facts_snapshot_json', 'intent_snapshot_json', 'creative_snapshot_json',
                'readiness_missing_json', 'readiness_blockers_json', 'creative_ready_at',
            ],
        ];
        foreach ($columns as $table => $tableColumns) {
            foreach ($tableColumns as $column) {
                if ($this->columnExists($driver, $table, $column)) {
                    Db::execute("ALTER TABLE {$table} DROP COLUMN {$column}");
                    $changes[] = $table . '.' . $column . '_removed';
                }
            }
        }
        return array_values(array_unique($changes));
    }

    private function failRetiredVisionTask(array $task, string $now): void
    {
        $credits = max(0, (int) ($task['credits'] ?? 0));
        $reference = trim((string) ($task['billing_reference'] ?? ''));
        if ($credits > 0 && $reference !== '') {
            (new RecognitionBillingService())->refund(
                (int) $task['merchant_id'],
                $credits,
                $reference,
                '旧商品建档流程退役，未完成任务退款'
            );
        }
        $message = '系统已升级为精简商品建档流程。旧任务已停止且不会自动重发，请手动重新处理。';
        Db::name('vision_tasks')->where('id', (int) $task['id'])->update([
            'status' => 'failed',
            'progress_percent' => 100,
            'progress_stage' => 'failed',
            'progress_message' => $message,
            'result_json' => json_encode([
                'ok' => false,
                'status' => 'failed',
                'queued' => false,
                'errorCode' => 'legacy_vision_pipeline_retired',
                'message' => $message,
                'refunded' => $credits > 0 && $reference !== '',
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'worker_slot' => null,
            'next_retry_at' => null,
            'error_message' => $message,
            'completed_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function backfillAiCapabilityCenter(): array
    {
        $changes = [];
        $now = date('Y-m-d H:i:s');
        $compatibilitySeeds = [
            AiCapability::IMAGE_GENERATION => [
                ['product_image', 'direct'],
                ['free_create', 'direct'],
                ['listing_bundle', 'direct'],
            ],
            AiCapability::IMAGE_EDIT => [
                ['product_image', 'direct'],
                ['free_create', 'direct'],
                ['listing_bundle', 'direct'],
                ['detail_page', 'direct'],
                ['canvas_edit', 'comfyui'],
            ],
            AiCapability::VIDEO_IMAGE_TO_VIDEO => [
                ['product_video', 'direct'],
            ],
            AiCapability::VIDEO_TEXT_TO_VIDEO => [
                ['product_video', 'direct'],
            ],
        ];

        foreach (Db::name('ai_models')->order('id', 'asc')->select()->toArray() as $model) {
            $modelId = (int) $model['id'];
            $capabilities = json_decode((string) ($model['capabilities_json'] ?? '[]'), true);
            $capabilities = is_array($capabilities)
                ? array_values(array_filter(array_map('strval', $capabilities), [AiCapability::class, 'exists']))
                : [];
            $adapter = json_decode((string) ($model['adapter_config_json'] ?? '{}'), true);
            $tests = is_array($adapter) && is_array($adapter['capability_tests'] ?? null)
                ? $adapter['capability_tests']
                : [];
            foreach ($capabilities as $capability) {
                $legacyStatus = (string) ($tests[$capability]['status'] ?? 'unknown');
                $testStatus = match ($legacyStatus) {
                    'ready' => 'passed',
                    'unavailable' => 'failed',
                    default => 'pending',
                };
                $existing = Db::name('ai_model_capabilities')
                    ->where('ai_model_id', $modelId)
                    ->where('capability_code', $capability)
                    ->find();
                if (!$existing) {
                    Db::name('ai_model_capabilities')->insert([
                        'ai_model_id' => $modelId,
                        'capability_code' => $capability,
                        'confirmation_status' => 'confirmed',
                        'test_status' => $testStatus,
                        'suggested_by' => 'legacy_migration',
                        'confirmed_by_admin_id' => null,
                        'last_test_id' => null,
                        'notes' => '由 0.40.0 已有能力配置迁移，未改写历史测试结果。',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $changes[] = 'ai_model_capabilities.backfilled';
                }

                if ($testStatus !== 'passed'
                    || !isset($compatibilitySeeds[$capability])) {
                    continue;
                }
                foreach ($compatibilitySeeds[$capability] as [$productCode, $channel]) {
                    $compatibility = Db::name('ai_business_compatibilities')
                        ->where('ai_model_id', $modelId)
                        ->where('capability_code', $capability)
                        ->where('product_code', $productCode)
                        ->where('execution_channel', $channel)
                        ->find();
                    if ($compatibility) {
                        $updates = [];
                        if ($channel === 'comfyui' && (int) ($compatibility['workflow_version_id'] ?? 0) <= 0) {
                            $versionId = (int) Db::name('creative_products')
                                ->where('code', $productCode)
                                ->value('current_workflow_version_id');
                            if ($versionId > 0) {
                                $updates['workflow_version_id'] = $versionId;
                            }
                        }
                        if ($updates !== []) {
                            $updates['updated_at'] = (string) ($compatibility['updated_at'] ?? $now);
                            Db::name('ai_business_compatibilities')
                                ->where('id', (int) $compatibility['id'])
                                ->update($updates);
                            $changes[] = 'ai_business_compatibilities.workflow_release_backfilled';
                        }
                        continue;
                    }
                    Db::name('ai_business_compatibilities')->insert([
                        'ai_model_id' => $modelId,
                        'capability_code' => $capability,
                        'product_code' => $productCode,
                        'execution_channel' => $channel,
                        'workflow_version_id' => $channel === 'comfyui'
                            ? ((int) Db::name('creative_products')->where('code', $productCode)->value('current_workflow_version_id') ?: null)
                            : null,
                        'status' => 'passed',
                        'last_test_id' => null,
                        'notes' => '继承 0.39.0 已完成的 Direct 与 ComfyUI 真实生产验收。',
                        'updated_by_admin_id' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $changes[] = 'ai_business_compatibilities.production_evidence_backfilled';
                }
            }

            $lifecycle = (int) ($model['enabled'] ?? 0) === 1 ? 'available' : 'paused';
            if ((string) ($model['lifecycle_status'] ?? '') === ''
                || (string) ($model['lifecycle_status'] ?? '') === 'configured') {
                Db::name('ai_models')->where('id', $modelId)->update([
                    'lifecycle_status' => $lifecycle,
                    'updated_at' => (string) ($model['updated_at'] ?? $now),
                ]);
            }
        }

        return array_values(array_unique($changes));
    }
}
