import {
  searchContacts,
  listContacts,
  getContactById,
  getContactByPhone,
  countContacts
} from '../contacts.mjs';

function toMaskedContact(c) {
  return {
    id: c.id,
    name: c.name,
    phone_masked: c.phone_masked,
    opt_in: c.opt_in,
    notes: c.notes
  };
}

export const contactsTool = {
  tool_slug: 'contacts',
  agent_mode: 'personal',
  display_name: 'Contacts Directory',
  category: 'system_tool',
  description: 'Read-only lookup over your saved contacts: search by name/phone/notes, list contacts (masked numbers), get a single contact (full number), or count contacts.',
  rbac_roles: ['admin'],
  requires_confirmation: false,
  read_only: true,
  semantic_keywords: 'contacts directory search lookup phone number count list',
  timeout_ms: 8000,
  max_retries: 0,
  parameters_schema: {
    type: 'OBJECT',
    required: ['action'],
    properties: {
      action: {
        type: 'STRING',
        enum: ['search', 'list', 'get', 'count'],
        description: 'Read-only action to perform on your contacts.'
      },
      query: {
        type: 'STRING',
        description: 'Search query (name, phone digits, or notes) for action="search".'
      },
      contact_id: {
        type: 'INTEGER',
        description: 'Exact contact ID for action="get".'
      },
      phone: {
        type: 'STRING',
        description: 'Phone number to look up for action="get".'
      },
      limit: {
        type: 'INTEGER',
        description: 'Max rows to return for action="search" or "list" (capped at 50).'
      },
      offset: {
        type: 'INTEGER',
        description: 'Pagination offset for action="list".'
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

    if (action === 'search') {
      const query = String(args.query || '').trim();
      if (!query) {
        return { error: 'Search query is required for action="search".' };
      }
      const limit = Math.min(Math.max(Number(args.limit) || 20, 1), 50);
      const rows = await searchContacts(db, userId, query, limit);
      return {
        ok: true,
        action: 'search',
        count: rows.length,
        contacts: rows.map(toMaskedContact)
      };
    }

    if (action === 'list') {
      const limit = Math.min(Math.max(Number(args.limit) || 20, 1), 50);
      const offset = Math.max(Number(args.offset) || 0, 0);
      const rows = await listContacts(db, userId, limit, offset);
      return {
        ok: true,
        action: 'list',
        limit,
        offset,
        count: rows.length,
        contacts: rows.map(toMaskedContact)
      };
    }

    if (action === 'get') {
      let contact = null;
      if (args.contact_id !== undefined && args.contact_id !== null) {
        contact = await getContactById(db, userId, args.contact_id);
      } else if (args.phone !== undefined && args.phone !== null && String(args.phone).trim() !== '') {
        contact = await getContactByPhone(db, userId, String(args.phone));
      } else {
        return { error: 'Please provide contact_id or phone for action="get".' };
      }

      if (!contact) {
        return { ok: false, error: 'Contact not found.' };
      }

      return {
        ok: true,
        action: 'get',
        contact: {
          id: contact.id,
          name: contact.name,
          phone: contact.phone,
          normalized_phone: contact.normalized_phone,
          phone_masked: contact.phone_masked,
          opt_in: contact.opt_in,
          notes: contact.notes
        }
      };
    }

    if (action === 'count') {
      const counts = await countContacts(db, userId);
      return {
        ok: true,
        action: 'count',
        total: counts.total,
        opted_in: counts.opted_in
      };
    }

    return { error: `Unsupported action "${action}". Allowed actions: search, list, get, count.` };
  }
};
