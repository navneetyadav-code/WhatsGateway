<?php

declare(strict_types=1);

// DB tier (tests/tiers.json): CRM Phase 1 against real MySQL. Proves
// default-off toggle, enable/disable persistence, tenant isolation for
// conversations/tags/notes, search, mark-read, assignment guard and
// send-enqueue through the existing queue.
(function (): void {
    $dbName = (string) (getenv('DB_NAME') ?: '');
    $dbHost = (string) (getenv('DB_HOST') ?: '127.0.0.1');
    if (!str_ends_with($dbName, '_test')
        || (!in_array($dbHost, ['localhost', '127.0.0.1', '::1'], true) && getenv('CI') !== 'true' && getenv('WG_DB_TEST_OVERRIDE') !== '1')) {
        fwrite(STDERR, "Refusing to run DB-tier test without a disposable *_test database.\n");
        exit(2);
    }
})();

require_once dirname(__DIR__) . '/src/bootstrap.php';

function crmdb_assert(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    echo "PASS: {$msg}\n";
}

$pdo = Database::pdo();
$suffix = bin2hex(random_bytes(4));
$mkUser = static function (string $label) use ($pdo, $suffix): int {
    $pdo->prepare('INSERT INTO users (name, email, phone, password_hash) VALUES (?, ?, ?, ?)')
        ->execute([$label, "crm_{$label}_{$suffix}@example.com", '15550001111', password_hash('Secret123!', PASSWORD_BCRYPT)]);
    return (int) $pdo->lastInsertId();
};
$userA = $mkUser('a');
$userB = $mkUser('b');

