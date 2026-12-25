/**
 * AI Provider Keys & SMTP Relay Controller
 * Uses shared window.WGCore utilities for CSRF headers, clipboard copy, and fetches.
 */
(function (window, document) {
    'use strict';

    let cfg = window.AiCredentialsConfig || {};
    let urls = cfg.urls || {};
    let defaultBackendModels = cfg.defaultModels || {
        gemini: 'gemini-3.5-flash',
        groq: 'openai/gpt-oss-120b',
        custom: 'gpt-4o'
    };

    function syncAiCredentialsConfig() {
        cfg = window.AiCredentialsConfig || {};
        urls = cfg.urls || {};
        defaultBackendModels = cfg.defaultModels || {
            gemini: 'gemini-3.5-flash',
            groq: 'openai/gpt-oss-120b',
            custom: 'gpt-4o'
        };
    }

    async function postJson(url, payload) {
        if (window.WGCore && typeof window.WGCore.apiFetch === 'function') {
            return window.WGCore.apiFetch(url, {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify(payload)
            });
        }
        const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
        const res = await fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrf,
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: JSON.stringify(payload)
        });
        const data = await res.json().catch(() => ({}));
        return { res, data };
    }

    function setModalResult(resultBox, variant, text) {
        resultBox.classList.remove('hidden');
        const styles = {
            pending: 'p-2.5 rounded-lg text-[11px] font-mono leading-relaxed bg-slate-100 text-slate-700',
            success: 'p-2.5 rounded-lg text-[11px] font-mono leading-relaxed bg-emerald-50 border border-emerald-200 text-emerald-800',
            error: 'p-2.5 rounded-lg text-[11px] font-mono leading-relaxed bg-rose-50 border border-rose-200 text-rose-800'
        };
        resultBox.className = styles[variant] || styles.pending;
        resultBox.innerText = text;
    }

    let currentMainTab = 'ai';

    function notify(message, type = 'info') {
        if (typeof window.showToast === 'function') {
            window.showToast(message, type);
            return;
        }
        if (window.WGCore && typeof window.WGCore.showToast === 'function') {
            window.WGCore.showToast(message, type);
        }
    }

    function openConfirmModal(message) {
        return new Promise((resolve) => {
            const modal = document.getElementById('credConfirmModal');
            const msgEl = document.getElementById('credConfirmMessage');
            const okBtn = document.getElementById('credConfirmOk');
            const cancelBtn = document.getElementById('credConfirmCancel');
            if (!modal || !msgEl || !okBtn || !cancelBtn) {
                resolve(true);
                return;
            }
            msgEl.textContent = message;
            modal.classList.remove('hidden');

            const cleanup = (result) => {
                modal.classList.add('hidden');
                okBtn.removeEventListener('click', onOk);
                cancelBtn.removeEventListener('click', onCancel);
                modal.removeEventListener('click', onBackdrop);
                resolve(result);
            };
            const onOk = () => cleanup(true);
            const onCancel = () => cleanup(false);
            const onBackdrop = (ev) => {
                if (ev.target === modal) cleanup(false);
            };
            okBtn.addEventListener('click', onOk);
            cancelBtn.addEventListener('click', onCancel);
            modal.addEventListener('click', onBackdrop);
        });
    }

    function bindAllDragReorders() {
        initDragReorder({
            tbodyId: 'aiKeysTableBody',
            rowSelector: '.ai-key-row',
            idAttr: 'keyId',
            priorityCellSelector: '.ai-key-priority-cell',
            reorderUrl: urls.reorderAiKeys,
            successMessage: 'AI key priorities updated.'
        });
        initDragReorder({
            tbodyId: 'smtpTableBody',
            rowSelector: '.smtp-row',
            idAttr: 'smtpId',
            priorityCellSelector: '.smtp-priority-cell',
            reorderUrl: urls.reorderSmtp,
            successMessage: 'Email connector priorities updated.'
        });
    }

    async function refreshPanelsInPlace(toastMessage, toastType = 'success') {
        try {
            const res = await fetch(window.location.href, {
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin'
            });
            if (!res.ok) throw new Error(`HTTP ${res.status}`);
            const html = await res.text();
            const doc = new DOMParser().parseFromString(html, 'text/html');

            ['panel-ai', 'panel-smtp'].forEach((panelId) => {
                const currentEl = document.getElementById(panelId);
                const nextEl = doc.getElementById(panelId);
                if (currentEl && nextEl) {
                    currentEl.innerHTML = nextEl.innerHTML;
                    currentEl.classList.remove('wg-panel-enter');
                    void currentEl.offsetWidth;
                    currentEl.classList.add('wg-panel-enter');
                }
            });

            ['aiTabCount', 'smtpTabCount'].forEach((badgeId) => {
                const curBadge = document.getElementById(badgeId);
                const nextBadge = doc.getElementById(badgeId);
                if (curBadge && nextBadge) {
                    curBadge.textContent = nextBadge.textContent;
                }
            });

            window.switchMainTab(currentMainTab, { skipAnimation: true });
            bindAllDragReorders();
            if (window.lucide && typeof window.lucide.createIcons === 'function') {
                window.lucide.createIcons();
            }
        } catch (err) {
            console.warn('[AiCredentials] In-place refresh fallback:', err);
        }
        if (toastMessage) {
            notify(toastMessage, toastType);
        }
    }

    async function saveRecord({ btnId, resetLabel, url, payload, fallbackError }) {
        const btn = document.getElementById(btnId);
        if (btn) {
            btn.disabled = true;
            btn.innerText = 'Saving...';
        }
        try {
            const { data } = await postJson(url, payload);
            if (data.ok) {
                if (typeof window.closeAiKeyModal === 'function') window.closeAiKeyModal();
                if (typeof window.closeSmtpModal === 'function') window.closeSmtpModal();
                await refreshPanelsInPlace(data.message || 'Saved successfully.', 'success');
            } else {
                notify(data.error || fallbackError, 'error');
            }
        } catch (err) {
            notify('Network error: ' + err.message, 'error');
        } finally {
            if (btn) {
                btn.disabled = false;
                btn.innerText = resetLabel;
            }
        }
    }

    const toggleInFlight = new Set();
    async function toggleRecordActive(url, id, newActive) {
        const flightKey = url + ':' + id;
        if (toggleInFlight.has(flightKey)) return;
        toggleInFlight.add(flightKey);
        // Optimistic: reflect the new state in the row immediately;
        // refreshPanelsInPlace reconciles, failure rolls back via refresh.
        const rows = document.querySelectorAll('[data-key-id="' + id + '"], [data-smtp-id="' + id + '"]');
        rows.forEach((row) => row.classList.toggle('opacity-60', !newActive));
        try {
            const { data } = await postJson(url, { id, is_active: newActive });
            if (data.ok) {
                await refreshPanelsInPlace(data.message || 'Status updated.', 'success');
            } else {
                rows.forEach((row) => row.classList.toggle('opacity-60', !!newActive));
                notify(data.error || 'Failed to toggle status', 'error');
            }
        } catch (err) {
            rows.forEach((row) => row.classList.toggle('opacity-60', !!newActive));
            notify('Network error: ' + err.message, 'error');
        } finally {
            toggleInFlight.delete(flightKey);
        }
    }

    async function deleteRecord(url, id, confirmMessage, fallbackError) {
        const confirmed = await openConfirmModal(confirmMessage);
        if (!confirmed) return;
        try {
            const { data } = await postJson(url, { id });
            if (data.ok) {
                await refreshPanelsInPlace(data.message || 'Deleted successfully.', 'success');
            } else {
                notify(data.error || fallbackError, 'error');
            }
        } catch (err) {
            notify('Network error: ' + err.message, 'error');
        }
    }

    async function testSavedCredential({ desktopPrefix, mobilePrefix, id, resetLabel, url, payload, okMessage, failFallback }) {
        const btn = document.getElementById(desktopPrefix + id);
        const btnM = document.getElementById(mobilePrefix + id);
        [btn, btnM].forEach((b) => {
            if (b) {
                b.disabled = true;
                b.innerHTML = 'Testing...';
            }
        });
        try {
            const { data } = await postJson(url, payload);
            if (data.ok) {
                await refreshPanelsInPlace(data.message || okMessage(data), 'success');
            } else {
                await refreshPanelsInPlace(`Test Failed: ${data.error || failFallback}`, 'error');
            }
        } catch (err) {
            notify('Network test error: ' + err.message, 'error');
        } finally {
            [btn, btnM].forEach((b) => {
                if (b) {
                    b.disabled = false;
                    b.innerHTML = resetLabel;
                }
            });
        }
    }

    // 1. Three-Tab Switcher (AI Keys | Voice STT | Email Connectors)
    window.switchMainTab = function (tab, opts = {}) {
        currentMainTab = tab || 'ai';
        const tabs = {
            ai: { btn: document.getElementById('mainTabBtn-ai'), panel: document.getElementById('panel-ai') },
            voice: { btn: document.getElementById('mainTabBtn-voice'), panel: document.getElementById('panel-voice') },
            smtp: { btn: document.getElementById('mainTabBtn-smtp'), panel: document.getElementById('panel-smtp') }
        };
        const activeCls = 'main-tab-btn active pb-2.5 text-slate-900 border-b-2 border-slate-900 flex items-center gap-2 cursor-pointer font-bold whitespace-nowrap';
        const idleCls = 'main-tab-btn pb-2.5 text-slate-500 hover:text-slate-800 border-b-2 border-transparent flex items-center gap-2 cursor-pointer font-medium transition-colors whitespace-nowrap';

        Object.entries(tabs).forEach(function ([key, entry]) {
            const isActive = key === currentMainTab;
            if (entry.btn) entry.btn.className = isActive ? activeCls : idleCls;
            if (entry.panel) {
                entry.panel.classList.toggle('hidden', !isActive);
                if (isActive && !opts.skipAnimation) {
                    entry.panel.classList.remove('wg-panel-enter');
                    void entry.panel.offsetWidth;
                    entry.panel.classList.add('wg-panel-enter');
                }
            }
        });
    };

    // 2. Clipboard Copy Helper & Re-auth Reveal
    window.copyKeyText = function (text, btn) {
        if (window.WGCore && typeof window.WGCore.copyText === 'function') {
            window.WGCore.copyText(text, btn, '');
            return;
        }
        if (!navigator.clipboard) return;
        navigator.clipboard.writeText(text).then(function () {
            const orig = btn.innerHTML;
            btn.innerHTML = '<svg class="w-3.5 h-3.5 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>';
            setTimeout(function () { btn.innerHTML = orig; }, 1800);
        });
    };

    window.revealAndCopyKey = async function (id, btn) {
        const payload = { type: 'ai_key', id: id };
        if (CFG.hasPassword) {
            const pwd = window.prompt('Enter your current account password to copy this API key:');
            if (pwd === null) return;
            payload.current_password = pwd;
        } else if (CFG.isTotpEnabled) {
            const code = window.prompt('Enter your 6-digit authenticator code to copy this API key:');
            if (code === null) return;
            payload.totp_code = code;
        }
        try {
            const res = await fetch(CFG.urls.revealCredential, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': CFG.csrfToken
                },
                body: JSON.stringify(payload)
            });
            const data = await res.json();
            if (!res.ok || !data.ok || !data.secret) {
                notify(data.error || 'Failed to reveal API key.', 'error');
                return;
            }
            window.copyKeyText(data.secret, btn);
        } catch (err) {
            notify('Network error while revealing API key.', 'error');
        }
    };

    // 2.5 Action Menu Dropdown Controller
    window.toggleActionMenu = function (btn, event) {
        if (event) event.stopPropagation();
        const scope = btn.closest('[data-dropdown-scope]');
        if (!scope) return;
        const menu = scope.querySelector('.action-dropdown');
        const caret = scope.querySelector('.dropdown-caret');
        if (!menu) return;

        const isCurrentlyOpen = !menu.classList.contains('hidden');
        window.closeAllActionMenus();
        if (!isCurrentlyOpen) {
            menu.classList.remove('hidden');
            menu.style.position = 'fixed';
            menu.style.zIndex = '60';
            menu.style.marginTop = '0';

            const btnRect = btn.getBoundingClientRect();
            const menuHeight = menu.offsetHeight || 200;
            const spaceBelow = window.innerHeight - btnRect.bottom;
            const openUp = spaceBelow < menuHeight + 12 && btnRect.top > menuHeight + 12;

            menu.style.top = openUp ? `${btnRect.top - menuHeight - 6}px` : `${btnRect.bottom + 6}px`;
            menu.style.left = `${Math.max(12, btnRect.right - menu.offsetWidth)}px`;
            menu.style.right = 'auto';

            if (caret) caret.classList.add('rotate-180');
        }
    };

    window.closeAllActionMenus = function () {
        document.querySelectorAll('.action-dropdown').forEach((m) => {
            m.classList.add('hidden');
            m.style.position = '';
            m.style.top = '';
            m.style.left = '';
            m.style.right = '';
            m.style.zIndex = '';
            m.style.marginTop = '';
        });
        document.querySelectorAll('.dropdown-caret').forEach((c) => c.classList.remove('rotate-180'));
    };

    const onCredsDocClick = function (e) {
        if (!e.target.closest('[data-dropdown-scope]')) {
            window.closeAllActionMenus();
        }
    };

    // 3. Password / Secret Mask Visibility Toggle
    window.togglePasswordVisibility = function (fieldId) {
        const field = document.getElementById(fieldId);
        if (!field) return;
        if (field.type === 'text') {
            field.classList.toggle('secret-mask');
        } else {
            field.type = field.type === 'password' ? 'text' : 'password';
        }
    };

    // 4. Provider switcher inside AI Key modal
    window.selectAiProvider = function (prov) {
        const input = document.getElementById('keyProvider');
        if (input) input.value = prov;
        onKeyProviderChange();
    };

    function onKeyProviderChange({ preserveModel = false } = {}) {
        const prov = document.getElementById('keyProvider').value;
        document.querySelectorAll('.ai-prov-pill').forEach((btn) => {
            const active = btn.dataset.prov === prov;
            btn.className = active
                ? 'ai-prov-pill px-2.5 py-1.5 rounded-md text-[11px] font-bold bg-white text-slate-900 shadow-xs transition-all cursor-pointer'
                : 'ai-prov-pill px-2.5 py-1.5 rounded-md text-[11px] font-medium text-slate-600 hover:text-slate-900 transition-all cursor-pointer';
        });
        const modelInput = document.getElementById('keyModel');
        if (modelInput && !preserveModel) modelInput.value = defaultBackendModels[prov] || '';
        const endpointCont = document.getElementById('endpointContainer');
        if (endpointCont) endpointCont.classList.toggle('hidden', prov !== 'custom');
        const endpointInput = document.getElementById('keyEndpoint');
        if (endpointInput && prov !== 'custom') endpointInput.value = '';
    }

    function bindProviderSelect() {
        const providerSelect = document.getElementById('keyProvider');
        if (providerSelect && !providerSelect.dataset.wgBound) {
            providerSelect.dataset.wgBound = '1';
            providerSelect.addEventListener('change', () => onKeyProviderChange({ preserveModel: false }));
        }
    }

    // 5. AI Key Modal & Actions
    window.openAddAiKeyModal = function (provider = 'gemini') {
        document.getElementById('keyRecordId').value = '';
        document.getElementById('keyProvider').value = provider;
        document.getElementById('keyLabel').value = '';
        document.getElementById('keyString').value = '';
        document.getElementById('keyModel').value = defaultBackendModels[provider] || '';
        const existingCount = document.querySelectorAll('[onclick*="editAiKey("]').length;
        document.getElementById('keyPriority').value = String(existingCount + 1);
        const endpointInput = document.getElementById('keyEndpoint');
        if (endpointInput) endpointInput.value = provider === 'custom' ? (cfg.customEndpoint || 'https://api.openai.com/v1') : '';
        onKeyProviderChange({ preserveModel: true });
        document.getElementById('modalKeyTitle').innerText = 'Add ' + (provider === 'custom' ? 'Custom API' : provider.toUpperCase()) + ' Key';
        document.getElementById('keyOptionalNotice').classList.add('hidden');
        document.getElementById('keyString').required = true;
        document.getElementById('modalAiTestResult').classList.add('hidden');
        document.getElementById('aiKeyModal').classList.remove('hidden');
    };

    window.editAiKey = function (keyData) {
        document.getElementById('keyRecordId').value = keyData.id || '';
        const prov = keyData.provider === 'openrouter' ? 'custom' : (keyData.provider || 'gemini');
        document.getElementById('keyProvider').value = prov;
        document.getElementById('keyLabel').value = keyData.label || '';
        document.getElementById('keyString').value = '';
        document.getElementById('keyModel').value = keyData.model || defaultBackendModels[prov] || '';
        document.getElementById('keyPriority').value = keyData.priority || '1';
        const endpointInput = document.getElementById('keyEndpoint');
        if (endpointInput) endpointInput.value = prov === 'custom' ? (keyData.endpoint || cfg.customEndpoint || 'https://api.openai.com/v1') : '';
        onKeyProviderChange({ preserveModel: true });
        document.getElementById('modalKeyTitle').innerText = 'Edit ' + (prov === 'custom' ? 'Custom API' : prov.toUpperCase()) + ' Key';
        document.getElementById('keyOptionalNotice').classList.remove('hidden');
        document.getElementById('keyString').required = false;
        document.getElementById('modalAiTestResult').classList.add('hidden');
        document.getElementById('aiKeyModal').classList.remove('hidden');
    };

    window.closeAiKeyModal = function () {
        document.getElementById('aiKeyModal').classList.add('hidden');
    };

    window.handleSaveAiKey = function (e) {
        e.preventDefault();
        const prov = document.getElementById('keyProvider').value;
        const endpointVal = (prov === 'custom' && document.getElementById('keyEndpoint'))
            ? document.getElementById('keyEndpoint').value.trim()
            : '';
        return saveRecord({
            btnId: 'btnSaveAiKey',
            resetLabel: 'Save Key',
            url: urls.saveAiKey,
            fallbackError: 'Failed to save key',
            payload: {
                id: document.getElementById('keyRecordId').value || null,
                provider: prov,
                label: document.getElementById('keyLabel').value.trim(),
                api_key: document.getElementById('keyString').value.trim(),
                model: document.getElementById('keyModel').value.trim(),
                endpoint: endpointVal,
                priority: parseInt(document.getElementById('keyPriority').value, 10) || 1
            }
        });
    };

    window.testModalAiKey = async function () {
        const btn = document.getElementById('btnModalTestAi');
        const resultBox = document.getElementById('modalAiTestResult');
        const apiKey = document.getElementById('keyString').value.trim();
        const provider = document.getElementById('keyProvider').value;
        const model = document.getElementById('keyModel').value.trim();
        const endpoint = (provider === 'custom' && document.getElementById('keyEndpoint'))
            ? document.getElementById('keyEndpoint').value.trim()
            : '';
        const keyId = document.getElementById('keyRecordId').value || null;

        if (!apiKey && !keyId) {
            setModalResult(resultBox, 'error', 'Please enter an API key to test.');
            return;
        }

        btn.disabled = true;
        btn.innerText = 'Testing...';
        setModalResult(resultBox, 'pending', `Connecting to ${provider.toUpperCase()}...`);
        try {
            const { data } = await postJson(urls.testAiKey, { id: keyId, provider, api_key: apiKey, model, endpoint });
            if (data.ok) {
                setModalResult(resultBox, 'success', data.message || `✓ Success (${data.latency_ms}ms)`);
            } else {
                setModalResult(resultBox, 'error', `✗ Failed: ${data.error || 'Unknown error'}`);
            }
        } catch (err) {
            setModalResult(resultBox, 'error', `✗ Connection error: ${err.message}`);
        } finally {
            btn.disabled = false;
            btn.innerText = 'Test Authentication';
        }
    };

    window.testAiKey = function (id, provider) {
        return testSavedCredential({
            desktopPrefix: 'btn-test-',
            mobilePrefix: 'btn-test-m-',
            id,
            resetLabel: 'Test',
            url: urls.testAiKey,
            payload: { id, provider },
            okMessage: (d) => `✓ ${provider} key is active and healthy (${d.latency_ms}ms)`,
            failFallback: 'Unable to authenticate'
        });
    };

    window.toggleKeyActive = (id, newActive) => toggleRecordActive(urls.toggleAiKey, id, newActive);
    window.deleteAiKey = (id, label) => deleteRecord(urls.deleteAiKey, id, `Delete key "${label}"?`, 'Failed to delete key');

    // 6. Email Connector Modal (SMTP & HTTP API via cURL) & Actions
    window.switchEmailTransport = function (mode) {
        const transport = mode === 'http_api' ? 'http_api' : 'smtp';
        const hidden = document.getElementById('emailTransport');
        if (hidden) hidden.value = transport;

        const smtpBtn = document.getElementById('btnTransportSmtp');
        const httpBtn = document.getElementById('btnTransportHttpApi');
        const smtpBox = document.getElementById('emailSmtpFields');
        const httpBox = document.getElementById('emailHttpApiFields');

        if (smtpBtn && httpBtn) {
            smtpBtn.className = transport === 'smtp'
                ? 'py-1.5 text-xs font-semibold rounded-md bg-white text-slate-900 shadow-2xs transition-all cursor-pointer'
                : 'py-1.5 text-xs font-semibold rounded-md text-slate-600 hover:text-slate-900 transition-all cursor-pointer';
            httpBtn.className = transport === 'http_api'
                ? 'py-1.5 text-xs font-semibold rounded-md bg-white text-slate-900 shadow-2xs transition-all cursor-pointer'
                : 'py-1.5 text-xs font-semibold rounded-md text-slate-600 hover:text-slate-900 transition-all cursor-pointer';
        }
        if (smtpBox) smtpBox.classList.toggle('hidden', transport !== 'smtp');
        if (httpBox) httpBox.classList.toggle('hidden', transport !== 'http_api');

        const isSmtp = transport === 'smtp';
        const hostEl = document.getElementById('smtpHost');
        const portEl = document.getElementById('smtpPort');
        const userEl = document.getElementById('smtpUsername');
        const passEl = document.getElementById('smtpPassword');
        if (hostEl) hostEl.required = isSmtp;
        if (portEl) portEl.required = isSmtp;
        if (userEl) userEl.required = isSmtp;
        if (passEl && !document.getElementById('smtpRecordId')?.value) passEl.required = isSmtp;
    };

    window.parseEmailCurl = async function () {
        const raw = (document.getElementById('emailCurlInput')?.value || '').trim();
        const btn = document.getElementById('btnParseEmailCurl');
        const resultBox = document.getElementById('modalSmtpTestResult');
        if (!raw) {
            if (resultBox) setModalResult(resultBox, 'error', 'Paste a provider cURL command first.');
            return;
        }
        if (btn) { btn.disabled = true; btn.textContent = 'Parsing...'; }
        try {
            const { res, data } = await postJson(urls.parseEmailCurl, { curl: raw });
            if (!res.ok || !data.ok) {
                throw new Error(data.error || 'Failed to parse cURL.');
            }
            document.getElementById('emailHttpUrl').value = data.url || '';
            document.getElementById('emailHttpAuthName').value = data.auth_header_name || 'Authorization';
            document.getElementById('emailHttpAuthValue').value = data.auth_header_value || '';
            document.getElementById('emailHttpBodyTemplate').value = data.body_template
                ? JSON.stringify(data.body_template, null, 2)
                : '';
            if (resultBox) setModalResult(resultBox, 'success', 'cURL parsed! Review fields and click Save.');
        } catch (err) {
            if (resultBox) setModalResult(resultBox, 'error', err.message || 'Could not parse cURL.');
        } finally {
            if (btn) { btn.disabled = false; btn.textContent = 'Parse cURL'; }
        }
    };

    window.openAddSmtpModal = function () {
        document.getElementById('smtpRecordId').value = '';
        document.getElementById('smtpLabel').value = '';
        document.getElementById('smtpHost').value = 'smtp.gmail.com';
        document.getElementById('smtpPort').value = '587';
        document.getElementById('smtpEncryption').value = 'tls';
        document.getElementById('smtpUsername').value = '';
        document.getElementById('smtpPassword').value = '';
        document.getElementById('smtpFromEmail').value = '';
        document.getElementById('smtpFromName').value = cfg.defaultFromName || 'AI Assistant';
        document.getElementById('smtpPriority').value = '1';
        if (document.getElementById('emailCurlInput')) document.getElementById('emailCurlInput').value = '';
        if (document.getElementById('emailHttpUrl')) document.getElementById('emailHttpUrl').value = '';
        if (document.getElementById('emailHttpAuthName')) document.getElementById('emailHttpAuthName').value = 'Authorization';
        if (document.getElementById('emailHttpAuthValue')) document.getElementById('emailHttpAuthValue').value = '';
        if (document.getElementById('emailHttpBodyTemplate')) document.getElementById('emailHttpBodyTemplate').value = '';
        window.switchEmailTransport('smtp');
        document.getElementById('modalSmtpTitle').innerText = 'Add Email Connector';
        document.getElementById('smtpOptionalNotice').classList.add('hidden');
        document.getElementById('smtpPassword').required = true;
        document.getElementById('modalSmtpTestResult').classList.add('hidden');
        document.getElementById('smtpModal').classList.remove('hidden');
    };

    window.editSmtp = function (smtpData) {
        const transport = smtpData.transport || 'smtp';
        document.getElementById('smtpRecordId').value = smtpData.id || '';
        document.getElementById('smtpLabel').value = smtpData.label || '';
        document.getElementById('smtpHost').value = smtpData.host || '';
        document.getElementById('smtpPort').value = smtpData.port || 587;
        document.getElementById('smtpEncryption').value = smtpData.encryption || 'tls';
        document.getElementById('smtpUsername').value = smtpData.username || '';
        document.getElementById('smtpPassword').value = '';
        document.getElementById('smtpFromEmail').value = smtpData.from_email || '';
        document.getElementById('smtpFromName').value = smtpData.from_name || 'AI Assistant';
        document.getElementById('smtpPriority').value = smtpData.priority || 1;

        const httpCfg = smtpData.http_config || {};
        if (document.getElementById('emailCurlInput')) document.getElementById('emailCurlInput').value = '';
        if (document.getElementById('emailHttpUrl')) document.getElementById('emailHttpUrl').value = httpCfg.url || '';
        let authName = 'Authorization';
        let authVal = '';
        if (httpCfg.headers && typeof httpCfg.headers === 'object') {
            for (const [hk, hv] of Object.entries(httpCfg.headers)) {
                if (['authorization', 'api-key', 'x-api-key'].includes(hk.toLowerCase())) {
                    authName = hk;
                    authVal = hv || '';
                    break;
                }
            }
        }
        if (document.getElementById('emailHttpAuthName')) document.getElementById('emailHttpAuthName').value = authName;
        if (document.getElementById('emailHttpAuthValue')) document.getElementById('emailHttpAuthValue').value = authVal;
        if (document.getElementById('emailHttpBodyTemplate')) {
            document.getElementById('emailHttpBodyTemplate').value = httpCfg.body_template
                ? (typeof httpCfg.body_template === 'string' ? httpCfg.body_template : JSON.stringify(httpCfg.body_template, null, 2))
                : '';
        }

        window.switchEmailTransport(transport);
        document.getElementById('modalSmtpTitle').innerText = 'Edit Email Connector';
        document.getElementById('smtpOptionalNotice').classList.remove('hidden');
        document.getElementById('smtpPassword').required = false;
        document.getElementById('modalSmtpTestResult').classList.add('hidden');
        document.getElementById('smtpModal').classList.remove('hidden');
    };

    window.closeSmtpModal = function () {
        document.getElementById('smtpModal').classList.add('hidden');
    };

    window.handleSaveSmtp = function (e) {
        e.preventDefault();
        const transport = document.getElementById('emailTransport')?.value || 'smtp';
        return saveRecord({
            btnId: 'btnSaveSmtp',
            resetLabel: 'Save',
            url: urls.saveSmtp,
            fallbackError: 'Failed to save email connector',
            payload: {
                id: document.getElementById('smtpRecordId').value || null,
                transport,
                label: document.getElementById('smtpLabel').value.trim(),
                host: document.getElementById('smtpHost').value.trim(),
                port: parseInt(document.getElementById('smtpPort').value, 10) || 587,
                encryption: document.getElementById('smtpEncryption').value,
                username: document.getElementById('smtpUsername').value.trim(),
                password: document.getElementById('smtpPassword').value,
                from_email: document.getElementById('smtpFromEmail').value.trim(),
                from_name: document.getElementById('smtpFromName').value.trim(),
                priority: parseInt(document.getElementById('smtpPriority').value, 10) || 1,
                http_url: document.getElementById('emailHttpUrl')?.value.trim() || '',
                http_auth_header_name: document.getElementById('emailHttpAuthName')?.value.trim() || 'Authorization',
                http_auth_header_value: document.getElementById('emailHttpAuthValue')?.value.trim() || '',
                http_body_template: document.getElementById('emailHttpBodyTemplate')?.value.trim() || ''
            }
        });
    };

    window.testModalSmtpConn = async function () {
        const btn = document.getElementById('btnModalTestSmtp');
        const resultBox = document.getElementById('modalSmtpTestResult');
        const host = document.getElementById('smtpHost').value.trim();
        const port = parseInt(document.getElementById('smtpPort').value, 10) || 587;
        const encryption = document.getElementById('smtpEncryption').value;
        const username = document.getElementById('smtpUsername').value.trim();
        const password = document.getElementById('smtpPassword').value;
        const id = document.getElementById('smtpRecordId').value || null;

        if (!host || !username) {
            setModalResult(resultBox, 'error', 'Please fill Host and Username first.');
            return;
        }

        btn.disabled = true;
        btn.innerText = 'Connecting...';
        setModalResult(resultBox, 'pending', `Connecting to ${host}:${port}...`);
        try {
            const { data } = await postJson(urls.testSmtp, { id, host, port, encryption, username, password });
            if (data.ok) {
                setModalResult(resultBox, 'success', data.message || `✓ SMTP Handshake succeeded in ${data.latency_ms}ms`);
            } else {
                setModalResult(resultBox, 'error', `✗ Failed: ${data.error || 'Connection rejected'}`);
            }
        } catch (err) {
            setModalResult(resultBox, 'error', `✗ Socket error: ${err.message}`);
        } finally {
            btn.disabled = false;
            btn.innerText = 'Test Socket Handshake';
        }
    };

    window.testSmtp = function (id) {
        return testSavedCredential({
            desktopPrefix: 'btn-test-smtp-',
            mobilePrefix: 'btn-test-smtp-m-',
            id,
            resetLabel: 'Test Conn',
            url: urls.testSmtp,
            payload: { id },
            okMessage: (d) => `✓ Connection verified (${d.latency_ms}ms)`,
            failFallback: 'Authentication rejected'
        });
    };

    window.promptSendTestEmail = function (id, fromEmail) {
        document.getElementById('sendTestSmtpId').value = id;
        document.getElementById('testEmailRecipient').value = fromEmail || '';
        document.getElementById('sendTestEmailResult').classList.add('hidden');
        document.getElementById('sendTestEmailModal').classList.remove('hidden');
    };

    window.closeSendTestEmailModal = function () {
        document.getElementById('sendTestEmailModal').classList.add('hidden');
    };

    window.handleSendRealTestEmail = async function (e) {
        e.preventDefault();
        const btn = document.getElementById('btnSubmitSendTestEmail');
        const resultBox = document.getElementById('sendTestEmailResult');
        const id = document.getElementById('sendTestSmtpId').value;
        const recipient = document.getElementById('testEmailRecipient').value.trim();

        if (!recipient) {
            setModalResult(resultBox, 'error', 'Please enter a recipient email.');
            return;
        }

        btn.disabled = true;
        btn.innerText = 'Sending...';
        setModalResult(resultBox, 'pending', `Dispatching test email to ${recipient}...`);
        try {
            const { data } = await postJson(urls.testSmtp, { id, test_recipient: recipient });
            if (data.ok) {
                setModalResult(resultBox, 'success', data.message || `✓ Test email delivered to ${recipient}`);
                await refreshPanelsInPlace();
                setTimeout(function () { closeSendTestEmailModal(); }, 1800);
            } else {
                setModalResult(resultBox, 'error', `✗ Send Failed: ${data.error || 'Delivery rejected'}`);
            }
        } catch (err) {
            setModalResult(resultBox, 'error', `✗ Error: ${err.message}`);
        } finally {
            btn.disabled = false;
            btn.innerText = 'Send Real Email';
        }
    };

    window.toggleSmtpActive = (id, newActive) => toggleRecordActive(urls.toggleSmtp, id, newActive);
    window.deleteSmtp = (id, label) => deleteRecord(urls.deleteSmtp, id, `Delete SMTP server "${label}"?`, 'Failed to delete SMTP server');

    // 7. Voice STT Split UI Controllers
    const voiceProviderMeta = {
        groq: { pool: 'Groq', keyType: 'groq', note: 'Uses your active Groq API key(s) from the AI Provider Keys pool.', needsEndpoint: false, btnLabel: 'Add Groq API Key' },
        openai: { pool: 'Custom / OpenAI', keyType: 'custom', note: 'Uses your active Custom / OpenAI API key from the AI Provider Keys pool.', needsEndpoint: false, btnLabel: 'Add OpenAI / Custom Key' },
        gemini: { pool: 'Gemini', keyType: 'gemini', note: 'Uses your active Gemini API key(s) from the AI Provider Keys pool.', needsEndpoint: false, btnLabel: 'Add Gemini API Key' },
        custom_openai: { pool: 'Custom / OpenAI', keyType: 'custom', note: 'Uses your custom OpenAI-compatible endpoint and optional Custom API key.', needsEndpoint: true, btnLabel: 'Add Custom API Key' },
        local_http: { pool: 'Keyless / Optional', keyType: 'custom', note: 'Connects directly to your self-hosted HTTP STT server (no API key required unless secured).', needsEndpoint: true, btnLabel: 'Add Optional Bearer Key' },
        local_cli: { pool: 'Keyless (Local Binary)', keyType: null, note: 'Runs your configured local CLI binary (e.g., whisper-cli). No API key needed.', needsEndpoint: true, btnLabel: '' }
    };

    window.syncVoiceProviderUi = function (provider) {
        const meta = voiceProviderMeta[provider] || voiceProviderMeta.groq;
        const wrap = document.getElementById('voiceSttEndpointWrap');
        const poolNameEl = document.getElementById('voiceKeyPoolName');
        const poolCountEl = document.getElementById('voiceKeyPoolCount');
        const poolNoteEl = document.getElementById('voiceKeyPoolNote');
        const addBtn = document.getElementById('btnAddVoiceProviderKey');
        const addBtnLabel = document.getElementById('btnAddVoiceProviderKeyLabel');

        if (wrap) wrap.classList.toggle('hidden', !meta.needsEndpoint);
        if (poolNameEl) poolNameEl.textContent = meta.pool;
        if (poolNoteEl) poolNoteEl.textContent = meta.note;

        const counts = cfg.voiceKeyCounts || {};
        if (poolCountEl) {
            if (!meta.keyType) {
                poolCountEl.textContent = 'Not Required';
                poolCountEl.className = 'text-[11px] font-bold font-mono text-slate-600';
            } else {
                const cnt = Number(counts[meta.keyType] || 0);
                poolCountEl.textContent = String(cnt);
                poolCountEl.className = cnt > 0
                    ? 'text-[11px] font-bold font-mono text-emerald-700'
                    : 'text-[11px] font-bold font-mono text-amber-600';
            }
        }
        if (addBtn) {
            addBtn.classList.toggle('hidden', !meta.keyType);
            if (addBtnLabel && meta.btnLabel) addBtnLabel.textContent = meta.btnLabel;
        }
    };

    window.openVoiceKeyModal = function () {
        const provider = document.getElementById('voiceSttProvider')?.value || 'groq';
        const meta = voiceProviderMeta[provider] || voiceProviderMeta.groq;
        if (meta.keyType && typeof window.openAddAiKeyModal === 'function') {
            window.openAddAiKeyModal(meta.keyType);
        }
    };

    window.handleSaveVoiceStt = async function (e) {
        e.preventDefault();
        const btn = document.getElementById('btnSaveVoiceStt');
        const resultBox = document.getElementById('voiceSttSaveResult');
        const enabled = Boolean(document.getElementById('voiceSttEnabled')?.checked);
        const provider = document.getElementById('voiceSttProvider')?.value || 'groq';
        const model = document.getElementById('voiceSttModel')?.value?.trim() || '';
        const language = document.getElementById('voiceSttLanguage')?.value?.trim() || '';
        const endpoint = document.getElementById('voiceSttEndpoint')?.value?.trim() || '';
        const maxSeconds = Number(document.getElementById('voiceSttMaxSeconds')?.value || 120);

        btn.disabled = true;
        btn.innerText = 'Saving...';
        if (resultBox) setModalResult(resultBox, 'pending', 'Saving voice transcription settings...');

        try {
            const { res, data } = await postJson(urls.saveVoiceStt, {
                enabled, provider, model, language, endpoint, maxSeconds
            });
            if (!res.ok || !data.ok) {
                throw new Error(data.error || `HTTP ${res.status}`);
            }
            const badge = document.getElementById('voiceTabBadge');
            if (badge) {
                badge.textContent = enabled ? 'ON' : 'OFF';
                badge.className = enabled
                    ? 'px-1.5 py-0.2 rounded-full text-[10px] font-mono border bg-emerald-50 text-emerald-700 border-emerald-200'
                    : 'px-1.5 py-0.2 rounded-full text-[10px] font-mono border bg-slate-100 text-slate-500 border-slate-200';
            }
            if (resultBox) setModalResult(resultBox, 'success', 'Voice STT settings saved.');
        } catch (err) {
            if (resultBox) setModalResult(resultBox, 'error', err.message || 'Failed to save settings.');
        } finally {
            btn.disabled = false;
            btn.innerText = 'Save Voice Settings';
        }
    };

    // 8. Reusable Drag-and-Drop Priority Reordering
    function initDragReorder({ tbodyId, rowSelector, idAttr, priorityCellSelector, reorderUrl, successMessage }) {
        const tbody = document.getElementById(tbodyId);
        if (!tbody || tbody.dataset.wgDragBound) return;
        tbody.dataset.wgDragBound = '1';

        let draggedRow = null;

        function updatePriorityBadges() {
            const rows = Array.from(tbody.querySelectorAll(rowSelector));
            rows.forEach((row, idx) => {
                const prio = idx + 1;
                const cell = row.querySelector(priorityCellSelector);
                if (cell) {
                    cell.innerHTML = `#${prio}${prio === 1 ? '<span class="text-[9px] font-semibold text-emerald-600 bg-emerald-50 px-1 py-0.2 rounded border border-emerald-200 ml-1">Primary</span>' : ''}`;
                }
            });
        }

        async function persistOrder() {
            const orderedIds = Array.from(tbody.querySelectorAll(rowSelector))
                .map(r => parseInt(r.dataset[idAttr] || '0', 10))
                .filter(id => id > 0);
            if (!orderedIds.length || !reorderUrl) return;

            try {
                const { res, data } = await postJson(reorderUrl, { ordered_ids: orderedIds });
                if (!res.ok || !data.ok) {
                    throw new Error(data.error || `HTTP ${res.status}`);
                }
                if (typeof showToast === 'function') {
                    showToast(successMessage, 'success');
                }
            } catch (err) {
                if (typeof showToast === 'function') {
                    showToast(err.message || 'Failed to save priority order.', 'error');
                }
            }
        }

        tbody.addEventListener('dragstart', (e) => {
            const row = e.target.closest(rowSelector);
            if (!row) return;
            draggedRow = row;
            row.classList.add('opacity-50', 'bg-slate-50');
            if (e.dataTransfer) {
                e.dataTransfer.effectAllowed = 'move';
                e.dataTransfer.setData('text/plain', row.dataset[idAttr] || '');
            }
        });

        tbody.addEventListener('dragover', (e) => {
            e.preventDefault();
            if (!draggedRow) return;
            const targetRow = e.target.closest(rowSelector);
            if (!targetRow || targetRow === draggedRow) return;
            const rect = targetRow.getBoundingClientRect();
            const insertAfter = (e.clientY - rect.top) > (rect.height / 2);
            tbody.insertBefore(draggedRow, insertAfter ? targetRow.nextSibling : targetRow);
        });

        tbody.addEventListener('dragend', () => {
            if (!draggedRow) return;
            draggedRow.classList.remove('opacity-50', 'bg-slate-50');
            draggedRow = null;
            updatePriorityBadges();
            persistOrder();
        });
    }

    // 9. Escape key closes modals and dropdowns
    const onCredsKeydown = function (e) {
        if (e.key === 'Escape') {
            window.closeAllActionMenus();
            closeAiKeyModal();
            closeSmtpModal();
            closeSendTestEmailModal();
        }
    };

    function teardownAiCredentialsPage() {
        document.removeEventListener('click', onCredsDocClick);
        window.removeEventListener('keydown', onCredsKeydown);
        try { window.closeAllActionMenus(); } catch (_) {}
        if (document.body) {
            document.body.style.overflow = '';
        }
    }

    function initAiCredentialsPage() {
        teardownAiCredentialsPage();
        syncAiCredentialsConfig();
        currentMainTab = 'ai';
        const initialVoiceProvider = document.getElementById('voiceSttProvider')?.value;
        if (!document.getElementById('keyProvider') && !document.getElementById('aiKeysTableBody') && !document.getElementById('smtpTableBody') && !initialVoiceProvider) {
            return;
        }
        bindProviderSelect();
        if (initialVoiceProvider) {
            window.syncVoiceProviderUi(initialVoiceProvider);
        }
        bindAllDragReorders();
        document.addEventListener('click', onCredsDocClick);
        window.addEventListener('keydown', onCredsKeydown);
        if (window.WGNavShell && typeof window.WGNavShell.registerCleanup === 'function') {
            window.WGNavShell.registerCleanup(teardownAiCredentialsPage);
        }
    }

    window.AiCredentialsPage = {
        init: initAiCredentialsPage,
        teardown: teardownAiCredentialsPage,
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initAiCredentialsPage);
    } else {
        initAiCredentialsPage();
    }
})(window, document);

