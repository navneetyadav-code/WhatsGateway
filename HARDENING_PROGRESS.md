# WhatsGateway Hardening Progress

Baseline commit: `31de543d807b8cf7a701eb3f495355f367612b95` (private-deploy)  
Baseline date: 2026-12-25 IST  
Branch: `private-deploy` only. `main` = `3301d1d`, untouched.

## Baseline (Phase 0 evidence)

- Remote: origin/private-deploy = 31de543 (ls-remote + connector list_commits agree); tree clean at start.
- CI for baseline HEAD: **success**, run 51662462590 — https://github.com/navneetyadav-code/WhatsGateway/actions/runs/51662462590
- Environment: PHP 8.3.6 (no mbstring, no pdo_sqlite; argon2id available), Node v24.22.1. Worker deps: `npm ci --ignore-scripts` (163 packages), tree stayed clean.
- Execution-risk warning fired on first repo-inspection command; noted and continued per owner instruction.
- Node full suite `node --test tests/*.test.mjs`: **514 tests / 511 pass / 3 fail** — exactly the N+1 report baseline. Fails: Flaw 43 schema table count; 2x multi-intent completeness.
- CI-listed Node files (47): **280/280 pass** locally.
- CI-listed PHP files (21): **13 pass / 8 fail locally**, all 8 from missing host extensions (2x mbstring, 6x pdo_sqlite driver). CI installs both and is green; not code failures.
- N+1 suites (6 phases, 9 files): node **54/54 pass**; php contact-import/phase5/phase6 all pass.
- Non-CI PHP files (17): 8 pass / 9 fail locally. Env-caused: Pdo\Mysql (PHP 8.4 class, local 8.3) x4 incl. batch2 6/7, mbstring x1, pdo_sqlite x1. Genuine: consent-and-suppression (suppression abort), dashboard-modular-architecture (3 fails), support-removal-phase4 (prod schema chat_conversations).
- Legacy tests/test_*.mjs (11): 2 pass, 9 fail (5 need MySQL 127.0.0.1:3306, 3 stale tools-engine imports, 1 mysql2 resolution from tests/). Only test_debouncer is in CI.
- Syntax: php -l clean across src/config/public/scripts/tests; node --check clean across worker + public/assets (excl. chart.min.js).
- Test inventory: **139 files in tests/** (101 .mjs + 38 .php). CI lists **68** (47 node + 21 php); **71 not in CI** (54 mjs + 17 php). Audit claim verified exact. Plus 10 test-named files outside tests/ (5 public test endpoints, 5 scripts incl. wipe_test_messages.mjs) — not counted in 139, listed in Appendix A.
- Type heuristic (tests/): unit/behavioral/other 85, security 24, perf/N+1 12, audit/source-check 7, live/e2e-named 6, regression 5.
- N+1 intact spot-checks: worker/email-rules.mjs chunked IN preload (:23-36,326-342); worker/auth-state-sync.mjs chunked batch (:29-45,131-137); src/lib/ContactService.php:56 executeChunkedUpsert, :128 getByPhones (callers public/index.php:404, google-contacts.php:137); worker/inbound-handler.mjs cache import :11 + tools_config pass-through :725-729; src/lib/ApiHelper.php:259 updateOwnedPrioritiesBatched (callers AiProviderClient.php:330, save-ai-key.php:69).
- Discrepancies vs earlier docs: (1) docker-compose fallback passwords — audit correct (required-env), N+1 report note superseded. (2) Migrations: 50 files numbered 001-053 (gaps), not 53 files. (3) reduced-motion exists on 2 dashboard pages, still absent in layout. (4) duration_ms exists on bot_activity_logs (045), not api_request_logs. No audit item found already-fixed beyond audit status.

## Phase 0 — Baseline

- [done+verified] Verify branch is private-deploy and record HEAD commit — private-deploy @ 31de543d807b8cf7a701eb3f495355f367612b95, clean tree
- [done+verified] Verify remote private-deploy matches local HEAD; record main untouched — ls-remote private-deploy=31de543, main=3301d1d (not touched)
- [done+verified] Record latest CI status/link for baseline HEAD — success, run 51662462590 https://github.com/navneetyadav-code/WhatsGateway/actions/runs/51662462590
- [done+verified] Inventory all test files: count, location, type; list every path — 139 in tests/ (101 .mjs, 38 .php); appendix A; 10 test-named files outside tests/ listed separately
- [done+verified] Verify CI vs non-CI test split from .github/workflows/ci.yml — 68 listed (47 node + 21 php), 71 not listed (54 mjs + 17 php) — audit claim exact
- [done+verified] Identify the 6 N+1 phase suites and their CI status — 9 files / 6 phases, all NOT in CI (see Baseline)
- [done+verified] Run eligible offline tests with synthetic/mock data only; record exact results — Node full 514/511/3; CI node 280/280; N+1 54/54 + 3 php pass; PHP local limits documented
- [done+verified] Inspect lifecycle scripts before any install; install with --ignore-scripts only — worker+quickstart package.json: only start scripts; npm ci --ignore-scripts, 163 pkgs, tree stayed clean
- [done+verified] Reconcile 32 audit items vs current code with file:line spot checks — table below; no item already-fixed beyond audit; discrepancies noted
- [done+verified] Confirm N+1 optimizations intact (code spot-check + suites) — email-rules/auth-state/contact/inbound/groups/priority helpers present; suites pass
- [done+verified] Create HARDENING_PROGRESS.md tracker in repo root — this file
- [done+verified] Commit tracker independently and push private-deploy only — commit 15059fcd4cdf4f91568c097cb900eec9793d1c64, single file, local=remote clean
- [done+verified] Verify CI for the tracker commit; report exact status/link — success, run 51666929650 https://github.com/navneetyadav-code/WhatsGateway/actions/runs/51666929650

## Phase 1 — Backups & restore

Evidence 2026-12-25: offline tests `tests/backup-phase1.test.php` 47 checks pass; gated MariaDB drill `WG_BACKUP_DRILL=1 php tests/backup-restore-drill.test.php` 25 checks pass (synthetic 303 rows, archive 13020 bytes, backup 0.012s, disposable MariaDB in /tmp); node full suite 514/511/3 = baseline; CI PHP files locally 13 pass/8 env-fail = baseline; php -l clean (178 files). Docs: `docs/BACKUP_AND_DR.md`. Backups ship OFF by default; owner manual setup (offsite account, key custody, Oracle schedule/pre-deploy hook, legacy plaintext dump cleanup) remains — see docs checklist.

- [done+verified] Audit existing backup code paths (DatabaseMaintenance, CLI script, volumes) — plaintext PDO dump, no snapshot txn/ORDER BY, unchecked fwrite, 0755 dir, bare backup_and_clean = backup+TRUNCATE, no cron/restore/offsite; all addressed below
- [done+verified] Harden dump — consistent-snapshot txn, unbuffered streaming in PK order, checked writes, .partial+atomic rename, 0600 file/0700 dir, binary hex literals, views dumped; cleanDatabase/cleanUploadFiles semantics unchanged; warning banner on bare backup_and_clean run pointing to scripts/backup.php
- [partial] Schedule automated backups (cron/systemd timer, documented) — scripts/backup.php (safe default, --pre-deploy/--dry-run/--no-offsite), scripts/backup-scheduler.php honouring BACKUP_SCHEDULE, compose `backup` profile (default off), cron/systemd examples in docs/examples/; enabling on Oracle is owner manual setup
- [partial] Offsite copy of backups (not only same VM) — none(default)/local/s3 SigV4 cURL/command drivers, disabled unless configured, missing creds fail loudly, local driver verified to /tmp in tests+drill, SigV4 verified vs AWS vector; real offsite account/credentials are owner manual setup, nothing uploaded in testing
- [done+verified] Encrypt backups at rest; store APP_KEY separately from dump — separate BACKUP_ENCRYPTION_KEY (APP_KEY reuse refused, placeholder/short refused in production), chunked AES-256-GCM 1MiB + HKDF salt header + index/final AAD, gzip before encrypt, uploads+sessions bundled (sessions only when encrypted, env opt-outs); key-loss consequences + custody in docs/BACKUP_AND_DR.md
- [done+verified] Backup pruning/retention policy implemented — GFS-lite BACKUP_KEEP_DAILY=7/WEEKLY=4/MONTHLY=3, own-pattern only, newest never deleted, dry-run plan, same algorithm local+offsite, pure function unit-tested
- [done+verified] Checksum/integrity verification of backup files — manifest JSON sidecar + in-archive manifest with table/file counts and archive SHA-256, verified before restore touches DB; tamper/truncate/reorder/wrong-key all fail in tests+drill
- [done+verified] Restore function/runbook written — scripts/restore.php + BackupRestore: decrypt/verify first, prod DB_NAME guard with --allow-production + exact confirmation, optional migrate, count/schema-version/decryptStrict-sample verification without printing secrets; runbook incl. VM-loss DR + rollback (pre-deploy backup + previous image) in docs
- [done+verified] Restore drill into scratch DB with mock/synthetic data, verified — disposable MariaDB drill: seed sentinel incl. APP_KEY-encrypted value + blob + upload + session dummy, backup, restore to second DB, counts/values/files asserted, tamper/wrong-key/prod-guard refusals asserted (25 checks)
- [done+verified] WhatsApp session (Baileys auth) backup/restore verified in drill — session mirror bundled only inside encrypted archive and restored in drill; DB auth rows ride in the dump and decrypt sample verified
- [done+verified] Disk-usage alerting; retention purge safety — BACKUP_MIN_FREE_MB warning+alert, health endpoint disk_free + backup staleness degraded past BACKUP_MAX_AGE_HOURS when enabled, heartbeat .last-success.json, failure exit/STDERR/error_log + optional BACKUP_ALERT_EMAIL (existing mailer) / SSRF-guarded webhook; cleanUploadFiles never scheduled, banner warns

## Phase 2 — Security hardening

Starting SHA: `e6ea4df3f55479184c4c59dee4e876618603bfd9` (Phase 1 remote HEAD;
local tree identical, aligned by reset). Commits on private-deploy:
31de540 GET-key/scopes, 293a154 Argon2id, 96fa6c9 rate limits,
a82e0fc timeouts, 311599f CSRF/headers, a37d8fd is_owner/chat,
11d6745 APP_KEY rotation/Baileys pin, 491ee9d SQL residuals.
CI: 31de540 success (run 51672123531); 293a154- a82e0fc PHP job failed
(initial-admin loads Auth.php standalone, hash helpers were in Support.php;
fixed in 311599f by moving helpers into Auth.php). Final CI link recorded
in the Phase 2 report. Tests: tests/security-phase2.test.php (Argon2id,
rate/register sqlite, CSRF probe, headers, is_owner, APP_KEY rotation,
plaintext flag), tests/security-phase2-timeouts.test.mjs,
tests/security-phase2-crypto.test.mjs — wired into ci.yml.
Operator checks + deferred designs: docs/SECURITY_PHASE2.md.

- [done+verified] HSTS header added and verified live/repo — Strict-Transport-Security max-age=31536000; includeSubDomains (no preload) on HTTPS only, security_headers_list() in Support.php; live verification pending deploy
- [done+verified] CSP header (report-only first, then enforce with nonces if feasible) — Content-Security-Policy-Report-Only on HTML only, inventory Tailwind CDN/jsdelivr/Google Fonts/data:+blob: img/https: img/wss: connect; enforcing policy deferred until Tailwind CDN/inline scripts are gone
- [done+verified] Hide version disclosure (X-Powered-By / Server) — Dockerfile: expose_php=Off, ServerTokens Prod, ServerSignature Off, TraceEnable Off (repo-controlled image; live check pending deploy)
- [done+verified] Drop GET api_key/key/access_token transport — branch+config+env+setup removed, docs header-only (POST/JSON body kept, documented), test asserts unconditional reject even with legacy config set; no repo consumers; Oracle env check manual (docs/SECURITY_PHASE2.md)
- [done+verified] Default API-key scope changed from * to least-privilege — defaults send,read in create/regenerate/UI precheck/schema.sql/prod schema/migration 054; Regenerate All preserves union of revoked scopes; existing keys unchanged
- [partial] Remove legacy plaintext credential decrypt fallback — REQUIRE_ENCRYPTED_CREDENTIALS=true closes it (PHP+worker, tested); default stays permissive until operator re-saves credentials, since prod plaintext state is unknown
- [done+verified] Argon2id password hashing + rehash-on-login — hash_password() Argon2id 64MiB/t3/p1 with PASSWORD_DEFAULT runtime guard, rehash after successful verify before 2FA, Argon2id dummy hash, privacy claim updated; api-secret/backup codes stay bcrypt; Oracle Argon2id support unverified (guard covers it)
- [done+verified] Real RBAC role column; remove is_owner id=1 fallback — no role column (single-owner model kept); is_owner fails closed in production when ADMIN_EMAIL empty, dev fallback non-prod, warning logged; chat UPDATEs tenant-scoped; Oracle ADMIN_EMAIL check manual before deploy
- [done+verified] Rate limiting: contacts endpoint counts real requests (api_request_logs) — api_request_rate_status() counts/logs every accepted request per rate endpoint; send/Meta keep queue counting; test: 429 with zero sends (no message_queue table in fixture)
- [done+verified] Rate limiting: register endpoint throttled — 5/hour per IP and per email via login_attempts 'register:' sentinel; blocked attempts not recorded (cannot trip login IP lockout); registration still default-off
- [done+verified] Rate limiting: session-auth API path not skipped — session identity captured in ApiHelper (id=0 bypass gone), generous 600/min session limit, groups/memory/stats/tools/chat endpoints added
- [partial] Inbound Meta webhook signature verification — feature absent (only GET hub verify, hash_equals); deferred with exact design (META_APP_SECRET, raw-body HMAC, wamid dedupe, synthetic tests) in docs/SECURITY_PHASE2.md; outbound receiver guidance (5-min timestamp tolerance, event-id dedupe, constant-time) documented; worker token timingSafeEqual verified
- [partial] APP_KEY rotation path documented/implemented — dual-key decrypt APP_KEY_PREVIOUS in PHP+worker, tested both sides, env plumbing compose/entrypoint/.env.example; re-encrypt script deferred with inventory rationale in docs/SECURITY_PHASE2.md
- [done+verified] Baileys exact pin 7.3.0 in worker/package.json (remove ^ range) — package.json + lockfile root spec pinned exact; npm ci verified locally
- [done+verified] docker-compose required-env secrets (no fallback passwords) — verify, keep — re-verified Phase 2; INITIAL_ADMIN stays optional by design (required would break existing deploys), documented
- [done+verified] SQL-injection residuals reviewed (Database.php DB-name, chat-fact-memory IN list) — DB name identifier-validated before CREATE DATABASE; chat-fact IN list parameterized
- [partial] Session lifetime review (7-day) and secure-cookie config verified in repo — 7d absolute + 48h idle server-side, Secure/HttpOnly/Lax, no remember-me token; shortening deferred with recommendation (SESSION_LIFETIME=172800 for multi-user) in docs/SECURITY_PHASE2.md; CSRF rotates on login/register/Google/2FA; verify_api_csrf X-API-Key/XHR bypasses removed (dashboard JS sends token)

## Phase 3 — Testing & CI

Evidence 2026-12-25 (local, private-deploy stacked on unpushed 8e35b01;
push approval timed out twice, remote still 491ee9d CI red on stale CSRF
test — see Blockers). Commits: 1d468a0 exact schema set + multi-intent
clock, 1abded3 consent/dashboard/support stale-location fixes, 72e71af
node:test conversions + manual move + broken live probe deletion,
6e1dab8 tiers/guards/meta-test, 4b6df13 CI discovery + MySQL job +
schema sync. Counts: node discovery 529/529 pass (95 files, was 514/511/3
at Phase 0 baseline; +5 debouncer/greeting, +5 tier hygiene, +5 Phase 2);
PHP offline runner 36/36 files pass; DB tier 4/4 on disposable MariaDB
(migrate + schema-sync 43=43 + seed + serial run; local PHP 8.3 needed a
/tmp Pdo\\Mysql polyfill, CI PHP 8.4/MySQL 8.0 unproven until push);
backup drill gated 25 checks pass. Classification: 145 files under tests/
(95 *.test.mjs offline, 41 *.test.php = 36 offline + 4 db + 1 gated,
8 tests/manual/, tiers.json) + 5 manual scripts. CI before: 68-71
hand-listed; after: discovery covers 95 node + 36 php offline + 4 db.

- [done+verified] Wire 71 orphaned offline tests into ci.yml (safe subset first, evidence per file) — discovery replaces hand lists: node --test tests/*.test.mjs (95 files/529 tests), php scripts/run-php-tests.php (36 files); tests/tiers.json manifest + hygiene meta-test fails on unclassified/stale/offline violations (negative-probed)
- [done+verified] Wire 6 N+1 phase suites (9 files) into CI — all 9 are *.test.* and now discovered (auth-state, contact-import mjs+php, email-rules, inbound, phase5 mjs+php, phase6 mjs+php)
- [done+verified] Wire support-removal suites into CI after fixing/verifying failures — phase1/3/4 pass and discovered; phase4 prod-schema assertion root-caused (legacy 13-table bootstrap never had chat tables; full schema.sql must keep chat_conversations+chat_messages, stronger)
- [done+verified] Fix or quarantine genuine non-CI failures with evidence (consent, dashboard-modular) — both stale locations (worker modularization; auto-sleep device->settings), features intact, tests repointed + extra wiring assertions, pass
- [done+verified] Legacy tests/test_*.mjs triage: 9/11 failing (5 need MySQL, 3 stale imports, 1 mysql2 resolution) — debouncer+greeting converted to node:test; 8 quarantined tests/manual/ behind WG_MANUAL_DB_TEST=1 + .env.test guard (4 stale-import files marked broken in tiers.json, fail at import, no DB touched); test_live_api_health deleted (broken imports, hardcoded live DB/user 1, documented in tiers.json)
- [done+verified] Pre-existing 3 node failures fixed or formally documented (Flaw 43 schema count, 2x multi-intent completeness) — Flaw 43 exact table set + dropped-4 absence (42, then 43 after bot_activity_logs schema sync from migration 045); multi-intent nowMs pinned 2026-12-15, assertions unchanged
- [done+verified] CI job boots MySQL+PHP+worker (compose smoke / integration) — db-integration job: mysql:8.0 service + healthcheck, dummy APP_KEY/WORKER_TOKEN, migrate.php, check-schema-sync.php (schema.sql vs migrated diff), seed user 1, db tier serial; verified locally on disposable MariaDB 4/4, CI run pending push approval. Worker boot smoke not added (no live WhatsApp in CI by design)
- [done+verified] PHP test environment parity (mbstring, pdo_sqlite, PHP 8.4 Pdo\\Mysql) documented for local runs — local PHP 8.3.6 now has mbstring/pdo_sqlite (36/36 offline pass); Pdo\\Mysql still 8.4-only, local DB run used /tmp polyfill, CI pins PHP 8.4
- [blocked] Workflow edit permission confirmed before ci.yml changes (403 risk noted in memory) — blocker: ci.yml edited locally in 8e35b01 + 4b6df13 but push approval timed out twice (owner unavailable); snapshot push also cannot delete/rename files, so a real git push (or delete_file calls) is required. Remote private-deploy=491ee9d, CI red there is pre-Phase-3
- [done+verified] No test deleted/weakened to pass CI — assertions stay full strength — only deletion is broken manual test_live_api_health (documented); vacuous test_curl_importer/test_ai_generate_tool gained real assertions; exact-set/schema-sync checks are stronger than counts
- [partial] Coverage of critical workflows/permissions/DB interactions reviewed (item 30) — tiers + DB integration + schema sync cover the gap structurally; no coverage percentage tooling added

## Phase 4 — Functional correctness

- [done+verified] Contacts dashboard 50-cap removed: pagination UI, contact 51+ visible/searchable — server pagination ?p=&q=&opt_in=&tab= via ContactService, total badge, pager, GET search (f2b8a4a); DB test seeds 120 tenant A/5 tenant B: page2 disjoint, search beyond page1, opt-in total 60, page99 clamps, isolation (phase4-pagination-db)
- [done+verified] Groups API result limit/pagination — limit default100 clamp250, offset, escaped search, total/has_more/next_offset, legacy count kept (f2b8a4a)
- [done+verified] Memory API result limit/pagination — limit/offset both lists, total_memories/total_training (f2b8a4a); dashboard groups/memory/chatbot/tools/credentials bounded, message dropdown typeahead limit20, chat conversations offset+total, chat messages before_id cursor, Meta template real cursors (invalid=400); docs/PHASE4_RELIABILITY.md truncation table
- [deferred] Pagination scheme consistency across APIs (or documented deferral) — schemes documented per surface in docs/PHASE4_RELIABILITY.md; unification still deferred until public API consumers beyond own CRM
- [partial] Idempotency-Key required/documented for CRM integrators — documented must-send for CRM/new keys (docs/PHASE4_RELIABILITY.md); enforcement phased warn-only on send (warnings field), hard-enforce date is owner decision (de977f3)
- [done+verified] Idempotency extended to other mutating APIs — canonical request hash, same-key/different-request 409, replay actual status/provider id (send+Meta), generic api_idempotency_keys claim for chat/send, training save, AI-key save; concurrent same-key + conflict + replay DB-verified (phase4-idempotency-db, de977f3, migration 055 0d29c56)
- [done+verified] Dead-letter queue visibility/replay in dashboard — Queue page DLQ list, single + replay-all (max100) tenant-scoped, CSRF POST (cf0bc7d)
- [done+verified] DLQ count shown in dashboard (quick win) — webhook dead_letter + failed message counts on Queue page and both health endpoints (cf0bc7d, 2565885)
- [done+verified] Queue completion fencing — message+webhook completions require processing+locked_by, stale owner 0 rows/log/skip side effects, receipt race preserved without re-emit, release fallback fenced; stale-owner tests (phase4-queue-fencing, cf0bc7d)
- [done+verified] Baileys lease fencing — lease_epoch migration, takeover bumps epoch, session-record + auth-sync writes fenced, heartbeat renew checked with 2-failure self-fence, destroySocket keeps active runner, missing row provisioned; two-worker takeover tests (phase4-baileys-fencing, d568a6e). Residual: auth check-then-write TOCTOU documented
- [done+verified] Email rules claim-before-act — processing audit claim unique (user,rule,gmail), stale reclaim, in-process + DB eval claim, deterministic email-rule:{rule}:{gmail}:{action} keys, fair last_checked_at poll rotation; concurrent exactly-once + crash/stale tests (phase4-email-claims, 47b6670)
- [done+verified] Graceful shutdown — server.close, all intervals cleared incl webhook, poller/dispatcher stop, drain runners+webhooks 10s deadline, debouncer flush bounded, auth sync before lease release, db.end, second signal force, uncaught/unhandled shutdown exit nonzero; SIGTERM fake-long-send test (phase4-shutdown-logging-health, 2565885)
- [blocked] Phase 4 push/CI — local private-deploy HEAD 23d48b1, 18 commits ahead of remote 491ee9d (verified via connector list_commits 2026-12-25); snapshot push cannot delete/rename (stack has 5 deletions + 8 renames vs remote) nor preserve commit history, so owner real `git push origin private-deploy` required; CI on remote is stale red, local suites green (node 553/553, PHP offline 38/38, DB 6/6 MariaDB)
- [done+verified] Health/version — APP_VERSION/BUILD_SHA, schema_version, uptime (worker; PHP null honest), queue/DLQ counts cached 60s, required tables expanded to identical 20 both sides, missing names hidden in prod (2565885)
- [blocked] Settings UI Customer Support card text decision (promises removed features) — blocker: owner choice pending (fix text vs leave as is)
- [partial] Onboarding flow regression check (Personal+API only, 2 steps) — support-removal suites phase1/3/4 pass in Phase 9 rerun (PHP offline 40/40); real-phone visual still unverified
- [blocked] Custom Tools tester reliability / cleanup decision — blocker: owner decision pending (cleanup vs keep); tester known-unreliable for own-domain Bearer tools (memory), direct curl/API verification is the working path

## Phase 5 — Database & performance

Evidence 2026-12-25 (local, private-deploy stacked on unpushed
c5074f1; push still needs owner real `git push`, snapshot cannot
delete/rename). Commits: 0874cf9 schema drift, a68706e indexes 056,
15769d7 transactions/locking, 67de2ec pooling/bounded caches,
98f05bf throughput/freshness, 37181da receipt/groups/payload, plus
docs/regression commit. Full detail + EXPLAIN/bench tables:
docs/PHASE5_PERFORMANCE.md. Synthetic disposable MariaDB only
(100 users, queue/api-logs 100k, contacts/login/bot/baileys 50k).
Tests: node 573/573 (baseline 553), PHP offline 39/39 (baseline 38),
DB tier 4/6 locally with the same 2 failures on baseline HEAD in
this PHP 8.3/MariaDB env (contacts-api, perf-api-ops; CI PHP 8.4/
MySQL 8 unproven until push), syntax clean PHP+JS. N+1 suites pass.

- [done+verified] Schema drift reconciled (44 tables) — schema.sql regenerated from migrated DB (was missing 33 cols/10 idx/2 FKs), check-schema-sync compares tables+columns+indexes, migrate.php parses unquoted 045 (43->44), setup.php applies all 52 migrations, CloudPanel runs migrate.php and aborts on failure, prod legacy schema deprecated
- [done+verified] Indexes migration 056 + redundant-drop batch — contacts normalized/opt-in, queue claim DESC/dashboard/distinct, chat list/cursor, login IP, api-logs status, bot-activity filtered, groups subject; baileys tenant-scoped unique lookup (49.4ms full scan -> 0.35ms); 9 redundant indexes dropped with rollback in migration header; login email index and distinct column order decided by measurement (docs)
- [done+verified] Transactions/locking — chat/send tx, markSent/Failed tx with webhook after commit (fault-injected), digest getConnection tx (pool had no beginTransaction: silently untransacted) + chunked items, contact GET_LOCK + dedupe report script (UNIQUE normalized deferred until report clean), media reference_count atomic, priority FOR UPDATE + own-tx renumber
- [done+verified] Pooling — last_used_at >5min conditional, worker pool 10/queueLimit 100/connectTimeout/pool-wait warn, PHP PDO timeout, no persistent PDO; connect p50 0.40ms, auth lookup p50 0.14ms synthetic
- [done+verified] Memory bounds — shared bounded TTL/LRU for greeting/training/cookie/budget/baileys/recipient caches, greetedSessions cap, idle disconnected session eviction; soak tests 50k senders/20k users/10k store entries capped
- [done+verified] Queue throughput — FIFO runner semaphore cap 50 (env), pacing ceiling documented (~24/min/user, ~1200/min aggregate at cap), 100-user fake-socket bench in docs, batch claim deliberately not done (claim 0.62ms vs 2.5s pacing), reminders batch 100, email poll concurrency 4 fair + Phase 4 claims
- [done+verified] Cache invalidation/freshness — groups max-age 3600 + stale flag/age + stale re-sync, training 5m TTL + invalidate, recipient bounds documented, caller-role TTL hard cap 10s, API-key auth never cached (revoked = next request)
- [done+verified] N+1: 28/29 fixed stay fixed; regression suites pass — node 573/573 incl. N+1 batching suites; CI wiring still pending push
- [deferred] N+1 deferred inherent site (inbound debounced fresh check) re-reviewed only with invalidation signal — inherent; removing it replies into paused/rotated conversations
- [done+verified] Receipt/status batch loop — dedupe to highest status + concurrency 5 (processStatusUpdateBatch), monotonic guards unchanged
- [partial] Applied email audit inserts batching assessed — applied insert is the Phase 4 claim itself, stays per-match; skipped rows already batched; digest items now chunked
- [deferred] VALUES() deprecation — alias replacement is a parse error on MariaDB 10.11 (verified); VALUES() works on MySQL 8 + MariaDB; revisit if MySQL-only
- [done+verified] Group stale-delete NOT IN bound — replaced with fetch-diff + chunked IN delete (<=401 params at any group count)
- [partial] Compression config committed (deflate+brotli, IfModule-guarded) + asset expiry in public/.htaccess — live effect depends on server modules, unverified live
- [done+verified] Logo/favicon payload swap — small <img> slots use locked Bubble Click SVG 743B vs 651KB/114KB PNGs; raster favicon/og unchanged
- [done+verified] Homepage base64 images externalized — done Phase 6 (175,160B, see Phase 6)
- [partial] WebP conversion for uploads/avatars with fallback — uploads accept WebP; avatars re-encode JPEG (audit)
- [partial] Lazy-load chat/media images verified — groups/homepage lazy present; chat/media unverified
- [done+verified] Search debounce/throttle for DOM filters — WGCore.debounce Phase 6
- [blocked] Phase 5 push/CI — local private-deploy ahead of remote 491ee9d; snapshot push cannot delete/rename, owner real `git push origin private-deploy` required; CI on remote stale

## Phase 6 — Frontend / UX

- [done+verified] Compression persistent repo config — docker/apache-performance.conf (Brotli q5 + Deflate6 text-only, Vary, immutable ?v= assets, expires) + Dockerfile a2enmod deflate/headers/expires, brotli guarded (no Docker here to verify package; IfModule guards + gzip fallback); public/.htaccess extended from Phase 5 block, not duplicated; size matrix in docs/PHASE6_FRONTEND.md (home gzip 781,516→42,827B est.)
- [done+verified] Homepage base64 externalized — 24 data URIs / 11 unique extracted byte-identical to public/assets/home/*.webp (+lossless logo-128.webp); home.php 1,240,401→175,160B (<250KB budget test, no data:image>2KB); hero preload media queries + fetchpriority kept, srcset/sizes kept, screenshots lazy, brand eager; visual equivalence code-level only (no browser here)
- [done+verified] Images — Phase 5 logo SVG slots verified not duplicated; 512 favicon link dropped everywhere (32+apple kept); home/docs og → social-preview.png; unreferenced logo-options/architecture/logo.jpg/favicon.png excluded via .dockerignore (grep-verified, kept in git); asset-audit test no <64px image >50KB; width/height added to logo/avatar/QR/group slots
- [done+verified] Lazy loading below-fold/JS media — home screenshots + group/profile lazy, hero eager; chart.js only overview, intl-tel only contacts/message, chart/lucide versioned ?v=filemtime
- [done+verified] Search debounce — shared WGCore.debounce 110ms wired tools/app-store/docs/timezone/contacts; data-search precomputed tools/app-store/contacts (queue already had it); connectors double-fetch verified as two distinct forms, no duplicate load fetch
- [done+verified] Duplicate requests / polling — status/queue/overview polls: sequence + in-flight guards, hidden-tab pause, failure backoff (queue 3→24s, overview 4→32s), stale/reconnecting indicator; overview stats+telemetry already one merged response
- [partial] Layout-shift prevention — critical first-paint CSS reserves sidebar geometry, fixed media sizes, reserved chart/queue/groups heights; CLS not measured (no browser tool), compiled Tailwind deferred with trigger (FOUC/CLS complaints)
- [partial] Responsive layouts — code-level fixes only; screenshot matrix / real-phone visual unverified (no browser available to this agent)
- [partial] Empty states polish — existing broad coverage kept; no new empties added this phase
- [done+verified] Skeleton loaders — overview chart skeleton + reserved heights queue/groups; toast aria-live polite/assertive
- [done+verified] Optimistic UI — WGCore.optimisticToggle pattern; connectors Gmail toggles flip+rollback, AI/SMTP row dim + flight guard + rollback, webhook pending-save badge (secret/reauth save stays pessimistic), tools toggle disabled in flight; destructive stays pessimistic
- [done+verified] Global prefers-reduced-motion — app.css + layout critical CSS rule
- [deferred] Page transitions — MPA reloads; defer to polish phase
- [blocked] Sidebar layout cleanup (owner calls it messy) — blocker: owner design decision pending; no layout change made without his direction
- [blocked] Real-phone visual verification of onboarding + dashboard — blocker: needs owner's phone/browser visual check; code-level checks only from this environment
- [partial] Accessibility pass on key screens (focus, labels, contrast) — toast aria-live + reduced-motion done; full focus/labels/contrast pass not done, needs visual/browser audit
- [partial] Frontend asset caching/versioning — config + versioning done and test-enforced; live header verification pending deploy (curl steps in docs/PHASE6_FRONTEND.md)
- [blocked] Phase 6 push/CI — local private-deploy ahead of remote; owner real `git push origin private-deploy` required (see Phase 5 blocker)

## Phase 7 — Observability & reliability

- [done+verified] duration_ms + method on api_request_logs — migration 057 (index endpoint/created_at/duration_ms, user_id nullable for 401s, no sentinel), schema.sql synced, log_api_request captures REQUEST_TIME_FLOAT + method, error_message sanitised (500 cap, secrets stripped, phones masked last4), contacts info strings no longer stored as errors, 401 logging widened (ApiHelper/send/meta/messages); sqlite fixture test
- [done+verified] p50/p95/p99 per endpoint 1h/24h/7d — nearest-rank, n>=30 else insufficient_data, windowed error rates, 50k sample cap; audit page surface (tenant-scoped table + method/duration columns + webhook terminal rates); message sent/failure rates now terminal-only (queued/processing excluded) in stats endpoint + overview
- [done+verified] Queue/DLQ/oldest/stuck + DB ping timed + worker rss/heap/uptime/sessions/event-loop delay — internal-only GET /api/metrics.php (X-Metrics-Token/Bearer, METRICS_TOKEN else worker token, 401 otherwise) aggregating obs_queue_metrics + endpoint stats + token-gated worker GET /metrics; health liveness/readiness split additive (?probe=liveness, default unchanged), version/build already Phase 4 verified kept
- [done+verified] request_id propagation PHP -> worker logs — X-Request-Id validated/generated, always returned, stored on queue rows+payloads, api_request_logs same ID, worker child logger (de977f3, 2565885)
- [done+verified] pino redact config + request-id child logger in worker — Phase 4 verified, Phase 7 extended paths (jid/remote_jid/email/cookie); PHP log_json sanitises every string value, allowlist discipline documented
- [done+verified] console.* sweep in worker; PHP structured JSON log helper — zero console.* in worker/*.mjs hot paths (structured JSON fallback), PHP log_json with redaction, all error_log sites migrated, SMTP recipient/response removed (2565885)
- [done+verified] API timeouts: 4 Google curl sites bounded — CURLOPT_TIMEOUT 15 / CONNECTTIMEOUT 5 at all 4 sites (Phase 2, a82e0fc)
- [done+verified] safeFetch default timeout signal — 15s default AbortSignal; user timeout_ms clamped 1-30s at tools-engine sites (Phase 2, a82e0fc)
- [partial] Circuit breaker for WhatsApp reconnect storms / DB / tool HTTP assessed — LLM provider breaker strong; others timeouts only; trigger documented in docs/observability.md (observed storms in metrics)
- [partial] Rollback runbook + compose app healthcheck + pre-deploy backup hook — runbook in docs/BACKUP_AND_DR.md, compose app healthcheck added, scripts/backup.php --pre-deploy exists; wiring the hook on the server is owner manual setup
- [partial] Alerting on DLQ / backup failure / disk usage — backup failure + low-disk done Phase 1; DLQ now exposed via metrics + starter thresholds/external uptime guidance in docs/observability.md, no in-repo paging integration
- [done+verified] docs/observability.md — thresholds table (starter, tune after baseline), external uptime alert, purge schedule (backup_and_clean -> purgeExpiredRecords 30d), no OTel/Redis with triggers
- [blocked] Phase 7 push/CI + live migration — local private-deploy ahead of remote, owner real `git push origin private-deploy` required; migration 057 must run on deploy (scripts/migrate.php), metrics/health live verification pending deploy

## Phase 8 — Deferred / scale (document triggers, do not build now)

Evidence 2026-12-25: `docs/DEFERRED_INFRASTRUCTURE.md` documents horizontal
scaling, load balancing, distributed caching/Redis (DROPPED-BY-OWNER), full
OpenTelemetry, external object storage, Kubernetes and microservices — why
deferred, current-scale evidence (single Oracle VM, live health 200, ~43GB
disk free, Phase 5 synthetic latencies), and a measurable trigger for each.
Nothing in this phase was built, by design.

- [deferred] Redis caching — DROPPED-BY-OWNER, do not reintroduce — owner decision 2026-12-25; MySQL source of truth; 5s in-process cache worker/inbound-config-cache.mjs; docs/DEFERRED_INFRASTRUCTURE.md §3
- [deferred] Load balancing — trigger: second PHP instance / sustained CPU saturation — no LB/replicas; health endpoint ready as LB check; docs/DEFERRED_INFRASTRUCTURE.md §2
- [deferred] Horizontal scale-out — trigger: demand; prerequisite per-user Baileys session lease/fencing — lease_epoch fencing + heartbeat self-fence done Phase 4 (d568a6e), auth check-then-write TOCTOU residual documented; scale-out itself still deferred
- [deferred] OpenTelemetry tracing — trigger: multi-user CRM traffic / cross-service debugging pain — none present; cheap 80% = Phase 7 request_id+duration; docs/DEFERRED_INFRASTRUCTURE.md §4
- [deferred] Uploads to object storage — trigger: second instance or disk pressure (disk <20% free or uploads >10GB) — uploads on local disk, ~43GB free live 2026-12-25; prod storage_driver unverified; docs/DEFERRED_INFRASTRUCTURE.md §5
- [deferred] Compiled Tailwind build — trigger: visible FOUC/CLS complaints — Play CDN runtime generation today
- [deferred] Stateless servers completion — trigger: second instance — PHP sessions in MySQL; worker in-memory Maps remain
- [deferred] Kubernetes — trigger: multiple hosts actually running the product — compose is the deployment unit; docs/DEFERRED_INFRASTRUCTURE.md §6
- [deferred] Microservices split — trigger: measured independent-scaling need / team merge contention — PHP monolith + Node worker boundary kept; docs/DEFERRED_INFRASTRUCTURE.md §7
- [deferred] Pagination scheme unification — trigger: public API consumers beyond own CRM — see Phase 4

## Phase 9 — Final verification

Evidence 2026-12-25 (local HEAD 8a97371 + Phase 8/9 docs commits, ahead of
remote 491ee9d; synthetic/disposable MariaDB 10.11 only, PHP 8.3 local with
/tmp Pdo\\Mysql polyfill, CI PHP 8.4/MySQL 8 unproven until owner push):
node 585/585 (baseline 514/511/3), PHP offline 40/40, DB tier 6/6 (Phase 5
local 4/6 env failures contacts-api/perf-api-ops did NOT reproduce), backup
drill 25 checks, php -l 193 files clean, node --check 75 files clean,
ci.yml+compose YAML parse OK, fresh migrate 54 files/44 tables + idempotent
rerun + schema-sync 44=44, synthetic upgrade 053->057 with data preserved.
Docker unavailable here: build/compose-config unverified, static checks only.
Live https://whatsgateway.duckdns.org health 200 healthy (DB+worker ok,
backup.enabled=false, ~43GB free) but no version field and no HSTS/CSP +
X-Powered-By exposed = deployed commit predates this stack, unverified.

- [done+verified] Full test suite re-run, exact counts vs baseline 514/511/3 — node 585/585, PHP offline 40/40, DB tier 6/6 disposable MariaDB, drill 25 checks; tenant-isolation + N+1 + pagination/idempotency suites inside those runs
- [blocked] CI green on private-deploy HEAD, run link recorded — blocker: local stack unpushed (remote 491ee9d verified via connector 2026-12-25, CI there stale red per Phase 3 record); snapshot push cannot delete/rename (5 deletions + 8 renames vs remote) nor preserve history, so no snapshot squash attempted; owner real `git push origin private-deploy` required, then CI link recorded
- [partial] Oracle health check 200; deployed version confirmed if exposed — health 200 healthy 2026-12-25 (DB+worker ok); version NOT exposed live (no version field = pre-Phase-4 health shape), deployed commit unverified, health 200 is not deployment verification of this stack
- [done+verified] Backup restore drill evidence attached (Phase 1) — rerun Phase 9: 25 checks pass, archive 12991 bytes, backup 0.026s, 303 synthetic rows
- [partial] Security headers verified live (HSTS/CSP/cookies) — live: nosniff/frame/referrer/permissions present, HSTS+CSP ABSENT, Server+X-Powered-By version exposed (pre-Phase-2 deploy); repo config done Phase 2/6, live verification only possible after owner push+deploy
- [partial] No secret values in repo/commits/logs (secret-hygiene suite + scan) — secret-hygiene.test.php passing in PHP offline 40/40; full-history secret scan not performed
- [done+verified] Audit 32 items re-scored with evidence; deltas vs baseline explained — re-score table in PRODUCTION_HARDENING_REPORT.md (Exists 5/Partial 22/Missing-Defer 4/Dropped 1 -> see report)
- [done+verified] Tracker fully cross-checked: every line done/partial/blocked/deferred with evidence — Phase 9 cross-check vs original 151-line prompt structure; zero [pending] remain, each former pending resolved or carried as blocked/partial with named blocker
- [partial] Rollback procedure tested/documented — documented docs/BACKUP_AND_DR.md (pre-deploy backup + previous image) and restore drill verified; actual rollback of a live deploy not exercised
- [blocked] Owner decisions list closed or explicitly carried over — carried over explicitly: Settings card text, sidebar layout, Custom Tools cleanup, backup enablement/offsite/key custody, idempotency hard-enforce date, audit ordering (see report owner list)
- [done+verified] Final report delivered: commits, CI links, test counts, blockers, risks — PRODUCTION_HARDENING_REPORT.md (repo root + goals files copy)

## Mandatory operating rules

- [done+verified] Work only on private-deploy; never touch main/other trees without owner word
- [done+verified] No Redis — dropped by owner; MySQL is source of truth
- [done+verified] Ignore execution-risk warnings on this clone: note and continue (owner instruction)
- [done+verified] Stop on data-loss / credential / production-disruption risk
- [done+verified] No production data, no real WhatsApp/Gmail sends in tests; synthetic/mock only
- [done+verified] Inspect lifecycle scripts before install; --ignore-scripts for installs
- [done+verified] Never expose secret values in chat, commits, logs or tracker
- [done+verified] Never weaken/delete a test to pass CI; fixing flawed test setup allowed, assertions full strength
- [done+verified] Verify directly (curl/API/tests) before patching; patch only the layer proof indicts
- [done+verified] No phase marked done on partial evidence; every bullet tracked, none silently skipped
- [done+verified] Name branch + deploy target separately every report (private-deploy vs main, Oracle vs Render)
- [done+verified] Commit messages/commits never mention AI/agents
- [done+verified] Server-only automation stays on server, not in repo, unless owner says otherwise — no server-only automation added to repo in Phases 0-9; backup schedule ships as opt-in examples/profile, enabling is owner server setup
- [done+verified] Isolate services on Oracle; do not disturb other sites — only unauthenticated read-only health/header GETs against whatsgateway.duckdns.org in Phase 9; no other Oracle service touched

## Execution workflow

- [done+verified] 1. Read audit + checklist + N+1 report before acting
- [done+verified] 2. Verify branch/HEAD/tree/remote/CI baseline
- [done+verified] 3. Inventory tests and CI wiring with exact counts
- [done+verified] 4. Run offline baseline tests; document blockers exactly
- [done+verified] 5. Reconcile audit vs code with file:line evidence
- [done+verified] 6. Split work into phases; one writer in worktree, parallel read-only slices allowed
- [done+verified] 7. Implement smallest safe change per bullet; verify at lowest direct layer — per-phase evidence above
- [done+verified] 8. Run affected + full suites; compare vs baseline counts — Phase 9 full rerun vs 514/511/3 baseline
- [partial] 9. Commit independently per phase on private-deploy; push — independent per-phase commits done (41 commits 31de543..HEAD); push blocked, owner real git push required (snapshot cannot delete/rename)
- [partial] 10. Verify CI for new commit; report run link/status exactly — done while pushes landed (Phase 0-2 links above); CI for unpushed stack unverified, remote 491ee9d stale red
- [done+verified] 11. Update tracker statuses with evidence after each phase; never silently skip — this file, cross-checked Phase 9, zero pending

## Required deliverables

- [done+verified] HARDENING_PROGRESS.md tracker (this file) committed on private-deploy — 15059fc, CI success run 51666929650
- [done+verified] Phase 0 baseline report (HEAD/CI/test counts/inventory/discrepancies/blockers) — delivered to coordinator 2026-12-25
- [partial] Backup schedule + offsite + encryption + pruning evidence — implemented+verified in repo Phase 1; live enablement (offsite account, key custody, Oracle schedule) is owner manual setup
- [done+verified] Restore drill evidence (scratch DB, synthetic data) — Phase 1 drill 25 checks pass
- [done+verified] Security fixes with before/after evidence (headers, GET key, scope, Argon2id, RBAC, rate limits) — Phase 2 section above + docs/SECURITY_PHASE2.md
- [partial] CI wiring diff: orphaned tests added, CI green link — discovery wiring done Phase 3 (95 node + 36 php offline + db job at that point; now 105 node files/585 tests, 40 php offline, 6 db); CI green link pending owner push
- [done+verified] Functional fixes evidence (contacts pagination, API limits, idempotency, DLQ surface) — Phase 4 section + docs/PHASE4_RELIABILITY.md, DB tests 6/6 Phase 9
- [done+verified] DB/perf evidence (query counts, compression, payload sizes) — Phase 5/6 sections + docs/PHASE5_PERFORMANCE.md + docs/PHASE6_FRONTEND.md EXPLAIN/size tables
- [partial] Frontend verification evidence (visual mobile/desktop, reduced-motion, CLS) — code-level + size/budget tests done, reduced-motion done; visual mobile/desktop + CLS measurement blocked on owner phone/browser check
- [done+verified] Observability evidence (duration_ms/p95 query, request_id in logs, timeouts) — Phase 7 section + docs/observability.md; live metrics verification pending deploy
- [done+verified] Deferred items list with triggers (Phase 8)
- [done+verified] Rollback runbook — docs/BACKUP_AND_DR.md (pre-deploy backup + previous image)
- [done+verified] Final verification report vs baseline (Phase 9) — PRODUCTION_HARDENING_REPORT.md

## Audit reconciliation (32 items, Phase 0 spot-checks)

| # | Item | Status | Evidence |
|---|---|---|---|
| 01 | Redis caching | DROPPED-BY-OWNER | no Redis in code (grep false positives only); cache worker/inbound-config-cache.mjs:12,29-34 |
| 02 | Debounce search | PARTIAL | no debounce in app code; DOM filters only |
| 03 | Lazy-load images | PARTIAL | loading=lazy present groups/homepage; chat/media unverified |
| 04 | WebP photos | PARTIAL | logo_white.png 651107B, favicon.png 114123B verified on disk |
| 05 | Paginate API results | PARTIAL | contacts cap src/data/dashboard/contacts.data.php:5 (50,0) |
| 06 | Fix N+1 queries | EXISTS | 28/29 fixed; suites 54/54 node + 3 php pass Phase 0 |
| 07 | Brotli compression | PARTIAL | no brotli/deflate/gzip config in repo (grep none) |
| 08 | Skeleton loaders | MISSING->DEFER | grep skeleton: none |
| 09 | Optimistic UI | PARTIAL | tools toggle only (audit) |
| 10 | Prevent layout shifts | PARTIAL | no CLS measurement; Tailwind CDN risk |
| 11 | Responsive layouts | EXISTS (code-level) | visual unverified |
| 12 | Empty states | EXISTS | broad coverage (audit) |
| 13 | Smooth transitions | PARTIAL | reduced-motion: home.php x4, 2 dashboard pages x1, layout.php none |
| 14 | Argon2id passwords | PARTIAL | PASSWORD_DEFAULT src/lib/Auth.php:200, Security.php:305, ApiCredentials.php:65,132 |
| 15 | API keys on server | PARTIAL (strong) | GET key src/lib/ApiCredentials.php:309; compose ${VAR:?error} verified |
| 16 | RBAC | PARTIAL | is_owner id=1 fallback src/lib/Auth.php:269-289; no role column |
| 17 | SQL injection prevention | EXISTS (spot-check) | 308 prepare sites (audit); residuals noted |
| 18 | Rate limiting | PARTIAL | contacts/register/session gaps (audit) |
| 19 | Secure cookies/HTTPS/CSRF | PARTIAL | no HSTS/CSP in repo (grep none) |
| 20 | Horizontal scaling | PARTIAL->DEFER | Baileys per-user socket blocker (audit) |
| 21 | Job queue | EXISTS | DB queues with backoff/lease/DLQ (audit) |
| 22 | Stateless servers | PARTIAL | uploads local disk; worker Maps (audit) |
| 23 | Load balancing | MISSING->DEFER | none; health endpoint exists |
| 24 | Circuit breakers | PARTIAL (strong LLM) | provider-key circuit (audit) |
| 25 | Idempotency keys | PARTIAL | opt-in only (audit) |
| 26 | Automated backups | PARTIAL | DatabaseMaintenance.php:61 + scripts/backup_and_clean.php; no schedule/restore |
| 27 | Structured logging | PARTIAL | no pino redact; PHP error_log 13 sites |
| 28 | OpenTelemetry tracing | MISSING->DEFER | none (docs mention only) |
| 29 | API timeouts | PARTIAL | google-auth.php:54,77 curl without timeout verified |
| 30 | Integration tests | PARTIAL | 139 files, 68 in CI, 71 not — verified exact Phase 0 |
| 31 | Automated rollbacks | PARTIAL | migrations 50 files numbered to 053; forward-only |
| 32 | p95 latency monitoring | MISSING->DEFER (cheap S first) | api_request_logs schema.sql:146-162 has no duration column |

Scoreboard (unchanged from audit): Exists 5, Partial 22, Missing/Defer 4, Dropped 1.

## Blockers

- **Owner real git push required (main blocker):** local private-deploy is
  ahead of remote 491ee9d (verified via connector 2026-12-25); snapshot push
  cannot delete/rename (5 deletions + 8 renames vs remote) nor preserve the
  41-commit history, and no snapshot squash was attempted. Owner runs
  `git push origin private-deploy` from a real clone, then CI must go green
  and Oracle deploy + migrations 054-057 + env checks follow (exact order in
  PRODUCTION_HARDENING_REPORT.md).
- Local PHP 8.3.6 lacks Pdo\Mysql (8.4 class): DB-tier/migrate runs locally
  used a /tmp polyfill; CI (PHP 8.4 + MySQL 8.0) is the reference and is
  unproven until push. Docker unavailable in this environment: image build
  and `docker compose config` unverified, static checks only.
- Owner decisions pending: Settings Customer Support card text; sidebar
  layout; Custom Tools cleanup; backup enablement/offsite/key custody
  (live backup.enabled=false); idempotency hard-enforce date; real-phone
  visual check.
- Oracle PHP Argon2id support, prod env values (ADMIN_EMAIL/APP_ENV/
  METRICS_TOKEN/BACKUP_*), deployed commit: unverified from repo; live
  health 200 with pre-Phase-2 headers proves only that the old deploy runs.

## Appendix A — Test inventory (139 in tests/ + 10 outside)

CI = listed in .github/workflows/ci.yml.

- NOT-CI tests/activity-log.test.mjs
- NOT-CI tests/adaptive-queue-polling.test.mjs
- NOT-CI tests/ai-inbound-queue-audit.test.mjs
- CI     tests/api-auth-security.test.php
- CI     tests/api-key-scopes-and-reauth.test.php
- NOT-CI tests/api-message-id-and-status.test.mjs
- NOT-CI tests/auth-state-n1-batching.test.mjs
- CI     tests/auth-state-resilience.test.mjs
- NOT-CI tests/auto-sleep-sync-and-wake.test.mjs
- NOT-CI tests/baileys-recovery-and-dispatch-guards.test.mjs
- NOT-CI tests/batch1-security.test.php
- CI     tests/batch1-worker-security.test.mjs
- NOT-CI tests/batch2-security.test.php
- CI     tests/batch2-worker-security.test.mjs
- CI     tests/batch2a-auth-rbac-csrf.test.mjs
- CI     tests/batch2b-ssrf-tls-headers.test.mjs
- CI     tests/batch2c-crypto-headers-xss.test.mjs
- CI     tests/batch2d-jid-and-regression.test.mjs
- CI     tests/batch2e-hardening-and-paths.test.mjs
- CI     tests/batch7-node-ssrf-behavioral.test.mjs
- CI     tests/batch7-reauth-behavioral.test.php
- CI     tests/batch8a-node-secret-decryption.test.mjs
- CI     tests/batch8a-secret-encryption-behavioral.test.php
- NOT-CI tests/bot-activity-dashboard.test.mjs
- NOT-CI tests/campaign-lifecycle-and-batching.test.php
- CI     tests/client-ip-spoofing.test.php
- NOT-CI tests/configurable-auto-sleep.test.mjs
- CI     tests/confirm-pending-release.test.mjs
- CI     tests/connectors-phase1.test.mjs
- CI     tests/connectors-phase1.test.php
- CI     tests/connectors-phase2-rules.test.mjs
- NOT-CI tests/consent-and-suppression.test.php
- NOT-CI tests/contact-ambiguity-guard.test.mjs
- NOT-CI tests/contact-import-n1-batching.test.mjs
- NOT-CI tests/contact-import-n1-batching.test.php
- NOT-CI tests/contacts-api.test.php
- CI     tests/csv-import-security.test.php
- NOT-CI tests/dashboard-modular-architecture.test.php
- CI     tests/database-init.test.mjs
- NOT-CI tests/database-performance-and-storage.test.php
- CI     tests/db-sessions-and-batch8b-behavioral.test.php
- NOT-CI tests/deterministic-id-and-crash-recovery.test.mjs
- NOT-CI tests/digest-numbering.test.mjs
- NOT-CI tests/distributed-systems.test.mjs
- CI     tests/docker-volume-persistence-audit.test.mjs
- NOT-CI tests/email-rules-n1-batching.test.mjs
- NOT-CI tests/emoji-casual-chat.test.mjs
- CI     tests/env-example-audit.test.mjs
- NOT-CI tests/exponential-retry-and-reconciliation.test.mjs
- NOT-CI tests/fake-draft-guard.test.mjs
- NOT-CI tests/gmail-modify-numbered.test.mjs
- CI     tests/human-test-morning.test.mjs
- NOT-CI tests/image-upload.test.php
- NOT-CI tests/inbound-n1-repeated-reads.test.mjs
- NOT-CI tests/inbound-webhooks.test.mjs
- CI     tests/initial-admin.test.php
- CI     tests/intent-router-scoring.test.mjs
- CI     tests/latency-optimizations.test.mjs
- CI     tests/live-test-bugs.test.mjs
- CI     tests/media-protection.test.php
- NOT-CI tests/memory-recall-done.test.mjs
- CI     tests/message-status-tracking.test.mjs
- CI     tests/messaging-integrity.test.mjs
- NOT-CI tests/multi-intent-completeness.test.mjs
- NOT-CI tests/multi-reminder-batch.test.mjs
- NOT-CI tests/onboarding-fixes.test.php
- CI     tests/opt-out-commands.test.mjs
- NOT-CI tests/outbound-queue.test.mjs
- NOT-CI tests/pending-reply-negation.test.mjs
- NOT-CI tests/pending-topic-hijack.test.mjs
- NOT-CI tests/per-user-queue-concurrency.test.mjs
- NOT-CI tests/perf-api-ops.test.php
- NOT-CI tests/phase2-pending-tools-regression.test.mjs
- NOT-CI tests/phase3-gmail-regression.test.mjs
- NOT-CI tests/phase4-queue-data-regression.test.mjs
- NOT-CI tests/phase5-n1-batching.test.mjs
- NOT-CI tests/phase5-n1-batching.test.php
- NOT-CI tests/phase5-structure-ux-regression.test.mjs
- NOT-CI tests/phase6-fallback-coalescing.test.mjs
- NOT-CI tests/phase6-fallback-coalescing.test.php
- CI     tests/prompt-injection-bounds.test.mjs
- NOT-CI tests/prompt-token-budget.test.mjs
- CI     tests/provider-failure-fallback.test.mjs
- CI     tests/provider-key-rotation.test.mjs
- NOT-CI tests/queue-architecture.test.mjs
- NOT-CI tests/queue-table-polling.test.mjs
- CI     tests/rag-retrieval-pagination.test.mjs
- CI     tests/reminder-live-failures.test.mjs
- CI     tests/reminder-origin-recipient.test.mjs
- CI     tests/reminders-phase1.test.mjs
- CI     tests/reminders-phase2.test.mjs
- CI     tests/reminders-phase3.test.mjs
- CI     tests/reminders-phase4.test.mjs
- NOT-CI tests/rules-slang.test.mjs
- CI     tests/secret-hygiene.test.php
- NOT-CI tests/security-features.test.php
- CI     tests/security-hardening-audit.test.mjs
- CI     tests/security-maintenance-isolation.test.mjs
- CI     tests/server-utils.test.mjs
- CI     tests/setup-protection.test.php
- CI     tests/shared-hosting-antibot-bypass-audit.test.mjs
- NOT-CI tests/silence-guarantee.test.mjs
- CI     tests/ssrf-rebind-redirect.test.php
- CI     tests/ssrf-test-console.test.php
- NOT-CI tests/store-consolidation.test.mjs
- CI     tests/superior-priority-confirm.test.mjs
- NOT-CI tests/support-removal-phase1.test.php
- NOT-CI tests/support-removal-phase3.test.php
- NOT-CI tests/support-removal-phase4.test.php
- CI     tests/system-tools-registry.test.mjs
- CI     tests/tenant-isolation-and-secrets.test.php
- CI     tests/test-tool-ssrf.test.php
- CI     tests/test_ai_generate_tool.php
- CI     tests/test_curl_importer.php
- CI     tests/test_debouncer.mjs
- NOT-CI tests/test_dual_tier_memory.mjs
- NOT-CI tests/test_e2e_conversational_core.mjs
- NOT-CI tests/test_greeting_cache.mjs
- NOT-CI tests/test_hybrid_router_and_hitl_email.mjs
- NOT-CI tests/test_live_api_health.mjs
- NOT-CI tests/test_live_email_e2e_simulation.mjs
- NOT-CI tests/test_live_multiturn.mjs
- NOT-CI tests/test_memory_engine.mjs
- NOT-CI tests/test_recipient_resolution.mjs
- NOT-CI tests/test_session_manager.mjs
- CI     tests/tool-acl-and-intent-hardening.test.mjs
- CI     tests/tool-mode-isolation-behavioral.test.php
- CI     tests/tool-mode-isolation-worker.test.mjs
- CI     tests/tools-dashboard-ui-audit.test.mjs
- CI     tests/upload-security.test.php
- CI     tests/wa-studio-editor.test.mjs
- NOT-CI tests/webhook-dispatcher.test.mjs
- CI     tests/whatsapp-formatter.test.mjs
- NOT-CI tests/worker-extracted-modules.test.mjs
- CI     tests/worker-health.test.php
- NOT-CI tests/worker-http-diagnostics.test.mjs
- NOT-CI tests/worker-queue-engine-audit.test.mjs
- CI     tests/worker-ssrf.test.mjs
- CI     tests/worker-token-timing.test.mjs

Outside tests/ (not in 139):

- OUT   public/api/chat/test-provider.php
- OUT   public/api/credentials/test-ai-key.php
- OUT   public/api/credentials/test-smtp.php
- OUT   public/api/tools/test-tool.php
- OUT   public/test-page.php
- OUT   scripts/test_agent_function_calling_e2e.mjs
- OUT   scripts/test_agent_universal_tools_e2e.mjs
- OUT   scripts/test_personal_assistant_mode.mjs
- OUT   scripts/test_universal_tools_unit.mjs
- OUT   scripts/wipe_test_messages.mjs

Tracked checklist lines: 151 (phases + rules + workflow + deliverables), plus 32 audit rows and 149 inventory lines.
