<?php

declare(strict_types=1);

/**
 * Timezone — single reusable helper for all per-user timezone handling.
 *
 * Rules:
 *  - Database storage is ALWAYS UTC (DB session time_zone is forced +00:00).
 *  - Display converts UTC -> the logged-in user's timezone.
 *  - Any page needing a timestamp calls Timezone::format($value) — never
 *    duplicate conversion logic per page.
 *  - Worldwide: full timezone_identifiers_list(), grouped by region.
 *  - Auto-detected from the browser on first visit (timezone_set flag);
 *    Settings page is only a manual override.
 */
final class Timezone
{
    public const FALLBACK = 'Asia/Kolkata';

    /** Idempotent migration: add users.timezone / timezone_set if missing. */
    public static function ensureColumns(?PDO $pdo = null): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        try {
            $pdo = $pdo ?: Database::pdo();
            $check = $pdo->prepare(
                "SELECT COLUMN_NAME FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'
                   AND COLUMN_NAME IN ('timezone', 'timezone_set')"
            );
            $check->execute();
            $existing = $check->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('timezone', $existing, true)) {
                $pdo->exec("ALTER TABLE `users` ADD COLUMN `timezone` VARCHAR(64) NOT NULL DEFAULT '" . self::FALLBACK . "'");
            }
            if (!in_array('timezone_set', $existing, true)) {
                $pdo->exec("ALTER TABLE `users` ADD COLUMN `timezone_set` TINYINT(1) NOT NULL DEFAULT 0");
            }
            $pdo->exec("UPDATE `users` SET `timezone` = '" . self::FALLBACK . "' WHERE `timezone` IS NULL OR `timezone` = ''");
        } catch (Throwable) {
            // Never break page load on a migration check.
        }
    }

    public static function isValid(string $tz): bool
    {
        return in_array($tz, timezone_identifiers_list(), true);
    }

    /** Current user's timezone (worldwide), fallback Asia/Kolkata. */
    public static function userTimezone(?array $user = null): string
    {
        $tz = trim((string) ($user['timezone'] ?? ''));
        if ($tz === '' && function_exists('current_user')) {
            try {
                $tz = trim((string) (current_user()['timezone'] ?? ''));
            } catch (Throwable) {
            }
        }
        return self::isValid($tz) ? $tz : self::FALLBACK;
    }

    /**
     * Format a stored UTC timestamp in the user's timezone, with label.
     * Use everywhere: audit, queue, bot activity, connectors, overview, future pages.
     */
    public static function format($value, string $format = 'M j, Y H:i:s T', ?array $user = null): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        try {
            $dt = new DateTimeImmutable((string) $value, new DateTimeZone('UTC'));
            return $dt->setTimezone(new DateTimeZone(self::userTimezone($user)))->format($format);
        } catch (Throwable) {
            return (string) $value;
        }
    }

    /** Save a timezone for a user (manual override or browser auto-detect). */
    public static function save(int $userId, string $tz, bool $onlyIfUnset = false): bool
    {
        if (!self::isValid($tz)) {
            return false;
        }
        $pdo = Database::pdo();
        self::ensureColumns($pdo);
        $sql = 'UPDATE users SET timezone = ?, timezone_set = 1 WHERE id = ?'
            . ($onlyIfUnset ? ' AND timezone_set = 0' : '');
        $pdo->prepare($sql)->execute([$tz, $userId]);
        return true;
    }

    /**
     * Worldwide options grouped by region for dropdowns.
     * @return array<string, array<int, array{id:string,label:string,offset:string}>>
     */
    public static function groupedOptions(): array
    {
        $nowUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $groups = [];
        foreach (timezone_identifiers_list() as $id) {
            $region = str_contains($id, '/') ? explode('/', $id)[0] : 'Other';
            $offset = $nowUtc->setTimezone(new DateTimeZone($id))->format('P');
            $groups[$region][] = [
                'id' => $id,
                'offset' => $offset,
                'label' => "(UTC{$offset}) " . str_replace('_', ' ', $id),
            ];
        }
        ksort($groups);
        return $groups;
    }
}
