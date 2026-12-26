<?php

declare(strict_types=1);

/**
 * CRM Phase 3 step 1 (Sales Management: Deals + Tasks) offline tests:
 * - Pure helpers: stages, currencies, Indian/international money format,
 *   date validation, value normalization, priority/status/overdue logic
 * - Permissions matrix: owner full, supervisor manage all, agent own
 *   assigned/created only, fail-closed on invalid/empty role
 * - Real SQLite in-memory behavioral tests:
 *   - Deals CRUD, stage moves, closed_at lifecycle, pipeline grouping + totals
 *     (including multi-currency honesty), search with escaped wildcards,
 *     assignee validation
 *   - Tasks CRUD, optional deal/phone link, complete/reopen + completed_at,
 *     overdue highlight/filter/stats, sorting (overdue open first, done last)
 *   - Cross-tenant isolation (tenant B cannot read/update/move/delete/link tenant A)
 *   - Agent scoping (own assigned/created only, forced self-assignee, cannot reassign)
 *   - Deleting a deal sets linked tasks.deal_id to NULL (ON DELETE SET NULL)
 * - Migration 064 & view/contract checks (AJAX routes, CSRF, non-JS fallback,
 *   XSS-safe DOM rendering, nav-shell cleanup)
 */
function t3_assert(bool $c, string $m): void
{
    if (!$c) {
        fwrite(STDERR, "FAIL: {$m}\n");
        exit(1);
    }
    echo "PASS: {$m}\n";
}

function t3_throws(callable $fn, string $expectedClass, string $msg): void
{
    try {
        $fn();
    } catch (Throwable $e) {
        t3_assert($e instanceof $expectedClass, $msg);
        return;
    }
    t3_assert(false, $msg . ' (did not throw)');
}

$root = dirname(__DIR__);
$read = static fn (string $p): string => (string) file_get_contents($root . '/' . $p);

require_once $root . '/src/crm/CrmPermissions.php';
require_once $root . '/src/crm/CrmTeamRepository.php';
require_once $root . '/src/crm/CrmDealsRepository.php';
require_once $root . '/src/crm/CrmTasksRepository.php';

// --- 1. Pure helpers & validators ---
t3_assert(CrmDealsRepository::STAGES === ['new', 'qualified', 'proposal', 'won', 'lost'], 'default pipeline stages configured');
t3_assert(CrmDealsRepository::DEFAULT_CURRENCY === 'INR', 'default currency is INR');
t3_assert(CrmDealsRepository::normalizeStage(' PROPOSAL ') === 'proposal', 'normalizeStage trims and lowercases');
t3_assert(CrmDealsRepository::normalizeStage('archived') === null, 'normalizeStage rejects unknown stage');
t3_assert(CrmDealsRepository::stageLabel('qualified') === 'Qualified', 'stageLabel qualified');
t3_assert(CrmDealsRepository::isClosedStage('won') === true, 'won is closed stage');
t3_assert(CrmDealsRepository::isClosedStage('lost') === true, 'lost is closed stage');
t3_assert(CrmDealsRepository::isClosedStage('proposal') === false, 'proposal is open stage');

t3_assert(CrmDealsRepository::normalizeCurrency('') === 'INR', 'empty currency defaults to INR');
t3_assert(CrmDealsRepository::normalizeCurrency('usd') === 'USD', 'currency uppercased');
t3_throws(static fn () => CrmDealsRepository::normalizeCurrency('RUPEE'), InvalidArgumentException::class, 'invalid currency rejected');

t3_assert(CrmDealsRepository::normalizeValue('1,25,000.50') === 125000.5, 'normalizeValue parses commas and decimals');
t3_assert(CrmDealsRepository::normalizeValue('') === 0.0, 'empty value normalizes to 0');
t3_throws(static fn () => CrmDealsRepository::normalizeValue(-5), InvalidArgumentException::class, 'negative value rejected');
t3_throws(static fn () => CrmDealsRepository::normalizeValue('abc'), InvalidArgumentException::class, 'non-numeric value rejected');

t3_assert(CrmDealsRepository::normalizeDate('2026-12-31') === '2026-12-31', 'valid date accepted');
t3_assert(CrmDealsRepository::normalizeDate('') === null, 'empty date returns null');
t3_throws(static fn () => CrmDealsRepository::normalizeDate('2026-02-30'), InvalidArgumentException::class, 'invalid calendar date rejected');
t3_throws(static fn () => CrmDealsRepository::normalizeDate('31-12-2026'), InvalidArgumentException::class, 'non-ISO date rejected');

