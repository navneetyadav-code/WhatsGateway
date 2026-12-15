<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

ApiHelper::sendSecurityHeaders();
ApiHelper::requireMethod('POST', 'cURL parsing requires POST.');

$user = current_user();
if (!$user) {
    json_response(['ok' => false, 'error' => 'Unauthorized. Please log in.'], 401);
    exit;
}

verify_api_csrf();

$input = ApiHelper::jsonInput();
$rawCurl = trim((string) ($input['curl'] ?? ''));

if ($rawCurl === '') {
    json_response(['ok' => false, 'error' => 'Paste a provider cURL command first.'], 422);
    exit;
}

$parsed = CurlImporter::parse($rawCurl);
if (!$parsed || empty($parsed['execution_config']['url'])) {
    json_response(['ok' => false, 'error' => 'Could not parse a valid cURL command. Make sure it starts with curl and includes an https:// URL.'], 422);
    exit;
}

$exec = $parsed['execution_config'];
$url = (string) ($exec['url'] ?? '');

try {
    assert_safe_outbound_url($url);
} catch (InvalidArgumentException $e) {
    json_response(['ok' => false, 'error' => 'Security check failed: ' . $e->getMessage()], 422);
    exit;
}

$headers = is_array($exec['headers'] ?? null) ? $exec['headers'] : [];
$authHeaderName = 'Authorization';
$authHeaderValue = '';
foreach ($headers as $hk => $hv) {
    $lower = strtolower((string) $hk);
    if (in_array($lower, ['authorization', 'api-key', 'x-api-key', 'x-postmark-server-token'], true)
        || (preg_match('/(key|token|auth|secret)/i', $lower) && !in_array($lower, ['content-type', 'accept', 'user-agent'], true))) {
        $authHeaderName = (string) $hk;
        $authHeaderValue = (string) $hv;
        break;
    }
}

$bodyTemplate = $exec['body_template'] ?? null;
if (is_array($bodyTemplate)) {
    // Normalize common email payload keys into {from}, {from_email}, {from_name}, {to}, {subject}, {text}, {html}
    $normalizeEmailFields = static function (array $node, string $parentKey = '') use (&$normalizeEmailFields): array {
        $lp = strtolower($parentKey);
        $isSenderContext = in_array($lp, ['sender', 'from'], true);
        $isToContext = in_array($lp, ['to', 'recipients'], true);
        $isContentContext = ($lp === 'content');
        $contentType = strtolower((string) ($node['type'] ?? ''));

        foreach ($node as $k => $v) {
            $lk = strtolower((string) $k);
            if (is_string($v)) {
                $isEmailOrPlaceholder = str_contains($v, '@') || (bool) preg_match('/^\{[a-z0-9_]+\}$/i', trim($v));
                if (in_array($lk, ['subject', 'title'], true)) {
                    $node[$k] = '{subject}';
                } elseif (in_array($lk, ['text', 'textcontent', 'textbody', 'plain_text', 'body'], true)) {
                    $node[$k] = '{text}';
                } elseif (in_array($lk, ['html', 'htmlcontent', 'htmlbody'], true)) {
                    $node[$k] = '{html}';
                } elseif ($isContentContext && $lk === 'value') {
                    $node[$k] = str_contains($contentType, 'html') ? '{html}' : '{text}';
                } elseif ($lk === 'from' && $isEmailOrPlaceholder) {
                    $node[$k] = '{from}';
                } elseif (($lk === 'to' || ($isToContext && is_int($k))) && $isEmailOrPlaceholder) {
                    $node[$k] = '{to}';
                } elseif ($isSenderContext && $lk === 'email' && $isEmailOrPlaceholder) {
                    $node[$k] = '{from_email}';
                } elseif ($isSenderContext && $lk === 'name') {
                    $node[$k] = '{from_name}';
                } elseif ($lk === 'email' && $isEmailOrPlaceholder) {
                    $node[$k] = '{to}';
                }
            } elseif (is_array($v)) {
                $nextParent = is_string($k) ? $k : $parentKey;
                $node[$k] = $normalizeEmailFields($v, $nextParent);
            }
        }
        return $node;
    };
    $bodyTemplate = $normalizeEmailFields($bodyTemplate);
}

json_response([
    'ok' => true,
    'url' => $url,
    'method' => strtoupper((string) ($exec['method'] ?? 'POST')),
    'auth_header_name' => $authHeaderName,
    'auth_header_value' => $authHeaderValue,
    'body_template' => $bodyTemplate,
]);
