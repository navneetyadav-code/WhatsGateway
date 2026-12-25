<?php

declare(strict_types=1);

require_once __DIR__ . '/RequestContext.php';
require_once __DIR__ . '/Idempotency.php';

function normalize_idempotency_key(?string $raw): ?string
{
    $clean = trim((string) $raw);
    if ($clean === '') {
        return null;
    }
    if (strlen($clean) > 128) {
        throw new InvalidArgumentException('Idempotency-Key must be 128 characters or fewer.');
    }
    return $clean;
}

function find_idempotent_message(int $userId, string $idempotencyKey, ?PDO $pdo = null): ?array
{
    $db = $pdo ?? Database::pdo();
    try {
        $stmt = $db->prepare(
            'SELECT id, status, provider_message_id, request_hash FROM message_queue WHERE user_id = ? AND idempotency_key = ? LIMIT 1'
        );
        $stmt->execute([$userId, $idempotencyKey]);
    } catch (PDOException $e) {
        if ((int) ($e->errorInfo[1] ?? 0) !== 1054) {
            throw $e;
        }
        $stmt = $db->prepare(
            'SELECT id, status, provider_message_id, NULL AS request_hash FROM message_queue WHERE user_id = ? AND idempotency_key = ? LIMIT 1'
        );
        $stmt->execute([$userId, $idempotencyKey]);
    }
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Canonical hash of the message request for idempotency conflict
 * detection. Attachment temp paths are excluded (a retry re-uploads to
 * a new path); stable attachment identity fields are kept.
 */
function message_request_hash(string $to, string $message, array $payload): string
{
    $stablePayload = $payload;
    unset($stablePayload['request_id']);
    if (isset($stablePayload['attachment']) && is_array($stablePayload['attachment'])) {
        $attachment = $stablePayload['attachment'];
        $stablePayload['attachment'] = array_filter([
            'type' => $attachment['type'] ?? null,
            'mime' => $attachment['mime'] ?? ($attachment['mime_type'] ?? null),
            'name' => $attachment['name'] ?? ($attachment['original_name'] ?? null),
            'url' => $attachment['url'] ?? null,
            'size' => $attachment['size'] ?? ($attachment['file_size'] ?? null),
        ], static fn($v) => $v !== null);
    }
    return idempotency_canonical_hash([
        'to' => trim($to),
        'body' => $message,
        'payload' => $stablePayload,
    ]);
}

/** Verify a replayed row matches this request; backfill legacy hashes. */
function assert_idempotent_replay_matches(PDO $pdo, array $existing, string $requestHash): void
{
    $existingHash = $existing['request_hash'] ?? null;
    if ($existingHash === null || $existingHash === '') {
        try {
            $pdo->prepare('UPDATE message_queue SET request_hash = ? WHERE id = ? AND request_hash IS NULL')
                ->execute([$requestHash, (int) $existing['id']]);
        } catch (PDOException) {
            // Pre-055 schema: nothing to backfill.
        }
        return;
    }
    if (!hash_equals((string) $existingHash, $requestHash)) {
        throw new IdempotencyConflictException('Idempotency-Key was already used with a different request.');
    }
}

function enqueue_message(
    int $userId,
    ?int $apiKeyId,
    string $to,
    string $message,
    array $payload = [],
    int $priority = 5,
    ?string $idempotencyKey = null,
    ?bool &$wasReplay = null,
    ?array &$replayInfo = null
): int {
    $wasReplay = false;
    $replayInfo = null;
    $normalizedKey = normalize_idempotency_key($idempotencyKey);
    $pdo = Database::pdo();
    $requestHash = message_request_hash($to, $message, $payload);
    $payload['request_id'] = request_id_current();

    if ($normalizedKey !== null) {
        $existing = find_idempotent_message($userId, $normalizedKey, $pdo);
        if ($existing !== null) {
            assert_idempotent_replay_matches($pdo, $existing, $requestHash);
            $wasReplay = true;
            $replayInfo = [
                'status' => (string) $existing['status'],
                'provider_message_id' => $existing['provider_message_id'] ?? null,
            ];
            return (int) $existing['id'];
        }
    }

    $effectivePriority = isset($payload['priority']) ? (int) $payload['priority'] : $priority;
    $effectivePriority = max(1, min(100, $effectivePriority));

    try {
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO message_queue (user_id, api_key_id, idempotency_key, request_hash, request_id, recipient, message_type, body, payload, priority)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $userId,
                $apiKeyId,
                $normalizedKey,
                $requestHash,
                request_id_current(),
                trim($to),
                $payload['type'] ?? 'text',
                $message,
                json_encode($payload, JSON_UNESCAPED_SLASHES),
                $effectivePriority,
            ]);
        } catch (PDOException $legacy) {
            if ((int) ($legacy->errorInfo[1] ?? 0) !== 1054) {
                throw $legacy;
            }
            // Pre-055 schema fallback.
            $stmt = $pdo->prepare(
                'INSERT INTO message_queue (user_id, api_key_id, idempotency_key, recipient, message_type, body, payload, priority)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $userId,
                $apiKeyId,
                $normalizedKey,
                trim($to),
                $payload['type'] ?? 'text',
                $message,
                json_encode($payload, JSON_UNESCAPED_SLASHES),
                $effectivePriority,
            ]);
        }
        $insertId = (int) $pdo->lastInsertId();
    } catch (PDOException $e) {
        if ($normalizedKey !== null && (int) ($e->errorInfo[1] ?? 0) === 1062) {
            $existing = find_idempotent_message($userId, $normalizedKey, $pdo);
            if ($existing !== null) {
                assert_idempotent_replay_matches($pdo, $existing, $requestHash);
                $wasReplay = true;
                $replayInfo = [
                    'status' => (string) $existing['status'],
                    'provider_message_id' => $existing['provider_message_id'] ?? null,
                ];
                return (int) $existing['id'];
            }
        }
        throw $e;
    }

    try {
        worker_request('POST', 'queue/notify', ['user_id' => $userId], 1);
    } catch (\Throwable $e) {
    }

    return $insertId;
}

