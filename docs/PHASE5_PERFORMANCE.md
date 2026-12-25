# Phase 5 — Database & Performance

Evidence date: 2026-12-25. All measurements on a disposable local
MariaDB 10.11 with synthetic data only (100 users; message_queue and
api_request_logs 100k rows, contacts/login_attempts/bot_activity_logs/
baileys_message_store 50k, chat_messages 100k, chat_conversations 20k,
whatsapp_groups 10k). No production queries. Redis remains dropped by
owner decision; MySQL is the source of truth. Benchmark method per
query: 5 warmups, 100 timed `db.execute` runs, p50/p95 reported.
This VM is slow (1.5 shared CPU); treat absolutes as relative only.

## Schema drift (fixed)

- `schema.sql` was missing **33 columns, 10 indexes, 2 FKs** vs the
  migrated schema while the old table-set-only sync check stayed
  green. It is now generated from a fully migrated disposable DB
  (44 tables) and `scripts/check-schema-sync.php` compares tables +
  columns + indexes (negative-probed: dropping one index fails it).
- `scripts/migrate.php` required backticked identifiers, so migration
  045 (`bot_activity_logs`, unquoted) was invisible to its
  ensure-columns/indexes pass and it reported 43 tables. Fixed;
  reports 44.
- `setup.php` applied only migration 001; now applies every migration
  in order (verified fresh: 52 migrations, 44 tables, admin created).
- CloudPanel installer imported schema only; now runs
  `scripts/migrate.php` after `.env` generation and aborts on failure.
- `prod/schema_production.sql` (legacy 13-table bootstrap) is marked
  DEPRECATED; `prod/INSTRUCTIONS.md` points at `schema.sql` + migrate.

## Indexes (migration 056) — EXPLAIN / bench before → after (p50)

| Query | Before | After |
|---|---|---|
| contacts by normalized_phone | idx_contacts_user, 500 rows, 1.88ms | idx_contacts_user_normalized, 1 row, 0.66ms |
| contacts opt-in list | 500 rows filesort-ish, 0.94ms | idx_contacts_user_optin_id, 0.80ms |
| queue claim (per user) | user_created + filesort, 2.01ms | idx_queue_claim (user,status,priority DESC,available,id), no filesort, 0.62ms |
| queue dashboard user+id | filesort, 3.81ms | idx_queue_user_id (non-covering select), 1.40ms |
| distinct due users | priority_tenant scan, 21.0ms | idx_queue_status_user_available + GROUP BY/MIN, 19.7ms |
| chat conversation list | user_last_msg + filesort, 1.17ms | idx_chat_conv_list, 0.73ms |
| chat message cursor | conv_created + filesort, 0.37ms | idx_chat_messages_conv_id, 0.40ms (filesort gone) |
| baileys getMessage | **full scan 49.8k rows, 49.4ms** | tenant-scoped unique lookup, const, 0.35ms |
| login attempts by IP | index scan 48.7k rows, 25.3ms | idx_login_attempts_ip_time, 1 row, 0.33ms |
| api logs blocked count | user_created, 1000 rows, 3.33ms | idx_...(user,status_code,created), 0.32ms |
| bot activity filtered | user_time + filesort, 2.10ms | idx_bot_activity_user_event_status_id, 0.67ms |
| groups list | idx_groups_user + filesort, 1.22ms | idx_groups_user_subject, 0.70ms |

Notes and deliberate non-changes:

- Distinct-users index column order is `(status,user_id,available_at)`,
  not `(status,available_at,user_id)`: the latter measured worse
  (range scan + temporary, p50 26.0ms). The poll query is now
  `GROUP BY user_id HAVING MIN(available_at) <= NOW()` (identical
  semantics).
- `login_attempts (email,attempted_at)` not added: existing
  `(email,ip_address,attempted_at)` already serves email+window in
  ~10 rows.
- `baileys_message_store` needed no new index: the worker now passes
  `user_id` and uses the existing unique key. This also closes a
  cross-tenant message-id collision leak; the in-memory store key is
  `user:remote:id`.
- One reversible redundant-drop batch (rollback SQL in the migration
  header): prefix/duplicate indexes on contacts, whatsapp_auth_keys,
  whatsapp_groups, meta_templates, ai_email_digest_items,
  user_oauth_connectors, and three overlapping queue indexes
  superseded by claim/distinct. Lease-cleanup and queue-stats
  EXPLAINs verified after the drop; re-running migrate does not
  resurrect them. InnoDB index DDL is online; still run in a
  low-traffic window on large tables.

## Transactions / locking

- `public/api/chat/send.php`: conversation + message + queue +
  idempotency-complete in one PDO transaction; rollback +
  `idempotency_fail` on error.
- `markMessageSent`/`markMessageFailed`: queue + log + chat writes in
  one connection transaction; webhook only after commit
  (fault-injection tested).
- Digest snapshot: a mysql2 Pool has no `beginTransaction`, so the
  old guard silently ran untransacted in production. Now borrows a
  connection; inner saves rethrow (missing-table stays non-fatal);
  digest items insert chunked 100/statement.
