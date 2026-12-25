<?php

declare(strict_types=1);

/**
 * Phase 7 observability helpers: latency percentiles, terminal delivery
 * rates, queue depth/DLQ/stuck metrics, and log sanitisation.
 *
 * Percentiles use the nearest-rank method over duration_ms samples.
 * A window/endpoint with fewer than OBS_MIN_SAMPLES samples reports
 * null percentiles with insufficient_data=true instead of pretending
 * a p99 from 3 requests means anything.
 */

const OBS_MIN_SAMPLES = 30;
const OBS_WINDOWS = ['1h' => 3600, '24h' => 86400, '7d' => 604800];

/** Nearest-rank percentile; $sortedAsc must be sorted ascending ints. */
function obs_percentile(array $sortedAsc, float $p): ?int
{
    $n = count($sortedAsc);
    if ($n === 0) {
        return null;
    }
    $rank = (int) ceil(($p / 100) * $n);
    return (int) $sortedAsc[max(0, min($n - 1, $rank - 1))];
}

/** Summarise one duration sample set. */
function obs_latency_summary(array $durationsMs): array
{
    $values = array_values(array_filter(array_map('intval', $durationsMs), static fn (int $v): bool => $v >= 0));
    sort($values, SORT_NUMERIC);
    $n = count($values);
    if ($n < OBS_MIN_SAMPLES) {
        return ['n' => $n, 'p50' => null, 'p95' => null, 'p99' => null, 'insufficient_data' => true];
    }
    return [
        'n' => $n,
        'p50' => obs_percentile($values, 50),
        'p95' => obs_percentile($values, 95),
        'p99' => obs_percentile($values, 99),
        'insufficient_data' => false,
    ];
}

/**
 * Per-endpoint latency + error rate for each window.
 * $userId null = global (metrics endpoint); otherwise tenant-scoped (audit).
 * Duration samples are capped at the newest 50k rows per window so a
 * metrics scrape can never become a table scan amplifier.
 */
function obs_endpoint_stats(PDO $pdo, ?int $userId): array
{
    $out = [];
    foreach (OBS_WINDOWS as $label => $seconds) {
        $cutoff = gmdate('Y-m-d H:i:s', time() - $seconds);
        $where = 'created_at >= ?';
        $params = [$cutoff];
        if ($userId !== null) {
            $where .= ' AND user_id = ?';
            $params[] = $userId;
        }
        $agg = $pdo->prepare(
            "SELECT endpoint, COUNT(*) AS total,
                    SUM(CASE WHEN status_code >= 400 THEN 1 ELSE 0 END) AS errors
             FROM api_request_logs WHERE {$where} GROUP BY endpoint"
        );
        $agg->execute($params);
        $endpoints = [];
        foreach ($agg->fetchAll() as $row) {
            $total = (int) $row['total'];
            $errors = (int) $row['errors'];
            $endpoints[(string) $row['endpoint']] = [
                'requests' => $total,
                'errors' => $errors,
                'error_rate' => $total > 0 ? round($errors / $total, 4) : 0.0,
                'latency' => obs_latency_summary([]),
            ];
        }
        $samples = $pdo->prepare(
            "SELECT endpoint, duration_ms FROM api_request_logs
             WHERE {$where} AND duration_ms IS NOT NULL ORDER BY id DESC LIMIT 50000"
        );
        $samples->execute($params);
        $byEndpoint = [];
        foreach ($samples->fetchAll() as $row) {
            $byEndpoint[(string) $row['endpoint']][] = (int) $row['duration_ms'];
        }
        foreach ($byEndpoint as $endpoint => $durations) {
            if (isset($endpoints[$endpoint])) {
                $endpoints[$endpoint]['latency'] = obs_latency_summary($durations);
            }
        }
        ksort($endpoints);
        $out[$label] = $endpoints;
    }
    return $out;
}

/**
 * Terminal delivery rates: only finished messages count. Queued and
 * processing rows are not failures or successes yet, so including them
 * (the old failureRate) understated failure whenever a backlog existed.
 * Success = sent/delivered/read, failure = failed.
 */
function obs_terminal_rates(array $stats): array
{
    $success = (int) ($stats['sent'] ?? 0) + (int) ($stats['delivered'] ?? 0) + (int) ($stats['read'] ?? 0);
    $failed = (int) ($stats['failed'] ?? 0);
    $terminal = $success + $failed;
    return [
        'terminal_total' => $terminal,
        'success_count' => $success,
        'failed_count' => $failed,
        'sent_rate' => $terminal > 0 ? (int) round(($success / $terminal) * 100) : 0,
        'failure_rate' => $terminal > 0 ? (int) round(($failed / $terminal) * 100) : 0,
    ];
}

