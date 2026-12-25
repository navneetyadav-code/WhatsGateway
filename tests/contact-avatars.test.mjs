import assert from 'node:assert';
import { refreshContactAvatars, isSafeAvatarUrl, contactJid, AVATAR_POSITIVE_TTL_HOURS, AVATAR_NEGATIVE_TTL_HOURS } from '../worker/contact-avatars.mjs';

assert.equal(isSafeAvatarUrl('https://pps.whatsapp.net/v/t61.24694-24/x.jpg'), true);
assert.equal(isSafeAvatarUrl('https://evil.example.com/x.jpg'), false);
assert.equal(isSafeAvatarUrl('http://pps.whatsapp.net/x.jpg'), false);
assert.equal(contactJid({ phone: '+91 98765 43210' }), '919876543210@s.whatsapp.net');
assert.equal(contactJid({ phone: '123' }), null);
assert.ok(AVATAR_POSITIVE_TTL_HOURS > AVATAR_NEGATIVE_TTL_HOURS);

const updates = [];
const db = {
  async query(sql, params) {
    if (sql.startsWith('SELECT')) {
      assert.match(sql, /user_id = \?/);
      assert.match(sql, /profile_picture_checked_at/);
      return [[
        { id: 1, phone: '+919876543210', normalized_phone: '919876543210' },
        { id: 2, phone: '+919123456780', normalized_phone: '919123456780' },
      ]];
    }
    updates.push(params);
    return [{}];
  },
};
const sessions = new Map([[7, { sock: { profilePictureUrl: async (jid) => jid.startsWith('9198765') ? 'https://pps.whatsapp.net/dp.jpg' : Promise.reject(new Error('privacy')) } }]]);
const refreshed = await refreshContactAvatars({ db, sessions, logger: null, now: new Date('2026-12-25T00:00:00Z') });
assert.equal(refreshed, 2);
assert.equal(updates[0][0], 'https://pps.whatsapp.net/dp.jpg'); // positive cache
assert.equal(updates[1][0], null); // negative cache (privacy-hidden)
assert.ok(updates.every((u) => u[3] === 7)); // tenant-scoped update
console.log('PASS: contact avatar cache refresh (positive + negative, tenant-scoped)');
