# WhatsGateway Production Hardening — Final Report

Date: 2026-12-25 (IST). Branch: **`private-deploy` only** (`main` untouched).
Starting commit: `31de543d807b8cf7a701eb3f495355f367612b95`.
Ending commit at report writing: `ca67af1` (this report is committed on top;
that final commit changes only this file). 42 commits from baseline to
`ca67af1`. Remote `origin/private-deploy` = `491ee9d` (verified via GitHub
connector 2026-12-25) — **local stack is 29 commits ahead and UNPUSHED**.
CI for the local stack is therefore **unverified**; the deployed Oracle site
still runs pre-hardening code (evidence below). Nothing in this report claims
otherwise.

All testing used synthetic data and disposable local MariaDB instances.
No production data, no real WhatsApp/Gmail sends, no secrets in repo/logs.
Execution-risk warnings on this clone were noted and work continued, per
owner instruction.

## Headline results

| Measure | Baseline (31de543) | Now (local, ca67af1) |
|---|---|---|
| Node tests (`node --test tests/*.test.mjs`) | 514 tests / 511 pass / 3 fail | **585 / 585 pass** (105 files) |
| PHP offline tests | 21 CI-listed, 13 pass locally (env) | **40 / 40 files pass** (discovery runner) |
| PHP DB-tier tests | not in CI | **6 / 6 pass** disposable MariaDB 10.11 |
| Tests wired into CI | 68 of 139 hand-listed (71 orphaned) | discovery: all `*.test.mjs` + offline PHP + DB job + schema-sync |
| Backup/restore | plaintext dump, no schedule/restore/offsite | encrypted+checksummed+retention+offsite drivers, drill 25 checks |
| Contacts dashboard | hard 50 cap | server pagination, 120-row tenant test |
| Homepage HTML | 1,240,401 B (gzip est. 781,516) | 175,160 B (gzip est. 42,827) |
| API latency visibility | none (no duration column) | duration_ms + p50/p95/p99 + metrics endpoint |
| Tracker lines | — | 179 lines: 124 done+verified / 30 partial / 11 blocked / 14 deferred / **0 pending** |

## 32-item audit re-score

Baseline scoreboard: Exists 5, Partial 22, Missing/Defer 4, Dropped 1.
Now: **Done/Exists 15, Partial 13, Deferred 3, Dropped-by-owner 1.**
"Done" = implemented and verified locally/synthetically; live verification
still requires owner push + deploy for every row.

