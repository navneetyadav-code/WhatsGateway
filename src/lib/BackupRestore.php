<?php

declare(strict_types=1);

/**
 * Verified restore of a backup archive created by BackupManager.
 *
 * The archive is fully decrypted, checksum-verified and unpacked before the
 * target database is touched. Restoring over the configured production
 * database (DB_NAME) is refused unless explicitly allowed and confirmed.
 */
final class BackupRestore
{
    public function __construct(
        private array $config,
        private string $appEnv,
        private ?string $appKey = null
    ) {
    }

    /**
     * Decrypt + verify + unpack to a temp directory. No database access.
     * @return array{manifest:array,dir:string,sql_path:string,files:array<string,string>}
     *         Caller must call cleanup() with the returned dir.
     */
    public function unpack(string $archivePath): array
    {
        if (!is_file($archivePath)) {
            throw new RuntimeException("Backup archive not found: {$archivePath}");
        }
        $manifestPath = $archivePath . '.manifest.json';
        $sidecar = null;
        if (is_file($manifestPath)) {
            $sidecar = json_decode((string) file_get_contents($manifestPath), true);
            if (!is_array($sidecar) || empty($sidecar['archive_sha256'])) {
                throw new RuntimeException('Backup manifest sidecar is corrupt.');
            }
            $actual = hash_file('sha256', $archivePath);
            if (!hash_equals((string) $sidecar['archive_sha256'], (string) $actual)) {
                throw new RuntimeException(
                    'Backup archive SHA-256 does not match its manifest; refusing to restore.'
                );
            }
        }

        $workDir = sys_get_temp_dir() . '/wgbak-restore-' . bin2hex(random_bytes(6));
        DatabaseMaintenance::ensurePrivateDir($workDir);
        try {
            $gzipPath = $workDir . '/bundle.gz';
            $encrypted = !str_ends_with($archivePath, '.gz');
            if ($encrypted) {
                $key = trim((string) $this->config['encryption_key']);
                $keyError = BackupCipher::validateKeyMaterial($key, 'production', $this->appKey);
                if ($keyError !== null) {
                    throw new RuntimeException(
                        'Cannot decrypt backup: ' . $keyError
                    );
                }
                BackupCipher::decryptFile($archivePath, $gzipPath, $key);
            } elseif (!copy($archivePath, $gzipPath)) {
                throw new RuntimeException('Cannot stage plaintext backup archive.');
            }
            $bundlePath = $workDir . '/bundle.bin';
            BackupManager::gunzipFile($gzipPath, $bundlePath);
            @unlink($gzipPath);

            $files = self::extractBundle($bundlePath, $workDir . '/files');
            @unlink($bundlePath);
            if (!isset($files['manifest.json'], $files['database.sql'])) {
                throw new RuntimeException('Backup bundle is missing manifest.json or database.sql.');
            }
            $manifest = json_decode((string) file_get_contents($files['manifest.json']), true);
            if (!is_array($manifest) || ($manifest['version'] ?? null) !== BackupManager::MANIFEST_VERSION) {
                throw new RuntimeException('Backup manifest inside the archive is corrupt or unsupported.');
            }
            if ($sidecar !== null) {
                foreach (['database', 'schema_version', 'rows_count', 'tables_count'] as $field) {
                    if (($sidecar[$field] ?? null) !== ($manifest[$field] ?? null)) {
                        throw new RuntimeException("Backup manifest mismatch on field: {$field}.");
                    }
                }
            }
            return [
                'manifest' => $manifest,
                'dir' => $workDir,
                'sql_path' => $files['database.sql'],
                'files' => $files,
            ];
        } catch (Throwable $e) {
            self::cleanup($workDir);
            throw $e;
        }
    }

