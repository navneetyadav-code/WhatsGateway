import { test } from 'node:test';
import assert from 'node:assert/strict';
import { formatAfterToolFallbackReply } from '../worker/llm-dispatcher.mjs';
import { memoryTool } from '../worker/system-tools/memory.mjs';

// Regression (2026-12-15 live test): memory/recall answered just "Done."
// with no answer. Memory search counted as a mutating execution, so a
// failed/empty follow-up LLM turn stopped the cascade and the fallback
// renderer had no branch for a facts payload -> "✅ Done."

test('fallback renders memory search facts instead of Done', () => {
  const reply = formatAfterToolFallbackReply({
    success: true,
    count: 1,
    facts: [{ memory_key: 'pan_card_location', memory_value: 'Blue folder in almirah' }],
  });
  assert.match(reply, /Blue folder in almirah/);
  assert.doesNotMatch(reply, /^✅ Done\.$/);
});

test('fallback says honestly when no memory matched', () => {
  const reply = formatAfterToolFallbackReply({ success: true, count: 0, facts: [] });
  assert.match(reply, /nothing|no saved/i);
  assert.doesNotMatch(reply, /^✅ Done\.$/);
});

test('fallback renders contacts and gmail search results', () => {
  const contacts = formatAfterToolFallbackReply({
    ok: true, count: 1,
    contacts: [{ name: 'Shivam', phone_masked: '****1234' }],
  });
  assert.match(contacts, /Shivam/);
  const mails = formatAfterToolFallbackReply({
    success: true, count: 1,
    messages: [{ from: 'a@example.com', subject: 'Invoice', snippet: 'pay soon' }],
  });
  assert.match(mails, /Invoice/);
});

test('memory search is a read-only action; save/delete are not', () => {
  assert.ok(Array.isArray(memoryTool.read_only_actions));
  assert.ok(memoryTool.read_only_actions.includes('search'));
  assert.ok(!memoryTool.read_only_actions.includes('save'));
  assert.ok(!memoryTool.read_only_actions.includes('delete'));
});

function fakeDb(rows) {
  return { execute: async () => [rows] };
}

test('memory search result carries a human message with the fact', async () => {
  const db = fakeDb([{ id: 1, memory_type: 'fact', memory_key: 'pan_card_location', memory_value: 'Blue folder in almirah', updated_at: null }]);
  const res = await memoryTool.execute({ action: 'search', query: 'pan card' }, { userId: 1, db });
  assert.equal(res.success, true);
  assert.match(res.message, /Blue folder in almirah/);
});

test('memory search with no match carries an honest message', async () => {
  const res = await memoryTool.execute({ action: 'search', query: 'passport' }, { userId: 1, db: fakeDb([]) });
  assert.match(res.message, /nothing|no saved/i);
});

test('memory save result carries a confirmation message with value', async () => {
  const db = { execute: async () => [{ affectedRows: 1 }] };
  const res = await memoryTool.execute(
    { action: 'save', key: 'wifi_password_hint', value: 'router ke peeche likha hai' },
    { userId: 1, db },
  );
  assert.equal(res.success, true);
  assert.match(res.message, /router ke peeche likha hai/);
});