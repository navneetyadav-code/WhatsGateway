<?php

declare(strict_types=1);

/**
 * Encrypted, Hashed Database Session Handler
 *
 * Security invariants:
 * - Stores id_hash = SHA-256(session_id), never the raw session ID.
 * - Encrypts session payload with encrypt_credential() (APP_KEY).
 * - Enforces both absolute expiry (7 days default) and idle timeout (48h default) server-side on read.
 * - Throttles last_activity writes and skips unchanged payload writes.
 * - Fails closed: if DB is unreachable or decryption fails, returns '' (logged out).
 */
final class DatabaseSessionHandler implements SessionHandlerInterface
{
    /** @var callable(): PDO */
    private $pdoFactory;
    private int $absoluteTtlSeconds;
    private int $idleTtlSeconds;
    private int $activityThrottleSeconds;

    /** @var array<string, array{data: string, last_activity: int}> */
    private array $loaded = [];

    /**
     * @param callable(): PDO $pdoFactory
     */
    public function __construct(
        callable $pdoFactory,
        int $absoluteTtlSeconds = 604800,
        int $idleTtlSeconds = 172800,
        int $activityThrottleSeconds = 300
    ) {
        $this->pdoFactory = $pdoFactory;
        $this->absoluteTtlSeconds = max(60, $absoluteTtlSeconds);
        $this->idleTtlSeconds = max(60, $idleTtlSeconds);
        $this->activityThrottleSeconds = max(0, $activityThrottleSeconds);
    }

    public static function hashSessionId(string $sessionId): string
    {
        return hash('sha256', $sessionId);
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string
    {
        if ($id === '') {
            return '';
        }

        $idHash = self::hashSessionId($id);

        try {
            $pdo = ($this->pdoFactory)();
            $stmt = $pdo->prepare('SELECT payload, last_activity, expires_at FROM web_sessions WHERE id_hash = ? LIMIT 1');
            $stmt->execute([$idHash]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$row) {
                return '';
            }

            $now = time();
            $expiresTs = strtotime((string) ($row['expires_at'] ?? '') . ' UTC');
            $lastActivityTs = strtotime((string) ($row['last_activity'] ?? '') . ' UTC');

            if ($expiresTs === false || $expiresTs <= $now || $lastActivityTs === false || ($now - $lastActivityTs) > $this->idleTtlSeconds) {
                $del = $pdo->prepare('DELETE FROM web_sessions WHERE id_hash = ?');
                $del->execute([$idHash]);
                return '';
            }

            $encrypted = (string) ($row['payload'] ?? '');
            if ($encrypted === '') {
                $this->loaded[$idHash] = ['data' => '', 'last_activity' => $lastActivityTs];
                return '';
            }

            $plaintext = decrypt_credential($encrypted);
            if ($plaintext === '') {
                // Fail closed if payload cannot be decrypted (e.g., tampered or wrong key)
                $del = $pdo->prepare('DELETE FROM web_sessions WHERE id_hash = ?');
                $del->execute([$idHash]);
                return '';
            }

            $this->loaded[$idHash] = ['data' => $plaintext, 'last_activity' => $lastActivityTs];
            return $plaintext;
        } catch (Throwable) {
            // Fail closed: never silently fall back to file sessions
            return '';
        }
    }

    public function write(string $id, string $data): bool
    {
        if ($id === '') {
            return false;
        }

        $idHash = self::hashSessionId($id);
        $now = time();

        if ($data === '' && !isset($this->loaded[$idHash])) {
            return true;
        }

        if (
            isset($this->loaded[$idHash])
            && $this->loaded[$idHash]['data'] === $data
            && ($now - $this->loaded[$idHash]['last_activity']) < $this->activityThrottleSeconds
        ) {
            return true;
        }

        try {
            $pdo = ($this->pdoFactory)();
            $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $encrypted = $data === '' ? '' : encrypt_credential($data);
            $nowStr = gmdate('Y-m-d H:i:s', $now);
            $expiresStr = gmdate('Y-m-d H:i:s', $now + $this->absoluteTtlSeconds);
            $userId = isset($_SESSION['user_id']) && (int) $_SESSION['user_id'] > 0
                ? (int) $_SESSION['user_id']
                : null;

            if ($driver === 'sqlite') {
                $stmt = $pdo->prepare(
                    'INSERT INTO web_sessions (id_hash, user_id, payload, last_activity, expires_at)
                     VALUES (?, ?, ?, ?, ?)
                     ON CONFLICT(id_hash) DO UPDATE SET
                       user_id = excluded.user_id,
                       payload = excluded.payload,
                       last_activity = excluded.last_activity,
                       expires_at = excluded.expires_at'
                );
            } else {
                $stmt = $pdo->prepare(
                    'INSERT INTO web_sessions (id_hash, user_id, payload, last_activity, expires_at)
                     VALUES (?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE
                       user_id = VALUES(user_id),
                       payload = VALUES(payload),
                       last_activity = VALUES(last_activity),
                       expires_at = VALUES(expires_at)'
                );
            }

            $stmt->execute([$idHash, $userId, $encrypted, $nowStr, $expiresStr]);
            $this->loaded[$idHash] = ['data' => $data, 'last_activity' => $now];
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function destroy(string $id): bool
    {
        if ($id === '') {
            return true;
        }

        $idHash = self::hashSessionId($id);
        unset($this->loaded[$idHash]);

        try {
            $pdo = ($this->pdoFactory)();
            $stmt = $pdo->prepare('DELETE FROM web_sessions WHERE id_hash = ?');
            $stmt->execute([$idHash]);
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function gc(int $max_lifetime): int|false
    {
        try {
            $pdo = ($this->pdoFactory)();
            $nowStr = gmdate('Y-m-d H:i:s');
            $idleCutoffStr = gmdate('Y-m-d H:i:s', time() - $this->idleTtlSeconds);
            $stmt = $pdo->prepare('DELETE FROM web_sessions WHERE expires_at <= ? OR last_activity < ?');
            $stmt->execute([$nowStr, $idleCutoffStr]);
            return $stmt->rowCount();
        } catch (Throwable) {
            return false;
        }
    }
}

/**
 * Invalidate all DB-backed sessions for a user (optionally keeping the current session).
 */
function invalidate_user_sessions(int $userId, ?string $exceptSessionId = null, ?PDO $pdo = null): int
{
    if ($userId <= 0) {
        return 0;
    }

    try {
        $db = $pdo ?? Database::pdo();
        if ($exceptSessionId !== null && $exceptSessionId !== '') {
            $keepHash = DatabaseSessionHandler::hashSessionId($exceptSessionId);
            $stmt = $db->prepare('DELETE FROM web_sessions WHERE user_id = ? AND id_hash != ?');
            $stmt->execute([$userId, $keepHash]);
        } else {
            $stmt = $db->prepare('DELETE FROM web_sessions WHERE user_id = ?');
            $stmt->execute([$userId]);
        }
        return $stmt->rowCount();
    } catch (Throwable) {
        return 0;
    }
}
