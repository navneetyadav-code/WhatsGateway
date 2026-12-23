<?php

declare(strict_types=1);

putenv('APP_KEY=base64:' . base64_encode(str_repeat('S', 32)));
$_ENV['APP_KEY'] = getenv('APP_KEY');

require_once dirname(__DIR__) . '/src/lib/Crypto.php';

function assert_true(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

echo "Running Batch 8A secret encryption & masking behavioral tests...\n";

$rawConfig = [
    'method' => 'POST',
    'url' => 'https://api.example.com/v1/orders',
    'headers' => [
        'Content-Type' => 'application/json',
        'Authorization' => 'Bearer live_secret_token_999',
        'X-API-Key' => 'sk-live-abcdef123456',
    ],
];

// 1. Encrypt sensitive headers at rest, leave non-sensitive headers readable
$encrypted = encrypt_execution_config_secrets($rawConfig);
assert_true($encrypted['headers']['Content-Type'] === 'application/json', 'Non-sensitive header stays readable');
assert_true(str_starts_with($encrypted['headers']['Authorization'], 'enc:v1:'), 'Authorization header is encrypted');
assert_true(str_starts_with($encrypted['headers']['X-API-Key'], 'enc:v1:'), 'X-API-Key header is encrypted');
assert_true(!str_contains($encrypted['headers']['Authorization'], 'live_secret_token_999'), 'Plaintext bearer token absent');

// 2. Masked edit preserves existing encrypted secret
$editedWithMask = [
    'method' => 'POST',
    'url' => 'https://api.example.com/v2/orders',
    'headers' => [
        'Content-Type' => 'application/json',
        'Authorization' => '********',
        'X-API-Key' => 'sk-new-key-777',
    ],
];
$preserved = encrypt_execution_config_secrets($editedWithMask, $encrypted);
assert_true($preserved['headers']['Authorization'] === $encrypted['headers']['Authorization'], 'Masked Authorization preserves existing encrypted token');
assert_true(str_starts_with($preserved['headers']['X-API-Key'], 'enc:v1:'), 'Updated X-API-Key is encrypted');

// 3. Decrypt restores exact plaintext for execution
$decrypted = decrypt_execution_config_secrets($preserved);
assert_true($decrypted['headers']['Authorization'] === 'Bearer live_secret_token_999', 'Decrypted Authorization matches original');
assert_true($decrypted['headers']['X-API-Key'] === 'sk-new-key-777', 'Decrypted X-API-Key matches updated key');

// 4. Mask / redact for UI and ZIP export
$uiMasked = mask_execution_config_secrets($encrypted);
assert_true($uiMasked['headers']['Authorization'] === '********', 'UI mask hides Authorization');
assert_true($uiMasked['headers']['Content-Type'] === 'application/json', 'UI mask keeps Content-Type');

$zipRedacted = mask_execution_config_secrets($encrypted, '__REDACTED__');
assert_true($zipRedacted['headers']['Authorization'] === '__REDACTED__', 'ZIP export redacts Authorization');
assert_true($zipRedacted['headers']['X-API-Key'] === '__REDACTED__', 'ZIP export redacts X-API-Key');

// 5. Legacy plaintext passes through decrypt cleanly
$legacyConfig = ['headers' => ['Authorization' => 'Bearer legacy-plain']];
$legacyDecrypted = decrypt_execution_config_secrets($legacyConfig);
assert_true($legacyDecrypted['headers']['Authorization'] === 'Bearer legacy-plain', 'Legacy plaintext passes through decrypt');

// 6. save-ai-key mirror helper encrypts plaintext once and never double-encrypts
$newKey = 'AIzaSyTestPlainKey123';
$mirroredNew = encrypt_credential_if_plain($newKey);
assert_true(str_starts_with((string) $mirroredNew, 'enc:v1:'), 'New mirrored AI key is encrypted');
assert_true(encrypt_credential_if_plain($mirroredNew) === $mirroredNew, 'Already-encrypted key is not double-encrypted');
assert_true(decrypt_credential((string) $mirroredNew) === $newKey, 'PHP legacy reader decrypt_credential() recovers original key');

// 7. Idempotent backfill across ai_agent_settings, ai_custom_tools, and webhooks
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo->exec('CREATE TABLE ai_agent_settings (user_id INTEGER PRIMARY KEY, gemini_api_key TEXT, groq_api_key TEXT, custom_api_key TEXT, openrouter_api_key TEXT)');
$pdo->exec('CREATE TABLE ai_custom_tools (id INTEGER PRIMARY KEY AUTOINCREMENT, execution_config TEXT)');
$pdo->exec('CREATE TABLE webhooks (user_id INTEGER PRIMARY KEY, secret TEXT, secret_alt TEXT)');

$pdo->prepare('INSERT INTO ai_agent_settings VALUES (1, ?, ?, ?, ?)')->execute(['plain-gem', 'plain-groq', '', null]);
$pdo->prepare('INSERT INTO ai_custom_tools (execution_config) VALUES (?)')->execute([json_encode(['headers' => ['Authorization' => 'Bearer plain-tool-tok', 'Content-Type' => 'application/json']])]);
$pdo->prepare('INSERT INTO webhooks VALUES (1, ?, ?)')->execute(['plain-wh-secret', 'plain-wh-alt']);

$run1 = backfill_encrypt_legacy_secrets($pdo);
assert_true($run1 === ['ai_agent_settings' => 1, 'ai_custom_tools' => 1, 'webhooks' => 1], 'First backfill run encrypts all 3 classes');

$aiAfter = $pdo->query('SELECT * FROM ai_agent_settings WHERE user_id = 1')->fetch();
assert_true(str_starts_with($aiAfter['gemini_api_key'], 'enc:v1:') && decrypt_credential($aiAfter['gemini_api_key']) === 'plain-gem', 'Backfilled gemini_api_key decrypts cleanly');
assert_true(str_starts_with($aiAfter['groq_api_key'], 'enc:v1:') && decrypt_credential($aiAfter['groq_api_key']) === 'plain-groq', 'Backfilled groq_api_key decrypts cleanly');
assert_true($aiAfter['custom_api_key'] === '', 'Empty AI key stays empty');

$toolAfter = json_decode((string) $pdo->query('SELECT execution_config FROM ai_custom_tools WHERE id = 1')->fetchColumn(), true);
assert_true(str_starts_with($toolAfter['headers']['Authorization'], 'enc:v1:'), 'Backfilled tool Authorization is encrypted');
assert_true(decrypt_execution_config_secrets($toolAfter)['headers']['Authorization'] === 'Bearer plain-tool-tok', 'Backfilled tool Authorization decrypts cleanly');
assert_true($toolAfter['headers']['Content-Type'] === 'application/json', 'Non-sensitive tool header untouched');

$whAfter = $pdo->query('SELECT * FROM webhooks WHERE user_id = 1')->fetch();
assert_true(str_starts_with($whAfter['secret'], 'enc:v1:') && decrypt_credential($whAfter['secret']) === 'plain-wh-secret', 'Backfilled webhook secret decrypts cleanly');
assert_true(str_starts_with($whAfter['secret_alt'], 'enc:v1:') && decrypt_credential($whAfter['secret_alt']) === 'plain-wh-alt', 'Backfilled webhook secret_alt decrypts cleanly');

// Second run must be a strict no-op (idempotent)
$run2 = backfill_encrypt_legacy_secrets($pdo);
assert_true($run2 === ['ai_agent_settings' => 0, 'ai_custom_tools' => 0, 'webhooks' => 0], 'Second backfill run is idempotent (0 updates)');


// 8. Explicit auth fields build real outbound headers (tester + agent parity)
assert_true(execution_config_auth_headers(['auth_type' => 'bearer', 'auth_token' => 'tok123']) === ['Authorization' => 'Bearer tok123'], 'Bearer auth_type builds Authorization header');
assert_true(execution_config_auth_headers(['auth_type' => 'bearer', 'auth_token' => 'Bearer tok123']) === ['Authorization' => 'Bearer tok123'], 'Bearer prefix is not doubled');
assert_true(execution_config_auth_headers(['auth_type' => 'x_api_key', 'auth_token' => 'key123']) === ['X-API-Key' => 'key123'], 'X-API-Key auth_type builds header');
assert_true(execution_config_auth_headers(['auth_type' => 'raw', 'auth_header' => 'Authorization: Bearer raw123']) === ['Authorization' => 'Bearer raw123'], 'Raw header with name is parsed');
assert_true(execution_config_auth_headers(['auth_type' => 'raw', 'auth_header' => 'Bearer raw123']) === ['Authorization' => 'Bearer raw123'], 'Raw header without name defaults to Authorization');
assert_true(execution_config_auth_headers(['bearer_token' => 'tok999']) === ['Authorization' => 'Bearer tok999'], 'Bare bearer_token field implies bearer auth');
assert_true(execution_config_auth_headers(['api_key' => 'key999']) === ['X-API-Key' => 'key999'], 'Bare api_key field implies X-API-Key auth');
assert_true(execution_config_auth_headers(['auth_type' => 'none', 'auth_token' => 'tok123']) === [], 'No-auth type sends nothing');
assert_true(execution_config_auth_headers(['auth_type' => 'bearer', 'auth_token' => '********']) === [], 'Masked token is never sent');
assert_true(execution_config_auth_headers(['headers' => ['Authorization' => 'Bearer in-headers']]) === [], 'Header-stored auth needs no explicit fields');

// 9. Masked-secret detection + case-insensitive restore from stored tool
assert_true(execution_config_has_masked_secrets(['headers' => ['Authorization' => '********']]), 'Masked Authorization detected');
assert_true(!execution_config_has_masked_secrets(['headers' => ['Authorization' => 'Bearer real']]), 'Real Authorization not flagged');
$storedTool = encrypt_execution_config_secrets(['headers' => ['Authorization' => 'Bearer stored-secret']]);
$postedMasked = ['headers' => ['authorization' => '********']];
$restored = decrypt_execution_config_secrets(encrypt_execution_config_secrets($postedMasked, $storedTool));
assert_true($restored['headers']['authorization'] === 'Bearer stored-secret', 'Masked secret restores case-insensitively from stored tool');
assert_true(!execution_config_has_masked_secrets($restored), 'Restored config carries no mask');

// 10. auth_header/raw_header fields are encrypted + masked like other secrets
$rawFieldConfig = encrypt_execution_config_secrets(['auth_type' => 'raw', 'auth_header' => 'Authorization: Bearer field-secret']);
assert_true(str_starts_with($rawFieldConfig['auth_header'], 'enc:v1:'), 'auth_header encrypted at rest');
assert_true(mask_execution_config_secrets($rawFieldConfig)['auth_header'] === '********', 'auth_header masked for UI');
assert_true(decrypt_execution_config_secrets($rawFieldConfig)['auth_header'] === 'Authorization: Bearer field-secret', 'auth_header decrypts for execution');

// 11. Malformed stored auth header ("Authorization: Bearer …" as the value)
// is normalised on save and repaired at execution time
$malformedStored = encrypt_execution_config_secrets(['headers' => ['Authorization' => 'Authorization: Bearer wa_live_abc123']]);
$malformedDecrypted = decrypt_execution_config_secrets($malformedStored);
assert_true($malformedDecrypted['headers']['Authorization'] === 'Bearer wa_live_abc123', 'Header-name prefix stripped from stored Authorization value');
assert_true(!isset($malformedDecrypted['headers']['X-API-Key']), 'Bearer wa_live_ stays Authorization, not X-API-Key');
// Legacy row saved before the fix (plaintext malformed value) repairs on decrypt
$legacyMalformed = decrypt_execution_config_secrets(['headers' => ['Authorization' => 'Authorization: Bearer wa_live_legacy1']]);
assert_true($legacyMalformed['headers']['Authorization'] === 'Bearer wa_live_legacy1', 'Legacy malformed Authorization repaired at execution');
// Bare WhatsGateway key under Authorization routes to X-API-Key
$bareKey = decrypt_execution_config_secrets(['headers' => ['Authorization' => 'wa_live_barekey123']]);
assert_true(($bareKey['headers']['X-API-Key'] ?? '') === 'wa_live_barekey123' && !isset($bareKey['headers']['Authorization']), 'Bare wa_live_ routes to X-API-Key');
// Prefix naming a different header is honoured
$prefixedKey = decrypt_execution_config_secrets(['headers' => ['Authorization' => 'X-API-Key: wa_live_prefixed1']]);
assert_true(($prefixedKey['headers']['X-API-Key'] ?? '') === 'wa_live_prefixed1', 'X-API-Key prefix inside Authorization value is honoured');
// Explicit auth fields with pasted header line do not double up
assert_true(execution_config_auth_headers(['auth_type' => 'bearer', 'auth_token' => 'Authorization: Bearer tok456']) === ['Authorization' => 'Bearer tok456'], 'Bearer token with header-name prefix normalised');
assert_true(execution_config_auth_headers(['auth_type' => 'x_api_key', 'auth_token' => 'X-API-Key: key456']) === ['X-API-Key' => 'key456'], 'X-API-Key token with header-name prefix normalised');

// 12. Masks carrying scheme/header prefixes are recognised, restored, never sent
assert_true(is_masked_secret_value('Bearer ********'), 'Bearer-prefixed mask recognised');
assert_true(is_masked_secret_value('Authorization: Bearer ********'), 'Header-line mask recognised');
assert_true(execution_config_has_masked_secrets(['headers' => ['Authorization' => 'Bearer ********']]), 'Bearer-prefixed masked Authorization detected');
assert_true(execution_config_auth_headers(['auth_type' => 'bearer', 'auth_token' => 'Bearer ********']) === [], 'Bearer-prefixed masked token is never sent');
$postedBearerMask = ['headers' => ['Authorization' => 'Authorization: Bearer ********']];
$restoredBearerMask = decrypt_execution_config_secrets(encrypt_execution_config_secrets($postedBearerMask, $storedTool));
assert_true($restoredBearerMask['headers']['Authorization'] === 'Bearer stored-secret', 'Header-line mask restores stored secret on re-save');

// 13. Leftover enc:v1: ciphertext after decrypt is flagged, never sent
assert_true(execution_config_has_masked_secrets(['headers' => ['Authorization' => 'enc:v1:not-decryptable']]), 'Undecrypted enc:v1 Authorization flagged');
assert_true(execution_config_has_masked_secrets(['auth_token' => 'enc:v1:not-decryptable']), 'Undecrypted enc:v1 auth_token flagged');

// 14. Create-flow re-save (tool_id=0, existing loaded by slug) preserves secret
$existingBySlug = encrypt_execution_config_secrets(['headers' => ['Authorization' => 'Bearer slug-secret']]);
$createFlowResave = encrypt_execution_config_secrets(['headers' => ['Authorization' => '********']], $existingBySlug);
assert_true(decrypt_execution_config_secrets($createFlowResave)['headers']['Authorization'] === 'Bearer slug-secret', 'Create-flow masked re-save preserves stored secret');

// 15. Exact live failure: whole header line pasted into the Bearer token
// field; UI prepends "Bearer ", stored value is
// "Bearer Authorization: Bearer wa_live_…". Run Test posts the masked
// config, restore must yield a single Bearer, not the doubled form that
// made the Meta endpoint extract "Authorization" as the token (error 190).
$liveStored = encrypt_execution_config_secrets(['headers' => [
    'Authorization' => 'Bearer Authorization: Bearer <redacted>',
    'Content-Type' => 'application/json',
]]);
$livePosted = mask_execution_config_secrets($liveStored);
assert_true($livePosted['headers']['Authorization'] === '********', 'Live scenario: Run Test posts masked Authorization');
$liveDecrypted = decrypt_execution_config_secrets(encrypt_execution_config_secrets($livePosted, $liveStored));
assert_true(!execution_config_has_masked_secrets($liveDecrypted), 'Live scenario: restored config carries no mask (no 422)');
assert_true($liveDecrypted['headers']['Authorization'] === 'Bearer <redacted>', 'Live scenario: doubled Bearer/header-name collapses to single Bearer');
// Double-Bearer and Bearer-prefixed X-API-Key forms collapse too
$doubleBearer = decrypt_execution_config_secrets(['headers' => ['Authorization' => 'Bearer Bearer <redacted>']]);
assert_true($doubleBearer['headers']['Authorization'] === 'Bearer <redacted>', 'Double Bearer collapses');
$bearerApiKeyLine = decrypt_execution_config_secrets(['headers' => ['Authorization' => 'Bearer X-API-Key: <redacted>']]);
assert_true(($bearerApiKeyLine['headers']['X-API-Key'] ?? '') === '<redacted>', 'Bearer + X-API-Key line honours named header');
assert_true(execution_config_auth_headers(['auth_type' => 'bearer', 'auth_token' => 'Bearer Authorization: Bearer <redacted>']) === ['Authorization' => 'Bearer <redacted>'], 'Bearer field with pasted header line normalised');
assert_true(execution_config_auth_headers(['auth_type' => 'raw', 'auth_header' => 'Bearer Authorization: Bearer <redacted>']) === ['Authorization' => 'Bearer <redacted>'], 'Raw field with doubled prefixes normalised');
assert_true(is_masked_secret_value('Bearer Authorization: Bearer ********'), 'Doubled-prefix mask recognised');

echo "All Batch 8A secret encryption & masking behavioral tests passed!\n";
