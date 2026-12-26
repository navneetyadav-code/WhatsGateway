<?php
declare(strict_types=1);
/** CRM Reports & Round-Robin Assignment (Phase 3 step 2). */
$roleBadgeClass = static fn(string $role): string => match (CrmPermissions::normalizeRole($role)) {
    CrmPermissions::ROLE_OWNER => 'bg-slate-900 text-white border-slate-900',
    CrmPermissions::ROLE_SUPERVISOR => 'bg-sky-50 text-sky-800 border-sky-200',
    default => 'bg-emerald-50 text-emerald-800 border-emerald-200',
};
$priorityBarClass = static fn(string $priority): string => match (strtolower($priority)) {
    'urgent' => 'bg-rose-600',
    'high' => 'bg-amber-500',
    'low' => 'bg-slate-400',
    default => 'bg-sky-500',
};
$priorityBadgeClass = static fn(string $priority): string => match (strtolower($priority)) {
    'urgent' => 'bg-rose-50 text-rose-800 border-rose-200',
    'high' => 'bg-amber-50 text-amber-800 border-amber-200',
    'low' => 'bg-slate-100 text-slate-700 border-slate-200',
    default => 'bg-sky-50 text-sky-800 border-sky-200',
};
$formatMoneyMap = static function (array $map): string {
    if ($map === []) {
        return '—';
    }
    $parts = [];
    foreach ($map as $currency => $amount) {
        $parts[] = CrmDealsRepository::formatMoney((float) $amount, (string) $currency);
    }
    return implode(' · ', $parts);
};
$rrMemberLabel = static function (?int $uid) use ($crmMemberLabels, $actorUserId): string {
    if ($uid === null || $uid <= 0) {
        return 'None yet';
    }
    if ($uid === $actorUserId) {
        return ($crmMemberLabels[$uid] ?? 'You') . ' (You)';
    }
    return $crmMemberLabels[$uid] ?? ('User #' . $uid);
};
$poolTypeLabel = static fn(string $poolType): string => match ($poolType) {
    'agents' => 'Active agents',
    'supervisors' => 'Active supervisors (fallback — no active agents)',
    'owner' => 'Primary owner (fallback — no active agents or supervisors)',
    default => 'No eligible assignees',
};

$convStats = $crmReport['conversations'] ?? [];
$respStats = $crmReport['response_times'] ?? [];
$agentRows = $crmReport['agents'] ?? [];
$priorityRows = $crmReport['priorities'] ?? [];
$dealStats = $crmReport['deals'] ?? [];
$reportTables = $crmReport['tables'] ?? [];
$isScopedAgent = !empty($crmReport['is_scoped_to_actor']);

$rrEnabled = is_array($crmRoundRobinSettings) && !empty($crmRoundRobinSettings['round_robin_enabled']);
$rrLastId = is_array($crmRoundRobinSettings) && isset($crmRoundRobinSettings['last_assigned_member_user_id'])
    ? ($crmRoundRobinSettings['last_assigned_member_user_id'] !== null ? (int) $crmRoundRobinSettings['last_assigned_member_user_id'] : null)
    : null;
$rrUpdatedAt = is_array($crmRoundRobinSettings) ? (string) ($crmRoundRobinSettings['updated_at'] ?? '') : '';