    /** @return array<string,string> entry name => extracted path */
    private static function extractBundle(string $bundlePath, string $destDir): array
    {
        DatabaseMaintenance::ensurePrivateDir($destDir);
        $in = fopen($bundlePath, 'rb');
        if ($in === false) {
            throw new RuntimeException('Cannot open backup bundle.');
        }
        $files = [];
        try {
            while (true) {
                $header = '';
                while (!str_ends_with($header, "\n")) {
                    $char = fread($in, 1);
                    if ($char === false) {
                        throw new RuntimeException('Backup bundle is corrupt (entry header).');
                    }
                    if ($char === '') {
                        break 2;
                    }
                    $header .= $char;
                    if (strlen($header) > 4096) {
                        throw new RuntimeException('Backup bundle is corrupt (entry header too long).');
                    }
                }
                $parts = explode("\0", trim($header), 2);
                if (count($parts) !== 2 || !ctype_digit($parts[1])) {
                    throw new RuntimeException('Backup bundle is corrupt (entry header format).');
                }
                [$name, $size] = [$parts[0], (int) $parts[1]];
                if ($name === '' || str_contains($name, '..') || str_starts_with($name, '/')
                    || str_contains($name, '\\')) {
                    throw new RuntimeException("Backup bundle contains an unsafe entry name: {$name}");
                }
                $target = $destDir . '/' . $name;
                DatabaseMaintenance::ensurePrivateDir(dirname($target));
                $out = fopen($target, 'xb');
                if ($out === false) {
                    throw new RuntimeException("Cannot extract backup entry: {$name}");
                }
                @chmod($target, 0600);
                $remaining = $size;
                try {
                    while ($remaining > 0) {
                        $chunk = fread($in, min(1048576, $remaining));
                        if ($chunk === false || $chunk === '') {
                            throw new RuntimeException("Backup bundle is truncated at entry: {$name}");
                        }
                        DatabaseMaintenance::writeChecked($out, $chunk);
                        $remaining -= strlen($chunk);
                    }
                } finally {
                    fclose($out);
                }
                $files[$name] = $target;
            }
        } finally {
            fclose($in);
        }
        return $files;
    }

    /**
     * Import the unpacked SQL into $pdo's selected database and verify.
     *
     * @param array{allow_production?:bool,confirm?:string,production_db?:string,
     *              uploads_dir?:string,sessions_dir?:string} $options
     */
    public function restoreInto(PDO $pdo, array $unpacked, array $options = []): array
    {
        $targetDb = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        if ($targetDb === '') {
            throw new RuntimeException('Restore refused: no target database selected.');
        }
        $productionDb = trim((string) ($options['production_db'] ?? ''));
        if ($productionDb !== '' && $targetDb === $productionDb) {
            if (empty($options['allow_production'])) {
                throw new RuntimeException(
                    "Restore refused: target '{$targetDb}' is the configured production database (DB_NAME). "
                    . 'Pass --allow-production with the confirmation phrase to override.'
                );
            }
            if (($options['confirm'] ?? '') !== 'RESTORE ' . $targetDb) {
                throw new RuntimeException(
                    "Restore refused: confirmation must be exactly 'RESTORE {$targetDb}'."
                );
            }
        }

        $sql = file_get_contents($unpacked['sql_path']);
        if ($sql === false) {
            throw new RuntimeException('Cannot read unpacked database.sql.');
        }
        $statements = self::splitSql($sql);
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach ($statements as $statement) {
                $pdo->exec($statement);
            }
        } finally {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }

        $manifest = $unpacked['manifest'];
        $counts = [];
        $mismatches = [];
        foreach (($manifest['tables'] ?? []) as $table => $expected) {
            try {
                $actual = (int) $pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
            } catch (Throwable) {
                $actual = -1;
            }
            $counts[$table] = $actual;
            if ($actual !== (int) $expected) {
                $mismatches[$table] = ['expected' => (int) $expected, 'actual' => $actual];
            }
        }
        $schemaVersion = null;
        try {
            $version = $pdo->query(
                'SELECT version FROM schema_migrations ORDER BY version DESC LIMIT 1'
            )->fetchColumn();
            $schemaVersion = $version === false ? null : (string) $version;
        } catch (Throwable) {
            $schemaVersion = null;
        }

