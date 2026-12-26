<?php

declare(strict_types=1);

/**
 * CRM Phase 3 step 1 (productivity) offline tests:
 * saved replies CRUD/tenant isolation/shortcut uniqueness/role gating,
 * priority set + filter contract, bulk assign/status/priority/tag with
 * agent scoping and history, migration 063, and static UI wiring.
 * conversations() itself is MySQL-only (REGEXP_REPLACE), so its
 * priority filter/sort are static-asserted here.
 */
function p3_assert(bool $c, string $m): void
{
    if (!$c) {
        fwrite(STDERR, "FAIL: {$m}\n");
        exit(1);
    }
    echo "PASS: {$m}\n";
}

function p3_throws(callable $fn, string $msg): void
{
    try {
        $fn();
    } catch (InvalidArgumentException) {
        echo "PASS: {$msg}\n";
        return;
    }
    p3_assert(false, $msg . ' (did not throw)');
}

$root = dirname(__DIR__);
$read = static fn (string $p): string => (string) file_get_contents($root . '/' . $p);

require_once $root . '/src/crm/CrmFormat.php';
require_once $root . '/src/crm/CrmPermissions.php';
require_once $root . '/src/crm/CrmTeamRepository.php';
require_once $root . '/src/crm/CrmRepository.php';

// Normalizers / role gating
p3_assert(CrmRepository::normalizePriority('URGENT') === 'urgent', 'priority normalized');
p3_assert(CrmRepository::normalizePriority('critical') === null, 'invalid priority rejected');
p3_assert(CrmRepository::normalizePriorityFilter('high') === 'high', 'priority filter normalized');
p3_assert(CrmRepository::normalizePriorityFilter('bogus') === 'all', 'invalid priority filter falls back to all');
p3_assert(CrmRepository::priorityLabel('urgent') === 'Urgent', 'priority label');
p3_assert(CrmRepository::normalizeShortcut('/Price List!') === 'price-list', 'shortcut normalized');
p3_assert(CrmRepository::normalizeShortcut('  ') === null, 'empty shortcut is null');
p3_assert(CrmRepository::canManageSavedReplies('owner') && CrmRepository::canManageSavedReplies('supervisor'), 'owner/supervisor manage saved replies');
p3_assert(!CrmRepository::canManageSavedReplies('agent') && !CrmRepository::canManageSavedReplies(''), 'agent/invalid cannot manage saved replies');

