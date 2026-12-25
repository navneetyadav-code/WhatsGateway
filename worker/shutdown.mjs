// Graceful shutdown coordinator.
//
// Order matters: stop accepting HTTP, stop timers/pollers, flush the
// debouncer (bounded), drain in-flight queue/webhook work up to the
// deadline, sync auth state, only then release leases, close the DB,
// exit. A second signal forces immediate exit. Uncaught errors run
// the same sequence and exit nonzero.

function withTimeout(promise, ms, label, logger) {
  let timer;
  const timeout = new Promise((resolve) => {
    timer = setTimeout(() => {
      logger?.warn?.({ step: label, timeout_ms: ms }, 'Shutdown step timed out; continuing');
      resolve(false);
    }, ms);
    // No unref: this timer bounds a hung step. If it were unref'd and
    // the hung step holds no handles, the event loop would drain and
    // the process would exit before sync/release/db ever run.
  });
  return Promise.race([
    Promise.resolve(promise).then(() => true, (err) => {
      logger?.warn?.({ step: label, err: err?.message }, 'Shutdown step failed; continuing');
      return false;
    }),
    timeout,
  ]).finally(() => clearTimeout(timer));
}

export function createShutdownHandler({
  logger,
  exit = (code) => process.exit(code),
  drainTimeoutMs = 10_000,
  flushTimeoutMs = 2_000,
  closeServer = async () => {},
  stopTimers = () => {},
  flushDebouncer = async () => {},
  drain = async () => {},
  syncAuth = async () => {},
  releaseLeases = async () => {},
  closeDb = async () => {},
} = {}) {
  let shuttingDown = false;

  async function runShutdown(signal, exitCode) {
    logger?.info?.({ signal, exit_code: exitCode }, 'Graceful shutdown started');
    const deadline = Date.now() + drainTimeoutMs;
    const remaining = () => Math.max(250, deadline - Date.now());

    await withTimeout(closeServer(), 2_000, 'close_server', logger);
    try { stopTimers(); } catch (err) {
      logger?.warn?.({ err: err?.message }, 'Stopping timers failed; continuing');
    }
    await withTimeout(flushDebouncer(), flushTimeoutMs, 'flush_debouncer', logger);
    await withTimeout(drain(), remaining(), 'drain', logger);
    // Auth sync before lease release: the next owner must see the
    // latest creds, and fencing rejects our writes after handover.
    await withTimeout(syncAuth(), remaining(), 'sync_auth', logger);
    await withTimeout(releaseLeases(), 2_000, 'release_leases', logger);
    await withTimeout(closeDb(), 2_000, 'close_db', logger);
    logger?.info?.({ signal, exit_code: exitCode }, 'Graceful shutdown complete');
    exit(exitCode);
  }

  return function handleShutdown(signal, exitCode = 0) {
    if (shuttingDown) {
      logger?.error?.({ signal }, 'Second shutdown signal; forcing exit');
      exit(1);
      return Promise.resolve();
    }
    shuttingDown = true;
    return runShutdown(signal, exitCode);
  };
}
