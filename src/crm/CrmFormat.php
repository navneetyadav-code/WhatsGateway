<?php
declare(strict_types=1);
/** CRM presentation helpers: previews, times, avatars, safe markdown. */
final class CrmFormat
{
    private static function typeLabel(?string $type): ?string
    {
        $t = strtolower(trim((string)$type));
        // Raw Baileys content keys stored by older worker versions.
        $raw = ['imagemessage'=>'image','videomessage'=>'video','audiomessage'=>'audio','documentmessage'=>'document','stickermessage'=>'sticker','contactmessage'=>'contact','contactsarraymessage'=>'contact','locationmessage'=>'location','livelocationmessage'=>'live_location','reactionmessage'=>'reaction','buttonsresponsemessage'=>'button_reply','templatebuttonreplymessage'=>'button_reply','listresponsemessage'=>'list_reply','interactiveresponsemessage'=>'interactive','pollcreationmessage'=>'poll','pollupdatemessage'=>'poll_vote','protocolmessage'=>'protocol','editedmessage'=>'edited','viewoncemessage'=>'media','viewoncemessagev2'=>'media','ephemeralmessage'=>'text','extendedtextmessage'=>'text','ptv'=>'video','gif'=>'video','groupinvite'=>'group_invite','requestphone'=>'phone_request','newsletter'=>'channel','pollcreationmessagev2'=>'poll','pollcreationmessagev3'=>'poll','pollupdatemessagev2'=>'poll_vote','keepinchatmessage'=>'system','pinmessage'=>'system','senderkeydistributionmessage'=>'system','messagehistorybundle'=>'system','ordermessage'=>'order','productmessage'=>'product','catalogmessage'=>'catalog','groupinvitemessage'=>'group_invite','requestphonenumbermessage'=>'phone_request','calllogmessage'=>'call','paymentmessage'=>'payment','requestpaymentmessage'=>'payment','sendpaymentmessage'=>'payment','invoicemessage'=>'payment','albummessage'=>'media','eventmessage'=>'event','newsletteradmininvitemessage'=>'channel','statusmentionmessage'=>'system','botinvokemessage'=>'system','scheduledcallcreationmessage'=>'call','devicesentmessage'=>'text','buttonsmessage'=>'interactive','templatemessage'=>'template','listmessage'=>'interactive','interactivemessage'=>'interactive','nativeflowmessage'=>'interactive','carouselmessage'=>'media','richresponsemessage'=>'text','botforwardedmessage'=>'text','placeholdermessage'=>'system','lottlestickermessage'=>'sticker','stickerpackmessage'=>'sticker','groupstatusmessage'=>'system','statusnotificationmessage'=>'system','newsletterfollowerinvitemessage'=>'channel','sendervideomessage'=>'video','ptvmessage'=>'video','viewoncemessagev2extension'=>'media','documentwithcaptionmessage'=>'document','imagewithcaptionmessage'=>'image','videowithcaptionmessage'=>'video','highlystructuredmessage'=>'template','smbappstatefetchrequestmessage'=>'system','appstatesyncmessage'=>'system','historysyncnotification'=>'system','peerdataoperationrequestmessage'=>'system','groupmentionmessage'=>'system'];
        $squashed = str_replace(['_','-',' '], '', $t);
        if (isset($raw[$squashed])) $t = $raw[$squashed];
        $labels = ['image'=>'Photo','video'=>'Video','audio'=>'Voice message','ptt'=>'Voice message','document'=>'Document','sticker'=>'Sticker','location'=>'Location','live_location'=>'Live location','contact'=>'Contact card','contacts'=>'Contact card','media'=>'Attachment','file'=>'Attachment','reaction'=>'Reaction','button_reply'=>'Button reply','list_reply'=>'List reply','interactive'=>'Interactive reply','template'=>'Template message','poll'=>'Poll','order'=>'Order','product'=>'Product','catalog'=>'Catalog','call'=>'Call','group_invite'=>'Group invite','phone_request'=>'Phone number request','channel'=>'Channel update','unknown'=>'Unsupported message','system'=>'System update','protocol'=>'System update','revoke'=>'Message deleted','edited'=>'Edited message','poll_vote'=>'Poll vote','payment'=>'Payment','event'=>'Event','invite'=>'Invite','pin'=>'Pinned message','keep_in_chat'=>'Kept in chat'];
        if (isset($labels[$t])) return $labels[$t];
        if ($t === '' || $t === 'text' || $t === 'conversation' || $t === 'extended_text' || $t === 'message') return null;
        return ucfirst(str_replace('_', ' ', $t));
    }
    public static function preview(?string $body, ?string $type = null, ?string $url = null): string
    {
        $label = self::typeLabel($type);
        $b = trim((string)$body);
        // JSON payloads stored as body: preview their human text field.
        if (str_starts_with($b, '{') || str_starts_with($b, '[')) {
            $j = json_decode($b, true);
            if (is_array($j)) {
                foreach (['type','message_type','messageType','kind'] as $tk) {
                    if (!empty($j[$tk]) && is_string($j[$tk])) { $label = self::typeLabel($j[$tk]) ?? $label; break; }
                }
                if ($label === null) {
                    foreach (array_keys($j) as $jk) {
                        // Only raw Baileys content keys (…Message), never
                        // arbitrary JSON fields like id/flow.
                        if (!preg_match('/Message(V2|V3)?$/', (string)$jk)) continue;
                        $candidate = self::typeLabel((string)$jk);
                        if ($candidate !== null && $candidate !== 'Unsupported message') { $label = $candidate; break; }
                    }
                }
                foreach (['text','body','caption','title','display_text','name','description'] as $k) {
                    if (!empty($j[$k]) && is_string($j[$k])) { $b = trim($j[$k]); break; }
                }
                if ($b !== '' && ($b[0] === '{' || $b[0] === '[')) return $label ?? 'Interactive message';
            }
        }
        if (preg_match('/^\[([A-Za-z0-9_]+)\]\s*(.*)$/is', $b, $m)) {
            $inner = self::typeLabel($m[1]) ?? $label;
            $caption = trim((string)($m[2] ?? ''));
            if ($inner === null) return $caption === '' ? 'No message preview' : self::preview($caption);
            return $caption === '' ? $inner : $inner . ' · ' . self::preview($caption);
        }
        if (preg_match('/^\[?message\]?$/i', $b)) $b = '';
        if ($b === '') return $label ?? ($url ? 'Attachment' : 'No message preview');
        $hadUrl = (bool)preg_match('#https?://\S+#', $b);
        $hadCode = str_contains($b, '```') || str_contains($b, '~~~');
        // Fences (closed, unclosed, language-tagged, content on same line).
        $b = preg_replace('/^\s*(?:```|~~~)[a-zA-Z0-9_+.#-]*[ \t]*/m', '', $b) ?? $b;
        $b = preg_replace('/^\|?[\s:|-]+\|?$/m', '', $b) ?? $b;
        $b = str_replace('|', ' ', $b);
        $b = preg_replace('/^#{1,6}\s+/m', '', $b) ?? $b;
        $b = preg_replace('/^[-*+]\s+/m', '', $b) ?? $b;
        $b = preg_replace('#https?://\S+#', '', $b) ?? $b;
        $b = preg_replace('/\b\d{12,}(@\S+)?\b/', '', $b) ?? $b;
        $b = preg_replace('/\b[0-9a-f]{24,}\b/i', '', $b) ?? $b;
        $b = str_replace(['*','_','~','`'], '', $b);
        $b = trim(preg_replace('/\s+/', ' ', $b) ?? '');
        if ($b === '') {
            if ($label !== null) return $label;
            if ($hadCode) return 'Code snippet';
            if ($hadUrl) return 'Link';
            if (preg_match('/@(?:s\.whatsapp\.net|g\.us|lid)\b|\b\d{10,}\b/', (string)$body)) return 'Phone number';
            return $url ? 'Attachment' : 'No message preview';
        }
        $excerpt = mb_strlen($b) > 90 ? mb_substr($b, 0, 90) . '…' : $b;
        if ($label !== null) return $label . ' · ' . (mb_strlen($b) > 70 ? mb_substr($b, 0, 70) . '…' : $b);
        return $excerpt;
    }
    /** List-row preview: latest meaningful message wins; honest fallback. */
    public static function conversationPreview(array $row): string
    {
        if (($row['latest_type'] ?? null) !== null || trim((string)($row['latest_body'] ?? '')) !== '' || !empty($row['latest_media_url'])) {
            return self::preview($row['latest_body'] ?? null, $row['latest_type'] ?? null, $row['latest_media_url'] ?? null);
        }
        $last = trim((string)($row['last_message'] ?? ''));
        if ($last !== '' && !preg_match('/^\[?message\]?$/i', $last)) return self::preview($last);
        return (int)($row['message_count'] ?? 0) > 0 ? 'Unsupported message' : 'No messages yet';
    }
    /** Full date+time unless today/yesterday (Activity panel). */
    public static function activityTime(?string $ts, ?int $now = null): string
    {
        if (!$ts || ($t = strtotime($ts)) === false) return '';
        $now ??= time();
        if (date('Y-m-d', $t) === date('Y-m-d', $now)) return 'Today ' . date('g:i A', $t);
        if (date('Y-m-d', $t) === date('Y-m-d', $now - 86400)) return 'Yesterday ' . date('g:i A', $t);
        return date('j M Y, g:i A', $t);
    }
    public static function mediaLabel(?string $type, ?string $url): ?string
    {
        $label = self::typeLabel($type);
        if ($label !== null && !in_array(strtolower(trim((string)$type)), ['reaction','button_reply','list_reply','interactive','template','system','protocol','revoke','edited'], true)) return $label;
        if ($url) return 'Attachment';
        return null;
    }
    public static function isEmptyMessage(?string $body, ?string $type, ?string $url): bool
    {
        return trim((string)$body) === '' && self::mediaLabel($type, $url) === null && self::typeLabel($type) === null;
    }
    /** Bubble text for a message with no renderable body/media. */
    public static function placeholderLabel(?string $type): string
    {
        return self::typeLabel($type) ?? 'Unsupported message';
    }
    public static function relativeTime(?string $ts, ?int $now = null): string
    {
        if (!$ts) return '';
        $t = strtotime($ts); if ($t === false) return '';
        $now ??= time();
        if (date('Y-m-d', $t) === date('Y-m-d', $now)) return date('g:i A', $t);
        if (date('Y-m-d', $t) === date('Y-m-d', $now - 86400)) return 'Yesterday';
        if ($now - $t < 7 * 86400) return date('D', $t);
        return date('j M Y', $t);
    }
    public static function clockTime(?string $ts): string
    {
        $t = $ts ? strtotime($ts) : false;
        return $t === false ? '' : date('g:i A', $t);
    }
    public static function dayLabel(?string $ts, ?int $now = null): string
    {
        if (!$ts || ($t = strtotime($ts)) === false) return '';
        $now ??= time();
        if (date('Y-m-d', $t) === date('Y-m-d', $now)) return 'Today';
        if (date('Y-m-d', $t) === date('Y-m-d', $now - 86400)) return 'Yesterday';
        return date('j M Y', $t);
    }
    public static function initials(string $name): string
    {
        $letters = [];
        foreach (preg_split('/\s+/', trim($name)) ?: [] as $part) {
            if (preg_match('/\p{L}/u', $part, $m)) $letters[] = mb_strtoupper($m[0]);
            if (count($letters) === 2) break;
        }
        return $letters !== [] ? implode('', $letters) : '#';
    }
    public static function avatarColor(string $seed): string
    {
        $palette = ['#0f766e','#1d4ed8','#7c3aed','#be185d','#b45309','#0369a1','#15803d','#a21caf'];
        return $palette[abs(crc32($seed)) % count($palette)];
    }
    /** Escape first, then render WhatsApp markdown + code fences/tables. XSS-safe. */
    public static function renderBody(string $body): string
    {
        $lines = explode("\n", str_replace("\r\n", "\n", $body));
        $out = ''; $buf = []; $code = null; $fenceLen = 0; $fenceChar = '`';
        $flush = static function () use (&$out, &$buf): void {
            if ($buf !== []) { $out .= self::renderInlineTables(implode("\n", $buf)); $buf = []; }
        };
        foreach ($lines as $line) {
            if ($code !== null) {
                if (preg_match('/^\s*(' . preg_quote($fenceChar, '/') . '{' . $fenceLen . ',})\s*$/', $line)) {
                    $out .= self::renderCodeBlock(implode("\n", $code));
                    $code = null;
                } else {
                    $code[] = $line;
                }
                continue;
            }
            // Opening fence: ```lang, ```lang code..., ~~~, indented; \``` is escaped.
            if (preg_match('/^\s*(`{3,}|~{3,})[a-zA-Z0-9_+.#-]*[ \t]?(.*)$/', $line, $m)) {
                $flush();
                $fenceChar = $m[1][0]; $fenceLen = strlen($m[1]); $code = [];
                if (trim((string)$m[2]) !== '') $code[] = (string)$m[2];
                continue;
            }
            $buf[] = str_replace('\\```', '```', $line);
        }
        if ($code !== null) { // unclosed fence: still code, never literal fence
            $out .= self::renderCodeBlock(implode("\n", $code));
        }
        $flush();
        return $out;
    }
    private static function renderCodeBlock(string $code): string
    {
        $code = rtrim($code, "\n");
        $huge = substr_count($code, "\n") >= 12 || mb_strlen($code) > 800;
        $cls = $huge ? 'crm-code crm-code-collapsed' : 'crm-code';
        $html = '<span class="crm-code-wrap"><button type="button" class="crm-code-copy" aria-label="Copy code">Copy</button>'
            . '<pre class="' . $cls . '"><code>' . htmlspecialchars($code, ENT_QUOTES, 'UTF-8') . '</code></pre>';
        if ($huge) $html .= '<button type="button" class="crm-code-toggle" aria-expanded="false">Show more</button>';
        return $html . '</span>';
    }
    private static function renderInlineTables(string $body): string
    {
        $lines = explode("\n", $body);
        $out = ''; $buf = [];
        $flush = static function () use (&$out, &$buf): void {
            if ($buf !== []) { $out .= self::renderInline(implode("\n", $buf)); $buf = []; }
        };
        $isSep = static fn(string $t): bool => (bool)preg_match('/^\|?[\s:|-]+\|?$/', $t) && str_contains($t, '-');
        $cells = static function (string $t): array {
            $t = trim($t);
            if (str_starts_with($t, '|')) $t = substr($t, 1);
            if (str_ends_with($t, '|')) $t = substr($t, 0, -1);
            return array_map('trim', explode('|', $t));
        };
        for ($i = 0; $i < count($lines); $i++) {
            $t = trim($lines[$i]);
            // Table only when header row is followed by separator row.
            if (str_contains($t, '|') && $i + 1 < count($lines) && $isSep(trim($lines[$i + 1]))) {
                $flush();
                $header = $cells($t);
                $out .= '<span class="crm-table-wrap"><table class="crm-table"><thead><tr>';
                foreach ($header as $cell) $out .= '<th>' . self::renderInline($cell) . '</th>';
                $out .= '</tr></thead><tbody>';
                $i += 2;
                for (; $i < count($lines); $i++) {
                    $row = trim($lines[$i]);
                    if (!str_contains($row, '|') || $row === '') { $i--; break; }
                    $rc = $cells($row);
                    $out .= '<tr>';
                    for ($c = 0; $c < count($header); $c++) $out .= '<td>' . self::renderInline($rc[$c] ?? '') . '</td>';
                    $out .= '</tr>';
                }
                $out .= '</tbody></table></span>';
                continue;
            }
            if ($isSep($t)) continue;
            $buf[] = $lines[$i];
        }
        $flush();
        return $out;
    }
    private static function renderInline(string $body): string
    {
        $h = htmlspecialchars($body, ENT_QUOTES, 'UTF-8');
        $h = preg_replace('/\*\*([^*\n]{1,200})\*\*/', '<strong>$1</strong>', $h) ?? $h;
        $h = preg_replace('/\*([^*\n]{1,200})\*/', '<strong>$1</strong>', $h) ?? $h;
        $h = str_replace('*', '', $h);
        $h = preg_replace('/(?<![\w])_([^_\n]{1,200})_(?![\w])/', '<em>$1</em>', $h) ?? $h;
        $h = preg_replace('/~([^~\n]{1,200})~/', '<s>$1</s>', $h) ?? $h;
        $h = preg_replace('/`([^`\n]{1,500})`/', '<code class="crm-inline-code">$1</code>', $h) ?? $h;
        return $h;
    }