if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    CrmTeamRepository::resetCache();
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec("
        CREATE TABLE crm_saved_replies (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            title TEXT NOT NULL,
            body TEXT NOT NULL,
            shortcut TEXT DEFAULT NULL,
            created_by INTEGER DEFAULT NULL,
            created_at TEXT DEFAULT (datetime('now')),
            updated_at TEXT DEFAULT (datetime('now')),
            UNIQUE(user_id, shortcut)
        );
        CREATE TABLE chat_conversations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            phone TEXT NOT NULL,
            crm_status TEXT NOT NULL DEFAULT 'open',
            crm_status_changed_at TEXT DEFAULT NULL,
            crm_priority TEXT NOT NULL DEFAULT 'normal',
            crm_assignee_user_id INTEGER DEFAULT NULL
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
            created_at TEXT DEFAULT (datetime('now'))
        );
        CREATE TABLE crm_tags (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            name TEXT NOT NULL,
            UNIQUE(user_id, name)
        );
        CREATE TABLE crm_contact_tags (
            user_id INTEGER NOT NULL,
            phone TEXT NOT NULL,
            tag_id INTEGER NOT NULL,
            UNIQUE(user_id, phone, tag_id)
        );
    ");
    $repo = new CrmRepository($pdo);
    $tenantA = 1; $tenantB = 2; $ownerA = 1; $agentA = 3; $supA = 4;

    // Saved replies CRUD
    $r1 = $repo->createSavedReply($tenantA, $ownerA, 'owner', 'Price list', 'Here is our price list.', '/price');
    p3_assert($r1['id'] > 0 && $r1['shortcut'] === 'price', 'saved reply created with normalized shortcut');
    $r2 = $repo->createSavedReply($tenantA, $supA, 'supervisor', 'Thanks', 'Thank you for contacting us.');
    p3_assert($r2['shortcut'] === null, 'supervisor can create saved reply without shortcut');
    p3_throws(static fn () => $repo->createSavedReply($tenantA, $agentA, 'agent', 'Nope', 'Nope'), 'agent cannot create saved reply');
    p3_throws(static fn () => $repo->createSavedReply($tenantA, $ownerA, 'owner', 'Dupe', 'Dupe body', 'price'), 'duplicate shortcut in tenant rejected');
    $rB = $repo->createSavedReply($tenantB, $tenantB, 'owner', 'B price', 'B body', 'price');
    p3_assert($rB['id'] > 0, 'same shortcut allowed in another tenant');
    p3_assert(count($repo->listSavedReplies($tenantA)) === 2, 'list is tenant-scoped');
    p3_assert(count($repo->listSavedReplies($tenantA, 'price')) === 1, 'list search matches title/shortcut');
    p3_assert(count($repo->listSavedReplies($tenantB)) === 1, 'other tenant list isolated');

    $upd = $repo->updateSavedReply($tenantA, 'supervisor', $r1['id'], 'Prices', 'Updated prices.', 'prices');
    p3_assert($upd !== null && $upd['title'] === 'Prices' && $upd['shortcut'] === 'prices', 'saved reply updated');
    p3_assert($repo->updateSavedReply($tenantB, 'owner', $r1['id'], 'Hack', 'Hack') === null, 'cross-tenant update blocked');
    p3_throws(static fn () => $repo->updateSavedReply($tenantA, 'agent', $r1['id'], 'Hack', 'Hack'), 'agent cannot update saved reply');
    p3_throws(static fn () => $repo->createSavedReply($tenantA, $ownerA, 'owner', '', 'body'), 'empty title rejected');
    p3_throws(static fn () => $repo->createSavedReply($tenantA, $ownerA, 'owner', 'T', ''), 'empty body rejected');

    p3_assert($repo->deleteSavedReply($tenantB, 'owner', $r2['id']) === false, 'cross-tenant delete blocked');
    p3_throws(static fn () => $repo->deleteSavedReply($tenantA, 'agent', $r2['id']), 'agent cannot delete saved reply');
    p3_assert($repo->deleteSavedReply($tenantA, 'owner', $r2['id']) === true, 'owner deletes saved reply');
    p3_assert(count($repo->listSavedReplies($tenantA)) === 1, 'delete reflected in list');

    // Conversations fixture
    $mkConv = static function (int $userId, string $phone, ?int $assignee) use ($pdo): int {
        $pdo->prepare('INSERT INTO chat_conversations (user_id, phone, crm_assignee_user_id) VALUES (?, ?, ?)')
            ->execute([$userId, $phone, $assignee]);
        return (int) $pdo->lastInsertId();
    };
    $c1 = $mkConv($tenantA, '919999900001', $agentA);
    $c2 = $mkConv($tenantA, '919999900002', null);
    $c3 = $mkConv($tenantA, '120363000000000000@g.us', null); // group: never CRM
    $cB = $mkConv($tenantB, '919999900003', null);

    // Priority set
    p3_assert($repo->setPriority($tenantA, $c1, 'urgent') === 'urgent', 'priority set urgent');
    p3_assert($repo->setPriority($tenantA, $c1, 'critical') === null, 'invalid priority not stored');
    p3_assert($repo->setPriority($tenantB, $c1, 'low') === null, 'cross-tenant priority blocked');
    p3_assert($repo->setPriority($tenantA, $c3, 'high') === null, 'group conversation priority blocked');
    $pr = $pdo->query("SELECT crm_priority FROM chat_conversations WHERE id = {$c1}")->fetchColumn();
    p3_assert($pr === 'urgent', 'priority persisted');

    // Bulk: owner status + history
    $res = $repo->bulkUpdate($tenantA, [$c1, $c2, $c3, $cB], 'status', 'pending', $ownerA, 'owner');
    p3_assert($res['updated'] === 2 && $res['skipped'] === 2, 'bulk status skips group and cross-tenant rows');
    $hist = (int) $pdo->query("SELECT COUNT(*) FROM crm_conversation_history WHERE event_type = 'status' AND to_value = 'pending'")->fetchColumn();
    p3_assert($hist === 2, 'bulk status writes history per conversation');

    // Bulk: agent only own assigned, cannot assign
    $res = $repo->bulkUpdate($tenantA, [$c1, $c2], 'priority', 'high', $agentA, 'agent');
    p3_assert($res['updated'] === 1 && $res['skipped'] === 1, 'agent bulk priority only own assigned');
    p3_throws(static fn () => $repo->bulkUpdate($tenantA, [$c1], 'assign', (string) $agentA, $agentA, 'agent'), 'agent cannot bulk assign');

    // Bulk: assign with allowed list + history, unassign
    $res = $repo->bulkUpdate($tenantA, [$c2], 'assign', (string) $agentA, $supA, 'supervisor', [$ownerA, $agentA, $supA]);
    p3_assert($res['updated'] === 1, 'supervisor bulk assign works');
    $assignee = $pdo->query("SELECT crm_assignee_user_id FROM chat_conversations WHERE id = {$c2}")->fetchColumn();
    p3_assert((int) $assignee === $agentA, 'bulk assignee persisted');
    p3_throws(static fn () => $repo->bulkUpdate($tenantA, [$c2], 'assign', '999', $supA, 'supervisor', [$ownerA, $agentA]), 'bulk assign rejects non-member');
    $res = $repo->bulkUpdate($tenantA, [$c2], 'assign', '0', $ownerA, 'owner', [$ownerA, $agentA]);
    $assignee = $pdo->query("SELECT crm_assignee_user_id FROM chat_conversations WHERE id = {$c2}")->fetchColumn();
    p3_assert($res['updated'] === 1 && ($assignee === null || $assignee === false), 'bulk unassign works');
    $hist = (int) $pdo->query("SELECT COUNT(*) FROM crm_conversation_history WHERE event_type = 'assignment'")->fetchColumn();
    p3_assert($hist === 2, 'bulk assignment writes history');

    // Bulk: tag (idempotent)
    $repo->bulkUpdate($tenantA, [$c1, $c2], 'tag', 'Hot lead', $ownerA, 'owner');
    $repo->bulkUpdate($tenantA, [$c1, $c2], 'tag', 'Hot lead', $ownerA, 'owner');
    $tagLinks = (int) $pdo->query('SELECT COUNT(*) FROM crm_contact_tags')->fetchColumn();
    p3_assert($tagLinks === 2, 'bulk tag links once per phone, repeat is idempotent');

    p3_throws(static fn () => $repo->bulkUpdate($tenantA, [], 'status', 'open', $ownerA, 'owner'), 'bulk with no selection rejected');
    p3_throws(static fn () => $repo->bulkUpdate($tenantA, [$c1], 'delete', '', $ownerA, 'owner'), 'unknown bulk action rejected');
    p3_throws(static fn () => $repo->bulkUpdate($tenantA, [$c1], 'status', 'open', $ownerA, ''), 'bulk unknown role fail-closed');
    p3_throws(static fn () => $repo->bulkUpdate($tenantA, [$c1], 'status', 'open', $ownerA, 'superadmin'), 'bulk bogus role fail-closed');
    p3_throws(static fn () => $repo->bulkUpdate($tenantA, [$c1], 'priority', 'critical', $ownerA, 'owner'), 'bulk invalid priority rejected');
}

