<?php
declare(strict_types=1);

/** Bot Activity view: owner-only ledger of bot_activity_logs. */

$activityEventLabels = [
    'bot_reply' => 'Bot Reply',
    'tool_call' => 'Tool Action',
];
$activityFormatDuration = static function ($ms): string {
    if ($ms === null || $ms === '') {
        return '—';
    }
    $ms = (int) $ms;
    if ($ms < 1000) {
        return $ms . ' ms';
    }
    return number_format($ms / 1000, 1) . ' s';
};
$activityPageUrl = static function (int $p) use ($activityStatusFilter, $activityEventFilter, $activitySearch): string {
    $query = ['page' => 'bot-activity', 'p' => $p];
    if ($activityStatusFilter !== 'all') {
        $query['status'] = $activityStatusFilter;
    }
    if ($activityEventFilter !== 'all') {
        $query['event'] = $activityEventFilter;
    }
    if ($activitySearch !== '') {
        $query['q'] = $activitySearch;
    }
    return base_url('index.php?' . http_build_query($query));
};
?>
    <!-- Page Header -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 mb-6">
        <div>
            <h1 class="text-xl sm:text-2xl font-bold text-slate-900 tracking-tight">Bot Activity</h1>
            <p class="text-body-sm text-slate-500 mt-0.5 font-medium">What your bot did, how long each action took, and where it got stuck. Delivery status lives in the Message Queue.</p>
        </div>
        <a href="<?= e(base_url('index.php?page=queue')) ?>" class="px-3 py-1.5 text-xs font-medium text-slate-700 bg-white border border-slate-300 rounded-md hover:bg-slate-50 transition-colors inline-flex items-center gap-1.5 shrink-0">
            <span>Message Queue</span>
        </a>
    </div>

    <!-- Stats Ribbon -->
    <div class="bg-white rounded-xl border border-slate-200/80 shadow-subtle mb-6 overflow-hidden">
        <div class="grid grid-cols-2 md:grid-cols-4 divide-y md:divide-y-0 md:divide-x divide-slate-100">
            <div class="p-4">
                <div class="text-meta font-semibold text-slate-500 tracking-tight">Activity (24h)</div>
                <div id="activityStat24h" class="text-xl font-bold text-slate-900 font-mono tabular-nums tracking-tight mt-0.5"><?= number_format($activityLast24hCount) ?></div>
                <div class="text-meta text-slate-500 mt-0.5">Replies + actions logged</div>
            </div>
            <div class="p-4">
                <div class="text-meta font-semibold text-slate-500 tracking-tight">Errors</div>
                <div id="activityStatErrors" class="text-xl font-bold <?= $activityErrorCount > 0 ? 'text-rose-600' : 'text-slate-900' ?> font-mono tabular-nums tracking-tight mt-0.5"><?= number_format($activityErrorCount) ?></div>
                <div class="text-meta text-slate-500 mt-0.5">Failed bot actions</div>
            </div>
            <div class="p-4">
                <div class="text-meta font-semibold text-slate-500 tracking-tight">Avg Action Time</div>
                <div id="activityStatAvgMs" class="text-xl font-bold text-slate-900 font-mono tabular-nums tracking-tight mt-0.5"><?= e($activityFormatDuration($activityAvgToolMs)) ?></div>
                <div class="text-meta text-slate-500 mt-0.5">Per tool action</div>
            </div>
            <div class="p-4">
                <div class="text-meta font-semibold text-slate-500 tracking-tight">Slowest Action</div>
                <div id="activityStatSlowestMs" class="text-xl font-bold <?= ($activitySlowestMs !== null && $activitySlowestMs >= 15000) ? 'text-rose-600' : 'text-slate-900' ?> font-mono tabular-nums tracking-tight mt-0.5"><?= e($activityFormatDuration($activitySlowestMs)) ?></div>
                <div class="text-meta text-slate-500 mt-0.5">Longest single action</div>
            </div>
        </div>
    </div>

    <!-- Filters -->
    <form id="activityFilterForm" method="get" action="<?= e(base_url('index.php')) ?>" class="flex flex-wrap items-center gap-2 mb-4">
        <input type="hidden" name="page" value="bot-activity">
        <select id="activityStatusFilter" name="status" aria-label="Filter by status" class="px-2.5 py-1.5 text-xs border border-slate-300 rounded-md bg-white focus:outline-none focus:ring-2 focus:ring-slate-900/15 focus:border-slate-900">
            <option value="all" <?= $activityStatusFilter === 'all' ? 'selected' : '' ?>>All statuses</option>
            <option value="ok" <?= $activityStatusFilter === 'ok' ? 'selected' : '' ?>>OK</option>
            <option value="error" <?= $activityStatusFilter === 'error' ? 'selected' : '' ?>>Errors only</option>
        </select>
        <select id="activityEventFilter" name="event" aria-label="Filter by event" class="px-2.5 py-1.5 text-xs border border-slate-300 rounded-md bg-white focus:outline-none focus:ring-2 focus:ring-slate-900/15 focus:border-slate-900">
            <option value="all" <?= $activityEventFilter === 'all' ? 'selected' : '' ?>>All events</option>
            <?php foreach ($activityEventTypes as $eventType): ?>
                <option value="<?= e($eventType) ?>" <?= $activityEventFilter === $eventType ? 'selected' : '' ?>><?= e($activityEventLabels[$eventType] ?? $eventType) ?></option>
            <?php endforeach; ?>
        </select>
        <input id="activitySearchInput" type="text" name="q" value="<?= e($activitySearch) ?>" autocomplete="off" data-lpignore="true" placeholder="Search summary..." class="flex-1 min-w-40 sm:max-w-64 px-3 py-1.5 text-xs placeholder:text-slate-500 border border-slate-300 rounded-md bg-white focus:outline-none focus:ring-2 focus:ring-slate-900/15 focus:border-slate-900">
        <button type="submit" class="px-3 py-1.5 text-xs font-medium text-white bg-slate-900 hover:bg-slate-800 rounded-md transition-colors cursor-pointer">Filter</button>
        <a id="activityClearLink" href="<?= e(base_url('index.php?page=bot-activity')) ?>" class="px-3 py-1.5 text-xs font-medium text-slate-700 bg-white border border-slate-300 rounded-md hover:bg-slate-50 transition-colors<?= ($activityStatusFilter !== 'all' || $activityEventFilter !== 'all' || $activitySearch !== '') ? '' : ' hidden' ?>">Clear</a>
    </form>

    <!-- Activity Table -->
    <section class="bg-white rounded-xl border border-slate-200/80 shadow-card overflow-hidden mb-8">
        <div class="overflow-x-auto">
            <table class="w-full min-w-[640px] table-fixed text-left border-collapse">
                <thead>
                    <tr class="bg-slate-50/70 text-meta font-semibold text-slate-500 uppercase tracking-wider border-b border-slate-100">
                        <th class="px-5 py-3 font-semibold w-40">Time</th>
                        <th class="px-5 py-3 font-semibold w-32">Event</th>
                        <th class="px-5 py-3 font-semibold">Summary</th>
                        <th class="px-5 py-3 font-semibold w-28 text-right">Duration</th>
                        <th class="px-5 py-3 font-semibold w-24 text-right">Status</th>
                    </tr>
                </thead>
                <tbody id="activityTableBody" class="divide-y divide-slate-100">
                    <?php foreach ($activityLogs as $log): ?>
                        <?php
                            $isError = ($log['status'] ?? '') === 'error';
                            $durationMs = isset($log['duration_ms']) && $log['duration_ms'] !== null ? (int) $log['duration_ms'] : null;
                            $durationClass = $durationMs !== null && $durationMs >= 15000
                                ? 'text-rose-600 font-semibold'
                                : ($durationMs !== null && $durationMs >= 5000 ? 'text-amber-600 font-semibold' : 'text-slate-600');
                        ?>
                        <tr class="hover:bg-slate-50/60 transition-colors">
                            <td class="px-5 py-3 text-xs font-mono text-slate-500 tabular-nums whitespace-nowrap"><?= e(format_user_time($log['created_at'] ?? '')) ?></td>
                            <td class="px-5 py-3">
                                <span class="px-2 py-0.5 text-meta font-semibold rounded border inline-flex items-center <?= ($log['event_type'] ?? '') === 'tool_call' ? 'bg-blue-50 text-blue-700 border-blue-200' : 'bg-slate-100 text-slate-700 border-slate-200' ?>">
                                    <?= e($activityEventLabels[$log['event_type']] ?? (string) $log['event_type']) ?>
                                </span>
                            </td>
                            <td class="px-5 py-3 text-xs text-slate-700">
                                <div class="truncate" title="<?= e((string) ($log['summary'] ?? '')) ?>"><?= e((string) ($log['summary'] ?? '')) ?></div>
                            </td>
                            <td class="px-5 py-3 text-xs font-mono tabular-nums text-right <?= $durationClass ?>"><?= e($activityFormatDuration($durationMs)) ?></td>
                            <td class="px-5 py-3 text-right">
                                <span class="px-2 py-0.5 text-meta font-semibold rounded border inline-flex items-center gap-1.5 <?= $isError ? 'bg-rose-50 text-rose-700 border-rose-200' : 'bg-emerald-50 text-emerald-700 border-emerald-200' ?>">
                                    <span class="w-1.5 h-1.5 rounded-full <?= $isError ? 'bg-rose-500' : 'bg-emerald-500' ?>"></span>
                                    <?= e(ucfirst((string) ($log['status'] ?? 'ok'))) ?>
                                </span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$activityLogs): ?>
                        <tr><td colspan="5" class="px-5 py-10 text-center text-xs text-slate-500">
                            <?php if ($activityTableMissing): ?>
                                <p class="font-semibold text-slate-700">Activity logging table not ready yet</p>
                                <p class="text-meta text-slate-500 mt-1">Bot activity will appear here once the database migration has run.</p>
                            <?php elseif ($activityStatusFilter !== 'all' || $activityEventFilter !== 'all' || $activitySearch !== ''): ?>
                                <p class="font-semibold text-slate-700">No activity matches your filter</p>
                                <p class="text-meta text-slate-500 mt-1">Try clearing the filter.</p>
                            <?php else: ?>
                                <p class="font-semibold text-slate-700">No bot activity yet</p>
                                <p class="text-meta text-slate-500 mt-1">Replies and actions will appear here as your bot works.</p>
                            <?php endif; ?>
                        </td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div id="activityPaginationWrap" class="px-4 py-2.5 border-t border-slate-200 bg-slate-50 flex flex-wrap items-center justify-between gap-2<?= $activityTotalPages > 1 ? '' : ' hidden' ?>">
            <?php if ($activityTotalPages > 1): ?>
            <div class="text-xs text-slate-500">
                Showing <strong class="text-slate-900 font-mono tabular-nums"><?= (($activityPage - 1) * $activityPerPage) + 1 ?></strong>–<strong class="text-slate-900 font-mono tabular-nums"><?= min($activityTotal, $activityPage * $activityPerPage) ?></strong> of <strong class="text-slate-900 font-mono tabular-nums"><?= $activityTotal ?></strong>
            </div>
            <div class="flex items-center gap-1.5">
                <?php if ($activityPage > 1): ?>
                    <a href="<?= e($activityPageUrl($activityPage - 1)) ?>" data-page="<?= (int) ($activityPage - 1) ?>" class="activity-page-link px-2.5 py-1 text-xs font-medium text-slate-700 bg-white border border-slate-300 rounded-md hover:bg-slate-50 transition-colors">Previous</a>
                <?php else: ?>
                    <button disabled class="px-2.5 py-1 text-xs font-medium text-slate-500 bg-slate-100 border border-slate-200 rounded-md cursor-not-allowed">Previous</button>
                <?php endif; ?>
                <span class="px-2 text-xs font-medium text-slate-700 font-mono tabular-nums"><?= $activityPage ?> / <?= $activityTotalPages ?></span>
                <?php if ($activityPage < $activityTotalPages): ?>
                    <a href="<?= e($activityPageUrl($activityPage + 1)) ?>" data-page="<?= (int) ($activityPage + 1) ?>" class="activity-page-link px-2.5 py-1 text-xs font-medium text-slate-700 bg-white border border-slate-300 rounded-md hover:bg-slate-50 transition-colors">Next</a>
                <?php else: ?>
                    <button disabled class="px-2.5 py-1 text-xs font-medium text-slate-500 bg-slate-100 border border-slate-200 rounded-md cursor-not-allowed">Next</button>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
    </section>

