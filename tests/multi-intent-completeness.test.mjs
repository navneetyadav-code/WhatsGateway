import test from 'node:test';
import assert from 'node:assert/strict';
import { buildPersonalPrompt } from '../worker/engine-personal.mjs';
import { combineDirectToolReplies } from '../worker/llm-dispatcher.mjs';

// Regression (2026-12-15 live test, LOW): one message with several
// requests dropped all but one; a short one-line request was ignored.
test('personal prompt: every request in one message must be handled', () => {
  for (const opts of [
    { isAdminCaller: true, ownerName: 'Navneet', availableTools: [] },
    { isAdminCaller: true, ownerName: 'Navneet', availableTools: [], internalPrompt: 'Be brief.' },
  ]) {
    const prompt = buildPersonalPrompt('', opts);
    assert.match(prompt, /every (separate )?request/i);
    assert.match(prompt, /never (silently )?drop/i);
    assert.match(prompt, /one-line|short/i);
  }
});

test('multiple direct tool replies combine instead of relying on follow-up LLM', () => {
  const combined = combineDirectToolReplies(['Draft A staged. Reply Yes/Cancel.', 'Draft B staged. Reply Yes/Cancel.']);
  assert.match(combined, /Draft A/);
  assert.match(combined, /Draft B/);
  assert.equal(combineDirectToolReplies(['Only one']), 'Only one');
  assert.equal(combineDirectToolReplies([]), null);
  assert.equal(combineDirectToolReplies(['A', null]), null);
});

// Integration (Round 17 live fail): model called ONLY the reminders tool for
// a 3-request message; the direct-reply short-circuit dropped joke + number.
// Completed-action direct replies must get one completeness continuation.
import { dispatchLlmCascade } from '../worker/llm-dispatcher.mjs';
import { remindersTool } from '../worker/system-tools/reminders.mjs';

test('completed direct reply gets completeness continuation for remaining requests', async () => {
  const inserted = [];
  const db = {
    async execute(sql) {
      const q = sql.replace(/\s+/g, ' ').trim();
      if (q.startsWith('INSERT INTO ai_reminders')) { inserted.push(q); return [{ insertId: inserted.length }]; }
      if (q.includes('FROM ai_agent_settings')) return [[{ tools_config: null }]];
      if (q.startsWith('SELECT phone FROM users')) return [[{ phone: '15550001111' }]];
      return [[]];
    }
  };
  let calls = 0;
  const fetchImpl = async () => {
    calls++;
    if (calls === 1) {
      return { ok: true, status: 200, json: async () => ({ candidates: [{ content: { role: 'model', parts: [{ functionCall: { name: 'reminders', args: { action: 'create', title: 'test round17', remind_at: '2026-12-16T09:00:00+05:30' } } }] } }] }) };
    }
    return { ok: true, status: 200, json: async () => ({ candidates: [{ content: { role: 'model', parts: [{ text: 'Joke: teacher ne kaha, homework kahan hai? Student: sir, ghar par!' }] } }] }) };
  };
  const settings = { provider_priority: 'gemini', gemini_api_key: 'test-key', gemini_model: 'gemini-3.5-flash' };
  const directRemindersTool = { ...remindersTool, requires_confirmation: false };
  const reply = await dispatchLlmCascade(settings, 'sys', 'reminder laga do aur ek joke sunao', [], {
    userId: 1, db, callerRole: 'admin', agentMode: 'personal', conversationId: 9,
    callerPhone: '15550001111', scopedTools: [directRemindersTool], fetchImpl
  });
  assert.equal(calls, 2, 'completeness continuation must run');
  assert.match(reply, /Reminder Set/);
  assert.match(reply, /Joke:/);
  assert.equal(inserted.length, 1, 'reminder created exactly once');
});

test('completeness continuation NONE keeps direct reply untouched', async () => {
  const db = {
    async execute(sql) {
      const q = sql.replace(/\s+/g, ' ').trim();
      if (q.startsWith('INSERT INTO ai_reminders')) return [{ insertId: 1 }];
      if (q.includes('FROM ai_agent_settings')) return [[{ tools_config: null }]];
      if (q.startsWith('SELECT phone FROM users')) return [[{ phone: '15550001111' }]];
      return [[]];
    }
  };
  let calls = 0;
  const fetchImpl = async () => {
    calls++;
    if (calls === 1) {
      return { ok: true, status: 200, json: async () => ({ candidates: [{ content: { role: 'model', parts: [{ functionCall: { name: 'reminders', args: { action: 'create', title: 'solo', remind_at: '2026-12-16T09:00:00+05:30' } } }] } }] }) };
    }
    return { ok: true, status: 200, json: async () => ({ candidates: [{ content: { role: 'model', parts: [{ text: 'NONE' }] } }] }) };
  };
  const settings = { provider_priority: 'gemini', gemini_api_key: 'test-key', gemini_model: 'gemini-3.5-flash' };
  const directRemindersTool = { ...remindersTool, requires_confirmation: false };
  const reply = await dispatchLlmCascade(settings, 'sys', 'reminder laga do', [], {
    userId: 1, db, callerRole: 'admin', agentMode: 'personal', conversationId: 9,
    callerPhone: '15550001111', scopedTools: [directRemindersTool], fetchImpl
  });
  assert.match(reply, /Reminder Set/);
  assert.doesNotMatch(reply, /NONE/);
});