import test from 'node:test';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { readFile } from 'node:fs/promises';
import { createShutdownHandler } from '../worker/shutdown.mjs';
import { createWorkerLogger, requestIdMiddleware, isValidRequestId } from '../worker/logging.mjs';
import { checkDatabaseHealth, resetHealthCacheForTests, REQUIRED_TABLES } from '../worker/http-routes.mjs';

const silentLogger = { info() {}, warn() {}, error() {} };

test('shutdown: order is close, timers, flush, drain, sync, release, db, exit 0', async () => {
  const order = [];
  let exitCode = null;
  const handler = createShutdownHandler({
    logger: silentLogger,
    exit: (code) => { exitCode = code; },
    closeServer: async () => { order.push('close'); },
    stopTimers: () => { order.push('timers'); },
    flushDebouncer: async () => { order.push('flush'); },
    drain: async () => {
      await new Promise((r) => setTimeout(r, 120)); // fake long send
      order.push('drain');
    },
    syncAuth: async () => { order.push('sync'); },
    releaseLeases: async () => { order.push('release'); },
    closeDb: async () => { order.push('db'); },
  });
  await handler('SIGTERM', 0);
  assert.deepEqual(order, ['close', 'timers', 'flush', 'drain', 'sync', 'release', 'db']);
  assert.equal(exitCode, 0);
});

test('shutdown: drain deadline bounds a hung send, later steps still run', async () => {
  const order = [];
  let exitCode = null;
  const started = Date.now();
  const handler = createShutdownHandler({
    logger: silentLogger,
    exit: (code) => { exitCode = code; },
    drainTimeoutMs: 300,
    drain: () => new Promise(() => {}), // hung
    syncAuth: async () => { order.push('sync'); },
    releaseLeases: async () => { order.push('release'); },
    closeDb: async () => { order.push('db'); },
  });
  await handler('SIGTERM', 0);
  assert.ok(Date.now() - started < 2000, 'deadline enforced');
  assert.deepEqual(order, ['sync', 'release', 'db']);
  assert.equal(exitCode, 0);
});

test('shutdown: second signal forces exit, uncaught exits nonzero', async () => {
  const exits = [];
  const handler = createShutdownHandler({
    logger: silentLogger,
    exit: (code) => { exits.push(code); },
    drain: () => new Promise((r) => setTimeout(r, 200)),
  });
  const first = handler('SIGTERM', 0);
  await handler('SIGTERM', 0); // second signal
  assert.deepEqual(exits, [1]);
  await first;

  let code = null;
  const fatal = createShutdownHandler({
    logger: silentLogger,
    exit: (c) => { code = c; },
  });
  await fatal('uncaughtException', 1);
  assert.equal(code, 1);
});

test('shutdown: real SIGTERM during fake long send exits 0 after drain', async () => {
  const fixture = `
    import { createShutdownHandler } from ${JSON.stringify(new URL('../worker/shutdown.mjs', import.meta.url).href)};
    const handler = createShutdownHandler({
      logger: { info() {}, warn() {}, error() {} },
      drain: async () => {
        await new Promise((r) => setTimeout(r, 300));
        console.log('drained');
      },
      syncAuth: async () => { console.log('synced'); },
      releaseLeases: async () => { console.log('released'); },
    });
    process.on('SIGTERM', () => handler('SIGTERM', 0));
    console.log('ready');
    setInterval(() => {}, 1000);
  `;
  const child = spawn(process.execPath, ['--input-type=module', '-e', fixture], { stdio: ['ignore', 'pipe', 'pipe'] });
  let out = '';
  child.stdout.on('data', (chunk) => { out += chunk; });
  await new Promise((resolve) => {
    const check = setInterval(() => {
      if (out.includes('ready')) { clearInterval(check); resolve(); }
    }, 10);
  });
  child.kill('SIGTERM');
  const code = await new Promise((resolve) => child.on('exit', resolve));
  assert.equal(code, 0);
  assert.ok(out.indexOf('drained') < out.indexOf('synced'), 'drain before sync');
  assert.ok(out.indexOf('synced') < out.indexOf('released'), 'sync before lease release');
});

