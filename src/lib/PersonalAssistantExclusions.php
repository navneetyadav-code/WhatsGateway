<?php
declare(strict_types=1);

/**
 * Tenant-scoped, assistant-only exclusions; independent of messaging consent.
 */
final class PersonalAssistantExclusions
{
    public function __construct(private PDO $pdo)
    {
    }

    /** Require the complete international number; never match by suffix. */
    public static function normalizePhone(mixed $input): ?string
    {
        if (!is_string($input) || strlen($input) > 64) {
            return null;
        }
        $input = trim($input);
        if (!preg_match('/^\+?[0-9][0-9 ()-]*$/D', $input)) {
            return null;
        }
        $digits = preg_replace('/[ ()+-]/', '', $input);
        if (!str_starts_with($input, '+') && str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }
        return preg_match('/^[1-9][0-9]{7,14}$/D', $digits) ? $digits : null;
    }

    /** @return list<string> */
    public function listForUser(int $userId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT phone FROM personal_assistant_exclusions WHERE user_id = ? ORDER BY phone'
        );
        $stmt->execute([$userId]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    public function add(int $userId, string $phone): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO personal_assistant_exclusions (user_id, phone) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE phone = VALUES(phone)'
        );
        $stmt->execute([$userId, $phone]);
    }

    public function remove(int $userId, string $phone): void
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM personal_assistant_exclusions WHERE user_id = ? AND phone = ?'
        );
        $stmt->execute([$userId, $phone]);
    }
}
