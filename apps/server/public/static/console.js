function safeImageUrl(value) {
    var text = String(value || '').trim();
    if (!text) return '';
    try {
        var url = new URL(text, window.location.href);
        if ((url.protocol === 'http:' || url.protocol === 'https:') && !url.username && !url.password) return url.href;
        // Local previews stay images; these URLs must never be reused as navigation links.
        if (url.protocol === 'blob:' && url.origin === window.location.origin) return url.href;
        if (/^data:image\/[a-z0-9.+-]+(?:;[^,]*)?,/i.test(text)) return url.href;
    } catch (error) {
        // Invalid image locations are left empty rather than interpreted as another URL type.
    }
    return '';
}

document.addEventListener('DOMContentLoaded', function () {
    setupTopNavigationMenus();
    setupDismissibleDetails();
    setupTaskRecordMenus();
    setupHomeAnchorNavigation();
    if (window.lucide) {
        window.lucide.createIcons({
            attrs: {
                'aria-hidden': 'true',
                'stroke-width': 1.8,
            },
        });
    }

    setupStorageForm();
    setupImageFallbacks();
    setupAssetPreview();
    setupConfirmForms();
    setupGeetestForms();
    setupSubmitLoading();
});

function setupDismissibleDetails() {
    var selector = 'details[data-dismiss-on-outside]';
    var details = Array.prototype.slice.call(document.querySelectorAll(selector));
    if (!details.length) {
        return;
    }
    var lastOpenedSummary = null;

    function close(detail) {
        if (detail && detail.open) {
            detail.open = false;
        }
    }

    details.forEach(function (detail) {
        detail.addEventListener('toggle', function () {
            if (!detail.open) {
                return;
            }
            lastOpenedSummary = detail.querySelector(':scope > summary');
            details.forEach(function (candidate) {
                if (candidate !== detail && candidate.open) {
                    close(candidate);
                }
            });
        });
    });

    document.addEventListener('pointerdown', function (event) {
        var target = event.target instanceof Element ? event.target : null;
        if (target && target.closest(selector)) {
            return;
        }
        details.forEach(close);
    });

    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape') {
            return;
        }
        var openDetails = details.filter(function (detail) { return detail.open; });
        if (!openDetails.length) {
            return;
        }
        event.preventDefault();
        openDetails.forEach(close);
        if (lastOpenedSummary && document.contains(lastOpenedSummary)) {
            lastOpenedSummary.focus();
        }
    });
}

function setupTaskRecordMenus() {
    var menus = Array.prototype.slice.call(document.querySelectorAll('.task-record-more'));
    if (!menus.length) {
        return;
    }
    var safeEdge = 12;
    var scheduled = 0;

    function reset(menu) {
        var panel = menu.querySelector(':scope > div');
        if (!panel) {
            return;
        }
        panel.classList.remove('is-viewport-floating', 'opens-up');
        panel.style.removeProperty('left');
        panel.style.removeProperty('top');
        panel.style.removeProperty('max-height');
    }

    function topSafeEdge() {
        var topbar = document.querySelector('.merchant-studio-topbar');
        if (!topbar) {
            return safeEdge;
        }
        return Math.max(safeEdge, Math.ceil(topbar.getBoundingClientRect().bottom) + 8);
    }

    function place(menu) {
        if (!menu.open) {
            reset(menu);
            return;
        }
        var summary = menu.querySelector(':scope > summary');
        var panel = menu.querySelector(':scope > div');
        if (!summary || !panel) {
            return;
        }
        var trigger = summary.getBoundingClientRect();
        var safeTop = topSafeEdge();
        var viewportWidth = document.documentElement.clientWidth;
        var viewportHeight = document.documentElement.clientHeight;
        if (trigger.bottom < safeTop || trigger.top > viewportHeight - safeEdge) {
            menu.open = false;
            return;
        }

        panel.classList.add('is-viewport-floating');
        panel.style.left = safeEdge + 'px';
        panel.style.top = safeTop + 'px';
        panel.style.maxHeight = Math.max(120, viewportHeight - safeTop - safeEdge) + 'px';

        var panelRect = panel.getBoundingClientRect();
        var panelWidth = Math.min(panelRect.width, viewportWidth - safeEdge * 2);
        var panelHeight = Math.min(panel.scrollHeight, viewportHeight - safeTop - safeEdge);
        var spaceBelow = viewportHeight - safeEdge - trigger.bottom;
        var spaceAbove = trigger.top - safeTop;
        var opensUp = spaceBelow < Math.min(panelHeight, 180) && spaceAbove > spaceBelow;
        var available = Math.max(120, opensUp ? spaceAbove - 6 : spaceBelow - 6);
        var left = Math.min(
            Math.max(safeEdge, trigger.right - panelWidth),
            viewportWidth - safeEdge - panelWidth
        );
        var top = opensUp
            ? Math.max(safeTop, trigger.top - Math.min(panelHeight, available) - 6)
            : Math.min(trigger.bottom + 6, viewportHeight - safeEdge - Math.min(panelHeight, available));

        panel.classList.toggle('opens-up', opensUp);
        panel.style.left = Math.round(left) + 'px';
        panel.style.top = Math.round(top) + 'px';
        panel.style.maxHeight = Math.floor(available) + 'px';
    }

    function placeOpenMenus() {
        window.cancelAnimationFrame(scheduled);
        scheduled = window.requestAnimationFrame(function () {
            menus.forEach(place);
        });
    }

    menus.forEach(function (menu) {
        menu.addEventListener('toggle', function () {
            if (!menu.open) {
                reset(menu);
                return;
            }
            window.requestAnimationFrame(function () { place(menu); });
        });
    });
    window.addEventListener('resize', placeOpenMenus);
    window.addEventListener('orientationchange', placeOpenMenus);
    document.addEventListener('scroll', placeOpenMenus, true);
}

