import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { t, resolveLocale, detectUserLanguage, catalogKeys, SUPPORTED_LOCALES } from '../worker/i18n.mjs';
import { tDigest } from '../worker/digest-i18n.mjs';
import { buildFormattedDigest } from '../worker/email-digest.mjs';
import { getProviderFailureFallbackText } from '../worker/provider-fallback.mjs';
import { fakeDraftFallback } from '../worker/fake-draft-guard.mjs';

test('every locale catalog has identical keys', () => {
  const en = catalogKeys('en').sort();
  for (const loc of SUPPORTED_LOCALES) assert.deepEqual(catalogKeys(loc).sort(), en, loc);
});

test('locale resolves once from user text, env override wins', () => {
  assert.equal(detectUserLanguage('show my emails'), 'en');
  assert.equal(detectUserLanguage('aaj ke mails dikhao'), 'hinglish');
  assert.equal(detectUserLanguage('आज के मेल दिखाओ'), 'hi');
  assert.equal(resolveLocale('aaj ke mails dikhao', 'en'), 'en');
  assert.equal(resolveLocale('show emails', 'hinglish'), 'hinglish');
  assert.equal(resolveLocale('show emails', 'auto'), 'en');
});

test('t interpolates and falls back', () => {
  assert.match(t('en', 'digest.number_missing', { number: 9, count: 3 }), /#9.*1 to 3/);
  assert.equal(t('xx', 'digest.empty'), t('en', 'digest.empty'));
  assert.equal(t('en', 'no.such.key'), 'no.such.key');
  assert.equal(tDigest('hinglish', 'empty'), t('hinglish', 'digest.empty'));
});

test('english digest contains no Hinglish system strings', () => {
  const items = [{ id: '1', senderName: 'GitHub', from: 'a@b.c', shortSubject: 'CI', summary: 'ok', category: 'updates' }];
  const en = buildFormattedDigest({ items, totalFetched: 1, promoSpamCount: 0, lang: 'en' }).messages.join('\n');
  assert.match(en, /Today's Emails/);
  assert.doesNotMatch(en, /Aaj ke|wala mail|Kisi mail/);
  const hi = buildFormattedDigest({ items, totalFetched: 1, promoSpamCount: 0, lang: 'hinglish' }).messages.join('\n');
  assert.match(hi, /Aaj ke Mails/);
  assert.match(hi, /wala mail padho/);
});

test('fallbacks follow the user language, default English', () => {
  assert.match(getProviderFailureFallbackText('hello'), /try again/i);
  assert.match(getProviderFailureFallbackText('aaj ka weather batao'), /dubara try karein/i);
  assert.match(fakeDraftFallback('send it please'), /nothing was sent/i);
  assert.match(fakeDraftFallback('bhej do'), /kuch bhi bheja/i);
});

test('php lang catalogs have identical keys', () => {
  const keys = (f) => [...readFileSync(new URL(`../src/lang/${f}`, import.meta.url), 'utf8')
    .matchAll(/'([a-z0-9_.]+)'\s*=>/gi)].map((m) => m[1]).sort();
  assert.deepEqual(keys('hinglish.php'), keys('en.php'));
  assert.deepEqual(keys('hi.php'), keys('en.php'));
  assert.ok(keys('en.php').length >= 40);
});

test('per-user reply language setting wins over env and detection', async () => {
  const { normalizeReplyLanguage, replyLanguageDirective, REPLY_LANGUAGE_OPTIONS } = await import('../worker/i18n.mjs');
  assert.deepEqual(REPLY_LANGUAGE_OPTIONS, ['auto', 'en', 'hinglish', 'hi']);
  assert.equal(normalizeReplyLanguage('EN'), 'en');
  assert.equal(normalizeReplyLanguage('bogus'), 'auto');
  assert.equal(normalizeReplyLanguage(null), 'auto');
  // User asks in Hinglish, setting English always -> English.
  assert.equal(resolveLocale('aaj ke mails dikhao', 'hinglish', 'en'), 'en');
  assert.equal(resolveLocale('show my emails', 'en', 'hinglish'), 'hinglish');
  assert.equal(resolveLocale('show my emails', null, 'hi'), 'hi');
  // Auto falls through to env, then detection.
  assert.equal(resolveLocale('aaj ke mails dikhao', null, 'auto'), 'hinglish');
  assert.equal(resolveLocale('aaj ke mails dikhao', 'en', 'auto'), 'en');
  assert.match(replyLanguageDirective('en', 'aaj ke mails dikhao'), /always reply in English/);
  assert.match(replyLanguageDirective('auto'), /match the language/);
  assert.match(getProviderFailureFallbackText('aaj ka weather batao', 'en'), /try again/i);
  assert.match(fakeDraftFallback('send it please', 'hinglish'), /kuch bhi bheja/i);
});
