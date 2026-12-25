<?php

declare(strict_types=1);

/**
 * Read-only duplicate report for contacts.normalized_phone.
 *
 *   php scripts/report-contact-duplicates.php
 *
 * Phase 5 decision: UNIQUE(user_id, normalized_phone) is the correct
 * long-term guard against duplicate contacts from different raw phone
 * formats, but adding it while duplicates exist would fail the
 * migration on a live database. Run this first; only add the unique
 * key (and merge the reported groups) once it prints zero groups.
 * Until then ContactService::upsert() serializes same-contact writes
 * with a per-(tenant,normalized) advisory lock.
 *
 * Privacy: prints counts and tenant ids only, never phone numbers.
 * Exit code 0 = no duplicates, 1 = duplicates found, 2 = error.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/src/bootstrap.php';

try {
    $pdo = Database::pdo();
    $rows = $pdo->query(
        'SELECT user_id, COUNT(*) AS dup_groups, SUM(c) AS dup_rows
         FROM (
             SELECT user_id, normalized_phone, COUNT(*) AS c
             FROM contacts
             WHERE normalized_phone IS NOT NULL AND normalized_phone <> \'\'
             GROUP BY user_id, normalized_phone
             HAVING COUNT(*) > 1
         ) AS dups
         GROUP BY user_id
         ORDER BY dup_groups DESC'
    )->fetchAll(PDO::FETCH_ASSOC);

    if ($rows === []) {
        echo "No duplicate (user_id, normalized_phone) groups. Safe to add UNIQUE(user_id, normalized_phone).\n";
        exit(0);
    }
    $totalGroups = 0;
    $totalRows = 0;
    foreach ($rows as $row) {
        printf("user_id=%d duplicate_groups=%d rows_in_groups=%d\n", $row['user_id'], $row['dup_groups'], $row['dup_rows']);
        $totalGroups += (int) $row['dup_groups'];
        $totalRows += (int) $row['dup_rows'];
    }
    printf("TOTAL duplicate_groups=%d rows_in_groups=%d across %d tenants. Merge before adding the unique key.\n", $totalGroups, $totalRows, count($rows));
    exit(1);
} catch (Throwable $e) {
    fwrite(STDERR, 'report-contact-duplicates failed: ' . $e->getMessage() . "\n");
    exit(2);
}
