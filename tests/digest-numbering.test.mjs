import test from 'node:test';
import assert from 'node:assert/strict';
import {
  buildFormattedDigest,
  buildShortSummaryMessage,
  getDigestFollowupReply,
} from '../worker/email-digest.mjs';

// MED bugs (2026-12-15 live test): open-by-number after category, duplicate
// summary bullets. Root causes: short-summary important bullets carried no
// digest number at all, category/sender lists showed non-contiguous global
// numbers with no hint which number to quote, and same-sender mails with
// identical summaries but branch/workflow-differing subjects rendered as
// duplicate-looking bullets.

const items = [
  { id: 'imp_1', from: 'Bank Alert <alerts@bank.example.com>', subject: 'Statement Ready', category: 'important', summary: 'Review statement before Friday' },
  { id: 'gh_1', from: 'GitHub <notifications@github.com>', subject: '[repo] Run failed: CI - private-deploy (aaa1111)', category: 'action_needed', summary: 'CI run failed on private-deploy' },
  { id: 'gh_2', from: 'GitHub <notifications@github.com>', subject: '[repo] Run failed: CI - main (bbb2222)', category: 'action_needed', summary: 'CI run failed on private-deploy' },
  { id: 'per_1', from: 'Shivam <shivam@example.com>', subject: 'Lunch?', category: 'personal', summary: 'Asking about lunch' },
  { id: 'upd_1', from: 'Render <no-reply@render.com>', subject: 'Deploy succeeded', category: 'updates', summary: 'Service live' },
  { id: 'upd_2', from: 'Vercel <notifications@vercel.com>', subject: 'Deployment ready', category: 'updates', summary: 'Preview deployed' },
];

test('short summary: important bullets carry their global digest number', () => {
  const { numberedItems } = buildFormattedDigest({ items, totalFetched: 6, promoSpamCount: 0 });
  const bankNum = numberedItems.find((n) => n.id === 'imp_1').number;
  const msg = buildShortSummaryMessage({ items, totalFetched: 6, promoSpamCount: 0, lang: 'en' });
  assert.match(msg, new RegExp(`^${bankNum}\\. Bank Alert - Review statement`, 'm'));
});

test('short summary: duplicate-looking bullets collapse into one with xN', () => {
  const msg = buildShortSummaryMessage({ items, totalFetched: 6, promoSpamCount: 0, lang: 'en' });
  const ciLines = msg.split('\n').filter((l) => l.includes('CI run failed'));
  assert.equal(ciLines.length, 1, `expected one CI bullet, got:\n${msg}`);
  assert.match(ciLines[0], /\(×2\)/);
});

test('short summary: bullets differing only by PR/issue number collapse', () => {
  const titles = { 16: 'feat: alpha thing', 19: 'fix: beta thing', 23: 'chore: gamma thing' };
  const prs = [16, 19, 23].map((n) => ({
    id: `pr_${n}`,
    from: 'Sanjeet Yadav <notifications@github.com>',
    subject: `Re: [repo] ${titles[n]} (PR #${n})`,
    category: 'important',
    summary: `sanjeetyadav007 left a comment (repo#${n}) This was only a test PR.`,
  }));
  const msg = buildShortSummaryMessage({ items: prs, totalFetched: 3, promoSpamCount: 0, lang: 'en' });
  const lines = msg.split('\n').filter((l) => l.includes('left a comment'));
  assert.equal(lines.length, 1, `expected one collapsed bullet, got:\n${msg}`);
  assert.match(lines[0], /\(×3\)/);
});

test('short summary: distinct summaries from same sender stay separate', () => {
  const distinct = [
    { id: 'a1', from: 'GitHub <notifications@github.com>', subject: 'PR merged', category: 'important', summary: 'PR 72 merged' },
    { id: 'a2', from: 'GitHub <notifications@github.com>', subject: 'Issue opened', category: 'important', summary: 'New issue needs triage' },
  ];
  const msg = buildShortSummaryMessage({ items: distinct, totalFetched: 2, promoSpamCount: 0, lang: 'en' });
  assert.match(msg, /PR 72 merged/);
  assert.match(msg, /New issue needs triage/);
});

function mockCacheDb() {
  return {
    async execute(sql) {
      if (/FROM ai_email_digest_cache/.test(sql)) {
        return [[{
          total_fetched: 6,
          promo_spam_count: 0,
          unread_count: 0,
          reply_pending_count: 0,
          items_json: JSON.stringify(items),
          message_ids_json: JSON.stringify(items.map((i) => i.id)),
        }]];
      }
      return [[]];
    },
  };
}

test('category list: global numbers plus hint quoting the exact shown number', async () => {
  const { numberedItems } = buildFormattedDigest({ items, totalFetched: 6, promoSpamCount: 0 });
  const renderNum = numberedItems.find((n) => n.id === 'upd_1').number;
  assert.ok(renderNum > 1, 'updates numbers are non-contiguous global numbers');
  const reply = await getDigestFollowupReply({
    db: mockCacheDb(), userId: 1, intent: 'category_updates', lang: 'hinglish',
  });
  assert.match(reply, new RegExp(`^${renderNum}\\. \\*Render\\*`, 'm'));
  assert.match(reply, new RegExp(`"${renderNum} wala mail padho"`));
});

test('sender list: hint quoting the exact shown number', async () => {
  const reply = await getDigestFollowupReply({
    db: mockCacheDb(), userId: 1, intent: 'sender_summary', senderKeyword: 'render', lang: 'hinglish',
  });
  assert.match(reply, /"\d+ wala mail padho"/);
});