function api_key_rate_status(array $apiKey): array
{
    $pdo = Database::pdo();
    // DB-05: Bound rate-limiting aggregation to the last 24 hours in the WHERE clause
    // to utilize idx_message_queue_api_key_created and prevent full historical table scans.
    $stmt = $pdo->prepare(
        "SELECT
            COALESCE(SUM(created_at >= DATE_SUB(NOW(), INTERVAL 1 MINUTE)), 0) AS per_minute,
            COALESCE(SUM(created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)), 0) AS per_hour,
            COUNT(*) AS per_day
         FROM message_queue
         WHERE api_key_id = ?
           AND created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)
           AND status <> 'cancelled'"
    );
    $stmt->execute([(int) $apiKey['id']]);
    $row = $stmt->fetch() ?: [];

    $counts = [
        'per_minute' => (int) ($row['per_minute'] ?? 0),
        'per_hour' => (int) ($row['per_hour'] ?? 0),
        'per_day' => (int) ($row['per_day'] ?? 0),
    ];

    $limits = [
        'per_minute' => (int) $apiKey['rate_per_minute'],
        'per_hour' => (int) $apiKey['rate_per_hour'],
        'per_day' => (int) $apiKey['rate_per_day'],
    ];

    return [
        'allowed' => $counts['per_minute'] < $limits['per_minute']
            && $counts['per_hour'] < $limits['per_hour']
            && $counts['per_day'] < $limits['per_day'],
        'counts' => $counts,
        'limits' => $limits,
    ];
}

/**
 * Rate status for non-send API endpoints, counted from api_request_logs
 * (every accepted request is logged by ApiHelper under its rate endpoint).
 * Send/Meta keep queue-based counting via api_key_rate_status() above:
 * there the scarce resource is messages, here it is requests. A null
 * $apiKeyId means dashboard-session traffic, counted per user.
 */
