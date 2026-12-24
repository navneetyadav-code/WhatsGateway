<?php

declare(strict_types=1);

/**
 * Restore drill (integration, synthetic data only).
 *
 * Gated: run with WG_BACKUP_DRILL=1. Boots a disposable MariaDB in /tmp,
 * seeds a sentinel database (including an APP_KEY-encrypted value, a binary
 * blob, an upload file and a session-mirror dummy), backs it up with
 * encryption + local offsite copy to /tmp, restores into a second database
 * and asserts counts/values/files. Also proves tamper, wrong-key and
 * production-guard refusals. Nothing touches real data or networks.
 */

if (getenv('WG_BACKUP_DRILL') !== '1') {
    echo "backup-restore-drill: skipped (set WG_BACKUP_DRILL=1 to run)\n";
    exit(0);
}

$root = dirname(__DIR__);
foreach ([
    'Crypto', 'DatabaseMaintenance', 'BackupCipher', 'BackupRetention',
    'BackupSchedule', 'BackupConfig', 'BackupOffsite', 'BackupAlerts',
    'BackupManager', 'BackupRestore',
] as $lib) {
    require_once $root . '/src/lib/' . $lib . '.php';
}

$passed = 0;
function drill_check(bool $condition, string $message): void
{
    global $passed;
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    $passed++;
    echo "  ok: {$message}\n";
}

$work = sys_get_temp_dir() . '/wgbak-drill-' . bin2hex(random_bytes(4));
$dataDir = $work . '/data';
$socket = $work . '/mysql.sock';
$port = 33060 + random_int(0, 400);
mkdir($dataDir, 0700, true);

$osUser = function_exists('posix_geteuid')
    ? (posix_getpwuid(posix_geteuid())['name'] ?? 'root')
    : (get_current_user() ?: 'root');
$appKey = 'synthetic-app-key-for-drill-0123456789';
$backupKey = 'synthetic-backup-key-for-drill-0123456789';
putenv('APP_ENV=production');
putenv('APP_KEY=' . $appKey);
$_ENV['APP_ENV'] = 'production';
$_ENV['APP_KEY'] = $appKey;

$server = null;
$cleanup = static function () use (&$server, $work, $socket): void {
    if (is_resource($server)) {
        @exec('mariadb-admin --socket=' . escapeshellarg($socket) . ' -u root shutdown 2>/dev/null');
        proc_terminate($server);
        proc_close($server);
        $server = null;
    }
    if (is_dir($work)) {
        exec('rm -rf ' . escapeshellarg($work));
    }
};
register_shutdown_function($cleanup);

