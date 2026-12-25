-- 060_workspace_mode_crm.sql
-- Workspace modes become personal / crm / api_only (mutually exclusive;
-- REST API core always on). Customer Support is replaced by CRM.
-- Existing CRM-enabled tenants move to CRM mode; legacy support -> api_only.
-- Data is preserved; only mode/visibility/auto-reply gates change.

UPDATE `users` SET `workspace_mode` = 'api_only' WHERE `workspace_mode` = 'support';

ALTER TABLE `users`
  MODIFY COLUMN `workspace_mode` enum('personal','crm','api_only') NOT NULL DEFAULT 'api_only';

UPDATE `users` SET `workspace_mode` = 'crm' WHERE `crm_enabled` = 1;

UPDATE `users` SET `crm_enabled` = IF(`workspace_mode` = 'crm', 1, 0);

UPDATE `ai_agent_settings` a
JOIN `users` u ON u.`id` = a.`user_id`
SET a.`enabled` = 0, a.`auto_reply_enabled` = 0, a.`agent_mode` = 'personal'
WHERE u.`workspace_mode` <> 'personal';