function api_request_rate_status(int $userId, ?int $apiKeyId, string $endpoint, array $limits, ?PDO $pdo = null): array
{
    $pdo = $pdo ?? Database::pdo();
    $now = time();
    // DB session timezone is forced to UTC, so gmdate cutoffs line up with
    // created_at; string cutoffs also keep this portable to sqlite tests.
    $cutoffs = [
        'per_minute' => gmdate('Y-m-d H:i:s', $now - 60),
        'per_hour' => gmdate('Y-m-d H:i:s', $now - 3600),
        'per_day' => gmdate('Y-m-d H:i:s', $now - 86400),
    ];

    if ($apiKeyId !== null) {
        $where = 'api_key_id = ?';
        $params = [$apiKeyId];
    } else {
        $where = 'api_key_id IS NULL AND user_id = ?';
        $params = [$userId];
    }

    $stmt = $pdo->prepare(
        "SELECT
            COALESCE(SUM(created_at >= ?), 0) AS per_minute,
            COALESCE(SUM(created_at >= ?), 0) AS per_hour,
            COUNT(*) AS per_day
         FROM api_request_logs
         WHERE endpoint = ? AND {$where} AND created_at >= ?"
    );
    $stmt->execute([$cutoffs['per_minute'], $cutoffs['per_hour'], $endpoint, ...$params, $cutoffs['per_day']]);
    $row = $stmt->fetch() ?: [];

    $counts = [
        'per_minute' => (int) ($row['per_minute'] ?? 0),
        'per_hour' => (int) ($row['per_hour'] ?? 0),
        'per_day' => (int) ($row['per_day'] ?? 0),
    ];
    $normalizedLimits = [
        'per_minute' => max(1, (int) ($limits['per_minute'] ?? 20)),
        'per_hour' => max(1, (int) ($limits['per_hour'] ?? 300)),
        'per_day' => max(1, (int) ($limits['per_day'] ?? 1000)),
    ];

    return [
        'allowed' => $counts['per_minute'] < $normalizedLimits['per_minute']
            && $counts['per_hour'] < $normalizedLimits['per_hour']
            && $counts['per_day'] < $normalizedLimits['per_day'],
        'counts' => $counts,
        'limits' => $normalizedLimits,
    ];
}

function log_api_request(?int $userId, ?int $apiKeyId, string $endpoint, int $statusCode, ?string $error = null, ?PDO $pdo = null): string
{
    $requestId = request_id_current();
    // Duration from request start (Phase 7). REQUEST_TIME_FLOAT is set by
    // the SAPI; CLI/tests may not have it, hence null rather than a fake 0.
    $startedAt = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
    $durationMs = is_numeric($startedAt)
        ? max(0, (int) round((microtime(true) - (float) $startedAt) * 1000))
        : null;
    $method = strtoupper(substr((string) ($_SERVER['REQUEST_METHOD'] ?? ''), 0, 10)) ?: null;
    $db = $pdo ?? Database::pdo();
    try {
        $stmt = $db->prepare(
            'INSERT INTO api_request_logs (user_id, api_key_id, endpoint, method, ip_address, status_code, duration_ms, request_id, error_message)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $userId, $apiKeyId, substr($endpoint, 0, 120), $method, client_ip(),
            $statusCode, $durationMs, $requestId, obs_sanitize_error($error),
        ]);
    } catch (PDOException $e) {
        // Pre-migration-057 database (code deployed before migrate.php):
        // fall back to the old column set so API logging never breaks the
        // request path. NULL user (401) cannot be stored pre-migration
        // (user_id NOT NULL), so those rows are skipped until migrated.
        if (!preg_match('/method|duration_ms|Unknown column|no column/i', $e->getMessage())) {
            throw $e;
        }
        if ($userId !== null) {
            $stmt = $db->prepare(
                'INSERT INTO api_request_logs (user_id, api_key_id, endpoint, ip_address, status_code, request_id, error_message)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $userId, $apiKeyId, substr($endpoint, 0, 120), client_ip(),
                $statusCode, $requestId, obs_sanitize_error($error),
            ]);
        }
    }
    return $requestId;
}

/**
 * Log an unauthenticated API attempt (401) with NULL user/api_key.
 * Best-effort: logging must never break the auth response itself.
 */
function log_api_request_unauthenticated(string $endpoint, int $statusCode = 401): void
{
    try {
        log_api_request(null, null, $endpoint, $statusCode, 'Unauthenticated request.');
    } catch (Throwable) {
        // Intentionally silent: see docblock.
    }
}

function message_stats(int $userId): array
{
    $stmt = Database::pdo()->prepare(
        "SELECT status, COUNT(*) AS total FROM message_queue WHERE user_id = ? GROUP BY status"
    );
    $stmt->execute([$userId]);
    $stats = ['queued' => 0, 'processing' => 0, 'sent' => 0, 'delivered' => 0, 'read' => 0, 'failed' => 0, 'cancelled' => 0];
    foreach ($stmt->fetchAll() as $row) {
        $stats[$row['status']] = (int) $row['total'];
    }

    return $stats;
}