test('logging: pino base fields and redaction', async () => {
  const lines = [];
  const destination = { write: (line) => lines.push(line) };
  const logger = createWorkerLogger({ workerId: 'worker-test', version: '1.2.3', buildSha: 'abc', level: 'info', destination });
  logger.info({
    request_id: 'req-12345678',
    api_key: 'sk-secret',
    phone: '15550001111',
    nested: { password: 'hunter2' },
    status: 'queued',
  }, 'test event');
  const parsed = JSON.parse(lines[0]);
  assert.equal(parsed.service, 'whatsapp-worker');
  assert.equal(parsed.worker_id, 'worker-test');
  assert.equal(parsed.version, '1.2.3');
  assert.equal(parsed.build_sha, 'abc');
  assert.equal(parsed.request_id, 'req-12345678');
  assert.equal(parsed.api_key, '[redacted]');
  assert.equal(parsed.phone, '[redacted]');
  assert.equal(parsed.status, 'queued');
  assert.ok(!lines[0].includes('sk-secret') && !lines[0].includes('15550001111'));
});

test('logging: request-id middleware honours valid, replaces invalid, always returns header', () => {
  const logger = createWorkerLogger({ workerId: 'w', level: 'silent' });
  const run = (header) => {
    const req = { headers: {}, get: () => header };
    const headers = {};
    const res = { set: (k, v) => { headers[k] = v; } };
    let nextCalled = false;
    requestIdMiddleware(logger)(req, res, () => { nextCalled = true; });
    return { req, headers, nextCalled };
  };
  const valid = run('client-req-1234');
  assert.equal(valid.req.requestId, 'client-req-1234');
  assert.equal(valid.headers['X-Request-Id'], 'client-req-1234');
  assert.ok(valid.req.log, 'child logger attached');
  assert.ok(valid.nextCalled);

  const invalid = run('bad\r\ninjection');
  assert.notEqual(invalid.req.requestId, 'bad\r\ninjection');
  assert.ok(isValidRequestId(invalid.req.requestId));
  assert.equal(invalid.headers['X-Request-Id'], invalid.req.requestId);

  const missing = run(undefined);
  assert.ok(isValidRequestId(missing.req.requestId));
});

test('health: schema/queue counts cached 60s, version fields, table parity', async () => {
  resetHealthCacheForTests();
  let queries = 0;
  const tables = [...REQUIRED_TABLES, 'schema_migrations'];
  const db = {
    async getConnection() {
      return {
        async query(sql) {
          queries += 1;
          if (sql.includes('information_schema')) return [tables.map((t) => ({ table_name: t }))];
          if (sql.includes('schema_migrations')) return [[{ version: '055_phase4_reliability' }]];
          if (sql.includes('message_queue')) return [[{ status: 'queued', total: 3 }, { status: 'failed', total: 1 }]];
          if (sql.includes('webhook_queue')) return [[{ status: 'dead_letter', total: 2 }]];
          return [[]];
        },
        release() {},
      };
    },
  };
  const first = await checkDatabaseHealth(db, (e) => e.message, { nowMs: 1_000_000 });
  assert.equal(first.connected, true);
  assert.equal(first.schema_ready, true);
  assert.equal(first.schema_version, '055_phase4_reliability');
  assert.equal(first.queues.message.queued, 3);
  assert.equal(first.queues.webhook.dead_letter, 2);
  const afterFirst = queries;
  const second = await checkDatabaseHealth(db, (e) => e.message, { nowMs: 1_030_000 });
  assert.equal(queries, afterFirst, 'second probe within 60s is cached');
  assert.deepEqual(second, first);
  resetHealthCacheForTests();

  const phpHealth = await readFile(new URL('../public/api/health.php', import.meta.url), 'utf8');
  for (const table of REQUIRED_TABLES) {
    assert.ok(phpHealth.includes(`'${table}'`), `PHP health lists ${table}`);
  }
  assert.match(phpHealth, /'version' =>/);
  assert.match(phpHealth, /'schema_version' =>/);
  assert.match(phpHealth, /'queues' =>/);
});
