<?php

declare(strict_types=1);

/**
 * WhatsApp Groups Manager
 */
?>

<!-- Page Header -->
<div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-5">
    <div class="flex items-center gap-2.5">
        <h1 class="text-xl sm:text-2xl font-bold text-slate-900 tracking-tight">WhatsApp Groups</h1>
        <span class="px-2 py-0.5 rounded-full text-[11px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200" id="groupsCountBadge"><?= count($groups) ?></span>
    </div>

    <div class="flex flex-wrap items-center gap-2">
        <a href="<?= e(base_url('index.php?page=message')) ?>" class="px-3.5 py-2 text-[12px] font-semibold text-slate-700 bg-white border border-slate-200 rounded-lg shadow-subtle hover:bg-slate-50 hover:text-slate-900 transition-all inline-flex items-center gap-1.5 btn-tactile touch-manipulation">
            <svg class="w-3.5 h-3.5 text-slate-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path></svg>
            <span>Compose</span>
        </a>
        <button type="button" id="refreshGroupsBtn" onclick="refreshGroupsList(true)" class="px-4 py-2 text-[12px] font-bold text-white bg-emerald-600 hover:bg-emerald-700 rounded-lg shadow-subtle focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-emerald-600 transition-all inline-flex items-center gap-1.5 btn-tactile active:scale-[0.98] touch-manipulation cursor-pointer">
            <svg id="refreshSpinner" class="w-3.5 h-3.5 text-emerald-100" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"></path></svg>
            <span>Sync</span>
        </button>
    </div>
</div>

<!-- Search & Status Bar -->
<div class="bg-white rounded-xl border border-slate-200/80 shadow-subtle p-3 mb-5 flex flex-col sm:flex-row sm:items-center justify-between gap-2.5">
    <div class="relative w-full sm:w-80">
        <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none text-slate-400">
            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
        </div>
        <input type="text" id="groupSearchInput" autocomplete="off" data-lpignore="true" oninput="filterGroups(this.value)" placeholder="Search group name or ID..." class="block w-full pl-8 pr-3 py-1.5 text-[12px] placeholder:text-[11px] placeholder:text-slate-400 border border-slate-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500 bg-slate-50/50 focus:bg-white transition-all text-slate-800">
    </div>

    <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md text-[11px] font-semibold bg-slate-50 border border-slate-200/80 text-slate-700 self-start sm:self-auto shrink-0">
        <span class="w-1.5 h-1.5 rounded-full <?= $deviceConnected ? 'bg-emerald-500' : 'bg-slate-400' ?>"></span>
        <span><?= $deviceConnected ? ($deviceSleeping ? 'Standby' : 'Online') : 'Offline' ?></span>
    </span>
</div>

