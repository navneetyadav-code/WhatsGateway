<?php

declare(strict_types=1);

/**
 * WhatsApp Groups Manager
 */
?>

<h1 class="sr-only">WhatsApp groups</h1>
<!-- Single Compact Toolbar (title comes from top navbar) -->
<div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2.5 pb-3.5 mb-4 border-b border-slate-200">
    <div class="flex items-center gap-2 flex-1 min-w-0">
        <form id="groupsSearchForm" method="get" action="<?= e(base_url('index.php')) ?>" class="flex items-center gap-2 w-full sm:w-auto" role="search">
            <input type="hidden" name="page" value="groups">
            <div class="relative w-full sm:w-72">
                <span class="absolute inset-y-0 left-0 pl-2.5 flex items-center pointer-events-none text-slate-500">
                    <i data-lucide="search" class="w-3.5 h-3.5"></i>
                </span>
                <input type="search" id="groupSearchInput" name="q" value="<?= e($groupsSearch) ?>" autocomplete="off" data-lpignore="true" placeholder="Search group name or ID..." aria-label="Search groups by name or ID" class="block w-full pl-8 pr-3 py-1.5 text-xs placeholder:text-slate-500 border border-slate-300 rounded-md focus:outline-none focus:ring-2 focus:ring-slate-900/15 focus:border-slate-900 bg-white transition-colors text-slate-800">
            </div>
            <button type="submit" class="px-3 py-1.5 text-xs font-semibold text-white bg-slate-900 hover:bg-slate-800 rounded-md transition-colors cursor-pointer shrink-0">Search</button>
            <a id="groupsClearLink" href="<?= e(base_url('index.php?page=groups')) ?>" class="text-xs font-medium text-slate-600 hover:text-slate-900 underline shrink-0<?= $groupsSearch === '' ? ' hidden' : '' ?>">Clear</a>
        </form>

        <span class="px-2 py-0.5 rounded-md text-meta font-semibold bg-slate-100 text-slate-700 border border-slate-200 shrink-0" id="groupsCountBadge" title="Total groups matching the current filter"><?= (int) $groupsTotal ?></span>

        <span class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-md text-meta font-medium bg-white border border-slate-200 text-slate-600 shrink-0">
            <span class="w-1.5 h-1.5 rounded-full <?= $deviceConnected ? 'bg-emerald-500' : 'bg-slate-400' ?>"></span>
            <span><?= $deviceConnected ? ($deviceSleeping ? 'Standby' : 'Online') : 'Offline' ?></span>
        </span>
    </div>

    <div class="flex items-center gap-2 shrink-0">
        <a href="<?= e(base_url('index.php?page=message')) ?>" class="px-3 py-1.5 text-xs font-medium text-slate-700 bg-white border border-slate-300 rounded-md hover:bg-slate-50 transition-colors inline-flex items-center gap-1.5">
            <i data-lucide="pen-line" class="w-3.5 h-3.5 text-slate-500"></i>
            <span>New message</span>
        </a>
        <button type="button" id="refreshGroupsBtn" onclick="refreshGroupsList(true)" class="px-3 py-1.5 text-xs font-medium text-white bg-slate-900 hover:bg-slate-800 rounded-md transition-colors inline-flex items-center gap-1.5 cursor-pointer">
            <i id="refreshSpinner" data-lucide="refresh-cw" class="w-3.5 h-3.5"></i>
            <span>Refresh groups</span>
        </button>
    </div>
</div>

