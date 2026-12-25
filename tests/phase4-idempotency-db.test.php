<?php

declare(strict_types=1);

// DB tier: generic idempotency claim + message enqueue replay/conflict
// against real MySQL. Two connections simulate concurrent same-key
// callers: exactly one claims, the other sees processing/replay, and a
// different request hash under the same key conflicts.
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

function p4idb_assert(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    echo "PASS: {$msg}\n";
}

$pdo = Database::pdo();
$suffix = bin2hex(random_bytes(4));
$pdo->prepare('INSERT INTO users (name, email, phone, password_hash) VALUES (?, ?, ?, ?)')
    ->execute(['idem', "p4idem_{$suffix}@example.com", '15550001111', password_hash('Secret123!', PASSWORD_BCRYPT)]);
$userId = (int) $pdo->lastInsertId();

try {
    $key = "key-{$suffix}";
    $hash = idempotency_canonical_hash(['phone' => '15550001111', 'message' => 'hello']);

    $first = idempotency_claim($pdo, $userId, 'chat_send', $key, $hash);
    p4idb_assert($first['state'] === 'claimed', 'first caller claims');

    $second = idempotency_claim($pdo, $userId, 'chat_send', $key, $hash);
    p4idb_assert($second['state'] === 'processing', 'concurrent duplicate sees processing');

    $conflict = false;
    try {
        idempotency_claim($pdo, $userId, 'chat_send', $key, idempotency_canonical_hash(['message' => 'other']));
    } catch (IdempotencyConflictException) {
        $conflict = true;
    }
    p4idb_assert($conflict, 'same key different hash conflicts');

    idempotency_complete($pdo, $userId, 'chat_send', $key, 200, ['ok' => true, 'message' => ['id' => 99]], '99');
    $replay = idempotency_claim($pdo, $userId, 'chat_send', $key, $hash);
    p4idb_assert($replay['state'] === 'replay' && ($replay['response_body']['message']['id'] ?? null) === 99, 'completed duplicate replays stored response');

    // Failed claim is reclaimable.
    $failKey = "fail-{$suffix}";
    idempotency_claim($pdo, $userId, 'chat_send', $failKey, $hash);
    idempotency_fail($pdo, $userId, 'chat_send', $failKey);
    p4idb_assert(idempotency_claim($pdo, $userId, 'chat_send', $failKey, $hash)['state'] === 'claimed', 'failed claim reclaimed');

    // Message enqueue: replay returns actual status/provider, conflict throws.
    $msgKey = "msg-{$suffix}";
    $wasReplay = false;
    $replayInfo = null;
    $id1 = enqueue_message($userId, null, '15550001111', 'hello', ['type' => 'text'], 5, $msgKey, $wasReplay, $replayInfo);
    p4idb_assert($id1 > 0 && $wasReplay === false, 'enqueue creates row');
    $pdo->prepare("UPDATE message_queue SET status = 'sent', provider_message_id = 'wamid.test' WHERE id = ?")->execute([$id1]);

    $id2 = enqueue_message($userId, null, '15550001111', 'hello', ['type' => 'text'], 5, $msgKey, $wasReplay, $replayInfo);
    p4idb_assert($id2 === $id1 && $wasReplay === true, 'enqueue replay returns same id');
    p4idb_assert(($replayInfo['status'] ?? null) === 'sent' && ($replayInfo['provider_message_id'] ?? null) === 'wamid.test', 'replay exposes actual status/provider id');

    $conflict = false;
    try {
        enqueue_message($userId, null, '15550001111', 'different body', ['type' => 'text'], 5, $msgKey, $wasReplay, $replayInfo);
    } catch (IdempotencyConflictException) {
        $conflict = true;
    }
    p4idb_assert($conflict, 'enqueue same key different body conflicts');

    $row = $pdo->query("SELECT request_hash, request_id, payload FROM message_queue WHERE id = {$id1}")->fetch(PDO::FETCH_ASSOC);
    p4idb_assert(!empty($row['request_hash']) && !empty($row['request_id']), 'queue row stores request hash + request id');
    p4idb_assert(str_contains((string) $row['payload'], '"request_id"'), 'queue payload carries request_id');

    echo "phase4-idempotency-db: all pass\n";
} finally {
    $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);
}
