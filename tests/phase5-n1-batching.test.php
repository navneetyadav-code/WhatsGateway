<?php

declare(strict_types=1);

/**
 * Phase 5 N+1 batching tests (PHP sites).
 *
 * Exercises ToolsPackageService::commitImportedTools() (preload IN-map,
 * multi-row inserts, CASE-batched updates), the shared
 * ApiHelper::updateOwnedPrioritiesBatched() CASE helper behind the
 * save-ai-key / normalize / drag-reorder priority writes, and
 * AiProviderClient::markKeyStatus() demote-on-failure against a recording
 * in-memory fake PDO, so no database is needed: statement counts, chunk
 * boundaries, priority order, tenant/mode isolation, duplicate slugs and
 * transactional rollback are asserted directly.
 */

function test_assert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    echo "PASS: {$message}\n";
}

// Offline stubs for dependencies of the units under test.
function assert_valid_tool_agent_mode(string $mode): string { return $mode; }
function resolve_user_active_agent_mode(int $userId, ?PDO $pdo = null): string { return 'personal'; }
function is_tool_definition_allowed_for_mode(string $c, array $e, string $s, string $m): bool { return true; }
function encrypt_execution_config_secrets(array $config, ?array $existing = null): array
{
    if ($existing !== null && isset($existing['kept_secret'])) {
        $config['kept_secret'] = $existing['kept_secret'];
    }
    return $config;
}
class Phase5JsonExit extends Exception
{
    public function __construct(public array $payload, public int $status = 200)
    {
        parent::__construct('json_response');
    }
}
function json_response(array $payload, int $status = 200): never
{
    throw new Phase5JsonExit($payload, $status);
}

require_once dirname(__DIR__) . '/src/lib/Database.php';
require_once dirname(__DIR__) . '/src/lib/ApiHelper.php';
require_once dirname(__DIR__) . '/src/lib/AiProviderClient.php';
require_once dirname(__DIR__) . '/src/lib/ToolsPackageService.php';

class FakePhase5Statement extends PDOStatement
{
    private array $resultRows = [];

    public function __construct(private FakePhase5Pdo $fake, private string $sql)
    {
    }

    public function execute(?array $params = null): bool
    {
        $params = array_values($params ?? []);
        $this->fake->executions[] = ['sql' => $this->sql, 'params' => $params];
        $this->resultRows = $this->fake->runStatement($this->sql, $params);
        return true;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        if ($mode === PDO::FETCH_COLUMN) {
            return array_map(static fn(array $row) => array_values($row)[0], $this->resultRows);
        }
        return $this->resultRows;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->resultRows[0] ?? false;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return isset($this->resultRows[0]) ? array_values($this->resultRows[0])[$column] : false;
    }
}

class FakePhase5Pdo extends PDO
{
    /** @var array<int, array{sql: string, params: array}> */
    public array $executions = [];
    /** @var array<string, array<int, array>> table => id => row */
    public array $tables = ['ai_provider_keys' => [], 'user_smtp_credentials' => [], 'ai_custom_tools' => []];
    private array $snapshot = [];
    private int $nextId = 1;

    public function __construct()
    {
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new FakePhase5Statement($this, $query);
    }

    public function beginTransaction(): bool
    {
        $this->snapshot = $this->tables;
        return true;
    }

    public function commit(): bool
    {
        $this->snapshot = [];
        return true;
    }

    public function rollBack(): bool
    {
        if ($this->snapshot !== []) {
            $this->tables = $this->snapshot;
            $this->snapshot = [];
        }
        return true;
    }

    public function inTransaction(): bool
    {
        return $this->snapshot !== [];
    }

    public function seed(string $table, array $row): int
    {
        $row['id'] = $this->nextId++;
        $this->tables[$table][$row['id']] = $row;
        return $row['id'];
    }

    public function countMatching(string $needle): int
    {
        return count(array_filter($this->executions, static fn(array $e) => str_contains($e['sql'], $needle)));
    }

