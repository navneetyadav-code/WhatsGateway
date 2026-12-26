<?php
declare(strict_types=1);
/** CRM Tasks (Phase 3 step 1): follow-ups linked to phones/deals with overdue highlight. */
$roleBadgeClass = static fn(string $role): string => match (CrmPermissions::normalizeRole($role)) {
    CrmPermissions::ROLE_OWNER => 'bg-slate-900 text-white border-slate-900',
    CrmPermissions::ROLE_SUPERVISOR => 'bg-sky-50 text-sky-800 border-sky-200',
    default => 'bg-emerald-50 text-emerald-800 border-emerald-200',
};
$priorityBadgeClass = static fn(string $priority): string => match (strtolower($priority)) {
    'high' => 'bg-rose-50 text-rose-800 border-rose-200',
    'low' => 'bg-slate-100 text-slate-700 border-slate-200',
    default => 'bg-sky-50 text-sky-800 border-sky-200',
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
$isEditingTask = is_array($crmEditTask);
$taskFormAction = $isEditingTask
    ? base_url('index.php?page=crm-tasks-update')
    : base_url('index.php?page=crm-tasks-create');
$tasksInitJson = json_encode([
    'actor_user_id' => $actorUserId,
    'can_assign' => $crmCanAssign,
    'member_labels' => $crmMemberLabels,
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
$activeStatusFilter = (string) ($crmTaskFilters['status'] ?? 'all');
?>
<div id="crmTasksPage" class="space-y-5"
     data-csrf="<?= e(csrf_token()) ?>"
     data-can-assign="<?= $crmCanAssign ? '1' : '0' ?>"
     data-actor-id="<?= (int) $actorUserId ?>"
     data-list-url="<?= e(base_url('index.php?page=crm-tasks-list')) ?>"
     data-create-url="<?= e(base_url('index.php?page=crm-tasks-create')) ?>"
     data-update-url="<?= e(base_url('index.php?page=crm-tasks-update')) ?>"
     data-status-url="<?= e(base_url('index.php?page=crm-tasks-status')) ?>"
     data-delete-url="<?= e(base_url('index.php?page=crm-tasks-delete')) ?>"
     data-deals-url="<?= e(base_url('index.php?page=crm-deals')) ?>"
     data-config="<?= e($tasksInitJson !== false ? $tasksInitJson : '{}') ?>">

    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <div class="flex items-center gap-2.5 flex-wrap">
                <h1 class="text-xl font-bold text-slate-900 tracking-tight">Tasks</h1>
                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-bold border <?= $roleBadgeClass($crmRole) ?>">
                    Your role: <?= e(CrmPermissions::roleLabel($crmRole)) ?>
                </span>
            </div>
            <p class="text-sm text-slate-600 mt-1">
                <?= $crmCanAssign ? 'Manage follow-up tasks across your team' : 'Track your assigned and created follow-up tasks' ?>
                for <span class="font-semibold text-slate-800"><?= e($crmTenantName) ?></span>.
            </p>
        </div>
        <div class="flex items-center gap-2 flex-wrap shrink-0">
            <?php if (count($crmWorkspaces) > 1): ?>
            <form method="post" action="<?= e(base_url('index.php?page=crm-team-switch')) ?>" class="flex items-center gap-1.5">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="redirect" value="crm-tasks">
                <label class="sr-only" for="tasksWorkspaceSwitch">Switch CRM workspace</label>
                <select id="tasksWorkspaceSwitch" name="tenant_user_id" onchange="this.form.submit()"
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
            <a href="<?= e(base_url('index.php?page=crm')) ?>"
               class="inline-flex items-center px-3 py-2 text-xs font-semibold text-slate-800 bg-white border border-slate-300 rounded-lg hover:bg-slate-50 transition-colors">
                ← Inbox
            </a>
        </div>
    </div>

    <?php if (!$crmTasksTableReady): ?>
        <div role="alert" class="p-4 rounded-xl bg-amber-50 border border-amber-200 text-amber-900 text-sm font-medium">
            Database migration <strong>064_crm_sales.sql</strong> has not been applied yet. Run migrations to enable tasks.
        </div>
    <?php endif; ?>

    <!-- Feedback banner -->
    <div id="crmTasksAlert" role="status" aria-live="polite" hidden class="p-3.5 rounded-xl border text-sm font-medium"></div>

    <!-- Summary cards -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
        <div class="bg-white border border-slate-200 rounded-xl p-3.5 shadow-sm">
            <p class="text-[11px] font-semibold text-slate-600 uppercase tracking-wide">Open</p>
            <p id="crmTasksStatOpen" class="text-2xl font-bold text-slate-900 mt-1"><?= (int) $crmTaskStats['open'] ?></p>
        </div>
        <div id="crmTasksOverdueCard" class="bg-white border <?= (int) $crmTaskStats['overdue'] > 0 ? 'border-rose-300 bg-rose-50/40' : 'border-slate-200' ?> rounded-xl p-3.5 shadow-sm">
            <p id="crmTasksOverdueLabel" class="text-[11px] font-semibold <?= (int) $crmTaskStats['overdue'] > 0 ? 'text-rose-800' : 'text-slate-600' ?> uppercase tracking-wide">Overdue</p>
            <p id="crmTasksStatOverdue" class="text-2xl font-bold <?= (int) $crmTaskStats['overdue'] > 0 ? 'text-rose-700' : 'text-slate-700' ?> mt-1"><?= (int) $crmTaskStats['overdue'] ?></p>
        </div>
        <div class="bg-white border border-slate-200 rounded-xl p-3.5 shadow-sm">
            <p class="text-[11px] font-semibold text-slate-600 uppercase tracking-wide">Due Today</p>
            <p id="crmTasksStatToday" class="text-2xl font-bold text-amber-700 mt-1"><?= (int) $crmTaskStats['due_today'] ?></p>
        </div>
        <div class="bg-white border border-slate-200 rounded-xl p-3.5 shadow-sm">
            <p class="text-[11px] font-semibold text-slate-600 uppercase tracking-wide">Completed</p>
            <p id="crmTasksStatDone" class="text-2xl font-bold text-emerald-700 mt-1"><?= (int) $crmTaskStats['done'] ?></p>
        </div>
    </div>

    <!-- Create / Edit Task Form -->
    <section class="bg-white border border-slate-200 rounded-xl p-4 shadow-sm" aria-label="Create or edit task">
        <div class="flex items-center justify-between gap-2 mb-3">
            <h2 id="crmTaskFormHeading" class="text-sm font-bold text-slate-900">
                <?= $isEditingTask ? 'Edit Task' : 'New Task' ?>
            </h2>
            <a id="crmTaskCancelEdit" href="<?= e(base_url('index.php?page=crm-tasks')) ?>"
               class="text-xs font-semibold text-slate-600 hover:text-slate-900"
               <?= $isEditingTask ? '' : 'hidden' ?>>Cancel edit</a>
        </div>
        <form id="crmTaskForm" method="post" action="<?= e($taskFormAction) ?>"
              data-mode="<?= $isEditingTask ? 'update' : 'create' ?>"
              class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-12 gap-3 items-end">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="task_id" id="crmTaskId" value="<?= $isEditingTask ? (int) $crmEditTask['id'] : '' ?>">

            <div class="lg:col-span-4">
                <label for="crmTaskTitle" class="block text-xs font-semibold text-slate-700 mb-1">Task title</label>
                <input id="crmTaskTitle" name="title" type="text" required maxlength="200"
                       value="<?= e($isEditingTask ? (string) $crmEditTask['title'] : '') ?>"
                       placeholder="e.g. Send revised quotation"
                       class="w-full px-3 py-2 text-sm border border-slate-300 rounded-lg text-slate-900 focus:outline-none focus:ring-2 focus:ring-emerald-500/30 focus:border-emerald-600">
            </div>
            <div class="lg:col-span-2">
                <label for="crmTaskDueDate" class="block text-xs font-semibold text-slate-700 mb-1">Due date</label>
                <input id="crmTaskDueDate" name="due_date" type="date"
                       value="<?= e($isEditingTask ? (string) ($crmEditTask['due_date'] ?? '') : '') ?>"
                       class="w-full px-2.5 py-2 text-sm border border-slate-300 rounded-lg text-slate-900">
            </div>
            <div class="lg:col-span-2">
                <label for="crmTaskPriority" class="block text-xs font-semibold text-slate-700 mb-1">Priority</label>
                <select id="crmTaskPriority" name="priority"
                        class="w-full px-2.5 py-2 text-sm border border-slate-300 rounded-lg bg-white text-slate-900">
                    <?php $prioSel = $isEditingTask ? (string) $crmEditTask['priority'] : 'normal'; ?>
                    <?php foreach (CrmTasksRepository::PRIORITIES as $pk): ?>
                        <option value="<?= e($pk) ?>" <?= $prioSel === $pk ? 'selected' : '' ?>><?= e(CrmTasksRepository::priorityLabel($pk)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="lg:col-span-2">
                <label for="crmTaskPhone" class="block text-xs font-semibold text-slate-700 mb-1">Contact phone</label>
                <input id="crmTaskPhone" name="contact_phone" type="text" maxlength="80"
                       value="<?= e($isEditingTask ? (string) ($crmEditTask['contact_phone'] ?? $crmTaskFilters['contact_phone']) : (string) $crmTaskFilters['contact_phone']) ?>"
                       placeholder="Optional"
                       class="w-full px-3 py-2 text-sm border border-slate-300 rounded-lg text-slate-900">
            </div>
            <div class="lg:col-span-2">
                <label for="crmTaskDeal" class="block text-xs font-semibold text-slate-700 mb-1">Linked deal</label>
                <select id="crmTaskDeal" name="deal_id"
                        class="w-full px-2.5 py-2 text-sm border border-slate-300 rounded-lg bg-white text-slate-900">
                    <option value="">None</option>
                    <?php $dealSel = $isEditingTask ? (int) ($crmEditTask['deal_id'] ?? 0) : (int) ($crmTaskFilters['deal_id'] ?: 0); ?>
                    <?php foreach ($crmDealOptions as $opt): ?>
                        <option value="<?= (int) $opt['id'] ?>" <?= $dealSel === (int) $opt['id'] ? 'selected' : '' ?>>
                            <?= e((string) $opt['title']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <?php if ($crmCanAssign): ?>
            <div class="lg:col-span-3">
                <label for="crmTaskAssignee" class="block text-xs font-semibold text-slate-700 mb-1">Assignee</label>
                <select id="crmTaskAssignee" name="assignee_user_id"
                        class="w-full px-2.5 py-2 text-sm border border-slate-300 rounded-lg bg-white text-slate-900">
                    <option value="">Unassigned</option>
                    <?php $assSel = $isEditingTask ? (int) ($crmEditTask['assignee_user_id'] ?? 0) : 0; ?>
                    <?php foreach ($crmAssignableMembers as $m): ?>
                        <option value="<?= (int) $m['user_id'] ?>" <?= $assSel === (int) $m['user_id'] ? 'selected' : '' ?>>
                            <?= e((string) $m['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <div class="<?= $crmCanAssign ? 'lg:col-span-7' : 'lg:col-span-10' ?>">
                <label for="crmTaskNotes" class="block text-xs font-semibold text-slate-700 mb-1">Notes</label>
                <input id="crmTaskNotes" name="notes" type="text" maxlength="4000"
                       value="<?= e($isEditingTask ? (string) ($crmEditTask['notes'] ?? '') : '') ?>"
                       placeholder="Optional details"
                       class="w-full px-3 py-2 text-sm border border-slate-300 rounded-lg text-slate-900">
            </div>
            <div class="lg:col-span-2">
                <button id="crmTaskSubmit" type="submit" <?= $crmTasksTableReady ? '' : 'disabled' ?>
                        class="w-full px-4 py-2 text-sm font-bold text-white bg-emerald-700 hover:bg-emerald-800 disabled:bg-slate-300 disabled:cursor-not-allowed rounded-lg transition-colors cursor-pointer">
                    <?= $isEditingTask ? 'Save changes' : 'Add task' ?>
                </button>
            </div>
        </form>
    </section>

    <!-- Filters -->
    <form id="crmTasksFilterForm" method="get" action="<?= e(base_url('index.php')) ?>"
          class="flex flex-wrap items-center gap-2.5">
        <input type="hidden" name="page" value="crm-tasks">
        <input type="hidden" name="status" id="crmTasksFilterStatus" value="<?= e($activeStatusFilter) ?>">
        <?php if ($crmTaskFilters['contact_phone'] !== ''): ?>
            <input type="hidden" name="contact_phone" id="crmTasksFilterPhone" value="<?= e((string) $crmTaskFilters['contact_phone']) ?>">
        <?php endif; ?>
        <div class="inline-flex rounded-lg border border-slate-300 bg-white overflow-hidden" role="group" aria-label="Filter by status">
            <?php foreach (['all' => 'All', 'open' => 'Open', 'overdue' => 'Overdue', 'done' => 'Done'] as $sVal => $sLabel): ?>
                <a href="<?= e(base_url('index.php?page=crm-tasks&status=' . $sVal)) ?>" data-status-tab="<?= e($sVal) ?>"
                   class="px-3 py-1.5 text-xs font-semibold cursor-pointer <?= $activeStatusFilter === $sVal ? 'bg-slate-900 text-white' : 'text-slate-700 hover:bg-slate-50' ?>">
                    <?= e($sLabel) ?>
                </a>
            <?php endforeach; ?>
        </div>
        <label class="sr-only" for="crmTasksFilterPriority">Priority filter</label>
        <select id="crmTasksFilterPriority" name="priority"
                class="w-auto px-2.5 py-1.5 text-xs font-semibold bg-white border border-slate-300 rounded-lg text-slate-800">
            <option value="">All priorities</option>
            <?php foreach (CrmTasksRepository::PRIORITIES as $pk): ?>
                <option value="<?= e($pk) ?>" <?= $crmTaskFilters['priority'] === $pk ? 'selected' : '' ?>><?= e(CrmTasksRepository::priorityLabel($pk)) ?></option>
            <?php endforeach; ?>
        </select>
        <?php if ($crmCanAssign): ?>
        <label class="sr-only" for="crmTasksFilterAssignee">Assignee filter</label>
        <select id="crmTasksFilterAssignee" name="assignee_user_id"
                class="w-auto px-2.5 py-1.5 text-xs font-semibold bg-white border border-slate-300 rounded-lg text-slate-800">
            <option value="">All assignees</option>
            <option value="unassigned" <?= $crmTaskFilters['assignee_user_id'] === 'unassigned' ? 'selected' : '' ?>>Unassigned</option>
            <?php foreach ($crmAssignableMembers as $m): ?>
                <option value="<?= (int) $m['user_id'] ?>" <?= (string) $crmTaskFilters['assignee_user_id'] === (string) $m['user_id'] ? 'selected' : '' ?>>
                    <?= e((string) $m['name']) ?>
                </option>
            <?php endforeach; ?>
        </select>
        <?php endif; ?>
        <label class="sr-only" for="crmTasksFilterDeal">Deal filter</label>
        <select id="crmTasksFilterDeal" name="deal_id"
                class="w-auto px-2.5 py-1.5 text-xs font-semibold bg-white border border-slate-300 rounded-lg text-slate-800 max-w-[180px]">
            <option value="">All deals</option>
            <?php foreach ($crmDealOptions as $opt): ?>
                <option value="<?= (int) $opt['id'] ?>" <?= (string) $crmTaskFilters['deal_id'] === (string) $opt['id'] ? 'selected' : '' ?>>
                    <?= e((string) $opt['title']) ?>
                </option>
            <?php endforeach; ?>
        </select>
        <label class="sr-only" for="crmTasksSearch">Search tasks</label>
        <input id="crmTasksSearch" name="q" type="search" value="<?= e((string) $crmTaskFilters['search']) ?>"
               placeholder="Search tasks…"
               class="flex-1 min-w-[160px] max-w-xs px-3 py-1.5 text-sm bg-white border border-slate-300 rounded-lg text-slate-900">
        <button type="submit" class="px-3 py-1.5 text-xs font-semibold bg-slate-900 text-white rounded-lg hover:bg-slate-800 cursor-pointer">
            Filter
        </button>
    </form>

    <!-- Tasks Table -->
    <section class="bg-white border border-slate-200 rounded-xl shadow-sm overflow-hidden" aria-label="Task list">
        <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse">
                <thead>
                    <tr class="border-b border-slate-200 bg-slate-50 text-[11px] font-bold uppercase tracking-wider text-slate-600">
                        <th class="px-4 py-3 w-20">Status</th>
                        <th class="px-4 py-3">Task</th>
                        <th class="px-4 py-3">Due</th>
                        <th class="px-4 py-3">Priority</th>
                        <th class="px-4 py-3">Assignee</th>
                        <th class="px-4 py-3 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody id="crmTasksTableBody" class="divide-y divide-slate-100 text-sm">
                    <?php if ($crmTasks === []): ?>
                        <tr>
                            <td colspan="6" class="px-4 py-8 text-center text-sm text-slate-500">No tasks match the current filter.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($crmTasks as $t):
                            $tId = (int) $t['id'];
                            $isDone = ($t['status'] === 'done');
                            $isOverdue = !empty($t['is_overdue']);
                            $nextStatus = $isDone ? 'open' : 'done';
                            $tJson = json_encode($t, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
                        ?>
                        <tr data-task-id="<?= $tId ?>"
                            data-task-json="<?= e($tJson !== false ? $tJson : '{}') ?>"
                            class="<?= $isOverdue ? 'bg-rose-50/50 hover:bg-rose-50/80' : 'hover:bg-slate-50/70' ?> transition-colors">
                            <td class="px-4 py-3 whitespace-nowrap">
                                <form method="post" action="<?= e(base_url('index.php?page=crm-tasks-status')) ?>" class="inline" data-task-action="status">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="task_id" value="<?= $tId ?>">
                                    <input type="hidden" name="status" value="<?= e($nextStatus) ?>">
                                    <button type="submit"
                                            class="px-2.5 py-1 text-[11px] font-bold rounded-lg border cursor-pointer <?= $isDone ? 'bg-emerald-50 text-emerald-800 border-emerald-200 hover:bg-emerald-100' : 'bg-white text-slate-700 border-slate-300 hover:bg-slate-50' ?>">
                                        <?= $isDone ? 'Done ✓' : 'Mark done' ?>
                                    </button>
                                </form>
                            </td>
                            <td class="px-4 py-3">
                                <p class="font-semibold <?= $isDone ? 'line-through text-slate-500' : 'text-slate-900' ?> break-words">
                                    <?= e((string) $t['title']) ?>
                                </p>
                                <?php if (!empty($t['deal_title']) || !empty($t['contact_phone'])): ?>
                                <div class="flex flex-wrap items-center gap-2 mt-1 text-[11px] text-slate-600">
                                    <?php if (!empty($t['deal_title'])): ?>
                                        <span class="px-1.5 py-0.5 rounded bg-slate-100 border border-slate-200 font-medium">
                                            Deal: <?= e((string) $t['deal_title']) ?>
                                        </span>
                                    <?php endif; ?>
                                    <?php if (!empty($t['contact_phone'])): ?>
                                        <span class="px-1.5 py-0.5 rounded bg-slate-100 border border-slate-200 font-mono">
                                            <?= e((string) $t['contact_phone']) ?>
                                        </span>
                                    <?php endif; ?>
                                </div>
                                <?php endif; ?>
                                <?php if (!empty($t['notes'])): ?>
                                    <p class="text-xs text-slate-500 mt-1 break-words"><?= e((string) $t['notes']) ?></p>
                                <?php endif; ?>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap text-xs">
                                <?php if (!empty($t['due_date'])): ?>
                                    <span class="font-semibold <?= $isOverdue ? 'text-rose-700' : 'text-slate-700' ?>">
                                        <?= e((string) $t['due_date']) ?>
                                    </span>
                                    <?php if ($isOverdue): ?>
                                        <span class="ml-1.5 inline-flex items-center px-1.5 py-0.5 text-[10px] font-bold rounded bg-rose-100 text-rose-800 border border-rose-200">
                                            Overdue
                                        </span>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span class="text-slate-400">No due date</span>
                                <?php endif; ?>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap">
                                <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-bold border <?= $priorityBadgeClass((string) $t['priority']) ?>">
                                    <?= e((string) $t['priority_label']) ?>
                                </span>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap text-xs text-slate-700">
                                <?= e($assigneeLabel($t['assignee_user_id'])) ?>
                            </td>
                            <td class="px-4 py-3 text-right whitespace-nowrap">
                                <div class="inline-flex items-center gap-2">
                                    <a href="<?= e(base_url('index.php?page=crm-tasks&edit=' . $tId)) ?>"
                                       data-task-edit="<?= $tId ?>"
                                       class="text-xs font-semibold text-sky-700 hover:text-sky-900">Edit</a>
                                    <form method="post" action="<?= e(base_url('index.php?page=crm-tasks-delete')) ?>" class="inline"
                                          data-task-action="delete" data-task-title="<?= e((string) $t['title']) ?>">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                        <input type="hidden" name="task_id" value="<?= $tId ?>">
                                        <button type="submit" class="text-xs font-semibold text-rose-700 hover:text-rose-900 cursor-pointer">Delete</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>
<script>
(() => {
    const root = document.getElementById('crmTasksPage');
    if (!root) return;

    const csrf = root.dataset.csrf || '';
    const listUrl = root.dataset.listUrl || '';
    const createUrl = root.dataset.createUrl || '';
    const updateUrl = root.dataset.updateUrl || '';
    const statusUrl = root.dataset.statusUrl || '';
    const deleteUrl = root.dataset.deleteUrl || '';
    let cfg = {};
    try { cfg = JSON.parse(root.dataset.config || '{}'); } catch (_) { cfg = {}; }
    const memberLabels = (cfg.member_labels && typeof cfg.member_labels === 'object') ? cfg.member_labels : {};
    const actorId = Number(cfg.actor_user_id || root.dataset.actorId || 0);

    const alertBox = document.getElementById('crmTasksAlert');
    const form = document.getElementById('crmTaskForm');
    const filterForm = document.getElementById('crmTasksFilterForm');
    const statusHidden = document.getElementById('crmTasksFilterStatus');
    const tbody = document.getElementById('crmTasksTableBody');
    const heading = document.getElementById('crmTaskFormHeading');
    const cancelEdit = document.getElementById('crmTaskCancelEdit');
    const submitBtn = document.getElementById('crmTaskSubmit');
    const idInput = document.getElementById('crmTaskId');

    const priorityClasses = {
        high: 'bg-rose-50 text-rose-800 border-rose-200',
        low: 'bg-slate-100 text-slate-700 border-slate-200',
        normal: 'bg-sky-50 text-sky-800 border-sky-200',
    };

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
        if (heading) heading.textContent = 'New Task';
        if (submitBtn) submitBtn.textContent = 'Add task';
        if (cancelEdit) cancelEdit.hidden = true;
    };

    const loadTaskIntoForm = (task) => {
        if (!form || !task) return;
        form.dataset.mode = 'update';
        form.action = updateUrl;
        if (idInput) idInput.value = String(task.id || '');
        const setVal = (id, v) => { const n = document.getElementById(id); if (n) n.value = v == null ? '' : String(v); };
        setVal('crmTaskTitle', task.title);
        setVal('crmTaskDueDate', task.due_date);
        setVal('crmTaskPriority', task.priority || 'normal');
        setVal('crmTaskPhone', task.contact_phone);
        setVal('crmTaskDeal', task.deal_id || '');
        setVal('crmTaskAssignee', task.assignee_user_id || '');
        setVal('crmTaskNotes', task.notes);
        if (heading) heading.textContent = 'Edit Task';
        if (submitBtn) submitBtn.textContent = 'Save changes';
        if (cancelEdit) cancelEdit.hidden = false;
        form.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    };

    const updateStats = (stats) => {
        if (!stats) return;
        const set = (id, val) => { const n = document.getElementById(id); if (n && val !== undefined) n.textContent = String(val); };
        set('crmTasksStatOpen', stats.open);
        set('crmTasksStatOverdue', stats.overdue);
        set('crmTasksStatToday', stats.due_today);
        set('crmTasksStatDone', stats.done);
        const hasOverdue = Number(stats.overdue || 0) > 0;
        const card = document.getElementById('crmTasksOverdueCard');
        const label = document.getElementById('crmTasksOverdueLabel');
        const num = document.getElementById('crmTasksStatOverdue');
        if (card) card.className = 'bg-white border ' + (hasOverdue ? 'border-rose-300 bg-rose-50/40' : 'border-slate-200') + ' rounded-xl p-3.5 shadow-sm';
        if (label) label.className = 'text-[11px] font-semibold ' + (hasOverdue ? 'text-rose-800' : 'text-slate-600') + ' uppercase tracking-wide';
        if (num) num.className = 'text-2xl font-bold ' + (hasOverdue ? 'text-rose-700' : 'text-slate-700') + ' mt-1';
    };

    const renderTasks = (tasks) => {
        if (!tbody || !Array.isArray(tasks)) return;
        tbody.replaceChildren();
        if (!tasks.length) {
            const tr = el('tr');
            const td = el('td', 'px-4 py-8 text-center text-sm text-slate-500', 'No tasks match the current filter.');
            td.colSpan = 6;
            tr.append(td);
            tbody.append(tr);
            return;
        }
        tasks.forEach((t) => {
            const isDone = t.status === 'done';
            const isOverdue = !!t.is_overdue;
            const tr = el('tr', (isOverdue ? 'bg-rose-50/50 hover:bg-rose-50/80' : 'hover:bg-slate-50/70') + ' transition-colors');
            tr.dataset.taskId = String(t.id || 0);
            tr.dataset.taskJson = JSON.stringify(t);

            // Status toggle cell
            const tdStatus = el('td', 'px-4 py-3 whitespace-nowrap');
            const sf = el('form', 'inline');
            sf.method = 'post';
            sf.action = statusUrl;
            sf.dataset.taskAction = 'status';
            sf.append(hiddenInput('csrf_token', csrf), hiddenInput('task_id', t.id), hiddenInput('status', isDone ? 'open' : 'done'));
            const sb = el('button', 'px-2.5 py-1 text-[11px] font-bold rounded-lg border cursor-pointer ' + (
                isDone ? 'bg-emerald-50 text-emerald-800 border-emerald-200 hover:bg-emerald-100' : 'bg-white text-slate-700 border-slate-300 hover:bg-slate-50'
            ), isDone ? 'Done ✓' : 'Mark done');
            sb.type = 'submit';
            sf.append(sb);
            tdStatus.append(sf);
            tr.append(tdStatus);

            // Task cell
            const tdTask = el('td', 'px-4 py-3');
            tdTask.append(el('p', 'font-semibold break-words ' + (isDone ? 'line-through text-slate-500' : 'text-slate-900'), t.title || ''));
            if (t.deal_title || t.contact_phone) {
                const badges = el('div', 'flex flex-wrap items-center gap-2 mt-1 text-[11px] text-slate-600');
                if (t.deal_title) badges.append(el('span', 'px-1.5 py-0.5 rounded bg-slate-100 border border-slate-200 font-medium', 'Deal: ' + t.deal_title));
                if (t.contact_phone) badges.append(el('span', 'px-1.5 py-0.5 rounded bg-slate-100 border border-slate-200 font-mono', t.contact_phone));
                tdTask.append(badges);
            }
            if (t.notes) tdTask.append(el('p', 'text-xs text-slate-500 mt-1 break-words', t.notes));
            tr.append(tdTask);

            // Due cell
            const tdDue = el('td', 'px-4 py-3 whitespace-nowrap text-xs');
            if (t.due_date) {
                tdDue.append(el('span', 'font-semibold ' + (isOverdue ? 'text-rose-700' : 'text-slate-700'), t.due_date));
                if (isOverdue) {
                    tdDue.append(el('span', 'ml-1.5 inline-flex items-center px-1.5 py-0.5 text-[10px] font-bold rounded bg-rose-100 text-rose-800 border border-rose-200', 'Overdue'));
                }
            } else {
                tdDue.append(el('span', 'text-slate-400', 'No due date'));
            }
            tr.append(tdDue);

            // Priority cell
            const tdPrio = el('td', 'px-4 py-3 whitespace-nowrap');
            tdPrio.append(el('span', 'inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-bold border ' + (priorityClasses[t.priority] || priorityClasses.normal), t.priority_label || 'Normal'));
            tr.append(tdPrio);

            // Assignee cell
            tr.append(el('td', 'px-4 py-3 whitespace-nowrap text-xs text-slate-700', assigneeLabel(t.assignee_user_id)));

            // Actions cell
            const tdAct = el('td', 'px-4 py-3 text-right whitespace-nowrap');
            const grp = el('div', 'inline-flex items-center gap-2');
            const ed = el('a', 'text-xs font-semibold text-sky-700 hover:text-sky-900', 'Edit');
            ed.href = '#';
            ed.dataset.taskEdit = String(t.id);
            const df = el('form', 'inline');
            df.method = 'post';
            df.action = deleteUrl;
            df.dataset.taskAction = 'delete';
            df.dataset.taskTitle = t.title || 'this task';
            df.append(hiddenInput('csrf_token', csrf), hiddenInput('task_id', t.id));
            const db = el('button', 'text-xs font-semibold text-rose-700 hover:text-rose-900 cursor-pointer', 'Delete');
            db.type = 'submit';
            df.append(db);
            grp.append(ed, df);
            tdAct.append(grp);
            tr.append(tdAct);

            tbody.append(tr);
        });
    };

    const currentFilterQuery = () => {
        if (!filterForm) return '';
        const fd = new FormData(filterForm);
        const params = new URLSearchParams();
        ['status', 'priority', 'assignee_user_id', 'deal_id', 'contact_phone'].forEach((k) => {
            const v = String(fd.get(k) || '').trim();
            if (v && v !== 'all') params.set(k, v);
        });
        const q = String(fd.get('q') || '').trim();
        if (q) params.set('search', q);
        return params.toString();
    };

    const withFilterQuery = (url) => {
        const qs = currentFilterQuery();
        return url + (qs ? (url.includes('?') ? '&' : '?') + qs : '');
    };

    const refreshTasks = async () => {
        if (!listUrl) return;
        const url = withFilterQuery(listUrl);
        const res = await fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' });
        const d = await res.json();
        if (d && d.ok) {
            if (Array.isArray(d.tasks)) renderTasks(d.tasks);
            if (d.stats) updateStats(d.stats);
        }
    };

    const syncStatusTabs = (val) => {
        root.querySelectorAll('[data-status-tab]').forEach((btn) => {
            const active = btn.getAttribute('data-status-tab') === val;
            btn.className = 'px-3 py-1.5 text-xs font-semibold cursor-pointer ' + (
                active ? 'bg-slate-900 text-white' : 'text-slate-700 hover:bg-slate-50'
            );
        });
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
            try { await refreshTasks(); } catch (err) { showAlert(err.message || 'Could not filter tasks.', true); }
            return;
        }
        const isMainForm = target === form;
        const action = target.dataset.taskAction || (isMainForm ? (target.dataset.mode || 'create') : '');
        if (!action) return;
        e.preventDefault();
        if (target.dataset.busy === '1') return;

        if (action === 'delete') {
            const title = target.dataset.taskTitle || 'this task';
            if (typeof window.confirm === 'function' && !window.confirm('Delete task "' + title + '"?')) {
                return;
            }
        }

        const btn = target.querySelector('button[type="submit"]');
        target.dataset.busy = '1';
        if (btn) btn.disabled = true;
        try {
            const d = await postAjax(withFilterQuery(target.action), new FormData(target));
            if (Array.isArray(d.tasks) && d.stats) {
                renderTasks(d.tasks);
                updateStats(d.stats);
            } else {
                await refreshTasks();
            }
            if (isMainForm) resetFormMode();
            showAlert(d.message || 'Saved.', false);
        } catch (err) {
            showAlert(err.message || 'Could not save task.', true);
        } finally {
            delete target.dataset.busy;
            if (btn) btn.disabled = false;
        }
    };

    const onClick = async (e) => {
        const target = e.target;
        if (!(target instanceof Element)) return;
        const tab = target.closest('[data-status-tab]');
        if (tab && root.contains(tab)) {
            e.preventDefault();
            const val = tab.getAttribute('data-status-tab') || 'all';
            if (statusHidden) statusHidden.value = val;
            syncStatusTabs(val);
            try { await refreshTasks(); } catch (err) { showAlert(err.message || 'Could not filter tasks.', true); }
            return;
        }
        const editLink = target.closest('[data-task-edit]');
        if (editLink && root.contains(editLink)) {
            e.preventDefault();
            const row = editLink.closest('[data-task-json]');
            if (row) {
                try { loadTaskIntoForm(JSON.parse(row.dataset.taskJson || '{}')); } catch (_) {}
            }
            return;
        }
        if (cancelEdit && (target === cancelEdit || cancelEdit.contains(target))) {
            e.preventDefault();
            resetFormMode();
        }
    };

    root.addEventListener('submit', onSubmit);
    root.addEventListener('click', onClick);

    const teardownCrmTasks = () => {
        clearTimeout(alertTimer);
        root.removeEventListener('submit', onSubmit);
        root.removeEventListener('click', onClick);
    };
    if (window.WGNavShell && typeof window.WGNavShell.registerCleanup === 'function') {
        window.WGNavShell.registerCleanup(teardownCrmTasks);
    }
})();
</script>
