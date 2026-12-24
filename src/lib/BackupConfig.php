<?php

declare(strict_types=1);

/**
 * Normalizes and validates the backup configuration array (config/app.php
 * 'backup' section). Validation is pure so it can be unit-tested offline and
 * reused by the CLI scripts, scheduler and health endpoint.
 */
final class BackupConfig
{
    public const DRIVERS = ['none', 'local', 's3', 'command'];

    public static function defaults(string $baseDir): array
    {
        return [
            'enabled' => false,
            'dir' => $baseDir . '/storage/backups',
            'encryption_key' => '',
            'allow_plaintext' => false,
            'include_uploads' => true,
            'uploads_dir' => $baseDir . '/public/uploads',
            'include_sessions' => true,
            'sessions_dir' => '',
            'schedule' => 'off',
            'max_age_hours' => 36,
            'min_free_mb' => 512,
            'keep_daily' => 7,
            'keep_weekly' => 4,
            'keep_monthly' => 3,
            'offsite_driver' => 'none',
            'offsite_local_dir' => '',
            'offsite_command' => '',
            's3_endpoint' => '',
            's3_region' => '',
            's3_bucket' => '',
            's3_prefix' => 'whatsgateway-backups',
            's3_access_key' => '',
            's3_secret_key' => '',
            'alert_email' => '',
            'alert_webhook_url' => '',
        ];
    }

    /** Merge user config over defaults and coerce types. */
    public static function normalize(array $config, string $baseDir): array
    {
        $merged = array_merge(self::defaults($baseDir), array_intersect_key($config, self::defaults($baseDir)));
        foreach (['enabled', 'allow_plaintext', 'include_uploads', 'include_sessions'] as $boolKey) {
            $merged[$boolKey] = filter_var($merged[$boolKey], FILTER_VALIDATE_BOOLEAN);
        }
        foreach (['max_age_hours', 'min_free_mb', 'keep_daily', 'keep_weekly', 'keep_monthly'] as $intKey) {
            $merged[$intKey] = (int) $merged[$intKey];
        }
        $merged['offsite_driver'] = strtolower(trim((string) $merged['offsite_driver'])) ?: 'none';
        $merged['schedule'] = trim((string) $merged['schedule']) ?: 'off';
        $merged['dir'] = rtrim((string) $merged['dir'], '/');
        return $merged;
    }

    /**
     * @return string[] validation errors (empty = valid). $forBackup adds the
     * checks that must pass before a backup may run (key/offsite credentials).
     */
    public static function validate(array $config, string $appEnv, ?string $appKey = null, bool $forBackup = true): array
    {
        $errors = [];
        if ($config['dir'] === '') {
            $errors[] = 'BACKUP_DIR must not be empty.';
        }
        $scheduleError = BackupSchedule::validate((string) $config['schedule']);
        if ($scheduleError !== null) {
            $errors[] = $scheduleError;
        }
        foreach (['keep_daily', 'keep_weekly', 'keep_monthly'] as $key) {
            if ($config[$key] < 0 || $config[$key] > 365) {
                $errors[] = strtoupper('backup_' . $key) . ' must be between 0 and 365.';
            }
        }
        if ($config['max_age_hours'] < 1) {
            $errors[] = 'BACKUP_MAX_AGE_HOURS must be at least 1.';
        }
        if (!in_array($config['offsite_driver'], self::DRIVERS, true)) {
            $errors[] = 'BACKUP_OFFSITE_DRIVER must be one of: ' . implode(', ', self::DRIVERS) . '.';
        }
        if ($config['alert_email'] !== '' && filter_var($config['alert_email'], FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = 'BACKUP_ALERT_EMAIL is not a valid email address.';
        }
        if ($config['alert_webhook_url'] !== ''
            && !str_starts_with(strtolower((string) $config['alert_webhook_url']), 'https://')) {
            $errors[] = 'BACKUP_ALERT_WEBHOOK_URL must be an https:// URL.';
        }

        if (!$forBackup) {
            return $errors;
        }

        $keyError = BackupCipher::validateKeyMaterial(
            (string) $config['encryption_key'],
            $appEnv,
            $appKey
        );
        if ($keyError !== null && !($appEnv === 'production' && $config['allow_plaintext']
            && trim((string) $config['encryption_key']) === '')) {
            $errors[] = $keyError;
        }

        switch ($config['offsite_driver']) {
            case 'local':
                if (trim((string) $config['offsite_local_dir']) === '') {
                    $errors[] = 'BACKUP_OFFSITE_LOCAL_DIR is required when BACKUP_OFFSITE_DRIVER=local.';
                }
                break;
            case 'command':
                if (trim((string) $config['offsite_command']) === '') {
                    $errors[] = 'BACKUP_OFFSITE_COMMAND is required when BACKUP_OFFSITE_DRIVER=command.';
                }
                break;
            case 's3':
                foreach ([
                    's3_region' => 'BACKUP_S3_REGION',
                    's3_bucket' => 'BACKUP_S3_BUCKET',
                    's3_access_key' => 'BACKUP_S3_ACCESS_KEY',
                    's3_secret_key' => 'BACKUP_S3_SECRET_KEY',
                ] as $key => $env) {
                    if (trim((string) $config[$key]) === '') {
                        $errors[] = "{$env} is required when BACKUP_OFFSITE_DRIVER=s3.";
                    }
                }
                if ($config['s3_endpoint'] !== ''
                    && !str_starts_with(strtolower((string) $config['s3_endpoint']), 'https://')) {
                    $errors[] = 'BACKUP_S3_ENDPOINT must be an https:// URL.';
                }
                break;
        }
        return $errors;
    }
}
