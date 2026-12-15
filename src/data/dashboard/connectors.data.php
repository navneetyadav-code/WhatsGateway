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
