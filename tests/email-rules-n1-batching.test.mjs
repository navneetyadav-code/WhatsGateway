import test from 'node:test';
import assert from 'node:assert/strict';
import { encryptCredential } from '../worker/crypto-helper.mjs';
import {
  GOOGLE_GMAIL_MODIFY_SCOPE,
  GOOGLE_GMAIL_READONLY_SCOPE,
  GOOGLE_GMAIL_SEND_SCOPE,
} from '../worker/google-connector.mjs';
import {
  evaluateEmailRulesForUser,
  loadUserAiSettingsForRules,
  loadUserAiSettingsForRulesBatch,
  pollEmailRulesForAllUsers,
} from '../worker/email-rules.mjs';

// Fake db implementing the real SQL semantics the batched code relies on:
// audit-log unique key (user_id, rule_id, gmail_message_id) with its ON DUPLICATE KEY
// behaviours, user-scoped IN-list seen preload excluding 'failed', multi-row
// skipped inserts, aggregated matched_count increments, and IN-list
// settings/provider-key loads. Every query is recorded for count assertions.
function createBatchingMockDb({ rules = [], auditRows = [], settings = {}, providerKeys = [], pollUsers = null, modifyScope = true } = {}) {
  const state = {
    rules: rules.map((r) => ({ ...r })),
    audit: new Map(auditRows.map((a) => [`${a.user_id}:${a.rule_id}:${a.gmail_message_id}`, { ...a }])),
    settings,
    providerKeys,
    queries: [],
  };
  const inSizes = (q) => [...q.matchAll(/IN \(([^)]*)\)/g)].map((m) => (m[1].match(/\?/g) || []).length);

  return {
    state,
    queriesMatching(substr) {
      return state.queries.filter((entry) => entry.sql.includes(substr));
    },
    async execute(sql, params = []) {
      const q = String(sql).replace(/\s+/g, ' ').trim();
      state.queries.push({ sql: q, params: [...params] });

      if (q.includes('FROM user_oauth_connectors')) {
        return [[{
          user_id: params[0],
          provider: 'google',
          client_id_enc: encryptCredential('cid'),
          client_secret_enc: encryptCredential('csec'),
          access_token_enc: encryptCredential('ya29.valid'),
          refresh_token_enc: encryptCredential('1//ref'),
          token_expires_at: new Date(Date.now() + 3600_000).toISOString().slice(0, 19).replace('T', ' '),
          scopes: modifyScope
            ? `${GOOGLE_GMAIL_READONLY_SCOPE} ${GOOGLE_GMAIL_SEND_SCOPE} ${GOOGLE_GMAIL_MODIFY_SCOPE}`
            : GOOGLE_GMAIL_READONLY_SCOPE,
          connected_email: 'owner@example.com',
          status: 'connected',
        }]];
      }
      if (q.startsWith('SELECT DISTINCT r.user_id')) {
        return [(pollUsers || []).map((u) => ({ user_id: u, recipient_jid: '15550001111@s.whatsapp.net' }))];
      }
      if (q.startsWith('SELECT id, name, condition_text')) {
        return [state.rules.filter((r) => r.user_id === params[0])];
      }
      if (q.includes('FROM ai_email_rule_audit_log') && q.startsWith('SELECT')) {
        const [nRules, nMsgs] = inSizes(q);
        const ruleIds = new Set(params.slice(1, 1 + nRules).map(String));
        const msgIds = new Set(params.slice(1 + nRules, 1 + nRules + nMsgs).map(String));
        return [[...state.audit.values()].filter((a) =>
          a.user_id === params[0] && ruleIds.has(String(a.rule_id)) &&
          msgIds.has(String(a.gmail_message_id)) && a.status !== 'failed'
          && !(a.status === 'processing' && a.claimed_at_ms < Date.now() - 10 * 60 * 1000))
          .map((a) => ({ rule_id: a.rule_id, gmail_message_id: a.gmail_message_id }))];
      }
      if (q.startsWith('INSERT INTO ai_email_rule_audit_log') && q.includes("'processing'")) {
        // Claim-before-act: fresh insert or reclaim of failed/stale
        // processing wins; a live claim or final row blocks (0 rows).
        const [userId, ruleId, msgId, sender, subject, actionType, claimToken] = params;
        const key = `${userId}:${ruleId}:${msgId}`;
        const existing = state.audit.get(key);
        const stale = existing?.status === 'processing'
          && existing.claimed_at_ms < Date.now() - 10 * 60 * 1000;
        if (existing && existing.status !== 'failed' && !stale) {
          return [{ affectedRows: 0 }];
        }
        state.audit.set(key, {
          user_id: userId, rule_id: ruleId, gmail_message_id: msgId, sender, subject,
          action_type: actionType, status: 'processing', detail: 'claimed',
          claim_token: claimToken, claimed_at_ms: Date.now(),
        });
        return [{ affectedRows: existing ? 2 : 1 }];
      }
      if (q.startsWith('UPDATE ai_email_rule_audit_log')) {
        const [status, detail, userId, ruleId, msgId, claimToken] = params;
        const row = state.audit.get(`${userId}:${ruleId}:${msgId}`);
        if (!row || row.status !== 'processing' || row.claim_token !== claimToken) {
          return [{ affectedRows: 0 }];
        }
        row.status = status; row.detail = detail; row.claim_token = null;
        return [{ affectedRows: 1 }];
      }
      if (q.startsWith('INSERT INTO ai_email_rule_audit_log')) {
        const skippedLiteral = q.includes("'skipped'");
        const failedLiteral = q.includes("'failed'");
        // skipped: status+detail literals (6 params/row); failed: status
        // literal (7 params); applied/drafted/notified: all params (8).
        const perRow = skippedLiteral ? 6 : failedLiteral ? 7 : 8;
        for (let i = 0; i + perRow <= params.length; i += perRow) {
          const rowParams = params.slice(i, i + perRow);
          const [userId, ruleId, msgId, sender, subject, actionType] = rowParams;
          const status = skippedLiteral ? 'skipped' : failedLiteral ? 'failed' : rowParams[6];
          const detail = skippedLiteral ? 'no_match' : failedLiteral ? rowParams[6] : rowParams[7];
          const key = `${userId}:${ruleId}:${msgId}`;
          const existing = state.audit.get(key);
          if (existing) {
            if (!skippedLiteral) { existing.status = status; existing.detail = detail; }
            continue;
          }
          state.audit.set(key, {
            user_id: userId, rule_id: ruleId, gmail_message_id: msgId, sender, subject,
            action_type: actionType,
            status,
            detail,
          });
        }
        return [{ affectedRows: 1 }];
      }
      if (q.startsWith('UPDATE ai_email_rules SET matched_count = matched_count +')) {
        const [inc, id, userId] = params;
        const r = state.rules.find((x) => x.id === Number(id) && x.user_id === userId);
        if (r) r.matched_count += inc;
        return [{ affectedRows: r ? 1 : 0 }];
      }
      if (q.startsWith('INSERT IGNORE INTO ai_email_rule_eval_state')
        || q.startsWith('INSERT INTO ai_email_rule_eval_state')
        || q.startsWith('UPDATE ai_email_rule_eval_state')) {
        return [{ affectedRows: 1 }];
      }
      if (q.startsWith('SELECT recipient_jid FROM ai_email_rule_eval_state')) return [[]];
      if (q.includes('FROM ai_agent_settings')) {
        const ids = q.includes(' IN (') ? params : [params[0]];
        return [ids.filter((u) => state.settings[u]).map((u) => ({ user_id: u, ...state.settings[u] }))];
      }
      if (q.includes('FROM ai_provider_keys')) {
        const ids = q.includes(' IN (') ? params : [params[0]];
        return [state.providerKeys
          .filter((k) => ids.includes(k.user_id) && k.is_active === 1)
          .sort((a, b) => a.priority - b.priority || a.id - b.id)];
      }
      if (q.startsWith('INSERT INTO message_queue')) return [{ insertId: 1 }];
      throw new Error(`Unhandled mock SQL: ${q}`);
    },
  };
}

