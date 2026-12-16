/**
 * Regression (2026-12-15 live bug): two contacts named Shivam, but the bot
 * staged a draft directly without asking which one. Root cause: prepare()
 * trusted an explicit phone / over-specific name supplied by the LLM from
 * conversation context, skipping the ambiguity check entirely.
 * Rule: an ambiguous contact must be asked about EVERY time unless the user
 * typed the number themselves or explicitly picked from the candidate list.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { sendWhatsappTool } from '../worker/system-tools/send-whatsapp.mjs';

const CONTACTS = [
  { id: 1, user_id: 7, name: 'Shivam Kumar', phone: '+919876500001', normalized_phone: '+919876500001', opt_in: 1, notes: '' },
  { id: 2, user_id: 7, name: 'Shivam Singh', phone: '+919876500002', normalized_phone: '+919876500002', opt_in: 1, notes: '' },
  { id: 3, user_id: 7, name: 'Priya', phone: '+919876500003', normalized_phone: '+919876500003', opt_in: 1, notes: '' },
];

function fakeDb(rows = CONTACTS) {
  return {
    async execute(sql, params = []) {
      if (/LIKE/i.test(sql)) {
        const term = String(params[1] || '').replace(/%/g, '').toLowerCase();
        return [rows.filter((r) =>
          r.name.toLowerCase().includes(term) ||
          r.phone.includes(term) ||
          r.normalized_phone.includes(term) ||
          String(r.notes || '').toLowerCase().includes(term))];
      }
      // getContactByPhone / getContactById equality lookups
      const vals = params.slice(1).map(String);
      return [rows.filter((r) =>
        vals.includes(r.normalized_phone) || vals.includes(r.phone) ||
        vals.includes(r.phone.replace(/\D/g, '')) || vals.includes(String(r.id)))];
    },
  };
}

const ctx = (extra = {}) => ({ userId: 7, db: fakeDb(), ...extra });

test('name-only ambiguous contact asks', async () => {
  const prep = await sendWhatsappTool.prepare(
    { recipient_name: 'Shivam', message: 'hi' },
    ctx({ userText: 'Shivam ko hi bolo' })
  );
  assert.equal(prep.ambiguous, true);
  assert.equal(prep.candidates.length, 2);
});

test('LLM-supplied phone from context does not skip ambiguity', async () => {
  const prep = await sendWhatsappTool.prepare(
    { recipient_name: 'Shivam', phone: '+919876500001', message: 'hi' },
    ctx({ userText: 'Shivam ko hi bolo' })
  );
  assert.equal(prep.ambiguous, true);
  assert.equal(prep.candidates.length, 2);
});

test('phone-only from context for a duplicated name asks', async () => {
  const prep = await sendWhatsappTool.prepare(
    { phone: '919876500001', message: 'hi' },
    ctx({ userText: 'usko hi bhej do' })
  );
  assert.equal(prep.ambiguous, true);
});

test('over-specific name invented from context is downgraded to what user said', async () => {
  const prep = await sendWhatsappTool.prepare(
    { recipient_name: 'Shivam Kumar', message: 'hi' },
    ctx({ userText: 'Shivam ko hi bolo' })
  );
  assert.equal(prep.ambiguous, true);
  assert.equal(prep.candidates.length, 2);
});

test('user typing the full number themselves goes direct', async () => {
  const prep = await sendWhatsappTool.prepare(
    { recipient_name: 'Shivam', phone: '+919876500001', message: 'hi' },
    ctx({ userText: '919876500001 par hi bhej do' })
  );
  assert.ok(prep.preparedArgs);
  assert.equal(prep.preparedArgs.phone, '919876500001');
});

test('explicit pick from candidate list goes direct', async () => {
  const prep = await sendWhatsappTool.prepare(
    { recipient_name: 'Shivam Kumar', phone: '+919876500001', message: 'hi' },
    ctx({ userText: '1', recipientExplicitlySelected: true })
  );
  assert.ok(prep.preparedArgs);
});

test('user saying the full distinguishing name goes direct', async () => {
  const prep = await sendWhatsappTool.prepare(
    { recipient_name: 'Shivam Kumar', message: 'hi' },
    ctx({ userText: 'Shivam Kumar ko hi bolo' })
  );
  assert.ok(prep.preparedArgs);
  assert.equal(prep.preparedArgs.recipient_name, 'Shivam Kumar');
});

test('unique contact with context phone still goes direct', async () => {
  const prep = await sendWhatsappTool.prepare(
    { recipient_name: 'Priya', phone: '+919876500003', message: 'hi' },
    ctx({ userText: 'Priya ko hi bolo' })
  );
  assert.ok(prep.preparedArgs);
});