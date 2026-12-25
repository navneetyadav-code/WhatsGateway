<?php

declare(strict_types=1);

$userId = (int) ($user['id'] ?? ($_SESSION['user_id'] ?? 1));
$pdo = Database::pdo();

$pwStmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ? LIMIT 1');
$pwStmt->execute([$userId]);
$hasPassword = !empty($pwStmt->fetchColumn());
$sec = function_exists('get_user_security') ? get_user_security($userId) : [];
$isTotpEnabled = !empty($sec['totp_enabled']);

// 1. Fetch AI Provider Keys grouped by provider, ordered by priority ASC, id ASC
$keysStmt = $pdo->prepare(
    'SELECT id, provider, label, api_key, model, endpoint, priority, is_active, status, fail_count, last_used_at, last_error, updated_at
     FROM ai_provider_keys
     WHERE user_id = ?
     ORDER BY priority ASC, id ASC LIMIT 250'
);
$keysStmt->execute([$userId]);
$allKeys = $keysStmt->fetchAll(PDO::FETCH_ASSOC);

$geminiKeys = [];
$groqKeys = [];
$customKeys = [];

foreach ($allKeys as &$k) {
    $decrypted = decrypt_credential((string) $k['api_key']);
    $k['masked_key'] = (strlen($decrypted) > 11)
        ? (substr($decrypted, 0, 7) . '••••••••' . substr($decrypted, -4))
        : (strlen($decrypted) > 4 ? substr($decrypted, 0, 3) . '••••' : '••••••••');
    $k['api_key'] = '';
    if ($k['provider'] === 'gemini') {
        $geminiKeys[] = $k;
    } elseif ($k['provider'] === 'groq') {
        $groqKeys[] = $k;
    } elseif ($k['provider'] === 'custom' || $k['provider'] === 'openrouter') {
        $k['provider'] = 'custom';
        $customKeys[] = $k;
    }
}
unset($k);

// 2. Fetch User Isolated Email Connectors (SMTP & HTTP API)
$smtpStmt = $pdo->prepare(
    'SELECT id, label, transport, host, port, encryption, username, password, http_config, from_email, from_name, priority, is_active, status, fail_count, last_used_at, last_error, updated_at
     FROM user_smtp_credentials
     WHERE user_id = ?
     ORDER BY priority ASC, id ASC LIMIT 250'
);
$smtpStmt->execute([$userId]);
$smtpServers = $smtpStmt->fetchAll(PDO::FETCH_ASSOC);
foreach ($smtpServers as &$s) {
    $s['password'] = '';
    $s['transport'] = !empty($s['transport']) ? (string) $s['transport'] : 'smtp';
    if (!empty($s['http_config'])) {
        $decodedHttp = json_decode((string) $s['http_config'], true);
        $s['http_config'] = is_array($decodedHttp) ? mask_execution_config_secrets($decodedHttp) : null;
    } else {
        $s['http_config'] = null;
    }
}
unset($s);

// 3. Fetch AI Agent Settings (for Provider Priority, Agent Mode, and Voice STT config)
$aiStmt = $pdo->prepare(
    'SELECT provider_priority, gemini_model, groq_model, custom_model, custom_endpoint, openrouter_model, agent_mode, owner_name, enabled, auto_reply_enabled, tools_config
     FROM ai_agent_settings
     WHERE user_id = ? LIMIT 1'
);
$aiStmt->execute([$userId]);
$aiSettings = $aiStmt->fetch(PDO::FETCH_ASSOC) ?: [
    'provider_priority' => 'gemini',
    'gemini_model' => '',
    'groq_model' => '',
    'custom_model' => 'gpt-4o',
    'custom_endpoint' => 'https://api.openai.com/v1',
    'openrouter_model' => '',
    'agent_mode' => 'personal',
    'owner_name' => trim((string)($user['name'] ?? 'Boss')) ?: 'Boss',
    'enabled' => 1,
    'auto_reply_enabled' => 1,
    'tools_config' => '{}'
];

$toolsConfig = json_decode((string) ($aiSettings['tools_config'] ?? '{}'), true) ?: [];
$voiceStt = is_array($toolsConfig['voice_stt'] ?? null) ? $toolsConfig['voice_stt'] : [];

// Quick statistics
$totalAiKeys = count($allKeys);
$activeAiKeys = count(array_filter($allKeys, fn($k) => (int) $k['is_active'] === 1));
$totalSmtp = count($smtpServers);
$activeSmtp = count(array_filter($smtpServers, fn($s) => (int) $s['is_active'] === 1));