<!-- Groups Grid -->
<div id="groupsListContainer" class="wg-groups-reserved grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3 mb-6">
    <?php if (empty($groups)): ?>
        <div class="col-span-full bg-white rounded-xl border border-dashed border-slate-300 p-8 text-center" id="emptyGroupsPlaceholder">
            <p class="text-body-sm font-semibold text-slate-900">No groups yet</p>
            <p class="text-xs text-slate-500 mt-1 mb-4">Connect WhatsApp, then refresh to load your groups.</p>
            <button type="button" onclick="refreshGroupsList(true)" class="px-4 py-2 text-xs font-bold text-white bg-emerald-700 hover:bg-emerald-800 rounded-lg transition-colors cursor-pointer">Refresh groups</button>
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
            <div class="group-card bg-white rounded-xl border border-slate-200/80 shadow-subtle hover:shadow-card hover:border-emerald-300/80 transition-colors p-4 flex flex-col justify-between min-w-0" data-name="<?= e(strtolower($subject)) ?>" data-jid="<?= e(strtolower($jid)) ?>">
                <div class="min-w-0">
                    <div class="flex items-start gap-3 mb-3">
                        <?php if ($hasProfilePic): ?>
                            <div class="w-9 h-9 rounded-lg bg-emerald-700 text-white font-bold text-body-sm flex items-center justify-center shrink-0 overflow-hidden relative">
                                <img src="<?= e($profilePic) ?>" alt="<?= e($subject) ?>" referrerpolicy="no-referrer" loading="lazy" width="36" height="36" class="w-full h-full object-cover" onerror="this.style.display='none'; this.nextElementSibling.classList.remove('hidden');">
                                <span class="hidden"><?= e($initial ?: 'G') ?></span>
                            </div>
                        <?php else: ?>
                            <div class="w-9 h-9 rounded-lg bg-emerald-700 text-white font-bold text-body-sm flex items-center justify-center shrink-0">
                                <?= e($initial ?: 'G') ?>
                            </div>
                        <?php endif; ?>
                        <div class="flex-1 min-w-0">
                            <h3 class="text-body-sm font-bold text-slate-900 truncate" title="<?= e($subject) ?>"><?= e($subject) ?></h3>
                            <div class="flex flex-wrap items-center gap-1.5 mt-1">
                                <span class="px-1.5 py-0.5 rounded text-meta font-semibold bg-slate-100 text-slate-600">
                                    <?= $members > 0 ? e((string) $members) . ($members === 1 ? ' member' : ' members') : 'Group' ?>
                                </span>
                                <?php if ($isAdmin): ?>
                                    <span class="px-1.5 py-0.5 rounded text-meta font-bold bg-amber-50 text-amber-700 border border-amber-200">Admin</span>
                                <?php endif; ?>
                                <?php if ($isAnnounce): ?>
                                    <span class="px-1.5 py-0.5 rounded text-meta font-medium bg-slate-50 text-slate-600">Announcement-only</span>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <?php if ($desc !== ''): ?>
                        <p class="text-meta text-slate-500 mb-3 line-clamp-2 leading-relaxed" title="<?= e($desc) ?>"><?= e($desc) ?></p>
                    <?php endif; ?>

                    <div class="mb-3 flex items-center justify-between gap-1.5 bg-slate-50 border border-slate-200/90 rounded-lg px-2.5 py-1.5">
                        <span class="font-mono text-meta text-slate-700 truncate select-all" title="<?= e($jid) ?>"><?= e($jid) ?></span>
                        <button type="button" onclick="copyText('<?= e($jid) ?>', this)" class="shrink-0 text-slate-500 hover:text-slate-900 p-1 rounded hover:bg-white transition-colors cursor-pointer" title="Copy ID" aria-label="Copy Group ID">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 5H6a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2v-1M8 5a2 2 0 002 2h2a2 2 0 002-2M8 5a2 2 0 012-2h2a2 2 0 012 2m0 0h2a2 2 0 012 2v3m2 4H10m0 0l3-3m-3 3l3 3"></path></svg>
                        </button>
                    </div>
                </div>

                <div class="pt-3 border-t border-slate-100 flex items-center gap-2">
                    <a href="<?= e(base_url('index.php?page=message&group=' . urlencode($jid))) ?>" class="flex-1 text-center px-2.5 py-1.5 text-meta font-semibold text-slate-700 bg-white border border-slate-200 hover:bg-slate-50 rounded-lg transition-colors shadow-subtle touch-manipulation">
                        Send Message
                    </a>
                    <button type="button" onclick="openQuickCodeModal('<?= e(addslashes($jid)) ?>', '<?= e(addslashes($subject)) ?>')" class="flex-1 px-2.5 py-1.5 text-meta font-semibold text-emerald-700 bg-emerald-50 hover:bg-emerald-100/80 border border-emerald-200 rounded-lg transition-colors inline-flex items-center justify-center gap-1 touch-manipulation cursor-pointer">
                        <svg class="w-3 h-3 text-emerald-700" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 20l4-16m4 4l4 4-4 4M6 16l-4-4 4-4"></path></svg>
                        <span>API Code</span>
                    </button>
                </div>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<div id="groupsPaginationWrap" class="flex flex-wrap items-center justify-between gap-2 mb-6 -mt-3<?= $groupsTotal > 0 ? '' : ' hidden' ?>">
    <?php if ($groupsTotal > 0): ?>
    <div class="text-xs text-slate-500">Showing <strong class="text-slate-900 font-mono tabular-nums"><?= $groupsOffset + 1 ?></strong>–<strong class="text-slate-900 font-mono tabular-nums"><?= min($groupsTotal, $groupsOffset + count($groups)) ?></strong> of <strong class="text-slate-900 font-mono tabular-nums"><?= (int) $groupsTotal ?></strong> groups</div>
    <?php if ($groupsTotalPages > 1): ?>
    <nav class="flex items-center gap-1.5" aria-label="Groups pages">
        <?php $groupsPagerQuery = $groupsSearch !== '' ? '&q=' . urlencode($groupsSearch) : ''; ?>
        <?php if ($groupsPage > 1): ?><a href="<?= e(base_url('index.php?page=groups&p=' . ($groupsPage - 1) . $groupsPagerQuery)) ?>" data-page="<?= (int) ($groupsPage - 1) ?>" class="groups-page-link px-2.5 py-1 text-xs font-medium text-slate-700 bg-white border border-slate-300 rounded-md hover:bg-slate-50 transition-colors">Previous</a><?php else: ?><button disabled class="px-2.5 py-1 text-xs font-medium text-slate-400 bg-slate-100 border border-slate-200 rounded-md cursor-not-allowed">Previous</button><?php endif; ?>
        <span class="px-2 text-xs font-medium text-slate-700 font-mono tabular-nums"><?= (int) $groupsPage ?> / <?= (int) $groupsTotalPages ?></span>
        <?php if ($groupsPage < $groupsTotalPages): ?><a href="<?= e(base_url('index.php?page=groups&p=' . ($groupsPage + 1) . $groupsPagerQuery)) ?>" data-page="<?= (int) ($groupsPage + 1) ?>" class="groups-page-link px-2.5 py-1 text-xs font-medium text-slate-700 bg-white border border-slate-300 rounded-md hover:bg-slate-50 transition-colors">Next</a><?php else: ?><button disabled class="px-2.5 py-1 text-xs font-medium text-slate-400 bg-slate-100 border border-slate-200 rounded-md cursor-not-allowed">Next</button><?php endif; ?>
    </nav>
    <?php endif; ?>
    <?php endif; ?>
