-- 052_remove_customer_support_mode.sql
-- Customer Support removal, Phase 1: mode defaults and existing-user data.
-- Existing support workspaces become api_only (no auto-reply) and their
-- agent rows are parked disabled on personal, so no account keeps answering
-- customers as a support bot. Column defaults stop creating support rows.
-- Enum values keep 'support' for now; dropping the value is a later phase
-- once no code or data references it. Historical migrations are untouched.

UPDATE `ai_agent_settings` a
JOIN `users` u ON u.`id` = a.`user_id`
SET a.`enabled` = 0, a.`auto_reply_enabled` = 0, a.`feedback_enabled` = 0
WHERE u.`workspace_mode` = 'support';

UPDATE `ai_agent_settings`
SET `agent_mode` = 'personal', `enabled` = 0, `auto_reply_enabled` = 0, `feedback_enabled` = 0
WHERE `agent_mode` = 'support';

UPDATE `users`
SET `workspace_mode` = 'api_only'
WHERE `workspace_mode` = 'support';

ALTER TABLE `users`
  MODIFY COLUMN `workspace_mode` enum('personal','support','api_only') NOT NULL DEFAULT 'api_only';

ALTER TABLE `ai_agent_settings`
  MODIFY COLUMN `agent_mode` enum('support','personal') NOT NULL DEFAULT 'personal';

ALTER TABLE `ai_agent_settings`
  MODIFY COLUMN `enabled` tinyint(1) NOT NULL DEFAULT 0;

ALTER TABLE `ai_agent_settings`
  MODIFY COLUMN `auto_reply_enabled` tinyint(1) NOT NULL DEFAULT 0;

ALTER TABLE `ai_agent_settings`
  MODIFY COLUMN `feedback_enabled` tinyint(1) NOT NULL DEFAULT 0;

ALTER TABLE `ai_custom_tools`
  MODIFY COLUMN `agent_mode` enum('personal','support') NOT NULL DEFAULT 'personal';
