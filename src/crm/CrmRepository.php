<?php

declare(strict_types=1);

/**
 * CRM data access (Phase 1). Every query is tenant-scoped by user_id.
 * Conversations/messages reuse chat_conversations/chat_messages, which
 * the worker already maintains on inbound traffic; CRM adds tags,
 * notes and assignment on top. No gateway core logic lives here.
 */
final class CrmRepository
{
    public const PAGE_SIZE = 20;
    public const STATUSES = ['open', 'pending', 'resolved'];
    public const STATUS_FILTERS = ['all', 'open', 'pending', 'resolved'];
    public const ASSIGNMENT_FILTERS = ['all', 'unassigned', 'assigned'];

    public function __construct(private PDO $pdo)
    {
    }

    public static function normalizeStatus(?string $status): ?string
    {
        $s = strtolower(trim((string) $status));
        return in_array($s, self::STATUSES, true) ? $s : null;
    }

    public static function normalizeStatusFilter(?string $status): string
    {
        $s = strtolower(trim((string) $status));
        return in_array($s, self::STATUS_FILTERS, true) ? $s : 'all';
    }

    public static function normalizeAssignmentFilter(?string $assign): string
    {
        $a = strtolower(trim((string) $assign));
        return in_array($a, self::ASSIGNMENT_FILTERS, true) ? $a : 'all';
    }

    /**
     * SQL predicate: CRM inbox is 1:1 customers only. Stored phone is
     * digits, +digits, or a @s.whatsapp.net JID with 7-13 digits.
     * Group (120363...@g.us), newsletter, broadcast, status and
     * unresolved LID (14+ digits / @lid) rows stay in the tables for
     * personal mode but never enter CRM list/search/unread/assigned.
     */
    public static function customerWhere(string $alias = 'c'): string
    {
        $col = $alias . '.phone';
        return "({$col} REGEXP '^[+][1-9][0-9]{6,12}$' OR {$col} REGEXP '^[1-9][0-9]{6,12}(@s[.]whatsapp[.]net)?$')";
    }

