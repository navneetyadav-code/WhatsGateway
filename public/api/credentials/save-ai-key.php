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
$id = !empty($input['id']) ? (int) $input['id'] : null;
$provider = trim((string) ($input['provider'] ?? ''));
if ($provider === 'openrouter') {
    $provider = 'custom';
}
$label = trim((string) ($input['label'] ?? ''));
$apiKey = trim((string) ($input['api_key'] ?? ''));
$model = trim((string) ($input['model'] ?? ''));
$endpoint = trim((string) ($input['endpoint'] ?? ''));
if ($provider !== 'custom') {
    $endpoint = '';
} elseif ($endpoint === '') {
    $endpoint = 'https://api.openai.com/v1';
}
$rawPriority = $input['priority'] ?? null;
$priority = ($rawPriority !== null && $rawPriority !== '' && (int) $rawPriority > 0) ? (int) $rawPriority : null;

if (!in_array($provider, ['gemini', 'groq', 'custom'], true)) {
    json_response(['ok' => false, 'error' => 'Invalid AI provider. Supported: gemini, groq, custom.'], 422);
    exit;
}

if ($label === '') {
    $label = ($provider === 'custom') ? 'Custom API Key' : ucfirst($provider) . ' Key';
}

$pdo = Database::pdo();
$userId = (int) $user['id'];

// If model wasn't provided, pull default from backend ai_agent_settings
if ($model === '') {
    $settingsStmt = $pdo->prepare('SELECT gemini_model, groq_model, custom_model, openrouter_model FROM ai_agent_settings WHERE user_id = ? LIMIT 1');
    $settingsStmt->execute([$userId]);
    $aiSettings = $settingsStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    if ($provider === 'gemini') {
        $model = trim((string) ($aiSettings['gemini_model'] ?? ''));
    } elseif ($provider === 'groq') {
        $model = trim((string) ($aiSettings['groq_model'] ?? ''));
    } elseif ($provider === 'custom') {
        $model = trim((string) ($aiSettings['custom_model'] ?? ($aiSettings['openrouter_model'] ?? 'gpt-4o')));
    }
}

function normalize_ai_key_priorities(PDO $pdo, int $userId, int $pinnedKeyId, ?int $desiredPriority): int
{
    $stmt = $pdo->prepare('SELECT id FROM ai_provider_keys WHERE user_id = ? AND id <> ? ORDER BY priority ASC, id ASC');
    $stmt->execute([$userId, $pinnedKeyId]);
    $otherIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

    $total = count($otherIds) + 1;
    $targetPos = $desiredPriority === null ? $total : max(1, min($total, $desiredPriority));
    array_splice($otherIds, $targetPos - 1, 0, [$pinnedKeyId]);

    ApiHelper::updateOwnedPrioritiesBatched($pdo, 'ai_provider_keys', $userId, $otherIds);

    return $targetPos;
}

$idempotencyKey = null;
try {
    $idempotencyKey = idempotency_key_from_request($input);
} catch (InvalidArgumentException $e) {
    json_response(['ok' => false, 'error' => $e->getMessage()], 422);
}
if ($idempotencyKey !== null) {
    // Hash covers the secret; only the SHA-256 is stored, never the key.
    $claimHash = idempotency_canonical_hash([
        'id' => $id, 'provider' => $provider, 'label' => $label,
        'api_key' => $apiKey, 'model' => $model, 'endpoint' => $endpoint,
        'priority' => $priority,
    ]);
    try {
        $claim = idempotency_claim($pdo, $userId, 'credentials_save_ai_key', $idempotencyKey, $claimHash);
    } catch (IdempotencyConflictException $e) {
        json_response(['ok' => false, 'error' => $e->getMessage(), 'request_id' => request_id_current()], 409);
    }
    if ($claim['state'] === 'replay' && is_array($claim['response_body'])) {
        $replayBody = $claim['response_body'];
        $replayBody['idempotent_replay'] = true;
        json_response($replayBody, $claim['response_status'] ?? 200);
    }
    if ($claim['state'] === 'processing') {
        json_response(['ok' => false, 'error' => 'A request with this Idempotency-Key is still processing.'], 409);
    }
}

