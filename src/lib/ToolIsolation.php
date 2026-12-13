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
 * Determine whether a built-in handler is permitted in the given assistant mode.
 */
function is_builtin_handler_allowed_for_mode(string $handler, string $agentMode): bool
{
    $mode = normalize_tool_agent_mode($agentMode);
    $cleanHandler = strtolower(trim($handler));

    // Support-only built-ins
    if ($cleanHandler === 'escalate_to_human') {
        return $mode === 'support';
    }

    // Personal-only built-ins
    if ($cleanHandler === 'notify_owner') {
        return $mode === 'personal';
    }

    return true;
}

/**
 * Validate whether a tool definition (create/update/import) is allowed in the target mode.
 */
function is_tool_definition_allowed_for_mode(string $category, array $executionConfig, string $toolSlug, string $agentMode): bool
{
    if ($category === 'builtin') {
        $handler = (string) ($executionConfig['handler'] ?? $toolSlug);
        return is_builtin_handler_allowed_for_mode($handler, $agentMode);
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
