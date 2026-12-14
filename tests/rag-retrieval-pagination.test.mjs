import test from 'node:test';
import assert from 'node:assert/strict';
import { retrieveRelevantKnowledge } from '../worker/ai-agent.mjs';
import { retrieveSupportKnowledge } from '../worker/engine-support.mjs';

// Fake DB honoring the keyset contract: user_id/is_active filter, id > cursor,
// ORDER BY id, LIMIT n parsed from SQL. Records queries to prove pagination.
function makeDb(chunks) {
  const queries = [];
  return {
    queries,
    async execute(sql, params = []) {
      queries.push(sql);
      const [userId, lastId] = params;
      const limit = Number(sql.match(/LIMIT (\d+)/)[1]);
      const rows = chunks
        .filter((c) => c.user_id === userId && c.is_active === 1 && c.id > lastId)
        .sort((a, b) => a.id - b.id)
        .slice(0, limit)
        .map(({ id, title, content }) => ({ id, title, content }));
      return [rows];
    }
  };
}

function seed() {
  const chunks = [];
  for (let i = 1; i <= 1200; i++) {
    chunks.push({ id: i, user_id: 1, is_active: 1, title: `Topic ${i}`, content: 'generic opening hours and pricing information' });
  }
  // Only the LAST chunk (past the old unordered LIMIT 200) matches.
  chunks[1199] = { id: 1200, user_id: 1, is_active: 1, title: 'Zebra Refund Policy', content: 'zebra refund policy quixotic guarantee details' };
  // Exact matches that must never leak: inactive + other tenant.
  chunks.push({ id: 1201, user_id: 1, is_active: 0, title: 'Zebra Refund Policy', content: 'zebra refund policy quixotic inactive' });
  chunks.push({ id: 1202, user_id: 2, is_active: 1, title: 'Zebra Refund Policy', content: 'zebra refund policy quixotic other tenant' });
  return chunks;
}

for (const [name, fn] of [['retrieveRelevantKnowledge', retrieveRelevantKnowledge], ['retrieveSupportKnowledge', retrieveSupportKnowledge]]) {
  test(`${name}: chunk past old LIMIT 200 is found; inactive/other-tenant never leak`, async () => {
    const db = makeDb(seed());
    const out = await fn(db, 1, 'zebra refund policy quixotic', 3, 0.15);
    assert.equal(out.length, 1);
    assert.equal(out[0].id, 1200);
    assert.ok(db.queries.length >= 3, `expected keyset pagination, got ${db.queries.length} queries`);
    assert.ok(db.queries.every((q) => /ORDER BY id ASC/.test(q)), 'every page must be ordered');
    assert.ok(db.queries.every((q) => !/embedding/.test(q)), 'unused embedding columns must not be selected');
  });
}
