<?php
declare(strict_types=1);

$installedCount = count($installedMap);
$totalPresets = count($appStorePresets);

// Lucide icon mapping for presets
$toolMeta = [
    'get_weather' => [
        'lucide' => 'cloud-sun',
        'icon_bg' => 'bg-sky-50 text-sky-600 border-sky-200/80',
    ],
];

$defaultToolMeta = [
    'lucide' => 'blocks',
    'icon_bg' => 'bg-slate-50 text-slate-700 border-slate-200',
];

// Build combined catalog list: Store presets + any custom installed tools for the Installed tab
$presetSlugsMap = [];
$catalogItems = [];
foreach ($appStorePresets as $p) {
    $presetSlugsMap[$p['slug']] = true;
    $p['is_preset'] = true;
    $catalogItems[] = $p;
}
foreach (($installedRows ?? []) as $ir) {
    $slug = (string) ($ir['tool_slug'] ?? '');
    if ($slug === '' || isset($presetSlugsMap[$slug])) {
        continue;
    }
    $cat = (string) ($ir['category'] ?? 'rest_api');
    $catLabel = $cat === 'webhook' ? 'Webhook' : ($cat === 'shared_env_api' ? 'Production API' : 'REST API');
    $decodedSchema = json_decode((string) ($ir['parameters_schema'] ?? '{}'), true) ?: [];
    $props = (array) ($decodedSchema['properties'] ?? []);
    $reqList = (array) ($decodedSchema['required'] ?? []);
    $paramsList = [];
    foreach ($props as $pName => $pDef) {
        $paramsList[] = [
            'name' => (string) $pName,
            'type' => strtoupper((string) ($pDef['type'] ?? 'STRING')),
            'description' => (string) ($pDef['description'] ?? ''),
            'required' => in_array((string) $pName, $reqList, true),
        ];
    }
    $execCfg = json_decode((string) ($ir['execution_config'] ?? '{}'), true) ?: [];
    $rbac = json_decode((string) ($ir['rbac_roles'] ?? '["admin"]'), true) ?: ['admin'];

    $catalogItems[] = [
        'slug' => $slug,
        'title' => (string) ($ir['display_name'] ?? $slug),
        'category' => $cat,
        'category_label' => $catLabel,
        'short_description' => (string) ($ir['description'] ?? ''),
        'description' => (string) ($ir['description'] ?? ''),
        'recommended_mode' => ucfirst((string) ($agentMode ?? 'personal')) . ' Mode',
        'parameters' => $paramsList,
        'execution_config' => $execCfg,
        'rbac_roles' => $rbac,
        'is_preset' => false,
    ];
}

// Category metadata (Cal.diy Categories)
$catCounts = [
    'all' => $totalPresets,
    'api' => 0,
    'webhook' => 0,
];

foreach ($appStorePresets as $p) {
    $grp = ($p['category'] === 'webhook') ? 'webhook' : 'api';
    if (isset($catCounts[$grp])) {
        $catCounts[$grp]++;
    }
}

$featuredCategories = [
    'api' => [
        'label' => 'REST APIs',
        'lucide' => 'globe',
        'count' => $catCounts['api'],
    ],
    'webhook' => [
        'label' => 'Webhooks',
        'lucide' => 'webhook',
        'count' => $catCounts['webhook'],
    ],
];