function recent_messages(int $userId, int $limit = 25): array
{
    $stmt = Database::pdo()->prepare(
        'SELECT message_queue.*, api_keys.key_prefix, contacts.name AS contact_name
         FROM message_queue
         LEFT JOIN api_keys ON api_keys.id = message_queue.api_key_id
         LEFT JOIN contacts ON contacts.user_id = message_queue.user_id 
             AND (contacts.phone = message_queue.recipient OR contacts.phone = message_queue.normalized_recipient)
         WHERE message_queue.user_id = ?
         ORDER BY message_queue.id DESC
         LIMIT ' . max(1, min(100, $limit))
    );
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}

function retry_message(int $userId, int $messageId): void
{
    $stmt = Database::pdo()->prepare(
        "UPDATE message_queue
         SET status = 'queued', attempts = 0, error_message = NULL, locked_at = NULL, locked_by = NULL, available_at = NOW()
         WHERE id = ? AND user_id = ? AND status IN ('failed','cancelled')"
    );
    $stmt->execute([$messageId, $userId]);
}

/**
 * Dead-letter visibility: webhook jobs that exhausted retries plus
 * terminally failed messages, tenant-scoped. Replay requeues with a
 * fresh attempt budget (same pattern as retry_message()).
 *
 * @return array{webhook_dead_letter:int,message_failed:int}
 */
function dead_letter_counts(int $userId, ?PDO $pdo = null): array
{
    $pdo ??= Database::pdo();
    $counts = ['webhook_dead_letter' => 0, 'message_failed' => 0];
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM webhook_queue WHERE user_id = ? AND status = 'dead_letter'");
        $stmt->execute([$userId]);
        $counts['webhook_dead_letter'] = (int) $stmt->fetchColumn();
    } catch (\Throwable) {
    }
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM message_queue WHERE user_id = ? AND status = 'failed'");
        $stmt->execute([$userId]);
        $counts['message_failed'] = (int) $stmt->fetchColumn();
    } catch (\Throwable) {
    }
    return $counts;
}

/** @return array<int,array> Latest dead-letter webhook jobs for the tenant. */
function dead_letter_webhooks(int $userId, int $limit = 20, ?PDO $pdo = null): array
{
    $pdo ??= Database::pdo();
    try {
        $stmt = $pdo->prepare(
            "SELECT id, event_id, event, attempts, max_attempts, last_error, created_at, updated_at
             FROM webhook_queue
             WHERE user_id = ? AND status = 'dead_letter'
             ORDER BY id DESC
             LIMIT " . max(1, min(100, $limit))
        );
        $stmt->execute([$userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable) {
        return [];
    }
}

/** Replay one dead-letter webhook job. Returns true when requeued. */
function replay_webhook_dead_letter(int $userId, int $jobId, ?PDO $pdo = null): bool
{
    $pdo ??= Database::pdo();
    $stmt = $pdo->prepare(
        "UPDATE webhook_queue
         SET status = 'queued', attempts = 0, available_at = NOW(), locked_at = NULL, locked_by = NULL
         WHERE id = ? AND user_id = ? AND status = 'dead_letter'"
    );
    $stmt->execute([$jobId, $userId]);
    return $stmt->rowCount() > 0;
}

/** Replay up to $limit dead-letter webhook jobs. Returns rows requeued. */
function replay_all_webhook_dead_letters(int $userId, int $limit = 100, ?PDO $pdo = null): int
{
    $pdo ??= Database::pdo();
    $limit = max(1, min(500, $limit));
    $stmt = $pdo->prepare(
        "UPDATE webhook_queue
         SET status = 'queued', attempts = 0, available_at = NOW(), locked_at = NULL, locked_by = NULL
         WHERE user_id = ? AND status = 'dead_letter'
         ORDER BY id ASC
         LIMIT {$limit}"
    );
    $stmt->execute([$userId]);
    return $stmt->rowCount();
}

function cancel_message(int $userId, int $messageId): void
{
    $stmt = Database::pdo()->prepare(
        "UPDATE message_queue SET status = 'cancelled' WHERE id = ? AND user_id = ? AND status = 'queued'"
    );
    $stmt->execute([$messageId, $userId]);
}

function is_recipient_suppressed(int $userId, string $phone): bool
{
    $clean = preg_replace('/\D/', '', $phone);
    if ($clean === '' || $userId <= 0) {
        return false;
    }
    $pdo = Database::pdo();
    try {
        $stmt = $pdo->prepare(
            'SELECT 1 FROM recipient_suppressions 
             WHERE user_id = ? AND (normalized_phone = ? OR phone = ?)
             LIMIT 1'
        );
        $stmt->execute([$userId, $clean, $phone]);
        return (bool) $stmt->fetchColumn();
    } catch (\Throwable $e) {
        return false;
    }
}

function suppress_recipient(int $userId, string $phone, string $reason = 'opt_out', string $source = 'keyword'): bool
{
    $clean = preg_replace('/\D/', '', $phone);
    if ($clean === '' || $userId <= 0) {
        return false;
    }
    $pdo = Database::pdo();
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO recipient_suppressions (user_id, phone, normalized_phone, reason, source)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE reason = VALUES(reason), source = VALUES(source)'
        );
        $stmt->execute([$userId, $phone, $clean, $reason, $source]);

        // Also update contacts table if present
        $updateContact = $pdo->prepare('UPDATE contacts SET opt_in = 0 WHERE user_id = ? AND (phone = ? OR normalized_phone = ?)');
        $updateContact->execute([$userId, $phone, $clean]);

        // Cancel any pending queued messages to this recipient
        $cancelQueue = $pdo->prepare(
            "UPDATE message_queue
             SET status = 'cancelled', error_message = 'Recipient opted out / suppressed'
             WHERE user_id = ? AND status = 'queued' AND (recipient = ? OR normalized_recipient = ?)"
        );
        $cancelQueue->execute([$userId, $phone, $clean]);

        return true;
    } catch (\Throwable $e) {
        return false;
    }
}

