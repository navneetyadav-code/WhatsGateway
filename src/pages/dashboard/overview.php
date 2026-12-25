    <!-- Page Header & Actions -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
            <h1 class="text-xl sm:text-2xl font-bold text-slate-900 tracking-tight">Overview</h1>
            <p class="text-body-sm text-slate-500 mt-0.5 font-medium">Monitor message delivery, queue health, and your WhatsApp connection.</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <a href="<?= e(base_url('index.php?page=webhooks')) ?>" class="px-3 py-2 text-xs font-semibold text-slate-700 bg-white border border-slate-200/90 rounded-lg shadow-subtle hover:bg-slate-50 hover:text-slate-900 transition-colors btn-tactile">
                Manage Webhooks
            </a>
            <a href="<?= e(base_url('index.php?page=message')) ?>" class="px-3.5 py-2 text-xs font-semibold text-white bg-slate-900 rounded-lg shadow-sm hover:bg-slate-800 transition-colors flex items-center gap-1.5 btn-tactile">
                <svg class="w-3.5 h-3.5 text-slate-300" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"></path></svg>
                <span>Send Message</span>
            </a>
        </div>
    </div>

    <!-- The Signature Move: Real-Time Gateway Telemetry Rail -->
    <div class="bg-white rounded-xl border border-slate-200/80 shadow-card divide-y lg:divide-y-0 lg:divide-x divide-slate-100 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 overflow-hidden">
        
        <!-- Rail Station 1: Gateway WebSocket Link -->
        <div class="p-4 sm:p-5 flex flex-col justify-between">
            <div class="flex items-center justify-between mb-3">
                <span class="text-meta font-bold text-slate-500 flex items-center gap-1.5">
                    <svg class="w-3.5 h-3.5 text-slate-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"></path></svg>
                    WhatsApp connection
                </span>
                <span id="railDeviceBadgeWrap">
                <?php if ($deviceConnected): ?>
                    <span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-meta font-bold bg-emerald-50 text-emerald-700 border border-emerald-200/60">
                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-500 ring-2 ring-emerald-500/20"></span>
                        Connected
                    </span>
                <?php else: ?>
                    <span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-meta font-bold bg-rose-50 text-rose-700 border border-rose-200/60">
                        <span class="w-1.5 h-1.5 rounded-full bg-rose-500"></span>
                        Unpaired
                    </span>
                <?php endif; ?>
                </span>
            </div>
            
            <div id="railDeviceBody" class="space-y-1">
                <?php if ($deviceConnected): ?>
                    <div class="font-mono text-base font-bold text-slate-900 tracking-tight tabular-nums">
                        <?= e($session['phone'] ?: 'Active Session') ?>
                    </div>
                    <div class="flex items-center gap-2 text-meta text-slate-500 font-medium">
                        <span class="truncate max-w-[140px]"><?= e($session['push_name'] ?: 'WhatsApp Multi-Device') ?></span>
                        <span>&bull;</span>
                        <span class="text-emerald-700 font-medium"><?= $deviceSleeping ? 'Idle / Standby' : 'Ready' ?></span>
                    </div>
                <?php else: ?>
                    <div class="text-body-sm font-bold text-slate-800">No Device Linked</div>
                    <p class="text-meta text-slate-500">Scan QR to connect WhatsApp Web</p>
                <?php endif; ?>
            </div>
            
            <div class="mt-4 pt-3 border-t border-slate-100 flex items-center justify-between text-meta">
                <span class="text-slate-500 font-mono text-meta"><?= e(baileys_version_label()) ?></span>
                <a id="railDeviceLink" href="<?= e(base_url('index.php?page=device')) ?>" class="font-semibold text-emerald-700 hover:text-emerald-700 transition-colors flex items-center gap-0.5">
                    <?= $deviceConnected ? 'Inspect' : 'Pair Now' ?> &rarr;
                </a>
            </div>
        </div>

        <!-- Rail Station 2: Real Delivery Velocity (No fake sparkline!) -->
        <div class="p-4 sm:p-5 flex flex-col justify-between">
            <div class="flex items-center justify-between mb-3">
                <span class="text-meta font-bold text-slate-500 flex items-center gap-1.5">
                    <svg class="w-3.5 h-3.5 text-slate-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                    Outbound delivery
                </span>
                <span id="railDeliveryTotal" class="text-meta font-mono text-slate-500 tabular-nums font-medium"><?= number_format($deliveryTotal) ?> msgs</span>
            </div>
            
            <div class="space-y-1">
                <div class="flex items-baseline gap-2">
                    <span id="railSentRate" class="font-mono text-2xl font-bold text-slate-900 tabular-nums"><?= $sentRate ?>%</span>
                    <span class="text-meta text-slate-500 font-medium">delivered</span>
                </div>
                <!-- Real calibrated ratio track -->
                <div class="w-full bg-slate-100 rounded-full h-1.5 overflow-hidden flex mt-2">
                    <div id="railSentBar" class="bg-emerald-500 h-full rounded-full transition" style="width: <?= $deliveryTotal > 0 ? max(3, $sentRate) : 0 ?>%"></div>
                    <div id="railFailedBar" class="bg-rose-400 h-full rounded-full transition <?= $failureRate > 0 ? '' : 'hidden' ?>" style="width: <?= $failureRate ?>%"></div>
                </div>
            </div>
            
            <div class="mt-4 pt-3 border-t border-slate-100 flex items-center justify-between text-meta text-slate-500 font-medium">
                <span id="railSentCount" class="text-emerald-700 font-mono font-semibold tabular-nums"><?= number_format($sentCount) ?> sent</span>
                <span id="railFailedCount" class="text-rose-500 font-mono font-semibold tabular-nums"><?= number_format($failedCount) ?> failed</span>
            </div>
        </div>

        <!-- Rail Station 3: Queue Backlog & Pressure -->
        <div class="p-4 sm:p-5 flex flex-col justify-between">
            <div class="flex items-center justify-between mb-3">
                <span class="text-meta font-bold text-slate-500 flex items-center gap-1.5">
                    <svg class="w-3.5 h-3.5 text-slate-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h7"></path></svg>
                    Queue backlog
                </span>
                <span id="railQueueBadge" class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-meta font-semibold font-mono <?= $queueDepth === 0 ? 'bg-slate-100 text-slate-600' : 'bg-amber-50 text-amber-700' ?>">
                    <?= $queueDepth === 0 ? 'Queue clear' : 'Sending' ?>
                </span>
            </div>
            
            <div class="space-y-1">
                <div class="flex items-baseline gap-2">
                    <span id="railQueueDepth" class="font-mono text-2xl font-bold tabular-nums <?= $queueDepth > 0 ? 'text-amber-600' : 'text-slate-900' ?>"><?= number_format($queueDepth) ?></span>
                    <span class="text-meta text-slate-500 font-medium">pending</span>
                </div>
                <div class="flex items-center gap-3 text-meta text-slate-500 font-medium">
                    <span class="flex items-center gap-1"><span class="w-1.5 h-1.5 rounded-full bg-amber-400"></span> <span id="railProcessingCount"><?= $processingCount ?> in-flight</span></span>
                    <span class="flex items-center gap-1"><span class="w-1.5 h-1.5 rounded-full bg-slate-300"></span> <span id="railQueuedCount"><?= $queuedCount ?> queued</span></span>
                </div>
            </div>
            
            <div class="mt-4 pt-3 border-t border-slate-100 flex items-center justify-between text-meta">
                <span class="text-slate-500 font-mono text-meta">Worker running on this server</span>
                <a href="<?= e(base_url('index.php?page=queue')) ?>" class="font-semibold text-slate-700 hover:text-slate-900 transition-colors">
                    Queue Log &rarr;
                </a>
            </div>
        </div>

        <!-- Rail Station 4: API & Security Envelope -->
        <div class="p-4 sm:p-5 flex flex-col justify-between">
            <div class="flex items-center justify-between mb-3">
                <span class="text-meta font-bold text-slate-500 flex items-center gap-1.5">
                    <svg class="w-3.5 h-3.5 text-slate-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z"></path></svg>
                    API & Security
                </span>
                <span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-meta font-semibold bg-slate-100 text-slate-600 font-mono">
                    SHA-256
                </span>
            </div>
            
            <div class="space-y-1">
                <div class="flex items-baseline gap-2">
                    <span id="railApiKeyCount" class="font-mono text-2xl font-bold text-slate-900 tabular-nums"><?= $activeApiKeyCount ?></span>
                    <span class="text-meta text-slate-500 font-medium">active keys</span>
                </div>
                <div id="railWebhookStatus" class="text-meta text-slate-500 truncate font-mono">
                    <?= $webhookEnabled ? 'Webhook: ' . e(parse_url($webhook['target_url'] ?? '', PHP_URL_HOST)) : 'Webhook: Off' ?>
                </div>
            </div>
            
            <div class="mt-4 pt-3 border-t border-slate-100 flex items-center justify-between text-meta">
                <span id="railApiRequestCount" class="text-slate-500 font-mono text-meta"><?= number_format($apiRequestCount) ?> requests</span>
                <a id="railApiKeyAction" href="<?= e(base_url('index.php?page=api-keys')) ?>" class="font-semibold <?= $activeApiKeyCount === 0 ? 'text-emerald-700 hover:text-emerald-700' : 'text-slate-700 hover:text-slate-900' ?> transition-colors flex items-center gap-0.5">
                    <?= $activeApiKeyCount === 0 ? '+ Create Key' : 'Manage Keys' ?> &rarr;
                </a>
            </div>
        </div>

    </div>

    <!-- OpenWA-Adapted Message Traffic & Analytics Graphs -->
    <section class="dashboard-charts space-y-4">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div class="border-l-2 border-emerald-500 pl-3">
                <div class="text-meta font-mono font-semibold text-slate-500">
                    Messages
                </div>
                <h2 class="text-sm sm:text-base font-bold text-slate-900 tracking-tight leading-snug mt-0.5">
                    Message Traffic &amp; Analytics
                </h2>
                <p class="text-meta text-slate-500 font-medium">Sent, received, and failed</p>
            </div>

            <!-- Segmented Pill Period Selector (24h / 7d / 30d) -->
            <div class="inline-flex gap-1 p-1 bg-slate-100 rounded-lg border border-slate-200/80 shadow-sm self-start sm:self-auto shrink-0" role="group" aria-label="Message traffic period selector">
                <button type="button" data-period="24h" class="chart-period-btn px-3 py-1.5 text-meta font-semibold rounded-md transition-colors text-slate-600 hover:text-slate-900 border border-transparent cursor-pointer focus:outline-none focus:ring-1 focus:ring-slate-400 touch-manipulation">
                    24 Hours
                </button>
                <button type="button" data-period="7d" class="chart-period-btn px-3 py-1.5 text-meta font-bold rounded-md transition-colors bg-white text-slate-900 shadow-sm border border-slate-200/60 cursor-pointer focus:outline-none focus:ring-1 focus:ring-slate-400 touch-manipulation">
                    7 Days
                </button>
                <button type="button" data-period="30d" class="chart-period-btn px-3 py-1.5 text-meta font-semibold rounded-md transition-colors text-slate-600 hover:text-slate-900 border border-transparent cursor-pointer focus:outline-none focus:ring-1 focus:ring-slate-400 touch-manipulation">
                    30 Days
                </button>
            </div>
        </div>

        <div class="bg-white rounded-xl border border-slate-200/80 p-4 sm:p-5 shadow-card flex flex-col justify-between min-w-0">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 mb-4">
                <div>
                    <h3 class="text-body-sm font-bold text-slate-900 tracking-tight flex flex-wrap items-center gap-2">
                        <span>Messages Over Time</span>
                        <span id="timeSeriesPeriodLabel" class="text-meta font-mono px-1.5 py-0.5 rounded bg-slate-100 text-slate-600 font-semibold">Last 7 days</span>
                    </h3>
                    <p class="text-meta text-slate-500 mt-0.5">API calls, messages sent, and failed deliveries</p>
                </div>
                <div class="flex items-center gap-2 shrink-0">
                    <span id="analyticsStatus" class="text-meta text-slate-500 font-mono" aria-live="polite">Auto-updating</span>
                    <button id="analyticsRetry" type="button" class="hidden text-meta font-semibold text-rose-600 hover:text-rose-700 underline underline-offset-2 cursor-pointer">Retry</button>
                </div>
            </div>

            <div class="relative w-full h-64 sm:h-72 wg-chart-reserved">
                <div id="chartSkeleton" class="wg-skeleton absolute inset-0" aria-hidden="true"></div>
                <div id="analyticsSkeleton" class="wg-skeleton absolute inset-0 hidden" aria-hidden="true"></div>
                <canvas id="chartTimeSeries" role="img" aria-label="Messages Over Time Chart"></canvas>
                <div id="timeSeriesEmpty" class="hidden absolute inset-0 bg-white/90 backdrop-blur-sm flex flex-col items-center justify-center text-center p-4">
                    <div class="w-8 h-8 rounded-full bg-slate-100 text-slate-500 flex items-center justify-center mb-1.5">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                    </div>
                    <p class="text-xs font-semibold text-slate-700">No messages in this period</p>
                    <p class="text-meta text-slate-500">Incoming and outgoing messages will appear here live.</p>
                </div>
            </div>
        </div>
    </section>
    <!-- Developer quickstart (Interactive Language Switcher) -->
    <div class="grid grid-cols-1 gap-6">

        <div class="bg-white rounded-xl border border-slate-200/80 shadow-card flex flex-col overflow-hidden min-w-0">
            <div class="px-4 sm:px-5 py-3 border-b border-slate-100 flex flex-col sm:flex-row sm:items-center justify-between gap-2.5 bg-white">
                <div class="flex flex-wrap items-center gap-2 min-w-0">
                    <span class="w-2 h-2 rounded-full bg-emerald-500 shrink-0"></span>
                    <h2 class="text-body-sm font-bold text-slate-900 tracking-tight">Send your first message</h2>
                    <span class="text-meta font-mono font-bold px-1.5 py-0.5 rounded bg-slate-100 text-slate-700">POST /api/send.php</span>
                </div>
                
                <div class="flex flex-wrap items-center gap-2">
                    <!-- Interactive Language Tabs -->
                    <div class="inline-flex items-center gap-1 p-0.5 bg-slate-100 rounded-lg border border-slate-200/80 text-meta font-mono" role="tablist" aria-label="API code language selector">
                        <button type="button" class="dash-code-tab active px-2.5 py-1.5 rounded-md font-bold transition-colors bg-white text-slate-900 shadow-sm border border-slate-200/60 cursor-pointer touch-manipulation" data-lang="curl">cURL</button>
                        <button type="button" class="dash-code-tab px-2.5 py-1.5 rounded-md font-medium text-slate-600 hover:text-slate-900 transition-colors cursor-pointer touch-manipulation" data-lang="node">Node.js</button>
                        <button type="button" class="dash-code-tab px-2.5 py-1.5 rounded-md font-medium text-slate-600 hover:text-slate-900 transition-colors cursor-pointer touch-manipulation" data-lang="python">Python</button>
                        <button type="button" class="dash-code-tab px-2.5 py-1.5 rounded-md font-medium text-slate-600 hover:text-slate-900 transition-colors cursor-pointer touch-manipulation" data-lang="php">PHP</button>
                    </div>

                    <a href="<?= e(base_url('index.php?page=docs')) ?>" class="text-meta font-semibold text-slate-600 hover:text-slate-900 px-2.5 py-1.5 rounded bg-slate-50 hover:bg-slate-100 border border-slate-200/70 transition-colors shrink-0 touch-manipulation">
                        Docs &rarr;
                    </a>
                </div>
            </div>
            
            <div id="quickstartContent" class="p-4 flex-1 flex flex-col justify-between space-y-3">
                <div class="space-y-1.5">
                    <div class="flex items-center justify-between text-meta">
                        <span class="text-slate-500 font-mono text-meta">Example request:</span>
                        <button id="copyQuickstartBtn" type="button" class="text-meta font-semibold text-emerald-700 hover:text-emerald-700 flex items-center gap-1 cursor-pointer">
                            <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"></path></svg>
                            <span id="copyQuickstartLabel">Copy Code</span>
                        </button>
                    </div>
                    
                    <div class="bg-slate-900 rounded-lg p-3 text-meta font-mono text-slate-200 overflow-x-auto leading-relaxed border border-slate-800">
                        <pre id="quickstartCodeBox" class="text-slate-200"><code><span class="text-emerald-400">curl</span> -X POST "<?= e(public_url('api/send.php')) ?>" \
  -H <span class="text-amber-300">"Content-Type: application/json"</span> \
  -H <span class="text-amber-300">"X-API-Key: wa_live_YOUR_API_KEY_HERE"</span> \
  -d <span class="text-sky-300">'{
    "to": "<?= e($ownWhatsAppNumber !== '' ? $ownWhatsAppNumber : 'YOUR_NUMBER_WITH_COUNTRY_CODE') ?>",
    "message": "Hello Test Message.",
    "humanize": true
  }'</span></code></pre>
                    </div>
                </div>
            </div>
        </div>

    </div>

    <!-- High-Density Event Ledger (Stripe/Linear Style Queue Activity) -->
    <div class="bg-white rounded-xl border border-slate-200/80 shadow-card overflow-hidden">
        <div class="px-4 sm:px-5 py-3.5 border-b border-slate-100 flex flex-col sm:flex-row sm:items-center justify-between gap-2 bg-white">
            <div class="flex items-center gap-2.5">
                <h2 class="text-body-sm font-bold text-slate-900 tracking-tight">Recent messages</h2>
                <span class="text-meta font-mono text-slate-500">&bull;</span>
                <span class="text-meta text-slate-500 font-medium">Latest from the queue</span>
            </div>
            <div class="flex items-center gap-2">
                <a href="<?= e(base_url('index.php?page=queue')) ?>" class="text-meta font-semibold text-slate-600 hover:text-slate-900 px-2.5 py-1.5 rounded bg-slate-50 hover:bg-slate-100 border border-slate-200/70 transition-colors touch-manipulation">
                    View Full Queue (<?= number_format($totalQueueMessages) ?>) &rarr;
                </a>
            </div>
        </div>
        
        <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse whitespace-nowrap">
                <thead>
                    <tr class="border-b border-slate-100 text-meta font-bold text-slate-500 uppercase tracking-widest bg-slate-50/60 font-mono">
                        <th class="px-3.5 sm:px-5 py-3">Status</th>
                        <th class="px-3.5 sm:px-5 py-3">Method / Route</th>
                        <th class="px-3.5 sm:px-5 py-3">Recipient</th>
                        <th class="px-3.5 sm:px-5 py-3 hidden sm:table-cell">Payload Preview</th>
                        <th class="px-3.5 sm:px-5 py-3 text-right">Dispatch Time</th>
                    </tr>
                </thead>
                <tbody id="recentQueueTable" class="text-xs divide-y divide-slate-100/90 font-sans wg-queue-reserved">
                    <?php foreach (array_slice($messages, 0, 8) as $message): ?>
                        <tr class="hover:bg-slate-50/70 transition-colors group cursor-default">
                            <td class="px-3.5 sm:px-5 py-2.5">
                                <?php if ($message['status'] === 'sent'): ?>
                                    <span class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded text-meta font-semibold bg-emerald-50 text-emerald-800 border border-emerald-200/70 shadow-subtle font-mono">
                                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span> Sent
                                    </span>
                                <?php elseif ($message['status'] === 'failed'): ?>
                                    <span class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded text-meta font-semibold bg-rose-50 text-rose-800 border border-rose-200/70 shadow-subtle font-mono">
                                        <span class="w-1.5 h-1.5 rounded-full bg-rose-500"></span> Failed
                                    </span>
                                <?php elseif ($message['status'] === 'queued' || $message['status'] === 'processing'): ?>
                                    <span class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded text-meta font-semibold bg-amber-50 text-amber-800 border border-amber-200/70 shadow-subtle font-mono">
                                        <span class="w-1.5 h-1.5 rounded-full bg-amber-500"></span> <?= ucfirst($message['status']) ?>
                                    </span>
                                <?php else: ?>
                                    <span class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded text-meta font-semibold bg-slate-100 text-slate-700 border border-slate-200/70 shadow-subtle font-mono">
                                        <span class="w-1.5 h-1.5 rounded-full bg-slate-400"></span> <?= e(ucfirst($message['status'])) ?>
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td class="px-3.5 sm:px-5 py-2.5">
                                <div class="flex items-center gap-2">
                                    <span class="text-[9px] font-bold font-mono text-slate-500 bg-slate-100 px-1.5 py-0.5 rounded border border-slate-200/70">POST</span>
                                    <span class="font-mono text-slate-700 text-meta">/api/send.php</span>
                                </div>
                            </td>
                            <td class="px-3.5 sm:px-5 py-2.5 text-slate-800 font-mono text-xs tabular-nums font-medium">
                                <?= e($message['normalized_recipient'] ?: $message['recipient']) ?>
                            </td>
                            <td class="px-3.5 sm:px-5 py-2.5 text-slate-600 hidden sm:table-cell font-normal truncate max-w-xs text-xs">
                                <?php if (!empty($message['media_url'])): ?>
                                    <span class="inline-flex items-center gap-1 text-slate-700 font-mono text-meta bg-slate-100 px-1 rounded mr-1">
                                        <svg class="w-3 h-3 text-slate-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.172 7l-6.586 6.586a2 2 0 102.828 2.828l6.414-6.586a4 4 0 00-5.656-5.656l-6.415 6.585a6 6 0 108.486 8.486L20.5 13"></path></svg>
                                        media
                                    </span>
                                <?php endif; ?>
                                <?= e(mb_substr($message['body'] ?? '', 0, 48)) ?><?= mb_strlen($message['body'] ?? '') > 48 ? '...' : '' ?>
                            </td>
                            <td class="px-3.5 sm:px-5 py-2.5 text-right text-slate-500 font-mono text-meta tabular-nums group-hover:text-slate-600 transition-colors">
                                <?= e(format_user_time($message['created_at'], 'H:i:s T')) ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$messages): ?>
                        <tr>
                            <td colspan="5" class="px-5 py-10 text-center">
                                <div class="max-w-xs mx-auto text-center space-y-2">
                                    <div class="w-8 h-8 rounded-full bg-slate-100 text-slate-500 mx-auto flex items-center justify-center">
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 13V6a2 2 0 00-2-2H6a2 2 0 00-2 2v7m16 0v5a2 2 0 01-2 2H6a2 2 0 01-2-2v-5m16 0h-2.586a1 1 0 00-.707.293l-2.414 2.414a1 1 0 01-.707.293h-3.172a1 1 0 01-.707-.293l-2.414-2.414A1 1 0 006.586 13H4"></path></svg>
                                    </div>
                                    <p class="text-body-sm font-semibold text-slate-700">No messages yet</p>
                                    <p class="text-meta text-slate-500">Queue your first WhatsApp message via REST API or the dashboard.</p>
                                    <a href="<?= e(base_url('index.php?page=message')) ?>" class="inline-block mt-2 text-meta font-semibold text-emerald-700 hover:text-emerald-700">
                                        Compose Message &rarr;
                                    </a>
                                </div>
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <div class="px-5 py-2.5 border-t border-slate-100 bg-slate-50/40 text-center">
            <a href="<?= e(base_url('index.php?page=queue')) ?>" class="text-xs font-semibold text-slate-600 hover:text-slate-900 transition-colors">
                Open full message queue &rarr;
            </a>
        </div>
    </div>

    <!-- Footer Spacer -->
    <div class="h-6"></div>

    <!-- Chart.js Controller for OpenWA Graphs -->
    <script>
    (function () {
        const initialStats = <?= json_encode($chartStats, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
        const statsApiUrl = '<?= e(base_url('api/stats/messages.php')) ?>';

        let chartTimeSeries = null;
        let chartByType = null;
        let chartTopChats = null;
        let currentPeriod = '7d';

        const TYPE_COLORS = {
            text: '#22c55e',      // WhatsApp Green
            image: '#3b82f6',     // Blue
            document: '#f59e0b',  // Amber
            audio: '#06b6d4',     // Cyan
            video: '#14b8a6',     // Teal
            other: '#a855f7'      // Purple
        };

        function shortenLabel(str, maxLen = 16) {
            if (!str) return '';
            return str.length > maxLen ? str.slice(0, maxLen - 1) + '…' : str;
        }

        function createAreaGradient(ctx, colorRgb) {
            const gradient = ctx.createLinearGradient(0, 0, 0, 260);
            gradient.addColorStop(0, `rgba(${colorRgb}, 0.28)`);
            gradient.addColorStop(1, `rgba(${colorRgb}, 0.0)`);
            return gradient;
        }

        function initTimeSeriesChart(data) {
            const canvas = document.getElementById('chartTimeSeries');
            if (!canvas) return;
            const ctx = canvas.getContext('2d');
            const gBot = createAreaGradient(ctx, '16, 185, 129');
            const gApi = createAreaGradient(ctx, '139, 92, 246');

            const labels = (data.timeSeries || []).map(p => p.label);
            const apiValues = (data.timeSeries || []).map(p => p.api_calls ?? 0);
            const sentValues = (data.timeSeries || []).map(p => p.sent ?? p.bot_sent ?? 0);
            const failedValues = (data.timeSeries || []).map(p => p.failed ?? 0);

            chartTimeSeries = new Chart(ctx, {
                type: 'line',
                data: {
                    labels: labels,
                    datasets: [
                        {
                            label: 'API Calls',
                            data: apiValues,
                            borderColor: '#8b5cf6',
                            backgroundColor: gApi,
                            fill: true,
                            tension: 0.35,
                            borderWidth: 2,
                            pointRadius: 2.5,
                            pointHoverRadius: 5,
                            pointBackgroundColor: '#8b5cf6'
                        },
                        {
                            label: 'Messages Sent',
                            data: sentValues,
                            borderColor: '#10b981',
                            backgroundColor: gBot,
                            fill: true,
                            tension: 0.35,
                            borderWidth: 2,
                            pointRadius: 2.5,
                            pointHoverRadius: 5,
                            pointBackgroundColor: '#10b981'
                        },
                        {
                            label: 'Failed',
                            data: failedValues,
                            borderColor: '#f43f5e',
                            backgroundColor: 'transparent',
                            fill: false,
                            tension: 0.35,
                            borderWidth: 2,
                            borderDash: [6, 4],
                            pointRadius: 2.5,
                            pointHoverRadius: 5,
                            pointBackgroundColor: '#f43f5e'
                        }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    interaction: {
                        mode: 'index',
                        intersect: false
                    },
                    plugins: {
                        legend: { display: false },
                        tooltip: {
                            backgroundColor: '#0f172a',
                            titleColor: '#f8fafc',
                            bodyColor: '#cbd5e1',
                            borderColor: '#334155',
                            borderWidth: 1,
                            padding: 10,
                            boxPadding: 4,
                            cornerRadius: 8,
                            usePointStyle: true
                        }
                    },
                    scales: {
                        x: {
                            grid: { color: '#f1f5f9', drawBorder: false },
                            ticks: {
                                font: { family: "'JetBrains Mono', monospace", size: 10 },
                                color: '#64748b',
                                maxRotation: 0,
                                autoSkip: true,
                                maxTicksLimit: 12
                            }
                        },
                        y: {
                            beginAtZero: true,
                            grid: { color: '#f1f5f9', drawBorder: false },
                            ticks: {
                                precision: 0,
                                font: { family: "'JetBrains Mono', monospace", size: 10 },
                                color: '#64748b'
                            }
                        }
                    }
                }
            });
        }

        function initByTypeChart(data) {
            const canvas = document.getElementById('chartByType');
            if (!canvas) return;
            const ctx = canvas.getContext('2d');

            const byTypeObj = data.byType || {};
            const keys = Object.keys(byTypeObj).filter(k => byTypeObj[k] > 0);
            const labels = keys.map(k => k.charAt(0).toUpperCase() + k.slice(1));
            const values = keys.map(k => byTypeObj[k]);
            const colors = keys.map(k => TYPE_COLORS[k] || TYPE_COLORS.other);

            chartByType = new Chart(ctx, {
                type: 'doughnut',
                data: {
                    labels: labels,
                    datasets: [{
                        data: values,
                        backgroundColor: colors,
                        borderWidth: 2,
                        borderColor: '#ffffff',
                        hoverOffset: 4
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    cutout: '72%',
                    plugins: {
                        legend: { display: false },
                        tooltip: {
                            backgroundColor: '#0f172a',
                            titleColor: '#f8fafc',
                            bodyColor: '#cbd5e1',
                            borderColor: '#334155',
                            borderWidth: 1,
                            padding: 10,
                            cornerRadius: 8
                        }
                    }
                }
            });

            renderTypeBadges(byTypeObj);
        }

        function renderTypeBadges(byTypeObj) {
            const container = document.getElementById('typeBadgesContainer');
            if (!container) return;
            container.innerHTML = '';

            const entries = Object.entries(byTypeObj || {});
            if (entries.length === 0) {
                container.innerHTML = '<span class="text-slate-500">Nothing sent yet</span>';
                return;
            }

            entries.forEach(([type, count]) => {
                const color = TYPE_COLORS[type] || TYPE_COLORS.other;
                const pill = document.createElement('div');
                pill.className = 'inline-flex items-center gap-1.5 px-2 py-0.5 rounded bg-slate-50 border border-slate-200/70 text-slate-700 shadow-sm';
                pill.innerHTML = `
                    <span class="w-2 h-2 rounded-full" style="background-color: ${color}"></span>
                    <span class="capitalize">${type}:</span>
                    <b class="text-slate-900 tabular-nums">${count}</b>
                `;
                container.appendChild(pill);
            });
        }

        function initTopChatsChart(data) {
            const canvas = document.getElementById('chartTopChats');
            if (!canvas) return;
            const ctx = canvas.getContext('2d');

            const topChats = (data.topChats || []).slice(0, 6);
            const labels = topChats.map(c => shortenLabel(c.name || c.chatId, 14));
            const fullLabels = topChats.map(c => c.name || c.chatId);
            const values = topChats.map(c => c.count);

            chartTopChats = new Chart(ctx, {
                type: 'bar',
                data: {
                    labels: labels,
                    datasets: [{
                        label: 'Messages',
                        data: values,
                        backgroundColor: '#22c55e',
                        borderRadius: 4,
                        barThickness: 16
                    }]
                },
                options: {
                    indexAxis: 'y',
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: { display: false },
                        tooltip: {
                            backgroundColor: '#0f172a',
                            titleColor: '#f8fafc',
                            bodyColor: '#cbd5e1',
                            borderColor: '#334155',
                            borderWidth: 1,
                            padding: 10,
                            cornerRadius: 8,
                            callbacks: {
                                title: function(context) {
                                    const index = context[0].dataIndex;
                                    return fullLabels[index] || labels[index];
                                }
                            }
                        }
                    },
                    scales: {
                        x: {
                            beginAtZero: true,
                            grid: { color: '#f1f5f9', drawBorder: false },
                            ticks: {
                                precision: 0,
                                font: { family: "'JetBrains Mono', monospace", size: 10 },
                                color: '#64748b'
                            }
                        },
                        y: {
                            grid: { display: false, drawBorder: false },
                            ticks: {
                                font: { family: "'Plus Jakarta Sans', sans-serif", size: 11, weight: '600' },
                                color: '#334155'
                            }
                        }
                    }
                }
            });
        }

        function updateCharts(data) {
            // Update Totals & Labels
            const apiTotalEl = document.getElementById('chartApiCallsTotal');
            const botTotalEl = document.getElementById('chartBotTotal');
            const queuedTotalEl = document.getElementById('chartQueuedTotal');
            const failedTotalEl = document.getElementById('chartFailedTotal');
            const recvTotalEl = document.getElementById('chartRecvTotal');
            const typeTotalEl = document.getElementById('chartTypeTotal');
            const topChatsBadge = document.getElementById('topChatsCountBadge');
            const periodLabel = document.getElementById('timeSeriesPeriodLabel');

            if (apiTotalEl) apiTotalEl.textContent = data.totals ? (data.totals.api_calls ?? 0) : 0;
            if (botTotalEl) botTotalEl.textContent = data.totals ? (data.totals.bot_sent ?? data.totals.sent ?? 0) : 0;
            if (queuedTotalEl) queuedTotalEl.textContent = data.totals ? (data.totals.queued ?? 0) : 0;
            if (failedTotalEl) failedTotalEl.textContent = data.totals ? (data.totals.failed ?? 0) : 0;
            if (recvTotalEl) recvTotalEl.textContent = data.totals ? (data.totals.received ?? 0) : 0;
            if (typeTotalEl) typeTotalEl.textContent = (data.totals ? data.totals.total : 0) + ' msgs';
            if (topChatsBadge) topChatsBadge.textContent = (data.topChats ? data.topChats.length : 0) + ' chats';

            if (periodLabel) {
                if (currentPeriod === '24h') periodLabel.textContent = '24h Hourly Velocity';
                else if (currentPeriod === '7d') periodLabel.textContent = 'Last 7 days';
                else periodLabel.textContent = '30 Days Volume (Daily)';
            }

            // 1. Time Series
            if (chartTimeSeries) {
                const labels = (data.timeSeries || []).map(p => p.label);
                const apiValues = (data.timeSeries || []).map(p => p.api_calls ?? 0);
                const sentValues = (data.timeSeries || []).map(p => p.sent ?? p.bot_sent ?? 0);
                const failedValues = (data.timeSeries || []).map(p => p.failed ?? 0);

                chartTimeSeries.data.labels = labels;
                chartTimeSeries.data.datasets[0].data = apiValues;
                chartTimeSeries.data.datasets[1].data = sentValues;
                chartTimeSeries.data.datasets[2].data = failedValues;
                chartTimeSeries.update();

                const emptyState = document.getElementById('timeSeriesEmpty');
                const hasTraffic = apiValues.some(v => v > 0) || sentValues.some(v => v > 0) || failedValues.some(v => v > 0);
                if (emptyState) {
                    emptyState.classList.toggle('hidden', hasTraffic);
                }
            }

            // 2. By Type
            if (chartByType) {
                const byTypeObj = data.byType || {};
                const keys = Object.keys(byTypeObj).filter(k => byTypeObj[k] > 0);
                chartByType.data.labels = keys.map(k => k.charAt(0).toUpperCase() + k.slice(1));
                chartByType.data.datasets[0].data = keys.map(k => byTypeObj[k]);
                chartByType.data.datasets[0].backgroundColor = keys.map(k => TYPE_COLORS[k] || TYPE_COLORS.other);
                chartByType.update();

                renderTypeBadges(byTypeObj);

                const byTypeEmpty = document.getElementById('byTypeEmpty');
                if (byTypeEmpty) {
                    byTypeEmpty.classList.toggle('hidden', keys.length > 0);
                }
            }

            // 3. Top Chats
            if (chartTopChats) {
                const topChats = (data.topChats || []).slice(0, 6);
                chartTopChats.data.labels = topChats.map(c => shortenLabel(c.name || c.chatId, 14));
                chartTopChats.data.datasets[0].data = topChats.map(c => c.count);
                chartTopChats.update();

                const topChatsEmpty = document.getElementById('topChatsEmpty');
                if (topChatsEmpty) {
                    topChatsEmpty.classList.toggle('hidden', topChats.length > 0);
                }
            }
        }

        // Initialize on DOM ready (or immediately on fragment navigation)
        let livePollTimer = null;
        let isOverviewActive = true;

        function initOverviewPage() {
            // Charts are optional: if Chart.js failed to load, the
            // quickstart tabs and copy button below must still work.
            document.getElementById('chartSkeleton')?.remove();
            if (typeof Chart !== 'undefined') {
                initTimeSeriesChart(initialStats);
                initByTypeChart(initialStats);
                initTopChatsChart(initialStats);
            } else {
                setAnalyticsStatus('Charts could not load', true);
            }
            let periodRequestSeq = 0;

            // Bind Period Buttons
            const buttons = document.querySelectorAll('.chart-period-btn');
            buttons.forEach(btn => {
                btn.addEventListener('click', async function () {
                    const period = this.getAttribute('data-period');
                    if (period === currentPeriod) return;
                    currentPeriod = period;

                    // Update active button classes
                    buttons.forEach(b => {
                        b.classList.remove('bg-white', 'text-slate-900', 'shadow-sm', 'border-slate-200/60', 'font-bold');
                        b.classList.add('text-slate-600', 'hover:text-slate-900', 'border-transparent', 'font-semibold');
                    });
                    this.classList.remove('text-slate-600', 'hover:text-slate-900', 'border-transparent', 'font-semibold');
                    this.classList.add('bg-white', 'text-slate-900', 'shadow-sm', 'border-slate-200/60', 'font-bold');

                    const seq = ++periodRequestSeq;
                    const analyticsSkeleton = document.getElementById('analyticsSkeleton');
                    const analyticsRegion = analyticsSkeleton?.closest('section');
                    analyticsSkeleton?.classList.remove('hidden');
                    analyticsRegion?.setAttribute('aria-busy', 'true');
                    try {
                        const response = await fetch(`${statsApiUrl}?period=${period}`, {
                            credentials: 'same-origin',
                            headers: {
                                'Accept': 'application/json',
                                'X-Requested-With': 'XMLHttpRequest'
                            }
                        });
                        const json = await response.json();
                        if (seq !== periodRequestSeq) return; // a newer period was picked
                        if (!response.ok || !json.ok) {
                            throw new Error(json.error || `Analytics request failed (${response.status})`);
                        }
                        updateCharts(json);
                        setAnalyticsStatus('Live data', false);
                    } catch (e) {
                        console.error('Failed to fetch period stats', e);
                        setAnalyticsStatus('Could not refresh data', true);
                    } finally {
                        if (seq === periodRequestSeq) {
                            analyticsSkeleton?.classList.add('hidden');
                            analyticsRegion?.removeAttribute('aria-busy');
                        }
                    }
                });
            });

            const retryButton = document.getElementById('analyticsRetry');
            if (retryButton) {
                retryButton.addEventListener('click', () => {
                    const activePeriod = document.querySelector('.chart-period-btn.bg-white');
                    if (activePeriod) {
                        currentPeriod = '';
                        activePeriod.click();
                    }
                });
            }

            // Quickstart Interactive Language Switcher
            const codeBox = document.getElementById('quickstartCodeBox');
            const copyBtn = document.getElementById('copyQuickstartBtn');
            const copyLabel = document.getElementById('copyQuickstartLabel');
            const sendEndpoint = '<?= e(public_url('api/send.php')) ?>';

            const snippets = {
                curl: {
                    raw: `curl -X POST "${sendEndpoint}" \\\n  -H "Content-Type: application/json" \\\n  -H "X-API-Key: wa_live_YOUR_API_KEY_HERE" \\\n  -d '{\n    "to": "<?= e($ownWhatsAppNumber !== '' ? $ownWhatsAppNumber : 'YOUR_NUMBER_WITH_COUNTRY_CODE') ?>",\n    "message": "Hello Test Message.",\n    "humanize": true\n  }'`,
                    html: `<code><span class="text-emerald-400">curl</span> -X POST "${sendEndpoint}" \\\n  -H <span class="text-amber-300">"Content-Type: application/json"</span> \\\n  -H <span class="text-amber-300">"X-API-Key: wa_live_YOUR_API_KEY_HERE"</span> \\\n  -d <span class="text-sky-300">'{\n    "to": "<?= e($ownWhatsAppNumber !== '' ? $ownWhatsAppNumber : 'YOUR_NUMBER_WITH_COUNTRY_CODE') ?>",\n    "message": "Hello Test Message.",\n    "humanize": true\n  }'</span></code>`
                },
                node: {
                    raw: `const res = await fetch('${sendEndpoint}', {\n  method: 'POST',\n  headers: { 'X-API-Key': 'wa_live_YOUR_API_KEY', 'Content-Type': 'application/json' },\n  body: JSON.stringify({ to: '<?= e($ownWhatsAppNumber !== '' ? '+' . $ownWhatsAppNumber : 'YOUR_NUMBER_WITH_COUNTRY_CODE') ?>', message: 'Hello from WhatsGateway!' })\n});\nconst data = await res.json();\nconsole.log(data.message_id);`,
                    html: `<code><span class="text-slate-600">const</span> res = <span class="text-slate-600">await</span> fetch(<span class="text-emerald-300">'${sendEndpoint}'</span>, {\n  method: <span class="text-emerald-300">'POST'</span>,\n  headers: { <span class="text-emerald-300">'X-API-Key'</span>: <span class="text-amber-300">'wa_live_YOUR_API_KEY'</span>, <span class="text-emerald-300">'Content-Type'</span>: <span class="text-emerald-300">'application/json'</span> },\n  body: JSON.stringify({ to: <span class="text-emerald-300">'<?= e($ownWhatsAppNumber !== '' ? '+' . $ownWhatsAppNumber : 'YOUR_NUMBER_WITH_COUNTRY_CODE') ?>'</span>, message: <span class="text-emerald-300">'Hello from WhatsGateway!'</span> })\n});\n<span class="text-slate-600">const</span> data = <span class="text-slate-600">await</span> res.json();\nconsole.log(data.message_id);</code>`
                },
                python: {
                    raw: `import requests\n\nres = requests.post('${sendEndpoint}', json={'to': '<?= e($ownWhatsAppNumber !== '' ? '+' . $ownWhatsAppNumber : 'YOUR_NUMBER_WITH_COUNTRY_CODE') ?>', 'message': 'Hello from WhatsGateway!'}, headers={'X-API-Key': 'wa_live_YOUR_API_KEY'})\nprint(res.json())`,
                    html: `<code><span class="text-slate-600">import</span> requests\n\nres = requests.post(<span class="text-emerald-300">'${sendEndpoint}'</span>, json={<span class="text-sky-300">'to'</span>: <span class="text-emerald-300">'<?= e($ownWhatsAppNumber !== '' ? '+' . $ownWhatsAppNumber : 'YOUR_NUMBER_WITH_COUNTRY_CODE') ?>'</span>, <span class="text-sky-300">'message'</span>: <span class="text-emerald-300">'Hello from WhatsGateway!'</span>}, headers={<span class="text-sky-300">'X-API-Key'</span>: <span class="text-amber-300">'wa_live_YOUR_API_KEY'</span>})\nprint(res.json())</code>`
                },
                php: {
                    raw: `$payload = json_encode(['to' => '<?= e($ownWhatsAppNumber !== '' ? '+' . $ownWhatsAppNumber : 'YOUR_NUMBER_WITH_COUNTRY_CODE') ?>', 'message' => 'Hello from WhatsGateway!']);\n$ch = curl_init('${sendEndpoint}');\ncurl_setopt_array($ch, [\n    CURLOPT_POST => true,\n    CURLOPT_HTTPHEADER => ['X-API-Key: wa_live_YOUR_API_KEY', 'Content-Type: application/json'],\n    CURLOPT_POSTFIELDS => $payload,\n    CURLOPT_RETURNTRANSFER => true\n]);\n$res = json_decode(curl_exec($ch), true);`,
                    html: `<code>$payload = json_encode([<span class="text-sky-300">'to'</span> => <span class="text-emerald-300">'<?= e($ownWhatsAppNumber !== '' ? '+' . $ownWhatsAppNumber : 'YOUR_NUMBER_WITH_COUNTRY_CODE') ?>'</span>, <span class="text-sky-300">'message'</span> => <span class="text-emerald-300">'Hello from WhatsGateway!'</span>]);\n$ch = curl_init(<span class="text-emerald-300">'${sendEndpoint}'</span>);\ncurl_setopt_array($ch, [\n    CURLOPT_POST => <span class="text-slate-600">true</span>,\n    CURLOPT_HTTPHEADER => [<span class="text-emerald-300">'X-API-Key: wa_live_YOUR_API_KEY'</span>, <span class="text-emerald-300">'Content-Type: application/json'</span>],\n    CURLOPT_POSTFIELDS => $payload,\n    CURLOPT_RETURNTRANSFER => <span class="text-slate-600">true</span>\n]);\n$res = json_decode(curl_exec($ch), <span class="text-slate-600">true</span>);</code>`
                }
            };

            let currentLang = 'curl';

            const langTabs = document.querySelectorAll('.dash-code-tab');
            langTabs.forEach(tab => {
                tab.addEventListener('click', function () {
                    const lang = this.getAttribute('data-lang');
                    if (lang === currentLang || !snippets[lang]) return;
                    currentLang = lang;

                    langTabs.forEach(t => {
                        t.classList.remove('active', 'bg-white', 'text-slate-900', 'shadow-sm', 'border', 'border-slate-200/60', 'font-bold');
                        t.classList.add('text-slate-600', 'hover:text-slate-900', 'font-medium');
                    });
                    this.classList.add('active', 'bg-white', 'text-slate-900', 'shadow-sm', 'border', 'border-slate-200/60', 'font-bold');
                    this.classList.remove('text-slate-600', 'hover:text-slate-900', 'font-medium');

                    if (codeBox) {
                        codeBox.innerHTML = snippets[lang].html;
                    }
                });
            });

            if (copyBtn) {
                copyBtn.addEventListener('click', () => {
                    const snippet = snippets[currentLang] || snippets.curl;
                    WGCore.copyText(snippet.raw, null, `${currentLang.toUpperCase()} snippet copied to clipboard!`).then((ok) => {
                        if (!ok) return;
                        if (copyLabel) copyLabel.textContent = 'Copied';
                        setTimeout(() => {
                            if (copyLabel) copyLabel.textContent = 'Copy Code';
                        }, 2000);
                    });
                });
            }
        }

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initOverviewPage);
        } else {
            initOverviewPage();
        }

        function setAnalyticsStatus(message, isError) {
            const status = document.getElementById('analyticsStatus');
            const retry = document.getElementById('analyticsRetry');
            if (status) {
                status.textContent = message;
                status.className = isError
                    ? 'basis-full sm:basis-auto text-meta text-rose-600 font-medium'
                    : 'basis-full sm:basis-auto text-meta text-emerald-700 font-medium';
            }
            if (retry) retry.classList.toggle('hidden', !isError);
        }

        function updateTelemetryRail(t) {
            if (!t) return;
            const esc = (window.WGCore && window.WGCore.escapeHtml) || ((s) => String(s ?? ''));
            const fmt = (n) => Number(n || 0).toLocaleString();

            const badgeWrap = document.getElementById('railDeviceBadgeWrap');
            const deviceBody = document.getElementById('railDeviceBody');
            const deviceLink = document.getElementById('railDeviceLink');
            if (badgeWrap) {
                badgeWrap.innerHTML = t.deviceConnected
                    ? '<span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-meta font-bold bg-emerald-50 text-emerald-700 border border-emerald-200/60"><span class="w-1.5 h-1.5 rounded-full bg-emerald-500 ring-2 ring-emerald-500/20"></span> Connected</span>'
                    : '<span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-meta font-bold bg-rose-50 text-rose-700 border border-rose-200/60"><span class="w-1.5 h-1.5 rounded-full bg-rose-500"></span> Unpaired</span>';
            }
            if (deviceBody) {
                deviceBody.innerHTML = t.deviceConnected
                    ? `<div class="font-mono text-base font-bold text-slate-900 tracking-tight tabular-nums">${esc(t.phone || 'Active Session')}</div><div class="flex items-center gap-2 text-meta text-slate-500 font-medium"><span class="truncate max-w-[140px]">${esc(t.pushName || 'WhatsApp Multi-Device')}</span><span>&bull;</span><span class="text-emerald-700 font-medium">${t.deviceSleeping ? 'Idle / Standby' : 'Ready'}</span></div>`
                    : '<div class="text-body-sm font-bold text-slate-800">No Device Linked</div><p class="text-meta text-slate-500">Scan QR to connect WhatsApp Web</p>';
            }
            if (deviceLink) {
                deviceLink.innerHTML = `${t.deviceConnected ? 'Inspect' : 'Pair Now'} &rarr;`;
            }

            const elTotal = document.getElementById('railDeliveryTotal');
            const elRate = document.getElementById('railSentRate');
            const elSentBar = document.getElementById('railSentBar');
            const elFailedBar = document.getElementById('railFailedBar');
            const elSentCount = document.getElementById('railSentCount');
            const elFailedCount = document.getElementById('railFailedCount');
            if (elTotal) elTotal.textContent = `${fmt(t.deliveryTotal)} msgs`;
            if (elRate) elRate.textContent = `${t.sentRate}%`;
            if (elSentBar) elSentBar.style.width = `${t.deliveryTotal > 0 ? Math.max(3, t.sentRate) : 0}%`;
            if (elFailedBar) {
                elFailedBar.style.width = `${t.failureRate}%`;
                elFailedBar.classList.toggle('hidden', t.failureRate <= 0);
            }
            if (elSentCount) elSentCount.textContent = `${fmt(t.sentCount)} sent`;
            if (elFailedCount) elFailedCount.textContent = `${fmt(t.failedCount)} failed`;

            const elQueueBadge = document.getElementById('railQueueBadge');
            const elQueueDepth = document.getElementById('railQueueDepth');
            const elProc = document.getElementById('railProcessingCount');
            const elQueued = document.getElementById('railQueuedCount');
            if (elQueueBadge) {
                elQueueBadge.textContent = t.queueDepth === 0 ? 'Queue clear' : 'Sending';
                elQueueBadge.className = `inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-meta font-semibold font-mono ${t.queueDepth === 0 ? 'bg-slate-100 text-slate-600' : 'bg-amber-50 text-amber-700'}`;
            }
            if (elQueueDepth) {
                elQueueDepth.textContent = fmt(t.queueDepth);
                elQueueDepth.className = `font-mono text-2xl font-bold tabular-nums ${t.queueDepth > 0 ? 'text-amber-600' : 'text-slate-900'}`;
            }
            if (elProc) elProc.textContent = `${t.processingCount} in-flight`;
            if (elQueued) elQueued.textContent = `${t.queuedCount} queued`;

            const elKeyCount = document.getElementById('railApiKeyCount');
            const elWebhook = document.getElementById('railWebhookStatus');
            const elReqCount = document.getElementById('railApiRequestCount');
            const elKeyAction = document.getElementById('railApiKeyAction');
            if (elKeyCount) elKeyCount.textContent = String(t.activeApiKeyCount);
            if (elWebhook) elWebhook.textContent = t.webhookEnabled ? `Webhook: ${t.webhookHost}` : 'Webhook: Off';
            if (elReqCount) elReqCount.textContent = `${fmt(t.apiRequestCount)} requests`;
            if (elKeyAction) {
                elKeyAction.innerHTML = `${t.activeApiKeyCount === 0 ? '+ Create Key' : 'Manage Keys'} &rarr;`;
                elKeyAction.className = `font-semibold ${t.activeApiKeyCount === 0 ? 'text-emerald-700 hover:text-emerald-700' : 'text-slate-700 hover:text-slate-900'} transition-colors flex items-center gap-0.5`;
            }
        }

        let livePollSeq = 0;
        let livePollInFlight = false;
        let livePollFailures = 0;
        async function refreshLiveDashboard() {
            if (!isOverviewActive) return;
            if (document.visibilityState !== 'visible' || livePollInFlight) {
                if (isOverviewActive) {
                    livePollTimer = setTimeout(refreshLiveDashboard, 4000);
                }
                return;
            }
            livePollInFlight = true;
            const seq = ++livePollSeq;
            try {
                const response = await fetch(`${statsApiUrl}?period=${encodeURIComponent(currentPeriod || '7d')}`, {
                    credentials: 'same-origin',
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
                });
                if (!isOverviewActive || seq !== livePollSeq) return;
                if (!response.ok) throw new Error('stats poll failed');
                const json = await response.json();
                if (!isOverviewActive || seq !== livePollSeq) return;
                if (!json || !json.ok) throw new Error('stats poll failed');
                livePollFailures = 0;
                if (json.telemetry) updateTelemetryRail(json.telemetry);
                updateCharts(json);
                setAnalyticsStatus('Live data', false);
            } catch (_) {
                livePollFailures += 1;
                if (livePollFailures >= 2) setAnalyticsStatus('Reconnecting… showing last data', true);
            } finally {
                livePollInFlight = false;
                if (isOverviewActive) {
                    const delay = Math.min(32000, 4000 * (2 ** Math.min(livePollFailures, 3)));
                    livePollTimer = setTimeout(refreshLiveDashboard, delay);
                }
            }
        }

        livePollTimer = setTimeout(refreshLiveDashboard, 4000);
        if (window.WGNavShell && typeof window.WGNavShell.registerCleanup === 'function') {
            window.WGNavShell.registerCleanup(() => {
                isOverviewActive = false;
                livePollSeq += 1;
                if (livePollTimer !== null) {
                    clearTimeout(livePollTimer);
                    livePollTimer = null;
                }
                [chartTimeSeries, chartByType, chartTopChats].forEach((chart) => {
                    if (chart && typeof chart.destroy === 'function') {
                        try { chart.destroy(); } catch (_) {}
                    }
                });
                chartTimeSeries = null;
                chartByType = null;
                chartTopChats = null;
            });
        }
    })();
    </script>