<!-- Groups Grid -->
<div id="groupsListContainer" class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3.5 mb-8">
    <?php if (empty($groups)): ?>
        <div class="col-span-full bg-white rounded-xl border border-dashed border-slate-300 p-8 text-center" id="emptyGroupsPlaceholder">
            <p class="text-[13px] font-semibold text-slate-900">No groups synced</p>
            <p class="text-[12px] text-slate-500 mt-1 mb-4">Connect WhatsApp and sync to load your groups.</p>
            <button type="button" onclick="refreshGroupsList(true)" class="px-4 py-2 text-[12px] font-bold text-white bg-emerald-600 hover:bg-emerald-700 rounded-lg transition-colors cursor-pointer">Sync Groups</button>
        </div>
    <?php else: ?>
        <?php foreach ($groups as $grp):
            $jid = (string) ($grp['group_jid'] ?? $grp['id']);
            $subject = (string) ($grp['subject'] ?? 'Unnamed Group');
            $members = (int) ($grp['participants_count'] ?? 0);
            $isAdmin = !empty($grp['is_admin']);
            $isAnnounce = !empty($grp['announce']);
            $initial = mb_strtoupper(mb_substr($subject, 0, 1, 'UTF-8'), 'UTF-8');
            $desc = trim((string) ($grp['description'] ?? ''));
            $profilePic = trim((string) ($grp['profile_picture'] ?? ''));
            $hasProfilePic = $profilePic !== '' && preg_match('/^https?:\/\//i', $profilePic) === 1;
        ?>
            <div class="group-card bg-white rounded-xl border border-slate-200/80 shadow-subtle hover:shadow-card hover:border-emerald-300/80 transition-all p-4 flex flex-col justify-between min-w-0" data-name="<?= e(strtolower($subject)) ?>" data-jid="<?= e(strtolower($jid)) ?>">
                <div class="min-w-0">
                    <div class="flex items-start gap-3 mb-3">
                        <?php if ($hasProfilePic): ?>
                            <div class="w-9 h-9 rounded-lg bg-emerald-600 text-white font-bold text-[13px] flex items-center justify-center shrink-0 overflow-hidden relative">
                                <img src="<?= e($profilePic) ?>" alt="<?= e($subject) ?>" referrerpolicy="no-referrer" loading="lazy" class="w-full h-full object-cover" onerror="this.style.display='none'; this.nextElementSibling.classList.remove('hidden');">
                                <span class="hidden"><?= e($initial ?: 'G') ?></span>
                            </div>
                        <?php else: ?>
                            <div class="w-9 h-9 rounded-lg bg-emerald-600 text-white font-bold text-[13px] flex items-center justify-center shrink-0">
                                <?= e($initial ?: 'G') ?>
                            </div>
                        <?php endif; ?>
                        <div class="flex-1 min-w-0">
                            <h3 class="text-[13px] font-bold text-slate-900 truncate" title="<?= e($subject) ?>"><?= e($subject) ?></h3>
                            <div class="flex flex-wrap items-center gap-1.5 mt-1">
                                <span class="px-1.5 py-0.5 rounded text-[10px] font-semibold bg-slate-100 text-slate-600">
                                    <?= $members > 0 ? e((string) $members) . ' members' : 'Group' ?>
                                </span>
                                <?php if ($isAdmin): ?>
                                    <span class="px-1.5 py-0.5 rounded text-[10px] font-bold bg-amber-50 text-amber-700 border border-amber-200">Admin</span>
                                <?php endif; ?>
                                <?php if ($isAnnounce): ?>
                                    <span class="px-1.5 py-0.5 rounded text-[10px] font-medium bg-purple-50 text-purple-700">Announce</span>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <?php if ($desc !== ''): ?>
                        <p class="text-[11px] text-slate-500 mb-3 line-clamp-2 leading-relaxed" title="<?= e($desc) ?>"><?= e($desc) ?></p>
                    <?php endif; ?>

                    <div class="mb-3 flex items-center justify-between gap-1.5 bg-slate-50 border border-slate-200/90 rounded-lg px-2.5 py-1.5">
                        <span class="font-mono text-[11px] text-slate-700 truncate select-all" title="<?= e($jid) ?>"><?= e($jid) ?></span>
                        <button type="button" onclick="copyText('<?= e($jid) ?>', this)" class="shrink-0 text-slate-400 hover:text-slate-900 p-1 rounded hover:bg-white transition-colors cursor-pointer" title="Copy ID" aria-label="Copy Group ID">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 5H6a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2v-1M8 5a2 2 0 002 2h2a2 2 0 002-2M8 5a2 2 0 012-2h2a2 2 0 012 2m0 0h2a2 2 0 012 2v3m2 4H10m0 0l3-3m-3 3l3 3"></path></svg>
                        </button>
                    </div>
                </div>

                <div class="pt-3 border-t border-slate-100 flex items-center gap-2">
                    <a href="<?= e(base_url('index.php?page=message&group=' . urlencode($jid))) ?>" class="flex-1 text-center px-2.5 py-1.5 text-[11px] font-semibold text-slate-700 bg-white border border-slate-200 hover:bg-slate-50 rounded-lg transition-colors shadow-subtle touch-manipulation">
                        Send Message
                    </a>
                    <button type="button" onclick="openQuickCodeModal('<?= e(addslashes($jid)) ?>', '<?= e(addslashes($subject)) ?>')" class="flex-1 px-2.5 py-1.5 text-[11px] font-semibold text-emerald-700 bg-emerald-50 hover:bg-emerald-100/80 border border-emerald-200 rounded-lg transition-colors inline-flex items-center justify-center gap-1 touch-manipulation cursor-pointer">
                        <svg class="w-3 h-3 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 20l4-16m4 4l4 4-4 4M6 16l-4-4 4-4"></path></svg>
                        <span>API Code</span>
                    </button>
                </div>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<!-- Quick Code Modal -->
