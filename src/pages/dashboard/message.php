    <!-- Page Header -->
    <div class="flex flex-wrap items-center justify-between gap-3 mb-5">
        <h1 class="text-xl sm:text-2xl font-bold text-slate-900 tracking-tight">New message</h1>
        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md text-meta font-semibold bg-white border border-slate-200/80 text-slate-700 shadow-subtle">
            <span class="w-1.5 h-1.5 rounded-full <?= $deviceConnected ? 'bg-emerald-500' : 'bg-slate-400' ?>"></span>
            <span><?= $deviceConnected ? ($deviceSleeping ? 'Standby (Auto-Wake)' : 'Gateway Active') : 'Gateway Offline' ?></span>
        </span>
    </div>

    <!-- Message Composer -->
    <section class="bg-white rounded-xl border border-slate-200/80 shadow-card">
        <div class="p-4 sm:p-6">
            <form method="post" action="<?= e(base_url('index.php?page=message-send')) ?>" enctype="multipart/form-data" class="space-y-5">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">

                <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 sm:gap-5">
                    <!-- Target Selection -->
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1.5">Send to</label>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                            <div class="relative">
                                <select name="recipient_mode" id="recipientMode" data-message-mode-select class="block w-full pl-3 pr-8 py-2 text-xs border border-slate-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500 bg-white appearance-none transition-colors shadow-subtle font-medium text-slate-700 cursor-pointer">
                                    <?php $defaultRecipientMode = !empty($selectedContact) ? 'contact' : (isset($_GET['group']) ? 'group' : (empty($contactOptions) ? 'number' : 'contact')); ?>
                                    <option value="contact" <?= $defaultRecipientMode === 'contact' ? 'selected' : '' ?>>Saved Contact</option>
                                    <option value="campaign">Campaign Audience</option>
                                    <option value="number" <?= $defaultRecipientMode === 'number' ? 'selected' : '' ?>>Direct Number</option>
                                    <option value="group" <?= (isset($_GET['group']) ? 'selected' : '') ?>>WhatsApp Group</option>
                                </select>
                                <div class="absolute inset-y-0 right-0 flex items-center px-2.5 pointer-events-none text-slate-500">
                                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path></svg>
                                </div>
                            </div>

                            <div>
                                <!-- Contact -->
                                <div data-message-panel="contact" <?= ($defaultRecipientMode !== 'contact' ? 'hidden' : '') ?>>
                                    <?php if (!empty($selectedContact)): ?>
                                        <?php $selDp = trim((string) ($selectedContact['profile_picture_url'] ?? '')); $selHasDp = $selDp !== '' && preg_match('#^https://[^/]+\.whatsapp\.net/#', $selDp) === 1; $selParts = explode(' ', trim((string) $selectedContact['name'])); $selInitials = strtoupper(mb_substr($selParts[0] ?? '', 0, 1) . (isset($selParts[1]) ? mb_substr($selParts[1], 0, 1) : '')) ?: 'C'; ?>
                                        <div class="flex items-center gap-2.5 mb-2 px-2.5 py-2 rounded-lg bg-emerald-50 border border-emerald-200/80" aria-live="polite">
                                            <span class="relative w-7 h-7 rounded-full bg-emerald-100 text-emerald-800 border border-emerald-200 flex items-center justify-center font-bold text-meta shrink-0 overflow-hidden">
                                                <?php if ($selHasDp): ?><img src="<?= e($selDp) ?>" alt="" width="28" height="28" loading="lazy" decoding="async" referrerpolicy="no-referrer" class="absolute inset-0 w-full h-full object-cover" onerror="this.remove()"><?php endif; ?>
                                                <span aria-hidden="true"><?= e($selInitials) ?></span>
                                            </span>
                                            <span class="min-w-0 flex-1">
                                                <span class="block text-xs font-semibold text-slate-900 truncate"><?= e($selectedContact['name']) ?></span>
                                                <span class="block text-meta font-mono text-slate-500 truncate"><?= e($selectedContact['phone']) ?></span>
                                            </span>
                                            <a href="<?= e(base_url('index.php?page=message')) ?>" class="shrink-0 text-meta font-semibold text-emerald-800 hover:text-emerald-900 underline" aria-label="Clear selected recipient">Change</a>
                                        </div>
                                    <?php endif; ?>
                                    <div class="relative" data-search-select data-api-url="<?= e(base_url('api/contacts.php')) ?>">
                                    <input type="search" id="contactTypeahead" role="combobox" aria-expanded="false" aria-controls="contactResults" aria-autocomplete="list" autocomplete="off" data-lpignore="true" placeholder="Search contacts..." aria-label="Search contacts" class="block w-full px-3 py-2 mb-2 text-xs border border-slate-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500 bg-white transition-colors shadow-subtle text-slate-700">
                                    <div class="relative">
                                        <select name="contact_id" id="contactSelect" class="block w-full pl-3 pr-8 py-2 text-xs border border-slate-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500 bg-white appearance-none transition-colors shadow-subtle text-slate-700 font-medium cursor-pointer">
                                            <option value="">Choose a recipient</option>
                                            <?php foreach ($contactOptions as $contact): ?>
                                                <?php $optDp = trim((string) ($contact['profile_picture_url'] ?? '')); ?><option value="<?= (int) $contact['id'] ?>" data-name="<?= e($contact['name']) ?>" data-sub="<?= e($contact['phone']) ?>" data-dp="<?= e(preg_match('#^https://[^/]+\.whatsapp\.net/#', $optDp) === 1 ? $optDp : '') ?>" <?= (int) $contact['id'] === (int) ($selectedContactId ?? 0) ? 'selected' : '' ?>><?= e($contact['name']) ?> &middot; <?= e($contact['phone']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <div class="absolute inset-y-0 right-0 flex items-center px-2.5 pointer-events-none text-slate-500">
                                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 9l4-4 4 4m0 6l-4 4-4-4"></path></svg>
                                        </div>
                                    </div>
                                    <ul id="contactResults" role="listbox" aria-label="Contact results" class="hidden absolute z-20 left-0 right-0 mt-1 max-h-64 overflow-auto bg-white border border-slate-200 rounded-lg shadow-card divide-y divide-slate-100"></ul>
                                    </div>
                                </div>

                                <!-- Campaign -->
                                <div data-message-panel="campaign" hidden>
                                    <div class="relative">
                                        <select name="campaign_id" class="block w-full pl-3 pr-8 py-2 text-xs border border-slate-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500 bg-white appearance-none transition-colors shadow-subtle text-slate-700 font-medium cursor-pointer">
                                            <option value="">Choose a campaign</option>
                                            <?php foreach ($campaigns as $campaign): ?>
                                                <option value="<?= (int) $campaign['id'] ?>">#<?= (int) $campaign['id'] ?> - <?= e($campaign['name']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <div class="absolute inset-y-0 right-0 flex items-center px-2.5 pointer-events-none text-slate-500">
                                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 9l4-4 4 4m0 6l-4 4-4-4"></path></svg>
                                        </div>
                                    </div>
                                </div>

                                <!-- WhatsApp Group -->
                                <div data-message-panel="group" <?= (!isset($_GET['group']) ? 'hidden' : '') ?>>
                                    <div class="relative" data-search-select>
                                    <input type="search" id="groupTypeahead" role="combobox" aria-expanded="false" aria-controls="groupResults" aria-autocomplete="list" autocomplete="off" data-lpignore="true" placeholder="Search groups..." aria-label="Search groups" class="block w-full px-3 py-2 mb-2 text-xs border border-slate-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500 bg-white transition-colors shadow-subtle text-slate-700">
                                    <div class="relative">
                                        <select name="group_id" id="composerGroupSelect" class="block w-full pl-3 pr-8 py-2 text-xs border border-slate-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500 bg-white appearance-none transition-colors shadow-subtle text-slate-700 font-medium cursor-pointer">
                                            <option value="">Choose a WhatsApp group</option>
                                            <?php foreach ($groups as $grp):
                                                $gJid = (string) ($grp['group_jid'] ?? $grp['id']);
                                                $gName = trim((string) ($grp['subject'] ?? '')) ?: 'Unnamed group';
                                                $gMembers = (int) ($grp['participants_count'] ?? 0);
                                                $gSub = $gMembers > 0 ? $gMembers . ($gMembers === 1 ? ' member' : ' members') : 'WhatsApp group';
                                                $isSelected = isset($_GET['group']) && $_GET['group'] === $gJid;
                                            ?>
                                                <option value="<?= e($gJid) ?>" data-name="<?= e($gName) ?>" data-sub="<?= e($gSub) ?>" <?= $isSelected ? 'selected' : '' ?>><?= e($gName) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <div class="absolute inset-y-0 right-0 flex items-center px-2.5 pointer-events-none text-slate-500">
                                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 9l4-4 4 4m0 6l-4 4-4-4"></path></svg>
                                        </div>
                                    </div>
                                    <ul id="groupResults" role="listbox" aria-label="Group results" class="hidden absolute z-20 left-0 right-0 mt-1 max-h-64 overflow-auto bg-white border border-slate-200 rounded-lg shadow-card divide-y divide-slate-100"></ul>
                                    </div>
                                </div>

                                <!-- Direct Number -->
                                <div data-message-panel="number" <?= $defaultRecipientMode === 'number' ? '' : 'hidden' ?>>
                                    <input name="manual_number" type="text" placeholder="Phone with country code, e.g. +91 98765 43210" aria-label="Phone number with country code" class="block w-full px-3 py-2 text-xs border border-slate-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500 bg-white transition-colors shadow-subtle font-mono tabular-nums text-slate-800">
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Attachment Upload -->
                    <div>
                        <div class="flex items-center justify-between mb-1.5">
                            <label class="block text-xs font-semibold text-slate-700">Attach a file <span class="text-slate-500 font-normal">(Optional)</span></label>
                            <span class="text-meta text-slate-500 font-mono">Max 15MB</span>
                        </div>
                        <div class="relative group border border-dashed border-slate-300 hover:border-emerald-500 rounded-lg px-3 py-2 bg-slate-50/50 hover:bg-emerald-50/20 transition-colors cursor-pointer flex items-center gap-3">
                            <input id="messageAttachment" name="attachment[]" type="file" multiple class="absolute inset-0 w-full h-full opacity-0 cursor-pointer z-10" accept=".jpg,.jpeg,.png,.webp,.gif,.mp4,.mov,.3gp,.pdf,.doc,.docx,.ppt,.pptx,.xls,.xlsx,.txt,.csv,.rtf,.zip,image/*,video/*,application/pdf,text/plain,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document,application/vnd.ms-powerpoint,application/vnd.openxmlformats-officedocument.presentationml.presentation">
                            <div class="w-7 h-7 rounded-md bg-white border border-slate-200 group-hover:border-emerald-300 group-hover:text-emerald-700 shadow-subtle flex items-center justify-center text-slate-500 shrink-0 transition-colors">
                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M15.172 7l-6.586 6.586a2 2 0 102.828 2.828l6.414-6.586a4 4 0 00-5.656-5.656l-6.415 6.585a6 6 0 108.486 8.486L20.5 13"></path></svg>
                            </div>
                            <div class="min-w-0 flex-1 flex items-center justify-between gap-2">
                                <span class="text-xs font-medium text-slate-700 group-hover:text-emerald-700 transition-colors truncate" id="attachmentStatus">No file selected</span>
                                <span class="shrink-0 text-meta uppercase font-bold tracking-wider px-1.5 py-0.5 rounded bg-white border border-slate-200 text-slate-500 group-hover:border-emerald-200 group-hover:text-emerald-700 shadow-subtle">Browse</span>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Message Body -->
                <div class="pt-4 border-t border-slate-100">
                    <div class="flex items-center justify-between gap-2 mb-2">
                        <label for="messageBodyInput" class="block text-xs font-semibold text-slate-700">Message</label>
                        <span id="messageCharCount" class="text-meta font-mono text-slate-500 tabular-nums">0 chars</span>
                    </div>
                    <textarea id="messageBodyInput" name="message" data-presets='["{name}", "{phone}"]' rows="5" class="wa-editor block w-full px-3.5 py-3 min-h-[130px] text-sm sm:text-[15px] border border-slate-200 rounded-xl focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500 bg-white transition-colors shadow-subtle placeholder:text-slate-500 font-sans leading-relaxed" placeholder="Write your message... Use *bold*, _italic_, or {name} / {phone}"></textarea>
                </div>


                <!-- Reply Buttons Builder -->
                <div class="pt-4 border-t border-slate-100">
                    <div class="flex items-center justify-between gap-2 mb-2">
                        <span class="block text-xs font-semibold text-slate-700">Reply buttons <span class="text-slate-500 font-normal">(Optional, up to 3)</span></span>
                        <button type="button" id="addButtonBtn" class="px-2.5 py-1.5 text-meta font-semibold text-emerald-800 bg-emerald-50 border border-emerald-200 rounded-lg hover:bg-emerald-100 transition-colors cursor-pointer">Add button</button>
                    </div>
                    <div id="buttonRows" class="space-y-2"></div>
                    <div id="buttonPreview" class="hidden mt-3 flex flex-wrap gap-2" aria-live="polite" aria-label="Button preview"></div>
                    <p class="text-meta text-slate-500 mt-2">Labels up to 20 characters. Button ID is optional and auto-generated when empty. Buttons need a message and cannot be sent with attachments.</p>
                </div>

                <!-- Footer Actions -->
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 pt-4 border-t border-slate-100">
                    <label class="flex items-center gap-2.5 cursor-pointer group">
                        <input type="checkbox" name="humanize" value="1" checked class="w-4 h-4 rounded border-slate-300 text-emerald-700 focus:ring-emerald-500 focus:ring-offset-0 transition-colors cursor-pointer">
                        <span class="text-xs font-semibold text-slate-700 group-hover:text-slate-900 transition-colors">
                            Paced sending
                        </span>
                    </label>
                    <div class="flex flex-col-reverse sm:flex-row items-stretch sm:items-center justify-end gap-2.5">
                        <button type="reset" class="px-4 py-2.5 text-xs font-semibold text-slate-600 hover:text-slate-900 hover:bg-slate-100 rounded-xl transition-colors btn-tactile active:scale-[0.98] touch-manipulation text-center">Clear</button>
                        <button type="submit" class="px-5 py-2.5 text-body-sm font-bold text-white bg-emerald-700 hover:bg-emerald-800 rounded-xl shadow-sm focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-emerald-600 transition inline-flex items-center justify-center gap-2 btn-tactile active:scale-[0.98] touch-manipulation cursor-pointer">
                            <svg class="w-4 h-4 text-emerald-100" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 19l9 2-9-18-9 18 9-2zm0 0v-8"></path></svg>
                            <span>Send Message</span>
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </section>

    <script>
        (function () {
            const input = document.getElementById('messageBodyInput');
            const counter = document.getElementById('messageCharCount');
            if (!input || !counter) return;
            const updateCount = () => {
                const len = input.value.length;
                counter.textContent = `${len.toLocaleString()} ${len === 1 ? 'char' : 'chars'}`;
            };
            input.addEventListener('input', updateCount);
            if (input.form) {
                input.form.addEventListener('reset', () => setTimeout(updateCount, 0));
            }
            updateCount();
        })();
    </script>

    <script>
        (function () {
            const rows = document.getElementById('buttonRows');
            const addBtn = document.getElementById('addButtonBtn');
            const preview = document.getElementById('buttonPreview');
            if (!rows || !addBtn || !preview) return;
            const refresh = () => {
                const labels = Array.from(rows.querySelectorAll('input[name="button_label[]"]')).map((i) => i.value.trim()).filter(Boolean);
                preview.innerHTML = '';
                preview.classList.toggle('hidden', labels.length === 0);
                preview.classList.toggle('flex', labels.length > 0);
                labels.forEach((label) => {
                    const chip = document.createElement('span');
                    chip.className = 'px-3 py-1.5 text-xs font-semibold text-emerald-800 bg-white border border-emerald-300 rounded-full shadow-subtle';
                    chip.textContent = label;
                    preview.appendChild(chip);
                });
                addBtn.disabled = rows.children.length >= 3;
                addBtn.classList.toggle('opacity-50', addBtn.disabled);
            };
            addBtn.addEventListener('click', () => {
                if (rows.children.length >= 3) return;
                const row = document.createElement('div');
                row.className = 'flex flex-col sm:flex-row gap-2';
                row.innerHTML = '<input name="button_label[]" type="text" maxlength="20" placeholder="Button label, e.g. Yes" aria-label="Button label" class="flex-1 px-3 py-2 text-xs border border-slate-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500 bg-white shadow-subtle text-slate-700">'
                    + '<input name="button_id[]" type="text" maxlength="64" placeholder="Button ID (optional)" aria-label="Button ID (optional)" class="sm:w-44 px-3 py-2 text-xs border border-slate-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500 bg-white shadow-subtle text-slate-700 font-mono">'
                    + '<button type="button" class="px-2.5 py-2 text-meta font-semibold text-rose-600 hover:bg-rose-50 rounded-lg transition-colors cursor-pointer" aria-label="Remove button">Remove</button>';
                row.querySelector('button').addEventListener('click', () => { row.remove(); refresh(); });
                row.querySelectorAll('input').forEach((i) => i.addEventListener('input', refresh));
                rows.appendChild(row);
                row.querySelector('input').focus();
                refresh();
            });
        })();
    </script>
