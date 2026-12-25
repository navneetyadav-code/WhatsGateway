<?php

declare(strict_types=1);

// Server-side pagination + search + opt-in filter over the whole
// directory (previously a hard 50-row cap with DOM-only search, so
// contact 51+ was invisible and unsearchable). State lives in the URL:
// ?p=&q=&opt_in=&tab= so pager/search/filter keep each other.
$contactsPerPage = 10;
$contactsSearch = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);
$contactsOptInRaw = (string) ($_GET['opt_in'] ?? '');
$contactsOptIn = in_array($contactsOptInRaw, ['0', '1'], true) ? (int) $contactsOptInRaw : null;
$contactsTab = in_array((string) ($_GET['tab'] ?? ''), ['manual', 'csv'], true) ? (string) $_GET['tab'] : '';

$result = ContactService::list(
    (int) $user['id'],
    $contactsSearch,
    $contactsOptIn,
    $contactsPerPage,
    max(0, ((int) ($_GET['p'] ?? 1) - 1) * $contactsPerPage)
);
$contactsTotal = (int) $result['total'];
[$contactsPage, $contactsTotalPages, $contactsOffset] = pagination_clamp_page(
    (int) ($_GET['p'] ?? 1),
    $contactsTotal,
    $contactsPerPage
);
if ($contactsOffset !== (int) $result['offset']) {
    // Requested page was past the end: re-list the clamped last page.
    $result = ContactService::list((int) $user['id'], $contactsSearch, $contactsOptIn, $contactsPerPage, $contactsOffset);
}
$contacts = $result['contacts'];
$optedInCount = $result['opted_in_count'];
