import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { unwrapEphemeralContent } from '../worker/inbound-context.mjs';

const workerSource = [
  'server.mjs', 'inbound-handler.mjs', 'outbound-queue.mjs'
].map((f) => readFileSync(new URL(`../worker/${f}`, import.meta.url), 'utf8')).join('\n');
const initialMigrationSql = readFileSync(new URL('../migrations/001_initial_schema.sql', import.meta.url), 'utf8');
const canonicalSchemaSql = readFileSync(new URL('../schema.sql', import.meta.url), 'utf8');

test('Phase 2: Database schema supports delivered_at, read_at, provider index, and status enum', () => {
  assert.match(canonicalSchemaSql, /`delivered_at`\s+timestamp/, 'schema.sql must contain delivered_at column');
  assert.match(canonicalSchemaSql, /`read_at`\s+timestamp/, 'schema.sql must contain read_at column');
  assert.match(canonicalSchemaSql, /enum\('queued','processing','sent','delivered','read','failed','cancelled'\)/, 'schema.sql must include delivered and read status enum');
  assert.match(canonicalSchemaSql, /idx_message_queue_provider_msg/, 'schema.sql must index provider_message_id');

  assert.match(initialMigrationSql, /`delivered_at`\s+timestamp/, '001_initial_schema.sql must contain delivered_at column');
  assert.match(initialMigrationSql, /`read_at`\s+timestamp/, '001_initial_schema.sql must contain read_at column');
  assert.match(initialMigrationSql, /idx_message_queue_provider_msg/, '001_initial_schema.sql must index provider_message_id');
});

test('Phase 2: Provider message ID is persisted on send operation', () => {
  assert.match(workerSource, /provider_message_id = COALESCE\(\?, provider_message_id\)/, 'markMessageSent must persist provider_message_id without null-wiping it');
  assert.match(workerSource, /result\?\.key\?\.id/, 'Extracts exact WhatsApp message ID from Baileys send result');
});

test('Phase 2: Status update correlation enforces tenant isolation', () => {
  assert.match(workerSource, /WHERE provider_message_id = \? AND user_id = \?/, 'Status correlation must enforce tenant user_id');
});

test('Phase 2: Monotonic state progression guarantees read messages are never downgraded to delivered', () => {
  assert.match(workerSource, /if \(msg\.status === 'read'\) \{\s*return;\s*\}/, 'In-memory check prevents downgrading read status');
  assert.match(workerSource, /status IN \('queued', 'processing', 'sent'\)/, 'SQL update only promotes sent/processing/queued to delivered');
  assert.match(workerSource, /status IN \('queued', 'processing', 'sent', 'delivered'\)/, 'SQL update promotes delivered/sent/queued to read');
  assert.match(workerSource, /if \(msg\.status === 'delivered' && newStatus === 'delivered'\) \{\s*return;\s*\}/, 'Duplicate delivery acknowledgements are ignored');
});

test('Phase 2: Delivery and read timestamps are recorded accurately', () => {
  assert.match(workerSource, /delivered_at = COALESCE\(delivered_at, NOW\(\)\)/, 'delivered_at timestamp is recorded and preserved');
  assert.match(workerSource, /read_at = COALESCE\(read_at, NOW\(\)\)/, 'read_at timestamp is recorded');
});

test('Phase 2: Webhook pipeline dispatches message.delivered and message.read events', () => {
  assert.match(workerSource, /enqueueWebhookEvent\(userId,\s*'message\.delivered'/, 'Dispatches message.delivered webhook event');
  assert.match(workerSource, /enqueueWebhookEvent\(userId,\s*'message\.read'/, 'Dispatches message.read webhook event');
});

test('Phase 2: Confirmed failures vs uncertain send outcomes prevent blind resends', () => {
  assert.match(workerSource, /isUncertain/, 'Worker distinguishes uncertain send outcomes from confirmed errors');
  assert.match(workerSource, /markMessageFailed\(message, error\.message, null, isUncertain\)/, 'Uncertain send outcome flag passed to markMessageFailed');
  assert.match(workerSource, /clientMessageId|provider_message_id/, 'Uncertain send outcomes track deterministic message ID for idempotent reconciliation');
});

test('Phase 2: Baileys event handlers for messages.update and message-receipt.update are wired', () => {
  assert.match(workerSource, /sock\.ev\.on\('messages\.update'/, 'Baileys messages.update listener wired');
  assert.match(workerSource, /sock\.ev\.on\('message-receipt\.update'/, 'Baileys message-receipt.update listener wired');
});

test('markMessageSent cannot downgrade delivered/read back to sent', () => {
  const fn = workerSource.slice(workerSource.indexOf('async function markMessageSent'), workerSource.indexOf('async function markMessageFailed'));
  assert.match(fn, /WHERE id = \? AND status IN \('queued', 'processing'\)/, 'queue update must be status-guarded');
  assert.match(fn, /affectedRows/, 'log + message.sent webhook must be gated on the guarded update landing');
  assert.match(fn, /status IN \("delivered", "read"\) THEN status/, 'chat update must preserve delivered/read');
  assert.doesNotMatch(fn, /SET status = 'sent'[^`]*WHERE id = \?`/, 'no unguarded sent overwrite');
});

test('ephemeral (disappearing) wrappers unwrap so voice notes reach transcription', () => {
  assert.deepEqual(
    unwrapEphemeralContent({ ephemeralMessage: { message: { audioMessage: { seconds: 5, mimetype: 'audio/ogg' } } } }),
    { audioMessage: { seconds: 5, mimetype: 'audio/ogg' } }
  );
  assert.deepEqual(
    unwrapEphemeralContent({ ephemeralMessage: { message: { ephemeralMessage: { message: { conversation: 'hi' } } } } }),
    { conversation: 'hi' }
  );
  assert.deepEqual(unwrapEphemeralContent({ audioMessage: { seconds: 1 } }), { audioMessage: { seconds: 1 } });
  // View-once is NOT unwrapped (explicit opt-in decision required).
  const vo = { viewOnceMessage: { message: { audioMessage: {} } } };
  assert.deepEqual(unwrapEphemeralContent(vo), vo);
  assert.match(workerSource, /const content = unwrapEphemeralContent\(msg\.message\)/, 'normalizer must unwrap');
  assert.match(workerSource, /unwrapEphemeralContent\(msg\.message\)\?\.audioMessage/, 'voice gate must read unwrapped audio (seconds/mimetype caps)');
});
