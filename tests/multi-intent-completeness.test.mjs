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