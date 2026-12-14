import test from 'node:test';
import assert from 'node:assert/strict';
import { scoreToolRelevance, getRelevantTrainingExamples, composeSkillsAndTools } from '../worker/intent-router.mjs';

// Regression: commit dd4e4cb spliced the pending-WhatsApp-draft directive
// (referencing undefined `pa`/`skillDirectives`) into both scoring
// functions. Any non-exact token threw ReferenceError and killed the AI turn.

test('scoreToolRelevance handles non-exact tokens without throwing', () => {
  const score = scoreToolRelevance(['remind'], {
    display_name: 'Reminder',
    tool_slug: 'reminders',
    description: 'set reminder alerts'
  });
  assert.equal(typeof score, 'number');
  assert.ok(score > 0, 'substring match should score above zero');
});

test('getRelevantTrainingExamples handles non-matching query without throwing', async () => {
  const db = {
    execute: async () => [[{
      id: 1,
      example_type: 'chat',
      user_prompt: 'hello there friend',
      assistant_response: 'hi',
      category: 'greet'
    }]]
  };
  const result = await getRelevantTrainingExamples(db, 999002, 'remind me tomorrow');
  assert.ok(Array.isArray(result));
});

test('composeSkillsAndTools still emits pending WhatsApp draft directive', () => {
  const { skillDirectives } = composeSkillsAndTools(['general_assistant'], [], true, {
    callerRole: 'admin',
    pendingAction: {
      tool_slug: 'send_whatsapp',
      action_code: 'ACT-TEST01',
      tool_arguments: JSON.stringify({ recipient_name: 'Anshu 01', masked_phone: '91******6177', message: 'hii' }),
      preview_summary: 'Send WhatsApp to Anshu 01'
    }
  });
  assert.ok(skillDirectives.some(d => d.includes('PENDING WHATSAPP DRAFT (ACT-TEST01)')));
  assert.ok(skillDirectives.some(d => d.includes('confirm_pending_action')));
});
