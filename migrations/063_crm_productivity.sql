-- 063_crm_productivity.sql
-- CRM Phase 3 step 1 (Muse half): saved replies and conversation
-- priority. Bulk assignment/status/tagging reuses existing columns.
-- Idempotent under migrate.php (duplicate column/index/table tolerated).
-- Rollback: DROP TABLE crm_saved_replies;
-- ALTER TABLE chat_conversations
--   DROP INDEX idx_chat_conv_crm_priority,
--   DROP COLUMN crm_priority;

ALTER TABLE `chat_conversations` ADD COLUMN `crm_priority` ENUM('low','normal','high','urgent') NOT NULL DEFAULT 'normal' AFTER `crm_status_changed_at`;
ALTER TABLE `chat_conversations` ADD KEY `idx_chat_conv_crm_priority` (`user_id`, `crm_priority`, `last_message_at`);

CREATE TABLE IF NOT EXISTS `crm_saved_replies` (
  `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT(20) UNSIGNED NOT NULL,
  `title` VARCHAR(120) NOT NULL,
  `body` TEXT NOT NULL,
  `shortcut` VARCHAR(40) DEFAULT NULL,
  `created_by` BIGINT(20) UNSIGNED DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_crm_saved_reply_shortcut` (`user_id`, `shortcut`),
  KEY `idx_crm_saved_reply_user` (`user_id`, `title`),
  CONSTRAINT `fk_crm_saved_reply_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
