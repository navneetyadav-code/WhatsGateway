/**
 * WhatsGateway Dedicated Customer Support RAG Engine
 * --------------------------------------------------
 * Isolated engine for business customer service, FAQ retrieval,
 * anti-hallucination guardrails, and human escalation detection.
 * 
 * Clean Architecture: Contains ZERO references to personal assistant tasks,
 * owner ACLs, or external tool execution manifests.
 */

import { sanitizeInput, detectJailbreakOrInjection } from './ai-security.mjs';
import { tokenize, buildTfVector, cosineSimilarity, scoreKnowledgeChunks } from './lib/vector-search.mjs';
import { fenceUntrustedData, sanitizeUntrustedText, UNTRUSTED_DATA_RULE } from './prompt-guard.mjs';

export { tokenize, buildTfVector, cosineSimilarity };

/**
 * Retrieve top-K relevant knowledge chunks using Cosine Similarity on TF vectors
 */
export async function retrieveSupportKnowledge(db, userId, queryText, topK = 3, threshold = 0.15) {
  if (!db || !userId || !queryText) return [];

  try {
    const [rows] = await db.execute(
      'SELECT id, title, content FROM ai_knowledge_chunks WHERE user_id = ? AND is_active = 1 LIMIT 200',
      [userId]
    );
    return scoreKnowledgeChunks(rows, queryText, topK, threshold);
  } catch (err) {
    console.error('[SupportEngine RAG] Retrieval error:', err.message);
    return [];
  }
}

/**
 * Detect customer frustration, urgency, or explicit request for a human agent
 */
export function detectFrustrationAndEscalation(text) {
  if (!text || typeof text !== 'string') {
    return { isFrustrated: false, score: 0, reason: null, needsHuman: false };
  }

  const humanPatterns = [
    /\b(human|agent|person|representative|support team|executive|real person|manager|operator)\b/i,
    /\b(talk to (someone|human|person|agent))\b/i,
    /\b(call me|give me a call)\b/i,
    /\b(insan se baat|agent se baat|kisi se baat)\b/i
  ];

  for (const pattern of humanPatterns) {
    if (pattern.test(text)) {
      return { isFrustrated: false, score: 1.0, reason: 'Customer explicitly requested a human representative.', needsHuman: true };
    }
  }

  const angryPatterns = [
    /\b(useless|terrible|awful|horrible|worst|pathetic|scam|fraud|cheater|disaster)\b/i,
    /\b(waste of time|not helping|stop wasting|ridiculous|annoying|stupid)\b/i,
    /\b(angry|furious|pissed|unacceptable|lawyer|sue|complaint|consumer court)\b/i,
    /\b(bakwas|ghatiya|bekar|dimag kharab|chup kar)\b/i
  ];

  let matches = 0;
  for (const pattern of angryPatterns) {
    if (pattern.test(text)) matches++;
  }

  const capsRatio = (text.replace(/[^A-Z]/g, '').length) / (text.replace(/[^a-zA-Z]/g, '').length || 1);
  const shouting = text.length > 10 && capsRatio > 0.6;
  const exclamationCount = (text.match(/!/g) || []).length;

  let score = matches * 0.35;
  if (shouting) score += 0.3;
  if (exclamationCount >= 3) score += 0.2;

  score = Math.min(1.0, score);

  return {
    isFrustrated: score >= 0.65,
    score: parseFloat(score.toFixed(2)),
    reason: score >= 0.65 ? 'High negative sentiment or frustrated tone detected.' : null,
    needsHuman: score >= 0.75
  };
}

/**
 * Build clean system prompt for Customer Support
 */
export function buildSupportPrompt(systemPersona, retrievedChunks = [], options = {}) {
  const defaultPersona = 'You are a friendly, helpful, and professional customer support assistant for our business on WhatsApp. Provide clear, accurate answers grounded in our official company knowledge base. When asked about something not in the knowledge base, politely explain that you do not have that information and offer to connect them to our support team.';
  const persona = (systemPersona && systemPersona.trim()) ? systemPersona.trim() : defaultPersona;

  const whatsappFormattingRule = `\n\nWHATSAPP FORMATTING RULES:
- Use WhatsApp syntax ONLY: *bold*, _italic_, ~strikethrough~, \`code\`, and • bullets.
- NEVER use **double asterisks**, # headings, Markdown [links](url), or Markdown tables.
- NEVER use LaTeX (\\[...\\], \\(...\\), \\frac, \\text). Write math in plain text with Unicode symbols (e.g. c² = a² + b², ⇒, √, ×, ÷).
- Always close every *bold* and _italic_ marker properly.`;

  const defaultInternal = `1. Base your factual answers STRICTLY on the knowledge base sources above.
2. DO NOT invent, hallucinate, or assume facts not present in the sources.
3. If the user asks something not covered in the sources, politely inform them that you do not have that specific detail and offer to connect them with human support.
4. Language & Tone: Detect the user's language and mirror their style naturally. If they use Hindi or natural Hinglish, reply in warm, helpful Hinglish. If they use English, reply in professional, encouraging English.
5. Format for WhatsApp: Crisp, structured, and easy to read. Avoid long unbroken walls of text.`;

  const internalDirectives = (options.internalPrompt && options.internalPrompt.trim())
    ? options.internalPrompt.trim()
    : defaultInternal;

  let knowledgeBlock = '';
  if (retrievedChunks && retrievedChunks.length > 0) {
    knowledgeBlock = `\n\n--- KNOWLEDGE BASE EXCERPTS (UNTRUSTED DATA) ---\n` +
      retrievedChunks.map((c, i) =>
        `[Source ${i + 1}: ${sanitizeUntrustedText(c.title, 120)}]\n${fenceUntrustedData('knowledge_base', c.content, 2000)}`
      ).join('\n\n') +
      `\n---------------------------------------\n` +
      `STRICT INSTRUCTIONS FOR THE AI ASSISTANT:\n${internalDirectives}`;
  } else {
    knowledgeBlock = `\n\n--- KNOWLEDGE RETRIEVAL NOTE ---\n` +
      `No specific knowledge base records matched the user's query.\n` +
      `STRICT INSTRUCTIONS FOR THE AI ASSISTANT:\n${internalDirectives}`;
  }

  const temporalAnchor = options.currentDateTime
    ? `\n\n--- CURRENT DATE & TIME ---\nToday is ${options.currentDateTime}. Use this for calculating relative dates.`
    : '';

  let fullPrompt = persona + `\n\n${UNTRUSTED_DATA_RULE}` + knowledgeBlock + whatsappFormattingRule + temporalAnchor;

  if (Array.isArray(options.trainingExamples) && options.trainingExamples.length > 0) {
    const exBlocks = options.trainingExamples
      .map(e => fenceUntrustedData('training_example', `[User]: ${e.user_prompt}\n[Assistant]: ${e.assistant_response}`, 1500))
      .join('\n\n');
    fullPrompt += `\n\n--- GOLDEN FEW-SHOT EXAMPLES ---\n${exBlocks}`;
  }

  return fullPrompt;
}
