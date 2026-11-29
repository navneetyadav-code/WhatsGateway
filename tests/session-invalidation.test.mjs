/**
 * Regression tests for F-SEC-05 (password change must invalidate other
 * sessions), F-SEC-06 (set_password must not overwrite an existing
 * password) and F-SEC-08 (TOTP/backup-code login must be rate limited).
 *
 * Belongs at: tests/session-invalidation.test.mjs
 * Run:        node --test tests/session-invalidation.test.mjs
 *             (from the repo root; set WG_REPO to run it from elsewhere)
 *
 * PHP cannot run on this VM, so these are static source assertions. The
 * live flows (log in twice, reset the password, confirm the other session
 * is dead; set_password with an existing password; brute-force TOTP codes)
 * must additionally be exercised on a machine with PHP + MySQL.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';

function repoRoot() {
  const candidates = [
    process.env.WG_REPO,
    new URL('../', import.meta.url).pathname,
    '/home/hatch/workspace/work/wg-task02/',
  ];
  for (const c of candidates) {
    if (!c) continue;
    try {
      if (existsSync(join(c, 'src/lib/Auth.php'))) return c;
    } catch { /* try next */ }
  }
  throw new Error('repo root not found; set WG_REPO to the repo checkout');
}

const root = repoRoot();
const read = (p) => readFileSync(join(root, p), 'utf8');

test('F-SEC-05: sessions are bound to the password hash and checked on every request', () => {
  const auth = read('src/lib/Auth.php');
  assert.match(auth, /function password_fingerprint/, 'must define password_fingerprint()');
  assert.match(auth, /function bind_session_to_password/, 'must define bind_session_to_password()');
  const currentUser = auth.slice(auth.indexOf('function current_user'), auth.indexOf('function require_auth'));
  assert.match(currentUser, /pwd_fp/, 'current_user() must read the session fingerprint');
  assert.match(currentUser, /hash_equals/, 'fingerprint comparison must be timing-safe');
  assert.match(currentUser, /logout_user\(\)/, 'a mismatched fingerprint must destroy the session');
  assert.match(auth, /bind_session_to_password\(\$user\)/, 'attempt_login must bind the session');
  assert.match(auth, /bind_session_to_password\(\$stmt->fetch\(\)/, 'complete_2fa_login must bind the session');
});

test('F-SEC-05: Google sign-in binds the session too', () => {
  const google = read('src/pages/google-auth.php');
  assert.match(google, /bind_session_to_password\(\$user\)/, 'Google Case B sign-in must bind the session');
});

test('F-SEC-06: set_password refuses accounts that already have a password', () => {
  for (const file of ['src/pages/security.php', 'public/index.php']) {
    const src = read(file);
    const branch = src.slice(src.indexOf("if ($action === 'set_password')"));
    const guardPos = branch.indexOf("password_set");
    const updatePos = branch.indexOf('update_user_password');
    assert.ok(guardPos > 0, `${file}: set_password must check password_set`);
    assert.ok(updatePos > 0, `${file}: set_password must still call update_user_password`);
    assert.ok(guardPos < updatePos, `${file}: the password_set guard must run BEFORE update_user_password`);
  }
});

test('F-SEC-08: the 2FA login step enforces the account lockout', () => {
  const login = read('src/pages/login.php');
  const twoFa = login.slice(login.indexOf('if ($pending2faUserId)'), login.indexOf("} else {\n        $email = trim"));
  assert.match(twoFa, /login_lockout_seconds\(\$pendingEmail\)/, '2FA branch must check login_lockout_seconds');
  assert.match(twoFa, /record_failed_login\(\$pendingEmail\)/, 'failed 2FA attempts must be recorded');
  assert.match(twoFa, /clear_failed_logins\(\$pendingEmail\)/, 'a successful 2FA must clear recorded failures');
});
