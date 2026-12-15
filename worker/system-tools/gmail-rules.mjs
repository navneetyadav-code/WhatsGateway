import { hasActiveGoogleGmailConnector } from '../google-connector.mjs';
import {
  createEmailRule,
  deleteEmailRule,
  evaluateEmailRulesForUser,
  formatEmailRulesListText,
  getEmailRulesStatus,
  listEmailRules,
  normalizeRuleActionType,
  toggleEmailRule,
} from '../email-rules.mjs';

export const gmailRulesTool = {
  tool_slug: 'gmail_rules',
  agent_mode: 'personal',
  display_name: 'Gmail AI Rules',
  category: 'system_tool',
  description:
    'Creates, lists, toggles (on/off), deletes, evaluates, or checks status of plain-language Gmail automation rules (e.g. "GitHub notifications archive kar do", "X ke mail hamesha important mark karo"). Allowed actions: archive, label, mark_read, star, important, draft_reply (stages draft for confirmation), notify_owner. Never auto-sends or deletes emails. Creating or deleting a rule stages a draft for confirmation.',
  rbac_roles: ['admin'],
  requires_confirmation: (args) => {
    const act = String(args?.action || '').trim().toLowerCase();
    return act === 'create' || act === 'delete';
  },
  supersedes_pending_action: true,
  skip_followup_llm_on_stage: true,
  skip_followup_llm_on_confirm: true,
  confirmation_prompt: 'Please review this email rule. Reply "Yes" to confirm, or "Cancel" to discard.',
  semantic_keywords: 'gmail email rule rules archive label star important mark read notify draft auto',
  timeout_ms: 20000,
  max_retries: 0,
  parameters_schema: {
    type: 'OBJECT',
    required: ['action'],
    properties: {
      action: {
        type: 'STRING',
        description: 'Action: "create", "list", "toggle", "delete", "evaluate", or "status".'
      },
      name: {
        type: 'STRING',
        description: 'Short plain-language rule name (for create).'
      },
      condition_text: {
        type: 'STRING',
        description: 'Plain-language condition describing which incoming emails match (for create).'
      },
      include_patterns: {
        type: 'ARRAY',
        items: { type: 'STRING' },
        description: 'Optional sender/domain/subject patterns to include (e.g. ["github.com", "notifications@github.com"]).'
      },
      exclude_patterns: {
        type: 'ARRAY',
        items: { type: 'STRING' },
        description: 'Optional sender/domain/subject patterns to exclude.'
      },
      action_type: {
        type: 'STRING',
        description: 'Rule action: "archive", "label", "mark_read", "star", "important", "draft_reply", or "notify_owner".'
      },
      action_value: {
        type: 'STRING',
        description: 'Optional action parameter (e.g. label name for "label", or reply instructions for "draft_reply").'
      },
      rule_number: {
        type: 'INTEGER',
        description: '1-based rule number from list (for toggle or delete).'
      },
      rule_id: {
        type: 'INTEGER',
        description: 'Rule ID (for toggle or delete).'
      },
      is_active: {
        type: 'BOOLEAN',
        description: 'true to enable or false to pause (for toggle).'
      }
    }
  },
  async isAvailable(ctx = {}) {
    return hasActiveGoogleGmailConnector(ctx.db, ctx.userId);
  },
  async prepare(args = {}, ctx = {}) {
    const db = ctx.db;
    const userId = ctx.userId;
    if (!db || !userId) return { error: 'Database and user context are required.' };

    const action = String(args.action || '').trim().toLowerCase();
    if (action === 'create') {
      const name = String(args.name || '').trim();
      const conditionText = String(args.condition_text || '').trim();
      const normalizedAction = normalizeRuleActionType(args.action_type);
      if (!name || !conditionText) {
        return { error: 'Rule name and plain-language condition_text are required.' };
      }
      if (!normalizedAction) {
        return {
          error: 'Unsupported rule action. Allowed: archive, label, mark_read, star, important, draft_reply, notify_owner (auto-send and delete are not permitted).',
        };
      }
      if (normalizedAction === 'label' && !String(args.action_value || '').trim()) {
        return { error: 'Please specify a label name (action_value) for this label rule.' };
      }
      const inc = Array.isArray(args.include_patterns) ? args.include_patterns : [];
      const exc = Array.isArray(args.exclude_patterns) ? args.exclude_patterns : [];
      const incLine = inc.length ? `\nInclude: ${inc.join(', ')}` : '';
      const excLine = exc.length ? `\nExclude: ${exc.join(', ')}` : '';
      const actLabel = args.action_value ? `${normalizedAction} (${args.action_value})` : normalizedAction;

      return {
        preparedArgs: {
          action: 'create',
          name,
          condition_text: conditionText,
          include_patterns: inc,
          exclude_patterns: exc,
          action_type: normalizedAction,
          action_value: args.action_value ? String(args.action_value).trim() : null,
        },
        previewSummary: `Create email rule: "${name}"\nWhen: ${conditionText}${incLine}${excLine}\nAction: ${actLabel}`,
        draftPreview: { name, condition_text: conditionText, action_type: normalizedAction },
      };
    }

    if (action === 'delete') {
      const ruleNum = args.rule_number ? Number(args.rule_number) : null;
      const ruleId = args.rule_id ? Number(args.rule_id) : null;
      if (!ruleNum && !ruleId) {
        return { error: 'Please specify which rule number or ID to delete.' };
      }
      const listRes = await listEmailRules(db, userId);
      const target = ruleNum
        ? (listRes.rules || []).find((r) => r.number === ruleNum)
        : (listRes.rules || []).find((r) => r.id === ruleId);
      if (!target) {
        return { error: ruleNum ? `Email rule #${ruleNum} not found.` : `Email rule #${ruleId} not found.` };
      }
      return {
        preparedArgs: { action: 'delete', rule_id: target.id, ...(ruleNum ? { rule_number: ruleNum } : {}) },
        previewSummary: `Delete email rule #${target.number}: "${target.name}"`,
        draftPreview: { rule_id: target.id, name: target.name },
      };
    }

    return { preparedArgs: args };
  },
  async execute(args = {}, ctx = {}) {
    const db = ctx.db;
    const userId = ctx.userId;
    if (!db || !userId) return { error: 'Database and user context are required.' };

    const action = String(args.action || '').trim().toLowerCase();
    if (action === 'create') {
      const res = await createEmailRule(db, userId, {
        name: args.name,
        conditionText: args.condition_text,
        includePatterns: args.include_patterns,
        excludePatterns: args.exclude_patterns,
        actionType: args.action_type,
        actionValue: args.action_value,
      });
      if (res.error) return { error: res.error };
      const actLabel = res.actionValue ? `${res.actionType} (${res.actionValue})` : res.actionType;
      return {
        success: true,
        rule_id: res.id,
        name: res.name,
        message: `✅ *Email Rule Saved*\n"${res.name}"\nWhen: ${res.conditionText}\nAction: ${actLabel}`,
      };
    }

    if (action === 'list') {
      const res = await listEmailRules(db, userId);
      if (res.error) return { error: res.error };
      return {
        success: true,
        count: res.rules.length,
        rules: res.rules,
        message: formatEmailRulesListText(res.rules),
      };
    }

    if (action === 'toggle') {
      const res = await toggleEmailRule(db, userId, {
        ruleId: args.rule_id || null,
        number: args.rule_number || null,
        isActive: Boolean(args.is_active),
      });
      if (res.error) return { error: res.error };
      return {
        success: true,
        rule_id: res.ruleId,
        is_active: res.isActive,
        message: `${res.isActive ? '🟢' : '⚪'} *Rule ${res.isActive ? 'Enabled' : 'Paused'}*\n"${res.name}" is now ${res.isActive ? 'ON' : 'OFF'}.`,
      };
    }

    if (action === 'delete') {
      const res = await deleteEmailRule(db, userId, {
        ruleId: args.rule_id || null,
        number: args.rule_number || null,
      });
      if (res.error) return { error: res.error };
      return {
        success: true,
        rule_id: res.ruleId,
        message: `🗑️ *Rule Deleted*\nRemoved email rule "${res.name}".`,
      };
    }

    if (action === 'evaluate') {
      const res = await evaluateEmailRulesForUser(db, userId, {
        fetchImpl: ctx.fetchImpl || fetch,
        aiSettings: ctx.aiSettings || null,
        evalConditionFn: ctx.evalConditionFn || null,
        sendReplyFn: ctx.sendReplyFn || null,
        triggerQueue: ctx.triggerQueue || null,
        ownerRecipient: ctx.callerJid || ctx.callerPhone || null,
        conversationId: ctx.conversationId || 0,
        nowMs: ctx.nowMs || Date.now(),
      });
      if (res.error) return { error: res.error };
      return {
        success: true,
        processed: res.processed,
        matched: res.matched,
        applied: res.applied || 0,
        message: `⚙️ *Rules Evaluated*\nScanned ${res.processed} email(s), matched ${res.matched}, applied ${res.applied || 0} action(s).`,
      };
    }

    if (action === 'status') {
      const st = await getEmailRulesStatus(db, userId);
      if (st.error) return { error: st.error };
      const es = st.evalState;
      const evalLine = es
        ? `Last check: ${es.last_status} (${es.last_processed || 0} scanned, ${es.last_matched || 0} matched)`
        : 'Last check: not run yet';
      return {
        success: true,
        total_rules: st.totalRules,
        active_rules: st.activeRules,
        message: `📊 *Email Rules Status*\nTotal: ${st.totalRules} (${st.activeRules} active)\n${evalLine}`,
      };
    }

    return { error: `Unknown gmail_rules action "${action}".` };
  },
};
