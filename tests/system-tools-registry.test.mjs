import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { SYSTEM_TOOLS, loadAvailableSystemTools, isSystemToolEnabled } from '../worker/system-tools/index.mjs';
import { memoryTool } from '../worker/system-tools/memory.mjs';
import { sendWhatsappTool } from '../worker/system-tools/send-whatsapp.mjs';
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

test('send_whatsapp resolves contact, rejects ambiguous/missing contacts, binds draft, and denies cross-mode/guest', async () => {
  const queries = [];
  const pendingRows = new Map();
  let contactMode = 'single';

  const mockDb = {
    execute: async (sql, params) => {
      queries.push({ sql, params });
      if (sql.includes('FROM contacts')) {
        if (contactMode === 'none') return [[]];
        if (contactMode === 'ambiguous') {
          return [[
            { id: 1, name: 'Rahul Sharma', phone: '919876543210', normalized_phone: '919876543210' },
            { id: 2, name: 'Rahul Verma', phone: '919988776655', normalized_phone: '919988776655' }
          ]];
        }
        return [[{ id: 1, name: 'Rahul Sharma', phone: '919876543210', normalized_phone: '919876543210' }]];
      }
      if (sql.includes('INSERT INTO ai_pending_actions')) {
        const [, convId, code, slug, argsJson, summary] = params;
        pendingRows.set(code, {
          id: 501,
          action_code: code,
          conversation_id: convId,
          tool_slug: slug,
          tool_arguments: argsJson,
          preview_summary: summary,
          status: 'pending'
        });
        return [{ insertId: 501, affectedRows: 1 }];
      }
      if (sql.includes('FROM ai_pending_actions')) {
        const row = pendingRows.get(params[1]);
        return [row ? [row] : []];
      }
      if (sql.includes("UPDATE ai_pending_actions SET status = 'confirmed'")) {
        return [{ affectedRows: 1 }];
      }
      return [{ affectedRows: 1 }];
    }
  };

  // Cross-mode denial (support)
  const supportRes = await UniversalToolsRegistry.executeTool(
    'send_whatsapp',
    { recipient_name: 'Rahul', message: 'Hi' },
    [sendWhatsappTool],
    { userId: 10, db: mockDb, callerRole: 'admin', agentMode: 'support' }
  );
  assert.equal(supportRes.denied, true);
  assert.match(supportRes.error, /Mode Isolation Denied/i);

  // Guest denial
  const guestRes = await UniversalToolsRegistry.executeTool(
    'send_whatsapp',
    { recipient_name: 'Rahul', message: 'Hi' },
    [sendWhatsappTool],
    { userId: 10, db: mockDb, callerRole: 'guest', agentMode: 'personal' }
  );
  assert.equal(guestRes.denied, true);
  assert.match(guestRes.error, /Access Denied/i);

  // 0 matches -> error asking for number, nothing staged
  contactMode = 'none';
  const noneRes = await UniversalToolsRegistry.executeTool(
    'send_whatsapp',
    { recipient_name: 'UnknownPerson', message: 'Hello' },
    [sendWhatsappTool],
    { userId: 10, db: mockDb, callerRole: 'admin', agentMode: 'personal', conversationId: 1 }
  );
  assert.match(noneRes.error, /provide their phone number/i);
  assert.equal(pendingRows.size, 0);

  // Multiple matches -> ambiguous candidates returned, never guesses, nothing staged
  contactMode = 'ambiguous';
  const ambRes = await UniversalToolsRegistry.executeTool(
    'send_whatsapp',
    { recipient_name: 'Rahul', message: 'Hello' },
    [sendWhatsappTool],
    { userId: 10, db: mockDb, callerRole: 'admin', agentMode: 'personal', conversationId: 1 }
  );
  assert.equal(ambRes.ambiguous, true);
  assert.equal(ambRes.candidates.length, 2);
  assert.equal(pendingRows.size, 0);

  // Single match -> stages draft with name + masked number + exact message, then confirm sends bound recipient+text
  contactMode = 'single';
  const stageRes = await UniversalToolsRegistry.executeTool(
    'send_whatsapp',
    { recipient_name: 'Rahul', message: 'Meeting at 5 PM' },
    [sendWhatsappTool],
    { userId: 10, db: mockDb, callerRole: 'admin', agentMode: 'personal', conversationId: 1 }
  );
  assert.equal(stageRes.staged, true);
  assert.equal(stageRes.requires_confirmation, true);
  assert.equal(stageRes.draft.recipient_name, 'Rahul Sharma');
  assert.equal(stageRes.draft.phone_masked, '91******3210');
  assert.equal(stageRes.draft.message, 'Meeting at 5 PM');

  // Non-admin cannot execute confirm_pending_action or cancel_pending_action
  const guestConfirm = await UniversalToolsRegistry.executeTool(
    'confirm_pending_action',
    { action_code: stageRes.action_code },
    [sendWhatsappTool],
    { userId: 10, db: mockDb, callerRole: 'guest', agentMode: 'personal' }
  );
  assert.equal(guestConfirm.denied, true);

  const guestCancel = await UniversalToolsRegistry.executeTool(
    'cancel_pending_action',
    { action_code: stageRes.action_code },
    [sendWhatsappTool],
    { userId: 10, db: mockDb, callerRole: 'customer', agentMode: 'personal' }
  );
  assert.equal(guestCancel.denied, true);

  // Admin confirmation dispatches exact bound phone + message
  const confirmRes = await UniversalToolsRegistry.executeTool(
    'confirm_pending_action',
    { action_code: stageRes.action_code },
    [sendWhatsappTool],
    { userId: 10, db: mockDb, callerRole: 'admin', agentMode: 'personal', conversationId: 1 }
  );
  assert.equal(confirmRes.ok, true);
  assert.equal(confirmRes.sent, true);
  const queueInsert = queries.find(q => q.sql.includes('INSERT INTO message_queue'));
  assert.ok(queueInsert);
  assert.equal(queueInsert.params[0], 10);
  assert.equal(queueInsert.params[1], '919876543210@s.whatsapp.net');
  assert.equal(queueInsert.params[3], 'Meeting at 5 PM');
});

