import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { processDueReminders } from '../worker/reminders.mjs';
import { claimNextMessage, releaseMessageToQueue } from '../worker/queue-sender.mjs';
import { MessageDebouncer, isFastPathPendingReply } from '../worker/chat-debouncer.mjs';
import { dispatchLlmCascade } from '../worker/llm-dispatcher.mjs';
import { GMAIL_TOOL_SLUGS, SYSTEM_TOOL_SLUGS } from '../worker/system-tools/index.mjs';

test('Flaw 22: processDueReminders wraps queue insert and sent status update in a transaction', async () => {
  let txStarted = false;
  let txCommitted = false;
  const mockConn = {
    beginTransaction: async () => { txStarted = true; },
    commit: async () => { txCommitted = true; },
    rollback: async () => {},
    release: () => {},
    execute: async (sql) => {
      if (String(sql).includes('INSERT INTO message_queue')) return [{ insertId: 1 }];
      if (String(sql).includes("SET status = 'sent'")) return [{ affectedRows: 1 }];
      return [{ affectedRows: 1 }];
    },
  };
  const mockDb = {
    getConnection: async () => mockConn,
    execute: async (sql) => {
      const q = String(sql).replace(/\s+/g, ' ').trim();
      if (q.startsWith('SELECT * FROM ai_reminders')) {
        return [[{
          id: 5,
          user_id: 1,
          conversation_id: 10,
          recipient_phone: '919999999999',
          recipient_jid: '919999999999@s.whatsapp.net',
          title: 'Standup',
          remind_at: '2026-12-15 10:00:00',
          timezone: 'Asia/Calcutta',
          status: 'pending',
        }]];
      }
      if (q.includes("SET status = 'processing'")) return [{ affectedRows: 1 }];
      return [{ affectedRows: 0 }];
    },
  };

  const res = await processDueReminders({ db: mockDb, nowMs: Date.parse('2026-12-15T10:01:00Z') });
  assert.equal(res.sent, 1);
  assert.equal(txStarted, true);
  assert.equal(txCommitted, true);
});

test('Flaw 23 & 24: claimNextMessage skips per-claim lease cleanup and releaseMessageToQueue enforces locked_by guard', async () => {
  const queries = [];
  const mockConn = {
    beginTransaction: async () => {},
    commit: async () => {},
    rollback: async () => {},
    release: () => {},
    execute: async (sql) => {
      queries.push(String(sql).replace(/\s+/g, ' ').trim());
      return [[]];
    },
  };
  const mockDb = {
    getConnection: async () => mockConn,
    execute: async (sql, params) => {
      queries.push({ sql: String(sql).replace(/\s+/g, ' ').trim(), params });
      return [{ affectedRows: 1 }];
    },
  };

  // Prime interval once, then verify second claim does zero lease cleanup UPDATEs
  await claimNextMessage({ db: mockDb, logger: console, workerId: 'w1', forceLeaseCleanup: true });
  const beforeSecond = queries.length;
  await claimNextMessage({ db: mockDb, logger: console, workerId: 'w1' });
  const secondSlice = queries.slice(beforeSecond);
  assert.equal(
    secondSlice.filter(q => typeof q === 'object' && q.sql.includes('Worker lease expired')).length,
    0,
    'Flaw 23: claimNextMessage must not run 3 lease-cleanup UPDATEs on every claim'
  );

  await releaseMessageToQueue({ db: mockDb }, { id: 77, locked_by: 'w1' });
  const rel = queries[queries.length - 1];
  assert.match(rel.sql, /status = 'processing' AND locked_by = \?/);
  assert.deepEqual(rel.params, [77, 'w1']);
});

test('Flaw 25: MessageDebouncer fast-paths Yes/Cancel immediately and serializes parallel flushes per conversation', async () => {
  assert.equal(isFastPathPendingReply('Yes'), true);
  assert.equal(isFastPathPendingReply('Cancel'), true);
  assert.equal(isFastPathPendingReply('send email to Rahul about invoice'), false);

  const debouncer = new MessageDebouncer({ debounceMs: 2500, maxWaitMs: 6000 });
  const start = Date.now();
  let flushedText = null;
  await new Promise((resolve) => {
    debouncer.enqueue(1, 'chat1@s.whatsapp.net', { text: 'Yes' }, async ({ consolidatedText }) => {
      flushedText = consolidatedText;
      resolve();
    });
  });
  assert.equal(flushedText, 'Yes');
  assert.ok(Date.now() - start < 200, 'Yes/Cancel fast-path must flush immediately');

  // Parallel flushes on same key must execute strictly in order
  const order = [];
  const p1 = debouncer.inFlightLocks.get('1:chat2@s.whatsapp.net') || Promise.resolve();
  assert.ok(p1);
  debouncer.enqueue(1, 'chat2@s.whatsapp.net', { text: 'Yes' }, async () => {
    await new Promise((r) => setTimeout(r, 40));
    order.push('first');
  });
  await debouncer.enqueue(1, 'chat2@s.whatsapp.net', { text: 'Cancel' }, async () => {
    order.push('second');
  });
  const lock = debouncer.inFlightLocks.get('1:chat2@s.whatsapp.net');
  if (lock) await lock;
  assert.deepEqual(order, ['first', 'second']);
});

