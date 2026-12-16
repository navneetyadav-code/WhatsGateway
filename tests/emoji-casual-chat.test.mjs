import test from 'node:test';
import assert from 'node:assert/strict';
import { buildPersonalPrompt } from '../worker/engine-personal.mjs';
import { buildSupportPrompt } from '../worker/engine-support.mjs';

// Regression (2026-12-15 live test): an emoji-only message got an
// information-refusal reply instead of a friendly casual response.
test('personal prompt: emoji-only / casual chat is never a refusal', () => {
  for (const opts of [
    { isAdminCaller: true, ownerName: 'Navneet', availableTools: [] },
    { isAdminCaller: false, ownerName: 'Navneet', callerPhone: '910000000000', availableTools: [] },
    // Custom internal prompt must not drop the casual-chat rule.
    { isAdminCaller: true, ownerName: 'Navneet', availableTools: [], internalPrompt: 'Be brief.' },
  ]) {
    const prompt = buildPersonalPrompt('', opts);
    assert.match(prompt, /emoji-only/i);
    assert.match(prompt, /never (reply with )?a refusal/i);
    assert.match(prompt, /casual/i);
  }
});

test('support prompt: emoji-only / greeting is not a knowledge-base refusal', () => {
  const prompt = buildSupportPrompt('', [], {});
  assert.match(prompt, /emoji-only/i);
  assert.match(prompt, /never (reply with )?a refusal/i);
  const custom = buildSupportPrompt('', [], { internalPrompt: 'Be brief.' });
  assert.match(custom, /emoji-only/i);
});