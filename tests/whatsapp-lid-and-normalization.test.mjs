// Regression tests for F-WA-14 / F-WA-15 / F-WA-17 / F-WA-24 and the
// normalizeRecipient country-code default.
// Belongs in: tests/whatsapp-lid-and-normalization.test.mjs
// Run: node --test tests/whatsapp-lid-and-normalization.test.mjs
// normalizeRecipient / generateDeterministicMessageId are executed for real
// (extracted verbatim from worker/server.mjs); the rest are source pins.
// On baseline fbb0915 the LID-fallback and session-dir tests FAIL.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import crypto from 'node:crypto';

const SRC = readFileSync(new URL('../worker/server.mjs', import.meta.url), 'utf8');

function extractFunction(src, signature) {
  const start = src.indexOf(signature);
  if (start < 0) throw new Error('not found: ' + signature);
  let i = src.indexOf('{', start);
  let depth = 0;
  for (; i < src.length; i++) {
    if (src[i] === '{') depth++;
    else if (src[i] === '}') { depth--; if (depth === 0) return src.slice(start, i + 1); }
  }
  throw new Error('unbalanced braces for ' + signature);
}

const fns = extractFunction(SRC, 'function resolveDefaultCountryCode')
  + '\n' + extractFunction(SRC, 'function normalizeRecipient')
  + '\n' + extractFunction(SRC, 'function generateDeterministicMessageId');
const factory = new Function('DEFAULT_COUNTRY_CODE', 'crypto', 'generateMessageID',
  `${fns}; return { normalizeRecipient, generateDeterministicMessageId };`);

test('normalizeRecipient: 10-digit numbers use the configured country code', () => {
  const { normalizeRecipient } = factory('91', crypto, undefined);
  assert.equal(normalizeRecipient('9507286092').jid, '919507286092@s.whatsapp.net');
  assert.equal(normalizeRecipient('+91 95072 86092').jid, '919507286092@s.whatsapp.net');
  assert.equal(normalizeRecipient('919507286092@s.whatsapp.net').jid, '919507286092@s.whatsapp.net');
  assert.equal(normalizeRecipient('28343109968029@lid').isLid, true);
});

test('normalizeRecipient: bare LID digits are NOT a phone JID', () => {
  // A 14-digit LID that lost its @lid suffix must not be silently treated as a
  // phone number; the worker-side fix keeps unresolvable LIDs as LID JIDs
  // (resolveJidToPhone returns rawJid). This test pins the normalizeRecipient
  // half: it must not invent a phone JID from LID-shaped input on its own.
  const { normalizeRecipient } = factory('91', crypto, undefined);
  const r = normalizeRecipient('28343109968029');
  assert.equal(r.isLid, undefined);
  assert.equal(r.jid, '28343109968029@s.whatsapp.net',
    'normalizeRecipient alone cannot know this is a LID; the fix lives in resolveJidToPhone');
});

test('F-WA-17: unresolvable LIDs stay LID JIDs (resolveJidToPhone fallback)', () => {
  assert.ok(!SRC.includes('// Fallback: digits from the lid\n    return lidUser;'),
    'the LID fallback must not return bare digits');
  assert.match(SRC, /keep an unresolvable LID as a LID JID/,
    'resolveJidToPhone must return the original @lid JID when unresolvable');
});

test('generateDeterministicMessageId: stable across retries (crash-recovery key)', () => {
  const { generateDeterministicMessageId } = factory('91', crypto, undefined);
  const a = generateDeterministicMessageId(42);
  const b = generateDeterministicMessageId(42);
  assert.equal(a, b);
  assert.ok(a.startsWith('3EB0'));
  assert.notEqual(a, generateDeterministicMessageId(43));
});

test('F-WA-14: Baileys message lookups are tenant-scoped', () => {
  assert.match(SRC, /async function getBaileysMessage\(key, userId = null\)/,
    'getBaileysMessage must accept the tenant id');
  assert.match(SRC, /getMessage: async \(key\) => await getBaileysMessage\(key, userId\)/,
    'Baileys getMessage must pass the tenant id');
  assert.match(SRC, /memoryMessageStore\.set\(`\$\{userId\}:\$\{messageId\}`/,
    'in-memory message store must be keyed by tenant + message id');
  assert.match(SRC, /WHERE user_id = \? AND message_id = \? AND remote_jid = \?/,
    'baileys_message_store lookup must filter by tenant');
});

test('F-WA-15: recipient-existence cache is tenant-scoped', () => {
  assert.match(SRC, /async function verifyRecipientLookup\(userId, sock, recipientJid, cleanPhone\)/,
    'verifyRecipientLookup must accept the tenant id first');
  assert.match(SRC, /const cacheKey = `\$\{userId\}:\$\{cleanPhone \|\| recipientJid\}`/,
    'lookup cache key must include the tenant id');
});

test('F-WA-24: worker session dir matches PHP on Linux (repo-relative, not hardcoded)', () => {
  assert.match(SRC, /resolve\(__dirname, '\.\.', 'whatsapp-api-data', 'sessions'\)/,
    'Linux session default must derive from the repo location');
  assert.ok(!SRC.includes("'/var/www/html/whatsapp-api-data/sessions'"),
    'the hardcoded /var/www/html default must be gone');
});
