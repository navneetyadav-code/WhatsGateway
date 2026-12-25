<?php

declare(strict_types=1);

/**
 * Internal-only metrics (Phase 7). Not a public status page: requires
 * X-Metrics-Token (or Authorization: Bearer) matching METRICS_TOKEN,
 * falling back to the worker token so existing deployments work without
 * new config. Global operational counts only — no tenant data, no
 * phone numbers, no message bodies.
 */

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

ApiHelper::sendSecurityHeaders();
header('Cache-Control: no-store, no-cache, must-revalidate');

$expected = trim((string) (getenv('METRICS_TOKEN') ?: ''));
if ($expected === '') {
    $expected = trim((string) app_config('security.worker_token'));
}
$presented = trim((string) ($_SERVER['HTTP_X_METRICS_TOKEN'] ?? ''));
if ($presented === '') {
    $auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    if (str_starts_with($auth, 'Bearer ')) {
        $presented = trim(substr($auth, 7));
    }
}
if (!obs_metrics_authorized($presented, $expected)) {
    http_response_code(401);
    request_id_send_header();
    echo json_encode(['ok' => false, 'error' => 'Metrics token required.']);
    exit;
}

$startedAt = microtime(true);
$dbPingMs = null;
$databaseOk = false;
$queues = null;
$endpointStats = [];
$webhookRates = null;
try {
    $pdo = Database::pdo();
    $pingStart = microtime(true);
    $pdo->query('SELECT 1')->fetch();
    $dbPingMs = (int) round((microtime(true) - $pingStart) * 1000);
    $databaseOk = true;
    // Each section isolated: a pre-migration-057 DB (no duration_ms)
    // still returns queue/worker metrics instead of a blanket 503.
    try { $queues = obs_queue_metrics($pdo); } catch (Throwable) {}
    try { $endpointStats = obs_endpoint_stats($pdo, null); } catch (Throwable) {}
    try { $webhookRates = obs_webhook_terminal_rates($pdo, null); } catch (Throwable) {}
} catch (Throwable $error) {
    log_json('error', 'metrics_database_probe_failed', ['error_class' => get_class($error)]);
}

$worker = worker_request('GET', 'metrics', [], 5);
$workerMetrics = ($worker['ok'] ?? false) ? ($worker['metrics'] ?? null) : null;

http_response_code($databaseOk ? 200 : 503);
request_id_send_header();
echo json_encode([
    'ok' => $databaseOk,
    'timestamp' => date('c'),
    'service' => 'whatsapp-api-hub',
    'version' => (string) (app_config('app.version') ?: 'dev'),
    'build_sha' => (string) (app_config('app.build_sha') ?: ''),
    'request_id' => request_id_current(),
    'database' => ['ok' => $databaseOk, 'ping_ms' => $dbPingMs],
    'queues' => $queues,
    'api' => ['endpoints_by_window' => $endpointStats],
    'webhooks' => $webhookRates,
    'worker' => [
        'ok' => (bool) ($worker['ok'] ?? false),
        'metrics' => $workerMetrics,
    ],
    'metrics_duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
]);