test('loadUserTools with null agentMode does not expose personal tools', async () => {
  const mockDb = {
    execute: async (sql) => {
      if (sql.includes('COUNT(*) AS cnt')) return [[{ cnt: 1 }]];
      return [[
        {
          tool_slug: 'public_faq',
          agent_mode: 'support',
          display_name: 'FAQ',
          category: 'rest_api',
          description: 'Support FAQ',
          parameters_schema: '{}',
          execution_config: '{}',
          rbac_roles: '["guest","admin"]',
          is_active: 1
        },
        {
          tool_slug: 'private_note',
          agent_mode: 'personal',
          display_name: 'Private',
          category: 'rest_api',
          description: 'Personal only',
          parameters_schema: '{}',
          execution_config: '{}',
          rbac_roles: '["admin"]',
          is_active: 1
        }
      ]];
    }
  };

  const toolsNullMode = await UniversalToolsRegistry.loadUserTools(1, mockDb, null);
  const slugs = toolsNullMode.map(t => t.tool_slug);
  assert.deepEqual(slugs, ['public_faq']);
  assert.equal(slugs.includes('send_mail'), false);
  assert.equal(slugs.includes('memory'), false);
  assert.equal(slugs.includes('send_whatsapp'), false);
});

test('PHP tool isolation reserves system-tool slugs', () => {
  const proc = spawnSync(
    'php',
    ['-r', "require 'src/lib/ToolIsolation.php'; foreach (['send_mail', 'memory', 'send_whatsapp'] as $s) { if (!is_reserved_system_tool_slug($s) || is_tool_definition_allowed_for_mode('rest_api', [], $s, 'personal')) exit(1); } echo 'RESERVED_OK';"],
    { cwd: process.cwd(), encoding: 'utf8' }
  );
  assert.equal(proc.status, 0, proc.stderr || proc.stdout);
  assert.equal(proc.stdout.trim(), 'RESERVED_OK');
});

test('System-tool toggles: absent config = enabled, malformed JSON fails closed, unknown slugs ignored', () => {
  assert.equal(isSystemToolEnabled('send_whatsapp', null), true);
  assert.equal(isSystemToolEnabled('send_whatsapp', ''), true);
  assert.equal(isSystemToolEnabled('send_whatsapp', '{}'), true);
  assert.equal(isSystemToolEnabled('send_whatsapp', '{"admin_phones":["123"]}'), true);
  assert.equal(isSystemToolEnabled('send_whatsapp', '{"system_tools":{"memory":false}}'), true);
  assert.equal(isSystemToolEnabled('memory', '{"system_tools":{"memory":false}}'), false);

  // Unknown slugs ignored
  assert.equal(isSystemToolEnabled('unknown_tool', '{"system_tools":{"unknown_tool":true}}'), false);

  // Malformed JSON fails closed
  assert.equal(isSystemToolEnabled('send_whatsapp', '{bad_json'), false);
  assert.equal(isSystemToolEnabled('memory', '[]'), false);
  assert.equal(isSystemToolEnabled('send_mail', '{"system_tools":"invalid"}'), false);
});

