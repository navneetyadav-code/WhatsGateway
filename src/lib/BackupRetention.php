<?php

declare(strict_types=1);

/**
 * GFS-lite backup retention: keep the newest backup of each of the most
 * recent N days, W ISO weeks and M months (buckets that actually contain
 * backups). Pure function over backup names; only names matching our own
 * backup pattern are ever considered, and the newest backup overall is
 * never deleted.
 */
final class BackupRetention
{
    /** Backup archive names: whatsgateway_2026-12-25_021500_ab12cd34.wgbak[.gz] */
    public const NAME_PATTERN = '/^whatsgateway_(\d{4}-\d{2}-\d{2})_(\d{6})_[0-9a-f]{8}\.wgbak(\.gz)?$/';

    public static function isBackupName(string $name): bool
    {
        return preg_match(self::NAME_PATTERN, basename($name)) === 1;
    }

    public static function parseTimestamp(string $name): ?DateTimeImmutable
    {
        if (preg_match(self::NAME_PATTERN, basename($name), $m) !== 1) {
            return null;
        }
        $dt = DateTimeImmutable::createFromFormat(
            'Y-m-d His',
            $m[1] . ' ' . $m[2],
            new DateTimeZone('UTC')
        );
        return $dt === false ? null : $dt;
    }

    /**
     * @param string[] $names candidate file names (non-matching names ignored)
     * @return string[] names to delete, oldest first
     */
    public static function selectDeletions(
        array $names,
        int $keepDaily,
        int $keepWeekly,
        int $keepMonthly
    ): array {
        $entries = [];
        foreach ($names as $name) {
            $base = basename($name);
            $ts = self::parseTimestamp($base);
            if ($ts !== null) {
                $entries[$base] = $ts;
            }
        }
        if (count($entries) <= 1) {
            return [];
        }
        // Newest first; name tiebreak keeps ordering deterministic.
        uksort($entries, static function (string $a, string $b) use ($entries): int {
            $byTime = $entries[$b] <=> $entries[$a];
            return $byTime !== 0 ? $byTime : strcmp($b, $a);
        });

        $keep = [];
        $newest = array_key_first($entries);
        $keep[$newest] = true; // never delete the newest backup

        $bucketKeys = [
            [max(0, $keepDaily), static fn (DateTimeImmutable $t): string => $t->format('Y-m-d')],
            [max(0, $keepWeekly), static fn (DateTimeImmutable $t): string => $t->format('o-\WW')],
            [max(0, $keepMonthly), static fn (DateTimeImmutable $t): string => $t->format('Y-m')],
        ];
        foreach ($bucketKeys as [$limit, $bucketOf]) {
            if ($limit === 0) {
                continue;
            }
            $seenBuckets = [];
            foreach ($entries as $name => $ts) {
                $bucket = $bucketOf($ts);
                if (isset($seenBuckets[$bucket])) {
                    continue;
                }
                if (count($seenBuckets) >= $limit) {
                    break;
                }
                $seenBuckets[$bucket] = true;
                $keep[$name] = true; // newest in this bucket (entries are newest-first)
            }
        }

        $deletions = [];
        foreach (array_reverse(array_keys($entries)) as $name) {
            if (!isset($keep[$name])) {
                $deletions[] = $name;
            }
        }
        return $deletions;
    }
}
