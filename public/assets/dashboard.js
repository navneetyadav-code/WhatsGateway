const csrf = (window.WGCore && window.WGCore.csrfToken()) || document.querySelector('meta[name="csrf-token"]')?.content || '';
let statusBadge = document.querySelector('#statusBadge');
let qrImage = document.querySelector('#qrImage');
let qrPlaceholder = document.querySelector('#qrPlaceholder');
let phoneText = document.querySelector('#phoneText');
let nameText = document.querySelector('#nameText');
let connectBtn = document.querySelector('#connectBtn');
let disconnectBtn = document.querySelector('#disconnectBtn');
let testForm = document.querySelector('#testForm');
let testResult = document.querySelector('#testResult');

let dashboardGlobalBound = false;
let deviceStatusInterval = null;
let queuePollTimer = null;
let queuePollGen = 0;

async function parseJsonSafe(response) {
    if (window.WGCore && typeof window.WGCore.parseJson === 'function') {
        return window.WGCore.parseJson(response);
    }
    const text = await response.text();
    try {
        return text ? JSON.parse(text) : {};
    } catch (_) {
        return { ok: false, error: `Server returned an unexpected response (HTTP ${response.status || 0}).` };
    }
}

async function callSession(action, options = {}) {
    const relUrl = `session.php?action=${encodeURIComponent(action)}`;
    const requestUrl = (window.WGCore && typeof window.WGCore.url === 'function')
        ? window.WGCore.url(relUrl)
        : relUrl;
    const requestOptions = {
        method: options.method || 'GET',
        headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-Token': csrf,
        },
        body: options.body ? JSON.stringify(options.body) : undefined,
    };

    let response;
    if (typeof fetch === 'function') {
        response = await fetch(requestUrl, requestOptions);
    } else {
        response = await xhrJson(requestUrl, requestOptions);
    }

    const data = await parseJsonSafe(response);
    if (!response.ok || data.ok === false) {
        const fallbackMsg = response.ok
            ? 'WhatsApp worker is offline or unreachable.'
            : `Session request failed (${response.status})`;
        throw new Error(data.error || fallbackMsg);
    }
    return data;
}

function xhrJson(url, options) {
    return new Promise((resolve, reject) => {
        const xhr = new XMLHttpRequest();
        xhr.open(options.method || 'GET', url, true);
        Object.entries(options.headers || {}).forEach(([key, value]) => xhr.setRequestHeader(key, value));
        xhr.onload = () => resolve({
            ok: xhr.status >= 200 && xhr.status < 300,
            status: xhr.status,
            json: async () => {
                try {
                    return JSON.parse(xhr.responseText || '{}');
                } catch (error) {
                    return { ok: false, error: xhr.responseText || 'Invalid worker response.' };
                }
            },
        });
        xhr.onerror = () => reject(new Error('Network error while contacting the worker.'));
        xhr.send(options.body);
    });
}

function setDeviceActionMessage(message, type = 'info') {
    const qrPlaceholder = document.getElementById('qrPlaceholder');
    const span = qrPlaceholder?.querySelector('span');
    if (span) {
        span.textContent = message;
        span.className = 'text-xs font-medium max-w-[190px] leading-relaxed ' + (type === 'error' ? 'text-rose-600' : 'text-slate-500');
    }
    if (type === 'error' && typeof window.showToast === 'function') {
        window.showToast(message, 'error');
    }
}

function renderStatus(data) {
    const session = data.session || {};
    const state = session.state || 'idle';
    const isSleeping = Boolean(session.sleeping);
    const hasIdentity = Boolean(session.phone || session.pushName);
    const hasLinkedDevice = state === 'connected' || (isSleeping && hasIdentity);
    const isReconnecting = !hasLinkedDevice && hasIdentity && state === 'connecting';

    const statusBadge = document.getElementById('statusBadge');
    const statusIndicator = document.getElementById('statusIndicator');
    const statusText = document.getElementById('statusText');
    const topPhoneText = document.getElementById('topPhoneText');
    const phoneText = document.getElementById('phoneText');
    const nameText = document.getElementById('nameText');
    const lastConnectedText = document.getElementById('lastConnectedText');
    
    const connectBtn = document.getElementById('connectBtn');
    const disconnectBtn = document.getElementById('disconnectBtn');
    const resetBtn = document.getElementById('resetBtn');
    const sleepBtn = document.getElementById('sleepBtn');
    const wakeupBtn = document.getElementById('wakeupBtn');
    
    const profileContainer = document.getElementById('profileContainer');
    const qrContainer = document.getElementById('qrContainer');
    const profileImage = document.getElementById('profileImage');
    const profileName = document.getElementById('profileName');
    
    const qrImage = document.getElementById('qrImage');
    const qrPlaceholder = document.getElementById('qrPlaceholder');
    const lastErrorPanel = document.getElementById('lastErrorPanel');
    const lastErrorText = document.getElementById('lastErrorText');

    // Overview Stats Update
    if (statusText) {
        statusText.textContent = isReconnecting ? 'Connecting' : (hasLinkedDevice ? (isSleeping ? 'Sleeping' : 'Online') : 'Offline');
    }
    if (topPhoneText) topPhoneText.textContent = session.phone || 'None';
    if (statusIndicator) {
        const pings = statusIndicator.querySelectorAll('span');
        pings.forEach(p => {
            p.className = p.className.replace(/bg-\w+-\d+/g, hasLinkedDevice ? (isSleeping || isReconnecting ? 'bg-amber-500' : 'bg-emerald-500') : 'bg-slate-500');
        });
    }

    // Detail Panel Update
    if (statusBadge) {
        statusBadge.textContent = isSleeping && hasLinkedDevice ? 'sleeping' : state;
        statusBadge.className = 'px-2.5 py-1 text-meta font-semibold rounded-full border shadow-sm flex items-center gap-1.5 ' + (hasLinkedDevice ? (isSleeping || isReconnecting ? 'bg-amber-50 text-amber-700 border-amber-200' : 'bg-emerald-50 text-emerald-700 border-emerald-200') : 'bg-slate-100 text-slate-700 border-slate-200');
    }
    
    if (phoneText) phoneText.textContent = session.phone || 'Not connected';
    if (nameText) nameText.textContent = session.pushName || 'Unknown';
    if (profileName) profileName.textContent = session.pushName || 'Connected';
    if (lastConnectedText && session.connected_at) lastConnectedText.textContent = session.connected_at;
    if (lastErrorPanel && lastErrorText) {
        if (session.error) {
            lastErrorText.textContent = session.error;
            lastErrorPanel.classList.remove('hidden');
        } else {
            lastErrorText.textContent = '';
            lastErrorPanel.classList.add('hidden');
        }
    }

    // View Toggles
    if (hasLinkedDevice) {
        if (profileContainer) profileContainer.classList.remove('hidden');
        if (qrContainer) qrContainer.classList.add('hidden');
        
        // Buttons
        if (connectBtn) connectBtn.classList.add('hidden');
        if (disconnectBtn) disconnectBtn.classList.remove('hidden'); if(resetBtn) resetBtn.classList.remove('hidden');
        if (sleepBtn) isSleeping ? sleepBtn.classList.add('hidden') : sleepBtn.classList.remove('hidden');
        if (wakeupBtn) !isSleeping ? wakeupBtn.classList.add('hidden') : wakeupBtn.classList.remove('hidden');

        // Profile Image
        if (profileImage && session.profilePicture) {
            profileImage.src = session.profilePicture;
        } else if (profileImage) {
            profileImage.src = 'https://ui-avatars.com/api/?name=' + encodeURIComponent(session.pushName || 'W') + '&background=0D8ABC&color=fff';
        }

        const pairCodeDisplay = document.getElementById('pairCodeDisplay');
        if (pairCodeDisplay) {
            pairCodeDisplay.classList.add('hidden');
            delete pairCodeDisplay.dataset.sticky;
        }
    } else {
        if (profileContainer) profileContainer.classList.add('hidden');
        if (qrContainer) qrContainer.classList.remove('hidden');
        
        // Buttons
        if (connectBtn) connectBtn.classList.remove('hidden');
        if (disconnectBtn) disconnectBtn.classList.add('hidden');
        if (resetBtn) {
            if (['qr', 'disconnected', 'error', 'connecting', 'idle'].includes(state) || Boolean(session.error) || hasIdentity) {
                resetBtn.classList.remove('hidden');
            } else {
                resetBtn.classList.add('hidden');
            }
        }
        if (sleepBtn) sleepBtn.classList.add('hidden');
        if (wakeupBtn) wakeupBtn.classList.add('hidden');

        // Pairing Code Handling
        const pairCodeDisplay = document.getElementById('pairCodeDisplay');
        const pairCodeValue = document.getElementById('pairCodeValue');
        if (session.pairingCode && pairCodeValue && pairCodeDisplay) {
            pairCodeValue.textContent = session.pairingCode;
            pairCodeDisplay.classList.remove('hidden');
        }

        // QR Code Handling
        if (session.qr && qrImage && qrPlaceholder) {
            qrImage.src = session.qr;
            qrImage.classList.remove('hidden');
            qrImage.style.display = 'block';
            qrPlaceholder.classList.add('hidden');
            qrPlaceholder.style.setProperty('display', 'none', 'important');
        } else if (qrImage && qrPlaceholder) {
            qrImage.classList.add('hidden');
            qrImage.style.setProperty('display', 'none', 'important');
            qrPlaceholder.classList.remove('hidden');
            qrPlaceholder.style.removeProperty('display');
            const span = qrPlaceholder.querySelector('span');
            if (span) {
                if (session.error) {
                    span.textContent = session.error;
                } else if (state === 'connecting' || (state === 'qr' && !session.qr)) {
                    span.textContent = 'Connecting to WhatsApp...';
                } else if (state === 'qr') {
                    span.textContent = 'Waiting for QR code...';
                } else {
                    span.textContent = 'Click Connect to generate QR code';
                }
            }
        }
    }
}

