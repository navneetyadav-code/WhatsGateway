<?php

declare(strict_types=1);

/**
 * Shared AI Provider Client & Credential Loader
 *
 * Centralizes provider key loading (ai_provider_keys + legacy ai_agent_settings fallback),
 * provider priority resolution, and HTTP calls across Gemini, Groq, OpenRouter, and Custom endpoints.
 */
final class AiProviderClient
{
    public static function providerOrder(string $priority, bool $customMode = false): array
    {
        $p = strtolower(trim($priority));
        $third = $customMode ? 'custom' : 'openrouter';
        if ($p === 'groq') {
            return ['groq', 'gemini', $third];
        }
        if ($p === 'openrouter' || $p === 'custom') {
            return [$third, 'gemini', 'groq'];
        }
        return ['gemini', 'groq', $third];
    }

    /**
     * Load active AI keys grouped by provider, with legacy ai_agent_settings fallback.
     *
     * @return array{db_keys: array<int, array>, keys_by_provider: array<string, array>}
     */
    public static function loadUserKeysByProvider(PDO $pdo, int $userId, array $settings = []): array
    {
        $keysStmt = $pdo->prepare(
            'SELECT id, provider, label, api_key, model, endpoint, priority, is_active
             FROM ai_provider_keys
             WHERE user_id = ? AND is_active = 1
             ORDER BY priority ASC, id ASC'
        );
        $keysStmt->execute([$userId]);
        $dbKeys = $keysStmt->fetchAll(PDO::FETCH_ASSOC);

        $keysByProvider = [
            'gemini' => [],
            'groq' => [],
            'openrouter' => [],
            'custom' => [],
        ];

        foreach ($dbKeys as $k) {
            $prov = strtolower(trim((string) ($k['provider'] ?? '')));
            if (isset($keysByProvider[$prov])) {
                $keysByProvider[$prov][] = $k;
            }
            if ($prov === 'custom') {
                $keysByProvider['openrouter'][] = $k;
            }
        }

        if (empty($keysByProvider['gemini']) && !empty($settings['gemini_api_key'])) {
            $keysByProvider['gemini'][] = [
                'id' => null,
                'provider' => 'gemini',
                'api_key' => decrypt_credential((string) $settings['gemini_api_key']),
                'model' => $settings['gemini_model'] ?? 'gemini-3.5-flash',
                'label' => 'Legacy Gemini Key',
            ];
        }
        if (empty($keysByProvider['groq']) && !empty($settings['groq_api_key'])) {
            $keysByProvider['groq'][] = [
                'id' => null,
                'provider' => 'groq',
                'api_key' => decrypt_credential((string) $settings['groq_api_key']),
                'model' => $settings['groq_model'] ?? 'openai/gpt-oss-120b',
                'label' => 'Legacy Groq Key',
            ];
        }
        $legacyCustomKey = $settings['custom_api_key'] ?? ($settings['openrouter_api_key'] ?? '');
        if (empty($keysByProvider['openrouter']) && !empty($legacyCustomKey)) {
            $entry = [
                'id' => null,
                'provider' => 'openrouter',
                'api_key' => decrypt_credential((string) $legacyCustomKey),
                'model' => $settings['custom_model'] ?? ($settings['openrouter_model'] ?? 'meta-llama/llama-3.3-70b-instruct:free'),
                'endpoint' => $settings['custom_endpoint'] ?? '',
                'label' => 'Legacy OpenRouter/Custom Key',
            ];
            $keysByProvider['openrouter'][] = $entry;
            $keysByProvider['custom'][] = $entry;
        }

        return [
            'db_keys' => $dbKeys,
            'keys_by_provider' => $keysByProvider,
        ];
    }

