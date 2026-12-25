// Contact DP (WhatsApp profile picture) cache refresher.
//
// Cache design (MySQL, no Redis):
// - Storage: contacts.profile_picture_url + profile_picture_checked_at,
//   tenant-scoped by the contact row (user_id). Deleting a contact drops
//   its cache; a number change is a new row (unique user_id+phone), so a
//   cached DP never follows a changed number.
// - Positive TTL: a found DP is refreshed after 3 days (WhatsApp CDN URLs
//   are signed and expire; refreshing early keeps the stored URL valid —
//   stale-while-revalidate: pages keep serving the cached URL while this
//   background job refreshes it).
// - Negative TTL: no DP / privacy-hidden / fetch failure is cached as
//   URL=NULL with checked_at set and retried after 1 day, so contacts
//   without a DP are not refetched on every run or page load.
// - Bounded work: at most MAX_PER_USER contacts per tenant per run, in
//   batches of BATCH_SIZE with a per-call timeout; only tenants with a
//   connected session are touched. Page loads never call WhatsApp.
// - Only https URLs on WhatsApp CDN hosts are stored.

export const AVATAR_POSITIVE_TTL_HOURS = 72;
export const AVATAR_NEGATIVE_TTL_HOURS = 24;
export const AVATAR_MAX_PER_USER = 20;
export const AVATAR_BATCH_SIZE = 5;
export const AVATAR_TIMEOUT_MS = 3000;

export function isSafeAvatarUrl(url) {
  if (typeof url !== 'string' || url.length === 0 || url.length > 2048) return false;
  try {
    const parsed = new URL(url);
    return parsed.protocol === 'https:'
      && (parsed.hostname === 'pps.whatsapp.net' || parsed.hostname.endsWith('.whatsapp.net'));
  } catch {
    return false;
  }
}

export function contactJid(contact) {
  const digits = String(contact?.normalized_phone || contact?.phone || '').replace(/\D/g, '');
  return digits.length >= 7 ? `${digits}@s.whatsapp.net` : null;
}

export async function refreshContactAvatars({ db, sessions, logger, now = new Date() }) {
  let refreshed = 0;
  for (const [userId, session] of sessions.entries()) {
    const sock = session?.sock;
    if (!sock || typeof sock.profilePictureUrl !== 'function') continue;
    let rows;
    try {
      const [result] = await db.query(
        `SELECT id, phone, normalized_phone FROM contacts
          WHERE user_id = ?
            AND (profile_picture_checked_at IS NULL
              OR (profile_picture_url IS NOT NULL AND profile_picture_checked_at < DATE_SUB(?, INTERVAL ? HOUR))
              OR (profile_picture_url IS NULL AND profile_picture_checked_at < DATE_SUB(?, INTERVAL ? HOUR)))
          ORDER BY profile_picture_checked_at ASC
          LIMIT ?`,
        [userId, now, AVATAR_POSITIVE_TTL_HOURS, now, AVATAR_NEGATIVE_TTL_HOURS, AVATAR_MAX_PER_USER]
      );
      rows = result;
    } catch (err) {
      // Pre-migration schema or transient DB error: skip quietly, retry next run.
      logger?.warn?.({ userId, err: err.message }, 'Contact avatar cache query skipped');
      continue;
    }
    for (let i = 0; i < rows.length; i += AVATAR_BATCH_SIZE) {
      const batch = rows.slice(i, i + AVATAR_BATCH_SIZE);
      await Promise.allSettled(batch.map(async (contact) => {
        const jid = contactJid(contact);
        let url = null;
        if (jid) {
          try {
            const fetched = await Promise.race([
              sock.profilePictureUrl(jid, 'image'),
              new Promise((_, reject) => setTimeout(() => reject(new Error('timeout')), AVATAR_TIMEOUT_MS)),
            ]);
            if (isSafeAvatarUrl(fetched)) url = fetched;
          } catch {
            url = null; // no DP, privacy-hidden, or transient failure -> negative cache
          }
        }
        await db.query(
          'UPDATE contacts SET profile_picture_url = ?, profile_picture_checked_at = ? WHERE id = ? AND user_id = ?',
          [url, now, contact.id, userId]
        );
        refreshed += 1;
      }));
    }
  }
  return refreshed;
}
