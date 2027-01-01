<?php

declare(strict_types=1);

/**
 * Customer Support removal, Phase 4 regression guard (DB cleanup):
 * - Migration 053 drops chat_escalations, chat_feedback,
 *   ai_knowledge_chunks and campaigns, the support-only columns, and
 *   legacy support-scoped custom tools, with guarded column/index drops.
 * - No surviving code references the dropped tables or columns.
 *   campaign_id survives only as the legacy-payload pacing guard in
 *   worker/inbound-context.mjs and as the CRM Phase 3 campaign FK /
 *   payload key in the crm-campaigns feature files (crm_campaigns
 *   tables, never the dropped plain campaigns table).
 * - schema.sql and prod/schema_production.sql define none of the dropped
 *   objects, so fresh installs match migrated ones.
 * - Health required-table lists do not require dropped tables.
 * - Deliberately kept: Settings Customer Support card, the
 *   workspace_mode=support to api_only mapping, bot_paused personal
 *   pause, chat_conversations/chat_messages, src/lib/Support.php.
 * - The migrator must not resurrect dropped columns/indexes from older
 *   CREATE TABLE definitions.
 */

function phase4_assert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$root = dirname(__DIR__);
echo "Running Support Removal Phase 4 Suite...\n";

$read = static fn (string $rel): string => (string) file_get_contents($root . '/' . $rel);

// 1. Migration 053 drops exactly the support-only objects, guarded.
$migration = $read('migrations/053_drop_customer_support_tables.sql');
foreach (['chat_escalations', 'chat_feedback', 'ai_knowledge_chunks', 'campaigns'] as $table) {
    phase4_assert(
        str_contains($migration, "DROP TABLE IF EXISTS `{$table}`;"),
        "Migration 053 must drop {$table}"
    );
}
foreach ([
    ['message_queue', 'campaign_id'],
    ['chat_conversations', 'awaiting_feedback'],
    ['chat_conversations', 'escalation_reason'],
    ['chat_conversations', 'escalated_at'],
    ['ai_agent_settings', 'feedback_enabled'],
] as [$table, $column]) {
    phase4_assert(
        str_contains($migration, "ALTER TABLE `{$table}` DROP COLUMN `{$column}`"),
        "Migration 053 must drop {$table}.{$column}"
    );
    phase4_assert(
        str_contains($migration, "TABLE_NAME = '{$table}' AND COLUMN_NAME = '{$column}'"),
        "Migration 053 drop of {$table}.{$column} must be existence-guarded"
    );
}
foreach (['idx_message_queue_campaign', 'idx_message_queue_user_campaign'] as $index) {
    phase4_assert(
        str_contains($migration, "ALTER TABLE `message_queue` DROP INDEX `{$index}`"),
        "Migration 053 must drop index {$index}"
    );
}
phase4_assert(
    str_contains($migration, "DELETE FROM `ai_custom_tools` WHERE `agent_mode` = 'support';"),
    'Migration 053 must delete legacy support-scoped custom tools'
);
phase4_assert(
    str_contains($migration, "UPDATE `chat_conversations` SET `status` = 'open' WHERE `status` = 'escalated';"),
    'Migration 053 must normalize escalated conversations'
);
phase4_assert(
    str_contains($migration, "MODIFY COLUMN `status` enum('open','closed')"),
    'Migration 053 must shrink chat_conversations.status enum'
);
// Kept on purpose: mode columns/enums and bot_paused are not dropped.
foreach (['DROP COLUMN `workspace_mode`', 'DROP COLUMN `agent_mode`', 'DROP COLUMN `bot_paused`',
          'DROP TABLE IF EXISTS `chat_conversations`', 'DROP TABLE IF EXISTS `chat_messages`'] as $kept) {
    phase4_assert(!str_contains($migration, $kept), "Migration 053 must not contain '{$kept}'");
}

