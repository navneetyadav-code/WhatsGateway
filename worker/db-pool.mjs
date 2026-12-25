/**
 * Worker MySQL pool sizing (Phase 5).
 *
 * The pool was connectionLimit=5 with mysql2 defaults elsewhere
 * (unbounded queueLimit=0, no connect timeout), so under a burst of
 * per-user queue runners + inbound handlers + pollers, work queued
 * invisibly inside the driver. Defaults now: limit 10 (env
 * DB_POOL_LIMIT, clamped 1..50), queueLimit 100 (env DB_POOL_QUEUE_LIMIT;
 * beyond that mysql2 rejects instead of queueing forever),
 * connectTimeout 10s, idle connections reaped after 60s keeping
 * maxIdle=limit. Pool-wait logging is throttled to one warn/minute
 * with the enqueue count, so saturation is visible in logs.
 */
function clampInt(raw, fallback, min, max) {
  const value = Number(raw);
  if (!Number.isFinite(value) || value <= 0) return fallback;
  return Math.max(min, Math.min(max, Math.floor(value)));
}

export function resolveDbPoolConfig(env = process.env) {
  const connectionLimit = clampInt(env.DB_POOL_LIMIT, 10, 1, 50);
  return {
    waitForConnections: true,
    connectionLimit,
    queueLimit: clampInt(env.DB_POOL_QUEUE_LIMIT, 100, 0, 10000),
    connectTimeout: clampInt(env.DB_CONNECT_TIMEOUT_MS, 10000, 1000, 60000),
    maxIdle: connectionLimit,
    idleTimeout: 60000,
    enableKeepAlive: true,
    keepAliveInitialDelay: 10000,
  };
}

/** Throttled pool-saturation logging. Returns a detach function. */
export function attachPoolWaitLogging(pool, logger, { now = Date.now } = {}) {
  if (!pool || typeof pool.on !== 'function') return () => {};
  let enqueuedSinceLog = 0;
  let lastLogAt = -60000;
  const onEnqueue = () => {
    enqueuedSinceLog += 1;
    const at = now();
    if (at - lastLogAt >= 60000) {
      lastLogAt = at;
      logger?.warn?.(
        { enqueuedSinceLog },
        'DB pool saturated: queries are waiting for a connection (raise DB_POOL_LIMIT if sustained)'
      );
      enqueuedSinceLog = 0;
    }
  };
  pool.on('enqueue', onEnqueue);
  return () => {
    if (typeof pool.removeListener === 'function') pool.removeListener('enqueue', onEnqueue);
  };
}
