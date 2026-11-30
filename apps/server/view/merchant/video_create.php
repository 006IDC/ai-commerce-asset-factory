<?php
$videoReady = (bool) ($videoReady ?? false);
$maxReferences = max(1, (int) ($maxReferences ?? 9));
$durations = $durations ?? range(4, 15);
$videoUsesFixedSize = (bool) ($videoUsesFixedSize ?? false);
$allowsFirstFrameMode = (bool) ($allowsFirstFrameMode ?? true);
$resolutions = ($resolutions ?? []) ?: ($videoUsesFixedSize ? ['720x1280'] : ['768P']);
$ratios = (array) ($ratios ?? ['16:9', '9:16', '1:1']);
$creditPerSecond = max(0, (int) ($creditPerSecond ?? 0));
$creditsByResolution = (array) ($creditsByResolution ?? []);
$maxImageBytes = (int) ($maxImageBytes ?? 10485760);
$maxTotalImageBytes = (int) ($maxTotalImageBytes ?? 25165824);
$selected = (array) ($selected ?? []);
$selectedDuration = (int) ($selected['duration'] ?? 0);
$selectedDuration = in_array($selectedDuration, $durations, true) ? $selectedDuration : $durations[0];
$selectedRatio = in_array((string) ($selected['aspect_ratio'] ?? ''), $ratios, true) ? (string) $selected['aspect_ratio'] : (string) ($ratios[0] ?? '16:9');
$selectedResolution = in_array((string) ($selected['resolution'] ?? ''), $resolutions, true) ? (string) $selected['resolution'] : (string) ($resolutions[0] ?? '768P');
require __DIR__ . '/../partials/merchant_header.php';
?>

