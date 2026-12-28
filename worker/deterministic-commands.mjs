/**
 * Deterministic Read/Status/Toggle Command Router (Flaw 2)
 * --------------------------------------------------------
 * Runs zero-LLM deterministic handlers BEFORE LLM dispatch even when an LLM
 * provider is configured, so status checks, numbered email opens, digest
 * follow-ups, reminder lists/snooze/cancel, and rule list/toggle/status
 * never waste API quota or latency.
 */

import { handleReminderChatCommand } from './reminders.mjs';
import {
  handleDigestFollowupCommand,
  handleDigestStatusCommand,
  handleOpenDigestEmailCommand,
} from './email-digest.mjs';
import { handleEmailRulesChatCommand } from './email-rules.mjs';
import { handleDisconnectedConnectorChatCue } from './google-connector.mjs';

export async function runDeterministicCommands({
  db,
  userId,
  conversationId,
  activeAgentMode,
  isAdminCaller,
  pendingAction,
  consolidatedText,
  callerJid,
  callerPhone,
  adminPhones,
  aiSettings,
  toolsConfig,
  hasConfiguredLlm,
  triggerQueue,
} = {}) {
  const reminderCmd = await handleReminderChatCommand({
    db,
    userId,
    conversationId,
    activeAgentMode,
    isAdminCaller,
    pendingAction,
    consolidatedText,
    callerJid,
    callerPhone,
  });
  if (reminderCmd.handled && reminderCmd.replyText) {
    return { handled: true, replyText: reminderCmd.replyText, source: 'reminder' };
  }

  const digestStatusReply = await handleDigestStatusCommand({
    db,
    userId,
    activeAgentMode,
    isAdminCaller,
    pendingAction,
    consolidatedText,
  });
  if (digestStatusReply.handled && digestStatusReply.replyText) {
    return { handled: true, replyText: digestStatusReply.replyText, source: 'digest_status' };
  }

  const openDigestEmailReply = await handleOpenDigestEmailCommand({
    db,
    userId,
    activeAgentMode,
    isAdminCaller,
    pendingAction,
    consolidatedText,
    replyLanguage: aiSettings?.reply_language ?? null,
  });
  if (openDigestEmailReply.handled && openDigestEmailReply.replyText) {
    return { handled: true, replyText: openDigestEmailReply.replyText, source: 'digest_open' };
  }

  const digestFollowupReply = await handleDigestFollowupCommand({
    db,
    userId,
    activeAgentMode,
    isAdminCaller,
    pendingAction,
    consolidatedText,
    conversationId,
    callerJid,
    callerPhone,
    ownerNotifyPhones: adminPhones,
    aiSettings,
    triggerQueue,
  });
  if (digestFollowupReply.handled && digestFollowupReply.replyText) {
    return { handled: true, replyText: digestFollowupReply.replyText, source: 'digest_followup' };
  }

  const emailRulesReply = await handleEmailRulesChatCommand({
    db,
    userId,
    conversationId,
    activeAgentMode,
    isAdminCaller,
    pendingAction,
    consolidatedText,
  });
  if (emailRulesReply.handled && emailRulesReply.replyText) {
    return { handled: true, replyText: emailRulesReply.replyText, source: 'email_rules' };
  }

  if (!hasConfiguredLlm) {
    const disconnectedConnectorReply = await handleDisconnectedConnectorChatCue({
      db,
      userId,
      activeAgentMode,
      isAdminCaller,
      pendingAction,
      consolidatedText,
      toolsConfig,
    });
    if (disconnectedConnectorReply.handled && disconnectedConnectorReply.replyText) {
      return { handled: true, replyText: disconnectedConnectorReply.replyText, source: 'disconnected_connector' };
    }
  }

  return { handled: false, replyText: null, source: null };
}
