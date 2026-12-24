# Security hardening — Phase 2 notes

Companion to `HARDENING_PROGRESS.md` (Phase 2). Covers the items that are
documentation/design rather than code, plus operator checks before deploy.

## Operator checks before deploying Phase 2 (Oracle)

1. **ADMIN_EMAIL** must be set to the owner account email. `is_owner()` now
   fails closed in production when it is empty (previously user id 1 was
   treated as owner). Without it, owner-only actions (e.g. new-device
   pairing when `ALLOW_NEW_DEVICES=false`) will be refused.
2. **ALLOW_QUERY_AUTH** is gone. If the server env still sets it, it is now
   ignored; API keys in the query string are always rejected. Check no
   integration sends `?api_key=` / `?access_token=` (none in this repo).
3. **Argon2id**: password hashing uses Argon2id (64 MiB, t=3, p=1) when the
   PHP build supports it and falls back to `PASSWORD_DEFAULT` otherwise, so
   an unverified Oracle PHP build cannot break logins. Verify with
   `php -r 'var_dump(defined("PASSWORD_ARGON2ID"));'` on the server. Existing
   bcrypt hashes keep working and upgrade at next successful login.
4. **Migration 054** changes only the `api_keys.scopes` column default to
   `send,read`. Existing keys keep their scopes. New keys default to
   send+read in code, UI, schema and migration.
5. **APP_ENV=production** must be set for the fail-closed owner check and
   secure-cookie defaults to apply.

## Session lifetime (reviewed, deliberately not shortened)

Sessions: 7-day absolute expiry (`SESSION_LIFETIME`, default 604800) with a
48-hour idle timeout enforced server-side in `DatabaseSessionHandler`, cookie
`Secure` (in production) + `HttpOnly` + `SameSite=Lax`, strict mode,
DB-backed hashed session ids, payload encrypted with APP_KEY. There is no
separate remember-me token, so shortening the default would simply log
everyone out sooner. Recommendation: keep 7d/48h for the single-owner
instance; set `SESSION_LIFETIME=172800` (48h absolute) if/when untrusted
multi-user access arrives. CSRF tokens now rotate on login, registration,
Google sign-in and 2FA completion.

## Outbound webhooks: receiver guidance (replay + dedupe)

Every delivery carries:

- `X-WA-Hub-Event-Id` — unique per event; **dedupe on this** (store seen ids,
  return 200 for repeats). Retries reuse the same event id.
- `X-WA-Hub-Timestamp` — unix seconds at dispatch. Reject if it differs from
  your clock by more than **5 minutes** (replay window).
- `X-WA-Hub-Signature` — HMAC-SHA256 hex over `"<timestamp>.<raw body>"`
  with your webhook secret. Verify against the **raw** body with a
  constant-time compare (`hash_equals` / `timingSafeEqual`) before parsing.
- Meta-format deliveries additionally send `X-Hub-Signature-256: sha256=...`
  (HMAC over the raw body only, Meta-style). Prefer the timestamp-bound
  signature where your receiver can use it.
- During secret rotation, `X-WA-Hub-Signature-Old` carries the previous
  secret's signature; accept either, then drop the old secret.

Worker-internal auth (`X-Worker-Token`) is already compared with
`crypto.timingSafeEqual` over SHA-256 digests.

## Inbound Meta webhook (POST): deferred, exact design

Today `/meta/webhook` implements only the GET hub-verification handshake
(`hash_equals` on the verify token). There is **no inbound Meta POST
handler**: WhatsApp inbound arrives via Baileys, and Meta-format payloads are
only produced outbound. Building a half receiver now would create an
unauthenticated ingestion surface with no consumer, so it is deferred until
real Meta Cloud inbound is needed. When built, it must:

1. Read the **raw body** before any parsing; verify
   `X-Hub-Signature-256` = `sha256=` + HMAC-SHA256(raw body, `META_APP_SECRET`)
   with `hash_equals`; reject (403) on missing secret config or mismatch.
   `META_APP_SECRET` is a new required env var for that feature only.
2. Dedupe on each message `wamid` (`entry[].changes[].value.messages[].id`)
   with a unique-key insert; Meta retries aggressively and redelivers.
3. Apply the same per-user routing/consent rules as Baileys inbound, and
   return 200 quickly, processing asynchronously via the existing queue.
4. Tests: synthetic signed payload accepted, tampered body rejected, wrong
   secret rejected, duplicate wamid processed once.

## APP_KEY rotation

Implemented: dual-key decrypt. `APP_KEY_PREVIOUS` (decrypt-only fallback in
both PHP `Crypto` and worker `crypto-helper`) lets old ciphertext keep
working while new writes use the new `APP_KEY`.

Procedure:

1. Back up first (Phase 1 backup includes DB + sessions; keep the old key
   with the backup until rotation completes).
2. Set `APP_KEY=<new>` and `APP_KEY_PREVIOUS=<old>` everywhere (PHP + worker
   share the env), deploy/restart both.
3. New/updated credentials and session payloads are written under the new
   key. Values only read (AI keys, SMTP, webhook secrets, Baileys auth
   state) stay under the old key until rewritten.
4. Remove `APP_KEY_PREVIOUS` only after every stored value has been
   rewritten or a re-encrypt pass has run; removing it early makes
   not-yet-rewritten values undecryptable (sessions fail closed = logout;
   credentials decrypt to empty).

Deferred: an automated re-encrypt script. It needs a complete inventory of
encrypted columns across PHP + worker (credentials, webhook secrets, session
payloads, Baileys auth keys, tool execution configs, OAuth tokens) and a
dry-run/count mode; shipping it without that inventory risks silently
skipping a column and stranding data when the old key is removed. Until
then, rotation completes by rewriting credentials through the dashboard
(save each AI/SMTP/webhook secret once) plus natural session expiry.

## docker-compose secrets (verified)

Required-env pattern (`${VAR:?error}`) for `DB_PASSWORD`, `APP_KEY`,
`WORKER_TOKEN`; no fallback passwords. `INITIAL_ADMIN_*` stays optional
(empty default): making it required would break every existing deploy that
already created its admin, and the entrypoint only bootstraps when both
email and password are set. New optional `APP_KEY_PREVIOUS` defaults empty.
