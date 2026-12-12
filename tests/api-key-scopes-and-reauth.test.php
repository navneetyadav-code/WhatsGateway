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

echo "All behavioral API key & re-auth tests passed!\n";
