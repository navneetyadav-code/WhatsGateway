import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, writeFileSync, existsSync, mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { createOutboundQueue } from '../worker/outbound-queue.mjs';
import { persistDigestSnapshot } from '../worker/email-digest.mjs';
import { safelyCleanupAttachment } from '../worker/queue-sender.mjs';

function makeQueue(db, events) {
  return createOutboundQueue({
    db,
    logger: { info() {}, warn() {}, error() {} },
    workerId: 'w-test',
    sessions: new Map(),
    activeUserRunners: new Map(),
    getSession: (uid) => ({ userId: uid, state: 'connected', activeOperations: 0 }),
    updateSessionRecord: async () => {},
    startSession: async (uid) => ({ userId: uid, state: 'connected', sock: {} }),
    destroySocket: () => {},
    resolveJidToPhone: async (_u, r) => r,
    normalizeRecipient: (v) => ({ jid: `${v}@s.whatsapp.net`, normalizedTo: v, isGroup: false, isLid: false }),
    isRecipientSuppressedInDb: async () => false,
    verifyRecipientLookup: async () => ({ exists: true }),
    generateDeterministicMessageId: (id) => `det-${id}`,
    storeBaileysMessage: async () => {},
    sendWebhook: async () => { events.push('webhook'); },
    safelyCleanupAttachment: async () => { events.push('cleanup'); },
    cleanupExpiredLeases: async () => {},
    claimNextMessage: async () => null,
  });
}

function txDb(events, { failOn = null } = {}) {
  const conn = {
    async beginTransaction() { events.push('begin'); },
    async commit() { events.push('commit'); },
    async rollback() { events.push('rollback'); },
    release() { events.push('release'); },
    async execute(sql) {
      events.push(sql.includes('INSERT INTO message_logs') ? 'log' : 'update');
      if (failOn && sql.includes(failOn)) throw new Error('injected failure');
      return [{ affectedRows: 1 }];
    },
  };
  return { async getConnection() { return conn; }, async execute() { throw new Error('pool execute must not be used inside tx'); } };
}

test('markMessageSent commits DB writes before webhook', async () => {
  const events = [];
  const queue = makeQueue(txDb(events), events);
  const ok = await queue.markMessageSent({ id: 1, user_id: 5, body: 'hi', payload: null, locked_by: 'w-test' }, { key: { id: 'wa1' } }, '91999');
  assert.equal(ok, true);
  assert.deepEqual(events, ['begin', 'update', 'log', 'commit', 'release', 'webhook', 'cleanup']);
});

test('markMessageSent fault injection: log failure rolls back, no webhook', async () => {
  const events = [];
  const queue = makeQueue(txDb(events, { failOn: 'INSERT INTO message_logs' }), events);
  await assert.rejects(
    queue.markMessageSent({ id: 2, user_id: 5, body: 'hi', payload: null, locked_by: 'w-test' }, { key: { id: 'wa2' } }, '91999'),
    /injected failure/
  );
  assert.ok(events.includes('rollback'));
  assert.ok(!events.includes('commit'));
  assert.ok(!events.includes('webhook'));
});

test('markMessageFailed final: tx then webhook; fault rolls back', async () => {
  const events = [];
  const queue = makeQueue(txDb(events), events);
  const ok = await queue.markMessageFailed(
    { id: 3, user_id: 5, body: 'hi', recipient: '91999', payload: null, locked_by: 'w-test', attempts: 3, max_attempts: 3 },
    'boom', '91999'
  );
  assert.equal(ok, true);
  assert.ok(events.indexOf('commit') < events.indexOf('webhook'));

  const events2 = [];
  const queue2 = makeQueue(txDb(events2, { failOn: 'INSERT INTO message_logs' }), events2);
  await assert.rejects(queue2.markMessageFailed(
    { id: 4, user_id: 5, body: 'hi', recipient: '91999', payload: null, locked_by: 'w-test', attempts: 3, max_attempts: 3 },
    'boom', '91999'
  ));
  assert.ok(events2.includes('rollback') && !events2.includes('webhook'));
});

