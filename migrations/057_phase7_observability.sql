-- 057_phase7_observability.sql
-- Phase 7 observability: per-request latency + method on api_request_logs,
-- and nullable user_id so unauthenticated (401) API attempts can be logged
-- without inventing a sentinel user (NULL = no authenticated tenant; the
-- FK already allows NULL api_key_id, and user-scoped audit queries simply
-- never match these rows).
-- Online safety: ADD COLUMN / ADD INDEX are in-place online DDL on
-- MySQL 8 / MariaDB 10.11; MODIFY user_id to NULL is metadata-only for
-- InnoDB when the type is unchanged. Idempotent under migrate.php
-- (duplicate column 1060 / duplicate key 1061 tolerated).
-- Rollback: DROP INDEX idx_api_request_logs_endpoint_created_duration,
-- DROP COLUMN duration_ms, DROP COLUMN method, and (only after deleting
-- NULL-user rows) MODIFY user_id bigint unsigned NOT NULL.

ALTER TABLE `api_request_logs` MODIFY `user_id` bigint(20) unsigned DEFAULT NULL;
ALTER TABLE `api_request_logs` ADD COLUMN `method` varchar(10) DEFAULT NULL AFTER `endpoint`;
ALTER TABLE `api_request_logs` ADD COLUMN `duration_ms` int(10) unsigned DEFAULT NULL AFTER `status_code`;
ALTER TABLE `api_request_logs` ADD KEY `idx_api_request_logs_endpoint_created_duration` (`endpoint`, `created_at`, `duration_ms`);
