<?php

declare(strict_types=1);

/**
 * Phase 6 fallback-loop coalescing tests (PHP sites).
 *
 * The ai-assist / enhance-prompt cascades record each failed key's status
 * immediately but defer the priority demotion, flushing it once via
 * AiProviderClient::demoteFailedKeysToEnd() when the cascade ends, instead
 * of renumbering every key after each failure. Exercised against a
 * recording in-memory fake PDO: statement counts, exact final priorities
 * (identical to demoting one key at a time), fail_count accounting,
 * tenant isolation, duplicate/missing ids and already-compact skips.
 */

function test_assert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    echo "PASS: {$message}\n";
}

function json_response(array $payload, int $status = 200): never
{
    throw new Exception('json_response');
}

require_once dirname(__DIR__) . '/src/lib/Database.php';
require_once dirname(__DIR__) . '/src/lib/ApiHelper.php';
require_once dirname(__DIR__) . '/src/lib/AiProviderClient.php';

class Phase6Statement extends PDOStatement
{
    private array $resultRows = [];

    public function __construct(private Phase6Pdo $fake, private string $sql)
    {
    }

    public function execute(?array $params = null): bool
    {
        $params = array_values($params ?? []);
        $this->fake->executions[] = ['sql' => $this->sql, 'params' => $params];
        $q = preg_replace('/\s+/', ' ', trim($this->sql));
        $t = &$this->fake->tables['ai_provider_keys'];

        if (str_starts_with($q, 'UPDATE ai_provider_keys SET status = "active"')) {
            [$keyId, $userId] = $params;
            if (isset($t[$keyId]) && $t[$keyId]['user_id'] === $userId) {
                $t[$keyId]['status'] = 'active';
                $t[$keyId]['fail_count'] = 0;
            }
            return true;
        }
        if (str_starts_with($q, 'UPDATE ai_provider_keys SET status = "error"')) {
            [, $keyId, $userId] = $params;
            if (isset($t[$keyId]) && $t[$keyId]['user_id'] === $userId) {
                $t[$keyId]['status'] = 'error';
                $t[$keyId]['fail_count']++;
            }
            return true;
        }
        if (preg_match('/^UPDATE `ai_provider_keys` SET priority = CASE id/', $q)) {
            $rowCount = intdiv(count($params) - 1, 3);
            $userId = $params[$rowCount * 2];
            $ids = array_slice($params, $rowCount * 2 + 1);
            for ($r = 0; $r < $rowCount; $r++) {
                $id = $params[$r * 2];
                if (isset($t[$id]) && $t[$id]['user_id'] === $userId && in_array($id, $ids, true)) {
                    $t[$id]['priority'] = $params[$r * 2 + 1];
                }
            }
            return true;
        }
        if (str_starts_with($q, 'SELECT id, priority FROM ai_provider_keys WHERE user_id = ?')) {
            $rows = array_values(array_filter($t, static fn(array $r) => $r['user_id'] === $params[0]));
            usort($rows, static fn(array $a, array $b) => [$a['priority'], $a['id']] <=> [$b['priority'], $b['id']]);
            $this->resultRows = array_map(static fn(array $r) => ['id' => $r['id'], 'priority' => $r['priority']], $rows);
            return true;
        }
        throw new PDOException("Unhandled fake SQL: {$q}");
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->resultRows;
    }
}

class Phase6Pdo extends PDO
{
    public array $executions = [];
    public array $tables = ['ai_provider_keys' => []];

    public function __construct()
    {
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new Phase6Statement($this, $query);
    }
}

function seed_keys(Phase6Pdo $pdo, int $userId, int $count, int $step = 1): array
{
    $ids = [];
    $nextId = $pdo->tables['ai_provider_keys'] === [] ? 1 : max(array_keys($pdo->tables['ai_provider_keys'])) + 1;
    for ($i = 0; $i < $count; $i++) {
        $id = $nextId++;
        $pdo->tables['ai_provider_keys'][$id] = [
            'id' => $id,
            'user_id' => $userId,
            'priority' => ($i + 1) * $step,
            'status' => 'active',
            'fail_count' => 0,
        ];
        $ids[] = $id;
    }
    return $ids;
}

function priorities_of(Phase6Pdo $pdo, array $ids): array
{
    return array_map(static fn(int $id) => $pdo->tables['ai_provider_keys'][$id]['priority'], $ids);
}

/** Cascade exactly as the endpoints now run it: status now, demotion once. */
function run_deferred_cascade(Phase6Pdo $pdo, int $userId, array $attempts): void
{
    $failedKeyIds = [];
    foreach ($attempts as [$keyId, $ok]) {
        if ($ok) {
            AiProviderClient::demoteFailedKeysToEnd($pdo, $userId, $failedKeyIds);
            AiProviderClient::markKeyStatus($pdo, $keyId, $userId, true);
            return;
        }
        AiProviderClient::markKeyStatus($pdo, $keyId, $userId, false, 'boom', true);
        $failedKeyIds[] = $keyId;
    }
    AiProviderClient::demoteFailedKeysToEnd($pdo, $userId, $failedKeyIds);
}

/** Reference cascade: demote after every failure (pre-Phase-6 behaviour). */
function run_sequential_cascade(Phase6Pdo $pdo, int $userId, array $attempts): void
{
    foreach ($attempts as [$keyId, $ok]) {
        AiProviderClient::markKeyStatus($pdo, $keyId, $userId, $ok, $ok ? null : 'boom');
        if ($ok) {
            return;
        }
    }
}

