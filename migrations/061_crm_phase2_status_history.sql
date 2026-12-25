-- 061_crm_phase2_status_history.sql
-- CRM Phase 2 step 1: conversation status (open/pending/resolved),
-- status change timestamp, and tenant-scoped status/assignment history.
-- Kept separate from chat_conversations.status (open/closed) so personal
-- assistant and live-chat session lifecycles remain untouched.
-- Idempotent under migrate.php (duplicate column/index/table tolerated).
-- Rollback: DROP TABLE crm_conversation_history;
-- ALTER TABLE chat_conversations
--   DROP INDEX idx_chat_conv_crm_status,
--   DROP COLUMN crm_status_changed_at,
--   DROP COLUMN crm_status;

ALTER TABLE `chat_conversations` ADD COLUMN `crm_status` ENUM('open','pending','resolved') NOT NULL DEFAULT 'open' AFTER `crm_assignee_user_id`;
ALTER TABLE `chat_conversations` ADD COLUMN `crm_status_changed_at` DATETIME DEFAULT NULL AFTER `crm_status`;
ALTER TABLE `chat_conversations` ADD KEY `idx_chat_conv_crm_status` (`user_id`, `crm_status`, `last_message_at`);

CREATE TABLE IF NOT EXISTS `crm_conversation_history` (
  `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT(20) UNSIGNED NOT NULL,
  `conversation_id` BIGINT(20) UNSIGNED NOT NULL,
  `event_type` ENUM('status','assignment') NOT NULL,
  `from_value` VARCHAR(64) DEFAULT NULL,
  `to_value` VARCHAR(64) DEFAULT NULL,
  `actor_user_id` BIGINT(20) UNSIGNED DEFAULT NULL,
  `actor_type` ENUM('user','system','inbound') NOT NULL DEFAULT 'user',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_crm_hist_user_conv` (`user_id`, `conversation_id`, `id`),
  KEY `idx_crm_hist_conv_created` (`conversation_id`, `created_at`),
  CONSTRAINT `fk_crm_hist_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_crm_hist_conv` FOREIGN KEY (`conversation_id`) REFERENCES `chat_conversations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
