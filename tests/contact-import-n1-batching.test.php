<?php

declare(strict_types=1);

/**
 * Contact import N+1 batching tests.
 *
 * Exercises ContactService::executeChunkedUpsert() and
 * ContactService::getByPhones() against a recording fake PDO, so no
 * database is needed: statement counts, chunk boundaries, parameter
 * order (duplicate phones keep input order for last-row-wins), tenant
 * scoping, and per-row failure isolation are asserted directly.
 */

function test_assert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    echo "PASS: {$message}\n";
}

// normalize_phone() reads the default country code through config_env(),
// which normally comes from config/app.php; stub it for this offline test.
function config_env(string $key, ?string $default = null): ?string
{
    return $default;
}

require_once dirname(__DIR__) . '/src/lib/Support.php';
require_once dirname(__DIR__) . '/src/lib/ContactService.php';

class FakeContactStatement extends PDOStatement
{
    protected function __construct(
        private FakeContactPdo $fakePdo,
        private string $sql
    ) {
    }

    public function execute(?array $params = null): bool
    {
        $params = array_values($params ?? []);
        $this->fakePdo->executions[] = ['sql' => $this->sql, 'params' => $params];
        if (in_array('BAD', $params, true)) {
            throw new PDOException('Simulated bad row');
        }
        $this->fakePdo->lastParams = $params;
        return true;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $params = $this->fakePdo->lastParams;
        $userId = $params[0] ?? null;
        $phones = array_slice($params, 1);
        $rows = [];
        foreach ($this->fakePdo->storedRows as $row) {
            if ($row['user_id'] !== $userId) {
                continue;
            }
            if (in_array($row['phone'], $phones, true) || in_array($row['normalized_phone'], $phones, true)) {
                $rows[] = $row;
            }
        }
        return $rows;
    }
}

class FakeContactPdo extends PDO
{
    /** @var array<int, array{sql: string, params: array}> */
    public array $executions = [];
    /** @var array<int, array> */
    public array $storedRows = [];
    public array $lastParams = [];

    public function __construct()
    {
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new FakeContactStatement($this, $query);
    }
}

function contact_rows(int $count, int $userId = 7): array
{
    $rows = [];
    for ($i = 0; $i < $count; $i++) {
        $rows[] = [$userId, 'Contact ' . $i, '+9198000' . str_pad((string) $i, 5, '0', STR_PAD_LEFT), 1, null];
    }
    return $rows;
}

$insertHead = 'INSERT INTO contacts (user_id, name, phone, opt_in, notes) VALUES';
$placeholder = '(?, ?, ?, ?, ?)';
$onDuplicate = 'ON DUPLICATE KEY UPDATE name = VALUES(name), opt_in = VALUES(opt_in), notes = VALUES(notes)';

echo "=== Chunk boundaries ===\n";
foreach ([0 => 0, 1 => 1, 250 => 1, 251 => 2, 500 => 2, 5000 => 20] as $rowCount => $expectedStatements) {
    $pdo = new FakeContactPdo();
    $result = ContactService::executeChunkedUpsert($pdo, $insertHead, $placeholder, contact_rows($rowCount), $onDuplicate);
    test_assert(count($pdo->executions) === $expectedStatements, "{$rowCount} rows => {$expectedStatements} statement(s)");
    test_assert($result === ['executed' => $rowCount, 'failed' => 0], "{$rowCount} rows all counted as executed");
    foreach ($pdo->executions as $execution) {
        test_assert(count($execution['params']) <= 250 * 5, 'chunk parameter count stays bounded');
        test_assert(substr_count($execution['sql'], '?') === count($execution['params']), 'placeholder count matches bound parameters');
    }
}

