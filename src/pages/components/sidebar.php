<?php

declare(strict_types=1);

$currentPage = $page ?? ($_GET['page'] ?? 'dashboard');
$userForSidebar = $user ?? current_user();
$ctx = DashboardContext::forUser($userForSidebar);
$userId = $ctx['userId'];
$agentMode = $ctx['agentMode'];
$workspaceMode = $ctx['workspaceMode'];
$isPersonalMode = $ctx['isPersonalMode'];
$isApiOnly = $ctx['isApiOnly'];
$initials = $initials ?? $ctx['initials'];

$isActive = static function (array $pages) use ($currentPage): bool {
    return in_array($currentPage, $pages, true);
};

/*
|--------------------------------------------------------------------------
| Navigation structure: Workspace direct, Categories grouped, ZERO count cards
|--------------------------------------------------------------------------
*/

$workspaceDirectItems = [
    [
        'label' => t('nav.overview'),
        'page' => 'dashboard',
        'pages' => ['dashboard'],
        'icon' => 'dashboard',
    ],
    [
        'label' => t('nav.connect_whatsapp'),
        'page' => 'device',
        'pages' => ['device'],
        'icon' => 'phone',
    ],
    [
        'label' => t('nav.new_message'),
        'page' => 'message',
        'pages' => ['message'],
        'icon' => 'edit',
    ],
    [
        'label' => t('nav.api_keys'),
        'page' => 'api-keys',
        'pages' => ['api-keys'],
        'icon' => 'key',
    ],
];

$whatsappCategory = [
    'title' => t('nav.whatsapp'),
    'type' => 'group',
    'icon' => 'whatsapp',
    'items' => [
        [
            'label' => t('nav.whatsapp_groups'),
            'page' => 'groups',
            'pages' => ['groups'],
            'icon' => 'user-group',
        ],
        [
            'label' => t('nav.contacts'),
            'page' => 'contacts',
            'pages' => ['contacts'],
            'icon' => 'users',
        ],
        [
            'label' => t('nav.message_queue'),
            'page' => 'queue',
            'pages' => ['queue'],
            'icon' => 'queue',
        ],
        [
            'label' => t('nav.webhooks'),
            'page' => 'webhooks',
            'pages' => ['webhooks'],
            'icon' => 'webhook',
        ],
    ],
];

$crmEnabled = false;
$crmSidebarCtx = null;
try {
    $crmEnabled = CrmSettings::isEnabled(Database::pdo(), (int) $userId);
    if ($userId > 0 && class_exists('CrmTeamRepository')) {
        $crmSidebarCtx = CrmTeamRepository::resolveFromSession(Database::pdo(), $userForSidebar ?? ['id' => $userId], $_SESSION);
    }
} catch (Throwable) {
    $crmEnabled = false;
    $crmSidebarCtx = null;
}
$crmHasTeamAccess = ($crmSidebarCtx !== null);
$crmCanViewTeamNav = $crmHasTeamAccess && class_exists('CrmPermissions') && CrmPermissions::canViewTeam((string) ($crmSidebarCtx['role'] ?? ''));
$crmCategoryItems = [
    [
        'label' => t('nav.inbox'),
        'page' => 'crm',
        'pages' => ['crm'],
        'icon' => 'mail',
    ],
];
$crmCategoryItems[] = ['label' => t('nav.deals'), 'page' => 'crm-deals', 'pages' => ['crm-deals'], 'icon' => 'store'];
$crmCategoryItems[] = ['label' => t('nav.tasks'), 'page' => 'crm-tasks', 'pages' => ['crm-tasks'], 'icon' => 'activity'];
$crmCategoryItems[] = ['label' => t('nav.crm_campaigns'), 'page' => 'crm-campaigns', 'pages' => ['crm-campaigns'], 'icon' => 'mail'];
$crmCategoryItems[] = ['label' => t('nav.reports'), 'page' => 'crm-reports', 'pages' => ['crm-reports'], 'icon' => 'audit'];
if ($crmCanViewTeamNav) {
    $crmCategoryItems[] = [
        'label' => t('nav.team'),
        'page' => 'crm-team',
        'pages' => ['crm-team'],
        'icon' => 'user-group',
    ];
}
$crmCategory = [
    'title' => t('nav.crm'),
    'type' => 'group',
    'icon' => 'users',
    'items' => $crmCategoryItems,
];

