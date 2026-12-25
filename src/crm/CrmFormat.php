<?php
declare(strict_types=1);
/** CRM presentation helpers: previews, times, avatars, safe markdown. */
final class CrmFormat
{
    private static function typeLabel(?string $type): ?string
    {
        $t = strtolower(trim((string)$type));
        $labels = ['image'=>'🖼 Photo','video'=>'🎬 Video','audio'=>'🎤 Voice message','ptt'=>'🎤 Voice message','document'=>'📄 Document','sticker'=>'Sticker','location'=>'📍 Location','live_location'=>'📍 Live location','contact'=>'Contact card','contacts'=>'Contact card','media'=>'📎 Attachment','file'=>'📎 Attachment','reaction'=>'Reaction','button_reply'=>'Button reply','list_reply'=>'List reply','interactive'=>'Interactive reply','template'=>'Template message','poll'=>'📊 Poll','order'=>'🛒 Order','product'=>'Product','catalog'=>'Catalog','call'=>'📞 Call','system'=>'System update','protocol'=>'System update','revoke'=>'Message deleted','edited'=>'Edited message'];
        if (isset($labels[$t])) return $labels[$t];
        if ($t === '' || $t === 'text' || $t === 'conversation' || $t === 'extended_text') return null;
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
                foreach (['text','body','caption','title','display_text','name','description'] as $k) {
                    if (!empty($j[$k]) && is_string($j[$k])) { $b = trim($j[$k]); break; }
                }
                if ($b !== '' && ($b[0] === '{' || $b[0] === '[')) $b = '';
            }
        }
        if (preg_match('/^\[([a-z_]+)\]\s*(.*)$/is', $b, $m)) {
            $inner = self::typeLabel($m[1]) ?? $label ?? 'Attachment';
            $caption = trim((string)($m[2] ?? ''));
            return $caption === '' ? $inner : $inner . ' · ' . self::preview($caption);
        }
        if ($b === '') return $label ?? ($url ? '📎 Attachment' : 'Message');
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
            if ($hadUrl) return '🔗 Link';
            return $url ? '📎 Attachment' : 'Message';
        }
        $excerpt = mb_strlen($b) > 90 ? mb_substr($b, 0, 90) . '…' : $b;
        if ($label !== null) return $label . ' · ' . (mb_strlen($b) > 70 ? mb_substr($b, 0, 70) . '…' : $b);
        return $excerpt;
    }
    public static function mediaLabel(?string $type, ?string $url): ?string
    {
        $label = self::typeLabel($type);
        if ($label !== null && !in_array(strtolower(trim((string)$type)), ['reaction','button_reply','list_reply','interactive','template','system','protocol','revoke','edited'], true)) return $label;
        if ($url) return '📎 Attachment';
        return null;
    }
    public static function isEmptyMessage(?string $body, ?string $type, ?string $url): bool
    {
        return trim((string)$body) === '' && self::mediaLabel($type, $url) === null && self::typeLabel($type) === null;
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
                    $out .= '<pre class="crm-code"><code>' . htmlspecialchars(rtrim(implode("\n", $code), "\n"), ENT_QUOTES, 'UTF-8') . '</code></pre>';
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
            $out .= '<pre class="crm-code"><code>' . htmlspecialchars(rtrim(implode("\n", $code), "\n"), ENT_QUOTES, 'UTF-8') . '</code></pre>';
        }
        $flush();
        return $out;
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
    public static function ticks(?string $status): string
    {
        return match (strtolower(trim((string)$status))) {
            'read', 'seen' => '✓✓', 'delivered' => '✓✓', 'sent' => '✓',
            'queued', 'pending', 'processing' => '◷', 'failed', 'error' => '!',
            default => '',
        };
    }
    public static function phoneDisplay(?string $phone): string
    {
        $p = preg_replace('/\D+/', '', (string)$phone) ?? '';
        return $p === '' ? '' : '+' . $p;
    }
}
