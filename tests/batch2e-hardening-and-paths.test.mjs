import test from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

const ROOT = process.cwd();

test('Fix #23: whatsapp_session_dir resolves WA_SESSION_DIR cleanly with no hardcoded C:/xampp paths', () => {
  const authSrc = readFileSync(resolve(ROOT, 'public/api/chat/_auth.php'), 'utf8');
  const sessionSrc = readFileSync(resolve(ROOT, 'public/session.php'), 'utf8');
  const entrypointSrc = readFileSync(resolve(ROOT, 'docker/entrypoint.sh'), 'utf8');

  assert.doesNotMatch(authSrc, /C:\/xampp/i);
  assert.match(authSrc, /whatsapp_session_dir\(\$userId\)/);
  assert.match(sessionSrc, /whatsapp_session_dir\(\$userId\)/);
  assert.match(entrypointSrc, /WA_SESSION_DIR/);

  const proc = spawnSync(
    'php',
    ['-r', "putenv('WA_SESSION_DIR=/tmp/wa-custom-sessions'); require 'src/bootstrap.php'; echo whatsapp_session_dir(7);"],
    { cwd: ROOT, encoding: 'utf8' }
  );
  assert.equal(proc.status, 0, proc.stderr);
  assert.equal(proc.stdout.trim(), '/tmp/wa-custom-sessions/user_7');
});

test('Fix #24: public/api/chat/send.php stores signed media_secure_url instead of raw path', () => {
  const chatSendSrc = readFileSync(resolve(ROOT, 'public/api/chat/send.php'), 'utf8');
  assert.doesNotMatch(chatSendSrc, /\$attachment\['url'\]\s*\?\?\s*\$attachment\['path'\]/);
  assert.match(chatSendSrc, /media_secure_url\(\(string\)\s*\$attachment\['path'\],\s*\$userId\)/);
});

test('Fix #25: SMTP fails closed when STARTTLS is rejected and worker sets requireTLS on non-465', () => {
  const testSmtpSrc = readFileSync(resolve(ROOT, 'public/api/credentials/test-smtp.php'), 'utf8');
  const emailConnectorSrc = readFileSync(resolve(ROOT, 'worker/email-connector.mjs'), 'utf8');

  assert.match(testSmtpSrc, /STARTTLS rejected by .*Refusing to authenticate without TLS/);
  assert.match(emailConnectorSrc, /requireTLS:\s*port\s*!==\s*465/);
});

test('Fix #27: generate_media_signature refuses placeholder WORKER_TOKEN and verify returns false', () => {
  const proc = spawnSync(
    'php',
    ['-r', "require 'src/bootstrap.php'; try { generate_media_signature('media_test.jpg', 1, time() + 60); echo 'SIGNED'; } catch (RuntimeException $e) { echo verify_media_signature('media_test.jpg', 1, time() + 60, 'deadbeef') ? 'VERIFIED' : 'FAIL_CLOSED'; }"],
    {
      cwd: ROOT,
      encoding: 'utf8',
      env: { ...process.env, WORKER_TOKEN: 'change-this-worker-token-before-production', APP_KEY: '', SYSTEM_API_SECRET: '' }
    }
  );
  assert.equal(proc.status, 0, proc.stderr);
  assert.equal(proc.stdout.trim(), 'FAIL_CLOSED');
});

test('Fix #28 & #29: customer role uses exact match and media ownership escapes LIKE wildcards', () => {
  const serverSrc = [
    'worker/server.mjs', 'worker/inbound-handler.mjs', 'worker/inbound-context.mjs'
  ].map((f) => readFileSync(resolve(ROOT, f), 'utf8')).join('\n');
  const mediaSrc = readFileSync(resolve(ROOT, 'public/media.php'), 'utf8');

  assert.doesNotMatch(serverSrc, /phone\s*=\s*\?\s*OR\s*phone\s*LIKE\s*\?/);
  assert.match(serverSrc, /RIGHT\(normalized_phone,\s*10\)\s*=\s*\?/);
  assert.match(mediaSrc, /str_replace\(\['!',\s*'%',\s*'_'\]/);
  assert.match(mediaSrc, /LIKE\s*\?\s*ESCAPE\s*'!'/);
});
