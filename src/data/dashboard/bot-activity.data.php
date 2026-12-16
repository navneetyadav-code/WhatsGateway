<?php
declare(strict_types=1);

/**
 * Bot Activity data loader.
 *
 * Reads bot_activity_logs (migration 045) for the signed-in owner only:
 * what the bot did, how long each action took, and where it got stuck.
 * Separate from the message queue, which tracks delivery/retry/priority.
 * The table is created by migration, so a missing table (migration not
 * run yet) must render an empty state, never a fatal error.
 */

$activityUserId = (int) $user['id'];
$activityPage = max(1, (int) ($_GET['p'] ?? 1));
$activityPerPage = 25;
$activityOffset = ($activityPage - 1) * $activityPerPage;

// Whitelisted filters only; anything else falls back to "all".
$activityStatusFilter = (string) ($_GET['status'] ?? 'all');
if (!in_array($activityStatusFilter, ['all', 'ok', 'error'], true)) {
    $activityStatusFilter = 'all';
}
$activityEventFilter = (string) ($_GET['event'] ?? 'all');
if (!preg_match('/^[a-z0-9_]{1,64}$/', $activityEventFilter)) {
    $activityEventFilter = 'all';
}
$activitySearch = trim((string) ($_GET['q'] ?? ''));
if (strlen($activitySearch) > 100) {
    $activitySearch = substr($activitySearch, 0, 100);
}

$activityLogs = [];
$activityTotal = 0;
$activityTotalPages = 1;
$activityLast24hCount = 0;
$activityErrorCount = 0;
$activityAvgToolMs = null;
$activitySlowestMs = null;
$activityEventTypes = [];
$activityTableMissing = false;

try {
    $where = ['user_id = ?'];
    $params = [$activityUserId];
    if ($activityStatusFilter !== 'all') {
        $where[] = 'status = ?';
        $params[] = $activityStatusFilter;
    }
    if ($activityEventFilter !== 'all') {
        $where[] = 'event_type = ?';
        $params[] = $activityEventFilter;
    }
    if ($activitySearch !== '') {
        $where[] = 'summary LIKE ? ESCAPE \'\\\\\'';
        $params[] = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $activitySearch) . '%';
    }
    $whereSql = implode(' AND ', $where);

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM bot_activity_logs WHERE {$whereSql}");
    $countStmt->execute($params);
    $activityTotal = (int) $countStmt->fetchColumn();
    $activityTotalPages = max(1, (int) ceil($activityTotal / $activityPerPage));
    if ($activityPage > $activityTotalPages) {
        $activityPage = $activityTotalPages;
        $activityOffset = ($activityPage - 1) * $activityPerPage;
    }

    $logsStmt = $pdo->prepare(
        "SELECT id, conversation_id, event_type, actor, summary, duration_ms, status, created_at
         FROM bot_activity_logs
         WHERE {$whereSql}
         ORDER BY id DESC
         LIMIT " . (int) $activityPerPage . ' OFFSET ' . (int) $activityOffset
    );
    $logsStmt->execute($params);
    $activityLogs = $logsStmt->fetchAll();

    $statsStmt = $pdo->prepare(
        'SELECT
            SUM(created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)) AS last_24h,
            SUM(status = \'error\') AS errors,
            AVG(CASE WHEN event_type = \'tool_call\' AND duration_ms IS NOT NULL THEN duration_ms END) AS avg_tool_ms,
            MAX(duration_ms) AS slowest_ms
         FROM bot_activity_logs WHERE user_id = ?'
    );
    $statsStmt->execute([$activityUserId]);
    $activityStats = $statsStmt->fetch() ?: [];
    $activityLast24hCount = (int) ($activityStats['last_24h'] ?? 0);
    $activityErrorCount = (int) ($activityStats['errors'] ?? 0);
    $activityAvgToolMs = isset($activityStats['avg_tool_ms']) && $activityStats['avg_tool_ms'] !== null
        ? (int) round((float) $activityStats['avg_tool_ms'])
        : null;
    $activitySlowestMs = isset($activityStats['slowest_ms']) && $activityStats['slowest_ms'] !== null
        ? (int) $activityStats['slowest_ms']
        : null;

    $typesStmt = $pdo->prepare(
        'SELECT DISTINCT event_type FROM bot_activity_logs WHERE user_id = ? ORDER BY event_type ASC LIMIT 20'
    );
    $typesStmt->execute([$activityUserId]);
    $activityEventTypes = array_map('strval', $typesStmt->fetchAll(PDO::FETCH_COLUMN));
} catch (PDOException $e) {
    // Migration 045 not applied yet (or table unavailable): empty state.
    $activityTableMissing = true;
    $activityLogs = [];
    $activityTotal = 0;
    $activityTotalPages = 1;
}