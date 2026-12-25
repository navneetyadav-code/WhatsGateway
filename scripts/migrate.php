<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/src/bootstrap.php';

function migrationSafeError(Throwable $error): string
{
    $message = $error->getMessage();
    foreach (['DB_PASSWORD', 'WORKER_TOKEN', 'SYSTEM_API_SECRET', 'SMTP_PASS'] as $key) {
        $secret = getenv($key);
        if (is_string($secret) && $secret !== '') {
            $message = str_replace($secret, '[redacted]', $message);
        }
    }
    return preg_replace('/(password|passwd|token|secret)=([^\s;]+)/i', '$1=[redacted]', $message) ?? 'Database migration failed.';
}

function migrationRun(): void
{
    $pdo = null;
    $maxAttempts = 15;
    $attempt = 0;
    while ($attempt < $maxAttempts) {
        $attempt++;
        try {
            $pdo = Database::pdo();
            break;
        } catch (Throwable $e) {
            if ($attempt >= $maxAttempts) {
                throw $e;
            }
            fwrite(STDOUT, "[database-init] Database connection attempt {$attempt}/{$maxAttempts} waiting for readiness...\n");
            sleep(2);
        }
    }
    $database = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    if ($database === '') {
        throw new RuntimeException('Database initialization refused: no database selected.');
    }

    $lockStmt = $pdo->query("SELECT GET_LOCK('whatsgateway_migrations', 30)");
    $lockAcquired = (int) ($lockStmt ? $lockStmt->fetchColumn() : 0) === 1;
    if (!$lockAcquired) {
        throw new RuntimeException('Could not acquire migration advisory lock within 30 seconds.');
    }

    try {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS `schema_migrations` (' .
            '`version` varchar(120) NOT NULL, `checksum` varchar(64) NULL DEFAULT NULL, `applied_at` timestamp NOT NULL DEFAULT current_timestamp(), ' .
            'PRIMARY KEY (`version`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        try {
            $pdo->exec('ALTER TABLE `schema_migrations` ADD COLUMN `checksum` varchar(64) NULL DEFAULT NULL');
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1060) {
                throw $e;
            }
        }

        $appliedStmt = $pdo->query('SELECT `version`, `checksum` FROM `schema_migrations`');
        $appliedRows = $appliedStmt ? $appliedStmt->fetchAll(PDO::FETCH_ASSOC) : [];
        $appliedSet = [];
        foreach ($appliedRows as $ar) {
            $appliedSet[(string) $ar['version']] = $ar['checksum'] ?? null;
        }

        $migrationFiles = glob(dirname(__DIR__) . '/migrations/*.sql');
        sort($migrationFiles);
        $tableDefinitions = [];
        $droppedColumns = [];
        $droppedIndexes = [];

        foreach ($migrationFiles as $migrationPath) {
            $version = basename($migrationPath, '.sql');
            $isAlreadyApplied = array_key_exists($version, $appliedSet);
            $rawSql = file_get_contents($migrationPath);
            if ($rawSql === false) {
                throw new RuntimeException("Could not read {$migrationPath}.");
            }
            $checksum = hash('sha256', str_replace(["\r\n", "\r"], "\n", $rawSql));
            if ($isAlreadyApplied && !empty($appliedSet[$version]) && !hash_equals((string) $appliedSet[$version], $checksum)) {
                error_log("[Migrate] Checksum drift detected for migration {$version}");
            }
            $sql = $rawSql;

            $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? $sql;
            $statements = preg_split('/;\s*(?:\R|$)/', $sql, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            foreach ($statements as $statement) {
                $statement = trim($statement);
                if ($statement === '') {
                    continue;
                }
                if (preg_match('/^CREATE TABLE IF NOT EXISTS `?([a-z0-9_]+)`?/i', $statement, $matches)) {
                    $tableDefinitions[$matches[1]] = $statement;
                }
                if (preg_match('/^DROP TABLE IF EXISTS `?([a-z0-9_]+)`?/i', $statement, $matches)) {
                    unset($tableDefinitions[$matches[1]]);
                }
                // Columns/indexes dropped by a later migration must not be
                // resurrected by the ensure-columns/indexes pass below, even
                // when an earlier CREATE TABLE definition still lists them.
                // Matches plain ALTERs and guarded prepared-statement drops.
                if (preg_match_all('/ALTER TABLE `?([a-z0-9_]+)`?\s+DROP (COLUMN|INDEX) `?([a-z0-9_]+)`?/i', $statement, $drops, PREG_SET_ORDER)) {
                    foreach ($drops as $drop) {
                        if (strtoupper($drop[2]) === 'COLUMN') {
                            $droppedColumns[$drop[1]][$drop[3]] = true;
                        } else {
                            $droppedIndexes[$drop[1]][$drop[3]] = true;
                        }
                    }
                }
                if (!$isAlreadyApplied) {
                    try {
                        $pdo->exec($statement);
                    } catch (PDOException $e) {
                        $code = (int) ($e->errorInfo[1] ?? 0);
                        // Ignore duplicate table (1050), duplicate column (1060),
                        // duplicate key (1061), drop of an already-dropped
                        // index/column on rerun (1091)
                        if (!in_array($code, [1050, 1060, 1061, 1091], true)) {
                            throw $e;
                        }
                    }
                }
            }
            if (!$isAlreadyApplied) {
                $pdo->prepare('INSERT IGNORE INTO schema_migrations (version, checksum) VALUES (?, ?)')->execute([$version, $checksum]);
            } elseif (empty($appliedSet[$version])) {
                $pdo->prepare('UPDATE schema_migrations SET checksum = ? WHERE version = ? AND checksum IS NULL')->execute([$checksum, $version]);
            }
        }

        foreach ($tableDefinitions as $table => $definition) {
            migrationEnsureColumns($pdo, $table, $definition, $droppedColumns[$table] ?? []);
            migrationEnsureIndexes($pdo, $table, $definition, $droppedIndexes[$table] ?? [], $droppedColumns[$table] ?? []);
            migrationEnsureForeignKeys($pdo, $table, $definition);
        }

        $requiredTables = array_keys($tableDefinitions);
        $placeholders = implode(',', array_fill(0, count($requiredTables), '?'));
        $query = $pdo->prepare(
            'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() ' .
            "AND table_name IN ({$placeholders})"
        );
        $query->execute($requiredTables);
        $existing = $query->fetchAll(PDO::FETCH_COLUMN);
        $missing = array_values(array_diff($requiredTables, $existing));
        if ($missing !== []) {
            throw new RuntimeException('Required database tables are missing: ' . implode(', ', $missing));
        }

        if (function_exists('backfill_encrypt_legacy_secrets')) {
            $backfillCounts = backfill_encrypt_legacy_secrets($pdo);
            if (array_sum($backfillCounts) > 0) {
                fwrite(
                    STDOUT,
                    sprintf(
                        "[database-init] Encrypted legacy plaintext secrets — ai_agent_settings: %d, ai_custom_tools: %d, webhooks: %d\n",
                        $backfillCounts['ai_agent_settings'],
                        $backfillCounts['ai_custom_tools'],
                        $backfillCounts['webhooks']
                    )
                );
            }
        }

        fwrite(STDOUT, 'Database schema is ready: ' . count($requiredTables) . ' application tables in ' . $database . '.' . PHP_EOL);
    } finally {
        try {
            $pdo->query("SELECT RELEASE_LOCK('whatsgateway_migrations')");
        } catch (Throwable) {
            // Best-effort lock release
        }
    }
}

