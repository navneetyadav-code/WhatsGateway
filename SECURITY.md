# Security Policy

## Reporting a Vulnerability

Please do not open public issues that include API keys, worker tokens, database passwords, webhook secrets, or WhatsApp session files.

If you find a vulnerability, report it privately to the project maintainer with:

- A short description of the issue.
- Reproduction steps.
- The affected files or endpoints.
- Any safe proof-of-concept details that do not expose real credentials.

## Sensitive Files

Never commit these files or directories:

- `.env`
- `worker/node_modules/`
- `worker/sessions/`
- `*.log`
- WhatsApp linked-device credential JSON files

Use `WA_SESSION_DIR` to keep WhatsApp session data outside the web root.

## Execution-Risk Policy

A fresh checkout of this repository must not execute code during clone,
checkout, commit, or opening it in an editor:

- No git hooks are shipped (no `.githooks/`, no Husky/pre-commit config,
  no `core.hooksPath`), and no `.gitattributes` filter/diff/merge
  drivers exist.
- Dependency lifecycle scripts never run in our install paths. The
  Docker build, CI, `setup.php`, and `scripts/setup-cloudpanel.sh` all
  install worker dependencies with `npm ci --ignore-scripts`. The only
  lifecycle scripts in the tree belong to dependencies (Baileys'
  preinstall engine check, protobufjs' postinstall); neither is needed
  at runtime, and the worker is verified to load without them.
- Node.js is installed from the signed NodeSource apt repository
  (`signed-by=/etc/apt/keyrings/nodesource.gpg`). No `curl | bash`
  anywhere in install paths.

Operator-only tools (never reachable from tenant/user input):

- `setup.php` — CLI installer; web access is denied in `.htaccess`.
  Installs worker deps via array-form `proc_open` (no shell).
- `scripts/restore.php` — CLI restore; post-restore migration runs via
  array-form `proc_open` with `DB_NAME` passed in the environment.
- `BACKUP_OFFSITE_COMMAND` — command template set solely by the server
  operator in env. Only `{file}` and `{name}` placeholders are allowed
  (both `escapeshellarg()`-quoted); unknown placeholders are rejected.
- `VOICE_STT_CLI_BIN` — local speech-to-text binary path set solely by
  the operator in env; tenant-configured model/language values are
  regex-validated and cannot become command-line flags.