test('loadAvailableSystemTools excludes disabled tools and requires both toggle + connector for send_mail', async () => {
  const makeDb = (toolsConfigRaw, hasConnector) => ({
    execute: async (sql) => {
      if (sql.includes('FROM ai_agent_settings')) {
        return [[{ tools_config: toolsConfigRaw }]];
      }
      if (sql.includes('FROM user_smtp_credentials')) {
        return [[{ cnt: hasConnector ? 1 : 0 }]];
      }
      return [[]];
    }
  });

  // Disabled send_whatsapp is not loaded; send_mail without connector is not loaded even when enabled
  const loaded1 = await loadAvailableSystemTools({
    userId: 5,
    db: makeDb(JSON.stringify({ system_tools: { send_whatsapp: false, send_mail: true } }), false),
    agentMode: 'personal'
  });
  assert.deepEqual(loaded1.map(t => t.tool_slug), ['memory']);

  // send_mail with connector ON AND toggle ON is loaded
  const loaded2 = await loadAvailableSystemTools({
    userId: 5,
    db: makeDb(JSON.stringify({ system_tools: { send_whatsapp: false, send_mail: true } }), true),
    agentMode: 'personal'
  });
  assert.deepEqual(loaded2.map(t => t.tool_slug), ['send_mail', 'memory']);

  // send_mail with connector ON but toggle OFF is NOT loaded
  const loaded3 = await loadAvailableSystemTools({
    userId: 5,
    db: makeDb(JSON.stringify({ system_tools: { send_mail: false } }), true),
    agentMode: 'personal'
  });
  assert.deepEqual(loaded3.map(t => t.tool_slug), ['memory', 'send_whatsapp']);
});

test('UniversalToolsRegistry.executeTool rejects disabled system tool even for staged pending action', async () => {
  let whatsappEnabled = true;
  let queuedCount = 0;
  const mockDb = {
    execute: async (sql) => {
      if (sql.includes('FROM ai_agent_settings')) {
        return [[{ tools_config: JSON.stringify({ system_tools: { send_whatsapp: whatsappEnabled } }) }]];
      }
      if (sql.includes('FROM ai_pending_actions')) {
        return [[{
          id: 99,
          action_code: 'ACT-TEST01',
          tool_slug: 'send_whatsapp',
          tool_arguments: JSON.stringify({ phone: '919876543210', recipient_name: 'Alice', message: 'Hello' }),
          status: 'pending'
        }]];
      }
      if (sql.includes('UPDATE ai_pending_actions')) {
        return [{ affectedRows: 1 }];
      }
      if (sql.includes('INSERT INTO message_queue')) {
        queuedCount += 1;
        return [{ insertId: 1 }];
      }
      return [{ affectedRows: 1 }];
    }
  };

  // User toggles send_whatsapp OFF after pending action was staged
  whatsappEnabled = false;
  const res = await UniversalToolsRegistry.executeTool(
    'confirm_pending_action',
    { action_code: 'ACT-TEST01' },
    [sendWhatsappTool],
    {
      userId: 7,
      db: mockDb,
      callerRole: 'admin',
      agentMode: 'personal'
    }
  );
  assert.equal(res.denied, true);
  assert.equal(res.disabled, true);
  assert.match(res.error, /disabled/i);
  assert.equal(queuedCount, 0);
});

test('PHP merge_system_tool_toggle_into_config preserves other keys and fails closed on malformed JSON', () => {
  const phpCode = `
    require 'src/lib/ToolIsolation.php';
    $existing = json_encode(['admin_phones' => ['919999999999'], 'voice_stt' => ['enabled' => true]]);
    $res = merge_system_tool_toggle_into_config($existing, 'send_whatsapp', false);
    if (!$res['ok']) exit(1);
    $cfg = $res['tools_config'];
    if (($cfg['admin_phones'][0] ?? '') !== '919999999999') exit(2);
    if (($cfg['voice_stt']['enabled'] ?? false) !== true) exit(3);
    if (($cfg['system_tools']['send_whatsapp'] ?? true) !== false) exit(4);
    if (!is_system_tool_enabled_in_config(null, 'send_whatsapp')) exit(5);
    if (is_system_tool_enabled_in_config('{malformed', 'send_whatsapp')) exit(6);
    $bad = merge_system_tool_toggle_into_config('{malformed', 'send_whatsapp', true);
    if ($bad['ok']) exit(7);
    $unk = merge_system_tool_toggle_into_config(null, 'not_a_tool', true);
    if ($unk['ok']) exit(8);
    echo 'MERGE_OK';
  `;
  const proc = spawnSync('php', ['-r', phpCode], { cwd: process.cwd(), encoding: 'utf8' });
  assert.equal(proc.status, 0, proc.stderr || proc.stdout);
  assert.equal(proc.stdout.trim(), 'MERGE_OK');
});
