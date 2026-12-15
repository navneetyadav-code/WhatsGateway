-- 046_ai_pending_actions.sql
-- Idempotent table for staged two-phase AI tool confirmations and contact clarifications.

CREATE TABLE IF NOT EXISTS `ai_pending_actions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `conversation_id` bigint(20) unsigned NOT NULL DEFAULT 0,
  `action_code` varchar(32) NOT NULL,
  `tool_slug` varchar(120) NOT NULL,
  `tool_arguments` longtext NULL DEFAULT NULL,
  `preview_summary` text NULL DEFAULT NULL,
  `status` enum('pending','confirmed','cancelled','expired') NOT NULL DEFAULT 'pending',
  `expires_at` datetime NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ai_pending_action_code` (`action_code`),
  KEY `idx_ai_pending_lookup` (`user_id`, `conversation_id`, `status`, `expires_at`),
  KEY `idx_ai_pending_expiry` (`status`, `expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
