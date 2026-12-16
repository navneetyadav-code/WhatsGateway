-- 048_user_timezone.sql
-- Per-user timezone for displaying timestamps (storage stays UTC).
-- Idempotent: safe to run multiple times on MySQL/TiDB.
SET @col_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'timezone');
SET @ddl = IF(@col_exists = 0,
  "ALTER TABLE `users` ADD COLUMN `timezone` VARCHAR(64) NOT NULL DEFAULT 'Asia/Kolkata'",
  'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
SET @col2_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'timezone_set');
SET @ddl2 = IF(@col2_exists = 0,
  "ALTER TABLE `users` ADD COLUMN `timezone_set` TINYINT(1) NOT NULL DEFAULT 0",
  'SELECT 1');
PREPARE stmt2 FROM @ddl2;
EXECUTE stmt2;
DEALLOCATE PREPARE stmt2;
UPDATE `users` SET `timezone` = 'Asia/Kolkata' WHERE `timezone` IS NULL OR `timezone` = '';
