<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

ApiHelper::sendSecurityHeaders();
ApiHelper::requireMethod('POST', 'SMTP test requires POST.');

$user = current_user();
if (!$user) {
    json_response(['ok' => false, 'error' => 'Unauthorized. Please log in.'], 401);
    exit;
}

verify_api_csrf();

$input = ApiHelper::jsonInput();
$id = !empty($input['id']) ? (int) $input['id'] : null;
$host = trim((string) ($input['host'] ?? ''));
$port = isset($input['port']) ? (int) $input['port'] : 587;
$encryption = trim((string) ($input['encryption'] ?? 'tls'));
$username = trim((string) ($input['username'] ?? ''));
$password = (string) ($input['password'] ?? '');
$fromEmail = trim((string) ($input['from_email'] ?? ''));
$fromName = trim((string) ($input['from_name'] ?? 'AI Assistant'));
$testRecipient = trim((string) ($input['test_recipient'] ?? ''));

$pdo = Database::pdo();
$userId = (int) $user['id'];

// If record ID passed, fill missing fields from DB and prevent redirecting saved credentials to another host
if ($id !== null) {
    $stmt = $pdo->prepare('SELECT * FROM user_smtp_credentials WHERE id = ? AND user_id = ? LIMIT 1');
    $stmt->execute([$id, $userId]);
    $smtpRow = $stmt->fetch();
    if (!$smtpRow) {
        json_response(['ok' => false, 'error' => 'Email connector not found.'], 404);
        exit;
    }

    if (($smtpRow['transport'] ?? 'smtp') === 'http_api') {
        $httpCfg = json_decode((string) ($smtpRow['http_config'] ?? '{}'), true);
        if (!is_array($httpCfg) || empty($httpCfg['url'])) {
            json_response(['ok' => false, 'error' => 'Invalid HTTP Email API configuration.'], 422);
            exit;
        }
        $httpCfg = decrypt_execution_config_secrets($httpCfg);
        $targetUrl = (string) $httpCfg['url'];
        $fromEmailVal = $fromEmail !== '' ? $fromEmail : (string) $smtpRow['from_email'];
        $fromNameVal = $fromName !== '' ? $fromName : ((string) ($smtpRow['from_name'] ?? 'AI Assistant'));
        $recipientVal = $testRecipient !== '' ? $testRecipient : $fromEmailVal;
        $vars = [
            'from' => $fromEmailVal,
            'from_email' => $fromEmailVal,
            'from_name' => $fromNameVal,
            'to' => $recipientVal,
            'subject' => 'WhatsGateway Email API Test',
            'text' => 'Test email from WhatsGateway Email Connector.',
            'html' => '<p>Test email from WhatsGateway Email Connector.</p>',
        ];
        $interpolate = static function ($node) use (&$interpolate, $vars) {
            if (is_string($node)) {
                return str_replace(
                    ['{from}', '{from_email}', '{from_name}', '{to}', '{subject}', '{text}', '{html}'],
                    [$vars['from'], $vars['from_email'], $vars['from_name'], $vars['to'], $vars['subject'], $vars['text'], $vars['html']],
                    $node
                );
            }
            if (is_array($node)) {
                foreach ($node as $k => $v) {
                    $node[$k] = $interpolate($v);
                }
            }
            return $node;
        };

        $bodyPayload = $interpolate($httpCfg['body_template'] ?? $vars);
        $rawHeaders = [];
        foreach ((array) ($httpCfg['headers'] ?? []) as $hk => $hv) {
            $rawHeaders[] = $hk . ': ' . $hv;
        }
        $startTime = microtime(true);
        try {
            $res = safe_curl_request($targetUrl, [
                'method' => strtoupper((string) ($httpCfg['method'] ?? 'POST')),
                'headers' => $rawHeaders,
                'body' => is_string($bodyPayload) ? $bodyPayload : json_encode($bodyPayload, JSON_UNESCAPED_SLASHES),
                'timeout' => 15,
                'allow_http' => false,
            ]);
            $latencyMs = round((microtime(true) - $startTime) * 1000);
            $ok = $res['status'] >= 200 && $res['status'] < 300;
            $pdo->prepare('UPDATE user_smtp_credentials SET status = ?, last_error = ?, last_used_at = NOW() WHERE id = ? AND user_id = ?')
                ->execute([$ok ? 'active' : 'error', $ok ? null : ('HTTP ' . $res['status']), $id, $userId]);
            if (!$ok) {
                json_response(['ok' => false, 'error' => 'Email API returned HTTP ' . $res['status'] . ': ' . substr((string) $res['body'], 0, 200)], 502);
            }
            json_response([
                'ok' => true,
                'message' => "Test email dispatched via HTTP API to {$recipientVal} (HTTP {$res['status']}).",
                'latency_ms' => $latencyMs,
            ]);
        } catch (Throwable $e) {
            json_response(['ok' => false, 'error' => 'Email API test failed: ' . $e->getMessage()], 502);
        }
        exit;
    }

    $usingSavedPassword = ($password === '');
    if ($usingSavedPassword) {
        if (($host !== '' && strcasecmp($host, (string) $smtpRow['host']) !== 0)
            || ($username !== '' && $username !== (string) $smtpRow['username'])
            || ($port > 0 && $port !== (int) $smtpRow['port'])) {
            json_response([
                'ok' => false,
                'error' => 'Cannot override host, port, or username when testing a saved SMTP password. Supply the password explicitly to test a different server.',
            ], 422);
            exit;
        }
        $host = (string) $smtpRow['host'];
        $port = (int) $smtpRow['port'];
        $encryption = (string) $smtpRow['encryption'];
        $username = (string) $smtpRow['username'];
        $password = decrypt_credential((string) $smtpRow['password']);
    } else {
        if ($host === '') $host = (string) $smtpRow['host'];
        if ($port <= 0) $port = (int) $smtpRow['port'];
        if ($encryption === '') $encryption = (string) $smtpRow['encryption'];
        if ($username === '') $username = (string) $smtpRow['username'];
    }
    if ($fromEmail === '') $fromEmail = (string) $smtpRow['from_email'];
    if ($fromName === '') $fromName = (string) $smtpRow['from_name'];
}