- Contact upsert: per-(tenant,normalized) `GET_LOCK` serializes
  same-contact writes. `UNIQUE(user_id,normalized_phone)` is deferred
  until `scripts/report-contact-duplicates.php` (read-only, counts
  only) shows zero duplicate groups on the target DB — adding it over
  existing duplicates would fail the migration.
- Media `reference_count`: atomic decrement-if->1 / delete-if-<=1,
  tenant-scoped; only the final transition deletes the file.
- Priority normalize/reorder: `SELECT ... FOR UPDATE`; batched
  renumber owns a transaction when the caller has none.

## Pooling

- API auth `last_used_at` write throttled to a conditional
  >5-minute update (auth itself is never cached; revoked keys fail
  on the next request).
- Worker pool (`worker/db-pool.mjs`): default limit 5→10
  (`DB_POOL_LIMIT`, clamp 1..50), `queueLimit` 100 (reject instead of
  unbounded driver queue), connect timeout 10s, idle reaping,
  throttled pool-saturation warning.
- PHP PDO `ATTR_TIMEOUT` (`DB_CONNECT_TIMEOUT`, default 5s).
  Persistent PDO deliberately not enabled (session/tx leakage risk
  under FPM, unproven).
- Synthetic: PDO connect+SELECT 1 p50 0.40ms; warm auth lookup
  p50 0.14ms.

## Memory bounds

Shared bounded TTL/LRU (`worker/bounded-cache.mjs`) backs: greeting
cache (5000 senders/30m, greetedSessions cap 20), training examples
(500 tenants/5m + `invalidateTrainingExamples`), anti-bot cookie jar
(500 domains/20h), AI/tool budget trackers (10k users/window),
baileys memory store (2000/15m), recipient lookup + in-flight
(5000; per-entry 24h exists / 15m not-exists). Idle disconnected
session shells are evicted on queue poll (connected/sleeping/running
never). Soak tests: 50k greeting senders, 20k budget users, 10k
message-store entries all stay capped.

## Queue throughput

- Global FIFO runner semaphore (`QUEUE_MAX_RUNNERS`, default 50)
  bounds per-user runners against the 10-connection pool.
- Per-user pacing unchanged: `SEND_DELAY_MS=2500` ⇒ anti-ban ceiling
  ≈24 msgs/min/user; cap 50 with pacing ⇒ ≈1200 msgs/min aggregate.
  Raise the cap only with pool headroom.
- Synthetic 100 users × 10 msgs, 10ms fake socket, pacing 0:
  cap 5 → 25.8k msgs/min, cap 10 → 51.7k, cap 20 → 103k,
  cap 100 → 470k. FIFO start order and cap verified in tests.
- Batch claim per user deliberately not done: claim p50 is 0.62ms
  vs 2.5s pacing; batching would only hold leases longer.
- Reminders due batch 20→100/poll (per-row atomic claim unchanged).
- Email-rule poll concurrency 4 (clamp 1..5); fair
  `last_checked_at` order preserved; Phase 4 claims keep
  exactly-once. Applied-audit inserts stay per-match because the
  insert itself is the claim; skipped rows were already batched.
- Receipt batches dedupe by provider id (read > delivered) and apply
  at concurrency 5. Group stale-delete is chunked IN (≤401 params),
  no unbounded NOT IN.

## Cache freshness contract

| Cache | Bound | Invalidation |
|---|---|---|
| Inbound config (settings/keys) | 5s TTL (env, clamp 60s) | expiry only |
| Caller role | **10s hard cap** | expiry only |
| Training examples | 5m TTL, 500 tenants | `invalidateTrainingExamples` in-process; PHP saves visible ≤5m |
| Groups (DB cache) | `GROUPS_MAX_AGE_SECONDS` 3600 | stale flag + age in API response; stale+connected triggers live re-sync, flagged-cache fallback |
| Recipient lookup | 5000 entries | 24h exists / 15m not-exists per entry |
| Greeting | 5000 senders / 30m | expiry/LRU |
| API-key auth / roles | **never cached** | DB every request |

## Deferred / risks

- `VALUES()` in ON DUPLICATE KEY UPDATE: kept. The alias replacement
  syntax is a parse error on MariaDB 10.11 (verified); `VALUES()`
  works on MySQL 8 and MariaDB. Revisit if the stack goes MySQL-only.
- Homepage base64 images (home.php ~1.24MB, 15 data images):
  externalizing is a visual-change risk; deferred to the frontend
  phase. Small logo slots now use the locked Bubble Click SVG
  (743B vs 651KB/114KB PNGs); compression + asset expiry added to
  `public/.htaccess` (IfModule-guarded; live effect depends on
  server modules).
- WebP upload/avatar conversion and DOM-filter debounce: unchanged
  (partial in tracker), frontend phase.
- Migration 056 on a large production queue table: online DDL, but
  schedule in a low-traffic window and take the Phase 1 pre-deploy
  backup first.
