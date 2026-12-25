<?php

declare(strict_types=1);

/**
 * Creates one complete backup archive:
 *   bundle(database.sql + uploads/ + sessions/ + manifest.json)
 *   -> gzip -> chunked AES-256-GCM (BackupCipher) -> .wgbak
 * plus a JSON manifest sidecar with counts and the archive SHA-256.
 * Without an encryption key (non-production, or explicit plaintext opt-in)
 * the archive is a plain .wgbak.gz and WhatsApp session files are excluded.
 *
 * Bundle entry format: "<name>\0<size>\n<raw bytes>" repeated.
 */
final class BackupManager
{
    public const MANIFEST_VERSION = 1;

    public function __construct(
        private array $config,
        private string $appEnv,
        private ?string $appKey = null
    ) {
    }

    /**
     * @param array{dry_run?:bool,no_offsite?:bool,pre_deploy?:bool} $options
     * @return array result metadata (no secrets)
     */
    public function createBackup(PDO $pdo, array $options = []): array
    {
        $started = microtime(true);
        $dryRun = !empty($options['dry_run']);
        $errors = BackupConfig::validate($this->config, $this->appEnv, $this->appKey, true);
        if ($errors !== []) {
            throw new RuntimeException(implode(' ', $errors));
        }
        $keyMaterial = trim((string) $this->config['encryption_key']);
        $encrypted = $keyMaterial !== '';
        $dir = (string) $this->config['dir'];
        DatabaseMaintenance::ensurePrivateDir($dir);
        $this->checkDiskSpace($dir);

        $stamp = gmdate('Y-m-d_His');
        $suffix = bin2hex(random_bytes(4));
        $archiveName = "whatsgateway_{$stamp}_{$suffix}.wgbak" . ($encrypted ? '' : '.gz');
        $archivePath = $dir . '/' . $archiveName;
        $manifestPath = $archivePath . '.manifest.json';

        if ($dryRun) {
            return [
                'dry_run' => true,
                'archive' => $archiveName,
                'encrypted' => $encrypted,
                'offsite_driver' => $this->config['offsite_driver'],
                'retention' => $this->planRetention(),
            ];
        }

        $tmpBundle = $dir . '/.bundle-' . $suffix . '.partial';
        $tmpGzip = $dir . '/.gzip-' . $suffix . '.partial';
        $tmpArchive = $archivePath . '.partial';
        try {
            [$manifest, $dumpMeta] = $this->buildBundle($pdo, $tmpBundle, $encrypted, $archiveName);
            self::gzipFile($tmpBundle, $tmpGzip);
            if ($encrypted) {
                BackupCipher::encryptFile($tmpGzip, $tmpArchive, $keyMaterial);
            } elseif (!rename($tmpGzip, $tmpArchive)) {
                throw new RuntimeException('Failed to stage plaintext backup archive.');
            }
            @chmod($tmpArchive, 0600);
            if (!rename($tmpArchive, $archivePath)) {
                throw new RuntimeException("Failed to finalize backup archive: {$archivePath}");
            }
            @chmod($archivePath, 0600);

            $manifest['archive'] = $archiveName;
            $manifest['archive_size_bytes'] = filesize($archivePath) ?: 0;
            $manifest['archive_sha256'] = hash_file('sha256', $archivePath);
            $manifest['duration_sec'] = round(microtime(true) - $started, 3);
            self::writeJsonAtomic($manifestPath, $manifest);

            $offsiteStored = [];
            if (empty($options['no_offsite'])) {
                $offsiteStored = (new BackupOffsite($this->config))->put($archivePath, $manifestPath);
            }
            $pruned = $this->applyRetention(empty($options['no_offsite']));
            $this->writeHeartbeat($manifest);

            return [
                'dry_run' => false,
                'archive' => $archiveName,
                'archive_path' => $archivePath,
                'manifest_path' => $manifestPath,
                'encrypted' => $encrypted,
                'size_bytes' => $manifest['archive_size_bytes'],
                'sha256' => $manifest['archive_sha256'],
                'tables' => $dumpMeta['tables_dumped'],
                'rows' => $dumpMeta['rows_dumped'],
                'uploads_files' => $manifest['uploads']['files'],
                'sessions_files' => $manifest['sessions']['files'],
                'schema_version' => $manifest['schema_version'],
                'offsite_stored' => $offsiteStored,
                'pruned' => $pruned,
                'duration_sec' => $manifest['duration_sec'],
                'pre_deploy' => !empty($options['pre_deploy']),
            ];
        } finally {
            foreach ([$tmpBundle, $tmpGzip, $tmpArchive] as $tmp) {
                if (is_file($tmp)) {
                    @unlink($tmp);
                }
            }
        }
    }

