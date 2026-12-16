import test from 'node:test';
import assert from 'node:assert/strict';
import { dispatchLlmCascade, needsCompletenessCheck, hasMultiIntentSignal } from '../worker/llm-dispatcher.mjs';
import { MessageDebouncer, resolveDebounceOptions } from '../worker/chat-debouncer.mjs';
import { loadInboundAiContext, shouldSkipQueuePacing } from '../worker/inbound-context.mjs';
import { BOT_SUPERIOR_PRIORITY, CAMPAIGN_NORMAL_PRIORITY } from '../worker/queue-priority.mjs';
import { sendWhatsappTool } from '../worker/system-tools/send-whatsapp.mjs';
import { sendMailTool } from '../worker/system-tools/send-mail.mjs';
import { contactsTool } from '../worker/system-tools/contacts.mjs';
import { SYSTEM_CONFIRM_TOOL } from '../worker/intent-router.mjs';

function makeToolMockDb() {
  return {
    execute: async (sql, params) => {
      if (sql.includes('FROM ai_agent_settings')) {
        return [[{ tools_config: null }]];
      }
      if (sql.includes('FROM contacts')) {
        return [[{
          id: 37,
          user_id: 1,
          name: 'Anshu 01',
          phone: '+918252426177',
          normalized_phone: '+918252426177',
          opt_in: 1,
          notes: ''
        }]];
      }
      if (sql.includes('INSERT INTO ai_pending_actions')) {
        return [{ insertId: 101 }];
      }
      if (sql.includes('COUNT(*) AS total')) {
        return [[{ total: 45, opted_in: 45 }]];
      }
      return [{ affectedRows: 1 }];
    }
  };
}

test('Staged confirmation skips 2nd LLM call and returns deterministic preview + confirm instruction', async () => {
  let llmCalls = 0;
  const mockFetch = async () => {
    llmCalls += 1;
    return {
      ok: true,
      status: 200,
      json: async () => ({
        candidates: [{
          content: {
            role: 'model',
            parts: [{
              functionCall: {
                name: 'send_whatsapp',
                args: { recipient_name: 'Anshu', message: 'I am waiting for him' }
              }
            }]
          }
        }]
      })
    };
  };

  const reply = await dispatchLlmCascade(
    { provider_priority: 'gemini', gemini_api_key: 'test-key-123', gemini_model: 'gemini-3.5-flash' },
    'System prompt',
    'Send message to Anshu that I am waiting for him',
    [],
    {
      userId: 1,
      db: makeToolMockDb(),
      callerRole: 'admin',
      agentMode: 'personal',
      conversationId: 9,
      scopedTools: [sendWhatsappTool],
      fetchImpl: mockFetch
    }
  );

  assert.equal(llmCalls, 1, 'Expected exactly 1 LLM call for staged confirmation');
  assert.match(reply, /WhatsApp Draft/);
  assert.doesNotMatch(reply, /ACT-[A-F0-9]{6}/);
  assert.match(reply, /Anshu 01/);
  assert.match(reply, /I am waiting for him/);
  assert.match(reply, /Yes|Send|Confirm/i);
});

test('Non-staged tool result (contacts count) still performs follow-up LLM turn', async () => {
  let llmCalls = 0;
  const mockFetch = async () => {
    llmCalls += 1;
    if (llmCalls === 1) {
      return {
        ok: true,
        status: 200,
        json: async () => ({
          choices: [{
            message: {
              role: 'assistant',
              tool_calls: [{
                id: 'call_1',
                type: 'function',
                function: { name: 'contacts', arguments: JSON.stringify({ action: 'count' }) }
              }]
            }
          }]
        })
      };
    }
    return {
      ok: true,
      status: 200,
      json: async () => ({
        choices: [{
          message: {
            role: 'assistant',
            content: 'You have 45 saved contacts.'
          }
        }]
      })
    };
  };

  const reply = await dispatchLlmCascade(
    { provider_priority: 'groq', groq_api_key: 'gsk_test_123', groq_model: 'openai/gpt-oss-120b' },
    'System prompt',
    'How many contacts do I have?',
    [],
    {
      userId: 1,
      db: makeToolMockDb(),
      callerRole: 'admin',
      agentMode: 'personal',
      conversationId: 9,
      scopedTools: [contactsTool],
      fetchImpl: mockFetch
    }
  );

  assert.equal(llmCalls, 2, 'Expected 2 LLM calls for non-staged read tool');
  assert.equal(reply, 'You have 45 saved contacts.');
});

