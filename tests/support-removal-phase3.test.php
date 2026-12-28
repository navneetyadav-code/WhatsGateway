<?php

declare(strict_types=1);

/**
 * Customer Support removal, Phase 3 regression guard (UI/API/campaigns):
 * - Sidebar/navbar/layout carry no Customer Support entries, escalation
 *   banner, or global-alerts script; Personal/API entries remain.
 * - The Settings Customer Support card is still present (hard constraint).
 * - Support pages, data loaders, assets, and API endpoints are deleted and
 *   referenced nowhere in surviving code.
 * - Router has no campaign/knowledge/escalation/support-save handlers;
 *   unknown/removed page routes fall back to the dashboard (no 500).
 * - No surviving code references campaigns / ai_knowledge_chunks /
 *   chat_escalations / chat_feedback (tables drop in Phase 4).
 */

function phase3_assert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$root = dirname(__DIR__);
echo "Running Support Removal Phase 3 Suite...\n";

$read = static fn (string $rel): string => (string) file_get_contents($root . '/' . $rel);

// 1. Sidebar: no support group/entries; personal + API entries remain.
$sidebar = $read('src/pages/components/sidebar.php');
foreach (['Customer Support', 'Live Chat', 'Knowledge Base', 'Escalations', 'Customer Feedback',
          'live-chat', 'support-bot', 'knowledge', 'escalations', 'feedback',
          "'page' => 'campaigns'", 'customer_support', 'isSupportMode'] as $gone) {
    phase3_assert(!str_contains($sidebar, $gone), "Sidebar must not contain '{$gone}'");
}
phase3_assert(str_contains($sidebar, "'page' => 'crm-campaigns'"), 'Sidebar CRM Campaigns page present (Phase 3, not support)');
$enCatalog = $read('src/lang/en.php');
foreach (['Personal Assistant', 'AI & Email', 'Connectors', 'Custom Tools',
          'Tools Store', 'Memory & Instructions', 'API Keys', 'Settings'] as $kept) {
    phase3_assert(str_contains($enCatalog, $kept), "English catalog must keep '{$kept}'");
}
phase3_assert(str_contains($sidebar, 'personal-assistant'), "Sidebar must keep 'personal-assistant'");

// 2. Navbar + layout: no support labels, banner, or global alerts.
$navbar = $read('src/pages/components/navbar.php');
foreach (['Live Chat', 'Knowledge Base', 'Escalations', 'Campaigns', 'Customer Support', 'Customer Feedback'] as $gone) {
    phase3_assert(!str_contains($navbar, $gone), "Navbar must not contain '{$gone}'");
}
$layout = $read('src/pages/layout.php');
foreach (['globalEscalationBanner', 'global-alerts.js', 'live-chat', 'Urgent Escalation'] as $gone) {
    phase3_assert(!str_contains($layout, $gone), "Layout must not contain '{$gone}'");
}

// 3. HARD CONSTRAINT: Settings Customer Support card still present.
$settings = $read('src/pages/dashboard/settings.php');
phase3_assert(str_contains($settings, 'Option 3: CRM'), 'Settings CRM card replaces Customer Support');
phase3_assert(str_contains($settings, 'name="workspace_mode" value="crm"'), 'Settings CRM radio present');
phase3_assert(str_contains($settings, 'Customer inbox with tags, notes and assignment, plus REST API. Personal Assistant is off.'), 'Settings CRM card copy');

// 4. Deleted files stay deleted.
$deleted = [
    'src/pages/dashboard/support-bot.php', 'src/pages/dashboard/knowledge.php',
    'src/pages/dashboard/escalations.php', 'src/pages/dashboard/feedback.php',
    'src/pages/dashboard/live-chat.php', 'src/pages/dashboard/campaigns.php',
    'src/pages/dashboard/chatbot.php',
    'src/data/dashboard/support-bot.data.php', 'src/data/dashboard/knowledge.data.php',
    'src/data/dashboard/escalations.data.php', 'src/data/dashboard/feedback.data.php',
    'src/data/dashboard/live-chat.data.php', 'src/data/dashboard/campaigns.data.php',
    'public/assets/live-chat.js', 'public/assets/global-alerts.js',
    'public/api/chat/escalations.php', 'public/api/chat/switch-mode.php',
    'scripts/insert_coaching_knowledge.mjs', 'scripts/test_api_switch_mode.php',
];
foreach ($deleted as $rel) {
    phase3_assert(!file_exists($root . '/' . $rel), "{$rel} must be deleted");
}
// chatbot.data.php is the shared personal-assistant loader and stays.
phase3_assert(file_exists($root . '/src/data/dashboard/chatbot.data.php'), 'chatbot.data.php shared loader must remain');
phase3_assert(file_exists($root . '/src/lib/Support.php'), 'src/lib/Support.php helper library must remain');

