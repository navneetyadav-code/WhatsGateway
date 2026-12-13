<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

$user = current_user();
if (!$user) {
    json_response(['ok' => false, 'error' => 'Unauthorized. Please log in.'], 401);
    exit;
}

verify_api_csrf();

$input = json_decode(file_get_contents('php://input'), true) ?? [];
$orderedIds = array_values(array_unique(array_filter(array_map('intval', (array) ($input['ordered_ids'] ?? [])), static fn(int $id): bool => $id > 0)));

if ($orderedIds === []) {
    json_response(['ok' => false, 'error' => 'ordered_ids array is required.'], 422);
    exit;
}

$pdo = Database::pdo();
$userId = (int) $user['id'];

try {
    $pdo->beginTransaction();

    $existingStmt = $pdo->prepare('SELECT id FROM ai_provider_keys WHERE user_id = ? ORDER BY priority ASC, id ASC');
    $existingStmt->execute([$userId]);
    $existingIds = array_map('intval', $existingStmt->fetchAll(PDO::FETCH_COLUMN));

    $existingSet = array_flip($existingIds);
    $finalOrder = [];
    foreach ($orderedIds as $kid) {
        if (isset($existingSet[$kid])) {
            $finalOrder[] = $kid;
        }
    }
    foreach ($existingIds as $kid) {
        if (!in_array($kid, $finalOrder, true)) {
            $finalOrder[] = $kid;
        }
    }

    $upd = $pdo->prepare('UPDATE ai_provider_keys SET priority = ? WHERE id = ? AND user_id = ?');
    foreach ($finalOrder as $idx => $kid) {
        $upd->execute([$idx + 1, $kid, $userId]);
    }

    $pdo->commit();

    json_response([
        'ok' => true,
        'message' => 'AI key priorities updated.',
        'ordered_ids' => $finalOrder,
    ]);
} catch (\Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    json_response(['ok' => false, 'error' => 'Failed to reorder priorities: ' . $e->getMessage()], 500);
}
