import test from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

const ROOT = process.cwd();

function runPhp(code) {
  return spawnSync('php', [], { cwd: ROOT, input: code, encoding: 'utf8' });
}

test('Batch 2A: worker/server.mjs does not escalate external callers to admin in personal mode', () => {
  const serverSource = readFileSync(resolve(ROOT, 'worker/inbound-handler.mjs'), 'utf8');
  assert.doesNotMatch(
    serverSource,
    /if\s*\(\s*isAdminCaller\s*\|\|\s*isPersonalMode\s*\)/,
    'External callers in personal mode must not receive callerRole = admin'
  );
  assert.match(
    serverSource,
    /let callerRole = 'guest';\s*if\s*\(\s*isAdminCaller\s*\)\s*\{\s*callerRole = 'admin';/s,
    'callerRole = admin must be strictly gated by isAdminCaller'
  );
});

test('Batch 2A: session hardening flags enabled in src/bootstrap.php and health.php strips prod schema table list', () => {
  const bootstrapSource = readFileSync(resolve(ROOT, 'src/bootstrap.php'), 'utf8');
  const healthSource = readFileSync(resolve(ROOT, 'public/api/health.php'), 'utf8');

  assert.match(bootstrapSource, /ini_set\('session\.use_strict_mode',\s*'1'\)/);
  assert.match(bootstrapSource, /ini_set\('session\.use_only_cookies',\s*'1'\)/);
  assert.match(healthSource, /ApiHelper::sendSecurityHeaders\(\)/);
  assert.match(healthSource, /Cache-Control: no-store/);
  assert.match(healthSource, /\$exposedMissingTables\s*=\s*\$isProductionHttp\s*\?\s*\[\]\s*:\s*\$missingTables/);
});

test('Batch 2A: frontend callers pass X-CSRF-Token to memory and tools endpoints', () => {
  const memoryView = readFileSync(resolve(ROOT, 'src/pages/dashboard/memory.php'), 'utf8');
  const toolsJs = readFileSync(resolve(ROOT, 'public/assets/pages/tools.js'), 'utf8');

  assert.match(memoryView, /WGCore\.apiFetch\([^)]*save_memory/);
  assert.match(memoryView, /WGCore\.apiFetch\([^)]*delete_memory/);
  assert.match(memoryView, /WGCore\.apiFetch\([^)]*save_training/);
  assert.match(memoryView, /WGCore\.apiFetch\([^)]*delete_training/);

  const testToolBlocks = toolsJs.match(/fetch\(cfg\.urls\.testTool[\s\S]{0,260}/g) || [];
  assert.ok(testToolBlocks.length >= 2, 'Expected at least 2 fetch(cfg.urls.testTool) calls');
  for (const block of testToolBlocks) {
    assert.match(block, /X-CSRF-Token/, 'fetch(cfg.urls.testTool) must send X-CSRF-Token');
  }

  const aiGenBlocks = toolsJs.match(/fetch\(cfg\.urls\.aiGenerateTool[\s\S]{0,260}/g) || [];
  assert.ok(aiGenBlocks.length >= 1, 'Expected fetch(cfg.urls.aiGenerateTool) call');
  for (const block of aiGenBlocks) {
    assert.match(block, /X-CSRF-Token/, 'fetch(cfg.urls.aiGenerateTool) must send X-CSRF-Token');
  }
});

test('Batch 2A: endpoints enforce HTTP methods, security headers, and strict session CSRF', () => {
  for (const relPath of [
    'public/api/memory.php',
    'public/api/tools/ai-generate-tool.php',
    'public/api/tools/test-tool.php',
  ]) {
    const src = readFileSync(resolve(ROOT, relPath), 'utf8');
    assert.match(src, /ApiHelper::sendSecurityHeaders\(\)/, `${relPath} must send security headers`);
    assert.match(src, /'enforce_session_csrf'\s*=>\s*'strict'/, `${relPath} must enforce strict session CSRF`);
  }

  // Runtime check 1: Unauthenticated GET memory.php -> ok=false JSON
  const memUnauth = runPhp(`<?php
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET['action'] = 'list';
    require 'public/api/memory.php';
  `);
  const memJson = JSON.parse(memUnauth.stdout);
  assert.equal(memJson.ok, false);

  // Runtime check 2: GET to test-tool.php rejected (405 Method not allowed)
  const testToolGet = runPhp(`<?php
    $_SERVER['REQUEST_METHOD'] = 'GET';
    require 'public/api/tools/test-tool.php';
  `);
  const testToolJson = JSON.parse(testToolGet.stdout);
  assert.equal(testToolJson.ok, false);
  assert.match(testToolJson.error, /POST/i);

  // Runtime check 3: GET to ai-generate-tool.php rejected (405 Method not allowed)
  const aiGenGet = runPhp(`<?php
    $_SERVER['REQUEST_METHOD'] = 'GET';
    require 'public/api/tools/ai-generate-tool.php';
  `);
  const aiGenJson = JSON.parse(aiGenGet.stdout);
  assert.equal(aiGenJson.ok, false);
  assert.match(aiGenJson.error, /POST/i);

  // Runtime check 4: Strict CSRF rejects session POST even if X-Requested-With is spoofed
  const strictCsrf = runPhp(`<?php
    require 'src/bootstrap.php';
    $user = null;
    try {
      $user = Database::pdo()->query('SELECT id FROM users LIMIT 1')->fetch();
    } catch (Throwable) {
      echo json_encode(['skipped_no_db_user' => true]);
      exit(0);
    }
    if (!$user) {
      echo json_encode(['skipped_no_db_user' => true]);
      exit(0);
    }
    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['csrf_token'] = 'expected_csrf_secret_123';
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
    unset($_SERVER['HTTP_X_CSRF_TOKEN'], $_POST['csrf_token']);
    ApiHelper::authenticateSessionOrApiKey([
      'order' => 'session_first',
      'method' => 'POST',
      'enforce_session_csrf' => 'strict',
    ]);
    echo json_encode(['ok' => true]);
  `);
  const csrfJson = JSON.parse(strictCsrf.stdout);
  if (!csrfJson.skipped_no_db_user) {
    assert.equal(csrfJson.ok, false);
    assert.match(csrfJson.error, /CSRF/i);
  }
});