</div>

<!-- Quick Code Modal -->
<div id="quickCodeModal" class="fixed inset-0 z-50 flex items-center justify-center p-3 sm:p-4 bg-slate-900/50 backdrop-blur-sm transition-opacity opacity-0 pointer-events-none" onclick="if(event.target===this) closeQuickCodeModal()">
    <div class="bg-white rounded-xl sm:rounded-2xl border border-slate-200 shadow-2xl w-full max-w-xl max-h-[92dvh] flex flex-col overflow-hidden transform scale-95 transition">
        <div class="px-4 py-3 border-b border-slate-100 flex items-center justify-between gap-2 shrink-0">
            <div class="min-w-0">
                <h2 class="text-body-sm sm:text-sm font-bold text-slate-900 truncate" id="modalGroupSubject">API Code</h2>
                <p id="modalGroupJid" class="text-meta font-mono text-emerald-700 truncate"></p>
            </div>
            <button type="button" onclick="closeQuickCodeModal()" class="w-8 h-8 rounded-lg text-slate-500 hover:text-slate-600 hover:bg-slate-100 flex items-center justify-center shrink-0 transition-colors cursor-pointer" aria-label="Close">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
            </button>
        </div>

        <div class="px-4 border-b border-slate-100 flex items-center justify-between gap-2 bg-white shrink-0">
            <div class="flex items-center gap-1 overflow-x-auto">
                <button type="button" onclick="switchQuickCodeTab('curl')" id="tabBtn_curl" class="quickcode-tab px-2.5 py-2 text-meta font-semibold border-b-2 border-emerald-600 text-emerald-700 whitespace-nowrap cursor-pointer">cURL</button>
                <button type="button" onclick="switchQuickCodeTab('php')" id="tabBtn_php" class="quickcode-tab px-2.5 py-2 text-meta font-semibold border-b-2 border-transparent text-slate-500 hover:text-slate-900 whitespace-nowrap cursor-pointer">PHP</button>
                <button type="button" onclick="switchQuickCodeTab('js')" id="tabBtn_js" class="quickcode-tab px-2.5 py-2 text-meta font-semibold border-b-2 border-transparent text-slate-500 hover:text-slate-900 whitespace-nowrap cursor-pointer">Node.js</button>
                <button type="button" onclick="switchQuickCodeTab('python')" id="tabBtn_python" class="quickcode-tab px-2.5 py-2 text-meta font-semibold border-b-2 border-transparent text-slate-500 hover:text-slate-900 whitespace-nowrap cursor-pointer">Python</button>
            </div>
            <button type="button" id="copyCodeSnippetBtn" onclick="copyCurrentCodeSnippet(this)" class="px-2.5 py-1 rounded-md bg-slate-100 hover:bg-slate-200 text-slate-700 text-meta font-semibold inline-flex items-center gap-1 shrink-0 transition-colors cursor-pointer">
                <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 5H6a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2v-1M8 5a2 2 0 002 2h2a2 2 0 002-2M8 5a2 2 0 012-2h2a2 2 0 012 2m0 0h2a2 2 0 012 2v3m2 4H10m0 0l3-3m-3 3l3 3"></path></svg>
                <span>Copy</span>
            </button>
        </div>

        <div class="p-4 bg-slate-950 text-slate-100 font-mono text-meta sm:text-xs overflow-y-auto flex-1">
            <pre class="overflow-x-auto leading-relaxed text-emerald-400" id="quickCodeSnippet"></pre>
        </div>

        <div class="px-4 py-3 bg-slate-50 border-t border-slate-100 flex items-center justify-end gap-2 shrink-0">
            <button type="button" onclick="closeQuickCodeModal()" class="px-3.5 py-1.5 text-xs font-semibold text-slate-600 hover:text-slate-900 rounded-lg transition-colors cursor-pointer">Close</button>
            <a id="modalComposeLink" href="#" class="px-3.5 py-1.5 text-xs font-bold text-white bg-emerald-700 hover:bg-emerald-800 rounded-lg transition-colors">Message this group</a>
        </div>
    </div>
