<?php

declare(strict_types=1);

$user = $user ?? require_auth();
$userId = (int) $user['id'];
$pdo = Database::pdo();

// CRM is opt-in: disabled tenants never reach the inbox data.
if (!CrmSettings::gateAllows(CrmSettings::isEnabled($pdo, $userId))) {
    flash('info', 'CRM is turned off. Enable it in Settings to use the inbox.');
    redirect_to('index.php?page=settings');
}

$crmRepo = new CrmRepository($pdo);
$crmSearch = trim((string) ($_GET['q'] ?? ''));
$crmPage = max(1, (int) ($_GET['p'] ?? 1));
$crmFilterRaw = (string) ($_GET['f'] ?? 'all');
$crmFilter = in_array($crmFilterRaw, ['all', 'unread', 'assigned'], true) ? $crmFilterRaw : 'all';
$crmList = $crmRepo->conversations($userId, $crmSearch, $crmPage, $crmFilter);
$crmConversations = $crmList['rows'];
$crmTotal = $crmList['total'];
$crmTotalPages = max(1, (int) ceil($crmTotal / CrmRepository::PAGE_SIZE));
if ($crmPage > $crmTotalPages) {
    $crmPage = $crmTotalPages;
    $crmList = $crmRepo->conversations($userId, $crmSearch, $crmPage, $crmFilter);
    $crmConversations = $crmList['rows'];
}

// Only an explicit conversation click (c=...) opens a chat. Filter,
// pagination and search navigation never auto-open one, so merely
// browsing the list can never mark anything read.
$crmSelectedId = (int) ($_GET['c'] ?? 0);
$crmSelected = $crmSelectedId > 0 ? $crmRepo->conversation($userId, $crmSelectedId) : null;
if ($crmSelected === null && !empty($_GET['phone'])) {
    // Explicit start-chat click on a saved contact without a
    // conversation yet: create/find it now (never on list browsing).
    $crmSelected = $crmRepo->findOrCreateConversation($userId, (string) $_GET['phone']);
    if ($crmSelected !== null) {
        $crmSelectedId = (int) $crmSelected['id'];
    }
}
if ($crmSelected !== null && $crmFilter !== 'all') {
    // A filtered view must not retain an open chat that is not in its
    // list (e.g. a stale Unread link to an already-read conversation).
    $inList = false;
    foreach ($crmConversations as $row) {
        if ((int) $row['id'] === $crmSelectedId) { $inList = true; break; }
    }
    if (!$inList) {
        $crmSelected = null;
        $crmSelectedId = 0;
    }
}
$crmMessages = [];
$crmTags = [];
$crmNotes = [];
$crmActivity = [];
if ($crmSelected !== null) {
    $crmSelectedId = (int) $crmSelected['id'];
    $crmMessages = $crmRepo->messages($userId, $crmSelectedId);
    $crmTags = $crmRepo->tagsForPhone($userId, (string) $crmSelected['phone']);
    $crmNotes = $crmRepo->notesForPhone($userId, (string) $crmSelected['phone']);
    $crmActivity = $crmRepo->activity($userId, $crmSelectedId);
    if ((int) ($crmSelected['unread_count'] ?? 0) > 0) {
        // Explicitly opening a conversation marks it read. Keep its row
        // in the current list (badge cleared in place) instead of
        // refetching, which would drop the just-opened chat out of the
        // Unread list while it is on screen. The header total below is
        // queried after this, so it already reflects the change.
        // Explicit open also sends the WhatsApp read receipt (blue
        // ticks on the customer's phone) via the worker, best-effort.
        $crmUnreadKeys = $crmRepo->unreadInboundKeys($userId, $crmSelectedId);
        $crmRepo->markRead($userId, $crmSelectedId);
        if ($crmUnreadKeys !== [] && function_exists('worker_request')) {
            $crmPhoneDigits = preg_replace('/\D+/', '', (string) ($crmSelected['phone'] ?? ''));
            if ($crmPhoneDigits !== '') {
                try {
                    worker_request('POST', "sessions/{$userId}/read", [
                        'remote_jid' => $crmPhoneDigits . '@s.whatsapp.net',
                        'message_ids' => $crmUnreadKeys,
                    ], 5);
                } catch (Throwable) {
                    // Local read state saved; receipt is best-effort.
                }
            }
        }
        $crmSelected['unread_count'] = 0;
        foreach ($crmConversations as $i => $row) {
            if ((int) $row['id'] === $crmSelectedId) {
                $crmConversations[$i]['unread_count'] = 0;
            }
        }
    }
}
$crmUnreadTotal = $crmRepo->unreadTotal($userId);
