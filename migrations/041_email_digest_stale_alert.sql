-- 041_email_digest_stale_alert.sql
-- Adds one-time stale_alerted_at timestamp for background email digest jobs.

ALTER TABLE `ai_email_digest_jobs`
  ADD COLUMN `stale_alerted_at` datetime NULL DEFAULT NULL AFTER `error_message`;
