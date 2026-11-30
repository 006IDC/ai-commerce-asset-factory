(function () {
    'use strict';

    var webSelectSequence = 0;
    function enhanceWebSelect(select) {
        if (!select || select.getAttribute('data-web-select-ready') === '1') {
            return;
        }
        select.setAttribute('data-web-select-ready', '1');
        select.classList.add('web-select-native');
        var shell = document.createElement('span');
        shell.className = 'web-select';
        var trigger = document.createElement('button');
        trigger.type = 'button';
        trigger.className = 'web-select-trigger';
        trigger.setAttribute('aria-haspopup', 'listbox');
        trigger.setAttribute('aria-expanded', 'false');
        var label = document.createElement('span');
        var chevron = document.createElement('i');
        chevron.setAttribute('data-lucide', 'chevron-down');
        trigger.appendChild(label);
        trigger.appendChild(chevron);
        var list = document.createElement('span');
        var listId = 'free-web-select-' + (++webSelectSequence);
        list.id = listId;
        list.className = 'web-select-list';
        list.setAttribute('role', 'listbox');
        list.setAttribute('aria-label', select.getAttribute('data-web-select-label') || select.getAttribute('aria-label') || '选择');
        trigger.setAttribute('aria-controls', listId);
        list.hidden = true;
        shell.appendChild(trigger);
        shell.appendChild(list);
        select.insertAdjacentElement('afterend', shell);

        function close(restoreFocus) {
            list.hidden = true;
            list.style.maxHeight = '';
            trigger.setAttribute('aria-expanded', 'false');
            shell.classList.remove('is-open');
            shell.classList.remove('is-upward');
            if (restoreFocus) { trigger.focus(); }
        }
        function availableOptions() {
            return Array.prototype.filter.call(select.options, function (option) {
                return !option.disabled && !option.hidden;
            });
        }
        function choices() {
            return Array.prototype.slice.call(list.querySelectorAll('[role="option"]'));
        }
        function focusChoice(position) {
            var items = choices();
            if (!items.length) { return; }
            var safe = Math.max(0, Math.min(items.length - 1, position));
            items.forEach(function (item, index) { item.tabIndex = index === safe ? 0 : -1; });
            items[safe].focus();
        }
        function open(focusSelected) {
            if (select.disabled) { return; }
            document.querySelectorAll('.web-select.is-open').forEach(function (current) {
                if (current !== shell) {
                    var currentList = current.querySelector('.web-select-list');
                    var currentTrigger = current.querySelector('.web-select-trigger');
                    if (currentList) { currentList.hidden = true; }
                    if (currentTrigger) { currentTrigger.setAttribute('aria-expanded', 'false'); }
                    current.classList.remove('is-open');
                }
            });
            list.hidden = false;
            trigger.setAttribute('aria-expanded', 'true');
            shell.classList.add('is-open');
            var triggerRect = trigger.getBoundingClientRect();
            var viewportHeight = window.visualViewport ? window.visualViewport.height : window.innerHeight;
            var availableBelow = Math.max(0, viewportHeight - triggerRect.bottom - 16);
            var availableAbove = Math.max(0, triggerRect.top - 16);
            var openUpward = availableBelow < 180 && availableAbove > availableBelow;
            var available = openUpward ? availableAbove : availableBelow;
            shell.classList.toggle('is-upward', openUpward);
            list.style.maxHeight = Math.max(44, Math.min(280, available)) + 'px';
            if (focusSelected) {
                var items = choices();
                var selectedIndex = Math.max(0, items.findIndex(function (item) { return item.getAttribute('aria-selected') === 'true'; }));
                focusChoice(selectedIndex);
            }
        }
        function rebuild() {
            list.innerHTML = '';
            availableOptions().forEach(function (option) {
                var choice = document.createElement('button');
                choice.type = 'button';
                choice.tabIndex = -1;
                choice.setAttribute('role', 'option');
                choice.setAttribute('aria-selected', option.selected ? 'true' : 'false');
                choice.textContent = option.textContent.trim();
                choice.title = choice.textContent;
                choice.addEventListener('click', function (event) {
                    event.preventDefault();
                    event.stopPropagation();
                    select.value = option.value;
                    select.dispatchEvent(new Event('change', {bubbles: true}));
                    close(true);
                });
                list.appendChild(choice);
            });
            var selected = select.options[select.selectedIndex];
            label.textContent = selected ? selected.textContent.trim() : '请选择';
            trigger.disabled = select.disabled;
            trigger.title = label.textContent;
            trigger.setAttribute('aria-label', (select.getAttribute('data-web-select-label') || select.getAttribute('aria-label') || '选择') + '：' + label.textContent);
        }
        trigger.addEventListener('click', function (event) {
            event.preventDefault();
            event.stopPropagation();
            if (list.hidden) { open(true); } else { close(false); }
        });
        trigger.addEventListener('keydown', function (event) {
            if (['ArrowDown', 'ArrowUp', 'Home', 'End'].indexOf(event.key) === -1) { return; }
            event.preventDefault();
            event.stopPropagation();
            open(false);
            var items = choices();
            var selectedIndex = Math.max(0, items.findIndex(function (item) { return item.getAttribute('aria-selected') === 'true'; }));
            focusChoice(event.key === 'End' ? items.length - 1 : (event.key === 'ArrowUp' ? Math.max(0, selectedIndex - 1) : (event.key === 'ArrowDown' ? Math.min(items.length - 1, selectedIndex + 1) : 0)));
        });
        shell.addEventListener('keydown', function (event) {
            var items = choices();
            var index = items.indexOf(document.activeElement);
            if (event.key === 'Escape') {
                event.preventDefault();
                close(true);
            } else if (!list.hidden && ['ArrowDown', 'ArrowUp', 'Home', 'End'].indexOf(event.key) !== -1) {
                event.preventDefault();
                if (event.key === 'Home') { focusChoice(0); return; }
                if (event.key === 'End') { focusChoice(items.length - 1); return; }
                focusChoice((index + (event.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length);
            } else if (!list.hidden && index >= 0 && (event.key === 'Enter' || event.key === ' ')) {
                event.preventDefault();
                items[index].click();
            } else if (event.key === 'Tab') {
                close(false);
            }
        });
        shell.addEventListener('focusout', function () {
            window.setTimeout(function () {
                if (!shell.contains(document.activeElement)) { close(false); }
            }, 0);
        });
        document.addEventListener('click', function (event) {
            if (!shell.contains(event.target)) { close(false); }
        });
        select.addEventListener('change', rebuild);
        select.addEventListener('web-select-sync', rebuild);
        if (typeof MutationObserver === 'function') {
            new MutationObserver(rebuild).observe(select, {attributes: true, childList: true, subtree: true});
        }
        rebuild();
        if (window.lucide && typeof window.lucide.createIcons === 'function') {
            window.lucide.createIcons();
        }
    }

    function enhanceQuantityPicker(picker) {
        if (!picker || picker.getAttribute('data-quantity-ready') === '1') {
            return;
        }
        var quick = picker.querySelector('[data-quantity-quick]');
        var custom = picker.querySelector('[data-quantity-custom]');
        var customUnit = picker.querySelector('[data-quantity-custom-unit]');
        var valueInput = picker.querySelector('[data-quantity-value]');
        if (!quick || !valueInput) {
            return;
        }
        picker.setAttribute('data-quantity-ready', '1');
        var max = Math.max(1, parseInt(picker.getAttribute('data-quantity-max') || '1', 10));
        var customMin = custom ? Math.max(1, parseInt(custom.min || '5', 10)) : max;

        function normalized(value, fallback) {
            var parsed = parseInt(value, 10);
            if (!Number.isFinite(parsed)) {
                parsed = fallback;
            }
            return Math.max(1, Math.min(max, parsed));
        }

        var lastValid = normalized(valueInput.value, 1);
        var customStart = Math.max(customMin, lastValid);

        function syncControls() {
            var current = normalized(valueInput.value, 1);
            valueInput.value = String(current);
            var quickOption = quick.querySelector('option[value="' + current + '"]');
            var usesCustom = !quickOption && Boolean(custom);
            quick.value = usesCustom ? 'custom' : String(current);
            quick.disabled = valueInput.disabled;
            if (custom) {
                custom.hidden = !usesCustom;
                if (customUnit) { customUnit.hidden = !usesCustom; }
                custom.disabled = valueInput.disabled || !usesCustom;
                if (usesCustom) {
                    custom.value = String(Math.max(customMin, current));
                }
            }
            quick.dispatchEvent(new Event('web-select-sync'));
        }

        function commit(value) {
            valueInput.value = String(normalized(value, customMin));
            lastValid = normalized(valueInput.value, lastValid);
            valueInput.dispatchEvent(new Event('change', {bubbles: true}));
        }

        quick.addEventListener('change', function () {
            if (quick.value !== 'custom' || !custom) {
                commit(quick.value);
                return;
            }
            custom.hidden = false;
            if (customUnit) { customUnit.hidden = false; }
            custom.disabled = valueInput.disabled;
            customStart = Math.max(customMin, lastValid);
            custom.value = String(customStart);
            commit(customStart);
            window.requestAnimationFrame(function () {
                if (!custom.disabled) {
                    custom.focus();
                    custom.select();
                }
            });
        });

        if (custom) {
            custom.addEventListener('input', function () {
                if (custom.value === '') {
                    return;
                }
                var parsed = parseInt(custom.value, 10);
                if (Number.isFinite(parsed) && parsed >= customMin && parsed <= max) {
                    commit(parsed);
                }
            });
            function finishCustom() {
                if (custom.value === '') {
                    custom.value = String(Math.max(customMin, lastValid));
                }
                var count = Math.max(customMin, normalized(custom.value, customMin));
                custom.value = String(count);
                commit(count);
            }
            custom.addEventListener('change', finishCustom);
            custom.addEventListener('blur', finishCustom);
            custom.addEventListener('keydown', function (event) {
                if (event.key === 'Enter') {
                    event.preventDefault();
                    finishCustom();
                    custom.blur();
                } else if (event.key === 'Escape') {
                    event.preventDefault();
                    custom.value = String(customStart);
                    commit(customStart);
                    custom.blur();
                }
            });
        }

        valueInput.addEventListener('change', syncControls);
        syncControls();
        enhanceWebSelect(quick);
    }

    function enhanceQuantityPickers(root) {
        (root || document).querySelectorAll('[data-quantity-picker]').forEach(enhanceQuantityPicker);
    }

    function enhanceDeclaredSelects(root) {
        (root || document).querySelectorAll('select[data-web-select]').forEach(enhanceWebSelect);
    }

    window.CommercialSelect = Object.freeze({
        enhance: enhanceWebSelect,
        enhanceDeclared: enhanceDeclaredSelects,
        enhanceQuantityPickers: enhanceQuantityPickers
    });

    document.addEventListener('DOMContentLoaded', function () {
        enhanceDeclaredSelects(document);
        enhanceQuantityPickers(document);
    });
}());