<div id="quickCodeModal" class="fixed inset-0 z-50 flex items-center justify-center p-3 sm:p-4 bg-slate-900/50 backdrop-blur-xs transition-opacity opacity-0 pointer-events-none" onclick="if(event.target===this) closeQuickCodeModal()">
    <div class="bg-white rounded-xl sm:rounded-2xl border border-slate-200 shadow-2xl w-full max-w-xl max-h-[92dvh] flex flex-col overflow-hidden transform scale-95 transition-all">
        <div class="px-4 py-3 border-b border-slate-100 flex items-center justify-between gap-2 shrink-0">
            <div class="min-w-0">
                <h2 class="text-[13px] sm:text-[14px] font-bold text-slate-900 truncate" id="modalGroupSubject">API Code</h2>
                <p id="modalGroupJid" class="text-[10px] font-mono text-emerald-700 truncate"></p>
            </div>
            <button type="button" onclick="closeQuickCodeModal()" class="w-8 h-8 rounded-lg text-slate-400 hover:text-slate-600 hover:bg-slate-100 flex items-center justify-center shrink-0 transition-colors cursor-pointer" aria-label="Close">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
            </button>
        </div>

        <div class="px-4 border-b border-slate-100 flex items-center justify-between gap-2 bg-white shrink-0">
            <div class="flex items-center gap-1 overflow-x-auto">
                <button type="button" onclick="switchQuickCodeTab('curl')" id="tabBtn_curl" class="quickcode-tab px-2.5 py-2 text-[11px] font-semibold border-b-2 border-emerald-600 text-emerald-700 whitespace-nowrap cursor-pointer">cURL</button>
                <button type="button" onclick="switchQuickCodeTab('php')" id="tabBtn_php" class="quickcode-tab px-2.5 py-2 text-[11px] font-semibold border-b-2 border-transparent text-slate-500 hover:text-slate-900 whitespace-nowrap cursor-pointer">PHP</button>
                <button type="button" onclick="switchQuickCodeTab('js')" id="tabBtn_js" class="quickcode-tab px-2.5 py-2 text-[11px] font-semibold border-b-2 border-transparent text-slate-500 hover:text-slate-900 whitespace-nowrap cursor-pointer">Node.js</button>
                <button type="button" onclick="switchQuickCodeTab('python')" id="tabBtn_python" class="quickcode-tab px-2.5 py-2 text-[11px] font-semibold border-b-2 border-transparent text-slate-500 hover:text-slate-900 whitespace-nowrap cursor-pointer">Python</button>
            </div>
            <button type="button" id="copyCodeSnippetBtn" onclick="copyCurrentCodeSnippet(this)" class="px-2.5 py-1 rounded-md bg-slate-100 hover:bg-slate-200 text-slate-700 text-[11px] font-semibold inline-flex items-center gap-1 shrink-0 transition-colors cursor-pointer">
                <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 5H6a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2v-1M8 5a2 2 0 002 2h2a2 2 0 002-2M8 5a2 2 0 012-2h2a2 2 0 012 2m0 0h2a2 2 0 012 2v3m2 4H10m0 0l3-3m-3 3l3 3"></path></svg>
                <span>Copy</span>
            </button>
        </div>

        <div class="p-4 bg-slate-950 text-slate-100 font-mono text-[11px] sm:text-[12px] overflow-y-auto flex-1">
            <pre class="overflow-x-auto leading-relaxed text-emerald-400" id="quickCodeSnippet"></pre>
        </div>

        <div class="px-4 py-3 bg-slate-50 border-t border-slate-100 flex items-center justify-end gap-2 shrink-0">
            <button type="button" onclick="closeQuickCodeModal()" class="px-3.5 py-1.5 text-[12px] font-semibold text-slate-600 hover:text-slate-900 rounded-lg transition-colors cursor-pointer">Close</button>
            <a id="modalComposeLink" href="#" class="px-3.5 py-1.5 text-[12px] font-bold text-white bg-emerald-600 hover:bg-emerald-700 rounded-lg transition-colors">Open in Composer</a>
        </div>
    </div>
