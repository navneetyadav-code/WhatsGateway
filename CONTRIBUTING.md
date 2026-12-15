# Contributing to WhatsGateway

Welcome! Thank you for your interest in contributing to **WhatsGateway** (`navneetyadav-code/WhatsGateway`). Whether you are fixing a typo, adding tests, improving accessibility, or hardening security, we appreciate your help.

> [!IMPORTANT]
> **Branch Target Rule (Non-Negotiable):**
> Always branch from **`private-deploy`** and open Pull Requests targeting **`private-deploy`**, **never `main`**.
> Maintainers promote `private-deploy` to `main` only after verification and release checks pass.

---

## Table of Contents

- [What WhatsGateway Is (and Is Not)](#what-whatsgateway-is-and-is-not)
- [Ways to Contribute](#ways-to-contribute)
- [Before You Write Code](#before-you-write-code)
- [Git Workflow & Branching](#git-workflow--branching)
- [Architecture Map](#architecture-map)
- [Development Setup](#development-setup)
  - [Option A: Docker Compose (Recommended for Quick Start)](#option-a-docker-compose-recommended-for-quick-start)
  - [Option B: Local Setup (PHP + Node.js + MySQL/MariaDB/TiDB)](#option-b-local-setup-php--nodejs--mysqlmariadbtidb)
- [Environment, Secrets & Privacy](#environment-secrets--privacy)
- [Development Rules & Invariants](#development-rules--invariants)
- [Running Tests & Checks](#running-tests--checks)
- [Commit Messages & Pull Requests](#commit-messages--pull-requests)
- [Review Process](#review-process)
- [Security Reporting](#security-reporting)
- [Code of Conduct & License](#code-of-conduct--license)
- [Troubleshooting](#troubleshooting)

---

## What WhatsGateway Is (and Is Not)

- **What it is:** A self-hosted WhatsApp gateway, web dashboard, and AI assistant built with **PHP 8.2+** (`public/`, `src/`), a **Node.js 20** worker powered by **Baileys** (`worker/`), and **MySQL 8 / MariaDB / TiDB**.
- **What it is not:** It is **not** Meta's official WhatsApp Cloud API. It uses WhatsApp Web linked-device automation via Baileys.
- **Product scope:** AI assistant features are **personal-assistant first** (owner-centric workflows such as reminders, memory, contacts, and owner-approved messaging), while existing **support** mode features remain strictly isolated.
- **Consent, opt-in & anti-spam:** Contributions must respect recipient consent, opt-in contact management, session rate limiting, and transparent sender behavior. Do not add features designed for unsolicited bulk messaging or anti-bot/platform-policy evasion.

---

## Ways to Contribute

- **Bug fixes:** Reproduce the issue, add a regression test, and submit a focused fix.
- **Features & enhancements:** Propose significant changes in an issue first so maintainers can align on scope and mode isolation.
- **Tests:** Improve coverage across PHP security/behavioral tests (`tests/*.php`) or Node worker/UI tests (`tests/*.mjs`).
- **Documentation:** Clarify setup steps, API docs, or architecture notes.
- **UI, UX & accessibility:** Improve keyboard navigation, contrast, responsive layouts, and clear in-page feedback in `src/pages/` and `public/assets/`.
- **Security fixes:** Report vulnerabilities privately via [SECURITY.md](SECURITY.md) rather than opening a public issue or PR.

---

## Before You Write Code

1. **Search existing issues and PRs** in [navneetyadav-code/WhatsGateway](https://github.com/navneetyadav-code/WhatsGateway/issues) to avoid duplicate work.
2. **Look for beginner-friendly issues:** Check the [`good first issue`](https://github.com/navneetyadav-code/WhatsGateway/issues?q=is%3Aissue+is%3Aopen+label%3A%22good+first+issue%22) label. If none are currently open, feel free to open an issue proposing a documentation fix, test addition, or small bug fix first.
3. **Claim an issue before starting:** Comment on the issue to express interest and wait for maintainer acknowledgement/assignment before investing major effort.
4. **Propose large features first:** Open a feature proposal issue describing the use case, affected mode (`personal` vs `support`), and any schema/API changes before writing code.
5. **Keep PRs focused:** One logical fix or feature per PR makes review faster and safer.

---

## Git Workflow & Branching

1. **Fork** `navneetyadav-code/WhatsGateway` on GitHub and clone your fork:
   ```bash
   git clone https://github.com/<your-username>/WhatsGateway.git
   cd WhatsGateway
   git remote add upstream https://github.com/navneetyadav-code/WhatsGateway.git
   ```
2. **Sync `private-deploy` and create a feature branch from it:**
   ```bash
   git fetch upstream private-deploy
   git checkout -b fix/your-short-slug upstream/private-deploy
   ```
   Example branch names:
   - `feat/reminder-timezone-label`
   - `fix/webhook-ssrf-check`
   - `docs/contributing-guide`
   - `test/contact-search-ranking`
3. **Never commit directly to `main` or `private-deploy`**, and **always target `private-deploy`** when opening your PR.

---

## Architecture Map

| Path | Purpose |
| :--- | :--- |
| `public/` | Web-accessible PHP entrypoints, dashboard routes, and REST API endpoints (`public/api/`). |
| `public/assets/` | Frontend JavaScript, CSS, and static UI assets. |
| `src/` | Core PHP libraries (`src/lib/`), bootstrap/auth/crypto helpers, dashboard pages (`src/pages/`), and data loaders (`src/data/`). |
| `worker/` | Node.js 20 Baileys WhatsApp worker (`worker/server.mjs`), LLM dispatcher, system tools (`worker/system-tools/`), reminders, and queue sender. |
| `migrations/` | Numbered, idempotent SQL migration files (`001_...sql`, `037_...sql`, etc.). |
| `scripts/` | CLI utilities including `scripts/migrate.php` (database migrations) and maintenance scripts. |
| `tests/` | PHP offline unit/security tests (`*.php`) and Node.js test suites (`*.mjs`). |
| `Dockerfile`, `docker-compose.yml`, `docker/` | Container build and local Docker Compose stack definitions. |
| `quickstart/` | Quickstart examples and helper guides. |

**Where changes belong:**
- **Dashboard UI, auth, REST endpoints, DB CRUD, SSRF/HTML/CSRF guards:** `src/` and `public/`.
- **WhatsApp socket lifecycle, message queue dispatch, inbound AI/chat handling, reminders, system tools:** `worker/`.
- **Schema changes:** New numbered SQL file in `migrations/` (and keep `schema.sql` / migration helpers consistent).

---

## Development Setup

### Option A: Docker Compose (Recommended for Quick Start)

`docker-compose.yml` runs the PHP/Apache app + Node worker on `http://localhost:8080` alongside a MySQL service. It **requires** strong values in `.env` (Compose will fail if `APP_KEY` or `WORKER_TOKEN` are unset).

1. **Copy `.env.example` to `.env`:**
   ```bash
   cp .env.example .env
   ```
2. **Edit `.env` and replace placeholder secrets** with strong local values:
   - `APP_KEY`: random 32+ character string
   - `WORKER_TOKEN`: random 32+ character string
   - `DB_PASSWORD` / `MYSQL_ROOT_PASSWORD`: non-empty local passwords
   - `INITIAL_ADMIN_EMAIL` and `INITIAL_ADMIN_PASSWORD` (12+ characters) for initial admin bootstrap
3. **Build and start the stack:**
   ```bash
   docker compose up --build
   ```
4. **Open** `http://localhost:8080` in your browser and sign in with your configured initial admin credentials (or complete setup if prompted).
5. **WhatsApp pairing caution:** When linking a device via QR code, **only use your own dedicated test WhatsApp number**. Never link a production or personal primary account during untrusted local testing.

---

### Option B: Local Setup (PHP + Node.js + MySQL/MariaDB/TiDB)

**Prerequisites:**
- **PHP 8.2+** with extensions: `pdo_mysql`, `curl`, `mbstring`, `openssl`, `fileinfo`, `zip` (CI also uses `pdo`, `pdo_sqlite`, `json`)
- **Node.js 20** (matches `.github/workflows/ci.yml`)
- **MySQL 8**, **MariaDB**, or **TiDB**
- Apache, Nginx, or XAMPP pointing document root to `public/`

**Steps:**
1. **Configure environment:**
   ```bash
   cp .env.example .env
   ```
   Set `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD`, `APP_KEY` (32+ chars), `WORKER_TOKEN` (32+ chars), `WORKER_PORT=3107`, and `INITIAL_ADMIN_EMAIL` / `INITIAL_ADMIN_PASSWORD` in `.env`.
2. **Run database migrations:**
   ```bash
   php scripts/migrate.php
   ```
3. **Install worker dependencies and start the worker:**
   ```bash
   cd worker
   npm ci
   npm start
   ```
   *(On Windows, `start-worker.bat` is also available in the repository root.)*
4. **Serve `public/`** via Apache/Nginx/XAMPP and verify the app in your browser.

---

## Environment, Secrets & Privacy

- **Never commit:** `.env`, `worker/node_modules/`, WhatsApp auth/session directories, log files, or database dumps.
- **Replace all placeholders:** Never reuse `.env.example` placeholder keys in real deployments.
- **Mask sensitive data:** Always mask phone numbers (e.g., `+1***7777`), API keys, tokens, JIDs, and emails in issues, PR descriptions, screenshots, and test fixtures.

---

## Development Rules & Invariants

1. **Focused diffs & existing patterns:** Reuse existing helpers (`src/lib/`, `worker/server-utils.mjs`, etc.) instead of duplicating logic.
2. **Mode isolation (`personal` vs `support`):** Tools and prompts must strictly respect `agent_mode`. Personal tools must never be visible or executable in support mode, and vice versa.
3. **No hardcoded tool-name lists in production:** Tool availability must come from the registry, database configuration, and mode/ACL checks rather than hardcoded allowlists in prompt/runtime logic.
4. **Tool confidentiality:** Never disclose, list, confirm, or deny internal tool names/slugs to any user (including admin/owner); separate disclosure rules from task execution.
5. **Confirmation before mutating/send actions:** Actions like sending WhatsApp messages, sending emails, or creating/cancelling/rescheduling reminders stage a draft in `ai_pending_actions` for explicit owner confirmation (`Yes` / `Cancel`) and must never auto-send silently.
6. **SSRF & outbound URL protection:** Validate all outbound HTTP/webhook/API targets against loopback, RFC 1918 private ranges, link-local, and cloud metadata IPs (`assert_safe_outbound_url` in PHP, `assertSafeHostTarget` / `safeFetch` in Node).
7. **Database migrations:**
   - Always add a **new numbered migration** in `migrations/` (e.g., `migrations/039_your_change.sql`).
   - **Never edit an already-applied migration.**
   - Make migrations idempotent and backwards-compatible where possible.
8. **Test integrity:** **Never delete or weaken assertions** in existing tests to make a failing check pass.

---

## Running Tests & Checks

`.github/workflows/ci.yml` is the source of truth for CI checks. Note that `worker/package.json` only defines `"start"` — there is **no `npm test` script**; run Node tests directly with `node --test`.

### What to Run by Change Type

- **Docs-only changes:** Verify Markdown links/paths and `git diff --check`.
- **PHP changes (`src/`, `public/`, `scripts/`):** Run PHP lint + the PHP CI test list.
- **Worker / frontend JS changes (`worker/`, `public/assets/`):** Run JS syntax checks (`node --check`) + the Node CI test list (or affected suites locally + full CI list before PR).
- **Migration changes (`migrations/`):** Test `php scripts/migrate.php` cleanly and run `tests/database-init.test.mjs`.

### PHP Lint & Tests

- **Linux / macOS:**
  ```bash
  find src config public scripts tests -type f -name "*.php" -print0 | xargs -0 -n 1 php -l
  ```
- **Windows (PowerShell):**
  ```powershell
  Get-ChildItem -Path src,config,public,scripts,tests -Recurse -Filter *.php | ForEach-Object { php -l $_.FullName; if ($LASTEXITCODE -ne 0) { exit 1 } }
  ```
- **Run a specific PHP test:**
  ```bash
  php tests/ssrf-test-console.test.php
  php tests/test-tool-ssrf.test.php
  ```
- **Run the full PHP CI suite:** See `php-ci` in [.github/workflows/ci.yml](.github/workflows/ci.yml) (all 20 files under `tests/*.php`).

### Node.js Syntax & Tests

- **Install dependencies (CI-exact):**
  ```bash
  cd worker && npm ci && cd ..
  ```
- **Syntax check (Linux / macOS):**
  ```bash
  find worker public/assets -maxdepth 3 \( -name "*.mjs" -o -name "*.js" \) ! -path "*/node_modules/*" ! -name "chart.min.js" -print0 | xargs -0 -n 1 node --check
  ```
- **Syntax check (Windows PowerShell):**
  ```powershell
  Get-ChildItem -Path worker,public\assets -Recurse -Include *.mjs,*.js | Where-Object { $_.FullName -notmatch 'node_modules' -and $_.Name -ne 'chart.min.js' } | ForEach-Object { node --check $_.FullName; if ($LASTEXITCODE -ne 0) { exit 1 } }
  ```
- **Run specific Node test suites:**
  ```bash
  node --test tests/system-tools-registry.test.mjs tests/tool-mode-isolation-worker.test.mjs
  ```

<details>
<summary>Full Node.js CI test command from .github/workflows/ci.yml</summary>

```bash
node --test \
  tests/batch1-worker-security.test.mjs \
  tests/batch2-worker-security.test.mjs \
  tests/batch2a-auth-rbac-csrf.test.mjs \
  tests/batch2b-ssrf-tls-headers.test.mjs \
  tests/batch2c-crypto-headers-xss.test.mjs \
  tests/batch2d-jid-and-regression.test.mjs \
  tests/batch2e-hardening-and-paths.test.mjs \
  tests/security-hardening-audit.test.mjs \
  tests/worker-ssrf.test.mjs \
  tests/test_debouncer.mjs \
  tests/docker-volume-persistence-audit.test.mjs \
  tests/env-example-audit.test.mjs \
  tests/security-maintenance-isolation.test.mjs \
  tests/shared-hosting-antibot-bypass-audit.test.mjs \
  tests/worker-token-timing.test.mjs \
  tests/tools-dashboard-ui-audit.test.mjs \
  tests/wa-studio-editor.test.mjs \
  tests/database-init.test.mjs \
  tests/messaging-integrity.test.mjs \
  tests/prompt-injection-bounds.test.mjs \
  tests/batch7-node-ssrf-behavioral.test.mjs \
  tests/tool-acl-and-intent-hardening.test.mjs \
  tests/tool-mode-isolation-worker.test.mjs \
  tests/batch8a-node-secret-decryption.test.mjs \
  tests/system-tools-registry.test.mjs \
  tests/latency-optimizations.test.mjs \
  tests/intent-router-scoring.test.mjs \
  tests/confirm-pending-release.test.mjs \
  tests/whatsapp-formatter.test.mjs \
  tests/auth-state-resilience.test.mjs \
  tests/message-status-tracking.test.mjs \
  tests/rag-retrieval-pagination.test.mjs \
  tests/opt-out-commands.test.mjs \
  tests/live-test-bugs.test.mjs \
  tests/provider-failure-fallback.test.mjs \
  tests/provider-key-rotation.test.mjs \
  tests/reminders-phase1.test.mjs \
  tests/superior-priority-confirm.test.mjs \
  tests/reminder-live-failures.test.mjs \
  tests/reminder-origin-recipient.test.mjs \
  tests/reminders-phase2.test.mjs \
  tests/reminders-phase3.test.mjs \
  tests/reminders-phase4.test.mjs \
  tests/server-utils.test.mjs \
  tests/human-test-morning.test.mjs
```

</details>

### Docker Compose Validation

```bash
docker compose config --quiet
```

---

## Commit Messages & Pull Requests

- **Commit format:** Use clear, scoped messages such as:
  - `feat(reminders): add weekday recurrence validation`
  - `fix(worker): enforce origin filter on reminder reschedule`
  - `docs(contributing): document Docker env setup and CI checks`
  - `test(ssrf): add deterministic public IP literal check`
- **Pull Request checklist:**
  - Base branch is **`private-deploy`** (never `main`).
  - Clear summary and linked issue (e.g., `Fixes #123`).
  - Screenshots or short screen recording for any UI changes.
  - Exact test commands run and observed pass/fail counts.
  - Migration notes if `migrations/` changed.
  - Confirmation of security, mode isolation, tool confidentiality, and platform-safety rules.

---

## Review Process

- All CI jobs in [.github/workflows/ci.yml](.github/workflows/ci.yml) (`php-ci`, `node-ci`, `docker-ci`, `hygiene-ci`) must pass before merge.
- Maintainers review PRs on a **best-effort basis** (there is no guaranteed response SLA).
- Address review feedback with new commits on your branch (avoid force-pushing during active review unless asked).
- PRs that remain inactive for an extended period without updates may be closed as stale; you are welcome to reopen or rebase when ready.

---

## Security Reporting

**Do not open public GitHub issues for security vulnerabilities.**
Follow [SECURITY.md](SECURITY.md) to report vulnerabilities privately, and never attach `.env`, API keys, tokens, or WhatsApp session files.

---

## Code of Conduct & License

- All contributors are expected to follow our [Code of Conduct](CODE_OF_CONDUCT.md).
- WhatsGateway is open-source software licensed under the [MIT License](LICENSE).

---

## Troubleshooting

- **Docker Compose fails with missing variable error (`APP_KEY` or `WORKER_TOKEN`):** Ensure you ran `cp .env.example .env` and set non-empty values for `APP_KEY`, `WORKER_TOKEN`, `DB_PASSWORD`, and `MYSQL_ROOT_PASSWORD` before running `docker compose up --build`.
- **Database connection or missing table errors locally:** Verify `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, and `DB_PASSWORD` in `.env`, then run `php scripts/migrate.php` to apply all migrations in `migrations/`.
- **Worker fails to start or cannot bind port:** Check `WORKER_PORT` (default `3107`) and `WORKER_URL` in `.env`, confirm Node.js 20 is active (`node -v`), and run `cd worker && npm ci && npm start`.
- **PHP extension errors:** Run `php -m` and ensure `pdo_mysql`, `curl`, `mbstring`, `openssl`, `fileinfo`, and `zip` are enabled in `php.ini`.
- **WhatsApp QR / linked-device session issues:** Only pair a dedicated test number. Do not commit session directories, and check worker logs for `loggedOut` or lease status if a session disconnects.

Thank you for helping make WhatsGateway safer and more useful for everyone!
