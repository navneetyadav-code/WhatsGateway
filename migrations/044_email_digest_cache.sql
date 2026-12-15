-- 044_email_digest_cache.sql
-- Per-user daily email digest cache keyed by Asia/Calcutta date (YYYY-MM-DD) + query.

CREATE TABLE IF NOT EXISTS `ai_email_digest_cache` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `cache_date_ist` varchar(10) NOT NULL,
  `query` varchar(255) NOT NULL DEFAULT 'newer_than:1d',
  `total_fetched` int(10) unsigned NOT NULL DEFAULT 0,
  `promo_spam_count` int(10) unsigned NOT NULL DEFAULT 0,
  `unread_count` int(10) unsigned NOT NULL DEFAULT 0,
  `reply_pending_count` int(10) unsigned NOT NULL DEFAULT 0,
  `items_json` longtext NOT NULL,
  `message_ids_json` longtext NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_digest_cache_user_date_q` (`user_id`, `cache_date_ist`, `query`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
