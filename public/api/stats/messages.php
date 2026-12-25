<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

$user = ApiHelper::authenticateSessionOrApiKey([
    'order' => 'session_first',
    'fetch_full_user' => true,
    'rate_limit_endpoint' => 'stats',
    'required_scope' => 'read',
    'unauthorized_error' => 'Unauthorized',
]);

$userId = (int) $user['id'];
$period = (string) ($_GET['period'] ?? '24h');
$stats = get_dashboard_analytics_stats($userId, $period);

$pdo = Database::pdo();
$sessionStmt = $pdo->prepare('SELECT status, sleeping, phone, push_name FROM whatsapp_sessions WHERE user_id = ? LIMIT 1');
$sessionStmt->execute([$userId]);
$session = $sessionStmt->fetch() ?: ['status' => 'idle', 'sleeping' => 0, 'phone' => '', 'push_name' => ''];
$deviceSleeping = !empty($session['sleeping']);
$deviceHasIdentity = !empty($session['phone']) || !empty($session['push_name']);
$deviceConnected = (($session['status'] ?? 'idle') === 'connected') || ($deviceSleeping && $deviceHasIdentity);

$msgStats = message_stats($userId);
$sentCount = (int) ($msgStats['sent'] ?? 0) + (int) ($msgStats['delivered'] ?? 0) + (int) ($msgStats['read'] ?? 0);
$failedCount = (int) ($msgStats['failed'] ?? 0);
$queuedCount = (int) ($msgStats['queued'] ?? 0);
$processingCount = (int) ($msgStats['processing'] ?? 0);
$rawTotal = $sentCount + $failedCount + $queuedCount + $processingCount;
// Terminal rates only (Phase 7): queued/processing are not outcomes yet.
$terminal = obs_terminal_rates($msgStats);
$sentRate = $terminal['sent_rate'];
$failureRate = $terminal['failure_rate'];
$queueDepth = $queuedCount + $processingCount;

$apiKeys = list_api_keys($userId);
$activeApiKeyCount = count(array_filter($apiKeys, static fn (array $key): bool => ($key['status'] ?? '') === 'active'));

$apiReqStmt = $pdo->prepare('SELECT COUNT(*) FROM api_request_logs WHERE user_id = ?');
$apiReqStmt->execute([$userId]);
$apiRequestCount = (int) $apiReqStmt->fetchColumn();

$webhookStmt = $pdo->prepare('SELECT enabled, target_url FROM webhooks WHERE user_id = ? LIMIT 1');
$webhookStmt->execute([$userId]);
$webhook = $webhookStmt->fetch() ?: ['enabled' => 0, 'target_url' => ''];
$webhookEnabled = !empty($webhook['enabled']);
$webhookHost = $webhookEnabled ? (string) (parse_url((string) ($webhook['target_url'] ?? ''), PHP_URL_HOST) ?: 'Active') : '';

echo json_encode([
    'ok' => true,
    'period' => $stats['period'],
    'timeSeries' => $stats['timeSeries'],
    'byType' => $stats['byType'],
    'topChats' => $stats['topChats'],
    'totals' => $stats['totals'],
    'telemetry' => [
        'deviceConnected' => $deviceConnected,
        'deviceSleeping' => $deviceSleeping,
        'phone' => (string) ($session['phone'] ?? ''),
        'pushName' => (string) ($session['push_name'] ?? ''),
        'deliveryTotal' => $rawTotal,
        'sentRate' => $sentRate,
        'failureRate' => $failureRate,
        'sentCount' => $sentCount,
        'failedCount' => $failedCount,
        'terminalTotal' => $terminal['terminal_total'],
        'queueDepth' => $queueDepth,
        'processingCount' => $processingCount,
        'queuedCount' => $queuedCount,
        'activeApiKeyCount' => $activeApiKeyCount,
        'apiRequestCount' => $apiRequestCount,
        'webhookEnabled' => $webhookEnabled,
        'webhookHost' => $webhookHost,
    ],
]);
