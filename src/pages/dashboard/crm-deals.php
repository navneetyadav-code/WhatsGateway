<?php
declare(strict_types=1);
/** CRM Deals Pipeline (Phase 3 step 1): stage-grouped board, totals, CRUD. */
$roleBadgeClass = static fn(string $role): string => match (CrmPermissions::normalizeRole($role)) {
    CrmPermissions::ROLE_OWNER => 'bg-slate-900 text-white border-slate-900',
    CrmPermissions::ROLE_SUPERVISOR => 'bg-sky-50 text-sky-800 border-sky-200',
    default => 'bg-emerald-50 text-emerald-800 border-emerald-200',
};
$stageHeaderTone = static fn(string $stage): string => match ($stage) {
    'won' => 'border-t-emerald-500',
    'lost' => 'border-t-rose-400',
    'proposal' => 'border-t-amber-500',
    'qualified' => 'border-t-sky-500',
    default => 'border-t-slate-400',
};
$assigneeLabel = static function (?int $uid) use ($crmMemberLabels, $actorUserId): string {
    if ($uid === null || $uid <= 0) {
        return 'Unassigned';
    }
    if ($uid === $actorUserId) {
        return 'You';
    }
    return $crmMemberLabels[$uid] ?? 'User #' . $uid;
};
$isEditingDeal = is_array($crmEditDeal);
$dealFormAction = $isEditingDeal
    ? base_url('index.php?page=crm-deals-update')
    : base_url('index.php?page=crm-deals-create');
