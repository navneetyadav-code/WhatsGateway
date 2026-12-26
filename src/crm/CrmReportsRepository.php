<?php

declare(strict_types=1);

/**
 * CRM Reporting repository (Phase 3 step 2).
 *
 * Computes tenant-scoped CRM performance metrics using SQL aggregates and
 * strict role scoping (fail-closed on empty/unknown roles):
 *  - owner / supervisor: full workspace metrics and per-agent breakdown.
 *  - agent:              strictly own assigned conversations, own row in
 *                        agent performance, and own assigned/created deals.
 *
 * Schema-grounded & migration-safe:
 *  - Uses `chat_conversations.crm_assignee_user_id` (059), `crm_status` (061),
 *    `crm_priority` (063), `chat_messages` (005), `crm_conversation_history`
 *    (061), `crm_team_members` (062), and `crm_deals` (064).
 *  - Guards optional tables and columns with `hasTable()` / `hasColumn()`.
 *  - Prepared statements only. Compatible with MySQL/MariaDB and SQLite.
 */
final class CrmReportsRepository
{
    public const DEFAULT_DAYS = 30;
    public const MIN_DAYS = 1;
    public const MAX_DAYS = 365;
    public const DAY_PRESETS = [7, 14, 30, 90];
    public const MAX_AGENT_ROWS = 50;
    public const MAX_DEAL_STAGE_GROUPS = 100;

    private const PRIORITIES = ['urgent', 'high', 'normal', 'low'];
    private const DEAL_STAGES = ['new', 'qualified', 'proposal', 'won', 'lost'];

    /** @var array<string, bool> */
    private static array $schemaCache = [];

    public function __construct(private PDO $pdo)
    {
    }

    public static function resetCache(): void
    {
        self::$schemaCache = [];
    }

    public static function normalizeDays(mixed $days): int
    {
        if ($days === null || $days === '' || !is_numeric($days)) {
            return self::DEFAULT_DAYS;
        }
        $n = (int) $days;
        if ($n < self::MIN_DAYS) {
            return self::MIN_DAYS;
        }
        return min($n, self::MAX_DAYS);
    }

    private static function normalizeRole(?string $role): ?string
    {
        if (class_exists('CrmPermissions')) {
            return CrmPermissions::normalizeRole($role);
        }
        $r = strtolower(trim((string) $role));
        return in_array($r, ['owner', 'supervisor', 'agent'], true) ? $r : null;
    }

    public static function formatDuration(?float $seconds): string
    {
        if ($seconds === null || !is_finite($seconds) || $seconds < 0) {
            return '—';
        }
        $s = (int) round($seconds);
        if ($s < 60) {
            return $s . 's';
        }
        if ($s < 3600) {
            $m = intdiv($s, 60);
            $rem = $s % 60;
            return $rem > 0 ? "{$m}m {$rem}s" : "{$m}m";
        }
        if ($s < 86400) {
            $h = intdiv($s, 3600);
            $m = intdiv($s % 3600, 60);
            return $m > 0 ? "{$h}h {$m}m" : "{$h}h";
        }
        $d = intdiv($s, 86400);
        $h = intdiv($s % 86400, 3600);
        return $h > 0 ? "{$d}d {$h}h" : "{$d}d";
    }

