import { hasActiveGoogleGmailConnector } from '../google-connector.mjs';
import { dispatchLlmCascade } from '../llm-dispatcher.mjs';
import { detectUserLanguage } from '../digest-i18n.mjs';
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

function inferRuleActionFromText(text = '') {
  const s = String(text || '').toLowerCase();
  if (/\b(?:archive|archieve|hide|chhupa)\b/.test(s)) return 'archive';
  if (/\b(?:mark\s*read|read\s+mark|seen)\b|\bmark\b.*\bas\s+read\b/.test(s)) return 'mark_read';
  if (/\b(?:star|starred)\b/.test(s)) return 'star';
  if (/\b(?:important|imp)\b/.test(s)) return 'important';
  if (/\b(?:notify|alert|whatsapp\s+pe\s+bata|ping)\b/.test(s)) return 'notify_owner';
  if (/\b(?:draft\s*reply|reply\s+draft)\b/.test(s)) return 'draft_reply';
  if (/\b(?:label|tag|folder)\b/.test(s)) return 'label';
  return null;
}

function buildReadableRuleName(actionType, conditionText, includePatterns = []) {
  const actMap = {
    archive: 'Archive',
    label: 'Label',
    mark_read: 'Mark Read',
    star: 'Star',
    important: 'Mark Important',
    draft_reply: 'Draft Reply',
    notify_owner: 'Notify',
  };
  const prefix = actMap[actionType] || 'Email Rule';
  const target = (Array.isArray(includePatterns) && includePatterns.length > 0)
    ? String(includePatterns[0]).replace(/[@.]/g, ' ').trim()
    : String(conditionText || '').replace(/\b(emails?|mails?|messages?|from|containing|matching|ke|ka|ki|ko|sare|saare|all|yrr|yaar|bhai|please|plz|ek|rule|banao|bana\s*do|kr\s*do|kar\s*do)\b/gi, ' ').replace(/\s+/g, ' ').trim();
  const cleanTarget = target ? target.slice(0, 36).trim() : 'Matching Emails';
  return `${prefix}: ${cleanTarget}`.slice(0, 80);
}

async function autoGenerateRuleFields(args = {}, ctx = {}) {
  let name = String(args.name || '').trim();
  let conditionText = String(args.condition_text || '').trim();
  let normalizedAction = normalizeRuleActionType(args.action_type);
  let actionValue = args.action_value ? String(args.action_value).trim() : '';
  let inc = Array.isArray(args.include_patterns) ? args.include_patterns.filter(Boolean).map(String) : [];
  let exc = Array.isArray(args.exclude_patterns) ? args.exclude_patterns.filter(Boolean).map(String) : [];
  const userText = String(ctx.userText || '').trim();

  const needsLlm = (!name || !conditionText || !normalizedAction || (normalizedAction === 'label' && !actionValue))
    && (userText || conditionText || inc.length > 0);

  if (needsLlm && typeof ctx.generateRuleFn === 'function') {
    try {
      const out = await ctx.generateRuleFn({ userText, args });
      if (out && typeof out === 'object') {
        if (!name && out.name) name = String(out.name).trim();
        if (!conditionText && out.condition_text) conditionText = String(out.condition_text).trim();
        if (!normalizedAction && out.action_type) normalizedAction = normalizeRuleActionType(out.action_type);
        if (!actionValue && out.action_value) actionValue = String(out.action_value).trim();
        if (inc.length === 0 && Array.isArray(out.include_patterns)) inc = out.include_patterns.filter(Boolean).map(String);
        if (exc.length === 0 && Array.isArray(out.exclude_patterns)) exc = out.exclude_patterns.filter(Boolean).map(String);
      }
    } catch { /* fallback below */ }
  } else if (needsLlm && ctx.aiSettings && userText) {
    try {
      const sysPrompt =
        'Convert the user email automation request into strict JSON ONLY (no markdown):\n' +
        '{"name":"short 2-5 word rule title","condition_text":"plain-language description of which emails match","action_type":"archive|label|mark_read|star|important|draft_reply|notify_owner","action_value":null,"include_patterns":["optional sender/domain/keyword"],"exclude_patterns":[]}';
      const llm = await dispatchLlmCascade(
        ctx.aiSettings,
        sysPrompt,
        [],
        `User request: ${userText}\nPartial fields: ${JSON.stringify({ name, conditionText, action_type: args.action_type, include_patterns: inc })}`,
        [],
        null,
        null,
        { maxTokens: 180, temperature: 0.1 }
      );
      const rawJson = String(llm?.replyText || '').trim().replace(/^```json\s*/i, '').replace(/```$/, '').trim();
      const parsed = JSON.parse(rawJson);
      if (parsed && typeof parsed === 'object') {
        if (!name && parsed.name) name = String(parsed.name).trim();
        if (!conditionText && parsed.condition_text) conditionText = String(parsed.condition_text).trim();
        if (!normalizedAction && parsed.action_type) normalizedAction = normalizeRuleActionType(parsed.action_type);
        if (!actionValue && parsed.action_value) actionValue = String(parsed.action_value).trim();
        if (inc.length === 0 && Array.isArray(parsed.include_patterns)) inc = parsed.include_patterns.filter(Boolean).map(String);
        if (exc.length === 0 && Array.isArray(parsed.exclude_patterns)) exc = parsed.exclude_patterns.filter(Boolean).map(String);
      }
    } catch { /* deterministic fallback below */ }
  }

  if (!normalizedAction && userText) {
    normalizedAction = inferRuleActionFromText(userText);
  }
  if (!conditionText) {
    if (inc.length > 0) {
      conditionText = `Emails matching ${inc.join(', ')}`;
    } else if (userText) {
      const cleaned = userText
        .replace(/\b(?:ek\s+rule\s+(?:banao|bana\s*do|create\s+karo)|create\s+(?:a\s+)?rule|make\s+(?:a\s+)?rule|yrr|yaar|bhai|please|plz|kr\s*do|kar\s*do|karo)\b/gi, ' ')
        .replace(/\s+/g, ' ')
        .trim();
      if (cleaned.length >= 3) conditionText = cleaned;
    }
  }
  if (!name && (conditionText || inc.length > 0)) {
    name = buildReadableRuleName(normalizedAction, conditionText, inc);
  }

  return { name, conditionText, normalizedAction, actionValue, inc, exc };
}