| # | Item | Was | Now | Evidence |
|---|---|---|---|---|
| 01 | Redis caching | DROPPED | DROPPED-BY-OWNER | owner decision; docs/DEFERRED_INFRASTRUCTURE.md §3 |
| 02 | Debounce search | PARTIAL | DONE | WGCore.debounce 110ms, Phase 6 |
| 03 | Lazy-load images | PARTIAL | PARTIAL | home/groups lazy; chat/media unverified |
| 04 | WebP photos | PARTIAL | PARTIAL | uploads accept WebP, logo SVG 743B slots; avatars still JPEG |
| 05 | Paginate API results | PARTIAL | DONE | contacts/groups/memory/chat/templates, Phase 4 |
| 06 | Fix N+1 queries | EXISTS | DONE | 28/29 fixed stay fixed, suites in 585/585 |
| 07 | Brotli compression | PARTIAL | DONE (repo) | apache-performance.conf + .htaccess, IfModule-guarded; live unverified |
| 08 | Skeleton loaders | MISSING | DONE | overview chart skeleton + reserved heights |
| 09 | Optimistic UI | PARTIAL | DONE | connectors/AI/SMTP/webhook patterns with rollback |
| 10 | Prevent layout shifts | PARTIAL | PARTIAL | reserved geometry; CLS not measured (no browser here) |
| 11 | Responsive layouts | EXISTS (code) | PARTIAL | code-level only; real-phone visual unverified |
| 12 | Empty states | EXISTS | EXISTS | broad coverage kept |
| 13 | Smooth transitions | PARTIAL | PARTIAL | global prefers-reduced-motion done; page transitions deferred |
| 14 | Argon2id passwords | PARTIAL | DONE | 64MiB/t3/p1 + rehash-on-login + runtime guard |
| 15 | API keys on server | PARTIAL | DONE | GET transport dropped, default scope send,read |
| 16 | RBAC | PARTIAL | PARTIAL | is_owner fails closed in prod; no role column (single-owner by design) |
| 17 | SQL injection prevention | EXISTS | EXISTS | residuals fixed (DB-name validation, IN-list params) |
| 18 | Rate limiting | PARTIAL | DONE | request-based API limits, register throttle, session path |
| 19 | Secure cookies/HTTPS/CSRF | PARTIAL | PARTIAL | HSTS + CSP report-only in repo; live headers still pre-Phase-2 |
| 20 | Horizontal scaling | DEFER | DEFERRED | lease fencing prerequisite done; trigger documented |
| 21 | Job queue | EXISTS | EXISTS+ | fencing, DLQ replay, graceful shutdown added |
| 22 | Stateless servers | PARTIAL | PARTIAL | sessions in MySQL; worker Maps + local uploads remain |
| 23 | Load balancing | DEFER | DEFERRED | health endpoint LB-ready; trigger documented |
| 24 | Circuit breakers | PARTIAL | PARTIAL | LLM strong; others timeouts only, trigger documented |
| 25 | Idempotency keys | PARTIAL | PARTIAL | hash+409+replay+generic claim done; hard-enforce date is owner call |
| 26 | Automated backups | PARTIAL | PARTIAL | implemented+drill-verified; **not enabled live** (owner setup) |
| 27 | Structured logging | PARTIAL | DONE | pino redact + PHP log_json, console.* sweep |
| 28 | OpenTelemetry | DEFER | DEFERRED | request_id+duration cheap-80% done; trigger documented |
| 29 | API timeouts | PARTIAL | DONE | Google curl bounded, safeFetch 15s default |
| 30 | Integration tests | PARTIAL | PARTIAL | discovery+DB job+schema-sync wired; CI green unproven until push |
| 31 | Automated rollbacks | PARTIAL | PARTIAL | runbook + pre-deploy backup + drill; live rollback unexercised |
| 32 | p95 latency monitoring | MISSING | DONE (repo) | migration 057 duration_ms, p50/p95/p99, metrics endpoint |

## What was completed, by phase

- **Phase 0 Baseline** — branch/remote/CI recorded (baseline CI success run
  51662462590), 139-file test inventory, 68/71 CI split verified exact,
  audit reconciled, tracker created (CI success run 51666929650).
- **Phase 1 Backups & restore** — consistent-snapshot streaming dump,
  chunked AES-256-GCM with separate BACKUP_ENCRYPTION_KEY (APP_KEY reuse
  refused), manifest+SHA-256, GFS-lite retention (7/4/3), offsite drivers
  (none/local/S3-SigV4/command, default off), restore CLI with production
  guard, scheduler + compose backup profile (default off), DR runbook
  `docs/BACKUP_AND_DR.md`. Ships OFF; enabling is owner setup.
- **Phase 2 Security** — GET api_key transport dropped; default key scope
  `*` → `send,read` (migration 054); Argon2id + rehash-on-login;
  request-based rate limiting (contacts/register/session); Google/safeFetch
  timeouts; CSRF bypass removal + rotation; HSTS + CSP report-only;
  is_owner fail-closed in production; tenant-scoped chat updates; APP_KEY
  dual-key rotation decrypt (PHP+worker); Baileys exact pin 7.3.0; SQL
  residuals. Detail: `docs/SECURITY_PHASE2.md`.
- **Phase 3 Testing & CI** — hand lists replaced by discovery
  (`node --test tests/*.test.mjs`, `scripts/run-php-tests.php`), tiers.json
  manifest + hygiene meta-test, legacy tests quarantined to tests/manual/
  behind guards, one broken live probe deleted (documented), DB-integration
  CI job (MySQL 8.0 service, migrate, schema-sync, DB tier serial). No test
  weakened; exact-set assertions are stronger than the counts they replaced.
- **Phase 4 Functional correctness** — server pagination (contacts 50-cap
  gone, groups/memory/chat/templates bounded with totals/cursors);
  idempotency request-hash + 409 conflict + true replay status + generic
  claim table (migration 055); queue completion fencing; Baileys lease-epoch
  fencing with heartbeat self-fence; email-rules claim-before-act with fair
  polling; DLQ visibility + replay; graceful shutdown; structured logging;
  health version/counts. Detail: `docs/PHASE4_RELIABILITY.md`.
