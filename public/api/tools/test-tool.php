<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

ApiHelper::sendSecurityHeaders();
$method = ApiHelper::requireMethod('POST', 'Tool execution requires POST.');

// Authenticate caller (Dashboard Session or API Key)
$user = ApiHelper::authenticateSessionOrApiKey([
    'order' => 'session_first',
    'method' => $method,
    'enforce_session_csrf' => 'strict',
    'fetch_full_user' => true,
    'required_scope' => 'tools',
    'unauthorized_error' => 'Unauthorized. Please log in to test tools.',
]);

$input = ApiHelper::jsonInput();
$toolSlug = trim((string) ($input['tool_slug'] ?? ''));
$category = trim((string) ($input['category'] ?? 'rest_api'));
$executionConfig = is_array($input['execution_config'] ?? null) ? $input['execution_config'] : [];
$args = is_array($input['args'] ?? null) ? $input['args'] : [];
$agentMode = resolve_user_active_agent_mode((int) $user['id']);

if ($toolSlug !== '') {
    $stmt = Database::pdo()->prepare('SELECT * FROM ai_custom_tools WHERE user_id = ? AND agent_mode = ? AND tool_slug = ? LIMIT 1');
    $stmt->execute([(int) $user['id'], $agentMode, $toolSlug]);
    $toolRow = $stmt->fetch();
    if (!$toolRow && !empty($executionConfig)) {
        // The dashboard tester posts the (masked) config it rendered. If the
        // tool lives under the other agent mode, still restore its stored
        // secrets from the owner's own row instead of sending the mask.
        $fallbackStmt = Database::pdo()->prepare('SELECT * FROM ai_custom_tools WHERE user_id = ? AND tool_slug = ? LIMIT 1');
        $fallbackStmt->execute([(int) $user['id'], $toolSlug]);
        $toolRow = $fallbackStmt->fetch() ?: null;
    }
    if (empty($executionConfig)) {
        if (!$toolRow) {
            json_response(['ok' => false, 'error' => "Tool '{$toolSlug}' was not found in {$agentMode} mode."], 404);
        }
        $category = (string) $toolRow['category'];
        $executionConfig = json_decode((string) $toolRow['execution_config'], true) ?: [];
    } elseif ($toolRow) {
        $dbExecConfig = json_decode((string) $toolRow['execution_config'], true) ?: [];
        $executionConfig = encrypt_execution_config_secrets($executionConfig, $dbExecConfig);
    }
}

if (!is_tool_definition_allowed_for_mode($category, $executionConfig, $toolSlug, $agentMode)) {
    json_response(['ok' => false, 'error' => "Tool '{$toolSlug}' is not permitted in {$agentMode} mode."], 403);
}

$executionConfig = decrypt_execution_config_secrets($executionConfig);

// Never execute with masked secrets: the UI posts ******** placeholders and
// they must have been restored from the stored tool above. Sending the mask
// as the credential only produces a confusing 401 from the target API.
if (execution_config_has_masked_secrets($executionConfig)) {
    json_response(['ok' => false, 'error' => 'Tool credentials could not be restored for testing. Re-save the tool with its auth token, then test again.'], 422);
}

// Explicit auth fields (auth_type/auth_token/...) become real headers.
$authHeaders = execution_config_auth_headers($executionConfig);
if ($authHeaders !== []) {
    $mergedHeaders = is_array($executionConfig['headers'] ?? null) ? $executionConfig['headers'] : [];
    foreach ($authHeaders as $authName => $authValue) {
        foreach (array_keys($mergedHeaders) as $existingName) {
            if (is_string($existingName) && strcasecmp($existingName, $authName) === 0) {
                unset($mergedHeaders[$existingName]);
            }
        }
        $mergedHeaders[$authName] = $authValue;
    }
    $executionConfig['headers'] = $mergedHeaders;
}

$startTime = microtime(true);

