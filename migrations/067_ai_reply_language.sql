-- 067_ai_reply_language.sql
-- Per-user AI reply language: auto (match user) | en | hinglish | hi.
-- Worker resolveLocale() precedence: this setting > WG_LOCALE env > detect.
-- Idempotent under migrate.php (duplicate column tolerated).
-- Rollback: ALTER TABLE ai_agent_settings DROP COLUMN reply_language;

ALTER TABLE `ai_agent_settings` ADD COLUMN `reply_language` VARCHAR(16) NOT NULL DEFAULT 'auto';
