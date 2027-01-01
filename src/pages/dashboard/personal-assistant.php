<?php
declare(strict_types=1);

$providerNames = [
    'gemini' => 'Google Gemini',
    'groq'   => 'Groq Cloud',
    'custom' => 'Custom API (OpenAI Compatible)',
];

$toolsCount = (int) ($toolsCount ?? 0);
$deviceConnected = (bool) ($deviceConnected ?? false);
$devicePhone = (string) ($devicePhone ?? '');
$adminPhones = (string) ($adminPhones ?? '');
$ownerName = (string) ($ownerName ?? '');
$personalPersona = (string) ($personalPersona ?? '');
$personalInternalPrompt = (string) ($personalInternalPrompt ?? '');
$screeningPolicy = (string) ($screeningPolicy ?? '');
$activeToolsList = (array) ($activeToolsList ?? []);
$aiSettings = (array) ($aiSettings ?? []);
$temperature = (float) ($aiSettings['temperature'] ?? 0.40);
$maxTokens = (int) ($aiSettings['max_tokens'] ?? 500);
$isAssistantEnabled = !empty($aiSettings['enabled']);
$currentProvider = (string) ($aiSettings['provider_priority'] ?? 'gemini');
?>

<style>
    @keyframes paFadeSlideIn {
        from {
            opacity: 0;
            transform: translateY(6px);
        }
        to {
            opacity: 1;
            transform: translateY(0);
        }
    }
    .pa-mount {
        animation: paFadeSlideIn 260ms cubic-bezier(0.16, 1, 0.3, 1) both;
    }
    .pa-delay-1 { animation-delay: 40ms; }
    .pa-delay-2 { animation-delay: 80ms; }
    .pa-delay-3 { animation-delay: 120ms; }
    .pa-panel-enter {
        animation: paFadeSlideIn 180ms cubic-bezier(0.16, 1, 0.3, 1) both;
    }
    .pa-card {
        transition: border-color 180ms cubic-bezier(0.16, 1, 0.3, 1),
                    box-shadow 180ms cubic-bezier(0.16, 1, 0.3, 1);
    }
    .pa-card:hover {
        border-color: rgba(148, 163, 184, 0.45);
        box-shadow: 0 0 0 1px rgba(15, 23, 42, 0.05), 0 6px 18px -4px rgba(15, 23, 42, 0.06);
    }
    @media (prefers-reduced-motion: reduce) {
        .pa-mount, .pa-panel-enter {
            animation: none !important;
        }
        .pa-card {
            transition: none !important;
        }
    }
</style>

