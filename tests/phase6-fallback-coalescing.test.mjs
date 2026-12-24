import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { sendViaEmailConnectors } from '../worker/email-connector.mjs';
import { recordProviderKeyUsage } from '../worker/provider-keys.mjs';

/**
 * Phase 6 fallback-loop sites (worker).
 *
 * Email connector demotion is one UPDATE statement per failed attempt
 * (was SELECT MAX + SELECT current + UPDATE); the demotion itself stays
 * immediate per attempt so the failed connector is excluded from the
 * next send. The fake db below applies the documented demote semantics
 * (max+1 when below the user's max, else current, 0 treated as 1) so
 * cascade counts, final priorities and tenant scoping are asserted; the
 * statement's SQL semantics were verified against MariaDB separately.
 *
 * LLM provider-key usage stays one immediate UPDATE per attempt: the
 * persisted status/fail_count is the cross-process circuit breaker
 * (isCooledDown), so it must be visible before the next attempt.
 */

function makeEmailDb(n) {
  const rows = Array.from({ length: n }, (_, i) => ({
    id: i + 1, user_id: 7, label: 'c' + (i + 1), transport: 'http_api',
    http_config: '{}', from_email: 'a@b.c', from_name: 'A',
    priority: i + 1, is_active: 1, status: 'active', fail_count: 0,
  }));
  rows.push({
    id: 99, user_id: 8, label: 'other', transport: 'http_api',
    http_config: '{}', from_email: 'a@b.c', from_name: 'A',
    priority: 1, is_active: 1, status: 'active', fail_count: 0,
  });
  const log = [];
  const db = {
    execute: async (sql, params = []) => {
      log.push({ sql: sql.replace(/\s+/g, ' ').trim(), params });
      if (sql.includes('SELECT * FROM user_smtp_credentials')) {
        return [rows
          .filter((r) => r.user_id === params[0] && r.is_active === 1 && r.status === 'active')
          .sort((a, b) => a.priority - b.priority || a.id - b.id)
          .map((r) => ({ ...r }))];
      }
      if (sql.includes('UPDATE user_smtp_credentials') && sql.includes('_max_src')) {
        const [status, , maxUser1, maxUser2, id, ownerId] = params;
        const mine = rows.filter((r) => r.user_id === maxUser1);
        const maxPrio = Math.max(...mine.map((r) => r.priority)) || 1;
        const row = rows.find((r) => r.id === id && r.user_id === ownerId);
        if (row && maxUser1 === maxUser2 && maxUser2 === ownerId) {
          const cur = row.priority || 1;
          row.priority = cur < maxPrio ? maxPrio + 1 : cur;
          row.status = status;
          row.fail_count += 1;
        }
        return [{ affectedRows: row ? 1 : 0 }];
      }
      throw new Error('unhandled SQL: ' + sql);
    },
  };
  return { db, rows, log };
}

const sendArgs = { to: 'x@y.z', subject: 's', body: 'b' };
const identity = (v) => v;

test('email cascade all-down: one demote statement per attempt, same final priorities', async () => {
  for (const [n, expectedQueries, expectedPriorities] of [
    [1, 2, [1]],
    [5, 6, [6, 7, 8, 9, 10]],
    [10, 11, [11, 12, 13, 14, 15, 16, 17, 18, 19, 20]],
  ]) {
    const { db, rows, log } = makeEmailDb(n);
    const res = await sendViaEmailConnectors(7, db, sendArgs, identity);
    assert.equal(res.ok, false);
    assert.equal(log.length, expectedQueries, `all-down-${n}: 1 connector SELECT + ${n} demote UPDATEs (was ${1 + 3 * n})`);
    const mine = rows.filter((r) => r.user_id === 7);
    assert.deepEqual(mine.map((r) => r.priority), expectedPriorities);
    assert.deepEqual(mine.map((r) => r.fail_count), Array(n).fill(1));
    assert.ok(mine.every((r) => r.status === 'connection_failed'));
    const other = rows.find((r) => r.id === 99);
    assert.equal(other.priority, 1, 'other tenant priority untouched');
    assert.equal(other.status, 'active', 'other tenant status untouched');
  }
});

test('email demote statement is tenant-scoped in every parameter', async () => {
  const { db, log } = makeEmailDb(2);
  await sendViaEmailConnectors(7, db, sendArgs, identity);
  const demotes = log.filter((e) => e.sql.includes('_max_src'));
  assert.equal(demotes.length, 2);
  for (const d of demotes) {
    assert.equal(d.params.length, 6);
    assert.deepEqual([d.params[2], d.params[3], d.params[5]], [7, 7, 7], 'max subqueries and row scope all bound to the owner');
    assert.match(d.sql, /WHERE id = \? AND user_id = \?$/);
    assert.ok(!d.sql.includes('SELECT MAX(priority) AS'), 'no separate max/current SELECTs remain');
  }
});

test('llm key usage stays one immediate update per attempt', async () => {
  let queries = 0;
  const db = { execute: async () => { queries += 1; return [[]]; } };
  await recordProviderKeyUsage({ db, keyEntry: { id: 1 }, ok: true });
  assert.equal(queries, 1, 'success on 1st key => 1 update');
  for (let i = 0; i < 4; i += 1) {
    await recordProviderKeyUsage({ db, keyEntry: { id: i + 2 }, ok: false, err: new Error('status 429 rate limit') });
  }
  await recordProviderKeyUsage({ db, keyEntry: { id: 6 }, ok: true });
  assert.equal(queries, 6, 'success on 5th key => 5 updates, one per attempt');
  await recordProviderKeyUsage({ db, keyEntry: { id: null }, ok: false, err: new Error('x') });
  assert.equal(queries, 6, 'legacy/env key without id => no update');
});

test('dispatcher still records usage before rotating to the next key', () => {
  const src = readFileSync(resolve(process.cwd(), 'worker/llm-dispatcher.mjs'), 'utf8');
  assert.match(src, /await recordProviderKeyUsage\(\{ db: toolsContext\?\.db, keyEntry, ok: true \}\);/);
  assert.match(src, /await recordProviderKeyUsage\(\{ db: toolsContext\?\.db, keyEntry, ok: false, err \}\);/);
});
