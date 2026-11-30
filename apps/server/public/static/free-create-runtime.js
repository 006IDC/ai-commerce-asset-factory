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

    const form = document.querySelector('[data-free-form]');
    if (!(form instanceof HTMLFormElement)) {
        return;
    }

    const chatFeed = document.querySelector('[data-free-chat-feed]');
    const timeline = chatFeed?.querySelector('.free-chat-timeline');
    const prompt = form.querySelector('[data-free-prompt]');
    const promptCount = form.querySelector('[data-prompt-count]');
    const references = form.querySelector('[data-free-references]');
    const referenceAssetId = form.querySelector('[data-free-reference-asset-id]');
    const referencePreview = form.querySelector('[data-free-reference-preview]');
    const referenceSummary = form.querySelector('[data-free-reference-summary]');
    const quantity = form.querySelector('[data-free-quantity]');
    const quantityOutput = form.querySelector('[data-free-quantity-output]');
    const decrease = form.querySelector('[data-free-quantity-decrease]');
    const increase = form.querySelector('[data-free-quantity-increase]');
    const ratio = form.querySelector('[data-free-ratio]');
    const language = form.querySelector('[data-free-language]');
    const settings = form.querySelector('[data-free-settings]');
    const settingsSummary = form.querySelector('[data-free-settings-summary]');
    const cost = form.querySelector('[data-free-cost]');
    const reason = form.querySelector('[data-free-submit-reason]');
    const availabilityNote = document.querySelector('[data-free-availability-note]');
    const submit = form.querySelector('[data-free-submit]');
    const submission = form.querySelector('[data-submission-id]');
    let initialReference = form.querySelector('[data-free-initial-reference]');
    let selectedFiles = [];
    let previewUrls = [];
    let submitting = false;

    const createSubmissionId = () => {
        if (window.crypto && typeof window.crypto.randomUUID === 'function') {
            return 'free_' + window.crypto.randomUUID().replaceAll('-', '');
        }
        return 'free_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 14);
    };

    const escapeHtml = (value) => String(value || '')
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;')
        .replaceAll("'", '&#039;');

    const selectedText = (select) => select instanceof HTMLSelectElement
        ? (select.options[select.selectedIndex]?.textContent || '').trim()
        : '';
    const hasInitialReference = () => referenceAssetId instanceof HTMLInputElement && referenceAssetId.value !== '';
    const referenceAmount = () => selectedFiles.length + (hasInitialReference() ? 1 : 0);

    const setInputFiles = () => {
        if (!(references instanceof HTMLInputElement) || typeof DataTransfer !== 'function') {
            return;
        }
        const transfer = new DataTransfer();
        selectedFiles.forEach((file) => transfer.items.add(file));
        references.files = transfer.files;
    };

    const renderReferences = () => {
        if (!(referencePreview instanceof HTMLElement)) {
            return;
        }
        previewUrls.forEach((url) => URL.revokeObjectURL(url));
        previewUrls = [];
        referencePreview.replaceChildren();
        if (hasInitialReference() && initialReference instanceof HTMLElement) {
            referencePreview.append(initialReference);
        }
        selectedFiles.forEach((file, index) => {
            const card = document.createElement('div');
            card.className = 'free-composer-reference';
            const image = document.createElement('img');
            const url = createLocalPreviewUrl(file);
            previewUrls.push(url);
            image.src = url;
            image.alt = '本次参考图 ' + (index + 1);
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.setAttribute('aria-label', '移除本次参考图 ' + (index + 1));
            remove.innerHTML = '<i data-lucide="x"></i>';
            remove.addEventListener('click', () => {
                selectedFiles.splice(index, 1);
                setInputFiles();
                renderReferences();
                refresh();
            });
            card.append(image, remove);
            referencePreview.append(card);
        });
        window.lucide?.createIcons();
    };

    const acceptFiles = (files) => {
        const next = [...files];
        if (next.length + (hasInitialReference() ? 1 : 0) > 6) {
            if (referenceSummary) {
                referenceSummary.textContent = '最多添加 6 张参考图，请减少后重试';
                referenceSummary.classList.add('is-error');
            }
            if (references instanceof HTMLInputElement) {
                references.value = '';
            }
            return;
        }
        selectedFiles = next;
        setInputFiles();
        renderReferences();
        refresh();
    };

    const autoSizePrompt = () => {
        if (!(prompt instanceof HTMLTextAreaElement)) {
            return;
        }
        prompt.style.height = 'auto';
        prompt.style.height = Math.min(152, Math.max(48, prompt.scrollHeight)) + 'px';
    };

    const refresh = () => {
        const promptLength = prompt instanceof HTMLTextAreaElement ? [...prompt.value].length : 0;
        const referencesCount = referenceAmount();
        const minimum = Math.max(1, Number(quantity?.dataset.min || 1));
        const maximum = Math.max(minimum, Number(quantity?.dataset.max || 1));
        const amount = Math.max(minimum, Math.min(maximum, Number(quantity?.value || minimum)));
        const hasReferences = referencesCount > 0;
        const unitPrice = Math.max(0, Number(hasReferences ? form.dataset.referenceUnitPrice : form.dataset.textUnitPrice));
        const generationAvailable = (hasReferences ? form.dataset.referenceAvailable : form.dataset.textAvailable) === '1';

        if (quantity instanceof HTMLInputElement) {
            quantity.value = String(amount);
        }
        if (quantityOutput) {
            quantityOutput.textContent = String(amount);
        }
        if (decrease instanceof HTMLButtonElement) {
            decrease.disabled = amount <= minimum;
        }
        if (increase instanceof HTMLButtonElement) {
            increase.disabled = amount >= maximum;
        }
        if (promptCount) {
            promptCount.textContent = String(promptLength);
        }
        if (referenceSummary) {
            referenceSummary.textContent = referencesCount > 0 ? '已选择 ' + referencesCount + ' 张参考图' : '最多添加 6 张参考图';
            referenceSummary.classList.remove('is-error');
        }
        if (settingsSummary) {
            settingsSummary.textContent = selectedText(ratio).split('·')[0].trim() + ' · ' + selectedText(language) + ' · ' + amount + ' 张';
        }
        if (cost) {
            cost.textContent = String(unitPrice * amount);
        }
        if (availabilityNote instanceof HTMLElement) { availabilityNote.hidden = generationAvailable; }
        const promptReady = promptLength >= 4;
        if (reason) {
            reason.textContent = !generationAvailable
                ? '图片生成暂不可用'
                : (!promptReady ? '至少输入 4 个字' : '按成功结果结算');
            reason.classList.toggle('is-error', !generationAvailable);
        }
        if (submit instanceof HTMLButtonElement) {
            submit.disabled = submitting || !promptReady || !generationAvailable;
        }
        autoSizePrompt();
    };

    const parseJsonResponse = async (response) => {
        const body = await response.text();
        let data;
        try {
            data = JSON.parse(body);
        } catch (error) {
            throw new Error('服务器返回异常（HTTP ' + response.status + '）');
        }
        if (!response.ok || !data || !data.ok) {
            const requestError = new Error(data?.message || '请求提交失败');
            requestError.code = data?.errorCode || '';
            throw requestError;
        }
        return data;
    };

    const refreshCsrf = async () => {
        const response = await fetch(form.dataset.csrfEndpoint || '/workspace/csrf-token', {
            credentials: 'same-origin',
            cache: 'no-store',
        });
        const data = await parseJsonResponse(response);
        const token = form.querySelector('input[name="_token"]');
        if (token instanceof HTMLInputElement) {
            token.value = data.token;
        }
        return data.token;
    };

    const sendRequest = async (payload, retry = true) => {
        const controller = typeof AbortController === 'function' ? new AbortController() : null;
        const timeout = window.setTimeout(() => controller?.abort(), 30000);
        try {
            const response = await fetch(form.action, {
                method: 'POST',
                body: payload,
                credentials: 'same-origin',
                cache: 'no-store',
                signal: controller?.signal,
                headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
            });
            if (response.status === 419 && retry) {
                payload.set('_token', await refreshCsrf());
                return sendRequest(payload, false);
            }
            return await parseJsonResponse(response);
        } catch (error) {
            if (error?.name === 'AbortError') {
                const uncertain = new Error('服务器响应超时，暂未确认是否已经接收。');
                uncertain.code = 'submission_unconfirmed';
                throw uncertain;
            }
            if (error instanceof TypeError) {
                const disconnected = new Error('网络连接中断，暂未确认是否已经接收。');
                disconnected.code = 'submission_unconfirmed';
                throw disconnected;
            }
            throw error;
        } finally {
            window.clearTimeout(timeout);
        }
    };

    const optimisticTurn = (submissionId) => {
        if (!(timeline instanceof HTMLElement) || !(prompt instanceof HTMLTextAreaElement)) {
            return null;
        }
        timeline.querySelector('[data-free-chat-submission="' + CSS.escape(submissionId) + '"]')?.remove();
        timeline.querySelector('.free-chat-welcome')?.remove();
        const amount = Math.max(1, Number(quantity?.value || 1));
        const size = selectedText(ratio).split('·')[0].trim();
        const languageLabel = selectedText(language);
        const turn = document.createElement('section');
        turn.className = 'free-chat-turn is-optimistic';
        turn.id = 'free-chat-pending-' + submissionId;
        turn.dataset.freeChatSubmission = submissionId;
        turn.dataset.freeChatStatus = 'queued';
        turn.innerHTML = '<div class="free-chat-row is-user">'
            + '<span class="free-chat-avatar is-user" aria-hidden="true">你</span><div class="free-chat-message"><strong>你</strong>'
            + '<div class="free-chat-bubble"><div class="free-chat-references" data-optimistic-references></div><p>'
            + escapeHtml(prompt.value.trim()).replaceAll('\n', '<br>') + '</p><small>'
            + escapeHtml(size) + ' · ' + amount + ' 张 · ' + escapeHtml(languageLabel) + ' · 刚刚</small></div></div></div>'
            + '<div class="free-chat-row is-assistant"><span class="free-chat-avatar is-assistant" aria-hidden="true"><i data-lucide="sparkles"></i></span>'
            + '<div class="free-chat-message"><div class="free-chat-assistant-heading"><strong>创作助手</strong><span class="badge queued" data-free-chat-status-label>发送中</span></div>'
            + '<div class="free-chat-bubble free-chat-result-bubble"><div class="free-chat-thinking"><span aria-hidden="true"><i></i><i></i><i></i></span><strong data-free-chat-progress-message>正在发送这次创作需求</strong></div>'
            + '<div class="free-chat-progress"><span><i data-free-chat-progress-bar style="width:0%"></i></span><b data-free-chat-progress-count>0/' + amount + ' · 0%</b></div><small>发送成功后会继续在后台生成。</small></div></div></div>';

        const optimisticReferences = turn.querySelector('[data-optimistic-references]');
        const initialImage = initialReference?.querySelector('img');
        if (optimisticReferences instanceof HTMLElement && initialImage instanceof HTMLImageElement && hasInitialReference()) {
            const image = document.createElement('img');
            image.src = initialImage.currentSrc || initialImage.src;
            image.alt = '本次参考图 1';
            optimisticReferences.append(image);
        }
        selectedFiles.forEach((file, index) => {
            if (!(optimisticReferences instanceof HTMLElement)) {
                return;
            }
            const image = document.createElement('img');
            const url = createLocalPreviewUrl(file);
            image.src = url;
            image.alt = '本次参考图 ' + (index + (hasInitialReference() ? 2 : 1));
            image.addEventListener('load', () => URL.revokeObjectURL(url), {once: true});
            optimisticReferences.append(image);
        });
        if (optimisticReferences instanceof HTMLElement && !optimisticReferences.children.length) {
            optimisticReferences.remove();
        }
        timeline.append(turn);
        window.lucide?.createIcons();
        window.requestAnimationFrame(() => turn.scrollIntoView({block: 'end', behavior: 'smooth'}));
        return turn;
    };

    const replaceOptimisticBubble = (turn, label, stateClass, icon, title, message) => {
        if (!(turn instanceof HTMLElement)) {
            return;
        }
        turn.classList.remove('is-optimistic');
        turn.dataset.freeChatStatus = stateClass;
        const status = turn.querySelector('[data-free-chat-status-label]');
        if (status) {
            status.className = 'badge ' + (stateClass === 'unconfirmed' ? 'queued' : stateClass);
            status.textContent = label;
        }
        const bubble = turn.querySelector('.free-chat-result-bubble');
        if (bubble) {
            bubble.innerHTML = '<div class="free-chat-failure"><i data-lucide="' + icon + '"></i><span><strong>' + escapeHtml(title) + '</strong><small>' + escapeHtml(message) + '</small></span></div>';
        }
        window.lucide?.createIcons();
    };

    const clearComposer = () => {
        if (prompt instanceof HTMLTextAreaElement) {
            prompt.value = '';
        }
        selectedFiles = [];
        if (references instanceof HTMLInputElement) {
            references.value = '';
        }
        if (referenceAssetId instanceof HTMLInputElement) {
            referenceAssetId.value = '';
        }
        initialReference = null;
        if (submission instanceof HTMLInputElement) {
            submission.value = createSubmissionId();
        }
        renderReferences();
        refresh();
    };

    prompt?.addEventListener('input', refresh);
    references?.addEventListener('change', () => acceptFiles(references.files || []));
    [ratio, language, quantity].forEach((control) => control?.addEventListener('change', refresh));
    decrease?.addEventListener('click', () => {
        if (quantity instanceof HTMLInputElement) {
            quantity.value = String(Number(quantity.value || 1) - 1);
            quantity.dispatchEvent(new Event('change', {bubbles: true}));
        }
    });
    increase?.addEventListener('click', () => {
        if (quantity instanceof HTMLInputElement) {
            quantity.value = String(Number(quantity.value || 1) + 1);
            quantity.dispatchEvent(new Event('change', {bubbles: true}));
        }
    });
    form.querySelector('[data-free-initial-reference-remove]')?.addEventListener('click', () => {
        if (referenceAssetId instanceof HTMLInputElement) {
            referenceAssetId.value = '';
        }
        initialReference = null;
        renderReferences();
        refresh();
    });

    document.querySelectorAll('[data-free-example]').forEach((button) => {
        button.addEventListener('click', () => {
            if (prompt instanceof HTMLTextAreaElement) {
                prompt.value = button.dataset.freeExample || '';
                refresh();
                prompt.focus();
            }
        });
    });

    document.querySelectorAll('[data-free-reuse-turn]').forEach((button) => {
        button.addEventListener('click', () => {
            if (prompt instanceof HTMLTextAreaElement) {
                prompt.value = button.dataset.reusePrompt || '';
            }
            if (ratio instanceof HTMLSelectElement && button.dataset.reuseOutputPreset) {
                ratio.value = button.dataset.reuseOutputPreset;
                ratio.dispatchEvent(new Event('change', {bubbles: true}));
                ratio.dispatchEvent(new Event('web-select-sync'));
            }
            if (language instanceof HTMLSelectElement && button.dataset.reuseLanguage) {
                language.value = button.dataset.reuseLanguage;
                language.dispatchEvent(new Event('change', {bubbles: true}));
                language.dispatchEvent(new Event('web-select-sync'));
            }
            if (quantity instanceof HTMLInputElement) {
                quantity.value = button.dataset.reuseQuantity || '1';
                quantity.dispatchEvent(new Event('change', {bubbles: true}));
            }
            refresh();
            form.scrollIntoView({block: 'center', behavior: 'smooth'});
            window.setTimeout(() => prompt?.focus(), 220);
        });
    });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        refresh();
        if (submitting || !form.reportValidity() || !(submit instanceof HTMLButtonElement) || submit.disabled) {
            return;
        }
        if (submission instanceof HTMLInputElement && submission.value === '') {
            submission.value = createSubmissionId();
        }
        const turn = optimisticTurn(submission?.value || createSubmissionId());
        const payload = new FormData(form);
        submitting = true;
        form.dataset.submitting = '1';
        submit.disabled = true;
        submit.setAttribute('aria-busy', 'true');
        try {
            const data = await sendRequest(payload, true);
            const jobId = String(data.jobId || '');
            if (!jobId) {
                throw new Error('任务已接收，但没有返回可查看的记录。');
            }
            if (turn instanceof HTMLElement) {
                turn.classList.remove('is-optimistic');
                turn.id = 'free-chat-job-' + jobId;
                turn.dataset.freeChatJob = jobId;
                turn.dataset.freeChatStatus = data.status || 'queued';
                const status = turn.querySelector('[data-free-chat-status-label]');
                if (status) {
                    status.className = 'badge ' + (data.status || 'queued');
                    status.textContent = data.duplicate ? '已恢复' : '已提交';
                }
                const progressMessage = turn.querySelector('[data-free-chat-progress-message]');
                if (progressMessage) {
                    progressMessage.textContent = data.progressMessage || '已进入生成队列';
                }
            }
            clearComposer();
            document.dispatchEvent(new CustomEvent('global-task-refresh'));
            document.dispatchEvent(new CustomEvent('free-chat-poll'));
        } catch (error) {
            if (error?.code === 'submission_unconfirmed') {
                replaceOptimisticBubble(turn, '待确认', 'unconfirmed', 'wifi-off', '暂未确认是否已经接收', '输入和参考图仍保留。再次发送会沿用同一标识核对原任务，不会重复创建。');
            } else {
                replaceOptimisticBubble(turn, '发送失败', 'failed', 'circle-alert', '这条需求没有发送成功', error?.message || '请检查后重新发送。');
            }
        } finally {
            submitting = false;
            delete form.dataset.submitting;
            submit.removeAttribute('aria-busy');
            refresh();
        }
    });

    settings?.addEventListener('toggle', () => {
        if (settings.open) {
            window.setTimeout(() => settings.querySelector('.web-select-trigger')?.focus(), 0);
        }
    });

    if (submission instanceof HTMLInputElement && submission.value === '') {
        submission.value = createSubmissionId();
    }
    renderReferences();
    refresh();
})();