function migrationEnsureIndexes(PDO $pdo, string $table, string $definition, array $droppedIndexes = [], array $droppedColumns = []): void
{
    $indexes = [];
    if (preg_match('/^\s*PRIMARY\s+KEY\s*\(([^)]+)\)/mi', $definition, $primary)) {
        $indexes[] = ['kind' => 'PRIMARY', 'name' => 'PRIMARY', 'columns' => $primary[1]];
    }
    preg_match_all('/^\s*(UNIQUE\s+)?(?:KEY|INDEX)\s+`?([a-z0-9_]+)`?\s*\(([^)]+)\)/mi', $definition, $declared, PREG_SET_ORDER);
    foreach ($declared as $index) {
        $indexes[] = [
            'kind' => trim((string) ($index[1] ?? '')) === '' ? 'INDEX' : 'UNIQUE',
            'name' => $index[2],
            'columns' => $index[3],
        ];
    }
    $statement = $pdo->query('SHOW INDEX FROM `' . $table . '`');
    $present = [];
    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $index) {
        $present[(string) $index['Key_name']] = true;
    }

    foreach ($indexes as $index) {
        $kind = $index['kind'];
        $unique = $kind === 'UNIQUE' || $kind === 'PRIMARY';
        $name = $index['name'];
        if (isset($present[$name])) {
            continue;
        }
        if (isset($droppedIndexes[$name])) {
            continue;
        }
        $indexColumns = array_map(
            static fn (string $column): string => trim(str_replace('`', '', $column)),
            explode(',', $index['columns'])
        );
        if (array_intersect($indexColumns, array_keys($droppedColumns)) !== []) {
            continue;
        }
        $indexKind = $kind === 'PRIMARY' ? 'PRIMARY KEY' : ($unique ? 'UNIQUE INDEX' : 'INDEX');
        $quotedName = $kind === 'PRIMARY' ? '' : ' `' . $name . '`';
        try {
            $pdo->exec('ALTER TABLE `' . $table . '` ADD ' . $indexKind . $quotedName . ' (' . $index['columns'] . ')');
            $present[$name] = true;
        } catch (PDOException $e) {
            $code = (int) ($e->errorInfo[1] ?? 0);
            if (!in_array($code, [1060, 1061], true)) {
                throw $e;
            }
        }
    }
}

