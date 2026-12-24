-- 053_drop_customer_support_tables.sql
-- Customer Support removal, Phase 4 (final): drop the support-only tables
-- and columns. Phases 1-3 removed every code reference, so nothing reads
-- or writes these objects any more. chat_conversations, chat_messages and
-- bot_paused stay: the personal assistant uses them for history, sessions
-- and human pause. workspace_mode and agent_mode columns and their enum
-- values also stay: the Settings Customer Support card still submits
-- workspace_mode=support, which the router maps to api_only.
-- Column and index drops are information_schema-guarded prepared
-- statements because MySQL has no DROP COLUMN IF EXISTS, so this file is
-- safe to re-run and safe on installs where an object never existed.

-- Legacy support-scoped custom tools are unreachable since Phase 1/2.
DELETE FROM `ai_custom_tools` WHERE `agent_mode` = 'support';

-- Retire the escalated conversation status before shrinking the enum.
UPDATE `chat_conversations` SET `status` = 'open' WHERE `status` = 'escalated';

ALTER TABLE `chat_conversations`
  MODIFY COLUMN `status` enum('open','closed') NOT NULL DEFAULT 'open';

SET @wg_drop = (SELECT IF(COUNT(*) > 0, 'ALTER TABLE `message_queue` DROP INDEX `idx_message_queue_campaign`', 'SELECT 1') FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'message_queue' AND INDEX_NAME = 'idx_message_queue_campaign');
PREPARE wg_stmt FROM @wg_drop;
EXECUTE wg_stmt;
DEALLOCATE PREPARE wg_stmt;

SET @wg_drop = (SELECT IF(COUNT(*) > 0, 'ALTER TABLE `message_queue` DROP INDEX `idx_message_queue_user_campaign`', 'SELECT 1') FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'message_queue' AND INDEX_NAME = 'idx_message_queue_user_campaign');
PREPARE wg_stmt FROM @wg_drop;
EXECUTE wg_stmt;
DEALLOCATE PREPARE wg_stmt;

SET @wg_drop = (SELECT IF(COUNT(*) > 0, 'ALTER TABLE `message_queue` DROP COLUMN `campaign_id`', 'SELECT 1') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'message_queue' AND COLUMN_NAME = 'campaign_id');
PREPARE wg_stmt FROM @wg_drop;
EXECUTE wg_stmt;
DEALLOCATE PREPARE wg_stmt;

SET @wg_drop = (SELECT IF(COUNT(*) > 0, 'ALTER TABLE `chat_conversations` DROP COLUMN `awaiting_feedback`', 'SELECT 1') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'chat_conversations' AND COLUMN_NAME = 'awaiting_feedback');
PREPARE wg_stmt FROM @wg_drop;
EXECUTE wg_stmt;
DEALLOCATE PREPARE wg_stmt;

SET @wg_drop = (SELECT IF(COUNT(*) > 0, 'ALTER TABLE `chat_conversations` DROP COLUMN `escalation_reason`', 'SELECT 1') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'chat_conversations' AND COLUMN_NAME = 'escalation_reason');
PREPARE wg_stmt FROM @wg_drop;
EXECUTE wg_stmt;
DEALLOCATE PREPARE wg_stmt;

SET @wg_drop = (SELECT IF(COUNT(*) > 0, 'ALTER TABLE `chat_conversations` DROP COLUMN `escalated_at`', 'SELECT 1') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'chat_conversations' AND COLUMN_NAME = 'escalated_at');
PREPARE wg_stmt FROM @wg_drop;
EXECUTE wg_stmt;
DEALLOCATE PREPARE wg_stmt;

SET @wg_drop = (SELECT IF(COUNT(*) > 0, 'ALTER TABLE `ai_agent_settings` DROP COLUMN `feedback_enabled`', 'SELECT 1') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ai_agent_settings' AND COLUMN_NAME = 'feedback_enabled');
PREPARE wg_stmt FROM @wg_drop;
EXECUTE wg_stmt;
DEALLOCATE PREPARE wg_stmt;

DROP TABLE IF EXISTS `chat_escalations`;
DROP TABLE IF EXISTS `chat_feedback`;
DROP TABLE IF EXISTS `ai_knowledge_chunks`;
DROP TABLE IF EXISTS `campaigns`;
