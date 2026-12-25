<?php

declare(strict_types=1);

/**
 * CRM module settings (Phase 1).
 *
 * CRM is a workspace mode (personal / crm / api_only), mutually
 * exclusive with the Personal Assistant; REST API core stays on in
 * every mode. Sidebar + CRM routes/APIs show only in CRM mode.
 * users.crm_enabled is a legacy mirror kept in sync. Design adapted from the Epifive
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

    /** CRM on only in CRM workspace mode. Safe pre-migration. */
    public static function isEnabled(PDO $pdo, int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }
        try {
            return WorkspaceMode::current($pdo, $userId) === 'crm';
        } catch (Throwable) {
            return false;
        }
    }

    /** Legacy toggle API: enabling switches to CRM mode, disabling to API-only. */
    public static function setEnabled(PDO $pdo, int $userId, bool $enabled): void
    {
        if (!self::columnExists($pdo)) {
            throw new RuntimeException('CRM is not available yet. Please try again after the next update.');
        }
        WorkspaceMode::apply($pdo, $userId, $enabled ? 'crm' : 'api_only');
    }

    /** Pure gate decision, unit-tested offline. */
    public static function gateAllows(bool $enabled): bool
    {
        return $enabled;
    }
}
