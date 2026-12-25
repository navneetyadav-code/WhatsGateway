# Observability & reliability (Phase 7)

No OpenTelemetry, no Redis (owner-dropped). The cheap 80%: request_id
(Phase 4) + duration_ms + windowed percentiles + an internal metrics
endpoint + health probes an external monitor can alert on.

## Request latency
- Migration `057_phase7_observability.sql` adds `method` and
  `duration_ms` to `api_request_logs`, index
  `(endpoint, created_at, duration_ms)`, and makes `user_id` nullable so
  unauthenticated 401 attempts are logged with NULL user/key (no sentinel
  tenant). `log_api_request()` captures duration from
  `REQUEST_TIME_FLOAT` (null under CLI rather than a fake 0), sanitises
  `error_message` (500-char cap, secret-shaped values stripped, phone
  digit runs masked to last 4), and informational strings are no longer
  stored as errors.
- Percentiles are nearest-rank p50/p95/p99 per endpoint over 1h / 24h /
  7d windows with windowed error rates (`status_code >= 400`). Fewer
  than 30 samples → percentiles are null with `insufficient_data`
  instead of a meaningless p99. Sample fetch is capped at the newest
  50k rows per window.
- The audit page shows the tenant-scoped table plus method/duration per
  request and webhook terminal rates. Message `sentRate`/`failureRate`
  are now terminal-only (sent/delivered/read vs failed); queued and
  processing no longer dilute the failure rate during a backlog.

## Metrics endpoint (internal only)
`GET /api/metrics.php` with header `X-Metrics-Token: <token>` (or
`Authorization: Bearer <token>`). Token is `METRICS_TOKEN` when set,
otherwise the existing `WORKER_TOKEN`. Wrong/missing token → 401.
Returns: DB ping ms, message/webhook queue depth, dead-letter counts,
oldest pending age, stuck-processing count (lock > 10 min), per-endpoint
latency/error windows, webhook terminal rates, worker runtime metrics
(rss/heap/uptime/sessions/event-loop delay from the token-gated worker
`GET /metrics`), version/build. Global counts only — no tenant data.

## Health probes
- `GET /api/health.php?probe=liveness` — process up only, no DB/worker
  dependency; safe for frequent container liveness probes.
- `GET /api/health.php` or `?probe=readiness` — full check (DB schema,
  worker, backup staleness, queue counts, DB ping ms, version/build).
  Default behaviour is unchanged from before Phase 7.
- Worker `GET /health?probe=liveness` mirrors the split.

## Logging hygiene
- PHP `log_json()` redacts sensitive keys and sanitises every string
  value (secrets stripped, phones masked to last 4, 500-char cap).
  Callers pass operational keys only (ids, counts, statuses, durations)
  — an allowlist discipline, with redaction as the safety net.
- Worker pino redact paths cover authorization/worker-token/api keys/
  passwords/secrets/tokens/phone/recipient/body/payload/jid/email/
  cookie (Phase 4, extended Phase 7).
- Retention: `scripts/backup_and_clean.php` →
  `DatabaseMaintenance::purgeExpiredRecords()` purges api_request_logs,
  webhook deliveries/queue terminal rows and terminal message_queue
  rows older than the retention window (default 30 days; login attempts
  7 days). Schedule it daily from cron/systemd on the server alongside
  the backup job; it is not wired into the repo's runtime by design
  (server-only automation stays on the server).

## Alert thresholds (starter — tune after a 1–2 week baseline)
| Signal | Source | Starter alert |
|---|---|---|
| Readiness health | external uptime check on `/api/health.php` every 1–5 min | 2 consecutive non-200 |
| Liveness | container probe `?probe=liveness` | restart after 3 failures |
| API p95 (24h, n≥30) | metrics `api.endpoints_by_window` | > 2,000 ms sustained 15 min |
| API error rate (1h) | metrics | > 5% with ≥ 100 requests |
| Message queue depth | metrics `queues.message.depth` | > 500 for 15 min |
| Oldest pending age | metrics `oldest_pending_age_seconds` | > 900 s |
| Stuck processing | metrics `stuck_processing` | > 0 for 10 min |
| Webhook dead-letter | metrics `queues.webhook.dead_letter` | any increase in 1h |
| Message failure rate (terminal) | overview/stats | > 10% with ≥ 50 terminal |
| DB ping | metrics/health `ping_ms` | > 250 ms sustained |
| Worker rss / event-loop p95 | worker metrics | rss > 80% of container limit; loop p95 > 100 ms |
| Backup staleness | health `backup` | already degrades readiness when enabled |

External uptime alerting: point any uptime monitor (UptimeRobot,
Healthchecks, Better Stack, …) at the readiness URL and alert on
non-200; keep the metrics endpoint token out of the monitor (health
needs no token, metrics does). DLQ alerting is via the metrics scrape
above — there is no in-repo paging integration.

## Deferred triggers
OpenTelemetry tracing: multi-user CRM traffic / cross-service debugging
pain. Redis: dropped by owner, do not reintroduce. Circuit breakers
beyond the LLM provider: only if reconnect/DB/tool-HTTP storms are
observed in the metrics above.
