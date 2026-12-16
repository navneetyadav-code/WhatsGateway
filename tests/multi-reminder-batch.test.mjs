import test from 'node:test';
import assert from 'node:assert/strict';
import { sanitizeJsonSchemaForOpenAi } from '../worker/llm-dispatcher.mjs';
import { remindersTool } from '../worker/system-tools/reminders.mjs';

/**
 * MED bug (2026-12-15 live test): user asks for several reminders in ONE
 * message ("kal 9 baje gym, 11 baje meeting aur shaam 6 baje dawai yaad
 * dilana") and only one reminder got created - the rest were silently
 * dropped. The tool now accepts a `reminders` array in a single create
 * call and must create every item, or none when any item is invalid.
 */

const NOW = Date.parse('2026-12-15T19:00:00+05:30');

function createMockDb() {
  const inserted = [];
  let nextId = 1;
  const db = {
    inserted,
    async execute(sql, params = []) {
      const q = sql.replace(/\s+/g, ' ').trim();
      if (q.startsWith('INSERT INTO ai_reminders')) {
        const row = { id: nextId++, params };
        inserted.push(row);
        return [{ insertId: row.id }];
      }
      if (q.startsWith('SELECT phone FROM users')) {
        return [[{ phone: '15550001111' }]];
      }
      return [[]];
    }
  };
  return db;
}

function ctx(db) {
  return { userId: 1, db, callerPhone: '15550001111', conversationId: 7, nowMs: NOW };
}

const BATCH = {
  action: 'create',
  reminders: [
    { title: 'Gym', remind_at: '2026-12-16T09:00:00+05:30' },
    { title: 'Meeting', remind_at: '2026-12-16T11:00:00+05:30' },
    { title: 'Dawai', remind_at: '2026-12-16T18:00:00+05:30', repeat_rule: 'daily' }
  ]
};

test('batch create: prepare validates and previews every reminder', async () => {
  const db = createMockDb();
  const res = await remindersTool.prepare(structuredClone(BATCH), ctx(db));
  assert.equal(res.error, undefined, JSON.stringify(res));
  assert.equal(res.preparedArgs.reminders.length, 3);
  assert.match(res.previewSummary, /Gym/);
  assert.match(res.previewSummary, /Meeting/);
  assert.match(res.previewSummary, /Dawai/);
  assert.equal(db.inserted.length, 0, 'prepare must not insert');
});

test('batch create: execute creates ALL reminders, none dropped', async () => {
  const db = createMockDb();
  const prep = await remindersTool.prepare(structuredClone(BATCH), ctx(db));
  const res = await remindersTool.execute(prep.preparedArgs, ctx(db));
  assert.equal(res.error, undefined, JSON.stringify(res));
  assert.equal(res.success, true);
  assert.equal(res.created_count, 3);
  assert.equal(db.inserted.length, 3);
  const titles = db.inserted.map(r => r.params[4]);
  assert.deepEqual(titles, ['Gym', 'Meeting', 'Dawai']);
  assert.match(res.message, /3 Reminders Set/);
  assert.match(res.message, /Gym/);
  assert.match(res.message, /Meeting/);
  assert.match(res.message, /Dawai/);
});

test('batch create: one invalid item rejects the whole batch, nothing created', async () => {
  const db = createMockDb();
  const bad = structuredClone(BATCH);
  bad.reminders[1].remind_at = 'kal shaam ko';
  const res = await remindersTool.prepare(bad, ctx(db));
  assert.ok(res.error, 'expected error for invalid item');
  assert.match(res.error, /Meeting|#2/);
  assert.equal(db.inserted.length, 0);
});

test('batch create: execute re-validates, invalid batch inserts nothing', async () => {
  const db = createMockDb();
  const res = await remindersTool.execute({
    action: 'create',
    reminders: [
      { title: 'Gym', remind_at: '2026-12-16T09:00:00+05:30', timezone: 'Asia/Calcutta' },
      { title: 'Past', remind_at: '2026-12-15T10:00:00+05:30', timezone: 'Asia/Calcutta' }
    ],
    recipient_phone: '15550001111',
    recipient_jid: '15550001111@s.whatsapp.net'
  }, ctx(db));
  assert.ok(res.error, 'expected error for past item');
  assert.equal(db.inserted.length, 0, 'no partial creation on invalid batch');
});

test('batch create: oversized batch is rejected honestly, not truncated', async () => {
  const db = createMockDb();
  const many = {
    action: 'create',
    reminders: Array.from({ length: 11 }, (_, i) => ({
      title: `R${i + 1}`,
      remind_at: `2026-12-16T${String(8 + i).padStart(2, '0')}:00:00+05:30`
    }))
  };
  const res = await remindersTool.prepare(many, ctx(db));
  assert.ok(res.error, 'expected error for >10 reminders');
  assert.equal(db.inserted.length, 0);
});

test('single create still works with legacy shape (no reminders array)', async () => {
  const db = createMockDb();
  const prep = await remindersTool.prepare(
    { action: 'create', title: 'Paani', remind_at: '2026-12-16T08:00:00+05:30' },
    ctx(db)
  );
  assert.equal(prep.error, undefined, JSON.stringify(prep));
  const res = await remindersTool.execute(prep.preparedArgs, ctx(db));
  assert.equal(res.success, true);
  assert.equal(db.inserted.length, 1);
  assert.match(res.message, /Reminder Set/);
});

test('batch with an action-linked item requires confirmation', () => {
  assert.equal(remindersTool.requires_confirmation(structuredClone(BATCH)), false);
  const withAction = structuredClone(BATCH);
  withAction.reminders[0].action_type = 'send_whatsapp';
  withAction.reminders[0].action_recipient_name = 'Shivam';
  withAction.reminders[0].action_message = 'Meeting kal hai';
  assert.equal(remindersTool.requires_confirmation(withAction), true);
});

test('schema exposes reminders array and survives OpenAI sanitization', () => {
  const prop = remindersTool.parameters_schema.properties.reminders;
  assert.ok(prop, 'reminders property missing from schema');
  assert.equal(prop.type, 'ARRAY');
  assert.equal(prop.items.type, 'OBJECT');
  const clean = sanitizeJsonSchemaForOpenAi(remindersTool.parameters_schema);
  assert.equal(clean.properties.reminders.type, 'array');
  assert.equal(clean.properties.reminders.items.type, 'object');
  assert.equal(clean.properties.reminders.items.properties.title.type, 'string');
  assert.match(remindersTool.description, /multiple|several|more than one/i);
});
