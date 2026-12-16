<h1 class="sr-only">Custom tools</h1>
<!-- Tools & Integrations View (Compact Toolbar, Cal.diy + Lucide Style) -->
<div class="space-y-5 mb-8">
    <!-- Compact Single-Row Toolbar (title comes from top navbar) -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pb-3.5 border-b border-slate-200">
        <div class="inline-flex p-0.5 bg-white rounded-md border border-slate-200 self-start">
            <button type="button" onclick="switchMainTab('tools')" id="mainTabToolsBtn" class="main-view-tab px-3 py-1 text-xs font-medium rounded bg-slate-900 text-white transition-all cursor-pointer">
                Custom Tools (<?= count($userTools) ?>)
            </button>
            <button type="button" onclick="switchMainTab('invocations')" id="mainTabInvocationsBtn" class="main-view-tab px-3 py-1 text-xs font-medium rounded text-slate-600 hover:text-slate-900 transition-all cursor-pointer">
                Execution Log (<?= count($recentInvocations) ?>)
            </button>
        </div>

        <div class="flex items-center gap-2 flex-wrap">
            <!-- Unified ZIP Package Dropdown (Export & Import) -->
            <div class="relative inline-block text-left" id="zipDropdownContainer">
                <button type="button" id="zipDropdownTrigger" onclick="toggleZipDropdown(event)" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-md text-xs font-medium bg-white hover:bg-slate-50 text-slate-700 border border-slate-300 transition-all cursor-pointer" aria-haspopup="true" aria-expanded="false" title="ZIP Package Tools (Import / Export)">
                    <i data-lucide="package" class="w-3.5 h-3.5 text-slate-500"></i>
                    <span id="zipDropdownTriggerText">ZIP Package</span>
                    <i data-lucide="chevron-down" class="w-3.5 h-3.5 text-slate-400"></i>
                </button>
                <div id="zipDropdownMenu" class="hidden absolute right-0 mt-1.5 w-52 rounded-lg bg-white border border-slate-200 shadow-xl py-1 z-50">
                    <button type="button" onclick="closeZipDropdown(); toggleExportMode();" class="w-full flex items-center gap-2.5 px-3.5 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 hover:text-slate-900 transition-colors text-left cursor-pointer">
                        <i data-lucide="download" class="w-4 h-4 text-slate-500"></i>
                        <div>
                            <div class="font-semibold text-slate-800">Export ZIP</div>
                            <div class="text-[10px] text-slate-400">Bundle selected tools into package</div>
                        </div>
                    </button>
                    <div class="border-t border-slate-100 my-1"></div>
                    <button type="button" onclick="closeZipDropdown(); openToolsImportModal();" class="w-full flex items-center gap-2.5 px-3.5 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 hover:text-slate-900 transition-colors text-left cursor-pointer">
                        <i data-lucide="upload" class="w-4 h-4 text-slate-500"></i>
                        <div>
                            <div class="font-semibold text-slate-800">Import ZIP</div>
                            <div class="text-[10px] text-slate-400">Upload &amp; inspect a tools archive</div>
                        </div>
                    </button>
                </div>
            </div>

            <!-- Delete Multiple Tools Button -->
            <button type="button" id="bulkDeleteToggleBtn" onclick="toggleDeleteMode()" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-md text-xs font-medium bg-white hover:bg-rose-50 text-slate-700 hover:text-rose-700 border border-slate-300 hover:border-rose-200 transition-all cursor-pointer" title="Select and delete multiple tools">
                <i data-lucide="trash-2" class="w-3.5 h-3.5 text-rose-500"></i>
                <span id="bulkDeleteToggleBtnText">Delete</span>
            </button>

            <button type="button" onclick="openAiImporterModal()" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-md text-xs font-medium bg-white hover:bg-slate-50 text-slate-700 border border-slate-300 transition-all cursor-pointer">
                <i data-lucide="code-2" class="w-3.5 h-3.5 text-indigo-600"></i>
                <span>Import cURL / AI</span>
            </button>
            <button type="button" onclick="openCustomToolDrawer()" class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-md text-xs font-medium bg-slate-900 hover:bg-slate-800 text-white transition-all cursor-pointer">
                <i data-lucide="plus" class="w-3.5 h-3.5"></i>
                <span>New Tool</span>
            </button>
        </div>
    </div>

    <!-- Filter & Search (For Custom Tools View) -->
    <div id="toolsFilterBar" class="flex flex-col sm:flex-row sm:items-center justify-between gap-2.5">
            <div class="flex items-center gap-1 overflow-x-auto pb-1 sm:pb-0" id="toolCategoryTabs">
                <button type="button" onclick="filterTools('all', this)" class="tool-cat-btn px-2.5 py-1 rounded-md text-xs font-semibold bg-slate-900 text-white shadow-2xs transition-all shrink-0 cursor-pointer">
                    All
                </button>
                <button type="button" onclick="filterTools('rest_api', this)" class="tool-cat-btn px-2.5 py-1 rounded-md text-xs font-semibold text-slate-600 hover:bg-slate-100 hover:text-slate-900 transition-all shrink-0 cursor-pointer">
                    REST
                </button>
                <button type="button" onclick="filterTools('shared_env_api', this)" class="tool-cat-btn px-2.5 py-1 rounded-md text-xs font-semibold text-slate-600 hover:bg-slate-100 hover:text-slate-900 transition-all shrink-0 cursor-pointer">
                    Production
                </button>
                <button type="button" onclick="filterTools('webhook', this)" class="tool-cat-btn px-2.5 py-1 rounded-md text-xs font-semibold text-slate-600 hover:bg-slate-100 hover:text-slate-900 transition-all shrink-0 cursor-pointer">
                    Webhook
                </button>
            </div>

            <div class="relative w-full sm:w-56">
                <span class="absolute inset-y-0 left-0 pl-2.5 flex items-center pointer-events-none text-slate-400">
                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                </span>
                <input type="text" id="toolSearchInput" oninput="handleSearchTools(this.value)" placeholder="Search tools..." class="w-full text-xs pl-8 pr-2.5 py-1 border border-slate-200 rounded-lg bg-white focus:ring-2 focus:ring-slate-900/10 focus:border-slate-800 transition-all">
            </div>
        </div>
    </div>

    <!-- VIEW 1: TOOLS GRID -->
    <div id="viewToolsSection">
        <!-- Built-in System Tools Section -->
        <?php if (!empty($systemToolsList)): ?>
        <div id="builtInSystemToolsSection" class="mb-5 bg-white border border-slate-200 rounded-xl p-4">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 mb-3">
                <div>
                    <h3 class="text-xs font-semibold text-slate-900 uppercase tracking-wider">Built-in System Tools</h3>
                    <p class="text-[11px] text-slate-500 mt-0.5">Enable or disable built-in capabilities. Mode, admin-only access, and confirmation rules are enforced in code.</p>
                </div>
                <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded text-[10px] font-medium bg-slate-100 text-slate-600 border border-slate-200 self-start sm:self-auto">
                    Registry-Protected
                </span>
            </div>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                <?php foreach ($systemToolsList as $sysTool):
                    $slug = (string) $sysTool['tool_slug'];
                    $isEnabled = !empty($sysTool['enabled']);
                    $confMode = (string) ($sysTool['confirmation_mode'] ?? 'always');
                    $confLabel = $confMode === 'delete_only' ? 'Confirm on Delete' : ($confMode === 'none' ? 'Read-Only' : 'Confirm Required');
                    $confBadgeClass = $confMode === 'none'
                        ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                        : 'bg-amber-50 text-amber-700 border-amber-200';
                ?>
                <div class="border border-slate-200 rounded-lg p-3 bg-slate-50/40 flex flex-col justify-between gap-2.5" data-system-tool-card="<?= e($slug) ?>">
                    <div>
                        <div class="flex items-start justify-between gap-2">
                            <div class="min-w-0">
                                <div class="text-xs font-semibold text-slate-900 truncate"><?= e($sysTool['display_name']) ?></div>
                                <span class="inline-block mt-0.5 font-mono text-[10px] px-1.5 py-0.5 rounded bg-slate-100 text-slate-600"><?= e($slug) ?></span>
                            </div>
                            <button type="button"
                                    role="switch"
                                    aria-checked="<?= $isEnabled ? 'true' : 'false' ?>"
                                    data-enabled="<?= $isEnabled ? '1' : '0' ?>"
                                    onclick="handleSystemToolToggle('<?= e($slug) ?>', this)"
                                    class="relative inline-flex h-5 w-9 shrink-0 cursor-pointer rounded-full border-2 border-transparent transition-colors duration-200 ease-in-out focus:outline-none focus:ring-2 focus:ring-slate-900/20 <?= $isEnabled ? 'bg-emerald-600' : 'bg-slate-300' ?>"
                                    title="Toggle <?= e($sysTool['display_name']) ?>">
                                <span class="pointer-events-none inline-block h-4 w-4 transform rounded-full bg-white shadow-sm ring-0 transition duration-200 ease-in-out <?= $isEnabled ? 'translate-x-4' : 'translate-x-0' ?>"></span>
                            </button>
                        </div>
                        <p class="text-[11px] text-slate-600 mt-2 leading-relaxed"><?= e($sysTool['description']) ?></p>
                    </div>
                    <div class="flex flex-wrap items-center gap-1.5 pt-1 border-t border-slate-200/70">
                        <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-semibold bg-indigo-50 text-indigo-700 border border-indigo-200">
                            <?= e(ucfirst((string) $sysTool['agent_mode'])) ?>
                        </span>
                        <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-semibold bg-rose-50 text-rose-700 border border-rose-200">
                            Admin Only
                        </span>
                        <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-semibold border <?= e($confBadgeClass) ?>">
                            <?= e($confLabel) ?>
                        </span>
                        <?php if (!empty($sysTool['requires_connector']) && empty($sysTool['connector_ready'])): ?>
                        <a href="<?= e(base_url('ai-credentials')) ?>" class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-semibold bg-slate-100 text-slate-600 border border-slate-300 hover:bg-slate-200 transition-colors" title="Configure an active SMTP or Email API connector in AI & Email">
                            Needs Email Connector
                        </a>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3.5 <?= !$userTools ? 'hidden' : '' ?>" id="toolsCardsGrid">
            <?php foreach ($userTools as $tool): 
                $cat = $tool['category'];
                $paramsCount = count($tool['parameters_schema']['properties'] ?? []);
                $method = $cat === 'rest_api' ? ($tool['execution_config']['method'] ?? 'GET') : ($cat === 'webhook' ? 'POST' : ($cat === 'shared_env_api' ? 'PROD' : 'BUILTIN'));
                $targetUrl = $cat === 'rest_api' ? ($tool['execution_config']['url'] ?? '') : ($cat === 'webhook' ? ($tool['execution_config']['target_url'] ?? '') : ($cat === 'shared_env_api' ? ($tool['execution_config']['base_url'] ?? '') : ($tool['execution_config']['handler'] ?? $tool['tool_slug'])));
            ?>
                <div class="tool-card bg-white rounded-xl border border-slate-200/90 hover:border-slate-300 p-3.5 shadow-2xs hover:shadow-card transition-all flex flex-col justify-between group relative" data-tool-id="<?= (int) $tool['id'] ?>" data-tool-slug="<?= e($tool['tool_slug']) ?>" data-category="<?= e($cat) ?>" data-tool="<?= htmlspecialchars(json_encode($tool, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>" onclick="handleCardClick(this, event)">
                    <div>
                        <!-- Header: Method Badge, Title, Toggle, Selection Indicators -->
                        <div class="flex items-start justify-between gap-2 mb-2">
                            <div class="flex items-center gap-1.5 min-w-0 flex-1">
                                <span class="px-1.5 py-0.5 rounded text-[10px] font-mono font-bold uppercase shrink-0 <?= $cat === 'rest_api' ? 'bg-sky-50 text-sky-700 border border-sky-200/80' : ($cat === 'shared_env_api' ? 'bg-purple-50 text-purple-700 border border-purple-200/80' : ($cat === 'webhook' ? 'bg-amber-50 text-amber-700 border border-amber-200/80' : 'bg-slate-100 text-slate-700 border border-slate-200')) ?>">
                                    <?= e($method) ?>
                                </span>
                                <h3 class="text-xs font-bold text-slate-900 group-hover:text-indigo-600 transition-colors truncate" title="<?= e($tool['display_name']) ?>">
                                    <?= e($tool['display_name']) ?>
                                </h3>
                            </div>

                            <div class="flex items-center gap-1 shrink-0">
                                <button type="button" onclick="handleToolToggle(<?= (int) $tool['id'] ?>, this, event)" class="tool-toggle-btn inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-semibold border transition-colors cursor-pointer <?= !empty($tool['is_active']) ? 'bg-emerald-50 text-emerald-700 border-emerald-200 hover:bg-emerald-100' : 'bg-slate-100 text-slate-500 border-slate-200 hover:bg-slate-200' ?>" data-active="<?= !empty($tool['is_active']) ? '1' : '0' ?>" title="<?= !empty($tool['is_active']) ? 'Disable tool' : 'Enable tool' ?>">
                                    <span class="w-1.5 h-1.5 rounded-full <?= !empty($tool['is_active']) ? 'bg-emerald-500' : 'bg-slate-400' ?>"></span>
                                    <span class="toggle-status-text"><?= !empty($tool['is_active']) ? 'Active' : 'Off' ?></span>
                                </button>

                                <!-- Export Selection Indicator -->
                                <div class="export-indicator-wrap hidden" title="Select tool for export">
                                    <div class="w-5 h-5 rounded-full border-2 border-slate-300 bg-white flex items-center justify-center transition-all duration-150 export-radio-circle shadow-2xs group-hover:border-indigo-400">
                                        <svg class="w-3 h-3 text-white hidden export-check-svg" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7"/></svg>
                                    </div>
                                </div>

                                <!-- Delete Selection Indicator -->
                                <div class="delete-indicator-wrap hidden" title="Select tool for deletion">
                                    <div class="w-5 h-5 rounded-md border-2 border-slate-300 bg-white flex items-center justify-center transition-all duration-150 delete-check-box shadow-2xs group-hover:border-rose-400">
                                        <svg class="w-3.5 h-3.5 text-white hidden delete-check-svg" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7"/></svg>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Slug & Target URL Line -->
                        <div class="flex items-center gap-1.5 mb-2 font-mono text-[10px] text-slate-500 bg-slate-50/80 px-2 py-1 rounded border border-slate-200/60 truncate">
                            <span class="text-slate-800 font-semibold shrink-0"><?= e($tool['tool_slug']) ?></span>
                            <span class="text-slate-300">|</span>
                            <span class="truncate text-slate-600" title="<?= e($targetUrl) ?>"><?= e($targetUrl) ?></span>
                        </div>

                        <!-- Description (Compact 2 Lines Max) -->
                        <p class="text-[11px] text-slate-500 line-clamp-2 leading-relaxed mb-3 min-h-[2rem]">
                            <?= e($tool['description']) ?>
                        </p>

                        <!-- Meta Chips: Parameters -->
                        <div class="flex items-center justify-between text-[10px] pb-2 text-slate-400">
                            <span class="font-mono text-slate-600 bg-slate-100/80 px-1.5 py-0.5 rounded">
                                <?= $paramsCount ?> param<?= $paramsCount === 1 ? '' : 's' ?>
                            </span>
                            <div class="flex items-center gap-1">
                                <?php foreach (($tool['rbac_roles'] ?? []) as $r): ?>
                                    <span class="px-1 py-0.2 rounded text-[9px] font-mono uppercase <?= $r === 'admin' ? 'bg-purple-50 text-purple-700' : ($r === 'customer' ? 'bg-blue-50 text-blue-700' : 'bg-slate-100 text-slate-600') ?>">
                                        <?= e($r) ?>
                                    </span>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>

                    <!-- Footer Actions: Test, Edit, Delete -->
                    <div class="tool-card-footer pt-2 border-t border-slate-100 flex items-center justify-between gap-1.5 transition-opacity">
                        <button type="button" onclick="handleToolTest(this)" class="inline-flex items-center gap-1 px-2.5 py-1 text-[11px] font-semibold text-slate-700 hover:text-slate-900 bg-slate-50 hover:bg-slate-100 border border-slate-200 rounded-md transition-colors cursor-pointer active:scale-95">
                            <svg class="w-3 h-3 text-slate-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14.752 11.168l-3.197-2.132A1 1 0 0010 9.87v4.263a1 1 0 001.555.832l3.197-2.132a1 1 0 000-1.664z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                            <span>Test</span>
                        </button>

                        <div class="flex items-center gap-1">
                            <button type="button" onclick="handleToolEdit(this)" class="inline-flex items-center gap-1 px-2 py-1 text-[11px] font-semibold text-slate-600 hover:text-indigo-600 hover:bg-slate-50 rounded-md transition-colors cursor-pointer">
                                <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
                                <span>Edit</span>
                            </button>
                            <button type="button" onclick="handleSingleToolDelete(<?= (int) $tool['id'] ?>, '<?= e(addslashes($tool['display_name'])) ?>', this, event)" class="w-6 h-6 inline-flex items-center justify-center text-slate-400 hover:text-rose-600 hover:bg-rose-50 rounded-md transition-colors cursor-pointer" title="Delete tool">
                                <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                            </button>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <div id="toolsEmptyState" class="<?= $userTools ? 'hidden' : '' ?> bg-white rounded-xl border border-dashed border-slate-200 p-8 text-center shadow-2xs">
            <div class="w-10 h-10 rounded-lg bg-slate-100 text-slate-500 flex items-center justify-center mx-auto mb-2.5">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
            </div>
            <h3 class="text-xs font-bold text-slate-900 mb-1">No Tools Configured</h3>
            <p class="text-xs text-slate-500 max-w-sm mx-auto mb-4">Add a custom REST endpoint or import a ZIP package to get started.</p>
            <div class="flex items-center justify-center gap-2">
                <button type="button" onclick="openCustomToolDrawer()" class="px-3.5 py-1.5 bg-slate-900 hover:bg-slate-800 text-white text-xs font-semibold rounded-lg shadow-2xs transition-all cursor-pointer">
                    + Add Tool
                </button>
                <button type="button" onclick="openToolsImportModal()" class="px-3.5 py-1.5 bg-indigo-50 hover:bg-indigo-100 text-indigo-700 border border-indigo-200/90 text-xs font-semibold rounded-lg shadow-2xs transition-all cursor-pointer">
                    Import ZIP Package
                </button>
            </div>
        </div>
    </div>

    <!-- Floating Export Selection Action Bar (Compact) -->
    <div id="exportSelectionBar" class="fixed bottom-5 left-1/2 -translate-x-1/2 w-max max-w-[calc(100vw-1.5rem)] z-40 hidden animate-in fade-in slide-in-from-bottom-4 duration-200">
        <div class="bg-slate-900/95 backdrop-blur-md text-white border border-slate-700/80 rounded-xl shadow-2xl px-3 py-2 flex flex-wrap items-center justify-center gap-2">
            <span class="px-2 py-0.5 rounded-full text-[11px] bg-indigo-500/25 text-indigo-200 font-mono font-semibold whitespace-nowrap" id="exportSelectionCountBadge">0 selected</span>
            <div class="h-3.5 w-px bg-slate-700 hidden sm:block"></div>
            <button type="button" onclick="selectAllExportTools()" class="px-2 py-1 rounded-lg text-[11px] font-medium text-slate-300 hover:text-white hover:bg-slate-800 transition-colors cursor-pointer whitespace-nowrap">
                Select All
            </button>
            <button type="button" onclick="deselectAllExportTools()" class="px-2 py-1 rounded-lg text-[11px] font-medium text-slate-300 hover:text-white hover:bg-slate-800 transition-colors cursor-pointer whitespace-nowrap">
                Clear
            </button>
            <button type="button" id="submitExportPackageBtn" onclick="submitExportPackage()" disabled class="px-3 py-1 rounded-lg text-[11px] font-semibold bg-indigo-600 hover:bg-indigo-500 disabled:opacity-40 disabled:cursor-not-allowed text-white shadow-2xs transition-all active:scale-[0.98] cursor-pointer whitespace-nowrap">
                Export
            </button>
            <button type="button" onclick="exitExportMode()" class="px-2 py-1 rounded-lg text-[11px] font-medium text-slate-400 hover:text-slate-200 transition-colors cursor-pointer whitespace-nowrap">
                Cancel
            </button>
        </div>
    </div>

    <!-- Floating Bulk Delete Action Bar (Compact) -->
    <div id="deleteSelectionBar" class="fixed bottom-5 left-1/2 -translate-x-1/2 w-max max-w-[calc(100vw-1.5rem)] z-40 hidden animate-in fade-in slide-in-from-bottom-4 duration-200">
        <div class="bg-slate-900/95 backdrop-blur-md text-white border border-rose-500/30 rounded-xl shadow-2xl px-3 py-2 flex flex-wrap items-center justify-center gap-2">
            <span class="px-2 py-0.5 rounded-full text-[11px] bg-rose-500/25 text-rose-200 font-mono font-semibold whitespace-nowrap" id="deleteSelectionCountBadge">0 selected</span>
            <div class="h-3.5 w-px bg-slate-700 hidden sm:block"></div>
            <button type="button" onclick="selectAllDeleteTools()" class="px-2 py-1 rounded-lg text-[11px] font-medium text-slate-300 hover:text-white hover:bg-slate-800 transition-colors cursor-pointer whitespace-nowrap">
                Select All
            </button>
            <button type="button" onclick="deselectAllDeleteTools()" class="px-2 py-1 rounded-lg text-[11px] font-medium text-slate-300 hover:text-white hover:bg-slate-800 transition-colors cursor-pointer whitespace-nowrap">
                Clear
            </button>
            <button type="button" id="submitBulkDeleteBtn" onclick="submitBulkDelete()" disabled class="px-3 py-1 rounded-lg text-[11px] font-semibold bg-rose-600 hover:bg-rose-500 disabled:opacity-40 disabled:cursor-not-allowed text-white shadow-2xs transition-all active:scale-[0.98] cursor-pointer whitespace-nowrap">
                Delete
            </button>
            <button type="button" onclick="exitDeleteMode()" class="px-2 py-1 rounded-lg text-[11px] font-medium text-slate-400 hover:text-slate-200 transition-colors cursor-pointer whitespace-nowrap">
                Cancel
            </button>
        </div>
    </div>

    <!-- Toast Notification Container (Bottom Right) -->
    <div id="toastContainer" class="fixed bottom-5 right-5 z-[9999] flex flex-col gap-2.5 pointer-events-none max-w-sm w-full"></div>

    <!-- VIEW 2: EXECUTION LOG TABLE -->
    <div id="viewInvocationsSection" class="hidden space-y-3">
        <div class="bg-white rounded-lg border border-slate-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs border-collapse">
                    <thead class="bg-slate-50 border-b border-slate-200 text-slate-500 font-semibold uppercase text-[10px] tracking-wider">
                        <tr>
                            <th class="px-4 py-2.5 whitespace-nowrap w-16">S.No</th>
                            <th class="px-4 py-2.5 whitespace-nowrap">Caller</th>
                            <th class="px-4 py-2.5 whitespace-nowrap">Tool</th>
                            <th class="px-4 py-2.5 whitespace-nowrap">Status</th>
                            <th class="px-4 py-2.5 text-right whitespace-nowrap">Action</th>
                        </tr>
                    </thead>
                    <tbody id="invocationsTableBody" class="divide-y divide-slate-100 text-xs">
                        <?php foreach ($recentInvocations as $idx => $inv): ?>
                            <tr class="invocation-row hover:bg-slate-50/70 transition-colors">
                                <td class="px-4 py-2.5 text-slate-500 font-mono whitespace-nowrap"><?= $idx + 1 ?></td>
                                <td class="px-4 py-2.5 text-slate-900 font-mono whitespace-nowrap"><?= e($inv['caller_phone'] ?: 'unknown') ?></td>
                                <td class="px-4 py-2.5 text-slate-900 font-medium font-mono whitespace-nowrap"><?= e($inv['tool_name']) ?></td>
                                <td class="px-4 py-2.5 whitespace-nowrap">
                                    <span class="px-2 py-0.5 rounded text-[10px] font-semibold uppercase <?= $inv['status'] === 'success' ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : ($inv['status'] === 'denied' ? 'bg-amber-50 text-amber-700 border border-amber-200' : 'bg-rose-50 text-rose-700 border border-rose-200') ?>">
                                        <?= e(strtoupper($inv['status'])) ?>
                                    </span>
                                </td>
                                <td class="px-4 py-2.5 text-right whitespace-nowrap">
                                    <button type="button" onclick="openInvocationDetails(<?= e(json_encode($inv, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)) ?>)"
                                        class="inline-flex items-center gap-1 px-2.5 py-1 rounded-md border border-slate-300 bg-white hover:bg-slate-50 text-[11px] font-medium text-slate-700 transition-colors cursor-pointer">
                                        <i data-lucide="eye" class="w-3 h-3 text-slate-500"></i>
                                        <span>Details</span>
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>

                        <?php if (!$recentInvocations): ?>
                            <tr>
                                <td colspan="5" class="px-4 py-10 text-center text-slate-400 text-xs">
                                    No executions recorded yet.
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Execution Log Pagination -->
        <div id="invocationsPaginationBar" class="hidden flex items-center justify-between gap-3 bg-white rounded-lg border border-slate-200 px-4 py-2.5">
            <span id="invocationsPageRange" class="text-xs text-slate-500"></span>
            <div class="flex items-center gap-1.5">
                <button type="button" id="invocationsPrevBtn" onclick="changeInvocationsPage(-1)" class="px-2.5 py-1 text-xs font-medium rounded-md border border-slate-200 text-slate-600 hover:bg-slate-50 disabled:opacity-40 disabled:cursor-not-allowed cursor-pointer">
                    Prev
                </button>
                <div id="invocationsPagePills" class="flex items-center gap-1"></div>
                <button type="button" id="invocationsNextBtn" onclick="changeInvocationsPage(1)" class="px-2.5 py-1 text-xs font-medium rounded-md border border-slate-200 text-slate-600 hover:bg-slate-50 disabled:opacity-40 disabled:cursor-not-allowed cursor-pointer">
                    Next
                </button>
            </div>
        </div>
    </div>
