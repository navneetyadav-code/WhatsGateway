<?php

declare(strict_types=1);

/**
 * Verify schema.sql and a migrated database define the same table set.
 *
 *   DB_NAME=whatsgateway_test php scripts/migrate.php
 *   DB_NAME=whatsgateway_test php scripts/check-schema-sync.php
 *
 * schema_migrations is migration bookkeeping and is the only allowed
 * extra table in the migrated database. Exit 1 on any drift so CI
 * catches a migration that forgets schema.sql (or vice versa).
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
$schemaSql = (string) file_get_contents($root . '/schema.sql');
preg_match_all('/CREATE TABLE(?: IF NOT EXISTS)?\s+`([a-z0-9_]+)`/i', $schemaSql, $matches);
$schemaTables = array_values(array_unique($matches[1]));
sort($schemaTables);

require_once $root . '/src/bootstrap.php';
$pdo = Database::pdo();
$migratedTables = $pdo
    ->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = \'BASE TABLE\'')
    ->fetchAll(PDO::FETCH_COLUMN);
$migratedTables = array_values(array_diff(array_map('strval', $migratedTables), ['schema_migrations']));
sort($migratedTables);

$missingFromDb = array_values(array_diff($schemaTables, $migratedTables));
$missingFromSchema = array_values(array_diff($migratedTables, $schemaTables));

printf("schema.sql tables: %d, migrated tables: %d (excluding schema_migrations)\n", count($schemaTables), count($migratedTables));
if ($missingFromDb !== []) {
    fwrite(STDERR, 'In schema.sql but not migrated DB: ' . implode(', ', $missingFromDb) . "\n");
}
if ($missingFromSchema !== []) {
    fwrite(STDERR, 'In migrated DB but not schema.sql: ' . implode(', ', $missingFromSchema) . "\n");
}
if ($missingFromDb !== [] || $missingFromSchema !== []) {
    exit(1);
}
echo "check-schema-sync: table sets match\n";
