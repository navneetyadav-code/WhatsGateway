<?php

declare(strict_types=1);

/**
 * CRM Round-Robin Assignment repository (Phase 3 step 2).
 *
 * Manages tenant-scoped round-robin settings (`crm_assignment_settings`),
 * deterministic rotation over eligible assignees, and atomic conversation
 * assignment with history logging.
 *
 * Schema note:
 *  - `chat_conversations` stores the assignee in `crm_assignee_user_id`
 *    (from migrations/059_crm_phase1.sql).
 *
 * Eligible assignee pool policy:
 *  1. Active `crm_team_members` with role = 'agent' (frontline inbox queue).
 *  2. If there are NO active agents, fall back to active `crm_team_members`
 *     with role = 'supervisor'.
 *  3. If there are NO active agents or supervisors (or `crm_team_members` is
 *     not migrated yet), fall back to the implicit primary workspace owner
 *     (`tenant_user_id`).
 *
 * Rotation is deterministic: eligible user IDs are deduplicated and sorted
 * ascending by `member_user_id`. The next assignee is the smallest ID strictly
 * greater than `last_assigned_member_user_id`, wrapping around to the first ID.
 * If the previously assigned member was removed/deactivated, rotation continues
 * cleanly without getting stuck.
 *
 * Roles (fail-closed):
 *  - owner / supervisor: may view settings, toggle round-robin, and run assign.
 *  - agent / unknown:    denied (read returns safe defaults; writes throw).
 *
 * Concurrency:
 *  - Pointer read + advance + conversation assignment execute inside a single
 *    database transaction. On MySQL/MariaDB, `SELECT ... FOR UPDATE` locks the
 *    settings and conversation rows; SQLite omits `FOR UPDATE` and relies on
 *    SQLite write serialization.
 */
final class CrmRoundRobinRepository
{
    /** @var array<string, bool> */
    private static array $tableExistsCache = [];

    public function __construct(private PDO $pdo)
    {
    }

    public static function resetCache(): void
    {
        self::$tableExistsCache = [];
    }

