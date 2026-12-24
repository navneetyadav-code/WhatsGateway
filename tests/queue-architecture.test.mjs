import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, writeFileSync, unlinkSync, existsSync } from 'node:fs';
import { join } from 'node:path';
import { tmpdir } from 'node:os';
import { claimNextMessage, safelyCleanupAttachment } from '../worker/queue-sender.mjs';
import { createOutboundQueue } from '../worker/outbound-queue.mjs';

const messageQueuePhp = readFileSync(new URL('../src/lib/MessageQueue.php', import.meta.url), 'utf8');
const forgotPasswordPhp = readFileSync(new URL('../src/pages/forgot-password.php', import.meta.url), 'utf8');
const sendApiPhp = readFileSync(new URL('../public/api/send.php', import.meta.url), 'utf8');
const initialMigrationSql = readFileSync(new URL('../migrations/001_initial_schema.sql', import.meta.url), 'utf8');
const canonicalSchemaSql = readFileSync(new URL('../schema.sql', import.meta.url), 'utf8');

test('Fix 2: schema and migrations contain priority, sleeping, and media_assets', () => {
  assert.ok(canonicalSchemaSql.length > 500, 'schema.sql must not be empty');
  assert.match(canonicalSchemaSql, /`sleeping`\s+tinyint\(1\)/, 'schema.sql must have sleeping column');
  assert.match(canonicalSchemaSql, /`priority`\s+(tinyint|int)/i, 'schema.sql must have priority column');
  assert.match(canonicalSchemaSql, /CREATE TABLE IF NOT EXISTS `media_assets`/, 'schema.sql must have media_assets table');
  assert.match(initialMigrationSql, /`sleeping`\s+tinyint\(1\)/, '001_initial_schema.sql must have sleeping column');
  assert.match(initialMigrationSql, /`priority`\s+(tinyint|int)/i, '001_initial_schema.sql must have priority column');
  assert.match(initialMigrationSql, /CREATE TABLE IF NOT EXISTS `media_assets`/, '001_initial_schema.sql must have media_assets table');
  assert.match(initialMigrationSql, /idx_message_queue_worker_priority/, '001_initial_schema.sql must index worker priority');
});

test('Fix 4: forgot-password removes hardcoded user_id = 1 fallback', () => {
  assert.doesNotMatch(forgotPasswordPhp, /\$userId\s*=\s*1;/, 'forgot-password.php must not assign fallback $userId = 1');
  assert.match(forgotPasswordPhp, /\$userId\s*=\s*null;/, 'forgot-password.php initializes $userId as null');
  assert.match(forgotPasswordPhp, /admin_email/, 'forgot-password.php queries admin session dynamically');
  assert.match(forgotPasswordPhp, /priority'\s*=>\s*10/, 'forgot-password.php marks OTP with high priority 10');
});

test('Phase 2 Problem A & B: queue claiming is atomic with FOR UPDATE SKIP LOCKED and priority order', async () => {
  const txSql = [];
  const db = {
    async getConnection() {
      return {
        async beginTransaction() { txSql.push('BEGIN'); },
        async execute(sql) {
          txSql.push(sql.replace(/\s+/g, ' ').trim());
          if (sql.includes('FOR UPDATE SKIP LOCKED')) return [[{ id: 1, priority: 10 }]];
          return [{ affectedRows: 1 }];
        },
        async commit() { txSql.push('COMMIT'); },
        async rollback() {},
        release() {},
      };
    }
  };
  const msg = await claimNextMessage({ db, logger: { warn() {} }, workerId: 'w-1' }, '1');
  assert.equal(msg.id, 1);
  assert.ok(txSql.includes('BEGIN') && txSql.includes('COMMIT'));
  assert.ok(txSql.some((s) => s.includes('FOR UPDATE SKIP LOCKED') && s.includes('ORDER BY priority DESC, available_at ASC, id ASC')));

  // Verify PHP layers populate priority properly
  assert.match(messageQueuePhp, /int \$priority = 5/, 'enqueue_message has priority parameter with default 5');
  assert.match(messageQueuePhp, /priority\)\s+VALUES \(\?, \?, \?, \?, \?, \?, \?, \?\)/, 'enqueue_message writes priority column');
  assert.doesNotMatch(messageQueuePhp, /campaign/, 'MessageQueue.php has no campaign code');
  assert.match(sendApiPhp, /\$priority = 5/, 'send.php default priority is 5');
  assert.match(sendApiPhp, /\$priority = 10/, 'send.php assigns priority 10 to high/urgent');
  assert.match(sendApiPhp, /\$priority = 1;/, 'send.php assigns priority 1 to low/bulk');
});

test('Phase 2 Problem C: disconnected sessions do not block worker (scheduled exponential retries)', async () => {
  const updates = [];
  const queue = createOutboundQueue({
    db: { async execute(sql, params) { updates.push({ sql, params }); return [{ affectedRows: 1 }]; } },
    logger: { info() {}, warn() {}, error() {} },
    workerId: 'w-c',
    sessions: new Map(),
    activeUserRunners: new Map(),
    getSession: () => ({}),
    updateSessionRecord: async () => {},
    startSession: async () => ({}),
    destroySocket: () => {},
    resolveJidToPhone: async (_u, r) => r,
    normalizeRecipient: (v) => ({ jid: v, normalizedTo: v }),
    isRecipientSuppressedInDb: async () => false,
    verifyRecipientLookup: async () => ({ exists: true }),
    generateDeterministicMessageId: (id) => `det-${id}`,
    storeBaileysMessage: async () => {},
    sendWebhook: async () => {},
    safelyCleanupAttachment: async () => {},
    cleanupExpiredLeases: async () => {},
    claimNextMessage: async () => null,
  });

  await queue.markMessageFailed({ id: 5, user_id: 1, attempts: 2, max_attempts: 5, body: 'hi', recipient: '15550001111' }, 'disconnected');
  assert.equal(updates[0].params[0], 'queued');
  assert.ok(updates[0].params[3] >= 10 && updates[0].params[3] <= 14);
});

test('Phase 2 Problem D: shared media is retained while queued messages or media_assets reference it', async () => {
  const tmpFile = join(tmpdir(), `wg-shared-${Date.now()}.png`);
  writeFileSync(tmpFile, 'png-bytes');
  try {
    const queries = [];
    const db = {
      async execute(sql, params) {
        queries.push({ sql: sql.replace(/\s+/g, ' ').trim(), params });
        if (sql.includes('FROM message_queue')) return [[{ id: 99 }]];
        return [{ affectedRows: 1 }];
      }
    };
    await safelyCleanupAttachment(
      { db, logger: { warn() {} } },
      { id: 1, user_id: 1 },
      { attachment: { is_temp: true, path: tmpFile } }
    );
    assert.ok(queries.some((q) => q.sql.includes('FROM message_queue')));
    assert.ok(!queries.some((q) => q.sql.includes('campaigns')), 'cleanup must not query campaigns');
    assert.equal(existsSync(tmpFile), true, 'Temp media must be retained while another queued message references it');
  } finally {
    try { unlinkSync(tmpFile); } catch {}
  }
});
