<?php

declare(strict_types=1);

$user = $user ?? require_auth();
$actorUserId = (int) $user['id'];
$pdo = Database::pdo();

// Resolve tenant CRM workspace & live role. Existing owners default to
// their own workspace (role = 'owner'); invited team members access the
// inviting tenant's CRM workspace with their live DB role.
$crmCtx = CrmTeamRepository::resolveFromSession($pdo, $user, $_SESSION);
if (!CrmSettings::gateAllows($crmCtx !== null)) {
    flash('info', 'CRM is turned off. Enable it in Settings to use the inbox.');
    redirect_to('index.php?page=settings');
}

$crmTenantUserId = (int) $crmCtx['tenant_user_id'];
$userId = $crmTenantUserId; // Tenant scope for repository/media URL helpers
$crmRole = (string) $crmCtx['role'];
$crmIsPrimaryOwner = (bool) $crmCtx['is_primary_owner'];
$crmTenantName = (string) $crmCtx['tenant_name'];
$crmWorkspaces = $crmCtx['workspaces'];
$crmCanViewAll = CrmPermissions::canViewAllConversations($crmRole);
$crmCanAssign = CrmPermissions::canAssign($crmRole);
$crmCanStartChat = CrmPermissions::canStartNewChat($crmRole);
$crmCanViewTeam = CrmPermissions::canViewTeam($crmRole);
$crmCanManageTeam = CrmPermissions::canManageTeam($crmRole);

$crmTeamRepo = new CrmTeamRepository($pdo);
$crmAssignableMembers = $crmTeamRepo->assignableMembers($crmTenantUserId);
$crmMemberLabels = $crmTeamRepo->memberLabels($crmTenantUserId);

$crmRepo = new CrmRepository($pdo);
$crmSearch = trim((string) ($_GET['q'] ?? ''));
$crmPage = max(1, (int) ($_GET['p'] ?? 1));
$crmFilterRaw = (string) ($_GET['f'] ?? 'all');
$crmFilter = in_array($crmFilterRaw, ['all', 'unread', 'assigned'], true) ? $crmFilterRaw : 'all';
$crmStatusFilter = CrmRepository::normalizeStatusFilter((string) ($_GET['s'] ?? 'all'));
$crmAssignFilter = $crmCanViewAll ? CrmRepository::normalizeAssignmentFilter((string) ($_GET['a'] ?? 'all')) : 'all';
$crmAssigneeFilterId = ($crmCanViewAll && isset($_GET['m']) && is_numeric($_GET['m']) && (int) $_GET['m'] > 0) ? (int) $_GET['m'] : null;
$crmPriorityFilter = CrmRepository::normalizePriorityFilter((string) ($_GET['pr'] ?? 'all'));
$crmCanManageSavedReplies = CrmRepository::canManageSavedReplies($crmRole);

$crmList = $crmRepo->conversations($crmTenantUserId, $crmSearch, $crmPage, $crmFilter, $crmStatusFilter, $crmAssignFilter, $actorUserId, $crmRole, $crmAssigneeFilterId, $crmPriorityFilter);
$crmConversations = $crmList['rows'];
$crmTotal = $crmList['total'];
$crmTotalPages = max(1, (int) ceil($crmTotal / CrmRepository::PAGE_SIZE));
if ($crmPage > $crmTotalPages) {
    $crmPage = $crmTotalPages;
    $crmList = $crmRepo->conversations($crmTenantUserId, $crmSearch, $crmPage, $crmFilter, $crmStatusFilter, $crmAssignFilter, $actorUserId, $crmRole, $crmAssigneeFilterId, $crmPriorityFilter);
    $crmConversations = $crmList['rows'];
}

