<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

ApiHelper::sendSecurityHeaders();
$user = require_auth();
$action = $_POST['action'] ?? $_GET['action'] ?? 'status';

$stateChangingActions = ['start', 'logout', 'sleep', 'wake', 'send-test', 'pair-code'];
if (in_array($action, $stateChangingActions, true)) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        json_response(['ok' => false, 'error' => 'Method not allowed. Use POST.'], 405);
    }
    verify_csrf();
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
}

$userId = (int) $user['id'];

if ($action === 'start') {
    $allowNewDevices = (bool) app_config('app.allow_new_devices');

    if (!$allowNewDevices && !is_owner($user)) {
        json_response([
            'ok' => false,
            'error' => (string) (app_config('app.restricted_notice') ?: 'New device linking is disabled on this instance.'),
        ], 403);
    }

    $input = request_json();
    $reauthInput = !empty($input) ? $input : $_POST;
    $reauth = verify_action_reauth($userId, (string) ($user['email'] ?? ''), $reauthInput, $_SESSION);
    if (!$reauth['ok']) {
        json_response(['ok' => false, 'requires_reauth' => true, 'error' => $reauth['error']], 403);
    }
    sync_session_status($userId, [
        'state' => 'connecting',
        'sleeping' => false,
        'error' => null,
    ]);

    $response = worker_request('POST', "sessions/{$userId}/start");
    if (!empty($response['ok'])) {
        sync_session_status($userId, $response['session'] ?? []);
    }
    json_response($response, !empty($response['ok']) ? 200 : 502);
}

if ($action === 'pair-code') {
    $allowNewDevices = (bool) app_config('app.allow_new_devices');

    if (!$allowNewDevices && !is_owner($user)) {
        json_response([
            'ok' => false,
            'error' => (string) (app_config('app.restricted_notice') ?: 'New device linking is disabled on this instance.'),
        ], 403);
    }

    $input = request_json();
    $reauthInput = !empty($input) ? $input : $_POST;
    $reauth = verify_action_reauth($userId, (string) ($user['email'] ?? ''), $reauthInput, $_SESSION);
    if (!$reauth['ok']) {
        json_response(['ok' => false, 'requires_reauth' => true, 'error' => $reauth['error']], 403);
    }
    $phone = trim((string) ($input['phone'] ?? $input['phoneNumber'] ?? $_POST['phone'] ?? ''));
    $cleanPhone = preg_replace('/\D+/', '', $phone);

    // Automatically prepend DEFAULT_COUNTRY_CODE if a local 10-digit (or 0-prefixed 11-digit) number was sent
    $defaultDial = default_country_dial_code();
    if (!str_starts_with($phone, '+') && !str_starts_with($phone, '00')) {
        if (strlen($cleanPhone) === 11 && str_starts_with($cleanPhone, '0')) {
            $cleanPhone = $defaultDial . substr($cleanPhone, 1);
        } elseif (strlen($cleanPhone) === 10) {
            $cleanPhone = $defaultDial . $cleanPhone;
        }
    } elseif (str_starts_with($cleanPhone, '00')) {
        $cleanPhone = substr($cleanPhone, 2);
    }

    if (strlen($cleanPhone) < 8 || strlen($cleanPhone) > 15) {
        json_response([
            'ok' => false,
            'error' => 'Please provide a valid phone number with country code (8 to 15 digits).',
        ], 422);
    }

    sync_session_status($userId, [
        'state' => 'connecting',
        'sleeping' => false,
        'error' => null,
    ]);

    $response = worker_request('POST', "sessions/{$userId}/pair-code", ['phone' => $cleanPhone], 30);
    if (!empty($response['ok'])) {
        sync_session_status($userId, $response['session'] ?? []);
    }
    json_response($response, !empty($response['ok']) ? 200 : 502);
}

