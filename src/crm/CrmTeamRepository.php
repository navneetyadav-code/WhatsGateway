<?php

declare(strict_types=1);

/**
 * CRM team membership data access & workspace context resolution
 * (Phase 2 step 2). Every query is strictly scoped by tenant_user_id.
 *
 * The primary workspace owner (users.id = tenant_user_id) is implicitly
 * an active 'owner' and cannot be demoted, deactivated, or removed.
 * Existing owner logins and workspace modes remain untouched.
 */
final class CrmTeamRepository
{
    public const STATUSES = ['pending', 'active', 'deactivated'];
    public const INVITE_TTL_DAYS = 7;

    /** @var array<int, bool> */
    private static array $tableExistsCache = [];

    public function __construct(private PDO $pdo)
    {
    }

    public static function resetCache(): void
    {
        self::$tableExistsCache = [];
    }

    public static function normalizeEmail(?string $email): string
    {
        $e = trim((string) $email);
        return function_exists('mb_strtolower') ? mb_strtolower($e) : strtolower($e);
    }

    public static function isValidEmail(string $email): bool
    {
        return $email !== '' && strlen($email) <= 190 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    public static function normalizeRole(?string $role): ?string
    {
        return CrmPermissions::normalizeRole($role);
    }

    public static function normalizeStatus(?string $status): ?string
    {
        $s = strtolower(trim((string) $status));
        return in_array($s, self::STATUSES, true) ? $s : null;
    }

    public static function statusLabel(string $status): string
    {
        return match (strtolower(trim($status))) {
            'active' => 'Active',
            'pending' => 'Pending invite',
            'deactivated' => 'Deactivated',
            default => ucfirst($status),
        };
    }

    public static function tableExists(PDO $pdo): bool
    {
        $key = spl_object_id($pdo);
        if (array_key_exists($key, self::$tableExistsCache)) {
            return self::$tableExistsCache[$key];
        }
        try {
            $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $stmt = $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'crm_team_members'");
            } else {
                $stmt = $pdo->prepare(
                    'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
                );
                $stmt->execute(['crm_team_members']);
            }
            self::$tableExistsCache[$key] = ((int) $stmt->fetchColumn()) > 0;
        } catch (Throwable) {
            self::$tableExistsCache[$key] = false;
        }
        return self::$tableExistsCache[$key];
    }