echo "=== Scenario counts (10 keys, priorities 1..10) ===\n";
$pdo = new Phase6Pdo();
$ids = seed_keys($pdo, 7, 10);
run_deferred_cascade($pdo, 7, [[$ids[0], true]]);
test_assert(count($pdo->executions) === 1, 'success on 1st key => 1 statement');
test_assert(priorities_of($pdo, $ids) === range(1, 10), 'success on 1st key leaves priorities unchanged');

$pdo = new Phase6Pdo();
$ids = seed_keys($pdo, 7, 10);
run_deferred_cascade($pdo, 7, [[$ids[0], false], [$ids[1], false], [$ids[2], false], [$ids[3], false], [$ids[4], true]]);
test_assert(count($pdo->executions) === 7, 'success on 5th key => 4 status + SELECT + CASE + success = 7 statements (was 13)');
test_assert(priorities_of($pdo, $ids) === [7, 8, 9, 10, 1, 2, 3, 4, 5, 6], 'failed keys demoted in failure order, rest compacted');
test_assert(array_map(static fn(int $id) => $pdo->tables['ai_provider_keys'][$id]['fail_count'], $ids) === [1, 1, 1, 1, 0, 0, 0, 0, 0, 0], 'fail_count incremented once per failed attempt');

$pdo = new Phase6Pdo();
$ids = seed_keys($pdo, 7, 10);
run_deferred_cascade($pdo, 7, array_map(static fn(int $id) => [$id, false], $ids));
test_assert(count($pdo->executions) === 11, 'all 10 keys down => 10 status + 1 SELECT, renumber skipped as order already compact (was 30)');
test_assert(priorities_of($pdo, $ids) === range(1, 10), 'all-down rotation ends back at original compact order');

echo "=== Equivalence with one-at-a-time demotion ===\n";
$sequences = [
    'subset interleaved' => [2, 5, 1],
    'reverse subset' => [9, 7, 3],
    'duplicate failure' => [0, 1, 0],
    'single already-last' => [9],
    'every other key' => [0, 2, 4, 6, 8],
];
foreach ($sequences as $label => $failIdx) {
    $attemptsOf = static fn(array $ids) => array_map(static fn(int $i) => [$ids[$i], false], $failIdx);

    $seq = new Phase6Pdo();
    $seqIds = seed_keys($seq, 7, 10);
    run_sequential_cascade($seq, 7, $attemptsOf($seqIds));

    $def = new Phase6Pdo();
    $defIds = seed_keys($def, 7, 10);
    run_deferred_cascade($def, 7, $attemptsOf($defIds));

    test_assert(priorities_of($def, $defIds) === priorities_of($seq, $seqIds), "{$label}: deferred final priorities identical to sequential");
    test_assert(
        array_map(static fn(int $id) => $def->tables['ai_provider_keys'][$id]['fail_count'], $defIds)
        === array_map(static fn(int $id) => $seq->tables['ai_provider_keys'][$id]['fail_count'], $seqIds),
        "{$label}: fail_counts identical to sequential"
    );
    test_assert(count($def->executions) <= count($seq->executions), "{$label}: deferred uses no more statements than sequential");
}

echo "=== Gaps, missing ids, tenant isolation ===\n";
$pdo = new Phase6Pdo();
$ids = seed_keys($pdo, 7, 4, 10); // priorities 10,20,30,40
run_deferred_cascade($pdo, 7, [[$ids[3], false]]);
test_assert(priorities_of($pdo, $ids) === [1, 2, 3, 4], 'already-last with gaps still compacts to 1..N');

$pdo = new Phase6Pdo();
$ids = seed_keys($pdo, 7, 3);
$otherIds = seed_keys($pdo, 8, 2);
run_deferred_cascade($pdo, 7, [[99999, false], [$ids[0], false], [null, false]]);
test_assert(priorities_of($pdo, $ids) === [3, 1, 2], 'missing/legacy ids ignored for ordering, real failure demoted');
test_assert(priorities_of($pdo, $otherIds) === [1, 2], 'other tenant priorities untouched');
test_assert($pdo->tables['ai_provider_keys'][$otherIds[0]]['status'] === 'active', 'other tenant status untouched');

$pdo = new Phase6Pdo();
$ids = seed_keys($pdo, 7, 3);
AiProviderClient::demoteFailedKeysToEnd($pdo, 7, []);
AiProviderClient::demoteFailedKeysToEnd($pdo, 7, [null, 0]);
test_assert(count($pdo->executions) === 0, 'empty failure list => no statement');

echo "=== Callers defer and flush exactly once per cascade ===\n";
$aiAssist = file_get_contents(dirname(__DIR__) . '/public/api/tools/ai-assist.php');
test_assert(substr_count($aiAssist, 'markKeyStatus($pdo, $kid, $userId, false') === 2, 'ai-assist has both failure sites');
test_assert(substr_count($aiAssist, ', true);') >= 2 && str_contains($aiAssist, "'AI description failed', true"), 'ai-assist failure marks defer demotion');
test_assert(substr_count($aiAssist, 'demoteFailedKeysToEnd($pdo, $userId, $failedKeyIds)') === 4, 'ai-assist flushes demotion on success and all-down in both modes');

$enhance = file_get_contents(dirname(__DIR__) . '/public/api/chat/enhance-prompt.php');
test_assert(str_contains($enhance, 'markKeyStatus($pdo, $keyId, $userId, false, $lastError, true)'), 'enhance-prompt failure mark defers demotion');
test_assert(substr_count($enhance, 'demoteFailedKeysToEnd($pdo, $userId, $failedKeyIds)') === 1, 'enhance-prompt flushes demotion once after the cascade');

echo "All phase6 PHP fallback coalescing tests passed.\n";
