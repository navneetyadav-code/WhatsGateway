<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * Safe backup entry point: creates one encrypted backup archive with
 * manifest, retention pruning and optional offsite copy. Never deletes
 * application data. See docs/BACKUP_AND_DR.md.
 *
 * Usage:
 *   php scripts/backup.php [--pre-deploy] [--dry-run] [--no-offsite]
 */

$options = getopt('', ['pre-deploy', 'dry-run', 'no-offsite', 'help']);
if (isset($options['help'])) {
    echo "Usage: php scripts/backup.php [--pre-deploy] [--dry-run] [--no-offsite]\n"
        . "  --pre-deploy  Mark this as the pre-deploy backup (same safe backup, labelled)\n"
        . "  --dry-run     Validate config and show the retention plan; write nothing\n"
        . "  --no-offsite  Skip the offsite copy for this run\n";
    exit(0);
}

require_once dirname(__DIR__) . '/src/bootstrap.php';

$baseDir = dirname(__DIR__);
$config = BackupConfig::normalize((array) app_config('backup'), $baseDir);
$appEnv = (string) app_config('app.env');
$appKey = getenv('APP_KEY') ?: null;
$manager = new BackupManager($config, $appEnv, $appKey === false ? null : $appKey);

try {
    if (isset($options['dry-run'])) {
        $errors = BackupConfig::validate($config, $appEnv, $appKey, true);
        if ($errors !== []) {
            throw new RuntimeException(implode(' ', $errors));
        }
        DatabaseMaintenance::ensurePrivateDir($config['dir']);
        echo json_encode([
            'dry_run' => true,
            'backup_dir' => $config['dir'],
            'encrypted' => trim((string) $config['encryption_key']) !== '',
            'offsite_driver' => $config['offsite_driver'],
            'schedule' => $config['schedule'],
            'retention_plan' => $manager->planRetention(),
            'health' => BackupManager::healthStatus($config),
        ], JSON_PRETTY_PRINT) . "\n";
        exit(0);
    }

    $result = $manager->createBackup(Database::pdo(), [
        'pre_deploy' => isset($options['pre-deploy']),
        'no_offsite' => isset($options['no-offsite']),
    ]);
    echo json_encode($result, JSON_PRETTY_PRINT) . "\n";
    exit(0);
} catch (Throwable $e) {
    $message = 'Backup failed: ' . $e->getMessage();
    fwrite(STDERR, $message . "\n");
    error_log('[backup] ' . $message);
    BackupAlerts::notify($config, 'backup_failed', $message);
    exit(1);
}
