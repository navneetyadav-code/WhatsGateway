/**
 * Back-compat shim: digest strings now live in the central catalog
 * (worker/i18n.mjs) so every reply uses one locale end to end.
 */
import { t } from './i18n.mjs';

export { detectUserLanguage, resolveLocale, localeLabel, normalizeReplyLanguage, REPLY_LANGUAGE_OPTIONS } from './i18n.mjs';

export function tDigest(lang, key, vars = {}) {
  return t(lang, `digest.${key}`, vars);
}