function setupTopNavigationMenus() {
    if (!window.matchMedia || !window.matchMedia('(hover: hover) and (pointer: fine)').matches) {
        return;
    }

    document.querySelectorAll('.top-nav-more').forEach(function (menu) {
        var summary = menu.querySelector('summary');
        if (!summary) {
            return;
        }

        menu.addEventListener('mouseenter', function () {
            menu.open = true;
        });
        menu.addEventListener('mouseleave', function () {
            if (!menu.contains(document.activeElement)) {
                menu.open = false;
            }
        });
        menu.addEventListener('focusin', function () {
            menu.open = true;
        });
        menu.addEventListener('focusout', function () {
            window.setTimeout(function () {
                if (!menu.contains(document.activeElement)) {
                    menu.open = false;
                }
            }, 0);
        });
        summary.addEventListener('click', function (event) {
            event.preventDefault();
            menu.open = true;
        });
        summary.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                menu.open = false;
                summary.focus();
            }
        });
    });
}
function setupHomeAnchorNavigation() {
    if (!document.body.classList.contains('home-body')) {
        return;
    }

    var links = Array.prototype.slice.call(document.querySelectorAll('.workspace-primary-nav a[href^="#"]'));
    if (!links.length) {
        return;
    }

    function setActive(hash) {
        var targetHash = hash || '#product-launch';
        links.forEach(function (link) {
            var active = link.getAttribute('href') === targetHash;
            link.classList.toggle('active', active);
            if (active) {
                link.setAttribute('aria-current', 'location');
            } else {
                link.removeAttribute('aria-current');
            }
        });
    }

    links.forEach(function (link) {
        link.addEventListener('click', function () {
            setActive(link.getAttribute('href'));
        });
    });

    window.addEventListener('hashchange', function () {
        setActive(window.location.hash);
    });

    setActive(window.location.hash);
}