</div>

<script>
window.__WA_GROUPS_CFG = {
    apiUrl: '<?= e(base_url('api/send.php')) ?>',
    groupsApiUrl: '<?= e(base_url('api/groups.php')) ?>',
    apiKey: '<?= e($primaryApiKey) ?>',
    composeUrl: '<?= e(base_url('index.php?page=message&group=')) ?>'
};

let currentModalJid = '';
let currentModalSubject = '';
let currentActiveTab = 'curl';

function openQuickCodeModal(jid, subject) {
    currentModalJid = jid;
    currentModalSubject = subject;
    document.getElementById('modalGroupSubject').textContent = subject;
    document.getElementById('modalGroupJid').textContent = jid;
    document.getElementById('modalComposeLink').href = window.__WA_GROUPS_CFG.composeUrl + encodeURIComponent(jid);

    switchQuickCodeTab(currentActiveTab);

    const modal = document.getElementById('quickCodeModal');
    modal.classList.remove('opacity-0', 'pointer-events-none');
    modal.classList.add('opacity-100');
    modal.querySelector('.transform').classList.remove('scale-95');
    modal.querySelector('.transform').classList.add('scale-100');
}

function closeQuickCodeModal() {
    const modal = document.getElementById('quickCodeModal');
    modal.classList.remove('opacity-100');
    modal.classList.add('opacity-0', 'pointer-events-none');
    modal.querySelector('.transform').classList.remove('scale-100');
    modal.querySelector('.transform').classList.add('scale-95');
}

function switchQuickCodeTab(lang) {
    currentActiveTab = lang;
    document.querySelectorAll('.quickcode-tab').forEach(b => {
        b.classList.remove('border-emerald-600', 'text-emerald-700');
        b.classList.add('border-transparent', 'text-slate-500');
    });
    const activeBtn = document.getElementById('tabBtn_' + lang);
    if (activeBtn) {
        activeBtn.classList.add('border-emerald-600', 'text-emerald-700');
        activeBtn.classList.remove('border-transparent', 'text-slate-500');
    }
    document.getElementById('quickCodeSnippet').textContent = generateSnippet(lang, currentModalJid, window.__WA_GROUPS_CFG.apiUrl, window.__WA_GROUPS_CFG.apiKey);
}

function generateSnippet(lang, jid, url, apiKey) {
    if (lang === 'curl') {
        return `curl -X POST "${url}" \\
  -H "Authorization: Bearer ${apiKey}" \\
  -H "Content-Type: application/json" \\
  -d '{
    "to": "${jid}",
    "message": "Hello WhatsApp Group!"
  }'`;
    }
    if (lang === 'php') {
        return `<?='<'.'?php'?>
$ch = curl_init('${url}');
curl_setopt($ch, CURLOPT_HTTPHEADER, [
    'Authorization: Bearer ${apiKey}',
    'Content-Type: application/json'
]);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
    'to' => '${jid}',
    'message' => 'Hello WhatsApp Group!'
]));
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
echo curl_exec($ch);
curl_close($ch);`;
    }
    if (lang === 'js') {
        return `const res = await fetch('${url}', {
  method: 'POST',
  headers: {
    'Authorization': 'Bearer ${apiKey}',
    'Content-Type': 'application/json'
  },
  body: JSON.stringify({
    to: '${jid}',
    message: 'Hello WhatsApp Group!'
  })
});
console.log(await res.json());`;
    }
    if (lang === 'python') {
        return `import requests

res = requests.post(
    "${url}",
    headers={"Authorization": "Bearer ${apiKey}"},
    json={"to": "${jid}", "message": "Hello WhatsApp Group!"}
)
print(res.json())`;
    }
    return '';
}