$adminCategory = [
    'title' => t('nav.administration'),
    'type' => 'direct',
    'items' => [
        [
            'label' => t('nav.settings'),
            'page' => 'settings',
            'pages' => ['settings', 'security'],
            'icon' => 'settings',
        ],
        [
            'label' => t('nav.audit_logs'),
            'page' => 'audit',
            'pages' => ['audit'],
            'icon' => 'audit',
        ],
        [
            'label' => t('nav.bot_activity'),
            'page' => 'bot-activity',
            'pages' => ['bot-activity'],
            'icon' => 'activity',
        ],
    ],
];

if ($isPersonalMode) {
    $personalWhatsappCategory = $whatsappCategory;
    $personalWhatsappCategory['items'][0]['label'] = t('nav.groups');
    $navigation = [
        'workspace' => [
            'title' => t('nav.workspace'),
            'type' => 'direct',
            'items' => $workspaceDirectItems,
        ],
        'whatsapp' => $personalWhatsappCategory,
        'personal_assistant' => [
            'title' => t('nav.personal_assistant'),
            'type' => 'group',
            'icon' => 'bot',
            'items' => [
                [
                    'label' => t('nav.assistant'),
                    'page' => 'personal-assistant',
                    'pages' => ['chatbot', 'ai-agent', 'personal-assistant'],
                    'icon' => 'bot',
                ],
                [
                    'label' => t('nav.ai_email'),
                    'page' => 'ai-credentials',
                    'pages' => ['ai-credentials', 'ai-keys'],
                    'icon' => 'mail',
                ],
                [
                    'label' => t('nav.connectors'),
                    'page' => 'connectors',
                    'pages' => ['connectors'],
                    'icon' => 'plug',
                ],
                [
                    'label' => t('nav.custom_tools'),
                    'page' => 'tools',
                    'pages' => ['tools'],
                    'icon' => 'tools',
                ],
                [
                    'label' => t('nav.tools_store'),
                    'page' => 'app-store',
                    'pages' => ['app-store', 'presets'],
                    'icon' => 'store',
                ],
                [
                    'label' => t('nav.memory_instructions'),
                    'page' => 'memory',
                    'pages' => ['memory', 'training'],
                    'icon' => 'memory',
                ],
            ],
        ],
    ];
    if ($crmHasTeamAccess) {
        $navigation['crm'] = $crmCategory;
    }
    $navigation['administration'] = $adminCategory;
} elseif (($ctx['isCrmMode'] ?? false) && $crmEnabled) {
    // CRM mode: CRM + REST API core, Personal Assistant hidden/off.
    $navigation = [
        'workspace' => ['title' => t('nav.workspace'), 'type' => 'direct', 'items' => $workspaceDirectItems],
        'whatsapp' => $whatsappCategory,
        'crm' => $crmCategory,
        'administration' => $adminCategory,
    ];
} else {
    // API & Webhooks Only (plus CRM section if invited as a team member)
    $navigation = [
        'workspace' => [
            'title' => t('nav.workspace'),
            'type' => 'direct',
            'items' => $workspaceDirectItems,
        ],
        'whatsapp' => $whatsappCategory,
    ];
    if ($crmHasTeamAccess) {
        $navigation['crm'] = $crmCategory;
    }
    $navigation['administration'] = $adminCategory;
}

foreach ($navigation as $key => &$category) {
    $category['items'] = array_values(
        array_filter(
            $category['items'],
            static fn (array $item): bool => true
        )
    );

    $category['active'] = false;
    foreach ($category['items'] as $item) {
        if ($isActive($item['pages'])) {
            $category['active'] = true;
            break;
        }
    }
}
unset($category);

/*
|--------------------------------------------------------------------------
| SVG Icon Paths
|--------------------------------------------------------------------------
*/