</div>

<!-- ========================================================= -->
<!-- CUSTOM TOOL BUILDER DRAWER (REDESIGNED)                   -->
<!-- ========================================================= -->
<div id="customToolDrawer" class="fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-xs flex items-center justify-center p-3 sm:p-5 hidden">
    <div class="bg-white rounded-2xl max-w-3xl w-full shadow-2xl max-h-[92vh] flex flex-col overflow-hidden border border-slate-200/90 animate-in fade-in zoom-in-95 duration-150">
        <!-- Drawer Header -->
        <div class="px-6 py-4 border-b border-slate-100 flex items-center justify-between bg-slate-50/50">
            <div class="flex items-center gap-3">
                <div class="w-9 h-9 rounded-xl bg-slate-900 text-white flex items-center justify-center shadow-xs">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                </div>
                <div>
                    <h3 id="toolDrawerTitle" class="text-sm font-bold text-slate-900 tracking-tight">Add Custom Tool</h3>
                    <p class="text-xs text-slate-500">Define an API or webhook the AI agent can execute during conversations.</p>
                </div>
            </div>
            <button type="button" onclick="closeCustomToolDrawer()" class="w-8 h-8 rounded-lg flex items-center justify-center text-slate-400 hover:text-slate-700 hover:bg-slate-100 transition-colors cursor-pointer" aria-label="Close">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>

        <!-- Drawer Body -->
        <form id="customToolForm" autocomplete="off" onsubmit="handleCustomToolSubmit(event)" class="flex-1 overflow-y-auto custom-scrollbar p-6 space-y-5">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="tool_id" id="modalToolId" value="0">

            <!-- 1. TOOL NAME, SLUG & DESCRIPTION -->
            <div class="space-y-3.5">
                <div class="flex items-center justify-between">
                    <span class="text-xs font-semibold text-slate-900">Tool Identity</span>
                    <label class="inline-flex items-center gap-2 cursor-pointer select-none">
                        <input type="checkbox" name="is_active" id="modalIsActive" value="1" checked class="sr-only peer">
                        <div class="w-9 h-5 bg-slate-200 peer-focus:outline-none rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-slate-300 after:border after:rounded-full after:h-4 after:w-4 after:transition-all peer-checked:bg-emerald-500 relative"></div>
                        <span class="text-xs font-medium text-slate-700">Active</span>
                    </label>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Tool Name *</label>
                        <input type="text" name="display_name" id="modalDisplayName" required oninput="autoGenerateSlug(this.value)" placeholder="e.g. Check Order Status" class="w-full text-xs px-3 py-2 border border-slate-300 rounded-md bg-white focus:ring-2 focus:ring-slate-900/15 focus:border-slate-900 transition-all">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Tool Slug (Function ID) *</label>
                        <input type="text" name="tool_slug" id="modalToolSlug" required placeholder="check_order_status" class="w-full text-xs font-mono px-3 py-2 border border-slate-300 rounded-md bg-slate-50/70 focus:bg-white focus:ring-2 focus:ring-slate-900/15 focus:border-slate-900 transition-all">
                    </div>
                </div>

                <div>
                    <div class="flex items-center justify-between mb-1">
                        <label class="block text-xs font-medium text-slate-700">Description for AI *</label>
                        <button type="button" id="btnAiWriteDesc" onclick="aiWriteToolDescription()" class="inline-flex items-center gap-1 px-2 py-0.5 rounded text-[11px] font-medium text-indigo-700 bg-indigo-50 hover:bg-indigo-100 border border-indigo-200 transition-colors cursor-pointer">
                            <i data-lucide="sparkles" class="w-3 h-3"></i>
                            <span>AI Write</span>
                        </button>
                    </div>
                    <textarea name="description" id="modalDescription" rows="2" required placeholder="Tell the AI when to call this tool..." class="w-full text-xs px-3 py-2 border border-slate-300 rounded-md resize-none bg-white focus:ring-2 focus:ring-slate-900/15 focus:border-slate-900 transition-all"></textarea>
                </div>
            </div>

            <!-- 2. EXECUTION ENDPOINT & AUTH -->
            <div class="space-y-3 pt-2 border-t border-slate-100">
                <div class="flex items-center justify-between">
                    <span class="text-xs font-semibold text-slate-900">Execution Endpoint</span>
                    <button type="button" id="btnAiGenParams" onclick="aiGenerateToolParams()" class="inline-flex items-center gap-1 px-2.5 py-1 rounded-md text-[11px] font-medium text-white bg-slate-900 hover:bg-slate-800 transition-colors cursor-pointer">
                        <i data-lucide="sparkles" class="w-3 h-3"></i>
                        <span>Generate Params (AI)</span>
                    </button>
                </div>

                <!-- REST API Fields -->
                <div id="fieldsRestApi" class="space-y-3 bg-slate-50/70 p-3.5 rounded-lg border border-slate-200">
                    <div class="grid grid-cols-1 sm:grid-cols-4 gap-2.5">
                        <div class="sm:col-span-1">
                            <label class="block text-[11px] font-medium text-slate-600 mb-1">Method</label>
                            <select name="rest_method" id="modalRestMethod" class="w-full text-xs px-2.5 py-2 border border-slate-300 rounded-md bg-white font-mono font-semibold text-slate-900">
                                <option value="GET">GET</option>
                                <option value="POST">POST</option>
                                <option value="PUT">PUT</option>
                                <option value="DELETE">DELETE</option>
                            </select>
                        </div>
                        <div class="sm:col-span-3">
                            <label class="block text-[11px] font-medium text-slate-600 mb-1">Endpoint URL *</label>
                            <input type="text" name="rest_url" id="modalRestUrl" placeholder="https://api.example.com/v1/orders?id=123" class="w-full text-xs font-mono px-3 py-2 border border-slate-300 rounded-md bg-white focus:ring-2 focus:ring-slate-900/15 focus:border-slate-900 transition-all">
                        </div>
                    </div>

                    <!-- Compact 1-Row Auth -->
                    <div>
                        <label class="block text-[11px] font-medium text-slate-600 mb-1">Authentication</label>
                        <div class="flex items-center gap-2">
                            <select id="modalRestAuthType" onchange="handleAuthTypeChange()" class="w-36 shrink-0 text-xs px-2.5 py-2 border border-slate-300 rounded-md bg-white text-slate-800 font-medium">
                                <option value="none">No Auth</option>
                                <option value="bearer">Bearer Token</option>
                                <option value="x_api_key">X-API-Key</option>
                                <option value="raw">Raw Header</option>
                            </select>
                            <div id="modalRestAuthTokenWrap" class="hidden flex-1 relative">
                                <input type="text" id="modalRestAuthToken" autocomplete="off" data-lpignore="true" data-1p-ignore="true" data-bwignore="true" oninput="syncRestAuthHidden()" placeholder="Paste token or API key..." class="secret-mask w-full text-xs font-mono pl-3 pr-8 py-2 border border-slate-300 rounded-md bg-white focus:ring-2 focus:ring-slate-900/15 focus:border-slate-900">
                                <button type="button" onclick="toggleAuthTokenVisibility()" class="absolute inset-y-0 right-0 pr-2.5 flex items-center text-slate-400 hover:text-slate-700 cursor-pointer" aria-label="Show/hide token">
                                    <i id="modalAuthEyeIcon" data-lucide="eye" class="w-3.5 h-3.5"></i>
                                </button>
                            </div>
                        </div>
                        <input type="hidden" name="rest_auth_header" id="modalRestAuth" value="">
                    </div>
                </div>

                <!-- Webhook Fields -->
                <div id="fieldsWebhook" class="bg-amber-50/40 p-3.5 rounded-lg border border-amber-200 hidden">
                    <label class="block text-xs font-medium text-slate-800 mb-1">Webhook Target URL (POST) *</label>
                    <input type="text" name="webhook_url" id="modalWebhookUrl" placeholder="https://hooks.zapier.com/hooks/catch/..." class="w-full text-xs font-mono px-3 py-2 border border-slate-300 rounded-md bg-white">
                </div>

                <!-- Production Fields -->
                <div id="fieldsSharedEnv" class="bg-purple-50/40 p-3.5 rounded-lg border border-purple-200 hidden space-y-3">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-medium text-slate-800 mb-1">Base URL</label>
                            <input type="text" name="shared_live_url" id="modalSharedLiveUrl" placeholder="https://api.yourdomain.com/v1" class="w-full text-xs font-mono px-3 py-2 border border-slate-300 rounded-md bg-white">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-800 mb-1">Bearer Token</label>
                            <input type="text" name="shared_live_token" id="modalSharedLiveToken" autocomplete="off" data-lpignore="true" data-1p-ignore="true" data-bwignore="true" placeholder="Secret Token..." class="secret-mask w-full text-xs font-mono px-3 py-2 border border-slate-300 rounded-md bg-white">
                        </div>
                    </div>
                </div>
            </div>

            <!-- 3. INPUT PARAMETERS -->
            <div class="space-y-3 pt-2 border-t border-slate-100">
                <div class="flex items-center justify-between">
                    <span class="text-xs font-semibold text-slate-900">Input Parameters</span>
                    <button type="button" onclick="addParameterCard()" class="inline-flex items-center gap-1 text-xs font-medium text-slate-700 hover:text-slate-900 cursor-pointer">
                        <i data-lucide="plus" class="w-3.5 h-3.5"></i>
                        <span>Add Parameter</span>
                    </button>
                </div>

                <div id="parameterCardsContainer" class="space-y-2.5"></div>
            </div>

            <!-- 4. COLLAPSED ADVANCED SETTINGS -->
            <div class="pt-2 border-t border-slate-100">
                <button type="button" onclick="toggleAdvancedToolSettings()" class="w-full flex items-center justify-between text-xs font-medium text-slate-600 hover:text-slate-900 py-1 cursor-pointer">
                    <span>Advanced Options (Type, Body Template, Headers, Response Path)</span>
                    <i id="advancedSettingsChevron" data-lucide="chevron-down" class="w-4 h-4 transition-transform"></i>
                </button>

                <div id="advancedToolSettings" class="hidden mt-3 space-y-3 bg-slate-50/70 p-3.5 rounded-lg border border-slate-200">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block text-[11px] font-medium text-slate-600 mb-1">Integration Type</label>
                            <select name="category" id="modalCategorySelect" onchange="handleCategorySelection(this.value)" class="w-full text-xs px-2.5 py-2 border border-slate-300 rounded-md bg-white text-slate-800 font-medium">
                                <option value="rest_api" selected>REST API (Standard HTTP)</option>
                                <option value="webhook">Webhook (POST Only)</option>
                                <option value="shared_env_api">Production (Multi-Action)</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-[11px] font-medium text-slate-600 mb-1">Response Path Filter</label>
                            <input type="text" name="rest_response_path" id="modalRestPath" placeholder="e.g. data or result.status" class="w-full text-xs font-mono px-3 py-2 border border-slate-300 rounded-md bg-white">
                        </div>
                    </div>

                    <div>
                        <label class="block text-[11px] font-medium text-slate-600 mb-1">Body Template (for POST / PUT)</label>
                        <textarea name="rest_body_template" id="modalRestBodyTemplate" rows="2" placeholder='{ "order_id": "{order_id}" }' class="w-full text-xs font-mono px-3 py-2 border border-slate-300 rounded-md resize-y bg-white"></textarea>
                    </div>

                    <div>
                        <label class="block text-[11px] font-medium text-slate-600 mb-1">Custom Headers (JSON)</label>
                        <textarea name="headers_json" id="modalHeadersJson" rows="2" placeholder='{"X-Custom-Header": "value"}' class="w-full text-xs font-mono px-3 py-2 border border-slate-300 rounded-md resize-y bg-white"></textarea>
                    </div>
                </div>
            </div>

            <!-- Hidden roles for backend persistence -->
            <input type="hidden" name="rbac_roles[]" value="admin">
            <input type="hidden" name="rbac_roles[]" value="customer">
            <input type="hidden" name="rbac_roles[]" value="guest">

            <!-- Drawer Footer Actions -->
            <div class="pt-4 border-t border-slate-100 flex items-center justify-end gap-2.5">
                <button type="button" onclick="closeCustomToolDrawer()" class="px-4 py-2 text-xs font-medium text-slate-700 bg-white border border-slate-300 hover:bg-slate-50 rounded-md transition-colors cursor-pointer">
                    Cancel
                </button>
                <button type="submit" class="px-5 py-2 bg-slate-900 hover:bg-slate-800 text-white text-xs font-medium rounded-md transition-colors cursor-pointer inline-flex items-center gap-1.5">
                    <span>Save Tool</span>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ========================================================= -->
