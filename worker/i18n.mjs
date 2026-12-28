/**
 * Central i18n for worker user-facing strings.
 *
 * One locale per reply, resolved once from the user's own message (or the
 * WG_LOCALE env override: en | hinglish | hi | auto). Every system string in
 * that reply comes from the same locale catalog, so a reply never mixes
 * English and Hinglish. Add a language by adding one catalog below; missing
 * keys fall back to English, then to the key itself.
 */

export const SUPPORTED_LOCALES = ['en', 'hinglish', 'hi'];
export const DEFAULT_LOCALE = 'en';
/** Per-user AI reply language setting (ai_agent_settings.reply_language). */
export const REPLY_LANGUAGE_OPTIONS = ['auto', ...SUPPORTED_LOCALES];
export const DEFAULT_REPLY_LANGUAGE = 'auto';

export function normalizeReplyLanguage(value) {
  const v = String(value || '').trim().toLowerCase();
  return REPLY_LANGUAGE_OPTIONS.includes(v) ? v : DEFAULT_REPLY_LANGUAGE;
}

export function detectUserLanguage(text) {
  const raw = String(text || '').trim();
  if (!raw) return DEFAULT_LOCALE;
  if (/[\u0900-\u097F]/.test(raw)) return 'hi';
  const hinglishCue = /\b(aaj|kal|mere|mera|meri|batao|bata|dikhao|dikha|bhejo|bhej|padho|padh|kholo|ka|ke|ki|ko|kya|hua|kitna|kitne|kaun|wala|waala|saare|karo|kar\s*do|kr\s*do|nahi|chahiye|rukiye|thoda|abhi|dubara|baaki|aur|pehle|iska|isko)\b/i;
  if (hinglishCue.test(raw)) return 'hinglish';
  return DEFAULT_LOCALE;
}

/**
 * Resolve the one locale for a reply. Precedence:
 * per-user setting (en|hinglish|hi) > WG_LOCALE env > detect from text.
 * 'auto'/unset at either level falls through to detection.
 */
export function resolveLocale(text = '', configured = process.env.WG_LOCALE, userSetting = null) {
  const user = normalizeReplyLanguage(userSetting);
  if (SUPPORTED_LOCALES.includes(user)) return user;
  const forced = String(configured || '').trim().toLowerCase();
  if (SUPPORTED_LOCALES.includes(forced)) return forced;
  return detectUserLanguage(text);
}

/** Prompt rule enforcing the user's reply-language setting (dynamic, not hardcoded per user). */
export function replyLanguageDirective(userSetting, text = '') {
  const setting = normalizeReplyLanguage(userSetting);
  if (setting === 'auto') {
    return 'Reply language: match the language of the user\'s last message (English, Hinglish, or Hindi). Use exactly one language for the whole reply; never mix or switch mid-reply.';
  }
  return `Reply language: always reply in ${localeLabel(setting)}, regardless of the language the user writes in. Use exactly one language for the whole reply; never mix or switch mid-reply. (Resolved locale: ${resolveLocale(text, null, setting)}.)`;
}

export function localeLabel(locale) {
  return locale === 'hi' ? 'Hindi (Devanagari)'
    : locale === 'hinglish' ? 'Hinglish (Roman Hindi + English)'
    : 'English';
}

