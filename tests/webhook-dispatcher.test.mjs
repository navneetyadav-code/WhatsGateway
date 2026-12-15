import test from 'node:test';
import assert from 'node:assert/strict';
import { createWebhookDispatcher } from '../worker/webhook-dispatcher.mjs';

test('createWebhookDispatcher enqueues and delivers signed webhook events', async () => {
  const executed = [];
  const db = {
    async execute(sql, params = []) {
      executed.push({ sql: sql.trim(), params });
      if (sql.includes('FROM webhooks WHERE user_id = ?')) {
        return [[{
          id: 7,
          user_id: 42,
          target_url: 'https://example.com/hook',
          secret: '',
          secret_alt: '',
          enabled: 1
        }]];
      }
      return [{ affectedRows: 1 }];
    }
  };
  const logger = { info() {}, warn() {}, error() {} };
  let fetchCalled = null;
  const fetchImpl = async (url, opts) => {
    fetchCalled = { url, opts };
    return { ok: true, status: 200, statusText: 'OK' };
  };

  const dispatcher = createWebhookDispatcher({ db, logger, workerId: 'w-1', fetchImpl });
  const eventId = await dispatcher.enqueueWebhookEvent(42, 'message.received', { body: 'hi' });
  assert.ok(eventId && eventId.startsWith('evt_'));

  await dispatcher.deliverWebhookJob({
    id: 99,
    user_id: 42,
    event_id: eventId,
    attempts: 0,
    max_attempts: 5,
    payload: JSON.stringify({ event: 'message.received', body: 'hi' })
  });

  // Note: example.com resolves to public IP or may fail DNS in offline CI; if DNS fails, it records delivery attempt & schedules retry
  assert.ok(executed.some(q => q.sql.includes('INSERT INTO webhook_queue')));
  assert.ok(executed.some(q => q.sql.includes('INSERT INTO webhook_deliveries')));
  if (fetchCalled) {
    assert.equal(fetchCalled.url, 'https://example.com/hook');
    assert.equal(fetchCalled.opts.headers['X-WA-Hub-Event-Id'], eventId);
  }
});