<!-- LIVE TOOL TESTING MODAL                                   -->
<!-- ========================================================= -->
<div id="toolTestModal" class="fixed inset-0 z-50 bg-slate-900/50 backdrop-blur-xs flex items-center justify-center p-3 hidden">
    <div class="bg-white rounded-xl max-w-lg w-full p-5 shadow-2xl animate-in fade-in zoom-in-95 duration-150">
        <div class="flex items-center justify-between pb-2.5 border-b border-slate-100 mb-3">
            <h3 class="text-xs font-bold text-slate-900 flex items-center gap-1.5">
                <svg class="w-3.5 h-3.5 text-slate-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14.752 11.168l-3.197-2.132A1 1 0 0010 9.87v4.263a1 1 0 001.555.832l3.197-2.132a1 1 0 000-1.664z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                <span id="testModalToolName">Test Tool</span>
            </h3>
            <button type="button" onclick="closeToolTestModal()" class="w-6 h-6 rounded-md flex items-center justify-center text-slate-400 hover:text-slate-700 hover:bg-slate-100 transition-colors cursor-pointer" aria-label="Close">
                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>

        <div class="space-y-3">
            <div id="testParamsForm" class="space-y-2"></div>

            <button type="button" id="btnExecuteTest" onclick="executeMockToolTest()" class="w-full py-2 bg-slate-900 hover:bg-slate-800 text-white text-xs font-semibold rounded-lg transition-all shadow-2xs active:scale-[0.99] cursor-pointer">
                Run Test
            </button>

            <div id="testResultContainer" class="hidden mt-2 p-3 bg-slate-950 text-emerald-400 rounded-lg font-mono text-[11px] overflow-x-auto max-h-56 border border-slate-800">
                <pre id="testResultJson">Running...</pre>
            </div>
        </div>
    </div>
