<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

ApiHelper::sendSecurityHeaders();
ApiHelper::requireMethod('POST', 'Saving SMTP configuration requires POST.');

$user = current_user();
if (!$user) {
    json_response(['ok' => false, 'error' => 'Unauthorized. Please log in.'], 401);
    exit;
}

verify_api_csrf();

$input = ApiHelper::jsonInput();
$id = !empty($input['id']) ? (int) $input['id'] : null;
$transport = trim((string) ($input['transport'] ?? 'smtp'));
if (!in_array($transport, ['smtp', 'http_api'], true)) {
    $transport = 'smtp';
}
$label = trim((string) ($input['label'] ?? ($transport === 'http_api' ? 'Email API' : 'Primary SMTP')));
$host = trim((string) ($input['host'] ?? ''));
$port = isset($input['port']) ? (int) $input['port'] : 587;
$encryption = trim((string) ($input['encryption'] ?? 'tls'));
$username = trim((string) ($input['username'] ?? ''));
$password = (string) ($input['password'] ?? '');
$fromEmail = trim((string) ($input['from_email'] ?? ''));
$fromName = trim((string) ($input['from_name'] ?? 'AI Assistant'));
$priority = (isset($input['priority']) && $input['priority'] !== '') ? max(1, (int) $input['priority']) : null;

// HTTP Email API fields
$httpUrl = trim((string) ($input['http_url'] ?? ''));
$httpAuthHeaderName = trim((string) ($input['http_auth_header_name'] ?? 'Authorization')) ?: 'Authorization';
$httpAuthHeaderValue = trim((string) ($input['http_auth_header_value'] ?? ''));
$httpBodyTemplateRaw = $input['http_body_template'] ?? '';

if (!in_array($encryption, ['tls', 'ssl', 'none'], true)) {
    $encryption = 'tls';
}

if (preg_match('/[\r\n\0]/', $fromName) || preg_match('/[\r\n\0]/', $username)) {
    json_response(['ok' => false, 'error' => 'Invalid control characters in sender name or username.'], 422);
    exit;
}

$httpConfig = null;
if ($transport === 'http_api') {
    if ($httpUrl === '') {
        json_response(['ok' => false, 'error' => 'Endpoint URL is required for Email API.'], 422);
        exit;
    }
    try {
        assert_safe_outbound_url($httpUrl);
    } catch (InvalidArgumentException $e) {
        json_response(['ok' => false, 'error' => 'SSRF validation failed: ' . $e->getMessage()], 422);
        exit;
    }
    if ($fromEmail === '' || !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
        json_response(['ok' => false, 'error' => 'Valid "From Email" address is required.'], 422);
        exit;
    }

    $parsedBody = $httpBodyTemplateRaw;
    if (is_string($httpBodyTemplateRaw) && trim($httpBodyTemplateRaw) !== '') {
        $decodedBody = json_decode($httpBodyTemplateRaw, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            json_response(['ok' => false, 'error' => 'Body Template must be valid JSON.'], 422);
            exit;
        }
        $parsedBody = $decodedBody;
    }

    $headers = [
        'Content-Type' => 'application/json',
        'Accept' => 'application/json',
    ];
    if ($httpAuthHeaderValue !== '') {
        $headers[$httpAuthHeaderName] = $httpAuthHeaderValue;
    }

    $httpConfig = [
        'method' => 'POST',
        'url' => $httpUrl,
        'headers' => $headers,
        'body_template' => $parsedBody,
    ];
    $parsedHost = (string) (parse_url($httpUrl, PHP_URL_HOST) ?: 'http_api');
    $host = $parsedHost;
    $port = 443;
    $encryption = 'tls';
    $username = $fromEmail;
} else {
    if ($host === '') {
        json_response(['ok' => false, 'error' => 'SMTP Host server is required (e.g. smtp.gmail.com).'], 422);
        exit;
    }

    try {
        assert_safe_smtp_target($host, $port);
    } catch (InvalidArgumentException $e) {
        json_response(['ok' => false, 'error' => 'SSRF validation failed: ' . $e->getMessage()], 422);
        exit;
    }

    if ($username === '') {
        json_response(['ok' => false, 'error' => 'SMTP Username/Email is required.'], 422);
        exit;
    }

    if ($fromEmail === '' || !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
        if (filter_var($username, FILTER_VALIDATE_EMAIL)) {
            $fromEmail = $username;
        } else {
            json_response(['ok' => false, 'error' => 'Valid "From Email" address is required.'], 422);
            exit;
        }
    }
}

