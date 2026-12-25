<?php

declare(strict_types=1);

/**
 * Shared HTTP API Helper
 *
 * Centralizes JSON security headers, request method resolution/guards,
 * JSON payload parsing, session/API-key authentication, rate-limit enforcement,
 * and common CRUD actions across public/api/** endpoints.
 */
final class ApiHelper
{
    private const MUTATING_METHODS = ['POST', 'PUT', 'DELETE', 'PATCH'];

    public static function sendSecurityHeaders(): void
    {
        @ini_set('display_errors', '0');
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        send_http_security_headers(true);

        set_exception_handler(static function (\Throwable $e): void {
            if (!headers_sent()) {
                header('Content-Type: application/json; charset=utf-8');
            }
            $message = app_config('app.env') === 'production'
                ? 'Internal server error.'
                : $e->getMessage();
            json_response(['ok' => false, 'error' => $message], 500);
        });
    }

    public static function resolveMethod(bool $allowOverride = false): string
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($allowOverride && $method === 'POST') {
            $override = strtoupper((string) ($_REQUEST['_method'] ?? $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ?? ''));
            if (in_array($override, ['DELETE', 'PUT', 'PATCH'], true)) {
                $method = $override;
            }
        }
        return $method;
    }

    /** Sanitised endpoint label for request logs (script basename). */
    public static function endpointLabel(): string
    {
        $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? 'api'), '.php');
        $label = preg_replace('/[^a-zA-Z0-9_\-]/', '-', $script) ?? 'api';
        return substr($label !== '' ? $label : 'api', 0, 120);
    }

    public static function requireMethod(array|string $allowedMethods, string $errorMessage = ''): string
    {
        $allowed = array_map('strtoupper', (array) $allowedMethods);
        $method = self::resolveMethod();
        if (!in_array($method, $allowed, true)) {
            json_response([
                'ok' => false,
                'error' => $errorMessage !== '' ? $errorMessage : "Method {$method} not allowed.",
            ], 405);
        }
        return $method;
    }

    public static function jsonInput(): array
    {
        $raw = file_get_contents('php://input');
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return is_array($_POST) ? $_POST : [];
    }

    public static function requireSession(bool $withCsrf = false): array
    {
        $user = current_user();
        if (!$user) {
            log_api_request_unauthenticated(self::endpointLabel());
            json_response(['ok' => false, 'error' => 'Unauthorized. Please log in.'], 401);
        }
        if ($withCsrf) {
            verify_api_csrf();
        }
        return $user;
    }

    /**
     * Unified authentication for endpoints supporting both Dashboard Sessions and API Keys.
     *
     * @param array{
     *   order?: 'api_first'|'session_first',
     *   method?: string,
     *   enforce_session_csrf?: 'strict'|'api_csrf'|'none',
     *   rate_limit_endpoint?: string|null,
     *   fetch_full_user?: bool,
     *   include_meta_error?: bool,
     *   unauthorized_error?: string
     * } $options
     */
    public static function authenticateSessionOrApiKey(array $options = []): array
    {
        $order = $options['order'] ?? 'session_first';
        $method = strtoupper((string) ($options['method'] ?? ($_SERVER['REQUEST_METHOD'] ?? 'GET')));
        $csrfMode = $options['enforce_session_csrf'] ?? 'none';
        $rateEndpoint = $options['rate_limit_endpoint'] ?? null;
        $fetchFullUser = (bool) ($options['fetch_full_user'] ?? false);
        $requiredScope = trim((string) ($options['required_scope'] ?? '*'));
        $includeMetaError = (bool) ($options['include_meta_error'] ?? false);
        $unauthorizedError = (string) ($options['unauthorized_error'] ?? 'Unauthorized. Please log in or provide a valid X-API-Key header.');

        // Identity of whoever authenticated, for rate limiting. Captured in
        // the resolvers because fetch_full_user discards the API-key row
        // (and its limits) and the session shape carries id=0.
        $authIdentity = null;

        $resolveSession = static function () use ($method, $csrfMode, $fetchFullUser, &$authIdentity): ?array {
            $sessionUser = current_user();
            if (!$sessionUser) {
                return null;
            }
            $authIdentity = [
                'user_id' => (int) $sessionUser['id'],
                'api_key_id' => null,
                // Generous: dashboard polling (chat/queue/stats) must never
                // trip this; it exists to stop runaway/abusive session loops.
                'limits' => [
                    'per_minute' => max(1, (int) (app_config('security.session_rate_per_minute') ?: 600)),
                    'per_hour' => max(1, (int) (app_config('security.session_rate_per_hour') ?: 20000)),
                    'per_day' => max(1, (int) (app_config('security.session_rate_per_day') ?: 100000)),
                ],
            ];

            if (in_array($method, self::MUTATING_METHODS, true)) {
                if ($csrfMode === 'strict') {
                    $csrfToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf_token'] ?? '';
                    $expectedToken = (string) ($_SESSION['csrf_token'] ?? '');
                    if ($expectedToken === '' || !hash_equals($expectedToken, (string) $csrfToken)) {
                        json_response([
                            'ok' => false,
                            'error' => 'CSRF validation failed for session-based request. Provide valid X-CSRF-Token or use API Key authentication.',
                            'meta_error' => [
                                'message' => 'Cross-Site Request Forgery validation failed.',
                                'type' => 'SecurityException',
                                'code' => 403,
                            ],
                        ], 403);
                    }
                } elseif ($csrfMode === 'api_csrf') {
                    verify_api_csrf();
                }
            }

            if ($fetchFullUser) {
                return $sessionUser;
            }

            return [
                'user_id' => (int) $sessionUser['id'],
                'id' => 0,
                'name' => 'Session User',
                'status' => 'active',
                'rate_limit_per_minute' => 600,
            ];
        };

        $resolveApiKey = static function () use ($fetchFullUser, $requiredScope, &$authIdentity): ?array {
            $apiUser = authenticate_api_request();
            if (!$apiUser) {
                return null;
            }
            $authIdentity = [
                'user_id' => (int) $apiUser['user_id'],
                'api_key_id' => (int) $apiUser['id'],
                'limits' => [
                    'per_minute' => (int) ($apiUser['rate_per_minute'] ?? 20),
                    'per_hour' => (int) ($apiUser['rate_per_hour'] ?? 300),
                    'per_day' => (int) ($apiUser['rate_per_day'] ?? 1000),
                ],
            ];

            if ($requiredScope !== '*' && $requiredScope !== '' && function_exists('require_api_scope')) {
                require_api_scope($apiUser, $requiredScope);
            }

            if ($fetchFullUser && !empty($apiUser['user_id'])) {
                $stmt = Database::pdo()->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
                $stmt->execute([(int) $apiUser['user_id']]);
                $row = $stmt->fetch();
                return $row ?: null;
            }

            return $apiUser;
        };

        $resolved = ($order === 'api_first')
            ? ($resolveApiKey() ?? $resolveSession())
            : ($resolveSession() ?? $resolveApiKey());

        if (!$resolved) {
            log_api_request_unauthenticated($rateEndpoint ?? self::endpointLabel());
            $payload = ['ok' => false, 'error' => $unauthorizedError];
            if ($includeMetaError) {
                $payload['meta_error'] = [
                    'message' => 'Invalid OAuth access token or API key.',
                    'type' => 'OAuthException',
                    'code' => 190,
                ];
            }
            json_response($payload, 401);
        }

        if ($rateEndpoint !== null && $authIdentity !== null) {
            try {
                $rate = api_request_rate_status(
                    $authIdentity['user_id'],
                    $authIdentity['api_key_id'],
                    $rateEndpoint,
                    $authIdentity['limits']
                );
            } catch (\Throwable) {
                // Fail open: rate limiting is defense-in-depth and must not
                // take the dashboard down if the log table is unavailable.
                $rate = ['allowed' => true, 'counts' => [], 'limits' => $authIdentity['limits']];
            }
            if (!$rate['allowed']) {
                try {
                    $requestId = log_api_request($authIdentity['user_id'], $authIdentity['api_key_id'], $rateEndpoint, 429, 'Rate limit exceeded.');
                } catch (\Throwable) {
                    $requestId = bin2hex(random_bytes(12));
                }
                json_response([
                    'ok' => false,
                    'error' => 'Rate limit exceeded.',
                    'request_id' => $requestId,
                    'rate' => $rate,
                    'meta_error' => [
                        'message' => 'Rate limit hit.',
                        'type' => 'OAuthException',
                        'code' => 80007,
                    ],
                ], 429);
            }
            // Count this request: status 200 here means "accepted for
            // processing" (the final handler status is not known yet).
            try {
                log_api_request($authIdentity['user_id'], $authIdentity['api_key_id'], $rateEndpoint, 200);
            } catch (\Throwable) {
            }
        }

        return $resolved;
    }

    public static function toggleOwnedActiveRecord(string $table, int $userId, int $id, string $entityLabel): never
    {
        $allowedTables = ['ai_provider_keys', 'user_smtp_credentials'];
        if (!in_array($table, $allowedTables, true)) {
            json_response(['ok' => false, 'error' => 'Invalid resource table.'], 400);
        }
        if ($id <= 0) {
            json_response(['ok' => false, 'error' => "Invalid {$entityLabel} ID."], 422);
        }

        $input = self::jsonInput();
        $isActive = isset($input['is_active']) ? (int) (bool) $input['is_active'] : null;

        $pdo = Database::pdo();
        if ($isActive !== null) {
            $stmt = $pdo->prepare("UPDATE `{$table}` SET is_active = ? WHERE id = ? AND user_id = ?");
            $stmt->execute([$isActive, $id, $userId]);
        } else {
            $stmt = $pdo->prepare("UPDATE `{$table}` SET is_active = 1 - is_active WHERE id = ? AND user_id = ?");
            $stmt->execute([$id, $userId]);
        }

        json_response(['ok' => true, 'message' => "{$entityLabel} status updated."]);
    }

    public static function deleteOwnedRecord(string $table, int $userId, int $id, string $entityLabel): never
    {
        $allowedTables = ['ai_provider_keys', 'user_smtp_credentials'];
        if (!in_array($table, $allowedTables, true)) {
            json_response(['ok' => false, 'error' => 'Invalid resource table.'], 400);
        }
        if ($id <= 0) {
            json_response(['ok' => false, 'error' => "Invalid {$entityLabel} ID."], 422);
        }

        $pdo = Database::pdo();
        $stmt = $pdo->prepare("DELETE FROM `{$table}` WHERE id = ? AND user_id = ?");
        $stmt->execute([$id, $userId]);

        json_response(['ok' => true, 'message' => "{$entityLabel} deleted."]);
    }

        /**
     * Transaction state, or null when the PDO handle cannot report it
     * (test doubles subclassing PDO without a constructor fatal on
     * inTransaction()). Callers then skip tx wrapping entirely.
     */
    private static function pdoTransactionState(PDO $pdo): ?bool
    {
        try {
            return $pdo->inTransaction();
        } catch (\Error) {
            return null;
        }
    }

    /**
     * Writes sequential 1..N priorities for an ordered list of owned record
     * ids as chunked single-statement CASE updates instead of one UPDATE
     * per record. Tenant scoping is identical to the per-row form
     * (`WHERE id = ? AND user_id = ?` becomes `user_id = ? AND id IN (...)`
     * with the same ids), priority values and order are unchanged, and the
     * caller's transaction boundary is preserved (this helper never begins
     * or commits). A chunk is one statement, so it applies atomically;
     * inside a caller transaction a failure still rolls everything back.
     * Duplicate ids keep their first position (callers pass unique ids).
     *
     * @param array<int, int> $orderedIds Record ids in final priority order
     */
    public static function updateOwnedPrioritiesBatched(PDO $pdo, string $table, int $userId, array $orderedIds): void
    {
        $allowedTables = ['ai_provider_keys', 'user_smtp_credentials'];
        if (!in_array($table, $allowedTables, true)) {
            throw new \InvalidArgumentException('Invalid resource table.');
        }

        // Atomic renumbering (Phase 5): chunked CASE updates must not
        // interleave with a concurrent reorder/normalize. Join the
        // caller's transaction when there is one; otherwise own it.
        $ownTx = self::pdoTransactionState($pdo) === false;
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
        $priorityById = [];
        foreach (array_values($orderedIds) as $recordId) {
            $recordId = (int) $recordId;
            if ($recordId > 0 && !isset($priorityById[$recordId])) {
                $priorityById[$recordId] = count($priorityById) + 1;
            }
        }
        if ($priorityById === []) {
            if ($ownTx) {
                $pdo->commit();
            }
            return;
        }

        // 100 records per statement: 2 params per CASE arm + 1 per IN id +
        // user_id = <= 301 params, far under prepared-statement limits.
        foreach (array_chunk($priorityById, 100, true) as $chunk) {
            $caseArms = [];
            $params = [];
            foreach ($chunk as $recordId => $priority) {
                $caseArms[] = 'WHEN ? THEN ?';
                $params[] = $recordId;
                $params[] = $priority;
            }
            $inPlaceholders = implode(', ', array_fill(0, count($chunk), '?'));
            $params[] = $userId;
            foreach (array_keys($chunk) as $recordId) {
                $params[] = $recordId;
            }
            $stmt = $pdo->prepare(
                "UPDATE `{$table}` SET priority = CASE id " . implode(' ', $caseArms) . " END WHERE user_id = ? AND id IN ({$inPlaceholders})"
            );
            $stmt->execute($params);
        }
            if ($ownTx) {
            $pdo->commit();
        }
        } catch (\Throwable $e) {
            if ($ownTx && self::pdoTransactionState($pdo)) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Normalizes sequential 1..N priorities for an owned credential table,
     * placing $pinnedId at $targetPriority.
     */
    public static function normalizeOwnedPriorities(PDO $pdo, string $table, int $userId, int $pinnedId, int $targetPriority): int
    {
        $allowedTables = ['ai_provider_keys', 'user_smtp_credentials'];
        if (!in_array($table, $allowedTables, true)) {
            throw new \InvalidArgumentException('Invalid resource table.');
        }

        // FOR UPDATE serializes concurrent normalizes/reorders for
        // this tenant; own the transaction when the caller has none
        // (a bare FOR UPDATE outside a tx would lock nothing).
        $ownTx = self::pdoTransactionState($pdo) === false;
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
        $stmt = $pdo->prepare("SELECT id FROM `{$table}` WHERE user_id = ? ORDER BY priority ASC, id ASC FOR UPDATE");
        $stmt->execute([$userId]);
        $allIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

        $otherIds = array_values(array_filter($allIds, static fn(int $id): bool => $id !== $pinnedId));
        $maxPos = count($otherIds) + 1;
        $targetPos = max(1, min($targetPriority, $maxPos));

        array_splice($otherIds, $targetPos - 1, 0, [$pinnedId]);

        self::updateOwnedPrioritiesBatched($pdo, $table, $userId, $otherIds);

        if ($ownTx) {
            $pdo->commit();
        }
        return $targetPos;
        } catch (\Throwable $e) {
            if ($ownTx && self::pdoTransactionState($pdo)) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Persists a drag-and-drop ordered list of IDs as sequential 1..N priorities.
     */
    public static function reorderOwnedPriorities(string $table, int $userId, array $orderedIds, string $entityLabel): never
    {
        $allowedTables = ['ai_provider_keys', 'user_smtp_credentials'];
        if (!in_array($table, $allowedTables, true)) {
            json_response(['ok' => false, 'error' => 'Invalid resource table.'], 400);
        }

        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $orderedIds), static fn(int $id): bool => $id > 0)));
        if ($cleanIds === []) {
            json_response(['ok' => false, 'error' => 'ordered_ids array is required.'], 422);
        }

        $pdo = Database::pdo();
        try {
            $pdo->beginTransaction();

            $existingStmt = $pdo->prepare("SELECT id FROM `{$table}` WHERE user_id = ? ORDER BY priority ASC, id ASC FOR UPDATE");
            $existingStmt->execute([$userId]);
            $existingIds = array_map('intval', $existingStmt->fetchAll(PDO::FETCH_COLUMN));

            $existingSet = array_flip($existingIds);
            $finalOrder = [];
            foreach ($cleanIds as $rid) {
                if (isset($existingSet[$rid])) {
                    $finalOrder[] = $rid;
                }
            }
            foreach ($existingIds as $rid) {
                if (!in_array($rid, $finalOrder, true)) {
                    $finalOrder[] = $rid;
                }
            }

            self::updateOwnedPrioritiesBatched($pdo, $table, $userId, $finalOrder);

            $pdo->commit();

            json_response([
                'ok' => true,
                'message' => "{$entityLabel} priorities updated.",
                'ordered_ids' => $finalOrder,
            ]);
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            json_response(['ok' => false, 'error' => 'Failed to reorder priorities: ' . $e->getMessage()], 500);
        }
    }
}