function makeRule(id, userId, pattern, actionType = 'notify_owner') {
  return {
    id, user_id: userId, name: `Rule ${id}`, condition_text: 'x',
    include_patterns: JSON.stringify(pattern ? [pattern] : []),
    exclude_patterns: JSON.stringify([]),
    action_type: actionType, action_value: null, is_active: 1, matched_count: 0,
  };
}

function gmailFetch(ids, from = 'someone@example.com') {
  return async (url) => {
    const s = String(url);
    if (s.includes('/messages?')) {
      return { ok: true, status: 200, json: async () => ({ messages: ids.map((id) => ({ id })) }) };
    }
    const m = s.match(/\/messages\/([^/?]+)\?/);
    if (m) {
      return {
        ok: true, status: 200,
        json: async () => ({
          id: m[1], snippet: 'hello',
          payload: { headers: [{ name: 'From', value: from }, { name: 'Subject', value: `Subject ${m[1]}` }] },
        }),
      };
    }
    if (s.includes('/modify')) return { ok: true, status: 200, json: async () => ({}) };
    throw new Error(`Unexpected URL: ${s}`);
  };
}

const OWNER = '15550001111@s.whatsapp.net';

test('N+1 batching: empty inputs issue no batched queries', async () => {
  const db = createBatchingMockDb({ rules: [makeRule(1, 1, 'nomatch@example.com')] });
  const res = await evaluateEmailRulesForUser(db, 1, {
    fetchImpl: gmailFetch([]), ownerRecipient: OWNER, sendReplyFn: async () => {},
  });
  assert.equal(res.success, true);
  assert.equal(res.processed, 0);
  assert.equal(db.queriesMatching('ai_email_rule_audit_log').length, 0);
  assert.equal(db.queriesMatching('matched_count = matched_count').length, 0);

  const emptyDb = createBatchingMockDb();
  assert.equal((await loadUserAiSettingsForRulesBatch(emptyDb, [])).size, 0);
  assert.equal((await loadUserAiSettingsForRulesBatch(emptyDb, [null, 0, undefined])).size, 0);
  assert.equal(emptyDb.state.queries.length, 0);
  assert.equal(await loadUserAiSettingsForRules(emptyDb, null), null);
});

