<?php

declare(strict_types=1);

/**
 * CRM Phase 3 step 2 (Round-robin assignment + Reporting) offline tests:
 * - Pure helpers: rotation math, days clamping, duration formatting,
 *   fail-closed role checks
 * - Migration 066 contract checks (idempotent table, PK/FK cascade, indexes)
 * - Real SQLite in-memory behavioral tests:
 *   - CrmRoundRobinRepository: missing table safety, get/update settings,
 *     role gating, toggle preserves pointer, pool priority (agents ->
 *     supervisors -> owner), deterministic ascending rotation + wrap-around +
 *     removed pointer recovery, non-mutating preview, assignConversation
 *     (disabled, invalid/group/cross-tenant without burning turn, history row,
 *     missing history table safety, multi-tenant isolation)
 *   - CrmReportsRepository: fail-closed roles, conversation counts & rate,
 *     window & group exclusion, avg first-response (excluding bots), avg
 *     resolution time from history, agent performance + strict agent scoping,
 *     priority breakdown + missing-column guard, deal conversion multi-currency
 *     + agent scoping + missing-table guard, cross-tenant isolation
 * - Static contract checks on crm-reports.data.php & crm-reports.php:
 *   exact route references, CSRF, AJAX header, <noscript>, XSS-safe DOM,
 *   WGNavShell cleanup registration, crm_assignee_user_id schema alignment
 */
function r_assert(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    echo "PASS: {$msg}\n";
}

function r_throws(callable $fn, string $expectedClass, string $msg): void
{
    try {
        $fn();
    } catch (Throwable $e) {
        r_assert($e instanceof $expectedClass, $msg);
        return;
    }
    r_assert(false, $msg . ' (did not throw)');
}

$root = dirname(__DIR__);
$read = static fn (string $p): string => (string) file_get_contents($root . '/' . $p);

require_once $root . '/src/crm/CrmFormat.php';
require_once $root . '/src/crm/CrmPermissions.php';
require_once $root . '/src/crm/CrmRoundRobinRepository.php';
require_once $root . '/src/crm/CrmReportsRepository.php';

// --- 1. Pure helpers & fail-closed role checks ---
r_assert(CrmRoundRobinRepository::computeNextFromPool([], null) === null, 'empty pool returns null');
r_assert(CrmRoundRobinRepository::computeNextFromPool([30, 10, 20, 20], null) === 10, 'unsorted/dup pool picks lowest ID first');
r_assert(CrmRoundRobinRepository::computeNextFromPool([30, 10, 20], 10) === 20, 'rotation advances 10 -> 20');
r_assert(CrmRoundRobinRepository::computeNextFromPool([30, 10, 20], 20) === 30, 'rotation advances 20 -> 30');
r_assert(CrmRoundRobinRepository::computeNextFromPool([30, 10, 20], 30) === 10, 'rotation wraps 30 -> 10');
r_assert(CrmRoundRobinRepository::computeNextFromPool([10, 30], 20) === 30, 'removed pointer 20 advances to next higher 30');
r_assert(CrmRoundRobinRepository::computeNextFromPool([10, 30], 99) === 10, 'removed pointer above max wraps to 10');
r_assert(CrmRoundRobinRepository::computeNextFromPool([7], 7) === 7, 'single member pool stays on 7');

r_assert(CrmRoundRobinRepository::canManage('owner') === true, 'owner can manage round-robin');
r_assert(CrmRoundRobinRepository::canManage('supervisor') === true, 'supervisor can manage round-robin');
r_assert(CrmRoundRobinRepository::canManage('agent') === false, 'agent cannot manage round-robin');
r_assert(CrmRoundRobinRepository::canManage('') === false, 'empty role fail-closed on round-robin');
r_assert(CrmRoundRobinRepository::canManage('admin') === false, 'unknown role fail-closed on round-robin');
r_assert(CrmRoundRobinRepository::canAssign('supervisor') === true, 'supervisor can assign via round-robin');
r_assert(CrmRoundRobinRepository::canAssign('agent') === false, 'agent cannot assign via round-robin');

r_assert(CrmReportsRepository::normalizeDays(null) === 30, 'normalizeDays defaults to 30');
r_assert(CrmReportsRepository::normalizeDays(0) === 1, 'normalizeDays clamps 0 to 1');
r_assert(CrmReportsRepository::normalizeDays(-10) === 1, 'normalizeDays clamps negative to 1');
r_assert(CrmReportsRepository::normalizeDays(999) === 365, 'normalizeDays clamps >365 to 365');
r_assert(CrmReportsRepository::normalizeDays('14') === 14, 'normalizeDays parses numeric string');