test('send_mail staged confirmation skips follow-up LLM turn like send_whatsapp', async () => {
  let llmCalls = 0;
  const mockFetch = async () => {
    llmCalls += 1;
    if (llmCalls === 1) {
      return {
        ok: true,
        status: 200,
        json: async () => ({
          choices: [{
            message: {
              role: 'assistant',
              tool_calls: [{
                id: 'call_mail_1',
                type: 'function',
                function: {
                  name: 'send_mail',
                  arguments: JSON.stringify({ to: 'user@example.com', subject: 'Hello', body: 'Test email' })
                }
              }]
            }
          }]
        })
      };
    }
    return {
      ok: true,
      status: 200,
      json: async () => ({
        choices: [{
          message: {
            role: 'assistant',
            content: 'Here is your email draft to user@example.com. Should I send it?'
          }
        }]
      })
    };
  };

  const reply = await dispatchLlmCascade(
    { provider_priority: 'groq', groq_api_key: 'gsk_test_123', groq_model: 'openai/gpt-oss-120b' },
    'System prompt',
    'Send an email to user@example.com',
    [],
    {
      userId: 1,
      db: makeToolMockDb(),
      callerRole: 'admin',
      agentMode: 'personal',
      conversationId: 9,
      scopedTools: [sendMailTool],
      fetchImpl: mockFetch
    }
  );

  assert.equal(llmCalls, 1, 'Expected 1 LLM call: deterministic email draft reply, no 2nd turn to time out');
  assert.match(reply, /email draft/i);
});

test('Owner fast-path debounce flushes faster than guest batching while preserving multi-line guest batching', async () => {
  const ownerOpts = resolveDebounceOptions({ isPersonalMode: true, isAdminCaller: true }, { OWNER_DEBOUNCE_MS: '60', OWNER_MAX_WAIT_MS: '120' });
  const guestOpts = resolveDebounceOptions({ isPersonalMode: false, isAdminCaller: false }, { INBOUND_DEBOUNCE_MS: '180', INBOUND_MAX_WAIT_MS: '500' });
  assert.equal(ownerOpts.debounceMs, 60);
  assert.equal(guestOpts.debounceMs, 180);

  const defaultOwner = resolveDebounceOptions({ isPersonalMode: true, isAdminCaller: true }, {});
  const defaultGuest = resolveDebounceOptions({ isPersonalMode: true, isAdminCaller: false }, {});
  assert.equal(defaultOwner.debounceMs, 800);
  assert.equal(defaultGuest.debounceMs, 2500);
  assert.equal(defaultGuest.maxWaitMs, 6000);

  const debouncer = new MessageDebouncer({ debounceMs: 180, maxWaitMs: 500 });
  const flushed = [];

  await new Promise((resolve) => {
    const startOwner = Date.now();
    debouncer.enqueue(1, 'owner@s.whatsapp.net', { text: 'Check mail' }, ({ consolidatedText }) => {
      flushed.push({ who: 'owner', ms: Date.now() - startOwner, text: consolidatedText });
    }, ownerOpts);

    const startGuest = Date.now();
    debouncer.enqueue(1, 'guest@s.whatsapp.net', { text: 'Hello' }, ({ consolidatedText }) => {
      flushed.push({ who: 'guest', ms: Date.now() - startGuest, text: consolidatedText });
      resolve();
    }, guestOpts);
    setTimeout(() => {
      debouncer.enqueue(1, 'guest@s.whatsapp.net', { text: 'Need help' }, () => {}, guestOpts);
    }, 30);
  });

  const ownerRes = flushed.find(f => f.who === 'owner');
  const guestRes = flushed.find(f => f.who === 'guest');
  assert.ok(ownerRes && guestRes);
  assert.ok(ownerRes.ms < guestRes.ms, `Expected owner (${ownerRes.ms}ms) < guest (${guestRes.ms}ms)`);
  assert.equal(guestRes.text, 'Hello\nNeed help');
});