test('N+1 batching: 50 emails x 5 non-matching rules = 1 seen preload + chunked skipped inserts, then full dedup', async () => {
  const rules = [1, 2, 3, 4, 5].map((i) => makeRule(i, 1, 'nomatch@example.com'));
  const db = createBatchingMockDb({ rules });
  const ids = Array.from({ length: 50 }, (_, i) => `m${i + 1}`);

  const res = await evaluateEmailRulesForUser(db, 1, {
    fetchImpl: gmailFetch(ids), ownerRecipient: OWNER, sendReplyFn: async () => {},
  });
  assert.equal(res.success, true);
  assert.equal(res.processed, 50);
  assert.equal(res.matched, 0);

  const seenSelects = db.queriesMatching('FROM ai_email_rule_audit_log');
  assert.equal(seenSelects.length, 1, 'one preload instead of 250 per-pair SELECTs');
  assert.match(seenSelects[0].sql, /user_id = \?/);
  assert.match(seenSelects[0].sql, /status != 'failed'/);
  assert.equal(seenSelects[0].params[0], 1);
  assert.equal(seenSelects[0].params.length, 1 + 5 + 50);

  const skippedInserts = db.queriesMatching("INSERT INTO ai_email_rule_audit_log")
    .filter((entry) => entry.sql.includes("'skipped'"));
  assert.equal(skippedInserts.length, 3, '250 skipped rows in chunks of 100');
  assert.deepEqual(skippedInserts.map((entry) => entry.params.length / 6), [100, 100, 50]);
  assert.equal(db.state.audit.size, 250);
  assert.ok([...db.state.audit.values()].every((a) => a.status === 'skipped' && a.user_id === 1));

  // Second run: preload sees every pair, nothing is re-evaluated or rewritten.
  db.state.queries.length = 0;
  const res2 = await evaluateEmailRulesForUser(db, 1, {
    fetchImpl: gmailFetch(ids), ownerRecipient: OWNER, sendReplyFn: async () => {},
  });
  assert.equal(res2.success, true);
  assert.equal(res2.matched, 0);
  assert.equal(db.queriesMatching('INSERT INTO ai_email_rule_audit_log').length, 0);
  assert.equal(db.state.audit.size, 250);
});

