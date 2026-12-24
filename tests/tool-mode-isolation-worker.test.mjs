import test from 'node:test';
import assert from 'node:assert/strict';
import {
  UniversalToolsRegistry,
  isToolAllowedForMode,
  normalizeToolAgentMode
} from '../worker/tools-engine.mjs';
import { composeSkillsAndTools } from '../worker/intent-router.mjs';

test('isToolAllowedForMode: legacy support tools unreachable, personal tools personal-only', () => {
  const builtinTool = { tool_slug: 'web_search', agent_mode: 'personal', category: 'builtin' };
  assert.equal(isToolAllowedForMode(builtinTool, 'personal'), false);
  assert.equal(isToolAllowedForMode(builtinTool, 'support'), false);

  const supportTool = { tool_slug: 'order_lookup', agent_mode: 'support', category: 'rest_api' };
  const personalTool = { tool_slug: 'my_calendar', agent_mode: 'personal', category: 'rest_api' };

  // Support mode is removed: a legacy support-scoped tool is allowed in NO
  // context, and a legacy support context inherits no personal tools.
  for (const ctx of ['personal', 'support', 'api_only', 'unknown', null, undefined]) {
    assert.equal(isToolAllowedForMode(supportTool, ctx), false, `support tool must be denied in ${ctx}`);
  }
  assert.equal(isToolAllowedForMode(personalTool, 'support'), false);
  assert.equal(isToolAllowedForMode(personalTool, 'api_only'), false);
  assert.equal(isToolAllowedForMode(personalTool, null), false);
  assert.equal(isToolAllowedForMode(personalTool, 'personal'), true);

  assert.equal(normalizeToolAgentMode('personal'), 'personal');
  for (const mode of ['support', 'api_only', 'unknown', '', null, undefined]) {
    assert.notEqual(normalizeToolAgentMode(mode), 'support');
    assert.equal(normalizeToolAgentMode(mode), null);
  }
});

test('loadUserTools loads nothing for support/unknown/omitted contexts', async () => {
  const mockDb = { execute: async () => [[], {}] };
  for (const mode of ['support', 'api_only', 'unknown', null, undefined]) {
    assert.deepEqual(await UniversalToolsRegistry.loadUserTools(42, mockDb, mode), []);
  }
});

test('UniversalToolsRegistry.loadUserTools queries by agent_mode and filters mismatches', async () => {
  const captured = [];
  const mockDb = {
    execute: async (sql, params) => {
      captured.push({ sql, params });
      return [[
        {
          tool_slug: 'my_calendar',
          agent_mode: 'personal',
          display_name: 'My Calendar',
          category: 'rest_api',
          description: 'Personal',
          parameters_schema: '{}',
          execution_config: '{}',
          rbac_roles: '["admin"]',
          is_active: 1
        },
        {
          tool_slug: 'escalate_to_human',
          agent_mode: 'personal', // tampered row in DB
          display_name: 'Escalate',
          category: 'builtin',
          description: 'Support only',
          parameters_schema: '{}',
          execution_config: '{"handler":"escalate_to_human"}',
          rbac_roles: '["admin"]',
          is_active: 1
        }
      ]];
    }
  };

  const loaded = await UniversalToolsRegistry.loadUserTools(42, mockDb, 'personal');
  assert.match(captured[0].sql, /agent_mode = \?/);
  assert.deepEqual(captured[0].params, [42, 'personal']);
  assert.deepEqual(loaded.map(t => t.tool_slug), ['my_calendar', 'memory', 'send_whatsapp', 'contacts', 'reminders']);
});

test('UniversalToolsRegistry.executeTool blocks cross-mode execution', async () => {
  const mockDb = { execute: async () => [[], {}] };
  const tools = [
    {
      tool_slug: 'order_lookup',
      agent_mode: 'support',
      category: 'rest_api',
      execution_config: { method: 'GET', url: 'https://example.com' },
      rbac_roles: ['admin']
    },
    {
      tool_slug: 'my_calendar',
      agent_mode: 'personal',
      category: 'rest_api',
      execution_config: { method: 'GET', url: 'https://example.com' },
      rbac_roles: ['admin']
    }
  ];

  for (const agentMode of ['personal', 'support', 'api_only', null]) {
    const legacySupport = await UniversalToolsRegistry.executeTool('order_lookup', {}, tools, {
      userId: 1,
      db: mockDb,
      callerRole: 'admin',
      agentMode
    });
    assert.equal(legacySupport.denied, true, `legacy support tool must be denied in ${agentMode}`);
    assert.match(legacySupport.error, /Mode Isolation Denied/i);
  }

  const personalInSupport = await UniversalToolsRegistry.executeTool('my_calendar', {}, tools, {
    userId: 1,
    db: mockDb,
    callerRole: 'admin',
    agentMode: 'support'
  });
  assert.equal(personalInSupport.denied, true);
  assert.match(personalInSupport.error, /Mode Isolation Denied/i);
});

test('composeSkillsAndTools is personal-only and strips legacy support and built-in tools', () => {
  const allTools = [
    { tool_slug: 'my_calendar', agent_mode: 'personal', category: 'rest_api', is_active: 1 },
    { tool_slug: 'order_lookup', agent_mode: 'support', category: 'rest_api', is_active: 1 },
    { tool_slug: 'escalate_to_human', agent_mode: 'support', category: 'builtin', execution_config: { handler: 'escalate_to_human' }, is_active: 1 },
    { tool_slug: 'notify_owner', agent_mode: 'personal', category: 'builtin', execution_config: { handler: 'notify_owner' }, is_active: 1 }
  ];

  const personalRes = composeSkillsAndTools([], allTools, true, { agentMode: 'personal', callerRole: 'admin' });
  const personalSlugs = personalRes.filteredTools.map(t => t.tool_slug);
  assert.equal(personalSlugs.includes('my_calendar'), true);
  assert.equal(personalSlugs.includes('notify_owner'), false);
  assert.equal(personalSlugs.includes('order_lookup'), false);
  assert.equal(personalSlugs.includes('escalate_to_human'), false);

  // A stale support claim composes personal tools only; legacy support
  // tools are never composed again.
  const supportRes = composeSkillsAndTools([], allTools, false, { agentMode: 'support', callerRole: 'admin' });
  const supportSlugs = supportRes.filteredTools.map(t => t.tool_slug);
  assert.equal(supportSlugs.includes('order_lookup'), false);
  assert.equal(supportSlugs.includes('escalate_to_human'), false);
  assert.equal(supportSlugs.includes('notify_owner'), false);
});