</div>

<!-- ========================================================= -->
<!-- EXECUTION INSPECTOR MODAL                                 -->
<!-- ========================================================= -->
<div id="invocationDetailsModal" class="fixed inset-0 z-50 bg-slate-900/50 backdrop-blur-xs flex items-center justify-center p-3 hidden">
    <div class="bg-white rounded-xl max-w-xl w-full p-5 shadow-2xl max-h-[90vh] overflow-y-auto custom-scrollbar animate-in fade-in zoom-in-95 duration-150">
        <div class="flex items-start justify-between pb-3 border-b border-slate-100 mb-3">
            <div>
                <div class="flex items-center gap-2">
                    <span id="invModalStatusBadge" class="px-1.5 py-0.2 rounded text-[9px] font-bold uppercase font-mono"></span>
                    <span id="invModalToolSlug" class="text-xs font-mono font-bold text-slate-900"></span>
                </div>
            </div>
            <button type="button" onclick="closeInvocationDetails()" class="w-6 h-6 rounded-md flex items-center justify-center text-slate-400 hover:text-slate-700 hover:bg-slate-100 transition-colors cursor-pointer" aria-label="Close">
                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>

        <!-- Error Message -->
        <div id="invModalErrorContainer" class="mb-3 p-2.5 bg-rose-50 border border-rose-200 rounded-lg hidden">
            <p id="invModalErrorMessage" class="text-xs font-mono text-rose-700 break-words"></p>
        </div>

        <!-- Chips -->
        <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 p-2.5 bg-slate-50 border border-slate-100 rounded-lg mb-3 text-xs">
            <div>
                <span class="text-[10px] text-slate-400 block">Time</span>
                <span id="invModalTime" class="font-mono text-slate-700 text-[11px]"></span>
            </div>
            <div>
                <span class="text-[10px] text-slate-400 block">Latency</span>
                <span id="invModalLatency" class="font-mono text-slate-700 text-[11px]"></span>
            </div>
            <div>
                <span class="text-[10px] text-slate-400 block">Role</span>
                <span id="invModalRole" class="font-bold text-[11px]"></span>
            </div>
            <div>
                <span class="text-[10px] text-slate-400 block">Caller</span>
                <span id="invModalPhone" class="font-mono text-slate-700 text-[11px]"></span>
            </div>
        </div>

        <!-- Inputs -->
        <div class="mb-3">
            <div class="flex items-center justify-between mb-1">
                <label class="text-[11px] font-bold text-slate-700">Inputs</label>
                <button type="button" onclick="copyPreContent('invModalArgsJson', this)" class="text-[10px] text-indigo-600 hover:text-indigo-800 font-medium cursor-pointer">Copy</button>
            </div>
            <pre id="invModalArgsJson" class="text-[11px] font-mono bg-slate-900 text-slate-200 p-2.5 rounded-lg overflow-x-auto max-h-40 custom-scrollbar border border-slate-800"></pre>
        </div>

        <!-- Output -->
        <div class="mb-4">
            <div class="flex items-center justify-between mb-1">
                <label class="text-[11px] font-bold text-slate-700">Output Result</label>
                <button type="button" onclick="copyPreContent('invModalResultJson', this)" class="text-[10px] text-indigo-600 hover:text-indigo-800 font-medium cursor-pointer">Copy</button>
            </div>
            <pre id="invModalResultJson" class="text-[11px] font-mono bg-slate-900 text-slate-200 p-2.5 rounded-lg overflow-x-auto max-h-48 custom-scrollbar border border-slate-800"></pre>
        </div>

        <div class="pt-2 border-t border-slate-100 flex justify-end">
            <button type="button" onclick="closeInvocationDetails()" class="px-3 py-1 bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold rounded-lg transition-colors cursor-pointer">
                Close
            </button>
        </div>
    </div>
