    <!-- Page Header & Actions -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 mb-6">
        <div>
            <h1 class="text-xl sm:text-2xl font-bold text-slate-900 tracking-tight">API Keys</h1>
            <p class="text-body-sm text-slate-500 mt-0.5 font-medium">Manage Bearer tokens, rate limits, and IP allowlists.</p>
        </div>

        <div class="flex flex-wrap items-center gap-2.5">
            <a href="<?= e(base_url('index.php?page=docs')) ?>" class="px-3.5 py-2 text-xs font-semibold text-slate-700 bg-white border border-slate-200 rounded-lg shadow-subtle hover:bg-slate-50 hover:text-slate-900 transition-colors flex items-center gap-1.5 btn-tactile touch-manipulation">
                <svg class="w-3.5 h-3.5 text-slate-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"></path></svg>
                <span>Docs</span>
            </a>

            <form id="regenerateKeysForm" method="post" action="<?= e(base_url('index.php?page=api-key-regenerate')) ?>" class="inline-block" data-active-count="<?= (int) $activeApiKeyCount ?>" onsubmit="return confirm('Emergency only: regenerate ALL API keys? This immediately revokes all <?= (int) $activeApiKeyCount ?> active key(s) and issues one new key preserving the current scopes. Every integration using the old keys will break. To replace just one key, use Rotate on that key instead.');">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <button type="submit" class="px-3.5 py-2 text-xs font-semibold text-rose-700 bg-white border border-rose-200 rounded-lg shadow-subtle hover:bg-rose-50 transition-colors flex items-center gap-1.5 cursor-pointer">
                    <span>Regenerate All</span>
                </button>
            </form>

            <button type="button" onclick="openCreateModal()" class="px-4 py-2 text-xs font-bold text-white bg-emerald-700 hover:bg-emerald-800 rounded-lg shadow-subtle focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-emerald-600 transition flex items-center gap-1.5 btn-tactile active:scale-[0.98] touch-manipulation cursor-pointer">
                <svg class="w-3.5 h-3.5 text-emerald-100" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 4v16m8-8H4"></path></svg>
                <span>Create API Key</span>
            </button>
        </div>
    </div>

    <!-- New Credentials Reveal Banner -->
    <div id="newKeyBannerContainer" data-send-url="<?= e(public_url('api/send.php')) ?>" data-meta-url="<?= e(public_url('v21.0/1234567890/messages')) ?>" data-own-number="<?= e($ownWhatsAppNumber) ?>" data-csrf="<?= e(csrf_token()) ?>" data-active-count="<?= (int) $activeApiKeyCount ?>">
    <?php if ($newCredentials): ?>
        <div class="mb-6 p-4 sm:p-6 bg-emerald-50/80 border border-emerald-200 rounded-xl shadow-card relative overflow-hidden">
            <div class="flex items-start justify-between gap-4 mb-4">
                <div class="flex items-start gap-3">
                    <div class="w-8 h-8 rounded-lg bg-emerald-700 text-white flex items-center justify-center shrink-0">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"></path></svg>
                    </div>
                    <div>
                        <h3 class="text-sm font-bold text-slate-900 tracking-tight"><?= !empty($newCredentials['rotated']) ? 'API Key Rotated' : 'API Key Created' ?><?= !empty($newCredentials['name']) ? ' — ' . e($newCredentials['name']) : '' ?></h3>
                        <p class="text-xs text-slate-600 mt-0.5">
                            <?= !empty($newCredentials['rotated']) ? 'The old secret no longer works. ' : '' ?>Copy your token now. <strong class="text-rose-700 font-semibold">It won't be shown again.</strong>
                        </p>
                    </div>
                </div>
                <button type="button" onclick="this.closest('.mb-6').remove()" class="text-slate-500 hover:text-slate-600 p-1.5 rounded-md" aria-label="Dismiss">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                </button>
            </div>

            <div class="space-y-3">
                <div class="relative flex items-center">
                    <input id="newBearerToken" readonly value="<?= e($newCredentials['api_key']) ?>" onclick="copyTokenToClipboard('newBearerToken', document.getElementById('copyNewTokenBtn'))" class="block w-full pr-24 pl-3.5 py-2.5 text-xs border border-emerald-300 rounded-lg bg-white text-slate-900 font-mono shadow-subtle focus:outline-none focus:ring-2 focus:ring-emerald-500/20 select-all cursor-pointer">
                    <button id="copyNewTokenBtn" type="button" onclick="copyTokenToClipboard('newBearerToken', this)" class="absolute right-1.5 px-3 py-1.5 text-meta font-semibold text-slate-700 bg-slate-100 hover:bg-slate-200 border border-slate-200 rounded-md transition-colors flex items-center gap-1.5">
                        <svg class="w-3.5 h-3.5 text-slate-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 5H6a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2v-1M8 5a2 2 0 002 2h2a2 2 0 002-2M8 5a2 2 0 012-2h2a2 2 0 012 2m0 0h2a2 2 0 012 2v3m2 4H10m0 0l3-3m-3 3l3 3"></path></svg>
                        <span>Copy</span>
                    </button>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <button type="button" onclick="downloadApiKey('<?= e($newCredentials['api_key']) ?>')" class="px-3.5 py-1.5 text-xs font-semibold text-white bg-emerald-700 hover:bg-emerald-800 rounded-lg shadow-subtle transition-colors flex items-center gap-1.5">
                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"></path></svg>
                        <span>Download JSON</span>
                    </button>
                    <button type="button" onclick="document.getElementById('curlQuickSnippet').classList.toggle('hidden')" class="px-3.5 py-1.5 text-xs font-semibold text-slate-700 bg-white border border-slate-200 hover:bg-slate-50 rounded-lg shadow-subtle transition-colors flex items-center gap-1.5">
                        <svg class="w-3.5 h-3.5 text-slate-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 20l4-16m4 4l4 4-4 4M6 16l-4-4 4-4"></path></svg>
                        <span>cURL Example</span>
                    </button>
                </div>

                <div id="curlQuickSnippet" class="hidden mt-2 p-3.5 bg-slate-900 rounded-lg text-slate-200 font-mono text-meta overflow-x-auto relative group">
                    <div class="flex flex-wrap items-center justify-between gap-2 mb-2">
                        <div class="inline-flex items-center bg-slate-800 p-0.5 rounded-lg border border-slate-700 text-meta font-sans font-semibold" role="tablist" aria-label="cURL example format">
                            <button type="button" id="curlTabSimple" role="tab" aria-selected="true" onclick="switchCurlExample('simple')" class="curl-example-tab px-3 py-1 rounded-md bg-white text-slate-900 shadow-sm cursor-pointer">Simple</button>
                            <button type="button" id="curlTabMeta" role="tab" aria-selected="false" onclick="switchCurlExample('meta')" class="curl-example-tab px-3 py-1 rounded-md text-slate-300 hover:text-white cursor-pointer">Meta</button>
                        </div>
                        <button type="button" onclick="copySnippetText(this)" class="text-emerald-400 hover:text-emerald-300 font-sans text-meta cursor-pointer">Copy</button>
                    </div>
                    <pre id="curlExampleSimple" class="curl-example-panel leading-relaxed select-all">curl -X POST "<?= e(public_url('api/send.php')) ?>" \
  -H "Authorization: Bearer <?= e($newCredentials['api_key']) ?>" \
  -H "Content-Type: application/json" \
  -d '{"to": "<?= e($ownWhatsAppNumber !== '' ? $ownWhatsAppNumber : 'YOUR_NUMBER_WITH_COUNTRY_CODE') ?>", "message": "Hello from API"}'</pre>
                    <pre id="curlExampleMeta" class="curl-example-panel hidden leading-relaxed select-all">curl -X POST "<?= e(public_url('v21.0/1234567890/messages')) ?>" \
  -H "Authorization: Bearer <?= e($newCredentials['api_key']) ?>" \
  -H "Content-Type: application/json" \
  -d '{
    "messaging_product": "whatsapp",
    "recipient_type": "individual",
    "to": "<?= e($ownWhatsAppNumber !== '' ? $ownWhatsAppNumber : 'YOUR_NUMBER_WITH_COUNTRY_CODE') ?>",
    "type": "text",
    "text": { "preview_url": false, "body": "Hello from API" }
  }'</pre>
                    <p class="mt-2 font-sans text-meta text-slate-400"><?= $ownWhatsAppNumber !== '' ? 'This sends to your own linked number, so you can test safely.' : 'Replace YOUR_NUMBER_WITH_COUNTRY_CODE with a number you can test on, e.g. your own.' ?> <span id="curlMetaNote" class="hidden">Meta format: replace 1234567890 with your phone number ID if your app expects one; your paired number is always the sender.</span></p>
                </div>
            </div>
        </div>
    <?php endif; ?>
    </div>

    <!-- Credentials Table -->
    <section class="bg-white rounded-xl border border-slate-200/80 shadow-card overflow-hidden">
        <div class="px-4 sm:px-5 py-3.5 border-b border-slate-100 bg-white flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <h2 class="text-body-sm font-bold text-slate-900 tracking-tight">Your keys</h2>

            <div class="flex flex-wrap items-center gap-2">
                <div class="relative flex-1 sm:flex-initial sm:w-56 min-w-[160px]">
                    <input id="keySearchInput" type="text" placeholder="Filter by name or prefix..." oninput="filterKeyRows()" class="w-full pl-8 pr-3 py-1.5 text-xs border border-slate-200 rounded-lg bg-white shadow-subtle focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500 transition-colors">
                    <svg class="w-3.5 h-3.5 text-slate-500 absolute left-2.5 top-2.5 pointer-events-none" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                </div>
                <div class="inline-flex items-center bg-slate-100 p-0.5 rounded-lg border border-slate-200/80 text-meta font-semibold text-slate-600 shrink-0">
                    <button type="button" onclick="setFilterStatus('all', this)" class="filter-status-btn px-2.5 py-1 rounded-md bg-white shadow-sm text-slate-900 cursor-pointer">All</button>
                    <button type="button" onclick="setFilterStatus('active', this)" class="filter-status-btn px-2.5 py-1 rounded-md text-slate-600 hover:text-slate-900 cursor-pointer">Active</button>
                    <button type="button" onclick="setFilterStatus('disabled', this)" class="filter-status-btn px-2.5 py-1 rounded-md text-slate-600 hover:text-slate-900 cursor-pointer">Disabled</button>
                </div>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse whitespace-nowrap">
                <thead>
                    <tr class="bg-slate-50/70 text-meta font-bold text-slate-500 uppercase tracking-widest border-b border-slate-100 font-mono">
                        <th class="px-4 py-3 w-14">#</th>
                        <th class="px-4 py-3">Key</th>
                        <th class="px-4 py-3">Scopes / Status</th>
                        <th class="px-4 py-3">Expires</th>
                        <th class="px-4 py-3 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody id="apiKeysTableBody" class="divide-y divide-slate-100">
                    <?php foreach ($apiKeys as $idx => $key):
                        $isRevoked = !empty($key['revoked_at']) || $key['status'] !== 'active';
                        $isExpired = !empty($key['expires_at']) && strtotime((string) $key['expires_at'] . ' UTC') <= time();
                        $isActiveKey = !$isRevoked && !$isExpired;
                        $statusLabel = $isExpired ? 'Expired' : (!empty($key['revoked_at']) ? 'Revoked' : ucfirst((string) $key['status']));
                        $rawScopes = trim((string) ($key['scopes'] ?? '*'));
                        $scopeList = array_values(array_filter(array_map('trim', explode(',', $rawScopes))));
                        $allScopes = ['send', 'read', 'chat', 'memory', 'tools', 'contacts', 'groups'];
                        $hasAllScopes = $rawScopes === '*' || (count($scopeList) >= count($allScopes) && array_diff($allScopes, $scopeList) === []);
                        $scopesText = $hasAllScopes ? 'all (*)' : $rawScopes;
                        $modalPayload = [
                            'id' => (int) $key['id'],
                            'name' => (string) $key['name'],
                            'key_prefix' => (string) $key['key_prefix'],
                            'status' => (string) $key['status'],
                            'status_label' => $statusLabel,
                            'is_active' => $isActiveKey,
                            'is_revoked' => !empty($key['revoked_at']),
                            'scopes' => $scopesText,
                            'expires_label' => !empty($key['expires_at']) ? date('M j, Y', strtotime((string) $key['expires_at'])) : 'Never',
                            'rate_per_minute' => (int) $key['rate_per_minute'],
                            'rate_per_hour' => (int) $key['rate_per_hour'],
                            'rate_per_day' => (int) $key['rate_per_day'],
                            'ip_allowlist' => (string) ($key['ip_allowlist'] ?? ''),
                            'allow_humanize' => !empty($key['allow_humanize']),
                        ];
                    ?>
                        <tr id="keyRow-<?= (int) $key['id'] ?>" class="key-row hover:bg-slate-50/70 transition-colors" data-id="<?= (int) $key['id'] ?>" data-name="<?= e(strtolower($key['name'])) ?>" data-prefix="<?= e(strtolower($key['key_prefix'])) ?>" data-status="<?= e($key['status']) ?>">
                            <td class="key-sno px-4 py-3 text-xs font-mono text-slate-500"><?= $idx + 1 ?></td>
                            <td class="px-4 py-3">
                                <div class="text-body-sm font-semibold text-slate-900"><?= e($key['name']) ?></div>
                                <div class="text-meta font-mono text-slate-500 mt-0.5 flex items-center gap-1.5">
                                    <span><?= e($key['key_prefix']) ?>••••</span>
                                    <button type="button" onclick="copyPrefix('<?= e($key['key_prefix']) ?>', this)" class="text-slate-500 hover:text-slate-600 transition-colors cursor-pointer" title="Copy prefix">
                                        <i data-lucide="copy" class="w-3 h-3"></i>
                                    </button>
                                </div>
                            </td>
                            <td class="key-scope-cell px-4 py-3">
                                <?php if ($isActiveKey): ?>
                                    <span class="px-2 py-0.5 text-meta font-mono font-semibold bg-emerald-50 text-emerald-700 rounded-md border border-emerald-200/80 inline-flex items-center gap-1.5">
                                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>
                                        <?= e($scopesText) ?>
                                    </span>
                                <?php else: ?>
                                    <span class="px-2 py-0.5 text-meta font-semibold rounded-md border inline-flex items-center gap-1.5 bg-slate-100 text-slate-600 border-slate-200">
                                        <span class="w-1.5 h-1.5 rounded-full bg-slate-400"></span>
                                        <?= e($statusLabel) ?>
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td class="px-4 py-3 text-meta font-mono text-slate-500">
                                <?= e($modalPayload['expires_label']) ?>
                            </td>
                            <td class="px-4 py-3 text-right">
                                <div class="inline-flex items-center gap-1.5">
                                    <?php if ($isActiveKey): ?>
                                        <button type="button" class="inline-flex items-center gap-1.5 px-2.5 py-1 text-meta font-medium text-amber-800 bg-white border border-amber-300 rounded-md hover:bg-amber-50 transition-colors cursor-pointer" onclick="openRotateKeyModal(<?= (int) $key['id'] ?>, <?= e(json_encode((string) $key['name'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)) ?>, <?= e(json_encode((string) $key['key_prefix'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)) ?>)" title="Replace only this key's secret">
                                            <i data-lucide="refresh-cw" class="w-3 h-3 text-amber-600"></i>
                                            <span>Rotate</span>
                                        </button>
                                    <?php endif; ?>
                                    <button type="button" class="key-manage-btn inline-flex items-center gap-1.5 px-2.5 py-1 text-meta font-medium text-slate-700 bg-white border border-slate-300 rounded-md hover:bg-slate-50 transition-colors cursor-pointer" data-key='<?= e(json_encode($modalPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)) ?>' onclick="openApiKeyActionModal(JSON.parse(this.dataset.key))">
                                        <i data-lucide="sliders-horizontal" class="w-3 h-3 text-slate-500"></i>
                                        <span>Manage</span>
                                    </button>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                    <?php if (!$apiKeys): ?>
                        <tr id="emptyTableRow" class="whitespace-normal">
                            <td colspan="5" class="px-5 py-12 text-center">
                                <p class="text-body-sm font-semibold text-slate-900">No API keys yet</p>
                                <p class="text-xs text-slate-500 mt-1 mb-4">Create a Bearer token to authenticate REST API requests.</p>
                                <button type="button" onclick="openCreateModal()" class="px-4 py-2 text-xs font-bold text-white bg-emerald-700 hover:bg-emerald-800 rounded-lg shadow-subtle transition-colors inline-flex items-center gap-1.5 cursor-pointer">
                                    <i data-lucide="plus" class="w-3.5 h-3.5"></i>
                                    <span>Create API Key</span>
                                </button>
                            </td>
                        </tr>
                    <?php endif; ?>
                    <tr id="noSearchResultsRow" class="hidden whitespace-normal">
                        <td colspan="5" class="px-5 py-8 text-center text-xs text-slate-500">
                            No API keys match your filter.
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>

    <!-- Compact Action Popup Modal -->
    <div id="apiKeyActionModal" class="fixed inset-0 z-50 hidden opacity-0 transition-opacity duration-150" role="dialog" aria-modal="true" aria-labelledby="akModalName">
        <div class="fixed inset-0 bg-slate-900/45 backdrop-blur-[1px]" onclick="closeApiKeyActionModal()"></div>
        <div class="fixed inset-0 z-10 flex items-center justify-center p-4">
            <div id="apiKeyActionPanel" class="w-full max-w-md rounded-xl bg-white border border-slate-200 shadow-2xl overflow-hidden transform scale-95 opacity-0 transition duration-150 ease-out">
                <!-- Header -->
                <div class="px-5 py-3.5 border-b border-slate-200 flex items-center justify-between gap-3">
                    <div class="flex items-center gap-2 min-w-0">
                        <h3 id="akModalName" class="text-sm font-semibold text-slate-900 truncate"></h3>
                        <span id="akModalStatusBadge" class="px-2 py-0.5 rounded text-meta font-semibold border shrink-0"></span>
                    </div>
                    <button type="button" onclick="closeApiKeyActionModal()" class="text-slate-500 hover:text-slate-700 p-1 rounded-md hover:bg-slate-100 transition-colors cursor-pointer" aria-label="Close">
                        <i data-lucide="x" class="w-4 h-4"></i>
                    </button>
                </div>

                <!-- Structured 3-Column Metadata Strip -->
                <div class="grid grid-cols-3 divide-x divide-slate-200 border-b border-slate-200 bg-slate-50/70 text-meta">
                    <div class="px-3.5 py-2 min-w-0">
                        <span class="block text-meta font-medium uppercase tracking-wider text-slate-500">Prefix</span>
                        <span id="akModalPrefix" class="font-mono font-semibold text-slate-800 truncate block mt-0.5"></span>
                    </div>
                    <div class="px-3.5 py-2 min-w-0">
                        <span class="block text-meta font-medium uppercase tracking-wider text-slate-500">Scopes</span>
                        <span id="akModalScopes" class="font-mono font-semibold text-slate-800 truncate block mt-0.5"></span>
                    </div>
                    <div class="px-3.5 py-2 min-w-0">
                        <span class="block text-meta font-medium uppercase tracking-wider text-slate-500">Expires</span>
                        <span id="akModalExpires" class="font-mono font-semibold text-slate-800 truncate block mt-0.5"></span>
                    </div>
                </div>

                <!-- Edit Limits Form -->
                <form id="akLimitsForm" method="post" action="<?= e(base_url('index.php?page=api-key-limits')) ?>" onsubmit="submitApiKeyLimits(event)" class="p-5 space-y-3.5">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="id" id="akModalLimitsId" value="">

                    <div class="grid grid-cols-3 gap-2.5">
                        <label class="block">
                            <span class="block text-meta font-medium text-slate-600 mb-1">Per minute</span>
                            <input name="rate_per_minute" id="akModalRateMin" type="number" min="1" max="300" class="w-full px-2.5 py-1.5 text-xs border border-slate-300 rounded-md bg-white font-mono">
                        </label>
                        <label class="block">
                            <span class="block text-meta font-medium text-slate-600 mb-1">Per hour</span>
                            <input name="rate_per_hour" id="akModalRateHour" type="number" min="1" max="5000" class="w-full px-2.5 py-1.5 text-xs border border-slate-300 rounded-md bg-white font-mono">
                        </label>
                        <label class="block">
                            <span class="block text-meta font-medium text-slate-600 mb-1">Per day</span>
                            <input name="rate_per_day" id="akModalRateDay" type="number" min="1" max="50000" class="w-full px-2.5 py-1.5 text-xs border border-slate-300 rounded-md bg-white font-mono">
                        </label>
                    </div>

                    <label class="block">
                        <span class="block text-meta font-medium text-slate-600 mb-1">IP Allowlist <span class="text-slate-500 font-normal">(blank = any)</span></span>
                        <input name="ip_allowlist" id="akModalIpAllowlist" placeholder="192.168.1.1, 10.0.0.0/24" class="w-full px-2.5 py-1.5 text-xs border border-slate-300 rounded-md bg-white font-mono">
                    </label>

                    <div class="flex items-center justify-between pt-1">
                        <label class="flex items-center gap-2 cursor-pointer select-none">
                            <input type="checkbox" name="allow_humanize" id="akModalHumanize" value="1" class="w-3.5 h-3.5 rounded border-slate-300 text-slate-900">
                            <span class="text-xs font-medium text-slate-700">Humanized delivery</span>
                        </label>
                        <button type="submit" class="px-3.5 py-1.5 text-xs font-medium text-white bg-slate-900 hover:bg-slate-800 rounded-md transition-colors cursor-pointer">
                            Save Changes
                        </button>
                    </div>
                </form>

                <!-- Footer: Status / Revoke / Delete Actions -->
                <div class="px-5 py-3 bg-slate-50 border-t border-slate-200 flex items-center justify-between gap-2">
                    <div class="flex items-center gap-2">
                        <form id="akStatusForm" method="post" action="<?= e(base_url('index.php?page=api-key-status')) ?>" class="inline">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="id" id="akStatusId" value="">
                            <input type="hidden" name="status" id="akStatusValue" value="">
                            <button type="submit" id="akStatusBtn" class="px-2.5 py-1.5 text-xs font-medium rounded-md border bg-white transition-colors cursor-pointer"></button>
                        </form>

                        <form id="akRevokeForm" method="post" action="<?= e(base_url('index.php?page=api-key-revoke')) ?>" class="inline">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="id" id="akRevokeId" value="">
                            <button type="button" id="akRevokeBtn" onclick="confirmInlineAction(this, 'akRevokeForm', 'Confirm Revoke?')" class="px-2.5 py-1.5 text-xs font-medium text-amber-700 border border-amber-200 bg-white hover:bg-amber-50 rounded-md transition-colors cursor-pointer">
                                Revoke
                            </button>
                        </form>
                    </div>

                    <form id="akDeleteForm" method="post" action="<?= e(base_url('index.php?page=api-key-delete')) ?>" class="inline">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="id" id="akDeleteId" value="">
                        <button type="button" id="akDeleteBtn" onclick="confirmInlineAction(this, 'akDeleteForm', 'Confirm Delete?')" class="inline-flex items-center gap-1 px-2.5 py-1.5 text-xs font-medium text-rose-700 border border-rose-200 bg-white hover:bg-rose-50 rounded-md transition-colors cursor-pointer">
                            <i data-lucide="trash-2" class="w-3 h-3"></i>
                            <span>Delete</span>
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- Rotate Single API Key Modal -->
    <div id="rotateKeyModal" class="fixed inset-0 z-50 hidden opacity-0 transition-opacity duration-150" role="dialog" aria-modal="true" aria-labelledby="rotateKeyTitle">
        <div class="fixed inset-0 bg-slate-900/45 backdrop-blur-[1px]" onclick="closeRotateKeyModal()"></div>
        <div class="fixed inset-0 z-10 flex items-center justify-center p-4">
            <div id="rotateKeyPanel" class="w-full max-w-md rounded-xl bg-white border border-slate-200 shadow-2xl overflow-hidden transform scale-95 opacity-0 transition duration-150 ease-out">
                <div class="px-5 py-3.5 border-b border-slate-200 flex items-center justify-between gap-3">
                    <h3 id="rotateKeyTitle" class="text-sm font-semibold text-slate-900 truncate">Rotate API key</h3>
                    <button type="button" onclick="closeRotateKeyModal()" class="text-slate-500 hover:text-slate-700 p-1 rounded-md hover:bg-slate-100 transition-colors cursor-pointer" aria-label="Close">
                        <i data-lucide="x" class="w-4 h-4"></i>
                    </button>
                </div>
                <form id="rotateKeyForm" method="post" action="<?= e(base_url('index.php?page=api-key-rotate')) ?>" onsubmit="return handleRotateKeySubmit(event)" class="p-5 space-y-3.5">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="id" id="rotateKeyId" value="">
                    <p class="text-xs text-slate-600 leading-relaxed">
                        A new secret will be issued for <strong id="rotateKeyName" class="text-slate-900"></strong>
                        (<span id="rotateKeyPrefix" class="font-mono"></span>••••).
                        The <strong class="text-rose-700">old secret stops working immediately</strong>, so update every integration using this key.
                        Its name, scopes, limits and expiry stay the same, and your other keys are not affected.
                    </p>
                    <div id="rotateReauthWrap" class="<?= (!has_recent_reauth($_SESSION) && !empty($user['password_hash'])) ? '' : 'hidden' ?>">
                        <label class="block text-meta font-semibold text-slate-700 mb-1">Current Password (Required to rotate key)</label>
                        <input id="rotateCurrentPassword" name="current_password" type="password" <?= (!has_recent_reauth($_SESSION) && !empty($user['password_hash'])) ? 'required' : 'disabled' ?> autocomplete="current-password" placeholder="Confirm account password" class="block w-full px-3 py-1.5 text-xs border border-slate-200 rounded-lg bg-white">
                    </div>
                    <div class="flex flex-col-reverse sm:flex-row items-stretch sm:items-center justify-end gap-2 pt-1">
                        <button type="button" onclick="closeRotateKeyModal()" class="px-3.5 py-2 text-xs font-semibold text-slate-600 hover:text-slate-900 hover:bg-slate-100 rounded-lg transition-colors cursor-pointer text-center">Cancel</button>
                        <button id="submitRotateKeyBtn" type="submit" class="px-4 py-2 text-xs font-bold text-white bg-amber-600 hover:bg-amber-700 rounded-lg shadow-subtle transition-colors cursor-pointer">Rotate Key</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Regenerate All Re-auth Modal (shown only if session re-auth expired) -->
    <div id="reauthRegenerateModal" class="fixed inset-0 z-50 hidden opacity-0 transition-opacity duration-150" role="dialog" aria-modal="true" aria-labelledby="reauthRegenerateTitle">
        <div class="fixed inset-0 bg-slate-900/45 backdrop-blur-[1px]" onclick="closeReauthRegenerateModal()"></div>
        <div class="fixed inset-0 z-10 flex items-center justify-center p-4">
            <div id="reauthRegeneratePanel" class="w-full max-w-sm rounded-xl bg-white border border-slate-200 shadow-2xl overflow-hidden transform scale-95 opacity-0 transition duration-150 ease-out">
                <div class="px-5 py-3.5 border-b border-slate-200 flex items-center justify-between gap-3">
                    <h3 id="reauthRegenerateTitle" class="text-sm font-semibold text-slate-900">Confirm password</h3>
                    <button type="button" onclick="closeReauthRegenerateModal()" class="text-slate-500 hover:text-slate-700 p-1 rounded-md hover:bg-slate-100 transition-colors cursor-pointer" aria-label="Close">
                        <i data-lucide="x" class="w-4 h-4"></i>
                    </button>
                </div>
                <form id="reauthRegenerateForm" method="post" action="<?= e(base_url('index.php?page=api-key-regenerate')) ?>" onsubmit="return handleReauthRegenerateSubmit(event)" class="p-5 space-y-3.5">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <p class="text-xs text-slate-600">Enter your current password to revoke all active keys and issue a new one.</p>
                    <div>
                        <label for="regenCurrentPassword" class="block text-meta font-semibold text-slate-700 mb-1">Current Password</label>
                        <input id="regenCurrentPassword" name="current_password" type="password" required autocomplete="current-password" placeholder="Confirm account password" class="block w-full px-3 py-1.5 text-xs border border-slate-200 rounded-lg bg-white">
                    </div>
                    <div class="flex items-center justify-end gap-2 pt-1">
                        <button type="button" onclick="closeReauthRegenerateModal()" class="px-3.5 py-2 text-xs font-semibold text-slate-600 hover:bg-slate-100 rounded-lg transition-colors cursor-pointer">Cancel</button>
                        <button id="submitReauthRegenerateBtn" type="submit" class="px-4 py-2 text-xs font-bold text-white bg-rose-600 hover:bg-rose-700 rounded-lg shadow-subtle transition-colors cursor-pointer">Regenerate All</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Single-Step Create API Key Modal -->
    <div id="createKeyModal" class="fixed inset-0 z-50 overflow-y-auto hidden" aria-labelledby="modal-title" role="dialog" aria-modal="true">
        <div class="fixed inset-0 bg-slate-900/50 backdrop-blur-sm transition-opacity opacity-0" id="createKeyBackdrop" onclick="closeCreateModal()"></div>

        <div class="min-h-full flex items-center justify-center p-3 sm:p-4">
            <div id="createKeyCard" class="relative bg-white rounded-xl sm:rounded-2xl border border-slate-200 shadow-2xl text-left overflow-hidden transform transition sm:max-w-md w-full scale-95 opacity-0 max-h-[92dvh] overflow-y-auto">
                <div class="px-4 py-3 border-b border-slate-100 flex items-center justify-between">
                    <h3 class="text-body-sm sm:text-sm font-bold text-slate-900 tracking-tight" id="modal-title">Create API Key</h3>
                    <button type="button" onclick="closeCreateModal()" class="w-8 h-8 rounded-lg text-slate-500 hover:text-slate-600 hover:bg-slate-100 flex items-center justify-center transition-colors cursor-pointer touch-manipulation" aria-label="Close">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                    </button>
                </div>

                <form id="createApiKeyForm" method="post" action="<?= e(base_url('index.php?page=credentials')) ?>" onsubmit="return handleFormSubmit(event)" autocomplete="off" class="p-4 space-y-3">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">

                    <div>
                        <label for="modalKeyNameInput" class="block text-meta font-semibold text-slate-700 mb-1">
                            Name <span class="text-rose-500">*</span>
                        </label>
                        <input id="modalKeyNameInput" name="name" type="text" autocomplete="off" data-lpignore="true" data-1p-ignore="true" placeholder="Production API" required class="block w-full px-3 py-1.5 text-xs placeholder:text-meta placeholder:text-slate-500 border border-slate-200 rounded-lg bg-white text-slate-900 shadow-subtle focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500">
                    </div>

                    <div>
                        <label class="block text-meta font-semibold text-slate-700 mb-1">Rate Limit Preset</label>
                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-1.5">
                            <button type="button" onclick="applyLimitTemplate(20, 300, 1000, this)" class="limit-template-btn p-2 rounded-lg border border-emerald-500 bg-emerald-50/50 text-left transition-colors cursor-pointer flex sm:block items-center justify-between">
                                <div class="text-meta font-bold text-emerald-950">Standard</div>
                                <div class="text-meta text-emerald-700 font-mono">20/m &bull; 300/h</div>
                            </button>
                            <button type="button" onclick="applyLimitTemplate(60, 1200, 10000, this)" class="limit-template-btn p-2 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 text-left transition-colors cursor-pointer flex sm:block items-center justify-between">
                                <div class="text-meta font-bold text-slate-900">High Volume</div>
                                <div class="text-meta text-slate-500 font-mono">60/m &bull; 1.2k/h</div>
                            </button>
                            <button type="button" onclick="applyLimitTemplate(5, 60, 500, this)" class="limit-template-btn p-2 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 text-left transition-colors cursor-pointer flex sm:block items-center justify-between">
                                <div class="text-meta font-bold text-slate-900">Strict</div>
                                <div class="text-meta text-slate-500 font-mono">5/m &bull; 60/h</div>
                            </button>
                        </div>
                    </div>

                    <div class="grid grid-cols-3 gap-2">
                        <div>
                            <label class="block text-meta sm:text-meta font-semibold text-slate-700 mb-1">Per minute</label>
                            <input id="rateMinuteInput" name="rate_per_minute" type="number" min="1" max="300" value="20" autocomplete="off" required class="block w-full px-2.5 py-1.5 text-xs border border-slate-200 rounded-lg bg-white font-mono tabular-nums">
                        </div>
                        <div>
                            <label class="block text-meta sm:text-meta font-semibold text-slate-700 mb-1">Per hour</label>
                            <input id="rateHourInput" name="rate_per_hour" type="number" min="1" max="5000" value="300" autocomplete="off" required class="block w-full px-2.5 py-1.5 text-xs border border-slate-200 rounded-lg bg-white font-mono tabular-nums">
                        </div>
                        <div>
                            <label class="block text-meta sm:text-meta font-semibold text-slate-700 mb-1">Per day</label>
                            <input id="rateDayInput" name="rate_per_day" type="number" min="1" max="50000" value="1000" autocomplete="off" required class="block w-full px-2.5 py-1.5 text-xs border border-slate-200 rounded-lg bg-white font-mono tabular-nums">
                        </div>
                    </div>

                    <div>
                        <label class="block text-meta font-semibold text-slate-700 mb-1.5">Scopes</label>
                        <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 text-meta">
                            <?php foreach (['send' => 'Send', 'read' => 'Read', 'chat' => 'Chat', 'memory' => 'Memory', 'tools' => 'Tools', 'contacts' => 'Contacts', 'groups' => 'Groups'] as $scVal => $scLabel): ?>
                                <label class="flex items-center gap-1.5 cursor-pointer select-none">
                                    <input type="checkbox" name="scopes[]" value="<?= e($scVal) ?>" <?= in_array($scVal, ['send', 'read'], true) ? 'checked' : '' ?> class="w-3.5 h-3.5 rounded border-slate-300 text-emerald-700 focus:ring-emerald-500">
                                    <span class="text-slate-700 font-medium"><?= e($scLabel) ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div>
                        <label class="block text-meta font-semibold text-slate-700 mb-1">Expires At <span class="text-slate-500 font-normal">(optional, blank = never)</span></label>
                        <input name="expires_at" type="datetime-local" class="block w-full px-3 py-1.5 text-xs border border-slate-200 rounded-lg bg-white font-mono">
                    </div>

                    <div>
                        <label class="block text-meta font-semibold text-slate-700 mb-1">IP Allowlist <span class="text-slate-500 font-normal">(optional)</span></label>
                        <input name="ip_allowlist" type="text" autocomplete="off" data-lpignore="true" data-1p-ignore="true" placeholder="192.168.1.1 (blank = any)" class="block w-full px-3 py-1.5 text-xs placeholder:text-meta placeholder:text-slate-500 border border-slate-200 rounded-lg bg-white font-mono">
                    </div>

                    <label class="flex items-center gap-2 cursor-pointer select-none pt-0.5">
                        <input type="checkbox" name="allow_humanize" value="1" checked class="w-4 h-4 rounded border-slate-300 text-emerald-700 focus:ring-emerald-500 cursor-pointer">
                        <span class="text-meta sm:text-xs font-medium text-slate-700">Humanized delivery</span>
                    </label>

                    <div id="createReauthWrap" class="pt-1 <?= (!has_recent_reauth($_SESSION) && !empty($user['password_hash'])) ? '' : 'hidden' ?>">
                        <label class="block text-meta font-semibold text-slate-700 mb-1">Current Password (Required to mint key)</label>
                        <input id="createCurrentPassword" name="current_password" type="password" <?= (!has_recent_reauth($_SESSION) && !empty($user['password_hash'])) ? 'required' : 'disabled' ?> autocomplete="current-password" placeholder="Confirm account password" class="block w-full px-3 py-1.5 text-xs border border-slate-200 rounded-lg bg-white">
                    </div>

                    <div class="pt-3 border-t border-slate-100 flex flex-col-reverse sm:flex-row items-stretch sm:items-center justify-end gap-2">
                        <button type="button" onclick="closeCreateModal()" class="px-3.5 py-2 text-xs font-semibold text-slate-600 hover:text-slate-900 hover:bg-slate-100 rounded-lg transition-colors cursor-pointer text-center">
                            Cancel
                        </button>
                        <button id="submitCreateKeyBtn" type="submit" class="px-4 py-2 text-xs font-bold text-white bg-emerald-700 hover:bg-emerald-800 rounded-lg shadow-subtle transition-colors inline-flex items-center justify-center gap-1.5 cursor-pointer">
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
                btn.className = 'limit-template-btn p-2 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 text-left transition-colors cursor-pointer flex sm:block items-center justify-between';
                const title = btn.querySelector('div:first-child');
                const sub = btn.querySelector('div:last-child');
                if (title) title.className = 'text-meta font-bold text-slate-900';
                if (sub) sub.className = 'text-meta text-slate-500 font-mono';
            });

            btnElement.className = 'limit-template-btn p-2 rounded-lg border border-emerald-500 bg-emerald-50/50 text-left transition-colors cursor-pointer flex sm:block items-center justify-between';
            const title = btnElement.querySelector('div:first-child');
            const sub = btnElement.querySelector('div:last-child');
            if (title) title.className = 'text-meta font-bold text-emerald-950';
            if (sub) sub.className = 'text-meta text-emerald-700 font-mono';
        }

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

        function updateActiveKeyCount(count) {
            const n = Math.max(0, Number(count || 0));
            const bannerWrap = document.getElementById('newKeyBannerContainer');
            const regenForm = document.getElementById('regenerateKeysForm');
            if (bannerWrap) bannerWrap.dataset.activeCount = String(n);
            if (regenForm) regenForm.dataset.activeCount = String(n);
        }

        function renumberKeyRows() {
            document.querySelectorAll('#apiKeysTableBody .key-row .key-sno').forEach((cell, i) => {
                cell.textContent = String(i + 1);
            });
        }

        function renderNewKeyBanner(creds) {
            const container = document.getElementById('newKeyBannerContainer');
            if (!container || !creds || !creds.api_key) return;
            const token = String(creds.api_key);
            const safeToken = escapeKeyHtml(token);
            const isRotated = !!creds.rotated;
            const titleName = creds.name ? ' — ' + escapeKeyHtml(creds.name) : '';
            const sendUrl = escapeKeyHtml(container.dataset.sendUrl || '');
            const metaUrl = escapeKeyHtml(container.dataset.metaUrl || '');
            const ownNumber = String(container.dataset.ownNumber || '');
            const testTo = escapeKeyHtml(ownNumber !== '' ? ownNumber : 'YOUR_NUMBER_WITH_COUNTRY_CODE');
            const testNote = ownNumber !== ''
                ? 'This sends to your own linked number, so you can test safely.'
                : 'Replace YOUR_NUMBER_WITH_COUNTRY_CODE with a number you can test on, e.g. your own.';

            container.innerHTML = `<div class="mb-6 p-4 sm:p-6 bg-emerald-50/80 border border-emerald-200 rounded-xl shadow-card relative overflow-hidden">
                <div class="flex items-start justify-between gap-4 mb-4">
                    <div class="flex items-start gap-3">
                        <div class="w-8 h-8 rounded-lg bg-emerald-700 text-white flex items-center justify-center shrink-0">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"></path></svg>
                        </div>
                        <div>
                            <h3 class="text-sm font-bold text-slate-900 tracking-tight">${isRotated ? 'API Key Rotated' : 'API Key Created'}${titleName}</h3>
                            <p class="text-xs text-slate-600 mt-0.5">
                                ${isRotated ? 'The old secret no longer works. ' : ''}Copy your token now. <strong class="text-rose-700 font-semibold">It won't be shown again.</strong>
                            </p>
                        </div>
                    </div>
                    <button type="button" onclick="this.closest('.mb-6').remove()" class="text-slate-500 hover:text-slate-600 p-1.5 rounded-md" aria-label="Dismiss">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                    </button>
                </div>
                <div class="space-y-3">
                    <div class="relative flex items-center">
                        <input id="newBearerToken" readonly value="${safeToken}" onclick="copyTokenToClipboard('newBearerToken', document.getElementById('copyNewTokenBtn'))" class="block w-full pr-24 pl-3.5 py-2.5 text-xs border border-emerald-300 rounded-lg bg-white text-slate-900 font-mono shadow-subtle focus:outline-none focus:ring-2 focus:ring-emerald-500/20 select-all cursor-pointer">
                        <button id="copyNewTokenBtn" type="button" onclick="copyTokenToClipboard('newBearerToken', this)" class="absolute right-1.5 px-3 py-1.5 text-meta font-semibold text-slate-700 bg-slate-100 hover:bg-slate-200 border border-slate-200 rounded-md transition-colors flex items-center gap-1.5">
                            <svg class="w-3.5 h-3.5 text-slate-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 5H6a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2v-1M8 5a2 2 0 002 2h2a2 2 0 002-2M8 5a2 2 0 012-2h2a2 2 0 012 2m0 0h2a2 2 0 012 2v3m2 4H10m0 0l3-3m-3 3l3 3"></path></svg>
                            <span>Copy</span>
                        </button>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <button type="button" id="downloadNewKeyBtn" class="px-3.5 py-1.5 text-xs font-semibold text-white bg-emerald-700 hover:bg-emerald-800 rounded-lg shadow-subtle transition-colors flex items-center gap-1.5">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"></path></svg>
                            <span>Download JSON</span>
                        </button>
                        <button type="button" onclick="document.getElementById('curlQuickSnippet').classList.toggle('hidden')" class="px-3.5 py-1.5 text-xs font-semibold text-slate-700 bg-white border border-slate-200 hover:bg-slate-50 rounded-lg shadow-subtle transition-colors flex items-center gap-1.5">
                            <svg class="w-3.5 h-3.5 text-slate-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 20l4-16m4 4l4 4-4 4M6 16l-4-4 4-4"></path></svg>
                            <span>cURL Example</span>
                        </button>
                    </div>
                    <div id="curlQuickSnippet" class="hidden mt-2 p-3.5 bg-slate-900 rounded-lg text-slate-200 font-mono text-meta overflow-x-auto relative group">
                        <div class="flex flex-wrap items-center justify-between gap-2 mb-2">
                            <div class="inline-flex items-center bg-slate-800 p-0.5 rounded-lg border border-slate-700 text-meta font-sans font-semibold" role="tablist" aria-label="cURL example format">
                                <button type="button" id="curlTabSimple" role="tab" aria-selected="true" onclick="switchCurlExample('simple')" class="curl-example-tab px-3 py-1 rounded-md bg-white text-slate-900 shadow-sm cursor-pointer">Simple</button>
                                <button type="button" id="curlTabMeta" role="tab" aria-selected="false" onclick="switchCurlExample('meta')" class="curl-example-tab px-3 py-1 rounded-md text-slate-300 hover:text-white cursor-pointer">Meta</button>
                            </div>
                            <button type="button" onclick="copySnippetText(this)" class="text-emerald-400 hover:text-emerald-300 font-sans text-meta cursor-pointer">Copy</button>
                        </div>
                        <pre id="curlExampleSimple" class="curl-example-panel leading-relaxed select-all">curl -X POST "${sendUrl}" \\
  -H "Authorization: Bearer ${safeToken}" \\
  -H "Content-Type: application/json" \\
  -d '{"to": "${testTo}", "message": "Hello from API"}'</pre>
                        <pre id="curlExampleMeta" class="curl-example-panel hidden leading-relaxed select-all">curl -X POST "${metaUrl}" \\
  -H "Authorization: Bearer ${safeToken}" \\
  -H "Content-Type: application/json" \\
  -d '{
    "messaging_product": "whatsapp",
    "recipient_type": "individual",
    "to": "${testTo}",
    "type": "text",
    "text": { "preview_url": false, "body": "Hello from API" }
  }'</pre>
                        <p class="mt-2 font-sans text-meta text-slate-400">${testNote} <span id="curlMetaNote" class="hidden">Meta format: replace 1234567890 with your phone number ID if your app expects one; your paired number is always the sender.</span></p>
                    </div>
                </div>
            </div>`;

            const dlBtn = document.getElementById('downloadNewKeyBtn');
            if (dlBtn) dlBtn.addEventListener('click', () => downloadApiKey(token));
            container.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }

        function buildKeyRowHtml(key, idx) {
            const id = Number(key.id) || 0;
            const name = String(key.name || '');
            const prefix = String(key.key_prefix || '');
            const scopes = String(key.scopes || 'all (*)');
            const status = String(key.status || 'active');
            const statusLabel = String(key.status_label || (key.is_active ? 'Active' : 'Disabled'));
            const expiresLabel = String(key.expires_label || 'Never');
            const isActive = !!key.is_active;
            const payloadAttr = escapeKeyHtml(JSON.stringify(key)).replace(/'/g, '&#039;');
            const nameJsonAttr = escapeKeyHtml(JSON.stringify(name)).replace(/'/g, '&#039;');
            const prefixJsonAttr = escapeKeyHtml(JSON.stringify(prefix)).replace(/'/g, '&#039;');
            const safePrefixArg = escapeKeyHtml(prefix).replace(/'/g, '&#039;');

            return `<tr id="keyRow-${id}" class="key-row hover:bg-slate-50/70 transition-colors" data-id="${id}" data-name="${escapeKeyHtml(name.toLowerCase())}" data-prefix="${escapeKeyHtml(prefix.toLowerCase())}" data-status="${escapeKeyHtml(status)}">
                <td class="key-sno px-4 py-3 text-xs font-mono text-slate-500">${idx}</td>
                <td class="px-4 py-3">
                    <div class="text-body-sm font-semibold text-slate-900">${escapeKeyHtml(name)}</div>
                    <div class="text-meta font-mono text-slate-500 mt-0.5 flex items-center gap-1.5">
                        <span>${escapeKeyHtml(prefix)}••••</span>
                        <button type="button" onclick="copyPrefix('${safePrefixArg}', this)" class="text-slate-500 hover:text-slate-600 transition-colors cursor-pointer" title="Copy prefix">
                            <i data-lucide="copy" class="w-3 h-3"></i>
                        </button>
                    </div>
                </td>
                <td class="key-scope-cell px-4 py-3">
                    ${isActive
                        ? `<span class="px-2 py-0.5 text-meta font-mono font-semibold bg-emerald-50 text-emerald-700 rounded-md border border-emerald-200/80 inline-flex items-center gap-1.5"><span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>${escapeKeyHtml(scopes)}</span>`
                        : `<span class="px-2 py-0.5 text-meta font-semibold rounded-md border inline-flex items-center gap-1.5 bg-slate-100 text-slate-600 border-slate-200"><span class="w-1.5 h-1.5 rounded-full bg-slate-400"></span>${escapeKeyHtml(statusLabel)}</span>`}
                </td>
                <td class="px-4 py-3 text-meta font-mono text-slate-500">${escapeKeyHtml(expiresLabel)}</td>
                <td class="px-4 py-3 text-right">
                    <div class="inline-flex items-center gap-1.5">
                        ${isActive
                            ? `<button type="button" class="inline-flex items-center gap-1.5 px-2.5 py-1 text-meta font-medium text-amber-800 bg-white border border-amber-300 rounded-md hover:bg-amber-50 transition-colors cursor-pointer" onclick='openRotateKeyModal(${id}, ${nameJsonAttr}, ${prefixJsonAttr})' title="Replace only this key's secret"><i data-lucide="refresh-cw" class="w-3 h-3 text-amber-600"></i><span>Rotate</span></button>`
                            : ''}
                        <button type="button" class="key-manage-btn inline-flex items-center gap-1.5 px-2.5 py-1 text-meta font-medium text-slate-700 bg-white border border-slate-300 rounded-md hover:bg-slate-50 transition-colors cursor-pointer" data-key='${payloadAttr}' onclick="openApiKeyActionModal(JSON.parse(this.dataset.key))">
                            <i data-lucide="sliders-horizontal" class="w-3 h-3 text-slate-500"></i>
                            <span>Manage</span>
                        </button>
                    </div>
                </td>
            </tr>`;
        }

        function showReauthInput(wrapId, inputId) {
            const wrap = document.getElementById(wrapId);
            const input = document.getElementById(inputId);
            if (wrap) wrap.classList.remove('hidden');
            if (input) {
                input.disabled = false;
                input.required = true;
                input.focus();
            }
        }

        function openReauthRegenerateModal() {
            const modal = document.getElementById('reauthRegenerateModal');
            const panel = document.getElementById('reauthRegeneratePanel');
            const input = document.getElementById('regenCurrentPassword');
            if (!modal || !panel) return;
            if (input) input.value = '';
            modal.classList.remove('hidden');
            requestAnimationFrame(() => {
                modal.classList.remove('opacity-0');
                panel.classList.remove('scale-95', 'opacity-0');
                panel.classList.add('scale-100', 'opacity-100');
                if (input) input.focus();
            });
            if (window.refreshLucideIcons) window.refreshLucideIcons(modal);
        }

        function closeReauthRegenerateModal() {
            const modal = document.getElementById('reauthRegenerateModal');
            const panel = document.getElementById('reauthRegeneratePanel');
            if (!modal || !panel) return;
            modal.classList.add('opacity-0');
            panel.classList.remove('scale-100', 'opacity-100');
            panel.classList.add('scale-95', 'opacity-0');
            setTimeout(() => { modal.classList.add('hidden'); }, 150);
        }

        async function handleFormSubmit(event) {
            if (event) event.preventDefault();
            const form = document.getElementById('createApiKeyForm');
            const submitBtn = document.getElementById('submitCreateKeyBtn');
            if (!form || !submitBtn) return false;
            submitBtn.disabled = true;
            submitBtn.textContent = 'Creating...';
            try {
                const res = await fetch(form.action, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded',
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: new URLSearchParams(new FormData(form)).toString(),
                    credentials: 'same-origin'
                });
                const data = await res.json().catch(() => ({}));
                if (data.requires_reauth) {
                    showReauthInput('createReauthWrap', 'createCurrentPassword');
                    throw new Error(data.error || 'Confirm your password to create an API key.');
                }
                if (!res.ok || data.ok === false) {
                    throw new Error(data.error || 'Could not create API key.');
                }
                const tbody = document.getElementById('apiKeysTableBody');
                if (tbody && data.key) {
                    const emptyRow = document.getElementById('emptyTableRow');
                    if (emptyRow) emptyRow.remove();
                    tbody.insertAdjacentHTML('afterbegin', buildKeyRowHtml(data.key, 1));
                    renumberKeyRows();
                    if (window.refreshLucideIcons) window.refreshLucideIcons(tbody);
                }
                if (data.active_count !== undefined) updateActiveKeyCount(data.active_count);
                renderNewKeyBanner(data.credentials);
                form.reset();
                const pw = document.getElementById('createCurrentPassword');
                if (pw) pw.value = '';
                closeCreateModal();
                filterKeyRows();
                if (typeof showToast === 'function') showToast(data.message || 'API key created.', 'success');
            } catch (err) {
                if (typeof showToast === 'function') showToast(err.message || 'Could not create API key.', 'error');
            } finally {
                submitBtn.disabled = false;
                submitBtn.textContent = 'Create Key';
            }
            return false;
        }

        async function handleRotateKeySubmit(event) {
            if (event) event.preventDefault();
            const form = document.getElementById('rotateKeyForm');
            const submitBtn = document.getElementById('submitRotateKeyBtn');
            if (!form || !submitBtn) return false;
            submitBtn.disabled = true;
            submitBtn.textContent = 'Rotating...';
            try {
                const res = await fetch(form.action, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded',
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: new URLSearchParams(new FormData(form)).toString(),
                    credentials: 'same-origin'
                });
                const data = await res.json().catch(() => ({}));
                if (data.requires_reauth) {
                    showReauthInput('rotateReauthWrap', 'rotateCurrentPassword');
                    throw new Error(data.error || 'Confirm your password to rotate this key.');
                }
                if (!res.ok || data.ok === false) {
                    throw new Error(data.error || 'Could not rotate API key.');
                }
                if (data.key) {
                    const existing = document.getElementById('keyRow-' + data.key.id);
                    if (existing) {
                        const sno = existing.querySelector('.key-sno')?.textContent || '1';
                        existing.outerHTML = buildKeyRowHtml(data.key, sno);
                        const updated = document.getElementById('keyRow-' + data.key.id);
                        if (updated && window.refreshLucideIcons) window.refreshLucideIcons(updated);
                    }
                }
                if (data.active_count !== undefined) updateActiveKeyCount(data.active_count);
                renderNewKeyBanner(data.credentials);
                const pw = document.getElementById('rotateCurrentPassword');
                if (pw) pw.value = '';
                closeRotateKeyModal();
                filterKeyRows();
                if (typeof showToast === 'function') showToast(data.message || 'API key rotated.', 'success');
            } catch (err) {
                if (typeof showToast === 'function') showToast(err.message || 'Could not rotate API key.', 'error');
            } finally {
                submitBtn.disabled = false;
                submitBtn.textContent = 'Rotate Key';
            }
            return false;
        }

        async function executeRegenerateKeys(form, triggerBtn) {
            if (triggerBtn) triggerBtn.disabled = true;
            try {
                const res = await fetch(form.action, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded',
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: new URLSearchParams(new FormData(form)).toString(),
                    credentials: 'same-origin'
                });
                const data = await res.json().catch(() => ({}));
                if (data.requires_reauth) {
                    openReauthRegenerateModal();
                    if (typeof showToast === 'function') showToast(data.error || 'Confirm your password to regenerate all API keys.', 'error');
                    return false;
                }
                if (!res.ok || data.ok === false) {
                    throw new Error(data.error || 'Could not regenerate API keys.');
                }
                const tbody = document.getElementById('apiKeysTableBody');
                if (tbody && Array.isArray(data.keys)) {
                    const noSearchRow = '<tr id="noSearchResultsRow" class="hidden whitespace-normal"><td colspan="5" class="px-5 py-8 text-center text-xs text-slate-500">No API keys match your filter.</td></tr>';
                    tbody.innerHTML = data.keys.map((k, i) => buildKeyRowHtml(k, i + 1)).join('') + noSearchRow;
                    if (window.refreshLucideIcons) window.refreshLucideIcons(tbody);
                }
                if (data.active_count !== undefined) updateActiveKeyCount(data.active_count);
                renderNewKeyBanner(data.credentials);
                closeReauthRegenerateModal();
                filterKeyRows();
                if (typeof showToast === 'function') showToast(data.message || 'API key regenerated.', 'success');
                return true;
            } catch (err) {
                if (typeof showToast === 'function') showToast(err.message || 'Could not regenerate API keys.', 'error');
                return false;
            } finally {
                if (triggerBtn) triggerBtn.disabled = false;
            }
        }

        async function handleReauthRegenerateSubmit(event) {
            event.preventDefault();
            const form = document.getElementById('reauthRegenerateForm');
            const btn = document.getElementById('submitReauthRegenerateBtn');
            if (!form) return false;
            await executeRegenerateKeys(form, btn);
            return false;
        }

        const regenerateFormEl = document.getElementById('regenerateKeysForm');
        if (regenerateFormEl) {
            regenerateFormEl.onsubmit = (e) => {
                e.preventDefault();
                const activeCount = Number(regenerateFormEl.dataset.activeCount || 0);
                if (!confirm(`Emergency only: regenerate ALL API keys? This immediately revokes all ${activeCount} active key(s) and issues one new key preserving the current scopes. Every integration using the old keys will break. To replace just one key, use Rotate on that key instead.`)) {
                    return false;
                }
                executeRegenerateKeys(regenerateFormEl, regenerateFormEl.querySelector('button[type="submit"]'));
                return false;
            };
        }

        let activeKeyPayload = null;

        async function postKeyAction(url, formEl) {
            const body = new URLSearchParams(new FormData(formEl));
            const res = await fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: body.toString(),
                credentials: 'same-origin'
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok || data.ok === false) {
                throw new Error(data.error || 'Request failed');
            }
            return data;
        }

        function refreshKeyRowDom(updated) {
            const row = document.getElementById('keyRow-' + updated.id);
            if (!row) return;
            const sno = row.querySelector('.key-sno')?.textContent || '1';
            row.outerHTML = buildKeyRowHtml(updated, sno);
            const newRow = document.getElementById('keyRow-' + updated.id);
            if (newRow && window.refreshLucideIcons) window.refreshLucideIcons(newRow);
            const activeCount = Array.from(document.querySelectorAll('#apiKeysTableBody .key-row')).filter(r => r.dataset.status === 'active').length;
            updateActiveKeyCount(activeCount);
            filterKeyRows();
        }

        function escapeKeyHtml(str) {
            return String(str || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        }

        async function submitApiKeyLimits(event) {
            event.preventDefault();
            const form = event.target;
            const saveBtn = form.querySelector('button[type="submit"]');
            if (saveBtn) { saveBtn.disabled = true; saveBtn.textContent = 'Saving...'; }
            try {
                const res = await postKeyAction(form.action, form);
                if (activeKeyPayload) {
                    activeKeyPayload.rate_per_minute = Number(document.getElementById('akModalRateMin').value || 60);
                    activeKeyPayload.rate_per_hour = Number(document.getElementById('akModalRateHour').value || 1000);
                    activeKeyPayload.rate_per_day = Number(document.getElementById('akModalRateDay').value || 10000);
                    activeKeyPayload.ip_allowlist = document.getElementById('akModalIpAllowlist').value || '';
                    activeKeyPayload.allow_humanize = document.getElementById('akModalHumanize').checked;
                    refreshKeyRowDom(activeKeyPayload);
                }
                closeApiKeyActionModal();
                if (typeof showToast === 'function') showToast(res.message || 'API key limits updated.', 'success');
            } catch (err) {
                if (typeof showToast === 'function') showToast(err.message, 'error');
            } finally {
                if (saveBtn) { saveBtn.disabled = false; saveBtn.textContent = 'Save Changes'; }
            }
        }

        function openApiKeyActionModal(data) {
            if (!data) return;
            activeKeyPayload = Object.assign({}, data);
            const modal = document.getElementById('apiKeyActionModal');
            const panel = document.getElementById('apiKeyActionPanel');
            if (!modal || !panel) return;

            document.getElementById('akModalName').textContent = data.name || 'API Key';
            document.getElementById('akModalPrefix').textContent = (data.key_prefix || '') + '••••';
            document.getElementById('akModalScopes').textContent = data.scopes || 'all (*)';
            document.getElementById('akModalExpires').textContent = data.expires_label || 'Never';

            const badge = document.getElementById('akModalStatusBadge');
            badge.textContent = data.status_label || 'Active';
            badge.className = 'px-2 py-0.5 rounded text-meta font-semibold border shrink-0 ' + (
                data.is_active ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-slate-100 text-slate-600 border-slate-200'
            );

            document.getElementById('akModalLimitsId').value = data.id;
            document.getElementById('akModalRateMin').value = data.rate_per_minute;
            document.getElementById('akModalRateHour').value = data.rate_per_hour;
            document.getElementById('akModalRateDay').value = data.rate_per_day;
            document.getElementById('akModalIpAllowlist').value = data.ip_allowlist || '';
            document.getElementById('akModalHumanize').checked = !!data.allow_humanize;

            const statusForm = document.getElementById('akStatusForm');
            const statusBtn = document.getElementById('akStatusBtn');
            if (data.is_revoked) {
                statusForm.classList.add('hidden');
            } else {
                statusForm.classList.remove('hidden');
                document.getElementById('akStatusId').value = data.id;
                const willDisable = (data.status === 'active');
                document.getElementById('akStatusValue').value = willDisable ? 'disabled' : 'active';
                statusBtn.textContent = willDisable ? 'Disable' : 'Enable';
                statusBtn.className = 'px-2.5 py-1.5 text-xs font-medium rounded-md border bg-white transition-colors cursor-pointer ' + (
                    willDisable ? 'text-slate-700 border-slate-300 hover:bg-slate-100' : 'text-emerald-700 border-emerald-200 hover:bg-emerald-50'
                );
                statusForm.onsubmit = async (e) => {
                    e.preventDefault();
                    statusBtn.disabled = true;
                    try {
                        await postKeyAction(statusForm.action, statusForm);
                        const nextStatus = document.getElementById('akStatusValue').value;
                        activeKeyPayload.status = nextStatus;
                        activeKeyPayload.is_active = (nextStatus === 'active');
                        activeKeyPayload.status_label = nextStatus === 'active' ? 'Active' : 'Disabled';
                        refreshKeyRowDom(activeKeyPayload);
                        closeApiKeyActionModal();
                        if (typeof showToast === 'function') showToast(`API key ${nextStatus === 'active' ? 'enabled' : 'disabled'}.`, 'success');
                    } catch (err) {
                        if (typeof showToast === 'function') showToast(err.message, 'error');
                    } finally {
                        statusBtn.disabled = false;
                    }
                };
            }

            const revokeForm = document.getElementById('akRevokeForm');
            const revokeBtn = document.getElementById('akRevokeBtn');
            revokeBtn.dataset.armed = '0';
            revokeBtn.textContent = 'Revoke';
            if (data.status === 'active' && !data.is_revoked) {
                revokeForm.classList.remove('hidden');
                document.getElementById('akRevokeId').value = data.id;
            } else {
                revokeForm.classList.add('hidden');
            }

            const deleteBtn = document.getElementById('akDeleteBtn');
            deleteBtn.dataset.armed = '0';
            deleteBtn.innerHTML = '<i data-lucide="trash-2" class="w-3 h-3"></i><span>Delete</span>';
            document.getElementById('akDeleteId').value = data.id;

            modal.classList.remove('hidden');
            requestAnimationFrame(() => {
                modal.classList.remove('opacity-0');
                panel.classList.remove('scale-95', 'opacity-0');
                panel.classList.add('scale-100', 'opacity-100');
            });
            if (window.refreshLucideIcons) window.refreshLucideIcons(modal);
        }

        function closeApiKeyActionModal() {
            const modal = document.getElementById('apiKeyActionModal');
            const panel = document.getElementById('apiKeyActionPanel');
            if (!modal || !panel) return;
            modal.classList.add('opacity-0');
            panel.classList.remove('scale-100', 'opacity-100');
            panel.classList.add('scale-95', 'opacity-0');
            setTimeout(() => { modal.classList.add('hidden'); }, 150);
        }

        async function confirmInlineAction(btn, formId, armedLabel) {
            if (btn.dataset.armed !== '1') {
                btn.dataset.armed = '1';
                btn.textContent = armedLabel;
                setTimeout(() => {
                    if (btn.dataset.armed === '1') {
                        btn.dataset.armed = '0';
                        btn.textContent = formId === 'akRevokeForm' ? 'Revoke' : 'Delete';
                    }
                }, 3000);
                return;
            }

            const form = document.getElementById(formId);
            if (!form) return;
            btn.disabled = true;
            try {
                const res = await postKeyAction(form.action, form);
                if (formId === 'akRevokeForm' && activeKeyPayload) {
                    activeKeyPayload.status = 'revoked';
                    activeKeyPayload.is_active = false;
                    activeKeyPayload.is_revoked = true;
                    activeKeyPayload.status_label = 'Revoked';
                    refreshKeyRowDom(activeKeyPayload);
                } else if (formId === 'akDeleteForm' && activeKeyPayload) {
                    const row = document.getElementById('keyRow-' + activeKeyPayload.id);
                    if (row) row.remove();
                    renumberKeyRows();
                    const activeCount = Array.from(document.querySelectorAll('#apiKeysTableBody .key-row')).filter(r => r.dataset.status === 'active').length;
                    updateActiveKeyCount(activeCount);
                }
                closeApiKeyActionModal();
                if (typeof showToast === 'function') showToast(res.message || 'Updated.', 'success');
            } catch (err) {
                if (typeof showToast === 'function') showToast(err.message, 'error');
            } finally {
                btn.disabled = false;
            }
        }

        function copyTokenToClipboard(inputId, button) {
            const input = document.getElementById(inputId);
            if (!input) return;
            input.select();
            navigator.clipboard.writeText(input.value).then(() => {
                const targetBtn = button || document.getElementById('copyNewTokenBtn');
                if (targetBtn) {
                    const originalHtml = targetBtn.innerHTML;
                    targetBtn.innerHTML = '<span class="text-emerald-700 font-bold">Copied</span>';
                    setTimeout(() => { targetBtn.innerHTML = originalHtml; }, 2000);
                }
                if (typeof showToast === 'function') showToast('API Key copied to clipboard!', 'success');
            });
        }

        function copyPrefix(prefix, btn) {
            navigator.clipboard.writeText(prefix).then(() => {
                const orig = btn.innerHTML;
                btn.innerHTML = '<svg class="w-3 h-3 text-emerald-700" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"></path></svg>';
                setTimeout(() => { btn.innerHTML = orig; }, 1500);
            });
        }

        function switchCurlExample(format) {
            const isMeta = format === 'meta';
            const simplePanel = document.getElementById('curlExampleSimple');
            const metaPanel = document.getElementById('curlExampleMeta');
            const simpleTab = document.getElementById('curlTabSimple');
            const metaTab = document.getElementById('curlTabMeta');
            const metaNote = document.getElementById('curlMetaNote');
            if (!simplePanel || !metaPanel || !simpleTab || !metaTab) return;
            simplePanel.classList.toggle('hidden', isMeta);
            metaPanel.classList.toggle('hidden', !isMeta);
            if (metaNote) metaNote.classList.toggle('hidden', !isMeta);
            simpleTab.setAttribute('aria-selected', String(!isMeta));
            metaTab.setAttribute('aria-selected', String(isMeta));
            simpleTab.className = 'curl-example-tab px-3 py-1 rounded-md cursor-pointer ' + (!isMeta ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-300 hover:text-white');
            metaTab.className = 'curl-example-tab px-3 py-1 rounded-md cursor-pointer ' + (isMeta ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-300 hover:text-white');
        }

        function openRotateKeyModal(id, name, prefix) {
            const modal = document.getElementById('rotateKeyModal');
            const panel = document.getElementById('rotateKeyPanel');
            if (!modal || !panel) return;
            document.getElementById('rotateKeyId').value = id;
            document.getElementById('rotateKeyName').textContent = name || 'this key';
            document.getElementById('rotateKeyPrefix').textContent = prefix || '';
            modal.classList.remove('hidden');
            requestAnimationFrame(() => {
                modal.classList.remove('opacity-0');
                panel.classList.remove('scale-95', 'opacity-0');
                panel.classList.add('scale-100', 'opacity-100');
            });
            if (window.refreshLucideIcons) window.refreshLucideIcons(modal);
        }

        function closeRotateKeyModal() {
            const modal = document.getElementById('rotateKeyModal');
            const panel = document.getElementById('rotateKeyPanel');
            if (!modal || !panel) return;
            modal.classList.add('opacity-0');
            panel.classList.remove('scale-100', 'opacity-100');
            panel.classList.add('scale-95', 'opacity-0');
            setTimeout(() => { modal.classList.add('hidden'); }, 150);
        }

        function copySnippetText(btn) {
            const pre = btn.closest('.group').querySelector('.curl-example-panel:not(.hidden)') || btn.closest('.group').querySelector('pre');
            navigator.clipboard.writeText(pre.innerText).then(() => {
                const orig = btn.innerText;
                btn.innerText = 'Copied';
                setTimeout(() => { btn.innerText = orig; }, 2000);
            });
        }

        let activeStatusFilter = 'all';

        function setFilterStatus(status, btn) {
            activeStatusFilter = status;
            document.querySelectorAll('.filter-status-btn').forEach(b => {
                b.className = 'filter-status-btn px-2.5 py-1 rounded-md text-slate-600 hover:text-slate-900 cursor-pointer';
            });
            btn.className = 'filter-status-btn px-2.5 py-1 rounded-md bg-white shadow-sm text-slate-900 cursor-pointer';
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

        const onApiKeysKeydown = function (e) {
            if (e.key === 'Escape') {
                const modal = document.getElementById('createKeyModal');
                if (modal && !modal.classList.contains('hidden')) closeCreateModal();
                const actionModal = document.getElementById('apiKeyActionModal');
                if (actionModal && !actionModal.classList.contains('hidden')) closeApiKeyActionModal();
                const rotateModal = document.getElementById('rotateKeyModal');
                if (rotateModal && !rotateModal.classList.contains('hidden')) closeRotateKeyModal();
                const reauthModal = document.getElementById('reauthRegenerateModal');
                if (reauthModal && !reauthModal.classList.contains('hidden')) closeReauthRegenerateModal();
            }
        };
        document.addEventListener('keydown', onApiKeysKeydown);
        if (window.WGNavShell && typeof window.WGNavShell.registerCleanup === 'function') {
            window.WGNavShell.registerCleanup(function () {
                document.removeEventListener('keydown', onApiKeysKeydown);
            });
        }
    </script>
