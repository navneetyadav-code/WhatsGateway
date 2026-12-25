<?php

declare(strict_types=1);

/**
 * Generic idempotency claims for mutating API endpoints, backed by
 * api_idempotency_keys (migration 055). Claim-before-act: the first
 * caller inserts a 'processing' row under the unique
 * (user_id, endpoint, idempotency_key); concurrent duplicates see
 * 'processing', completed duplicates replay the stored response, and
 * the same key with a different request hash is a 409 conflict.
 * Failed or stale (>10 min) processing claims may be reclaimed.
 *
 * Stored response bodies must never contain secrets.
 */

final class IdempotencyConflictException extends RuntimeException
{
}

/** Stable canonical hash: recursive key sort, then SHA-256 of JSON. */
function idempotency_canonical_hash(array $data): string
{
    $canonical = static function ($value) use (&$canonical) {
        if (!is_array($value)) {
            return $value;
        }
        $isList = array_is_list($value);
        $out = [];
        foreach ($value as $k => $v) {
            $out[$k] = $canonical($v);
        }
        if (!$isList) {
            ksort($out);
        }
        return $out;
    };
    return hash('sha256', (string) json_encode($canonical($data), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

function idempotency_is_legacy_schema_error(PDOException $e): bool
{
    // 1146 table missing (pre-055), 1054 unknown column.
    return in_array((int) ($e->errorInfo[1] ?? 0), [1146, 1054], true);
}

/**
 * @return array{state:string,legacy:bool,response_status:?int,response_body:?array,resource_id:?string}
 * @throws IdempotencyConflictException same key, different request hash
 */
function idempotency_claim(PDO $pdo, int $userId, string $endpoint, string $key, string $requestHash): array
{
    try {
        $stmt = $pdo->prepare(
            "INSERT INTO api_idempotency_keys (user_id, endpoint, idempotency_key, request_hash, status)
             VALUES (?, ?, ?, ?, 'processing')"
        );
        $stmt->execute([$userId, $endpoint, $key, $requestHash]);
        return ['state' => 'claimed', 'legacy' => false, 'response_status' => null, 'response_body' => null, 'resource_id' => null];
    } catch (PDOException $e) {
        if (idempotency_is_legacy_schema_error($e)) {
            // Pre-055 schema: proceed without the claim (deploy order
            // says migrate first; this keeps old installs working).
            return ['state' => 'claimed', 'legacy' => true, 'response_status' => null, 'response_body' => null, 'resource_id' => null];
        }
        if ((int) ($e->errorInfo[1] ?? 0) !== 1062) {
            throw $e;
        }
    }

    $stmt = $pdo->prepare(
        'SELECT request_hash, status, response_status, response_body, resource_id, updated_at
         FROM api_idempotency_keys WHERE user_id = ? AND endpoint = ? AND idempotency_key = ? LIMIT 1'
    );
    $stmt->execute([$userId, $endpoint, $key]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        // Row vanished between insert conflict and select: treat as
        // in-flight so the caller retries rather than double-acting.
        return ['state' => 'processing', 'legacy' => false, 'response_status' => null, 'response_body' => null, 'resource_id' => null];
    }
    if (!hash_equals((string) $row['request_hash'], $requestHash)) {
        throw new IdempotencyConflictException('Idempotency-Key was already used with a different request.');
    }
    if ($row['status'] === 'completed') {
        $body = json_decode((string) ($row['response_body'] ?? ''), true);
        return [
            'state' => 'replay', 'legacy' => false,
            'response_status' => $row['response_status'] !== null ? (int) $row['response_status'] : 200,
            'response_body' => is_array($body) ? $body : null,
            'resource_id' => $row['resource_id'] !== null ? (string) $row['resource_id'] : null,
        ];
    }
    $stale = strtotime((string) $row['updated_at']) < time() - 600;
    if ($row['status'] === 'failed' || $stale) {
        $reclaim = $pdo->prepare(
            "UPDATE api_idempotency_keys SET status = 'processing', updated_at = NOW()
             WHERE user_id = ? AND endpoint = ? AND idempotency_key = ? AND status = ? AND updated_at = ?"
        );
        $reclaim->execute([$userId, $endpoint, $key, $row['status'], $row['updated_at']]);
        if ($reclaim->rowCount() > 0) {
            return ['state' => 'claimed', 'legacy' => false, 'response_status' => null, 'response_body' => null, 'resource_id' => null];
        }
    }
    return ['state' => 'processing', 'legacy' => false, 'response_status' => null, 'response_body' => null, 'resource_id' => null];
}

function idempotency_complete(PDO $pdo, int $userId, string $endpoint, string $key, int $responseStatus, array $responseBody, ?string $resourceId = null): void
{
    try {
        $stmt = $pdo->prepare(
            "UPDATE api_idempotency_keys
             SET status = 'completed', response_status = ?, response_body = ?, resource_id = ?, updated_at = NOW()
             WHERE user_id = ? AND endpoint = ? AND idempotency_key = ? AND status = 'processing'"
        );
        $stmt->execute([
            $responseStatus,
            json_encode($responseBody, JSON_UNESCAPED_SLASHES),
            $resourceId,
            $userId, $endpoint, $key,
        ]);
    } catch (PDOException $e) {
        if (!idempotency_is_legacy_schema_error($e)) {
            throw $e;
        }
    }
}

function idempotency_fail(PDO $pdo, int $userId, string $endpoint, string $key): void
{
    try {
        $stmt = $pdo->prepare(
            "UPDATE api_idempotency_keys SET status = 'failed', updated_at = NOW()
             WHERE user_id = ? AND endpoint = ? AND idempotency_key = ? AND status = 'processing'"
        );
        $stmt->execute([$userId, $endpoint, $key]);
    } catch (PDOException $e) {
        if (!idempotency_is_legacy_schema_error($e)) {
            throw $e;
        }
    }
}

/** Read + validate the Idempotency-Key header/body field, or null. */
function idempotency_key_from_request(array $data = []): ?string
{
    return normalize_idempotency_key($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? ($data['idempotency_key'] ?? null));
}
