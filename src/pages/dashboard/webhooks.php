    <!-- Page Header -->
    <div class="flex flex-wrap items-center justify-between gap-3 mb-5">
        <h1 class="text-xl sm:text-2xl font-bold text-slate-900 tracking-tight">Webhooks</h1>
        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md text-meta font-semibold bg-white border border-slate-200/80 text-slate-700 shadow-subtle">
            <span id="webhookEnabledDot" class="w-1.5 h-1.5 rounded-full <?= $webhookEnabled ? 'bg-emerald-500' : 'bg-slate-400' ?>"></span>
            <span id="webhookEnabledBadge"><?= $webhookEnabled ? 'Active' : 'Disabled' ?></span>
        </span>
    </div>

    <!-- Webhook Settings & Payload -->
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-5">
        <section class="lg:col-span-2 min-w-0 bg-white rounded-xl border border-slate-200/80 shadow-card p-4 sm:p-6">
            <h2 class="text-body-sm font-bold text-slate-900 tracking-tight mb-4">Endpoint Configuration</h2>

            <div id="newWebhookSecretBanner" class="mb-4 p-3.5 bg-emerald-50/80 border border-emerald-200 rounded-lg<?= $newWebhookSecret ? '' : ' hidden' ?>">
                <div class="text-meta font-bold text-emerald-950 mb-1.5">New Signing Secret</div>
                <input id="newWebhookSecretInput" readonly value="<?= e((string) ($newWebhookSecret ?? '')) ?>" onclick="this.select()" class="block w-full px-3 py-1.5 text-xs border border-emerald-300 rounded-md bg-white text-slate-800 font-mono shadow-subtle cursor-copy" title="Click to select">
                <p class="text-meta text-emerald-700 mt-1">Copy this secret now to verify HMAC signatures.</p>
            </div>

            <form id="webhookSettingsForm" method="post" action="<?= e(base_url('index.php?page=webhook')) ?>" autocomplete="off" class="space-y-4">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">

                <div>
                    <label class="block text-meta font-semibold text-slate-700 mb-1">Target URL (HTTPS)</label>
                    <input id="webhookTargetUrl" name="target_url" type="url" autocomplete="off" data-lpignore="true" data-1p-ignore="true" placeholder="https://example.com/webhook" value="<?= e($webhook['target_url'] ?? '') ?>" class="block w-full px-3 py-2 text-xs placeholder:text-meta placeholder:text-slate-500 border border-slate-200 rounded-lg bg-white shadow-subtle focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500 font-mono">
                </div>

                <div>
                    <label class="block text-meta font-semibold text-slate-700 mb-1">Payload Format</label>
                    <select id="webhookFormatSelect" name="format" class="block w-full sm:w-72 px-3 py-2 text-xs border border-slate-200 rounded-lg bg-white shadow-subtle focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500">
                        <option value="gateway" <?= (($webhook['format'] ?? 'gateway') !== 'meta') ? 'selected' : '' ?>>WhatsGateway (default)</option>
                        <option value="meta" <?= (($webhook['format'] ?? 'gateway') === 'meta') ? 'selected' : '' ?>>Meta WhatsApp Cloud API</option>
                    </select>
                    <p class="text-meta text-slate-500 mt-1">Meta format sends entry[].changes[] payloads signed with X-Hub-Signature-256, for CRMs expecting Meta webhooks.</p>
                </div>

                <div>
                    <label class="block text-meta font-semibold text-slate-700 mb-1">Signing Secret (HMAC-SHA256)</label>
                    <input id="webhookSecretInput" name="secret" type="text" autocomplete="off" data-lpignore="true" data-1p-ignore="true" data-bwignore="true" placeholder="<?= !empty($hasWebhookSecret) ? '•••••••• (secret configured — leave blank to keep)' : 'Enter signing secret or check Rotate below' ?>" value="" class="secret-mask block w-full px-3 py-2 text-xs placeholder:text-meta placeholder:text-slate-500 border border-slate-200 rounded-lg bg-white shadow-subtle focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500 font-mono">
                </div>

                <div class="space-y-2.5 pt-2 border-t border-slate-100">
                    <label class="flex items-center gap-2 cursor-pointer select-none">
                        <input id="webhookRotateSecret" name="rotate_secret" type="checkbox" class="w-4 h-4 rounded border-slate-300 text-slate-900 focus:ring-slate-900 cursor-pointer">
                        <span class="text-xs font-medium text-slate-700">Rotate signing secret on save</span>
                    </label>
                    <label class="flex items-center gap-2 cursor-pointer select-none">
                        <input id="webhookEnabledToggle" name="enabled" type="checkbox" <?= !empty($webhook['enabled']) ? 'checked' : '' ?> class="w-4 h-4 rounded border-slate-300 text-emerald-700 focus:ring-emerald-500 cursor-pointer">
                        <span class="text-xs font-medium text-slate-700">Enable webhook delivery</span>
                    </label>
                </div>

                <?php $needsWebhookReauth = !has_recent_reauth($_SESSION) && !empty($user['password_hash']); ?>
                <div id="webhookReauthWrap" class="<?= $needsWebhookReauth ? '' : 'hidden' ?>">
                    <label for="webhookCurrentPassword" class="block text-meta font-semibold text-slate-700 mb-1">Current Password (Required to update webhook)</label>
                    <input id="webhookCurrentPassword" name="current_password" type="password" <?= $needsWebhookReauth ? 'required' : '' ?> autocomplete="current-password" placeholder="Confirm account password" class="block w-full sm:w-72 px-3 py-1.5 text-xs border border-slate-200 rounded-lg bg-white">
                </div>

                <div class="pt-2">
                    <button type="submit" class="w-full sm:w-auto px-4 py-2 text-xs font-bold text-white bg-emerald-700 hover:bg-emerald-800 rounded-lg shadow-subtle transition btn-tactile active:scale-[0.98] cursor-pointer touch-manipulation">
                        Save Settings
                    </button>
                </div>
            </form>
        </section>

        <!-- Payload Reference -->
        <section class="min-w-0 bg-white rounded-xl border border-slate-200/80 shadow-card p-4 sm:p-5">
            <h2 class="text-body-sm font-bold text-slate-900 tracking-tight mb-1">Payload</h2>
            <p class="text-meta text-slate-500 mb-3">Events: <code class="font-mono text-slate-700">sent</code>, <code class="font-mono text-slate-700">delivered</code>, <code class="font-mono text-slate-700">failed</code></p>
            <div class="bg-slate-900 rounded-lg p-3 text-meta font-mono text-slate-300 overflow-x-auto leading-relaxed border border-slate-800">
