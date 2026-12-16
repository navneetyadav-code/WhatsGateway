<?php
declare(strict_types=1);

/**
 * WhatsGateway Modular Dashboard Dispatcher
 *
 * Decomposes monolithic dashboard into isolated data providers (src/data/dashboard/)
 * and view partials (src/pages/dashboard/) with lazy execution.
 *
 * Modular Subviews:
 * - overview:  src/pages/dashboard/overview.php
 * - live-chat: src/pages/dashboard/live-chat.php
 * - message:   src/pages/dashboard/message.php
 * - device:    src/pages/dashboard/device.php
 * - queue:     src/pages/dashboard/queue.php
 * - api-keys:  src/pages/dashboard/api-keys.php
 * - contacts:  src/pages/dashboard/contacts.php
 * - campaigns: src/pages/dashboard/campaigns.php
 * - webhooks:  src/pages/dashboard/webhooks.php
 * - audit:     src/pages/dashboard/audit.php
 * - chatbot:   src/pages/dashboard/chatbot.php
 */

$user = $user ?? require_auth();
$pdo = Database::pdo();
$ctx = DashboardContext::forUser($user);
$agentMode = $ctx['agentMode'];
$workspaceMode = $ctx['workspaceMode'];
$isPersonalMode = $ctx['isPersonalMode'];
$isApiOnly = $ctx['isApiOnly'];
$isSupportMode = $ctx['isSupportMode'];
$section = (string) ($page ?? ($_GET['page'] ?? 'dashboard'));

// REST API & Webhooks Only Guard: Redirect away if user visits AI or live chat pages
if ($isApiOnly && in_array($section, ['live-chat', 'chatbot', 'ai-agent', 'support-bot', 'personal-assistant', 'knowledge', 'escalations', 'feedback', 'rules', 'tools', 'connectors', 'memory', 'app-store', 'presets', 'ai-credentials', 'ai-keys', 'campaigns', 'bot-activity'], true)) {
    flash('info', 'AI Agent Studio and Live Chat are disabled in REST API & Webhooks mode. You can switch your workspace mode in Settings.');
    redirect_to('index.php?page=api-keys');
}

// Personal Assistant Mode Guard: Redirect away if user directly visits Support Bot pages
if ($isPersonalMode && in_array($section, ['live-chat', 'knowledge', 'escalations'], true)) {
    flash('info', 'Company Knowledge Base, Live Chat, and Escalation Alarms are disabled while in Personal Assistant Mode.');
    redirect_to('index.php?page=chatbot');
}

// Backward compatibility: gracefully map legacy ?page=chatbot&tab=... to separate dedicated pages
if ($section === 'chatbot' && !empty($_GET['tab'])) {
    $tab = trim((string) $_GET['tab']);
    if ($tab === 'knowledge') {
        $section = 'knowledge';
    } elseif ($tab === 'tools') {
        $section = 'tools';
    } elseif ($tab === 'escalations') {
        $section = 'escalations';
    } elseif ($tab === 'presets' || $tab === 'app-store') {
        $section = 'app-store';
    }
}
$pdo = Database::pdo();

// Section registry mapping route keys to data loaders and isolated view partials
$sections = [
    'dashboard' => ['data' => 'overview.data.php',  'view' => 'overview.php'],
    'live-chat' => ['data' => 'live-chat.data.php', 'view' => 'live-chat.php'],
    'message'   => ['data' => 'message.data.php',   'view' => 'message.php'],
    'groups'    => ['data' => 'groups.data.php',    'view' => 'groups.php'],
    'device'    => ['data' => 'device.data.php',    'view' => 'device.php'],
    'queue'     => ['data' => 'queue.data.php',     'view' => 'queue.php'],
    'api-keys'  => ['data' => 'api-keys.data.php',  'view' => 'api-keys.php'],
    'contacts'  => ['data' => 'contacts.data.php',  'view' => 'contacts.php'],
    'feedback'  => ['data' => 'feedback.data.php',  'view' => 'feedback.php'],
    'campaigns' => ['data' => 'campaigns.data.php', 'view' => 'campaigns.php'],
    'webhooks'  => ['data' => 'webhooks.data.php',  'view' => 'webhooks.php'],
    'audit'     => ['data' => 'audit.data.php',     'view' => 'audit.php'],
    'bot-activity' => ['data' => 'bot-activity.data.php', 'view' => 'bot-activity.php'],
    'chatbot'            => ['data' => ($isPersonalMode ? 'personal-assistant.data.php' : 'support-bot.data.php'), 'view' => ($isPersonalMode ? 'personal-assistant.php' : 'support-bot.php')],
    'ai-agent'           => ['data' => ($isPersonalMode ? 'personal-assistant.data.php' : 'support-bot.data.php'), 'view' => ($isPersonalMode ? 'personal-assistant.php' : 'support-bot.php')],
    'support-bot'        => ['data' => 'support-bot.data.php', 'view' => 'support-bot.php'],
    'personal-assistant' => ['data' => 'personal-assistant.data.php', 'view' => 'personal-assistant.php'],
    'knowledge'   => ['data' => 'knowledge.data.php',   'view' => 'knowledge.php'],
    'tools'       => ['data' => 'tools.data.php',       'view' => 'tools.php'],
    'connectors'  => ['data' => 'connectors.data.php',  'view' => 'connectors.php'],
    'app-store'   => ['data' => 'app-store.data.php',   'view' => 'app-store.php'],
    'presets'     => ['data' => 'app-store.data.php',   'view' => 'app-store.php'],
    'escalations' => ['data' => 'escalations.data.php', 'view' => 'escalations.php'],
    'rules'     => ['data' => 'rules.data.php',     'view' => 'rules.php'],
    'keyword-rules' => ['data' => 'rules.data.php', 'view' => 'rules.php'],
    'ai-credentials' => ['data' => 'ai-credentials.data.php', 'view' => 'ai-credentials.php'],
    'ai-keys'        => ['data' => 'ai-credentials.data.php', 'view' => 'ai-credentials.php'],
    'memory'         => ['data' => 'memory.data.php',         'view' => 'memory.php'],
    'training'       => ['data' => 'memory.data.php',         'view' => 'memory.php'],
    'settings'       => ['data' => 'settings.data.php',       'view' => 'settings.php'],
];

if (!isset($sections[$section])) {
    $section = 'dashboard';
}

// 1. Lazy load ONLY the data needed for the requested section
require_once dirname(__DIR__) . '/data/dashboard/' . $sections[$section]['data'];

if (!function_exists('page_header')) {
    function page_header(string $title, string $subtitle): void
    {
        ?>
        <div class="page-title overview-title">
            <div>
                <h1><?= e($title) ?></h1>
                <p class="muted"><?= e($subtitle) ?></p>
            </div>
        </div>
        <?php
    }
}
?>
<section class="dashboard <?= $section === 'live-chat' ? 'h-full flex flex-col min-h-0' : '' ?>" data-session-page="1">
    <?php require __DIR__ . '/dashboard/' . $sections[$section]['view']; ?>
</section>
<script src="<?= e(base_url('assets/wa-studio.js')) ?>?v=<?= @filemtime(dirname(__DIR__, 2) . '/public/assets/wa-studio.js') ?: 1 ?>"></script>
<script src="<?= e(base_url('assets/dashboard.js')) ?>?v=<?= @filemtime(dirname(__DIR__, 2) . '/public/assets/dashboard.js') ?: 1 ?>"></script>
