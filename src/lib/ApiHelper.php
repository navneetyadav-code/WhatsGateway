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
    private const SESSION_RATE_LIMIT_PER_MINUTE = 600;

    public static function sendSecurityHeaders(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        send_http_security_headers(true);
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
        $includeMetaError = (bool) ($options['include_meta_error'] ?? false);
        $unauthorizedError = (string) ($options['unauthorized_error'] ?? 'Unauthorized. Please log in or provide a valid X-API-Key header.');

        $resolveSession = static function () use ($method, $csrfMode, $fetchFullUser): ?array {
            $sessionUser = current_user();
            if (!$sessionUser) {
                return null;
            }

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

        $resolveApiKey = static function () use ($fetchFullUser): ?array {
            $apiUser = authenticate_api_request();
            if (!$apiUser) {
                return null;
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

        if ($rateEndpoint !== null && isset($resolved['user_id'])) {
            if (!empty($resolved['id'])) {
                $rate = api_key_rate_status($resolved);
                if (!$rate['allowed']) {
                    $requestId = log_api_request((int) $resolved['user_id'], (int) $resolved['id'], $rateEndpoint, 429, 'Rate limit exceeded.');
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
            } else {
                // F-FN-10: dashboard-session callers resolve with id = 0, so
                // the check above never ran for them and session traffic was
                // unthrottled (the synthesized 'rate_limit_per_minute' => 600
                // was never consumed anywhere). Throttle sessions against
                // recent logged requests for this endpoint instead. Best
                // effort only: requests that are never logged are not counted.
                try {
                    $sessionRateStmt = Database::pdo()->prepare(
                        'SELECT COUNT(*) FROM api_request_logs WHERE user_id = ? AND endpoint = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 1 MINUTE)'
                    );
                    $sessionRateStmt->execute([(int) $resolved['user_id'], $rateEndpoint]);
                    if ((int) $sessionRateStmt->fetchColumn() >= self::SESSION_RATE_LIMIT_PER_MINUTE) {
                        json_response([
                            'ok' => false,
                            'error' => 'Rate limit exceeded.',
                            'meta_error' => [
                                'message' => 'Rate limit hit.',
                                'type' => 'OAuthException',
                                'code' => 80007,
                            ],
                        ], 429);
                    }
                } catch (Throwable) {
                    // Fail open if the log table is unavailable; the endpoint
                    // still requires authentication.
                }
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
        // F-FN-08: the UPDATE below reported success even for ids that do not
        // exist (or belong to another user). Verify ownership first.
        $checkStmt = $pdo->prepare("SELECT 1 FROM `{$table}` WHERE id = ? AND user_id = ? LIMIT 1");
        $checkStmt->execute([$id, $userId]);
        if (!$checkStmt->fetchColumn()) {
            json_response(['ok' => false, 'error' => "{$entityLabel} not found."], 404);
        }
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
        // F-FN-08: DELETE rowCount is reliable here (unlike UPDATE, where an
        // unchanged value also yields 0), so a 0 means nothing was deleted.
        if ($stmt->rowCount() === 0) {
            json_response(['ok' => false, 'error' => "{$entityLabel} not found."], 404);
        }

        json_response(['ok' => true, 'message' => "{$entityLabel} deleted."]);
    }
}

