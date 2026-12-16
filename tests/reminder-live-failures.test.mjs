import test from 'node:test';
import assert from 'node:assert/strict';
import { UniversalToolsRegistry } from '../worker/tools-engine.mjs';
import { dispatchLlmCascade, formatAfterToolFallbackReply } from '../worker/llm-dispatcher.mjs';
import { processDueReminders, resolveOwnerPhone, startReminderScheduler, toMysqlUtcDatetime } from '../worker/reminders.mjs';
import { BOT_SUPERIOR_PRIORITY } from '../worker/queue-priority.mjs';

test('1. Double-draft fix: loadUserTools suppresses legacy schedule_followup in personal mode when reminders is active, preserves support mode', async () => {
  const makeDb = (customRows) => ({
    execute: async (sql) => {
      if (sql.includes('FROM ai_custom_tools')) return [customRows];
      if (sql.includes('FROM ai_agent_settings')) return [[{ tools_config: null }]];
      if (sql.includes('FROM user_smtp_credentials')) return [[{ cnt: 0 }]];
      return [[]];
    }
  });

  const personalCustomRow = {
    tool_slug: 'schedule_followup',
    agent_mode: 'personal',
    display_name: 'Legacy Followup',
    category: 'custom',
    description: 'Legacy reminder',
    parameters_schema: '{}',
    execution_config: '{}',
    rbac_roles: '["admin"]',
    is_active: 1,
    requires_confirmation: 1,
    confirmation_prompt: null,
    semantic_keywords: 'remind',
    timeout_ms: 5000,
    max_retries: 0
  };

  const personalTools = await UniversalToolsRegistry.loadUserTools(1, makeDb([personalCustomRow]), 'personal');
  const personalSlugs = personalTools.map(t => t.tool_slug);
  assert.ok(personalSlugs.includes('reminders'));
  assert.ok(!personalSlugs.includes('schedule_followup'));

  const supportCustomRow = { ...personalCustomRow, agent_mode: 'support', rbac_roles: '["guest","customer","admin"]' };
  const supportTools = await UniversalToolsRegistry.loadUserTools(1, makeDb([supportCustomRow]), 'support');
  assert.ok(supportTools.map(t => t.tool_slug).includes('schedule_followup'));
});

test('2. Scheduler due reminder -> priority 100 queue row -> sent marking, LID fallback, and server.mjs wiring', async () => {
  const insertedAudit = [];
  const state = {
    reminders: [{
      id: 1,
      user_id: 7,
      conversation_id: 12,
      recipient_phone: '15550001234',
      title: 'Stretch',
      message: null,
      remind_at: toMysqlUtcDatetime(Date.now() - 10_000),
      timezone: 'Asia/Calcutta',
      status: 'pending',
      claim_token: null,
      claimed_at: null,
      sent_at: null
    }],
    queue: []
  };

  const mockDb = {
    execute: async (sql, params = []) => {
      const q = sql.replace(/\s+/g, ' ').trim();
      if (q.startsWith('SELECT phone FROM users WHERE id = ?')) {
        return [[{ phone: '919876543210' }]];
      }
      if (q.startsWith("UPDATE ai_reminders SET status = 'pending', claim_token = NULL")) return [{ affectedRows: 0 }];
      if (q.startsWith("SELECT * FROM ai_reminders WHERE status = 'pending'")) return [state.reminders];
      if (q.startsWith("UPDATE ai_reminders SET status = 'processing'")) {
        state.reminders[0].status = 'processing';
        state.reminders[0].claim_token = params[0];
        return [{ affectedRows: 1 }];
      }
      if (q.startsWith('INSERT INTO message_queue')) {
        state.queue.push({ body: params[3], priority: params[5], recipient: params[1] });
        return [{ insertId: 101 }];
      }
      if (q.startsWith("UPDATE ai_reminders SET status = 'sent'")) {
        state.reminders[0].status = 'sent';
        state.reminders[0].sent_at = params[0];
        return [{ affectedRows: 1 }];
      }
      if (q.startsWith('INSERT INTO ai_tool_invocations')) {
        insertedAudit.push(params[7]);
        return [{ insertId: 1 }];
      }
      throw new Error(`Unhandled SQL: ${q}`);
    }
  };

  let triggeredUid = null;
  const res = await processDueReminders({ db: mockDb, triggerQueue: (uid) => { triggeredUid = uid; } });
  assert.equal(res.sent, 1);
  assert.equal(state.reminders[0].status, 'sent');
  assert.equal(state.queue.length, 1);
  assert.equal(state.queue[0].priority, BOT_SUPERIOR_PRIORITY);
  assert.equal(triggeredUid, '7');

  // LID (15 digits) in callerPhone falls back to real E.164 phone from users table
  const resolvedPhone = await resolveOwnerPhone(mockDb, 7, { callerPhone: '123456789012345' });
  assert.equal(resolvedPhone, '919876543210');

  // Verify startReminderScheduler starts cleanly and stop() tears down interval
  const scheduler = startReminderScheduler({
    db: mockDb,
    triggerUserQueue: () => {},
    logger: { info() {}, warn() {}, error() {} },
    intervalMs: 60_000,
  });
  assert.equal(typeof scheduler?.stop, 'function');
  scheduler.stop();
});

