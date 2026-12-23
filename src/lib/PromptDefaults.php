<?php

declare(strict_types=1);

/**
 * Single source of truth for default assistant prompts.
 * Templates live in config/prompt-defaults.json and are shared with the
 * Node worker (worker/prompt-defaults.mjs reads the same file), so the
 * dashboard preview, new-user seeding and runtime fallback never drift.
 * Placeholders: {{owner_name}} (full name), {{owner_first_name}}.
 */

function prompt_defaults(): array
{
    static $defaults = null;
    if ($defaults === null) {
        $path = dirname(__DIR__, 2) . '/config/prompt-defaults.json';
        $decoded = json_decode((string) @file_get_contents($path), true);
        $defaults = is_array($decoded) ? $decoded : [];
    }
    return $defaults;
}

function render_prompt_template(string $template, string $ownerName): string
{
    $owner = trim($ownerName) !== '' ? trim($ownerName) : 'the owner';
    $firstName = preg_split('/\s+/u', $owner)[0] ?? $owner;
    return str_replace(
        ['{{owner_first_name}}', '{{owner_name}}'],
        [$firstName, $owner],
        $template
    );
}

function default_personal_system_prompt(string $ownerName): string
{
    return render_prompt_template((string) (prompt_defaults()['personal_system_prompt'] ?? ''), $ownerName);
}

function default_personal_internal_prompt(string $ownerName): string
{
    return render_prompt_template((string) (prompt_defaults()['personal_internal_prompt'] ?? ''), $ownerName);
}

/** tools_config seed for a brand-new user: personal prompt defaults, name rendered. */
function default_tools_config(string $ownerName): array
{
    return [
        'personal_system_prompt' => default_personal_system_prompt($ownerName),
        'personal_internal_prompt' => default_personal_internal_prompt($ownerName),
    ];
}
