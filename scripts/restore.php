<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * Verified backup restore. The archive is decrypted and checksum-verified
 * before the target database is touched. Restoring over the production
 * database (DB_NAME) requires --allow-production and
 * --confirm="RESTORE <db_name>". See docs/BACKUP_AND_DR.md.
 *
 * Usage:
 *   php scripts/restore.php <archive.wgbak> [--verify-only]
 *   php scripts/restore.php <archive.wgbak> --target-db=<scratch_db> [--migrate]
 *       [--restore-uploads] [--restore-sessions]
 */

// Parse --target-db before bootstrap so config points at the target, while
// remembering the production DB name for the safety guard.
$productionDb = (string) (getenv('DB_NAME') ?: '');
foreach ($GLOBALS['argv'] as $arg) {
    if (str_starts_with((string) $arg, '--target-db=')) {
        putenv('DB_NAME=' . substr((string) $arg, strlen('--target-db=')));
        $_ENV['DB_NAME'] = substr((string) $arg, strlen('--target-db='));
    }
}

$options = getopt('', [
    'verify-only', 'target-db:', 'allow-production', 'confirm:', 'migrate',
    'restore-uploads', 'restore-sessions', 'uploads-dir:', 'sessions-dir:', 'help',
]);
$positional = array_values(array_filter(
    array_slice($GLOBALS['argv'], 1),
    static fn ($arg): bool => !str_starts_with((string) $arg, '--')
));
if (isset($options['help']) || $positional === []) {
    echo "Usage: php scripts/restore.php <archive.wgbak> [--verify-only] [--target-db=<db>] "
        . "[--migrate] [--restore-uploads] [--restore-sessions]\n"
        . "Production overwrite additionally requires --allow-production --confirm=\"RESTORE <db_name>\".\n";
    exit(isset($options['help']) ? 0 : 1);
}
$archivePath = (string) $positional[0];

require_once dirname(__DIR__) . '/src/bootstrap.php';

$baseDir = dirname(__DIR__);
$config = BackupConfig::normalize((array) app_config('backup'), $baseDir);
$appEnv = (string) app_config('app.env');
$appKey = getenv('APP_KEY') ?: null;
$restorer = new BackupRestore($config, $appEnv, $appKey);

$unpacked = null;
try {
    $unpacked = $restorer->unpack($archivePath);
    $manifest = $unpacked['manifest'];
    echo "Archive verified: database={$manifest['database']} schema="
        . ($manifest['schema_version'] ?? 'unknown')
        . " tables={$manifest['tables_count']} rows={$manifest['rows_count']}"
        . " uploads={$manifest['uploads']['files']} sessions={$manifest['sessions']['files']}\n";

    if (isset($options['verify-only'])) {
        echo "Verify-only: no database was touched.\n";
        exit(0);
    }

    $result = $restorer->restoreInto(Database::pdo(), $unpacked, [
        'allow_production' => isset($options['allow-production']),
        'confirm' => (string) ($options['confirm'] ?? ''),
        'production_db' => $productionDb,
        'uploads_dir' => isset($options['restore-uploads'])
            ? (string) ($options['uploads-dir'] ?? $config['uploads_dir']) : '',
        'sessions_dir' => isset($options['restore-sessions'])
            ? (string) ($options['sessions-dir'] ?? $config['sessions_dir']) : '',
    ]);

    if (isset($options['migrate'])) {
        $targetDb = (string) ($options['target-db'] ?? $productionDb);
        // Operator-only CLI tool. Array-form proc_open: no shell involved;
        // DB_NAME travels via the environment, never a command string.
        $env = array_merge(getenv() ?: [], ['DB_NAME' => $targetDb]);
        $process = proc_open(
            [PHP_BINARY, $baseDir . '/scripts/migrate.php'],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            null,
            $env
        );
        $output = is_resource($process)
            ? (preg_split('/\r?\n/', trim((string) stream_get_contents($pipes[1]))) ?: [])
            : [];
        if (is_resource($process)) {
            fclose($pipes[1]);
        }
        $exitCode = is_resource($process) ? proc_close($process) : 1;
        $result['migrate_exit_code'] = $exitCode;
        $result['migrate_output'] = array_slice($output, -5);
        if ($exitCode !== 0) {
            throw new RuntimeException('Post-restore migration failed: ' . implode(' ', $result['migrate_output']));
        }
    }

    echo json_encode($result, JSON_PRETTY_PRINT) . "\n";
    if ($result['count_mismatches'] !== []) {
        fwrite(STDERR, "WARNING: restored row counts differ from the backup manifest.\n");
        exit(2);
    }
    exit(0);
} catch (Throwable $e) {
    $message = 'Restore failed: ' . $e->getMessage();
    fwrite(STDERR, $message . "\n");
    error_log('[backup] ' . $message);
    exit(1);
} finally {
    if ($unpacked !== null) {
        BackupRestore::cleanup($unpacked['dir']);
    }
}
