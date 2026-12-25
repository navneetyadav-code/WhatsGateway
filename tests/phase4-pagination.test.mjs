import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const read = (p) => readFileSync(new URL(`../${p}`, import.meta.url), 'utf8');

test('contacts dashboard is server-paginated (no 50 cap, no DOM-only search)', () => {
  const data = read('src/data/dashboard/contacts.data.php');
  assert.match(data, /\$_GET\['p'\]/);
  assert.match(data, /\$_GET\['q'\]/);
  assert.match(data, /opt_in/);
  assert.doesNotMatch(data, /list\(\(int\) \$user\['id'\], '', null, 50, 0\)/);
  const page = read('src/pages/dashboard/contacts.php');
  assert.match(page, /id="contactCountBadge"[^>]*><\?= \(int\) \$contactsTotal/);
  assert.match(page, /name="q"/);
  assert.match(page, /contactsTotalPages/);
  assert.doesNotMatch(page, /applyFilter/);
});

test('groups/memory/chat APIs expose bounded pages with totals', () => {
  const groups = read('public/api/groups.php');
  assert.match(groups, /pagination_limit\(\$_GET\['limit'\] \?\? null, 100, 250\)/);
  assert.match(groups, /pagination_meta\(\$totalGroups/);
  const memory = read('public/api/memory.php');
  assert.match(memory, /pagination_limit\(\$_GET\['limit'\] \?\? null, 100, 250\)/);
  assert.match(memory, /total_memories/);
  assert.match(memory, /total_training/);
  const conv = read('public/api/chat/conversations.php');
  assert.match(conv, /pagination_offset/);
  assert.match(conv, /pagination_meta\(\$totalConversations/);
  const msgs = read('public/api/chat/messages.php');
  assert.match(msgs, /before_id/);
  assert.match(msgs, /next_before_id/);
  assert.match(msgs, /has_more/);
});

test('meta templates use real cursors, message dropdown is a bounded typeahead', () => {
  const meta = read('public/api/meta.php');
  assert.doesNotMatch(meta, /'cursors' => \['before' => '', 'after' => ''\]/);
  assert.match(meta, /meta_templates_page/);
  const data = read('src/data/dashboard/message.data.php');
  assert.doesNotMatch(data, /SELECT \* FROM contacts/);
  assert.match(data, /LIMIT 20/);
  const page = read('src/pages/dashboard/message.php');
  assert.match(page, /contactTypeahead/);
  assert.match(page, /data-search-select/);
  // The bounded typeahead fetch lives in the shared search-select
  // component (dashboard.js), wired to the page via data-api-url.
  const js = read('public/assets/dashboard.js');
  assert.match(js, /limit=20&q=/);
});

test('every dashboard list query is bounded', () => {
  for (const f of ['groups', 'memory', 'chatbot', 'tools', 'app-store', 'ai-credentials', 'personal-assistant', 'message']) {
    const src = read(`src/data/dashboard/${f}.data.php`);
    for (const line of src.split('\n')) {
      if (/SELECT/.test(line) && /FROM/.test(line) && !/COUNT|LIMIT 1/.test(line)) {
        assert.match(src, /LIMIT/, `${f} has a LIMIT`);
      }
    }
  }
});
