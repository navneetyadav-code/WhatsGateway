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

echo "All Batch 8A secret encryption & masking behavioral tests passed!\n";