</div>

<!-- ========================================================= -->
<!-- cURL & AI IMPORTER MODAL                                  -->
<!-- ========================================================= -->
<div id="aiImporterModal" class="fixed inset-0 z-50 bg-slate-900/50 backdrop-blur-xs flex items-center justify-center p-3 hidden">
    <div class="bg-white rounded-xl max-w-2xl w-full p-5 shadow-2xl max-h-[92vh] overflow-y-auto custom-scrollbar animate-in fade-in zoom-in-95 duration-150">
        <div class="flex items-center justify-between pb-3 border-b border-slate-100 mb-3">
            <h3 class="text-sm font-bold text-slate-900">Import Tool from cURL or Schema</h3>
            <button type="button" onclick="closeAiImporterModal()" class="w-6 h-6 rounded-md flex items-center justify-center text-slate-400 hover:text-slate-700 hover:bg-slate-100 transition-colors cursor-pointer" aria-label="Close">
                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>

        <!-- Tabs & Dynamic AI Key Selector -->
        <div class="flex items-center gap-1.5 border-b border-slate-200/80 pb-2 mb-3 flex-wrap">
            <button type="button" onclick="switchImporterTab('curl')" id="tabBtnCurl" class="importer-tab-btn px-2.5 py-1 rounded-md text-xs font-semibold bg-slate-900 text-white shadow-2xs transition-all cursor-pointer">
                cURL
            </button>
            <button type="button" onclick="switchImporterTab('prompt')" id="tabBtnPrompt" class="importer-tab-btn px-2.5 py-1 rounded-md text-xs font-semibold text-slate-600 hover:bg-slate-100 hover:text-slate-900 transition-all cursor-pointer">
                Plain Prompt
            </button>
            <button type="button" onclick="switchImporterTab('docs')" id="tabBtnDocs" class="importer-tab-btn px-2.5 py-1 rounded-md text-xs font-semibold text-slate-600 hover:bg-slate-100 hover:text-slate-900 transition-all cursor-pointer">
                API Docs / JSON
            </button>
            <button type="button" onclick="switchImporterTab('shared')" id="tabBtnShared" class="importer-tab-btn px-2.5 py-1 rounded-md text-xs font-semibold text-slate-600 hover:bg-slate-100 hover:text-slate-900 transition-all cursor-pointer">
                Shared Hosting
            </button>

            <!-- Dynamic AI Key & Model Selector Trigger (loaded from /ai-credentials) -->
            <button type="button" onclick="openImporterKeySelectorModal()" id="tabBtnKeySelect" class="ml-auto inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md text-xs font-semibold bg-indigo-50 hover:bg-indigo-100 text-indigo-700 border border-indigo-200 shadow-2xs transition-all cursor-pointer" title="Choose which AI Key & Model to use from AI Credentials">
                <svg class="w-3.5 h-3.5 text-indigo-600 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z"/></svg>
                <span>AI Key:</span>
                <span id="importerSelectedKeyLabel" class="font-bold truncate max-w-[130px]">Auto Cascade</span>
                <svg class="w-3 h-3 text-indigo-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
            </button>
        </div>

        <!-- TAB 1: cURL -->
        <div id="importerPanelCurl" class="space-y-2">
            <div class="flex items-center justify-between text-[11px]">
                <span class="text-slate-500">Paste cURL:</span>
                <div class="flex items-center gap-1">
                    <span class="text-slate-400">Samples:</span>
                    <button type="button" onclick="fillCurlExample('shiprocket')" class="px-1.5 py-0.5 bg-slate-100 hover:bg-slate-200 rounded text-slate-700 cursor-pointer">Shiprocket</button>
                    <button type="button" onclick="fillCurlExample('weather')" class="px-1.5 py-0.5 bg-slate-100 hover:bg-slate-200 rounded text-slate-700 cursor-pointer">Weather</button>
                </div>
            </div>
            <textarea id="aiImporterCurlInput" rows="4" class="w-full text-xs font-mono px-3 py-2 border border-slate-200 rounded-lg resize-none bg-white" placeholder="curl -X GET &quot;https://api.example.com/orders/{order_id}&quot; -H &quot;Authorization: Bearer token&quot;"></textarea>
        </div>

        <!-- TAB 2: Prompt -->
        <div id="importerPanelPrompt" class="space-y-2 hidden">
            <div class="flex items-center justify-between text-[11px]">
                <span class="text-slate-500">Describe requirement:</span>
                <div class="flex items-center gap-1">
                    <span class="text-slate-400">Samples:</span>
                    <button type="button" onclick="fillPromptExample('delhivery')" class="px-1.5 py-0.5 bg-slate-100 hover:bg-slate-200 rounded text-slate-700 cursor-pointer">Courier</button>
                    <button type="button" onclick="fillPromptExample('razorpay')" class="px-1.5 py-0.5 bg-slate-100 hover:bg-slate-200 rounded text-slate-700 cursor-pointer">Payment</button>
                </div>
            </div>
            <textarea id="aiImporterPromptInput" rows="3" class="w-full text-xs px-3 py-2 border border-slate-200 rounded-lg resize-none bg-white" placeholder="e.g. Check order status from courier API using tracking number..."></textarea>
        </div>

        <!-- TAB 3: Docs -->
        <div id="importerPanelDocs" class="space-y-2 hidden">
            <span class="text-[11px] text-slate-500">Paste endpoint schema or response sample:</span>
            <textarea id="aiImporterDocsInput" rows="4" class="w-full text-xs font-mono px-3 py-2 border border-slate-200 rounded-lg resize-none bg-white" placeholder="GET /v1/orders/{id}&#10;Authorization: Bearer token&#10;Response: { &quot;id&quot;: &quot;123&quot;, &quot;status&quot;: &quot;shipped&quot; }"></textarea>
        </div>

        <!-- TAB 4: Shared Hosting -->
        <div id="importerPanelShared" class="space-y-2 hidden">
            <div class="flex items-center justify-between text-[11px]">
                <span class="text-slate-500 font-medium">Paste Shared Hosting cURL:</span>
                <div class="flex items-center gap-1">
                    <span class="text-slate-400">Samples:</span>
                    <button type="button" onclick="fillSharedExample('local')" class="px-1.5 py-0.5 bg-slate-100 hover:bg-slate-200 rounded text-slate-700 cursor-pointer">Local API</button>
                    <button type="button" onclick="fillSharedExample('cpanel')" class="px-1.5 py-0.5 bg-slate-100 hover:bg-slate-200 rounded text-slate-700 cursor-pointer">cPanel / Shared Host</button>
                </div>
            </div>
            <textarea id="aiImporterSharedInput" rows="4" class="w-full text-xs font-mono px-3 py-2 border border-slate-200 rounded-lg resize-none bg-white" placeholder="curl -X GET &quot;http://localhost/api/v1/health&quot; -H &quot;Accept: application/json&quot;"></textarea>
            <div class="flex items-center gap-1.5 text-[11px] text-slate-500">
                <svg class="w-3.5 h-3.5 text-indigo-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                <span>Full AI synthesis for local &amp; shared hosting APIs. Anti-bot (aes.js) challenges bypassed automatically.</span>
            </div>
        </div>

        <!-- Action Row -->
        <div class="mt-3 pt-2.5 border-t border-slate-100 flex items-center justify-between gap-2 flex-wrap">
            <div class="flex items-center gap-1.5 text-xs text-slate-500">
                <span class="text-slate-400">Selected Engine:</span>
                <button type="button" onclick="openImporterKeySelectorModal()" class="inline-flex items-center gap-1.5 font-mono text-[11px] font-semibold text-indigo-700 bg-indigo-50 hover:bg-indigo-100 border border-indigo-200 px-2 py-1 rounded-lg cursor-pointer transition-colors" title="Click to switch AI Key or Model">
                    <span id="footerSelectedKeyText" class="inline-flex items-center gap-1"><svg class="w-3 h-3 text-amber-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg><span>Auto Cascade (Gemini → Groq → Custom API)</span></span>
                    <svg class="w-3 h-3 text-indigo-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z"/></svg>
                </button>
            </div>
            <button type="button" id="btnAiGenerate" onclick="generateToolFromAI()" class="inline-flex items-center gap-1.5 px-4 py-1.5 rounded-lg text-xs font-semibold bg-slate-900 hover:bg-slate-800 text-white shadow-2xs active:scale-[0.98] transition-all cursor-pointer">
                <span>Generate Tool Definition</span>
            </button>
        </div>

        <!-- Loading State -->
        <div id="aiImporterLoading" class="py-6 text-center space-y-2 hidden">
            <div class="inline-block animate-spin text-xl text-slate-500">⏳</div>
            <div class="text-xs font-bold text-slate-800" id="aiImporterLoadingText">Parsing definition...</div>
        </div>

        <!-- Result Preview -->
        <div id="aiImporterResult" class="mt-4 border border-slate-200 rounded-xl p-3.5 bg-slate-50/70 hidden space-y-3">
            <div class="flex items-start justify-between gap-2">
                <div>
                    <h4 id="resDisplayName" class="text-xs font-bold text-slate-900"></h4>
                    <div class="text-[10px] font-mono text-slate-500 mt-0.5">slug: <span id="resToolSlug" class="font-semibold text-slate-700"></span></div>
                </div>
                <button type="button" onclick="testGeneratedTool()" id="btnTestGenerated" class="px-2.5 py-1 rounded text-[11px] font-semibold bg-white hover:bg-slate-100 text-slate-800 border border-slate-200 cursor-pointer">
                    Test Call
                </button>
            </div>

            <p id="resDescription" class="text-xs text-slate-600 bg-white p-2.5 rounded-lg border border-slate-200/70"></p>

            <div class="bg-white p-2.5 rounded-lg border border-slate-200/70 space-y-1 text-xs font-mono">
                <div class="flex items-center gap-1.5 flex-wrap">
                    <span id="resMethod" class="px-1.5 py-0.2 rounded font-bold text-[9px] bg-slate-900 text-white">GET</span>
                    <span id="resUrl" class="text-slate-700 break-all text-[11px]"></span>
                </div>
                <div id="resHeadersBox" class="text-[10px] text-slate-500 truncate hidden"></div>
                <div id="resBodyTemplateBox" class="text-[10px] text-slate-700 bg-slate-50 p-2 rounded border border-slate-200 font-mono hidden">
                    <pre id="resBodyTemplatePre" class="whitespace-pre-wrap max-h-28 overflow-y-auto text-[10px] text-slate-800"></pre>
                </div>
            </div>

            <!-- Parameters Table -->
            <div class="bg-white rounded-lg border border-slate-200/70 overflow-hidden">
                <div class="p-2 bg-slate-100/70 border-b border-slate-200/70 text-[10px] font-bold text-slate-700">
                    Parameters (<span id="resParamCount">0</span>)
                </div>
                <table class="w-full text-left text-xs">
                    <tbody id="resParamsTableBody" class="divide-y divide-slate-100 font-mono text-[10px]"></tbody>
                </table>
            </div>

            <!-- Test Output -->
            <div id="importerTestBox" class="bg-slate-950 rounded-lg p-3 text-xs font-mono text-emerald-400 hidden space-y-1">
                <div class="flex items-center justify-between text-[10px] text-slate-400 border-b border-slate-800 pb-1">
                    <span class="font-bold text-white">Test Output:</span>
                    <span id="importerTestMeta" class="text-emerald-400 font-bold"></span>
                </div>
                <pre id="importerTestOutput" class="max-h-36 overflow-y-auto whitespace-pre-wrap text-[10px]"></pre>
            </div>

            <div class="flex items-center justify-end gap-2 pt-2 border-t border-slate-200/80">
                <button type="button" onclick="applyGeneratedToolToBuilder()" class="px-3 py-1.5 rounded-lg text-xs font-semibold bg-white hover:bg-slate-100 text-slate-800 border border-slate-200 cursor-pointer">
                    Edit in Builder
                </button>
                <button type="button" onclick="saveGeneratedToolDirectly()" class="px-3.5 py-1.5 rounded-lg text-xs font-semibold bg-slate-900 hover:bg-slate-800 text-white shadow-2xs cursor-pointer">
                    Save Tool
                </button>
            </div>
        </div>
    </div>