r_assert(CrmReportsRepository::formatDuration(null) === '—', 'formatDuration null');
r_assert(CrmReportsRepository::formatDuration(-5.0) === '—', 'formatDuration negative');
r_assert(CrmReportsRepository::formatDuration(45.2) === '45s', 'formatDuration seconds');
r_assert(CrmReportsRepository::formatDuration(125.0) === '2m 5s', 'formatDuration minutes and seconds');
r_assert(CrmReportsRepository::formatDuration(3720.0) === '1h 2m', 'formatDuration hours and minutes');
r_assert(CrmReportsRepository::formatDuration(90000.0) === '1d 1h', 'formatDuration days and hours');

// --- 2. Real SQLite in-memory behavioral tests ---
if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    // 2a. Pre-migration safety (empty DB)
    CrmRoundRobinRepository::resetCache();
    CrmReportsRepository::resetCache();
    $emptyPdo = new PDO('sqlite::memory:');
    $emptyPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $emptyRr = new CrmRoundRobinRepository($emptyPdo);
    $emptySettings = $emptyRr->getSettings(1);
    r_assert($emptySettings['round_robin_enabled'] === false && $emptySettings['table_ready'] === false, 'pre-migration getSettings safe default');
    r_assert($emptyRr->pickNextAssignee(1) === null, 'pre-migration pickNextAssignee returns null');
    r_assert($emptyRr->assignConversation(1, 1, 1, 'owner') === null, 'pre-migration assignConversation returns null');
    r_throws(static fn () => $emptyRr->updateSettings(1, true, 'owner'), RuntimeException::class, 'pre-migration updateSettings throws');

    $emptyRep = new CrmReportsRepository($emptyPdo);
    $emptySummary = $emptyRep->summary(1, 'owner', 1, 30);
    r_assert($emptySummary['allowed'] === true && $emptySummary['conversations']['total'] === 0 && $emptySummary['deals']['available'] === false, 'pre-migration report summary safe default');

    // 2b. Full schema behavioral tests
    CrmRoundRobinRepository::resetCache();
    CrmReportsRepository::resetCache();
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec("
        CREATE TABLE users (
            id INTEGER PRIMARY KEY,
            name TEXT NOT NULL,
            email TEXT NOT NULL
        );
        CREATE TABLE crm_team_members (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_user_id INTEGER NOT NULL,
            member_user_id INTEGER DEFAULT NULL,
            email TEXT NOT NULL,
            display_name TEXT DEFAULT NULL,
            role TEXT NOT NULL,
            status TEXT NOT NULL
        );
        CREATE TABLE crm_assignment_settings (
            user_id INTEGER PRIMARY KEY,
            round_robin_enabled INTEGER NOT NULL DEFAULT 0,
            last_assigned_member_user_id INTEGER DEFAULT NULL,
            updated_at TEXT NOT NULL DEFAULT (datetime('now'))
        );
        CREATE TABLE chat_conversations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            phone TEXT NOT NULL,
            contact_name TEXT DEFAULT NULL,
            last_message_at TEXT DEFAULT (datetime('now')),
            crm_assignee_user_id INTEGER DEFAULT NULL,
            crm_status TEXT NOT NULL DEFAULT 'open',
            crm_priority TEXT NOT NULL DEFAULT 'normal',
            created_at TEXT NOT NULL DEFAULT (datetime('now'))
        );
        CREATE TABLE chat_messages (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            conversation_id INTEGER NOT NULL,
            sender_type TEXT NOT NULL,
            body TEXT DEFAULT NULL,
            created_at TEXT NOT NULL
        );
        CREATE TABLE crm_conversation_history (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            conversation_id INTEGER NOT NULL,
            event_type TEXT NOT NULL,
            from_value TEXT DEFAULT NULL,
            to_value TEXT DEFAULT NULL,
            actor_user_id INTEGER DEFAULT NULL,
            actor_type TEXT NOT NULL DEFAULT 'user',
            created_at TEXT NOT NULL DEFAULT (datetime('now'))
        );
        CREATE TABLE crm_deals (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            title TEXT NOT NULL,
            value REAL NOT NULL DEFAULT 0,
            currency TEXT NOT NULL DEFAULT 'INR',
            stage TEXT NOT NULL DEFAULT 'new',
            assignee_user_id INTEGER DEFAULT NULL,
            created_by INTEGER DEFAULT NULL,
            closed_at TEXT DEFAULT NULL,
            created_at TEXT NOT NULL DEFAULT (datetime('now')),
            updated_at TEXT NOT NULL DEFAULT (datetime('now'))
        );
    ");

    // Seed tenants & members
    $pdo->exec("
        INSERT INTO users (id, name, email) VALUES
            (1, 'Owner A', 'ownerA@example.test'),
            (2, 'Sup A', 'supA@example.test'),
            (3, 'Agent A1', 'a1@example.test'),
            (4, 'Agent A2', 'a2@example.test'),
            (5, 'Owner B', 'ownerB@example.test'),
            (6, 'Sup B', 'supB@example.test'),
            (7, 'Owner C', 'ownerC@example.test');
        INSERT INTO crm_team_members (tenant_user_id, member_user_id, email, display_name, role, status) VALUES
            (1, 2, 'supA@example.test', 'Sup A', 'supervisor', 'active'),
            (1, 4, 'a2@example.test', 'Agent A2', 'agent', 'active'),
            (1, 3, 'a1@example.test', 'Agent A1', 'agent', 'active'),
            (1, 9, 'inactive@example.test', 'Old Agent', 'agent', 'deactivated'),
            (5, 6, 'supB@example.test', 'Sup B', 'supervisor', 'active');
    ");

    $rr = new CrmRoundRobinRepository($pdo);

    // Role gating on update/assign
    r_throws(static fn () => $rr->updateSettings(1, true, 'agent'), RuntimeException::class, 'agent blocked from enabling round-robin');
    r_throws(static fn () => $rr->updateSettings(1, true, ''), RuntimeException::class, 'empty role blocked from enabling round-robin');
    r_throws(static fn () => $rr->assignConversation(1, 1, 3, 'agent'), RuntimeException::class, 'agent blocked from assignConversation');

    // Pool policy: agents -> supervisors -> owner
    $poolA = $rr->eligibleAssignees(1);
    r_assert($poolA['pool_type'] === 'agents' && $poolA['user_ids'] === [3, 4], 'tenant A uses active agents sorted ascending');
    $poolB = $rr->eligibleAssignees(5);
    r_assert($poolB['pool_type'] === 'supervisors' && $poolB['user_ids'] === [6], 'tenant B falls back to active supervisor when no agents');
    $poolC = $rr->eligibleAssignees(7);
    r_assert($poolC['pool_type'] === 'owner' && $poolC['user_ids'] === [7], 'tenant C falls back to implicit primary owner');

    // Conversations for Tenant A (including group + old row) and Tenant B
    $now = gmdate('Y-m-d H:i:s');
    $old = gmdate('Y-m-d H:i:s', time() - 45 * 86400);
    $c1Start = gmdate('Y-m-d H:i:s', time() - 7200);
    $c1Reply = gmdate('Y-m-d H:i:s', time() - 7080); // 120s first response
    $c1Res = gmdate('Y-m-d H:i:s', time() - 3600);   // 3600s resolution time
    $c2Start = gmdate('Y-m-d H:i:s', time() - 3600);
    $c2Bot = gmdate('Y-m-d H:i:s', time() - 3590);   // bot reply ignored
    $c2Reply = gmdate('Y-m-d H:i:s', time() - 3540); // 60s first human response

    $insConv = $pdo->prepare(
        'INSERT INTO chat_conversations (user_id, phone, last_message_at, crm_assignee_user_id, crm_status, crm_priority, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $insConv->execute([1, '919876543210', $now, 3, 'resolved', 'urgent', $c1Start]); // id 1
    $insConv->execute([1, '919876543211', $now, 3, 'open', 'high', $c2Start]);       // id 2
    $insConv->execute([1, '919876543212', $now, 4, 'pending', 'normal', $now]);      // id 3
    $insConv->execute([1, '919876543213', $now, null, 'open', 'low', $now]);         // id 4 (unassigned)
    $insConv->execute([1, '120363000000000@g.us', $now, 3, 'open', 'urgent', $now]); // id 5 (group excluded)
    $insConv->execute([1, '919876543299', $old, 3, 'resolved', 'low', $old]);        // id 6 (outside 30d window)
    $insConv->execute([5, '919111111111', $now, 6, 'open', 'urgent', $now]);         // id 7 (tenant B)

    $insMsg = $pdo->prepare(
        'INSERT INTO chat_messages (user_id, conversation_id, sender_type, body, created_at) VALUES (?, ?, ?, ?, ?)'
    );
    $insMsg->execute([1, 1, 'contact', 'Hi', $c1Start]);
    $insMsg->execute([1, 1, 'agent', 'Hello', $c1Reply]);
    $insMsg->execute([1, 2, 'contact', 'Need help', $c2Start]);
    $insMsg->execute([1, 2, 'bot', 'Auto reply', $c2Bot]);
    $insMsg->execute([1, 2, 'agent', 'Human reply', $c2Reply]);

    $pdo->prepare(
        "INSERT INTO crm_conversation_history (user_id, conversation_id, event_type, from_value, to_value, actor_user_id, actor_type, created_at)
         VALUES (1, 1, 'status', 'open', 'resolved', 3, 'user', ?)"
    )->execute([$c1Res]);

    // Round-robin disabled returns null without changing conversation
    r_assert($rr->assignConversation(1, 4, 1, 'owner') === null, 'disabled round-robin returns null');
    $chk4 = (int) ($pdo->query('SELECT crm_assignee_user_id FROM chat_conversations WHERE id = 4')->fetchColumn() ?: 0);
    r_assert($chk4 === 0, 'disabled round-robin leaves conversation unassigned');

    // Enable by supervisor
    $s1 = $rr->updateSettings(1, true, 'supervisor');
    r_assert($s1['round_robin_enabled'] === true && $s1['last_assigned_member_user_id'] === null, 'supervisor enables round-robin');

    // Preview does not advance pointer
    $preview = $rr->previewNextAssignee(1);
    r_assert($preview !== null && $preview['user_id'] === 3, 'preview predicts user 3 first');
    r_assert($rr->getSettings(1)['last_assigned_member_user_id'] === null, 'preview does not mutate pointer');

    // Invalid / cross-tenant / group conversation throws WITHOUT burning pointer
    r_throws(static fn () => $rr->assignConversation(1, 7, 1, 'owner'), InvalidArgumentException::class, 'cross-tenant conversation rejected');
    r_throws(static fn () => $rr->assignConversation(1, 5, 1, 'owner'), InvalidArgumentException::class, 'group conversation rejected');
    r_throws(static fn () => $rr->assignConversation(1, 999, 1, 'owner'), InvalidArgumentException::class, 'nonexistent conversation rejected');
    r_assert($rr->getSettings(1)['last_assigned_member_user_id'] === null, 'failed assignConversation does not burn pointer turn');

    // Valid deterministic rotation + history row
    $a1 = $rr->assignConversation(1, 4, 2, 'supervisor');
    r_assert($a1 === 3, 'first assign picks agent 3');
    $a2 = $rr->assignConversation(1, 4, 2, 'supervisor');
    r_assert($a2 === 4, 'second assign rotates to agent 4');
    $a3 = $rr->assignConversation(1, 4, 2, 'supervisor');
    r_assert($a3 === 3, 'third assign wraps to agent 3');

    $histCount = (int) $pdo->query("SELECT COUNT(*) FROM crm_conversation_history WHERE user_id = 1 AND conversation_id = 4 AND event_type = 'assignment'")->fetchColumn();
    r_assert($histCount === 3, 'round-robin writes 3 assignment history rows');

    // Toggling off and back on preserves pointer
    $rr->updateSettings(1, false, 'owner');
    $reEnabled = $rr->updateSettings(1, true, 'owner');
    r_assert($reEnabled['last_assigned_member_user_id'] === 3, 'toggle preserves last_assigned_member_user_id');

    // Restore conv 4 back to unassigned for reporting assertions
    $pdo->exec('UPDATE chat_conversations SET crm_assignee_user_id = NULL WHERE id = 4');

    // Deals (multi-currency + tenant B + agent scoping)
    $insDeal = $pdo->prepare(
        'INSERT INTO crm_deals (user_id, title, value, currency, stage, assignee_user_id, created_by, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $insDeal->execute([1, 'Deal 1', 1000.0, 'INR', 'won', 3, 1, $now, $now]);
    $insDeal->execute([1, 'Deal 2', 2000.0, 'INR', 'lost', 4, 1, $now, $now]);
    $insDeal->execute([1, 'Deal 3', 500.0, 'USD', 'won', 4, 3, $now, $now]); // created by agent 3
    $insDeal->execute([1, 'Deal 4', 300.0, 'INR', 'proposal', 4, 1, $now, $now]);
    $insDeal->execute([5, 'Tenant B Deal', 9999.0, 'INR', 'won', 6, 5, $now, $now]);

    // Reports tests
    $rep = new CrmReportsRepository($pdo);
    $denied = $rep->summary(1, 'invalid', 1, 30);
    r_assert($denied['allowed'] === false && $denied['conversations']['total'] === 0, 'invalid role fail-closed on reports');
    $deniedAgent = $rep->summary(1, 'agent', 0, 30);
    r_assert($deniedAgent['allowed'] === false, 'agent with actorUserId=0 fail-closed on reports');

    $ownerRep = $rep->summary(1, 'owner', 1, 30);
    r_assert($ownerRep['conversations']['total'] === 4, 'owner report counts 4 in-window 1:1 conversations (excludes group, old, tenant B)');
    r_assert($ownerRep['conversations']['open'] === 2 && $ownerRep['conversations']['pending'] === 1 && $ownerRep['conversations']['resolved'] === 1, 'status breakdown exact');
    r_assert($ownerRep['conversations']['unassigned'] === 1, 'unassigned count exact');
    r_assert($ownerRep['conversations']['resolution_rate'] === 25.0, 'resolution rate 1/4 = 25.0%');

    // Avg first response: conv1=120s, conv2=60s (bot ignored) => avg 90s
    r_assert($ownerRep['response_times']['first_response_samples'] === 2, 'first response has 2 samples');
    r_assert($ownerRep['response_times']['avg_first_response_seconds'] === 90.0, 'avg first response ignores bot (90s)');
    // Avg resolution: conv1=3600s
    r_assert($ownerRep['response_times']['resolution_samples'] === 1, 'resolution time has 1 sample');
    r_assert($ownerRep['response_times']['avg_resolution_seconds'] === 3600.0, 'avg resolution time is 3600s');

    // Priorities
    r_assert(count($ownerRep['priorities']) === 4, 'priority breakdown returns all 4 levels');
    r_assert($ownerRep['priorities'][0]['priority'] === 'urgent' && $ownerRep['priorities'][0]['count'] === 1, 'urgent priority count exact');

    // Deals conversion (4 deals: 2 won, 1 lost, 1 open; win_rate=66.7%, conversion=50.0%)
    r_assert($ownerRep['deals']['available'] === true && $ownerRep['deals']['total'] === 4, 'deal total exact');
    r_assert($ownerRep['deals']['won'] === 2 && $ownerRep['deals']['lost'] === 1 && $ownerRep['deals']['open'] === 1, 'deal won/lost/open exact');
    r_assert($ownerRep['deals']['win_rate'] === 66.7 && $ownerRep['deals']['conversion_rate'] === 50.0, 'deal win_rate and conversion_rate exact');
    r_assert(($ownerRep['deals']['won_values_by_currency']['INR'] ?? 0.0) === 1000.0 && ($ownerRep['deals']['won_values_by_currency']['USD'] ?? 0.0) === 500.0, 'deal won values separated by currency');

    // Agent scoping: agent 3 sees ONLY own conversations (id 1 & 2) and own deals (Deal 1 & Deal 3)
    $agentRep = $rep->summary(1, 'agent', 3, 30);
    r_assert($agentRep['is_scoped_to_actor'] === true, 'agent report flagged as actor-scoped');
    r_assert($agentRep['conversations']['total'] === 2 && $agentRep['conversations']['unassigned'] === 0, 'agent sees only 2 own conversations');
    r_assert(count($agentRep['agents']) === 1 && $agentRep['agents'][0]['user_id'] === 3, 'agent performance returns only own row');
    r_assert($agentRep['deals']['total'] === 2 && $agentRep['deals']['won'] === 2 && $agentRep['deals']['lost'] === 0, 'agent sees only own assigned/created deals');

    // Tenant B isolation
    $tenantBRep = $rep->summary(5, 'owner', 5, 30);
    r_assert($tenantBRep['conversations']['total'] === 1 && $tenantBRep['deals']['total'] === 1, 'tenant B isolated from tenant A');

    // Missing optional column/table safety (drop crm_deals & crm_conversation_history)
    $pdo->exec('DROP TABLE crm_deals; DROP TABLE crm_conversation_history;');
    CrmReportsRepository::resetCache();
    CrmRoundRobinRepository::resetCache();
    $degraded = $rep->summary(1, 'owner', 1, 30);
    r_assert($degraded['deals']['available'] === false && $degraded['response_times']['resolution_samples'] === 0, 'reports gracefully guard missing deals and history tables');
    r_assert($rr->assignConversation(1, 4, 1, 'owner') === 4, 'round-robin assigns gracefully without history table');
} else {
    echo "SKIP: sqlite PDO driver not available; ran pure + static checks only\n";
}

// --- 3. Migration 066 & UI/route contract checks ---
$mig066 = $read('migrations/066_crm_round_robin.sql');
r_assert(str_contains($mig066, 'CREATE TABLE IF NOT EXISTS `crm_assignment_settings`'), 'migration 066 creates crm_assignment_settings');
r_assert(str_contains($mig066, 'PRIMARY KEY (`user_id`)'), 'migration 066 sets user_id as PK');
r_assert(str_contains($mig066, '`round_robin_enabled` TINYINT(1) NOT NULL DEFAULT 0'), 'migration 066 round_robin_enabled default 0');
r_assert(str_contains($mig066, '`last_assigned_member_user_id` BIGINT(20) UNSIGNED DEFAULT NULL'), 'migration 066 nullable last_assigned_member_user_id');
r_assert(str_contains($mig066, '`updated_at`'), 'migration 066 includes updated_at');
r_assert(str_contains($mig066, 'FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE'), 'migration 066 FK users cascade');
r_assert(str_contains($mig066, 'KEY `idx_crm_assign_settings_last_member`'), 'migration 066 explicit secondary index');

$rrRepoSrc = $read('src/crm/CrmRoundRobinRepository.php');
r_assert(str_contains($rrRepoSrc, 'crm_assignee_user_id') && !str_contains($rrRepoSrc, 'crm_assigned_user_id'), 'round-robin uses actual crm_assignee_user_id column');
r_assert(str_contains($rrRepoSrc, 'FOR UPDATE'), 'round-robin uses SELECT ... FOR UPDATE on MySQL');

$repRepoSrc = $read('src/crm/CrmReportsRepository.php');
r_assert(str_contains($repRepoSrc, 'crm_assignee_user_id') && !str_contains($repRepoSrc, 'crm_assigned_user_id'), 'reports repo uses actual crm_assignee_user_id column');
r_assert(str_contains($repRepoSrc, 'GROUP BY c.crm_assignee_user_id'), 'reports repo uses SQL GROUP BY for agent performance');
r_assert(str_contains($repRepoSrc, 'GROUP BY d.stage, d.currency'), 'reports repo uses SQL GROUP BY for deal conversion');

$dataSrc = $read('src/data/dashboard/crm-reports.data.php');
r_assert(str_contains($dataSrc, 'CrmTeamRepository::resolveFromSession'), 'reports data resolves CRM tenant context');
r_assert(str_contains($dataSrc, 'CrmSettings::gateAllows'), 'reports data enforces CRM enabled gate');

$viewSrc = $read('src/pages/dashboard/crm-reports.php');
foreach (['crm-reports', 'crm-round-robin', 'crm-round-robin-assign'] as $route) {
    r_assert(str_contains($viewSrc, "page={$route}"), "reports view references route {$route}");
}
r_assert(str_contains($viewSrc, 'csrf_token()'), 'reports view includes CSRF tokens');
r_assert(str_contains($viewSrc, 'X-Requested-With'), 'reports view uses AJAX header');
r_assert(str_contains($viewSrc, '<noscript>'), 'reports view includes non-JS fallback note');
r_assert(str_contains($viewSrc, 'teardownCrmReports') && str_contains($viewSrc, 'registerCleanup(teardownCrmReports)'), 'reports view registers nav-shell cleanup');
r_assert(str_contains($viewSrc, 'textContent') && !str_contains($viewSrc, 'innerHTML'), 'reports view JS avoids innerHTML and uses textContent');

echo "CRM Phase 3 step 2 (Round-robin + Reports) offline contract OK\n";