function unsuppress_recipient(int $userId, string $phone): bool
{
    $clean = preg_replace('/\D/', '', $phone);
    if ($clean === '' || $userId <= 0) {
        return false;
    }
    $pdo = Database::pdo();
    try {
        $stmt = $pdo->prepare('DELETE FROM recipient_suppressions WHERE user_id = ? AND (normalized_phone = ? OR phone = ?)');
        $stmt->execute([$userId, $clean, $phone]);

        $updateContact = $pdo->prepare('UPDATE contacts SET opt_in = 1 WHERE user_id = ? AND (phone = ? OR normalized_phone = ?)');
        $updateContact->execute([$userId, $phone, $clean]);

        return true;
    } catch (\Throwable $e) {
        return false;
    }
}

function opted_in_contacts(int $userId): array
{
    $pdo = Database::pdo();
    try {
        $stmt = $pdo->prepare(
            'SELECT c.* FROM contacts c
             WHERE c.user_id = ? AND c.opt_in = 1
               AND NOT EXISTS (
                   SELECT 1 FROM recipient_suppressions s
                   WHERE s.user_id = c.user_id
                     AND (s.normalized_phone = c.normalized_phone OR s.phone = c.phone)
               )
             ORDER BY c.id ASC'
        );
        $stmt->execute([$userId]);
        return $stmt->fetchAll();
    } catch (\Throwable $e) {
        // Fallback if migration 003 is pending
        $fallback = $pdo->prepare('SELECT * FROM contacts WHERE user_id = ? AND opt_in = 1 ORDER BY id ASC');
        $fallback->execute([$userId]);
        return $fallback->fetchAll();
    }
}

function apply_contact_template(string $template, array $contact): string
{
    return strtr($template, [
        '{name}' => (string) ($contact['name'] ?? ''),
        '{phone}' => (string) ($contact['phone'] ?? ''),
    ]);
}

function paginate_messages(int $userId, int $page = 1, int $perPage = 25): array
{
    $offset = max(0, ($page - 1) * $perPage);
    $stmt = Database::pdo()->prepare(
        'SELECT message_queue.*, api_keys.key_prefix
         FROM message_queue
         LEFT JOIN api_keys ON api_keys.id = message_queue.api_key_id
         WHERE message_queue.user_id = ?
         ORDER BY message_queue.id DESC
         LIMIT ' . (int) $perPage . ' OFFSET ' . (int) $offset
    );
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}

function count_messages(int $userId): int
{
    $stmt = Database::pdo()->prepare('SELECT COUNT(*) FROM message_queue WHERE user_id = ?');
    $stmt->execute([$userId]);
    return (int) $stmt->fetchColumn();
}


