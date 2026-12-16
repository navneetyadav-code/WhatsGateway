<?php

declare(strict_types=1);

$status = (string) ($googleConnector['status'] ?? 'not_configured');
$isConnected = !empty($googleConnector['connected']);
$isConfigured = !empty($googleConnector['configured']);
$connectedEmail = (string) ($googleConnector['connected_email'] ?? '');
$lastError = (string) ($googleConnector['last_error'] ?? '');

$badgeMap = [
    'connected'      => ['label' => 'Connected', 'cls' => 'bg-emerald-50 text-emerald-700 border-emerald-200 dark:bg-emerald-950/50 dark:text-emerald-300 dark:border-emerald-800'],
    'configured'     => ['label' => 'Ready to Connect', 'cls' => 'bg-amber-50 text-amber-700 border-amber-200 dark:bg-amber-950/50 dark:text-amber-300 dark:border-amber-800'],
    'expired'        => ['label' => 'Token Expired', 'cls' => 'bg-rose-50 text-rose-700 border-rose-200 dark:bg-rose-950/50 dark:text-rose-300 dark:border-rose-800'],
    'revoked'        => ['label' => 'Access Revoked', 'cls' => 'bg-rose-50 text-rose-700 border-rose-200 dark:bg-rose-950/50 dark:text-rose-300 dark:border-rose-800'],
    'error'          => ['label' => 'Attention Needed', 'cls' => 'bg-rose-50 text-rose-700 border-rose-200 dark:bg-rose-950/50 dark:text-rose-300 dark:border-rose-800'],
    'not_configured' => ['label' => 'Setup Required', 'cls' => 'bg-slate-100 text-slate-600 border-slate-200 dark:bg-slate-800 dark:text-slate-300 dark:border-slate-700'],
];
$badge = $badgeMap[$status] ?? $badgeMap['not_configured'];
?>

