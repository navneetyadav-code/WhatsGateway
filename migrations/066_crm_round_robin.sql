-- 066_crm_round_robin.sql
-- CRM Phase 3 step 2 (Round-robin assignment settings): tenant-scoped
-- toggle and rotation pointer for deterministic round-robin conversation
-- assignment. One row per tenant workspace (users.id).
-- Note: 065 is reserved for Muse campaigns.
-- PRIMARY KEY (`user_id`) indexes `fk_crm_assign_settings_user`.
-- Idempotent under migrate.php (CREATE TABLE IF NOT EXISTS).
-- Rollback: DROP TABLE IF EXISTS `crm_assignment_settings`;

CREATE TABLE IF NOT EXISTS `crm_assignment_settings` (
  `user_id` BIGINT(20) UNSIGNED NOT NULL,
  `round_robin_enabled` TINYINT(1) NOT NULL DEFAULT 0,
  `last_assigned_member_user_id` BIGINT(20) UNSIGNED DEFAULT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`),
  KEY `idx_crm_assign_settings_last_member` (`last_assigned_member_user_id`),
  CONSTRAINT `fk_crm_assign_settings_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
