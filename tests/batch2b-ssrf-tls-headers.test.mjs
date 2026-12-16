import test, { after, before } from 'node:test';
import assert from 'node:assert/strict';
import http from 'node:http';
import { spawnSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { assertSafeHostTarget } from '../worker/ssrf-validator.mjs';
import { UniversalToolsRegistry } from '../worker/tools-engine.mjs';

const ROOT = process.cwd();

function runPhp(code) {
  return spawnSync('php', [], { cwd: ROOT, input: code, encoding: 'utf8' });
}

test('Batch 2B: PHP assert_safe_smtp_target rejects internal/private hosts and invalid ports', () => {
  const phpRes = runPhp(`<?php
    require 'src/bootstrap.php';
    $bad = [
      ['127.0.0.1', 587],
      ['localhost', 25],
      ['169.254.169.254', 587],
      ['10.0.0.5', 465],
      ['192.168.1.10', 587],
      ['mail.internal', 587],
      ['1.1.1.1', 0],
      ['1.1.1.1', 70000],
      ["smtp.gmail.com\\r\\n", 587],
    ];
    foreach ($bad as [$h, $p]) {
      $blocked = false;
      try {
        assert_safe_smtp_target($h, $p);
      } catch (InvalidArgumentException $e) {
        $blocked = true;
      }
      if (!$blocked) {
        fwrite(STDERR, "Failed to block {$h}:{$p}\\n");
        exit(1);
      }
    }
    $ok = assert_safe_smtp_target('1.1.1.1', 587);
    if ($ok['primary_ip'] !== '1.1.1.1' || $ok['port'] !== 587) {
      fwrite(STDERR, "Valid public SMTP target rejected\\n");
      exit(1);
    }
    echo "SMTP_SSRF_OK";
  `);
  assert.equal(phpRes.status, 0, phpRes.stderr || phpRes.stdout);
  assert.equal(phpRes.stdout.trim(), 'SMTP_SSRF_OK');
});

test('Batch 2B: PHP sanitize_outbound_header blocks CRLF header injection and hop-by-hop headers', () => {
  const phpRes = runPhp(`<?php
    require 'src/bootstrap.php';
    $badHeaders = [
      ['X-Custom', "val\\r\\nX-Evil: 1"],
      ["X-Bad\\nName", 'ok'],
      ['Host', 'evil.example'],
      ['Content-Length', '0'],
      ['Transfer-Encoding', 'chunked'],
    ];
    foreach ($badHeaders as [$k, $v]) {
      $blocked = false;
      try {
        sanitize_outbound_header($k, $v);
      } catch (InvalidArgumentException $e) {
        $blocked = true;
      }
      if (!$blocked) {
        fwrite(STDERR, "Failed to block header {$k}\\n");
        exit(1);
      }
    }
    $clean = sanitize_outbound_header('X-Trace-Id', 'abc-123');
    if ($clean !== 'X-Trace-Id: abc-123') {
      exit(1);
    }
    echo "HEADER_SANITIZE_OK";
  `);
  assert.equal(phpRes.status, 0, phpRes.stderr || phpRes.stdout);
  assert.equal(phpRes.stdout.trim(), 'HEADER_SANITIZE_OK');
});

test('Batch 2B: strict TLS verification enforced with zero insecure fallbacks', () => {
  const testSmtpPhp = readFileSync(resolve(ROOT, 'public/api/credentials/test-smtp.php'), 'utf8');
  const saveSmtpPhp = readFileSync(resolve(ROOT, 'public/api/credentials/save-smtp.php'), 'utf8');
  const toolsEngineMjs = readFileSync(resolve(ROOT, 'worker/tools-engine.mjs'), 'utf8');
  const emailConnectorMjs = readFileSync(resolve(ROOT, 'worker/email-connector.mjs'), 'utf8');

  assert.match(testSmtpPhp, /'verify_peer'\s*=>\s*true/);
  assert.match(testSmtpPhp, /'verify_peer_name'\s*=>\s*true/);
  assert.match(testSmtpPhp, /'allow_self_signed'\s*=>\s*false/);
  assert.doesNotMatch(testSmtpPhp, /allow_self_signed'\s*=>\s*true/);
  assert.match(testSmtpPhp, /assert_safe_smtp_target\(/);
  assert.match(saveSmtpPhp, /assert_safe_smtp_target\(/);

  assert.doesNotMatch(emailConnectorMjs, /rejectUnauthorized:\s*false/);
  assert.match(emailConnectorMjs, /rejectUnauthorized:\s*true/);
  assert.match(toolsEngineMjs, /redirect:\s*'manual'/);
});

test('Batch 2B: Node assertSafeHostTarget rejects private/metadata IPs even when loopback allowed', async () => {
  await assert.rejects(() => assertSafeHostTarget('169.254.169.254', { allowLoopback: true }));
  await assert.rejects(() => assertSafeHostTarget('10.0.0.1', { allowLoopback: true }));
  await assert.rejects(() => assertSafeHostTarget('127.0.0.1', { allowLoopback: false }));
  await assertSafeHostTarget('1.1.1.1', { allowLoopback: false });
});

test('Batch 2B: worker safeFetch blocks HTTP redirect to cloud metadata SSRF target', async () => {
  let server;
  let port;

  await new Promise((res) => {
    server = http.createServer((req, resHttp) => {
      resHttp.writeHead(302, { Location: 'http://169.254.169.254/latest/meta-data/' });
      resHttp.end();
    });
    server.listen(0, '127.0.0.1', () => {
      port = server.address().port;
      res();
    });
  });

  try {
    const tools = [{
      tool_slug: 'redirect_probe',
      agent_mode: 'personal',
      display_name: 'Redirect Probe',
      category: 'rest_api',
      rbac_roles: ['admin'],
      requires_confirmation: false,
      execution_config: {
        method: 'GET',
        url: `http://127.0.0.1:${port}/redir`,
        __allow_test_mock: true
      }
    }];

    const result = await UniversalToolsRegistry.executeTool(
      'redirect_probe',
      {},
      tools,
      { callerRole: 'admin', userId: 1, callerPhone: '910000000000', agentMode: 'personal' }
    );
    assert.equal(result.success, false);
    assert.match(result.error, /private or reserved IP|API request failed/i);
  } finally {
    if (server) {
      await new Promise((res) => server.close(res));
    }
  }
});
