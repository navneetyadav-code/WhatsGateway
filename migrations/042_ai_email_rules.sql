-- 042_ai_email_rules.sql
-- Idempotent tables for Phase B: Plain-language AI email rules, audit log, and evaluation state.

CREATE TABLE IF NOT EXISTS `ai_email_rules` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `name` varchar(150) NOT NULL,
  `condition_text` text NOT NULL,
  `include_patterns` json NULL DEFAULT NULL,
  `exclude_patterns` json NULL DEFAULT NULL,
  `action_type` enum('archive','label','mark_read','star','important','draft_reply','notify_owner') NOT NULL,
  `action_value` varchar(255) NULL DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `last_evaluated_at` datetime NULL DEFAULT NULL,
  `matched_count` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_email_rules_user_active` (`user_id`, `is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ai_email_rule_audit_log` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `rule_id` bigint(20) unsigned NOT NULL,
  `gmail_message_id` varchar(128) NOT NULL,
  `sender` varchar(255) NULL DEFAULT NULL,
  `subject` varchar(255) NULL DEFAULT NULL,
  `action_type` varchar(32) NOT NULL,
  `status` enum('applied','drafted','notified','skipped','failed') NOT NULL DEFAULT 'applied',
  `detail` varchar(500) NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_email_rule_msg` (`rule_id`, `gmail_message_id`),
  KEY `idx_email_rule_audit_user` (`user_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ai_email_rule_eval_state` (
  `user_id` bigint(20) unsigned NOT NULL,
  `recipient_jid` varchar(128) NULL DEFAULT NULL,
  `recipient_phone` varchar(32) NOT NULL DEFAULT '',
  `last_checked_at` datetime NULL DEFAULT NULL,
  `last_status` enum('idle','running','completed','failed') NOT NULL DEFAULT 'idle',
  `last_processed` int(10) unsigned NOT NULL DEFAULT 0,
  `last_matched` int(10) unsigned NOT NULL DEFAULT 0,
  `last_error` varchar(500) NULL DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