test('Flaw 37 & 38: PHP/Node tool catalog uses single shared JSON source and single SSRF validator', () => {
  const catalogJson = JSON.parse(readFileSync(new URL('../config/system_tools_catalog.json', import.meta.url), 'utf8'));
  const catalogSlugs = catalogJson.tools.map((t) => t.tool_slug);
  assert.deepEqual([...SYSTEM_TOOL_SLUGS], catalogSlugs);
  assert.deepEqual(
    GMAIL_TOOL_SLUGS,
    catalogJson.tools.filter((t) => t.group === 'gmail').map((t) => t.tool_slug)
  );

  const toolIsolationPhp = readFileSync(new URL('../src/lib/ToolIsolation.php', import.meta.url), 'utf8');
  assert.match(toolIsolationPhp, /config\/system_tools_catalog\.json/);
  assert.doesNotMatch(toolIsolationPhp, /'gmail_modify'\s*=>\s*\[/);

  const connectorsPhp = readFileSync(new URL('../src/data/dashboard/connectors.data.php', import.meta.url), 'utf8');
  assert.match(connectorsPhp, /system_tools_catalog\(\)/);
  assert.doesNotMatch(connectorsPhp, /\$gmailToolSlugs\s*=\s*\['gmail_search'/);

  const serverSrc = readFileSync(new URL('../worker/server.mjs', import.meta.url), 'utf8');
  const webhookSrc = readFileSync(new URL('../worker/webhook-dispatcher.mjs', import.meta.url), 'utf8');
  assert.match(webhookSrc, /from '\.\/ssrf-validator\.mjs'/);
  assert.doesNotMatch(serverSrc, /^function isPrivateIp\(/m);
});

test('Flaw 40 & 41: dispatchLlmCascade enforces turnDeadlineMs and returns all tool results on Turn 2 failure', async () => {
  let providerCalls = 0;
  const toolA = {
    tool_slug: 'contacts',
    agent_mode: 'personal',
    category: 'custom',
    rbac_roles: ['admin'],
    requires_confirmation: false,
    parameters_schema: { type: 'OBJECT', properties: {} },
    execute: async () => ({ contacts: [{ name: 'Rahul', phone_masked: '91******1111' }] }),
  };
  const toolB = {
    tool_slug: 'memory',
    agent_mode: 'personal',
    category: 'custom',
    rbac_roles: ['admin'],
    requires_confirmation: false,
    parameters_schema: { type: 'OBJECT', properties: {} },
    execute: async () => ({ success: true, key: 'office_city', value: 'Pune' }),
  };

  const mockFetch = async () => {
    providerCalls += 1;
    if (providerCalls === 1) {
      return {
        ok: true,
        status: 200,
        json: async () => ({
          choices: [{
            message: {
              tool_calls: [
                { id: 'c1', function: { name: 'contacts', arguments: '{}' } },
                { id: 'c2', function: { name: 'memory', arguments: '{}' } },
              ],
            },
          }],
        }),
      };
    }
    return { ok: false, status: 503, text: async () => 'upstream down' };
  };

  const reply = await dispatchLlmCascade(
    { groq_api_key: 'gsk-test', provider_priority: 'groq' },
    'sys',
    'find Rahul and my office city',
    [],
    {
      userId: 1,
      db: { execute: async () => [[]] },
      callerRole: 'admin',
      agentMode: 'personal',
      conversationId: 1,
      toolsConfigRaw: '{}',
      scopedTools: [toolA, toolB],
      fetchImpl: mockFetch,
      turnDeadlineMs: 5000,
    }
  );
  assert.match(reply, /Rahul/);
  assert.match(reply, /Pune/);

  // Flaw 40: expired turnDeadlineMs aborts cascade before trying second key
  let keysTried = 0;
  await assert.rejects(
    () => dispatchLlmCascade(
      {
        provider_priority: 'groq',
        provider_keys: {
          groq: [
            { id: 1, provider: 'groq', apiKey: 'k1', priority: 1 },
            { id: 2, provider: 'groq', apiKey: 'k2', priority: 2 },
          ],
          gemini: [],
          custom: [],
        },
      },
      'sys',
      'hello',
      [],
      {
        db: null,
        scopedTools: [],
        turnDeadlineMs: 25,
        fetchImpl: async () => {
          keysTried += 1;
          await new Promise((r) => setTimeout(r, 40));
          return { ok: false, status: 503, text: async () => 'slow fail' };
        },
      }
    ),
    /deadline|503/i
  );
  assert.equal(keysTried, 1, 'Flaw 40: expired turnDeadlineMs must stop cascade before 2nd key');
});