<div class="space-y-5 mb-8">
    <!-- Page Header -->
    <div class="pa-mount flex flex-col sm:flex-row sm:items-center justify-between gap-3">
        <div class="flex flex-wrap items-center gap-2.5">
            <h1 class="text-xl sm:text-2xl font-bold text-slate-900 tracking-tight">Personal Assistant</h1>
            <?php if ($deviceConnected): ?>
                <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-meta font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200/80">
                    <span class="relative flex h-2 w-2">
                        <span class="motion-safe:animate-ping absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-75"></span>
                        <span class="relative inline-flex rounded-full h-2 w-2 bg-emerald-500"></span>
                    </span>
                    WhatsApp Linked<?= $devicePhone !== '' ? ' (' . e($devicePhone) . ')' : '' ?>
                </span>
            <?php else: ?>
                <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-meta font-semibold bg-amber-50 text-amber-700 border border-amber-200/80">
                    <span class="w-1.5 h-1.5 rounded-full bg-amber-500"></span>
                    WhatsApp Unpaired
                </span>
            <?php endif; ?>
        </div>

        <div class="flex flex-wrap items-center gap-2 shrink-0">
            <a href="<?= e(base_url('index.php?page=tools')) ?>" class="inline-flex items-center gap-1.5 px-3 py-2 text-xs font-semibold text-slate-700 bg-white hover:bg-slate-50 border border-slate-200 rounded-lg shadow-subtle transition duration-150 active:scale-[0.98] touch-manipulation">
                <svg class="w-3.5 h-3.5 text-slate-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14.7 6.3a4 4 0 0 0-5.6 5.6l-6.5 6.5a2 2 0 0 0 2.8 2.8l6.5-6.5a4 4 0 0 0 5.6-5.6l-3 3-3-3z"/></svg>
                <span>Tools (<?= $toolsCount ?>)</span>
            </a>
            <a href="#paExclusionsHeading" class="inline-flex items-center gap-1.5 px-3 py-2 text-xs font-semibold text-slate-700 bg-white hover:bg-slate-50 border border-slate-200 rounded-lg">Excluded numbers</a>
            <button type="button" id="paSaveBtn" onclick="document.getElementById('personalAgentForm').requestSubmit()" class="inline-flex items-center gap-1.5 px-4 py-2 text-xs font-bold text-white bg-emerald-700 hover:bg-emerald-800 rounded-lg shadow-subtle transition duration-150 active:scale-[0.98] cursor-pointer touch-manipulation">
                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                <span>Save</span>
                <kbd class="hidden md:inline-block ml-1 px-1.5 py-0.5 text-[9px] font-mono text-emerald-100 bg-emerald-700/70 rounded border border-emerald-500/40">Ctrl+S</kbd>
            </button>
        </div>
    </div>

    <!-- Main Settings Form -->
    <form id="personalAgentForm" method="post" action="<?= e(base_url('index.php?page=ai-agent-save')) ?>" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="agent_mode" value="personal">

        <div class="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">
            <!-- LEFT COLUMN -->
            <div class="lg:col-span-5 min-w-0 space-y-4">
                <!-- Status & Profile -->
                <div class="pa-mount pa-delay-1 pa-card bg-white rounded-xl border border-slate-200/80 shadow-card p-4 sm:p-5 space-y-4">
                    <div class="flex items-center justify-between pb-3 border-b border-slate-100">
                        <div class="flex items-center gap-2.5">
                            <span id="paStatusIndicator" class="w-2 h-2 rounded-full transition-colors duration-200 <?= $isAssistantEnabled ? 'bg-emerald-500' : 'bg-slate-300' ?>"></span>
                            <div>
                                <h2 class="text-body-sm font-bold text-slate-900">Assistant Status</h2>
                                <span id="paStatusText" class="text-meta font-medium transition-colors duration-200 <?= $isAssistantEnabled ? 'text-emerald-700' : 'text-slate-500' ?>">
                                    <?= $isAssistantEnabled ? 'Active' : 'Paused' ?>
                                </span>
                            </div>
                        </div>
                        <label class="relative inline-flex items-center cursor-pointer">
                            <input type="checkbox" id="paEnabledToggle" name="enabled" value="1" <?= $isAssistantEnabled ? 'checked' : '' ?> onchange="syncAssistantToggleState(this.checked)" class="sr-only peer">
                            <div class="w-9 h-5 bg-slate-200 peer-focus:outline-none peer-focus:ring-2 peer-focus:ring-emerald-500/25 rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-slate-300 after:border after:rounded-full after:h-4 after:w-4 after:transition after:duration-200 peer-checked:bg-emerald-700"></div>
                        </label>
                    </div>

                    <div class="space-y-3">
                        <div>
                            <label for="ownerNameInput" class="block text-meta font-semibold text-slate-700 mb-1">Owner Name</label>
                            <input type="text"
                                   id="ownerNameInput"
                                   name="owner_name"
                                   value="<?= e($ownerName) ?>"
                                   autocomplete="off"
                                   data-lpignore="true"
                                   data-1p-ignore="true"
                                   placeholder="Owner Name"
                                   oninput="updateCompiledPreview()"
                                   class="w-full text-xs placeholder:text-meta placeholder:text-slate-500 rounded-lg border border-slate-200 bg-white p-2.5 focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500 transition-colors duration-150">
                        </div>

                        <div>
                            <div class="flex items-center justify-between mb-1">
                                <label class="block text-meta font-semibold text-slate-700">Admin WhatsApp Numbers</label>
                                <span class="text-meta text-slate-500">Tool access</span>
                            </div>
                            <input type="text"
                                   name="admin_phones"
                                   value="<?= e($adminPhones) ?>"
                                   autocomplete="off"
                                   data-lpignore="true"
                                   data-1p-ignore="true"
                                   placeholder="919876543210, 14155552671"
                                   class="w-full text-xs placeholder:text-meta placeholder:text-slate-500 font-mono rounded-lg border border-slate-200 bg-white p-2.5 focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500 transition-colors duration-150">
                        </div>
                    </div>
                </div>

                <!-- Guest Screening Policy -->
                <div class="pa-mount pa-delay-2 pa-card bg-white rounded-xl border border-slate-200/80 shadow-card p-4 sm:p-5 space-y-2">
                    <div class="flex items-center justify-between">
                        <h2 class="text-body-sm font-bold text-slate-900">Guest Screening Policy</h2>
                        <span class="text-meta text-slate-500">Non-admin senders</span>
                    </div>
                    <textarea name="screening_policy"
                              id="screeningPolicyInput"
                              rows="2"
                              oninput="updateCompiledPreview()"
                              placeholder="How to reply to unknown or non-admin numbers..."
                              class="w-full text-xs placeholder:text-meta placeholder:text-slate-500 rounded-lg border border-slate-200 bg-white p-2.5 focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500 transition-colors duration-150 leading-relaxed"><?= e($screeningPolicy) ?></textarea>
                </div>

                <!-- Model Settings -->
                <div class="pa-mount pa-delay-3 pa-card bg-white rounded-xl border border-slate-200/80 shadow-card p-4 sm:p-5 space-y-3.5">
                    <div class="flex items-center justify-between pb-2.5 border-b border-slate-100">
                        <h2 class="text-body-sm font-bold text-slate-900">Model Settings</h2>
                        <a href="<?= e(base_url('index.php?page=ai-credentials')) ?>" class="text-meta font-semibold text-emerald-700 hover:text-emerald-800 transition-colors">
                            AI Keys &rarr;
                        </a>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block text-meta font-semibold text-slate-700 mb-1">Provider</label>
                            <select name="provider_priority" class="w-full text-xs font-medium rounded-lg border border-slate-200 bg-white p-2 focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500 transition-colors duration-150">
                                <?php foreach ($providerNames as $pk => $pv): ?>
                                    <option value="<?= $pk ?>" <?= $currentProvider === $pk ? 'selected' : '' ?>><?= $pv ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label class="block text-meta font-semibold text-slate-700 mb-1">Max Tokens</label>
                            <input type="number"
                                   name="max_tokens"
                                   value="<?= e((string) $maxTokens) ?>"
                                   min="100"
                                   max="2000"
                                   step="50"
                                   autocomplete="off"
                                   class="w-full text-xs font-mono tabular-nums rounded-lg border border-slate-200 bg-white p-2 focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500 transition-colors duration-150">
                        </div>
                    </div>

                    <div class="pt-1">
                        <div class="flex items-center justify-between text-meta font-semibold text-slate-700 mb-1.5">
                            <span>Temperature</span>
                            <div class="flex items-center gap-1.5">
                                <span id="tempModeLabel" class="text-meta font-medium px-1.5 py-0.5 rounded bg-slate-100 text-slate-600 transition-colors duration-150">
                                    <?= $temperature <= 0.25 ? 'Focused' : ($temperature <= 0.65 ? 'Balanced' : 'Creative') ?>
                                </span>
                                <span id="tempValueDisplay" class="font-mono tabular-nums text-emerald-700"><?= number_format($temperature, 2) ?></span>
                            </div>
                        </div>
                        <input type="range"
                               name="temperature"
                               id="tempRangeInput"
                               min="0.0"
                               max="1.0"
                               step="0.05"
                               value="<?= e((string) $temperature) ?>"
                               oninput="syncTemperatureDisplay(this.value)"
                               class="w-full accent-emerald-600 cursor-pointer">
                        <div class="flex items-center justify-between text-meta text-slate-500 mt-1">
                            <span>0.0 Focused</span>
                            <span>0.5 Balanced</span>
                            <span>1.0 Creative</span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- RIGHT COLUMN: Instructions & Rules -->
            <div class="lg:col-span-7 min-w-0 pa-mount pa-delay-1">
                <div class="pa-card bg-white rounded-xl border border-slate-200/80 shadow-card overflow-hidden">
                    <!-- Tab Header -->
                    <div class="p-3 sm:px-4 bg-slate-50/70 border-b border-slate-200/80 flex flex-wrap items-center justify-between gap-2.5">
                        <div class="inline-flex max-w-full overflow-x-auto p-1 bg-slate-200/70 rounded-lg text-meta sm:text-xs font-semibold" role="tablist">
                            <button type="button"
                                    id="tabBtnPersona"
                                    onclick="switchStudioTab('persona')"
                                    class="studio-tab-btn active px-3 py-1.5 rounded-md transition-colors duration-150 cursor-pointer bg-white text-slate-900 shadow-sm font-bold whitespace-nowrap"
                                    role="tab"
                                    aria-selected="true">
                                Instructions
                            </button>
                            <button type="button"
                                    id="tabBtnProtocol"
                                    onclick="switchStudioTab('protocol')"
                                    class="studio-tab-btn px-3 py-1.5 rounded-md transition-colors duration-150 cursor-pointer text-slate-600 hover:text-slate-900 font-medium whitespace-nowrap"
                                    role="tab"
                                    aria-selected="false">
                                System Rules
                            </button>
                            <button type="button"
                                    id="tabBtnPreview"
                                    onclick="switchStudioTab('preview')"
                                    class="studio-tab-btn px-3 py-1.5 rounded-md transition-colors duration-150 cursor-pointer text-slate-600 hover:text-slate-900 font-medium whitespace-nowrap"
                                    role="tab"
                                    aria-selected="false">
                                Preview
                            </button>
                        </div>

                        <div id="tabActionContainer" class="flex items-center gap-2">
                            <div id="protocolResetBar" class="hidden">
                                <button type="button" onclick="resetPersonalInternal()" class="text-meta font-semibold text-slate-500 hover:text-emerald-700 transition-colors duration-150 cursor-pointer">
                                    Reset Default
                                </button>
                            </div>
                            <div id="previewCopyBar" class="hidden">
                                <button type="button" onclick="copyCompiledPrompt()" id="copyPromptBtn" class="text-meta font-semibold text-emerald-700 hover:text-emerald-900 bg-emerald-50 hover:bg-emerald-100 px-2.5 py-1 rounded-md border border-emerald-200/60 transition duration-150 active:scale-[0.97] cursor-pointer">
                                    <span id="copyPromptBtnLabel">Copy</span>
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- Tab 1: Instructions -->
                    <div id="panelPersona" class="pa-panel-enter p-4 sm:p-5 space-y-3">
                        <div class="flex items-center justify-between gap-2">
                            <h3 class="text-xs font-bold text-slate-800">Assistant Instructions</h3>
                            <span id="personaCharCount" class="text-meta font-mono tabular-nums text-slate-500">0 chars</span>
                        </div>

                        <div class="flex flex-wrap items-center gap-1.5">
                            <span class="text-meta uppercase font-bold text-slate-500 mr-1">Presets:</span>
                            <button type="button" onclick="loadPersonalPreset('chief', this)" class="pa-preset-btn px-2.5 py-1 text-meta font-semibold text-slate-700 bg-white hover:bg-emerald-50 hover:text-emerald-700 hover:border-emerald-200 border border-slate-200 rounded-md transition duration-150 active:scale-[0.97] cursor-pointer">Executive Assistant</button>
                            <button type="button" onclick="loadPersonalPreset('direct', this)" class="pa-preset-btn px-2.5 py-1 text-meta font-semibold text-slate-700 bg-white hover:bg-emerald-50 hover:text-emerald-700 hover:border-emerald-200 border border-slate-200 rounded-md transition duration-150 active:scale-[0.97] cursor-pointer">Direct &amp; Concise</button>
                            <button type="button" onclick="loadPersonalPreset('wingman', this)" class="pa-preset-btn px-2.5 py-1 text-meta font-semibold text-slate-700 bg-white hover:bg-emerald-50 hover:text-emerald-700 hover:border-emerald-200 border border-slate-200 rounded-md transition duration-150 active:scale-[0.97] cursor-pointer">Friendly</button>
                        </div>

                        <textarea id="personalPromptTextarea"
                                  name="personal_system_prompt"
                                  rows="12"
                                  oninput="updateCounts(); updateCompiledPreview();"
                                  placeholder="Describe how your assistant should talk and help you..."
                                  class="w-full text-xs placeholder:text-meta placeholder:text-slate-500 font-mono leading-relaxed rounded-xl border border-slate-200 bg-slate-50/40 p-3.5 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500 transition-colors duration-150 text-slate-800 select-text"><?= e($personalPersona) ?></textarea>
                    </div>

                    <!-- Tab 2: System Rules -->
                    <div id="panelProtocol" class="hidden pa-panel-enter p-4 sm:p-5 space-y-3">
                        <div class="flex items-center justify-between gap-2">
                            <h3 class="text-xs font-bold text-slate-800">System Rules</h3>
                            <span id="protocolCharCount" class="text-meta font-mono tabular-nums text-slate-500">0 chars</span>
                        </div>

                        <textarea id="personalInternalTextarea"
                                  name="personal_internal_prompt"
                                  rows="12"
                                  oninput="updateCounts(); updateCompiledPreview();"
                                  class="w-full text-xs font-mono leading-relaxed rounded-xl border border-slate-200 bg-slate-50/40 p-3.5 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500 transition-colors duration-150 text-slate-800 select-text"><?= e($personalInternalPrompt) ?></textarea>
                    </div>

                    <!-- Tab 3: Preview -->
                    <div id="panelPreview" class="hidden pa-panel-enter p-4 sm:p-5 space-y-3">
                        <div class="flex items-center justify-between gap-2">
                            <h3 class="text-xs font-bold text-slate-800">Compiled Prompt Preview</h3>
                            <span id="previewEstTokens" class="text-meta font-mono tabular-nums font-semibold px-2 py-0.5 rounded bg-emerald-50 text-emerald-700 border border-emerald-200/60">~0 tokens</span>
                        </div>

                        <div class="rounded-xl bg-slate-950 p-4 border border-slate-800 overflow-hidden">
                            <pre id="compiledPromptDisplay" class="font-mono text-meta text-slate-300 whitespace-pre-wrap leading-relaxed max-h-[380px] overflow-y-auto custom-scrollbar select-all"></pre>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </form>

    <section class="pa-card bg-white rounded-xl border border-slate-200/80 shadow-card p-4 sm:p-5 space-y-4" aria-labelledby="paExclusionsHeading">
        <div>
            <h2 id="paExclusionsHeading" class="text-body-sm font-bold text-slate-900">Excluded Numbers</h2>
            <p class="text-xs text-slate-500 mt-1">The personal assistant will not process or automatically reply to these direct chats. Messages still appear in your inbox; manual messages and messaging consent are unchanged. Only the account owner can remove an exclusion here.</p>
        </div>
        <?php if (!($assistantExclusionsAvailable ?? false)): ?>
            <p role="alert" class="text-xs text-amber-800">Exclusions are unavailable. Check the database migration and try again.</p>
        <?php else: ?>
            <form method="post" action="<?= e(base_url('index.php?page=personal-assistant-exclusion')) ?>" class="flex flex-col sm:flex-row gap-2 sm:items-end">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="exclusion_action" value="add">
                <div class="flex-1">
                    <label for="paExclusionPhone" class="block text-meta font-semibold text-slate-700 mb-1">WhatsApp number (including country code)</label>
                    <input type="tel" id="paExclusionPhone" name="phone" required maxlength="64" autocomplete="off" placeholder="+91 98765 43210"
                           class="w-full text-xs font-mono rounded-lg border border-slate-200 bg-white p-2.5 focus:outline-none focus:ring-2 focus:ring-emerald-500/20">
                </div>
                <button type="submit" class="px-4 py-2.5 text-xs font-semibold text-white bg-emerald-700 hover:bg-emerald-800 rounded-lg">Exclude number</button>
            </form>
            <?php if (empty($assistantExclusions)): ?>
                <p class="text-xs text-slate-500 py-2">No excluded numbers.</p>
            <?php else: ?>
                <ul class="divide-y divide-slate-100 border border-slate-200 rounded-lg max-h-80 overflow-y-auto">
                    <?php foreach ($assistantExclusions as $excludedPhone): ?>
                        <li class="flex items-center justify-between gap-3 px-3 py-2.5">
                            <span class="text-xs font-mono text-slate-800">+<?= e($excludedPhone) ?></span>
                            <form method="post" action="<?= e(base_url('index.php?page=personal-assistant-exclusion')) ?>">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="exclusion_action" value="remove">
                                <input type="hidden" name="phone" value="<?= e($excludedPhone) ?>">
                                <button type="submit" aria-label="Allow assistant replies to +<?= e($excludedPhone) ?>" class="text-xs font-semibold text-emerald-700 hover:bg-emerald-50 rounded-md px-2 py-1.5">Allow replies</button>
                            </form>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</div>

