<?php

declare(strict_types=1);

/**
 * Pure CRM team role & permission checks (Phase 2 step 2).
 *
 * Role matrix:
 *  - owner:      Full access to all conversations, assignment, and team management.
 *  - supervisor: View/monitor all conversations, reply/tag/note/status, assign/reassign,
 *                and view the team roster (read-only). Cannot invite/change/remove members.
 *  - agent:      Only conversations assigned to themselves (list, search, poll, open,
 *                reply, status, tags, notes). Cannot reassign, start chats with unassigned
 *                contacts, or access team management.
 *
 * Fail-closed: unknown/empty roles receive no permissions.
 */
final class CrmPermissions
{
    public const ROLE_OWNER = 'owner';
    public const ROLE_SUPERVISOR = 'supervisor';
    public const ROLE_AGENT = 'agent';
    public const ROLES = [self::ROLE_OWNER, self::ROLE_SUPERVISOR, self::ROLE_AGENT];

    public static function normalizeRole(?string $role): ?string
    {
        $r = strtolower(trim((string) $role));
        return in_array($r, self::ROLES, true) ? $r : null;
    }

    public static function roleLabel(string $role): string
    {
        return match (self::normalizeRole($role)) {
            self::ROLE_OWNER => 'Owner',
            self::ROLE_SUPERVISOR => 'Supervisor',
            self::ROLE_AGENT => 'Agent',
            default => 'Unknown',
        };
    }

    public static function canViewAllConversations(string $role): bool
    {
        $r = self::normalizeRole($role);
        return $r === self::ROLE_OWNER || $r === self::ROLE_SUPERVISOR;
    }

    public static function canAccessConversation(string $role, int $actorUserId, ?int $assigneeUserId): bool
    {
        $r = self::normalizeRole($role);
        if ($r === self::ROLE_OWNER || $r === self::ROLE_SUPERVISOR) {
            return true;
        }
        if ($r === self::ROLE_AGENT) {
            return $actorUserId > 0 && $assigneeUserId !== null && $assigneeUserId === $actorUserId;
        }
        return false;
    }

    public static function canAssign(string $role): bool
    {
        $r = self::normalizeRole($role);
        return $r === self::ROLE_OWNER || $r === self::ROLE_SUPERVISOR;
    }

    public static function canStartNewChat(string $role): bool
    {
        $r = self::normalizeRole($role);
        return $r === self::ROLE_OWNER || $r === self::ROLE_SUPERVISOR;
    }

    public static function canViewTeam(string $role): bool
    {
        $r = self::normalizeRole($role);
        return $r === self::ROLE_OWNER || $r === self::ROLE_SUPERVISOR;
    }

    public static function canManageTeam(string $role): bool
    {
        return self::normalizeRole($role) === self::ROLE_OWNER;
    }

    public static function canManageMember(string $actorRole, bool $targetIsPrimaryOwner): bool
    {
        if ($targetIsPrimaryOwner) {
            return false;
        }
        return self::canManageTeam($actorRole);
    }

    public static function canFilterUnassigned(string $role): bool
    {
        return self::canViewAllConversations($role);
    }

    /**
     * Summary of capabilities returned to views/JSON payloads.
     *
     * @return array<string, bool>
     */
    public static function capabilities(string $role): array
    {
        return [
            'view_all' => self::canViewAllConversations($role),
            'assign' => self::canAssign($role),
            'start_chat' => self::canStartNewChat($role),
            'view_team' => self::canViewTeam($role),
            'manage_team' => self::canManageTeam($role),
        ];
    }
}
