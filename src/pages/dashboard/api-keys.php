    <!-- Page Header & Actions -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 mb-6">
        <div>
            <h1 class="text-xl sm:text-2xl font-bold text-slate-900 tracking-tight">API Keys</h1>
            <p class="text-[13px] text-slate-500 mt-0.5 font-medium">Manage Bearer tokens, rate limits, and IP allowlists.</p>
        </div>

        <div class="flex flex-wrap items-center gap-2.5">
            <a href="<?= e(base_url('index.php?page=docs')) ?>" class="px-3.5 py-2 text-[12px] font-semibold text-slate-700 bg-white border border-slate-200 rounded-lg shadow-subtle hover:bg-slate-50 hover:text-slate-900 transition-all flex items-center gap-1.5 btn-tactile touch-manipulation">
                <svg class="w-3.5 h-3.5 text-slate-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"></path></svg>
                <span>Docs</span>
            </a>

            <form method="post" action="<?= e(base_url('index.php?page=api-key-regenerate')) ?>" class="inline-block" onsubmit="return confirm('Regenerate API key? This will immediately revoke ALL existing API keys and issue a new full-access key.');">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="scopes[]" value="*">
                <button type="submit" class="px-3.5 py-2 text-[12px] font-semibold text-rose-700 bg-white border border-rose-200 rounded-lg shadow-subtle hover:bg-rose-50 transition-all flex items-center gap-1.5 cursor-pointer">
                    <span>Regenerate All</span>
                </button>
            </form>

            <button type="button" onclick="openCreateModal()" class="px-4 py-2 text-[12px] font-bold text-white bg-emerald-600 hover:bg-emerald-700 rounded-lg shadow-subtle focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-emerald-600 transition-all flex items-center gap-1.5 btn-tactile active:scale-[0.98] touch-manipulation cursor-pointer">
                <svg class="w-3.5 h-3.5 text-emerald-100" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 4v16m8-8H4"></path></svg>
                <span>Create API Key</span>
            </button>
        </div>
    </div>

    <!-- New Credentials Reveal Banner -->
    <?php if ($newCredentials): ?>
        <div class="mb-6 p-4 sm:p-6 bg-emerald-50/80 border border-emerald-200 rounded-xl shadow-card relative overflow-hidden">
            <div class="flex items-start justify-between gap-4 mb-4">
                <div class="flex items-start gap-3">
                    <div class="w-8 h-8 rounded-lg bg-emerald-600 text-white flex items-center justify-center shrink-0">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"></path></svg>
                    </div>
                    <div>
                        <h3 class="text-[14px] font-bold text-slate-900 tracking-tight">API Key Created</h3>
                        <p class="text-[12px] text-slate-600 mt-0.5">
                            Copy your token now. <strong class="text-rose-700 font-semibold">It won't be shown again.</strong>
                        </p>
                    </div>
                </div>
                <button type="button" onclick="this.closest('.mb-6').remove()" class="text-slate-400 hover:text-slate-600 p-1.5 rounded-md" aria-label="Dismiss">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                </button>
            </div>

            <div class="space-y-3">
                <div class="relative flex items-center">
                    <input id="newBearerToken" readonly value="<?= e($newCredentials['api_key']) ?>" onclick="copyTokenToClipboard('newBearerToken', document.getElementById('copyNewTokenBtn'))" class="block w-full pr-24 pl-3.5 py-2.5 text-[12px] border border-emerald-300 rounded-lg bg-white text-slate-900 font-mono shadow-subtle focus:outline-none focus:ring-2 focus:ring-emerald-500/20 select-all cursor-pointer">
                    <button id="copyNewTokenBtn" type="button" onclick="copyTokenToClipboard('newBearerToken', this)" class="absolute right-1.5 px-3 py-1.5 text-[11px] font-semibold text-slate-700 bg-slate-100 hover:bg-slate-200 border border-slate-200 rounded-md transition-all flex items-center gap-1.5">
                        <svg class="w-3.5 h-3.5 text-slate-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 5H6a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2v-1M8 5a2 2 0 002 2h2a2 2 0 002-2M8 5a2 2 0 012-2h2a2 2 0 012 2m0 0h2a2 2 0 012 2v3m2 4H10m0 0l3-3m-3 3l3 3"></path></svg>
                        <span>Copy</span>
                    </button>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <button type="button" onclick="downloadApiKey('<?= e($newCredentials['api_key']) ?>')" class="px-3.5 py-1.5 text-[12px] font-semibold text-white bg-emerald-600 hover:bg-emerald-700 rounded-lg shadow-subtle transition-all flex items-center gap-1.5">
                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"></path></svg>
                        <span>Download JSON</span>
                    </button>
                    <button type="button" onclick="document.getElementById('curlQuickSnippet').classList.toggle('hidden')" class="px-3.5 py-1.5 text-[12px] font-semibold text-slate-700 bg-white border border-slate-200 hover:bg-slate-50 rounded-lg shadow-subtle transition-all flex items-center gap-1.5">
                        <svg class="w-3.5 h-3.5 text-slate-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 20l4-16m4 4l4 4-4 4M6 16l-4-4 4-4"></path></svg>
                        <span>cURL Example</span>
                    </button>
                </div>

                <div id="curlQuickSnippet" class="hidden mt-2 p-3.5 bg-slate-900 rounded-lg text-slate-200 font-mono text-[11px] overflow-x-auto relative group">
                    <div class="text-[10px] text-slate-400 mb-1 flex items-center justify-between">
                        <span>Authorization: Bearer &lt;token&gt;</span>
                        <button type="button" onclick="copySnippetText(this)" class="text-emerald-400 hover:text-emerald-300 font-sans text-[11px]">Copy</button>
                    </div>
                    <pre class="leading-relaxed select-all">curl -X POST "<?= e(public_url('api/send.php')) ?>" \
  -H "Authorization: Bearer <?= e($newCredentials['api_key']) ?>" \
  -H "Content-Type: application/json" \
  -d '{"to": "1234567890", "message": "Hello from API"}'</pre>
                </div>
            </div>
        </div>
        <script>
            function downloadApiKey(token) {
                const data = JSON.stringify({
                    access_token: token,
                    token_type: 'Bearer',
                    created_at: new Date().toISOString()
                }, null, 2);
                const blob = new Blob([data], { type: 'application/json' });
                const url = URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = 'whatsapp_api_credentials.json';
                document.body.appendChild(a);
                a.click();
                document.body.removeChild(a);
                URL.revokeObjectURL(url);
            }
        </script>
    <?php endif; ?>

    <!-- Credentials Table -->
    <section class="bg-white rounded-xl border border-slate-200/80 shadow-card overflow-hidden">
        <div class="px-4 sm:px-5 py-3.5 border-b border-slate-100 bg-white flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <h2 class="text-[13px] font-bold text-slate-900 tracking-tight">Credentials</h2>

            <div class="flex flex-wrap items-center gap-2">
                <div class="relative flex-1 sm:flex-initial sm:w-56 min-w-[160px]">
                    <input id="keySearchInput" type="text" placeholder="Filter by name or prefix..." oninput="filterKeyRows()" class="w-full pl-8 pr-3 py-1.5 text-[12px] border border-slate-200 rounded-lg bg-white shadow-subtle focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500 transition-all">
                    <svg class="w-3.5 h-3.5 text-slate-400 absolute left-2.5 top-2.5 pointer-events-none" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                </div>
                <div class="inline-flex items-center bg-slate-100 p-0.5 rounded-lg border border-slate-200/80 text-[11px] font-semibold text-slate-600 shrink-0">
                    <button type="button" onclick="setFilterStatus('all', this)" class="filter-status-btn px-2.5 py-1 rounded-md bg-white shadow-xs text-slate-900 cursor-pointer">All</button>
                    <button type="button" onclick="setFilterStatus('active', this)" class="filter-status-btn px-2.5 py-1 rounded-md text-slate-600 hover:text-slate-900 cursor-pointer">Active</button>
                    <button type="button" onclick="setFilterStatus('disabled', this)" class="filter-status-btn px-2.5 py-1 rounded-md text-slate-600 hover:text-slate-900 cursor-pointer">Disabled</button>
                </div>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse whitespace-nowrap">
                <thead>
                    <tr class="bg-slate-50/70 text-[10px] font-bold text-slate-400 uppercase tracking-widest border-b border-slate-100 font-mono">
                        <th class="px-4 sm:px-5 py-3">Key</th>
                        <th class="px-4 sm:px-5 py-3">Status</th>
                        <th class="px-4 sm:px-5 py-3">Scopes</th>
                        <th class="px-4 sm:px-5 py-3">Expires</th>
                        <th class="px-4 sm:px-5 py-3">Rate Limits</th>
                        <th class="px-4 sm:px-5 py-3">IP Allowlist</th>
                        <th class="px-4 sm:px-5 py-3">Delivery</th>
                        <th class="px-4 sm:px-5 py-3 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody id="apiKeysTableBody" class="divide-y divide-slate-100">
                    <?php foreach ($apiKeys as $key): ?>
                        <tr class="key-row hover:bg-slate-50/70 transition-colors" data-name="<?= e(strtolower($key['name'])) ?>" data-prefix="<?= e(strtolower($key['key_prefix'])) ?>" data-status="<?= e($key['status']) ?>">
                            <td class="px-4 sm:px-5 py-3">
                                <div class="text-[13px] font-semibold text-slate-900"><?= e($key['name']) ?></div>
                                <div class="text-[11px] font-mono text-slate-500 mt-0.5 flex items-center gap-1.5">
                                    <span><?= e($key['key_prefix']) ?>••••</span>
                                    <button type="button" onclick="copyPrefix('<?= e($key['key_prefix']) ?>', this)" class="text-slate-400 hover:text-slate-600 transition-colors" title="Copy prefix">
                                        <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"></path></svg>
                                    </button>
                                    <?php if (!empty($key['created_at'])): ?>
                                        <span class="text-slate-300">&bull;</span>
                                        <span class="font-sans text-[10px] text-slate-400"><?= date('M j, Y', strtotime($key['created_at'])) ?></span>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td class="px-4 sm:px-5 py-3">
                                <?php
                                $isRevoked = !empty($key['revoked_at']) || $key['status'] !== 'active';
                                $isExpired = !empty($key['expires_at']) && strtotime((string) $key['expires_at'] . ' UTC') <= time();
                                $statusLabel = $isExpired ? 'Expired' : (!empty($key['revoked_at']) ? 'Revoked' : ucfirst((string) $key['status']));
                                $statusBadge = (!$isRevoked && !$isExpired)
                                    ? 'bg-emerald-50 text-emerald-700 border-emerald-200/80'
                                    : 'bg-slate-100 text-slate-600 border-slate-200';
                                $statusDot = (!$isRevoked && !$isExpired) ? 'bg-emerald-500' : 'bg-slate-400';
                                ?>
                                <span class="px-2 py-0.5 text-[10px] font-semibold rounded-md border inline-flex items-center gap-1.5 <?= e($statusBadge) ?>">
                                    <span class="w-1.5 h-1.5 rounded-full <?= e($statusDot) ?>"></span>
                                    <?= e($statusLabel) ?>
                                </span>
                            </td>
                            <td class="px-4 sm:px-5 py-3">
                                <span class="px-2 py-0.5 text-[10px] font-mono font-semibold bg-slate-100 text-slate-700 rounded border border-slate-200/80">
                                    <?= e(($key['scopes'] ?? '*') === '*' ? 'all (*)' : (string) $key['scopes']) ?>
                                </span>
                            </td>
                            <td class="px-4 sm:px-5 py-3 text-[11px] font-mono text-slate-500">
                                <?php if (!empty($key['expires_at'])): ?>
                                    <?= e(date('M j, Y', strtotime((string) $key['expires_at']))) ?>
                                <?php else: ?>
                                    <span class="text-slate-400">Never</span>
                                <?php endif; ?>
                            </td>
                            <td class="px-4 sm:px-5 py-3">
                                <div class="flex items-center gap-1 text-[11px] text-slate-600 font-mono tabular-nums">
                                    <span class="bg-slate-100 px-1.5 py-0.5 rounded border border-slate-200/70"><?= (int) $key['rate_per_minute'] ?>/m</span>
                                    <span class="bg-slate-100 px-1.5 py-0.5 rounded border border-slate-200/70"><?= (int) $key['rate_per_hour'] ?>/h</span>
                                    <span class="bg-slate-100 px-1.5 py-0.5 rounded border border-slate-200/70 text-slate-500"><?= (int) $key['rate_per_day'] ?>/d</span>
                                </div>
                            </td>
                            <td class="px-4 sm:px-5 py-3">
                                <?php if (!empty($key['ip_allowlist'])): ?>
                                    <span class="inline-flex items-center gap-1 px-2 py-0.5 bg-blue-50 text-blue-700 text-[11px] font-semibold rounded-md border border-blue-100">Restricted</span>
                                <?php else: ?>
                                    <span class="text-[11px] text-slate-400 font-mono">Any IP</span>
                                <?php endif; ?>
                            </td>
                            <td class="px-4 sm:px-5 py-3">
                                <?php if (!empty($key['allow_humanize'])): ?>
                                    <span class="text-[11px] font-medium text-emerald-700">Humanized</span>
                                <?php else: ?>
                                    <span class="text-[11px] text-slate-400">Direct</span>
                                <?php endif; ?>
                            </td>
                            <td class="px-4 sm:px-5 py-3 text-right">
                                <div class="flex items-center justify-end gap-1.5">
                                    <button type="button" onclick="toggleConfigDrawer(<?= (int) $key['id'] ?>)" class="px-2.5 py-1 text-[11px] font-semibold text-slate-700 bg-white border border-slate-200 rounded-md hover:bg-slate-50 transition-colors cursor-pointer">
                                        Edit
                                    </button>

                                    <?php if (empty($key['revoked_at'])): ?>
                                        <form method="post" action="<?= e(base_url('index.php?page=api-key-status')) ?>" class="inline-block">
                                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                            <input type="hidden" name="id" value="<?= (int) $key['id'] ?>">
                                            <input type="hidden" name="status" value="<?= e($key['status'] === 'active' ? 'disabled' : 'active') ?>">
                                            <button type="submit" class="px-2.5 py-1 text-[11px] font-semibold <?= $key['status'] === 'active' ? 'text-amber-700 hover:bg-amber-50 border-amber-200' : 'text-emerald-700 hover:bg-emerald-50 border-emerald-200' ?> bg-white border rounded-md transition-colors cursor-pointer">
                                                <?= e($key['status'] === 'active' ? 'Disable' : 'Enable') ?>
                                            </button>
                                        </form>
                                    <?php endif; ?>

                                    <?php if ($key['status'] === 'active' && empty($key['revoked_at'])): ?>
                                        <form method="post" action="<?= e(base_url('index.php?page=api-key-revoke')) ?>" class="inline-block" onsubmit="return confirm('Revoke API key \'<?= e(addslashes($key['name'])) ?>\'? This immediately invalidates it.');">
                                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                            <input type="hidden" name="id" value="<?= (int) $key['id'] ?>">
                                            <button type="submit" class="px-2.5 py-1 text-[11px] font-semibold text-rose-700 hover:bg-rose-50 bg-white border border-rose-200 rounded-md transition-colors cursor-pointer">
                                                Revoke
                                            </button>
                                        </form>
                                    <?php endif; ?>

                                    <form method="post" action="<?= e(base_url('index.php?page=api-key-delete')) ?>" class="inline-block" onsubmit="return confirm('Permanently delete API key \'<?= e(addslashes($key['name'])) ?>\'?');">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                        <input type="hidden" name="id" value="<?= (int) $key['id'] ?>">
                                        <button type="submit" class="p-1.5 text-slate-400 hover:text-rose-600 hover:bg-rose-50 rounded transition-colors cursor-pointer" title="Delete API Key" aria-label="Delete API Key">
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>

                        <!-- Inline Configuration Drawer -->
                        <tr id="settings-<?= (int) $key['id'] ?>" class="hidden bg-slate-50/70 border-b border-slate-200/70 whitespace-normal">
                            <td colspan="8" class="p-4 sm:p-5">
                                <form method="post" action="<?= e(base_url('index.php?page=api-key-limits')) ?>" class="space-y-4 max-w-3xl">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="id" value="<?= (int) $key['id'] ?>">

                                    <div class="flex items-center justify-between pb-2 border-b border-slate-200/70">
                                        <span class="text-[12px] font-bold text-slate-900">Edit <?= e($key['name']) ?></span>
                                        <button type="button" onclick="toggleConfigDrawer(<?= (int) $key['id'] ?>)" class="text-[11px] text-slate-400 hover:text-slate-600 cursor-pointer">Close</button>
                                    </div>

                                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                                        <label class="block">
                                            <span class="block text-[11px] font-semibold text-slate-700 mb-1">Per Minute (max 300)</span>
                                            <input name="rate_per_minute" type="number" min="1" max="300" value="<?= (int) $key['rate_per_minute'] ?>" class="block w-full px-3 py-1.5 text-[12px] border border-slate-200 rounded-lg bg-white font-mono tabular-nums">
                                        </label>
                                        <label class="block">
                                            <span class="block text-[11px] font-semibold text-slate-700 mb-1">Per Hour (max 5,000)</span>
                                            <input name="rate_per_hour" type="number" min="1" max="5000" value="<?= (int) $key['rate_per_hour'] ?>" class="block w-full px-3 py-1.5 text-[12px] border border-slate-200 rounded-lg bg-white font-mono tabular-nums">
                                        </label>
                                        <label class="block">
                                            <span class="block text-[11px] font-semibold text-slate-700 mb-1">Per Day (max 50,000)</span>
                                            <input name="rate_per_day" type="number" min="1" max="50000" value="<?= (int) $key['rate_per_day'] ?>" class="block w-full px-3 py-1.5 text-[12px] border border-slate-200 rounded-lg bg-white font-mono tabular-nums">
                                        </label>
                                    </div>

                                    <label class="block">
                                        <span class="block text-[11px] font-semibold text-slate-700 mb-1">IP Allowlist <span class="text-slate-400 font-normal">(comma-separated, blank = any)</span></span>
                                        <input name="ip_allowlist" value="<?= e($key['ip_allowlist'] ?? '') ?>" placeholder="192.168.1.1, 10.0.0.0/24" class="block w-full px-3 py-1.5 text-[12px] border border-slate-200 rounded-lg bg-white font-mono">
                                    </label>

                                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pt-1">
                                        <label class="flex items-center gap-2 cursor-pointer select-none">
                                            <input type="checkbox" name="allow_humanize" value="1" <?= empty($key['allow_humanize']) ? '' : 'checked' ?> class="w-4 h-4 rounded border-slate-300 text-emerald-600 focus:ring-emerald-500">
                                            <span class="text-[12px] font-medium text-slate-700">Humanized delivery</span>
                                        </label>

                                        <div class="flex items-center gap-2">
                                            <button type="button" onclick="toggleConfigDrawer(<?= (int) $key['id'] ?>)" class="px-3 py-1.5 text-[12px] font-semibold text-slate-600 bg-white border border-slate-200 rounded-lg hover:bg-slate-50 cursor-pointer">Cancel</button>
                                            <button type="submit" class="px-4 py-1.5 text-[12px] font-semibold text-white bg-emerald-600 hover:bg-emerald-700 rounded-lg cursor-pointer">Save</button>
                                        </div>
                                    </div>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                    <?php if (!$apiKeys): ?>
                        <tr id="emptyTableRow" class="whitespace-normal">
                            <td colspan="6" class="px-5 py-12 text-center">
                                <p class="text-[13px] font-semibold text-slate-900">No API keys yet</p>
                                <p class="text-[12px] text-slate-500 mt-1 mb-4">Create a Bearer token to authenticate REST API requests.</p>
                                <button type="button" onclick="openCreateModal()" class="px-4 py-2 text-[12px] font-bold text-white bg-emerald-600 hover:bg-emerald-700 rounded-lg shadow-subtle transition-all inline-flex items-center gap-1.5 cursor-pointer">
                                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 4v16m8-8H4"></path></svg>
                                    <span>Create API Key</span>
                                </button>
                            </td>
                        </tr>
                    <?php endif; ?>
                    <tr id="noSearchResultsRow" class="hidden whitespace-normal">
                        <td colspan="6" class="px-5 py-8 text-center text-[12px] text-slate-500">
                            No API keys match your filter.
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>

    <!-- Single-Step Create API Key Modal -->
    <div id="createKeyModal" class="fixed inset-0 z-50 overflow-y-auto hidden" aria-labelledby="modal-title" role="dialog" aria-modal="true">
        <div class="fixed inset-0 bg-slate-900/50 backdrop-blur-xs transition-opacity opacity-0" id="createKeyBackdrop" onclick="closeCreateModal()"></div>

        <div class="min-h-full flex items-center justify-center p-3 sm:p-4">
            <div id="createKeyCard" class="relative bg-white rounded-xl sm:rounded-2xl border border-slate-200 shadow-2xl text-left overflow-hidden transform transition-all sm:max-w-md w-full scale-95 opacity-0 max-h-[92dvh] overflow-y-auto">
                <div class="px-4 py-3 border-b border-slate-100 flex items-center justify-between">
                    <h3 class="text-[13px] sm:text-[14px] font-bold text-slate-900 tracking-tight" id="modal-title">Create API Key</h3>
                    <button type="button" onclick="closeCreateModal()" class="w-8 h-8 rounded-lg text-slate-400 hover:text-slate-600 hover:bg-slate-100 flex items-center justify-center transition-colors cursor-pointer touch-manipulation" aria-label="Close">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                    </button>
                </div>

                <form id="createApiKeyForm" method="post" action="<?= e(base_url('index.php?page=credentials')) ?>" onsubmit="return handleFormSubmit(event)" autocomplete="off" class="p-4 space-y-3">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">

                    <div>
                        <label for="modalKeyNameInput" class="block text-[11px] font-semibold text-slate-700 mb-1">
                            Name <span class="text-rose-500">*</span>
                        </label>
                        <input id="modalKeyNameInput" name="name" type="text" autocomplete="off" data-lpignore="true" data-1p-ignore="true" placeholder="Production API" required class="block w-full px-3 py-1.5 text-[12px] placeholder:text-[11px] placeholder:text-slate-400 border border-slate-200 rounded-lg bg-white text-slate-900 shadow-subtle focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500">
                    </div>

                    <div>
                        <label class="block text-[11px] font-semibold text-slate-700 mb-1">Rate Limit Preset</label>
                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-1.5">
                            <button type="button" onclick="applyLimitTemplate(20, 300, 1000, this)" class="limit-template-btn p-2 rounded-lg border border-emerald-500 bg-emerald-50/50 text-left transition-all cursor-pointer flex sm:block items-center justify-between">
                                <div class="text-[11px] font-bold text-emerald-950">Standard</div>
                                <div class="text-[10px] text-emerald-700 font-mono">20/m &bull; 300/h</div>
                            </button>
                            <button type="button" onclick="applyLimitTemplate(60, 1200, 10000, this)" class="limit-template-btn p-2 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 text-left transition-all cursor-pointer flex sm:block items-center justify-between">
                                <div class="text-[11px] font-bold text-slate-900">High Volume</div>
                                <div class="text-[10px] text-slate-500 font-mono">60/m &bull; 1.2k/h</div>
                            </button>
                            <button type="button" onclick="applyLimitTemplate(5, 60, 500, this)" class="limit-template-btn p-2 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 text-left transition-all cursor-pointer flex sm:block items-center justify-between">
                                <div class="text-[11px] font-bold text-slate-900">Strict</div>
                                <div class="text-[10px] text-slate-500 font-mono">5/m &bull; 60/h</div>
                            </button>
                        </div>
                    </div>

                    <div class="grid grid-cols-3 gap-2">
                        <div>
                            <label class="block text-[10px] sm:text-[11px] font-semibold text-slate-700 mb-1">Per Min</label>
                            <input id="rateMinuteInput" name="rate_per_minute" type="number" min="1" max="300" value="20" autocomplete="off" required class="block w-full px-2.5 py-1.5 text-[12px] border border-slate-200 rounded-lg bg-white font-mono tabular-nums">
                        </div>
                        <div>
                            <label class="block text-[10px] sm:text-[11px] font-semibold text-slate-700 mb-1">Per Hour</label>
                            <input id="rateHourInput" name="rate_per_hour" type="number" min="1" max="5000" value="300" autocomplete="off" required class="block w-full px-2.5 py-1.5 text-[12px] border border-slate-200 rounded-lg bg-white font-mono tabular-nums">
                        </div>
                        <div>
                            <label class="block text-[10px] sm:text-[11px] font-semibold text-slate-700 mb-1">Per Day</label>
                            <input id="rateDayInput" name="rate_per_day" type="number" min="1" max="50000" value="1000" autocomplete="off" required class="block w-full px-2.5 py-1.5 text-[12px] border border-slate-200 rounded-lg bg-white font-mono tabular-nums">
                        </div>
                    </div>

                    <div>
                        <label class="block text-[11px] font-semibold text-slate-700 mb-1.5">Scopes</label>
                        <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 text-[11px]">
                            <?php foreach (['send' => 'Send', 'read' => 'Read', 'chat' => 'Live Chat', 'memory' => 'Memory', 'tools' => 'Tools', 'contacts' => 'Contacts', 'groups' => 'Groups'] as $scVal => $scLabel): ?>
                                <label class="flex items-center gap-1.5 cursor-pointer select-none">
                                    <input type="checkbox" name="scopes[]" value="<?= e($scVal) ?>" checked class="w-3.5 h-3.5 rounded border-slate-300 text-emerald-600 focus:ring-emerald-500">
                                    <span class="text-slate-700 font-medium"><?= e($scLabel) ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div>
                        <label class="block text-[11px] font-semibold text-slate-700 mb-1">Expires At <span class="text-slate-400 font-normal">(optional, blank = never)</span></label>
                        <input name="expires_at" type="datetime-local" class="block w-full px-3 py-1.5 text-[12px] border border-slate-200 rounded-lg bg-white font-mono">
                    </div>

                    <div>
                        <label class="block text-[11px] font-semibold text-slate-700 mb-1">IP Allowlist <span class="text-slate-400 font-normal">(optional)</span></label>
                        <input name="ip_allowlist" type="text" autocomplete="off" data-lpignore="true" data-1p-ignore="true" placeholder="192.168.1.1 (blank = any)" class="block w-full px-3 py-1.5 text-[12px] placeholder:text-[11px] placeholder:text-slate-400 border border-slate-200 rounded-lg bg-white font-mono">
                    </div>

                    <label class="flex items-center gap-2 cursor-pointer select-none pt-0.5">
                        <input type="checkbox" name="allow_humanize" value="1" checked class="w-4 h-4 rounded border-slate-300 text-emerald-600 focus:ring-emerald-500 cursor-pointer">
                        <span class="text-[11px] sm:text-[12px] font-medium text-slate-700">Humanized delivery</span>
                    </label>

                    <?php if (!has_recent_reauth($_SESSION) && !empty($user['password_hash'])): ?>
                    <div class="pt-1">
                        <label class="block text-[11px] font-semibold text-slate-700 mb-1">Current Password (Required to mint key)</label>
                        <input name="current_password" type="password" required autocomplete="current-password" placeholder="Confirm account password" class="block w-full px-3 py-1.5 text-[12px] border border-slate-200 rounded-lg bg-white">
                    </div>
                    <?php endif; ?>

                    <div class="pt-3 border-t border-slate-100 flex flex-col-reverse sm:flex-row items-stretch sm:items-center justify-end gap-2">
                        <button type="button" onclick="closeCreateModal()" class="px-3.5 py-2 text-[12px] font-semibold text-slate-600 hover:text-slate-900 hover:bg-slate-100 rounded-lg transition-colors cursor-pointer text-center">
                            Cancel
                        </button>
                        <button id="submitCreateKeyBtn" type="submit" class="px-4 py-2 text-[12px] font-bold text-white bg-emerald-600 hover:bg-emerald-700 rounded-lg shadow-subtle transition-all inline-flex items-center justify-center gap-1.5 cursor-pointer">
                            <span>Create Key</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
        function openCreateModal() {
            const modal = document.getElementById('createKeyModal');
            const backdrop = document.getElementById('createKeyBackdrop');
            const card = document.getElementById('createKeyCard');
            modal.classList.remove('hidden');
            setTimeout(() => {
                backdrop.classList.remove('opacity-0');
                card.classList.remove('scale-95', 'opacity-0');
                card.classList.add('scale-100', 'opacity-100');
                document.getElementById('modalKeyNameInput').focus();
            }, 10);
        }

        function closeCreateModal() {
            const modal = document.getElementById('createKeyModal');
            const backdrop = document.getElementById('createKeyBackdrop');
            const card = document.getElementById('createKeyCard');
            backdrop.classList.add('opacity-0');
            card.classList.remove('scale-100', 'opacity-100');
            card.classList.add('scale-95', 'opacity-0');
            setTimeout(() => modal.classList.add('hidden'), 200);
        }

        function applyLimitTemplate(minute, hour, day, btnElement) {
            document.getElementById('rateMinuteInput').value = minute;
            document.getElementById('rateHourInput').value = hour;
            document.getElementById('rateDayInput').value = day;

            document.querySelectorAll('.limit-template-btn').forEach(btn => {
                btn.className = 'limit-template-btn p-2 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 text-left transition-all cursor-pointer flex sm:block items-center justify-between';
                const title = btn.querySelector('div:first-child');
                const sub = btn.querySelector('div:last-child');
                if (title) title.className = 'text-[11px] font-bold text-slate-900';
                if (sub) sub.className = 'text-[10px] text-slate-500 font-mono';
            });

            btnElement.className = 'limit-template-btn p-2 rounded-lg border border-emerald-500 bg-emerald-50/50 text-left transition-all cursor-pointer flex sm:block items-center justify-between';
            const title = btnElement.querySelector('div:first-child');
            const sub = btnElement.querySelector('div:last-child');
            if (title) title.className = 'text-[11px] font-bold text-emerald-950';
            if (sub) sub.className = 'text-[10px] text-emerald-700 font-mono';
        }

        function handleFormSubmit() {
            const submitBtn = document.getElementById('submitCreateKeyBtn');
            submitBtn.disabled = true;
            submitBtn.textContent = 'Creating...';
            return true;
        }

        function toggleConfigDrawer(id) {
            const row = document.getElementById('settings-' + id);
            if (row) row.classList.toggle('hidden');
        }

        function copyTokenToClipboard(inputId, button) {
            const input = document.getElementById(inputId);
            if (!input) return;
            input.select();
            navigator.clipboard.writeText(input.value).then(() => {
                const targetBtn = button || document.getElementById('copyNewTokenBtn');
                if (targetBtn) {
                    const originalHtml = targetBtn.innerHTML;
                    targetBtn.innerHTML = '<span class="text-emerald-700 font-bold">Copied!</span>';
                    setTimeout(() => { targetBtn.innerHTML = originalHtml; }, 2000);
                }
                if (typeof showToast === 'function') showToast('API Key copied to clipboard!', 'success');
            });
        }

        function copyPrefix(prefix, btn) {
            navigator.clipboard.writeText(prefix).then(() => {
                const orig = btn.innerHTML;
                btn.innerHTML = '<svg class="w-3 h-3 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"></path></svg>';
                setTimeout(() => { btn.innerHTML = orig; }, 1500);
            });
        }

        function copySnippetText(btn) {
            const pre = btn.closest('.group').querySelector('pre');
            navigator.clipboard.writeText(pre.innerText).then(() => {
                const orig = btn.innerText;
                btn.innerText = 'Copied!';
                setTimeout(() => { btn.innerText = orig; }, 2000);
            });
        }

        let activeStatusFilter = 'all';

        function setFilterStatus(status, btn) {
            activeStatusFilter = status;
            document.querySelectorAll('.filter-status-btn').forEach(b => {
                b.className = 'filter-status-btn px-2.5 py-1 rounded-md text-slate-600 hover:text-slate-900 cursor-pointer';
            });
            btn.className = 'filter-status-btn px-2.5 py-1 rounded-md bg-white shadow-xs text-slate-900 cursor-pointer';
            filterKeyRows();
        }

        function filterKeyRows() {
            const search = (document.getElementById('keySearchInput').value || '').toLowerCase().trim();
            const rows = document.querySelectorAll('.key-row');
            let visibleCount = 0;

            rows.forEach(row => {
                const name = row.dataset.name || '';
                const prefix = row.dataset.prefix || '';
                const status = row.dataset.status || '';
                const show = (!search || name.includes(search) || prefix.includes(search)) &&
                             (activeStatusFilter === 'all' || status === activeStatusFilter);
                row.classList.toggle('hidden', !show);
                if (show) visibleCount++;
            });

            const noSearchRow = document.getElementById('noSearchResultsRow');
            if (noSearchRow) noSearchRow.classList.toggle('hidden', !(visibleCount === 0 && rows.length > 0));
        }

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                const modal = document.getElementById('createKeyModal');
                if (modal && !modal.classList.contains('hidden')) closeCreateModal();
            }
        });
    </script>
