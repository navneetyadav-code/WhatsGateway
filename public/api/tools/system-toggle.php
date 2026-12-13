<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

ApiHelper::sendSecurityHeaders();
$method = ApiHelper::requireMethod('POST', 'System tool toggle requires POST.');

$user = ApiHelper::authenticateSessionOrApiKey([
    'order' => 'session_first',
    'method' => $method,
    'enforce_session_csrf' => 'strict',
    'fetch_full_user' => true,
    'required_scope' => 'tools',
    'unauthorized_error' => 'Unauthorized. Please log in to manage system tools.',
]);

$input = ApiHelper::jsonInput();
$toolSlug = strtolower(trim((string) ($input['tool_slug'] ?? '')));
if (!array_key_exists('enabled', $input) || !is_bool($input['enabled'])) {
    json_response(['ok' => false, 'error' => 'A boolean "enabled" flag is required.'], 422);
}
$enabled = (bool) $input['enabled'];

$catalog = system_tools_catalog();
if (!isset($catalog[$toolSlug])) {
    json_response(['ok' => false, 'error' => 'Unknown system tool slug.'], 422);
}

$userId = (int) $user['id'];
$pdo = Database::pdo();

$pdo->beginTransaction();
try {
    $stmt = $pdo->prepare('SELECT id, tools_config FROM ai_agent_settings WHERE user_id = ? LIMIT 1 FOR UPDATE');
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    $rawConfig = ($row && array_key_exists('tools_config', $row) && $row['tools_config'] !== null)
        ? (string) $row['tools_config']
        : null;

    $merged = merge_system_tool_toggle_into_config($rawConfig, $toolSlug, $enabled);
    if (empty($merged['ok'])) {
        $pdo->rollBack();
        json_response(['ok' => false, 'error' => $merged['error'] ?? 'Failed to update system tool config.'], 422);
    }

    if ($row) {
        $upd = $pdo->prepare('UPDATE ai_agent_settings SET tools_config = ? WHERE id = ? AND user_id = ?');
        $upd->execute([$merged['json'], (int) $row['id'], $userId]);
    } else {
        $ins = $pdo->prepare('INSERT INTO ai_agent_settings (user_id, tools_config) VALUES (?, ?)');
        $ins->execute([$userId, $merged['json']]);
    }

    $pdo->commit();
    json_response([
        'ok' => true,
        'tool_slug' => $toolSlug,
        'enabled' => $enabled,
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    json_response(['ok' => false, 'error' => 'Failed to save system tool setting.'], 500);
}
