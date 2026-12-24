<?php

declare(strict_types=1);

/**
 * Tool Isolation Policy
 *
 * Customer Support mode is removed (Phase 1): 'personal' is the only agent
 * mode. Legacy tools keyed agent_mode='support' stay in the database but are
 * unreachable, because every lookup resolves to 'personal' and no query ever
 * asks for 'support' rows again. They are never re-labelled personal.
 */

const TOOL_AGENT_MODES = ['personal'];

/**
 * Normalize an agent mode string. Unknown and legacy 'support' values map to
 * 'personal' so mode resolution can never select the removed support mode.
 */
function normalize_tool_agent_mode(?string $mode): string
{
    return 'personal';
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
        throw new InvalidArgumentException("Invalid tool agent_mode '{$mode}'. Must be 'personal'.");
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

    return 'personal';
}

/**
 * Validate whether a tool definition (create/update/import) is allowed in the target mode.
 * Built-in tools have been removed; only external tool categories are permitted.
 */
function load_shared_system_tools_catalog_data(): array
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }

    $path = dirname(__DIR__, 2) . '/config/system_tools_catalog.json';
    $raw = is_file($path) ? file_get_contents($path) : false;
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($decoded) || !is_array($decoded['tools'] ?? null)) {
        throw new RuntimeException('Shared system tools catalog config/system_tools_catalog.json is missing or invalid.');
    }

    $cached = $decoded;
    return $cached;
}

function reserved_system_tool_slugs(): array
{
    $data = load_shared_system_tools_catalog_data();
    $slugs = array_keys(system_tools_catalog());
    foreach (($data['reserved_only_slugs'] ?? []) as $extra) {
        if (is_string($extra) && $extra !== '' && !in_array($extra, $slugs, true)) {
            $slugs[] = $extra;
        }
    }
    return $slugs;
}

function is_reserved_system_tool_slug(string $toolSlug): bool
{
    return in_array(strtolower(trim($toolSlug)), reserved_system_tool_slugs(), true);
}

/**
 * Authoritative PHP read-only metadata loaded from config/system_tools_catalog.json.
 * Security attributes (agent_mode, rbac_roles, requires_confirmation) are never editable from UI/API.
 */
function system_tools_catalog(): array
{
    $data = load_shared_system_tools_catalog_data();
    $catalog = [];
    foreach ($data['tools'] as $entry) {
        if (!is_array($entry) || empty($entry['tool_slug'])) {
            continue;
        }
        $slug = (string) $entry['tool_slug'];
        $catalog[$slug] = $entry;
    }
    return $catalog;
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
