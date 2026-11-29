-- Migration 030: Two-phase action approval staging table (ai_pending_actions).
-- worker/tools-engine.mjs (executeTool) and worker/server.mjs (pending-action
-- lookup) already read/write this table, but no migration ever created it, so
-- on a database built from migrations 001-027 every requires_confirmation
-- staging INSERT fails and the tool executes immediately, unapproved.

CREATE TABLE IF NOT EXISTS `ai_pending_actions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `conversation_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `action_code` VARCHAR(32) NOT NULL,
  `tool_slug` VARCHAR(64) NOT NULL,
  `tool_arguments` LONGTEXT NULL,
  `preview_summary` VARCHAR(500) NULL,
  `status` ENUM('pending', 'confirmed', 'cancelled', 'expired') NOT NULL DEFAULT 'pending',
  `expires_at` DATETIME NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT current_timestamp(),
  `updated_at` TIMESTAMP NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pending_action_code` (`action_code`),
  KEY `idx_pending_user_status` (`user_id`, `status`),
  KEY `idx_pending_conv` (`conversation_id`),
  CONSTRAINT `fk_pending_actions_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