if ($host === '' || $username === '' || $password === '') {
    json_response(['ok' => false, 'error' => 'Host, Username, and Password are required to test SMTP.'], 422);
    exit;
}

if ($fromEmail === '') {
    $fromEmail = filter_var($username, FILTER_VALIDATE_EMAIL) ? $username : 'noreply@localhost';
}

if (preg_match('/[\r\n\0]/', $username . $fromName . $fromEmail . $testRecipient)) {
    json_response(['ok' => false, 'error' => 'Invalid control characters in SMTP email fields.'], 422);
    exit;
}

try {
    $smtpMeta = assert_safe_smtp_target($host, $port);
} catch (InvalidArgumentException $e) {
    json_response(['ok' => false, 'error' => 'SSRF validation failed: ' . $e->getMessage()], 422);
    exit;
}

$startTime = microtime(true);

function smtp_cmd($socket, string $cmd, array $expectedCodes = [250]): array {
    if ($cmd !== '') {
        fwrite($socket, $cmd . "\r\n");
    }
    $response = '';
    while (!feof($socket)) {
        $line = fgets($socket, 1024);
        if ($line === false) break;
        $response .= $line;
        if (strlen($line) >= 4 && $line[3] === ' ') break;
    }
    $code = (int) substr($response, 0, 3);
    if (!in_array($code, $expectedCodes, true)) {
        return [false, $code, trim($response)];
    }
    return [true, $code, trim($response)];
}