    /**
     * Claim any unexpired pending invites whose email matches this user.
     * Safe to call on login, registration, and workspace resolution.
     */
    public function claimPendingInvites(int $userId, string $email): int
    {
        $email = self::normalizeEmail($email);
        if ($userId <= 0 || !self::isValidEmail($email) || !self::tableExists($this->pdo)) {
            return 0;
        }
        try {
            $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $nowExpr = "datetime('now')";
                $expiryCheck = "(invite_expires_at IS NULL OR invite_expires_at >= datetime('now'))";
            } else {
                $nowExpr = 'NOW()';
                $expiryCheck = '(invite_expires_at IS NULL OR invite_expires_at >= NOW())';
            }
            $stmt = $this->pdo->prepare(
                "UPDATE crm_team_members
                 SET member_user_id = ?,
                     status = 'active',
                     accepted_at = {$nowExpr},
                     invite_token_hash = NULL,
                     invite_expires_at = NULL
                 WHERE email = ?
                   AND tenant_user_id <> ?
                   AND status = 'pending'
                   AND member_user_id IS NULL
                   AND {$expiryCheck}"
            );
            $stmt->execute([$userId, $email, $userId]);
            return $stmt->rowCount();
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * Safe static wrapper used by Auth flows so pre-migration or transient
     * DB issues never break login/registration.
     */
    public static function claimPendingInvitesSafely(PDO $pdo, int $userId, string $email): int
    {
        try {
            return (new self($pdo))->claimPendingInvites($userId, $email);
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * List all CRM-enabled workspaces this user can access: their own
     * workspace if in CRM mode, plus any tenant CRM workspace where they
     * have an active team membership.
     *
     * @return array<int, array<string, mixed>>
     */
    public function accessibleWorkspaces(int $actorUserId, string $actorEmail = ''): array
    {
        if ($actorUserId <= 0) {
            return [];
        }
        $workspaces = [];
        $seen = [];

        $ownStmt = $this->pdo->prepare('SELECT id, name, email, workspace_mode FROM users WHERE id = ? LIMIT 1');
        $ownStmt->execute([$actorUserId]);
        $own = $ownStmt->fetch(PDO::FETCH_ASSOC);
        if ($own && WorkspaceMode::normalize((string) ($own['workspace_mode'] ?? '')) === 'crm') {
            $workspaces[] = [
                'tenant_user_id' => (int) $own['id'],
                'tenant_name' => (string) ($own['name'] ?? 'My Workspace'),
                'tenant_email' => (string) ($own['email'] ?? ''),
                'role' => CrmPermissions::ROLE_OWNER,
                'is_primary_owner' => true,
            ];
            $seen[(int) $own['id']] = true;
        }

        if ($actorEmail !== '') {
            $this->claimPendingInvites($actorUserId, $actorEmail);
        }

        if (self::tableExists($this->pdo)) {
            $stmt = $this->pdo->prepare(
                "SELECT m.tenant_user_id, m.role, u.name AS tenant_name, u.email AS tenant_email
                 FROM crm_team_members m
                 JOIN users u ON u.id = m.tenant_user_id
                 WHERE m.member_user_id = ?
                   AND m.status = 'active'
                   AND u.workspace_mode = 'crm'
                 ORDER BY m.id ASC"
            );
            $stmt->execute([$actorUserId]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $tid = (int) $row['tenant_user_id'];
                if (isset($seen[$tid])) {
                    continue;
                }
                $role = CrmPermissions::normalizeRole((string) ($row['role'] ?? ''));
                if ($role === null) {
                    continue;
                }
                $workspaces[] = [
                    'tenant_user_id' => $tid,
                    'tenant_name' => (string) ($row['tenant_name'] ?? 'Workspace'),
                    'tenant_email' => (string) ($row['tenant_email'] ?? ''),
                    'role' => $role,
                    'is_primary_owner' => false,
                ];
                $seen[$tid] = true;
            }
        }

        return $workspaces;
    }

    /**
     * Resolve the active CRM context for the logged-in user.
     *
     * Always defaults to the user's own CRM workspace when they own one
     * (preserving existing owner behavior). If they explicitly switched
     * to another accessible workspace via session, or only belong to team
     * workspaces, resolves to that tenant with their live DB role.
     *
     * @return array{actor_user_id:int,tenant_user_id:int,role:string,is_primary_owner:bool,tenant_name:string,workspaces:array<int,array<string,mixed>>}|null
     */
    public function resolveContext(int $actorUserId, string $actorEmail = '', ?int $preferredTenantId = null): ?array
    {
        $workspaces = $this->accessibleWorkspaces($actorUserId, $actorEmail);
        if ($workspaces === []) {
            return null;
        }

        $chosen = null;
        if ($preferredTenantId !== null && $preferredTenantId > 0) {
            foreach ($workspaces as $ws) {
                if ((int) $ws['tenant_user_id'] === $preferredTenantId) {
                    $chosen = $ws;
                    break;
                }
            }
        }
        if ($chosen === null) {
            $chosen = $workspaces[0];
        }

        return [
            'actor_user_id' => $actorUserId,
            'tenant_user_id' => (int) $chosen['tenant_user_id'],
            'role' => (string) $chosen['role'],
            'is_primary_owner' => (bool) $chosen['is_primary_owner'],
            'tenant_name' => (string) $chosen['tenant_name'],
            'workspaces' => $workspaces,
        ];
    }

    /**
     * Resolve context from a user row + optional session array (convenience).
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed>|null $session
     * @return array{actor_user_id:int,tenant_user_id:int,role:string,is_primary_owner:bool,tenant_name:string,workspaces:array<int,array<string,mixed>>}|null
     */
    public static function resolveFromSession(PDO $pdo, array $user, ?array $session = null): ?array
    {
        $actorId = (int) ($user['id'] ?? 0);
        if ($actorId <= 0) {
            return null;
        }
        $preferred = null;
        if (is_array($session) && isset($session['crm_tenant_user_id']) && is_numeric($session['crm_tenant_user_id'])) {
            $preferred = (int) $session['crm_tenant_user_id'];
        }
        return (new self($pdo))->resolveContext($actorId, (string) ($user['email'] ?? ''), $preferred);
    }

    /**
     * List all members of a tenant workspace: primary owner first, then
     * rows from crm_team_members. Never exposes invite_token_hash.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listMembers(int $tenantUserId): array
    {
        $members = [];
        $ownerStmt = $this->pdo->prepare('SELECT id, name, email, created_at FROM users WHERE id = ? LIMIT 1');
        $ownerStmt->execute([$tenantUserId]);
        $owner = $ownerStmt->fetch(PDO::FETCH_ASSOC);
        if ($owner) {
            $members[] = [
                'id' => 0,
                'member_user_id' => (int) $owner['id'],
                'name' => (string) ($owner['name'] ?? 'Owner'),
                'email' => (string) ($owner['email'] ?? ''),
                'role' => CrmPermissions::ROLE_OWNER,
                'role_label' => CrmPermissions::roleLabel(CrmPermissions::ROLE_OWNER),
                'status' => 'active',
                'status_label' => 'Active',
                'is_primary_owner' => true,
                'invite_expires_at' => null,
                'accepted_at' => $owner['created_at'] ?? null,
                'deactivated_at' => null,
                'created_at' => $owner['created_at'] ?? null,
            ];
        }

        if (!self::tableExists($this->pdo)) {
            return $members;
        }

        $stmt = $this->pdo->prepare(
            "SELECT m.id, m.member_user_id, m.email, m.display_name, m.role, m.status,
                    m.invite_expires_at, m.accepted_at, m.deactivated_at, m.created_at,
                    u.name AS user_name
             FROM crm_team_members m
             LEFT JOIN users u ON u.id = m.member_user_id
             WHERE m.tenant_user_id = ?
             ORDER BY
               CASE m.status WHEN 'active' THEN 0 WHEN 'pending' THEN 1 ELSE 2 END,
               CASE m.role WHEN 'owner' THEN 0 WHEN 'supervisor' THEN 1 ELSE 2 END,
               m.id ASC"
        );
        $stmt->execute([$tenantUserId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $name = trim((string) ($row['user_name'] ?? ''));
            if ($name === '') {
                $name = trim((string) ($row['display_name'] ?? ''));
            }
            if ($name === '') {
                $local = explode('@', (string) ($row['email'] ?? ''))[0] ?? '';
                $name = $local !== '' ? $local : 'Member';
            }
            $role = CrmPermissions::normalizeRole((string) ($row['role'] ?? 'agent')) ?? CrmPermissions::ROLE_AGENT;
            $status = self::normalizeStatus((string) ($row['status'] ?? 'pending')) ?? 'pending';
            $members[] = [
                'id' => (int) $row['id'],
                'member_user_id' => $row['member_user_id'] !== null ? (int) $row['member_user_id'] : null,
                'name' => $name,
                'email' => (string) ($row['email'] ?? ''),
                'role' => $role,
                'role_label' => CrmPermissions::roleLabel($role),
                'status' => $status,
                'status_label' => self::statusLabel($status),
                'is_primary_owner' => false,
                'invite_expires_at' => $row['invite_expires_at'] ?? null,
                'accepted_at' => $row['accepted_at'] ?? null,
                'deactivated_at' => $row['deactivated_at'] ?? null,
                'created_at' => $row['created_at'] ?? null,
            ];
        }

        return $members;
    }

    /**
     * Active assignable users (primary owner + active team members).
     *
     * @return array<int, array{user_id:int,name:string,email:string,role:string,is_primary_owner:bool}>
     */
    public function assignableMembers(int $tenantUserId): array
    {
        $out = [];
        foreach ($this->listMembers($tenantUserId) as $m) {
            if (($m['status'] ?? '') !== 'active' || empty($m['member_user_id'])) {
                continue;
            }
            $out[] = [
                'user_id' => (int) $m['member_user_id'],
                'name' => (string) $m['name'],
                'email' => (string) $m['email'],
                'role' => (string) $m['role'],
                'is_primary_owner' => !empty($m['is_primary_owner']),
            ];
        }
        return $out;
    }

    /** @return array<int, int> */
    public function assignableUserIds(int $tenantUserId): array
    {
        $ids = [$tenantUserId];
        foreach ($this->assignableMembers($tenantUserId) as $m) {
            $id = (int) $m['user_id'];
            if ($id > 0 && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /** @return array<int, string> Map of user_id => display name for UI/history labels. */
    public function memberLabels(int $tenantUserId): array
    {
        $labels = [];
        foreach ($this->listMembers($tenantUserId) as $m) {
            $uid = (int) ($m['member_user_id'] ?? 0);
            if ($uid > 0) {
                $labels[$uid] = (string) $m['name'];
            }
        }
        return $labels;
    }

    /**
     * Member counts for the Team page summary cards.
     *
     * @return array{total:int,active:int,pending:int,deactivated:int,owners:int,supervisors:int,agents:int}
     */
    public function stats(int $tenantUserId): array
    {
        $stats = [
            'total' => 0,
            'active' => 0,
            'pending' => 0,
            'deactivated' => 0,
            'owners' => 0,
            'supervisors' => 0,
            'agents' => 0,
        ];
        foreach ($this->listMembers($tenantUserId) as $m) {
            $stats['total']++;
            $status = (string) ($m['status'] ?? '');
            if (isset($stats[$status])) {
                $stats[$status]++;
            }
            if ($status === 'active') {
                match ((string) ($m['role'] ?? '')) {
                    CrmPermissions::ROLE_OWNER => $stats['owners']++,
                    CrmPermissions::ROLE_SUPERVISOR => $stats['supervisors']++,
                    CrmPermissions::ROLE_AGENT => $stats['agents']++,
                    default => null,
                };
            }
        }
        return $stats;
    }

    public function memberById(int $tenantUserId, int $memberRowId): ?array
    {
        if ($memberRowId <= 0 || !self::tableExists($this->pdo)) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT m.id, m.tenant_user_id, m.member_user_id, m.email, m.display_name, m.role, m.status,
                    m.invite_expires_at, m.accepted_at, m.deactivated_at, m.created_at,
                    u.name AS user_name
             FROM crm_team_members m
             LEFT JOIN users u ON u.id = m.member_user_id
             WHERE m.tenant_user_id = ? AND m.id = ?
             LIMIT 1'
        );
        $stmt->execute([$tenantUserId, $memberRowId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Invite a user by email to the tenant's CRM team.
     *  - Existing registered user -> added immediately as 'active'.
     *  - Unknown email -> creates 'pending' invite with SHA-256 hashed token
     *    (raw token returned once in result['invite_token'], never stored).
     *  - Existing pending invite -> refreshes token & updates role.
     *  - Existing deactivated member -> reactivates (or refreshes pending invite).
     *
     * @return array{outcome:string,member:array<string,mixed>,invite_token:?string}
     */
    public function inviteByEmail(
        int $tenantUserId,
        int $actorUserId,
        string $email,
        string $role,
        ?string $displayName = null
    ): array {
        if (!self::tableExists($this->pdo)) {
            throw new RuntimeException('Team members are not available yet. Run database migrations (062).');
        }
        $email = self::normalizeEmail($email);
        if (!self::isValidEmail($email)) {
            throw new InvalidArgumentException('Enter a valid email address.');
        }
        $normalizedRole = self::normalizeRole($role);
        if ($normalizedRole === null) {
            throw new InvalidArgumentException('Choose a valid role: Owner, Supervisor or Agent.');
        }
        $cleanName = $displayName !== null ? mb_substr(trim($displayName), 0, 120) : '';
        if ($cleanName === '') {
            $cleanName = null;
        }

        // Cannot invite the primary workspace owner into their own team.
        $ownerStmt = $this->pdo->prepare('SELECT id, email FROM users WHERE id = ? LIMIT 1');
        $ownerStmt->execute([$tenantUserId]);
        $owner = $ownerStmt->fetch(PDO::FETCH_ASSOC);
        if (!$owner) {
            throw new InvalidArgumentException('Workspace owner not found.');
        }
        if (self::normalizeEmail((string) ($owner['email'] ?? '')) === $email) {
            throw new InvalidArgumentException('This email belongs to the workspace owner.');
        }

        // Check existing membership row in this tenant.
        $existingStmt = $this->pdo->prepare(
            'SELECT id, member_user_id, status FROM crm_team_members WHERE tenant_user_id = ? AND email = ? LIMIT 1'
        );
        $existingStmt->execute([$tenantUserId, $email]);
        $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);

        // Look up whether the email already belongs to a registered user.
        $userStmt = $this->pdo->prepare('SELECT id, name FROM users WHERE email = ? LIMIT 1');
        $userStmt->execute([$email]);
        $foundUser = $userStmt->fetch(PDO::FETCH_ASSOC);
        $foundUserId = $foundUser ? (int) $foundUser['id'] : null;
        $foundUserName = $foundUser ? trim((string) ($foundUser['name'] ?? '')) : '';

        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $nowExpr = $driver === 'sqlite' ? "datetime('now')" : 'NOW()';
        $expiryExpr = $driver === 'sqlite'
            ? "datetime('now', '+" . self::INVITE_TTL_DAYS . " days')"
            : 'DATE_ADD(NOW(), INTERVAL ' . self::INVITE_TTL_DAYS . ' DAY)';

        if ($existing) {
            $rowId = (int) $existing['id'];
            $existingStatus = (string) ($existing['status'] ?? '');
            if ($existingStatus === 'active') {
                throw new InvalidArgumentException('This user is already an active member of the team.');
            }
            if ($foundUserId !== null && $foundUserId !== $tenantUserId) {
                $this->pdo->prepare(
                    "UPDATE crm_team_members
                     SET member_user_id = ?,
                         display_name = COALESCE(?, display_name),
                         role = ?,
                         status = 'active',
                         invite_token_hash = NULL,
                         invite_expires_at = NULL,
                         accepted_at = COALESCE(accepted_at, {$nowExpr}),
                         deactivated_at = NULL
                     WHERE tenant_user_id = ? AND id = ?"
                )->execute([$foundUserId, $cleanName ?? ($foundUserName !== '' ? $foundUserName : null), $normalizedRole, $tenantUserId, $rowId]);
                $member = $this->formatMemberRow($this->memberById($tenantUserId, $rowId) ?? []);
                return [
                    'outcome' => $existingStatus === 'deactivated' ? 'reactivated' : 'added',
                    'member' => $member,
                    'invite_token' => null,
                ];
            }

            $rawToken = bin2hex(random_bytes(32));
            $tokenHash = hash('sha256', $rawToken);
            $this->pdo->prepare(
                "UPDATE crm_team_members
                 SET display_name = COALESCE(?, display_name),
                     role = ?,
                     status = 'pending',
                     invite_token_hash = ?,
                     invite_expires_at = {$expiryExpr},
                     deactivated_at = NULL,
                     invited_by = ?
                 WHERE tenant_user_id = ? AND id = ?"
            )->execute([$cleanName, $normalizedRole, $tokenHash, $actorUserId, $tenantUserId, $rowId]);
            $member = $this->formatMemberRow($this->memberById($tenantUserId, $rowId) ?? []);
            return [
                'outcome' => 'invite_refreshed',
                'member' => $member,
                'invite_token' => $rawToken,
            ];
        }

        if ($foundUserId !== null && $foundUserId !== $tenantUserId) {
            $this->pdo->prepare(
                "INSERT INTO crm_team_members
                 (tenant_user_id, member_user_id, email, display_name, role, status, invited_by, accepted_at)
                 VALUES (?, ?, ?, ?, ?, 'active', ?, {$nowExpr})"
            )->execute([$tenantUserId, $foundUserId, $email, $cleanName ?? ($foundUserName !== '' ? $foundUserName : null), $normalizedRole, $actorUserId]);
            $newId = (int) $this->pdo->lastInsertId();
            $member = $this->formatMemberRow($this->memberById($tenantUserId, $newId) ?? []);
            return [
                'outcome' => 'added',
                'member' => $member,
                'invite_token' => null,
            ];
        }

        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $this->pdo->prepare(
            "INSERT INTO crm_team_members
             (tenant_user_id, member_user_id, email, display_name, role, status, invite_token_hash, invite_expires_at, invited_by)
             VALUES (?, NULL, ?, ?, ?, 'pending', ?, {$expiryExpr}, ?)"
        )->execute([$tenantUserId, $email, $cleanName, $normalizedRole, $tokenHash, $actorUserId]);
        $newId = (int) $this->pdo->lastInsertId();
        $member = $this->formatMemberRow($this->memberById($tenantUserId, $newId) ?? []);
        return [
            'outcome' => 'invited',
            'member' => $member,
            'invite_token' => $rawToken,
        ];
    }

    /** Update a team member's role. Primary owner cannot be changed. */
    public function updateRole(int $tenantUserId, int $memberRowId, string $role): ?array
    {
        if (!self::tableExists($this->pdo)) {
            return null;
        }
        $normalizedRole = self::normalizeRole($role);
        if ($normalizedRole === null) {
            throw new InvalidArgumentException('Choose a valid role: Owner, Supervisor or Agent.');
        }
        $existing = $this->memberById($tenantUserId, $memberRowId);
        if ($existing === null) {
            return null;
        }
        $this->pdo->prepare(
            'UPDATE crm_team_members SET role = ? WHERE tenant_user_id = ? AND id = ?'
        )->execute([$normalizedRole, $tenantUserId, $memberRowId]);
        return $this->formatMemberRow($this->memberById($tenantUserId, $memberRowId) ?? $existing);
    }

    /** Deactivate or reactivate a team member. */
    public function setMemberStatus(int $tenantUserId, int $memberRowId, string $status, ?int $actorUserId = null): ?array
    {
        if (!self::tableExists($this->pdo)) {
            return null;
        }
        $normalized = strtolower(trim($status));
        if (!in_array($normalized, ['active', 'deactivated'], true)) {
            throw new InvalidArgumentException('Choose a valid status: Active or Deactivated.');
        }
        $existing = $this->memberById($tenantUserId, $memberRowId);
        if ($existing === null) {
            return null;
        }
        if ($normalized === 'active' && empty($existing['member_user_id'])) {
            throw new InvalidArgumentException('Cannot activate a pending invite before the user creates an account.');
        }
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $nowExpr = $driver === 'sqlite' ? "datetime('now')" : 'NOW()';
        if ($normalized === 'deactivated') {
            $this->pdo->prepare(
                "UPDATE crm_team_members SET status = 'deactivated', deactivated_at = {$nowExpr} WHERE tenant_user_id = ? AND id = ?"
            )->execute([$tenantUserId, $memberRowId]);
            // No ghost assignees: a deactivated member cannot work the
            // inbox, so their conversations return to unassigned (with
            // history), same as removal. Reactivation does not restore
            // the old assignments.
            $memberUserId = !empty($existing['member_user_id']) ? (int) $existing['member_user_id'] : 0;
            if ($memberUserId > 0 && $memberUserId !== $tenantUserId) {
                $this->unassignMemberConversations($tenantUserId, $memberUserId, $actorUserId);
            }
        } else {
            $this->pdo->prepare(
                "UPDATE crm_team_members SET status = 'active', deactivated_at = NULL WHERE tenant_user_id = ? AND id = ?"
            )->execute([$tenantUserId, $memberRowId]);
        }
        return $this->formatMemberRow($this->memberById($tenantUserId, $memberRowId) ?? $existing);
    }

    /**
     * Remove a team member or pending invite from this tenant. If the
     * removed user had conversations assigned in this tenant, unassign
     * them and record history so no ghost assignees remain.
     */
    public function removeMember(int $tenantUserId, int $memberRowId, ?int $actorUserId = null): ?array
    {
        if (!self::tableExists($this->pdo)) {
            return null;
        }
        $existing = $this->memberById($tenantUserId, $memberRowId);
        if ($existing === null) {
            return null;
        }
        $removedUserId = !empty($existing['member_user_id']) ? (int) $existing['member_user_id'] : 0;
        $this->pdo->prepare('DELETE FROM crm_team_members WHERE tenant_user_id = ? AND id = ?')
            ->execute([$tenantUserId, $memberRowId]);

        if ($removedUserId > 0 && $removedUserId !== $tenantUserId) {
            $this->unassignMemberConversations($tenantUserId, $removedUserId, $actorUserId);
        }

        return $this->formatMemberRow($existing);
    }

    /**
     * Return every conversation assigned to a member in this tenant to
     * unassigned and record assignment history for each. Shared by
     * member removal and deactivation so neither leaves ghost
     * assignees behind.
     */
    private function unassignMemberConversations(int $tenantUserId, int $memberUserId, ?int $actorUserId): void
    {
        $convStmt = $this->pdo->prepare(
            'SELECT id FROM chat_conversations WHERE user_id = ? AND crm_assignee_user_id = ?'
        );
        $convStmt->execute([$tenantUserId, $memberUserId]);
        $convIds = $convStmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
        if ($convIds === []) {
            return;
        }
        $this->pdo->prepare(
            'UPDATE chat_conversations SET crm_assignee_user_id = NULL WHERE user_id = ? AND crm_assignee_user_id = ?'
        )->execute([$tenantUserId, $memberUserId]);
        $histStmt = $this->pdo->prepare(
            "INSERT INTO crm_conversation_history
             (user_id, conversation_id, event_type, from_value, to_value, actor_user_id, actor_type)
             VALUES (?, ?, 'assignment', ?, NULL, ?, 'user')"
        );
        $actor = ($actorUserId !== null && $actorUserId > 0) ? $actorUserId : $tenantUserId;
        foreach ($convIds as $cid) {
            $histStmt->execute([$tenantUserId, (int) $cid, (string) $memberUserId, $actor]);
        }
    }

    /** @param array<string, mixed> $row */
    private function formatMemberRow(array $row): array
    {
        $name = trim((string) ($row['user_name'] ?? ''));
        if ($name === '') {
            $name = trim((string) ($row['display_name'] ?? ''));
        }
        if ($name === '') {
            $local = explode('@', (string) ($row['email'] ?? ''))[0] ?? '';
            $name = $local !== '' ? $local : 'Member';
        }
        $role = CrmPermissions::normalizeRole((string) ($row['role'] ?? 'agent')) ?? CrmPermissions::ROLE_AGENT;
        $status = self::normalizeStatus((string) ($row['status'] ?? 'pending')) ?? 'pending';
        return [
            'id' => (int) ($row['id'] ?? 0),
            'member_user_id' => isset($row['member_user_id']) && $row['member_user_id'] !== null ? (int) $row['member_user_id'] : null,
            'name' => $name,
            'email' => (string) ($row['email'] ?? ''),
            'role' => $role,
            'role_label' => CrmPermissions::roleLabel($role),
            'status' => $status,
            'status_label' => self::statusLabel($status),
            'is_primary_owner' => false,
            'invite_expires_at' => $row['invite_expires_at'] ?? null,
            'accepted_at' => $row['accepted_at'] ?? null,
            'deactivated_at' => $row['deactivated_at'] ?? null,
            'created_at' => $row['created_at'] ?? null,
        ];
    }
}
