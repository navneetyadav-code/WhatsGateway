<?php

declare(strict_types=1);

/**
 * PHP test runner with tier discovery (see tests/tiers.json).
 *
 *   php scripts/run-php-tests.php          offline tier: tests/*.test.php
 *                                          minus db/gated exceptions
 *   php scripts/run-php-tests.php --db     db tier only, serially
 *                                          (real MySQL; each file self-guards
 *                                          on DB_NAME ending in _test)
 *
 * Every file runs as a subprocess so one fatal cannot mask the rest.
 * Exit code is non-zero if any file fails; counts are always printed.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
$tiers = json_decode((string) file_get_contents($root . '/tests/tiers.json'), true);
if (!is_array($tiers)) {
    fwrite(STDERR, "run-php-tests: tests/tiers.json is missing or invalid\n");
    exit(2);
}

$dbMode = in_array('--db', $argv ?? [], true);
if ($dbMode) {
    $files = array_values(array_filter(
        $tiers['db'] ?? [],
        static fn ($rel) => is_string($rel) && str_ends_with($rel, '.php')
    ));
} else {
    $exceptions = array_flip(array_merge($tiers['db'] ?? [], $tiers['gated'] ?? []));
    $files = [];
    foreach (glob($root . '/tests/*.test.php') ?: [] as $path) {
        $rel = 'tests/' . basename($path);
        if (!isset($exceptions[$rel])) {
            $files[] = $rel;
        }
    }
    sort($files);
}

if ($files === []) {
    fwrite(STDERR, "run-php-tests: no test files selected\n");
    exit(2);
}

$passed = [];
$failed = [];
foreach ($files as $rel) {
    $started = microtime(true);
    $process = proc_open(
        [PHP_BINARY, $root . '/' . $rel],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $root
    );
    if (!is_resource($process)) {
        $failed[] = $rel;
        echo "FAIL {$rel} (could not spawn)\n";
        continue;
    }
    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    $elapsed = number_format(microtime(true) - $started, 2);
    if ($exitCode === 0) {
        $passed[] = $rel;
        echo "PASS {$rel} ({$elapsed}s)\n";
    } else {
        $failed[] = $rel;
        echo "FAIL {$rel} (exit {$exitCode}, {$elapsed}s)\n";
        $tail = trim($stdout . "\n" . $stderr);
        if ($tail !== '') {
            foreach (array_slice(explode("\n", $tail), -25) as $line) {
                echo "    {$line}\n";
            }
        }
    }
}

printf(
    "run-php-tests (%s): %d passed, %d failed, %d total\n",
    $dbMode ? 'db' : 'offline',
    count($passed),
    count($failed),
    count($files)
);
exit($failed === [] ? 0 : 1);
