<?php

declare(strict_types=1);

/**
 * Offline Phase 1 backup tests: cipher, retention, schedule, config,
 * SigV4, alerts, SQL splitting, health staleness, local offsite driver.
 * Synthetic data only; no database, no network.
 */

$root = dirname(__DIR__);
foreach ([
    'DatabaseMaintenance', 'BackupCipher', 'BackupRetention', 'BackupSchedule',
    'BackupConfig', 'BackupOffsite', 'BackupAlerts', 'BackupManager', 'BackupRestore',
] as $lib) {
    require_once $root . '/src/lib/' . $lib . '.php';
}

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
function checkThrows(callable $fn, string $message): void
{
    try {
        $fn();
    } catch (Throwable) {
        check(true, $message);
        return;
    }
    check(false, $message . ' (expected exception)');
}

$tmp = sys_get_temp_dir() . '/wgbak-test-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);
$key = str_repeat('k', 40) . '-synthetic-backup-key';

// --- Cipher roundtrip across multiple chunks (>1 MiB) -------------------
$plain = $tmp . '/plain.bin';
file_put_contents($plain, str_repeat("synthetic-row-data\n", 80000)); // ~1.5 MiB
$enc = $tmp . '/plain.wgbak';
$dec = $tmp . '/plain.out';
BackupCipher::encryptFile($plain, $enc, $key);
BackupCipher::decryptFile($enc, $dec, $key);
check(hash_file('sha256', $plain) === hash_file('sha256', $dec), 'cipher multi-chunk roundtrip');
check(!str_contains((string) file_get_contents($enc), 'synthetic-row-data'), 'ciphertext hides plaintext');

// Empty file roundtrip
file_put_contents($tmp . '/empty', '');
BackupCipher::encryptFile($tmp . '/empty', $tmp . '/empty.enc', $key);
BackupCipher::decryptFile($tmp . '/empty.enc', $tmp . '/empty.out', $key);
check(filesize($tmp . '/empty.out') === 0, 'cipher empty roundtrip');

// Tamper one byte
$bytes = (string) file_get_contents($enc);
$bytes[strlen($bytes) - 5] = $bytes[strlen($bytes) - 5] === 'A' ? 'B' : 'A';
file_put_contents($tmp . '/tampered', $bytes);
checkThrows(fn () => BackupCipher::decryptFile($tmp . '/tampered', $tmp . '/x', $key), 'tamper detected');

// Truncate
file_put_contents($tmp . '/truncated', substr((string) file_get_contents($enc), 0, -100));
checkThrows(fn () => BackupCipher::decryptFile($tmp . '/truncated', $tmp . '/x', $key), 'truncation detected');

// Reorder chunks: swap first two frames
$raw = (string) file_get_contents($enc);
$headerLen = strlen(BackupCipher::MAGIC) + 16;
$frameLen = static function (string $data, int $offset): int {
    return 5 + 12 + 16 + unpack('N', substr($data, $offset + 1, 4))[1];
};
$f1 = $frameLen($raw, $headerLen);
$f2 = $frameLen($raw, $headerLen + $f1);
$reordered = substr($raw, 0, $headerLen)
    . substr($raw, $headerLen + $f1, $f2)
    . substr($raw, $headerLen, $f1)
    . substr($raw, $headerLen + $f1 + $f2);
file_put_contents($tmp . '/reordered', $reordered);
checkThrows(fn () => BackupCipher::decryptFile($tmp . '/reordered', $tmp . '/x', $key), 'chunk reorder detected');

// Wrong key
checkThrows(
    fn () => BackupCipher::decryptFile($enc, $tmp . '/x', str_repeat('z', 40)),
    'wrong key rejected'
);

// Key validation
check(BackupCipher::validateKeyMaterial('', 'production') !== null, 'missing key refused in production');
check(BackupCipher::validateKeyMaterial('', 'local') === null, 'missing key allowed outside production');
check(BackupCipher::validateKeyMaterial('short', 'local') !== null, 'short key refused');
check(BackupCipher::validateKeyMaterial(
    'generate-a-separate-backup-encryption-key-32-chars-minimum', 'production'
) !== null, 'placeholder key refused');
check(BackupCipher::validateKeyMaterial($key, 'production', $key) !== null, 'APP_KEY reuse refused');
check(BackupCipher::validateKeyMaterial($key, 'production', str_repeat('a', 40)) === null, 'distinct key accepted');

