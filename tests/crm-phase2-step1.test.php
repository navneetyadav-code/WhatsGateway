<?php
declare(strict_types=1);
/**
 * CRM Phase 2 step 1 offline contract & unit tests:
 * - Migration 061 + schema.sql sync (crm_status, crm_status_changed_at, crm_conversation_history)
 * - Status / filter normalizers and history formatters
 * - Tenant isolation, 1:1 customer guard, CSRF, AJAX + non-JS fallback
 * - Auto-reopen on inbound without read receipts
 */
function p2_assert(bool $c, string $m): void {
    if (!$c) {
        fwrite(STDERR, "FAIL: {$m}\n");
        exit(1);
    }
    echo "PASS: {$m}\n";
}

$root = dirname(__DIR__);
$read = static fn (string $p): string => (string) file_get_contents($root . '/' . $p);

require_once $root . '/src/crm/CrmFormat.php';
require_once $root . '/src/crm/CrmRepository.php';

// Pure status & filter normalization
p2_assert(CrmRepository::normalizeStatus('open') === 'open', 'normalizeStatus open');
p2_assert(CrmRepository::normalizeStatus('  PENDING ') === 'pending', 'normalizeStatus pending case/trim');
p2_assert(CrmRepository::normalizeStatus('Resolved') === 'resolved', 'normalizeStatus resolved');
p2_assert(CrmRepository::normalizeStatus('closed') === null, 'normalizeStatus rejects closed');
p2_assert(CrmRepository::normalizeStatus('') === null, 'normalizeStatus rejects empty');

p2_assert(CrmRepository::normalizeStatusFilter('open') === 'open', 'statusFilter open');
p2_assert(CrmRepository::normalizeStatusFilter('pending') === 'pending', 'statusFilter pending');
p2_assert(CrmRepository::normalizeStatusFilter('resolved') === 'resolved', 'statusFilter resolved');
p2_assert(CrmRepository::normalizeStatusFilter('bogus') === 'all', 'statusFilter invalid defaults all');

p2_assert(CrmRepository::normalizeAssignmentFilter('unassigned') === 'unassigned', 'assignFilter unassigned');
p2_assert(CrmRepository::normalizeAssignmentFilter('assigned') === 'assigned', 'assignFilter assigned');
p2_assert(CrmRepository::normalizeAssignmentFilter('all') === 'all', 'assignFilter all');
p2_assert(CrmRepository::normalizeAssignmentFilter('other') === 'all', 'assignFilter invalid defaults all');

// Format helpers
p2_assert(CrmFormat::normalizeStatus('pending') === 'pending', 'format normalizeStatus pending');
p2_assert(CrmFormat::normalizeStatus('invalid') === 'open', 'format normalizeStatus fallback open');
p2_assert(CrmFormat::statusLabel('open') === 'Open' && CrmFormat::statusLabel('pending') === 'Pending' && CrmFormat::statusLabel('resolved') === 'Resolved', 'status labels');
p2_assert(CrmFormat::statusClass('pending') === 'crm-status-pending', 'status CSS class');
p2_assert(CrmFormat::historySummary(['event_type' => 'status', 'from_value' => 'resolved', 'to_value' => 'open', 'actor_type' => 'inbound'], 1) === 'Auto-reopened: Resolved → Open (inbound)', 'auto-reopen summary');
p2_assert(CrmFormat::historySummary(['event_type' => 'status', 'from_value' => 'open', 'to_value' => 'pending', 'actor_type' => 'user'], 1) === 'Status: Open → Pending', 'status change summary');
p2_assert(CrmFormat::historySummary(['event_type' => 'assignment', 'from_value' => null, 'to_value' => '5', 'actor_type' => 'user'], 5) === 'Assigned: Unassigned → You', 'assign to self summary');
p2_assert(CrmFormat::historySummary(['event_type' => 'assignment', 'from_value' => '5', 'to_value' => null, 'actor_type' => 'user'], 5) === 'Assigned: You → Unassigned', 'unassign summary');
p2_assert(CrmFormat::historyActorLabel(['actor_type' => 'inbound'], 5) === 'Customer inbound', 'inbound actor label');
p2_assert(CrmFormat::historyActorLabel(['actor_type' => 'user', 'actor_user_id' => 5], 5) === 'You', 'user self actor label');
p2_assert(CrmFormat::historyActorLabel(['actor_type' => 'system'], 5) === 'System', 'system actor label');

// Migration 061 + schema.sql
$mig061 = $read('migrations/061_crm_phase2_status_history.sql');
p2_assert(str_contains($mig061, "`crm_status` ENUM('open','pending','resolved') NOT NULL DEFAULT 'open'"), 'migration 061 crm_status enum default open');
p2_assert(str_contains($mig061, '`crm_status_changed_at` DATETIME DEFAULT NULL'), 'migration 061 crm_status_changed_at');
p2_assert(str_contains($mig061, 'idx_chat_conv_crm_status'), 'migration 061 status index');
p2_assert(str_contains($mig061, 'CREATE TABLE IF NOT EXISTS `crm_conversation_history`'), 'migration 061 history table');
p2_assert(str_contains($mig061, "ENUM('status','assignment')"), 'migration 061 history event_type enum');
p2_assert(str_contains($mig061, "ENUM('user','system','inbound')"), 'migration 061 history actor_type enum');
p2_assert(str_contains($mig061, 'ON DELETE CASCADE'), 'migration 061 cascade deletes');
p2_assert(!str_contains($mig061, 'MODIFY COLUMN `status`'), 'migration 061 leaves chat_conversations.status untouched');

