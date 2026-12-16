// Async bot activity logging: buffered, batched, never blocks reply path.
const buffer = [];
let timer = null;
let dbRef = null;
const MAX_BUFFER = 500;
const FLUSH_MS = 2000;
const BATCH = 50;

export function initActivityLog(db) { dbRef = db; }

export function logBotActivity(entry = {}) {
  try {
    if (buffer.length >= MAX_BUFFER) buffer.shift();
    buffer.push({
      user_id: entry.userId ?? null,
      conversation_id: entry.conversationId ?? null,
      event_type: String(entry.eventType || 'event').slice(0, 64),
      actor: String(entry.actor || 'bot').slice(0, 32),
      summary: String(entry.summary || '').slice(0, 500),
      detail: entry.detail ? JSON.stringify(entry.detail).slice(0, 4000) : null,
      duration_ms: Number.isFinite(entry.durationMs) ? Math.round(entry.durationMs) : null,
      status: String(entry.status || 'ok').slice(0, 32),
    });
    if (!timer) {
      timer = setTimeout(() => { timer = null; flushBotActivity().catch(() => {}); }, FLUSH_MS);
      if (timer.unref) timer.unref();
    }
  } catch { /* logging must never break the bot */ }
}

export async function flushBotActivity() {
  if (!dbRef || buffer.length === 0) return 0;
  const rows = buffer.splice(0, BATCH);
  const placeholders = rows.map(() => '(?,?,?,?,?,?,?,?)').join(',');
  const params = rows.flatMap(r => [r.user_id, r.conversation_id, r.event_type, r.actor, r.summary, r.detail, r.duration_ms, r.status]);
  try {
    await dbRef.execute(
      `INSERT INTO bot_activity_logs (user_id, conversation_id, event_type, actor, summary, detail, duration_ms, status) VALUES ${placeholders}`,
      params
    );
  } catch { /* table may not exist yet; drop silently */ }
  if (buffer.length > 0 && !timer) {
    timer = setTimeout(() => { timer = null; flushBotActivity().catch(() => {}); }, FLUSH_MS);
    if (timer.unref) timer.unref();
  }
  return rows.length;
}

export function _activityBufferSize() { return buffer.length; }
