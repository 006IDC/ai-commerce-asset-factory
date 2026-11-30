<?php
$initialPrompt = trim((string) ($freeProject['prompt'] ?? ''));
$initialPreset = (string) ($freeProject['output_preset'] ?? 'square_1_1');
$initialPreset = isset($outputPresets[$initialPreset]) ? $initialPreset : 'square_1_1';
$initialLanguage = (string) ($freeProject['language'] ?? ($user['preferred_generation_language'] ?? 'zh-CN'));
$initialLanguage = isset($languages[$initialLanguage]) ? $initialLanguage : (string) array_key_first($languages);
$initialQuantity = max(1, min((int) $quantityLimit, (int) ($freeProject['expected_result_count'] ?? $freeProject['progress_total'] ?? 1)));
$initialReferenceUrl = trim((string) (($initialReferenceAsset['file_url'] ?? '') ?: ($initialReferenceAsset['backup_file_url'] ?? '')));
$initialReferenceId = max(0, (int) ($initialReferenceAsset['id'] ?? 0));
require __DIR__ . '/../partials/merchant_header.php';
?>

<section class="free-intro" aria-label="页面说明">
    <p>描述画面并添加参考图，生成进度和结果会留在当前对话中。</p>
    <a href="/workspace/jobs?type=free" aria-label="查看自由创作生成记录"><i data-lucide="history"></i><span>我的作品</span></a>
</section>

<div class="creation-service-banner" data-free-availability-note role="status" <?= ($initialReferenceId > 0 ? $referenceGenerationAvailable : $textGenerationAvailable) ? 'hidden' : '' ?>><i data-lucide="info"></i><p><strong>图片生成暂时不可用。</strong> 你写好的描述会保留，恢复后再发送。</p></div>

