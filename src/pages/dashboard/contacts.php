    <!-- Page Header & Actions -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-5">
        <div class="flex items-center gap-2.5">
            <h1 class="text-xl sm:text-2xl font-bold text-slate-900 tracking-tight">Contacts</h1>
            <span class="px-2 py-0.5 text-meta font-bold bg-emerald-50 text-emerald-700 border border-emerald-200 rounded-full font-mono tabular-nums" id="contactCountBadge" title="Total contacts matching the current filter"><?= (int) $contactsTotal ?></span>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <a class="px-3 py-2 text-xs font-semibold text-slate-700 bg-white border border-slate-200 rounded-lg shadow-subtle hover:bg-slate-50 transition-colors inline-flex items-center gap-1.5 btn-tactile active:scale-[0.98] touch-manipulation" href="<?= e(base_url('index.php?page=google-contacts')) ?>">
                <svg class="w-3.5 h-3.5 shrink-0" viewBox="0 0 24 24">
                    <path d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92c-.26 1.37-1.04 2.53-2.21 3.31v2.77h3.57c2.08-1.92 3.28-4.74 3.28-8.09z" fill="#4285F4"/>
                    <path d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84C3.99 20.53 7.7 23 12 23z" fill="#34A853"/>
                    <path d="M5.84 14.09c-.22-.66-.35-1.36-.35-2.09s.13-1.43.35-2.09V7.07H2.18C1.43 8.55 1 10.22 1 12s.43 3.45 1.18 4.93l2.85-2.22.81-.62z" fill="#FBBC05"/>
                    <path d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.07l3.66 2.84c.87-2.6 3.3-4.53 6.16-4.53z" fill="#EA4335"/>
                </svg>
                <span>Google Contacts</span>
            </a>
            <a class="px-3 py-2 text-xs font-semibold text-slate-700 bg-white border border-slate-200 rounded-lg shadow-subtle hover:bg-slate-50 transition-colors inline-flex items-center gap-1.5 btn-tactile active:scale-[0.98] touch-manipulation" href="<?= e(base_url('index.php?page=contacts-export-vcf')) ?>">
                <svg class="w-3.5 h-3.5 text-slate-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"></path></svg>
                <span>Export VCF</span>
            </a>
        </div>
    </div>

    <!-- Add Contact / CSV Import -->
    <section class="bg-white rounded-xl border border-slate-200/80 shadow-subtle mb-5 overflow-hidden">
        <div class="px-4 sm:px-5 py-2.5 border-b border-slate-100 flex flex-wrap items-center justify-between gap-2 bg-slate-50/40">
            <div class="inline-flex items-center p-0.5 bg-slate-100 rounded-lg text-meta font-medium">
                <button type="button" id="tabManualBtn" onclick="switchContactTab('manual')" class="px-2.5 py-1 rounded-md text-slate-800 bg-white shadow-sm font-semibold flex items-center gap-1.5 transition-colors cursor-pointer">
                    <svg class="w-3.5 h-3.5 text-emerald-700" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M18 9v3m0 0v3m0-3h3m-3 0h-3m-2-5a4 4 0 11-8 0 4 4 0 018 0zM3 20a6 6 0 0112 0v1H3v-1z"></path></svg>
                    <span>Add Contact</span>
                </button>
                <button type="button" id="tabCsvBtn" onclick="switchContactTab('csv')" class="px-2.5 py-1 rounded-md text-slate-500 hover:text-slate-800 flex items-center gap-1.5 transition-colors cursor-pointer">
                    <svg class="w-3.5 h-3.5 text-slate-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                    <span>CSV Import</span>
                </button>
            </div>
            <button type="button" onclick="toggleIngestionPane()" id="toggleIngestionBtn" class="text-meta font-medium text-slate-500 hover:text-slate-800 flex items-center gap-1 transition-colors cursor-pointer">
                <span id="toggleIngestionText">Collapse</span>
                <svg id="toggleIngestionIcon" class="w-3.5 h-3.5 transition-transform" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 15l7-7 7 7"></path></svg>
            </button>
        </div>

        <div id="ingestionContent" class="p-4">
            <!-- Manual Form -->
            <form id="paneManual" method="post" action="<?= e(base_url('index.php?page=contact-create')) ?>" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <div class="grid grid-cols-1 sm:grid-cols-12 gap-3 items-end">
                    <div class="sm:col-span-4">
                        <label class="block text-meta font-semibold text-slate-700 mb-1">Name</label>
                        <input name="name" type="text" autocomplete="off" data-lpignore="true" data-1p-ignore="true" placeholder="John Doe" required class="block w-full px-3 py-1.5 text-xs placeholder:text-meta placeholder:text-slate-500 border border-slate-200 rounded-lg bg-white shadow-subtle focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500">
                    </div>
                    <div class="sm:col-span-4">
                        <label class="block text-meta font-semibold text-slate-700 mb-1">Phone (E.164)</label>
                        <input name="phone" type="text" autocomplete="off" data-lpignore="true" data-1p-ignore="true" placeholder="+1234567890" required class="block w-full px-3 py-1.5 text-xs placeholder:text-meta placeholder:text-slate-500 border border-slate-200 rounded-lg bg-white shadow-subtle focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500 font-mono tabular-nums">
                    </div>
                    <div class="sm:col-span-4 flex items-center gap-3">
                        <label class="flex items-center gap-2 cursor-pointer select-none shrink-0">
                            <input name="opt_in" type="checkbox" value="1" class="w-4 h-4 rounded border-slate-300 text-emerald-700 focus:ring-emerald-500 cursor-pointer">
                            <span class="text-xs font-medium text-slate-700" title="Tick only if this contact agreed to receive messages">Opt-in</span>
                        </label>
                        <button type="submit" class="flex-1 px-4 py-2 text-xs font-bold text-white bg-emerald-700 hover:bg-emerald-800 rounded-lg shadow-subtle transition btn-tactile active:scale-[0.98] flex items-center justify-center gap-1.5 cursor-pointer touch-manipulation">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 4v16m8-8H4"></path></svg>
                            <span>Save</span>
                        </button>
                    </div>
                </div>
            </form>

            <!-- CSV Form -->
            <form id="paneCsv" method="post" action="<?= e(base_url('index.php?page=contact-import')) ?>" enctype="multipart/form-data" class="hidden">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <div class="grid grid-cols-1 sm:grid-cols-12 gap-3 items-end">
                    <div class="sm:col-span-8">
                        <div class="flex items-center justify-between mb-1">
                            <label class="block text-meta font-semibold text-slate-700">CSV <span class="text-slate-500 font-normal">(name, phone, opt_in, notes)</span></label>
                            <span class="text-meta text-slate-500 font-mono">Max 5MB</span>
                        </div>
                        <input name="contacts_csv" type="file" accept=".csv,text/csv" required class="block w-full px-3 py-1.5 text-xs border border-slate-200 rounded-lg bg-white shadow-subtle focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500 cursor-pointer file:mr-3 file:py-0.5 file:px-2.5 file:rounded file:border-0 file:text-meta file:font-semibold file:bg-slate-100 file:text-slate-700 hover:file:bg-slate-200">
                    </div>
                    <div class="sm:col-span-4">
                        <button type="submit" class="w-full px-4 py-2 text-xs font-bold text-white bg-emerald-700 hover:bg-emerald-800 rounded-lg shadow-subtle transition btn-tactile active:scale-[0.98] flex items-center justify-center gap-1.5 cursor-pointer touch-manipulation">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"></path></svg>
                            <span>Import CSV</span>
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </section>

    <!-- Contacts Table -->
    <section class="bg-white rounded-xl border border-slate-200/80 shadow-card overflow-hidden">
        <div class="px-4 sm:px-5 py-3 border-b border-slate-100 bg-white flex flex-col sm:flex-row sm:items-center justify-between gap-2.5">
            <h2 class="text-body-sm font-bold text-slate-900 tracking-tight">Saved Contacts</h2>

            <form method="get" action="<?= e(base_url('index.php')) ?>" class="flex flex-wrap items-center gap-2" role="search">
                <input type="hidden" name="page" value="contacts">
                <?php if ($contactsTab !== ''): ?><input type="hidden" name="tab" value="<?= e($contactsTab) ?>"><?php endif; ?>
                <?php if ($contactsOptIn !== null): ?><input type="hidden" name="opt_in" value="<?= (int) $contactsOptIn ?>"><?php endif; ?>
                <div class="relative flex-1 sm:flex-initial sm:w-60 min-w-[160px]">
                    <input id="contactSearchInput" name="q" type="search" autocomplete="off" data-lpignore="true" value="<?= e($contactsSearch) ?>" placeholder="Search name or phone..." aria-label="Search contacts by name or phone" class="w-full pl-8 pr-3 py-1.5 text-xs placeholder:text-meta placeholder:text-slate-500 border border-slate-200 rounded-lg bg-white shadow-subtle focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500">
                    <div class="absolute inset-y-0 left-0 pl-2.5 flex items-center pointer-events-none text-slate-500">
                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                    </div>
                </div>
                <button type="submit" class="px-3 py-1.5 text-xs font-semibold text-white bg-emerald-700 hover:bg-emerald-800 rounded-lg shadow-subtle transition-colors cursor-pointer">Search</button>
                <?php if ($contactsSearch !== '' || $contactsOptIn !== null): ?>
                <a href="<?= e(base_url('index.php?page=contacts' . ($contactsTab !== '' ? '&tab=' . urlencode($contactsTab) : ''))) ?>" class="text-xs font-medium text-slate-600 hover:text-slate-900 underline">Clear</a>
                <?php endif; ?>
                <div class="inline-flex items-center p-0.5 bg-slate-100 rounded-lg text-meta font-medium shrink-0" role="group" aria-label="Filter by opt-in status">
                    <?php $contactFilterBase = 'index.php?page=contacts' . ($contactsSearch !== '' ? '&q=' . urlencode($contactsSearch) : '') . ($contactsTab !== '' ? '&tab=' . urlencode($contactsTab) : ''); ?>
                    <a href="<?= e(base_url($contactFilterBase)) ?>" aria-pressed="<?= $contactsOptIn === null ? 'true' : 'false' ?>" class="contact-filter-btn px-2.5 py-1 rounded-md <?= $contactsOptIn === null ? 'text-slate-800 bg-white shadow-sm font-semibold' : 'text-slate-500 hover:text-slate-800' ?> transition-colors">All</a>
                    <a href="<?= e(base_url($contactFilterBase . '&opt_in=1')) ?>" aria-pressed="<?= $contactsOptIn === 1 ? 'true' : 'false' ?>" class="contact-filter-btn px-2.5 py-1 rounded-md <?= $contactsOptIn === 1 ? 'text-slate-800 bg-white shadow-sm font-semibold' : 'text-slate-500 hover:text-slate-800' ?> transition-colors">Opted in (<?= (int) $optedInCount ?>)</a>
                    <a href="<?= e(base_url($contactFilterBase . '&opt_in=0')) ?>" aria-pressed="<?= $contactsOptIn === 0 ? 'true' : 'false' ?>" class="contact-filter-btn px-2.5 py-1 rounded-md <?= $contactsOptIn === 0 ? 'text-slate-800 bg-white shadow-sm font-semibold' : 'text-slate-500 hover:text-slate-800' ?> transition-colors">No opt-in</a>
                </div>
            </form>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse whitespace-nowrap" id="contactsTable">
                <thead>
                    <tr class="bg-slate-50/70 text-meta font-bold text-slate-500 uppercase tracking-widest border-b border-slate-100 font-mono">
                        <th class="px-4 sm:px-5 py-3">Contact</th>
                        <th class="px-4 sm:px-5 py-3">Phone</th>
                        <th class="px-4 sm:px-5 py-3">Status</th>
                        <th class="px-4 sm:px-5 py-3 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100" id="contactsTbody">
                    <?php
                    $colors = [
                        'bg-emerald-50 text-emerald-700 border-emerald-200',
                        'bg-blue-50 text-blue-700 border-blue-200',
                        'bg-slate-50 text-slate-600 border-slate-200',
                        'bg-amber-50 text-amber-700 border-amber-200',
                        'bg-slate-50 text-slate-600 border-slate-200',
                        'bg-teal-50 text-teal-700 border-teal-200'
                    ];
                    foreach ($contacts as $contact):
                        $name = trim((string) $contact['name']);
                        $parts = explode(' ', $name);
                        $initials = mb_substr($parts[0] ?? '', 0, 1) . (isset($parts[1]) ? mb_substr($parts[1], 0, 1) : '');
                        $initials = strtoupper($initials ?: 'C');
                        $colorClass = $colors[((int) $contact['id']) % count($colors)];
                        $phone = (string) $contact['phone'];
                        $isOptedIn = !empty($contact['opt_in']);
                    ?>
                        <tr class="contact-row hover:bg-slate-50/70 transition-colors" data-name="<?= strtolower(e($name)) ?>" data-phone="<?= e($phone) ?>" data-search="<?= e(strtolower($name . ' ' . $phone)) ?>" data-optin="<?= $isOptedIn ? '1' : '0' ?>">
                            <td class="px-4 sm:px-5 py-3">
                                <div class="flex items-center gap-3">
                                    <?php $dpUrl = trim((string) ($contact['profile_picture_url'] ?? '')); $hasDp = $dpUrl !== '' && preg_match('#^https://[^/]+\.whatsapp\.net/#', $dpUrl) === 1; ?>
                                    <div class="w-8 h-8 rounded-full border flex items-center justify-center font-bold text-meta shrink-0 overflow-hidden relative <?= $colorClass ?>">
                                        <?php if ($hasDp): ?>
                                            <img src="<?= e($dpUrl) ?>" alt="" width="32" height="32" loading="lazy" decoding="async" referrerpolicy="no-referrer" class="absolute inset-0 w-full h-full object-cover" onerror="this.remove()">
                                        <?php endif; ?>
                                        <span aria-hidden="true"><?= e($initials) ?></span>
                                    </div>
                                    <div class="min-w-0">
                                        <div class="text-body-sm font-semibold text-slate-900 truncate max-w-[180px] sm:max-w-xs"><?= e($name) ?></div>
                                        <?php if (!empty($contact['notes'])): ?>
                                            <div class="text-meta text-slate-500 truncate max-w-[180px] sm:max-w-xs"><?= e($contact['notes']) ?></div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </td>
                            <td class="px-4 sm:px-5 py-3">
                                <span class="text-xs font-mono text-slate-700 font-medium tabular-nums"><?= e($phone) ?></span>
                            </td>
                            <td class="px-4 sm:px-5 py-3">
                                <span class="px-2 py-0.5 text-meta font-semibold rounded-md border inline-flex items-center gap-1.5 <?= $isOptedIn ? 'bg-emerald-50 text-emerald-700 border-emerald-200/80' : 'bg-slate-100 text-slate-600 border-slate-200/80' ?>">
                                    <span class="w-1.5 h-1.5 rounded-full <?= $isOptedIn ? 'bg-emerald-500' : 'bg-slate-400' ?>"></span>
                                    <?= $isOptedIn ? 'Opted in' : 'No Opt-In' ?>
                                </span>
                            </td>
                            <td class="px-4 sm:px-5 py-3 text-right">
                                <div class="flex items-center justify-end gap-1">
                                    <a href="<?= e(base_url('index.php?page=message&contact_id=' . (int) $contact['id'])) ?>" class="p-1.5 text-slate-500 hover:text-emerald-700 hover:bg-emerald-50 rounded-lg transition-colors touch-manipulation" title="Send message" aria-label="Send message">
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z"></path></svg>
                                    </a>
                                    <form method="post" action="<?= e(base_url('index.php?page=contact-delete')) ?>" onsubmit="return confirm('Delete contact <?= e(addslashes($name)) ?>?');" class="inline">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                        <input type="hidden" name="id" value="<?= (int) $contact['id'] ?>">
                                        <button type="submit" class="p-1.5 text-slate-500 hover:text-rose-600 hover:bg-rose-50 rounded-lg transition-colors cursor-pointer touch-manipulation" title="Delete contact" aria-label="Delete contact">
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$contacts): ?>
                        <tr id="emptyContactsRow" class="whitespace-normal"><td colspan="4" class="px-5 py-12 text-center text-body-sm text-slate-500">
                            <?php if ($contactsSearch !== '' || $contactsOptIn !== null): ?>
                            <p class="font-semibold text-slate-700">No contacts match your filter</p>
                            <p class="text-xs text-slate-500 mt-1">Try a different search, or <a class="underline font-medium" href="<?= e(base_url('index.php?page=contacts')) ?>">clear the filter</a>.</p>
                            <?php else: ?>
                            <p class="font-semibold text-slate-700">No contacts yet</p>
                            <p class="text-xs text-slate-500 mt-1">Add a contact or import a CSV above.</p>
                            <?php endif; ?>
                        </td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php if ($contactsTotal > 0): ?>
        <div class="px-4 sm:px-5 py-2.5 border-t border-slate-100 bg-slate-50/60 flex flex-wrap items-center justify-between gap-2">
            <div class="text-xs text-slate-500">
                Showing <strong class="text-slate-900 font-mono tabular-nums"><?= $contactsOffset + 1 ?></strong>–<strong class="text-slate-900 font-mono tabular-nums"><?= min($contactsTotal, $contactsOffset + count($contacts)) ?></strong> of <strong class="text-slate-900 font-mono tabular-nums"><?= (int) $contactsTotal ?></strong> contacts
            </div>
            <?php if ($contactsTotalPages > 1): ?>
            <nav class="flex items-center gap-1.5" aria-label="Contacts pages">
                <?php $contactsPagerQuery = ($contactsSearch !== '' ? '&q=' . urlencode($contactsSearch) : '') . ($contactsOptIn !== null ? '&opt_in=' . (int) $contactsOptIn : '') . ($contactsTab !== '' ? '&tab=' . urlencode($contactsTab) : ''); ?>
                <?php if ($contactsPage > 1): ?>
                    <a href="<?= e(base_url('index.php?page=contacts&p=' . ($contactsPage - 1) . $contactsPagerQuery)) ?>" class="px-2.5 py-1 text-xs font-medium text-slate-700 bg-white border border-slate-200 rounded-md hover:bg-slate-50 transition-colors">Previous</a>
                <?php else: ?>
                    <button disabled class="px-2.5 py-1 text-xs font-medium text-slate-400 bg-slate-100 border border-slate-200 rounded-md cursor-not-allowed">Previous</button>
                <?php endif; ?>
                <span class="px-2 text-xs font-medium text-slate-700 tabular-nums" aria-current="page">Page <?= (int) $contactsPage ?> of <?= (int) $contactsTotalPages ?></span>
                <?php if ($contactsPage < $contactsTotalPages): ?>
                    <a href="<?= e(base_url('index.php?page=contacts&p=' . ($contactsPage + 1) . $contactsPagerQuery)) ?>" class="px-2.5 py-1 text-xs font-medium text-slate-700 bg-white border border-slate-200 rounded-md hover:bg-slate-50 transition-colors">Next</a>
                <?php else: ?>
                    <button disabled class="px-2.5 py-1 text-xs font-medium text-slate-400 bg-slate-100 border border-slate-200 rounded-md cursor-not-allowed">Next</button>
                <?php endif; ?>
            </nav>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </section>

    <script>
    function switchContactTab(tab, updateHistory = true) {
        const paneManual = document.getElementById('paneManual');
        const paneCsv = document.getElementById('paneCsv');
        const tabManualBtn = document.getElementById('tabManualBtn');
        const tabCsvBtn = document.getElementById('tabCsvBtn');

        if (tab === 'manual') {
            if (paneManual) paneManual.classList.remove('hidden');
            if (paneCsv) paneCsv.classList.add('hidden');
            if (tabManualBtn) tabManualBtn.className = 'px-2.5 py-1 rounded-md text-slate-800 bg-white shadow-sm font-semibold flex items-center gap-1.5 transition-colors cursor-pointer';
            if (tabCsvBtn) tabCsvBtn.className = 'px-2.5 py-1 rounded-md text-slate-500 hover:text-slate-800 flex items-center gap-1.5 transition-colors cursor-pointer';
        } else {
            if (paneManual) paneManual.classList.add('hidden');
            if (paneCsv) paneCsv.classList.remove('hidden');
            if (tabCsvBtn) tabCsvBtn.className = 'px-2.5 py-1 rounded-md text-slate-800 bg-white shadow-sm font-semibold flex items-center gap-1.5 transition-colors cursor-pointer';
            if (tabManualBtn) tabManualBtn.className = 'px-2.5 py-1 rounded-md text-slate-500 hover:text-slate-800 flex items-center gap-1.5 transition-colors cursor-pointer';
        }

        try {
            localStorage.setItem('contacts_active_tab', tab);
        } catch (e) {}

        if (updateHistory && window.history && window.history.replaceState) {
            const url = new URL(window.location);
            url.searchParams.set('tab', tab);
            window.history.replaceState({}, '', url);
        }
    }

    function toggleIngestionPane() {
        const content = document.getElementById('ingestionContent');
        const text = document.getElementById('toggleIngestionText');
        const icon = document.getElementById('toggleIngestionIcon');
        if (!content) return;
        const isHidden = content.classList.contains('hidden');

        content.classList.toggle('hidden', !isHidden);
        if (text) text.textContent = isHidden ? 'Collapse' : 'Expand';
        if (icon) icon.classList.toggle('rotate-180', !isHidden);
    }

    document.addEventListener('DOMContentLoaded', function() {
        // Instant debounced filter of the visible page; Search submit
        // remains the authoritative server-side query across all pages.
        const contactSearch = document.getElementById('contactSearchInput');
        if (contactSearch && window.WGCore?.debounce) {
            contactSearch.addEventListener('input', window.WGCore.debounce(function () {
                const q = contactSearch.value.toLowerCase().trim();
                document.querySelectorAll('.contact-row').forEach(row => {
                    row.classList.toggle('hidden', !!q && !(row.dataset.search || '').includes(q));
                });
            }, 110));
        }
        // Search / opt-in filter / pagination are server-side (URL params);
        // this only restores the Add Contact / CSV tab state.
        try {
            const params = new URLSearchParams(window.location.search);
            const tabParam = params.get('tab');
            const cachedTab = localStorage.getItem('contacts_active_tab');
            if (tabParam === 'manual' || tabParam === 'csv') {
                switchContactTab(tabParam, false);
            } else if (cachedTab === 'manual' || cachedTab === 'csv') {
                switchContactTab(cachedTab, false);
            }
        } catch (e) {}
    });
    </script>