// --- Retention GFS-lite ---------------------------------------------------
$name = static fn (string $date, string $time = '021500'): string =>
    "whatsgateway_{$date}_{$time}_abcd1234.wgbak";
$names = [
    $name('2026-12-25'), $name('2026-12-25', '031500'), // same day: keep newest
    $name('2026-12-24'), $name('2026-12-23'), $name('2026-12-20'),
    $name('2026-12-13'), $name('2026-12-06'), $name('2026-11-29'),
    $name('2026-11-15'), $name('2026-10-15'), $name('2026-09-15'),
    'not-a-backup.txt', 'backup_whatsapp_api_2026-12-25.sql',
];
$delete = BackupRetention::selectDeletions($names, 3, 2, 2);
check(!in_array($name('2026-12-25', '031500'), $delete, true), 'retention never deletes newest');
check(in_array($name('2026-12-25'), $delete, true), 'retention drops older same-day backup');
check(!in_array('not-a-backup.txt', $delete, true), 'retention ignores foreign files');
check(!in_array($name('2026-12-24'), $delete, true), 'retention keeps daily bucket');
check(in_array($name('2026-09-15'), $delete, true), 'retention drops beyond monthly buckets');
check(BackupRetention::selectDeletions([$name('2026-12-25')], 0, 0, 0) === [], 'single backup never deleted');
check(BackupRetention::selectDeletions([], 7, 4, 3) === [], 'empty retention plan');

// --- Schedule -------------------------------------------------------------
$tz = new DateTimeZone('Asia/Kolkata');
$from = new DateTimeImmutable('2026-12-25 01:00:00', $tz); // Friday
check(BackupSchedule::nextRun('daily 02:30', $from)?->format('Y-m-d H:i') === '2026-12-25 02:30', 'daily next run same day');
check(BackupSchedule::nextRun('daily 00:30', $from)?->format('Y-m-d H:i') === '2026-12-26 00:30', 'daily next run tomorrow');
check(BackupSchedule::nextRun('weekly mon 03:00', $from)?->format('Y-m-d H:i') === '2026-12-28 03:00', 'weekly next run');
check(BackupSchedule::nextRun('weekly fri 00:30', $from)?->format('Y-m-d H:i') === '2027-01-01 00:30', 'weekly wraps a week');
check(BackupSchedule::nextRun('every 6h', $from)?->format('H:i') === '07:00', 'interval next run');
check(BackupSchedule::nextRun('off', $from) === null, 'off schedule has no next run');
check(BackupSchedule::validate('daily 25:00') !== null, 'invalid hour rejected');
check(BackupSchedule::validate('nonsense') !== null, 'invalid schedule rejected');

// --- Config validation ----------------------------------------------------
$base = BackupConfig::normalize(['dir' => $tmp, 'encryption_key' => $key], $root);
check(BackupConfig::validate($base, 'production', str_repeat('a', 40)) === [], 'valid production config');
$s3Missing = BackupConfig::normalize(
    ['dir' => $tmp, 'encryption_key' => $key, 'offsite_driver' => 's3'], $root
);
check(BackupConfig::validate($s3Missing, 'production') !== [], 's3 without credentials fails loudly');
$badDriver = BackupConfig::normalize(
    ['dir' => $tmp, 'encryption_key' => $key, 'offsite_driver' => 'ftp'], $root
);
check(BackupConfig::validate($badDriver, 'local') !== [], 'unknown driver rejected');
$plainProd = BackupConfig::normalize(['dir' => $tmp], $root);
check(BackupConfig::validate($plainProd, 'production') !== [], 'plaintext production backup refused by default');
$plainOptIn = BackupConfig::normalize(['dir' => $tmp, 'allow_plaintext' => true], $root);
check(BackupConfig::validate($plainOptIn, 'production') === [], 'explicit plaintext opt-in honoured');

// --- SigV4 published AWS test vector --------------------------------------
$signed = BackupOffsite::signV4(
    'GET', '/', 'Action=ListUsers&Version=2010-05-08',
    [
        'content-type' => 'application/x-www-form-urlencoded; charset=utf-8',
        'host' => 'iam.amazonaws.com',
        'x-amz-date' => '20150830T123600Z',
    ],
    hash('sha256', ''),
    'us-east-1', 'iam', 'AKIDEXAMPLE',
    'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY',
    '20150830T123600Z'
);
check(
    str_contains($signed['authorization'], 'Signature=5d672d79c15b13162d9279b0855cfba6789a8edb4c82c400e06b5924a6f2b5d7'),
    'SigV4 matches AWS test vector'
);

