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

$crmSelectedId = (int) ($_GET['c'] ?? 0);
$crmSelected = $crmSelectedId > 0 ? $crmRepo->conversation($userId, $crmSelectedId) : null;
if ($crmSelected === null && $crmConversations !== [] && !isset($_GET['c'])) {
    $crmSelected = $crmRepo->conversation($userId, (int) $crmConversations[0]['id']);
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
        // Opening a conversation marks it read; refetch the list so row
        // badges, the unread filter and the header total all agree.
        $crmRepo->markRead($userId, $crmSelectedId);
        $crmSelected['unread_count'] = 0;
        $crmList = $crmRepo->conversations($userId, $crmSearch, $crmPage, $crmFilter);
        $crmConversations = $crmList['rows'];
        $crmTotal = $crmList['total'];
        $crmTotalPages = max(1, (int) ceil($crmTotal / CrmRepository::PAGE_SIZE));
    }
}
$crmUnreadTotal = $crmRepo->unreadTotal($userId);