t3_assert(CrmDealsRepository::formatMoney(125000, 'INR') === '₹1,25,000', 'INR Indian grouping format');
t3_assert(CrmDealsRepository::formatMoney(1500.5, 'USD') === '$1,500.50', 'USD format with decimals');

t3_assert(CrmTasksRepository::normalizePriority('HIGH') === 'high', 'normalizePriority high');
t3_assert(CrmTasksRepository::normalizePriority('urgent') === null, 'normalizePriority rejects unknown');
t3_assert(CrmTasksRepository::normalizeStatus('DONE') === 'done', 'normalizeStatus done');
t3_assert(CrmTasksRepository::normalizeStatus('pending') === null, 'normalizeStatus rejects unknown');
t3_assert(CrmTasksRepository::normalizeStatusFilter('overdue') === 'overdue', 'status filter overdue allowed');
t3_assert(CrmTasksRepository::normalizeStatusFilter('bogus') === 'all', 'unknown status filter falls back to all');

t3_assert(CrmTasksRepository::isOverdue(['status' => 'open', 'due_date' => '2026-05-01'], '2026-05-02') === true, 'past due open task is overdue');
t3_assert(CrmTasksRepository::isOverdue(['status' => 'open', 'due_date' => '2026-05-02'], '2026-05-02') === false, 'due today is not overdue');
t3_assert(CrmTasksRepository::isOverdue(['status' => 'done', 'due_date' => '2026-05-01'], '2026-05-02') === false, 'done task is never overdue');
t3_assert(CrmTasksRepository::isOverdue(['status' => 'open', 'due_date' => null], '2026-05-02') === false, 'task without due date is not overdue');

// --- 2. Pure permissions matrix ---
$otherDeal = ['assignee_user_id' => 99, 'created_by' => 88];
$assignedDeal = ['assignee_user_id' => 3, 'created_by' => 1];
$createdDeal = ['assignee_user_id' => 2, 'created_by' => 3];

t3_assert(CrmDealsRepository::canAccessDeal('owner', 1, $otherDeal) === true, 'owner accesses any deal');
t3_assert(CrmDealsRepository::canAccessDeal('supervisor', 2, $otherDeal) === true, 'supervisor accesses any deal');
t3_assert(CrmDealsRepository::canAccessDeal('agent', 3, $assignedDeal) === true, 'agent accesses assigned deal');
t3_assert(CrmDealsRepository::canAccessDeal('agent', 3, $createdDeal) === true, 'agent accesses created deal');
t3_assert(CrmDealsRepository::canAccessDeal('agent', 3, $otherDeal) === false, 'agent blocked from others deal');
t3_assert(CrmDealsRepository::canAccessDeal('', 1, $assignedDeal) === false, 'empty role fail-closed on deal');
t3_assert(CrmDealsRepository::canAssign('owner') === true && CrmDealsRepository::canAssign('supervisor') === true && CrmDealsRepository::canAssign('agent') === false, 'deal assign matrix');

t3_assert(CrmTasksRepository::canAccessTask('owner', 1, $otherDeal) === true, 'owner accesses any task');
t3_assert(CrmTasksRepository::canAccessTask('supervisor', 2, $otherDeal) === true, 'supervisor accesses any task');
t3_assert(CrmTasksRepository::canAccessTask('agent', 3, $assignedDeal) === true, 'agent accesses assigned task');
t3_assert(CrmTasksRepository::canAccessTask('agent', 3, $createdDeal) === true, 'agent accesses created task');
t3_assert(CrmTasksRepository::canAccessTask('agent', 3, $otherDeal) === false, 'agent blocked from others task');
t3_assert(CrmTasksRepository::canAccessTask('invalid', 1, $assignedDeal) === false, 'invalid role fail-closed on task');

