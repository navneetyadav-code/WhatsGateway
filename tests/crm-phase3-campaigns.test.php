<?php

declare(strict_types=1);

/**
 * CRM Phase 3 step 2 (campaigns) offline tests: opt-out + suppression
 * exclusion, dedupe, state machine, rate limit, idempotent dispatch
 * with a stubbed queue enqueue, dispatch-time opt-out re-check,
 * pause/cancel, scheduling, role fail-closed, migration 065 contract.
 * No live send: enqueue is injected.
 */
function cmp_assert(bool $c, string $m): void
{
    if (!$c) {
        fwrite(STDERR, "FAIL: {$m}\n");
        exit(1);
    }
    echo "PASS: {$m}\n";
}

function cmp_throws(callable $fn, string $msg): void
{
    try {
        $fn();
    } catch (InvalidArgumentException) {
        echo "PASS: {$msg}\n";
        return;
    }
    cmp_assert(false, $msg . ' (did not throw)');
}

$root = dirname(__DIR__);
$read = static fn (string $p): string => (string) file_get_contents($root . '/' . $p);

require_once $root . '/src/crm/CrmCampaignsRepository.php';

// Normalizers / roles
cmp_assert(CrmCampaignsRepository::canManage('owner') && CrmCampaignsRepository::canManage('supervisor'), 'owner/supervisor manage campaigns');
cmp_assert(!CrmCampaignsRepository::canManage('agent'), 'agent cannot manage campaigns');
cmp_assert(CrmCampaignsRepository::canView('agent'), 'agent view-only');
cmp_assert(!CrmCampaignsRepository::canView('') && !CrmCampaignsRepository::canView('superadmin'), 'unknown role fail-closed');
cmp_assert(CrmCampaignsRepository::clampRate(0) === 10, 'rate default 10');
cmp_assert(CrmCampaignsRepository::clampRate(999) === 20, 'rate hard cap 20');
cmp_assert(CrmCampaignsRepository::phoneKey('+91 98765 43210') === CrmCampaignsRepository::phoneKey('9876543210'), 'phone key dedupes country-code variants');
cmp_assert(CrmCampaignsRepository::normalizeAudienceType('bogus') === null, 'invalid audience rejected');

// Migration contract
$migration = $read('migrations/065_crm_campaigns.sql');
cmp_assert(str_contains($migration, 'CREATE TABLE IF NOT EXISTS `crm_campaigns`'), 'migration creates crm_campaigns');
cmp_assert(str_contains($migration, 'CREATE TABLE IF NOT EXISTS `crm_campaign_recipients`'), 'migration creates crm_campaign_recipients');
cmp_assert(!preg_match('/CREATE TABLE IF NOT EXISTS `campaigns`/', $migration), 'never plain campaigns table');
cmp_assert(str_contains($migration, 'UNIQUE KEY `uq_crm_campaign_recipient_phone` (`campaign_id`, `normalized_phone`)'), 'unique recipient per campaign+phone');
foreach (['fk_crm_campaigns_tag', 'fk_crm_campaign_recipients_contact'] as $fk) {
    cmp_assert(str_contains($migration, "KEY `{$fk}`"), "explicit leftmost KEY for {$fk} (schema-sync)");
}
foreach (['draft', 'scheduled', 'sending', 'paused', 'completed', 'cancelled'] as $status) {
    cmp_assert(str_contains($migration, "'{$status}'"), "campaign status {$status} in migration");
}

