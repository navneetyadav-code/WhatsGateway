import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { workerRuntimeMetrics } from '../worker/http-routes.mjs';
import { LOG_REDACT_PATHS } from '../worker/logging.mjs';

const read = (p) => readFileSync(new URL('../' + p, import.meta.url), 'utf8');

test('Phase 7: worker runtime metrics shape (rss/heap/uptime/sessions/loop delay)', () => {
  const sessions = new Map([
    ['1', { state: 'connected' }],
    ['2', { state: 'connecting' }],
  ]);
  const m = workerRuntimeMetrics(sessions);
  assert.ok(m.rss_bytes > 0 && m.heap_used_bytes > 0);
  assert.ok(m.uptime_seconds >= 0);
  assert.equal(m.sessions, 2);
  assert.equal(m.sessions_connected, 1);
  assert.ok('mean' in m.event_loop_delay_ms && 'p95' in m.event_loop_delay_ms);
  assert.ok('version' in m && 'build_sha' in m);
});

test('Phase 7: worker /metrics is token-gated, health liveness/readiness split', () => {
  const routes = read('worker/http-routes.mjs');
  assert.match(routes, /app\.get\('\/metrics'/);
  assert.match(routes, /probe === 'liveness'/);
  assert.match(routes, /probe: 'readiness'/);
  const server = read('worker/server.mjs');
  // Only /health is exempt from the worker-token middleware, so /metrics
  // inherits token auth.
  assert.match(server, /if \(req\.path === '\/health'\)/);
  assert.doesNotMatch(server, /req\.path === '\/metrics'/);
});

test('Phase 7: pino redact covers phone/jid/email/secrets (Phase 4 verified + extended)', () => {
  for (const path of ['phone', 'recipient', 'body', 'api_key', 'password', 'token', 'jid', 'remote_jid', 'email', 'headers.cookie', 'headers["x-worker-token"]']) {
    assert.ok(LOG_REDACT_PATHS.includes(path), `redact path ${path}`);
  }
});

test('Phase 7: PHP metrics endpoint requires token, health split additive', () => {
  const metrics = read('public/api/metrics.php');
  assert.match(metrics, /obs_metrics_authorized/);
  assert.match(metrics, /METRICS_TOKEN/);
  assert.match(metrics, /obs_queue_metrics/);
  assert.match(metrics, /obs_endpoint_stats/);
  const health = read('public/api/health.php');
  assert.match(health, /probe=liveness|=== 'liveness'/);
  assert.match(health, /'probe' => 'readiness'/);
  assert.match(health, /ping_ms/);
  assert.match(health, /'version' =>/, 'version already exposed (Phase 4) and kept');
});
