import test from 'node:test';
import assert from 'node:assert/strict';
import { encryptCredential } from '../worker/crypto-helper.mjs';
import { buildShortSummaryMessage, runDailyEmailDigest } from '../worker/email-digest.mjs';
import { evaluateEmailRulesForUser } from '../worker/email-rules.mjs';
import { getValidGoogleAccessToken, handleGmailApiAuthOrQuotaError } from '../worker/google-connector.mjs';

test('Flaw 26 & 30: stale digest job auto-unlocks and cache query enforces 60-minute TTL', async () => {
  const queries = [];
  const mockDb = {
    execute: async (sql) => {
      const q = String(sql).replace(/\s+/g, ' ').trim();
      queries.push(q);
      if (q.includes('FROM user_oauth_connectors')) {
        return [[{ status: 'connected', scopes: 'https://www.googleapis.com/auth/gmail.readonly', access_token_enc: encryptCredential('tok'), refresh_token_enc: encryptCredential('ref'), client_id_enc: encryptCredential('cid'), client_secret_enc: encryptCredential('csec'), token_expires_at: '2099-01-01 00:00:00' }]];
      }
      if (q.startsWith('SELECT id, status FROM ai_email_digest_jobs')) {
        return [[]]; // unlocked after stale auto-fail UPDATE
      }
      return [[]];
    },
  };

  await runDailyEmailDigest(mockDb, 1, {
    callerJid: '15550001111@s.whatsapp.net',
    fetchImpl: async () => ({ ok: true, status: 200, json: async () => ({ messages: [] }) }),
  });

  assert.ok(queries.some(q => q.includes("UPDATE ai_email_digest_jobs SET status = 'failed'") && q.includes('updated_at <=')));
  assert.ok(queries.some(q => q.includes('FROM ai_email_digest_cache') && q.includes('INTERVAL 60 MINUTE')));
});

test('Flaw 33: buildShortSummaryMessage does not over-merge distinct #numbers or subjects from same sender', () => {
  const out = buildShortSummaryMessage({
    items: [
      { id: '1', from: 'Vendor <v@example.com>', subject: 'Invoice #101', category: 'important', summary: 'Pay Invoice #101' },
      { id: '2', from: 'Vendor <v@example.com>', subject: 'Invoice #205', category: 'important', summary: 'Pay Invoice #205' },
    ],
    totalFetched: 2,
    promoSpamCount: 0,
    lang: 'en',
  });
  assert.match(out, /#101/);
  assert.match(out, /#205/);
  assert.doesNotMatch(out, /×2/);
});

test('Flaw 34: email rules retry failed actions, support multi-action, and request maxResults=50', async () => {
  let listUrl = '';
  let labelCalls = 0;
  let seenSql = '';
  const mockDb = {
    execute: async (sql) => {
      const q = String(sql).replace(/\s+/g, ' ').trim();
      if (q.includes('FROM user_oauth_connectors')) {
        return [[{ status: 'connected', scopes: 'https://www.googleapis.com/auth/gmail.readonly https://www.googleapis.com/auth/gmail.modify', access_token_enc: encryptCredential('tok'), refresh_token_enc: encryptCredential('ref'), client_id_enc: encryptCredential('cid'), client_secret_enc: encryptCredential('csec'), token_expires_at: '2099-01-01 00:00:00' }]];
      }
      if (q.includes('FROM ai_email_rules')) {
        return [[{ id: 9, name: 'Clean GitHub', condition_text: 'github', include_patterns: ['github.com'], exclude_patterns: [], action_type: 'mark_read,archive', action_value: null, is_active: 1 }]];
      }
      if (q.startsWith('SELECT rule_id, gmail_message_id FROM ai_email_rule_audit_log')) {
        seenSql = q;
        return [[]];
      }
      return [{ affectedRows: 1 }];
    },
  };

  const mockFetch = async (url) => {
    const s = String(url);
    if (s.includes('/messages?')) {
      listUrl = s;
      return { ok: true, status: 200, json: async () => ({ messages: [{ id: 'm1' }] }) };
    }
    if (s.includes('/messages/m1?')) {
      return { ok: true, status: 200, json: async () => ({ id: 'm1', snippet: 'PR', payload: { headers: [{ name: 'From', value: 'notifications@github.com' }, { name: 'Subject', value: 'PR #1' }] } }) };
    }
    if (s.includes('/modify')) {
      labelCalls += 1;
      return { ok: true, status: 200, json: async () => ({ id: 'm1' }) };
    }
    throw new Error(`Unexpected URL: ${s}`);
  };

  const res = await evaluateEmailRulesForUser(mockDb, 1, { fetchImpl: mockFetch, ownerRecipient: '15550001111@s.whatsapp.net' });
  assert.equal(res.success, true);
  assert.match(listUrl, /maxResults=50/);
  assert.match(seenSql, /status != 'failed'/);
  assert.equal(labelCalls, 2, 'Multi-action mark_read,archive must execute both label modifications');
});

test('Flaw 35: 403 rateLimitExceeded does not revoke connector and concurrent token refreshes share single flight', async () => {
  let revokeCalled = false;
  const mockDb = {
    execute: async (sql) => {
      const q = String(sql);
      if (q.includes("status = 'revoked'")) revokeCalled = true;
      if (q.includes('FROM user_oauth_connectors')) {
        return [[{
          status: 'connected',
          access_token_enc: encryptCredential('old'),
          refresh_token_enc: encryptCredential('ref'),
          client_id_enc: encryptCredential('cid'),
          client_secret_enc: encryptCredential('csec'),
          token_expires_at: '2020-01-01 00:00:00',
          connected_email: 'u@example.com',
        }]];
      }
      return [{ affectedRows: 1 }];
    },
  };

  const rateLimitResp = {
    status: 403,
    json: async () => ({ error: { errors: [{ reason: 'rateLimitExceeded' }] } }),
  };
  const err = await handleGmailApiAuthOrQuotaError(mockDb, 1, rateLimitResp, 'Gmail');
  assert.match(err.error, /rate limit/i);
  assert.equal(revokeCalled, false, '403 rateLimitExceeded must NOT mark connector revoked');

  let oauthCalls = 0;
  const mockFetch = async () => {
    oauthCalls += 1;
    await new Promise((r) => setTimeout(r, 25));
    return { ok: true, status: 200, json: async () => ({ access_token: 'fresh-tok', expires_in: 3600 }) };
  };
  const [a, b] = await Promise.all([
    getValidGoogleAccessToken(mockDb, 99, { fetchImpl: mockFetch }),
    getValidGoogleAccessToken(mockDb, 99, { fetchImpl: mockFetch }),
  ]);
  assert.equal(a.accessToken, 'fresh-tok');
  assert.equal(b.accessToken, 'fresh-tok');
  assert.equal(oauthCalls, 1, 'Concurrent token refreshes for same user must coalesce into 1 OAuth call');
});
