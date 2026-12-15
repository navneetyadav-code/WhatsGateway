<?php

declare(strict_types=1);

$status = (string) ($googleConnector['status'] ?? 'not_configured');
$isConnected = !empty($googleConnector['connected']);
$isConfigured = !empty($googleConnector['configured']);
$connectedEmail = (string) ($googleConnector['connected_email'] ?? '');
$gmailEnabled = !empty($googleConnector['gmail_enabled']);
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

<div class="max-w-4xl mx-auto space-y-6">
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold text-slate-900 tracking-tight">Connectors</h1>
            <p class="text-sm text-slate-500 mt-1">Connect your personal accounts with encrypted OAuth tokens for Personal Assistant tools.</p>
        </div>
    </div>

    <div id="connectorFeedback" class="hidden rounded-xl border px-4 py-3 text-sm font-medium"></div>

    <!-- Google Unified Connector Card (Gmail + Calendar) -->
    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-sm overflow-hidden">
        <div class="p-6 border-b border-slate-100 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
            <div class="flex items-start gap-4">
                <div class="w-12 h-12 rounded-xl bg-slate-50 border border-slate-200 flex items-center justify-center shrink-0">
                    <span class="text-lg font-bold text-slate-800">G</span>
                </div>
                <div>
                    <div class="flex items-center gap-2.5 flex-wrap">
                        <h2 class="text-lg font-semibold text-slate-900">Google</h2>
                        <span id="googleStatusBadge" class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium border <?= htmlspecialchars($badge['cls'], ENT_QUOTES, 'UTF-8') ?>">
                            <?= htmlspecialchars($badge['label'], ENT_QUOTES, 'UTF-8') ?>
                        </span>
                    </div>
                    <p id="googleAccountSummary" class="text-sm text-slate-500 mt-1">
                        <?php if ($isConnected && $connectedEmail !== ''): ?>
                            Connected as <span class="font-medium text-slate-800"><?= htmlspecialchars($connectedEmail, ENT_QUOTES, 'UTF-8') ?></span>
                        <?php elseif ($isConnected): ?>
                            Connected to your Google account.
                        <?php elseif ($isConfigured): ?>
                            OAuth credentials saved. Click Connect Google to authorize read-only Gmail access.
                        <?php else: ?>
                            Add your Google Cloud OAuth Client ID and Client Secret below to get started.
                        <?php endif; ?>
                    </p>
                </div>
            </div>

            <div class="flex items-center gap-2.5 shrink-0">
                <a id="googleConnectBtn"
                   href="/api/connectors/google-connect.php"
                   class="<?= ($isConfigured && !$isConnected) ? 'inline-flex' : 'hidden' ?> items-center justify-center px-4 py-2.5 rounded-xl text-sm font-semibold bg-emerald-600 text-white hover:bg-emerald-700 transition-colors shadow-sm">
                    Connect Google
                </a>
                <a id="googleReconnectBtn"
                   href="/api/connectors/google-connect.php"
                   class="<?= ($isConnected || in_array($status, ['expired', 'revoked', 'error'], true)) && $isConfigured ? 'inline-flex' : 'hidden' ?> items-center justify-center px-3.5 py-2.5 rounded-xl text-sm font-medium border border-slate-200 text-slate-700 hover:bg-slate-50 transition-colors">
                    Reconnect
                </a>
                <button id="googleDisconnectBtn"
                        type="button"
                        class="<?= $isConnected ? 'inline-flex' : 'hidden' ?> items-center justify-center px-3.5 py-2.5 rounded-xl text-sm font-medium border border-rose-200 text-rose-700 hover:bg-rose-50 transition-colors cursor-pointer">
                    Disconnect
                </button>
            </div>
        </div>

        <!-- Inline Disconnect Confirmation -->
        <div id="googleDisconnectConfirm" class="hidden px-6 py-4 bg-rose-50/70 border-b border-rose-100 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <p class="text-sm text-rose-800">Revoke Google access and remove stored OAuth tokens for this account?</p>
            <div class="flex items-center gap-2 shrink-0">
                <button id="googleConfirmDisconnectBtn" type="button" class="px-3.5 py-1.5 rounded-lg text-xs font-semibold bg-rose-600 text-white hover:bg-rose-700 cursor-pointer">
                    Confirm Disconnect
                </button>
                <button id="googleCancelDisconnectBtn" type="button" class="px-3.5 py-1.5 rounded-lg text-xs font-medium border border-slate-200 bg-white text-slate-700 hover:bg-slate-50 cursor-pointer">
                    Cancel
                </button>
            </div>
        </div>

        <?php if ($lastError !== ''): ?>
        <div id="googleErrorBanner" class="px-6 py-3 bg-rose-50 border-b border-rose-100 text-xs text-rose-700">
            Last connector error: <?= htmlspecialchars($lastError, ENT_QUOTES, 'UTF-8') ?>
        </div>
        <?php endif; ?>

        <!-- Sub-status inside Google Card (Gmail + Calendar) -->
        <div class="p-6 bg-slate-50/60 border-b border-slate-100 grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div class="rounded-xl bg-white border border-slate-200/80 p-4 flex items-center justify-between">
                <div>
                    <div class="text-sm font-semibold text-slate-900">Gmail</div>
                    <div class="text-xs text-slate-500 mt-0.5">Email search, read &amp; draft-confirmed send (<code class="text-[11px] bg-slate-100 px-1 py-0.5 rounded">gmail.readonly</code>, <code class="text-[11px] bg-slate-100 px-1 py-0.5 rounded">gmail.send</code>)</div>
                </div>
                <span id="gmailSubStatus" class="text-xs font-medium px-2.5 py-1 rounded-full <?= $gmailEnabled ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600' ?>">
                    <?= $gmailEnabled ? 'Active' : 'Inactive' ?>
                </span>
            </div>
            <div class="rounded-xl bg-white border border-slate-200/80 p-4 flex items-center justify-between">
                <div>
                    <div class="text-sm font-semibold text-slate-900">Google Calendar</div>
                    <div class="text-xs text-slate-500 mt-0.5">Shares the same Google OAuth connection</div>
                </div>
                <span class="text-xs font-medium px-2.5 py-1 rounded-full bg-slate-100 text-slate-600">
                    <?= htmlspecialchars((string) ($googleConnector['calendar_status'] ?? 'Phase 2 (Coming Soon)'), ENT_QUOTES, 'UTF-8') ?>
                </span>
            </div>
        </div>

        <!-- OAuth Client Credentials Form -->
        <div class="p-6 space-y-5">
            <div class="rounded-xl border border-amber-200 bg-amber-50/70 px-4 py-3 text-xs text-amber-900">
                <strong>Setup note:</strong> Keep your Google Cloud OAuth app in <strong>Production / Personal</strong> publishing status (avoid <em>Testing</em> mode, where refresh tokens expire after 7 days).
            </div>

            <div>
                <label class="block text-xs font-medium text-slate-600 mb-1.5">Authorized Redirect URI (add this in Google Cloud Console)</label>
                <div class="flex items-center gap-2">
                    <input id="googleRedirectUri" type="text" readonly value="<?= htmlspecialchars($googleRedirectUri, ENT_QUOTES, 'UTF-8') ?>"
                           class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3.5 py-2 text-xs font-mono text-slate-700">
                    <button id="copyRedirectUriBtn" type="button"
                            class="px-3.5 py-2 rounded-xl border border-slate-200 text-xs font-medium text-slate-700 hover:bg-slate-50 shrink-0 cursor-pointer">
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
                               class="w-full rounded-xl border border-slate-200 px-3.5 py-2.5 text-sm text-slate-900 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-500/20 outline-none">
                    </div>
                    <div>
                        <label for="googleClientSecret" class="block text-xs font-medium text-slate-700 mb-1.5">
                            Google OAuth Client Secret <?= $isConfigured ? '<span class="text-slate-400 font-normal">(leave blank to keep existing)</span>' : '' ?>
                        </label>
                        <input id="googleClientSecret" name="client_secret" type="password" <?= $isConfigured ? '' : 'required' ?>
                               placeholder="<?= $isConfigured ? '••••••••••••••••' : 'Enter Client Secret' ?>"
                               autocomplete="new-password"
                               class="w-full rounded-xl border border-slate-200 px-3.5 py-2.5 text-sm text-slate-900 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-500/20 outline-none">
                    </div>
                </div>
                <div class="flex items-center justify-end">
                    <button id="saveGoogleConfigBtn" type="submit"
                            class="px-4 py-2.5 rounded-xl text-sm font-semibold bg-slate-900 text-white hover:bg-slate-800 transition-colors cursor-pointer">
                        Save OAuth Credentials
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
(() => {
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const feedback = document.getElementById('connectorFeedback');
    const badgeEl = document.getElementById('googleStatusBadge');
    const summaryEl = document.getElementById('googleAccountSummary');
    const gmailSubEl = document.getElementById('gmailSubStatus');
    const connectBtn = document.getElementById('googleConnectBtn');
    const reconnectBtn = document.getElementById('googleReconnectBtn');
    const disconnectBtn = document.getElementById('googleDisconnectBtn');
    const disconnectConfirm = document.getElementById('googleDisconnectConfirm');
    const confirmDisconnectBtn = document.getElementById('googleConfirmDisconnectBtn');
    const cancelDisconnectBtn = document.getElementById('googleCancelDisconnectBtn');
    const configForm = document.getElementById('googleOAuthConfigForm');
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
            (ok ? 'bg-emerald-50 border-emerald-200 text-emerald-800' : 'bg-rose-50 border-rose-200 text-rose-800');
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
        } else if (c.configured) {
            summaryEl.textContent = 'OAuth credentials saved. Click Connect Google to authorize read-only Gmail access.';
        } else {
            summaryEl.textContent = 'Add your Google Cloud OAuth Client ID and Client Secret below to get started.';
        }

        gmailSubEl.textContent = c.gmail_enabled ? 'Active' : 'Inactive';
        gmailSubEl.className = 'text-xs font-medium px-2.5 py-1 rounded-full ' +
            (c.gmail_enabled ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600');

        connectBtn.classList.toggle('hidden', !(c.configured && !c.connected));
        connectBtn.classList.toggle('inline-flex', Boolean(c.configured && !c.connected));
        reconnectBtn.classList.toggle('hidden', !(c.configured && (c.connected || ['expired', 'revoked', 'error'].includes(c.status))));
        reconnectBtn.classList.toggle('inline-flex', Boolean(c.configured && (c.connected || ['expired', 'revoked', 'error'].includes(c.status))));
        disconnectBtn.classList.toggle('hidden', !c.connected);
        disconnectBtn.classList.toggle('inline-flex', Boolean(c.connected));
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
        } catch (err) {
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
})();
</script>
