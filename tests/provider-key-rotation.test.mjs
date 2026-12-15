import test from 'node:test';
import assert from 'node:assert/strict';
import { dispatchLlmCascade } from '../worker/llm-dispatcher.mjs';
import {
  KeyCooldownTracker,
  buildOrderedProviderKeys,
} from '../worker/provider-keys.mjs';

function makeJsonResponse(status, body, headers = {}) {
  return {
    ok: status >= 200 && status < 300,
    status,
    headers: {
      get(name) {
        const lower = String(name).toLowerCase();
        for (const [k, v] of Object.entries(headers)) {
          if (k.toLowerCase() === lower) return String(v);
        }
        return null;
      },
    },
    async text() {
      return typeof body === 'string' ? body : JSON.stringify(body);
    },
    async json() {
      return typeof body === 'string' ? JSON.parse(body) : body;
    },
  };
}

test('1. 3 Groq keys: key1 429 -> key2 succeeds, reply delivered, and last_used_at updated', async () => {
  const dbUpdates = [];
  const mockDb = {
    async execute(sql, params) {
      dbUpdates.push({ sql: String(sql), params });
      return [{ affectedRows: 1 }];
    },
  };

  const keysUsed = [];
  const fakeFetch = async (_url, opts) => {
    const auth = opts?.headers?.Authorization || '';
    const key = auth.replace(/^Bearer\s+/i, '');
    keysUsed.push(key);
    if (key === 'fake-groq-1') {
      return makeJsonResponse(429, { error: { message: 'Rate limit exceeded (TPD)' } }, { 'Retry-After': '120' });
    }
    return makeJsonResponse(200, {
      choices: [{ message: { content: 'Reply from Groq key 2' } }],
    });
  };

  const provider_keys = buildOrderedProviderKeys({
    rows: [
      { id: 101, provider: 'groq', label: 'Groq 1', api_key: 'fake-groq-1', priority: 1 },
      { id: 102, provider: 'groq', label: 'Groq 2', api_key: 'fake-groq-2', priority: 2 },
      { id: 103, provider: 'groq', label: 'Groq 3', api_key: 'fake-groq-3', priority: 3 },
    ],
    decryptFn: (v) => v,
  });

  const tracker = new KeyCooldownTracker();
  const reply = await dispatchLlmCascade(
    { provider_priority: 'groq', provider_keys },
    'System prompt',
    'Hello',
    [],
    { db: mockDb, fetchImpl: fakeFetch, keyCooldownTracker: tracker }
  );

  assert.equal(reply, 'Reply from Groq key 2');
  assert.deepEqual(keysUsed, ['fake-groq-1', 'fake-groq-2']);
  assert.equal(tracker.isCooledDown(provider_keys.groq[0]), true);
  assert.equal(tracker.isCooledDown(provider_keys.groq[1]), false);
  assert.equal(
    dbUpdates.some((u) => u.params[0] === 'quota_exceeded' && u.params[2] === 101),
    true
  );
  assert.equal(
    dbUpdates.some((u) => u.sql.includes("status = 'active'") && u.params[0] === 102),
    true
  );
});

test('2. All Groq keys 429 -> Gemini key1 503 -> Gemini key2 succeeds', async () => {
  const calls = [];
  const fakeFetch = async (url, opts) => {
    if (url.includes('api.groq.com')) {
      const key = (opts?.headers?.Authorization || '').replace(/^Bearer\s+/i, '');
      calls.push(key);
      return makeJsonResponse(429, { error: { message: 'Too many requests' } });
    }
    const keyMatch = url.match(/key=([^&]+)/);
    const gemKey = keyMatch ? keyMatch[1] : '';
    calls.push(gemKey);
    if (gemKey === 'fake-gem-1') {
      return makeJsonResponse(503, { error: { message: 'High demand' } });
    }
    return makeJsonResponse(200, {
      candidates: [{ content: { parts: [{ text: 'Reply from Gemini key 2' }] } }],
    });
  };

  const provider_keys = buildOrderedProviderKeys({
    rows: [
      { id: 1, provider: 'groq', label: 'Groq 1', api_key: 'fake-groq-a', priority: 1 },
      { id: 2, provider: 'groq', label: 'Groq 2', api_key: 'fake-groq-b', priority: 2 },
      { id: 3, provider: 'groq', label: 'Groq 3', api_key: 'fake-groq-c', priority: 3 },
      { id: 4, provider: 'gemini', label: 'Gemini 1', api_key: 'fake-gem-1', priority: 4 },
      { id: 5, provider: 'gemini', label: 'Gemini 2', api_key: 'fake-gem-2', priority: 5 },
    ],
    decryptFn: (v) => v,
  });

  const tracker = new KeyCooldownTracker();
  const reply = await dispatchLlmCascade(
    { provider_priority: 'groq', provider_keys, gemini_model: 'gemini-3.5-flash' },
    'System',
    'Hi',
    [],
    { fetchImpl: fakeFetch, keyCooldownTracker: tracker }
  );

  assert.equal(reply, 'Reply from Gemini key 2');
  assert.deepEqual(calls, ['fake-groq-a', 'fake-groq-b', 'fake-groq-c', 'fake-gem-1', 'fake-gem-2']);
});