</div>

<!-- ========================================================= -->
<!-- AI KEY & MODEL SELECTOR MODAL (from /ai-credentials)      -->
<!-- ========================================================= -->
<div id="importerKeySelectorModal" class="fixed inset-0 z-[60] bg-slate-950/55 backdrop-blur-xs flex items-center justify-center p-3 sm:p-5 hidden" onclick="if(event.target===this) closeImporterKeySelectorModal()" role="dialog" aria-modal="true" aria-labelledby="importerKeySelectorTitle">
    <div class="bg-white rounded-xl max-w-md w-full shadow-2xl max-h-[min(640px,calc(100vh-2rem))] flex flex-col overflow-hidden border border-slate-200">
        <!-- Header -->
        <div class="flex items-start justify-between gap-3 px-4 py-3.5 border-b border-slate-200 shrink-0">
            <div>
                <h3 id="importerKeySelectorTitle" class="text-sm font-semibold text-slate-900 flex items-center gap-2">
                    <i data-lucide="key-round" class="w-4 h-4 text-slate-700"></i>
                    <span>Choose an AI connection</span>
                </h3>
                <p class="text-[11px] text-slate-500 mt-0.5">
                    Select how to parse or synthesize this tool.
                </p>
            </div>
            <button type="button" onclick="closeImporterKeySelectorModal()" class="w-6 h-6 rounded-md flex items-center justify-center text-slate-400 hover:text-slate-700 hover:bg-slate-100 transition-colors cursor-pointer" aria-label="Close">
                <i data-lucide="x" class="w-3.5 h-3.5"></i>
            </button>
        </div>

        <!-- Scrollable Linear Connection List -->
        <div class="p-3 overflow-y-auto flex-1 custom-scrollbar bg-slate-50/70" id="importerKeyListContainer">
            <!-- Rendered dynamically by JavaScript -->
        </div>

        <!-- Footer Actions -->
        <div class="px-4 py-3 border-t border-slate-200 flex items-center justify-between shrink-0 gap-2 bg-white">
            <a href="<?= e(base_url('ai-credentials')) ?>" target="_blank" rel="noopener" class="inline-flex items-center gap-1 text-[11px] text-slate-600 hover:text-slate-900 font-medium">
                <span>AI Credentials</span>
                <i data-lucide="external-link" class="w-3 h-3"></i>
            </a>
            <div class="flex items-center gap-2">
                <button type="button" onclick="closeImporterKeySelectorModal()" class="px-3 py-1.5 rounded-md text-xs font-medium bg-white hover:bg-slate-50 text-slate-700 border border-slate-300 cursor-pointer">
                    Cancel
                </button>
                <button type="button" onclick="applyImporterKeySelection()" class="px-3.5 py-1.5 rounded-md text-xs font-medium bg-slate-900 hover:bg-slate-800 text-white cursor-pointer">
                    Use connection
                </button>
            </div>
        </div>
    </div>
