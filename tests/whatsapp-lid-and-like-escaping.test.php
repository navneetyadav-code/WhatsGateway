<?php

// Regression tests for F-WA-17 (LID forward-scan) and F-WA-25 (LIKE escaping).
// Belongs in: tests/whatsapp-lid-and-like-escaping.test.php
// Run: php tests/whatsapp-lid-and-like-escaping.test.php
// Source-level + pure-function checks (no database required).
// On baseline fbb0915 this exits 1 (no forward-scan; conversations.php LIKE unescaped).

declare(strict_types=1);

function test_assert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$repo = dirname(__DIR__);
$auth = file_get_contents($repo . '/public/api/chat/_auth.php');
$conversations = file_get_contents($repo . '/public/api/chat/conversations.php');
$media = file_get_contents($repo . '/public/media.php');

echo "Running WhatsApp LID forward-scan + LIKE escaping tests (F-WA-17, F-WA-25)...\n";

// --- F-WA-17: PHP LID resolution must mirror the worker's forward scan ----
test_assert(
    str_contains($auth, "glob(\$sessionDir . '/lid-mapping-*.json')"),
    'normalize_chat_phone must forward-scan lid-mapping files (worker step 3c)'
);
test_assert(
    str_contains($auth, "_reverse.json"),
    'forward scan must skip the reverse-mapping files'
);
test_assert(
    str_contains($auth, "preg_match('/^lid-mapping-(\\d+)\\.json\$/', \$base, \$m)"),
    'forward scan must extract the phone number from the mapping filename'
);

// --- F-WA-25: conversations.php search LIKE must escape wildcards --------
test_assert(
    str_contains($conversations, "ESCAPE '!'"),
    'conversations.php search LIKE must declare ESCAPE \'!\''
);
test_assert(
    str_contains($conversations, "str_replace(['!', '%', '_'], ['!!', '!%', '!_'], \$search)"),
    'conversations.php must escape ! % _ in the search term'
);

// Behavioural: the escaping contract (same algorithm as media.php).
function escape_like(string $term): string
{
    return '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term) . '%';
}
test_assert(escape_like('100%') === '%100!%%', 'literal % must be escaped');
test_assert(escape_like('a_b') === '%a!_b%', 'literal _ must be escaped');
test_assert(escape_like('a!b') === '%a!!b%', 'literal ! must be escaped');
test_assert(escape_like('smith') === '%smith%', 'plain text must be unchanged');

// media.php already had this (F-OLD-07 verification) — pin it so it never regresses.
test_assert(
    str_contains($media, "ESCAPE '!'"),
    'media.php must keep its ESCAPE \'!\' LIKE handling'
);

echo "PASS: WhatsApp LID forward-scan + LIKE escaping tests\n";