if ($action === 'logout') {
    $response = worker_request('POST', "sessions/{$userId}/logout", [], 5);

    try {
        $pdo = Database::pdo();
        $pdo->prepare(
            "UPDATE whatsapp_sessions SET status = 'idle', sleeping = 0, phone = NULL, push_name = NULL, last_error = NULL, reachout_timelock_active = 0 WHERE user_id = ?"
        )->execute([$userId]);
    } catch (Throwable) {}

    $localAuthDir = whatsapp_session_dir($userId);
    if (is_dir($localAuthDir)) {
        @array_map('unlink', glob("{$localAuthDir}/*") ?: []);
        @rmdir($localAuthDir);
    }

    if (empty($response['ok'])) {
        $response = [
            'ok' => true,
            'session' => [
                'userId' => (string) $userId,
                'state' => 'idle',
                'sleeping' => false,
                'phone' => null,
                'pushName' => null,
                'qr' => null,
                'hasQr' => false,
            ],
        ];
    } else {
        sync_session_status($userId, $response['session'] ?? ['state' => 'idle']);
    }
    json_response($response, 200);
}

if ($action === 'sleep') {
    $response = worker_request('POST', "sessions/{$userId}/sleep");
    if (!empty($response['ok'])) {
        sync_session_status($userId, $response['session'] ?? ['state' => 'idle']);
    }
    json_response($response, !empty($response['ok']) ? 200 : 502);
}

if ($action === 'wake') {
    $response = worker_request('POST', "sessions/{$userId}/wake");
    if (!empty($response['ok'])) {
        sync_session_status($userId, $response['session'] ?? []);
    }
    json_response($response, !empty($response['ok']) ? 200 : 502);
}

if ($action === 'status') {
    $response = worker_request('GET', "sessions/{$userId}/status");
    if (!empty($response['ok']) && isset($response['session'])) {
        sync_session_status($userId, $response['session']);
    }

    $pdo = Database::pdo();
    $stmt = $pdo->prepare('SELECT status, phone, push_name, connected_at, updated_at FROM whatsapp_sessions WHERE user_id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $dbSession = $stmt->fetch() ?: [];

    $isWorkerOk = !empty($response['ok']);
    $payload = [
        'ok' => $isWorkerOk,
        'session' => array_merge($dbSession, $response['session'] ?? []),
    ];
    if (!$isWorkerOk) {
        $payload['error'] = (string) ($response['error'] ?? 'WhatsApp worker is offline or unreachable.');
    }
    json_response($payload);
}

if ($action === 'queue-status') {
    $page = max(1, (int) ($_GET['p'] ?? 1));
    $perPage = 20;
    // Optional presentation filter, same groups as the queue page pills.
    // Defaults (all, no search) return exactly what this endpoint always did.
    $queueStatus = (string) ($_GET['status'] ?? 'all');
    if (!in_array($queueStatus, ['all', 'queued', 'sent', 'failed'], true)) {
        $queueStatus = 'all';
    }
    $queueSearch = trim((string) ($_GET['q'] ?? ''));

    $stats = message_stats($userId);
    [$queueMessages, $totalMessages, $totalPages, $page] = queue_list_page($userId, $queueStatus, $queueSearch, $page, $perPage);
    foreach ($queueMessages as &$queueMessage) {
        // Pre-formatted in the user's timezone so JS never renders raw UTC.
        $queueMessage['created_at_display'] = format_user_time($queueMessage['created_at'] ?? '', 'M j, Y H:i:s T', $user);
        $queueMessage['created_time_display'] = format_user_time($queueMessage['created_at'] ?? '', 'H:i:s T', $user);
    }
    unset($queueMessage);

    json_response([
        'ok' => true,
        'stats' => $stats,
        'pagination' => [
            'current_page' => $page,
            'per_page' => $perPage,
            'total_messages' => $totalMessages,
            'total_pages' => $totalPages,
        ],
        'messages' => $queueMessages,
    ]);
}

json_response(['ok' => false, 'error' => 'Invalid action.'], 400);
