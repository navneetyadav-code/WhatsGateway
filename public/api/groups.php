<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

ApiHelper::sendSecurityHeaders();
ApiHelper::requireMethod('GET', 'Method not allowed. Use GET.');

$user = ApiHelper::authenticateSessionOrApiKey([
    'order' => 'api_first',
    'rate_limit_endpoint' => 'groups',
    'required_scope' => 'groups',
    'include_meta_error' => true,
    'unauthorized_error' => 'Invalid API key, access token, or active session.',
]);
$isSessionUser = empty($user['id']);

$userId = (int) ($user['user_id'] ?? $user['id']);
$forceRefresh = !empty($_GET['refresh']) && ($_GET['refresh'] === '1' || strtolower((string) $_GET['refresh']) === 'true');
$search = trim((string) ($_GET['search'] ?? $_GET['q'] ?? ''));
$limit = pagination_limit($_GET['limit'] ?? null, 100, 250);
$offset = pagination_offset($_GET['offset'] ?? null);

$pdo = Database::pdo();

// Check if WhatsApp session is connected
$sessionStmt = $pdo->prepare('SELECT status, sleeping, phone, push_name FROM whatsapp_sessions WHERE user_id = ? LIMIT 1');
$sessionStmt->execute([$userId]);
$waSession = $sessionStmt->fetch() ?: ['status' => 'idle'];
$deviceConnected = ($waSession['status'] ?? 'idle') === 'connected' || (!empty($waSession['sleeping']) && !empty($waSession['phone']));

// Check existing cached groups count + freshness in database.
// Phase 5 freshness contract: cached groups are served with an
// explicit stale flag once the newest last_synced_at is older than
// GROUPS_MAX_AGE_SECONDS (default 3600); a stale cache with a
// connected device triggers one live re-sync, falling back to the
// stale cache (flagged) if the worker is unreachable.
$groupsMaxAgeSeconds = max(60, min(86400, (int) (getenv('GROUPS_MAX_AGE_SECONDS') ?: 3600)));
$countStmt = $pdo->prepare('SELECT COUNT(*) AS c, MAX(last_synced_at) AS last_synced_at FROM whatsapp_groups WHERE user_id = ?');
$countStmt->execute([$userId]);
$cacheRow = $countStmt->fetch() ?: ['c' => 0, 'last_synced_at' => null];
$cachedCount = (int) $cacheRow['c'];
$lastSyncedAt = $cacheRow['last_synced_at'] ?? null;
$cacheAgeSeconds = $lastSyncedAt !== null ? max(0, time() - (int) strtotime((string) $lastSyncedAt)) : null;
$groupsStale = $cachedCount > 0 && ($cacheAgeSeconds === null || $cacheAgeSeconds > $groupsMaxAgeSeconds);

// If force refresh requested, no cached groups, or cache is stale
// while the device is connected, fetch live from worker.
$isLiveSync = false;
$syncNotice = null;
if ($forceRefresh || (($cachedCount === 0 || $groupsStale) && $deviceConnected)) {
    try {
        $workerRes = worker_request('GET', 'sessions/' . $userId . '/groups', [], 25);
        if (!empty($workerRes['ok']) && isset($workerRes['groups'])) {
            $isLiveSync = empty($workerRes['cached']);
            if (!empty($workerRes['notice'])) {
                $syncNotice = (string) $workerRes['notice'];
            }
        } elseif (!empty($workerRes['error'])) {
            $syncNotice = (string) $workerRes['error'];
        }
        if ($isLiveSync) {
            $groupsStale = false;
            $cacheAgeSeconds = 0;
        }
    } catch (\Throwable $e) {
        // Fall back gracefully to database cache if worker probe fails
        $syncNotice = 'Worker unreachable; showing cached groups.';
    }
}

// Query groups from database (bounded page + total so truncation is
// detectable; `count` keeps its meaning: rows in this page).
$whereSql = 'user_id = ?';
$params = [$userId];

if ($search !== '') {
    $whereSql .= " AND (subject LIKE ? OR group_jid LIKE ?)";
    $params[] = pagination_like_term($search);
    $params[] = pagination_like_term($search);
}

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM whatsapp_groups WHERE {$whereSql}");
$countStmt->execute($params);
$totalGroups = (int) $countStmt->fetchColumn();

$stmt = $pdo->prepare(
    "SELECT group_jid AS id, subject, participants_count, is_admin, announce, description, profile_picture, created_time, last_synced_at
     FROM whatsapp_groups WHERE {$whereSql}
     ORDER BY subject ASC, group_jid ASC
     LIMIT ? OFFSET ?"
);
foreach (array_merge($params, [$limit, $offset]) as $idx => $val) {
    $stmt->bindValue($idx + 1, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
}
$stmt->execute();
$rows = $stmt->fetchAll();

$formatted = array_map(static function (array $r): array {
    return [
        'id' => (string) $r['id'],
        'subject' => (string) $r['subject'],
        'participants_count' => (int) ($r['participants_count'] ?? 0),
        'is_admin' => (bool) ($r['is_admin'] ?? false),
        'announce' => (bool) ($r['announce'] ?? false),
        'description' => (string) ($r['description'] ?? ''),
        'profile_picture' => !empty($r['profile_picture']) ? (string) $r['profile_picture'] : null,
        'created_time' => $r['created_time'] ?? null,
        'last_synced_at' => $r['last_synced_at'] ?? null,
    ];
}, $rows);

json_response(array_merge([
    'ok' => true,
    'count' => count($formatted),
    'device_connected' => $deviceConnected,
    'cached' => !$isLiveSync,
    'stale' => $groupsStale,
    'cache_age_seconds' => $cacheAgeSeconds,
    'max_age_seconds' => $groupsMaxAgeSeconds,
    'notice' => $syncNotice,
    'groups' => $formatted,
], pagination_meta($totalGroups, $limit, $offset)), 200);