    /** @return array<int, array> result rows */
    public function runStatement(string $sql, array $params): array
    {
        $q = preg_replace('/\s+/', ' ', trim($sql));

        // Tools preload: SELECT id, tool_slug, execution_config ... IN (...)
        if (str_starts_with($q, 'SELECT id, tool_slug, execution_config FROM ai_custom_tools')) {
            [$userId, $mode] = [$params[0], $params[1]];
            $slugs = array_slice($params, 2);
            $rows = [];
            foreach ($this->tables['ai_custom_tools'] as $row) {
                if ($row['user_id'] === $userId && $row['agent_mode'] === $mode && in_array($row['tool_slug'], $slugs, true)) {
                    $rows[] = ['id' => $row['id'], 'tool_slug' => $row['tool_slug'], 'execution_config' => $row['execution_config']];
                }
            }
            return $rows;
        }

        // Tools multi-row insert (10 params per row)
        if (str_starts_with($q, 'INSERT INTO ai_custom_tools')) {
            for ($i = 0; $i < count($params); $i += 10) {
                [$userId, $mode, $slug, $name, $category, $desc, $paramJson, $execJson, $rolesJson, $isActive] = array_slice($params, $i, 10);
                if ($name === 'BAD') {
                    throw new PDOException('Simulated bad tool row');
                }
                foreach ($this->tables['ai_custom_tools'] as $row) {
                    if ($row['user_id'] === $userId && $row['agent_mode'] === $mode && $row['tool_slug'] === $slug) {
                        throw new PDOException('Duplicate entry for uniq_user_mode_tool');
                    }
                }
                $this->seed('ai_custom_tools', [
                    'user_id' => $userId, 'agent_mode' => $mode, 'tool_slug' => $slug,
                    'display_name' => $name, 'category' => $category, 'description' => $desc,
                    'parameters_schema' => $paramJson, 'execution_config' => $execJson,
                    'rbac_roles' => $rolesJson, 'is_active' => $isActive,
                ]);
            }
            return [];
        }

        // Tools CASE-batched update
        if (str_starts_with($q, 'UPDATE ai_custom_tools SET')) {
            preg_match_all('/(\w+) = CASE id/', $q, $m);
            $columns = $m[1];
            $rowCount = intdiv(count($params) - 2, count($columns) * 2 + 1);
            $userId = $params[count($columns) * $rowCount * 2];
            $mode = $params[count($columns) * $rowCount * 2 + 1];
            $ids = array_slice($params, count($columns) * $rowCount * 2 + 2);
            foreach ($columns as $colIdx => $column) {
                for ($r = 0; $r < $rowCount; $r++) {
                    $id = $params[($colIdx * $rowCount + $r) * 2];
                    $value = $params[($colIdx * $rowCount + $r) * 2 + 1];
                    if (isset($this->tables['ai_custom_tools'][$id])
                        && $this->tables['ai_custom_tools'][$id]['user_id'] === $userId
                        && $this->tables['ai_custom_tools'][$id]['agent_mode'] === $mode
                        && in_array($id, $ids, true)) {
                        $this->tables['ai_custom_tools'][$id][$column] = $value;
                    }
                }
            }
            return [];
        }

        // Priority CASE update for credential tables
        if (preg_match('/^UPDATE `(ai_provider_keys|user_smtp_credentials)` SET priority = CASE id/', $q, $m)) {
            $table = $m[1];
            $rowCount = intdiv(count($params) - 1, 3);
            $userId = $params[$rowCount * 2];
            $ids = array_slice($params, $rowCount * 2 + 1);
            for ($r = 0; $r < $rowCount; $r++) {
                $id = $params[$r * 2];
                $priority = $params[$r * 2 + 1];
                if (isset($this->tables[$table][$id])
                    && $this->tables[$table][$id]['user_id'] === $userId
                    && in_array($id, $ids, true)) {
                    $this->tables[$table][$id]['priority'] = $priority;
                }
            }
            return [];
        }

        // markKeyStatus status updates
        if (str_starts_with($q, 'UPDATE ai_provider_keys SET status = "active"')) {
            [$keyId, $userId] = $params;
            if (isset($this->tables['ai_provider_keys'][$keyId]) && $this->tables['ai_provider_keys'][$keyId]['user_id'] === $userId) {
                $this->tables['ai_provider_keys'][$keyId]['status'] = 'active';
                $this->tables['ai_provider_keys'][$keyId]['fail_count'] = 0;
            }
            return [];
        }
        if (str_starts_with($q, 'UPDATE ai_provider_keys SET status = "error"')) {
            [$error, $keyId, $userId] = $params;
            if (isset($this->tables['ai_provider_keys'][$keyId]) && $this->tables['ai_provider_keys'][$keyId]['user_id'] === $userId) {
                $this->tables['ai_provider_keys'][$keyId]['status'] = 'error';
                $this->tables['ai_provider_keys'][$keyId]['fail_count']++;
            }
            return [];
        }

        // Ordered id/priority reads for credential tables
        if (preg_match('/^SELECT (id|id, priority) FROM `?(ai_provider_keys|user_smtp_credentials)`? WHERE user_id = \?/', $q, $m)) {
            $table = $m[2];
            $rows = array_values(array_filter($this->tables[$table], static fn(array $r) => $r['user_id'] === $params[0]));
            usort($rows, static fn(array $a, array $b) => [$a['priority'], $a['id']] <=> [$b['priority'], $b['id']]);
            return array_map(static fn(array $r) => ['id' => $r['id'], 'priority' => $r['priority']], $rows);
        }

        throw new PDOException("Unhandled fake SQL: {$q}");
    }
}

