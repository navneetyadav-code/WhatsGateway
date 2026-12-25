<?php
declare(strict_types=1);
/**
 * Phase 7 observability (offline, synthetic): percentile fixture,
 * terminal rates, sanitisation/masking, metrics auth, duration logging
 * against an in-memory sqlite stand-in for api_request_logs.
 */
$root = dirname(__DIR__);
require_once $root . '/src/lib/Observability.php';
$fail = 0;
function check(bool $ok, string $msg): void { global $fail; echo ($ok ? "ok - " : "FAIL - ") . $msg . "\n"; if (!$ok) $fail++; }

// Percentile fixture: 1..100 ms -> nearest-rank p50=50 p95=95 p99=99.
$summary = obs_latency_summary(range(1, 100));
check($summary['n'] === 100 && $summary['p50'] === 50 && $summary['p95'] === 95 && $summary['p99'] === 99, 'percentile fixture 1..100');
check($summary['insufficient_data'] === false, 'n=100 is sufficient');
$small = obs_latency_summary([10, 20, 30]);
check($small['insufficient_data'] === true && $small['p95'] === null, 'n<30 reports insufficient_data, null percentiles');
check(obs_percentile([], 95) === null, 'empty percentile is null');

// Terminal rates exclude queued/processing.
$rates = obs_terminal_rates(['sent' => 80, 'delivered' => 10, 'read' => 0, 'failed' => 10, 'queued' => 900, 'processing' => 100]);
check($rates['terminal_total'] === 100 && $rates['sent_rate'] === 90 && $rates['failure_rate'] === 10, 'terminal rates ignore backlog');
check(obs_terminal_rates([])['failure_rate'] === 0, 'empty terminal rates are zero');

// Sanitisation: secrets stripped, phones masked to last 4, cap applied.
$dirty = 'failed for +91 98765 43210 token=supersecretvalue api_key: wa_live_abcdefgh12345678';
$clean = obs_sanitize_error($dirty) ?? '';
check(!str_contains($clean, 'supersecretvalue') && !str_contains($clean, 'wa_live_'), 'secrets stripped from error');
check(str_contains($clean, '3210') && !str_contains($clean, '98765'), 'phone masked to last 4');
check(strlen(obs_sanitize_error(str_repeat('x', 900)) ?? '') <= 503, 'error capped at 500 chars');
check(obs_sanitize_error('') === null && obs_sanitize_error(null) === null, 'empty error becomes null');
check(obs_mask_phone('919876543210') === '••••••••3210', 'mask_phone last4');

// Metrics auth.
check(obs_metrics_authorized('abc', 'abc') === true, 'metrics token match');
check(obs_metrics_authorized('abc', 'abd') === false, 'metrics token mismatch');
check(obs_metrics_authorized('', 'abc') === false && obs_metrics_authorized('abc', '') === false, 'empty metrics token never authorizes');

// Duration + method + nullable user logging against sqlite.
if (extension_loaded('pdo_sqlite')) {
    // Minimal stand-ins for bootstrap helpers log_api_request relies on.
    if (!function_exists('request_id_current')) {
        function request_id_current(): string { return 'test-request-id-1234'; }
    }
    if (!function_exists('client_ip')) {
        function client_ip(): string { return '127.0.0.1'; }
    }
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE api_request_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NULL, api_key_id INTEGER NULL, endpoint TEXT, method TEXT, ip_address TEXT, status_code INTEGER, duration_ms INTEGER NULL, request_id TEXT, error_message TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
    // Extract just log_api_request + unauthenticated helper from MessageQueue.php
    // without loading the whole file (it needs full bootstrap).
    $src = (string) file_get_contents($root . '/src/lib/MessageQueue.php');
    $start = strpos($src, 'function log_api_request(');
    $end = strpos($src, 'function message_stats(');
    check($start !== false && $end !== false && $end > $start, 'log_api_request present in MessageQueue.php');
    eval(substr($src, $start, $end - $start));
    $_SERVER['REQUEST_TIME_FLOAT'] = microtime(true) - 0.05;
    $_SERVER['REQUEST_METHOD'] = 'post';
    log_api_request(7, 3, 'send', 200, null, $pdo);
    $row = $pdo->query('SELECT * FROM api_request_logs ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    check((int) $row['user_id'] === 7 && $row['method'] === 'POST', 'method captured uppercased');
    check($row['duration_ms'] !== null && (int) $row['duration_ms'] >= 40, 'duration_ms captured from REQUEST_TIME_FLOAT');
    check($row['error_message'] === null, 'success stores no error_message');
    log_api_request(null, null, 'send', 401, 'bad token=supersecretvalue for 919876543210', $pdo);
    $row = $pdo->query('SELECT * FROM api_request_logs ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    check($row['user_id'] === null && (int) $row['status_code'] === 401, '401 logged with NULL user');
    check(!str_contains((string) $row['error_message'], 'supersecretvalue'), 'stored error sanitised');
    // Endpoint stats over the fixture rows (sqlite date strings are UTC-ish;
    // created_at default is UTC in sqlite, cutoff uses gmdate).
    $stats = obs_endpoint_stats($pdo, null);
    check(isset($stats['1h']['send']) && $stats['1h']['send']['requests'] === 2, 'endpoint stats count window requests');
    check(abs($stats['1h']['send']['error_rate'] - 0.5) < 0.001, 'endpoint error rate windowed');
    check($stats['1h']['send']['latency']['insufficient_data'] === true, 'small sample latency insufficient');
} else {
    echo "ok - pdo_sqlite unavailable, duration-log fixture skipped\n";
}

// Migration + schema carry the Phase 7 columns/index.
$migration = (string) file_get_contents($root . '/migrations/057_phase7_observability.sql');
check(str_contains($migration, 'duration_ms') && str_contains($migration, 'idx_api_request_logs_endpoint_created_duration'), 'migration 057 adds duration + index');
check(str_contains($migration, 'MODIFY `user_id` bigint(20) unsigned DEFAULT NULL'), 'migration 057 nullable user_id');
$schema = (string) file_get_contents($root . '/schema.sql');
check(str_contains($schema, '`duration_ms` int(10) unsigned DEFAULT NULL'), 'schema.sql has duration_ms');
check(str_contains($schema, 'idx_api_request_logs_endpoint_created_duration'), 'schema.sql has endpoint/duration index');

// Widened 401 logging + info-not-error.
check(str_contains((string) file_get_contents($root . '/src/lib/ApiHelper.php'), 'log_api_request_unauthenticated'), 'ApiHelper logs 401s');
check(str_contains((string) file_get_contents($root . '/public/api/send.php'), "log_api_request_unauthenticated('send')"), 'send.php logs 401');
$contacts = (string) file_get_contents($root . '/public/api/contacts.php');
check(!str_contains($contacts, 'Listed ') && !str_contains($contacts, 'Upserted'), 'contacts info strings no longer stored as errors');
check(is_file($root . '/public/api/metrics.php'), 'metrics endpoint exists');
check(str_contains((string) file_get_contents($root . '/public/api/health.php'), "probe'] ?? '') === 'liveness'"), 'health liveness split');
check(is_file($root . '/docs/observability.md'), 'docs/observability.md exists');

exit($fail > 0 ? 1 : 0);
