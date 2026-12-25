import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { transcribeAudio, normalizeVoiceConfig, resolveProviderTarget } from '../worker/voice-transcriber.mjs';

// Execution-risk hardening: install paths must not execute remote or
// dependency lifecycle code, and the local-CLI STT adapter must never
// let tenant-configured values become command-line flags.

test('install paths have no curl|bash and disable npm lifecycle scripts', () => {
  const dockerfile = readFileSync(new URL('../Dockerfile', import.meta.url), 'utf8');
  const ci = readFileSync(new URL('../.github/workflows/ci.yml', import.meta.url), 'utf8');
  const cloudpanel = readFileSync(new URL('../scripts/setup-cloudpanel.sh', import.meta.url), 'utf8');
  for (const [name, text] of [['Dockerfile', dockerfile], ['setup-cloudpanel.sh', cloudpanel]]) {
    assert.doesNotMatch(text, /curl[^|\n]*\|\s*(sudo\s+)?(bash|sh)\b/, `${name} must not pipe curl into a shell`);
    assert.match(text, /signed-by=\/etc\/apt\/keyrings\/nodesource\.gpg/, `${name} must use the signed NodeSource repo`);
  }
  assert.match(dockerfile, /npm ci --omit=dev --ignore-scripts/);
  const npmrc = readFileSync(new URL('../worker/.npmrc', import.meta.url), 'utf8');
  assert.ok(/npm ci --ignore-scripts/.test(ci) || /ignore-scripts=true/.test(npmrc), 'CI install must disable lifecycle scripts');
  assert.match(cloudpanel, /npm ci --omit=dev --ignore-scripts/);
});

test('local_cli binary comes only from operator env, never tenant config', () => {
  const cfg = normalizeVoiceConfig({ enabled: true, provider: 'local_cli', model: 'whisper-test' });
  const noEnv = resolveProviderTarget(cfg, {}, {});
  assert.equal(noEnv.ok, false);
  assert.equal(noEnv.code, 'CONFIG_MISSING');
  const withEnv = resolveProviderTarget(cfg, {}, { VOICE_STT_CLI_BIN: '/bin/echo' });
  assert.equal(withEnv.ok, true);
  assert.equal(withEnv.binaryPath, '/bin/echo');
});

test('local_cli flag injection via model/language is dropped, not executed', async () => {
  // /bin/echo prints its argv; injected flags would show up in the text.
  const result = await transcribeAudio({
    buffer: Buffer.from('synthetic-audio'),
    mimetype: 'audio/ogg',
    voiceConfig: { enabled: true, provider: 'local_cli', model: '--evil-flag', language: 'en;rm' },
    aiSettings: {},
    env: { VOICE_STT_CLI_BIN: '/bin/echo' },
  });
  assert.equal(result.ok, true);
  assert.doesNotMatch(result.text, /evil-flag/);
  assert.doesNotMatch(result.text, /rm/);
  assert.match(result.text, /--no-timestamps/);
});
