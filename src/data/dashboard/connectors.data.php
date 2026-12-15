<?php

declare(strict_types=1);

$connectorRow = get_user_oauth_connector($pdo, $userId, 'google');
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
