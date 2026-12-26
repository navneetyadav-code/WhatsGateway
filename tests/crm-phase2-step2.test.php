<?php

declare(strict_types=1);

/**
 * CRM Phase 2 step 2 offline unit, SQLite behavioral & contract tests:
 * - CrmPermissions matrix (owner / supervisor / agent / invalid)
 * - CrmTeamRepository email/role/status normalizers & CrmFormat member labels
 * - Real SQLite behavioral tests for invite (existing user & pending invite),
 *   token hashing, invite claim on signup/login, duplicate/owner guards,
 *   role updates, deactivate/reactivate, remove + unassign + history,
 *   tenant isolation, and multi-workspace context resolution
 * - Migration 062, schema.sql sync, routes, CSRF, AJAX + non-JS fallbacks,
 *   sidebar/nav-shell wiring, and XSS-safe DOM rendering
 */
function t2_assert(bool $c, string $m): void
{
    if (!$c) {
        fwrite(STDERR, "FAIL: {$m}\n");
        exit(1);
    }
    echo "PASS: {$m}\n";
}

function t2_throws(callable $fn, string $expectedClass, string $msg): void
{
    try {
        $fn();
    } catch (Throwable $e) {
        t2_assert($e instanceof $expectedClass, $msg);
        return;
    }
    t2_assert(false, $msg . ' (did not throw)');
}

$root = dirname(__DIR__);
$read = static fn (string $p): string => (string) file_get_contents($root . '/' . $p);

require_once $root . '/src/lib/WorkspaceMode.php';
require_once $root . '/src/crm/CrmFormat.php';
require_once $root . '/src/crm/CrmPermissions.php';
require_once $root . '/src/crm/CrmTeamRepository.php';
require_once $root . '/src/crm/CrmRepository.php';

// --- 1. Pure permissions matrix ---
t2_assert(CrmPermissions::normalizeRole('  OWNER ') === 'owner', 'normalizeRole owner');
t2_assert(CrmPermissions::normalizeRole('Supervisor') === 'supervisor', 'normalizeRole supervisor');
t2_assert(CrmPermissions::normalizeRole('agent') === 'agent', 'normalizeRole agent');
t2_assert(CrmPermissions::normalizeRole('admin') === null, 'normalizeRole rejects unknown');
t2_assert(CrmPermissions::roleLabel('supervisor') === 'Supervisor', 'roleLabel supervisor');

// Owner: full access
t2_assert(CrmPermissions::canViewAllConversations('owner') === true, 'owner views all conversations');
t2_assert(CrmPermissions::canAccessConversation('owner', 1, null) === true, 'owner accesses unassigned');
t2_assert(CrmPermissions::canAccessConversation('owner', 1, 99) === true, 'owner accesses other assignee');
t2_assert(CrmPermissions::canAssign('owner') === true, 'owner can assign');
t2_assert(CrmPermissions::canStartNewChat('owner') === true, 'owner can start chat');
t2_assert(CrmPermissions::canViewTeam('owner') === true, 'owner can view team');
t2_assert(CrmPermissions::canManageTeam('owner') === true, 'owner can manage team');
t2_assert(CrmPermissions::canManageMember('owner', false) === true, 'owner manages non-primary member');
t2_assert(CrmPermissions::canManageMember('owner', true) === false, 'owner cannot manage primary owner');

// Supervisor: assign & monitor, read-only team
t2_assert(CrmPermissions::canViewAllConversations('supervisor') === true, 'supervisor views all conversations');
t2_assert(CrmPermissions::canAccessConversation('supervisor', 2, null) === true, 'supervisor accesses unassigned');
t2_assert(CrmPermissions::canAccessConversation('supervisor', 2, 3) === true, 'supervisor accesses agent chat');
t2_assert(CrmPermissions::canAssign('supervisor') === true, 'supervisor can assign');
t2_assert(CrmPermissions::canStartNewChat('supervisor') === true, 'supervisor can start chat');
t2_assert(CrmPermissions::canViewTeam('supervisor') === true, 'supervisor can view team roster');
t2_assert(CrmPermissions::canManageTeam('supervisor') === false, 'supervisor cannot manage team');
t2_assert(CrmPermissions::canManageMember('supervisor', false) === false, 'supervisor cannot modify members');

