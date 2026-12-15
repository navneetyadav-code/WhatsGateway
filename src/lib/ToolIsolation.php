<?php

declare(strict_types=1);

/**
 * Tool Isolation Policy
 *
 * Enforces strict separation between Personal Assistant tools and Support Assistant tools
 * across database queries, API endpoints, ZIP import/export, App Store presets, and UI.
 */

const TOOL_AGENT_MODES = ['personal', 'support'];

/**
 * Normalize an agent mode string to 'personal' or 'support'.
 */
function normalize_tool_agent_mode(?string $mode): string
{
    $clean = strtolower(trim((string) $mode));
    if ($clean === 'personal') {
        return 'personal';
    }
    return 'support';
}

/**
 * Strictly validate an explicit agent mode parameter (rejects unknown values).
 *
 * @throws InvalidArgumentException
 */
function assert_valid_tool_agent_mode(string $mode): string
{
    $clean = strtolower(trim($mode));
    if (!in_array($clean, TOOL_AGENT_MODES, true)) {
        throw new InvalidArgumentException("Invalid tool agent_mode '{$mode}'. Must be 'personal' or 'support'.");
    }
    return $clean;
}

/**
 * Resolve the user's active assistant mode from ai_agent_settings / users.
 */
function resolve_user_active_agent_mode(int $userId, ?PDO $pdo = null): string
{
    $db = $pdo ?? Database::pdo();
    $stmt = $db->prepare('SELECT agent_mode FROM ai_agent_settings WHERE user_id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row && !empty($row['agent_mode'])) {
        return normalize_tool_agent_mode((string) $row['agent_mode']);
    }

    $uStmt = $db->prepare('SELECT workspace_mode FROM users WHERE id = ? LIMIT 1');
    $uStmt->execute([$userId]);
    $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);
    if ($uRow && ($uRow['workspace_mode'] ?? '') === 'personal') {
        return 'personal';
    }

    return 'support';
}

/**
 * Validate whether a tool definition (create/update/import) is allowed in the target mode.
 * Built-in tools have been removed; only external tool categories are permitted.
 */
function reserved_system_tool_slugs(): array
{
    return ['send_mail', 'memory', 'send_whatsapp', 'contacts', 'reminders', 'gmail_search', 'gmail_read', 'gmail_send', 'gmail_daily_summary', 'gmail_rules', 'gmail_modify', 'confirm_pending_action', 'cancel_pending_action'];
}

function is_reserved_system_tool_slug(string $toolSlug): bool
{
    return in_array(strtolower(trim($toolSlug)), reserved_system_tool_slugs(), true);
}

/**
 * Authoritative PHP read-only metadata mirror for toggleable system tools.
 * Security attributes (agent_mode, rbac_roles, requires_confirmation) are never editable from UI/API.
 */
function system_tools_catalog(): array
{
    return [
        'send_whatsapp' => [
            'tool_slug' => 'send_whatsapp',
            'display_name' => 'Send WhatsApp Message',
            'description' => 'Sends a WhatsApp text message to a saved contact by name or phone number.',
            'agent_mode' => 'personal',
            'rbac_roles' => ['admin'],
            'confirmation_mode' => 'always',
            'requires_connector' => false,
        ],
        'memory' => [
            'tool_slug' => 'memory',
            'display_name' => 'Personal Memory',
            'description' => 'Saves, searches, and deletes private facts and notes in your personal memory.',
            'agent_mode' => 'personal',
            'rbac_roles' => ['admin'],
            'confirmation_mode' => 'delete_only',
            'requires_connector' => false,
        ],
        'send_mail' => [
            'tool_slug' => 'send_mail',
            'display_name' => 'Send Email',
            'description' => 'Drafts and sends emails via your configured SMTP or HTTP Email connectors.',
            'agent_mode' => 'personal',
            'rbac_roles' => ['admin'],
            'confirmation_mode' => 'always',
            'requires_connector' => true,
        ],
        'contacts' => [
            'tool_slug' => 'contacts',
            'display_name' => 'Contacts Directory',
            'description' => 'Read-only search, list, lookup, and count over your saved contacts.',
            'agent_mode' => 'personal',
            'rbac_roles' => ['admin'],
            'confirmation_mode' => 'none',
            'requires_connector' => false,
        ],
        'reminders' => [
            'tool_slug' => 'reminders',
            'display_name' => 'Reminders',
            'description' => 'Creates, snoozes, and cancels scheduled personal WhatsApp reminders in IST.',
            'agent_mode' => 'personal',
            'rbac_roles' => ['admin'],
            'confirmation_mode' => 'create_and_cancel',
            'requires_connector' => false,
        ],
        'gmail_search' => [
            'tool_slug' => 'gmail_search',
            'display_name' => 'Search Gmail',
            'description' => 'Read-only search over your connected Google Gmail inbox.',
            'agent_mode' => 'personal',
            'rbac_roles' => ['admin'],
            'confirmation_mode' => 'none',
            'requires_connector' => true,
        ],
        'gmail_read' => [
            'tool_slug' => 'gmail_read',
            'display_name' => 'Read Gmail Message',
            'description' => 'Read-only retrieval of a specific Gmail message from your connected Google account.',
            'agent_mode' => 'personal',
            'rbac_roles' => ['admin'],
            'confirmation_mode' => 'none',
            'requires_connector' => true,
        ],
        'gmail_send' => [
            'tool_slug' => 'gmail_send',
            'display_name' => 'Send via Gmail',
            'description' => 'Drafts and sends emails directly through your connected Google Gmail account.',
            'agent_mode' => 'personal',
            'rbac_roles' => ['admin'],
            'confirmation_mode' => 'always',
            'requires_connector' => true,
        ],
        'gmail_daily_summary' => [
            'tool_slug' => 'gmail_daily_summary',
            'display_name' => 'Gmail Daily Summary',
            'description' => 'Generates a grouped daily digest of your Gmail inbox with background processing for large batches.',
            'agent_mode' => 'personal',
            'rbac_roles' => ['admin'],
            'confirmation_mode' => 'none',
            'requires_connector' => true,
        ],
        'gmail_rules' => [
            'tool_slug' => 'gmail_rules',
            'display_name' => 'Gmail AI Rules',
            'description' => 'Creates, toggles, lists, and evaluates plain-language automation rules on incoming Gmail messages.',
            'agent_mode' => 'personal',
            'rbac_roles' => ['admin'],
            'confirmation_mode' => 'create_and_delete',
            'requires_connector' => true,
        ],
        'gmail_modify' => [
            'tool_slug' => 'gmail_modify',
            'display_name' => 'Organize Gmail Message',
            'description' => 'Marks a numbered Gmail message read/unread, archives, stars, flags important, or labels it after your confirmation. Never deletes.',
            'agent_mode' => 'personal',
            'rbac_roles' => ['admin'],
            'confirmation_mode' => 'always',
            'requires_connector' => true,
        ],
    ];
}

