# Deferred Infrastructure — Phase 8

Date: 2026-12-25. Branch: `private-deploy` (local stack, unpushed at time of
writing; remote still `491ee9d`).

This document records infrastructure that was deliberately **not** built during
the production-hardening program, why, and the measurable trigger that should
reopen each item. Nothing here is a silent omission: every item below maps to
a `[deferred]` line in `HARDENING_PROGRESS.md` (Phase 8) and, where relevant,
to the original 32-item production-readiness audit.

## Current scale evidence (why deferral is correct today)

- Single Oracle VM deployment (`whatsgateway.duckdns.org`), one PHP/Apache
  app, one Node Baileys worker, one MySQL database. No second instance exists.
- Live health check 2026-12-25 (unauthenticated, read-only): HTTP 200,
  database connected, worker ok, `disk_free_bytes` ≈ 43 GB. No saturation
  signal of any kind.
- Synthetic load evidence (Phase 5, disposable MariaDB, 100 users / 100k
  queue+api-log rows): queue claim p50 0.62 ms, auth lookup p50 0.14 ms,
  PDO connect p50 0.40 ms. The pacing ceiling (~24 msgs/min/user by design)
  is reached long before any infrastructure ceiling.
- Observability to detect the triggers below now exists in-repo (Phase 7):
  `api_request_logs.duration_ms` + p50/p95/p99 per endpoint, queue/DLQ depth
  and oldest-job age via token-gated `/api/metrics.php`, worker RSS/heap/
  event-loop delay. Triggers are therefore observable, not guesswork.
- Backups are implemented but **not yet enabled live** (`backup.enabled:
  false` in live health). Enabling backups/offsite (Phase 1 owner setup) is
  worth more than any item in this document.

## 1. Horizontal scaling (multiple PHP/worker instances)

- **Status:** deferred.
- **Why:** one VM, no measured saturation; Baileys holds one WhatsApp socket
  per user, so naive replication would double-connect sessions.
- **Already done as prerequisite:** per-user Baileys session lease with epoch
  fencing + heartbeat self-fence (Phase 4, `d568a6e`); queue completion
  fencing by claim owner; PHP sessions stored in MySQL.
- **Residual before scaling:** auth-state check-then-write TOCTOU (documented
  Phase 4); worker in-memory Maps (greeting/training/cookie caches) are
  per-process — acceptable as caches, not as state.
- **Trigger (any one):** sustained CPU > 70% on the Oracle VM during peak
  hours for 7 consecutive days; or p95 API latency > 500 ms attributable to
  app CPU (not DB) in Phase 7 metrics; or > 50 concurrently connected
  WhatsApp sessions with event-loop delay p95 > 100 ms in worker metrics.
- **First step when triggered:** second worker instance first (lease fencing
  already supports it), PHP second instance only after uploads move to
  object storage (item 5).

## 2. Load balancing

- **Status:** deferred.
- **Why:** load balancing one instance adds a failure point and no capacity.
- **Already done:** health endpoint suitable as an LB check
  (`/api/health.php`, liveness/readiness split Phase 7); compose app
  healthcheck present.
- **Trigger:** the moment a second PHP instance exists (item 1 trigger), or
  a hard uptime requirement appears that a single VM cannot meet (e.g. a
  paying CRM customer with an SLA).
- **First step:** reverse-proxy LB with health checks against the readiness
  probe; sticky sessions not required (sessions in MySQL), but verify CSRF
  token behaviour across instances in staging first.

## 3. Distributed caching / Redis

- **Status:** **DROPPED-BY-OWNER** (owner decision 2026-12-25). Do not
  reintroduce or re-recommend.
- **Why:** MySQL is the source of truth; measured query latencies (Phase 5)
  do not justify a second stateful system to operate, secure and back up.
- **What exists instead:** 5 s in-process inbound-config cache
  (`worker/inbound-config-cache.mjs`), bounded TTL/LRU caches (Phase 5),
  API-key auth deliberately never cached (revocation effective next request).
