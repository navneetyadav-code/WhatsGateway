<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

ApiHelper::sendSecurityHeaders();
header('Cache-Control: no-store, no-cache, must-revalidate');

// Phase 7 probe split (additive): ?probe=liveness answers "process is up"
// without touching DB/worker (safe for frequent container probes);
// ?probe=readiness and the default keep the full dependency check below.
if (($_GET['probe'] ?? '') === 'liveness') {
    request_id_send_header();
    echo json_encode([
        'ok' => true,
        'status' => 'alive',
        'probe' => 'liveness',
        'timestamp' => date('c'),
        'service' => 'whatsapp-api-hub',
        'version' => (string) (app_config('app.version') ?: 'dev'),
        'build_sha' => (string) (app_config('app.build_sha') ?: ''),
        'request_id' => request_id_current(),
    ]);
    exit;
}

$worker = worker_request('GET', 'health');
$workerOk = worker_health_ready($worker);
// Keep identical to worker/http-routes.mjs REQUIRED_TABLES.
$requiredTables = [
    'users', 'api_keys', 'api_request_logs', 'contacts',
    'login_attempts', 'message_logs', 'message_queue', 'password_resets',
    'webhooks', 'webhook_queue', 'webhook_deliveries', 'whatsapp_sessions',
    'whatsapp_auth_keys', 'chat_conversations', 'chat_messages',
    'ai_email_rules', 'ai_email_rule_audit_log', 'ai_email_rule_eval_state',
    'api_idempotency_keys', 'meta_templates',
];
$schemaVersion = null;
$queueCounts = ['message' => [], 'webhook' => []];
$databaseOk = false;
$databaseConnected = false;
$databasePingMs = null;
$missingTables = $requiredTables;

// OPS-01: High-performance lightweight health monitoring.
// Uses fast SELECT 1 ping and caches schema validation for 60 seconds to prevent
// information_schema table locks and CPU exhaustion from frequent container liveness probes.
$isFullCheck = isset($_GET['full']);
$schemaCacheFile = sys_get_temp_dir() . '/whats_schema_health.json';
$schemaCacheTtl = 60;

try {
    $pdo = Database::pdo();
    $pingStartedAt = microtime(true);
    $pdo->query('SELECT 1')->fetch();
    $databasePingMs = (int) round((microtime(true) - $pingStartedAt) * 1000);
    $databaseConnected = true;

    $cached = null;
    if (!$isFullCheck && file_exists($schemaCacheFile) && (time() - filemtime($schemaCacheFile) < $schemaCacheTtl)) {
        $cached = json_decode((string) file_get_contents($schemaCacheFile), true);
    }

    if (is_array($cached) && isset($cached['missing_tables'], $cached['database_ok'])) {
        $missingTables = $cached['missing_tables'];
        $databaseOk = (bool) $cached['database_ok'];
        $schemaVersion = $cached['schema_version'] ?? null;
        $queueCounts = $cached['queues'] ?? $queueCounts;
    } else {
        $databaseName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        if ($databaseName !== '') {
            $statement = $pdo->query(
                'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()'
            );
            $existingTables = $statement->fetchAll(PDO::FETCH_COLUMN);
            $missingTables = array_values(array_diff($requiredTables, $existingTables));
            $databaseOk = $missingTables === [];

            if (in_array('schema_migrations', $existingTables, true)) {
                try {
                    $schemaVersion = $pdo->query('SELECT version FROM schema_migrations ORDER BY version DESC LIMIT 1')->fetchColumn() ?: null;
                } catch (Throwable) {
                    $schemaVersion = null;
                }
            }
            // Global operational counts only (no tenant data), cached
            // with the schema check.
            try {
                foreach ($pdo->query("SELECT status, COUNT(*) AS total FROM message_queue WHERE status IN ('queued','processing','failed') GROUP BY status") as $row) {
                    $queueCounts['message'][$row['status']] = (int) $row['total'];
                }
                foreach ($pdo->query("SELECT status, COUNT(*) AS total FROM webhook_queue WHERE status IN ('queued','processing','dead_letter') GROUP BY status") as $row) {
                    $queueCounts['webhook'][$row['status']] = (int) $row['total'];
                }
            } catch (Throwable) {
                // Counts are best-effort health detail.
            }

            if ($databaseOk) {
                @file_put_contents($schemaCacheFile, json_encode([
                    'database_ok' => true,
                    'missing_tables' => [],
                    'schema_version' => $schemaVersion,
                    'queues' => $queueCounts,
                    'checked_at' => time(),
                ]), LOCK_EX);
            }
        }
    }
} catch (Throwable $error) {
    log_json('error', 'health_database_probe_failed', ['error_class' => get_class($error)]);
}

// Backup staleness only degrades health when backups are enabled/scheduled.
$backupHealth = BackupManager::healthStatus(
    BackupConfig::normalize((array) app_config('backup'), dirname(__DIR__, 2))
);
$ok = $workerOk && $databaseOk && $backupHealth['ok'];
$status = $ok ? 200 : 503;

http_response_code($status);

$isProductionHttp = (PHP_SAPI !== 'cli' && app_config('app.env') === 'production');
$exposedMissingTables = $isProductionHttp ? [] : $missingTables;

request_id_send_header();
echo json_encode([
    'ok' => $ok,
    'probe' => 'readiness',
    'status' => $ok ? 'healthy' : 'degraded',
    'timestamp' => date('c'),
    'service' => 'whatsapp-api-hub',
    'version' => (string) (app_config('app.version') ?: 'dev'),
    'build_sha' => (string) (app_config('app.build_sha') ?: ''),
    'schema_version' => $schemaVersion,
    // PHP has no long-lived process uptime under FPM; null is honest.
    'uptime_seconds' => null,
    'queues' => $queueCounts,
    'request_id' => request_id_current(),
    'database' => [
        'ok' => $databaseOk,
        'connected' => $databaseConnected,
        'ping_ms' => $databasePingMs,
        'schema_ready' => $databaseOk,
        'missing_tables' => $exposedMissingTables,
        'missing_table_count' => count($missingTables),
    ],
    'backup' => $backupHealth,
    'worker' => [
        'ok' => $workerOk,
        'status_code' => $worker['status_code'] ?? $worker['status'] ?? null,
        'service' => $worker['service'] ?? null,
        'error' => $workerOk ? null : 'Worker is not reachable or its database is not ready.',
    ],
]);
