<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

ApiHelper::sendSecurityHeaders();
$httpMethod = ApiHelper::requireMethod('POST', 'AI assist requires POST.');

$user = ApiHelper::authenticateSessionOrApiKey([
    'order' => 'session_first',
    'method' => $httpMethod,
    'enforce_session_csrf' => 'strict',
    'fetch_full_user' => true,
    'rate_limit_endpoint' => 'tools:ai-assist',
    'required_scope' => 'tools',
    'unauthorized_error' => 'Unauthorized. Please log in to your dashboard.',
]);

$userId = (int) $user['id'];
$pdo = Database::pdo();
$input = ApiHelper::jsonInput();

$mode = trim((string) ($input['mode'] ?? 'params')); // description | params
$toolName = trim((string) ($input['tool_name'] ?? ''));
$description = trim((string) ($input['description'] ?? ''));
$restMethod = strtoupper(trim((string) ($input['method'] ?? 'GET')));
$url = trim((string) ($input['url'] ?? ''));

if ($mode === 'description' && $toolName === '' && $url === '') {
    json_response(['ok' => false, 'error' => 'Enter a Tool Name or Endpoint URL first.'], 422);
}
if ($mode === 'params' && $url === '' && $toolName === '') {
    json_response(['ok' => false, 'error' => 'Paste an Endpoint URL or enter a Tool Name first.'], 422);
}

/**
 * Deterministic fallback: extract {param} placeholders and ?query=val params from URL.
 */
function extract_params_from_url(string $rawUrl): array
{
    $params = [];
    $seen = [];
    $rewrittenUrl = $rawUrl;

    if (preg_match_all('/\{([a-zA-Z0-9_]+)\}/', $rawUrl, $matches)) {
        foreach ($matches[1] as $p) {
            $k = strtolower($p);
            if (!isset($seen[$k])) {
                $seen[$k] = true;
                $params[] = [
                    'name' => $p,
                    'type' => 'STRING',
                    'description' => 'Value for ' . str_replace('_', ' ', $p),
                    'required' => true,
                ];
            }
        }
    }

    $qPos = strpos($rawUrl, '?');
    if ($qPos !== false) {
        $base = substr($rawUrl, 0, $qPos);
        $queryStr = substr($rawUrl, $qPos + 1);
        $pairs = explode('&', $queryStr);
        $newPairs = [];
        foreach ($pairs as $pair) {
            if ($pair === '' || !str_contains($pair, '=')) {
                if ($pair !== '') {
                    $newPairs[] = $pair;
                }
                continue;
            }
            [$qk, $qv] = explode('=', $pair, 2);
            $qk = trim($qk);
            if ($qk === '') {
                continue;
            }
            $newPairs[] = $qk . '={' . $qk . '}';
            $k = strtolower($qk);
            if (!isset($seen[$k])) {
                $seen[$k] = true;
                $isNum = is_numeric($qv);
                $params[] = [
                    'name' => $qk,
                    'type' => $isNum ? 'NUMBER' : 'STRING',
                    'description' => 'Query parameter: ' . str_replace('_', ' ', $qk),
                    'required' => true,
                ];
            }
        }
        $rewrittenUrl = $base . ($newPairs ? '?' . implode('&', $newPairs) : '');
    }

    return ['parameters' => $params, 'rewritten_url' => $rewrittenUrl];
}

// Load active user AI keys
$settingsStmt = $pdo->prepare('SELECT * FROM ai_agent_settings WHERE user_id = ? LIMIT 1');
$settingsStmt->execute([$userId]);
$aiSettings = $settingsStmt->fetch(PDO::FETCH_ASSOC) ?: [];

$loadedKeys = AiProviderClient::loadUserKeysByProvider($pdo, $userId, $aiSettings);
$keysByProvider = $loadedKeys['keys_by_provider'];
$providerOrder = AiProviderClient::providerOrder((string) ($aiSettings['provider_priority'] ?? 'gemini'));

$candidates = [];
foreach ($providerOrder as $prov) {
    foreach (($keysByProvider[$prov] ?? []) as $k) {
        if ((int) ($k['is_active'] ?? 1) === 1 && !empty($k['api_key'])) {
            $candidates[] = $k;
        }
    }
}

