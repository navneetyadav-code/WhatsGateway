import test from 'node:test';
import assert from 'node:assert/strict';
import { buildOrderedProviderKeys } from '../worker/provider-keys.mjs';

/**
 * Batch 2 Security Audit & Verification Suite (Node.js)
 *
 * Validates remediation of:
 * - SEC-10: Restriction of Shared Server AI Key Quota in Multi-Tenant Environments (worker/server.mjs)
 */

test('SEC-10: buildOrderedProviderKeys strictly gates environment AI keys behind canUseGlobalAiFallback', () => {
  const envKeys = {
    GEMINI_API_KEY: 'env-gem',
    GROQ_API_KEY: 'env-groq',
    CUSTOM_API_KEY: 'env-custom',
  };
  const blocked = buildOrderedProviderKeys({ rows: [], aiSettings: {}, envKeys, canUseGlobalAiFallback: false });
  assert.equal(blocked.gemini.length, 0);
  assert.equal(blocked.groq.length, 0);
  assert.equal(blocked.custom.length, 0);

  const allowed = buildOrderedProviderKeys({ rows: [], aiSettings: {}, envKeys, canUseGlobalAiFallback: true });
  assert.equal(allowed.gemini[0].apiKey, 'env-gem');
  assert.equal(allowed.groq[0].apiKey, 'env-groq');
  assert.equal(allowed.custom[0].apiKey, 'env-custom');
});

test('SEC-10: AI global key fallback resolution unit tests', () => {
  function resolveFallbackKeys({ userId, userSettings, env }) {
    const aiSettings = { ...userSettings };
    const canUseGlobalAiFallback = env.ALLOW_GLOBAL_AI_FALLBACK === 'true' || Number(userId) === 1;

    if (canUseGlobalAiFallback && !aiSettings.gemini_api_key && env.GEMINI_API_KEY) {
      aiSettings.gemini_api_key = env.GEMINI_API_KEY;
    }
    if (canUseGlobalAiFallback && !aiSettings.groq_api_key && env.GROQ_API_KEY) {
      aiSettings.groq_api_key = env.GROQ_API_KEY;
    }
    if (canUseGlobalAiFallback && !aiSettings.openrouter_api_key && env.OPENROUTER_API_KEY) {
      aiSettings.openrouter_api_key = env.OPENROUTER_API_KEY;
    }

    return aiSettings;
  }

  const hostEnv = {
    GEMINI_API_KEY: 'host-secret-gemini-key',
    GROQ_API_KEY: 'host-secret-groq-key',
    OPENROUTER_API_KEY: 'host-secret-openrouter-key'
  };

  // 1. Instance owner / Admin (userId === 1): Has access to host fallback keys when no personal key is configured
  const adminResolved = resolveFallbackKeys({
    userId: 1,
    userSettings: {},
    env: { ...hostEnv }
  });
  assert.equal(adminResolved.gemini_api_key, 'host-secret-gemini-key');
  assert.equal(adminResolved.groq_api_key, 'host-secret-groq-key');
  assert.equal(adminResolved.openrouter_api_key, 'host-secret-openrouter-key');

  // 2. Non-admin Tenant (userId === 2): MUST NOT get host keys by default (quota theft prevention)
  const tenantResolved = resolveFallbackKeys({
    userId: 2,
    userSettings: {},
    env: { ...hostEnv }
  });
  assert.equal(tenantResolved.gemini_api_key, undefined, 'Tenant must not receive host GEMINI_API_KEY');
  assert.equal(tenantResolved.groq_api_key, undefined, 'Tenant must not receive host GROQ_API_KEY');
  assert.equal(tenantResolved.openrouter_api_key, undefined, 'Tenant must not receive host OPENROUTER_API_KEY');

  // 3. Non-admin Tenant with their own configured key: Keeps their own key
  const tenantWithOwnKey = resolveFallbackKeys({
    userId: 5,
    userSettings: { gemini_api_key: 'tenant-own-key' },
    env: { ...hostEnv }
  });
  assert.equal(tenantWithOwnKey.gemini_api_key, 'tenant-own-key');
  assert.equal(tenantWithOwnKey.groq_api_key, undefined);

  // 4. Host explicitly opts into global sharing via ALLOW_GLOBAL_AI_FALLBACK=true (e.g. dedicated single-user deploy)
  const sharedResolved = resolveFallbackKeys({
    userId: 42,
    userSettings: {},
    env: { ...hostEnv, ALLOW_GLOBAL_AI_FALLBACK: 'true' }
  });
  assert.equal(sharedResolved.gemini_api_key, 'host-secret-gemini-key');
  assert.equal(sharedResolved.groq_api_key, 'host-secret-groq-key');
  assert.equal(sharedResolved.openrouter_api_key, 'host-secret-openrouter-key');
});