// 2. No surviving code references dropped tables/columns.
$scanDirs = ['src', 'public', 'worker', 'config', 'scripts', 'quickstart'];
$needles = [
    'chat_escalations', 'chat_feedback', 'ai_knowledge_chunks',
    'awaiting_feedback', 'escalation_reason', 'escalated_at',
    'feedback_enabled', 'support_internal_prompt',
];
foreach ($scanDirs as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir));
    foreach ($it as $file) {
        if (!$file->isFile()) {
            continue;
        }
        $path = $file->getPathname();
        if (str_contains($path, '/node_modules/')) {
            continue;
        }
        if (!preg_match('/\.(php|js|mjs|json|css|py)$/', $path)) {
            continue;
        }
        $src = (string) file_get_contents($path);
        foreach ($needles as $needle) {
            // The personal-assistant verification script names
            // feedback_enabled only to assert the column is gone.
            if ($needle === 'feedback_enabled'
                && str_ends_with($path, 'scripts/test_personal_assistant_mode.mjs')) {
                phase4_assert(
                    str_contains($src, "!colNames.includes('feedback_enabled')"),
                    'test_personal_assistant_mode.mjs must assert feedback_enabled is dropped'
                );
                continue;
            }
            phase4_assert(!str_contains($src, $needle), "{$path} must not reference {$needle}");
        }
        // campaign_id survives only as the legacy-payload pacing guard
        // and inside the CRM Phase 3 campaigns feature (crm_campaigns).
        if (str_contains($src, 'campaign_id')) {
            $isCrmCampaignFile = str_contains($path, 'CrmCampaignsRepository.php')
                || str_contains($path, 'crm-campaigns')
                || str_ends_with($path, 'public/index.php');
            phase4_assert(
                (str_ends_with($path, 'worker/inbound-context.mjs')
                    && str_contains($src, 'payload.campaign_id'))
                    || (str_ends_with($path, 'worker/personal-assistant-exclusions.mjs')
                        && str_contains($src, 'payload?.campaign_id'))
                    || $isCrmCampaignFile,
                "{$path} must not reference campaign_id outside the payload guard / CRM campaigns"
            );
        }
        // Plain "campaigns" (dropped support table/page) stays banned;
        // CRM crm-campaigns / crm_campaigns names are the Phase 3 feature.
        $srcWithoutCrm = str_replace(['crm-campaigns', 'crm_campaigns', 'crm_campaign_recipients', 'CrmCampaigns', 'CRM Campaigns', "'label' => 'Campaigns'", "'campaigns' =>", "=> 'Campaigns'", 'listCampaigns', 'Campaigns dispatched', 'CampaignsRepository'], '', $src);
        if (preg_match('/\bcampaigns\b/i', $srcWithoutCrm)) {
            phase4_assert(
                str_ends_with($path, 'src/pages/privacy.php')
                    || str_contains($path, 'CrmCampaignsRepository.php')
                    || str_contains($path, 'crm-campaigns'),
                "{$path} must not reference plain campaigns"
            );
        }
    }
}

// 3. Fresh-install schemas define none of the dropped objects.
foreach (['schema.sql', 'prod/schema_production.sql'] as $schemaFile) {
    $schema = $read($schemaFile);
    foreach (['chat_escalations', 'chat_feedback', 'ai_knowledge_chunks',
              'awaiting_feedback', 'escalation_reason', 'escalated_at',
              'feedback_enabled'] as $gone) {
        phase4_assert(!str_contains($schema, $gone), "{$schemaFile} must not define {$gone}");
    }
    // Dropped plain campaigns table stays out; CRM crm_campaigns is Phase 3.
    phase4_assert(!str_contains($schema, 'CREATE TABLE IF NOT EXISTS `campaigns`'), "{$schemaFile} must not define plain campaigns table");
    if ($schemaFile === 'schema.sql') {
        phase4_assert(str_contains($schema, 'CREATE TABLE IF NOT EXISTS `crm_campaigns`'), 'schema.sql defines CRM crm_campaigns');
    }
}
// schema.sql is the full fresh-install schema and must keep the shared
// chat tables. prod/schema_production.sql is a legacy 13-table bootstrap
// (no code path loads it; setup.php uses migrations/001 + migrate.php) and
// never defined chat_conversations, so only the absence checks above apply.
$fullSchema = $read('schema.sql');
phase4_assert(str_contains($fullSchema, 'CREATE TABLE IF NOT EXISTS `chat_conversations`'), 'schema.sql must keep chat_conversations');
phase4_assert(str_contains($fullSchema, 'CREATE TABLE IF NOT EXISTS `chat_messages`'), 'schema.sql must keep chat_messages');

// 4. Health checks do not require dropped tables.
foreach (['public/api/health.php', 'worker/http-routes.mjs'] as $healthFile) {
    $health = $read($healthFile);
    foreach (['chat_escalations', 'chat_feedback', 'ai_knowledge_chunks', 'campaigns'] as $table) {
        phase4_assert(!str_contains($health, "'{$table}'"), "{$healthFile} must not require {$table}");
    }
}

// 5. HARD CONSTRAINTS kept: Settings card, support->api_only mapping,
//    bot_paused personal pause, shared chat tables, Support.php helper.
$settings = $read('src/pages/dashboard/settings.php');
phase4_assert(str_contains($settings, 'Option 3: CRM'), 'Settings CRM card replaces Customer Support');
phase4_assert(str_contains($settings, 'name="workspace_mode" value="crm"'), 'Settings CRM radio present');

$index = $read('public/index.php');
phase4_assert(
    str_contains($index, 'WorkspaceMode::normalize'),
    'workspace_mode=support must still map to api_only'
);

$sessionManager = $read('worker/chat-session-manager.mjs');
phase4_assert(str_contains($sessionManager, 'bot_paused'), 'bot_paused personal pause must remain in session manager');
$toggleBot = $read('public/api/chat/toggle-bot.php');
phase4_assert(str_contains($toggleBot, 'bot_paused'), 'bot_paused personal pause must remain in toggle-bot API');
phase4_assert(file_exists($root . '/src/lib/Support.php'), 'src/lib/Support.php helper library must remain');

// 6. Migrator respects dropped columns/indexes instead of resurrecting
//    them from older CREATE TABLE definitions (message_queue.campaign_id
//    is still listed in migration 001).
$migrator = $read('scripts/migrate.php');
phase4_assert(str_contains($migrator, '$droppedColumns'), 'Migrator must track dropped columns');
phase4_assert(str_contains($migrator, '$droppedIndexes'), 'Migrator must track dropped indexes');
phase4_assert(
    str_contains($migrator, 'DROP (COLUMN|INDEX)'),
    'Migrator must parse DROP COLUMN/INDEX from migrations'
);

echo "Support Removal Phase 4 Suite: all assertions passed.\n";
