import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { SYSTEM_TOOLS, loadAvailableSystemTools, isSystemToolEnabled } from '../worker/system-tools/index.mjs';
import { memoryTool } from '../worker/system-tools/memory.mjs';
import { sendWhatsappTool } from '../worker/system-tools/send-whatsapp.mjs';
import { contactsTool } from '../worker/system-tools/contacts.mjs';
import { searchContacts } from '../worker/contacts.mjs';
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

  // Multiple matches -> ambiguous candidates returned, clarification staged, no send_whatsapp draft staged
  contactMode = 'ambiguous';
  const ambRes = await UniversalToolsRegistry.executeTool(
    'send_whatsapp',
    { recipient_name: 'Rahul', message: 'Hello' },
    [sendWhatsappTool],
    { userId: 10, db: mockDb, callerRole: 'admin', agentMode: 'personal', conversationId: 1 }
  );
  assert.equal(ambRes.ambiguous, true);
  assert.equal(ambRes.skip_followup_llm, true);
  assert.equal(ambRes.candidates.length, 2);
  assert.equal(
    Array.from(pendingRows.values()).some((r) => r.tool_slug === 'send_whatsapp'),
    false
  );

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
  assert.equal(confirmRes.queued, true);
  assert.equal(confirmRes.sent, undefined);
  assert.ok('queue_id' in confirmRes);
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
  assert.deepEqual(loaded1.map(t => t.tool_slug), ['memory', 'contacts', 'reminders']);

  // send_mail with connector ON AND toggle ON is loaded
  const loaded2 = await loadAvailableSystemTools({
    userId: 5,
    db: makeDb(JSON.stringify({ system_tools: { send_whatsapp: false, send_mail: true } }), true),
    agentMode: 'personal'
  });
  assert.deepEqual(loaded2.map(t => t.tool_slug), ['send_mail', 'memory', 'contacts', 'reminders']);

  // send_mail with connector ON but toggle OFF is NOT loaded
  const loaded3 = await loadAvailableSystemTools({
    userId: 5,
    db: makeDb(JSON.stringify({ system_tools: { send_mail: false } }), true),
    agentMode: 'personal'
  });
  assert.deepEqual(loaded3.map(t => t.tool_slug), ['memory', 'send_whatsapp', 'contacts', 'reminders']);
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

test('searchContacts ranks exact > prefix > substring > phone > notes and escapes LIKE wildcards', async () => {
  const capturedParams = [];
  const dataset = [
    { id: 1, user_id: 10, name: 'Bob', phone: '919800000001', normalized_phone: '+919800000001', opt_in: 1, notes: 'friend of rahul' },
    { id: 2, user_id: 10, name: 'Mr Rahul Sharma', phone: '919800000002', normalized_phone: '+919800000002', opt_in: 1, notes: '' },
    { id: 3, user_id: 10, name: 'Rahul Verma', phone: '919800000003', normalized_phone: '+919800000003', opt_in: 1, notes: '' },
    { id: 4, user_id: 10, name: 'Rahul', phone: '919800000004', normalized_phone: '+919800000004', opt_in: 1, notes: '' },
    { id: 5, user_id: 10, name: 'Zed', phone: '919876543210', normalized_phone: '+919876543210', opt_in: 1, notes: '' },
    { id: 6, user_id: 10, name: '100% Real', phone: '919800000006', normalized_phone: '+919800000006', opt_in: 1, notes: 'vip_tag' }
  ];
  const mockDb = {
    execute: async (sql, params) => {
      capturedParams.push({ sql, params });
      return [dataset];
    }
  };

  const ranked = await searchContacts(mockDb, 10, 'Rahul', 10);
  assert.deepEqual(ranked.map(c => c.id), [4, 3, 2, 1]);

  const phoneRanked = await searchContacts(mockDb, 10, '9876543210', 10);
  assert.deepEqual(phoneRanked.map(c => c.id), [5]);

  // LIKE wildcard escaping: % and _ must not match everything
  const pctRes = await searchContacts(mockDb, 10, '%', 10);
  assert.deepEqual(pctRes.map(c => c.id), [6]);
  assert.equal(capturedParams[2].params[1], '%\\%%');

  const underscoreRes = await searchContacts(mockDb, 10, '_', 10);
  assert.deepEqual(underscoreRes.map(c => c.id), [6]);
  assert.equal(capturedParams[3].params[1], '%\\_%');
});

