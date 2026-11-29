<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

ApiHelper::sendSecurityHeaders();
$method = ApiHelper::resolveMethod(true);

// -------------------------------------------------------------------------
// PII Security Enforcement: Strictly reject phone numbers in URL query strings
// -------------------------------------------------------------------------
if (isset($_GET['phone'])) {
    json_response([
        'ok' => false,
        'error' => 'Security & Privacy Violation: Raw phone numbers cannot be transmitted in URL query parameters to prevent access log leakage. Use synthetic contact "id" in URL, or provide "phone" in the encrypted JSON request body.',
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
    'rate_limit_endpoint' => 'contacts',
    'include_meta_error' => true,
    'unauthorized_error' => 'Invalid or missing API key. Provide Authorization: Bearer <key> or X-API-Key header.',
]);

$userId = (int) $user['user_id'];

// -------------------------------------------------------------------------
// GET: Retrieve Directory or Single Contact by ID
// -------------------------------------------------------------------------
if ($method === 'GET') {
    // Single contact retrieval by ID
    if (isset($_GET['id']) && (int) $_GET['id'] > 0) {
        $contact = ContactService::getById($userId, (int) $_GET['id']);
        if (!$contact) {
            json_response([
                'ok' => false,
                'error' => 'Contact not found.',
            ], 404);
        }
        json_response([
            'ok' => true,
            'contact' => $contact,
        ], 200);
    }

    // Paginated directory listing with search & opt-in filtering
    $search = (string) ($_GET['search'] ?? $_GET['q'] ?? '');
    // F-FN-13: (int)'false' is 0, so ?opt_in=false silently filtered to the
    // opted-OUT list, and any garbage string did the same. Parse as boolean;
    // unrecognised values mean "no filter".
    $optIn = null;
    if (isset($_GET['opt_in']) && $_GET['opt_in'] !== '') {
        $optInParsed = filter_var($_GET['opt_in'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        $optIn = $optInParsed === null ? null : ($optInParsed ? 1 : 0);
    }
    $limit = (int) ($_GET['limit'] ?? 50);
    $offset = (int) ($_GET['offset'] ?? 0);

    $result = ContactService::list($userId, $search, $optIn, $limit, $offset);

    if (!empty($user['id'])) {
        log_api_request($userId, (int) $user['id'], 'contacts:list', 200, "Listed " . count($result['contacts']) . " contacts.");
    }

    json_response(array_merge(['ok' => true], $result), 200);
}

// -------------------------------------------------------------------------
// POST: Create / Upsert Contact (Single or Batch)
// -------------------------------------------------------------------------
if ($method === 'POST') {
    $data = request_json();
    if (empty($data)) {
        $data = $_POST;
    }

    // Handle batch array
    if (!empty($data['contacts']) && is_array($data['contacts'])) {
        try {
            $batchResult = ContactService::batchUpsert($userId, $data['contacts']);
            if (!empty($user['id'])) {
                log_api_request($userId, (int) $user['id'], 'contacts:batch', 200, "Upserted {$batchResult['processed']} contacts.");
            }
            json_response([
                'ok' => true,
                'message' => "Successfully processed {$batchResult['processed']} contact(s).",
                'processed' => $batchResult['processed'],
                'contacts' => $batchResult['contacts'],
                'errors' => $batchResult['errors'] ?: null,
            ], 200);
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
            // F-FN-12: a database failure is a 500, not a 422, and the raw
            // exception text must not leak to the client (contacts-batch.php
            // already uses 500 for the same failure).
            error_log('[api/contacts.php] Batch upsert failed: ' . $e->getMessage());
            json_response(['ok' => false, 'error' => 'Failed to save contacts.'], 500);
        }
    }

    // Handle single contact
    if (empty($data['phone'])) {
        json_response([
            'ok' => false,
            'error' => 'Missing contact payload. Provide phone (or an array of contacts).',
            'meta_error' => [
                'message' => 'Missing required parameter: phone.',
                'type' => 'OAuthException',
                'code' => 100,
            ],
        ], 422);
    }

    try {
        $contact = ContactService::upsert($userId, $data);
        if (!empty($user['id'])) {
            log_api_request($userId, (int) $user['id'], 'contacts:upsert', 200, "Upserted contact.");
        }
        json_response([
            'ok' => true,
            'message' => 'Contact saved successfully.',
            'contact' => $contact,
        ], 200);
    } catch (InvalidArgumentException $e) {
        json_response(['ok' => false, 'error' => $e->getMessage()], 422);
    } catch (Throwable $e) {
        json_response(['ok' => false, 'error' => 'Failed to save contact: ' . $e->getMessage()], 500);
    }
}

// -------------------------------------------------------------------------
// DELETE: Remove Contact by Synthetic ID (or JSON Body)
// -------------------------------------------------------------------------
if ($method === 'DELETE') {
    $data = request_json();
    $id = (int) ($data['id'] ?? $_GET['id'] ?? 0);
    $phone = trim((string) ($data['phone'] ?? ''));

    if ($id <= 0 && $phone === '') {
        json_response([
            'ok' => false,
            'error' => 'Specify contact "id" to delete (or provide "phone" in the request body).',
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
        log_api_request($userId, (int) $user['id'], 'contacts:delete', 200, "Deleted contact {$id}.");
    }

    json_response([
        'ok' => true,
        'message' => 'Contact deleted successfully.',
        'deleted_count' => 1,
    ], 200);
}

json_response([
    'ok' => false,
    'error' => "Method {$method} not allowed. Supported methods: GET, POST, DELETE.",
], 405);
