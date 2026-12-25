-- 058_contact_profile_picture_cache.sql
-- WhatsApp DP (profile picture) cache for contacts. The worker refreshes
-- stale rows in the background (never on page load): profile_picture_url
-- holds the last fetched WhatsApp CDN URL, profile_picture_checked_at is
-- when it was last checked. URL NULL + checked_at set = negative cache
-- (no DP / privacy-hidden), refreshed on a shorter TTL than a hit.
-- Tenant-scoped by the row itself (user_id); deleting the contact deletes
-- the cache, and a number change creates a new contact row (unique
-- user_id+phone), so stale DPs never follow a changed number.
-- Idempotent under migrate.php (duplicate column 1060 tolerated).
-- Rollback: DROP COLUMN profile_picture_url, DROP COLUMN
-- profile_picture_checked_at.

ALTER TABLE `contacts` ADD COLUMN `profile_picture_url` TEXT DEFAULT NULL AFTER `notes`;
ALTER TABLE `contacts` ADD COLUMN `profile_picture_checked_at` DATETIME DEFAULT NULL AFTER `profile_picture_url`;