<div class="video-create" data-video-create data-max-references="<?= $maxReferences ?>" data-max-image-bytes="<?= $maxImageBytes ?>" data-max-total-bytes="<?= $maxTotalImageBytes ?>" data-credit-per-second="<?= $creditPerSecond ?>" data-credits-by-resolution="<?= escape_html((string) json_encode($creditsByResolution, JSON_UNESCAPED_UNICODE)) ?>">
    <div class="video-create-intro">
        <div>
            <h2>把商品想法，变成一段视频</h2>
            <p>写下画面和动作。也可以添加参考图片，让视频围绕你的商品展开。</p>
        </div>
        <a href="/workspace/jobs?type=video" class="video-create-history"><i data-lucide="clapperboard"></i><span>查看视频作品</span></a>
    </div>

    <?php if (!$videoReady): ?>
    <div class="creation-service-banner" role="status"><i data-lucide="info"></i><p><strong>视频创作暂时不可用。</strong> 请稍后再试。</p></div>
    <?php endif; ?>

    <form id="video-create-form" class="video-create-layout" method="post" action="/workspace/video" enctype="multipart/form-data" data-video-form>
        <input type="hidden" name="_token" value="<?= escape_html((string) $csrfToken) ?>">
        <input type="hidden" name="client_request_id" value="<?= escape_html((string) ($clientRequestId ?? '')) ?>">
        <input type="hidden" name="reference_count" value="" data-video-reference-count>

        <div class="video-create-main">
            <section class="video-create-panel" aria-labelledby="video-prompt-title">
                <div class="video-create-panel-heading"><span class="video-create-step">1</span><div><h3 id="video-prompt-title">描述视频画面</h3><p>写清主体、场景、动作和镜头变化。</p></div></div>
                <label class="video-create-field" for="video-prompt">创作描述</label>
                <textarea id="video-prompt" class="input video-create-prompt" name="prompt" required maxlength="7000" rows="7" placeholder="例如：一只保温杯放在清晨的露营桌上，镜头从杯盖缓慢移向杯身，阳光照出金属质感，最后定格在完整产品上。" <?= $videoReady ? '' : 'disabled' ?>><?= escape_html((string) ($selected['prompt'] ?? '')) ?></textarea>
                <p class="video-create-hint">描述运动和镜头，比只写“生成一段视频”更容易得到想要的画面。</p>
            </section>

            <section class="video-create-panel" aria-labelledby="video-images-title">
                <div class="video-create-panel-heading"><span class="video-create-step">2</span><div><h3 id="video-images-title">添加参考图片 <small>可选</small></h3><p>不添加图片时，按文字创作；添加图片后，视频会参考这些画面。</p></div></div>
                <div class="video-create-upload-row">
                    <label class="video-create-upload" for="video-reference-images"><i data-lucide="image-plus"></i><span>添加参考图片</span><input id="video-reference-images" type="file" name="images[]" accept="image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp" multiple <?= $videoReady ? '' : 'disabled' ?> data-video-images></label>
                    <p><?= $maxReferences > 1 ? '可以分次添加，最多 ' . $maxReferences . ' 张。' : '可以添加 1 张参考图。' ?>支持 JPG、PNG、WebP，每张最多 <?= (int) floor($maxImageBytes / 1048576) ?> MB。<?= $videoUsesFixedSize ? '图片像素尺寸需和视频画面尺寸一致。' : '' ?></p>
                </div>
                <p class="video-create-selection-status" role="status" aria-live="polite" data-video-image-status>还没有添加参考图片，将按文字创作。</p>
                <div class="video-create-thumbnails" data-video-previews aria-label="已添加的参考图片"></div>
                <?php if ($allowsFirstFrameMode): ?>
                <fieldset class="video-create-image-mode" data-video-image-mode hidden><legend>这张图片如何用于视频</legend><label><input type="radio" name="reference_mode" value="reference" disabled <?= (string) ($selected['reference_mode'] ?? 'reference') !== 'first_frame' ? 'checked' : '' ?>><span>作为画面参考</span></label><label><input type="radio" name="reference_mode" value="first_frame" disabled <?= (string) ($selected['reference_mode'] ?? '') === 'first_frame' ? 'checked' : '' ?>><span>作为视频起始画面</span></label><small>选起始画面时，视频会从这张图片开始。</small></fieldset>
                <?php endif; ?>
                <input type="hidden" name="reference_mode" value="reference" data-video-default-mode>
                <p class="video-create-error" role="alert" data-video-image-error hidden></p>
            </section>
        </div>

        <aside class="video-create-settings" aria-labelledby="video-settings-title">
            <div class="video-create-settings-heading"><h3 id="video-settings-title">视频设置</h3><p>提交前确认画幅、时长和清晰度。</p></div>
            <?php if (!$videoUsesFixedSize): ?>
            <div class="video-create-setting"><label for="video-ratio">画面比例</label><select id="video-ratio" class="input" name="aspect_ratio" <?= $videoReady ? '' : 'disabled' ?>><?php foreach ($ratios as $ratio): ?><option value="<?= escape_html((string) $ratio) ?>" <?= (string) $ratio === $selectedRatio ? 'selected' : '' ?>><?= escape_html((string) $ratio) ?></option><?php endforeach; ?></select><small data-video-ratio-note hidden>使用起始画面的原有比例</small></div>
            <?php endif; ?>
            <div class="video-create-setting"><label for="video-duration">视频时长</label><select id="video-duration" class="input" name="duration" <?= $videoReady ? '' : 'disabled' ?>><?php foreach ($durations as $seconds): ?><option value="<?= (int) $seconds ?>" <?= $seconds === $selectedDuration ? 'selected' : '' ?>><?= (int) $seconds ?> 秒</option><?php endforeach; ?></select></div>
            <div class="video-create-setting"><label for="video-resolution"><?= $videoUsesFixedSize ? '画面尺寸' : '清晰度' ?></label><select id="video-resolution" class="input" name="resolution" <?= $videoReady ? '' : 'disabled' ?>><?php foreach ($resolutions as $resolution): ?><option value="<?= escape_html((string) $resolution) ?>" <?= (string) $resolution === $selectedResolution ? 'selected' : '' ?>><?= escape_html($videoUsesFixedSize ? str_replace('x', ' × ', (string) $resolution) : (string) $resolution) ?></option><?php endforeach; ?></select></div>
            <?php if ($creditPerSecond > 0 || $creditsByResolution): ?><div class="video-create-cost"><span>预计使用点数</span><strong data-video-cost><?= number_format((int) ($creditsByResolution[$selectedResolution] ?? $creditPerSecond) * $selectedDuration) ?> 点</strong><small>按所选清晰度和时长计算，实际扣费以提交结果为准。</small></div><?php endif; ?>
            <button class="button primary video-create-submit" type="submit" <?= $videoReady ? '' : 'disabled' ?> data-video-submit><i data-lucide="sparkles"></i><span>开始生成视频</span></button>
            <p class="video-create-submit-note">提交后可在「我的作品」查看进度和结果。</p>
        </aside>
    </form>
</div>

<?php require __DIR__ . '/../partials/merchant_footer.php'; ?>
