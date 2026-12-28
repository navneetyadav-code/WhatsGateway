import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, existsSync } from 'node:fs';

const read = (p) => readFileSync(new URL(`../${p}`, import.meta.url), 'utf8');

test('bot activity page is wired end to end', () => {
  assert.ok(existsSync(new URL('../src/data/dashboard/bot-activity.data.php', import.meta.url)));
  assert.ok(existsSync(new URL('../src/pages/dashboard/bot-activity.php', import.meta.url)));
  assert.match(read('src/pages/dashboard.php'), /'bot-activity' => \['data' => 'bot-activity\.data\.php', 'view' => 'bot-activity\.php'\]/);
  assert.match(read('public/index.php'), /\$dashboardPages = \[[^\]]*'bot-activity'/);
  assert.match(read('src/pages/components/sidebar.php'), /'label' => t\('nav\.bot_activity'\),\s+'page' => 'bot-activity'/);
  assert.match(read('src/lang/en.php'), /'nav\.bot_activity' => 'Bot Activity'/);
  assert.match(read('src/pages/components/sidebar.php'), /'activity' =>/);
  assert.match(read('src/pages/components/navbar.php'), /'bot-activity' => 'Bot Activity'/);
  // Assistant pages (incl. bot activity) only in Personal mode;
  // CRM/API modes guard them like other AI pages.
  assert.match(read('src/pages/dashboard.php'), /!\$isPersonalMode[\s\S]*?'bot-activity'\]/);
});

test('data loader is owner-scoped, whitelists filters, survives missing table', () => {
  const data = read('src/data/dashboard/bot-activity.data.php');
  assert.match(data, /\$where = \['user_id = \?'\]/);
  assert.match(data, /FROM bot_activity_logs WHERE user_id = \?/);
  assert.doesNotMatch(data, /user_id IS NULL/);
  assert.match(data, /in_array\(\$activityStatusFilter, \['all', 'ok', 'error'\], true\)/);
  assert.match(data, /preg_match\('\/\^\[a-z0-9_\]\{1,64\}\$\/'/);
  // Search wildcards are escaped, value stays a bound parameter.
  assert.match(data, /summary LIKE \? ESCAPE/);
  assert.match(data, /str_replace\(\['\\\\', '%', '_'\]/);
  assert.match(data, /catch \(PDOException/);
  assert.match(data, /\$activityTableMissing = true/);
  // Detail JSON is never selected for display.
  assert.doesNotMatch(data, /SELECT[^;]*\bdetail\b/);
});

test('view escapes log content and shows duration/status', () => {
  const view = read('src/pages/dashboard/bot-activity.php');
  assert.match(view, /e\(\(string\) \(\$log\['summary'\] \?\? ''\)\)/);
  assert.doesNotMatch(view, /echo \$log/);
  assert.doesNotMatch(view, /<\?= \$log/);
  assert.match(view, /Bot Activity/);
  assert.match(view, /activityFormatDuration/);
  assert.match(view, /No bot activity yet/);
  assert.match(view, /Activity logging table not ready yet/);
  // Slow actions are highlighted so stuck points are visible.
  assert.match(view, />= 15000/);
  assert.match(view, />= 5000/);
});