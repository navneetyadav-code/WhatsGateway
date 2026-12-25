import test from 'node:test';
import assert from 'node:assert/strict';
import { MessageDebouncer } from '../worker/chat-debouncer.mjs';

const wait = (ms) => new Promise((r) => setTimeout(r, ms));

test('rapid fragmented texts consolidate into one flush', async () => {
  const debouncer = new MessageDebouncer({ debounceMs: 400, maxWaitMs: 1500 });
  const flushes = [];
  const remoteJid = '15550001111@s.whatsapp.net';
  debouncer.enqueue(1, remoteJid, { text: 'when will my order come', id: 1 }, (res) => flushes.push(res));
  setTimeout(() => debouncer.enqueue(1, remoteJid, { text: '?' }, (res) => flushes.push(res)), 100);
  setTimeout(() => debouncer.enqueue(1, remoteJid, { text: 'need it urgent' }, (res) => flushes.push(res)), 200);
  await wait(900);
  assert.equal(flushes.length, 1, 'exactly one consolidated flush');
  assert.ok(flushes[0].consolidatedText.includes('when will my order come ?'));
  assert.ok(flushes[0].consolidatedText.includes('need it urgent'));
});

test('different users are isolated without crosstalk', async () => {
  const debouncer = new MessageDebouncer({ debounceMs: 400, maxWaitMs: 1500 });
  const flushes = {};
  debouncer.enqueue(1, 'userA@s.whatsapp.net', { text: 'Hello from User A' }, (res) => { flushes.a = res; });
  debouncer.enqueue(1, 'userB@s.whatsapp.net', { text: 'Hello from User B' }, (res) => { flushes.b = res; });
  await wait(700);
  assert.equal(flushes.a?.consolidatedText, 'Hello from User A');
  assert.equal(flushes.b?.consolidatedText, 'Hello from User B');
});

test('group chat: different participants never merge, same sender fragments merge', async () => {
  const group = new MessageDebouncer({ debounceMs: 60, maxWaitMs: 300 });
  const flushes = [];
  const g = '120363@g.us';
  group.enqueue(1, g, { text: 'Alice: delete my file', participant: '111@s.whatsapp.net' }, (r) => flushes.push(['A', r.consolidatedText]));
  group.enqueue(1, g, { text: 'Bob: send money instead', participant: '222:3@s.whatsapp.net' }, (r) => flushes.push(['B', r.consolidatedText]));
  group.enqueue(1, g, { text: 'please', participant: '111:9@s.whatsapp.net' }, (r) => flushes.push(['A2', r.consolidatedText]));
  group.enqueue(1, g, { text: '?', participant: '333@s.whatsapp.net' }, (r) => flushes.push(['C', r.consolidatedText]));
  await wait(300);
  const byTag = Object.fromEntries(flushes);
  assert.equal(flushes.length, 3);
  assert.equal(byTag.A, 'Alice: delete my file\nplease');
  assert.equal(byTag.B, 'Bob: send money instead');
  assert.equal(byTag.C, '?');
});
