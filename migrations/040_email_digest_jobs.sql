-- 040_email_digest_jobs.sql
-- Idempotent job tracking table for background daily email digest summaries.

CREATE TABLE IF NOT EXISTS `ai_email_digest_jobs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `conversation_id` bigint(20) unsigned NULL DEFAULT NULL,
  `recipient_jid` varchar(128) NULL DEFAULT NULL,
  `recipient_phone` varchar(32) NOT NULL DEFAULT '',
  `query` varchar(255) NOT NULL DEFAULT 'newer_than:1d',
  `status` enum('pending','running','completed','failed') NOT NULL DEFAULT 'pending',
  `total_emails` int(10) unsigned NOT NULL DEFAULT 0,
  `processed_emails` int(10) unsigned NOT NULL DEFAULT 0,
  `failed_emails` int(10) unsigned NOT NULL DEFAULT 0,
  `promo_spam_count` int(10) unsigned NOT NULL DEFAULT 0,
  `error_message` varchar(500) NULL DEFAULT NULL,
  `started_at` datetime NULL DEFAULT NULL,
  `completed_at` datetime NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_email_digest_user_status` (`user_id`, `status`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
