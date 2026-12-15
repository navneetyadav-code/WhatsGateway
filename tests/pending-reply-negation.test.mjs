import test from 'node:test';
import assert from 'node:assert/strict';
import {
  classifyPendingReply,
  isPendingConfirmReply,
  isPendingCancelReply,
} from '../worker/pending-clarification.mjs';

// Regression: 2026-12-15 live test, "nahi rehne do" confirmed a pending
// action because the old exact-phrase cancel matcher missed the combined
// phrase and the LLM path treated it as approval. Negation must never confirm.

test('combined negation cancel phrases cancel', () => {
  for (const phrase of [
    'nahi rehne do',
    'nahi, rehne do',
    'rehne do yaar',
    'arre mat bhejo',
    'cancel kar do',
    'cancel kar do yaar',
    'rehne do bhai please',
    'cancel karo',
    'nahi chahiye',
    'nahi karna',
    'mat karo',
    'chhod do',
    'band karo',
    'no cancel',
    '\u0928\u0939\u0940\u0902 \u0930\u0939\u0928\u0947 \u0926\u094b',
  ]) {
    assert.equal(classifyPendingReply(phrase), 'cancel', phrase);
    assert.equal(isPendingCancelReply(phrase), true, phrase);
    assert.equal(isPendingConfirmReply(phrase), false, phrase);
  }
});

test('bare negations cancel, bare affirmations confirm', () => {
  for (const phrase of ['nahi', 'nhi', 'no', 'nope', 'cancel', 'mat bhejo', 'rehne do']) {
    assert.equal(classifyPendingReply(phrase), 'cancel', phrase);
  }
  for (const phrase of ['yes', 'haan', 'haan!', 'ok', 'theek hai', 'bhej do', 'kar do']) {
    assert.equal(classifyPendingReply(phrase), 'confirm', phrase);
  }
});

test('combined affirmations confirm', () => {
  for (const phrase of ['haan bhej do', 'ok bhej do', 'yes send', 'ji haan', 'bhej do na', 'theek hai bhej do']) {
    // "ji haan" is not in the anchored pattern; it must at worst be undecided, never cancel.
    assert.notEqual(classifyPendingReply(phrase), 'cancel', phrase);
  }
  for (const phrase of ['haan bhej do', 'ok bhej do', 'yes send', 'bhej do na', 'theek hai bhej do']) {
    assert.equal(classifyPendingReply(phrase), 'confirm', phrase);
  }
});

test('negation-bearing edits are never confirm', () => {
  for (const phrase of [
    'nahi dusra wala bhejo',
    'nahi 5 baje kar do',
    'mat bhejo pehle change karo',
    'no change the subject',
  ]) {
    assert.notEqual(classifyPendingReply(phrase), 'confirm', phrase);
    assert.equal(isPendingConfirmReply(phrase), false, phrase);
  }
});

test('negated cancel is neither confirm nor cancel', () => {
  assert.equal(classifyPendingReply('cancel mat karo'), null);
  assert.equal(classifyPendingReply('mat cancel karo'), null);
});

test('long or unrelated replies are undecided', () => {
  assert.equal(classifyPendingReply('kal subah mujhe office jana hai isliye jaldi utha dena please'), null);
  assert.equal(classifyPendingReply('hello'), null);
  assert.equal(classifyPendingReply(''), null);
  assert.equal(classifyPendingReply('aaj ka mail summary batao'), null);
});
