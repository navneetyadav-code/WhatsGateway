<?php

declare(strict_types=1);

$status = (string) ($googleConnector['status'] ?? 'not_configured');
$isConnected = !empty($googleConnector['connected']);
$isConfigured = !empty($googleConnector['configured']);
$connectedEmail = (string) ($googleConnector['connected_email'] ?? '');
$lastError = (string) ($googleConnector['last_error'] ?? '');

$badgeMap = [
    'connected'      => ['label' => 'Connected', 'cls' => 'bg-emerald-50 text-emerald-700 border-emerald-200'],
    'configured'     => ['label' => 'Ready to Connect', 'cls' => 'bg-amber-50 text-amber-700 border-amber-200'],
    'expired'        => ['label' => 'Token Expired', 'cls' => 'bg-rose-50 text-rose-700 border-rose-200'],
    'revoked'        => ['label' => 'Access Revoked', 'cls' => 'bg-rose-50 text-rose-700 border-rose-200'],
    'error'          => ['label' => 'Attention Needed', 'cls' => 'bg-rose-50 text-rose-700 border-rose-200'],
    'not_configured' => ['label' => 'Setup Required', 'cls' => 'bg-slate-100 text-slate-600 border-slate-200'],
];
$badge = $badgeMap[$status] ?? $badgeMap['not_configured'];
?>

