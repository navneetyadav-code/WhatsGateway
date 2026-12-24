# Backup & Disaster Recovery

WhatsGateway backups are **off by default**. Enable them before real users
depend on this instance — a backup that only exists on the same VM, or that
has never been restored, is not a backup.

## What a backup contains

One archive per run in `BACKUP_DIR` (default `storage/backups`, mode 0700,
files 0600):

- `whatsgateway_YYYY-MM-DD_HHMMSS_<rand>.wgbak` — gzip bundle encrypted with
  chunked AES-256-GCM (1 MiB chunks, HKDF-SHA256 key derivation) containing:
  - `database.sql` — consistent-snapshot dump of every table (InnoDB
    `START TRANSACTION WITH CONSISTENT SNAPSHOT`, streamed unbuffered)
  - `uploads/…` — `public/uploads` (opt out: `BACKUP_INCLUDE_UPLOADS=false`)
  - `sessions/…` — the WhatsApp session disk mirror `WA_SESSION_DIR`
    (opt out: `BACKUP_INCLUDE_SESSIONS=false`; **only ever included in
    encrypted archives** — it holds pairing credentials)
  - `manifest.json` — table row counts, schema version, file counts
- `….wgbak.manifest.json` — sidecar copy of the manifest plus the archive
  SHA-256 and size. No secrets are stored in the manifest.
- `.last-success.json` — heartbeat used by `/api/health.php` staleness checks.

Without a `BACKUP_ENCRYPTION_KEY` the archive is a plain `.wgbak.gz` and
session files are excluded. In production a missing/short/placeholder key is
**refused** unless `BACKUP_ALLOW_PLAINTEXT=true` is set explicitly.

## Key custody (read this)

Two different keys protect two different things. Never store them together,
and never store either one inside the backups themselves:

| Key | Protects | If lost |
|---|---|---|
| `APP_KEY` | Provider/SMTP/webhook secrets, sessions and Baileys auth encrypted **inside** the database | Those values are unrecoverable even from a perfect backup; users must re-enter credentials and re-pair WhatsApp |
| `BACKUP_ENCRYPTION_KEY` | The backup archives at rest | Every encrypted backup is unrecoverable |

- `BACKUP_ENCRYPTION_KEY` must be at least 32 characters and **different
  from `APP_KEY`** (the code refuses reuse). Generate e.g. with
  `openssl rand -base64 48`.
- Keep copies of both keys in a password manager / offline location that
  survives VM loss, separate from the offsite backup storage.
- There is currently **no APP_KEY rotation path** (tracked in
  `HARDENING_PROGRESS.md` Phase 2). Rotating `BACKUP_ENCRYPTION_KEY` only
  affects new backups; old archives still need the old key — keep retired
  backup keys until their archives age out of retention.
- Legacy plaintext dumps (`backup_*.sql` from the old
  `scripts/backup_and_clean.php`) contain credentials and session data in
  clear text. Encrypt or delete them; do not leave them in `storage/backups`.

## Enable (checklist)

1. Set `BACKUP_ENCRYPTION_KEY` (see above) in the deployment environment.
2. Set `BACKUP_ENABLED=true` and `BACKUP_SCHEDULE=daily 02:30`
   (or `weekly mon 03:00`, `every 6h`, `every 30m`; times are server-local).
3. Configure an offsite driver (below) so backups leave the VM.
4. Start the scheduler: `docker compose --profile backup up -d backup`,
   or install the cron/systemd examples in `docs/examples/`.
5. Run one backup manually and one restore drill (below) before trusting it.
6. Optionally set `BACKUP_ALERT_EMAIL` / `BACKUP_ALERT_WEBHOOK_URL`.

### Environment variables

| Variable | Default | Meaning |
|---|---|---|
| `BACKUP_ENABLED` | `false` | Master switch; health staleness only applies when on/scheduled |
| `BACKUP_DIR` | `storage/backups` | Local archive directory |
| `BACKUP_ENCRYPTION_KEY` | — | ≥32 chars, ≠ `APP_KEY` |
| `BACKUP_ALLOW_PLAINTEXT` | `false` | Explicit opt-in to unencrypted production backups (sessions excluded) |
| `BACKUP_INCLUDE_UPLOADS` / `BACKUP_INCLUDE_SESSIONS` | `true` | Bundle toggles |
| `BACKUP_SCHEDULE` | `off` | `daily HH:MM` \| `weekly mon HH:MM` \| `every Nh/Nm` \| `off` |
| `BACKUP_MAX_AGE_HOURS` | `36` | Health endpoint reports degraded past this age |
| `BACKUP_MIN_FREE_MB` | `512` | Low-disk warning + alert threshold |
| `BACKUP_KEEP_DAILY/WEEKLY/MONTHLY` | `7/4/3` | GFS-lite retention (newest always kept) |
| `BACKUP_OFFSITE_DRIVER` | `none` | `none` \| `local` \| `s3` \| `command` |
| `BACKUP_OFFSITE_LOCAL_DIR` | — | For `local` (e.g. a mounted second disk/NAS) |
| `BACKUP_OFFSITE_COMMAND` | — | For `command`; `{file}`/`{name}` placeholders, e.g. `rclone copyto {file} remote:whatsgateway/{name}` |
| `BACKUP_S3_ENDPOINT` | AWS | S3-compatible endpoint (https), path-style |
| `BACKUP_S3_REGION/BUCKET/PREFIX/ACCESS_KEY/SECRET_KEY` | — | For `s3` (SigV4) |
| `BACKUP_ALERT_EMAIL` | — | Failure/warning email via existing mailer |
| `BACKUP_ALERT_WEBHOOK_URL` | — | Failure/warning HTTPS webhook (SSRF-guarded) |

