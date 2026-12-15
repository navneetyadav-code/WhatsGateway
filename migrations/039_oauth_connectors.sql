-- 039_oauth_connectors.sql
-- Idempotent table for per-user OAuth connectors (Google Gmail/Calendar unified OAuth).
-- All client credentials and OAuth tokens are stored AES-256-GCM encrypted (enc:v1:...).

CREATE TABLE IF NOT EXISTS `user_oauth_connectors` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `provider` varchar(32) NOT NULL,
  `client_id_enc` text NULL,
  `client_secret_enc` text NULL,
  `access_token_enc` text NULL,
  `refresh_token_enc` text NULL,
  `token_expires_at` datetime NULL DEFAULT NULL,
  `scopes` text NULL,
  `connected_email` varchar(255) NULL DEFAULT NULL,
  `status` enum('not_configured','configured','connected','expired','revoked','error') NOT NULL DEFAULT 'not_configured',
  `last_error` varchar(500) NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_user_oauth_provider` (`user_id`, `provider`),
  KEY `idx_user_oauth_status` (`user_id`, `provider`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
