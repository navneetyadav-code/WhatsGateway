import test from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

const ROOT = process.cwd();

test('Batch 2D: normalize_phone strictly validates WhatsApp JIDs and rejects XSS payloads', () => {
  const phpCode = `<?php
    require 'src/bootstrap.php';
    $cases = [
      ['<img src=x onerror=alert(1)>@s.whatsapp.net', ''],
      ['<svg/onload=alert(1)>@g.us', ''],
      ['bad<script>@lid', ''],
      ['not-digits@s.whatsapp.net', ''],
      ['919507286092@s.whatsapp.net', '919507286092@s.whatsapp.net'],
      ['120363012345678901@g.us', '120363012345678901@g.us'],
      ['919876543210-1600000000@g.us', '919876543210-1600000000@g.us'],
      ['1234567890@lid', '1234567890@lid'],
      ['+91 98765 43210', '+919876543210'],
    ];
    foreach ($cases as [$input, $expected]) {
      $actual = normalize_phone($input);
      if ($actual !== $expected) {
        fwrite(STDERR, "FAIL {$input} => {$actual} (expected {$expected})\\n");
        exit(1);
      }
    }
    echo "JID_VALIDATION_OK";
  `;

  const proc = spawnSync('php', [], { cwd: ROOT, input: phpCode, encoding: 'utf8' });
  assert.equal(proc.status, 0, proc.stderr || proc.stdout);
  assert.equal(proc.stdout.trim(), 'JID_VALIDATION_OK');
});

test('Batch 2D: dashboard.js queue and recent activity tables escape msg.recipient', () => {
  const dashboardJs = readFileSync(resolve(ROOT, 'public/assets/dashboard.js'), 'utf8');
  assert.doesNotMatch(dashboardJs, /\$\{msg\.recipient\}/, 'Raw msg.recipient interpolation must not exist');
  assert.match(dashboardJs, /const safeRecipient = esc\(msg\.recipient \|\| ''\);/);
  assert.match(dashboardJs, /\$\{safeRecipient\}/);
});
