// Regression tests for functional/API audit findings F-FN-01..F-FN-24.
// BELONGS AT: tests/functional-api-contracts.test.mjs
// RUN: node --test tests/functional-api-contracts.test.mjs
// These are static source-level tests in the style of the repo's existing
// audit tests (e.g. tests/env-example-audit.test.mjs): they assert the fixed
// code shapes exist, so they run without PHP, MySQL or network access.
// On the unfixed baseline (fbb0915) the F-FN-01/02/03/04/05/07/08/11/12/13/
// 23/24 assertions FAIL; on the fixed code they PASS.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';

const ROOT = process.env.WG_REPO_ROOT || process.cwd();
const src = (p) => readFileSync(join(ROOT, p), 'utf8');

test('F-FN-01: send.php rejects recipients with fewer than 7 digits', () => {
  const s = src('public/api/send.php');
  assert.match(s, /strlen\(\$toDigits\) < 7/);
  assert.match(s, /must contain a valid phone number/);
});

test('F-FN-22: session.php implements the send-test action the dashboard calls', () => {
  const s = src('public/session.php');
  assert.match(s, /if \(\$action === 'send-test'\)/);
  assert.match(s, /enqueue_message\(\$userId, null, \$phone, \$message/);
});

test('F-FN-02: worker exposes POST /sessions/:userId/pair-code', () => {
  const s = src('worker/server.mjs');
  assert.match(s, /app\.post\('\/sessions\/:userId\/pair-code'/);
  assert.match(s, /requestPairingCode/);
  const php = src('public/session.php');
  assert.match(php, /sessions\/\{\$userId\}\/pair-code/);
});

test('F-FN-03: ai-generate-tool decrypts saved AI keys before use', () => {
  const s = src('public/api/tools/ai-generate-tool.php');
  assert.match(s, /decrypt_credential\(trim\(\(string\) \(\$kRecord\['api_key'\]/);
});

test('F-FN-04: test-provider accepts custom keys and decrypts stored keys', () => {
  const s = src('public/api/chat/test-provider.php');
  assert.match(s, /'gemini', 'groq', 'openrouter', 'custom'/);
  assert.match(s, /'custom' => trim\(\(string\) \(\$settings\['custom_api_key'\]/);
  assert.match(s, /\$apiKey = decrypt_credential\(\$apiKey\);/);
});

test('F-FN-05: close.php reports real feedback-queue outcome', () => {
  const s = src('public/api/chat/close.php');
  assert.match(s, /feedback_queued/);
  assert.match(s, /could not be queued/);
  assert.doesNotMatch(s, /'bot', 'Support System', 'text', \?, 'sent'\)/);
});

test('F-FN-07: live-chat send marks the message failed if queueing fails', () => {
  const s = src('public/api/chat/send.php');
  assert.match(s, /UPDATE chat_messages SET status = 'failed' WHERE id = \?/);
});

test('F-FN-08: toggle/delete verify the record exists before reporting success', () => {
  const s = src('src/lib/ApiHelper.php');
  assert.match(s, /SELECT 1 FROM `\{\$table\}` WHERE id = \? AND user_id = \? LIMIT 1/);
  assert.match(s, /not found\."], 404/);
});

test('F-FN-11: search LIKE patterns escape % and _', () => {
  for (const p of [
    'public/api/chat/conversations.php',
    'public/api/groups.php',
    'src/data/dashboard/feedback.data.php',
    'src/data/dashboard/knowledge.data.php',
  ]) {
    const s = src(p);
    assert.match(s, /str_replace\(\['!', '%', '_'\]/, p);
    assert.match(s, /ESCAPE \\?'!\\?'/, p); // PHP files store it as ESCAPE \'!\'
  }
  const w = src('worker/server.mjs');
  assert.match(w, /escapeLike/);
  assert.match(w, /file_path LIKE \? ESCAPE '!'/);
});

test('F-FN-12: session status returns 502 when the worker is down', () => {
  const s = src('public/session.php');
  assert.match(s, /\], !empty\(\$response\['ok'\]\) \? 200 : 502\);/);
});

test('F-FN-13: contacts opt_in is parsed as boolean, not (int) cast', () => {
  const s = src('public/api/contacts.php');
  assert.match(s, /FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE/);
  assert.doesNotMatch(s, /\?opt_in.*\(int\) \$_GET\['opt_in'\]/);
});

test('F-FN-23: parameterless templates do not produce literal "[name]" text', () => {
  const s = src('public/api/send.php');
  assert.doesNotMatch(s, /"\[\$templateName\]"/);
});

test('F-FN-24: unknown tool categories are not faked as successful tests', () => {
  const s = src('public/api/tools/test-tool.php');
  assert.doesNotMatch(s, /Built-in handler simulated successfully/);
  assert.match(s, /is not supported for live testing/);
});

test('F-FN-19: docs no longer claim wamid ids at queue time', () => {
  const readme = src('README.md');
  assert.doesNotMatch(readme, /"id": "wamid\./);
  assert.doesNotMatch(readme, /returns compliant `wamid` response structures/);
  const endpoints = src('docs/endpoints.txt');
  assert.doesNotMatch(endpoints, /"id": "wamid\./);
  assert.doesNotMatch(endpoints, /"request_id": "req_/);
});
