-- 043_email_digest_items.sql
-- Stores numbered items from the latest email digest per user for deterministic
-- "3 wala mail pura padho" / keyword lookup, resetting whenever a new digest runs.

CREATE TABLE IF NOT EXISTS `ai_email_digest_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `item_number` int(10) unsigned NOT NULL,
  `gmail_message_id` varchar(128) NOT NULL,
  `sender` varchar(255) NOT NULL DEFAULT '',
  `subject` varchar(255) NOT NULL DEFAULT '',
  `category` varchar(32) NOT NULL DEFAULT 'updates',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_digest_user_num` (`user_id`, `item_number`),
  KEY `idx_digest_items_user` (`user_id`, `item_number`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