// Agent: assigned conversations only
t2_assert(CrmPermissions::canViewAllConversations('agent') === false, 'agent cannot view all conversations');
t2_assert(CrmPermissions::canAccessConversation('agent', 3, 3) === true, 'agent accesses own assigned chat');
t2_assert(CrmPermissions::canAccessConversation('agent', 3, null) === false, 'agent blocked from unassigned');
t2_assert(CrmPermissions::canAccessConversation('agent', 3, 4) === false, 'agent blocked from other agent chat');
t2_assert(CrmPermissions::canAssign('agent') === false, 'agent cannot assign');
t2_assert(CrmPermissions::canStartNewChat('agent') === false, 'agent cannot start chat');
t2_assert(CrmPermissions::canViewTeam('agent') === false, 'agent cannot view team page');
t2_assert(CrmPermissions::canManageTeam('agent') === false, 'agent cannot manage team');
t2_assert(CrmPermissions::canFilterUnassigned('agent') === false, 'agent cannot filter unassigned');

// Fail-closed for invalid/empty role
t2_assert(CrmPermissions::canAccessConversation('', 1, 1) === false, 'empty role fail-closed');
t2_assert(CrmPermissions::canManageTeam('bogus') === false, 'bogus role cannot manage team');

// --- 2. Normalizers & format labels ---
t2_assert(CrmTeamRepository::normalizeEmail('  Alice@Example.COM ') === 'alice@example.com', 'email normalized');
t2_assert(CrmTeamRepository::isValidEmail('alice@example.com') === true, 'valid email accepted');
t2_assert(CrmTeamRepository::isValidEmail('not-an-email') === false, 'invalid email rejected');
t2_assert(CrmTeamRepository::normalizeStatus('PENDING') === 'pending', 'status normalized');
t2_assert(CrmTeamRepository::normalizeStatus('deleted') === null, 'invalid status rejected');

$labels = [1 => 'Owner Alice', 2 => 'Sup Bob', 3 => 'Agent Cara'];
t2_assert(CrmFormat::historyAssigneeLabel('3', 1, $labels) === 'Agent Cara', 'history uses member label');
t2_assert(CrmFormat::historyAssigneeLabel('1', 1, $labels) === 'You', 'history still says You for self');
t2_assert(CrmFormat::historyActorLabel(['actor_type' => 'user', 'actor_user_id' => 2], 1, $labels) === 'Sup Bob', 'history actor uses member label');
t2_assert(
    CrmFormat::historySummary(['event_type' => 'assignment', 'from_value' => '1', 'to_value' => '3', 'actor_type' => 'user'], 2, $labels)
    === 'Assigned: Owner Alice → Agent Cara',
    'history assignment summary resolves names'
);