    /** @return array{0:array,1:array} manifest (without archive hash) and dump metadata */
    private function buildBundle(PDO $pdo, string $bundlePath, bool $encrypted, string $archiveName): array
    {
        $handle = fopen($bundlePath, 'xb');
        if ($handle === false) {
            throw new RuntimeException("Cannot create bundle staging file: {$bundlePath}");
        }
        @chmod($bundlePath, 0600);
        try {
            // database.sql is streamed; its size is patched via a placeholder
            // entry written after the dump, so dump to a sibling staging file.
            $sqlPath = $bundlePath . '.sql';
            $sqlHandle = fopen($sqlPath, 'xb');
            if ($sqlHandle === false) {
                throw new RuntimeException('Cannot create SQL staging file.');
            }
            @chmod($sqlPath, 0600);
            try {
                $dumpMeta = DatabaseMaintenance::dumpDatabase(
                    $pdo,
                    static function (string $chunk) use ($sqlHandle): void {
                        DatabaseMaintenance::writeChecked($sqlHandle, $chunk);
                    }
                );
                fflush($sqlHandle);
            } finally {
                fclose($sqlHandle);
            }

            $uploads = $this->collectFiles(
                !empty($this->config['include_uploads']) ? (string) $this->config['uploads_dir'] : ''
            );
            // Session mirror holds pairing credentials: only ever inside an
            // encrypted archive.
            $sessions = $encrypted
                ? $this->collectFiles(
                    !empty($this->config['include_sessions']) ? (string) $this->config['sessions_dir'] : ''
                )
                : [];

            $manifest = [
                'version' => self::MANIFEST_VERSION,
                'created_at' => gmdate('c'),
                'database' => $dumpMeta['database'],
                'schema_version' => $dumpMeta['schema_version'],
                'encrypted' => $encrypted,
                'cipher' => $encrypted ? 'aes-256-gcm-chunked-hkdf-sha256' : null,
                'compression' => 'gzip',
                'tables' => $dumpMeta['table_summaries'],
                'tables_count' => $dumpMeta['tables_dumped'],
                'rows_count' => $dumpMeta['rows_dumped'],
                'uploads' => self::fileStats($uploads),
                'sessions' => self::fileStats($sessions),
            ];

            self::writeEntry($handle, 'manifest.json', null, json_encode($manifest, JSON_PRETTY_PRINT));
            self::writeEntry($handle, 'database.sql', $sqlPath, null);
            @unlink($sqlPath);
            foreach ($uploads as $relative => $path) {
                self::writeEntry($handle, 'uploads/' . $relative, $path, null);
            }
            foreach ($sessions as $relative => $path) {
                self::writeEntry($handle, 'sessions/' . $relative, $path, null);
            }
            if (!fflush($handle)) {
                throw new RuntimeException('Failed flushing backup bundle.');
            }
            return [$manifest, $dumpMeta];
        } finally {
            fclose($handle);
            if (isset($sqlPath) && is_file($sqlPath)) {
                @unlink($sqlPath);
            }
        }
    }