- **Phase 5 Database & performance** — schema drift reconciled (44 tables,
  schema.sql regenerated, sync checker compares tables+columns+indexes);
  index migration 056 + 9 redundant drops; transactions/locking fixes
  (incl. a digest path that silently ran untransacted); pooling bounds;
  bounded TTL/LRU caches; queue throughput semaphore; receipt batching;
  bounded group stale-delete. Detail: `docs/PHASE5_PERFORMANCE.md`.
- **Phase 6 Frontend** — persistent compression config (Brotli q5/Deflate6,
  immutable versioned assets); homepage base64 externalized
  (1,240,401 → 175,160 B, budget test); debounce; polling guards/backoff;
  skeleton loaders; optimistic UI; global reduced-motion.
  Detail: `docs/PHASE6_FRONTEND.md`.
- **Phase 7 Observability** — migration 057 (duration_ms/method, 401s
  logged, sanitised errors); p50/p95/p99 per endpoint 1h/24h/7d;
  token-gated `/api/metrics.php` + worker `/metrics`; liveness/readiness
  split; terminal-only message rates. Detail: `docs/observability.md`.
- **Phase 8 Deferred infra** — `docs/DEFERRED_INFRASTRUCTURE.md`: horizontal
  scaling, load balancing, Redis (DROPPED-BY-OWNER), OpenTelemetry, object
  storage, Kubernetes, microservices — why deferred, current-scale evidence,
  measurable trigger each. Nothing built, by design.
- **Phase 9 Final verification** — this report; full rerun below.

## Partial / blocked / deferred (nothing silently skipped)

Tracker: 124 done+verified, 30 partial, 11 blocked, 14 deferred, 0 pending
(179 lines in HARDENING_PROGRESS.md, cross-checked against the original
151-line prompt structure: phases 0–9, rules, workflow, deliverables).

Blocked (all need owner): **git push** (below); Settings Customer Support
card text decision; sidebar layout design; Custom Tools cleanup decision;
real-phone visual verification; CI green + live header/metrics verification
(downstream of push+deploy); owner decisions list.
Partial highlights: backups not enabled live; CSP report-only; plaintext
credential fallback closable via REQUIRE_ENCRYPTED_CREDENTIALS once operator
re-saves credentials; Meta inbound webhook signature design-only (feature
absent); APP_KEY re-encrypt script deferred; idempotency warn-only;
CLS/responsive/accessibility visual passes; rollback unexercised live;
full-history secret scan not performed.
Deferred: Phase 8 list + compiled Tailwind, pagination unification,
stateless completion, circuit breakers beyond LLM, inherent N+1 site,
VALUES() deprecation (MariaDB parse error verified).

## Files changed (31de543..ca67af1)

245 files changed, +12,475 / −2,190 (79 added, 152 modified, 5 deleted,
8 renamed). By area: src 65, tests 63, public 39, worker 32, scripts 15,
docs 11, migrations 4 (054–057), docker 2 + Dockerfile + compose,
schema.sql, .github/workflows/ci.yml, .env.example, tracker + this report.
Notable: `scripts/backup.php`, `scripts/restore.php`,
`scripts/backup-scheduler.php`, `scripts/run-php-tests.php`,
`scripts/check-schema-sync.php`, `tests/tiers.json`, `migrations/054–057`,
`docs/BACKUP_AND_DR.md`, `docs/SECURITY_PHASE2.md`,
`docs/PHASE4_RELIABILITY.md`, `docs/PHASE5_PERFORMANCE.md`,
`docs/PHASE6_FRONTEND.md`, `docs/observability.md`,
`docs/DEFERRED_INFRASTRUCTURE.md`, `HARDENING_PROGRESS.md`.

## Commits per phase (42 total, baseline → ca67af1)

- Phase 0: 15059fc, 97a129c
- Phase 1: 7f18062, 1452b50, e6ea4df (remote HEAD reached e6ea4df)
- Phase 2: 31de540, 293a154, 96fa6c9, a82e0fc, 311599f, a37d8fd, 11d6745,
  491ee9d (**current remote HEAD**), 8e35b01
- Phase 3: 1d468a0, 1abded3, 72e71af, 6e1dab8, 4b6df13, bf40e05
- Phase 4: 0d29c56, f2b8a4a, cf0bc7d, d568a6e, 47b6670, de977f3, 2565885,
  3c4e8a4, a6647a5, 59792b7, 23d48b1, c5074f1
- Phase 5: 0874cf9, a68706e, 15769d7, 67de2ec, 98f05bf, 37181da, af82ee6
- Phase 6: 565453d
- Phase 7: 8a97371
- Phase 8/9: ca67af1 (+ this report commit on top)

