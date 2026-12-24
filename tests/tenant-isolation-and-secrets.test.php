<?php

declare(strict_types=1);

function assert_true(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

echo "Running tenant isolation & credential-exposure tests...\n";

$root = dirname(__DIR__);

// 1. Dashboard data & view must not embed decrypted AI keys or SMTP passwords in HTML
$dataSrc = (string) file_get_contents($root . '/src/data/dashboard/ai-credentials.data.php');
$viewSrc = (string) file_get_contents($root . '/src/pages/dashboard/ai-credentials.php');

assert_true(str_contains($dataSrc, "\$k['api_key'] = ''"), 'ai-credentials.data.php must clear api_key before passing to view');
assert_true(str_contains($dataSrc, "\$s['password'] = ''"), 'ai-credentials.data.php must clear SMTP password before passing to view');
assert_true(!str_contains($viewSrc, 'copyKeyText('), 'ai-credentials.php must not embed plaintext keys in copyKeyText()');
assert_true(str_contains($viewSrc, 'revealAndCopyKey('), 'ai-credentials.php must use revealAndCopyKey()');

// 2. reveal.php enforces POST, session+CSRF, and current-password re-auth
$revealSrc = (string) file_get_contents($root . '/public/api/credentials/reveal.php');
assert_true(str_contains($revealSrc, "ApiHelper::requireMethod('POST'"), 'reveal.php must require POST');
assert_true(str_contains($revealSrc, 'ApiHelper::requireSession('), 'reveal.php must enforce session');
assert_true(str_contains($revealSrc, 'verify_api_csrf()'), 'reveal.php must enforce CSRF');
assert_true(str_contains($revealSrc, 'verify_user_current_password('), 'reveal.php must verify current password');
assert_true(str_contains($revealSrc, 'login_lockout_seconds('), 'reveal.php must check lockout before verifying');
assert_true(str_contains($revealSrc, 'record_failed_login('), 'reveal.php must record failed verification attempts');
assert_true(str_contains($revealSrc, 'totp_verify('), 'reveal.php must enforce TOTP on passwordless 2FA accounts');
assert_true(str_contains($revealSrc, 'Cache-Control: no-store'), 'reveal.php must emit Cache-Control: no-store');

// 3. Test endpoints block redirecting saved credentials to attacker-supplied host/endpoint
$testSmtpSrc = (string) file_get_contents($root . '/public/api/credentials/test-smtp.php');
$testAiSrc = (string) file_get_contents($root . '/public/api/credentials/test-ai-key.php');
assert_true(str_contains($testSmtpSrc, 'Cannot override host, port, or username when testing a saved SMTP password'), 'test-smtp.php must block host/port/username override on saved password');
assert_true(str_contains($testAiSrc, 'Cannot override provider or endpoint when testing a saved API key'), 'test-ai-key.php must block endpoint/provider override on saved key');

// 4. Customer Support removal: escalation endpoints/pages are gone, and the
//    surviving chat APIs stay tenant-scoped.
assert_true(!file_exists($root . '/public/api/chat/escalations.php'), 'escalations.php endpoint must be deleted');
assert_true(!file_exists($root . '/public/api/chat/switch-mode.php'), 'switch-mode.php endpoint must be deleted');
$convSrc = (string) file_get_contents($root . '/public/api/chat/conversations.php');
assert_true(str_contains($convSrc, 'WHERE user_id = ?'), 'conversations.php must scope to the authenticated user');
assert_true(!str_contains($convSrc, 'chat_escalations'), 'conversations.php must not query chat_escalations');
$toggleSrc = (string) file_get_contents($root . '/public/api/chat/toggle-bot.php');
assert_true(!str_contains($toggleSrc, 'chat_escalations'), 'toggle-bot.php must not query chat_escalations');

echo "All tenant isolation & credential-exposure tests passed!\n";
