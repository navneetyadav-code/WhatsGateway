<?php

declare(strict_types=1);

// DB tier (tests/tiers.json): CRM Phase 2 step 2 against real MySQL.
// Verifies crm_team_members migration, invite existing/pending + claim,
// role changes, deactivate/reactivate, remove + auto-unassign + history,
// tenant isolation, and owner/supervisor/agent conversation scoping.
(function (): void {
    $dbName = (string) (getenv('DB_NAME') ?: '');
    $dbHost = (string) (getenv('DB_HOST') ?: '127.0.0.1');
    if (!str_ends_with($dbName, '_test')
        || (!in_array($dbHost, ['localhost', '127.0.0.1', '::1'], true) && getenv('CI') !== 'true' && getenv('WG_DB_TEST_OVERRIDE') !== '1')) {
        fwrite(STDERR, "Refusing to run DB-tier test without a disposable *_test database.\n");
        exit(2);
    }
})();

require_once dirname(__DIR__) . '/src/bootstrap.php';

function t2db_assert(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    echo "PASS: {$msg}\n";
}

$pdo = Database::pdo();
$suffix = bin2hex(random_bytes(4));
$mkUser = static function (string $label, string $mode = 'api_only') use ($pdo, $suffix): array {
    $email = "crmt2_{$label}_{$suffix}@example.com";
    $pdo->prepare('INSERT INTO users (name, email, phone, password_hash, workspace_mode, crm_enabled) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute(["User {$label}", $email, '15550008888', password_hash('Secret123!', PASSWORD_BCRYPT), $mode, $mode === 'crm' ? 1 : 0]);
    return ['id' => (int) $pdo->lastInsertId(), 'email' => $email];
};

$ownerA = $mkUser('ownerA', 'crm');
$ownerB = $mkUser('ownerB', 'crm');
$supUser = $mkUser('sup', 'api_only');
$agentUser = null;
$createdIds = [$ownerA['id'], $ownerB['id'], $supUser['id']];

try {
    $team = new CrmTeamRepository($pdo);
    $crm = new CrmRepository($pdo);

    $ins = $pdo->prepare(
        'INSERT INTO chat_conversations (user_id, phone, contact_name, last_message, last_message_at, last_inbound_at, unread_count)
         VALUES (?, ?, ?, ?, NOW(), NOW(), ?)'
    );
    $ins->execute([$ownerA['id'], '15556660001', 'Unassigned Chat', 'Hi', 2]);
    $convUnassigned = (int) $pdo->lastInsertId();
    $ins->execute([$ownerA['id'], '15556660002', 'Owner Chat', 'Hello', 3]);
    $convOwner = (int) $pdo->lastInsertId();
    $ins->execute([$ownerA['id'], '15556660003', 'Agent Chat', 'Help', 4]);
    $convAgent = (int) $pdo->lastInsertId();
    $ins->execute([$ownerB['id'], '15557770001', 'Tenant B Chat', 'Secret', 5]);
    $convB = (int) $pdo->lastInsertId();

    // Invite existing user as supervisor
    $supInvite = $team->inviteByEmail($ownerA['id'], $ownerA['id'], $supUser['email'], 'supervisor', 'Sup One');
    t2db_assert($supInvite['outcome'] === 'added' && $supInvite['member']['status'] === 'active', 'existing user added active');

    // Pending invite for future agent
    $pendingEmail = "crmt2_agent_{$suffix}@example.com";
    $pendingInvite = $team->inviteByEmail($ownerA['id'], $ownerA['id'], $pendingEmail, 'agent', 'Future Agent');
    t2db_assert($pendingInvite['outcome'] === 'invited' && $pendingInvite['member']['status'] === 'pending', 'pending invite created');

    // Simulate signup + auto-claim
    $agentUser = $mkUser('agent', 'api_only');
    $createdIds[] = $agentUser['id'];
    // Update email to match pending invite
    $pdo->prepare('UPDATE users SET email = ? WHERE id = ?')->execute([$pendingEmail, $agentUser['id']]);
    $agentUser['email'] = $pendingEmail;
    t2db_assert($team->claimPendingInvites($agentUser['id'], $pendingEmail) === 1, 'pending invite claimed');

    // Assign conversations using supervisor actor
    $allowed = $team->assignableUserIds($ownerA['id']);
    t2db_assert($crm->assign($ownerA['id'], $convOwner, $ownerA['id'], $supUser['id'], $allowed) === true, 'supervisor assigns to owner');
    t2db_assert($crm->assign($ownerA['id'], $convAgent, $agentUser['id'], $supUser['id'], $allowed) === true, 'supervisor assigns to agent');
    t2db_assert($crm->assign($ownerA['id'], $convUnassigned, $ownerB['id']) === false, 'cross-tenant assignee rejected');
    t2db_assert($crm->assign($ownerA['id'], $convB, $agentUser['id'], $supUser['id'], $allowed) === false, 'cross-tenant conversation assign blocked');

    // Role-scoped conversation visibility & unread counts
    t2db_assert($crm->conversations($ownerA['id'], '', 1, 'all', 'all', 'all', $ownerA['id'], 'owner')['total'] === 3, 'owner sees all 3 tenant A chats');
    t2db_assert($crm->conversations($ownerA['id'], '', 1, 'all', 'all', 'all', $supUser['id'], 'supervisor')['total'] === 3, 'supervisor sees all 3 tenant A chats');
    t2db_assert($crm->conversations($ownerA['id'], '', 1, 'all', 'all', 'all', $agentUser['id'], 'agent')['total'] === 1, 'agent sees only 1 assigned chat');
    t2db_assert($crm->unreadTotal($ownerA['id'], $ownerA['id'], 'owner') === 9, 'owner unread total includes all 3 chats');
    t2db_assert($crm->unreadTotal($ownerA['id'], $supUser['id'], 'supervisor') === 9, 'supervisor unread total includes all 3 chats');
    t2db_assert($crm->unreadTotal($ownerA['id'], $agentUser['id'], 'agent') === 4, 'agent unread total counts only assigned chat');

    // Tenant B isolation on team management
    t2db_assert($team->memberById($ownerB['id'], (int) $supInvite['member']['id']) === null, 'tenant B cannot read tenant A member');
    t2db_assert($team->updateRole($ownerB['id'], (int) $supInvite['member']['id'], 'agent') === null, 'tenant B cannot update tenant A member');
    t2db_assert($team->removeMember($ownerB['id'], (int) $supInvite['member']['id'], $ownerB['id']) === null, 'tenant B cannot remove tenant A member');

    // Deactivate blocks assignment & access immediately
    $team->setMemberStatus($ownerA['id'], (int) $pendingInvite['member']['id'], 'deactivated');
    t2db_assert($crm->assign($ownerA['id'], $convUnassigned, $agentUser['id']) === false, 'deactivated member rejected as assignee');
    t2db_assert($team->resolveContext($agentUser['id'], $agentUser['email']) === null, 'deactivated member loses access');

    // Reactivate & remove unassigns conversation and writes history
    $team->setMemberStatus($ownerA['id'], (int) $pendingInvite['member']['id'], 'active');
    $team->removeMember($ownerA['id'], (int) $pendingInvite['member']['id'], $ownerA['id']);
    t2db_assert(($crm->conversation($ownerA['id'], $convAgent)['crm_assignee_user_id'] ?? null) === null, 'removed member conversation unassigned');
    $hist = $crm->historyForConversation($ownerA['id'], $convAgent);
    t2db_assert(count($hist) === 2 && $hist[0]['event_type'] === 'assignment' && $hist[0]['to_value'] === null, 'removal unassign history logged');

    echo "CRM Phase 2 step 2 DB contract OK\n";
} finally {
    $ph = implode(',', array_fill(0, count($createdIds), '?'));
    $pdo->prepare("DELETE FROM users WHERE id IN ({$ph})")->execute($createdIds);
}
