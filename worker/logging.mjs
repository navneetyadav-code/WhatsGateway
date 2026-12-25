import pino from 'pino';
import crypto from 'crypto';

// Structured worker logging: every line carries service/worker/version
// base fields; sensitive keys are redacted by path so bodies, phone
// numbers and secrets cannot leak through a careless log call.
export const LOG_REDACT_PATHS = [
  'authorization',
  'headers.authorization',
  'headers["x-worker-token"]',
  'worker_token',
  'api_key',
  'apiKey',
  'password',
  'secret',
  'token',
  'access_token',
  'refresh_token',
  'phone',
  'recipient',
  'body',
  'message_body',
  'payload',
  '*.api_key',
  '*.password',
  '*.secret',
  '*.token',
  '*.phone',
  '*.recipient',
  '*.body',
  'jid',
  'remote_jid',
  'email',
  'headers.cookie',
  '*.jid',
  '*.remote_jid',
  '*.email',
];

export function createWorkerLogger({
  workerId = 'worker',
  version = process.env.APP_VERSION || 'dev',
  buildSha = process.env.BUILD_SHA || '',
  level = process.env.LOG_LEVEL || 'warn',
  destination = undefined,
} = {}) {
  const options = {
    level,
    base: {
      service: 'whatsapp-worker',
      worker_id: workerId,
      version,
      build_sha: buildSha,
    },
    redact: { paths: LOG_REDACT_PATHS, censor: '[redacted]' },
  };
  return destination ? pino(options, destination) : pino(options);
}

export function isValidRequestId(raw) {
  return typeof raw === 'string' && /^[A-Za-z0-9._-]{8,64}$/.test(raw);
}

export function generateRequestId() {
  return crypto.randomBytes(16).toString('hex');
}

/**
 * Express middleware: accept a valid X-Request-Id or generate one,
 * always return it, and attach a child logger bound to it.
 */
export function requestIdMiddleware(logger) {
  return (req, res, next) => {
    const incoming = req.get ? req.get('X-Request-Id') : req.headers?.['x-request-id'];
    const requestId = isValidRequestId(incoming) ? incoming : generateRequestId();
    req.requestId = requestId;
    req.log = logger.child({ request_id: requestId });
    if (typeof res.set === 'function') res.set('X-Request-Id', requestId);
    else if (typeof res.setHeader === 'function') res.setHeader('X-Request-Id', requestId);
    next();
  };
}
