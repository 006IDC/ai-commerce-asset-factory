<?php require __DIR__ . '/../partials/admin_header.php'; ?>
<div class="page-actions">
    <div>
        <p class="eyebrow">AI 创作</p>
        <h2>视频创作设置</h2>
        <p>配置视频生成协议、网关和商户点数价格。</p>
    </div>
</div>
<nav class="admin-section-tabs" aria-label="AI 创作设置">
    <a href="/admin/ai-settings">模型与价格</a>
    <a class="active" href="/admin/video-settings" aria-current="page">视频创作</a>
</nav>
<div class="content-grid settings-layout">
    <section class="panel">
        <div class="panel-header"><div><h3>视频通道</h3><p>先配置可用网关，再开放给商户。</p></div></div>
        <div class="panel-body">
            <form method="post" action="/admin/video-settings">
                <input type="hidden" name="_token" value="<?= escape_html($csrfToken) ?>">
                <div class="form-grid">
                    <div class="form-field full"><label for="video-enabled">开放视频创作</label><select class="input" id="video-enabled" name="enabled"><option value="0" <?= !$configuration['enabled'] ? 'selected' : '' ?>>暂不开放新任务</option><option value="1" <?= $configuration['enabled'] ? 'selected' : '' ?>>开放新任务</option></select><small>关闭后仍会查询此前提交到同一通道的任务。</small></div>
                    <div class="form-field full"><label for="video-protocol">视频协议</label><select class="input" id="video-protocol" name="protocol"><option value="minimax_h3_v2" <?= $configuration['protocol'] === 'minimax_h3_v2' ? 'selected' : '' ?>>MiniMax H3 V2（最多 9 张参考图）</option><option value="openai_videos" <?= $configuration['protocol'] === 'openai_videos' ? 'selected' : '' ?>>OpenAI Videos 兼容网关（最多 1 张参考图）</option></select><small>OpenAI 官方 Videos 服务已停止；此选项仅用于仍实现该协议的兼容网关。</small></div>
                    <div class="form-field full"><label for="video-base">视频网关地址</label><input class="input code-value" type="url" id="video-base" name="base_url" value="<?= escape_html($configuration['base_url']) ?>" placeholder="https://gateway.example.com"><small>留空时复用已启用的通用网关地址与密钥。填写独立地址时，必须配置该地址的独立密钥。地址填 API 根路径，不含 /v2。</small></div>
                    <div class="form-field full"><label for="video-h3-create">H3 创建路径</label><input class="input code-value" id="video-h3-create" name="h3_create_path" value="<?= escape_html($configuration['h3_create_path']) ?>" required><small>标准路径为 /v2/video_generation；仅 H3 协议使用。</small></div>
                    <div class="form-field full"><label for="video-h3-query">H3 查询路径</label><input class="input code-value" id="video-h3-query" name="h3_query_path" value="<?= escape_html($configuration['h3_query_path']) ?>" required><small>需包含一次 {task_id}；标准路径为 /v2/query/video_generation/{task_id}。</small></div>
                    <div class="form-field full"><label for="video-key">独立网关密钥</label><input class="input code-value" type="password" id="video-key" name="service_key" value="" autocomplete="new-password" placeholder="<?= $configuration['key_configured'] ? '已保存；留空保持原密钥' : '填写视频网关密钥' ?>"><small>密钥加密保存，页面不回显。修改网关地址时需重新填写密钥。</small></div>
                    <div class="form-field"><label for="video-model">视频模型名称</label><input class="input code-value" id="video-model" name="model" value="<?= escape_html($configuration['model']) ?>" maxlength="120" required><small>填写所选协议对应的网关模型名称或别名。</small></div>
                    <div class="form-field"><label for="video-max-references">最多参考图</label><input class="input" type="number" id="video-max-references" name="max_references" min="1" max="9" step="1" value="<?= (int) $configuration['max_references'] ?>" required><small>官方 H3 单次最多支持 9 张参考图。</small></div>
                    <div class="form-field"><label for="video-price-768p">768P 每秒点数</label><input class="input" type="number" id="video-price-768p" name="price_768p" min="0" max="1000000" step="1" value="<?= escape_html($configuration['price_768p']) ?>" required><small>0 表示不提供 768P。</small></div>
                    <div class="form-field"><label for="video-price-2k">2K 每秒点数</label><input class="input" type="number" id="video-price-2k" name="price_2k" min="0" max="1000000" step="1" value="<?= escape_html($configuration['price_2k']) ?>" required><small>0 表示不提供 2K。</small></div>
                    <div class="form-field"><label for="video-price-openai-720">兼容协议 720 级每秒点数</label><input class="input" type="number" id="video-price-openai-720" name="price_openai_720p" min="0" max="1000000" step="1" value="<?= escape_html($configuration['price_openai_720p']) ?>" required><small>对应 720x1280、1280x720；0 表示不提供。</small></div>
                    <div class="form-field"><label for="video-price-openai-1024">兼容协议 1024 级每秒点数</label><input class="input" type="number" id="video-price-openai-1024" name="price_openai_1024p" min="0" max="1000000" step="1" value="<?= escape_html($configuration['price_openai_1024p']) ?>" required><small>对应 1024x1792、1792x1024；0 表示不提供。</small></div>
                    <div class="form-field"><label for="video-timeout">创建请求超时（秒）</label><input class="input" type="number" id="video-timeout" name="timeout_seconds" min="15" max="300" step="1" value="<?= escape_html($configuration['timeout_seconds']) ?>" required><small>超时后先核对上游任务，不自动再次提交。</small></div>
                </div>
                <div class="form-actions"><button class="button primary" type="submit">保存设置</button></div>
            </form>
        </div>
    </section>
    <section class="panel"><div class="panel-header"><div><h3>当前状态</h3></div></div><div class="panel-body">
        <div class="detail-row"><span>商户入口</span><strong><?= $configuration['ready'] ? '已配置并开放' : ($configuration['enabled'] ? '配置待完善' : '未开放') ?></strong></div>
        <div class="detail-row"><span>通用网关复用</span><strong><?= $configuration['sub2api_fallback_available'] ? '可用' : '未配置' ?></strong></div>
        <div class="detail-row"><span>独立密钥</span><strong><?= $configuration['key_configured'] ? '已保存' : '未设置' ?></strong></div>
        <p class="muted">切换协议、网关地址、模型、接口路径或密钥时，请先单独关闭新任务，再完成或核对在途任务。开放前请验证当前网关支持创建、查询和结果下载，并核对多张参考图的实际价格。</p>
    </div></section>
</div>
<?php require __DIR__ . '/../partials/admin_footer.php'; ?>