/** Webhook terminal rates: delivered vs failed/dead_letter. */
function obs_webhook_terminal_rates(PDO $pdo, ?int $userId = null): array
{
    $where = $userId !== null ? 'WHERE user_id = ?' : '';
    $stmt = $pdo->prepare("SELECT status, COUNT(*) AS total FROM webhook_queue {$where} GROUP BY status");
    $stmt->execute($userId !== null ? [$userId] : []);
    $counts = [];
    foreach ($stmt->fetchAll() as $row) {
        $counts[(string) $row['status']] = (int) $row['total'];
    }
    $delivered = $counts['delivered'] ?? 0;
    $failed = ($counts['failed'] ?? 0) + ($counts['dead_letter'] ?? 0);
    $terminal = $delivered + $failed;
    return [
        'counts' => $counts,
        'terminal_total' => $terminal,
        'delivered_count' => $delivered,
        'failed_count' => $failed,
        'failure_rate' => $terminal > 0 ? round($failed / $terminal, 4) : 0.0,
    ];
}

/**
 * Queue depth / DLQ / oldest / stuck snapshot (global operational
 * counts only, no tenant data). Stuck = processing with a lock older
 * than 10 minutes (lease expiry should have reclaimed it).
 */
function obs_queue_metrics(PDO $pdo): array
{
    $snapshot = static function (string $table) use ($pdo): array {
        $counts = [];
        foreach ($pdo->query("SELECT status, COUNT(*) AS total FROM {$table} GROUP BY status") as $row) {
            $counts[(string) $row['status']] = (int) $row['total'];
        }
        $oldest = $pdo->query(
            "SELECT MIN(created_at) FROM {$table} WHERE status IN ('queued','processing')"
        )->fetchColumn();
        $stuck = (int) $pdo->query(
            "SELECT COUNT(*) FROM {$table}
             WHERE status = 'processing' AND locked_at IS NOT NULL
               AND locked_at < DATE_SUB(NOW(), INTERVAL 10 MINUTE)"
        )->fetchColumn();
        return [
            'counts' => $counts,
            'depth' => (int) ($counts['queued'] ?? 0) + (int) ($counts['processing'] ?? 0),
            'oldest_pending_at' => $oldest ?: null,
            'oldest_pending_age_seconds' => $oldest ? max(0, time() - strtotime((string) $oldest . ' UTC')) : null,
            'stuck_processing' => $stuck,
        ];
    };
    $message = $snapshot('message_queue');
    $webhook = $snapshot('webhook_queue');
    $message['dead_letter'] = (int) ($message['counts']['failed'] ?? 0);
    $webhook['dead_letter'] = (int) ($webhook['counts']['dead_letter'] ?? 0);
    return ['message' => $message, 'webhook' => $webhook];
}

/** Mask a phone/JID to last 4 digits for logs: +91••••••3210 style. */
function obs_mask_phone(string $value): string
{
    $digits = preg_replace('/\D+/', '', $value) ?? '';
    if (strlen($digits) <= 4) {
        return '••••';
    }
    return str_repeat('•', max(2, strlen($digits) - 4)) . substr($digits, -4);
}

/**
 * Sanitise an error string before it is stored/logged: cap length,
 * strip secret-shaped values, mask long digit runs (phones) to last 4.
 */
function obs_sanitize_error(?string $error): ?string
{
    if ($error === null || trim($error) === '') {
        return null;
    }
    $out = preg_replace('/(authorization|token|password|passwd|secret|api[_-]?key)(["\']?\s*[:=]\s*["\']?)[^\s,"\']+/i', '$1$2[redacted]', $error) ?? $error;
    $out = preg_replace('/\b(?:wa_live_|sk-|ghp_|xox[baprs]-)[A-Za-z0-9_\-]{8,}\b/', '[redacted]', $out) ?? $out;
    $out = preg_replace_callback('/\+?\d[\d\s\-]{8,}\d/', static fn (array $m): string => obs_mask_phone($m[0]), $out) ?? $out;
    $out = trim(preg_replace('/\s+/', ' ', $out) ?? $out);
    return strlen($out) > 500 ? substr($out, 0, 500) . '…' : $out;
}

/** Metrics endpoint auth: dedicated token, else the worker token. */
function obs_metrics_authorized(?string $presented, ?string $expected): bool
{
    if ($presented === null || $presented === '' || $expected === null || $expected === '') {
        return false;
    }
    return hash_equals($expected, $presented);
}