// --- Alerts with stubbed transports ---------------------------------------
$payload = BackupAlerts::buildPayload('backup_failed', 'boom', ['archive' => 'a.wgbak', 'secret' => 'nope']);
check(!isset($payload['context']['secret']), 'alert payload strips unknown context keys');
$sent = [];
$result = BackupAlerts::notify(
    ['alert_email' => 'ops@example.com', 'alert_webhook_url' => 'https://example.com/hook'],
    'backup_failed', 'boom', [],
    static function (string $to, string $subject, string $body) use (&$sent): bool {
        $sent[] = [$to, $subject];
        return true;
    },
    static function (string $url, array $data) use (&$sent): bool {
        $sent[] = [$url, $data['event']];
        return true;
    }
);
check($result === ['email' => true, 'webhook' => true] && count($sent) === 2, 'alert email+webhook stubbed send');
check(BackupAlerts::notify([], 'backup_failed', 'x') === ['email' => null, 'webhook' => null], 'no alert config = no send');

// --- SQL splitting ----------------------------------------------------------
$sql = "-- comment\nINSERT INTO t VALUES ('a;b', 'it\\'s', \"x;y\");\n"
    . "CREATE TABLE `we;ird` (id int);\nSET FOREIGN_KEY_CHECKS = 1;\n";
$statements = BackupRestore::splitSql($sql);
check(count($statements) === 3, 'splitSql respects quoted semicolons');
check(str_contains($statements[0], "'a;b'"), 'splitSql keeps quoted content intact');

// --- Health staleness -------------------------------------------------------
$healthDir = $tmp . '/health';
mkdir($healthDir, 0700, true);
$cfg = BackupConfig::normalize(['dir' => $healthDir, 'enabled' => true, 'max_age_hours' => 36], $root);
check(BackupManager::healthStatus($cfg)['ok'] === false, 'enabled without heartbeat is degraded');
BackupManager::writeJsonAtomic($healthDir . '/.last-success.json', [
    'archive' => 'whatsgateway_2026-12-25_021500_abcd1234.wgbak',
    'completed_at' => gmdate('c', time() - 3600),
]);
check(BackupManager::healthStatus($cfg)['ok'] === true, 'fresh heartbeat is healthy');
BackupManager::writeJsonAtomic($healthDir . '/.last-success.json', [
    'archive' => 'x', 'completed_at' => gmdate('c', time() - 72 * 3600),
]);
check(BackupManager::healthStatus($cfg)['ok'] === false, 'stale heartbeat is degraded');
$cfgOff = BackupConfig::normalize(['dir' => $healthDir, 'enabled' => false, 'schedule' => 'off'], $root);
check(BackupManager::healthStatus($cfgOff)['ok'] === true, 'disabled backups never degrade health');

// --- Local offsite driver (to /tmp only) ------------------------------------
$offsiteDir = $tmp . '/offsite';
$offCfg = BackupConfig::normalize([
    'dir' => $tmp, 'encryption_key' => $key,
    'offsite_driver' => 'local', 'offsite_local_dir' => $offsiteDir,
], $root);
$archive = $tmp . '/whatsgateway_2026-12-25_021500_abcd1234.wgbak';
file_put_contents($archive, 'synthetic-archive');
file_put_contents($archive . '.manifest.json', '{"version":1}');
$offsite = new BackupOffsite($offCfg);
$stored = $offsite->put($archive, $archive . '.manifest.json');
check(count($stored) === 2 && is_file($offsiteDir . '/' . basename($archive)), 'local offsite stores archive+manifest');
check($offsite->listBackups() === [basename($archive)], 'local offsite lists backups');
check((fileperms($offsiteDir . '/' . basename($archive)) & 0777) === 0600, 'offsite copy is 0600');
$offsite->delete(basename($archive));
check($offsite->listBackups() === [] && !is_file($offsiteDir . '/' . basename($archive) . '.manifest.json'), 'local offsite delete removes both');

// Cleanup
$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST
);
foreach ($iterator as $file) {
    $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
}
rmdir($tmp);

echo "backup-phase1: {$passed} checks passed\n";