$reportsInitJson = json_encode([
    'actor_user_id' => $actorUserId,
    'can_manage_round_robin' => $crmCanManageRoundRobin,
    'round_robin_enabled' => $rrEnabled,
    'last_assigned_member_user_id' => $rrLastId,
    'member_labels' => $crmMemberLabels,
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
?>
<div id="crmReportsPage" class="space-y-5"
     data-csrf="<?= e(csrf_token()) ?>"
     data-can-manage-rr="<?= $crmCanManageRoundRobin ? '1' : '0' ?>"
     data-reports-url="<?= e(base_url('index.php?page=crm-reports')) ?>"
     data-rr-toggle-url="<?= e(base_url('index.php?page=crm-round-robin')) ?>"
     data-rr-assign-url="<?= e(base_url('index.php?page=crm-round-robin-assign')) ?>"
     data-config="<?= e($reportsInitJson !== false ? $reportsInitJson : '{}') ?>">

    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <div class="flex items-center gap-2.5 flex-wrap">
                <h1 class="text-xl font-bold text-slate-900 tracking-tight">Reports</h1>
                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-bold border <?= $roleBadgeClass($crmRole) ?>">
                    Your role: <?= e(CrmPermissions::roleLabel($crmRole)) ?>
                </span>
                <?php if ($isScopedAgent): ?>
                    <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-semibold bg-emerald-50 text-emerald-800 border border-emerald-200">
                        Your numbers only
                    </span>
                <?php endif; ?>
            </div>
            <p class="text-sm text-slate-600 mt-1">
                <?= $isScopedAgent
                    ? 'Performance summary for your assigned conversations and deals'
                    : 'Team performance, conversion metrics, and assignment rotation' ?>
                for <span class="font-semibold text-slate-800"><?= e($crmTenantName) ?></span>
                (last <?= (int) $crmReportDays ?> days).
            </p>
        </div>
        <div class="flex items-center gap-2 flex-wrap shrink-0">
            <?php if (count($crmWorkspaces) > 1): ?>
            <form method="post" action="<?= e(base_url('index.php?page=crm-team-switch')) ?>" class="flex items-center gap-1.5">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="redirect" value="crm-reports">
                <label class="sr-only" for="reportsWorkspaceSwitch">Switch CRM workspace</label>
                <select id="reportsWorkspaceSwitch" name="tenant_user_id" onchange="this.form.submit()"
                        class="px-2.5 py-2 text-xs font-semibold border border-slate-300 rounded-lg bg-white text-slate-800">
                    <?php foreach ($crmWorkspaces as $ws): ?>
                        <option value="<?= (int) $ws['tenant_user_id'] ?>" <?= (int) $ws['tenant_user_id'] === (int) $crmTenantUserId ? 'selected' : '' ?>>
                            <?= e((string) $ws['tenant_name']) ?> (<?= e(CrmPermissions::roleLabel((string) $ws['role'])) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </form>
            <?php endif; ?>
            <a href="<?= e(base_url('index.php?page=crm-deals')) ?>"
               class="inline-flex items-center px-3 py-2 text-xs font-semibold text-slate-800 bg-white border border-slate-300 rounded-lg hover:bg-slate-50 transition-colors">
                Deals
            </a>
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

    <!-- Date Range Filter -->
    <div class="flex flex-wrap items-center justify-between gap-3 bg-white border border-slate-200 rounded-xl p-3 shadow-sm">
        <div class="flex items-center gap-1.5 flex-wrap" role="group" aria-label="Report time window">
            <span class="text-xs font-semibold text-slate-600 mr-1">Window:</span>
            <?php foreach ($crmReportDayPresets as $preset): ?>
                <?php $active = ((int) $preset === (int) $crmReportDays); ?>
                <a href="<?= e(base_url('index.php?page=crm-reports&days=' . (int) $preset)) ?>"
                   class="px-3 py-1.5 text-xs font-semibold rounded-lg border transition-colors <?= $active
                       ? 'bg-slate-900 text-white border-slate-900'
                       : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-50' ?>">
                    Last <?= (int) $preset ?>d
                </a>
            <?php endforeach; ?>
        </div>
        <form method="get" action="<?= e(base_url('index.php')) ?>" class="flex items-center gap-2">
            <input type="hidden" name="page" value="crm-reports">
            <label for="crmReportDaysInput" class="text-xs font-semibold text-slate-600">Custom days</label>
            <input id="crmReportDaysInput" name="days" type="number" min="1" max="365"
                   value="<?= (int) $crmReportDays ?>"
                   class="w-20 px-2.5 py-1.5 text-xs border border-slate-300 rounded-lg text-slate-900">
            <button type="submit" class="px-3 py-1.5 text-xs font-semibold bg-slate-800 text-white rounded-lg hover:bg-slate-900 transition-colors">
                Apply
            </button>
        </form>
    </div>

    <!-- Feedback banner -->
    <div id="crmReportsAlert" role="status" aria-live="polite" hidden class="p-3.5 rounded-xl border text-sm font-medium"></div>

    <?php if (empty($reportTables['conversations'])): ?>
        <div role="alert" class="p-4 rounded-xl bg-amber-50 border border-amber-200 text-amber-900 text-sm font-medium">
            Conversation tables are not available yet. Run database migrations to populate reporting metrics.
        </div>
    <?php endif; ?>

    <!-- KPI Cards -->
    <div class="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-6 gap-3">
        <div class="bg-white border border-slate-200 rounded-xl p-3.5 shadow-sm">
            <p class="text-[11px] font-semibold text-slate-600 uppercase tracking-wide">Total Chats</p>
            <p class="text-2xl font-bold text-slate-900 mt-1"><?= (int) ($convStats['total'] ?? 0) ?></p>
            <?php if (!$isScopedAgent): ?>
                <p class="text-[11px] text-slate-500 mt-1"><?= (int) ($convStats['unassigned'] ?? 0) ?> unassigned</p>
            <?php endif; ?>
        </div>
        <div class="bg-white border border-slate-200 rounded-xl p-3.5 shadow-sm">
            <p class="text-[11px] font-semibold text-slate-600 uppercase tracking-wide">Open</p>
            <p class="text-2xl font-bold text-sky-700 mt-1"><?= (int) ($convStats['open'] ?? 0) ?></p>
        </div>
        <div class="bg-white border border-slate-200 rounded-xl p-3.5 shadow-sm">
            <p class="text-[11px] font-semibold text-slate-600 uppercase tracking-wide">Pending</p>
            <p class="text-2xl font-bold text-amber-700 mt-1"><?= (int) ($convStats['pending'] ?? 0) ?></p>
        </div>
        <div class="bg-white border border-slate-200 rounded-xl p-3.5 shadow-sm">
            <p class="text-[11px] font-semibold text-slate-600 uppercase tracking-wide">Resolved</p>
            <p class="text-2xl font-bold text-emerald-700 mt-1"><?= (int) ($convStats['resolved'] ?? 0) ?></p>
            <p class="text-[11px] text-emerald-700 font-semibold mt-1"><?= e(number_format((float) ($convStats['resolution_rate'] ?? 0), 1)) ?>% rate</p>
        </div>
        <div class="bg-white border border-slate-200 rounded-xl p-3.5 shadow-sm">
            <p class="text-[11px] font-semibold text-slate-600 uppercase tracking-wide">Avg First Reply</p>
            <p class="text-2xl font-bold text-slate-900 mt-1"><?= e((string) ($respStats['avg_first_response_label'] ?? '—')) ?></p>
            <p class="text-[11px] text-slate-500 mt-1"><?= (int) ($respStats['first_response_samples'] ?? 0) ?> samples</p>
        </div>
        <div class="bg-white border border-slate-200 rounded-xl p-3.5 shadow-sm">
            <p class="text-[11px] font-semibold text-slate-600 uppercase tracking-wide">Avg Resolution</p>
            <p class="text-2xl font-bold text-slate-900 mt-1"><?= e((string) ($respStats['avg_resolution_label'] ?? '—')) ?></p>
            <p class="text-[11px] text-slate-500 mt-1"><?= (int) ($respStats['resolution_samples'] ?? 0) ?> samples</p>
        </div>
    </div>

    <!-- Round-Robin Assignment Panel (Owner / Supervisor only) -->
    <?php if ($crmCanManageRoundRobin): ?>
    <section id="crmRoundRobinSection" class="bg-white border border-slate-200 rounded-xl p-4 shadow-sm space-y-4" aria-label="Round-robin assignment">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
            <div>
                <div class="flex items-center gap-2 flex-wrap">
                    <h2 class="text-sm font-bold text-slate-900">Round-Robin Assignment</h2>
                    <span id="crmRrStatusBadge"
                          class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-bold border <?= $rrEnabled
                              ? 'bg-emerald-50 text-emerald-800 border-emerald-200'
                              : 'bg-slate-100 text-slate-700 border-slate-200' ?>">
                        <?= $rrEnabled ? 'Enabled' : 'Disabled' ?>
                    </span>
                </div>
                <p class="text-xs text-slate-600 mt-1">
                    Automatically rotates assignments in ascending user ID order.
                    Pool rule: active <strong>agents</strong> first; if none exist, falls back to active <strong>supervisors</strong>, then the <strong>primary owner</strong>.
                </p>
            </div>

            <form id="crmRrToggleForm" method="post" action="<?= e(base_url('index.php?page=crm-round-robin')) ?>" class="shrink-0">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input id="crmRrEnabledInput" type="hidden" name="enabled" value="<?= $rrEnabled ? '0' : '1' ?>">
                <button id="crmRrToggleBtn" type="submit"
                        <?= $crmRoundRobinTableReady ? '' : 'disabled' ?>
                        class="px-3.5 py-2 text-xs font-semibold rounded-lg border transition-colors cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed <?= $rrEnabled
                            ? 'bg-white text-rose-700 border-rose-300 hover:bg-rose-50'
                            : 'bg-emerald-600 text-white border-emerald-600 hover:bg-emerald-700' ?>">
                    <?= $rrEnabled ? 'Disable round-robin' : 'Enable round-robin' ?>
                </button>
            </form>
        </div>

        <?php if (!$crmRoundRobinTableReady): ?>
            <div role="alert" class="p-3 rounded-lg bg-amber-50 border border-amber-200 text-amber-900 text-xs font-medium">
                Database migration <strong>066_crm_round_robin.sql</strong> has not been applied yet. Run migrations to enable round-robin assignment.
            </div>
        <?php endif; ?>

        <div class="grid grid-cols-1 md:grid-cols-3 gap-3 text-xs">
            <div class="rounded-lg border border-slate-200 bg-slate-50/70 p-3">
                <p class="text-[11px] font-semibold text-slate-500 uppercase tracking-wide">Last Assigned Pointer</p>
                <p id="crmRrPointerLabel" class="text-sm font-bold text-slate-900 mt-1"><?= e($rrMemberLabel($rrLastId)) ?></p>
                <p id="crmRrUpdatedAt" class="text-[11px] text-slate-500 mt-0.5">
                    <?= $rrUpdatedAt !== '' ? 'Updated: ' . e($rrUpdatedAt) . ' UTC' : 'No rotation recorded yet.' ?>
                </p>
            </div>
            <div class="rounded-lg border border-slate-200 bg-slate-50/70 p-3">
                <p class="text-[11px] font-semibold text-slate-500 uppercase tracking-wide">Next Up</p>
                <p id="crmRrNextLabel" class="text-sm font-bold text-emerald-700 mt-1">
                    <?= $crmRoundRobinNext !== null ? e((string) $crmRoundRobinNext['name']) : 'None eligible' ?>
                </p>
                <p class="text-[11px] text-slate-500 mt-0.5">
                    Pool: <?= e($poolTypeLabel((string) ($crmRoundRobinPool['pool_type'] ?? 'none'))) ?>
                </p>
            </div>
            <div class="rounded-lg border border-slate-200 bg-slate-50/70 p-3">
                <p class="text-[11px] font-semibold text-slate-500 uppercase tracking-wide">Rotation Order</p>
                <p id="crmRrPoolList" class="text-xs font-medium text-slate-800 mt-1">
                    <?php
                    $poolMembers = $crmRoundRobinPool['members'] ?? [];
                    if ($poolMembers === []) {
                        echo 'No eligible members';
                    } else {
                        $labels = array_map(
                            static fn(array $m): string => (string) $m['name'] . ' (#' . (int) $m['user_id'] . ')',
                            $poolMembers
                        );
                        echo e(implode(' → ', $labels));
                    }
                    ?>
                </p>
            </div>
        </div>

        <!-- Manual Assign Next -->
        <div class="border-t border-slate-100 pt-3 flex flex-col lg:flex-row lg:items-end justify-between gap-3">
            <div class="max-w-xl">
                <p class="text-xs font-bold text-slate-800">Manual “Assign Next”</p>
                <p class="text-xs text-slate-600 mt-0.5">
                    Enter a 1:1 conversation ID to assign it to the next eligible member in the rotation and advance the pointer atomically.
                    Requires round-robin to be enabled; writes an assignment event to conversation history when available.
                </p>
            </div>
            <form id="crmRrAssignForm" method="post" action="<?= e(base_url('index.php?page=crm-round-robin-assign')) ?>" class="flex items-end gap-2 shrink-0">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <div>
                    <label for="crmRrConversationId" class="block text-[11px] font-semibold text-slate-600 mb-1">Conversation ID</label>
                    <input id="crmRrConversationId" name="conversation_id" type="number" min="1" required
                           placeholder="e.g. 42"
                           class="w-32 px-2.5 py-2 text-xs border border-slate-300 rounded-lg text-slate-900">
                </div>
                <button id="crmRrAssignBtn" type="submit"
                        <?= ($crmRoundRobinTableReady && $rrEnabled) ? '' : 'disabled' ?>
                        class="px-3.5 py-2 text-xs font-semibold bg-slate-900 text-white rounded-lg hover:bg-slate-800 transition-colors cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed">
                    Assign next
                </button>
            </form>
        </div>

        <noscript>
            <p class="text-xs text-slate-500">JavaScript is disabled. Forms will submit and reload the page normally.</p>
        </noscript>
    </section>
    <?php endif; ?>

    <!-- Agent Performance + Priority Breakdown -->
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">
        <!-- Agent Performance -->
        <section class="lg:col-span-2 bg-white border border-slate-200 rounded-xl shadow-sm overflow-hidden" aria-label="Agent performance">
            <div class="px-4 py-3 border-b border-slate-100 flex items-center justify-between gap-2">
                <h2 class="text-sm font-bold text-slate-900">Agent Performance</h2>
                <span class="text-xs text-slate-500"><?= count($agentRows) ?> row(s)</span>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full text-xs">
                    <thead class="bg-slate-50 text-slate-600 uppercase tracking-wide text-[11px]">
                        <tr>
                            <th class="px-4 py-2.5 text-left font-semibold">Member</th>
                            <th class="px-4 py-2.5 text-right font-semibold">Assigned</th>
                            <th class="px-4 py-2.5 text-right font-semibold">Open</th>
                            <th class="px-4 py-2.5 text-right font-semibold">Pending</th>
                            <th class="px-4 py-2.5 text-right font-semibold">Resolved</th>
                            <th class="px-4 py-2.5 text-right font-semibold">Resolution Rate</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <?php if ($agentRows === []): ?>
                            <tr>
                                <td colspan="6" class="px-4 py-6 text-center text-slate-500">No conversation activity in this time window.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($agentRows as $row): ?>
                                <tr class="hover:bg-slate-50/70">
                                    <td class="px-4 py-2.5 font-semibold text-slate-900"><?= e((string) ($row['name'] ?? 'Unknown')) ?></td>
                                    <td class="px-4 py-2.5 text-right text-slate-800 font-medium"><?= (int) ($row['assigned'] ?? 0) ?></td>
                                    <td class="px-4 py-2.5 text-right text-sky-700"><?= (int) ($row['open'] ?? 0) ?></td>
                                    <td class="px-4 py-2.5 text-right text-amber-700"><?= (int) ($row['pending'] ?? 0) ?></td>
                                    <td class="px-4 py-2.5 text-right text-emerald-700 font-medium"><?= (int) ($row['resolved'] ?? 0) ?></td>
                                    <td class="px-4 py-2.5 text-right font-semibold text-slate-900"><?= e(number_format((float) ($row['resolution_rate'] ?? 0), 1)) ?>%</td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <!-- Priority Breakdown -->
        <section class="bg-white border border-slate-200 rounded-xl shadow-sm overflow-hidden" aria-label="Priority breakdown">
            <div class="px-4 py-3 border-b border-slate-100">
                <h2 class="text-sm font-bold text-slate-900">Priority Breakdown</h2>
            </div>
            <div class="p-4 space-y-3">
                <?php if (empty($reportTables['priority_column'])): ?>
                    <p class="text-xs text-slate-500">Priority metrics require migration <strong>063_crm_productivity.sql</strong>.</p>
                <?php elseif ($priorityRows === []): ?>
                    <p class="text-xs text-slate-500">No priority data for this window.</p>
                <?php else: ?>
                    <?php foreach ($priorityRows as $pRow): ?>
                        <?php $pKey = (string) ($pRow['priority'] ?? 'normal'); $pct = max(0.0, min(100.0, (float) ($pRow['share_pct'] ?? 0))); ?>
                        <div class="space-y-1">
                            <div class="flex items-center justify-between text-xs">
                                <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-bold border <?= $priorityBadgeClass($pKey) ?>">
                                    <?= e((string) ($pRow['label'] ?? ucfirst($pKey))) ?>
                                </span>
                                <span class="text-slate-700 font-semibold">
                                    <?= (int) ($pRow['count'] ?? 0) ?>
                                    <span class="text-slate-400 font-normal">(<?= e(number_format($pct, 1)) ?>%)</span>
                                </span>
                            </div>
                            <div class="w-full h-2 bg-slate-100 rounded-full overflow-hidden">
                                <div class="h-full <?= $priorityBarClass($pKey) ?>" style="width: <?= e((string) $pct) ?>%"></div>
                            </div>
                            <p class="text-[11px] text-slate-500">
                                <?= (int) ($pRow['open'] ?? 0) ?> open · <?= (int) ($pRow['resolved'] ?? 0) ?> resolved
                            </p>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </section>
    </div>

    <!-- Deal Conversion -->
    <section class="bg-white border border-slate-200 rounded-xl shadow-sm overflow-hidden" aria-label="Deal conversion">
        <div class="px-4 py-3 border-b border-slate-100 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
            <div>
                <h2 class="text-sm font-bold text-slate-900">Deal Conversion</h2>
                <p class="text-xs text-slate-500 mt-0.5">Won/lost conversion and stage totals separated by currency.</p>
            </div>
            <?php if (!empty($dealStats['available'])): ?>
                <div class="flex items-center gap-3 text-xs flex-wrap">
                    <span class="font-semibold text-slate-700">Total: <?= (int) ($dealStats['total'] ?? 0) ?></span>
                    <span class="font-semibold text-emerald-700">Won: <?= (int) ($dealStats['won'] ?? 0) ?></span>
                    <span class="font-semibold text-rose-700">Lost: <?= (int) ($dealStats['lost'] ?? 0) ?></span>
                    <span class="font-semibold text-slate-900">Win rate: <?= e(number_format((float) ($dealStats['win_rate'] ?? 0), 1)) ?>%</span>
                </div>
            <?php endif; ?>
        </div>

        <?php if (empty($dealStats['available'])): ?>
            <div class="p-4 text-xs text-slate-500">
                Deal conversion metrics require migration <strong>064_crm_sales.sql</strong>.
            </div>
        <?php else: ?>
            <div class="grid grid-cols-2 md:grid-cols-4 gap-3 p-4 border-b border-slate-100 bg-slate-50/40 text-xs">
                <div>
                    <p class="text-[11px] font-semibold text-slate-500 uppercase tracking-wide">Win Rate (Won / Closed)</p>
                    <p class="text-lg font-bold text-emerald-700 mt-0.5"><?= e(number_format((float) ($dealStats['win_rate'] ?? 0), 1)) ?>%</p>
                </div>
                <div>
                    <p class="text-[11px] font-semibold text-slate-500 uppercase tracking-wide">Conversion (Won / Total)</p>
                    <p class="text-lg font-bold text-slate-900 mt-0.5"><?= e(number_format((float) ($dealStats['conversion_rate'] ?? 0), 1)) ?>%</p>
                </div>
                <div>
                    <p class="text-[11px] font-semibold text-slate-500 uppercase tracking-wide">Pipeline Value</p>
                    <p class="text-sm font-bold text-slate-900 mt-1"><?= e($formatMoneyMap($dealStats['values_by_currency'] ?? [])) ?></p>
                </div>
                <div>
                    <p class="text-[11px] font-semibold text-slate-500 uppercase tracking-wide">Won Value</p>
                    <p class="text-sm font-bold text-emerald-700 mt-1"><?= e($formatMoneyMap($dealStats['won_values_by_currency'] ?? [])) ?></p>
                </div>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full text-xs">
                    <thead class="bg-slate-50 text-slate-600 uppercase tracking-wide text-[11px]">
                        <tr>
                            <th class="px-4 py-2.5 text-left font-semibold">Stage</th>
                            <th class="px-4 py-2.5 text-right font-semibold">Deals</th>
                            <th class="px-4 py-2.5 text-right font-semibold">Value (by currency)</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <?php foreach (($dealStats['by_stage'] ?? []) as $stageRow): ?>
                            <tr class="hover:bg-slate-50/70">
                                <td class="px-4 py-2.5 font-semibold text-slate-900"><?= e((string) ($stageRow['label'] ?? ucfirst((string) ($stageRow['stage'] ?? '')))) ?></td>
                                <td class="px-4 py-2.5 text-right text-slate-800 font-medium"><?= (int) ($stageRow['count'] ?? 0) ?></td>
                                <td class="px-4 py-2.5 text-right text-slate-700"><?= e($formatMoneyMap($stageRow['values_by_currency'] ?? [])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</div>

<script>
(() => {
    const root = document.getElementById('crmReportsPage');
    if (!root) return;

    const alertBox = document.getElementById('crmReportsAlert');
    const toggleForm = document.getElementById('crmRrToggleForm');
    const toggleBtn = document.getElementById('crmRrToggleBtn');
    const enabledInput = document.getElementById('crmRrEnabledInput');
    const statusBadge = document.getElementById('crmRrStatusBadge');
    const pointerLabel = document.getElementById('crmRrPointerLabel');
    const updatedAtEl = document.getElementById('crmRrUpdatedAt');
    const nextLabel = document.getElementById('crmRrNextLabel');
    const poolList = document.getElementById('crmRrPoolList');
    const assignForm = document.getElementById('crmRrAssignForm');
    const assignBtn = document.getElementById('crmRrAssignBtn');
    const convInput = document.getElementById('crmRrConversationId');

    let cfg = {};
    try { cfg = JSON.parse(root.dataset.config || '{}'); } catch (_) { cfg = {}; }
    const memberLabels = (cfg.member_labels && typeof cfg.member_labels === 'object') ? cfg.member_labels : {};
    const actorId = Number(cfg.actor_user_id || 0);

    const resolveMember = (uid) => {
        const n = Number(uid || 0);
        if (!n) return 'None yet';
        const base = memberLabels[String(n)] || ('User #' + n);
        return n === actorId ? (base + ' (You)') : base;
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
            alertTimer = setTimeout(() => { if (alertBox.isConnected) alertBox.hidden = true; }, 4500);
        }
    };

    const applyRoundRobinState = (data) => {
        if (!data || typeof data !== 'object') return;
        const settings = data.settings && typeof data.settings === 'object' ? data.settings : data;
        const isEnabled = Boolean(settings.round_robin_enabled ?? data.enabled);

        if (statusBadge) {
            statusBadge.textContent = isEnabled ? 'Enabled' : 'Disabled';
            statusBadge.className = 'inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-bold border ' + (
                isEnabled
                    ? 'bg-emerald-50 text-emerald-800 border-emerald-200'
                    : 'bg-slate-100 text-slate-700 border-slate-200'
            );
        }
        if (enabledInput) enabledInput.value = isEnabled ? '0' : '1';
        if (toggleBtn) {
            toggleBtn.textContent = isEnabled ? 'Disable round-robin' : 'Enable round-robin';
            toggleBtn.className = 'px-3.5 py-2 text-xs font-semibold rounded-lg border transition-colors cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed ' + (
                isEnabled
                    ? 'bg-white text-rose-700 border-rose-300 hover:bg-rose-50'
                    : 'bg-emerald-600 text-white border-emerald-600 hover:bg-emerald-700'
            );
        }
        if (assignBtn) assignBtn.disabled = !isEnabled;

        const lastId = settings.last_assigned_member_user_id ?? data.last_assigned_member_user_id;
        if (pointerLabel && lastId !== undefined) {
            pointerLabel.textContent = resolveMember(lastId);
        }
        if (updatedAtEl && settings.updated_at) {
            updatedAtEl.textContent = 'Updated: ' + String(settings.updated_at) + ' UTC';
        }
        if (nextLabel && Object.prototype.hasOwnProperty.call(data, 'next_assignee')) {
            const nxt = data.next_assignee;
            nextLabel.textContent = (nxt && nxt.name) ? String(nxt.name) : 'None eligible';
        }
        if (poolList && Array.isArray(data.eligible_members)) {
            if (data.eligible_members.length === 0) {
                poolList.textContent = 'No eligible members';
            } else {
                const txt = data.eligible_members
                    .map((m) => String(m.name || ('User #' + m.user_id)) + ' (#' + Number(m.user_id) + ')')
                    .join(' → ');
                poolList.textContent = txt;
            }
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
            const err = (d && d.error)
                ? String(d.error)
                : (res.status === 401 || res.status === 419 ? 'Session expired. Refresh and try again.' : 'Request failed.');
            throw new Error(err);
        }
        return d;
    };

    const onToggleSubmit = async (e) => {
        if (!toggleForm || e.target !== toggleForm) return;
        e.preventDefault();
        if (toggleForm.dataset.busy === '1') return;
        toggleForm.dataset.busy = '1';
        if (toggleBtn) toggleBtn.disabled = true;
        try {
            const d = await postAjax(toggleForm.action, new FormData(toggleForm));
            applyRoundRobinState(d);
            showAlert(d.message || 'Round-robin settings updated.', false);
        } catch (err) {
            showAlert(err.message || 'Could not update round-robin settings.', true);
        } finally {
            delete toggleForm.dataset.busy;
            if (toggleBtn) toggleBtn.disabled = false;
        }
    };

    const onAssignSubmit = async (e) => {
        if (!assignForm || e.target !== assignForm) return;
        e.preventDefault();
        if (assignForm.dataset.busy === '1') return;
        assignForm.dataset.busy = '1';
        if (assignBtn) assignBtn.disabled = true;
        try {
            const d = await postAjax(assignForm.action, new FormData(assignForm));
            applyRoundRobinState(d);
            const assignedLabel = d.assigned_user_name || (d.assigned_user_id ? resolveMember(d.assigned_user_id) : null);
            if (assignedLabel) {
                showAlert(d.message || ('Conversation assigned to ' + assignedLabel + '.'), false);
                if (convInput) convInput.value = '';
            } else {
                showAlert(d.message || 'No assignment made (round-robin disabled or no eligible members).', true);
            }
        } catch (err) {
            showAlert(err.message || 'Could not assign conversation.', true);
        } finally {
            delete assignForm.dataset.busy;
            if (assignBtn) {
                assignBtn.disabled = enabledInput ? (enabledInput.value === '1') : false;
            }
        }
    };

    const onSubmit = (e) => {
        if (toggleForm && e.target === toggleForm) {
            onToggleSubmit(e);
        } else if (assignForm && e.target === assignForm) {
            onAssignSubmit(e);
        }
    };

    root.addEventListener('submit', onSubmit);

    const teardownCrmReports = () => {
        clearTimeout(alertTimer);
        root.removeEventListener('submit', onSubmit);
    };
    if (window.WGNavShell && typeof window.WGNavShell.registerCleanup === 'function') {
        window.WGNavShell.registerCleanup(teardownCrmReports);
    }
})();
</script>