</div>

<!-- ========================================================= -->
<!-- PRESETS MODAL                                             -->
<!-- ========================================================= -->
<div id="presetsModal" class="fixed inset-0 z-50 bg-slate-900/50 backdrop-blur-xs flex items-center justify-center p-3 hidden">
    <div class="bg-white rounded-xl max-w-2xl w-full p-5 shadow-2xl max-h-[90vh] overflow-y-auto custom-scrollbar animate-in fade-in zoom-in-95 duration-150">
        <div class="flex items-center justify-between pb-3 border-b border-slate-100 mb-3">
            <h3 class="text-sm font-bold text-slate-900">Integration Presets</h3>
            <button type="button" onclick="closePresetsModal()" class="w-6 h-6 rounded-md flex items-center justify-center text-slate-400 hover:text-slate-700 hover:bg-slate-100 transition-colors cursor-pointer" aria-label="Close">
                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5 mb-3">
            <?php foreach (($appStorePresets ?? []) as $preset): 
                $isInst = isset($installedMap[$preset['slug']]);
            ?>
                <div class="p-3 rounded-lg border border-slate-200 bg-white hover:border-slate-300 transition-all flex flex-col justify-between shadow-2xs">
                    <div>
                        <div class="flex items-center justify-between mb-1">
                            <span class="text-xs font-bold text-slate-900"><?= e($preset['title']) ?></span>
                            <span class="px-1.5 py-0.2 rounded text-[9px] font-bold bg-slate-100 text-slate-700 border border-slate-200 uppercase">
                                <?= e($preset['category_label'] ?? 'API') ?>
                            </span>
                        </div>
                        <p class="text-[11px] text-slate-500 leading-normal line-clamp-2"><?= e($preset['description']) ?></p>
                    </div>

                    <div class="mt-2.5 pt-2 border-t border-slate-100 flex items-center justify-between gap-2">
                        <?php if ($isInst): ?>
                            <span class="text-[10px] font-semibold text-emerald-700">✓ Installed</span>
                            <button type="button" onclick="loadPresetToDrawer('<?= e($preset['slug']) ?>')" class="text-xs text-indigo-600 hover:text-indigo-800 font-medium cursor-pointer">
                                Customize →
                            </button>
                        <?php else: ?>
                            <form method="post" action="<?= e(base_url('index.php?page=app-store-install')) ?>" class="inline">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="preset_slug" value="<?= e($preset['slug']) ?>">
                                <input type="hidden" name="return_to" value="index.php?page=tools">
                                <button type="submit" class="px-2.5 py-1 bg-slate-900 hover:bg-slate-800 text-white text-[11px] font-semibold rounded-md shadow-2xs transition-all cursor-pointer">
                                    + Install
                                </button>
                            </form>
                            <button type="button" onclick="loadPresetToDrawer('<?= e($preset['slug']) ?>')" class="text-xs text-slate-600 hover:text-slate-900 font-medium cursor-pointer">
                                Customize →
                            </button>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <div class="flex justify-end pt-2 border-t border-slate-100">
            <button type="button" onclick="closePresetsModal()" class="px-3 py-1 text-xs font-semibold text-slate-600 hover:bg-slate-100 rounded-lg cursor-pointer">
                Close
            </button>
        </div>
    </div>
</div>

