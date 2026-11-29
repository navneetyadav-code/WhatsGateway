/**
 * Regression tests for F-SEC-09 (verify_api_csrf header bypasses removed),
 * F-SEC-10 (live-chat fallback escaper must escape quotes),
 * F-SEC-11 (HSTS header) and F-SEC-14 (live-chat must send the CSRF token).
 *
 * Belongs at: tests/csrf-guards.test.mjs
 * Run:        node --test tests/csrf-guards.test.mjs
 *             (from the repo root; set WG_REPO to run it from elsewhere)
 *
 * The live behaviour (log in, send a live-chat message, confirm it is
 * accepted; confirm a session POST without a token is 403) must
 * additionally be exercised in a browser against a running instance.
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
      if (existsSync(join(c, 'src/lib/Support.php'))) return c;
    } catch { /* try next */ }
  }
  throw new Error('repo root not found; set WG_REPO to the repo checkout');
}

const root = repoRoot();
const read = (p) => readFileSync(join(root, p), 'utf8');

test('F-SEC-09: verify_api_csrf has no header bypasses', () => {
  const support = read('src/lib/Support.php');
  const fn = support.slice(support.indexOf('function verify_api_csrf'), support.indexOf('function flash'));
  // Strip // comments: the patch's own explanation mentions the removed
  // bypasses by name, so assertions must target code, not comments.
  const code = fn.split('\n').filter((line) => !line.trim().startsWith('//')).join('\n');
  assert.ok(!code.includes('HTTP_X_API_KEY'), 'must not skip CSRF on any X-Api-Key header');
  assert.ok(!code.includes('HTTP_X_REQUESTED_WITH'), 'must not pass on X-Requested-With alone');
  assert.ok(!code.includes('XMLHttpRequest'), 'must not reference the XMLHttpRequest bypass');
  assert.ok(!code.includes('X-Requested-With header'), 'error message must not advertise the old bypass');
  assert.match(code, /hash_equals\(\$_SESSION\['csrf_token'\], \$token\)/, 'must still accept a valid session token');
});

test('F-SEC-14: every live-chat POST sends the CSRF token', () => {
  const liveChat = read('public/assets/live-chat.js');
  const posts = liveChat.match(/method: 'POST'/g) || [];
  assert.equal(posts.length, 5, 'live-chat.js must have exactly 5 POST fetches (toggle-bot, escalations x2, close, send)');
  const tokenHeaders = liveChat.match(/'X-CSRF-Token': csrfToken\(\)/g) || [];
  assert.equal(tokenHeaders.length, 5, 'all 5 POST fetches must send X-CSRF-Token');
  assert.match(liveChat, /function csrfToken\(\)/, 'must define a csrfToken() helper');
  assert.match(liveChat, /WGCore\.csrfToken\(\)/, 'csrfToken() must prefer WGCore.csrfToken() when available');
  assert.match(liveChat, /meta\[name="csrf-token"\]/, 'csrfToken() must fall back to the <meta name="csrf-token"> tag');
});

test('F-SEC-10: live-chat fallback escaper escapes all five characters', () => {
  const liveChat = read('public/assets/live-chat.js');
  const escaper = liveChat.slice(liveChat.indexOf('function escapeHtml'), liveChat.indexOf('// Helper: Canonical phone normalizer'));
  assert.ok(!escaper.includes('div.innerHTML'), 'fallback must not rely on div serialisation (it does not escape quotes)');
  for (const entity of ['&amp;', '&lt;', '&gt;', '&quot;', '&#039;']) {
    assert.ok(escaper.includes(entity), `fallback escaper must escape to ${entity}`);
  }
});

test('F-SEC-11: HSTS is sent when secure cookies are enabled', () => {
  const support = read('src/lib/Support.php');
  const fn = support.slice(support.indexOf('function send_http_security_headers'), support.indexOf('function json_response'));
  assert.match(fn, /Strict-Transport-Security: max-age=31536000; includeSubDomains/, 'must send HSTS with a 1-year max-age');
  assert.match(fn, /app_config\('app\.secure_cookies'\)/, 'HSTS must be gated on secure cookies (i.e. HTTPS deployments)');
});