try {
    crmdb_assert(CrmSettings::isEnabled($pdo, $userA) === false, 'CRM default off for new tenant');
    CrmSettings::setEnabled($pdo, $userA, true);
    crmdb_assert(CrmSettings::isEnabled($pdo, $userA) === true, 'CRM enable persists');
    crmdb_assert(CrmSettings::isEnabled($pdo, $userB) === false, 'other tenant still off');

    $ins = $pdo->prepare(
        'INSERT INTO chat_conversations (user_id, phone, contact_name, last_message, last_message_at, last_inbound_at, unread_count)
         VALUES (?, ?, ?, ?, NOW(), NOW(), ?)'
    );
    $ins->execute([$userA, '15551110001', 'Alice Buyer', 'Price please', 2]);
    $convA = (int) $pdo->lastInsertId();
    $ins->execute([$userA, '15551110002', 'Bob', 'Hello', 0]);
    $ins->execute([$userB, '15552220001', 'Alice Other Tenant', 'Secret', 5]);
    $convB = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO chat_messages (user_id, conversation_id, sender_type, body, status) VALUES (?, ?, 'contact', 'Price please', 'delivered')")
        ->execute([$userA, $convA]);
    $pdo->prepare('INSERT INTO contacts (user_id, name, phone, opt_in) VALUES (?, ?, ?, 1)')
        ->execute([$userA, 'Alice Saved', '15551110001']);

    // Non-customer conversations (group/newsletter/LID) exist in the
    // shared tables for personal mode but must never enter CRM.
    $ins->execute([$userA, '120363301269645058@g.us', 'Family Group', 'group hi', 7]);
    $convGroup = (int) $pdo->lastInsertId();
    $ins->execute([$userA, '120363301269645058', '', 'group bare id', 3]);
    $ins->execute([$userA, '123456789012345@lid', '', 'lid hi', 4]);
    $ins->execute([$userA, '12345678901234', '', 'bare lid hi', 2]);
    $ins->execute([$userA, '120207123456@newsletter', 'Channel', 'news', 5]);
    $ins->execute([$userA, 'status@broadcast', '', 'status', 1]);
    $pdo->prepare('UPDATE chat_conversations SET crm_assignee_user_id = ? WHERE id = ?')->execute([$userA, $convGroup]);

    $repo = new CrmRepository($pdo);
    $list = $repo->conversations($userA, '', 1);
    crmdb_assert($list['total'] === 2, 'inbox lists only own conversations');
    $search = $repo->conversations($userA, 'Alice', 1);
    crmdb_assert($search['total'] === 1 && $search['rows'][0]['saved_name'] === 'Alice Saved', 'search finds own contact, not other tenant');
    crmdb_assert($repo->conversations($userA, 'Alice Saved', 1)['total'] === 1, 'search matches saved contact name differing from conversation name');
    crmdb_assert($repo->conversation($userA, $convB) === null, 'other tenant conversation invisible');
    crmdb_assert($repo->conversation($userA, $convGroup) === null, 'group conversation direct access blocked');
    crmdb_assert($repo->conversations($userA, 'Family', 1)['total'] === 0, 'group excluded from search');
    crmdb_assert($repo->conversations($userA, '', 1, 'assigned')['total'] === 0, 'group excluded from assigned');
    crmdb_assert($repo->conversations($userA, '', 1, 'unread')['total'] === 1, 'unread filter customers only');
    crmdb_assert($repo->conversations($userA, 'Price please', 1)['total'] === 1, 'search matches message text');
    crmdb_assert($repo->conversations($userA, '15551110001', 1)['total'] === 1, 'search matches phone');
    crmdb_assert(count($repo->messages($userA, $convA)) === 1, 'messages loaded tenant-scoped');
    crmdb_assert($repo->unreadTotal($userA) === 2, 'unread total own only');
    $repo->markRead($userA, $convA);
    crmdb_assert($repo->unreadTotal($userA) === 0, 'mark read clears unread');
    $repo->markRead($userA, $convA);
    crmdb_assert($repo->unreadTotal($userA) === 0, 'repeated local mark-read stays zero, no receipt side effect');

    // Saved contacts without a conversation appear as start-chat rows;
    // +91/91/10-digit variants of an existing conversation dedupe.
    $pdo->prepare('INSERT INTO contacts (user_id, name, phone, normalized_phone, opt_in) VALUES (?, ?, ?, ?, 1)')
        ->execute([$userA, 'Carol New', '+919876543210', '919876543210']);
    $pdo->prepare('INSERT INTO contacts (user_id, name, phone, normalized_phone, opt_in) VALUES (?, ?, ?, ?, 1)')
        ->execute([$userA, 'Alice Dup', '+15551110001', '15551110001']);
    $withContacts = $repo->conversations($userA, 'Carol', 1);
    crmdb_assert($withContacts['total'] === 1 && !empty($withContacts['rows'][0]['is_contact_only']), 'contact without conversation listed for start chat');
    $dupSearch = $repo->conversations($userA, 'Alice Dup', 1);
    crmdb_assert($dupSearch['total'] === 1
        && (int) $dupSearch['rows'][0]['id'] === $convA
        && empty($dupSearch['rows'][0]['is_contact_only']),
        'country-code duplicate contact deduped against conversation');
    $started = $repo->findOrCreateConversation($userA, '+919876543210');
    crmdb_assert($started !== null && (int) $started['id'] > 0, 'start chat creates conversation');
    $again = $repo->findOrCreateConversation($userA, '9876543210');
    crmdb_assert($again !== null && (int) $again['id'] === (int) $started['id'], 'start chat finds same conversation by last-10');
    crmdb_assert($repo->findOrCreateConversation($userA, '120363301269645058@g.us') === null, 'group start chat blocked');

    $tag = $repo->addTag($userA, '15551110001', 'Hot lead');
    crmdb_assert($tag !== null && count($repo->tagsForPhone($userA, '15551110001')) === 1, 'tag added');
    crmdb_assert($repo->conversations($userA, 'Hot lead', 1)['total'] === 1, 'search matches tag');
    crmdb_assert($repo->tagsForPhone($userB, '15551110001') === [], 'tags tenant isolated');
    $repo->removeTag($userA, '15551110001', (int) $tag['id']);
    crmdb_assert($repo->tagsForPhone($userA, '15551110001') === [], 'tag removed');

    $noteId = $repo->addNote($userA, '15551110001', 'Wants bulk pricing');
    crmdb_assert($noteId !== null && count($repo->notesForPhone($userA, '15551110001')) === 1, 'note added');
    crmdb_assert($repo->notesForPhone($userB, '15551110001') === [], 'notes tenant isolated');
    $repo->deleteNote($userB, (int) $noteId);
    crmdb_assert(count($repo->notesForPhone($userA, '15551110001')) === 1, 'other tenant cannot delete note');

    crmdb_assert($repo->assign($userA, $convA, $userA) === true, 'assign to self works');
    crmdb_assert($repo->assign($userA, $convA, $userB) === false, 'assign to other tenant rejected');

    $queueId = CrmService::make($pdo)->sendReply($userA, $convA, 'Here is the price list');
    crmdb_assert($queueId > 0, 'reply enqueued');
    $q = $pdo->prepare('SELECT recipient, body, payload, status FROM message_queue WHERE id = ? AND user_id = ?');
    $q->execute([$queueId, $userA]);
    $row = $q->fetch();
    crmdb_assert($row && $row['recipient'] === '15551110001' && str_contains((string) $row['payload'], '"source":"crm"'), 'queue row is CRM reply to conversation phone');
    $conv = $repo->conversation($userA, $convA);
    crmdb_assert((int) $conv['bot_paused'] === 1, 'human CRM reply pauses bot');
    $msgs = $repo->messages($userA, $convA);
    crmdb_assert(end($msgs)['sender_type'] === 'agent', 'agent message recorded in thread');

    $act = $repo->activity($userA, $convA);
    crmdb_assert((int)$act['total_messages'] === 2 && (int)$act['inbound_count'] === 1 && (int)$act['outbound_count'] === 1, 'activity total = received(contact) + sent(agent)');
    crmdb_assert(!empty($act['last_inbound_at']) && !empty($act['last_outbound_at']), 'activity last inbound/outbound dates present');
    crmdb_assert($repo->activity($userB, $convA)['total_messages'] == 0, 'activity tenant isolated');
    $pdo->prepare("INSERT INTO chat_messages (user_id, conversation_id, sender_type, message_type, body, status) VALUES (?, ?, 'contact', 'text', '', 'delivered')")->execute([$userA, $convA]);
    $rowA = null;
    foreach ($repo->conversations($userA, '', 1)['rows'] as $r) if ((int)$r['id'] === $convA) $rowA = $r;
    crmdb_assert($rowA !== null && trim((string)$rowA['latest_body']) === 'Here is the price list', 'preview skips empty protocol row for latest meaningful');

    crmdb_assert(WorkspaceMode::current($pdo, $userA) === 'crm', 'enabling CRM switches workspace to CRM mode');
    WorkspaceMode::apply($pdo, $userA, 'personal');
    crmdb_assert(CrmSettings::isEnabled($pdo, $userA) === false, 'personal mode CRM off');
    $ai = $pdo->query("SELECT enabled, auto_reply_enabled FROM ai_agent_settings WHERE user_id = {$userA}")->fetch();
    crmdb_assert((int)$ai['enabled'] === 1 && (int)$ai['auto_reply_enabled'] === 1, 'personal mode assistant on, API core untouched');
    WorkspaceMode::apply($pdo, $userA, 'crm');
    $ai = $pdo->query("SELECT enabled, auto_reply_enabled FROM ai_agent_settings WHERE user_id = {$userA}")->fetch();
    crmdb_assert((int)$ai['enabled'] === 0 && CrmSettings::isEnabled($pdo, $userA) === true, 'crm mode assistant off CRM on');
    CrmSettings::setEnabled($pdo, $userA, false);
    crmdb_assert(CrmSettings::isEnabled($pdo, $userA) === false && WorkspaceMode::current($pdo, $userA) === 'api_only', 'CRM disable lands api_only, data preserved');
    echo "CRM Phase 1 DB contract OK\n";
} finally {
    $pdo->prepare('DELETE FROM users WHERE id IN (?, ?)')->execute([$userA, $userB]);
}
