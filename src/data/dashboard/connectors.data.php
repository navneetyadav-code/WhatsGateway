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

$systemCatalog = system_tools_catalog();
$gmailToolSlugs = array_keys(array_filter(
    $systemCatalog,
    static fn(array $meta, string $slug): bool => (($meta['group'] ?? '') === 'gmail') || str_starts_with($slug, 'gmail_'),
    ARRAY_FILTER_USE_BOTH
));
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

$lastDigestJob = null;
if ($userId > 0) {
    try {
        $jobStmt = $pdo->prepare(
            'SELECT id, status, total_emails, processed_emails, failed_emails, promo_spam_count,
                    error_message, started_at, completed_at, updated_at, created_at
             FROM ai_email_digest_jobs
             WHERE user_id = ?
             ORDER BY id DESC
             LIMIT 1'
        );
        $jobStmt->execute([$userId]);
        $row = $jobStmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            $updatedStr = (string) ($row['updated_at'] ?? $row['started_at'] ?? $row['created_at'] ?? '');
            $updatedTs = $updatedStr !== '' ? strtotime($updatedStr . ' UTC') : false;
            $isStale = in_array((string) $row['status'], ['pending', 'running'], true)
                && $updatedTs !== false
                && (time() - $updatedTs) >= 600;
            $row['is_stale'] = $isStale;
            $lastDigestJob = $row;
        }
    } catch (Throwable $e) {
        $lastDigestJob = null;
    }
}