// --- 3. Real SQLite in-memory behavioral tests ---
if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    CrmTeamRepository::resetCache();
    CrmDealsRepository::resetCache();
    CrmTasksRepository::resetCache();

    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec("
        CREATE TABLE users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            email TEXT NOT NULL UNIQUE,
            workspace_mode TEXT NOT NULL DEFAULT 'crm',
            created_at TEXT DEFAULT (datetime('now'))
        );
        CREATE TABLE crm_team_members (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_user_id INTEGER NOT NULL,
            member_user_id INTEGER DEFAULT NULL,
            email TEXT NOT NULL,
            display_name TEXT DEFAULT NULL,
            role TEXT NOT NULL DEFAULT 'agent',
            status TEXT NOT NULL DEFAULT 'active',
            created_at TEXT DEFAULT (datetime('now')),
            UNIQUE(tenant_user_id, email)
        );
        CREATE TABLE crm_deals (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            title TEXT NOT NULL,
            contact_phone TEXT DEFAULT NULL,
            contact_name TEXT DEFAULT NULL,
            value REAL NOT NULL DEFAULT 0.00,
            currency TEXT NOT NULL DEFAULT 'INR',
            stage TEXT NOT NULL DEFAULT 'new',
            expected_close_date TEXT DEFAULT NULL,
            assignee_user_id INTEGER DEFAULT NULL,
            created_by INTEGER DEFAULT NULL,
            notes TEXT DEFAULT NULL,
            closed_at TEXT DEFAULT NULL,
            created_at TEXT DEFAULT (datetime('now')),
            updated_at TEXT DEFAULT (datetime('now')),
            FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        );
        CREATE TABLE crm_tasks (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            deal_id INTEGER DEFAULT NULL,
            title TEXT NOT NULL,
            contact_phone TEXT DEFAULT NULL,
            due_date TEXT DEFAULT NULL,
            priority TEXT NOT NULL DEFAULT 'normal',
            status TEXT NOT NULL DEFAULT 'open',
            assignee_user_id INTEGER DEFAULT NULL,
            created_by INTEGER DEFAULT NULL,
            notes TEXT DEFAULT NULL,
            completed_at TEXT DEFAULT NULL,
            created_at TEXT DEFAULT (datetime('now')),
            updated_at TEXT DEFAULT (datetime('now')),
            FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
            FOREIGN KEY (deal_id) REFERENCES crm_deals (id) ON DELETE SET NULL
        );
    ");

    $mkUser = static function (string $name, string $email) use ($pdo): int {
        $pdo->prepare('INSERT INTO users (name, email) VALUES (?, ?)')->execute([$name, $email]);
        return (int) $pdo->lastInsertId();
    };

    $ownerA = $mkUser('Alice Owner', 'alice@a.test');
    $supA = $mkUser('Bob Sup', 'bob@a.test');
    $agent1 = $mkUser('Cara Agent', 'cara@a.test');
    $agent2 = $mkUser('Dan Agent', 'dan@a.test');
    $ownerB = $mkUser('Eve Owner', 'eve@b.test');

    $addMember = static function (int $tenant, int $member, string $email, string $role, string $status = 'active') use ($pdo): void {
        $pdo->prepare('INSERT INTO crm_team_members (tenant_user_id, member_user_id, email, role, status) VALUES (?, ?, ?, ?, ?)')
            ->execute([$tenant, $member, $email, $role, $status]);
    };
    $addMember($ownerA, $supA, 'bob@a.test', 'supervisor');
    $addMember($ownerA, $agent1, 'cara@a.test', 'agent');
    $addMember($ownerA, $agent2, 'dan@a.test', 'agent');

    $deals = new CrmDealsRepository($pdo);
    $tasks = new CrmTasksRepository($pdo);
    $today = '2026-12-26';

    // Deals CRUD + default currency + stage validation
    $d1 = $deals->createDeal($ownerA, $ownerA, 'owner', [
        'title' => 'Acme Annual Plan',
        'contact_name' => 'Rohan Mehta',
        'contact_phone' => '919876543210',
        'value' => '50,000',
        'expected_close_date' => '2027-01-15',
        'assignee_user_id' => $agent1,
        'notes' => 'Follow up on pricing.',
    ]);
    t3_assert($d1['currency'] === 'INR' && $d1['value'] === 50000.0 && $d1['stage'] === 'new', 'deal created with INR default and new stage');
    t3_assert($d1['closed_at'] === null, 'open deal has null closed_at');
    t3_assert($d1['assignee_user_id'] === $agent1, 'owner assigned deal to agent1');

    // Supervisor creates and assigns deal to agent2
    $d2 = $deals->createDeal($ownerA, $supA, 'supervisor', [
        'title' => 'Global Export Order',
        'contact_phone' => '15551234567',
        'value' => 1200,
        'currency' => 'USD',
        'stage' => 'proposal',
        'assignee_user_id' => $agent2,
    ]);
    t3_assert($d2['currency'] === 'USD' && $d2['stage'] === 'proposal', 'supervisor creates USD proposal deal');

    // Cannot assign user from another tenant
    t3_throws(
        static fn () => $deals->createDeal($ownerA, $ownerA, 'owner', [
            'title' => 'Bad Assignee',
            'assignee_user_id' => $ownerB,
        ]),
        InvalidArgumentException::class,
        'cross-tenant assignee rejected on deal'
    );

    // Invalid stage / empty title rejected
    t3_throws(
        static fn () => $deals->createDeal($ownerA, $ownerA, 'owner', ['title' => '   ']),
        InvalidArgumentException::class,
        'empty deal title rejected'
    );
    t3_throws(
        static fn () => $deals->createDeal($ownerA, $ownerA, 'owner', ['title' => 'X', 'stage' => 'invalid']),
        InvalidArgumentException::class,
        'invalid deal stage rejected'
    );

    // Agent creates own deal: forced assignee = agent1 even if another user passed
    $d3 = $deals->createDeal($ownerA, $agent1, 'agent', [
        'title' => 'Beta Trial Upgrade 100%',
        'value' => 25000,
        'stage' => 'qualified',
        'assignee_user_id' => $agent2,
    ]);
    t3_assert($d3['assignee_user_id'] === $agent1 && $d3['created_by'] === $agent1, 'agent forced as self-assignee on create');

    // Agent cannot reassign deal on update
    $d3Updated = $deals->updateDeal($ownerA, (int) $d3['id'], $agent1, 'agent', [
        'value' => 30000,
        'assignee_user_id' => $agent2,
    ]);
    t3_assert($d3Updated !== null && $d3Updated['value'] === 30000.0 && $d3Updated['assignee_user_id'] === $agent1, 'agent cannot reassign deal');

    // Stage move sets closed_at on won/lost and clears it on reopen
    $d1Won = $deals->moveStage($ownerA, (int) $d1['id'], 'won', $agent1, 'agent');
    t3_assert($d1Won !== null && $d1Won['stage'] === 'won' && !empty($d1Won['closed_at']), 'moving deal to won sets closed_at');
    $d1Reopen = $deals->moveStage($ownerA, (int) $d1['id'], 'proposal', $supA, 'supervisor');
    t3_assert($d1Reopen !== null && $d1Reopen['stage'] === 'proposal' && $d1Reopen['closed_at'] === null, 'reopening deal clears closed_at');
    $d1Won = $deals->moveStage($ownerA, (int) $d1['id'], 'won', $ownerA, 'owner');
    t3_assert($d1Won !== null && $d1Won['stage'] === 'won', 'owner moves deal back to won');

    // Agent scoping: agent1 sees d1 & d3, NOT d2
    $agent1Deals = $deals->listDeals($ownerA, $agent1, 'agent');
    t3_assert(count($agent1Deals) === 2, 'agent1 sees only own 2 deals');
    t3_assert($deals->getDeal($ownerA, (int) $d2['id'], $agent1, 'agent') === null, 'agent1 cannot view agent2 deal');
    t3_assert($deals->moveStage($ownerA, (int) $d2['id'], 'won', $agent1, 'agent') === null, 'agent1 cannot move agent2 deal');
    t3_assert($deals->deleteDeal($ownerA, (int) $d2['id'], $agent1, 'agent') === null, 'agent1 cannot delete agent2 deal');

    // Supervisor & owner see all 3 deals
    t3_assert(count($deals->listDeals($ownerA, $supA, 'supervisor')) === 3, 'supervisor sees all 3 tenant deals');
    t3_assert(count($deals->listDeals($ownerA, $ownerA, 'owner')) === 3, 'owner sees all 3 tenant deals');

    // Escaped LIKE search (literal %)
    $pctMatches = $deals->listDeals($ownerA, $ownerA, 'owner', ['search' => '100%']);
    t3_assert(count($pctMatches) === 1 && (int) $pctMatches[0]['id'] === (int) $d3['id'], 'deal search escapes LIKE wildcard %');

    // Pipeline grouping & multi-currency totals
    $pipe = $deals->pipeline($ownerA, $ownerA, 'owner');
    t3_assert(count($pipe['stages']) === 5, 'pipeline returns all 5 stage columns');
    t3_assert($pipe['summary']['total_deals'] === 3 && $pipe['summary']['open_deals'] === 2 && $pipe['summary']['won_deals'] === 1 && $pipe['summary']['lost_deals'] === 0, 'pipeline summary counts accurate');
    t3_assert(($pipe['summary']['won_by_currency']['INR'] ?? 0) === 50000.0, 'pipeline won INR total accurate');
    t3_assert(($pipe['summary']['open_by_currency']['INR'] ?? 0) === 30000.0 && ($pipe['summary']['open_by_currency']['USD'] ?? 0) === 1200.0, 'pipeline open totals separated by currency');
    t3_assert(str_contains($pipe['summary']['formatted_open'], '₹30,000') && str_contains($pipe['summary']['formatted_open'], '$1,200'), 'pipeline formatted open shows both currencies honestly');

    // Tenant isolation for deals
    $dB = $deals->createDeal($ownerB, $ownerB, 'owner', ['title' => 'Tenant B Deal', 'value' => 9999]);
    t3_assert(count($deals->listDeals($ownerB, $ownerB, 'owner')) === 1, 'tenant B only sees own deal');
    t3_assert($deals->getDeal($ownerB, (int) $d1['id'], $ownerB, 'owner') === null, 'tenant B cannot read tenant A deal');
    t3_assert($deals->updateDeal($ownerB, (int) $d1['id'], $ownerB, 'owner', ['title' => 'Hijack']) === null, 'tenant B cannot update tenant A deal');
    t3_assert($deals->deleteDeal($ownerB, (int) $d1['id'], $ownerB, 'owner') === null, 'tenant B cannot delete tenant A deal');

    // --- Tasks behavioral tests ---
    $tOverdue = $tasks->createTask($ownerA, $ownerA, 'owner', [
        'title' => 'Call Rohan back',
        'deal_id' => $d1['id'],
        'contact_phone' => '919876543210',
        'due_date' => '2026-12-20',
        'priority' => 'high',
        'assignee_user_id' => $agent1,
    ], $today);
    t3_assert($tOverdue['is_overdue'] === true && $tOverdue['deal_title'] === 'Acme Annual Plan', 'overdue task flagged and linked deal title joined');

    $tToday = $tasks->createTask($ownerA, $agent1, 'agent', [
        'title' => 'Send invoice PDF',
        'due_date' => $today,
        'priority' => 'normal',
        'assignee_user_id' => $agent2,
    ], $today);
    t3_assert($tToday['is_overdue'] === false && $tToday['assignee_user_id'] === $agent1, 'agent task forced self-assignee and due today not overdue');

    $tOther = $tasks->createTask($ownerA, $supA, 'supervisor', [
        'title' => 'Prepare export docs',
        'deal_id' => $d2['id'],
        'due_date' => '2026-12-30',
        'priority' => 'low',
        'assignee_user_id' => $agent2,
    ], $today);

    // Agent cannot link task to another agent's inaccessible deal
    t3_throws(
        static fn () => $tasks->createTask($ownerA, $agent1, 'agent', [
            'title' => 'Sneaky link',
            'deal_id' => $d2['id'],
        ], $today),
        InvalidArgumentException::class,
        'agent cannot link task to inaccessible deal'
    );

    // Cross-tenant deal link rejected
    t3_throws(
        static fn () => $tasks->createTask($ownerA, $ownerA, 'owner', [
            'title' => 'Cross tenant link',
            'deal_id' => $dB['id'],
        ], $today),
        InvalidArgumentException::class,
        'tenant A cannot link task to tenant B deal'
    );

    // Agent scoping on tasks
    t3_assert(count($tasks->listTasks($ownerA, $agent1, 'agent', [], $today)) === 2, 'agent1 sees only own 2 tasks');
    t3_assert($tasks->getTask($ownerA, (int) $tOther['id'], $agent1, 'agent', $today) === null, 'agent1 cannot view agent2 task');
    t3_assert($tasks->setStatus($ownerA, (int) $tOther['id'], 'done', $agent1, 'agent', $today) === null, 'agent1 cannot complete agent2 task');

    // Overdue filter + sort order (overdue open first)
    $overdueList = $tasks->listTasks($ownerA, $ownerA, 'owner', ['status' => 'overdue'], $today);
    t3_assert(count($overdueList) === 1 && (int) $overdueList[0]['id'] === (int) $tOverdue['id'], 'overdue filter returns only overdue open tasks');

    $allSorted = $tasks->listTasks($ownerA, $ownerA, 'owner', [], $today);
    t3_assert((int) $allSorted[0]['id'] === (int) $tOverdue['id'], 'overdue task sorted first');

    // Complete task clears overdue and sets completed_at; reopen clears completed_at
    $tDone = $tasks->setStatus($ownerA, (int) $tOverdue['id'], 'done', $agent1, 'agent', $today);
    t3_assert($tDone !== null && $tDone['status'] === 'done' && $tDone['is_overdue'] === false && !empty($tDone['completed_at']), 'completing task sets completed_at and clears overdue');

    $statsAfterDone = $tasks->stats($ownerA, $ownerA, 'owner', $today);
    t3_assert($statsAfterDone['total'] === 3 && $statsAfterDone['open'] === 2 && $statsAfterDone['done'] === 1 && $statsAfterDone['overdue'] === 0 && $statsAfterDone['due_today'] === 1, 'task stats accurate after completion');

    $tReopen = $tasks->setStatus($ownerA, (int) $tOverdue['id'], 'open', $agent1, 'agent', $today);
    t3_assert($tReopen !== null && $tReopen['status'] === 'open' && $tReopen['is_overdue'] === true && $tReopen['completed_at'] === null, 'reopening past-due task clears completed_at and restores overdue');

    // Tenant B isolation on tasks
    t3_assert(count($tasks->listTasks($ownerB, $ownerB, 'owner', [], $today)) === 0, 'tenant B sees no tenant A tasks');
    t3_assert($tasks->deleteTask($ownerB, (int) $tOverdue['id'], $ownerB, 'owner') === null, 'tenant B cannot delete tenant A task');

    // Deleting a deal preserves linked task with deal_id = NULL (ON DELETE SET NULL)
    $deletedDeal = $deals->deleteDeal($ownerA, (int) $d1['id'], $ownerA, 'owner');
    t3_assert($deletedDeal !== null, 'owner deletes deal d1');
    $taskAfterDealDelete = $tasks->getTask($ownerA, (int) $tOverdue['id'], $ownerA, 'owner', $today);
    t3_assert($taskAfterDealDelete !== null && $taskAfterDealDelete['deal_id'] === null && $taskAfterDealDelete['deal_title'] === null, 'deleting deal nulls task deal_id without deleting task');

    // Delete task
    t3_assert($tasks->deleteTask($ownerA, (int) $tToday['id'], $agent1, 'agent') !== null, 'agent deletes own task');
    t3_assert($tasks->getTask($ownerA, (int) $tToday['id'], $ownerA, 'owner', $today) === null, 'deleted task no longer retrievable');

    // --- Pagination, limit caps, SQL aggregates & optionsForSelect ---
    $ownerC = $mkUser('Frank Scale', 'frank@c.test');
    $dealInsert = $pdo->prepare(
        'INSERT INTO crm_deals (user_id, title, value, currency, stage, assignee_user_id, created_by, expected_close_date)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    for ($i = 1; $i <= 205; $i++) {
        $stage = ($i % 5 === 0) ? 'won' : (($i % 5 === 1) ? 'lost' : 'proposal');
        $cur = ($i % 2 === 0) ? 'USD' : 'INR';
        $dealInsert->execute([$ownerC, "Bulk Deal {$i}", 100.0, $cur, $stage, $ownerC, $ownerC, '2027-02-01']);
    }

    t3_assert(CrmDealsRepository::DEFAULT_LIST_LIMIT === 200 && CrmDealsRepository::MAX_LIST_LIMIT === 500, 'deals list limit constants 200/500');
    t3_assert(count($deals->listDeals($ownerC, $ownerC, 'owner')) === 200, 'listDeals defaults to 200 limit');
    t3_assert(count($deals->listDeals($ownerC, $ownerC, 'owner', [], 9999, -10)) === 205, 'listDeals caps limit at max 500 and clamps negative offset');
    t3_assert(count($deals->listDeals($ownerC, $ownerC, 'owner', ['limit' => 5, 'offset' => 2])) === 5, 'listDeals supports limit+offset via filters');
    t3_assert(count($deals->listDeals($ownerC, $ownerC, 'owner', [], 0, 0)) === 200, 'listDeals falls back to default limit when 0 passed');

    $p200 = $deals->pipeline($ownerC, $ownerC, 'owner', [], 10, 0);
    $loadedDeals = 0;
    foreach ($p200['stages'] as $col) {
        $loadedDeals += count($col['deals']);
    }
    t3_assert($loadedDeals === 10, 'pipeline caps returned deal cards to requested limit');
    t3_assert($p200['summary']['total_deals'] === 205 && $p200['summary']['won_deals'] === 41 && $p200['summary']['lost_deals'] === 41 && $p200['summary']['open_deals'] === 123, 'pipeline SQL aggregate counts all 205 deals accurately despite limit=10');
    t3_assert(($p200['summary']['totals_by_currency']['INR'] ?? 0.0) === 10300.0 && ($p200['summary']['totals_by_currency']['USD'] ?? 0.0) === 10200.0, 'pipeline SQL aggregate currency sums accurate across all 205 deals');
    $emptyPipe = $deals->pipeline($ownerC, $ownerC, 'invalid');
    t3_assert(count($emptyPipe['stages']) === 5 && $emptyPipe['summary']['total_deals'] === 0, 'pipeline fail-closed returns 5 empty stages on invalid role');

    $opts = $deals->optionsForSelect($ownerC, $ownerC, 'owner', 3);
    t3_assert(count($opts) === 3, 'optionsForSelect respects limit');
    t3_assert(array_keys($opts[0]) === ['id', 'title', 'stage'], 'optionsForSelect returns only id, title, stage');
    t3_assert(count($deals->optionsForSelect($ownerC, $ownerC, 'owner')) === 200, 'optionsForSelect applies default 200 limit');

    // Verify 500 hard cap with 505 tasks
    $taskInsert = $pdo->prepare(
        'INSERT INTO crm_tasks (user_id, title, due_date, priority, status, assignee_user_id, created_by)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    for ($i = 1; $i <= 505; $i++) {
        $status = ($i <= 10) ? 'done' : 'open';
        $due = ($i >= 11 && $i <= 20) ? '2026-12-01' : (($i >= 21 && $i <= 25) ? $today : '2027-01-10');
        $prio = ($i % 10 === 0) ? 'high' : 'normal';
        $taskInsert->execute([$ownerC, "Bulk Task {$i}", $due, $prio, $status, $ownerC, $ownerC]);
    }

    t3_assert(CrmTasksRepository::DEFAULT_LIST_LIMIT === 200 && CrmTasksRepository::MAX_LIST_LIMIT === 500, 'tasks list limit constants 200/500');
    t3_assert(count($tasks->listTasks($ownerC, $ownerC, 'owner', [], $today)) === 200, 'listTasks defaults to 200 limit');
    t3_assert(count($tasks->listTasks($ownerC, $ownerC, 'owner', [], $today, 9999, -5)) === 500, 'listTasks hard-caps limit at 500 and clamps negative offset');
    t3_assert(count($tasks->listTasks($ownerC, $ownerC, 'owner', ['limit' => 7, 'offset' => 500], $today)) === 5, 'listTasks offset=500 returns remaining 5 of 505 rows');

    $bulkStats = $tasks->stats($ownerC, $ownerC, 'owner', $today);
    t3_assert(
        $bulkStats['total'] === 505
        && $bulkStats['done'] === 10
        && $bulkStats['open'] === 495
        && $bulkStats['overdue'] === 10
        && $bulkStats['due_today'] === 5
        && $bulkStats['high_open'] === 49,
        'tasks SQL aggregate stats accurate across all 505 rows (beyond list cap)'
    );
    $emptyStats = $tasks->stats($ownerC, $ownerC, 'invalid', $today);
    t3_assert($emptyStats['total'] === 0 && $emptyStats['open'] === 0, 'tasks stats fail-closed on invalid role');
}

