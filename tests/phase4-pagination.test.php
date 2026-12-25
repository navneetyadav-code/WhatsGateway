<?php

declare(strict_types=1);

// Offline: pagination bounds/meta/clamp + Meta template cursor codec.
require_once dirname(__DIR__) . '/src/lib/Pagination.php';
require_once dirname(__DIR__) . '/src/lib/MetaApi.php';

function p4_assert(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    echo "PASS: {$msg}\n";
}

p4_assert(pagination_limit(null) === 100, 'default limit 100');
p4_assert(pagination_limit(9999) === 250, 'limit clamped to 250');
p4_assert(pagination_limit(0) === 1, 'limit floor 1');
p4_assert(pagination_limit('abc', 50, 200) === 50, 'non-numeric limit falls back to default');
p4_assert(pagination_offset(-5) === 0, 'offset floor 0');
p4_assert(pagination_offset('40') === 40, 'offset parses numeric string');

$meta = pagination_meta(120, 50, 50);
p4_assert($meta === ['total' => 120, 'limit' => 50, 'offset' => 50, 'has_more' => true, 'next_offset' => 100], 'meta has_more/next_offset mid-list');
$meta = pagination_meta(120, 50, 100);
p4_assert($meta['has_more'] === false && $meta['next_offset'] === null, 'meta last page has no next');

p4_assert(pagination_clamp_page(99, 120, 50) === [3, 3, 100], 'page clamped to last');
p4_assert(pagination_clamp_page(0, 0, 50) === [1, 1, 0], 'empty list page 1');
p4_assert(pagination_like_term('50%_x') === '%50\\%\\_x%', 'LIKE wildcards escaped');

$cursor = meta_template_cursor_encode('2026-12-25 01:02:03', 'tpl_abc');
$decoded = meta_template_cursor_decode($cursor);
p4_assert($decoded === ['c' => '2026-12-25 01:02:03', 'i' => 'tpl_abc'], 'template cursor round-trips');
p4_assert(meta_template_cursor_decode('') === null, 'empty cursor is null');
try {
    meta_template_cursor_decode('!!!not-a-cursor!!!');
    p4_assert(false, 'invalid cursor throws');
} catch (InvalidArgumentException) {
    p4_assert(true, 'invalid cursor throws');
}

echo "phase4-pagination offline: all pass\n";
