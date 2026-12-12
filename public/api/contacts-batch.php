<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

ApiHelper::sendSecurityHeaders();
$method = ApiHelper::requireMethod('POST', 'Batch contact ingestion requires POST.');

$user = ApiHelper::authenticateSessionOrApiKey([
    'order' => 'api_first',
    'method' => $method,
    'enforce_session_csrf' => 'strict',
    'rate_limit_endpoint' => 'contacts:batch',
    'required_scope' => 'contacts',
    'include_meta_error' => true,
    'unauthorized_error' => 'Invalid or missing API key. Provide Authorization: Bearer <key> or X-API-Key header.',
]);

$userId = (int) $user['user_id'];
$data = ApiHelper::jsonInput();

$batch = $data['contacts'] ?? [];
if (!is_array($batch) || empty($batch)) {
    json_response([
        'ok' => false,
        'error' => 'Missing batch array. Provide a JSON object with a "contacts" array property.',
        'meta_error' => [
            'message' => 'Missing required parameter: contacts.',
            'type' => 'OAuthException',
            'code' => 100,
        ],
    ], 422);
}

try {
    $result = ContactService::batchUpsert($userId, $batch);
} catch (OverflowException $e) {
    json_response([
        'ok' => false,
        'error' => $e->getMessage(),
        'meta_error' => [
            'message' => 'Payload too large.',
            'type' => 'PayloadTooLargeException',
            'code' => 413,
        ],
    ], 413);
} catch (Throwable $e) {
    json_response([
        'ok' => false,
        'error' => 'Failed to process batch: ' . $e->getMessage(),
    ], 500);
}

if (!empty($user['id'])) {
    log_api_request($userId, (int) $user['id'], 'contacts:batch', 200, "Batch processed {$result['processed']} contacts.");
}

json_response([
    'ok' => true,
    'message' => "Successfully processed {$result['processed']} contact(s).",
    'processed' => $result['processed'],
    'contacts' => $result['contacts'],
    'errors' => $result['errors'] ?: null,
], 200);
