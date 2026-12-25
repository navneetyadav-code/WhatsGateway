<?php

declare(strict_types=1);

/**
 * Shared list-pagination bounds. Every list endpoint/dashboard list is
 * bounded; truncation is detectable via total/has_more/next_offset.
 * Additive response fields only: existing keys keep their meaning
 * (`count` stays the number of rows in this page).
 */
function pagination_limit(mixed $raw, int $default = 100, int $max = 250): int
{
    if ($raw === null || $raw === '' || !is_numeric($raw)) {
        return max(1, min($max, $default));
    }
    return max(1, min($max, (int) $raw));
}

function pagination_offset(mixed $raw): int
{
    if ($raw === null || $raw === '' || !is_numeric($raw)) {
        return 0;
    }
    return max(0, min(1000000, (int) $raw));
}

/** @return array{total:int,limit:int,offset:int,has_more:bool,next_offset:?int} */
function pagination_meta(int $total, int $limit, int $offset): array
{
    $hasMore = ($offset + $limit) < $total;
    return [
        'total' => $total,
        'limit' => $limit,
        'offset' => $offset,
        'has_more' => $hasMore,
        'next_offset' => $hasMore ? $offset + $limit : null,
    ];
}

/**
 * Dashboard page clamp: given a requested 1-based page and a total,
 * return [page, totalPages, offset] with page clamped into range.
 *
 * @return array{0:int,1:int,2:int}
 */
function pagination_clamp_page(int $requestedPage, int $total, int $perPage): array
{
    $perPage = max(1, $perPage);
    $totalPages = max(1, (int) ceil(max(0, $total) / $perPage));
    $page = max(1, min($requestedPage, $totalPages));
    return [$page, $totalPages, ($page - 1) * $perPage];
}

/** Escape a user search term for LIKE (MySQL default backslash escape). */
function pagination_like_term(string $search): string
{
    return '%' . addcslashes(trim($search), '%_\\') . '%';
}
