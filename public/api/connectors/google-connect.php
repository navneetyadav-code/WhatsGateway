<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

ApiHelper::sendSecurityHeaders();
require_auth();

$user = current_user();
$userId = (int) $user['id'];
$pdo = Database::pdo();

$creds = get_google_oauth_client_credentials($pdo, $userId);
if (!$creds) {
    flash('error', 'Please save your Google OAuth Client ID and Client Secret before connecting.');
    redirect_to('/index.php?page=connectors');
}

$state = bin2hex(random_bytes(32));
$_SESSION['google_oauth_state'] = $state;
$_SESSION['google_oauth_state_ts'] = time();
$_SESSION['google_oauth_popup'] = (($_GET['popup'] ?? '') === '1');

$redirectUri = google_oauth_redirect_uri();
$authUrl = build_google_oauth_auth_url($creds['client_id'], $redirectUri, $state);

header('Location: ' . $authUrl, true, 302);
exit;
