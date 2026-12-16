import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import { resolve } from 'node:path';

import { pruneOldOperationalRecords } from '../worker/pending-actions.mjs';

const ROOT = process.cwd();

test('Flaw 47: ai_action_drafts is consolidated into ai_pending_actions with idempotent migration', () => {
  const mig = readFileSync(resolve(ROOT, 'migrations/047_consolidate_ai_action_drafts.sql'), 'utf8');
  assert.match(mig, /INSERT IGNORE INTO `ai_pending_actions`/);
  assert.match(mig, /FROM `ai_action_drafts`/);
  assert.match(mig, /WHEN `status` IN \('approved', 'sent'\) THEN 'confirmed'/);

  const maintPhp = readFileSync(resolve(ROOT, 'src/lib/DatabaseMaintenance.php'), 'utf8');
  assert.match(maintPhp, /'ai_pending_actions'/);
  assert.doesNotMatch(maintPhp, /'ai_action_drafts'/);
});

test('Flaw 47: worker modules never query legacy ai_action_drafts or non-existent messages table', () => {
  const workerFiles = readdirSync(resolve(ROOT, 'worker')).filter((f) => f.endsWith('.mjs'));
  for (const file of workerFiles) {
    const src = readFileSync(resolve(ROOT, 'worker', file), 'utf8');
    assert.doesNotMatch(src, /\bai_action_drafts\b/, `${file} must not reference legacy ai_action_drafts`);
    assert.doesNotMatch(src, /\bUPDATE\s+messages\s+SET\b/i, `${file} must use chat_messages, not messages`);
  }
});

test('Flaw 49: pruneOldOperationalRecords is wired in worker/server.mjs and prunes bounded batches', async () => {
  const serverSrc = readFileSync(resolve(ROOT, 'worker/server.mjs'), 'utf8');
  assert.match(serverSrc, /pruneOldOperationalRecords\(db\)/);

  const queries = [];
  const res = await pruneOldOperationalRecords({
    async execute(sql) {
      queries.push(sql.replace(/\s+/g, ' ').trim());
      return [{ affectedRows: 3 }];
    }
  });
  assert.equal(res.prunedPending, 3);
  assert.equal(res.prunedInvocations, 3);
  assert.ok(queries.some((q) => q.includes('DELETE FROM ai_pending_actions') && q.includes('LIMIT 500')));
  assert.ok(queries.some((q) => q.includes('DELETE FROM ai_tool_invocations') && q.includes('LIMIT 1000')));
});
