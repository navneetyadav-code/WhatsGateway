<?php

declare(strict_types=1);

['session' => $session, 'deviceSleeping' => $deviceSleeping, 'deviceHasIdentity' => $deviceHasIdentity, 'deviceConnected' => $deviceConnected] = DashboardContext::deviceSession((int) $user['id']);

// Fetch cached groups: server-side search + pagination over the whole
// cache (previously every group row was rendered).
$groupsSearch = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);
$groupsPerPage = 60;
$groupsWhere = 'user_id = ?';
$groupsParams = [(int) $user['id']];
if ($groupsSearch !== '') {
    $groupsWhere .= ' AND (subject LIKE ? OR group_jid LIKE ?)';
    $groupsParams[] = pagination_like_term($groupsSearch);
    $groupsParams[] = pagination_like_term($groupsSearch);
}
$groupsCountStmt = $pdo->prepare("SELECT COUNT(*) FROM whatsapp_groups WHERE {$groupsWhere}");
$groupsCountStmt->execute($groupsParams);
$groupsTotal = (int) $groupsCountStmt->fetchColumn();
[$groupsPage, $groupsTotalPages, $groupsOffset] = pagination_clamp_page((int) ($_GET['p'] ?? 1), $groupsTotal, $groupsPerPage);
$groupsStmt = $pdo->prepare(
    "SELECT group_jid, subject, participants_count, is_admin, announce, description, profile_picture, created_time, last_synced_at
     FROM whatsapp_groups WHERE {$groupsWhere} ORDER BY subject ASC, group_jid ASC LIMIT ? OFFSET ?"
);
foreach (array_merge($groupsParams, [$groupsPerPage, $groupsOffset]) as $idx => $val) {
    $groupsStmt->bindValue($idx + 1, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
}
$groupsStmt->execute();
$groups = $groupsStmt->fetchAll();

// Fetch active API keys for generating ready-to-use sample code
$userApiKeys = list_api_keys((int) $user['id']);
$primaryApiKey = !empty($userApiKeys) ? ($userApiKeys[0]['key_prefix'] . '••••••••••••••••' ?? 'YOUR_API_KEY') : 'YOUR_API_KEY';
$hasApiKey = !empty($userApiKeys);
$apiBaseUrl = base_url('api/send.php');
