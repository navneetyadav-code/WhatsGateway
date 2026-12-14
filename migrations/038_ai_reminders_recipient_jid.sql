-- 038_ai_reminders_recipient_jid.sql
-- Stores the originating WhatsApp JID (e.g. phone@s.whatsapp.net or id@lid) on each reminder
-- so fired reminders always return to the exact chat that created them.
-- scripts/migrate.php ignores MySQL error 1060 (duplicate column) for idempotency.

ALTER TABLE `ai_reminders`
  ADD COLUMN `recipient_jid` varchar(128) NULL DEFAULT NULL AFTER `recipient_phone`;
