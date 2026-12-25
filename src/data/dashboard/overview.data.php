<?php
declare(strict_types=1);

['session' => $session, 'deviceSleeping' => $deviceSleeping, 'deviceHasIdentity' => $deviceHasIdentity, 'deviceConnected' => $deviceConnected] = DashboardContext::deviceSession((int) $user['id']);

$ownWhatsAppNumber = preg_replace('/\D+/', '', (string) ($session['phone'] ?? ''));
$apiKeys = list_api_keys((int) $user['id']);
$activeApiKeyCount = count(array_filter($apiKeys, static fn (array $key): bool => ($key['status'] ?? '') === 'active'));

$stats = message_stats((int) $user['id']);
$messages = recent_messages((int) $user['id']);
$totalQueueMessages = count_messages((int) $user['id']);

$sentCount = (int) ($stats['sent'] ?? 0) + (int) ($stats['delivered'] ?? 0) + (int) ($stats['read'] ?? 0);
$failedCount = (int) ($stats['failed'] ?? 0);
$queuedCount = (int) ($stats['queued'] ?? 0);
$processingCount = (int) ($stats['processing'] ?? 0);
$rawDeliveryTotal = $sentCount + $failedCount + $queuedCount + $processingCount;
$deliveryTotal = $rawDeliveryTotal;
// Terminal rates only (Phase 7): queued/processing are not outcomes yet.
$terminalRates = obs_terminal_rates($stats);
$sentRate = $terminalRates['sent_rate'];
$failureRate = $terminalRates['failure_rate'];
$queueDepth = $queuedCount + $processingCount;

$apiRequestCountStmt = $pdo->prepare('SELECT COUNT(*) FROM api_request_logs WHERE user_id = ?');
$apiRequestCountStmt->execute([(int) $user['id']]);
$apiRequestCount = (int) $apiRequestCountStmt->fetchColumn();

$webhookStmt = $pdo->prepare('SELECT * FROM webhooks WHERE user_id = ? LIMIT 1');
$webhookStmt->execute([$user['id']]);
$webhook = $webhookStmt->fetch() ?: ['enabled' => 0, 'target_url' => '', 'secret' => ''];
$webhookEnabled = !empty($webhook['enabled']);

$readySignals = 1 + ($deviceConnected ? 1 : 0) + ($webhookEnabled ? 1 : 0) + ($queueDepth === 0 ? 1 : 0);
$readinessScore = (int) round(($readySignals / 4) * 100);
$lastActivity = $messages[0]['created_at'] ?? 'No activity yet';
$nextAction = $deviceConnected ? 'Send test message' : 'Pair WhatsApp device';
$nextActionUrl = $deviceConnected ? base_url('index.php?page=queue') : base_url('index.php?page=device');

// Preload 7-day message analytics for instant chart rendering
$initialPeriod = '7d';
$chartStats = get_dashboard_analytics_stats((int) $user['id'], $initialPeriod);
