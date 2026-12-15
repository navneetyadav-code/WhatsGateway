import test from 'node:test';
import assert from 'node:assert/strict';
import { sendMailTool, deriveEmailSubject } from '../worker/system-tools/send-mail.mjs';
import { buildSendMailToolDefinition } from '../worker/email-connector.mjs';
import { sendWhatsappTool } from '../worker/system-tools/send-whatsapp.mjs';
import { formatDirectToolReply } from '../worker/llm-dispatcher.mjs';
import { UniversalToolsRegistry } from '../worker/tools-engine.mjs';
import {
  CLARIFICATION_TOOL_SLUG,
  resolveCandidateReply,
  handlePendingClarificationOrHelp,
} from '../worker/pending-clarification.mjs';

function createAmbiguousDb({ contacts = [], pendingActions = [] } = {}) {
  const state = {
    contacts: [...contacts],
    pendingActions: [...pendingActions],
    logs: [],
  };

  const db = {
    state,
    async execute(sql, params = []) {
      const q = String(sql).trim();
      if (q.includes('FROM contacts') && q.includes('WHERE id = ?')) {
        const [id, userId] = params;
        const row = state.contacts.find((c) => c.id === id && c.user_id === userId);
        return [row ? [row] : []];
      }
      if (q.includes('FROM contacts') && q.includes('normalized_phone = ?')) {
        const [userId, digits] = params;
        const row = state.contacts.find((c) => c.user_id === userId && c.normalized_phone === digits);
        return [row ? [row] : []];
      }
      if (q.includes('FROM contacts')) {
        const userId = params[0];
        const rows = state.contacts.filter((c) => c.user_id === userId);
        return [rows];
      }
      if (q.startsWith('UPDATE ai_pending_actions')) {
        const statusMatch = q.match(/SET\s+status\s*=\s*['"]([a-z_]+)['"]/i);
        const nextStatus = statusMatch ? statusMatch[1] : null;
        if (nextStatus && !['pending', 'confirmed', 'cancelled', 'expired'].includes(nextStatus)) {
          throw new Error(`Data truncated for column 'status': '${nextStatus}'`);
        }
        if (nextStatus === 'confirmed') {
          const [id, userId] = params;
          const target = state.pendingActions.find((a) => a.id === id && a.user_id === userId);
          if (target) target.status = 'confirmed';
          return [{ affectedRows: target ? 1 : 0 }];
        }
        return [{ affectedRows: 1 }];
      }
      if (q.startsWith('INSERT INTO ai_pending_actions')) {
        const [userId, conversationId, actionCode, maybeSlugOrArgs, maybeArgsOrSummary, maybeSummaryOrExp, maybeExp] = params;
        const hasSlugParam = q.includes('?, ?, ?, ?, ?, ?, \'pending\', ?');
        const toolSlug = hasSlugParam
          ? maybeSlugOrArgs
          : (q.includes("'clarify_whatsapp_recipient'") ? 'clarify_whatsapp_recipient' : 'send_whatsapp');
        const toolArguments = hasSlugParam ? maybeArgsOrSummary : maybeSlugOrArgs;
        const previewSummary = hasSlugParam ? maybeSummaryOrExp : maybeArgsOrSummary;
        const expiresAt = hasSlugParam ? maybeExp : maybeSummaryOrExp;
        const row = {
          id: state.pendingActions.length + 1,
          user_id: userId,
          conversation_id: conversationId,
          action_code: actionCode,
          tool_slug: toolSlug,
          tool_arguments: toolArguments,
          preview_summary: previewSummary,
          status: 'pending',
          expires_at: expiresAt,
        };
        state.pendingActions.push(row);
        return [{ insertId: row.id, affectedRows: 1 }];
      }
      if (q.startsWith('INSERT INTO ai_tool_logs')) {
        state.logs.push(params);
        return [{ affectedRows: 1 }];
      }
      return [[]];
    },
  };

  return db;
}

test('Bug 1: send_mail makes subject optional, auto-generates subject from body, and instructs body polish', async () => {
  assert.equal(sendMailTool.parameters_schema.required.includes('subject'), false);
  assert.deepEqual(sendMailTool.parameters_schema.required, ['to', 'body']);
  assert.match(sendMailTool.description, /NEVER ask the user for a subject/i);
  assert.match(sendMailTool.description, /Polish/i);

  const connectorDef = buildSendMailToolDefinition();
  assert.equal(connectorDef.parameters_schema.required.includes('subject'), false);
  assert.match(connectorDef.description, /NEVER ask the user for a subject/i);

  assert.equal(
    deriveEmailSubject('This is a live test of our email system. Please confirm receipt.'),
    'This is a live test of our email system'
  );
  assert.equal(deriveEmailSubject('   '), 'Message from Assistant');

  const prep = await sendMailTool.prepare({
    to: 'user@example.com',
    body: 'This is a live test of the gateway. Everything is working.',
  });
  assert.equal(prep.error, undefined);
  assert.equal(prep.preparedArgs.subject, 'This is a live test of the gateway');
  assert.equal(prep.draftPreview.subject, 'This is a live test of the gateway');

  const direct = formatDirectToolReply({
    staged: true,
    requires_confirmation: true,
    action_code: 'ACT-123456',
    skip_followup_llm: true,
    draft: prep.draftPreview,
    prompt: sendMailTool.confirmation_prompt,
  });
  assert.match(direct, /\*Subject:\* This is a live test of the gateway/);

  // send_whatsapp also instructs message polish
  assert.match(sendWhatsappTool.description, /Polish the message text/i);
});

test('Bug 2: Ambiguous contact produces exactly one clean deterministic clarification and stages clarification state', async () => {
  const db = createAmbiguousDb({
    contacts: [
      { id: 10, user_id: 1, name: 'Shivam Kumar', phone: '+15550100101', normalized_phone: '15550100101', opt_in: 1 },
      { id: 11, user_id: 1, name: 'Shivam Verma', phone: '+15550100202', normalized_phone: '15550100202', opt_in: 1 },
    ],
  });

  const result = await UniversalToolsRegistry.executeTool(
    'send_whatsapp',
    { recipient_name: 'Shivam', message: 'You are a very good boy.' },
    [sendWhatsappTool],
    { userId: 1, db, callerRole: 'admin', agentMode: 'personal', conversationId: 55 }
  );

  assert.equal(result.ambiguous, true);
  assert.equal(result.skip_followup_llm, true);
  assert.equal(result.candidates.length, 2);
  assert.equal(db.state.pendingActions.length, 1);
  assert.equal(db.state.pendingActions[0].tool_slug, CLARIFICATION_TOOL_SLUG);

  const directReply = formatDirectToolReply(result);
  assert.ok(directReply);
  assert.equal((directReply.match(/Multiple contacts match/g) || []).length, 1);
  assert.match(directReply, /1\. Shivam/);
  assert.match(directReply, /2\. Shivam/);
  assert.match(directReply, /Shivam Kumar/);
  assert.match(directReply, /Shivam Verma/);
});

test('Bug 3: Ordinal reply ("The first one", "dusra", name, suffix) stages draft deterministically; unparseable re-asks', async () => {
  const candidates = [
    { index: 1, contact_id: 10, name: 'Shivam Kumar', phone_digits: '15550100101', phone_masked: '******0101', opt_in: 1 },
    { index: 2, contact_id: 11, name: 'Shivam Verma', phone_digits: '15550100202', phone_masked: '******0202', opt_in: 1 },
  ];

  assert.equal(resolveCandidateReply('The first one', candidates)?.contact_id, 10);
  assert.equal(resolveCandidateReply('dusra', candidates)?.contact_id, 11);
  assert.equal(resolveCandidateReply('Shivam Verma', candidates)?.contact_id, 11);
  assert.equal(resolveCandidateReply('0101', candidates)?.contact_id, 10);
  assert.equal(resolveCandidateReply('maybe later', candidates), null);

  const db = createAmbiguousDb({
    contacts: [
      { id: 10, user_id: 1, name: 'Shivam Kumar', phone: '+15550100101', normalized_phone: '15550100101', opt_in: 1 },
      { id: 11, user_id: 1, name: 'Shivam Verma', phone: '+15550100202', normalized_phone: '15550100202', opt_in: 1 },
    ],
    pendingActions: [
      {
        id: 1,
        user_id: 1,
        conversation_id: 55,
        action_code: 'ACT-CLAR1',
        tool_slug: CLARIFICATION_TOOL_SLUG,
        tool_arguments: JSON.stringify({
          raw_name: 'Shivam',
          message: 'You are a very good boy.',
          agent_mode: 'personal',
          candidates,
        }),
        preview_summary: 'Select recipient for "Shivam"',
        status: 'pending',
      },
    ],
  });

  // Mode isolation: support mode must NOT consume personal clarification
  const wrongMode = await handlePendingClarificationOrHelp({
    db,
    userId: 1,
    conversationId: 55,
    activeAgentMode: 'support',
    pendingAction: db.state.pendingActions[0],
    consolidatedText: 'The first one',
  });
  assert.equal(wrongMode.handled, false);

  // Unparseable reply re-asks cleanly, never silence
  const unparseable = await handlePendingClarificationOrHelp({
    db,
    userId: 1,
    conversationId: 55,
    activeAgentMode: 'personal',
    pendingAction: db.state.pendingActions[0],
    consolidatedText: 'umm not sure',
  });
  assert.equal(unparseable.handled, true);
  assert.match(unparseable.replyText, /Please reply with the number \(1-2\)/);

  // "The first one" stages send_whatsapp draft for Shivam Kumar
  const resolved = await handlePendingClarificationOrHelp({
    db,
    userId: 1,
    conversationId: 55,
    activeAgentMode: 'personal',
    pendingAction: db.state.pendingActions[0],
    consolidatedText: 'The first one',
  });
  assert.equal(resolved.handled, true);
  assert.match(resolved.replyText, /\*WhatsApp Draft\*/);
  assert.match(resolved.replyText, /Shivam Kumar/);
  assert.equal(db.state.pendingActions[0].status, 'confirmed');
  assert.equal(db.state.pendingActions[1].tool_slug, 'send_whatsapp');
  assert.equal(db.state.pendingActions[1].status, 'pending');

  // Pending draft receiving "?" gets a short status reminder, not silence
  const helpRes = await handlePendingClarificationOrHelp({
    db,
    userId: 1,
    conversationId: 55,
    activeAgentMode: 'personal',
    pendingAction: db.state.pendingActions[1],
    consolidatedText: '?',
  });
  assert.equal(helpRes.handled, true);
  assert.match(helpRes.replyText, /Pending Draft/);
  assert.match(helpRes.replyText, /Yes.*Send.*Cancel/);
});

test('Bug 3 live-shape: tools-engine staged clarification -> "The first one" -> draft; staging error never silent', async () => {
  const db = createAmbiguousDb({
    contacts: [
      { id: 20, user_id: 1, name: 'Shivam Alpha', phone: '+15550100301', normalized_phone: '15550100301', opt_in: 1 },
      { id: 21, user_id: 1, name: 'Shivam Beta', phone: '+15550100302', normalized_phone: '15550100302', opt_in: 1 },
    ],
  });

  // Stage via real UniversalToolsRegistry.executeTool (live tool_arguments shape)
  const amb = await UniversalToolsRegistry.executeTool(
    'send_whatsapp',
    { recipient_name: 'Shivam', message: 'Live test' },
    [sendWhatsappTool],
    { userId: 1, db, callerRole: 'admin', agentMode: 'personal', conversationId: 77 }
  );
  assert.equal(amb.ambiguous, true);
  assert.equal(db.state.pendingActions.length, 1);

  const liveStagedRow = db.state.pendingActions[0];
  const ordRes = await handlePendingClarificationOrHelp({
    db,
    userId: 1,
    conversationId: 77,
    activeAgentMode: 'personal',
    pendingAction: liveStagedRow,
    consolidatedText: 'The first one',
  });
  assert.equal(ordRes.handled, true);
  assert.match(ordRes.replyText, /\*WhatsApp Draft\*/);
  assert.equal(db.state.pendingActions[0].status, 'confirmed');
  assert.equal(db.state.pendingActions[1].tool_slug, 'send_whatsapp');

  // Staging error must return fallback reply, never throw/silence
  const failingDb = {
    async execute(sql) {
      if (String(sql).includes('FROM contacts')) {
        return [[{ id: 20, user_id: 1, name: 'Shivam Alpha', phone: '+15550100301', normalized_phone: '15550100301', opt_in: 1 }]];
      }
      throw new Error('Simulated DB write failure');
    },
  };
  const fallbackRes = await handlePendingClarificationOrHelp({
    db: failingDb,
    userId: 1,
    conversationId: 77,
    activeAgentMode: 'personal',
    pendingAction: { ...liveStagedRow, status: 'pending' },
    consolidatedText: 'The first one',
  });
  assert.equal(fallbackRes.handled, true);
  assert.ok(fallbackRes.replyText && fallbackRes.replyText.length > 0);
  assert.match(fallbackRes.replyText, /Could not prepare that selection/);
});
