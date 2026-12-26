<?php
declare(strict_types=1);
/**
 * Phase 5 schema-drift guards (offline).
 * schema.sql is generated from a migrated DB; CI's db-integration job
 * runs scripts/check-schema-sync.php for the full table/column/index
 * comparison. These assertions pin the install paths that previously
 * drifted: migrate.php must see unquoted identifiers (045
 * bot_activity_logs), setup.php must apply every migration, CloudPanel
 * must run migrate.php, and the legacy prod schema must stay deprecated.
 */
$root = dirname(__DIR__);
$fail = 0;
function check(bool $ok, string $msg): void { global $fail; echo ($ok ? "ok - " : "FAIL - ") . $msg . "\n"; if (!$ok) $fail++; }

$schema = (string) file_get_contents($root . '/schema.sql');
preg_match_all('/CREATE TABLE IF NOT EXISTS `([a-z0-9_]+)`/', $schema, $m);
check(count(array_unique($m[1])) === 52, 'schema.sql defines exactly 52 tables');
check(in_array('bot_activity_logs', $m[1], true), 'schema.sql includes bot_activity_logs');
foreach (['workspace_mode', 'lease_epoch', 'recipient_jid', 'profile_picture', 'avatar_data', 'onboarding_completed'] as $col) {
    check(str_contains($schema, "`{$col}`"), "schema.sql has previously-missing column {$col}");
}
check(str_contains($schema, 'GENERATED from a fully migrated'), 'schema.sql carries regeneration header');

$migrate = (string) file_get_contents($root . '/scripts/migrate.php');
check(str_contains($migrate, 'CREATE TABLE IF NOT EXISTS `?([a-z0-9_]+)`?'), 'migrate.php parses unquoted CREATE TABLE (045)');
check(str_contains($migrate, '(?:KEY|INDEX)'), 'migrate.php parses unquoted INDEX definitions (045)');

$sync = (string) file_get_contents($root . '/scripts/check-schema-sync.php');
check(str_contains($sync, 'Column drift') && str_contains($sync, 'Index drift'), 'check-schema-sync compares columns and indexes, not just tables');

$setup = (string) file_get_contents($root . '/setup.php');
check(str_contains($setup, "glob(__DIR__ . '/migrations/*.sql')"), 'setup.php applies every migration');
check(!str_contains($setup, "migrations/001_initial_schema.sql"), 'setup.php no longer stops at migration 001');

$cloud = (string) file_get_contents($root . '/scripts/setup-cloudpanel.sh');
check(str_contains($cloud, 'scripts/migrate.php'), 'CloudPanel installer runs migrate.php');
check(str_contains($cloud, 'Database migrations failed; aborting install'), 'CloudPanel installer fails loudly on migration failure');

$prod = (string) file_get_contents($root . '/prod/schema_production.sql');
check(str_contains($prod, 'DEPRECATED') && str_contains($prod, 'DO NOT USE'), 'legacy prod schema is marked deprecated');
$instructions = (string) file_get_contents($root . '/prod/INSTRUCTIONS.md');
check(str_contains($instructions, 'Do NOT use') && str_contains($instructions, '44 application tables'), 'prod instructions point at schema.sql + migrate.php');

exit($fail > 0 ? 1 : 0);