// --- 3. Real SQLite in-memory behavioral tests ---
if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    CrmTeamRepository::resetCache();
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec("
        CREATE TABLE users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            email TEXT NOT NULL UNIQUE,
            workspace_mode TEXT NOT NULL DEFAULT 'api_only',
            created_at TEXT DEFAULT (datetime('now'))
        );
        CREATE TABLE crm_team_members (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_user_id INTEGER NOT NULL,
            member_user_id INTEGER DEFAULT NULL,
            email TEXT NOT NULL,
            display_name TEXT DEFAULT NULL,
            role TEXT NOT NULL DEFAULT 'agent',
            status TEXT NOT NULL DEFAULT 'pending',
            invite_token_hash TEXT DEFAULT NULL,
            invite_expires_at TEXT DEFAULT NULL,
            invited_by INTEGER DEFAULT NULL,
            accepted_at TEXT DEFAULT NULL,
            deactivated_at TEXT DEFAULT NULL,
            created_at TEXT DEFAULT (datetime('now')),
            updated_at TEXT DEFAULT (datetime('now')),
            UNIQUE(tenant_user_id, email)
        );
        CREATE TABLE chat_conversations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            phone TEXT NOT NULL,
            crm_assignee_user_id INTEGER DEFAULT NULL
        );
        CREATE TABLE crm_conversation_history (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            conversation_id INTEGER NOT NULL,
            event_type TEXT NOT NULL,
            from_value TEXT DEFAULT NULL,
            to_value TEXT DEFAULT NULL,
            actor_user_id INTEGER DEFAULT NULL,
            actor_type TEXT NOT NULL DEFAULT 'user',
            created_at TEXT DEFAULT (datetime('now'))
        );
    ");

    $mkUser = static function (string $name, string $email, string $mode = 'api_only') use ($pdo): int {
        $pdo->prepare('INSERT INTO users (name, email, workspace_mode) VALUES (?, ?, ?)')->execute([$name, $email, $mode]);
        return (int) $pdo->lastInsertId();
    };

    $ownerA = $mkUser('Alice Owner', 'alice@a.test', 'crm');
    $supUser = $mkUser('Bob Sup', 'bob@team.test', 'api_only');
    $ownerB = $mkUser('Dave Owner', 'dave@b.test', 'crm');

    $team = new CrmTeamRepository($pdo);

    // Owner cannot invite self
    t2_throws(
        static fn () => $team->inviteByEmail($ownerA, $ownerA, 'alice@a.test', 'agent'),
        InvalidArgumentException::class,
        'cannot invite primary workspace owner email'
    );
    // Invalid email/role rejected
    t2_throws(
        static fn () => $team->inviteByEmail($ownerA, $ownerA, 'bad-email', 'agent'),
        InvalidArgumentException::class,
        'invalid email rejected'
    );
    t2_throws(
        static fn () => $team->inviteByEmail($ownerA, $ownerA, 'x@y.test', 'superadmin'),
        InvalidArgumentException::class,
        'invalid role rejected'
    );

    // Invite existing user -> immediately active
    $resBob = $team->inviteByEmail($ownerA, $ownerA, 'BOB@team.test', 'supervisor', 'Robert');
    t2_assert($resBob['outcome'] === 'added', 'existing user added immediately');
    t2_assert($resBob['member']['status'] === 'active' && $resBob['member']['role'] === 'supervisor', 'existing user active supervisor');
    t2_assert($resBob['invite_token'] === null, 'existing user has no pending token');
    t2_assert(!array_key_exists('invite_token_hash', $resBob['member']), 'token hash never exposed');

    // Duplicate active invite rejected
    t2_throws(
        static fn () => $team->inviteByEmail($ownerA, $ownerA, 'bob@team.test', 'agent'),
        InvalidArgumentException::class,
        'duplicate active member rejected'
    );

    // Invite non-existent email -> pending invite with hashed token
    $resCara = $team->inviteByEmail($ownerA, $ownerA, 'cara@new.test', 'agent', 'Cara New');
    t2_assert($resCara['outcome'] === 'invited', 'unknown email creates pending invite');
    t2_assert($resCara['member']['status'] === 'pending' && $resCara['member']['member_user_id'] === null, 'pending invite has null member_user_id');
    t2_assert(is_string($resCara['invite_token']) && strlen($resCara['invite_token']) === 64, 'pending invite returns one-time 64-hex token');
    $storedHash = (string) $pdo->query("SELECT invite_token_hash FROM crm_team_members WHERE email = 'cara@new.test'")->fetchColumn();
    t2_assert($storedHash === hash('sha256', $resCara['invite_token']) && $storedHash !== $resCara['invite_token'], 'invite token stored as SHA-256 hash only');

    // Pending invite refresh updates role & rotates token
    $resCara2 = $team->inviteByEmail($ownerA, $ownerA, 'cara@new.test', 'supervisor', 'Cara Updated');
    t2_assert($resCara2['outcome'] === 'invite_refreshed' && $resCara2['member']['role'] === 'supervisor', 'pending invite refreshed and role updated');
    t2_assert($resCara2['invite_token'] !== $resCara['invite_token'], 'pending invite token rotated');

    // Tenant isolation: Owner B cannot see, update, deactivate, or remove Owner A's members
    $bobRowId = (int) $resBob['member']['id'];
    t2_assert(count($team->listMembers($ownerB)) === 1, 'tenant B only sees itself');
    t2_assert($team->memberById($ownerB, $bobRowId) === null, 'tenant B cannot read tenant A member');
    t2_assert($team->updateRole($ownerB, $bobRowId, 'agent') === null, 'tenant B cannot update tenant A member role');
    t2_assert($team->setMemberStatus($ownerB, $bobRowId, 'deactivated') === null, 'tenant B cannot deactivate tenant A member');
    t2_assert($team->removeMember($ownerB, $bobRowId, $ownerB) === null, 'tenant B cannot remove tenant A member');

    // Context resolution: owner defaults to own CRM workspace; api_only member resolves to Tenant A
    $ownerCtx = $team->resolveContext($ownerA, 'alice@a.test');
    t2_assert($ownerCtx !== null && $ownerCtx['tenant_user_id'] === $ownerA && $ownerCtx['role'] === 'owner' && $ownerCtx['is_primary_owner'] === true, 'owner resolves to own workspace');
    $bobCtx = $team->resolveContext($supUser, 'bob@team.test');
    t2_assert($bobCtx !== null && $bobCtx['tenant_user_id'] === $ownerA && $bobCtx['role'] === 'supervisor' && $bobCtx['is_primary_owner'] === false, 'invited api_only user resolves to tenant A supervisor');

    // Registering pending email auto-claims invite
    $caraUser = $mkUser('Cara Agent', 'cara@new.test', 'api_only');
    $claimed = $team->claimPendingInvites($caraUser, 'cara@new.test');
    t2_assert($claimed === 1, 'pending invite claimed on matching email');
    $caraCtx = $team->resolveContext($caraUser, 'cara@new.test');
    t2_assert($caraCtx !== null && $caraCtx['tenant_user_id'] === $ownerA && $caraCtx['role'] === 'supervisor', 'claimed member immediately accesses tenant A');
    t2_assert((string) ($pdo->query("SELECT invite_token_hash FROM crm_team_members WHERE email = 'cara@new.test'")->fetchColumn() ?: '') === '', 'claimed invite clears token hash');

    // Role update to agent takes effect live
    $updatedCara = $team->updateRole($ownerA, (int) $resCara['member']['id'], 'agent');
    t2_assert($updatedCara !== null && $updatedCara['role'] === 'agent', 'role updated to agent');
    t2_assert($team->resolveContext($caraUser, 'cara@new.test')['role'] === 'agent', 'live role updated immediately');

    // Deactivate removes access and assignable eligibility immediately,
    // and returns their assigned conversations to unassigned + history
    t2_assert(in_array($supUser, $team->assignableUserIds($ownerA), true), 'active supervisor is assignable');
    $pdo->prepare("INSERT INTO chat_conversations (user_id, phone, crm_assignee_user_id) VALUES (?, '15550002222', ?)")->execute([$ownerA, $supUser]);
    $convBob = (int) $pdo->lastInsertId();
    $team->setMemberStatus($ownerA, $bobRowId, 'deactivated', $ownerA);
    $bobAssignee = $pdo->query("SELECT crm_assignee_user_id FROM chat_conversations WHERE id = {$convBob}")->fetchColumn();
    t2_assert($bobAssignee === null || $bobAssignee === false, 'deactivated member conversation unassigned');
    $bobHist = $pdo->query("SELECT event_type, from_value, to_value, actor_user_id FROM crm_conversation_history WHERE conversation_id = {$convBob}")->fetch(PDO::FETCH_ASSOC);
    t2_assert($bobHist && $bobHist['event_type'] === 'assignment' && (int) $bobHist['from_value'] === $supUser && $bobHist['to_value'] === null && (int) $bobHist['actor_user_id'] === $ownerA, 'unassign history recorded on deactivation');
    t2_assert(!in_array($supUser, $team->assignableUserIds($ownerA), true), 'deactivated member no longer assignable');
    t2_assert($team->resolveContext($supUser, 'bob@team.test') === null, 'deactivated member loses workspace access immediately');

    // Reactivate restores access
    $team->setMemberStatus($ownerA, $bobRowId, 'active');
    $bobAssigneeAfter = $pdo->query("SELECT crm_assignee_user_id FROM chat_conversations WHERE id = {$convBob}")->fetchColumn();
    t2_assert($bobAssigneeAfter === null || $bobAssigneeAfter === false, 'reactivation does not restore old assignments');
    t2_assert(in_array($supUser, $team->assignableUserIds($ownerA), true), 'reactivated member assignable again');
    t2_assert($team->resolveContext($supUser, 'bob@team.test') !== null, 'reactivated member regains access');

    // Cannot activate pending invite without user account
    $resGhost = $team->inviteByEmail($ownerA, $ownerA, 'ghost@nobody.test', 'agent');
    t2_throws(
        static fn () => $team->setMemberStatus($ownerA, (int) $resGhost['member']['id'], 'active'),
        InvalidArgumentException::class,
        'cannot activate pending invite before signup'
    );

    // Owner B invites Bob too -> multi-workspace switching
    $team->inviteByEmail($ownerB, $ownerB, 'bob@team.test', 'agent');
    $bobWs = $team->accessibleWorkspaces($supUser, 'bob@team.test');
    t2_assert(count($bobWs) === 2, 'multi-workspace user sees both CRM workspaces');
    $bobSwitched = $team->resolveContext($supUser, 'bob@team.test', $ownerB);
    t2_assert($bobSwitched['tenant_user_id'] === $ownerB && $bobSwitched['role'] === 'agent', 'workspace switch selects tenant B with tenant B role');
    // Tenant A owner cannot switch to tenant B
    $ownerASwitchAttempt = $team->resolveContext($ownerA, 'alice@a.test', $ownerB);
    t2_assert($ownerASwitchAttempt['tenant_user_id'] === $ownerA, 'non-member cannot switch into another tenant');

    // Remove member unassigns their conversations and writes history
    $pdo->prepare("INSERT INTO chat_conversations (user_id, phone, crm_assignee_user_id) VALUES (?, '15550001111', ?)")->execute([$ownerA, $caraUser]);
    $convA = (int) $pdo->lastInsertId();
    $removedCara = $team->removeMember($ownerA, (int) $resCara['member']['id'], $ownerA);
    t2_assert($removedCara !== null, 'member removed');
    $afterAssignee = $pdo->query("SELECT crm_assignee_user_id FROM chat_conversations WHERE id = {$convA}")->fetchColumn();
    t2_assert($afterAssignee === null || $afterAssignee === false, 'removed member conversation unassigned');
    $histRow = $pdo->query("SELECT event_type, from_value, to_value, actor_user_id FROM crm_conversation_history WHERE conversation_id = {$convA}")->fetch(PDO::FETCH_ASSOC);
    t2_assert($histRow && $histRow['event_type'] === 'assignment' && (int) $histRow['from_value'] === $caraUser && $histRow['to_value'] === null && (int) $histRow['actor_user_id'] === $ownerA, 'unassign history recorded on member removal');

    // Cannot remove primary owner (id = 0)
    t2_assert($team->removeMember($ownerA, 0, $ownerA) === null, 'primary owner cannot be removed');

    // Stats check
    $stats = $team->stats($ownerA);
    t2_assert($stats['active'] === 2 && $stats['pending'] === 1 && $stats['owners'] === 1 && $stats['supervisors'] === 1, 'team stats accurate');

    // List members never exposes invite_token_hash
    foreach ($team->listMembers($ownerA) as $m) {
        t2_assert(!array_key_exists('invite_token_hash', $m), 'listMembers never exposes invite_token_hash');
    }
}