$iconPaths = [
    'dashboard' =>
        '<rect x="3" y="3" width="7" height="9" rx="1"/>
         <rect x="14" y="3" width="7" height="5" rx="1"/>
         <rect x="14" y="12" width="7" height="9" rx="1"/>
         <rect x="3" y="16" width="7" height="5" rx="1"/>',

    'edit' =>
        '<path d="M12 20h9"/>
         <path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/>',

    'user-group' =>
        '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/>
         <circle cx="9" cy="7" r="4"/>
         <path d="M23 21v-2a4 4 0 0 0-3-3.87"/>
         <path d="M16 3.13a4 4 0 0 1 0 7.75"/>',

    'phone' =>
        '<rect x="6" y="2" width="12" height="20" rx="2"/>
         <path d="M11 18h2"/>',

    'whatsapp' =>
        '<path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347z"/>
         <path d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2z"/>',

    'key' =>
        '<circle cx="8" cy="15" r="5"/>
         <path d="m21 2-9.6 9.6M15.5 7.5l3 3L21 8l-3-3"/>',

    'users' =>
        '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/>
         <circle cx="9" cy="7" r="4"/>
         <path d="M22 21v-2a4 4 0 0 0-3-3.87"/>
         <path d="M16 3.13a4 4 0 0 1 0 7.75"/>',

    'store' =>
        '<path d="M3 9h18l-1.5-6h-15z"/>
         <path d="M5 9v12h14V9M9 21v-7h6v7"/>
         <path d="M3 9a3 3 0 0 0 6 0 3 3 0 0 0 6 0 3 3 0 0 0 6 0"/>',

    'integrations' =>
        '<path d="M10 13a5 5 0 0 0 7.1 0l3-3a5 5 0 0 0-7.1-7.1l-1.7 1.7"/>
         <path d="M14 11a5 5 0 0 0-7.1 0l-3 3a5 5 0 0 0 7.1 7.1l1.7-1.7"/>',

    'webhook' =>
        '<path d="M18 8a3 3 0 1 0-3-3"/>
         <path d="M6 16a3 3 0 1 0 0 6"/>
         <path d="M18 16a3 3 0 1 1 0 6"/>
         <path d="m8.5 14 4-7m3 7-4-7M9 19h6"/>',

    'settings' =>
        '<path d="M12.22 2h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73V20a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4a2 2 0 0 0-2-2z"/>
         <circle cx="12" cy="12" r="3"/>',

    'shield' =>
        '<path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11z"/>
         <path d="m9 12 2 2 4-4"/>',

    'audit' =>
        '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
         <path d="M14 2v6h6M8 13h8m-8 4h8"/>',

    'activity' =>
        '<path d="M22 12h-4l-3 9L9 3l-3 9H2"/>',

    'chevron' =>
        '<path d="m9 18 6-6-6-6"/>',


    'bot' =>
        '<rect x="4" y="8" width="16" height="12" rx="2"/>
         <path d="M12 8V5"/>
         <circle cx="12" cy="4" r="1"/>
         <circle cx="9" cy="14" r="0.5" fill="currentColor"/>
         <circle cx="15" cy="14" r="0.5" fill="currentColor"/>
         <path d="M9.5 17.5h5"/>',

    'mail' =>
        '<rect x="2" y="4" width="20" height="16" rx="2"/>
         <path d="m22 7-10 6L2 7"/>',

    'plug' =>
        '<path d="M9 2v6M15 2v6"/>
         <path d="M6 8h12v3a6 6 0 0 1-12 0z"/>
         <path d="M12 17v5"/>',

    'tools' =>
        '<path d="M14.7 6.3a4.5 4.5 0 0 0-6 6L3 18l3 3 5.7-5.7a4.5 4.5 0 0 0 6-6L14 13l-3-3 3.7-3.7z"/>',

    'memory' =>
        '<path d="M2 4h6a4 4 0 0 1 4 4v12a3 3 0 0 0-3-3H2z"/>
         <path d="M22 4h-6a4 4 0 0 0-4 4v12a3 3 0 0 1 3-3h7z"/>',

    'queue' =>
        '<path d="m12 2 9 5-9 5-9-5 9-5z"/>
         <path d="m3 12 9 5 9-5"/>
         <path d="m3 17 9 5 9-5"/>',

    'logout' =>
        '<path d="M10 17l5-5-5-5"/>
         <path d="M15 12H3"/>
         <path d="M12 3h6a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-6"/>',
];

