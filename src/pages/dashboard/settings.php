<?php

declare(strict_types=1);

/**
 * Settings & Security View Partial
 *
 * Unified hub for session persistence drivers, auto-sleep lifecycle,
 * account credentials, two-factor authentication, and OAuth single sign-on.
 */
?>

<div class="space-y-5">
    <!-- Page Header -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pb-3 border-b border-slate-200 mb-5">
        <div>
            <h1 class="text-xl sm:text-2xl font-bold text-slate-900 tracking-tight">Settings & Security</h1>
            <p class="text-body-sm text-slate-500 mt-0.5 font-medium">Manage session storage, connection sleep, login credentials, and two-factor authentication.</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-meta font-semibold bg-white text-slate-700 border border-slate-200 shadow-subtle">
                <span class="w-1.5 h-1.5 rounded-full <?= $deviceConnected ? 'bg-emerald-500' : 'bg-slate-400' ?>"></span>
                <?= $deviceConnected ? 'WhatsApp Connected (' . e($devicePhone ?? 'Online') . ')' : 'WhatsApp Disconnected' ?>
            </span>
            <a href="<?= e(base_url('index.php?page=audit')) ?>" class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-meta font-semibold bg-white text-slate-700 border border-slate-200 shadow-subtle hover:bg-slate-50 transition-colors">
                <svg class="w-3.5 h-3.5 text-slate-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                Audit Logs
            </a>
        </div>
    </div>

    <!-- Navigation Tabs -->
    <div class="border-b border-slate-200">
        <nav class="-mb-px flex space-x-6 overflow-x-auto whitespace-nowrap" aria-label="Settings Tabs" role="tablist">
            <a href="<?= e(base_url('index.php?page=settings&tab=session')) ?>"
               id="settingsTabLink_session"
               data-settings-tab="session"
               role="tab"
               aria-controls="settingsTabPanel_session"
               aria-selected="<?= $activeTab === 'session' ? 'true' : 'false' ?>"
               class="settings-tab-btn inline-flex items-center gap-2 py-2.5 px-1 border-b-2 text-xs sm:text-sm font-semibold transition-colors <?= $activeTab === 'session' ? 'border-slate-900 text-slate-900' : 'border-transparent text-slate-500 hover:text-slate-700 hover:border-slate-300' ?>">
                <svg class="settings-tab-icon w-4 h-4 <?= $activeTab === 'session' ? 'text-slate-900' : 'text-slate-500' ?>" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 7v10c0 2 1.5 3 3.5 3h9c2 0 3.5-1 3.5-3V7c0-2-1.5-3-3.5-3h-9C5.5 4 4 5 4 7zm0 4h16M8 15h.01"></path>
                </svg>
                Session & Storage
                <span id="settingsTabStorageBadge" class="ml-1 px-1.5 py-0.5 text-meta font-bold rounded-full <?= $storageDriver === 'database_encrypted' ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-50 text-slate-600' ?>">
                    <?= $storageDriver === 'database_encrypted' ? 'Database' : 'Disk' ?>
                </span>
            </a>

            <a href="<?= e(base_url('index.php?page=settings&tab=security')) ?>"
               id="settingsTabLink_security"
               data-settings-tab="security"
               role="tab"
               aria-controls="settingsTabPanel_security"
               aria-selected="<?= $activeTab === 'security' ? 'true' : 'false' ?>"
               class="settings-tab-btn inline-flex items-center gap-2 py-2.5 px-1 border-b-2 text-xs sm:text-sm font-semibold transition-colors <?= $activeTab === 'security' ? 'border-slate-900 text-slate-900' : 'border-transparent text-slate-500 hover:text-slate-700 hover:border-slate-300' ?>">
                <svg class="settings-tab-icon w-4 h-4 <?= $activeTab === 'security' ? 'text-slate-900' : 'text-slate-500' ?>" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"></path>
                </svg>
                Account Security
                <?php if ($isTotpEnabled): ?>
                    <span class="ml-1 px-1.5 py-0.5 text-meta font-bold rounded-full bg-emerald-50 text-emerald-700">2FA Active</span>
                <?php else: ?>
                    <span class="ml-1 px-1.5 py-0.5 text-meta font-bold rounded-full bg-amber-50 text-amber-700">2FA Off</span>
                <?php endif; ?>
            </a>
        </nav>
    </div>

    <!-- ==================================================================== -->
    <!-- TAB 1: SESSION & STORAGE ENGINE                                     -->
    <!-- ==================================================================== -->
    <div id="settingsTabPanel_session" role="tabpanel" aria-labelledby="settingsTabLink_session" class="space-y-5<?= $activeTab === 'session' ? '' : ' hidden' ?>">
        <!-- Profile Card -->
        <section class="bg-white rounded-xl border border-slate-200/80 shadow-card overflow-hidden">
            <div class="px-4 py-3.5 border-b border-slate-100 bg-slate-50/50">
                <h2 class="text-body-sm font-bold text-slate-900 tracking-tight">Profile</h2>
                <p class="text-meta text-slate-500 mt-0.5">Your display name and photo, shown in the sidebar and top bar.</p>
            </div>
            <form id="profileForm" method="post" enctype="multipart/form-data" action="<?= e(base_url('index.php?page=settings-profile')) ?>" class="p-4 sm:p-5">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="photo_data" id="profilePhotoData" value="">
                <div class="flex flex-col sm:flex-row sm:items-center gap-4">
                    <?php $profileAvatar = Profile::avatarDataUri($userRecord ?? []); ?>
                    <?php if ($profileAvatar !== ''): ?>
                        <img id="profileAvatarPreview" width="64" height="64" src="<?= e($profileAvatar) ?>" alt="Your profile photo" class="w-16 h-16 rounded-xl object-cover border border-slate-200 shrink-0">
                    <?php else: ?>
                        <div id="profileAvatarPreview" class="w-16 h-16 rounded-xl bg-slate-900 text-white flex items-center justify-center text-lg font-bold font-mono shrink-0" aria-hidden="true"><?= e($initials ?? 'AD') ?></div>
                    <?php endif; ?>
                    <div class="flex-1 grid grid-cols-1 sm:grid-cols-2 gap-3 w-full">
                        <div>
                            <label for="profileName" class="block text-xs font-semibold text-slate-700 mb-1">Display name</label>
                            <input id="profileName" name="name" type="text" required maxlength="80" value="<?= e($userRecord['name'] ?? '') ?>" class="w-full px-3 py-2 text-body-sm border border-slate-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500 bg-white">
                        </div>
                        <div>
                            <label for="profilePhoto" class="block text-xs font-semibold text-slate-700 mb-1">Profile photo <span class="font-normal text-slate-500">(JPG/PNG/WebP/GIF, 2 MB max)</span></label>
                            <input id="profilePhoto" name="photo" type="file" accept="image/jpeg,image/png,image/webp,image/gif" class="w-full text-xs text-slate-600 file:mr-3 file:px-3 file:py-1.5 file:rounded-lg file:border file:border-slate-200 file:bg-slate-50 file:text-xs file:font-semibold file:text-slate-700 hover:file:bg-slate-100 cursor-pointer">
                        </div>
                    </div>
                </div>
                <div class="pt-3 mt-3 flex flex-wrap items-center justify-between gap-2 border-t border-slate-100">
                    <label id="removePhotoWrap" class="inline-flex items-center gap-2 text-xs text-slate-500 cursor-pointer<?= $profileAvatar === '' ? ' hidden' : '' ?>"><input id="removePhoto" type="checkbox" name="remove_photo" value="1" class="h-4 w-4 shrink-0 rounded border-slate-300 text-rose-600 focus:ring-rose-500"> Remove current photo</label>
                    <button type="submit" class="ml-auto px-4 py-2 text-xs font-bold text-white bg-emerald-700 hover:bg-emerald-800 rounded-lg shadow-subtle focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-emerald-600 btn-tactile active:scale-[0.98] touch-manipulation cursor-pointer">Save Profile</button>
                </div>
            </form>
            <p id="profilePhotoError" role="alert" class="hidden px-4 sm:px-5 pb-3 text-xs font-medium text-rose-600"></p>
            <script>
            // Crop/resize in the browser to a 256px JPEG so profile photos
            // work even when the server has no GD/Imagick. The server
            // re-validates and strips metadata; this is never trusted.
            (() => {
                const form = document.getElementById('profileForm');
                const input = document.getElementById('profilePhoto');
                const hidden = document.getElementById('profilePhotoData');
                const errorBox = document.getElementById('profilePhotoError');
                const removePhoto = document.getElementById('removePhoto');
                const removePhotoWrap = document.getElementById('removePhotoWrap');
                const nameInput = document.getElementById('profileName');
                if (!form || !input || !hidden) return;
                const ALLOWED = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
                const toast = (msg, type) => {
                    if (typeof window.showToast === 'function') window.showToast(msg, type);
                };
                const showError = (msg) => {
                    if (!errorBox) return;
                    errorBox.textContent = msg || '';
                    errorBox.classList.toggle('hidden', !msg);
                };
                const setPreview = (avatarUrl, initials) => {
                    const prev = document.getElementById('profileAvatarPreview');
                    if (!prev) return;
                    if (avatarUrl) {
                        if (prev.tagName === 'IMG') {
                            prev.src = avatarUrl;
                        } else {
                            const img = document.createElement('img');
                            img.id = 'profileAvatarPreview';
                            img.width = 64;
                            img.height = 64;
                            img.alt = 'Your profile photo';
                            img.className = 'w-16 h-16 rounded-xl object-cover border border-slate-200 shrink-0';
                            img.src = avatarUrl;
                            prev.replaceWith(img);
                        }
                    } else {
                        const div = document.createElement('div');
                        div.id = 'profileAvatarPreview';
                        div.className = 'w-16 h-16 rounded-xl bg-slate-900 text-white flex items-center justify-center text-lg font-bold font-mono shrink-0';
                        div.setAttribute('aria-hidden', 'true');
                        div.textContent = initials || 'AD';
                        prev.replaceWith(div);
                    }
                };
                const syncChromeProfile = (profile) => {
                    if (!profile) return;
                    document.querySelectorAll('[data-user-name]').forEach((el) => {
                        el.textContent = profile.name || 'Admin';
                    });
                    document.querySelectorAll('[data-user-chrome="sidebar"]').forEach((el) => {
                        el.setAttribute('data-tooltip', profile.name || 'Admin');
                    });
                    document.querySelectorAll('[data-user-chrome]').forEach((wrap) => {
                        const current = wrap.querySelector('[data-user-avatar]');
                        if (!current) return;
                        const isNavbar = wrap.getAttribute('data-user-chrome') === 'navbar';
                        if (profile.avatar_data) {
                            if (current.tagName === 'IMG') {
                                current.src = profile.avatar_data;
                                if (!isNavbar) current.title = profile.name || 'Admin';
                            } else {
                                const img = document.createElement('img');
                                img.setAttribute('data-user-avatar', '');
                                img.src = profile.avatar_data;
                                img.alt = '';
                                if (isNavbar) {
                                    img.width = 28;
                                    img.height = 28;
                                    img.className = 'w-7 h-7 rounded-lg object-cover shadow-subtle';
                                } else {
                                    img.className = 'w-8 h-8 rounded-lg object-cover shrink-0';
                                    img.title = profile.name || 'Admin';
                                }
                                current.replaceWith(img);
                            }
                        } else {
                            const div = document.createElement('div');
                            div.setAttribute('data-user-avatar', '');
                            div.textContent = profile.initials || 'AD';
                            if (isNavbar) {
                                div.className = 'w-7 h-7 rounded-lg bg-slate-900 text-white flex items-center justify-center text-meta font-bold font-mono shadow-subtle';
                            } else {
                                div.className = 'w-8 h-8 rounded-lg bg-slate-900 text-white flex items-center justify-center text-meta font-bold font-mono shrink-0';
                                div.title = profile.name || 'Admin';
                            }
                            current.replaceWith(div);
                        }
                    });
                };
                // New photo and "remove current" are mutually exclusive:
                // picking one clears the other so a save can't silently
                // delete the photo the user just chose.
                removePhoto?.addEventListener('change', () => {
                    if (removePhoto.checked) { input.value = ''; hidden.value = ''; }
                });
                input.addEventListener('change', () => {
                    if (input.files?.[0] && removePhoto) removePhoto.checked = false;
                    hidden.value = '';
                    showError('');
                    const f = input.files?.[0];
                    if (!f) return;
                    if (!ALLOWED.includes(f.type)) { showError('Please choose a JPG, PNG, WebP or GIF image.'); input.value = ''; return; }
                    if (f.size > 2 * 1024 * 1024) { showError('Photo is too large (2 MB max).'); input.value = ''; return; }
                    setPreview(URL.createObjectURL(f));
                });
                const submitProfileAjax = async () => {
                    const btn = form.querySelector('button[type="submit"]');
                    const origText = btn ? btn.textContent : 'Save Profile';
                    if (btn) { btn.disabled = true; btn.textContent = 'Saving…'; }
                    showError('');
                    try {
                        const res = await fetch(form.action, {
                            method: 'POST',
                            headers: {
                                'Accept': 'application/json',
                                'X-Requested-With': 'XMLHttpRequest'
                            },
                            body: new FormData(form),
                            credentials: 'same-origin'
                        });
                        const data = await res.json().catch(() => ({}));
                        if (!res.ok || data.ok === false) {
                            throw new Error(data.error || 'Could not update profile.');
                        }
                        input.value = '';
                        hidden.value = '';
                        if (removePhoto) removePhoto.checked = false;
                        if (data.profile) {
                            if (nameInput && typeof data.profile.name === 'string') nameInput.value = data.profile.name;
                            setPreview(data.profile.avatar_data || '', data.profile.initials || 'AD');
                            if (removePhotoWrap) removePhotoWrap.classList.toggle('hidden', !data.profile.has_avatar);
                            syncChromeProfile(data.profile);
                        }
                        toast(data.message || 'Profile updated.', 'success');
                    } catch (err) {
                        const msg = err?.message || 'Could not update profile.';
                        showError(msg);
                        toast(msg, 'error');
                    } finally {
                        if (btn) { btn.disabled = false; btn.textContent = origText; }
                    }
                };
                form.addEventListener('submit', async (e) => {
                    e.preventDefault();
                    const f = input.files?.[0];
                    if (f && !hidden.value) {
                        const btn = form.querySelector('button[type="submit"]');
                        if (btn) btn.disabled = true;
                        try {
                            let bmp;
                            try { bmp = await createImageBitmap(f, { imageOrientation: 'from-image' }); }
                            catch { bmp = await createImageBitmap(f); }
                            const side = Math.min(bmp.width, bmp.height);
                            const canvas = document.createElement('canvas');
                            canvas.width = canvas.height = 256;
                            const ctx = canvas.getContext('2d');
                            ctx.fillStyle = '#ffffff';
                            ctx.fillRect(0, 0, 256, 256);
                            ctx.drawImage(bmp, (bmp.width - side) / 2, (bmp.height - side) / 2, side, side, 0, 0, 256, 256);
                            if (bmp.close) bmp.close();
                            const blob = await new Promise((res) => canvas.toBlob(res, 'image/jpeg', 0.82));
                            if (!blob) throw new Error('encode');
                            hidden.value = await new Promise((res, rej) => {
                                const r = new FileReader();
                                r.onload = () => res(String(r.result || ''));
                                r.onerror = rej;
                                r.readAsDataURL(blob);
                            });
                            input.value = ''; // send only the processed JPEG
                        } catch {
                            // Canvas unavailable (old browser / HEIC): fall back to
                            // sending the plain file upload via FormData; server handles GD/Imagick.
                            hidden.value = '';
                        }
                    }
                    await submitProfileAjax();
                });
            })();
            </script>
        </section>
        <!-- Timezone Card (worldwide) -->
        <section class="bg-white rounded-xl border border-slate-200/80 shadow-card overflow-hidden">
            <div class="px-4 py-3.5 border-b border-slate-100 flex flex-col sm:flex-row sm:justify-between sm:items-center gap-2 bg-slate-50/50">
                <div>
                    <h2 class="text-body-sm font-bold text-slate-900 tracking-tight">Timezone</h2>
                    <p class="text-meta text-slate-500 mt-0.5">All timestamps (audit logs, queue, activity) are shown in your timezone. Data is stored in UTC.</p>
                </div>
                <span id="activeTimezoneBadge" class="self-start sm:self-auto px-2 py-0.5 text-meta font-semibold rounded-full border bg-emerald-50 text-emerald-700 border-emerald-200">Active: <?= e($userTimezone ?? 'Asia/Kolkata') ?></span>
            </div>
            <form id="timezoneForm" method="post" action="<?= e(base_url('index.php?page=settings-timezone')) ?>" class="p-4 sm:p-5 space-y-3">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label for="tzSearch" class="block text-xs font-semibold text-slate-700 mb-1">Search</label>
                        <input id="tzSearch" type="search" placeholder="Search city or region, e.g. London, New York, Tokyo" class="w-full px-2.5 py-1.5 text-xs border border-slate-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500 bg-white">
                    </div>
                    <div>
                        <label for="tzSelect" class="block text-xs font-semibold text-slate-700 mb-1">Your timezone</label>
                        <select id="tzSelect" name="timezone" data-saved="<?= e($userTimezone ?? 'Asia/Kolkata') ?>" class="w-full px-2.5 py-1.5 text-xs border border-slate-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500 bg-white">
                        <?php foreach (Timezone::groupedOptions() as $region => $options): ?>
                            <optgroup label="<?= e($region) ?>">
                            <?php foreach ($options as $opt): ?>
                                <option value="<?= e($opt['id']) ?>" <?= ($userTimezone ?? 'Asia/Kolkata') === $opt['id'] ? 'selected' : '' ?>><?= e($opt['label']) ?></option>
                            <?php endforeach; ?>
                            </optgroup>
                        <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <p id="tzDetected" class="text-meta text-slate-500"></p>
                <div class="pt-1 flex justify-end border-t border-slate-100">
                    <button type="submit" class="px-3.5 py-1.5 text-xs font-semibold text-white bg-emerald-700 hover:bg-emerald-800 rounded-lg shadow-subtle transition-colors cursor-pointer">Save Timezone</button>
                </div>
            </form>
        </section>


        <!-- AI Reply Language Card -->
        <section class="bg-white rounded-xl border border-slate-200/80 shadow-card overflow-hidden">
            <div class="px-4 py-3.5 border-b border-slate-100 flex flex-col sm:flex-row sm:justify-between sm:items-center gap-2 bg-slate-50/50">
                <div>
                    <h2 class="text-body-sm font-bold text-slate-900 tracking-tight">AI Reply Language</h2>
                    <p class="text-meta text-slate-500 mt-0.5">Language the assistant replies in on WhatsApp, whatever language the user writes in.</p>
                </div>
                <span class="self-start sm:self-auto px-2 py-0.5 text-meta font-semibold rounded-full border bg-emerald-50 text-emerald-700 border-emerald-200">Active: <?= e(I18n::REPLY_LANGUAGE_OPTIONS[$replyLanguage ?? 'auto'] ?? 'Auto (match user)') ?></span>
            </div>
            <form id="replyLanguageForm" method="post" action="<?= e(base_url('index.php?page=settings-reply-language')) ?>" class="p-4 sm:p-5 space-y-3">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <div>
                    <label for="replyLanguageSelect" class="block text-xs font-semibold text-slate-700 mb-1">Reply language</label>
                    <select id="replyLanguageSelect" name="reply_language" class="w-full sm:w-72 px-2.5 py-1.5 text-xs border border-slate-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500 bg-white">
                    <?php foreach (I18n::REPLY_LANGUAGE_OPTIONS as $value => $label): ?>
                        <option value="<?= e($value) ?>" <?= ($replyLanguage ?? 'auto') === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                    </select>
                </div>
                <div class="pt-1 flex justify-end border-t border-slate-100">
                    <button type="submit" class="px-3.5 py-1.5 text-xs font-semibold text-white bg-emerald-700 hover:bg-emerald-800 rounded-lg shadow-subtle transition-colors cursor-pointer">Save Reply Language</button>
                </div>
            </form>
        </section>

        <!-- Workspace Mode Selection Card -->
        <section class="bg-white rounded-xl border border-slate-200/80 shadow-card overflow-hidden">
            <div class="px-4 py-3.5 border-b border-slate-100 flex flex-col sm:flex-row sm:justify-between sm:items-center gap-2 bg-slate-50/50">
                <div>
                    <h2 class="text-body-sm font-bold text-slate-900 tracking-tight">Workspace Mode</h2>
                    <p class="text-meta text-slate-500 mt-0.5">One mode at a time. REST API, webhooks and queue stay on in every mode. Data is preserved when you switch.</p>
                </div>
                <span id="activeModeBadge" class="self-start sm:self-auto px-2 py-0.5 text-meta font-semibold rounded-full border shadow-subtle bg-emerald-50 text-emerald-700 border-emerald-200">
                    Active: <?= e(WorkspaceMode::label($workspaceMode)) ?>
                </span>
            </div>

            <form method="post" action="<?= e(base_url('index.php?page=settings-workspace-mode')) ?>" class="p-4 sm:p-5 space-y-4">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">

                <div class="grid grid-cols-1 md:grid-cols-3 gap-3.5">
                    <!-- Option 1: REST API & Webhooks Only -->
                    <label class="mode-card relative flex flex-col p-4 rounded-xl border-2 transition-colors cursor-pointer <?= $workspaceMode === 'api_only' ? 'border-sky-600 bg-sky-50/20 shadow-sm ring-1 ring-sky-600/20' : 'border-slate-200 hover:border-slate-300 bg-white' ?>">
                        <div class="flex items-start justify-between gap-3">
                            <div class="flex items-center gap-2.5">
                                <input type="radio" name="workspace_mode" value="api_only" <?= $workspaceMode === 'api_only' ? 'checked' : '' ?> class="h-4 w-4 text-sky-600 border-slate-300 focus:ring-sky-500 cursor-pointer">
                                <div>
                                    <span class="text-body-sm font-bold text-slate-900">REST API & Webhooks</span>
                                </div>
                            </div>
                            <div class="w-7 h-7 rounded-lg bg-sky-100 text-sky-700 flex items-center justify-center shrink-0">
                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 20l4-16m4 4l4 4-4 4M6 16l-4-4 4-4"></path></svg>
                            </div>
                        </div>
                        <p class="text-meta text-slate-600 mt-2.5 leading-relaxed">
                            REST API, webhooks and queue only. Personal Assistant and CRM are off.
                        </p>
                    </label>

                    <!-- Option 2: Personal AI Assistant -->
                    <label class="mode-card relative flex flex-col p-4 rounded-xl border-2 transition-colors cursor-pointer <?= $workspaceMode === 'personal' ? 'border-slate-300 bg-slate-50/20 shadow-sm ring-1 ring-slate-300/20' : 'border-slate-200 hover:border-slate-300 bg-white' ?>">
                        <div class="flex items-start justify-between gap-3">
                            <div class="flex items-center gap-2.5">
                                <input type="radio" name="workspace_mode" value="personal" <?= $workspaceMode === 'personal' ? 'checked' : '' ?> class="h-4 w-4 text-slate-600 border-slate-300 focus:ring-slate-300 cursor-pointer">
                                <div>
                                    <span class="text-body-sm font-bold text-slate-900">Personal Assistant</span>
                                </div>
                            </div>
                            <div class="w-7 h-7 rounded-lg bg-slate-100 text-slate-600 flex items-center justify-center shrink-0">
                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path></svg>
                            </div>
                        </div>
                        <p class="text-meta text-slate-600 mt-2.5 leading-relaxed">
                            Personal Assistant plus REST API. CRM is off. For your own number: reminders, memory and personal tools.
                        </p>
                    </label>

                    <!-- Option 3: CRM -->
                    <label class="mode-card relative flex flex-col p-4 rounded-xl border-2 transition-colors cursor-pointer <?= $workspaceMode === 'crm' ? 'border-emerald-600 bg-emerald-50/20 shadow-sm ring-1 ring-emerald-600/20' : 'border-slate-200 hover:border-slate-300 bg-white' ?>">
                        <div class="flex items-start justify-between gap-3">
                            <div class="flex items-center gap-2.5">
                                <input type="radio" name="workspace_mode" value="crm" <?= $workspaceMode === 'crm' ? 'checked' : '' ?> class="h-4 w-4 text-emerald-700 border-slate-300 focus:ring-emerald-500 cursor-pointer">
                                <div>
                                    <span class="text-body-sm font-bold text-slate-900">CRM</span>
                                </div>
                            </div>
                            <div class="w-7 h-7 rounded-lg bg-emerald-100 text-emerald-700 flex items-center justify-center shrink-0">
                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 8h2a2 2 0 012 2v6a2 2 0 01-2 2h-2v4l-4-4H9a1.994 1.994 0 01-1.414-.586m0 0L11 14h4a2 2 0 002-2V6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2v4l.586-.586z"></path></svg>
                            </div>
                        </div>
                        <p class="text-meta text-slate-600 mt-2.5 leading-relaxed">
                            Customer inbox with tags, notes and assignment, plus REST API. Personal Assistant is off.
                        </p>
                    </label>
                </div>

                <div class="pt-2 flex justify-end">
                    <button type="submit" class="px-3.5 py-1.5 text-xs font-semibold text-white bg-emerald-700 hover:bg-emerald-800 rounded-lg shadow-subtle transition-colors cursor-pointer">
                        Update Workspace Mode
                    </button>
                </div>
            </form>
        </section>


        <!-- Storage Driver Selection Card -->
        <section class="bg-white rounded-xl border border-slate-200/80 shadow-card overflow-hidden">
            <div class="px-4 py-3.5 border-b border-slate-100 flex flex-col sm:flex-row sm:justify-between sm:items-center gap-2 bg-slate-50/50">
                <div>
                    <h2 class="text-body-sm font-bold text-slate-900 tracking-tight">Where your WhatsApp login is stored</h2>
                    <p class="text-meta text-slate-500 mt-0.5">Pick one. Database is easier on most hosts.</p>
                </div>
                <span id="activeDriverBadge" class="self-start sm:self-auto px-2 py-0.5 text-meta font-semibold rounded-full border shadow-subtle <?= $storageDriver === 'database_encrypted' ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-slate-50 text-slate-600 border-slate-200' ?>">
                    Active: <?= $storageDriver === 'database_encrypted' ? 'Encrypted Database' : 'Persistent Disk' ?>
                </span>
            </div>

            <form id="storageDriverForm" method="post" action="<?= e(base_url('index.php?page=settings-storage-driver')) ?>" class="p-4 sm:p-5 space-y-4">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">

                <div class="grid grid-cols-1 md:grid-cols-2 gap-3.5" id="storageDriverGroup">
                    <!-- Option 1: Encrypted Database -->
                    <label for="driver_database_encrypted" 
                           class="driver-card relative flex flex-col p-4 rounded-xl border-2 transition-colors cursor-pointer <?= $storageDriver === 'database_encrypted' ? 'border-emerald-600 bg-emerald-50/20 shadow-sm ring-1 ring-emerald-600/20' : 'border-slate-200 hover:border-slate-300 bg-white' ?>">
                        <div class="flex items-start justify-between gap-3">
                            <div class="flex items-center gap-2.5">
                                <input type="radio" 
                                       id="driver_database_encrypted" 
                                       name="storage_driver" 
                                       value="database_encrypted" 
                                       <?= $storageDriver === 'database_encrypted' ? 'checked' : '' ?> 
                                       class="driver-radio h-4 w-4 text-emerald-700 border-slate-300 focus:ring-emerald-500 cursor-pointer">
                                <div>
                                    <span class="text-body-sm font-bold text-slate-900">Encrypted Database</span>
                                    <span class="ml-1.5 inline-flex items-center px-1.5 py-0.5 rounded text-meta font-semibold bg-emerald-100 text-emerald-800">Recommended</span>
                                </div>
                            </div>
                            <div class="w-7 h-7 rounded-lg bg-emerald-100 text-emerald-700 flex items-center justify-center shrink-0">
                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"></path></svg>
                            </div>
                        </div>
                        <p class="text-meta text-slate-600 mt-2.5 leading-relaxed">
                            Stores encrypted session data in the database. Keeps sessions active across server restarts and updates.
                        </p>
                        <div class="mt-2.5 pt-2.5 border-t border-slate-100 text-meta text-slate-500 space-y-1">
                            <div class="flex items-center gap-1.5 text-emerald-700 font-medium">
                                <svg class="w-3.5 h-3.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                                <span>Maintains active connection through restarts and updates</span>
                            </div>
                            <div class="flex items-center gap-1.5 text-slate-500">
                                <svg class="w-3.5 h-3.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"></path></svg>
                                <span>Encrypted at rest using your application key</span>
                            </div>
                        </div>
                    </label>

                    <!-- Option 2: Persistent Disk -->
                    <label for="driver_persistent_disk" 
                           class="driver-card relative flex flex-col p-4 rounded-xl border-2 transition-colors cursor-pointer <?= $storageDriver === 'persistent_disk' ? 'border-slate-300 bg-slate-50/20 shadow-sm ring-1 ring-slate-300/20' : 'border-slate-200 hover:border-slate-300 bg-white' ?>">
                        <div class="flex items-start justify-between gap-3">
                            <div class="flex items-center gap-2.5">
                                <input type="radio" 
                                       id="driver_persistent_disk" 
                                       name="storage_driver" 
                                       value="persistent_disk" 
                                       <?= $storageDriver === 'persistent_disk' ? 'checked' : '' ?> 
                                       class="driver-radio h-4 w-4 text-slate-600 border-slate-300 focus:ring-slate-300 cursor-pointer">
                                <div>
                                    <span class="text-body-sm font-bold text-slate-900">Persistent Disk</span>
                                    <span class="ml-1.5 inline-flex items-center px-1.5 py-0.5 rounded text-meta font-semibold bg-slate-100 text-slate-600">Local Files</span>
                                </div>
                            </div>
                            <div class="w-7 h-7 rounded-lg bg-slate-100 text-slate-600 flex items-center justify-center shrink-0">
                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 7v10c0 2 1.5 3 3.5 3h9c2 0 3.5-1 3.5-3V7c0-2-1.5-3-3.5-3h-9C5.5 4 4 5 4 7zm0 4h16M8 15h.01"></path></svg>
                            </div>
                        </div>
                        <p class="text-meta text-slate-600 mt-2.5 leading-relaxed">
                            Stores session files directly on the server's local file storage. Requires a mounted persistent volume; ephemeral containers (e.g., Render without a Disk) lose sessions on redeploy.
                        </p>
                        <div class="mt-2.5 pt-2.5 border-t border-slate-100 text-meta text-slate-500 space-y-1">
                            <div class="flex items-center gap-1.5 text-slate-600">
                                <svg class="w-3.5 h-3.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                                <span>Recommended for dedicated servers or mounted disk volumes</span>
                            </div>
                            <div class="flex items-center gap-1.5 text-slate-500">
                                <svg class="w-3.5 h-3.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 7v10c0 2 1.5 3 3.5 3h9c2 0 3.5-1 3.5-3V7c0-2-1.5-3-3.5-3h-9C5.5 4 4 5 4 7zm0 4h16M8 15h.01"></path></svg>
                                <span>Files remain strictly on the local storage path</span>
                            </div>
                        </div>
                    </label>
                </div>

                <div class="pt-2 flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-t border-slate-100">
                    <p id="storageDriverNote" class="text-meta text-slate-500">
                        <?= $storageDriver === 'database_encrypted' && $storedKeyCount > 0 ? "Currently storing {$storedKeyCount} encrypted session keys in database." : 'Select a storage driver and click Save.' ?>
                    </p>
                    <button type="submit" class="self-end sm:self-auto px-3.5 py-1.5 text-xs font-semibold text-white bg-slate-900 rounded-lg shadow-subtle hover:bg-slate-800 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-slate-900 transition btn-tactile active:scale-[0.98]">
                        Save Storage Driver
                    </button>
                </div>
            </form>
        </section>

        <!-- Auto-Sleep Configuration Card -->
        <section class="bg-white rounded-xl border border-slate-200/80 shadow-card overflow-hidden">
            <div class="px-4 py-3.5 border-b border-slate-100 flex justify-between items-center bg-slate-50/50">
                <div>
                    <h2 class="text-body-sm font-bold text-slate-900 tracking-tight">Session Auto-Sleep Settings</h2>
                    <p class="text-meta text-slate-500 mt-0.5">Automatically suspend the connection when inactive to conserve resources.</p>
                </div>
                <span id="autoSleepBadge" class="px-2 py-0.5 text-meta font-semibold rounded-full border shadow-subtle <?= !empty($session['auto_sleep_enabled']) ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-slate-100 text-slate-600 border-slate-200' ?>">
                    <?= !empty($session['auto_sleep_enabled']) ? 'Enabled' : 'Disabled' ?>
                </span>
            </div>
            <form id="autoSleepForm" method="post" action="<?= e(base_url('index.php?page=session-auto-sleep')) ?>" class="p-4 sm:p-5 space-y-3.5">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="return_to" value="settings">

                <div class="flex items-start gap-2.5">
                    <input type="checkbox" id="autoSleepEnabledSettings" name="auto_sleep_enabled" value="1" <?= !empty($session['auto_sleep_enabled']) ? 'checked' : '' ?> class="mt-0.5 h-4 w-4 rounded border-slate-300 text-slate-900 focus:ring-slate-900 cursor-pointer">
                    <div>
                        <label for="autoSleepEnabledSettings" class="text-xs font-semibold text-slate-900 cursor-pointer">Enable Session Auto-Sleep</label>
                        <p class="text-meta text-slate-500 mt-0.5">Puts the connection to sleep after a period of inactivity and wakes automatically when sending or receiving.</p>
                    </div>
                </div>

                <div class="max-w-xs">
                    <label for="autoSleepTimeoutSettings" class="block text-xs font-semibold text-slate-700 mb-1">Inactivity Timeout (seconds)</label>
                    <input type="number" id="autoSleepTimeoutSettings" name="auto_sleep_timeout_seconds" min="15" max="86400" value="<?= (int) ($session['auto_sleep_timeout_seconds'] ?? 60) ?>" required class="w-full px-2.5 py-1.5 text-xs border border-slate-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500 bg-white shadow-subtle font-mono tabular-nums">
                    <p class="text-meta text-slate-500 mt-1">Default: 60s. Allowed range: 15 to 86,400s (24h).</p>
                </div>

                <div class="rounded-lg bg-slate-50 border border-slate-200/80 p-3 text-meta text-slate-600 space-y-1">
                    <p><strong>Inbound &amp; Chatbot:</strong> Live inbound message listening and chatbot auto-responses are paused while the socket is asleep.</p>
                    <p><strong>Operational Independence:</strong> Auto-sleep manages idle socket power separately from business hours and message scheduling, and is not an anti-ban guarantee.</p>
                </div>

                <div class="pt-2 flex justify-end border-t border-slate-100">
                    <button type="submit" class="px-3.5 py-1.5 text-xs font-semibold text-white bg-slate-900 rounded-lg shadow-subtle hover:bg-slate-800 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-slate-900 transition btn-tactile active:scale-[0.98]">
                        Save Auto-Sleep Settings
                    </button>
                </div>
            </form>
        </section>
    </div>

    <!-- ==================================================================== -->
    <!-- TAB 2: ACCOUNT SECURITY                                             -->
    <!-- ==================================================================== -->
    <div id="settingsTabPanel_security" role="tabpanel" aria-labelledby="settingsTabLink_security" class="space-y-5<?= $activeTab === 'security' ? '' : ' hidden' ?>">
        <?php
        $securityEmail = (string) ($userRecord['email'] ?? '');
        $securityFormAction = base_url('index.php?page=settings-security');
        $securityCancelUrl = base_url('index.php?page=settings&tab=security');
        $securitySetupUrl = base_url('index.php?page=settings&tab=security&setup_2fa=1');
        $securitySkipToggleScript = true;
        require dirname(__DIR__) . '/components/security-panel.php';
        ?>
    </div>

