import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import {
  claimEmailRuleAudit,
  completeEmailRuleAudit,
  emailRuleIdempotencyKey,
  evaluateEmailRulesForUser,
} from '../worker/email-rules.mjs';

// Fake audit table implementing the claim SQL semantics: unique
// (user_id, rule_id, gmail_message_id), processing claim insert,
// failed/stale-processing reclaim, fenced completion.
function createAuditDb() {
  const rows = new Map();
  const key = (u, r, m) => `${u}:${r}:${m}`;
  return {
    rows,
    async execute(sql, params = []) {
      const q = String(sql).replace(/\s+/g, ' ').trim();
      if (q.startsWith('INSERT INTO ai_email_rule_audit_log') && q.includes("'processing'")) {
        const [userId, ruleId, msgId, sender, subject, actionType, claimToken] = params;
        const existing = rows.get(key(userId, ruleId, msgId));
        const stale = existing?.status === 'processing'
          && existing.claimed_at_ms < Date.now() - 10 * 60 * 1000;
        if (existing && existing.status !== 'failed' && !stale) {
          return [{ affectedRows: 0 }];
        }
        rows.set(key(userId, ruleId, msgId), {
          user_id: userId, rule_id: ruleId, gmail_message_id: msgId, sender, subject,
          action_type: actionType, status: 'processing', claim_token: claimToken,
          claimed_at_ms: Date.now(),
        });
        return [{ affectedRows: existing ? 2 : 1 }];
      }
      if (q.startsWith('UPDATE ai_email_rule_audit_log')) {
        const [status, detail, userId, ruleId, msgId, claimToken] = params;
        const row = rows.get(key(userId, ruleId, msgId));
        if (!row || row.status !== 'processing' || row.claim_token !== claimToken) {
          return [{ affectedRows: 0 }];
        }
        row.status = status; row.detail = detail; row.claim_token = null;
        return [{ affectedRows: 1 }];
      }
      throw new Error(`Unhandled mock SQL: ${q}`);
    },
  };
}

const claimArgs = (token) => ({
  userId: 1, ruleId: 7, gmailMessageId: 'g1', sender: 'a@example.com',
  subject: 'Hi', actionType: 'notify_owner', claimToken: token,
});

test('email claim: two concurrent evaluators claim exactly once', async () => {
  const db = createAuditDb();
  const [a, b] = await Promise.all([
    claimEmailRuleAudit(db, claimArgs('token-a')),
    claimEmailRuleAudit(db, claimArgs('token-b')),
  ]);
  assert.equal([a, b].filter((r) => r.claimed).length, 1);
  const winner = a.claimed ? 'token-a' : 'token-b';
  const loser = a.claimed ? 'token-b' : 'token-a';
  // Loser cannot finalize; winner can, exactly once.
  assert.equal(await completeEmailRuleAudit(db, {
    ...claimArgs(loser), status: 'notified', detail: 'x', legacy: false,
  }), false);
  assert.equal(await completeEmailRuleAudit(db, {
    ...claimArgs(winner), status: 'notified', detail: 'x', legacy: false,
  }), true);
  // Final row blocks any later claim.
  assert.equal((await claimEmailRuleAudit(db, claimArgs('token-c'))).claimed, false);
});

test('email claim: crash leaves fresh processing blocking, stale reclaim acts once', async () => {
  const db = createAuditDb();
  assert.equal((await claimEmailRuleAudit(db, claimArgs('crashed'))).claimed, true);
  // Evaluator crashed before acting/finalizing: fresh claim blocks retry.
  assert.equal((await claimEmailRuleAudit(db, claimArgs('retry-1'))).claimed, false);
  // After the claim TTL the pair is reclaimable, exactly once.
  db.rows.get('1:7:g1').claimed_at_ms = Date.now() - 11 * 60 * 1000;
  assert.equal((await claimEmailRuleAudit(db, claimArgs('retry-2'))).claimed, true);
  assert.equal((await claimEmailRuleAudit(db, claimArgs('retry-3'))).claimed, false);
  // Crashed owner's late completion is fenced out.
  assert.equal(await completeEmailRuleAudit(db, {
    ...claimArgs('crashed'), status: 'notified', detail: 'x', legacy: false,
  }), false);
});

test('email claim: failed pair is reclaimable', async () => {
  const db = createAuditDb();
  await claimEmailRuleAudit(db, claimArgs('t1'));
  await completeEmailRuleAudit(db, { ...claimArgs('t1'), status: 'failed', detail: 'boom', legacy: false });
  assert.equal((await claimEmailRuleAudit(db, claimArgs('t2'))).claimed, true);
});

test('email idempotency key format and length bound', () => {
  assert.equal(emailRuleIdempotencyKey(7, 'g1', 'notify_owner'), 'email-rule:7:g1:notify_owner');
  const long = emailRuleIdempotencyKey(7, 'x'.repeat(200), 'draft_reply');
  assert.ok(long.length <= 128);
  assert.equal(long, emailRuleIdempotencyKey(7, 'x'.repeat(200), 'draft_reply'));
});

test('email evaluate: concurrent same-user call is skipped in-process', async () => {
  let release;
  const gate = new Promise((resolve) => { release = resolve; });
  const db = {
    async execute(sql) {
      const q = String(sql);
      if (q.includes('FROM user_oauth_connectors')) {
        await gate;
        return [[{ user_id: 1, provider: 'google', status: 'connected' }]];
      }
      return [[]];
    },
  };
  const first = evaluateEmailRulesForUser(db, 42, {});
  const second = await evaluateEmailRulesForUser(db, 42, {});
  assert.equal(second.skipped, true);
  assert.equal(second.reason, 'already_running');
  release();
  const firstResult = await first;
  assert.ok(firstResult.error || firstResult.success);
});

test('email poll: fair last_checked_at ordering with rotation limit', async () => {
  const source = await readFile(new URL('../worker/email-rules.mjs', import.meta.url), 'utf8');
  assert.match(source, /ORDER BY c\.last_checked_at IS NOT NULL, c\.last_checked_at ASC, r\.user_id ASC\s+LIMIT 20/);
  assert.match(source, /idempotencyKey: emailRuleIdempotencyKey\(rule\.id, msgId, 'notify_owner'\)/);
  assert.match(source, /ON DUPLICATE KEY UPDATE id = id/);
});
