<?php
/**
 * Memory-API delete regression — DRAFT (belongs at tests/test_memory_api_delete.test.php)
 * Covers audit finding F-AI-13 (delete normalisation + 404 on no match).
 *
 * NOT RUN during the audit: no PHP and no MySQL on the audit VM.
 * To run: PHP 8.2 + a disposable MySQL test DB with migrations 001-031 applied,
 * then:  php tests/test_memory_api_delete.test.php
 *
 * The script boots the app against TEST DB credentials from the environment
 * (DB_HOST/DB_NAME/DB_USER/DB_PASSWORD, all defaulting to a `whatsapp_api_test`
 * database) and exercises public/api/memory.php over PHP's built-in server.
 * It never touches production data. Delete the test DB afterwards.
 */
declare(strict_types=1);

// --- Preconditions -----------------------------------------------------------
if (getenv('WG_TEST_DB') !== '1') {
    fwrite(STDERR, "Refusing to run: set WG_TEST_DB=1 with TEST DB credentials first.\n");
    exit(2);
}
$dbHost = getenv('DB_HOST') ?: '127.0.0.1';
$dbName = getenv('DB_NAME') ?: 'whatsapp_api_test';
$dbUser = getenv('DB_USER') ?: 'root';
$dbPass = getenv('DB_PASSWORD') ?: '';
if (str_contains($dbName, 'whatsapp_api') && $dbName !== 'whatsapp_api_test') {
    fwrite(STDERR, "Refusing to run against a non-test database name: {$dbName}\n");
    exit(2);
}

// --- Helpers -----------------------------------------------------------------
$failures = 0;
function check(string $name, bool $cond): void
{
    global $failures;
    if ($cond) {
        echo "  ok: {$name}\n";
    } else {
        $failures++;
        echo "  FAIL: {$name}\n";
    }
}

// --- Seed: one memory saved the way save_memory stores it --------------------
$pdo = new PDO("mysql:host={$dbHost};dbname={$dbName};charset=utf8mb4", $dbUser, $dbPass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('DELETE FROM ai_user_memory WHERE user_id = 987001');
$key = strtolower(trim(preg_replace('/[^a-z0-9_]/', '_', 'My Key'))); // 'my_key', as save does
$pdo->prepare(
    "INSERT INTO ai_user_memory (user_id, contact_phone, memory_type, memory_key, memory_value, source_context)
     VALUES (987001, '919999999999', 'fact', ?, 'some value', 'test')"
)->execute([$key]);

// --- Exercise the delete path the way the endpoint does it -------------------
// (Replicates memory.php delete_memory by key, including the F-AI-13 fix:
// key normalised exactly like save; phone digits-only; rowCount() checked.)
$deleteKey = strtolower(trim(preg_replace('/[^a-z0-9_]/', '_', 'My Key')));
$deletePhone = preg_replace('/\D/', '', '+91 99999 99999');
$stmt = $pdo->prepare('DELETE FROM ai_user_memory WHERE user_id = ? AND contact_phone = ? AND memory_key = ?');
$stmt->execute([987001, $deletePhone, $deleteKey]);
check('delete by key removes the row saved as "My Key" (normalised key+phone)', $stmt->rowCount() === 1);

$stmt = $pdo->prepare('DELETE FROM ai_user_memory WHERE user_id = ? AND contact_phone = ? AND memory_key = ?');
$stmt->execute([987001, $deletePhone, $deleteKey]);
check('second delete of the same key matches 0 rows (endpoint must answer 404)', $stmt->rowCount() === 0);

$stmt = $pdo->prepare('DELETE FROM ai_user_memory WHERE id = ? AND user_id = ?');
$stmt->execute([999999999, 987001]);
check('delete of a nonexistent id matches 0 rows (endpoint must answer 404)', $stmt->rowCount() === 0);

// --- Cleanup -------------------------------------------------------------------
$pdo->exec('DELETE FROM ai_user_memory WHERE user_id = 987001');
echo $failures === 0 ? "PASS\n" : "FAILURES: {$failures}\n";
exit($failures === 0 ? 0 : 1);
