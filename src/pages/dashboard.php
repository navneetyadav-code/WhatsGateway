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
 * - message:   src/pages/dashboard/message.php
 * - device:    src/pages/dashboard/device.php
 * - queue:     src/pages/dashboard/queue.php
 * - api-keys:  src/pages/dashboard/api-keys.php
 * - contacts:  src/pages/dashboard/contacts.php
 * - webhooks:  src/pages/dashboard/webhooks.php
 * - audit:     src/pages/dashboard/audit.php
 * - personal-assistant: src/pages/dashboard/personal-assistant.php
 */

$user = $user ?? require_auth();
$pdo = Database::pdo();
$ctx = DashboardContext::forUser($user);
$agentMode = $ctx['agentMode'];
$workspaceMode = $ctx['workspaceMode'];
$isPersonalMode = $ctx['isPersonalMode'];
$isApiOnly = $ctx['isApiOnly'];
$section = (string) ($page ?? ($_GET['page'] ?? 'dashboard'));

// Assistant pages only in Personal mode (CRM/API modes: assistant off,
// REST API core stays on). CRM pages gate themselves by mode.
if (!$isPersonalMode && in_array($section, ['chatbot', 'ai-agent', 'personal-assistant', 'tools', 'connectors', 'memory', 'app-store', 'presets', 'ai-credentials', 'ai-keys', 'bot-activity'], true)) {
    flash('info', 'Personal Assistant is off in this workspace mode. You can switch your workspace mode in Settings.');
    redirect_to('index.php?page=api-keys');
}

// Backward compatibility: gracefully map legacy ?page=chatbot&tab=... to separate dedicated pages
if ($section === 'chatbot' && !empty($_GET['tab'])) {
    $tab = trim((string) $_GET['tab']);
    if ($tab === 'tools') {
        $section = 'tools';
    } elseif ($tab === 'presets' || $tab === 'app-store') {
        $section = 'app-store';
    }
}
$pdo = Database::pdo();

// Section registry mapping route keys to data loaders and isolated view partials
$sections = [
    'dashboard' => ['data' => 'overview.data.php',  'view' => 'overview.php'],
    'message'   => ['data' => 'message.data.php',   'view' => 'message.php'],
    'groups'    => ['data' => 'groups.data.php',    'view' => 'groups.php'],
    'device'    => ['data' => 'device.data.php',    'view' => 'device.php'],
    'queue'     => ['data' => 'queue.data.php',     'view' => 'queue.php'],
    'api-keys'  => ['data' => 'api-keys.data.php',  'view' => 'api-keys.php'],
    'contacts'  => ['data' => 'contacts.data.php',  'view' => 'contacts.php'],
    'webhooks'  => ['data' => 'webhooks.data.php',  'view' => 'webhooks.php'],
    'audit'     => ['data' => 'audit.data.php',     'view' => 'audit.php'],
    'bot-activity' => ['data' => 'bot-activity.data.php', 'view' => 'bot-activity.php'],
    'chatbot'            => ['data' => 'personal-assistant.data.php', 'view' => 'personal-assistant.php'],
    'ai-agent'           => ['data' => 'personal-assistant.data.php', 'view' => 'personal-assistant.php'],
    'personal-assistant' => ['data' => 'personal-assistant.data.php', 'view' => 'personal-assistant.php'],
    'tools'       => ['data' => 'tools.data.php',       'view' => 'tools.php'],
    'connectors'  => ['data' => 'connectors.data.php',  'view' => 'connectors.php'],
    'app-store'   => ['data' => 'app-store.data.php',   'view' => 'app-store.php'],
    'presets'     => ['data' => 'app-store.data.php',   'view' => 'app-store.php'],
    'ai-credentials' => ['data' => 'ai-credentials.data.php', 'view' => 'ai-credentials.php'],
    'ai-keys'        => ['data' => 'ai-credentials.data.php', 'view' => 'ai-credentials.php'],
    'memory'         => ['data' => 'memory.data.php',         'view' => 'memory.php'],
    'training'       => ['data' => 'memory.data.php',         'view' => 'memory.php'],
    'settings'       => ['data' => 'settings.data.php',       'view' => 'settings.php'],
    'crm'            => ['data' => 'crm.data.php',            'view' => 'crm.php'],
    'crm-team'       => ['data' => 'crm-team.data.php',       'view' => 'crm-team.php'],
    'crm-deals'      => ['data' => 'crm-deals.data.php',      'view' => 'crm-deals.php'],
    'crm-tasks'      => ['data' => 'crm-tasks.data.php',      'view' => 'crm-tasks.php'],
    'crm-campaigns'  => ['data' => 'crm-campaigns.data.php',  'view' => 'crm-campaigns.php'],
    'crm-reports'    => ['data' => 'crm-reports.data.php',    'view' => 'crm-reports.php'],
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
<section class="dashboard <?= $section === 'crm' ? 'crm-shell flex-1 min-h-0' : '' ?>" data-session-page="1">
    <?php require __DIR__ . '/dashboard/' . $sections[$section]['view']; ?>
</section>
<?php if (!defined('WG_FRAGMENT_REQUEST')): ?>
<script src="<?= e(base_url('assets/wa-studio.js')) ?>?v=<?= @filemtime(dirname(__DIR__, 2) . '/public/assets/wa-studio.js') ?: 1 ?>"></script>
<script src="<?= e(base_url('assets/dashboard.js')) ?>?v=<?= @filemtime(dirname(__DIR__, 2) . '/public/assets/dashboard.js') ?: 1 ?>"></script>
<?php endif; ?>
