<?php

declare(strict_types=1);

/**
 * CRM module settings (Phase 1).
 *
 * CRM is opt-in per tenant: users.crm_enabled defaults to 0 and the
 * sidebar section plus every CRM route/API stay hidden/blocked until
 * the user turns it on in Settings. Design adapted from the Epifive
 * whatsapp-crm data model (MIT); code is native to WhatsGateway.
 */
final class CrmSettings
{
    private static ?bool $columnExists = null;

    public static function columnExists(PDO $pdo): bool
    {
        if (self::$columnExists !== null) {
            return self::$columnExists;
        }
        try {
            $stmt = $pdo->prepare(
                'SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
            );
            $stmt->execute(['users', 'crm_enabled']);
            self::$columnExists = (int) $stmt->fetchColumn() > 0;
        } catch (Throwable) {
            self::$columnExists = false;
        }
        return self::$columnExists;
    }

    /** Safe on a pre-migration schema: CRM simply reads as disabled. */
    public static function isEnabled(PDO $pdo, int $userId): bool
    {
        if ($userId <= 0 || !self::columnExists($pdo)) {
            return false;
        }
        $stmt = $pdo->prepare('SELECT crm_enabled FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$userId]);
        return (int) ($stmt->fetchColumn() ?: 0) === 1;
    }

    public static function setEnabled(PDO $pdo, int $userId, bool $enabled): void
    {
        if (!self::columnExists($pdo)) {
            throw new RuntimeException('CRM is not available yet. Please try again after the next update.');
        }
        $pdo->prepare('UPDATE users SET crm_enabled = ? WHERE id = ?')
            ->execute([$enabled ? 1 : 0, $userId]);
    }

    /** Pure gate decision, unit-tested offline. */
    public static function gateAllows(bool $enabled): bool
    {
        return $enabled;
    }
}
