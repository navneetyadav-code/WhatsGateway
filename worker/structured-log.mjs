// Structured JSON fallback logger for worker modules that do not
// receive the injected pino logger. Same shape as pino lines
// (level/time/service/version/msg) so log pipelines parse both.
// Callers must still never pass bodies, phone numbers or secrets.
const LEVELS = { debug: 20, info: 30, warn: 40, error: 50 };

function formatArg(arg) {
  if (arg instanceof Error) return arg.message;
  if (typeof arg === 'string') return arg;
  try {
    return JSON.stringify(arg);
  } catch {
    return String(arg);
  }
}

export function logEvent(level, ...args) {
  const line = {
    level: LEVELS[level] ?? 30,
    time: Date.now(),
    service: 'whatsapp-worker',
    version: process.env.APP_VERSION || 'dev',
    build_sha: process.env.BUILD_SHA || '',
    msg: args.map(formatArg).join(' ').slice(0, 1000),
  };
  process.stderr.write(`${JSON.stringify(line)}\n`);
}

export const structuredConsole = {
  debug: (...args) => logEvent('debug', ...args),
  info: (...args) => logEvent('info', ...args),
  warn: (...args) => logEvent('warn', ...args),
  error: (...args) => logEvent('error', ...args),
};