// --- 4. Migration 064 & UI contract checks ---
$mig064 = $read('migrations/064_crm_sales.sql');
t3_assert(str_contains($mig064, 'CREATE TABLE IF NOT EXISTS `crm_deals`'), 'migration 064 creates crm_deals');
t3_assert(str_contains($mig064, 'CREATE TABLE IF NOT EXISTS `crm_tasks`'), 'migration 064 creates crm_tasks');
t3_assert(str_contains($mig064, "`currency` CHAR(3) NOT NULL DEFAULT 'INR'"), 'migration 064 defaults currency to INR');
t3_assert(str_contains($mig064, "`priority` ENUM('low','normal','high') NOT NULL DEFAULT 'normal'"), 'migration 064 priority enum');
t3_assert(str_contains($mig064, "`status` ENUM('open','done') NOT NULL DEFAULT 'open'"), 'migration 064 status enum');
t3_assert(str_contains($mig064, 'ON DELETE CASCADE'), 'migration 064 tenant FK cascade');
t3_assert(str_contains($mig064, 'ON DELETE SET NULL'), 'migration 064 task->deal FK set null');

$dealsView = $read('src/pages/dashboard/crm-deals.php');
foreach (['crm-deals-list', 'crm-deals-create', 'crm-deals-update', 'crm-deals-stage', 'crm-deals-delete'] as $r) {
    t3_assert(str_contains($dealsView, "page={$r}"), "deals view references route {$r}");
}
t3_assert(str_contains($dealsView, 'teardownCrmDeals') && str_contains($dealsView, 'registerCleanup(teardownCrmDeals)'), 'deals view cleans up nav-shell listeners');
t3_assert(str_contains($dealsView, 'textContent') && str_contains($dealsView, 'replaceChildren'), 'deals view JS rendering is XSS-safe');
t3_assert(str_contains($dealsView, '<noscript>') && str_contains($dealsView, 'X-Requested-With'), 'deals view supports AJAX + non-JS fallback');
t3_assert(str_contains($dealsView, 'name="contact_phone"') && str_contains($dealsView, "params.set('contact_phone'"), 'deals view preserves contact_phone filter on AJAX refresh');
t3_assert(str_contains($dealsView, 'withFilterQuery(target.action)'), 'deals view appends current filter query to POST action URL');

