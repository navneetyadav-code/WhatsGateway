<?php
declare(strict_types=1);
/** CRM Team Management (Phase 2 step 2): roles, email invites, deactivate, remove. */
$roleBadgeClass = static fn(string $role): string => match (CrmPermissions::normalizeRole($role)) {
    CrmPermissions::ROLE_OWNER => 'bg-slate-900 text-white border-slate-900',
    CrmPermissions::ROLE_SUPERVISOR => 'bg-sky-50 text-sky-800 border-sky-200',
    default => 'bg-emerald-50 text-emerald-800 border-emerald-200',
};
$statusBadgeClass = static fn(string $status): string => match ($status) {
    'active' => 'bg-emerald-50 text-emerald-800 border-emerald-200',
    'pending' => 'bg-amber-50 text-amber-800 border-amber-200',
    default => 'bg-slate-100 text-slate-700 border-slate-300',
};
?>
<div id="crmTeamPage" class="space-y-6"
     data-can-manage="<?= $crmCanManageTeam ? '1' : '0' ?>"
     data-csrf="<?= e(csrf_token()) ?>"
     data-list-url="<?= e(base_url('index.php?page=crm-team-list')) ?>"
     data-invite-url="<?= e(base_url('index.php?page=crm-team-invite')) ?>"
     data-role-url="<?= e(base_url('index.php?page=crm-team-role')) ?>"
     data-status-url="<?= e(base_url('index.php?page=crm-team-status')) ?>"
     data-remove-url="<?= e(base_url('index.php?page=crm-team-remove')) ?>">

    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <div class="flex items-center gap-2.5 flex-wrap">
                <h1 class="text-xl font-bold text-slate-900 tracking-tight">CRM Team</h1>
                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-bold border <?= $roleBadgeClass($crmRole) ?>">
                    Your role: <?= e(CrmPermissions::roleLabel($crmRole)) ?>
                </span>
            </div>
            <p class="text-sm text-slate-600 mt-1">
                Manage team members and conversation permissions for <span class="font-semibold text-slate-800"><?= e($crmTenantName) ?></span>.
            </p>
        </div>
        <div class="flex items-center gap-2 shrink-0">
            <?php if (count($crmWorkspaces) > 1): ?>
            <form method="post" action="<?= e(base_url('index.php?page=crm-team-switch')) ?>" class="flex items-center gap-1.5">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="redirect" value="crm-team">
                <label class="sr-only" for="teamWorkspaceSwitch">Switch CRM workspace</label>
                <select id="teamWorkspaceSwitch" name="tenant_user_id" onchange="this.form.submit()"
                        class="px-2.5 py-2 text-xs font-semibold border border-slate-300 rounded-lg bg-white text-slate-800">
                    <?php foreach ($crmWorkspaces as $ws): ?>
                        <option value="<?= (int) $ws['tenant_user_id'] ?>" <?= (int) $ws['tenant_user_id'] === (int) $crmTenantUserId ? 'selected' : '' ?>>
                            <?= e((string) $ws['tenant_name']) ?> (<?= e(CrmPermissions::roleLabel((string) $ws['role'])) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </form>
            <?php endif; ?>
            <a href="<?= e(base_url('index.php?page=crm')) ?>"
               class="inline-flex items-center gap-1.5 px-3.5 py-2 text-xs font-semibold text-slate-800 bg-white border border-slate-300 rounded-lg hover:bg-slate-50 transition-colors">
                ← Back to Inbox
            </a>
        </div>
    </div>

    <?php if (!$crmTeamTableReady): ?>
        <div role="alert" class="p-4 rounded-xl bg-amber-50 border border-amber-200 text-amber-900 text-sm font-medium">
            Database migration <strong>062_crm_phase2_team_members.sql</strong> has not been applied yet. Run migrations to enable team invitations and roles.
        </div>
    <?php endif; ?>

    <!-- Live Status Toast / Inline Feedback -->
    <div id="crmTeamAlert" role="status" aria-live="polite" hidden class="p-3.5 rounded-xl border text-sm font-medium"></div>

    <!-- One-time Invite Link Banner (only shown right after creating a pending invite) -->
    <div id="crmInviteBanner" hidden class="p-4 rounded-xl bg-amber-50 border border-amber-200 text-amber-950 space-y-2">
        <div class="flex items-start justify-between gap-2">
            <div>
                <p class="text-sm font-bold">Pending invite created — share this setup note</p>
                <p class="text-xs text-amber-900 mt-0.5">When <strong id="crmInviteBannerEmail"></strong> registers or signs in with that email, they automatically join this workspace with their assigned role.</p>
            </div>
            <button type="button" id="crmInviteBannerClose" class="text-amber-900 hover:text-amber-950 font-bold text-sm px-2 cursor-pointer" aria-label="Dismiss">×</button>
        </div>
        <div class="flex items-center gap-2">
            <input id="crmInviteLinkInput" type="text" readonly class="flex-1 px-3 py-1.5 text-xs font-mono bg-white border border-amber-300 rounded-lg text-slate-900">
            <button type="button" id="crmInviteCopyBtn" class="px-3 py-1.5 text-xs font-bold bg-amber-900 text-white rounded-lg hover:bg-amber-800 cursor-pointer whitespace-nowrap">Copy link</button>
        </div>
        <p class="text-[11px] text-amber-900">For security, only a SHA-256 hash of this invite token is stored. This link is shown once.</p>
    </div>

    <!-- Summary Cards -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3.5">
        <div class="bg-white border border-slate-200 rounded-xl p-4 shadow-sm">
            <p class="text-xs font-semibold text-slate-600 uppercase tracking-wide">Active Members</p>
            <p id="crmStatActive" class="text-2xl font-bold text-slate-900 mt-1"><?= (int) $crmTeamStats['active'] ?></p>
        </div>
        <div class="bg-white border border-slate-200 rounded-xl p-4 shadow-sm">
            <p class="text-xs font-semibold text-slate-600 uppercase tracking-wide">Pending Invites</p>
            <p id="crmStatPending" class="text-2xl font-bold text-amber-700 mt-1"><?= (int) $crmTeamStats['pending'] ?></p>
        </div>
        <div class="bg-white border border-slate-200 rounded-xl p-4 shadow-sm">
            <p class="text-xs font-semibold text-slate-600 uppercase tracking-wide">Supervisors</p>
            <p id="crmStatSupervisors" class="text-2xl font-bold text-sky-700 mt-1"><?= (int) $crmTeamStats['supervisors'] ?></p>
        </div>
        <div class="bg-white border border-slate-200 rounded-xl p-4 shadow-sm">
            <p class="text-xs font-semibold text-slate-600 uppercase tracking-wide">Agents</p>
            <p id="crmStatAgents" class="text-2xl font-bold text-emerald-700 mt-1"><?= (int) $crmTeamStats['agents'] ?></p>
        </div>
    </div>

    <!-- Invite Form (Owner only) -->
    <?php if ($crmCanManageTeam): ?>
    <section class="bg-white border border-slate-200 rounded-xl p-5 shadow-sm" aria-label="Invite team member">
        <h2 class="text-sm font-bold text-slate-900">Invite Team Member</h2>
        <p class="text-xs text-slate-600 mt-0.5 mb-4">
            Existing WhatsGateway users are added immediately. New emails receive a pending invite that activates automatically when they register or sign in.
        </p>
        <form id="crmTeamInviteForm" method="post" action="<?= e(base_url('index.php?page=crm-team-invite')) ?>" class="grid grid-cols-1 md:grid-cols-12 gap-3 items-end">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <div class="md:col-span-5">
                <label for="crmInviteEmail" class="block text-xs font-semibold text-slate-700 mb-1">Email address</label>
                <input id="crmInviteEmail" name="email" type="email" required maxlength="190" placeholder="teammate@company.com"
                       class="w-full px-3 py-2 text-sm border border-slate-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-emerald-500/30 focus:border-emerald-600 text-slate-900">
            </div>
            <div class="md:col-span-3">
                <label for="crmInviteName" class="block text-xs font-semibold text-slate-700 mb-1">Display name <span class="font-normal text-slate-500">(optional)</span></label>
                <input id="crmInviteName" name="display_name" type="text" maxlength="120" placeholder="e.g. Priya Sharma"
                       class="w-full px-3 py-2 text-sm border border-slate-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-emerald-500/30 focus:border-emerald-600 text-slate-900">
            </div>
            <div class="md:col-span-2">
                <label for="crmInviteRole" class="block text-xs font-semibold text-slate-700 mb-1">Role</label>
                <select id="crmInviteRole" name="role"
                        class="w-full px-3 py-2 text-sm border border-slate-300 rounded-lg bg-white focus:outline-none focus:ring-2 focus:ring-emerald-500/30 focus:border-emerald-600 text-slate-900">
                    <option value="agent" selected>Agent</option>
                    <option value="supervisor">Supervisor</option>
                    <option value="owner">Owner</option>
                </select>
            </div>
            <div class="md:col-span-2">
                <button id="crmInviteSubmit" type="submit" <?= $crmTeamTableReady ? '' : 'disabled' ?>
                        class="w-full px-4 py-2 text-sm font-bold text-white bg-emerald-700 hover:bg-emerald-800 disabled:bg-slate-300 disabled:cursor-not-allowed rounded-lg transition-colors cursor-pointer">
                    Invite
                </button>
            </div>
        </form>
    </section>
    <?php else: ?>
    <div class="p-4 rounded-xl bg-sky-50 border border-sky-200 text-sky-900 text-xs font-medium">
        You have <strong>Supervisor</strong> access. You can view the team roster, monitor all conversations, and assign chats. Only workspace Owners can invite, change roles, deactivate, or remove members.
    </div>
    <?php endif; ?>

    <!-- Role Permissions Guide -->
    <section class="grid grid-cols-1 md:grid-cols-3 gap-3 text-xs" aria-label="Role permissions">
        <div class="bg-slate-50 border border-slate-200 rounded-xl p-3.5">
            <p class="font-bold text-slate-900">Owner</p>
            <p class="text-slate-600 mt-1">Full access to all conversations, assignments, tags, notes, and team member management.</p>
        </div>
        <div class="bg-slate-50 border border-slate-200 rounded-xl p-3.5">
            <p class="font-bold text-slate-900">Supervisor</p>
            <p class="text-slate-600 mt-1">Monitor all conversations, reply, update status, and assign/reassign chats across active team members.</p>
        </div>
        <div class="bg-slate-50 border border-slate-200 rounded-xl p-3.5">
            <p class="font-bold text-slate-900">Agent</p>
            <p class="text-slate-600 mt-1">View, reply, tag, note, and update status strictly on conversations assigned to them. Cannot reassign or manage team.</p>
        </div>
    </section>

    <!-- Members Table -->
    <section class="bg-white border border-slate-200 rounded-xl shadow-sm overflow-hidden" aria-label="Team members">
        <div class="px-5 py-3.5 border-b border-slate-200 flex items-center justify-between">
            <h2 class="text-sm font-bold text-slate-900">Members (<span id="crmTeamTotal"><?= count($crmTeamMembers) ?></span>)</h2>
            <span class="text-xs text-slate-600">Changes apply immediately without reload</span>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse">
                <thead>
                    <tr class="border-b border-slate-200 bg-slate-50 text-[11px] font-bold uppercase tracking-wider text-slate-600">
                        <th class="px-5 py-3">Member</th>
                        <th class="px-4 py-3">Role</th>
                        <th class="px-4 py-3">Status</th>
                        <?php if ($crmCanManageTeam): ?>
                        <th class="px-5 py-3 text-right">Actions</th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody id="crmTeamTableBody" class="divide-y divide-slate-100 text-sm">
                    <?php foreach ($crmTeamMembers as $m):
                        $isPrimary = !empty($m['is_primary_owner']);
                        $mId = (int) ($m['id'] ?? 0);
                        $mRole = (string) ($m['role'] ?? 'agent');
                        $mStatus = (string) ($m['status'] ?? 'pending');
                    ?>
                    <tr data-member-id="<?= $mId ?>" class="hover:bg-slate-50/70 transition-colors">
                        <td class="px-5 py-3.5">
                            <div class="flex items-center gap-3 min-w-0">
                                <span class="w-9 h-9 rounded-full flex items-center justify-center text-xs font-bold text-white shrink-0"
                                      style="background:<?= e(CrmFormat::avatarColor((string) ($m['email'] ?? ''))) ?>">
                                    <?= e(CrmFormat::initials((string) ($m['name'] ?? 'M'))) ?>
                                </span>
                                <div class="min-w-0">
                                    <p class="font-semibold text-slate-900 truncate">
                                        <?= e((string) $m['name']) ?>
                                        <?php if ($isPrimary): ?>
                                            <span class="ml-1.5 px-1.5 py-0.5 text-[10px] font-bold rounded bg-slate-100 text-slate-700 border border-slate-200">Primary</span>
                                        <?php endif; ?>
                                    </p>
                                    <p class="text-xs text-slate-600 truncate"><?= e((string) $m['email']) ?></p>
                                </div>
                            </div>
                        </td>
                        <td class="px-4 py-3.5">
                            <?php if ($crmCanManageTeam && !$isPrimary): ?>
                                <form method="post" action="<?= e(base_url('index.php?page=crm-team-role')) ?>" class="inline-flex items-center gap-1.5" data-team-action="role">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="member_id" value="<?= $mId ?>">
                                    <label class="sr-only" for="role_<?= $mId ?>">Role for <?= e((string) $m['name']) ?></label>
                                    <select id="role_<?= $mId ?>" name="role"
                                            class="px-2.5 py-1 text-xs font-semibold border border-slate-300 rounded-lg bg-white text-slate-800 cursor-pointer"
                                            data-team-role-select>
                                        <?php foreach (CrmPermissions::ROLES as $rKey): ?>
                                            <option value="<?= e($rKey) ?>" <?= $mRole === $rKey ? 'selected' : '' ?>><?= e(CrmPermissions::roleLabel($rKey)) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <noscript><button type="submit" class="px-2 py-1 text-xs font-semibold border border-slate-300 rounded">Save</button></noscript>
                                </form>
                            <?php else: ?>
                                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-bold border <?= $roleBadgeClass($mRole) ?>">
                                    <?= e(CrmPermissions::roleLabel($mRole)) ?>
                                </span>
                            <?php endif; ?>
                        </td>
                        <td class="px-4 py-3.5">
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold border <?= $statusBadgeClass($mStatus) ?>">
                                <?= e((string) ($m['status_label'] ?? CrmTeamRepository::statusLabel($mStatus))) ?>
                            </span>
                        </td>
                        <?php if ($crmCanManageTeam): ?>
                        <td class="px-5 py-3.5 text-right whitespace-nowrap">
                            <?php if ($isPrimary): ?>
                                <span class="text-xs text-slate-500 font-medium">Protected</span>
                            <?php else: ?>
                                <div class="inline-flex items-center gap-2">
                                    <?php if ($mStatus === 'active'): ?>
                                        <form method="post" action="<?= e(base_url('index.php?page=crm-team-status')) ?>" class="inline" data-team-action="status">
                                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                            <input type="hidden" name="member_id" value="<?= $mId ?>">
                                            <input type="hidden" name="status" value="deactivated">
                                            <button type="submit" class="px-2.5 py-1 text-xs font-semibold text-amber-800 bg-amber-50 border border-amber-200 rounded-lg hover:bg-amber-100 cursor-pointer">Deactivate</button>
                                        </form>
                                    <?php elseif ($mStatus === 'deactivated' && !empty($m['member_user_id'])): ?>
                                        <form method="post" action="<?= e(base_url('index.php?page=crm-team-status')) ?>" class="inline" data-team-action="status">
                                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                            <input type="hidden" name="member_id" value="<?= $mId ?>">
                                            <input type="hidden" name="status" value="active">
                                            <button type="submit" class="px-2.5 py-1 text-xs font-semibold text-emerald-800 bg-emerald-50 border border-emerald-200 rounded-lg hover:bg-emerald-100 cursor-pointer">Reactivate</button>
                                        </form>
                                    <?php endif; ?>
                                    <form method="post" action="<?= e(base_url('index.php?page=crm-team-remove')) ?>" class="inline" data-team-action="remove" data-member-name="<?= e((string) $m['name']) ?>">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                        <input type="hidden" name="member_id" value="<?= $mId ?>">
                                        <button type="submit" class="px-2.5 py-1 text-xs font-semibold text-rose-700 bg-rose-50 border border-rose-200 rounded-lg hover:bg-rose-100 cursor-pointer">
                                            <?= $mStatus === 'pending' ? 'Revoke' : 'Remove' ?>
                                        </button>
                                    </form>
                                </div>
                            <?php endif; ?>
                        </td>
                        <?php endif; ?>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>
<script>
(() => {
    const root = document.getElementById('crmTeamPage');
    if (!root) return;

    const canManage = root.dataset.canManage === '1';
    const csrf = root.dataset.csrf || '';
    const roleUrl = root.dataset.roleUrl || '';
    const statusUrl = root.dataset.statusUrl || '';
    const removeUrl = root.dataset.removeUrl || '';
    const tbody = document.getElementById('crmTeamTableBody');
    const alertBox = document.getElementById('crmTeamAlert');
    const inviteForm = document.getElementById('crmTeamInviteForm');
    const inviteBanner = document.getElementById('crmInviteBanner');
    const inviteBannerEmail = document.getElementById('crmInviteBannerEmail');
    const inviteLinkInput = document.getElementById('crmInviteLinkInput');
    const inviteCopyBtn = document.getElementById('crmInviteCopyBtn');
    const inviteBannerClose = document.getElementById('crmInviteBannerClose');

    const roleLabels = { owner: 'Owner', supervisor: 'Supervisor', agent: 'Agent' };
    const roleClasses = {
        owner: 'bg-slate-900 text-white border-slate-900',
        supervisor: 'bg-sky-50 text-sky-800 border-sky-200',
        agent: 'bg-emerald-50 text-emerald-800 border-emerald-200',
    };
    const statusClasses = {
        active: 'bg-emerald-50 text-emerald-800 border-emerald-200',
        pending: 'bg-amber-50 text-amber-800 border-amber-200',
        deactivated: 'bg-slate-100 text-slate-700 border-slate-300',
    };
    const palette = ['#0f766e','#1d4ed8','#7c3aed','#be185d','#b45309','#0369a1','#15803d','#a21caf'];

    const el = (tag, cls, text) => {
        const n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined) n.textContent = text;
        return n;
    };
    const initialsOf = (name) => {
        const parts = String(name || '').trim().split(/\s+/).filter(Boolean);
        let out = '';
        for (const p of parts) {
            const m = p.match(/[A-Za-z]/);
            if (m) out += m[0].toUpperCase();
            if (out.length === 2) break;
        }
        return out || '#';
    };
    const colorOf = (seed) => {
        let h = 0;
        const s = String(seed || '');
        for (let i = 0; i < s.length; i += 1) h = ((h * 31) + s.charCodeAt(i)) >>> 0;
        return palette[h % palette.length];
    };

    let alertTimer = null;
    const showAlert = (msg, isError = false) => {
        if (!alertBox) return;
        clearTimeout(alertTimer);
        alertBox.textContent = msg;
        alertBox.className = 'p-3.5 rounded-xl border text-sm font-medium ' + (
            isError
                ? 'bg-rose-50 border-rose-200 text-rose-800'
                : 'bg-emerald-50 border-emerald-200 text-emerald-800'
        );
        alertBox.hidden = !msg;
        if (msg && !isError) {
            alertTimer = setTimeout(() => { if (alertBox.isConnected) alertBox.hidden = true; }, 4000);
        }
    };

    const hiddenInput = (name, value) => {
        const inp = document.createElement('input');
        inp.type = 'hidden';
        inp.name = name;
        inp.value = String(value);
        return inp;
    };

    const updateStats = (stats, total) => {
        const map = {
            crmStatActive: stats?.active,
            crmStatPending: stats?.pending,
            crmStatSupervisors: stats?.supervisors,
            crmStatAgents: stats?.agents,
            crmTeamTotal: total,
        };
        Object.entries(map).forEach(([id, val]) => {
            if (val === undefined) return;
            const node = document.getElementById(id);
            if (node) node.textContent = String(val);
        });
    };

    const renderMembers = (members) => {
        if (!tbody || !Array.isArray(members)) return;
        tbody.replaceChildren();
        for (const m of members) {
            const tr = el('tr', 'hover:bg-slate-50/70 transition-colors');
            tr.dataset.memberId = String(m.id || 0);

            // Member cell
            const tdMember = el('td', 'px-5 py-3.5');
            const wrap = el('div', 'flex items-center gap-3 min-w-0');
            const av = el('span', 'w-9 h-9 rounded-full flex items-center justify-center text-xs font-bold text-white shrink-0', initialsOf(m.name));
            av.style.background = colorOf(m.email);
            const meta = el('div', 'min-w-0');
            const nameP = el('p', 'font-semibold text-slate-900 truncate', m.name || 'Member');
            if (m.is_primary_owner) {
                nameP.append(el('span', 'ml-1.5 px-1.5 py-0.5 text-[10px] font-bold rounded bg-slate-100 text-slate-700 border border-slate-200', 'Primary'));
            }
            meta.append(nameP, el('p', 'text-xs text-slate-600 truncate', m.email || ''));
            wrap.append(av, meta);
            tdMember.append(wrap);
            tr.append(tdMember);

            // Role cell
            const tdRole = el('td', 'px-4 py-3.5');
            if (canManage && !m.is_primary_owner) {
                const rf = el('form', 'inline-flex items-center gap-1.5');
                rf.method = 'post';
                rf.action = roleUrl;
                rf.dataset.teamAction = 'role';
                rf.append(hiddenInput('csrf_token', csrf), hiddenInput('member_id', m.id));
                const sel = el('select', 'px-2.5 py-1 text-xs font-semibold border border-slate-300 rounded-lg bg-white text-slate-800 cursor-pointer');
                sel.name = 'role';
                sel.dataset.teamRoleSelect = '';
                sel.setAttribute('aria-label', 'Role for ' + (m.name || 'member'));
                ['owner', 'supervisor', 'agent'].forEach((rKey) => {
                    const opt = el('option', '', roleLabels[rKey]);
                    opt.value = rKey;
                    if (m.role === rKey) opt.selected = true;
                    sel.append(opt);
                });
                rf.append(sel);
                tdRole.append(rf);
            } else {
                const rc = roleClasses[m.role] || roleClasses.agent;
                tdRole.append(el('span', 'inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-bold border ' + rc, m.role_label || roleLabels[m.role] || 'Agent'));
            }
            tr.append(tdRole);

            // Status cell
            const tdStatus = el('td', 'px-4 py-3.5');
            const sc = statusClasses[m.status] || statusClasses.deactivated;
            tdStatus.append(el('span', 'inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold border ' + sc, m.status_label || m.status || 'Active'));
            tr.append(tdStatus);

            // Actions cell
            if (canManage) {
                const tdAct = el('td', 'px-5 py-3.5 text-right whitespace-nowrap');
                if (m.is_primary_owner) {
                    tdAct.append(el('span', 'text-xs text-slate-500 font-medium', 'Protected'));
                } else {
                    const grp = el('div', 'inline-flex items-center gap-2');
                    if (m.status === 'active') {
                        const sf = el('form', 'inline');
                        sf.method = 'post';
                        sf.action = statusUrl;
                        sf.dataset.teamAction = 'status';
                        sf.append(hiddenInput('csrf_token', csrf), hiddenInput('member_id', m.id), hiddenInput('status', 'deactivated'));
                        const b = el('button', 'px-2.5 py-1 text-xs font-semibold text-amber-800 bg-amber-50 border border-amber-200 rounded-lg hover:bg-amber-100 cursor-pointer', 'Deactivate');
                        b.type = 'submit';
                        sf.append(b);
                        grp.append(sf);
                    } else if (m.status === 'deactivated' && m.member_user_id) {
                        const sf = el('form', 'inline');
                        sf.method = 'post';
                        sf.action = statusUrl;
                        sf.dataset.teamAction = 'status';
                        sf.append(hiddenInput('csrf_token', csrf), hiddenInput('member_id', m.id), hiddenInput('status', 'active'));
                        const b = el('button', 'px-2.5 py-1 text-xs font-semibold text-emerald-800 bg-emerald-50 border border-emerald-200 rounded-lg hover:bg-emerald-100 cursor-pointer', 'Reactivate');
                        b.type = 'submit';
                        sf.append(b);
                        grp.append(sf);
                    }
                    const df = el('form', 'inline');
                    df.method = 'post';
                    df.action = removeUrl;
                    df.dataset.teamAction = 'remove';
                    df.dataset.memberName = m.name || m.email || 'this member';
                    df.append(hiddenInput('csrf_token', csrf), hiddenInput('member_id', m.id));
                    const db = el('button', 'px-2.5 py-1 text-xs font-semibold text-rose-700 bg-rose-50 border border-rose-200 rounded-lg hover:bg-rose-100 cursor-pointer', m.status === 'pending' ? 'Revoke' : 'Remove');
                    db.type = 'submit';
                    df.append(db);
                    grp.append(df);
                    tdAct.append(grp);
                }
                tr.append(tdAct);
            }
            tbody.append(tr);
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
        const form = e.target;
        if (!(form instanceof HTMLFormElement) || !root.contains(form)) return;
        const isInvite = form === inviteForm;
        const action = form.dataset.teamAction || (isInvite ? 'invite' : '');
        if (!action) return;
        e.preventDefault();
        if (form.dataset.busy === '1') return;

        if (action === 'remove') {
            const name = form.dataset.memberName || 'this member';
            if (typeof window.confirm === 'function' && !window.confirm('Remove ' + name + ' from the CRM team? Any conversations assigned to them will be unassigned.')) {
                return;
            }
        }

        const btn = form.querySelector('button[type="submit"]');
        form.dataset.busy = '1';
        if (btn) btn.disabled = true;
        try {
            const d = await postAjax(form.action, new FormData(form));
            if (Array.isArray(d.members)) renderMembers(d.members);
            if (d.stats) updateStats(d.stats, Array.isArray(d.members) ? d.members.length : undefined);
            if (isInvite) {
                form.reset();
                const roleSel = form.querySelector('select[name="role"]');
                if (roleSel) roleSel.value = 'agent';
                if (d.invite_url && inviteBanner && inviteLinkInput && inviteBannerEmail) {
                    inviteBannerEmail.textContent = d.member?.email || '';
                    inviteLinkInput.value = d.invite_url;
                    inviteBanner.hidden = false;
                } else if (inviteBanner) {
                    inviteBanner.hidden = true;
                }
            }
            showAlert(d.message || 'Saved.', false);
        } catch (err) {
            showAlert(err.message || 'Could not save change.', true);
            // Revert optimistic role select on error if provided.
            if (action === 'role') {
                const listUrl = root.dataset.listUrl || '';
                if (listUrl) {
                    try {
                        const r = await fetch(listUrl, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' });
                        const j = await r.json();
                        if (j && j.ok && Array.isArray(j.members)) renderMembers(j.members);
                    } catch (_) {}
                }
            }
        } finally {
            delete form.dataset.busy;
            if (btn) btn.disabled = false;
        }
    };

    const onChange = (e) => {
        const sel = e.target;
        if (!(sel instanceof HTMLSelectElement) || !sel.hasAttribute('data-team-role-select') || !root.contains(sel)) return;
        const form = sel.form;
        if (form && typeof form.requestSubmit === 'function') {
            form.requestSubmit();
        }
    };

    const onCopyClick = async () => {
        if (!inviteLinkInput || !inviteCopyBtn) return;
        try {
            await navigator.clipboard.writeText(inviteLinkInput.value);
            inviteCopyBtn.textContent = 'Copied ✓';
            setTimeout(() => { if (inviteCopyBtn.isConnected) inviteCopyBtn.textContent = 'Copy link'; }, 1500);
        } catch (_) {
            inviteLinkInput.select();
            inviteCopyBtn.textContent = 'Select & Copy';
            setTimeout(() => { if (inviteCopyBtn.isConnected) inviteCopyBtn.textContent = 'Copy link'; }, 1500);
        }
    };
    const onCloseBanner = () => { if (inviteBanner) inviteBanner.hidden = true; };

    root.addEventListener('submit', onSubmit);
    root.addEventListener('change', onChange);
    if (inviteCopyBtn) inviteCopyBtn.addEventListener('click', onCopyClick);
    if (inviteBannerClose) inviteBannerClose.addEventListener('click', onCloseBanner);

    const teardownCrmTeam = () => {
        clearTimeout(alertTimer);
        root.removeEventListener('submit', onSubmit);
        root.removeEventListener('change', onChange);
        if (inviteCopyBtn) inviteCopyBtn.removeEventListener('click', onCopyClick);
        if (inviteBannerClose) inviteBannerClose.removeEventListener('click', onCloseBanner);
    };
    if (window.WGNavShell && typeof window.WGNavShell.registerCleanup === 'function') {
        window.WGNavShell.registerCleanup(teardownCrmTeam);
    }
})();
</script>
