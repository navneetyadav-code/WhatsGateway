<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/lib/Support.php';
require_once dirname(__DIR__) . '/src/lib/ApiCredentials.php';
require_once dirname(__DIR__) . '/src/lib/Security.php';

function assert_true(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

echo "Running behavioral API key & re-auth tests...\n";

// 1. Scope normalization & enforcement
assert_true(normalize_api_key_scopes(['*']) === '*', 'Wildcard scope normalizes to *');
assert_true(normalize_api_key_scopes(['send', 'READ', 'invalid_scope']) === 'send,read', 'Valid scopes preserved and unknown scopes stripped');
assert_true(normalize_api_key_scopes(['send', '*', 'chat']) === '*', 'Wildcard overrides narrower scopes');

$emptyScopesCaught = false;
try {
    normalize_api_key_scopes([]);
} catch (InvalidArgumentException) {
    $emptyScopesCaught = true;
}
assert_true($emptyScopesCaught, 'Empty scopes array throws InvalidArgumentException');

$bogusScopesCaught = false;
try {
    normalize_api_key_scopes(['bogus']);
} catch (InvalidArgumentException) {
    $bogusScopesCaught = true;
}
assert_true($bogusScopesCaught, 'Bogus-only scopes array throws InvalidArgumentException');

assert_true(api_key_has_scope(['scopes' => ''], 'tools') === false, 'Empty scopes string fails closed');

$sendOnlyKey = ['status' => 'active', 'scopes' => 'send', 'expires_at' => null, 'revoked_at' => null];
assert_true(api_key_has_scope($sendOnlyKey, 'send') === true, 'Send-only key allows send');
assert_true(api_key_has_scope($sendOnlyKey, 'read') === false, 'Send-only key denies read');
assert_true(api_key_has_scope($sendOnlyKey, 'chat') === false, 'Send-only key denies chat');
assert_true(api_key_has_scope($sendOnlyKey, 'memory') === false, 'Send-only key denies memory');
assert_true(api_key_has_scope($sendOnlyKey, 'tools') === false, 'Send-only key denies tools');
assert_true(api_key_has_scope($sendOnlyKey, 'contacts') === false, 'Send-only key denies contacts');
assert_true(api_key_has_scope($sendOnlyKey, 'groups') === false, 'Send-only key denies groups');

$legacyKey = ['status' => 'active', 'scopes' => '*', 'expires_at' => null, 'revoked_at' => null];
assert_true(api_key_has_scope($legacyKey, 'chat') === true, 'Legacy wildcard key allows chat');
assert_true(api_key_has_scope($legacyKey, 'tools') === true, 'Legacy wildcard key allows tools');

// 2. Revocation behavior
assert_true(api_key_is_revoked(['status' => 'active', 'revoked_at' => null]) === false, 'Active key is not revoked');
assert_true(api_key_is_revoked(['status' => 'disabled', 'revoked_at' => null]) === true, 'Disabled key is revoked');
assert_true(api_key_is_revoked(['status' => 'active', 'revoked_at' => '2026-01-01 00:00:00']) === true, 'Key with revoked_at timestamp is revoked');

// 3. Expiry validation & enforcement
assert_true(normalize_api_key_expiry(null) === null, 'Null expiry normalizes to null');
assert_true(normalize_api_key_expiry('') === null, 'Empty expiry normalizes to null');

$pastCaught = false;
try {
    normalize_api_key_expiry('2020-01-01 00:00:00');
} catch (InvalidArgumentException) {
    $pastCaught = true;
}
assert_true($pastCaught, 'Past expiry timestamp is rejected');

$futureNormalized = normalize_api_key_expiry('+2 days');
assert_true(is_string($futureNormalized) && $futureNormalized !== '', 'Future expiry normalizes to UTC datetime');

$now = time();
assert_true(api_key_is_expired(['expires_at' => null], $now) === false, 'Key with no expiry never expires');
assert_true(api_key_is_expired(['expires_at' => gmdate('Y-m-d H:i:s', $now - 60)], $now) === true, 'Past expires_at is expired');
assert_true(api_key_is_expired(['expires_at' => gmdate('Y-m-d H:i:s', $now + 3600)], $now) === false, 'Future expires_at is not expired');

// 4. Behavioral HTTP 403 subprocess check for require_api_scope()
$probePhp = <<<'PHP'
require 'src/lib/Support.php';
require 'src/lib/ApiCredentials.php';
require_api_scope(['status' => 'active', 'scopes' => 'send'], 'chat');
PHP;
$descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
$proc = proc_open([PHP_BINARY, '-r', $probePhp], $descriptors, $pipes, dirname(__DIR__));
assert_true(is_resource($proc), 'Failed to spawn scope-denial probe');
$stdout = stream_get_contents($pipes[1]);
fclose($pipes[1]);
fclose($pipes[2]);
proc_close($proc);
$decoded = json_decode((string) $stdout, true);
assert_true(is_array($decoded) && ($decoded['ok'] ?? true) === false, 'Scope denial returns ok=false JSON');
assert_true(str_contains((string) ($decoded['error'] ?? ''), 'chat'), 'Scope denial names missing scope');

// 5. Behavioral PDO-stub test for verify_user_current_password()
class StubStmt extends PDOStatement
{
    private array $row;
    public function __construct(array $row) { $this->row = $row; }
    public function execute(?array $params = null): bool { return true; }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed { return $this->row; }
}
class StubPdo extends PDO
{
    private array $row;
    public function __construct(array $row) { $this->row = $row; }
    public function prepare(string $query, array $options = []): PDOStatement|false { return new StubStmt($this->row); }
}

$hash = password_hash('CorrectHorseBatteryStaple!', PASSWORD_DEFAULT);
$pdoWithPass = new StubPdo(['password_hash' => $hash]);
$okCheck = verify_user_current_password(1, 'CorrectHorseBatteryStaple!', $pdoWithPass);
assert_true($okCheck['has_password'] === true && $okCheck['valid'] === true, 'Valid current password passes re-auth');

$badCheck = verify_user_current_password(1, 'wrong-password', $pdoWithPass);
assert_true($badCheck['has_password'] === true && $badCheck['valid'] === false, 'Wrong current password fails re-auth');

$emptyCheck = verify_user_current_password(1, '', $pdoWithPass);
assert_true($emptyCheck['has_password'] === true && $emptyCheck['valid'] === false, 'Empty current password fails re-auth');

$pdoNoPass = new StubPdo(['password_hash' => '']);
$noPassCheck = verify_user_current_password(1, '', $pdoNoPass);
assert_true($noPassCheck['has_password'] === false && $noPassCheck['valid'] === false, 'Google-only account reports has_password=false');

// 6. Per-key rotation against an in-memory database
$rotatePdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$rotatePdo->exec(
    'CREATE TABLE api_keys (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        name TEXT NOT NULL,
        key_hash TEXT NOT NULL,
        key_prefix TEXT NOT NULL,
        secret_hash TEXT,
        scopes TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT \'active\',
        expires_at TEXT,
        revoked_at TEXT,
        last_used_at TEXT
    )'
);
$insertKey = $rotatePdo->prepare(
    'INSERT INTO api_keys (user_id, name, key_hash, key_prefix, secret_hash, scopes, status, expires_at, revoked_at, last_used_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
);
$oldSecret = 'wa_live_' . str_repeat('a', 48);
$otherSecret = 'wa_live_' . str_repeat('b', 48);
$insertKey->execute([7, 'CRM key', hash('sha256', $oldSecret), substr($oldSecret, 0, 22), 'x', 'send,read', 'active', null, null, '2026-01-01 00:00:00']);
$rotateKeyId = (int) $rotatePdo->lastInsertId();
$insertKey->execute([7, 'Other key', hash('sha256', $otherSecret), substr($otherSecret, 0, 22), 'x', '*', 'active', null, null, null]);
$otherKeyId = (int) $rotatePdo->lastInsertId();
$insertKey->execute([7, 'Disabled key', hash('sha256', 'disabled-secret'), 'wa_live_disabled', 'x', 'send', 'disabled', null, null, null]);
$disabledKeyId = (int) $rotatePdo->lastInsertId();
$insertKey->execute([7, 'Expired key', hash('sha256', 'expired-secret'), 'wa_live_expired', 'x', 'send', 'active', gmdate('Y-m-d H:i:s', time() - 3600), null, null]);
$expiredKeyId = (int) $rotatePdo->lastInsertId();