$schema = $read('schema.sql');
p2_assert(str_contains($schema, "`crm_status` enum('open','pending','resolved') NOT NULL DEFAULT 'open'"), 'schema.sql synced crm_status');
p2_assert(str_contains($schema, 'idx_chat_conv_crm_status'), 'schema.sql synced status index');
p2_assert(str_contains($schema, 'CREATE TABLE IF NOT EXISTS `crm_conversation_history`'), 'schema.sql synced history table');

// Repository tenant isolation & history wiring
$repo = $read('src/crm/CrmRepository.php');
p2_assert(str_contains($repo, 'c.crm_status = ?'), 'repo filters by crm_status');
p2_assert(str_contains($repo, 'c.crm_assignee_user_id IS NULL'), 'repo filters unassigned');
p2_assert(str_contains($repo, 'function setStatus(') && str_contains($repo, 'function historyForConversation('), 'repo setStatus and historyForConversation methods');
p2_assert(str_contains($repo, 'FROM crm_conversation_history') && str_contains($repo, 'WHERE user_id = ? AND conversation_id = ?'), 'history query tenant-scoped');
p2_assert(str_contains($repo, '$this->conversation($userId, $conversationId)'), 'assign and setStatus guard tenant + 1:1 customer');
p2_assert(str_contains($repo, 'recordHistory('), 'assign and setStatus write history entries');
p2_assert(!str_contains($repo, 'readMessages') && !str_contains($repo, '/read'), 'repo never triggers read receipts');

// Routes: crm-status, s/a filters, AJAX + non-JS redirect, CSRF
$index = $read('public/index.php');
p2_assert(str_contains($index, "'crm-status'"), 'index.php routes crm-status');
p2_assert(str_contains($index, 'normalizeStatusFilter') && str_contains($index, 'normalizeAssignmentFilter'), 'index.php normalizes s/a filters');
p2_assert(str_contains($index, "action' => 'crm-status'") && str_contains($index, "'history' => \$history"), 'index.php returns AJAX status and history JSON');
p2_assert(str_contains($index, "flash('success', 'Status updated to '"), 'index.php non-JS flash fallback for status');
p2_assert(str_contains($index, 'verify_csrf();'), 'index.php keeps CSRF verification');

// Data loader
$data = $read('src/data/dashboard/crm.data.php');
p2_assert(str_contains($data, '$crmStatusFilter') && str_contains($data, '$crmAssignFilter') && str_contains($data, '$crmHistory'), 'crm.data loads filters and history');
p2_assert(!str_contains($data, '/read') && str_contains($data, 'does NOT'), 'crm.data keeps local-only mark read');

// View: filters, AJAX change, history panel, non-JS fallback, XSS safety
$view = $read('src/pages/dashboard/crm.php');
p2_assert(str_contains($view, 'aria-label="Filter by status"') && str_contains($view, 'Open') && str_contains($view, 'Pending') && str_contains($view, 'Resolved'), 'view has status filter pills');
p2_assert(str_contains($view, 'aria-label="Filter by assignment"') && str_contains($view, 'Unassigned') && str_contains($view, 'Assigned to me'), 'view has assignment filter pills');
p2_assert(str_contains($view, 'id="crmStatusForm"') && str_contains($view, 'id="crmStatusSelect"') && str_contains($view, 'data-crm-action="status"'), 'view has status change form');
p2_assert(str_contains($view, 'page=crm-status') && str_contains($view, '<button type="submit"'), 'view has non-JS POST fallback button for status');
p2_assert(str_contains($view, 'id="crmHistoryDetails"') && str_contains($view, 'id="crmHistoryList"'), 'view has history panel');
p2_assert(str_contains($view, 'onCrmFilterClick') && str_contains($view, 'onCrmStatusChange'), 'view has no-reload AJAX handlers');
p2_assert(str_contains($view, "removeEventListener('change',onCrmStatusChange)") && str_contains($view, "removeEventListener('click',onCrmFilterClick)"), 'view cleans up listeners on nav-shell teardown');
p2_assert(str_contains($view, 'renderHistory') && str_contains($view, 'textContent'), 'history JS rendering uses textContent (XSS-safe)');

// Worker auto-reopen
$worker = $read('worker/chat-session-manager.mjs');
p2_assert(str_contains($worker, "crm_status = 'open'") && str_contains($worker, 'crm_status_changed_at'), 'worker auto-reopens crm_status on inbound');
p2_assert(str_contains($worker, 'crm_conversation_history') && str_contains($worker, "'inbound'"), 'worker logs auto-reopen history with actor_type inbound');
p2_assert(str_contains($worker, 'WHERE id = ? AND user_id = ?'), 'worker updates scoped by id and user_id');
p2_assert(!str_contains($worker, 'readMessages'), 'worker session manager never sends read receipts');

echo "CRM Phase 2 step 1 offline contract OK\n";
