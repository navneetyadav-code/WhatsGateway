<?php

declare(strict_types=1);

function hygiene_assert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

echo "Running secret hygiene tests (SEC-02)...\n";

$rootDir = dirname(__DIR__);

// 1. Test: No live API keys or private keys in tracked repository files
$scanDirs = ['examples', 'prod', 'public', 'quickstart', 'scripts', 'src', 'config', 'worker', 'docs', 'training', 'reports', 'tests'];
$liveKeyPattern = '/wa_live_[0-9a-f]{24,}/i';
$privateKeyPattern = '/-----BEGIN (?:RSA |EC |OPENSSH |DSA )?PRIVATE KEY-----/';

foreach ($scanDirs as $dir) {
    $fullDir = $rootDir . DIRECTORY_SEPARATOR . $dir;
    if (!is_dir($fullDir)) {
        continue;
    }

    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fullDir));
    foreach ($iterator as $file) {
        if ($file->isDir()) {
            continue;
        }
        $filePath = $file->getPathname();
        if (
            str_contains($filePath, 'node_modules')
            || str_contains($filePath, '.git')
            || str_contains($filePath, 'vendor')
        ) {
            continue;
        }

        $content = file_get_contents($filePath);
        if ($content === false) {
            continue;
        }

        // Skip the regex definition line in this test file itself
        if (realpath($filePath) === realpath(__FILE__)) {
            continue;
        }

        hygiene_assert(
            !preg_match($liveKeyPattern, $content),
            "No live API keys should be embedded in {$filePath}"
        );
        hygiene_assert(
            !preg_match($privateKeyPattern, $content),
            "No private keys should be embedded in {$filePath}"
        );
    }
}

// 2. Test: Root SQL schema files must not contain sensitive INSERT INTO data
$sqlFiles = ['clean_tidb_import.sql', 'schema_export.sql', 'database.sql', 'prod/schema_production.sql'];
foreach ($sqlFiles as $sqlRel) {
    $sqlPath = $rootDir . DIRECTORY_SEPARATOR . $sqlRel;
    if (!file_exists($sqlPath)) {
        continue;
    }

    $content = file_get_contents($sqlPath);
    hygiene_assert(
        !preg_match('/INSERT\s+INTO\s+[`"]?(users|api_keys|whatsapp_sessions)[`"]?/i', $content),
        "SQL schema file {$sqlRel} must not contain production INSERT INTO user/key statements"
    );
}

// 3. Test: Documentation instructions use generic placeholders (no real TiDB users or 32-char hex tokens)
$instructionsPath = $rootDir . '/prod/INSTRUCTIONS.md';
if (file_exists($instructionsPath)) {
    $instructions = file_get_contents($instructionsPath);
    hygiene_assert(
        !preg_match('/\b[A-Za-z0-9]{10,}\.root\b/', $instructions),
        'prod/INSTRUCTIONS.md must not contain live TiDB usernames'
    );
    hygiene_assert(
        !preg_match('/\b[0-9a-f]{32}\b/i', $instructions),
        'prod/INSTRUCTIONS.md must not contain hardcoded 32-char hex worker tokens'
    );
}

// 4. Test: Demo CSV templates use mock phone numbers only
$csvPath = $rootDir . '/public/assets/birthday-task-template.csv';
if (file_exists($csvPath)) {
    $csv = file_get_contents($csvPath);
    if (preg_match_all('/\+\d{10,15}/', $csv, $matches)) {
        foreach ($matches[0] as $phone) {
            hygiene_assert(
                in_array($phone, ['+919876543210', '+15551234567', '+15550000000'], true),
                "CSV template must use standard mock phone numbers, found: {$phone}"
            );
        }
    }
}

echo "All secret hygiene unit tests passed successfully!\n";