<div class="max-w-6xl mx-auto space-y-6">
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold text-slate-900 dark:text-slate-100 tracking-tight">Connectors</h1>
            <p class="text-sm text-slate-500 dark:text-slate-400 mt-1">Connect your personal apps with encrypted OAuth tokens for Personal Assistant workflows.</p>
        </div>
    </div>

    <div id="connectorFeedback" class="hidden rounded-xl border px-4 py-3 text-sm font-medium"></div>

    <!-- Responsive Connectors Grid (full-width on mobile, multi-column on desktop) -->
    <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-5 items-start">
        <!-- Gmail (Google) Card -->
        <div class="md:col-span-2 xl:col-span-2 bg-white dark:bg-slate-900 rounded-2xl border border-slate-200/80 dark:border-slate-800 shadow-sm overflow-hidden flex flex-col">
            <div class="p-6 flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
                <div class="flex items-start gap-4">
                    <!-- Official-style Gmail SVG Logo -->
                    <div class="w-12 h-12 rounded-xl bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 flex items-center justify-center shrink-0 shadow-xs">
                        <svg class="w-7 h-7" viewBox="0 0 24 24" aria-hidden="true">
                            <path fill="#EA4335" d="M20 18h-2V9.25L12 13.75 6 9.25V18H4V6h1.2l6.8 5.1L18.8 6H20z"/>
                            <path fill="#4285F4" d="M4 6h2v12H4a1.5 1.5 0 0 1-1.5-1.5v-9A1.5 1.5 0 0 1 4 6z"/>
                            <path fill="#34A853" d="M20 6h-2v12h2a1.5 1.5 0 0 0 1.5-1.5v-9A1.5 1.5 0 0 0 20 6z"/>
                            <path fill="#FBBC05" d="M18 6l-6 4.5L6 6h12z" opacity="0.25"/>
                        </svg>
                    </div>
                    <div>
                        <div class="flex items-center gap-2.5 flex-wrap">
                            <h2 class="text-lg font-semibold text-slate-900 dark:text-slate-100">Gmail</h2>
                            <span id="googleStatusBadge" class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium border <?= htmlspecialchars($badge['cls'], ENT_QUOTES, 'UTF-8') ?>">
                                <?= htmlspecialchars($badge['label'], ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </div>
                        <p id="googleAccountSummary" class="text-sm text-slate-500 dark:text-slate-400 mt-1">
                            <?php if ($isConnected && $connectedEmail !== ''): ?>
                                Connected as <span class="font-medium text-slate-800 dark:text-slate-200"><?= htmlspecialchars($connectedEmail, ENT_QUOTES, 'UTF-8') ?></span>
                            <?php elseif ($isConnected): ?>
                                Connected to your Google account.
                            <?php else: ?>
                                Connect your Gmail so your assistant can search, read, summarize emails, and send replies with draft confirmation.
                            <?php endif; ?>
                        </p>
                    </div>
                </div>

                <div class="flex items-center gap-2 shrink-0 flex-wrap">
                    <a id="googleConnectBtn"
                       href="/api/connectors/google-connect.php"
                       class="<?= ($isConfigured && !$isConnected) ? 'inline-flex' : 'hidden' ?> items-center justify-center px-4 py-2 rounded-xl text-sm font-semibold bg-emerald-600 text-white hover:bg-emerald-700 transition-colors shadow-sm">
                        Connect
                    </a>
                    <a id="googleReconnectBtn"
                       href="/api/connectors/google-connect.php"
                       class="<?= ($isConnected || in_array($status, ['expired', 'revoked', 'error'], true)) && $isConfigured ? 'inline-flex' : 'hidden' ?> items-center justify-center px-3.5 py-2 rounded-xl text-sm font-medium border border-slate-200 dark:border-slate-700 text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-800 transition-colors">
                        Reconnect
                    </a>
                    <button id="googleDisconnectBtn"
                            type="button"
                            class="<?= $isConnected ? 'inline-flex' : 'hidden' ?> items-center justify-center px-3.5 py-2 rounded-xl text-sm font-medium border border-rose-200 dark:border-rose-800 text-rose-700 dark:text-rose-300 hover:bg-rose-50 dark:hover:bg-rose-950/40 transition-colors cursor-pointer">
                        Disconnect
                    </button>
                </div>
            </div>

            <!-- Inline Disconnect Confirmation -->
            <div id="googleDisconnectConfirm" class="hidden px-6 py-3.5 bg-rose-50/70 dark:bg-rose-950/30 border-t border-rose-100 dark:border-rose-900 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                <p class="text-sm text-rose-800 dark:text-rose-200">Revoke Google access and remove stored OAuth tokens?</p>
                <div class="flex items-center gap-2 shrink-0">
                    <button id="googleConfirmDisconnectBtn" type="button" class="px-3.5 py-1.5 rounded-lg text-xs font-semibold bg-rose-600 text-white hover:bg-rose-700 cursor-pointer">
                        Confirm Disconnect
                    </button>
                    <button id="googleCancelDisconnectBtn" type="button" class="px-3.5 py-1.5 rounded-lg text-xs font-medium border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 hover:bg-slate-50 cursor-pointer">
                        Cancel
                    </button>
                </div>
            </div>

            <?php if ($lastError !== ''): ?>
            <div id="googleErrorBanner" class="px-6 py-3 bg-rose-50 dark:bg-rose-950/40 border-t border-rose-100 dark:border-rose-900 text-xs text-rose-700 dark:text-rose-300">
                Last connector error: <?= htmlspecialchars($lastError, ENT_QUOTES, 'UTF-8') ?>
            </div>
            <?php endif; ?>

            <?php if (!empty($lastDigestJob)): ?>
            <?php
                $jStatus = (string) ($lastDigestJob['status'] ?? '');
                $jProc = (int) ($lastDigestJob['processed_emails'] ?? 0);
                $jTotal = (int) ($lastDigestJob['total_emails'] ?? 0);
                $jStale = !empty($lastDigestJob['is_stale']);
                $jErr = (string) ($lastDigestJob['error_message'] ?? '');
                $jTime = (string) ($lastDigestJob['completed_at'] ?? $lastDigestJob['updated_at'] ?? '');
            ?>
            <div id="googleLastJobStatus" class="px-6 py-3 bg-slate-50 dark:bg-slate-800/60 border-t border-slate-100 dark:border-slate-800 flex items-center justify-between gap-3 text-xs">
                <span class="font-medium text-slate-600 dark:text-slate-300">Last Summary Job</span>
                <?php if ($jStatus === 'pending' || $jStatus === 'running'): ?>
                    <span class="font-semibold <?= $jStale ? 'text-amber-700 dark:text-amber-300' : 'text-blue-700 dark:text-blue-300' ?>">
                        <?= $jStale ? 'Stale / Atka lag raha hai' : 'Running' ?> <?= $jProc ?>/<?= $jTotal ?>
                    </span>
                <?php elseif ($jStatus === 'completed'): ?>
                    <span class="font-semibold text-emerald-700 dark:text-emerald-300">
                        Done (<?= $jProc ?>/<?= $jTotal ?>)<?= $jTime !== '' ? ' • ' . htmlspecialchars(format_user_time($jTime), ENT_QUOTES, 'UTF-8') : '' ?>
                    </span>
                <?php else: ?>
                    <span class="font-semibold text-rose-700 dark:text-rose-300">
                        Failed (<?= $jProc ?>/<?= $jTotal ?>)<?= $jErr !== '' ? ' — ' . htmlspecialchars($jErr, ENT_QUOTES, 'UTF-8') : '' ?>
                    </span>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <!-- Connected Tools List with Live Toggles -->
            <div id="gmailToolsSection" class="<?= $isConnected ? 'block' : 'hidden' ?> px-6 py-4 bg-slate-50/70 dark:bg-slate-800/40 border-t border-slate-100 dark:border-slate-800">
                <div class="text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400 mb-3">Gmail Tools</div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <?php foreach ($gmailToolsForUi as $tool): ?>
                    <div class="flex items-center justify-between gap-3 rounded-xl bg-white dark:bg-slate-900 border border-slate-200/80 dark:border-slate-800 px-3.5 py-2.5">
                        <div class="min-w-0">
                            <div class="text-sm font-medium text-slate-900 dark:text-slate-100 truncate"><?= htmlspecialchars($tool['display_name'], ENT_QUOTES, 'UTF-8') ?></div>
                            <div class="text-xs text-slate-500 dark:text-slate-400 truncate"><?= htmlspecialchars($tool['description'], ENT_QUOTES, 'UTF-8') ?></div>
                        </div>
                        <button type="button"
                                role="switch"
                                aria-checked="<?= $tool['enabled'] ? 'true' : 'false' ?>"
                                data-tool-toggle="<?= htmlspecialchars($tool['slug'], ENT_QUOTES, 'UTF-8') ?>"
                                class="gmail-tool-toggle relative inline-flex h-6 w-11 shrink-0 cursor-pointer rounded-full border-2 border-transparent transition-colors duration-200 <?= $tool['enabled'] ? 'bg-emerald-600' : 'bg-slate-300 dark:bg-slate-700' ?>">
                            <span class="pointer-events-none inline-block h-5 w-5 transform rounded-full bg-white shadow transition duration-200 <?= $tool['enabled'] ? 'translate-x-5' : 'translate-x-0' ?>"></span>
                        </button>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- Expandable Setup Section inside the Card -->
            <details id="googleSetupDetails" <?= !$isConfigured ? 'open' : '' ?> class="border-t border-slate-100 dark:border-slate-800 group">
                <summary class="px-6 py-3.5 flex items-center justify-between cursor-pointer select-none text-sm font-medium text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-800/50 transition-colors">
                    <span>Setup &amp; OAuth Credentials</span>
                    <span class="text-xs text-slate-400 group-open:hidden">Show</span>
                    <span class="text-xs text-slate-400 hidden group-open:inline">Hide</span>
                </summary>
                <div class="px-6 pb-6 pt-3 space-y-4 border-t border-slate-100 dark:border-slate-800">
                    <div class="rounded-xl border border-amber-200 dark:border-amber-800/70 bg-amber-50/70 dark:bg-amber-950/30 px-4 py-3 text-xs text-amber-900 dark:text-amber-200">
                        <strong>Setup note:</strong> Keep your Google Cloud OAuth app in <strong>Production / Personal</strong> publishing status (avoid <em>Testing</em> mode, where refresh tokens expire after 7 days).
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-slate-600 dark:text-slate-300 mb-1.5">Authorized Redirect URI (add this in Google Cloud Console)</label>
                        <div class="flex items-center gap-2">
                            <input id="googleRedirectUri" type="text" readonly value="<?= htmlspecialchars($googleRedirectUri, ENT_QUOTES, 'UTF-8') ?>"
                                   class="w-full rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800 px-3.5 py-2 text-xs font-mono text-slate-700 dark:text-slate-200">
                            <button id="copyRedirectUriBtn" type="button"
                                    class="px-3.5 py-2 rounded-xl border border-slate-200 dark:border-slate-700 text-xs font-medium text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-800 shrink-0 cursor-pointer">
                                Copy
                            </button>
                        </div>
                    </div>

                    <form id="googleOAuthConfigForm" class="space-y-4">
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div>
                                <label for="googleClientId" class="block text-xs font-medium text-slate-700 dark:text-slate-300 mb-1.5">Google OAuth Client ID</label>
                                <input id="googleClientId" name="client_id" type="text" required
                                       value="<?= htmlspecialchars($decryptedClientId, ENT_QUOTES, 'UTF-8') ?>"
                                       placeholder="1234567890-abc.apps.googleusercontent.com"
                                       class="w-full rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 px-3.5 py-2.5 text-sm text-slate-900 dark:text-slate-100 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-500/20 outline-none">
                            </div>
                            <div>
                                <label for="googleClientSecret" class="block text-xs font-medium text-slate-700 dark:text-slate-300 mb-1.5">
                                    Google OAuth Client Secret <?= $isConfigured ? '<span class="text-slate-400 font-normal">(leave blank to keep existing)</span>' : '' ?>
                                </label>
                                <input id="googleClientSecret" name="client_secret" type="password" <?= $isConfigured ? '' : 'required' ?>
                                       placeholder="<?= $isConfigured ? '••••••••••••••••' : 'Enter Client Secret' ?>"
                                       autocomplete="new-password"
                                       class="w-full rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 px-3.5 py-2.5 text-sm text-slate-900 dark:text-slate-100 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-500/20 outline-none">
                            </div>
                        </div>
                        <div class="flex items-center justify-end">
                            <button id="saveGoogleConfigBtn" type="submit"
                                    class="px-4 py-2 rounded-xl text-sm font-semibold bg-slate-900 dark:bg-emerald-600 text-white hover:bg-slate-800 dark:hover:bg-emerald-700 transition-colors cursor-pointer">
                                Save Credentials
                            </button>
                        </div>
                    </form>
                </div>
            </details>
        </div>

        <!-- Upcoming Connector Card: Google Calendar -->
        <div class="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200/80 dark:border-slate-800 shadow-sm p-6 flex flex-col justify-between gap-4 opacity-80">
            <div class="flex items-start gap-4">
                <div class="w-12 h-12 rounded-xl bg-blue-50 dark:bg-blue-950/40 border border-blue-100 dark:border-blue-900 flex items-center justify-center shrink-0">
                    <svg class="w-7 h-7" viewBox="0 0 24 24" aria-hidden="true">
                        <rect x="3" y="4" width="18" height="17" rx="3" fill="#4285F4"/>
                        <rect x="5" y="9" width="14" height="10" rx="1.5" fill="#FFFFFF"/>
                        <text x="12" y="16.5" text-anchor="middle" font-size="7" font-weight="700" fill="#1A73E8">31</text>
                    </svg>
                </div>
                <div>
                    <div class="flex items-center gap-2 flex-wrap">
                        <h2 class="text-base font-semibold text-slate-900 dark:text-slate-100">Google Calendar</h2>
                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-medium bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-300 border border-slate-200 dark:border-slate-700">Coming soon</span>
                    </div>
                    <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">View upcoming meetings, check availability, and get daily schedule briefs using your Google connection.</p>
                </div>
            </div>
            <button type="button" disabled class="w-full px-4 py-2 rounded-xl text-xs font-semibold bg-slate-100 dark:bg-slate-800 text-slate-400 dark:text-slate-500 cursor-not-allowed">
                Coming Soon
            </button>
        </div>

        <!-- Upcoming Connector Card: Google Drive -->
        <div class="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200/80 dark:border-slate-800 shadow-sm p-6 flex flex-col justify-between gap-4 opacity-80">
            <div class="flex items-start gap-4">
                <div class="w-12 h-12 rounded-xl bg-slate-50 dark:bg-slate-800 border border-slate-200 dark:border-slate-700 flex items-center justify-center shrink-0">
                    <svg class="w-7 h-7" viewBox="0 0 24 24" aria-hidden="true">
                        <path fill="#0F9D58" d="M8.5 4h7l5 8.5h-7z"/>
                        <path fill="#4285F4" d="M3.5 12.5L8.5 4l3.5 6-5 8.5z"/>
                        <path fill="#F4B400" d="M7 18.5l3.5-6h10l-3.5 6z"/>
                    </svg>
                </div>
                <div>
                    <div class="flex items-center gap-2 flex-wrap">
                        <h2 class="text-base font-semibold text-slate-900 dark:text-slate-100">Google Drive</h2>
                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-medium bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-300 border border-slate-200 dark:border-slate-700">Coming soon</span>
                    </div>
                    <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">Smart attachment filing and document lookup inside your Google Drive.</p>
                </div>
            </div>
            <button type="button" disabled class="w-full px-4 py-2 rounded-xl text-xs font-semibold bg-slate-100 dark:bg-slate-800 text-slate-400 dark:text-slate-500 cursor-not-allowed">
                Coming Soon
            </button>
        </div>

        <!-- Upcoming Connector Card: Microsoft Outlook -->
        <div class="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200/80 dark:border-slate-800 shadow-sm p-6 flex flex-col justify-between gap-4 opacity-80">
            <div class="flex items-start gap-4">
                <div class="w-12 h-12 rounded-xl bg-sky-50 dark:bg-sky-950/40 border border-sky-100 dark:border-sky-900 flex items-center justify-center shrink-0">
                    <svg class="w-7 h-7" viewBox="0 0 24 24" aria-hidden="true">
                        <rect x="9" y="5" width="12" height="14" rx="2" fill="#0078D4"/>
                        <rect x="3" y="7" width="10" height="10" rx="1.5" fill="#0364B8"/>
                        <circle cx="8" cy="12" r="2.6" fill="none" stroke="#FFFFFF" stroke-width="1.6"/>
                    </svg>
                </div>
                <div>
                    <div class="flex items-center gap-2 flex-wrap">
                        <h2 class="text-base font-semibold text-slate-900 dark:text-slate-100">Microsoft Outlook</h2>
                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-medium bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-300 border border-slate-200 dark:border-slate-700">Coming soon</span>
                    </div>
                    <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">Connect Outlook mail and calendar for unified personal assistant summaries.</p>
                </div>
            </div>
            <button type="button" disabled class="w-full px-4 py-2 rounded-xl text-xs font-semibold bg-slate-100 dark:bg-slate-800 text-slate-400 dark:text-slate-500 cursor-not-allowed">
                Coming Soon
            </button>
        </div>
    </div>
</div>

<script>
(() => {
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const feedback = document.getElementById('connectorFeedback');
    const badgeEl = document.getElementById('googleStatusBadge');
    const summaryEl = document.getElementById('googleAccountSummary');
    const toolsSection = document.getElementById('gmailToolsSection');
    const connectBtn = document.getElementById('googleConnectBtn');
    const reconnectBtn = document.getElementById('googleReconnectBtn');
    const disconnectBtn = document.getElementById('googleDisconnectBtn');
    const disconnectConfirm = document.getElementById('googleDisconnectConfirm');
    const confirmDisconnectBtn = document.getElementById('googleConfirmDisconnectBtn');
    const cancelDisconnectBtn = document.getElementById('googleCancelDisconnectBtn');
    const configForm = document.getElementById('googleOAuthConfigForm');
    const setupDetails = document.getElementById('googleSetupDetails');
    const copyBtn = document.getElementById('copyRedirectUriBtn');
    const redirectInput = document.getElementById('googleRedirectUri');

    const badgeStyles = {
        connected: ['Connected', 'bg-emerald-50 text-emerald-700 border-emerald-200 dark:bg-emerald-950/50 dark:text-emerald-300 dark:border-emerald-800'],
        configured: ['Ready to Connect', 'bg-amber-50 text-amber-700 border-amber-200 dark:bg-amber-950/50 dark:text-amber-300 dark:border-amber-800'],
        expired: ['Token Expired', 'bg-rose-50 text-rose-700 border-rose-200 dark:bg-rose-950/50 dark:text-rose-300 dark:border-rose-800'],
        revoked: ['Access Revoked', 'bg-rose-50 text-rose-700 border-rose-200 dark:bg-rose-950/50 dark:text-rose-300 dark:border-rose-800'],
        error: ['Attention Needed', 'bg-rose-50 text-rose-700 border-rose-200 dark:bg-rose-950/50 dark:text-rose-300 dark:border-rose-800'],
        not_configured: ['Setup Required', 'bg-slate-100 text-slate-600 border-slate-200 dark:bg-slate-800 dark:text-slate-300 dark:border-slate-700']
    };

    function showFeedback(ok, text) {
        feedback.className = 'rounded-xl border px-4 py-3 text-sm font-medium ' +
            (ok ? 'bg-emerald-50 border-emerald-200 text-emerald-800 dark:bg-emerald-950/50 dark:border-emerald-800 dark:text-emerald-200'
                : 'bg-rose-50 border-rose-200 text-rose-800 dark:bg-rose-950/50 dark:border-rose-800 dark:text-rose-200');
        feedback.textContent = text;
        feedback.classList.remove('hidden');
    }

    function applyState(c) {
        if (!c) return;
        const [label, cls] = badgeStyles[c.status] || badgeStyles.not_configured;
        badgeEl.textContent = label;
        badgeEl.className = 'inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium border ' + cls;

        if (c.connected && c.connected_email) {
            summaryEl.textContent = 'Connected as ' + c.connected_email;
        } else if (c.connected) {
            summaryEl.textContent = 'Connected to your Google account.';
        } else {
            summaryEl.textContent = 'Connect your Gmail so your assistant can search, read, summarize emails, and send replies with draft confirmation.';
        }

        toolsSection?.classList.toggle('hidden', !c.connected);
        toolsSection?.classList.toggle('block', Boolean(c.connected));
        connectBtn.classList.toggle('hidden', !(c.configured && !c.connected));
        connectBtn.classList.toggle('inline-flex', Boolean(c.configured && !c.connected));
        reconnectBtn.classList.toggle('hidden', !(c.configured && (c.connected || ['expired', 'revoked', 'error'].includes(c.status))));
        reconnectBtn.classList.toggle('inline-flex', Boolean(c.configured && (c.connected || ['expired', 'revoked', 'error'].includes(c.status))));
        disconnectBtn.classList.toggle('hidden', !c.connected);
        disconnectBtn.classList.toggle('inline-flex', Boolean(c.connected));
        if (c.configured && setupDetails) {
            setupDetails.removeAttribute('open');
        }
    }

    copyBtn?.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(redirectInput.value);
            showFeedback(true, 'Redirect URI copied to clipboard.');
        } catch {
            redirectInput.select();
            showFeedback(false, 'Could not copy automatically; please copy the highlighted URI.');
        }
    });

    configForm?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const clientId = document.getElementById('googleClientId').value.trim();
        const clientSecret = document.getElementById('googleClientSecret').value.trim();
        try {
            const res = await fetch('/api/connectors/google-config.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
                body: JSON.stringify({ client_id: clientId, client_secret: clientSecret })
            });
            const data = await res.json();
            if (!res.ok || !data.ok) {
                showFeedback(false, data.error || 'Failed to save Google OAuth credentials.');
                return;
            }
            document.getElementById('googleClientSecret').value = '';
            applyState(data.connector);
            showFeedback(true, 'Google OAuth credentials encrypted and saved.');
        } catch {
            showFeedback(false, 'Network error while saving Google OAuth credentials.');
        }
    });

    disconnectBtn?.addEventListener('click', () => {
        disconnectConfirm.classList.remove('hidden');
    });
    cancelDisconnectBtn?.addEventListener('click', () => {
        disconnectConfirm.classList.add('hidden');
    });
    confirmDisconnectBtn?.addEventListener('click', async () => {
        try {
            const res = await fetch('/api/connectors/google-disconnect.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
                body: JSON.stringify({})
            });
            const data = await res.json();
            disconnectConfirm.classList.add('hidden');
            if (!res.ok || !data.ok) {
                showFeedback(false, data.error || 'Failed to disconnect Google account.');
                return;
            }
            applyState(data.connector);
            showFeedback(true, 'Google account disconnected and tokens removed.');
        } catch {
            showFeedback(false, 'Network error while disconnecting Google account.');
        }
    });

    document.querySelectorAll('.gmail-tool-toggle').forEach((btn) => {
        btn.addEventListener('click', async () => {
            const slug = btn.getAttribute('data-tool-toggle');
            const wasEnabled = btn.getAttribute('aria-checked') === 'true';
            const nextEnabled = !wasEnabled;
            try {
                const res = await fetch('/api/tools/system-toggle.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
                    body: JSON.stringify({ tool_slug: slug, enabled: nextEnabled })
                });
                const data = await res.json();
                if (!res.ok || !data.ok) {
                    showFeedback(false, data.error || 'Could not update tool state.');
                    return;
                }
                btn.setAttribute('aria-checked', nextEnabled ? 'true' : 'false');
                btn.classList.toggle('bg-emerald-600', nextEnabled);
                btn.classList.toggle('bg-slate-300', !nextEnabled);
                btn.classList.toggle('dark:bg-slate-700', !nextEnabled);
                const knob = btn.querySelector('span');
                knob?.classList.toggle('translate-x-5', nextEnabled);
                knob?.classList.toggle('translate-x-0', !nextEnabled);
                showFeedback(true, 'Tool setting updated.');
            } catch {
                showFeedback(false, 'Network error while updating tool setting.');
            }
        });
    });
})();
</script>
