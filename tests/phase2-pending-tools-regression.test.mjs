import test from 'node:test';
import assert from 'node:assert/strict';
import { UniversalToolsRegistry, isToolAllowedForMode } from '../worker/tools-engine.mjs';
import { cleanupPendingActions, PENDING_ACTION_TTL_MS } from '../worker/pending-actions.mjs';
import { handlePendingClarificationOrHelp, isBareAcknowledgement } from '../worker/pending-clarification.mjs';
import { formatAfterToolFallbackReply } from '../worker/llm-dispatcher.mjs';
import { GMAIL_TOOL_SLUGS, SYSTEM_TOOLS } from '../worker/system-tools/index.mjs';

test('Flaw 11 & 12: staging cancels prior pending across tool_slugs and blocks multi-draft lie in same turn', async () => {
  const queries = [];
  const mockDb = {
    execute: async (sql, params = []) => {
      queries.push({ sql: String(sql).replace(/\s+/g, ' ').trim(), params });
      if (String(sql).includes('INSERT INTO ai_pending_actions')) return [{ insertId: 10 }];
      return [{ affectedRows: 1 }];
    },
  };
  const toolA = {
    tool_slug: 'gmail_send',
    agent_mode: 'personal',
    category: 'custom',
    rbac_roles: ['admin'],
    requires_confirmation: true,
    supersedes_pending_action: true,
    execute: async () => ({ ok: true }),
  };
  const toolB = {
    tool_slug: 'send_whatsapp',
    agent_mode: 'personal',
    category: 'custom',
    rbac_roles: ['admin'],
    requires_confirmation: true,
    supersedes_pending_action: true,
    execute: async () => ({ ok: true }),
  };

  const turnTracker = { executedCount: 0, stagedCount: 0 };
  const ctx1 = { userId: 1, db: mockDb, callerRole: 'admin', agentMode: 'personal', conversationId: 42, __turnTracker: turnTracker };
  const first = await UniversalToolsRegistry.executeTool('gmail_send', { to: 'a@b.com' }, [toolA, toolB], ctx1);
  assert.equal(first.staged, true);

  // Flaw 11: cancel SQL uses (tool_slug = ? OR status = 'pending') so prior send_whatsapp rows are also cancelled
  const cancelSql = queries.find(q => q.sql.includes("SET status = 'cancelled'"));
  assert.ok(cancelSql && cancelSql.sql.includes("OR status = 'pending'"));

  // Flaw 12: 2nd staging call in the same turn is blocked instead of silently overwriting DB
  const second = await UniversalToolsRegistry.executeTool('send_whatsapp', { phone: '123' }, [toolA, toolB], ctx1);
  assert.equal(second.staged, false);
  assert.match(second.error, /already awaiting confirmation/i);
});

test('Flaw 13: confirm_pending_action rolls back on exception and cleanupPendingActions recovers stuck confirmed rows', async () => {
  let status = 'pending';
  const mockDb = {
    execute: async (sql) => {
      const q = String(sql).replace(/\s+/g, ' ').trim();
      if (q.startsWith('SELECT * FROM ai_pending_actions')) {
        return [[{ id: 7, user_id: 1, action_code: 'ACT-7', tool_slug: 'crash_tool', tool_arguments: '{}', status }]];
      }
      if (q.includes("SET status = 'confirmed'")) {
        status = 'confirmed';
        return [{ affectedRows: 1 }];
      }
      if (q.includes("SET status = 'pending'")) {
        status = 'pending';
        return [{ affectedRows: 1 }];
      }
      return [{ affectedRows: 1 }];
    },
  };
  const crashTool = {
    tool_slug: 'crash_tool',
    agent_mode: 'personal',
    category: 'custom',
    rbac_roles: ['admin'],
    requires_confirmation: true,
    execute: async () => { throw new Error('Simulated crash'); },
  };
  const res = await UniversalToolsRegistry.executeTool(
    'confirm_pending_action',
    { action_code: 'ACT-7' },
    [crashTool],
    { userId: 1, db: mockDb, callerRole: 'admin', agentMode: 'personal', conversationId: 1 }
  );
  // Note: executeTool catches inside execPromise and returns { error: 'Execution exception: ...' } -> rolled back to pending
  assert.match(res.error, /Simulated crash/);
  assert.equal(status, 'pending');

  const cleanupRes = await cleanupPendingActions(mockDb, 1, 1);
  assert.equal(typeof cleanupRes.recovered, 'number');
});