/**
 * Retrieves aggregated message analytics for dashboard charts (Sent vs Received, By Type, Top Chats)
 * Period options: '24h', '7d', '30d'
 */
function get_dashboard_analytics_stats(int $userId, string $period = '24h'): array
{
    $pdo = Database::pdo();
    $validPeriods = ['24h', '7d', '30d'];
    if (!in_array($period, $validPeriods, true)) {
        $period = '24h';
    }

    $dbNow = $pdo->query('SELECT NOW()')->fetchColumn() ?: date('Y-m-d H:i:s');
    $baseTime = strtotime((string) $dbNow);

    if ($period === '7d') {
        $groupBy = '%Y-%m-%d';
        $intervalSql = 'INTERVAL 7 DAY';
    } elseif ($period === '30d') {
        $groupBy = '%Y-%m-%d';
        $intervalSql = 'INTERVAL 30 DAY';
    } else { // 24h
        $groupBy = '%Y-%m-%d %H:00';
        $intervalSql = 'INTERVAL 24 HOUR';
    }

    // 1. Time Series (Bot sent, Contacts received, Delivery status from chat_messages)
    $tsStmt = $pdo->prepare("
        SELECT
            DATE_FORMAT(created_at, '$groupBy') AS time_slot,
            SUM(CASE WHEN sender_type = 'bot' THEN 1 ELSE 0 END) AS bot_count,
            SUM(CASE WHEN sender_type IN ('bot', 'agent') THEN 1 ELSE 0 END) AS sent_count,
            SUM(CASE WHEN sender_type = 'contact' THEN 1 ELSE 0 END) AS received_count,
            SUM(CASE WHEN sender_type IN ('bot', 'agent') AND status IN ('delivered', 'read') THEN 1 ELSE 0 END) AS delivered_count,
            SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed_count
        FROM chat_messages
        WHERE user_id = ? AND created_at >= DATE_SUB(NOW(), $intervalSql)
        GROUP BY time_slot
        ORDER BY time_slot ASC
    ");
    $tsStmt->execute([$userId]);
    $indexed = [];
    foreach ($tsStmt->fetchAll(PDO::FETCH_ASSOC) as $pt) {
        $indexed[$pt['time_slot']] = [
            'bot' => (int) $pt['bot_count'],
            'sent' => (int) $pt['sent_count'],
            'received' => (int) $pt['received_count'],
            'delivered' => (int) $pt['delivered_count'],
            'failed' => (int) $pt['failed_count'],
        ];
    }

    // 1b. API Request Logs Time Series
    $apiIndexed = [];
    try {
        $apiStmt = $pdo->prepare("
            SELECT
                DATE_FORMAT(created_at, '$groupBy') AS time_slot,
                COUNT(*) AS api_call_count
            FROM api_request_logs
            WHERE user_id = ? AND created_at >= DATE_SUB(NOW(), $intervalSql)
            GROUP BY time_slot
        ");
        $apiStmt->execute([$userId]);
        foreach ($apiStmt->fetchAll(PDO::FETCH_ASSOC) as $ar) {
            $apiIndexed[$ar['time_slot']] = (int) $ar['api_call_count'];
        }
    } catch (\Throwable $e) {
    }

    // 1c. Queue Status Time Series (Queued and Queue Failures)
    $queueIndexed = [];
    try {
        $qStmt = $pdo->prepare("
            SELECT
                DATE_FORMAT(created_at, '$groupBy') AS time_slot,
                SUM(CASE WHEN status IN ('queued', 'processing') THEN 1 ELSE 0 END) AS queued_count,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed_count
            FROM message_queue
            WHERE user_id = ? AND created_at >= DATE_SUB(NOW(), $intervalSql)
            GROUP BY time_slot
        ");
        $qStmt->execute([$userId]);
        foreach ($qStmt->fetchAll(PDO::FETCH_ASSOC) as $qr) {
            $queueIndexed[$qr['time_slot']] = [
                'queued' => (int) $qr['queued_count'],
                'failed' => (int) $qr['failed_count'],
            ];
        }
    } catch (\Throwable $e) {
    }

    $timeSeries = [];
    if ($period === '24h') {
        for ($i = 23; $i >= 0; $i--) {
            $t = $baseTime - ($i * 3600);
            $slotKey = date('Y-m-d H:00', $t);
            $label = date('H:i', $t);
            $chatFailed = $indexed[$slotKey]['failed'] ?? 0;
            $queueFailed = $queueIndexed[$slotKey]['failed'] ?? 0;
            $timeSeries[] = [
                'timestamp' => $slotKey,
                'label' => $label,
                'api_calls' => $apiIndexed[$slotKey] ?? 0,
                'bot_sent' => $indexed[$slotKey]['bot'] ?? 0,
                'sent' => $indexed[$slotKey]['sent'] ?? 0,
                'received' => $indexed[$slotKey]['received'] ?? 0,
                'delivered' => $indexed[$slotKey]['delivered'] ?? 0,
                'failed' => $chatFailed + $queueFailed,
                'queued' => $queueIndexed[$slotKey]['queued'] ?? 0,
            ];
        }
    } else {
        $days = ($period === '7d') ? 6 : 29;
        for ($i = $days; $i >= 0; $i--) {
            $t = $baseTime - ($i * 86400);
            $slotKey = date('Y-m-d', $t);
            $label = date('M j', $t);
            $chatFailed = $indexed[$slotKey]['failed'] ?? 0;
            $queueFailed = $queueIndexed[$slotKey]['failed'] ?? 0;
            $timeSeries[] = [
                'timestamp' => $slotKey,
                'label' => $label,
                'api_calls' => $apiIndexed[$slotKey] ?? 0,
                'bot_sent' => $indexed[$slotKey]['bot'] ?? 0,
                'sent' => $indexed[$slotKey]['sent'] ?? 0,
                'received' => $indexed[$slotKey]['received'] ?? 0,
                'delivered' => $indexed[$slotKey]['delivered'] ?? 0,
                'failed' => $chatFailed + $queueFailed,
                'queued' => $queueIndexed[$slotKey]['queued'] ?? 0,
            ];
        }
    }

    // 2. By Message Type
    $typeStmt = $pdo->prepare("
        SELECT
            COALESCE(NULLIF(message_type, ''), 'text') AS mtype,
            COUNT(*) AS cnt
        FROM chat_messages
        WHERE user_id = ? AND created_at >= DATE_SUB(NOW(), $intervalSql)
        GROUP BY mtype
    ");
    $typeStmt->execute([$userId]);
    $byType = ['text' => 0, 'image' => 0, 'document' => 0, 'audio' => 0, 'video' => 0];
    foreach ($typeStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $mtype = strtolower((string) $row['mtype']);
        if (!isset($byType[$mtype])) {
            $byType[$mtype] = 0;
        }
        $byType[$mtype] += (int) $row['cnt'];
    }

    // 3. Top Active Chats
    $topStmt = $pdo->prepare("
        SELECT
            c.id,
            c.phone,
            c.contact_name,
            COUNT(m.id) AS message_count
        FROM chat_conversations c
        JOIN chat_messages m ON m.conversation_id = c.id
        WHERE c.user_id = ? AND m.created_at >= DATE_SUB(NOW(), $intervalSql)
        GROUP BY c.id, c.phone, c.contact_name
        ORDER BY message_count DESC
        LIMIT 8
    ");
    $topStmt->execute([$userId]);
    $topChats = [];
    foreach ($topStmt->fetchAll(PDO::FETCH_ASSOC) as $tc) {
        $name = !empty($tc['contact_name']) ? (string) $tc['contact_name'] : (string) $tc['phone'];
        $topChats[] = [
            'chatId' => (string) $tc['phone'],
            'name' => $name,
            'count' => (int) $tc['message_count'],
        ];
    }

    return [
        'period' => $period,
        'timeSeries' => $timeSeries,
        'byType' => $byType,
        'topChats' => $topChats,
        'totals' => [
            'api_calls' => array_sum(array_column($timeSeries, 'api_calls')),
            'bot_sent' => array_sum(array_column($timeSeries, 'bot_sent')),
            'sent' => array_sum(array_column($timeSeries, 'sent')),
            'received' => array_sum(array_column($timeSeries, 'received')),
            'delivered' => array_sum(array_column($timeSeries, 'delivered')),
            'failed' => array_sum(array_column($timeSeries, 'failed')),
            'queued' => array_sum(array_column($timeSeries, 'queued')),
            'total' => array_sum($byType),
        ],
    ];
}