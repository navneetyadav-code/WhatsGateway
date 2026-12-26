<?php

declare(strict_types=1);

/**
 * Shared helpers for CRM sales repositories (Deals & Tasks).
 *
 * Keeps role scoping, pagination clamping, date/string normalization,
 * assignee validation, and driver-portable SQL helpers in one place.
 */
trait CrmSalesRepositoryTrait
{
    /** @var array<int, bool> */
    private static array $tableExistsCache = [];

    public static function resetCache(): void
    {
        self::$tableExistsCache = [];
    }

    private static function hasTable(PDO $pdo, string $tableName): bool
    {
        $key = spl_object_id($pdo);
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

    /** @param array<string, mixed> $row */
    private static function canAccessRow(string $role, int $actorUserId, array $row): bool
    {
        $r = self::normalizeRole($role);
        if ($r === 'owner' || $r === 'supervisor') {
            return true;
        }
        if ($r === 'agent') {
            if ($actorUserId <= 0) {
                return false;
            }
            $assigneeId = isset($row['assignee_user_id']) && $row['assignee_user_id'] !== null
                ? (int) $row['assignee_user_id']
                : null;
            $createdBy = isset($row['created_by']) && $row['created_by'] !== null
                ? (int) $row['created_by']
                : null;
            return ($assigneeId !== null && $assigneeId === $actorUserId)
                || ($createdBy !== null && $createdBy === $actorUserId);
        }
        return false;
    }

    private static function normalizeDateValue(?string $date, string $label): ?string
    {
        $d = trim((string) $date);
        if ($d === '') {
            return null;
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) !== 1) {
            throw new InvalidArgumentException("{$label} must use YYYY-MM-DD format.");
        }
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new InvalidArgumentException("{$label} is not a valid calendar date.");
        }
        return $d;
    }

    private static function normalizeLimit(mixed $limit, int $default, int $max): int
    {
        if ($limit === null || $limit === '' || !is_numeric($limit)) {
            return $default;
        }
        $n = (int) $limit;
        if ($n <= 0) {
            return $default;
        }
        return min($n, $max);
    }

    private static function normalizeOffset(mixed $offset): int
    {
        if ($offset === null || $offset === '' || !is_numeric($offset)) {
            return 0;
        }
        return max(0, (int) $offset);
    }

    private function nowExpr(): string
    {
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        return $driver === 'sqlite' ? "datetime('now')" : 'NOW()';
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
}
