-- Migration 031: Strict Personal vs Support Tool Isolation
-- Adds agent_mode scoping to ai_custom_tools so tools created or installed
-- in Personal Assistant mode and Support Assistant mode are completely isolated.
-- Split into separate ALTER TABLE statements for TiDB compatibility.

ALTER TABLE `ai_custom_tools`
  ADD COLUMN `agent_mode` ENUM('personal', 'support') NOT NULL DEFAULT 'support' AFTER `user_id`;

ALTER TABLE `ai_custom_tools`
  DROP INDEX `uniq_user_tool`;

ALTER TABLE `ai_custom_tools`
  ADD UNIQUE KEY `uniq_user_mode_tool` (`user_id`, `agent_mode`, `tool_slug`);

ALTER TABLE `ai_custom_tools`
  ADD KEY `idx_user_mode_active` (`user_id`, `agent_mode`, `is_active`);

-- Backfill existing rows by user's active mode, while pinning mode-exclusive built-ins
UPDATE `ai_custom_tools` t
LEFT JOIN `ai_agent_settings` a ON a.user_id = t.user_id
LEFT JOIN `users` u ON u.id = t.user_id
SET t.agent_mode = CASE
    WHEN t.tool_slug = 'escalate_to_human' THEN 'support'
    WHEN t.tool_slug = 'notify_owner' THEN 'personal'
    WHEN a.agent_mode = 'personal' OR u.workspace_mode = 'personal' THEN 'personal'
    ELSE 'support'
END;