test('send_whatsapp dedupes duplicate normalized_phone rows, warns on opt_in=0, and rejects deleted/changed contact at execute', async () => {
  let contactsStore = [
    { id: 11, user_id: 7, name: 'Priya', phone: '+919811112222', normalized_phone: '+919811112222', opt_in: 0, notes: '' },
    { id: 12, user_id: 7, name: 'Priya Work', phone: '919811112222', normalized_phone: '+919811112222', opt_in: 0, notes: '' }
  ];
  let stagedAction = null;
  let queued = 0;

  const mockDb = {
    execute: async (sql, params) => {
      if (sql.includes('FROM ai_agent_settings')) {
        return [[{ tools_config: null }]];
      }
      if (sql.includes('FROM contacts') && sql.includes('AND id = ?')) {
        const uid = params[0];
        const cid = params[1];
        return [contactsStore.filter(c => c.user_id === uid && c.id === cid)];
      }
      if (sql.includes('FROM contacts')) {
        const uid = params[0];
        return [contactsStore.filter(c => c.user_id === uid)];
      }
      if (sql.includes('INSERT INTO ai_pending_actions')) {
        stagedAction = {
          id: 501,
          action_code: params[2],
          tool_slug: params[3],
          tool_arguments: params[4],
          preview_summary: params[5],
          status: 'pending'
        };
        return [{ insertId: 501 }];
      }
      if (sql.includes('FROM ai_pending_actions')) {
        return [stagedAction ? [stagedAction] : []];
      }
      if (sql.includes('UPDATE ai_pending_actions')) {
        return [{ affectedRows: 1 }];
      }
      if (sql.includes('INSERT INTO message_queue')) {
        queued += 1;
        return [{ insertId: 1 }];
      }
      return [{ affectedRows: 1 }];
    }
  };

  // Dedupe: two rows with same normalized_phone resolve as ONE candidate, with opt_in=0 warning
  const stageRes = await UniversalToolsRegistry.executeTool(
    'send_whatsapp',
    { recipient_name: 'Priya', message: 'Hi Priya' },
    [sendWhatsappTool],
    { userId: 7, db: mockDb, callerRole: 'admin', agentMode: 'personal' }
  );
  assert.equal(stageRes.requires_confirmation, true);
  assert.match(stageRes.summary, /opted out/i);

  // Mutate phone after staging -> execute must reject
  contactsStore = [
    { id: 11, user_id: 7, name: 'Priya', phone: '+919999999999', normalized_phone: '+919999999999', opt_in: 0, notes: '' },
    { id: 12, user_id: 7, name: 'Priya Work', phone: '+919999999999', normalized_phone: '+919999999999', opt_in: 0, notes: '' }
  ];
  const changedRes = await UniversalToolsRegistry.executeTool(
    'confirm_pending_action',
    { action_code: stageRes.action_code },
    [sendWhatsappTool],
    { userId: 7, db: mockDb, callerRole: 'admin', agentMode: 'personal' }
  );
  assert.match(changedRes.error, /changed after staging/i);
  assert.equal(queued, 0);

  // Delete contact after staging -> execute must reject
  contactsStore = [];
  const deletedRes = await UniversalToolsRegistry.executeTool(
    'confirm_pending_action',
    { action_code: stageRes.action_code },
    [sendWhatsappTool],
    { userId: 7, db: mockDb, callerRole: 'admin', agentMode: 'personal' }
  );
  assert.match(deletedRes.error, /deleted|no longer exists/i);
  assert.equal(queued, 0);
});