<div class="space-y-5">
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h1 class="text-xl sm:text-2xl font-bold text-slate-900 tracking-tight">Connectors</h1>
            <p class="text-body-sm text-slate-500 mt-0.5 font-medium">Connect Gmail and other apps so your assistant can use them.</p>
        </div>
    </div>

    <div class="flex flex-wrap items-center gap-2" role="group" aria-label="Filter connectors">
        <?php foreach (['all'=>'All','connected'=>'Connected','coming-soon'=>'Coming soon'] as $fKey=>$fLabel): ?>
        <button type="button" data-connector-filter="<?= $fKey ?>" aria-pressed="<?= $fKey==='all'?'true':'false' ?>" class="connector-filter px-3.5 py-1.5 text-xs font-semibold rounded-lg border transition-colors btn-tactile touch-manipulation cursor-pointer <?= $fKey==='all'?'bg-slate-900 text-white border-slate-900':'bg-white text-slate-600 border-slate-200 hover:bg-slate-50' ?>"><?= $fLabel ?></button>
        <?php endforeach; ?>
        <span id="connectorCount" class="ml-auto text-xs font-medium text-slate-500"><?= $isConnected ? '1' : '0' ?> connected &middot; 3 coming soon</span>
    </div>
    <div id="connectorFeedback" role="status" aria-live="polite" class="hidden rounded-xl border px-4 py-3 text-sm font-medium"></div>

    <!-- Responsive Connectors Grid (full-width on mobile, multi-column on desktop) -->
    <div class="grid grid-cols-1 gap-4">
        <!-- Gmail (Google) Card -->
        <div id="gmailConnectorCard" data-connector-card="<?= $isConnected ? 'connected' : 'available' ?>" class="bg-white rounded-xl border <?= $isConnected ? 'border-emerald-200 ring-1 ring-emerald-100' : 'border-slate-200/80' ?> shadow-card overflow-hidden flex flex-col">
            <div class="p-4 sm:p-5 flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
                <div class="flex items-start gap-4">
                    <!-- Official-style Gmail SVG Logo -->
                    <div class="w-12 h-12 rounded-xl bg-white border border-slate-200 flex items-center justify-center shrink-0 shadow-subtle">
                        <svg class="w-7 h-7" viewBox="0 0 24 24" aria-hidden="true">
                            <path fill="#EA4335" d="M20 18h-2V9.25L12 13.75 6 9.25V18H4V6h1.2l6.8 5.1L18.8 6H20z"/>
                            <path fill="#4285F4" d="M4 6h2v12H4a1.5 1.5 0 0 1-1.5-1.5v-9A1.5 1.5 0 0 1 4 6z"/>
                            <path fill="#34A853" d="M20 6h-2v12h2a1.5 1.5 0 0 0 1.5-1.5v-9A1.5 1.5 0 0 0 20 6z"/>
                            <path fill="#FBBC05" d="M18 6l-6 4.5L6 6h12z" opacity="0.25"/>
                        </svg>
                    </div>
                    <div>
                        <div class="flex items-center gap-2.5 flex-wrap">
                            <h2 class="text-lg font-semibold text-slate-900">Gmail</h2>
                            <span id="googleStatusBadge" class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium border <?= htmlspecialchars($badge['cls'], ENT_QUOTES, 'UTF-8') ?>">
                                <span class="w-1.5 h-1.5 rounded-full bg-current mr-1.5" aria-hidden="true"></span><?= htmlspecialchars($badge['label'], ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </div>
                        <p id="googleAccountSummary" class="text-sm text-slate-500 mt-1">
                            <?php if ($isConnected && $connectedEmail !== ''): ?>
                                Connected as <span class="font-medium text-slate-800"><?= htmlspecialchars($connectedEmail, ENT_QUOTES, 'UTF-8') ?></span>
                            <?php elseif ($isConnected): ?>
                                Connected to your Google account.
                            <?php else: ?>
                                Let your assistant read and search your mail. It asks before sending anything.
                            <?php endif; ?>
                        </p>
                        <p class="text-xs text-slate-500 mt-1.5">Can: search &amp; read email, draft replies, send only with your approval. Tokens are encrypted at rest.</p>
                    </div>
                </div>

                <div class="flex items-center gap-2 shrink-0 flex-wrap">
                    <a id="googleConnectBtn" data-configured="<?= $isConfigured ? '1' : '0' ?>"
                       href="<?= e(base_url('api/connectors/google-connect.php')) ?>"
                       class="<?= !$isConnected ? 'inline-flex' : 'hidden' ?> items-center justify-center px-4 py-2 rounded-lg text-sm font-semibold bg-emerald-700 text-white hover:bg-emerald-800 transition-colors shadow-card">
                        Connect
                    </a>
                    <a id="googleReconnectBtn"
                       href="<?= e(base_url('api/connectors/google-connect.php')) ?>"
                       class="<?= ($isConnected || in_array($status, ['expired', 'revoked', 'error'], true)) && $isConfigured ? 'inline-flex' : 'hidden' ?> items-center justify-center px-3.5 py-2 rounded-lg text-sm font-medium border border-slate-200 text-slate-700 hover:bg-slate-50 transition-colors">
                        Reconnect
                    </a>
                    <button id="googleDisconnectBtn"
                            type="button"
                            class="<?= $isConnected ? 'inline-flex' : 'hidden' ?> items-center justify-center px-3.5 py-2 rounded-lg text-sm font-medium border border-rose-200 text-rose-700 hover:bg-rose-50 transition-colors cursor-pointer">
                        Disconnect
                    </button>
                </div>
            </div>

            <?php if ($lastError !== ''): ?>
            <div id="googleErrorBanner" class="px-4 sm:px-5 py-3 bg-rose-50 border-t border-rose-100 text-xs text-rose-700">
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
            <div id="googleLastJobStatus" class="px-4 sm:px-5 py-3 bg-slate-50 border-t border-slate-100 flex items-center justify-between gap-3 text-xs">
                <span class="font-medium text-slate-600">Last Summary Job</span>
                <?php if ($jStatus === 'pending' || $jStatus === 'running'): ?>
                    <span class="font-semibold <?= $jStale ? 'text-amber-700' : 'text-blue-700' ?>">
                        <?= $jStale ? 'Stale — may be stuck' : 'Running' ?> <?= $jProc ?>/<?= $jTotal ?>
                    </span>
                <?php elseif ($jStatus === 'completed'): ?>
                    <span class="font-semibold text-emerald-700">
                        Done (<?= $jProc ?>/<?= $jTotal ?>)<?= $jTime !== '' ? ' • ' . htmlspecialchars(format_user_time($jTime), ENT_QUOTES, 'UTF-8') : '' ?>
                    </span>
                <?php else: ?>
                    <span class="font-semibold text-rose-700">
                        Failed (<?= $jProc ?>/<?= $jTotal ?>)<?= $jErr !== '' ? ' — ' . htmlspecialchars($jErr, ENT_QUOTES, 'UTF-8') : '' ?>
                    </span>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <!-- Connected Tools List with Live Toggles -->
            <div id="gmailToolsSection" class="<?= $isConnected ? 'block' : 'hidden' ?> px-4 sm:px-5 py-4 bg-slate-50/70 border-t border-slate-100">
                <div class="text-xs font-semibold uppercase tracking-wider text-slate-500 mb-3">Gmail Tools <span class="normal-case tracking-normal font-medium text-slate-500">(toggle each tool on or off)</span></div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <?php foreach ($gmailToolsForUi as $tool): ?>
                    <div class="flex items-center justify-between gap-3 rounded-lg bg-white border border-slate-200/80 px-3.5 py-2.5">
                        <div class="min-w-0">
                            <div class="text-sm font-medium text-slate-900 truncate"><?= htmlspecialchars($tool['display_name'], ENT_QUOTES, 'UTF-8') ?></div>
                            <div class="text-xs text-slate-500 leading-snug"><?= htmlspecialchars($tool['description'], ENT_QUOTES, 'UTF-8') ?></div>
                        </div>
                        <button type="button"
                                role="switch"
                                aria-checked="<?= $tool['enabled'] ? 'true' : 'false' ?>"
                                data-tool-toggle="<?= htmlspecialchars($tool['slug'], ENT_QUOTES, 'UTF-8') ?>" aria-label="<?= htmlspecialchars($tool['display_name'], ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars($tool['description'], ENT_QUOTES, 'UTF-8') ?>"
                                class="gmail-tool-toggle relative inline-flex h-6 w-11 shrink-0 cursor-pointer rounded-full border-2 border-transparent transition-colors duration-200 <?= $tool['enabled'] ? 'bg-emerald-700' : 'bg-slate-300' ?>">
                            <span class="pointer-events-none inline-block h-5 w-5 transform rounded-full bg-white shadow transition duration-200 <?= $tool['enabled'] ? 'translate-x-5' : 'translate-x-0' ?>"></span>
                        </button>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- Expandable Setup Section inside the Card -->
            <details id="googleSetupDetails" <?= !$isConfigured ? 'open' : '' ?> class="border-t border-slate-100 group">
                <summary class="px-4 sm:px-5 py-3.5 flex items-center justify-between cursor-pointer select-none text-sm font-medium text-slate-700 hover:bg-slate-50 transition-colors">
                    <span>Setup &amp; OAuth Credentials</span>
                    <span class="text-xs text-slate-500 group-open:hidden">Show</span>
                    <span class="text-xs text-slate-500 hidden group-open:inline">Hide</span>
                </summary>
                <div class="px-4 sm:px-5 pb-6 pt-3 space-y-4 border-t border-slate-100">
                    <div class="rounded-lg border border-amber-200 bg-amber-50/70 px-4 py-3 text-xs text-amber-900">
                        <strong>Setup note:</strong> Keep your Google Cloud OAuth app in <strong>Production / Personal</strong> publishing status (avoid <em>Testing</em> mode, where refresh tokens expire after 7 days).
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-slate-600 mb-1.5">Authorized Redirect URI (add this in Google Cloud Console)</label>
                        <div class="flex items-center gap-2">
                            <input id="googleRedirectUri" type="text" readonly value="<?= htmlspecialchars($googleRedirectUri, ENT_QUOTES, 'UTF-8') ?>"
                                   class="w-full rounded-lg border border-slate-200 bg-slate-50 px-3.5 py-2 text-xs font-mono text-slate-700">
                            <button id="copyRedirectUriBtn" type="button"
                                    class="px-3.5 py-2 rounded-lg border border-slate-200 text-xs font-medium text-slate-700 hover:bg-slate-50 shrink-0 cursor-pointer">
                                Copy
                            </button>
                        </div>
                    </div>

                    <form id="googleOAuthConfigForm" class="space-y-4">
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div>
                                <label for="googleClientId" class="block text-xs font-medium text-slate-700 mb-1.5">Google OAuth Client ID</label>
                                <input id="googleClientId" name="client_id" type="text" required
                                       value="<?= htmlspecialchars($decryptedClientId, ENT_QUOTES, 'UTF-8') ?>"
                                       placeholder="1234567890-abc.apps.googleusercontent.com"
                                       class="w-full rounded-lg border border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-900 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-500/20 outline-none">
                            </div>
                            <div>
                                <label for="googleClientSecret" class="block text-xs font-medium text-slate-700 mb-1.5">
                                    Google OAuth Client Secret <?= $isConfigured ? '<span class="text-slate-500 font-normal">(leave blank to keep existing)</span>' : '' ?>
                                </label>
                                <input id="googleClientSecret" name="client_secret" type="password" <?= $isConfigured ? '' : 'required' ?>
                                       placeholder="<?= $isConfigured ? '••••••••••••••••' : 'Enter Client Secret' ?>"
                                       autocomplete="new-password"
                                       class="w-full rounded-lg border border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-900 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-500/20 outline-none">
                            </div>
                        </div>
                        <div class="flex items-center justify-end">
                            <button id="saveGoogleConfigBtn" type="submit"
                                    class="px-4 py-2 rounded-lg text-sm font-semibold bg-emerald-700 text-white hover:bg-emerald-800 transition-colors cursor-pointer">
                                Save Credentials
                            </button>
                        </div>
                    </form>
                </div>
            </details>
        </div>

        <?php
        // Reusable connector catalog: add future connectors here, same card layout.
        $comingSoonConnectors = [
            ['name' => 'Google Calendar', 'desc' => 'See your meetings and get a morning summary.', 'tile' => 'bg-blue-50 border-blue-100', 'icon' => '<svg class="w-7 h-7" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="17" rx="3" fill="#4285F4"/><rect x="5" y="9" width="14" height="10" rx="1.5" fill="#FFFFFF"/><text x="12" y="16.5" text-anchor="middle" font-size="7" font-weight="700" fill="#1A73E8">31</text></svg>'],
            ['name' => 'Google Drive', 'desc' => 'Find and file attachments in Drive.', 'tile' => 'bg-slate-50 border-slate-200', 'icon' => '<svg class="w-7 h-7" viewBox="0 0 24 24" aria-hidden="true"><path fill="#0F9D58" d="M8.5 4h7l5 8.5h-7z"/><path fill="#4285F4" d="M3.5 12.5L8.5 4l3.5 6-5 8.5z"/><path fill="#F4B400" d="M7 18.5l3.5-6h10l-3.5 6z"/></svg>'],
            ['name' => 'Microsoft Outlook', 'desc' => 'Mail and calendar from Outlook.', 'tile' => 'bg-sky-50 border-sky-100', 'icon' => '<svg class="w-7 h-7" viewBox="0 0 24 24" aria-hidden="true"><rect x="9" y="5" width="12" height="14" rx="2" fill="#0078D4"/><rect x="3" y="7" width="10" height="10" rx="1.5" fill="#0364B8"/><text x="8" y="15" text-anchor="middle" font-size="8" font-weight="700" fill="#FFFFFF">O</text></svg>'],
        ];
        ?>
        <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-4">
        <?php foreach ($comingSoonConnectors as $cc): ?>
            <div data-connector-card="coming-soon" class="bg-white rounded-xl border border-slate-200/80 shadow-card p-4 sm:p-5 flex flex-col gap-3">
                <div class="flex items-start gap-3.5">
                    <div class="w-11 h-11 rounded-lg <?= $cc['tile'] ?> border flex items-center justify-center shrink-0"><?= $cc['icon'] ?></div>
                    <div class="min-w-0">
                        <div class="flex items-center gap-2 flex-wrap">
                            <h2 class="text-sm font-semibold text-slate-900"><?= htmlspecialchars($cc['name'], ENT_QUOTES, 'UTF-8') ?></h2>
                            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-meta font-medium bg-slate-100 text-slate-600 border border-slate-200">Coming soon</span>
                        </div>
                        <p class="text-xs text-slate-500 mt-1 leading-relaxed"><?= htmlspecialchars($cc['desc'], ENT_QUOTES, 'UTF-8') ?></p>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
        </div>
        <p id="connectorEmptyState" class="hidden text-center text-body-sm text-slate-500 py-8">No connectors match this filter yet.</p>
    </div>
</div>

<!-- First-time setup modal (shown when OAuth key/secret not saved) -->
<div id="googleSetupModal" class="hidden fixed inset-0 z-50 flex items-center justify-center p-4" role="dialog" aria-modal="true" aria-labelledby="googleSetupTitle">
    <div class="absolute inset-0 bg-slate-900/50" data-close-setup></div>
    <div class="relative bg-white rounded-xl shadow-card border border-slate-200 w-full max-w-lg max-h-[90vh] overflow-y-auto p-4 sm:p-5 space-y-4">
        <div class="flex items-start justify-between gap-3">
            <div>
                <h2 id="googleSetupTitle" class="text-[15px] font-bold text-slate-900">Connect Gmail — first-time setup</h2>
                <p class="text-xs text-slate-500 mt-0.5">Save your Google OAuth Client ID and Secret once. After that, Connect opens a secure Google sign-in popup.</p>
            </div>
            <button type="button" data-close-setup aria-label="Close setup" class="text-slate-500 hover:text-slate-600 p-1.5 rounded-lg hover:bg-slate-100 cursor-pointer">&times;</button>
        </div>
        <ol class="text-xs text-slate-600 space-y-1 list-decimal list-inside">
            <li>In Google Cloud Console, create an OAuth 2.0 Client ID (Web application).</li>
            <li>Add the redirect URI shown in Setup &amp; OAuth Credentials below.</li>
            <li>Paste the Client ID and Secret here — they are encrypted before storage.</li>
        </ol>
        <form id="googleSetupModalForm" class="space-y-3">
            <div>
                <label for="modalClientId" class="block text-xs font-medium text-slate-700 mb-1.5">Google OAuth Client ID</label>
                <input id="modalClientId" type="text" required autocomplete="off" placeholder="1234567890-abc.apps.googleusercontent.com" class="w-full rounded-lg border border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-900 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-500/20 outline-none">
            </div>
            <div>
                <label for="modalClientSecret" class="block text-xs font-medium text-slate-700 mb-1.5">Google OAuth Client Secret</label>
                <input id="modalClientSecret" type="password" required autocomplete="new-password" placeholder="Enter Client Secret" class="w-full rounded-lg border border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-900 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-500/20 outline-none">
            </div>
            <div class="flex items-center justify-end gap-2 pt-1">
                <button type="button" data-close-setup class="px-3.5 py-2 rounded-lg text-xs font-semibold border border-slate-200 text-slate-700 hover:bg-slate-50 cursor-pointer">Cancel</button>
                <button id="modalSaveBtn" type="submit" class="px-4 py-2 rounded-lg text-xs font-bold bg-emerald-700 text-white hover:bg-emerald-800 btn-tactile touch-manipulation cursor-pointer">Save &amp; Connect with Google</button>
            </div>
        </form>
    </div>
</div>

<!-- Disconnect confirm modal -->
<div id="googleDisconnectModal" class="hidden fixed inset-0 z-50 flex items-center justify-center p-4" role="dialog" aria-modal="true" aria-labelledby="googleDisconnectTitle">
    <div class="absolute inset-0 bg-slate-900/50" data-close-disconnect></div>
    <div class="relative bg-white rounded-xl shadow-card border border-slate-200 w-full max-w-md p-4 sm:p-5 space-y-4">
        <h2 id="googleDisconnectTitle" class="text-[15px] font-bold text-slate-900">Disconnect Gmail?</h2>
        <p class="text-body-sm text-slate-500">Google access will be revoked and stored OAuth tokens removed. Your saved Client ID/Secret stay, so reconnecting later is one click.</p>
        <div class="flex items-center justify-end gap-2">
            <button type="button" data-close-disconnect class="px-3.5 py-2 rounded-lg text-xs font-semibold border border-slate-200 text-slate-700 hover:bg-slate-50 cursor-pointer">Cancel</button>
            <button id="modalConfirmDisconnectBtn" type="button" class="px-4 py-2 rounded-lg text-xs font-bold bg-rose-600 text-white hover:bg-rose-700 cursor-pointer">Disconnect</button>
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
    const apiUrl = (p) => (window.WGCore && typeof window.WGCore.url === 'function') ? window.WGCore.url(p) : '/' + p;
    const configForm = document.getElementById('googleOAuthConfigForm');
    const setupDetails = document.getElementById('googleSetupDetails');
    const copyBtn = document.getElementById('copyRedirectUriBtn');
    const redirectInput = document.getElementById('googleRedirectUri');

    const badgeStyles = {
        connected: ['Connected', 'bg-emerald-50 text-emerald-700 border-emerald-200'],
        configured: ['Ready to Connect', 'bg-amber-50 text-amber-700 border-amber-200'],
        expired: ['Token Expired', 'bg-rose-50 text-rose-700 border-rose-200'],
        revoked: ['Access Revoked', 'bg-rose-50 text-rose-700 border-rose-200'],
        error: ['Attention Needed', 'bg-rose-50 text-rose-700 border-rose-200'],
        not_configured: ['Setup Required', 'bg-slate-100 text-slate-600 border-slate-200']
    };

    function showFeedback(ok, text) {
        feedback.className = 'rounded-xl border px-4 py-3 text-sm font-medium ' +
            (ok ? 'bg-emerald-50 border-emerald-200 text-emerald-800'
                : 'bg-rose-50 border-rose-200 text-rose-800');
        feedback.textContent = text;
        feedback.classList.remove('hidden'); clearTimeout(feedback._t); feedback._t = setTimeout(() => feedback.classList.add('hidden'), 6000);
    }

    function applyState(c) {
        if (!c) return;
        const [label, cls] = badgeStyles[c.status] || badgeStyles.not_configured;
        badgeEl.innerHTML = '<span class="w-1.5 h-1.5 rounded-full bg-current mr-1.5" aria-hidden="true"></span>' + label;
        const gmailCard = document.getElementById('gmailConnectorCard');
        if (gmailCard) {
            gmailCard.setAttribute('data-connector-card', c.connected ? 'connected' : 'available');
            gmailCard.classList.toggle('border-emerald-200', Boolean(c.connected));
            gmailCard.classList.toggle('ring-1', Boolean(c.connected));
            gmailCard.classList.toggle('ring-emerald-100', Boolean(c.connected));
            gmailCard.classList.toggle('border-slate-200/80', !c.connected);
        }
        const countEl = document.getElementById('connectorCount');
        if (countEl) countEl.textContent = (c.connected ? '1' : '0') + ' connected \u00b7 3 coming soon';
        badgeEl.className = 'inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium border ' + cls;

        if (c.connected && c.connected_email) {
            summaryEl.textContent = '';
            summaryEl.appendChild(document.createTextNode('Connected as '));
            const emailSpan = document.createElement('span');
            emailSpan.className = 'font-medium text-slate-800';
            emailSpan.textContent = c.connected_email;
            summaryEl.appendChild(emailSpan);
        } else if (c.connected) {
            summaryEl.textContent = 'Connected to your Google account.';
        } else {
            summaryEl.textContent = 'Let your assistant read and search your mail. It asks before sending anything.';
        }

        toolsSection?.classList.toggle('hidden', !c.connected);
        toolsSection?.classList.toggle('block', Boolean(c.connected));
        connectBtn.classList.toggle('hidden', Boolean(c.connected)); connectBtn.dataset.configured = c.configured ? '1' : '0';
        connectBtn.classList.toggle('inline-flex', !c.connected);
        reconnectBtn.classList.toggle('hidden', !(c.configured && (c.connected || ['expired', 'revoked', 'error'].includes(c.status))));
        reconnectBtn.classList.toggle('inline-flex', Boolean(c.configured && (c.connected || ['expired', 'revoked', 'error'].includes(c.status))));
        disconnectBtn.classList.toggle('hidden', !c.connected);
        disconnectBtn.classList.toggle('inline-flex', Boolean(c.connected));
        if (c.configured && setupDetails) {
            setupDetails.removeAttribute('open');
        }
    }

    let copyTimer = null;
    copyBtn?.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(redirectInput.value);
            copyBtn.textContent = 'Copied';
            if (copyTimer !== null) clearTimeout(copyTimer);
            copyTimer = setTimeout(() => { copyTimer = null; copyBtn.textContent = 'Copy'; }, 2000);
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
            const res = await fetch(apiUrl('api/connectors/google-config.php'), {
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

    let disconnectInFlight = false;
    async function doDisconnect() {
        if (disconnectInFlight) return;
        disconnectInFlight = true;
        const modalBtn = document.getElementById('modalConfirmDisconnectBtn');
        if (modalBtn) modalBtn.disabled = true;
        try {
            const res = await fetch(apiUrl('api/connectors/google-disconnect.php'), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
                body: JSON.stringify({})
            });
            const data = await res.json();
            if (!res.ok || !data.ok) {
                showFeedback(false, data.error || 'Failed to disconnect Google account.');
                return;
            }
            applyState(data.connector);
            showFeedback(true, 'Google account disconnected and tokens removed.');
        } catch {
            showFeedback(false, 'Network error while disconnecting Google account.');
        } finally {
            disconnectInFlight = false;
            if (modalBtn) modalBtn.disabled = false;
        }
    }

    document.querySelectorAll('.gmail-tool-toggle').forEach((btn) => {
        btn.addEventListener('click', async () => {
            if (btn.disabled) return;
            btn.disabled = true;
            const slug = btn.getAttribute('data-tool-toggle');
            const wasEnabled = btn.getAttribute('aria-checked') === 'true';
            const nextEnabled = !wasEnabled;
            const applyState = (enabled) => {
                btn.setAttribute('aria-checked', enabled ? 'true' : 'false');
                btn.classList.toggle('bg-emerald-700', enabled);
                btn.classList.toggle('bg-slate-300', !enabled);
                const knob = btn.querySelector('span');
                knob?.classList.toggle('translate-x-5', enabled);
                knob?.classList.toggle('translate-x-0', !enabled);
            };
            // Optimistic: flip now, disable in flight, roll back on failure.
            applyState(nextEnabled);
            try {
                const res = await fetch(apiUrl('api/tools/system-toggle.php'), {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
                    body: JSON.stringify({ tool_slug: slug, enabled: nextEnabled })
                });
                const data = await res.json();
                if (!res.ok || !data.ok) {
                    applyState(wasEnabled);
                    showFeedback(false, data.error || 'Could not update tool state.');
                    return;
                }
                showFeedback(true, 'Tool setting updated.');
            } catch {
                applyState(wasEnabled);
                showFeedback(false, 'Network error while updating tool setting.');
            } finally {
                btn.disabled = false;
            }
        });
    });

    // --- Filter pills ---
    document.querySelectorAll('[data-connector-filter]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const f = btn.getAttribute('data-connector-filter');
            document.querySelectorAll('[data-connector-filter]').forEach((b) => {
                const active = b === btn;
                b.setAttribute('aria-pressed', active ? 'true' : 'false');
                b.className = 'connector-filter px-3.5 py-1.5 text-xs font-semibold rounded-lg border transition-colors btn-tactile touch-manipulation cursor-pointer ' + (active ? 'bg-slate-900 text-white border-slate-900' : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-50');
            });
            let visible = 0;
            document.querySelectorAll('[data-connector-card]').forEach((card) => {
                const show = f === 'all' || card.getAttribute('data-connector-card') === f || (f === 'connected' && card.getAttribute('data-connector-card') === 'connected');
                card.classList.toggle('hidden', !show);
                if (show) visible++;
            });
            document.getElementById('connectorEmptyState')?.classList.toggle('hidden', visible > 0);
        });
    });

    // --- Secure Google OAuth popup ---
    const setupModal = document.getElementById('googleSetupModal');
    const disconnectModal = document.getElementById('googleDisconnectModal');
    let oauthPopup = null;
    function openGooglePopup() {
        const w = 520, h = 640;
        const left = Math.max(0, (window.screen.width - w) / 2);
        const top = Math.max(0, (window.screen.height - h) / 2);
        oauthPopup = window.open(apiUrl('api/connectors/google-connect.php?popup=1'), 'wg-google-oauth',
            `width=${w},height=${h},left=${left},top=${top},menubar=no,toolbar=no,location=yes,status=no`);
        if (!oauthPopup) { window.location.href = apiUrl('api/connectors/google-connect.php'); return; }
        oauthPopup.focus();
        showFeedback(true, 'Complete Google sign-in in the popup window.');
    }
    const onConnectorOAuthMessage = (event) => {
        if (event.origin !== window.location.origin) return;
        if (!event.data || event.data.type !== 'wg-google-oauth') return;
        try { oauthPopup?.close(); } catch {}
        showFeedback(Boolean(event.data.ok), event.data.message || (event.data.ok ? 'Google account connected.' : 'Google connection was not completed.'));
        if (event.data.ok) {
            const msg = typeof event.data.message === 'string' ? event.data.message : '';
            const emailMatch = msg.match(/\(([^)\s]+@[^)\s]+)\)/);
            const connectedEmail = (event.data.connected_email || (emailMatch ? emailMatch[1] : '') || '').trim();
            applyState({
                status: 'connected',
                connected: true,
                configured: true,
                connected_email: connectedEmail
            });
            document.getElementById('googleErrorBanner')?.classList.add('hidden');
            document.querySelector('[data-connector-filter][aria-pressed="true"]')?.click();
        }
    };
    window.addEventListener('message', onConnectorOAuthMessage);
    [connectBtn, reconnectBtn].forEach((btn) => btn?.addEventListener('click', (e) => {
        e.preventDefault();
        if (btn === connectBtn && connectBtn.dataset.configured !== '1') {
            setupModal.classList.remove('hidden');
            document.getElementById('modalClientId')?.focus();
            return;
        }
        openGooglePopup();
    }));
    document.querySelectorAll('[data-close-setup]').forEach((el) => el.addEventListener('click', () => setupModal.classList.add('hidden')));
    document.getElementById('googleSetupModalForm')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const saveBtn = document.getElementById('modalSaveBtn');
        saveBtn.disabled = true; saveBtn.textContent = 'Saving…';
        try {
            const res = await fetch(apiUrl('api/connectors/google-config.php'), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
                body: JSON.stringify({ client_id: document.getElementById('modalClientId').value.trim(), client_secret: document.getElementById('modalClientSecret').value.trim() })
            });
            const data = await res.json();
            if (!res.ok || !data.ok) { showFeedback(false, data.error || 'Failed to save Google OAuth credentials.'); return; }
            document.getElementById('modalClientSecret').value = '';
            connectBtn.dataset.configured = '1';
            applyState(data.connector);
            setupModal.classList.add('hidden');
            openGooglePopup();
        } catch { showFeedback(false, 'Network error while saving Google OAuth credentials.'); }
        finally { saveBtn.disabled = false; saveBtn.textContent = 'Save & Connect with Google'; }
    });
    // Disconnect via modal
    disconnectBtn?.addEventListener('click', () => disconnectModal.classList.remove('hidden'));
    document.querySelectorAll('[data-close-disconnect]').forEach((el) => el.addEventListener('click', () => disconnectModal.classList.add('hidden')));
    document.getElementById('modalConfirmDisconnectBtn')?.addEventListener('click', () => {
        disconnectModal.classList.add('hidden');
        doDisconnect();
    });
    const onConnectorKeydown = (e) => {
        if (e.key === 'Escape') { setupModal?.classList.add('hidden'); disconnectModal?.classList.add('hidden'); }
    };
    document.addEventListener('keydown', onConnectorKeydown);

    if (window.WGNavShell && typeof window.WGNavShell.registerCleanup === 'function') {
        window.WGNavShell.registerCleanup(() => {
            window.removeEventListener('message', onConnectorOAuthMessage);
            document.removeEventListener('keydown', onConnectorKeydown);
            if (feedback && feedback._t) {
                clearTimeout(feedback._t);
                feedback._t = null;
            }
            if (copyTimer !== null) {
                clearTimeout(copyTimer);
                copyTimer = null;
            }
        });
    }
})();
</script>