    /** Canonical CRM message type from stored/raw Baileys type names. */
    public static function canonicalType(?string $type): string
    {
        $t = strtolower(trim((string)$type));
        $squashed = str_replace(['_','-',' '], '', $t);
        $raw = ['imagemessage'=>'image','imagewithcaptionmessage'=>'image','videomessage'=>'video','ptvmessage'=>'video','audiomessage'=>'audio','documentmessage'=>'document','documentwithcaptionmessage'=>'document','stickermessage'=>'sticker','lottieStickermessage'=>'sticker','contactmessage'=>'contact','contactsarraymessage'=>'contact','locationmessage'=>'location','livelocationmessage'=>'live_location','pollcreationmessage'=>'poll','pollcreationmessagev2'=>'poll','pollcreationmessagev3'=>'poll'];
        $raw = array_change_key_case($raw, CASE_LOWER);
        if (isset($raw[$squashed])) return $raw[$squashed];
        return $t === '' ? 'text' : $t;
    }
    /**
     * CRM is 1:1 customers only. Real WhatsApp phone ids are 7-13
     * digits (codebase convention: 14+ digits are LIDs/internal ids);
     * group/newsletter/broadcast/status/LID JIDs are never customers.
     */
    public static function isCustomerPhone(?string $phone): bool
    {
        $raw = trim((string)$phone);
        if ($raw === '' || preg_match('/@(?:g\.us|lid|newsletter|broadcast)\b/i', $raw)) return false;
        if (strcasecmp($raw, 'status@broadcast') === 0) return false;
        return (bool)preg_match('/^(?:\+[1-9]\d{6,12}|[1-9]\d{6,12}(?:@s\.whatsapp\.net)?)$/', $raw);
    }
    public static function formatBytes(?int $bytes): string
    {
        if ($bytes === null || $bytes <= 0) return '';
        if ($bytes < 1024) return $bytes . ' B';
        if ($bytes < 1048576) return round($bytes / 1024, 1) . ' KB';
        return round($bytes / 1048576, 1) . ' MB';
    }
    /** Safe external media URL: https only, real host, no credentials. */
    public static function safeExternalMediaUrl(?string $url): ?string
    {
        $u = trim((string)$url);
        if ($u === '' || strlen($u) > 500) return null;
        $parts = parse_url($u);
        if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https') return null;
        if (empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) return null;
        return $u;
    }
    /**
     * Render one message's media/card. $secureUrl is generated by the
     * caller only for tenant-owned stored files; raw internal paths
     * are never accepted or emitted here. All dynamic text escaped.
     */
    public static function renderMedia(array $msg, ?string $secureUrl = null): string
    {
        $type = self::canonicalType($msg['message_type'] ?? null);
        $label = self::mediaLabel($type, $msg['media_url'] ?? null) ?? self::typeLabel($type);
        $url = $secureUrl !== null && $secureUrl !== '' ? $secureUrl : self::safeExternalMediaUrl($msg['media_url'] ?? null);
        $name = trim((string)($msg['media_original_name'] ?? $msg['payload_media_name'] ?? ''));
        if ($name === '' && $url !== null) $name = basename((string)parse_url($url, PHP_URL_PATH));
        $mime = trim((string)($msg['media_mime'] ?? $msg['payload_media_mime'] ?? ''));
        $size = self::formatBytes(isset($msg['media_size']) ? (int)$msg['media_size'] : (isset($msg['payload_media_size']) ? (int)$msg['payload_media_size'] : null));
        $esc = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $fallback = '<span class="crm-media-fallback" hidden>' . $esc(($label ?? 'Attachment') . ' unavailable — media expired or was not downloaded' . ($name !== '' ? ' · ' . $name : '')) . '</span>';
        $onerr = ' onerror="this.hidden=true;this.nextElementSibling.hidden=false"';
        if (in_array($type, ['image','sticker'], true)) {
            if ($url === null) return '<span class="crm-media-card">' . $esc(($label ?? 'Photo') . ' unavailable — media expired or was not downloaded' . ($name !== '' ? ' · ' . $name : '')) . '</span>';
            $cls = $type === 'sticker' ? 'crm-media-sticker' : 'crm-media-img';
            return '<a class="crm-media-link" href="' . $esc($url) . '" target="_blank" rel="noopener noreferrer">'
                . '<img class="' . $cls . '" src="' . $esc($url) . '" alt="' . $esc($label ?? 'Photo') . '" loading="lazy" referrerpolicy="no-referrer"' . $onerr . '>' . $fallback . '</a>';
        }
        if ($type === 'video') {
            if ($url === null) return '<span class="crm-media-card">' . $esc('Video unavailable — media expired or was not downloaded' . ($name !== '' ? ' · ' . $name : '')) . '</span>';
            return '<video class="crm-media-video" controls preload="metadata" playsinline src="' . $esc($url) . '"' . $onerr . '></video>' . $fallback;
        }
        if (in_array($type, ['audio','ptt'], true)) {
            if ($url === null) return '<span class="crm-media-card">' . $esc('Voice message unavailable — media expired or was not downloaded') . '</span>';
            return '<audio class="crm-media-audio" controls preload="metadata" src="' . $esc($url) . '"' . $onerr . '></audio>' . $fallback;
        }
        if (in_array($type, ['document','media','file','attachment'], true) || ($url !== null && $label !== null)) {
            $docName = $name !== '' ? $name : 'Document';
            $meta = trim(($mime !== '' ? $mime : 'File') . ($size !== '' ? ' · ' . $size : ''));
            if ($url === null) return '<span class="crm-media-card"><strong>' . $esc($docName) . '</strong><br><small>' . $esc($meta . ' · unavailable — media expired or was not downloaded') . '</small></span>';
            return '<span class="crm-media-card"><strong>' . $esc($docName) . '</strong><br><small>' . $esc($meta) . '</small><br>'
                . '<a href="' . $esc($url) . '" target="_blank" rel="noopener noreferrer">Open</a> · '
                . '<a href="' . $esc($url) . '" download rel="noopener noreferrer">Download</a></span>';
        }
        if (in_array($type, ['location','live_location'], true)) {
            $place = trim((string)($msg['payload_location_name'] ?? ''));
            $addr = trim((string)($msg['payload_location_address'] ?? ''));
            $lat = $msg['payload_latitude'] ?? null; $lng = $msg['payload_longitude'] ?? null;
            $html = '<span class="crm-media-card">📍 <strong>' . $esc($place !== '' ? $place : ($label ?? 'Location')) . '</strong>';
            if ($addr !== '') $html .= '<br><small>' . $esc($addr) . '</small>';
            if (is_numeric($lat) && is_numeric($lng)) {
                $map = 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($lat . ',' . $lng);
                $html .= '<br><a href="' . $esc($map) . '" target="_blank" rel="noopener noreferrer">Open in Maps</a>';
            }
            return $html . '</span>';
        }
        if ($type === 'contact' || $type === 'contacts') {
            $who = trim((string)($msg['body'] ?? ''));
            return '<span class="crm-media-card">👤 <strong>' . $esc($who !== '' && !preg_match('/^\[.*\]$/', $who) ? $who : 'Contact card') . '</strong></span>';
        }
        if ($type === 'poll' || $type === 'poll_vote') {
            $q = trim((string)($msg['body'] ?? ''));
            return '<span class="crm-media-card">📊 <strong>' . $esc($q !== '' && !preg_match('/^\[.*\]$/', $q) ? $q : ($label ?? 'Poll')) . '</strong></span>';
        }
        return $label !== null ? '<span class="block font-semibold">' . $esc($label) . '</span>' : '';
    }

