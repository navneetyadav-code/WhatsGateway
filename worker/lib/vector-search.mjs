/**
 * Shared Unicode Tokenization, Sparse TF Vectorization & Cosine Similarity Utilities
 * ----------------------------------------------------------------------------------
 * Centralized text-matching primitives used by RAG knowledge retrieval,
 * persistent fact memory, and dynamic tool intent routing.
 */

export const DEFAULT_STOP_WORDS = new Set([
  'a', 'about', 'above', 'after', 'again', 'against', 'all', 'am', 'an', 'and', 'any', 'are', 'as', 'at',
  'be', 'because', 'been', 'before', 'being', 'below', 'between', 'both', 'but', 'by',
  'can', 'could', 'did', 'do', 'does', 'doing', 'down', 'during',
  'each', 'few', 'for', 'from', 'further',
  'had', 'has', 'have', 'having', 'he', 'her', 'here', 'hers', 'herself', 'him', 'himself', 'his', 'how',
  'i', 'if', 'in', 'into', 'is', 'it', 'its', 'itself',
  'just', 'me', 'more', 'most', 'my', 'myself',
  'no', 'nor', 'not', 'now', 'of', 'off', 'on', 'once', 'only', 'or', 'other', 'our', 'ours', 'ourselves', 'out', 'over', 'own',
  'same', 'she', 'should', 'so', 'some', 'such',
  'than', 'that', 'the', 'their', 'theirs', 'them', 'themselves', 'then', 'there', 'these', 'they', 'this', 'those', 'through', 'to', 'too',
  'under', 'until', 'up', 'very',
  'was', 'we', 'were', 'what', 'when', 'where', 'which', 'while', 'who', 'whom', 'why', 'with', 'would',
  'you', 'your', 'yours', 'yourself', 'yourselves'
]);

/**
 * Tokenize text into normalized lowercase terms, filtering out stop words and 1-char tokens.
 * @param {string} text
 * @param {Set<string>} [stopWords=DEFAULT_STOP_WORDS]
 * @returns {string[]}
 */
export function tokenize(text, stopWords = DEFAULT_STOP_WORDS) {
  if (!text || typeof text !== 'string') return [];
  return text
    .toLowerCase()
    .replace(/[^\p{L}\p{N}\s]/gu, ' ')
    .split(/\s+/)
    .filter(token => token.length > 1 && !stopWords.has(token));
}

/**
 * Build a normalized Term-Frequency (TF) sparse vector from a token list.
 * @param {string[]} tokens
 * @returns {Record<string, number>}
 */
export function buildTfVector(tokens) {
  const tf = {};
  if (!tokens || tokens.length === 0) return tf;
  for (const t of tokens) {
    tf[t] = (tf[t] || 0) + 1;
  }
  const total = tokens.length;
  for (const t in tf) {
    tf[t] = tf[t] / total;
  }
  return tf;
}

/**
 * Calculate cosine similarity between two sparse TF vectors.
 * @param {Record<string, number>} vecA
 * @param {Record<string, number>} vecB
 * @returns {number}
 */
export function cosineSimilarity(vecA, vecB) {
  let dotProduct = 0;
  let normA = 0;
  let normB = 0;

  for (const key in vecA) {
    const valA = vecA[key];
    normA += valA * valA;
    if (key in vecB) {
      dotProduct += valA * vecB[key];
    }
  }

  for (const key in vecB) {
    const valB = vecB[key];
    normB += valB * valB;
  }

  if (normA === 0 || normB === 0) return 0;
  return dotProduct / (Math.sqrt(normA) * Math.sqrt(normB));
}

/**
 * Calculate cosine similarity between two dense numeric arrays.
 * @param {number[]} arrA
 * @param {number[]} arrB
 * @returns {number}
 */
export function denseCosineSimilarity(arrA, arrB) {
  if (!Array.isArray(arrA) || !Array.isArray(arrB) || arrA.length !== arrB.length) return 0;
  let dot = 0;
  let normA = 0;
  let normB = 0;
  for (let i = 0; i < arrA.length; i++) {
    dot += arrA[i] * arrB[i];
    normA += arrA[i] * arrA[i];
    normB += arrB[i] * arrB[i];
  }
  if (normA === 0 || normB === 0) return 0;
  return dot / (Math.sqrt(normA) * Math.sqrt(normB));
}

/**
 * Score and return top-K knowledge base chunks against a user query using TF cosine similarity + title boost.
 * @param {Array<{id: number|string, title?: string, content?: string}>} rows
 * @param {string} queryText
 * @param {number} [topK=3]
 * @param {number} [threshold=0.15]
 * @returns {Array<{id: number|string, title: string, content: string, score: number}>}
 */
export function scoreKnowledgeChunks(rows, queryText, topK = 3, threshold = 0.15) {
  if (!Array.isArray(rows) || rows.length === 0 || !queryText) return [];

  const queryTf = buildTfVector(tokenize(queryText));
  const lowerQuery = String(queryText).toLowerCase();
  const scored = [];

  for (const chunk of rows) {
    const chunkTf = buildTfVector(tokenize(`${chunk.title || ''} ${chunk.content || ''}`));
    let sim = cosineSimilarity(queryTf, chunkTf);

    const lowerTitle = (chunk.title || '').toLowerCase();
    if (lowerTitle && lowerQuery.includes(lowerTitle)) {
      sim += 0.3;
    }

    if (sim >= threshold) {
      scored.push({
        id: chunk.id,
        title: chunk.title,
        content: chunk.content,
        score: sim
      });
    }
  }

  scored.sort((a, b) => b.score - a.score);
  return scored.slice(0, topK);
}


const RAG_PAGE_SIZE = 500;
const RAG_MAX_CHUNKS = 10000;

/**
 * Retrieve top-K over ALL active chunks via keyset pagination.
 * The old single unordered `LIMIT 200` silently dropped every chunk past an
 * arbitrary 200 (in practice the newest), so relevant knowledge never
 * reached scoring. Scores are per-chunk independent, so scoring each page
 * and merging page top-Ks is exact. Past RAG_MAX_CHUNKS truncation is
 * logged explicitly instead of silent.
 */
export async function fetchAndScoreKnowledgeChunks(db, userId, queryText, topK = 3, threshold = 0.15) {
  const merged = [];
  let lastId = 0;
  let scanned = 0;
  for (;;) {
    const [rows] = await db.execute(
      // Page size is a code constant, inlined: LIMIT placeholders are
      // unreliable under MySQL prepared statements.
      `SELECT id, title, content FROM ai_knowledge_chunks WHERE user_id = ? AND is_active = 1 AND id > ? ORDER BY id ASC LIMIT ${RAG_PAGE_SIZE}`,
      [userId, lastId]
    );
    if (!rows || rows.length === 0) break;
    scanned += rows.length;
    merged.push(...scoreKnowledgeChunks(rows, queryText, topK, threshold));
    lastId = rows[rows.length - 1].id;
    if (rows.length < RAG_PAGE_SIZE) break;
    if (scanned >= RAG_MAX_CHUNKS) {
      console.warn(`[RAG] Knowledge base for user ${userId} exceeds ${RAG_MAX_CHUNKS} active chunks; retrieval truncated at id ${lastId}. A FULLTEXT/vector index is needed at this size.`);
      break;
    }
  }
  merged.sort((a, b) => (b.score - a.score) || (a.id - b.id));
  return merged.slice(0, topK);
}
