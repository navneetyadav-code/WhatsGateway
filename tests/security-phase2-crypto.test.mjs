import test from 'node:test';
import assert from 'node:assert/strict';

process.env.APP_ENV = 'production';
process.env.APP_KEY = 'phase2-new-key-0123456789abcdef0123456789';
const { encryptCredential, decryptCredentialStrict } = await import('../worker/crypto-helper.mjs');

test('APP_KEY_PREVIOUS decrypts pre-rotation values, new writes use new key', () => {
  const cipher = encryptCredential('synthetic-secret');
  // Rotate: a different current key, previous = the key that encrypted it.
  process.env.APP_KEY = 'phase2-rotated-key-0123456789abcdef01234';
  process.env.APP_KEY_PREVIOUS = 'phase2-new-key-0123456789abcdef0123456789';
  assert.equal(decryptCredentialStrict(cipher), 'synthetic-secret');
  // Without the previous key the old value must fail closed.
  delete process.env.APP_KEY_PREVIOUS;
  assert.throws(() => decryptCredentialStrict(cipher));
  // New writes under the rotated key decrypt without any previous key.
  const cipher2 = encryptCredential('synthetic-secret-2');
  assert.equal(decryptCredentialStrict(cipher2), 'synthetic-secret-2');
});
