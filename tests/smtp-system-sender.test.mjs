/**
 * Regression tests for F-SEC-02 — system SMTP sender must never transmit
 * credentials or mail in plaintext.
 *
 * Belongs at: tests/smtp-system-sender.test.mjs
 * Run:        node --test tests/smtp-system-sender.test.mjs
 *             (from the repo root; set WG_REPO to run it from elsewhere)
 *
 * PHP cannot run on this VM, so these are static source assertions over
 * src/lib/Support.php::send_smtp_email(). The live behaviour (port 465
 * implicit TLS, STARTTLS fail-closed on 587/25) must additionally be
 * exercised against a real SMTP sink on a machine with PHP.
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
const support = readFileSync(join(root, 'src/lib/Support.php'), 'utf8');
const fn = support.slice(
  support.indexOf('function send_smtp_email'),
  support.indexOf('function get_allowed_media_types'),
);
assert.ok(fn.length > 500, 'send_smtp_email() body not found');

test('F-SEC-02: port 465 uses implicit TLS with a verified peer context', () => {
  assert.match(fn, /ssl:\/\//, 'must open an ssl:// connection for port 465');
  assert.match(fn, /stream_socket_client/, 'must use stream_socket_client for the TLS connection');
  assert.match(fn, /verify_peer['"]\s*=>\s*true/, 'TLS context must verify the peer');
  assert.match(fn, /verify_peer_name['"]\s*=>\s*true/, 'TLS context must verify the peer name');
  assert.match(fn, /allow_self_signed['"]\s*=>\s*false/, 'TLS context must not allow self-signed certificates');
});

test('F-SEC-02: STARTTLS is required on every non-465 port, not just 587', () => {
  assert.ok(!fn.includes('if ($port === 587)'), 'STARTTLS must not be conditioned on port 587 only');
  assert.match(fn, /STARTTLS/, 'must attempt STARTTLS');
  assert.match(fn, /if \(!str_starts_with\(\$tls, '220'\)\)/, 'must fail closed when the server refuses STARTTLS');
  assert.match(fn, /stream_socket_enable_crypto/, 'must upgrade the socket with stream_socket_enable_crypto');
});

test('F-SEC-02: AUTH LOGIN only happens after the TLS decision', () => {
  const tlsPos = Math.max(fn.indexOf('stream_socket_enable_crypto'), fn.indexOf('ssl://'));
  const authPos = fn.indexOf('AUTH LOGIN');
  assert.ok(tlsPos > 0 && authPos > 0, 'both TLS upgrade and AUTH LOGIN must exist');
  assert.ok(authPos > tlsPos, 'AUTH LOGIN must come after the TLS upgrade');
});
