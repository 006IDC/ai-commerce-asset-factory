(function () {
    'use strict';

    function setupFreeCreateChat() {
    var chatFeed = document.querySelector('[data-free-chat-feed]');
    var chatActiveStatuses = ['pending_gateway', 'queued', 'running', 'processing', 'retrying'];
    var chatPollTimer = null;
    var chatPollInFlight = false;
    var chatTurnRefreshes = {};

    function refreshCompletedChatTurn(jobId) {
        if (!chatFeed || chatTurnRefreshes[jobId]) {
            return chatTurnRefreshes[jobId] || Promise.resolve();
        }
        var chatScrollport = chatFeed.querySelector('[data-free-chat-scrollport]');
        var previousScrollTop = chatScrollport ? chatScrollport.scrollTop : 0;
        var wasNearBottom = chatScrollport
            ? chatScrollport.scrollHeight - chatScrollport.scrollTop - chatScrollport.clientHeight < 72
            : false;
        var url = new URL(window.location.href);
        url.searchParams.set('project_id', String(jobId));
        chatTurnRefreshes[jobId] = fetch(url.toString(), {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {'X-Requested-With': 'XMLHttpRequest'}
        })
            .then(function (response) {
                if (!response.ok) {
                    throw new Error('自由创作结果读取失败');
                }
                return response.text();
            })
            .then(function (html) {
                var page = new DOMParser().parseFromString(html, 'text/html');
                var replacement = page.querySelector('[data-free-chat-job="' + jobId + '"]');
                var current = document.querySelector('[data-free-chat-job="' + jobId + '"]');
                if (!replacement || !current) {
                    throw new Error('自由创作结果尚未就绪');
                }
                current.replaceWith(replacement);
                if (chatScrollport) {
                    chatScrollport.scrollTop = wasNearBottom
                        ? chatScrollport.scrollHeight
                        : Math.min(previousScrollTop, Math.max(0, chatScrollport.scrollHeight - chatScrollport.clientHeight));
                }
                if (window.lucide) {
                    window.lucide.createIcons();
                }
                document.dispatchEvent(new CustomEvent('global-task-refresh'));
            })
            .finally(function () {
                delete chatTurnRefreshes[jobId];
            });
        return chatTurnRefreshes[jobId];
    }

    function updateChatTurn(job) {
        var turn = document.querySelector('[data-free-chat-job="' + job.id + '"]');
        if (!turn) {
            return;
        }
        var previousStatus = turn.getAttribute('data-free-chat-status') || '';
        turn.setAttribute('data-free-chat-status', job.status || '');
        var status = turn.querySelector('[data-free-chat-status-label]');
        if (status) {
            status.className = 'badge ' + (job.status || '');
            status.textContent = job.statusLabel || '';
        }
        var total = Math.max(1, parseInt(job.progressTotal || job.expectedResults || '1', 10));
        var current = Math.min(total, Math.max(0, parseInt(job.progressCurrent || '0', 10)));
        var percent = Math.max(0, Math.min(100, Math.floor(current * 100 / total)));
        var bar = turn.querySelector('[data-free-chat-progress-bar]');
        var count = turn.querySelector('[data-free-chat-progress-count]');
        var message = turn.querySelector('[data-free-chat-progress-message]');
        if (bar) { bar.style.width = percent + '%'; }
        if (count) { count.textContent = current + '/' + total + ' · ' + percent + '%'; }
        if (message) { message.textContent = job.progressMessage || job.resultStatusLabel || '正在处理你的生成请求'; }
        if (chatActiveStatuses.indexOf(previousStatus) !== -1 && chatActiveStatuses.indexOf(job.status) === -1) {
            refreshCompletedChatTurn(job.id).catch(function () {
                // Keep the current message visible. A manual revisit will render the persisted result.
            });
        }
    }

    function hasActiveChatTurns() {
        return Array.prototype.some.call(document.querySelectorAll('[data-free-chat-status]'), function (turn) {
            return chatActiveStatuses.indexOf(turn.getAttribute('data-free-chat-status') || '') !== -1;
        });
    }

    function pollChatTurns() {
        if (chatPollInFlight) { return; }
        chatPollInFlight = true;
        fetch('/workspace/jobs/status', {credentials: 'same-origin', cache: 'no-store'})
            .then(function (response) {
                if (!response.ok) { throw new Error('自由创作状态刷新失败'); }
                return response.json();
            })
            .then(function (payload) {
                (payload.jobs || []).forEach(updateChatTurn);
            })
            .catch(function () {
                // Keep the persisted conversation visible and retry later.
            })
            .finally(function () {
                chatPollInFlight = false;
                window.clearTimeout(chatPollTimer);
                if (hasActiveChatTurns()) {
                    chatPollTimer = window.setTimeout(pollChatTurns, 2500);
                }
            });
    }

    if (chatFeed) {
        var chatScrollport = chatFeed.querySelector('[data-free-chat-scrollport]');
        var chatJumpControls = chatFeed.querySelector('[data-free-chat-jump-controls]');
        var chatJumpButtons = chatFeed.querySelectorAll('[data-free-chat-jump]');

        function updateChatJumpControls() {
            if (!chatScrollport || !chatJumpControls) {
                return;
            }
            chatJumpControls.hidden = chatScrollport.scrollHeight <= chatScrollport.clientHeight + 8;
        }

        chatJumpButtons.forEach(function (button) {
            button.addEventListener('click', function () {
                if (!chatScrollport) {
                    return;
                }
                chatScrollport.scrollTo({
                    top: button.getAttribute('data-free-chat-jump') === 'top' ? 0 : chatScrollport.scrollHeight,
                    behavior: 'smooth'
                });
            });
        });

        var storedFocusJobId = '';
        try {
            storedFocusJobId = window.sessionStorage.getItem('free-chat-focus-job') || '';
            window.sessionStorage.removeItem('free-chat-focus-job');
        } catch (error) {
            storedFocusJobId = '';
        }
        var focusJobId = storedFocusJobId || chatFeed.getAttribute('data-focus-job-id') || '';
        var focusedTurn = focusJobId ? document.querySelector('[data-free-chat-job="' + focusJobId + '"]') : null;
        if (chatScrollport && focusedTurn) {
            chatScrollport.scrollTo({
                top: Math.max(0, focusedTurn.offsetTop - Math.max(16, (chatScrollport.clientHeight - focusedTurn.offsetHeight) / 2)),
                behavior: 'auto'
            });
        } else if (chatScrollport) {
            chatScrollport.scrollTo({top: chatScrollport.scrollHeight, behavior: 'auto'});
        }
        updateChatJumpControls();
        window.addEventListener('resize', updateChatJumpControls);
        if (hasActiveChatTurns()) {
            chatPollTimer = window.setTimeout(pollChatTurns, 1200);
        }
        document.addEventListener('free-chat-poll', pollChatTurns);
    }
    }

    document.addEventListener('DOMContentLoaded', setupFreeCreateChat);
}());
