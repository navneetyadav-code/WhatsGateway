<?php
declare(strict_types=1);

$stats = message_stats((int) $user['id']);
$queuedCount = (int) ($stats['queued'] ?? 0);
$processingCount = (int) ($stats['processing'] ?? 0);
$failedCount = (int) ($stats['failed'] ?? 0);

// Status filter + search run server-side over the whole queue, not just
// the 20 rows on the current page. Filter state lives in the URL so
// pagination and reloads keep it.
$queueStatus = (string) ($_GET['status'] ?? 'all');
if (!in_array($queueStatus, ['all', 'queued', 'sent', 'failed'], true)) {
    $queueStatus = 'all';
}
$queueSearch = trim((string) ($_GET['q'] ?? ''));

$queuePerPage = 20;
[$queueMessages, $totalQueueMessages, $totalPages, $queuePage] = queue_list_page(
    (int) $user['id'],
    $queueStatus,
    $queueSearch,
    max(1, (int) ($_GET['p'] ?? 1)),
    $queuePerPage
);

// Dead-letter visibility (webhook DLQ + terminal message failures).
$deadLetterCounts = dead_letter_counts((int) $user['id']);
$webhookDeadLetterCount = $deadLetterCounts['webhook_dead_letter'];
$deadLetterWebhooks = $webhookDeadLetterCount > 0 ? dead_letter_webhooks((int) $user['id'], 20) : [];
