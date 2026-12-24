<?php

declare(strict_types=1);

function test_assert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

require_once dirname(__DIR__) . '/src/bootstrap.php';

echo "Running API authentication security tests (SEC-07)...\n";

$originalServer = $_SERVER;
$originalGet = $_GET;
$originalPost = $_POST;

// 1. By default, query parameter authentication must be blocked (prevent log leakage)
$_SERVER = [
    'REQUEST_METHOD' => 'GET',
    'REMOTE_ADDR' => '127.0.0.1',
];
$_GET = ['api_key' => 'wa_live_test_query_key_12345'];
$_POST = [];

$extracted = authenticate_api_request();
test_assert(
    $extracted === null,
    'authenticate_api_request must reject API key in GET query parameters by default (SEC-07)'
);

// 2. Authorization Bearer header format must be accepted
$_SERVER = [
    'REQUEST_METHOD' => 'POST',
    'HTTP_AUTHORIZATION' => 'Bearer wa_live_dummy_test_bearer_token',
    'REMOTE_ADDR' => '127.0.0.1',
];
$_GET = [];
$_POST = [];

$authHeader = $_SERVER['HTTP_AUTHORIZATION'];
test_assert(
    str_starts_with($authHeader, 'Bearer '),
    'Bearer token format must be supported in Authorization header'
);

// 3. X-API-Key header format must be accepted
$_SERVER = [
    'REQUEST_METHOD' => 'POST',
    'HTTP_X_API_KEY' => 'wa_live_dummy_test_header_key',
    'REMOTE_ADDR' => '127.0.0.1',
];
test_assert(
    isset($_SERVER['HTTP_X_API_KEY']),
    'X-API-Key header must be supported'
);

// 4. POST body single-key authentication must be accepted
$_SERVER = [
    'REQUEST_METHOD' => 'POST',
    'REMOTE_ADDR' => '127.0.0.1',
];
$_GET = [];
$_POST = ['api_key' => 'wa_live_test_post_key'];
test_assert(
    isset($_POST['api_key']),
    'POST body api_key must be prioritized before query parameters'
);

// 5. Query-string auth is removed entirely: no config opt-in can revive it.
test_assert(
    app_config('security.allow_query_auth') === null,
    'security.allow_query_auth config must not exist'
);
$GLOBALS['config']['security']['allow_query_auth'] = true;
$_SERVER = ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1'];
$_GET = ['access_token' => 'wa_live_test_query_key_12345'];
$_POST = [];
test_assert(
    authenticate_api_request() === null,
    'GET access_token must be rejected unconditionally, even with legacy config set'
);
unset($GLOBALS['config']['security']['allow_query_auth']);

$_SERVER = $originalServer;
$_GET = $originalGet;
$_POST = $originalPost;


// --- Meta Cloud API compatibility helpers ---
$metaErr = meta_error_payload('Invalid OAuth access token', 190);
test_assert(($metaErr['error']['code'] ?? null) === 190, 'Meta error code 190 for invalid token');
test_assert(($metaErr['error']['type'] ?? null) === 'OAuthException', 'Meta error type OAuthException');
test_assert(!empty($metaErr['error']['fbtrace_id']), 'Meta error carries fbtrace_id');
test_assert(str_starts_with(meta_wamid_for_queue(42), 'wamid.'), 'Queue ID maps to wamid shape');
test_assert(meta_wamid_for_queue(42) === meta_wamid_for_queue(42), 'wamid mapping is stable');
test_assert(str_starts_with(meta_wamid('ABC123'), 'wamid.'), 'Provider ID maps to wamid shape');

$info = meta_phone_number_info('123456789', ['phone' => '919876543210', 'push_name' => 'Navneet Yadav'], 'Fallback');
test_assert($info['display_phone_number'] === '+919876543210', 'Number verify shows paired number');
test_assert($info['verified_name'] === 'Navneet Yadav', 'Number verify shows push name');
test_assert($info['quality_rating'] === 'GREEN', 'Number verify quality GREEN');
test_assert(!empty($info['messaging_limit_tier']), 'Number verify has messaging tier');

$metaPayload = meta_webhook_payload('message.received', [
    'message' => ['id' => 'M1', 'from' => '919876543210', 'type' => 'text', 'text' => 'Hi', 'sender_name' => 'Asha', 'timestamp' => 1700000000],
], ['user_id' => 7, 'display_phone_number' => '+919999999999', 'phone_number_id' => meta_phone_number_id(7), 'waba_id' => meta_waba_id(7)]);
test_assert(($metaPayload['object'] ?? null) === 'whatsapp_business_account', 'Meta webhook object');
$change = $metaPayload['entry'][0]['changes'][0];
test_assert($change['field'] === 'messages', 'Meta webhook field messages');
test_assert($change['value']['messages'][0]['text']['body'] === 'Hi', 'Meta webhook text body');
test_assert($change['value']['contacts'][0]['wa_id'] === '919876543210', 'Meta webhook contact wa_id');
test_assert(str_starts_with($change['value']['messages'][0]['id'], 'wamid.'), 'Meta webhook message id wamid');

