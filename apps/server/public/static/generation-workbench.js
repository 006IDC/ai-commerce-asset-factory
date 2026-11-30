(() => {
    'use strict';

    const filterDrawer = document.querySelector('[data-task-filter-drawer]');
    const mobileFilterQuery = window.matchMedia('(max-width: 767px)');
    const syncFilterDrawer = () => {
        if (filterDrawer instanceof HTMLDetailsElement) {
            filterDrawer.open = !mobileFilterQuery.matches;
        }
    };
    syncFilterDrawer();
    mobileFilterQuery.addEventListener?.('change', syncFilterDrawer);

    const activeStatuses = new Set(['pending_gateway', 'queued', 'running']);
    const rows = [...document.querySelectorAll('[data-job-id]')];
    if (rows.length === 0 || !rows.some((row) => activeStatuses.has(row.dataset.jobStatusValue || ''))) {
        return;
    }

    const poll = async () => {
        try {
            const response = await fetch('/workspace/jobs/status', {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: {'Accept': 'application/json'},
            });
            if (!response.ok) throw new Error('status request failed');
            const payload = await response.json();
            const jobs = new Map((payload.jobs || []).map((job) => [String(job.id), job]));
            let shouldReload = false;
            rows.forEach((row) => {
                const job = jobs.get(String(row.dataset.jobId || ''));
                if (!job) return;
                const previous = row.dataset.jobStatusValue || '';
                row.dataset.jobStatusValue = job.status;
                if (activeStatuses.has(previous) && !activeStatuses.has(job.status)) {
                    shouldReload = true;
                    return;
                }
                const progress = row.querySelector('.task-record-progress');
                if (!progress) return;
                const current = Math.max(0, Number(job.progressCurrent || 0));
                const total = Math.max(1, Number(job.progressTotal || 1));
                const label = progress.querySelector('span');
                const count = progress.querySelector('b');
                const track = progress.querySelector('[role="progressbar"]');
                const bar = track?.querySelector('span');
                const percent = Math.min(100, Math.floor(current * 100 / total));
                if (label) label.textContent = job.progressMessage || '正在后台处理';
                if (count) count.textContent = `${current}/${total}`;
                if (track) track.setAttribute('aria-valuenow', String(percent));
                if (bar) bar.style.width = `${percent}%`;
            });
            if (shouldReload) {
                window.location.reload();
                return;
            }
        } catch (error) {
            // Preserve the visible state and retry at a restrained interval.
        }
        window.setTimeout(poll, 5000);
    };

    window.setTimeout(poll, 3000);
})();