<script>
(function() {
    var onAssistantKeydown = function(e) {
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
            var activeTag = document.activeElement ? document.activeElement.tagName.toLowerCase() : '';
            if (activeTag === 'textarea' || activeTag === 'input') {
                e.preventDefault();
                var form = document.getElementById('personalAgentForm');
                if (form) form.requestSubmit();
            }
        }
    };
    window.addEventListener('keydown', onAssistantKeydown);
    if (window.WGNavShell && typeof window.WGNavShell.registerCleanup === 'function') {
        window.WGNavShell.registerCleanup(function() {
            window.removeEventListener('keydown', onAssistantKeydown);
        });
    }

    window.syncAssistantToggleState = function(enabled) {
        var dot = document.getElementById('paStatusIndicator');
        var text = document.getElementById('paStatusText');
        if (dot) {
            dot.className = 'w-2 h-2 rounded-full transition-colors duration-200 ' + (enabled ? 'bg-emerald-500' : 'bg-slate-300');
        }
        if (text) {
            text.textContent = enabled ? 'Active' : 'Paused';
            text.className = 'text-meta font-medium transition-colors duration-200 ' + (enabled ? 'text-emerald-700' : 'text-slate-500');
        }
    };

    window.syncTemperatureDisplay = function(val) {
        var num = parseFloat(val);
        var valEl = document.getElementById('tempValueDisplay');
        var modeEl = document.getElementById('tempModeLabel');
        if (valEl) valEl.textContent = num.toFixed(2);
        if (modeEl) {
            modeEl.textContent = num <= 0.25 ? 'Focused' : (num <= 0.65 ? 'Balanced' : 'Creative');
        }
    };

    window.switchStudioTab = function(tabName) {
        var panels = {
            persona: document.getElementById('panelPersona'),
            protocol: document.getElementById('panelProtocol'),
            preview: document.getElementById('panelPreview')
        };
        var buttons = {
            persona: document.getElementById('tabBtnPersona'),
            protocol: document.getElementById('tabBtnProtocol'),
            preview: document.getElementById('tabBtnPreview')
        };
        var actionBars = {
            protocol: document.getElementById('protocolResetBar'),
            preview: document.getElementById('previewCopyBar')
        };

        for (var key in panels) {
            if (!panels[key] || !buttons[key]) continue;
            var isActive = (key === tabName);
            panels[key].classList.toggle('hidden', !isActive);

            if (isActive) {
                panels[key].classList.remove('pa-panel-enter');
                void panels[key].offsetWidth;
                panels[key].classList.add('pa-panel-enter');
                buttons[key].className = 'studio-tab-btn active px-3 py-1.5 rounded-md transition-colors duration-150 cursor-pointer bg-white text-slate-900 shadow-sm font-bold whitespace-nowrap';
                buttons[key].setAttribute('aria-selected', 'true');
            } else {
                buttons[key].className = 'studio-tab-btn px-3 py-1.5 rounded-md transition-colors duration-150 cursor-pointer text-slate-600 hover:text-slate-900 font-medium whitespace-nowrap';
                buttons[key].setAttribute('aria-selected', 'false');
            }

            if (actionBars[key]) {
                actionBars[key].classList.toggle('hidden', !isActive);
            }
        }

        if (tabName === 'preview') {
            updateCompiledPreview();
        }
    };

    window.getOwnerRef = function() {
        var input = document.getElementById('ownerNameInput');
        return (input && input.value.trim()) ? input.value.trim() : 'the owner';
    };

    window.loadPersonalPreset = function(type, btnEl) {
        var textarea = document.getElementById('personalPromptTextarea');
        if (!textarea) return;
        var owner = window.getOwnerRef();

        if (type === 'chief') {
            textarea.value = "You are the Executive Assistant to " + owner + ". Proactively manage daily schedules, triage priority messages, coordinate replies, and execute connected tools accurately. Keep updates concise and action-oriented.";
        } else if (type === 'direct') {
            textarea.value = "You are " + owner + "'s direct assistant. Execute requested tasks immediately without unnecessary filler. Confirm parameters from context and report outcomes clearly.";
        } else if (type === 'wingman') {
            textarea.value = "You are " + owner + "'s personal assistant on WhatsApp. Help with daily tasks, reminders, drafts, and connected tools in a natural, friendly, and concise tone.";
        }

        document.querySelectorAll('.pa-preset-btn').forEach(function(b) {
            b.className = 'pa-preset-btn px-2.5 py-1 text-meta font-semibold text-slate-700 bg-white hover:bg-emerald-50 hover:text-emerald-700 hover:border-emerald-200 border border-slate-200 rounded-md transition duration-150 active:scale-[0.97] cursor-pointer';
        });
        if (btnEl) {
            btnEl.className = 'pa-preset-btn px-2.5 py-1 text-meta font-semibold text-emerald-800 bg-emerald-50 border border-emerald-300 rounded-md transition duration-150 active:scale-[0.97] cursor-pointer';
        }

        updateCounts();
        updateCompiledPreview();
    };

    window.resetPersonalInternal = function() {
        var textarea = document.getElementById('personalInternalTextarea');
        if (!textarea) return;
        textarea.value =
`1. Strict Grounding: State facts ONLY from verified executed tool results. Never invent records, prices, phone numbers, or dates.
2. Autonomous Tool Execution: Proactively execute your active connected tools whenever requested, strictly conforming to each tool's argument schema.
3. Multi-Turn Coreference & Parameter Resolution: When instructed to perform an action on previously mentioned content, autonomously extract all required arguments and execute immediately.
4. Formatting: Crisp, proactive, structured. Use *bold* highlights and clean bullet points.
5. Silence Feedback: You are a personal assistant, NOT a customer service line. NEVER ask for customer reviews or feedback surveys.`;
        updateCounts();
        updateCompiledPreview();
    };

    window.updateCounts = function() {
        var pText = document.getElementById('personalPromptTextarea');
        var iText = document.getElementById('personalInternalTextarea');
        var pCount = document.getElementById('personaCharCount');
        var iCount = document.getElementById('protocolCharCount');

        if (pText && pCount) pCount.textContent = pText.value.length + ' chars';
        if (iText && iCount) iCount.textContent = iText.value.length + ' chars';
    };

    window.updateCompiledPreview = function() {
        var pText = document.getElementById('personalPromptTextarea');
        var iText = document.getElementById('personalInternalTextarea');
        var sInput = document.getElementById('screeningPolicyInput');
        var display = document.getElementById('compiledPromptDisplay');
        var tokenBadge = document.getElementById('previewEstTokens');

        var persona = pText ? pText.value.trim() : '';
        var protocol = iText ? iText.value.trim() : '';
        var screening = sInput ? sInput.value.trim() : '';
        var owner = window.getOwnerRef();

        var activeTools = <?= json_encode($activeToolsList, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
        var toolListText = (Array.isArray(activeTools) && activeTools.length > 0)
            ? activeTools.map(function(t) { return '• ' + (t.display_name || t.tool_slug) + ' [slug: ' + t.tool_slug + ']: ' + (t.description || 'Active utility'); }).join('\n')
            : '• NONE (You have NO connected function tools)';

        var toolGrounding = "\n\n=== ACTIVE CONNECTED TOOLS ===\n" + toolListText + "\n\n" +
            "CAPABILITY BOUNDARIES:\n" +
            "1. You have ONLY the active connected tools listed above.\n" +
            "2. If asked about an unsupported capability, state clearly that you do not have that tool.\n" +
            "3. Never simulate actions: execute real tool calls only.";

        var compiled = persona + "\n\n" +
            "=== SYSTEM RULES ===\n" +
            protocol +
            toolGrounding + "\n\n" +
            "=== DATE & TIME ===\n" +
            "Today is " + new Date().toLocaleString() + ".\n\n" +
            "=== CALLER CONTEXT ===\n" +
            "You are talking directly with " + owner + ". External callers are restricted from executing tools.";

        if (screening !== '') {
            compiled += "\n\n=== GUEST SCREENING POLICY ===\n" + screening;
        }

        if (display) display.textContent = compiled;
        if (tokenBadge) {
            var estTokens = Math.round(compiled.length / 4);
            tokenBadge.textContent = '~' + estTokens.toLocaleString() + ' tokens';
        }
    };

    window.copyCompiledPrompt = function() {
        var display = document.getElementById('compiledPromptDisplay');
        if (!display) return;
        navigator.clipboard.writeText(display.textContent).then(function() {
            var label = document.getElementById('copyPromptBtnLabel');
            if (label) {
                var oldText = label.textContent;
                label.textContent = 'Copied';
                setTimeout(function() { label.textContent = oldText; }, 2000);
            }
        });
    };

    updateCounts();
    updateCompiledPreview();

    var paForm = document.getElementById('personalAgentForm');
    var paSaveBtn = document.getElementById('paSaveBtn');
    if (paForm) {
        var paSaving = false;
        paForm.addEventListener('submit', async function(e) {
            e.preventDefault();
            if (paSaving) return;
            paSaving = true;
            var origHtml = paSaveBtn ? paSaveBtn.innerHTML : '';
            if (paSaveBtn) {
                paSaveBtn.disabled = true;
                paSaveBtn.innerHTML = '<span>Saving…</span>';
            }
            try {
                var body = new URLSearchParams(new FormData(paForm));
                var res = await fetch(paForm.action, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded',
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: body.toString(),
                    credentials: 'same-origin'
                });
                var data = await res.json().catch(function() { return {}; });
                if (!res.ok || data.ok === false) {
                    throw new Error(data.error || 'Could not save Personal Assistant settings.');
                }
                if (data.settings) {
                    var toggle = document.getElementById('paEnabledToggle');
                    if (toggle) {
                        toggle.checked = Boolean(data.settings.enabled);
                        syncAssistantToggleState(toggle.checked);
                    }
                    var ownerEl = document.getElementById('ownerNameInput');
                    if (ownerEl && typeof data.settings.owner_name === 'string') {
                        ownerEl.value = data.settings.owner_name;
                    }
                    var tempEl = document.getElementById('tempRangeInput');
                    if (tempEl && typeof data.settings.temperature === 'number') {
                        tempEl.value = String(data.settings.temperature);
                        syncTemperatureDisplay(data.settings.temperature);
                    }
                    var maxTokensEl = paForm.querySelector('input[name="max_tokens"]');
                    if (maxTokensEl && typeof data.settings.max_tokens === 'number') {
                        maxTokensEl.value = String(data.settings.max_tokens);
                    }
                    var providerEl = paForm.querySelector('select[name="provider_priority"]');
                    if (providerEl && typeof data.settings.provider_priority === 'string') {
                        providerEl.value = data.settings.provider_priority;
                    }
                    updateCompiledPreview();
                }
                if (typeof window.showToast === 'function') {
                    window.showToast(data.message || 'Personal AI Assistant configuration updated successfully.', 'success');
                }
            } catch (err) {
                if (typeof window.showToast === 'function') {
                    window.showToast(err && err.message ? err.message : 'Could not save Personal Assistant settings.', 'error');
                }
            } finally {
                paSaving = false;
                if (paSaveBtn) {
                    paSaveBtn.disabled = false;
                    paSaveBtn.innerHTML = origHtml;
                }
            }
        });
    }
})();
</script>
