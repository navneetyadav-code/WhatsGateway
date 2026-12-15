-- 037_reminders.sql
-- Idempotent ai_reminders table for Personal Assistant reminders (Phase 1+)
-- Uses ai_reminders to avoid colliding with any legacy reminders table on TiDB.

CREATE TABLE IF NOT EXISTS `ai_reminders` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `conversation_id` bigint(20) unsigned NULL DEFAULT NULL,
  `recipient_phone` varchar(32) NOT NULL,
  `title` varchar(255) NOT NULL,
  `message` text NULL,
  `remind_at` datetime NOT NULL,
  `timezone` varchar(64) NOT NULL DEFAULT 'Asia/Calcutta',
  `repeat_rule` varchar(64) NULL DEFAULT NULL,
  `status` enum('pending','processing','sent','snoozed','cancelled','expired','failed') NOT NULL DEFAULT 'pending',
  `claim_token` varchar(64) NULL DEFAULT NULL,
  `claimed_at` datetime NULL DEFAULT NULL,
  `sent_at` datetime NULL DEFAULT NULL,
  `snooze_count` int(10) unsigned NOT NULL DEFAULT 0,
  `action_type` varchar(32) NULL DEFAULT NULL,
  `action_payload` json NULL DEFAULT NULL,
  `error_message` varchar(500) NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_ai_reminders_due` (`status`, `remind_at`),
  KEY `idx_ai_reminders_user_status` (`user_id`, `status`, `remind_at`),
  KEY `idx_ai_reminders_claim` (`claim_token`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