$dealsInitJson = json_encode([
    'actor_user_id' => $actorUserId,
    'can_assign' => $crmCanAssign,
    'default_currency' => CrmDealsRepository::DEFAULT_CURRENCY,
    'stages' => CrmDealsRepository::stages(),
    'member_labels' => $crmMemberLabels,
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
?>
<div id="crmDealsPage" class="space-y-5"
     data-csrf="<?= e(csrf_token()) ?>"
     data-can-assign="<?= $crmCanAssign ? '1' : '0' ?>"
     data-actor-id="<?= (int) $actorUserId ?>"
     data-list-url="<?= e(base_url('index.php?page=crm-deals-list')) ?>"
     data-create-url="<?= e(base_url('index.php?page=crm-deals-create')) ?>"
     data-update-url="<?= e(base_url('index.php?page=crm-deals-update')) ?>"
     data-stage-url="<?= e(base_url('index.php?page=crm-deals-stage')) ?>"
     data-delete-url="<?= e(base_url('index.php?page=crm-deals-delete')) ?>"
     data-tasks-url="<?= e(base_url('index.php?page=crm-tasks')) ?>"
     data-config="<?= e($dealsInitJson !== false ? $dealsInitJson : '{}') ?>">

    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <div class="flex items-center gap-2.5 flex-wrap">
                <h1 class="text-xl font-bold text-slate-900 tracking-tight">Deals Pipeline</h1>
                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-bold border <?= $roleBadgeClass($crmRole) ?>">
                    Your role: <?= e(CrmPermissions::roleLabel($crmRole)) ?>
                </span>
            </div>
            <p class="text-sm text-slate-600 mt-1">
                <?= $crmCanAssign ? 'Track and manage all sales opportunities' : 'Track your assigned and created deals' ?>
                for <span class="font-semibold text-slate-800"><?= e($crmTenantName) ?></span>.
            </p>
        </div>
        <div class="flex items-center gap-2 flex-wrap shrink-0">
            <?php if (count($crmWorkspaces) > 1): ?>
            <form method="post" action="<?= e(base_url('index.php?page=crm-team-switch')) ?>" class="flex items-center gap-1.5">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="redirect" value="crm-deals">
                <label class="sr-only" for="dealsWorkspaceSwitch">Switch CRM workspace</label>
                <select id="dealsWorkspaceSwitch" name="tenant_user_id" onchange="this.form.submit()"
                        class="px-2.5 py-2 text-xs font-semibold border border-slate-300 rounded-lg bg-white text-slate-800">
                    <?php foreach ($crmWorkspaces as $ws): ?>
                        <option value="<?= (int) $ws['tenant_user_id'] ?>" <?= (int) $ws['tenant_user_id'] === (int) $crmTenantUserId ? 'selected' : '' ?>>
                            <?= e((string) $ws['tenant_name']) ?> (<?= e(CrmPermissions::roleLabel((string) $ws['role'])) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </form>
            <?php endif; ?>
            <a href="<?= e(base_url('index.php?page=crm-tasks')) ?>"
               class="inline-flex items-center px-3 py-2 text-xs font-semibold text-slate-800 bg-white border border-slate-300 rounded-lg hover:bg-slate-50 transition-colors">
                Tasks
            </a>
            <a href="<?= e(base_url('index.php?page=crm')) ?>"
               class="inline-flex items-center px-3 py-2 text-xs font-semibold text-slate-800 bg-white border border-slate-300 rounded-lg hover:bg-slate-50 transition-colors">
                ← Inbox
            </a>
        </div>
    </div>

    <?php if (!$crmDealsTableReady): ?>
        <div role="alert" class="p-4 rounded-xl bg-amber-50 border border-amber-200 text-amber-900 text-sm font-medium">
            Database migration <strong>064_crm_sales.sql</strong> has not been applied yet. Run migrations to enable deals and pipeline tracking.
        </div>
    <?php endif; ?>

    <!-- Feedback banner -->
    <div id="crmDealsAlert" role="status" aria-live="polite" hidden class="p-3.5 rounded-xl border text-sm font-medium"></div>

    <!-- Summary cards -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
        <div class="bg-white border border-slate-200 rounded-xl p-3.5 shadow-sm">
            <p class="text-[11px] font-semibold text-slate-600 uppercase tracking-wide">Total Deals</p>
            <p id="crmDealsStatTotal" class="text-2xl font-bold text-slate-900 mt-1"><?= (int) $crmDealSummary['total_deals'] ?></p>
        </div>
        <div class="bg-white border border-slate-200 rounded-xl p-3.5 shadow-sm">
            <p class="text-[11px] font-semibold text-slate-600 uppercase tracking-wide">Open Pipeline</p>
            <p id="crmDealsStatOpen" class="text-lg font-bold text-sky-800 mt-1.5 truncate"><?= e((string) $crmDealSummary['formatted_open']) ?></p>
            <p id="crmDealsStatOpenCount" class="text-[11px] text-slate-500"><?= (int) $crmDealSummary['open_deals'] ?> open</p>
        </div>
        <div class="bg-white border border-slate-200 rounded-xl p-3.5 shadow-sm">
            <p class="text-[11px] font-semibold text-slate-600 uppercase tracking-wide">Won Value</p>
            <p id="crmDealsStatWon" class="text-lg font-bold text-emerald-700 mt-1.5 truncate"><?= e((string) $crmDealSummary['formatted_won']) ?></p>
            <p id="crmDealsStatWonCount" class="text-[11px] text-slate-500"><?= (int) $crmDealSummary['won_deals'] ?> won</p>
        </div>
        <div class="bg-white border border-slate-200 rounded-xl p-3.5 shadow-sm">
            <p class="text-[11px] font-semibold text-slate-600 uppercase tracking-wide">Lost Deals</p>
            <p id="crmDealsStatLost" class="text-2xl font-bold text-slate-700 mt-1"><?= (int) $crmDealSummary['lost_deals'] ?></p>
        </div>
    </div>

    <!-- Create / Edit Deal Form -->
    <section class="bg-white border border-slate-200 rounded-xl p-4 shadow-sm" aria-label="Create or edit deal">
        <div class="flex items-center justify-between gap-2 mb-3">
            <h2 id="crmDealFormHeading" class="text-sm font-bold text-slate-900">
                <?= $isEditingDeal ? 'Edit Deal' : 'New Deal' ?>
            </h2>
            <a id="crmDealCancelEdit" href="<?= e(base_url('index.php?page=crm-deals')) ?>"
               class="text-xs font-semibold text-slate-600 hover:text-slate-900"
               <?= $isEditingDeal ? '' : 'hidden' ?>>Cancel edit</a>
        </div>
        <form id="crmDealForm" method="post" action="<?= e($dealFormAction) ?>"
              data-mode="<?= $isEditingDeal ? 'update' : 'create' ?>"
              class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-12 gap-3 items-end">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="deal_id" id="crmDealId" value="<?= $isEditingDeal ? (int) $crmEditDeal['id'] : '' ?>">

            <div class="lg:col-span-4">
                <label for="crmDealTitle" class="block text-xs font-semibold text-slate-700 mb-1">Deal title</label>
                <input id="crmDealTitle" name="title" type="text" required maxlength="160"
                       value="<?= e($isEditingDeal ? (string) $crmEditDeal['title'] : '') ?>"
                       placeholder="e.g. Annual supply contract"
                       class="w-full px-3 py-2 text-sm border border-slate-300 rounded-lg text-slate-900 focus:outline-none focus:ring-2 focus:ring-emerald-500/30 focus:border-emerald-600">
            </div>
            <div class="lg:col-span-2">
                <label for="crmDealContactName" class="block text-xs font-semibold text-slate-700 mb-1">Contact name</label>
                <input id="crmDealContactName" name="contact_name" type="text" maxlength="120"
                       value="<?= e($isEditingDeal ? (string) ($crmEditDeal['contact_name'] ?? '') : '') ?>"
                       placeholder="Optional"
                       class="w-full px-3 py-2 text-sm border border-slate-300 rounded-lg text-slate-900 focus:outline-none focus:ring-2 focus:ring-emerald-500/30 focus:border-emerald-600">
            </div>
            <div class="lg:col-span-2">
                <label for="crmDealContactPhone" class="block text-xs font-semibold text-slate-700 mb-1">Contact phone</label>
                <input id="crmDealContactPhone" name="contact_phone" type="text" maxlength="80"
                       value="<?= e($isEditingDeal ? (string) ($crmEditDeal['contact_phone'] ?? '') : '') ?>"
                       placeholder="e.g. 919876543210"
                       class="w-full px-3 py-2 text-sm border border-slate-300 rounded-lg text-slate-900 focus:outline-none focus:ring-2 focus:ring-emerald-500/30 focus:border-emerald-600">
            </div>
            <div class="lg:col-span-2">
                <label for="crmDealValue" class="block text-xs font-semibold text-slate-700 mb-1">Value</label>
                <input id="crmDealValue" name="value" type="number" step="0.01" min="0"
                       value="<?= e($isEditingDeal ? number_format((float) $crmEditDeal['value'], 2, '.', '') : '') ?>"
                       placeholder="0.00"
                       class="w-full px-3 py-2 text-sm border border-slate-300 rounded-lg text-slate-900 focus:outline-none focus:ring-2 focus:ring-emerald-500/30 focus:border-emerald-600">
            </div>
            <div class="lg:col-span-2">
                <label for="crmDealCurrency" class="block text-xs font-semibold text-slate-700 mb-1">Currency</label>
                <select id="crmDealCurrency" name="currency"
                        class="w-full px-2.5 py-2 text-sm border border-slate-300 rounded-lg bg-white text-slate-900">
                    <?php $curSel = $isEditingDeal ? (string) $crmEditDeal['currency'] : CrmDealsRepository::DEFAULT_CURRENCY; ?>
                    <?php foreach ($crmDealCurrencies as $cur): ?>
                        <option value="<?= e($cur) ?>" <?= $curSel === $cur ? 'selected' : '' ?>><?= e($cur) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="lg:col-span-2">
                <label for="crmDealStage" class="block text-xs font-semibold text-slate-700 mb-1">Stage</label>
                <select id="crmDealStage" name="stage"
                        class="w-full px-2.5 py-2 text-sm border border-slate-300 rounded-lg bg-white text-slate-900">
                    <?php $stageSel = $isEditingDeal ? (string) $crmEditDeal['stage'] : CrmDealsRepository::STAGES[0]; ?>
                    <?php foreach (CrmDealsRepository::STAGES as $sk): ?>
                        <option value="<?= e($sk) ?>" <?= $stageSel === $sk ? 'selected' : '' ?>><?= e(CrmDealsRepository::stageLabel($sk)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="lg:col-span-2">
                <label for="crmDealCloseDate" class="block text-xs font-semibold text-slate-700 mb-1">Expected close</label>
                <input id="crmDealCloseDate" name="expected_close_date" type="date"
                       value="<?= e($isEditingDeal ? (string) ($crmEditDeal['expected_close_date'] ?? '') : '') ?>"
                       class="w-full px-2.5 py-2 text-sm border border-slate-300 rounded-lg text-slate-900">
            </div>
            <?php if ($crmCanAssign): ?>
            <div class="lg:col-span-2">
                <label for="crmDealAssignee" class="block text-xs font-semibold text-slate-700 mb-1">Assignee</label>
                <select id="crmDealAssignee" name="assignee_user_id"
                        class="w-full px-2.5 py-2 text-sm border border-slate-300 rounded-lg bg-white text-slate-900">
                    <option value="">Unassigned</option>
                    <?php $assSel = $isEditingDeal ? (int) ($crmEditDeal['assignee_user_id'] ?? 0) : 0; ?>
                    <?php foreach ($crmAssignableMembers as $m): ?>
                        <option value="<?= (int) $m['user_id'] ?>" <?= $assSel === (int) $m['user_id'] ? 'selected' : '' ?>>
                            <?= e((string) $m['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <div class="<?= $crmCanAssign ? 'lg:col-span-4' : 'lg:col-span-6' ?>">
                <label for="crmDealNotes" class="block text-xs font-semibold text-slate-700 mb-1">Notes</label>
                <input id="crmDealNotes" name="notes" type="text" maxlength="4000"
                       value="<?= e($isEditingDeal ? (string) ($crmEditDeal['notes'] ?? '') : '') ?>"
                       placeholder="Optional context or next step"
                       class="w-full px-3 py-2 text-sm border border-slate-300 rounded-lg text-slate-900">
            </div>
            <div class="lg:col-span-2">
                <button id="crmDealSubmit" type="submit" <?= $crmDealsTableReady ? '' : 'disabled' ?>
                        class="w-full px-4 py-2 text-sm font-bold text-white bg-emerald-700 hover:bg-emerald-800 disabled:bg-slate-300 disabled:cursor-not-allowed rounded-lg transition-colors cursor-pointer">
                    <?= $isEditingDeal ? 'Save changes' : 'Add deal' ?>
                </button>
            </div>
        </form>
    </section>

    <!-- Filter Bar -->
    <form id="crmDealsFilterForm" method="get" action="<?= e(base_url('index.php')) ?>"
          class="flex flex-wrap items-center gap-2.5">
        <input type="hidden" name="page" value="crm-deals">
        <?php if ($crmDealFilters['contact_phone'] !== ''): ?>
            <input type="hidden" name="contact_phone" id="crmDealsFilterPhone" value="<?= e((string) $crmDealFilters['contact_phone']) ?>">
        <?php endif; ?>
        <?php if ($crmDealFilters['stage'] !== ''): ?>
            <input type="hidden" name="stage" id="crmDealsFilterStage" value="<?= e((string) $crmDealFilters['stage']) ?>">
        <?php endif; ?>
        <label class="sr-only" for="crmDealsSearch">Search deals</label>
        <input id="crmDealsSearch" name="q" type="search" value="<?= e((string) $crmDealFilters['search']) ?>"
               placeholder="Search title, contact, phone, notes…"
               class="flex-1 min-w-[200px] max-w-sm px-3 py-1.5 text-sm bg-white border border-slate-300 rounded-lg text-slate-900">
        <?php if ($crmCanAssign): ?>
        <label class="sr-only" for="crmDealsFilterAssignee">Filter by assignee</label>
        <select id="crmDealsFilterAssignee" name="assignee_user_id"
                class="px-2.5 py-1.5 text-xs font-semibold bg-white border border-slate-300 rounded-lg text-slate-800">
            <option value="">All assignees</option>
            <option value="unassigned" <?= $crmDealFilters['assignee_user_id'] === 'unassigned' ? 'selected' : '' ?>>Unassigned</option>
            <?php foreach ($crmAssignableMembers as $m): ?>
                <option value="<?= (int) $m['user_id'] ?>" <?= (string) $crmDealFilters['assignee_user_id'] === (string) $m['user_id'] ? 'selected' : '' ?>>
                    <?= e((string) $m['name']) ?>
                </option>
            <?php endforeach; ?>
        </select>
        <?php endif; ?>
        <button type="submit" class="px-3 py-1.5 text-xs font-semibold bg-slate-900 text-white rounded-lg hover:bg-slate-800 cursor-pointer">
            Filter
        </button>
        <?php if ($crmDealFilters['search'] !== '' || $crmDealFilters['assignee_user_id'] !== '' || $crmDealFilters['contact_phone'] !== '' || $crmDealFilters['stage'] !== ''): ?>
            <a href="<?= e(base_url('index.php?page=crm-deals')) ?>" class="text-xs font-semibold text-slate-600 hover:text-slate-900">Reset</a>
        <?php endif; ?>
    </form>

    <!-- Pipeline Board -->
    <div id="crmDealsBoard" class="flex gap-3.5 overflow-x-auto pb-2 snap-x">
        <?php foreach ($crmDealStages as $col):
            $sKey = (string) $col['key'];
            $colDeals = $col['deals'] ?? [];
        ?>
        <section class="flex-1 min-w-[205px] max-w-[360px] bg-slate-50 border border-slate-200 border-t-4 <?= $stageHeaderTone($sKey) ?> rounded-xl flex flex-col snap-start"
                 data-stage-col="<?= e($sKey) ?>">
            <header class="px-3.5 py-2.5 border-b border-slate-200 flex items-start justify-between gap-2 bg-white/70 rounded-t-lg">
                <div>
                    <h3 class="text-xs font-bold uppercase tracking-wide text-slate-800"><?= e((string) $col['label']) ?></h3>
                    <p class="text-xs font-semibold text-slate-600 mt-0.5" data-stage-total><?= e((string) $col['formatted_total']) ?></p>
                </div>
                <span class="px-2 py-0.5 text-[11px] font-bold rounded-full bg-slate-200/80 text-slate-800" data-stage-count><?= (int) $col['count'] ?></span>
            </header>
            <div class="p-2.5 space-y-2.5 flex-1 min-h-[120px]" data-stage-list>
                <?php if ($colDeals === []): ?>
                    <p class="text-xs text-slate-500 text-center py-6">No deals</p>
                <?php else: ?>
                    <?php foreach ($colDeals as $d):
                        $dId = (int) $d['id'];
                        $dJson = json_encode($d, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
                    ?>
                    <article class="bg-white border border-slate-200 rounded-lg p-3 shadow-sm space-y-2"
                             data-deal-id="<?= $dId ?>"
                             data-deal-json="<?= e($dJson !== false ? $dJson : '{}') ?>">
                        <div class="flex items-start justify-between gap-2">
                            <h4 class="text-sm font-semibold text-slate-900 leading-snug break-words"><?= e((string) $d['title']) ?></h4>
                            <span class="text-xs font-bold text-emerald-800 whitespace-nowrap"><?= e((string) $d['formatted_value']) ?></span>
                        </div>
                        <?php if (!empty($d['contact_name']) || !empty($d['contact_phone'])): ?>
                        <p class="text-xs text-slate-600 truncate">
                            <?= e((string) ($d['contact_name'] ?? '')) ?>
                            <?php if (!empty($d['contact_name']) && !empty($d['contact_phone'])): ?> · <?php endif; ?>
                            <?= e((string) ($d['contact_phone'] ?? '')) ?>
                        </p>
                        <?php endif; ?>
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px] text-slate-500">
                            <span><?= e($assigneeLabel($d['assignee_user_id'])) ?></span>
                            <?php if (!empty($d['expected_close_date'])): ?>
                                <span>Close: <?= e((string) $d['expected_close_date']) ?></span>
                            <?php endif; ?>
                        </div>
                        <?php if (!empty($d['notes'])): ?>
                            <p class="text-xs text-slate-600 line-clamp-2 break-words"><?= e((string) $d['notes']) ?></p>
                        <?php endif; ?>
                        <div class="pt-1.5 border-t border-slate-100 flex items-center justify-between gap-2 flex-wrap">
                            <form method="post" action="<?= e(base_url('index.php?page=crm-deals-stage')) ?>" class="inline-flex items-center gap-1" data-deal-action="stage">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="deal_id" value="<?= $dId ?>">
                                <label class="sr-only" for="deal_stage_<?= $dId ?>">Stage for <?= e((string) $d['title']) ?></label>
                                <select id="deal_stage_<?= $dId ?>" name="stage" data-deal-stage-select
                                        class="px-1.5 py-1 text-[11px] font-semibold border border-slate-300 rounded bg-white text-slate-800 cursor-pointer">
                                    <?php foreach (CrmDealsRepository::STAGES as $sk): ?>
                                        <option value="<?= e($sk) ?>" <?= (string) $d['stage'] === $sk ? 'selected' : '' ?>><?= e(CrmDealsRepository::stageLabel($sk)) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <noscript><button type="submit" class="px-1.5 py-1 text-[11px] font-semibold border border-slate-300 rounded">Move</button></noscript>
                            </form>
                            <div class="inline-flex items-center gap-1.5">
                                <a href="<?= e(base_url('index.php?page=crm-tasks&deal_id=' . $dId)) ?>"
                                   class="px-1.5 py-0.5 text-[11px] font-semibold text-slate-600 hover:text-slate-900"
                                   title="View linked tasks">Tasks</a>
                                <a href="<?= e(base_url('index.php?page=crm-deals&edit=' . $dId)) ?>"
                                   data-deal-edit="<?= $dId ?>"
                                   class="px-1.5 py-0.5 text-[11px] font-semibold text-sky-700 hover:text-sky-900">Edit</a>
                                <form method="post" action="<?= e(base_url('index.php?page=crm-deals-delete')) ?>" class="inline"
                                      data-deal-action="delete" data-deal-title="<?= e((string) $d['title']) ?>">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="deal_id" value="<?= $dId ?>">
                                    <button type="submit" class="px-1.5 py-0.5 text-[11px] font-semibold text-rose-700 hover:text-rose-900 cursor-pointer">Delete</button>
                                </form>
                            </div>
                        </div>
                    </article>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </section>
        <?php endforeach; ?>
    </div>
</div>
<script>
(() => {
    const root = document.getElementById('crmDealsPage');
    if (!root) return;

    const csrf = root.dataset.csrf || '';
    const listUrl = root.dataset.listUrl || '';
    const createUrl = root.dataset.createUrl || '';
    const updateUrl = root.dataset.updateUrl || '';
    const stageUrl = root.dataset.stageUrl || '';
    const deleteUrl = root.dataset.deleteUrl || '';
    const tasksUrl = root.dataset.tasksUrl || '';
    let cfg = {};
    try { cfg = JSON.parse(root.dataset.config || '{}'); } catch (_) { cfg = {}; }
    const stages = Array.isArray(cfg.stages) ? cfg.stages : [];
    const memberLabels = (cfg.member_labels && typeof cfg.member_labels === 'object') ? cfg.member_labels : {};
    const actorId = Number(cfg.actor_user_id || root.dataset.actorId || 0);

    const alertBox = document.getElementById('crmDealsAlert');
    const form = document.getElementById('crmDealForm');
    const filterForm = document.getElementById('crmDealsFilterForm');
    const board = document.getElementById('crmDealsBoard');
    const heading = document.getElementById('crmDealFormHeading');
    const cancelEdit = document.getElementById('crmDealCancelEdit');
    const submitBtn = document.getElementById('crmDealSubmit');
    const idInput = document.getElementById('crmDealId');

    const el = (tag, cls, text) => {
        const n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined) n.textContent = text;
        return n;
    };
    const hiddenInput = (name, val) => {
        const i = document.createElement('input');
        i.type = 'hidden';
        i.name = name;
        i.value = String(val);
        return i;
    };
    const assigneeLabel = (uid) => {
        const n = Number(uid || 0);
        if (!n) return 'Unassigned';
        if (n === actorId) return 'You';
        return memberLabels[String(n)] || ('User #' + n);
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
        if (msg && !isError) {
            alertTimer = setTimeout(() => { if (alertBox.isConnected) alertBox.hidden = true; }, 4000);
        }
    };

    const resetFormMode = () => {
        if (!form) return;
        form.reset();
        form.dataset.mode = 'create';
        form.action = createUrl;
        if (idInput) idInput.value = '';
        if (heading) heading.textContent = 'New Deal';
        if (submitBtn) submitBtn.textContent = 'Add deal';
        if (cancelEdit) cancelEdit.hidden = true;
        const curSel = document.getElementById('crmDealCurrency');
        if (curSel) curSel.value = cfg.default_currency || 'INR';
    };

    const loadDealIntoForm = (deal) => {
        if (!form || !deal) return;
        form.dataset.mode = 'update';
        form.action = updateUrl;
        if (idInput) idInput.value = String(deal.id || '');
        const setVal = (id, v) => { const n = document.getElementById(id); if (n) n.value = v == null ? '' : String(v); };
        setVal('crmDealTitle', deal.title);
        setVal('crmDealContactName', deal.contact_name);
        setVal('crmDealContactPhone', deal.contact_phone);
        setVal('crmDealValue', deal.value !== undefined ? Number(deal.value).toFixed(2) : '');
        setVal('crmDealCurrency', deal.currency || 'INR');
        setVal('crmDealStage', deal.stage || 'new');
        setVal('crmDealCloseDate', deal.expected_close_date);
        setVal('crmDealAssignee', deal.assignee_user_id || '');
        setVal('crmDealNotes', deal.notes);
        if (heading) heading.textContent = 'Edit Deal';
        if (submitBtn) submitBtn.textContent = 'Save changes';
        if (cancelEdit) cancelEdit.hidden = false;
        form.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    };

    const updateSummary = (summary) => {
        if (!summary) return;
        const set = (id, val) => { const n = document.getElementById(id); if (n && val !== undefined) n.textContent = String(val); };
        set('crmDealsStatTotal', summary.total_deals);
        set('crmDealsStatOpen', summary.formatted_open);
        set('crmDealsStatOpenCount', String(summary.open_deals ?? 0) + ' open');
        set('crmDealsStatWon', summary.formatted_won);
        set('crmDealsStatWonCount', String(summary.won_deals ?? 0) + ' won');
        set('crmDealsStatLost', summary.lost_deals);
    };

    const renderBoard = (cols) => {
        if (!board || !Array.isArray(cols)) return;
        cols.forEach((col) => {
            const sec = board.querySelector('[data-stage-col="' + col.key + '"]');
            if (!sec) return;
            const totalEl = sec.querySelector('[data-stage-total]');
            const countEl = sec.querySelector('[data-stage-count]');
            const listEl = sec.querySelector('[data-stage-list]');
            if (totalEl) totalEl.textContent = String(col.formatted_total || '');
            if (countEl) countEl.textContent = String(col.count ?? 0);
            if (!listEl) return;
            listEl.replaceChildren();
            const deals = Array.isArray(col.deals) ? col.deals : [];
            if (!deals.length) {
                listEl.append(el('p', 'text-xs text-slate-500 text-center py-6', 'No deals'));
                return;
            }
            deals.forEach((d) => {
                const art = el('article', 'bg-white border border-slate-200 rounded-lg p-3 shadow-sm space-y-2');
                art.dataset.dealId = String(d.id || 0);
                art.dataset.dealJson = JSON.stringify(d);

                const top = el('div', 'flex items-start justify-between gap-2');
                top.append(
                    el('h4', 'text-sm font-semibold text-slate-900 leading-snug break-words', d.title || ''),
                    el('span', 'text-xs font-bold text-emerald-800 whitespace-nowrap', d.formatted_value || '')
                );
                art.append(top);

                if (d.contact_name || d.contact_phone) {
                    const contactText = [d.contact_name, d.contact_phone].filter(Boolean).join(' · ');
                    art.append(el('p', 'text-xs text-slate-600 truncate', contactText));
                }

                const meta = el('div', 'flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px] text-slate-500');
                meta.append(el('span', '', assigneeLabel(d.assignee_user_id)));
                if (d.expected_close_date) {
                    meta.append(el('span', '', 'Close: ' + d.expected_close_date));
                }
                art.append(meta);

                if (d.notes) {
                    art.append(el('p', 'text-xs text-slate-600 line-clamp-2 break-words', d.notes));
                }

                const foot = el('div', 'pt-1.5 border-t border-slate-100 flex items-center justify-between gap-2 flex-wrap');
                const sf = el('form', 'inline-flex items-center gap-1');
                sf.method = 'post';
                sf.action = stageUrl;
                sf.dataset.dealAction = 'stage';
                sf.append(hiddenInput('csrf_token', csrf), hiddenInput('deal_id', d.id));
                const sel = el('select', 'px-1.5 py-1 text-[11px] font-semibold border border-slate-300 rounded bg-white text-slate-800 cursor-pointer');
                sel.name = 'stage';
                sel.dataset.dealStageSelect = '';
                sel.setAttribute('aria-label', 'Stage for ' + (d.title || 'deal'));
                stages.forEach((s) => {
                    const opt = el('option', '', s.label);
                    opt.value = s.key;
                    if (d.stage === s.key) opt.selected = true;
                    sel.append(opt);
                });
                sf.append(sel);
                foot.append(sf);

                const acts = el('div', 'inline-flex items-center gap-1.5');
                const tl = el('a', 'px-1.5 py-0.5 text-[11px] font-semibold text-slate-600 hover:text-slate-900', 'Tasks');
                tl.href = tasksUrl + (tasksUrl.includes('?') ? '&' : '?') + 'deal_id=' + encodeURIComponent(String(d.id));
                const ed = el('a', 'px-1.5 py-0.5 text-[11px] font-semibold text-sky-700 hover:text-sky-900', 'Edit');
                ed.href = '#';
                ed.dataset.dealEdit = String(d.id);
                const df = el('form', 'inline');
                df.method = 'post';
                df.action = deleteUrl;
                df.dataset.dealAction = 'delete';
                df.dataset.dealTitle = d.title || 'this deal';
                df.append(hiddenInput('csrf_token', csrf), hiddenInput('deal_id', d.id));
                const db = el('button', 'px-1.5 py-0.5 text-[11px] font-semibold text-rose-700 hover:text-rose-900 cursor-pointer', 'Delete');
                db.type = 'submit';
                df.append(db);
                acts.append(tl, ed, df);
                foot.append(acts);
                art.append(foot);

                listEl.append(art);
            });
        });
    };

    const currentFilterQuery = () => {
        if (!filterForm) return '';
        const fd = new FormData(filterForm);
        const params = new URLSearchParams();
        const q = String(fd.get('q') || '').trim();
        const a = String(fd.get('assignee_user_id') || '').trim();
        const phone = String(fd.get('contact_phone') || '').trim();
        const stage = String(fd.get('stage') || '').trim();
        if (q) params.set('search', q);
        if (a) params.set('assignee_user_id', a);
        if (phone) params.set('contact_phone', phone);
        if (stage) params.set('stage', stage);
        return params.toString();
    };

    const withFilterQuery = (url) => {
        const qs = currentFilterQuery();
        return url + (qs ? (url.includes('?') ? '&' : '?') + qs : '');
    };

    const refreshPipeline = async () => {
        if (!listUrl) return;
        const url = withFilterQuery(listUrl);
        const res = await fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' });
        const d = await res.json();
        if (d && d.ok) {
            if (Array.isArray(d.stages)) renderBoard(d.stages);
            if (d.summary) updateSummary(d.summary);
        }
    };

    const postAjax = async (url, formData) => {
        const res = await fetch(url, {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
            body: formData,
            credentials: 'same-origin',
        });
        let d = null;
        try { d = await res.json(); } catch (_) { d = null; }
        if (!res.ok || !d || !d.ok) {
            const err = (d && d.error) ? String(d.error) : (res.status === 401 || res.status === 419 ? 'Session expired. Refresh and try again.' : 'Request failed.');
            throw new Error(err);
        }
        return d;
    };

    const onSubmit = async (e) => {
        const target = e.target;
        if (!(target instanceof HTMLFormElement) || !root.contains(target)) return;
        if (target === filterForm) {
            e.preventDefault();
            try { await refreshPipeline(); } catch (err) { showAlert(err.message || 'Could not filter deals.', true); }
            return;
        }
        const isMainForm = target === form;
        const action = target.dataset.dealAction || (isMainForm ? (target.dataset.mode || 'create') : '');
        if (!action) return;
        e.preventDefault();
        if (target.dataset.busy === '1') return;

        if (action === 'delete') {
            const title = target.dataset.dealTitle || 'this deal';
            if (typeof window.confirm === 'function' && !window.confirm('Delete deal "' + title + '"? Linked tasks will be kept without a deal link.')) {
                return;
            }
        }

        const btn = target.querySelector('button[type="submit"]');
        target.dataset.busy = '1';
        if (btn) btn.disabled = true;
        try {
            const d = await postAjax(withFilterQuery(target.action), new FormData(target));
            if (Array.isArray(d.stages) && d.summary) {
                renderBoard(d.stages);
                updateSummary(d.summary);
            } else {
                await refreshPipeline();
            }
            if (isMainForm) resetFormMode();
            showAlert(d.message || 'Saved.', false);
        } catch (err) {
            showAlert(err.message || 'Could not save deal.', true);
            if (action === 'stage') {
                try { await refreshPipeline(); } catch (_) {}
            }
        } finally {
            delete target.dataset.busy;
            if (btn) btn.disabled = false;
        }
    };

    const onChange = (e) => {
        const sel = e.target;
        if (!(sel instanceof HTMLSelectElement) || !sel.hasAttribute('data-deal-stage-select') || !root.contains(sel)) return;
        const f = sel.form;
        if (f && typeof f.requestSubmit === 'function') f.requestSubmit();
    };

    const onClick = (e) => {
        const target = e.target;
        if (!(target instanceof Element)) return;
        const editLink = target.closest('[data-deal-edit]');
        if (editLink && root.contains(editLink)) {
            e.preventDefault();
            const card = editLink.closest('[data-deal-json]');
            if (card) {
                try { loadDealIntoForm(JSON.parse(card.dataset.dealJson || '{}')); } catch (_) {}
            }
            return;
        }
        if (cancelEdit && (target === cancelEdit || cancelEdit.contains(target))) {
            e.preventDefault();
            resetFormMode();
        }
    };

    root.addEventListener('submit', onSubmit);
    root.addEventListener('change', onChange);
    root.addEventListener('click', onClick);

    const teardownCrmDeals = () => {
        clearTimeout(alertTimer);
        root.removeEventListener('submit', onSubmit);
        root.removeEventListener('change', onChange);
        root.removeEventListener('click', onClick);
    };
    if (window.WGNavShell && typeof window.WGNavShell.registerCleanup === 'function') {
        window.WGNavShell.registerCleanup(teardownCrmDeals);
    }
})();
</script>
