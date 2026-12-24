import test from 'node:test';
import assert from 'node:assert/strict';
import { buildPersonalPrompt } from '../worker/engine-personal.mjs';
import { buildPromptWithRag } from '../worker/ai-agent.mjs';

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

test('prompt facade: emoji-only / greeting is never a refusal, even for a legacy support claim', () => {
  for (const agentMode of ['personal', 'support']) {
    const { systemPrompt } = buildPromptWithRag('', [], '😊', {
      agentMode, ownerName: 'Navneet', isAdminCaller: false, availableTools: []
    });
    assert.match(systemPrompt, /emoji-only/i);
    assert.match(systemPrompt, /never (reply with )?a refusal/i);
  }
});