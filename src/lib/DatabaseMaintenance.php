<?php

declare(strict_types=1);

/**
 * DatabaseMaintenance
 *
 * Provides automated SQL backup generation and safe purging of all messages,
 * queues, delivery logs, and transient history while strictly preserving all
 * user accounts, credentials, configurations, AI settings, and system migrations.
 */
final class DatabaseMaintenance
{
    /**
     * Tables that MUST be preserved (User Data, Credentials, Configurations, System).
     */
    public const PRESERVED_TABLES = [
        'users'                 => 'User accounts and authentication credentials',
        'user_security'         => 'User MFA settings and security policies',
        'user_smtp_credentials' => 'User configured outbound SMTP mailer credentials',
        'api_keys'              => 'User API credentials and rate limits',
        'ai_agent_settings'     => 'User AI assistant configuration and prompt settings',
        'ai_provider_keys'      => 'User API keys for AI models (Gemini, OpenAI, Groq)',
        'ai_custom_tools'       => 'User custom registered tools and functions',
        'ai_training_examples'  => 'User AI few-shot training dataset examples',
        'webhooks'              => 'User webhook dispatch URLs and secret configurations',
        'whatsapp_sessions'     => 'WhatsApp Baileys device pairing credentials and sessions',
        'whatsapp_groups'       => 'WhatsApp groups directory and metadata',
        'schema_migrations'     => 'System schema version tracking',
    ];

    /**
     * Tables to be cleaned (Messages, Queues, Delivery Logs, Telemetry, Transients).
     */
    public const CLEANED_TABLES = [
        'chat_messages'          => 'Assistant conversation message history',
        'chat_conversations'     => 'Assistant conversation sessions',
        'ai_pending_actions'     => 'Pending two-phase action staging and confirmation queue',
        'inbound_messages'       => 'Received WhatsApp webhook messages',
        'baileys_message_store'  => 'Raw Baileys WhatsApp protocol message cache',
        'message_queue'          => 'Pending and processed outbound message queue',
        'message_logs'           => 'Outbound message dispatch history and delivery receipts',
        'contacts'               => 'Imported address book contacts',
        'recipient_suppressions' => 'Recipient opt-out suppression records',
        'ai_tool_invocations'    => 'AI tool call telemetry and execution logs',
        'ai_user_memory'         => 'Conversational facts learned about contacts',
        'api_request_logs'       => 'HTTP API request access logs',
        'media_assets'           => 'Uploaded media asset database records',
        'webhook_deliveries'     => 'Webhook dispatch execution history',
        'webhook_queue'          => 'Pending webhook dispatch backlog',
        'login_attempts'         => 'Authentication audit logs and throttling records',
        'password_resets'        => 'Temporary password reset security tokens',
    ];

    /**
     * Generate a complete SQL backup of the database via PDO.
     *
     * The dump is written to a `.partial` file (0600, in a 0700 directory)
     * and atomically renamed on success, so a partial dump can never be
     * mistaken for a complete one. Prefer scripts/backup.php, which wraps
     * this in encryption, a manifest, retention and offsite copy.
     *
     * @param string|null $targetDir Custom output directory (defaults to storage/backups)
     * @return array Backup metadata
     */
    public static function createSqlBackup(?string $targetDir = null): array
    {
        $startTime = microtime(true);
        $pdo = Database::pdo();
        $dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        if ($dbName === '') {
            throw new RuntimeException('Cannot create backup: No active database selected.');
        }
        $backupDir = $targetDir ?? (dirname(__DIR__, 2) . '/storage/backups');
        self::ensurePrivateDir($backupDir);

        $timestamp = gmdate('Y-m-d_His');
        $randomSuffix = bin2hex(random_bytes(4));
        $filePath = "{$backupDir}/backup_{$dbName}_{$timestamp}_{$randomSuffix}.sql";
        $partialPath = $filePath . '.partial';

        $handle = fopen($partialPath, 'xb');
        if ($handle === false) {
            throw new RuntimeException("Failed to open backup file for writing: {$partialPath}");
        }
        @chmod($partialPath, 0600);
        try {
            $meta = self::dumpDatabase($pdo, static function (string $chunk) use ($handle): void {
                self::writeChecked($handle, $chunk);
            });
            if (!fflush($handle)) {
                throw new RuntimeException('Failed flushing backup file.');
            }
            fclose($handle);
            $handle = null;
            if (!rename($partialPath, $filePath)) {
                throw new RuntimeException("Failed to finalize backup file: {$filePath}");
            }
            @chmod($filePath, 0600);
        } catch (Throwable $e) {
            if ($handle !== null) {
                fclose($handle);
            }
            @unlink($partialPath);
            throw $e;
        }

        $fileSize = filesize($filePath) ?: 0;
        return [
            'status'          => 'success',
            'file'            => $filePath,
            'filename'        => basename($filePath),
            'database'        => $dbName,
            'size_bytes'      => $fileSize,
            'size_formatted'  => self::formatBytes($fileSize),
            'tables_dumped'   => $meta['tables_dumped'],
            'rows_dumped'     => $meta['rows_dumped'],
            'duration_sec'    => round(microtime(true) - $startTime, 3),
            'table_summaries' => $meta['table_summaries'],
            'created_at'      => gmdate('c'),
        ];
    }