/*
|--------------------------------------------------------------------------
| Icon & URL renderers
|--------------------------------------------------------------------------
*/

$renderIcon = static function (string $name, string $class = 'sidebar-icon') use ($iconPaths): string {
    $path = $iconPaths[$name] ?? $iconPaths['dashboard'];
    return '<svg class="' . e($class) . '" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true">'
        . $path .
        '</svg>';
};

$pageUrl = static function (string $pageName): string {
    return e(base_url('index.php?page=' . urlencode($pageName)));
};

$renderItem = static function (array $item, string $type = 'normal') use ($isActive, $renderIcon, $pageUrl): string {
    $active = $isActive($item['pages']);
    $class = $type === 'sub'
        ? 'sidebar-sublink'
        : ($type === 'flyout'
            ? 'sidebar-flyout-link'
            : 'sidebar-link');

    if ($active) {
        $class .= ' is-active';
    }

    $iconClass = $type === 'sub'
        ? 'sidebar-subicon'
        : 'sidebar-icon';

    $tooltipAttr = ($type === 'normal') ? ' data-tooltip="' . e($item['label']) . '"' : '';

    $html = '<a href="' . $pageUrl($item['page']) . '" class="' . $class . '" ' . ($active ? 'aria-current="page"' : '') . $tooltipAttr . ' title="' . e($item['label']) . '">';
    if ($type === 'flyout') {
        $html .= '<span class="truncate">' . e($item['label']) . '</span>';
    } else {
        $html .= '<span class="sidebar-item-content">';
        $html .= '<span class="sidebar-icon-wrap relative flex items-center justify-center shrink-0">';
        $html .= $renderIcon($item['icon'], $iconClass);
        $html .= '</span>';
        $html .= '<span class="sidebar-label truncate">' . e($item['label']) . '</span>';
        $html .= '</span>';
    }
    $html .= '</a>';

    return $html;
};

?>

<aside
    id="sidebar"
    class="bg-[#F8FAFC] border-r border-slate-200/80 text-slate-600
    w-[280px] lg:w-[288px] flex-shrink-0 flex flex-col z-30
    h-screen h-[100dvh] max-h-[100dvh] min-h-0 overflow-hidden
    fixed inset-y-0 left-0 -translate-x-full
    md:relative md:translate-x-0 select-none transition-transform duration-200"
    aria-label="<?= e(t('nav.aria.sidebar')) ?>"
