import { ChatFactMemory } from '../chat-fact-memory.mjs';

export const memoryTool = {
  tool_slug: 'memory',
  agent_mode: 'personal',
  display_name: 'Personal Memory',
  category: 'system_tool',
  description: 'Saves, searches, or deletes personal facts and notes (e.g. document locations, preferences, key details). Delete requires confirmation.',
  rbac_roles: ['admin'],
  read_only_actions: ['search'],
  requires_confirmation: (args) => String(args?.action || '').trim().toLowerCase() === 'delete',
  confirmation_prompt: 'Please confirm deleting this saved memory note. Reply "Yes" to delete or "Cancel" to keep it.',
  semantic_keywords: 'remember memory note save recall search forget delete',
  timeout_ms: 5000,
  max_retries: 0,
  parameters_schema: {
    type: 'OBJECT',
    required: ['action'],
    properties: {
      action: {
        type: 'STRING',
        description: 'Action to perform: "save", "search", or "delete".'
      },
      key: {
        type: 'STRING',
        description: 'Short snake_case identifier (e.g., "pan_card_location"). Required for save and delete.'
      },
      value: {
        type: 'STRING',
        description: 'Fact or note text to remember. Required for save.'
      },
      query: {
        type: 'STRING',
        description: 'Search keywords for action="search".'
      },
      memory_type: {
        type: 'STRING',
        description: 'Optional category: profile, fact, preference, entity, or rule (default: fact).'
      }
    }
  },
  execute: async (args = {}, ctx = {}) => {
    const userId = ctx?.userId;
    const db = ctx?.db;
    if (!userId || !db) {
      return { error: 'User and database context are required.' };
    }

    const action = String(args.action || '').trim().toLowerCase();
    if (action === 'save') {
      const saved = await ChatFactMemory.upsertUserFact(
        db,
        userId,
        args.key,
        args.value,
        args.memory_type || 'fact',
        'memory_tool',
        ctx.conversationId || null,
        ''
      );
      if (saved?.success) {
        return { ...saved, message: `🧠 Saved: ${String(saved.key).replace(/_/g, ' ')} — ${saved.value}` };
      }
      return saved;
    }

    if (action === 'search') {
      const found = await ChatFactMemory.searchUserFacts(db, userId, args.query || args.key || '');
      if (!found?.success) return found;
      if (!found.facts || found.facts.length === 0) {
        return { ...found, message: '🧠 Nothing saved in memory matches that yet.' };
      }
      const lines = found.facts.map(f => {
        const label = String(f.memory_key || '').replace(/_/g, ' ').trim();
        return label ? `• *${label}:* ${f.memory_value}` : `• ${f.memory_value}`;
      });
      return { ...found, message: `🧠 ${lines.join('\n')}` };
    }

    if (action === 'delete') {
      const deleted = await ChatFactMemory.deleteUserFact(db, userId, args.key);
      if (deleted?.deleted) {
        return { ...deleted, message: `🗑️ Deleted saved memory: ${String(deleted.key).replace(/_/g, ' ')}` };
      }
      return deleted;
    }

    return { error: 'Unsupported memory request. You can save, search, or delete a note.' };
  }
};