<pre>{
  <span class="text-emerald-400">"event"</span>: <span class="text-amber-300">"message.sent"</span>,
  <span class="text-emerald-400">"message_id"</span>: <span class="text-slate-600">1042</span>,
  <span class="text-emerald-400">"recipient"</span>: <span class="text-amber-300">"+919876543210"</span>,
  <span class="text-emerald-400">"status"</span>: <span class="text-amber-300">"sent"</span>,
  <span class="text-emerald-400">"timestamp"</span>: <span class="text-amber-300">"<?= date('c') ?>"</span>
}</pre>
            </div>
            <p class="text-meta text-slate-500 mt-2.5 font-mono truncate">Header: X-WhatsGateway-Signature</p>
        </section>
    </div>

<script>
// Pessimistic AJAX JSON save (secret rotation + re-auth stay server-authoritative).
(() => {
    const toggle = document.getElementById('webhookEnabledToggle');
    const badge = document.getElementById('webhookEnabledBadge');
    const dot = document.getElementById('webhookEnabledDot');
    const form = document.getElementById('webhookSettingsForm');
    const targetInput = document.getElementById('webhookTargetUrl');
    const formatSelect = document.getElementById('webhookFormatSelect');
    const secretInput = document.getElementById('webhookSecretInput');
    const rotateCheckbox = document.getElementById('webhookRotateSecret');
    const secretBanner = document.getElementById('newWebhookSecretBanner');
    const secretBannerInput = document.getElementById('newWebhookSecretInput');
    const reauthWrap = document.getElementById('webhookReauthWrap');
    const reauthInput = document.getElementById('webhookCurrentPassword');
    const toast = (msg, type) => {
        if (typeof window.showToast === 'function') window.showToast(msg, type);
    };

    let savedEnabled = Boolean(toggle?.checked);

    const applyBadge = (enabled, pending) => {
        if (badge) {
            badge.textContent = (enabled ? 'Active' : 'Disabled') + (pending ? ' (pending save)' : '');
        }
        if (dot) {
            dot.className = 'w-1.5 h-1.5 rounded-full ' + (enabled ? 'bg-emerald-500' : 'bg-slate-400');
        }
    };

    toggle?.addEventListener('change', () => {
        applyBadge(toggle.checked, toggle.checked !== savedEnabled);
    });

    form?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const btn = form.querySelector('button[type="submit"]');
        const origText = btn ? btn.textContent.trim() : 'Save Settings';
        if (btn) { btn.disabled = true; btn.textContent = 'Saving…'; }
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
            if (data.requires_reauth) {
                if (reauthWrap) reauthWrap.classList.remove('hidden');
                if (reauthInput) { reauthInput.required = true; reauthInput.focus(); }
                throw new Error(data.error || 'Please enter your current password to update webhook.');
            }
            if (!res.ok || data.ok === false) {
                throw new Error(data.error || 'Could not save webhook settings.');
            }

            if (data.webhook) {
                savedEnabled = Boolean(data.webhook.enabled);
                if (toggle) toggle.checked = savedEnabled;
                if (targetInput && typeof data.webhook.target_url === 'string') {
                    targetInput.value = data.webhook.target_url;
                }
                if (formatSelect && typeof data.webhook.format === 'string') {
                    formatSelect.value = data.webhook.format;
                }
                if (secretInput) {
                    secretInput.value = '';
                    secretInput.placeholder = data.webhook.has_secret
                        ? '•••••••• (secret configured — leave blank to keep)'
                        : 'Enter signing secret or check Rotate below';
                }
                applyBadge(savedEnabled, false);
            }
            if (rotateCheckbox) rotateCheckbox.checked = false;
            if (data.new_secret && secretBanner && secretBannerInput) {
                secretBannerInput.value = data.new_secret;
                secretBanner.classList.remove('hidden');
            }
            if (reauthWrap && reauthInput) {
                reauthInput.value = '';
                reauthInput.required = false;
                reauthWrap.classList.add('hidden');
            }
            toast(data.message || 'Webhook settings saved.', 'success');
        } catch (err) {
            applyBadge(savedEnabled, toggle ? toggle.checked !== savedEnabled : false);
            toast(err?.message || 'Could not save webhook settings.', 'error');
        } finally {
            if (btn) { btn.disabled = false; btn.textContent = origText; }
        }
    });
})();
</script>