</div>

<script>
function toggleElement(id) {
    const el = document.getElementById(id);
    if (el) {
        el.classList.toggle('hidden');
    }
}

// Interactive Radio Button Card Highlight logic
(function() {
    const radios = document.querySelectorAll('.driver-radio');
    if (!radios.length) return;

    function updateDriverCards() {
        const activeRadio = document.querySelector('.driver-radio:checked');
        const badge = document.getElementById('activeDriverBadge');
        
        document.querySelectorAll('.driver-card').forEach(function(card) {
            const radio = card.querySelector('.driver-radio');
            if (radio && radio.checked) {
                const isDb = radio.value === 'database_encrypted';
                card.className = 'driver-card relative flex flex-col p-4 rounded-xl border-2 transition-colors cursor-pointer ' +
                    (isDb ? 'border-emerald-600 bg-emerald-50/20 shadow-sm ring-1 ring-emerald-600/20' : 'border-slate-300 bg-slate-50/20 shadow-sm ring-1 ring-slate-300/20');
            } else {
                card.className = 'driver-card relative flex flex-col p-4 rounded-xl border-2 transition-colors cursor-pointer border-slate-200 hover:border-slate-300 bg-white';
            }
        });

        if (badge && activeRadio) {
            const isDb = activeRadio.value === 'database_encrypted';
            badge.textContent = isDb ? 'Selected: Encrypted Database' : 'Selected: Persistent Disk';
            badge.className = 'self-start sm:self-auto px-2 py-0.5 text-meta font-semibold rounded-full border shadow-subtle ' +
                (isDb ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-slate-50 text-slate-600 border-slate-200');
        }
    }

    radios.forEach(function(r) {
        r.addEventListener('change', updateDriverCards);
    });

    // Also support clicking anywhere on the driver-card to trigger selection
    document.querySelectorAll('.driver-card').forEach(function(card) {
        card.addEventListener('click', function(e) {
            const radio = card.querySelector('.driver-radio');
            if (radio && !radio.checked) {
                radio.checked = true;
                updateDriverCards();
            }
        });
    });
})();

// Workspace mode cards: highlight follows the radio, badge says Selected
// until saved (same pattern as the storage driver cards above).
(function() {
    const cards = document.querySelectorAll('.mode-card');
    if (!cards.length) return;
    const names = { api_only: 'REST API & Webhooks', personal: 'Personal Assistant', crm: 'CRM' };
    function updateModeCards() {
        cards.forEach(function(card) {
            const radio = card.querySelector('input[name="workspace_mode"]');
            const selected = radio && radio.checked;
            card.className = 'mode-card relative flex flex-col p-4 rounded-xl border-2 transition-colors cursor-pointer ' +
                (selected ? 'border-emerald-600 bg-emerald-50/20 shadow-sm ring-1 ring-emerald-600/20'
                          : 'border-slate-200 hover:border-slate-300 bg-white');
            if (selected) {
                const badge = document.getElementById('activeModeBadge');
                if (badge) badge.textContent = 'Selected: ' + (names[radio.value] || radio.value);
            }
        });
    }
    cards.forEach(function(card) {
        card.querySelector('input[name="workspace_mode"]')?.addEventListener('change', updateModeCards);
    });
})();

// Timezone: browser detect pre-select + search filter
(function(){
  var sel=document.getElementById('tzSelect'); if(!sel) return;
  try{
    var detected=Intl.DateTimeFormat().resolvedOptions().timeZone;
    var note=document.getElementById('tzDetected');
    if(detected && sel.querySelector('option[value="'+detected+'"]')){
      if(note) note.textContent='Detected from your browser: '+detected;
      if(sel.dataset.saved==='Asia/Kolkata' && detected!=='Asia/Kolkata' && !localStorage.getItem('wg_tz_chosen')){
        sel.value=detected;
      }
    }
    sel.form.addEventListener('submit',function(){ try{localStorage.setItem('wg_tz_chosen','1');}catch(e){} });
  }catch(e){}
  var search=document.getElementById('tzSearch');
  if(search){ var wgDebounce=(window.WGCore&&window.WGCore.debounce)||function(fn,w){var t;return function(){clearTimeout(t);t=setTimeout(fn,w||110);};}; var onTzSearch=wgDebounce(function(){
    var q=search.value.toLowerCase();
    sel.querySelectorAll('optgroup').forEach(function(g){
      var any=false;
      g.querySelectorAll('option').forEach(function(o){
        var show=o.textContent.toLowerCase().indexOf(q)>-1;
        o.hidden=!show; if(show) any=true;
      });
      g.hidden=!any;
    });
  },110); search.addEventListener('input',onTzSearch);
  if (window.WGNavShell && typeof window.WGNavShell.registerCleanup === 'function') {
    window.WGNavShell.registerCleanup(function() {
      search.removeEventListener('input', onTzSearch);
    });
  }}
})();

// Client-side Settings tabs (keep real hrefs for non-JS fallback)
(function() {
    const tabLinks = document.querySelectorAll('.settings-tab-btn[data-settings-tab]');
    if (!tabLinks.length) return;
    const panels = {
        session: document.getElementById('settingsTabPanel_session'),
        security: document.getElementById('settingsTabPanel_security')
    };

    function activateTab(tab, pushUrl) {
        if (!panels[tab]) tab = 'session';
        tabLinks.forEach(function(link) {
            const isActive = link.dataset.settingsTab === tab;
            link.setAttribute('aria-selected', isActive ? 'true' : 'false');
            link.className = 'settings-tab-btn inline-flex items-center gap-2 py-2.5 px-1 border-b-2 text-xs sm:text-sm font-semibold transition-colors ' +
                (isActive ? 'border-slate-900 text-slate-900' : 'border-transparent text-slate-500 hover:text-slate-700 hover:border-slate-300');
            const icon = link.querySelector('.settings-tab-icon');
            if (icon) {
                icon.setAttribute('class', 'settings-tab-icon w-4 h-4 ' + (isActive ? 'text-slate-900' : 'text-slate-500'));
            }
        });
        Object.keys(panels).forEach(function(key) {
            if (panels[key]) panels[key].classList.toggle('hidden', key !== tab);
        });
        if (pushUrl) {
            try {
                const url = new URL(window.location.href);
                url.searchParams.set('tab', tab);
                if (tab !== 'security') url.searchParams.delete('setup_2fa');
                window.history.pushState({ settingsTab: tab }, '', url.toString());
            } catch (_) {}
        }
    }

    tabLinks.forEach(function(link) {
        link.addEventListener('click', function(e) {
            if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0) return;
            e.preventDefault();
            activateTab(link.dataset.settingsTab, true);
        });
    });

    const onSettingsPopstate = function() {
        const params = new URLSearchParams(window.location.search);
        const tab = params.get('tab') === 'security' || params.has('setup_2fa') ? 'security' : 'session';
        activateTab(tab, false);
    };
    window.addEventListener('popstate', onSettingsPopstate);
    if (window.WGNavShell && typeof window.WGNavShell.registerCleanup === 'function') {
        window.WGNavShell.registerCleanup(function() {
            window.removeEventListener('popstate', onSettingsPopstate);
        });
    }
})();