    /**
     * Execute a single prompt against Gemini, Groq, OpenRouter, or a Custom OpenAI-compatible endpoint.
     *
     * @param array{
     *   temperature?: float,
     *   max_tokens?: int,
     *   timeout?: int,
     *   connect_timeout?: int,
     *   endpoint?: string,
     *   response_mime_type?: string,
     *   response_format_json?: bool,
     *   extra_headers?: array<string>,
     *   ssl_verify?: bool
     * } $options
     * @return array{ok: bool, status: int, text: string, error: ?string, raw: string, latency_ms: int}
     */
    public static function call(string $provider, string $apiKey, string $model, string $prompt, array $options = []): array
    {
        $prov = strtolower(trim($provider));
        $cleanKey = trim($apiKey);
        $cleanModel = trim($model);
        $timeout = max(1, (int) ($options['timeout'] ?? 20));
        $connectTimeout = max(1, (int) ($options['connect_timeout'] ?? 7));
        $temperature = (float) ($options['temperature'] ?? 0.2);
        $maxTokens = max(1, (int) ($options['max_tokens'] ?? 1000));

        $headers = ['Content-Type: application/json'];
        if (!empty($options['extra_headers']) && is_array($options['extra_headers'])) {
            $headers = array_merge($headers, $options['extra_headers']);
        }

        if ($prov === 'gemini') {
            $targetModel = preg_replace('/^models\//', '', $cleanModel) ?: 'gemini-2.5-flash';
            $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($targetModel) . ':generateContent?key=' . urlencode($cleanKey);
            $genConfig = [
                'temperature' => $temperature,
                'maxOutputTokens' => $maxTokens,
            ];
            if (!empty($options['response_mime_type'])) {
                $genConfig['responseMimeType'] = (string) $options['response_mime_type'];
            }
            $payload = json_encode([
                'contents' => [
                    ['parts' => [['text' => $prompt]]],
                ],
                'generationConfig' => $genConfig,
            ]);
        } else {
            if ($prov === 'groq') {
                $url = 'https://api.groq.com/openai/v1/chat/completions';
            } elseif ($prov === 'openrouter' && empty($options['endpoint'])) {
                $url = 'https://openrouter.ai/api/v1/chat/completions';
            } else {
                $endpoint = rtrim(trim((string) ($options['endpoint'] ?? 'https://api.openai.com/v1')), '/');
                if ($endpoint === '') {
                    $endpoint = 'https://api.openai.com/v1';
                }
                $url = str_ends_with($endpoint, '/chat/completions') ? $endpoint : $endpoint . '/chat/completions';
            }

            $headers[] = 'Authorization: Bearer ' . $cleanKey;
            $body = [
                'model' => $cleanModel,
                'messages' => [
                    ['role' => 'user', 'content' => $prompt],
                ],
                'temperature' => $temperature,
                'max_tokens' => $maxTokens,
            ];
            if (!empty($options['response_format_json'])) {
                $body['response_format'] = ['type' => 'json_object'];
            }
            $payload = json_encode($body);
        }

        $startTime = microtime(true);
        try {
            $res = safe_curl_request($url, [
                'method' => 'POST',
                'headers' => $headers,
                'body' => $payload,
                'timeout' => $timeout,
                'connect_timeout' => $connectTimeout,
                'require_https' => true,
                'allow_loopback' => false,
            ], 0);
        } catch (Throwable $e) {
            $latencyMs = (int) round((microtime(true) - $startTime) * 1000);
            return [
                'ok' => false,
                'status' => 0,
                'text' => '',
                'error' => 'SSRF/Network validation failed: ' . $e->getMessage(),
                'raw' => '',
                'latency_ms' => $latencyMs,
            ];
        }

        $latencyMs = (int) round((microtime(true) - $startTime) * 1000);
        $raw = (string) ($res['body'] ?? '');
        $status = (int) ($res['status'] ?? 0);
        $curlError = (string) ($res['error'] ?? '');

        if ($curlError !== '') {
            return [
                'ok' => false,
                'status' => $status,
                'text' => '',
                'error' => "Network/cURL Error: {$curlError}",
                'raw' => $raw,
                'latency_ms' => $latencyMs,
            ];
        }

        $decoded = json_decode($raw, true);
        if ($status >= 200 && $status < 300) {
            $text = $prov === 'gemini'
                ? (string) ($decoded['candidates'][0]['content']['parts'][0]['text'] ?? '')
                : (string) ($decoded['choices'][0]['message']['content'] ?? '');
            return [
                'ok' => true,
                'status' => $status,
                'text' => trim($text),
                'error' => null,
                'raw' => $raw,
                'latency_ms' => $latencyMs,
            ];
        }

        $errMsg = (string) ($decoded['error']['message'] ?? '');
        if ($errMsg === '') {
            $errMsg = "HTTP {$status}: " . substr(strip_tags($raw), 0, 150);
        }

        return [
            'ok' => false,
            'status' => $status,
            'text' => '',
            'error' => $errMsg,
            'raw' => $raw,
            'latency_ms' => $latencyMs,
        ];
    }