// --- 4. Migration 062 & schema.sql sync ---
$mig062 = $read('migrations/062_crm_phase2_team_members.sql');
t2_assert(str_contains($mig062, 'CREATE TABLE IF NOT EXISTS `crm_team_members`'), 'migration 062 creates crm_team_members');
t2_assert(str_contains($mig062, "`role` ENUM('owner','supervisor','agent')"), 'migration 062 role enum');
t2_assert(str_contains($mig062, "`status` ENUM('pending','active','deactivated')"), 'migration 062 status enum');
t2_assert(str_contains($mig062, '`invite_token_hash` CHAR(64)'), 'migration 062 hashed invite token column');
t2_assert(str_contains($mig062, 'UNIQUE KEY `uq_crm_team_tenant_email`'), 'migration 062 unique tenant+email');
t2_assert(str_contains($mig062, 'ON DELETE CASCADE'), 'migration 062 cascade deletes');

$schema = $read('schema.sql');
t2_assert(str_contains($schema, 'CREATE TABLE IF NOT EXISTS `crm_team_members`'), 'schema.sql synced crm_team_members');
t2_assert(str_contains($schema, 'uq_crm_team_tenant_email'), 'schema.sql synced unique key');

// --- 5. Contract checks for routes, permissions, UI, AJAX & cleanup ---
$index = $read('public/index.php');
foreach (['crm-team', 'crm-team-list', 'crm-team-invite', 'crm-team-role', 'crm-team-status', 'crm-team-remove', 'crm-team-switch'] as $route) {
    t2_assert(str_contains($index, "'{$route}'"), "index.php registers {$route}");
}
t2_assert(str_contains($index, 'CrmPermissions::canAccessConversation('), 'index.php checks conversation permissions');
t2_assert(str_contains($index, 'CrmPermissions::canAssign('), 'index.php checks assign permission');
t2_assert(str_contains($index, 'CrmPermissions::canManageTeam('), 'index.php checks manage team permission');
t2_assert(str_contains($index, 'CrmPermissions::canViewTeam('), 'index.php checks view team permission');
t2_assert(str_contains($index, "'crm-team'") && str_contains($read('public/assets/nav-shell.js'), "'crm-team'"), 'nav-shell allowlists crm-team');

