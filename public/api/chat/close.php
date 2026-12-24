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

$rawPhone = trim((string) ($data['phone'] ?? ''));
if ($rawPhone === '') {
    json_response(['ok' => false, 'error' => 'Parameter "phone" is required.'], 422);
}

$phone = normalize_chat_phone($rawPhone, $userId);
$action = strtolower(trim((string) ($data['action'] ?? 'close')));

// Check conversation exists
$stmt = $pdo->prepare('SELECT id, contact_name, status FROM chat_conversations WHERE user_id = ? AND phone = ? LIMIT 1');
$stmt->execute([$userId, $phone]);
$conv = $stmt->fetch();

if (!$conv) {
    json_response(['ok' => false, 'error' => 'Conversation not found for this phone number.'], 404);
}

$convId = (int) $conv['id'];
$contactName = $conv['contact_name'] ? (string) $conv['contact_name'] : null;

if ($action === 'reopen') {
    $updateStmt = $pdo->prepare(
        'UPDATE chat_conversations
         SET status = \'open\', closed_at = NULL, last_message = \'Chat reopened by agent.\', last_message_at = NOW()
         WHERE id = ? AND user_id = ?'
    );
    $updateStmt->execute([$convId, $userId]);

    // Insert bot notice in message history
    $reopenNotice = 'Chat reopened by agent.';
    $msgStmt = $pdo->prepare(
        'INSERT INTO chat_messages (user_id, conversation_id, sender_type, sender_name, message_type, body, status)
         VALUES (?, ?, \'bot\', \'System\', \'text\', ?, \'sent\')'
    );
    $msgStmt->execute([$userId, $convId, $reopenNotice]);

    json_response([
        'ok' => true,
        'action' => 'reopen',
        'status' => 'open',
        'message' => 'Conversation has been reopened.',
        'conversation' => [
            'id' => $convId,
            'phone' => $phone,
            'status' => 'open',
        ],
    ]);
}

// Action: Close Chat
$updateStmt = $pdo->prepare(
    'UPDATE chat_conversations
     SET status = \'closed\', closed_at = NOW(), bot_paused = 0,
         last_message = \'Conversation closed.\', last_message_at = NOW()
     WHERE id = ? AND user_id = ?'
);
$updateStmt->execute([$convId, $userId]);

json_response([
    'ok' => true,
    'action' => 'close',
    'status' => 'closed',
    'message' => 'Chat closed successfully.',
    'prompt_message_id' => null,
    'conversation' => [
        'id' => $convId,
        'phone' => $phone,
        'status' => 'closed',
    ],
]);
