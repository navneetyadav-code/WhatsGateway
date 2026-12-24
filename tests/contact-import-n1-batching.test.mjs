import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const read = (p) => readFileSync(join(root, p), 'utf8');

const service = read('src/lib/ContactService.php');
const index = read('public/index.php');
const google = read('src/pages/google-contacts.php');

const chunkOf = (name) => {
  const m = service.match(new RegExp(`const ${name} = (\\d+);`));
  assert.ok(m, `${name} constant exists`);
  return Number(m[1]);
};

test('chunk sizes keep bound parameters far below the 65535 limit', () => {
  const upsertChunk = chunkOf('UPSERT_CHUNK_SIZE');
  const lookupChunk = chunkOf('PHONE_LOOKUP_CHUNK_SIZE');
  assert.ok(upsertChunk * 6 <= 65535, 'upsert chunk params bounded (max 6 per row)');
  assert.ok(lookupChunk * 2 + 1 <= 65535, 'lookup chunk params bounded (raw + normalized + tenant)');
  // Statement counts at the documented maxima.
  assert.equal(Math.ceil(5000 / upsertChunk), 20, 'CSV 5000 rows => 20 statements, not 5000');
  assert.equal(Math.ceil(500 / upsertChunk), 2, 'API batch 500 => 2 upsert statements, not 500');
  assert.equal(Math.ceil(500 / lookupChunk), 1, 'API batch 500 => 1 lookup statement, not 500');
});

test('shared helper builds one multi-row upsert per chunk and never owns transactions', () => {
  assert.match(service, /function executeChunkedUpsert\(/);
  assert.match(service, /array_chunk\(\$paramRows, self::UPSERT_CHUNK_SIZE\)/);
  assert.match(service, /implode\(', ', array_fill\(0, count\(\$chunk\), \$rowPlaceholder\)\)/);
  const helper = service.slice(service.indexOf('function executeChunkedUpsert'), service.indexOf('function getByPhones'));
  assert.doesNotMatch(helper, /beginTransaction|->commit\(|rollBack/, 'helper leaves transaction boundaries to callers');
  assert.match(helper, /isolateRowFailures/, 'per-row failure isolation is available for Google import');
});

test('getByPhones is tenant-scoped and matches raw or normalized phone', () => {
  const fn = service.slice(service.indexOf('function getByPhones'), service.indexOf('function list('));
  assert.match(fn, /WHERE user_id = \? AND \(phone IN \(/);
  assert.match(fn, /OR normalized_phone IN \(/);
  assert.match(fn, /array_chunk\(array_keys\(\$requested\), self::PHONE_LOOKUP_CHUNK_SIZE\)/);
});

test('batchUpsert validates, chunk-upserts, then bulk-looks-up saved rows', () => {
  const fn = service.slice(service.indexOf('function batchUpsert'), service.indexOf('function deleteById'));
  assert.match(fn, /self::executeChunkedUpsert\(/);
  assert.match(fn, /self::getByPhones\(/);
  assert.doesNotMatch(fn, /getByPhone\(/, 'no per-contact SELECT remains in batchUpsert');
  assert.doesNotMatch(fn, /\$upsertStmt->execute/, 'no per-contact upsert remains in batchUpsert');
  // Preserved semantics: atomic only above one item, validation errors collected.
  assert.match(fn, /if \(count\(\$batch\) > 1\) \{\s*\$pdo->beginTransaction\(\);/);
  assert.match(fn, /rollBack\(\)/);
  assert.match(fn, /'processed' => count\(\$validItems\)/);
  assert.match(fn, /phone number is required/);
  assert.match(fn, /invalid phone number format/);
});

test('CSV import uses the chunked helper inside its all-or-nothing transaction', () => {
  const block = index.slice(index.indexOf("$page === 'contact-import'"), index.indexOf("$page === 'contacts-export-vcf'"));
  assert.match(block, /ContactService::executeChunkedUpsert\(/);
  assert.match(block, /beginTransaction\(\)/);
  assert.match(block, /rollBack\(\)/);
  assert.doesNotMatch(block, /\$stmt->execute\(/, 'no per-row CSV insert remains');
  assert.match(block, /ON DUPLICATE KEY UPDATE name = VALUES\(name\), opt_in = VALUES\(opt_in\), notes = VALUES\(notes\)/);
  assert.match(block, /\$maxRows = 5000/, 'row cap unchanged');
});

test('Google import collects each page, then chunk-upserts with row isolation', () => {
  assert.match(google, /\$pageRows\[\] = \[/, 'page rows are collected before writing');
  assert.match(google, /ContactService::executeChunkedUpsert\(/);
  assert.match(google, /'\(\?, \?, \?, \?, 1, \?\)'/, 'opt_in stays hard-set to 1 as before');
  assert.match(google, /ON DUPLICATE KEY UPDATE name = VALUES\(name\), opt_in = VALUES\(opt_in\)/);
  assert.match(google, /\$imported \+= \$result\['executed'\];/);
  assert.match(google, /\$skipped \+= \$result\['failed'\];/);
  assert.doesNotMatch(google, /\$stmt->execute\(/, 'no per-number Google upsert remains');
  assert.doesNotMatch(google, /beginTransaction/, 'Google import stays non-transactional per page, as before');
});
