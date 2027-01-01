import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, existsSync } from 'node:fs';
import { KeyCooldownTracker } from '../worker/provider-keys.mjs';
import { dispatchLlmCascade } from '../worker/llm-dispatcher.mjs';
import { getProviderFailureFallbackText, recordFailedAiRequest } from '../worker/provider-fallback.mjs';
import { pruneOldOperationalRecords } from '../worker/pending-actions.mjs';
import { buildPersonalPrompt } from '../worker/engine-personal.mjs';
import { ChatFactMemory } from '../worker/chat-fact-memory.mjs';

test('Live Bug: AI-credentials edit form preserves saved model and clears endpoint for non-custom providers', () => {
  const js = readFileSync(new URL('../public/assets/pages/ai-credentials.js', import.meta.url), 'utf8');
  assert.match(js, /onKeyProviderChange\(\{\s*preserveModel:\s*true\s*\}\)/);
  assert.match(js, /prov === 'custom' \? \(keyData\.endpoint \|\|/);
  assert.match(js, /if \(endpointInput && prov !== 'custom'\) endpointInput\.value = ''/);

  const php = readFileSync(new URL('../public/api/credentials/save-ai-key.php', import.meta.url), 'utf8');
  assert.match(php, /if \(\$provider !== 'custom'\)\s*\{\s*\$endpoint = '';/);
  assert.match(php, /\$finalEndpoint = \(\$provider === 'custom'\)/);
});

test('Flaw 9 & 10: KeyCooldownTracker balances key rotation and honors persisted DB cooldowns/circuit-breaker', () => {
  const tracker = new KeyCooldownTracker();
  const keys = [
    { id: 1, provider: 'groq', apiKey: 'k1', source: 'ai_provider_keys' },
    { id: 2, provider: 'groq', apiKey: 'k2', source: 'ai_provider_keys' },
    { id: 99, provider: 'groq', apiKey: 'legacy', source: 'legacy' },
  ];
  const r1 = tracker.orderKeysBalanced(keys, 'groq');
  const r2 = tracker.orderKeysBalanced(keys, 'groq');
  assert.equal(r1[0].id, 1);
  assert.equal(r2[0].id, 2);
  assert.equal(r2[2].id, 99, 'Legacy key stays at the end');

  // Flaw 10: fresh tracker after deploy honors DB status/fail_count + last_used_at
  const freshTracker = new KeyCooldownTracker();
  const now = Date.parse('2026-12-15T12:00:00Z');
  assert.equal(
    freshTracker.isCooledDown({ apiKey: 'k1', status: 'invalid', last_used_at: '2026-12-15 11:55:00' }, now),
    true
  );
  assert.equal(
    freshTracker.isCooledDown({ apiKey: 'k2', status: 'error', fail_count: 5, last_used_at: '2026-12-15 11:55:00' }, now),
    true
  );
  assert.equal(
    freshTracker.isCooledDown({ apiKey: 'k3', status: 'active', fail_count: 0, last_used_at: '2026-12-15 11:55:00' }, now),
    false
  );
});

test('Flaw 42 & 44: truncation appends notice and invalid tool-args JSON never executes tool with empty args', async () => {
  // Flaw 42
  const truncOut = await dispatchLlmCascade(
    { groq_api_key: 'gsk-test', provider_priority: 'groq' },
    'sys',
    'write a long essay',
    [],
    {
      fetchImpl: async () => ({
        ok: true,
        status: 200,
        json: async () => ({
          choices: [{ finish_reason: 'length', message: { content: 'Partial answer' } }],
        }),
      }),
    }
  );
  assert.match(truncOut, /Partial answer/);
  assert.match(truncOut, /truncated at length limit/i);

  // Flaw 44
  let executedWith = null;
  let calls = 0;
  const tool = {
    tool_slug: 'custom_test',
    agent_mode: 'personal',
    category: 'custom',
    rbac_roles: ['admin'],
    requires_confirmation: false,
    parameters_schema: { type: 'OBJECT', properties: { q: { type: 'STRING' } } },
    execute: async (args) => { executedWith = args; return { ok: true }; },
  };
  const badJsonReply = await dispatchLlmCascade(
    { groq_api_key: 'gsk-test', provider_priority: 'groq' },
    'sys',
    'run tool',
    [],
    {
      userId: 1,
      db: { execute: async () => [[]] },
      callerRole: 'admin',
      agentMode: 'personal',
      scopedTools: [tool],
      fetchImpl: async () => {
        calls += 1;
        if (calls === 1) {
          return {
            ok: true,
            status: 200,
            json: async () => ({
              choices: [{
                message: {
                  tool_calls: [{ id: 'c1', function: { name: 'custom_test', arguments: '{bad json' } }],
                },
              }],
            }),
          };
        }
        return {
          ok: true,
          status: 200,
          json: async () => ({ choices: [{ message: { content: 'Please retry.' } }] }),
        };
      },
    }
  );
  assert.equal(executedWith, null, 'Tool must NOT execute with empty {} when JSON.parse fails');
  assert.equal(badJsonReply, 'Please retry.');
});

test('Flaw 43, 45, 46, 48, 49: localized fallback + request store, ai_pending_actions migration, schema.sql sync, checksums, retention', async () => {
  assert.match(getProviderFailureFallbackText('aaj ka weather batao'), /dubara try karein/i);
  assert.match(getProviderFailureFallbackText('what is the weather'), /try again/i);

  let auditInserted = false;
  await recordFailedAiRequest(
    { execute: async (sql) => { if (String(sql).includes('ai_action_audit_log')) auditInserted = true; return [{}]; } },
    { userId: 1, conversationId: 2, userText: 'hi', errorMessage: '503' }
  );
  assert.equal(auditInserted, true);

  assert.equal(existsSync(new URL('../migrations/046_ai_pending_actions.sql', import.meta.url)), true);
  const schema = readFileSync(new URL('../schema.sql', import.meta.url), 'utf8');
  assert.match(schema, /CREATE TABLE IF NOT EXISTS `ai_pending_actions`/i);
  // Exact table set (52, incl. api_idempotency_keys from 055, CRM phase 1 tables, and crm_conversation_history from 061): support-removal migration 053 dropped
  // chat_escalations/chat_feedback/ai_knowledge_chunks/campaigns, so the
  // old >=44 count is obsolete. Exact-set + absence is stronger: any
  // added, removed, or resurrected table fails here until reviewed.
  const schemaTables = [...schema.matchAll(/CREATE TABLE(?: IF NOT EXISTS)?\s+`([a-z0-9_]+)`/gi)].map((m) => m[1]);
  assert.deepEqual([...schemaTables].sort(), [
    'users',
    'api_keys',
    'webhooks',
    'contacts',
    'login_attempts',
    'message_logs',
    'password_resets',
    'personal_assistant_exclusions',
    'whatsapp_sessions',
    'whatsapp_auth_keys',
    'api_request_logs',
    'webhook_deliveries',
    'message_queue',
    'user_security',
    'media_assets',
    'inbound_messages',
    'webhook_queue',
    'recipient_suppressions',
    'baileys_message_store',
    'chat_conversations',
    'chat_messages',
    'ai_agent_settings',
    'ai_tool_invocations',
    'ai_custom_tools',
    'ai_action_drafts',
    'ai_user_memory',
    'ai_provider_keys',
    'user_smtp_credentials',
    'ai_training_examples',
    'ai_action_audit_log',
    'whatsapp_groups',
    'web_sessions',
    'ai_reminders',
    'user_oauth_connectors',
    'ai_email_digest_jobs',
    'ai_email_rules',
    'ai_email_rule_audit_log',
    'ai_email_rule_eval_state',
    'ai_email_digest_items',
    'ai_email_digest_cache',
    'ai_pending_actions',
    'meta_media',
    'meta_templates',
    'bot_activity_logs',
    'api_idempotency_keys',
    'crm_tags',
    'crm_contact_tags',
    'crm_notes',
    'crm_conversation_history',
    'crm_team_members',
    'crm_saved_replies',
    'crm_deals',
    'crm_tasks',
    'crm_campaigns',
    'crm_campaign_recipients',
    'crm_assignment_settings',
  ].sort(), 'schema.sql table set changed; review migrations and update this exact set deliberately');
  for (const dropped of ['chat_escalations', 'chat_feedback', 'ai_knowledge_chunks', 'campaigns']) {
    assert.ok(!schemaTables.includes(dropped), `dropped support table ${dropped} must stay out of schema.sql`);
  }

  const migratePhp = readFileSync(new URL('../scripts/migrate.php', import.meta.url), 'utf8');
  assert.match(migratePhp, /checksum/);
  assert.match(migratePhp, /Checksum drift detected/);

  const pruned = await pruneOldOperationalRecords({ execute: async () => [{ affectedRows: 3 }] });
  assert.equal(pruned.prunedPending, 3);
  assert.equal(pruned.prunedInvocations, 3);
});

test('Flaw 51 & 52: prompt removes confirm contradiction and fact memory avoids 20-fact cliff', async () => {
  const prompt = buildPersonalPrompt('', { agentMode: 'personal', isAdminCaller: true, availableTools: [{ tool_slug: 'send_whatsapp' }] });
  assert.doesNotMatch(prompt, /NEVER ask .* confirm/i);

  const facts = Array.from({ length: 25 }, (_, i) => ({
    id: i + 1,
    memory_key: `fact_${i + 1}`,
    memory_value: `value_${i + 1}`,
    memory_type: i < 5 ? 'profile' : 'note',
  }));
  const mockDb = {
    execute: async () => [facts],
    query: async () => [{}],
  };
  const res = await ChatFactMemory.loadUserFacts(mockDb, 1, '', 'fact_24', { topK: 3, vectorThreshold: 20 });
  assert.ok(res.factsCount >= 12, `Expected >=12 facts retained above 20-fact threshold, got ${res.factsCount}`);
});