<script>
(() => {
    const LIST_URL = <?= json_encode(base_url('index.php?page=bot-activity-list')) ?>;
    const PAGE_URL = <?= json_encode(base_url('index.php?page=bot-activity')) ?>;
    const form = document.getElementById('activityFilterForm');
    const statusSel = document.getElementById('activityStatusFilter');
    const eventSel = document.getElementById('activityEventFilter');
    const searchInput = document.getElementById('activitySearchInput');
    const clearLink = document.getElementById('activityClearLink');
    const tbody = document.getElementById('activityTableBody');
    const paginationWrap = document.getElementById('activityPaginationWrap');
    const stat24h = document.getElementById('activityStat24h');
    const statErrors = document.getElementById('activityStatErrors');
    const statAvgMs = document.getElementById('activityStatAvgMs');
    const statSlowestMs = document.getElementById('activityStatSlowestMs');
    if (!form || !tbody) return;

    const state = {
        status: <?= json_encode($activityStatusFilter) ?>,
        event: <?= json_encode($activityEventFilter) ?>,
        q: <?= json_encode($activitySearch) ?>,
        p: <?= (int) $activityPage ?>
    };
    let reqSeq = 0;
    let activeController = null;

    const escapeHtml = (str) => String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');

    const formatDuration = (ms) => {
        if (ms === null || ms === undefined || ms === '') return '—';
        const n = Number(ms);
        if (!Number.isFinite(n)) return '—';
        if (n < 1000) return `${Math.round(n)} ms`;
        return `${(n / 1000).toFixed(1)} s`;
    };

    const buildPageHref = (p) => {
        const params = new URLSearchParams({ p: String(p) });
        if (state.status && state.status !== 'all') params.set('status', state.status);
        if (state.event && state.event !== 'all') params.set('event', state.event);
        if (state.q) params.set('q', state.q);
        const sep = PAGE_URL.includes('?') ? '&' : '?';
        return PAGE_URL + sep + params.toString();
    };

    const syncUrl = (mode) => {
        if (mode === 'none') return;
        try {
            const url = new URL(window.location.href);
            if (state.status && state.status !== 'all') url.searchParams.set('status', state.status); else url.searchParams.delete('status');
            if (state.event && state.event !== 'all') url.searchParams.set('event', state.event); else url.searchParams.delete('event');
            if (state.q) url.searchParams.set('q', state.q); else url.searchParams.delete('q');
            if (state.p > 1) url.searchParams.set('p', String(state.p)); else url.searchParams.delete('p');
            if (mode === 'push') window.history.pushState({ ...state }, '', url.toString());
            else window.history.replaceState({ ...state }, '', url.toString());
        } catch (_) {}
    };

    const renderStats = (stats) => {
        if (!stats) return;
        if (stat24h) stat24h.textContent = Number(stats.last_24h || 0).toLocaleString();
        if (statErrors) {
            const errs = Number(stats.errors || 0);
            statErrors.textContent = errs.toLocaleString();
            statErrors.className = 'text-xl font-bold ' + (errs > 0 ? 'text-rose-600' : 'text-slate-900') + ' font-mono tabular-nums tracking-tight mt-0.5';
        }
        if (statAvgMs) statAvgMs.textContent = formatDuration(stats.avg_tool_ms);
        if (statSlowestMs) {
            const slow = stats.slowest_ms;
            const isSlow = slow !== null && slow !== undefined && Number(slow) >= 15000;
            statSlowestMs.textContent = formatDuration(slow);
            statSlowestMs.className = 'text-xl font-bold ' + (isSlow ? 'text-rose-600' : 'text-slate-900') + ' font-mono tabular-nums tracking-tight mt-0.5';
        }
    };

    const renderEventOptions = (eventTypes, selectedEvent) => {
        if (!eventSel || !Array.isArray(eventTypes)) return;
        const currentValues = Array.from(eventSel.options).slice(1).map((o) => o.value).join('|');
        const nextValues = eventTypes.map((t) => t.value).join('|');
        if (currentValues !== nextValues) {
            eventSel.innerHTML = '<option value="all">All events</option>' + eventTypes
                .map((t) => `<option value="${escapeHtml(t.value)}">${escapeHtml(t.label)}</option>`)
                .join('');
        }
        eventSel.value = selectedEvent || 'all';
    };

    const renderRows = (data) => {
        const logs = Array.isArray(data.logs) ? data.logs : [];
        if (!logs.length) {
            let title = 'No bot activity yet';
            let sub = 'Replies and actions will appear here as your bot works.';
            if (data.table_missing) {
                title = 'Activity logging table not ready yet';
                sub = 'Bot activity will appear here once the database migration has run.';
            } else if (state.status !== 'all' || state.event !== 'all' || state.q !== '') {
                title = 'No activity matches your filter';
                sub = 'Try clearing the filter.';
            }
            tbody.innerHTML = `<tr><td colspan="5" class="px-5 py-10 text-center text-xs text-slate-500"><p class="font-semibold text-slate-700">${escapeHtml(title)}</p><p class="text-meta text-slate-500 mt-1">${escapeHtml(sub)}</p></td></tr>`;
            return;
        }
        tbody.innerHTML = logs.map((log) => {
            const isError = log.status === 'error';
            const dMs = log.duration_ms !== null && log.duration_ms !== undefined ? Number(log.duration_ms) : null;
            const durationClass = dMs !== null && dMs >= 15000
                ? 'text-rose-600 font-semibold'
                : (dMs !== null && dMs >= 5000 ? 'text-amber-600 font-semibold' : 'text-slate-600');
            const eventBadgeClass = log.event_type === 'tool_call'
                ? 'bg-blue-50 text-blue-700 border-blue-200'
                : 'bg-slate-100 text-slate-700 border-slate-200';
            const statusBadgeClass = isError
                ? 'bg-rose-50 text-rose-700 border-rose-200'
                : 'bg-emerald-50 text-emerald-700 border-emerald-200';
            const dotClass = isError ? 'bg-rose-500' : 'bg-emerald-500';
            const safeSummary = escapeHtml(log.summary || '');
            return `<tr class="hover:bg-slate-50/60 transition-colors">
                <td class="px-5 py-3 text-xs font-mono text-slate-500 tabular-nums whitespace-nowrap">${escapeHtml(log.created_at_display || '')}</td>
                <td class="px-5 py-3"><span class="px-2 py-0.5 text-meta font-semibold rounded border inline-flex items-center ${eventBadgeClass}">${escapeHtml(log.event_label || log.event_type || '')}</span></td>
                <td class="px-5 py-3 text-xs text-slate-700"><div class="truncate" title="${safeSummary}">${safeSummary}</div></td>
                <td class="px-5 py-3 text-xs font-mono tabular-nums text-right ${durationClass}">${escapeHtml(formatDuration(dMs))}</td>
                <td class="px-5 py-3 text-right"><span class="px-2 py-0.5 text-meta font-semibold rounded border inline-flex items-center gap-1.5 ${statusBadgeClass}"><span class="w-1.5 h-1.5 rounded-full ${dotClass}"></span>${escapeHtml(log.status_label || (isError ? 'Error' : 'Ok'))}</span></td>
            </tr>`;
        }).join('');
    };

    const renderPagination = (data) => {
        if (!paginationWrap) return;
        const total = Number(data.total || 0);
        const page = Number(data.page || 1);
        const perPage = Number(data.per_page || 25);
        const totalPages = Number(data.total_pages || 1);
        if (totalPages <= 1) {
            paginationWrap.innerHTML = '';
            paginationWrap.classList.add('hidden');
            return;
        }
        paginationWrap.classList.remove('hidden');
        const start = ((page - 1) * perPage) + 1;
        const end = Math.min(total, page * perPage);
        const prevHtml = page > 1
            ? `<a href="${escapeHtml(buildPageHref(page - 1))}" data-page="${page - 1}" class="activity-page-link px-2.5 py-1 text-xs font-medium text-slate-700 bg-white border border-slate-300 rounded-md hover:bg-slate-50 transition-colors">Previous</a>`
            : `<button disabled class="px-2.5 py-1 text-xs font-medium text-slate-500 bg-slate-100 border border-slate-200 rounded-md cursor-not-allowed">Previous</button>`;
        const nextHtml = page < totalPages
            ? `<a href="${escapeHtml(buildPageHref(page + 1))}" data-page="${page + 1}" class="activity-page-link px-2.5 py-1 text-xs font-medium text-slate-700 bg-white border border-slate-300 rounded-md hover:bg-slate-50 transition-colors">Next</a>`
            : `<button disabled class="px-2.5 py-1 text-xs font-medium text-slate-500 bg-slate-100 border border-slate-200 rounded-md cursor-not-allowed">Next</button>`;
        paginationWrap.innerHTML = `
            <div class="text-xs text-slate-500">Showing <strong class="text-slate-900 font-mono tabular-nums">${start}</strong>–<strong class="text-slate-900 font-mono tabular-nums">${end}</strong> of <strong class="text-slate-900 font-mono tabular-nums">${total}</strong></div>
            <div class="flex items-center gap-1.5">${prevHtml}<span class="px-2 text-xs font-medium text-slate-700 font-mono tabular-nums">${page} / ${totalPages}</span>${nextHtml}</div>`;
    };

    async function loadActivity(overrides = {}, historyMode = 'push') {
        const nextStatus = overrides.status !== undefined ? String(overrides.status) : state.status;
        const nextEvent = overrides.event !== undefined ? String(overrides.event) : state.event;
        const nextQ = (overrides.q !== undefined ? String(overrides.q) : state.q).trim();
        const nextP = Math.max(1, Number(overrides.p !== undefined ? overrides.p : state.p));

        const seq = ++reqSeq;
        if (activeController) activeController.abort();
        activeController = new AbortController();

        const params = new URLSearchParams();
        if (nextStatus && nextStatus !== 'all') params.set('status', nextStatus);
        if (nextEvent && nextEvent !== 'all') params.set('event', nextEvent);
        if (nextQ) params.set('q', nextQ);
        if (nextP > 1) params.set('p', String(nextP));
        const sep = LIST_URL.includes('?') ? '&' : '?';
        const url = LIST_URL + (params.toString() ? sep + params.toString() : '');

        try {
            const res = await fetch(url, {
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
                signal: activeController.signal
            });
            const data = await res.json().catch(() => ({}));
            if (seq !== reqSeq) return;
            if (!res.ok || data.ok === false) {
                throw new Error(data.error || 'Could not load bot activity.');
            }
            state.status = data.status || 'all';
            state.event = data.event || 'all';
            state.q = data.q || '';
            state.p = Number(data.page || 1);

            if (statusSel) statusSel.value = state.status;
            renderEventOptions(data.event_types, state.event);
            if (clearLink) clearLink.classList.toggle('hidden', state.status === 'all' && state.event === 'all' && state.q === '');

            renderStats(data.stats);
            renderRows(data);
            renderPagination(data);
            syncUrl(historyMode);
        } catch (err) {
            if (err && err.name === 'AbortError') return;
            if (typeof window.showToast === 'function') {
                window.showToast(err?.message || 'Could not load bot activity.', 'error');
            }
        }
    }

    form.addEventListener('submit', (e) => {
        e.preventDefault();
        loadActivity({
            status: statusSel ? statusSel.value : 'all',
            event: eventSel ? eventSel.value : 'all',
            q: searchInput ? searchInput.value : '',
            p: 1
        }, 'push');
    });

    statusSel?.addEventListener('change', () => loadActivity({ status: statusSel.value, p: 1 }, 'push'));
    eventSel?.addEventListener('change', () => loadActivity({ event: eventSel.value, p: 1 }, 'push'));

    if (searchInput) {
        const debounce = (window.WGCore && window.WGCore.debounce) || ((fn, w) => { let t; return (...a) => { clearTimeout(t); t = setTimeout(() => fn(...a), w || 180); }; });
        searchInput.addEventListener('input', debounce(() => {
            loadActivity({ q: searchInput.value, p: 1 }, 'replace');
        }, 180));
    }

    clearLink?.addEventListener('click', (e) => {
        e.preventDefault();
        if (statusSel) statusSel.value = 'all';
        if (eventSel) eventSel.value = 'all';
        if (searchInput) searchInput.value = '';
        loadActivity({ status: 'all', event: 'all', q: '', p: 1 }, 'push');
    });

    paginationWrap?.addEventListener('click', (e) => {
        const link = e.target.closest('.activity-page-link');
        if (!link) return;
        e.preventDefault();
        loadActivity({ p: Number(link.dataset.page || 1) }, 'push');
    });

    const onBotActivityPopstate = () => {
        const params = new URLSearchParams(window.location.search);
        const status = params.get('status') || 'all';
        const event = params.get('event') || 'all';
        const q = params.get('q') || '';
        const p = Number(params.get('p') || 1);
        if (statusSel) statusSel.value = status;
        if (eventSel) eventSel.value = event;
        if (searchInput) searchInput.value = q;
        loadActivity({ status, event, q, p }, 'none');
    };
    window.addEventListener('popstate', onBotActivityPopstate);
    if (window.WGNavShell && typeof window.WGNavShell.registerCleanup === 'function') {
        window.WGNavShell.registerCleanup(() => {
            window.removeEventListener('popstate', onBotActivityPopstate);
        });
    }
})();
</script>