test('N+1 batching: chunk boundaries at exactly 100 and 101 rules', async () => {
  for (const [nRules, expectedSeen, expectedSkippedChunks] of [[100, 1, [100]], [101, 2, [100, 1]]]) {
    const rules = Array.from({ length: nRules }, (_, i) => makeRule(i + 1, 1, 'nomatch@example.com'));
    const db = createBatchingMockDb({ rules });
    const res = await evaluateEmailRulesForUser(db, 1, {
      fetchImpl: gmailFetch(['m1']), ownerRecipient: OWNER, sendReplyFn: async () => {},
    });
    assert.equal(res.success, true);
    assert.equal(db.queriesMatching('FROM ai_email_rule_audit_log').length, expectedSeen, `${nRules} rules`);
    const skippedInserts = db.queriesMatching("INSERT INTO ai_email_rule_audit_log")
      .filter((entry) => entry.sql.includes("'skipped'"));
    assert.deepEqual(skippedInserts.map((entry) => entry.params.length / 6), expectedSkippedChunks, `${nRules} rules`);
    assert.equal(db.state.audit.size, nRules);
  }
});

test('N+1 batching: duplicate message refs are processed once; failed pairs retry within the run', async () => {
  // Matched duplicate: notified once per distinct message.
  const db = createBatchingMockDb({ rules: [makeRule(1, 1, 'alerts@example.com')] });
  let sent = 0;
  const res = await evaluateEmailRulesForUser(db, 1, {
    fetchImpl: gmailFetch(['m1', 'm1', 'm2'], 'alerts@example.com'),
    ownerRecipient: OWNER, sendReplyFn: async () => { sent += 1; },
  });
  assert.equal(res.success, true);
  assert.equal(res.matched, 2);
  assert.equal(sent, 2);
  assert.equal(db.state.rules[0].matched_count, 2);

  // Non-matching duplicate: one skipped row, not two.
  const db2 = createBatchingMockDb({ rules: [makeRule(1, 1, 'nomatch@example.com')] });
  await evaluateEmailRulesForUser(db2, 1, {
    fetchImpl: gmailFetch(['m1', 'm1']), ownerRecipient: OWNER, sendReplyFn: async () => {},
  });
  assert.equal(db2.state.audit.size, 1);

  // Failing action (archive without modify scope): the duplicate ref retries
  // instead of being treated as seen, matching the old status != 'failed' check.
  const db3 = createBatchingMockDb({
    rules: [makeRule(1, 1, 'alerts@example.com', 'archive')],
    modifyScope: false,
  });
  const res3 = await evaluateEmailRulesForUser(db3, 1, {
    fetchImpl: gmailFetch(['m1', 'm1'], 'alerts@example.com'),
    ownerRecipient: OWNER, sendReplyFn: async () => {},
  });
  assert.equal(res3.success, true);
  assert.equal(res3.matched, 2, 'failed pair is retried on the duplicate ref');
  assert.equal(res3.applied, 0);
  assert.equal(db3.state.audit.size, 1);
  assert.equal([...db3.state.audit.values()][0].status, 'failed');
  assert.equal(db3.state.rules[0].matched_count, 0);
});

