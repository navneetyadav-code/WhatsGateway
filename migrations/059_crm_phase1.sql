-- 059_crm_phase1.sql
-- CRM Phase 1 (Epifive design port): opt-in per tenant, tags, notes,
-- assignment and last-inbound tracking on the existing chat tables.
-- CRM is OFF by default (users.crm_enabled = 0); nothing shows in the
-- sidebar and CRM routes stay blocked until the user enables it in
-- Settings. All CRM rows are tenant-scoped by user_id.
-- Idempotent under migrate.php (duplicate column/table tolerated).
-- Rollback: DROP TABLE crm_contact_tags, crm_tags, crm_notes;
-- ALTER TABLE users DROP COLUMN crm_enabled;
-- ALTER TABLE chat_conversations DROP COLUMN last_inbound_at,
--   DROP COLUMN crm_assignee_user_id;

ALTER TABLE `users` ADD COLUMN `crm_enabled` TINYINT(1) NOT NULL DEFAULT 0 AFTER `workspace_mode`;

ALTER TABLE `chat_conversations` ADD COLUMN `last_inbound_at` DATETIME DEFAULT NULL AFTER `last_message_at`;
ALTER TABLE `chat_conversations` ADD COLUMN `crm_assignee_user_id` BIGINT(20) UNSIGNED DEFAULT NULL AFTER `last_inbound_at`;
ALTER TABLE `chat_conversations` ADD KEY `idx_chat_conv_crm_assignee` (`user_id`, `crm_assignee_user_id`, `last_message_at`);

CREATE TABLE IF NOT EXISTS `crm_tags` (
  `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT(20) UNSIGNED NOT NULL,
  `name` VARCHAR(60) NOT NULL,
  `color` VARCHAR(20) NOT NULL DEFAULT 'slate',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_crm_tags_user_name` (`user_id`, `name`),
  CONSTRAINT `fk_crm_tags_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `crm_contact_tags` (
  `user_id` BIGINT(20) UNSIGNED NOT NULL,
  `phone` VARCHAR(80) NOT NULL,
  `tag_id` BIGINT(20) UNSIGNED NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`, `phone`, `tag_id`),
  KEY `idx_crm_contact_tags_tag` (`tag_id`),
  CONSTRAINT `fk_crm_contact_tags_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_crm_contact_tags_tag` FOREIGN KEY (`tag_id`) REFERENCES `crm_tags` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `crm_notes` (
  `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT(20) UNSIGNED NOT NULL,
  `phone` VARCHAR(80) NOT NULL,
  `body` TEXT NOT NULL,
  `created_by` BIGINT(20) UNSIGNED DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_crm_notes_user_phone` (`user_id`, `phone`, `created_at`),
  CONSTRAINT `fk_crm_notes_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