let statusPollSeq = 0;
let statusPollInFlight = false;
async function refreshStatus() {
    if (statusPollInFlight || document.hidden) return;
    statusPollInFlight = true;
    const seq = ++statusPollSeq;
    try {
        const data = await callSession('status');
        if (seq !== statusPollSeq) return;
        renderStatus(data);
    } catch (error) {
        if (statusBadge) {
            statusBadge.textContent = 'worker off';
            statusBadge.className = 'device-state-badge error';
        }
        setDeviceActionMessage(error.message || 'Worker is not reachable.', 'error');
    } finally {
        statusPollInFlight = false;
    }
}

let pendingReauthRetry = null;

function openDeviceReauthModal(retryCallback, initialError = '') {
    const modal = document.getElementById('deviceReauthModal');
    const panel = document.getElementById('deviceReauthPanel');
    const input = document.getElementById('deviceReauthPassword');
    const errEl = document.getElementById('deviceReauthError');
    if (!modal || !panel) return;

    pendingReauthRetry = retryCallback;
    if (errEl) {
        if (initialError) {
            errEl.textContent = initialError;
            errEl.classList.remove('hidden');
        } else {
            errEl.textContent = '';
            errEl.classList.add('hidden');
        }
    }

    modal.classList.remove('hidden');
    requestAnimationFrame(() => {
        modal.classList.remove('opacity-0');
        panel.classList.remove('scale-95', 'opacity-0');
        panel.classList.add('scale-100', 'opacity-100');
        input?.focus();
    });
    if (window.refreshLucideIcons) window.refreshLucideIcons(modal);
}

function closeDeviceReauthModal() {
    const modal = document.getElementById('deviceReauthModal');
    const panel = document.getElementById('deviceReauthPanel');
    const input = document.getElementById('deviceReauthPassword');
    const errEl = document.getElementById('deviceReauthError');
    if (!modal || !panel) return;

    modal.classList.add('opacity-0');
    panel.classList.remove('scale-100', 'opacity-100');
    panel.classList.add('scale-95', 'opacity-0');
    setTimeout(() => {
        modal.classList.add('hidden');
        if (input) input.value = '';
        if (errEl) {
            errEl.textContent = '';
            errEl.classList.add('hidden');
        }
        pendingReauthRetry = null;
    }, 150);
}

function bindDashboardGlobalListeners() {
    if (dashboardGlobalBound) return;
    dashboardGlobalBound = true;

    document.addEventListener('click', (event) => {
        if (event.target.closest('[data-reauth-close]')) {
            closeDeviceReauthModal();
        }
    });

    document.addEventListener('keydown', (event) => {
        const modal = document.getElementById('deviceReauthModal');
        if (event.key === 'Escape' && modal && !modal.classList.contains('hidden')) {
            closeDeviceReauthModal();
        }
    });

    document.addEventListener('click', (event) => {
        const actionButton = event.target.closest('[data-session-action]');
        if (!actionButton) return;

        event.preventDefault();
        const action = actionButton.dataset.sessionAction;
        if (action === 'logout' && actionButton.dataset.confirm && !confirm(actionButton.dataset.confirm)) {
            return;
        }

        const messages = {
            start: 'Generating QR code...',
            logout: 'Logging out device...',
            sleep: 'Putting connection to sleep...',
            wake: 'Waking up connection...',
        };
        runDeviceAction(action, actionButton, messages[action] || 'Updating WhatsApp session...');
    });
}