$pdo = Database::pdo();
$userId = (int) $user['id'];

try {
    $pdo->beginTransaction();
    if ($id !== null) {
        $checkStmt = $pdo->prepare('SELECT id, password, http_config, priority FROM user_smtp_credentials WHERE id = ? AND user_id = ? LIMIT 1');
        $checkStmt->execute([$id, $userId]);
        $existing = $checkStmt->fetch();
        if (!$existing) {
            $pdo->rollBack();
            json_response(['ok' => false, 'error' => 'Email connector record not found.'], 404);
            exit;
        }

        $finalPassword = ($transport === 'smtp')
            ? (($password !== '') ? encrypt_credential($password) : (string) $existing['password'])
            : '';

        $existingHttp = !empty($existing['http_config']) ? (json_decode((string) $existing['http_config'], true) ?: null) : null;
        $finalHttpJson = null;
        if ($transport === 'http_api' && is_array($httpConfig)) {
            $finalHttpJson = json_encode(encrypt_execution_config_secrets($httpConfig, $existingHttp), JSON_UNESCAPED_SLASHES);
        }

        $targetPriority = $priority ?? (int) ($existing['priority'] ?? 1);
        $upStmt = $pdo->prepare(
            'UPDATE user_smtp_credentials
             SET label = ?, transport = ?, host = ?, port = ?, encryption = ?, username = ?, password = ?, http_config = ?, from_email = ?, from_name = ?, priority = ?, status = "active", last_error = NULL
             WHERE id = ? AND user_id = ?'
        );
        $upStmt->execute([$label, $transport, $host, $port, $encryption, $username, $finalPassword, $finalHttpJson, $fromEmail, $fromName, $targetPriority, $id, $userId]);
        $smtpId = $id;
        $priority = ApiHelper::normalizeOwnedPriorities($pdo, 'user_smtp_credentials', $userId, $smtpId, $targetPriority);
    } else {
        if ($transport === 'smtp' && $password === '') {
            $pdo->rollBack();
            json_response(['ok' => false, 'error' => 'SMTP Password or App Password is required.'], 422);
            exit;
        }
        if ($transport === 'http_api' && $httpAuthHeaderValue === '') {
            $pdo->rollBack();
            json_response(['ok' => false, 'error' => 'API Key / Auth header value is required for Email API.'], 422);
            exit;
        }

        $finalPassword = ($transport === 'smtp') ? encrypt_credential($password) : '';
        $finalHttpJson = ($transport === 'http_api' && is_array($httpConfig))
            ? json_encode(encrypt_execution_config_secrets($httpConfig, null), JSON_UNESCAPED_SLASHES)
            : null;

        if ($priority === null) {
            $maxStmt = $pdo->prepare('SELECT COALESCE(MAX(priority), 0) + 1 FROM user_smtp_credentials WHERE user_id = ?');
            $maxStmt->execute([$userId]);
            $targetPriority = max(1, (int) $maxStmt->fetchColumn());
        } else {
            $targetPriority = $priority;
        }

        $insStmt = $pdo->prepare(
            'INSERT INTO user_smtp_credentials 
             (user_id, label, transport, host, port, encryption, username, password, http_config, from_email, from_name, priority, is_active, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, "active")'
        );
        $insStmt->execute([$userId, $label, $transport, $host, $port, $encryption, $username, $finalPassword, $finalHttpJson, $fromEmail, $fromName, $targetPriority]);
        $smtpId = (int) $pdo->lastInsertId();
        $priority = ApiHelper::normalizeOwnedPriorities($pdo, 'user_smtp_credentials', $userId, $smtpId, $targetPriority);
    }
    $pdo->commit();

    json_response([
        'ok' => true,
        'message' => ($transport === 'http_api' ? 'Email API connector' : 'SMTP connector') . ' saved successfully.',
        'smtp' => [
            'id' => $smtpId,
            'label' => $label,
            'transport' => $transport,
            'host' => $host,
            'port' => $port,
            'encryption' => $encryption,
            'username' => $username,
            'from_email' => $fromEmail,
            'from_name' => $fromName,
            'priority' => $priority,
            'status' => 'active'
        ]
    ]);
} catch (\Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    json_response(['ok' => false, 'error' => 'Database error: ' . $e->getMessage()], 500);
}
