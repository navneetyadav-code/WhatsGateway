import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtemp, mkdir, writeFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { createBaileysHelpers } from '../worker/baileys-helpers.mjs';

const international = '4512345678';
const lid = '12345678901234';
const preserve = { preserveInternational: true };

function helpers(sessionDir) {
  return createBaileysHelpers({
    db: { async execute() { return [[]]; } },
    logger: { warn() {} },
    sessionDir,
    defaultCountryCode: '91',
  });
}

test('assistant PN resolution preserves actual international digits while bare local and legacy inputs still normalize', async () => {
  const { resolveJidToPhone } = helpers('.');
  assert.equal(await resolveJidToPhone(1, international + '@s.whatsapp.net', null, preserve), international);
  assert.equal(await resolveJidToPhone(1, international + ':12@s.whatsapp.net', null, preserve), international);
  assert.equal(await resolveJidToPhone(1, '9876543210', null, preserve), '919876543210');
  // Retain backwards-compatible normalization for other callers.
  assert.equal(await resolveJidToPhone(1, '9876543210@s.whatsapp.net'), '919876543210');
});

test('assistant LID mappings preserve international numbers from Baileys or persisted reverse mappings', async () => {
  const root = await mkdtemp(join(tmpdir(), 'wg-assistant-phone-'));
  try {
    const { resolveJidToPhone } = helpers(root);
    const session = { sock: { signalRepository: { lidMapping: { getPNForLID: async () => international + '@s.whatsapp.net' } } } };
    assert.equal(await resolveJidToPhone(1, lid + '@lid', session, preserve), international);
    const authDir = join(root, 'user_1');
    await mkdir(authDir);
    await writeFile(join(authDir, 'lid-mapping-' + lid + '_reverse.json'), JSON.stringify(international));
    assert.equal(await resolveJidToPhone(1, lid + '@lid', null, preserve), international);
    assert.equal(await resolveJidToPhone(1, lid, null, preserve), international);
    assert.equal(await resolveJidToPhone(2, lid + '@lid', null, preserve), lid);
  } finally {
    await rm(root, { recursive: true, force: true });
  }
});
