-- Migration 029: Additive API key scopes, optional expiry, and explicit revocation tracking
-- Split into separate ALTER TABLE statements for TiDB compatibility.

ALTER TABLE `api_keys` ADD COLUMN `scopes` varchar(255) NOT NULL DEFAULT '*' AFTER `status`;
ALTER TABLE `api_keys` ADD COLUMN `expires_at` timestamp NULL DEFAULT NULL AFTER `scopes`;
ALTER TABLE `api_keys` ADD COLUMN `revoked_at` timestamp NULL DEFAULT NULL AFTER `expires_at`;
