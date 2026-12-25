<?php

declare(strict_types=1);

// DB tier (tests/tiers.json): CRM Phase 2 step 1 against real MySQL.
// Verifies crm_status Open/Pending/Resolved, filters (status + assignment),
// tenant isolation, status/assignment history recording, and no-op dedupe.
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

function p2db_assert(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    echo "PASS: {$msg}\n";
}

$pdo = Database::pdo();
$suffix = bin2hex(random_bytes(4));
$mkUser = static function (string $label) use ($pdo, $suffix): int {
    $pdo->prepare('INSERT INTO users (name, email, phone, password_hash) VALUES (?, ?, ?, ?)')
        ->execute([$label, "crmp2_{$label}_{$suffix}@example.com", '15550009999', password_hash('Secret123!', PASSWORD_BCRYPT)]);
    return (int) $pdo->lastInsertId();
};
$userA = $mkUser('a');
$userB = $mkUser('b');

try {
    $ins = $pdo->prepare(
        'INSERT INTO chat_conversations (user_id, phone, contact_name, last_message, last_message_at, last_inbound_at, unread_count)
         VALUES (?, ?, ?, ?, NOW(), NOW(), ?)'
    );
    $ins->execute([$userA, '15553330001', 'Open Alice', 'Hi', 1]);
    $convA1 = (int) $pdo->lastInsertId();
    $ins->execute([$userA, '15553330002', 'Pending Bob', 'Waiting', 0]);
    $convA2 = (int) $pdo->lastInsertId();
    $ins->execute([$userA, '15553330003', 'Resolved Cara', 'Done', 0]);
    $convA3 = (int) $pdo->lastInsertId();
    $ins->execute([$userB, '15554440001', 'Tenant B Dave', 'Private', 1]);
    $convB = (int) $pdo->lastInsertId();

    $repo = new CrmRepository($pdo);
    p2db_assert(($repo->conversation($userA, $convA1)['crm_status'] ?? '') === 'open', 'default crm_status is open');

    p2db_assert($repo->setStatus($userA, $convA2, 'pending') === 'pending', 'set pending works');
    p2db_assert($repo->setStatus($userA, $convA3, 'resolved') === 'resolved', 'set resolved works');
    p2db_assert($repo->setStatus($userA, $convA1, 'bogus') === null, 'invalid status rejected');
    p2db_assert($repo->setStatus($userA, $convB, 'resolved') === null, 'cross-tenant status update blocked');
    p2db_assert(($repo->conversation($userB, $convB)['crm_status'] ?? '') === 'open', 'other tenant status unchanged');

    // Assignment + filters
    p2db_assert($repo->assign($userA, $convA1, $userA) === true, 'assign convA1 to userA');
    p2db_assert($repo->assign($userA, $convA1, $userA) === true, 'duplicate assign is no-op');
    p2db_assert($repo->assign($userA, $convB, $userA) === false, 'cross-tenant assign blocked');

    p2db_assert($repo->conversations($userA, '', 1, 'all', 'open', 'all')['total'] === 1, 'filter status=open');
    p2db_assert($repo->conversations($userA, '', 1, 'all', 'pending', 'all')['total'] === 1, 'filter status=pending');
    p2db_assert($repo->conversations($userA, '', 1, 'all', 'resolved', 'all')['total'] === 1, 'filter status=resolved');
    p2db_assert($repo->conversations($userA, '', 1, 'all', 'all', 'assigned')['total'] === 1, 'filter assign=assigned');
    p2db_assert($repo->conversations($userA, '', 1, 'all', 'all', 'unassigned')['total'] === 2, 'filter assign=unassigned');
    p2db_assert($repo->conversations($userA, '', 1, 'all', 'pending', 'unassigned')['total'] === 1, 'combined status=pending & assign=unassigned');
    p2db_assert($repo->conversations($userA, '', 1, 'all', 'resolved', 'assigned')['total'] === 0, 'combined status=resolved & assign=assigned empty');

    // History records & tenant isolation
    p2db_assert($repo->setStatus($userA, $convA2, 'pending') === 'pending', 'duplicate status change is no-op');
    $histA1 = $repo->historyForConversation($userA, $convA1);
    p2db_assert(count($histA1) === 1 && $histA1[0]['event_type'] === 'assignment' && (int) $histA1[0]['to_value'] === $userA, 'assignment history recorded once');
    $histA2 = $repo->historyForConversation($userA, $convA2);
    p2db_assert(count($histA2) === 1 && $histA2[0]['event_type'] === 'status' && $histA2[0]['from_value'] === 'open' && $histA2[0]['to_value'] === 'pending', 'status history recorded once');
    p2db_assert($repo->historyForConversation($userB, $convA2) === [], 'history tenant isolated');

    // Reopen via setStatus(..., 'inbound')
    p2db_assert($repo->setStatus($userA, $convA3, 'open', 'inbound') === 'open', 'auto-reopen transition works');
    $histA3 = $repo->historyForConversation($userA, $convA3);
    p2db_assert(count($histA3) === 2 && $histA3[0]['actor_type'] === 'inbound' && $histA3[0]['from_value'] === 'resolved' && $histA3[0]['to_value'] === 'open', 'inbound reopen history logged');

    echo "CRM Phase 2 step 1 DB contract OK\n";
} finally {
    $pdo->prepare('DELETE FROM users WHERE id IN (?, ?)')->execute([$userA, $userB]);
}
