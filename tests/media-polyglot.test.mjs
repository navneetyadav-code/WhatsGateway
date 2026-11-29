/**
 * Regression tests for F-SEC-04 — stored XSS via polyglot media
 * (HTML/SVG content stored under an image extension, served inline).
 *
 * Belongs at: tests/media-polyglot.test.mjs
 * Run:        node --test tests/media-polyglot.test.mjs
 *             (from the repo root; set WG_REPO to run it from elsewhere)
 *
 * PHP cannot run on this VM, so these are static source assertions over
 * public/media.php and src/lib/Support.php. The live behaviour (upload an
 * HTML file named x.jpg, then GET media.php and confirm
 * Content-Type: application/octet-stream + attachment + CSP: sandbox) must
 * additionally be exercised on a machine with PHP.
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
      if (existsSync(join(c, 'public/media.php'))) return c;
    } catch { /* try next */ }
  }
  throw new Error('repo root not found; set WG_REPO to the repo checkout');
}

const root = repoRoot();
const media = readFileSync(join(root, 'public/media.php'), 'utf8');
const support = readFileSync(join(root, 'src/lib/Support.php'), 'utf8');

test('F-SEC-04: media.php serves the allowlisted MIME for the extension, not finfo alone', () => {
  assert.match(media, /expectedMime/, 'must derive the served MIME from the stored extension');
  assert.match(media, /realMime !== \$expectedMime/, 'must compare finfo MIME against the expected MIME');
  assert.match(media, /application\/octet-stream/, 'mismatch must fall back to application/octet-stream');
  assert.ok(!media.includes("header('Content-Type: ' . $mimeType);") || media.includes('$mimeType = $expectedMime'),
    'Content-Type must come from the allowlisted MIME, not raw finfo output');
});

test('F-SEC-04: media.php sandboxes the response and forces download on mismatch', () => {
  assert.match(media, /Content-Security-Policy: sandbox/, 'must send CSP: sandbox');
  assert.match(media, /\$disposition = 'attachment'/, 'mismatch must force attachment disposition');
});

test('F-SEC-04: upload denylist rejects active content MIMEs', () => {
  const fn = support.slice(
    support.indexOf('function save_uploaded_media'),
    support.indexOf('function finalize_temp_media_file'),
  );
  for (const mime of ['text/html', 'application/xhtml+xml', 'image/svg+xml', 'text/javascript', 'application/javascript']) {
    assert.ok(fn.includes(`'${mime}'`), `save_uploaded_media denylist missing ${mime}`);
  }
});

test('F-SEC-04: finalize_temp_media_file rejects active content before the extension fallback', () => {
  const fn = support.slice(support.indexOf('function finalize_temp_media_file'));
  const rejectPos = fn.indexOf('$activeContentMimes');
  const fallbackPos = fn.indexOf('if (!$matchedExt && $fallbackPathOrName)');
  assert.ok(rejectPos > 0, 'must define the active-content MIME list');
  assert.ok(fallbackPos > 0, 'must still have the extension fallback');
  assert.ok(rejectPos < fallbackPos, 'active-content rejection must run BEFORE the filename-extension fallback');
});
