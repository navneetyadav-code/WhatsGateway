<?php

declare(strict_types=1);

/**
 * Class ContactService
 * 
 * Centralized service layer for managing contacts, opt-in consent records,
 * atomic batch ingestion, and privacy-compliant lookups and deletions.
 */
class ContactService
{
    /**
     * Maximum allowed contacts in a single atomic batch operation.
     */
    public const MAX_BATCH_SIZE = 500;

    /**
     * Rows per multi-row INSERT ... ON DUPLICATE KEY UPDATE statement.
     *
     * Contact rows carry at most 6 bound parameters, so a chunk binds at
     * most 1,500 parameters (limit: 65,535) and, with name/notes length
     * bounds applied by callers, stays far below max_allowed_packet.
     */
    public const UPSERT_CHUNK_SIZE = 250;

    /**
     * Phones per WHERE phone IN (...) lookup statement. Each phone binds
     * twice (raw + normalized) plus the tenant id: at most 1,001 params.
     */
    public const PHONE_LOOKUP_CHUNK_SIZE = 500;

    /**
     * Execute a contact upsert for many rows as chunked multi-row
     * INSERT ... ON DUPLICATE KEY UPDATE statements.
     *
     * Rows are applied in input order, including duplicates of the same
     * (user_id, phone) unique key inside one statement, so the last row
     * for a phone wins exactly as with the previous one-statement-per-row
     * loops. Callers keep their own transaction boundaries: this helper
     * never begins, commits, or rolls back.
     *
     * @param string $insertHead SQL up to and including VALUES, e.g.
     *        'INSERT INTO contacts (user_id, name, phone) VALUES'
     * @param string $rowPlaceholder One row's placeholder group, e.g. '(?, ?, ?)'
     * @param array<int, array<int, mixed>> $paramRows Bound values per row,
     *        in placeholder order (tenant id included by the caller)
     * @param string $onDuplicateSql Full ON DUPLICATE KEY UPDATE clause
     * @param bool $isolateRowFailures When true, a failed chunk statement
     *        (which InnoDB rolls back as a whole) is retried row by row so
     *        one bad row is counted and skipped instead of failing its
     *        whole chunk. When false, the first failure propagates.
     * @return array{executed: int, failed: int} Row counts; failed is only
     *         non-zero when $isolateRowFailures is true.
     */
    public static function executeChunkedUpsert(
        PDO $pdo,
        string $insertHead,
        string $rowPlaceholder,
        array $paramRows,
        string $onDuplicateSql,
        bool $isolateRowFailures = false
    ): array {
        $paramsPerRow = substr_count($rowPlaceholder, '?');
        foreach ($paramRows as $row) {
            if (count($row) !== $paramsPerRow) {
                throw new InvalidArgumentException('Contact upsert row parameter count does not match its placeholder group.');
            }
        }

        $executed = 0;
        $failed = 0;

        foreach (array_chunk($paramRows, self::UPSERT_CHUNK_SIZE) as $chunk) {
            $params = [];
            foreach ($chunk as $row) {
                foreach ($row as $value) {
                    $params[] = $value;
                }
            }

            $sql = $insertHead . ' '
                . implode(', ', array_fill(0, count($chunk), $rowPlaceholder))
                . ' ' . $onDuplicateSql;

            try {
                $pdo->prepare($sql)->execute($params);
                $executed += count($chunk);
            } catch (Throwable $e) {
                if (!$isolateRowFailures) {
                    throw $e;
                }
                // The chunk statement landed nothing; replay it row by row
                // to preserve per-row success/skip counting.
                $singleSql = $insertHead . ' ' . $rowPlaceholder . ' ' . $onDuplicateSql;
                try {
                    $singleStmt = $pdo->prepare($singleSql);
                } catch (Throwable) {
                    $failed += count($chunk);
                    continue;
                }
                foreach ($chunk as $row) {
                    try {
                        $singleStmt->execute(array_values($row));
                        $executed++;
                    } catch (Throwable) {
                        $failed++;
                    }
                }
            }
        }

        return ['executed' => $executed, 'failed' => $failed];
    }