    public static function normalizeTagName(string $name): string
    {
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? '');
        return mb_substr($name, 0, 60);
    }

    /** Digits-only phone for matching (+91 / 91 / 10-digit variants). */
    public static function phoneDigits(?string $phone): string
    {
        return preg_replace('/\D+/', '', (string) $phone) ?? '';
    }

    /**
     * Find or create the 1:1 conversation for a saved contact the user
     * explicitly opened (start-chat). Tenant-scoped, customers only.
     */
    public function findOrCreateConversation(int $userId, string $phone): ?array
    {
        $digits = self::phoneDigits($phone);
        if (!CrmFormat::isCustomerPhone($digits)) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            "SELECT c.id FROM chat_conversations c
             WHERE c.user_id = ? AND " . self::customerWhere('c') . "
               AND (REPLACE(REPLACE(c.phone, '+', ''), '@s.whatsapp.net', '') = ?
                    OR RIGHT(REPLACE(REPLACE(c.phone, '+', ''), '@s.whatsapp.net', ''), 10) = RIGHT(?, 10))
             ORDER BY c.last_message_at DESC, c.id DESC LIMIT 1"
        );
        $stmt->execute([$userId, $digits, $digits]);
        $id = (int) ($stmt->fetchColumn() ?: 0);
        if ($id <= 0) {
            $nameStmt = $this->pdo->prepare(
                'SELECT name FROM contacts WHERE user_id = ? AND (phone = ? OR normalized_phone = ? OR RIGHT(REPLACE(phone, \'+\', \'\'), 10) = RIGHT(?, 10)) LIMIT 1'
            );
            $nameStmt->execute([$userId, $digits, $digits, $digits]);
            $name = (string) ($nameStmt->fetchColumn() ?: '');
            $this->pdo->prepare(
                'INSERT INTO chat_conversations (user_id, phone, contact_name, last_message, last_message_at)
                 VALUES (?, ?, ?, \'\', NOW())
                 ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)'
            )->execute([$userId, $digits, $name !== '' ? $name : null]);
            $id = (int) $this->pdo->lastInsertId();
        }
        return $id > 0 ? $this->conversation($userId, $id) : null;
    }

    /** @return array{rows: array<int,array>, total: int} */
    public function conversations(
        int $userId,
        string $search,
        int $page,
        string $filter = 'all',
        string $statusFilter = 'all',
        string $assignFilter = 'all',
        ?int $viewerUserId = null,
        string $viewerRole = 'owner',
        ?int $assigneeFilterId = null
    ): array
    {
        $page = max(1, $page);
        $statusFilter = self::normalizeStatusFilter($statusFilter);
        $assignFilter = self::normalizeAssignmentFilter($assignFilter);
        $effectiveViewerId = ($viewerUserId !== null && $viewerUserId > 0) ? $viewerUserId : $userId;
        $isAgent = strtolower(trim($viewerRole)) === 'agent';
        $where = 'c.user_id = ? AND ' . self::customerWhere('c');
        $params = [$userId];
        if ($isAgent) {
            // Agents strictly see only conversations assigned to themselves.
            $where .= ' AND c.crm_assignee_user_id = ?';
            $params[] = $effectiveViewerId;
        }
        if ($filter === 'unread') {
            $where .= ' AND c.unread_count > 0';
        } elseif ($filter === 'assigned' && $assignFilter === 'all' && !$isAgent) {
            $where .= ' AND c.crm_assignee_user_id = ?';
            $params[] = $effectiveViewerId;
        }
        if ($statusFilter !== 'all') {
            $where .= ' AND c.crm_status = ?';
            $params[] = $statusFilter;
        }
        if (!$isAgent) {
            if ($assignFilter === 'unassigned') {
                $where .= ' AND c.crm_assignee_user_id IS NULL';
            } elseif ($assignFilter === 'assigned') {
                $where .= ' AND c.crm_assignee_user_id = ?';
                $params[] = $effectiveViewerId;
            }
            if ($assigneeFilterId !== null && $assigneeFilterId > 0) {
                $where .= ' AND c.crm_assignee_user_id = ?';
                $params[] = $assigneeFilterId;
            }
        }
        $like = null;
        if ($search !== '') {
            // Realtime search: name, phone, message text/preview, tags.
            // LIKE wildcards in user input are escaped, tenant + 1:1
            // customer predicates above always apply.
            $where .= " AND (c.contact_name LIKE ? ESCAPE '!' OR c.phone LIKE ? ESCAPE '!'\n                OR EXISTS (SELECT 1 FROM contacts ct WHERE ct.user_id = c.user_id AND ct.name LIKE ? ESCAPE '!'\n                           AND (ct.phone = c.phone OR ct.normalized_phone = REGEXP_REPLACE(c.phone, '[^0-9]', '')\n                                OR RIGHT(REGEXP_REPLACE(COALESCE(ct.normalized_phone, ct.phone), '[^0-9]', ''), 10) = RIGHT(REGEXP_REPLACE(c.phone, '[^0-9]', ''), 10)))
                OR c.last_message LIKE ? ESCAPE '!'
                OR EXISTS (SELECT 1 FROM chat_messages sm WHERE sm.user_id = c.user_id AND sm.conversation_id = c.id AND sm.body LIKE ? ESCAPE '!')
                OR EXISTS (SELECT 1 FROM crm_contact_tags sx JOIN crm_tags st ON st.id = sx.tag_id AND st.user_id = sx.user_id
                           WHERE sx.user_id = c.user_id AND sx.phone = c.phone AND st.name LIKE ? ESCAPE '!'))";
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
            array_push($params, $like, $like, $like, $like, $like, $like);
        }

        // Saved contacts without a conversation yet also belong in CRM
        // (start-chat rows), deduped against conversations by digits /
        // last-10 so +91 / 91 / 10-digit variants never double-list.
        // Unread/Assigned filters stay conversation-only.
        $contactWhere = 'ct2.user_id = ? AND ' . self::customerWhere('ct2') . "
            AND NOT EXISTS (SELECT 1 FROM chat_conversations dc
                WHERE dc.user_id = ct2.user_id AND " . self::customerWhere('dc') . "
                  AND (REPLACE(REPLACE(dc.phone, '+', ''), '@s.whatsapp.net', '') = REPLACE(ct2.phone, '+', '')
                       OR RIGHT(REPLACE(REPLACE(dc.phone, '+', ''), '@s.whatsapp.net', ''), 10) = RIGHT(REPLACE(ct2.phone, '+', ''), 10)))";
        $contactParams = [$userId];
        if ($isAgent || $filter !== 'all' || $statusFilter !== 'all' || $assignFilter !== 'all' || ($assigneeFilterId !== null && $assigneeFilterId > 0)) {
            $contactWhere .= ' AND 1 = 0';
        }
        if ($like !== null) {
            $contactWhere .= " AND (ct2.name LIKE ? ESCAPE '!' OR ct2.phone LIKE ? ESCAPE '!' OR ct2.normalized_phone LIKE ? ESCAPE '!'
                OR EXISTS (SELECT 1 FROM crm_contact_tags sx2 JOIN crm_tags st2 ON st2.id = sx2.tag_id AND st2.user_id = sx2.user_id
                           WHERE sx2.user_id = ct2.user_id AND sx2.phone = ct2.phone AND st2.name LIKE ? ESCAPE '!'))";
            array_push($contactParams, $like, $like, $like, $like);
        }

        $count = $this->pdo->prepare(
            "SELECT (SELECT COUNT(*) FROM chat_conversations c WHERE {$where})
                  + (SELECT COUNT(*) FROM contacts ct2 WHERE {$contactWhere})"
        );
        $count->execute([...$params, ...$contactParams]);
        $total = (int) $count->fetchColumn();

        $offset = ($page - 1) * self::PAGE_SIZE;
        $stmt = $this->pdo->prepare(
            "SELECT * FROM (
                SELECT c.id, c.phone, c.contact_name, c.last_message, c.last_message_at,
                        c.last_inbound_at, c.unread_count, c.status, c.bot_paused,
                        c.crm_assignee_user_id, c.crm_status, c.crm_status_changed_at, c.is_pinned, 0 AS is_contact_only,
                        (SELECT ct.name FROM contacts ct WHERE ct.user_id = c.user_id AND (ct.phone = c.phone OR ct.normalized_phone = REGEXP_REPLACE(c.phone, '[^0-9]', '') OR RIGHT(REGEXP_REPLACE(COALESCE(ct.normalized_phone, ct.phone), '[^0-9]', ''), 10) = RIGHT(REGEXP_REPLACE(c.phone, '[^0-9]', ''), 10)) ORDER BY (ct.phone = c.phone) DESC, ct.id ASC LIMIT 1) AS saved_name, (SELECT ct.opt_in FROM contacts ct WHERE ct.user_id = c.user_id AND (ct.phone = c.phone OR ct.normalized_phone = REGEXP_REPLACE(c.phone, '[^0-9]', '') OR RIGHT(REGEXP_REPLACE(COALESCE(ct.normalized_phone, ct.phone), '[^0-9]', ''), 10) = RIGHT(REGEXP_REPLACE(c.phone, '[^0-9]', ''), 10)) ORDER BY (ct.phone = c.phone) DESC, ct.id ASC LIMIT 1) AS opt_in,
                        (SELECT ct.profile_picture_url FROM contacts ct WHERE ct.user_id = c.user_id AND (ct.phone = c.phone OR ct.normalized_phone = REGEXP_REPLACE(c.phone, '[^0-9]', '') OR RIGHT(REGEXP_REPLACE(COALESCE(ct.normalized_phone, ct.phone), '[^0-9]', ''), 10) = RIGHT(REGEXP_REPLACE(c.phone, '[^0-9]', ''), 10)) ORDER BY (ct.phone = c.phone) DESC, ct.id ASC LIMIT 1) AS profile_picture_url,
                        (SELECT m.body FROM chat_messages m WHERE m.user_id = c.user_id AND m.conversation_id = c.id AND (TRIM(COALESCE(m.body,'')) <> '' OR COALESCE(m.media_url,'') <> '' OR COALESCE(m.message_type,'text') NOT IN ('text','')) ORDER BY m.id DESC LIMIT 1) AS latest_body,
                        (SELECT m.message_type FROM chat_messages m WHERE m.user_id = c.user_id AND m.conversation_id = c.id AND (TRIM(COALESCE(m.body,'')) <> '' OR COALESCE(m.media_url,'') <> '' OR COALESCE(m.message_type,'text') NOT IN ('text','')) ORDER BY m.id DESC LIMIT 1) AS latest_type,
                        (SELECT m.media_url FROM chat_messages m WHERE m.user_id = c.user_id AND m.conversation_id = c.id AND (TRIM(COALESCE(m.body,'')) <> '' OR COALESCE(m.media_url,'') <> '' OR COALESCE(m.message_type,'text') NOT IN ('text','')) ORDER BY m.id DESC LIMIT 1) AS latest_media_url,
                        (SELECT COUNT(*) FROM chat_messages m WHERE m.user_id = c.user_id AND m.conversation_id = c.id) AS message_count,
                        (SELECT GROUP_CONCAT(t.name ORDER BY t.name SEPARATOR ', ')
                         FROM crm_contact_tags x JOIN crm_tags t ON t.id = x.tag_id AND t.user_id = x.user_id
                         WHERE x.user_id = c.user_id AND x.phone = c.phone) AS tag_names
                 FROM chat_conversations c
                 WHERE {$where}
                UNION ALL
                SELECT 0 AS id, ct2.phone, ct2.name AS contact_name, '' AS last_message, NULL AS last_message_at,
                        NULL AS last_inbound_at, 0 AS unread_count, 'open' AS status, 0 AS bot_paused,
                        NULL AS crm_assignee_user_id, 'open' AS crm_status, NULL AS crm_status_changed_at, 0 AS is_pinned, 1 AS is_contact_only,
                        ct2.name AS saved_name, ct2.opt_in, ct2.profile_picture_url,
                        NULL AS latest_body, NULL AS latest_type, NULL AS latest_media_url,
                        0 AS message_count,
                        (SELECT GROUP_CONCAT(t.name ORDER BY t.name SEPARATOR ', ')
                         FROM crm_contact_tags x JOIN crm_tags t ON t.id = x.tag_id AND t.user_id = x.user_id
                         WHERE x.user_id = ct2.user_id AND x.phone = ct2.phone) AS tag_names
                 FROM contacts ct2
                 WHERE {$contactWhere}
             ) crm_rows
             ORDER BY is_contact_only ASC, is_pinned DESC, last_message_at DESC, id DESC
             LIMIT " . self::PAGE_SIZE . " OFFSET {$offset}"
        );
        $stmt->execute([...$params, ...$contactParams]);
        return ['rows' => $stmt->fetchAll() ?: [], 'total' => $total];
    }

    public function conversation(int $userId, int $conversationId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT c.*, (SELECT ct.name FROM contacts ct WHERE ct.user_id = c.user_id AND (ct.phone = c.phone OR ct.normalized_phone = REGEXP_REPLACE(c.phone, \'[^0-9]\', \'\') OR RIGHT(REGEXP_REPLACE(COALESCE(ct.normalized_phone, ct.phone), \'[^0-9]\', \'\'), 10) = RIGHT(REGEXP_REPLACE(c.phone, \'[^0-9]\', \'\'), 10)) ORDER BY (ct.phone = c.phone) DESC, ct.id ASC LIMIT 1) AS saved_name, (SELECT ct.opt_in FROM contacts ct WHERE ct.user_id = c.user_id AND (ct.phone = c.phone OR ct.normalized_phone = REGEXP_REPLACE(c.phone, \'[^0-9]\', \'\') OR RIGHT(REGEXP_REPLACE(COALESCE(ct.normalized_phone, ct.phone), \'[^0-9]\', \'\'), 10) = RIGHT(REGEXP_REPLACE(c.phone, \'[^0-9]\', \'\'), 10)) ORDER BY (ct.phone = c.phone) DESC, ct.id ASC LIMIT 1) AS opt_in,
                    (SELECT ct.notes FROM contacts ct WHERE ct.user_id = c.user_id AND (ct.phone = c.phone OR ct.normalized_phone = REGEXP_REPLACE(c.phone, \'[^0-9]\', \'\') OR RIGHT(REGEXP_REPLACE(COALESCE(ct.normalized_phone, ct.phone), \'[^0-9]\', \'\'), 10) = RIGHT(REGEXP_REPLACE(c.phone, \'[^0-9]\', \'\'), 10)) ORDER BY (ct.phone = c.phone) DESC, ct.id ASC LIMIT 1) AS contact_notes, (SELECT ct.profile_picture_url FROM contacts ct WHERE ct.user_id = c.user_id AND (ct.phone = c.phone OR ct.normalized_phone = REGEXP_REPLACE(c.phone, \'[^0-9]\', \'\') OR RIGHT(REGEXP_REPLACE(COALESCE(ct.normalized_phone, ct.phone), \'[^0-9]\', \'\'), 10) = RIGHT(REGEXP_REPLACE(c.phone, \'[^0-9]\', \'\'), 10)) ORDER BY (ct.phone = c.phone) DESC, ct.id ASC LIMIT 1) AS profile_picture_url
             FROM chat_conversations c
             WHERE c.user_id = ? AND c.id = ? AND ' . self::customerWhere('c') . ' LIMIT 1'
        );
        $stmt->execute([$userId, $conversationId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** Latest messages, oldest first for display. */
    public function messages(int $userId, int $conversationId, int $limit = 100, int $afterId = 0, bool $ascending = false): array
    {
        $limit = max(1, min(200, $limit));
        // Media metadata: tenant-owned meta_media linked either by the
        // meta-media:<id> marker in media_url (new rows) or via the
        // inbound payload media id (rows stored before the marker).
        // file_path stays server-side; the view only turns it into a
        // signed media.php URL, never prints the raw path.
        $stmt = $this->pdo->prepare(
            "SELECT m.id, m.sender_type, m.sender_name, m.message_type, m.body, m.media_url, m.status, m.created_at,
                    mm.file_path AS media_file_path, mm.original_name AS media_original_name,
                    mm.mime_type AS media_mime, mm.file_size AS media_size, mm.expires_at AS media_expires_at,
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(im.payload, '$.media.fileName')), 'null') AS payload_media_name,
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(im.payload, '$.media.mimetype')), 'null') AS payload_media_mime,
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(im.payload, '$.media.fileLength')), 'null') AS payload_media_size,
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(im.payload, '$.media.name')), 'null') AS payload_location_name,
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(im.payload, '$.media.address')), 'null') AS payload_location_address,
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(im.payload, '$.media.latitude')), 'null') AS payload_latitude,
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(im.payload, '$.media.longitude')), 'null') AS payload_longitude
             FROM chat_messages m
             LEFT JOIN inbound_messages im ON im.user_id = m.user_id AND im.message_id = m.wa_message_id
             LEFT JOIN meta_media mm ON mm.user_id = m.user_id AND mm.id = COALESCE(
                 NULLIF(JSON_UNQUOTE(JSON_EXTRACT(im.payload, '$.media.id')), 'null'),
                 CASE WHEN m.media_url LIKE 'meta-media:%' THEN SUBSTRING(m.media_url, 12) END)
             WHERE m.user_id = ? AND m.conversation_id = ? AND m.id > ?
             ORDER BY m.id " . ($ascending ? 'ASC' : 'DESC') . " LIMIT {$limit}"
        );
        $stmt->execute([$userId, $conversationId, $afterId]);
        $rows = $stmt->fetchAll() ?: [];
        return $ascending ? $rows : array_reverse($rows);
    }

    /** First unread inbound message id (for the Unread divider). */
    public function firstUnreadId(int $userId, int $conversationId): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT id FROM chat_messages
             WHERE user_id = ? AND conversation_id = ? AND sender_type = 'contact' AND status = 'received'
             ORDER BY id ASC LIMIT 1"
        );
        $stmt->execute([$userId, $conversationId]);
        return (int) ($stmt->fetchColumn() ?: 0);
    }


    /** Recent delivery statuses for realtime tick updates. */
    public function messageStatuses(int $userId, int $conversationId, int $limit = 50): array
    {
        $limit = max(1, min(100, $limit));
        $stmt = $this->pdo->prepare(
            "SELECT id, status FROM chat_messages
             WHERE user_id = ? AND conversation_id = ? AND sender_type IN ('agent','bot')
             ORDER BY id DESC LIMIT {$limit}"
        );
        $stmt->execute([$userId, $conversationId]);
        return $stmt->fetchAll() ?: [];
    }

    /** Real activity summary for details panel; tenant-scoped. */
    public function activity(int $userId, int $conversationId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) AS total_messages,
                    COALESCE(SUM(sender_type = 'contact'),0) AS inbound_count,
                    COALESCE(SUM(sender_type IN ('agent','bot')),0) AS outbound_count,
                    MIN(created_at) AS first_at, MAX(created_at) AS last_at,
                    MAX(CASE WHEN sender_type = 'contact' THEN created_at END) AS last_inbound_at,
                    MAX(CASE WHEN sender_type IN ('agent','bot') THEN created_at END) AS last_outbound_at
             FROM chat_messages WHERE user_id = ? AND conversation_id = ?"
        );
        $stmt->execute([$userId, $conversationId]);
        return $stmt->fetch() ?: [];
    }

    public function markRead(int $userId, int $conversationId): void
    {
        $this->pdo->prepare(
            'UPDATE chat_conversations c SET c.unread_count = 0 WHERE c.user_id = ? AND c.id = ? AND ' . self::customerWhere('c')
        )->execute([$userId, $conversationId]);
    }

    private function recordHistory(
        int $userId,
        int $conversationId,
        string $eventType,
        ?string $fromValue,
        ?string $toValue,
        ?int $actorUserId,
        string $actorType = 'user'
    ): void {
        if (!in_array($eventType, ['status', 'assignment'], true)) {
            return;
        }
        if (!in_array($actorType, ['user', 'system', 'inbound'], true)) {
            $actorType = 'user';
        }
        $this->pdo->prepare(
            'INSERT INTO crm_conversation_history
             (user_id, conversation_id, event_type, from_value, to_value, actor_user_id, actor_type)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([$userId, $conversationId, $eventType, $fromValue, $toValue, $actorUserId, $actorType]);
    }

    public function setStatus(int $userId, int $conversationId, string $status, string $actorType = 'user', ?int $actorUserId = null): ?string
    {
        $normalized = self::normalizeStatus($status);
        if ($normalized === null) {
            return null;
        }
        $conv = $this->conversation($userId, $conversationId);
        if ($conv === null) {
            return null;
        }
        $oldStatus = self::normalizeStatus((string) ($conv['crm_status'] ?? 'open')) ?? 'open';
        if ($oldStatus === $normalized) {
            return $normalized;
        }
        $safeActorType = in_array($actorType, ['user', 'system', 'inbound'], true) ? $actorType : 'user';
        $actorId = ($actorUserId !== null && $actorUserId > 0) ? $actorUserId : $userId;
        $stmt = $this->pdo->prepare(
            'UPDATE chat_conversations c SET c.crm_status = ?, c.crm_status_changed_at = NOW()
             WHERE c.user_id = ? AND c.id = ? AND ' . self::customerWhere('c')
        );
        $stmt->execute([$normalized, $userId, $conversationId]);
        $this->recordHistory(
            $userId,
            $conversationId,
            'status',
            $oldStatus,
            $normalized,
            $safeActorType === 'user' ? $actorId : null,
            $safeActorType
        );
        return $normalized;
    }

    /** @param array<int,int> $allowedAssigneeIds */
    public function assign(int $userId, int $conversationId, ?int $assigneeUserId, ?int $actorUserId = null, array $allowedAssigneeIds = []): bool
    {
        // Only the tenant owner or an active member of this tenant's team
        // may be assigned. Cross-tenant, pending, deactivated, or unknown
        // IDs are rejected and never stored.
        if ($assigneeUserId !== null) {
            if ($allowedAssigneeIds !== []) {
                if (!in_array($assigneeUserId, $allowedAssigneeIds, true)) {
                    return false;
                }
            } elseif ($assigneeUserId !== $userId) {
                $allowed = false;
                if (class_exists('CrmTeamRepository') && CrmTeamRepository::tableExists($this->pdo)) {
                    $chk = $this->pdo->prepare(
                        "SELECT 1 FROM crm_team_members WHERE tenant_user_id = ? AND member_user_id = ? AND status = 'active' LIMIT 1"
                    );
                    $chk->execute([$userId, $assigneeUserId]);
                    $allowed = (bool) $chk->fetchColumn();
                }
                if (!$allowed) {
                    return false;
                }
            }
        }
        $conv = $this->conversation($userId, $conversationId);
        if ($conv === null) {
            return false;
        }
        $oldAssignee = $conv['crm_assignee_user_id'] !== null && (int) $conv['crm_assignee_user_id'] > 0
            ? (int) $conv['crm_assignee_user_id']
            : null;
        if ($oldAssignee === $assigneeUserId) {
            return true;
        }
        $stmt = $this->pdo->prepare(
            'UPDATE chat_conversations c SET c.crm_assignee_user_id = ? WHERE c.user_id = ? AND c.id = ? AND ' . self::customerWhere('c')
        );
        $stmt->execute([$assigneeUserId, $userId, $conversationId]);
        $actorId = ($actorUserId !== null && $actorUserId > 0) ? $actorUserId : $userId;
        $this->recordHistory(
            $userId,
            $conversationId,
            'assignment',
            $oldAssignee !== null ? (string) $oldAssignee : null,
            $assigneeUserId !== null ? (string) $assigneeUserId : null,
            $actorId,
            'user'
        );
        return true;
    }

    /** @return array<int,array> */
    public function historyForConversation(int $userId, int $conversationId, int $limit = 30): array
    {
        $limit = max(1, min(100, $limit));
        $stmt = $this->pdo->prepare(
            "SELECT id, user_id, conversation_id, event_type, from_value, to_value, actor_user_id, actor_type, created_at
             FROM crm_conversation_history
             WHERE user_id = ? AND conversation_id = ?
             ORDER BY id DESC LIMIT {$limit}"
        );
        $stmt->execute([$userId, $conversationId]);
        return $stmt->fetchAll() ?: [];
    }

    public function tagsForPhone(int $userId, string $phone): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT t.id, t.name, t.color FROM crm_contact_tags x
             JOIN crm_tags t ON t.id = x.tag_id AND t.user_id = x.user_id
             WHERE x.user_id = ? AND x.phone = ? ORDER BY t.name ASC'
        );
        $stmt->execute([$userId, $phone]);
        return $stmt->fetchAll() ?: [];
    }

    public function addTag(int $userId, string $phone, string $name): ?array
    {
        $name = self::normalizeTagName($name);
        if ($name === '' || $phone === '') {
            return null;
        }
        $this->pdo->prepare(
            'INSERT INTO crm_tags (user_id, name) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)'
        )->execute([$userId, $name]);
        $tagId = (int) $this->pdo->lastInsertId();
        if ($tagId <= 0) {
            $stmt = $this->pdo->prepare('SELECT id FROM crm_tags WHERE user_id = ? AND name = ? LIMIT 1');
            $stmt->execute([$userId, $name]);
            $tagId = (int) ($stmt->fetchColumn() ?: 0);
        }
        if ($tagId <= 0) {
            return null;
        }
        $this->pdo->prepare(
            'INSERT IGNORE INTO crm_contact_tags (user_id, phone, tag_id) VALUES (?, ?, ?)'
        )->execute([$userId, $phone, $tagId]);
        return ['id' => $tagId, 'name' => $name];
    }

    public function removeTag(int $userId, string $phone, int $tagId): void
    {
        $this->pdo->prepare(
            'DELETE FROM crm_contact_tags WHERE user_id = ? AND phone = ? AND tag_id = ?'
        )->execute([$userId, $phone, $tagId]);
    }

    public function notesForPhone(int $userId, string $phone, int $limit = 50): array
    {
        $limit = max(1, min(100, $limit));
        $stmt = $this->pdo->prepare(
            "SELECT id, body, created_by, created_at FROM crm_notes
             WHERE user_id = ? AND phone = ? ORDER BY id DESC LIMIT {$limit}"
        );
        $stmt->execute([$userId, $phone]);
        return $stmt->fetchAll() ?: [];
    }

    public function addNote(int $userId, string $phone, string $body, ?int $actorUserId = null): ?int
    {
        $body = trim($body);
        if ($body === '' || $phone === '') {
            return null;
        }
        $createdBy = ($actorUserId !== null && $actorUserId > 0) ? $actorUserId : $userId;
        $this->pdo->prepare(
            'INSERT INTO crm_notes (user_id, phone, body, created_by) VALUES (?, ?, ?, ?)'
        )->execute([$userId, $phone, mb_substr($body, 0, 2000), $createdBy]);
        return (int) $this->pdo->lastInsertId();
    }

    public function deleteNote(int $userId, int $noteId, ?string $phone = null): void
    {
        if ($phone !== null) {
            if ($phone === '') {
                return;
            }
            $this->pdo->prepare('DELETE FROM crm_notes WHERE user_id = ? AND phone = ? AND id = ?')
                ->execute([$userId, $phone, $noteId]);
            return;
        }
        $this->pdo->prepare('DELETE FROM crm_notes WHERE user_id = ? AND id = ?')
            ->execute([$userId, $noteId]);
    }

    public function unreadTotal(int $userId, ?int $viewerUserId = null, string $viewerRole = 'owner'): int
    {
        $where = 'c.user_id = ? AND ' . self::customerWhere('c');
        $params = [$userId];
        if (strtolower(trim($viewerRole)) === 'agent') {
            $effectiveViewerId = ($viewerUserId !== null && $viewerUserId > 0) ? $viewerUserId : $userId;
            $where .= ' AND c.crm_assignee_user_id = ?';
            $params[] = $effectiveViewerId;
        }
        $stmt = $this->pdo->prepare(
            "SELECT COALESCE(SUM(c.unread_count), 0) FROM chat_conversations c WHERE {$where}"
        );
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }
}