if ($category === 'rest_api') {
    $rawUrl = trim((string) ($executionConfig['url'] ?? ''));
    if ($rawUrl === '') {
        json_response(['ok' => false, 'error' => 'Target URL is missing in tool execution configuration.'], 422);
    }

    // Interpolate {param} placeholders in URL
    $finalUrl = $rawUrl;
    foreach ($args as $k => $v) {
        $replacement = is_scalar($v) ? rawurlencode((string) $v) : '';
        $finalUrl = str_replace('{' . $k . '}', $replacement, $finalUrl);
    }

    // SEC-01: Multi-layer SSRF validation against private/loopback/cloud-metadata networks
    try {
        assert_safe_outbound_url($finalUrl, false, false);
    } catch (InvalidArgumentException $e) {
        json_response(['ok' => false, 'error' => 'SSRF validation failed: ' . $e->getMessage()], 422);
    }

    $method = strtoupper((string) ($executionConfig['method'] ?? 'GET'));
    $headers = is_array($executionConfig['headers'] ?? null) ? $executionConfig['headers'] : [];
    $formattedHeaders = [
        'User-Agent: ' . AntiBotBypass::BROWSER_USER_AGENT,
        'Accept: application/json'
    ];
    $hasExplicitCookie = false;
    try {
        foreach ($headers as $hk => $hv) {
            if (strcasecmp((string) $hk, 'Cookie') === 0) {
                $hasExplicitCookie = true;
            }
            $formattedHeaders[] = sanitize_outbound_header((string) $hk, (string) $hv);
        }
    } catch (InvalidArgumentException $e) {
        json_response(['ok' => false, 'error' => $e->getMessage()], 422);
    }

    if (!$hasExplicitCookie) {
        $cachedCookie = AntiBotBypass::getCachedCookie($finalUrl);
        if ($cachedCookie) {
            $formattedHeaders[] = "Cookie: __test={$cachedCookie}";
        }
    }

    $postPayload = null;
    if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        $bodyData = $args;
        $rawTemplate = $executionConfig['body_template'] ?? null;
        if (is_string($rawTemplate)) {
            $decodedTpl = json_decode($rawTemplate, true);
            $rawTemplate = (json_last_error() === JSON_ERROR_NONE) ? $decodedTpl : $rawTemplate;
        }

        if (!empty($rawTemplate)) {
            if (is_array($rawTemplate)) {
                $bodyData = $rawTemplate;
                array_walk_recursive($bodyData, function (&$val) use ($args) {
                    if (is_string($val)) {
                        foreach ($args as $ak => $av) {
                            if ($val === '{' . $ak . '}') {
                                $val = $av;
                                return;
                            }
                            if (str_contains($val, '{' . $ak . '}')) {
                                $val = str_replace('{' . $ak . '}', is_scalar($av) ? (string) $av : '', $val);
                            }
                        }
                    }
                });
            } else {
                $bodyData = (string) $rawTemplate;
                foreach ($args as $ak => $av) {
                    $bodyData = str_replace('{' . $ak . '}', is_scalar($av) ? (string) $av : '', (string) $bodyData);
                }
            }
        }

        $isForm = false;
        foreach ($headers as $hk => $hv) {
            if (strcasecmp((string) $hk, 'Content-Type') === 0 && str_contains(strtolower((string) $hv), 'application/x-www-form-urlencoded')) {
                $isForm = true;
                break;
            }
        }

        if ($isForm && is_array($bodyData)) {
            $formattedParams = [];
            foreach ($bodyData as $bk => $bv) {
                $formattedParams[$bk] = is_bool($bv) ? ($bv ? '1' : '0') : $bv;
            }
            $postPayload = http_build_query($formattedParams);
        } else {
            $hasCT = false;
            foreach ($formattedHeaders as $h) {
                if (stripos($h, 'Content-Type:') === 0) {
                    $hasCT = true;
                    break;
                }
            }
            if (!$hasCT) {
                $formattedHeaders[] = 'Content-Type: application/json';
            }
            $postPayload = is_array($bodyData) ? json_encode($bodyData) : (string) $bodyData;
        }
    }

    try {
        $curlResult = safe_curl_request($finalUrl, [
            'method' => $method,
            'headers' => $formattedHeaders,
            'body' => $postPayload,
            'timeout' => 12,
        ]);
    } catch (Throwable $e) {
        json_response([
            'ok' => false,
            'status' => 0,
            'latency_ms' => round((microtime(true) - $startTime) * 1000),
            'error' => 'SSRF validation failed: ' . $e->getMessage()
        ], 422);
    }

    $responseBody = $curlResult['body'];
    $httpCode = $curlResult['status'];
    $curlError = $curlResult['error'];
    $finalUrl = $curlResult['final_url'];

    // Auto-detect and bypass anti-bot / aes.js challenges (InfinityFree, ByetHost, etc.)
    if (AntiBotBypass::isChallenge((string) $responseBody)) {
        $solvedCookie = AntiBotBypass::solveChallenge((string) $responseBody);
        if ($solvedCookie) {
            AntiBotBypass::setCachedCookie($finalUrl, $solvedCookie);
            AntiBotBypass::activateCookie($finalUrl, $solvedCookie);

            $retryHeaders = [];
            $hasCookie = false;
            foreach ($formattedHeaders as $h) {
                if (stripos($h, 'Cookie:') === 0) {
                    $rawCookieVal = trim(substr($h, 7));
                    $retryHeaders[] = 'Cookie: ' . AntiBotBypass::injectOrReplaceCookie($rawCookieVal, $solvedCookie);
                    $hasCookie = true;
                } elseif (stripos($h, 'User-Agent:') === 0) {
                    $retryHeaders[] = 'User-Agent: ' . AntiBotBypass::BROWSER_USER_AGENT;
                } else {
                    $retryHeaders[] = $h;
                }
            }
            if (!$hasCookie) {
                $retryHeaders[] = "Cookie: __test={$solvedCookie}";
            }

            try {
                $retryResult = safe_curl_request($finalUrl, [
                    'method' => $method,
                    'headers' => $retryHeaders,
                    'body' => $postPayload,
                    'timeout' => 12,
                ]);

                if (!$retryResult['error'] && $retryResult['body']) {
                    $responseBody = $retryResult['body'];
                    $httpCode = $retryResult['status'];
                    $curlError = '';
                }
            } catch (Throwable $e) {
                // Terminate safely if challenge retry violates SSRF boundaries
            }
        }
    }

    $latencyMs = round((microtime(true) - $startTime) * 1000);

    if ($curlError) {
        json_response([
            'ok' => false,
            'status' => 0,
            'latency_ms' => $latencyMs,
            'error' => "cURL network error: {$curlError}"
        ]);
    }

    $decoded = json_decode($responseBody ?: '', true);
    $filteredData = $decoded ?? $responseBody;

    // Filter by response_path if configured
    $responsePath = trim((string) ($executionConfig['response_path'] ?? ''));
    if ($responsePath !== '' && is_array($decoded)) {
        $segments = explode('.', $responsePath);
        $curr = $decoded;
        foreach ($segments as $seg) {
            if (isset($curr[$seg])) {
                $curr = $curr[$seg];
            } else {
                break;
            }
        }
        $filteredData = $curr;
    }

    json_response([
        'ok' => ($httpCode >= 200 && $httpCode < 400),
        'status' => $httpCode,
        'latency_ms' => $latencyMs,
        'final_url' => $finalUrl,
        'data' => $filteredData
    ]);
} elseif ($category === 'webhook') {
    $targetUrl = trim((string) ($executionConfig['target_url'] ?? ''));
    if ($targetUrl === '') {
        json_response(['ok' => false, 'error' => 'Webhook target URL is missing.'], 422);
    }

    // SEC-01: Multi-layer SSRF validation against private/loopback/cloud-metadata networks
    try {
        assert_safe_outbound_url($targetUrl, true);
    } catch (InvalidArgumentException $e) {
        json_response(['ok' => false, 'error' => 'SSRF validation failed: ' . $e->getMessage()], 422);
    }

    $payload = [
        'event' => 'tool_test',
        'timestamp' => date('c'),
        'payload' => $args
    ];

    try {
        $curlResult = safe_curl_request($targetUrl, [
            'method' => 'POST',
            'headers' => [
                'Content-Type: application/json',
                'User-Agent: WhatsGateway-Webhook-Tester/3.0'
            ],
            'body' => $payload,
            'timeout' => 10,
            'require_https' => true,
        ]);
    } catch (Throwable $e) {
        json_response([
            'ok' => false,
            'status' => 0,
            'latency_ms' => round((microtime(true) - $startTime) * 1000),
            'error' => 'SSRF validation failed: ' . $e->getMessage()
        ], 422);
    }

    $responseBody = $curlResult['body'];
    $httpCode = $curlResult['status'];
    $latencyMs = round((microtime(true) - $startTime) * 1000);

    json_response([
        'ok' => ($httpCode >= 200 && $httpCode < 400),
        'status' => $httpCode,
        'latency_ms' => $latencyMs,
        'final_url' => $curlResult['final_url'],
        'data' => json_decode($responseBody ?: '', true) ?? $responseBody
    ]);
} elseif ($category === 'shared_env_api') {
    $baseUrl = rtrim((string) ($executionConfig['base_url'] ?? ''), '/');
    if ($baseUrl === '') {
        json_response(['ok' => false, 'error' => 'Production Base URL is missing.'], 422);
    }
    $token = trim((string) ($executionConfig['bearer_token'] ?? ''));
    $action = trim((string) ($args['action'] ?? 'health'));

    $targetUrl = $baseUrl . '/' . ltrim($action, '/');

    // SEC-01: Multi-layer SSRF validation against private/loopback/cloud-metadata networks
    try {
        assert_safe_outbound_url($targetUrl);
    } catch (InvalidArgumentException $e) {
        json_response(['ok' => false, 'error' => 'SSRF validation failed: ' . $e->getMessage()], 422);
    }

    $headers = [
        'Accept: application/json',
        'User-Agent: ' . AntiBotBypass::BROWSER_USER_AGENT
    ];
    if ($token !== '') {
        if (preg_match('/[\r\n\0]/', $token)) {
            json_response(['ok' => false, 'error' => 'Invalid control characters in bearer token.'], 422);
        }
        $headers[] = "Authorization: Bearer {$token}";
    }

    $cachedCookie = AntiBotBypass::getCachedCookie($targetUrl);
    if ($cachedCookie) {
        $headers[] = "Cookie: __test={$cachedCookie}";
    }

    try {
        $curlResult = safe_curl_request($targetUrl, [
            'method' => 'GET',
            'headers' => $headers,
            'timeout' => 12,
        ]);
    } catch (Throwable $e) {
        json_response([
            'ok' => false,
            'status' => 0,
            'latency_ms' => round((microtime(true) - $startTime) * 1000),
            'error' => 'SSRF validation failed: ' . $e->getMessage()
        ], 422);
    }

    $responseBody = $curlResult['body'];
    $httpCode = $curlResult['status'];
    $finalUrl = $curlResult['final_url'];

    if (AntiBotBypass::isChallenge((string) $responseBody)) {
        $solvedCookie = AntiBotBypass::solveChallenge((string) $responseBody);
        if ($solvedCookie) {
            AntiBotBypass::setCachedCookie($targetUrl, $solvedCookie);
            AntiBotBypass::activateCookie($targetUrl, $solvedCookie);

            $retryHeaders = [];
            $hasCookie = false;
            foreach ($headers as $h) {
                if (stripos($h, 'Cookie:') === 0) {
                    $rawCookieVal = trim(substr($h, 7));
                    $retryHeaders[] = 'Cookie: ' . AntiBotBypass::injectOrReplaceCookie($rawCookieVal, $solvedCookie);
                    $hasCookie = true;
                } else {
                    $retryHeaders[] = $h;
                }
            }
            if (!$hasCookie) {
                $retryHeaders[] = "Cookie: __test={$solvedCookie}";
            }

            try {
                $retryResult = safe_curl_request($targetUrl, [
                    'method' => 'GET',
                    'headers' => $retryHeaders,
                    'timeout' => 12,
                ]);
                if ($retryResult['body']) {
                    $responseBody = $retryResult['body'];
                    $httpCode = $retryResult['status'];
                }
            } catch (Throwable $e) {
                // Terminate safely if challenge retry violates SSRF boundaries
            }
        }
    }

    $latencyMs = round((microtime(true) - $startTime) * 1000);

    json_response([
        'ok' => ($httpCode >= 200 && $httpCode < 400),
        'status' => $httpCode,
        'latency_ms' => $latencyMs,
        'final_url' => $finalUrl,
        'data' => json_decode($responseBody ?: '', true) ?? $responseBody
    ]);
} else {
    json_response([
        'ok' => false,
        'error' => 'Built-in tools have been removed; only rest_api, shared_env_api, and webhook tools are supported.'
    ], 400);
}
