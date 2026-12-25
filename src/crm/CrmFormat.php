<?php
declare(strict_types=1);
/** CRM presentation helpers: previews, times, avatars, safe markdown. */
final class CrmFormat
{
    public static function preview(?string $body, ?string $type = null): string
    {
        $t = strtolower(trim((string)$type));
        $labels = ['image'=>'🖼 Photo','video'=>'🎬 Video','audio'=>'🎤 Voice message','document'=>'📄 Document','sticker'=>'Sticker','location'=>'📍 Location','contact'=>'Contact card','media'=>'📎 Attachment','file'=>'📎 Attachment'];
        $b = trim((string)$body);
        if (preg_match('/^\[(image|video|audio|document|sticker|media|file)\]\s*(.*)$/is', $b, $m)) {
            $label = $labels[strtolower($m[1])] ?? 'Message';
            $caption = trim((string)($m[2] ?? ''));
            return $caption === '' ? $label : $label . ' · ' . self::preview($caption);
        }
        if ($b === '') {
            return $labels[$t] ?? 'Message';
        }
        // Code fences / tables / headings: preview their text, not syntax.
        $b = preg_replace('/^```[a-zA-Z0-9_-]*\s*$/m', '', $b) ?? $b;
        $b = preg_replace('/^\|?[\s:|-]+\|?$/m', '', $b) ?? $b;
        $b = str_replace('|', ' ', $b);
        $b = preg_replace('/^#{1,6}\s+/m', '', $b) ?? $b;
        $b = preg_replace('/^[-*+]\s+/m', '', $b) ?? $b;
        if (preg_match('#^https?://\S+$#', trim($b))) return '🔗 Link';
        // Strip URLs, raw ids and markdown markers from previews.
        $b = preg_replace('#https?://\S+#', '', $b) ?? $b;
        $b = preg_replace('/\b\d{12,}(@\S+)?\b/', '', $b) ?? $b;
        $b = str_replace(['*','_','~','`'], '', $b);
        $b = trim(preg_replace('/\s+/', ' ', $b) ?? '');
        if ($b === '') return $labels[$t] ?? 'Message';
        if (isset($labels[$t]) && $t !== 'text') return $labels[$t] . ' · ' . (mb_strlen($b) > 70 ? mb_substr($b, 0, 70) . '…' : $b);
        return mb_strlen($b) > 90 ? mb_substr($b, 0, 90) . '…' : $b;
    }
    public static function mediaLabel(?string $type, ?string $url): ?string
    {
        $t = strtolower(trim((string)$type));
        $labels = ['image'=>'🖼 Photo','video'=>'🎬 Video','audio'=>'🎤 Voice message','document'=>'📄 Document','sticker'=>'Sticker'];
        if (isset($labels[$t])) return $labels[$t];
        if ($url) return '📎 Attachment';
        return null;
    }
    public static function isEmptyMessage(?string $body, ?string $type, ?string $url): bool
    {
        return trim((string)$body) === '' && self::mediaLabel($type, $url) === null;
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
        $parts = preg_split('/^```([a-zA-Z0-9_-]*)\s*$\n?(.*?)^```\s*$/ms', $body, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) $parts = [$body];
        $out = '';
        for ($i = 0; $i < count($parts); $i++) {
            if ($i % 3 === 1) { // language, next part is code
                $code = htmlspecialchars(rtrim((string)($parts[$i + 1] ?? ''), "\n"), ENT_QUOTES, 'UTF-8');
                $out .= '<pre class="crm-code"><code>' . $code . '</code></pre>';
                $i++;
                continue;
            }
            $out .= self::renderInlineTables((string)$parts[$i]);
        }
        return $out;
    }
    private static function renderInlineTables(string $body): string
    {
        $lines = explode("\n", $body);
        $out = ''; $buf = []; $table = [];
        $flush = static function () use (&$out, &$buf): void {
            if ($buf !== []) { $out .= self::renderInline(implode("\n", $buf)); $buf = []; }
        };
        $flushTable = static function () use (&$out, &$table): void {
            if ($table === []) return;
            $out .= '<span class="crm-table-wrap"><table class="crm-table">';
            foreach ($table as $ri => $cells) {
                $out .= '<tr>';
                foreach ($cells as $cell) {
                    $tag = $ri === 0 ? 'th' : 'td';
                    $out .= '<' . $tag . '>' . self::renderInline(trim($cell)) . '</' . $tag . '>';
                }
                $out .= '</tr>';
            }
            $out .= '</table></span>'; $table = [];
        };
        foreach ($lines as $line) {
            $t = trim($line);
            if (preg_match('/^\|?[\s:|-]+\|?$/', $t) && str_contains($t, '-')) continue; // separator
            if (str_contains($t, '|') && substr_count($t, '|') >= 2) {
                $flush();
                $table[] = array_values(array_filter(array_map('trim', explode('|', trim($t, '|'))), static fn($c) => $c !== '' || true));
                continue;
            }
            $flushTable(); $buf[] = $line;
        }
        $flush(); $flushTable();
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
