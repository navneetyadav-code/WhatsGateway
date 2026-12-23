import test from 'node:test';
import assert from 'node:assert/strict';
import { callCustomApi } from '../worker/llm-dispatcher.mjs';
import { transcribeAudio, normalizeVoiceConfig, resolveProviderTarget } from '../worker/voice-transcriber.mjs';

test('callCustomApi blocks cloud metadata, loopback, mapped IPv6, and non-HTTPS endpoints before fetch', async () => {
  let fetchCalled = false;
  const spyFetch = async () => {
    fetchCalled = true;
    throw new Error('fetch should not be called');
  };

  const blockedEndpoints = [
    'http://169.254.169.254/latest/meta-data',
    'https://169.254.169.254/v1',
    'https://127.0.0.1:8080/v1',
    'https://[::ffff:127.0.0.1]/v1',
    'http://8.8.8.8/v1'
  ];

  for (const endpoint of blockedEndpoints) {
    await assert.rejects(
      () => callCustomApi('secret-key', 'gpt-4o', endpoint, 'sys', 'hi', 0.4, 200, [], null, spyFetch),
      (err) => err instanceof Error && /https|private|reserved|localhost|invalid/i.test(err.message),
      `Expected ${endpoint} to be blocked`
    );
  }

  assert.equal(fetchCalled, false, 'fetchImpl must never be invoked for blocked endpoints');
});

test('callCustomApi rejects 3xx redirects so credentials are never forwarded', async () => {
  let seenRedirectMode = null;
  const redirectFetch = async (_url, opts) => {
    seenRedirectMode = opts.redirect;
    return {
      ok: false,
      status: 302,
      headers: new Headers({ location: 'https://169.254.169.254/latest/meta-data' }),
      text: async () => ''
    };
  };

  await assert.rejects(
    () => callCustomApi('secret-key', 'gpt-4o', 'https://8.8.8.8/v1', 'sys', 'hi', 0.4, 200, [], null, redirectFetch),
    /redirects are not allowed/i
  );
  assert.equal(seenRedirectMode, 'manual');
});

test('local_http STT restricts loopback to operator-configured VOICE_STT_LOCAL_ENDPOINT host and port', async () => {
  let fetchCalls = 0;
  const okFetch = async () => {
    fetchCalls++;
    return {
      ok: true,
      status: 200,
      text: async () => JSON.stringify({ text: 'hello world' })
    };
  };

  // Missing operator env -> CONFIG_MISSING
  const missingEnv = await transcribeAudio({
    buffer: Buffer.from('audio'),
    mimetype: 'audio/ogg',
    voiceConfig: {
      enabled: true,
      provider: 'local_http',
      endpoint: 'http://127.0.0.1:3306/'
    },
    aiSettings: {},
    env: {},
    fetchImpl: okFetch
  });
  assert.equal(missingEnv.ok, false);
  assert.equal(missingEnv.code, 'CONFIG_MISSING');

  // Tenant attempts different loopback port -> SSRF_BLOCKED
  const wrongPort = await transcribeAudio({
    buffer: Buffer.from('audio'),
    mimetype: 'audio/ogg',
    voiceConfig: {
      enabled: true,
      provider: 'local_http',
      endpoint: 'http://127.0.0.1:3306/steal'
    },
    aiSettings: {},
    env: { VOICE_STT_LOCAL_ENDPOINT: 'http://127.0.0.1:8081/v1/audio/transcriptions' },
    fetchImpl: okFetch
  });
  assert.equal(wrongPort.ok, false);
  assert.equal(wrongPort.code, 'SSRF_BLOCKED');
  assert.equal(fetchCalls, 0);

  // Matching operator host/port -> allowed
  const matching = await transcribeAudio({
    buffer: Buffer.from('audio'),
    mimetype: 'audio/ogg',
    voiceConfig: {
      enabled: true,
      provider: 'local_http',
      endpoint: 'http://127.0.0.1:8081/v1/audio/transcriptions'
    },
    aiSettings: {},
    env: { VOICE_STT_LOCAL_ENDPOINT: 'http://127.0.0.1:8081/v1/audio/transcriptions' },
    fetchImpl: okFetch
  });
  assert.equal(matching.ok, true);
  assert.equal(matching.text, 'hello world');
  assert.equal(fetchCalls, 1);
});

test('Groq STT defaults to whisper-large-v3 with generic prompt; user model overrides', async () => {
  // Default model comes from config defaults, user setting overrides it.
  const defTarget = resolveProviderTarget(normalizeVoiceConfig({ enabled: true, provider: 'groq', model: '' }), { groq_api_key: 'k' }, {});
  assert.equal(defTarget.model, 'whisper-large-v3');
  const overTarget = resolveProviderTarget(normalizeVoiceConfig({ enabled: true, provider: 'groq', model: 'custom-model-x' }), { groq_api_key: 'k' }, {});
  assert.equal(overTarget.model, 'custom-model-x');

  // Multipart request carries the generic prompt and no forced language.
  let seenBody = null;
  const captureFetch = async (_url, opts) => {
    seenBody = opts.body;
    return { ok: true, status: 200, text: async () => JSON.stringify({ text: 'ok' }) };
  };
  const res = await transcribeAudio({
    buffer: Buffer.from('audio'), mimetype: 'audio/ogg',
    voiceConfig: { enabled: true, provider: 'local_http', model: 'whisper-large-v3', language: '', endpoint: 'http://127.0.0.1:8081/v1/audio/transcriptions' },
    aiSettings: {}, env: { VOICE_STT_LOCAL_ENDPOINT: 'http://127.0.0.1:8081/v1/audio/transcriptions' },
    fetchImpl: captureFetch
  });
  assert.equal(res.ok, true);
  assert.equal(seenBody.get('model'), 'whisper-large-v3');
  assert.equal(seenBody.get('language'), null, 'empty language stays auto-detect');
  const prompt = seenBody.get('prompt');
  assert.match(prompt, /transcribe the speech accurately/i);
  assert.doesNotMatch(prompt, /reminder/i, 'prompt stays generic, no domain words');
});