// Migration 063 + static wiring
$mig = $read('migrations/063_crm_productivity.sql');
p3_assert(str_contains($mig, 'CREATE TABLE IF NOT EXISTS `crm_saved_replies`'), 'migration 063 creates crm_saved_replies');
p3_assert(str_contains($mig, 'UNIQUE KEY `uq_crm_saved_reply_shortcut` (`user_id`, `shortcut`)'), 'migration 063 shortcut unique per tenant');
p3_assert(str_contains($mig, "ADD COLUMN `crm_priority` ENUM('low','normal','high','urgent')"), 'migration 063 priority enum');
p3_assert(str_contains($mig, 'idx_chat_conv_crm_priority'), 'migration 063 priority index');

$repoSrc = $read('src/crm/CrmRepository.php');
p3_assert(str_contains($repoSrc, "c.crm_priority = ?"), 'conversations() priority filter predicate');
p3_assert(str_contains($repoSrc, "CASE crm_priority WHEN 'urgent' THEN 0"), 'conversations() priority-first sort');
p3_assert(str_contains($repoSrc, "'normal' AS crm_priority"), 'contact-only rows carry normal priority');

$view = $read('src/pages/dashboard/crm.php');
$data = $read('src/data/dashboard/crm.data.php');
p3_assert(str_contains($data, "normalizePriorityFilter((string) (\$_GET['pr'] ?? 'all'))"), 'data reads pr filter');
p3_assert(str_contains($data, 'listSavedReplies($crmTenantUserId)'), 'data loads saved replies');
p3_assert(str_contains($view, '<span class="crm-filter-label">Priority</span>'), 'priority filter row labeled');
p3_assert(str_contains($view, 'data-crm-filter="pr"'), 'priority pills wired');
p3_assert(str_contains($view, 'withQuery(sForm.dataset.searchUrl,{q,f,s,a,pr})'), 'search forwards pr');
p3_assert(str_contains($view, 'withQuery(liveUrl,{q,f,s,a,pr,p:listPage'), 'live poll forwards pr');
p3_assert(str_contains($view, 'crm-bulk-check') && str_contains($view, 'id="crmBulkBar"'), 'bulk checkboxes and bar present');
p3_assert(str_contains($view, "index.php?page=crm-bulk"), 'bulk form route present');
p3_assert(str_contains($view, "fd.append('conversation_ids[]'"), 'bulk posts conversation_ids[]');
p3_assert(str_contains($view, 'id="crmSavedToggle"') && str_contains($view, 'data-saved-insert'), 'saved replies picker present');
foreach (['crm-saved-replies-create', 'crm-saved-replies-update', 'crm-saved-replies-delete', 'crm-saved-replies-list', 'crm-priority'] as $route) {
    p3_assert(str_contains($view, 'index.php?page=' . $route), "route {$route} referenced in UI");
}
p3_assert(str_contains($view, 'id="crmPrioritySelect"'), 'priority selector present');
p3_assert(str_contains($view, 'data-crm-row-priority'), 'priority badge in rows');
p3_assert(!str_contains($view, "+'&q='"), 'no broken & query appends');

echo "CRM Phase 3 productivity contract OK\n";
