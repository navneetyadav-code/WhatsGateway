# Phase 4 reliability: pagination, idempotency, fencing, shutdown, logging, health

Deploy order: run `php scripts/migrate.php` (migration
`055_phase4_reliability`) **before** restarting PHP or the worker.
Set `APP_VERSION` and `BUILD_SHA` in the environment so health
endpoints and logs identify the build. Several worker/PHP paths have
pre-055 fallbacks, but the guarantees below assume 055 is applied.

## Pagination (every list bounded, truncation detectable)

| Surface | Params | Default / clamp | Response |
|---|---|---|---|
| Contacts dashboard | `?p=&q=&opt_in=&tab=` | 50/page, page clamped to last | total badge, pager, GET search |
| `GET api/groups.php` | `limit, offset, search\|q` | 100 / max 250 | `total, limit, offset, has_more, next_offset` (+ legacy `count` = page rows) |
| `GET api/memory.php` list | `limit, offset` | 100 / max 250 | `total_memories, total_training, has_more, next_offset` |
| Chat conversations | `limit, offset, search` | 50 / max 200 | `total, has_more, next_offset` |
| Chat messages | `after_id` (poll newer), `before_id` (older history), `limit` | 50 / max 200 | `pagination {has_more, oldest_id, newest_id, next_before_id}` |
| Meta templates | `limit, after, before` (opaque cursors) | 100 / max 250 | real cursors, `has_more`, `has_previous`; invalid cursor = 400 |
| Message composer contacts | typeahead `api/contacts.php?limit=20&q=` | 20 | no unbounded dropdown |
| Dashboard groups/memory/chatbot/tools/credentials | server-bounded | 60–250 | truncation notices where applicable |
| Worker cached/live groups | — | 250 | `total, truncated` |

Chat messages with no cursor keep the legacy "latest page" semantics
so existing polling clients do not break; use `before_id` to walk
older history and `after_id` to poll for newer messages.

## Idempotency

CRM integrators and new API keys **must** send an `Idempotency-Key`
header (≤128 chars) on mutating calls: `api/send.php`, Meta messages,
`api/chat/send.php`, training save (`api/memory.php`
`action=save_training`), AI-key save
(`api/credentials/save-ai-key.php`). Enforcement is phased: send
currently returns a `warnings` field when the key is missing instead
of rejecting; hard enforcement for new keys is an owner decision.

Semantics everywhere:

- Same key + same request → replay. Send/Meta replays report the
  **actual** message `status` and `provider_message_id`, plus
  `idempotent_replay: true`. Generic endpoints replay the stored
  response body/status.
- Same key + different request (canonical SHA-256 request hash
  mismatch) → **409**.
- Same key still processing → **409** (retry later); failed or
  stale (>10 min) claims may be reclaimed.
- Legacy queue rows without a stored hash accept replay and are
  backfilled.
- Stored generic response bodies never contain secrets; credential
  requests are hashed (SHA-256 only).

## Queue fencing and dead letters

Message/webhook completions require `status='processing' AND
locked_by=<claim owner>`; a stale owner gets 0 rows, logs, and skips
all side effects (logs, webhooks, delivery records, chat sync).
Receipt-advanced rows (`delivered`/`read`) still get provider fields
filled without downgrading status or re-emitting events.

Dashboard → Queue shows dead-letter counts (webhook `dead_letter` +
failed messages), the latest tenant-scoped DLQ jobs, single replay
and replay-all (max 100, oldest first). Replay resets attempts and
locks; it never touches another tenant's jobs.

## Baileys session fencing

`whatsapp_sessions.lease_epoch` increments on every takeover
(same-owner renewal keeps it). Session-record writes and auth-state
DB sync are fenced by `locked_by + lease_epoch`; the 10s heartbeat
renews with the epoch and **self-fences** (destroys the socket) after
2 consecutive renewal failures. A missing session row is provisioned
and claimed. `destroySocket` no longer deletes the active queue
runner — the runner removes itself when finished, so a second runner
cannot start mid-send.

Residual risk: auth-state fencing is check-then-write, not atomic; a
takeover landing between check and upsert can interleave one batch.
The stale worker self-fences within two heartbeats and later writes
are rejected.

## Email rules claim-before-act

- In-process per-user guard plus a DB eval claim
  (`claim_token`/`claim_expires_at`, 10 min) — one evaluator per user
  across processes; expired claims are reclaimed.
- Each matched (rule, Gmail message) pair inserts a `processing`
  audit row before acting (unique `(user_id, rule_id,
  gmail_message_id)`); fresh claims and final rows block duplicates,
  `failed`/stale-processing rows are reclaimed, completion is fenced
  by claim token. A crash leaves a fresh claim that blocks retry
  until the TTL, then exactly one reclaim acts.
- Owner notifications/drafts use deterministic idempotency keys
  `email-rule:{rule}:{gmail}:{action}` and deterministic draft action
  codes, so crash-replay cannot double-send or double-draft.
- Polling is fair: `ORDER BY last_checked_at IS NOT NULL,
  last_checked_at ASC, user_id ASC LIMIT 20` rotates users.

## Graceful shutdown

SIGTERM/SIGINT: close HTTP server → stop pollers/intervals (queue,
webhook, reminders, digest, email rules, retention, heartbeats) →
flush debouncer (2s bound) → drain queue runners + webhook
deliveries (10s deadline) → sync auth/creds → release leases →
`db.end()` → exit 0. A second signal forces exit 1.
`uncaughtException`/`unhandledRejection` run the same sequence and
exit nonzero. A hung send cannot block shutdown past the deadline;
its completion is fenced if another worker reclaims the job.

## Structured logging and request IDs

- `X-Request-Id`: accepted when 8–64 chars of `[A-Za-z0-9._-]`,
  otherwise generated; always returned on JSON responses (PHP + worker).
- The ID is stored on `message_queue`/`webhook_queue` rows and in
  queue payloads; `api_request_logs` uses the same ID.
- Worker pino: base `service/worker_id/version/build_sha`, redact
  paths for authorization, worker token, API keys, passwords,
  secrets, phone/recipient/body/payload; per-request child logger
  (`req.log`). Modules without an injected logger use a structured
  JSON fallback (`worker/structured-log.mjs`); no `console.*` remains
  in worker hot paths.
- PHP `log_json(level, event, context)`: JSON line with timestamp,
  service, request_id, version/build; sensitive keys redacted, long
  strings truncated. All former `error_log` sites migrated; SMTP
  logs no longer include recipient addresses or server responses.
- Never log message bodies, phone numbers or secrets — redaction is
  a safety net, not a licence.

## Health and version

Both `GET api/health.php` and worker `GET /health` expose
`version` (`APP_VERSION`), `build_sha` (`BUILD_SHA`),
`schema_version` (latest `schema_migrations.version`), `queues`
(global message queued/processing/failed + webhook
queued/processing/dead_letter counts — no tenant data), and
`request_id`. Worker also exposes `uptime_seconds` (PHP under FPM
has no process uptime, so it reports `null`). Required-table lists
are identical on both sides (20 tables, parity-tested); missing
table names are hidden in production. Schema/count checks are
cached 60s on both sides so probes cannot amplify into scans.
