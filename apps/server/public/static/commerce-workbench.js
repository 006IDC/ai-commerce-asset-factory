(() => {
    'use strict';

    const root = document.querySelector('.commerce-workbench');
    if (!root) return;

    const categoryRows = root.querySelector('[data-category-rows]');
    const addCategory = root.querySelector('[data-add-category]');
    const confirmDialog = document.querySelector('[data-commerce-confirm-dialog]');
    const confirmTitle = confirmDialog?.querySelector('[data-commerce-confirm-title]');
    const confirmDescription = confirmDialog?.querySelector('[data-commerce-confirm-description]');
    const confirmCancel = confirmDialog?.querySelector('[data-commerce-confirm-cancel]');
    const confirmAccept = confirmDialog?.querySelector('[data-commerce-confirm-accept]');
    let pendingForm = null;
    let pendingSubmitter = null;
    let returnFocus = null;

    const closeConfirmDialog = (restoreFocus = true) => {
        if (!confirmDialog) return;
        if (confirmDialog.open && typeof confirmDialog.close === 'function') confirmDialog.close();
        else confirmDialog.removeAttribute('open');
        document.body.classList.remove('commerce-dialog-open');
        const target = returnFocus;
        pendingForm = null;
        pendingSubmitter = null;
        returnFocus = null;
        if (restoreFocus && target instanceof HTMLElement) target.focus();
    };

    const openConfirmDialog = (form, submitter) => {
        if (!confirmDialog || !confirmTitle || !confirmDescription || !confirmCancel || !confirmAccept) return false;
        pendingForm = form;
        pendingSubmitter = submitter;
        returnFocus = submitter;
        confirmTitle.textContent = submitter.getAttribute('data-confirm-title') || '确认继续此操作？';
        confirmDescription.textContent = submitter.getAttribute('data-confirm-action') || '请核对当前内容后再继续。';
        confirmAccept.textContent = submitter.getAttribute('data-confirm-label') || '确认并继续';
        document.body.classList.add('commerce-dialog-open');
        if (typeof confirmDialog.showModal === 'function') confirmDialog.showModal();
        else confirmDialog.setAttribute('open', '');
        window.requestAnimationFrame(() => confirmCancel.focus());
        return true;
    };

    const updateCategoryButtons = () => {
        if (!categoryRows) return;
        const rows = [...categoryRows.querySelectorAll('.commerce-inline-field')];
        rows.forEach((row) => {
            const button = row.querySelector('[data-remove-category]');
            if (button) button.disabled = rows.length === 1;
        });
    };

    if (categoryRows && addCategory) {
        addCategory.addEventListener('click', () => {
            const first = categoryRows.querySelector('.commerce-inline-field');
            if (!first || categoryRows.children.length >= 8) return;
            const row = first.cloneNode(true);
            const input = row.querySelector('input');
            if (input) input.value = '';
            categoryRows.appendChild(row);
            updateCategoryButtons();
            if (window.lucide) window.lucide.createIcons();
            input?.focus();
        });

        categoryRows.addEventListener('click', (event) => {
            const button = event.target.closest('[data-remove-category]');
            if (!button || button.disabled) return;
            button.closest('.commerce-inline-field')?.remove();
            updateCategoryButtons();
        });
        updateCategoryButtons();
    }

    root.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) return;
        if (form.dataset.commerceConfirmed === 'true') {
            delete form.dataset.commerceConfirmed;
            return;
        }
        const submitter = event.submitter;
        if (!(submitter instanceof HTMLElement) || !submitter.hasAttribute('data-confirm-action')) return;
        event.preventDefault();
        openConfirmDialog(form, submitter);
    });

    confirmCancel?.addEventListener('click', () => closeConfirmDialog(true));
    confirmAccept?.addEventListener('click', () => {
        const form = pendingForm;
        const submitter = pendingSubmitter;
        if (!(form instanceof HTMLFormElement) || !(submitter instanceof HTMLElement)) return;
        form.dataset.commerceConfirmed = 'true';
        closeConfirmDialog(false);
        form.requestSubmit(submitter);
    });
    confirmDialog?.addEventListener('cancel', (event) => {
        event.preventDefault();
        closeConfirmDialog(true);
    });
    confirmDialog?.addEventListener('click', (event) => {
        if (event.target === confirmDialog) closeConfirmDialog(true);
    });
    confirmDialog?.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            event.preventDefault();
            closeConfirmDialog(true);
            return;
        }
        if (event.key !== 'Tab' || !confirmCancel || !confirmAccept) return;
        if (event.shiftKey && document.activeElement === confirmCancel) {
            event.preventDefault();
            confirmAccept.focus();
        } else if (!event.shiftKey && document.activeElement === confirmAccept) {
            event.preventDefault();
            confirmCancel.focus();
        }
    });
})();
