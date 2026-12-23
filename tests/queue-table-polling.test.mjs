import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const queuePhp = readFileSync(new URL('../src/pages/dashboard/queue.php', import.meta.url), 'utf8');
const dashboardJs = readFileSync(new URL('../public/assets/dashboard.js', import.meta.url), 'utf8');

// Slice out the full-queue-table polling block (not the recent-activity table).
const pollingStart = dashboardJs.indexOf('// Update full queue table');
const pollingEnd = dashboardJs.indexOf('// Update dashboard recent activity table');
assert.ok(pollingStart > -1 && pollingEnd > pollingStart, 'polling block markers must exist');
const pollingBlock = dashboardJs.slice(pollingStart, pollingEnd);

test('queue header: Message ID column replaces S.No', () => {
  assert.match(queuePhp, />Message ID<\/th>/, 'header must say Message ID');
  assert.doesNotMatch(queuePhp, />S\.No<\/th>/, 'S.No header must be gone');
  assert.match(queuePhp, /#<\?= \(int\) \$message\['id'\] \?>/, 'server cell must render #<id>');
});

test('queue header and server rows have exactly 6 columns', () => {
  const thead = queuePhp.slice(queuePhp.indexOf('<thead>'), queuePhp.indexOf('</thead>'));
  assert.equal((thead.match(/<th /g) || []).length, 6, 'thead must have 6 th incl. Timestamp');
});

test('polling rows emit exactly 6 cells incl. timestamp, no attempts/error columns', () => {
  const rowTemplate = pollingBlock.slice(pollingBlock.indexOf('return `<tr'));
  assert.equal((rowTemplate.match(/<td /g) || []).length, 6, 'polling row must have 6 td');
  assert.match(pollingBlock, /created_at_display/, 'polling row must render the timezone-formatted timestamp');
  assert.doesNotMatch(pollingBlock, /colspan="5"/, 'empty state must not span 5');
  assert.match(pollingBlock, /colspan="6"/, 'empty state must span 6');
});

test('polling rows keep filter/search/modal hooks identical to server rows', () => {
  assert.match(pollingBlock, /class="queue-row /, 'polling row needs queue-row class');
  assert.match(pollingBlock, /data-status=/, 'polling row needs data-status');
  assert.match(pollingBlock, /data-search=/, 'polling row needs data-search');
  assert.match(pollingBlock, /queue-status-cell/, 'polling row needs queue-status-cell');
  assert.match(pollingBlock, /queue-view-btn/, 'polling row needs View button');
  assert.match(pollingBlock, /openQueueDetailModal/, 'View button must open detail modal');
  assert.match(pollingBlock, /noQueueFilterRow/, 'filter empty row must survive polling');
  assert.match(pollingBlock, /filterQueueRows/, 'active filter must re-apply after polling');
});

test('polling uses normalized recipient and delivered/read status colors', () => {
  assert.match(pollingBlock, /normalized_recipient/, 'recipient must prefer normalized_recipient');
  assert.match(dashboardJs, /'delivered':/, 'delivered status color missing');
  assert.match(dashboardJs, /'read':/, 'read status color missing');
});

test('polling rows carry no broken CSRF cancel/retry forms', () => {
  assert.doesNotMatch(pollingBlock, /message-cancel|message-retry/, 'cancel/retry live in the modal, not polling rows');
});