<?php

declare(strict_types=1);

/**
 * Backup schedule expressions (BACKUP_SCHEDULE):
 *   off | daily HH:MM | weekly <mon..sun> HH:MM | every <N>m | every <N>h
 * Times are interpreted in the timezone of the DateTimeImmutable passed in.
 */
final class BackupSchedule
{
    private const DAYS = [
        'mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4,
        'fri' => 5, 'sat' => 6, 'sun' => 7,
    ];

    /** Returns an error string, or null when the expression is valid. */
    public static function validate(string $schedule): ?string
    {
        try {
            self::parse($schedule);
            return null;
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }
    }

    public static function isEnabled(string $schedule): bool
    {
        return strtolower(trim($schedule)) !== 'off' && trim($schedule) !== '';
    }

    /** @return array{type:string,hour?:int,minute?:int,day?:int,seconds?:int} */
    public static function parse(string $schedule): array
    {
        $s = strtolower(trim(preg_replace('/\s+/', ' ', $schedule) ?? ''));
        if ($s === '' || $s === 'off') {
            return ['type' => 'off'];
        }
        if (preg_match('/^every (\d+)(m|h)$/', $s, $m) === 1) {
            $n = (int) $m[1];
            if ($n < 1) {
                throw new InvalidArgumentException('BACKUP_SCHEDULE interval must be at least 1.');
            }
            return ['type' => 'interval', 'seconds' => $n * ($m[2] === 'h' ? 3600 : 60)];
        }
        if (preg_match('/^daily (\d{1,2}):(\d{2})$/', $s, $m) === 1) {
            return ['type' => 'daily', 'hour' => self::hour($m[1]), 'minute' => self::minute($m[2])];
        }
        if (preg_match('/^weekly (mon|tue|wed|thu|fri|sat|sun) (\d{1,2}):(\d{2})$/', $s, $m) === 1) {
            return [
                'type' => 'weekly',
                'day' => self::DAYS[$m[1]],
                'hour' => self::hour($m[2]),
                'minute' => self::minute($m[3]),
            ];
        }
        throw new InvalidArgumentException(
            "Invalid BACKUP_SCHEDULE '{$schedule}'. Use: off | daily HH:MM | weekly mon HH:MM | every 6h | every 30m."
        );
    }

    private static function hour(string $h): int
    {
        $hour = (int) $h;
        if ($hour > 23) {
            throw new InvalidArgumentException('BACKUP_SCHEDULE hour must be 0-23.');
        }
        return $hour;
    }

    private static function minute(string $m): int
    {
        $minute = (int) $m;
        if ($minute > 59) {
            throw new InvalidArgumentException('BACKUP_SCHEDULE minute must be 0-59.');
        }
        return $minute;
    }

    /** Next run strictly after $from, or null when disabled. */
    public static function nextRun(string $schedule, DateTimeImmutable $from): ?DateTimeImmutable
    {
        $parsed = self::parse($schedule);
        switch ($parsed['type']) {
            case 'off':
                return null;
            case 'interval':
                return $from->modify('+' . $parsed['seconds'] . ' seconds');
            case 'daily':
                $candidate = $from->setTime($parsed['hour'], $parsed['minute']);
                return $candidate > $from ? $candidate : $candidate->modify('+1 day');
            case 'weekly':
                $candidate = $from->setTime($parsed['hour'], $parsed['minute']);
                $daysAhead = ($parsed['day'] - (int) $from->format('N') + 7) % 7;
                $candidate = $candidate->modify("+{$daysAhead} days");
                return $candidate > $from ? $candidate : $candidate->modify('+7 days');
        }
        return null;
    }
}