- **Trigger to even re-discuss:** only if the owner reverses the decision.
  Evidence that would justify asking: DB CPU saturation with hot-row reads
  dominating Phase 7 endpoint p95 despite indexes. Absent owner reversal,
  the answer stays no.

## 4. Full OpenTelemetry tracing

- **Status:** deferred.
- **Why:** single-host, two-process system; the cheap 80% is already in place
  (Phase 7): `X-Request-Id` propagation PHP → queue payload → worker child
  logger, structured JSON logs with redaction, per-endpoint p50/p95/p99.
- **Trigger (any one):** a third deployable service appears; or cross-service
  debugging pain is observed in practice (e.g. > 2 incidents in a month where
  request-id correlation was insufficient to find the slow hop); or multi-user
  CRM traffic makes per-tenant latency attribution necessary.
- **First step:** OTel SDK in worker + PHP with the existing request_id as
  trace id seed, sampling 5–10%, exporter to a self-hosted collector — not a
  paid SaaS by default.

## 5. External object storage for uploads

- **Status:** deferred.
- **Why:** uploads on local disk (compose volume `whatsgateway_uploads`),
  ~43 GB free on the live VM; backups already bundle uploads inside the
  encrypted archive (Phase 1).
- **Trigger (any one):** second PHP instance (item 1); or disk free < 20% /
  uploads > 10 GB; or backup archive size makes restore time exceed the
  owner's acceptable downtime.
- **First step:** S3-compatible storage behind the existing storage-driver
  seam; keep local driver as fallback; migrate with copy-verify-cutover,
  never move-then-hope. (Production `storage_driver` value is unverified
  from the repo — check on the server before planning.)

## 6. Kubernetes

- **Status:** deferred.
- **Why:** one VM, docker-compose already describes the whole system
  (db/app/worker/backup profile, healthchecks, required-env secrets).
  Kubernetes would add a control plane to operate for zero current benefit.
- **Trigger:** multiple hosts actually running the product (item 1 trigger
  met and outgrown), or a customer/hosting requirement that mandates it.
  "Resume value" is explicitly not a trigger.
- **First step if ever:** none planned; compose remains the deployment unit
  until the trigger fires, then re-evaluate against simpler options
  (second VM + LB) before Kubernetes.

## 7. Microservices split

- **Status:** deferred.
- **Why:** the PHP monolith + Node worker split already matches the real
  boundary (HTTP/dashboard vs long-lived WhatsApp sockets). Queue, DLQ,
  idempotency and fencing (Phase 4) give the reliability properties a split
  is usually bought for, without distributed-systems failure modes.
- **Trigger (any one):** a component needs independent scaling (measured,
  e.g. webhook dispatch saturating while the rest idles); or team size grows
  to the point where merge contention in the monolith is the bottleneck; or
  a component must be deployed on a different cadence for compliance reasons.
- **First candidate if triggered:** webhook dispatcher (already queue-based
  with DLQ/replay), not the dashboard.

## Also deferred (tracked in HARDENING_PROGRESS.md, not infrastructure)

- Compiled Tailwind build — trigger: visible FOUC/CLS complaints.
- Pagination scheme unification — trigger: public API consumers beyond the
  owner's own CRM.
- Stateless-servers completion — trigger: second instance (item 1).
- CSP enforcing mode — trigger: Tailwind CDN/inline scripts removed
  (report-only today, Phase 2).
- Meta inbound webhook signature verification — feature absent; design in
  `docs/SECURITY_PHASE2.md`; trigger: Meta webhook traffic actually enabled.
- APP_KEY re-encrypt script — dual-key decrypt done; trigger: key rotation
  actually performed.
- Circuit breakers beyond LLM provider — trigger: observed reconnect/DB/tool
  storms in Phase 7 metrics (`docs/observability.md`).
- N+1 inherent site (inbound debounced fresh check) — re-review only with an
  invalidation signal; removing it replies into paused/rotated conversations.
- `VALUES()` deprecation in upserts — alias form is a parse error on
  MariaDB 10.11 (verified); revisit only if deployment becomes MySQL-only.