try {
    $cleanHost = $smtpMeta['clean_host'];
    $pinnedIp = $smtpMeta['primary_ip'];
    $dialHost = filter_var($pinnedIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? "[{$pinnedIp}]" : $pinnedIp;
    $targetHost = ($encryption === 'ssl' || $port === 465) ? "ssl://{$dialHost}" : $dialHost;
    $context = stream_context_create([
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'peer_name' => $cleanHost,
        ]
    ]);

    $socket = @stream_socket_client(
        "{$targetHost}:{$port}",
        $errno,
        $errstr,
        10,
        STREAM_CLIENT_CONNECT,
        $context
    );

    if (!$socket) {
        throw new \Exception("Connection failed to {$host}:{$port} ({$errno}: {$errstr})");
    }

    stream_set_timeout($socket, 12);

    // 1. Initial Greeting
    [$ok, $code, $resp] = smtp_cmd($socket, '', [220]);
    if (!$ok) throw new \Exception("Server greeting rejected: [{$code}] {$resp}");

    // 2. EHLO
    [$ok, $code, $resp] = smtp_cmd($socket, "EHLO localhost", [250]);
    if (!$ok) throw new \Exception("EHLO failed: [{$code}] {$resp}");

    // 3. STARTTLS if port 587 or tls encryption
    if (($port === 587 || $encryption === 'tls') && $encryption !== 'ssl' && $port !== 465) {
        [$ok, $code, $resp] = smtp_cmd($socket, "STARTTLS", [220]);
        if (!$ok) {
            throw new \Exception("STARTTLS rejected by {$host}:{$port} ([{$code}] {$resp}). Refusing to authenticate without TLS.");
        }
        $crypto = @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
        if (!$crypto) {
            throw new \Exception("TLS Handshake negotiation failed on {$host}:{$port}.");
        }
        [$ok, $code, $resp] = smtp_cmd($socket, "EHLO localhost", [250]);
        if (!$ok) throw new \Exception("EHLO after STARTTLS failed: [{$code}] {$resp}");
    }

    // 4. AUTH LOGIN
    [$ok, $code, $resp] = smtp_cmd($socket, "AUTH LOGIN", [334]);
    if (!$ok) throw new \Exception("AUTH LOGIN command rejected: [{$code}] {$resp}");

    // Username
    [$ok, $code, $resp] = smtp_cmd($socket, base64_encode($username), [334]);
    if (!$ok) throw new \Exception("Username rejected by SMTP server: [{$code}] {$resp}");

    // Password
    [$ok, $code, $resp] = smtp_cmd($socket, base64_encode($password), [235]);
    if (!$ok) throw new \Exception("Authentication Failed (535): Invalid username or app password. [{$code}] {$resp}");

    // 5. Optional real dispatch test if test_recipient provided
    $sentMail = false;
    if ($testRecipient !== '' && filter_var($testRecipient, FILTER_VALIDATE_EMAIL)) {
        [$ok, $code, $resp] = smtp_cmd($socket, "MAIL FROM: <{$fromEmail}>", [250]);
        if (!$ok) throw new \Exception("MAIL FROM failed: [{$code}] {$resp}");

        [$ok, $code, $resp] = smtp_cmd($socket, "RCPT TO: <{$testRecipient}>", [250, 251]);
        if (!$ok) throw new \Exception("RCPT TO <{$testRecipient}> rejected: [{$code}] {$resp}");

        [$ok, $code, $resp] = smtp_cmd($socket, "DATA", [354]);
        if (!$ok) throw new \Exception("DATA initiation rejected: [{$code}] {$resp}");

        $date = date('r');
        $headers = [
            "Date: {$date}",
            "From: \"{$fromName}\" <{$fromEmail}>",
            "To: <{$testRecipient}>",
            "Subject: WhatsGateway AI Agent: SMTP Test Email",
            "X-Mailer: WhatsGateway-Tenant-SMTP",
            "Content-Type: text/plain; charset=UTF-8"
        ];
        $body = "Congratulations!\n\nYour SMTP email server [{$host}] is successfully verified and isolated for your WhatsGateway workspace.\n\nTested At: " . date('Y-m-d H:i:s T') . "\nSender: {$fromName} <{$fromEmail}>";

        $emailData = implode("\r\n", $headers) . "\r\n\r\n" . $body . "\r\n.";
        [$ok, $code, $resp] = smtp_cmd($socket, $emailData, [250]);
        if (!$ok) throw new \Exception("Message delivery rejected: [{$code}] {$resp}");
        $sentMail = true;
    }

    smtp_cmd($socket, "QUIT", [221, 250]);
    fclose($socket);

    $latencyMs = round((microtime(true) - $startTime) * 1000);

    // Update DB status if ID exists
    if ($id !== null) {
        $pdo->prepare('UPDATE user_smtp_credentials SET status = "active", last_error = NULL, last_used_at = NOW(), fail_count = 0 WHERE id = ? AND user_id = ?')
            ->execute([$id, $userId]);
    }

    $msg = $sentMail
        ? "✓ SMTP Authenticated and test email successfully sent to {$testRecipient} in {$latencyMs}ms!"
        : "✓ SMTP Handshake & Authentication succeeded in {$latencyMs}ms!";

    json_response([
        'ok' => true,
        'latency_ms' => $latencyMs,
        'status' => 'active',
        'message' => $msg
    ]);
} catch (\Throwable $e) {
    $latencyMs = round((microtime(true) - $startTime) * 1000);
    $errorMsg = $e->getMessage();

    if ($id !== null) {
        $status = str_contains(strtolower($errorMsg), 'auth') ? 'auth_failed' : 'connection_failed';
        $pdo->prepare('UPDATE user_smtp_credentials SET status = ?, last_error = ?, fail_count = fail_count + 1 WHERE id = ? AND user_id = ?')
            ->execute([$status, substr($errorMsg, 0, 500), $id, $userId]);
    }

    json_response([
        'ok' => false,
        'latency_ms' => $latencyMs,
        'status' => 'error',
        'error' => $errorMsg
    ], 422);
}