function use_fake_pdo(FakePhase5Pdo $pdo): void
{
    $ref = new ReflectionProperty(Database::class, 'pdo');
    $ref->setAccessible(true);
    $ref->setValue(null, $pdo);
}

function tool_payload(string $slug, string $name, array $extra = []): array
{
    return array_merge([
        'tool_slug' => $slug, 'display_name' => $name, 'category' => 'rest_api',
        'description' => 'd', 'parameters_schema' => [],
        'execution_config' => ['url' => 'https://api.example.com/x'],
        'rbac_roles' => ['guest'], 'is_active' => 1,
    ], $extra);
}

function seed_tool(FakePhase5Pdo $pdo, int $userId, string $mode, string $slug, string $name = 'Old'): int
{
    return $pdo->seed('ai_custom_tools', [
        'user_id' => $userId, 'agent_mode' => $mode, 'tool_slug' => $slug, 'display_name' => $name,
        'category' => 'rest_api', 'description' => 'old', 'parameters_schema' => '{}',
        'execution_config' => '{"kept_secret":"s3cr3t"}', 'rbac_roles' => '[]', 'is_active' => 1,
    ]);
}

function seed_keys(FakePhase5Pdo $pdo, int $userId, int $count, string $table = 'ai_provider_keys', int $priorityStep = 1): array
{
    $ids = [];
    for ($i = 1; $i <= $count; $i++) {
        $ids[] = $pdo->seed($table, ['user_id' => $userId, 'priority' => $i * $priorityStep, 'status' => 'active', 'fail_count' => 0]);
    }
    return $ids;
}

function priorities_of(FakePhase5Pdo $pdo, string $table, array $ids): array
{
    return array_map(static fn(int $id) => $pdo->tables[$table][$id]['priority'], $ids);
}

echo "=== Sites 5-7: tools package commit batching ===\n";
$pdo = new FakePhase5Pdo();
use_fake_pdo($pdo);
for ($i = 0; $i < 25; $i++) {
    seed_tool($pdo, 7, 'personal', "tool_$i");
}
$tools = [];
for ($i = 0; $i < 50; $i++) {
    $tools[] = tool_payload("tool_$i", "Tool $i");
}
$result = ToolsPackageService::commitImportedTools(7, $tools, true, 'personal');
test_assert($result === ['ok' => true, 'imported_count' => 50, 'new_count' => 25, 'updated_count' => 25], '50 tools: counts 25 new + 25 updated');
test_assert(count($pdo->executions) === 3, '50 tools => 1 preload SELECT + 1 INSERT + 1 UPDATE (was 100 statements)');
test_assert(count($pdo->tables['ai_custom_tools']) === 50, '50 tool rows stored');
$updatedRow = array_values(array_filter($pdo->tables['ai_custom_tools'], static fn(array $r) => $r['tool_slug'] === 'tool_0'))[0];
test_assert($updatedRow['display_name'] === 'Tool 0', 'existing tool updated in place');
test_assert(str_contains($updatedRow['execution_config'], 'kept_secret'), 'existing execution secret preserved through batched update');

$pdo = new FakePhase5Pdo();
use_fake_pdo($pdo);
$result = ToolsPackageService::commitImportedTools(7, [], true, 'personal');
test_assert($result['imported_count'] === 0 && count($pdo->executions) === 0, 'empty package => no statements');

$pdo = new FakePhase5Pdo();
use_fake_pdo($pdo);
$many = [];
for ($i = 0; $i < 101; $i++) {
    $many[] = tool_payload("bulk_$i", "Bulk $i");
}
ToolsPackageService::commitImportedTools(7, $many, true, 'personal');
test_assert($pdo->countMatching('SELECT id, tool_slug') === 2, '101 slugs => 2 preload chunks');
test_assert($pdo->countMatching('INSERT INTO ai_custom_tools') === 3, '101 inserts => 3 chunks of <=50');
foreach ($pdo->executions as $e) {
    test_assert(substr_count($e['sql'], '?') === count($e['params']), 'placeholder count matches bound parameters');
}