test('Flaw 14 & 15: bare "ok" respects intervening-turn topic guard and expired draft notifies user', async () => {
  assert.equal(PENDING_ACTION_TTL_MS, 15 * 60 * 1000);
  assert.equal(isBareAcknowledgement('ok'), true);
  assert.equal(isBareAcknowledgement('theek hai'), true);
  assert.equal(isBareAcknowledgement('yes send'), false);

  // Flaw 14: bare "ok" after intervening topic must NOT deterministically confirm
  const okWithIntervening = await handlePendingClarificationOrHelp({
    db: { execute: async () => [[]] },
    userId: 1,
    conversationId: 9,
    activeAgentMode: 'personal',
    pendingAction: { id: 1, action_code: 'ACT-1', tool_slug: 'gmail_send', status: 'pending', has_intervening_turn: true },
    consolidatedText: 'ok',
    tools: SYSTEM_TOOLS,
    toolsContext: { userId: 1, agentMode: 'personal', callerRole: 'admin' },
  });
  assert.equal(okWithIntervening.handled, false);

  // Flaw 15: "Yes" when draft recently expired notifies user clearly
  const expiredNotice = await handlePendingClarificationOrHelp({
    db: {
      execute: async (sql) => {
        if (String(sql).includes('expires_at <=')) {
          return [[{ id: 2, action_code: 'ACT-2', tool_slug: 'gmail_send', preview_summary: 'Send mail' }]];
        }
        return [[]];
      },
    },
    userId: 1,
    conversationId: 9,
    activeAgentMode: 'personal',
    pendingAction: null,
    consolidatedText: 'Yes',
    tools: SYSTEM_TOOLS,
    toolsContext: { userId: 1, agentMode: 'personal', callerRole: 'admin' },
  });
  assert.equal(expiredNotice.handled, true);
  assert.match(expiredNotice.replyText, /expired after 15 minutes/i);
});

test('Flaw 17, 18, 19, 20: no "Done" lie, GMAIL_TOOL_SLUGS complete, timeout enforced, mode isolation default-deny', async () => {
  // Flaw 17
  const unknownReply = formatAfterToolFallbackReply({ ok: false });
  assert.doesNotMatch(unknownReply, /✅ Done/);
  assert.match(unknownReply, /did not confirm completion/i);
  assert.equal(formatAfterToolFallbackReply({ ok: true }), '✅ Done.');

  // Flaw 18
  assert.ok(GMAIL_TOOL_SLUGS.includes('gmail_modify'));
  assert.ok(GMAIL_TOOL_SLUGS.includes('gmail_daily_summary'));

  // Flaw 19: timeout_ms enforced
  const slowTool = {
    tool_slug: 'slow_tool',
    agent_mode: 'personal',
    category: 'custom',
    rbac_roles: ['admin'],
    requires_confirmation: false,
    timeout_ms: 1000,
    execute: () => new Promise((resolve) => setTimeout(() => resolve({ ok: true }), 2000)),
  };
  const timeoutRes = await UniversalToolsRegistry.executeTool(
    'slow_tool',
    {},
    [slowTool],
    { userId: 1, db: null, callerRole: 'admin', agentMode: 'personal', conversationId: 1 }
  );
  assert.match(timeoutRes.error, /timed out after 1000ms/i);

  // Flaw 20: default-deny on missing agentMode or missing tool.agent_mode
  assert.equal(isToolAllowedForMode({ tool_slug: 'x', agent_mode: 'personal' }, null), false);
  assert.equal(isToolAllowedForMode({ tool_slug: 'x' }, 'personal'), false);
  assert.equal(isToolAllowedForMode({ tool_slug: 'x', agent_mode: 'personal' }, 'personal'), true);
});

test('Flaw 16 regression: reversible gmail_modify executes without Yes/Cancel staging while irreversible send_whatsapp stages', async () => {
  const { gmailModifyTool } = await import('../worker/system-tools/gmail-modify.mjs');
  let stagedCount = 0;
  let executedAction = null;
  const mockDb = {
    execute: async (sql) => {
      if (String(sql).includes('INSERT INTO ai_pending_actions')) stagedCount += 1;
      return [{ affectedRows: 1 }];
    },
  };
  const revTool = {
    ...gmailModifyTool,
    prepare: async (args) => ({ preparedArgs: { ...args, message_id: 'msg-1' } }),
    execute: async (args) => {
      executedAction = args.action;
      return { ok: true, success: true, message: 'Marked as read.' };
    },
  };
  const res = await UniversalToolsRegistry.executeTool(
    'gmail_modify',
    { action: 'mark_read', item_number: 1 },
    [revTool],
    { userId: 1, db: mockDb, callerRole: 'admin', agentMode: 'personal', conversationId: 1, toolsConfigRaw: '{}' }
  );
  assert.equal(res.staged, undefined);
  assert.equal(res.ok, true);
  assert.equal(executedAction, 'mark_read');
  assert.equal(stagedCount, 0, 'Reversible gmail_modify must not stage Yes/Cancel confirmation');
});