A configured driver with missing credentials fails loudly before the backup
starts; nothing is uploaded anywhere until a driver is configured.

## Running backups

```bash
php scripts/backup.php              # one safe backup (never deletes app data)
php scripts/backup.php --pre-deploy # same, labelled for deploy hooks
php scripts/backup.php --dry-run    # validate config + retention plan only
php scripts/backup.php --no-offsite # local only this run
php scripts/backup-scheduler.php    # long-running scheduler (compose profile)
```

Retention pruning runs after each successful backup, locally and offsite,
using the same GFS-lite algorithm; only files matching the
`whatsgateway_*.wgbak[.gz]` pattern are ever deleted, and the newest backup
is never deleted. Failures exit non-zero, log to STDERR/`error_log`, and send
the configured alerts.

> **Warning:** `scripts/backup_and_clean.php` with no flags backs up **and
> then truncates** message/queue/log tables, and `--clean-uploads` deletes
> all uploads. Never put it on cron. It prints a warning banner on bare runs.

## Restore

The archive is decrypted and SHA-256-verified **before** the target database
is touched. Restoring over the production database (`DB_NAME`) is refused
without `--allow-production --confirm="RESTORE <db_name>"`.

```bash
# Verify an archive without touching any database
php scripts/restore.php storage/backups/whatsgateway_….wgbak --verify-only

# Restore into a scratch database, then run migrations on it
php scripts/restore.php storage/backups/whatsgateway_….wgbak \
    --target-db=whatsgateway_restore_test --migrate

# Also restore files
php scripts/restore.php … --target-db=… --restore-uploads --restore-sessions
```

After import the script verifies per-table row counts against the manifest,
reports the schema version, and proves one `enc:v1:` value decrypts with the
current `APP_KEY` (without printing it). Exit code 2 means counts mismatched.

## Rollback of a deploy

Migrations are forward-only and the container entrypoint auto-migrates, so
rollback = **pre-deploy backup + previous image**:

1. Before deploying: `php scripts/backup.php --pre-deploy` (wire this into
   the deploy hook on the server; it is not automatic).
2. If the deploy breaks: stop the app/worker, restore the pre-deploy archive
   over the production DB (guarded flags above), redeploy the previous
   image, start, check `/api/health.php`.

## VM-loss disaster recovery

1. Provision a new VM, deploy the same image/compose stack.
2. Restore `APP_KEY` and `BACKUP_ENCRYPTION_KEY` from key custody (above)
   into the new environment — **before** restoring data.
3. Fetch the newest archive + manifest from offsite storage.
4. `restore.php --verify-only`, then restore into the production DB with
   the guarded flags, `--restore-uploads --restore-sessions --migrate`.
5. Start app/worker, check health, confirm WhatsApp sessions reconnect
   (re-pair if the session mirror was excluded or `APP_KEY` changed).

## Drill cadence

- Restore drill into a scratch DB after enabling, after any backup-code
  change, and **monthly** thereafter. Record the date/result.
- Automated drill (synthetic data, disposable MariaDB):
  `WG_BACKUP_DRILL=1 php tests/backup-restore-drill.test.php`
- Offline unit tests: `php tests/backup-phase1.test.php`

## Manual owner setup remaining

These cannot be done from the repo and remain the owner's responsibility:

- [ ] Create the offsite storage account/bucket (or second disk) and set its
      credentials in the deployment environment.
- [ ] Generate `BACKUP_ENCRYPTION_KEY`; store it and `APP_KEY` in separate
      custody locations that survive VM loss.
- [ ] Enable the schedule on the Oracle server (compose `backup` profile or
      cron/systemd from `docs/examples/`) and confirm the first heartbeat.
- [ ] Add `php scripts/backup.php --pre-deploy` to the server deploy hook.
- [ ] Encrypt or delete any legacy plaintext `backup_*.sql` dumps.
- [ ] Run the first real restore drill and record it.

## Known limitations

- Views are dumped; triggers/routines/events are not (the app schema does
  not use them today).
- The dump is a logical PDO dump, not `mysqldump` (not in the image); very
  large databases will take proportionally longer. Measure with
  `--dry-run` timings from real runs before scaling.
- `command` offsite driver cannot list/delete remote files, so retention
  pruning applies locally only for that driver.