<section class="free-chat-workspace" data-free-chat-feed data-focus-job-id="<?= (int) ($freeProject['id'] ?? 0) ?>" aria-label="自由创作对话">
    <div class="free-chat-scrollport" data-free-chat-scrollport>
        <div class="free-chat-timeline" aria-live="polite">
            <?php if (!$freeConversation): ?>
            <div class="free-chat-row is-assistant free-chat-welcome">
                <span class="free-chat-avatar is-assistant" aria-hidden="true"><i data-lucide="sparkles"></i></span>
                <div class="free-chat-message">
                    <strong>创作助手</strong>
                    <div class="free-chat-bubble">
                        <p>告诉我你想要的主体、场景和画面效果，也可以添加 1–6 张参考图。</p>
                        <div class="free-chat-examples" aria-label="创作示例">
                            <button type="button" data-free-example="冷白背景上的透明玻璃香薰蜡烛，柔和侧光，主体居中完整，保留右上方标题空间，不显示价格。">商品棚拍</button>
                            <button type="button" data-free-example="清晨窗边的便携咖啡杯，低饱和暖色，自然光，杯身和包装文字完整。">生活场景</button>
                            <button type="button" data-free-example="简洁的节日促销背景，钴蓝与银白配色，中间保留完整商品区域，四周留足文字安全空间。">活动氛围</button>
                        </div>
                    </div>
                </div>
            </div>
            <?php else: ?>
            <?php foreach ($freeConversation as $turn):
                $turnId = (int) $turn['id'];
                $turnStatus = (string) ($turn['status'] ?? '');
                $turnActive = in_array($turnStatus, ['pending_gateway', 'queued', 'running', 'processing', 'retrying'], true);
                $turnMissing = in_array($turnStatus, ['failed', 'result_missing'], true) || (string) ($turn['result_status'] ?? '') === 'missing';
                $turnPartial = (string) ($turn['result_status'] ?? '') === 'partial';
                $turnTotal = max(1, (int) ($turn['expected_result_count'] ?? $turn['progress_total'] ?? 1));
                $turnCurrent = min($turnTotal, max(0, (int) ($turn['progress_current'] ?? 0)));
                $turnPercent = (int) floor($turnCurrent * 100 / $turnTotal);
                $turnReferences = (array) ($turn['reference_images'] ?? []);
                $turnAssets = (array) ($turn['assets'] ?? []);
                $turnPreset = (string) ($turn['output_preset'] ?? 'square_1_1');
                $turnRatio = (string) ($outputPresets[$turnPreset]['label'] ?? $turnPreset);
                $turnMessage = trim((string) ($turn['progress_message'] ?? '')) ?: ($turnActive ? '正在处理你的创作需求' : (string) ($turn['result_status_label'] ?? '任务已处理'));
            ?>
            <section class="free-chat-turn<?= $turnId === (int) ($freeProject['id'] ?? 0) ? ' is-focused' : '' ?>" id="free-chat-job-<?= $turnId ?>" data-free-chat-job="<?= $turnId ?>" data-free-chat-status="<?= escape_html($turnStatus) ?>">
                <div class="free-chat-row is-user">
                    <span class="free-chat-avatar is-user" aria-hidden="true">你</span>
                    <div class="free-chat-message">
                        <div class="free-chat-bubble">
                            <?php if ($turnReferences): ?><div class="free-chat-references"><?php foreach ($turnReferences as $index => $reference): $referenceUrl = (string) (($reference['url'] ?? '') ?: ($reference['backup_url'] ?? '')); ?><a href="<?= escape_html($referenceUrl) ?>" target="_blank" rel="noopener"><img src="<?= escape_html($referenceUrl) ?>" data-fallback="<?= escape_html((string) ($reference['backup_url'] ?? '')) ?>" alt="本轮参考图 <?= $index + 1 ?>" loading="lazy"></a><?php endforeach; ?></div><?php endif; ?>
                            <p><?= nl2br(escape_html((string) ($turn['prompt'] ?? ''))) ?></p>
                            <small><?= escape_html($turnRatio) ?> · <?= $turnTotal ?> 张 · <?= escape_html(generation_language_label((string) ($turn['language'] ?? 'zh-CN'))) ?> · <?= escape_html((string) ($turn['created_at'] ?? '')) ?></small>
                        </div>
                    </div>
                </div>

                <div class="free-chat-row is-assistant">
                    <span class="free-chat-avatar is-assistant" aria-hidden="true"><i data-lucide="sparkles"></i></span>
                    <div class="free-chat-message">
                        <div class="free-chat-assistant-heading"><strong>创作助手</strong><span class="badge <?= escape_html($turnStatus) ?>" data-free-chat-status-label><?= escape_html(job_status_label($turnStatus)) ?></span></div>
                        <div class="free-chat-bubble free-chat-result-bubble<?= count($turnAssets) === 1 ? ' is-single-result' : '' ?>">
                            <?php if ($turnActive): ?>
                            <div class="free-chat-thinking"><span aria-hidden="true"><i></i><i></i><i></i></span><strong data-free-chat-progress-message><?= escape_html($turnMessage) ?></strong></div>
                            <div class="free-chat-progress"><span><i data-free-chat-progress-bar style="width:<?= $turnPercent ?>%"></i></span><b data-free-chat-progress-count><?= $turnCurrent ?>/<?= $turnTotal ?> · <?= $turnPercent ?>%</b></div>
                            <small>生成开始后不能取消，你可以稍后回来查看结果。</small>
                            <?php endif; ?>

                            <?php if ($turnAssets): ?>
                            <div class="free-chat-results">
                                <?php foreach ($turnAssets as $asset): ?>
                                <article>
                                    <a href="<?= escape_html((string) $asset['file_url']) ?>" target="_blank" rel="noopener"><img src="<?= escape_html((string) $asset['file_url']) ?>" alt="自由创作结果" loading="lazy"></a>
                                    <footer>
                                        <a href="/workspace/free-create?reference_asset_id=<?= (int) $asset['id'] ?>" aria-label="以这张图片为参考继续创作"><i data-lucide="repeat-2"></i><span>继续创作</span></a>
                                        <a href="/workspace/assets/<?= (int) $asset['id'] ?>/download" aria-label="下载这张生成图片"><i data-lucide="download"></i><span>下载</span></a>
                                    </footer>
                                </article>
                                <?php endforeach; ?>
                            </div>
                            <p class="free-chat-result-note"><i data-lucide="<?= $turnPartial ? 'circle-alert' : 'circle-check' ?>"></i><span><?= $turnPartial ? '已生成 ' . count($turnAssets) . '/' . $turnTotal . ' 张可用图片，可继续创作或下载。' : '图片已经生成，可继续创作或直接下载。' ?></span></p>
                            <?php endif; ?>

                            <?php if ($turnMissing): ?>
                            <div class="free-chat-failure"><i data-lucide="circle-alert"></i><span><strong>这次没有获得可用图片</strong><small><?= escape_html((string) (($turn['error_message'] ?? '') ?: '请调整描述后继续，或按原设置重新生成。')) ?></small></span></div>
                            <div class="free-chat-actions">
                                <button class="button small" type="button" data-free-reuse-turn data-reuse-prompt="<?= escape_html((string) ($turn['prompt'] ?? '')) ?>" data-reuse-output-preset="<?= escape_html($turnPreset) ?>" data-reuse-quantity="<?= $turnTotal ?>" data-reuse-language="<?= escape_html((string) ($turn['language'] ?? 'zh-CN')) ?>"><i data-lucide="message-square-more"></i><span>回到对话继续</span></button>
                                <?php if ((string) ($turn['safety_status'] ?? '') !== 'blocked'): ?><form method="post" action="/workspace/jobs/<?= $turnId ?>/retry" data-submit-loading data-loading-message="正在按原设置重新提交..."><input type="hidden" name="_token" value="<?= escape_html($csrfToken) ?>"><button class="button small" type="submit"><i data-lucide="rotate-cw"></i><span>按原设置重新生成</span></button></form><?php endif; ?>
                                <a class="button small quiet" href="/workspace/jobs?type=free"><i data-lucide="history"></i><span>查看记录</span></a>
                            </div>
                            <?php elseif (!$turnActive && !$turnAssets): ?>
                            <p class="free-chat-neutral" data-free-chat-progress-message><?= escape_html($turnMessage) ?></p>
                            <a class="button small quiet" href="/workspace/jobs?type=free"><i data-lucide="history"></i><span>查看记录</span></a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </section>
            <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
    <nav class="free-chat-jump-controls" data-free-chat-jump-controls aria-label="对话快速定位" hidden>
        <button type="button" data-free-chat-jump="top" aria-label="跳到今天最早的消息"><i data-lucide="arrow-up-to-line"></i></button>
        <button type="button" data-free-chat-jump="bottom" aria-label="跳到最新消息"><i data-lucide="arrow-down-to-line"></i></button>
    </nav>

    <form class="free-composer" id="free-generation-form" method="post" action="/workspace/free-create" enctype="multipart/form-data" data-free-form data-submit-loading data-background-submit data-loading-message="正在发送创作需求..." data-text-unit-price="<?= (int) $textUnitPrice ?>" data-reference-unit-price="<?= (int) $referenceUnitPrice ?>" data-text-available="<?= $textGenerationAvailable ? '1' : '0' ?>" data-reference-available="<?= $referenceGenerationAvailable ? '1' : '0' ?>" data-csrf-endpoint="/workspace/csrf-token">
        <input type="hidden" name="_token" value="<?= escape_html($csrfToken) ?>">
        <input type="hidden" name="client_submission_id" value="" data-submission-id>
        <input type="hidden" name="reference_asset_id" value="<?= $initialReferenceId > 0 ? $initialReferenceId : '' ?>" data-free-reference-asset-id>

        <div class="free-composer-reference-list" data-free-reference-preview aria-live="polite">
            <?php if ($initialReferenceId > 0 && $initialReferenceUrl !== ''): ?>
            <div class="free-composer-reference" data-free-initial-reference>
                <img src="<?= escape_html($initialReferenceUrl) ?>" data-fallback="<?= escape_html((string) ($initialReferenceAsset['backup_file_url'] ?? '')) ?>" alt="已选生成结果参考图">
                <button type="button" data-free-initial-reference-remove aria-label="移除已选生成结果参考图"><i data-lucide="x"></i></button>
            </div>
            <?php endif; ?>
        </div>

        <div class="free-composer-input-row">
            <label class="free-composer-add" for="free-reference-images" aria-label="添加参考图"><i data-lucide="image-plus"></i><span>添加参考图</span><input id="free-reference-images" type="file" name="reference_images[]" accept="image/jpeg,image/png,image/webp" multiple data-free-references></label>
            <label class="free-composer-prompt"><span class="free-visually-hidden">创作描述</span><textarea name="prompt" required minlength="4" maxlength="4000" rows="1" autocomplete="off" placeholder="描述你想要的主体、场景、光线和画面效果……" data-free-prompt><?= escape_html($initialPrompt) ?></textarea><small><span data-prompt-count><?= mb_strlen($initialPrompt) ?></span>/4000</small></label>
        </div>

        <div class="free-composer-controls">
            <details class="free-composer-settings" data-free-settings data-dismiss-on-outside>
                <summary aria-label="打开生成设置"><i data-lucide="sliders-horizontal"></i><span data-free-settings-summary><?= escape_html((string) ($outputPresets[$initialPreset]['label'] ?? '1:1')) ?> · <?= escape_html((string) ($languages[$initialLanguage] ?? '')) ?> · <?= $initialQuantity ?> 张</span><i data-lucide="chevron-down"></i></summary>
                <div class="free-settings-popover">
                    <header><strong>生成设置</strong><small>关闭后仍会保留当前选择</small></header>
                    <div class="free-settings-grid">
                        <label><span>图片比例</span><select class="input" name="output_preset" data-web-select data-web-select-label="图片比例" data-free-ratio><?php foreach ($outputPresets as $value => $option): if (!in_array($value, ['square_1_1', 'portrait_4_5', 'portrait_3_4', 'landscape_16_9', 'portrait_9_16'], true)) { continue; } ?><option value="<?= escape_html($value) ?>" <?= $initialPreset === $value ? 'selected' : '' ?>><?= escape_html((string) $option['label']) ?> · <?= (int) $option['width'] ?>×<?= (int) $option['height'] ?></option><?php endforeach; ?></select></label>
                        <label><span>画面语言</span><select class="input" name="language" data-web-select data-web-select-label="画面语言" data-free-language><?php foreach ($languages as $value => $label): ?><option value="<?= escape_html($value) ?>" <?= $value === $initialLanguage ? 'selected' : '' ?>><?= escape_html($label) ?></option><?php endforeach; ?></select></label>
                        <div class="free-quantity-field"><span>生成数量</span><div class="free-quantity-stepper" aria-label="生成数量"><button type="button" data-free-quantity-decrease aria-label="减少生成张数"><i data-lucide="minus"></i></button><input type="hidden" name="quantity" value="<?= $initialQuantity ?>" data-free-quantity data-min="1" data-max="<?= (int) $quantityLimit ?>"><output data-free-quantity-output><?= $initialQuantity ?></output><button type="button" data-free-quantity-increase aria-label="增加生成张数"><i data-lucide="plus"></i></button></div></div>
                    </div>
                </div>
            </details>
            <p class="free-composer-cost"><span>预计 <b data-free-cost>0</b> 点</span><small data-free-submit-reason role="status">按成功结果结算</small></p>
            <button class="button primary free-send-button" type="submit" data-free-submit aria-label="发送创作需求"><i data-lucide="send"></i><span>发送</span></button>
        </div>
        <output class="free-reference-summary" data-free-reference-summary><?= $initialReferenceId > 0 ? '已选择 1 张参考图' : '最多添加 6 张参考图' ?></output>
    </form>
</section>

<?php require __DIR__ . '/../partials/merchant_footer.php'; ?>
