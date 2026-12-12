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
$allowedProviders = ['groq', 'openai', 'gemini', 'custom_openai', 'local_http', 'local_cli'];
$provider = strtolower(trim((string) ($input['provider'] ?? 'groq')));
if (!in_array($provider, $allowedProviders, true)) {
    json_response(['ok' => false, 'error' => 'Invalid STT provider selected.'], 422);
    exit;
}

$enabled = !empty($input['enabled']);
$model = trim((string) ($input['model'] ?? ''));
$endpoint = trim((string) ($input['endpoint'] ?? ''));
$language = preg_replace('/[^a-zA-Z\-]/', '', trim((string) ($input['language'] ?? '')));
$maxSeconds = max(10, min(600, (int) ($input['maxSeconds'] ?? 120)));

$pdo = Database::pdo();
$userId = (int) $user['id'];

try {
    $stmt = $pdo->prepare('SELECT tools_config FROM ai_agent_settings WHERE user_id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    $toolsConfig = [];
    if ($row && !empty($row['tools_config'])) {
        $decoded = json_decode((string) $row['tools_config'], true);
        if (is_array($decoded)) {
            $toolsConfig = $decoded;
        }
    }

    $voiceStt = [
        'enabled'    => $enabled,
        'provider'   => $provider,
        'model'      => $model,
        'endpoint'   => $endpoint,
        'language'   => $language,
        'maxSeconds' => $maxSeconds,
    ];
    $toolsConfig['voice_stt'] = $voiceStt;
    $encodedCfg = json_encode($toolsConfig, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

    if ($row) {
        $pdo->prepare('UPDATE ai_agent_settings SET tools_config = ? WHERE user_id = ?')
            ->execute([$encodedCfg, $userId]);
    } else {
        $ownerName = trim((string) ($user['name'] ?? 'Boss')) ?: 'Boss';
        $pdo->prepare('INSERT INTO ai_agent_settings (user_id, enabled, auto_reply_enabled, provider_priority, agent_mode, owner_name, tools_config) VALUES (?, 1, 1, "gemini", "personal", ?, ?)')
            ->execute([$userId, $ownerName, $encodedCfg]);
    }

    json_response(['ok' => true, 'voice_stt' => $voiceStt]);
} catch (Throwable $e) {
    json_response(['ok' => false, 'error' => 'Failed to save Voice STT settings.'], 500);
}
