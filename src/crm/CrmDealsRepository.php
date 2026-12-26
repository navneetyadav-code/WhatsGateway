<?php

declare(strict_types=1);

/**
 * CRM Deals repository (Phase 3 step 1).
 *
 * Every query is strictly scoped by user_id (tenant workspace owner ID).
 * Role scoping:
 *  - owner / supervisor: view and manage all deals in the tenant workspace.
 *  - agent:              view and manage only deals assigned to or created by themselves.
 *                        Cannot reassign deals to other team members.
 *  - unknown/empty role: fail-closed (no access).
 *
 * All queries use prepared statements only. Compatible with MySQL/MariaDB and SQLite.
 */
if (!trait_exists('CrmSalesRepositoryTrait', false)) {
    require_once __DIR__ . '/CrmSalesRepositoryTrait.php';
}

final class CrmDealsRepository
{
    use CrmSalesRepositoryTrait;

    public const DEFAULT_CURRENCY = 'INR';
    public const CURRENCIES = ['INR', 'USD', 'EUR', 'GBP', 'AED', 'SGD', 'AUD', 'CAD'];
    public const DEFAULT_LIST_LIMIT = 200;
    public const MAX_LIST_LIMIT = 500;

    /** Configurable ordered pipeline stages. */
    public const STAGES = ['new', 'qualified', 'proposal', 'won', 'lost'];
    public const CLOSED_STAGES = ['won', 'lost'];

    public const STAGE_LABELS = [
        'new' => 'New',
        'qualified' => 'Qualified',
        'proposal' => 'Proposal',
        'won' => 'Won',
        'lost' => 'Lost',
    ];

    public function __construct(private PDO $pdo)
    {
    }

    public static function tableExists(PDO $pdo): bool
    {
        return self::hasTable($pdo, 'crm_deals');
    }

    /** @return array<int, array{key:string,label:string,is_closed:bool}> */
    public static function stages(): array
    {
        $out = [];
        foreach (self::STAGES as $key) {
            $out[] = [
                'key' => $key,
                'label' => self::stageLabel($key),
                'is_closed' => in_array($key, self::CLOSED_STAGES, true),
            ];
        }
        return $out;
    }

    public static function normalizeStage(?string $stage): ?string
    {
        $s = strtolower(trim((string) $stage));
        return in_array($s, self::STAGES, true) ? $s : null;
    }

    public static function stageLabel(string $stage): string
    {
        $key = strtolower(trim($stage));
        return self::STAGE_LABELS[$key] ?? ucfirst($key);
    }

    public static function isClosedStage(string $stage): bool
    {
        return in_array(strtolower(trim($stage)), self::CLOSED_STAGES, true);
    }

    public static function normalizeCurrency(?string $currency): string
    {
        $c = strtoupper(trim((string) $currency));
        if ($c === '') {
            return self::DEFAULT_CURRENCY;
        }
        if (preg_match('/^[A-Z]{3}$/', $c) === 1) {
            return $c;
        }
        throw new InvalidArgumentException('Currency must be a 3-letter ISO code (e.g. INR, USD).');
    }

    public static function normalizeDate(?string $date): ?string
    {
        return self::normalizeDateValue($date, 'Expected close date');
    }

    public static function normalizeValue(int|float|string|null $value): float
    {
        if ($value === null || trim((string) $value) === '') {
            return 0.0;
        }
        $clean = str_replace([',', ' '], '', trim((string) $value));
        if (!is_numeric($clean)) {
            throw new InvalidArgumentException('Deal value must be a valid number.');
        }
        $num = (float) $clean;
        if (!is_finite($num) || $num < 0) {
            throw new InvalidArgumentException('Deal value cannot be negative.');
        }
        if ($num > 999999999999.99) {
            throw new InvalidArgumentException('Deal value is too large.');
        }
        return round($num, 2);
    }

    public static function formatMoney(float|int|string $amount, string $currency = self::DEFAULT_CURRENCY): string
    {
        $cur = strtoupper(trim($currency)) ?: self::DEFAULT_CURRENCY;
        $num = (float) $amount;
        $symbol = match ($cur) {
            'INR' => '₹',
            'USD' => '$',
            'EUR' => '€',
            'GBP' => '£',
            default => $cur . ' ',
        };
        $formatted = ($cur === 'INR')
            ? self::formatIndianNumber($num)
            : number_format($num, (abs($num - round($num)) < 0.005) ? 0 : 2, '.', ',');
        return $symbol . $formatted;
    }