function setupGeetestForms() {
    var forms = document.querySelectorAll('[data-geetest-form]');
    if (!forms.length) {
        return;
    }
    forms.forEach(function (form) {
        var status = form.querySelector('[data-geetest-status]');
        var challenge = form.querySelector('[data-geetest-challenge]');
        var validate = form.querySelector('[data-geetest-validate]');
        var seccode = form.querySelector('[data-geetest-seccode]');
        var captcha = null;
        var verified = false;

        function setStatus(message, error) {
            if (!status) {
                return;
            }
            status.textContent = message;
            status.hidden = message === '';
            status.classList.toggle('error', Boolean(error));
        }

        function submitVerifiedForm() {
            verified = true;
            setStatus('验证通过，正在提交...', false);
            if (typeof form.requestSubmit === 'function') {
                form.requestSubmit();
                return;
            }
            form.submit();
        }

        form.addEventListener('submit', function (event) {
            if (verified) {
                return;
            }
            event.preventDefault();
            if (typeof form.reportValidity === 'function' && !form.reportValidity()) {
                return;
            }
            if (!captcha) {
                setStatus('安全验证尚未准备好，请稍后重试。', true);
                return;
            }
            captcha.verify();
        });

        if (typeof window.initGeetest !== 'function') {
            setStatus('安全验证加载失败，请刷新页面后重试。', true);
            return;
        }
        fetch(form.getAttribute('data-geetest-register-url'), {credentials: 'same-origin', cache: 'no-store'})
            .then(function (response) {
                return response.json().catch(function () { return {}; }).then(function (result) {
                    if (!response.ok || !result.ok || !result.config) {
                        throw new Error('安全验证暂时不可用，请稍后重试。');
                    }
                    return result.config;
                });
            })
            .then(function (config) {
                window.initGeetest({
                    gt: config.gt,
                    challenge: config.challenge,
                    new_captcha: config.new_captcha === true,
                    success: config.success === 1 ? 1 : 0,
                    product: 'bind',
                    lang: 'zh-cn',
                    https: true,
                }, function (instance) {
                    captcha = instance;
                    captcha.onReady(function () {
                        setStatus('', false);
                    }).onSuccess(function () {
                        var result = captcha.getValidate();
                        if (!result || !result.geetest_challenge || !result.geetest_validate || !result.geetest_seccode) {
                            setStatus('安全验证结果不完整，请重新验证。', true);
                            captcha.reset();
                            return;
                        }
                        challenge.value = result.geetest_challenge;
                        validate.value = result.geetest_validate;
                        seccode.value = result.geetest_seccode;
                        submitVerifiedForm();
                    }).onError(function () {
                        setStatus('安全验证出现异常，请刷新页面后重试。', true);
                    }).onClose(function () {
                        setStatus('请完成安全验证后再提交。', true);
                    });
                });
            })
            .catch(function (error) {
                setStatus('安全验证暂时不可用，请稍后重试。', true);
            });
    });
}

function setupStorageForm() {
    var form = document.querySelector('[data-storage-form]');
    if (!form) {
        return;
    }
    var choices = form.querySelectorAll('input[name="driver"]');
    var remotePanel = form.querySelector('[data-remote-storage]');
    var remoteRequired = form.querySelectorAll('[data-remote-required]');
    var note = form.querySelector('[data-storage-note]');
    var region = form.querySelector('#region');
    var endpoint = form.querySelector('#endpoint');
    var notes = {
        cos: 'COS 使用 Bucket-APPID 名称，例如 assets-1250000000；地域示例 ap-guangzhou。',
        oss: 'OSS 使用标准 Bucket 名称；地域示例 cn-hangzhou。',
        r2: 'R2 地域填写 auto，服务端点填写 Cloudflare 控制台提供的 S3 API 地址。',
    };

    function update() {
        var selected = form.querySelector('input[name="driver"]:checked');
        var driver = selected ? selected.value : 'local';
        var remote = driver !== 'local';
        remotePanel.hidden = !remote;
        remoteRequired.forEach(function (input) {
            input.required = remote;
            input.disabled = !remote;
        });
        note.textContent = notes[driver] || '';
        if (driver === 'r2' && region.value === '') {
            region.value = 'auto';
        }
        endpoint.required = driver === 'r2';
        endpoint.disabled = !remote;
    }
    choices.forEach(function (choice) {
        choice.addEventListener('change', update);
    });
    update();
}

function setupImageFallbacks() {
    document.querySelectorAll('img[data-fallback]').forEach(function (image) {
        function useFallback() {
            var fallback = image.getAttribute('data-fallback');
            if (!fallback || image.getAttribute('data-fallback-used') === '1') {
                return;
            }
            image.setAttribute('data-fallback-used', '1');
            image.src = safeImageUrl(fallback);
        }
        image.addEventListener('error', useFallback);
        if (image.complete && image.naturalWidth === 0) {
            useFallback();
        }
    });
}