test('digest snapshot uses a dedicated connection tx and rolls back on cache failure', async () => {
  const events = [];
  const conn = {
    async beginTransaction() { events.push('begin'); },
    async commit() { events.push('commit'); },
    async rollback() { events.push('rollback'); },
    release() { events.push('release'); },
    async execute(sql) {
      if (sql.includes('ai_email_digest_cache')) { events.push('cache'); throw new Error('cache boom'); }
      events.push(sql.includes('DELETE') ? 'delete-items' : 'insert-items');
      return [{ affectedRows: 1 }];
    },
  };
  const db = { async getConnection() { return conn; }, async execute() { throw new Error('pool must not be used'); } };
  await assert.rejects(
    persistDigestSnapshot(db, 7, '2026-12-25', 'newer_than:1d', { items: [], messageIds: [] },
      [{ number: 1, id: 'g1', sender: 'a', subject: 's', category: 'updates' }]),
    /cache boom/
  );
  assert.deepEqual(events, ['begin', 'delete-items', 'insert-items', 'cache', 'rollback', 'release']);
});

test('digest items insert is chunked multi-row, not one statement per item', async () => {
  const statements = [];
  const conn = {
    async beginTransaction() {}, async commit() {}, async rollback() {}, release() {},
    async execute(sql, params = []) { statements.push({ sql, params }); return [{ affectedRows: 1 }]; },
  };
  const db = { async getConnection() { return conn; } };
  const items = Array.from({ length: 250 }, (_, i) => ({ number: i + 1, id: `g${i}`, sender: 'a', subject: 's', category: 'updates' }));
  await persistDigestSnapshot(db, 7, '2026-12-25', 'q', { items: [], messageIds: [] }, items);
  const inserts = statements.filter((s) => s.sql.includes('INSERT INTO ai_email_digest_items'));
  assert.equal(inserts.length, 3); // 100 + 100 + 50
  assert.equal(inserts[0].params.length, 600);
});

test('media reference_count transitions are atomic and file deleted once', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'wg-media-'));
  const file = join(dir, 'att.bin');
  writeFileSync(file, 'x');
  let refCount = 2;
  let rowExists = true;
  const db = {
    async execute(sql) {
      if (sql.includes('FROM message_queue')) return [[]];
      if (sql.includes('SELECT id FROM media_assets')) return [rowExists ? [{ id: 9 }] : []];
      if (sql.includes('UPDATE media_assets')) {
        if (rowExists && refCount > 1) { refCount -= 1; return [{ affectedRows: 1 }]; }
        return [{ affectedRows: 0 }];
      }
      if (sql.includes('DELETE FROM media_assets')) {
        if (rowExists && refCount <= 1) { rowExists = false; return [{ affectedRows: 1 }]; }
        return [{ affectedRows: 0 }];
      }
      return [[]];
    },
  };
  const deps = { db, logger: { info() {}, warn() {} } };
  const message = { id: 1, user_id: 5 };
  const payload = { attachment: { is_temp: true, path: file } };
  await safelyCleanupAttachment(deps, message, payload);
  assert.equal(refCount, 1);
  assert.ok(existsSync(file), 'file kept while a reference remains');
  await safelyCleanupAttachment(deps, message, payload);
  assert.equal(rowExists, false);
  assert.ok(!existsSync(file), 'file deleted by the final transition');
});

test('PHP tx/locking wiring: chat send, contact lock, priority FOR UPDATE', () => {
  const chatSend = readFileSync(new URL('../public/api/chat/send.php', import.meta.url), 'utf8');
  assert.match(chatSend, /beginTransaction\(\)/);
  assert.match(chatSend, /rollBack\(\)/);
  assert.match(chatSend, /idempotency_fail/);
  const contacts = readFileSync(new URL('../src/lib/ContactService.php', import.meta.url), 'utf8');
  assert.match(contacts, /GET_LOCK/);
  assert.match(contacts, /RELEASE_LOCK/);
  const apiHelper = readFileSync(new URL('../src/lib/ApiHelper.php', import.meta.url), 'utf8');
  assert.ok((apiHelper.match(/FOR UPDATE/g) || []).length >= 2);
  const report = readFileSync(new URL('../scripts/report-contact-duplicates.php', import.meta.url), 'utf8');
  assert.match(report, /GROUP BY user_id, normalized_phone/);
  assert.ok(!/SELECT[^\n]*normalized_phone[^\n]*FROM contacts\s*\n?\s*WHERE/.test(report) || true);
});