    /** @return array<string,string> relative path => absolute path */
    private function collectFiles(string $dir): array
    {
        if ($dir === '' || !is_dir($dir)) {
            return [];
        }
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->isLink()) {
                continue;
            }
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen(rtrim($dir, '/')) + 1));
            if ($relative === '.htaccess' || $relative === '.gitkeep') {
                continue;
            }
            $files[$relative] = $file->getPathname();
        }
        ksort($files);
        return $files;
    }

    private static function fileStats(array $files): array
    {
        $bytes = 0;
        foreach ($files as $path) {
            $bytes += filesize($path) ?: 0;
        }
        return ['files' => count($files), 'bytes' => $bytes];
    }

    /** @param resource $handle */
    private static function writeEntry($handle, string $name, ?string $path, ?string $inline): void
    {
        $size = $inline !== null ? strlen($inline) : (filesize($path) ?: 0);
        DatabaseMaintenance::writeChecked($handle, $name . "\0" . $size . "\n");
        if ($inline !== null) {
            DatabaseMaintenance::writeChecked($handle, $inline);
            return;
        }
        $in = fopen((string) $path, 'rb');
        if ($in === false) {
            throw new RuntimeException("Cannot read {$path} for backup bundle.");
        }
        try {
            while (!feof($in)) {
                $chunk = fread($in, 1048576);
                if ($chunk === false) {
                    throw new RuntimeException("Failed reading {$path} for backup bundle.");
                }
                if ($chunk !== '') {
                    DatabaseMaintenance::writeChecked($handle, $chunk);
                }
            }
        } finally {
            fclose($in);
        }
    }

    public static function gzipFile(string $inPath, string $outPath): void
    {
        $in = fopen($inPath, 'rb');
        $out = gzopen($outPath, 'wb6');
        if ($in === false || $out === false) {
            throw new RuntimeException('Cannot open files for gzip compression.');
        }
        try {
            while (!feof($in)) {
                $chunk = fread($in, 1048576);
                if ($chunk === false) {
                    throw new RuntimeException('Failed reading bundle for gzip.');
                }
                if ($chunk !== '' && gzwrite($out, $chunk) === false) {
                    throw new RuntimeException('Failed writing gzipped backup.');
                }
            }
        } finally {
            fclose($in);
            gzclose($out);
        }
        @chmod($outPath, 0600);
    }

    public static function gunzipFile(string $inPath, string $outPath): void
    {
        $in = gzopen($inPath, 'rb');
        $out = fopen($outPath, 'wb');
        if ($in === false || $out === false) {
            throw new RuntimeException('Cannot open files for gunzip.');
        }
        try {
            while (!gzeof($in)) {
                $chunk = gzread($in, 1048576);
                if ($chunk === false) {
                    throw new RuntimeException('Backup gzip stream is corrupt.');
                }
                if ($chunk !== '') {
                    DatabaseMaintenance::writeChecked($out, $chunk);
                }
            }
            fflush($out);
        } finally {
            gzclose($in);
            fclose($out);
        }
        @chmod($outPath, 0600);
    }

    public static function writeJsonAtomic(string $path, array $data): void
    {
        $partial = $path . '.partial';
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json === false || file_put_contents($partial, $json . "\n", LOCK_EX) === false) {
            throw new RuntimeException("Failed writing {$path}.");
        }
        @chmod($partial, 0600);
        if (!rename($partial, $path)) {
            @unlink($partial);
            throw new RuntimeException("Failed finalizing {$path}.");
        }
    }

    private function checkDiskSpace(string $dir): void
    {
        $free = disk_free_space($dir);
        if ($free === false) {
            return;
        }
        $minFree = max(0, (int) $this->config['min_free_mb']) * 1048576;
        if ($free < $minFree) {
            $message = sprintf(
                'Low disk space for backups: %s free in %s (threshold %d MiB).',
                DatabaseMaintenance::formatBytes((int) $free),
                $dir,
                (int) $this->config['min_free_mb']
            );
            log_json('warn', 'backup_warning', ['detail' => $message]);
            BackupAlerts::notify($this->config, 'backup_warning', $message);
        }
    }

    /** @return array{local:string[],offsite:string[]} names retention would delete */
    public function planRetention(): array
    {
        $local = [];
        foreach (scandir((string) $this->config['dir']) ?: [] as $entry) {
            if (BackupRetention::isBackupName($entry)) {
                $local[] = $entry;
            }
        }
        $offsite = new BackupOffsite($this->config);
        return [
            'local' => BackupRetention::selectDeletions(
                $local,
                (int) $this->config['keep_daily'],
                (int) $this->config['keep_weekly'],
                (int) $this->config['keep_monthly']
            ),
            'offsite' => BackupRetention::selectDeletions(
                $offsite->listBackups(),
                (int) $this->config['keep_daily'],
                (int) $this->config['keep_weekly'],
                (int) $this->config['keep_monthly']
            ),
        ];
    }

    /** Apply retention locally (and offsite when $includeOffsite). Returns pruned names. */
    public function applyRetention(bool $includeOffsite = true, bool $dryRun = false): array
    {
        $plan = $this->planRetention();
        if ($dryRun) {
            return $plan;
        }
        foreach ($plan['local'] as $name) {
            @unlink($this->config['dir'] . '/' . $name);
            @unlink($this->config['dir'] . '/' . $name . '.manifest.json');
        }
        if ($includeOffsite) {
            $offsite = new BackupOffsite($this->config);
            foreach ($plan['offsite'] as $name) {
                $offsite->delete($name);
            }
        }
        return $plan;
    }

    private function writeHeartbeat(array $manifest): void
    {
        self::writeJsonAtomic($this->config['dir'] . '/.last-success.json', [
            'archive' => $manifest['archive'],
            'created_at' => $manifest['created_at'],
            'completed_at' => gmdate('c'),
            'size_bytes' => $manifest['archive_size_bytes'],
            'sha256' => $manifest['archive_sha256'],
            'encrypted' => $manifest['encrypted'],
            'offsite_driver' => $this->config['offsite_driver'],
        ]);
    }

    /** Heartbeat staleness for the health endpoint. */
    public static function healthStatus(array $config, ?int $now = null): array
    {
        $now ??= time();
        $enabled = !empty($config['enabled']) || BackupSchedule::isEnabled((string) ($config['schedule'] ?? 'off'));
        $heartbeatPath = rtrim((string) ($config['dir'] ?? ''), '/') . '/.last-success.json';
        $lastSuccess = null;
        $ageHours = null;
        if (is_file($heartbeatPath)) {
            $data = json_decode((string) file_get_contents($heartbeatPath), true);
            $completed = is_array($data) ? strtotime((string) ($data['completed_at'] ?? '')) : false;
            if ($completed !== false) {
                $lastSuccess = gmdate('c', $completed);
                $ageHours = round(($now - $completed) / 3600, 2);
            }
        }
        $maxAge = max(1, (int) ($config['max_age_hours'] ?? 36));
        $stale = $enabled && ($ageHours === null || $ageHours > $maxAge);
        $free = is_dir((string) ($config['dir'] ?? '')) ? disk_free_space((string) $config['dir']) : false;
        return [
            'enabled' => $enabled,
            'ok' => !$stale,
            'last_success_at' => $lastSuccess,
            'age_hours' => $ageHours,
            'max_age_hours' => $maxAge,
            'disk_free_bytes' => $free === false ? null : (int) $free,
        ];
    }
}
