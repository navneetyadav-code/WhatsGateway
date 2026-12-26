<?php
declare(strict_types=1);
// CRM inbox UI contract: full-height 3-pane, filters, compact meta,
// sanitized previews, safe markdown, composer behavior.
function ui_assert(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: {$m}\n"); exit(1); } echo "PASS: {$m}\n"; }
$root = dirname(__DIR__);
$read = static fn(string $p): string => (string) file_get_contents($root . '/' . $p);
require_once $root . '/src/crm/CrmFormat.php';

ui_assert(CrmFormat::preview('[document]') === 'Document', 'media placeholder friendly');
ui_assert(CrmFormat::preview('[image] hello *x*') === 'Photo · hello x', 'media caption preview');
ui_assert(CrmFormat::preview('caption here', 'document') === 'Document · caption here', 'typed media preview');
ui_assert(CrmFormat::preview('see https://x.test/abc *hi* 919999999999') === 'see hi', 'preview strips url/id/markdown');
ui_assert(CrmFormat::preview('', 'image') === 'Photo', 'empty image preview label');
ui_assert(CrmFormat::initials('Kumar') === 'K' && CrmFormat::initials('123') === '#' && CrmFormat::initials('Asha Verma') === 'AV', 'avatar initials fallback');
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
ui_assert(CrmFormat::preview('https://example.test/very/long') === 'Link', 'url-only preview is Link not generic');
ui_assert(CrmFormat::preview("| Name | Price |\n|---|---|\n| Tea | 10 |") === 'Name Price Tea 10', 'preview excerpts table cells');
ui_assert(CrmFormat::preview('Actual customer text here') === 'Actual customer text here', 'preview shows actual text');
ui_assert(str_contains(CrmFormat::renderBody("```\n<b>x</b>\n```"), '<pre class="crm-code"><code>&lt;b&gt;x&lt;/b&gt;</code></pre>'), 'code fence escaped pre');
ui_assert(!str_contains(CrmFormat::renderBody("```js\nlet a=1;\n```"), '```'), 'no literal code fence');
$table = CrmFormat::renderBody("| A | B |\n|---|---|\n| 1 | *2* |");
ui_assert(str_contains($table, '<table class="crm-table">') && str_contains($table, '<th>A</th>') && str_contains($table, '<strong>2</strong>'), 'table rendered readable');
ui_assert(str_contains(CrmFormat::renderBody('run `verylongcommand` now'), 'crm-inline-code'), 'inline code wrap class');
ui_assert(str_contains($view, 'conversationPreview($row)') && str_contains($repo, 'latest_body') && str_contains($repo, 'latest_type'), 'preview uses latest message');
ui_assert(str_contains($repo, 'function activity') && str_contains($view, 'aria-label="Activity"'), 'details activity summary');
ui_assert(!str_contains($view, 'text-slate-300') && !str_contains($view, 'text-slate-500') && str_contains($view, 'placeholder:text-slate-800') && str_contains($view, 'text-slate-800'), 'contrast raised further');
ui_assert(str_contains($view, 'aria-label="Tags"') && str_contains($view, 'crm-chev" aria-hidden="true"'), 'tags chevron a11y');

// Regression fixtures: every preview variant that showed generic "Message".
foreach ([
    ['', 'reaction', 'Reaction'], ['', 'button_reply', 'Button reply'], ['', 'list_reply', 'List reply'],
    ['', 'contact', 'Contact card'], ['', 'location', 'Location'], ['', 'poll', 'Poll'],
    ['[reaction] 👍', null, 'Reaction · 👍'], ['[audio]', null, 'Voice message'],
    ['{"text":"Order ready hai"}', 'text', 'Order ready hai'],
    ['```markdown' . "\n" . '# Heading' . "\n" . 'body text', 'text', 'Heading body text'],
    ['https://x.test/abc', 'text', 'Link'], ['', 'image', 'Photo'],
] as [$b,$t,$want]) ui_assert(CrmFormat::preview($b,$t) === $want, "preview variant {$want}");
ui_assert(CrmFormat::preview('', 'text', 'https://x.test/f.pdf') === 'Attachment', 'preview url-only attachment');
ui_assert(!str_contains(CrmFormat::renderBody("```markdown\n# Hi\n```"), '```'), 'language-tagged fence rendered');
ui_assert(!str_contains(CrmFormat::renderBody("```php\necho 1;"), '```'), 'unclosed fence rendered as code');
ui_assert(str_contains(CrmFormat::renderBody("````\n```inner\n````"), '```inner'), 'nested fence keeps inner literal');
ui_assert(str_contains(CrmFormat::renderBody("```c++\nint x;\n```"), 'crm-code'), 'c++ fence language');
$wide = CrmFormat::renderBody("| A | B |\n|---|---|\n| 1 | 2 |\n| 3 |");
ui_assert(str_contains($wide,'crm-table-wrap') && str_contains($wide,'<thead>') && str_contains($wide,'<th>A</th>') && substr_count($wide,'<td>')===4, 'wide table wrapped, header, padded cells');
ui_assert(str_contains($view,'overflow-x:auto') && str_contains($repo,'latest_media_url') && str_contains($read('src/crm/CrmFormat.php'),'latest_media_url'), 'table scroll + latest media url wired');
ui_assert(str_contains($repo,"sender_type = 'contact'") && !str_contains($repo,"'customer'") && str_contains($repo,'last_outbound_at'), 'activity uses real sender_type contact');
ui_assert(str_contains($repo,"TRIM(COALESCE(m.body,''))"), 'latest meaningful message skips empty protocol rows');

// Remaining-flaw regressions (2026-12-25 re-verification).
foreach ([
    ['', 'pollCreationMessage', 'Poll'], ['', 'protocolMessage', 'System update'],
    ['', 'imageMessage', 'Photo'], ['', 'reactionMessage', 'Reaction'],
    ['Message', 'text', 'No message preview'], ['[message]', null, 'No message preview'],
    ['', 'text', 'No message preview'], ['919999999999@s.whatsapp.net', 'text', 'Phone number'],
    ['{"id":"abc","flow":"x"}', 'text', 'Interactive message'],
] as [$b,$t,$want]) ui_assert(CrmFormat::preview($b,$t) === $want, "preview never generic: {$want}");
ui_assert(CrmFormat::conversationPreview(['latest_type'=>null,'latest_body'=>null,'latest_media_url'=>null,'last_message'=>'','message_count'=>3]) === 'Unsupported message', 'unsupported-only conversation preview specific');
ui_assert(CrmFormat::conversationPreview(['latest_type'=>null,'latest_body'=>null,'latest_media_url'=>null,'last_message'=>'','message_count'=>0]) === 'No messages yet', 'empty conversation preview specific');
ui_assert(CrmFormat::conversationPreview(['latest_type'=>'reaction','latest_body'=>'','latest_media_url'=>null,'last_message'=>'stale text','message_count'=>5]) === 'Reaction', 'latest type label not stale last_message');
ui_assert(CrmFormat::conversationPreview(['latest_type'=>null,'latest_body'=>null,'latest_media_url'=>null,'last_message'=>'hello there','message_count'=>0]) === 'hello there', 'last_message fallback preview');
ui_assert(str_contains($repo, 'AS message_count'), 'repo message_count for preview fallback');
ui_assert(CrmFormat::activityTime('2026-12-20 16:40:00', $now) === '20 Dec 2026, 4:40 PM', 'activity old date full');
ui_assert(CrmFormat::activityTime('2026-12-24 16:40:00', $now) === 'Yesterday 4:40 PM', 'activity yesterday');
ui_assert(CrmFormat::activityTime('2026-12-25 16:40:00', $now) === 'Today 4:40 PM', 'activity today labeled');
ui_assert(str_contains($view, 'unread message') && str_contains($data, 'markRead'), 'unread header labeled');
// Navigation must never auto-open/mark-read: only explicit c= opens.
ui_assert(!str_contains($data, '$crmConversations[0]'), 'no auto-open first conversation on filter/page navigation');
ui_assert(str_contains($data, "Only an explicit conversation click"), 'explicit-click-only open contract');
ui_assert(str_contains($data, 'must not retain an open chat'), 'filtered view drops open chat not in list');
ui_assert(str_contains($view, "['c'=>(int)\$row['id']] + (\$crmPage>1"), 'row click preserves page so chat stays in list');
ui_assert(str_contains($view, "activityTime(\$crmActivity['last_outbound_at']") && substr_count($view, '>Last reply<') >= 2, 'activity + card last reply from last_outbound_at');
ui_assert(CrmFormat::placeholderLabel('unknown') === 'Unsupported message' && CrmFormat::placeholderLabel('reaction') === 'Reaction' && CrmFormat::placeholderLabel('text') === 'Unsupported message', 'unsupported placeholder labels');
ui_assert(str_contains($view, 'crmRendered') && str_contains($view, "can't be displayed here"), 'unsupported-only chat pane placeholder bubble');
ui_assert(CrmFormat::phoneDisplay('120207123456789012') === 'ID •••9012', 'long internal id not phone-like');
ui_assert(CrmFormat::phoneDisplay('123456789012345@lid') === 'ID •••2345', 'lid jid labelled id');
ui_assert(CrmFormat::phoneDisplay('120207123456@g.us') === 'ID •••3456', 'group jid labelled id');
ui_assert(CrmFormat::phoneDisplay('12345') === 'ID •••2345', 'short internal id labelled');
ui_assert(str_contains($view, 'safe-area-inset-bottom') && str_contains($view, '#crmConversationList{padding-bottom'), 'pagination padding, rows not under footer');
ui_assert(str_contains($read('src/pages/layout.php'), 'h-full flex flex-col min-h-0') && str_contains($read('src/pages/dashboard.php'), 'flex-1 min-h-0'), 'crm height chain flex so footer not clipped by flash');
ui_assert(str_contains($view, '#crmSend:disabled{background:#e2e8f0') && !str_contains($view, 'disabled:opacity-50'), 'disabled send visually grey');
ui_assert(str_contains($view, 'Copied ✓') && str_contains($view, 'white-space:nowrap') && str_contains($view, 'position:sticky;bottom:8px') && str_contains($view, 'scroller.scrollTop+=after-before'), 'copy confirmation fits, toggle sticky + scroll anchor preserved');
ui_assert(str_contains($repo, 'SUM(c.unread_count)'), 'unread total sums message badges tenant-scoped');
ui_assert(str_contains($view, 'crm-pagination') && str_contains($view, 'flex:0 0 auto'), 'pagination pinned footer');
ui_assert(str_contains($view, 'id="crmSend" disabled') && str_contains($view, 'syncSend') && str_contains($view, 'aria-label="Attach a file"'), 'send disabled empty + attach label');
ui_assert(str_contains($view, 'Nothing is assigned to you yet') && str_contains($view, 'No unread conversations'), 'specific empty states');
ui_assert(str_contains($view, 'Messages shown') && !str_contains($view, 'Recent messages'), 'shown-of-total relabel');
$huge = CrmFormat::renderBody("```\n" . implode("\n", array_fill(0, 20, 'line')) . "\n```");
ui_assert(str_contains($huge, 'crm-code-copy') && str_contains($huge, 'crm-code-collapsed') && str_contains($huge, 'Show more'), 'huge code copy+collapse');
ui_assert(str_contains(CrmFormat::renderBody("```\nx\n```"), 'crm-code-copy'), 'small code copy button');
ui_assert(!str_contains($view, '#475569'), 'contrast: no slate-600 hex left in CRM view');

// Last visual flaws: pagination disabled state, assigned CTA, id titles, specific type labels.
ui_assert(str_contains($view, '.crm-page-disabled{color:#94a3b8;font-weight:400') && substr_count($view, 'aria-disabled="true"') === 2, 'disabled pagination grey non-bold aria-disabled');
ui_assert(str_contains($view, 'margin-bottom:6px') && str_contains($view, 'scroll-snap-type:y proximity') && str_contains($view, 'min-height:68px'), 'pagination bottom margin, last row not cut mid-row');
ui_assert(str_contains($view, '$crmTotalPages > 1'), 'pagination hidden when single page');
ui_assert(str_contains($view, 'View all conversations to assign') && str_contains($view, 'Open any conversation and assign it to yourself'), 'assigned empty specific copy + CTA both panes');
ui_assert(CrmFormat::displayName(['saved_name'=>'120207123456789012','phone'=>'120207123456789012']) === 'Unknown contact · ID •••9012', 'raw long id never title');
ui_assert(CrmFormat::displayName(['contact_name'=>'919999999999@s.whatsapp.net','phone'=>'919999999999']) === '+919999999999', 'jid name becomes formatted phone');
ui_assert(CrmFormat::displayName(['saved_name'=>'Asha Verma','phone'=>'919999999999']) === 'Asha Verma', 'real name kept');
ui_assert(CrmFormat::displayName(['phone'=>'']) === 'Unknown contact', 'no identity unknown contact');
ui_assert(CrmFormat::preview('', 'pollCreationMessage') === 'Poll' && CrmFormat::preview('', 'pollUpdateMessage') === 'Poll vote' && CrmFormat::preview('', 'protocolMessage') === 'System update' && CrmFormat::preview('', 'contactMessage') === 'Contact card' && CrmFormat::preview('', 'locationMessage') === 'Location' && CrmFormat::preview('', 'reactionMessage') === 'Reaction', 'raw baileys types specific preview labels');
ui_assert(str_contains($read('worker/inbound-handler.mjs'), "messageType = 'poll_vote'") && str_contains($read('worker/inbound-handler.mjs'), 'Object.keys(content)[0]'), 'worker stores specific type for unsupported kinds');

// Group/newsletter/LID exclusion + media rendering (2026-12-26).
ui_assert(CrmFormat::isCustomerPhone('919999999999') && CrmFormat::isCustomerPhone('+919999999999') && CrmFormat::isCustomerPhone('919999999999@s.whatsapp.net'), 'valid customer phones accepted');
ui_assert(!CrmFormat::isCustomerPhone('120363301269645058@g.us') && !CrmFormat::isCustomerPhone('120363301269645058'), 'group jid/id excluded from CRM');
ui_assert(!CrmFormat::isCustomerPhone('123456789012345@lid') && !CrmFormat::isCustomerPhone('12345678901234') && !CrmFormat::isCustomerPhone('123@newsletter') && !CrmFormat::isCustomerPhone('status@broadcast') && !CrmFormat::isCustomerPhone('123@broadcast'), 'lid/newsletter/broadcast/status excluded');
ui_assert(str_contains($repo, 'customerWhere') && substr_count($repo, 'customerWhere') >= 5, 'customer predicate on list/direct/unread/mark/assign');
ui_assert(CrmFormat::displayName(['phone'=>'12345678901234']) === 'Unknown contact · ID •••1234', 'raw +14-digit title masked');
ui_assert(CrmFormat::phoneDisplay('12345678901234') === 'ID •••1234', '14-digit lid not phone-like');
ui_assert(CrmFormat::preview('[pollCreationMessage] Lunch?') === 'Poll · Lunch?', 'legacy bracket raw type preview');
ui_assert(CrmFormat::preview('{"pollCreationMessage":{"name":"Lunch?"}}') === 'Poll', 'legacy json raw type preview');
ui_assert(CrmFormat::preview('', 'buttonsMessage') === 'Interactive reply' && CrmFormat::preview('', 'deviceSentMessage') === 'No message preview', 'legacy raw types specific/system');
ui_assert(str_contains($view, 'scroll-padding-bottom:72px') && str_contains($view, 'padding-bottom:72px'), 'bottom row scroll padding above footer');
$img = CrmFormat::renderMedia(['message_type'=>'image','media_url'=>'https://cdn.example.test/a.jpg'], null);
ui_assert(str_contains($img, '<img') && str_contains($img, 'loading="lazy"') && str_contains($img, 'target="_blank"') && str_contains($img, 'crm-media-fallback'), 'image thumbnail click-full lazy fallback');
$vid = CrmFormat::renderMedia(['message_type'=>'videoMessage'], 'https://gw.example.test/media.php?file=x.mp4&sig=abc');
ui_assert(str_contains($vid, '<video') && str_contains($vid, 'controls') && str_contains($vid, 'preload="metadata"'), 'video player');
$aud = CrmFormat::renderMedia(['message_type'=>'audio'], 'https://gw.example.test/media.php?file=x.ogg');
ui_assert(str_contains($aud, '<audio') && str_contains($aud, 'controls'), 'audio player');
$doc = CrmFormat::renderMedia(['message_type'=>'document','media_original_name'=>'Price <b>list</b>.pdf','media_mime'=>'application/pdf','media_size'=>204800], 'https://gw.example.test/media.php?file=x.pdf');
ui_assert(str_contains($doc, 'Price &lt;b&gt;list&lt;/b&gt;.pdf') && str_contains($doc, 'application/pdf') && str_contains($doc, '200 KB') && str_contains($doc, '>Open</a>') && str_contains($doc, '>Download</a>'), 'document card name/size/type open/download xss-safe');
$stk = CrmFormat::renderMedia(['message_type'=>'sticker','media_url'=>'https://cdn.example.test/s.webp'], null);
ui_assert(str_contains($stk, 'crm-media-sticker'), 'sticker rendered');
$loc = CrmFormat::renderMedia(['message_type'=>'location','payload_location_name'=>'Shop','payload_latitude'=>'31.2','payload_longitude'=>'75.7'], null);
ui_assert(str_contains($loc, 'Shop') && str_contains($loc, 'Open in Maps'), 'location card with maps link');
$con = CrmFormat::renderMedia(['message_type'=>'contact','body'=>'Asha Verma'], null);
ui_assert(str_contains($con, 'Asha Verma'), 'contact card');
$poll = CrmFormat::renderMedia(['message_type'=>'poll','body'=>'Lunch kab?'], null);
ui_assert(str_contains($poll, 'Lunch kab?'), 'poll card');
$gone = CrmFormat::renderMedia(['message_type'=>'image','media_original_name'=>'old.jpg'], null);
ui_assert(str_contains($gone, 'unavailable') && str_contains($gone, 'old.jpg'), 'expired media fallback with filename');
ui_assert(CrmFormat::safeExternalMediaUrl('javascript:alert(1)') === null && CrmFormat::safeExternalMediaUrl('http://x.test/a.jpg') === null && CrmFormat::safeExternalMediaUrl('https://user:pass@x.test/a.jpg') === null, 'unsafe media urls rejected');
ui_assert(str_contains($view, 'media_secure_url') && str_contains($view, 'renderBubble($msg') && !str_contains($view, "e((string)(\$msg['media_file_path']"), 'signed tenant media, raw path never printed');
ui_assert(str_contains($repo, 'meta_media mm') && str_contains($repo, 'mm.user_id = m.user_id'), 'media join tenant-scoped');
ui_assert(str_contains($read('worker/inbound-handler.mjs'), 'meta-media:'), 'worker links inbound media to chat row');

// Realtime search (2026-12-26).
ui_assert(str_contains($view, 'crmSearchClear') && str_contains($view, 'crmSearchStatus') && str_contains($view, 'Searching…'), 'search clear + loading status');
ui_assert(str_contains($view, 'setTimeout(run,250)') && str_contains($view, 'AbortController') && str_contains($view, 'mySeq!==seq'), 'search debounced, race guard latest wins');
ui_assert(str_contains($view, "e.key==='Escape'") && str_contains($view, 'data-filter') && str_contains($view, 'history.replaceState'), 'search escape clear, filter preserved, url synced');
ui_assert(str_contains($view, 'textContent') && str_contains($view, 'replaceChildren'), 'search rows rendered via textContent xss-safe');
ui_assert(str_contains($view, 'method="get"') && str_contains($view, 'id="crmSearchForm"'), 'search no-js form fallback');
ui_assert(str_contains($repo, 'sm.body LIKE') && str_contains($repo, 'st.name LIKE') && str_contains($repo, "ESCAPE '!'"), 'search name/phone/message/tags, wildcards escaped');
$index = $read('public/index.php');
ui_assert(str_contains($index, "'crm-search'") && str_contains($index, 'conversationPreview($row)'), 'crm-search endpoint gated with previews');

// Contacts without conversation + AJAX open + realtime + receipts.
$repo = file_get_contents($root . '/src/crm/CrmRepository.php');
$svc = file_get_contents($root . '/src/crm/CrmService.php');
ui_assert(str_contains($repo, 'is_contact_only') && str_contains($repo, 'findOrCreateConversation'), 'saved contacts listed, start-chat creates conversation');
ui_assert(str_contains($repo, 'RIGHT(REGEXP_REPLACE'), 'contact match by last-10 digits');
ui_assert(str_contains($view, 'openChat') && str_contains($view, 'pushState') && str_contains($view, 'popstate'), 'ajax chat open with back support');
ui_assert(str_contains($view, 'crm-live') && str_contains($view, 'livePoll') && str_contains($view, 'data-msg-id'), 'realtime polling appends without duplicates');
ui_assert(str_contains($view, 'New messages'), 'jump-to-new indicator');
$index = file_get_contents($root . '/public/index.php');
ui_assert(str_contains($index, "'crm-live'") && str_contains($index, 'messageStatuses'), 'crm-live endpoint with tick statuses');
ui_assert(str_contains($svc, "'chat_message_id' => $chatMessageId"), 'crm send carries chat_message_id for ticks');
$data2 = file_get_contents($root . '/src/data/dashboard/crm.data.php');
ui_assert(!str_contains($data2, '/read') && str_contains($data2, 'does NOT'), 'explicit open marks local read only, no whatsapp blue tick');
// Zero provider receipts from CRM: the only readMessages call site in
// the whole worker is the explicit Meta API status:"read" route.
$receiptSites = 0;
foreach (glob($root . '/worker/*.mjs') ?: [] as $wf) {
    $receiptSites += substr_count((string) file_get_contents($wf), 'sock.readMessages(');
}
ui_assert($receiptSites === 1, 'exactly one provider read-receipt call site (explicit Meta API route)');
ui_assert(!str_contains($svc, '/read') && !str_contains($repo, 'readMessages'), 'crm service/repository never queue or send read receipts');
ui_assert(str_contains($view, "unread message<?= (int)\$crmUnreadTotal === 1 ? '' : 's' ?>"), 'singular unread grammar');
$photo = CrmFormat::renderBubble(['id'=>7,'sender_type'=>'contact','message_type'=>'image','body'=>'media.php','media_url'=>'https://x.test/a.jpg','status'=>'received','created_at'=>'2026-12-26 03:00:00'], 'https://x.test/a.jpg');
ui_assert(str_contains($photo, '<img') && !str_contains($photo, '>media.php<'), 'rendered photo has no unavailable caption');
ui_assert(CrmFormat::preview('', 'image') === 'Photo', 'preview labels have no broken glyph icons');

// UI polish regressions: filter row labels, pinned pagination shell, empty details placeholder.
ui_assert(
    str_contains($view, '<span class="crm-filter-label">Read</span>')
    && str_contains($view, '<span class="crm-filter-label">Status</span>')
    && substr_count($view, '<span class="crm-filter-label">Assignment</span>') === 2
    && str_contains($view, '.crm-filter-group{display:flex'),
    'filter rows visibly labeled Read, Status, Assignment'
);
ui_assert(
    str_contains($read('src/pages/dashboard.php'), 'crm-shell flex-1 min-h-0')
    && str_contains($view, '.dashboard.crm-shell{display:flex;flex-direction:column;gap:0;max-width:none')
    && str_contains($view, '.crm-scroll{overflow-y:auto;overflow-x:hidden;min-height:0;flex:1 1 0%}')
    && str_contains($view, '.crm-pagination[hidden]{display:none}')
    && str_contains($read('src/pages/layout.php'), 'overflow-hidden min-h-0')
    && str_contains($read('src/pages/layout.php'), 'h-full min-h-0 min-w-0')
    && str_contains($read('public/index.php'), 'overflow-hidden min-h-0'),
    'crm height chain flex-overrides dashboard grid so pagination stays pinned and unclipped'
);
ui_assert(
    str_contains($view, 'crm-details-empty')
    && str_contains($view, 'No conversation selected')
    && str_contains($view, 'Contact details, tags, notes, assignee, and activity will appear here when you open a chat.'),
    'empty details pane displays centered placeholder'
);

// Regression: clean URLs from base_url() have no '?', so search/live
// fetches must build the query with withQuery(), never append '&q='.
ui_assert(
    str_contains($view, 'const withQuery=')
    && str_contains($view, 'withQuery(sForm.dataset.searchUrl,{q,f,s,a,pr})')
    && str_contains($view, 'withQuery(liveUrl,{q,f,s,a,pr,p:listPage,c:currentConvId,after:lastMsgId})')
    && !str_contains($view, "+'&q='")
    && !str_contains($view, '$crmActorUserId'),
    'crm search/live URLs built with ? separator and actor label variable defined'
);
ui_assert(
    str_contains($index, '$livePage = max(1, min(1000, (int) ($_GET[' . "'p'" . '] ?? 1)));')
    && str_contains($index, 'conversations($userId, $q, ' . '$livePage,'),
    'crm-live respects current list page instead of snapping to page 1'
);

ui_assert(
    str_contains($view, '.crm-ticks-read{color:#53bdeb}')
    && str_contains($view, "classList.toggle('crm-ticks-read'"),
    'read receipts render WhatsApp blue ticks, live and on load'
);
ui_assert(
    str_contains($view, '#crmReply{min-height:36px!important;height:36px;max-height:128px;overflow-y:hidden')
    && str_contains($view, "ta.style.overflowY=ta.scrollHeight>128?'auto':'hidden'"),
    'composer textarea one line, grows with text, scrolls after fixed max'
);

echo "CRM inbox UI contract OK\n";
