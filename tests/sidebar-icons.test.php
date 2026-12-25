<?php
declare(strict_types=1);
// Every sidebar icon name must have a distinct SVG path (no fallback duplicates).
$s = file_get_contents(__DIR__ . '/../src/pages/components/sidebar.php');
preg_match_all("/'icon' => '([^']+)'/", $s, $used);
preg_match_all("/^    '([^']+)' =>/m", $s, $defined);
$missing = array_diff(array_unique($used[1]), $defined[1]);
$fail = 0;
foreach (['bot', 'mail', 'plug', 'tools', 'store', 'memory'] as $icon) {
    $ok = in_array($icon, $defined[1], true);
    echo ($ok ? "ok" : "FAIL") . " - personal assistant icon '$icon' defined\n";
    if (!$ok) $fail++;
}
echo ($missing ? "FAIL" : "ok") . " - no missing sidebar icons" . ($missing ? ': ' . implode(',', $missing) : '') . "\n";
if ($missing) $fail++;
exit($fail ? 1 : 0);
