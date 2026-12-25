<?php

declare(strict_types=1);

require_once __DIR__ . '/_auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'error' => 'Method not allowed. Use POST.'], 405);
}

$user = get_chat_authenticated_user();
$userId = (int) $user['id'];
$pdo = Database::pdo();

$data = request_json();
if (empty($data)) {
    $data = $_POST;
}

$rawPhone = trim((string) ($data['phone'] ?? $data['to'] ?? ''));
if ($rawPhone === '') {
    json_response(['ok' => false, 'error' => 'Recipient "phone" is required.'], 422);
}

$phone = normalize_chat_phone($rawPhone, $userId);
if (strlen($phone) < 10) {
    json_response(['ok' => false, 'error' => 'Recipient "phone" must have at least 10 digits.'], 422);
}
$message = trim((string) ($data['message'] ?? $data['body'] ?? $data['text'] ?? ''));
$autoPauseBot = !isset($data['auto_pause_bot']) || (bool) $data['auto_pause_bot'];

// 1. Optional media attachment handling
$attachment = null;
try {
    $attachment = parse_api_media_payload($data, $_FILES ?? []);
} catch (Throwable $e) {
    json_response(['ok' => false, 'error' => 'Media attachment error: ' . $e->getMessage()], 422);
}

if ($message === '' && $attachment === null) {
    json_response(['ok' => false, 'error' => 'Either "message" text or a media attachment is required.'], 422);
}

$messageType = $attachment ? ($attachment['type'] ?? 'document') : 'text';
$mediaUrl = null;
if ($attachment !== null && !empty($attachment['path'])) {
    $mediaUrl = media_secure_url((string) $attachment['path'], $userId);
}
$messagePreview = $message !== '' ? $message : "[{$messageType}]";

// Idempotency claim before any conversation/message/queue writes.
$idempotencyKey = null;
try {
    $idempotencyKey = idempotency_key_from_request($data);
} catch (InvalidArgumentException $e) {
    json_response(['ok' => false, 'error' => $e->getMessage()], 422);
}
if ($idempotencyKey !== null) {
    $claimHash = idempotency_canonical_hash([
        'phone' => $phone, 'message' => $message, 'type' => $messageType,
        'auto_pause_bot' => $autoPauseBot,
        'attachment' => $attachment === null ? null : array_filter([
            'type' => $attachment['type'] ?? null,
            'mime' => $attachment['mime'] ?? ($attachment['mime_type'] ?? null),
            'name' => $attachment['name'] ?? ($attachment['original_name'] ?? null),
            'url' => $attachment['url'] ?? null,
        ], static fn($v) => $v !== null),
    ]);
    try {
        $claim = idempotency_claim($pdo, $userId, 'chat_send', $idempotencyKey, $claimHash);
    } catch (IdempotencyConflictException $e) {
        json_response(['ok' => false, 'error' => $e->getMessage(), 'request_id' => request_id_current()], 409);
    }
    if ($claim['state'] === 'replay' && is_array($claim['response_body'])) {
        $replayBody = $claim['response_body'];
        $replayBody['idempotent_replay'] = true;
        json_response($replayBody, $claim['response_status'] ?? 200);
    }
    if ($claim['state'] === 'processing') {
        json_response(['ok' => false, 'error' => 'A request with this Idempotency-Key is still processing.', 'request_id' => request_id_current()], 409);
    }
}

// 2. Conversation + message + queue row + idempotency completion are
// one transaction (Phase 5): a failure mid-way must not leave a
// conversation/message that will never be sent, or a queued send with
// no chat record. enqueue_message() uses the same PDO connection.
$pdo->beginTransaction();
try {
$botPausedVal = $autoPauseBot ? 1 : 0;
$upsertConvStmt = $pdo->prepare(
    'INSERT INTO chat_conversations (user_id, phone, last_message, last_message_at, unread_count, bot_paused, status, closed_at)
     VALUES (?, ?, ?, NOW(), 0, ?, \'open\', NULL)
     ON DUPLICATE KEY UPDATE
       last_message = VALUES(last_message),
       last_message_at = NOW(),
       unread_count = 0,
       status = \'open\',
       closed_at = NULL,
       bot_paused = CASE WHEN ? = 1 THEN 1 ELSE bot_paused END'
);
$upsertConvStmt->execute([$userId, $phone, $messagePreview, $botPausedVal, $botPausedVal]);

$convStmt = $pdo->prepare('SELECT id, phone, contact_name, bot_paused, status FROM chat_conversations WHERE user_id = ? AND phone = ? LIMIT 1');
$convStmt->execute([$userId, $phone]);
$conv = $convStmt->fetch();
$convId = (int) $conv['id'];

// 3. Insert into chat_messages
$agentName = !empty($user['name']) ? (string) $user['name'] : 'Agent';
$insertMsgStmt = $pdo->prepare(
    // API-01: Record message with initial 'queued' status until worker confirms transmission
    'INSERT INTO chat_messages (user_id, conversation_id, sender_type, sender_name, message_type, body, media_url, status)
     VALUES (?, ?, \'agent\', ?, ?, ?, ?, \'queued\')'
);
$insertMsgStmt->execute([$userId, $convId, $agentName, $messageType, $message, $mediaUrl]);
$messageId = (int) $pdo->lastInsertId();

// 4. Dispatch immediately via message_queue (priority 10 for interactive chat)
$payload = [
    'source' => 'live_chat',
    'chat_message_id' => $messageId,
    'type' => $messageType,
    'priority' => 10,
];
if ($attachment !== null) {
    $payload['attachment'] = $attachment;
}

enqueue_message($userId, null, $phone, $message, $payload, 10);

$now = date('Y-m-d H:i:s');
$responseBody = [
    'ok' => true,
    'message' => [
        'id' => $messageId,
        'conversation_id' => $convId,
        'sender_type' => 'agent',
        'sender_name' => $agentName,
        'is_outbound' => true,
        'message_type' => $messageType,
        'body' => $message,
        'media_url' => $mediaUrl,
        // API-01: Accurately report 'queued' lifecycle status
        'status' => 'queued',
        'created_at' => $now,
        'time' => date('g:i A', strtotime($now)),
    ],
    'conversation' => [
        'id' => $convId,
        'phone' => $phone,
        'bot_paused' => (int) $conv['bot_paused'],
        'status' => (string) ($conv['status'] ?? 'open'),
    ],
    'idempotent_replay' => false,
    'request_id' => request_id_current(),
];
if ($idempotencyKey !== null) {
    idempotency_complete($pdo, $userId, 'chat_send', $idempotencyKey, 200, $responseBody, (string) $messageId);
}
$pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($idempotencyKey !== null) {
        idempotency_fail($pdo, $userId, 'chat_send', $idempotencyKey);
    }
    json_response(['ok' => false, 'error' => 'Failed to send message. Please retry.', 'request_id' => request_id_current()], 500);
}
json_response($responseBody);
