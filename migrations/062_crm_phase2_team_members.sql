-- 062_crm_phase2_team_members.sql
-- CRM Phase 2 step 2: tenant-scoped team members with roles
-- (owner / supervisor / agent), invite by email (existing user or
-- pending invite with hashed token), deactivate/reactivate, and remove.
-- Primary workspace owner remains users.id = tenant_user_id implicitly,
-- so existing logins and workspace modes are unchanged and no backfill
-- is required.
-- Idempotent under migrate.php (duplicate table/index tolerated).
-- Rollback: DROP TABLE crm_team_members;

CREATE TABLE IF NOT EXISTS `crm_team_members` (
  `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_user_id` BIGINT(20) UNSIGNED NOT NULL,
  `member_user_id` BIGINT(20) UNSIGNED DEFAULT NULL,
  `email` VARCHAR(190) NOT NULL,
  `display_name` VARCHAR(120) DEFAULT NULL,
  `role` ENUM('owner','supervisor','agent') NOT NULL DEFAULT 'agent',
  `status` ENUM('pending','active','deactivated') NOT NULL DEFAULT 'pending',
  `invite_token_hash` CHAR(64) DEFAULT NULL,
  `invite_expires_at` DATETIME DEFAULT NULL,
  `invited_by` BIGINT(20) UNSIGNED DEFAULT NULL,
  `accepted_at` DATETIME DEFAULT NULL,
  `deactivated_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_crm_team_tenant_email` (`tenant_user_id`, `email`),
  KEY `idx_crm_team_tenant_status` (`tenant_user_id`, `status`, `role`),
  KEY `idx_crm_team_member_status` (`member_user_id`, `status`),
  KEY `idx_crm_team_email_status` (`email`, `status`),
  KEY `idx_crm_team_invite_hash` (`invite_token_hash`),
  CONSTRAINT `fk_crm_team_tenant` FOREIGN KEY (`tenant_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_crm_team_member` FOREIGN KEY (`member_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
