import test from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { readFileSync, existsSync } from 'node:fs';
import { resolve } from 'node:path';

const ROOT = process.cwd();

test('Batch 2C: PHP Crypto fails closed in production without strong key and succeeds with APP_KEY', () => {
  const prodFail = spawnSync(
    'php',
    ['-r', "require 'src/lib/Crypto.php'; echo encrypt_credential('secret');"],
    {
      cwd: ROOT,
      encoding: 'utf8',
      env: { ...process.env, APP_ENV: 'production', APP_KEY: '', SYSTEM_API_SECRET: '', WORKER_TOKEN: 'change-this-worker-token-before-production' }
    }
  );
  assert.notEqual(prodFail.status, 0, 'PHP Crypto must throw in production when no strong key is configured');
  assert.match(prodFail.stderr + prodFail.stdout, /APP_KEY/);

  const prodOk = spawnSync(
    'php',
    ['-r', "require 'src/lib/Crypto.php'; $e = encrypt_credential('my-secret'); echo decrypt_credential($e);"],
    {
      cwd: ROOT,
      encoding: 'utf8',
      env: { ...process.env, APP_ENV: 'production', APP_KEY: 'super-strong-production-app-key-32bytes!', SYSTEM_API_SECRET: '', WORKER_TOKEN: '' }
    }
  );
  assert.equal(prodOk.status, 0, prodOk.stderr);
  assert.equal(prodOk.stdout.trim(), 'my-secret');
});

test('Batch 2C: Node crypto-helper fails closed in production without strong key and succeeds with APP_KEY', () => {
  const nodeFail = spawnSync(
    'node',
    ['--input-type=module', '-e', "import { encryptCredential } from './worker/crypto-helper.mjs'; encryptCredential('secret');"],
    {
      cwd: ROOT,
      encoding: 'utf8',
      env: { ...process.env, APP_ENV: 'production', APP_KEY: '', SYSTEM_API_SECRET: '', WORKER_TOKEN: 'change-this-worker-token-before-production' }
    }
  );
  assert.notEqual(nodeFail.status, 0, 'Node crypto-helper must throw in production when no strong key is configured');
  assert.match(nodeFail.stderr + nodeFail.stdout, /APP_KEY/);

  const nodeOk = spawnSync(
    'node',
    ['--input-type=module', '-e', "import { encryptCredential, decryptCredential } from './worker/crypto-helper.mjs'; console.log(decryptCredential(encryptCredential('node-secret')));"],
    {
      cwd: ROOT,
      encoding: 'utf8',
      env: { ...process.env, APP_ENV: 'production', APP_KEY: 'super-strong-production-app-key-32bytes!', SYSTEM_API_SECRET: '', WORKER_TOKEN: '' }
    }
  );
  assert.equal(nodeOk.status, 0, nodeOk.stderr);
  assert.equal(nodeOk.stdout.trim(), 'node-secret');
});

test('Batch 2C: HTTP security headers emitted across HTML layouts and JSON responses', () => {
  const supportSrc = readFileSync(resolve(ROOT, 'src/lib/Support.php'), 'utf8');
  const apiHelperSrc = readFileSync(resolve(ROOT, 'src/lib/ApiHelper.php'), 'utf8');
  const indexSrc = readFileSync(resolve(ROOT, 'public/index.php'), 'utf8');
  const layoutSrc = readFileSync(resolve(ROOT, 'src/pages/layout.php'), 'utf8');

  assert.match(supportSrc, /function send_http_security_headers\(/);
  assert.match(supportSrc, /X-Content-Type-Options: nosniff/);
  assert.match(supportSrc, /Referrer-Policy: strict-origin-when-cross-origin/);
  assert.match(supportSrc, /Permissions-Policy:/);
  assert.match(supportSrc, /send_http_security_headers\(true\)/);
  assert.match(apiHelperSrc, /send_http_security_headers\(true\)/);
  assert.match(indexSrc, /send_http_security_headers\(false\)/);
  assert.match(layoutSrc, /send_http_security_headers\(false\)/);
});

test('Batch 2C: remaining frontend innerHTML and inline onclick XSS sinks are escaped', () => {
  const waStudioSrc = readFileSync(resolve(ROOT, 'public/assets/wa-studio.js'), 'utf8');
  const toolsJsSrc = readFileSync(resolve(ROOT, 'public/assets/pages/tools.js'), 'utf8');

  assert.doesNotMatch(waStudioSrc, /ICONS\.tag\s*\+\s*'<span>'\s*\+\s*p\b/);
  assert.match(waStudioSrc, /tagLabel\.textContent\s*=\s*String\(p\s*\?\?\s*''\)/);
  assert.match(toolsJsSrc, /\.map\(r\s*=>\s*escapeHtml\(r\)\)\.join\(', '\)/);
  assert.match(toolsJsSrc, /toggleImportItem\(\$\{escapeHtml\(JSON\.stringify\(String\(t\.tool_slug/);
  assert.match(toolsJsSrc, /handleSingleToolDelete\(\$\{Number\(tool\.id\)/);
  assert.equal(existsSync(resolve(ROOT, 'public/assets/live-chat.js')), false, 'live-chat.js must be deleted');
  assert.equal(existsSync(resolve(ROOT, 'public/assets/global-alerts.js')), false, 'global-alerts.js must be deleted');
});
