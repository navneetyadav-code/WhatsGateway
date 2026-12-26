<?php
declare(strict_types=1);
/** CRM Campaigns (Phase 3 step 2): opted-in-only WhatsApp campaigns via the existing queue. */
$roleBadgeClass = static fn(string $role): string => match (CrmPermissions::normalizeRole($role)) {
    CrmPermissions::ROLE_OWNER => 'bg-slate-900 text-white border-slate-900',
    CrmPermissions::ROLE_SUPERVISOR => 'bg-sky-50 text-sky-800 border-sky-200',
    default => 'bg-emerald-50 text-emerald-800 border-emerald-200',
};
$statusBadgeClass = static fn(string $status): string => match ($status) {
    'sending' => 'bg-emerald-50 text-emerald-800 border-emerald-200',
    'scheduled' => 'bg-sky-50 text-sky-800 border-sky-200',
    'paused' => 'bg-amber-50 text-amber-800 border-amber-200',
    'completed' => 'bg-slate-900 text-white border-slate-900',
    'cancelled' => 'bg-rose-50 text-rose-800 border-rose-200',
    default => 'bg-slate-100 text-slate-700 border-slate-200',
};
$audienceLabel = static function (array $campaign) use ($crmCampaignTags): string {
    if (($campaign['audience_type'] ?? '') === 'tag') {
        foreach ($crmCampaignTags as $tag) {
            if ((int) $tag['id'] === (int) ($campaign['tag_id'] ?? 0)) {
                return 'Tag: ' . $tag['name'];
            }
        }
        return 'Tag';
    }
    if (($campaign['audience_type'] ?? '') === 'selected') {
        return 'Selected contacts (' . count($campaign['contact_ids'] ?? []) . ')';
    }
    return 'All opted-in contacts';
};
$campaignsInitJson = json_encode([
    'can_manage' => $crmCanManageCampaigns,
    'has_active' => $crmCampaignHasActive,
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
?>
<div id="crmCampaignsPage" class="space-y-5"
     data-csrf="<?= e(csrf_token()) ?>"
     data-can-manage="<?= $crmCanManageCampaigns ? '1' : '0' ?>"
     data-list-url="<?= e(base_url('index.php?page=crm-campaigns-list')) ?>"
     data-create-url="<?= e(base_url('index.php?page=crm-campaigns-create')) ?>"
     data-preview-url="<?= e(base_url('index.php?page=crm-campaigns-preview')) ?>"
     data-start-url="<?= e(base_url('index.php?page=crm-campaigns-start')) ?>"
     data-pause-url="<?= e(base_url('index.php?page=crm-campaigns-pause')) ?>"
     data-cancel-url="<?= e(base_url('index.php?page=crm-campaigns-cancel')) ?>"
     data-delete-url="<?= e(base_url('index.php?page=crm-campaigns-delete')) ?>"
     data-dispatch-url="<?= e(base_url('index.php?page=crm-campaigns-dispatch')) ?>"
     data-config="<?= e($campaignsInitJson !== false ? $campaignsInitJson : '{}') ?>">

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <div class="flex items-center gap-2.5 flex-wrap">
                <h1 class="text-xl font-bold text-slate-900 tracking-tight">Campaigns</h1>
                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-bold border <?= $roleBadgeClass($crmRole) ?>">
                    Your role: <?= e(CrmPermissions::roleLabel($crmRole)) ?>
                </span>
            </div>
            <p class="text-sm text-slate-600 mt-1">
                Send to opted-in contacts of <span class="font-semibold text-slate-800"><?= e($crmTenantName) ?></span> only.
                Opted-out contacts are always skipped, and sending is rate-limited to protect your number.
            </p>
        </div>
        <div class="flex items-center gap-2 flex-wrap shrink-0">
            <?php if (count($crmWorkspaces) > 1): ?>
            <form method="post" action="<?= e(base_url('index.php?page=crm-team-switch')) ?>" class="flex items-center gap-1.5">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="redirect" value="crm-campaigns">
                <label class="sr-only" for="campaignsWorkspaceSwitch">Switch CRM workspace</label>
                <select id="campaignsWorkspaceSwitch" name="tenant_user_id" onchange="this.form.submit()"
                        class="w-auto px-2.5 py-2 text-xs font-semibold border border-slate-300 rounded-lg bg-white text-slate-800">
                    <?php foreach ($crmWorkspaces as $ws): ?>
                        <option value="<?= (int) $ws['tenant_user_id'] ?>" <?= (int) $ws['tenant_user_id'] === (int) $crmTenantUserId ? 'selected' : '' ?>>
                            <?= e((string) $ws['tenant_name']) ?> (<?= e(CrmPermissions::roleLabel((string) $ws['role'])) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </form>
            <?php endif; ?>
            <a href="<?= e(base_url('index.php?page=crm')) ?>"
               class="inline-flex items-center px-3 py-2 text-xs font-semibold text-slate-800 bg-white border border-slate-300 rounded-lg hover:bg-slate-50 transition-colors">
                ← Inbox
            </a>
        </div>
    </div>

    <?php if (!$crmCampaignsTableReady): ?>
        <div role="alert" class="p-4 rounded-xl bg-amber-50 border border-amber-200 text-amber-900 text-sm font-medium">
            Database migration <strong>065_crm_campaigns.sql</strong> has not been applied yet. Run migrations to enable campaigns.
        </div>
    <?php endif; ?>

    <div id="crmCampaignsAlert" role="status" aria-live="polite" hidden class="p-3.5 rounded-xl border text-sm font-medium"></div>

    <?php if ($crmCanManageCampaigns): ?>
    <section class="bg-white border border-slate-200 rounded-xl p-4 shadow-sm" aria-label="Create campaign">
        <h2 class="text-sm font-bold text-slate-900 mb-3">New Campaign</h2>
        <form id="crmCampaignForm" method="post" action="<?= e(base_url('index.php?page=crm-campaigns-create')) ?>" class="grid grid-cols-1 lg:grid-cols-2 gap-3">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1" for="crmCampaignName">Campaign name</label>
                <input id="crmCampaignName" name="name" required maxlength="120" placeholder="e.g. Diwali offer"
                       class="w-full px-3 py-2 text-sm border border-slate-300 rounded-lg text-slate-900">
            </div>
            <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1" for="crmCampaignAudience">Audience</label>
                <select id="crmCampaignAudience" name="audience_type"
                        class="w-full px-3 py-2 text-sm border border-slate-300 rounded-lg bg-white text-slate-900">
                    <option value="all_opted_in">All opted-in contacts</option>
                    <option value="tag">Contacts with a tag</option>
                    <option value="selected">Selected contacts</option>
                </select>
            </div>
            <div id="crmCampaignTagWrap" hidden>
                <label class="block text-xs font-semibold text-slate-700 mb-1" for="crmCampaignTag">Tag</label>
                <select id="crmCampaignTag" name="tag_id"
                        class="w-full px-3 py-2 text-sm border border-slate-300 rounded-lg bg-white text-slate-900">
                    <option value="">Choose a tag…</option>
                    <?php foreach ($crmCampaignTags as $tag): ?>
                        <option value="<?= (int) $tag['id'] ?>"><?= e($tag['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <?php if ($crmCampaignTags === []): ?>
                    <p class="text-xs text-slate-500 mt-1">No tags yet. Tag contacts from the CRM inbox first.</p>
                <?php endif; ?>
            </div>
            <div id="crmCampaignSelectedWrap" hidden>
                <label class="block text-xs font-semibold text-slate-700 mb-1">Selected contacts (opted-in only)</label>
                <div class="max-h-36 overflow-y-auto border border-slate-300 rounded-lg p-2 space-y-1">
                    <?php if ($crmCampaignContacts === []): ?>
                        <p class="text-xs text-slate-500">No opted-in contacts yet.</p>
                    <?php endif; ?>
                    <?php foreach ($crmCampaignContacts as $contact): ?>
                        <label class="flex items-center gap-2 text-sm text-slate-800">
                            <input type="checkbox" name="contact_ids[]" value="<?= (int) $contact['id'] ?>" class="crm-campaign-contact">
                            <span class="truncate"><?= e($contact['name']) ?> · <?= e($contact['phone']) ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="lg:col-span-2">
                <label class="block text-xs font-semibold text-slate-700 mb-1" for="crmCampaignMessage">Message</label>
                <textarea id="crmCampaignMessage" name="message_body" required maxlength="4096" rows="4"
                          placeholder="Hi {name}, …  ({name} and {phone} are replaced per contact)"
                          class="w-full px-3 py-2 text-sm border border-slate-300 rounded-lg text-slate-900"></textarea>
            </div>
            <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1" for="crmCampaignSchedule">Schedule (optional)</label>
                <input id="crmCampaignSchedule" name="scheduled_at" type="datetime-local"
                       class="w-full px-3 py-2 text-sm border border-slate-300 rounded-lg text-slate-900">
                <p class="text-xs text-slate-500 mt-1">Leave empty to start manually.</p>
            </div>
            <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1" for="crmCampaignRate">Rate limit (messages per minute, max 20)</label>
                <input id="crmCampaignRate" name="rate_per_minute" type="number" min="1" max="20" value="10"
                       class="w-full px-3 py-2 text-sm border border-slate-300 rounded-lg text-slate-900">
                <p class="text-xs text-slate-500 mt-1">Lower is safer for your WhatsApp number.</p>
            </div>
            <div class="lg:col-span-2 flex items-center gap-2 flex-wrap">
                <button type="button" id="crmCampaignPreviewBtn"
                        class="px-4 py-2 text-sm font-semibold text-slate-800 bg-white border border-slate-300 rounded-lg hover:bg-slate-50 cursor-pointer">
                    Preview audience
                </button>
                <button type="submit" <?= $crmCampaignsTableReady ? '' : 'disabled' ?>
                        class="px-4 py-2 text-sm font-bold text-white bg-emerald-700 hover:bg-emerald-800 disabled:bg-slate-300 disabled:cursor-not-allowed rounded-lg cursor-pointer">
                    Create campaign
                </button>
                <p id="crmCampaignPreview" class="text-sm text-slate-700" aria-live="polite"></p>
            </div>
        </form>
    </section>
    <?php else: ?>
    <p class="text-sm text-slate-600 bg-white border border-slate-200 rounded-xl p-4">
        Agents can view campaigns. Owners and supervisors create and send them.
    </p>
    <?php endif; ?>

    <section class="bg-white border border-slate-200 rounded-xl shadow-sm overflow-hidden" aria-label="Campaign list">
        <div class="px-4 py-3 border-b border-slate-200 flex items-center justify-between">
            <h2 class="text-sm font-bold text-slate-900">Your campaigns</h2>
            <button type="button" id="crmCampaignsRefresh"
                    class="text-xs font-semibold text-slate-700 hover:text-slate-900 cursor-pointer">Refresh</button>
        </div>
        <div id="crmCampaignsList" class="divide-y divide-slate-100">
            <?php if ($crmCampaigns === []): ?>
                <p class="p-6 text-sm text-slate-600 text-center">No campaigns yet. Create your first campaign above.</p>
            <?php endif; ?>
            <?php foreach ($crmCampaigns as $campaign): ?>
                <?php $stats = $campaign['stats']; $total = max(0, (int) $stats['total']); $done = (int) $stats['sent'] + (int) $stats['failed'] + (int) $stats['skipped_optout'] + (int) $stats['cancelled']; ?>
                <article class="p-4" data-campaign-id="<?= (int) $campaign['id'] ?>">
                    <div class="flex items-start justify-between gap-3 flex-wrap">
                        <div class="min-w-0">
                            <h3 class="text-sm font-bold text-slate-900 truncate"><?= e((string) $campaign['name']) ?></h3>
                            <p class="text-xs text-slate-600 mt-0.5">
                                <?= e($audienceLabel($campaign)) ?> · <?= (int) $campaign['rate_per_minute'] ?>/min
                                <?php if (!empty($campaign['scheduled_at'])): ?> · Scheduled <?= e((string) $campaign['scheduled_at']) ?><?php endif; ?>
                            </p>
                            <p class="text-sm text-slate-700 mt-1 line-clamp-2"><?= e((string) $campaign['message_body']) ?></p>
                        </div>
                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-bold border <?= $statusBadgeClass((string) $campaign['status']) ?>">
                            <?= e(ucfirst((string) $campaign['status'])) ?>
                        </span>
                    </div>
                    <?php if ($total > 0): ?>
                    <div class="mt-3">
                        <div class="h-2 rounded-full bg-slate-100 overflow-hidden" role="progressbar"
                             aria-valuenow="<?= $done ?>" aria-valuemin="0" aria-valuemax="<?= $total ?>">
                            <div class="h-full bg-emerald-600" style="width: <?= $total > 0 ? (int) round($done * 100 / $total) : 0 ?>%"></div>
                        </div>
                        <p class="text-xs text-slate-600 mt-1.5">
                            <?= (int) $stats['sent'] ?> sent · <?= (int) $stats['queued'] ?> queued · <?= (int) $stats['pending'] ?> pending ·
                            <?= (int) $stats['failed'] ?> failed · <?= (int) $stats['skipped_optout'] ?> skipped (opt-out) of <?= $total ?>
                            <?php if ((int) $campaign['skipped_optout_count'] > 0): ?> · <?= (int) $campaign['skipped_optout_count'] ?> opted-out excluded at start<?php endif; ?>
                        </p>
                    </div>
                    <?php endif; ?>
                    <?php if ($crmCanManageCampaigns): ?>
                    <div class="mt-3 flex items-center gap-2 flex-wrap">
                        <?php if (in_array($campaign['status'], ['draft', 'scheduled', 'paused'], true)): ?>
                            <button type="button" data-campaign-action="start" data-campaign-id="<?= (int) $campaign['id'] ?>"
                                    class="px-3 py-1.5 text-xs font-bold text-white bg-emerald-700 hover:bg-emerald-800 rounded-lg cursor-pointer">
                                <?= $campaign['status'] === 'paused' ? 'Resume' : 'Start sending' ?>
                            </button>
                        <?php endif; ?>
                        <?php if ($campaign['status'] === 'sending'): ?>
                            <button type="button" data-campaign-action="pause" data-campaign-id="<?= (int) $campaign['id'] ?>"
                                    class="px-3 py-1.5 text-xs font-semibold text-slate-800 bg-white border border-slate-300 rounded-lg hover:bg-slate-50 cursor-pointer">Pause</button>
                        <?php endif; ?>
                        <?php if (in_array($campaign['status'], ['draft', 'scheduled', 'sending', 'paused'], true)): ?>
                            <button type="button" data-campaign-action="cancel" data-campaign-id="<?= (int) $campaign['id'] ?>"
                                    class="px-3 py-1.5 text-xs font-semibold text-rose-700 bg-white border border-rose-200 rounded-lg hover:bg-rose-50 cursor-pointer">Cancel</button>
                        <?php endif; ?>
                        <?php if (in_array($campaign['status'], ['draft', 'cancelled', 'completed'], true)): ?>
                            <button type="button" data-campaign-action="delete" data-campaign-id="<?= (int) $campaign['id'] ?>"
                                    class="px-3 py-1.5 text-xs font-semibold text-slate-600 bg-white border border-slate-300 rounded-lg hover:bg-slate-50 cursor-pointer">Delete</button>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
        </div>
    </section>
</div>
<script>
(() => {
    const root = document.getElementById('crmCampaignsPage');
    if (!root) return;
    const csrf = root.dataset.csrf || '';
    const canManage = root.dataset.canManage === '1';
    let cfg = {};
    try { cfg = JSON.parse(root.dataset.config || '{}'); } catch (_) { cfg = {}; }

    const alertBox = document.getElementById('crmCampaignsAlert');
    const form = document.getElementById('crmCampaignForm');
    const audienceSelect = document.getElementById('crmCampaignAudience');
    const previewOut = document.getElementById('crmCampaignPreview');
    const listBox = document.getElementById('crmCampaignsList');

    const el = (tag, cls, text) => {
        const n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined) n.textContent = text;
        return n;
    };
    let alertTimer = null;
    const showAlert = (msg, isError = false) => {
        if (!alertBox) return;
        clearTimeout(alertTimer);
        alertBox.textContent = msg;
        alertBox.className = 'p-3.5 rounded-xl border text-sm font-medium ' + (
            isError ? 'bg-rose-50 border-rose-200 text-rose-800' : 'bg-emerald-50 border-emerald-200 text-emerald-800'
        );
        alertBox.hidden = !msg;
        if (msg && !isError) alertTimer = setTimeout(() => { if (alertBox.isConnected) alertBox.hidden = true; }, 5000);
    };
    const withQuery = (base, params) => {
        const qs = new URLSearchParams(params).toString();
        return qs ? base + (base.includes('?') ? '&' : '?') + qs : base;
    };
    const postAjax = async (url, fields) => {
        const fd = new FormData();
        fd.append('csrf_token', csrf);
        Object.entries(fields || {}).forEach(([k, v]) => {
            if (Array.isArray(v)) v.forEach((item) => fd.append(k + '[]', String(item)));
            else fd.append(k, String(v));
        });
        const res = await fetch(url, {
            method: 'POST',
            body: fd,
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
            credentials: 'same-origin',
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok || data.ok === false) throw new Error(data.error || 'Request failed. Please retry.');
        return data;
    };

    const statusClasses = {
        sending: 'bg-emerald-50 text-emerald-800 border-emerald-200',
        scheduled: 'bg-sky-50 text-sky-800 border-sky-200',
        paused: 'bg-amber-50 text-amber-800 border-amber-200',
        completed: 'bg-slate-900 text-white border-slate-900',
        cancelled: 'bg-rose-50 text-rose-800 border-rose-200',
        draft: 'bg-slate-100 text-slate-700 border-slate-200',
    };
    const renderCampaigns = (campaigns) => {
        if (!listBox) return;
        listBox.replaceChildren();
        if (!campaigns.length) {
            listBox.append(el('p', 'p-6 text-sm text-slate-600 text-center', 'No campaigns yet. Create your first campaign above.'));
            return;
        }
        campaigns.forEach((c) => {
            const stats = c.stats || {};
            const total = Number(stats.total || 0);
            const done = Number(stats.sent || 0) + Number(stats.failed || 0) + Number(stats.skipped_optout || 0) + Number(stats.cancelled || 0);
            const article = el('article', 'p-4');
            article.dataset.campaignId = String(c.id);
            const head = el('div', 'flex items-start justify-between gap-3 flex-wrap');
            const left = el('div', 'min-w-0');
            left.append(el('h3', 'text-sm font-bold text-slate-900 truncate', c.name));
            const audience = c.audience_type === 'tag' ? 'Tag audience'
                : c.audience_type === 'selected' ? 'Selected contacts (' + ((c.contact_ids || []).length) + ')'
                : 'All opted-in contacts';
            left.append(el('p', 'text-xs text-slate-600 mt-0.5',
                audience + ' · ' + c.rate_per_minute + '/min' + (c.scheduled_at ? ' · Scheduled ' + c.scheduled_at : '')));
            left.append(el('p', 'text-sm text-slate-700 mt-1 line-clamp-2', c.message_body));
            head.append(left);
            head.append(el('span',
                'inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-bold border ' + (statusClasses[c.status] || statusClasses.draft),
                c.status.charAt(0).toUpperCase() + c.status.slice(1)));
            article.append(head);
            if (total > 0) {
                const wrap = el('div', 'mt-3');
                const barOuter = el('div', 'h-2 rounded-full bg-slate-100 overflow-hidden');
                const bar = el('div', 'h-full bg-emerald-600');
                bar.style.width = (total > 0 ? Math.round(done * 100 / total) : 0) + '%';
                barOuter.append(bar);
                wrap.append(barOuter);
                wrap.append(el('p', 'text-xs text-slate-600 mt-1.5',
                    (stats.sent || 0) + ' sent · ' + (stats.queued || 0) + ' queued · ' + (stats.pending || 0) + ' pending · ' +
                    (stats.failed || 0) + ' failed · ' + (stats.skipped_optout || 0) + ' skipped (opt-out) of ' + total));
                article.append(wrap);
            }
            if (canManage) {
                const actions = el('div', 'mt-3 flex items-center gap-2 flex-wrap');
                const addBtn = (action, label, cls) => {
                    const b = el('button', cls, label);
                    b.type = 'button';
                    b.dataset.campaignAction = action;
                    b.dataset.campaignId = String(c.id);
                    actions.append(b);
                };
                if (['draft', 'scheduled', 'paused'].includes(c.status)) {
                    addBtn('start', c.status === 'paused' ? 'Resume' : 'Start sending',
                        'px-3 py-1.5 text-xs font-bold text-white bg-emerald-700 hover:bg-emerald-800 rounded-lg cursor-pointer');
                }
                if (c.status === 'sending') {
                    addBtn('pause', 'Pause', 'px-3 py-1.5 text-xs font-semibold text-slate-800 bg-white border border-slate-300 rounded-lg hover:bg-slate-50 cursor-pointer');
                }
                if (['draft', 'scheduled', 'sending', 'paused'].includes(c.status)) {
                    addBtn('cancel', 'Cancel', 'px-3 py-1.5 text-xs font-semibold text-rose-700 bg-white border border-rose-200 rounded-lg hover:bg-rose-50 cursor-pointer');
                }
                if (['draft', 'cancelled', 'completed'].includes(c.status)) {
                    addBtn('delete', 'Delete', 'px-3 py-1.5 text-xs font-semibold text-slate-600 bg-white border border-slate-300 rounded-lg hover:bg-slate-50 cursor-pointer');
                }
                article.append(actions);
            }
            listBox.append(article);
        });
    };
    const refreshList = async () => {
        const res = await fetch(root.dataset.listUrl, {
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
            credentials: 'same-origin',
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok || data.ok === false) throw new Error(data.error || 'Could not load campaigns.');
        renderCampaigns(data.campaigns || []);
        return data.campaigns || [];
    };

    const syncAudienceWraps = () => {
        const value = audienceSelect ? audienceSelect.value : 'all_opted_in';
        const tagWrap = document.getElementById('crmCampaignTagWrap');
        const selectedWrap = document.getElementById('crmCampaignSelectedWrap');
        if (tagWrap) tagWrap.hidden = value !== 'tag';
        if (selectedWrap) selectedWrap.hidden = value !== 'selected';
        if (previewOut) previewOut.textContent = '';
    };
    if (audienceSelect) audienceSelect.addEventListener('change', syncAudienceWraps);
    syncAudienceWraps();

    const audienceFields = () => {
        const fields = { audience_type: audienceSelect ? audienceSelect.value : 'all_opted_in' };
        const tag = document.getElementById('crmCampaignTag');
        if (fields.audience_type === 'tag' && tag) fields.tag_id = tag.value;
        if (fields.audience_type === 'selected') {
            fields.contact_ids = Array.from(root.querySelectorAll('.crm-campaign-contact:checked')).map((i) => i.value);
        }
        return fields;
    };

    const previewBtn = document.getElementById('crmCampaignPreviewBtn');
    const onPreview = async () => {
        if (!previewOut) return;
        previewOut.textContent = 'Checking audience…';
        try {
            const fields = audienceFields();
            const params = { audience_type: fields.audience_type };
            if (fields.tag_id) params.tag_id = fields.tag_id;
            const url = withQuery(root.dataset.previewUrl, params);
            const fd = new FormData();
            fd.append('csrf_token', csrf);
            (fields.contact_ids || []).forEach((id) => fd.append('contact_ids[]', id));
            const res = await fetch(url, {
                method: 'POST', body: fd,
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                credentials: 'same-origin',
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok || data.ok === false) throw new Error(data.error || 'Preview failed.');
            const p = data.preview || {};
            previewOut.textContent = p.eligible + ' opted-in contact(s) will receive this · ' +
                p.skipped_optout + ' skipped (opted out) · ' + p.skipped_duplicate + ' duplicate(s) removed.';
        } catch (err) {
            previewOut.textContent = '';
            showAlert(err.message, true);
        }
    };
    if (previewBtn) previewBtn.addEventListener('click', onPreview);

    const onSubmit = async (e) => {
        if (!form || e.target !== form) return;
        e.preventDefault();
        const fields = audienceFields();
        fields.name = document.getElementById('crmCampaignName').value;
        fields.message_body = document.getElementById('crmCampaignMessage').value;
        fields.scheduled_at = document.getElementById('crmCampaignSchedule').value;
        fields.rate_per_minute = document.getElementById('crmCampaignRate').value;
        try {
            const data = await postAjax(root.dataset.createUrl, fields);
            showAlert(data.message || 'Campaign created.');
            form.reset();
            document.getElementById('crmCampaignRate').value = '10';
            syncAudienceWraps();
            if (data.campaigns) renderCampaigns(data.campaigns); else await refreshList();
            startPollingIfActive(data.campaigns);
        } catch (err) {
            showAlert(err.message, true);
        }
    };

    const actionUrls = {
        start: root.dataset.startUrl,
        pause: root.dataset.pauseUrl,
        cancel: root.dataset.cancelUrl,
        delete: root.dataset.deleteUrl,
    };
    const onClick = async (e) => {
        if (e.target.closest('#crmCampaignsRefresh')) {
            try { await refreshList(); } catch (err) { showAlert(err.message, true); }
            return;
        }
        const btn = e.target.closest('[data-campaign-action]');
        if (!btn) return;
        const action = btn.dataset.campaignAction;
        const id = btn.dataset.campaignId;
        // Two-step inline confirm (no window.confirm dialogs).
        if ((action === 'cancel' || action === 'delete') && btn.dataset.confirming !== '1') {
            btn.dataset.confirming = '1';
            btn.dataset.originalLabel = btn.textContent;
            btn.textContent = action === 'cancel' ? 'Confirm cancel?' : 'Confirm delete?';
            setTimeout(() => {
                if (btn.isConnected && btn.dataset.confirming === '1') {
                    btn.dataset.confirming = '';
                    btn.textContent = btn.dataset.originalLabel || action;
                }
            }, 4000);
            return;
        }
        btn.disabled = true;
        try {
            const data = await postAjax(actionUrls[action], { campaign_id: id });
            showAlert(data.message || 'Done.');
            if (data.campaigns) renderCampaigns(data.campaigns); else await refreshList();
            startPollingIfActive(data.campaigns);
        } catch (err) {
            showAlert(err.message, true);
            btn.disabled = false;
        }
    };

    // While a campaign is sending/scheduled, drive dispatch in
    // rate-limited batches and refresh progress. The server also
    // enforces the rate limit, so extra polls cannot oversend.
    let pollTimer = null;
    const stopPolling = () => { if (pollTimer) { clearInterval(pollTimer); pollTimer = null; } };
    const startPollingIfActive = (campaigns) => {
        const active = Array.isArray(campaigns)
            ? campaigns.some((c) => c.status === 'sending' || c.status === 'scheduled')
            : !!cfg.has_active;
        if (!active || !canManage) { stopPolling(); return; }
        if (pollTimer) return;
        pollTimer = setInterval(async () => {
            if (!root.isConnected) { stopPolling(); return; }
            try {
                const data = await postAjax(root.dataset.dispatchUrl, {});
                const campaignsNow = data.campaigns || await refreshList();
                if (data.campaigns) renderCampaigns(campaignsNow);
                if (!campaignsNow.some((c) => c.status === 'sending' || c.status === 'scheduled')) stopPolling();
            } catch (_) {
                stopPolling();
            }
        }, 15000);
    };
    startPollingIfActive(null);

    root.addEventListener('submit', onSubmit);
    root.addEventListener('click', onClick);

    const teardownCrmCampaigns = () => {
        clearTimeout(alertTimer);
        stopPolling();
        root.removeEventListener('submit', onSubmit);
        root.removeEventListener('click', onClick);
        if (audienceSelect) audienceSelect.removeEventListener('change', syncAudienceWraps);
        if (previewBtn) previewBtn.removeEventListener('click', onPreview);
    };
    if (window.WGNavShell && typeof window.WGNavShell.registerCleanup === 'function') {
        window.WGNavShell.registerCleanup(teardownCrmCampaigns);
    }
})();
</script>
