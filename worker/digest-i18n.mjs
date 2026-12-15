/**
 * Language detection and localized templates (English / Hinglish / Hindi)
 * for email digest, status, errors, and connector guidance.
 */

export function detectUserLanguage(text) {
  const raw = String(text || '').trim();
  if (!raw) return 'en';
  if (/[\u0900-\u097F]/.test(raw)) return 'hi';

  const hinglishCue = /\b(aaj|kal|mere|mera|meri|batao|bata|dikhao|dikha|bhejo|bhej|padho|padh|kholo|ka|ke|ki|ko|kya|hua|kitna|kitne|kaun|wala|waala|saare|karo|kar\s*do|kr\s*do|nahi|chahiye|rukiye|thoda|abhi|dubara|baaki|aur|pehle|iska|isko)\b/i;
  if (hinglishCue.test(raw)) return 'hinglish';
  return 'en';
}

const TEMPLATES = {
  en: {
    ack: 'Please wait a moment, I am preparing a complete summary of today\'s emails.',
    duplicate: '⏳ Your email summary job is already running — you will receive the summary here as soon as it finishes.',
    empty: '📭 No new emails found for today.',
    disconnected: '🔌 Your Google account is not connected (or authorization has expired). Please connect your Google account on the dashboard *Connectors* page, and I will be able to search, read, summarize, and send emails for you.',
    status_none: '📭 No email summary job has been started yet.',
    status_running: ({ processed, total, elapsed }) => `⏳ Email summary is running: *${processed}/${total}* emails processed (${elapsed} elapsed).`,
    status_stale: ({ processed, total, elapsed, idleMins }) => `⚠️ Email summary (${processed}/${total} emails, ${elapsed}) has not updated for ${idleMins} min — the job appears stuck.`,
    status_done: ({ processed, total, promo, failNote }) => `✅ Last email summary completed (*${processed}/${total}* emails processed, ${promo} newsletters/promo skipped${failNote}).`,
    status_failed: ({ processed, total, reason }) => `❌ Last email summary job failed (${processed}/${total} processed). Reason: ${reason}`,
    job_error: ({ errMsg }) => `⚠️ Could not finish the email summary: ${errMsg}. Please try again shortly.`,
    short_header: ({ dateStr, total }) => `📬 *Today Email Summary* (${dateStr})\nTotal mails received: ${total}\nImportant messages:`,
    short_none_important: '- No urgent or important emails today.',
    short_hint: '_Ask "show updates", "how many newsletters", or "full summary" for details._',
    no_cache: '📭 No saved email summary found yet. Please ask for today\'s email summary first.',
  },
  hinglish: {
    ack: 'Thoda der rukiye, main aaj ke saare mails ka complete summary bhej raha hoon.',
    duplicate: '⏳ Aapka email summary job already chal raha hai — complete hote hi aapko yahin summary mil jayegi.',
    empty: '📭 Aaj koi naya email nahi mila.',
    disconnected: '🔌 Aapka Google account abhi connected nahi hai (ya authorization expire ho gayi hai). Kripya dashboard ke *Connectors* page par jaakar apna Google account connect karein — uske baad main aapke emails check, search, summarize aur send kar sakunga.',
    status_none: '📭 Abhi tak koi email summary job start nahi hua hai.',
    status_running: ({ processed, total, elapsed }) => `⏳ Email summary job chal raha hai: *${processed}/${total}* mails ho gaye (${elapsed} se chal raha hai).`,
    status_stale: ({ processed, total, elapsed, idleMins }) => `⚠️ Email summary job (${processed}/${total} mails, ${elapsed}) — ${idleMins} min se update nahi hua, job *atka lag raha hai*.`,
    status_done: ({ processed, total, promo, failNote }) => `✅ Last email summary complete ho chuka hai (*${processed}/${total}* mails processed, ${promo} promotions/spam skipped${failNote}).`,
    status_failed: ({ processed, total, reason }) => `❌ Last email summary job fail ho gaya (${processed}/${total} processed). Wajah: ${reason}`,
    job_error: ({ errMsg }) => `⚠️ Email summary banate waqt error aa gaya: ${errMsg}. Kripya thodi der baad dubara try karein.`,
    short_header: ({ dateStr, total }) => `📬 *Aaj ka Email Summary* (${dateStr})\nTotal mails received: ${total}\nImportant messages:`,
    short_none_important: '- Aaj koi important email nahi hai.',
    short_hint: '_Aur dekhne ke liye bolein: "updates dikhao", "newsletters kitne", ya "complete summary do"._',
    no_cache: '📭 Abhi koi recent mail summary saved nahi hai. Pehle *"aaj ke mails ka summary do"* bolein.',
  },
  hi: {
    ack: 'कृपया थोड़ा इंतज़ार करें, मैं आज के सभी ईमेल का पूरा सारांश तैयार कर रहा हूँ।',
    duplicate: '⏳ आपका ईमेल सारांश कार्य पहले से चल रहा है — पूरा होते ही आपको यहीं सारांश मिल जाएगा।',
    empty: '📭 आज कोई नया ईमेल नहीं मिला।',
    disconnected: '🔌 आपका Google खाता अभी कनेक्ट नहीं है (या अनुमति समाप्त हो गई है)। कृपया डैशबोर्ड के *Connectors* पेज पर जाकर Google कनेक्ट करें।',
    status_none: '📭 अभी तक कोई ईमेल सारांश कार्य शुरू नहीं हुआ है।',
    status_running: ({ processed, total, elapsed }) => `⏳ ईमेल सारांश चल रहा है: *${processed}/${total}* ईमेल हो गए (${elapsed} से)।`,
    status_stale: ({ processed, total, elapsed, idleMins }) => `⚠️ ईमेल सारांश (${processed}/${total} ईमेल, ${elapsed}) — ${idleMins} मिनट से कोई अपडेट नहीं आया, कार्य अटका लग रहा है।`,
    status_done: ({ processed, total, promo, failNote }) => `✅ पिछला ईमेल सारांश पूरा हो गया (*${processed}/${total}* ईमेल, ${promo} प्रमोशन/स्पैम छोड़े गए${failNote})।`,
    status_failed: ({ processed, total, reason }) => `❌ पिछला ईमेल सारांश विफल रहा (${processed}/${total} पूरे)। कारण: ${reason}`,
    job_error: ({ errMsg }) => `⚠️ ईमेल सारांश बनाते समय त्रुटि हुई: ${errMsg}। कृपया कुछ देर बाद पुनः प्रयास करें।`,
    short_header: ({ dateStr, total }) => `📬 *आज का ईमेल सारांश* (${dateStr})\nकुल प्राप्त ईमेल: ${total}\nमहत्वपूर्ण संदेश:`,
    short_none_important: '- आज कोई महत्वपूर्ण ईमेल नहीं है।',
    short_hint: '_अधिक देखने के लिए बोलें: "updates दिखाओ", "newsletters कितने", या "पूरा सारांश दो"।_',
    no_cache: '📭 अभी कोई ईमेल सारांश सहेजा नहीं गया है। कृपया पहले आज के ईमेल का सारांश मांगें।',
  },
};

export function tDigest(lang, key, vars = {}) {
  const dict = TEMPLATES[lang] || TEMPLATES.en;
  const entry = dict[key] ?? TEMPLATES.en[key];
  if (typeof entry === 'function') return entry(vars);
  return String(entry || '');
}
