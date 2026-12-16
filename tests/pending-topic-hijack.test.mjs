import test from 'node:test';
import assert from 'node:assert/strict';
import {
  handlePendingClarificationOrHelp,
  CLARIFICATION_TOOL_SLUG,
} from '../worker/pending-clarification.mjs';
import { detectIntents, composeSkillsAndTools } from '../worker/intent-router.mjs';

// Regression: 2026-12-15 live test, a pending draft/selection hijacked new
// topics. A clarification trapped every unresolved reply with a re-prompt,
// detectIntents labelled every message action_confirmation, and the pending
// directive had no new-topic escape.

const candidates = [
  { name: 'Shivam Kumar', phone_masked: '******6092', phone_digits: '919999996092' },
  { name: 'Shivam Singh', phone_masked: '******1234', phone_digits: '918888881234' },
];

function clarificationPending() {
  return {
    id: 7,
    status: 'pending',
    action_code: 'ACT-ABC123',
    tool_slug: CLARIFICATION_TOOL_SLUG,
    tool_arguments: JSON.stringify({ raw_name: 'Shivam', message: 'hi', candidates, agent_mode: 'personal' }),
    preview_summary: 'Which Shivam?',
  };
}

const explodingDb = {
  execute: async () => { throw new Error('db must not be touched on fall-through'); },
};

test('clarification does not trap a new topic', async () => {
  for (const text of [
    'aaj ka mail summary batao',
    'kal subah 7 baje reminder laga do',
    'hello, kya haal hai',
    'what is the weather today?',
  ]) {
    const res = await handlePendingClarificationOrHelp({
      db: explodingDb,
      userId: 1,
      conversationId: 2,
      activeAgentMode: 'personal',
      pendingAction: clarificationPending(),
      consolidatedText: text,
    });
    assert.equal(res.handled, false, text);
  }
});

test('clarification vague pick falls through to the LLM, never guesses', async () => {
  const res = await handlePendingClarificationOrHelp({
    db: explodingDb,
    userId: 1,
    conversationId: 2,
    activeAgentMode: 'personal',
    pendingAction: clarificationPending(),
    consolidatedText: 'jo Delhi wala hai wahi',
  });
  assert.equal(res.handled, false);
});

test('clarification cancel still handled deterministically', async () => {
  const calls = [];
  const db = { execute: async (sql, params) => { calls.push([sql, params]); return [{}]; } };
  const res = await handlePendingClarificationOrHelp({
    db,
    userId: 1,
    conversationId: 2,
    activeAgentMode: 'personal',
    pendingAction: clarificationPending(),
    consolidatedText: 'nahi rehne do',
  });
  assert.equal(res.handled, true);
  assert.match(res.replyText, /Cancelled/);
  assert.equal(calls.length, 1);
});

test('pending action alone does not label a message as confirmation', async () => {
  const intents = await detectIntents('aaj ka mail summary batao', {
    pendingAction: { action_code: 'ACT-XYZ789', tool_slug: 'send_whatsapp' },
  });
  assert.deepEqual(intents, ['tool_invocation']);
});

test('pending draft directive carries the topic guard', () => {
  const { skillDirectives, filteredTools } = composeSkillsAndTools(['tool_invocation'], [], true, {
    agentMode: 'personal',
    callerRole: 'admin',
    userMessage: 'aaj ka mail summary batao',
    pendingAction: {
      action_code: 'ACT-XYZ789',
      tool_slug: 'send_whatsapp',
      tool_arguments: JSON.stringify({ recipient_name: 'Shivam', masked_phone: '******6092', message: 'hi' }),
      preview_summary: 'Draft to Shivam',
    },
  });
  const all = skillDirectives.join('\n');
  assert.match(all, /PENDING ACTION TOPIC GUARD/);
  assert.match(all, /new topic/i);
  assert.match(all, /leave it waiting untouched/);
  assert.ok(filteredTools.some((t) => t.tool_slug === 'confirm_pending_action'));
  assert.ok(filteredTools.some((t) => t.tool_slug === 'cancel_pending_action'));
});

test('clarification directive lists masked candidates, offers no confirm tool, leaks no digits', () => {
  const { skillDirectives, filteredTools } = composeSkillsAndTools(['tool_invocation'], [], true, {
    agentMode: 'personal',
    callerRole: 'admin',
    userMessage: 'aaj ka mail summary batao',
    pendingAction: clarificationPending(),
  });
  const all = skillDirectives.join('\n');
  assert.match(all, /PENDING CONTACT SELECTION/);
  assert.match(all, /Shivam Kumar \(\*\*\*\*\*\*6092\)/);
  assert.match(all, /PENDING ACTION TOPIC GUARD/);
  assert.ok(!all.includes('919999996092'), 'full phone digits must never enter the prompt');
  assert.ok(!filteredTools.some((t) => t.tool_slug === 'confirm_pending_action'));
  assert.ok(filteredTools.some((t) => t.tool_slug === 'cancel_pending_action'));
});