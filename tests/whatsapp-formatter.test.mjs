import test from 'node:test';
import assert from 'node:assert/strict';
import { formatForWhatsApp } from '../worker/whatsapp-formatter.mjs';

const cases = [
  ['2*3', '2×3'], ['2*3=6', '2×3=6'], ['(2*3)', '(2×3)'],
  ['10*20% off', '10×20% off'], ['3 *4', '3 ×4'], ['3* 4', '3× 4'],
  ['2*3 and 4*5', '2×3 and 4×5'], ['2*3\n4*5', '2×3\n4×5'],
  ['*bold* and 2*3', '*bold* and 2×3'], ['2*3 and *bold*', '2×3 and *bold*'],
  ['**bold**', '*bold*'], ['*5 stars*', '*5 stars*'], ['**2*3**', '*2×3*'],
  ['2**3', '2**3'], ['`2*3`', '`2*3`'], ['* item', '• item'],
];
for (const [input, expected] of cases) {
  test(`formatter: ${JSON.stringify(input)} -> ${JSON.stringify(expected)}`, () => {
    assert.equal(formatForWhatsApp(input), expected);
  });
}
