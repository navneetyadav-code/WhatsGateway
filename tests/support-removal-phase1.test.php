<?php

declare(strict_types=1);

/**
 * Customer Support removal, Phase 1 regression guard:
 * - No Phase-1 file defaults any mode to 'support'.
 * - Onboarding offers only personal/api_only; support maps to api_only.
 * - Tool mode resolution can never select support, and legacy support-keyed
 *   tools stay unreachable rather than becoming personal-visible.
 * - Migration 052 maps existing support users to api_only/disabled-personal
 *   and changes the column defaults.
 */

function phase1_assert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$root = dirname(__DIR__);
echo "Running Support Removal Phase 1 Suite...\n";

// 1. No support defaults in Phase-1 files. Comparisons against the legacy
//    value (=== 'support') are allowed; defaults/assignments are not.
$phase1Files = [
    'src/lib/DashboardContext.php',
    'src/lib/ToolIsolation.php',
    'src/lib/Onboarding.php',
    'src/lib/Auth.php',
    'src/data/dashboard/settings.data.php',
    'src/data/dashboard/memory.data.php',
    'public/api/credentials/save-ai-key.php',
    'src/pages/onboarding.php',
];
$defaultPatterns = [
    '/\?\?\s*\'support\'/' => "null-coalescing default to 'support'",
    '/\?:\s*\'support\'/' => "elvis default to 'support'",
    '/=>\s*\'support\'/' => "array value 'support'",
    '/(?<![=!<>])=(?!=)\s*\'support\'\s*;/' => "assignment of 'support'",
    '/"support"/' => 'double-quoted "support" literal',
    "/'personal', 'support'/" => "mode list still containing 'support'",
    "/'support', 'personal'/" => "mode list still containing 'support'",
];
foreach ($phase1Files as $relative) {
    $source = (string) file_get_contents($root . '/' . $relative);
    phase1_assert($source !== '', "{$relative} must exist and be readable");
    foreach ($defaultPatterns as $pattern => $label) {
        phase1_assert(
            !preg_match($pattern, $source),
            "{$relative} must not contain a {$label}"
        );
    }
}

// public/index.php is shared with later phases, so guard only the two
// Phase-1 handlers: ai-agent-save and settings-workspace-mode.
$indexSource = (string) file_get_contents($root . '/public/index.php');
$handlerSlice = static function (string $startMarker, string $endMarker) use ($indexSource): string {
    $start = strpos($indexSource, $startMarker);
    $end = strpos($indexSource, $endMarker);
    phase1_assert($start !== false && $end !== false && $end > $start, "handler {$startMarker} must exist");
    return substr($indexSource, (int) $start, (int) $end - (int) $start);
};
$aiAgentSave = $handlerSlice("if (\$page === 'ai-agent-save'", "if (\$page === 'custom-tool-save'");
$workspaceModeSave = $handlerSlice("if (\$page === 'settings-workspace-mode'", "if (\$page === 'onboarding-save'");
foreach (['ai-agent-save' => $aiAgentSave, 'settings-workspace-mode' => $workspaceModeSave] as $name => $slice) {
    foreach ($defaultPatterns as $pattern => $label) {
        phase1_assert(!preg_match($pattern, $slice), "{$name} must not contain a {$label}");
    }
}
phase1_assert(str_contains($workspaceModeSave, "?? 'api_only'"), 'workspace-mode handler defaults missing input to api_only');
phase1_assert(
    !str_contains($aiAgentSave, 'support'),
    'ai-agent-save has no support form handling (Phase 3)'
);
phase1_assert(
    str_contains($aiAgentSave, "\$agentMode = 'personal'"),
    'ai-agent-save always saves the personal agent mode'
);

// save-ai-key must never auto-enable auto-replies.
$saveAiKey = (string) file_get_contents($root . '/public/api/credentials/save-ai-key.php');
phase1_assert(
    !str_contains($saveAiKey, 'enabled = 1') && !str_contains($saveAiKey, 'auto_reply_enabled = 1'),
    'save-ai-key must not auto-enable the agent'
);

// 2. Behaviour: onboarding modes and mapping.
require_once $root . '/src/lib/Onboarding.php';
phase1_assert(ONBOARDING_MODES === ['personal', 'crm', 'api_only'], 'Onboarding modes exclude support, include crm');
phase1_assert(onboarding_resolve_mode('support', false) === 'api_only', 'Support submission maps to api_only');
phase1_assert(onboarding_resolve_mode('support', true, 'support') === 'api_only', 'Support on skip maps to api_only');
phase1_assert(onboarding_resolve_mode(null, true) === 'api_only', 'Skip defaults to api_only');
$supportFlags = onboarding_agent_flags('support');
phase1_assert(
    $supportFlags === ['agent_mode' => 'personal', 'enabled' => 0, 'auto_reply_enabled' => 0],
    'Legacy support value parks the agent disabled on personal'
);

// 3. Behaviour: tool isolation and dashboard context defaults.
require_once $root . '/src/lib/ToolIsolation.php';
phase1_assert(TOOL_AGENT_MODES === ['personal'], 'Personal is the only tool agent mode');
phase1_assert(normalize_tool_agent_mode('support') === 'personal', 'normalize maps support to personal');
phase1_assert(normalize_tool_agent_mode('unknown') === 'personal', 'normalize maps unknown to personal');
phase1_assert(normalize_tool_agent_mode(null) === 'personal', 'normalize maps null to personal');
$supportRejected = false;
try {
    assert_valid_tool_agent_mode('support');
} catch (InvalidArgumentException) {
    $supportRejected = true;
}
phase1_assert($supportRejected, 'Explicit support tool mode is rejected');

require_once $root . '/src/lib/DashboardContext.php';
$guest = DashboardContext::forUser(null);
phase1_assert($guest['workspaceMode'] === 'api_only', 'Guest workspace mode is api_only');
phase1_assert($guest['agentMode'] === 'personal', 'Guest agent mode is personal');
phase1_assert($guest['isSupportMode'] === false && $guest['isApiOnly'] === true, 'Guest is never in support mode');

// 4. Migration 052 exists with the data mapping and new defaults, and is
//    picked up by the glob-based migrator (migrations/*.sql, sorted).
$migrationPath = $root . '/migrations/052_remove_customer_support_mode.sql';
phase1_assert(is_file($migrationPath), 'Migration 052 must exist');
$migration = (string) file_get_contents($migrationPath);
foreach ([
    "SET `workspace_mode` = 'api_only'" => 'support workspaces map to api_only',
    "WHERE `workspace_mode` = 'support'" => 'workspace mapping targets support rows',
    "SET `agent_mode` = 'personal', `enabled` = 0, `auto_reply_enabled` = 0" => 'support agents park disabled on personal',
    "WHERE `agent_mode` = 'support'" => 'agent mapping targets support rows',
    "DEFAULT 'api_only'" => 'workspace_mode default becomes api_only',
    "DEFAULT 'personal'" => 'agent_mode defaults become personal',
] as $needle => $label) {
    phase1_assert(str_contains($migration, $needle), "Migration 052: {$label}");
}
$migrationFiles = glob($root . '/migrations/*.sql') ?: [];
sort($migrationFiles);
phase1_assert(
    in_array($migrationPath, $migrationFiles, true),
    'Migration 052 is in the migrator glob set'
);

echo "Support Removal Phase 1 Suite: all assertions passed.\n";