function bindDevicePageControls() {
    statusBadge = document.querySelector('#statusBadge');
    qrImage = document.querySelector('#qrImage');
    qrPlaceholder = document.querySelector('#qrPlaceholder');
    phoneText = document.querySelector('#phoneText');
    nameText = document.querySelector('#nameText');
    connectBtn = document.querySelector('#connectBtn');
    disconnectBtn = document.querySelector('#disconnectBtn');
    testForm = document.querySelector('#testForm');
    testResult = document.querySelector('#testResult');

    const deviceReauthForm = document.getElementById('deviceReauthForm');
    if (deviceReauthForm && !deviceReauthForm.dataset.wgBound) {
        deviceReauthForm.dataset.wgBound = '1';
        deviceReauthForm.addEventListener('submit', async (event) => {
            event.preventDefault();
            const input = document.getElementById('deviceReauthPassword');
            const submitBtn = document.getElementById('deviceReauthSubmitBtn');
            const errEl = document.getElementById('deviceReauthError');
            const password = input?.value || '';
            if (!password || typeof pendingReauthRetry !== 'function') return;

            if (submitBtn) {
                submitBtn.disabled = true;
                submitBtn.textContent = 'Verifying...';
            }
            if (errEl) errEl.classList.add('hidden');

            try {
                await pendingReauthRetry(password);
                closeDeviceReauthModal();
            } catch (err) {
                if (errEl) {
                    errEl.textContent = err.message || 'Verification failed.';
                    errEl.classList.remove('hidden');
                }
                input?.focus();
                input?.select();
            } finally {
                if (submitBtn) {
                    submitBtn.disabled = false;
                    submitBtn.textContent = 'Confirm & Pair';
                }
            }
        });
    }

    if (testForm && !testForm.dataset.wgBound) {
        testForm.dataset.wgBound = '1';
        testForm.addEventListener('submit', async (event) => {
            event.preventDefault();
            const form = new FormData(testForm);
            testResult.textContent = 'Sending...';

            try {
                const result = await callSession('send-test', {
                    method: 'POST',
                    body: {
                        to: form.get('to'),
                        message: form.get('message'),
                    },
                });
                testResult.textContent = result.ok
                    ? `Message queued as #${result.message_id}. The worker will send it in the background.`
                    : (result.error || 'Message failed.');
            } catch (error) {
                testResult.textContent = 'Could not reach the worker.';
            }
        });
    }

    // Pairing Tabs (QR vs Phone Code)
    const tabQrBtn = document.getElementById('tabQrBtn');
    const tabPairCodeBtn = document.getElementById('tabPairCodeBtn');
    const paneQr = document.getElementById('paneQr');
    const panePairCode = document.getElementById('panePairCode');

    function switchPairingTab(mode) {
        if (!tabQrBtn || !tabPairCodeBtn || !paneQr || !panePairCode) return;
        if (mode === 'code') {
            tabPairCodeBtn.className = 'flex-1 py-1.5 px-3 text-xs font-semibold rounded-lg transition-colors shadow-sm bg-white text-slate-900 flex items-center justify-center gap-1.5';
            tabQrBtn.className = 'flex-1 py-1.5 px-3 text-xs font-semibold rounded-lg transition-colors text-slate-600 hover:text-slate-900 flex items-center justify-center gap-1.5';
            panePairCode.classList.remove('hidden');
            paneQr.classList.add('hidden');
        } else {
            tabQrBtn.className = 'flex-1 py-1.5 px-3 text-xs font-semibold rounded-lg transition-colors shadow-sm bg-white text-slate-900 flex items-center justify-center gap-1.5';
            tabPairCodeBtn.className = 'flex-1 py-1.5 px-3 text-xs font-semibold rounded-lg transition-colors text-slate-600 hover:text-slate-900 flex items-center justify-center gap-1.5';
            paneQr.classList.remove('hidden');
            panePairCode.classList.add('hidden');
        }
        try { localStorage.setItem('wa_pairing_tab', mode); } catch (_) {}
    }

    if (tabQrBtn && tabPairCodeBtn && paneQr && panePairCode && !tabQrBtn.dataset.wgBound) {
        tabQrBtn.dataset.wgBound = '1';
        tabQrBtn.addEventListener('click', () => switchPairingTab('qr'));
        tabPairCodeBtn.addEventListener('click', () => switchPairingTab('code'));
        switchPairingTab('qr');
    }

    // Phone Number Pairing Form Submission
    const pairCodeForm = document.getElementById('pairCodeForm');
    const pairCountryCode = document.getElementById('pairCountryCode');
    const pairPhoneInput = document.getElementById('pairPhoneInput');
    const requestPairCodeBtn = document.getElementById('requestPairCodeBtn');
    const pairCodeBtnSpinner = document.getElementById('pairCodeBtnSpinner');
    const pairCodeBtnText = document.getElementById('pairCodeBtnText');

    if (pairCodeForm && !pairCodeForm.dataset.wgBound) {
        pairCodeForm.dataset.wgBound = '1';
        pairCodeForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            const rawInput = (pairPhoneInput?.value || '').trim();
            const envDial = String(window.AppConfig?.defaultDialCode || '1').replace(/\D/g, '');
            const countryDigits = (pairCountryCode?.value || envDial).replace(/\D/g, '') || envDial;
            let phoneDigits = rawInput.replace(/\D/g, '');

            if (rawInput.startsWith('+')) {
                // User pasted a full international number with '+'
            } else if (phoneDigits.startsWith('00')) {
                phoneDigits = phoneDigits.slice(2);
            } else if (phoneDigits.length === 11 && phoneDigits.startsWith('0')) {
                phoneDigits = countryDigits + phoneDigits.slice(1);
            } else if (phoneDigits.length <= 10) {
                phoneDigits = countryDigits + phoneDigits;
            }

            const cleanPhone = phoneDigits;

            if (!cleanPhone || cleanPhone.length < 8 || cleanPhone.length > 15) {
                const err = 'Please enter a valid phone number (8 to 15 digits with country code).';
                if (typeof window.showToast === 'function') window.showToast(err, 'error');
                else alert(err);
                return;
            }

            if (requestPairCodeBtn) requestPairCodeBtn.disabled = true;
            if (pairCodeBtnSpinner) pairCodeBtnSpinner.classList.remove('hidden');
            if (pairCodeBtnText) pairCodeBtnText.textContent = 'Requesting code...';

            try {
                const res = await callSession('pair-code', {
                    method: 'POST',
                    body: { phone: cleanPhone }
                });

                const code = res.code || res.formattedCode || res.session?.pairingCode;
                const pairCodeValue = document.getElementById('pairCodeValue');
                const pairCodeDisplay = document.getElementById('pairCodeDisplay');

                if (code && pairCodeValue && pairCodeDisplay) {
                    pairCodeValue.textContent = code;
                    pairCodeDisplay.classList.remove('hidden');
                    pairCodeDisplay.dataset.sticky = 'true';
                }

                if (res.session) {
                    renderStatus(res);
                }

                if (typeof window.showToast === 'function') {
                    window.showToast('Pairing code generated! Enter it on WhatsApp on your phone.', 'success');
                }
            } catch (error) {
                const msg = error.message || 'Failed to request pairing code.';
                if (/password|re-auth|confirm/i.test(msg)) {
                    openDeviceReauthModal(async (pw) => {
                        const res = await callSession('pair-code', {
                            method: 'POST',
                            body: { phone: cleanPhone, current_password: pw }
                        });
                        const code = res.code || res.formattedCode || res.session?.pairingCode;
                        const pairCodeValue = document.getElementById('pairCodeValue');
                        const pairCodeDisplay = document.getElementById('pairCodeDisplay');
                        if (code && pairCodeValue && pairCodeDisplay) {
                            pairCodeValue.textContent = code;
                            pairCodeDisplay.classList.remove('hidden');
                            pairCodeDisplay.dataset.sticky = 'true';
                        }
                        if (res.session) renderStatus(res);
                        if (typeof window.showToast === 'function') {
                            window.showToast('Pairing code generated! Enter it on WhatsApp on your phone.', 'success');
                        }
                    });
                    return;
                }
                if (typeof window.showToast === 'function') window.showToast(msg, 'error');
                else alert(msg);
            } finally {
                if (requestPairCodeBtn) requestPairCodeBtn.disabled = false;
                if (pairCodeBtnSpinner) pairCodeBtnSpinner.classList.add('hidden');
                if (pairCodeBtnText) pairCodeBtnText.textContent = 'Request New Code';
            }
        });
    }

    // Copy Pairing Code to Clipboard
    const copyPairCodeBtn = document.getElementById('copyPairCodeBtn');
    const copyIcon = document.getElementById('copyIcon');
    const copiedIcon = document.getElementById('copiedIcon');

    if (copyPairCodeBtn && !copyPairCodeBtn.dataset.wgBound) {
        copyPairCodeBtn.dataset.wgBound = '1';
        copyPairCodeBtn.addEventListener('click', async () => {
            const pairCodeValue = document.getElementById('pairCodeValue');
            const text = (pairCodeValue?.textContent || '').trim().replace(/\s+/g, '');
            if (!text || text === '--------') return;

            try {
                await navigator.clipboard.writeText(text);
                if (copyIcon && copiedIcon) {
                    copyIcon.classList.add('hidden');
                    copiedIcon.classList.remove('hidden');
                    setTimeout(() => {
                        copyIcon.classList.remove('hidden');
                        copiedIcon.classList.add('hidden');
                    }, 2000);
                }
                if (typeof window.showToast === 'function') {
                    window.showToast('Pairing code copied to clipboard!', 'success');
                }
            } catch (_) {
                const temp = document.createElement('textarea');
                temp.value = text;
                document.body.appendChild(temp);
                temp.select();
                document.execCommand('copy');
                document.body.removeChild(temp);
                if (typeof window.showToast === 'function') {
                    window.showToast('Pairing code copied to clipboard!', 'success');
                }
            }
        });
    }

    if (deviceStatusInterval !== null) {
        clearInterval(deviceStatusInterval);
        deviceStatusInterval = null;
    }
    if (statusBadge || document.getElementById('deviceActions') || document.getElementById('qrImage')) {
        refreshStatus();
        deviceStatusInterval = setInterval(() => { if (!document.hidden) refreshStatus(); }, 3000);
    }
}