function setupAssetPreview() {
    var viewer = document.querySelector('[data-asset-viewer]');
    var buttons = Array.prototype.slice.call(document.querySelectorAll('[data-asset-preview-src]'));
    if (!viewer || !buttons.length) {
        return;
    }
    var image = viewer.querySelector('[data-asset-viewer-image]');
    var title = viewer.querySelector('[data-asset-viewer-title]');
    var close = viewer.querySelector('[data-asset-viewer-close]');
    var stage = viewer.querySelector('[data-asset-viewer-stage]');
    var content = viewer.querySelector('[data-asset-viewer-content]');
    var minus = viewer.querySelector('[data-asset-viewer-minus]');
    var plus = viewer.querySelector('[data-asset-viewer-plus]');
    var zoomOutput = viewer.querySelector('[data-asset-viewer-zoom]');
    var previous = viewer.querySelector('[data-asset-viewer-previous]');
    var next = viewer.querySelector('[data-asset-viewer-next]');
    var counter = viewer.querySelector('[data-asset-viewer-counter]');
    var download = viewer.querySelector('[data-asset-viewer-download]');
    if (!image || !title || !close || !stage || !content || !minus || !plus || !zoomOutput || !previous || !next || !counter || !download) {
        return;
    }
    var scale = 1;
    var baseWidth = 0;
    var baseHeight = 0;
    var currentItems = [];
    var currentIndex = -1;

    function setScale(next, preserveCenter) {
        var oldWidth = Math.max(1, content.offsetWidth);
        var oldHeight = Math.max(1, content.offsetHeight);
        var centerX = (stage.scrollLeft + stage.clientWidth / 2) / oldWidth;
        var centerY = (stage.scrollTop + stage.clientHeight / 2) / oldHeight;
        scale = Math.max(0.5, Math.min(4, next));
        content.style.width = Math.round(baseWidth * scale) + 'px';
        content.style.height = Math.round(baseHeight * scale) + 'px';
        zoomOutput.textContent = Math.round(scale * 100) + '%';
        window.requestAnimationFrame(function () {
            if (preserveCenter === false) {
                stage.scrollLeft = Math.max(0, (content.offsetWidth - stage.clientWidth) / 2);
                stage.scrollTop = Math.max(0, (content.offsetHeight - stage.clientHeight) / 2);
                return;
            }
            stage.scrollLeft = Math.max(0, centerX * content.offsetWidth - stage.clientWidth / 2);
            stage.scrollTop = Math.max(0, centerY * content.offsetHeight - stage.clientHeight / 2);
        });
    }

    function prepareViewer() {
        if (!image.naturalWidth || !image.naturalHeight) {
            return;
        }
        var style = window.getComputedStyle(stage);
        var availableWidth = Math.max(1, stage.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight));
        var availableHeight = Math.max(1, stage.clientHeight - parseFloat(style.paddingTop) - parseFloat(style.paddingBottom));
        var fit = Math.min(availableWidth / image.naturalWidth, availableHeight / image.naturalHeight);
        baseWidth = Math.max(1, Math.round(image.naturalWidth * fit));
        baseHeight = Math.max(1, Math.round(image.naturalHeight * fit));
        setScale(1, false);
    }
    function closeViewer() {
        if (viewer.open) {
            viewer.close();
        }
        document.body.classList.remove('asset-viewer-open');
    }
    function updateNavigation() {
        var total = currentItems.length;
        counter.textContent = total > 0 ? (currentIndex + 1) + ' / ' + total : '';
        previous.disabled = currentIndex <= 0;
        next.disabled = currentIndex < 0 || currentIndex >= total - 1;
        previous.hidden = total <= 1;
        next.hidden = total <= 1;
    }
    function showItem(button, openViewer) {
        if (!button) {
            return;
        }
        scale = 1;
        baseWidth = 0;
        baseHeight = 0;
        content.style.width = '1px';
        content.style.height = '1px';
        image.alt = button.getAttribute('data-asset-preview-title') || '素材预览';
        image.setAttribute('data-fallback', button.getAttribute('data-asset-preview-fallback') || '');
        image.removeAttribute('data-fallback-used');
        image.src = safeImageUrl(button.getAttribute('data-asset-preview-src') || '');
        title.textContent = image.alt;
        var assetId = button.getAttribute('data-asset-preview-id') || '';
        download.hidden = assetId === '';
        download.href = assetId === '' ? '#' : '/workspace/assets/' + encodeURIComponent(assetId) + '/download';
        updateNavigation();
        if (openViewer && !viewer.open) {
            viewer.showModal();
            document.body.classList.add('asset-viewer-open');
        }
        if (image.complete && image.naturalWidth) {
            prepareViewer();
        }
    }
    function move(offset) {
        var target = currentIndex + offset;
        if (target < 0 || target >= currentItems.length) {
            return;
        }
        currentIndex = target;
        showItem(currentItems[currentIndex], false);
    }
    buttons.forEach(function (button) {
        button.addEventListener('pointermove', function (event) {
            var bounds = button.getBoundingClientRect();
            var x = Math.max(0, Math.min(100, (event.clientX - bounds.left) * 100 / bounds.width));
            var y = Math.max(0, Math.min(100, (event.clientY - bounds.top) * 100 / bounds.height));
            button.style.setProperty('--zoom-x', x + '%');
            button.style.setProperty('--zoom-y', y + '%');
        });
        button.addEventListener('click', function () {
            var group = button.getAttribute('data-asset-preview-group') || 'all-assets';
            currentItems = buttons.filter(function (item) {
                return (item.getAttribute('data-asset-preview-group') || 'all-assets') === group;
            });
            currentIndex = currentItems.indexOf(button);
            showItem(button, true);
        });
    });
    image.addEventListener('load', prepareViewer);
    minus.addEventListener('click', function () { setScale(scale - 0.25); });
    plus.addEventListener('click', function () { setScale(scale + 0.25); });
    previous.addEventListener('click', function () { move(-1); });
    next.addEventListener('click', function () { move(1); });
    stage.addEventListener('wheel', function (event) {
        event.preventDefault();
        setScale(scale + (event.deltaY < 0 ? 0.25 : -0.25));
    }, {passive: false});
    window.addEventListener('resize', function () {
        if (viewer.open) {
            prepareViewer();
        }
    });
    image.addEventListener('error', function () {
        var fallback = image.getAttribute('data-fallback');
        if (!fallback || image.getAttribute('data-fallback-used') === '1') {
            return;
        }
        image.setAttribute('data-fallback-used', '1');
        image.src = safeImageUrl(fallback);
    });
    close.addEventListener('click', closeViewer);
    viewer.addEventListener('keydown', function (event) {
        if (event.key === 'ArrowLeft') {
            event.preventDefault();
            move(-1);
        } else if (event.key === 'ArrowRight') {
            event.preventDefault();
            move(1);
        }
    });
    viewer.addEventListener('click', function (event) {
        if (event.target === viewer) {
            closeViewer();
        }
    });
    viewer.addEventListener('close', function () {
        document.body.classList.remove('asset-viewer-open');
        scale = 1;
        baseWidth = 0;
        baseHeight = 0;
        content.style.width = '1px';
        content.style.height = '1px';
        image.src = safeImageUrl('data:image/gif;base64,R0lGODlhAQABAAD/ACwAAAAAAQABAAACADs=');
        image.alt = '';
        title.textContent = '';
        counter.textContent = '';
        download.href = '#';
        zoomOutput.textContent = '100%';
        currentItems = [];
        currentIndex = -1;
        updateNavigation();
    });
}

