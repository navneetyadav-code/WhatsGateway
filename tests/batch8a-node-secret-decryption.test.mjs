import test from 'node:test';
import assert from 'node:assert/strict';
import {
  encryptCredential,
  decryptCredential,
  decryptExecutionConfigSecrets,
  signWebhookPayload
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
