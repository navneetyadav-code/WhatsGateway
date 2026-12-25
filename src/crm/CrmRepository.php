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

    public function __construct(private PDO $pdo)
    {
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

    /** @return array{rows: array<int,array>, total: int} */
    public function conversations(int $userId, string $search, int $page, string $filter = 'all'): array
    {
        $page = max(1, $page);
        $where = 'c.user_id = ? AND ' . self::customerWhere('c');
        $params = [$userId];
        if ($filter === 'unread') {
            $where .= ' AND c.unread_count > 0';
        } elseif ($filter === 'assigned') {
            $where .= ' AND c.crm_assignee_user_id = ?';
            $params[] = $userId;
        }
        if ($search !== '') {
            // Realtime search: name, phone, message text/preview, tags.
            // LIKE wildcards in user input are escaped, tenant + 1:1
            // customer predicates above always apply.
            $where .= " AND (c.contact_name LIKE ? ESCAPE '!' OR c.phone LIKE ? ESCAPE '!' OR ct.name LIKE ? ESCAPE '!'
                OR c.last_message LIKE ? ESCAPE '!'
                OR EXISTS (SELECT 1 FROM chat_messages sm WHERE sm.user_id = c.user_id AND sm.conversation_id = c.id AND sm.body LIKE ? ESCAPE '!')
                OR EXISTS (SELECT 1 FROM crm_contact_tags sx JOIN crm_tags st ON st.id = sx.tag_id AND st.user_id = sx.user_id
                           WHERE sx.user_id = c.user_id AND sx.phone = c.phone AND st.name LIKE ? ESCAPE '!'))";
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
            array_push($params, $like, $like, $like, $like, $like, $like);
        }
        $count = $this->pdo->prepare(
            "SELECT COUNT(*) FROM chat_conversations c
             LEFT JOIN contacts ct ON ct.user_id = c.user_id AND ct.phone = c.phone
             WHERE {$where}"
        );
        $count->execute($params);
        $total = (int) $count->fetchColumn();

        $offset = ($page - 1) * self::PAGE_SIZE;
        $stmt = $this->pdo->prepare(
            "SELECT c.id, c.phone, c.contact_name, c.last_message, c.last_message_at,
                    c.last_inbound_at, c.unread_count, c.status, c.bot_paused,
                    c.crm_assignee_user_id,
                    ct.name AS saved_name, ct.opt_in, ct.profile_picture_url,
                    (SELECT m.body FROM chat_messages m WHERE m.user_id = c.user_id AND m.conversation_id = c.id AND (TRIM(COALESCE(m.body,'')) <> '' OR COALESCE(m.media_url,'') <> '' OR COALESCE(m.message_type,'text') NOT IN ('text','')) ORDER BY m.id DESC LIMIT 1) AS latest_body,
                    (SELECT m.message_type FROM chat_messages m WHERE m.user_id = c.user_id AND m.conversation_id = c.id AND (TRIM(COALESCE(m.body,'')) <> '' OR COALESCE(m.media_url,'') <> '' OR COALESCE(m.message_type,'text') NOT IN ('text','')) ORDER BY m.id DESC LIMIT 1) AS latest_type,
                    (SELECT m.media_url FROM chat_messages m WHERE m.user_id = c.user_id AND m.conversation_id = c.id AND (TRIM(COALESCE(m.body,'')) <> '' OR COALESCE(m.media_url,'') <> '' OR COALESCE(m.message_type,'text') NOT IN ('text','')) ORDER BY m.id DESC LIMIT 1) AS latest_media_url,
                    (SELECT COUNT(*) FROM chat_messages m WHERE m.user_id = c.user_id AND m.conversation_id = c.id) AS message_count,
                    (SELECT GROUP_CONCAT(t.name ORDER BY t.name SEPARATOR ', ')
                     FROM crm_contact_tags x JOIN crm_tags t ON t.id = x.tag_id AND t.user_id = x.user_id
                     WHERE x.user_id = c.user_id AND x.phone = c.phone) AS tag_names
             FROM chat_conversations c
             LEFT JOIN contacts ct ON ct.user_id = c.user_id AND ct.phone = c.phone
             WHERE {$where}
             ORDER BY c.is_pinned DESC, c.last_message_at DESC, c.id DESC
             LIMIT " . self::PAGE_SIZE . " OFFSET {$offset}"
        );
        $stmt->execute($params);
        return ['rows' => $stmt->fetchAll() ?: [], 'total' => $total];
    }

    public function conversation(int $userId, int $conversationId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT c.*, ct.name AS saved_name, ct.opt_in, ct.notes AS contact_notes,
                    ct.profile_picture_url
             FROM chat_conversations c
             LEFT JOIN contacts ct ON ct.user_id = c.user_id AND ct.phone = c.phone
             WHERE c.user_id = ? AND c.id = ? AND ' . self::customerWhere('c') . ' LIMIT 1'
        );
        $stmt->execute([$userId, $conversationId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** Latest messages, oldest first for display. */
    public function messages(int $userId, int $conversationId, int $limit = 100): array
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
             WHERE m.user_id = ? AND m.conversation_id = ?
             ORDER BY m.id DESC LIMIT {$limit}"
        );
        $stmt->execute([$userId, $conversationId]);
        return array_reverse($stmt->fetchAll() ?: []);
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

    public function assign(int $userId, int $conversationId, ?int $assigneeUserId): bool
    {
        // Phase 1: assignment is to the tenant owner only; team members
        // arrive in Phase 2. Anything else is rejected, never stored.
        if ($assigneeUserId !== null && $assigneeUserId !== $userId) {
            return false;
        }
        $stmt = $this->pdo->prepare(
            'UPDATE chat_conversations c SET c.crm_assignee_user_id = ? WHERE c.user_id = ? AND c.id = ? AND ' . self::customerWhere('c')
        );
        $stmt->execute([$assigneeUserId, $userId, $conversationId]);
        return $stmt->rowCount() > 0 || $this->conversation($userId, $conversationId) !== null;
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

    public function addNote(int $userId, string $phone, string $body): ?int
    {
        $body = trim($body);
        if ($body === '' || $phone === '') {
            return null;
        }
        $this->pdo->prepare(
            'INSERT INTO crm_notes (user_id, phone, body, created_by) VALUES (?, ?, ?, ?)'
        )->execute([$userId, $phone, mb_substr($body, 0, 2000), $userId]);
        return (int) $this->pdo->lastInsertId();
    }

    public function deleteNote(int $userId, int $noteId): void
    {
        $this->pdo->prepare('DELETE FROM crm_notes WHERE user_id = ? AND id = ?')
            ->execute([$userId, $noteId]);
    }

    public function unreadTotal(int $userId): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COALESCE(SUM(c.unread_count), 0) FROM chat_conversations c WHERE c.user_id = ? AND ' . self::customerWhere('c')
        );
        $stmt->execute([$userId]);
        return (int) $stmt->fetchColumn();
    }
}