function setupSubmitLoading() {
    document.querySelectorAll('form[data-submit-loading]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (event.defaultPrevented) {
                return;
            }
            if (form.getAttribute('data-submitting') === '1') {
                event.preventDefault();
                return;
            }
            var launchAction = form.querySelector('[data-launch-action]');
            if (launchAction && event.submitter && event.submitter.hasAttribute('data-launch-action-value')) {
                launchAction.value = event.submitter.getAttribute('data-launch-action-value') || 'full';
            }
            form.setAttribute('data-submitting', '1');
            var message = form.getAttribute('data-loading-message') || '正在提交，请稍候...';
            var stages = (form.getAttribute('data-loading-stages') || message).split('|').filter(Boolean);
            var submitters = form.querySelectorAll('button[type="submit"], input[type="submit"]');
            submitters.forEach(function (button) {
                button.disabled = true;
                button.classList.add('is-loading');
            });
            if (form.hasAttribute('data-background-submit')) {
                return;
            }

            var overlay = document.querySelector('[data-submit-overlay]');
            if (!overlay) {
                overlay = document.createElement('div');
                overlay.className = 'submit-overlay';
                overlay.setAttribute('data-submit-overlay', '');
                overlay.setAttribute('role', 'status');
                overlay.setAttribute('aria-live', 'polite');
                overlay.innerHTML = '<div class="submit-overlay-content"><span class="loading-spinner" aria-hidden="true"></span><strong data-submit-overlay-message></strong><div class="submit-progress-track" aria-hidden="true"><span></span></div><small>正在处理，请勿重复提交</small></div>';
                document.body.appendChild(overlay);
            }
            var messageOutput = overlay.querySelector('[data-submit-overlay-message]');
            var stageIndex = 0;
            messageOutput.textContent = stages[stageIndex] || message;
            window.setInterval(function () {
                if (!document.body.contains(overlay) || stageIndex >= stages.length - 1) {
                    return;
                }
                stageIndex++;
                messageOutput.textContent = stages[stageIndex];
            }, 2200);
            window.requestAnimationFrame(function () {
                overlay.classList.add('visible');
            });
        });
    });
}

function setupConfirmForms() {
    document.querySelectorAll('form').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            var submitter = event.submitter || null;
            var message = (submitter && submitter.getAttribute('data-confirm-message')) || form.getAttribute('data-confirm-message');
            if (message && !window.confirm(message)) {
                event.preventDefault();
            }
        });
    });
}
