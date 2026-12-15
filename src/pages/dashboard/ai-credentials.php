<?php
/**
 * AI Provider Keys & User SMTP Credentials
 * Linear/Stripe-inspired clean developer settings layout:
 * - Ultra-low cognitive load: 2 simple tabs (AI Model Keys vs SMTP Mailers)
 * - Clean high-density tables instead of bloated card grids
 * - Zero visual clutter, zero redundant KPI cards
 * - 1-click test and copy actions
 */

$totalAiKeys = count($allKeys);
$activeAiKeys = count(array_filter($allKeys, fn($k) => (int) ($k['is_active'] ?? 0) === 1));
$totalSmtp = count($smtpServers);
$activeSmtp = count(array_filter($smtpServers, fn($s) => (int) ($s['is_active'] ?? 0) === 1));
$providerPriority = strtoupper((string) ($aiSettings['provider_priority'] ?? 'GEMINI'));
$voiceEnabled = !empty($voiceStt['enabled']);
$voiceProvider = (string) ($voiceStt['provider'] ?? 'groq');
$voiceModel = (string) ($voiceStt['model'] ?? '');
$voiceEndpoint = (string) ($voiceStt['endpoint'] ?? '');
$voiceLanguage = (string) ($voiceStt['language'] ?? '');
$voiceMaxSeconds = (int) ($voiceStt['maxSeconds'] ?? ($voiceStt['max_seconds'] ?? 120));
if ($voiceMaxSeconds <= 0) {
    $voiceMaxSeconds = 120;
}
$voiceProviders = [
    'groq'          => 'Groq Whisper (whisper-large-v3-turbo)',
    'openai'        => 'OpenAI Whisper (whisper-1)',
    'gemini'        => 'Gemini Multimodal Audio',
    'custom_openai' => 'Custom OpenAI-Compatible HTTP',
    'local_http'    => 'Self-Hosted HTTP (faster-whisper / LocalAI)',
    'local_cli'     => 'Local CLI Binary (whisper.cpp — No Key)',
];
$voiceNeedsEndpoint = in_array($voiceProvider, ['custom_openai', 'local_http', 'local_cli'], true);
$activeGroqCount = count(array_filter($groqKeys, fn($k) => (int) ($k['is_active'] ?? 0) === 1));
$activeGeminiCount = count(array_filter($geminiKeys, fn($k) => (int) ($k['is_active'] ?? 0) === 1));
$activeCustomCount = count(array_filter($customKeys, fn($k) => (int) ($k['is_active'] ?? 0) === 1));

// Precompute display metadata once for both mobile cards and desktop table rows
$preparedAiKeys = array_map(static function (array $k): array {
    $prov = $k['provider'];
    $badgeClass = match ($prov) {
        'gemini' => 'bg-indigo-50 text-indigo-700 border-indigo-200',
        'groq' => 'bg-amber-50 text-amber-700 border-amber-200',
        'custom', 'openrouter' => 'bg-emerald-50 text-emerald-700 border-emerald-200',
        default => 'bg-slate-100 text-slate-700 border-slate-200',
    };
    $provLabel = match ($prov) {
        'gemini' => 'Gemini',
        'groq' => 'Groq',
        'custom', 'openrouter' => 'Custom API',
        default => strtoupper($prov),
    };
    $maskedKey = (string) ($k['masked_key'] ?? '••••••••');
    return [
        'row' => $k,
        'prov' => $prov,
        'badgeClass' => $badgeClass,
        'provLabel' => $provLabel,
        'maskedKey' => $maskedKey,
    ];
}, $allKeys);
?>

<style>
    @keyframes credModalEnter {
        from { opacity: 0; transform: translateY(8px) scale(0.97); }
        to { opacity: 1; transform: translateY(0) scale(1); }
    }
    .cred-modal-card {
        animation: credModalEnter 190ms cubic-bezier(0.16, 1, 0.3, 1) both;
    }
    @media (prefers-reduced-motion: reduce) {
        .cred-modal-card { animation: none !important; }
    }
</style>