    /** One chat bubble HTML (shared by page render + realtime append). */
    public static function renderBubble(array $msg, ?string $secureUrl = null, bool $showLabel = false): string
    {
        $mine = in_array((string)($msg['sender_type'] ?? ''), ['agent','bot'], true);
        $media = self::mediaLabel($msg['message_type'] ?? null, $msg['media_url'] ?? null);
        $body = trim((string)($msg['body'] ?? ''));
        // Rendered media must not carry a contradictory filename /
        // unavailable caption underneath (screenshot flaw).
        $mediaHtml = $media !== null ? self::renderMedia($msg, $secureUrl) : '';
        $mediaRendered = str_contains($mediaHtml, '<img') || str_contains($mediaHtml, '<video')
            || str_contains($mediaHtml, '<audio') || str_contains($mediaHtml, '>Open</a>');
        if ($mediaRendered && ($body === (string)($msg['media_original_name'] ?? '')
            || preg_match('/^(media\.php|[^\s]+\.(?:jpe?g|png|webp|gif|mp4|mp3|ogg|pdf|docx?|xlsx?|zip))$/i', $body)
            || str_contains(strtolower($body), 'unavailable'))) {
            $body = '';
        }
        if ($media !== null && ($body === '' || preg_match('/^\[.*\]$/', $body)
            || in_array(self::canonicalType($msg['message_type'] ?? null), ['contact','contacts','poll','poll_vote','location','live_location'], true))) {
            $body = '';
        }
        $esc = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $html = '<div class="flex ' . ($mine ? 'justify-end' : 'justify-start') . ' mb-1.5" data-msg-id="' . (int)($msg['id'] ?? 0) . '" data-sender="' . $esc((string)($msg['sender_type'] ?? '')) . '">'
            . '<div class="crm-bubble ' . ($mine ? 'crm-mine' : 'crm-theirs') . '">';
        if ($showLabel) $html .= '<span class="crm-sender-label block text-[10.5px] font-bold text-teal-800">Assistant</span>';
        if ($media !== null) $html .= $mediaHtml;
        if ($body !== '') {
            $html .= '<span class="whitespace-pre-wrap">' . self::renderBody($body) . '</span>';
        } elseif ($media === null) {
            $html .= '<span class="crm-unsupported">' . $esc(self::placeholderLabel($msg['message_type'] ?? null)) . '</span>';
        }
        $ticks = $mine ? self::ticks($msg['status'] ?? null) : '';
        $html .= '<span class="crm-meta">' . $esc(self::clockTime($msg['created_at'] ?? null))
            . ($ticks !== '' ? ' <span class="crm-ticks' . (in_array(strtolower(trim((string)($msg['status'] ?? ''))), ['read', 'seen'], true) ? ' crm-ticks-read' : '') . '" title="' . $esc((string)($msg['status'] ?? '')) . '">' . $ticks . '</span>' : '')
            . '</span></div></div>';
        return $html;
    }
    public static function ticks(?string $status): string
    {
        return match (strtolower(trim((string)$status))) {
            'read', 'seen' => '✓✓', 'delivered' => '✓✓', 'sent' => '✓',
            'queued', 'pending', 'processing' => '◷', 'failed', 'error' => '!',
            default => '',
        };
    }
    /** Conversation title: real name, else formatted phone, else masked id. Never a raw long id. */
    public static function displayName(array $row): string
    {
        foreach (['saved_name', 'contact_name'] as $k) {
            $n = trim((string)($row[$k] ?? ''));
            if ($n === '') continue;
            $digits = preg_replace('/\D+/', '', $n) ?? '';
            $isIdLike = str_contains($n, '@') || (bool)preg_match('/^[+\d\s().-]+$/', $n);
            if (!$isIdLike) return $n;
            if ($digits !== '' && strlen($digits) <= 13 && !str_contains($n, '@')) return '+' . $digits;
            // id-like name: fall through to phone/id handling below
            $row['phone'] = ($row['phone'] ?? '') !== '' ? $row['phone'] : $n;
            break;
        }
        $phone = self::phoneDisplay((string)($row['phone'] ?? ''));
        if ($phone === '') return 'Unknown contact';
        return str_starts_with($phone, '+') ? $phone : 'Unknown contact · ' . $phone;
    }
    public static function phoneDisplay(?string $phone): string
    {
        $raw = trim((string)$phone);
        $p = preg_replace('/\D+/', '', $raw) ?? '';
        if ($p === '') return '';
        // Internal WhatsApp ids (group/LID jids, long numeric ids) are
        // not phone numbers: never dress them up with a '+'. Show a
        // short labelled tail so rows stay distinguishable.
        $isInternalJid = (bool)preg_match('/@(?:g\.us|lid|broadcast|newsletter)\b/i', $raw);
        if ($isInternalJid || strlen($p) > 13 || strlen($p) < 7) {
            return 'ID •••' . substr($p, -4);
        }
        return '+' . $p;
    }

