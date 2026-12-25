<?php

declare(strict_types=1);

/**
 * CRM Inbox (Phase 1). Three-pane layout adapted from the Epifive
 * whatsapp-crm inbox design (MIT), rendered in WhatsGateway dashboard
 * style. Server-rendered; a light poll refreshes unread counts.
 */

$crmName = static function (array $row): string {
    $name = trim((string) ($row['saved_name'] ?? ''));
    if ($name === '') {
        $name = trim((string) ($row['contact_name'] ?? ''));
    }
    return $name !== '' ? $name : (string) ($row['phone'] ?? '');
};
$crmInitials = static function (string $name): string {
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $out = '';
    foreach (array_slice($parts, 0, 2) as $part) {
        $out .= mb_strtoupper(mb_substr($part, 0, 1));
    }
    return $out !== '' ? $out : '?';
};
?>
<div class="space-y-4">
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pb-3 border-b border-slate-200">
        <div>
            <h1 class="text-xl sm:text-2xl font-bold text-slate-900 tracking-tight">CRM Inbox</h1>
            <p class="text-body-sm text-slate-500 mt-0.5 font-medium">Customer conversations, tags and notes in one place.</p>
        </div>
        <span id="crmUnreadBadge" class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-meta font-semibold bg-white text-slate-700 border border-slate-200 shadow-subtle">
            <?= (int) $crmUnreadTotal ?> unread
        </span>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-[320px_1fr_280px] gap-4 items-start">
        <!-- Conversation list -->
        <section class="bg-white rounded-xl border border-slate-200/80 shadow-card overflow-hidden <?= $crmSelected !== null ? 'hidden lg:block' : '' ?>" aria-label="Conversations">
            <form method="get" action="<?= e(base_url('index.php')) ?>" class="p-3 border-b border-slate-100">
                <input type="hidden" name="page" value="crm">
                <label class="sr-only" for="crmSearch">Search conversations</label>
                <input id="crmSearch" name="q" type="search" value="<?= e($crmSearch) ?>" placeholder="Search name or number..."
                    class="w-full px-3 py-2 text-body-sm border border-slate-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500 bg-white">
            </form>
            <div id="crmSkeleton" class="p-3 space-y-2" aria-busy="true"><div class="wg-skeleton h-10 rounded-lg"></div><div class="wg-skeleton h-10 rounded-lg"></div></div>
            <div id="crmConversationList">
            <?php if ($crmConversations === []): ?>
                <div class="p-6 text-center">
                    <p class="text-body-sm font-semibold text-slate-700">No conversations yet</p>
                    <p class="text-meta text-slate-500 mt-1">When a customer messages your WhatsApp number, the chat will appear here.</p>
                </div>
            <?php endif; ?>
            <?php foreach ($crmConversations as $row): ?>
                <?php $name = $crmName($row); $active = (int) $row['id'] === $crmSelectedId; ?>
                <a href="<?= e(base_url('index.php?page=crm&c=' . (int) $row['id'] . ($crmSearch !== '' ? '&q=' . urlencode($crmSearch) : ''))) ?>"
                   class="flex items-center gap-3 px-3 py-2.5 border-b border-slate-50 hover:bg-slate-50 <?= $active ? 'bg-emerald-50/60' : '' ?>">
                    <?php if (!empty($row['profile_picture_url'])): ?>
                        <img src="<?= e((string) $row['profile_picture_url']) ?>" alt="" loading="lazy" referrerpolicy="no-referrer" onerror="this.remove()"
                             class="w-10 h-10 rounded-full object-cover border border-slate-200 shrink-0">
                    <?php else: ?>
                        <span class="w-10 h-10 rounded-full bg-slate-900 text-white flex items-center justify-center text-xs font-bold shrink-0" aria-hidden="true"><?= e($crmInitials($name)) ?></span>
                    <?php endif; ?>
                    <span class="flex-1 min-w-0">
                        <span class="flex items-center justify-between gap-2">
                            <span class="text-body-sm font-semibold text-slate-900 truncate"><?= e($name) ?></span>
                            <?php if ((int) $row['unread_count'] > 0): ?>
                                <span class="px-1.5 py-0.5 text-meta font-bold rounded-full bg-emerald-600 text-white shrink-0"><?= (int) $row['unread_count'] ?></span>
                            <?php endif; ?>
                        </span>
                        <span class="block text-meta text-slate-500 truncate"><?= e((string) ($row['last_message'] ?? '')) ?></span>
                    </span>
                </a>
            <?php endforeach; ?>
            </div>
            <?php if ($crmTotalPages > 1): ?>
            <nav class="flex items-center justify-between px-3 py-2.5 text-xs font-semibold text-slate-600" aria-label="Conversation pages">
                <?php if ($crmPage > 1): ?>
                    <a class="hover:text-slate-900" href="<?= e(base_url('index.php?page=crm&p=' . ($crmPage - 1) . ($crmSearch !== '' ? '&q=' . urlencode($crmSearch) : ''))) ?>">Previous</a>
                <?php else: ?><span class="text-slate-300">Previous</span><?php endif; ?>
                <span>Page <?= (int) $crmPage ?> of <?= (int) $crmTotalPages ?></span>
                <?php if ($crmPage < $crmTotalPages): ?>
                    <a class="hover:text-slate-900" href="<?= e(base_url('index.php?page=crm&p=' . ($crmPage + 1) . ($crmSearch !== '' ? '&q=' . urlencode($crmSearch) : ''))) ?>">Next</a>
                <?php else: ?><span class="text-slate-300">Next</span><?php endif; ?>
            </nav>
            <?php endif; ?>
        </section>

        <!-- Chat window -->
        <section class="bg-white rounded-xl border border-slate-200/80 shadow-card overflow-hidden <?= $crmSelected === null ? 'hidden lg:block' : '' ?>" aria-label="Chat">
            <?php if ($crmSelected === null): ?>
                <div class="p-10 text-center">
                    <p class="text-body-sm font-semibold text-slate-700">Select a conversation</p>
                    <p class="text-meta text-slate-500 mt-1">Choose a chat from the list to read and reply.</p>
                </div>
            <?php else: ?>
                <?php $selName = $crmName($crmSelected); ?>
                <div class="px-4 py-3 border-b border-slate-100 bg-slate-50/50 flex items-center gap-3">
                    <a href="<?= e(base_url('index.php?page=crm')) ?>" class="lg:hidden text-xs font-semibold text-slate-600">Back</a>
                    <div class="min-w-0">
                        <h2 class="text-body-sm font-bold text-slate-900 truncate"><?= e($selName) ?></h2>
                        <p class="text-meta text-slate-500 truncate"><?= e((string) $crmSelected['phone']) ?><?= !empty($crmSelected['bot_paused']) ? ' · Bot paused' : '' ?></p>
                    </div>
                </div>
                <div id="crmMessages" class="p-4 space-y-2 max-h-[55vh] overflow-y-auto bg-slate-50/40" aria-live="polite">
                    <?php if ($crmMessages === []): ?>
                        <p class="text-meta text-slate-500 text-center py-6">No messages in this conversation yet.</p>
                    <?php endif; ?>
                    <?php foreach ($crmMessages as $msg): ?>
                        <?php $mine = in_array((string) $msg['sender_type'], ['agent', 'bot'], true); ?>
                        <div class="flex <?= $mine ? 'justify-end' : 'justify-start' ?>">
                            <div class="max-w-[80%] px-3 py-2 rounded-2xl text-body-sm <?= $mine ? 'bg-emerald-600 text-white rounded-br-sm' : 'bg-white border border-slate-200 text-slate-800 rounded-bl-sm' ?>">
                                <?php if ((string) $msg['sender_type'] === 'bot'): ?>
                                    <span class="block text-meta font-semibold opacity-80">Assistant</span>
                                <?php endif; ?>
                                <span class="whitespace-pre-wrap break-words"><?= e((string) ($msg['body'] ?? '')) ?></span>
                                <span class="block text-meta mt-1 <?= $mine ? 'text-emerald-100' : 'text-slate-400' ?>">
                                    <?= e((string) $msg['created_at']) ?><?= $mine ? ' · ' . e((string) $msg['status']) : '' ?>
                                </span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <form method="post" enctype="multipart/form-data" action="<?= e(base_url('index.php?page=crm-send')) ?>" class="p-3 border-t border-slate-100 space-y-2">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="conversation_id" value="<?= (int) $crmSelected['id'] ?>">
                    <label class="sr-only" for="crmReply">Reply</label>
                    <textarea id="crmReply" name="message" rows="2" placeholder="Write a reply..."
                        class="w-full px-3 py-2 text-body-sm border border-slate-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-500 bg-white"></textarea>
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <label class="text-xs text-slate-600">
                            <span class="sr-only">Attach a file</span>
                            <input type="file" name="attachment" class="text-xs file:mr-2 file:px-2.5 file:py-1.5 file:rounded-lg file:border file:border-slate-200 file:bg-slate-50 file:text-xs file:font-semibold cursor-pointer">
                            <span class="text-meta text-slate-400">15 MB max</span>
                        </label>
                        <button type="submit" class="px-4 py-2 text-xs font-bold text-white bg-emerald-700 hover:bg-emerald-800 rounded-lg shadow-subtle cursor-pointer">Send reply</button>
                    </div>
                </form>
            <?php endif; ?>
        </section>

        <!-- Contact panel -->
        <aside class="bg-white rounded-xl border border-slate-200/80 shadow-card overflow-hidden <?= $crmSelected === null ? 'hidden lg:block' : '' ?>" aria-label="Contact details">
            <?php if ($crmSelected === null): ?>
                <div class="p-6 text-center text-meta text-slate-500">Contact details will appear here.</div>
            <?php else: ?>
                <div class="p-4 space-y-4">
                    <div>
                        <h2 class="text-body-sm font-bold text-slate-900"><?= e($crmName($crmSelected)) ?></h2>
                        <p class="text-meta text-slate-500"><?= e((string) $crmSelected['phone']) ?></p>
                        <p class="text-meta mt-1">
                            <?php if (($crmSelected['opt_in'] ?? null) === null): ?>
                                <span class="text-slate-400">Not in contacts</span>
                            <?php elseif ((int) $crmSelected['opt_in'] === 1): ?>
                                <span class="text-emerald-700 font-semibold">Opted in</span>
                            <?php else: ?>
                                <span class="text-rose-600 font-semibold">Not opted in</span>
                            <?php endif; ?>
                        </p>
                        <?php if (!empty($crmSelected['last_inbound_at'])): ?>
                            <p class="text-meta text-slate-400 mt-1">Last message from customer: <?= e((string) $crmSelected['last_inbound_at']) ?></p>
                        <?php endif; ?>
                    </div>

                    <div>
                        <h3 class="text-xs font-bold text-slate-700 mb-1.5">Assigned to</h3>
                        <form method="post" action="<?= e(base_url('index.php?page=crm-assign')) ?>" class="flex gap-2">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="conversation_id" value="<?= (int) $crmSelected['id'] ?>">
                            <select name="assignee" class="flex-1 px-2.5 py-1.5 text-xs border border-slate-200 rounded-lg bg-white" aria-label="Assigned to">
                                <option value="0" <?= empty($crmSelected['crm_assignee_user_id']) ? 'selected' : '' ?>>Unassigned</option>
                                <option value="<?= (int) $userId ?>" <?= (int) ($crmSelected['crm_assignee_user_id'] ?? 0) === (int) $userId ? 'selected' : '' ?>>Me</option>
                            </select>
                            <button type="submit" class="px-3 py-1.5 text-xs font-semibold border border-slate-200 rounded-lg hover:bg-slate-50 cursor-pointer">Save</button>
                        </form>
                    </div>

                    <div>
                        <h3 class="text-xs font-bold text-slate-700 mb-1.5">Tags</h3>
                        <div class="flex flex-wrap gap-1.5 mb-2">
                            <?php foreach ($crmTags as $tag): ?>
                                <span class="inline-flex items-center gap-1 px-2 py-0.5 text-meta font-semibold rounded-full bg-indigo-50 text-indigo-700 border border-indigo-100">
                                    <?= e((string) $tag['name']) ?>
                                    <form method="post" action="<?= e(base_url('index.php?page=crm-tag-remove')) ?>" class="inline">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                        <input type="hidden" name="conversation_id" value="<?= (int) $crmSelected['id'] ?>">
                                        <input type="hidden" name="tag_id" value="<?= (int) $tag['id'] ?>">
                                        <button type="submit" aria-label="Remove tag <?= e((string) $tag['name']) ?>" class="cursor-pointer">×</button>
                                    </form>
                                </span>
                            <?php endforeach; ?>
                            <?php if ($crmTags === []): ?><span class="text-meta text-slate-400">No tags yet.</span><?php endif; ?>
                        </div>
                        <form method="post" action="<?= e(base_url('index.php?page=crm-tag')) ?>" class="flex gap-2">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="conversation_id" value="<?= (int) $crmSelected['id'] ?>">
                            <label class="sr-only" for="crmTagName">New tag</label>
                            <input id="crmTagName" name="tag" type="text" maxlength="60" placeholder="Add tag, e.g. Hot lead"
                                class="flex-1 px-2.5 py-1.5 text-xs border border-slate-200 rounded-lg bg-white">
                            <button type="submit" class="px-3 py-1.5 text-xs font-semibold border border-slate-200 rounded-lg hover:bg-slate-50 cursor-pointer">Add</button>
                        </form>
                    </div>

                    <div>
                        <h3 class="text-xs font-bold text-slate-700 mb-1.5">Notes</h3>
                        <form method="post" action="<?= e(base_url('index.php?page=crm-note')) ?>" class="space-y-2 mb-3">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="conversation_id" value="<?= (int) $crmSelected['id'] ?>">
                            <label class="sr-only" for="crmNoteBody">New note</label>
                            <textarea id="crmNoteBody" name="body" rows="2" maxlength="2000" placeholder="Add a private note..."
                                class="w-full px-2.5 py-1.5 text-xs border border-slate-200 rounded-lg bg-white"></textarea>
                            <button type="submit" class="px-3 py-1.5 text-xs font-semibold border border-slate-200 rounded-lg hover:bg-slate-50 cursor-pointer">Save note</button>
                        </form>
                        <ul class="space-y-2">
                            <?php foreach ($crmNotes as $note): ?>
                                <li class="text-xs bg-slate-50 border border-slate-100 rounded-lg px-2.5 py-2">
                                    <span class="whitespace-pre-wrap break-words text-slate-700"><?= e((string) $note['body']) ?></span>
                                    <span class="flex items-center justify-between mt-1 text-meta text-slate-400">
                                        <?= e((string) $note['created_at']) ?>
                                        <form method="post" action="<?= e(base_url('index.php?page=crm-note-delete')) ?>" class="inline">
                                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                            <input type="hidden" name="conversation_id" value="<?= (int) $crmSelected['id'] ?>">
                                            <input type="hidden" name="note_id" value="<?= (int) $note['id'] ?>">
                                            <button type="submit" class="text-rose-600 font-semibold cursor-pointer">Delete</button>
                                        </form>
                                    </span>
                                </li>
                            <?php endforeach; ?>
                            <?php if ($crmNotes === []): ?><li class="text-meta text-slate-400">No notes yet.</li><?php endif; ?>
                        </ul>
                    </div>
                </div>
            <?php endif; ?>
        </aside>
    </div>
</div>
<script>
(() => {
    document.getElementById('crmSkeleton')?.remove();
    const badge = document.getElementById('crmUnreadBadge');
    if (!badge) return;
    const poll = async () => {
        try {
            const res = await fetch('<?= e(base_url('index.php?page=crm-poll')) ?>', { headers: { 'Accept': 'application/json' } });
            if (!res.ok) return;
            const data = await res.json();
            if (data && data.ok) badge.textContent = data.unread_total + ' unread';
        } catch (e) { /* next poll retries */ }
    };
    setInterval(poll, 15000);
    const box = document.getElementById('crmMessages');
    if (box) box.scrollTop = box.scrollHeight;
})();
</script>
