import test from 'node:test';
import assert from 'node:assert/strict';
import {
  UniversalToolsRegistry,
  isBuiltinHandlerAllowedForMode,
  isToolAllowedForMode
} from '../worker/tools-engine.mjs';
import { composeSkillsAndTools } from '../worker/intent-router.mjs';

test('isBuiltinHandlerAllowedForMode and isToolAllowedForMode isolate support and personal tools', () => {
  assert.equal(isBuiltinHandlerAllowedForMode('escalate_to_human', 'personal'), false);
  assert.equal(isBuiltinHandlerAllowedForMode('escalate_to_human', 'support'), true);
  assert.equal(isBuiltinHandlerAllowedForMode('notify_owner', 'support'), false);
  assert.equal(isBuiltinHandlerAllowedForMode('notify_owner', 'personal'), true);

  const supportTool = { tool_slug: 'order_lookup', agent_mode: 'support', category: 'rest_api' };
  const personalTool = { tool_slug: 'my_calendar', agent_mode: 'personal', category: 'rest_api' };

  assert.equal(isToolAllowedForMode(supportTool, 'personal'), false);
  assert.equal(isToolAllowedForMode(supportTool, 'support'), true);
  assert.equal(isToolAllowedForMode(personalTool, 'support'), false);
  assert.equal(isToolAllowedForMode(personalTool, 'personal'), true);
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
  assert.deepEqual(loaded.map(t => t.tool_slug), ['my_calendar']);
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

  const supportInPersonal = await UniversalToolsRegistry.executeTool('order_lookup', {}, tools, {
    userId: 1,
    db: mockDb,
    callerRole: 'admin',
    agentMode: 'personal'
  });
  assert.equal(supportInPersonal.denied, true);
  assert.match(supportInPersonal.error, /Mode Isolation Denied/i);

  const personalInSupport = await UniversalToolsRegistry.executeTool('my_calendar', {}, tools, {
    userId: 1,
    db: mockDb,
    callerRole: 'admin',
    agentMode: 'support'
  });
  assert.equal(personalInSupport.denied, true);
  assert.match(personalInSupport.error, /Mode Isolation Denied/i);
});

test('composeSkillsAndTools isolates personal and support tools', () => {
  const allTools = [
    { tool_slug: 'my_calendar', agent_mode: 'personal', category: 'rest_api', is_active: 1 },
    { tool_slug: 'order_lookup', agent_mode: 'support', category: 'rest_api', is_active: 1 },
    { tool_slug: 'escalate_to_human', agent_mode: 'support', category: 'builtin', execution_config: { handler: 'escalate_to_human' }, is_active: 1 },
    { tool_slug: 'notify_owner', agent_mode: 'personal', category: 'builtin', execution_config: { handler: 'notify_owner' }, is_active: 1 }
  ];

  const personalRes = composeSkillsAndTools([], allTools, true, { agentMode: 'personal', callerRole: 'admin' });
  const personalSlugs = personalRes.filteredTools.map(t => t.tool_slug);
  assert.equal(personalSlugs.includes('my_calendar'), true);
  assert.equal(personalSlugs.includes('notify_owner'), true);
  assert.equal(personalSlugs.includes('order_lookup'), false);
  assert.equal(personalSlugs.includes('escalate_to_human'), false);

  const supportRes = composeSkillsAndTools([], allTools, false, { agentMode: 'support', callerRole: 'admin' });
  const supportSlugs = supportRes.filteredTools.map(t => t.tool_slug);
  assert.equal(supportSlugs.includes('order_lookup'), true);
  assert.equal(supportSlugs.includes('escalate_to_human'), true);
  assert.equal(supportSlugs.includes('my_calendar'), false);
  assert.equal(supportSlugs.includes('notify_owner'), false);
});
