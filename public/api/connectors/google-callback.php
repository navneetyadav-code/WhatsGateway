<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

ApiHelper::sendSecurityHeaders();
require_auth();

$user = current_user();
$userId = (int) $user['id'];
$pdo = Database::pdo();

$expectedState = (string) ($_SESSION['google_oauth_state'] ?? '');
$stateTs = (int) ($_SESSION['google_oauth_state_ts'] ?? 0);
unset($_SESSION['google_oauth_state'], $_SESSION['google_oauth_state_ts']);

$providedState = (string) ($_GET['state'] ?? '');
if ($expectedState === '' || $providedState === '' || !hash_equals($expectedState, $providedState) || ($stateTs > 0 && (time() - $stateTs) > 900)) {
    flash('error', 'Google OAuth state verification failed or expired. Please try connecting again.');
    redirect_to('/index.php?page=connectors');
}

if (!empty($_GET['error'])) {
    $errDesc = trim((string) ($_GET['error_description'] ?? $_GET['error']));
    mark_google_oauth_error($pdo, $userId, 'error', 'Google OAuth cancelled or denied: ' . $errDesc);
    flash('error', 'Google connection was not completed.');
    redirect_to('/index.php?page=connectors');
}

$code = trim((string) ($_GET['code'] ?? ''));
if ($code === '') {
    flash('error', 'Missing authorization code from Google.');
    redirect_to('/index.php?page=connectors');
}

$creds = get_google_oauth_client_credentials($pdo, $userId);
if (!$creds) {
    flash('error', 'Google OAuth client credentials are not configured.');
    redirect_to('/index.php?page=connectors');
}

$redirectUri = google_oauth_redirect_uri();
$tokenResp = safe_curl_request('https://oauth2.googleapis.com/token', [
    'method' => 'POST',
    'headers' => ['Content-Type: application/x-www-form-urlencoded'],
    'body' => http_build_query([
        'code' => $code,
        'client_id' => $creds['client_id'],
        'client_secret' => $creds['client_secret'],
        'redirect_uri' => $redirectUri,
        'grant_type' => 'authorization_code',
    ]),
    'timeout' => 15,
]);

$tokenData = json_decode((string) ($tokenResp['body'] ?? ''), true);
if (($tokenResp['status'] ?? 0) < 200 || ($tokenResp['status'] ?? 0) >= 300 || !is_array($tokenData) || empty($tokenData['access_token'])) {
    $errMsg = is_array($tokenData) ? (string) ($tokenData['error_description'] ?? $tokenData['error'] ?? 'Token exchange failed') : 'Token exchange failed';
    mark_google_oauth_error($pdo, $userId, 'error', $errMsg);
    flash('error', 'Could not complete Google authorization. Please check your OAuth credentials and redirect URI.');
    redirect_to('/index.php?page=connectors');
}

$connectedEmail = '';
try {
    $profileResp = safe_curl_request('https://gmail.googleapis.com/gmail/v1/users/me/profile', [
        'method' => 'GET',
        'headers' => ['Authorization: Bearer ' . (string) $tokenData['access_token']],
        'timeout' => 10,
    ]);
    $profileData = json_decode((string) ($profileResp['body'] ?? ''), true);
    if (is_array($profileData) && !empty($profileData['emailAddress'])) {
        $connectedEmail = trim((string) $profileData['emailAddress']);
    }
} catch (Throwable $e) {
    $connectedEmail = '';
}

$tokenData['connected_email'] = $connectedEmail;
save_google_oauth_tokens($pdo, $userId, $tokenData);

flash('success', $connectedEmail !== '' ? "Google account ({$connectedEmail}) connected." : 'Google account connected.');
redirect_to('/index.php?page=connectors');