async function runDeviceAction(action, button, message, overridePassword = '') {
    if (!button) return;
    button.disabled = true;
    setDeviceActionMessage(message);
    try {
        const body = {};
        if (overridePassword) {
            body.current_password = overridePassword;
        }
        const res = await callSession(action, { method: 'POST', body });
        renderStatus(res);
    } catch (error) {
        if (!overridePassword && /password|re-auth|confirm/i.test(error.message || '')) {
            setDeviceActionMessage('');
            openDeviceReauthModal(async (pw) => {
                await callSession(action, { method: 'POST', body: { current_password: pw } }).then(renderStatus);
            });
            return;
        }
        setDeviceActionMessage(error.message || 'Could not update WhatsApp session.', 'error');
    } finally {
        button.disabled = false;
    }
}


// Immediate execution for UI Toggles (since script is at end of body)
const initUIToggles = () => {
    const messageModeSelect = document.querySelector('[data-message-mode-select]');
    if (messageModeSelect) {
        // Trigger initially in case it's not the default
        const initialMode = messageModeSelect.value;
        document.querySelectorAll('[data-message-panel]').forEach((panel) => {
            panel.hidden = panel.getAttribute('data-message-panel') !== initialMode;
        });

        messageModeSelect.addEventListener('change', function(e) {
            const selectedMode = e.target.value;
            document.querySelectorAll('[data-message-panel]').forEach((panel) => {
                panel.hidden = panel.getAttribute('data-message-panel') !== selectedMode;
            });
        });
    }

    const birthdayModeSelect = document.querySelector('[data-birthday-recipient-select]');
    if (birthdayModeSelect) {
        birthdayModeSelect.addEventListener('change', function(e) {
            const selectedMode = e.target.value;
            document.querySelectorAll('[data-birthday-panel]').forEach((panel) => {
                panel.hidden = panel.getAttribute('data-birthday-panel') !== selectedMode;
            });
        });
    }
};


const initRichTextEditor = () => {
    if (typeof window !== 'undefined' && window.WaStudio && typeof window.WaStudio.initAll === 'function') {
        window.WaStudio.initAll();
        return;
    }
    const editors = document.querySelectorAll('textarea.wa-editor');
    
    editors.forEach(textarea => {
        if (textarea.dataset.initialized) return;
        textarea.dataset.initialized = 'true';
        
        // Create wrapper
        const wrapper = document.createElement('div');
        wrapper.className = 'wa-editor-wrapper bg-white border border-slate-200 rounded-lg shadow-sm focus-within:ring-2 focus-within:ring-brand-wa_light/20 focus-within:border-brand-wa_med overflow-hidden transition-colors flex flex-col';
        
        // Ensure textarea has no borders and no ring so it blends with wrapper
        textarea.classList.remove('border', 'border-slate-200', 'rounded-lg', 'focus:ring-2', 'focus:ring-brand-wa_light/20', 'focus:border-brand-wa_med', 'shadow-sm');
        textarea.classList.add('border-0', 'focus:ring-0', 'resize-y', 'flex-1', 'min-h-[100px]');
        if(textarea.classList.contains('mb-6')) {
            wrapper.classList.add('mb-6');
            textarea.classList.remove('mb-6');
        }

        textarea.parentNode.insertBefore(wrapper, textarea);
        
        // Create toolbar
        const toolbar = document.createElement('div');
        toolbar.className = 'wa-toolbar bg-slate-50 border-b border-slate-100 px-2 py-1.5 flex flex-wrap items-center gap-1';
        
        const presets = textarea.dataset.presets ? JSON.parse(textarea.dataset.presets) : [];
        
        // Format buttons
        const formats = [
            { id: 'bold', icon: 'B', tag: '*', title: 'Bold' },
            { id: 'italic', icon: 'I', tag: '_', title: 'Italic' },
            { id: 'strike', icon: 'S', tag: '~', title: 'Strikethrough' },
            { id: 'code', icon: '&lt;&gt;', tag: '`', title: 'Monospace' }
        ];
        
        formats.forEach(f => {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'w-7 h-7 rounded flex items-center justify-center text-slate-600 hover:bg-slate-200 hover:text-slate-900 transition-colors font-bold text-body-sm';
            if (f.id === 'italic') btn.className += ' italic';
            if (f.id === 'strike') btn.className += ' line-through';
            if (f.id === 'code') btn.className += ' font-mono text-meta';
            
            btn.innerHTML = f.icon;
            btn.title = f.title;
            
            btn.addEventListener('click', () => {
                if (window.WaStudio && typeof window.WaStudio.wrapSelection === 'function') {
                    window.WaStudio.wrapSelection(textarea, f.tag, f.tag, f.title.toLowerCase());
                } else {
                    const start = textarea.selectionStart;
                    const end = textarea.selectionEnd;
                    const selected = textarea.value.substring(start, end);
                    
                    const before = textarea.value.substring(0, start);
                    const after = textarea.value.substring(end);
                    
                    textarea.value = before + f.tag + selected + f.tag + after;
                    textarea.focus();
                    
                    // Reposition cursor inside tags
                    const newPos = start + f.tag.length + selected.length;
                    textarea.setSelectionRange(newPos, newPos);
                }
            });
            
            toolbar.appendChild(btn);
        });
        
        // Add divider if we have presets
        if (presets.length > 0) {
            const div = document.createElement('div');
            div.className = 'w-px h-4 bg-slate-300 mx-1';
            toolbar.appendChild(div);
            
            presets.forEach(p => {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'px-2 py-1 rounded text-meta font-semibold text-indigo-700 bg-indigo-50 border border-indigo-200 shadow-sm hover:bg-indigo-100 hover:text-indigo-800 transition-colors';
                btn.textContent = p;
                btn.title = 'Insert ' + p;
                
                btn.addEventListener('click', () => {
                    if (window.WaStudio && typeof window.WaStudio.insertToken === 'function') {
                        window.WaStudio.insertToken(textarea, p);
                    } else {
                        const start = textarea.selectionStart;
                        const end = textarea.selectionEnd;
                        const before = textarea.value.substring(0, start);
                        const after = textarea.value.substring(end);
                        
                        textarea.value = before + p + after;
                        textarea.focus();
                        const newPos = start + p.length;
                        textarea.setSelectionRange(newPos, newPos);
                    }
                });
                
                toolbar.appendChild(btn);
            });
        }
        
        // Bind keyboard shortcuts from WaStudio
        if (window.WaStudio && typeof window.WaStudio.bindShortcuts === 'function') {
            window.WaStudio.bindShortcuts(textarea);
        }
        
        wrapper.appendChild(toolbar);
        wrapper.appendChild(textarea);
    });
};