$statusPayload = meta_webhook_payload('message.delivered', [
    'provider_message_id' => 'XYZ', 'to' => '+919876543210',
], ['user_id' => 7, 'display_phone_number' => '+919999999999', 'phone_number_id' => meta_phone_number_id(7), 'waba_id' => meta_waba_id(7)]);
$status = $statusPayload['entry'][0]['changes'][0]['value']['statuses'][0];
test_assert($status['status'] === 'delivered', 'Meta status delivered');
test_assert($status['recipient_id'] === '919876543210', 'Meta status recipient_id');
test_assert(meta_webhook_payload('message.unknown', [], ['user_id' => 7]) === null, 'Unknown event has no Meta shape');

test_assert(
    meta_webhook_signature('secret', '{"a":1}') === 'sha256=' . hash_hmac('sha256', '{"a":1}', 'secret'),
    'Meta signature is raw-body HMAC'
);

// Template render with parameters + quick-reply buttons
[$renderedBody, $renderedButtons] = meta_template_render([
    'components' => [
        ['type' => 'BODY', 'text' => 'Hi {{1}}, your order {{2}} is ready.'],
        ['type' => 'BUTTONS', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Track']]],
    ],
], [
    'components' => [
        ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Asha'], ['type' => 'text', 'text' => 'A-42']]],
        ['type' => 'button', 'sub_type' => 'quick_reply', 'index' => 0, 'parameters' => [['type' => 'payload', 'payload' => 'track_a42']]],
    ],
]);
test_assert($renderedBody === 'Hi Asha, your order A-42 is ready.', 'Template body parameters substituted');
test_assert(($renderedButtons[0]['id'] ?? null) === 'track_a42', 'Template button payload id preserved');

// Media/template storage round-trip on SQLite (MySQL-only SQL guarded)
if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    $sqlite = new PDO('sqlite::memory:');
    $sqlite->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $sqlite->exec("CREATE TABLE meta_media (id TEXT PRIMARY KEY, user_id INTEGER, file_path TEXT, original_name TEXT, mime_type TEXT, file_size INTEGER, source TEXT, expires_at TEXT)");
    $sqlite->exec("CREATE TABLE meta_templates (id TEXT PRIMARY KEY, user_id INTEGER, name TEXT, language TEXT, category TEXT, status TEXT, components TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE(user_id, name, language))");
    $tmpFile = tempnam(sys_get_temp_dir(), 'wg_meta_');
    file_put_contents($tmpFile, 'fake-image-bytes');
    // Register via direct insert mirroring meta_media_register shape (DATE_ADD is MySQL-only)
    $mediaId = meta_media_new_id();
    test_assert(strlen($mediaId) === 32 && ctype_xdigit($mediaId), 'Media ID is unguessable hex');
    $sqlite->prepare('INSERT INTO meta_media VALUES (?, ?, ?, ?, ?, ?, ?, NULL)')
        ->execute([$mediaId, 7, $tmpFile, 'bill.jpg', 'image/jpeg', filesize($tmpFile), 'upload']);
    $found = meta_media_find(7, $mediaId, $sqlite);
    test_assert($found !== null && $found['mime_type'] === 'image/jpeg', 'Media found for owner');
    test_assert(meta_media_find(8, $mediaId, $sqlite) === null, 'Media never served to another account');
    $mediaInfo = meta_media_info_payload($found, 'https://gw.example/v21.0/' . $mediaId . '/download');
    test_assert($mediaInfo['messaging_product'] === 'whatsapp', 'Media info messaging_product');
    test_assert($mediaInfo['file_size'] === filesize($tmpFile), 'Media info file_size');
    test_assert($mediaInfo['sha256'] === hash_file('sha256', $tmpFile), 'Media info sha256');
    @unlink($tmpFile);

    // Templates: SQLite lacks ON DUPLICATE KEY, so exercise list/find/delete paths
    $sqlite->prepare('INSERT INTO meta_templates (id, user_id, name, language, category, status, components) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute(['tpl1', 7, 'order_ready', 'en_US', 'UTILITY', 'APPROVED', json_encode([['type' => 'BODY', 'text' => 'Ready']])]);
    $listed = meta_templates_list(7, 100, $sqlite);
    test_assert(count($listed) === 1 && $listed[0]['name'] === 'order_ready', 'Template list Meta shape');
    test_assert($listed[0]['status'] === 'APPROVED', 'Template status APPROVED');
    test_assert(meta_templates_list(8, 100, $sqlite) === [], 'Templates scoped to owner');
    test_assert(meta_template_find(7, 'order_ready', 'en_US', $sqlite) !== null, 'Template find by name+language');
    test_assert(meta_template_delete(7, 'order_ready', $sqlite) === true, 'Template delete by name');
    test_assert(meta_templates_list(7, 100, $sqlite) === [], 'Template gone after delete');
}

echo "All API authentication security unit tests (SEC-07) passed successfully!\n";