## Benchmarks (all synthetic/local unless stated)

- N+1: 28/29 fixed before this program, regression suites green in
  585/585; baileys getMessage full scan 49.4 ms → tenant-scoped 0.35 ms.
- Indexes (migration 056, EXPLAIN p50, 100k-row synthetic): queue claim
  2.01 → 0.62 ms (filesort gone); login-by-IP 25.3 → 0.33 ms; api-logs
  blocked count 3.33 → 0.32 ms; contacts normalized 1.88 → 0.66 ms;
  bot-activity filtered 2.10 → 0.67 ms; full table in PHASE5 doc.
- Throughput: pacing ceiling ≈24 msgs/min/user, ≈1200/min aggregate at
  runner cap 50; fake-socket bench cap5 25.8k/min → cap20 103k/min
  (synthetic, pacing off) — infrastructure is not the bottleneck.
- Contacts pagination: 120 tenant-A + 5 tenant-B rows; page 2 disjoint,
  search beyond page 1, opt-in total 60, page 99 clamps, isolation held.
- Backup drill: 303 synthetic rows, archive 12,991 B, backup 0.026 s,
  restore counts/values/files/session verified, tamper/wrong-key/
  prod-guard refusals verified (25 checks, rerun Phase 9).
- Homepage: 1,240,401 → 175,160 B identity; gzip est. 781,516 → 42,827 B;
  brotli est. 395,293 → 40,303 B (local estimates, live unverified).
- Pooling: PDO connect p50 0.40 ms, warm auth lookup p50 0.14 ms synthetic.

## Tests & CI (Phase 9 rerun, 2026-12-25)

- Node: **585/585 pass**, 105 files, repo root (baseline 514/511/3).
- PHP offline: **40/40 files pass** via scripts/run-php-tests.php
  (includes tenant-isolation, secret-hygiene, support-removal, N+1 PHP).
- PHP DB tier: **6/6 pass** on disposable MariaDB 10.11 (batch2-security,
  contacts-api, database-performance, perf-api-ops, phase4-pagination-db,
  phase4-idempotency-db). Phase 5's local 4/6 env failures
  (contacts-api, perf-api-ops) did **not** reproduce.
- Backup drill: **25 checks pass** (gated, disposable MariaDB).
- Syntax: `php -l` 193 files clean; `node --check` 75 JS/MJS files clean;
  ci.yml + docker-compose.yml YAML parse OK.
- Migrations: fresh migrate 54 files (001–057) → 44 tables; rerun
  idempotent; check-schema-sync 44=44 tables/columns/indexes match;
  synthetic upgrade (migrations ≤053 applied, user row seeded, then full
  migrate) → 054–057 applied, data preserved, duration_ms present, sync OK.
- Local caveats: PHP 8.3.6 (CI pins 8.4; local DB runs used a /tmp
  `Pdo\Mysql` polyfill), MariaDB 10.11 vs CI MySQL 8.0. **CI itself is
  unverified for this stack** — remote is still 491ee9d with stale red CI
  (Phase 3 record; no Actions read tool available to re-verify the run).
  Known CI links: baseline success
  https://github.com/navneetyadav-code/WhatsGateway/actions/runs/51662462590,
  tracker commit success
  https://github.com/navneetyadav-code/WhatsGateway/actions/runs/51666929650,
  Phase 2 first commit success run 51672123531; intermediate Phase 2 PHP job
  failed then was fixed in 311599f (detail in tracker).
- Docker: **not available in this environment** — image build and
  `docker compose config` unverified. Static verification only: php:8.4-apache
  base, brotli install/a2enmod guarded `|| true`, expose_php=Off,
  ServerTokens Prod, required-env secrets (`${VAR:?}` for DB/APP_KEY/
  WORKER_TOKEN, no fallback passwords), app+db healthchecks, backup profile
  default off.

## Security summary

GET credential transport removed; least-privilege key scopes; Argon2id;
request-based rate limits incl. register/session; CSRF rotation, bypasses
removed; HSTS + CSP report-only (enforce deferred until Tailwind CDN/inline
scripts gone); is_owner fail-closed; tenant-scoping fixes + isolation tests;
APP_KEY dual-key rotation; optional plaintext-credential rejection flag;
bounded external fetches (SSRF/timeout); log redaction both sides; backups
encrypted with separate key. Live site does **not** yet serve HSTS/CSP and
still exposes Server/X-Powered-By versions — that is the old deploy, fixed
in repo, pending push+deploy.

