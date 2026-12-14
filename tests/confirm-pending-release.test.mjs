import test from 'node:test';
import assert from 'node:assert/strict';
import { UniversalToolsRegistry } from '../worker/tools-engine.mjs';

// Regression: confirm_pending_action claimed the draft (status='confirmed')
// before executing, and never released it on failure — a failed confirm
// (contact deleted, tool toggled off, SMTP down) permanently destroyed the
// approved draft and the user could not retry.

function makeDb(pending) {
  const state = { status: 'pending' };
  return {
    state,
    execute: async (sql, params = []) => {
      if (/SELECT \* FROM ai_pending_actions/.test(sql)) {
        return [state.status === 'pending' ? [{ ...pending }] : []];
      }
      if (/SET status = 'confirmed'/.test(sql)) {
        if (state.status !== 'pending') return [{ affectedRows: 0 }];
        state.status = 'confirmed';
        return [{ affectedRows: 1 }];
      }
      if (/SET status = 'pending'/.test(sql)) {
        if (state.status !== 'confirmed') return [{ affectedRows: 0 }];
        state.status = 'pending';
        return [{ affectedRows: 1 }];
      }
      if (/SET status = "cancelled"/.test(sql)) {
        if (state.status !== 'pending') return [{ affectedRows: 0 }];
        state.status = 'cancelled';
        return [{ affectedRows: 1 }];
      }
      return [[]];
    }
  };
}

const pending = {
  id: 7,
  user_id: 1,
  action_code: 'ACT-ABC123',
  tool_slug: 'send_whatsapp',
  tool_arguments: JSON.stringify({ phone: '919999999999', message: 'hii' })
};

const failingTool = {
  tool_slug: 'send_whatsapp',
  agent_mode: 'personal',
  rbac_roles: ['admin'],
  requires_confirmation: true,
  parameters_schema: { type: 'object', properties: {} },
  execute: async () => ({ error: 'Contact was deleted after staging.' })
};

const ctx = (db) => ({ userId: 1, callerRole: 'admin', agentMode: 'personal', db, conversationId: 1 });

test('failed confirm releases draft back to pending for retry', async () => {
  const db = makeDb(pending);
  const res = await UniversalToolsRegistry.executeTool(
    'confirm_pending_action', { action_code: 'ACT-ABC123' }, [failingTool], ctx(db)
  );
  assert.match(res.error, /deleted/);
  assert.equal(db.state.status, 'pending', 'draft must survive a failed confirm');
});

test('successful confirm keeps draft confirmed (no release, no duplicate)', async () => {
  const db = makeDb(pending);
  const okTool = { ...failingTool, execute: async () => ({ queued: true, queue_id: 42 }) };
  const res = await UniversalToolsRegistry.executeTool(
    'confirm_pending_action', { action_code: 'ACT-ABC123' }, [okTool], ctx(db)
  );
  assert.equal(res.queued, true);
  assert.equal(db.state.status, 'confirmed');
});

test('cancel of nonexistent draft reports error, not false success', async () => {
  const db = makeDb(pending);
  db.state.status = 'confirmed';
  const res = await UniversalToolsRegistry.executeTool(
    'cancel_pending_action', { action_code: 'ACT-ABC123' }, [failingTool], ctx(db)
  );
  assert.ok(res.error);
  assert.notEqual(res.cancelled, true);
});