try {
    $pdo->beginTransaction();

    if ($id !== null) {
        // Update existing key
        $checkStmt = $pdo->prepare('SELECT id, api_key, model, endpoint, priority FROM ai_provider_keys WHERE id = ? AND user_id = ? LIMIT 1');
        $checkStmt->execute([$id, $userId]);
        $existing = $checkStmt->fetch();
        if (!$existing) {
            $pdo->rollBack();
            json_response(['ok' => false, 'error' => 'API key record not found.'], 404);
            exit;
        }

        $finalKey = ($apiKey !== '') ? encrypt_credential($apiKey) : $existing['api_key'];
        $finalModel = ($model !== '') ? $model : ($existing['model'] ?? null);
        $finalEndpoint = ($provider === 'custom')
            ? (($endpoint !== '') ? $endpoint : ($existing['endpoint'] ?? 'https://api.openai.com/v1'))
            : null;
        $targetPriority = $priority ?? (int) ($existing['priority'] ?? 1);

        $updateStmt = $pdo->prepare(
            'UPDATE ai_provider_keys 
             SET provider = ?, label = ?, api_key = ?, model = ?, endpoint = ?, priority = ?, status = "active", last_error = NULL
             WHERE id = ? AND user_id = ?'
        );
        $updateStmt->execute([$provider, $label, $finalKey, $finalModel, $finalEndpoint, $targetPriority, $id, $userId]);
        $keyId = $id;
        $priority = normalize_ai_key_priorities($pdo, $userId, $keyId, $targetPriority);
    } else {
        // Insert new key (auto-assign next priority when omitted)
        if ($apiKey === '') {
            $pdo->rollBack();
            json_response(['ok' => false, 'error' => 'API key string cannot be empty.'], 422);
            exit;
        }

        $maxStmt = $pdo->prepare('SELECT COALESCE(MAX(priority), 0) FROM ai_provider_keys WHERE user_id = ?');
        $maxStmt->execute([$userId]);
        $nextPriority = ((int) $maxStmt->fetchColumn()) + 1;
        $targetPriority = $priority ?? $nextPriority;

        $insertStmt = $pdo->prepare(
            'INSERT INTO ai_provider_keys (user_id, provider, label, api_key, model, endpoint, priority, is_active, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, 1, "active")'
        );
        $insertEndpoint = ($provider === 'custom') ? ($endpoint ?: 'https://api.openai.com/v1') : null;
        $insertStmt->execute([$userId, $provider, $label, encrypt_credential($apiKey), $model ?: null, $insertEndpoint, $targetPriority]);
        $keyId = (int) $pdo->lastInsertId();
        $priority = normalize_ai_key_priorities($pdo, $userId, $keyId, $targetPriority);
    }

    $pdo->commit();

    // Ensure an ai_agent_settings row exists, parked disabled on personal.
    // Saving a key must never auto-enable auto-replies (and never support):
    // enabling is an explicit Personal Assistant settings choice.
    $ownerName = trim((string) ($user['name'] ?? 'Boss')) ?: 'Boss';
    $pdo->prepare('INSERT INTO ai_agent_settings (user_id, enabled, auto_reply_enabled, provider_priority, agent_mode, owner_name) VALUES (?, 0, 0, "gemini", "personal", ?) ON DUPLICATE KEY UPDATE owner_name = owner_name')->execute([$userId, $ownerName]);

    $activeKey = encrypt_credential_if_plain($finalKey ?? $apiKey);
    $activeModel = $finalModel ?? ($model ?: null);
    $activeEndpoint = $finalEndpoint ?? ($endpoint ?: 'https://api.openai.com/v1');
    if ($provider === 'gemini') {
        $pdo->prepare('UPDATE ai_agent_settings SET gemini_api_key = ?, gemini_model = COALESCE(?, gemini_model) WHERE user_id = ? AND (gemini_api_key IS NULL OR gemini_api_key = "")')->execute([$activeKey, $activeModel, $userId]);
    } elseif ($provider === 'groq') {
        $pdo->prepare('UPDATE ai_agent_settings SET groq_api_key = ?, groq_model = COALESCE(?, groq_model) WHERE user_id = ? AND (groq_api_key IS NULL OR groq_api_key = "")')->execute([$activeKey, $activeModel, $userId]);
    } elseif ($provider === 'custom') {
        $pdo->prepare('UPDATE ai_agent_settings SET custom_api_key = ?, custom_model = COALESCE(?, custom_model), custom_endpoint = COALESCE(?, custom_endpoint) WHERE user_id = ? AND (custom_api_key IS NULL OR custom_api_key = "")')->execute([$activeKey, $activeModel, $activeEndpoint, $userId]);
    }

    $responseBody = [
        'ok' => true,
        'message' => 'AI API key saved successfully.',
        'key' => [
            'id' => $keyId,
            'provider' => $provider,
            'label' => $label,
            'model' => $model,
            'priority' => $priority,
            'status' => 'active'
        ],
        'idempotent_replay' => false,
    ];
    if ($idempotencyKey !== null) {
        idempotency_complete($pdo, $userId, 'credentials_save_ai_key', $idempotencyKey, 200, $responseBody, (string) $keyId);
    }
    json_response($responseBody);
} catch (\Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($idempotencyKey !== null) {
        idempotency_fail($pdo, $userId, 'credentials_save_ai_key', $idempotencyKey);
    }
    json_response(['ok' => false, 'error' => 'Database error: ' . $e->getMessage()], 500);
}
