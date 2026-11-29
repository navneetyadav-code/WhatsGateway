/**
 * Regression tests for F-SEC-07 — forgot-password OTP request limits must
 * actually bound requests, an attacker's re-request must not invalidate the
 * victim's code, and the cooldown response must not leak account existence.
 *
 * Belongs at: tests/forgot-password-otp.test.mjs
 * Run:        node --test tests/forgot-password-otp.test.mjs
 *             (from the repo root; set WG_REPO to run it from elsewhere)
 *
 * PHP cannot run on this VM, so these are static source assertions over
 * src/pages/forgot-password.php. The live flow (request OTP, request again
 * as an attacker, confirm the first code still verifies; request for an
 * unknown email vs a cooled-down email and compare responses) must
 * additionally be exercised on a machine with PHP + MySQL.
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
      if (existsSync(join(c, 'src/pages/forgot-password.php'))) return c;
    } catch { /* try next */ }
  }
  throw new Error('repo root not found; set WG_REPO to the repo checkout');
}

const root = repoRoot();
const src = readFileSync(join(root, 'src/pages/forgot-password.php'), 'utf8');

test('F-SEC-07: request_otp no longer deletes previous OTP rows before INSERT', () => {
  const request = src.slice(src.indexOf("if ($action === 'request_otp')"), src.indexOf("if ($action === 'verify_otp')"));
  assert.ok(!request.includes('Purge previous active tokens'), 'the delete-before-insert must be gone');
  assert.ok(!request.includes('DELETE FROM password_resets'), 'request_otp must not delete OTP rows');
  assert.match(request, /INSERT INTO password_resets/, 'request_otp must still insert the new OTP');
  assert.match(request, /SELECT COUNT\(\*\) FROM password_resets WHERE email = \? AND expires_at > NOW\(\) - INTERVAL 15 MINUTE/,
    'the 5-per-15-min count query must still exist (it is now reachable)');
});

test('F-SEC-07: cooldown returns a uniform success instead of 429', () => {
  const request = src.slice(src.indexOf("if ($action === 'request_otp')"), src.indexOf("if ($action === 'verify_otp')"));
  const cooldown = request.slice(request.indexOf('$activeCooldown'), request.indexOf('// 2. Rate Limit'));
  assert.match(cooldown, /json_response\(\['ok' => true, 'cooldown' => \$waitLeft\]\)/,
    'cooldown must answer ok:true with a cooldown, not 429');
  assert.ok(!cooldown.includes('], 429)'), 'cooldown branch must not return a 429 status');
});

test('F-SEC-07: verify_otp accepts any unexpired code, not just the latest', () => {
  const verify = src.slice(src.indexOf("if ($action === 'verify_otp')"));
  assert.match(verify, /SELECT \* FROM password_resets WHERE email = \? AND expires_at > NOW\(\) ORDER BY expires_at DESC/,
    'verify must fetch all unexpired rows');
  assert.ok(!verify.includes('ORDER BY expires_at DESC LIMIT 1'), 'verify must not take only the latest row');
  assert.match(verify, /foreach \(\$resets as \$candidate\)/, 'verify must check each candidate row');
});

test('F-SEC-07: successful reset still clears all OTP rows for the email', () => {
  const verify = src.slice(src.indexOf("if ($action === 'verify_otp')"));
  const deletes = (verify.match(/DELETE FROM password_resets WHERE email = \?/g) || []).length;
  assert.equal(deletes, 2, 'verify should delete rows on success and after too many failed attempts — and nowhere else');
});