test('loadInboundAiContext runs independent reads in parallel and fails when a dependency rejects', async () => {
  const mockDb = {
    execute: async (sql) => {
      if (sql.includes('FROM ai_pending_actions')) {
        return [[{ id: 1, action_code: 'ACT-123456', tool_slug: 'send_whatsapp', status: 'pending' }]];
      }
      return [[]];
    }
  };

  const ctx = await loadInboundAiContext({
    db: mockDb,
    userId: 1,
    conversationId: 9,
    senderPhone: '919507286092',
    consolidatedText: 'hi',
    isPersonalMode: true,
    isAdminCaller: true,
    loadUserTools: async () => [{ tool_slug: 'contacts' }],
    retrieveRelevantKnowledge: async () => [],
    loadUserFacts: async () => ({ factsText: 'fact1' }),
    getRelevantTrainingExamples: async () => [{ input: 'a', output: 'b' }]
  });

  assert.equal(ctx.activeAgentMode, 'personal');
  assert.equal(ctx.pendingAction.action_code, 'ACT-123456');
  assert.equal(ctx.callerRole, 'admin');
  assert.equal(ctx.userFacts.factsText, 'fact1');
  assert.equal(ctx.allUserTools.length, 1);

  await assert.rejects(
    loadInboundAiContext({
      db: mockDb,
      userId: 1,
      conversationId: 9,
      senderPhone: '919507286092',
      consolidatedText: 'hi',
      isPersonalMode: true,
      isAdminCaller: true,
      loadUserTools: async () => { throw new Error('TiDB connection lost'); },
      retrieveRelevantKnowledge: async () => [],
      loadUserFacts: async () => ({ factsText: '' }),
      getRelevantTrainingExamples: async () => []
    }),
    /TiDB connection lost/
  );
});

test('shouldSkipQueuePacing allows only verified Personal-mode owner replies and blocks API/campaign/support/forged priority', async () => {
  const isAdminPhoneMatch = (configured, incoming) => {
    const a = String(configured || '').replace(/\D/g, '').slice(-10);
    const b = String(incoming || '').replace(/\D/g, '').slice(-10);
    return Boolean(a && b && a === b);
  };

  let dbMode = 'personal';
  const mockDb = {
    execute: async () => [[{
      agent_mode: dbMode,
      tools_config: JSON.stringify({ admin_phones: ['+919507286092'] })
    }]]
  };

  // 1. Verified owner in Personal mode -> skips pacing
  const ownerOk = await shouldSkipQueuePacing(
    mockDb,
    { user_id: 1, priority: 10, api_key_id: null },
    { source: 'ai_assistant' },
    '919507286092',
    isAdminPhoneMatch
  );
  assert.equal(ownerOk, true);

  // 2. API key send with caller-supplied priority 10 -> still paced
  const apiSend = await shouldSkipQueuePacing(
    mockDb,
    { user_id: 1, priority: 10, api_key_id: 42 },
    { source: 'ai_assistant' },
    '919507286092',
    isAdminPhoneMatch
  );
  assert.equal(apiSend, false);

  // 3. Campaign message with priority 10 -> still paced
  const campaignSend = await shouldSkipQueuePacing(
    mockDb,
    { user_id: 1, priority: 10, api_key_id: null },
    { source: 'ai_assistant', campaign_id: 77 },
    '919507286092',
    isAdminPhoneMatch
  );
  assert.equal(campaignSend, false);

  // 4. Non-owner recipient with forged priority 10 -> still paced
  const guestSend = await shouldSkipQueuePacing(
    mockDb,
    { user_id: 1, priority: 10, api_key_id: null },
    { source: 'ai_assistant' },
    '919999999999',
    isAdminPhoneMatch
  );
  assert.equal(guestSend, false);

  // 5. Support mode even for owner phone -> still paced
  dbMode = 'support';
  const supportSend = await shouldSkipQueuePacing(
    mockDb,
    { user_id: 1, priority: 10, api_key_id: null },
    { source: 'ai_assistant' },
    '919507286092',
    isAdminPhoneMatch
  );
  assert.equal(supportSend, false);

  // 6. Flaw 21 regression: BOT_SUPERIOR_PRIORITY (100) used by server.mjs must skip pacing,
  // while CAMPAIGN_NORMAL_PRIORITY (5) must remain paced.
  dbMode = 'personal';
  const superiorOwnerOk = await shouldSkipQueuePacing(
    mockDb,
    { user_id: 1, priority: BOT_SUPERIOR_PRIORITY, api_key_id: null },
    { source: 'ai_assistant' },
    '919507286092',
    isAdminPhoneMatch
  );
  assert.equal(superiorOwnerOk, true);

  const normalPrio = await shouldSkipQueuePacing(
    mockDb,
    { user_id: 1, priority: CAMPAIGN_NORMAL_PRIORITY, api_key_id: null },
    { source: 'ai_assistant' },
    '919507286092',
    isAdminPhoneMatch
  );
  assert.equal(normalPrio, false);
});