    /**
     * Record one attempt's outcome for a key.
     *
     * The status/fail_count write always happens immediately, so a failed
     * key is visible as failed before the next fallback attempt. The
     * priority demotion that follows a failure can be deferred with
     * $deferDemotion when the caller is walking a candidate list it has
     * already loaded (the next attempt's order does not depend on the
     * stored priorities): the caller collects the failed ids and calls
     * demoteFailedKeysToEnd() once when the cascade ends, instead of
     * renumbering every key after each failure. Final priorities are
     * identical either way; only the demotion's visibility to concurrent
     * requests is delayed until the cascade finishes.
     */
    public static function markKeyStatus(PDO $pdo, ?int $keyId, int $userId, bool $success, ?string $error = null, bool $deferDemotion = false): void
    {
        if (!$keyId) {
            return;
        }
        if ($success) {
            $pdo->prepare(
                'UPDATE ai_provider_keys SET status = "active", last_error = NULL, last_used_at = NOW(), fail_count = 0 WHERE id = ? AND user_id = ?'
            )->execute([$keyId, $userId]);
        } else {
            $pdo->prepare(
                'UPDATE ai_provider_keys SET status = "error", last_error = ?, fail_count = fail_count + 1 WHERE id = ? AND user_id = ?'
            )->execute([substr((string) $error, 0, 255), $keyId, $userId]);

            if (!$deferDemotion) {
                self::demoteFailedKeysToEnd($pdo, $userId, [$keyId]);
            }
        }
    }

    /**
     * Move failed keys to the end of the user's priority order, in the
     * order they failed, and compact priorities to 1..N — as one SELECT
     * plus at most one CASE update, however many keys failed. This is the
     * same final order as demoting each key one at a time (unfailed keys
     * keep their relative order, then failed keys in failure order; a key
     * that failed twice keeps its last failure position). Ids that no
     * longer exist for this user are ignored for ordering, matching the
     * final state of the one-at-a-time form.
     *
     * @param array<int, int|null> $failedKeyIds Failed key ids in failure order
     */
    public static function demoteFailedKeysToEnd(PDO $pdo, int $userId, array $failedKeyIds): void
    {
        $failedOrder = [];
        foreach ($failedKeyIds as $keyId) {
            $keyId = (int) $keyId;
            if ($keyId <= 0) {
                continue;
            }
            $failedOrder = array_values(array_filter($failedOrder, static fn(int $id): bool => $id !== $keyId));
            $failedOrder[] = $keyId;
        }
        if ($failedOrder === []) {
            return;
        }
        $failedSet = array_flip($failedOrder);

        $stmt = $pdo->prepare('SELECT id, priority FROM ai_provider_keys WHERE user_id = ? ORDER BY priority ASC, id ASC');
        $stmt->execute([$userId]);
        $priorityById = [];
        $orderedIds = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $priorityById[(int) $row['id']] = (int) $row['priority'];
            if (!isset($failedSet[(int) $row['id']])) {
                $orderedIds[] = (int) $row['id'];
            }
        }
        foreach ($failedOrder as $keyId) {
            if (isset($priorityById[$keyId])) {
                $orderedIds[] = $keyId;
            }
        }

        // Skip the renumber only when it would write the values already
        // stored: failed keys already last in failure order and priorities
        // already the compact 1..N sequence. Any gap/duplicate renumbers.
        $alreadyCompact = true;
        foreach ($orderedIds as $idx => $kid) {
            if (($priorityById[$kid] ?? null) !== $idx + 1) {
                $alreadyCompact = false;
                break;
            }
        }
        if (!$alreadyCompact) {
            ApiHelper::updateOwnedPrioritiesBatched($pdo, 'ai_provider_keys', $userId, $orderedIds);
        }
    }
}

