<?php

// Regression tests for F-WA-13 (API idempotency key) and F-WA-12 (logout integrity).
// Belongs in: tests/whatsapp-api-idempotency-logout.test.php
// Run: php tests/whatsapp-api-idempotency-logout.test.php
// Source-level + pure-function checks (no database required).
// On baseline fbb0915 this exits 1 (no idempotency handling; logout fabricates ok:true).

declare(strict_types=1);

function test_assert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$repo = dirname(__DIR__);
$mq = file_get_contents($repo . '/src/lib/MessageQueue.php');
$send = file_get_contents($repo . '/public/api/send.php');
$logout = file_get_contents($repo . '/public/session.php');
$migration = $repo . '/database/migrations/029_message_queue_idempotency_key.sql';

echo "Running WhatsApp API idempotency + logout integrity tests (F-WA-12, F-WA-13)...\n";

// --- F-WA-13: idempotency key ---------------------------------------------
test_assert(
    str_contains($mq, 'idempotency_key'),
    'enqueue_message() must accept and store an idempotency key'
);
test_assert(
    str_contains($mq, 'SELECT id FROM message_queue WHERE user_id = ? AND idempotency_key = ?'),
    'enqueue_message() must look up an existing row before inserting'
);
test_assert(
    str_contains($mq, 'uq_message_queue_idempotency'),
    'enqueue_message() must catch the unique-key race and return the original id'
);
test_assert(
    file_exists($migration) && str_contains((string) file_get_contents($migration), 'uq_message_queue_idempotency'),
    'migration 029 must add the UNIQUE (user_id, idempotency_key) key'
);
test_assert(
    str_contains($send, 'HTTP_IDEMPOTENCY_KEY'),
    'public/api/send.php must read the Idempotency-Key header'
);

// Behavioural: the header validation contract (regex extracted from send.php).
test_assert(
    preg_match("/preg_match\\('([^']+)', \\\$idempotencyKey\\)/", $send, $m) === 1,
    'send.php must validate the idempotency key format'
);
$pattern = $m[1];
foreach (['order-123', 'abc_DEF-9', str_repeat('x', 80)] as $good) {
    test_assert(preg_match($pattern, $good) === 1, "valid key must be accepted: {$good}");
}
foreach (['', str_repeat('x', 81), 'bad key!', 'a/b', "a'b"] as $bad) {
    test_assert(preg_match($pattern, $bad) !== 1, "invalid key must be rejected: {$bad}");
}

// --- F-WA-12: logout must not fabricate success ---------------------------
$logoutBlock = substr($logout, (int) strpos($logout, "// Handle logout"));
test_assert(
    !str_contains($logoutBlock, "'ok' => true") && !str_contains($logoutBlock, '"ok" => true'),
    'logout must not fabricate ok:true when the worker did not confirm'
);
test_assert(
    str_contains($logoutBlock, 'http_response_code(502)'),
    'logout must return 502 when the worker cannot be reached'
);
test_assert(
    str_contains($logoutBlock, 'Worker could not be reached'),
    'logout 502 must explain that the session may still be active'
);

echo "PASS: WhatsApp API idempotency + logout integrity tests\n";