test('3. Audit status truncation fix: logInvocation maps staged/confirmed/ambiguous/denied/error to ENUM(success,failed,blocked)', async () => {
  const statuses = [];
  const mockDb = {
    execute: async (sql, params) => {
      if (sql.includes('INSERT INTO ai_tool_invocations')) statuses.push(params[7]);
      return [{ insertId: 1 }];
    }
  };

  for (const s of ['staged', 'confirmed', 'ambiguous', 'cancelled', 'denied', 'blocked', 'error', 'failed', 'success']) {
    await UniversalToolsRegistry.logInvocation(mockDb, 1, '15550001111', 'admin', 'reminders', {}, {}, 5, s);
  }

  assert.deepEqual(statuses, [
    'success', 'success', 'success', 'success',
    'blocked', 'blocked',
    'failed', 'failed',
    'success'
  ]);
});

test('4. Provider after-tool 429/503 abort: tool success + follow-up failure returns deterministic tool reply for Groq & Gemini, no duplicate call', async () => {
  let toolExecCount = 0;

  const customTool = {
    tool_slug: 'test_echo_tool',
    agent_mode: 'personal',
    description: 'Echoes test action',
    rbac_roles: ['admin'],
    requires_confirmation: false,
    parameters_schema: { type: 'OBJECT', properties: { text: { type: 'STRING' } } },
    execute: async (args) => {
      toolExecCount += 1;
      return { success: true, message: `✅ *Saved*\n${args.text}` };
    }
  };

  // A. Groq (OpenAI-compatible) tool call -> follow-up 429
  let groqCalls = 0;
  const groqFetch = async () => {
    groqCalls += 1;
    if (groqCalls === 1) {
      return {
        ok: true,
        status: 200,
        json: async () => ({
          choices: [{
            message: {
              role: 'assistant',
              tool_calls: [{
                id: 'call_1',
                type: 'function',
                function: { name: 'test_echo_tool', arguments: '{"text":"Drink water"}' }
              }]
            }
          }]
        })
      };
    }
    return {
      ok: false,
      status: 429,
      headers: { get: () => null },
      text: async () => '{"error":{"message":"Rate limit exceeded"}}'
    };
  };

  const groqReply = await dispatchLlmCascade(
    { provider_priority: 'groq', groq_api_key: 'test-groq-key-1', groq_model: 'llama-3.3-70b-versatile' },
    'System',
    'Save Drink water',
    [],
    {
      userId: 1,
      callerRole: 'admin',
      agentMode: 'personal',
      scopedTools: [customTool],
      fetchImpl: groqFetch,
      db: { execute: async () => [[]] }
    }
  );

  assert.equal(toolExecCount, 1);
  assert.match(groqReply, /Saved/);
  assert.match(groqReply, /Drink water/);

  // B. Gemini tool call -> follow-up 503
  let geminiCalls = 0;
  const geminiFetch = async () => {
    geminiCalls += 1;
    if (geminiCalls === 1) {
      return {
        ok: true,
        status: 200,
        json: async () => ({
          candidates: [{
            content: {
              parts: [{
                functionCall: { name: 'test_echo_tool', args: { text: 'Stretch' } }
              }]
            }
          }]
        })
      };
    }
    return {
      ok: false,
      status: 503,
      headers: { get: () => null },
      text: async () => '{"error":{"message":"Service unavailable"}}'
    };
  };

  const geminiReply = await dispatchLlmCascade(
    { provider_priority: 'gemini', gemini_api_key: 'test-gemini-key-1', gemini_model: 'gemini-2.5-flash' },
    'System',
    'Save Stretch',
    [],
    {
      userId: 1,
      callerRole: 'admin',
      agentMode: 'personal',
      scopedTools: [customTool],
      fetchImpl: geminiFetch,
      db: { execute: async () => [[]] }
    }
  );

  assert.equal(toolExecCount, 2);
  assert.match(geminiReply, /Saved/);
  assert.match(geminiReply, /Stretch/);

  // Direct formatter sanity check
  assert.equal(formatAfterToolFallbackReply({ error: 'Invalid time' }), '⚠️ Invalid time');
});