function migrationEnsureForeignKeys(PDO $pdo, string $table, string $definition): void
{
    preg_match_all(
        '/CONSTRAINT `([^`]+)` FOREIGN KEY \(([^)]+)\) REFERENCES `([^`]+)` \(([^)]+)\)(?: ON DELETE ([A-Z ]+))?/i',
        $definition,
        $constraints,
        PREG_SET_ORDER
    );
    foreach ($constraints as $constraint) {
        $localColumn = trim(str_replace('`', '', $constraint[2]));
        $referencedColumn = trim(str_replace('`', '', $constraint[4]));
        $check = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE ' .
            'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? ' .
            'AND REFERENCED_TABLE_NAME = ? AND REFERENCED_COLUMN_NAME = ?'
        );
        $check->execute([$table, $localColumn, $constraint[3], $referencedColumn]);
        if ((int) $check->fetchColumn() > 0) {
            continue;
        }
        $delete = isset($constraint[5]) && trim($constraint[5]) !== ''
            ? ' ON DELETE ' . trim($constraint[5])
            : '';
        try {
            $pdo->exec(
                'ALTER TABLE `' . $table . '` ADD CONSTRAINT `' . $constraint[1] . '` ' .
                'FOREIGN KEY (' . $constraint[2] . ') REFERENCES `' . $constraint[3] . '` (' . $constraint[4] . ')' . $delete
            );
        } catch (PDOException $e) {
            $code = (int) ($e->errorInfo[1] ?? 0);
            // Ignore duplicate constraint/key (1022, 1061, 1826), fail loudly on all other FK errors
            if (!in_array($code, [1022, 1061, 1826], true)) {
                throw $e;
            }
        }
    }
}

function migrationEnsureColumns(PDO $pdo, string $table, string $definition, array $droppedColumns = []): void
{
    $lines = preg_split('/\R/', $definition);
    $columnDefs = [];
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if (preg_match('/^`?([a-z0-9_]+)`?\s+(.+?),?$/i', $trimmed, $colMatch)) {
            $colName = $colMatch[1];
            $colDef = rtrim($colMatch[2], ',');
            if (!in_array(strtoupper($colName), ['PRIMARY', 'KEY', 'INDEX', 'UNIQUE', 'CONSTRAINT', 'FOREIGN', 'CHECK', 'CREATE', 'ENGINE'], true)) {
                $columnDefs[$colName] = $colDef;
            }
        }
    }

    $actual = $pdo->query('SHOW COLUMNS FROM `' . $table . '`')->fetchAll(PDO::FETCH_COLUMN);
    $actualSet = array_flip($actual);

    foreach ($columnDefs as $colName => $colDef) {
        if (isset($droppedColumns[$colName])) {
            continue;
        }
        if (!isset($actualSet[$colName])) {
            try {
                $pdo->exec('ALTER TABLE `' . $table . '` ADD COLUMN `' . $colName . '` ' . $colDef);
                fwrite(STDOUT, "  ✔ Added missing column '{$colName}' to table '{$table}'.\n");
            } catch (Throwable $e) {
                throw new RuntimeException(
                    "Failed to add missing column {$colName} to {$table}: " . $e->getMessage()
                );
            }
        }
    }
}

try {
    migrationRun();
} catch (Throwable $error) {
    fwrite(STDERR, '[database-init] ' . get_class($error) . ': ' . migrationSafeError($error) . PHP_EOL);
    exit(1);
}
