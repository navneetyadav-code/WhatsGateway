import { readFileSync } from 'fs';
import { sendMailTool } from './send-mail.mjs';
import { memoryTool } from './memory.mjs';
import { sendWhatsappTool } from './send-whatsapp.mjs';
import { contactsTool } from './contacts.mjs';
import { remindersTool } from './reminders.mjs';
import { gmailSearchTool } from './gmail-search.mjs';
import { gmailReadTool } from './gmail-read.mjs';
import { gmailSendTool } from './gmail-send.mjs';
import { gmailDailySummaryTool } from './gmail-daily-summary.mjs';
import { gmailRulesTool } from './gmail-rules.mjs';
import { gmailModifyTool } from './gmail-modify.mjs';

export const SYSTEM_TOOL_CATALOG = JSON.parse(
  readFileSync(new URL('../../config/system_tools_catalog.json', import.meta.url), 'utf8')
);

export const SYSTEM_TOOLS = [
  sendMailTool,
  memoryTool,
  sendWhatsappTool,
  contactsTool,
  remindersTool,
  gmailSearchTool,
  gmailReadTool,
  gmailSendTool,
  gmailDailySummaryTool,
  gmailRulesTool,
  gmailModifyTool
];

export const SYSTEM_TOOL_SLUGS = new Set(
  (SYSTEM_TOOL_CATALOG.tools || []).map((t) => t.tool_slug)
);
export const GMAIL_TOOL_SLUGS = (SYSTEM_TOOL_CATALOG.tools || [])
  .filter((t) => t.group === 'gmail' || String(t.tool_slug).startsWith('gmail_'))
  .map((t) => t.tool_slug);

for (const tool of SYSTEM_TOOLS) {
  if (!SYSTEM_TOOL_SLUGS.has(tool.tool_slug)) {
    throw new Error(`System tool "${tool.tool_slug}" is missing from config/system_tools_catalog.json`);
  }
}

/**
 * Evaluates whether a system tool is enabled in ai_agent_settings.tools_config.
 * - Absent/empty config or missing key defaults to enabled (true).
 * - Unknown slugs are ignored (returns false).
 * - Malformed JSON or non-object config fails closed (returns false).
 */
export function isSystemToolEnabled(toolSlug, rawToolsConfig) {
  if (!SYSTEM_TOOL_SLUGS.has(toolSlug)) {
    return false;
  }
  if (rawToolsConfig === null || rawToolsConfig === undefined || rawToolsConfig === '') {
    return true;
  }

  let parsed = rawToolsConfig;
  if (typeof rawToolsConfig === 'string') {
    const trimmed = rawToolsConfig.trim();
    if (!trimmed) return true;
    try {
      parsed = JSON.parse(trimmed);
    } catch {
      return false;
    }
  }

  if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) {
    return false;
  }

  const systemTools = parsed.system_tools;
  if (systemTools === undefined) {
    return true;
  }
  if (!systemTools || typeof systemTools !== 'object' || Array.isArray(systemTools)) {
    return false;
  }
  if (!Object.prototype.hasOwnProperty.call(systemTools, toolSlug)) {
    return true;
  }
  return Boolean(systemTools[toolSlug]);
}

export async function fetchUserToolsConfigRaw(ctx = {}) {
  if (ctx.toolsConfigRaw !== undefined) return ctx.toolsConfigRaw;
  if (ctx.toolsConfig !== undefined) return ctx.toolsConfig;
  if (!ctx.db || !ctx.userId) return null;

  const [rows] = await ctx.db.execute(
    'SELECT tools_config FROM ai_agent_settings WHERE user_id = ? LIMIT 1',
    [ctx.userId]
  );
  if (!rows || rows.length === 0) return null;
  const row = rows[0];
  if (!row || !Object.prototype.hasOwnProperty.call(row, 'tools_config')) {
    return null;
  }
  return row.tools_config;
}

export async function loadAvailableSystemTools(ctx = {}) {
  let rawToolsConfig = null;
  try {
    rawToolsConfig = await fetchUserToolsConfigRaw(ctx);
  } catch {
    // Fail closed if settings lookup fails
    return [];
  }

  const available = [];
  for (const tool of SYSTEM_TOOLS) {
    if (!isSystemToolEnabled(tool.tool_slug, rawToolsConfig)) {
      continue;
    }
    if (typeof tool.isAvailable === 'function') {
      const ok = await tool.isAvailable(ctx);
      if (!ok) continue;
    }
    available.push(tool);
  }
  return available;
}
