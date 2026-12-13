import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { SYSTEM_TOOLS } from '../worker/system-tools/index.mjs';
import { memoryTool } from '../worker/system-tools/memory.mjs';
import { validateToolAcl } from '../worker/ai-security.mjs';
import { UniversalToolsRegistry } from '../worker/tools-engine.mjs';

test('System-tool registry completeness: every tool defines scope, rbac_roles, confirmation, schema, and execute()', () => {
  assert.ok(Array.isArray(SYSTEM_TOOLS) && SYSTEM_TOOLS.length >= 2);
  const slugs = new Set();

  for (const tool of SYSTEM_TOOLS) {
    assert.ok(typeof tool.tool_slug === 'string' && tool.tool_slug.length > 0, 'tool_slug required');
    assert.ok(!slugs.has(tool.tool_slug), `Duplicate tool_slug: ${tool.tool_slug}`);
    slugs.add(tool.tool_slug);

    assert.ok(['personal', 'support'].includes(tool.agent_mode), `${tool.tool_slug} must have valid agent_mode`);
    assert.ok(Array.isArray(tool.rbac_roles) && tool.rbac_roles.length > 0, `${tool.tool_slug} must have non-empty rbac_roles`);
    assert.ok(
      typeof tool.requires_confirmation === 'boolean' || typeof tool.requires_confirmation === 'function',
      `${tool.tool_slug} must define requires_confirmation`
    );
    assert.ok(tool.parameters_schema && typeof tool.parameters_schema === 'object', `${tool.tool_slug} must define parameters_schema`);
    assert.equal(typeof tool.execute, 'function', `${tool.tool_slug} must define execute(args, ctx)`);
  }
});

test('validateToolAcl has no hardcoded SYSTEM_OWNER_ONLY list and fails closed on missing roles or mode', () => {
  const src = fs.readFileSync(path.resolve('worker/ai-security.mjs'), 'utf8');
  assert.doesNotMatch(src, /SYSTEM_OWNER_ONLY/);

  assert.equal(validateToolAcl('anything', 'admin', null).allowed, false);
  assert.equal(validateToolAcl('anything', 'admin', { tool_slug: 'anything', rbac_roles: ['admin'] }).allowed, false);
  assert.equal(validateToolAcl('anything', 'admin', { tool_slug: 'anything', agent_mode: 'personal' }).allowed, false);
  assert.equal(validateToolAcl('anything', 'admin', { tool_slug: 'anything', agent_mode: 'personal', rbac_roles: [] }).allowed, false);
  assert.equal(validateToolAcl('anything', 'admin', { tool_slug: 'anything', agent_mode: 'personal', rbac_roles: ['admin'] }).allowed, true);
});

test('memory tool is Personal-only, admin-only, user_id-scoped, and requires confirmation only on delete', async () => {
  const queries = [];
  const mockDb = {
    execute: async (sql, params) => {
      queries.push({ sql, params });
      if (sql.includes('SELECT id, memory_type')) {
        return [[{ id: 1, memory_type: 'fact', memory_key: 'pan_location', memory_value: 'blue file', updated_at: '2026-12-13' }]];
      }
      return [{ affectedRows: 1 }];
    }
  };

  // Support mode denied
  const supportRes = await UniversalToolsRegistry.executeTool('memory', { action: 'search', query: 'pan' }, [memoryTool], {
    userId: 7,
    db: mockDb,
    callerRole: 'admin',
    agentMode: 'support'
  });
  assert.equal(supportRes.denied, true);
  assert.match(supportRes.error, /Mode Isolation Denied/i);

  // Guest caller denied even in Personal mode
  const guestRes = await UniversalToolsRegistry.executeTool('memory', { action: 'search', query: 'pan' }, [memoryTool], {
    userId: 7,
    db: mockDb,
    callerRole: 'guest',
    agentMode: 'personal'
  });
  assert.equal(guestRes.denied, true);
  assert.match(guestRes.error, /Access Denied/i);

  // Save executes immediately and scopes by userId
  const saveRes = await UniversalToolsRegistry.executeTool('memory', {
    action: 'save',
    key: 'pan_location',
    value: 'blue file'
  }, [memoryTool], {
    userId: 7,
    db: mockDb,
    callerRole: 'admin',
    agentMode: 'personal'
  });
  assert.equal(saveRes.success, true);
  const insertQuery = queries.find(q => q.sql.includes('INSERT INTO ai_user_memory'));
  assert.ok(insertQuery);
  assert.equal(insertQuery.params[0], 7);

  // Search executes immediately and scopes by userId
  const searchRes = await UniversalToolsRegistry.executeTool('memory', {
    action: 'search',
    query: 'blue file'
  }, [memoryTool], {
    userId: 7,
    db: mockDb,
    callerRole: 'admin',
    agentMode: 'personal'
  });
  assert.equal(searchRes.success, true);
  assert.equal(searchRes.facts[0].memory_key, 'pan_location');

  // Delete stages confirmation first
  const deleteStage = await UniversalToolsRegistry.executeTool('memory', {
    action: 'delete',
    key: 'pan_location'
  }, [memoryTool], {
    userId: 7,
    db: mockDb,
    callerRole: 'admin',
    agentMode: 'personal',
    conversationId: 99
  });
  assert.equal(deleteStage.staged, true);
  assert.equal(deleteStage.requires_confirmation, true);

  // Confirmed delete executes with user_id scoping
  const deleteExec = await UniversalToolsRegistry.executeTool('memory', {
    action: 'delete',
    key: 'pan_location'
  }, [memoryTool], {
    userId: 7,
    db: mockDb,
    callerRole: 'admin',
    agentMode: 'personal',
    skipConfirmation: true
  });
  assert.equal(deleteExec.success, true);
  assert.equal(deleteExec.deleted, true);
  const delQuery = queries.find(q => q.sql.includes('DELETE FROM ai_user_memory'));
  assert.ok(delQuery);
  assert.deepEqual(delQuery.params, [7, 'pan_location']);
});
