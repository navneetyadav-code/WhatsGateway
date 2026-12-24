import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { clampToolTimeoutMs, withToolTimeout } from '../worker/tools-engine.mjs';

test('clampToolTimeoutMs bounds user timeouts to 1-30s', () => {
  assert.equal(clampToolTimeoutMs(5000), 5000);
  assert.equal(clampToolTimeoutMs(1), 1000);
  assert.equal(clampToolTimeoutMs(999999), 30000);
  assert.equal(clampToolTimeoutMs(0), 15000);
  assert.equal(clampToolTimeoutMs('bogus', 5000), 5000);
  assert.equal(clampToolTimeoutMs(undefined, 10000), 10000);
});

test('withToolTimeout never runs unbounded on invalid timeout', async () => {
  const value = await withToolTimeout(Promise.resolve('ok'), 'bogus', 't');
  assert.equal(value, 'ok');
});

test('safeFetch has a default 15s abort signal', () => {
  const src = fs.readFileSync('worker/tools-engine.mjs', 'utf8');
  assert.ok(src.includes('signal: reqOptions.signal || AbortSignal.timeout(15000)'));
  assert.ok(!src.includes('executionConfig.timeout_ms ||'));
});

test('Google curl sites are bounded (15s total / 5s connect)', () => {
  for (const file of ['src/pages/google-auth.php', 'src/pages/google-contacts.php']) {
    const src = fs.readFileSync(file, 'utf8');
    assert.equal((src.match(/CURLOPT_TIMEOUT, 15/g) || []).length, 2, file);
    assert.equal((src.match(/CURLOPT_CONNECTTIMEOUT, 5/g) || []).length, 2, file);
  }
});
