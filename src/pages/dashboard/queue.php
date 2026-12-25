    <h1 class="sr-only">Message queue</h1>
    <!-- Single Compact Toolbar (title comes from top navbar) -->
    <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-2.5 pb-3.5 mb-4 border-b border-slate-200">
        <div class="flex flex-wrap items-center gap-2">
            <div class="inline-flex items-center p-0.5 bg-white rounded-md border border-slate-200 text-xs font-medium" role="group" aria-label="Filter by status">
                <?php foreach (['all' => 'All', 'queued' => 'Queued', 'sent' => 'Sent', 'failed' => 'Failed'] as $filterKey => $filterLabel): ?>
                <a href="<?= e(base_url('index.php?page=queue&status=' . $filterKey . ($queueSearch !== '' ? '&q=' . urlencode($queueSearch) : ''))) ?>"
                   aria-pressed="<?= $queueStatus === $filterKey ? 'true' : 'false' ?>"
                   class="queue-filter-btn px-2.5 py-1 rounded <?= $queueStatus === $filterKey ? 'bg-slate-900 text-white' : 'text-slate-600 hover:text-slate-900' ?>"><?= $filterLabel ?></a>
                <?php endforeach; ?>
            </div>

            <div class="flex items-center gap-1.5 text-meta">
                <span class="px-2 py-0.5 rounded-md bg-slate-100 text-slate-700 border border-slate-200">
                    Queued <strong id="liveQueuedCount" class="tabular-nums font-mono"><?= $queuedCount ?></strong>
                </span>
                <span class="px-2 py-0.5 rounded-md bg-blue-50 text-blue-700 border border-blue-200">
                    Processing <strong id="liveProcessingCount" class="tabular-nums font-mono"><?= $processingCount ?></strong>
                </span>
                <span class="px-2 py-0.5 rounded-md bg-rose-50 text-rose-700 border border-rose-200">
                    Failed <strong id="liveQueueFailedCount" class="tabular-nums font-mono"><?= $failedCount ?></strong>
                </span>
                <span id="queueStaleIndicator" role="status" aria-live="polite" class="hidden px-2 py-0.5 rounded-md bg-amber-50 text-amber-700 border border-amber-200"></span>
            </div>
        </div>

        <div class="flex items-center gap-2">
            <form method="get" action="<?= e(base_url('index.php')) ?>" class="relative flex-1 sm:w-56" role="search">
                <input type="hidden" name="page" value="queue">
                <input type="hidden" name="status" value="<?= e($queueStatus) ?>">
                <span class="absolute inset-y-0 left-0 pl-2.5 flex items-center pointer-events-none text-slate-500">
                    <i data-lucide="search" class="w-3.5 h-3.5"></i>
                </span>
                <input id="queueSearchInput" name="q" type="search" autocomplete="off" data-lpignore="true" value="<?= e($queueSearch) ?>" aria-label="Search recipient or message text" placeholder="Search recipient or text, then Enter" class="w-full pl-8 pr-3 py-1.5 text-xs placeholder:text-slate-500 border border-slate-300 rounded-md bg-white focus:outline-none focus:ring-2 focus:ring-slate-900/15 focus:border-slate-900">
            </form>
            <?php if ($queueStatus !== 'all' || $queueSearch !== ''): ?>
            <a href="<?= e(base_url('index.php?page=queue')) ?>" class="text-xs font-medium text-slate-600 hover:text-slate-900 underline shrink-0">Clear filter</a>
            <?php endif; ?>

            <a href="<?= e(base_url('index.php?page=message')) ?>" class="px-3 py-1.5 text-xs font-medium text-white bg-slate-900 hover:bg-slate-800 rounded-md transition-colors inline-flex items-center gap-1.5 shrink-0">
                <i data-lucide="plus" class="w-3.5 h-3.5"></i>
                <span>Send Message</span>
            </a>
        </div>
    </div>

    <!-- Queue Table -->
    <section class="bg-white rounded-lg border border-slate-200 overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full min-w-[840px] table-fixed text-left border-collapse">
                <thead>
                    <tr class="bg-slate-50 text-meta font-semibold text-slate-500 uppercase tracking-wider border-b border-slate-200">
                        <th class="px-4 py-2.5 w-24">Message ID</th>
                        <th class="px-4 py-2.5 w-36">Recipient</th>
                        <th class="px-4 py-2.5 w-28">Status</th>
                        <th class="px-4 py-2.5">Message</th>
                        <th class="px-4 py-2.5 w-56">Timestamp</th>
                        <th class="px-4 py-2.5 w-24 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody id="liveQueueTable" class="divide-y divide-slate-100 wg-queue-reserved">
                    <?php foreach ($queueMessages as $idx => $message): ?>
                        <?php
                            $statusColors = [
                                'queued' => 'bg-slate-100 text-slate-700 border-slate-200',
                                'processing' => 'bg-blue-50 text-blue-700 border-blue-200',
                                'sent' => 'bg-emerald-50 text-emerald-700 border-emerald-200',
                                'delivered' => 'bg-teal-50 text-teal-700 border-teal-200',
                                'read' => 'bg-slate-50 text-slate-600 border-slate-200',
                                'failed' => 'bg-rose-50 text-rose-700 border-rose-200',
                                'cancelled' => 'bg-orange-50 text-orange-700 border-orange-200'
                            ];
                            $dotColors = [
                                'queued' => 'bg-slate-500',
                                'processing' => 'bg-blue-500',
                                'sent' => 'bg-emerald-500',
                                'delivered' => 'bg-teal-500',
                                'read' => 'bg-slate-600',
                                'failed' => 'bg-rose-500',
                                'cancelled' => 'bg-orange-500'
                            ];
                            $sc = $statusColors[$message['status']] ?? 'bg-slate-100 text-slate-700 border-slate-200';
                            $dc = $dotColors[$message['status']] ?? 'bg-slate-500';
                            $recipientText = (string) ($message['normalized_recipient'] ?: $message['recipient']);
                            $modalItem = [
                                'id' => (int) $message['id'],
                                'recipient' => $recipientText,
                                'status' => (string) $message['status'],
                                'status_label' => ucfirst((string) $message['status']),
                                'attempts' => (int) $message['attempts'],
                                'max_attempts' => (int) $message['max_attempts'],
                                'message_type' => (string) ($message['message_type'] ?? 'text'),
                                'body' => (string) ($message['body'] ?? ''),
                                'error_message' => (string) ($message['error_message'] ?? ''),
                                'created_at' => format_user_time($message['created_at'] ?? ''),
                            ];
                        ?>
                        <tr id="queueRow-<?= (int) $message['id'] ?>" class="queue-row hover:bg-slate-50/70 transition-colors" data-status="<?= e($message['status']) ?>" data-search="<?= e(strtolower($recipientText . ' ' . ($message['body'] ?? ''))) ?>">
                            <td class="px-4 py-2.5 text-xs font-mono text-slate-500 tabular-nums">#<?= (int) $message['id'] ?></td>
                            <td class="px-4 py-2.5 text-xs font-mono font-medium text-slate-900 tabular-nums truncate"><?= e($recipientText) ?></td>
                            <td class="queue-status-cell px-4 py-2.5">
                                <span class="px-2 py-0.5 text-meta font-semibold rounded border inline-flex items-center gap-1.5 <?= $sc ?>">
                                    <span class="w-1.5 h-1.5 rounded-full <?= $dc ?>"></span>
                                    <?= e(ucfirst($message['status'])) ?>
                                </span>
                            </td>
                            <td class="px-4 py-2.5 text-xs text-slate-600">
                                <div class="truncate" title="<?= e($message['body']) ?>"><?= e($message['body']) ?></div>
                            </td>
                            <td class="px-4 py-2.5 text-xs font-mono text-slate-500 tabular-nums whitespace-nowrap"><?= e(format_user_time($message['created_at'] ?? '')) ?></td>
                            <td class="px-4 py-2.5 text-right">
                                <button type="button" class="queue-view-btn inline-flex items-center gap-1 px-2.5 py-1 text-meta font-medium text-slate-700 bg-white border border-slate-300 rounded-md hover:bg-slate-50 transition-colors cursor-pointer" data-item='<?= e(json_encode($modalItem, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)) ?>' onclick="openQueueDetailModal(JSON.parse(this.dataset.item))">
                                    <i data-lucide="eye" class="w-3 h-3 text-slate-500"></i>
                                    <span>View</span>
                                </button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$queueMessages): ?>
                        <tr class="whitespace-normal"><td colspan="6" class="px-5 py-10 text-center text-xs text-slate-500">
                            <?php if ($queueStatus !== 'all' || $queueSearch !== ''): ?>
                            <p class="font-semibold text-slate-700">No messages match this filter</p>
                            <p class="text-meta text-slate-500 mt-1">Try a different status or search, or <a class="underline font-medium" href="<?= e(base_url('index.php?page=queue')) ?>">clear the filter</a>.</p>
                            <?php else: ?>
                            <p class="font-semibold text-slate-700">Queue is empty</p>
                            <p class="text-meta text-slate-500 mt-1">Messages you send will show up here. <a class="underline font-medium" href="<?= e(base_url('index.php?page=message')) ?>">Send your first message</a>.</p>
                            <?php endif; ?>
                        </td></tr>
                    <?php endif; ?>
                    <tr id="noQueueFilterRow" class="hidden whitespace-normal">
                        <td colspan="6" class="px-5 py-8 text-center text-xs text-slate-500">No messages match your filter.</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- Pagination -->
        <?php if ($totalPages > 1): ?>
        <div class="px-4 py-2.5 border-t border-slate-200 bg-slate-50 flex flex-wrap items-center justify-between gap-2">
            <div class="text-xs text-slate-500">
                Showing <strong class="text-slate-900 font-mono tabular-nums"><?= (($queuePage - 1) * $queuePerPage) + 1 ?></strong>–<strong class="text-slate-900 font-mono tabular-nums"><?= min($totalQueueMessages, $queuePage * $queuePerPage) ?></strong> of <strong class="text-slate-900 font-mono tabular-nums"><?= $totalQueueMessages ?></strong>
            </div>
            <div class="flex items-center gap-1.5">
                <?php $queueFilterQuery = '&status=' . urlencode($queueStatus) . ($queueSearch !== '' ? '&q=' . urlencode($queueSearch) : ''); ?>
                <?php if ($queuePage > 1): ?>
                    <a href="<?= e(base_url('index.php?page=queue&p=' . ($queuePage - 1) . $queueFilterQuery)) ?>" class="px-2.5 py-1 text-xs font-medium text-slate-700 bg-white border border-slate-300 rounded-md hover:bg-slate-50 transition-colors">Previous</a>
                <?php else: ?>
                    <button disabled class="px-2.5 py-1 text-xs font-medium text-slate-500 bg-slate-100 border border-slate-200 rounded-md cursor-not-allowed">Previous</button>
                <?php endif; ?>

                <span class="px-2 text-xs font-medium text-slate-700 font-mono tabular-nums"><?= $queuePage ?> / <?= $totalPages ?></span>

                <?php if ($queuePage < $totalPages): ?>
                    <a href="<?= e(base_url('index.php?page=queue&p=' . ($queuePage + 1) . $queueFilterQuery)) ?>" class="px-2.5 py-1 text-xs font-medium text-slate-700 bg-white border border-slate-300 rounded-md hover:bg-slate-50 transition-colors">Next</a>
                <?php else: ?>
                    <button disabled class="px-2.5 py-1 text-xs font-medium text-slate-500 bg-slate-100 border border-slate-200 rounded-md cursor-not-allowed">Next</button>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    </section>

    <!-- Dead-letter queue: webhook jobs that exhausted retries + terminal message failures -->
    <section class="bg-white rounded-lg border border-slate-200 overflow-hidden mt-4" aria-label="Dead-letter queue">
        <div class="px-4 py-3 border-b border-slate-200 flex flex-wrap items-center justify-between gap-2">
            <div class="flex items-center gap-2">
                <h2 class="text-body-sm font-bold text-slate-900">Dead-letter queue</h2>
                <span class="px-2 py-0.5 rounded-md bg-rose-50 text-rose-700 border border-rose-200 text-meta">Webhook DLQ <strong class="tabular-nums font-mono"><?= (int) $webhookDeadLetterCount ?></strong></span>
                <a href="<?= e(base_url('index.php?page=queue&status=failed')) ?>" class="px-2 py-0.5 rounded-md bg-slate-100 text-slate-700 border border-slate-200 text-meta hover:bg-slate-200 transition-colors">Failed messages <strong class="tabular-nums font-mono"><?= (int) $failedCount ?></strong></a>
            </div>
            <?php if ($webhookDeadLetterCount > 0): ?>
            <form method="post" action="<?= e(base_url('index.php?page=webhook-replay')) ?>" onsubmit="return confirm('Replay up to 100 dead-letter webhook jobs?');">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="all" value="1">
                <button type="submit" class="px-3 py-1.5 text-xs font-semibold text-white bg-slate-900 hover:bg-slate-800 rounded-md transition-colors cursor-pointer">Replay all (max 100)</button>
            </form>
            <?php endif; ?>
        </div>
        <?php if (!$deadLetterWebhooks): ?>
        <p class="px-4 py-6 text-xs text-slate-500 text-center">No dead-letter webhook jobs. Webhooks that exhaust their retries will appear here for replay.</p>
        <?php else: ?>
        <div class="overflow-x-auto">
            <table class="w-full min-w-[720px] text-left border-collapse">
                <thead>
                    <tr class="bg-slate-50 text-meta font-semibold text-slate-500 uppercase tracking-wider border-b border-slate-200">
                        <th class="px-4 py-2.5">Job</th>
                        <th class="px-4 py-2.5">Event</th>
                        <th class="px-4 py-2.5">Attempts</th>
                        <th class="px-4 py-2.5">Last error</th>
                        <th class="px-4 py-2.5">Queued</th>
                        <th class="px-4 py-2.5 text-right">Action</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php foreach ($deadLetterWebhooks as $dlqJob): ?>
                    <tr class="hover:bg-slate-50/70 transition-colors">
                        <td class="px-4 py-2.5 text-xs font-mono text-slate-500 tabular-nums">#<?= (int) $dlqJob['id'] ?></td>
                        <td class="px-4 py-2.5 text-xs font-medium text-slate-800"><?= e((string) $dlqJob['event']) ?></td>
                        <td class="px-4 py-2.5 text-xs font-mono text-slate-600 tabular-nums"><?= (int) $dlqJob['attempts'] ?> / <?= (int) $dlqJob['max_attempts'] ?></td>
                        <td class="px-4 py-2.5 text-xs text-rose-700 max-w-[280px] truncate" title="<?= e((string) ($dlqJob['last_error'] ?? '')) ?>"><?= e((string) ($dlqJob['last_error'] ?? '')) ?></td>
                        <td class="px-4 py-2.5 text-xs font-mono text-slate-500 tabular-nums whitespace-nowrap"><?= e(format_user_time($dlqJob['created_at'] ?? '')) ?></td>
                        <td class="px-4 py-2.5 text-right">
                            <form method="post" action="<?= e(base_url('index.php?page=webhook-replay')) ?>" class="inline">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="id" value="<?= (int) $dlqJob['id'] ?>">
                                <button type="submit" class="px-2.5 py-1 text-meta font-semibold text-white bg-slate-900 hover:bg-slate-800 rounded-md transition-colors cursor-pointer">Replay</button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($webhookDeadLetterCount > count($deadLetterWebhooks)): ?>
        <p class="px-4 py-2 text-meta text-slate-500 border-t border-slate-100">Showing latest <?= count($deadLetterWebhooks) ?> of <?= (int) $webhookDeadLetterCount ?> dead-letter jobs.</p>
        <?php endif; ?>
        <?php endif; ?>
    </section>

    <!-- Queue Message Detail & Actions Modal -->
    <div id="queueDetailModal" class="fixed inset-0 z-50 hidden opacity-0 transition-opacity duration-150" role="dialog" aria-modal="true" aria-labelledby="qdModalTitle">
        <div class="fixed inset-0 bg-slate-900/45 backdrop-blur-[1px]" onclick="closeQueueDetailModal()"></div>
        <div class="fixed inset-0 z-10 flex items-center justify-center p-4">
            <div id="queueDetailPanel" class="w-full max-w-md rounded-xl bg-white border border-slate-200 shadow-2xl overflow-hidden transform scale-95 opacity-0 transition duration-150 ease-out">
                <div class="px-5 py-3.5 border-b border-slate-200 flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <div class="flex items-center gap-2">
                            <h3 id="qdModalTitle" class="text-sm font-semibold text-slate-900 font-mono truncate"></h3>
                            <span id="qdStatusBadge" class="px-2 py-0.5 rounded text-meta font-semibold border shrink-0"></span>
                        </div>
                        <p class="text-meta font-mono text-slate-500 mt-0.5">
                            Queue #<span id="qdId"></span> &middot; Attempts: <span id="qdAttempts" class="text-slate-700"></span> &middot; <span id="qdCreated"></span>
                        </p>
                    </div>
                    <button type="button" onclick="closeQueueDetailModal()" class="text-slate-500 hover:text-slate-700 p-1 rounded-md hover:bg-slate-100 transition-colors cursor-pointer" aria-label="Close">
                        <i data-lucide="x" class="w-4 h-4"></i>
                    </button>
                </div>

                <div class="p-5 space-y-3 max-h-[60vh] overflow-y-auto">
                    <div>
                        <span class="block text-meta font-semibold uppercase tracking-wider text-slate-500 mb-1">Message</span>
                        <div id="qdBody" class="p-3 rounded-lg bg-slate-50 border border-slate-200 text-xs text-slate-800 whitespace-pre-wrap break-words leading-relaxed"></div>
                    </div>

                    <div id="qdErrorWrap" class="hidden">
                        <span class="block text-meta font-semibold uppercase tracking-wider text-rose-600 mb-1">Error</span>
                        <div id="qdError" class="p-2.5 rounded-lg bg-rose-50 border border-rose-200 text-meta font-mono text-rose-700 break-words"></div>
                    </div>
                </div>

                <div class="px-5 py-3 bg-slate-50 border-t border-slate-200 flex items-center justify-between gap-2">
                    <div class="flex items-center gap-2">
                        <form id="qdCancelForm" method="post" action="<?= e(base_url('index.php?page=message-cancel')) ?>" class="hidden">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="id" id="qdCancelId" value="">
                            <button type="submit" class="px-3 py-1.5 text-xs font-medium text-rose-700 bg-white border border-rose-200 hover:bg-rose-50 rounded-md transition-colors cursor-pointer">
                                Cancel Message
                            </button>
                        </form>
                        <form id="qdRetryForm" method="post" action="<?= e(base_url('index.php?page=message-retry')) ?>" class="hidden">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="id" id="qdRetryId" value="">
                            <button type="submit" class="px-3 py-1.5 text-xs font-medium text-white bg-slate-900 hover:bg-slate-800 rounded-md transition-colors cursor-pointer">
                                Retry Message
                            </button>
                        </form>
                    </div>
                    <button type="button" onclick="closeQueueDetailModal()" class="px-3 py-1.5 text-xs font-medium text-slate-700 bg-white border border-slate-300 hover:bg-slate-50 rounded-md transition-colors cursor-pointer ml-auto">
                        Close
                    </button>
                </div>
            </div>
        </div>
    </div>

    <script>
        // Status filter and search are server-side (URL params), so every
        // rendered row already matches. This only keeps the empty-filter
        // row in sync after live polling re-renders the table.
        function filterQueueRows() {
            const rows = document.querySelectorAll('.queue-row');
            const emptyFilter = document.getElementById('noQueueFilterRow');
            if (emptyFilter) emptyFilter.classList.add('hidden');
            rows.forEach(row => row.classList.remove('hidden'));
        }

        let activeQueueItem = null;

        async function submitQueueAction(formEl, nextStatus) {
            const btn = formEl.querySelector('button[type="submit"]');
            if (btn) btn.disabled = true;
            try {
                const body = new URLSearchParams(new FormData(formEl));
                const res = await fetch(formEl.action, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: body.toString(),
                    credentials: 'same-origin'
                });
                const data = await res.json().catch(() => ({}));
                if (!res.ok || data.ok === false) {
                    throw new Error(data.error || 'Action failed');
                }

                if (activeQueueItem) {
                    const prevStatus = activeQueueItem.status;
                    activeQueueItem.status = nextStatus;
                    activeQueueItem.status_label = nextStatus.charAt(0).toUpperCase() + nextStatus.slice(1);
                    const row = document.getElementById('queueRow-' + activeQueueItem.id);
                    if (row) {
                        row.dataset.status = nextStatus;
                        const viewBtn = row.querySelector('.queue-view-btn');
                        if (viewBtn) viewBtn.dataset.item = JSON.stringify(activeQueueItem);
                        const statusCell = row.querySelector('.queue-status-cell');
                        if (statusCell) {
                            const cls = nextStatus === 'queued'
                                ? 'bg-slate-100 text-slate-700 border-slate-200'
                                : 'bg-orange-50 text-orange-700 border-orange-200';
                            const dot = nextStatus === 'queued' ? 'bg-slate-500' : 'bg-orange-500';
                            statusCell.innerHTML = `<span class="px-2 py-0.5 text-meta font-semibold rounded border inline-flex items-center gap-1.5 ${cls}"><span class="w-1.5 h-1.5 rounded-full ${dot}"></span>${activeQueueItem.status_label}</span>`;
                        }
                    }
                    const qEl = document.getElementById('liveQueuedCount');
                    const fEl = document.getElementById('liveQueueFailedCount');
                    if (qEl && prevStatus === 'queued' && nextStatus === 'cancelled') {
                        qEl.textContent = String(Math.max(0, Number(qEl.textContent || 0) - 1));
                    } else if (qEl && nextStatus === 'queued') {
                        qEl.textContent = String(Number(qEl.textContent || 0) + 1);
                        if (fEl && prevStatus === 'failed') {
                            fEl.textContent = String(Math.max(0, Number(fEl.textContent || 0) - 1));
                        }
                    }
                    filterQueueRows();
                }

                closeQueueDetailModal();
                if (typeof showToast === 'function') showToast(data.message || 'Queue updated.', 'success');
            } catch (err) {
                if (typeof showToast === 'function') showToast(err.message, 'error');
            } finally {
                if (btn) btn.disabled = false;
            }
        }

        function openQueueDetailModal(item) {
            if (!item) return;
            activeQueueItem = Object.assign({}, item);
            const modal = document.getElementById('queueDetailModal');
            const panel = document.getElementById('queueDetailPanel');
            if (!modal || !panel) return;

            document.getElementById('qdModalTitle').textContent = item.recipient || 'Recipient';
            document.getElementById('qdId').textContent = String(item.id || '');
            document.getElementById('qdAttempts').textContent = `${item.attempts || 0}/${item.max_attempts || 3}`;
            document.getElementById('qdCreated').textContent = item.created_at || '';
            document.getElementById('qdBody').textContent = item.body || '(empty)';

            const badge = document.getElementById('qdStatusBadge');
            badge.textContent = item.status_label || item.status || '';
            badge.className = 'px-2 py-0.5 rounded text-meta font-semibold border shrink-0 ' + (
                item.status === 'sent' || item.status === 'delivered' || item.status === 'read'
                    ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                    : (item.status === 'failed'
                        ? 'bg-rose-50 text-rose-700 border-rose-200'
                        : 'bg-slate-100 text-slate-700 border-slate-200')
            );

            const errWrap = document.getElementById('qdErrorWrap');
            const errEl = document.getElementById('qdError');
            if (item.error_message) {
                errEl.textContent = item.error_message;
                errWrap.classList.remove('hidden');
            } else {
                errWrap.classList.add('hidden');
            }

            const cancelForm = document.getElementById('qdCancelForm');
            const retryForm = document.getElementById('qdRetryForm');
            if (item.status === 'queued') {
                document.getElementById('qdCancelId').value = item.id;
                cancelForm.classList.remove('hidden');
                cancelForm.onsubmit = (e) => { e.preventDefault(); submitQueueAction(cancelForm, 'cancelled'); };
            } else {
                cancelForm.classList.add('hidden');
            }

            if (item.status === 'failed' || item.status === 'cancelled') {
                document.getElementById('qdRetryId').value = item.id;
                retryForm.classList.remove('hidden');
                retryForm.onsubmit = (e) => { e.preventDefault(); submitQueueAction(retryForm, 'queued'); };
            } else {
                retryForm.classList.add('hidden');
            }

            modal.classList.remove('hidden');
            requestAnimationFrame(() => {
                modal.classList.remove('opacity-0');
                panel.classList.remove('scale-95', 'opacity-0');
                panel.classList.add('scale-100', 'opacity-100');
            });
            if (window.refreshLucideIcons) window.refreshLucideIcons(modal);
        }

        function closeQueueDetailModal() {
            const modal = document.getElementById('queueDetailModal');
            const panel = document.getElementById('queueDetailPanel');
            if (!modal || !panel) return;
            modal.classList.add('opacity-0');
            panel.classList.remove('scale-100', 'opacity-100');
            panel.classList.add('scale-95', 'opacity-0');
            setTimeout(() => { modal.classList.add('hidden'); }, 150);
        }

        document.addEventListener('keydown', function (e) {
            const modal = document.getElementById('queueDetailModal');
            if (e.key === 'Escape' && modal && !modal.classList.contains('hidden')) {
                closeQueueDetailModal();
            }
        });
    </script>
