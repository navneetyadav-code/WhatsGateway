<?php
declare(strict_types=1);
// CRM inbox UI contract: full-height 3-pane, filters, compact meta,
// sanitized previews, safe markdown, composer behavior.
function ui_assert(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: {$m}\n"); exit(1); } echo "PASS: {$m}\n"; }
$root = dirname(__DIR__);
$read = static fn(string $p): string => (string) file_get_contents($root . '/' . $p);
require_once $root . '/src/crm/CrmFormat.php';

ui_assert(CrmFormat::preview('[document]') === '📄 Document', 'media placeholder friendly');
ui_assert(CrmFormat::preview('[image] hello *x*') === '🖼 Photo · hello x', 'media caption preview');
ui_assert(CrmFormat::preview('caption here', 'document') === '📄 Document · caption here', 'typed media preview');
ui_assert(CrmFormat::preview('see https://x.test/abc *hi* 919999999999') === 'see hi', 'preview strips url/id/markdown');
ui_assert(CrmFormat::preview('', 'image') === '🖼 Photo', 'empty image preview label');
ui_assert(CrmFormat::initials('😀 Kumar') === 'K' && CrmFormat::initials('123') === '#' && CrmFormat::initials('Asha Verma') === 'AV', 'avatar initials fallback');
ui_assert(CrmFormat::renderBody('**hi** *yo* a*b') === '<strong>hi</strong> <strong>yo</strong> ab', 'double/single markdown, no literal asterisks');
ui_assert(CrmFormat::isEmptyMessage('', 'text', null), 'empty bubble guard');
ui_assert(!CrmFormat::isEmptyMessage('', 'image', null), 'media bubble kept');
$now = strtotime('2026-12-25 22:00:00');
ui_assert(CrmFormat::relativeTime('2026-12-25 09:05:00', $now) === '9:05 AM', 'today shows clock');
ui_assert(CrmFormat::relativeTime('2026-12-24 09:05:00', $now) === 'Yesterday', 'yesterday label');
ui_assert(CrmFormat::dayLabel('2026-12-25 09:05:00', $now) === 'Today', 'date separator today');
ui_assert(CrmFormat::renderBody('*bold* <script>alert(1)</script>') === '<strong>bold</strong> &lt;script&gt;alert(1)&lt;/script&gt;', 'markdown rendered XSS-safe');
ui_assert(!str_contains(CrmFormat::renderBody('*x*'), '*'), 'no literal asterisks');
ui_assert(CrmFormat::ticks('read') === '✓✓' && CrmFormat::ticks('queued') === '◷', 'compact ticks');
ui_assert(CrmFormat::avatarColor('9199') === CrmFormat::avatarColor('9199'), 'avatar color stable');
ui_assert(CrmFormat::phoneDisplay('919999999999') === '+919999999999', 'phone display');

$view = $read('src/pages/dashboard/crm.php');
foreach (['crm-app','width:340px','width:300px','crm-scroll','crm-filter','Assigned to me','crmComposer','Shift+Enter','crmAttach','crm-day','crm-meta','details','crmJumpLatest','crm-chev','Contact details'] as $needle) {
    ui_assert(str_contains($view, $needle), "view has {$needle}");
}
ui_assert(!str_contains($view, 'max-h-[55vh]'), 'no capped chat height');
ui_assert(!str_contains($view, 'bg-emerald-600 text-white rounded-br-sm'), 'no saturated green bubbles');
ui_assert(str_contains($read('src/pages/layout.php'), '$isCrmPage'), 'layout full-bleed for CRM');
ui_assert(str_contains($read('src/pages/components/navbar.php'), "'crm'            => 'CRM Inbox'"), 'navbar title CRM Inbox not Overview');
$repo = $read('src/crm/CrmRepository.php');
ui_assert(str_contains($repo, "filter === 'unread'") && str_contains($repo, "filter === 'assigned'"), 'repo filters');
ui_assert(str_contains($repo, 'tag_names'), 'list tag cues');

$data = $read('src/data/dashboard/crm.data.php');
ui_assert(str_contains($data, 'crmFilterRaw'), 'bare /crm filter defaults safely');
ui_assert(!str_contains($data, 'in_array(($_GET'), 'no undefined f array key regression');
ui_assert(str_contains($view, 'array_merge($q, $extra)'), 'explicit filter pill wins over current filter');
ui_assert(substr_count($view, '>CRM Inbox<') === 0, 'no duplicate CRM Inbox header in column');
ui_assert(CrmFormat::preview("```php\necho hello;\n```") === 'echo hello;', 'preview excerpts code fence text');
ui_assert(CrmFormat::preview('https://example.test/very/long') === '🔗 Link', 'url-only preview is Link not generic');
ui_assert(CrmFormat::preview("| Name | Price |\n|---|---|\n| Tea | 10 |") === 'Name Price Tea 10', 'preview excerpts table cells');
ui_assert(CrmFormat::preview('Actual customer text here') === 'Actual customer text here', 'preview shows actual text');
ui_assert(str_contains(CrmFormat::renderBody("```\n<b>x</b>\n```"), '<pre class="crm-code"><code>&lt;b&gt;x&lt;/b&gt;</code></pre>'), 'code fence escaped pre');
ui_assert(!str_contains(CrmFormat::renderBody("```js\nlet a=1;\n```"), '```'), 'no literal code fence');
$table = CrmFormat::renderBody("| A | B |\n|---|---|\n| 1 | *2* |");
ui_assert(str_contains($table, '<table class="crm-table">') && str_contains($table, '<th>A</th>') && str_contains($table, '<strong>2</strong>'), 'table rendered readable');
ui_assert(str_contains(CrmFormat::renderBody('run `verylongcommand` now'), 'crm-inline-code'), 'inline code wrap class');
ui_assert(str_contains($view, 'latest_body') && str_contains($repo, 'latest_type'), 'preview uses latest message');
ui_assert(str_contains($repo, 'function activity') && str_contains($view, 'aria-label="Activity"'), 'details activity summary');
ui_assert(!str_contains($view, 'text-slate-300') && str_contains($view, 'placeholder:text-slate-600'), 'contrast raised');
ui_assert(str_contains($view, 'aria-label="Tags"') && str_contains($view, 'crm-chev" aria-hidden="true"'), 'tags chevron a11y');
echo "CRM inbox UI contract OK\n";
