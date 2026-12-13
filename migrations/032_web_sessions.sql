-- Migration 032: Encrypted Database-Backed Web Sessions
-- Stores SHA-256 hashed session IDs and APP_KEY-encrypted session payloads
-- so sessions survive container redeployments and support instant revocation.

CREATE TABLE IF NOT EXISTS `web_sessions` (
  `id_hash` CHAR(64) NOT NULL,
  `user_id` BIGINT UNSIGNED DEFAULT NULL,
  `payload` MEDIUMTEXT NOT NULL,
  `last_activity` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `expires_at` TIMESTAMP NOT NULL,
  PRIMARY KEY (`id_hash`),
  KEY `idx_web_sessions_user` (`user_id`),
  KEY `idx_web_sessions_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