// Static UI wiring
$view = $read('src/pages/dashboard/crm-campaigns.php');
foreach (['crm-campaigns-create', 'crm-campaigns-preview', 'crm-campaigns-start', 'crm-campaigns-pause', 'crm-campaigns-cancel', 'crm-campaigns-delete', 'crm-campaigns-dispatch', 'crm-campaigns-list'] as $route) {
    cmp_assert(str_contains($view, $route), "view wires {$route}");
}
cmp_assert(str_contains($view, 'registerCleanup'), 'view registers nav-shell cleanup');
cmp_assert(!str_contains($view, 'window.confirm('), 'no window.confirm dialogs');
cmp_assert(str_contains($view, 'textContent'), 'view renders via textContent (XSS-safe)');
$repoSrc = $read('src/crm/CrmCampaignsRepository.php');
cmp_assert(str_contains($repoSrc, 'enqueue_message('), 'dispatch reuses existing enqueue_message queue');
cmp_assert(str_contains($repoSrc, 'opt_in'), 'opt-in enforced in repository');

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "SKIP: sqlite driver unavailable, DB contract tests skipped\n";
    exit(0);
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec("
    CREATE TABLE users (id INTEGER PRIMARY KEY);
    CREATE TABLE contacts (
        id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, name TEXT NOT NULL,
        phone TEXT NOT NULL, normalized_phone TEXT DEFAULT NULL, opt_in INTEGER NOT NULL DEFAULT 1
    );
    CREATE TABLE recipient_suppressions (
        id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, phone TEXT NOT NULL,
        normalized_phone TEXT NOT NULL, reason TEXT DEFAULT 'opt_out', source TEXT DEFAULT 'keyword'
    );
    CREATE TABLE crm_tags (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, name TEXT NOT NULL, color TEXT DEFAULT 'slate');
    CREATE TABLE crm_contact_tags (user_id INTEGER NOT NULL, phone TEXT NOT NULL, tag_id INTEGER NOT NULL, PRIMARY KEY (user_id, phone, tag_id));
    CREATE TABLE crm_campaigns (
        id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, name TEXT NOT NULL,
        message_body TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'draft',
        audience_type TEXT NOT NULL DEFAULT 'all_opted_in', tag_id INTEGER DEFAULT NULL,
        audience_contact_ids TEXT DEFAULT NULL, scheduled_at TEXT DEFAULT NULL,
        rate_per_minute INTEGER NOT NULL DEFAULT 10, total_recipients INTEGER NOT NULL DEFAULT 0,
        skipped_optout_count INTEGER NOT NULL DEFAULT 0, skipped_duplicate_count INTEGER NOT NULL DEFAULT 0,
        created_by INTEGER DEFAULT NULL, started_at TEXT DEFAULT NULL, completed_at TEXT DEFAULT NULL,
        created_at TEXT DEFAULT (datetime('now')), updated_at TEXT DEFAULT (datetime('now'))
    );
    CREATE TABLE crm_campaign_recipients (
        id INTEGER PRIMARY KEY AUTOINCREMENT, campaign_id INTEGER NOT NULL, user_id INTEGER NOT NULL,
        contact_id INTEGER DEFAULT NULL, phone TEXT NOT NULL, normalized_phone TEXT NOT NULL,
        contact_name TEXT DEFAULT NULL, status TEXT NOT NULL DEFAULT 'pending',
        queue_id INTEGER DEFAULT NULL, attempts INTEGER NOT NULL DEFAULT 0,
        error_message TEXT DEFAULT NULL, queued_at TEXT DEFAULT NULL, sent_at TEXT DEFAULT NULL,
        created_at TEXT DEFAULT (datetime('now')), updated_at TEXT DEFAULT (datetime('now')),
        UNIQUE(campaign_id, normalized_phone)
    );
    CREATE TABLE message_queue (
        id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, recipient TEXT NOT NULL,
        body TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'queued', error_message TEXT DEFAULT NULL,
        idempotency_key TEXT DEFAULT NULL, UNIQUE(user_id, idempotency_key)
    );
");

$tenant = 1;
$otherTenant = 2;
$pdo->exec("INSERT INTO users (id) VALUES (1), (2), (3)");
$addContact = $pdo->prepare('INSERT INTO contacts (user_id, name, phone, normalized_phone, opt_in) VALUES (?, ?, ?, ?, ?)');
$addContact->execute([$tenant, 'Asha', '+919876543210', '919876543210', 1]);   // 1 eligible
$addContact->execute([$tenant, 'Asha Dup', '9876543210', '9876543210', 1]);    // 2 duplicate of 1
$addContact->execute([$tenant, 'Opted Out', '+919876543211', '919876543211', 0]); // 3 opt-out
$addContact->execute([$tenant, 'Suppressed', '+919876543212', '919876543212', 1]); // 4 suppressed
$addContact->execute([$tenant, 'Bala', '+919876543213', '919876543213', 1]);   // 5 eligible
$addContact->execute([$tenant, 'Chitra', '+919876543214', '919876543214', 1]); // 6 eligible
$addContact->execute([$otherTenant, 'Other Tenant', '+919876543215', '919876543215', 1]); // 7
$pdo->prepare('INSERT INTO recipient_suppressions (user_id, phone, normalized_phone) VALUES (?, ?, ?)')
    ->execute([$tenant, '+919876543212', '919876543212']);
$pdo->prepare('INSERT INTO crm_tags (id, user_id, name) VALUES (10, ?, ?)')->execute([$tenant, 'VIP']);
$tagPhone = $pdo->prepare('INSERT INTO crm_contact_tags (user_id, phone, tag_id) VALUES (?, ?, 10)');
$tagPhone->execute([$tenant, '+919876543210']); // Asha
$tagPhone->execute([$tenant, '+919876543211']); // opted out, tagged

// Stub queue: records calls, honours idempotency key like enqueue_message.
$queueCalls = [];
$failNextEnqueue = false;
$enqueueStub = static function (int $uid, string $phone, string $body, array $payload, string $key) use ($pdo, &$queueCalls, &$failNextEnqueue): int {
    if ($failNextEnqueue) {
        $failNextEnqueue = false;
        throw new RuntimeException('queue unavailable (stub)');
    }
    $stmt = $pdo->prepare('SELECT id FROM message_queue WHERE user_id = ? AND idempotency_key = ? LIMIT 1');
    $stmt->execute([$uid, $key]);
    $existing = $stmt->fetchColumn();
    if ($existing !== false) {
        return (int) $existing; // replay, no second send
    }
    $pdo->prepare('INSERT INTO message_queue (user_id, recipient, body, idempotency_key) VALUES (?, ?, ?, ?)')
        ->execute([$uid, $phone, $body, $key]);
    $queueCalls[] = ['phone' => $phone, 'body' => $body, 'payload' => $payload, 'key' => $key];
    return (int) $pdo->lastInsertId();
};
$repo = new CrmCampaignsRepository($pdo, $enqueueStub);
$now = new DateTimeImmutable('2026-12-26 12:00:00');

// Audience resolution: opt-out + suppression + dedupe
$preview = $repo->resolveAudience($tenant, 'owner', 'all_opted_in');
cmp_assert($preview['eligible'] === 3, 'preview eligible = 3 opted-in unique');
cmp_assert($preview['skipped_optout'] === 2, 'preview skipped opt-out/suppressed = 2');
cmp_assert($preview['skipped_duplicate'] === 1, 'preview skipped duplicate = 1');
$tagPreview = $repo->resolveAudience($tenant, 'supervisor', 'tag', 10);
cmp_assert($tagPreview['eligible'] === 1 && $tagPreview['skipped_optout'] === 1, 'tag audience excludes opted-out tagged contact');
$selectedPreview = $repo->resolveAudience($tenant, 'agent', 'selected', null, [1, 3, 7]);
cmp_assert($selectedPreview['eligible'] === 1 && $selectedPreview['skipped_optout'] === 1, 'selected audience tenant-scoped + opt-out excluded');
cmp_throws(static fn () => $repo->resolveAudience($tenant, '', 'all_opted_in'), 'preview unknown role fail-closed');
cmp_throws(static fn () => $repo->resolveAudience($tenant, 'owner', 'tag', 999), 'foreign/missing tag rejected');

// Create + role gating
cmp_throws(static fn () => $repo->createCampaign($tenant, 3, 'agent', ['name' => 'X', 'message_body' => 'Hi']), 'agent cannot create campaign');
cmp_throws(static fn () => $repo->createCampaign($tenant, 1, '', ['name' => 'X', 'message_body' => 'Hi']), 'unknown role cannot create campaign');
cmp_throws(static fn () => $repo->createCampaign($tenant, 1, 'owner', ['name' => '', 'message_body' => 'Hi']), 'empty name rejected');
cmp_throws(static fn () => $repo->createCampaign($tenant, 1, 'owner', ['name' => 'X', 'message_body' => '']), 'empty message rejected');
cmp_throws(static fn () => $repo->createCampaign($tenant, 1, 'owner', [
    'name' => 'X', 'message_body' => 'Hi', 'scheduled_at' => '2026-12-26T11:00',
], $now), 'past schedule rejected');

$campaign = $repo->createCampaign($tenant, 1, 'owner', [
    'name' => 'Festival offer', 'message_body' => 'Hi {name}, offer for {phone}',
    'audience_type' => 'all_opted_in', 'rate_per_minute' => 2,
], $now);
cmp_assert($campaign['status'] === 'draft', 'campaign created as draft');
cmp_assert($repo->getCampaign($otherTenant, $campaign['id'], 'owner') === null, 'cross-tenant campaign invisible');
cmp_throws(static fn () => $repo->pauseCampaign($tenant, $campaign['id'], 'owner'), 'draft cannot pause (state machine)');
cmp_throws(static fn () => $repo->startCampaign($tenant, $campaign['id'], 'agent', $now), 'agent cannot start campaign');

// Start: snapshot + first rate-limited batch (rate 2/min, 3 eligible)
$started = $repo->startCampaign($tenant, $campaign['id'], 'owner', $now);
cmp_assert($started['status'] === 'sending', 'campaign sending after start');
cmp_assert($started['total_recipients'] === 3, 'snapshot total = 3');
cmp_assert($started['skipped_optout_count'] === 2, 'snapshot skipped opt-out counted');
cmp_assert($started['dispatch']['enqueued'] === 2, 'first batch enqueues rate limit 2');
cmp_assert(count($queueCalls) === 2, 'queue stub received exactly 2');
cmp_assert(str_contains($queueCalls[0]['body'], 'Asha'), '{name} placeholder replaced');
cmp_assert(($queueCalls[0]['payload']['source'] ?? '') === 'crm_campaign', 'payload marks crm_campaign source');

// Rate limit: immediate second dispatch enqueues nothing
$again = $repo->dispatchBatch($tenant, $campaign['id'], null, $now->modify('+10 seconds'));
cmp_assert($again['enqueued'] === 0 && $again['rate_limited'] === true, 'rolling-minute rate limit enforced');
cmp_assert(count($queueCalls) === 2, 'rate-limited dispatch sends nothing extra');

// Idempotent: dispatch after window enqueues only the remaining one;
// re-running never re-sends already-queued recipients.
$later = $repo->dispatchBatch($tenant, $campaign['id'], null, $now->modify('+61 seconds'));
cmp_assert($later['enqueued'] === 1 && $later['remaining'] === 0, 'remaining recipient enqueued after window');
$rerun = $repo->dispatchBatch($tenant, $campaign['id'], null, $now->modify('+130 seconds'));
cmp_assert($rerun['enqueued'] === 0 && count($queueCalls) === 3, 'dispatch re-run never double-sends');
$phones = array_column($queueCalls, 'phone');
cmp_assert(count(array_unique($phones)) === 3, 'each phone queued exactly once');
cmp_assert(!in_array('+919876543211', $phones, true) && !in_array('+919876543212', $phones, true), 'opted-out/suppressed never queued');

// Queue outcomes sync -> completed
$pdo->exec("UPDATE message_queue SET status = 'sent'");
$done = $repo->getCampaign($tenant, $campaign['id'], 'owner');
cmp_assert($done['stats']['sent'] === 3, 'sent stats synced from queue');
cmp_assert($done['status'] === 'completed', 'campaign completes when queue settles');
cmp_throws(static fn () => $repo->startCampaign($tenant, $campaign['id'], 'owner', $now), 'completed cannot restart');
cmp_assert($repo->deleteCampaign($tenant, $campaign['id'], 'owner') === true, 'completed campaign deletable');

// Dispatch-time opt-out re-check + pause/resume + cancel
$c2 = $repo->createCampaign($tenant, 1, 'supervisor', [
    'name' => 'Second', 'message_body' => 'Hello {name}', 'audience_type' => 'selected',
    'contact_ids' => [5, 6], 'rate_per_minute' => 1,
], $now);
$repo->startCampaign($tenant, $c2['id'], 'supervisor', $now); // enqueues Bala (rate 1)
$pdo->exec('UPDATE contacts SET opt_in = 0 WHERE id = 6');      // Chitra opts out after snapshot
$paused = $repo->pauseCampaign($tenant, $c2['id'], 'owner');
cmp_assert($paused['status'] === 'paused', 'campaign paused');
cmp_assert($paused['stats']['pending'] === 2 && $paused['stats']['queued'] === 0, 'pause returns queued recipient to pending');
$queueStatus = $pdo->query("SELECT status FROM message_queue WHERE recipient = '+919876543213' ORDER BY id DESC LIMIT 1")->fetchColumn();
cmp_assert($queueStatus === 'cancelled', 'pause cancels still-queued queue row');
$repo->startCampaign($tenant, $c2['id'], 'owner', $now->modify('+61 seconds')); // resume, rate 1
$afterResume = $repo->dispatchBatch($tenant, $c2['id'], null, $now->modify('+122 seconds'));
cmp_assert($afterResume['skipped_optout'] === 1, 'dispatch re-check skips contact who opted out after snapshot');
$cancelled = $repo->cancelCampaign($tenant, $c2['id'], 'owner');
cmp_assert($cancelled['status'] === 'cancelled', 'campaign cancelled');
cmp_throws(static fn () => $repo->cancelCampaign($tenant, $c2['id'], 'owner'), 'cancelled cannot cancel again');
$pdo->exec('UPDATE contacts SET opt_in = 1 WHERE id = 6');

// Enqueue failure: recipient returns to pending, retry succeeds once
$c3 = $repo->createCampaign($tenant, 1, 'owner', [
    'name' => 'Third', 'message_body' => 'Hi {name}', 'audience_type' => 'selected', 'contact_ids' => [5],
], $now);
$failNextEnqueue = true;
$failedStart = $repo->startCampaign($tenant, $c3['id'], 'owner', $now);
cmp_assert($failedStart['stats']['pending'] === 1, 'enqueue failure returns recipient to pending');
$retry = $repo->dispatchBatch($tenant, $c3['id'], null, $now->modify('+61 seconds'));
cmp_assert($retry['enqueued'] === 1, 'retry after enqueue failure enqueues once');

// Scheduling: future campaign stays scheduled, due dispatch starts it
$c4 = $repo->createCampaign($tenant, 1, 'owner', [
    'name' => 'Scheduled', 'message_body' => 'Hi {name}', 'audience_type' => 'selected',
    'contact_ids' => [6], 'scheduled_at' => '2026-12-26T13:00',
], $now);
cmp_assert($c4['status'] === 'scheduled', 'future campaign scheduled');
$notDue = $repo->dispatchDueCampaigns($tenant, 'owner', $now->modify('+30 minutes'));
cmp_assert($notDue['started'] === 0, 'scheduled campaign not started before due time');
$due = $repo->dispatchDueCampaigns($tenant, 'owner', $now->modify('+61 minutes'));
cmp_assert($due['started'] === 1, 'due scheduled campaign started by dispatch driver');
cmp_assert($repo->getCampaign($tenant, $c4['id'], 'agent')['status'] === 'sending', 'agent can view sending campaign');
cmp_throws(static fn () => $repo->dispatchDueCampaigns($tenant, 'agent', $now), 'agent cannot drive dispatch');
cmp_throws(static fn () => $repo->listCampaigns($tenant, ''), 'list unknown role fail-closed');
cmp_assert(count($repo->listCampaigns($tenant, 'agent')) >= 3, 'agent lists campaigns view-only');

echo "CRM Phase 3 campaigns contract OK\n";