assert_true(rotate_api_key(8, $rotateKeyId, $rotatePdo) === null, 'Another user cannot rotate the key');
assert_true(rotate_api_key(7, $disabledKeyId, $rotatePdo) === null, 'Disabled key cannot be rotated');
assert_true(rotate_api_key(7, $expiredKeyId, $rotatePdo) === null, 'Expired key cannot be rotated');
assert_true(rotate_api_key(7, 999999, $rotatePdo) === null, 'Missing key cannot be rotated');

$rotated = rotate_api_key(7, $rotateKeyId, $rotatePdo);
assert_true(is_array($rotated) && ($rotated['rotated'] ?? false) === true, 'Rotate returns rotated credentials');
assert_true($rotated['id'] === $rotateKeyId && $rotated['name'] === 'CRM key', 'Rotate keeps the same key row and name');
assert_true($rotated['scopes'] === 'send,read', 'Rotate preserves scopes');
assert_true($rotated['api_key'] !== $oldSecret && str_starts_with($rotated['api_key'], 'wa_live_'), 'Rotate issues a new secret');

$rotatedRow = $rotatePdo->query("SELECT * FROM api_keys WHERE id = {$rotateKeyId}")->fetch();
assert_true($rotatedRow['key_hash'] === hash('sha256', $rotated['api_key']), 'Stored hash matches the new secret');
assert_true($rotatedRow['key_hash'] !== hash('sha256', $oldSecret), 'Old secret hash is gone, so the old secret no longer authenticates');
assert_true($rotatedRow['key_prefix'] === substr($rotated['api_key'], 0, 22), 'Stored prefix matches the new secret');
assert_true($rotatedRow['last_used_at'] === null, 'Rotate clears last_used_at for the new secret');

