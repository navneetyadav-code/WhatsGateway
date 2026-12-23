-- 049_user_avatar.sql — profile photo (small re-encoded JPEG data URI).
-- Idempotent: safe to run multiple times on MySQL/TiDB.
SET @col_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'avatar_data');
SET @ddl = IF(@col_exists = 0,
  "ALTER TABLE `users` ADD COLUMN `avatar_data` MEDIUMTEXT NULL",
  'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