$tasksView = $read('src/pages/dashboard/crm-tasks.php');
foreach (['crm-tasks-list', 'crm-tasks-create', 'crm-tasks-update', 'crm-tasks-status', 'crm-tasks-delete'] as $r) {
    t3_assert(str_contains($tasksView, "page={$r}"), "tasks view references route {$r}");
}
t3_assert(str_contains($tasksView, 'teardownCrmTasks') && str_contains($tasksView, 'registerCleanup(teardownCrmTasks)'), 'tasks view cleans up nav-shell listeners');
t3_assert(str_contains($tasksView, 'textContent') && str_contains($tasksView, 'replaceChildren'), 'tasks view JS rendering is XSS-safe');
t3_assert(str_contains($tasksView, 'Overdue') && str_contains($tasksView, 'X-Requested-With'), 'tasks view highlights overdue and uses AJAX');
t3_assert(str_contains($tasksView, 'name="contact_phone"') && str_contains($tasksView, "'contact_phone'"), 'tasks view preserves contact_phone filter on AJAX refresh');
t3_assert(str_contains($tasksView, 'withFilterQuery(target.action)'), 'tasks view appends current filter query to POST action URL');

// Verify SQL aggregates and column scoping in repositories
$dealsRepoSrc = $read('src/crm/CrmDealsRepository.php');
t3_assert(str_contains($dealsRepoSrc, 'GROUP BY d.stage, d.currency') && str_contains($dealsRepoSrc, 'COUNT(*) AS deal_count'), 'deals pipeline uses SQL COUNT/SUM aggregate');
t3_assert(str_contains($dealsRepoSrc, 'SELECT d.id, d.title, d.stage'), 'deals optionsForSelect selects only id/title/stage');
$tasksRepoSrc = $read('src/crm/CrmTasksRepository.php');
t3_assert(str_contains($tasksRepoSrc, 'COUNT(*) AS total') && str_contains($tasksRepoSrc, 'overdue_count'), 'tasks stats uses SQL COUNT/SUM aggregate');
t3_assert(trait_exists('CrmSalesRepositoryTrait'), 'shared CrmSalesRepositoryTrait loaded');

echo "CRM Phase 3 step 1 (Deals + Tasks) offline contract OK\n";