    private function isSqlite(): bool
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    }

    private function hasTable(string $tableName): bool
    {
        if (!preg_match('/^[a-z0-9_]+$/', $tableName)) {
            return false;
        }
        $key = spl_object_id($this->pdo) . ':t:' . $tableName;
        if (array_key_exists($key, self::$schemaCache)) {
            return self::$schemaCache[$key];
        }
        try {
            if ($this->isSqlite()) {
                $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?");
                $stmt->execute([$tableName]);
            } else {
                $stmt = $this->pdo->prepare(
                    'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
                );
                $stmt->execute([$tableName]);
            }
            self::$schemaCache[$key] = ((int) $stmt->fetchColumn()) > 0;
        } catch (Throwable) {
            self::$schemaCache[$key] = false;
        }
        return self::$schemaCache[$key];
    }

    private function hasColumn(string $tableName, string $columnName): bool
    {
        if (!preg_match('/^[a-z0-9_]+$/', $tableName) || !preg_match('/^[a-z0-9_]+$/', $columnName)) {
            return false;
        }
        $key = spl_object_id($this->pdo) . ':c:' . $tableName . '.' . $columnName;
        if (array_key_exists($key, self::$schemaCache)) {
            return self::$schemaCache[$key];
        }
        if (!$this->hasTable($tableName)) {
            self::$schemaCache[$key] = false;
            return false;
        }
        try {
            if ($this->isSqlite()) {
                $stmt = $this->pdo->query("PRAGMA table_info(`{$tableName}`)");
                $cols = $stmt ? ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
                $found = false;
                foreach ($cols as $col) {
                    if (strcasecmp((string) ($col['name'] ?? ''), $columnName) === 0) {
                        $found = true;
                        break;
                    }
                }
                self::$schemaCache[$key] = $found;
            } else {
                $stmt = $this->pdo->prepare(
                    'SELECT COUNT(*) FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
                );
                $stmt->execute([$tableName, $columnName]);
                self::$schemaCache[$key] = ((int) $stmt->fetchColumn()) > 0;
            }
        } catch (Throwable) {
            self::$schemaCache[$key] = false;
        }
        return self::$schemaCache[$key];
    }

    /**
     * Build a dialect-portable window cutoff SQL predicate + bound parameter.
     *
     * @return array{0:string,1:int|string}
     */
    private function cutoffPredicate(string $colExpr, int $days): array
    {
        if ($this->isSqlite()) {
            return ["{$colExpr} >= datetime('now', ?)", "-{$days} days"];
        }
        return ["{$colExpr} >= DATE_SUB(NOW(), INTERVAL ? DAY)", $days];
    }

    /**
     * SQL expression computing ($endCol - $startCol) in seconds.
     */
    private function diffSecondsExpr(string $startCol, string $endCol): string
    {
        if ($this->isSqlite()) {
            return "(strftime('%s', {$endCol}) - strftime('%s', {$startCol}))";
        }
        return "TIMESTAMPDIFF(SECOND, {$startCol}, {$endCol})";
    }

    /**
     * Exclude non-1:1 conversations (groups, newsletters, broadcasts, LIDs).
     * On MySQL uses the canonical REGEXP rule from CrmRepository::customerWhere.
     */
    private function customerWhere(string $alias = 'c'): string
    {
        if (!$this->isSqlite()) {
            if (class_exists('CrmRepository')) {
                return CrmRepository::customerWhere($alias);
            }
            $col = $alias . '.phone';
            return "({$col} REGEXP '^[+][1-9][0-9]{6,12}$' OR {$col} REGEXP '^[1-9][0-9]{6,12}(@s[.]whatsapp[.]net)?$')";
        }
        $col = $alias . '.phone';
        return "({$col} NOT LIKE '%@g.us' AND {$col} NOT LIKE '%@newsletter' AND {$col} NOT LIKE '%@broadcast' AND {$col} NOT LIKE '%@lid' AND {$col} <> '')";
    }

    /**
     * Empty safe summary returned when unauthorized or tables are unavailable.
     *
     * @return array<string, mixed>
     */
    private function emptySummary(string $role, bool $allowed, bool $isAgent, int $days): array
    {
        $stageRows = [];
        foreach (self::DEAL_STAGES as $stage) {
            $stageRows[] = [
                'stage' => $stage,
                'label' => self::stageLabel($stage),
                'count' => 0,
                'values_by_currency' => [],
            ];
        }
        return [
            'allowed' => $allowed,
            'role' => $role,
            'is_scoped_to_actor' => $isAgent,
            'days' => $days,
            'tables' => [
                'conversations' => false,
                'messages' => false,
                'history' => false,
                'deals' => false,
                'priority_column' => false,
            ],
            'conversations' => [
                'total' => 0,
                'open' => 0,
                'pending' => 0,
                'resolved' => 0,
                'unassigned' => 0,
                'resolution_rate' => 0.0,
            ],
            'response_times' => [
                'avg_first_response_seconds' => null,
                'avg_first_response_label' => '—',
                'first_response_samples' => 0,
                'avg_resolution_seconds' => null,
                'avg_resolution_label' => '—',
                'resolution_samples' => 0,
            ],
            'agents' => [],
            'priorities' => [],
            'deals' => [
                'available' => false,
                'total' => 0,
                'won' => 0,
                'lost' => 0,
                'open' => 0,
                'win_rate' => 0.0,
                'conversion_rate' => 0.0,
                'values_by_currency' => [],
                'won_values_by_currency' => [],
                'by_stage' => $stageRows,
            ],
        ];
    }

    /**
     * Full CRM reporting summary for a tenant workspace.
     *
     * @return array<string, mixed>
     */
    public function summary(int $tenantUserId, string $role, int $actorUserId, int $days = self::DEFAULT_DAYS): array
    {
        $days = self::normalizeDays($days);
        $normalizedRole = self::normalizeRole($role);
        if ($normalizedRole === null || $tenantUserId <= 0) {
            return $this->emptySummary($normalizedRole ?? '', false, false, $days);
        }
        $isAgent = ($normalizedRole === 'agent');
        if ($isAgent && $actorUserId <= 0) {
            return $this->emptySummary($normalizedRole, false, true, $days);
        }

        $result = $this->emptySummary($normalizedRole, true, $isAgent, $days);

        $hasConvs = $this->hasTable('chat_conversations');
        $hasStatusCol = $hasConvs && $this->hasColumn('chat_conversations', 'crm_status');
        $hasAssigneeCol = $hasConvs && $this->hasColumn('chat_conversations', 'crm_assignee_user_id');
        $hasPriorityCol = $hasConvs && $this->hasColumn('chat_conversations', 'crm_priority');
        $hasConvCreatedCol = $hasConvs && $this->hasColumn('chat_conversations', 'created_at');
        $hasMessages = $this->hasTable('chat_messages');
        $hasHistory = $this->hasTable('crm_conversation_history');
        $hasDeals = $this->hasTable('crm_deals');

        $result['tables'] = [
            'conversations' => $hasConvs,
            'messages' => $hasMessages,
            'history' => $hasHistory,
            'deals' => $hasDeals,
            'priority_column' => $hasPriorityCol,
        ];

        $memberLabels = $this->loadMemberLabels($tenantUserId);

        if ($hasConvs && (!$isAgent || $hasAssigneeCol)) {
            $result['conversations'] = $this->conversationStats(
                $tenantUserId,
                $actorUserId,
                $isAgent,
                $days,
                $hasStatusCol,
                $hasAssigneeCol
            );
            $result['agents'] = $this->agentPerformance(
                $tenantUserId,
                $actorUserId,
                $isAgent,
                $days,
                $hasStatusCol,
                $hasAssigneeCol,
                $memberLabels
            );
            if ($hasPriorityCol) {
                $result['priorities'] = $this->priorityBreakdown(
                    $tenantUserId,
                    $actorUserId,
                    $isAgent,
                    $days,
                    $hasStatusCol,
                    $hasAssigneeCol
                );
            }
            if ($hasMessages) {
                $fr = $this->avgFirstResponseTime($tenantUserId, $actorUserId, $isAgent, $days, $hasAssigneeCol);
                $result['response_times']['avg_first_response_seconds'] = $fr['avg_seconds'];
                $result['response_times']['avg_first_response_label'] = self::formatDuration($fr['avg_seconds']);
                $result['response_times']['first_response_samples'] = $fr['samples'];
            }
            if ($hasHistory && $hasConvCreatedCol) {
                $rt = $this->avgResolutionTime($tenantUserId, $actorUserId, $isAgent, $days, $hasAssigneeCol);
                $result['response_times']['avg_resolution_seconds'] = $rt['avg_seconds'];
                $result['response_times']['avg_resolution_label'] = self::formatDuration($rt['avg_seconds']);
                $result['response_times']['resolution_samples'] = $rt['samples'];
            }
        }

        if ($hasDeals) {
            $result['deals'] = $this->dealConversion($tenantUserId, $actorUserId, $isAgent, $days);
        }

        return $result;
    }

    /**
     * @return array{total:int,open:int,pending:int,resolved:int,unassigned:int,resolution_rate:float}
     */
    private function conversationStats(
        int $tenantUserId,
        int $actorUserId,
        bool $isAgent,
        int $days,
        bool $hasStatusCol,
        bool $hasAssigneeCol
    ): array {
        [$cutoffSql, $cutoffParam] = $this->cutoffPredicate('COALESCE(c.last_message_at, c.created_at)', $days);
        $params = [$tenantUserId, $cutoffParam];
        $where = 'c.user_id = ? AND ' . $this->customerWhere('c') . " AND {$cutoffSql}";
        if ($isAgent) {
            $where .= ' AND c.crm_assignee_user_id = ?';
            $params[] = $actorUserId;
        }

        $openExpr = $hasStatusCol ? "COALESCE(SUM(CASE WHEN c.crm_status = 'open' THEN 1 ELSE 0 END), 0)" : 'COUNT(*)';
        $pendingExpr = $hasStatusCol ? "COALESCE(SUM(CASE WHEN c.crm_status = 'pending' THEN 1 ELSE 0 END), 0)" : '0';
        $resolvedExpr = $hasStatusCol ? "COALESCE(SUM(CASE WHEN c.crm_status = 'resolved' THEN 1 ELSE 0 END), 0)" : '0';
        $unassignedExpr = (!$isAgent && $hasAssigneeCol)
            ? 'COALESCE(SUM(CASE WHEN c.crm_assignee_user_id IS NULL THEN 1 ELSE 0 END), 0)'
            : '0';

        $sql = "SELECT COUNT(*) AS total,
                       {$openExpr} AS open_count,
                       {$pendingExpr} AS pending_count,
                       {$resolvedExpr} AS resolved_count,
                       {$unassignedExpr} AS unassigned_count
                FROM chat_conversations c
                WHERE {$where}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $total = (int) ($row['total'] ?? 0);
        $resolved = (int) ($row['resolved_count'] ?? 0);
        return [
            'total' => $total,
            'open' => (int) ($row['open_count'] ?? 0),
            'pending' => (int) ($row['pending_count'] ?? 0),
            'resolved' => $resolved,
            'unassigned' => $isAgent ? 0 : (int) ($row['unassigned_count'] ?? 0),
            'resolution_rate' => $total > 0 ? round(($resolved / $total) * 100, 1) : 0.0,
        ];
    }

    /**
     * Average human first-response time in seconds across conversations in window:
     * time from first `contact` message to first `agent` message at/after it.
     * Excludes bot replies and negative durations.
     *
     * @return array{avg_seconds:?float,samples:int}
     */
    private function avgFirstResponseTime(
        int $tenantUserId,
        int $actorUserId,
        bool $isAgent,
        int $days,
        bool $hasAssigneeCol
    ): array {
        [$cutoffSql, $cutoffParam] = $this->cutoffPredicate('COALESCE(c.last_message_at, c.created_at)', $days);
        $convFilter = 'c.user_id = ? AND ' . $this->customerWhere('c') . " AND {$cutoffSql}";
        if ($isAgent && $hasAssigneeCol) {
            $convFilter .= ' AND c.crm_assignee_user_id = ?';
        }
        $diffExpr = $this->diffSecondsExpr('fc.first_contact_at', 'MIN(ma.created_at)');

        $sql = "SELECT COUNT(*) AS samples, AVG(t.diff_sec) AS avg_sec
                FROM (
                    SELECT {$diffExpr} AS diff_sec
                    FROM (
                        SELECT m.conversation_id, MIN(m.created_at) AS first_contact_at
                        FROM chat_messages m
                        INNER JOIN chat_conversations c ON c.id = m.conversation_id AND c.user_id = m.user_id
                        WHERE m.user_id = ?
                          AND m.sender_type = 'contact'
                          AND {$convFilter}
                        GROUP BY m.conversation_id
                    ) fc
                    INNER JOIN chat_messages ma
                        ON ma.user_id = ?
                       AND ma.conversation_id = fc.conversation_id
                       AND ma.sender_type = 'agent'
                       AND ma.created_at >= fc.first_contact_at
                    GROUP BY fc.conversation_id, fc.first_contact_at
                ) t
                WHERE t.diff_sec >= 0";

        // Place parameter for ma.user_id at the exact position of the final '?'.
        $orderedParams = [$tenantUserId, $tenantUserId, $cutoffParam];
        if ($isAgent && $hasAssigneeCol) {
            $orderedParams[] = $actorUserId;
        }
        $orderedParams[] = $tenantUserId;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($orderedParams);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $samples = (int) ($row['samples'] ?? 0);
        $avg = ($samples > 0 && isset($row['avg_sec']) && $row['avg_sec'] !== null)
            ? round((float) $row['avg_sec'], 1)
            : null;
        return ['avg_seconds' => $avg, 'samples' => $samples];
    }

    /**
     * Average resolution time in seconds from `chat_conversations.created_at`
     * to the latest `crm_conversation_history` resolved event inside the window.
     *
     * @return array{avg_seconds:?float,samples:int}
     */
    private function avgResolutionTime(
        int $tenantUserId,
        int $actorUserId,
        bool $isAgent,
        int $days,
        bool $hasAssigneeCol
    ): array {
        [$cutoffSql, $cutoffParam] = $this->cutoffPredicate('h.created_at', $days);
        $params = [$tenantUserId, $cutoffParam];
        $where = "h.user_id = ? AND h.event_type = 'status' AND h.to_value = 'resolved' AND {$cutoffSql} AND " . $this->customerWhere('c');
        if ($isAgent && $hasAssigneeCol) {
            $where .= ' AND c.crm_assignee_user_id = ?';
            $params[] = $actorUserId;
        }
        $diffExpr = $this->diffSecondsExpr('c.created_at', 'MAX(h.created_at)');

        $sql = "SELECT COUNT(*) AS samples, AVG(t.diff_sec) AS avg_sec
                FROM (
                    SELECT {$diffExpr} AS diff_sec
                    FROM crm_conversation_history h
                    INNER JOIN chat_conversations c ON c.id = h.conversation_id AND c.user_id = h.user_id
                    WHERE {$where}
                    GROUP BY c.id, c.created_at
                ) t
                WHERE t.diff_sec >= 0";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $samples = (int) ($row['samples'] ?? 0);
        $avg = ($samples > 0 && isset($row['avg_sec']) && $row['avg_sec'] !== null)
            ? round((float) $row['avg_sec'], 1)
            : null;
        return ['avg_seconds' => $avg, 'samples' => $samples];
    }

    /**
     * Per-agent assigned/open/pending/resolved counts.
     * Agents strictly receive only their own row.
     *
     * @param array<int, string> $memberLabels
     * @return array<int, array{user_id:?int,name:string,assigned:int,open:int,pending:int,resolved:int,resolution_rate:float}>
     */
    private function agentPerformance(
        int $tenantUserId,
        int $actorUserId,
        bool $isAgent,
        int $days,
        bool $hasStatusCol,
        bool $hasAssigneeCol,
        array $memberLabels
    ): array {
        if (!$hasAssigneeCol) {
            return [];
        }
        [$cutoffSql, $cutoffParam] = $this->cutoffPredicate('COALESCE(c.last_message_at, c.created_at)', $days);
        $params = [$tenantUserId, $cutoffParam];
        $where = 'c.user_id = ? AND ' . $this->customerWhere('c') . " AND {$cutoffSql}";
        if ($isAgent) {
            $where .= ' AND c.crm_assignee_user_id = ?';
            $params[] = $actorUserId;
        }
        $openExpr = $hasStatusCol ? "COALESCE(SUM(CASE WHEN c.crm_status = 'open' THEN 1 ELSE 0 END), 0)" : 'COUNT(*)';
        $pendingExpr = $hasStatusCol ? "COALESCE(SUM(CASE WHEN c.crm_status = 'pending' THEN 1 ELSE 0 END), 0)" : '0';
        $resolvedExpr = $hasStatusCol ? "COALESCE(SUM(CASE WHEN c.crm_status = 'resolved' THEN 1 ELSE 0 END), 0)" : '0';
        $limit = $isAgent ? 1 : self::MAX_AGENT_ROWS;

        $sql = "SELECT c.crm_assignee_user_id AS assignee_user_id,
                       COUNT(*) AS assigned_count,
                       {$openExpr} AS open_count,
                       {$pendingExpr} AS pending_count,
                       {$resolvedExpr} AS resolved_count
                FROM chat_conversations c
                WHERE {$where}
                GROUP BY c.crm_assignee_user_id
                ORDER BY assigned_count DESC, resolved_count DESC, assignee_user_id ASC
                LIMIT {$limit}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $out = [];
        foreach ($rows as $row) {
            $uid = isset($row['assignee_user_id']) && $row['assignee_user_id'] !== null && (int) $row['assignee_user_id'] > 0
                ? (int) $row['assignee_user_id']
                : null;
            if ($uid === null) {
                $name = 'Unassigned';
            } elseif (isset($memberLabels[$uid]) && trim($memberLabels[$uid]) !== '') {
                $name = $memberLabels[$uid];
            } elseif ($uid === $actorUserId) {
                $name = 'You';
            } else {
                $name = 'User #' . $uid;
            }
            $assigned = (int) ($row['assigned_count'] ?? 0);
            $resolved = (int) ($row['resolved_count'] ?? 0);
            $out[] = [
                'user_id' => $uid,
                'name' => $name,
                'assigned' => $assigned,
                'open' => (int) ($row['open_count'] ?? 0),
                'pending' => (int) ($row['pending_count'] ?? 0),
                'resolved' => $resolved,
                'resolution_rate' => $assigned > 0 ? round(($resolved / $assigned) * 100, 1) : 0.0,
            ];
        }
        return $out;
    }

    /**
     * Conversation counts grouped by priority (`urgent`, `high`, `normal`, `low`).
     *
     * @return array<int, array{priority:string,label:string,count:int,open:int,resolved:int,share_pct:float}>
     */
    private function priorityBreakdown(
        int $tenantUserId,
        int $actorUserId,
        bool $isAgent,
        int $days,
        bool $hasStatusCol,
        bool $hasAssigneeCol
    ): array {
        [$cutoffSql, $cutoffParam] = $this->cutoffPredicate('COALESCE(c.last_message_at, c.created_at)', $days);
        $params = [$tenantUserId, $cutoffParam];
        $where = 'c.user_id = ? AND ' . $this->customerWhere('c') . " AND {$cutoffSql}";
        if ($isAgent && $hasAssigneeCol) {
            $where .= ' AND c.crm_assignee_user_id = ?';
            $params[] = $actorUserId;
        }
        $openExpr = $hasStatusCol ? "COALESCE(SUM(CASE WHEN c.crm_status = 'open' THEN 1 ELSE 0 END), 0)" : 'COUNT(*)';
        $resolvedExpr = $hasStatusCol ? "COALESCE(SUM(CASE WHEN c.crm_status = 'resolved' THEN 1 ELSE 0 END), 0)" : '0';

        $sql = "SELECT c.crm_priority AS priority,
                       COUNT(*) AS total_count,
                       {$openExpr} AS open_count,
                       {$resolvedExpr} AS resolved_count
                FROM chat_conversations c
                WHERE {$where}
                GROUP BY c.crm_priority
                LIMIT 10";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $byKey = [];
        $grandTotal = 0;
        foreach (self::PRIORITIES as $p) {
            $byKey[$p] = ['count' => 0, 'open' => 0, 'resolved' => 0];
        }
        foreach ($rows as $row) {
            $key = strtolower(trim((string) ($row['priority'] ?? 'normal')));
            if (!isset($byKey[$key])) {
                $key = 'normal';
            }
            $cnt = (int) ($row['total_count'] ?? 0);
            $byKey[$key]['count'] += $cnt;
            $byKey[$key]['open'] += (int) ($row['open_count'] ?? 0);
            $byKey[$key]['resolved'] += (int) ($row['resolved_count'] ?? 0);
            $grandTotal += $cnt;
        }

        $out = [];
        foreach (self::PRIORITIES as $p) {
            $cnt = $byKey[$p]['count'];
            $out[] = [
                'priority' => $p,
                'label' => ucfirst($p),
                'count' => $cnt,
                'open' => $byKey[$p]['open'],
                'resolved' => $byKey[$p]['resolved'],
                'share_pct' => $grandTotal > 0 ? round(($cnt / $grandTotal) * 100, 1) : 0.0,
            ];
        }
        return $out;
    }

    /**
     * Deal conversion summary grouped by stage and currency (never merges
     * distinct currencies into a fake single sum).
     *
     * @return array<string, mixed>
     */
    private function dealConversion(int $tenantUserId, int $actorUserId, bool $isAgent, int $days): array
    {
        [$cutoffSql, $cutoffParam] = $this->cutoffPredicate('COALESCE(d.closed_at, d.updated_at, d.created_at)', $days);
        $params = [$tenantUserId, $cutoffParam];
        $where = "d.user_id = ? AND {$cutoffSql}";
        if ($isAgent) {
            $where .= ' AND (d.assignee_user_id = ? OR d.created_by = ?)';
            $params[] = $actorUserId;
            $params[] = $actorUserId;
        }

        $limit = self::MAX_DEAL_STAGE_GROUPS;
        $sql = "SELECT d.stage, d.currency, COUNT(*) AS deal_count, COALESCE(SUM(d.value), 0) AS total_value
                FROM crm_deals d
                WHERE {$where}
                GROUP BY d.stage, d.currency
                LIMIT {$limit}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $byStage = [];
        foreach (self::DEAL_STAGES as $stage) {
            $byStage[$stage] = [
                'stage' => $stage,
                'label' => self::stageLabel($stage),
                'count' => 0,
                'values_by_currency' => [],
            ];
        }

        $total = 0;
        $won = 0;
        $lost = 0;
        $valuesByCurrency = [];
        $wonValuesByCurrency = [];

        foreach ($rows as $row) {
            $stage = strtolower(trim((string) ($row['stage'] ?? 'new')));
            $currency = strtoupper(trim((string) ($row['currency'] ?? 'INR')));
            if ($currency === '') {
                $currency = 'INR';
            }
            $cnt = (int) ($row['deal_count'] ?? 0);
            $val = round((float) ($row['total_value'] ?? 0), 2);

            if (!isset($byStage[$stage])) {
                $byStage[$stage] = [
                    'stage' => $stage,
                    'label' => self::stageLabel($stage),
                    'count' => 0,
                    'values_by_currency' => [],
                ];
            }
            $byStage[$stage]['count'] += $cnt;
            $byStage[$stage]['values_by_currency'][$currency] = round(
                ($byStage[$stage]['values_by_currency'][$currency] ?? 0.0) + $val,
                2
            );

            $total += $cnt;
            $valuesByCurrency[$currency] = round(($valuesByCurrency[$currency] ?? 0.0) + $val, 2);
            if ($stage === 'won') {
                $won += $cnt;
                $wonValuesByCurrency[$currency] = round(($wonValuesByCurrency[$currency] ?? 0.0) + $val, 2);
            } elseif ($stage === 'lost') {
                $lost += $cnt;
            }
        }

        ksort($valuesByCurrency);
        ksort($wonValuesByCurrency);
        foreach ($byStage as &$stageRow) {
            ksort($stageRow['values_by_currency']);
        }
        unset($stageRow);

        $closed = $won + $lost;
        return [
            'available' => true,
            'total' => $total,
            'won' => $won,
            'lost' => $lost,
            'open' => max(0, $total - $closed),
            'win_rate' => $closed > 0 ? round(($won / $closed) * 100, 1) : 0.0,
            'conversion_rate' => $total > 0 ? round(($won / $total) * 100, 1) : 0.0,
            'values_by_currency' => $valuesByCurrency,
            'won_values_by_currency' => $wonValuesByCurrency,
            'by_stage' => array_values($byStage),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function loadMemberLabels(int $tenantUserId): array
    {
        if (class_exists('CrmTeamRepository')) {
            try {
                return (new CrmTeamRepository($this->pdo))->memberLabels($tenantUserId);
            } catch (Throwable) {
                return [];
            }
        }
        $labels = [];
        if ($this->hasTable('users')) {
            try {
                $stmt = $this->pdo->prepare('SELECT name, email FROM users WHERE id = ? LIMIT 1');
                $stmt->execute([$tenantUserId]);
                $owner = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($owner) {
                    $name = trim((string) ($owner['name'] ?? ($owner['email'] ?? '')));
                    if ($name !== '') {
                        $labels[$tenantUserId] = $name;
                    }
                }
            } catch (Throwable) {
                // Best-effort label lookup only.
            }
        }
        if ($this->hasTable('crm_team_members')) {
            try {
                $stmt = $this->pdo->prepare(
                    'SELECT member_user_id, display_name, email
                     FROM crm_team_members
                     WHERE tenant_user_id = ? AND member_user_id IS NOT NULL AND member_user_id > 0
                     LIMIT 200'
                );
                $stmt->execute([$tenantUserId]);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $m) {
                    $uid = (int) ($m['member_user_id'] ?? 0);
                    if ($uid <= 0) {
                        continue;
                    }
                    $name = trim((string) ($m['display_name'] ?? ($m['email'] ?? '')));
                    if ($name !== '') {
                        $labels[$uid] = $name;
                    }
                }
            } catch (Throwable) {
                // Best-effort label lookup only.
            }
        }
        return $labels;
    }

    private static function stageLabel(string $stage): string
    {
        if (class_exists('CrmDealsRepository')) {
            return CrmDealsRepository::stageLabel($stage);
        }
        return ucfirst($stage);
    }
}
