-- Migration 029: Additive API key scopes, optional expiry, and explicit revocation tracking
-- Backward-compatible: existing keys default to scopes='*' (full access) and expires_at=NULL (no expiry).

ALTER TABLE `api_keys`
    ADD COLUMN `scopes` varchar(255) NOT NULL DEFAULT '*' AFTER `status`,
    ADD COLUMN `expires_at` timestamp NULL DEFAULT NULL AFTER `scopes`,
    ADD COLUMN `revoked_at` timestamp NULL DEFAULT NULL AFTER `expires_at`;