test('contacts tool: search/list mask phones, get returns full phone, ACL/mode/toggle & cross-user isolation enforced', async () => {
  const allContacts = [
    { id: 1, user_id: 7, name: 'Alice', phone: '+919811111111', normalized_phone: '+919811111111', opt_in: 1, notes: 'vip' },
    { id: 2, user_id: 8, name: 'Bob UserB', phone: '+919822222222', normalized_phone: '+919822222222', opt_in: 1, notes: 'other tenant' }
  ];
  let contactsEnabled = true;

  const mockDb = {
    execute: async (sql, params) => {
      if (sql.includes('FROM ai_agent_settings')) {
        return [[{ tools_config: JSON.stringify({ system_tools: { contacts: contactsEnabled } }) }]];
      }
      if (sql.includes('COUNT(*) AS total')) {
        const uid = params[0];
        const mine = allContacts.filter(c => c.user_id === uid);
        return [[{ total: mine.length, opted_in: mine.filter(c => c.opt_in === 1).length }]];
      }
      if (sql.includes('FROM contacts') && sql.includes('AND id = ?')) {
        const uid = params[0];
        const cid = params[1];
        return [allContacts.filter(c => c.user_id === uid && c.id === cid)];
      }
      if (sql.includes('FROM contacts')) {
        const uid = params[0];
        return [allContacts.filter(c => c.user_id === uid)];
      }
      return [[]];
    }
  };

  // List masks phone
  const listRes = await UniversalToolsRegistry.executeTool('contacts', { action: 'list', limit: 10 }, [contactsTool], {
    userId: 7, db: mockDb, callerRole: 'admin', agentMode: 'personal'
  });
  assert.equal(listRes.ok, true);
  assert.equal(listRes.contacts.length, 1);
  assert.equal(listRes.contacts[0].phone, undefined);
  assert.match(listRes.contacts[0].phone_masked, /\*/);

  // Search masks phone & isolates user 7 from user 8
  const searchRes = await UniversalToolsRegistry.executeTool('contacts', { action: 'search', query: 'Bob' }, [contactsTool], {
    userId: 7, db: mockDb, callerRole: 'admin', agentMode: 'personal'
  });
  assert.equal(searchRes.ok, true);
  assert.equal(searchRes.count, 0);

  // Get returns full phone for own contact, denies/misses other user's contact
  const getOwn = await UniversalToolsRegistry.executeTool('contacts', { action: 'get', contact_id: 1 }, [contactsTool], {
    userId: 7, db: mockDb, callerRole: 'admin', agentMode: 'personal'
  });
  assert.equal(getOwn.ok, true);
  assert.equal(getOwn.contact.phone, '+919811111111');

  const getOther = await UniversalToolsRegistry.executeTool('contacts', { action: 'get', contact_id: 2 }, [contactsTool], {
    userId: 7, db: mockDb, callerRole: 'admin', agentMode: 'personal'
  });
  assert.equal(getOther.ok, false);

  // Count
  const countRes = await UniversalToolsRegistry.executeTool('contacts', { action: 'count' }, [contactsTool], {
    userId: 7, db: mockDb, callerRole: 'admin', agentMode: 'personal'
  });
  assert.equal(countRes.total, 1);

  // Guest & support-mode callers denied
  const guestRes = await UniversalToolsRegistry.executeTool('contacts', { action: 'count' }, [contactsTool], {
    userId: 7, db: mockDb, callerRole: 'guest', agentMode: 'personal'
  });
  assert.equal(guestRes.denied, true);

  const supportRes = await UniversalToolsRegistry.executeTool('contacts', { action: 'count' }, [contactsTool], {
    userId: 7, db: mockDb, callerRole: 'admin', agentMode: 'support'
  });
  assert.equal(supportRes.denied, true);

  // Toggle OFF blocks load and execute
  contactsEnabled = false;
  const loadedWhenOff = await loadAvailableSystemTools({ userId: 7, db: mockDb, agentMode: 'personal' });
  assert.equal(loadedWhenOff.some(t => t.tool_slug === 'contacts'), false);

  const execWhenOff = await UniversalToolsRegistry.executeTool('contacts', { action: 'count' }, [contactsTool], {
    userId: 7, db: mockDb, callerRole: 'admin', agentMode: 'personal'
  });
  assert.equal(execWhenOff.denied, true);
  assert.equal(execWhenOff.disabled, true);
});

test('send_whatsapp resolves saved contact name when explicit phone is passed and cancels prior pending draft', async () => {
  const cancelledQueries = [];
  const mockDb = {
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
      if (sql.includes("SET status = 'cancelled'")) {
        cancelledQueries.push({ sql, params });
        return [{ affectedRows: 1 }];
      }
      if (sql.includes('INSERT INTO ai_pending_actions')) {
        return [{ insertId: 202 }];
      }
      return [{ affectedRows: 1 }];
    }
  };

  const stageRes = await UniversalToolsRegistry.executeTool(
    'send_whatsapp',
    { phone: '918252426177', message: 'See you tomorrow' },
    [sendWhatsappTool],
    { userId: 1, db: mockDb, callerRole: 'admin', agentMode: 'personal', conversationId: 9 }
  );

  assert.equal(stageRes.staged, true);
  assert.equal(stageRes.draft.recipient_name, 'Anshu 01');
  assert.equal(stageRes.draft.phone_masked, '91******6177');
  assert.equal(cancelledQueries.length, 1);
  assert.equal(cancelledQueries[0].params[2], 'send_whatsapp');
});

test('send_whatsapp normalizes 10-digit explicit phone with default country code and loadUserTools filters support mode uniformly', async () => {
  const prevCountry = process.env.DEFAULT_COUNTRY_CODE;
  process.env.DEFAULT_COUNTRY_CODE = 'in';
  try {
    const mockDb = {
      execute: async (sql) => {
        if (sql.includes('FROM ai_agent_settings')) return [[{ tools_config: null }]];
        if (sql.includes('FROM contacts')) return [[]];
        if (sql.includes('INSERT INTO ai_pending_actions')) return [{ insertId: 303 }];
        if (sql.includes('FROM ai_custom_tools')) return [[]];
        if (sql.includes('FROM user_smtp_credentials')) return [[{ cnt: 0 }]];
        return [{ affectedRows: 1 }];
      }
    };

    const stageRes = await UniversalToolsRegistry.executeTool(
      'send_whatsapp',
      { phone: '9876543210', message: 'Normalized test' },
      [sendWhatsappTool],
      { userId: 1, db: mockDb, callerRole: 'admin', agentMode: 'personal', conversationId: 9 }
    );
    assert.equal(stageRes.staged, true);
    assert.equal(stageRes.draft.phone_masked, '91******3210');

    // Support mode loads system tools and filters out personal tools uniformly via isToolAllowedForMode
    const supportTools = await UniversalToolsRegistry.loadUserTools(1, mockDb, 'support');
    assert.deepEqual(supportTools, []);
  } finally {
    if (prevCountry === undefined) delete process.env.DEFAULT_COUNTRY_CODE;
    else process.env.DEFAULT_COUNTRY_CODE = prevCountry;
  }
});