>
    <!-- Header -->
    <div class="sidebar-header h-[68px] flex items-center justify-between px-4 sm:px-5 shrink-0 border-b border-slate-200/70 relative">
        <a href="<?= $pageUrl('dashboard') ?>" class="sidebar-brand flex items-center gap-3 text-slate-900 group min-w-0" title="<?= e(t('nav.brand_title')) ?>">
            <span class="relative flex h-9 w-9 items-center justify-center rounded-xl bg-white border border-slate-200 shadow-sm shrink-0">
                <img src="<?= e(base_url('assets/logo-bubble-click.svg')) ?>" alt="WhatsGateway" width="28" height="28" class="h-7 w-7 rounded-lg object-contain">
            </span>
            <span class="sidebar-brand-text font-extrabold tracking-[-0.03em] text-[16px] truncate">
                WhatsGateway
            </span>
        </a>

        <div class="flex items-center gap-1 shrink-0">
            <button id="collapseSidebar" type="button" class="hidden md:flex items-center justify-center w-7 h-7 rounded-lg text-slate-500 hover:text-slate-800 hover:bg-slate-200/60 transition-colors cursor-pointer" aria-label="<?= e(t('nav.aria.toggle_collapse')) ?>" title="<?= e(t('nav.collapse_sidebar')) ?>">
                <svg class="sidebar-chevron w-4 h-4 transition-transform duration-200" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" d="M11 19l-7-7 7-7m8 14l-7-7 7-7"/>
                </svg>
            </button>
            <button id="closeSidebar" type="button" class="md:hidden text-slate-500 hover:text-slate-900 p-2 -mr-1 rounded-lg hover:bg-slate-100 transition-colors cursor-pointer" aria-label="<?= e(t('nav.aria.close_navigation')) ?>">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/>
                </svg>
            </button>
        </div>
    </div>

    <!-- Navigation List (Smoothly scrollable, categorized, accordion groups, zero count cards) -->
    <nav id="sidebarNav" class="sidebar-scroll flex-1 min-h-0 overflow-y-auto py-5 px-3 font-medium text-body-sm space-y-5" aria-label="<?= e(t('nav.aria.primary_navigation')) ?>">
        <?php foreach ($navigation as $categoryKey => $category): ?>
            <?php
                $items = $category['items'];
                $categoryActive = $category['active'];
                if (empty($items)) continue;
            ?>
            <section class="sidebar-category" data-category="<?= e($categoryKey) ?>">
                <div class="sidebar-category-title">
                    <?= e($category['title']) ?>
                </div>

                <?php if ($category['type'] === 'direct'): ?>
                    <!-- Direct Navigation Items -->
                    <div class="space-y-1">
                        <?php foreach ($items as $item): ?>
                            <?= $renderItem($item, 'normal') ?>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <!-- Collapsible Dropdown Group -->
                    <?php
                        $isGroupOpen = false; // JS restores saved state; never force menu open
                    ?>
                    <div class="sidebar-group <?= $isGroupOpen ? 'is-open' : '' ?>" data-group="<?= e($categoryKey) ?>">
                        <button
                            type="button"
                            class="sidebar-group-btn sidebar-link justify-between w-full cursor-pointer select-none <?= $categoryActive ? 'group-active' : '' ?>"
                            aria-expanded="<?= $isGroupOpen ? 'true' : 'false' ?>"
                            title="<?= e($category['title']) ?>"
                        >
                            <span class="sidebar-item-content">
                                <span class="sidebar-icon-wrap relative flex items-center justify-center shrink-0">
                                    <?= $renderIcon($category['icon']) ?>
                                </span>
                                <span class="sidebar-label truncate">
                                    <?= e($category['title']) ?>
                                </span>
                            </span>

                            <span class="sidebar-group-meta flex items-center shrink-0">
                                <svg class="sidebar-chevron-down w-3.5 h-3.5 text-slate-500 transition-transform duration-200" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/>
                                </svg>
                            </span>
                        </button>

                        <!-- Child Sublinks -->
                        <div class="sidebar-group-content pl-4 pr-1 space-y-0.5 mt-1 border-l-2 border-slate-200/80 ml-5 transition-colors">
                            <?php foreach ($items as $item): ?>
                                <?= $renderItem($item, 'sub') ?>
                            <?php endforeach; ?>
                        </div>

                        <!-- Collapsed Rail Flyout Menu -->
                        <div class="sidebar-flyout-menu hidden absolute left-[74px] top-0 w-56 bg-white rounded-xl border border-slate-200/90 shadow-xl py-2 px-1 z-50">
                            <div class="px-3 py-2 text-meta font-bold text-slate-500 uppercase tracking-wider border-b border-slate-100 mb-1">
                                <?= e($category['title']) ?>
                            </div>
                            <?php foreach ($items as $item): ?>
                                <?= $renderItem($item, 'flyout') ?>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
            </section>
        <?php endforeach; ?>
    </nav>

    <!-- User Profile Footer -->
    <div class="sidebar-footer p-3 border-t border-slate-200/70 bg-[#F8FAFC] shrink-0">
        <div class="sidebar-user-card flex items-center gap-3 px-3 py-2.5 rounded-xl bg-white border border-slate-200/80 shadow-subtle transition-colors" data-user-chrome="sidebar" data-tooltip="<?= e($userForSidebar['name'] ?? t('nav.default_admin')) ?>">
            <?php if (!empty($avatar)): ?>
            <img src="<?= e($avatar) ?>" alt="" data-user-avatar class="w-8 h-8 rounded-lg object-cover shrink-0" title="<?= e($userForSidebar['name'] ?? t('nav.default_admin')) ?>">
            <?php else: ?>
            <div data-user-avatar class="w-8 h-8 rounded-lg bg-slate-900 text-white flex items-center justify-center text-meta font-bold font-mono shrink-0" title="<?= e($userForSidebar['name'] ?? t('nav.default_admin')) ?>">
                <?= e($initials) ?>
            </div>
            <?php endif; ?>
            <div class="sidebar-user-meta flex-1 truncate min-w-0">
                <p data-user-name class="text-xs font-semibold text-slate-900 truncate leading-tight">
                    <?= e($userForSidebar['name'] ?? t('nav.default_admin')) ?>
                </p>
                <p class="text-meta text-slate-500 truncate font-mono mt-0.5">
                    <?= e(WorkspaceMode::label($ctx['workspaceMode'] ?? 'api_only')) ?>
                </p>
            </div>
            <form method="post" action="<?= e(base_url('index.php?page=logout')) ?>" title="<?= e(t('nav.sign_out')) ?>" class="sidebar-user-logout shrink-0">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <button type="submit" class="text-slate-500 hover:text-rose-600 p-1.5 rounded-lg hover:bg-rose-50 transition-colors cursor-pointer" aria-label="<?= e(t('nav.sign_out')) ?>">
                    <?= $renderIcon('logout', 'w-4 h-4') ?>
                </button>
            </form>
        </div>
    </div>

    <script>
        (function() {
            try {
                var nav = document.getElementById('sidebarNav') || document.querySelector('.sidebar-scroll');

                // 1. Accordion group open/close logic
                document.querySelectorAll('#sidebar .sidebar-group').forEach(function(group) {
                    var groupKey = group.getAttribute('data-group');
                    if (!groupKey) return;
                    var stored = localStorage.getItem('sidebar_group_' + groupKey);
                    var btn = group.querySelector('.sidebar-group-btn');
                    if (stored === 'open' || (stored === null && group.querySelector('.is-active'))) {
                        group.classList.add('is-open');
                        if (btn) btn.setAttribute('aria-expanded', 'true');
                    } else if (stored === 'closed') {
                        group.classList.remove('is-open');
                        if (btn) btn.setAttribute('aria-expanded', 'false');
                    }
                });

                // 2. Exact scroll position preservation across full-page reloads and navigations
                if (nav) {
                    var savedScroll = sessionStorage.getItem('sidebar_scroll_top');
                    if (savedScroll !== null) {
                        var parsed = parseInt(savedScroll, 10);
                        nav.scrollTop = parsed;
                        requestAnimationFrame(function() {
                            nav.scrollTop = parsed;
                        });
                        window.addEventListener('load', function() {
                            nav.scrollTop = parsed;
                        });
                    } else {
                        var activeItem = nav.querySelector('.is-active');
                        if (activeItem) {
                            var nRect = nav.getBoundingClientRect();
                            var aRect = activeItem.getBoundingClientRect();
                            if (aRect.top < nRect.top || aRect.bottom > nRect.bottom) {
                                activeItem.scrollIntoView({ block: 'nearest' });
                            }
                        }
                    }

                    // Continuously save scroll position
                    nav.addEventListener('scroll', function() {
                        sessionStorage.setItem('sidebar_scroll_top', nav.scrollTop);
                    }, { passive: true });

                    // Save position immediately when clicking any navigation link
                    nav.addEventListener('click', function(e) {
                        var link = e.target.closest('a');
                        if (link) {
                            sessionStorage.setItem('sidebar_scroll_top', nav.scrollTop);
                        }
                    });

                    // Save position before page unload / navigation
                    window.addEventListener('beforeunload', function() {
                        sessionStorage.setItem('sidebar_scroll_top', nav.scrollTop);
                    });
                }
            } catch (e) {}
        })();
    </script>
</aside>
