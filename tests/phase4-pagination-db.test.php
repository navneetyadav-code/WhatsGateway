<?php

declare(strict_types=1);

// DB tier (tests/tiers.json): contacts dashboard pagination against real
// MySQL. Seeds tenant A with 120 contacts and tenant B with 5, then
// proves page 2, search beyond page 1, opt-in filter, tenant isolation
// and the total badge value. Also walks Meta template cursors.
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

function p4db_assert(bool $cond, string $msg): void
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
        ->execute([$label, "p4_{$label}_{$suffix}@example.com", '15550001111', password_hash('Secret123!', PASSWORD_BCRYPT)]);
    return (int) $pdo->lastInsertId();
};
$userA = $mkUser('a');
$userB = $mkUser('b');

try {
    $insert = $pdo->prepare('INSERT INTO contacts (user_id, name, phone, normalized_phone, opt_in) VALUES (?, ?, ?, ?, ?)');
    for ($i = 1; $i <= 120; $i++) {
        $phone = '+1555' . str_pad((string) $i, 7, '0', STR_PAD_LEFT);
        // Contact 119 (deep past page 1 in id DESC order) has a unique name.
        $name = $i === 2 ? 'Zebraunique Deep' : "Contact {$i}";
        $insert->execute([$userA, $name, $phone, $phone, $i % 2]);
    }
    for ($i = 1; $i <= 5; $i++) {
        $phone = '+1666' . str_pad((string) $i, 7, '0', STR_PAD_LEFT);
        $insert->execute([$userB, "TenantB {$i}", $phone, $phone, 1]);
    }

    // Dashboard data file, page 2.
    $user = ['id' => $userA];
    $_GET = ['p' => '2'];
    include dirname(__DIR__) . '/src/data/dashboard/contacts.data.php';
    p4db_assert($contactsTotal === 120, 'badge total is 120, not page size');
    p4db_assert(count($contacts) === 10 && $contactsPage === 2 && $contactsTotalPages === 12, 'page 2 of 12 with 10 rows');
    $page2Ids = array_map(static fn ($c) => (int) $c['id'], $contacts);

    $_GET = ['p' => '1'];
    include dirname(__DIR__) . '/src/data/dashboard/contacts.data.php';
    $page1Ids = array_map(static fn ($c) => (int) $c['id'], $contacts);
    p4db_assert(array_intersect($page1Ids, $page2Ids) === [], 'page 1 and 2 are disjoint');

    // Search finds a contact that lives beyond page 1.
    $_GET = ['q' => 'Zebraunique'];
    include dirname(__DIR__) . '/src/data/dashboard/contacts.data.php';
    p4db_assert($contactsTotal === 1 && $contacts[0]['name'] === 'Zebraunique Deep', 'search beyond page 1 finds deep contact');

    // Opt-in filter: odd i opted in => 60 of 120.
    $_GET = ['opt_in' => '1'];
    include dirname(__DIR__) . '/src/data/dashboard/contacts.data.php';
    p4db_assert($contactsTotal === 60 && $optedInCount === 60, 'opt-in filter total 60');
    p4db_assert(array_reduce($contacts, static fn ($ok, $c) => $ok && (int) $c['opt_in'] === 1, true), 'opt-in page rows all opted in');

    // Page past the end clamps to the last page.
    $_GET = ['p' => '99'];
    include dirname(__DIR__) . '/src/data/dashboard/contacts.data.php';
    p4db_assert($contactsPage === 12 && count($contacts) === 10, 'page 99 clamps to last page (10 rows)');

    // Tenant isolation.
    $user = ['id' => $userB];
    $_GET = ['q' => 'Zebraunique'];
    include dirname(__DIR__) . '/src/data/dashboard/contacts.data.php';
    p4db_assert($contactsTotal === 0, 'tenant B cannot see tenant A contacts');
    $_GET = [];
    include dirname(__DIR__) . '/src/data/dashboard/contacts.data.php';
    p4db_assert($contactsTotal === 5, 'tenant B total is its own 5');

    // Meta template cursor walk: 5 templates, page size 2.
    $tpl = $pdo->prepare('INSERT INTO meta_templates (id, user_id, name, language, category, status, components) VALUES (?, ?, ?, ?, ?, ?, ?)');
    for ($i = 1; $i <= 5; $i++) {
        $tpl->execute(["p4tpl_{$suffix}_{$i}", $userA, "tpl_{$i}", 'en_US', 'UTILITY', 'APPROVED', '[]']);
    }
    $seen = [];
    $after = null;
    for ($page = 0; $page < 5; $page++) {
        $result = meta_templates_page($userA, 2, $after, null, $pdo);
        foreach ($result['data'] as $row) {
            $seen[] = $row['name'];
        }
        if (!$result['paging']['has_more']) {
            break;
        }
        $after = $result['paging']['cursors']['after'];
        p4db_assert($after !== '', 'after cursor is real, not empty');
    }
    p4db_assert($seen === ['tpl_1', 'tpl_2', 'tpl_3', 'tpl_4', 'tpl_5'], 'cursor walk visits every template once in order');
} finally {
    $pdo->prepare('DELETE FROM users WHERE id IN (?, ?)')->execute([$userA, $userB]);
}

echo "phase4-pagination-db: all pass\n";