function insertFormatting(textarea, prefix, suffix) {
    textarea.focus();
    const start = textarea.selectionStart;
    const end = textarea.selectionEnd;
    const text = textarea.value;
    
    if (start !== end) {
        // Text is selected, wrap it
        const selected = text.substring(start, end);
        const before = text.substring(0, start);
        const after = text.substring(end);
        textarea.value = before + prefix + selected + suffix + after;
        textarea.selectionStart = start + prefix.length;
        textarea.selectionEnd = end + prefix.length;
    } else {
        // No text selected, insert prefix and suffix and place cursor between them
        const before = text.substring(0, start);
        const after = text.substring(start);
        textarea.value = before + prefix + suffix + after;
        textarea.selectionStart = textarea.selectionEnd = start + prefix.length;
    }
    
    // trigger input event so frameworks/alpine know
    textarea.dispatchEvent(new Event('input'));
}

function insertTextAtCursor(textarea, insertText) {
    textarea.focus();
    const start = textarea.selectionStart;
    const end = textarea.selectionEnd;
    const text = textarea.value;
    const before = text.substring(0, start);
    const after = text.substring(end);
    
    textarea.value = before + insertText + after;
    textarea.selectionStart = textarea.selectionEnd = start + insertText.length;
    textarea.dispatchEvent(new Event('input'));
}


const sleepBtn = document.getElementById('sleepBtn');
const wakeupBtn = document.getElementById('wakeupBtn');

const resetBtn = document.getElementById('resetBtn');



// Animated Toast UI (delegates to shared WGCore engine)
window.showToast = function(message, type = 'error') {
    if (window.WGCore && typeof window.WGCore.showToast === 'function') {
        return window.WGCore.showToast(message, type);
    }
};

// Replace old alert with toast for phone validation
const initPhoneInputs = () => {
    const phoneInputs = document.querySelectorAll('input[name="manual_number"], input[name="phone"], input[name="recipient_phone"]');
    if (phoneInputs.length === 0 || typeof window.intlTelInput !== 'function') return;

    let defaultCountry = (window.AppConfig?.defaultCountryCode || "in").toLowerCase();
    
    // If the user provided a numeric dial code (like '91' instead of 'in')
    if (/^\d+$/.test(defaultCountry)) {
        if (typeof window.intlTelInputGlobals !== 'undefined') {
            const countries = window.intlTelInputGlobals.getCountryData();
            const match = countries.find(c => c.dialCode === defaultCountry);
            if (match) defaultCountry = match.iso2;
        } else {
            // Fallback common mappings if globals not available
            const map = { '91': 'in', '1': 'us', '44': 'gb', '61': 'au', '971': 'ae', '92': 'pk' };
            defaultCountry = map[defaultCountry] || 'in';
        }
    }

    phoneInputs.forEach(input => {
        if (input._iti || input.dataset.wgItiBound) return;
        input.dataset.wgItiBound = '1';
        const iti = window.intlTelInput(input, {
            initialCountry: defaultCountry, 
            utilsScript: "https://cdn.jsdelivr.net/npm/intl-tel-input@23.0.10/build/js/utils.js",
            separateDialCode: true,
            nationalMode: true
        });
        input._iti = iti;

        const form = input.closest('form');
        if (form) {
            form.addEventListener('submit', function(e) {
                if (input.value.trim() !== '' && input.offsetParent !== null) {
                    if (!iti.isValidNumber()) {
                        e.preventDefault();
                        const errorMap = ["Invalid number", "Invalid country code", "Too short", "Too long", "Invalid number"];
                        const errorCode = iti.getValidationError();
                        window.showToast("Phone number error: " + (errorMap[errorCode] || "Invalid number"), "error");
                        input.focus();
                        return false;
                    }
                    input.value = iti.getNumber();
                }
            });
        }
    });
};

const bindComposeForm = () => {
    const composeForm = document.querySelector('form[action*="message-send"]');
    if (!composeForm || composeForm.dataset.wgBound) return;
    composeForm.dataset.wgBound = '1';
    composeForm.addEventListener('submit', async (e) => {
        if (e.defaultPrevented) return;
        
        const recipientMode = composeForm.querySelector('[name="recipient_mode"]')?.value;
        if (recipientMode === 'number') {
            const manualInput = composeForm.querySelector('input[name="manual_number"]');
            if (manualInput && manualInput.value.trim() !== '') {
                if (manualInput._iti) {
                    if (!manualInput._iti.isValidNumber()) {
                        const errorMap = ["Invalid number", "Invalid country code", "Too short", "Too long", "Invalid number"];
                        const errorCode = manualInput._iti.getValidationError();
                        window.showToast("Phone number error: " + (errorMap[errorCode] || "Invalid number"), "error");
                        manualInput.focus();
                        e.preventDefault();
                        return;
                    }
                    manualInput.value = manualInput._iti.getNumber();
                }
            }
        }

        const msgVal = composeForm.querySelector('[name="message"]')?.value?.trim();
        const fileInput = composeForm.querySelector('#messageAttachment');
        const hasFiles = fileInput && fileInput.files && fileInput.files.length > 0;
        if (!msgVal && !hasFiles) {
            window.showToast("Please enter a message or attach at least one file.", "error");
            return;
        }

        e.preventDefault();
        
        const submitBtn = composeForm.querySelector('button[type="submit"]');
        const originalText = submitBtn.innerHTML;
        
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<svg class="animate-spin -ml-1 mr-2 w-4 h-4 text-white inline" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path></svg> Queuing...';
        
        try {
            const formData = new FormData(composeForm);
            
            const response = await fetch(composeForm.action, {
                method: 'POST',
                body: formData,
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                }
            });
            
            const result = await parseJsonSafe(response);
            
            if (response.ok && result.ok) {
                window.showToast(result.message || 'Message successfully queued!', 'success');
                composeForm.reset();
                const status = document.getElementById('attachmentStatus'); if (status) status.textContent = 'No file selected';
                const editor = composeForm.querySelector('textarea.wa-editor');
                if(editor) editor.value = '';
            } else {
                window.showToast(result.error || 'Failed to queue message.', 'error');
            }
        } catch (error) {
            window.showToast('Network error while queueing message.', 'error');
        } finally {
            submitBtn.disabled = false;
            submitBtn.innerHTML = originalText;
        }
    });
};
// Initialize all features safely
const initAttachmentUI = () => {
    const input = document.getElementById('messageAttachment');
    const status = document.getElementById('attachmentStatus');
    if (input && status) {
        input.addEventListener('change', function() {
            if (this.files && this.files.length > 0) {
                if (this.files.length === 1) {
                    status.textContent = this.files[0].name;
                } else {
                    const names = Array.from(this.files).map(f => f.name).slice(0, 2).join(', ');
                    status.textContent = `${this.files.length} files: ${names}` + (this.files.length > 2 ? '…' : '');
                }
            } else {
                status.textContent = 'No file selected';
            }
        });
    }
};

