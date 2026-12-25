<?php
declare(strict_types=1);
/**
 * Workspace modes are mutually exclusive:
 *  personal = Personal Assistant + REST API core, CRM off
 *  crm      = CRM + REST API core, Personal Assistant off
 *  api_only = REST API core only, assistant + CRM off
 * REST API/webhooks/queue are core and stay ON in every mode.
 * Switching preserves all data; only visibility/auto-reply gates move.
 */
final class WorkspaceMode
{
    public const MODES = ['personal', 'crm', 'api_only'];

    public static function normalize(?string $mode): string
    {
        $mode = trim((string) $mode);
        return in_array($mode, self::MODES, true) ? $mode : 'api_only';
    }

    public static function assistantOn(string $mode): bool
    {
        return self::normalize($mode) === 'personal';
    }

    public static function crmOn(string $mode): bool
    {
        return self::normalize($mode) === 'crm';
    }

    /** REST API core is always on, in every mode. */
    public static function apiOn(string $mode): bool
    {
        return true;
    }

    public static function label(string $mode): string
    {
        return match (self::normalize($mode)) {
            'personal' => 'Personal Assistant',
            'crm' => 'CRM',
            default => 'REST API & Webhooks',
        };
    }

    /**
     * Apply a mode switch: users.workspace_mode + legacy crm_enabled
     * mirror + assistant enable flags. No data is deleted.
     */
    public static function apply(PDO $pdo, int $userId, string $mode, string $ownerName = 'Boss'): string
    {
        $mode = self::normalize($mode);
        $pdo->prepare('UPDATE users SET workspace_mode = ?, crm_enabled = ? WHERE id = ?')
            ->execute([$mode, $mode === 'crm' ? 1 : 0, $userId]);
        $enabled = $mode === 'personal' ? 1 : 0;
        $pdo->prepare(
            'INSERT INTO ai_agent_settings (user_id, enabled, auto_reply_enabled, provider_priority, agent_mode, owner_name)
             VALUES (?, ?, ?, "gemini", "personal", ?)
             ON DUPLICATE KEY UPDATE enabled = VALUES(enabled),
               auto_reply_enabled = VALUES(auto_reply_enabled), agent_mode = "personal"'
        )->execute([$userId, $enabled, $enabled, $ownerName !== '' ? $ownerName : 'Boss']);
        return $mode;
    }

    public static function current(PDO $pdo, int $userId): string
    {
        $stmt = $pdo->prepare('SELECT workspace_mode FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$userId]);
        return self::normalize((string) ($stmt->fetchColumn() ?: 'api_only'));
    }
}
