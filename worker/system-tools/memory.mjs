import { ChatFactMemory } from '../chat-fact-memory.mjs';

export const memoryTool = {
  tool_slug: 'memory',
  agent_mode: 'personal',
  display_name: 'Personal Memory',
  category: 'system_tool',
  description: 'Saves, searches, or deletes personal facts and notes (e.g. document locations, preferences, key details). Delete requires confirmation.',
  rbac_roles: ['admin'],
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
      return ChatFactMemory.upsertUserFact(
        db,
        userId,
        args.key,
        args.value,
        args.memory_type || 'fact',
        'memory_tool',
        ctx.conversationId || null,
        ''
      );
    }

    if (action === 'search') {
      return ChatFactMemory.searchUserFacts(db, userId, args.query || args.key || '');
    }

    if (action === 'delete') {
      return ChatFactMemory.deleteUserFact(db, userId, args.key);
    }

    return { error: 'Unsupported memory request. You can save, search, or delete a note.' };
  }
};
