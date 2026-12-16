<?php
$pageLabels = [
    'dashboard'   => 'Overview',
    'live-chat'   => 'Live Chat',
    'device'      => 'Device Management',
    'api-keys'    => 'API Keys',
    'queue'       => 'Message Queue',
    'contacts'    => 'Contacts',
    'feedback'    => 'Customer Feedback',
    'message'     => 'New Message',
    'groups'      => 'WhatsApp Groups',
    'chatbot'     => 'AI Agent Studio',
    'ai-agent'    => 'AI Agent Studio',
    'knowledge'   => 'Company Knowledge Base (RAG)',
    'tools'       => 'Installed Tools & RBAC',
    'connectors'  => 'Connectors',
    'app-store'   => 'Tools Store & Presets Catalog',
    'presets'     => 'Tools Store & Presets Catalog',
    'escalations' => 'Escalations & Alarms',
    'rules'       => 'Keyword Trigger Rules',
    'webhooks'    => 'Webhooks',
    'campaigns'   => 'Campaigns',
    'audit'       => 'Audit Logs',
    'bot-activity' => 'Bot Activity',
    'security'    => 'Security',
    'ai-credentials' => 'AI Provider Keys & Routing',
    'ai-keys'        => 'AI Provider Keys & Routing',
    'memory'         => 'AI Memory & Smart Training',
    'training'       => 'AI Memory & Smart Training',
    'settings'       => 'Settings',
    'personal-assistant' => 'Personal Assistant',
    'support-bot'    => 'Customer Support',
    'keyword-rules'  => 'Keyword Replies',
    'docs'           => 'API Docs',
    'onboarding'     => 'Setup',
];
$title = $pageLabels[$page ?? ($_GET['page'] ?? 'dashboard')] ?? 'Overview';
?>
<!-- Top Navbar -->
<header class="h-[68px] bg-white/95 backdrop-blur-md border-b border-slate-200/80 flex items-center justify-between px-4 sm:px-6 lg:px-8 shrink-0 z-20 sticky top-0">
    <div class="flex items-center gap-2.5">
        <!-- Mobile navigation drawer toggle -->
        <button id="openSidebar" type="button" class="md:hidden inline-flex items-center justify-center min-w-[44px] min-h-[44px] -ml-1.5 text-slate-500 hover:text-slate-900 p-2 rounded-lg hover:bg-slate-100 transition-colors cursor-pointer touch-manipulation" aria-label="Open navigation" title="Open navigation">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.6" d="M4 6h16M4 12h16M4 18h16"></path></svg>
        </button>

        <!-- Current View Title / Breadcrumb -->
        <div class="flex items-center gap-2">
            <span class="text-[14px] sm:text-[15px] font-semibold text-slate-800 tracking-[-0.01em]"><?= e($title) ?></span>
        </div>
    </div>

    <div class="flex items-center gap-3">
        <!-- Quick Link: API Docs -->
        <a href="<?= e(base_url('index.php?page=docs')) ?>" class="inline-flex items-center justify-center min-w-[36px] min-h-[36px] text-slate-400 hover:text-slate-700 p-2 rounded-lg hover:bg-slate-100 transition-colors touch-manipulation" title="API Documentation" aria-label="API Documentation">
            <svg class="w-[18px] h-[18px]" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
        </a>

        <!-- User Identity Ribbon Mini -->
        <div class="flex items-center gap-2 pl-2 border-l border-slate-200">
            <?php if (!empty($avatar)): ?>
            <img src="<?= e($avatar) ?>" alt="" class="w-7 h-7 rounded-lg object-cover shadow-subtle">
            <?php else: ?>
            <div class="w-7 h-7 rounded-lg bg-slate-900 text-white flex items-center justify-center text-[10px] font-bold font-mono shadow-subtle">
                <?= e($initials ?? 'AD') ?>
            </div>
            <?php endif; ?>
            <span class="hidden lg:inline text-xs font-semibold text-slate-800"><?= e($userForLayout['name'] ?? 'Admin') ?></span>
        </div>
    </div>
</header>
