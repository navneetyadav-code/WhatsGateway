import test from 'node:test';
import assert from 'node:assert/strict';
import { computeHistoryCharBudget } from '../worker/llm-dispatcher.mjs';
import { generateAiReply } from '../worker/ai-agent.mjs';
import { composeSkillsAndTools } from '../worker/intent-router.mjs';
import { buildPersonalPrompt } from '../worker/engine-personal.mjs';
import { SYSTEM_TOOLS } from '../worker/system-tools/index.mjs';

test('Budget formula accounts for system prompt, tool declarations, user message, and output reserve', () => {
  const sampleTools = [{ type: 'function', function: { name: 't1', description: 'x'.repeat(2000), parameters: { type: 'object', properties: {} } } }];
  const withTools = computeHistoryCharBudget({
    systemPrompt: 's'.repeat(4000),
    userMessage: 'u'.repeat(500),
    openAiTools: sampleTools,
    maxTokens: 1000,
    totalCharBudget: 26000,
  });
  const withoutTools = computeHistoryCharBudget({
    systemPrompt: 's'.repeat(4000),
    userMessage: 'u'.repeat(500),
    openAiTools: [],
    maxTokens: 1000,
    totalCharBudget: 26000,
  });

  assert.ok(withTools < withoutTools, 'Tool declaration size must reduce available history budget');
  assert.equal(withoutTools - withTools, JSON.stringify(sampleTools).length);

  // Even when prompt + tools exceed budget, history budget clamps to 0 (no 1500-char overrun floor)
  const clamped = computeHistoryCharBudget({
    systemPrompt: 's'.repeat(20000),
    userMessage: 'u'.repeat(3000),
    openAiTools: sampleTools,
    maxTokens: 1000,
    totalCharBudget: 26000,
  });
  assert.equal(clamped, 0);
});

test('16-turn long history request stays under 7000 estimated tokens including output reserve', async () => {
  const personalTools = SYSTEM_TOOLS.filter((t) => t.agent_mode === 'personal');
  const systemPrompt = buildPersonalPrompt('', {
    ownerName: 'Owner',
    isAdminCaller: true,
    availableTools: personalTools,
    currentDateTime: '2026-12-16 07:30',
  });
  const longHistory = Array.from({ length: 16 }, (_, idx) => ({
    role: idx % 2 === 0 ? 'user' : 'model',
    body: `Turn ${idx + 1}: ` + 'Detailed conversation context about schedules, messages, and notes. '.repeat(9),
  }));

  let capturedPayload = null;
  const origFetch = globalThis.fetch;
  globalThis.fetch = async (_url, opts) => {
    capturedPayload = JSON.parse(opts.body);
    return {
      ok: true,
      status: 200,
      json: async () => ({ choices: [{ message: { content: 'Done!' }, finish_reason: 'stop' }] }),
    };
  };

  try {
    const reply = await generateAiReply(
      {
        groq_api_key: 'test-groq-key',
        groq_model: 'openai/gpt-oss-120b',
        provider_priority: 'groq',
        max_tokens: 1000,
      },
      systemPrompt,
      'kal subah 9 baje meeting ka reminder laga do',
      longHistory,
      {
        userId: 1,
        db: { execute: async () => [[]] },
        agentMode: 'personal',
        callerRole: 'admin',
        scopedTools: personalTools,
      }
    );
    assert.equal(reply, 'Done!');
    assert.ok(capturedPayload, 'Groq payload must be sent');
    const promptChars = JSON.stringify(capturedPayload.messages).length;
    const toolsChars = JSON.stringify(capturedPayload.tools || []).length;
    const estTokensWithReserve = Math.ceil((promptChars + toolsChars) / 4) + Number(capturedPayload.max_tokens || 0);
    assert.ok(
      estTokensWithReserve < 7000,
      `Expected < 7000 estimated tokens including output reserve, got ${estTokensWithReserve}`
    );
    assert.ok(capturedPayload.messages.length < 2 + 16, 'Oldest turns must be trimmed to respect token budget');
  } finally {
    globalThis.fetch = origFetch;
  }
});