function copyCurrentCodeSnippet(btn) {
    const code = document.getElementById('quickCodeSnippet').textContent;
    navigator.clipboard.writeText(code).then(() => {
        const orig = btn.innerHTML;
        btn.innerHTML = '<span>Copied!</span>';
        setTimeout(() => { btn.innerHTML = orig; }, 1500);
    });
}

function copyText(text, btn) {
    navigator.clipboard.writeText(text).then(() => {
        const orig = btn.innerHTML;
        btn.innerHTML = '<span class="text-emerald-600 text-[10px] font-bold">Copied</span>';
        setTimeout(() => { btn.innerHTML = orig; }, 1400);
    });
}

function filterGroups(query) {
    const q = (query || '').toLowerCase().trim();
    const cards = document.querySelectorAll('.group-card');
    let visibleCount = 0;
    cards.forEach(card => {
        const name = card.getAttribute('data-name') || '';
        const jid = card.getAttribute('data-jid') || '';
        const match = name.includes(q) || jid.includes(q);
        card.style.display = match ? '' : 'none';
        if (match) visibleCount++;
    });

    const badge = document.getElementById('groupsCountBadge');
    if (badge) badge.textContent = String(visibleCount);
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

function renderGroupsDOM(groups) {
    const container = document.getElementById('groupsListContainer');
    if (!container) return;

    const countBadge = document.getElementById('groupsCountBadge');
    if (countBadge) countBadge.textContent = String(groups.length);

    if (!groups || groups.length === 0) {
        container.innerHTML = `
            <div class="col-span-full bg-white rounded-xl border border-dashed border-slate-300 p-8 text-center" id="emptyGroupsPlaceholder">
                <p class="text-[13px] font-semibold text-slate-900">No groups synced</p>
                <p class="text-[12px] text-slate-500 mt-1 mb-4">Connect WhatsApp and sync to load your groups.</p>
                <button type="button" onclick="refreshGroupsList(true)" class="px-4 py-2 text-[12px] font-bold text-white bg-emerald-600 hover:bg-emerald-700 rounded-lg transition-colors cursor-pointer">Sync Groups</button>
            </div>`;
        return;
    }

    container.innerHTML = groups.map(grp => {
        const jid = grp.id || grp.group_jid || '';
        const subject = grp.subject || 'Unnamed Group';
        const members = Number(grp.participants_count) || 0;
        const isAdmin = Boolean(grp.is_admin);
        const isAnnounce = Boolean(grp.announce);
        const initial = subject.charAt(0).toUpperCase() || 'G';
        const desc = (grp.description || grp.desc || '').trim();
        const profilePic = (grp.profile_picture || '').trim();

        const safeJid = escapeHtml(jid);
        const safeSubject = escapeHtml(subject);
        const safeDesc = escapeHtml(desc);
        const safePic = /^https?:\/\//i.test(profilePic) ? escapeHtml(profilePic) : '';
        const avatarHtml = safePic
            ? `<div class="w-9 h-9 rounded-lg bg-emerald-600 text-white font-bold text-[13px] flex items-center justify-center shrink-0 overflow-hidden relative">
                   <img src="${safePic}" alt="${safeSubject}" referrerpolicy="no-referrer" loading="lazy" class="w-full h-full object-cover" onerror="this.style.display='none'; this.nextElementSibling.classList.remove('hidden');">
                   <span class="hidden">${escapeHtml(initial)}</span>
               </div>`
            : `<div class="w-9 h-9 rounded-lg bg-emerald-600 text-white font-bold text-[13px] flex items-center justify-center shrink-0">
                   ${escapeHtml(initial)}
               </div>`;

        return `
            <div class="group-card bg-white rounded-xl border border-slate-200/80 shadow-subtle hover:shadow-card hover:border-emerald-300/80 transition-all p-4 flex flex-col justify-between min-w-0" data-name="${escapeHtml(subject.toLowerCase())}" data-jid="${escapeHtml(jid.toLowerCase())}">
                <div class="min-w-0">
                    <div class="flex items-start gap-3 mb-3">
                        ${avatarHtml}
                        <div class="flex-1 min-w-0">
                            <h3 class="text-[13px] font-bold text-slate-900 truncate" title="${safeSubject}">${safeSubject}</h3>
                            <div class="flex flex-wrap items-center gap-1.5 mt-1">
                                <span class="px-1.5 py-0.5 rounded text-[10px] font-semibold bg-slate-100 text-slate-600">
                                    ${members > 0 ? members + ' members' : 'Group'}
                                </span>
                                ${isAdmin ? '<span class="px-1.5 py-0.5 rounded text-[10px] font-bold bg-amber-50 text-amber-700 border border-amber-200">Admin</span>' : ''}
                                ${isAnnounce ? '<span class="px-1.5 py-0.5 rounded text-[10px] font-medium bg-purple-50 text-purple-700">Announce</span>' : ''}
                            </div>
                        </div>
                    </div>

                    ${desc ? `<p class="text-[11px] text-slate-500 mb-3 line-clamp-2 leading-relaxed" title="${safeDesc}">${safeDesc}</p>` : ''}

                    <div class="mb-3 flex items-center justify-between gap-1.5 bg-slate-50 border border-slate-200/90 rounded-lg px-2.5 py-1.5">
                        <span class="font-mono text-[11px] text-slate-700 truncate select-all" title="${safeJid}">${safeJid}</span>
                        <button type="button" onclick="copyText('${safeJid}', this)" class="shrink-0 text-slate-400 hover:text-slate-900 p-1 rounded hover:bg-white transition-colors cursor-pointer" title="Copy ID" aria-label="Copy Group ID">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 5H6a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2v-1M8 5a2 2 0 002 2h2a2 2 0 002-2M8 5a2 2 0 012-2h2a2 2 0 012 2m0 0h2a2 2 0 012 2v3m2 4H10m0 0l3-3m-3 3l3 3"></path></svg>
                        </button>
                    </div>
                </div>

                <div class="pt-3 border-t border-slate-100 flex items-center gap-2">
                    <a href="${window.__WA_GROUPS_CFG.composeUrl + encodeURIComponent(jid)}" class="flex-1 text-center px-2.5 py-1.5 text-[11px] font-semibold text-slate-700 bg-white border border-slate-200 hover:bg-slate-50 rounded-lg transition-colors shadow-subtle touch-manipulation">
                        Send Message
                    </a>
                    <button type="button" onclick="openQuickCodeModal('${safeJid}', '${safeSubject.replace(/'/g, "\\'")}')" class="flex-1 px-2.5 py-1.5 text-[11px] font-semibold text-emerald-700 bg-emerald-50 hover:bg-emerald-100/80 border border-emerald-200 rounded-lg transition-colors inline-flex items-center justify-center gap-1 touch-manipulation cursor-pointer">
                        <svg class="w-3 h-3 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 20l4-16m4 4l4 4-4 4M6 16l-4-4 4-4"></path></svg>
                        <span>API Code</span>
                    </button>
                </div>
            </div>`;
    }).join('');
}

async function refreshGroupsList(force = false) {
    const btn = document.getElementById('refreshGroupsBtn');
    const spinner = document.getElementById('refreshSpinner');
    if (spinner) spinner.classList.add('animate-spin');
    if (btn) btn.disabled = true;

    try {
        const res = await fetch(window.__WA_GROUPS_CFG.groupsApiUrl + (force ? '?refresh=1' : ''));
        const data = await res.json();
        if (data.ok && Array.isArray(data.groups)) {
            renderGroupsDOM(data.groups);
            const searchInput = document.getElementById('groupSearchInput');
            if (searchInput && searchInput.value.trim() !== '') {
                filterGroups(searchInput.value);
            }
            const originalText = btn.innerHTML;
            if (data.cached) {
                btn.innerHTML = '<span class="font-semibold">Cached</span>';
                if (typeof showToast === 'function' && data.notice) {
                    showToast(data.notice, 'info');
                }
            } else {
                btn.innerHTML = '<span class="font-bold">✓ Synced</span>';
            }
            setTimeout(() => { btn.innerHTML = originalText; }, 2000);
        } else {
            alert(data.error || 'Failed to sync groups.');
        }
    } catch (e) {
        alert('Network error: ' + e.message);
    } finally {
        if (spinner) spinner.classList.remove('animate-spin');
        if (btn) btn.disabled = false;
    }
}
</script>