    /**
     * Retrieve contact records for many phone numbers in chunked
     * tenant-scoped IN (...) lookups, keyed by the requested raw phone.
     *
     * Matching mirrors getByPhone(): a row matches on exact phone or on
     * normalized_phone, always within the given tenant. When both an
     * exact-phone row and a different normalized-only row exist, the
     * exact-phone row (the one an upsert just wrote) is returned.
     *
     * @param array<int, string> $phones Raw phone numbers
     * @return array<string, array> Map of raw phone => contact row
     */
    public static function getByPhones(int $userId, array $phones, ?PDO $pdo = null): array
    {
        $requested = [];
        foreach ($phones as $phone) {
            $rawPhone = substr(preg_replace('/[^\d+]/', '', trim((string) $phone)), 0, 32);
            if ($rawPhone !== '') {
                $requested[$rawPhone] = normalize_phone($rawPhone);
            }
        }
        if ($requested === []) {
            return [];
        }

        $pdo ??= Database::pdo();
        $found = [];

        foreach (array_chunk(array_keys($requested), self::PHONE_LOOKUP_CHUNK_SIZE) as $chunk) {
            $normalizedChunk = array_map(static fn (string $raw): string => $requested[$raw], $chunk);
            $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
            $stmt = $pdo->prepare(
                "SELECT id, user_id, name, phone, normalized_phone, opt_in, notes, created_at, updated_at
                 FROM contacts
                 WHERE user_id = ? AND (phone IN ({$placeholders}) OR normalized_phone IN ({$placeholders}))
                 ORDER BY id ASC"
            );
            $stmt->execute(array_merge([$userId], $chunk, $normalizedChunk));

            $byPhone = [];
            $byNormalized = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $row['id'] = (int) $row['id'];
                $row['user_id'] = (int) $row['user_id'];
                $row['opt_in'] = (int) $row['opt_in'];
                $byPhone[(string) $row['phone']] ??= $row;
                if ($row['normalized_phone'] !== null && $row['normalized_phone'] !== '') {
                    $byNormalized[(string) $row['normalized_phone']] ??= $row;
                }
            }

            foreach ($chunk as $rawPhone) {
                $row = $byPhone[$rawPhone] ?? $byNormalized[$requested[$rawPhone]] ?? null;
                if ($row !== null) {
                    $found[$rawPhone] = $row;
                }
            }
        }