    public static function normalizeStatus(?string $status): string
    {
        $s = strtolower(trim((string) $status));
        return in_array($s, ['open', 'pending', 'resolved'], true) ? $s : 'open';
    }

    public static function statusLabel(?string $status): string
    {
        return match (self::normalizeStatus($status)) {
            'pending' => 'Pending',
            'resolved' => 'Resolved',
            default => 'Open',
        };
    }

    public static function statusClass(?string $status): string
    {
        return 'crm-status-' . self::normalizeStatus($status);
    }

    public static function historyAssigneeLabel(?string $value, int $currentUserId = 0, array $memberLabels = []): string
    {
        $raw = trim((string) ($value ?? ''));
        if ($raw === '' || $raw === '0') {
            return 'Unassigned';
        }
        $id = (int) $raw;
        if ($id <= 0) {
            return 'Unassigned';
        }
        if ($currentUserId > 0 && $id === $currentUserId) {
            return 'You';
        }
        if (isset($memberLabels[$id]) && trim((string) $memberLabels[$id]) !== '') {
            return (string) $memberLabels[$id];
        }
        return 'User #' . $id;
    }

    public static function historySummary(array $entry, int $currentUserId = 0, array $memberLabels = []): string
    {
        $type = strtolower(trim((string) ($entry['event_type'] ?? '')));
        $actorType = strtolower(trim((string) ($entry['actor_type'] ?? 'user')));
        $from = $entry['from_value'] ?? null;
        $to = $entry['to_value'] ?? null;
        if ($type === 'status') {
            $toLabel = self::statusLabel($to !== null ? (string) $to : 'open');
            $fromLabel = $from !== null && trim((string) $from) !== '' ? self::statusLabel((string) $from) : null;
            if ($actorType === 'inbound' && $fromLabel !== null) {
                return 'Auto-reopened: ' . $fromLabel . ' → ' . $toLabel . ' (inbound)';
            }
            if ($fromLabel !== null) {
                return 'Status: ' . $fromLabel . ' → ' . $toLabel;
            }
            return 'Status set to ' . $toLabel;
        }
        if ($type === 'assignment') {
            $fromLabel = self::historyAssigneeLabel($from !== null ? (string) $from : null, $currentUserId, $memberLabels);
            $toLabel = self::historyAssigneeLabel($to !== null ? (string) $to : null, $currentUserId, $memberLabels);
            return 'Assigned: ' . $fromLabel . ' → ' . $toLabel;
        }
        return 'Updated';
    }

    public static function historyActorLabel(array $entry, int $currentUserId = 0, array $memberLabels = []): string
    {
        $actorType = strtolower(trim((string) ($entry['actor_type'] ?? 'user')));
        if ($actorType === 'inbound') {
            return 'Customer inbound';
        }
        if ($actorType === 'system') {
            return 'System';
        }
        $actorId = (int) ($entry['actor_user_id'] ?? 0);
        if ($currentUserId > 0 && $actorId === $currentUserId) {
            return 'You';
        }
        if ($actorId > 0 && isset($memberLabels[$actorId]) && trim((string) $memberLabels[$actorId]) !== '') {
            return (string) $memberLabels[$actorId];
        }
        return $actorId > 0 ? 'User #' . $actorId : 'Agent';
    }
}
