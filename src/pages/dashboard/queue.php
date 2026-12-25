    <h1 class="sr-only">Message queue</h1>
    <!-- Single Compact Toolbar (title comes from top navbar) -->
    <div id="queueToolbar" class="flex flex-col lg:flex-row lg:items-center justify-between gap-2.5 pb-3.5 mb-4 border-b border-slate-200" data-list-url="<?= e(base_url('index.php?page=queue-list')) ?>" data-queue-url="<?= e(base_url('index.php?page=queue')) ?>" data-replay-url="<?= e(base_url('index.php?page=webhook-replay')) ?>" data-csrf="<?= e(csrf_token()) ?>" data-status="<?= e($queueStatus) ?>" data-q="<?= e($queueSearch) ?>" data-page="<?= (int) $queuePage ?>">
        <div class="flex flex-wrap items-center gap-2">
            <div id="queueFilterGroup" class="inline-flex items-center p-0.5 bg-white rounded-md border border-slate-200 text-xs font-medium" role="group" aria-label="Filter by status">
                <?php foreach (['all' => 'All', 'queued' => 'Queued', 'sent' => 'Sent', 'failed' => 'Failed'] as $filterKey => $filterLabel): ?>
                <a href="<?= e(base_url('index.php?page=queue&status=' . $filterKey . ($queueSearch !== '' ? '&q=' . urlencode($queueSearch) : ''))) ?>"
                   data-status="<?= e($filterKey) ?>"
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
            <form id="queueSearchForm" method="get" action="<?= e(base_url('index.php')) ?>" class="relative flex-1 sm:w-56" role="search">
                <input type="hidden" name="page" value="queue">
                <input type="hidden" name="status" id="queueStatusInput" value="<?= e($queueStatus) ?>">
                <span class="absolute inset-y-0 left-0 pl-2.5 flex items-center pointer-events-none text-slate-500">
                    <i data-lucide="search" class="w-3.5 h-3.5"></i>
                </span>
                <input id="queueSearchInput" name="q" type="search" autocomplete="off" data-lpignore="true" value="<?= e($queueSearch) ?>" aria-label="Search recipient or message text" placeholder="Search recipient or text, then Enter" class="w-full pl-8 pr-3 py-1.5 text-xs placeholder:text-slate-500 border border-slate-300 rounded-md bg-white focus:outline-none focus:ring-2 focus:ring-slate-900/15 focus:border-slate-900">
            </form>
            <a id="queueClearFilter" href="<?= e(base_url('index.php?page=queue')) ?>" class="text-xs font-medium text-slate-600 hover:text-slate-900 underline shrink-0 <?= ($queueStatus !== 'all' || $queueSearch !== '') ? '' : 'hidden' ?>">Clear filter</a>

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
        <div id="queuePaginationFooter" class="px-4 py-2.5 border-t border-slate-200 bg-slate-50 flex flex-wrap items-center justify-between gap-2 <?= $totalPages > 1 ? '' : 'hidden' ?>">
            <?php if ($totalPages > 1): ?>
            <div class="text-xs text-slate-500">
                Showing <strong class="text-slate-900 font-mono tabular-nums"><?= (($queuePage - 1) * $queuePerPage) + 1 ?></strong>–<strong class="text-slate-900 font-mono tabular-nums"><?= min($totalQueueMessages, $queuePage * $queuePerPage) ?></strong> of <strong class="text-slate-900 font-mono tabular-nums"><?= $totalQueueMessages ?></strong>
            </div>
            <div class="flex items-center gap-1.5">
                <?php $queueFilterQuery = '&status=' . urlencode($queueStatus) . ($queueSearch !== '' ? '&q=' . urlencode($queueSearch) : ''); ?>
                <?php if ($queuePage > 1): ?>
                    <a href="<?= e(base_url('index.php?page=queue&p=' . ($queuePage - 1) . $queueFilterQuery)) ?>" data-page="<?= (int) ($queuePage - 1) ?>" class="queue-page-link px-2.5 py-1 text-xs font-medium text-slate-700 bg-white border border-slate-300 rounded-md hover:bg-slate-50 transition-colors">Previous</a>
                <?php else: ?>
                    <button disabled class="px-2.5 py-1 text-xs font-medium text-slate-500 bg-slate-100 border border-slate-200 rounded-md cursor-not-allowed">Previous</button>
                <?php endif; ?>

                <span class="px-2 text-xs font-medium text-slate-700 font-mono tabular-nums"><?= $queuePage ?> / <?= $totalPages ?></span>

                <?php if ($queuePage < $totalPages): ?>
                    <a href="<?= e(base_url('index.php?page=queue&p=' . ($queuePage + 1) . $queueFilterQuery)) ?>" data-page="<?= (int) ($queuePage + 1) ?>" class="queue-page-link px-2.5 py-1 text-xs font-medium text-slate-700 bg-white border border-slate-300 rounded-md hover:bg-slate-50 transition-colors">Next</a>
                <?php else: ?>
                    <button disabled class="px-2.5 py-1 text-xs font-medium text-slate-500 bg-slate-100 border border-slate-200 rounded-md cursor-not-allowed">Next</button>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Dead-letter queue: webhook jobs that exhausted retries + terminal message failures -->
    <section id="dlqSection" class="bg-white rounded-lg border border-slate-200 overflow-hidden mt-4" aria-label="Dead-letter queue">
        <div class="px-4 py-3 border-b border-slate-200 flex flex-wrap items-center justify-between gap-2">
            <div class="flex items-center gap-2">
                <h2 class="text-body-sm font-bold text-slate-900">Dead-letter queue</h2>
                <span class="px-2 py-0.5 rounded-md bg-rose-50 text-rose-700 border border-rose-200 text-meta">Webhook DLQ <strong id="dlqCountBadge" class="tabular-nums font-mono"><?= (int) $webhookDeadLetterCount ?></strong></span>
                <a id="dlqFailedMessagesLink" href="<?= e(base_url('index.php?page=queue&status=failed')) ?>" class="px-2 py-0.5 rounded-md bg-slate-100 text-slate-700 border border-slate-200 text-meta hover:bg-slate-200 transition-colors">Failed messages <strong id="dlqFailedCountBadge" class="tabular-nums font-mono"><?= (int) $failedCount ?></strong></a>
            </div>
            <div id="dlqReplayAllWrap" class="<?= $webhookDeadLetterCount > 0 ? '' : 'hidden' ?>">
            <form id="dlqReplayAllForm" method="post" action="<?= e(base_url('index.php?page=webhook-replay')) ?>" onsubmit="return confirm('Replay up to 100 dead-letter webhook jobs?');">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="all" value="1">
                <button type="submit" class="px-3 py-1.5 text-xs font-semibold text-white bg-slate-900 hover:bg-slate-800 rounded-md transition-colors cursor-pointer">Replay all (max 100)</button>
            </form>
            </div>
        </div>
        <div id="dlqBodyWrap">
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
                            <form method="post" action="<?= e(base_url('index.php?page=webhook-replay')) ?>" class="inline dlq-replay-form">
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
        </div>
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

        const onQueueKeydown = function (e) {
            const modal = document.getElementById('queueDetailModal');
            if (e.key === 'Escape' && modal && !modal.classList.contains('hidden')) {
                closeQueueDetailModal();
            }
        };
        document.addEventListener('keydown', onQueueKeydown);
        if (window.WGNavShell && typeof window.WGNavShell.registerCleanup === 'function') {
            window.WGNavShell.registerCleanup(function () {
                document.removeEventListener('keydown', onQueueKeydown);
            });
        }

        // No-reload Queue filters, search, pagination, and webhook replay.
        // Non-JS GET links/forms and POST+redirect replay remain intact.
        function initQueuePage() {
            const toolbar = document.getElementById('queueToolbar');
            const tableBody = document.getElementById('liveQueueTable');
            const paginationFooter = document.getElementById('queuePaginationFooter');
            const searchForm = document.getElementById('queueSearchForm');
            const searchInput = document.getElementById('queueSearchInput');
            const statusInput = document.getElementById('queueStatusInput');
            const clearFilter = document.getElementById('queueClearFilter');
            const dlqSection = document.getElementById('dlqSection');
            const dlqCountBadge = document.getElementById('dlqCountBadge');
            const dlqFailedCountBadge = document.getElementById('dlqFailedCountBadge');
            const dlqReplayAllWrap = document.getElementById('dlqReplayAllWrap');
            const dlqReplayAllForm = document.getElementById('dlqReplayAllForm');
            const dlqBodyWrap = document.getElementById('dlqBodyWrap');

            if (!toolbar || !toolbar.dataset.listUrl) return;

            const esc = (s) => (window.WGCore && window.WGCore.escapeHtml)
                ? window.WGCore.escapeHtml(s)
                : String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
            const toast = (msg, type = 'success') => {
                if (typeof window.showToast === 'function') window.showToast(msg, type);
            };

            const statusColors = {
                'queued': 'bg-slate-100 text-slate-700 border-slate-200',
                'processing': 'bg-blue-50 text-blue-700 border-blue-200',
                'sent': 'bg-emerald-50 text-emerald-700 border-emerald-200',
                'delivered': 'bg-teal-50 text-teal-700 border-teal-200',
                'read': 'bg-slate-50 text-slate-600 border-slate-200',
                'failed': 'bg-rose-50 text-rose-700 border-rose-200',
                'cancelled': 'bg-orange-50 text-orange-700 border-orange-200'
            };
            const dotColors = {
                'queued': 'bg-slate-500',
                'processing': 'bg-blue-500',
                'sent': 'bg-emerald-500',
                'delivered': 'bg-teal-500',
                'read': 'bg-slate-600',
                'failed': 'bg-rose-500',
                'cancelled': 'bg-orange-500'
            };

            let navSeq = 0;
            const state = {
                status: toolbar.dataset.status || 'all',
                q: toolbar.dataset.q || '',
                p: Math.max(1, Number(toolbar.dataset.page || 1))
            };

            const buildQueueUrl = (base, s, includePage = true) => {
                const url = new URL(base, window.location.origin);
                url.searchParams.set('status', s.status || 'all');
                if (s.q) url.searchParams.set('q', s.q);
                else url.searchParams.delete('q');
                if (includePage && s.p > 1) url.searchParams.set('p', String(s.p));
                else url.searchParams.delete('p');
                return url;
            };

            const renderDlq = (count, jobs) => {
                const total = Math.max(0, Number(count || 0));
                const list = Array.isArray(jobs) ? jobs : [];
                const csrf = toolbar.dataset.csrf || '';
                const replayUrl = toolbar.dataset.replayUrl || 'webhook-replay';

                if (dlqCountBadge) dlqCountBadge.textContent = String(total);
                if (dlqReplayAllWrap) dlqReplayAllWrap.classList.toggle('hidden', total <= 0);
                if (!dlqBodyWrap) return;

                if (!list.length) {
                    dlqBodyWrap.innerHTML = '<p class="px-4 py-6 text-xs text-slate-500 text-center">No dead-letter webhook jobs. Webhooks that exhaust their retries will appear here for replay.</p>';
                    return;
                }

                const rowsHtml = list.map(job => {
                    const id = Number(job.id) || 0;
                    return `<tr class="hover:bg-slate-50/70 transition-colors">
                        <td class="px-4 py-2.5 text-xs font-mono text-slate-500 tabular-nums">#${id}</td>
                        <td class="px-4 py-2.5 text-xs font-medium text-slate-800">${esc(job.event || '')}</td>
                        <td class="px-4 py-2.5 text-xs font-mono text-slate-600 tabular-nums">${Number(job.attempts || 0)} / ${Number(job.max_attempts || 0)}</td>
                        <td class="px-4 py-2.5 text-xs text-rose-700 max-w-[280px] truncate" title="${esc(job.last_error || '')}">${esc(job.last_error || '')}</td>
                        <td class="px-4 py-2.5 text-xs font-mono text-slate-500 tabular-nums whitespace-nowrap">${esc(job.created_at_display || '')}</td>
                        <td class="px-4 py-2.5 text-right">
                            <form method="post" action="${esc(replayUrl)}" class="inline dlq-replay-form">
                                <input type="hidden" name="csrf_token" value="${esc(csrf)}">
                                <input type="hidden" name="id" value="${id}">
                                <button type="submit" class="px-2.5 py-1 text-meta font-semibold text-white bg-slate-900 hover:bg-slate-800 rounded-md transition-colors cursor-pointer">Replay</button>
                            </form>
                        </td>
                    </tr>`;
                }).join('');

                const moreHtml = total > list.length
                    ? `<p class="px-4 py-2 text-meta text-slate-500 border-t border-slate-100">Showing latest ${list.length} of ${total} dead-letter jobs.</p>`
                    : '';

                dlqBodyWrap.innerHTML = `<div class="overflow-x-auto">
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
                        <tbody class="divide-y divide-slate-100">${rowsHtml}</tbody>
                    </table>
                </div>${moreHtml}`;
            };

            const renderQueue = (data) => {
                const pg = data.pagination || {};
                const page = Math.max(1, Number(pg.current_page || 1));
                const perPage = Math.max(1, Number(pg.per_page || 20));
                const total = Math.max(0, Number(pg.total_messages || 0));
                const totalPages = Math.max(1, Number(pg.total_pages || 1));
                const msgs = Array.isArray(data.messages) ? data.messages : [];
                const stats = data.stats || {};
                const queueUrl = toolbar.dataset.queueUrl || 'queue';

                state.status = String(data.status || 'all');
                state.q = String(data.q || '');
                state.p = page;

                if (statusInput) statusInput.value = state.status;
                if (clearFilter) clearFilter.classList.toggle('hidden', state.status === 'all' && state.q === '');

                document.querySelectorAll('#queueFilterGroup .queue-filter-btn').forEach(btn => {
                    const key = btn.dataset.status || 'all';
                    const active = key === state.status;
                    btn.setAttribute('aria-pressed', active ? 'true' : 'false');
                    btn.className = 'queue-filter-btn px-2.5 py-1 rounded ' + (active ? 'bg-slate-900 text-white' : 'text-slate-600 hover:text-slate-900');
                    btn.href = buildQueueUrl(queueUrl, { status: key, q: state.q, p: 1 }, false).toString();
                });

                const qEl = document.getElementById('liveQueuedCount');
                const pEl = document.getElementById('liveProcessingCount');
                const fEl = document.getElementById('liveQueueFailedCount');
                if (qEl && stats.queued !== undefined) qEl.textContent = String(stats.queued);
                if (pEl && stats.processing !== undefined) pEl.textContent = String(stats.processing);
                if (fEl && stats.failed !== undefined) fEl.textContent = String(stats.failed);
                if (dlqFailedCountBadge && stats.failed !== undefined) dlqFailedCountBadge.textContent = String(stats.failed);

                if (tableBody) {
                    const noFilterRow = '<tr id="noQueueFilterRow" class="hidden whitespace-normal"><td colspan="6" class="px-5 py-8 text-center text-xs text-slate-500">No messages match your filter.</td></tr>';
                    if (!msgs.length) {
                        const filtered = state.status !== 'all' || state.q !== '';
                        const clearHref = esc(buildQueueUrl(queueUrl, { status: 'all', q: '', p: 1 }, false).toString());
                        tableBody.innerHTML = `<tr class="whitespace-normal"><td colspan="6" class="px-5 py-10 text-center text-xs text-slate-500">${
                            filtered
                                ? `<p class="font-semibold text-slate-700">No messages match this filter</p><p class="text-meta text-slate-500 mt-1">Try a different status or search, or <a class="underline font-medium queue-clear-inline" href="${clearHref}">clear the filter</a>.</p>`
                                : `<p class="font-semibold text-slate-700">Queue is empty</p><p class="text-meta text-slate-500 mt-1">Messages you send will show up here.</p>`
                        }</td></tr>` + noFilterRow;
                    } else {
                        tableBody.innerHTML = msgs.map(msg => {
                            const id = Number(msg.id) || 0;
                            const rawStatus = String(msg.status || '');
                            const label = rawStatus ? rawStatus.charAt(0).toUpperCase() + rawStatus.slice(1) : '';
                            const sc = statusColors[rawStatus] || 'bg-slate-100 text-slate-700 border-slate-200';
                            const dc = dotColors[rawStatus] || 'bg-slate-500';
                            const recipient = String(msg.normalized_recipient || msg.recipient || '');
                            const bodyText = String(msg.body || '');
                            const modalItem = esc(JSON.stringify({
                                id,
                                recipient,
                                status: rawStatus,
                                status_label: label,
                                attempts: Number(msg.attempts || 0),
                                max_attempts: Number(msg.max_attempts || 0),
                                message_type: String(msg.message_type || 'text'),
                                body: bodyText,
                                error_message: String(msg.error_message || ''),
                                created_at: String(msg.created_at_display || '')
                            }));
                            return `<tr id="queueRow-${id}" class="queue-row hover:bg-slate-50/70 transition-colors" data-status="${esc(rawStatus)}" data-search="${esc((recipient + ' ' + bodyText).toLowerCase())}">
                                <td class="px-4 py-2.5 text-xs font-mono text-slate-500 tabular-nums">#${id}</td>
                                <td class="px-4 py-2.5 text-xs font-mono font-medium text-slate-900 tabular-nums truncate">${esc(recipient)}</td>
                                <td class="queue-status-cell px-4 py-2.5">
                                    <span class="px-2 py-0.5 text-meta font-semibold rounded border inline-flex items-center gap-1.5 ${sc}">
                                        <span class="w-1.5 h-1.5 rounded-full ${dc}"></span>
                                        ${esc(label)}
                                    </span>
                                </td>
                                <td class="px-4 py-2.5 text-xs text-slate-600"><div class="truncate" title="${esc(bodyText)}">${esc(bodyText)}</div></td>
                                <td class="px-4 py-2.5 text-xs font-mono text-slate-500 tabular-nums whitespace-nowrap">${esc(msg.created_at_display || '')}</td>
                                <td class="px-4 py-2.5 text-right">
                                    <button type="button" class="queue-view-btn inline-flex items-center gap-1 px-2.5 py-1 text-meta font-medium text-slate-700 bg-white border border-slate-300 rounded-md hover:bg-slate-50 transition-colors cursor-pointer" data-item="${modalItem}" onclick="openQueueDetailModal(JSON.parse(this.dataset.item))">
                                        <i data-lucide="eye" class="w-3 h-3 text-slate-500"></i>
                                        <span>View</span>
                                    </button>
                                </td>
                            </tr>`;
                        }).join('') + noFilterRow;
                    }
                    if (window.refreshLucideIcons) window.refreshLucideIcons(tableBody);
                }

                if (paginationFooter) {
                    paginationFooter.classList.toggle('hidden', totalPages <= 1);
                    if (totalPages > 1) {
                        const start = ((page - 1) * perPage) + 1;
                        const end = Math.min(total, page * perPage);
                        const prevHref = esc(buildQueueUrl(queueUrl, { ...state, p: page - 1 }, true).toString());
                        const nextHref = esc(buildQueueUrl(queueUrl, { ...state, p: page + 1 }, true).toString());
                        const prevHtml = page > 1
                            ? `<a href="${prevHref}" data-page="${page - 1}" class="queue-page-link px-2.5 py-1 text-xs font-medium text-slate-700 bg-white border border-slate-300 rounded-md hover:bg-slate-50 transition-colors">Previous</a>`
                            : `<button disabled class="px-2.5 py-1 text-xs font-medium text-slate-500 bg-slate-100 border border-slate-200 rounded-md cursor-not-allowed">Previous</button>`;
                        const nextHtml = page < totalPages
                            ? `<a href="${nextHref}" data-page="${page + 1}" class="queue-page-link px-2.5 py-1 text-xs font-medium text-slate-700 bg-white border border-slate-300 rounded-md hover:bg-slate-50 transition-colors">Next</a>`
                            : `<button disabled class="px-2.5 py-1 text-xs font-medium text-slate-500 bg-slate-100 border border-slate-200 rounded-md cursor-not-allowed">Next</button>`;
                        paginationFooter.innerHTML = `<div class="text-xs text-slate-500">Showing <strong class="text-slate-900 font-mono tabular-nums">${start}</strong>–<strong class="text-slate-900 font-mono tabular-nums">${end}</strong> of <strong class="text-slate-900 font-mono tabular-nums">${total}</strong></div><div class="flex items-center gap-1.5">${prevHtml}<span class="px-2 text-xs font-medium text-slate-700 font-mono tabular-nums">${page} / ${totalPages}</span>${nextHtml}</div>`;
                    } else {
                        paginationFooter.innerHTML = '';
                    }
                }

                if (data.webhook_dead_letter_count !== undefined && Array.isArray(data.dead_letter_webhooks)) {
                    renderDlq(data.webhook_dead_letter_count, data.dead_letter_webhooks);
                }
            };

            const loadQueue = async (nextState, historyMode = 'push') => {
                const seq = ++navSeq;
                const merged = {
                    status: nextState.status !== undefined ? String(nextState.status) : state.status,
                    q: nextState.q !== undefined ? String(nextState.q).trim() : state.q,
                    p: Math.max(1, Number(nextState.p ?? 1))
                };
                const listUrl = buildQueueUrl(toolbar.dataset.listUrl, merged, true);
                if (tableBody) tableBody.classList.add('opacity-60', 'transition-opacity');
                try {
                    const res = await fetch(listUrl.toString(), {
                        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                        credentials: 'same-origin'
                    });
                    const data = await res.json().catch(() => ({}));
                    if (seq !== navSeq) return;
                    if (!res.ok || data.ok === false) throw new Error(data.error || 'Could not load queue.');
                    renderQueue(data);
                    if (historyMode !== 'none' && window.history && toolbar.dataset.queueUrl) {
                        const pageUrl = buildQueueUrl(toolbar.dataset.queueUrl, state, true);
                        if (historyMode === 'replace') window.history.replaceState({}, '', pageUrl);
                        else window.history.pushState({}, '', pageUrl);
                    }
                } catch (err) {
                    if (seq === navSeq) toast(err.message || 'Could not load queue.', 'error');
                } finally {
                    if (seq === navSeq && tableBody) tableBody.classList.remove('opacity-60');
                }
            };

            const onQueueClick = (e) => {
                const filterBtn = e.target.closest('.queue-filter-btn');
                if (filterBtn) {
                    e.preventDefault();
                    loadQueue({ status: filterBtn.dataset.status || 'all', p: 1 }, 'push');
                    return;
                }
                const pageLink = e.target.closest('.queue-page-link');
                if (pageLink) {
                    e.preventDefault();
                    loadQueue({ p: Number(pageLink.dataset.page || 1) }, 'push');
                    return;
                }
                if (e.target.closest('#queueClearFilter') || e.target.closest('.queue-clear-inline')) {
                    e.preventDefault();
                    if (searchInput) searchInput.value = '';
                    loadQueue({ status: 'all', q: '', p: 1 }, 'push');
                    return;
                }
                if (e.target.closest('#dlqFailedMessagesLink')) {
                    e.preventDefault();
                    loadQueue({ status: 'failed', p: 1 }, 'push');
                }
            };
            document.addEventListener('click', onQueueClick);

            if (searchForm && searchInput) {
                searchForm.addEventListener('submit', (e) => {
                    e.preventDefault();
                    loadQueue({ q: searchInput.value, p: 1 }, 'push');
                });
            }

            const onQueuePopstate = () => {
                const params = new URLSearchParams(window.location.search);
                const q = params.get('q') || '';
                if (searchInput) searchInput.value = q;
                loadQueue({
                    status: params.get('status') || 'all',
                    q,
                    p: Number(params.get('p') || 1)
                }, 'none');
            };
            window.addEventListener('popstate', onQueuePopstate);
            if (window.WGNavShell && typeof window.WGNavShell.registerCleanup === 'function') {
                window.WGNavShell.registerCleanup(() => {
                    document.removeEventListener('click', onQueueClick);
                    window.removeEventListener('popstate', onQueuePopstate);
                });
            }

            const submitReplayForm = async (form) => {
                const btn = form.querySelector('button[type="submit"]');
                if (btn) btn.disabled = true;
                try {
                    const body = new URLSearchParams(new FormData(form));
                    const res = await fetch(form.action, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/x-www-form-urlencoded',
                            'Accept': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest'
                        },
                        body: body.toString(),
                        credentials: 'same-origin'
                    });
                    const data = await res.json().catch(() => ({}));
                    if (!res.ok || data.ok === false) {
                        throw new Error(data.error || 'Could not replay webhook job.');
                    }
                    if (data.webhook_dead_letter_count !== undefined && Array.isArray(data.dead_letter_webhooks)) {
                        renderDlq(data.webhook_dead_letter_count, data.dead_letter_webhooks);
                    }
                    toast(data.message || 'Dead-letter webhook job requeued.', 'success');
                } catch (err) {
                    toast(err.message || 'Could not replay webhook job.', 'error');
                    if (btn) btn.disabled = false;
                }
            };

            if (dlqReplayAllForm) {
                dlqReplayAllForm.onsubmit = (e) => {
                    e.preventDefault();
                    if (!confirm('Replay up to 100 dead-letter webhook jobs?')) return;
                    submitReplayForm(dlqReplayAllForm);
                };
            }

            if (dlqSection) {
                dlqSection.addEventListener('submit', (e) => {
                    const form = e.target.closest('.dlq-replay-form');
                    if (!form) return;
                    e.preventDefault();
                    submitReplayForm(form);
                });
            }
        }

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initQueuePage);
        } else {
            initQueuePage();
        }
    </script>