        $filesRestored = ['uploads' => 0, 'sessions' => 0];
        foreach (['uploads', 'sessions'] as $kind) {
            $destDir = trim((string) ($options[$kind . '_dir'] ?? ''));
            if ($destDir === '') {
                continue;
            }
            foreach ($unpacked['files'] as $name => $path) {
                if (!str_starts_with($name, $kind . '/')) {
                    continue;
                }
                $relative = substr($name, strlen($kind) + 1);
                $target = rtrim($destDir, '/') . '/' . $relative;
                DatabaseMaintenance::ensurePrivateDir(dirname($target));
                if (!copy($path, $target)) {
                    throw new RuntimeException("Failed restoring {$name}.");
                }
                @chmod($target, 0600);
                $filesRestored[$kind]++;
            }
        }

        return [
            'target_database' => $targetDb,
            'statements_executed' => count($statements),
            'table_counts' => $counts,
            'count_mismatches' => $mismatches,
            'schema_version' => $schemaVersion,
            'expected_schema_version' => $manifest['schema_version'] ?? null,
            'files_restored' => $filesRestored,
            'decrypt_sample' => self::verifyDecryptSample($pdo),
        ];
    }

    /**
     * Find one enc:v1: value and prove APP_KEY can decrypt it, without ever
     * returning or printing the plaintext.
     */
    public static function verifyDecryptSample(PDO $pdo): string
    {
        $candidates = [
            ['ai_provider_keys', 'api_key'],
            ['user_smtp_credentials', 'smtp_password'],
            ['webhooks', 'secret'],
            ['whatsapp_sessions', 'auth_data'],
        ];
        foreach ($candidates as [$table, $column]) {
            try {
                $stmt = $pdo->query(
                    "SELECT `{$column}` FROM `{$table}` WHERE `{$column}` LIKE 'enc:v1:%' LIMIT 1"
                );
                $value = $stmt === false ? false : $stmt->fetchColumn();
            } catch (Throwable) {
                continue;
            }
            if (is_string($value) && $value !== '') {
                Crypto::decryptStrict($value); // throws on APP_KEY mismatch
                return "ok ({$table}.{$column})";
            }
        }
        return 'none found';
    }

    /** Split a dump into statements, respecting quotes, backticks and escapes. */
    public static function splitSql(string $sql): array
    {
        $statements = [];
        $current = '';
        $length = strlen($sql);
        $inSingle = $inDouble = $inBacktick = false;
        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];
            $current .= $char;
            if ($inSingle || $inDouble) {
                $quote = $inSingle ? "'" : '"';
                if ($char === '\\') {
                    if ($i + 1 < $length) {
                        $current .= $sql[++$i];
                    }
                } elseif ($char === $quote) {
                    if ($i + 1 < $length && $sql[$i + 1] === $quote) {
                        $current .= $sql[++$i];
                    } else {
                        $inSingle = $inDouble = false;
                    }
                }
                continue;
            }
            if ($inBacktick) {
                if ($char === '`') {
                    $inBacktick = false;
                }
                continue;
            }
            match ($char) {
                "'" => $inSingle = true,
                '"' => $inDouble = true,
                '`' => $inBacktick = true,
                ';' => null,
                default => null,
            };
            if ($char === ';') {
                $statement = trim($current);
                // Strip leading comment lines; skip comment-only fragments.
                $withoutComments = trim(preg_replace('/^--.*$/m', '', $statement) ?? '');
                if ($withoutComments !== '' && $withoutComments !== ';') {
                    $statements[] = rtrim($statement, ';');
                }
                $current = '';
            }
        }
        $tail = trim(preg_replace('/^--.*$/m', '', trim($current)) ?? '');
        if ($tail !== '') {
            $statements[] = trim($current);
        }
        return $statements;
    }

    public static function cleanup(string $dir): void
    {
        if (!is_dir($dir) || !str_contains($dir, 'wgbak-restore-')) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($dir);
    }
}
