<?php

declare(strict_types=1);

/**
 * Execution-risk hardening tests (offline, synthetic data only).
 *
 * Locks in: no curl|bash anywhere in install paths, signed NodeSource
 * apt repo, npm lifecycle scripts disabled in build/CI/setup, shell-free
 * proc_open in operator tools, and BackupOffsite command-template
 * validation ({file}/{name} only, both escapeshellarg-quoted).
 */

$root = dirname(__DIR__);
$passed = 0;
function check(bool $condition, string $message): void
{
    global $passed;
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    $passed++;
}

$dockerfile = (string) file_get_contents($root . '/Dockerfile');
$ci = (string) file_get_contents($root . '/.github/workflows/ci.yml');
$setup = (string) file_get_contents($root . '/setup.php');
$restore = (string) file_get_contents($root . '/scripts/restore.php');
$cloudpanel = (string) file_get_contents($root . '/scripts/setup-cloudpanel.sh');

// No remote-code pipe-to-shell in any install path.
foreach (['Dockerfile' => $dockerfile, 'setup-cloudpanel.sh' => $cloudpanel] as $name => $text) {
    check(!preg_match('/curl[^|\n]*\|\s*(sudo\s+)?(bash|sh)\b/', $text), "{$name} must not pipe curl into a shell");
    check(str_contains($text, 'signed-by=/etc/apt/keyrings/nodesource.gpg'), "{$name} must use the signed NodeSource apt repository");
    check(str_contains($text, 'https://deb.nodesource.com/node_20.x nodistro main'), "{$name} must keep Node.js 20 from NodeSource");
}

// Dependency lifecycle scripts never execute in build, CI, or setup.
check(str_contains($dockerfile, 'npm ci --omit=dev --ignore-scripts'), 'Dockerfile worker install must use --ignore-scripts');
check(str_contains($ci, 'npm ci --ignore-scripts') || str_contains((string) file_get_contents($root . '/worker/.npmrc'), 'ignore-scripts=true'), 'CI worker install must disable lifecycle scripts (flag or worker/.npmrc)');
check(str_contains($cloudpanel, 'npm ci --omit=dev --ignore-scripts'), 'CloudPanel setup worker install must use --ignore-scripts');

// Operator tools are shell-free (array-form proc_open).
check(!str_contains($setup, 'shell_exec'), 'setup.php must not use shell_exec');
check(str_contains($setup, "proc_open(\n        [\$npmCmd, 'ci', '--omit=dev', '--ignore-scripts'"), 'setup.php must install via array-form proc_open with --ignore-scripts');
check(!preg_match('/\bexec\s*\(/', $restore), 'restore.php must not use exec()');
check(str_contains($restore, '[PHP_BINARY, $baseDir . \'/scripts/migrate.php\']'), 'restore.php must run migrations via array-form proc_open');
check(str_contains($restore, "'DB_NAME' => \$targetDb"), 'restore.php must pass DB_NAME via environment, not a command string');

// No git hooks/filters that could execute on checkout/commit.
check(!is_dir($root . '/.githooks') && !is_dir($root . '/.husky'), 'repo must not ship git hooks');
check(!file_exists($root . '/.gitattributes'), 'repo must not ship git filter attributes');

// BackupOffsite command driver: operator template, validated placeholders.
foreach (['BackupConfig', 'BackupOffsite'] as $lib) {
    require_once $root . '/src/lib/' . $lib . '.php';
}
$tmp = sys_get_temp_dir() . '/wgexec-test-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);
$archive = $tmp . '/whatsgateway_2026-12-25_021500_abcd1234.wgbak';
file_put_contents($archive, 'synthetic-archive');
file_put_contents($archive . '.manifest.json', '{"version":1}');

$mkOffsite = static function (string $template) use ($tmp): BackupOffsite {
    $cfg = BackupConfig::normalize([
        'dir' => $tmp,
        'offsite_driver' => 'command',
        'offsite_command' => $template,
    ], $tmp);
    return new BackupOffsite($cfg);
};

$dest = $tmp . '/dest';
mkdir($dest, 0700, true);
$stored = $mkOffsite('cp {file} ' . escapeshellarg($dest) . '/{name}')->put($archive, $archive . '.manifest.json');
check(count($stored) === 2 && is_file($dest . '/' . basename($archive)), 'command driver copies archive+manifest with {file}/{name}');

foreach ([
    'cp {file} {dest}' => 'unknown placeholder must be rejected',
    'cp archive.wgbak /tmp/x' => 'template without {file} must be rejected',
] as $template => $message) {
    try {
        $mkOffsite($template)->put($archive, $archive . '.manifest.json');
        check(false, $message . ' (expected exception)');
    } catch (Throwable) {
        check(true, $message);
    }
}

foreach (glob($tmp . '/dest/*') ?: [] as $file) {
    unlink($file);
}
rmdir($dest);
unlink($archive);
unlink($archive . '.manifest.json');
rmdir($tmp);

echo "execution-risk-hardening: {$passed} checks passed\n";
