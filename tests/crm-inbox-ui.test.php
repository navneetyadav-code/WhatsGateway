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
foreach (['crm-app','width:340px','width:300px','crm-scroll','crm-filter','Assigned to me','crmComposer','Shift+Enter','crmAttach','crm-day','crm-meta','details','crmJumpLatest','summary::after','Contact details'] as $needle) {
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
echo "CRM inbox UI contract OK\n";