$sidebar = $read('src/pages/components/sidebar.php');
t2_assert(str_contains($sidebar, "'page' => 'crm-team'") && str_contains($sidebar, 'crmCanViewTeamNav'), 'sidebar adds Team under CRM for owner/supervisor');

$teamView = $read('src/pages/dashboard/crm-team.php');
t2_assert(str_contains($teamView, 'crmTeamInviteForm') && str_contains($teamView, 'data-team-action="role"') && str_contains($teamView, 'data-team-action="status"') && str_contains($teamView, 'data-team-action="remove"'), 'team view has invite/role/status/remove forms');
t2_assert(str_contains($teamView, 'teardownCrmTeam') && str_contains($teamView, 'registerCleanup(teardownCrmTeam)'), 'team view cleans up listeners on nav-shell teardown');
t2_assert(str_contains($teamView, 'textContent') && str_contains($teamView, 'replaceChildren'), 'team view JS rendering is XSS-safe');
t2_assert(str_contains($teamView, 'X-Requested-With'), 'team view uses AJAX no-reload');
t2_assert(str_contains($teamView, '<noscript>'), 'team view keeps non-JS fallback');

$crmView = $read('src/pages/dashboard/crm.php');
t2_assert(str_contains($crmView, 'crmAssignableMembers') && str_contains($crmView, 'crmCanAssign') && str_contains($crmView, 'crmWorkspaceSwitch'), 'inbox wires team assignees, role gate, and workspace switcher');

$auth = $read('src/lib/Auth.php');
t2_assert(str_contains($auth, 'claimPendingInvitesSafely('), 'Auth hooks safe pending invite claim on login/register/2FA');

echo "CRM Phase 2 step 2 offline contract OK\n";
