<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

ApiHelper::sendSecurityHeaders();
$method = ApiHelper::requireMethod(['GET', 'POST'], 'Method not allowed.');

$user = ApiHelper::authenticateSessionOrApiKey([
    'order' => 'api_first',
    'method' => $method,
    'enforce_session_csrf' => 'strict',
    'fetch_full_user' => true,
    'unauthorized_error' => 'Authentication required.',
]);

$userId = (int) $user['id'];
$pdo = Database::pdo();
$action = (string) ($_GET['action'] ?? ($_POST['action'] ?? 'list'));

try {
    if ($action === 'list') {
        if ($method !== 'GET') {
            json_response(['success' => false, 'error' => 'List action requires GET.'], 405);
        }
        $stmt = $pdo->prepare(
            'SELECT id, contact_phone, memory_type, is_durable, expires_at, memory_key, memory_value, access_count, last_accessed_at, updated_at
             FROM ai_user_memory
             WHERE user_id = ?
             ORDER BY id DESC'
        );
        $stmt->execute([$userId]);
        $memories = $stmt->fetchAll();

        $tStmt = $pdo->prepare(
            'SELECT id, category, user_query, ideal_response, negative_constraint, is_active, created_at
             FROM ai_training_examples
             WHERE user_id = ?
             ORDER BY id DESC'
        );
        $tStmt->execute([$userId]);
        $training = $tStmt->fetchAll();

        echo json_encode([
            'success' => true,
            'memories' => $memories,
            'training' => $training
        ]);
        exit;
    }

    if ($action === 'save_memory') {
        if ($method !== 'POST') {
            json_response(['success' => false, 'error' => 'save_memory requires POST.'], 405);
        }
        $input = ApiHelper::jsonInput();
        $id = !empty($input['id']) ? (int) $input['id'] : null;
        $key = strtolower(trim(preg_replace('/[^a-z0-9_]/', '_', (string) ($input['key'] ?? ''))));
        $value = trim((string) ($input['value'] ?? ''));
        $contactPhone = preg_replace('/\D/', '', trim((string) ($input['contact_phone'] ?? '')));
        $type = in_array($input['type'] ?? '', ['profile', 'fact', 'preference', 'entity', 'rule'], true) ? $input['type'] : 'fact';
        $isDurable = !empty($input['is_durable']) ? 1 : 0;
        $ttlDays = !empty($input['ttl_days']) ? max(1, min(3650, (int) $input['ttl_days'])) : ($isDurable ? null : 14);

        if ($key === '' || $value === '') {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => 'Memory key and value are required.']);
            exit;
        }

        $expiresAt = null;
        if (!$isDurable && $ttlDays > 0) {
            $expiresAt = (new DateTime("+{$ttlDays} days"))->format('Y-m-d H:i:s');
        }

        if ($id) {
            $stmt = $pdo->prepare(
                'UPDATE ai_user_memory
                 SET memory_key = ?, memory_value = ?, memory_type = ?, contact_phone = ?, is_durable = ?, expires_at = ?, updated_at = NOW()
                 WHERE id = ? AND user_id = ?'
            );
            $stmt->execute([$key, $value, $type, $contactPhone, $isDurable, $expiresAt, $id, $userId]);
        } else {
            $stmt = $pdo->prepare(
                'INSERT INTO ai_user_memory
                 (user_id, contact_phone, memory_type, is_durable, expires_at, memory_key, memory_value, source_context)
                 VALUES (?, ?, ?, ?, ?, ?, ?, \'dashboard_manual\')
                 ON DUPLICATE KEY UPDATE
                   memory_value = VALUES(memory_value),
                   memory_type = VALUES(memory_type),
                   is_durable = VALUES(is_durable),
                   expires_at = VALUES(expires_at),
                   updated_at = NOW()'
            );
            $stmt->execute([$userId, $contactPhone, $type, $isDurable, $expiresAt, $key, $value]);
        }

        echo json_encode([
            'success' => true,
            'message' => 'Memory fact saved successfully.'
        ]);
        exit;
    }

    if ($action === 'delete_memory') {
        if ($method !== 'POST') {
            json_response(['success' => false, 'error' => 'delete_memory requires POST.'], 405);
        }
        $input = ApiHelper::jsonInput();
        $id = !empty($input['id']) ? (int) $input['id'] : null;
        $key = strtolower(trim(preg_replace('/[^a-z0-9_]/', '_', (string) ($input['key'] ?? ''))));

        if ($id) {
            $stmt = $pdo->prepare('DELETE FROM ai_user_memory WHERE id = ? AND user_id = ?');
            $stmt->execute([$id, $userId]);
        } elseif ($key !== '') {
            $phone = preg_replace('/\D/', '', trim((string) ($input['contact_phone'] ?? '')));
            $stmt = $pdo->prepare('DELETE FROM ai_user_memory WHERE user_id = ? AND contact_phone = ? AND memory_key = ?');
            $stmt->execute([$userId, $phone, $key]);
        } else {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => 'Memory ID or Key is required for deletion.']);
            exit;
        }

        if ($stmt->rowCount() === 0) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'No matching memory found for this account.']);
            exit;
        }

        echo json_encode(['success' => true, 'message' => 'Memory removed successfully.']);
        exit;
    }

    if ($action === 'save_training') {
        if ($method !== 'POST') {
            json_response(['success' => false, 'error' => 'save_training requires POST.'], 405);
        }
        $input = ApiHelper::jsonInput();
        $id = !empty($input['id']) ? (int) $input['id'] : null;
        $query = trim((string) ($input['user_query'] ?? ''));
        $response = trim((string) ($input['ideal_response'] ?? ''));
        $constraint = trim((string) ($input['negative_constraint'] ?? ''));
        $category = trim((string) ($input['category'] ?? 'general'));

        if ($query === '' || $response === '') {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => 'User query and ideal response are required.']);
            exit;
        }

        if ($id) {
            $stmt = $pdo->prepare(
                'UPDATE ai_training_examples
                 SET user_query = ?, ideal_response = ?, negative_constraint = ?, category = ?
                 WHERE id = ? AND user_id = ?'
            );
            $stmt->execute([$query, $response, $constraint !== '' ? $constraint : null, $category, $id, $userId]);
        } else {
            $stmt = $pdo->prepare(
                'INSERT INTO ai_training_examples
                 (user_id, category, user_query, ideal_response, negative_constraint, is_active)
                 VALUES (?, ?, ?, ?, ?, 1)'
            );
            $stmt->execute([$userId, $category, $query, $response, $constraint !== '' ? $constraint : null]);
        }

        echo json_encode(['success' => true, 'message' => 'Training example saved successfully.']);
        exit;
    }

    if ($action === 'delete_training') {
        if ($method !== 'POST') {
            json_response(['success' => false, 'error' => 'delete_training requires POST.'], 405);
        }
        $input = ApiHelper::jsonInput();
        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0) {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => 'Invalid training example ID.']);
            exit;
        }

        $stmt = $pdo->prepare('DELETE FROM ai_training_examples WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $userId]);
        if ($stmt->rowCount() === 0) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'No matching training example found for this account.']);
            exit;
        }

        echo json_encode(['success' => true, 'message' => 'Training example deleted.']);
        exit;
    }

    http_response_code(404);
    echo json_encode(['success' => false, 'error' => 'Unknown action.']);
} catch (\Throwable $e) {
    error_log('[api/memory.php] Error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Server error while processing memory request.']);
}