// Prepare JSON payload for the client-side detail modal
$presetsJson = json_encode(array_map(function ($preset) use ($installedMap, $toolMeta, $defaultToolMeta) {
    $isInst = isset($installedMap[$preset['slug']]);
    $meta = $toolMeta[$preset['slug']] ?? $defaultToolMeta;
    return [
        'slug' => $preset['slug'],
        'title' => $preset['title'],
        'lucide' => $meta['lucide'],
        'icon_bg' => $meta['icon_bg'],
        'category' => $preset['category'],
        'category_label' => $preset['category_label'],
        'group' => $preset['group'] ?? '',
        'short_description' => $preset['short_description'] ?? $preset['description'],
        'description' => $preset['description'],
        'recommended_mode' => $preset['recommended_mode'] ?? 'All Modes',
        'parameters' => $preset['parameters'] ?? [],
        'execution_config' => $preset['execution_config'] ?? [],
        'rbac_roles' => $preset['rbac_roles'] ?? ['admin'],
        'is_installed' => $isInst,
        'is_preset' => !empty($preset['is_preset']),
    ];
}, $catalogItems), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
?>

<h1 class="sr-only">Tools store</h1>
<div class="space-y-6 mb-10">
    <!-- Compact Toolbar (single header comes from navbar) -->
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 pb-3.5 border-b border-slate-200">
        <!-- App Store / Installed Tabs -->
        <div class="inline-flex self-start rounded-md border border-slate-200 bg-white p-0.5 text-xs font-medium">
            <button type="button" id="tabAll" onclick="setViewTab('all')" class="px-3 py-1 rounded bg-slate-900 text-white transition-colors cursor-pointer">
                App Store
            </button>
            <button type="button" id="tabInstalled" onclick="setViewTab('installed')" class="px-3 py-1 rounded text-slate-600 hover:text-slate-900 transition-colors cursor-pointer">
                Installed (<span id="installedTabCount"><?= $installedCount ?></span>)
            </button>
        </div>

        <div class="flex items-center gap-2">
            <!-- Search -->
            <div class="relative flex-1 sm:w-56">
                <span class="absolute inset-y-0 left-0 pl-2.5 flex items-center pointer-events-none text-slate-500">
                    <i data-lucide="search" class="w-3.5 h-3.5"></i>
                </span>
                <input type="search" id="appSearchInput" placeholder="Search tools" autocomplete="off"
                    class="w-full pl-8 pr-3 py-1.5 text-xs bg-white border border-slate-300 rounded-md focus:outline-none focus:ring-2 focus:ring-slate-900/15 focus:border-slate-900 transition-colors">
            </div>

            <a href="<?= e(base_url('index.php?page=tools')) ?>" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-md border border-slate-300 bg-white hover:bg-slate-50 text-xs font-medium text-slate-700 transition-colors shrink-0">
                <i data-lucide="sliders-horizontal" class="w-3.5 h-3.5 text-slate-500"></i>
                <span>Custom Tools</span>
            </a>
        </div>
    </div>

    <!-- In-Page Feedback Banner -->
    <div id="appStoreToast" class="hidden rounded-md border px-4 py-2.5 text-xs font-medium flex items-center justify-between gap-3">
        <span id="appStoreToastMsg"></span>
        <button type="button" onclick="hideAppStoreToast()" class="text-current opacity-60 hover:opacity-100 cursor-pointer">
            <i data-lucide="x" class="w-3.5 h-3.5"></i>
        </button>
    </div>

    <!-- Cal.diy Categories -->
    <section id="categoriesSection">
        <h2 class="text-sm font-semibold text-slate-900 mb-3">Categories</h2>
        <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-4">
            <?php foreach ($featuredCategories as $catKey => $catMeta): ?>
                <?php if ($catMeta['count'] > 0): ?>
                    <button type="button" onclick="toggleCategoryFilter('<?= e($catKey) ?>')" data-cat-card="<?= e($catKey) ?>"
                        class="cat-feature-card text-left relative flex rounded-md overflow-hidden transition hover:shadow-sm cursor-pointer"
                        style="background: radial-gradient(farthest-side at top right, #a2abbe 0%, #E3E3E3 100%);">
                        <div class="w-full px-5 py-4">
                            <div class="w-9 h-9 rounded-md bg-white/75 border border-white/80 flex items-center justify-center text-slate-800 mb-3">
                                <i data-lucide="<?= e($catMeta['lucide']) ?>" class="w-5 h-5"></i>
                            </div>
                            <h3 class="text-slate-900 text-sm font-semibold"><?= e($catMeta['label']) ?></h3>
                            <p class="text-slate-600 pt-1 text-xs font-medium inline-flex items-center gap-1">
                                <span><?= (int) $catMeta['count'] ?> app<?= $catMeta['count'] === 1 ? '' : 's' ?></span>
                                <i data-lucide="arrow-right" class="w-3.5 h-3.5"></i>
                            </p>
                        </div>
                    </button>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
    </section>

    <!-- Cal.diy All Apps Grid -->
    <section>
        <div class="flex items-center justify-between mb-3">
            <h2 class="text-sm font-semibold text-slate-900" id="gridHeading">All tools</h2>
            <button type="button" id="clearCatBtn" onclick="resetFilters()" class="hidden text-xs text-slate-600 hover:text-slate-900 underline cursor-pointer">
                Clear filter
            </button>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4" id="presetsCardsGrid">
            <?php foreach ($catalogItems as $preset):
                $isInstalled = isset($installedMap[$preset['slug']]);
                $isPreset = !empty($preset['is_preset']);
                $meta = $toolMeta[$preset['slug']] ?? $defaultToolMeta;
                $filterGroup = ($preset['category'] === 'webhook') ? 'webhook' : 'api';
                $shortDesc = $preset['short_description'] ?? $preset['description'];
            ?>
                <div class="app-card border border-slate-200 bg-white relative flex h-64 flex-col rounded-md p-5 hover:border-slate-300 transition <?= $isPreset ? '' : 'hidden' ?>"
                     data-slug="<?= e($preset['slug']) ?>"
                     data-category="<?= e($filterGroup) ?>"
                     data-title="<?= e(strtolower($preset['title'])) ?>"
                     data-desc="<?= e(strtolower($preset['description'])) ?>"
                     data-preset="<?= $isPreset ? '1' : '0' ?>"
                     data-installed="<?= $isInstalled ? '1' : '0' ?>">

                    <!-- Top Row: App Icon + Installed Badge -->
                    <div class="flex items-start justify-between">
                        <div class="mb-4 h-12 w-12 rounded-sm border flex items-center justify-center <?= e($meta['icon_bg']) ?>">
                            <i data-lucide="<?= e($meta['lucide']) ?>" class="w-6 h-6"></i>
                        </div>
                        <span class="app-installed-badge px-2 py-0.5 rounded-md text-xs font-medium bg-emerald-50 text-emerald-700 border border-emerald-200 <?= $isInstalled ? '' : 'hidden' ?>">
                            Installed
                        </span>
                    </div>

                    <!-- Title & 3-line Description -->
                    <h3 class="text-slate-900 font-medium text-sm truncate" title="<?= e($preset['title']) ?>">
                        <?= e($preset['title']) ?>
                    </h3>
                    <p class="text-slate-600 mt-2 text-sm line-clamp-3 leading-relaxed">
                        <?= e($shortDesc) ?>
                    </p>

                    <!-- Bottom Row: Details + Install/Remove -->
                    <div class="mt-auto flex justify-between gap-2 pt-3">
                        <button type="button" onclick="openAppModal('<?= e($preset['slug']) ?>')"
                            class="flex-1 px-3 py-1.5 text-xs font-medium rounded-md border border-slate-300 text-slate-700 hover:bg-slate-50 transition cursor-pointer">
                            Details
                        </button>
                        <button type="button" onclick="toggleInstallPreset('<?= e($preset['slug']) ?>', this)"
                            class="app-install-btn inline-flex items-center justify-center gap-1 px-3 py-1.5 text-xs font-medium rounded-md border border-slate-300 transition cursor-pointer <?= $isInstalled ? 'text-slate-600 hover:bg-slate-50' : 'text-slate-900 hover:bg-slate-100' ?>">
                            <?php if ($isInstalled): ?>
                                <span>Remove</span>
                            <?php else: ?>
                                <i data-lucide="plus" class="w-3.5 h-3.5"></i>
                                <span>Install</span>
                            <?php endif; ?>
                        </button>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <!-- Empty State -->
        <div id="noAppsState" class="hidden bg-white rounded-md border border-slate-200 p-10 text-center">
            <div class="w-10 h-10 rounded-full bg-slate-100 flex items-center justify-center mx-auto mb-2.5 text-slate-500">
                <i data-lucide="search" class="w-5 h-5"></i>
            </div>
            <p class="text-sm font-semibold text-slate-800">No tools match</p>
            <p class="text-xs text-slate-500 mt-1">Try another search, or clear the filter.</p>
            <button type="button" onclick="resetFilters()" class="mt-3 px-3 py-1.5 bg-slate-900 hover:bg-slate-800 text-white text-xs font-medium rounded-md transition-colors cursor-pointer">
                Reset Filters
            </button>
        </div>
    </section>

    <!-- Pagination Controls -->
    <div id="paginationBar" class="hidden flex items-center justify-between gap-3 bg-white rounded-md border border-slate-200 px-4 py-2.5">
        <div class="text-xs text-slate-500">
            <span id="pageRangeText">Showing 1–<?= $totalPresets ?> of <?= $totalPresets ?></span>
        </div>
        <div class="flex items-center gap-1.5">
            <button type="button" id="prevPageBtn" onclick="changePage(-1)" class="px-2.5 py-1 text-xs font-medium rounded-md border border-slate-200 text-slate-600 hover:bg-slate-50 disabled:opacity-40 disabled:cursor-not-allowed cursor-pointer">
                Prev
            </button>
            <div id="pageNumberPills" class="flex items-center gap-1"></div>
            <button type="button" id="nextPageBtn" onclick="changePage(1)" class="px-2.5 py-1 text-xs font-medium rounded-md border border-slate-200 text-slate-600 hover:bg-slate-50 disabled:opacity-40 disabled:cursor-not-allowed cursor-pointer">
                Next
            </button>
        </div>
    </div>
</div>

<!-- Details Modal -->
<div id="appModal" class="fixed inset-0 z-50 hidden" role="dialog" aria-modal="true" aria-labelledby="modalTitle">
    <div class="fixed inset-0 bg-slate-900/40 backdrop-blur-[1px] transition-opacity" onclick="closeAppModal()"></div>

    <div class="fixed inset-0 z-10 overflow-y-auto flex items-center justify-center p-4">
        <div class="relative bg-white rounded-lg max-w-lg w-full p-6 shadow-xl border border-slate-200 text-left" onclick="event.stopPropagation()">
            <div class="flex items-start justify-between gap-3 pb-4 border-b border-slate-100">
                <div class="flex items-center gap-3">
                    <span id="modalIconContainer" class="w-12 h-12 rounded-md border flex items-center justify-center shrink-0"></span>
                    <div>
                        <div class="flex items-center gap-2 flex-wrap">
                            <h2 id="modalTitle" class="text-base font-semibold text-slate-900"></h2>
                            <span id="modalCategoryBadge" class="px-2 py-0.5 rounded text-meta font-semibold uppercase tracking-wider bg-slate-100 text-slate-700 border border-slate-200"></span>
                        </div>
                        <p class="text-xs font-mono text-slate-500 mt-0.5">slug: <strong id="modalSlug" class="text-slate-800"></strong></p>
                    </div>
                </div>
                <button type="button" onclick="closeAppModal()" class="text-slate-500 hover:text-slate-700 p-1 rounded-md hover:bg-slate-100 transition-colors cursor-pointer" aria-label="Close dialog">
                    <i data-lucide="x" class="w-4 h-4"></i>
                </button>
            </div>

            <div class="py-4 space-y-4 max-h-[60vh] overflow-y-auto pr-1">
                <div class="flex items-center justify-between gap-2 p-2.5 rounded-md bg-slate-50 border border-slate-200/70 text-xs">
                    <div class="flex items-center gap-1.5">
                        <span class="text-slate-500 font-medium">Status:</span>
                        <span id="modalStatusBadge"></span>
                    </div>
                    <div class="flex items-center gap-1.5">
                        <span class="text-slate-500 font-medium">Mode:</span>
                        <span id="modalMode" class="font-semibold text-slate-800"></span>
                    </div>
                </div>

                <div>
                    <h3 class="text-xs font-semibold text-slate-900 uppercase tracking-wider mb-1">Description</h3>
                    <p id="modalDescription" class="text-sm text-slate-600 leading-relaxed"></p>
                </div>

                <div>
                    <h3 class="text-xs font-semibold text-slate-900 uppercase tracking-wider mb-1.5">Function Parameters</h3>
                    <div id="modalParametersContainer" class="space-y-1.5"></div>
                </div>

                <div class="pt-2 border-t border-slate-100 text-meta text-slate-500 flex items-center justify-between">
                    <span>Access Roles: <strong id="modalRoles" class="text-slate-700 font-mono"></strong></span>
                    <span id="modalHandler" class="text-slate-500 font-mono"></span>
                </div>
            </div>

            <div class="pt-3 border-t border-slate-100 flex items-center justify-between gap-2">
                <button type="button" onclick="closeAppModal()" class="px-3 py-1.5 rounded-md border border-slate-300 text-xs font-medium text-slate-700 hover:bg-slate-50 transition-colors cursor-pointer">
                    Close
                </button>
                <div id="modalActionButtons" class="flex items-center gap-2"></div>
            </div>
        </div>
    </div>
</div>

<script type="application/json" id="presetsJsonData">
<?= $presetsJson ?>
</script>

<script>
(function () {
    const csrfToken = <?= json_encode(csrf_token()) ?>;
    const installEndpoint = <?= json_encode(base_url('index.php?page=app-store-install')) ?>;
    const uninstallEndpoint = <?= json_encode(base_url('index.php?page=app-store-uninstall')) ?>;
    const toolsUrl = <?= json_encode(base_url('index.php?page=tools')) ?>;

    const presetsData = JSON.parse(document.getElementById('presetsJsonData').textContent || '[]');
    const presetsMap = {};
    presetsData.forEach(p => { presetsMap[p.slug] = p; });

    let activeTab = 'all';
    let currentCategory = 'all';
    let searchQuery = '';
    let currentPage = 1;
    const pageSize = 9;
    const cards = Array.from(document.querySelectorAll('.app-card'));

    function showAppStoreToast(message, isError = false) {
        const toast = document.getElementById('appStoreToast');
        const msg = document.getElementById('appStoreToastMsg');
        msg.textContent = message;
        toast.className = 'rounded-md border px-4 py-2.5 text-xs font-medium flex items-center justify-between gap-3 ' + (
            isError
                ? 'bg-rose-50 border-rose-200 text-rose-800'
                : 'bg-emerald-50 border-emerald-200 text-emerald-800'
        );
        if (window.refreshLucideIcons) window.refreshLucideIcons(toast);
    }

    function hideAppStoreToast() {
        document.getElementById('appStoreToast').classList.add('hidden');
    }

    function setViewTab(tab) {
        activeTab = tab;
        currentPage = 1;
        document.getElementById('tabAll').className = tab === 'all'
            ? 'px-3 py-1.5 rounded bg-slate-900 text-white transition-colors cursor-pointer'
            : 'px-3 py-1.5 rounded text-slate-600 hover:text-slate-900 transition-colors cursor-pointer';
        document.getElementById('tabInstalled').className = tab === 'installed'
            ? 'px-3 py-1.5 rounded bg-slate-900 text-white transition-colors cursor-pointer'
            : 'px-3 py-1.5 rounded text-slate-600 hover:text-slate-900 transition-colors cursor-pointer';
        applyFilters();
    }

    function toggleCategoryFilter(category) {
        currentCategory = (currentCategory === category) ? 'all' : category;
        currentPage = 1;
        applyFilters();
    }

    function resetFilters() {
        activeTab = 'all';
        currentCategory = 'all';
        searchQuery = '';
        currentPage = 1;
        const searchInput = document.getElementById('appSearchInput');
        if (searchInput) searchInput.value = '';
        setViewTab('all');
    }

    function changePage(delta) {
        currentPage += delta;
        applyFilters();
    }

    function applyFilters() {
        const query = searchQuery.trim().toLowerCase();

        // Hide Categories when searching or viewing Installed tab (Cal.diy behavior)
        const catSection = document.getElementById('categoriesSection');
        if (catSection) {
            catSection.classList.toggle('hidden', !!query || activeTab === 'installed');
        }

        document.querySelectorAll('.cat-feature-card').forEach(btn => {
            const isSel = btn.getAttribute('data-cat-card') === currentCategory;
            btn.classList.toggle('ring-2', isSel);
            btn.classList.toggle('ring-slate-900', isSel);
        });

        document.getElementById('clearCatBtn').classList.toggle('hidden', currentCategory === 'all' && !query && activeTab === 'all');

        const matched = cards.filter(card => {
            const cat = card.getAttribute('data-category');
            const title = card.getAttribute('data-title') || '';
            const slug = card.getAttribute('data-slug') || '';
            const desc = card.getAttribute('data-desc') || '';
            const installed = card.getAttribute('data-installed') === '1';
            const isPreset = card.getAttribute('data-preset') === '1';

            if (activeTab === 'installed' && !installed) return false;
            if (activeTab === 'all' && !isPreset) return false;
            if (currentCategory !== 'all' && cat !== currentCategory) return false;
            if (query && !(card.dataset.search || (title + ' ' + slug + ' ' + desc)).includes(query)) return false;
            return true;
        });

        const heading = document.getElementById('gridHeading');
        if (activeTab === 'installed') {
            heading.textContent = 'Installed Apps';
        } else if (currentCategory !== 'all') {
            heading.textContent = currentCategory === 'webhook' ? 'Webhooks' : 'REST APIs';
        } else {
            heading.textContent = 'All Apps';
        }

        const totalMatched = matched.length;
        const totalPages = Math.ceil(totalMatched / pageSize) || 1;
        if (currentPage > totalPages) currentPage = totalPages;
        if (currentPage < 1) currentPage = 1;

        const startIndex = (currentPage - 1) * pageSize;
        const endIndex = startIndex + pageSize;

        cards.forEach(c => c.classList.add('hidden'));
        matched.slice(startIndex, endIndex).forEach(c => c.classList.remove('hidden'));

        const emptyState = document.getElementById('noAppsState');
        const grid = document.getElementById('presetsCardsGrid');
        const paginationBar = document.getElementById('paginationBar');

        if (totalMatched === 0) {
            emptyState.classList.remove('hidden');
            grid.classList.add('hidden');
            paginationBar.classList.add('hidden');
        } else {
            emptyState.classList.add('hidden');
            grid.classList.remove('hidden');
            paginationBar.classList.toggle('hidden', totalPages <= 1);
        }

        const rangeText = document.getElementById('pageRangeText');
        const displayStart = totalMatched === 0 ? 0 : startIndex + 1;
        const displayEnd = Math.min(endIndex, totalMatched);
        rangeText.textContent = `Showing ${displayStart}–${displayEnd} of ${totalMatched}`;

        document.getElementById('prevPageBtn').disabled = (currentPage <= 1);
        document.getElementById('nextPageBtn').disabled = (currentPage >= totalPages);

        const pagePills = document.getElementById('pageNumberPills');
        pagePills.innerHTML = '';
        for (let i = 1; i <= totalPages; i++) {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.textContent = i;
            btn.className = `w-7 h-7 rounded-md text-xs font-medium transition-colors cursor-pointer ${
                i === currentPage ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-100 border border-slate-200'
            }`;
            btn.onclick = () => { currentPage = i; applyFilters(); };
            pagePills.appendChild(btn);
        }
    }

    function syncPresetState(slug, isInstalled) {
        if (presetsMap[slug]) presetsMap[slug].is_installed = isInstalled;

        const card = cards.find(c => c.getAttribute('data-slug') === slug);
        if (card) {
            card.setAttribute('data-installed', isInstalled ? '1' : '0');
            const badge = card.querySelector('.app-installed-badge');
            if (badge) badge.classList.toggle('hidden', !isInstalled);

            const btn = card.querySelector('.app-install-btn');
            if (btn) {
                btn.className = 'app-install-btn inline-flex items-center justify-center gap-1 px-3 py-1.5 text-xs font-medium rounded-md border border-slate-300 transition cursor-pointer ' + (
                    isInstalled ? 'text-slate-600 hover:bg-slate-50' : 'text-slate-900 hover:bg-slate-100'
                );
                btn.innerHTML = isInstalled
                    ? '<span>Remove</span>'
                    : '<i data-lucide="plus" class="w-3.5 h-3.5"></i><span>Install</span>';
                if (window.refreshLucideIcons) window.refreshLucideIcons(btn);
            }
        }

        const totalInstalled = Object.values(presetsMap).filter(p => p.is_installed).length;
        const countEl = document.getElementById('installedTabCount');
        if (countEl) countEl.textContent = String(totalInstalled);

        applyFilters();
    }

    async function toggleInstallPreset(slug, btnEl) {
        const preset = presetsMap[slug];
        if (!preset) return;
        const installing = !preset.is_installed;

        if (btnEl) {
            btnEl.disabled = true;
            btnEl.textContent = installing ? 'Installing...' : 'Removing...';
        }

        try {
            const form = new URLSearchParams();
            form.set('csrf_token', csrfToken);
            if (installing) {
                form.set('preset_slug', slug);
            } else {
                form.set('tool_slug', slug);
            }

            const res = await fetch(installing ? installEndpoint : uninstallEndpoint, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
                body: form.toString(),
                credentials: 'same-origin'
            });

            if (!res.ok) {
                throw new Error('Request failed (' + res.status + ')');
            }

            syncPresetState(slug, installing);
            showAppStoreToast(installing
                ? `"${preset.title}" installed and activated.`
                : `"${preset.title}" removed from your tools.`);
        } catch (err) {
            syncPresetState(slug, preset.is_installed);
            showAppStoreToast('Action failed: ' + err.message, true);
        } finally {
            if (btnEl) btnEl.disabled = false;
        }
    }

    cards.forEach(card => {
        card.dataset.search = [card.getAttribute('data-title') || '', card.getAttribute('data-slug') || '', card.getAttribute('data-desc') || ''].join(' ');
    });
    document.getElementById('appSearchInput').addEventListener('input', (window.WGCore?.debounce || ((fn) => fn))(function (e) {
        searchQuery = e.target.value;
        currentPage = 1;
        applyFilters();
    }, 110));

    const modal = document.getElementById('appModal');

    function openAppModal(slug) {
        const preset = presetsMap[slug];
        if (!preset) return;

        const iconContainer = document.getElementById('modalIconContainer');
        iconContainer.className = 'w-12 h-12 rounded-md border flex items-center justify-center shrink-0 ' + (preset.icon_bg || 'bg-slate-50 text-slate-700 border-slate-200');
        iconContainer.innerHTML = `<i data-lucide="${escapeHtml(preset.lucide || 'blocks')}" class="w-6 h-6"></i>`;

        document.getElementById('modalTitle').textContent = preset.title;
        document.getElementById('modalCategoryBadge').textContent = preset.category_label || preset.category;
        document.getElementById('modalSlug').textContent = preset.slug;
        document.getElementById('modalMode').textContent = preset.recommended_mode || 'All Modes';
        document.getElementById('modalDescription').textContent = preset.description;
        document.getElementById('modalRoles').textContent = (preset.rbac_roles || []).join(', ') || 'admin';

        let execDesc = '';
        if (preset.execution_config && preset.execution_config.url) {
            execDesc = 'HTTP ' + (preset.execution_config.method || 'GET');
        } else if (preset.execution_config && preset.execution_config.target_url) {
            execDesc = 'Webhook POST';
        }
        document.getElementById('modalHandler').textContent = execDesc;

        const statusBadge = document.getElementById('modalStatusBadge');
        if (preset.is_installed) {
            statusBadge.className = 'px-2 py-0.5 rounded-md text-xs font-medium bg-emerald-50 text-emerald-700 border border-emerald-200';
            statusBadge.textContent = 'Installed';
        } else {
            statusBadge.className = 'px-2 py-0.5 rounded-md text-xs font-medium bg-slate-100 text-slate-600 border border-slate-200';
            statusBadge.textContent = 'Available';
        }

        const paramsContainer = document.getElementById('modalParametersContainer');
        paramsContainer.innerHTML = '';
        const params = preset.parameters || [];
        if (params.length === 0) {
            paramsContainer.innerHTML = '<p class="text-xs text-slate-500 italic">No parameters required — executes directly.</p>';
        } else {
            params.forEach(p => {
                const item = document.createElement('div');
                item.className = 'p-2.5 rounded-md bg-slate-50 border border-slate-200/70 text-xs flex flex-col gap-1';
                item.innerHTML = `
                    <div class="flex items-center justify-between">
                        <div class="flex items-center gap-1.5">
                            <span class="font-mono font-semibold text-slate-800">${escapeHtml(p.name)}</span>
                            <span class="text-meta font-mono px-1.5 py-0.5 rounded bg-slate-200/80 text-slate-600">${escapeHtml(p.type)}</span>
                        </div>
                        <span class="text-meta font-semibold ${p.required ? 'text-amber-700' : 'text-slate-500'}">${p.required ? 'Required' : 'Optional'}</span>
                    </div>
                    ${p.description ? `<p class="text-meta text-slate-500">${escapeHtml(p.description)}</p>` : ''}
                `;
                paramsContainer.appendChild(item);
            });
        }

        const actionButtons = document.getElementById('modalActionButtons');
        actionButtons.innerHTML = '';

        if (preset.is_installed) {
            actionButtons.innerHTML = `
                <a href="${escapeHtml(toolsUrl)}" class="px-3 py-1.5 text-xs font-medium text-emerald-700 bg-emerald-50 hover:bg-emerald-100 rounded-md border border-emerald-200 transition-colors">
                    Manage in Tools
                </a>
                <button type="button" id="modalUninstallBtn" class="px-3 py-1.5 text-xs font-medium text-rose-600 hover:bg-rose-50 rounded-md border border-rose-200 transition-colors cursor-pointer">
                    Remove
                </button>
            `;
            document.getElementById('modalUninstallBtn').onclick = async function () {
                await toggleInstallPreset(preset.slug, this);
                closeAppModal();
            };
        } else {
            actionButtons.innerHTML = `
                <button type="button" id="modalInstallBtn" class="inline-flex items-center gap-1 px-3.5 py-1.5 rounded-md text-xs font-medium bg-slate-900 hover:bg-slate-800 text-white transition-colors cursor-pointer">
                    <i data-lucide="plus" class="w-3.5 h-3.5"></i>
                    <span>Install Tool</span>
                </button>
            `;
            document.getElementById('modalInstallBtn').onclick = async function () {
                await toggleInstallPreset(preset.slug, this);
                closeAppModal();
            };
        }

        modal.classList.remove('hidden');
        document.body.style.overflow = 'hidden';
        if (window.refreshLucideIcons) window.refreshLucideIcons(modal);
    }

    function closeAppModal() {
        modal.classList.add('hidden');
        document.body.style.overflow = '';
    }

    function escapeHtml(str) {
        if (!str) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    const onAppStoreKeydown = function (e) {
        if (e.key === 'Escape' && modal && !modal.classList.contains('hidden')) {
            closeAppModal();
        }
    };
    document.addEventListener('keydown', onAppStoreKeydown);

    window.setViewTab = setViewTab;
    window.toggleCategoryFilter = toggleCategoryFilter;
    window.resetFilters = resetFilters;
    window.changePage = changePage;
    window.toggleInstallPreset = toggleInstallPreset;
    window.openAppModal = openAppModal;
    window.closeAppModal = closeAppModal;
    window.hideAppStoreToast = hideAppStoreToast;

    if (window.WGNavShell && typeof window.WGNavShell.registerCleanup === 'function') {
        window.WGNavShell.registerCleanup(function () {
            document.removeEventListener('keydown', onAppStoreKeydown);
            document.body.style.overflow = '';
        });
    }

    applyFilters();
    if (window.refreshLucideIcons) window.refreshLucideIcons();
})();
</script>
