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
$apiKey = trim((string) ($input['api_key'] ?? ''));

$pdo = Database::pdo();
$userId = (int) $user['id'];

// If ID is provided, look up saved key and prevent redirecting saved API key to an attacker-supplied endpoint
$keyModel = null;
$keyEndpoint = null;
$usingSavedKey = false;
if ($id !== null) {
    $stmt = $pdo->prepare('SELECT id, provider, api_key, label, model, endpoint FROM ai_provider_keys WHERE id = ? AND user_id = ? LIMIT 1');
    $stmt->execute([$id, $userId]);
    $keyRow = $stmt->fetch();
    if (!$keyRow) {
        json_response(['ok' => false, 'error' => 'AI provider key not found.'], 404);
        exit;
    }

    $rowProv = (string) $keyRow['provider'];
    $savedProvider = ($rowProv === 'openrouter') ? 'custom' : $rowProv;
    $keyModel = !empty($keyRow['model']) ? trim((string) $keyRow['model']) : null;
    $keyEndpoint = !empty($keyRow['endpoint']) ? trim((string) $keyRow['endpoint']) : null;

    if ($apiKey === '') {
        $usingSavedKey = true;
        $requestedEndpoint = trim((string) ($input['endpoint'] ?? ''));
        if (($provider !== '' && $provider !== $savedProvider)
            || ($requestedEndpoint !== '' && $requestedEndpoint !== (string) ($keyEndpoint ?? ''))) {
            json_response([
                'ok' => false,
                'error' => 'Cannot override provider or endpoint when testing a saved API key. Supply the API key explicitly to test a different endpoint.',
            ], 422);
            exit;
        }
        $apiKey = decrypt_credential((string) $keyRow['api_key']);
    }
    $provider = $savedProvider;
}

if ($apiKey === '') {
    json_response(['ok' => false, 'error' => 'No API key provided to test.'], 422);
    exit;
}

if (!in_array($provider, ['gemini', 'groq', 'custom'], true)) {
    json_response(['ok' => false, 'error' => 'Invalid AI provider. Supported: gemini, groq, custom.'], 422);
    exit;
}

// Fetch user's configured models dynamically from backend database
$settingsStmt = $pdo->prepare('SELECT gemini_model, groq_model, custom_model, custom_endpoint, openrouter_model FROM ai_agent_settings WHERE user_id = ? LIMIT 1');
$settingsStmt->execute([$userId]);
$aiSettings = $settingsStmt->fetch(PDO::FETCH_ASSOC) ?: [];

$model = trim((string) ($input['model'] ?? ''));
if ($model === '' && $keyModel !== null) {
    $model = $keyModel;
}
if ($model === '') {
    if ($provider === 'gemini') {
        $model = trim((string) ($aiSettings['gemini_model'] ?? 'gemini-3.5-flash'));
    } elseif ($provider === 'groq') {
        $model = trim((string) ($aiSettings['groq_model'] ?? 'openai/gpt-oss-120b'));
    } elseif ($provider === 'custom') {
        $model = trim((string) ($aiSettings['custom_model'] ?? ($aiSettings['openrouter_model'] ?? '')));
        if ($model === '') {
            $model = 'gpt-4o';
        }
    }
}

if ($model === '') {
    json_response([
        'ok' => false,
        'error' => "No {$provider} model configured in your backend AI settings. Please configure your model in AI Agent Studio first."
    ], 422);
    exit;
}

$endpoint = '';
if ($provider === 'custom') {
    $endpoint = trim((string) ($keyEndpoint ?: ($input['endpoint'] ?? ($aiSettings['custom_endpoint'] ?? 'https://api.openai.com/v1'))));
    if ($endpoint === '') {
        $endpoint = 'https://api.openai.com/v1';
    }
}

$callResult = AiProviderClient::call($provider, $apiKey, $model, 'ping', [
    'max_tokens' => 3,
    'timeout' => 15,
    'connect_timeout' => 7,
    'endpoint' => $endpoint,
]);

$latencyMs = $callResult['latency_ms'];
$httpCode = $callResult['status'];
$responseBody = $callResult['raw'];
$isSuccess = $callResult['ok'];
$errorMessage = $callResult['error'];

if (!$isSuccess && $errorMessage === null) {
    $decoded = json_decode($responseBody, true);
    if ($provider === 'gemini') {
        $errorMessage = $decoded['error']['message'] ?? null;
    } else {
        $errorMessage = $decoded['error']['message'] ?? ($decoded['error'] ?? ($decoded['detail'] ?? ($decoded['message'] ?? null)));
        if (is_array($errorMessage)) {
            $errorMessage = json_encode($errorMessage);
        }
    }
    if (!$errorMessage) {
        $cleanBody = preg_replace('/<style\b[^>]*>(.*?)<\/style>/is', '', $responseBody);
        $cleanBody = preg_replace('/<script\b[^>]*>(.*?)<\/script>/is', '', $cleanBody);
        $cleanBody = trim(preg_replace('/\s+/', ' ', strip_tags($cleanBody)));
        $errorMessage = "HTTP {$httpCode}: " . ($cleanBody !== '' ? substr($cleanBody, 0, 160) : 'Server returned an error');
    }
}

// Update DB record status if key exists
if ($id !== null) {
    try {
        if ($isSuccess) {
            $upStmt = $pdo->prepare('UPDATE ai_provider_keys SET status = "active", last_error = NULL, last_used_at = NOW(), fail_count = 0 WHERE id = ? AND user_id = ?');
            $upStmt->execute([$id, $userId]);
        } else {
            $newStatus = ($httpCode === 429) ? 'rate_limited' : 'error';
            $upStmt = $pdo->prepare('UPDATE ai_provider_keys SET status = ?, last_error = ?, fail_count = fail_count + 1 WHERE id = ? AND user_id = ?');
            $upStmt->execute([$newStatus, substr((string) $errorMessage, 0, 500), $id, $userId]);
        }
    } catch (\Throwable $e) {}
}

if ($isSuccess) {
    json_response([
        'ok' => true,
        'latency_ms' => $latencyMs,
        'http_code' => $httpCode,
        'status' => 'active',
        'model' => $model,
        'message' => "✓ {$provider} key verified successfully with model '{$model}' in {$latencyMs}ms!"
    ]);
} else {
    json_response([
        'ok' => false,
        'latency_ms' => $latencyMs,
        'http_code' => $httpCode,
        'status' => ($httpCode === 429 ? 'rate_limited' : 'error'),
        'error' => $errorMessage
    ], 422);
}