test('confirm_pending_action for send_whatsapp returns deterministic queued reply in 1 LLM call', async () => {
  let llmCalls = 0;
  let queuedCount = 0;
  const mockDb = {
    execute: async (sql) => {
      if (sql.includes('FROM ai_agent_settings')) return [[{ tools_config: null }]];
      if (sql.includes('FROM ai_pending_actions')) {
        return [[{
          id: 20,
          action_code: 'ACT-F947F4',
          tool_slug: 'send_whatsapp',
          tool_arguments: JSON.stringify({
            contact_id: 34,
            phone: '917856994916',
            recipient_name: 'Shivam',
            masked_phone: '91******4916',
            message: 'I will not be coming for the end term exam'
          }),
          status: 'pending'
        }]];
      }
      if (sql.includes('UPDATE ai_pending_actions')) return [{ affectedRows: 1 }];
      if (sql.includes('FROM contacts')) {
        return [[{ id: 34, user_id: 1, name: 'Shivam', phone: '+917856994916', normalized_phone: '+917856994916', opt_in: 1, notes: '' }]];
      }
      if (sql.includes('INSERT INTO message_queue')) {
        queuedCount += 1;
        return [{ insertId: 150260 }];
      }
      return [{ affectedRows: 1 }];
    }
  };

  const mockFetch = async () => {
    llmCalls += 1;
    return {
      ok: true,
      status: 200,
      json: async () => ({
        choices: [{
          message: {
            role: 'assistant',
            tool_calls: [{
              id: 'call_confirm_1',
              type: 'function',
              function: { name: 'confirm_pending_action', arguments: JSON.stringify({ action_code: 'ACT-F947F4' }) }
            }]
          }
        }]
      })
    };
  };

  const reply = await dispatchLlmCascade(
    { provider_priority: 'groq', groq_api_key: 'gsk_test_123', groq_model: 'openai/gpt-oss-120b' },
    'System prompt',
    'Yes send it',
    [],
    {
      userId: 1,
      db: mockDb,
      callerRole: 'admin',
      agentMode: 'personal',
      conversationId: 9,
      scopedTools: [SYSTEM_CONFIRM_TOOL, sendWhatsappTool],
      fetchImpl: mockFetch
    }
  );

  assert.equal(llmCalls, 1, 'Expected 1 LLM call on confirm_pending_action for send_whatsapp');
  assert.equal(queuedCount, 1);
  assert.match(reply, /WhatsApp Queued/);
  assert.match(reply, /Shivam/);
  assert.match(reply, /I will not be coming for the end term exam/);
});