<div class="space-y-5 mb-8 max-w-5xl mx-auto">
    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pb-3 border-b border-slate-200">
        <div>
            <h1 class="text-xl sm:text-2xl font-bold text-slate-900 tracking-tight">
                AI Keys &amp; SMTP
            </h1>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <button type="button" onclick="openAddAiKeyModal('gemini')" class="inline-flex items-center gap-1.5 px-3.5 py-2 text-xs font-bold text-white bg-emerald-600 hover:bg-emerald-700 rounded-lg shadow-subtle transition-all active:scale-[0.98] cursor-pointer touch-manipulation">
                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 4v16m8-8H4"/></svg>
                <span>Add AI Key</span>
            </button>
            <button type="button" onclick="openAddSmtpModal()" class="inline-flex items-center gap-1.5 px-3.5 py-2 text-xs font-semibold text-slate-700 bg-white hover:bg-slate-50 border border-slate-200 rounded-lg shadow-subtle transition-all active:scale-[0.98] cursor-pointer touch-manipulation">
                <svg class="w-3.5 h-3.5 text-slate-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>
                <span>Add Email</span>
            </button>
        </div>
    </div>

    <!-- Clean Two-Tab Navigation -->
    <div class="flex items-center justify-between border-b border-slate-200 gap-4">
        <nav class="flex space-x-6 text-xs font-semibold overflow-x-auto max-w-full" aria-label="Tabs">
            <button type="button" onclick="switchMainTab('ai')" id="mainTabBtn-ai" class="main-tab-btn active pb-2.5 text-slate-900 border-b-2 border-slate-900 flex items-center gap-2 cursor-pointer font-bold">
                <svg class="w-4 h-4 text-slate-700" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z"/></svg>
                <span>AI Provider Keys</span>
                <span id="aiTabCount" class="px-1.5 py-0.2 rounded-full text-[10px] bg-slate-100 text-slate-600 border border-slate-200 font-mono"><?= $totalAiKeys ?></span>
            </button>
            <button type="button" onclick="switchMainTab('voice')" id="mainTabBtn-voice" class="main-tab-btn pb-2.5 text-slate-500 hover:text-slate-800 border-b-2 border-transparent flex items-center gap-2 cursor-pointer font-medium transition-colors whitespace-nowrap">
                <svg class="w-4 h-4 text-slate-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11a7 7 0 01-7 7m0 0a7 7 0 01-7-7m7 7v4m0 0H8m4 0h4m-4-8a3 3 0 01-3-3V5a3 3 0 116 0v6a3 3 0 01-3 3z"/></svg>
                <span>Voice STT</span>
                <span id="voiceTabBadge" class="px-1.5 py-0.2 rounded-full text-[10px] font-mono border <?= $voiceEnabled ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-slate-100 text-slate-500 border-slate-200' ?>"><?= $voiceEnabled ? 'ON' : 'OFF' ?></span>
            </button>
            <button type="button" onclick="switchMainTab('smtp')" id="mainTabBtn-smtp" class="main-tab-btn pb-2.5 text-slate-500 hover:text-slate-800 border-b-2 border-transparent flex items-center gap-2 cursor-pointer font-medium transition-colors whitespace-nowrap">
                <svg class="w-4 h-4 text-slate-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>
                <span>Email Connectors</span>
                <span id="smtpTabCount" class="px-1.5 py-0.2 rounded-full text-[10px] bg-slate-100 text-slate-600 border border-slate-200 font-mono"><?= $totalSmtp ?></span>
            </button>
        </nav>

        <span class="text-[11px] font-mono text-slate-400 hidden sm:inline-block">
            Cascade Priority: <strong class="text-slate-700 font-semibold"><?= e($providerPriority) ?></strong>
        </span>
    </div>

    <!-- TAB 1: AI PROVIDER KEYS TABLE -->
    <div id="panel-ai" class="space-y-3">
        <?php if (empty($allKeys)): ?>
            <div class="py-12 text-center text-xs text-slate-400 bg-white rounded-xl border border-dashed border-slate-200 p-6">
                <svg class="w-8 h-8 mx-auto text-slate-300 mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z"/></svg>
                <p class="font-bold text-slate-700 text-sm">No AI keys configured yet</p>
                <p class="text-slate-400 mt-1 max-w-sm mx-auto">Add your Google Gemini, Groq, or Custom API key to activate autonomous capabilities.</p>
                <div class="mt-4 flex items-center justify-center gap-2">
                    <button type="button" onclick="openAddAiKeyModal('gemini')" class="px-3 py-1.5 text-xs font-semibold text-white bg-slate-900 hover:bg-slate-800 rounded-lg shadow-2xs cursor-pointer">
                        + Add Gemini Key
                    </button>
                    <button type="button" onclick="openAddAiKeyModal('groq')" class="px-3 py-1.5 text-xs font-semibold text-slate-700 bg-white hover:bg-slate-50 border border-slate-200 rounded-lg shadow-2xs cursor-pointer">
                        + Add Groq Key
                    </button>
                    <button type="button" onclick="openAddAiKeyModal('custom')" class="px-3 py-1.5 text-xs font-semibold text-slate-700 bg-white hover:bg-slate-50 border border-slate-200 rounded-lg shadow-2xs cursor-pointer">
                        + Add Custom Key
                    </button>
                </div>
            </div>
        <?php else: ?>
            <!-- Mobile Card View (sm:hidden) -->
            <div class="sm:hidden space-y-3">
                <?php foreach ($preparedAiKeys as $idx => $item): ?>
                    <?php
                    $k = $item['row'];
                    $prov = $item['prov'];
                    $badgeClass = $item['badgeClass'];
                    $provLabel = $item['provLabel'];
                    $maskedKey = $item['maskedKey'];
                    ?>
                    <div class="bg-white rounded-xl border border-slate-200 p-4 shadow-2xs space-y-3">
                        <div class="flex items-center justify-between gap-2">
                            <div class="flex items-center gap-1.5">
                                <span class="px-2 py-0.5 rounded text-[10px] font-bold uppercase border <?= $badgeClass ?>">
                                    <?= e($provLabel) ?>
                                </span>
                                <span class="font-mono text-[10px] font-semibold text-slate-600 bg-slate-100 px-1.5 py-0.5 rounded border border-slate-200/60">
                                    #<?= e((string)$k['priority']) ?><?= (int)$k['priority'] === 1 ? ' Primary' : '' ?>
                                </span>
                            </div>
                            <div>
                                <?php if ((int)$k['is_active'] === 0): ?>
                                    <span class="inline-flex items-center gap-1 text-[11px] font-medium text-slate-400">
                                        <span class="w-1.5 h-1.5 rounded-full bg-slate-300"></span> Paused
                                    </span>
                                <?php elseif ($k['status'] === 'rate_limited'): ?>
                                    <span class="inline-flex items-center gap-1 text-[11px] font-semibold text-amber-700 bg-amber-50 px-2 py-0.5 rounded border border-amber-200">
                                        <span class="w-1.5 h-1.5 rounded-full bg-amber-500"></span> 429
                                    </span>
                                <?php elseif ($k['status'] === 'error'): ?>
                                    <span class="inline-flex items-center gap-1 text-[11px] font-semibold text-rose-700 bg-rose-50 px-2 py-0.5 rounded border border-rose-200" title="<?= e($k['last_error'] ?? '') ?>">
                                        <span class="w-1.5 h-1.5 rounded-full bg-rose-500"></span> Error
                                    </span>
                                <?php else: ?>
                                    <span class="inline-flex items-center gap-1 text-[11px] font-semibold text-emerald-700">
                                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span> Active
                                    </span>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div>
                            <h3 class="font-bold text-slate-900 text-sm leading-snug"><?= e($k['label']) ?></h3>
                            <p class="text-[10px] text-slate-400 mt-0.5">
                                <?= !empty($k['last_used_at']) ? 'Last used ' . e(date('M j, Y H:i', strtotime($k['last_used_at']))) : 'Never used' ?>
                            </p>
                        </div>

                        <div class="space-y-1.5 bg-slate-50/70 p-2.5 rounded-lg border border-slate-100 font-mono text-xs">
                            <div class="flex items-center justify-between">
                                <span class="text-slate-400 text-[10px] uppercase font-bold tracking-wider">Key</span>
                                <div class="inline-flex items-center gap-1.5 text-slate-700 text-[11px]">
                                    <span><?= e($maskedKey) ?></span>
                                    <button type="button" onclick="revealAndCopyKey(<?= (int) $k['id'] ?>, this)" class="text-slate-400 hover:text-slate-700 p-0.5 rounded cursor-pointer" title="Reveal &amp; Copy Key">
                                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"/></svg>
                                    </button>
                                </div>
                            </div>
                            <div class="flex items-center justify-between">
                                <span class="text-slate-400 text-[10px] uppercase font-bold tracking-wider">Model</span>
                                <span class="text-slate-800 font-semibold text-[11px]"><?= e($k['model'] ?: 'default') ?></span>
                            </div>
                            <?php if (!empty($k['endpoint'])): ?>
                                <div class="flex flex-col pt-1 border-t border-slate-200/50">
                                    <span class="text-slate-400 text-[10px] uppercase font-bold tracking-wider mb-0.5">Endpoint</span>
                                    <span class="text-slate-600 text-[10px] break-all"><?= e($k['endpoint']) ?></span>
                                </div>
                            <?php endif; ?>
                        </div>

                        <div class="pt-2 border-t border-slate-100">
                            <div class="relative inline-block text-left w-full" data-dropdown-scope>
                                <button type="button" onclick="toggleActionMenu(this, event)" class="action-menu-btn w-full inline-flex items-center justify-between px-3 py-2 text-xs font-semibold text-slate-700 bg-slate-50 hover:bg-slate-100 border border-slate-200 rounded-lg shadow-2xs transition-all cursor-pointer">
                                    <span>Actions</span>
                                    <svg class="w-3.5 h-3.5 text-slate-400 dropdown-caret transition-transform duration-150" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
                                </button>
                                <div class="action-dropdown hidden absolute left-0 right-0 z-40 mt-1.5 w-full rounded-xl bg-white border border-slate-200 shadow-lg py-1 focus:outline-none text-left">
                                    <button type="button" onclick="testAiKey(<?= $k['id'] ?>, '<?= e($k['provider']) ?>'); closeAllActionMenus();" id="btn-test-m-<?= $k['id'] ?>" class="w-full flex items-center gap-2.5 px-3.5 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 hover:text-slate-900 transition-colors cursor-pointer">
                                        <svg class="w-4 h-4 text-emerald-600 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
                                        <span>Test Authentication</span>
                                    </button>
                                    <button type="button" onclick="toggleKeyActive(<?= $k['id'] ?>, <?= (int)$k['is_active'] === 1 ? 0 : 1 ?>); closeAllActionMenus();" class="w-full flex items-center gap-2.5 px-3.5 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 hover:text-slate-900 transition-colors cursor-pointer">
                                        <?php if ((int)$k['is_active'] === 1): ?>
                                            <svg class="w-4 h-4 text-amber-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 9v6m4-6v6m7-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                            <span>Pause Key</span>
                                        <?php else: ?>
                                            <svg class="w-4 h-4 text-emerald-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14.752 11.168l-3.197-2.132A1 1 0 0010 9.87v4.263a1 1 0 001.555.832l3.197-2.132a1 1 0 000-1.664z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                            <span>Activate Key</span>
                                        <?php endif; ?>
                                    </button>
                                    <button type="button" onclick="editAiKey(<?= htmlspecialchars(json_encode(array_merge($k, ['api_key' => ''])), ENT_QUOTES, 'UTF-8') ?>); closeAllActionMenus();" class="w-full flex items-center gap-2.5 px-3.5 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 hover:text-slate-900 transition-colors cursor-pointer">
                                        <svg class="w-4 h-4 text-slate-400 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z"/></svg>
                                        <span>Edit Configuration</span>
                                    </button>
                                    <button type="button" onclick="revealAndCopyKey(<?= (int) $k['id'] ?>, this); closeAllActionMenus();" class="w-full flex items-center gap-2.5 px-3.5 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 hover:text-slate-900 transition-colors cursor-pointer">
                                        <svg class="w-4 h-4 text-slate-400 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"/></svg>
                                        <span>Copy API Key</span>
                                    </button>
                                    <div class="my-1 border-t border-slate-100"></div>
                                    <button type="button" onclick="deleteAiKey(<?= $k['id'] ?>, '<?= e($k['label']) ?>'); closeAllActionMenus();" class="w-full flex items-center gap-2.5 px-3.5 py-2 text-xs font-medium text-rose-600 hover:bg-rose-50 transition-colors cursor-pointer">
                                        <svg class="w-4 h-4 text-rose-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                                        <span>Delete Key</span>
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <!-- Desktop Table View (hidden sm:block) -->
            <div class="hidden sm:block bg-white rounded-xl border border-slate-200 shadow-2xs">
                <div>
                    <table class="w-full text-left text-xs text-slate-600 table-fixed">
                        <colgroup>
                            <col style="width: 110px;">
                            <col class="w-[32%]">
                            <col class="w-[16%]">
                            <col class="w-[30%]">
                            <col style="width: 110px;">
                        </colgroup>
                        <thead class="bg-slate-50/80 text-[10px] uppercase font-bold text-slate-400 border-b border-slate-200 tracking-wider">
                            <tr>
                                <th class="px-4 py-3">S.No</th>
                                <th class="px-4 py-3">Name</th>
                                <th class="px-4 py-3">Provider</th>
                                <th class="px-4 py-3">Model</th>
                                <th class="px-4 py-3 text-right" style="width: 110px;">Action</th>
                            </tr>
                        </thead>
                        <tbody id="aiKeysTableBody" class="divide-y divide-slate-100 font-normal">
                            <?php foreach ($preparedAiKeys as $idx => $item): ?>
                                <?php
                                $k = $item['row'];
                                $prov = $item['prov'];
                                $badgeClass = $item['badgeClass'];
                                $provLabel = $item['provLabel'];
                                ?>
                                <tr draggable="true" data-key-id="<?= (int) $k['id'] ?>" class="ai-key-row hover:bg-slate-50/60 transition-colors">
                                    <!-- S.No (Draggable Priority Order) -->
                                    <td class="px-4 py-3.5 align-middle whitespace-nowrap">
                                        <div class="flex items-center gap-1.5">
                                            <span class="ai-drag-handle cursor-grab active:cursor-grabbing text-slate-300 hover:text-slate-600 shrink-0 select-none" title="Drag to reorder">
                                                <i data-lucide="grip-vertical" class="w-4 h-4"></i>
                                            </span>
                                            <span class="ai-key-priority-cell font-mono text-[11px] font-bold text-slate-700">
                                                #<?= e((string) $k['priority']) ?><?php if ((int) $k['priority'] === 1): ?><span class="text-[9px] font-semibold text-emerald-600 bg-emerald-50 px-1 py-0.2 rounded border border-emerald-200 ml-1">Primary</span><?php endif; ?>
                                            </span>
                                        </div>
                                    </td>

                                    <!-- Name & Status -->
                                    <td class="px-4 py-3.5 align-middle">
                                        <div class="min-w-0">
                                            <div class="flex items-center gap-1.5 min-w-0">
                                                <span class="font-bold text-slate-900 truncate" title="<?= e($k['label']) ?>"><?= e($k['label']) ?></span>
                                                <?php if ((int) $k['is_active'] === 0): ?>
                                                    <span class="w-1.5 h-1.5 rounded-full bg-slate-300 shrink-0" title="Paused"></span>
                                                <?php elseif ($k['status'] === 'rate_limited'): ?>
                                                    <span class="px-1 py-0.2 rounded text-[9px] font-semibold bg-amber-50 text-amber-700 border border-amber-200 shrink-0">429</span>
                                                <?php elseif ($k['status'] === 'error'): ?>
                                                    <span class="px-1 py-0.2 rounded text-[9px] font-semibold bg-rose-50 text-rose-700 border border-rose-200 shrink-0" title="<?= e($k['last_error'] ?? '') ?>">Err</span>
                                                <?php else: ?>
                                                    <span class="w-1.5 h-1.5 rounded-full bg-emerald-500 shrink-0" title="Active"></span>
                                                <?php endif; ?>
                                            </div>
                                            <span class="text-[10px] text-slate-400 block">
                                                <?= !empty($k['last_used_at']) ? 'Used ' . e(date('M j, H:i', strtotime($k['last_used_at']))) : 'Never used' ?>
                                            </span>
                                        </div>
                                    </td>

                                    <!-- Provider -->
                                    <td class="px-4 py-3.5 align-middle whitespace-nowrap">
                                        <span class="px-2 py-0.5 rounded text-[10px] font-bold uppercase border <?= $badgeClass ?>">
                                            <?= e($provLabel) ?>
                                        </span>
                                    </td>

                                    <!-- Model & Endpoint -->
                                    <td class="px-4 py-3.5 align-middle">
                                        <div class="flex flex-col gap-0.5 min-w-0">
                                            <span class="font-mono text-[11px] font-semibold text-slate-700 bg-slate-100 px-2 py-0.5 rounded border border-slate-200/60 w-fit truncate max-w-full">
                                                <?= e($k['model'] ?: 'default') ?>
                                            </span>
                                            <?php if (!empty($k['endpoint'])): ?>
                                                <span class="text-[10px] font-mono text-slate-400 truncate max-w-full" title="<?= e($k['endpoint']) ?>">
                                                    <?= e($k['endpoint']) ?>
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                    </td>

                                    <!-- Actions Dropdown -->
                                    <td class="px-4 py-3.5 text-right whitespace-nowrap align-middle" style="width: 110px;">
                                        <div class="relative inline-block text-left" data-dropdown-scope>
                                            <button type="button" onclick="toggleActionMenu(this, event)" class="action-menu-btn inline-flex items-center gap-1 px-2.5 py-1 text-xs font-semibold text-slate-700 bg-white hover:bg-slate-50 border border-slate-200 hover:border-slate-300 rounded-lg shadow-2xs transition-all cursor-pointer focus:outline-none focus:ring-2 focus:ring-slate-900/10">
                                                <span>Actions</span>
                                                <svg class="w-3.5 h-3.5 text-slate-400 dropdown-caret transition-transform duration-150" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
                                            </button>
                                            <div class="action-dropdown hidden absolute right-0 z-40 mt-1.5 w-48 origin-top-right rounded-xl bg-white border border-slate-200 shadow-lg py-1 focus:outline-none text-left">
                                                <button type="button" onclick="testAiKey(<?= $k['id'] ?>, '<?= e($k['provider']) ?>'); closeAllActionMenus();" id="btn-test-<?= $k['id'] ?>" class="w-full flex items-center gap-2 px-3 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 hover:text-slate-900 transition-colors cursor-pointer">
                                                    <svg class="w-4 h-4 text-emerald-600 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
                                                    <span>Test Authentication</span>
                                                </button>
                                                <button type="button" onclick="toggleKeyActive(<?= $k['id'] ?>, <?= (int)$k['is_active'] === 1 ? 0 : 1 ?>); closeAllActionMenus();" class="w-full flex items-center gap-2 px-3 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 hover:text-slate-900 transition-colors cursor-pointer">
                                                    <?php if ((int)$k['is_active'] === 1): ?>
                                                        <svg class="w-4 h-4 text-amber-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 9v6m4-6v6m7-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                                        <span>Pause Key</span>
                                                    <?php else: ?>
                                                        <svg class="w-4 h-4 text-emerald-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14.752 11.168l-3.197-2.132A1 1 0 0010 9.87v4.263a1 1 0 001.555.832l3.197-2.132a1 1 0 000-1.664z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                                        <span>Activate Key</span>
                                                    <?php endif; ?>
                                                </button>
                                                <button type="button" onclick="editAiKey(<?= htmlspecialchars(json_encode(array_merge($k, ['api_key' => ''])), ENT_QUOTES, 'UTF-8') ?>); closeAllActionMenus();" class="w-full flex items-center gap-2 px-3 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 hover:text-slate-900 transition-colors cursor-pointer">
                                                    <svg class="w-4 h-4 text-slate-400 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z"/></svg>
                                                    <span>Edit Configuration</span>
                                                </button>
                                                <button type="button" onclick="revealAndCopyKey(<?= (int) $k['id'] ?>, this); closeAllActionMenus();" class="w-full flex items-center gap-2 px-3 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 hover:text-slate-900 transition-colors cursor-pointer">
                                                    <svg class="w-4 h-4 text-slate-400 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"/></svg>
                                                    <span>Copy API Key</span>
                                                </button>
                                                <div class="my-1 border-t border-slate-100"></div>
                                                <button type="button" onclick="deleteAiKey(<?= $k['id'] ?>, '<?= e($k['label']) ?>'); closeAllActionMenus();" class="w-full flex items-center gap-2 px-3 py-2 text-xs font-medium text-rose-600 hover:bg-rose-50 transition-colors cursor-pointer">
                                                    <svg class="w-4 h-4 text-rose-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                                                    <span>Delete Key</span>
                                                </button>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <!-- TAB 2: SMTP OUTBOUND RELAYS TABLE -->
    <div id="panel-smtp" class="hidden space-y-3">
        <?php if (empty($smtpServers)): ?>
            <div class="py-12 text-center text-xs text-slate-400 bg-white rounded-xl border border-dashed border-slate-200 p-6">
                <svg class="w-8 h-8 mx-auto text-slate-300 mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>
                <p class="font-bold text-slate-700 text-sm">No SMTP mailers connected</p>
                <p class="text-slate-400 mt-1 max-w-sm mx-auto">Connect Google Workspace, Brevo, SendGrid, or custom SMTP to enable autonomous email dispatching.</p>
                <button type="button" onclick="openAddSmtpModal()" class="mt-4 px-3 py-1.5 text-xs font-semibold text-white bg-purple-700 hover:bg-purple-800 rounded-lg shadow-2xs cursor-pointer inline-flex items-center gap-1.5">
                    + Add First SMTP Server
                </button>
            </div>
        <?php else: ?>
            <!-- Mobile Card View (sm:hidden) -->
            <div class="sm:hidden space-y-3">
                <?php foreach ($smtpServers as $idx => $s): ?>
                    <div class="bg-white rounded-xl border border-slate-200 p-4 shadow-2xs space-y-3">
                        <div class="flex items-center justify-between gap-2">
                            <div class="flex items-center gap-1.5">
                                <span class="px-2 py-0.5 rounded text-[10px] font-bold uppercase border bg-purple-50 text-purple-700 border-purple-200">
                                    SMTP
                                </span>
                                <span class="font-mono text-[10px] font-semibold text-slate-600 bg-slate-100 px-1.5 py-0.5 rounded border border-slate-200/60">
                                    #<?= e((string)$s['priority']) ?><?= $idx === 0 ? ' Default' : '' ?>
                                </span>
                            </div>
                            <div>
                                <?php if ((int)$s['is_active'] === 0): ?>
                                    <span class="inline-flex items-center gap-1 text-[11px] font-medium text-slate-400">
                                        <span class="w-1.5 h-1.5 rounded-full bg-slate-300"></span> Paused
                                    </span>
                                <?php elseif ($s['status'] === 'auth_failed'): ?>
                                    <span class="inline-flex items-center gap-1 text-[11px] font-semibold text-rose-700 bg-rose-50 px-2 py-0.5 rounded border border-rose-200">
                                        <span class="w-1.5 h-1.5 rounded-full bg-rose-500"></span> Auth Failed
                                    </span>
                                <?php elseif ($s['status'] === 'connection_failed'): ?>
                                    <span class="inline-flex items-center gap-1 text-[11px] font-semibold text-amber-700 bg-amber-50 px-2 py-0.5 rounded border border-amber-200">
                                        <span class="w-1.5 h-1.5 rounded-full bg-amber-500"></span> Conn Failed
                                    </span>
                                <?php else: ?>
                                    <span class="inline-flex items-center gap-1 text-[11px] font-semibold text-emerald-700">
                                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-500 animate-pulse"></span> Connected
                                    </span>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div>
                            <h3 class="font-bold text-slate-900 text-sm leading-snug"><?= e($s['label']) ?></h3>
                            <p class="text-[11px] text-slate-500 font-mono mt-0.5">
                                <?= e($s['host']) ?>:<?= e((string)$s['port']) ?> (<?= e(strtoupper($s['encryption'])) ?>)
                            </p>
                        </div>

                        <div class="bg-slate-50/70 p-2.5 rounded-lg border border-slate-100 text-xs">
                            <span class="text-slate-400 text-[10px] uppercase font-bold tracking-wider block mb-0.5">From Address</span>
                            <span class="font-medium text-slate-800 text-[11px] block"><?= e($s['from_email']) ?></span>
                            <?php if (!empty($s['from_name'])): ?>
                                <span class="text-[10px] text-slate-400 block"><?= e($s['from_name']) ?></span>
                            <?php endif; ?>
                        </div>

                        <div class="pt-2 border-t border-slate-100">
                            <div class="relative inline-block text-left w-full" data-dropdown-scope>
                                <button type="button" onclick="toggleActionMenu(this, event)" class="action-menu-btn w-full inline-flex items-center justify-between px-3 py-2 text-xs font-semibold text-slate-700 bg-slate-50 hover:bg-slate-100 border border-slate-200 rounded-lg shadow-2xs transition-all cursor-pointer">
                                    <span>Actions</span>
                                    <svg class="w-3.5 h-3.5 text-slate-400 dropdown-caret transition-transform duration-150" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
                                </button>
                                <div class="action-dropdown hidden absolute left-0 right-0 z-40 mt-1.5 w-full rounded-xl bg-white border border-slate-200 shadow-lg py-1 focus:outline-none text-left">
                                    <button type="button" onclick="testSmtp(<?= $s['id'] ?>); closeAllActionMenus();" id="btn-test-smtp-m-<?= $s['id'] ?>" class="w-full flex items-center gap-2.5 px-3.5 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 hover:text-slate-900 transition-colors cursor-pointer">
                                        <svg class="w-4 h-4 text-purple-600 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
                                        <span>Test Connection Handshake</span>
                                    </button>
                                    <button type="button" onclick="promptSendTestEmail(<?= $s['id'] ?>, '<?= e($s['from_email']) ?>'); closeAllActionMenus();" class="w-full flex items-center gap-2.5 px-3.5 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 hover:text-slate-900 transition-colors cursor-pointer">
                                        <svg class="w-4 h-4 text-slate-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>
                                        <span>Send Live Test Email</span>
                                    </button>
                                    <button type="button" onclick="toggleSmtpActive(<?= $s['id'] ?>, <?= (int)$s['is_active'] === 1 ? 0 : 1 ?>); closeAllActionMenus();" class="w-full flex items-center gap-2.5 px-3.5 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 hover:text-slate-900 transition-colors cursor-pointer">
                                        <?php if ((int)$s['is_active'] === 1): ?>
                                            <svg class="w-4 h-4 text-amber-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 9v6m4-6v6m7-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                            <span>Pause Mailer</span>
                                        <?php else: ?>
                                            <svg class="w-4 h-4 text-emerald-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14.752 11.168l-3.197-2.132A1 1 0 0010 9.87v4.263a1 1 0 001.555.832l3.197-2.132a1 1 0 000-1.664z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                            <span>Activate Mailer</span>
                                        <?php endif; ?>
                                    </button>
                                    <button type="button" onclick="editSmtp(<?= htmlspecialchars(json_encode($s), ENT_QUOTES, 'UTF-8') ?>); closeAllActionMenus();" class="w-full flex items-center gap-2.5 px-3.5 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 hover:text-slate-900 transition-colors cursor-pointer">
                                        <svg class="w-4 h-4 text-slate-400 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z"/></svg>
                                        <span>Edit Server Details</span>
                                    </button>
                                    <div class="my-1 border-t border-slate-100"></div>
                                    <button type="button" onclick="deleteSmtp(<?= $s['id'] ?>, '<?= e($s['label']) ?>'); closeAllActionMenus();" class="w-full flex items-center gap-2.5 px-3.5 py-2 text-xs font-medium text-rose-600 hover:bg-rose-50 transition-colors cursor-pointer">
                                        <svg class="w-4 h-4 text-rose-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                                        <span>Delete Server</span>
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <!-- Desktop Table View (hidden sm:block) -->
            <div class="hidden sm:block bg-white rounded-xl border border-slate-200 shadow-2xs">
                <div>
                    <table class="w-full text-left text-xs text-slate-600 table-fixed">
                        <colgroup>
                            <col style="width: 110px;">
                            <col class="w-[30%]">
                            <col class="w-[14%]">
                            <col class="w-[34%]">
                            <col style="width: 110px;">
                        </colgroup>
                        <thead class="bg-slate-50/80 text-[10px] uppercase font-bold text-slate-400 border-b border-slate-200 tracking-wider">
                            <tr>
                                <th class="px-4 py-3">S.No</th>
                                <th class="px-4 py-3">Name</th>
                                <th class="px-4 py-3">Transport</th>
                                <th class="px-4 py-3">Endpoint &amp; From</th>
                                <th class="px-4 py-3 text-right" style="width: 110px;">Action</th>
                            </tr>
                        </thead>
                        <tbody id="smtpTableBody" class="divide-y divide-slate-100 font-normal">
                            <?php foreach ($smtpServers as $idx => $s): ?>
                                <tr draggable="true" data-smtp-id="<?= (int) $s['id'] ?>" class="smtp-row hover:bg-slate-50/60 transition-colors">
                                    <!-- S.No (Draggable Priority Order) -->
                                    <td class="px-4 py-3.5 align-middle whitespace-nowrap">
                                        <div class="flex items-center gap-1.5">
                                            <span class="cursor-grab active:cursor-grabbing text-slate-300 hover:text-slate-600 shrink-0 select-none" title="Drag to reorder">
                                                <i data-lucide="grip-vertical" class="w-4 h-4"></i>
                                            </span>
                                            <span class="smtp-priority-cell font-mono text-[11px] font-bold text-slate-700">
                                                #<?= e((string) $s['priority']) ?><?php if ((int) $s['priority'] === 1): ?><span class="text-[9px] font-semibold text-emerald-600 bg-emerald-50 px-1 py-0.2 rounded border border-emerald-200 ml-1">Primary</span><?php endif; ?>
                                            </span>
                                        </div>
                                    </td>

                                    <!-- Name & Status -->
                                    <td class="px-4 py-3.5 align-middle">
                                        <div class="min-w-0">
                                            <div class="flex items-center gap-1.5 min-w-0">
                                                <span class="font-bold text-slate-900 truncate" title="<?= e($s['label']) ?>"><?= e($s['label']) ?></span>
                                                <?php if ((int) $s['is_active'] === 0): ?>
                                                    <span class="w-1.5 h-1.5 rounded-full bg-slate-300 shrink-0" title="Paused"></span>
                                                <?php elseif ($s['status'] === 'auth_failed'): ?>
                                                    <span class="px-1 py-0.2 rounded text-[9px] font-semibold bg-rose-50 text-rose-700 border border-rose-200 shrink-0" title="<?= e($s['last_error'] ?? '') ?>">Auth Err</span>
                                                <?php elseif ($s['status'] === 'connection_failed'): ?>
                                                    <span class="px-1 py-0.2 rounded text-[9px] font-semibold bg-amber-50 text-amber-700 border border-amber-200 shrink-0" title="<?= e($s['last_error'] ?? '') ?>">Conn Err</span>
                                                <?php else: ?>
                                                    <span class="w-1.5 h-1.5 rounded-full bg-emerald-500 shrink-0" title="Active"></span>
                                                <?php endif; ?>
                                            </div>
                                            <span class="text-[10px] text-slate-400 block">
                                                <?= !empty($s['last_used_at']) ? 'Used ' . e(date('M j, H:i', strtotime($s['last_used_at']))) : 'Never used' ?>
                                            </span>
                                        </div>
                                    </td>

                                    <!-- Transport -->
                                    <td class="px-4 py-3.5 align-middle whitespace-nowrap">
                                        <?php if (($s['transport'] ?? 'smtp') === 'http_api'): ?>
                                            <span class="px-2 py-0.5 rounded text-[10px] font-bold uppercase border bg-indigo-50 text-indigo-700 border-indigo-200">HTTP API</span>
                                        <?php else: ?>
                                            <span class="px-2 py-0.5 rounded text-[10px] font-bold uppercase border bg-purple-50 text-purple-700 border-purple-200">SMTP (<?= e(strtoupper($s['encryption'])) ?>)</span>
                                        <?php endif; ?>
                                    </td>

                                    <!-- Endpoint & From -->
                                    <td class="px-4 py-3.5 align-middle">
                                        <div class="flex flex-col gap-0.5 min-w-0">
                                            <?php if (($s['transport'] ?? 'smtp') === 'http_api'): ?>
                                                <span class="font-mono text-[11px] font-semibold text-slate-700 bg-slate-100 px-2 py-0.5 rounded border border-slate-200/60 truncate max-w-full" title="<?= e($s['http_config']['url'] ?? $s['host']) ?>">
                                                    <?= e($s['http_config']['url'] ?? $s['host']) ?>
                                                </span>
                                            <?php else: ?>
                                                <span class="font-mono text-[11px] font-semibold text-slate-700 bg-slate-100 px-2 py-0.5 rounded border border-slate-200/60 w-fit truncate max-w-full">
                                                    <?= e($s['host']) ?>:<?= e((string) $s['port']) ?>
                                                </span>
                                            <?php endif; ?>
                                            <span class="text-[10px] text-slate-500 truncate max-w-full" title="<?= e($s['from_email']) ?>">
                                                <?= e($s['from_name']) ?> &lt;<?= e($s['from_email']) ?>&gt;
                                            </span>
                                        </div>
                                    </td>

                                    <!-- Actions Dropdown -->
                                    <td class="px-4 py-3.5 text-right whitespace-nowrap align-middle" style="width: 110px;">
                                        <div class="relative inline-block text-left" data-dropdown-scope>
                                            <button type="button" onclick="toggleActionMenu(this, event)" class="action-menu-btn inline-flex items-center gap-1 px-2.5 py-1 text-xs font-semibold text-slate-700 bg-white hover:bg-slate-50 border border-slate-200 hover:border-slate-300 rounded-lg shadow-2xs transition-all cursor-pointer focus:outline-none focus:ring-2 focus:ring-slate-900/10">
                                                <span>Actions</span>
                                                <svg class="w-3.5 h-3.5 text-slate-400 dropdown-caret transition-transform duration-150" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
                                            </button>
                                            <div class="action-dropdown hidden absolute right-0 z-40 mt-1.5 w-52 origin-top-right rounded-xl bg-white border border-slate-200 shadow-lg py-1 focus:outline-none text-left">
                                                <button type="button" onclick="testSmtp(<?= $s['id'] ?>); closeAllActionMenus();" id="btn-test-smtp-<?= $s['id'] ?>" class="w-full flex items-center gap-2 px-3 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 hover:text-slate-900 transition-colors cursor-pointer">
                                                    <svg class="w-4 h-4 text-purple-600 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
                                                    <span>Test Connection Handshake</span>
                                                </button>
                                                <button type="button" onclick="promptSendTestEmail(<?= $s['id'] ?>, '<?= e($s['from_email']) ?>'); closeAllActionMenus();" class="w-full flex items-center gap-2 px-3 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 hover:text-slate-900 transition-colors cursor-pointer">
                                                    <svg class="w-4 h-4 text-slate-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>
                                                    <span>Send Live Test Email</span>
                                                </button>
                                                <button type="button" onclick="toggleSmtpActive(<?= $s['id'] ?>, <?= (int)$s['is_active'] === 1 ? 0 : 1 ?>); closeAllActionMenus();" class="w-full flex items-center gap-2 px-3 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 hover:text-slate-900 transition-colors cursor-pointer">
                                                    <?php if ((int)$s['is_active'] === 1): ?>
                                                        <svg class="w-4 h-4 text-amber-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 9v6m4-6v6m7-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                                        <span>Pause Mailer</span>
                                                    <?php else: ?>
                                                        <svg class="w-4 h-4 text-emerald-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14.752 11.168l-3.197-2.132A1 1 0 0010 9.87v4.263a1 1 0 001.555.832l3.197-2.132a1 1 0 000-1.664z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                                        <span>Activate Mailer</span>
                                                    <?php endif; ?>
                                                </button>
                                                <button type="button" onclick="editSmtp(<?= htmlspecialchars(json_encode($s), ENT_QUOTES, 'UTF-8') ?>); closeAllActionMenus();" class="w-full flex items-center gap-2 px-3 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 hover:text-slate-900 transition-colors cursor-pointer">
                                                    <svg class="w-4 h-4 text-slate-400 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z"/></svg>
                                                    <span>Edit Server Details</span>
                                                </button>
                                                <div class="my-1 border-t border-slate-100"></div>
                                                <button type="button" onclick="deleteSmtp(<?= $s['id'] ?>, '<?= e($s['label']) ?>'); closeAllActionMenus();" class="w-full flex items-center gap-2 px-3 py-2 text-xs font-medium text-rose-600 hover:bg-rose-50 transition-colors cursor-pointer">
                                                    <svg class="w-4 h-4 text-rose-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                                                    <span>Delete Server</span>
                                                </button>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>

    <!-- ================= TAB 3: VOICE TRANSCRIPTION (STT) SPLIT UI ================= -->
    <div id="panel-voice" class="hidden space-y-4">
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">
            <!-- Left: Voice STT Configuration Form -->
            <div class="lg:col-span-7 bg-white rounded-xl border border-slate-200 shadow-2xs p-4 sm:p-5">
                <form id="voiceSttForm" onsubmit="handleSaveVoiceStt(event)" class="space-y-4" autocomplete="off">
                    <div class="flex items-center justify-between pb-3 border-b border-slate-100">
                        <div>
                            <h2 class="text-sm font-bold text-slate-900">WhatsApp Voice Note Transcription (STT)</h2>
                            <p class="text-[11px] text-slate-500 mt-0.5">Transcribe incoming voice notes into text before passing to the AI engine.</p>
                        </div>
                        <label class="relative inline-flex items-center cursor-pointer shrink-0">
                            <input type="checkbox" id="voiceSttEnabled" value="1" <?= $voiceEnabled ? 'checked' : '' ?> class="sr-only peer">
                            <div class="w-9 h-5 bg-slate-200 peer-focus:outline-none rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-slate-300 after:border after:rounded-full after:h-4 after:w-4 after:transition-all duration-200 peer-checked:bg-emerald-600"></div>
                        </label>
                    </div>

                    <div>
                        <label for="voiceSttProvider" class="block text-[11px] font-semibold text-slate-700 mb-1">STT Provider</label>
                        <select id="voiceSttProvider"
                                onchange="syncVoiceProviderUi(this.value)"
                                class="w-full text-[12px] font-medium rounded-lg border border-slate-200 bg-white px-3 py-2 text-slate-900 focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500">
                            <?php foreach ($voiceProviders as $vpKey => $vpLabel): ?>
                                <option value="<?= e($vpKey) ?>" <?= $voiceProvider === $vpKey ? 'selected' : '' ?>><?= e($vpLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label for="voiceSttModel" class="block text-[11px] font-semibold text-slate-700 mb-1">Model Override</label>
                            <input type="text"
                                   id="voiceSttModel"
                                   value="<?= e($voiceModel) ?>"
                                   placeholder="Default for provider"
                                   class="w-full text-[12px] placeholder:text-[11px] placeholder:text-slate-400 rounded-lg border border-slate-200 bg-white px-3 py-2 focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500">
                        </div>
                        <div>
                            <label for="voiceSttLanguage" class="block text-[11px] font-semibold text-slate-700 mb-1">Language Hint</label>
                            <input type="text"
                                   id="voiceSttLanguage"
                                   value="<?= e($voiceLanguage) ?>"
                                   placeholder="Auto-detect (e.g. hi, en)"
                                   maxlength="10"
                                   class="w-full text-[12px] placeholder:text-[11px] placeholder:text-slate-400 rounded-lg border border-slate-200 bg-white px-3 py-2 focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500">
                        </div>
                    </div>

                    <div id="voiceSttEndpointWrap" class="<?= $voiceNeedsEndpoint ? '' : 'hidden' ?>">
                        <label for="voiceSttEndpoint" class="block text-[11px] font-semibold text-slate-700 mb-1">Endpoint URL or Local CLI Binary</label>
                        <input type="text"
                               id="voiceSttEndpoint"
                               value="<?= e($voiceEndpoint) ?>"
                               placeholder="http://127.0.0.1:8000/v1/audio/transcriptions"
                               class="w-full text-[12px] font-mono placeholder:text-[11px] placeholder:text-slate-400 rounded-lg border border-slate-200 bg-white px-3 py-2 focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500">
                    </div>

                    <div>
                        <label for="voiceSttMaxSeconds" class="block text-[11px] font-semibold text-slate-700 mb-1">Max Audio Duration (seconds)</label>
                        <input type="number"
                               id="voiceSttMaxSeconds"
                               value="<?= e((string) $voiceMaxSeconds) ?>"
                               min="10"
                               max="600"
                               step="10"
                               class="w-full text-[12px] rounded-lg border border-slate-200 bg-white px-3 py-2 focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500">
                        <p class="text-[10px] text-slate-400 mt-1">Voice notes longer than this limit are skipped before download to protect memory and quota.</p>
                    </div>

                    <div id="voiceSttSaveResult" class="hidden p-2.5 rounded-lg text-[11px] font-mono leading-relaxed"></div>

                    <div class="flex items-center justify-end gap-2 pt-3 border-t border-slate-100">
                        <button type="submit" id="btnSaveVoiceStt" class="px-4 py-2 rounded-lg text-[12px] font-bold bg-emerald-600 hover:bg-emerald-700 text-white shadow-subtle transition-all active:scale-[0.98] cursor-pointer">
                            Save Voice Settings
                        </button>
                    </div>
                </form>
            </div>

            <!-- Right: Provider Key Status & Quick Key Addition -->
            <div class="lg:col-span-5 bg-white rounded-xl border border-slate-200 shadow-2xs p-4 sm:p-5 space-y-4">
                <div class="pb-3 border-b border-slate-100">
                    <h3 class="text-sm font-bold text-slate-900">Voice Provider Credentials</h3>
                    <p class="text-[11px] text-slate-500 mt-0.5">Keys are read strictly from the selected STT provider pool (no cross-provider fallback).</p>
                </div>

                <div class="p-3.5 rounded-lg bg-slate-50 border border-slate-200/80 space-y-2">
                    <div class="flex items-center justify-between">
                        <span class="text-[11px] font-semibold text-slate-600">Required Key Pool</span>
                        <span id="voiceKeyPoolName" class="text-[11px] font-bold text-slate-900 font-mono">Groq</span>
                    </div>
                    <div class="flex items-center justify-between">
                        <span class="text-[11px] font-semibold text-slate-600">Active Keys Configured</span>
                        <span id="voiceKeyPoolCount" class="text-[11px] font-bold font-mono text-emerald-700"><?= $activeGroqCount ?></span>
                    </div>
                    <p id="voiceKeyPoolNote" class="text-[11px] text-slate-500 pt-1 leading-relaxed">
                        Uses your active Groq API key(s) from the AI Provider Keys pool.
                    </p>
                </div>

                <div class="flex flex-col gap-2">
                    <button type="button"
                            id="btnAddVoiceProviderKey"
                            onclick="openVoiceKeyModal()"
                            class="w-full inline-flex items-center justify-center gap-1.5 px-3.5 py-2 text-xs font-bold text-white bg-slate-900 hover:bg-slate-800 rounded-lg shadow-subtle transition-all cursor-pointer">
                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 4v16m8-8H4"/></svg>
                        <span id="btnAddVoiceProviderKeyLabel">Add Groq API Key</span>
                    </button>
                    <button type="button"
                            onclick="switchMainTab('ai')"
                            class="w-full inline-flex items-center justify-center gap-1.5 px-3.5 py-2 text-xs font-semibold text-slate-700 bg-white hover:bg-slate-50 border border-slate-200 rounded-lg transition-all cursor-pointer">
                        <span>Manage All Keys in AI Keys Tab</span>
                    </button>
                </div>
            </div>
        </div>
    </div>

<!-- ================= MODALS ================= -->

<!-- 1. Add / Edit AI Key Modal -->
<div id="aiKeyModal" class="fixed inset-0 z-50 hidden bg-slate-900/50 backdrop-blur-xs flex items-center justify-center p-3 sm:p-4">
    <div class="cred-modal-card bg-white rounded-xl sm:rounded-2xl border border-slate-200 shadow-2xl max-w-md w-full overflow-hidden max-h-[92dvh] flex flex-col">
        <div class="flex items-center justify-between px-4 sm:px-5 py-3.5 border-b border-slate-100 shrink-0">
            <h3 id="modalKeyTitle" class="text-[13px] sm:text-[14px] font-bold text-slate-900 tracking-tight">Add AI Key</h3>
            <button type="button" onclick="closeAiKeyModal()" class="w-8 h-8 rounded-lg text-slate-400 hover:text-slate-600 hover:bg-slate-100 flex items-center justify-center transition-colors cursor-pointer" aria-label="Close">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>

        <form id="aiKeyForm" onsubmit="handleSaveAiKey(event)" autocomplete="off" class="p-4 sm:p-5 space-y-3.5 overflow-y-auto flex-1">
            <input type="hidden" id="keyRecordId" name="id" value="">
            <input type="hidden" id="keyProvider" name="provider" value="gemini">

            <div>
                <label class="block text-[11px] font-semibold text-slate-700 mb-1.5">Provider</label>
                <div class="grid grid-cols-3 gap-1.5 p-1 bg-slate-100 rounded-lg border border-slate-200/80">
                    <button type="button" data-prov="gemini" onclick="selectAiProvider('gemini')" class="ai-prov-pill px-2.5 py-1.5 rounded-md text-[11px] font-bold bg-white text-slate-900 shadow-xs transition-all cursor-pointer">Gemini</button>
                    <button type="button" data-prov="groq" onclick="selectAiProvider('groq')" class="ai-prov-pill px-2.5 py-1.5 rounded-md text-[11px] font-medium text-slate-600 hover:text-slate-900 transition-all cursor-pointer">Groq</button>
                    <button type="button" data-prov="custom" onclick="selectAiProvider('custom')" class="ai-prov-pill px-2.5 py-1.5 rounded-md text-[11px] font-medium text-slate-600 hover:text-slate-900 transition-all cursor-pointer">Custom API</button>
                </div>
            </div>

            <div id="endpointContainer" class="hidden">
                <div class="flex items-center justify-between mb-1">
                    <label class="block text-[11px] font-semibold text-slate-700">Base URL</label>
                    <span class="text-[10px] text-slate-400 font-mono">OpenAI compatible</span>
                </div>
                <input type="text" id="keyEndpoint" name="endpoint" autocomplete="off" data-lpignore="true" placeholder="https://api.openai.com/v1" class="w-full text-[12px] placeholder:text-[11px] placeholder:text-slate-400 rounded-lg border border-slate-200 px-3 py-2 bg-white font-mono text-slate-900 focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500">
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <div class="sm:col-span-2">
                    <label class="block text-[11px] font-semibold text-slate-700 mb-1">Label</label>
                    <input type="text" id="keyLabel" name="label" required autocomplete="off" data-lpignore="true" data-1p-ignore="true" placeholder="Primary Flash Key" class="w-full text-[12px] placeholder:text-[11px] placeholder:text-slate-400 rounded-lg border border-slate-200 px-3 py-2 bg-white text-slate-900 focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500">
                </div>
                <div>
                    <label class="block text-[11px] font-semibold text-slate-700 mb-1">Priority</label>
                    <input type="number" id="keyPriority" name="priority" value="1" min="1" max="99" autocomplete="off" class="w-full text-[12px] rounded-lg border border-slate-200 px-3 py-2 bg-white font-mono tabular-nums text-slate-900 focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500">
                </div>
            </div>

            <div>
                <div class="flex items-center justify-between mb-1">
                    <label class="block text-[11px] font-semibold text-slate-700">API Key</label>
                    <span id="keyOptionalNotice" class="text-[10px] text-slate-400 hidden">(Unchanged if blank)</span>
                </div>
                <div class="relative">
                    <input type="text" id="keyString" name="api_key" autocomplete="off" data-lpignore="true" data-1p-ignore="true" data-bwignore="true" placeholder="AIzaSy... or gsk_..." class="secret-mask w-full text-[12px] placeholder:text-[11px] placeholder:text-slate-400 rounded-lg border border-slate-200 px-3 py-2 pr-9 bg-white font-mono text-slate-900 focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500">
                    <button type="button" onclick="togglePasswordVisibility('keyString')" class="absolute right-2.5 top-2.5 text-slate-400 hover:text-slate-700 cursor-pointer" aria-label="Toggle visibility">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                    </button>
                </div>
            </div>

            <div>
                <div class="flex items-center justify-between mb-1">
                    <label class="block text-[11px] font-semibold text-slate-700">Model</label>
                    <span class="text-[10px] text-slate-400 font-mono">Optional</span>
                </div>
                <input type="text" id="keyModel" name="model" list="modelSuggestions" autocomplete="off" data-lpignore="true" placeholder="Backend default" class="w-full text-[12px] placeholder:text-[11px] placeholder:text-slate-400 rounded-lg border border-slate-200 px-3 py-2 bg-white font-mono text-slate-900 focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500">
                <datalist id="modelSuggestions">
                    <option value="gemini-2.5-flash">
                    <option value="gemini-2.5-pro">
                    <option value="gemini-3.5-flash">
                    <option value="openai/gpt-oss-120b">
                    <option value="llama-3.3-70b-versatile">
                    <option value="gpt-4o">
                    <option value="gpt-4o-mini">
                    <option value="deepseek-chat">
                    <option value="deepseek-reasoner">
                </datalist>
            </div>

            <div class="pt-1">
                <button type="button" onclick="testModalAiKey()" id="btnModalTestAi" class="w-full inline-flex items-center justify-center gap-1.5 px-3 py-2 rounded-lg text-[12px] font-semibold bg-slate-50 hover:bg-slate-100 text-slate-700 border border-slate-200 transition-colors cursor-pointer">
                    <svg class="w-3.5 h-3.5 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
                    <span>Test Connection</span>
                </button>
            </div>

            <div id="modalAiTestResult" class="hidden p-2.5 rounded-lg text-[11px] font-mono leading-relaxed"></div>

            <div class="flex flex-col-reverse sm:flex-row items-stretch sm:items-center justify-end gap-2 pt-3 border-t border-slate-100">
                <button type="button" onclick="closeAiKeyModal()" class="px-3.5 py-2 rounded-lg text-[12px] font-semibold text-slate-600 hover:bg-slate-100 transition-colors cursor-pointer text-center">Cancel</button>
                <button type="submit" id="btnSaveAiKey" class="px-4 py-2 rounded-lg text-[12px] font-bold bg-emerald-600 hover:bg-emerald-700 text-white shadow-subtle transition-all active:scale-[0.98] cursor-pointer">Save Key</button>
            </div>
        </form>
    </div>
</div>

<!-- 2. Add / Edit SMTP Modal -->
<div id="smtpModal" class="fixed inset-0 z-50 hidden bg-slate-900/50 backdrop-blur-xs flex items-center justify-center p-3 sm:p-4">
    <div class="cred-modal-card bg-white rounded-xl sm:rounded-2xl border border-slate-200 shadow-2xl max-w-lg w-full overflow-hidden max-h-[92dvh] flex flex-col">
        <div class="flex items-center justify-between px-4 sm:px-5 py-3.5 border-b border-slate-100 shrink-0">
            <h3 id="modalSmtpTitle" class="text-[13px] sm:text-[14px] font-bold text-slate-900 tracking-tight">Configure SMTP Relay</h3>
            <button type="button" onclick="closeSmtpModal()" class="w-8 h-8 rounded-lg text-slate-400 hover:text-slate-600 hover:bg-slate-100 flex items-center justify-center transition-colors cursor-pointer" aria-label="Close">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>

        <form id="smtpForm" onsubmit="handleSaveSmtp(event)" autocomplete="off" class="p-4 sm:p-5 space-y-3.5 overflow-y-auto flex-1">
            <input type="hidden" id="smtpRecordId" name="id" value="">
            <input type="hidden" id="emailTransport" name="transport" value="smtp">

            <!-- Transport Switcher: SMTP vs Email API (cURL) -->
            <div class="grid grid-cols-2 gap-2 p-1 rounded-lg bg-slate-100 border border-slate-200">
                <button type="button" id="btnTransportSmtp" onclick="switchEmailTransport('smtp')" class="py-1.5 text-xs font-semibold rounded-md bg-white text-slate-900 shadow-2xs transition-all cursor-pointer">
                    SMTP Server
                </button>
                <button type="button" id="btnTransportHttpApi" onclick="switchEmailTransport('http_api')" class="py-1.5 text-xs font-semibold rounded-md text-slate-600 hover:text-slate-900 transition-all cursor-pointer">
                    Email API (cURL)
                </button>
            </div>

            <div>
                <label class="block text-[11px] font-semibold text-slate-700 mb-1">Label</label>
                <input type="text" id="smtpLabel" name="label" required autocomplete="off" data-lpignore="true" placeholder="e.g. Google Workspace or Resend API" class="w-full text-[12px] placeholder:text-[11px] placeholder:text-slate-400 rounded-lg border border-slate-200 px-3 py-2 bg-white text-slate-900 focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500">
            </div>

            <!-- SMTP Fields -->
            <div id="emailSmtpFields" class="space-y-3.5">
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    <div class="sm:col-span-2">
                        <label class="block text-[11px] font-semibold text-slate-700 mb-1">Host</label>
                        <input type="text" id="smtpHost" name="host" required autocomplete="off" data-lpignore="true" placeholder="smtp.gmail.com" class="w-full text-[12px] placeholder:text-[11px] placeholder:text-slate-400 rounded-lg border border-slate-200 px-3 py-2 bg-white font-mono text-slate-900 focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500">
                    </div>
                    <div>
                        <label class="block text-[11px] font-semibold text-slate-700 mb-1">Port</label>
                        <input type="number" id="smtpPort" name="port" value="587" required autocomplete="off" class="w-full text-[12px] rounded-lg border border-slate-200 px-3 py-2 bg-white font-mono tabular-nums text-slate-900 focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500">
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-[11px] font-semibold text-slate-700 mb-1">Encryption</label>
                        <select id="smtpEncryption" name="encryption" class="w-full text-[12px] rounded-lg border border-slate-200 px-3 py-2 bg-white text-slate-900 focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500 cursor-pointer">
                            <option value="tls">TLS (587)</option>
                            <option value="ssl">SSL (465)</option>
                            <option value="none">None (25)</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-[11px] font-semibold text-slate-700 mb-1">Priority</label>
                        <input type="number" id="smtpPriority" name="priority" value="1" min="1" max="99" autocomplete="off" class="w-full text-[12px] rounded-lg border border-slate-200 px-3 py-2 bg-white font-mono tabular-nums text-slate-900 focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500">
                    </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="block text-[11px] font-semibold text-slate-700 mb-1">Username</label>
                        <input type="text" id="smtpUsername" name="username" required autocomplete="off" data-lpignore="true" placeholder="user@domain.com" class="w-full text-[12px] placeholder:text-[11px] placeholder:text-slate-400 rounded-lg border border-slate-200 px-3 py-2 bg-white text-slate-900 focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500">
                    </div>
                    <div>
                        <div class="flex items-center justify-between mb-1">
                            <label class="block text-[11px] font-semibold text-slate-700">Password</label>
                            <span id="smtpOptionalNotice" class="text-[10px] text-slate-400 hidden">(Unchanged)</span>
                        </div>
                        <div class="relative">
                            <input type="text" id="smtpPassword" name="password" autocomplete="off" data-lpignore="true" data-1p-ignore="true" data-bwignore="true" placeholder="App password" class="secret-mask w-full text-[12px] placeholder:text-[11px] placeholder:text-slate-400 rounded-lg border border-slate-200 px-3 py-2 pr-9 bg-white font-mono text-slate-900 focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500">
                            <button type="button" onclick="togglePasswordVisibility('smtpPassword')" class="absolute right-2.5 top-2.5 text-slate-400 hover:text-slate-700 cursor-pointer" aria-label="Toggle visibility">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- HTTP Email API (cURL) Fields -->
            <div id="emailHttpApiFields" class="hidden space-y-3">
                <div class="p-3 rounded-lg bg-slate-50 border border-slate-200 space-y-2">
                    <div class="flex items-center justify-between">
                        <label class="text-[11px] font-semibold text-slate-700">Paste Provider cURL (Resend, Brevo, SendGrid, etc.)</label>
                        <button type="button" id="btnParseEmailCurl" onclick="parseEmailCurl()" class="px-2.5 py-1 rounded text-[11px] font-semibold bg-slate-900 hover:bg-slate-800 text-white transition-colors cursor-pointer">
                            Parse cURL
                        </button>
                    </div>
                    <textarea id="emailCurlInput" rows="3" autocomplete="off" placeholder="curl -X POST https://api.resend.com/emails -H 'Authorization: Bearer re_...' -d '{...}'" class="w-full text-[11px] font-mono rounded-md border border-slate-300 px-2.5 py-1.5 bg-white text-slate-800 resize-y"></textarea>
                </div>

                <div>
                    <label class="block text-[11px] font-semibold text-slate-700 mb-1">Endpoint URL (HTTPS)</label>
                    <input type="url" id="emailHttpUrl" autocomplete="off" data-lpignore="true" placeholder="https://api.resend.com/emails" class="w-full text-[12px] font-mono rounded-lg border border-slate-200 px-3 py-2 bg-white text-slate-900">
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
                    <div class="sm:col-span-1">
                        <label class="block text-[11px] font-semibold text-slate-700 mb-1">Auth Header</label>
                        <input type="text" id="emailHttpAuthName" value="Authorization" autocomplete="off" class="w-full text-[12px] font-mono rounded-lg border border-slate-200 px-3 py-2 bg-white text-slate-900">
                    </div>
                    <div class="sm:col-span-2">
                        <label class="block text-[11px] font-semibold text-slate-700 mb-1">API Key / Header Value</label>
                        <input type="text" id="emailHttpAuthValue" autocomplete="off" data-lpignore="true" data-1p-ignore="true" data-bwignore="true" placeholder="Bearer re_... or xkeysib-..." class="secret-mask w-full text-[12px] font-mono rounded-lg border border-slate-200 px-3 py-2 bg-white text-slate-900">
                    </div>
                </div>

                <div>
                    <label class="block text-[11px] font-semibold text-slate-700 mb-1">JSON Body Template <span class="text-slate-400 font-normal">({from}, {to}, {subject}, {text}, {html})</span></label>
                    <textarea id="emailHttpBodyTemplate" rows="3" autocomplete="off" placeholder='{"from":"{from}","to":"{to}","subject":"{subject}","text":"{text}"}' class="w-full text-[11px] font-mono rounded-lg border border-slate-200 px-3 py-2 bg-white text-slate-900 resize-y"></textarea>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block text-[11px] font-semibold text-slate-700 mb-1">From Email</label>
                    <input type="email" id="smtpFromEmail" name="from_email" required autocomplete="off" data-lpignore="true" placeholder="noreply@domain.com" class="w-full text-[12px] placeholder:text-[11px] placeholder:text-slate-400 rounded-lg border border-slate-200 px-3 py-2 bg-white text-slate-900 focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500">
                </div>
                <div>
                    <label class="block text-[11px] font-semibold text-slate-700 mb-1">From Name</label>
                    <input type="text" id="smtpFromName" name="from_name" autocomplete="off" data-lpignore="true" value="<?= e($aiSettings['owner_name'] ?? 'AI Assistant') ?>" class="w-full text-[12px] rounded-lg border border-slate-200 px-3 py-2 bg-white text-slate-900 focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500">
                </div>
            </div>

            <div class="pt-1">
                <button type="button" onclick="testModalSmtpConn()" id="btnModalTestSmtp" class="w-full inline-flex items-center justify-center gap-1.5 px-3 py-2 rounded-lg text-[12px] font-semibold bg-slate-50 hover:bg-slate-100 text-slate-700 border border-slate-200 transition-colors cursor-pointer">
                    <svg class="w-3.5 h-3.5 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
                    <span>Test Connection</span>
                </button>
            </div>

            <div id="modalSmtpTestResult" class="hidden p-2.5 rounded-lg text-[11px] font-mono leading-relaxed"></div>

            <div class="flex flex-col-reverse sm:flex-row items-stretch sm:items-center justify-end gap-2 pt-3 border-t border-slate-100">
                <button type="button" onclick="closeSmtpModal()" class="px-3.5 py-2 rounded-lg text-[12px] font-semibold text-slate-600 hover:bg-slate-100 transition-colors cursor-pointer text-center">Cancel</button>
                <button type="submit" id="btnSaveSmtp" class="px-4 py-2 rounded-lg text-[12px] font-bold bg-emerald-600 hover:bg-emerald-700 text-white shadow-subtle transition-all active:scale-[0.98] cursor-pointer">Save Email</button>
            </div>
        </form>
    </div>
</div>

<!-- 3. Send Live Test Email Modal -->
<div id="sendTestEmailModal" class="fixed inset-0 z-50 hidden bg-slate-900/50 backdrop-blur-xs flex items-center justify-center p-3 sm:p-4">
    <div class="cred-modal-card bg-white rounded-xl sm:rounded-2xl border border-slate-200 shadow-2xl max-w-md w-full overflow-hidden">
        <div class="flex items-center justify-between px-4 sm:px-5 py-3.5 border-b border-slate-100">
            <h3 class="text-[13px] sm:text-[14px] font-bold text-slate-900 tracking-tight">Send Test Email</h3>
            <button type="button" onclick="closeSendTestEmailModal()" class="w-8 h-8 rounded-lg text-slate-400 hover:text-slate-600 hover:bg-slate-100 flex items-center justify-center transition-colors cursor-pointer" aria-label="Close">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>
        <form id="sendTestEmailForm" onsubmit="handleSendRealTestEmail(event)" autocomplete="off" class="p-4 sm:p-5 space-y-3.5">
            <input type="hidden" id="sendTestSmtpId" value="">
            <div>
                <label class="block text-[11px] font-semibold text-slate-700 mb-1">Recipient Email</label>
                <input type="email" id="testEmailRecipient" required autocomplete="off" data-lpignore="true" placeholder="recipient@domain.com" class="w-full text-[12px] placeholder:text-[11px] placeholder:text-slate-400 rounded-lg border border-slate-200 px-3 py-2 bg-white text-slate-900 focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500">
            </div>
            <div id="sendTestEmailResult" class="hidden p-2.5 rounded-lg text-[11px] font-mono leading-relaxed"></div>
            <div class="flex flex-col-reverse sm:flex-row items-stretch sm:items-center justify-end gap-2 pt-3 border-t border-slate-100">
                <button type="button" onclick="closeSendTestEmailModal()" class="px-3.5 py-2 rounded-lg text-[12px] font-semibold text-slate-600 hover:bg-slate-100 transition-colors cursor-pointer text-center">Cancel</button>
                <button type="submit" id="btnSubmitSendTestEmail" class="px-4 py-2 rounded-lg text-[12px] font-bold bg-emerald-600 hover:bg-emerald-700 text-white shadow-subtle transition-all active:scale-[0.98] cursor-pointer">Send Test</button>
            </div>
        </form>
    </div>
</div>

<!-- 4. In-Page Delete Confirmation Modal -->
<div id="credConfirmModal" class="fixed inset-0 z-50 hidden bg-slate-900/50 backdrop-blur-xs flex items-center justify-center p-3 sm:p-4">
    <div class="cred-modal-card bg-white rounded-xl sm:rounded-2xl border border-slate-200 shadow-2xl max-w-sm w-full overflow-hidden">
        <div class="p-4 sm:p-5 space-y-3">
            <div class="flex items-start gap-3">
                <div class="w-9 h-9 rounded-lg bg-rose-50 border border-rose-200 flex items-center justify-center shrink-0 text-rose-600">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                </div>
                <div class="min-w-0">
                    <h3 class="text-[13px] font-bold text-slate-900">Confirm Removal</h3>
                    <p id="credConfirmMessage" class="text-[12px] text-slate-600 mt-1 leading-relaxed"></p>
                </div>
            </div>
            <div class="flex items-center justify-end gap-2 pt-2 border-t border-slate-100">
                <button type="button" id="credConfirmCancel" class="px-3.5 py-1.5 rounded-lg text-[12px] font-semibold text-slate-600 hover:bg-slate-100 transition-colors cursor-pointer">Cancel</button>
                <button type="button" id="credConfirmOk" class="px-3.5 py-1.5 rounded-lg text-[12px] font-bold bg-rose-600 hover:bg-rose-700 text-white shadow-subtle transition-all active:scale-[0.98] cursor-pointer">Delete</button>
            </div>
        </div>
    </div>
</div>

<style>
@keyframes wgCredFadeSlide {
    from { opacity: 0; transform: translateY(4px) scale(0.995); }
    to { opacity: 1; transform: translateY(0) scale(1); }
}
.wg-panel-enter {
    animation: wgCredFadeSlide 180ms cubic-bezier(0.16, 1, 0.3, 1);
}
.cred-modal-card {
    animation: wgCredFadeSlide 180ms cubic-bezier(0.16, 1, 0.3, 1);
}
</style>

<!-- ================= JAVASCRIPT CONTROLLERS ================= -->
<script>
    window.AiCredentialsConfig = {
        defaultModels: {
            gemini: <?= json_encode($aiSettings['gemini_model'] ?? 'gemini-3.5-flash') ?>,
            groq: <?= json_encode($aiSettings['groq_model'] ?? 'openai/gpt-oss-120b') ?>,
            custom: <?= json_encode($aiSettings['custom_model'] ?? ($aiSettings['openrouter_model'] ?? 'gpt-4o')) ?>
        },
        customEndpoint: <?= json_encode((string) ($aiSettings['custom_endpoint'] ?? 'https://api.openai.com/v1')) ?>,
        defaultFromName: <?= json_encode(($aiSettings['owner_name'] ?? 'AI Assistant') . ' Assistant') ?>,
        hasPassword: <?= !empty($hasPassword) ? 'true' : 'false' ?>,
        isTotpEnabled: <?= !empty($isTotpEnabled) ? 'true' : 'false' ?>,
        voiceKeyCounts: {
            groq: <?= $activeGroqCount ?>,
            gemini: <?= $activeGeminiCount ?>,
            custom: <?= $activeCustomCount ?>
        },
        urls: {
            saveAiKey: <?= json_encode(base_url('api/credentials/save-ai-key.php')) ?>,
            reorderAiKeys: <?= json_encode(base_url('api/credentials/reorder-ai-keys.php')) ?>,
            revealCredential: <?= json_encode(base_url('api/credentials/reveal.php')) ?>,
            testAiKey: <?= json_encode(base_url('api/credentials/test-ai-key.php')) ?>,
            toggleAiKey: <?= json_encode(base_url('api/credentials/toggle-ai-key.php')) ?>,
            deleteAiKey: <?= json_encode(base_url('api/credentials/delete-ai-key.php')) ?>,
            saveVoiceStt: <?= json_encode(base_url('api/credentials/save-voice-stt.php')) ?>,
            saveSmtp: <?= json_encode(base_url('api/credentials/save-smtp.php')) ?>,
            reorderSmtp: <?= json_encode(base_url('api/credentials/reorder-smtp.php')) ?>,
            parseEmailCurl: <?= json_encode(base_url('api/credentials/parse-email-curl.php')) ?>,
            testSmtp: <?= json_encode(base_url('api/credentials/test-smtp.php')) ?>,
            toggleSmtp: <?= json_encode(base_url('api/credentials/toggle-smtp.php')) ?>,
            deleteSmtp: <?= json_encode(base_url('api/credentials/delete-smtp.php')) ?>
        }
    };
</script>
<script src="<?= e(base_url('assets/pages/ai-credentials.js')) ?>?v=<?= @filemtime(dirname(__DIR__, 3) . '/public/assets/pages/ai-credentials.js') ?: 1 ?>"></script>