echo "=== Sites 5-7: duplicates, overwrite flag, tenant/mode isolation ===\n";
$pdo = new FakePhase5Pdo();
use_fake_pdo($pdo);
$result = ToolsPackageService::commitImportedTools(7, [
    tool_payload('dup_tool', 'First'),
    tool_payload('other_tool', 'Other'),
    tool_payload('dup_tool', 'Last'),
], true, 'personal');
test_assert($result === ['ok' => true, 'imported_count' => 3, 'new_count' => 2, 'updated_count' => 1], 'duplicate new slug counts as new + update, as the old loop did');
$dupRows = array_values(array_filter($pdo->tables['ai_custom_tools'], static fn(array $r) => $r['tool_slug'] === 'dup_tool'));
test_assert(count($dupRows) === 1 && $dupRows[0]['display_name'] === 'Last', 'duplicate new slug merges last-wins into one row');

$pdo = new FakePhase5Pdo();
use_fake_pdo($pdo);
seed_tool($pdo, 7, 'personal', 'keep_tool', 'Keep Me');
seed_tool($pdo, 8, 'personal', 'shared_slug', 'Other Tenant');
seed_tool($pdo, 7, 'support', 'mode_slug', 'Other Mode');
$result = ToolsPackageService::commitImportedTools(7, [
    tool_payload('keep_tool', 'Overwrite Attempt'),
    tool_payload('shared_slug', 'Mine'),
    tool_payload('mode_slug', 'Mine Personal'),
], false, 'personal');
test_assert($result['updated_count'] === 0 && $result['new_count'] === 2, 'overwrite=false skips existing, inserts tenant/mode-scoped slugs as new');
$bySlugUser = [];
foreach ($pdo->tables['ai_custom_tools'] as $row) {
    $bySlugUser[$row['user_id'] . ':' . $row['agent_mode'] . ':' . $row['tool_slug']] = $row['display_name'];
}
test_assert($bySlugUser['7:personal:keep_tool'] === 'Keep Me', 'overwrite=false leaves existing tool unchanged');
test_assert($bySlugUser['8:personal:shared_slug'] === 'Other Tenant', 'other tenant row untouched');
test_assert($bySlugUser['7:support:mode_slug'] === 'Other Mode', 'other agent-mode row untouched');
test_assert($bySlugUser['7:personal:shared_slug'] === 'Mine', 'own row inserted for shared slug');

echo "=== Sites 5-7: partial failure rolls the whole import back ===\n";
$pdo = new FakePhase5Pdo();
use_fake_pdo($pdo);
$existingId = seed_tool($pdo, 7, 'personal', 'tool_a', 'Before');
try {
    ToolsPackageService::commitImportedTools(7, [
        tool_payload('tool_a', 'After'),
        tool_payload('tool_b', 'BAD'),
    ], true, 'personal');
    test_assert(false, 'bad tool row must throw');
} catch (RuntimeException $e) {
    test_assert(str_contains($e->getMessage(), 'Failed to save imported tools'), 'failure wrapped as before');
}
test_assert($pdo->tables['ai_custom_tools'][$existingId]['display_name'] === 'Before', 'update rolled back on failure');
test_assert(count($pdo->tables['ai_custom_tools']) === 1, 'no partial inserts survive rollback');

echo "=== Sites 8/10/11: shared CASE priority helper ===\n";
$pdo = new FakePhase5Pdo();
$ids = seed_keys($pdo, 7, 10);
$otherIds = seed_keys($pdo, 8, 3);
$pos = ApiHelper::normalizeOwnedPriorities($pdo, 'ai_provider_keys', 7, $ids[9], 1);
test_assert($pos === 1, 'normalize returns pinned position');
test_assert(count($pdo->executions) === 2, 'normalize 10 keys => 1 SELECT + 1 CASE UPDATE (was 11)');
test_assert(priorities_of($pdo, 'ai_provider_keys', $ids) === [2, 3, 4, 5, 6, 7, 8, 9, 10, 1], 'normalize priority order identical to per-row loop');
test_assert(priorities_of($pdo, 'ai_provider_keys', $otherIds) === [1, 2, 3], 'other tenant priorities untouched');

$pdo = new FakePhase5Pdo();
use_fake_pdo($pdo);
$ids = seed_keys($pdo, 7, 10);
try {
    ApiHelper::reorderOwnedPriorities('ai_provider_keys', 7, array_reverse($ids), 'AI key');
    test_assert(false, 'reorder must end via json_response');
} catch (Phase5JsonExit $e) {
    // Real json_response() exits; the stub exception is caught by the
    // method's own catch block, so assert DB state/counts, not payload.
    test_assert(true, 'reorder ends via json_response');
}
test_assert(count($pdo->executions) === 2, 'reorder 10 records => 1 SELECT + 1 CASE UPDATE (was 11)');
test_assert(priorities_of($pdo, 'ai_provider_keys', $ids) === [10, 9, 8, 7, 6, 5, 4, 3, 2, 1], 'reorder priorities reversed exactly');

