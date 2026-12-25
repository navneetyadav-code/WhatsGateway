<?php

declare(strict_types=1);

require_once __DIR__ . '/_auth.php';

$user = get_chat_authenticated_user();
$userId = (int) $user['id'];
$pdo = Database::pdo();

$search = trim((string) ($_GET['q'] ?? ''));
$limit = pagination_limit($_GET['limit'] ?? null, 50, 200);
$offset = pagination_offset($_GET['offset'] ?? null);

$statusFilter = trim((string) ($_GET['status'] ?? ''));
$sql = 'SELECT id, phone, contact_name, last_message, last_message_at, unread_count, bot_paused, is_pinned, status, closed_at, session_uuid, resolution_remark, is_auto_closed, created_at, updated_at
        FROM chat_conversations
        WHERE user_id = ?';
$params = [$userId];

if ($statusFilter === 'open' || $statusFilter === 'closed') {
    $sql .= ' AND status = ?';
    $params[] = $statusFilter;
}

if ($search !== '') {
    $sql .= " AND (phone LIKE ? OR contact_name LIKE ? OR last_message LIKE ?)";
    $like = pagination_like_term($search);
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}

// Total over the same filter so clients can detect truncation and page.
$countSql = preg_replace('/^SELECT .*? FROM chat_conversations/s', 'SELECT COUNT(*) FROM chat_conversations', $sql);
$countStmt = $pdo->prepare($countSql);
$countStmt->execute($params);
$totalConversations = (int) $countStmt->fetchColumn();

$sql .= ' ORDER BY is_pinned DESC, last_message_at DESC, id DESC LIMIT ' . $limit . ' OFFSET ' . $offset;

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

$conversations = [];
foreach ($rows as $row) {
    $formatted = format_chat_phone((string) $row['phone']);
    $conversations[] = [
        'id' => (int) $row['id'],
        'phone' => (string) $row['phone'],
        'formatted_phone' => $formatted,
        'contact_name' => $row['contact_name'] ? (string) $row['contact_name'] : null,
        'display_name' => !empty($row['contact_name']) ? (string) $row['contact_name'] : $formatted,
        'last_message' => (string) ($row['last_message'] ?? ''),
        'last_message_at' => (string) $row['last_message_at'],
        'time_ago' => chat_time_ago((string) $row['last_message_at']),
        'unread_count' => (int) $row['unread_count'],
        'bot_paused' => (int) $row['bot_paused'],
        'is_pinned' => (int) $row['is_pinned'],
        'status' => (string) ($row['status'] ?? 'open'),
        'closed_at' => $row['closed_at'] ? (string) $row['closed_at'] : null,
        'session_uuid' => $row['session_uuid'] ? (string) $row['session_uuid'] : null,
        'resolution_remark' => $row['resolution_remark'] ? (string) $row['resolution_remark'] : null,
        'is_auto_closed' => (int) ($row['is_auto_closed'] ?? 0),
    ];
}

json_response(array_merge([
    'ok' => true,
    'count' => count($conversations),
    'conversations' => $conversations,
], pagination_meta($totalConversations, $limit, $offset)));
