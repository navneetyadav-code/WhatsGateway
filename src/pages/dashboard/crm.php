<?php
declare(strict_types=1);
/** CRM Inbox: Epifive 3-pane layout in WhatsGateway style. */
$crmPriorityFilter = $crmPriorityFilter ?? 'all';
$crmName = static fn(array $row): string => CrmFormat::displayName($row);
$crmInitials = static fn(string $name): string => CrmFormat::initials($name);
$crmQs = static function (array $extra) use ($crmSearch, $crmFilter, $crmStatusFilter, $crmAssignFilter, $crmPriorityFilter): string {
    $q = ['page' => 'crm'];
    if ($crmSearch !== '') $q['q'] = $crmSearch;
    if ($crmFilter !== 'all') $q['f'] = $crmFilter;
    if ($crmStatusFilter !== 'all') $q['s'] = $crmStatusFilter;
    if ($crmAssignFilter !== 'all') $q['a'] = $crmAssignFilter;
    if (($crmPriorityFilter ?? 'all') !== 'all') $q['pr'] = $crmPriorityFilter;
    $q = array_merge($q, $extra); // explicit extra (e.g. filter pill) always wins
    if (($q['f'] ?? 'all') === 'all') unset($q['f']);
    if (($q['s'] ?? 'all') === 'all') unset($q['s']);
    if (($q['a'] ?? 'all') === 'all') unset($q['a']);
    if (($q['pr'] ?? 'all') === 'all') unset($q['pr']);
    return 'index.php?' . http_build_query($q);
};
$hasAnyFilter = ($crmFilter !== 'all' || $crmStatusFilter !== 'all' || $crmAssignFilter !== 'all' || ($crmPriorityFilter ?? 'all') !== 'all');
$selName = $crmSelected !== null ? $crmName($crmSelected) : '';
$selStatus = $crmSelected !== null ? CrmFormat::normalizeStatus($crmSelected['crm_status'] ?? 'open') : 'open';
$selPriority = $crmSelected !== null ? (CrmRepository::normalizePriority($crmSelected['crm_priority'] ?? 'normal') ?? 'normal') : 'normal';
?>
<style>
.dashboard.crm-shell{display:flex;flex-direction:column;gap:0;max-width:none;width:100%;height:100%;min-height:0;overflow:hidden}
.crm-app{display:flex;flex:1 1 0%;width:100%;height:100%;min-height:0;overflow:hidden;background:#fff;color:#0f172a}
.crm-list{width:340px;flex:0 0 340px;height:100%;border-right:1px solid #e2e8f0;display:flex;flex-direction:column;min-height:0;overflow:hidden;background:#fff}
.crm-pagination{flex:0 0 auto;background:#fff;border-top:1px solid #e2e8f0;position:relative;z-index:2;margin-bottom:6px;padding:10px 12px calc(12px + env(safe-area-inset-bottom,0px));min-height:42px;line-height:1.2}
.crm-pagination[hidden]{display:none}
.crm-pagination a,.crm-pagination span{white-space:nowrap}
.crm-page-disabled{color:#94a3b8;font-weight:400;cursor:default}
#crmConversationList{padding-bottom:72px;scroll-padding-bottom:72px;scroll-snap-type:y proximity}
.crm-code-wrap{display:block;position:relative;margin:4px 0;max-width:100%}
.crm-code-copy{position:absolute;top:6px;right:6px;z-index:2;padding:2px 8px;border-radius:6px;background:#1e293b;color:#e2e8f0;font-size:11px;font-weight:700;cursor:pointer;border:1px solid #334155;white-space:nowrap;min-width:52px;text-align:center}
.crm-code-collapsed{max-height:220px;overflow:hidden}
.crm-code-toggle{position:sticky;bottom:8px;z-index:2;display:inline-block;margin-top:4px;padding:3px 10px;border-radius:999px;background:#fff;border:1px solid #99f6e4;box-shadow:0 2px 8px rgba(15,23,42,.12);font-size:11.5px;font-weight:700;color:#0f766e;cursor:pointer}
#crmSend:disabled{background:#e2e8f0;color:#334155;cursor:not-allowed}
#crmSend:disabled:hover{background:#e2e8f0}
.crm-media-img{display:block;max-width:260px;width:100%;border-radius:10px;margin-bottom:4px}.crm-media-sticker{display:block;width:120px;height:120px;object-fit:contain;margin-bottom:4px}.crm-media-video{display:block;max-width:300px;width:100%;border-radius:10px;margin-bottom:4px;background:#000}.crm-media-audio{display:block;width:260px;max-width:100%;margin-bottom:4px}.crm-media-card{display:block;background:rgba(255,255,255,.65);border:1px solid #e2e8f0;border-radius:10px;padding:8px 10px;margin-bottom:4px;font-size:12.5px}.crm-media-card a{color:#047857;font-weight:700}.crm-media-fallback{display:block;font-style:italic;color:#334155;font-size:12px}
.crm-unsupported{font-style:italic;color:#334155}
.crm-chat{flex:1 1 0%;min-width:0;height:100%;display:flex;flex-direction:column;min-height:0;overflow:hidden;background:#f8fafc}
.crm-details{width:300px;flex:0 0 300px;height:100%;border-left:1px solid #e2e8f0;overflow-y:auto;min-height:0;background:#fff;padding-bottom:72px;scroll-padding-bottom:72px}
.crm-details-empty{padding-bottom:0;scroll-padding-bottom:0}
.crm-scroll{overflow-y:auto;overflow-x:hidden;min-height:0;flex:1 1 0%}
.crm-row{display:flex;gap:10px;min-height:68px;scroll-snap-align:start;padding:10px 12px;border-bottom:1px solid #f1f5f9;text-decoration:none;color:inherit}
.crm-row:hover{background:#f8fafc}.crm-row.active{background:#ecfdf5;box-shadow:inset 3px 0 0 #059669}
.crm-av{width:40px;height:40px;border-radius:50%;flex:0 0 40px;display:flex;align-items:center;justify-content:center;color:#fff;font-size:13px;font-weight:700;object-fit:cover}
.crm-chip{display:inline-flex;align-items:center;gap:4px;padding:2px 8px;border-radius:999px;font-size:11px;font-weight:600;background:#eef2ff;color:#4338ca;border:1px solid #e0e7ff}
.crm-filter-group{display:flex;align-items:baseline;gap:6px}
.crm-filter-label{flex:0 0 58px;font-size:10.5px;font-weight:700;color:#334155;line-height:1.2;white-space:nowrap}
.crm-filter-row{display:flex;flex-wrap:wrap;gap:4px;align-items:center;flex:1;min-width:0}
.crm-filter{padding:3px 7px;border-radius:999px;font-size:11px;font-weight:600;color:#334155;text-decoration:none;border:1px solid #e2e8f0;white-space:nowrap}
.crm-filter.on{background:#0f172a;color:#fff;border-color:#0f172a}
.crm-status[hidden],.crm-priority[hidden],.crm-media-fallback[hidden]{display:none!important}
.crm-status{display:inline-flex;align-items:center;padding:2px 8px;border-radius:999px;font-size:10.5px;font-weight:700;border:1px solid transparent;white-space:nowrap}
.crm-status-open{background:#ecfdf5;color:#047857;border-color:#a7f3d0}
.crm-status-pending{background:#fffbeb;color:#b45309;border-color:#fde68a}
.crm-status-resolved{background:#f1f5f9;color:#334155;border-color:#cbd5e1}
.crm-priority{display:inline-flex;align-items:center;padding:2px 8px;border-radius:999px;font-size:10.5px;font-weight:700;border:1px solid transparent;white-space:nowrap}
.crm-priority-urgent{background:#fff1f2;color:#be123c;border-color:#fecdd3}
.crm-priority-high{background:#fff7ed;color:#c2410c;border-color:#fed7aa}
.crm-priority-normal{background:#f1f5f9;color:#334155;border-color:#e2e8f0}
.crm-priority-low{background:#f8fafc;color:#64748b;border-color:#e2e8f0}
.crm-row-wrap{display:flex;align-items:flex-start}
.crm-row-wrap .crm-row{flex:1;min-width:0}
.crm-row-check{flex:0 0 auto;padding:14px 0 0 10px;cursor:pointer}
.crm-bulkbar{flex:0 0 auto;background:#0f172a;color:#fff;padding:8px 10px;display:flex;flex-wrap:wrap;gap:6px;align-items:center;font-size:11.5px}
.crm-bulkbar[hidden]{display:none}
.crm-bulkbar select,.crm-bulkbar input{color:#0f172a;border-radius:7px;border:1px solid #334155;padding:3px 6px;font-size:11.5px;max-width:118px}
.crm-bulkbar button{background:#1e293b;color:#fff;border:1px solid #334155;border-radius:7px;padding:3px 8px;font-weight:700;cursor:pointer}
.crm-saved-panel{border-top:1px solid #e2e8f0;background:#fff;padding:10px 12px;max-height:min(300px,45dvh);overflow-y:auto}
.crm-saved-panel[hidden]{display:none}
.crm-saved-item{display:block;width:100%;text-align:left;border:1px solid #e2e8f0;border-radius:10px;padding:8px 10px;margin-bottom:6px;background:#fff;cursor:pointer}
.crm-saved-item:hover{background:#f8fafc}
.crm-bubble{max-width:min(72%,560px);padding:7px 10px 5px;border-radius:14px;font-size:13.5px;line-height:1.45;word-break:break-word}
.crm-mine{background:#d9fdd3;color:#111b21;border-bottom-right-radius:4px}
.crm-theirs{background:#fff;color:#111b21;border:1px solid #e2e8f0;border-bottom-left-radius:4px}
.crm-meta{float:right;margin:8px 0 0 10px;font-size:11px;color:#334155;white-space:nowrap}
.crm-ticks{color:#8696a0;font-weight:700;letter-spacing:-2px}
.crm-ticks-read{color:#53bdeb}
#crmReply{min-height:36px!important;height:36px;max-height:128px;overflow-y:hidden;padding:7px 12px;line-height:20px}
.crm-day{text-align:center;margin:14px 0 8px}.crm-day span{background:#fff;border:1px solid #cbd5e1;color:#334155;font-size:11px;font-weight:600;padding:3px 10px;border-radius:999px}
.crm-details details{border-top:1px solid #f1f5f9;padding:10px 0}
.crm-details summary{cursor:pointer;font-size:12px;font-weight:700;color:#1e293b;list-style:none;display:flex;align-items:center;justify-content:space-between;padding:4px 0}
.crm-details summary::-webkit-details-marker{display:none}
.crm-code{background:#0f172a;color:#e2e8f0;border-radius:10px;padding:9px 11px;margin:4px 0;overflow-x:auto;white-space:pre-wrap;word-break:break-word;font-size:12px;line-height:1.5}
.crm-inline-code{background:rgba(15,23,42,.08);border-radius:5px;padding:1px 5px;font-size:12px;word-break:break-word;overflow-wrap:anywhere}
.crm-table-wrap{display:block;max-width:100%;overflow-x:auto;margin:4px 0;-webkit-overflow-scrolling:touch}
.crm-table{border-collapse:collapse;font-size:12px;background:#fff;min-width:100%}
.crm-table th,.crm-table td{border:1px solid #cbd5e1;padding:4px 8px;text-align:left;word-break:break-word}
.crm-table th{background:#f1f5f9;font-weight:700}
.crm-chev{color:#334155;transition:transform .15s;font-size:11px}
.crm-details details:not([open]) .crm-chev{transform:rotate(-90deg)}
.crm-jump{position:absolute;right:16px;bottom:84px;z-index:5;padding:6px 12px;border-radius:999px;background:#0f172a;color:#fff;font-size:12px;font-weight:700;box-shadow:0 4px 14px rgba(15,23,42,.25);cursor:pointer}
@media(max-width:1100px){.crm-details{display:none}}
@media(max-width:767px){.crm-list,.crm-chat{width:100%;flex:1 1 auto;min-height:0;height:100%}.crm-hide-m{display:none!important}}
</style>
<div class="crm-app" aria-label="CRM Inbox">
  <!-- List -->
  <section class="crm-list <?= $crmSelected !== null ? 'crm-hide-m' : '' ?>" aria-label="Conversations">
    <div class="p-3 border-b border-slate-200 space-y-2.5 shrink-0">
      <div class="flex items-center justify-between gap-2">
        <div class="flex items-center gap-1.5 min-w-0">
          <h1 class="text-[15px] font-bold truncate">Conversations</h1>
          <?php if (empty($crmIsPrimaryOwner)): ?><span class="text-[10px] font-bold px-1.5 py-0.5 rounded bg-slate-100 text-slate-800 border border-slate-200 shrink-0"><?= e(CrmPermissions::roleLabel((string) ($crmRole ?? 'agent'))) ?></span><?php endif; ?>
        </div>
        <div class="flex items-center gap-1.5 shrink-0">
          <?php if (!empty($crmCanViewTeam)): ?><a href="<?= e(base_url('index.php?page=crm-team')) ?>" class="text-[11px] font-bold px-2 py-0.5 rounded-full border border-slate-300 text-slate-800 hover:bg-slate-50" title="Manage CRM team">Team</a><?php endif; ?>
          <span id="crmUnreadBadge" class="text-[11px] font-bold px-2 py-0.5 rounded-full bg-emerald-600 text-white"><?= (int)$crmUnreadTotal ?> unread message<?= (int)$crmUnreadTotal === 1 ? '' : 's' ?></span>
        </div>
      </div>
      <?php if (count($crmWorkspaces ?? []) > 1): ?>
      <form method="post" action="<?= e(base_url('index.php?page=crm-team-switch')) ?>" class="flex items-center gap-1.5">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="redirect" value="crm">
        <label class="sr-only" for="crmWorkspaceSwitch">Switch CRM workspace</label>
        <select id="crmWorkspaceSwitch" name="tenant_user_id" onchange="this.form.submit()" class="w-full px-2.5 py-1.5 text-[11.5px] font-semibold border border-slate-300 rounded-lg bg-white text-slate-800">
          <?php foreach ($crmWorkspaces as $ws): ?>
            <option value="<?= (int) $ws['tenant_user_id'] ?>" <?= (int) $ws['tenant_user_id'] === (int) ($crmTenantUserId ?? $userId) ? 'selected' : '' ?>>
              <?= e((string) $ws['tenant_name']) ?> · <?= e(CrmPermissions::roleLabel((string) $ws['role'])) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </form>
      <?php endif; ?>
      <form method="get" action="<?= e(base_url('index.php')) ?>" id="crmSearchForm" data-filter="<?= e($crmFilter) ?>" data-status="<?= e($crmStatusFilter) ?>" data-assign="<?= e($crmAssignFilter) ?>" data-priority="<?= e($crmPriorityFilter ?? 'all') ?>" data-search-url="<?= e(base_url('index.php?page=crm-search')) ?>">
        <input type="hidden" name="page" value="crm">
        <input type="hidden" name="f" value="<?= e($crmFilter) ?>" <?= $crmFilter === 'all' ? 'disabled' : '' ?> data-crm-hidden="f">
        <input type="hidden" name="s" value="<?= e($crmStatusFilter) ?>" <?= $crmStatusFilter === 'all' ? 'disabled' : '' ?> data-crm-hidden="s">
        <input type="hidden" name="a" value="<?= e($crmAssignFilter) ?>" <?= $crmAssignFilter === 'all' ? 'disabled' : '' ?> data-crm-hidden="a">
        <input type="hidden" name="pr" value="<?= e($crmPriorityFilter ?? 'all') ?>" <?= ($crmPriorityFilter ?? 'all') === 'all' ? 'disabled' : '' ?> data-crm-hidden="pr">
        <label class="sr-only" for="crmSearch">Search conversations</label>
        <div class="relative">
          <input id="crmSearch" name="q" type="search" value="<?= e($crmSearch) ?>" placeholder="Search name, number, message or tag..." autocomplete="off"
            class="w-full px-3 py-2 pr-9 text-[13px] border border-slate-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-emerald-500/30 focus:border-emerald-600 placeholder:text-slate-800">
          <button type="button" id="crmSearchClear" aria-label="Clear search" class="absolute right-1.5 top-1/2 -translate-y-1/2 px-2 py-1 text-sm font-bold text-slate-800 cursor-pointer" <?= $crmSearch===''?'hidden':'' ?>>×</button>
        </div>
        <p id="crmSearchStatus" class="text-[11px] text-slate-800 mt-1" aria-live="polite" hidden>Searching…</p>
      </form>
      <div class="space-y-1.5">
        <div class="crm-filter-group">
          <span class="crm-filter-label">Read</span>
          <nav class="crm-filter-row" aria-label="Filter conversations">
            <?php foreach (['all'=>'All','unread'=>'Unread'] as $k=>$label): ?>
              <a class="crm-filter <?= $crmFilter===$k?'on':'' ?>" data-crm-filter="f" data-crm-filter-value="<?= e($k) ?>" href="<?= e(base_url($crmQs(['f'=>$k]))) ?>"><?= $label ?></a>
            <?php endforeach; ?>
          </nav>
        </div>
        <div class="crm-filter-group">
          <span class="crm-filter-label">Status</span>
          <nav class="crm-filter-row" aria-label="Filter by status">
            <?php foreach (['all'=>'All','open'=>'Open','pending'=>'Pending','resolved'=>'Resolved'] as $k=>$label): ?>
              <a class="crm-filter <?= $crmStatusFilter===$k?'on':'' ?>" data-crm-filter="s" data-crm-filter-value="<?= e($k) ?>" href="<?= e(base_url($crmQs(['s'=>$k]))) ?>"><?= $label ?></a>
            <?php endforeach; ?>
          </nav>
        </div>
        <?php if (!empty($crmCanViewAll)): ?>
        <div class="crm-filter-group">
          <span class="crm-filter-label">Assignment</span>
          <nav class="crm-filter-row" aria-label="Filter by assignment">
            <?php foreach (['all'=>'All','unassigned'=>'Unassigned','assigned'=>'Assigned to me'] as $k=>$label): ?>
              <a class="crm-filter <?= ($crmAssignFilter===$k || ($k==='assigned' && $crmAssignFilter==='all' && $crmFilter==='assigned'))?'on':'' ?>" data-crm-filter="a" data-crm-filter-value="<?= e($k) ?>" href="<?= e(base_url($crmQs(['a'=>$k, 'f'=>($crmFilter==='assigned'?'all':$crmFilter)]))) ?>"><?= $label ?></a>
            <?php endforeach; ?>
          </nav>
        </div>
        <?php else: ?>
        <div class="crm-filter-group">
          <span class="crm-filter-label">Assignment</span>
          <p class="text-[11px] font-semibold text-slate-800" aria-label="Filter by assignment">Showing conversations assigned to you</p>
        </div>
        <?php endif; ?>
        <div class="crm-filter-group">
          <span class="crm-filter-label">Priority</span>
          <nav class="crm-filter-row" aria-label="Filter by priority">
            <?php foreach (['all'=>'All','urgent'=>'Urgent','high'=>'High','normal'=>'Normal','low'=>'Low'] as $k=>$label): ?>
              <a class="crm-filter <?= ($crmPriorityFilter ?? 'all')===$k?'on':'' ?>" data-crm-filter="pr" data-crm-filter-value="<?= e($k) ?>" href="<?= e(base_url($crmQs(['pr'=>$k]))) ?>"><?= $label ?></a>
            <?php endforeach; ?>
          </nav>
        </div>
      </div>
    </div>
    <div id="crmBulkBar" class="crm-bulkbar" hidden data-bulk-url="<?= e(base_url('index.php?page=crm-bulk')) ?>" data-csrf="<?= e(csrf_token()) ?>" aria-label="Bulk actions">
      <strong id="crmBulkCount">0 selected</strong>
      <?php if (!empty($crmCanAssign)): ?>
      <label class="sr-only" for="crmBulkAssign">Assign selected to</label>
      <select id="crmBulkAssign"><option value="0">Unassigned</option>
        <?php foreach (($crmAssignableMembers ?? []) as $am): ?><option value="<?= (int)$am['user_id'] ?>"><?= e((string)$am['name']) ?></option><?php endforeach; ?>
      </select><button type="button" data-bulk-action="assign">Assign</button>
      <?php endif; ?>
      <label class="sr-only" for="crmBulkStatus">Set status for selected</label>
      <select id="crmBulkStatus"><?php foreach (CrmRepository::STATUSES as $stKey): ?><option value="<?= e($stKey) ?>"><?= e(CrmFormat::statusLabel($stKey)) ?></option><?php endforeach; ?></select>
      <button type="button" data-bulk-action="status">Set status</button>
      <label class="sr-only" for="crmBulkPriority">Set priority for selected</label>
      <select id="crmBulkPriority"><?php foreach (['urgent','high','normal','low'] as $prKey): ?><option value="<?= e($prKey) ?>"><?= e(CrmRepository::priorityLabel($prKey)) ?></option><?php endforeach; ?></select>
      <button type="button" data-bulk-action="priority">Set priority</button>
      <label class="sr-only" for="crmBulkTag">Tag selected</label>
      <input id="crmBulkTag" type="text" maxlength="60" placeholder="Tag name">
      <button type="button" data-bulk-action="tag">Add tag</button>
      <button type="button" id="crmBulkClear">Clear</button>
      <span id="crmBulkStatusMsg" role="status" aria-live="polite"></span>
    </div>
    <div id="crmSkeleton" class="p-3 space-y-2" aria-busy="true"><div class="wg-skeleton h-12 rounded-lg"></div><div class="wg-skeleton h-12 rounded-lg"></div><div class="wg-skeleton h-12 rounded-lg"></div></div>
    <div class="crm-scroll" id="crmConversationList">
      <?php if ($crmConversations === []): ?>
        <div class="p-8 text-center"><p class="text-sm font-semibold text-slate-800"><?= $crmSearch!=='' ? 'No conversations match your search' : (($crmFilter==='assigned' || $crmAssignFilter==='assigned') ? 'Nothing is assigned to you yet' : ($crmAssignFilter==='unassigned' ? 'No unassigned conversations' : ($crmStatusFilter!=='all' ? 'No ' . e(CrmFormat::statusLabel($crmStatusFilter)) . ' conversations' : ($crmFilter==='unread' ? 'No unread conversations' : 'No conversations yet')))) ?></p>
        <p class="text-xs text-slate-800 mt-1"><?= $crmSearch!=='' ? 'Try a different name or number.' : (($crmFilter==='assigned' || $crmAssignFilter==='assigned') ? 'Assign a conversation to yourself from its details panel and it will appear here.' : ($crmAssignFilter==='unassigned' ? 'Every conversation currently has an assignee.' : ($crmStatusFilter!=='all' ? 'Change a conversation status to see it here.' : ($crmFilter==='unread' ? 'You are all caught up. New customer messages will appear here.' : 'When a customer messages your WhatsApp number, the chat will appear here.')))) ?></p>
        <?php if (($crmFilter==='assigned' || $crmAssignFilter==='assigned') && $crmSearch===''): ?><a href="<?= e(base_url($crmQs(['f'=>'all','s'=>'all','a'=>'all','pr'=>'all']))) ?>" class="inline-block mt-3 px-3 py-1.5 text-xs font-bold text-white bg-emerald-700 rounded-full">View all conversations to assign</a>
        <?php elseif ($hasAnyFilter && $crmSearch===''): ?><a href="<?= e(base_url($crmQs(['f'=>'all','s'=>'all','a'=>'all','pr'=>'all']))) ?>" class="inline-block mt-3 px-3 py-1.5 text-xs font-bold text-white bg-emerald-700 rounded-full">Clear filters</a><?php endif; ?></div>
      <?php endif; ?>
      <?php foreach ($crmConversations as $row): $name=$crmName($row); $active=(int)$row['id']===$crmSelectedId; $rowIsContact=!empty($row['is_contact_only']); $rowStatus=CrmFormat::normalizeStatus($row['crm_status'] ?? 'open'); $rowPriority=CrmRepository::normalizePriority($row['crm_priority'] ?? 'normal') ?? 'normal'; ?>
        <div class="crm-row-wrap">
        <?php if (!$rowIsContact): ?><label class="crm-row-check"><span class="sr-only">Select conversation with <?= e($name) ?></span><input type="checkbox" class="crm-bulk-check" value="<?= (int)$row['id'] ?>" aria-label="Select conversation"></label><?php endif; ?>
        <a href="<?= e(base_url($crmQs($rowIsContact ? ['phone'=>(string)$row['phone']] : (['c'=>(int)$row['id']] + ($crmPage>1 ? ['p'=>$crmPage] : []))))) ?>" class="crm-row <?= $active?'active':'' ?>" <?= $active?'aria-current="true"':'' ?>>
          <?php if (!empty($row['profile_picture_url'])): ?>
            <img src="<?= e((string)$row['profile_picture_url']) ?>" alt="" loading="lazy" referrerpolicy="no-referrer" onerror="this.outerHTML='<span class=crm-av style=background:<?= e(CrmFormat::avatarColor((string)$row['phone'])) ?>><?= e($crmInitials($name)) ?></span>'" class="crm-av">
          <?php else: ?><span class="crm-av" style="background:<?= e(CrmFormat::avatarColor((string)$row['phone'])) ?>" aria-hidden="true"><?= e($crmInitials($name)) ?></span><?php endif; ?>
          <span class="flex-1 min-w-0">
            <span class="flex items-baseline justify-between gap-2">
              <span class="text-[13.5px] font-semibold truncate"><?= e($name) ?></span>
              <span class="text-[11px] <?= (int)$row['unread_count']>0?'text-emerald-700 font-bold':'text-slate-800' ?> shrink-0"><?= e(CrmFormat::relativeTime($row['last_message_at'] ?? null)) ?></span>
            </span>
            <span class="flex items-center justify-between gap-2 mt-0.5">
              <span class="text-xs text-slate-800 truncate"><?= e($rowIsContact ? 'Start chat' : CrmFormat::conversationPreview($row)) ?></span>
              <?php if ((int)$row['unread_count']>0): ?><span class="px-1.5 py-px text-[10px] font-bold rounded-full bg-emerald-600 text-white shrink-0"><?= (int)$row['unread_count'] ?></span><?php endif; ?>
            </span>
            <?php if (!$rowIsContact || !empty($row['tag_names']) || !empty($row['crm_assignee_user_id'])): ?>
              <span class="flex flex-wrap gap-1 mt-1.5">
                <?php if (!$rowIsContact): ?><span class="crm-status <?= e(CrmFormat::statusClass($rowStatus)) ?>" data-crm-row-status><?= e(CrmFormat::statusLabel($rowStatus)) ?></span><?php if ($rowPriority !== 'normal'): ?><span class="crm-priority crm-priority-<?= e($rowPriority) ?>" data-crm-row-priority><?= e(CrmRepository::priorityLabel($rowPriority)) ?></span><?php endif; ?><?php endif; ?>
                <?php foreach (array_slice(explode(', ', (string)$row['tag_names']),0,3) as $t): if($t!==''): ?><span class="crm-chip"><?= e($t) ?></span><?php endif; endforeach; ?>
                <?php if (!empty($row['crm_assignee_user_id'])): ?><span class="crm-chip" style="background:#f1f5f9;color:#334155;border-color:#e2e8f0"><?= e((int)$row['crm_assignee_user_id'] === (int)($actorUserId ?? $userId) ? 'Assigned to you' : ($crmMemberLabels[(int)$row['crm_assignee_user_id']] ?? 'Assigned')) ?></span><?php endif; ?>
              </span>
            <?php endif; ?>
          </span>
        </a>
        </div>
      <?php endforeach; ?>
    </div>
    <?php if ($crmTotalPages > 1): ?>
      <nav id="crmPagination" class="crm-pagination flex items-center justify-between text-xs font-semibold text-slate-800" aria-label="Conversation pages">
        <?php if ($crmPage>1): ?><a href="<?= e(base_url($crmQs(['p'=>$crmPage-1]))) ?>">← Previous</a><?php else: ?><span class="crm-page-disabled" aria-disabled="true">← Previous</span><?php endif; ?>
        <span>Page <?= (int)$crmPage ?> of <?= (int)$crmTotalPages ?></span>
        <?php if ($crmPage<$crmTotalPages): ?><a href="<?= e(base_url($crmQs(['p'=>$crmPage+1]))) ?>">Next →</a><?php else: ?><span class="crm-page-disabled" aria-disabled="true">Next →</span><?php endif; ?>
      </nav>
    <?php endif; ?>
  </section>

  <!-- Chat -->
  <section class="crm-chat relative <?= $crmSelected === null ? 'crm-hide-m' : '' ?>" aria-label="Chat">
    <?php if ($crmSelected === null): ?>
      <div class="flex-1 flex items-center justify-center p-10 text-center"><div>
        <?php if ($crmFilter==='assigned' && $crmConversations===[] && $crmSearch===''): ?>
        <p class="text-sm font-semibold text-slate-800">Nothing is assigned to you yet</p>
        <p class="text-xs text-slate-800 mt-1">Open any conversation and assign it to yourself from its details panel — it will appear here.</p>
        <a href="<?= e(base_url($crmQs(['f'=>'all']))) ?>" class="inline-block mt-3 px-3 py-1.5 text-xs font-bold text-white bg-emerald-700 rounded-full">View all conversations</a>
        <?php else: ?>
        <p class="text-sm font-semibold text-slate-800">Select a conversation</p>
        <p class="text-xs text-slate-800 mt-1">Choose a chat from the list to read and reply.</p>
        <?php endif; ?></div></div>
    <?php else: ?>
      <div class="px-4 py-2.5 bg-white border-b border-slate-200 flex items-center gap-3 shrink-0">
        <a href="<?= e(base_url($crmQs([]))) ?>" class="md:hidden text-xs font-bold text-slate-800" aria-label="Back to conversations">← Back</a>
        <?php if (!empty($crmSelected['profile_picture_url'])): ?><img src="<?= e((string)$crmSelected['profile_picture_url']) ?>" alt="" referrerpolicy="no-referrer" onerror="this.remove()" class="crm-av" style="width:36px;height:36px;flex-basis:36px">
        <?php else: ?><span class="crm-av" style="width:36px;height:36px;flex-basis:36px;background:<?= e(CrmFormat::avatarColor((string)$crmSelected['phone'])) ?>"><?= e($crmInitials($selName)) ?></span><?php endif; ?>
        <div class="min-w-0 flex-1">
          <h2 class="text-sm font-bold truncate"><?= e($selName) ?></h2>
          <p id="crmChatSubtitle" class="text-[11.5px] text-slate-800 truncate" data-phone-display="<?= e(CrmFormat::phoneDisplay((string)$crmSelected['phone'])) ?>" data-last-inbound="<?= !empty($crmSelected['last_inbound_at']) ? e(CrmFormat::relativeTime($crmSelected['last_inbound_at'])) : '' ?>"><?= e(CrmFormat::phoneDisplay((string)$crmSelected['phone'])) ?><?= !empty($crmSelected['bot_paused']) ? ' · Bot paused' : '' ?><?= !empty($crmSelected['last_inbound_at']) ? ' · Last inbound ' . e(CrmFormat::relativeTime($crmSelected['last_inbound_at'])) : '' ?></p>
        </div>
        <span id="crmHeaderStatusBadge" class="crm-status <?= e(CrmFormat::statusClass($selStatus)) ?> shrink-0" data-status="<?= e($selStatus) ?>" hidden><?= e(CrmFormat::statusLabel($selStatus)) ?></span>
        <form method="post" action="<?= e(base_url('index.php?page=crm-status')) ?>" class="flex items-center gap-1.5 shrink-0" data-crm-action="status" id="crmStatusForm">
          <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="conversation_id" value="<?= (int)$crmSelected['id'] ?>">
          <label class="sr-only" for="crmStatusSelect">Conversation status</label>
          <select id="crmStatusSelect" name="status" onchange="this.form.requestSubmit()" title="Conversation status" class="px-2 py-1 text-xs font-semibold border border-slate-300 rounded-lg bg-white text-slate-800" aria-label="Conversation status">
            <?php foreach (CrmRepository::STATUSES as $stKey): ?>
              <option value="<?= e($stKey) ?>" <?= $selStatus === $stKey ? 'selected' : '' ?>><?= e(CrmFormat::statusLabel($stKey)) ?></option>
            <?php endforeach; ?>
          </select>
          <button type="submit" class="sr-only">Update status</button>
        </form>
        <span id="crmHeaderPriorityBadge" class="crm-priority crm-priority-<?= e($selPriority) ?> shrink-0" data-priority="<?= e($selPriority) ?>" <?= $selPriority === 'normal' ? 'hidden' : '' ?>><?= e(CrmRepository::priorityLabel($selPriority)) ?></span>
        <form method="post" action="<?= e(base_url('index.php?page=crm-priority')) ?>" class="flex items-center gap-1.5 shrink-0" data-crm-action="priority" id="crmPriorityForm">
          <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="conversation_id" value="<?= (int)$crmSelected['id'] ?>">
          <label class="sr-only" for="crmPrioritySelect">Conversation priority</label>
          <select id="crmPrioritySelect" name="priority" onchange="this.form.requestSubmit()" title="Conversation priority" class="px-2 py-1 text-xs font-semibold border border-slate-300 rounded-lg bg-white text-slate-800" aria-label="Conversation priority">
            <?php foreach (['urgent','high','normal','low'] as $prKey): ?>
              <option value="<?= e($prKey) ?>" <?= $selPriority === $prKey ? 'selected' : '' ?>><?= e(CrmRepository::priorityLabel($prKey)) ?></option>
            <?php endforeach; ?>
          </select>
          <button type="submit" class="sr-only">Set priority</button>
        </form>
        <a href="<?= e(base_url('index.php?page=contacts')) ?>" class="text-xs font-semibold text-slate-800 hover:text-slate-900 shrink-0">Contact</a>
      </div>
      <div id="crmMessages" class="crm-scroll px-4 pt-5 pb-4" aria-live="polite" data-conversation-id="<?= (int)$crmSelectedId ?>" data-last-id="<?= $crmMessages ? (int)end($crmMessages)['id'] : 0 ?>" data-live-url="<?= e(base_url('index.php?page=crm-live')) ?>" data-first-unread="<?= (int)($crmFirstUnreadId ?? 0) ?>" style="visibility:hidden"><noscript><style>#crmMessages{visibility:visible!important}</style></noscript>
        <?php if ($crmMessages === []): ?><p class="text-xs text-slate-800 text-center py-8">No messages in this conversation yet.</p><?php endif; ?>
        <?php $lastDay=''; $lastSender=''; $crmRendered=0; foreach ($crmMessages as $msg):
          if (CrmFormat::isEmptyMessage($msg['body'] ?? null, $msg['message_type'] ?? null, $msg['media_url'] ?? null)) continue;
          $crmRendered++;
          $day = CrmFormat::dayLabel($msg['created_at'] ?? null);
          if ($day !== $lastDay) { echo '<div class="crm-day"><span>' . e($day) . '</span></div>'; $lastDay=$day; $lastSender=''; }
          if ((int)$msg['id'] === (int)($crmFirstUnreadId ?? 0)) {
              echo '<div class="crm-day crm-unread-divider"><span>Unread</span></div>';
          }
          $showLabel = (string)$msg['sender_type']==='bot' && $lastSender!=='bot';
          $lastSender = (string)$msg['sender_type'];
          $crmSecureMediaUrl = null;
          $crmMediaPath = trim((string)($msg['media_file_path'] ?? ''));
          $crmMediaExpired = !empty($msg['media_expires_at']) && strtotime((string)$msg['media_expires_at']) < time();
          if ($crmMediaPath !== '' && !$crmMediaExpired && is_file($crmMediaPath)) {
              try { $crmSecureMediaUrl = media_secure_url($crmMediaPath, (int)$userId); } catch (Throwable) { $crmSecureMediaUrl = null; }
          }
          echo CrmFormat::renderBubble($msg, $crmSecureMediaUrl, $showLabel); ?>
        <?php endforeach; ?>
        <?php if ($crmMessages !== [] && ($crmRendered ?? 0) === 0): ?>
          <div class="flex justify-start mb-1.5"><div class="crm-bubble crm-theirs"><span class="crm-unsupported">Unsupported message — this message type can't be displayed here.</span></div></div>
        <?php endif; ?>
      </div>
      <button type="button" id="crmJumpLatest" class="crm-jump" hidden>↓ Latest</button>

      <div id="crmSavedPanel" class="crm-saved-panel" hidden aria-label="Saved replies"
        data-list-url="<?= e(base_url('index.php?page=crm-saved-replies-list')) ?>"
        data-create-url="<?= e(base_url('index.php?page=crm-saved-replies-create')) ?>"
        data-update-url="<?= e(base_url('index.php?page=crm-saved-replies-update')) ?>"
        data-delete-url="<?= e(base_url('index.php?page=crm-saved-replies-delete')) ?>"
        data-csrf="<?= e(csrf_token()) ?>" data-can-manage="<?= !empty($crmCanManageSavedReplies) ? '1' : '0' ?>">
        <div class="flex items-center justify-between pb-2">
          <h3 class="text-xs font-bold text-slate-900">Saved replies</h3>
          <button type="button" id="crmSavedClose" class="text-xs font-semibold text-slate-800 cursor-pointer">Close</button>
        </div>
        <p id="crmSavedStatus" class="text-[11.5px] font-semibold pb-2" role="status" aria-live="polite" hidden></p>
        <div id="crmSavedList">
          <?php if (($crmSavedReplies ?? []) === []): ?>
            <p class="text-xs text-slate-800 pb-2">No saved replies yet.<?= !empty($crmCanManageSavedReplies) ? ' Add one below.' : ' Ask an owner or supervisor to add one.' ?></p>
          <?php endif; ?>
          <?php foreach (($crmSavedReplies ?? []) as $sr): ?>
            <div class="mb-1.5" data-saved-reply="<?= (int)$sr['id'] ?>">
              <button type="button" class="crm-saved-item" data-saved-insert="<?= e((string)$sr['body']) ?>">
                <span class="block text-[12.5px] font-bold text-slate-900"><?= e((string)$sr['title']) ?><?php if (!empty($sr['shortcut'])): ?> <span class="text-[11px] font-semibold text-slate-800">/<?= e((string)$sr['shortcut']) ?></span><?php endif; ?></span>
                <span class="block text-xs text-slate-800 truncate"><?= e((string)$sr['body']) ?></span>
              </button>
              <?php if (!empty($crmCanManageSavedReplies)): ?>
              <details class="px-1 pb-1">
                <summary class="text-[11px] font-semibold text-slate-800 cursor-pointer">Edit</summary>
                <form method="post" action="<?= e(base_url('index.php?page=crm-saved-replies-update')) ?>" data-crm-action="saved-reply-update" class="space-y-1.5 pt-1.5">
                  <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="reply_id" value="<?= (int)$sr['id'] ?>">
                  <input name="title" type="text" maxlength="120" required value="<?= e((string)$sr['title']) ?>" aria-label="Saved reply title" class="w-full px-2.5 py-1.5 text-xs border border-slate-300 rounded-lg">
                  <input name="shortcut" type="text" maxlength="40" value="<?= e((string)($sr['shortcut'] ?? '')) ?>" placeholder="Shortcut (optional), e.g. price" aria-label="Saved reply shortcut" class="w-full px-2.5 py-1.5 text-xs border border-slate-300 rounded-lg placeholder:text-slate-800">
                  <textarea name="body" rows="2" maxlength="4000" required aria-label="Saved reply message" class="w-full px-2.5 py-1.5 text-xs border border-slate-300 rounded-lg"><?= e((string)$sr['body']) ?></textarea>
                  <button type="submit" class="px-3 py-1.5 text-xs font-semibold border border-slate-300 rounded-lg hover:bg-slate-50 cursor-pointer">Save changes</button>
                </form>
                <form method="post" action="<?= e(base_url('index.php?page=crm-saved-replies-delete')) ?>" data-crm-action="saved-reply-delete" class="pt-1">
                  <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="reply_id" value="<?= (int)$sr['id'] ?>">
                  <button type="submit" class="text-xs font-semibold text-rose-600 cursor-pointer">Delete saved reply</button>
                </form>
              </details>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </div>
        <?php if (!empty($crmCanManageSavedReplies)): ?>
        <form method="post" action="<?= e(base_url('index.php?page=crm-saved-replies-create')) ?>" data-crm-action="saved-reply-create" class="space-y-1.5 pt-2 border-t border-slate-100">
          <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
          <p class="text-[11.5px] font-bold text-slate-900">New saved reply</p>
          <input name="title" type="text" maxlength="120" required placeholder="Title, e.g. Price list" aria-label="New saved reply title" class="w-full px-2.5 py-1.5 text-xs border border-slate-300 rounded-lg placeholder:text-slate-800">
          <input name="shortcut" type="text" maxlength="40" placeholder="Shortcut (optional), e.g. price" aria-label="New saved reply shortcut" class="w-full px-2.5 py-1.5 text-xs border border-slate-300 rounded-lg placeholder:text-slate-800">
          <textarea name="body" rows="2" maxlength="4000" required placeholder="Message text" aria-label="New saved reply message" class="w-full px-2.5 py-1.5 text-xs border border-slate-300 rounded-lg placeholder:text-slate-800"></textarea>
          <button type="submit" class="px-3 py-1.5 text-xs font-bold text-white bg-emerald-700 rounded-lg cursor-pointer">Add saved reply</button>
        </form>
        <?php endif; ?>
      </div>
      <form id="crmComposer" method="post" enctype="multipart/form-data" action="<?= e(base_url('index.php?page=crm-send')) ?>" class="bg-white border-t border-slate-200 px-3 pt-2.5 pb-4 shrink-0">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="conversation_id" value="<?= (int)$crmSelected['id'] ?>">
        <div class="flex items-end gap-2">
          <button type="button" id="crmSavedToggle" class="shrink-0 px-2 py-1.5 mb-5 text-[11px] font-bold border border-slate-300 rounded-full hover:bg-slate-50 text-slate-800 cursor-pointer" aria-expanded="false" aria-controls="crmSavedPanel" title="Saved replies">Saved</button>
          <label class="shrink-0 cursor-pointer p-2.5 mb-5 rounded-full hover:bg-slate-100 text-slate-800" title="Attach a file (15 MB max)" aria-label="Attach a file">
            <span class="sr-only">Attach a file</span>
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M21 12.5l-8.5 8.5a5.5 5.5 0 0 1-7.8-7.8L13 5a3.7 3.7 0 0 1 5.2 5.2l-8.2 8.2a1.85 1.85 0 0 1-2.6-2.6L14 9"/></svg>
            <input id="crmAttach" type="file" name="attachment" class="hidden" aria-label="Attach a file">
          </label>
          <div class="flex-1 min-w-0">
            <label class="sr-only" for="crmReply">Reply</label>
            <textarea id="crmReply" name="message" rows="1" placeholder="Write a reply..."
              class="block w-full px-3 py-1.5 text-[13.5px] leading-5 border border-slate-300 rounded-2xl focus:outline-none focus:ring-2 focus:ring-emerald-500/30 focus:border-emerald-600 resize-none overflow-y-auto placeholder:text-slate-800" style="height:36px;max-height:128px"></textarea>
            <p class="text-[11px] text-slate-800 mt-1"><span id="crmAttachName">15 MB max</span> · Enter to send · Shift+Enter for new line</p>
            <p id="crmComposerStatus" class="text-[11.5px] font-semibold mt-1" role="status" aria-live="polite" hidden></p>
          </div>
          <button type="submit" id="crmSend" disabled class="shrink-0 px-4 py-2 mb-5 text-[13px] font-bold text-white bg-emerald-700 hover:bg-emerald-800 rounded-full cursor-pointer">Send</button>
        </div>
      </form>
    <?php endif; ?>
  </section>

  <!-- Details -->
  <aside class="crm-details <?= $crmSelected === null ? 'crm-details-empty' : '' ?>" aria-label="Contact details">
    <?php if ($crmSelected === null): ?>
      <div class="h-full flex flex-col items-center justify-center p-6 text-center">
        <div class="w-11 h-11 rounded-full bg-slate-100 border border-slate-200 flex items-center justify-center text-slate-800 mb-3" aria-hidden="true">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
        </div>
        <p class="text-sm font-semibold text-slate-800">No conversation selected</p>
        <p class="text-xs text-slate-800 mt-1 max-w-[210px] leading-relaxed">Contact details, tags, notes, assignee, and activity will appear here when you open a chat.</p>
      </div>
    <?php else: ?>
      <div id="crmDetailsPanel" class="p-4" data-conversation-id="<?= (int)$crmSelected['id'] ?>" data-csrf="<?= e(csrf_token()) ?>" data-tag-remove-url="<?= e(base_url('index.php?page=crm-tag-remove')) ?>" data-note-delete-url="<?= e(base_url('index.php?page=crm-note-delete')) ?>">
        <h2 class="text-[13px] font-bold text-slate-900 pb-1">Contact details</h2>
        <p id="crmDetailsStatus" class="text-[11.5px] font-semibold pb-2" role="status" aria-live="polite" hidden></p>
        <dl class="grid grid-cols-2 gap-2 pb-3 text-[11.5px]">
          <div class="bg-slate-50 border border-slate-100 rounded-lg px-2.5 py-2"><dt class="text-slate-800 font-semibold">Messages shown</dt><dd id="crmStatShown" class="font-bold text-slate-900"><?= count($crmMessages) ?><?= (int)($crmActivity['total_messages'] ?? 0) > count($crmMessages) ? ' of ' . (int)$crmActivity['total_messages'] : '' ?></dd></div>
          <div class="bg-slate-50 border border-slate-100 rounded-lg px-2.5 py-2"><dt class="text-slate-800 font-semibold">Last reply</dt><dd id="crmStatLastReply" class="font-bold text-slate-900"><?= e(CrmFormat::activityTime($crmActivity['last_outbound_at'] ?? null) ?: '—') ?></dd></div>
        </dl>
        <div id="crmDetailChips" class="flex flex-wrap gap-1.5 pb-2">
          <?php if (($crmSelected['opt_in'] ?? null) === null): ?><span class="crm-chip" style="background:#f1f5f9;color:#334155;border-color:#e2e8f0">Not in contacts</span>
          <?php elseif ((int)$crmSelected['opt_in']===1): ?><span class="crm-chip" style="background:#ecfdf5;color:#047857;border-color:#a7f3d0">Opted in</span>
          <?php else: ?><span class="crm-chip" style="background:#fff1f2;color:#be123c;border-color:#fecdd3">Not opted in</span><?php endif; ?>
          <?php if (!empty($crmSelected['bot_paused'])): ?><span id="crmBotPausedChip" class="crm-chip" style="background:#fffbeb;color:#b45309;border-color:#fde68a">Bot paused</span><?php endif; ?>
          <?php foreach ($crmTags as $tag): ?><span class="crm-chip" data-crm-tag-chip="<?= (int)$tag['id'] ?>"><?= e((string)$tag['name']) ?>
            <form method="post" action="<?= e(base_url('index.php?page=crm-tag-remove')) ?>" class="inline" data-crm-action="tag-remove">
              <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="conversation_id" value="<?= (int)$crmSelected['id'] ?>"><input type="hidden" name="tag_id" value="<?= (int)$tag['id'] ?>">
              <button type="submit" aria-label="Remove tag <?= e((string)$tag['name']) ?>" class="cursor-pointer font-bold">×</button></form></span><?php endforeach; ?>
        </div>
        <details open>
          <summary aria-label="Assigned to"><span>Assigned to</span><span class="crm-chev" aria-hidden="true">▾</span></summary>
          <?php if (!empty($crmCanAssign)): ?>
          <form method="post" action="<?= e(base_url('index.php?page=crm-assign')) ?>" class="flex gap-2 mt-2" data-crm-action="assign">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="conversation_id" value="<?= (int)$crmSelected['id'] ?>">
            <select name="assignee" class="flex-1 px-2.5 py-1.5 text-xs border border-slate-300 rounded-lg bg-white placeholder:text-slate-800" aria-label="Assigned to">
              <option value="0" <?= empty($crmSelected['crm_assignee_user_id'])?'selected':'' ?>>Unassigned</option>
              <?php foreach (($crmAssignableMembers ?? [['user_id' => $userId, 'name' => 'Me', 'role' => 'owner']]) as $am):
                $amId = (int) $am['user_id'];
                $amLabel = $amId === (int) ($actorUserId ?? $userId) ? 'Me (' . (string) $am['name'] . ')' : ((string) $am['name'] . ' · ' . CrmPermissions::roleLabel((string) ($am['role'] ?? 'agent')));
              ?>
                <option value="<?= $amId ?>" <?= (int)($crmSelected['crm_assignee_user_id']??0)===$amId?'selected':'' ?>><?= e($amLabel) ?></option>
              <?php endforeach; ?>
            </select>
            <button type="submit" class="px-3 py-1.5 text-xs font-semibold border border-slate-300 rounded-lg hover:bg-slate-50 cursor-pointer placeholder:text-slate-800">Save</button>
          </form>
          <?php else: ?>
          <p class="text-xs font-semibold text-slate-800 mt-2" aria-label="Assigned to"><?= e(CrmFormat::historyAssigneeLabel(isset($crmSelected['crm_assignee_user_id']) ? (string) $crmSelected['crm_assignee_user_id'] : null, (int) ($actorUserId ?? $userId), $crmMemberLabels ?? [])) ?></p>
          <?php endif; ?>
        </details>
        <details id="crmTagsDetails" <?= $crmTags===[]?'':'open' ?>>
          <summary aria-label="Tags"><span>Tags</span><span class="crm-chev" aria-hidden="true">▾</span></summary>
          <p id="crmTagsEmpty" class="text-xs text-slate-800 mt-1.5" <?= $crmTags===[]?'':'hidden' ?>>No tags yet. Add one to segment this customer.</p>
          <form method="post" action="<?= e(base_url('index.php?page=crm-tag')) ?>" class="flex gap-2 mt-2" data-crm-action="tag">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="conversation_id" value="<?= (int)$crmSelected['id'] ?>">
            <label class="sr-only" for="crmTagName">New tag</label>
            <input id="crmTagName" name="tag" type="text" maxlength="60" placeholder="Add tag, e.g. Hot lead" class="flex-1 px-2.5 py-1.5 text-xs border border-slate-300 rounded-lg placeholder:text-slate-800">
            <button type="submit" class="px-3 py-1.5 text-xs font-semibold border border-slate-300 rounded-lg hover:bg-slate-50 cursor-pointer placeholder:text-slate-800">Add</button>
          </form>
        </details>
        <details open>
          <summary aria-label="Notes"><span>Notes</span><span class="crm-chev" aria-hidden="true">▾</span></summary>
          <ul id="crmNotesList" class="space-y-2 mt-2">
            <?php foreach ($crmNotes as $note): ?>
              <li class="text-xs bg-amber-50 border border-amber-100 rounded-lg px-2.5 py-2" data-note-id="<?= (int)$note['id'] ?>">
                <span class="whitespace-pre-wrap break-words text-slate-800"><?= e((string)$note['body']) ?></span>
                <span class="flex items-center justify-between mt-1 text-[10.5px] text-slate-800"><?= e(CrmFormat::relativeTime($note['created_at'] ?? null)) ?>
                  <form method="post" action="<?= e(base_url('index.php?page=crm-note-delete')) ?>" class="inline" data-crm-action="note-delete">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="conversation_id" value="<?= (int)$crmSelected['id'] ?>"><input type="hidden" name="note_id" value="<?= (int)$note['id'] ?>">
                    <button type="submit" class="text-rose-600 font-semibold cursor-pointer">Delete</button></form></span>
              </li>
            <?php endforeach; ?>
            <?php if ($crmNotes===[]): ?><li class="text-xs text-slate-800">No notes yet. Private notes stay in your workspace.</li><?php endif; ?>
          </ul>
          <form method="post" action="<?= e(base_url('index.php?page=crm-note')) ?>" class="space-y-2 mt-2" data-crm-action="note">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="conversation_id" value="<?= (int)$crmSelected['id'] ?>">
            <label class="sr-only" for="crmNoteBody">New note</label>
            <textarea id="crmNoteBody" name="body" rows="1" maxlength="2000" placeholder="Add a private note..." class="w-full px-2.5 py-1.5 text-xs border border-slate-300 rounded-lg placeholder:text-slate-800"></textarea>
            <button type="submit" class="px-3 py-1.5 text-xs font-semibold border border-slate-300 rounded-lg hover:bg-slate-50 cursor-pointer placeholder:text-slate-800">Save note</button>
          </form>
        </details>
        <section aria-label="Activity" class="border-t border-slate-100 pt-3 mt-1">
          <h3 class="text-xs font-bold text-slate-900 pb-2">Activity</h3>
          <dl class="space-y-1.5 text-[11.5px]">
            <div class="flex justify-between"><dt class="text-slate-800">Total messages</dt><dd id="crmActTotal" class="font-bold text-slate-900"><?= (int)($crmActivity['total_messages'] ?? count($crmMessages)) ?></dd></div>
            <div class="flex justify-between"><dt class="text-slate-800">Received</dt><dd id="crmActInbound" class="font-bold text-slate-900"><?= (int)($crmActivity['inbound_count'] ?? 0) ?></dd></div>
            <div class="flex justify-between"><dt class="text-slate-800">Sent</dt><dd id="crmActOutbound" class="font-bold text-slate-900"><?= (int)($crmActivity['outbound_count'] ?? 0) ?></dd></div>
            <div class="flex justify-between"><dt class="text-slate-800">First message</dt><dd id="crmActFirst" class="font-bold text-slate-900"><?= e(CrmFormat::activityTime($crmActivity['first_at'] ?? null) ?: '—') ?></dd></div>
            <div class="flex justify-between"><dt class="text-slate-800">Last inbound</dt><dd id="crmActLastInbound" class="font-bold text-slate-900"><?= e(CrmFormat::activityTime($crmActivity['last_inbound_at'] ?? ($crmSelected['last_inbound_at'] ?? null)) ?: '—') ?></dd></div>
            <div class="flex justify-between"><dt class="text-slate-800">Last reply</dt><dd id="crmActLastOutbound" class="font-bold text-slate-900"><?= e(CrmFormat::activityTime($crmActivity['last_outbound_at'] ?? null) ?: '—') ?></dd></div>
            <div class="flex justify-between"><dt class="text-slate-800">Tags / Notes</dt><dd id="crmActTagsNotes" class="font-bold text-slate-900"><?= count($crmTags) ?> / <?= count($crmNotes) ?></dd></div>
            <div class="flex justify-between"><dt class="text-slate-800">Opt-in</dt><dd class="font-bold text-slate-900"><?= ($crmSelected['opt_in'] ?? null) === null ? 'Not in contacts' : ((int)$crmSelected['opt_in'] === 1 ? 'Opted in' : 'Not opted in') ?></dd></div>
          </dl>
        </section>
        <details id="crmHistoryDetails" open>
          <summary aria-label="Status and assignment history"><span>History</span><span class="crm-chev" aria-hidden="true">▾</span></summary>
          <ul id="crmHistoryList" class="space-y-1.5 mt-2">
            <?php foreach ($crmHistory as $hist): ?>
              <li class="text-[11px] bg-slate-50 border border-slate-100 rounded-lg px-2.5 py-1.5" data-history-id="<?= (int)$hist['id'] ?>">
                <span class="block font-semibold text-slate-800"><?= e(CrmFormat::historySummary($hist, (int)($actorUserId ?? $userId), $crmMemberLabels ?? [])) ?></span>
                <span class="block text-[10.5px] text-slate-800"><?= e(CrmFormat::historyActorLabel($hist, (int)($actorUserId ?? $userId), $crmMemberLabels ?? [])) ?><?= !empty($hist['created_at']) ? ' · ' . e(CrmFormat::activityTime($hist['created_at'] ?? null) ?: CrmFormat::relativeTime($hist['created_at'] ?? null)) : '' ?></span>
              </li>
            <?php endforeach; ?>
            <?php if ($crmHistory === []): ?><li class="text-xs text-slate-800">No status or assignment changes yet.</li><?php endif; ?>
          </ul>
        </details>
      </div>
    <?php endif; ?>
  </aside>
</div>
<script>
(() => {
  document.getElementById('crmSkeleton')?.remove();
  const badge=document.getElementById('crmUnreadBadge');
  const sForm=document.getElementById('crmSearchForm'), sInput=document.getElementById('crmSearch'),
        sClear=document.getElementById('crmSearchClear'), sStatus=document.getElementById('crmSearchStatus'),
        sList=document.getElementById('crmConversationList'), sPager=document.getElementById('crmPagination');
  const el=(tag,cls,text)=>{const n=document.createElement(tag);if(cls)n.className=cls;if(text!==undefined)n.textContent=text;return n;};
  const withQuery=(base,params)=>{const qs=Object.entries(params).map(([k,v])=>encodeURIComponent(k)+'='+encodeURIComponent(String(v))).join('&');return qs?base+(base.includes('?')?'&':'?')+qs:base;};
  let currentConvId=0;
  const statusLabels={open:'Open',pending:'Pending',resolved:'Resolved'};
  const priorityLabels={urgent:'Urgent',high:'High',normal:'Normal',low:'Low'};
  const selectedIds=new Set();
  const renderRows=rows=>{
    if(!sList)return;
    const scrollTop=sList.scrollTop;
    sList.replaceChildren();
    if(!rows.length){
      const q=sInput?sInput.value.trim():'';
      const f=sForm?(sForm.dataset.filter||'all'):'all';
      const s=sForm?(sForm.dataset.status||'all'):'all';
      const a=sForm?(sForm.dataset.assign||'all'):'all';
      const pr=sForm?(sForm.dataset.priority||'all'):'all';
      const wrap=el('div','p-8 text-center');
      const title=q?'No conversations match your search':((f==='assigned'||a==='assigned')?'Nothing is assigned to you yet':(a==='unassigned'?'No unassigned conversations':(s!=='all'?'No '+(statusLabels[s]||s)+' conversations':(pr!=='all'?'No '+(priorityLabels[pr]||pr)+' priority conversations':(f==='unread'?'No unread conversations':'No conversations yet')))));
      const sub=q?'Try a different name, number, message or tag.':((f==='assigned'||a==='assigned')?'Assign a conversation to yourself from its details panel and it will appear here.':(a==='unassigned'?'Every conversation currently has an assignee.':(s!=='all'?'Change a conversation status to see it here.':(f==='unread'?'You are all caught up. New customer messages will appear here.':'When a customer messages your WhatsApp number, the chat will appear here.'))));
      wrap.append(el('p','text-sm font-semibold text-slate-800',title),el('p','text-xs text-slate-800 mt-1',sub));
      sList.append(wrap);
    }
    for(const r of rows){
      const wrapRow=el('div','crm-row-wrap');
      if(!r.is_contact_only&&r.id){
        const lab=el('label','crm-row-check');
        const chk=document.createElement('input');chk.type='checkbox';chk.className='crm-bulk-check';chk.value=String(r.id);
        chk.checked=selectedIds.has(Number(r.id));chk.setAttribute('aria-label','Select conversation');
        lab.append(chk);wrapRow.append(lab);
      }
      const a=el('a','crm-row'+(r.id&&r.id===currentConvId?' active':'')); a.href=r.href;
      if(r.dp){const img=el('img','crm-av');img.src=r.dp;img.alt='';img.loading='lazy';img.referrerPolicy='no-referrer';
        img.onerror=()=>{const sp=el('span','crm-av',r.initials);sp.style.background=r.color;img.replaceWith(sp);};a.append(img);}
      else{const sp=el('span','crm-av',r.initials);sp.style.background=r.color;sp.setAttribute('aria-hidden','true');a.append(sp);}
      const main=el('span','flex-1 min-w-0');
      const top=el('span','flex items-baseline justify-between gap-2');
      top.append(el('span','text-[13.5px] font-semibold truncate',r.name),
                 el('span','text-[11px] shrink-0 '+(r.unread>0?'text-emerald-700 font-bold':'text-slate-800'),r.time));
      const mid=el('span','flex items-center justify-between gap-2 mt-0.5');
      mid.append(el('span','text-xs text-slate-800 truncate',r.preview));
      if(r.unread>0)mid.append(el('span','px-1.5 py-px text-[10px] font-bold rounded-full bg-emerald-600 text-white shrink-0',String(r.unread)));
      main.append(top,mid);
      const cw=el('span','flex flex-wrap gap-1 mt-1.5');
      if(!r.is_contact_only){
        const rs=statusLabels[r.crm_status]?r.crm_status:'open';
        const stBadge=el('span','crm-status crm-status-'+rs,r.crm_status_label||statusLabels[rs]||'Open');
        stBadge.dataset.crmRowStatus='';
        cw.append(stBadge);
        const rp=priorityLabels[r.crm_priority||r.priority]?(r.crm_priority||r.priority):'normal';
        if(rp!=='normal'){
          const prBadge=el('span','crm-priority crm-priority-'+rp,r.crm_priority_label||priorityLabels[rp]);
          prBadge.dataset.crmRowPriority='';cw.append(prBadge);
        }
      }
      for(const t of (r.tags||[]).slice(0,3))cw.append(el('span','crm-chip',t));
      if(r.assigned)cw.append(el('span','crm-chip',r.assignee_label||'Assigned'));
      if(cw.childNodes.length)main.append(cw);
      a.append(main); wrapRow.append(a); sList.append(wrapRow);
    }
    sList.scrollTop=scrollTop;
  };
  const renderHistory=rows=>{
    const list=document.getElementById('crmHistoryList');
    if(!list||!Array.isArray(rows))return;
    list.replaceChildren();
    if(!rows.length){
      list.append(el('li','text-xs text-slate-800','No status or assignment changes yet.'));
      return;
    }
    for(const h of rows){
      const li=el('li','text-[11px] bg-slate-50 border border-slate-100 rounded-lg px-2.5 py-1.5');
      li.dataset.historyId=String(h.id||'');
      li.append(el('span','block font-semibold text-slate-800',h.summary||'Updated'),
                el('span','block text-[10.5px] text-slate-800',(h.actor||'')+(h.time?' · '+h.time:'')));
      list.append(li);
    }
  };
  const applyStatusUi=(status,label)=>{
    const norm=statusLabels[status]?status:'open';
    const badgeEl=document.getElementById('crmHeaderStatusBadge');
    if(badgeEl){
      badgeEl.className='crm-status crm-status-'+norm+' shrink-0';
      badgeEl.dataset.status=norm;
      badgeEl.textContent=label||statusLabels[norm]||'Open';
    }
    const sel=document.getElementById('crmStatusSelect');
    if(sel&&sel.value!==norm)sel.value=norm;
  };
  const applyPriorityUi=(priority,label)=>{
    const norm=priorityLabels[priority]?priority:'normal';
    const badgeEl=document.getElementById('crmHeaderPriorityBadge');
    if(badgeEl){
      badgeEl.className='crm-priority crm-priority-'+norm+' shrink-0';
      badgeEl.dataset.priority=norm;
      badgeEl.textContent=label||priorityLabels[norm];
      badgeEl.hidden=norm==='normal';
    }
    const sel=document.getElementById('crmPrioritySelect');
    if(sel&&sel.value!==norm)sel.value=norm;
  };
  const syncFilterHidden=(key,val)=>{
    if(!sForm)return;
    const input=sForm.querySelector('[data-crm-hidden="'+key+'"]');
    if(!input)return;
    if(val&&val!=='all'){input.value=val;input.disabled=false;}
    else{input.value='all';input.disabled=true;}
  };
  const syncFilterPills=()=>{
    if(!sForm)return;
    const f=sForm.dataset.filter||'all', s=sForm.dataset.status||'all', a=sForm.dataset.assign||'all', pr=sForm.dataset.priority||'all';
    document.querySelectorAll('[data-crm-filter]').forEach(elPill=>{
      const k=elPill.dataset.crmFilter, v=elPill.dataset.crmFilterValue;
      const on=(k==='f'&&f===v)||(k==='s'&&s===v)||(k==='pr'&&pr===v)||(k==='a'&&(a===v||(v==='assigned'&&a==='all'&&f==='assigned')));
      elPill.classList.toggle('on',on);
    });
  };

  let isCrmActive=true, searchTimer=null, searchCtrl=null, liveCtrl=null, openChatCtrl=null;
  let seq=0;
  // Realtime search & filter refresh: debounced, latest request wins,
  // all filters preserved. No-JS fallback is the GET form + <a> pills.
  const run=async(pushUrl=false)=>{
    if(!isCrmActive||!sForm||!sList)return;
    const q=sInput?sInput.value.trim():'', mySeq=++seq;
    const f=sForm.dataset.filter||'all', s=sForm.dataset.status||'all', a=sForm.dataset.assign||'all', pr=sForm.dataset.priority||'all';
    // Search/filter change: bulk selection must not keep hidden rows.
    selectedIds.clear();
    const bulkBar=document.getElementById('crmBulkBar'); if(bulkBar)bulkBar.hidden=true;
    if(searchCtrl)searchCtrl.abort(); searchCtrl=new AbortController();
    if(sClear)sClear.hidden=q==='';
    if(sStatus){sStatus.hidden=false;sStatus.textContent=pushUrl?'Filtering…':'Searching…';}
    if(sPager)sPager.hidden=true;
    try{
      const url=withQuery(sForm.dataset.searchUrl,{q,f,s,a,pr});
      const res=await fetch(url,{headers:{'Accept':'application/json'},signal:searchCtrl.signal});
      if(!isCrmActive||mySeq!==seq)return;
      if(!res.ok)throw new Error('search failed');
      const d=await res.json();
      if(!isCrmActive||mySeq!==seq||!d||!d.ok)return;
      renderRows(d.rows||[]);
      // Pager links are server-rendered for the unfiltered list; only
      // show them again when search/filters are fully cleared.
      if(sPager)sPager.hidden=!(q===''&&f==='all'&&s==='all'&&a==='all'&&pr==='all');
      if(sStatus)sStatus.textContent=d.total+' result'+(d.total===1?'':'s');
      const u=new URL(location.href);
      if(q)u.searchParams.set('q',q);else u.searchParams.delete('q');
      if(f!=='all')u.searchParams.set('f',f);else u.searchParams.delete('f');
      if(s!=='all')u.searchParams.set('s',s);else u.searchParams.delete('s');
      if(a!=='all')u.searchParams.set('a',a);else u.searchParams.delete('a');
      if(pr!=='all')u.searchParams.set('pr',pr);else u.searchParams.delete('pr');
      u.searchParams.delete('p');
      if(pushUrl)history.pushState(null,'',u);else history.replaceState(null,'',u);
    }catch(err){
      if(!isCrmActive||mySeq!==seq||err.name==='AbortError')return;
      if(sStatus)sStatus.textContent='Search failed. Press Enter to retry.';
    }
  };
  if(sForm&&sInput&&sList){
    sInput.addEventListener('input',()=>{clearTimeout(searchTimer);searchTimer=setTimeout(run,250);});
    sInput.addEventListener('keydown',e=>{
      if(e.key==='Escape'){e.preventDefault();sInput.value='';clearTimeout(searchTimer);run(false);}
    });
    if(sClear)sClear.addEventListener('click',()=>{sInput.value='';sInput.focus();clearTimeout(searchTimer);run(false);});
  }
  const onCrmFilterClick=e=>{
    const pill=e.target.closest('[data-crm-filter]');
    if(!pill||!sForm||e.metaKey||e.ctrlKey||e.shiftKey)return;
    e.preventDefault();
    const k=pill.dataset.crmFilter, v=pill.dataset.crmFilterValue||'all';
    if(k==='f'){sForm.dataset.filter=v;syncFilterHidden('f',v);}
    else if(k==='s'){sForm.dataset.status=v;syncFilterHidden('s',v);}
    else if(k==='pr'){sForm.dataset.priority=v;syncFilterHidden('pr',v);}
    else if(k==='a'){
      sForm.dataset.assign=v;syncFilterHidden('a',v);
      if(sForm.dataset.filter==='assigned'){sForm.dataset.filter='all';syncFilterHidden('f','all');}
    }
    syncFilterPills();
    clearTimeout(searchTimer);
    run(true);
  };
  document.addEventListener('click',onCrmFilterClick);

  // Chat pane bindings (rebound after AJAX open swaps the pane).
  let liveTimer=null, liveDelay=5000, lastMsgId=0, lastDay='', composerSending=false;
  const statusTimers=new WeakMap();
  const showStatus=(node,msg,isErr=false)=>{
    if(!node)return;
    clearTimeout(statusTimers.get(node));
    node.textContent=msg;
    node.className='text-[11.5px] font-semibold '+(node.id==='crmComposerStatus'?'mt-1 ':'pb-2 ')+(isErr?'text-rose-700':'text-emerald-700');
    node.hidden=!msg;
    if(msg&&!isErr)statusTimers.set(node,setTimeout(()=>{node.hidden=true;},3000));
  };
  const ajaxHeaders={'X-Requested-With':'XMLHttpRequest','Accept':'application/json'};
  const postAjax=async(url,body)=>{
    const res=await fetch(url,{method:'POST',headers:ajaxHeaders,body,credentials:'same-origin'});
    let d=null;
    try{d=await res.json();}catch(_){d=null;}
    if(!res.ok||!d||!d.ok){
      const err=(d&&d.error)?String(d.error):(res.status===401||res.status===419?'Session expired. Refresh the page and try again.':'Request failed. Please try again.');
      throw new Error(err);
    }
    return d;
  };
  const appendMessages=(box,messages,forceBottom=false)=>{
    if(!box||!messages||!messages.length)return false;
    const near=forceBottom||box.scrollHeight-box.scrollTop-box.clientHeight<160;
    let appended=false;
    for(const m of messages){
      if(m.id<=lastMsgId||box.querySelector('[data-msg-id="'+m.id+'"]'))continue;
      if(!appended){
        box.querySelectorAll('p').forEach(p=>{if(p.textContent==='No messages in this conversation yet.')p.remove();});
      }
      if(m.day&&m.day!==lastDay){
        const day=el('div','crm-day');day.append(el('span','',m.day));box.append(day);lastDay=m.day;
      }
      const tpl=document.createElement('template');tpl.innerHTML=m.html.trim();
      const prev=box.querySelector('[data-msg-id]:last-of-type');
      if(prev&&prev.dataset.sender==='bot'&&tpl.content.firstElementChild?.dataset.sender==='bot'){
        tpl.content.querySelector('.crm-sender-label')?.remove();
      }
      box.append(tpl.content);lastMsgId=Math.max(lastMsgId,m.id);appended=true;
    }
    if(appended){
      const jump=document.getElementById('crmJumpLatest');
      if(near){box.scrollTop=box.scrollHeight;if(jump)jump.hidden=true;}
      else if(jump){jump.hidden=false;jump.textContent='↓ New messages';}
    }
    return appended;
  };
  const updateTagsNotesCount=()=>{
    const node=document.getElementById('crmActTagsNotes');
    if(!node)return;
    const tags=document.querySelectorAll('#crmDetailChips [data-crm-tag-chip]').length;
    const notes=document.querySelectorAll('#crmNotesList [data-note-id]').length;
    node.textContent=tags+' / '+notes;
  };
  const buildHidden=(name,value)=>{const i=document.createElement('input');i.type='hidden';i.name=name;i.value=String(value);return i;};
  const renderTags=tags=>{
    const chips=document.getElementById('crmDetailChips'), panel=document.getElementById('crmDetailsPanel');
    if(!chips||!panel)return;
    chips.querySelectorAll('[data-crm-tag-chip]').forEach(n=>n.remove());
    const csrf=panel.dataset.csrf||'', convId=panel.dataset.conversationId||'', action=panel.dataset.tagRemoveUrl||'';
    for(const t of (tags||[])){
      const chip=el('span','crm-chip',t.name+' ');
      chip.dataset.crmTagChip=String(t.id);
      const f=el('form','inline');f.method='post';f.action=action;f.dataset.crmAction='tag-remove';
      f.append(buildHidden('csrf_token',csrf),buildHidden('conversation_id',convId),buildHidden('tag_id',t.id));
      const b=el('button','cursor-pointer font-bold','×');b.type='submit';b.setAttribute('aria-label','Remove tag '+t.name);
      f.append(b);chip.append(f);chips.append(chip);
    }
    const empty=document.getElementById('crmTagsEmpty');
    if(empty)empty.hidden=Boolean(tags&&tags.length);
    updateTagsNotesCount();
  };
  const renderNotes=notes=>{
    const list=document.getElementById('crmNotesList'), panel=document.getElementById('crmDetailsPanel');
    if(!list||!panel)return;
    list.replaceChildren();
    if(!notes||!notes.length){
      list.append(el('li','text-xs text-slate-800','No notes yet. Private notes stay in your workspace.'));
      updateTagsNotesCount();return;
    }
    const csrf=panel.dataset.csrf||'', convId=panel.dataset.conversationId||'', action=panel.dataset.noteDeleteUrl||'';
    for(const n of notes){
      const li=el('li','text-xs bg-amber-50 border border-amber-100 rounded-lg px-2.5 py-2');
      li.dataset.noteId=String(n.id);
      const body=el('span','whitespace-pre-wrap break-words text-slate-800',n.body);
      const meta=el('span','flex items-center justify-between mt-1 text-[10.5px] text-slate-800',n.time||'');
      const f=el('form','inline');f.method='post';f.action=action;f.dataset.crmAction='note-delete';
      f.append(buildHidden('csrf_token',csrf),buildHidden('conversation_id',convId),buildHidden('note_id',n.id));
      const b=el('button','text-rose-600 font-semibold cursor-pointer','Delete');b.type='submit';
      f.append(b);meta.append(f);li.append(body,meta);list.append(li);
    }
    updateTagsNotesCount();
  };
  const markBotPaused=()=>{
    const chips=document.getElementById('crmDetailChips');
    if(chips&&!document.getElementById('crmBotPausedChip')){
      const c=el('span','crm-chip','Bot paused');c.id='crmBotPausedChip';
      c.style.cssText='background:#fffbeb;color:#b45309;border-color:#fde68a';
      chips.append(c);
    }
    const sub=document.getElementById('crmChatSubtitle');
    if(sub){
      const parts=[sub.dataset.phoneDisplay||'','Bot paused'];
      if(sub.dataset.lastInbound)parts.push('Last inbound '+sub.dataset.lastInbound);
      sub.textContent=parts.filter(Boolean).join(' · ');
    }
  };
  const updateActivity=act=>{
    if(!act)return;
    const set=(id,v)=>{const n=document.getElementById(id);if(n&&v!==undefined)n.textContent=String(v);};
    const shownCount=document.querySelectorAll('#crmMessages [data-msg-id]').length;
    set('crmStatShown',act.total_messages>shownCount?shownCount+' of '+act.total_messages:shownCount);
    set('crmStatLastReply',act.last_outbound_at||'—');
    set('crmActTotal',act.total_messages);
    set('crmActInbound',act.inbound_count);
    set('crmActOutbound',act.outbound_count);
    set('crmActFirst',act.first_at);
    set('crmActLastInbound',act.last_inbound_at);
    set('crmActLastOutbound',act.last_outbound_at);
  };
  const triggerLivePoll=()=>{if(!isCrmActive)return;clearTimeout(liveTimer);liveTimer=setTimeout(livePoll,50);};
  const syncComposerSend=()=>{
    const ta=document.getElementById('crmReply'), send=document.getElementById('crmSend'), att=document.getElementById('crmAttach');
    if(send)send.disabled=composerSending||(!(ta&&ta.value.trim())&&!(att&&att.files&&att.files[0]));
  };
  const bindChat=()=>{
    const box=document.getElementById('crmMessages'), jump=document.getElementById('crmJumpLatest');
    currentConvId=box?Number(box.dataset.conversationId||0):0;
    lastMsgId=box?Number(box.dataset.lastId||0):0;
    const days=box?box.querySelectorAll('.crm-day span'):[];
    lastDay=days.length?days[days.length-1].textContent:'';
    if(box){
      try{
        const firstUnread=box.querySelector('.crm-unread-divider');
        if(firstUnread)box.scrollTop=Math.max(0,firstUnread.offsetTop-12);
        else box.scrollTop=box.scrollHeight;
      }finally{ box.style.visibility='visible'; }
      const near=()=>box.scrollHeight-box.scrollTop-box.clientHeight<160;
      box.addEventListener('scroll',()=>{if(jump)jump.hidden=near();});
      if(jump)jump.onclick=()=>box.scrollTo({top:box.scrollHeight,behavior:'smooth'});
    }
    const ta=document.getElementById('crmReply'), form=document.getElementById('crmComposer'), send=document.getElementById('crmSend');
    const att=document.getElementById('crmAttach'), name=document.getElementById('crmAttachName');
    const syncSend=syncComposerSend;
    if(ta&&form){
      ta.addEventListener('keydown',e=>{if(e.key==='Enter'&&!e.shiftKey){e.preventDefault();syncSend();if(!composerSending&&send&&!send.disabled)form.requestSubmit();}});
      const grow=()=>{ta.style.height='36px';const h=Math.min(Math.max(ta.scrollHeight,36),128);ta.style.height=h+'px';ta.style.overflowY=ta.scrollHeight>128?'auto':'hidden';};ta.addEventListener('input',()=>{grow();syncSend();});grow();
    }
    if(att&&name)att.addEventListener('change',()=>{name.textContent=att.files&&att.files[0]?att.files[0].name+' · 15 MB max':'15 MB max';syncSend();});
    syncSend();
  };

  // Realtime live updates: bounded polling (SSE would pin a PHP/Apache
  // worker per inbox), backoff on error, paused when tab hidden.
  // Composer draft/attachment and list scroll/search are preserved.
  const livePoll=async()=>{
    if(!isCrmActive)return;
    const box=document.getElementById('crmMessages');
    const liveUrl=box?box.dataset.liveUrl:'<?= e(base_url('index.php?page=crm-live')) ?>';
    if(liveCtrl){try{liveCtrl.abort();}catch(_){}}
    liveCtrl=new AbortController();
    try{
      const q=sInput?sInput.value.trim():'';
      const f=sForm?(sForm.dataset.filter||'all'):'all';
      const s=sForm?(sForm.dataset.status||'all'):'all';
      const a=sForm?(sForm.dataset.assign||'all'):'all';
      const pr=sForm?(sForm.dataset.priority||'all'):'all';
      const listPage=Math.max(1,parseInt(new URLSearchParams(location.search).get('p')||'1',10)||1);
      const url=withQuery(liveUrl,{q,f,s,a,pr,p:listPage,c:currentConvId,after:lastMsgId});
      const res=await fetch(url,{headers:{'Accept':'application/json'},signal:liveCtrl.signal});
      if(!isCrmActive)return;
      if(!res.ok)throw new Error('live failed');
      const d=await res.json();
      if(!isCrmActive)return;
      if(!d||!d.ok)throw new Error('live failed');
      liveDelay=5000;
      if(badge)badge.textContent=d.unread_total+' unread message'+(d.unread_total===1?'':'s');
      if(document.activeElement!==sInput||q)renderRows(d.rows||[]);
      if(box&&d.messages&&d.messages.length){
        appendMessages(box,d.messages,false);
      }
      if(box&&d.statuses)for(const st of d.statuses){
        const row=box.querySelector('[data-msg-id="'+st.id+'"] .crm-ticks');
        if(row&&st.ticks){row.textContent=st.ticks;row.title=st.status;row.classList.toggle('crm-ticks-read',st.status==='read'||st.status==='seen');}
      }
      if(box&&d.crm_status)applyStatusUi(d.crm_status,d.crm_status_label);
      if(box&&d.crm_priority)applyPriorityUi(d.crm_priority,d.crm_priority_label);
      if(box&&Array.isArray(d.history))renderHistory(d.history);
    }catch(e){
      if(!isCrmActive||(e&&e.name==='AbortError'))return;
      liveDelay=Math.min(liveDelay*2,30000);
    }
    if(isCrmActive)liveTimer=setTimeout(livePoll,document.hidden?15000:liveDelay);
  };

  // AJAX submit for crm-send, crm-tag, crm-tag-remove, crm-note,
  // crm-note-delete, crm-assign. Non-JS POST+redirect stays intact.
  const onCrmSubmit=async e=>{
    const form=e.target;
    if(!(form instanceof HTMLFormElement))return;
    if(form.id==='crmComposer'){
      e.preventDefault();
      if(composerSending)return;
      const ta=document.getElementById('crmReply'), att=document.getElementById('crmAttach'),
            name=document.getElementById('crmAttachName'), send=document.getElementById('crmSend'),
            st=document.getElementById('crmComposerStatus');
      const submittedText=ta?ta.value:'', submittedFile=(att&&att.files&&att.files[0])||null;
      if(!submittedText.trim()&&!submittedFile){showStatus(st,'Write a message or attach a file.',true);return;}
      const fd=new FormData(form);
      fd.set('after_id',String(lastMsgId));
      composerSending=true;
      form.setAttribute('aria-busy','true');
      if(send){send.disabled=true;send.textContent='Sending…';}
      showStatus(st,'',false);
      try{
        const d=await postAjax(form.action,fd);
        const curBox=document.getElementById('crmMessages');
        const sameConv=curBox&&Number(curBox.dataset.conversationId||0)===Number(d.conversation_id||0);
        if(sameConv){
          appendMessages(curBox,d.messages||[],true);
          if(d.bot_paused)markBotPaused();
          updateActivity(d.activity);
          if(ta&&ta.isConnected&&ta.value===submittedText){ta.value='';ta.style.height='36px';}
          if(att&&att.isConnected&&(!att.files||att.files[0]===submittedFile)){att.value='';if(name&&name.isConnected)name.textContent='15 MB max';}
          showStatus(st,d.message||'Reply queued.',false);
        }
        if(badge&&d.unread_total!==undefined)badge.textContent=d.unread_total+' unread message'+(d.unread_total===1?'':'s');
        triggerLivePoll();
      }catch(err){
        if(st&&st.isConnected)showStatus(st,err.message||'Could not send reply. Your draft was kept.',true);
      }finally{
        composerSending=false;
        form.removeAttribute('aria-busy');
        if(send)send.textContent='Send';
        syncComposerSend();
      }
      return;
    }
    const kind=form.dataset.crmAction;
    if(!kind)return;
    e.preventDefault();
    if(kind.startsWith('saved-reply-')){
      if(form.dataset.busy==='1')return;
      form.dataset.busy='1';
      const stEl=document.getElementById('crmSavedStatus');
      try{
        const d=await postAjax(form.action,new FormData(form));
        if(Array.isArray(d.saved_replies))renderSavedReplies(d.saved_replies);
        else await refreshSavedReplies();
        if(kind==='saved-reply-create')form.reset();
        showStatus(stEl,d.message||'Saved reply updated.',false);
      }catch(err){showStatus(stEl,err.message||'Could not update saved reply.',true);}
      finally{delete form.dataset.busy;}
      return;
    }
    if(form.dataset.busy==='1')return;
    const btn=form.querySelector('button[type="submit"]'),
          st=document.getElementById('crmDetailsStatus'),
          origLabel=btn?btn.textContent:'';
    const inputEl=kind==='tag'?form.querySelector('[name="tag"]'):(kind==='note'?form.querySelector('[name="body"]'):null);
    const submittedVal=inputEl?inputEl.value:'';
    const fd=new FormData(form);
    const convId=Number(fd.get('conversation_id')||0);
    form.dataset.busy='1';
    if(btn)btn.disabled=true;
    showStatus(st,'',false);
    try{
      const d=await postAjax(form.action,fd);
      const panel=document.getElementById('crmDetailsPanel');
      if(panel&&Number(panel.dataset.conversationId||0)===convId){
        if(kind==='tag'||kind==='tag-remove'){
          renderTags(d.tags||[]);
          if(kind==='tag'){
            const det=document.getElementById('crmTagsDetails');if(det)det.open=true;
            if(inputEl&&inputEl.value===submittedVal)inputEl.value='';
          }
        }else if(kind==='note'||kind==='note-delete'){
          renderNotes(d.notes||[]);
          if(kind==='note'&&inputEl&&inputEl.value===submittedVal)inputEl.value='';
        }else if(kind==='assign'){
          const sel=form.querySelector('select[name="assignee"]');
          if(sel)sel.value=String(d.assignee||0);
          if(Array.isArray(d.history))renderHistory(d.history);
        }else if(kind==='status'){
          applyStatusUi(d.crm_status,d.crm_status_label);
          if(Array.isArray(d.history))renderHistory(d.history);
        }else if(kind==='priority'){
          applyPriorityUi(d.crm_priority,d.crm_priority_label);
        }
        showStatus(st,d.message||'Saved.',false);
      }
      if(kind==='tag'||kind==='tag-remove'||kind==='assign'||kind==='status'||kind==='priority')triggerLivePoll();
    }catch(err){
      if(kind==='status'){
        const badgeEl=document.getElementById('crmHeaderStatusBadge');
        const sel=document.getElementById('crmStatusSelect');
        if(badgeEl&&sel&&badgeEl.dataset.status)sel.value=badgeEl.dataset.status;
      }
      if(kind==='priority'){
        const badgeEl=document.getElementById('crmHeaderPriorityBadge');
        const sel=document.getElementById('crmPrioritySelect');
        if(badgeEl&&sel&&badgeEl.dataset.priority)sel.value=badgeEl.dataset.priority;
      }
      showStatus(st,err.message||'Could not save change.',true);
    }finally{
      delete form.dataset.busy;
      if(btn){btn.disabled=false;if(origLabel)btn.textContent=origLabel;}
    }
  };
  document.addEventListener('submit',onCrmSubmit);
  const onCrmStatusChange=e=>{
    const sel=e.target;
    if(!(sel instanceof HTMLSelectElement)||(sel.id!=='crmStatusSelect'&&sel.id!=='crmPrioritySelect'))return;
    const form=sel.form;
    if(form&&typeof form.requestSubmit==='function')form.requestSubmit();
  };
  document.addEventListener('change',onCrmStatusChange);

  // AJAX chat opening: swap chat+details only; list/scroll/search stay.
  const openChat=async(url,push=true)=>{
    if(!isCrmActive)return;
    const chat=document.querySelector('.crm-chat');
    if(!chat)return;
    if(openChatCtrl){try{openChatCtrl.abort();}catch(_){}}
    openChatCtrl=new AbortController();
    chat.style.opacity='.55';chat.setAttribute('aria-busy','true');
    try{
      const res=await fetch(url,{headers:{'Accept':'text/html'},signal:openChatCtrl.signal});
      if(!isCrmActive)return;
      if(!res.ok)throw new Error('open failed');
      const doc=new DOMParser().parseFromString(await res.text(),'text/html');
      if(!isCrmActive)return;
      const newChat=doc.querySelector('.crm-chat'), newDetails=doc.querySelector('.crm-details');
      if(!newChat)throw new Error('open failed');
      chat.replaceWith(newChat);
      const details=document.querySelector('.crm-details');
      if(details&&newDetails)details.replaceWith(newDetails);
      if(push)history.pushState(null,'',url);
      bindChat();
      document.querySelectorAll('.crm-row').forEach(r=>r.classList.toggle('active',r.href===url));
    }catch(e){
      if(!isCrmActive||(e&&e.name==='AbortError'))return;
      location.href=url;
    }
  };
  const onCrmRowClick=e=>{
    const row=e.target.closest('.crm-row');
    if(row&&row.href&&!e.metaKey&&!e.ctrlKey&&!e.shiftKey){
      e.preventDefault();openChat(row.href);
    }
  };
  document.addEventListener('click',onCrmRowClick);
  const onCrmPopstate=()=>{ if(isCrmActive)openChat(location.href,false); };
  window.addEventListener('popstate',onCrmPopstate);

  bindChat();
  liveTimer=setTimeout(livePoll,5000);
  const onCrmCodeClick=async e=>{
    const copy=e.target.closest('.crm-code-copy');
    if(copy){const code=copy.parentElement.querySelector('code');const w=copy.offsetWidth;copy.style.minWidth=w+'px';try{await navigator.clipboard.writeText(code?code.textContent:'');copy.textContent='Copied ✓';copy.setAttribute('aria-label','Copied');setTimeout(()=>{copy.textContent='Copy';copy.setAttribute('aria-label','Copy code');},1500);}catch(err){copy.textContent='Copy failed';setTimeout(()=>copy.textContent='Copy',1500);}return;}
    const tog=e.target.closest('.crm-code-toggle');
    if(tog){const wrap=tog.parentElement,pre=wrap.querySelector('.crm-code');const scroller=document.getElementById('crmMessages');const before=wrap.getBoundingClientRect().top;const collapsed=pre.classList.toggle('crm-code-collapsed');tog.textContent=collapsed?'Show more':'Show less';tog.setAttribute('aria-expanded',String(!collapsed));if(scroller){const after=wrap.getBoundingClientRect().top;scroller.scrollTop+=after-before;}}
  };
  document.addEventListener('click',onCrmCodeClick);


  // Bulk selection + actions (list pane; survives row re-renders).
  const syncBulkBar=()=>{
    const bar=document.getElementById('crmBulkBar'), count=document.getElementById('crmBulkCount');
    if(count)count.textContent=selectedIds.size+' selected';
    if(bar)bar.hidden=selectedIds.size===0;
  };
  const onBulkChange=e=>{
    const chk=e.target.closest('.crm-bulk-check');
    if(!chk)return;
    const id=Number(chk.value||0);
    if(chk.checked)selectedIds.add(id);else selectedIds.delete(id);
    syncBulkBar();
  };
  document.addEventListener('change',onBulkChange);
  const onBulkClick=async e=>{
    if(e.target.closest('#crmBulkClear')){
      selectedIds.clear();
      document.querySelectorAll('.crm-bulk-check').forEach(c=>{c.checked=false;});
      syncBulkBar();return;
    }
    const btn=e.target.closest('[data-bulk-action]');
    if(!btn||!selectedIds.size)return;
    const bar=document.getElementById('crmBulkBar');
    const action=btn.dataset.bulkAction;
    const valueEl=document.getElementById(action==='assign'?'crmBulkAssign':action==='status'?'crmBulkStatus':action==='priority'?'crmBulkPriority':'crmBulkTag');
    const value=valueEl?valueEl.value.trim():'';
    const msg=document.getElementById('crmBulkStatusMsg');
    if(action==='tag'&&!value){if(msg)msg.textContent='Enter a tag name.';return;}
    const fd=new FormData();
    fd.append('csrf_token',bar?bar.dataset.csrf||'':'');
    selectedIds.forEach(id=>fd.append('conversation_ids[]',String(id)));
    fd.append('action',action);fd.append('value',value);
    btn.disabled=true;
    try{
      const d=await postAjax(bar.dataset.bulkUrl,fd);
      selectedIds.clear();
      document.querySelectorAll('.crm-bulk-check').forEach(c=>{c.checked=false;});
      syncBulkBar();
      if(msg)msg.textContent='';
      showStatus(sStatus,d.message||((d.updated||0)+' conversation(s) updated.'),false);
      triggerLivePoll();
    }catch(err){if(msg)msg.textContent=err.message||'Bulk action failed.';}
    finally{btn.disabled=false;}
  };
  document.addEventListener('click',onBulkClick);
  syncBulkBar();

  // Saved replies picker + manage (chat pane; delegated, survives swap).
  const renderSavedReplies=rows=>{
    const list=document.getElementById('crmSavedList'), panel=document.getElementById('crmSavedPanel');
    if(!list||!panel)return;
    const canManage=panel.dataset.canManage==='1', csrf=panel.dataset.csrf||'';
    list.replaceChildren();
    if(!rows||!rows.length){
      list.append(el('p','text-xs text-slate-800 pb-2',canManage?'No saved replies yet. Add one below.':'No saved replies yet. Ask an owner or supervisor to add one.'));
      return;
    }
    for(const r of rows){
      const wrap=el('div','mb-1.5');wrap.dataset.savedReply=String(r.id);
      const btn=el('button','crm-saved-item');btn.type='button';btn.dataset.savedInsert=r.body||'';
      const title=el('span','block text-[12.5px] font-bold text-slate-900',(r.title||'')+(r.shortcut?' /'+r.shortcut:''));
      const prev=el('span','block text-xs text-slate-800 truncate',r.body||'');
      btn.append(title,prev);wrap.append(btn);
      if(canManage){
        const det=el('details','px-1 pb-1');
        det.append(el('summary','text-[11px] font-semibold text-slate-800 cursor-pointer','Edit'));
        const f=el('form','space-y-1.5 pt-1.5');f.method='post';f.action=panel.dataset.updateUrl;f.dataset.crmAction='saved-reply-update';
        const titleIn=document.createElement('input');titleIn.name='title';titleIn.maxLength=120;titleIn.required=true;titleIn.value=r.title||'';titleIn.className='w-full px-2.5 py-1.5 text-xs border border-slate-300 rounded-lg';titleIn.setAttribute('aria-label','Saved reply title');
        const scIn=document.createElement('input');scIn.name='shortcut';scIn.maxLength=40;scIn.value=r.shortcut||'';scIn.placeholder='Shortcut (optional), e.g. price';scIn.className='w-full px-2.5 py-1.5 text-xs border border-slate-300 rounded-lg placeholder:text-slate-800';scIn.setAttribute('aria-label','Saved reply shortcut');
        const bodyIn=document.createElement('textarea');bodyIn.name='body';bodyIn.rows=2;bodyIn.maxLength=4000;bodyIn.required=true;bodyIn.value=r.body||'';bodyIn.className='w-full px-2.5 py-1.5 text-xs border border-slate-300 rounded-lg';bodyIn.setAttribute('aria-label','Saved reply message');
        const save=el('button','px-3 py-1.5 text-xs font-semibold border border-slate-300 rounded-lg hover:bg-slate-50 cursor-pointer','Save changes');save.type='submit';
        f.append(buildHidden('csrf_token',csrf),buildHidden('reply_id',r.id),titleIn,scIn,bodyIn,save);
        const df=el('form','pt-1');df.method='post';df.action=panel.dataset.deleteUrl;df.dataset.crmAction='saved-reply-delete';
        const del=el('button','text-xs font-semibold text-rose-600 cursor-pointer','Delete saved reply');del.type='submit';
        df.append(buildHidden('csrf_token',csrf),buildHidden('reply_id',r.id),del);
        det.append(f,df);wrap.append(det);
      }
      list.append(wrap);
    }
  };
  const refreshSavedReplies=async()=>{
    const panel=document.getElementById('crmSavedPanel');
    if(!panel||!panel.dataset.listUrl)return;
    const res=await fetch(withQuery(panel.dataset.listUrl,{}),{headers:{'Accept':'application/json'},credentials:'same-origin'});
    if(!res.ok)throw new Error('Could not load saved replies.');
    const d=await res.json();
    if(d&&d.ok&&Array.isArray(d.saved_replies))renderSavedReplies(d.saved_replies);
  };
  const onSavedClick=e=>{
    const toggle=e.target.closest('#crmSavedToggle');
    const panel=document.getElementById('crmSavedPanel');
    if(toggle&&panel){
      panel.hidden=!panel.hidden;
      toggle.setAttribute('aria-expanded',String(!panel.hidden));
      return;
    }
    if(e.target.closest('#crmSavedClose')&&panel){
      panel.hidden=true;
      const t=document.getElementById('crmSavedToggle');if(t)t.setAttribute('aria-expanded','false');
      return;
    }
    const item=e.target.closest('[data-saved-insert]');
    if(item){
      const ta=document.getElementById('crmReply');
      if(!ta)return;
      const text=item.dataset.savedInsert||'';
      const start=ta.selectionStart??ta.value.length, end=ta.selectionEnd??ta.value.length;
      ta.value=ta.value.slice(0,start)+text+ta.value.slice(end);
      ta.focus();
      ta.selectionStart=ta.selectionEnd=start+text.length;
      ta.style.height='36px';ta.style.height=Math.min(Math.max(ta.scrollHeight,36),128)+'px';
      syncComposerSend();
      if(panel)panel.hidden=true;
    }
  };
  document.addEventListener('click',onSavedClick);

  const teardownCrm=()=>{
    isCrmActive=false;
    clearTimeout(liveTimer); liveTimer=null;
    clearTimeout(searchTimer); searchTimer=null;
    if(liveCtrl){try{liveCtrl.abort();}catch(_){} liveCtrl=null;}
    if(searchCtrl){try{searchCtrl.abort();}catch(_){} searchCtrl=null;}
    if(openChatCtrl){try{openChatCtrl.abort();}catch(_){} openChatCtrl=null;}
    document.removeEventListener('submit',onCrmSubmit);
    document.removeEventListener('change',onCrmStatusChange);
    document.removeEventListener('click',onCrmFilterClick);
    document.removeEventListener('click',onCrmRowClick);
    document.removeEventListener('click',onCrmCodeClick);
    document.removeEventListener('change',onBulkChange);
    document.removeEventListener('click',onBulkClick);
    document.removeEventListener('click',onSavedClick);
    window.removeEventListener('popstate',onCrmPopstate);
  };
  if(window.WGNavShell&&typeof window.WGNavShell.registerCleanup==='function'){
    window.WGNavShell.registerCleanup(teardownCrm);
  }
})();
</script>
