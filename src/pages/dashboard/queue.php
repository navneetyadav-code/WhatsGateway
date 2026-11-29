    <!-- Page Header -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-5">
        <div class="flex flex-wrap items-center gap-2.5">
            <h1 class="text-xl sm:text-2xl font-bold text-slate-900 tracking-tight">Message Queue</h1>
            <div class="flex flex-wrap items-center gap-1.5 text-[11px] font-mono">
                <span class="px-2 py-0.5 rounded-md bg-slate-100 text-slate-700 border border-slate-200/80">
                    Queued: <strong id="liveQueuedCount" class="tabular-nums"><?= $queuedCount ?></strong>
                </span>
                <span class="px-2 py-0.5 rounded-md bg-blue-50 text-blue-700 border border-blue-200/80">
                    Processing: <strong id="liveProcessingCount" class="tabular-nums"><?= $processingCount ?></strong>
                </span>
                <span class="px-2 py-0.5 rounded-md bg-rose-50 text-rose-700 border border-rose-200/80">
                    Failed: <strong id="liveQueueFailedCount" class="tabular-nums"><?= $failedCount ?></strong>
                </span>
            </div>
        </div>

        <a href="<?= e(base_url('index.php?page=message')) ?>" class="px-4 py-2 text-[12px] font-bold text-white bg-emerald-600 hover:bg-emerald-700 rounded-lg shadow-subtle transition-all inline-flex items-center justify-center gap-1.5 btn-tactile active:scale-[0.98] touch-manipulation self-start sm:self-auto">
            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 4v16m8-8H4"></path></svg>
            <span>Send Message</span>
        </a>
    </div>

    <!-- Queue Table -->
    <section class="bg-white rounded-xl border border-slate-200/80 shadow-card overflow-hidden">
        <div class="px-4 sm:px-5 py-3 border-b border-slate-100 bg-white flex flex-col sm:flex-row sm:items-center justify-between gap-2.5">
            <h2 class="text-[13px] font-bold text-slate-900 tracking-tight">Recent Dispatches</h2>

            <div class="flex flex-wrap items-center gap-2">
                <div class="relative flex-1 sm:flex-initial sm:w-56 min-w-[160px]">
                    <input id="queueSearchInput" type="text" autocomplete="off" data-lpignore="true" oninput="filterQueueRows()" placeholder="Search recipient or text..." class="w-full pl-8 pr-3 py-1.5 text-[12px] placeholder:text-[11px] placeholder:text-slate-400 border border-slate-200 rounded-lg bg-white shadow-subtle focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500">
                    <svg class="w-3.5 h-3.5 text-slate-400 absolute left-2.5 top-2.5 pointer-events-none" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                </div>

                <div class="inline-flex items-center p-0.5 bg-slate-100 rounded-lg border border-slate-200/80 text-[11px] font-semibold shrink-0">
                    <button type="button" onclick="setQueueStatusFilter('all', this)" class="queue-filter-btn px-2.5 py-1 rounded-md bg-white shadow-xs text-slate-900 cursor-pointer">All</button>
                    <button type="button" onclick="setQueueStatusFilter('queued', this)" class="queue-filter-btn px-2.5 py-1 rounded-md text-slate-600 hover:text-slate-900 cursor-pointer">Queued</button>
                    <button type="button" onclick="setQueueStatusFilter('sent', this)" class="queue-filter-btn px-2.5 py-1 rounded-md text-slate-600 hover:text-slate-900 cursor-pointer">Sent</button>
                    <button type="button" onclick="setQueueStatusFilter('failed', this)" class="queue-filter-btn px-2.5 py-1 rounded-md text-slate-600 hover:text-slate-900 cursor-pointer">Failed</button>
                </div>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse whitespace-nowrap">
                <thead>
                    <tr class="bg-slate-50/70 text-[10px] font-bold text-slate-400 uppercase tracking-widest border-b border-slate-100 font-mono">
                        <th class="px-4 sm:px-5 py-3">ID</th>
                        <th class="px-4 sm:px-5 py-3">Recipient</th>
                        <th class="px-4 sm:px-5 py-3">Status</th>
                        <th class="px-4 sm:px-5 py-3">Attempts</th>
                        <th class="px-4 sm:px-5 py-3">Message</th>
                        <th class="px-4 sm:px-5 py-3">Error</th>
                        <th class="px-4 sm:px-5 py-3 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody id="liveQueueTable" class="divide-y divide-slate-100">
                    <?php foreach ($queueMessages as $message): ?>
                        <?php
                            $statusColors = [
                                'queued' => 'bg-slate-100 text-slate-700 border-slate-200',
                                'processing' => 'bg-blue-50 text-blue-700 border-blue-200',
                                'sent' => 'bg-emerald-50 text-emerald-700 border-emerald-200',
                                'delivered' => 'bg-teal-50 text-teal-700 border-teal-200',
                                'read' => 'bg-indigo-50 text-indigo-700 border-indigo-200',
                                'failed' => 'bg-rose-50 text-rose-700 border-rose-200',
                                'cancelled' => 'bg-orange-50 text-orange-700 border-orange-200'
                            ];
                            $dotColors = [
                                'queued' => 'bg-slate-500',
                                'processing' => 'bg-blue-500',
                                'sent' => 'bg-emerald-500',
                                'delivered' => 'bg-teal-500',
                                'read' => 'bg-indigo-500',
                                'failed' => 'bg-rose-500',
                                'cancelled' => 'bg-orange-500'
                            ];
                            $sc = $statusColors[$message['status']] ?? 'bg-slate-100 text-slate-700 border-slate-200';
                            $dc = $dotColors[$message['status']] ?? 'bg-slate-500';
                            $recipientText = (string) ($message['normalized_recipient'] ?: $message['recipient']);
                        ?>
                        <tr class="queue-row hover:bg-slate-50/60 transition-colors" data-status="<?= e($message['status']) ?>" data-search="<?= e(strtolower($recipientText . ' ' . ($message['body'] ?? ''))) ?>">
                            <td class="px-4 sm:px-5 py-3 text-[12px] font-mono text-slate-500 tabular-nums">#<?= (int) $message['id'] ?></td>
                            <td class="px-4 sm:px-5 py-3 text-[12px] font-mono font-medium text-slate-900 tabular-nums"><?= e($recipientText) ?></td>
                            <td class="px-4 sm:px-5 py-3">
                                <span class="px-2 py-0.5 text-[10px] font-semibold rounded-md border inline-flex items-center gap-1.5 <?= $sc ?>">
                                    <span class="w-1.5 h-1.5 rounded-full <?= $dc ?>"></span>
                                    <?= e(ucfirst($message['status'])) ?>
                                </span>
                            </td>
                            <td class="px-4 sm:px-5 py-3 text-[12px] text-slate-600 font-mono tabular-nums"><?= (int) $message['attempts'] ?>/<?= (int) $message['max_attempts'] ?></td>
                            <td class="px-4 sm:px-5 py-3 text-[12px] text-slate-600 truncate max-w-[220px] sm:max-w-xs" title="<?= e($message['body']) ?>"><?= e(mb_substr($message['body'], 0, 60)) ?><?= mb_strlen($message['body']) > 60 ? '...' : '' ?></td>
                            <td class="px-4 sm:px-5 py-3 text-[11px] text-rose-600 font-mono max-w-[180px] sm:max-w-xs truncate" title="<?= e($message['error_message'] ?? '') ?>"><?= e($message['error_message'] ?: '—') ?></td>
                            <td class="px-4 sm:px-5 py-3 text-right">
                                <div class="flex items-center justify-end gap-1.5">
                                    <?php if ($message['status'] === 'queued'): ?>
                                        <form method="post" action="<?= e(base_url('index.php?page=message-cancel')) ?>">
                                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                            <input type="hidden" name="id" value="<?= (int) $message['id'] ?>">
                                            <button type="submit" class="px-2.5 py-1 text-[11px] font-semibold text-rose-700 bg-white border border-rose-200 rounded-md hover:bg-rose-50 transition-colors cursor-pointer">Cancel</button>
                                        </form>
                                    <?php endif; ?>
                                    <?php if (in_array($message['status'], ['failed', 'cancelled'], true)): ?>
                                        <form method="post" action="<?= e(base_url('index.php?page=message-retry')) ?>">
                                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                            <input type="hidden" name="id" value="<?= (int) $message['id'] ?>">
                                            <button type="submit" class="px-2.5 py-1 text-[11px] font-semibold text-slate-700 bg-white border border-slate-200 rounded-md hover:bg-slate-50 transition-colors cursor-pointer">Retry</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$queueMessages): ?>
                        <tr class="whitespace-normal"><td colspan="7" class="px-5 py-12 text-center text-[13px] text-slate-500">
                            <p class="font-semibold text-slate-700">No messages in queue</p>
                            <p class="text-[12px] text-slate-400 mt-1">Sent and queued messages will appear here.</p>
                        </td></tr>
                    <?php endif; ?>
                    <tr id="noQueueFilterRow" class="hidden whitespace-normal">
                        <td colspan="7" class="px-5 py-8 text-center text-[12px] text-slate-500">No messages match your filter.</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- Pagination -->
        <?php if ($totalPages > 1): ?>
        <div class="px-4 sm:px-5 py-3 border-t border-slate-100 bg-slate-50/50 flex flex-wrap items-center justify-between gap-2">
            <div class="text-[12px] text-slate-500 font-medium">
                Showing <strong class="text-slate-900 font-mono tabular-nums"><?= (($queuePage - 1) * $queuePerPage) + 1 ?></strong>–<strong class="text-slate-900 font-mono tabular-nums"><?= min($totalQueueMessages, $queuePage * $queuePerPage) ?></strong> of <strong class="text-slate-900 font-mono tabular-nums"><?= $totalQueueMessages ?></strong>
            </div>
            <div class="flex items-center gap-1.5">
                <?php if ($queuePage > 1): ?>
                    <a href="<?= e(base_url('index.php?page=queue&p=' . ($queuePage - 1))) ?>" class="px-3 py-1.5 text-[12px] font-semibold text-slate-700 bg-white border border-slate-200 rounded-md hover:bg-slate-50 transition-colors">Prev</a>
                <?php else: ?>
                    <button disabled class="px-3 py-1.5 text-[12px] font-semibold text-slate-400 bg-slate-50 border border-slate-200/60 rounded-md cursor-not-allowed">Prev</button>
                <?php endif; ?>

                <span class="px-2 text-[12px] font-semibold text-slate-700 font-mono tabular-nums"><?= $queuePage ?> / <?= $totalPages ?></span>

                <?php if ($queuePage < $totalPages): ?>
                    <a href="<?= e(base_url('index.php?page=queue&p=' . ($queuePage + 1))) ?>" class="px-3 py-1.5 text-[12px] font-semibold text-slate-700 bg-white border border-slate-200 rounded-md hover:bg-slate-50 transition-colors">Next</a>
                <?php else: ?>
                    <button disabled class="px-3 py-1.5 text-[12px] font-semibold text-slate-400 bg-slate-50 border border-slate-200/60 rounded-md cursor-not-allowed">Next</button>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    </section>

    <script>
        let activeQueueStatus = 'all';

        function setQueueStatusFilter(status, btn) {
            activeQueueStatus = status;
            document.querySelectorAll('.queue-filter-btn').forEach(b => {
                b.className = 'queue-filter-btn px-2.5 py-1 rounded-md text-slate-600 hover:text-slate-900 cursor-pointer';
            });
            btn.className = 'queue-filter-btn px-2.5 py-1 rounded-md bg-white shadow-xs text-slate-900 cursor-pointer';
            filterQueueRows();
        }

        function filterQueueRows() {
            const q = (document.getElementById('queueSearchInput')?.value || '').toLowerCase().trim();
            const rows = document.querySelectorAll('.queue-row');
            let visible = 0;

            rows.forEach(row => {
                const status = row.dataset.status || '';
                const text = row.dataset.search || '';
                const show = (!q || text.includes(q)) && (activeQueueStatus === 'all' || status === activeQueueStatus);
                row.classList.toggle('hidden', !show);
                if (show) visible++;
            });

            const emptyFilter = document.getElementById('noQueueFilterRow');
            if (emptyFilter) emptyFilter.classList.toggle('hidden', !(visible === 0 && rows.length > 0));
        }
    </script>