test('3. All keys across all providers fail -> throws error (for single fallback reply)', async () => {
  const fakeFetch = async () => makeJsonResponse(429, { error: { message: 'Quota exceeded' } });
  const provider_keys = buildOrderedProviderKeys({
    rows: [
      { id: 1, provider: 'groq', api_key: 'fake-g1', priority: 1 },
      { id: 2, provider: 'gemini', api_key: 'fake-m1', priority: 2 },
    ],
    decryptFn: (v) => v,
  });

  await assert.rejects(
    () =>
      dispatchLlmCascade(
        { provider_priority: 'groq', provider_keys, gemini_model: 'gemini-3.5-flash' },
        'System',
        'Hi',
        [],
        { fetchImpl: fakeFetch, keyCooldownTracker: new KeyCooldownTracker() }
      ),
    /429|Quota/
  );
});

test('4. HTTP 400 request/schema error does NOT burn remaining keys of the same provider', async () => {
  const keysTried = [];
  const fakeFetch = async (url, opts) => {
    if (url.includes('api.groq.com')) {
      keysTried.push((opts?.headers?.Authorization || '').replace(/^Bearer\s+/i, ''));
      return makeJsonResponse(400, { error: { message: 'tool-call validation failed' } });
    }
    keysTried.push('gemini');
    return makeJsonResponse(200, {
      candidates: [{ content: { parts: [{ text: 'Fallback provider ok' }] } }],
    });
  };

  const provider_keys = buildOrderedProviderKeys({
    rows: [
      { id: 1, provider: 'groq', api_key: 'fake-groq-1', priority: 1 },
      { id: 2, provider: 'groq', api_key: 'fake-groq-2', priority: 2 },
      { id: 3, provider: 'groq', api_key: 'fake-groq-3', priority: 3 },
      { id: 4, provider: 'gemini', api_key: 'fake-gem-1', priority: 4 },
    ],
    decryptFn: (v) => v,
  });

  const reply = await dispatchLlmCascade(
    { provider_priority: 'groq', provider_keys, gemini_model: 'gemini-3.5-flash' },
    'System',
    'Hi',
    [],
    { fetchImpl: fakeFetch, keyCooldownTracker: new KeyCooldownTracker() }
  );

  assert.equal(reply, 'Fallback provider ok');
  assert.deepEqual(keysTried, ['fake-groq-1', 'gemini']);
});

test('5. Legacy ai_agent_settings key is last-resort and does NOT shadow ai_provider_keys', () => {
  const lists = buildOrderedProviderKeys({
    rows: [
      { id: 10, provider: 'groq', label: 'Key 1', api_key: 'db-key-1', priority: 1 },
      { id: 11, provider: 'groq', label: 'Key 2', api_key: 'db-key-2', priority: 2 },
    ],
    aiSettings: { groq_api_key: 'legacy-key' },
    decryptFn: (v) => v,
  });

  assert.deepEqual(
    lists.groq.map((k) => k.apiKey),
    ['db-key-1', 'db-key-2', 'legacy-key']
  );
  assert.equal(lists.groq[0].source, 'ai_provider_keys');
  assert.equal(lists.groq[2].source, 'legacy');
});

test('6. Cooldown skips exhausted key on the next message immediately', async () => {
  const callsMsg1 = [];
  const callsMsg2 = [];
  const tracker = new KeyCooldownTracker();

  const provider_keys = buildOrderedProviderKeys({
    rows: [
      { id: 1, provider: 'groq', api_key: 'fake-groq-1', priority: 1 },
      { id: 2, provider: 'groq', api_key: 'fake-groq-2', priority: 2 },
    ],
    decryptFn: (v) => v,
  });

  // Message 1: key1 hits 429, key2 succeeds
  await dispatchLlmCascade(
    { provider_priority: 'groq', provider_keys },
    'System',
    'Msg 1',
    [],
    {
      keyCooldownTracker: tracker,
      fetchImpl: async (_u, opts) => {
        const k = (opts?.headers?.Authorization || '').replace(/^Bearer\s+/i, '');
        callsMsg1.push(k);
        if (k === 'fake-groq-1') return makeJsonResponse(429, { error: { message: 'Rate limit' } });
        return makeJsonResponse(200, { choices: [{ message: { content: 'OK 1' } }] });
      },
    }
  );

  // Message 2: key1 is skipped completely because it is in cooldown
  const reply2 = await dispatchLlmCascade(
    { provider_priority: 'groq', provider_keys },
    'System',
    'Msg 2',
    [],
    {
      keyCooldownTracker: tracker,
      fetchImpl: async (_u, opts) => {
        const k = (opts?.headers?.Authorization || '').replace(/^Bearer\s+/i, '');
        callsMsg2.push(k);
        return makeJsonResponse(200, { choices: [{ message: { content: 'OK 2' } }] });
      },
    }
  );

  assert.deepEqual(callsMsg1, ['fake-groq-1', 'fake-groq-2']);
  assert.deepEqual(callsMsg2, ['fake-groq-2']);
  assert.equal(reply2, 'OK 2');
});
