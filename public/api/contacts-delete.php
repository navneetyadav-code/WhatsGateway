<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

ApiHelper::sendSecurityHeaders();
$method = ApiHelper::requireMethod(['POST', 'DELETE'], 'Secure contact deletion requires POST or DELETE with JSON body.');

// -------------------------------------------------------------------------
// PII Security Enforcement: Strictly reject phone numbers in query strings
// -------------------------------------------------------------------------
if (isset($_GET['phone'])) {
    json_response([
        'ok' => false,
        'error' => 'Security & Privacy Violation: Raw phone numbers cannot be transmitted in URL query parameters to prevent access log leakage. Transmit the phone number securely inside the encrypted JSON request body.',
        'meta_error' => [
            'message' => 'Personally Identifiable Information (PII) rejected in query string.',
            'type' => 'PrivacyException',
            'code' => 400,
        ],
    ], 400);
}

$user = ApiHelper::authenticateSessionOrApiKey([
    'order' => 'api_first',
    'method' => $method,
    'enforce_session_csrf' => 'strict',
    'rate_limit_endpoint' => 'contacts:delete',
    'required_scope' => 'contacts',
    'include_meta_error' => true,
    'unauthorized_error' => 'Invalid or missing API key. Provide Authorization: Bearer <key> or X-API-Key header.',
]);

$userId = (int) $user['user_id'];
$data = ApiHelper::jsonInput();

$id = (int) ($data['id'] ?? 0);
$phone = trim((string) ($data['phone'] ?? ''));

if ($id <= 0 && $phone === '') {
    json_response([
        'ok' => false,
        'error' => 'Provide either contact "id" or "phone" in the request body to delete.',
    ], 422);
}

$deleted = false;
if ($id > 0) {
    $deleted = ContactService::deleteById($userId, $id);
} else {
    $deleted = ContactService::deleteByPhone($userId, $phone);
}

if (!$deleted) {
    json_response([
        'ok' => false,
        'error' => 'Contact not found or already deleted.',
    ], 404);
}

if (!empty($user['id'])) {
    log_api_request($userId, (int) $user['id'], 'contacts:delete', 200, "Deleted contact {$id}/[redacted].");
}

json_response([
    'ok' => true,
    'message' => 'Contact deleted successfully.',
    'deleted_count' => 1,
], 200);
