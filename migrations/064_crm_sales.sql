-- 064_crm_sales.sql
-- CRM Phase 3 step 1 (Sales Management): tenant-scoped deals pipeline
-- and follow-up tasks linked optionally to contacts and deals.
-- Default deal stages are defined in CrmDealsRepository::STAGES
-- ('new', 'qualified', 'proposal', 'won', 'lost') so stages remain
-- configurable in code without altering the table definition.
-- Every row is strictly scoped by user_id (tenant workspace owner id).
-- Idempotent under migrate.php (CREATE TABLE IF NOT EXISTS).
-- Rollback:
--   DROP TABLE IF EXISTS `crm_tasks`;
--   DROP TABLE IF EXISTS `crm_deals`;

CREATE TABLE IF NOT EXISTS `crm_deals` (
  `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT(20) UNSIGNED NOT NULL,
  `title` VARCHAR(160) NOT NULL,
  `contact_phone` VARCHAR(80) DEFAULT NULL,
  `contact_name` VARCHAR(120) DEFAULT NULL,
  `value` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `currency` CHAR(3) NOT NULL DEFAULT 'INR',
  `stage` VARCHAR(32) NOT NULL DEFAULT 'new',
  `expected_close_date` DATE DEFAULT NULL,
  `assignee_user_id` BIGINT(20) UNSIGNED DEFAULT NULL,
  `created_by` BIGINT(20) UNSIGNED DEFAULT NULL,
  `notes` TEXT DEFAULT NULL,
  `closed_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_crm_deals_user_stage` (`user_id`, `stage`, `expected_close_date`),
  KEY `idx_crm_deals_user_assignee` (`user_id`, `assignee_user_id`, `stage`),
  KEY `idx_crm_deals_user_phone` (`user_id`, `contact_phone`),
  KEY `idx_crm_deals_user_created` (`user_id`, `created_by`),
  CONSTRAINT `fk_crm_deals_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `crm_tasks` (
  `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT(20) UNSIGNED NOT NULL,
  `deal_id` BIGINT(20) UNSIGNED DEFAULT NULL,
  `title` VARCHAR(200) NOT NULL,
  `contact_phone` VARCHAR(80) DEFAULT NULL,
  `due_date` DATE DEFAULT NULL,
  `priority` ENUM('low','normal','high') NOT NULL DEFAULT 'normal',
  `status` ENUM('open','done') NOT NULL DEFAULT 'open',
  `assignee_user_id` BIGINT(20) UNSIGNED DEFAULT NULL,
  `created_by` BIGINT(20) UNSIGNED DEFAULT NULL,
  `notes` TEXT DEFAULT NULL,
  `completed_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_crm_tasks_user_status_due` (`user_id`, `status`, `due_date`),
  KEY `idx_crm_tasks_user_assignee` (`user_id`, `assignee_user_id`, `status`, `due_date`),
  KEY `idx_crm_tasks_user_deal` (`user_id`, `deal_id`),
  KEY `idx_crm_tasks_user_phone` (`user_id`, `contact_phone`),
  KEY `idx_crm_tasks_user_created` (`user_id`, `created_by`),
  CONSTRAINT `fk_crm_tasks_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_crm_tasks_deal` FOREIGN KEY (`deal_id`) REFERENCES `crm_deals` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