export const gmailRulesTool = {
  tool_slug: 'gmail_rules',
  agent_mode: 'personal',
  display_name: 'Gmail AI Rules',
  category: 'system_tool',
  description:
    'Creates, lists, toggles (on/off), deletes, evaluates, or checks status of plain-language Gmail automation rules (e.g. "GitHub notifications archive kar do", "Ek rule banao yrr ye sare GitHub ke emails ko archive kr do", "X ke mail hamesha important mark karo"). Allowed actions: archive, label, mark_read, star, important, draft_reply (stages draft for confirmation), notify_owner. Never auto-sends or deletes emails. IMPORTANT: For action="create", ALWAYS auto-generate a short rule name, plain-language condition_text, and include_patterns directly from the user\'s message — NEVER ask the user for rule name, condition_text, or any internal field names. Creating or deleting a rule stages a draft for confirmation.',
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
      const gen = await autoGenerateRuleFields(args, ctx);
      const { name, conditionText, normalizedAction, actionValue, inc, exc } = gen;
      const lang = ctx.lang || detectUserLanguage(ctx.userText || '');
      const isHi = lang === 'hinglish' || lang === 'hi';

      if (!name || !conditionText) {
        return {
          error: isHi
            ? 'Kis tarah ke emails par ye rule lagana hai aur kya action lena hai (jaise archive, label, mark read, star, ya notify)?'
            : 'Which emails should this rule match, and what action should it take (for example: archive, label, mark read, star, or notify)?',
        };
      }
      if (!normalizedAction) {
        return {
          error: isHi
            ? 'Ye rule match hone par kya action lena hai? (archive, label, mark read, star, important, draft reply, ya notify — auto-send ya delete allowed nahi hai).'
            : 'What should happen when this rule matches? Allowed actions: archive, label, mark read, star, important, draft reply, or notify (auto-send and delete are not permitted).',
        };
      }
      if (normalizedAction === 'label' && !actionValue) {
        return {
          error: isHi
            ? 'Is rule ke liye kaunsa label naam lagana hai?'
            : 'Which label name should this rule apply?',
        };
      }
      const incLine = inc.length ? `\nInclude: ${inc.join(', ')}` : '';
      const excLine = exc.length ? `\nExclude: ${exc.join(', ')}` : '';
      const actLabel = actionValue ? `${normalizedAction} (${actionValue})` : normalizedAction;

      return {
        preparedArgs: {
          action: 'create',
          name,
          condition_text: conditionText,
          include_patterns: inc,
          exclude_patterns: exc,
          action_type: normalizedAction,
          action_value: actionValue || null,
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

    return { error: `Unsupported email rule request "${action}".` };
  },
};