test('N+1 batching: pre-existing failed audit row retries, applied row dedups', async () => {
  const db = createBatchingMockDb({
    rules: [makeRule(1, 1, 'alerts@example.com')],
    auditRows: [
      { user_id: 1, rule_id: 1, gmail_message_id: 'm1', status: 'failed', detail: 'boom' },
      { user_id: 1, rule_id: 1, gmail_message_id: 'm2', status: 'notified', detail: 'ok' },
    ],
  });
  let sent = 0;
  const res = await evaluateEmailRulesForUser(db, 1, {
    fetchImpl: gmailFetch(['m1', 'm2'], 'alerts@example.com'),
    ownerRecipient: OWNER, sendReplyFn: async () => { sent += 1; },
  });
  assert.equal(res.success, true);
  assert.equal(res.matched, 1, 'only the previously failed m1 is retried');
  assert.equal(sent, 1);
  assert.equal(db.state.audit.get('1:1:m1').status, 'notified');
});

test("N+1 batching: another tenant's audit row does not mark this user's pair as seen", async () => {
  const db = createBatchingMockDb({
    rules: [makeRule(1, 1, 'alerts@example.com')],
    // Same rule_id/message but owned by user 2: must not leak into user 1's seen set.
    auditRows: [{ user_id: 2, rule_id: 1, gmail_message_id: 'm1', status: 'notified', detail: 'other tenant' }],
  });
  let sent = 0;
  const res = await evaluateEmailRulesForUser(db, 1, {
    fetchImpl: gmailFetch(['m1'], 'alerts@example.com'),
    ownerRecipient: OWNER, sendReplyFn: async () => { sent += 1; },
  });
  assert.equal(res.success, true);
  assert.equal(res.matched, 1);
  assert.equal(sent, 1);
  const seenSelect = db.queriesMatching('FROM ai_email_rule_audit_log')[0];
  assert.match(seenSelect.sql, /user_id = \?/);
  assert.equal(seenSelect.params[0], 1);
});

test('N+1 batching: matched_count aggregated to one UPDATE per matched rule', async () => {
  const rules = [
    makeRule(1, 1, 'alerts@example.com'),
    makeRule(2, 1, 'alerts@example.com'),
    makeRule(3, 1, 'alerts@example.com'),
    makeRule(4, 1, 'nomatch@example.com'),
  ];
  const db = createBatchingMockDb({ rules });
  const ids = Array.from({ length: 10 }, (_, i) => `m${i + 1}`);
  let sent = 0;
  const res = await evaluateEmailRulesForUser(db, 1, {
    fetchImpl: gmailFetch(ids, 'alerts@example.com'),
    ownerRecipient: OWNER, sendReplyFn: async () => { sent += 1; },
  });
  assert.equal(res.success, true);
  assert.equal(res.matched, 30);
  assert.equal(sent, 30);

  const updates = db.queriesMatching('matched_count = matched_count +');
  assert.equal(updates.length, 3, 'one UPDATE per matched rule, none for the unmatched rule');
  assert.deepEqual(
    updates.map((u) => u.params).sort((a, b) => a[1] - b[1]),
    [[10, 1, 1], [10, 2, 1], [10, 3, 1]]
  );
  assert.deepEqual(db.state.rules.map((r) => r.matched_count), [10, 10, 10, 0]);
  // Applied audit rows are still written per match (unchanged behaviour).
  assert.equal([...db.state.audit.values()].filter((a) => a.status === 'notified').length, 30);
  assert.equal([...db.state.audit.values()].filter((a) => a.status === 'skipped').length, 10);
});