// Prevent virtual keyboard from shifting the website header/layout upwards on mobile
const initMobileViewportKeyboardHandler = () => {
    const resetWindowScroll = () => {
        if (window.scrollY !== 0) {
            window.scrollTo(0, 0);
        }
    };

    if (window.visualViewport) {
        window.visualViewport.addEventListener('resize', resetWindowScroll);
        window.visualViewport.addEventListener('scroll', resetWindowScroll);
    }

    window.addEventListener('scroll', resetWindowScroll, { passive: true });

    // When focusing input/textarea on mobile, ensure smooth containment inside workspace
    document.addEventListener('focusin', (e) => {
        if (['INPUT', 'TEXTAREA', 'SELECT'].includes(e.target.tagName)) {
            setTimeout(() => {
                resetWindowScroll();
                const workspace = document.getElementById('workspaceContent') || e.target.closest('.overflow-auto') || e.target.closest('.overflow-y-auto');
                if (workspace && typeof e.target.scrollIntoView === 'function') {
                    e.target.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                }
            }, 120);
        }
    });

    document.addEventListener('focusout', (e) => {
        if (['INPUT', 'TEXTAREA', 'SELECT'].includes(e.target.tagName)) {
            setTimeout(resetWindowScroll, 80);
        }
    });
};
// Queue Live Polling (Real-time updates without page reload)
const initQueueLivePolling = () => {
    const tableBody = document.getElementById('liveQueueTable');
    const recentBody = document.getElementById('recentQueueTable');
    if (!tableBody && !recentBody) return;

    const queuedBadge = document.getElementById('liveQueuedCount');
    const processingBadge = document.getElementById('liveProcessingCount');
    const failedBadge = document.getElementById('liveQueueFailedCount');

    const statusColors = {
        'queued': 'bg-slate-100 text-slate-700 border-slate-200',
        'processing': 'bg-blue-50 text-blue-700 border-blue-200',
        'sent': 'bg-emerald-50 text-emerald-700 border-emerald-200',
        'delivered': 'bg-teal-50 text-teal-700 border-teal-200',
        'read': 'bg-slate-50 text-slate-600 border-slate-200',
        'failed': 'bg-rose-50 text-rose-700 border-rose-200',
        'cancelled': 'bg-orange-50 text-orange-700 border-orange-200'
    };
    const dotColors = {
        'queued': 'bg-slate-500',
        'processing': 'bg-blue-500 animate-pulse',
        'sent': 'bg-emerald-500',
        'delivered': 'bg-teal-500',
        'read': 'bg-slate-600',
        'failed': 'bg-rose-500',
        'cancelled': 'bg-orange-500'
    };

    if (queuePollTimer !== null) {
        clearTimeout(queuePollTimer);
        queuePollTimer = null;
    }
    const myGen = ++queuePollGen;
    let isPolling = false;
    let queuePollSeq = 0;
    let queuePollFailures = 0;
    const staleEl = document.getElementById('queueStaleIndicator');
    const setQueueStale = (stale) => {
        if (staleEl) {
            staleEl.classList.toggle('hidden', !stale);
            staleEl.textContent = stale ? 'Reconnecting…' : '';
        }
        (tableBody || recentBody)?.classList.toggle('wg-stale', stale);
    };

    const esc = (window.WGCore && window.WGCore.escapeHtml) || (s => String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;'));

    const updateQueue = async () => {
        if (myGen !== queuePollGen) return;
        if (isPolling || document.hidden) {
            if (myGen === queuePollGen) {
                queuePollTimer = setTimeout(updateQueue, 3000);
            }
            return;
        }
        isPolling = true;
        const seq = ++queuePollSeq;

        try {
            const urlParams = new URLSearchParams(window.location.search);
            const currentPage = urlParams.get('p') || '1';
            const statusParam = urlParams.get('status') || 'all';
            const searchParam = urlParams.get('q') || '';

            const queueRel = `session.php?action=queue-status&p=${encodeURIComponent(currentPage)}&status=${encodeURIComponent(statusParam)}&q=${encodeURIComponent(searchParam)}`;
            const queueUrl = (window.WGCore && typeof window.WGCore.url === 'function')
                ? window.WGCore.url(queueRel)
                : queueRel;
            const res = await fetch(queueUrl, {
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                }
            });
            if (myGen !== queuePollGen || seq !== queuePollSeq) return;
            if (!res.ok) throw new Error('queue poll failed');

            const data = await parseJsonSafe(res);
            if (myGen !== queuePollGen || seq !== queuePollSeq) return;
            if (!data.ok) throw new Error('queue poll failed');
            queuePollFailures = 0;
            setQueueStale(false);

            // Update counter badges
            if (queuedBadge && data.stats) queuedBadge.textContent = data.stats.queued;
            if (processingBadge && data.stats) processingBadge.textContent = data.stats.processing;
            if (failedBadge && data.stats) failedBadge.textContent = data.stats.failed;

            // Update full queue table (rows must mirror server-rendered
            // queue.php rows exactly: 6 cells incl. Timestamp, same classes/hooks)
            if (tableBody) {
                const noFilterRow = '<tr id="noQueueFilterRow" class="hidden whitespace-normal"><td colspan="6" class="px-5 py-8 text-center text-xs text-slate-500">No messages match your filter.</td></tr>';
                if (!data.messages || data.messages.length === 0) {
                    tableBody.innerHTML = '<tr class="whitespace-normal"><td colspan="6" class="px-5 py-10 text-center text-xs text-slate-500"><p class="font-semibold text-slate-700">No messages match this filter</p><p class="text-meta text-slate-500 mt-1">Try a different status or search.</p></td></tr>' + noFilterRow;
                } else {
                    const rowsHtml = data.messages.map(msg => {
                        const sc = statusColors[msg.status] || 'bg-slate-100 text-slate-700 border-slate-200';
                        const dc = dotColors[msg.status] || 'bg-slate-500';
                        const rawStatus = String(msg.status || '');
                        const capStatus = esc(rawStatus ? (rawStatus.charAt(0).toUpperCase() + rawStatus.slice(1)) : '');
                        const recipientText = String(msg.normalized_recipient || msg.recipient || '');
                        const safeRecipient = esc(recipientText);
                        const safeBody = esc(msg.body || '');
                        const safeId = Number(msg.id) || 0;
                        const searchText = esc((recipientText + ' ' + (msg.body || '')).toLowerCase());
                        const modalItem = esc(JSON.stringify({
                            id: safeId,
                            recipient: recipientText,
                            status: rawStatus,
                            status_label: rawStatus ? (rawStatus.charAt(0).toUpperCase() + rawStatus.slice(1)) : '',
                            attempts: Number(msg.attempts) || 0,
                            max_attempts: Number(msg.max_attempts) || 0,
                            message_type: String(msg.message_type || 'text'),
                            body: String(msg.body || ''),
                            error_message: String(msg.error_message || ''),
                            created_at: String(msg.created_at_display || msg.created_at || '')
                        }));

                        return `<tr id="queueRow-${safeId}" class="queue-row hover:bg-slate-50/70 transition-colors" data-status="${esc(rawStatus)}" data-search="${searchText}">
                            <td class="px-4 py-2.5 text-xs font-mono text-slate-500 tabular-nums">#${safeId}</td>
                            <td class="px-4 py-2.5 text-xs font-mono font-medium text-slate-900 tabular-nums truncate">${safeRecipient}</td>
                            <td class="queue-status-cell px-4 py-2.5">
                                <span class="px-2 py-0.5 text-meta font-semibold rounded border inline-flex items-center gap-1.5 ${sc}">
                                    <span class="w-1.5 h-1.5 rounded-full ${dc}"></span>
                                    ${capStatus}
                                </span>
                            </td>
                            <td class="px-4 py-2.5 text-xs text-slate-600">
                                <div class="truncate" title="${safeBody}">${safeBody}</div>
                            </td>
                            <td class="px-4 py-2.5 text-xs font-mono text-slate-500 tabular-nums whitespace-nowrap">${esc(msg.created_at_display || '')}</td>
                            <td class="px-4 py-2.5 text-right">
                                <button type="button" class="queue-view-btn inline-flex items-center gap-1 px-2.5 py-1 text-meta font-medium text-slate-700 bg-white border border-slate-300 rounded-md hover:bg-slate-50 transition-colors cursor-pointer" data-item="${modalItem}" onclick="openQueueDetailModal(JSON.parse(this.dataset.item))">
                                    <i data-lucide="eye" class="w-3 h-3 text-slate-500"></i>
                                    <span>View</span>
                                </button>
                            </td>
                        </tr>`;
                    }).join('');

                    tableBody.innerHTML = rowsHtml + noFilterRow;
                }
                if (typeof filterQueueRows === 'function') filterQueueRows();
                if (window.refreshLucideIcons) window.refreshLucideIcons(tableBody);
            }

            // Update dashboard recent activity table
            if (recentBody) {
                if (!data.messages || data.messages.length === 0) {
                    recentBody.innerHTML = '<tr><td colspan="5" class="px-5 py-8 text-center text-slate-500">No messages have been queued yet.</td></tr>';
                } else {
                    recentBody.innerHTML = data.messages.slice(0, 8).map(msg => {
                        const rawStatus = String(msg.status || '');
                        let badge = '';
                        if (rawStatus === 'sent') {
                            badge = '<span class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded text-meta font-semibold bg-emerald-50 text-emerald-800 border border-emerald-200/70 shadow-subtle font-mono"><span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span> Sent</span>';
                        } else if (rawStatus === 'failed') {
                            badge = '<span class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded text-meta font-semibold bg-rose-50 text-rose-800 border border-rose-200/70 shadow-subtle font-mono"><span class="w-1.5 h-1.5 rounded-full bg-rose-500"></span> Failed</span>';
                        } else if (rawStatus === 'queued' || rawStatus === 'processing') {
                            badge = '<span class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded text-meta font-semibold bg-amber-50 text-amber-800 border border-amber-200/70 shadow-subtle font-mono"><span class="w-1.5 h-1.5 rounded-full bg-amber-500"></span> Pending</span>';
                        } else {
                            const safeStatus = esc(rawStatus ? (rawStatus.charAt(0).toUpperCase() + rawStatus.slice(1)) : '');
                            badge = `<span class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded text-meta font-semibold bg-slate-100 text-slate-700 border border-slate-200/70 shadow-subtle font-mono"><span class="w-1.5 h-1.5 rounded-full bg-slate-400"></span> ${safeStatus}</span>`;
                        }
                        const safeRecipient = esc(msg.recipient || '');
                        const safeBody = esc(msg.body || '');
                        const previewBody = safeBody.length > 48 ? safeBody.substring(0, 48) + '...' : safeBody;
                        const time = esc(msg.created_time_display || '');

                        return `<tr class="hover:bg-slate-50/70 transition-colors group cursor-default">
                            <td class="px-5 py-2.5">${badge}</td>
                            <td class="px-5 py-2.5"><div class="flex items-center gap-2"><span class="text-[9px] font-bold font-mono text-slate-500 bg-slate-100 px-1.5 py-0.5 rounded border border-slate-200/70">POST</span><span class="font-mono text-slate-700 text-meta">/api/send.php</span></div></td>
                            <td class="px-5 py-2.5 text-slate-800 font-mono text-xs tabular-nums font-medium">${safeRecipient}</td>
                            <td class="px-5 py-2.5 text-slate-600 hidden sm:table-cell font-normal truncate max-w-xs text-xs">${previewBody}</td>
                            <td class="px-5 py-2.5 text-right text-slate-500 font-mono text-meta tabular-nums group-hover:text-slate-600 transition-colors">${time}</td>
                        </tr>`;
                    }).join('');
                }
            }
        } catch (err) {
            queuePollFailures += 1;
            if (queuePollFailures >= 2) setQueueStale(true);
        } finally {
            isPolling = false;
            if (myGen === queuePollGen) {
                // Backoff on failure (3s -> 6s -> 12s -> 24s cap), pause hidden.
                const delay = Math.min(24000, 3000 * (2 ** Math.min(queuePollFailures, 3)));
                queuePollTimer = setTimeout(updateQueue, delay);
            }
        }
    };

    queuePollTimer = setTimeout(updateQueue, 3000);
};


