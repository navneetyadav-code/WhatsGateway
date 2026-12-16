import assert from 'node:assert/strict';
import { detectActionClaim, fakeDraftVerdict } from '../worker/fake-draft-guard.mjs';

let passed = 0;
function check(name, fn) {
  fn();
  passed++;
  console.log(`ok - ${name}`);
}

// The observed live bug shape: invented draft + confirmation ask, no tool ran.
check('fake WhatsApp draft format is flagged', () => {
  const reply = '📱 *WhatsApp Draft*\n• *To:* Shivam\n\n*Message:*\nHi\n\nReply *Yes* / *Send* to confirm, or *Cancel* to discard.';
  assert.ok(detectActionClaim(reply));
  assert.equal(fakeDraftVerdict(reply, { executedMutatingTools: 0, toolsAvailable: true }).action, 'retry');
});

check('Hinglish draft-ready + yes bolo claim is flagged', () => {
  const reply = 'Draft ready hai Shivam ke liye. Yes bolo toh bhej deta hoon.';
  assert.ok(detectActionClaim(reply));
});

check('sent claim is flagged', () => {
  assert.ok(detectActionClaim('Message bhej diya Shivam ko.'));
  assert.ok(detectActionClaim("I've sent the email."));
});

check('second fake claim after retry falls back', () => {
  const reply = 'Draft bana diya hai, reply Yes to confirm or Cancel.';
  assert.equal(
    fakeDraftVerdict(reply, { executedMutatingTools: 0, toolsAvailable: true, alreadyRetried: true }).action,
    'fallback'
  );
});

check('real tool execution passes', () => {
  const reply = 'Draft ready hai. Reply Yes to confirm, or Cancel to discard.';
  assert.equal(fakeDraftVerdict(reply, { executedMutatingTools: 1, toolsAvailable: true }).action, 'pass');
});

check('pre-existing pending action passes (re-presenting a real draft)', () => {
  const reply = 'Draft ready hai. Reply Yes to confirm, or Cancel to discard.';
  assert.equal(
    fakeDraftVerdict(reply, { executedMutatingTools: 0, toolsAvailable: true, hasPendingAction: true }).action,
    'pass'
  );
});

check('no tools available passes (support chat without actions)', () => {
  const reply = 'Draft ready hai, yes bolo toh bhej dun.';
  assert.equal(fakeDraftVerdict(reply, { executedMutatingTools: 0, toolsAvailable: false }).action, 'pass');
});

check('plain chat / joke / writing help is not flagged', () => {
  assert.equal(detectActionClaim('Ek joke suno: teacher ne kaha...'), null);
  assert.equal(detectActionClaim('Yeh raha tumhara likha hua text: "Kal meeting hai, time par aana."'), null);
  assert.equal(detectActionClaim('Kal subah 9 baje meeting hai, yaad rakhna.'), null);
});

check('negated claims are honest, not flagged', () => {
  assert.equal(detectActionClaim('Draft ready nahi hai abhi, pehle naam confirm karo.'), null);
  assert.equal(detectActionClaim('Message bhej nahi diya, kuch galat ho gaya.'), null);
});

check('asking a clarifying question is not flagged', () => {
  assert.equal(detectActionClaim('Kaun se Shivam ko bhejna hai? Do contacts hain is naam ke.'), null);
});

console.log(`\n${passed} passed`);

// --- Integration: dispatcher forces a real tool call / honest fallback ---
import { dispatchLlmCascade } from '../worker/llm-dispatcher.mjs';
import { sendWhatsappTool } from '../worker/system-tools/send-whatsapp.mjs';

function mockDb() {
  return {
    execute: async (sql) => {
      if (sql.includes('FROM ai_agent_settings')) return [[{ tools_config: null }]];
      if (sql.includes('FROM contacts')) {
        return [[{ id: 37, user_id: 1, name: 'Anshu 01', phone: '+910000000001', normalized_phone: '+910000000001', opt_in: 1, notes: '' }]];
      }
      if (sql.includes('INSERT INTO ai_pending_actions')) return [{ insertId: 101 }];
      return [{ affectedRows: 1 }];
    }
  };
}
const geminiText = (text) => ({
  ok: true, status: 200,
  json: async () => ({ candidates: [{ content: { role: 'model', parts: [{ text }] } }] })
});
const settings = { provider_priority: 'gemini', gemini_api_key: 'test-key', gemini_model: 'gemini-3.5-flash' };
const ctx = (fetchImpl) => ({
  userId: 1, db: mockDb(), callerRole: 'admin', agentMode: 'personal',
  conversationId: 9, scopedTools: [sendWhatsappTool], fetchImpl
});

{
  let calls = 0;
  const fetchImpl = async () => {
    calls++;
    if (calls === 1) return geminiText('📱 *WhatsApp Draft*\n• *To:* Anshu\n\n*Message:*\nHi\n\nReply *Yes* / *Send* to confirm, or *Cancel* to discard.');
    return {
      ok: true, status: 200,
      json: async () => ({ candidates: [{ content: { role: 'model', parts: [{ functionCall: { name: 'send_whatsapp', args: { recipient_name: 'Anshu', message: 'Hi' } } }] } }] })
    };
  };
  const reply = await dispatchLlmCascade(settings, 'sys', 'Anshu ko hi bolo', [], ctx(fetchImpl));
  assert.equal(calls, 2, 'fake draft must trigger exactly one corrective retry');
  assert.match(reply, /WhatsApp Draft/);
  assert.match(reply, /Anshu 01/, 'retry must produce the REAL staged draft');
  passed++; console.log('ok - integration: fake draft retry forces real tool call');
}

{
  let calls = 0;
  const fetchImpl = async () => { calls++; return geminiText('Draft ready hai. Yes bolo toh bhej deta hoon.'); };
  const reply = await dispatchLlmCascade(settings, 'sys', 'Anshu ko hi bolo', [], ctx(fetchImpl));
  assert.equal(calls, 2);
  assert.doesNotMatch(reply, /Draft ready/);
  assert.match(reply, /stage nahi kar paya/);
  passed++; console.log('ok - integration: repeated fake draft becomes honest fallback');
}

console.log(`\n${passed} passed (incl. integration)`);