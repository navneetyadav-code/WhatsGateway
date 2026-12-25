-- 056_phase5_performance_indexes.sql
-- Phase 5 DB performance: justified composite indexes + one reversible
-- redundant-index drop batch. Evidence: EXPLAIN + benchmark on a
-- synthetic disposable MariaDB (100 users; contacts 50k, queue 100k,
-- chat_messages 100k, api_request_logs 100k, login_attempts 50k,
-- bot_activity_logs 50k, baileys_message_store 50k, groups 10k).
-- Before: baileys lookup full scan 49.8k rows (~49ms p50), login by IP
-- index scan 48.7k rows (~25ms), queue claim/dashboard filesort over
-- the tenant's 1k rows, distinct queue users 43k-row index scan (~21ms).
-- Online safety: InnoDB ADD/DROP INDEX is in-place online DDL on
-- MySQL 8 / MariaDB 10.11 (no table copy, concurrent DML allowed);
-- run scripts/migrate.php in a low-traffic window anyway on large
-- tables. Idempotent under migrate.php (duplicate-key 1061 and
-- drop-of-absent 1091 are tolerated), so a partial apply can re-run.
-- Rollback (drops only): re-add idx_contacts_user (user_id),
-- idx_auth_keys_user (user_id), idx_groups_user (user_id),
-- idx_digest_items_user (user_id,item_number),
-- idx_meta_templates_user (user_id),
-- idx_user_oauth_status (user_id,provider,status),
-- idx_message_queue_worker (status,available_at,locked_at),
-- idx_message_queue_worker_priority (status,priority,available_at,locked_at),
-- idx_queue_priority_tenant (status,user_id,priority,available_at,id).
-- Every dropped index is a prefix/duplicate of a remaining index
-- (FK prefixes included) or superseded by the claim/distinct indexes
-- below; EXPLAIN after the batch is recorded in docs/PHASE5_PERFORMANCE.md.
-- Deliberately NOT added: login_attempts (email,attempted_at) -- the
-- existing (email,ip_address,attempted_at) already serves email+window
-- in ~10 rows; a second email index is write cost for no read win.
-- baileys_message_store needs no new index: the worker now passes
-- user_id and uses the existing unique (user_id,remote_jid,message_id).

-- Contacts: normalized-phone lookup + opt-in list/count ordered by id.
ALTER TABLE `contacts` ADD KEY `idx_contacts_user_normalized` (`user_id`, `normalized_phone`);
ALTER TABLE `contacts` ADD KEY `idx_contacts_user_optin_id` (`user_id`, `opt_in`, `id`);

-- Queue claim: equality (user,status), then priority DESC /
-- available_at ASC / id ASC exactly matches claimNextMessage ORDER BY.
ALTER TABLE `message_queue` ADD KEY `idx_queue_claim` (`user_id`, `status`, `priority` DESC, `available_at`, `id`);
-- Queue dashboard recent/paginate: user + id DESC.
ALTER TABLE `message_queue` ADD KEY `idx_queue_user_id` (`user_id`, `id`);
-- Distinct users with due queued work (processQueueOnce poll).
-- (status,user_id,available_at), not (status,available_at,user_id):
-- measured on the synthetic set, the available-first order forced a
-- range scan + temporary (p50 26.0ms) while user-second lets the
-- GROUP BY user_id / MIN(available_at) poll walk per-user groups
-- (p50 19.9ms; before-migration distinct scan was 21.0ms).
ALTER TABLE `message_queue` ADD KEY `idx_queue_status_user_available` (`status`, `user_id`, `available_at`);

-- Chat conversation list: user+status filter, pinned/last-message order.
ALTER TABLE `chat_conversations` ADD KEY `idx_chat_conv_list` (`user_id`, `status`, `is_pinned`, `last_message_at`, `id`);
-- Chat message cursor paging by conversation + id.
ALTER TABLE `chat_messages` ADD KEY `idx_chat_messages_conv_id` (`conversation_id`, `id`);

-- Login throttling by IP + window (email path already indexed).
ALTER TABLE `login_attempts` ADD KEY `idx_login_attempts_ip_time` (`ip_address`, `attempted_at`);

-- API audit blocked-count (user + status_code) with time range.
ALTER TABLE `api_request_logs` ADD KEY `idx_api_request_logs_user_status_created` (`user_id`, `status_code`, `created_at`);

-- Bot activity filtered list + distinct event types per user.
ALTER TABLE `bot_activity_logs` ADD KEY `idx_bot_activity_user_event_status_id` (`user_id`, `event_type`, `status`, `id`);

-- Groups list ordered by subject per user.
ALTER TABLE `whatsapp_groups` ADD KEY `idx_groups_user_subject` (`user_id`, `subject`, `group_jid`);

-- Redundant batch (see rollback above). Prefixes of unique keys:
ALTER TABLE `contacts` DROP INDEX `idx_contacts_user`;
ALTER TABLE `whatsapp_auth_keys` DROP INDEX `idx_auth_keys_user`;
ALTER TABLE `whatsapp_groups` DROP INDEX `idx_groups_user`;
ALTER TABLE `meta_templates` DROP INDEX `idx_meta_templates_user`;
-- Exact duplicate of the unique key:
ALTER TABLE `ai_email_digest_items` DROP INDEX `idx_digest_items_user`;
-- Unique (user_id,provider) already returns at most one row; the
-- status column adds nothing to the connected-check lookup:
ALTER TABLE `user_oauth_connectors` DROP INDEX `idx_user_oauth_status`;
-- Overlapping queue indexes superseded by idx_queue_claim +
-- idx_queue_status_user_available (claim/distinct/lease-cleanup
-- EXPLAINs verified after the drop):
ALTER TABLE `message_queue` DROP INDEX `idx_message_queue_worker`;
ALTER TABLE `message_queue` DROP INDEX `idx_message_queue_worker_priority`;
ALTER TABLE `message_queue` DROP INDEX `idx_queue_priority_tenant`;
