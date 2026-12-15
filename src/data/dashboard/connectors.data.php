<?php

declare(strict_types=1);

$userId = isset($user['id']) ? (int) $user['id'] : (isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : 0);
$connectorRow = $userId > 0 ? get_user_oauth_connector($pdo, $userId, 'google') : null;
$googleConnector = summarize_google_connector_for_ui($connectorRow);
$googleRedirectUri = google_oauth_redirect_uri();

$decryptedClientId = '';
if ($connectorRow && !empty($connectorRow['client_id_enc'])) {
    try {
        $decryptedClientId = Crypto::decrypt((string) $connectorRow['client_id_enc']);
    } catch (Throwable $e) {
        $decryptedClientId = '';
    }
}

$gmailToolSlugs = ['gmail_search', 'gmail_read', 'gmail_send', 'gmail_daily_summary'];
$systemCatalog = system_tools_catalog();
$rawToolsConfig = null;
if ($userId > 0) {
    try {
        $cfgStmt = $pdo->prepare('SELECT tools_config FROM ai_agent_settings WHERE user_id = ? LIMIT 1');
        $cfgStmt->execute([$userId]);
        $cfgRow = $cfgStmt->fetch(PDO::FETCH_ASSOC);
        $rawToolsConfig = $cfgRow['tools_config'] ?? null;
    } catch (Throwable $e) {
        $rawToolsConfig = null;
    }
}

$decodedToolsCfg = is_string($rawToolsConfig) && trim($rawToolsConfig) !== '' ? json_decode($rawToolsConfig, true) : null;
$systemToolToggles = is_array($decodedToolsCfg['system_tools'] ?? null) ? $decodedToolsCfg['system_tools'] : [];

$gmailToolsForUi = [];
foreach ($gmailToolSlugs as $slug) {
    if (!isset($systemCatalog[$slug])) {
        continue;
    }
    $meta = $systemCatalog[$slug];
    $enabled = array_key_exists($slug, $systemToolToggles) ? (bool) $systemToolToggles[$slug] : true;
    $gmailToolsForUi[] = [
        'slug' => $slug,
        'display_name' => (string) ($meta['display_name'] ?? $slug),
        'description' => (string) ($meta['description'] ?? ''),
        'enabled' => $enabled,
    ];
}
