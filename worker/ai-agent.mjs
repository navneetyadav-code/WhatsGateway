import { buildPersonalPrompt } from './engine-personal.mjs';
import { dispatchLlmCascade } from './llm-dispatcher.mjs';
import { formatForWhatsApp } from './whatsapp-formatter.mjs';
import { sanitizeInput, detectJailbreakOrInjection, scrubSecrets, verifyCallerRole, validateToolAcl } from './ai-security.mjs';
import { tokenize, buildTfVector, cosineSimilarity, denseCosineSimilarity } from './lib/vector-search.mjs';

export {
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
 * Personal Assistant AI Agent facade
 * ----------------------------------
 * Customer Support mode is removed: there is no support prompt, knowledge
 * base RAG retrieval, or frustration/escalation detection in the worker.
 * The only prompt this facade builds is the personal assistant prompt.
 */

/**
 * Format the personal assistant system prompt.
 * The legacy chunks/agentMode arguments are accepted for call-site
 * compatibility and ignored: no knowledge-base content is ever injected.
 */
export function buildPromptWithRag(systemPersona, _retrievedChunks, customerMessage, options = {}) {
  return {
    systemPrompt: buildPersonalPrompt(systemPersona, options),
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
