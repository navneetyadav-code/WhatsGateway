-- 050_meta_cloud_api.sql
-- Meta WhatsApp Cloud API compatibility: webhook payload format opt-in,
-- Meta media registry (upload/download by unguessable ID), Meta templates,
-- and wider message_type columns for interactive/location/contacts/etc.

ALTER TABLE `webhooks`
  ADD COLUMN `format` enum('gateway','meta') NOT NULL DEFAULT 'gateway' AFTER `enabled`;

CREATE TABLE IF NOT EXISTS `meta_media` (
  `id` varchar(64) NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `file_path` varchar(500) NOT NULL,
  `original_name` varchar(255) NOT NULL DEFAULT '',
  `mime_type` varchar(120) NOT NULL,
  `file_size` bigint(20) unsigned NOT NULL DEFAULT 0,
  `source` enum('upload','inbound') NOT NULL DEFAULT 'upload',
  `expires_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_meta_media_user` (`user_id`),
  KEY `idx_meta_media_expires` (`expires_at`),
  CONSTRAINT `fk_meta_media_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `meta_templates` (
  `id` varchar(64) NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `name` varchar(512) NOT NULL,
  `language` varchar(20) NOT NULL DEFAULT 'en_US',
  `category` varchar(40) NOT NULL DEFAULT 'UTILITY',
  `status` varchar(40) NOT NULL DEFAULT 'APPROVED',
  `components` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`components`)),
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_meta_templates_user_name_lang` (`user_id`, `name`(191), `language`),
  KEY `idx_meta_templates_user` (`user_id`),
  CONSTRAINT `fk_meta_templates_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `message_queue`
  MODIFY COLUMN `message_type` varchar(40) NOT NULL DEFAULT 'text';

ALTER TABLE `chat_messages`
  MODIFY COLUMN `message_type` varchar(40) NOT NULL DEFAULT 'text';