// 5. Router + dispatcher: no support handlers/sections; removed routes
//    fall back to the dashboard instead of erroring.
$index = $read('public/index.php');
foreach (['campaign-create', 'campaign-pause', 'campaign-resume', 'campaign-cancel',
          'campaign-resend', 'campaign-test-send', 'ai-knowledge-create', 'ai-knowledge-delete',
          'ai-knowledge-update', 'escalation-resolve', 'support_internal_prompt'] as $gone) {
    phase3_assert(!str_contains($index, $gone), "index.php must not contain '{$gone}'");
}
foreach (['personal-assistant', 'ai-agent-save', 'settings-workspace-mode', 'onboarding-save', 'api-key-rotate'] as $kept) {
    phase3_assert(str_contains($index, $kept), "index.php must keep '{$kept}'");
}
$dispatcher = $read('src/pages/dashboard.php');
foreach (['live-chat', 'support-bot', 'knowledge', 'escalations', 'feedback', 'campaigns'] as $gone) {
    phase3_assert(!str_contains($dispatcher, "'{$gone}'"), "Dispatcher must not contain '{$gone}' section");
}
phase3_assert(
    str_contains($dispatcher, "if (!isset(\$sections[\$section])) {\n    \$section = 'dashboard';"),
    'Unknown/removed page routes fall back to the dashboard'
);

// 6. No surviving code references the Phase-4 drop tables.
$scanDirs = ['src', 'public', 'config', 'scripts'];
$needles = ['ai_knowledge_chunks', 'chat_escalations', 'chat_feedback'];
foreach ($scanDirs as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir));
    foreach ($it as $file) {
        if (!$file->isFile()) {
            continue;
        }
        $path = $file->getPathname();
        if (!preg_match('/\.(php|js|mjs|json)$/', $path)) {
            continue;
        }
        $src = (string) file_get_contents($path);
        foreach ($needles as $needle) {
            phase3_assert(!str_contains($src, $needle), "{$path} must not reference {$needle}");
        }
        phase3_assert(
            !preg_match('/\b(FROM|INTO|UPDATE|JOIN)\s+campaigns\b/', $src),
            "{$path} must not query the campaigns table"
        );
    }
}
foreach (glob($root . '/worker/*.mjs') ?: [] as $path) {
    $src = (string) file_get_contents($path);
    foreach ($needles as $needle) {
        phase3_assert(!str_contains($src, $needle), "{$path} must not reference {$needle}");
    }
    phase3_assert(!preg_match('/\b(FROM|INTO|UPDATE|JOIN)\s+campaigns\b/', $src), "{$path} must not query campaigns");
}

// 7. Shared chat APIs: support parts removed, personal history APIs remain.
$close = $read('public/api/chat/close.php');
phase3_assert(!str_contains($close, 'feedbackPrompt'), 'close.php must not send a feedback prompt');
phase3_assert(!str_contains($close, 'awaiting_feedback = 1'), 'close.php must never await feedback');
$conversations = $read('public/api/chat/conversations.php');
phase3_assert(!str_contains($conversations, 'active_escalations_count'), 'conversations.php must not report escalation counts');
$enhance = $read('public/api/chat/enhance-prompt.php');
phase3_assert(!str_contains($enhance, 'Customer Support Assistant'), 'enhance-prompt.php support branch must be removed');
phase3_assert(str_contains($enhance, 'Personal Assistant'), 'enhance-prompt.php personal branch must remain');
foreach (['messages.php', 'send.php', 'conversations.php', 'close.php', 'toggle-bot.php'] as $kept) {
    phase3_assert(file_exists($root . '/public/api/chat/' . $kept), "public/api/chat/{$kept} must remain");
}

echo "Support Removal Phase 3 Suite: all assertions passed.\n";
