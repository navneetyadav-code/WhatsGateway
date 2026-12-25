<?php

declare(strict_types=1);

// Offline: canonical request hash, request-id validation, log redaction.
require_once dirname(__DIR__) . '/src/lib/RequestContext.php';
require_once dirname(__DIR__) . '/src/lib/MessageQueue.php';
require_once dirname(__DIR__) . '/src/lib/Idempotency.php';

function p4i_assert(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    echo "PASS: {$msg}\n";
}

$a = idempotency_canonical_hash(['b' => 1, 'a' => ['y' => 2, 'x' => 3]]);
$b = idempotency_canonical_hash(['a' => ['x' => 3, 'y' => 2], 'b' => 1]);
p4i_assert($a === $b, 'canonical hash ignores key order');
p4i_assert($a !== idempotency_canonical_hash(['a' => ['x' => 3, 'y' => 2], 'b' => 2]), 'canonical hash changes with values');
p4i_assert(
    idempotency_canonical_hash(['list' => [1, 2]]) !== idempotency_canonical_hash(['list' => [2, 1]]),
    'canonical hash preserves list order'
);

// Attachment temp paths must not break retry matching.
$h1 = message_request_hash('15550001111', 'hi', ['type' => 'image', 'attachment' => ['type' => 'image', 'path' => '/tmp/a1', 'name' => 'x.png']]);
$h2 = message_request_hash('15550001111', 'hi', ['type' => 'image', 'attachment' => ['type' => 'image', 'path' => '/tmp/b2', 'name' => 'x.png']]);
p4i_assert($h1 === $h2, 'message hash ignores attachment temp path');
$h3 = message_request_hash('15550001111', 'different', ['type' => 'text']);
p4i_assert($h1 !== $h3, 'message hash changes with body');

p4i_assert(request_id_is_valid('abc12345'), 'request id accepts safe token');
p4i_assert(request_id_is_valid('req_2026-12-25.01'), 'request id accepts ._-');
p4i_assert(!request_id_is_valid('short'), 'request id rejects short');
p4i_assert(!request_id_is_valid('bad id with spaces!!'), 'request id rejects spaces');
p4i_assert(!request_id_is_valid("inject\r\nX-Evil: 1"), 'request id rejects header injection');
p4i_assert(!request_id_is_valid(str_repeat('a', 65)), 'request id rejects overlong');
p4i_assert(!request_id_is_valid(null), 'request id rejects null');

$_SERVER['HTTP_X_REQUEST_ID'] = 'client-req-1234';
p4i_assert(request_id_current() === 'client-req-1234', 'valid client request id is honoured');
p4i_assert(request_id_current() === 'client-req-1234', 'request id is stable within request');

$redacted = log_redact_context([
    'api_key' => 'sk-live-secret',
    'phone' => '15550001111',
    'nested' => ['password' => 'hunter2', 'count' => 3],
    'status' => 'queued',
    'long' => str_repeat('x', 600),
]);
p4i_assert($redacted['api_key'] === '[redacted]', 'log redacts api_key');
p4i_assert($redacted['phone'] === '[redacted]', 'log redacts phone');
p4i_assert($redacted['nested']['password'] === '[redacted]' && $redacted['nested']['count'] === 3, 'log redacts nested secrets only');
p4i_assert($redacted['status'] === 'queued', 'log keeps safe fields');
p4i_assert(strlen($redacted['long']) <= 510, 'log truncates long strings');

echo "phase4-idempotency offline: all pass\n";