// AJAX JSON saves for Timezone, Storage Driver, and Session Auto-Sleep
// (Workspace Mode intentionally stays a full reload so navigation updates cleanly.)
(function() {
    const toast = (msg, type) => {
        if (typeof window.showToast === 'function') window.showToast(msg, type);
    };

    async function postSettingsForm(form, onSuccess) {
        const btn = form.querySelector('button[type="submit"]');
        const origText = btn ? btn.textContent : '';
        if (btn) { btn.disabled = true; btn.textContent = 'Saving…'; }
        try {
            const body = new URLSearchParams(new FormData(form));
            const res = await fetch(form.action, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: body.toString(),
                credentials: 'same-origin'
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok || data.ok === false) {
                throw new Error(data.error || 'Could not save settings.');
            }
            if (typeof onSuccess === 'function') onSuccess(data);
        } catch (err) {
            toast(err?.message || 'Could not save settings.', 'error');
        } finally {
            if (btn) { btn.disabled = false; btn.textContent = origText; }
        }
    }

    const tzForm = document.getElementById('timezoneForm');
    if (tzForm) {
        tzForm.addEventListener('submit', function(e) {
            e.preventDefault();
            postSettingsForm(tzForm, function(data) {
                const tz = data.timezone || '';
                const sel = document.getElementById('tzSelect');
                const badge = document.getElementById('activeTimezoneBadge');
                if (sel && tz) { sel.value = tz; sel.dataset.saved = tz; }
                if (badge && tz) badge.textContent = 'Active: ' + tz;
                try { localStorage.setItem('wg_tz_chosen', '1'); } catch (_) {}
                toast(data.message || 'Timezone updated.', 'success');
            });
        });
    }

    const storageForm = document.getElementById('storageDriverForm');
    if (storageForm) {
        storageForm.addEventListener('submit', function(e) {
            e.preventDefault();
            postSettingsForm(storageForm, function(data) {
                const isDb = data.storage_driver === 'database_encrypted';
                const badge = document.getElementById('activeDriverBadge');
                if (badge) {
                    badge.textContent = 'Active: ' + (data.driver_label || (isDb ? 'Encrypted Database' : 'Persistent Disk'));
                    badge.className = 'self-start sm:self-auto px-2 py-0.5 text-meta font-semibold rounded-full border shadow-subtle ' +
                        (isDb ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-slate-50 text-slate-600 border-slate-200');
                }
                const tabBadge = document.getElementById('settingsTabStorageBadge');
                if (tabBadge) {
                    tabBadge.textContent = data.badge_label || (isDb ? 'Database' : 'Disk');
                    tabBadge.className = 'ml-1 px-1.5 py-0.5 text-meta font-bold rounded-full ' +
                        (isDb ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-50 text-slate-600');
                }
                const note = document.getElementById('storageDriverNote');
                if (note) {
                    const count = Number(data.stored_key_count || 0);
                    note.textContent = (isDb && count > 0)
                        ? 'Currently storing ' + count + ' encrypted session keys in database.'
                        : 'Select a storage driver and click Save.';
                }
                toast(data.message || 'Storage driver updated.', data.warning ? 'warning' : 'success');
            });
        });
    }

    const autoSleepForm = document.getElementById('autoSleepForm');
    if (autoSleepForm) {
        autoSleepForm.addEventListener('submit', function(e) {
            e.preventDefault();
            postSettingsForm(autoSleepForm, function(data) {
                const enabled = Boolean(data.auto_sleep_enabled);
                const checkbox = document.getElementById('autoSleepEnabledSettings');
                const timeoutInput = document.getElementById('autoSleepTimeoutSettings');
                const badge = document.getElementById('autoSleepBadge');
                if (checkbox) checkbox.checked = enabled;
                if (timeoutInput && typeof data.auto_sleep_timeout_seconds === 'number') {
                    timeoutInput.value = String(data.auto_sleep_timeout_seconds);
                }
                if (badge) {
                    badge.textContent = enabled ? 'Enabled' : 'Disabled';
                    badge.className = 'px-2 py-0.5 text-meta font-semibold rounded-full border shadow-subtle ' +
                        (enabled ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-slate-100 text-slate-600 border-slate-200');
                }
                toast(data.message || 'Auto-Sleep settings updated successfully.', 'success');
            });
        });
    }
})();
</script>