// Only an explicit conversation click (c=...) opens a chat. Filter,
// pagination and search navigation never auto-open one, so merely
// browsing the list can never mark anything read.
$crmSelectedId = (int) ($_GET['c'] ?? 0);
$crmSelected = $crmSelectedId > 0 ? $crmRepo->conversation($crmTenantUserId, $crmSelectedId) : null;
if ($crmSelected !== null) {
    $selAssignee = isset($crmSelected['crm_assignee_user_id']) && $crmSelected['crm_assignee_user_id'] !== null ? (int) $crmSelected['crm_assignee_user_id'] : null;
    if (!CrmPermissions::canAccessConversation($crmRole, $actorUserId, $selAssignee)) {
        $crmSelected = null;
        $crmSelectedId = 0;
    }
}
if ($crmSelected === null && !empty($_GET['phone']) && $crmCanStartChat) {
    // Explicit start-chat click on a saved contact without a
    // conversation yet: create/find it now (never on list browsing).
    $crmSelected = $crmRepo->findOrCreateConversation($crmTenantUserId, (string) $_GET['phone']);
    if ($crmSelected !== null) {
        $crmSelectedId = (int) $crmSelected['id'];
    }
}
if ($crmSelected !== null && ($crmFilter !== 'all' || $crmStatusFilter !== 'all' || $crmAssignFilter !== 'all' || $crmPriorityFilter !== 'all' || $crmAssigneeFilterId !== null)) {
    // A filtered view must not retain an open chat that is not in its
    // list (e.g. a stale Unread link to an already-read conversation).
    $inList = false;
    foreach ($crmConversations as $row) {
        if ((int) $row['id'] === $crmSelectedId) { $inList = true; break; }
    }
    if (!$inList) {
        $crmSelected = null;
        $crmSelectedId = 0;
    }
}
$crmMessages = [];
$crmFirstUnreadId = 0;
$crmTags = [];
$crmNotes = [];
$crmActivity = [];
$crmHistory = [];
if ($crmSelected !== null) {
    $crmSelectedId = (int) $crmSelected['id'];
    $crmFirstUnreadId = $crmRepo->firstUnreadId($crmTenantUserId, $crmSelectedId);
    // Window from just before the first unread so the divider is
    // present even when unread starts outside the latest 100;
    // realtime polling appends the rest in order.
    $crmMessages = $crmFirstUnreadId > 0
        ? $crmRepo->messages($crmTenantUserId, $crmSelectedId, 100, max(0, $crmFirstUnreadId - 6), true)
        : $crmRepo->messages($crmTenantUserId, $crmSelectedId);
    $crmTags = $crmRepo->tagsForPhone($crmTenantUserId, (string) $crmSelected['phone']);
    $crmNotes = $crmRepo->notesForPhone($crmTenantUserId, (string) $crmSelected['phone']);
    $crmActivity = $crmRepo->activity($crmTenantUserId, $crmSelectedId);
    $crmHistory = $crmRepo->historyForConversation($crmTenantUserId, $crmSelectedId);
    if ((int) ($crmSelected['unread_count'] ?? 0) > 0) {
        // Explicitly opening a conversation marks it read. Keep its row
        // in the current list (badge cleared in place) instead of
        // refetching, which would drop the just-opened chat out of the
        // Unread list while it is on screen. The header total below is
        // queried after this, so it already reflects the change.
        // Local unread marking only: opening a CRM chat does NOT
        // send a WhatsApp read receipt / blue tick to the customer.
        $crmRepo->markRead($crmTenantUserId, $crmSelectedId);
        $crmSelected['unread_count'] = 0;
        foreach ($crmConversations as $i => $row) {
            if ((int) $row['id'] === $crmSelectedId) {
                $crmConversations[$i]['unread_count'] = 0;
            }
        }
    }
}
$crmUnreadTotal = $crmRepo->unreadTotal($crmTenantUserId, $actorUserId, $crmRole);
// Saved replies are tenant-wide; every role may use them in the
// composer, owner/supervisor manage them (repository enforces too).
$crmSavedReplies = $crmRepo->listSavedReplies($crmTenantUserId);