    private static function formatIndianNumber(float $num): string
    {
        $neg = $num < 0;
        $abs = abs($num);
        $hasDecimals = abs($abs - round($abs)) >= 0.005;
        $rounded = $hasDecimals ? number_format($abs, 2, '.', '') : (string) (int) round($abs);
        $parts = explode('.', $rounded);
        $intPart = $parts[0];
        $decPart = $parts[1] ?? '';
        if (strlen($intPart) > 3) {
            $lastThree = substr($intPart, -3);
            $rest = substr($intPart, 0, -3);
            $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest) ?? $rest;
            $intPart = $rest . ',' . $lastThree;
        }
        return ($neg ? '-' : '') . $intPart . ($decPart !== '' ? '.' . $decPart : '');
    }

    /** @param array<string, mixed> $deal */
    public static function canAccessDeal(string $role, int $actorUserId, array $deal): bool
    {
        return self::canAccessRow($role, $actorUserId, $deal);
    }

    /**
     * Build WHERE clause and bound params for deal listing/aggregation.
     *
     * @param array<string, mixed> $filters
     * @return array{where:array<int,string>,params:array<int,mixed>}|null
     */
    private function buildListWhere(int $tenantUserId, int $actorUserId, string $normRole, array $filters = []): ?array
    {
        $where = ['d.user_id = ?'];
        $params = [$tenantUserId];

        if ($normRole === 'agent') {
            if ($actorUserId <= 0) {
                return null;
            }
            $where[] = '(d.assignee_user_id = ? OR d.created_by = ?)';
            $params[] = $actorUserId;
            $params[] = $actorUserId;
        }

        $stageFilter = self::normalizeStage(isset($filters['stage']) ? (string) $filters['stage'] : null);
        if ($stageFilter !== null) {
            $where[] = 'd.stage = ?';
            $params[] = $stageFilter;
        }

        $phoneFilter = trim((string) ($filters['contact_phone'] ?? ''));
        if ($phoneFilter !== '') {
            $where[] = 'd.contact_phone = ?';
            $params[] = $phoneFilter;
        }

        if ($normRole !== 'agent' && isset($filters['assignee_user_id']) && $filters['assignee_user_id'] !== '' && $filters['assignee_user_id'] !== 'all') {
            if ($filters['assignee_user_id'] === 'unassigned') {
                $where[] = 'd.assignee_user_id IS NULL';
            } elseif (is_numeric($filters['assignee_user_id']) && (int) $filters['assignee_user_id'] > 0) {
                $where[] = 'd.assignee_user_id = ?';
                $params[] = (int) $filters['assignee_user_id'];
            }
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search));
            $like = '%' . $escaped . '%';
            $where[] = "(LOWER(d.title) LIKE ? ESCAPE '!'
                OR LOWER(COALESCE(d.contact_name, '')) LIKE ? ESCAPE '!'
                OR LOWER(COALESCE(d.contact_phone, '')) LIKE ? ESCAPE '!'
                OR LOWER(COALESCE(d.notes, '')) LIKE ? ESCAPE '!')";
            array_push($params, $like, $like, $like, $like);
        }

        return ['where' => $where, 'params' => $params];
    }

    /**
     * List deals scoped by tenant and actor role.
     *
     * Supported filters: stage, search, assignee_user_id, contact_phone, limit, offset.
     * Results are paginated with a sane cap (default 200, max 500).
     *
     * @param array<string, mixed> $filters
     * @return array<int, array<string, mixed>>
     */
    public function listDeals(
        int $tenantUserId,
        int $actorUserId,
        string $role,
        array $filters = [],
        ?int $limit = null,
        ?int $offset = null
    ): array {
        $normRole = self::normalizeRole($role);
        if ($tenantUserId <= 0 || $normRole === null || !self::tableExists($this->pdo)) {
            return [];
        }

        $built = $this->buildListWhere($tenantUserId, $actorUserId, $normRole, $filters);
        if ($built === null) {
            return [];
        }

        $resolvedLimit = self::normalizeLimit(
            $limit ?? ($filters['limit'] ?? null),
            self::DEFAULT_LIST_LIMIT,
            self::MAX_LIST_LIMIT
        );
        $resolvedOffset = self::normalizeOffset($offset ?? ($filters['offset'] ?? null));

        $sql = 'SELECT d.id, d.user_id, d.title, d.contact_phone, d.contact_name,
                       d.value, d.currency, d.stage, d.expected_close_date,
                       d.assignee_user_id, d.created_by, d.notes, d.closed_at,
                       d.created_at, d.updated_at
                FROM crm_deals d
                WHERE ' . implode(' AND ', $built['where']) . "
                ORDER BY
                    CASE WHEN d.expected_close_date IS NULL THEN 1 ELSE 0 END ASC,
                    d.expected_close_date ASC,
                    d.id DESC
                LIMIT {$resolvedLimit} OFFSET {$resolvedOffset}";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($built['params']);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return array_map([$this, 'formatRow'], $rows);
    }

    /**
     * Build pipeline columns grouped by stage with counts and currency totals.
     *
     * Stage counts and currency totals are aggregated in SQL (no unbounded row load).
     * Deal cards per request are bounded by listDeals limit/offset (default 200, max 500).
     *
     * @param array<string, mixed> $filters
     * @return array{stages:array<int,array<string,mixed>>,summary:array<string,mixed>}
     */
    public function pipeline(
        int $tenantUserId,
        int $actorUserId,
        string $role,
        array $filters = [],
        ?int $limit = null,
        ?int $offset = null
    ): array {
        $buckets = [];
        foreach (self::STAGES as $stageKey) {
            $buckets[$stageKey] = [
                'key' => $stageKey,
                'label' => self::stageLabel($stageKey),
                'is_closed' => self::isClosedStage($stageKey),
                'count' => 0,
                'total_value' => 0.0,
                'totals_by_currency' => [],
                'formatted_total' => self::formatMoney(0, self::DEFAULT_CURRENCY),
                'deals' => [],
            ];
        }

        $summary = [
            'total_deals' => 0,
            'open_deals' => 0,
            'won_deals' => 0,
            'lost_deals' => 0,
            'total_value' => 0.0,
            'open_value' => 0.0,
            'won_value' => 0.0,
            'totals_by_currency' => [],
            'open_by_currency' => [],
            'won_by_currency' => [],
            'default_currency' => self::DEFAULT_CURRENCY,
            'formatted_total' => self::formatMoney(0, self::DEFAULT_CURRENCY),
            'formatted_open' => self::formatMoney(0, self::DEFAULT_CURRENCY),
            'formatted_won' => self::formatMoney(0, self::DEFAULT_CURRENCY),
        ];

        $normRole = self::normalizeRole($role);
        if ($tenantUserId <= 0 || $normRole === null || !self::tableExists($this->pdo)) {
            return ['stages' => array_values($buckets), 'summary' => $summary];
        }

        $built = $this->buildListWhere($tenantUserId, $actorUserId, $normRole, $filters);
        if ($built === null) {
            return ['stages' => array_values($buckets), 'summary' => $summary];
        }

        $aggSql = 'SELECT d.stage, d.currency, COUNT(*) AS deal_count, COALESCE(SUM(d.value), 0) AS total_value
                   FROM crm_deals d
                   WHERE ' . implode(' AND ', $built['where']) . '
                   GROUP BY d.stage, d.currency';
        $aggStmt = $this->pdo->prepare($aggSql);
        $aggStmt->execute($built['params']);
        $aggRows = $aggStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        foreach ($aggRows as $row) {
            $stageKey = (string) ($row['stage'] ?? 'new');
            if (!isset($buckets[$stageKey])) {
                $buckets[$stageKey] = [
                    'key' => $stageKey,
                    'label' => self::stageLabel($stageKey),
                    'is_closed' => self::isClosedStage($stageKey),
                    'count' => 0,
                    'total_value' => 0.0,
                    'totals_by_currency' => [],
                    'formatted_total' => self::formatMoney(0, self::DEFAULT_CURRENCY),
                    'deals' => [],
                ];
            }
            $count = (int) ($row['deal_count'] ?? 0);
            $val = round((float) ($row['total_value'] ?? 0), 2);
            $cur = strtoupper(trim((string) ($row['currency'] ?? self::DEFAULT_CURRENCY))) ?: self::DEFAULT_CURRENCY;

            $buckets[$stageKey]['count'] += $count;
            $buckets[$stageKey]['total_value'] = round($buckets[$stageKey]['total_value'] + $val, 2);
            $buckets[$stageKey]['totals_by_currency'][$cur] = round(
                ($buckets[$stageKey]['totals_by_currency'][$cur] ?? 0.0) + $val,
                2
            );

            $summary['total_deals'] += $count;
            $summary['total_value'] = round($summary['total_value'] + $val, 2);
            $summary['totals_by_currency'][$cur] = round(($summary['totals_by_currency'][$cur] ?? 0.0) + $val, 2);

            if ($stageKey === 'won') {
                $summary['won_deals'] += $count;
                $summary['won_value'] = round($summary['won_value'] + $val, 2);
                $summary['won_by_currency'][$cur] = round(($summary['won_by_currency'][$cur] ?? 0.0) + $val, 2);
            } elseif ($stageKey === 'lost') {
                $summary['lost_deals'] += $count;
            } else {
                $summary['open_deals'] += $count;
                $summary['open_value'] = round($summary['open_value'] + $val, 2);
                $summary['open_by_currency'][$cur] = round(($summary['open_by_currency'][$cur] ?? 0.0) + $val, 2);
            }
        }

        $deals = $this->listDeals($tenantUserId, $actorUserId, $role, $filters, $limit, $offset);
        foreach ($deals as $deal) {
            $stageKey = (string) ($deal['stage'] ?? 'new');
            if (!isset($buckets[$stageKey])) {
                $buckets[$stageKey] = [
                    'key' => $stageKey,
                    'label' => self::stageLabel($stageKey),
                    'is_closed' => self::isClosedStage($stageKey),
                    'count' => 0,
                    'total_value' => 0.0,
                    'totals_by_currency' => [],
                    'formatted_total' => self::formatMoney(0, self::DEFAULT_CURRENCY),
                    'deals' => [],
                ];
            }
            $buckets[$stageKey]['deals'][] = $deal;
        }

        foreach ($buckets as &$bucket) {
            $bucket['formatted_total'] = self::formatCurrencyTotals($bucket['totals_by_currency']);
        }
        unset($bucket);

        $summary['formatted_total'] = self::formatCurrencyTotals($summary['totals_by_currency']);
        $summary['formatted_open'] = self::formatCurrencyTotals($summary['open_by_currency']);
        $summary['formatted_won'] = self::formatCurrencyTotals($summary['won_by_currency']);

        return [
            'stages' => array_values($buckets),
            'summary' => $summary,
        ];
    }

    /** @param array<string, float> $totals */
    public static function formatCurrencyTotals(array $totals): string
    {
        if ($totals === []) {
            return self::formatMoney(0, self::DEFAULT_CURRENCY);
        }
        $parts = [];
        foreach ($totals as $cur => $amt) {
            $parts[] = self::formatMoney((float) $amt, (string) $cur);
        }
        return implode(' + ', $parts);
    }

    /**
     * Compact deal list for linking tasks to deals (selects id, title, stage only).
     *
     * @return array<int, array{id:int,title:string,stage:string}>
     */
    public function optionsForSelect(int $tenantUserId, int $actorUserId, string $role, ?int $limit = null): array
    {
        $normRole = self::normalizeRole($role);
        if ($tenantUserId <= 0 || $normRole === null || !self::tableExists($this->pdo)) {
            return [];
        }
        $built = $this->buildListWhere($tenantUserId, $actorUserId, $normRole);
        if ($built === null) {
            return [];
        }
        $resolvedLimit = self::normalizeLimit($limit, self::DEFAULT_LIST_LIMIT, self::MAX_LIST_LIMIT);
        $sql = 'SELECT d.id, d.title, d.stage
                FROM crm_deals d
                WHERE ' . implode(' AND ', $built['where']) . "
                ORDER BY
                    CASE WHEN d.expected_close_date IS NULL THEN 1 ELSE 0 END ASC,
                    d.expected_close_date ASC,
                    d.id DESC
                LIMIT {$resolvedLimit}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($built['params']);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $out = [];
        foreach ($rows as $d) {
            $out[] = [
                'id' => (int) $d['id'],
                'title' => (string) $d['title'],
                'stage' => (string) $d['stage'],
            ];
        }
        return $out;
    }

    /** @return array<string, mixed>|null */
    public function getDeal(int $tenantUserId, int $dealId, int $actorUserId, string $role): ?array
    {
        $normRole = self::normalizeRole($role);
        if ($tenantUserId <= 0 || $dealId <= 0 || $normRole === null || !self::tableExists($this->pdo)) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT id, user_id, title, contact_phone, contact_name, value, currency,
                    stage, expected_close_date, assignee_user_id, created_by, notes,
                    closed_at, created_at, updated_at
             FROM crm_deals
             WHERE user_id = ? AND id = ?
             LIMIT 1'
        );
        $stmt->execute([$tenantUserId, $dealId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        if (!self::canAccessDeal($normRole, $actorUserId, $row)) {
            return null;
        }
        return $this->formatRow($row);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function createDeal(int $tenantUserId, int $actorUserId, string $role, array $data): array
    {
        $normRole = self::normalizeRole($role);
        if ($normRole === null) {
            throw new RuntimeException('You do not have permission to create deals.');
        }
        if ($tenantUserId <= 0 || $actorUserId <= 0) {
            throw new InvalidArgumentException('Invalid workspace or actor.');
        }
        if (!self::tableExists($this->pdo)) {
            throw new RuntimeException('Deals are not available yet. Run database migration 064_crm_sales.sql.');
        }

        $title = $this->cleanTitle((string) ($data['title'] ?? ''));
        $contactPhone = $this->cleanOptionalString($data['contact_phone'] ?? null, 80);
        $contactName = $this->cleanOptionalString($data['contact_name'] ?? null, 120);
        $value = self::normalizeValue($data['value'] ?? 0);
        $currency = self::normalizeCurrency(isset($data['currency']) ? (string) $data['currency'] : self::DEFAULT_CURRENCY);
        $rawStage = isset($data['stage']) && trim((string) $data['stage']) !== '' ? (string) $data['stage'] : self::STAGES[0];
        $stage = self::normalizeStage($rawStage);
        if ($stage === null) {
            throw new InvalidArgumentException('Choose a valid deal stage.');
        }
        $expectedClose = self::normalizeDate(isset($data['expected_close_date']) ? (string) $data['expected_close_date'] : null);
        $notes = $this->cleanOptionalString($data['notes'] ?? null, 4000);

        if ($normRole === 'agent') {
            $assigneeId = $actorUserId;
        } else {
            $assigneeId = $this->resolveAssigneeId($tenantUserId, $data['assignee_user_id'] ?? null);
        }

        $nowExpr = $this->nowExpr();
        $closedSql = self::isClosedStage($stage) ? $nowExpr : 'NULL';

        $stmt = $this->pdo->prepare(
            "INSERT INTO crm_deals
             (user_id, title, contact_phone, contact_name, value, currency, stage,
              expected_close_date, assignee_user_id, created_by, notes, closed_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, {$closedSql})"
        );
        $stmt->execute([
            $tenantUserId,
            $title,
            $contactPhone,
            $contactName,
            number_format($value, 2, '.', ''),
            $currency,
            $stage,
            $expectedClose,
            $assigneeId,
            $actorUserId,
            $notes,
        ]);

        $id = (int) $this->pdo->lastInsertId();
        return $this->getDeal($tenantUserId, $id, $actorUserId, $normRole)
            ?? throw new RuntimeException('Failed to load created deal.');
    }

    /**
     * Update a deal. Returns null if not found or inaccessible to the actor.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>|null
     */
    public function updateDeal(int $tenantUserId, int $dealId, int $actorUserId, string $role, array $data): ?array
    {
        $normRole = self::normalizeRole($role);
        if ($normRole === null) {
            return null;
        }
        $existing = $this->getDeal($tenantUserId, $dealId, $actorUserId, $normRole);
        if ($existing === null) {
            return null;
        }

        $title = array_key_exists('title', $data)
            ? $this->cleanTitle((string) $data['title'])
            : (string) $existing['title'];
        $contactPhone = array_key_exists('contact_phone', $data)
            ? $this->cleanOptionalString($data['contact_phone'], 80)
            : $existing['contact_phone'];
        $contactName = array_key_exists('contact_name', $data)
            ? $this->cleanOptionalString($data['contact_name'], 120)
            : $existing['contact_name'];
        $value = array_key_exists('value', $data)
            ? self::normalizeValue($data['value'])
            : (float) $existing['value'];
        $currency = array_key_exists('currency', $data)
            ? self::normalizeCurrency((string) $data['currency'])
            : (string) $existing['currency'];

        $stage = (string) $existing['stage'];
        if (array_key_exists('stage', $data) && trim((string) $data['stage']) !== '') {
            $parsedStage = self::normalizeStage((string) $data['stage']);
            if ($parsedStage === null) {
                throw new InvalidArgumentException('Choose a valid deal stage.');
            }
            $stage = $parsedStage;
        }

        $expectedClose = array_key_exists('expected_close_date', $data)
            ? self::normalizeDate((string) ($data['expected_close_date'] ?? ''))
            : $existing['expected_close_date'];
        $notes = array_key_exists('notes', $data)
            ? $this->cleanOptionalString($data['notes'], 4000)
            : $existing['notes'];

        $assigneeId = $existing['assignee_user_id'];
        if ($normRole !== 'agent' && array_key_exists('assignee_user_id', $data)) {
            $assigneeId = $this->resolveAssigneeId($tenantUserId, $data['assignee_user_id']);
        }

        $wasClosed = self::isClosedStage((string) $existing['stage']);
        $isClosed = self::isClosedStage($stage);
        $nowExpr = $this->nowExpr();
        if ($isClosed && !$wasClosed) {
            $closedSet = "closed_at = {$nowExpr}";
        } elseif (!$isClosed) {
            $closedSet = 'closed_at = NULL';
        } else {
            $closedSet = 'closed_at = closed_at';
        }

        $this->pdo->prepare(
            "UPDATE crm_deals
             SET title = ?, contact_phone = ?, contact_name = ?, value = ?, currency = ?,
                 stage = ?, expected_close_date = ?, assignee_user_id = ?, notes = ?, {$closedSet}
             WHERE user_id = ? AND id = ?"
        )->execute([
            $title,
            $contactPhone,
            $contactName,
            number_format($value, 2, '.', ''),
            $currency,
            $stage,
            $expectedClose,
            $assigneeId,
            $notes,
            $tenantUserId,
            $dealId,
        ]);

        return $this->getDeal($tenantUserId, $dealId, $actorUserId, $normRole);
    }

    /** Move a deal to another pipeline stage. */
    public function moveStage(int $tenantUserId, int $dealId, string $stage, int $actorUserId, string $role): ?array
    {
        $parsedStage = self::normalizeStage($stage);
        if ($parsedStage === null) {
            throw new InvalidArgumentException('Choose a valid deal stage.');
        }
        return $this->updateDeal($tenantUserId, $dealId, $actorUserId, $role, ['stage' => $parsedStage]);
    }

    /** Delete a deal (returns deleted row snapshot, or null if missing/forbidden). */
    public function deleteDeal(int $tenantUserId, int $dealId, int $actorUserId, string $role): ?array
    {
        $normRole = self::normalizeRole($role);
        if ($normRole === null) {
            return null;
        }
        $existing = $this->getDeal($tenantUserId, $dealId, $actorUserId, $normRole);
        if ($existing === null) {
            return null;
        }
        $this->pdo->prepare('DELETE FROM crm_deals WHERE user_id = ? AND id = ?')
            ->execute([$tenantUserId, $dealId]);
        return $existing;
    }

    private function cleanTitle(string $raw): string
    {
        $title = trim(preg_replace('/\s+/', ' ', $raw) ?? '');
        if ($title === '') {
            throw new InvalidArgumentException('Deal title is required.');
        }
        return mb_substr($title, 0, 160);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatRow(array $row): array
    {
        $stage = (string) ($row['stage'] ?? 'new');
        $currency = strtoupper((string) ($row['currency'] ?? self::DEFAULT_CURRENCY)) ?: self::DEFAULT_CURRENCY;
        $value = round((float) ($row['value'] ?? 0), 2);
        return [
            'id' => (int) ($row['id'] ?? 0),
            'user_id' => (int) ($row['user_id'] ?? 0),
            'title' => (string) ($row['title'] ?? ''),
            'contact_phone' => isset($row['contact_phone']) && $row['contact_phone'] !== '' ? (string) $row['contact_phone'] : null,
            'contact_name' => isset($row['contact_name']) && $row['contact_name'] !== '' ? (string) $row['contact_name'] : null,
            'value' => $value,
            'currency' => $currency,
            'formatted_value' => self::formatMoney($value, $currency),
            'stage' => $stage,
            'stage_label' => self::stageLabel($stage),
            'is_closed' => self::isClosedStage($stage),
            'expected_close_date' => isset($row['expected_close_date']) && $row['expected_close_date'] !== '' ? (string) $row['expected_close_date'] : null,
            'assignee_user_id' => isset($row['assignee_user_id']) && $row['assignee_user_id'] !== null ? (int) $row['assignee_user_id'] : null,
            'created_by' => isset($row['created_by']) && $row['created_by'] !== null ? (int) $row['created_by'] : null,
            'notes' => isset($row['notes']) && $row['notes'] !== '' ? (string) $row['notes'] : null,
            'closed_at' => $row['closed_at'] ?? null,
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
    }
}
