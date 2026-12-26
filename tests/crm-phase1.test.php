<?php
declare(strict_types=1);
// Contract: CRM Phase 1 is opt-in (Settings toggle, default off), the
// sidebar/routes/APIs are gated per tenant, inbox reuses chat tables,
// replies go through the existing queue, inbound updates unread and
// last_inbound_at, tags/notes are tenant-scoped.
function crm_assert(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: {$m}\n"); exit(1); } echo "PASS: {$m}\n"; }
$root = dirname(__DIR__);
$read = static fn (string $p): string => (string) file_get_contents($root . '/' . $p);

require_once $root . '/src/crm/CrmSettings.php';
require_once $root . '/src/lib/WorkspaceMode.php';
require_once $root . '/src/crm/CrmRepository.php';
crm_assert(CrmSettings::gateAllows(false) === false, 'gate blocks disabled tenant');
crm_assert(CrmSettings::gateAllows(true) === true, 'gate allows enabled tenant');
crm_assert(CrmRepository::normalizeTagName("  Hot   lead  ") === 'Hot lead', 'tag name normalized');
crm_assert(CrmRepository::normalizeTagName('   ') === '', 'blank tag rejected by normalization');

$migration = $read('migrations/059_crm_phase1.sql');
crm_assert(str_contains($migration, '`crm_enabled` TINYINT(1) NOT NULL DEFAULT 0'), 'CRM default off in migration');
crm_assert(str_contains($migration, 'CREATE TABLE IF NOT EXISTS `crm_tags`'), 'crm_tags table');
crm_assert(str_contains($migration, 'CREATE TABLE IF NOT EXISTS `crm_notes`'), 'crm_notes table');
crm_assert(str_contains($migration, '`last_inbound_at`'), 'last_inbound_at column');
crm_assert(str_contains($migration, '`crm_assignee_user_id`'), 'assignment column');

$schema = $read('schema.sql');
crm_assert(str_contains($schema, '`crm_enabled` tinyint(1) NOT NULL DEFAULT 0'), 'schema.sql synced crm_enabled default off');
crm_assert(str_contains($schema, 'CREATE TABLE IF NOT EXISTS `crm_contact_tags`'), 'schema.sql synced crm tables');

$settings = $read('src/pages/dashboard/settings.php');
crm_assert(str_contains($settings, 'value="crm"') && !str_contains($settings, 'Enable CRM'), 'Settings CRM is a mode card, no toggle');
crm_assert(!str_contains($settings, 'Customer Support') && str_contains($settings, 'Option 3: CRM'), 'Settings CRM card replaces Customer Support');

$sidebar = $read('src/pages/components/sidebar.php');
crm_assert(str_contains($sidebar, 'CrmSettings::isEnabled') && str_contains($sidebar, "isCrmMode"), 'sidebar CRM only in CRM mode');

$index = $read('public/index.php');
crm_assert(str_contains($index, "'crm', 'crm-deals', 'crm-tasks', 'crm-campaigns', 'crm-reports']"), 'crm, deals, tasks, campaigns and reports are dashboard pages');
crm_assert(str_contains($index, 'CrmSettings::gateAllows($crmCtx !== null)') && str_contains($index, 'CrmTeamRepository::resolveFromSession('), 'CRM routes gated by toggle');
crm_assert(str_contains($index, "'crm-live'") && str_contains($index, 'CRM is turned off.'), 'CRM poll API blocked when off');
crm_assert(str_contains($index, 'verify_csrf();'), 'CRM POST handlers CSRF protected');

$data = $read('src/data/dashboard/crm.data.php');
crm_assert(str_contains($data, 'CrmSettings::gateAllows'), 'inbox data gated');

$repo = $read('src/crm/CrmRepository.php');
crm_assert(substr_count($repo, 'user_id = ?') >= 10, 'repository queries tenant-scoped');
crm_assert(str_contains($repo, 'FROM chat_conversations'), 'inbox reuses chat_conversations');
crm_assert(str_contains($repo, 'profile_picture_url'), 'inbox shows cached DP');

$service = $read('src/crm/CrmService.php');
crm_assert(str_contains($service, 'enqueue_message('), 'CRM reply uses existing queue');
crm_assert(str_contains($service, "'source' => 'crm'"), 'queue payload marked crm');
crm_assert(str_contains($service, 'bot_paused = 1'), 'human reply pauses bot for conversation');
crm_assert(!str_contains($service, 'Baileys'), 'CRM never talks to Baileys directly');

$worker = $read('worker/chat-session-manager.mjs');
crm_assert(substr_count($worker, 'last_inbound_at') >= 3, 'inbound updates last_inbound_at on create/reopen/open');
crm_assert(str_contains($worker, 'unread_count = unread_count + 1'), 'inbound increments unread');

$view = $read('src/pages/dashboard/crm.php');
crm_assert(str_contains($view, 'CRM Inbox') && str_contains($view, 'crmSearch'), 'inbox view with search');
crm_assert(str_contains($view, 'wg-skeleton') && str_contains($view, 'aria-busy'), 'inbox skeleton loading');
crm_assert(str_contains($view, 'crm-live'), 'inbox polls unread counts');
crm_assert(str_contains($view, '15 MB max'), 'attach shows 15 MB limit');
crm_assert(str_contains($view, 'Opted in') && str_contains($view, 'Tags') && str_contains($view, 'Notes'), 'contact panel opt-in/tags/notes');
crm_assert(str_contains($read('NOTICE.md'), 'epifive/whatsapp-crm'), 'Epifive MIT attribution present');

crm_assert(WorkspaceMode::normalize('crm') === 'crm' && WorkspaceMode::normalize('support') === 'api_only' && WorkspaceMode::normalize('junk') === 'api_only', 'mode normalize crm, legacy support to api');
crm_assert(WorkspaceMode::assistantOn('personal') && !WorkspaceMode::assistantOn('crm') && !WorkspaceMode::assistantOn('api_only'), 'assistant only in personal');
crm_assert(WorkspaceMode::crmOn('crm') && !WorkspaceMode::crmOn('personal') && !WorkspaceMode::crmOn('api_only'), 'crm only in crm mode');
crm_assert(WorkspaceMode::apiOn('personal') && WorkspaceMode::apiOn('crm') && WorkspaceMode::apiOn('api_only'), 'REST API core always on');
$migration060 = $read('migrations/060_workspace_mode_crm.sql');
crm_assert(str_contains($migration060, "enum('personal','crm','api_only')") && str_contains($migration060, "SET `workspace_mode` = 'crm' WHERE `crm_enabled` = 1"), 'migration 060 crm mode + existing crm users');
crm_assert(str_contains($schema, "enum('personal','crm','api_only')"), 'schema enum crm mode');
crm_assert(str_contains($read('worker/inbound-handler.mjs'), "workspaceMode === 'personal'"), 'worker auto-reply gated by workspace mode');
crm_assert(str_contains($read('src/pages/onboarding.php'), 'value="crm"'), 'onboarding CRM card');
echo "CRM Phase 1 offline contract OK\n";
