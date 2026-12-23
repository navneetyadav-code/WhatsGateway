import test from 'node:test';
import assert from 'node:assert/strict';
import {
  encryptCredential,
  decryptCredential,
  decryptExecutionConfigSecrets,
  signWebhookPayload,
  executionConfigAuthHeaders
} from '../worker/crypto-helper.mjs';

test('decryptExecutionConfigSecrets decrypts encrypted auth headers and passes through non-sensitive/legacy values', () => {
  const encAuth = encryptCredential('Bearer live_token_abc');
  const encKey = encryptCredential('sk_live_xyz');

  const config = {
    method: 'POST',
    url: 'https://api.example.com/v1/items',
    headers: {
      'Content-Type': 'application/json',
      'Authorization': encAuth,
      'X-API-Key': encKey,
      'X-Legacy-Token': 'plain-legacy-token'
    }
  };

  const decrypted = decryptExecutionConfigSecrets(config);
  assert.equal(decrypted.headers['Content-Type'], 'application/json');
  assert.equal(decrypted.headers['Authorization'], 'Bearer live_token_abc');
  assert.equal(decrypted.headers['X-API-Key'], 'sk_live_xyz');
  assert.equal(decrypted.headers['X-Legacy-Token'], 'plain-legacy-token');
  // Original config must not be mutated
  assert.equal(config.headers['Authorization'], encAuth);
});

test('encrypted webhook secret decrypts to produce identical HMAC signature', () => {
  const plainSecret = 'whsec_test_signing_secret_123456';
  const encSecret = encryptCredential(plainSecret);
  assert.equal(encSecret.startsWith('enc:v1:'), true);

  const ts = 1700000000;
  const body = JSON.stringify({ event: 'message.sent', id: 1 });
  const sigPlain = signWebhookPayload(plainSecret, ts, body);
  const sigDecrypted = signWebhookPayload(decryptCredential(encSecret), ts, body);

  assert.equal(sigDecrypted, sigPlain);
});

test('executionConfigAuthHeaders builds headers for each auth type and never sends masks', () => {
  assert.deepEqual(executionConfigAuthHeaders({ auth_type: 'bearer', auth_token: 'tok123' }), { Authorization: 'Bearer tok123' });
  assert.deepEqual(executionConfigAuthHeaders({ auth_type: 'bearer', auth_token: 'Bearer tok123' }), { Authorization: 'Bearer tok123' });
  assert.deepEqual(executionConfigAuthHeaders({ auth_type: 'x_api_key', auth_token: 'key123' }), { 'X-API-Key': 'key123' });
  assert.deepEqual(executionConfigAuthHeaders({ auth_type: 'raw', auth_header: 'Authorization: Bearer raw123' }), { Authorization: 'Bearer raw123' });
  assert.deepEqual(executionConfigAuthHeaders({ auth_type: 'raw', auth_header: 'Bearer raw123' }), { Authorization: 'Bearer raw123' });
  assert.deepEqual(executionConfigAuthHeaders({ bearer_token: 'tok999' }), { Authorization: 'Bearer tok999' });
  assert.deepEqual(executionConfigAuthHeaders({ api_key: 'key999' }), { 'X-API-Key': 'key999' });
  assert.deepEqual(executionConfigAuthHeaders({ auth_type: 'none', auth_token: 'tok123' }), {});
  assert.deepEqual(executionConfigAuthHeaders({ auth_type: 'bearer', auth_token: '********' }), {});
  assert.deepEqual(executionConfigAuthHeaders({ headers: { Authorization: 'Bearer in-headers' } }), {});
});

test('malformed stored auth headers are normalised at execution and masks never sent', () => {
  // "Authorization: Bearer …" stored as the Authorization value (raw entry)
  const malformed = decryptExecutionConfigSecrets({
    headers: { Authorization: encryptCredential('Authorization: Bearer wa_live_abc123') }
  });
  assert.equal(malformed.headers['Authorization'], 'Bearer wa_live_abc123');
  assert.equal(malformed.headers['X-API-Key'], undefined);
  // Legacy plaintext malformed value repairs too
  const legacy = decryptExecutionConfigSecrets({
    headers: { Authorization: 'Authorization: Bearer wa_live_legacy1' }
  });
  assert.equal(legacy.headers['Authorization'], 'Bearer wa_live_legacy1');
  // Bare WhatsGateway key under Authorization routes to X-API-Key
  const bare = decryptExecutionConfigSecrets({ headers: { Authorization: 'wa_live_barekey123' } });
  assert.equal(bare.headers['X-API-Key'], 'wa_live_barekey123');
  assert.equal(bare.headers['Authorization'], undefined);
  // Explicit fields with pasted header line / prefixed masks
  assert.deepEqual(
    executionConfigAuthHeaders({ auth_type: 'bearer', auth_token: 'Authorization: Bearer tok456' }),
    { Authorization: 'Bearer tok456' }
  );
  assert.deepEqual(
    executionConfigAuthHeaders({ auth_type: 'x_api_key', auth_token: 'X-API-Key: key456' }),
    { 'X-API-Key': 'key456' }
  );
  assert.deepEqual(executionConfigAuthHeaders({ auth_type: 'bearer', auth_token: 'Bearer ********' }), {});
  assert.deepEqual(executionConfigAuthHeaders({ auth_type: 'bearer', auth_token: 'Authorization: Bearer ********' }), {});
});

test('doubled Bearer/header-name prefixes collapse to a single Bearer (live 190 regression)', () => {
  // Whole header line pasted into the Bearer field; UI prepends "Bearer ",
  // stored value is "Bearer Authorization: Bearer wa_live_…".
  const live = decryptExecutionConfigSecrets({
    headers: { Authorization: encryptCredential('Bearer Authorization: Bearer wa_live_live123') }
  });
  assert.equal(live.headers['Authorization'], 'Bearer wa_live_live123');
  const doubleBearer = decryptExecutionConfigSecrets({
    headers: { Authorization: 'Bearer Bearer wa_live_double1' }
  });
  assert.equal(doubleBearer.headers['Authorization'], 'Bearer wa_live_double1');
  assert.deepEqual(
    executionConfigAuthHeaders({ auth_type: 'bearer', auth_token: 'Bearer Authorization: Bearer tok789' }),
    { Authorization: 'Bearer tok789' }
  );
  assert.deepEqual(
    executionConfigAuthHeaders({ auth_type: 'raw', auth_header: 'Bearer Authorization: Bearer tok789' }),
    { Authorization: 'Bearer tok789' }
  );
  assert.deepEqual(
    executionConfigAuthHeaders({ auth_type: 'bearer', auth_token: 'Bearer Authorization: Bearer ********' }),
    {}
  );
});
