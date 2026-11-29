// Regression tests for F-FN-01: recipient validation in public/api/send.php.
// BELONGS AT: tests/normalize-phone-validation.test.mjs
// RUN: node --test tests/normalize-phone-validation.test.mjs
// Pure-function port of normalize_phone() (src/lib/Support.php) plus the
// digit-count guard added by the F-FN-01 fix. Runs without PHP/MySQL.
// The port is faithful: default country dial code is '91' when
// DEFAULT_COUNTRY_CODE=91 (the shipped .env.example value).
import { test } from 'node:test';
import assert from 'node:assert/strict';

function normalizePhone(phone) {
  phone = phone.trim();
  if (phone === '') return '';
  if (phone.endsWith('@g.us') || phone.endsWith('@lid') || phone.endsWith('@s.whatsapp.net')) {
    return /^\d{5,30}(?:-\d{5,20})?@g\.us$|^\d{5,30}@(?:lid|s\.whatsapp\.net)$/.test(phone) ? phone : '';
  }
  const countryDial = '91';
  const digits = phone.replace(/\D/g, '');
  if (phone.startsWith('+')) return '+' + digits;
  if (digits.startsWith('00')) return '+' + digits.slice(2);
  if (digits.length === 11 && digits.startsWith('0')) return '+' + countryDial + digits.slice(1);
  if (digits.length === 10) return '+' + countryDial + digits;
  return '+' + digits;
}

// The guard added by F-FN-01 (mirrors public/api/send.php).
function recipientIsValid(to) {
  if (to.includes('@')) return true; // JID/group recipients pass through
  const digits = to.replace(/\D/g, '');
  return digits !== '' && digits.length >= 7;
}

test('F-FN-01: non-numeric input normalizes to bare "+" and is rejected', () => {
  assert.equal(normalizePhone('abc'), '+');
  assert.equal(recipientIsValid(normalizePhone('abc')), false);
  assert.equal(normalizePhone(''), '');
  assert.equal(recipientIsValid(normalizePhone('')), false);
});

test('F-FN-01: short digit strings are rejected', () => {
  assert.equal(recipientIsValid(normalizePhone('123')), false);
  assert.equal(recipientIsValid(normalizePhone('123456')), false);
});

test('F-FN-01: valid numbers still pass', () => {
  for (const input of ['919507286092', '+1 415 555 0132', '9507286092', '00919507286092']) {
    assert.equal(recipientIsValid(normalizePhone(input)), true, input);
  }
});

test('F-FN-01: JID recipients pass through unchanged', () => {
  assert.equal(normalizePhone('12345@s.whatsapp.net'), '12345@s.whatsapp.net');
  assert.equal(recipientIsValid('120363025000000@g.us'), true);
  // Markup that merely ends in a JID suffix is rejected by normalize_phone.
  assert.equal(normalizePhone('<img src=x>@s.whatsapp.net'), '');
});
