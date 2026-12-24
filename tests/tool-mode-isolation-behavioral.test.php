<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/lib/Support.php';
require_once dirname(__DIR__) . '/src/lib/ToolIsolation.php';

function assert_true(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

echo "Running behavioral PHP Personal vs Support tool isolation tests...\n";

// 1. Built-in tool category rejection
assert_true(
    is_tool_definition_allowed_for_mode('builtin', ['handler' => 'escalate_to_human'], 'escalate_to_human', 'personal') === false,
    'Built-in tools are rejected in personal mode'
);
assert_true(
    is_tool_definition_allowed_for_mode('builtin', ['handler' => 'notify_owner'], 'notify_owner', 'support') === false,
    'Built-in tools are rejected in support mode'
);
assert_true(
    is_tool_definition_allowed_for_mode('builtin', ['handler' => 'web_search'], 'web_search', 'personal') === false,
    'All built-in tools are rejected after removal'
);
assert_true(
    is_tool_definition_allowed_for_mode('rest_api', ['method' => 'GET', 'url' => 'https://example.com'], 'my_tool', 'personal') === true,
    'Custom REST API allowed in personal mode'
);

// 3. Strict mode assertion
$invalidCaught = false;
try {
    assert_valid_tool_agent_mode('both');
} catch (InvalidArgumentException) {
    $invalidCaught = true;
}
assert_true($invalidCaught, 'assert_valid_tool_agent_mode rejects non-isolated mode values');

// 4. SQLite behavioral isolation & App Store preset filtering
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, workspace_mode TEXT)');
$pdo->exec('CREATE TABLE ai_agent_settings (user_id INTEGER PRIMARY KEY, agent_mode TEXT)');
$pdo->exec(
    'CREATE TABLE ai_custom_tools (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        agent_mode TEXT NOT NULL,
        tool_slug TEXT NOT NULL,
        display_name TEXT NOT NULL,
        category TEXT NOT NULL,
        description TEXT NOT NULL,
        parameters_schema TEXT NOT NULL,
        execution_config TEXT NOT NULL,
        rbac_roles TEXT NOT NULL,
        is_active INTEGER NOT NULL DEFAULT 1
    )'
);

$pdo->exec("INSERT INTO users (id, workspace_mode) VALUES (1, 'personal')");
$pdo->exec("INSERT INTO ai_agent_settings (user_id, agent_mode) VALUES (1, 'personal')");
assert_true(resolve_user_active_agent_mode(1, $pdo) === 'personal', 'Resolves personal mode from ai_agent_settings');

// Insert one personal tool and one support tool for the same user
$pdo->exec("INSERT INTO ai_custom_tools (user_id, agent_mode, tool_slug, display_name, category, description, parameters_schema, execution_config, rbac_roles, is_active) VALUES (1, 'personal', 'my_calendar', 'My Calendar', 'rest_api', 'Personal calendar', '{}', '{}', '[\"admin\"]', 1)");
$pdo->exec("INSERT INTO ai_custom_tools (user_id, agent_mode, tool_slug, display_name, category, description, parameters_schema, execution_config, rbac_roles, is_active) VALUES (1, 'support', 'order_lookup', 'Order Lookup', 'rest_api', 'Support order lookup', '{}', '{}', '[\"guest\",\"admin\"]', 1)");

// Query in personal mode must only see my_calendar
$personalStmt = $pdo->prepare('SELECT tool_slug FROM ai_custom_tools WHERE user_id = ? AND agent_mode = ?');
$personalStmt->execute([1, 'personal']);
$personalSlugs = $personalStmt->fetchAll(PDO::FETCH_COLUMN);
assert_true($personalSlugs === ['my_calendar'], 'Personal mode sees only personal tools');

// Customer Support mode is removed: a stored support value resolves to
// personal, and legacy support-keyed tools stay unreachable (never shown
// as personal tools).
$pdo->exec("UPDATE ai_agent_settings SET agent_mode = 'support' WHERE user_id = 1");
assert_true(resolve_user_active_agent_mode(1, $pdo) === 'personal', 'Stored support mode resolves to personal, never support');
assert_true(normalize_tool_agent_mode('support') === 'personal', 'normalize maps support to personal');
assert_true(normalize_tool_agent_mode('garbage') === 'personal', 'normalize maps unknown values to personal');
assert_true(normalize_tool_agent_mode(null) === 'personal', 'normalize maps missing values to personal');
assert_true(TOOL_AGENT_MODES === ['personal'], 'Personal is the only tool agent mode');
$supportRejected = false;
try {
    assert_valid_tool_agent_mode('support');
} catch (InvalidArgumentException) {
    $supportRejected = true;
}
assert_true($supportRejected, 'assert_valid_tool_agent_mode rejects the removed support mode');
$resolvedStmt = $pdo->prepare('SELECT tool_slug FROM ai_custom_tools WHERE user_id = ? AND agent_mode = ?');
$resolvedStmt->execute([1, resolve_user_active_agent_mode(1, $pdo)]);
$resolvedSlugs = $resolvedStmt->fetchAll(PDO::FETCH_COLUMN);
assert_true($resolvedSlugs === ['my_calendar'], 'Legacy support tools are unreachable, not personal-visible');

// 5. App Store preset filtering (personal only; a stale support value maps to personal)
$user = ['id' => 1];
$agentMode = 'personal';
require dirname(__DIR__) . '/src/data/dashboard/app-store.data.php';
$personalPresetSlugs = array_column($appStorePresets, 'slug');
assert_true(!in_array('escalate_to_human', $personalPresetSlugs, true), 'escalate_to_human removed from App Store');
assert_true(!in_array('draft_email', $personalPresetSlugs, true), 'draft_email removed from App Store');
assert_true(in_array('get_weather', $personalPresetSlugs, true), 'REST API preset get_weather visible in personal App Store');

unset($appStorePresets);
$agentMode = 'support';
require dirname(__DIR__) . '/src/data/dashboard/app-store.data.php';
$supportPresetSlugs = array_column($appStorePresets, 'slug');
assert_true(!in_array('escalate_to_human', $supportPresetSlugs, true), 'escalate_to_human removed from App Store');
assert_true(!in_array('draft_email', $supportPresetSlugs, true), 'draft_email removed from App Store');
assert_true($supportPresetSlugs === $personalPresetSlugs, 'Stale support value sees exactly the personal App Store, nothing support-only');

echo "All behavioral PHP Personal vs Support tool isolation tests passed!\n";