echo "=== Duplicate phones keep input order (last row wins) ===\n";
$pdo = new FakeContactPdo();
ContactService::executeChunkedUpsert($pdo, $insertHead, $placeholder, [
    [7, 'First', '+919811111111', 1, 'first'],
    [7, 'Other', '+919822222222', 1, null],
    [7, 'Last', '+919811111111', 0, 'last'],
], $onDuplicate);
test_assert(count($pdo->executions) === 1, 'duplicates ride in one statement');
$params = $pdo->executions[0]['params'];
test_assert($params[1] === 'First' && $params[11] === 'Last', 'duplicate rows keep first-to-last order');

echo "=== Tenant id is bound on every row ===\n";
test_assert($params[0] === 7 && $params[5] === 7 && $params[10] === 7, 'every row carries the tenant user_id');

echo "=== Parameter shape mismatch fails before any statement ===\n";
$pdo = new FakeContactPdo();
try {
    ContactService::executeChunkedUpsert($pdo, $insertHead, $placeholder, [[7, 'Short']], $onDuplicate);
    test_assert(false, 'mismatched row must throw');
} catch (InvalidArgumentException) {
    test_assert($pdo->executions === [], 'no statement executed on shape mismatch');
}

echo "=== Bad row: propagates without isolation, skipped with isolation ===\n";
$rows = contact_rows(3);
$rows[1][1] = 'BAD';

$pdo = new FakeContactPdo();
try {
    ContactService::executeChunkedUpsert($pdo, $insertHead, $placeholder, $rows, $onDuplicate);
    test_assert(false, 'bad chunk must throw when isolation is off');
} catch (PDOException) {
    test_assert(true, 'bad chunk throws when isolation is off (caller rolls back)');
}

$pdo = new FakeContactPdo();
$result = ContactService::executeChunkedUpsert($pdo, $insertHead, $placeholder, $rows, $onDuplicate, true);
test_assert($result === ['executed' => 2, 'failed' => 1], 'isolated replay imports good rows and counts the bad one as skipped');

echo "=== getByPhones: chunking, tenant scope, exact-phone preference ===\n";
$pdo = new FakeContactPdo();
test_assert(ContactService::getByPhones(7, [], $pdo) === [] && $pdo->executions === [], 'empty phone list runs no query');

$phones = [];
for ($i = 0; $i < 501; $i++) {
    $phones[] = '+9198000' . str_pad((string) $i, 5, '0', STR_PAD_LEFT);
}
ContactService::getByPhones(7, $phones, $pdo);
test_assert(count($pdo->executions) === 2, '501 phones => 2 lookup statements');
foreach ($pdo->executions as $execution) {
    test_assert(str_contains($execution['sql'], 'user_id = ?'), 'lookup is tenant-scoped');
    test_assert(str_contains($execution['sql'], 'phone IN ('), 'lookup uses IN (...) instead of per-phone SELECT');
    test_assert($execution['params'][0] === 7, 'tenant id is the first bound parameter');
}

$pdo = new FakeContactPdo();
$pdo->storedRows = [
    ['id' => 1, 'user_id' => 7, 'name' => 'Normalized Only', 'phone' => '09811111111', 'normalized_phone' => '+919811111111', 'opt_in' => 1, 'notes' => null, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'],
    ['id' => 2, 'user_id' => 7, 'name' => 'Exact', 'phone' => '+919811111111', 'normalized_phone' => '+919811111111', 'opt_in' => 0, 'notes' => 'x', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'],
    ['id' => 3, 'user_id' => 99, 'name' => 'Other Tenant', 'phone' => '+919833333333', 'normalized_phone' => '+919833333333', 'opt_in' => 1, 'notes' => null, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'],
];
$found = ContactService::getByPhones(7, ['+919811111111', '+919833333333', '+919811111111'], $pdo);
test_assert(($found['+919811111111']['name'] ?? null) === 'Exact', 'exact-phone row wins over normalized-only row');
test_assert(!isset($found['+919833333333']), 'other tenant row is never returned');
test_assert(count($pdo->executions) === 1, 'duplicate requested phones are looked up once');

echo "\nAll contact import N+1 batching tests passed.\n";