try {
    echo "backup-restore-drill: initializing disposable MariaDB in {$work}\n";
    // Small InnoDB footprint so the drill fits in a constrained /tmp.
    file_put_contents($work . '/my.cnf', "[mysqld]\ninnodb_log_file_size=8M\n"
        . "innodb_buffer_pool_size=32M\ninnodb_data_file_path=ibdata1:16M:autoextend\n");
    exec(
        'mariadb-install-db --defaults-file=' . escapeshellarg($work . '/my.cnf')
        . ' --datadir=' . escapeshellarg($dataDir)
        . ' --auth-root-authentication-method=normal --skip-test-db --user=' . escapeshellarg($osUser) . ' 2>&1',
        $installOut,
        $installCode
    );
    if ($installCode !== 0) {
        fwrite(STDERR, implode("\n", array_slice($installOut, -15)) . "\n");
    }
    drill_check($installCode === 0, 'mariadb-install-db');

    $server = proc_open(
        [
            'mariadbd', '--defaults-file=' . $work . '/my.cnf', '--datadir=' . $dataDir, '--socket=' . $socket,
            '--pid-file=' . $work . '/mysql.pid', '--port=' . $port,
            '--bind-address=127.0.0.1', '--user=' . $osUser, '--skip-grant-tables=0',
        ],
        [['pipe', 'r'], ['file', $work . '/server.log', 'a'], ['file', $work . '/server.log', 'a']],
        $pipes
    );
    drill_check(is_resource($server), 'mariadbd started');

    $admin = null;
    for ($i = 0; $i < 60; $i++) {
        try {
            $admin = new PDO(
                "mysql:unix_socket={$socket}",
                'root',
                '',
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
            break;
        } catch (Throwable) {
            usleep(500000);
        }
    }
    if (!$admin instanceof PDO && is_file($work . '/server.log')) {
        fwrite(STDERR, implode("\n", array_slice(file($work . '/server.log') ?: [], -15)) . "\n");
    }
    drill_check($admin instanceof PDO, 'connected to disposable MariaDB');
    $admin->exec('CREATE DATABASE drill_source CHARACTER SET utf8mb4');
    $admin->exec('CREATE DATABASE drill_target CHARACTER SET utf8mb4');

    $connect = static fn (string $db): PDO => new PDO(
        "mysql:unix_socket={$socket};dbname={$db};charset=utf8mb4",
        'root',
        '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $source = $connect('drill_source');

    // Seed sentinel data (synthetic only).
    $source->exec('CREATE TABLE schema_migrations (version varchar(120) PRIMARY KEY, checksum varchar(64) NULL)');
    $source->exec("INSERT INTO schema_migrations VALUES ('053_drop_customer_support_tables', 'abc')");
    $source->exec('CREATE TABLE users (id int PRIMARY KEY AUTO_INCREMENT, email varchar(190), note text)');
    $stmt = $source->prepare('INSERT INTO users (email, note) VALUES (?, ?)');
    for ($i = 1; $i <= 300; $i++) {
        $stmt->execute(["user{$i}@example.invalid", "sentinel; note 'quoted' {$i}"]);
    }
    $source->exec('CREATE TABLE ai_provider_keys (id int PRIMARY KEY, api_key text)');
    $encryptedSecret = Crypto::encrypt('synthetic-provider-secret-value');
    $source->prepare('INSERT INTO ai_provider_keys VALUES (1, ?)')->execute([$encryptedSecret]);
    $source->exec('CREATE TABLE blobs (id int PRIMARY KEY, payload blob)');
    $blob = random_bytes(5000) . "\x00\xff\xfe";
    $source->prepare('INSERT INTO blobs VALUES (1, ?)')->execute([$blob]);
    $source->exec('CREATE VIEW user_count AS SELECT COUNT(*) AS c FROM users');

    $uploadsDir = $work . '/uploads';
    $sessionsDir = $work . '/sessions';
    mkdir($uploadsDir . '/sub', 0700, true);
    mkdir($sessionsDir, 0700, true);
    file_put_contents($uploadsDir . '/hello.txt', 'synthetic upload');
    file_put_contents($uploadsDir . '/sub/nested.bin', random_bytes(2048));
    file_put_contents($sessionsDir . '/creds.json', '{"synthetic":"session-dummy"}');

    $config = BackupConfig::normalize([
        'dir' => $work . '/backups',
        'encryption_key' => $backupKey,
        'uploads_dir' => $uploadsDir,
        'sessions_dir' => $sessionsDir,
        'offsite_driver' => 'local',
        'offsite_local_dir' => $work . '/offsite',
        'enabled' => true,
        'schedule' => 'daily 02:30',
    ], $root);
    $manager = new BackupManager($config, 'production', $appKey);

    $started = microtime(true);
    $result = $manager->createBackup($source);
    $elapsed = round(microtime(true) - $started, 3);
    echo "  backup: {$result['archive']} {$result['size_bytes']} bytes in {$elapsed}s"
        . " (tables={$result['tables']} rows={$result['rows']})\n";
    drill_check(is_file($result['archive_path']), 'archive created');
    drill_check(is_file($result['manifest_path']), 'manifest sidecar created');
    drill_check((fileperms($result['archive_path']) & 0777) === 0600, 'archive mode 0600');
    drill_check((fileperms($work . '/backups') & 0777) === 0700, 'backup dir mode 0700');
    drill_check($result['rows'] === 303, 'row count in manifest (300 users + 3)');
    drill_check($result['uploads_files'] === 2 && $result['sessions_files'] === 1, 'uploads+sessions bundled');
    drill_check(count($result['offsite_stored']) === 2, 'offsite local copy stored');
    drill_check(is_file($work . '/backups/.last-success.json'), 'heartbeat written');
    $manifest = json_decode((string) file_get_contents($result['manifest_path']), true);
    drill_check(
        hash_equals($manifest['archive_sha256'], hash_file('sha256', $result['archive_path'])),
        'manifest SHA-256 matches archive'
    );
    drill_check(
        !str_contains((string) file_get_contents($result['manifest_path']), 'synthetic-provider'),
        'manifest contains no secrets'
    );

    // Restore into the second database.
    $restorer = new BackupRestore($config, 'production', $appKey);
    $unpacked = $restorer->unpack($result['archive_path']);
    $target = $connect('drill_target');
    $restoreUploads = $work . '/restored-uploads';
    $restoreSessions = $work . '/restored-sessions';
    $restore = $restorer->restoreInto($target, $unpacked, [
        'production_db' => 'drill_source',
        'uploads_dir' => $restoreUploads,
        'sessions_dir' => $restoreSessions,
    ]);
    BackupRestore::cleanup($unpacked['dir']);
    drill_check($restore['count_mismatches'] === [], 'restored counts match manifest');
    drill_check($restore['schema_version'] === '053_drop_customer_support_tables', 'schema version verified');
    drill_check(str_starts_with($restore['decrypt_sample'], 'ok'), 'APP_KEY decrypt sample verified');
    $restoredSecret = (string) $target->query('SELECT api_key FROM ai_provider_keys WHERE id = 1')->fetchColumn();
    drill_check(
        Crypto::decryptStrict($restoredSecret) === 'synthetic-provider-secret-value',
        'encrypted sentinel value round-trips'
    );
    $restoredBlob = (string) $target->query('SELECT payload FROM blobs WHERE id = 1')->fetchColumn();
    drill_check(hash_equals($blob, $restoredBlob), 'binary blob round-trips byte-for-byte');
    drill_check(
        (int) $target->query('SELECT COUNT(*) FROM users')->fetchColumn() === 300,
        'all 300 sentinel users restored'
    );
    drill_check(
        file_get_contents($restoreUploads . '/hello.txt') === 'synthetic upload'
        && is_file($restoreUploads . '/sub/nested.bin'),
        'upload files restored'
    );
    drill_check(
        file_get_contents($restoreSessions . '/creds.json') === '{"synthetic":"session-dummy"}',
        'session dummy restored'
    );

    // Tampered archive must fail before touching a database.
    $tampered = $work . '/tampered.wgbak';
    $bytes = (string) file_get_contents($result['archive_path']);
    $bytes[100] = $bytes[100] === 'A' ? 'B' : 'A';
    file_put_contents($tampered, $bytes);
    try {
        $restorer->unpack($tampered);
        drill_check(false, 'tampered archive refused');
    } catch (Throwable) {
        drill_check(true, 'tampered archive refused');
    }

    // Wrong backup key must fail.
    $wrongConfig = $config;
    $wrongConfig['encryption_key'] = 'wrong-synthetic-backup-key-0123456789';
    try {
        (new BackupRestore($wrongConfig, 'production', $appKey))->unpack($result['archive_path']);
        drill_check(false, 'wrong backup key refused');
    } catch (Throwable) {
        drill_check(true, 'wrong backup key refused');
    }

    // Production guard: restoring over the production DB name is refused.
    $unpacked2 = $restorer->unpack($result['archive_path']);
    try {
        $restorer->restoreInto($source, $unpacked2, ['production_db' => 'drill_source']);
        drill_check(false, 'production restore guard refuses');
    } catch (Throwable $e) {
        drill_check(str_contains($e->getMessage(), 'production database'), 'production restore guard refuses');
    }
    try {
        $restorer->restoreInto($source, $unpacked2, [
            'production_db' => 'drill_source',
            'allow_production' => true,
            'confirm' => 'yes please',
        ]);
        drill_check(false, 'wrong confirmation phrase refused');
    } catch (Throwable) {
        drill_check(true, 'wrong confirmation phrase refused');
    }
    BackupRestore::cleanup($unpacked2['dir']);

    echo "backup-restore-drill: {$passed} checks passed"
        . " (archive {$result['size_bytes']} bytes, backup {$elapsed}s, 303 rows)\n";
} finally {
    $cleanup();
}
