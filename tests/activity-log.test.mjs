import test from 'node:test';
import assert from 'node:assert/strict';
import { initActivityLog, logBotActivity, flushBotActivity, _activityBufferSize } from '../worker/activity-log.mjs';

test('activity log buffers and batch-inserts without blocking', async () => {
  const calls = [];
  initActivityLog({ execute: async (sql, params) => { calls.push({ sql, params }); return [{}]; } });
  logBotActivity({ userId: 1, conversationId: 2, eventType: 'bot_reply', summary: 'hello' });
  logBotActivity({ userId: 1, eventType: 'tool_call', summary: 'gmail_daily_summary', durationMs: 42 });
  assert.equal(_activityBufferSize(), 2);
  const n = await flushBotActivity();
  assert.equal(n, 2);
  assert.match(calls[0].sql, /INSERT INTO bot_activity_logs/);
  assert.equal(calls[0].params.length, 16);
});

test('activity log never throws when db fails', async () => {
  initActivityLog({ execute: async () => { throw new Error('no table'); } });
  logBotActivity({ userId: 1, eventType: 'error', summary: 'x' });
  await flushBotActivity();
});