const CATALOG = {
  en: {
    'digest.ack': 'Please wait a moment, I am preparing a complete summary of today\'s emails.',
    'digest.duplicate': '⏳ Your email summary job is already running — you will receive the summary here as soon as it finishes.',
    'digest.empty': '📭 No new emails found for today.',
    'digest.disconnected': '🔌 Your Google account is not connected (or authorization has expired). Please connect your Google account on the dashboard *Connectors* page, and I will be able to search, read, summarize, and send emails for you.',
    'digest.status_none': '📭 No email summary job has been started yet.',
    'digest.status_running': '⏳ Email summary is running: *{processed}/{total}* emails processed ({elapsed} elapsed).',
    'digest.status_stale': '⚠️ Email summary ({processed}/{total} emails, {elapsed}) has not updated for {idleMins} min — the job appears stuck.',
    'digest.status_done': '✅ Last email summary completed (*{processed}/{total}* emails processed, {promo} newsletters/promo skipped{failNote}).',
    'digest.status_failed': '❌ Last email summary job failed ({processed}/{total} processed). Reason: {reason}',
    'digest.job_error': '⚠️ Could not finish the email summary: {errMsg}. Please try again shortly.',
    'digest.short_header': '📬 *Today Email Summary* ({dateStr})\nTotal mails received: {total}\nImportant messages:',
    'digest.short_none_important': '- No urgent or important emails today.',
    'digest.short_hint': '_Ask "show updates", "how many newsletters", or "full summary" for details._',
    'digest.no_cache': '📭 No saved email summary found yet. Please ask for today\'s email summary first.',
    'digest.header': '📬 *Today\'s Emails — {date}*',
    'digest.part': '📬 *Today\'s Emails (Part {part}/{total})*',
    'digest.header_stats': 'Total scanned: {totalFetched} | Summarized: {summarized} | Newsletters/Promo: {promo}',
    'digest.section_important': '🔴 *Important / Action Needed*',
    'digest.section_personal': '🟢 *Personal*',
    'digest.section_updates': '🔵 *Updates*',
    'digest.newsletters_skipped': '📰 *Newsletters & Promo*: {count} skipped',
    'digest.none_needed': 'No important or personal emails needed a summary today.',
    'digest.more': '_+{count} more ({range} — reply "show more" or "read mail {example}")_',
    'digest.read_hint': '💡 _To read one, reply with its number: *"read mail 1"* or *"read the GitHub mail"*._',
    'digest.open_hint': '💡 _To read one, quote its exact number: "read mail {number}"_',
    'digest.stale_alert': '⚠️ The email summary job has not updated for 10 min ({processed}/{total} emails) — it appears stuck. Please check the status in a bit or ask for the summary again.',
    'digest.expired': '⏳ The previous email summary has expired. Please ask for today\'s email summary again.',
    'digest.all_mails': '📋 *All Summary Mails ({count})*',
    'digest.all_more': '_+{count} more (say "read mail {example}" for any number 1–{total})_',
    'digest.all_hint': 'To read one, reply: *"read mail {number}"*',
    'digest.number_missing': '⚠️ Mail #{number} is not in the last summary (numbers 1 to {count} are available).',
    'digest.keyword_missing': '🔍 No mail matching *"{keyword}"* in the last summary.',
    'digest.keyword_many': '🔎 *{count}* mails match *"{keyword}"*. Which number should I read?\n{list}\n\nReply: *"read mail {number}"*',
    'digest.which': '📋 The last summary has {count} mails. Which number or sender should I read?',
    'fallback.provider': 'Sorry, I could not process that right now. Please try again in a minute.',
    'fallback.fake_draft': 'Sorry, I could not stage that action properly — nothing was sent or saved. Please say it once more and I will do it correctly.',
  },
  hinglish: {
    'digest.ack': 'Thoda der rukiye, main aaj ke saare mails ka complete summary bhej raha hoon.',
    'digest.duplicate': '⏳ Aapka email summary job already chal raha hai — complete hote hi aapko yahin summary mil jayegi.',
    'digest.empty': '📭 Aaj koi naya email nahi mila.',
    'digest.disconnected': '🔌 Aapka Google account abhi connected nahi hai (ya authorization expire ho gayi hai). Kripya dashboard ke *Connectors* page par jaakar apna Google account connect karein — uske baad main aapke emails check, search, summarize aur send kar sakunga.',
    'digest.status_none': '📭 Abhi tak koi email summary job start nahi hua hai.',
    'digest.status_running': '⏳ Email summary job chal raha hai: *{processed}/{total}* mails ho gaye ({elapsed} se chal raha hai).',
    'digest.status_stale': '⚠️ Email summary job ({processed}/{total} mails, {elapsed}) — {idleMins} min se update nahi hua, job *atka lag raha hai*.',
    'digest.status_done': '✅ Last email summary complete ho chuka hai (*{processed}/{total}* mails processed, {promo} promotions/spam skipped{failNote}).',
    'digest.status_failed': '❌ Last email summary job fail ho gaya ({processed}/{total} processed). Wajah: {reason}',
    'digest.job_error': '⚠️ Email summary banate waqt error aa gaya: {errMsg}. Kripya thodi der baad dubara try karein.',
    'digest.short_header': '📬 *Aaj ka Email Summary* ({dateStr})\nTotal mails received: {total}\nImportant messages:',
    'digest.short_none_important': '- Aaj koi important email nahi hai.',
    'digest.short_hint': '_Aur dekhne ke liye bolein: "updates dikhao", "newsletters kitne", ya "complete summary do"._',
    'digest.no_cache': '📭 Abhi koi recent mail summary saved nahi hai. Pehle *"aaj ke mails ka summary do"* bolein.',
    'digest.header': '📬 *Aaj ke Mails — {date}*',
    'digest.part': '📬 *Aaj ke Mails (Part {part}/{total})*',
    'digest.part': '📬 *Today\'s Emails (Part {part}/{total})*',
    'digest.header_stats': 'Total scanned: {totalFetched} | Summarized: {summarized} | Newsletters/Promo: {promo}',
    'digest.section_important': '🔴 *Important / Action Needed*',
    'digest.section_personal': '🟢 *Personal*',
    'digest.section_updates': '🔵 *Updates*',
    'digest.newsletters_skipped': '📰 *Newsletters & Promo*: {count} skipped',
    'digest.none_needed': 'Aaj koi important ya personal email summary ke liye nahi tha.',
    'digest.more': '_+{count} more ({range} — reply "aur dikhao" or "{example} wala mail padho")_',
    'digest.read_hint': '💡 _Kisi mail ko pura padhne ke liye bolein: *"1 wala mail pura padho"* ya *"GitHub wala mail padho"*._',
    'digest.open_hint': '💡 _Kisi mail ko padhne ke liye usi number se bolein: "{number} wala mail padho"_',
    'digest.stale_alert': '⚠️ Email summary job 10 min se update nahi hua ({processed}/{total} mails) — *atka lag raha hai*. Kripya thodi der me status check karein ya dubara summary maangein.',
    'digest.expired': '⏳ Purani mail summary expire ho chuki hai. Naya summary lene ke liye *"aaj ke mails ka summary do"* bolein.',
    'digest.all_mails': '📋 *All Summary Mails ({count})*',
    'digest.all_more': '_+{count} more (say "{example} wala mail padho" for any number 1–{total})_',
    'digest.all_hint': 'Kisi bhi mail ko padhne ke liye bolein: *"{number} wala mail pura padho"*',
    'digest.number_missing': '⚠️ Last summary me mail #{number} nahi hai (1 se {count} tak available hain).',
    'digest.keyword_missing': '🔍 Last summary me *"{keyword}"* se matching koi mail nahi mila.',
    'digest.keyword_many': '🔎 *"{keyword}"* se {count} mails mile. Kaunsa number padhna hai?\n{list}\n\nReply karein: *"{number} wala mail padho"*',
    'digest.which': '📋 Last summary me {count} mails hain. Kaunsa number ya sender padhna hai?',
    'fallback.provider': 'Sorry, abhi AI service respond nahi kar pa rahi hai. Thodi der me dubara try karein.',
    'fallback.fake_draft': 'Sorry, woh action main sahi se stage nahi kar paya — kuch bhi bheja ya save nahi hua hai. Ek baar phir se bolo, main theek se karta hoon.',
  },
  hi: {
    'digest.ack': 'कृपया थोड़ा इंतज़ार करें, मैं आज के सभी ईमेल का पूरा सारांश तैयार कर रहा हूँ।',
    'digest.duplicate': '⏳ आपका ईमेल सारांश कार्य पहले से चल रहा है — पूरा होते ही आपको यहीं सारांश मिल जाएगा।',
    'digest.empty': '📭 आज कोई नया ईमेल नहीं मिला।',
    'digest.disconnected': '🔌 आपका Google खाता अभी कनेक्ट नहीं है (या अनुमति समाप्त हो गई है)। कृपया डैशबोर्ड के *Connectors* पेज पर जाकर Google कनेक्ट करें।',
    'digest.status_none': '📭 अभी तक कोई ईमेल सारांश कार्य शुरू नहीं हुआ है।',
    'digest.status_running': '⏳ ईमेल सारांश चल रहा है: *{processed}/{total}* ईमेल हो गए ({elapsed} से)।',
    'digest.status_stale': '⚠️ ईमेल सारांश ({processed}/{total} ईमेल, {elapsed}) — {idleMins} मिनट से कोई अपडेट नहीं आया, कार्य अटका लग रहा है।',
    'digest.status_done': '✅ पिछला ईमेल सारांश पूरा हो गया (*{processed}/{total}* ईमेल, {promo} प्रमोशन/स्पैम छोड़े गए{failNote})।',
    'digest.status_failed': '❌ पिछला ईमेल सारांश विफल रहा ({processed}/{total} पूरे)। कारण: {reason}',
    'digest.job_error': '⚠️ ईमेल सारांश बनाते समय त्रुटि हुई: {errMsg}। कृपया कुछ देर बाद पुनः प्रयास करें।',
    'digest.short_header': '📬 *आज का ईमेल सारांश* ({dateStr})\nकुल प्राप्त ईमेल: {total}\nमहत्वपूर्ण संदेश:',
    'digest.short_none_important': '- आज कोई महत्वपूर्ण ईमेल नहीं है।',
    'digest.short_hint': '_अधिक देखने के लिए बोलें: "updates दिखाओ", "newsletters कितने", या "पूरा सारांश दो"।_',
    'digest.no_cache': '📭 अभी कोई ईमेल सारांश सहेजा नहीं गया है। कृपया पहले आज के ईमेल का सारांश मांगें।',
    'digest.header': '📬 *आज के ईमेल — {date}*',
    'digest.part': '📬 *आज के ईमेल (भाग {part}/{total})*',
    'digest.header_stats': 'कुल जांचे गए: {totalFetched} | सारांशित: {summarized} | न्यूज़लेटर/प्रोमो: {promo}',
    'digest.section_important': '🔴 *महत्वपूर्ण / कार्रवाई आवश्यक*',
    'digest.section_personal': '🟢 *व्यक्तिगत*',
    'digest.section_updates': '🔵 *अपडेट*',
    'digest.newsletters_skipped': '📰 *न्यूज़लेटर और प्रोमो*: {count} छोड़े गए',
    'digest.none_needed': 'आज किसी महत्वपूर्ण या व्यक्तिगत ईमेल का सारांश आवश्यक नहीं था।',
    'digest.more': '_+{count} और ({range} — "और दिखाओ" या "मेल {example} पढ़ो" लिखें)_',
    'digest.read_hint': '💡 _किसी ईमेल को पढ़ने के लिए लिखें: *"मेल 1 पढ़ो"* या *"GitHub वाला मेल पढ़ो"*।_',
    'digest.open_hint': '💡 _किसी ईमेल को पढ़ने के लिए उसका सही नंबर लिखें: "मेल {number} पढ़ो"_',
    'digest.stale_alert': '⚠️ ईमेल सारांश कार्य 10 मिनट से अपडेट नहीं हुआ ({processed}/{total} ईमेल) — अटका लग रहा है। कृपया कुछ देर में स्थिति जांचें या फिर से सारांश मांगें।',
    'digest.expired': '⏳ पिछला ईमेल सारांश समाप्त हो गया है। कृपया आज के ईमेल का सारांश फिर से मांगें।',
    'digest.all_mails': '📋 *सभी सारांश ईमेल ({count})*',
    'digest.all_more': '_+{count} और (1–{total} में से किसी भी नंबर के लिए "मेल {example} पढ़ो" लिखें)_',
    'digest.all_hint': 'किसी ईमेल को पढ़ने के लिए लिखें: *"मेल {number} पढ़ो"*',
    'digest.number_missing': '⚠️ पिछले सारांश में मेल #{number} नहीं है (1 से {count} तक उपलब्ध हैं)।',
    'digest.keyword_missing': '🔍 पिछले सारांश में *"{keyword}"* से मेल खाता कोई ईमेल नहीं मिला।',
    'digest.keyword_many': '🔎 *"{keyword}"* से {count} ईमेल मिले। कौन सा नंबर पढ़ना है?\n{list}\n\nजवाब लिखें: *"मेल {number} पढ़ो"*',
    'digest.which': '📋 पिछले सारांश में {count} ईमेल हैं। कौन सा नंबर या भेजने वाला पढ़ना है?',
    'fallback.provider': 'माफ़ कीजिए, अभी यह अनुरोध पूरा नहीं हो सका। कृपया थोड़ी देर में फिर से कोशिश करें।',
    'fallback.fake_draft': 'माफ़ कीजिए, वह कार्य सही से तैयार नहीं हो सका — कुछ भी भेजा या सहेजा नहीं गया। कृपया एक बार फिर से कहें।',
  },
};

export function t(locale, key, vars = {}) {
  const loc = SUPPORTED_LOCALES.includes(locale) ? locale : DEFAULT_LOCALE;
  const template = CATALOG[loc]?.[key] ?? CATALOG[DEFAULT_LOCALE][key] ?? key;
  return String(template).replace(/\{(\w+)\}/g, (_, name) =>
    vars[name] === undefined || vars[name] === null ? '' : String(vars[name]));
}

export function catalogKeys(locale = DEFAULT_LOCALE) {
  return Object.keys(CATALOG[locale] || {});
}