</div>

<script>
window.__WA_GROUPS_CFG = {
    apiUrl: '<?= e(base_url('api/send.php')) ?>',
    groupsApiUrl: '<?= e(base_url('api/groups.php')) ?>',
    groupsListUrl: '<?= e(base_url('index.php?page=groups-list')) ?>',
    groupsPageUrl: '<?= e(base_url('index.php?page=groups')) ?>',
    apiKey: '<?= e($primaryApiKey) ?>',
    composeUrl: '<?= e(base_url('index.php?page=message&group=')) ?>',
    search: <?= json_encode($groupsSearch) ?>,
    page: <?= (int) $groupsPage ?>,
    totalPages: <?= (int) $groupsTotalPages ?>,
    limit: <?= (int) $groupsPerPage ?>,
    offset: <?= (int) $groupsOffset ?>
};

var currentModalJid = '';
var currentModalSubject = '';
var currentActiveTab = 'curl';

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
echo curl_exec($ch);`;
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
        btn.innerHTML = '<span>Copied</span>';
        setTimeout(() => { btn.innerHTML = orig; }, 1500);
    });
}

function copyText(text, btn) {
    navigator.clipboard.writeText(text).then(() => {
        const orig = btn.innerHTML;
        btn.innerHTML = '<span class="text-emerald-700 text-meta font-bold">Copied</span>';
        setTimeout(() => { btn.innerHTML = orig; }, 1400);
    });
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

function renderGroupsDOM(groups, total, queryText) {
    const container = document.getElementById('groupsListContainer');
    if (!container) return;

    const countBadge = document.getElementById('groupsCountBadge');
    if (countBadge) countBadge.textContent = String(typeof total === 'number' ? total : groups.length);

    if (!groups || groups.length === 0) {
        if (queryText) {
            container.innerHTML = `
                <div class="col-span-full bg-white rounded-xl border border-dashed border-slate-300 p-8 text-center">
                    <p class="text-body-sm font-semibold text-slate-900">No groups match your search</p>
                    <p class="text-xs text-slate-500 mt-1 mb-4">No cached groups matched &ldquo;${escapeHtml(queryText)}&rdquo;.</p>
                    <a href="${escapeHtml(window.__WA_GROUPS_CFG.groupsPageUrl)}" class="groups-clear-inline inline-block px-4 py-2 text-xs font-bold text-slate-700 bg-white border border-slate-300 hover:bg-slate-50 rounded-lg transition-colors">Clear search</a>
                </div>`;
        } else {
            container.innerHTML = `
                <div class="col-span-full bg-white rounded-xl border border-dashed border-slate-300 p-8 text-center">
                    <p class="text-body-sm font-semibold text-slate-900">No groups yet</p>
                    <p class="text-xs text-slate-500 mt-1 mb-4">Connect WhatsApp, then refresh to load your groups.</p>
                    <button type="button" onclick="refreshGroupsList(true)" class="px-4 py-2 text-xs font-bold text-white bg-emerald-700 hover:bg-emerald-800 rounded-lg transition-colors cursor-pointer">Refresh groups</button>
                </div>`;
        }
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
            ? `<div class="w-9 h-9 rounded-lg bg-emerald-700 text-white font-bold text-body-sm flex items-center justify-center shrink-0 overflow-hidden relative">
                   <img src="${safePic}" alt="${safeSubject}" referrerpolicy="no-referrer" loading="lazy" width="36" height="36" class="w-full h-full object-cover" onerror="this.style.display='none'; this.nextElementSibling.classList.remove('hidden');">
                   <span class="hidden">${escapeHtml(initial)}</span>
               </div>`
            : `<div class="w-9 h-9 rounded-lg bg-emerald-700 text-white font-bold text-body-sm flex items-center justify-center shrink-0">
                   ${escapeHtml(initial)}
               </div>`;

        return `
            <div class="group-card bg-white rounded-xl border border-slate-200/80 shadow-subtle hover:shadow-card hover:border-emerald-300/80 transition-colors p-4 flex flex-col justify-between min-w-0" data-name="${escapeHtml(subject.toLowerCase())}" data-jid="${escapeHtml(jid.toLowerCase())}">
                <div class="min-w-0">
                    <div class="flex items-start gap-3 mb-3">
                        ${avatarHtml}
                        <div class="flex-1 min-w-0">
                            <h3 class="text-body-sm font-bold text-slate-900 truncate" title="${safeSubject}">${safeSubject}</h3>
                            <div class="flex flex-wrap items-center gap-1.5 mt-1">
                                <span class="px-1.5 py-0.5 rounded text-meta font-semibold bg-slate-100 text-slate-600">
                                    ${members > 0 ? members + (members === 1 ? ' member' : ' members') : 'Group'}
                                </span>
                                ${isAdmin ? '<span class="px-1.5 py-0.5 rounded text-meta font-bold bg-amber-50 text-amber-700 border border-amber-200">Admin</span>' : ''}
                                ${isAnnounce ? '<span class="px-1.5 py-0.5 rounded text-meta font-medium bg-slate-50 text-slate-600">Announcement-only</span>' : ''}
                            </div>
                        </div>
                    </div>

                    ${desc ? `<p class="text-meta text-slate-500 mb-3 line-clamp-2 leading-relaxed" title="${safeDesc}">${safeDesc}</p>` : ''}

                    <div class="mb-3 flex items-center justify-between gap-1.5 bg-slate-50 border border-slate-200/90 rounded-lg px-2.5 py-1.5">
                        <span class="font-mono text-meta text-slate-700 truncate select-all" title="${safeJid}">${safeJid}</span>
                        <button type="button" data-copy-jid="${safeJid}" class="groups-copy-btn shrink-0 text-slate-500 hover:text-slate-900 p-1 rounded hover:bg-white transition-colors cursor-pointer" title="Copy ID" aria-label="Copy Group ID">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 5H6a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2v-1M8 5a2 2 0 002 2h2a2 2 0 002-2M8 5a2 2 0 012-2h2a2 2 0 012 2m0 0h2a2 2 0 012 2v3m2 4H10m0 0l3-3m-3 3l3 3"></path></svg>
                        </button>
                    </div>
                </div>

                <div class="pt-3 border-t border-slate-100 flex items-center gap-2">
                    <a href="${window.__WA_GROUPS_CFG.composeUrl + encodeURIComponent(jid)}" class="flex-1 text-center px-2.5 py-1.5 text-meta font-semibold text-slate-700 bg-white border border-slate-200 hover:bg-slate-50 rounded-lg transition-colors shadow-subtle touch-manipulation">
                        Send Message
                    </a>
                    <button type="button" data-modal-jid="${safeJid}" data-modal-subject="${safeSubject}" class="groups-code-btn flex-1 px-2.5 py-1.5 text-meta font-semibold text-emerald-700 bg-emerald-50 hover:bg-emerald-100/80 border border-emerald-200 rounded-lg transition-colors inline-flex items-center justify-center gap-1 touch-manipulation cursor-pointer">
                        <svg class="w-3 h-3 text-emerald-700" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 20l4-16m4 4l4 4-4 4M6 16l-4-4 4-4"></path></svg>
                        <span>API Code</span>
                    </button>
                </div>
            </div>`;
    }).join('');
}

function renderGroupsPagination({ total, page, totalPages, offset, count, q }) {
    const wrap = document.getElementById('groupsPaginationWrap');
    if (!wrap) return;
    if (!total || total <= 0) {
        wrap.innerHTML = '';
        wrap.classList.add('hidden');
        return;
    }
    wrap.classList.remove('hidden');
    const start = offset + 1;
    const end = Math.min(total, offset + count);
    const pagerQuery = q ? '&q=' + encodeURIComponent(q) : '';
    const basePageUrl = window.__WA_GROUPS_CFG.groupsPageUrl;
    let navHtml = '';
    if (totalPages > 1) {
        const prevHtml = page > 1
            ? `<a href="${escapeHtml(basePageUrl + '&p=' + (page - 1) + pagerQuery)}" data-page="${page - 1}" class="groups-page-link px-2.5 py-1 text-xs font-medium text-slate-700 bg-white border border-slate-300 rounded-md hover:bg-slate-50 transition-colors">Previous</a>`
            : `<button disabled class="px-2.5 py-1 text-xs font-medium text-slate-400 bg-slate-100 border border-slate-200 rounded-md cursor-not-allowed">Previous</button>`;
        const nextHtml = page < totalPages
            ? `<a href="${escapeHtml(basePageUrl + '&p=' + (page + 1) + pagerQuery)}" data-page="${page + 1}" class="groups-page-link px-2.5 py-1 text-xs font-medium text-slate-700 bg-white border border-slate-300 rounded-md hover:bg-slate-50 transition-colors">Next</a>`
            : `<button disabled class="px-2.5 py-1 text-xs font-medium text-slate-400 bg-slate-100 border border-slate-200 rounded-md cursor-not-allowed">Next</button>`;
        navHtml = `<nav class="flex items-center gap-1.5" aria-label="Groups pages">${prevHtml}<span class="px-2 text-xs font-medium text-slate-700 font-mono tabular-nums">${page} / ${totalPages}</span>${nextHtml}</nav>`;
    }
    wrap.innerHTML = `<div class="text-xs text-slate-500">Showing <strong class="text-slate-900 font-mono tabular-nums">${start}</strong>–<strong class="text-slate-900 font-mono tabular-nums">${end}</strong> of <strong class="text-slate-900 font-mono tabular-nums">${total}</strong> groups</div>${navHtml}`;
}

async function refreshGroupsList(force = false) {
    const btn = document.getElementById('refreshGroupsBtn');
    const spinner = document.getElementById('refreshSpinner');
    if (spinner) spinner.classList.add('animate-spin');
    if (btn) btn.disabled = true;

    try {
        const params = new URLSearchParams({ limit: String(window.__WA_GROUPS_CFG.limit), offset: String(window.__WA_GROUPS_CFG.offset) });
        if (window.__WA_GROUPS_CFG.search) params.set('search', window.__WA_GROUPS_CFG.search);
        if (force) params.set('refresh', '1');
        const res = await fetch(window.__WA_GROUPS_CFG.groupsApiUrl + '?' + params.toString());
        const data = await res.json();
        if (data.ok && Array.isArray(data.groups)) {
            renderGroupsDOM(data.groups, data.total, window.__WA_GROUPS_CFG.search);
            const total = typeof data.total === 'number' ? data.total : data.groups.length;
            const totalPages = Math.max(1, Math.ceil(total / window.__WA_GROUPS_CFG.limit));
            renderGroupsPagination({
                total,
                page: window.__WA_GROUPS_CFG.page || 1,
                totalPages,
                offset: window.__WA_GROUPS_CFG.offset || 0,
                count: data.groups.length,
                q: window.__WA_GROUPS_CFG.search || ''
            });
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

(() => {
    const searchForm = document.getElementById('groupsSearchForm');
    const searchInput = document.getElementById('groupSearchInput');
    const clearLink = document.getElementById('groupsClearLink');
    const container = document.getElementById('groupsListContainer');
    const paginationWrap = document.getElementById('groupsPaginationWrap');
    let reqSeq = 0;
    let activeController = null;

    const syncUrl = (q, p, mode) => {
        if (mode === 'none') return;
        try {
            const url = new URL(window.location.href);
            if (q) url.searchParams.set('q', q); else url.searchParams.delete('q');
            if (p > 1) url.searchParams.set('p', String(p)); else url.searchParams.delete('p');
            if (mode === 'push') window.history.pushState({ groupsQ: q, groupsP: p }, '', url.toString());
            else window.history.replaceState({ groupsQ: q, groupsP: p }, '', url.toString());
        } catch (_) {}
    };

    async function loadGroups(overrides = {}, historyMode = 'push') {
        const nextQ = (overrides.q !== undefined ? String(overrides.q) : (window.__WA_GROUPS_CFG.search || '')).trim();
        const nextP = Math.max(1, Number(overrides.p !== undefined ? overrides.p : (window.__WA_GROUPS_CFG.page || 1)));
        const seq = ++reqSeq;
        if (activeController) activeController.abort();
        activeController = new AbortController();

        const params = new URLSearchParams();
        if (nextQ) params.set('q', nextQ);
        if (nextP > 1) params.set('p', String(nextP));
        const sep = window.__WA_GROUPS_CFG.groupsListUrl.includes('?') ? '&' : '?';
        const url = window.__WA_GROUPS_CFG.groupsListUrl + (params.toString() ? sep + params.toString() : '');

        try {
            const res = await fetch(url, {
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
                signal: activeController.signal
            });
            const data = await res.json().catch(() => ({}));
            if (seq !== reqSeq) return;
            if (!res.ok || data.ok === false || !Array.isArray(data.groups)) {
                throw new Error(data.error || 'Could not load groups.');
            }
            window.__WA_GROUPS_CFG.search = data.q || '';
            window.__WA_GROUPS_CFG.page = Number(data.page || 1);
            window.__WA_GROUPS_CFG.totalPages = Number(data.total_pages || 1);
            window.__WA_GROUPS_CFG.offset = Number(data.offset || 0);

            if (clearLink) clearLink.classList.toggle('hidden', !window.__WA_GROUPS_CFG.search);
            renderGroupsDOM(data.groups, Number(data.total || 0), window.__WA_GROUPS_CFG.search);
            renderGroupsPagination({
                total: Number(data.total || 0),
                page: window.__WA_GROUPS_CFG.page,
                totalPages: window.__WA_GROUPS_CFG.totalPages,
                offset: window.__WA_GROUPS_CFG.offset,
                count: data.groups.length,
                q: window.__WA_GROUPS_CFG.search
            });
            syncUrl(window.__WA_GROUPS_CFG.search, window.__WA_GROUPS_CFG.page, historyMode);
        } catch (err) {
            if (err && err.name === 'AbortError') return;
            if (typeof showToast === 'function') showToast(err?.message || 'Could not load groups.', 'error');
        }
    }

    if (searchForm && searchInput) {
        searchForm.addEventListener('submit', (e) => {
            e.preventDefault();
            loadGroups({ q: searchInput.value, p: 1 }, 'push');
        });
        const debounce = (window.WGCore && window.WGCore.debounce) || ((fn, w) => { let t; return (...a) => { clearTimeout(t); t = setTimeout(() => fn(...a), w || 180); }; });
        searchInput.addEventListener('input', debounce(() => {
            loadGroups({ q: searchInput.value, p: 1 }, 'replace');
        }, 180));
    }

    clearLink?.addEventListener('click', (e) => {
        e.preventDefault();
        if (searchInput) searchInput.value = '';
        loadGroups({ q: '', p: 1 }, 'push');
    });

    container?.addEventListener('click', (e) => {
        const clearInline = e.target.closest('.groups-clear-inline');
        if (clearInline) {
            e.preventDefault();
            if (searchInput) searchInput.value = '';
            loadGroups({ q: '', p: 1 }, 'push');
            return;
        }
        const copyBtn = e.target.closest('.groups-copy-btn');
        if (copyBtn) {
            copyText(copyBtn.dataset.copyJid || '', copyBtn);
            return;
        }
        const codeBtn = e.target.closest('.groups-code-btn');
        if (codeBtn) {
            openQuickCodeModal(codeBtn.dataset.modalJid || '', codeBtn.dataset.modalSubject || '');
        }
    });

    paginationWrap?.addEventListener('click', (e) => {
        const link = e.target.closest('.groups-page-link');
        if (!link) return;
        e.preventDefault();
        loadGroups({ p: Number(link.dataset.page || 1) }, 'push');
    });

    const onGroupsPopstate = () => {
        const params = new URLSearchParams(window.location.search);
        const q = params.get('q') || '';
        const p = Number(params.get('p') || 1);
        if (searchInput) searchInput.value = q;
        loadGroups({ q, p }, 'none');
    };
    window.addEventListener('popstate', onGroupsPopstate);
    if (window.WGNavShell && typeof window.WGNavShell.registerCleanup === 'function') {
        window.WGNavShell.registerCleanup(() => {
            if (activeController) {
                try { activeController.abort(); } catch (_) {}
                activeController = null;
            }
            window.removeEventListener('popstate', onGroupsPopstate);
        });
    }
})();
</script>