## Database migrations 054–057

- 054 api_key_scope_default — default scope `send,read`.
- 055 phase4_reliability — lease_epoch, idempotency hash/claim, email claims.
- 056 phase5_performance_indexes — new indexes + 9 redundant drops
  (rollback notes in migration header).
- 057 phase7_observability — duration_ms/method on api_request_logs,
  nullable user_id for 401s, latency index.
All forward-only; fresh + upgrade + rerun verified synthetically above.

## Backup / restore

Implemented and drill-verified (Phase 1 + Phase 9 rerun). **Not enabled
live**: live health 2026-12-25 shows `backup.enabled: false`,
`last_success_at: null`. Owner must set BACKUP_ENCRYPTION_KEY (separate
custody from APP_KEY), choose offsite driver/account, enable schedule/
pre-deploy hook on Oracle, and clean any legacy plaintext dumps.
Runbook: docs/BACKUP_AND_DR.md.

## Deployment verification

Unauthenticated read-only check 2026-12-25:
`GET https://whatsgateway.duckdns.org/api/health.php` → 200,
`status: healthy`, database connected/schema_ready, worker ok,
disk_free ≈ 43 GB, backup disabled. Homepage 200 with nosniff/frame/
referrer headers but **no HSTS, no CSP, Server: Apache/2.4.72,
X-Powered-By: PHP/8.4.29**, and health has no version field.
Conclusion: the live deploy predates this hardening stack; deployed commit
is **unverified** (remote GitHub HEAD is 491ee9d, local is 29 ahead).
Health 200 proves the old deploy runs — it is not verification of this work.

## Remaining risks

1. **Unpushed stack** — 29 commits exist only in this local clone; loss of
   the clone loses Phases 3–9. Push is the single highest-value next step.
2. CI (PHP 8.4/MySQL 8.0) and Docker build unproven until push; local
   PHP 8.3/MariaDB evidence is strong but not identical.
3. Backups off live — a VM loss today still has no verified restore path.
4. Env-dependent behaviour on Oracle unverified: ADMIN_EMAIL (is_owner
   fail-closed can lock out admin if empty in production), APP_ENV,
   Argon2id support, METRICS_TOKEN, BACKUP_* keys, storage_driver.
5. Visual/mobile/CLS/accessibility unverified; sidebar still owner-called
   messy; Settings card still promises removed support features.
6. Auth-state check-then-write TOCTOU residual (documented Phase 4).
7. Meta inbound webhook signature verification absent (feature off;
   design ready in docs/SECURITY_PHASE2.md).

## Owner manual actions (in order)

1. From a real clone of this stack: `git push origin private-deploy`
   (snapshot push cannot delete/rename or preserve history — do not squash).
2. Confirm GitHub Actions CI green on the pushed HEAD (node discovery,
   PHP offline, db-integration MySQL job, schema-sync); record run link.
3. On Oracle, before deploy: set/check env — `ADMIN_EMAIL` (non-empty),
   `APP_ENV=production`, PHP Argon2id available, `METRICS_TOKEN`,
   `BACKUP_ENCRYPTION_KEY` + offsite + schedule, `APP_VERSION`/`BUILD_SHA`;
   remove any legacy GET-key env; decide REQUIRE_ENCRYPTED_CREDENTIALS
   after re-saving credentials.
4. Take a pre-deploy backup, deploy, run `php scripts/migrate.php`
   (applies 054–057), restart worker, verify health shows version/build,
   HSTS/CSP headers present, X-Powered-By gone, metrics endpoint 401
   without token / 200 with token.
5. Enable backups + offsite + schedule; run one real restore drill into a
   scratch DB; clean legacy plaintext dumps.
6. Decisions: Settings Customer Support card text; sidebar layout;
   Custom Tools cleanup; idempotency hard-enforce date; real-phone visual
   check of onboarding/dashboard/homepage.

## Next steps after deploy

Watch Phase 7 p95/DLQ metrics for a baseline week and tune alert thresholds
(docs/observability.md); then return focus to WhatsGateway CRM wiring —
the hardening program's purpose was making that sellable safely.
Deferred-infra triggers are in docs/DEFERRED_INFRASTRUCTURE.md; Redis stays
dropped by owner decision.
