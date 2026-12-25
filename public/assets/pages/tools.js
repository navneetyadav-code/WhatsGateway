/**
 * Tools & Integrations Controller
 * Extracted from src/pages/dashboard/tools.php for browser caching and reuse.
 */
(function (window, document) {
    'use strict';

    let cfg = window.ToolsConfig || {};
    let toolsCsrfToken = cfg.csrfToken || '';
    let appStorePresetsCatalog = cfg.appStorePresets || [];
    let availableAiKeysCatalog = cfg.availableAiKeys || [];
    let defaultAiProviderPriority = cfg.defaultAiProviderPriority || 'gemini';

    function syncToolsConfig() {
        cfg = window.ToolsConfig || {};
        toolsCsrfToken = cfg.csrfToken || '';
        appStorePresetsCatalog = cfg.appStorePresets || [];
        availableAiKeysCatalog = cfg.availableAiKeys || [];
        defaultAiProviderPriority = cfg.defaultAiProviderPriority || 'gemini';
    }

    let selectedAiKeyId = 'auto';
    let selectedAiKeyLabel = 'Auto Cascade';
    let tempSelectedAiKeyId = 'auto';
    let importerKeySelectorPreviousFocus = null;

    let activeImporterTab = 'curl';
    let currentGeneratedTool = null;
    let currentFilterCategory = 'all';
    let currentSearchQuery = '';

    // Main Tab Switcher: Tools vs. Invocations
    function switchMainTab(tab, updateHistory = true) {
        const toolsSection = document.getElementById('viewToolsSection');
        const invocationsSection = document.getElementById('viewInvocationsSection');
        const filterBar = document.getElementById('toolsFilterBar');
        const tabToolsBtn = document.getElementById('mainTabToolsBtn');
        const tabInvocationsBtn = document.getElementById('mainTabInvocationsBtn');

        if (tab === 'tools') {
            toolsSection.classList.remove('hidden');
            invocationsSection.classList.add('hidden');
            filterBar.classList.remove('hidden');

            tabToolsBtn.className = 'main-view-tab px-3 py-1 text-xs font-medium rounded bg-slate-900 text-white transition-all cursor-pointer';
            tabInvocationsBtn.className = 'main-view-tab px-3 py-1 text-xs font-medium rounded text-slate-600 hover:text-slate-900 transition-all cursor-pointer';
        } else {
            toolsSection.classList.add('hidden');
            invocationsSection.classList.remove('hidden');
            filterBar.classList.add('hidden');

            tabInvocationsBtn.className = 'main-view-tab px-3 py-1 text-xs font-medium rounded bg-slate-900 text-white transition-all cursor-pointer';
            tabToolsBtn.className = 'main-view-tab px-3 py-1 text-xs font-medium rounded text-slate-600 hover:text-slate-900 transition-all cursor-pointer';
            renderInvocationsPage();
        }

        try {
            localStorage.setItem('tools_active_tab', tab);
            if (updateHistory) {
                const url = new URL(window.location);
                url.searchParams.set('tab', tab);
                window.history.replaceState(null, '', url);
            }
        } catch (_) {}
    }

    // Auto-restore tab on load (checks URL parameter, hash, or localStorage)
    function restoreToolsTab() {
        try {
            const urlParams = new URLSearchParams(window.location.search);
            const hashTab = window.location.hash ? window.location.hash.replace('#', '').replace('tab=', '') : null;
            const tabParam = urlParams.get('tab') || hashTab || localStorage.getItem('tools_active_tab');
            if (tabParam === 'invocations') {
                switchMainTab('invocations', false);
            } else if (tabParam === 'tools') {
                switchMainTab('tools', false);
            }
        } catch (_) {}
    }

    // Category Filter
    function filterTools(category, buttonEl) {
        currentFilterCategory = category;
        document.querySelectorAll('.tool-cat-btn').forEach(b => {
            b.classList.remove('bg-slate-900', 'text-white', 'shadow-2xs');
            b.classList.add('text-slate-600', 'hover:bg-slate-100');
        });
        if (buttonEl) {
            buttonEl.classList.add('bg-slate-900', 'text-white', 'shadow-2xs');
            buttonEl.classList.remove('text-slate-600', 'hover:bg-slate-100');
        }
        applyToolFilters();
    }

    // Search Tools (debounced via shared WGCore.debounce, 110ms)
    const handleSearchTools = (window.WGCore?.debounce || ((fn) => fn))(function (query) {
        currentSearchQuery = (query || '').toLowerCase().trim();
        applyToolFilters();
    }, 110);

    function applyToolFilters() {
        const cards = document.querySelectorAll('.tool-card');
        let visibleCount = 0;
        let activeVisibleCount = 0;

        cards.forEach(card => {
            const cardCategory = card.getAttribute('data-category');
            const categoryMatch = currentFilterCategory === 'all' || cardCategory === currentFilterCategory;
            
            let searchMatch = true;
            if (currentSearchQuery) {
                // Precomputed once per card instead of textContent per keystroke.
                if (!card.dataset.search) card.dataset.search = card.textContent.toLowerCase();
                searchMatch = card.dataset.search.includes(currentSearchQuery);
            }

            if (categoryMatch && searchMatch) {
                card.classList.remove('hidden');
                visibleCount++;
                if (card.querySelector('.bg-emerald-50')) {
                    activeVisibleCount++;
                }
            } else {
                card.classList.add('hidden');
            }
        });

        let noResultsEl = document.getElementById('toolsNoSearchResults');
        if (!noResultsEl && cards.length > 0) {
            noResultsEl = document.createElement('div');
            noResultsEl.id = 'toolsNoSearchResults';
            noResultsEl.className = 'col-span-full py-8 text-center text-slate-400 text-xs hidden';
            noResultsEl.innerHTML = '<p class="font-medium text-slate-700">No matching tools</p>';
            const grid = document.getElementById('toolsCardsGrid');
            if (grid) grid.appendChild(noResultsEl);
        }
        if (noResultsEl) {
            noResultsEl.classList.toggle('hidden', visibleCount > 0 || cards.length === 0);
        }

        const badge = document.getElementById('activeToolsBadge');
        if (badge) {
            badge.innerText = `${activeVisibleCount}/${visibleCount} Active`;
        }
    }

    function autoGenerateSlug(title) {
        const slugInput = document.getElementById('modalToolSlug');
        if (slugInput && !slugInput.dataset.manualEdited) {
            slugInput.value = title.toLowerCase().trim()
                .replace(/[^a-z0-9]+/g, '_')
                .replace(/^_+|_+$/g, '');
        }
    }

    function bindToolsSlugInput() {
        const slugInput = document.getElementById('modalToolSlug');
        if (slugInput && !slugInput.dataset.wgSlugBound) {
            slugInput.dataset.wgSlugBound = '1';
            slugInput.addEventListener('input', function() {
                this.dataset.manualEdited = 'true';
            });
        }
    }

    function handleCategorySelection(cat) {
        document.getElementById('fieldsRestApi').classList.add('hidden');
        document.getElementById('fieldsWebhook').classList.add('hidden');
        document.getElementById('fieldsSharedEnv').classList.add('hidden');

        if (cat === 'rest_api') {
            document.getElementById('fieldsRestApi').classList.remove('hidden');
        } else if (cat === 'webhook') {
            document.getElementById('fieldsWebhook').classList.remove('hidden');
        } else if (cat === 'shared_env_api') {
            document.getElementById('fieldsSharedEnv').classList.remove('hidden');
        }
    }

    function setCategoryUiValue(cat) {
        const sel = document.getElementById('modalCategorySelect');
        if (sel) sel.value = cat || 'rest_api';
        handleCategorySelection(cat || 'rest_api');
    }

    function toggleAdvancedToolSettings(forceOpen = null) {
        const box = document.getElementById('advancedToolSettings');
        const chev = document.getElementById('advancedSettingsChevron');
        if (!box) return;
        const shouldOpen = forceOpen === null ? box.classList.contains('hidden') : !!forceOpen;
        box.classList.toggle('hidden', !shouldOpen);
        if (chev) chev.classList.toggle('rotate-180', shouldOpen);
    }

    function handleAuthTypeChange() {
        const typeEl = document.getElementById('modalRestAuthType');
        const wrapEl = document.getElementById('modalRestAuthTokenWrap');
        const tokenEl = document.getElementById('modalRestAuthToken');
        if (!typeEl || !wrapEl) return;
        const val = typeEl.value;
        wrapEl.classList.toggle('hidden', val === 'none');
        if (val === 'none' && tokenEl) tokenEl.value = '';
        syncRestAuthHidden();
    }

    function syncRestAuthHidden() {
        const typeEl = document.getElementById('modalRestAuthType');
        const tokenEl = document.getElementById('modalRestAuthToken');
        const hiddenEl = document.getElementById('modalRestAuth');
        if (!typeEl || !tokenEl || !hiddenEl) return;
        const raw = (tokenEl.value || '').trim();
        if (typeEl.value === 'none' || !raw) {
            hiddenEl.value = '';
            return;
        }
        if (/^\*{4,}$/.test(raw)) {
            hiddenEl.value = raw;
            return;
        }
        if (typeEl.value === 'bearer') {
            hiddenEl.value = /^bearer\s+/i.test(raw) ? raw : `Bearer ${raw}`;
        } else {
            hiddenEl.value = raw;
        }
    }

    function populateAuthUiFromHeader(rawHeader, headersObj = null) {
        const typeEl = document.getElementById('modalRestAuthType');
        const tokenEl = document.getElementById('modalRestAuthToken');
        const wrapEl = document.getElementById('modalRestAuthTokenWrap');
        const hiddenEl = document.getElementById('modalRestAuth');
        if (!typeEl || !tokenEl || !wrapEl || !hiddenEl) return;
        const val = String(rawHeader || '').trim();
        hiddenEl.value = val;
        if (!val) {
            typeEl.value = 'none';
            tokenEl.value = '';
            wrapEl.classList.add('hidden');
        } else if (/^\*{4,}$/.test(val)) {
            const hasApiKeyHeader = !!(headersObj && (headersObj['X-API-Key'] || headersObj['x-api-key']));
            typeEl.value = hasApiKeyHeader ? 'x_api_key' : 'bearer';
            tokenEl.value = val;
            wrapEl.classList.remove('hidden');
        } else if (/^bearer\s+/i.test(val)) {
            typeEl.value = 'bearer';
            tokenEl.value = val.replace(/^bearer\s+/i, '');
            wrapEl.classList.remove('hidden');
        } else if (/^(wa_live_|wa_test_)/i.test(val)) {
            typeEl.value = 'x_api_key';
            tokenEl.value = val;
            wrapEl.classList.remove('hidden');
        } else {
            typeEl.value = 'raw';
            tokenEl.value = val;
            wrapEl.classList.remove('hidden');
        }
    }

    function toggleAuthTokenVisibility() {
        const tokenEl = document.getElementById('modalRestAuthToken');
        const eyeEl = document.getElementById('modalAuthEyeIcon');
        if (!tokenEl) return;
        const isMasked = tokenEl.classList.contains('secret-mask');
        tokenEl.classList.toggle('secret-mask', !isMasked);
        if (eyeEl) {
            eyeEl.setAttribute('data-lucide', isMasked ? 'eye-off' : 'eye');
            if (window.refreshLucideIcons) window.refreshLucideIcons(eyeEl.parentElement);
        }
    }

    async function aiWriteToolDescription() {
        const btn = document.getElementById('btnAiWriteDesc');
        const toolName = (document.getElementById('modalDisplayName')?.value || '').trim();
        const url = (document.getElementById('modalRestUrl')?.value || '').trim();
        const method = document.getElementById('modalRestMethod')?.value || 'GET';
        if (!toolName && !url) {
            showToast('Enter a Tool Name or Endpoint URL first.', 'error');
            return;
        }
        if (btn) { btn.disabled = true; btn.querySelector('span').textContent = 'Writing...'; }
        try {
            const res = await fetch(cfg.urls?.aiAssist || '/api/tools/ai-assist.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': toolsCsrfToken || (window.WGCore ? window.WGCore.csrfToken() : '')
                },
                body: JSON.stringify({ mode: 'description', tool_name: toolName, method, url })
            });
            const data = await res.json();
            if (!res.ok || !data.ok) throw new Error(data.error || 'Failed to generate description');
            document.getElementById('modalDescription').value = data.description || '';
            showToast('Description generated!', 'success');
        } catch (err) {
            showToast(err.message, 'error');
        } finally {
            if (btn) { btn.disabled = false; btn.querySelector('span').textContent = 'AI Write'; }
        }
    }

    async function aiGenerateToolParams() {
        const btn = document.getElementById('btnAiGenParams');
        const toolName = (document.getElementById('modalDisplayName')?.value || '').trim();
        const description = (document.getElementById('modalDescription')?.value || '').trim();
        const url = (document.getElementById('modalRestUrl')?.value || '').trim();
        const method = document.getElementById('modalRestMethod')?.value || 'GET';
        if (!url && !toolName) {
            showToast('Paste an Endpoint URL or enter a Tool Name first.', 'error');
            return;
        }
        if (btn) { btn.disabled = true; btn.querySelector('span').textContent = 'Generating...'; }
        try {
            const res = await fetch(cfg.urls?.aiAssist || '/api/tools/ai-assist.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': toolsCsrfToken || (window.WGCore ? window.WGCore.csrfToken() : '')
                },
                body: JSON.stringify({ mode: 'params', tool_name: toolName, description, method, url })
            });
            const data = await res.json();
            if (!res.ok || !data.ok) throw new Error(data.error || 'Failed to generate parameters');

            if (data.rewritten_url) {
                document.getElementById('modalRestUrl').value = data.rewritten_url;
            }
            if (!description && data.description) {
                document.getElementById('modalDescription').value = data.description;
            }
            if (data.body_template) {
                document.getElementById('modalRestBodyTemplate').value = typeof data.body_template === 'string'
                    ? data.body_template
                    : JSON.stringify(data.body_template, null, 2);
                toggleAdvancedToolSettings(true);
            }
            const container = document.getElementById('parameterCardsContainer');
            if (container && Array.isArray(data.parameters)) {
                container.innerHTML = '';
                if (data.parameters.length === 0) {
                    addParameterCard();
                } else {
                    data.parameters.forEach(p => {
                        addParameterCard(p.name || '', (p.type || 'STRING').toUpperCase(), p.description || '', p.required !== false);
                    });
                }
            }
            showToast(`Generated ${data.parameters?.length || 0} parameter(s).`, 'success');
        } catch (err) {
            showToast(err.message, 'error');
        } finally {
            if (btn) { btn.disabled = false; btn.querySelector('span').textContent = 'Generate Params (AI)'; }
        }
    }

    function openCustomToolDrawer() {
        document.getElementById('toolDrawerTitle').innerText = 'Add Tool';
        document.getElementById('modalToolId').value = '0';
        document.getElementById('modalDisplayName').value = '';
        document.getElementById('modalToolSlug').value = '';
        delete document.getElementById('modalToolSlug').dataset.manualEdited;
        document.getElementById('modalDescription').value = '';
        document.getElementById('modalRestMethod').value = 'GET';
        document.getElementById('modalRestUrl').value = '';
        populateAuthUiFromHeader('');
        document.getElementById('modalHeadersJson').value = '';
        document.getElementById('modalRestPath').value = '';
        document.getElementById('modalRestBodyTemplate').value = '';
        document.getElementById('modalWebhookUrl').value = '';
        document.getElementById('modalSharedLiveUrl').value = '';
        document.getElementById('modalSharedLiveToken').value = '';

        setCategoryUiValue('rest_api');
        toggleAdvancedToolSettings(false);

        const container = document.getElementById('parameterCardsContainer');
        container.innerHTML = '';
        addParameterCard();

        if (document.getElementById('modalIsActive')) document.getElementById('modalIsActive').checked = true;
        const drawer = document.getElementById('customToolDrawer');
        drawer.classList.remove('hidden');
        if (window.refreshLucideIcons) window.refreshLucideIcons(drawer);
    }

    function closeCustomToolDrawer() {
        document.getElementById('customToolDrawer').classList.add('hidden');
    }

    function addParameterCard(name = '', type = 'STRING', desc = '', required = true) {
        const container = document.getElementById('parameterCardsContainer');
        const card = document.createElement('div');
        card.className = 'param-row bg-slate-50/80 rounded-lg p-2 border border-slate-200/90 flex flex-col sm:flex-row sm:items-center gap-2 text-xs';
        card.innerHTML = `
            <div class="flex-1">
                <input type="text" name="param_names[]" value="${escapeHtml(name)}" required placeholder="Param Name" class="w-full text-xs font-mono px-2 py-1 border border-slate-200 rounded-md bg-white">
            </div>
            <div class="w-full sm:w-28">
                <select name="param_types[]" class="w-full text-xs font-mono px-2 py-1 border border-slate-200 rounded-md bg-white">
                    <option value="STRING" ${type === 'STRING' ? 'selected' : ''}>STRING</option>
                    <option value="NUMBER" ${type === 'NUMBER' ? 'selected' : ''}>NUMBER</option>
                    <option value="BOOLEAN" ${type === 'BOOLEAN' ? 'selected' : ''}>BOOLEAN</option>
                    <option value="INTEGER" ${type === 'INTEGER' ? 'selected' : ''}>INTEGER</option>
                </select>
            </div>
            <div class="flex-[2]">
                <input type="text" name="param_descriptions[]" value="${escapeHtml(desc)}" required placeholder="Description for AI" class="w-full text-xs px-2 py-1 border border-slate-200 rounded-md bg-white">
            </div>
            <div class="flex items-center justify-between sm:justify-start gap-2">
                <label class="inline-flex items-center gap-1 text-[11px] font-semibold text-slate-700 cursor-pointer">
                    <input type="checkbox" name="param_requireds[]" value="1" ${required ? 'checked' : ''} class="rounded text-slate-900">
                    <span>Req</span>
                </label>
                <button type="button" onclick="this.closest('.param-row').remove()" class="w-6 h-6 inline-flex items-center justify-center text-slate-400 hover:text-rose-600 rounded cursor-pointer" title="Delete">
                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                </button>
            </div>
        `;
        container.appendChild(card);
    }

    function escapeHtml(str) {
        if (window.WGCore && typeof window.WGCore.escapeHtml === 'function') {
            return window.WGCore.escapeHtml(str);
        }
        return String(str ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function handleToolEdit(btn) {
        const card = btn.closest('.tool-card');
        if (!card) return;
        const toolData = JSON.parse(card.getAttribute('data-tool'));
        if (!toolData) return;

        openCustomToolDrawer();
        document.getElementById('toolDrawerTitle').innerText = 'Edit: ' + toolData.display_name;
        document.getElementById('modalToolId').value = toolData.id;
        document.getElementById('modalDisplayName').value = toolData.display_name;
        document.getElementById('modalToolSlug').value = toolData.tool_slug;
        document.getElementById('modalToolSlug').dataset.manualEdited = 'true';
        document.getElementById('modalDescription').value = toolData.description;

        const cat = toolData.category || 'rest_api';
        setCategoryUiValue(cat);

        const exec = toolData.execution_config || {};
        if (cat === 'rest_api') {
            document.getElementById('modalRestMethod').value = exec.method || 'GET';
            document.getElementById('modalRestUrl').value = exec.url || '';
            const rawAuth = exec.headers?.Authorization || exec.headers?.['X-API-Key'] || exec.headers?.['x-api-key'] || '';
            populateAuthUiFromHeader(rawAuth, exec.headers || null);
            document.getElementById('modalRestPath').value = exec.response_path || '';
            document.getElementById('modalRestBodyTemplate').value = exec.body_template ? (typeof exec.body_template === 'string' ? exec.body_template : JSON.stringify(exec.body_template, null, 2)) : '';
            document.getElementById('modalHeadersJson').value = exec.headers ? JSON.stringify(exec.headers, null, 2) : '';
        } else if (cat === 'webhook') {
            document.getElementById('modalWebhookUrl').value = exec.target_url || '';
            toggleAdvancedToolSettings(true);
        } else if (cat === 'shared_env_api') {
            document.getElementById('modalSharedLiveUrl').value = exec.base_url || '';
            toggleAdvancedToolSettings(true);
        }

        const container = document.getElementById('parameterCardsContainer');
        container.innerHTML = '';
        const props = toolData.parameters_schema?.properties || {};
        const reqs = toolData.parameters_schema?.required || [];
        for (const [pName, pObj] of Object.entries(props)) {
            addParameterCard(pName, (pObj.type || 'STRING').toUpperCase(), pObj.description || '', reqs.includes(pName));
        }
        if (document.getElementById('modalIsActive')) document.getElementById('modalIsActive').checked = !!toolData.is_active;
    }

    let activeTestingTool = null;
    function handleToolTest(btn) {
        const card = btn.closest('.tool-card');
        if (!card) return;
        activeTestingTool = JSON.parse(card.getAttribute('data-tool'));
        if (!activeTestingTool) return;

        document.getElementById('testModalToolName').innerText = 'Test: ' + activeTestingTool.display_name;
        const formContainer = document.getElementById('testParamsForm');
        formContainer.innerHTML = '';

        const props = activeTestingTool.parameters_schema?.properties || {};
        for (const [pName, pObj] of Object.entries(props)) {
            const div = document.createElement('div');
            div.innerHTML = `
                <label class="block text-[11px] font-bold text-slate-700 mb-0.5">${escapeHtml(pName)} (${pObj.type || 'string'}):</label>
                <input type="text" data-param="${escapeHtml(pName)}" placeholder="${escapeHtml(pObj.description || '')}" class="test-param-input w-full text-xs px-2.5 py-1.5 border border-slate-200 rounded-lg">
            `;
            formContainer.appendChild(div);
        }

        if (Object.keys(props).length === 0) {
            formContainer.innerHTML = '<p class="text-xs text-slate-400 italic">No parameters required. Click Run Test below.</p>';
        }

        document.getElementById('testResultContainer').classList.add('hidden');
        document.getElementById('toolTestModal').classList.remove('hidden');
    }

    function closeToolTestModal() {
        document.getElementById('toolTestModal').classList.add('hidden');
    }

    async function executeMockToolTest() {
        if (!activeTestingTool) return;
        const resBox = document.getElementById('testResultContainer');
        const resPre = document.getElementById('testResultJson');
        resBox.classList.remove('hidden');
        resPre.innerText = 'Executing call...';

        const args = {};
        document.querySelectorAll('.test-param-input').forEach(inp => {
            args[inp.dataset.param] = inp.value;
        });

        try {
            const res = await fetch(cfg.urls.testTool, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': toolsCsrfToken || (window.WGCore ? window.WGCore.csrfToken() : '')
                },
                body: JSON.stringify({
                    tool_slug: activeTestingTool.tool_slug,
                    category: activeTestingTool.category || 'rest_api',
                    execution_config: activeTestingTool.execution_config || {},
                    args: args
                }),
                credentials: 'same-origin'
            });
            const data = await res.json();
            resPre.innerText = JSON.stringify(data.data || data, null, 2);
        } catch (e) {
            resPre.innerText = 'Test execution finished: ' + e.message;
        }
    }

    // Execution Log Pagination (10 per page)
    let invocationsPage = 1;
    const invocationsPageSize = 10;

    function renderInvocationsPage() {
        const rows = Array.from(document.querySelectorAll('#invocationsTableBody .invocation-row'));
        const bar = document.getElementById('invocationsPaginationBar');
        const rangeEl = document.getElementById('invocationsPageRange');
        const prevBtn = document.getElementById('invocationsPrevBtn');
        const nextBtn = document.getElementById('invocationsNextBtn');
        const pillsEl = document.getElementById('invocationsPagePills');
        if (!bar) return;

        const total = rows.length;
        if (total === 0) {
            bar.classList.add('hidden');
            return;
        }

        const totalPages = Math.ceil(total / invocationsPageSize) || 1;
        if (invocationsPage > totalPages) invocationsPage = totalPages;
        if (invocationsPage < 1) invocationsPage = 1;

        const startIdx = (invocationsPage - 1) * invocationsPageSize;
        const endIdx = startIdx + invocationsPageSize;

        rows.forEach((row, idx) => {
            row.classList.toggle('hidden', idx < startIdx || idx >= endIdx);
        });

        bar.classList.toggle('hidden', totalPages <= 1);
        if (rangeEl) {
            rangeEl.textContent = `Showing ${startIdx + 1}–${Math.min(endIdx, total)} of ${total}`;
        }
        if (prevBtn) prevBtn.disabled = invocationsPage <= 1;
        if (nextBtn) nextBtn.disabled = invocationsPage >= totalPages;

        if (pillsEl) {
            pillsEl.innerHTML = '';
            for (let i = 1; i <= totalPages; i++) {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.textContent = String(i);
                btn.className = `w-7 h-7 rounded-md text-xs font-medium transition-colors cursor-pointer ${
                    i === invocationsPage ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-100 border border-slate-200'
                }`;
                btn.onclick = () => {
                    invocationsPage = i;
                    renderInvocationsPage();
                };
                pillsEl.appendChild(btn);
            }
        }
    }

    function changeInvocationsPage(delta) {
        invocationsPage += delta;
        renderInvocationsPage();
    }

    function openInvocationDetails(inv) {
        if (!inv) return;
        document.getElementById('invModalToolSlug').innerText = inv.tool_name || 'unknown_tool';
        document.getElementById('invModalTime').innerText = inv.created_at || 'N/A';
        document.getElementById('invModalLatency').innerText = (inv.execution_time_ms || 0) + 'ms';
        document.getElementById('invModalPhone').innerText = inv.caller_phone || 'unknown';
        
        const roleEl = document.getElementById('invModalRole');
        roleEl.innerText = (inv.caller_role || 'guest').toUpperCase();
        roleEl.className = 'font-bold text-[11px] ' + (inv.caller_role === 'admin' ? 'text-purple-700' : (inv.caller_role === 'customer' ? 'text-blue-700' : 'text-slate-600'));

        const statusEl = document.getElementById('invModalStatusBadge');
        const isSuccess = inv.status === 'success';
        const isDenied = inv.status === 'denied';
        statusEl.innerText = (inv.status || 'UNKNOWN').toUpperCase();
        statusEl.className = 'px-1.5 py-0.2 rounded text-[9px] font-bold uppercase font-mono ' + 
            (isSuccess ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 
            (isDenied ? 'bg-amber-100 text-amber-800 border border-amber-300' : 'bg-rose-100 text-rose-800 border border-rose-200'));

        const errContainer = document.getElementById('invModalErrorContainer');
        const errMsgEl = document.getElementById('invModalErrorMessage');
        if (inv.error_message || !isSuccess) {
            let msg = inv.error_message;
            if (!msg && inv.tool_result) {
                try {
                    const parsed = JSON.parse(inv.tool_result);
                    msg = parsed.error || parsed.details?.message || parsed.message;
                } catch (_) {}
            }
            errMsgEl.innerText = msg || 'Execution failure recorded.';
            errContainer.classList.remove('hidden');
        } else {
            errContainer.classList.add('hidden');
        }

        let argsFormatted = '';
        try {
            const parsedArgs = typeof inv.tool_arguments === 'string' ? JSON.parse(inv.tool_arguments) : (inv.tool_arguments || {});
            argsFormatted = JSON.stringify(parsedArgs, null, 2);
        } catch (_) {
            argsFormatted = String(inv.tool_arguments || '{}');
        }
        document.getElementById('invModalArgsJson').innerText = argsFormatted;

        let resultFormatted = '';
        try {
            const parsedRes = typeof inv.tool_result === 'string' ? JSON.parse(inv.tool_result) : (inv.tool_result || {});
            resultFormatted = JSON.stringify(parsedRes, null, 2);
        } catch (_) {
            resultFormatted = String(inv.tool_result || '{}');
        }
        document.getElementById('invModalResultJson').innerText = resultFormatted;

        document.getElementById('invocationDetailsModal').classList.remove('hidden');
    }

    function closeInvocationDetails() {
        document.getElementById('invocationDetailsModal').classList.add('hidden');
    }

    function copyPreContent(preId, btn) {
        const text = document.getElementById(preId)?.innerText || '';
        if (!text) return;
        navigator.clipboard.writeText(text).then(() => {
            const orig = btn.innerText;
            btn.innerText = 'Copied';
            setTimeout(() => { btn.innerText = orig; }, 1500);
        });
    }

    function loadPresetToDrawer(slug) {
        const preset = (appStorePresetsCatalog || []).find(p => p.slug === slug);
        if (!preset) return;

        closePresetsModal();
        openCustomToolDrawer();

        document.getElementById('toolDrawerTitle').innerText = 'Preset: ' + (preset.title || preset.slug);
        document.getElementById('modalToolId').value = '0';
        document.getElementById('modalDisplayName').value = preset.title || '';
        document.getElementById('modalToolSlug').value = preset.slug || '';
        document.getElementById('modalToolSlug').dataset.manualEdited = 'true';
        document.getElementById('modalDescription').value = preset.description || '';

        const cat = preset.category || 'rest_api';
        setCategoryUiValue(cat);

        const exec = preset.execution_config || {};
        if (cat === 'rest_api') {
            document.getElementById('modalRestMethod').value = exec.method || 'GET';
            document.getElementById('modalRestUrl').value = exec.url || '';
            document.getElementById('modalRestAuth').value = exec.headers?.Authorization || exec.headers?.['X-API-Key'] || exec.headers?.['x-api-key'] || '';
            document.getElementById('modalRestPath').value = exec.response_path || '';
            document.getElementById('modalRestBodyTemplate').value = exec.body_template ? (typeof exec.body_template === 'string' ? exec.body_template : JSON.stringify(exec.body_template, null, 2)) : '';
            document.getElementById('modalHeadersJson').value = exec.headers ? JSON.stringify(exec.headers, null, 2) : '';
        } else if (cat === 'webhook') {
            document.getElementById('modalWebhookUrl').value = exec.target_url || '';
        } else if (cat === 'shared_env_api') {
            document.getElementById('modalSharedLiveUrl').value = exec.base_url || '';
            document.getElementById('modalSharedLiveToken').value = exec.bearer_token || '';
        }

        const roles = Array.isArray(preset.rbac_roles) ? preset.rbac_roles : ['guest', 'customer', 'admin'];
        ['guest', 'customer', 'admin'].forEach(r => {
            const cb = document.querySelector(`input[name="rbac_roles[]"][value="${r}"]`);
            if (cb) cb.checked = roles.includes(r);
        });

        const container = document.getElementById('parameterCardsContainer');
        container.innerHTML = '';
        const params = Array.isArray(preset.parameters) ? preset.parameters : [];
        if (params.length > 0) {
            params.forEach(p => {
                addParameterCard(p.name || '', p.type || 'STRING', p.description || '', !!p.required);
            });
        } else {
            addParameterCard();
        }
    }

    function openPresetsModal() {
        document.getElementById('presetsModal').classList.remove('hidden');
    }

    function closePresetsModal() {
        document.getElementById('presetsModal').classList.add('hidden');
    }

    function openAiImporterModal() {
        document.getElementById('aiImporterModal').classList.remove('hidden');
        switchImporterTab('curl');
        document.getElementById('aiImporterResult').classList.add('hidden');
        document.getElementById('aiImporterLoading').classList.add('hidden');
    }

    function closeAiImporterModal() {
        document.getElementById('aiImporterModal').classList.add('hidden');
    }

    function openImporterKeySelectorModal() {
        tempSelectedAiKeyId = selectedAiKeyId;
        renderImporterKeyList();
        const modal = document.getElementById('importerKeySelectorModal');
        if (modal) {
            importerKeySelectorPreviousFocus = document.activeElement;
            modal.classList.remove('hidden');
            document.body.classList.add('overflow-hidden');
            modal.querySelector('button[aria-label]')?.focus();
        }
    }

    function closeImporterKeySelectorModal() {
        const modal = document.getElementById('importerKeySelectorModal');
        if (modal) {
            modal.classList.add('hidden');
            document.body.classList.remove('overflow-hidden');
            if (importerKeySelectorPreviousFocus && typeof importerKeySelectorPreviousFocus.focus === 'function') {
                importerKeySelectorPreviousFocus.focus();
            }
            importerKeySelectorPreviousFocus = null;
        }
    }

    function renderImporterKeyList() {
        const container = document.getElementById('importerKeyListContainer');
        if (!container) return;

        const isOfflineChecked = (tempSelectedAiKeyId === 'offline');
        const isAutoChecked = (tempSelectedAiKeyId === 'auto' || !tempSelectedAiKeyId);

        const renderLinearRow = (id, iconName, iconColor, title, badgeText, badgeCls, subtitle, isSelected) => `
            <button type="button" onclick="onTempKeySelect('${escapeHtml(String(id))}')" role="radio" aria-checked="${isSelected}"
                class="w-full text-left px-3.5 py-2.5 flex items-center justify-between gap-3 transition-colors cursor-pointer ${isSelected ? 'bg-slate-100/90' : 'bg-white hover:bg-slate-50'}">
                <div class="flex items-center gap-2.5 min-w-0">
                    <span class="w-7 h-7 rounded-md border border-slate-200 bg-white flex items-center justify-center shrink-0 ${iconColor}">
                        <i data-lucide="${iconName}" class="w-3.5 h-3.5"></i>
                    </span>
                    <div class="min-w-0">
                        <div class="flex items-center gap-1.5 flex-wrap">
                            <span class="text-xs font-semibold text-slate-900 truncate">${title}</span>
                            ${badgeText ? `<span class="px-1.5 py-0.5 rounded text-[9px] font-semibold uppercase tracking-wide border ${badgeCls}">${badgeText}</span>` : ''}
                        </div>
                        ${subtitle ? `<p class="text-[11px] text-slate-500 truncate mt-0.5">${subtitle}</p>` : ''}
                    </div>
                </div>
                <span class="w-4 h-4 flex items-center justify-center shrink-0 ${isSelected ? 'text-slate-900' : 'text-transparent'}">
                    <i data-lucide="check" class="w-4 h-4"></i>
                </span>
            </button>
        `;

        let html = '<div class="divide-y divide-slate-200 rounded-lg border border-slate-200 bg-white overflow-hidden">';
        html += renderLinearRow(
            'offline',
            'zap',
            'text-amber-600',
            'Offline cURL Parser',
            'No AI',
            'bg-emerald-50 text-emerald-700 border-emerald-200',
            'Deterministic PHP parser — zero AI tokens.',
            isOfflineChecked
        );
        html += renderLinearRow(
            'auto',
            'sparkles',
            'text-indigo-600',
            'Auto Cascade',
            'Recommended',
            'bg-indigo-50 text-indigo-700 border-indigo-200',
            'Routes through your active AI Credentials keys.',
            isAutoChecked
        );
        html += '</div>';

        if (availableAiKeysCatalog && availableAiKeysCatalog.length > 0) {
            html += `<div class="flex items-center justify-between pt-3 pb-1.5 px-0.5"><span class="text-[10px] font-semibold uppercase tracking-wider text-slate-500">Configured API Keys</span><span class="text-[10px] text-slate-400">${availableAiKeysCatalog.length}</span></div>`;
            html += '<div class="divide-y divide-slate-200 rounded-lg border border-slate-200 bg-white overflow-hidden">';
            availableAiKeysCatalog.forEach(k => {
                const isChecked = (String(tempSelectedAiKeyId) === String(k.id));
                const prov = (k.provider || 'gemini').toLowerCase();
                let provTitle = 'Custom';
                let provBadge = 'bg-slate-100 text-slate-700 border-slate-200';
                if (prov === 'gemini') {
                    provTitle = 'Gemini';
                    provBadge = 'bg-indigo-50 text-indigo-700 border-indigo-200';
                } else if (prov === 'groq') {
                    provTitle = 'Groq';
                    provBadge = 'bg-amber-50 text-amber-800 border-amber-200';
                } else if (prov === 'openrouter' || prov === 'custom') {
                    provTitle = 'Custom';
                    provBadge = 'bg-emerald-50 text-emerald-700 border-emerald-200';
                }
                const subtitle = [k.model ? `Model: ${escapeHtml(k.model)}` : '', Number(k.is_active) === 0 ? 'Paused' : 'Active'].filter(Boolean).join(' · ');
                html += renderLinearRow(
                    k.id,
                    'key-round',
                    'text-slate-600',
                    escapeHtml(k.label || 'API Key'),
                    escapeHtml(provTitle),
                    provBadge,
                    subtitle,
                    isChecked
                );
            });
            html += '</div>';
        } else {
            html += `
                <div class="mt-3 p-3 rounded-lg border border-dashed border-slate-300 bg-white text-center space-y-1.5">
                    <p class="text-xs text-slate-600 font-medium">No custom AI keys configured.</p>
                    <a href="${escapeHtml(cfg.urls.aiCredentials)}" target="_blank" class="inline-flex items-center gap-1 text-[11px] font-semibold text-indigo-600 hover:text-indigo-800">
                        <span>+ Add key in AI Credentials</span>
                    </a>
                </div>
            `;
        }

        container.innerHTML = html;
        if (window.refreshLucideIcons) window.refreshLucideIcons(container);
    }

    function onTempKeySelect(id) {
        tempSelectedAiKeyId = id;
        renderImporterKeyList();
    }

    function handleKeyCardClick(id) {
        onTempKeySelect(id);
    }

    function applyImporterKeySelection() {
        selectedAiKeyId = tempSelectedAiKeyId;

        const headerLabel = document.getElementById('importerSelectedKeyLabel');
        const footerLabel = document.getElementById('footerSelectedKeyText');

        if (selectedAiKeyId === 'offline') {
            selectedAiKeyLabel = 'Offline cURL Parser';
            if (headerLabel) headerLabel.textContent = 'Offline cURL';
            if (footerLabel) footerLabel.innerHTML = '<svg class="w-3 h-3 text-amber-500 shrink-0 inline-block mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>Offline cURL Engine (Deterministic / Zero AI Tokens)';
        } else if (selectedAiKeyId === 'auto') {
            selectedAiKeyLabel = 'Auto Cascade';
            if (headerLabel) headerLabel.textContent = 'Auto Cascade';
            if (footerLabel) footerLabel.innerHTML = '<svg class="w-3 h-3 text-amber-500 shrink-0 inline-block mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>Auto Cascade (AI Multi-Key Failover)';
        } else {
            const keyObj = (availableAiKeysCatalog || []).find(k => String(k.id) === String(selectedAiKeyId));
            const prov = keyObj ? (keyObj.provider || '').toUpperCase() : 'AI';
            const label = keyObj ? (keyObj.label || 'Key') : 'Key #' + selectedAiKeyId;
            const model = keyObj ? (keyObj.model || '') : '';

            selectedAiKeyLabel = `${label}` + (model ? ` (${model})` : '');
            if (headerLabel) headerLabel.textContent = label;
            if (footerLabel) footerLabel.textContent = `🔑 ${prov}: ${label}` + (model ? ` (${model})` : '');
        }

        closeImporterKeySelectorModal();
    }

    function switchImporterTab(tab) {
        activeImporterTab = tab;
        ['curl', 'prompt', 'docs', 'shared'].forEach(t => {
            const btn = document.getElementById('tabBtn' + t.charAt(0).toUpperCase() + t.slice(1));
            const panel = document.getElementById('importerPanel' + t.charAt(0).toUpperCase() + t.slice(1));
            if (btn) {
                if (t === tab) {
                    btn.className = 'importer-tab-btn px-2.5 py-1 rounded-md text-xs font-semibold bg-slate-900 text-white shadow-2xs transition-all cursor-pointer';
                } else {
                    btn.className = 'importer-tab-btn px-2.5 py-1 rounded-md text-xs font-semibold text-slate-600 hover:bg-slate-100 hover:text-slate-900 transition-all cursor-pointer';
                }
            }
            if (panel) {
                panel.classList.toggle('hidden', t !== tab);
            }
        });
    }

    function fillSharedExample(type) {
        const input = document.getElementById('aiImporterSharedInput');
        if (type === 'local') {
            input.value = `curl -X GET "http://localhost/api/v1/health" \\\n  -H "Accept: application/json"`;
        } else if (type === 'cpanel') {
            input.value = `curl -X GET "https://api.yourdomain.com/api/v1/health" \\\n  -H "Accept: application/json"`;
        }
    }

    function fillCurlExample(type) {
        const input = document.getElementById('aiImporterCurlInput');
        if (type === 'shiprocket') {
            input.value = `curl -X GET "https://apiv2.shiprocket.in/v1/external/courier/track/awb?awb_code=9876543210" \\\n  -H "Authorization: Bearer YOUR_TOKEN" \\\n  -H "Accept: application/json"`;
        } else if (type === 'weather') {
            input.value = `curl -X GET "https://api.open-meteo.com/v1/forecast?latitude=25.59&longitude=85.14&current=temperature_2m" \\\n  -H "Accept: application/json"`;
        }
    }

    function fillPromptExample(type) {
        const input = document.getElementById('aiImporterPromptInput');
        if (type === 'delhivery') {
            input.value = 'Track courier package with Delhivery API using waybill number';
        } else if (type === 'razorpay') {
            input.value = 'Check Razorpay payment status using payment_id';
        }
    }

    async function generateToolFromAI() {
        const btn = document.getElementById('btnAiGenerate');
        const loading = document.getElementById('aiImporterLoading');
        const resultBox = document.getElementById('aiImporterResult');
        const loadingText = document.getElementById('aiImporterLoadingText');

        let rawContent = '';
        let inputType = activeImporterTab;

        if (activeImporterTab === 'curl') {
            rawContent = document.getElementById('aiImporterCurlInput').value.trim();
        } else if (activeImporterTab === 'shared') {
            rawContent = document.getElementById('aiImporterSharedInput').value.trim();
        } else if (activeImporterTab === 'prompt') {
            rawContent = document.getElementById('aiImporterPromptInput').value.trim();
        } else {
            rawContent = document.getElementById('aiImporterDocsInput').value.trim();
        }

        if (!rawContent) {
            alert('Please enter input content first.');
            return;
        }

        btn.disabled = true;
        btn.classList.add('opacity-50');
        loading.classList.remove('hidden');
        resultBox.classList.add('hidden');
        document.getElementById('importerTestBox').classList.add('hidden');
        if (selectedAiKeyId === 'offline') {
            loadingText.textContent = 'Parsing via Offline cURL Engine...';
        } else if (selectedAiKeyId !== 'auto') {
            loadingText.textContent = 'Synthesizing with ' + selectedAiKeyLabel + '...';
        } else {
            loadingText.textContent = 'Parsing & synthesizing...';
        }

        try {
            const res = await fetch(cfg.urls.aiGenerateTool, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': toolsCsrfToken || (window.WGCore ? window.WGCore.csrfToken() : '')
                },
                body: JSON.stringify({
                    raw_content: rawContent,
                    input_type: inputType,
                    selected_key_id: selectedAiKeyId
                }),
                credentials: 'same-origin'
            });

            const data = await res.json();
            if (!res.ok || !data.ok || !data.tool) {
                throw new Error(data.error || 'Failed to generate tool definition.');
            }

            currentGeneratedTool = data.tool;
            renderGeneratedPreview(data.tool, data.source || 'AI Copilot');
            resultBox.classList.remove('hidden');
            resultBox.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        } catch (err) {
            alert('Error: ' + err.message);
        } finally {
            btn.disabled = false;
            btn.classList.remove('opacity-50');
            loading.classList.add('hidden');
        }
    }

    function renderGeneratedPreview(tool, source) {
        document.getElementById('resDisplayName').textContent = tool.display_name || 'Custom Tool';
        document.getElementById('resToolSlug').textContent = tool.tool_slug || 'custom_tool';
        document.getElementById('resDescription').textContent = tool.description || '';

        const exec = tool.execution_config || {};
        document.getElementById('resMethod').textContent = (exec.method || 'GET').toUpperCase();
        document.getElementById('resUrl').textContent = exec.url || exec.base_url || exec.target_url || '';

        const headers = exec.headers || {};
        const headersStr = Object.entries(headers).map(([k, v]) => `${k}: ${v}`).join(' | ');
        const hBox = document.getElementById('resHeadersBox');
        if (headersStr) {
            hBox.textContent = 'Headers: ' + headersStr;
            hBox.classList.remove('hidden');
        } else {
            hBox.classList.add('hidden');
        }

        const bBox = document.getElementById('resBodyTemplateBox');
        if (exec.body_template) {
            bBox.classList.remove('hidden');
            document.getElementById('resBodyTemplatePre').textContent = typeof exec.body_template === 'string'
                ? exec.body_template
                : JSON.stringify(exec.body_template, null, 2);
        } else {
            bBox.classList.add('hidden');
        }

        const params = Array.isArray(tool.parameters) ? tool.parameters : [];
        document.getElementById('resParamCount').textContent = params.length;
        const tbody = document.getElementById('resParamsTableBody');
        tbody.innerHTML = '';

        if (params.length === 0) {
            tbody.innerHTML = `<tr><td colspan="4" class="px-2 py-2 text-center text-slate-400 font-sans">No required parameters</td></tr>`;
        } else {
            params.forEach(p => {
                const tr = document.createElement('tr');
                tr.innerHTML = `
                    <td class="px-2 py-1.5 font-bold text-slate-800">${escapeHtml(p.name || '')}</td>
                    <td class="px-2 py-1.5 text-indigo-700">${escapeHtml(p.type || 'STRING')}</td>
                    <td class="px-2 py-1.5 font-sans text-slate-600">${escapeHtml(p.description || '')}</td>
                    <td class="px-2 py-1.5 text-center">${p.required ? '<span class="text-emerald-600 font-bold">YES</span>' : '<span class="text-slate-400">NO</span>'}</td>
                `;
                tbody.appendChild(tr);
            });
        }
    }

    async function testGeneratedTool() {
        if (!currentGeneratedTool) return;
        const btn = document.getElementById('btnTestGenerated');
        const testBox = document.getElementById('importerTestBox');
        const testMeta = document.getElementById('importerTestMeta');
        const testOutput = document.getElementById('importerTestOutput');

        btn.disabled = true;
        btn.innerText = 'Testing...';
        testBox.classList.remove('hidden');
        testMeta.textContent = 'Calling server...';
        testOutput.textContent = 'Running test...';

        const sampleArgs = {};
        const params = Array.isArray(currentGeneratedTool.parameters) ? currentGeneratedTool.parameters : [];
        params.forEach(p => {
            const k = (p.name || '').toLowerCase();
            if (k.includes('lat')) sampleArgs[p.name] = 25.5941;
            else if (k.includes('lon')) sampleArgs[p.name] = 85.1376;
            else if (k.includes('city') || k === 'q') sampleArgs[p.name] = 'Patna';
            else if (k.includes('order')) sampleArgs[p.name] = 'ORD-98765';
            else if (k.includes('waybill') || k.includes('awb')) sampleArgs[p.name] = '9876543210';
            else sampleArgs[p.name] = 'test_value';
        });

        const startTime = performance.now();
        try {
            const res = await fetch(cfg.urls.testTool, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': toolsCsrfToken || (window.WGCore ? window.WGCore.csrfToken() : '')
                },
                body: JSON.stringify({
                    category: currentGeneratedTool.category || 'rest_api',
                    execution_config: currentGeneratedTool.execution_config || {},
                    args: sampleArgs
                }),
                credentials: 'same-origin'
            });

            const data = await res.json();
            const latency = Math.round(performance.now() - startTime);

            if (data.ok) {
                testMeta.className = 'text-emerald-400 font-bold';
                testMeta.textContent = `HTTP ${data.status || 200} OK (${data.latency_ms || latency}ms)`;
            } else {
                testMeta.className = 'text-rose-400 font-bold';
                testMeta.textContent = `HTTP ${data.status || 400} Error (${data.latency_ms || latency}ms)`;
            }

            testOutput.textContent = JSON.stringify(data.data || data, null, 2);
        } catch (err) {
            testMeta.className = 'text-rose-400 font-bold';
            testMeta.textContent = 'Network Error';
            testOutput.textContent = 'Error: ' + err.message;
        } finally {
            btn.disabled = false;
            btn.innerText = 'Test Call';
        }
    }

    function applyGeneratedToolToBuilder() {
        if (!currentGeneratedTool) return;
        closeAiImporterModal();
        openCustomToolDrawer();

        document.getElementById('toolDrawerTitle').innerText = 'Edit: ' + (currentGeneratedTool.display_name || 'Custom Tool');
        document.getElementById('modalToolId').value = '0';
        document.getElementById('modalDisplayName').value = currentGeneratedTool.display_name || '';
        document.getElementById('modalToolSlug').value = currentGeneratedTool.tool_slug || '';
        document.getElementById('modalToolSlug').dataset.manualEdited = 'true';
        document.getElementById('modalDescription').value = currentGeneratedTool.description || '';

        const cat = currentGeneratedTool.category || 'rest_api';
        setCategoryUiValue(cat);

        const exec = currentGeneratedTool.execution_config || {};
        if (cat === 'rest_api') {
            document.getElementById('modalRestMethod').value = exec.method || 'GET';
            document.getElementById('modalRestUrl').value = exec.url || '';
            populateAuthUiFromHeader(exec.headers?.Authorization || exec.headers?.['X-API-Key'] || exec.headers?.['x-api-key'] || '', exec.headers || null);
            document.getElementById('modalRestPath').value = exec.response_path || '';
            document.getElementById('modalHeadersJson').value = exec.headers ? JSON.stringify(exec.headers, null, 2) : '';
            if (exec.body_template) {
                document.getElementById('modalRestBodyTemplate').value = typeof exec.body_template === 'string'
                    ? exec.body_template
                    : JSON.stringify(exec.body_template, null, 2);
            } else {
                document.getElementById('modalRestBodyTemplate').value = '';
            }
        } else if (cat === 'shared_env_api') {
            document.getElementById('modalSharedLiveUrl').value = exec.base_url || '';
            document.getElementById('modalSharedLiveToken').value = exec.bearer_token || '';
        } else if (cat === 'webhook') {
            document.getElementById('modalWebhookUrl').value = exec.target_url || '';
        }

        const container = document.getElementById('parameterCardsContainer');
        container.innerHTML = '';
        const params = Array.isArray(currentGeneratedTool.parameters) ? currentGeneratedTool.parameters : [];
        if (params.length > 0) {
            params.forEach(p => {
                addParameterCard(p.name || '', p.type || 'STRING', p.description || '', !!p.required);
            });
        } else {
            addParameterCard();
        }
    }

    async function saveGeneratedToolDirectly() {
        if (!currentGeneratedTool) return;
        const formData = new FormData();
        formData.append('csrf_token', toolsCsrfToken);
        formData.append('tool_id', '0');
        formData.append('tool_slug', currentGeneratedTool.tool_slug || '');
        formData.append('display_name', currentGeneratedTool.display_name || '');
        formData.append('category', currentGeneratedTool.category || 'rest_api');
        formData.append('description', currentGeneratedTool.description || '');
        formData.append('is_active', '1');

        const exec = currentGeneratedTool.execution_config || {};
        if (currentGeneratedTool.category === 'rest_api') {
            formData.append('rest_method', exec.method || 'GET');
            formData.append('rest_url', exec.url || '');
            if (exec.headers?.Authorization) {
                formData.append('rest_auth_header', exec.headers.Authorization);
            }
            if (exec.headers) {
                formData.append('headers_json', typeof exec.headers === 'string' ? exec.headers : JSON.stringify(exec.headers));
            }
            if (exec.body_template) {
                formData.append('body_template', typeof exec.body_template === 'string' ? exec.body_template : JSON.stringify(exec.body_template));
            }
            formData.append('rest_response_path', exec.response_path || '');
        } else if (currentGeneratedTool.category === 'shared_env_api') {
            formData.append('shared_live_url', exec.base_url || '');
            formData.append('shared_live_token', exec.bearer_token || '');
        } else if (currentGeneratedTool.category === 'webhook') {
            formData.append('webhook_url', exec.target_url || '');
        }

        (currentGeneratedTool.rbac_roles || ['guest', 'customer', 'admin']).forEach(r => {
            formData.append('rbac_roles[]', r);
        });

        const params = Array.isArray(currentGeneratedTool.parameters) ? currentGeneratedTool.parameters : [];
        params.forEach(p => {
            formData.append('param_names[]', p.name || '');
            formData.append('param_types[]', p.type || 'STRING');
            formData.append('param_descriptions[]', p.description || '');
            if (p.required) {
                formData.append('param_requireds[]', '1');
            }
        });

        try {
            const res = await fetch(cfg.urls.customToolSave, {
                method: 'POST',
                body: formData,
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json'
                },
                credentials: 'same-origin'
            });
            const data = await res.json();
            if (!res.ok || !data.ok) {
                throw new Error(data.error || 'Failed to save generated tool.');
            }

            closeAiImporterModal();
            if (data.tool) {
                upsertToolCardInDom(data.tool);
            } else {
                await refreshToolsList();
            }
            showToast(data.message || `Custom Tool "${currentGeneratedTool.display_name}" created.`, 'success');
        } catch (err) {
            showToast(err.message || 'Error saving generated tool.', 'error');
        }
    }

    // =========================================================
    // TOOLS ZIP EXPORT LOGIC (RADIO / CHECKBOX SELECTION MODE)
    // =========================================================
    let isExportMode = false;
    const selectedExportToolIds = new Set();

    function toggleExportMode() {
        if (!isExportMode) {
            enterExportMode();
        } else {
            exitExportMode();
        }
    }

    function enterExportMode() {
        isExportMode = true;
        const toggleBtn = document.getElementById('toolsExportToggleBtn');
        const toggleBtnText = document.getElementById('toolsExportToggleBtnText');
        const selectionBar = document.getElementById('exportSelectionBar');
        const cardsGrid = document.getElementById('toolsCardsGrid');

        if (toggleBtn) {
            toggleBtn.className = 'inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold bg-indigo-50 border border-indigo-300 text-indigo-700 shadow-2xs transition-all cursor-pointer';
        }
        if (toggleBtnText) toggleBtnText.textContent = 'Cancel Export';
        if (selectionBar) selectionBar.classList.remove('hidden');

        // Reveal selection indicators on all tool cards
        document.querySelectorAll('.export-indicator-wrap').forEach(el => el.classList.remove('hidden'));
        document.querySelectorAll('.tool-toggle-form').forEach(el => el.classList.add('hidden'));

        // Highlight cards grid
        if (cardsGrid) {
            cardsGrid.classList.add('export-mode-active');
        }
        document.querySelectorAll('.tool-card').forEach(card => {
            card.classList.add('cursor-pointer', 'select-none');
            const footer = card.querySelector('.tool-card-footer');
            if (footer) footer.style.pointerEvents = 'none';
        });

        updateExportUI();
    }

    function exitExportMode() {
        isExportMode = false;
        const toggleBtn = document.getElementById('toolsExportToggleBtn');
        const toggleBtnText = document.getElementById('toolsExportToggleBtnText');
        const selectionBar = document.getElementById('exportSelectionBar');
        const cardsGrid = document.getElementById('toolsCardsGrid');

        if (toggleBtn) {
            toggleBtn.className = 'inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold bg-white hover:bg-slate-50 text-slate-700 border border-slate-200 shadow-2xs transition-all active:scale-[0.98] cursor-pointer';
        }
        if (toggleBtnText) toggleBtnText.textContent = 'Export ZIP';
        if (selectionBar) selectionBar.classList.add('hidden');

        // Hide indicators and restore cards
        document.querySelectorAll('.export-indicator-wrap').forEach(el => el.classList.add('hidden'));
        document.querySelectorAll('.tool-toggle-form').forEach(el => el.classList.remove('hidden'));

        if (cardsGrid) {
            cardsGrid.classList.remove('export-mode-active');
        }
        document.querySelectorAll('.tool-card').forEach(card => {
            card.classList.remove('cursor-pointer', 'select-none', 'ring-2', 'ring-indigo-500', 'border-indigo-400', 'bg-indigo-50/20');
            const circle = card.querySelector('.export-radio-circle');
            if (circle) circle.className = 'w-5 h-5 rounded-full border-2 border-slate-300 bg-white flex items-center justify-center transition-all duration-150 export-radio-circle shadow-2xs group-hover:border-indigo-400';
            const check = card.querySelector('.export-check-svg');
            if (check) check.classList.add('hidden');
            const footer = card.querySelector('.tool-card-footer');
            if (footer) footer.style.pointerEvents = '';
        });

        selectedExportToolIds.clear();
        updateExportUI();
    }

    function handleCardExportSelect(cardEl, event) {
        if (!isExportMode) return;

        event.preventDefault();
        event.stopPropagation();

        const toolId = parseInt(cardEl.dataset.toolId, 10);
        if (!toolId) return;

        if (selectedExportToolIds.has(toolId)) {
            selectedExportToolIds.delete(toolId);
            cardEl.classList.remove('ring-2', 'ring-indigo-500', 'border-indigo-400', 'bg-indigo-50/20');
            const circle = cardEl.querySelector('.export-radio-circle');
            if (circle) circle.className = 'w-5 h-5 rounded-full border-2 border-slate-300 bg-white flex items-center justify-center transition-all duration-150 export-radio-circle shadow-2xs group-hover:border-indigo-400';
            const check = cardEl.querySelector('.export-check-svg');
            if (check) check.classList.add('hidden');
        } else {
            selectedExportToolIds.add(toolId);
            cardEl.classList.add('ring-2', 'ring-indigo-500', 'border-indigo-400', 'bg-indigo-50/20');
            const circle = cardEl.querySelector('.export-radio-circle');
            if (circle) circle.className = 'w-5 h-5 rounded-full border-2 border-indigo-600 bg-indigo-600 flex items-center justify-center transition-all duration-150 export-radio-circle shadow-2xs';
            const check = cardEl.querySelector('.export-check-svg');
            if (check) check.classList.remove('hidden');
        }

        updateExportUI();
    }

    function selectAllExportTools() {
        document.querySelectorAll('.tool-card').forEach(card => {
            const toolId = parseInt(card.dataset.toolId, 10);
            if (toolId) {
                selectedExportToolIds.add(toolId);
                card.classList.add('ring-2', 'ring-indigo-500', 'border-indigo-400', 'bg-indigo-50/20');
                const circle = card.querySelector('.export-radio-circle');
                if (circle) circle.className = 'w-5 h-5 rounded-full border-2 border-indigo-600 bg-indigo-600 flex items-center justify-center transition-all duration-150 export-radio-circle shadow-2xs';
                const check = card.querySelector('.export-check-svg');
                if (check) check.classList.remove('hidden');
            }
        });
        updateExportUI();
    }

    function deselectAllExportTools() {
        selectedExportToolIds.clear();
        document.querySelectorAll('.tool-card').forEach(card => {
            card.classList.remove('ring-2', 'ring-indigo-500', 'border-indigo-400', 'bg-indigo-50/20');
            const circle = card.querySelector('.export-radio-circle');
            if (circle) circle.className = 'w-5 h-5 rounded-full border-2 border-slate-300 bg-white flex items-center justify-center transition-all duration-150 export-radio-circle shadow-2xs group-hover:border-indigo-400';
            const check = card.querySelector('.export-check-svg');
            if (check) check.classList.add('hidden');
        });
        updateExportUI();
    }

    function updateExportUI() {
        const count = selectedExportToolIds.size;
        const countBadge = document.getElementById('exportSelectionCountBadge');
        const submitCount = document.getElementById('exportSubmitCount');
        const submitBtn = document.getElementById('submitExportPackageBtn') || document.getElementById('exportSubmitBtn');

        if (countBadge) countBadge.textContent = `${count} selected`;
        if (submitCount) submitCount.textContent = count;
        if (submitBtn) {
            submitBtn.disabled = (count === 0);
            submitBtn.textContent = count > 0 ? `Export (${count})` : 'Export';
        }
    }

    function submitExportPackage() {
        if (selectedExportToolIds.size === 0) return;

        const submitBtn = document.getElementById('submitExportPackageBtn') || document.getElementById('exportSubmitBtn');
        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.textContent = 'Exporting...';
        }

        const form = document.createElement('form');
        form.method = 'POST';
        form.action = cfg.urls.customToolsExport;

        const csrfInput = document.createElement('input');
        csrfInput.type = 'hidden';
        csrfInput.name = 'csrf_token';
        csrfInput.value = toolsCsrfToken;
        form.appendChild(csrfInput);

        selectedExportToolIds.forEach(id => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'tool_ids[]';
            input.value = id;
            form.appendChild(input);
        });

        document.body.appendChild(form);
        form.submit();
        setTimeout(() => {
            document.body.removeChild(form);
            exitExportMode();
        }, 300);
    }

    // =========================================================
    // TOOLS ZIP IMPORT MODAL & STAGING LOGIC
    // =========================================================
    let importStagingToken = null;
    let importDiscoveredTools = [];
    let selectedImportSlugs = new Set();

    function openToolsImportModal() {
        const modal = document.getElementById('toolsImportModal');
        if (!modal) return;
        modal.classList.remove('hidden');
        document.body.style.overflow = 'hidden';
        resetImportModalState();
    }

    function closeToolsImportModal() {
        const modal = document.getElementById('toolsImportModal');
        if (!modal) return;
        modal.classList.add('hidden');
        document.body.style.overflow = '';
        resetImportModalState();
    }

    function resetImportModalState() {
        importStagingToken = null;
        importDiscoveredTools = [];
        selectedImportSlugs.clear();

        const stageUpload = document.getElementById('importStageUpload');
        const dropzone = document.getElementById('importDropzone');
        const loadingState = document.getElementById('importLoadingState');
        const errorAlert = document.getElementById('importErrorAlert');
        const stagePreview = document.getElementById('importStagePreview');
        const resetBtn = document.getElementById('importResetBtn');
        const commitBtn = document.getElementById('importCommitBtn');
        const fileInput = document.getElementById('importZipInput');

        if (stageUpload) stageUpload.classList.remove('hidden');
        if (dropzone) dropzone.classList.remove('hidden');
        if (loadingState) loadingState.classList.add('hidden');
        if (errorAlert) errorAlert.classList.add('hidden');
        if (stagePreview) stagePreview.classList.add('hidden');
        if (resetBtn) resetBtn.classList.add('hidden');
        if (commitBtn) {
            commitBtn.classList.add('hidden');
            commitBtn.disabled = true;
        }
        if (fileInput) fileInput.value = '';
    }

    function handleImportDragOver(e) {
        e.preventDefault();
        e.stopPropagation();
        const dropzone = document.getElementById('importDropzone');
        if (dropzone) {
            dropzone.classList.add('border-indigo-500', 'bg-indigo-50/40');
        }
    }

    function handleImportDragLeave(e) {
        e.preventDefault();
        e.stopPropagation();
        const dropzone = document.getElementById('importDropzone');
        if (dropzone) {
            dropzone.classList.remove('border-indigo-500', 'bg-indigo-50/40');
        }
    }

    function handleImportDrop(e) {
        e.preventDefault();
        e.stopPropagation();
        const dropzone = document.getElementById('importDropzone');
        if (dropzone) {
            dropzone.classList.remove('border-indigo-500', 'bg-indigo-50/40');
        }

        const files = e.dataTransfer ? e.dataTransfer.files : null;
        if (files && files.length > 0) {
            inspectToolsZipFile(files[0]);
        }
    }

    function handleImportFileSelect(input) {
        if (input.files && input.files.length > 0) {
            inspectToolsZipFile(input.files[0]);
        }
    }

    async function inspectToolsZipFile(file) {
        if (!file.name.toLowerCase().endsWith('.zip')) {
            showImportError('Please select a valid .zip archive file.');
            return;
        }

        if (file.size > 10 * 1024 * 1024) {
            showImportError('Package file exceeds the 10MB upload limit.');
            return;
        }

        const dropzone = document.getElementById('importDropzone');
        const loadingState = document.getElementById('importLoadingState');
        const errorAlert = document.getElementById('importErrorAlert');

        if (dropzone) dropzone.classList.add('hidden');
        if (errorAlert) errorAlert.classList.add('hidden');
        if (loadingState) loadingState.classList.remove('hidden');

        const formData = new FormData();
        formData.append('tools_zip', file);
        formData.append('csrf_token', toolsCsrfToken);

        try {
            const response = await fetch(cfg.urls.customToolsImportInspect, {
                method: 'POST',
                body: formData,
                credentials: 'same-origin'
            });

            const data = await response.json();
            if (!response.ok || !data.ok) {
                throw new Error(data.error || 'Failed to inspect package file.');
            }

            importStagingToken = data.import_token;
            importDiscoveredTools = data.tools || [];
            selectedImportSlugs = new Set(importDiscoveredTools.map(t => t.tool_slug));

            renderImportPreview(importDiscoveredTools, data.summary || {});
        } catch (err) {
            if (loadingState) loadingState.classList.add('hidden');
            if (dropzone) dropzone.classList.remove('hidden');
            showImportError(err.message || 'Inspection failed.');
        }
    }

    function showImportError(msg) {
        const errorAlert = document.getElementById('importErrorAlert');
        const errorMsg = document.getElementById('importErrorMessage');
        if (errorMsg) errorMsg.textContent = msg;
        if (errorAlert) errorAlert.classList.remove('hidden');
    }

    function renderImportPreview(tools, summary) {
        const stageUpload = document.getElementById('importStageUpload');
        const stagePreview = document.getElementById('importStagePreview');
        const resetBtn = document.getElementById('importResetBtn');
        const commitBtn = document.getElementById('importCommitBtn');
        const summaryBadge = document.getElementById('importSummaryBadge');
        const toolsList = document.getElementById('importToolsList');

        if (stageUpload) stageUpload.classList.add('hidden');
        if (stagePreview) stagePreview.classList.remove('hidden');
        if (resetBtn) resetBtn.classList.remove('hidden');
        if (commitBtn) commitBtn.classList.remove('hidden');

        const total = summary.total || tools.length;
        const newCount = summary.new || 0;
        const updates = summary.updates || 0;

        if (summaryBadge) {
            summaryBadge.innerHTML = `<span class="font-mono">${total}</span> tool(s) found (<span class="text-emerald-600 font-bold">${newCount} new</span>, <span class="text-amber-600 font-bold">${updates} update${updates === 1 ? '' : 's'}</span>)`;
        }

        if (toolsList) {
            toolsList.innerHTML = tools.map(t => {
                const isSelected = selectedImportSlugs.has(t.tool_slug);
                const isExisting = !!t.exists;
                const statusBadge = isExisting
                    ? `<span class="px-1.5 py-0.5 rounded text-[10px] font-semibold bg-amber-50 text-amber-700 border border-amber-200 shrink-0">⚠️ Overwrites Existing</span>`
                    : `<span class="px-1.5 py-0.5 rounded text-[10px] font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200 shrink-0">✨ New Tool</span>`;

                const cat = t.category || 'rest_api';
                const method = cat === 'rest_api' ? (t.execution_config?.method || 'GET') : (cat === 'webhook' ? 'POST' : (cat === 'shared_env_api' ? 'PROD' : 'BUILTIN'));
                const badgeClass = cat === 'rest_api' ? 'bg-sky-50 text-sky-700 border border-sky-200' : (cat === 'shared_env_api' ? 'bg-purple-50 text-purple-700 border border-purple-200' : (cat === 'webhook' ? 'bg-amber-50 text-amber-700 border border-amber-200' : 'bg-slate-100 text-slate-700 border border-slate-200'));
                const paramsCount = Object.keys(t.parameters_schema?.properties || {}).length;

                return `
                    <div class="import-tool-row p-3 rounded-xl border transition-all cursor-pointer flex items-start gap-3 select-none ${isSelected ? 'border-indigo-400 bg-indigo-50/30' : 'border-slate-200 bg-white hover:border-slate-300'}" data-slug="${escapeHtml(t.tool_slug)}" onclick="toggleImportItem(${escapeHtml(JSON.stringify(String(t.tool_slug || '')))})">
                        <div class="pt-0.5 shrink-0">
                            <div class="import-radio-circle w-5 h-5 rounded-full border-2 flex items-center justify-center transition-all ${isSelected ? 'border-indigo-600 bg-indigo-600 shadow-2xs' : 'border-slate-300 bg-white'}">
                                <svg class="w-3 h-3 text-white import-check-svg ${isSelected ? '' : 'hidden'}" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7"/></svg>
                            </div>
                        </div>
                        <div class="flex-1 min-w-0">
                            <div class="flex items-center justify-between gap-2 mb-1">
                                <div class="flex items-center gap-1.5 min-w-0">
                                    <span class="px-1.5 py-0.2 rounded text-[9px] font-mono font-bold uppercase shrink-0 ${badgeClass}">${escapeHtml(method)}</span>
                                    <h4 class="text-xs font-bold text-slate-900 truncate">${escapeHtml(t.display_name)}</h4>
                                    <span class="text-[10px] font-mono text-slate-400 truncate">(${escapeHtml(t.tool_slug)})</span>
                                </div>
                                ${statusBadge}
                            </div>
                            <p class="text-[11px] text-slate-500 line-clamp-1 mb-1.5">${escapeHtml(t.description || 'No description provided.')}</p>
                            <div class="flex items-center gap-2 text-[10px] text-slate-400 font-mono">
                                <span>${paramsCount} parameter${paramsCount === 1 ? '' : 's'}</span>
                                <span>•</span>
                                <span>Roles: ${(Array.isArray(t.rbac_roles) ? t.rbac_roles : ['guest', 'customer', 'admin']).map(r => escapeHtml(r)).join(', ')}</span>
                            </div>
                        </div>
                    </div>
                `;
            }).join('');
        }

        updateImportCommitUI();
    }

    function toggleImportItem(slug) {
        if (selectedImportSlugs.has(slug)) {
            selectedImportSlugs.delete(slug);
        } else {
            selectedImportSlugs.add(slug);
        }

        // Update row styling
        const row = document.querySelector(`.import-tool-row[data-slug="${slug}"]`);
        if (row) {
            const isSelected = selectedImportSlugs.has(slug);
            row.className = `import-tool-row p-3 rounded-xl border transition-all cursor-pointer flex items-start gap-3 select-none ${isSelected ? 'border-indigo-400 bg-indigo-50/30' : 'border-slate-200 bg-white hover:border-slate-300'}`;
            const circle = row.querySelector('.import-radio-circle');
            if (circle) circle.className = `import-radio-circle w-5 h-5 rounded-full border-2 flex items-center justify-center transition-all ${isSelected ? 'border-indigo-600 bg-indigo-600 shadow-2xs' : 'border-slate-300 bg-white'}`;
            const check = row.querySelector('.import-check-svg');
            if (check) check.classList.toggle('hidden', !isSelected);
        }

        updateImportCommitUI();
    }

    function selectAllImportTools() {
        importDiscoveredTools.forEach(t => selectedImportSlugs.add(t.tool_slug));
        document.querySelectorAll('.import-tool-row').forEach(row => {
            row.classList.add('border-indigo-400', 'bg-indigo-50/30');
            row.classList.remove('border-slate-200', 'bg-white');
            const circle = row.querySelector('.import-radio-circle');
            if (circle) circle.className = 'import-radio-circle w-5 h-5 rounded-full border-2 border-indigo-600 bg-indigo-600 flex items-center justify-center transition-all shadow-2xs';
            const check = row.querySelector('.import-check-svg');
            if (check) check.classList.remove('hidden');
        });
        updateImportCommitUI();
    }

    function deselectAllImportTools() {
        selectedImportSlugs.clear();
        document.querySelectorAll('.import-tool-row').forEach(row => {
            row.classList.remove('border-indigo-400', 'bg-indigo-50/30');
            row.classList.add('border-slate-200', 'bg-white');
            const circle = row.querySelector('.import-radio-circle');
            if (circle) circle.className = 'import-radio-circle w-5 h-5 rounded-full border-2 border-slate-300 bg-white flex items-center justify-center transition-all';
            const check = row.querySelector('.import-check-svg');
            if (check) check.classList.add('hidden');
        });
        updateImportCommitUI();
    }

    function updateImportCommitUI() {
        const count = selectedImportSlugs.size;
        const commitCount = document.getElementById('importCommitCount');
        const commitBtn = document.getElementById('importCommitBtn');

        if (commitCount) commitCount.textContent = count;
        if (commitBtn) commitBtn.disabled = (count === 0);
    }

    async function commitSelectedImportTools() {
        if (selectedImportSlugs.size === 0 || !importStagingToken) return;

        const commitBtn = document.getElementById('importCommitBtn');
        const originalContent = commitBtn.innerHTML;
        commitBtn.disabled = true;
        commitBtn.innerHTML = `
            <svg class="w-3.5 h-3.5 animate-spin" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path></svg>
            <span>Importing...</span>
        `;

        const overwrite = document.getElementById('importOverwriteCheckbox')?.checked ? 1 : 0;

        try {
            const res = await fetch(cfg.urls.customToolsImportCommit, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': toolsCsrfToken
                },
                body: JSON.stringify({
                    import_token: importStagingToken,
                    selected_slugs: Array.from(selectedImportSlugs),
                    overwrite_existing: overwrite
                }),
                credentials: 'same-origin'
            });

            const data = await res.json();
            if (!res.ok || !data.ok) {
                throw new Error(data.error || 'Failed to commit imported tools.');
            }

            closeToolsImportModal();
            await refreshToolsList();
            showToast(data.message || `Successfully imported ${data.imported_count || 1} tool(s).`, 'success');
        } catch (err) {
            commitBtn.innerHTML = originalContent;
            commitBtn.disabled = false;
            alert(err.message || 'Import error.');
        }
    }

    // Close modals on ESC
    const onToolsKeydown = function(e) {
        if (e.key === 'Escape') {
            if (isExportMode) exitExportMode();
            closeToolsImportModal();
            closeInvocationDetails();
            closeToolTestModal();
            closeCustomToolDrawer();
            closeAiImporterModal();
            closePresetsModal();
        }
    };

    // Toast Notification System (Bottom-Right, non-blocking)
    function showToast(message, type = 'success', duration = 3500) {
        const container = document.getElementById('toastContainer');
        if (!container) {
            if (window.WGCore && typeof window.WGCore.showToast === 'function') {
                window.WGCore.showToast(message, type);
            }
            return;
        }

        const toast = document.createElement('div');
        toast.className = 'pointer-events-auto bg-slate-900/95 text-white backdrop-blur-md rounded-xl p-3.5 shadow-2xl border border-slate-700/80 flex items-start gap-3 transform transition-all duration-200 translate-y-3 opacity-0';

        let iconSvg = '';
        if (type === 'success') {
            iconSvg = `<div class="w-6 h-6 rounded-full bg-emerald-500/20 text-emerald-400 flex items-center justify-center shrink-0 mt-0.5"><svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg></div>`;
        } else if (type === 'error') {
            iconSvg = `<div class="w-6 h-6 rounded-full bg-rose-500/20 text-rose-400 flex items-center justify-center shrink-0 mt-0.5"><svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg></div>`;
        } else if (type === 'warning') {
            iconSvg = `<div class="w-6 h-6 rounded-full bg-amber-500/20 text-amber-400 flex items-center justify-center shrink-0 mt-0.5"><svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg></div>`;
        } else {
            iconSvg = `<div class="w-6 h-6 rounded-full bg-sky-500/20 text-sky-400 flex items-center justify-center shrink-0 mt-0.5"><svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg></div>`;
        }

        toast.innerHTML = `
            ${iconSvg}
            <div class="flex-1 text-xs text-slate-200 leading-snug pt-0.5 font-medium">${escapeHtml(message)}</div>
            <button type="button" class="text-slate-400 hover:text-white transition-colors cursor-pointer shrink-0 ml-1 p-0.5" onclick="this.closest('.pointer-events-auto').remove()">
                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        `;

        container.appendChild(toast);
        requestAnimationFrame(() => {
            toast.classList.remove('translate-y-3', 'opacity-0');
            toast.classList.add('translate-y-0', 'opacity-100');
        });

        setTimeout(() => {
            toast.classList.add('opacity-0', 'translate-y-2');
            setTimeout(() => toast.remove(), 250);
        }, duration);
    }

    // ZIP Package Dropdown Toggle
    function toggleZipDropdown(e) {
        if (e) {
            e.preventDefault();
            e.stopPropagation();
        }
        const menu = document.getElementById('zipDropdownMenu');
        if (menu) menu.classList.toggle('hidden');
    }

    function closeZipDropdown() {
        const menu = document.getElementById('zipDropdownMenu');
        if (menu) menu.classList.add('hidden');
    }

    const onToolsDocClick = function(e) {
        const container = document.getElementById('zipDropdownContainer');
        if (container && !container.contains(e.target)) {
            closeZipDropdown();
        }
    };

    // Unified Card Click Handler (Export mode or Delete mode)
    function handleCardClick(cardEl, event) {
        if (isExportMode) {
            handleCardExportSelect(cardEl, event);
        } else if (isDeleteMode) {
            handleCardDeleteSelect(cardEl, event);
        }
    }

    // Async Tool Activation Toggle
    async function handleToolToggle(toolId, btnEl, event) {
        if (event) {
            event.preventDefault();
            event.stopPropagation();
        }
        if (btnEl.disabled) return;
        btnEl.disabled = true;
        const currentActive = btnEl.dataset.active === '1';
        const newActive = !currentActive;

        // Optimistic UI update
        btnEl.dataset.active = newActive ? '1' : '0';
        btnEl.className = `tool-toggle-btn inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-semibold border transition-colors cursor-pointer ${newActive ? 'bg-emerald-50 text-emerald-700 border-emerald-200 hover:bg-emerald-100' : 'bg-slate-100 text-slate-500 border-slate-200 hover:bg-slate-200'}`;
        const dot = btnEl.querySelector('.rounded-full');
        if (dot) dot.className = `w-1.5 h-1.5 rounded-full ${newActive ? 'bg-emerald-500' : 'bg-slate-400'}`;
        const textSpan = btnEl.querySelector('.toggle-status-text');
        if (textSpan) textSpan.textContent = newActive ? 'Active' : 'Off';

        try {
            const res = await fetch(cfg.urls.customToolToggle, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': toolsCsrfToken,
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: JSON.stringify({ id: toolId, csrf_token: toolsCsrfToken }),
                credentials: 'same-origin'
            });
            const data = await res.json();
            if (!res.ok || !data.ok) {
                throw new Error(data.error || 'Failed to toggle tool.');
            }

            const card = btnEl.closest('.tool-card');
            if (card) {
                const toolData = JSON.parse(card.getAttribute('data-tool') || '{}');
                toolData.is_active = data.is_active ? 1 : 0;
                card.setAttribute('data-tool', JSON.stringify(toolData));
            }

            showToast(data.message || (newActive ? 'Tool activated' : 'Tool deactivated'), 'success');
        } catch (err) {
            btnEl.dataset.active = currentActive ? '1' : '0';
            btnEl.className = `tool-toggle-btn inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-semibold border transition-colors cursor-pointer ${currentActive ? 'bg-emerald-50 text-emerald-700 border-emerald-200 hover:bg-emerald-100' : 'bg-slate-100 text-slate-500 border-slate-200 hover:bg-slate-200'}`;
            if (dot) dot.className = `w-1.5 h-1.5 rounded-full ${currentActive ? 'bg-emerald-500' : 'bg-slate-400'}`;
            if (textSpan) textSpan.textContent = currentActive ? 'Active' : 'Off';
            showToast(err.message || 'Failed to update tool status', 'error');
        } finally {
            btnEl.disabled = false;
        }
    }

    // Single Tool Delete via AJAX (destructive: stays pessimistic)
    async function handleSingleToolDelete(toolId, toolName, btnEl, event) {
        if (event) {
            event.preventDefault();
            event.stopPropagation();
        }

        if (!confirm(`Are you sure you want to delete "${toolName}"?`)) {
            return;
        }

        try {
            const res = await fetch(cfg.urls.customToolDelete, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': toolsCsrfToken,
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: JSON.stringify({ ids: [toolId], csrf_token: toolsCsrfToken }),
                credentials: 'same-origin'
            });
            const data = await res.json();
            if (!res.ok || !data.ok) {
                throw new Error(data.error || 'Failed to delete tool.');
            }

            const card = btnEl.closest('.tool-card');
            if (card) {
                card.style.transition = 'all 0.25s ease-out';
                card.style.opacity = '0';
                card.style.transform = 'scale(0.95)';
                setTimeout(() => {
                    card.remove();
                    updateToolsCount();
                }, 250);
            }

            showToast(data.message || `Tool "${toolName}" removed.`, 'success');
        } catch (err) {
            showToast(err.message || 'Error deleting tool.', 'error');
        }
    }

    // Bulk Delete Selection Mode
    let isDeleteMode = false;
    const selectedDeleteToolIds = new Set();

    function toggleDeleteMode() {
        if (isExportMode) exitExportMode();
        if (!isDeleteMode) {
            enterDeleteMode();
        } else {
            exitDeleteMode();
        }
    }

    function enterDeleteMode() {
        isDeleteMode = true;
        selectedDeleteToolIds.clear();

        const toggleBtn = document.getElementById('bulkDeleteToggleBtn');
        const toggleBtnText = document.getElementById('bulkDeleteToggleBtnText');
        const deleteBar = document.getElementById('deleteSelectionBar');
        const cardsGrid = document.getElementById('toolsCardsGrid');

        if (toggleBtn) {
            toggleBtn.className = 'inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold bg-rose-50 border border-rose-300 text-rose-700 shadow-2xs transition-all cursor-pointer';
        }
        if (toggleBtnText) toggleBtnText.textContent = 'Cancel Delete';
        if (deleteBar) deleteBar.classList.remove('hidden');

        document.querySelectorAll('.delete-indicator-wrap').forEach(el => el.classList.remove('hidden'));
        document.querySelectorAll('.tool-toggle-btn').forEach(el => el.classList.add('hidden'));

        if (cardsGrid) cardsGrid.classList.add('delete-mode-active');
        document.querySelectorAll('.tool-card').forEach(card => {
            card.classList.add('cursor-pointer', 'select-none');
            const footer = card.querySelector('.tool-card-footer');
            if (footer) footer.style.pointerEvents = 'none';
        });

        updateDeleteUI();
    }

    function exitDeleteMode() {
        isDeleteMode = false;
        selectedDeleteToolIds.clear();

        const toggleBtn = document.getElementById('bulkDeleteToggleBtn');
        const toggleBtnText = document.getElementById('bulkDeleteToggleBtnText');
        const deleteBar = document.getElementById('deleteSelectionBar');
        const cardsGrid = document.getElementById('toolsCardsGrid');

        if (toggleBtn) {
            toggleBtn.className = 'inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold bg-white hover:bg-rose-50 text-slate-700 hover:text-rose-700 border border-slate-200 hover:border-rose-200 shadow-2xs transition-all active:scale-[0.98] cursor-pointer';
        }
        if (toggleBtnText) toggleBtnText.textContent = 'Delete';
        if (deleteBar) deleteBar.classList.add('hidden');

        document.querySelectorAll('.delete-indicator-wrap').forEach(el => el.classList.add('hidden'));
        document.querySelectorAll('.tool-toggle-btn').forEach(el => el.classList.remove('hidden'));

        if (cardsGrid) cardsGrid.classList.remove('delete-mode-active');
        document.querySelectorAll('.tool-card').forEach(card => {
            card.classList.remove('cursor-pointer', 'select-none', 'ring-2', 'ring-rose-500', 'border-rose-400', 'bg-rose-50/20');
            const box = card.querySelector('.delete-check-box');
            if (box) box.className = 'w-5 h-5 rounded-md border-2 border-slate-300 bg-white flex items-center justify-center transition-all duration-150 delete-check-box shadow-2xs group-hover:border-rose-400';
            const check = card.querySelector('.delete-check-svg');
            if (check) check.classList.add('hidden');
            const footer = card.querySelector('.tool-card-footer');
            if (footer) footer.style.pointerEvents = '';
        });
    }

    function handleCardDeleteSelect(cardEl, event) {
        if (!isDeleteMode) return;
        if (event) {
            event.preventDefault();
            event.stopPropagation();
        }
        const toolId = parseInt(cardEl.dataset.toolId, 10);
        if (!toolId) return;

        if (selectedDeleteToolIds.has(toolId)) {
            selectedDeleteToolIds.delete(toolId);
        } else {
            selectedDeleteToolIds.add(toolId);
        }

        updateDeleteCardState(cardEl, selectedDeleteToolIds.has(toolId));
        updateDeleteUI();
    }

    function updateDeleteCardState(cardEl, isSelected) {
        const box = cardEl.querySelector('.delete-check-box');
        const checkSvg = cardEl.querySelector('.delete-check-svg');

        if (isSelected) {
            cardEl.classList.add('ring-2', 'ring-rose-500', 'border-rose-400', 'bg-rose-50/20');
            if (box) {
                box.className = 'w-5 h-5 rounded-md border-2 border-rose-600 bg-rose-600 flex items-center justify-center transition-all duration-150 delete-check-box shadow-2xs';
            }
            if (checkSvg) checkSvg.classList.remove('hidden');
        } else {
            cardEl.classList.remove('ring-2', 'ring-rose-500', 'border-rose-400', 'bg-rose-50/20');
            if (box) {
                box.className = 'w-5 h-5 rounded-md border-2 border-slate-300 bg-white flex items-center justify-center transition-all duration-150 delete-check-box shadow-2xs group-hover:border-rose-400';
            }
            if (checkSvg) checkSvg.classList.add('hidden');
        }
    }

    function selectAllDeleteTools() {
        document.querySelectorAll('.tool-card').forEach(card => {
            if (!card.classList.contains('hidden')) {
                const toolId = parseInt(card.dataset.toolId, 10);
                if (toolId) {
                    selectedDeleteToolIds.add(toolId);
                    updateDeleteCardState(card, true);
                }
            }
        });
        updateDeleteUI();
    }

    function deselectAllDeleteTools() {
        selectedDeleteToolIds.clear();
        document.querySelectorAll('.tool-card').forEach(card => {
            updateDeleteCardState(card, false);
        });
        updateDeleteUI();
    }

    function updateDeleteUI() {
        const count = selectedDeleteToolIds.size;
        const badge = document.getElementById('deleteSelectionCountBadge');
        const submitBtn = document.getElementById('submitBulkDeleteBtn');
        if (badge) badge.textContent = `${count} selected`;
        if (submitBtn) {
            submitBtn.disabled = count === 0;
            submitBtn.textContent = count > 0 ? `Delete (${count})` : 'Delete Selected';
        }
    }

    async function submitBulkDelete() {
        const ids = Array.from(selectedDeleteToolIds);
        if (ids.length === 0) {
            showToast('Please select at least one tool to delete.', 'warning');
            return;
        }

        if (!confirm(`Are you sure you want to delete ${ids.length} selected tool(s)? This action cannot be undone.`)) {
            return;
        }

        const submitBtn = document.getElementById('submitBulkDeleteBtn');
        const originalText = submitBtn.textContent;
        submitBtn.disabled = true;
        submitBtn.textContent = 'Deleting...';

        try {
            const res = await fetch(cfg.urls.customToolDelete, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': toolsCsrfToken,
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: JSON.stringify({ ids: ids, csrf_token: toolsCsrfToken }),
                credentials: 'same-origin'
            });
            const data = await res.json();
            if (!res.ok || !data.ok) {
                throw new Error(data.error || 'Failed to delete tools.');
            }

            ids.forEach(id => {
                const card = document.querySelector(`.tool-card[data-tool-id="${id}"]`);
                if (card) {
                    card.style.transition = 'all 0.25s ease-out';
                    card.style.opacity = '0';
                    card.style.transform = 'scale(0.95)';
                    setTimeout(() => card.remove(), 250);
                }
            });

            setTimeout(() => {
                exitDeleteMode();
                updateToolsCount();
                showToast(data.message || `Successfully deleted ${ids.length} tool(s).`, 'success');
            }, 300);

        } catch (err) {
            showToast(err.message || 'Error deleting tools.', 'error');
            submitBtn.disabled = false;
            submitBtn.textContent = originalText;
        }
    }

    // Save Admin Phones via AJAX
    async function handleAdminPhonesSubmit(e) {
        e.preventDefault();
        const form = e.target;
        const saveBtn = form.querySelector('button[type="submit"]');
        const originalText = saveBtn.textContent;
        saveBtn.disabled = true;
        saveBtn.textContent = 'Saving...';

        try {
            syncRestAuthHidden();
            const formData = new FormData(form);
            const res = await fetch(form.action, {
                method: 'POST',
                body: formData,
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json'
                },
                credentials: 'same-origin'
            });
            const data = await res.json();
            if (!res.ok || !data.ok) {
                throw new Error(data.error || 'Failed to save admin phone numbers.');
            }
            showToast(data.message || 'Admin phone numbers saved successfully.', 'success');
        } catch (err) {
            showToast(err.message || 'Error saving admin phones.', 'error');
        } finally {
            saveBtn.disabled = false;
            saveBtn.textContent = originalText;
        }
    }

    // Custom Tool Form Submission via AJAX
    async function handleCustomToolSubmit(e) {
        e.preventDefault();
        const form = e.target;
        const saveBtn = form.querySelector('button[type="submit"]');
        const originalBtnContent = saveBtn.innerHTML;

        const headersJsonInput = document.getElementById('modalHeadersJson');
        if (headersJsonInput && headersJsonInput.value.trim()) {
            try {
                JSON.parse(headersJsonInput.value.trim());
            } catch (err) {
                showToast('Invalid JSON in Custom Headers field', 'error');
                headersJsonInput.focus();
                return;
            }
        }

        saveBtn.disabled = true;
        saveBtn.innerHTML = `<svg class="animate-spin -ml-1 mr-2 h-4 w-4 text-white inline" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"></path></svg> <span>Saving...</span>`;

        try {
            syncRestAuthHidden();
            const formData = new FormData(form);
            const res = await fetch(cfg.urls.customToolSave, {
                method: 'POST',
                body: formData,
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json'
                },
                credentials: 'same-origin'
            });

            const data = await res.json();
            if (!res.ok || !data.ok) {
                throw new Error(data.error || 'Failed to save custom tool.');
            }

            closeCustomToolDrawer();

            if (data.tool) {
                upsertToolCardInDom(data.tool);
            } else {
                await refreshToolsList();
            }

            showToast(data.message || 'Custom Tool saved successfully!', 'success');
        } catch (err) {
            showToast(err.message || 'Error saving tool.', 'error');
        } finally {
            saveBtn.disabled = false;
            saveBtn.innerHTML = originalBtnContent;
        }
    }

    // Render Tool Card HTML
    function renderToolCardHtml(tool) {
        const cat = tool.category || 'rest_api';
        const paramsCount = Object.keys(tool.parameters_schema?.properties || {}).length;
        let method = 'GET';
        let targetUrl = '';
        const exec = tool.execution_config || {};
        if (cat === 'rest_api') {
            method = exec.method || 'GET';
            targetUrl = exec.url || '';
        } else if (cat === 'webhook') {
            method = 'POST';
            targetUrl = exec.target_url || '';
        } else if (cat === 'shared_env_api') {
            method = 'PROD';
            targetUrl = exec.base_url || '';
        } else {
            method = 'BUILTIN';
            targetUrl = exec.handler || tool.tool_slug;
        }

        const isActive = !!tool.is_active;
        const catBadgeClass = cat === 'rest_api'
            ? 'bg-sky-50 text-sky-700 border border-sky-200/80'
            : (cat === 'shared_env_api'
                ? 'bg-purple-50 text-purple-700 border border-purple-200/80'
                : (cat === 'webhook'
                    ? 'bg-amber-50 text-amber-700 border border-amber-200/80'
                    : 'bg-slate-100 text-slate-700 border border-slate-200'));

        const jsonStr = escapeHtml(JSON.stringify(tool));

        return `
        <div class="tool-card bg-white rounded-xl border border-slate-200/90 hover:border-slate-300 p-3.5 shadow-2xs hover:shadow-card transition-all flex flex-col justify-between group relative" data-tool-id="${Number(tool.id) || 0}" data-tool-slug="${escapeHtml(tool.tool_slug)}" data-category="${escapeHtml(cat)}" data-tool="${jsonStr}" onclick="handleCardClick(this, event)">
            <div>
                <div class="flex items-start justify-between gap-2 mb-2">
                    <div class="flex items-center gap-1.5 min-w-0 flex-1">
                        <span class="px-1.5 py-0.5 rounded text-[10px] font-mono font-bold uppercase shrink-0 ${catBadgeClass}">
                            ${escapeHtml(method)}
                        </span>
                        <h3 class="text-xs font-bold text-slate-900 group-hover:text-indigo-600 transition-colors truncate" title="${escapeHtml(tool.display_name)}">
                            ${escapeHtml(tool.display_name)}
                        </h3>
                    </div>

                    <div class="flex items-center gap-1 shrink-0">
                        <button type="button" onclick="handleToolToggle(${Number(tool.id) || 0}, this, event)" class="tool-toggle-btn inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-semibold border transition-colors cursor-pointer ${isActive ? 'bg-emerald-50 text-emerald-700 border-emerald-200 hover:bg-emerald-100' : 'bg-slate-100 text-slate-500 border-slate-200 hover:bg-slate-200'}" data-active="${isActive ? '1' : '0'}" title="${isActive ? 'Disable tool' : 'Enable tool'}">
                            <span class="w-1.5 h-1.5 rounded-full ${isActive ? 'bg-emerald-500' : 'bg-slate-400'}"></span>
                            <span class="toggle-status-text">${isActive ? 'Active' : 'Off'}</span>
                        </button>

                        <div class="export-indicator-wrap hidden" title="Select tool for export">
                            <div class="w-5 h-5 rounded-full border-2 border-slate-300 bg-white flex items-center justify-center transition-all duration-150 export-radio-circle shadow-2xs group-hover:border-indigo-400">
                                <svg class="w-3 h-3 text-white hidden export-check-svg" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7"/></svg>
                            </div>
                        </div>

                        <div class="delete-indicator-wrap hidden" title="Select tool for deletion">
                            <div class="w-5 h-5 rounded-md border-2 border-slate-300 bg-white flex items-center justify-center transition-all duration-150 delete-check-box shadow-2xs group-hover:border-rose-400">
                                <svg class="w-3.5 h-3.5 text-white hidden delete-check-svg" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7"/></svg>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="flex items-center gap-1.5 mb-2 font-mono text-[10px] text-slate-500 bg-slate-50/80 px-2 py-1 rounded border border-slate-200/60 truncate">
                    <span class="text-slate-800 font-semibold shrink-0">${escapeHtml(tool.tool_slug)}</span>
                    <span class="text-slate-300">|</span>
                    <span class="truncate text-slate-600" title="${escapeHtml(targetUrl)}">${escapeHtml(targetUrl)}</span>
                </div>

                <p class="text-[11px] text-slate-500 line-clamp-2 leading-relaxed mb-3 min-h-[2rem]">
                    ${escapeHtml(tool.description || '')}
                </p>

                <div class="flex items-center justify-between text-[10px] pb-2 text-slate-400">
                    <span class="font-mono text-slate-600 bg-slate-100/80 px-1.5 py-0.5 rounded">
                        ${paramsCount} param${paramsCount === 1 ? '' : 's'}
                    </span>
                    <div class="flex items-center gap-1">
                        ${(tool.rbac_roles || ['guest', 'customer', 'admin']).map(r => `
                            <span class="px-1 py-0.2 rounded text-[9px] font-mono uppercase ${r === 'admin' ? 'bg-purple-50 text-purple-700' : (r === 'customer' ? 'bg-blue-50 text-blue-700' : 'bg-slate-100 text-slate-600')}">
                                ${escapeHtml(r)}
                            </span>
                        `).join('')}
                    </div>
                </div>
            </div>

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
                    <button type="button" onclick="handleSingleToolDelete(${Number(tool.id) || 0}, ${escapeHtml(JSON.stringify(String(tool.display_name || '')))}, this, event)" class="w-6 h-6 inline-flex items-center justify-center text-slate-400 hover:text-rose-600 hover:bg-rose-50 rounded-md transition-colors cursor-pointer" title="Delete tool">
                        <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                    </button>
                </div>
            </div>
        </div>`;
    }

    // Upsert Tool Card in DOM without page reload
    function upsertToolCardInDom(tool) {
        const grid = document.getElementById('toolsCardsGrid');
        const emptyState = document.getElementById('toolsEmptyState');
        if (emptyState) emptyState.classList.add('hidden');
        if (grid) grid.classList.remove('hidden');

        const existingCard = document.querySelector(`.tool-card[data-tool-id="${tool.id}"]`);
        const tempContainer = document.createElement('div');
        tempContainer.innerHTML = renderToolCardHtml(tool).trim();
        const newCard = tempContainer.firstElementChild;

        if (existingCard) {
            existingCard.replaceWith(newCard);
        } else if (grid) {
            grid.prepend(newCard);
        }

        updateToolsCount();
    }

    // Refresh Tools List from API without page reload
    async function refreshToolsList() {
        try {
            const res = await fetch(cfg.urls.customToolsList, {
                headers: { 'Accept': 'application/json' },
                credentials: 'same-origin'
            });
            const data = await res.json();
            if (data.ok && Array.isArray(data.tools)) {
                const grid = document.getElementById('toolsCardsGrid');
                const emptyState = document.getElementById('toolsEmptyState');
                if (data.tools.length === 0) {
                    if (grid) {
                        grid.innerHTML = '';
                        grid.classList.add('hidden');
                    }
                    if (emptyState) emptyState.classList.remove('hidden');
                } else {
                    if (emptyState) emptyState.classList.add('hidden');
                    if (grid) {
                        grid.classList.remove('hidden');
                        grid.innerHTML = data.tools.map(renderToolCardHtml).join('');
                    }
                }
                updateToolsCount(data.tools.length);
            }
        } catch (_) {}
    }

    // Update Tools Tab and Badge Counts
    function updateToolsCount(customCount = null) {
        const cards = document.querySelectorAll('.tool-card');
        const count = customCount !== null ? customCount : cards.length;
        const tabBtn = document.getElementById('mainTabToolsBtn');
        if (tabBtn) {
            tabBtn.textContent = `Custom Tools (${count})`;
        }
        const emptyState = document.getElementById('toolsEmptyState');
        const grid = document.getElementById('toolsCardsGrid');
        if (count === 0) {
            if (emptyState) emptyState.classList.remove('hidden');
            if (grid) grid.classList.add('hidden');
        } else {
            if (emptyState) emptyState.classList.add('hidden');
            if (grid) grid.classList.remove('hidden');
        }
    }
    function setSystemSwitchState(btnEl, enabled) {
        if (!btnEl) return;
        btnEl.dataset.enabled = enabled ? '1' : '0';
        btnEl.setAttribute('aria-checked', enabled ? 'true' : 'false');
        btnEl.classList.toggle('bg-emerald-600', enabled);
        btnEl.classList.toggle('bg-slate-300', !enabled);
        const knob = btnEl.querySelector('span');
        if (knob) {
            knob.classList.toggle('translate-x-4', enabled);
            knob.classList.toggle('translate-x-0', !enabled);
        }
    }

    async function handleSystemToolToggle(toolSlug, btnEl) {
        if (!btnEl || btnEl.dataset.busy === '1') return;
        const wasEnabled = btnEl.dataset.enabled === '1';
        const nextEnabled = !wasEnabled;

        btnEl.dataset.busy = '1';
        setSystemSwitchState(btnEl, nextEnabled);

        try {
            const res = await fetch(cfg.urls.systemToolToggle, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': toolsCsrfToken,
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: JSON.stringify({
                    tool_slug: toolSlug,
                    enabled: nextEnabled,
                    csrf_token: toolsCsrfToken
                }),
                credentials: 'same-origin'
            });
            const data = await res.json();
            if (!res.ok || !data.ok) {
                throw new Error(data.error || 'Failed to update system tool setting.');
            }
            setSystemSwitchState(btnEl, Boolean(data.enabled));
            showToast(`${toolSlug} ${data.enabled ? 'enabled' : 'disabled'}.`, 'success');
        } catch (err) {
            setSystemSwitchState(btnEl, wasEnabled);
            showToast(err.message || 'Failed to update system tool setting.', 'error');
        } finally {
            btnEl.dataset.busy = '0';
        }
    }

    window.ToolsPage = {
        switchMainTab,
        filterTools,
        handleSearchTools,
        applyToolFilters,
        autoGenerateSlug,
        handleCategorySelection,
        setCategoryUiValue,
        toggleAdvancedToolSettings,
        handleAuthTypeChange,
        syncRestAuthHidden,
        populateAuthUiFromHeader,
        toggleAuthTokenVisibility,
        aiWriteToolDescription,
        aiGenerateToolParams,
        openCustomToolDrawer,
        closeCustomToolDrawer,
        addParameterCard,
        escapeHtml,
        handleToolEdit,
        handleToolTest,
        closeToolTestModal,
        executeMockToolTest,
        openInvocationDetails,
        closeInvocationDetails,
        changeInvocationsPage,
        copyPreContent,
        loadPresetToDrawer,
        openPresetsModal,
        closePresetsModal,
        openAiImporterModal,
        closeAiImporterModal,
        openImporterKeySelectorModal,
        closeImporterKeySelectorModal,
        renderImporterKeyList,
        onTempKeySelect,
        handleKeyCardClick,
        applyImporterKeySelection,
        switchImporterTab,
        fillSharedExample,
        fillCurlExample,
        fillPromptExample,
        generateToolFromAI,
        renderGeneratedPreview,
        testGeneratedTool,
        applyGeneratedToolToBuilder,
        saveGeneratedToolDirectly,
        toggleExportMode,
        enterExportMode,
        exitExportMode,
        handleCardExportSelect,
        selectAllExportTools,
        deselectAllExportTools,
        updateExportUI,
        submitExportPackage,
        openToolsImportModal,
        closeToolsImportModal,
        resetImportModalState,
        handleImportDragOver,
        handleImportDragLeave,
        handleImportDrop,
        handleImportFileSelect,
        inspectToolsZipFile,
        showImportError,
        renderImportPreview,
        toggleImportItem,
        selectAllImportTools,
        deselectAllImportTools,
        updateImportCommitUI,
        commitSelectedImportTools,
        showToast,
        toggleZipDropdown,
        closeZipDropdown,
        handleCardClick,
        handleToolToggle,
        handleSystemToolToggle,
        handleSingleToolDelete,
        toggleDeleteMode,
        enterDeleteMode,
        exitDeleteMode,
        handleCardDeleteSelect,
        updateDeleteCardState,
        selectAllDeleteTools,
        deselectAllDeleteTools,
        updateDeleteUI,
        submitBulkDelete,
        handleAdminPhonesSubmit,
        handleCustomToolSubmit,
        renderToolCardHtml,
        upsertToolCardInDom,
        refreshToolsList,
        updateToolsCount
    };
    function teardownToolsPage() {
        document.removeEventListener('keydown', onToolsKeydown);
        document.removeEventListener('click', onToolsDocClick);
        if (isExportMode) {
            try { exitExportMode(); } catch (_) { isExportMode = false; }
        }
        if (isDeleteMode) {
            try { exitDeleteMode(); } catch (_) { isDeleteMode = false; }
        }
        if (document.body) {
            document.body.style.overflow = '';
        }
    }

    function initToolsPage() {
        teardownToolsPage();
        syncToolsConfig();
        currentFilterCategory = 'all';
        currentSearchQuery = '';
        selectedAiKeyId = 'auto';
        selectedAiKeyLabel = 'Auto Cascade';
        tempSelectedAiKeyId = 'auto';
        currentGeneratedTool = null;
        if (!document.getElementById('viewToolsSection')) return;
        bindToolsSlugInput();
        restoreToolsTab();
        document.addEventListener('keydown', onToolsKeydown);
        document.addEventListener('click', onToolsDocClick);
        if (window.WGNavShell && typeof window.WGNavShell.registerCleanup === 'function') {
            window.WGNavShell.registerCleanup(teardownToolsPage);
        }
    }

    Object.assign(window, window.ToolsPage);
    window.ToolsPage.init = initToolsPage;
    window.ToolsPage.teardown = teardownToolsPage;

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initToolsPage);
    } else {
        initToolsPage();
    }
})(window, document);
