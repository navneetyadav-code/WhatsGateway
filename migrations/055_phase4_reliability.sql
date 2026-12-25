-- 055_phase4_reliability.sql
-- Phase 4 functional/reliability hardening (additive only):
--  * Baileys session lease fencing epoch (whatsapp_sessions.lease_epoch)
--  * Idempotency request hash + request-id propagation on queue rows
--  * Email-rule claim-before-act audit state (processing/claim_token)
--  * Per-user email-rule evaluation claim (eval_state claim columns)
--  * Generic API idempotency claims for mutating endpoints
-- Deploy order: run scripts/migrate.php before restarting PHP/worker.

ALTER TABLE `whatsapp_sessions`
  ADD COLUMN `lease_epoch` bigint(20) unsigned NOT NULL DEFAULT 0 AFTER `lease_expires_at`;

ALTER TABLE `message_queue`
  ADD COLUMN `request_hash` char(64) DEFAULT NULL AFTER `idempotency_key`;

ALTER TABLE `message_queue`
  ADD COLUMN `request_id` varchar(64) DEFAULT NULL AFTER `request_hash`;

ALTER TABLE `message_queue`
  ADD KEY `idx_message_queue_request_id` (`request_id`);

ALTER TABLE `webhook_queue`
  ADD COLUMN `request_id` varchar(64) DEFAULT NULL AFTER `event`;

ALTER TABLE `ai_email_rule_audit_log`
  MODIFY COLUMN `status` enum('applied','drafted','notified','skipped','failed','processing') NOT NULL DEFAULT 'applied';

ALTER TABLE `ai_email_rule_audit_log`
  ADD COLUMN `claim_token` varchar(64) DEFAULT NULL AFTER `detail`;

ALTER TABLE `ai_email_rule_audit_log`
  ADD COLUMN `claimed_at` datetime DEFAULT NULL AFTER `claim_token`;

ALTER TABLE `ai_email_rule_audit_log`
  ADD COLUMN `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp() AFTER `created_at`;

ALTER TABLE `ai_email_rule_audit_log`
  ADD KEY `idx_email_rule_audit_claim` (`status`, `claimed_at`);

-- Tenant-scope the audit dedup key: (rule_id, gmail_message_id) alone
-- let one tenant's row block another tenant's claim for the same pair.
ALTER TABLE `ai_email_rule_audit_log`
  DROP INDEX `uq_email_rule_msg`;

ALTER TABLE `ai_email_rule_audit_log`
  ADD UNIQUE KEY `uq_email_rule_user_msg` (`user_id`, `rule_id`, `gmail_message_id`);

ALTER TABLE `ai_email_rule_eval_state`
  ADD COLUMN `claim_token` varchar(64) DEFAULT NULL AFTER `last_error`;

ALTER TABLE `ai_email_rule_eval_state`
  ADD COLUMN `claim_expires_at` datetime DEFAULT NULL AFTER `claim_token`;

CREATE TABLE IF NOT EXISTS `api_idempotency_keys` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `endpoint` varchar(80) NOT NULL,
  `idempotency_key` varchar(128) NOT NULL,
  `request_hash` char(64) NOT NULL,
  `status` enum('processing','completed','failed') NOT NULL DEFAULT 'processing',
  `response_status` int(10) unsigned DEFAULT NULL,
  `response_body` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`response_body`)),
  `resource_id` varchar(64) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_api_idempotency_user_endpoint_key` (`user_id`, `endpoint`, `idempotency_key`),
  KEY `idx_api_idempotency_updated` (`updated_at`),
  CONSTRAINT `fk_api_idempotency_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
