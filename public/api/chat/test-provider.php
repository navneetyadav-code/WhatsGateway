<?php

declare(strict_types=1);

require_once __DIR__ . '/_auth.php';

$user = get_chat_authenticated_user();
$userId = (int) $user['id'];
$pdo = Database::pdo();

$input = json_decode(file_get_contents('php://input'), true) ?? [];
$provider = strtolower(trim((string) ($input['provider'] ?? 'gemini')));
$inputKey = trim((string) ($input['api_key'] ?? ''));
$inputModel = trim((string) ($input['model'] ?? ''));

if (!in_array($provider, ['gemini', 'groq', 'openrouter'], true)) {
    json_response(['ok' => false, 'error' => 'Invalid provider specified.'], 400);
}

// Fetch user's saved settings if key or model is not explicitly provided
$stmt = $pdo->prepare('SELECT * FROM ai_agent_settings WHERE user_id = ? LIMIT 1');
$stmt->execute([$userId]);
$settings = $stmt->fetch() ?: [];

// Resolve API Key
if ($inputKey === '' || preg_match('/^[\*•]+$/', $inputKey)) {
    $rawStoredKey = match ($provider) {
        'gemini' => trim((string) ($settings['gemini_api_key'] ?? '')),
        'groq' => trim((string) ($settings['groq_api_key'] ?? '')),
        'openrouter', 'custom' => trim((string) ($settings['custom_api_key'] ?? ($settings['openrouter_api_key'] ?? ''))),
        default => ''
    };
    $apiKey = $rawStoredKey !== '' ? decrypt_credential($rawStoredKey) : '';
} else {
    $apiKey = $inputKey;
}

if ($apiKey === '') {
    json_response([
        'ok' => false,
        'error' => ucfirst($provider) . ' API Key is not set. Please enter or save your API key first.'
    ], 400);
}

// Resolve Model strictly from user input or backend settings (zero hardcoded strings)
if ($inputModel !== '') {
    $model = $inputModel;
} else {
    $model = match ($provider) {
        'gemini' => trim((string) ($settings['gemini_model'] ?? '')),
        'groq' => trim((string) ($settings['groq_model'] ?? '')),
        'openrouter' => trim((string) ($settings['openrouter_model'] ?? '')),
        default => ''
    };
}

if ($model === '') {
    json_response([
        'ok' => false,
        'error' => "No {$provider} model configured in your backend AI settings. Please select or enter a model name."
    ], 400);
}

$prompt = "Ping test. Reply with 'OK' and nothing else.";
$targetModel = $provider === 'gemini' ? preg_replace('/^models\//', '', trim($model)) : $model;

$result = AiProviderClient::call($provider, $apiKey, $targetModel, $prompt, [
    'temperature' => 0.1,
    'max_tokens' => $provider === 'gemini' ? 60 : 10,
    'timeout' => 12,
]);

if (str_starts_with((string) $result['error'], 'Network/cURL Error:')) {
    json_response(['ok' => false, 'error' => str_replace('Network/cURL Error:', 'Network error:', (string) $result['error'])], 502);
}

if ($result['ok']) {
    $reply = $result['text'] !== '' ? $result['text'] : ($provider === 'gemini' ? 'OK (Connected)' : 'OK');
    $label = match ($provider) {
        'gemini' => 'Gemini',
        'groq' => 'Groq',
        default => 'OpenRouter',
    };
    json_response([
        'ok' => true,
        'provider' => $provider,
        'model' => $targetModel,
        'latency_ms' => $result['latency_ms'],
        'reply' => $reply,
        'message' => "{$label} is working! ({$result['latency_ms']}ms)",
    ]);
} else {
    json_response(['ok' => false, 'error' => $result['error'], 'status' => $result['status']], 400);
}
