import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import * as aiAgent from '../worker/ai-agent.mjs';
import * as vectorSearch from '../worker/lib/vector-search.mjs';

// Customer Support removal (Phase 2): the knowledge-base RAG retrieval this
// file used to paginate-test no longer exists. These assertions pin its
// absence so support RAG cannot quietly return, while the shared text
// primitives personal fact memory relies on keep working at full strength.

test('worker exposes no support prompt, RAG retrieval, or escalation detector', () => {
  for (const name of ['buildSupportPrompt', 'retrieveSupportKnowledge', 'retrieveRelevantKnowledge', 'detectFrustrationAndEscalation']) {
    assert.equal(name in aiAgent, false, `ai-agent must not export ${name}`);
  }
  for (const name of ['fetchAndScoreKnowledgeChunks', 'scoreKnowledgeChunks']) {
    assert.equal(name in vectorSearch, false, `vector-search must not export ${name}`);
  }
});

test('no worker module imports the deleted support engines or queries the knowledge base', () => {
  const workerDir = resolve(dirname(fileURLToPath(import.meta.url)), '..', 'worker');
  const offenders = [];
  for (const entry of readdirSync(workerDir, { withFileTypes: true })) {
    if (!entry.isFile() || !entry.name.endsWith('.mjs')) continue;
    if (entry.name === 'engine-support.mjs' || entry.name === 'chat-resolution.mjs') continue;
    const src = readFileSync(resolve(workerDir, entry.name), 'utf8');
    if (/engine-support|chat-resolution|ai_knowledge_chunks|chat_escalations|chat_feedback/.test(src)) {
      offenders.push(entry.name);
    }
  }
  assert.deepEqual(offenders, []);
});

test('buildPromptWithRag builds only the personal prompt and ignores knowledge chunks', () => {
  const chunk = { title: 'Secret FAQ', content: 'zebra refund policy quixotic guarantee details' };
  for (const agentMode of ['personal', 'support', 'api_only', undefined]) {
    const { systemPrompt, userMessage } = aiAgent.buildPromptWithRag('', [chunk], 'hello', {
      agentMode,
      ownerName: 'Navneet',
      isAdminCaller: true,
      availableTools: []
    });
    assert.equal(systemPrompt.includes('zebra refund'), false);
    assert.equal(systemPrompt.includes('source="knowledge_base"'), false);
    assert.match(systemPrompt, /Personal AI Assistant/i);
    assert.equal(userMessage, 'hello');
  }
});

test('shared vector primitives still work for personal fact memory', () => {
  const tokens = vectorSearch.tokenize('The zebra refund policy and the zebra guarantee');
  assert.ok(tokens.includes('zebra'));
  assert.equal(tokens.includes('the'), false);
  const a = vectorSearch.buildTfVector(['zebra', 'refund', 'zebra']);
  const b = vectorSearch.buildTfVector(['zebra', 'refund']);
  assert.ok(vectorSearch.cosineSimilarity(a, b) > 0.9);
  assert.equal(vectorSearch.cosineSimilarity(a, vectorSearch.buildTfVector(['unrelated'])), 0);
  assert.ok(Math.abs(vectorSearch.denseCosineSimilarity([1, 0], [1, 0]) - 1) < 1e-9);
});