test('N+1 batching: settings batch loads 20 users in 2 queries with per-user mapping and fallbacks', async () => {
  const savedEnv = { ...process.env };
  delete process.env.ALLOW_GLOBAL_AI_FALLBACK;
  delete process.env.GEMINI_API_KEY;
  delete process.env.GROQ_API_KEY;
  delete process.env.CUSTOM_API_KEY;
  delete process.env.OPENROUTER_API_KEY;
  try {
    const settings = {};
    const providerKeys = [];
    for (let u = 2; u <= 21; u += 1) {
      settings[u] = { groq_api_key: encryptCredential(`legacy-groq-${u}`), tools_config: null };
      providerKeys.push({
        id: u * 10, user_id: u, provider: 'groq', label: 'K', is_active: 1,
        api_key: encryptCredential(`provider-groq-${u}`), model: `model-${u}`,
        endpoint: null, priority: 1, status: 'active', fail_count: 0, last_used_at: null,
      });
    }
    // User 22: settings but no provider keys -> legacy settings key fallback.
    settings[22] = { groq_api_key: encryptCredential('legacy-only-22'), tools_config: null };
    // User 23: corrupt encrypted key -> decrypts to '' (ciphertext is never
    // handed out), user still present, others unaffected.
    settings[23] = { groq_api_key: `enc:v1:${Buffer.alloc(40, 7).toString('base64')}`, tools_config: null };
    // User 24: provider keys but no settings row -> absent (null), as before.
    providerKeys.push({
      id: 240, user_id: 24, provider: 'groq', label: 'K', is_active: 1,
      api_key: encryptCredential('orphan-key-24'), model: null,
      endpoint: null, priority: 1, status: 'active', fail_count: 0, last_used_at: null,
    });

    const db = createBatchingMockDb({ settings, providerKeys });
    const userIds = Array.from({ length: 23 }, (_, i) => i + 2); // 2..24
    const batch = await loadUserAiSettingsForRulesBatch(db, userIds);

    assert.equal(db.queriesMatching('FROM ai_agent_settings').length, 1);
    assert.equal(db.queriesMatching('FROM ai_provider_keys').length, 1);
    assert.equal(batch.size, 22, 'users 2..23 present; 24 (no settings row) absent');
    // Per-user mapping: each user gets only their own provider key/model.
    assert.equal(batch.get('2').groq_api_key, 'provider-groq-2');
    assert.equal(batch.get('2').groq_model, 'model-2');
    assert.equal(batch.get('21').groq_api_key, 'provider-groq-21');
    assert.ok(batch.get('2').provider_keys.groq.every((k) => !k.apiKey.includes('-21')));
    // Legacy fallback preserved.
    assert.equal(batch.get('22').groq_api_key, 'legacy-only-22');
    assert.equal(batch.get('23').groq_api_key, '');
    assert.equal(batch.has('24'), false);

    // Single-user loader returns the identical shape via the batch path.
    const single = await loadUserAiSettingsForRules(db, 2);
    assert.equal(single.groq_api_key, 'provider-groq-2');
    assert.equal(await loadUserAiSettingsForRules(db, 24), null);
  } finally {
    process.env = savedEnv;
  }
});

test('N+1 batching: poll over 20 users batch-loads settings (1 + 1 queries, not 20 + 20)', async () => {
  const users = Array.from({ length: 20 }, (_, i) => i + 1);
  const settings = {};
  const providerKeys = [];
  for (const u of users) {
    settings[u] = { groq_api_key: encryptCredential(`legacy-${u}`), tools_config: null };
    providerKeys.push({
      id: u * 10, user_id: u, provider: 'groq', label: 'K', is_active: 1,
      api_key: encryptCredential(`provider-${u}`), model: null,
      endpoint: null, priority: 1, status: 'active', fail_count: 0, last_used_at: null,
    });
  }
  const db = createBatchingMockDb({
    rules: users.map((u) => makeRule(u * 100, u, 'nomatch@example.com')),
    settings,
    providerKeys,
    pollUsers: users,
  });
  const res = await pollEmailRulesForAllUsers(db, { fetchImpl: gmailFetch([]) });
  assert.equal(res.usersChecked, 20);
  assert.equal(db.queriesMatching('FROM ai_agent_settings').length, 1);
  assert.equal(db.queriesMatching('FROM ai_provider_keys').length, 1);
});
