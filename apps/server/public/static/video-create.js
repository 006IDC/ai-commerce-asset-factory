(() => {
    'use strict';

    function createLocalPreviewUrl(file) {
        const url = new URL(URL.createObjectURL(file));
        // Only browser-created, same-origin blob URLs belong in local previews.
        if (url.protocol !== 'blob:' || url.origin !== window.location.origin) {
            URL.revokeObjectURL(url.href);
            return '';
        }
        return url.href;
    }

    const root = document.querySelector('[data-video-create]');
    const form = root?.querySelector('[data-video-form]');
    const input = root?.querySelector('[data-video-images]');
    const previews = root?.querySelector('[data-video-previews]');
    const status = root?.querySelector('[data-video-image-status]');
    const error = root?.querySelector('[data-video-image-error]');
    const duration = root?.querySelector('#video-duration');
    const resolution = root?.querySelector('#video-resolution');
    const ratio = root?.querySelector('#video-ratio');
    const ratioNote = root?.querySelector('[data-video-ratio-note]');
    const imageMode = root?.querySelector('[data-video-image-mode]');
    const defaultMode = root?.querySelector('[data-video-default-mode]');
    const cost = root?.querySelector('[data-video-cost]');
    const submit = root?.querySelector('[data-video-submit]');
    const referenceCount = root?.querySelector('[data-video-reference-count]');
    if (!(root instanceof HTMLElement) || !(form instanceof HTMLFormElement) || !(input instanceof HTMLInputElement) || !(previews instanceof HTMLElement)) return;
    if (typeof DataTransfer !== 'function') return;

    const maxReferences = Number(root.dataset.maxReferences) || 9;
    const maxImageBytes = Number(root.dataset.maxImageBytes) || 10485760;
    const maxTotalBytes = Number(root.dataset.maxTotalBytes) || 25165824;
    const creditPerSecond = Number(root.dataset.creditPerSecond) || 0;
    let creditsByResolution = {};
    try { creditsByResolution = JSON.parse(root.dataset.creditsByResolution || '{}') || {}; } catch (_) { creditsByResolution = {}; }
    const accepted = new Set(['image/jpeg', 'image/png', 'image/webp']);
    let files = [];
    let urls = [];

    const showError = (message) => {
        if (!error) return;
        error.textContent = message;
        error.hidden = !message;
    };
    const syncInput = () => {
        const transfer = new DataTransfer();
        files.forEach((file) => transfer.items.add(file));
        input.files = transfer.files;
    };
    const render = () => {
        urls.forEach((url) => URL.revokeObjectURL(url));
        urls = [];
        previews.replaceChildren();
        files.forEach((file, index) => {
            const item = document.createElement('div');
            item.className = 'video-create-thumbnail';
            const image = document.createElement('img');
            const url = createLocalPreviewUrl(file);
            urls.push(url);
            image.src = url;
            image.alt = `参考图片 ${index + 1}`;
            const name = document.createElement('span');
            name.textContent = file.name;
            name.title = file.name;
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.setAttribute('aria-label', `移除参考图片 ${index + 1}：${file.name}`);
            remove.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12"/></svg>';
            remove.addEventListener('click', () => {
                files.splice(index, 1);
                syncInput();
                render();
                showError('');
                input.focus();
            });
            item.append(image, name, remove);
            previews.append(item);
        });
        if (status) {
            const guidance = files.length === maxReferences ? '可移除后更换。' : '可以继续添加或逐张移除。';
            status.textContent = files.length
                ? `已添加 ${files.length} / ${maxReferences} 张参考图片，${guidance}`
                : '还没有添加参考图片，将按文字创作。';
        }
        if (referenceCount instanceof HTMLInputElement) referenceCount.value = String(files.length);
        if (imageMode instanceof HTMLElement) imageMode.hidden = files.length !== 1;
        imageMode?.querySelectorAll('input[type="radio"]').forEach((radio) => { radio.disabled = files.length !== 1; });
        if (defaultMode instanceof HTMLInputElement) defaultMode.disabled = Boolean(imageMode) && files.length === 1;
        updateRatio();
    };

    const updateRatio = () => {
        const firstFrame = files.length === 1 && root.querySelector('input[name="reference_mode"]:checked')?.value === 'first_frame';
        if (ratio instanceof HTMLSelectElement) ratio.disabled = firstFrame || !root.querySelector('[data-video-submit]:not(:disabled)');
        if (ratioNote instanceof HTMLElement) ratioNote.hidden = !firstFrame;
    };
    const updateCost = () => {
        if (!cost || !(duration instanceof HTMLSelectElement)) return;
        const rate = Number(creditsByResolution[resolution?.value] ?? creditPerSecond);
        cost.textContent = `${(rate * Number(duration.value)).toLocaleString('zh-CN')} 点`;
    };

    input.addEventListener('change', () => {
        const incoming = Array.from(input.files || []);
        let message = '';
        for (const file of incoming) {
            if (files.length >= maxReferences) { message = `最多可以添加 ${maxReferences} 张参考图片。`; break; }
            if (!accepted.has(file.type)) { message = `“${file.name}”格式不支持，请选择 JPG、PNG 或 WebP 图片。`; continue; }
            if (file.size > maxImageBytes) { message = `“${file.name}”超过单张大小限制，请换一张图片。`; continue; }
            if (files.some((existing) => existing.name === file.name && existing.size === file.size && existing.lastModified === file.lastModified)) continue;
            if (files.reduce((total, selected) => total + selected.size, 0) + file.size > maxTotalBytes) { message = `图片总大小不能超过 ${Math.floor(maxTotalBytes / 1048576)} MB，请减少图片。`; continue; }
            files.push(file);
        }
        syncInput();
        render();
        showError(message);
    });
    duration?.addEventListener('change', updateCost);
    resolution?.addEventListener('change', updateCost);
    imageMode?.addEventListener('change', updateRatio);
    form.addEventListener('submit', (event) => {
        if (!form.reportValidity()) { event.preventDefault(); return; }
        if (submit instanceof HTMLButtonElement) {
            submit.disabled = true;
            const label = submit.querySelector('span');
            if (label) label.textContent = '正在提交…';
        }
    });
    window.addEventListener('pagehide', () => urls.forEach((url) => URL.revokeObjectURL(url)));
    window.addEventListener('pageshow', (event) => {
        if (!event.persisted) return;
        if (submit instanceof HTMLButtonElement && !input.disabled) {
            submit.disabled = false;
            const label = submit.querySelector('span');
            if (label) label.textContent = '开始生成视频';
        }
        files = Array.from(input.files || []);
        render();
    });
    render();
})();