    private static function hasTable(PDO $pdo, string $tableName): bool
    {
        $key = spl_object_id($pdo) . ':' . $tableName;
        if (array_key_exists($key, self::$tableExistsCache)) {
            return self::$tableExistsCache[$key];
        }
        try {
            $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?");
                $stmt->execute([$tableName]);
            } else {
                $stmt = $pdo->prepare(
                    'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
                );
                $stmt->execute([$tableName]);
            }
            self::$tableExistsCache[$key] = ((int) $stmt->fetchColumn()) > 0;
        } catch (Throwable) {
            self::$tableExistsCache[$key] = false;
        }
        return self::$tableExistsCache[$key];
    }

    public static function tableExists(PDO $pdo): bool
    {
        return self::hasTable($pdo, 'crm_assignment_settings');
    }

    public static function teamTableExists(PDO $pdo): bool
    {
        return self::hasTable($pdo, 'crm_team_members');
    }

    public static function conversationsTableExists(PDO $pdo): bool
    {
        return self::hasTable($pdo, 'chat_conversations');
    }

    public static function historyTableExists(PDO $pdo): bool
    {
        return self::hasTable($pdo, 'crm_conversation_history');
    }

    private static function normalizeRole(?string $role): ?string
    {
        if (class_exists('CrmPermissions')) {
            return CrmPermissions::normalizeRole($role);
        }
        $r = strtolower(trim((string) $role));
        return in_array($r, ['owner', 'supervisor', 'agent'], true) ? $r : null;
    }

    public static function canManage(string $role): bool
    {
        $r = self::normalizeRole($role);
        return $r === 'owner' || $r === 'supervisor';
    }

    public static function canAssign(string $role): bool
    {
        return self::canManage($role);
    }

    private function isSqlite(): bool
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    }

    private function nowExpr(): string
    {
        return $this->isSqlite() ? "datetime('now')" : 'NOW()';
    }

    private function forUpdateClause(): string
    {
        return $this->isSqlite() ? '' : ' FOR UPDATE';
    }

    /**
     * Pure deterministic rotation step over a pool of member user IDs.
     *
     * @param array<int, int> $userIds
     */
    public static function computeNextFromPool(array $userIds, ?int $lastAssignedId): ?int
    {
        $pool = [];
        foreach ($userIds as $id) {
            $n = (int) $id;
            if ($n > 0) {
                $pool[$n] = $n;
            }
        }
        if ($pool === []) {
            return null;
        }
        $sorted = array_values($pool);
        sort($sorted, SORT_NUMERIC);

        if ($lastAssignedId === null || $lastAssignedId <= 0) {
            return $sorted[0];
        }
        foreach ($sorted as $candidate) {
            if ($candidate > $lastAssignedId) {
                return $candidate;
            }
        }
        return $sorted[0];
    }

    /**
     * Fetch tenant round-robin settings. Always returns a normalized array.
     *
     * @return array{user_id:int,round_robin_enabled:bool,last_assigned_member_user_id:?int,updated_at:?string,table_ready:bool}
     */
    public function getSettings(int $tenantUserId): array
    {
        $ready = self::tableExists($this->pdo);
        $default = [
            'user_id' => $tenantUserId,
            'round_robin_enabled' => false,
            'last_assigned_member_user_id' => null,
            'updated_at' => null,
            'table_ready' => $ready,
        ];
        if ($tenantUserId <= 0 || !$ready) {
            return $default;
        }
        $stmt = $this->pdo->prepare(
            'SELECT user_id, round_robin_enabled, last_assigned_member_user_id, updated_at
             FROM crm_assignment_settings
             WHERE user_id = ?
             LIMIT 1'
        );
        $stmt->execute([$tenantUserId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return $default;
        }
        $lastId = isset($row['last_assigned_member_user_id']) && $row['last_assigned_member_user_id'] !== null
            ? (int) $row['last_assigned_member_user_id']
            : null;
        if ($lastId !== null && $lastId <= 0) {
            $lastId = null;
        }
        return [
            'user_id' => (int) $row['user_id'],
            'round_robin_enabled' => ((int) ($row['round_robin_enabled'] ?? 0)) === 1,
            'last_assigned_member_user_id' => $lastId,
            'updated_at' => isset($row['updated_at']) && $row['updated_at'] !== null ? (string) $row['updated_at'] : null,
            'table_ready' => true,
        ];
    }

    /**
     * Enable or disable round-robin assignment for a tenant.
     * Preserves `last_assigned_member_user_id`. Owner/supervisor only.
     *
     * @return array{user_id:int,round_robin_enabled:bool,last_assigned_member_user_id:?int,updated_at:?string,table_ready:bool}
     */
    public function updateSettings(int $tenantUserId, bool $enabled, string $actorRole): array
    {
        if (!self::canManage($actorRole)) {
            throw new RuntimeException('Only owners and supervisors can change round-robin settings.');
        }
        if ($tenantUserId <= 0) {
            throw new InvalidArgumentException('Invalid tenant workspace.');
        }
        if (!self::tableExists($this->pdo)) {
            throw new RuntimeException('Round-robin settings table is not available yet. Run migration 066_crm_round_robin.sql.');
        }
        $flag = $enabled ? 1 : 0;
        if ($this->isSqlite()) {
            $stmt = $this->pdo->prepare(
                "INSERT INTO crm_assignment_settings (user_id, round_robin_enabled, last_assigned_member_user_id, updated_at)
                 VALUES (?, ?, NULL, datetime('now'))
                 ON CONFLICT(user_id) DO UPDATE SET
                   round_robin_enabled = excluded.round_robin_enabled,
                   updated_at = datetime('now')"
            );
            $stmt->execute([$tenantUserId, $flag]);
        } else {
            $stmt = $this->pdo->prepare(
                'INSERT INTO crm_assignment_settings (user_id, round_robin_enabled, last_assigned_member_user_id, updated_at)
                 VALUES (?, ?, NULL, NOW())
                 ON DUPLICATE KEY UPDATE
                   round_robin_enabled = VALUES(round_robin_enabled),
                   updated_at = NOW()'
            );
            $stmt->execute([$tenantUserId, $flag]);
        }
        return $this->getSettings($tenantUserId);
    }

    /**
     * Resolve the ordered eligible assignee pool for a tenant.
     * Priority: active agents -> active supervisors -> implicit primary owner.
     * Sorted ascending by user_id for deterministic rotation.
     *
     * @return array{pool_type:string,user_ids:array<int,int>,members:array<int,array{user_id:int,name:string,role:string}>}
     */
    public function eligibleAssignees(int $tenantUserId): array
    {
        if ($tenantUserId <= 0) {
            return ['pool_type' => 'none', 'user_ids' => [], 'members' => []];
        }

        $agents = [];
        $supervisors = [];

        if (self::teamTableExists($this->pdo)) {
            $hasUsers = self::hasTable($this->pdo, 'users');
            if ($hasUsers) {
                $sql = "SELECT m.member_user_id, m.role, m.display_name, m.email, u.name AS user_name
                        FROM crm_team_members m
                        LEFT JOIN users u ON u.id = m.member_user_id
                        WHERE m.tenant_user_id = ?
                          AND m.status = 'active'
                          AND m.member_user_id IS NOT NULL
                          AND m.member_user_id > 0
                          AND m.role IN ('agent', 'supervisor')
                        ORDER BY m.member_user_id ASC";
            } else {
                $sql = "SELECT m.member_user_id, m.role, m.display_name, m.email, NULL AS user_name
                        FROM crm_team_members m
                        WHERE m.tenant_user_id = ?
                          AND m.status = 'active'
                          AND m.member_user_id IS NOT NULL
                          AND m.member_user_id > 0
                          AND m.role IN ('agent', 'supervisor')
                        ORDER BY m.member_user_id ASC";
            }
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([$tenantUserId]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

            foreach ($rows as $row) {
                $uid = (int) ($row['member_user_id'] ?? 0);
                if ($uid <= 0) {
                    continue;
                }
                $role = strtolower(trim((string) ($row['role'] ?? '')));
                $name = trim((string) ($row['display_name'] ?? ''));
                if ($name === '') {
                    $name = trim((string) ($row['user_name'] ?? ''));
                }
                if ($name === '') {
                    $name = trim((string) ($row['email'] ?? ''));
                }
                if ($name === '') {
                    $name = 'User #' . $uid;
                }
                $entry = ['user_id' => $uid, 'name' => $name, 'role' => $role];
                if ($role === 'agent') {
                    $agents[$uid] = $entry;
                } elseif ($role === 'supervisor') {
                    $supervisors[$uid] = $entry;
                }
            }
        }

        if ($agents !== []) {
            ksort($agents, SORT_NUMERIC);
            return [
                'pool_type' => 'agents',
                'user_ids' => array_keys($agents),
                'members' => array_values($agents),
            ];
        }
        if ($supervisors !== []) {
            ksort($supervisors, SORT_NUMERIC);
            return [
                'pool_type' => 'supervisors',
                'user_ids' => array_keys($supervisors),
                'members' => array_values($supervisors),
            ];
        }

        // Fallback: implicit primary workspace owner.
        $ownerName = 'Owner';
        if (self::hasTable($this->pdo, 'users')) {
            try {
                $stmt = $this->pdo->prepare('SELECT name, email FROM users WHERE id = ? LIMIT 1');
                $stmt->execute([$tenantUserId]);
                $ownerRow = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($ownerRow) {
                    $candidate = trim((string) ($ownerRow['name'] ?? ''));
                    if ($candidate === '') {
                        $candidate = trim((string) ($ownerRow['email'] ?? ''));
                    }
                    if ($candidate !== '') {
                        $ownerName = $candidate;
                    }
                }
            } catch (Throwable) {
                $ownerName = 'Owner';
            }
        }
        return [
            'pool_type' => 'owner',
            'user_ids' => [$tenantUserId],
            'members' => [['user_id' => $tenantUserId, 'name' => $ownerName, 'role' => 'owner']],
        ];
    }

    /**
     * Non-mutating preview of who would be assigned next.
     *
     * @return array{user_id:int,name:string,role:string,pool_type:string}|null
     */
    public function previewNextAssignee(int $tenantUserId): ?array
    {
        if ($tenantUserId <= 0) {
            return null;
        }
        $settings = $this->getSettings($tenantUserId);
        $pool = $this->eligibleAssignees($tenantUserId);
        $nextId = self::computeNextFromPool($pool['user_ids'], $settings['last_assigned_member_user_id']);
        if ($nextId === null) {
            return null;
        }
        foreach ($pool['members'] as $m) {
            if ((int) $m['user_id'] === $nextId) {
                return [
                    'user_id' => $nextId,
                    'name' => (string) $m['name'],
                    'role' => (string) $m['role'],
                    'pool_type' => (string) $pool['pool_type'],
                ];
            }
        }
        return null;
    }

    /**
     * Atomically pick the next assignee and advance `last_assigned_member_user_id`.
     * Returns null when round-robin is disabled (if $requireEnabled is true),
     * the settings table is missing, or no eligible assignee exists.
     */
    public function pickNextAssignee(int $tenantUserId, bool $requireEnabled = true): ?int
    {
        if ($tenantUserId <= 0 || !self::tableExists($this->pdo)) {
            return null;
        }

        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $row = $this->lockSettingsRow($tenantUserId, !$requireEnabled);
            if ($row === null) {
                if ($startedTx) {
                    $this->pdo->rollBack();
                }
                return null;
            }
            if ($requireEnabled && ((int) ($row['round_robin_enabled'] ?? 0)) !== 1) {
                if ($startedTx) {
                    $this->pdo->rollBack();
                }
                return null;
            }

            $lastId = isset($row['last_assigned_member_user_id']) && $row['last_assigned_member_user_id'] !== null
                ? (int) $row['last_assigned_member_user_id']
                : null;
            $pool = $this->eligibleAssignees($tenantUserId);
            $nextId = self::computeNextFromPool($pool['user_ids'], $lastId);
            if ($nextId === null) {
                if ($startedTx) {
                    $this->pdo->rollBack();
                }
                return null;
            }

            $this->advancePointer($tenantUserId, $nextId);
            if ($startedTx) {
                $this->pdo->commit();
            }
            return $nextId;
        } catch (Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Atomically pick the next eligible assignee, update
     * `chat_conversations.crm_assignee_user_id`, advance the rotation pointer,
     * and write a `crm_conversation_history` row (if the history table exists).
     *
     * Returns the assigned member user ID, or null when round-robin is disabled,
     * the settings table is missing, or no eligible assignee exists.
     */
    public function assignConversation(int $tenantUserId, int $conversationId, int $actorUserId, string $role): ?int
    {
        if (!self::canAssign($role)) {
            throw new RuntimeException('Only owners and supervisors can assign conversations via round-robin.');
        }
        if ($tenantUserId <= 0 || $conversationId <= 0) {
            throw new InvalidArgumentException('Invalid workspace or conversation ID.');
        }
        if (!self::tableExists($this->pdo) || !self::conversationsTableExists($this->pdo)) {
            return null;
        }

        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $settingsRow = $this->lockSettingsRow($tenantUserId, false);
            if ($settingsRow === null || ((int) ($settingsRow['round_robin_enabled'] ?? 0)) !== 1) {
                if ($startedTx) {
                    $this->pdo->rollBack();
                }
                return null;
            }

            // Verify conversation exists in this tenant and is a 1:1 customer chat
            // BEFORE advancing the pointer so invalid IDs never consume a turn.
            $convStmt = $this->pdo->prepare(
                'SELECT id, phone, crm_assignee_user_id
                 FROM chat_conversations
                 WHERE user_id = ? AND id = ?
                 LIMIT 1' . $this->forUpdateClause()
            );
            $convStmt->execute([$tenantUserId, $conversationId]);
            $conv = $convStmt->fetch(PDO::FETCH_ASSOC);
            if (!$conv || !self::isCustomerPhone((string) ($conv['phone'] ?? ''))) {
                throw new InvalidArgumentException('Conversation not found.');
            }

            $lastId = isset($settingsRow['last_assigned_member_user_id']) && $settingsRow['last_assigned_member_user_id'] !== null
                ? (int) $settingsRow['last_assigned_member_user_id']
                : null;
            $pool = $this->eligibleAssignees($tenantUserId);
            $nextId = self::computeNextFromPool($pool['user_ids'], $lastId);
            if ($nextId === null) {
                if ($startedTx) {
                    $this->pdo->rollBack();
                }
                return null;
            }

            $oldAssignee = isset($conv['crm_assignee_user_id']) && $conv['crm_assignee_user_id'] !== null && (int) $conv['crm_assignee_user_id'] > 0
                ? (int) $conv['crm_assignee_user_id']
                : null;

            $this->advancePointer($tenantUserId, $nextId);

            $upd = $this->pdo->prepare(
                'UPDATE chat_conversations SET crm_assignee_user_id = ? WHERE user_id = ? AND id = ?'
            );
            $upd->execute([$nextId, $tenantUserId, $conversationId]);

            if ($oldAssignee !== $nextId && self::historyTableExists($this->pdo)) {
                $actorId = $actorUserId > 0 ? $actorUserId : $tenantUserId;
                $hist = $this->pdo->prepare(
                    'INSERT INTO crm_conversation_history
                     (user_id, conversation_id, event_type, from_value, to_value, actor_user_id, actor_type)
                     VALUES (?, ?, ?, ?, ?, ?, ?)'
                );
                $hist->execute([
                    $tenantUserId,
                    $conversationId,
                    'assignment',
                    $oldAssignee !== null ? (string) $oldAssignee : null,
                    (string) $nextId,
                    $actorId,
                    'user',
                ]);
            }

            if ($startedTx) {
                $this->pdo->commit();
            }
            return $nextId;
        } catch (Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Lock and fetch the tenant settings row inside an active transaction.
     *
     * @return array<string, mixed>|null
     */
    private function lockSettingsRow(int $tenantUserId, bool $createIfMissing): ?array
    {
        if ($createIfMissing) {
            if ($this->isSqlite()) {
                $ins = $this->pdo->prepare(
                    "INSERT OR IGNORE INTO crm_assignment_settings (user_id, round_robin_enabled, last_assigned_member_user_id, updated_at)
                     VALUES (?, 0, NULL, datetime('now'))"
                );
                $ins->execute([$tenantUserId]);
            } else {
                $ins = $this->pdo->prepare(
                    'INSERT IGNORE INTO crm_assignment_settings (user_id, round_robin_enabled, last_assigned_member_user_id, updated_at)
                     VALUES (?, 0, NULL, NOW())'
                );
                $ins->execute([$tenantUserId]);
            }
        }
        $stmt = $this->pdo->prepare(
            'SELECT user_id, round_robin_enabled, last_assigned_member_user_id
             FROM crm_assignment_settings
             WHERE user_id = ?
             LIMIT 1' . $this->forUpdateClause()
        );
        $stmt->execute([$tenantUserId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private function advancePointer(int $tenantUserId, int $nextMemberUserId): void
    {
        $now = $this->nowExpr();
        $stmt = $this->pdo->prepare(
            "UPDATE crm_assignment_settings
             SET last_assigned_member_user_id = ?, updated_at = {$now}
             WHERE user_id = ?"
        );
        $stmt->execute([$nextMemberUserId, $tenantUserId]);
    }

    private static function isCustomerPhone(string $phone): bool
    {
        if (class_exists('CrmFormat')) {
            return CrmFormat::isCustomerPhone($phone);
        }
        $p = trim($phone);
        if ($p === '') {
            return false;
        }
        if (preg_match('/^\+[1-9][0-9]{6,12}$/', $p) === 1) {
            return true;
        }
        return preg_match('/^[1-9][0-9]{6,12}(@s\.whatsapp\.net)?$/', $p) === 1;
    }
}
