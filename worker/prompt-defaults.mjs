/**
 * Single source of truth for default assistant prompts.
 * Templates live in config/prompt-defaults.json, shared with PHP
 * (src/lib/PromptDefaults.php reads the same file), so new-user seeding,
 * dashboard preview and runtime fallback never drift.
 * Placeholders: {{owner_name}} (full name), {{owner_first_name}}.
 */
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';

let cached = null;

export function promptDefaults() {
  if (cached === null) {
    try {
      const path = join(dirname(fileURLToPath(import.meta.url)), '..', 'config', 'prompt-defaults.json');
      cached = JSON.parse(readFileSync(path, 'utf8'));
    } catch {
      cached = {};
    }
  }
  return cached;
}

export function renderPromptTemplate(template, ownerName) {
  const owner = String(ownerName || '').trim() || 'the owner';
  const firstName = owner.split(/\s+/u)[0] || owner;
  return String(template || '')
    .replaceAll('{{owner_first_name}}', firstName)
    .replaceAll('{{owner_name}}', owner);
}

export function defaultPersonalSystemPrompt(ownerName) {
  return renderPromptTemplate(promptDefaults().personal_system_prompt || '', ownerName);
}

export function defaultPersonalInternalPrompt(ownerName) {
  return renderPromptTemplate(promptDefaults().personal_internal_prompt || '', ownerName);
}
