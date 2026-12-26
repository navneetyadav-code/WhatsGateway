-- 065_crm_campaigns.sql
-- CRM Phase 3 step 2 (Muse half): WhatsApp campaigns to opted-in
-- contacts only. Sending reuses the existing message_queue via
-- enqueue_message(); this schema only tracks campaign state and a
-- per-recipient snapshot so dispatch is idempotent and auditable.
-- NOTE: never name a table plain `campaigns` (dropped support table,
-- asserted absent from schema.sql).
-- Every FK column has an explicit KEY where it is the leftmost column
-- (schema-sync lesson from 064: InnoDB auto-created FK indexes drift).
-- Idempotent under migrate.php (CREATE TABLE IF NOT EXISTS).
-- Rollback:
--   DROP TABLE IF EXISTS `crm_campaign_recipients`;
--   DROP TABLE IF EXISTS `crm_campaigns`;

CREATE TABLE IF NOT EXISTS `crm_campaigns` (
  `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT(20) UNSIGNED NOT NULL,
  `name` VARCHAR(120) NOT NULL,
  `message_body` TEXT NOT NULL,
  `status` ENUM('draft','scheduled','sending','paused','completed','cancelled') NOT NULL DEFAULT 'draft',
  `audience_type` ENUM('all_opted_in','tag','selected') NOT NULL DEFAULT 'all_opted_in',
  `tag_id` BIGINT(20) UNSIGNED DEFAULT NULL,
  `audience_contact_ids` TEXT DEFAULT NULL,
  `scheduled_at` DATETIME DEFAULT NULL,
  `rate_per_minute` INT UNSIGNED NOT NULL DEFAULT 10,
  `total_recipients` INT UNSIGNED NOT NULL DEFAULT 0,
  `skipped_optout_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `skipped_duplicate_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_by` BIGINT(20) UNSIGNED DEFAULT NULL,
  `started_at` DATETIME DEFAULT NULL,
  `completed_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_crm_campaigns_user_status` (`user_id`, `status`, `scheduled_at`),
  KEY `idx_crm_campaigns_user_created` (`user_id`, `created_at`),
  KEY `fk_crm_campaigns_tag` (`tag_id`),
  CONSTRAINT `fk_crm_campaigns_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_crm_campaigns_tag` FOREIGN KEY (`tag_id`) REFERENCES `crm_tags` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `crm_campaign_recipients` (
  `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `campaign_id` BIGINT(20) UNSIGNED NOT NULL,
  `user_id` BIGINT(20) UNSIGNED NOT NULL,
  `contact_id` BIGINT(20) UNSIGNED DEFAULT NULL,
  `phone` VARCHAR(80) NOT NULL,
  `normalized_phone` VARCHAR(80) NOT NULL,
  `contact_name` VARCHAR(120) DEFAULT NULL,
  `status` ENUM('pending','queued','sent','failed','skipped_optout','skipped_duplicate','cancelled') NOT NULL DEFAULT 'pending',
  `queue_id` BIGINT(20) UNSIGNED DEFAULT NULL,
  `attempts` INT UNSIGNED NOT NULL DEFAULT 0,
  `error_message` VARCHAR(500) DEFAULT NULL,
  `queued_at` DATETIME DEFAULT NULL,
  `sent_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_crm_campaign_recipient_phone` (`campaign_id`, `normalized_phone`),
  KEY `idx_crm_campaign_recipients_campaign_status` (`campaign_id`, `status`, `id`),
  KEY `idx_crm_campaign_recipients_user_status` (`user_id`, `status`, `queued_at`),
  KEY `fk_crm_campaign_recipients_contact` (`contact_id`),
  CONSTRAINT `fk_crm_campaign_recipients_campaign` FOREIGN KEY (`campaign_id`) REFERENCES `crm_campaigns` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_crm_campaign_recipients_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_crm_campaign_recipients_contact` FOREIGN KEY (`contact_id`) REFERENCES `contacts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
