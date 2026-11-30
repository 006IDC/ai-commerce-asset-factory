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

    const draftKey = 'asset-factory-product-suite-v2';
    try {
        const draft = JSON.parse(window.sessionStorage.getItem(draftKey) || 'null');
        if (draft && draft.source === 'landing_product_suite') {
            const brief = document.querySelector('[name="task_brief"]');
            const platform = document.querySelector('[name="platform"]');
            const language = document.querySelector('[name="language"]');
            if (brief instanceof HTMLTextAreaElement && brief.value === '') {
                brief.value = String(draft.creativeBrief || '').slice(0, 1200);
            }
            if (platform instanceof HTMLSelectElement && [...platform.options].some((option) => option.value === draft.platform)) {
                platform.value = draft.platform;
            }
            if (language instanceof HTMLSelectElement && [...language.options].some((option) => option.value === draft.language)) {
                language.value = draft.language;
            }
            window.sessionStorage.removeItem(draftKey);
        }
    } catch (error) {
        window.sessionStorage.removeItem(draftKey);
    }

    const briefForm = document.querySelector('[data-brief-form]');
    const briefEditor = document.querySelector('[data-brief-editor]');
    const briefComplete = document.querySelector('[data-brief-complete]');
    const briefEdit = document.querySelector('[data-brief-edit]');
    const switcher = document.querySelector('[data-brief-switch]');
    let briefSubmitting = false;
    let selectedFiles = [];
    let previewUrls = [];

    const briefSnapshot = () => {
        if (!(briefForm instanceof HTMLFormElement)) {
            return '';
        }
        const values = [];
        briefForm.querySelectorAll('input:not([type="file"]), textarea, select').forEach((control) => {
            if (!(control instanceof HTMLInputElement || control instanceof HTMLTextAreaElement || control instanceof HTMLSelectElement)) {
                return;
            }
            if (control instanceof HTMLInputElement && ['checkbox', 'radio'].includes(control.type)) {
                values.push(`${control.name}:${control.checked ? control.value : ''}`);
            } else if (control.name !== '_token') {
                values.push(`${control.name}:${control.value}`);
            }
        });
        return values.join('\u001f');
    };
    const initialBriefSnapshot = briefSnapshot();
    const briefIsDirty = () => briefForm?.dataset.restoredDraft === '1' || briefSnapshot() !== initialBriefSnapshot || selectedFiles.length > 0;

    briefEdit?.addEventListener('click', () => {
        if (briefEditor instanceof HTMLElement) {
            briefEditor.hidden = false;
        }
        if (briefComplete instanceof HTMLElement) {
            briefComplete.hidden = true;
        }
        const firstField = briefEditor?.querySelector('[name="name"]');
        if (firstField instanceof HTMLElement) {
            window.requestAnimationFrame(() => firstField.focus());
        }
    });

    if (switcher instanceof HTMLSelectElement) {
        let previousValue = switcher.value;
        switcher.addEventListener('change', () => {
            const nextValue = switcher.value;
            if (briefIsDirty() && !window.confirm('当前未保存内容将丢失，确定切换商品吗？')) {
                switcher.value = previousValue;
                switcher.dispatchEvent(new Event('web-select-sync'));
                return;
            }
            previousValue = nextValue;
            briefSubmitting = true;
            window.location.assign(nextValue === 'new' ? '/workspace/generate?new=1' : `/workspace/generate?brief_id=${encodeURIComponent(nextValue)}`);
        });
    }

    briefForm?.addEventListener('submit', () => {
        briefSubmitting = true;
    });
    window.addEventListener('beforeunload', (event) => {
        if (!briefSubmitting && briefIsDirty()) {
            event.preventDefault();
            event.returnValue = '';
        }
    });

    const referenceArea = document.querySelector('[data-reference-area]');
    const referenceInput = document.querySelector('[data-reference-input]');
    const referencePreview = document.querySelector('[data-reference-preview]');
    const referenceSummary = document.querySelector('[data-reference-summary]');
    const dropzone = document.querySelector('[data-reference-dropzone]');

    const keptExistingCount = () => [...document.querySelectorAll('[data-existing-reference]')]
        .filter((card) => !card.classList.contains('is-removed')).length;
    const setInputFiles = () => {
        if (!(referenceInput instanceof HTMLInputElement) || typeof DataTransfer !== 'function') {
            return;
        }
        const transfer = new DataTransfer();
        selectedFiles.forEach((file) => transfer.items.add(file));
        referenceInput.files = transfer.files;
    };
    const updateReferenceSummary = (message = '') => {
        if (!referenceSummary) {
            return;
        }
        const total = keptExistingCount() + selectedFiles.length;
        referenceSummary.textContent = message || (total > 0 ? `共 ${total} 张参考图` : '尚未选择图片');
        referenceSummary.classList.toggle('is-error', message !== '');
        briefForm?.dispatchEvent(new Event('input', { bubbles: true }));
    };
    const clearPreviewUrls = () => {
        previewUrls.forEach((url) => URL.revokeObjectURL(url));
        previewUrls = [];
    };
    const renderReferencePreview = () => {
        if (!(referencePreview instanceof HTMLElement)) {
            return;
        }
        clearPreviewUrls();
        referencePreview.replaceChildren();
        selectedFiles.forEach((file, index) => {
            const card = document.createElement('div');
            card.className = 'suite-reference-card';
            const image = document.createElement('img');
            const url = createLocalPreviewUrl(file);
            previewUrls.push(url);
            image.src = url;
            image.alt = `新选择商品参考图 ${index + 1}`;
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.setAttribute('aria-label', `移除新选择参考图 ${index + 1}`);
            remove.innerHTML = '<i data-lucide="x"></i>';
            remove.addEventListener('click', () => {
                selectedFiles.splice(index, 1);
                setInputFiles();
                renderReferencePreview();
                updateReferenceSummary();
            });
            card.append(image, remove);
            referencePreview.append(card);
        });
        if (window.lucide) {
            window.lucide.createIcons();
        }
    };
    const acceptFiles = (files) => {
        const next = [...files];
        if (keptExistingCount() + next.length > 6) {
            selectedFiles = [];
            if (referenceInput instanceof HTMLInputElement) {
                referenceInput.value = '';
            }
            renderReferencePreview();
            updateReferenceSummary('每份商品最多保留 6 张参考图，请减少后重试');
            return;
        }
        selectedFiles = next;
        setInputFiles();
        renderReferencePreview();
        updateReferenceSummary();
    };

    referenceInput?.addEventListener('change', () => acceptFiles(referenceInput.files || []));
    document.querySelectorAll('[data-existing-reference-toggle]').forEach((button) => {
        button.addEventListener('click', () => {
            const card = button.closest('[data-existing-reference]');
            const checkbox = card?.querySelector('[data-existing-reference-remove]');
            if (!(card instanceof HTMLElement) || !(checkbox instanceof HTMLInputElement)) {
                return;
            }
            checkbox.checked = !checkbox.checked;
            card.classList.toggle('is-removed', checkbox.checked);
            button.setAttribute('aria-pressed', checkbox.checked ? 'true' : 'false');
            const savedCount = Number(referenceArea?.dataset.savedReferenceCount || 0);
            const index = [...document.querySelectorAll('[data-existing-reference]')].indexOf(card) + 1;
            button.setAttribute('aria-label', `${checkbox.checked ? '恢复' : '移除'}已保存参考图 ${Math.min(savedCount, index)}`);
            updateReferenceSummary();
        });
    });
    ['dragenter', 'dragover'].forEach((type) => dropzone?.addEventListener(type, (event) => {
        event.preventDefault();
        dropzone.classList.add('is-dragging');
    }));
    ['dragleave', 'drop'].forEach((type) => dropzone?.addEventListener(type, () => dropzone.classList.remove('is-dragging')));
    dropzone?.addEventListener('drop', (event) => {
        event.preventDefault();
        if (event.dataTransfer?.files) {
            acceptFiles(event.dataTransfer.files);
        }
    });

    const form = document.querySelector('[data-suite-form]');
    if (!(form instanceof HTMLFormElement)) {
        return;
    }
    const unitPrice = Math.max(0, Number(form.dataset.unitPrice || 0));
    const batchLimit = Math.max(1, Number(form.dataset.batchLimit || 1));
    const generationAvailable = form.dataset.generationAvailable === '1';
    const countOutput = document.querySelector('[data-suite-count]');
    const costOutputs = document.querySelectorAll('[data-suite-cost], [data-suite-mobile-cost]');
    const typeOutput = document.querySelector('[data-summary-types]');
    const platform = form.querySelector('[data-suite-platform]');
    const language = form.querySelector('[data-suite-language]');
    const ratio = form.querySelector('[data-suite-ratio]');
    const platformOutput = document.querySelector('[data-summary-platform]');
    const languageOutput = document.querySelector('[data-summary-language]');
    const ratioOutput = document.querySelector('[data-summary-ratio]');
    const limitNote = form.querySelector('[data-suite-limit-note]');
    const reason = document.querySelector('[data-suite-submit-reason]');
    const submit = document.querySelector('[data-suite-submit]');
    const submitLabel = document.querySelector('[data-suite-submit-label]');

    const createSubmissionId = () => {
        if (window.crypto && typeof window.crypto.randomUUID === 'function') {
            return `suite_${window.crypto.randomUUID().replaceAll('-', '')}`;
        }
        return `suite_${Date.now().toString(36)}_${Math.random().toString(36).slice(2, 14)}`;
    };
    const selectedText = (select) => select instanceof HTMLSelectElement
        ? (select.options[select.selectedIndex]?.textContent || '').trim()
        : '';
    const shortRatioText = () => selectedText(ratio).split('·')[0].trim();

    const refresh = () => {
        let count = 0;
        const labels = [];
        form.querySelectorAll('[data-suite-type]').forEach((row) => {
            const checkbox = row.querySelector('[data-suite-type-check]');
            const quantity = row.querySelector('[data-suite-quantity]');
            const output = row.querySelector('[data-suite-quantity-output]');
            const decrease = row.querySelector('[data-suite-quantity-decrease]');
            const increase = row.querySelector('[data-suite-quantity-increase]');
            const selected = checkbox instanceof HTMLInputElement && checkbox.checked;
            const minimum = Math.max(1, Number(quantity?.dataset.min || 1));
            const maximum = Math.max(minimum, Number(quantity?.dataset.max || 4));
            const amount = Math.max(minimum, Math.min(maximum, Number(quantity?.value || minimum)));
            if (quantity instanceof HTMLInputElement) {
                quantity.value = String(amount);
            }
            if (output) {
                output.textContent = String(amount);
            }
            if (decrease instanceof HTMLButtonElement) {
                decrease.disabled = !selected || amount <= minimum;
            }
            if (increase instanceof HTMLButtonElement) {
                increase.disabled = !selected || amount >= maximum;
            }
            row.classList.toggle('is-selected', selected);
            if (selected) {
                count += amount;
                const label = row.querySelector('.suite-type-choice strong')?.textContent?.trim();
                if (label) {
                    labels.push(`${label}${amount > 1 ? ` ×${amount}` : ''}`);
                }
            }
        });

        if (countOutput) {
            countOutput.textContent = String(count);
        }
        costOutputs.forEach((output) => {
            output.textContent = String(count * unitPrice);
        });
        if (typeOutput) {
            typeOutput.textContent = labels.length > 0 ? labels.join('、') : '尚未选择';
        }
        if (platformOutput) {
            platformOutput.textContent = selectedText(platform);
        }
        if (languageOutput) {
            languageOutput.textContent = selectedText(language);
        }
        if (ratioOutput) {
            ratioOutput.textContent = shortRatioText();
        }
        if (submitLabel) {
            submitLabel.textContent = count > 0 ? `生成 ${count} 张图片` : '请选择图片类型';
        }

        const overLimit = count > batchLimit;
        if (limitNote) {
            limitNote.classList.toggle('is-error', overLimit);
        }
        if (reason) {
            reason.textContent = briefIsDirty()
                ? '商品资料已修改，请先保存再生成。'
                : !generationAvailable
                ? '图片生成暂不可用，请稍后再试。'
                : count === 0
                    ? '请至少选择一种要生成的图片。'
                    : overLimit
                        ? `单次最多生成 ${batchLimit} 张，请减少图片类型或张数。`
                        : '实际只按成功结果结算。';
        }
        if (submit instanceof HTMLButtonElement) {
            submit.disabled = briefIsDirty() || !generationAvailable || count === 0 || overLimit;
        }
    };

    form.querySelectorAll('[data-suite-type-check]').forEach((control) => control.addEventListener('change', refresh));
    form.querySelectorAll('[data-suite-quantity-decrease], [data-suite-quantity-increase]').forEach((button) => {
        button.addEventListener('click', () => {
            const row = button.closest('[data-suite-type]');
            const quantity = row?.querySelector('[data-suite-quantity]');
            if (!(quantity instanceof HTMLInputElement)) {
                return;
            }
            const direction = button.hasAttribute('data-suite-quantity-increase') ? 1 : -1;
            quantity.value = String(Number(quantity.value || 1) + direction);
            quantity.dispatchEvent(new Event('change', {bubbles: true}));
        });
    });
    form.querySelectorAll('[data-suite-quantity], [data-suite-platform], [data-suite-language], [data-suite-ratio]')
        .forEach((control) => control.addEventListener('change', refresh));
    form.addEventListener('submit', (event) => {
        refresh();
        if (!(submit instanceof HTMLButtonElement) || submit.disabled) {
            event.preventDefault();
            return;
        }
        const field = form.querySelector('[data-submission-id]');
        if (field instanceof HTMLInputElement && field.value === '') {
            field.value = createSubmissionId();
        }
    });
    briefForm?.addEventListener('input', refresh);
    briefForm?.addEventListener('change', refresh);
    refresh();
})();