if ($mode === 'description') {
    if (!$candidates) {
        $fallback = $toolName !== ''
            ? "Calls {$restMethod} {$toolName} to fetch or update data."
            : "Executes {$restMethod} request to the configured endpoint.";
        json_response(['ok' => true, 'description' => $fallback, 'source' => 'fallback']);
    }

    $prompt = "Write a concise 1-2 sentence AI tool description (max 35 words) telling an AI assistant when to call this tool.\n"
        . "Tool Name: " . ($toolName ?: 'Custom Tool') . "\n"
        . "HTTP Method: {$restMethod}\n"
        . "Endpoint URL: " . ($url ?: 'N/A') . "\n"
        . "Return ONLY the plain description text, no quotes or markdown.";

    $failedKeyIds = [];
    foreach ($candidates as $k) {
        $apiKey = decrypt_credential(trim((string) ($k['api_key'] ?? '')));
        if ($apiKey === '') {
            continue;
        }
        $model = trim((string) ($k['model'] ?? ''));
        $res = AiProviderClient::call((string) $k['provider'], $apiKey, $model, $prompt, [
            'max_tokens' => 110,
            'temperature' => 0.2,
            'timeout' => 15,
            'extra_headers' => (strtolower((string) $k['provider']) === 'openrouter')
                ? ['HTTP-Referer: https://whatsgateway.local', 'X-Title: WhatsGateway']
                : [],
        ]);
        $kid = isset($k['id']) ? (int) $k['id'] : null;
        if (!empty($res['ok']) && trim((string) $res['text']) !== '') {
            AiProviderClient::demoteFailedKeysToEnd($pdo, $userId, $failedKeyIds);
            AiProviderClient::markKeyStatus($pdo, $kid, $userId, true);
            $cleanDesc = trim((string) $res['text'], " \t\n\r\0\x0B\"'");
            json_response(['ok' => true, 'description' => $cleanDesc, 'source' => (string) $k['provider']]);
        }
        AiProviderClient::markKeyStatus($pdo, $kid, $userId, false, $res['error'] ?? 'AI description failed', true);
        $failedKeyIds[] = $kid;
    }

    AiProviderClient::demoteFailedKeysToEnd($pdo, $userId, $failedKeyIds);
    json_response(['ok' => false, 'error' => 'AI providers failed to generate description.'], 502);
}

// mode === 'params'
$deterministic = extract_params_from_url($url);

if (!$candidates) {
    if ($deterministic['parameters']) {
        json_response([
            'ok' => true,
            'source' => 'url_parser',
            'parameters' => $deterministic['parameters'],
            'rewritten_url' => $deterministic['rewritten_url'],
            'body_template' => null,
            'description' => $description !== '' ? $description : ($toolName !== '' ? "Calls {$toolName} via {$restMethod}." : ''),
        ]);
    }
    json_response(['ok' => false, 'error' => 'No active AI key configured in AI Credentials, and no query/{param} placeholders found in URL.'], 422);
}

$prompt = "You are an API tool schema assistant. Given the tool metadata below, infer the input parameters the AI should collect from the user.\n"
    . "Tool Name: " . ($toolName ?: 'Custom API Tool') . "\n"
    . "Description: " . ($description ?: 'N/A') . "\n"
    . "HTTP Method: {$restMethod}\n"
    . "Endpoint URL: " . ($url ?: 'N/A') . "\n\n"
    . "Return ONLY valid JSON with this exact schema:\n"
    . "{\n"
    . "  \"rewritten_url\": \"URL with {param_name} placeholders for path/query params\",\n"
    . "  \"description\": \"Concise 1-2 sentence AI tool description (max 35 words) if missing\",\n"
    . "  \"body_template\": null or JSON object with {param_name} placeholders for POST/PUT/PATCH,\n"
    . "  \"parameters\": [\n"
    . "    {\"name\": \"snake_case_name\", \"type\": \"STRING|NUMBER|INTEGER|BOOLEAN\", \"description\": \"Short param description\", \"required\": true}\n"
    . "  ]\n"
    . "}";

$failedKeyIds = [];
foreach ($candidates as $k) {
    $apiKey = decrypt_credential(trim((string) ($k['api_key'] ?? '')));
    if ($apiKey === '') {
        continue;
    }
    $model = trim((string) ($k['model'] ?? ''));
    $res = AiProviderClient::call((string) $k['provider'], $apiKey, $model, $prompt, [
        'max_tokens' => 600,
        'temperature' => 0.15,
        'timeout' => 20,
        'response_mime_type' => 'application/json',
        'extra_headers' => (strtolower((string) $k['provider']) === 'openrouter')
            ? ['HTTP-Referer: https://whatsgateway.local', 'X-Title: WhatsGateway']
            : [],
    ]);
    $kid = isset($k['id']) ? (int) $k['id'] : null;
    if (!empty($res['ok']) && trim((string) $res['text']) !== '') {
        $rawText = trim((string) $res['text']);
        $rawText = preg_replace('/^```(?:json)?\s*|\s*```$/m', '', $rawText) ?? $rawText;
        $decoded = json_decode($rawText, true);
        if (is_array($decoded) && isset($decoded['parameters']) && is_array($decoded['parameters'])) {
            AiProviderClient::demoteFailedKeysToEnd($pdo, $userId, $failedKeyIds);
            AiProviderClient::markKeyStatus($pdo, $kid, $userId, true);
            json_response([
                'ok' => true,
                'source' => (string) $k['provider'],
                'parameters' => $decoded['parameters'],
                'rewritten_url' => (string) ($decoded['rewritten_url'] ?? $deterministic['rewritten_url']),
                'body_template' => $decoded['body_template'] ?? null,
                'description' => (string) ($decoded['description'] ?? $description),
            ]);
        }
    }
    AiProviderClient::markKeyStatus($pdo, $kid, $userId, false, $res['error'] ?? 'AI params generation failed', true);
    $failedKeyIds[] = $kid;
}

AiProviderClient::demoteFailedKeysToEnd($pdo, $userId, $failedKeyIds);

if ($deterministic['parameters']) {
    json_response([
        'ok' => true,
        'source' => 'url_parser',
        'parameters' => $deterministic['parameters'],
        'rewritten_url' => $deterministic['rewritten_url'],
        'body_template' => null,
        'description' => $description,
    ]);
}

json_response(['ok' => false, 'error' => 'Failed to generate parameters from AI.'], 502);
