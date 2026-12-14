import { buildSupportPrompt, retrieveSupportKnowledge } from './engine-support.mjs';
import { buildPersonalPrompt } from './engine-personal.mjs';
import { dispatchLlmCascade } from './llm-dispatcher.mjs';
import { formatForWhatsApp } from './whatsapp-formatter.mjs';
import { sanitizeInput, detectJailbreakOrInjection, scrubSecrets, verifyCallerRole, validateToolAcl } from './ai-security.mjs';
import { tokenize, buildTfVector, cosineSimilarity, denseCosineSimilarity, scoreKnowledgeChunks } from './lib/vector-search.mjs';

export {
  buildSupportPrompt,
  retrieveSupportKnowledge,
  buildPersonalPrompt,
  dispatchLlmCascade,
  formatForWhatsApp,
  sanitizeInput,
  detectJailbreakOrInjection,
  scrubSecrets,
  verifyCallerRole,
  validateToolAcl,
  tokenize,
  buildTfVector,
  cosineSimilarity,
  denseCosineSimilarity
};
/**
 * Enterprise Multi-Provider AI Agent & Zero-Cloud Vector RAG Engine
 * ----------------------------------------------------------------
 * Facade over dedicated support/personal engines, vector RAG, and multi-provider LLM dispatcher.
 */

/**
 * Retrieve top-K relevant knowledge chunks for a customer query
 */
export async function retrieveRelevantKnowledge(db, userId, queryText, topK = 3, threshold = 0.15) {
  try {
    const [rows] = await db.execute(
      'SELECT id, title, content, embedding, embedding_model FROM ai_knowledge_chunks WHERE user_id = ? AND is_active = 1 LIMIT 200',
      [userId]
    );
    return scoreKnowledgeChunks(rows, queryText, topK, threshold);
  } catch (err) {
    console.error('[AI Agent RAG] Retrieval error:', err.message);
    return [];
  }
}

/**
 * Detect customer frustration, urgency, or explicit request for a human
 */
export function detectFrustrationAndEscalation(text) {
  if (!text || typeof text !== 'string') {
    return { shouldEscalate: false, score: 0, reason: null, signals: [] };
  }

  const raw = text.trim();
  const lower = raw.toLowerCase();
  const signals = [];
  let score = 0;

  // 1. Explicit human handoff intent phrases (requires explicit handoff intent, not bare generic words like "person" or "agent")
  const HUMAN_KEYWORDS = [
    'talk to human', 'speak to human', 'human agent', 'real human', 'need a human', 'want a human', 'human support',
    'talk to a person', 'speak to a person', 'real person', 'actual person', 'need a person', 'live person',
    'talk to agent', 'speak to agent', 'connect to agent', 'connect me to an agent', 'live agent', 'human representative',
    'customer service representative',
    'talk to someone', 'speak to someone', 'talk to operator', 'speak to operator',
    'transfer to human', 'call transfer', 'transfer me', 'talk to manager', 'speak to manager',
    'insaan se baat', 'kisi se baat', 'baat karao', 'call lagao', 'phone pe baat'
  ];
  for (const kw of HUMAN_KEYWORDS) {
    const regex = new RegExp(`\\b${kw}\\b`, 'i');
    if (regex.test(lower)) {
      signals.push(`explicit_human_request:${kw}`);
      score += 0.9;
      break;
    }
  }

  // 2. High severity complaint / fraud / legal keywords
  // Threat/complaint intent only: bare 'court'/'lawyer'/'fir'/'police'
  // appear in benign questions ("court hearing date?") and must not pause the bot.
  const SEVERE_KEYWORDS = [
    'fraud', 'scam', 'cheater', 'stolen', 'consumer court', 'chargeback',
    'loot liya', 'chor hai', 'fake service', 'worst company',
    'police complaint', 'fir karunga', 'fir karungi', 'court jaunga', 'lawyer bhejunga', 'sue you', 'legal action'
  ];
  for (const kw of SEVERE_KEYWORDS) {
    const regex = new RegExp(`\\b${kw}\\b`, 'i');
    if (regex.test(lower)) {
      signals.push(`severe_risk:${kw}`);
      score += 0.85;
      break;
    }
  }

  // 3. Profanity & Severe Abuse cues
  const PROFANITY_KEYWORDS = [
    'fuck', 'chutiya', 'harami', 'kutta', 'kamina', 'useless bot', 'bakwas', 'fraud company'
  ];
  for (const kw of PROFANITY_KEYWORDS) {
    if (lower.includes(kw)) {
      signals.push(`profanity_abuse:${kw}`);
      score += 0.75;
      break;
    }
  }

  // 4. Frustration / Anger cues
  const ANGER_KEYWORDS = [
    'terrible', 'pathetic', 'idiot', 'stupid', 'waste of time',
    'annoying', 'angry', 'hate this', 'disgusted', 'pagal', 'faltu', 'rubbish', 'nonsense', 'useless'
  ];
  let angerCount = 0;
  for (const kw of ANGER_KEYWORDS) {
    if (lower.includes(kw)) {
      signals.push(`negative_sentiment:${kw}`);
      score += 0.35;
      angerCount++;
      if (angerCount >= 2) break;
    }
  }

  // 4. Shouting heuristic (ALL CAPS)
  const letters = raw.replace(/[^a-zA-Z]/g, '');
  if (letters.length >= 8) {
    const upperCount = (raw.match(/[A-Z]/g) || []).length;
    const upperRatio = upperCount / letters.length;
    if (upperRatio >= 0.70) {
      signals.push('shouting_all_caps');
      score += 0.35;
    }
  }

  // 5. Punctuation intensity
  if (/[!?]{3,}/.test(raw)) {
    signals.push('excessive_punctuation');
    score += 0.25;
  }

  const shouldEscalate = score >= 0.65;
  let primaryReason = 'frustration_detected';
  if (signals.some(s => s.startsWith('explicit_human_request'))) {
    primaryReason = 'explicit_human_request';
  } else if (signals.some(s => s.startsWith('severe_risk'))) {
    primaryReason = 'severe_risk_flag';
  }

  return {
    shouldEscalate,
    score: Math.min(1.0, score),
    reason: shouldEscalate ? primaryReason : null,
    signals
  };
}

/**
 * Format system prompt by delegating directly to the dedicated engine
 */
export function buildPromptWithRag(systemPersona, retrievedChunks, customerMessage, options = {}) {
  const isPersonal = options.agentMode === 'personal';
  let systemPrompt;
  if (isPersonal) {
    systemPrompt = buildPersonalPrompt(systemPersona, options);
  } else {
    systemPrompt = buildSupportPrompt(systemPersona, retrievedChunks, options);
  }

  return {
    systemPrompt,
    userMessage: customerMessage
  };
}

/**
 * Execute Multi-Provider Generation Cascade via Dedicated LLM Dispatcher
 */
export async function generateAiReply(settings, systemPrompt, customerMessage, conversationHistory = [], toolsContext = null) {
  const rawReply = await dispatchLlmCascade(settings, systemPrompt, customerMessage, conversationHistory, toolsContext);
  return formatForWhatsApp(rawReply);
}
