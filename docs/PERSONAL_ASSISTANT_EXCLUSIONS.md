# Personal assistant exclusions

In **Personal Assistant → Excluded numbers**, enter the complete international
WhatsApp number (including country code) and choose **Exclude number**. To
allow future assistant replies, choose **Allow replies** beside the number.

- Applies to direct chats only when both the workspace and active agent mode
  are Personal. CRM, API-only, and group conversations are not changed.
- Excluded messages are still received and stored, and inbound webhooks still
  run. No assistant greeting, command response, AI turn, voice transcription,
  or reply is initiated for an excluded direct chat.
- This is independent of global messaging consent. The owner's exclusion
  is not removed by a contact sending /start, /reset or any other command.
  /stop and /start still manage existing global consent without assistant
  acknowledgements while excluded.
- Manual, API and campaign messages are not blocked by this setting. Existing
  consent and authorization rules still apply.
- Full international numbers are stored as ASCII digits and matched exactly
  within the account. Authoritative WhatsApp phone-number JIDs and mapped
  LIDs retain their international digits, including 10-digit international
  numbers; the local country code is not added again.
  When an inbound WhatsApp LID is not mapped to a phone
  and any personal exclusions exist, the assistant stays silent until it can
  resolve that identity.
- Live checks occur before AI processing, on deferred turns, on reply enqueue,
  and before dispatch. Replies already sent cannot be recalled; a request or
  tool action already in progress may finish. Queued automated replies that are
  dispatched while the number is excluded fail permanently.

## Deploy

Run the normal database migration procedure (`php scripts/migrate.php`)
before restarting/upgrading the worker and serving the updated PHP app.
Migration 059 creates the tenant-scoped exclusion table; existing tenants start
with an empty list. Do not deploy the new worker without its migration.