function is_system_tool_enabled_in_config(?string $rawToolsConfig, string $toolSlug): bool
{
    $catalog = system_tools_catalog();
    if (!isset($catalog[$toolSlug])) {
        return false;
    }
    if ($rawToolsConfig === null || trim($rawToolsConfig) === '') {
        return true;
    }
    $decoded = json_decode($rawToolsConfig, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded) || array_is_list($decoded)) {
        return false;
    }
    if (!array_key_exists('system_tools', $decoded)) {
        return true;
    }
    if (!is_array($decoded['system_tools'])) {
        return false;
    }
    if (!array_key_exists($toolSlug, $decoded['system_tools'])) {
        return true;
    }
    return (bool) $decoded['system_tools'][$toolSlug];
}

function merge_system_tool_toggle_into_config(?string $rawToolsConfig, string $toolSlug, bool $enabled): array
{
    $catalog = system_tools_catalog();
    $slug = strtolower(trim($toolSlug));
    if (!isset($catalog[$slug])) {
        return ['ok' => false, 'error' => 'Unknown system tool slug.'];
    }

    $decoded = [];
    if ($rawToolsConfig !== null && trim($rawToolsConfig) !== '') {
        $decoded = json_decode($rawToolsConfig, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded) || (count($decoded) > 0 && array_is_list($decoded))) {
            return ['ok' => false, 'error' => 'Existing tools_config JSON is malformed; refusing to overwrite.'];
        }
    }

    $systemTools = [];
    if (isset($decoded['system_tools'])) {
        if (!is_array($decoded['system_tools'])) {
            return ['ok' => false, 'error' => 'Existing tools_config.system_tools is malformed; refusing to overwrite.'];
        }
        foreach ($decoded['system_tools'] as $k => $v) {
            if (isset($catalog[$k])) {
                $systemTools[$k] = (bool) $v;
            }
        }
    }

    $systemTools[$slug] = $enabled;
    $decoded['system_tools'] = $systemTools;

    $json = json_encode($decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        return ['ok' => false, 'error' => 'Failed to encode tools_config JSON.'];
    }

    return ['ok' => true, 'tools_config' => $decoded, 'json' => $json];
}

function is_tool_definition_allowed_for_mode(string $category, array $executionConfig, string $toolSlug, string $agentMode): bool
{
    if ($category === 'builtin') {
        return false;
    }
    if (is_reserved_system_tool_slug($toolSlug)) {
        return false;
    }
    return true;
}

/**
 * Check if an App Store preset is visible/installable in the active assistant mode.
 */
function app_store_preset_allowed_for_mode(array $preset, string $agentMode): bool
{
    $mode = normalize_tool_agent_mode($agentMode);

    if (($preset['category'] ?? '') === 'builtin') {
        $handler = (string) ($preset['execution_config']['handler'] ?? ($preset['slug'] ?? ''));
        if (!is_builtin_handler_allowed_for_mode($handler, $mode)) {
            return false;
        }
    }

    if (isset($preset['agent_modes']) && is_array($preset['agent_modes'])) {
        return in_array($mode, $preset['agent_modes'], true);
    }

    return true;
}
