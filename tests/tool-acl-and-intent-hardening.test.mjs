import test from 'node:test';
import assert from 'node:assert/strict';
import { validateToolAcl } from '../worker/ai-security.mjs';
import {
  composeSkillsAndTools,
  SYSTEM_CONFIRM_TOOL,
  SYSTEM_CANCEL_TOOL
} from '../worker/intent-router.mjs';

test('validateToolAcl denies guests by default, including legacy name-based track_order with DELETE', () => {
  // No tool object -> denied for guest/customer
  assert.equal(validateToolAcl('track_order', 'guest').allowed, false);
  assert.equal(validateToolAcl('search_catalog', 'customer').allowed, false);

  // Mutating DELETE tool named track_order -> denied even if rbac_roles includes guest
  const mutatingTrackOrder = {
    tool_slug: 'track_order',
    agent_mode: 'personal',
    category: 'rest_api',
    execution_config: { method: 'DELETE' },
    rbac_roles: ['admin', 'guest']
  };
  assert.equal(validateToolAcl('track_order', 'guest', mutatingTrackOrder).allowed, false);

  // Read-only GET tool explicitly granting guest -> allowed
  const safeGetTool = {
    tool_slug: 'get_business_hours',
    agent_mode: 'personal',
    category: 'rest_api',
    execution_config: { method: 'GET' },
    rbac_roles: ['admin', 'guest']
  };
  assert.equal(validateToolAcl('get_business_hours', 'guest', safeGetTool).allowed, true);

  // Admin/owner always allowed for personal-scoped tools
  assert.equal(validateToolAcl('track_order', 'admin', mutatingTrackOrder).allowed, true);

  // Legacy support-scoped tools are unreachable for every caller (support removed)
  const legacySupportTool = { ...safeGetTool, agent_mode: 'support' };
  assert.equal(validateToolAcl('get_business_hours', 'guest', legacySupportTool).allowed, false);
  assert.equal(validateToolAcl('get_business_hours', 'customer', legacySupportTool).allowed, false);
  assert.equal(validateToolAcl('get_business_hours', 'admin', legacySupportTool).allowed, false);
});

test('system action tools are owner-only and not injected for non-admin callers', () => {
  assert.deepEqual(SYSTEM_CONFIRM_TOOL.rbac_roles, ['admin']);
  assert.deepEqual(SYSTEM_CANCEL_TOOL.rbac_roles, ['admin']);

  assert.equal(validateToolAcl('confirm_pending_action', 'guest', SYSTEM_CONFIRM_TOOL).allowed, false);
  assert.equal(validateToolAcl('cancel_pending_action', 'customer', SYSTEM_CANCEL_TOOL).allowed, false);

  const guestComposition = composeSkillsAndTools([], [], true, {
    callerRole: 'guest',
    pendingAction: { action_code: 'ACT-123456', preview_summary: 'Send email' }
  });
  assert.equal(guestComposition.filteredTools.some(t => t.tool_slug === 'confirm_pending_action'), false);
  assert.equal(guestComposition.filteredTools.some(t => t.tool_slug === 'cancel_pending_action'), false);
  assert.equal(guestComposition.skillDirectives.length, 0);

  const adminComposition = composeSkillsAndTools([], [], true, {
    callerRole: 'admin',
    pendingAction: { action_code: 'ACT-123456', preview_summary: 'Send email' }
  });
  assert.equal(adminComposition.filteredTools.some(t => t.tool_slug === 'confirm_pending_action'), true);
  assert.equal(adminComposition.filteredTools.some(t => t.tool_slug === 'cancel_pending_action'), true);
  assert.equal(adminComposition.skillDirectives.length, 1);
});
