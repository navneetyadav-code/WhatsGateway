<?php

declare(strict_types=1);

/**
 * CRM Tasks repository (Phase 3 step 1).
 *
 * Every query is strictly scoped by user_id (tenant workspace owner ID).
 * Role scoping:
 *  - owner / supervisor: view and manage all tasks in the tenant workspace.
 *  - agent:              view and manage only tasks assigned to or created by themselves.
 *                        Cannot reassign tasks to other team members.
 *  - unknown/empty role: fail-closed (no access).
 *
 * All queries use prepared statements only. Compatible with MySQL/MariaDB and SQLite.
 */
final class CrmTasksRepository
{
    public const PRIORITIES = ['low', 'normal', 'high'];
    public const STATUSES = ['open', 'done'];
    public const STATUS_FILTERS = ['all', 'open', 'done', 'overdue'];

    /** @var array<int, bool> */
    private static array $tableExistsCache = [];

    public function __construct(private PDO $pdo)
    {
    }

    public static function resetCache(): void
    {
        self::$tableExistsCache = [];
    }

    public static function tableExists(PDO $pdo): bool
    {
        $key = spl_object_id($pdo);
        if (array_key_exists($key, self::$tableExistsCache)) {
            return self::$tableExistsCache[$key];
        }
        try {
            $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $stmt = $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'crm_tasks'");
            } else {
                $stmt = $pdo->prepare(
                    'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
                );
                $stmt->execute(['crm_tasks']);
            }
            self::$tableExistsCache[$key] = ((int) $stmt->fetchColumn()) > 0;
        } catch (Throwable) {
            self::$tableExistsCache[$key] = false;
        }
        return self::$tableExistsCache[$key];
    }

    public static function normalizePriority(?string $priority): ?string
    {
        $p = strtolower(trim((string) $priority));
        return in_array($p, self::PRIORITIES, true) ? $p : null;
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

    public static function priorityLabel(string $priority): string
    {
        return match (strtolower(trim($priority))) {
            'high' => 'High',
            'low' => 'Low',
            default => 'Normal',
        };
    }

    public static function statusLabel(string $status): string
    {
        return strtolower(trim($status)) === 'done' ? 'Done' : 'Open';
    }

    public static function normalizeDate(?string $date): ?string
    {
        $d = trim((string) $date);
        if ($d === '') {
            return null;
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) !== 1) {
            throw new InvalidArgumentException('Due date must use YYYY-MM-DD format.');
        }
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new InvalidArgumentException('Due date is not a valid calendar date.');
        }
        return $d;
    }

    /** @param array<string, mixed> $task */
    public static function isOverdue(array $task, ?string $today = null): bool
    {
        $status = strtolower(trim((string) ($task['status'] ?? 'open')));
        if ($status !== 'open') {
            return false;
        }
        $due = trim((string) ($task['due_date'] ?? ''));
        if ($due === '') {
            return false;
        }
        $ref = ($today !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $today) === 1)
            ? $today
            : date('Y-m-d');
        return $due < $ref;
    }

    public static function normalizeRole(?string $role): ?string
    {
        if (class_exists('CrmPermissions')) {
            return CrmPermissions::normalizeRole($role);
        }
        $r = strtolower(trim((string) $role));
        return in_array($r, ['owner', 'supervisor', 'agent'], true) ? $r : null;
    }

    public static function canViewAll(string $role): bool
    {
        $r = self::normalizeRole($role);
        return $r === 'owner' || $r === 'supervisor';
    }

    public static function canAssign(string $role): bool
    {
        return self::canViewAll($role);
    }

    /** @param array<string, mixed> $task */
    public static function canAccessTask(string $role, int $actorUserId, array $task): bool
    {
        $r = self::normalizeRole($role);
        if ($r === 'owner' || $r === 'supervisor') {
            return true;
        }
        if ($r === 'agent') {
            if ($actorUserId <= 0) {
                return false;
            }
            $assigneeId = isset($task['assignee_user_id']) && $task['assignee_user_id'] !== null
                ? (int) $task['assignee_user_id']
                : null;
            $createdBy = isset($task['created_by']) && $task['created_by'] !== null
                ? (int) $task['created_by']
                : null;
            return ($assigneeId !== null && $assigneeId === $actorUserId)
                || ($createdBy !== null && $createdBy === $actorUserId);
        }
        return false;
    }

    /**
     * List tasks scoped by tenant and actor role.
     *
     * Supported filters: status (all/open/done/overdue), priority, assignee_user_id,
     * deal_id, contact_phone, search.
     *
     * @param array<string, mixed> $filters
     * @return array<int, array<string, mixed>>
     */
    public function listTasks(
        int $tenantUserId,
        int $actorUserId,
        string $role,
        array $filters = [],
        ?string $today = null
    ): array {
        $normRole = self::normalizeRole($role);
        if ($tenantUserId <= 0 || $normRole === null || !self::tableExists($this->pdo)) {
            return [];
        }

        $refToday = $this->resolveToday($today);
        $hasDealsTable = class_exists('CrmDealsRepository') && CrmDealsRepository::tableExists($this->pdo);

        $where = ['t.user_id = ?'];
        $params = [$tenantUserId];

        if ($normRole === 'agent') {
            if ($actorUserId <= 0) {
                return [];
            }
            $where[] = '(t.assignee_user_id = ? OR t.created_by = ?)';
            $params[] = $actorUserId;
            $params[] = $actorUserId;
        }

        $statusFilter = self::normalizeStatusFilter(isset($filters['status']) ? (string) $filters['status'] : null);
        if ($statusFilter === 'open') {
            $where[] = "t.status = 'open'";
        } elseif ($statusFilter === 'done') {
            $where[] = "t.status = 'done'";
        } elseif ($statusFilter === 'overdue') {
            $where[] = "t.status = 'open' AND t.due_date IS NOT NULL AND t.due_date < ?";
            $params[] = $refToday;
        }

        $priorityFilter = self::normalizePriority(isset($filters['priority']) ? (string) $filters['priority'] : null);
        if ($priorityFilter !== null) {
            $where[] = 't.priority = ?';
            $params[] = $priorityFilter;
        }

        if (isset($filters['deal_id']) && is_numeric($filters['deal_id']) && (int) $filters['deal_id'] > 0) {
            $where[] = 't.deal_id = ?';
            $params[] = (int) $filters['deal_id'];
        }

        $phoneFilter = trim((string) ($filters['contact_phone'] ?? ''));
        if ($phoneFilter !== '') {
            $where[] = 't.contact_phone = ?';
            $params[] = $phoneFilter;
        }

        if ($normRole !== 'agent' && isset($filters['assignee_user_id']) && $filters['assignee_user_id'] !== '' && $filters['assignee_user_id'] !== 'all') {
            if ($filters['assignee_user_id'] === 'unassigned') {
                $where[] = 't.assignee_user_id IS NULL';
            } elseif (is_numeric($filters['assignee_user_id']) && (int) $filters['assignee_user_id'] > 0) {
                $where[] = 't.assignee_user_id = ?';
                $params[] = (int) $filters['assignee_user_id'];
            }
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search));
            $like = '%' . $escaped . '%';
            if ($hasDealsTable) {
                $where[] = "(LOWER(t.title) LIKE ? ESCAPE '!'
                    OR LOWER(COALESCE(t.notes, '')) LIKE ? ESCAPE '!'
                    OR LOWER(COALESCE(t.contact_phone, '')) LIKE ? ESCAPE '!'
                    OR LOWER(COALESCE(d.title, '')) LIKE ? ESCAPE '!')";
                array_push($params, $like, $like, $like, $like);
            } else {
                $where[] = "(LOWER(t.title) LIKE ? ESCAPE '!'
                    OR LOWER(COALESCE(t.notes, '')) LIKE ? ESCAPE '!'
                    OR LOWER(COALESCE(t.contact_phone, '')) LIKE ? ESCAPE '!')";
                array_push($params, $like, $like, $like);
            }
        }

        $dealSelect = $hasDealsTable
            ? ', d.title AS deal_title, d.stage AS deal_stage'
            : ', NULL AS deal_title, NULL AS deal_stage';
        $dealJoin = $hasDealsTable
            ? 'LEFT JOIN crm_deals d ON d.id = t.deal_id AND d.user_id = t.user_id'
            : '';

        // ORDER BY params come after WHERE params in prepared execution.
        $orderParams = [$refToday];
        $sql = "SELECT t.id, t.user_id, t.deal_id, t.title, t.contact_phone, t.due_date,
                       t.priority, t.status, t.assignee_user_id, t.created_by, t.notes,
                       t.completed_at, t.created_at, t.updated_at{$dealSelect}
                FROM crm_tasks t
                {$dealJoin}
                WHERE " . implode(' AND ', $where) . "
                ORDER BY
                    CASE WHEN t.status = 'open' THEN 0 ELSE 1 END ASC,
                    CASE WHEN t.status = 'open' AND t.due_date IS NOT NULL AND t.due_date < ? THEN 0 ELSE 1 END ASC,
                    CASE WHEN t.due_date IS NULL THEN 1 ELSE 0 END ASC,
                    t.due_date ASC,
                    CASE t.priority WHEN 'high' THEN 0 WHEN 'normal' THEN 1 ELSE 2 END ASC,
                    t.id DESC";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([...$params, ...$orderParams]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return array_map(fn (array $row): array => $this->formatRow($row, $refToday), $rows);
    }

    /**
     * Summary counts for the Tasks page cards.
     *
     * @return array{total:int,open:int,done:int,overdue:int,due_today:int,high_open:int}
     */
    public function stats(int $tenantUserId, int $actorUserId, string $role, ?string $today = null): array
    {
        $refToday = $this->resolveToday($today);
        $tasks = $this->listTasks($tenantUserId, $actorUserId, $role, [], $refToday);
        $stats = [
            'total' => 0,
            'open' => 0,
            'done' => 0,
            'overdue' => 0,
            'due_today' => 0,
            'high_open' => 0,
        ];
        foreach ($tasks as $t) {
            $stats['total']++;
            if ($t['status'] === 'done') {
                $stats['done']++;
                continue;
            }
            $stats['open']++;
            if (!empty($t['is_overdue'])) {
                $stats['overdue']++;
            }
            if (($t['due_date'] ?? '') === $refToday) {
                $stats['due_today']++;
            }
            if (($t['priority'] ?? '') === 'high') {
                $stats['high_open']++;
            }
        }
        return $stats;
    }

    /** @return array<string, mixed>|null */
    public function getTask(
        int $tenantUserId,
        int $taskId,
        int $actorUserId,
        string $role,
        ?string $today = null
    ): ?array {
        $normRole = self::normalizeRole($role);
        if ($tenantUserId <= 0 || $taskId <= 0 || $normRole === null || !self::tableExists($this->pdo)) {
            return null;
        }
        $hasDealsTable = class_exists('CrmDealsRepository') && CrmDealsRepository::tableExists($this->pdo);
        $dealSelect = $hasDealsTable
            ? ', d.title AS deal_title, d.stage AS deal_stage'
            : ', NULL AS deal_title, NULL AS deal_stage';
        $dealJoin = $hasDealsTable
            ? 'LEFT JOIN crm_deals d ON d.id = t.deal_id AND d.user_id = t.user_id'
            : '';

        $stmt = $this->pdo->prepare(
            "SELECT t.id, t.user_id, t.deal_id, t.title, t.contact_phone, t.due_date,
                    t.priority, t.status, t.assignee_user_id, t.created_by, t.notes,
                    t.completed_at, t.created_at, t.updated_at{$dealSelect}
             FROM crm_tasks t
             {$dealJoin}
             WHERE t.user_id = ? AND t.id = ?
             LIMIT 1"
        );
        $stmt->execute([$tenantUserId, $taskId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        if (!self::canAccessTask($normRole, $actorUserId, $row)) {
            return null;
        }
        return $this->formatRow($row, $this->resolveToday($today));
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function createTask(
        int $tenantUserId,
        int $actorUserId,
        string $role,
        array $data,
        ?string $today = null
    ): array {
        $normRole = self::normalizeRole($role);
        if ($normRole === null) {
            throw new RuntimeException('You do not have permission to create tasks.');
        }
        if ($tenantUserId <= 0 || $actorUserId <= 0) {
            throw new InvalidArgumentException('Invalid workspace or actor.');
        }
        if (!self::tableExists($this->pdo)) {
            throw new RuntimeException('Tasks are not available yet. Run database migration 064_crm_sales.sql.');
        }

        $title = $this->cleanTitle((string) ($data['title'] ?? ''));
        $dealId = $this->resolveDealId($tenantUserId, $actorUserId, $normRole, $data['deal_id'] ?? null);
        $contactPhone = $this->cleanOptionalString($data['contact_phone'] ?? null, 80);
        $dueDate = self::normalizeDate(isset($data['due_date']) ? (string) $data['due_date'] : null);
        $rawPriority = isset($data['priority']) && trim((string) $data['priority']) !== '' ? (string) $data['priority'] : 'normal';
        $priority = self::normalizePriority($rawPriority);
        if ($priority === null) {
            throw new InvalidArgumentException('Choose a valid priority: Low, Normal, or High.');
        }
        $rawStatus = isset($data['status']) && trim((string) $data['status']) !== '' ? (string) $data['status'] : 'open';
        $status = self::normalizeStatus($rawStatus);
        if ($status === null) {
            throw new InvalidArgumentException('Choose a valid status: Open or Done.');
        }
        $notes = $this->cleanOptionalString($data['notes'] ?? null, 4000);

        if ($normRole === 'agent') {
            $assigneeId = $actorUserId;
        } else {
            $assigneeId = $this->resolveAssigneeId($tenantUserId, $data['assignee_user_id'] ?? null);
        }

        $nowExpr = $this->nowExpr();
        $completedSql = $status === 'done' ? $nowExpr : 'NULL';

        $stmt = $this->pdo->prepare(
            "INSERT INTO crm_tasks
             (user_id, deal_id, title, contact_phone, due_date, priority, status,
              assignee_user_id, created_by, notes, completed_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, {$completedSql})"
        );
        $stmt->execute([
            $tenantUserId,
            $dealId,
            $title,
            $contactPhone,
            $dueDate,
            $priority,
            $status,
            $assigneeId,
            $actorUserId,
            $notes,
        ]);

        $id = (int) $this->pdo->lastInsertId();
        return $this->getTask($tenantUserId, $id, $actorUserId, $normRole, $today)
            ?? throw new RuntimeException('Failed to load created task.');
    }

    /**
     * Update a task. Returns null if not found or inaccessible to the actor.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>|null
     */
    public function updateTask(
        int $tenantUserId,
        int $taskId,
        int $actorUserId,
        string $role,
        array $data,
        ?string $today = null
    ): ?array {
        $normRole = self::normalizeRole($role);
        if ($normRole === null) {
            return null;
        }
        $existing = $this->getTask($tenantUserId, $taskId, $actorUserId, $normRole, $today);
        if ($existing === null) {
            return null;
        }

        $title = array_key_exists('title', $data)
            ? $this->cleanTitle((string) $data['title'])
            : (string) $existing['title'];
        $dealId = array_key_exists('deal_id', $data)
            ? $this->resolveDealId($tenantUserId, $actorUserId, $normRole, $data['deal_id'])
            : $existing['deal_id'];
        $contactPhone = array_key_exists('contact_phone', $data)
            ? $this->cleanOptionalString($data['contact_phone'], 80)
            : $existing['contact_phone'];
        $dueDate = array_key_exists('due_date', $data)
            ? self::normalizeDate((string) ($data['due_date'] ?? ''))
            : $existing['due_date'];

        $priority = (string) $existing['priority'];
        if (array_key_exists('priority', $data) && trim((string) $data['priority']) !== '') {
            $parsedPriority = self::normalizePriority((string) $data['priority']);
            if ($parsedPriority === null) {
                throw new InvalidArgumentException('Choose a valid priority: Low, Normal, or High.');
            }
            $priority = $parsedPriority;
        }

        $status = (string) $existing['status'];
        if (array_key_exists('status', $data) && trim((string) $data['status']) !== '') {
            $parsedStatus = self::normalizeStatus((string) $data['status']);
            if ($parsedStatus === null) {
                throw new InvalidArgumentException('Choose a valid status: Open or Done.');
            }
            $status = $parsedStatus;
        }

        $notes = array_key_exists('notes', $data)
            ? $this->cleanOptionalString($data['notes'], 4000)
            : $existing['notes'];

        $assigneeId = $existing['assignee_user_id'];
        if ($normRole !== 'agent' && array_key_exists('assignee_user_id', $data)) {
            $assigneeId = $this->resolveAssigneeId($tenantUserId, $data['assignee_user_id']);
        }

        $wasDone = ($existing['status'] === 'done');
        $isDone = ($status === 'done');
        $nowExpr = $this->nowExpr();
        if ($isDone && !$wasDone) {
            $completedSet = "completed_at = {$nowExpr}";
        } elseif (!$isDone) {
            $completedSet = 'completed_at = NULL';
        } else {
            $completedSet = 'completed_at = completed_at';
        }

        $this->pdo->prepare(
            "UPDATE crm_tasks
             SET deal_id = ?, title = ?, contact_phone = ?, due_date = ?, priority = ?,
                 status = ?, assignee_user_id = ?, notes = ?, {$completedSet}
             WHERE user_id = ? AND id = ?"
        )->execute([
            $dealId,
            $title,
            $contactPhone,
            $dueDate,
            $priority,
            $status,
            $assigneeId,
            $notes,
            $tenantUserId,
            $taskId,
        ]);

        return $this->getTask($tenantUserId, $taskId, $actorUserId, $normRole, $today);
    }

    /** Mark a task open or done. */
    public function setStatus(
        int $tenantUserId,
        int $taskId,
        string $status,
        int $actorUserId,
        string $role,
        ?string $today = null
    ): ?array {
        $parsed = self::normalizeStatus($status);
        if ($parsed === null) {
            throw new InvalidArgumentException('Choose a valid status: Open or Done.');
        }
        return $this->updateTask($tenantUserId, $taskId, $actorUserId, $role, ['status' => $parsed], $today);
    }

    /** Delete a task (returns deleted row snapshot, or null if missing/forbidden). */
    public function deleteTask(int $tenantUserId, int $taskId, int $actorUserId, string $role): ?array
    {
        $normRole = self::normalizeRole($role);
        if ($normRole === null) {
            return null;
        }
        $existing = $this->getTask($tenantUserId, $taskId, $actorUserId, $normRole);
        if ($existing === null) {
            return null;
        }
        $this->pdo->prepare('DELETE FROM crm_tasks WHERE user_id = ? AND id = ?')
            ->execute([$tenantUserId, $taskId]);
        return $existing;
    }

    private function resolveToday(?string $today): string
    {
        if ($today !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $today) === 1) {
            return $today;
        }
        return date('Y-m-d');
    }

    private function nowExpr(): string
    {
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        return $driver === 'sqlite' ? "datetime('now')" : 'NOW()';
    }

    private function cleanTitle(string $raw): string
    {
        $title = trim(preg_replace('/\s+/', ' ', $raw) ?? '');
        if ($title === '') {
            throw new InvalidArgumentException('Task title is required.');
        }
        return mb_substr($title, 0, 200);
    }

    private function cleanOptionalString(mixed $raw, int $maxLen): ?string
    {
        if ($raw === null) {
            return null;
        }
        $s = trim((string) $raw);
        if ($s === '') {
            return null;
        }
        return mb_substr($s, 0, $maxLen);
    }

    private function resolveDealId(int $tenantUserId, int $actorUserId, string $role, mixed $raw): ?int
    {
        if ($raw === null || trim((string) $raw) === '' || (string) $raw === '0') {
            return null;
        }
        if (!is_numeric($raw) || (int) $raw <= 0) {
            throw new InvalidArgumentException('Invalid linked deal.');
        }
        $dealId = (int) $raw;
        if (!class_exists('CrmDealsRepository') || !CrmDealsRepository::tableExists($this->pdo)) {
            throw new InvalidArgumentException('Deals table is not available.');
        }
        $dealsRepo = new CrmDealsRepository($this->pdo);
        $deal = $dealsRepo->getDeal($tenantUserId, $dealId, $actorUserId, $role);
        if ($deal === null) {
            throw new InvalidArgumentException('Selected deal was not found or is not accessible.');
        }
        return $dealId;
    }

    private function resolveAssigneeId(int $tenantUserId, mixed $raw): ?int
    {
        if ($raw === null || trim((string) $raw) === '' || (string) $raw === '0') {
            return null;
        }
        if (!is_numeric($raw)) {
            throw new InvalidArgumentException('Invalid assignee.');
        }
        $candidate = (int) $raw;
        if ($candidate <= 0) {
            return null;
        }
        if ($candidate === $tenantUserId) {
            return $candidate;
        }
        if (class_exists('CrmTeamRepository') && CrmTeamRepository::tableExists($this->pdo)) {
            $stmt = $this->pdo->prepare(
                "SELECT 1 FROM crm_team_members WHERE tenant_user_id = ? AND member_user_id = ? AND status = 'active' LIMIT 1"
            );
            $stmt->execute([$tenantUserId, $candidate]);
            if ($stmt->fetchColumn()) {
                return $candidate;
            }
            throw new InvalidArgumentException('Selected assignee is not an active member of this workspace.');
        }
        throw new InvalidArgumentException('Selected assignee is not valid for this workspace.');
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatRow(array $row, string $today): array
    {
        $priority = strtolower((string) ($row['priority'] ?? 'normal'));
        $status = strtolower((string) ($row['status'] ?? 'open'));
        $dueDate = isset($row['due_date']) && $row['due_date'] !== '' ? (string) $row['due_date'] : null;
        $formatted = [
            'id' => (int) ($row['id'] ?? 0),
            'user_id' => (int) ($row['user_id'] ?? 0),
            'deal_id' => isset($row['deal_id']) && $row['deal_id'] !== null ? (int) $row['deal_id'] : null,
            'deal_title' => isset($row['deal_title']) && $row['deal_title'] !== '' ? (string) $row['deal_title'] : null,
            'deal_stage' => isset($row['deal_stage']) && $row['deal_stage'] !== '' ? (string) $row['deal_stage'] : null,
            'title' => (string) ($row['title'] ?? ''),
            'contact_phone' => isset($row['contact_phone']) && $row['contact_phone'] !== '' ? (string) $row['contact_phone'] : null,
            'due_date' => $dueDate,
            'priority' => $priority,
            'priority_label' => self::priorityLabel($priority),
            'status' => $status,
            'status_label' => self::statusLabel($status),
            'assignee_user_id' => isset($row['assignee_user_id']) && $row['assignee_user_id'] !== null ? (int) $row['assignee_user_id'] : null,
            'created_by' => isset($row['created_by']) && $row['created_by'] !== null ? (int) $row['created_by'] : null,
            'notes' => isset($row['notes']) && $row['notes'] !== '' ? (string) $row['notes'] : null,
            'completed_at' => $row['completed_at'] ?? null,
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
        $formatted['is_overdue'] = self::isOverdue($formatted, $today);
        return $formatted;
    }
}
