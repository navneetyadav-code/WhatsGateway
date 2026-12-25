<?php

declare(strict_types=1);

/**
 * Shared Dashboard Request Context
 *
 * Memoizes per-request user workspace mode, initials, and WhatsApp session status
 * so layout, sidebar, dispatcher, and data loaders never re-query identical rows.
 */
final class DashboardContext
{
    /** @var array<int, array<string, mixed>> */
    private static array $userContextCache = [];

    /** @var array<int, array<string, mixed>> */
    private static array $deviceSessionCache = [];

    public static function forUser(?array $user): array
    {
        $userId = (int) ($user['id'] ?? 0);
        if ($userId <= 0) {
            return [
                'userId' => 0,
                'initials' => 'AD',
                'avatar' => '',
                'agentMode' => 'personal',
                'workspaceMode' => 'api_only',
                'isPersonalMode' => false,
                'isApiOnly' => true,
                'isSupportMode' => false,
                'isCrmMode' => false,
            ];
        }

        if (isset(self::$userContextCache[$userId])) {
            return self::$userContextCache[$userId];
        }

        $parts = preg_split('/\s+/', trim((string) ($user['name'] ?? 'Admin'))) ?: [];
        $initials = strtoupper(substr($parts[0] ?? 'A', 0, 1) . substr($parts[1] ?? 'D', 0, 1));

        $pdo = Database::pdo();
        $workspaceMode = (string) ($user['workspace_mode'] ?? '');
        $agentMode = 'personal';

        try {
            if ($workspaceMode === '') {
                $uStmt = $pdo->prepare('SELECT workspace_mode FROM users WHERE id = ? LIMIT 1');
                $uStmt->execute([$userId]);
                $workspaceMode = (string) ($uStmt->fetchColumn() ?: '');
            }
            $modeStmt = $pdo->prepare('SELECT agent_mode FROM ai_agent_settings WHERE user_id = ? LIMIT 1');
            $modeStmt->execute([$userId]);
            $agentMode = (string) ($modeStmt->fetchColumn() ?: 'personal');
        } catch (\Throwable) {
        }

        // Modes: personal / crm / api_only. Legacy 'support' or any
        // missing/invalid value resolves to api_only.
        $workspaceMode = WorkspaceMode::normalize($workspaceMode);
        if ($agentMode !== 'personal') {
            $agentMode = 'personal';
        }

        return self::$userContextCache[$userId] = [
            'userId' => $userId,
            'initials' => $initials,
            'avatar' => Profile::avatarDataUri($user),
            'agentMode' => $agentMode,
            'workspaceMode' => $workspaceMode,
            'isPersonalMode' => ($workspaceMode === 'personal'),
            'isApiOnly' => ($workspaceMode === 'api_only'),
            'isSupportMode' => false,
            'isCrmMode' => ($workspaceMode === 'crm'),
        ];
    }

    public static function deviceSession(int $userId, array $defaults = []): array
    {
        if (isset(self::$deviceSessionCache[$userId])) {
            return self::$deviceSessionCache[$userId];
        }

        $stmt = Database::pdo()->prepare('SELECT * FROM whatsapp_sessions WHERE user_id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $session = $stmt->fetch() ?: array_merge(['status' => 'idle'], $defaults);

        $sleeping = !empty($session['sleeping']);
        $hasIdentity = !empty($session['phone']) || !empty($session['push_name']);
        $connected = (($session['status'] ?? 'idle') === 'connected') || ($sleeping && $hasIdentity);

        return self::$deviceSessionCache[$userId] = [
            'session' => $session,
            'deviceSleeping' => $sleeping,
            'deviceHasIdentity' => $hasIdentity,
            'deviceConnected' => $connected,
        ];
    }
}