// Shared search-and-select (recipient pickers): realtime debounced search,
// keyboard-accessible listbox, DP/initials results. The underlying <select>
// stays the submitted field (no-JS fallback); contacts search server-side
// (tenant-scoped, bounded limit), groups filter their bounded option list.
const initSearchSelects = () => {
    document.querySelectorAll('[data-search-select]').forEach((wrap) => {
        const input = wrap.querySelector('input[type="search"]');
        const select = wrap.querySelector('select');
        const list = wrap.querySelector('[role="listbox"]');
        if (!input || !select || !list) return;
        const apiUrl = wrap.getAttribute('data-api-url') || '';
        // Progressive enhancement: the search input replaces the select
        // visually; the select stays the submitted field (value synced on
        // choose) but is hidden so only one recipient field shows. Without
        // JS the input stays hidden and the select is the fallback.
        input.classList.remove('hidden');
        input.classList.add('block');
        const selectWrap = select.parentElement;
        if (selectWrap && selectWrap !== wrap) selectWrap.classList.add('hidden');
        select.classList.add('hidden');
        select.setAttribute('aria-hidden', 'true');
        select.tabIndex = -1;
        wrap.setAttribute('data-search-select-enhanced', 'true');
        let activeIndex = -1;
        let timer = null;
        let seq = 0;

        const initials = (name) => (name || '?').trim().split(/\s+/).slice(0, 2).map((w) => w[0] || '').join('').toUpperCase() || '?';
        const options = () => Array.from(select.options).filter((o) => o.value !== '');
        const close = () => { list.classList.add('hidden'); input.setAttribute('aria-expanded', 'false'); activeIndex = -1; };
        const selectedOption = () => options().find((o) => o.value === select.value) || null;
        const selectedLabel = () => {
            const option = selectedOption();
            if (!option) return '';
            const name = option.dataset.name || option.textContent.trim();
            const sub = option.dataset.sub || '';
            return sub ? name + ' \u00b7 ' + sub : name;
        };
        // Show the chosen recipient in the search field itself.
        const syncInput = () => { input.value = selectedLabel(); };
        const query = () => {
            const value = input.value.trim();
            return value === selectedLabel() ? '' : value;
        };
        const choose = (option) => {
            select.value = option.value;
            syncInput();
            select.dispatchEvent(new Event('change', { bubbles: true }));
            close();
        };
        const render = (items) => {
            list.innerHTML = '';
            activeIndex = -1;
            if (!items.length) {
                const li = document.createElement('li');
                li.className = 'px-3 py-2.5 text-xs text-slate-500';
                li.textContent = 'No matches found';
                list.appendChild(li);
            }
            items.slice(0, 20).forEach((option) => {
                const name = option.dataset.name || option.textContent;
                const sub = option.dataset.sub || '';
                const dp = option.dataset.dp || '';
                const li = document.createElement('li');
                li.setAttribute('role', 'option');
                li.setAttribute('aria-selected', option.value === select.value ? 'true' : 'false');
                li.className = 'flex items-center gap-2.5 px-3 py-2 cursor-pointer hover:bg-emerald-50' + (option.value === select.value ? ' bg-emerald-50' : '');
                const avatar = document.createElement('span');
                avatar.className = 'relative w-7 h-7 rounded-full bg-emerald-100 text-emerald-800 border border-emerald-200 flex items-center justify-center font-bold text-meta shrink-0 overflow-hidden';
                avatar.textContent = initials(name);
                if (/^https:\/\/[^/]+\.whatsapp\.net\//.test(dp)) {
                    const img = document.createElement('img');
                    img.src = dp; img.alt = ''; img.width = 28; img.height = 28;
                    img.loading = 'lazy'; img.decoding = 'async'; img.referrerPolicy = 'no-referrer';
                    img.className = 'absolute inset-0 w-full h-full object-cover';
                    img.onerror = () => img.remove();
                    avatar.appendChild(img);
                }
                const text = document.createElement('span');
                text.className = 'min-w-0 flex-1';
                const nameEl = document.createElement('span');
                nameEl.className = 'block text-xs font-semibold text-slate-900 truncate';
                nameEl.textContent = name;
                const subEl = document.createElement('span');
                subEl.className = 'block text-meta font-mono text-slate-500 truncate';
                subEl.textContent = sub;
                text.append(nameEl, subEl);
                li.append(avatar, text);
                li.addEventListener('mousedown', (e) => { e.preventDefault(); choose(option); });
                list.appendChild(li);
            });
            list.classList.remove('hidden');
            input.setAttribute('aria-expanded', 'true');
        };
        const localFilter = () => {
            const q = query().toLowerCase();
            render(options().filter((o) => !q || (o.dataset.name || '').toLowerCase().includes(q) || (o.dataset.sub || '').toLowerCase().includes(q)));
        };
        const serverSearch = async () => {
            const mySeq = ++seq;
            try {
                const res = await fetch(apiUrl + '?limit=20&q=' + encodeURIComponent(query()), { headers: { 'Accept': 'application/json' } });
                const data = await res.json();
                if (mySeq !== seq || !data || !Array.isArray(data.contacts)) return;
                const keepValue = select.value;
                const keepOption = options().find((o) => o.value === keepValue);
                select.innerHTML = '<option value="">Choose a recipient</option>';
                data.contacts.forEach((c) => {
                    const o = document.createElement('option');
                    o.value = String(c.id);
                    o.dataset.name = c.name || '';
                    o.dataset.sub = c.phone || '';
                    o.dataset.dp = c.profile_picture_url || '';
                    o.textContent = (c.name || '') + ' · ' + (c.phone || '');
                    select.appendChild(o);
                });
                if (keepValue && !options().some((o) => o.value === keepValue) && keepOption) select.appendChild(keepOption);
                select.value = keepValue;
                render(options());
            } catch (e) { localFilter(); }
        };
        input.addEventListener('input', () => {
            if (input.value.trim() === '' && select.value !== '') {
                select.value = '';
                select.dispatchEvent(new Event('change', { bubbles: true }));
            }
            clearTimeout(timer);
            timer = setTimeout(apiUrl ? serverSearch : localFilter, 250);
        });
        input.addEventListener('focus', () => { input.select(); localFilter(); });
        input.addEventListener('blur', () => setTimeout(() => { close(); syncInput(); }, 150));
        select.addEventListener('change', syncInput);
        syncInput();
        input.addEventListener('keydown', (e) => {
            const items = Array.from(list.querySelectorAll('[role="option"]'));
            if (e.key === 'Escape') { close(); return; }
            if (!items.length) return;
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                activeIndex = e.key === 'ArrowDown'
                    ? Math.min(activeIndex + 1, items.length - 1)
                    : Math.max(activeIndex - 1, 0);
                items.forEach((li, i) => li.classList.toggle('bg-emerald-50', i === activeIndex));
                items[activeIndex]?.scrollIntoView({ block: 'nearest' });
            } else if (e.key === 'Enter' && activeIndex >= 0) {
                e.preventDefault();
                items[activeIndex].dispatchEvent(new Event('mousedown'));
            }
        });
    });
};