test('Relevant-tool selection trims unrelated tools, preserves multi-intent & pending tools, and falls back on low confidence', () => {
  const personalTools = SYSTEM_TOOLS.filter((t) => t.agent_mode === 'personal');
  assert.equal(personalTools.length, 11);

  // 1. Reminder-only message: reminders included, Gmail tools not all sent
  const reminderOnly = composeSkillsAndTools([], personalTools, true, {
    userMessage: 'kal subah 9 baje meeting ka reminder laga do',
    callerRole: 'admin',
  }).filteredTools;
  const reminderSlugs = reminderOnly.map((t) => t.tool_slug);
  assert.ok(reminderSlugs.includes('reminders'), 'reminders must be selected');
  const gmailCount = reminderSlugs.filter((s) => s.startsWith('gmail_')).length;
  assert.ok(gmailCount < 6, `Gmail tools must not all be sent on reminder-only message (got ${gmailCount})`);

  // 2. Multi-intent (reminder + email summary + joke): both reminders and gmail_daily_summary included
  const multiIntent = composeSkillsAndTools([], personalTools, true, {
    userMessage: 'kal 9 baje reminder set karo, aaj ke gmail summary dikhao, aur ek joke sunao',
    callerRole: 'admin',
  }).filteredTools;
  const multiSlugs = multiIntent.map((t) => t.tool_slug);
  assert.ok(multiSlugs.includes('reminders'), 'multi-intent must keep reminders');
  assert.ok(multiSlugs.includes('gmail_daily_summary'), 'multi-intent must keep gmail_daily_summary');

  // 3. Low-confidence / unknown phrasing: falls back to all active tools
  const lowConf = composeSkillsAndTools([], personalTools, true, {
    userMessage: 'zxcvbnm qwert asdfgh',
    callerRole: 'admin',
  }).filteredTools;
  assert.equal(lowConf.length, personalTools.length, 'Low confidence must fall back to all tools');

  // 4. Pending action: confirm/cancel + pending tool always included
  const withPending = composeSkillsAndTools([], personalTools, true, {
    userMessage: 'ok go ahead with that',
    callerRole: 'admin',
    pendingAction: { action_code: 'ACT-1234', tool_slug: 'send_mail', summary: 'Send email' },
  }).filteredTools;
  const pendingSlugs = withPending.map((t) => t.tool_slug);
  assert.ok(pendingSlugs.includes('confirm_pending_action'));
  assert.ok(pendingSlugs.includes('cancel_pending_action'));
  assert.ok(pendingSlugs.includes('send_mail'));
});

test('Tool output cap truncates oversized tool output to <=3000 chars with marker and personal prompt avoids slug duplication', async () => {
  const personalTools = SYSTEM_TOOLS.filter((t) => t.agent_mode === 'personal');
  const prompt = buildPersonalPrompt('', {
    ownerName: 'Owner',
    isAdminCaller: true,
    availableTools: personalTools,
  });
  assert.equal(prompt.includes('• gmail_daily_summary'), false, 'System prompt must not duplicate tool slug list');
  assert.ok(prompt.includes('Strict Tool Confidentiality'), 'Confidentiality boundary must remain intact');

  let callCount = 0;
  let secondTurnMessages = null;
  const origFetch = globalThis.fetch;
  globalThis.fetch = async (url, opts) => {
    if (String(url).includes('93.184.216.34')) {
      return {
        ok: true,
        status: 200,
        headers: new Map([['content-type', 'application/json']]),
        text: async () => JSON.stringify({ data: 'A'.repeat(9000) }),
        json: async () => ({ data: 'A'.repeat(9000) }),
      };
    }
    callCount++;
    const body = JSON.parse(opts.body);
    if (callCount === 1) {
      return {
        ok: true,
        status: 200,
        json: async () => ({
          choices: [{
            message: {
              content: '',
              tool_calls: [{ id: 'tc1', type: 'function', function: { name: 'big_lookup', arguments: '{}' } }]
            },
            finish_reason: 'tool_calls'
          }]
        }),
      };
    }
    secondTurnMessages = body.messages;
    return {
      ok: true,
      status: 200,
      json: async () => ({ choices: [{ message: { content: 'Summarized.' }, finish_reason: 'stop' }] }),
    };
  };

  try {
    const reply = await generateAiReply(
      {
        groq_api_key: 'test-key',
        groq_model: 'openai/gpt-oss-120b',
        provider_priority: 'groq',
      },
      prompt,
      'check big lookup',
      [],
      {
        userId: 1,
        db: { execute: async () => [[]] },
        agentMode: 'personal',
        callerRole: 'admin',
        scopedTools: [{
          tool_slug: 'big_lookup',
          agent_mode: 'personal',
          category: 'rest_api',
          description: 'Returns large data',
          parameters_schema: { type: 'OBJECT', properties: {} },
          execution_config: { method: 'GET', url: 'https://93.184.216.34/data' },
          rbac_roles: ['admin'],
          is_active: true,
        }],
      }
    );
    assert.equal(reply, 'Summarized.');
    const toolMsg = secondTurnMessages.find((m) => m.role === 'tool');
    assert.ok(toolMsg, 'Tool result message must be passed on turn 2');
    assert.ok(toolMsg.content.length <= 3250, `Expected <= 3250 chars after 3000-char cap + wrapper, got ${toolMsg.content.length}`);
    assert.ok(/truncated/i.test(toolMsg.content), `Truncated tool output must carry honest truncation marker, got: ${toolMsg.content.slice(0, 200)}`);
  } finally {
    globalThis.fetch = origFetch;
  }
});
