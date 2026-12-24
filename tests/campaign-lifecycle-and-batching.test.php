<?php

declare(strict_types=1);

/**
 * Customer Support removal (Phase 3): campaigns are gone.
 * The shared message queue (enqueue/cancel/opt-out suppression/contact
 * templating) must survive at full strength.
 */

function test_assert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

echo "Running campaign removal + queue survival tests...\n";

$root = dirname(__DIR__);
$mqSource = (string) file_get_contents($root . '/src/lib/MessageQueue.php');
$indexSource = (string) file_get_contents($root . '/public/index.php');
$outboundSource = (string) file_get_contents($root . '/worker/outbound-queue.mjs');
$queueSenderSource = (string) file_get_contents($root . '/worker/queue-sender.mjs');

// 1. Campaign backend functions are deleted.
foreach (['create_campaign', 'create_campaign_for_contacts', 'recent_campaigns', 'get_campaign',
          'update_campaign', 'cancel_campaign', 'pause_campaign', 'resume_campaign',
          'campaign_contacts', 'resend_campaign', 'sync_campaign_statuses'] as $fn) {
    test_assert(!str_contains($mqSource, "function {$fn}("), "MessageQueue.php must not define {$fn}()");
}
test_assert(!str_contains($mqSource, 'campaigns'), 'MessageQueue.php must not reference the campaigns table');

// 2. Campaign router actions and UI are deleted.
foreach (['campaign-create', 'campaign-pause', 'campaign-resume', 'campaign-cancel',
          'campaign-resend', 'campaign-test-send'] as $action) {
    test_assert(!str_contains($indexSource, "'{$action}'"), "index.php must not route {$action}");
}
test_assert(!file_exists($root . '/src/pages/dashboard/campaigns.php'), 'campaigns view must be deleted');
test_assert(!file_exists($root . '/src/data/dashboard/campaigns.data.php'), 'campaigns data loader must be deleted');

// 3. Worker no longer checks campaign pause/cancel state at dispatch.
test_assert(!str_contains($outboundSource, 'FROM campaigns'), 'outbound-queue must not query campaigns');
test_assert(!str_contains($queueSenderSource, 'FROM campaigns'), 'queue-sender must not query campaigns');
test_assert(str_contains($outboundSource, "status === 'cancelled'"), 'worker still aborts individually cancelled messages');

// 4. Shared queue behaviour survives.
foreach (['enqueue_message', 'cancel_message', 'retry_message', 'opted_in_contacts',
          'apply_contact_template', 'is_recipient_suppressed', 'suppress_recipient'] as $fn) {
    test_assert(str_contains($mqSource, "function {$fn}("), "MessageQueue.php must still define {$fn}()");
}
test_assert(str_contains($mqSource, 'recipient_suppressions'), 'opt-out suppression storage must remain');

echo "All campaign removal + queue survival tests passed successfully!\n";