const teardownDashboardPage = () => {
    statusPollSeq += 1;
    statusPollInFlight = false;
    if (deviceStatusInterval !== null) {
        clearInterval(deviceStatusInterval);
        deviceStatusInterval = null;
    }
    queuePollGen += 1;
    if (queuePollTimer !== null) {
        clearTimeout(queuePollTimer);
        queuePollTimer = null;
    }
};

const runInits = () => {
    bindDashboardGlobalListeners();
    if (!window.__wgMobileViewportBound) {
        window.__wgMobileViewportBound = true;
        if (typeof initMobileViewportKeyboardHandler === 'function') initMobileViewportKeyboardHandler();
    }
    teardownDashboardPage();
    if (typeof bindDevicePageControls === 'function') bindDevicePageControls();
    if (typeof bindComposeForm === 'function') bindComposeForm();
    if (typeof initAttachmentUI === 'function') initAttachmentUI();
    if (typeof initUIToggles === 'function') initUIToggles();
    if (typeof initSearchSelects === 'function') initSearchSelects();
    if (typeof initPhoneInputs === 'function') initPhoneInputs();
    if (typeof initRichTextEditor === 'function') initRichTextEditor();
    if (typeof initQueueLivePolling === 'function') initQueueLivePolling();
    if (window.WGNavShell && typeof window.WGNavShell.registerCleanup === 'function') {
        window.WGNavShell.registerCleanup(teardownDashboardPage);
    }
};

window.WGDashboard = {
    init: runInits,
    teardown: teardownDashboardPage,
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', runInits);
} else {
    runInits();
}
