<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * Long-running backup scheduler honouring BACKUP_SCHEDULE
 * (daily HH:MM | weekly mon HH:MM | every 6h). Used by the docker-compose
 * `backup` profile; cron/systemd examples live in docs/examples/.
 * Exits loudly when backups are not enabled/configured.
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

$baseDir = dirname(__DIR__);
$config = BackupConfig::normalize((array) app_config('backup'), $baseDir);
$appEnv = (string) app_config('app.env');
$appKey = getenv('APP_KEY') ?: null;

if (empty($config['enabled']) || !BackupSchedule::isEnabled((string) $config['schedule'])) {
    fwrite(STDERR, "Backup scheduler not started: set BACKUP_ENABLED=true and BACKUP_SCHEDULE "
        . "(e.g. 'daily 02:30'). See docs/BACKUP_AND_DR.md.\n");
    exit(1);
}
$errors = BackupConfig::validate($config, $appEnv, $appKey, true);
if ($errors !== []) {
    fwrite(STDERR, 'Backup scheduler configuration error: ' . implode(' ', $errors) . "\n");
    exit(1);
}

$manager = new BackupManager($config, $appEnv, $appKey);
$runBackup = static function () use ($manager, $config): void {
    try {
        $result = $manager->createBackup(Database::pdo());
        echo '[backup-scheduler] ' . gmdate('c') . ' backup ok: ' . $result['archive']
            . ' (' . $result['size_bytes'] . " bytes)\n";
    } catch (Throwable $e) {
        $message = 'Scheduled backup failed: ' . $e->getMessage();
        fwrite(STDERR, '[backup-scheduler] ' . $message . "\n");
        error_log('[backup] ' . $message);
        BackupAlerts::notify($config, 'backup_failed', $message);
    }
};

// Catch up immediately when there is no fresh successful backup.
$health = BackupManager::healthStatus($config);
if (!$health['ok']) {
    echo "[backup-scheduler] no fresh backup heartbeat; running one now.\n";
    $runBackup();
}

while (true) {
    $next = BackupSchedule::nextRun((string) $config['schedule'], new DateTimeImmutable('now'));
    if ($next === null) {
        fwrite(STDERR, "Backup scheduler stopped: schedule disabled.\n");
        exit(1);
    }
    echo '[backup-scheduler] next backup at ' . $next->format('c') . "\n";
    while (($wait = $next->getTimestamp() - time()) > 0) {
        sleep(min($wait, 60));
    }
    $runBackup();
}