        return $found;
    }

    /**
     * Retrieve paginated contacts directory with optional search and opt-in filtering.
     *
     * @param int $userId Tenant owner ID
     * @param string $search Substring search across name, phone, notes
     * @param int|null $optIn Filter by consent (1 = opted in, 0 = opted out, null = all)
     * @param int $limit Records per page (1 to 250)
     * @param int $offset Records offset
     * @return array{total: int, opted_in_count: int, limit: int, offset: int, contacts: array<int, array>}
     */
    /** Cached DP columns, or NULL placeholders on a pre-058 schema. */
    private static function profilePictureColumns(PDO $pdo): string
    {
        static $cols = null;
        if ($cols === null) {
            try {
                $check = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'contacts' AND COLUMN_NAME = 'profile_picture_url'");
                $check->execute();
                $cols = ((int) $check->fetchColumn() > 0)
                    ? 'profile_picture_url'
                    : 'NULL AS profile_picture_url';
            } catch (Throwable) {
                $cols = 'NULL AS profile_picture_url';
            }
        }
        return $cols;
    }

    public static function list(
        int $userId,
        string $search = '',
        ?int $optIn = null,
        int $limit = 50,
        int $offset = 0
    ): array {
        $pdo = Database::pdo();
        $limit = min(max($limit, 1), 250);
        $offset = max($offset, 0);

        $where = ['user_id = ?'];
        $params = [$userId];

        if ($optIn !== null) {
            $where[] = 'opt_in = ?';
            $params[] = $optIn;
        }

        $search = mb_substr(trim($search), 0, 100);
        if ($search !== '') {
            $words = preg_split('/\s+/', $search, -1, PREG_SPLIT_NO_EMPTY);
            foreach ($words as $word) {
                $escaped = addcslashes($word, '%_\\');
                $term = '%' . $escaped . '%';
                $lowerTerm = '%' . mb_strtolower($escaped) . '%';

                $digits = preg_replace('/\D/', '', $word);
                $digitTerm = ($digits !== '' && strlen($digits) >= 3) ? '%' . $digits . '%' : null;

                if ($digitTerm !== null) {
                    $where[] = '(LOWER(name) LIKE ? OR phone LIKE ? OR normalized_phone LIKE ? OR LOWER(notes) LIKE ?)';
                    $params[] = $lowerTerm;
                    $params[] = $term;
                    $params[] = $digitTerm;
                    $params[] = $lowerTerm;
                } else {
                    $where[] = '(LOWER(name) LIKE ? OR phone LIKE ? OR normalized_phone LIKE ? OR LOWER(notes) LIKE ?)';
                    $params[] = $lowerTerm;
                    $params[] = $term;
                    $params[] = $term;
                    $params[] = $lowerTerm;
                }
            }
        }

        $whereSql = implode(' AND ', $where);

        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM contacts WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $optedStmt = $pdo->prepare('SELECT COUNT(*) FROM contacts WHERE user_id = ? AND opt_in = 1');
        $optedStmt->execute([$userId]);
        $optedTotal = (int) $optedStmt->fetchColumn();

        $dpCols = self::profilePictureColumns($pdo);
        $selectSql = "SELECT id, user_id, name, phone, normalized_phone, opt_in, notes, {$dpCols}, created_at, updated_at 
                      FROM contacts 
                      WHERE {$whereSql} 
                      ORDER BY id DESC 
                      LIMIT ? OFFSET ?";

        $fetchParams = array_merge($params, [$limit, $offset]);
        $stmt = $pdo->prepare($selectSql);
        foreach ($fetchParams as $idx => $val) {
            $stmt->bindValue($idx + 1, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();
        $contacts = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($contacts as &$c) {
            $c['id'] = (int) $c['id'];
            $c['user_id'] = (int) $c['user_id'];
            $c['opt_in'] = (int) $c['opt_in'];
        }
        unset($c);

        return [
            'total' => $total,
            'opted_in_count' => $optedTotal,
            'limit' => $limit,
            'offset' => $offset,
            'contacts' => $contacts,
        ];
    }

    /**
     * Retrieve a single contact record by its synthetic database ID.
     */
    public static function getById(int $userId, int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }

        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT id, user_id, name, phone, normalized_phone, opt_in, notes, ' . self::profilePictureColumns($pdo) . ', created_at, updated_at 
             FROM contacts 
             WHERE id = ? AND user_id = ? 
             LIMIT 1'
        );
        $stmt->execute([$id, $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }

        $row['id'] = (int) $row['id'];
        $row['user_id'] = (int) $row['user_id'];
        $row['opt_in'] = (int) $row['opt_in'];
        return $row;
    }

    /**
     * Retrieve a single contact record by its phone number.
     */
    public static function getByPhone(int $userId, string $phone): ?array
    {
        $rawPhone = substr(preg_replace('/[^\d+]/', '', trim($phone)), 0, 32);
        if ($rawPhone === '') {
            return null;
        }

        $normalized = normalize_phone($rawPhone);
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT id, user_id, name, phone, normalized_phone, opt_in, notes, created_at, updated_at 
             FROM contacts 
             WHERE user_id = ? AND (phone = ? OR normalized_phone = ?) 
             LIMIT 1'
        );
        $stmt->execute([$userId, $rawPhone, $normalized]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }

        $row['id'] = (int) $row['id'];
        $row['user_id'] = (int) $row['user_id'];
        $row['opt_in'] = (int) $row['opt_in'];
        return $row;
    }

    /**
     * Create or update a single contact record (idempotent upsert).
     *
     * @param int $userId Tenant owner ID
     * @param array $data Input payload with name, phone, opt_in, notes
     * @return array Created/updated contact representation
     * @throws InvalidArgumentException When validation fails
     */
    public static function upsert(int $userId, array $data): array
    {
        $rawPhone = substr(preg_replace('/[^\d+]/', '', trim((string) ($data['phone'] ?? ''))), 0, 32);
        if ($rawPhone === '') {
            throw new InvalidArgumentException('Phone number is required.');
        }

        $normalized = normalize_phone($rawPhone);
        if ($normalized === '' || strlen(preg_replace('/\D/', '', $normalized)) < 7) {
            throw new InvalidArgumentException("Invalid phone number format: {$rawPhone}");
        }

        $nameProvided = array_key_exists('name', $data) && trim((string) $data['name']) !== '';
        $rawName = $nameProvided ? mb_substr(trim((string) $data['name']), 0, 100) : 'Contact';

        $notesProvided = array_key_exists('notes', $data);
        $notes = $notesProvided ? (isset($data['notes']) ? mb_substr(trim((string) $data['notes']), 0, 500) : null) : null;

        $optInProvided = array_key_exists('opt_in', $data);
        $optIn = $optInProvided
            ? (filter_var($data['opt_in'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool) $data['opt_in'] ? 1 : 0)
            : 1;

        $pdo = Database::pdo();

        // Serialize same-contact upserts across processes (Phase 5).
        // The only unique key is (user_id, phone) on the RAW phone, so
        // two concurrent upserts with different raw formats of the same
        // normalized number could both miss the existence check and
        // insert duplicates. A per-(tenant,normalized) advisory lock
        // closes that race without a schema change; adding
        // UNIQUE(user_id,normalized_phone) is deferred until
        // scripts/report-contact-duplicates.php shows zero duplicate
        // groups on the target database (adding it over existing
        // duplicates would fail the migration).
        $lockName = 'wg_contact_' . substr(hash('sha256', $userId . ':' . $normalized), 0, 40);
        $lockAcquired = false;
        try {
            $lockStmt = $pdo->prepare('SELECT GET_LOCK(?, 5)');
            $lockStmt->execute([$lockName]);
            $lockAcquired = (int) $lockStmt->fetchColumn() === 1;
        } catch (Throwable) {
            $lockAcquired = false; // non-MySQL test doubles: proceed unlocked
        }
        try {
        // Check if contact already exists (by raw phone OR normalized phone) to prevent duplicates and data loss
        $existing = self::getByPhone($userId, $rawPhone);
        if ($existing) {
            $finalName = $nameProvided ? $rawName : (string) $existing['name'];
            $finalNotes = $notesProvided ? $notes : $existing['notes'];
            $finalOptIn = $optInProvided ? $optIn : (int) $existing['opt_in'];

            $updateStmt = $pdo->prepare(
                'UPDATE contacts 
                 SET name = ?, phone = ?, normalized_phone = ?, opt_in = ?, notes = ? 
                 WHERE id = ? AND user_id = ?'
            );
            $updateStmt->execute([$finalName, $rawPhone, $normalized, $finalOptIn, $finalNotes, (int) $existing['id'], $userId]);
            return self::getById($userId, (int) $existing['id']) ?? [];
        }

        // New contact insertion
        $stmt = $pdo->prepare(
            'INSERT INTO contacts (user_id, name, phone, normalized_phone, opt_in, notes)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$userId, $rawName, $rawPhone, $normalized, $optIn, $notes]);
        $newId = (int) $pdo->lastInsertId();
        return self::getById($userId, $newId) ?? [];
        } finally {
            if ($lockAcquired) {
                try {
                    $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
                } catch (Throwable) {
                }
            }
        }
    }

    /**
     * Ingest an array of contacts inside an atomic database transaction.
     *
     * @param int $userId Tenant owner ID
     * @param array<int, array> $batch Array of contact items
     * @return array{processed: int, contacts: array, errors: array}
     * @throws OverflowException If batch exceeds maximum threshold
     * @throws Throwable If database transaction fails
     */
    public static function batchUpsert(int $userId, array $batch): array
    {
        if (count($batch) > self::MAX_BATCH_SIZE) {
            throw new OverflowException("Batch size exceeds maximum limit of " . self::MAX_BATCH_SIZE . " contacts.");
        }

        $pdo = Database::pdo();
        $errors = [];
        $validItems = [];

        if (count($batch) > 1) {
            $pdo->beginTransaction();
        }

        try {
            foreach ($batch as $index => $item) {
                $rawPhone = substr(preg_replace('/[^\d+]/', '', trim((string) ($item['phone'] ?? ''))), 0, 32);
                if ($rawPhone === '') {
                    $errors[] = "Item {$index}: phone number is required.";
                    continue;
                }

                $normalized = normalize_phone($rawPhone);
                if ($normalized === '' || strlen(preg_replace('/\D/', '', $normalized)) < 7) {
                    $errors[] = "Item {$index}: invalid phone number format: {$rawPhone}";
                    continue;
                }

                $rawName = mb_substr(trim((string) ($item['name'] ?? 'Contact')), 0, 100);
                if ($rawName === '') {
                    $rawName = 'Contact';
                }

                $notes = isset($item['notes']) ? mb_substr(trim((string) $item['notes']), 0, 500) : null;
                $optIn = isset($item['opt_in'])
                    ? (filter_var($item['opt_in'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool) $item['opt_in'] ? 1 : 0)
                    : 1;

                $validItems[] = [
                    'name' => $rawName,
                    'phone' => $rawPhone,
                    'normalized_phone' => $normalized,
                    'opt_in' => $optIn,
                    'notes' => $notes,
                ];
            }

            self::executeChunkedUpsert(
                $pdo,
                'INSERT INTO contacts (user_id, name, phone, normalized_phone, opt_in, notes) VALUES',
                '(?, ?, ?, ?, ?, ?)',
                array_map(
                    static fn (array $item): array => [
                        $userId,
                        $item['name'],
                        $item['phone'],
                        $item['normalized_phone'],
                        $item['opt_in'],
                        $item['notes'],
                    ],
                    $validItems
                ),
                'ON DUPLICATE KEY UPDATE
                    name = VALUES(name),
                    normalized_phone = VALUES(normalized_phone),
                    opt_in = VALUES(opt_in),
                    notes = VALUES(notes)'
            );

            $savedByPhone = self::getByPhones(
                $userId,
                array_column($validItems, 'phone'),
                $pdo
            );

            $savedContacts = [];
            foreach ($validItems as $item) {
                $saved = $savedByPhone[$item['phone']] ?? null;
                if ($saved === null) {
                    continue;
                }
                if ((string) $saved['phone'] === $item['phone']) {
                    // Reflect this item's own values, as the previous
                    // per-item lookup did, even when a later duplicate of
                    // the same phone in this batch overwrote the row.
                    $saved['name'] = $item['name'];
                    $saved['normalized_phone'] = $item['normalized_phone'];
                    $saved['opt_in'] = $item['opt_in'];
                    $saved['notes'] = $item['notes'];
                }
                $savedContacts[] = $saved;
            }

            if (count($batch) > 1 && $pdo->inTransaction()) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if (count($batch) > 1 && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return [
            'processed' => count($validItems),
            'contacts' => $savedContacts,
            'errors' => $errors,
        ];
    }

    /**
     * Delete a contact by its synthetic integer ID.
     */
    public static function deleteById(int $userId, int $id): bool
    {
        if ($id <= 0) {
            return false;
        }

        $pdo = Database::pdo();
        $stmt = $pdo->prepare('DELETE FROM contacts WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $userId]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Delete a contact by its phone number.
     */
    public static function deleteByPhone(int $userId, string $phone): bool
    {
        $rawPhone = substr(preg_replace('/[^\d+]/', '', trim($phone)), 0, 32);
        if ($rawPhone === '') {
            return false;
        }

        $normalized = normalize_phone($rawPhone);
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('DELETE FROM contacts WHERE (phone = ? OR normalized_phone = ?) AND user_id = ?');
        $stmt->execute([$rawPhone, $normalized, $userId]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Count total contacts for a user.
     */
    public static function count(int $userId, ?int $optIn = null): int
    {
        $pdo = Database::pdo();
        if ($optIn !== null) {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM contacts WHERE user_id = ? AND opt_in = ?');
            $stmt->execute([$userId, $optIn]);
        } else {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM contacts WHERE user_id = ?');
            $stmt->execute([$userId]);
        }
        return (int) $stmt->fetchColumn();
    }
}
