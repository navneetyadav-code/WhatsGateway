<?php

declare(strict_types=1);

/**
 * Verify schema.sql and a migrated database define the same schema:
 * table set, per-table column names, and per-table indexes
 * (name + ordered columns + uniqueness).
 *
 *   DB_NAME=whatsgateway_test php scripts/migrate.php
 *   DB_NAME=whatsgateway_test php scripts/check-schema-sync.php
 *
 * schema_migrations is migration bookkeeping and is the only allowed
 * extra table in the migrated database. Exit 1 on any drift so CI
 * catches a migration that forgets schema.sql (or vice versa).
 * Phase 5: column/index comparison added after schema.sql was found
 * missing 33 columns / 10 indexes / 2 FKs vs the migrated schema while
 * the old table-set-only check stayed green.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
$schemaSql = (string) file_get_contents($root . '/schema.sql');

// Parse schema.sql CREATE TABLE blocks: columns + indexes per table.
$schemaColumns = [];
$schemaIndexes = [];
if (preg_match_all('/CREATE TABLE(?: IF NOT EXISTS)?\s+`([a-z0-9_]+)`\s*\((.*?)\)\s*ENGINE=/is', $schemaSql, $blocks, PREG_SET_ORDER)) {
    foreach ($blocks as $block) {
        $table = $block[1];
        $body = $block[2];
        $schemaColumns[$table] = [];
        $schemaIndexes[$table] = [];
        foreach (preg_split('/\R/', $body) ?: [] as $line) {
            $line = trim($line);
            if (preg_match('/^`([a-z0-9_]+)`\s+/i', $line, $m)) {
                $schemaColumns[$table][] = $m[1];
            } elseif (preg_match('/^PRIMARY KEY\s*\((.+)\)\s*,?$/i', $line, $m)) {
                $schemaIndexes[$table]['PRIMARY'] = [0, $m[1]];
            } elseif (preg_match('/^(UNIQUE\s+)?(?:KEY|INDEX)\s+`?([a-z0-9_]+)`?\s*\((.+)\)\s*,?$/i', $line, $m)) {
                $schemaIndexes[$table][$m[2]] = [trim((string) ($m[1] ?? '')) === '' ? 1 : 0, $m[3]];
            }
        }
        sort($schemaColumns[$table]);
        foreach ($schemaIndexes[$table] as $name => [$nonUnique, $cols]) {
            $cols = array_map(
                static fn (string $c): string => trim(str_replace('`', '', $c)),
                explode(',', $cols)
            );
            // Strip prefix lengths e.g. file_path(191) -> file_path; the
            // migrated side reports the bare column name.
            $cols = array_map(static fn (string $c): string => preg_replace('/(\(.*\))?\s+(DESC|ASC)$/i', '', preg_replace('/\(.*\)$/', '', $c) ?? $c) ?? $c, $cols);
            $schemaIndexes[$table][$name] = $nonUnique . ':' . implode(',', $cols);
        }
        ksort($schemaIndexes[$table]);
    }
}
$schemaTables = array_keys($schemaColumns);
sort($schemaTables);

require_once $root . '/src/bootstrap.php';
$pdo = Database::pdo();
$migratedTables = $pdo
    ->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = \'BASE TABLE\'')
    ->fetchAll(PDO::FETCH_COLUMN);
$migratedTables = array_values(array_diff(array_map('strval', $migratedTables), ['schema_migrations']));
sort($migratedTables);

$problems = [];
$missingFromDb = array_values(array_diff($schemaTables, $migratedTables));
$missingFromSchema = array_values(array_diff($migratedTables, $schemaTables));
if ($missingFromDb !== []) {
    $problems[] = 'In schema.sql but not migrated DB: ' . implode(', ', $missingFromDb);
}
if ($missingFromSchema !== []) {
    $problems[] = 'In migrated DB but not schema.sql: ' . implode(', ', $missingFromSchema);
}

// Migrated columns per table.
$dbColumns = [];
foreach ($pdo->query(
    'SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()'
)->fetchAll(PDO::FETCH_ASSOC) as $row) {
    if ($row['TABLE_NAME'] === 'schema_migrations') {
        continue;
    }
    $dbColumns[$row['TABLE_NAME']][] = $row['COLUMN_NAME'];
}
foreach ($dbColumns as &$cols) {
    sort($cols);
}
unset($cols);

// Migrated indexes per table: name -> "non_unique:col,col,..."
$dbIndexes = [];
foreach ($pdo->query(
    'SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, COLUMN_NAME, SEQ_IN_INDEX
     FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
     ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX'
)->fetchAll(PDO::FETCH_ASSOC) as $row) {
    if ($row['TABLE_NAME'] === 'schema_migrations') {
        continue;
    }
    $dbIndexes[$row['TABLE_NAME']][$row['INDEX_NAME']]['non_unique'] = (int) $row['NON_UNIQUE'];
    $dbIndexes[$row['TABLE_NAME']][$row['INDEX_NAME']]['cols'][] = $row['COLUMN_NAME'];
}
foreach ($dbIndexes as $table => $indexes) {
    foreach ($indexes as $name => $idx) {
        $dbIndexes[$table][$name] = $idx['non_unique'] . ':' . implode(',', $idx['cols']);
    }
    ksort($dbIndexes[$table]);
}

foreach (array_intersect($schemaTables, $migratedTables) as $table) {
    $colDiff = array_merge(
        array_diff($schemaColumns[$table], $dbColumns[$table] ?? []),
        array_diff($dbColumns[$table] ?? [], $schemaColumns[$table])
    );
    if ($colDiff !== []) {
        $problems[] = "Column drift in {$table}: schema.sql=[" . implode(',', $schemaColumns[$table])
            . '] migrated=[' . implode(',', $dbColumns[$table] ?? []) . ']';
    }
    $schemaIdx = $schemaIndexes[$table] ?? [];
    $dbIdx = $dbIndexes[$table] ?? [];
    if ($schemaIdx !== $dbIdx) {
        $problems[] = "Index drift in {$table}: schema.sql=" . json_encode($schemaIdx)
            . ' migrated=' . json_encode($dbIdx);
    }
}

printf("schema.sql tables: %d, migrated tables: %d (excluding schema_migrations)\n", count($schemaTables), count($migratedTables));
if ($problems !== []) {
    foreach ($problems as $problem) {
        fwrite(STDERR, $problem . "\n");
    }
    exit(1);
}
echo "check-schema-sync: tables, columns and indexes match\n";