    public static function ensurePrivateDir(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException("Failed to create backup directory: {$dir}");
        }
        @chmod($dir, 0700);
    }

    /** @param resource $handle */
    public static function writeChecked($handle, string $data): void
    {
        $offset = 0;
        $length = strlen($data);
        while ($offset < $length) {
            $written = fwrite($handle, substr($data, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Failed writing backup file (disk full or I/O error).');
            }
            $offset += $written;
        }
    }

    /**
     * Stream a consistent SQL dump of every base table (plus views) to
     * $writer. Runs inside a REPEATABLE READ transaction started WITH
     * CONSISTENT SNAPSHOT (InnoDB), streams rows unbuffered in primary-key
     * order, and checks every write via the writer contract.
     *
     * @param callable(string):void $writer
     * @return array{tables_dumped:int,rows_dumped:int,table_summaries:array<string,int>,schema_version:?string,database:string}
     */
    public static function dumpDatabase(PDO $pdo, callable $writer): array
    {
        $dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        if ($dbName === '') {
            throw new RuntimeException('Cannot create backup: No active database selected.');
        }

        $writer(
            "-- ============================================================\n"
            . "-- WhatsGateway Automated Database Backup\n"
            . "-- Database: `{$dbName}`\n"
            . '-- Generated at: ' . gmdate('Y-m-d H:i:s') . " UTC\n"
            . '-- Server version: ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n"
            . "-- ============================================================\n\n"
            . "SET FOREIGN_KEY_CHECKS = 0;\n"
            . "SET SQL_MODE = \"NO_AUTO_VALUE_ON_ZERO\";\n"
            . "SET NAMES utf8mb4;\n"
            . "SET time_zone = \"+00:00\";\n\n"
        );

        $bufferedAttr = defined('Pdo\\Mysql::ATTR_USE_BUFFERED_QUERY')
            ? constant('Pdo\\Mysql::ATTR_USE_BUFFERED_QUERY')
            : (defined('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY') ? constant('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY') : null);
        $previousBuffered = $bufferedAttr !== null ? $pdo->getAttribute($bufferedAttr) : null;

        $totalTables = 0;
        $totalRows = 0;
        $tableSummaries = [];
        $schemaVersion = null;

        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        try {
            $tables = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")
                ->fetchAll(PDO::FETCH_NUM);
            $views = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'VIEW'")
                ->fetchAll(PDO::FETCH_NUM);

            foreach ($tables as $tableRow) {
                $table = (string) $tableRow[0];
                $totalTables++;
                $createRow = $pdo->query("SHOW CREATE TABLE `{$table}`")->fetch(PDO::FETCH_ASSOC);
                $createSql = $createRow['Create Table'] ?? null;
                if (!$createSql) {
                    continue;
                }
                $writer("--\n-- Table structure for table `{$table}`\n--\n");
                $writer("DROP TABLE IF EXISTS `{$table}`;\n" . $createSql . ";\n\n");
                $writer("--\n-- Dumping data for table `{$table}`\n--\n");

                $columns = $pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_COLUMN);
                $quotedColumns = implode(', ', array_map(
                    static fn ($col): string => "`{$col}`",
                    $columns
                ));
                $orderBy = self::primaryKeyOrderBy($pdo, $table, $columns);

                if ($bufferedAttr !== null) {
                    $pdo->setAttribute($bufferedAttr, false);
                }
                try {
                    $stmt = $pdo->query("SELECT * FROM `{$table}`{$orderBy}");
                    $rowCount = 0;
                    $values = [];
                    $valuesBytes = 0;
                    $flush = static function () use (&$values, &$valuesBytes, $writer, $table, $quotedColumns): void {
                        if ($values !== []) {
                            $writer(
                                "INSERT INTO `{$table}` ({$quotedColumns}) VALUES\n"
                                . implode(",\n", $values) . ";\n"
                            );
                            $values = [];
                            $valuesBytes = 0;
                        }
                    };
                    while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                        $escaped = [];
                        foreach ($columns as $col) {
                            $escaped[] = self::sqlLiteral($pdo, $row[$col] ?? null);
                        }
                        $tuple = '(' . implode(', ', $escaped) . ')';
                        $values[] = $tuple;
                        $valuesBytes += strlen($tuple);
                        $rowCount++;
                        if (count($values) >= 250 || $valuesBytes >= 1048576) {
                            $flush();
                        }
                    }
                    $stmt->closeCursor();
                    $flush();
                } finally {
                    if ($bufferedAttr !== null) {
                        $pdo->setAttribute($bufferedAttr, $previousBuffered ?? true);
                    }
                }
                if ($rowCount === 0) {
                    $writer("-- (Table is empty)\n");
                }
                $writer("\n");
                $tableSummaries[$table] = $rowCount;
                $totalRows += $rowCount;
            }

            foreach ($views as $viewRow) {
                $view = (string) $viewRow[0];
                $createRow = $pdo->query("SHOW CREATE VIEW `{$view}`")->fetch(PDO::FETCH_ASSOC);
                $createSql = $createRow['Create View'] ?? null;
                if ($createSql) {
                    $writer("--\n-- View `{$view}`\n--\nDROP VIEW IF EXISTS `{$view}`;\n{$createSql};\n\n");
                }
            }

            if (isset($tableSummaries['schema_migrations'])) {
                $version = $pdo->query(
                    'SELECT version FROM schema_migrations ORDER BY version DESC LIMIT 1'
                )->fetchColumn();
                $schemaVersion = $version === false ? null : (string) $version;
            }
            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (Throwable) {
                // Connection may already be gone; surface the original error.
            }
            throw $e;
        }

        $writer("-- Re-enable Foreign Key constraints\nSET FOREIGN_KEY_CHECKS = 1;\n");
        return [
            'tables_dumped' => $totalTables,
            'rows_dumped' => $totalRows,
            'table_summaries' => $tableSummaries,
            'schema_version' => $schemaVersion,
            'database' => $dbName,
        ];
    }

    /** @param string[] $columns */
    private static function primaryKeyOrderBy(PDO $pdo, string $table, array $columns): string
    {
        try {
            $stmt = $pdo->prepare(
                'SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE '
                . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = \'PRIMARY\' '
                . 'ORDER BY ORDINAL_POSITION'
            );
            $stmt->execute([$table]);
            $pk = $stmt->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable) {
            $pk = [];
        }
        $orderColumns = $pk !== [] ? $pk : array_slice($columns, 0, 1);
        if ($orderColumns === []) {
            return '';
        }
        return ' ORDER BY ' . implode(', ', array_map(
            static fn ($col): string => "`{$col}`",
            $orderColumns
        ));
    }

    private static function sqlLiteral(PDO $pdo, mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            return is_finite($value) ? sprintf('%.17G', $value) : 'NULL';
        }
        $string = (string) $value;
        // Binary / non-UTF-8 payloads go out as hex literals so blobs and
        // encrypted session data round-trip byte-for-byte.
        if (str_contains($string, "\0") || preg_match('//u', $string) !== 1) {
            return $string === '' ? "''" : '0x' . bin2hex($string);
        }
        return $pdo->quote($string);
    }

    /**
     * Purge all message tables, queues, logs, and telemetry while preserving user data.
     *
     * @param bool $dryRun When true, calculates rows without modifying database
     * @return array Cleanup statistics
     */
    public static function cleanDatabase(bool $dryRun = false): array
    {
        $startTime = microtime(true);
        $pdo = Database::pdo();

        // 1. Snapshot state of Preserved Tables
        $preservedCounts = [];
        foreach (self::PRESERVED_TABLES as $table => $description) {
            try {
                $stmt = $pdo->query("SELECT COUNT(*) FROM `{$table}`");
                $count = (int) ($stmt ? $stmt->fetchColumn() : 0);
                $preservedCounts[$table] = [
                    'description' => $description,
                    'rows'        => $count,
                    'status'      => 'PRESERVED'
                ];
            } catch (Throwable) {
                // Table might not exist yet if migrations haven't run
                $preservedCounts[$table] = [
                    'description' => $description,
                    'rows'        => 0,
                    'status'      => 'NOT_FOUND'
                ];
            }
        }

        // 2. Count and purge Cleaned Tables
        $cleanedCounts = [];
        $totalRowsCleared = 0;

        if (!$dryRun) {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        }

        foreach (self::CLEANED_TABLES as $table => $description) {
            try {
                $countStmt = $pdo->query("SELECT COUNT(*) FROM `{$table}`");
                $rowCount = (int) ($countStmt ? $countStmt->fetchColumn() : 0);

                if (!$dryRun) {
                    $pdo->exec("TRUNCATE TABLE `{$table}`");
                }

                $totalRowsCleared += $rowCount;
                $cleanedCounts[$table] = [
                    'description'  => $description,
                    'rows_cleared' => $rowCount,
                    'status'       => $dryRun ? 'WOULD_PURGE' : 'PURGED'
                ];
            } catch (Throwable $e) {
                // Fallback to DELETE FROM if TRUNCATE fails on foreign key locks
                if (!$dryRun) {
                    try {
                        $pdo->exec("DELETE FROM `{$table}`");
                        $cleanedCounts[$table] = [
                            'description'  => $description,
                            'rows_cleared' => $rowCount ?? 0,
                            'status'       => 'DELETED_FALLBACK'
                        ];
                    } catch (Throwable $inner) {
                        $cleanedCounts[$table] = [
                            'description' => $description,
                            'error'       => $inner->getMessage(),
                            'status'      => 'FAILED'
                        ];
                    }
                } else {
                    $cleanedCounts[$table] = [
                        'description' => $description,
                        'error'       => $e->getMessage(),
                        'status'      => 'NOT_FOUND'
                    ];
                }
            }
        }

        if (!$dryRun) {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }

        $duration = round(microtime(true) - $startTime, 3);

        return [
            'status'             => 'success',
            'mode'               => $dryRun ? 'dry_run' : 'executed',
            'total_rows_cleared' => $totalRowsCleared,
            'cleaned_tables'     => $cleanedCounts,
            'preserved_tables'   => $preservedCounts,
            'duration_sec'       => $duration,
            'executed_at'        => date('c')
        ];
    }

    /**
     * Clean temporary media uploads in public/uploads/ while preserving .htaccess and folder structure.
     */
    public static function cleanUploadFiles(bool $dryRun = false): array
    {
        $uploadsDir = dirname(__DIR__, 2) . '/public/uploads';
        if (!is_dir($uploadsDir)) {
            return ['status' => 'skipped', 'files_deleted' => 0, 'bytes_freed' => 0];
        }

        $deletedCount = 0;
        $bytesFreed = 0;

        $files = scandir($uploadsDir) ?: [];
        foreach ($files as $file) {
            if ($file === '.' || $file === '..' || $file === '.htaccess' || $file === '.gitkeep') {
                continue;
            }
            $fullPath = "{$uploadsDir}/{$file}";
            if (is_file($fullPath)) {
                $size = filesize($fullPath) ?: 0;
                $bytesFreed += $size;
                $deletedCount++;
                if (!$dryRun) {
                    @unlink($fullPath);
                }
            }
        }

        return [
            'status'          => 'success',
            'files_deleted'   => $deletedCount,
            'bytes_freed'     => $bytesFreed,
            'bytes_formatted' => self::formatBytes($bytesFreed),
            'mode'            => $dryRun ? 'dry_run' : 'executed'
        ];
    }

    /**
     * DB-06: Rolling automated retention cleanup.
     * Safely purges ephemeral logs, delivery receipts, expired reset tokens,
     * and processed/cancelled queue records older than the retention window (default 30 days),
     * strictly preserving all user accounts, credentials, configurations, active queues, and chats.
     *
     * @param int $retentionDays Number of days of history to retain (default 30)
     * @param bool $dryRun When true, calculates purgeable counts without deleting
     * @return array Summary of purged records per table
     */
    public static function purgeExpiredRecords(int $retentionDays = 30, bool $dryRun = false): array
    {
        $pdo = Database::pdo();
        $startTime = microtime(true);
        $retentionDays = max(1, $retentionDays);
        $results = [];
        $totalPurged = 0;

        // Table-specific retention policies
        $policies = [
            'api_request_logs' => [
                'description' => 'Historical API request audit telemetry',
                'query'       => 'DELETE FROM api_request_logs WHERE created_at < DATE_SUB(NOW(), INTERVAL ? DAY)',
                'count_query' => 'SELECT COUNT(*) FROM api_request_logs WHERE created_at < DATE_SUB(NOW(), INTERVAL ? DAY)',
                'days'        => $retentionDays,
            ],
            'webhook_deliveries' => [
                'description' => 'Historical webhook delivery records',
                'query'       => 'DELETE FROM webhook_deliveries WHERE created_at < DATE_SUB(NOW(), INTERVAL ? DAY)',
                'count_query' => 'SELECT COUNT(*) FROM webhook_deliveries WHERE created_at < DATE_SUB(NOW(), INTERVAL ? DAY)',
                'days'        => $retentionDays,
            ],
            'login_attempts' => [
                'description' => 'Expired authentication attempt logs',
                'query'       => 'DELETE FROM login_attempts WHERE attempted_at < DATE_SUB(NOW(), INTERVAL ? DAY)',
                'count_query' => 'SELECT COUNT(*) FROM login_attempts WHERE attempted_at < DATE_SUB(NOW(), INTERVAL ? DAY)',
                'days'        => min(7, $retentionDays),
            ],
            'password_resets' => [
                'description' => 'Expired password reset OTP tokens',
                'query'       => 'DELETE FROM password_resets WHERE expires_at < NOW()',
                'count_query' => 'SELECT COUNT(*) FROM password_resets WHERE expires_at < NOW()',
                'days'        => null,
            ],
            'message_queue' => [
                'description' => 'Terminal processed/failed/cancelled outbound queue messages',
                'query'       => "DELETE FROM message_queue WHERE status IN ('sent', 'delivered', 'read', 'failed', 'cancelled') AND created_at < DATE_SUB(NOW(), INTERVAL ? DAY)",
                'count_query' => "SELECT COUNT(*) FROM message_queue WHERE status IN ('sent', 'delivered', 'read', 'failed', 'cancelled') AND created_at < DATE_SUB(NOW(), INTERVAL ? DAY)",
                'days'        => $retentionDays,
            ],
            'webhook_queue' => [
                'description' => 'Terminal delivered or dead-letter webhook queue items',
                'query'       => "DELETE FROM webhook_queue WHERE status IN ('delivered', 'dead_letter') AND created_at < DATE_SUB(NOW(), INTERVAL ? DAY)",
                'count_query' => "SELECT COUNT(*) FROM webhook_queue WHERE status IN ('delivered', 'dead_letter') AND created_at < DATE_SUB(NOW(), INTERVAL ? DAY)",
                'days'        => $retentionDays,
            ],
            'media_assets' => [
                'description' => 'Expired unreferenced uploaded media records',
                'query'       => 'DELETE FROM media_assets WHERE reference_count <= 0 AND expires_at IS NOT NULL AND expires_at < NOW()',
                'count_query' => 'SELECT COUNT(*) FROM media_assets WHERE reference_count <= 0 AND expires_at IS NOT NULL AND expires_at < NOW()',
                'days'        => null,
            ],
        ];

        foreach ($policies as $table => $cfg) {
            try {
                $countStmt = $pdo->prepare($cfg['count_query']);
                if ($cfg['days'] !== null) {
                    $countStmt->execute([$cfg['days']]);
                } else {
                    $countStmt->execute();
                }
                $count = (int) $countStmt->fetchColumn();

                if (!$dryRun && $count > 0) {
                    $delStmt = $pdo->prepare($cfg['query']);
                    if ($cfg['days'] !== null) {
                        $delStmt->execute([$cfg['days']]);
                    } else {
                        $delStmt->execute();
                    }
                }

                $totalPurged += $count;
                $results[$table] = [
                    'description' => $cfg['description'],
                    'purged'      => $count,
                    'status'      => $dryRun ? 'WOULD_PURGE' : 'PURGED',
                ];
            } catch (\Throwable $e) {
                $results[$table] = [
                    'description' => $cfg['description'],
                    'purged'      => 0,
                    'error'       => $e->getMessage(),
                    'status'      => 'SKIPPED',
                ];
            }
        }

        return [
            'ok'             => true,
            'dry_run'        => $dryRun,
            'retention_days' => $retentionDays,
            'total_purged'   => $totalPurged,
            'tables'         => $results,
            'duration_ms'    => round((microtime(true) - $startTime) * 1000, 2),
        ];
    }

    /**
     * Human-readable byte formatting.
     */
    public static function formatBytes(int $bytes): string
    {
        if ($bytes <= 0) {
            return '0 B';
        }
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = (int) floor(log($bytes, 1024));
        return round($bytes / (1024 ** $i), 2) . ' ' . ($units[$i] ?? 'B');
    }
}