test('dispatchLlmCascade returns deterministic tool result without cascading if provider fails on Turn 2 after mutating tool execution', async () => {
  let providerCalls = 0;
  let toolExecutions = 0;
  const mutatingTool = {
    tool_slug: 'send_mail',
    agent_mode: 'personal',
    category: 'system_tool',
    rbac_roles: ['admin'],
    requires_confirmation: false,
    parameters_schema: { type: 'OBJECT', properties: {} },
    execute: async () => {
      toolExecutions += 1;
      return { ok: true, sent: true };
    }
  };
  const mockDb = {
    execute: async (sql) => {
      if (sql.includes('FROM ai_agent_settings')) return [[{ tools_config: null }]];
      return [{ affectedRows: 1 }];
    }
  };

  const mockFetch = async () => {
    providerCalls += 1;
    if (providerCalls === 1) {
      return {
        ok: true,
        status: 200,
        json: async () => ({
          choices: [{
            message: {
              role: 'assistant',
              tool_calls: [{
                id: 'call_mail_mut_1',
                type: 'function',
                function: { name: 'send_mail', arguments: '{}' }
              }]
            }
          }]
        })
      };
    }
    throw new Error('Turn 2 upstream timeout');
  };

  const reply = await dispatchLlmCascade(
    {
      provider_priority: 'groq',
      groq_api_key: 'gsk_test_123',
      groq_model: 'openai/gpt-oss-120b',
      gemini_api_key: 'gem_backup_123',
      gemini_model: 'gemini-3.5-flash'
    },
    'System prompt',
    'Send that email',
    [],
    {
      userId: 1,
      db: mockDb,
      callerRole: 'admin',
      agentMode: 'personal',
      conversationId: 9,
      scopedTools: [mutatingTool],
      fetchImpl: mockFetch
    }
  );

  assert.equal(reply, '✅ Done.');
  assert.equal(providerCalls, 2, 'Should stop after Turn 2 on Groq without cascading to Gemini');
  assert.equal(toolExecutions, 1, 'Mutating tool must execute only once');
});

test('Flaw 1 regression: needsCompletenessCheck runs only on multi-intent signals, never on single-intent replies', () => {
  assert.equal(hasMultiIntentSignal('yes'), false);
  assert.equal(hasMultiIntentSignal('send whatsapp to Rahul saying hello'), false);
  assert.equal(hasMultiIntentSignal('check my emails and also remind me at 5pm'), true);
  assert.equal(hasMultiIntentSignal('1. check emails\n2. set reminder'), true);

  assert.equal(needsCompletenessCheck('Done!', ['completed'], false, 'yes'), false);
  assert.equal(needsCompletenessCheck('Done!', ['completed'], false, 'check my emails and also remind me at 5pm'), true);
  assert.equal(needsCompletenessCheck('Done!', ['completed'], true, 'check my emails and also remind me at 5pm'), false);
});

test('Flaws 3 & 7 regression: history deduplicates debounced user turns, enforces token budget, and prompt omits duplicate tool descriptions', async () => {
  const { ChatMemoryEngine } = await import('../worker/chat-memory.mjs');
  const { buildPersonalPrompt } = await import('../worker/engine-personal.mjs');

  // Flaw 7: debounced multi-line currentMessage strips matching trailing user turns
  const history = [
    { role: 'user', senderType: 'contact', body: 'earlier question' },
    { role: 'model', senderType: 'bot', body: 'earlier answer' },
    { role: 'user', senderType: 'contact', body: 'hi' },
    { role: 'user', senderType: 'contact', body: 'check mail' },
  ];
  const openAiMsgs = ChatMemoryEngine.buildOpenAiMessages('sys', history, 'hi\ncheck mail');
  assert.equal(openAiMsgs.length, 4); // system + earlier question + earlier answer + currentMessage
  assert.equal(openAiMsgs[3].content, 'hi\ncheck mail');

  // Flaw 3a: trimHistoryToBudget drops oldest turns first
  const bigHistory = Array.from({ length: 20 }, (_, i) => ({
    role: i % 2 === 0 ? 'user' : 'model',
    body: `Turn ${i}: ` + 'x'.repeat(200),
  }));
  const trimmed = ChatMemoryEngine.trimHistoryToBudget(bigHistory, 700);
  assert.ok(trimmed.length < 5 && trimmed.length >= 2);
  assert.ok(trimmed[trimmed.length - 1].body.startsWith('Turn 19:'));

  // Flaw 3b & Scope F: buildPersonalPrompt omits duplicate tool descriptions and slug list while keeping confidentiality
  const prompt = buildPersonalPrompt('', {
    agentMode: 'personal',
    isAdminCaller: true,
    availableTools: [{ tool_slug: 'gmail_read', display_name: 'Gmail Read', description: 'UNIQUE_LONG_DESCRIPTION_SHOULD_NOT_BE_DUPLICATED' }],
  });
  assert.ok(!prompt.includes('UNIQUE_LONG_DESCRIPTION_SHOULD_NOT_BE_DUPLICATED'));
  assert.ok(!prompt.includes('gmail_read'));
  assert.ok(prompt.includes('Strict Tool Confidentiality'));
});
