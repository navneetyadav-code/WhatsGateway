## Summary

- <!-- Describe your change clearly -->

## Base Branch & Linked Issue

- Target branch: `private-deploy` (never `main`)
- Related issue: Fixes #

## Why This Matters

- <!-- Explain the problem or motivation -->

## Screenshots / UI Evidence (if applicable)

- <!-- Attach screenshots/recordings or N/A -->

## Security, Isolation & Platform Safety

- [ ] No secrets (`.env`, API keys, tokens), logs, WhatsApp session files, or `node_modules` were committed.
- [ ] Phone numbers, emails, and credentials are masked in any logs, tests, or screenshots.
- [ ] Changes preserve opt-in, consent, rate limiting, and safe webhook/outbound URL behavior (SSRF checks).
- [ ] `personal` vs `support` mode isolation and strict tool confidentiality (never disclosing tool names/slugs) are preserved.
- [ ] Mutating/send AI actions require explicit user confirmation (never auto-send).

## Validation & Test Evidence

- [ ] PHP lint (`php -l`) passed.
- [ ] PHP CI tests passed (list exact commands/counts below).
- [ ] Node syntax checks (`node --check`) passed.
- [ ] Node CI tests (`node --test ...`) passed (list exact commands/counts below).
- [ ] Database migrations (if any) are numbered, idempotent, and tested via `php scripts/migrate.php`.

```text
Paste exact commands run and observed pass/fail counts here.
```