$pdo = new FakePhase5Pdo();
$ids = seed_keys($pdo, 7, 250, 'user_smtp_credentials');
ApiHelper::updateOwnedPrioritiesBatched($pdo, 'user_smtp_credentials', 7, array_reverse($ids));
test_assert(count($pdo->executions) === 3, '250 records => 3 CASE chunks of <=100');
test_assert(priorities_of($pdo, 'user_smtp_credentials', $ids) === array_reverse(range(1, 250)), 'chunked priorities exact across boundaries');
foreach ($pdo->executions as $e) {
    test_assert(count($e['params']) <= 301, 'CASE chunk params bounded');
    test_assert(substr_count($e['sql'], '?') === count($e['params']), 'CASE placeholder count matches params');
}

$pdo = new FakePhase5Pdo();
ApiHelper::updateOwnedPrioritiesBatched($pdo, 'ai_provider_keys', 7, []);
test_assert(count($pdo->executions) === 0, 'empty priority list => no statement');
$ids = seed_keys($pdo, 7, 3);
ApiHelper::updateOwnedPrioritiesBatched($pdo, 'ai_provider_keys', 7, [$ids[2], $ids[2], $ids[0]]);
test_assert(priorities_of($pdo, 'ai_provider_keys', $ids) === [2, 2, 1], 'duplicate ids keep first position; unlisted record untouched');
try {
    ApiHelper::updateOwnedPrioritiesBatched($pdo, 'users', 7, $ids);
    test_assert(false, 'non-allowlisted table must throw');
} catch (InvalidArgumentException) {
    test_assert(true, 'non-allowlisted table rejected');
}

echo "=== Site 8: save-ai-key delegates to the shared helper ===\n";
$saveAiKey = file_get_contents(dirname(__DIR__) . '/public/api/credentials/save-ai-key.php');
test_assert(str_contains($saveAiKey, "ApiHelper::updateOwnedPrioritiesBatched(\$pdo, 'ai_provider_keys', \$userId, \$otherIds)"), 'save-ai-key normalize uses CASE batch helper');
test_assert(!str_contains($saveAiKey, 'SET priority = ? WHERE id = ?'), 'save-ai-key per-row priority UPDATE removed');

echo "=== Site 9: demote-on-failure ===\n";
$pdo = new FakePhase5Pdo();
$ids = seed_keys($pdo, 7, 10);
AiProviderClient::markKeyStatus($pdo, $ids[0], 7, false, 'boom');
test_assert(count($pdo->executions) === 3, 'demote 10 keys => status UPDATE + SELECT + 1 CASE UPDATE (was 12)');
test_assert(priorities_of($pdo, 'ai_provider_keys', $ids) === [10, 1, 2, 3, 4, 5, 6, 7, 8, 9], 'failed key demoted to last, rest compacted in order');
test_assert($pdo->tables['ai_provider_keys'][$ids[0]]['status'] === 'error', 'failed key marked error');

$pdo = new FakePhase5Pdo();
$ids = seed_keys($pdo, 7, 10);
AiProviderClient::markKeyStatus($pdo, $ids[9], 7, false, 'boom');
test_assert(count($pdo->executions) === 2, 'already-last compact key => no renumber statement');
test_assert(priorities_of($pdo, 'ai_provider_keys', $ids) === range(1, 10), 'already-last priorities unchanged');

$pdo = new FakePhase5Pdo();
$ids = seed_keys($pdo, 7, 4, 'ai_provider_keys', 10); // priorities 10,20,30,40
AiProviderClient::markKeyStatus($pdo, $ids[3], 7, false, 'boom');
test_assert(priorities_of($pdo, 'ai_provider_keys', $ids) === [1, 2, 3, 4], 'already-last with gaps still compacts to 1..N');

$pdo = new FakePhase5Pdo();
$ids = seed_keys($pdo, 7, 3);
$pdo->tables['ai_provider_keys'][$ids[0]]['fail_count'] = 5;
AiProviderClient::markKeyStatus($pdo, $ids[0], 7, true);
test_assert(count($pdo->executions) === 1, 'success path stays a single UPDATE');
test_assert($pdo->tables['ai_provider_keys'][$ids[0]]['fail_count'] === 0, 'success resets fail_count');
test_assert(priorities_of($pdo, 'ai_provider_keys', $ids) === [1, 2, 3], 'success does not renumber');

echo "All phase5 PHP batching tests passed.\n";
