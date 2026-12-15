import test from 'node:test';
import assert from 'node:assert/strict';
import '../worker/system-tools/index.mjs';
import { gmailRulesTool } from '../worker/system-tools/gmail-rules.mjs';
import { normalizeRuleActionType } from '../worker/email-rules.mjs';

const db = { execute: async () => [[]] };
const prep = (userText, args = {}) =>
  gmailRulesTool.prepare({ action: 'create', ...args }, { db, userId: 1, userText });

test('slang action values from the LLM normalize to canonical actions', () => {
  assert.equal(normalizeRuleActionType('remove_from_inbox'), 'archive');
  assert.equal(normalizeRuleActionType('mark as seen'), 'mark_read');
  assert.equal(normalizeRuleActionType('notify me'), 'notify_owner');
  assert.equal(normalizeRuleActionType('pin'), 'star');
  assert.equal(normalizeRuleActionType('mark-important'), 'important');
  assert.equal(normalizeRuleActionType('move_to_label'), 'label');
  assert.equal(normalizeRuleActionType('delete'), null); // rules never delete
  assert.equal(normalizeRuleActionType('send_now'), null); // auto-send never allowed
  assert.equal(normalizeRuleActionType(''), null);
});

test('Hinglish slang rule requests stage a draft instead of asking to rephrase', async () => {
  const cases = [
    ['bhai github wale mail inbox me ghusne mat de, sidha hata diya kar', {}, 'archive'],
    ['promo mails ko padha hua dikha diya kar', { action_type: 'mark as seen' }, 'mark_read'],
    ['canva ke mail aaye to mujhe bata diya kar', { action_type: 'notify me' }, 'notify_owner'],
    ['swiggy wale mail uda diya kar inbox se', { action_type: 'remove_from_inbox' }, 'archive'],
    ['boss ke mail upar pin kar diya kar', { action_type: 'pin' }, 'star'],
    ['client ke mail ka jawab draft bana diya kar', {}, 'draft_reply'],
    ['zomato mail ko khana folder me daal de', { action_type: 'move_to_label', action_value: 'Khana' }, 'label'],
    ['bank alerts ko zaroori mark kar de', {}, 'important'],
  ];
  for (const [text, args, expected] of cases) {
    const r = await prep(text, args);
    assert.equal(r.error, undefined, `${text} -> ${r.error}`);
    assert.equal(r.preparedArgs.action_type, expected, text);
    assert.ok(r.preparedArgs.name && r.preparedArgs.condition_text, text);
  }
});

test('genuinely empty rule request still asks one honest question', async () => {
  const r = await prep('ek rule banao');
  assert.ok(r.error);
  assert.doesNotMatch(r.error, /action_type|condition_text|gmail_rules/i);
});

test('Flaw 6 regression: rule creation auto-derives name & condition_text without a second LLM call', async () => {
  let fetchCalled = false;
  const origFetch = globalThis.fetch;
  globalThis.fetch = async () => { fetchCalled = true; throw new Error('Should not call LLM'); };
  try {
    const r = await gmailRulesTool.prepare(
      { action: 'create', action_type: 'archive', include_patterns: ['newsletter@example.com'] },
      {
        db: { execute: async () => [[]] },
        userId: 1,
        agentMode: 'personal',
        isAdminCaller: true,
        userText: 'newsletter@example.com wale mail archive kar do',
        aiSettings: { groq_api_key: 'gsk-test' },
      }
    );
    assert.equal(r.error, undefined);
    assert.ok(r.preparedArgs.name && r.preparedArgs.condition_text);
    assert.equal(fetchCalled, false, 'Must not make a second LLM call for name/condition_text');
  } finally {
    globalThis.fetch = origFetch;
  }
});