$otherRow = $rotatePdo->query("SELECT * FROM api_keys WHERE id = {$otherKeyId}")->fetch();
assert_true($otherRow['key_hash'] === hash('sha256', $otherSecret), 'Rotating one key leaves other keys untouched');

// 7. Rotate route + Simple/Meta cURL example tabs are wired in the UI
$apiKeysPage = (string) file_get_contents(dirname(__DIR__) . '/src/pages/dashboard/api-keys.php');
$frontController = (string) file_get_contents(dirname(__DIR__) . '/public/index.php');
assert_true(str_contains($frontController, "'api-key-rotate'"), 'Rotate route exists');
assert_true(str_contains($apiKeysPage, 'openRotateKeyModal('), 'Each active key row offers Rotate');
assert_true(str_contains($apiKeysPage, "switchCurlExample('simple')") && str_contains($apiKeysPage, "switchCurlExample('meta')"), 'cURL example has Simple and Meta buttons');
assert_true(str_contains($apiKeysPage, 'id="curlTabSimple" role="tab" aria-selected="true"'), 'Simple cURL example is the default tab');
assert_true(str_contains($apiKeysPage, 'id="curlExampleMeta" class="curl-example-panel hidden'), 'Meta cURL example starts hidden behind its tab');
assert_true(str_contains($apiKeysPage, '"messaging_product": "whatsapp"'), 'Meta cURL example uses the Meta payload format');
assert_true(str_contains($apiKeysPage, "public_url('v21.0/1234567890/messages')"), 'Meta cURL example uses the Graph-style messages endpoint');

echo "All behavioral API key & re-auth tests passed!\n";