<!-- ========================================================= -->
<!-- TOOLS IMPORT ZIP PACKAGE MODAL                            -->
<!-- ========================================================= -->
<div id="toolsImportModal" class="fixed inset-0 z-50 bg-slate-900/50 backdrop-blur-xs flex items-center justify-center p-3 sm:p-4 hidden animate-in fade-in duration-150">
    <div class="bg-white rounded-2xl max-w-2xl w-full shadow-2xl border border-slate-200/90 max-h-[92vh] flex flex-col overflow-hidden animate-in zoom-in-95 duration-150">
        <!-- Modal Header -->
        <div class="px-5 py-3.5 border-b border-slate-100 flex items-center justify-between gap-3 bg-slate-50/50">
            <div class="flex items-center gap-2.5">
                <div class="w-8 h-8 rounded-lg bg-indigo-50 border border-indigo-200/80 text-indigo-600 flex items-center justify-center shadow-2xs">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"/></svg>
                </div>
                <div>
                    <h3 class="text-sm font-bold text-slate-900 leading-tight">Import Tools Package</h3>
                    <p class="text-[11px] text-slate-500">Restore or import custom tools from a verified ZIP archive.</p>
                </div>
            </div>
            <button type="button" onclick="closeToolsImportModal()" class="w-7 h-7 rounded-lg flex items-center justify-center text-slate-400 hover:text-slate-700 hover:bg-slate-100 transition-colors cursor-pointer" aria-label="Close modal">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>

        <!-- Modal Body (Scrollable) -->
        <div class="p-5 overflow-y-auto flex-1 custom-scrollbar space-y-4">
            <!-- Security Guardrail Notice -->
            <div class="bg-slate-50 rounded-xl p-3 border border-slate-200/80 flex items-start gap-2.5 text-[11px] text-slate-600">
                <svg class="w-4 h-4 text-emerald-600 shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/></svg>
                <div class="leading-relaxed">
                    <span class="font-bold text-slate-800">Sandboxed & Security Verified:</span>
                    <span>Archives are inspected in memory with Zip-Slip defense, anti-Zip-Bomb quotas, SSRF protocol whitelisting (http/https only), and role normalization.</span>
                </div>
            </div>

            <!-- STAGE 1: Drag-and-drop Upload -->
            <div id="importStageUpload" class="space-y-3">
                <div id="importDropzone" ondragover="handleImportDragOver(event)" ondragleave="handleImportDragLeave(event)" ondrop="handleImportDrop(event)" onclick="document.getElementById('importZipInput').click()" class="border-2 border-dashed border-slate-200 hover:border-indigo-400 bg-slate-50/50 hover:bg-indigo-50/20 rounded-2xl p-8 text-center transition-all cursor-pointer group">
                    <input type="file" id="importZipInput" accept=".zip,application/zip,application/x-zip-compressed" onchange="handleImportFileSelect(this)" class="hidden">
                    <div class="w-12 h-12 rounded-2xl bg-white border border-slate-200 shadow-2xs text-slate-500 group-hover:text-indigo-600 group-hover:scale-105 group-hover:border-indigo-200 flex items-center justify-center mx-auto mb-3 transition-all">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12"/></svg>
                    </div>
                    <h4 class="text-xs font-bold text-slate-800 mb-1">Click to browse or drop ZIP package here</h4>
                    <p class="text-[11px] text-slate-400">Accepts standard <span class="font-mono text-slate-600">.zip</span> packages containing exported tools (Max 10MB)</p>
                </div>

                <!-- Inspection Loading State -->
                <div id="importLoadingState" class="hidden py-8 text-center space-y-2">
                    <div class="inline-flex items-center justify-center w-8 h-8 rounded-full bg-indigo-50 text-indigo-600 animate-spin">
                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path></svg>
                    </div>
                    <div class="text-xs font-semibold text-slate-800">Inspecting package & validating schemas...</div>
                    <div class="text-[11px] text-slate-400">Verifying signatures, JSON structures, and collision states</div>
                </div>

                <!-- Error Alert -->
                <div id="importErrorAlert" class="hidden p-3 rounded-xl bg-rose-50 border border-rose-200/90 text-rose-800 text-xs flex items-start gap-2">
                    <svg class="w-4 h-4 text-rose-600 shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                    <span id="importErrorMessage" class="leading-relaxed"></span>
                </div>
            </div>

            <!-- STAGE 2: Tool Selection Grid (Select which ones to import) -->
            <div id="importStagePreview" class="hidden space-y-3">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2.5 pb-2 border-b border-slate-100">
                    <div class="flex items-center gap-2">
                        <span class="text-xs font-bold text-slate-800" id="importSummaryBadge"></span>
                        <span class="text-slate-300">|</span>
                        <div class="flex items-center gap-1.5">
                            <button type="button" onclick="selectAllImportTools()" class="text-[11px] text-indigo-600 hover:text-indigo-800 font-semibold cursor-pointer">Select All</button>
                            <span class="text-slate-300">•</span>
                            <button type="button" onclick="deselectAllImportTools()" class="text-[11px] text-slate-500 hover:text-slate-700 font-medium cursor-pointer">Deselect All</button>
                        </div>
                    </div>

                    <label class="inline-flex items-center gap-2 cursor-pointer select-none text-[11px] text-slate-600 font-medium">
                        <input type="checkbox" id="importOverwriteCheckbox" checked class="w-3.5 h-3.5 rounded text-indigo-600 border-slate-300 focus:ring-indigo-500">
                        <span>Overwrite existing tools on slug conflict</span>
                    </label>
                </div>

                <!-- Discovered Tools List -->
                <div id="importToolsList" class="space-y-2 max-h-72 overflow-y-auto custom-scrollbar pr-1"></div>
            </div>
        </div>

        <!-- Modal Footer -->
        <div class="px-5 py-3 border-t border-slate-100 bg-slate-50/50 flex items-center justify-between gap-3">
            <button type="button" id="importResetBtn" onclick="resetImportModalState()" class="hidden px-3 py-1.5 text-xs font-semibold text-slate-600 hover:text-slate-800 hover:bg-slate-200/60 rounded-lg transition-colors cursor-pointer">
                ← Choose Another File
            </button>
            <div class="flex items-center gap-2 ml-auto">
                <button type="button" onclick="closeToolsImportModal()" class="px-3.5 py-1.5 text-xs font-semibold text-slate-600 hover:text-slate-800 hover:bg-slate-200/60 rounded-lg transition-colors cursor-pointer">
                    Cancel
                </button>
                <button type="button" id="importCommitBtn" onclick="commitSelectedImportTools()" disabled class="hidden inline-flex items-center gap-1.5 px-4 py-1.5 rounded-lg text-xs font-bold bg-indigo-600 hover:bg-indigo-500 disabled:bg-slate-300 disabled:cursor-not-allowed text-white shadow-2xs transition-all active:scale-[0.98] cursor-pointer">
                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                    <span>Import Selected (<span id="importCommitCount">0</span>)</span>
                </button>
            </div>
        </div>
    </div>
</div>


<script>
    window.ToolsConfig = {
        csrfToken: '<?= e(csrf_token()) ?>',
        appStorePresets: <?= json_encode($appStorePresets ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>,
        availableAiKeys: <?= json_encode($allAiKeysForModal ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>,
        defaultAiProviderPriority: <?= json_encode($defaultProviderPriority ?? 'gemini') ?>,
        urls: {
            testTool: '<?= e(base_url('api/tools/test-tool.php')) ?>',
            aiCredentials: '<?= e(base_url('ai-credentials')) ?>',
            aiGenerateTool: '<?= e(base_url('api/tools/ai-generate-tool.php')) ?>',
            aiAssist: '<?= e(base_url('api/tools/ai-assist.php')) ?>',
            customToolSave: '<?= e(base_url('index.php?page=custom-tool-save')) ?>',
            customToolsExport: '<?= e(base_url('index.php?page=custom-tools-export')) ?>',
            customToolsImportInspect: '<?= e(base_url('index.php?page=custom-tools-import-inspect')) ?>',
            customToolsImportCommit: '<?= e(base_url('index.php?page=custom-tools-import-commit')) ?>',
            customToolToggle: '<?= e(base_url('index.php?page=custom-tool-toggle')) ?>',
            systemToolToggle: '<?= e(base_url('api/tools/system-toggle.php')) ?>',
            customToolDelete: '<?= e(base_url('index.php?page=custom-tool-delete')) ?>',
            customToolsList: '<?= e(base_url('index.php?page=custom-tools-list')) ?>'
        }
    };
</script>
<script src="<?= e(base_url('assets/pages/tools.js')) ?>?v=<?= @filemtime(dirname(__DIR__, 3) . '/public/assets/pages/tools.js') ?: 1 ?>"></script>
<script>
    // Thin named adapters delegating to window.ToolsPage for inline template handlers and UI contracts
    function showToast(message, type = 'success', duration = 3500) { return window.ToolsPage.showToast(message, type, duration); }
    async function handleToolToggle(toolId, btnEl, event) { return window.ToolsPage.handleToolToggle(toolId, btnEl, event); }
    async function handleSystemToolToggle(toolSlug, btnEl) { return window.ToolsPage.handleSystemToolToggle(toolSlug, btnEl); }
    async function handleSingleToolDelete(toolId, toolName, btnEl, event) { return window.ToolsPage.handleSingleToolDelete(toolId, toolName, btnEl, event); }
    async function submitBulkDelete() { return window.ToolsPage.submitBulkDelete(); }
    async function handleAdminPhonesSubmit(e) { return window.ToolsPage.handleAdminPhonesSubmit(e); }
    async function handleCustomToolSubmit(e) { return window.ToolsPage.handleCustomToolSubmit(e); }
    async function saveGeneratedToolDirectly() { return window.ToolsPage.saveGeneratedToolDirectly(); }
    function renderToolCardHtml(tool) { return window.ToolsPage.renderToolCardHtml(tool); }
    function upsertToolCardInDom(tool) { return window.ToolsPage.upsertToolCardInDom(tool); }
    async function refreshToolsList() { return window.ToolsPage.refreshToolsList(); }
</script>
