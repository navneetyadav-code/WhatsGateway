<?php

declare(strict_types=1);

/**
 * Per-request correlation ID + structured JSON logging.
 *
 * X-Request-Id is accepted when it is a safe token (8-64 chars of
 * [A-Za-z0-9._-]); anything else is replaced with a generated ID so a
 * client cannot inject log/header content. The ID is returned on every
 * JSON response and stored on queue rows for end-to-end tracing.
 */

function request_id_is_valid(?string $raw): bool
{
    return $raw !== null && (bool) preg_match('/^[A-Za-z0-9._-]{8,64}$/', $raw);
}

function request_id_current(): string
{
    static $requestId = null;
    if ($requestId === null) {
        $incoming = $_SERVER['HTTP_X_REQUEST_ID'] ?? null;
        $requestId = request_id_is_valid(is_string($incoming) ? $incoming : null)
            ? $incoming
            : bin2hex(random_bytes(16));
    }
    return $requestId;
}

/** Test hook: forget the cached ID so a new header can be read. */
function request_id_reset_for_tests(): void
{
    // Static inside request_id_current() cannot be reset from here; tests
    // run each scenario in its own process instead. Kept as a no-op so
    // callers never depend on reset semantics in production.
}

function request_id_send_header(): void
{
    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        header('X-Request-Id: ' . request_id_current());
    }
}

/** Redact sensitive context values before they reach a log line. */
function log_redact_context(array $context): array
{
    $sensitive = '/(password|passwd|secret|token|api[_-]?key|authorization|credential|phone|recipient|body|message|payload|otp|cookie)/i';
    $out = [];
    foreach ($context as $key => $value) {
        if (preg_match($sensitive, (string) $key)) {
            $out[$key] = '[redacted]';
        } elseif (is_array($value)) {
            $out[$key] = log_redact_context($value);
        } elseif (is_string($value)) {
            // Allowlist discipline: callers pass operational keys only
            // (ids, counts, statuses, durations); any string value is
            // still sanitised so a phone/secret cannot ride along.
            $out[$key] = function_exists('obs_sanitize_error')
                ? (obs_sanitize_error($value) ?? '')
                : (strlen($value) > 500 ? substr($value, 0, 500) . '…' : $value);
        } else {
            $out[$key] = $value;
        }
    }
    return $out;
}

/**
 * One structured JSON log line: timestamp, level, event, service,
 * request_id, version/build, plus redacted context. Never pass message
 * bodies, phone numbers or secrets — redaction is a safety net, not a
 * licence.
 */
function log_json(string $level, string $event, array $context = []): void
{
    $line = array_merge([
        'ts' => gmdate('Y-m-d\TH:i:s\Z'),
        'level' => $level,
        'event' => $event,
        'service' => 'whatsapp-api',
        'request_id' => request_id_current(),
        'version' => getenv('APP_VERSION') ?: 'dev',
        'build_sha' => getenv('BUILD_SHA') ?: '',
    ], log_redact_context($context));
    error_log((string) json_encode($line, JSON_UNESCAPED_SLASHES));
}
