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
                <div class="text-xl font-bold text-slate-900 font-mono tabular-nums tracking-tight mt-0.5"><?= number_format($activityLast24hCount) ?></div>
                <div class="text-meta text-slate-500 mt-0.5">Replies + actions logged</div>
            </div>
            <div class="p-4">
                <div class="text-meta font-semibold text-slate-500 tracking-tight">Errors</div>
                <div class="text-xl font-bold <?= $activityErrorCount > 0 ? 'text-rose-600' : 'text-slate-900' ?> font-mono tabular-nums tracking-tight mt-0.5"><?= number_format($activityErrorCount) ?></div>
                <div class="text-meta text-slate-500 mt-0.5">Failed bot actions</div>
            </div>
            <div class="p-4">
                <div class="text-meta font-semibold text-slate-500 tracking-tight">Avg Action Time</div>
                <div class="text-xl font-bold text-slate-900 font-mono tabular-nums tracking-tight mt-0.5"><?= e($activityFormatDuration($activityAvgToolMs)) ?></div>
                <div class="text-meta text-slate-500 mt-0.5">Per tool action</div>
            </div>
            <div class="p-4">
                <div class="text-meta font-semibold text-slate-500 tracking-tight">Slowest Action</div>
                <div class="text-xl font-bold <?= ($activitySlowestMs !== null && $activitySlowestMs >= 15000) ? 'text-rose-600' : 'text-slate-900' ?> font-mono tabular-nums tracking-tight mt-0.5"><?= e($activityFormatDuration($activitySlowestMs)) ?></div>
                <div class="text-meta text-slate-500 mt-0.5">Longest single action</div>
            </div>
        </div>
    </div>

    <!-- Filters -->
    <form method="get" action="<?= e(base_url('index.php')) ?>" class="flex flex-wrap items-center gap-2 mb-4">
        <input type="hidden" name="page" value="bot-activity">
        <select name="status" aria-label="Filter by status" class="px-2.5 py-1.5 text-xs border border-slate-300 rounded-md bg-white focus:outline-none focus:ring-2 focus:ring-slate-900/15 focus:border-slate-900">
            <option value="all" <?= $activityStatusFilter === 'all' ? 'selected' : '' ?>>All statuses</option>
            <option value="ok" <?= $activityStatusFilter === 'ok' ? 'selected' : '' ?>>OK</option>
            <option value="error" <?= $activityStatusFilter === 'error' ? 'selected' : '' ?>>Errors only</option>
        </select>
        <select name="event" aria-label="Filter by event" class="px-2.5 py-1.5 text-xs border border-slate-300 rounded-md bg-white focus:outline-none focus:ring-2 focus:ring-slate-900/15 focus:border-slate-900">
            <option value="all" <?= $activityEventFilter === 'all' ? 'selected' : '' ?>>All events</option>
            <?php foreach ($activityEventTypes as $eventType): ?>
                <option value="<?= e($eventType) ?>" <?= $activityEventFilter === $eventType ? 'selected' : '' ?>><?= e($activityEventLabels[$eventType] ?? $eventType) ?></option>
            <?php endforeach; ?>
        </select>
        <input type="text" name="q" value="<?= e($activitySearch) ?>" autocomplete="off" data-lpignore="true" placeholder="Search summary..." class="flex-1 min-w-40 sm:max-w-64 px-3 py-1.5 text-xs placeholder:text-slate-500 border border-slate-300 rounded-md bg-white focus:outline-none focus:ring-2 focus:ring-slate-900/15 focus:border-slate-900">
        <button type="submit" class="px-3 py-1.5 text-xs font-medium text-white bg-slate-900 hover:bg-slate-800 rounded-md transition-colors cursor-pointer">Filter</button>
        <?php if ($activityStatusFilter !== 'all' || $activityEventFilter !== 'all' || $activitySearch !== ''): ?>
            <a href="<?= e(base_url('index.php?page=bot-activity')) ?>" class="px-3 py-1.5 text-xs font-medium text-slate-700 bg-white border border-slate-300 rounded-md hover:bg-slate-50 transition-colors">Clear</a>
        <?php endif; ?>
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
                <tbody class="divide-y divide-slate-100">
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

        <?php if ($activityTotalPages > 1): ?>
        <div class="px-4 py-2.5 border-t border-slate-200 bg-slate-50 flex flex-wrap items-center justify-between gap-2">
            <div class="text-xs text-slate-500">
                Showing <strong class="text-slate-900 font-mono tabular-nums"><?= (($activityPage - 1) * $activityPerPage) + 1 ?></strong>–<strong class="text-slate-900 font-mono tabular-nums"><?= min($activityTotal, $activityPage * $activityPerPage) ?></strong> of <strong class="text-slate-900 font-mono tabular-nums"><?= $activityTotal ?></strong>
            </div>
            <div class="flex items-center gap-1.5">
                <?php if ($activityPage > 1): ?>
                    <a href="<?= e($activityPageUrl($activityPage - 1)) ?>" class="px-2.5 py-1 text-xs font-medium text-slate-700 bg-white border border-slate-300 rounded-md hover:bg-slate-50 transition-colors">Previous</a>
                <?php else: ?>
                    <button disabled class="px-2.5 py-1 text-xs font-medium text-slate-500 bg-slate-100 border border-slate-200 rounded-md cursor-not-allowed">Previous</button>
                <?php endif; ?>
                <span class="px-2 text-xs font-medium text-slate-700 font-mono tabular-nums"><?= $activityPage ?> / <?= $activityTotalPages ?></span>
                <?php if ($activityPage < $activityTotalPages): ?>
                    <a href="<?= e($activityPageUrl($activityPage + 1)) ?>" class="px-2.5 py-1 text-xs font-medium text-slate-700 bg-white border border-slate-300 rounded-md hover:bg-slate-50 transition-colors">Next</a>
                <?php else: ?>
                    <button disabled class="px-2.5 py-1 text-xs font-medium text-slate-500 bg-slate-100 border border-slate-200 rounded-md cursor-not-allowed">Next</button>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    </section>