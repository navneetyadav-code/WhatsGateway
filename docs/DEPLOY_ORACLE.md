# Deploying to Oracle

Pushes to `private-deploy` deploy to the Oracle server automatically once CI
is green. There is no polling loop: GitHub Actions pushes the deploy over SSH.

## How it works

1. The CI workflow (`CI Quality, Security & Build`) runs on every push.
2. On CI success for `private-deploy`, the `Deploy to Oracle` workflow
   (`.github/workflows/deploy-oracle.yml`) SSHes into the Oracle server.
3. On the server, `scripts/deploy-oracle.sh <sha>` runs:
   - fast-forward only to the exact CI-green commit,
   - `docker compose -f docker-compose.oracle.yml up -d --build app`,
   - DB migrations in the app container (`php scripts/migrate.php`,
     idempotent — a no-op when a commit has no new migration),
   - health check, with rollback to the previous commit on any failure.
4. A commit whose deploy failed is not retried automatically; push a fix.

Manual deploy: Actions tab → Deploy to Oracle → Run workflow (optionally
with a specific commit SHA).

## One-time setup (repository secrets)

Settings → Secrets and variables → Actions → New repository secret:

| Secret | Value |
| --- | --- |
| `ORACLE_HOST` | Oracle server host/IP |
| `ORACLE_USER` | SSH user on the Oracle server |
| `ORACLE_SSH_KEY` | Private key of the dedicated deploy keypair |
| `ORACLE_KNOWN_HOSTS` | `known_hosts` line for the Oracle host key (optional; falls back to `ssh-keyscan`) |

The deploy keypair is dedicated to this workflow: its public key lives in
`~/.ssh/authorized_keys` on the Oracle server, and the private key exists
only as the `ORACLE_SSH_KEY` secret. Never commit keys to this repository.
To rotate: generate a new keypair, replace the public key on the server,
update the secret.

Until the secrets are set, the deploy job skips cleanly instead of failing.
