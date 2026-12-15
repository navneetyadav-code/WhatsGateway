/**
 * WhatsApp Presence Simulation Engine
 * ------------------------------------
 * Simulates human-like "composing" (typing...) presence updates on WhatsApp
 * while the AI agent reasons, retrieves knowledge, or calls tools.
 * Safely guards against socket disconnects and stale presence states.
 */

export class ChatPresenceManager {
  /**
   * Start typing presence for a remote JID
   * @param {Object} socket - Active Baileys socket
   * @param {string} remoteJid - WhatsApp recipient JID
   * @returns {Promise<() => Promise<void>>} Stop typing function
   */
  static async startTyping(socket, remoteJid, { refreshMs = 8000, maxMs = 120000 } = {}) {
    if (!socket || typeof socket.sendPresenceUpdate !== 'function') {
      return async () => {};
    }

    try {
      await socket.sendPresenceUpdate('available').catch(() => {});
      await socket.sendPresenceUpdate('composing', remoteJid).catch(() => {});
    } catch (_) {}

    let stopped = false;
    let refreshTimer = null;
    let capTimer = null;
    const stopFn = async () => {
      if (stopped) return;
      stopped = true;
      if (refreshTimer) clearInterval(refreshTimer);
      if (capTimer) clearTimeout(capTimer);
      try {
        if (socket && typeof socket.sendPresenceUpdate === 'function') {
          await socket.sendPresenceUpdate('paused', remoteJid).catch(() => {});
        }
      } catch (_) {}
    };

    // WhatsApp composing presence expires quickly and LLM provider attempts
    // can take 45s each, so refresh the signal while work is in flight;
    // otherwise the user watches typing vanish and reads it as silence.
    if (refreshMs > 0) {
      refreshTimer = setInterval(() => {
        if (stopped) return;
        socket.sendPresenceUpdate('composing', remoteJid).catch(() => {});
      }, refreshMs);
      refreshTimer.unref?.();
    }

    // Auto-stop safety cap so typing never stays stuck forever
    capTimer = setTimeout(stopFn, maxMs);
    capTimer.unref?.();

    return stopFn;
  }
}
