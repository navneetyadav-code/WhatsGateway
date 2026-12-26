<?php

declare(strict_types=1);

require_once __DIR__ . '/RequestContext.php';

function app_config(?string $key = null): mixed
{
    global $config;

    if ($key === null) {
        return $config;
    }

    $value = $config;
    foreach (explode('.', $key) as $segment) {
        if (!is_array($value) || !array_key_exists($segment, $value)) {
            return null;
        }
        $value = $value[$segment];
    }

    return $value;
}

function base_url(string $path = ''): string
{
    // Automatically convert legacy 'index.php?page=foo' into professional '/foo'
    if (preg_match('#^index\.php\?page=([a-zA-Z0-9_-]+)(?:&(.*))?$#', $path, $matches)) {
        $cleanPath = $matches[1];
        if (!empty($matches[2])) {
            $cleanPath .= '?' . $matches[2];
        }
        $path = $cleanPath;
    }

    $base = rtrim((string) app_config('app.base_path'), '/');
    $clean = ltrim($path, '/');
    return $clean === '' ? ($base !== '' ? $base : '/') : ($base !== '' ? $base . '/' . $clean : '/' . $clean);
}

function public_url(string $path = ''): string
{
    // Automatically convert legacy 'index.php?page=foo' into professional '/foo'
    if (preg_match('#^index\.php\?page=([a-zA-Z0-9_-]+)(?:&(.*))?$#', $path, $matches)) {
        $cleanPath = $matches[1];
        if (!empty($matches[2])) {
            $cleanPath .= '?' . $matches[2];
        }
        $path = $cleanPath;
    }

    $baseUrl = rtrim((string) app_config('app.public_url'), '/');
    if ($baseUrl === '' || !preg_match('#^https?://#i', $baseUrl)) {
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
            || (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443);
        $scheme = $isHttps ? 'https' : 'http';
        $host = $_SERVER['HTTP_X_FORWARDED_HOST'] ?? $_SERVER['HTTP_HOST'] ?? 'localhost';
        $prefix = $baseUrl !== '' ? '/' . ltrim($baseUrl, '/') : '';
        $baseUrl = $scheme . '://' . $host . $prefix;
    }
    return $path !== '' ? $baseUrl . '/' . ltrim($path, '/') : $baseUrl;
}


function redirect_to(string $path): never
{
    header('Location: ' . base_url($path));
    exit;
}

function default_country_dial_code(): string {
    $default = strtolower((string) config_env('DEFAULT_COUNTRY_CODE', '1'));
    $isoMap = [
        'in' => '91', 'us' => '1', 'ca' => '1', 'gb' => '44', 'uk' => '44',
        'au' => '61', 'ae' => '971', 'pk' => '92', 'bd' => '880', 'ng' => '234',
        'br' => '55', 'id' => '62', 'ph' => '63', 'my' => '60', 'sg' => '65',
        'sa' => '966', 'de' => '49', 'fr' => '33', 'es' => '34', 'it' => '39',
        'ru' => '7', 'za' => '27', 'ke' => '254', 'eg' => '20'
    ];
    $countryDial = $isoMap[$default] ?? preg_replace('/\D/', '', $default);
    return $countryDial !== '' ? $countryDial : '1';
}

function normalize_phone(string $phone): string {
    $phone = trim($phone);
    if ($phone === '') {
        return '';
    }
    if (str_ends_with($phone, '@g.us') || str_ends_with($phone, '@lid') || str_ends_with($phone, '@s.whatsapp.net')) {
        return preg_match('/^\d{5,30}(?:-\d{5,20})?@g\.us$|^\d{5,30}@(?:lid|s\.whatsapp\.net)$/', $phone) === 1
            ? $phone
            : '';
    }

    $countryDial = default_country_dial_code();

    $digits = preg_replace('/\D/', '', $phone);
    if (str_starts_with($phone, '+')) {
        return '+' . $digits;
    }
    if (str_starts_with($digits, '00')) {
        return '+' . substr($digits, 2);
    }
    if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
        return '+' . $countryDial . substr($digits, 1);
    }
    if (strlen($digits) === 10) {
        return '+' . $countryDial . $digits;
    }
    return '+' . $digits;
}

function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/**
 * Installed Baileys engine version label, e.g. "Baileys v7.3.0".
 * Read from the worker's installed package, falling back to the lockfile
 * and then package.json; never hardcode a version in the UI.
 */
function baileys_version_label(): string
{
    static $label = null;
    if ($label !== null) {
        return $label;
    }

    $workerDir = dirname(__DIR__, 2) . '/worker';
    $version = null;

    $installed = $workerDir . '/node_modules/@whiskeysockets/baileys/package.json';
    if (is_readable($installed)) {
        $data = json_decode((string) file_get_contents($installed), true);
        $version = is_array($data) ? ($data['version'] ?? null) : null;
    }

    if (!is_string($version) || $version === '') {
        $lock = $workerDir . '/package-lock.json';
        if (is_readable($lock)) {
            $data = json_decode((string) file_get_contents($lock), true);
            $version = is_array($data)
                ? ($data['packages']['node_modules/@whiskeysockets/baileys']['version'] ?? null)
                : null;
        }
    }

    if (!is_string($version) || $version === '') {
        $manifest = $workerDir . '/package.json';
        if (is_readable($manifest)) {
            $data = json_decode((string) file_get_contents($manifest), true);
            $range = is_array($data) ? ($data['dependencies']['@whiskeysockets/baileys'] ?? null) : null;
            $version = is_string($range) ? ltrim($range, '^~>=< ') : null;
        }
    }

    $label = is_string($version) && preg_match('/^\d+\.\d+\.\d+/', $version) === 1
        ? 'Baileys v' . $version
        : 'Baileys';

    return $label;
}

function rotate_csrf_token(): string
{
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf_token'];
}

function verify_csrf(): void
{
    $token = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($token) || !hash_equals(csrf_token(), $token)) {
        if (function_exists('is_json_request') && is_json_request()) {
            json_response([
                'ok' => false,
                'error' => 'Session security token expired. Please refresh the page and try again.',
            ], 419);
        }
        http_response_code(419);
        exit('Invalid security token.');
    }
}

function verify_api_csrf(): void
{
    $token = $_POST['csrf_token']
        ?? $_SERVER['HTTP_X_CSRF_TOKEN']
        ?? '';

    if ($token === '') {
        $raw = file_get_contents('php://input');
        if (!empty($raw)) {
            $json = json_decode($raw, true);
            if (is_array($json) && !empty($json['csrf_token'])) {
                $token = (string) $json['csrf_token'];
            }
        }
    }

    if (is_string($token) && $token !== '' && !empty($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token)) {
        return;
    }

    http_response_code(403);
    json_response([
        'ok' => false,
        'error' => 'CSRF validation failed. Missing valid CSRF token.'
    ], 403);
    exit;
}

function is_ajax_request(): bool
{
    if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower((string) $_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
        return true;
    }
    $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
    return str_contains($accept, 'application/json');
}

function flash(string $type, string $message): void
{
    if (is_ajax_request()) {
        return;
    }
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function respond_action(bool $ok, string $message, string $redirectUrl, array $extra = [], int $status = 200): never
{
    if (is_ajax_request()) {
        $payload = array_merge(['ok' => $ok], $ok ? ['message' => $message] : ['error' => $message], $extra);
        json_response($payload, $status);
    }
    if ($message !== '') {
        flash($ok ? 'success' : 'error', $message);
    }
    redirect_to($redirectUrl);
}

function flashes(): array
{
    $messages = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $messages;
}

function is_https_request(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
        || (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443);
}

/**
 * Security headers as a list, separated from sending so tests can assert
 * them without a web SAPI. CSP is Report-Only for now: the dashboard still
 * uses the Tailwind Play CDN + inline scripts, so violations are collected
 * (browser console) before any enforcing policy. Inventory: Tailwind CDN,
 * jsdelivr (intl-tel-input), Google Fonts, data:/blob: images (QR/avatars),
 * https: images (link previews), wss: (chat), Google OAuth form posts.
 */
function security_headers_list(bool $isApi = false, bool $isHttps = false): array
{
    $headers = [
        'X-Content-Type-Options: nosniff',
        'X-Frame-Options: ' . ($isApi ? 'DENY' : 'SAMEORIGIN'),
        'Referrer-Policy: strict-origin-when-cross-origin',
        'Permissions-Policy: camera=(), microphone=(), geolocation=()',
    ];

    if ($isHttps) {
        // No preload: that is a one-way commitment for every subdomain.
        $headers[] = 'Strict-Transport-Security: max-age=31536000; includeSubDomains';
    }

    if (!$isApi) {
        $headers[] = "Content-Security-Policy-Report-Only: default-src 'self'; "
            . "script-src 'self' 'unsafe-inline' 'unsafe-eval' https://cdn.tailwindcss.com https://cdn.jsdelivr.net; "
            . "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://cdn.jsdelivr.net; "
            . "font-src 'self' data: https://fonts.gstatic.com https://cdn.jsdelivr.net; "
            . "img-src 'self' data: blob: https:; "
            . "connect-src 'self' https: wss:; "
            . "frame-ancestors 'self'; base-uri 'self'; object-src 'none'; "
            . "form-action 'self' https://accounts.google.com";
    }

    return $headers;
}

function send_http_security_headers(bool $isApi = false): void
{
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }

    foreach (security_headers_list($isApi, is_https_request()) as $header) {
        header($header);
    }
}

function json_response(array $payload, int $status = 200): never
{
    http_response_code($status);
    if (!headers_sent()) {
        header('Content-Type: application/json');
    }
    request_id_send_header();
    send_http_security_headers(true);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

function request_json(): array
{
    $body = file_get_contents('php://input') ?: '';
    $data = json_decode($body, true);
    return is_array($data) ? $data : $_POST;
}

function is_local_request(): bool
{
    $remoteAddr = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $isDirectLoopback = in_array($remoteAddr, ['127.0.0.1', '::1'], true);

    // If forwarded via reverse proxy, verify the originating client was also genuinely local
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $forwardedIps = explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR']);
        $clientIp = trim($forwardedIps[0]);
        if (!in_array($clientIp, ['127.0.0.1', '::1'], true) && !str_starts_with($clientIp, '192.168.') && !str_starts_with($clientIp, '10.')) {
            return false;
        }
    }

    if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
        $cfIp = trim((string) $_SERVER['HTTP_CF_CONNECTING_IP']);
        if (!in_array($cfIp, ['127.0.0.1', '::1'], true) && !str_starts_with($cfIp, '192.168.') && !str_starts_with($cfIp, '10.')) {
            return false;
        }
    }

    return $isDirectLoopback || str_starts_with($remoteAddr, '192.168.') || str_starts_with($remoteAddr, '10.');
}

function is_private_ip(string $ip): bool
{
    $ip = trim($ip, '[]');

    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
        return true;
    }

    // Handle IPv4-mapped IPv6 (e.g. ::ffff:127.0.0.1)
    if (str_starts_with(strtolower($ip), '::ffff:')) {
        $v4 = substr($ip, 7);
        if (filter_var($v4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return is_private_ip($v4);
        }
    }

    if (in_array($ip, ['127.0.0.1', '::1', '0.0.0.0', '::'], true)) {
        return true;
    }

    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $parts = array_map('intval', explode('.', $ip));
        if (count($parts) !== 4) {
            return true;
        }

        // 0.0.0.0/8 (Broadcast/source)
        if ($parts[0] === 0) return true;
        // 10.0.0.0/8 (Private)
        if ($parts[0] === 10) return true;
        // 100.64.0.0/10 (Carrier-grade NAT / Shared)
        if ($parts[0] === 100 && $parts[1] >= 64 && $parts[1] <= 127) return true;
        // 127.0.0.0/8 (Loopback)
        if ($parts[0] === 127) return true;
        // 169.254.0.0/16 (Link-local / Cloud metadata)
        if ($parts[0] === 169 && $parts[1] === 254) return true;
        // 172.16.0.0/12 (Private)
        if ($parts[0] === 172 && $parts[1] >= 16 && $parts[1] <= 31) return true;
        // 192.168.0.0/16 (Private)
        if ($parts[0] === 192 && $parts[1] === 168) return true;
        // 192.0.0.0/24 (IETF Protocol Assignments)
        if ($parts[0] === 192 && $parts[1] === 0 && $parts[2] === 0) return true;
        // 198.18.0.0/15 (Benchmarking)
        if ($parts[0] === 198 && ($parts[1] === 18 || $parts[1] === 19)) return true;
        // 224.0.0.0/4 (Multicast) & 240.0.0.0/4 (Reserved)
        if ($parts[0] >= 224) return true;

        return false;
    }

    // Check IPv6 unique local (fc00::/7) and link-local (fe80::/10)
    $lower = strtolower($ip);
    if (str_starts_with($lower, 'fc') || str_starts_with($lower, 'fd')) {
        return true;
    }
    if (str_starts_with($lower, 'fe8') || str_starts_with($lower, 'fe9') || str_starts_with($lower, 'fea') || str_starts_with($lower, 'feb')) {
        return true;
    }

    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
}

function validate_webhook_url(?string $url): ?string
{
    $url = trim((string) $url);
    if ($url === '') {
        return null;
    }

    assert_safe_outbound_url($url, true);
    return $url;
}

/**
 * Asserts that an outbound URL is safe to contact (SEC-01):
 * - Scheme must be HTTP or HTTPS (or strictly HTTPS if $requireHttps is true)
 * - Prohibits userinfo credentials (user:pass@host)
 * - Prohibits loopback, local domains, cloud metadata services (169.254.169.254, 100.100.100.200, metadata.google.internal)
 * - Resolves hostname via DNS (A and AAAA records) and validates every resolved IP address with is_private_ip()
 *
 * @param string $url The outbound URL to test
 * @param bool $requireHttps If true, only HTTPS is accepted
 * @param bool $allowLoopback If true, bypasses private IP check (useful for automated testing)
 * @return array Parsed URL metadata and validated IP addresses
 * @throws InvalidArgumentException When the URL violates security constraints
 */
function assert_safe_outbound_url(string $url, bool $requireHttps = false, bool $allowLoopback = false): array
{
    $url = trim($url);
    if ($url === '') {
        throw new InvalidArgumentException('Outbound URL cannot be empty.');
    }

    if (!filter_var($url, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $url)) {
        throw new InvalidArgumentException('Invalid outbound URL provided. Only HTTP and HTTPS schemes are supported.');
    }

    $parts = parse_url($url);
    if ($parts === false || !isset($parts['host'])) {
        throw new InvalidArgumentException('Malformed outbound URL.');
    }

    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    if (!in_array($scheme, ['http', 'https'], true)) {
        throw new InvalidArgumentException('Outbound URL must use HTTP or HTTPS.');
    }

    if ($requireHttps && $scheme !== 'https') {
        throw new InvalidArgumentException('Outbound URL must use HTTPS.');
    }

    if (isset($parts['user']) || isset($parts['pass'])) {
        throw new InvalidArgumentException('Outbound URL must not contain embedded user credentials.');
    }

    $host = strtolower((string) $parts['host']);
    $cleanHost = trim($host, '[]');
    if ($cleanHost === '') {
        throw new InvalidArgumentException('Outbound URL host cannot be empty.');
    }

    $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
    if ($port <= 0 || $port > 65535) {
        throw new InvalidArgumentException('Invalid port specified in outbound URL.');
    }

    if (!$allowLoopback) {
        if (in_array($cleanHost, ['localhost', '127.0.0.1', '::1', '0.0.0.0', '::'], true)
            || str_ends_with($cleanHost, '.local')
            || str_ends_with($cleanHost, '.localhost')
            || str_ends_with($cleanHost, '.internal')
        ) {
            throw new InvalidArgumentException('Outbound URL cannot point to localhost or local domains.');
        }

        if (str_starts_with($cleanHost, '169.254.')
            || $cleanHost === 'metadata.google.internal'
            || $cleanHost === '100.100.100.200'
        ) {
            throw new InvalidArgumentException('Outbound URL cannot point to cloud metadata endpoints.');
        }
    }

    $addresses = [];
    if (filter_var($cleanHost, FILTER_VALIDATE_IP)) {
        $addresses[] = $cleanHost;
    } else {
        $records = dns_get_record($cleanHost, DNS_A | DNS_AAAA) ?: [];
        foreach ($records as $r) {
            $addr = $r['ip'] ?? $r['ipv6'] ?? null;
            if ($addr) {
                $addresses[] = $addr;
            }
        }

        if (empty($addresses)) {
            $v4List = gethostbynamel($cleanHost);
            if (is_array($v4List)) {
                $addresses = array_merge($addresses, $v4List);
            }
        }
    }

    if (empty($addresses)) {
        throw new InvalidArgumentException('Could not resolve hostname for outbound URL.');
    }

    if (!$allowLoopback) {
        foreach ($addresses as $ip) {
            if (is_private_ip($ip)) {
                throw new InvalidArgumentException('Outbound URL cannot resolve to a private or reserved network IP address.');
            }
        }
    }

    return [
        'url' => $url,
        'scheme' => $scheme,
        'host' => $host,
        'clean_host' => $cleanHost,
        'port' => $port,
        'resolved_ips' => $addresses,
        'primary_ip' => $addresses[0],
    ];
}

/**
 * Validates an outbound SMTP host and port against private/loopback/metadata networks
 * and returns resolved IP pinning metadata (Batch 2B).
 *
 * @return array{clean_host: string, port: int, resolved_ips: array<int, string>, primary_ip: string}
 * @throws InvalidArgumentException
 */
function assert_safe_smtp_target(string $host, int $port): array
{
    if (preg_match('/[\r\n\0]/', $host)) {
        throw new InvalidArgumentException('Invalid control characters in SMTP hostname.');
    }

    $cleanHost = strtolower(trim($host));
    $cleanHost = trim($cleanHost, '[]');

    if ($cleanHost === '' || preg_match('/[\s\r\n\0\/@]/', $cleanHost)) {
        throw new InvalidArgumentException('Invalid SMTP hostname.');
    }

    if ($port < 1 || $port > 65535) {
        throw new InvalidArgumentException('SMTP port must be between 1 and 65535.');
    }

    $blockedHosts = ['localhost', 'localhost.localdomain', 'ip6-localhost', 'ip6-loopback', '0.0.0.0', '::', '::1', '127.0.0.1'];
    if (in_array($cleanHost, $blockedHosts, true)
        || str_ends_with($cleanHost, '.localhost')
        || str_ends_with($cleanHost, '.local')
        || str_ends_with($cleanHost, '.internal')
        || str_ends_with($cleanHost, '.arpa')) {
        throw new InvalidArgumentException('SMTP host cannot point to localhost or internal network domains.');
    }

    $addresses = [];
    if (filter_var($cleanHost, FILTER_VALIDATE_IP)) {
        $addresses[] = $cleanHost;
    } else {
        $records = dns_get_record($cleanHost, DNS_A | DNS_AAAA) ?: [];
        foreach ($records as $r) {
            $addr = $r['ip'] ?? $r['ipv6'] ?? null;
            if ($addr) {
                $addresses[] = $addr;
            }
        }
        if (empty($addresses)) {
            $v4List = gethostbynamel($cleanHost);
            if (is_array($v4List)) {
                $addresses = array_merge($addresses, $v4List);
            }
        }
    }

    if (empty($addresses)) {
        throw new InvalidArgumentException('Could not resolve SMTP hostname.');
    }

    foreach ($addresses as $ip) {
        if (is_private_ip($ip)) {
            throw new InvalidArgumentException('SMTP host cannot resolve to a private or reserved network IP address.');
        }
    }

    return [
        'clean_host' => $cleanHost,
        'port' => $port,
        'resolved_ips' => $addresses,
        'primary_ip' => $addresses[0],
    ];
}

/**
 * Validates and formats an outbound HTTP header line while blocking CRLF header injection
 * and restricted hop-by-hop headers.
 *
 * @throws InvalidArgumentException
 */
function sanitize_outbound_header(string $name, string $value, bool $blockHopByHop = true): string
{
    if (preg_match('/[\r\n\0]/', $name) || preg_match('/[\r\n\0]/', $value)) {
        throw new InvalidArgumentException('Invalid control characters detected in HTTP header.');
    }

    $cleanName = trim($name);
    if ($cleanName === '' || !preg_match('/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/', $cleanName)) {
        throw new InvalidArgumentException('Invalid HTTP header name.');
    }

    if ($blockHopByHop && in_array(strtolower($cleanName), ['host', 'content-length', 'transfer-encoding', 'connection'], true)) {
        throw new InvalidArgumentException("Header '{$cleanName}' cannot be overridden.");
    }

    return $cleanName . ': ' . trim($value);
}

/**
 * Resolves a relative or absolute redirect URL against a base URL (SEC-01).
 */
function resolve_relative_url(string $base, string $rel): string
{
    $rel = trim($rel);
    if ($rel === '') {
        return $base;
    }

    if (parse_url($rel, PHP_URL_SCHEME) !== null) {
        return $rel;
    }

    $baseParts = parse_url($base);
    if (!isset($baseParts['scheme']) || !isset($baseParts['host'])) {
        return $rel;
    }

    $scheme = strtolower((string) $baseParts['scheme']);
    $host = (string) $baseParts['host'];
    $port = isset($baseParts['port']) ? ':' . $baseParts['port'] : '';

    if (str_starts_with($rel, '//')) {
        return "{$scheme}:{$rel}";
    }

    if (str_starts_with($rel, '/')) {
        return "{$scheme}://{$host}{$port}{$rel}";
    }

    $basePath = (string) ($baseParts['path'] ?? '/');
    $dir = preg_replace('#/[^/]*$#', '', $basePath);
    $dir = $dir === '' ? '' : $dir;

    return "{$scheme}://{$host}{$port}{$dir}/{$rel}";
}

/**
 * Executes a hardened outbound HTTP/HTTPS cURL request with multi-layer SSRF defenses (SEC-01):
 * 1. Pre-flight URL & IP validation against private/loopback/cloud-metadata networks
 * 2. DNS rebinding prevention via CURLOPT_RESOLVE IP pinning & post-connection primary IP validation
 * 3. Manual redirect following (CURLOPT_FOLLOWLOCATION is disabled) with re-validation of each hop
 * 4. Response size bounds and execution timeouts to prevent resource exhaustion
 *
 * @param string $url The destination URL
 * @param array $options Request options (method, headers, body, timeout, connect_timeout, max_bytes, allow_loopback, require_https, curl_options)
 * @param int $maxRedirects Maximum number of redirect hops to follow (default 3)
 * @return array ['ok' => bool, 'status' => int, 'body' => string, 'headers' => array, 'final_url' => string, 'primary_ip' => string, 'error' => string]
 * @throws InvalidArgumentException|RuntimeException on SSRF or security constraint violations
 */
function safe_curl_request(string $url, array $options = [], int $maxRedirects = 3): array
{
    $currentUrl = $url;
    $redirectCount = 0;
    $visitedUrls = [];

    $method = strtoupper(trim((string) ($options['method'] ?? 'GET')));
    $timeout = max(1, min(60, (int) ($options['timeout'] ?? 12)));
    $connectTimeout = max(1, min(30, (int) ($options['connect_timeout'] ?? 5)));
    $maxBytes = max(1024, (int) ($options['max_bytes'] ?? 5242880)); // Default 5MB
    $allowLoopback = (bool) ($options['allow_loopback'] ?? false);
    $requireHttps = (bool) ($options['require_https'] ?? false);
    $body = $options['body'] ?? null;

    // Normalize headers
    $rawHeaders = $options['headers'] ?? [];
    $headersList = [];
    $hasContentType = false;
    if (is_array($rawHeaders)) {
        foreach ($rawHeaders as $k => $v) {
            if (is_int($k)) {
                $headersList[] = (string) $v;
                if (stripos((string) $v, 'Content-Type:') === 0) {
                    $hasContentType = true;
                }
            } else {
                $headersList[] = "{$k}: {$v}";
                if (strcasecmp((string) $k, 'Content-Type') === 0) {
                    $hasContentType = true;
                }
            }
        }
    }

    $postPayload = null;
    if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        if (is_array($body)) {
            if (!$hasContentType) {
                $headersList[] = 'Content-Type: application/json';
                $hasContentType = true;
            }
            $postPayload = json_encode($body);
        } elseif ($body !== null) {
            $postPayload = (string) $body;
        }
    }

    $finalHttpCode = 0;
    $finalPrimaryIp = '';
    $finalError = '';
    $finalBody = '';
    $finalHeaders = [];

    while (true) {
        $meta = assert_safe_outbound_url($currentUrl, $requireHttps, $allowLoopback);
        $visitedUrls[] = $currentUrl;

        $ch = curl_init($currentUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false); // Mandatory: manual redirect handling
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $connectTimeout);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_HEADER, true);

        // Anti-DNS-rebinding IP pinning with CURLOPT_RESOLVE
        $pinnedIp = $meta['primary_ip'] ?? null;
        $cleanHost = $meta['clean_host'] ?? '';
        $port = $meta['port'] ?? ($meta['scheme'] === 'https' ? 443 : 80);
        if ($pinnedIp && $cleanHost && !filter_var($cleanHost, FILTER_VALIDATE_IP)) {
            curl_setopt($ch, CURLOPT_RESOLVE, ["{$cleanHost}:{$port}:{$pinnedIp}"]);
        }

        // Apply headers
        if (!empty($headersList)) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headersList);
        }

        // Method and payload
        if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
            if ($postPayload !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $postPayload);
            }
        } else {
            curl_setopt($ch, CURLOPT_HTTPGET, true);
        }

        // Memory exhaustion guard: bound response size via progress function
        curl_setopt($ch, CURLOPT_NOPROGRESS, false);
        curl_setopt($ch, CURLOPT_PROGRESSFUNCTION, static function ($resource, $dlSize, $downloaded) use ($maxBytes): int {
            if ($downloaded > $maxBytes || $dlSize > $maxBytes) {
                return 1; // Abort download immediately
            }
            return 0;
        });

        // Custom cURL options if provided
        if (!empty($options['curl_options']) && is_array($options['curl_options'])) {
            foreach ($options['curl_options'] as $optKey => $optVal) {
                if ($optKey !== CURLOPT_FOLLOWLOCATION) {
                    curl_setopt($ch, $optKey, $optVal);
                }
            }
        }

        $rawResponse = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $primaryIp = (string) curl_getinfo($ch, CURLINFO_PRIMARY_IP);
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $curlError = curl_error($ch);

        // Post-connection validation of connected IP to defeat TOCTOU / DNS rebinding
        if (!$allowLoopback && $primaryIp !== '' && is_private_ip($primaryIp)) {
            throw new RuntimeException('Outbound connection destination resolved to a private or restricted network IP address.');
        }

        $finalHttpCode = $httpCode;
        $finalPrimaryIp = $primaryIp;
        $finalError = $curlError;

        if ($rawResponse === false) {
            $finalBody = '';
            break;
        }

        $headerContent = substr($rawResponse, 0, $headerSize);
        $bodyContent = substr($rawResponse, $headerSize);

        // Check for HTTP redirects
        if (in_array($httpCode, [301, 302, 303, 307, 308], true)) {
            if ($redirectCount >= $maxRedirects) {
                throw new RuntimeException("Maximum redirect limit ({$maxRedirects}) exceeded.");
            }

            $location = null;
            foreach (explode("
", $headerContent) as $line) {
                if (stripos($line, 'Location:') === 0) {
                    $location = trim(substr($line, 9));
                    break;
                }
            }

            if ($location === null || $location === '') {
                // Redirect without Location header - treat as final response
                $finalBody = $bodyContent;
                break;
            }

            $nextUrl = resolve_relative_url($currentUrl, $location);

            if (in_array($nextUrl, $visitedUrls, true)) {
                throw new RuntimeException('Circular redirect loop detected in outbound request.');
            }

            // In 301/302/303, transform POST to GET per HTTP specification
            if (in_array($httpCode, [301, 302, 303], true) && in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
                $method = 'GET';
                $postPayload = null;
            }

            $currentUrl = $nextUrl;
            $redirectCount++;
            continue;
        }

        $finalBody = $bodyContent;

        // Parse response headers into assoc array
        foreach (explode("
", $headerContent) as $hLine) {
            if (str_contains($hLine, ':')) {
                [$hk, $hv] = explode(':', $hLine, 2);
                $finalHeaders[trim($hk)] = trim($hv);
            }
        }
        break;
    }

    return [
        'ok' => ($finalHttpCode >= 200 && $finalHttpCode < 400),
        'status' => $finalHttpCode,
        'body' => $finalBody,
        'headers' => $finalHeaders,
        'final_url' => $currentUrl,
        'primary_ip' => $finalPrimaryIp,
        'error' => $finalError,
    ];
}

function seo_meta(?string $page): array {
    $baseUrl = rtrim((string) app_config('app.public_url'), '/');
    $defaults = [
        'title' => 'Free WhatsApp API Gateway & Dashboard | Self-Hosted Open Source',
        'description' => '100% Free WhatsApp API Gateway built with PHP, Node.js, MySQL & Baileys. Self-hosted REST API for sending messages, media, webhooks, and automation without Meta Cloud fees.',
        'keywords' => 'free whatsapp api, open source whatsapp api, whatsapp api php, baileys whatsapp api, self hosted whatsapp api, whatsapp gateway, whatsapp web automation, whatsapp webhook api, free whatsapp api github',
        'canonical' => $baseUrl . '/' . ($page === 'dashboard' ? '' : ltrim($page ?? '', '/')),
        'type' => 'website',
        'robots' => 'index, follow',
        'author' => (string) (app_config('app.author_name') ?: 'Open Source Contributor'),
    ];

    switch ($page) {
        case 'dashboard':
            $defaults['title'] = 'Dashboard | Free WhatsApp API Gateway';
            $defaults['description'] = 'Manage WhatsApp linked devices, view live queue depth, monitor delivery statistics, and generate secure REST API keys.';
            break;
        case 'login':
            $defaults['title'] = 'Login | WhatsGateway';
            $defaults['description'] = 'Sign in to your self-hosted WhatsApp API Dashboard to manage messages, webhooks, and API keys.';
            break;
        case 'register':
            $defaults['title'] = 'Create Free Account | WhatsGateway';
            $defaults['description'] = 'Get started with self-hosted WhatsApp Web automation, multi-tenant message queues, and REST API endpoints.';
            break;
        case 'docs':
            $defaults['title'] = 'REST API Documentation & Code Examples | Free WhatsApp API';
            $defaults['description'] = 'Complete REST API documentation for cURL, Python, Node.js, PHP, and Go. Send WhatsApp messages, manage delivery queues, and configure webhooks.';
            break;
        case 'message':
            $defaults['title'] = 'Send WhatsApp Message | WhatsGateway';
            break;
        case 'queue':
            $defaults['title'] = 'Live Message Queue & Delivery Logs | WhatsApp API';
            break;
        case 'credentials':
        case 'api-keys':
            $defaults['title'] = 'REST API Keys & Authentication | Free WhatsApp API';
            break;
        case 'connectors':
            $defaults['title'] = 'Connectors | WhatsGateway';
            $defaults['description'] = 'Connect Gmail and other apps to your WhatsGateway personal assistant.';
            break;
        case 'settings':
            $defaults['title'] = 'Settings & Security | WhatsGateway';
            break;
        case 'security':
            $defaults['title'] = 'Security & Authentication | WhatsGateway';
            $defaults['description'] = 'Manage account authentication, configure RFC 6238 two-factor authentication, and link login providers.';
            break;
    }

    // Dashboard sections get their own tab title instead of the marketing
    // one, and stay out of search indexes (they require sign-in).
    $dashboardTitles = [
        'device' => 'Connect WhatsApp',
        'contacts' => 'Contacts', 'groups' => 'WhatsApp Groups',
        'webhooks' => 'Webhooks',
        'audit' => 'API Requests', 'bot-activity' => 'Bot Activity',
        'chatbot' => 'AI Assistant', 'ai-agent' => 'AI Assistant',
        'personal-assistant' => 'Personal Assistant',
        'tools' => 'Custom Tools',
        'app-store' => 'Tools Store', 'presets' => 'Tools Store',
        'ai-credentials' => 'AI & Email',
        'ai-keys' => 'AI & Email', 'memory' => 'Memory & Training',
        'training' => 'Memory & Training',
        'onboarding' => 'Setup',
        'crm' => 'CRM Inbox',
        'crm-team' => 'CRM Team',
        'crm-deals' => 'CRM Deals',
        'crm-tasks' => 'CRM Tasks',
        'crm-campaigns' => 'CRM Campaigns',
        'crm-reports' => 'CRM Reports',
    ];
    if (isset($dashboardTitles[$page])) {
        $defaults['title'] = $dashboardTitles[$page] . ' | WhatsGateway';
    }
    $publicPages = [null, '', 'home', 'docs', 'login', 'register', 'terms', 'privacy', 'forgot-password'];
    if (!in_array($page, $publicPages, true)) {
        $defaults['robots'] = 'noindex, nofollow';
    }

    return $defaults;
}

function send_json_api_email(string $url, array $headers, array $payload, string $providerLabel): bool
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);

    if ($error || $httpCode < 200 || $httpCode >= 300) {
        log_json('error', 'email_provider_failed', ['provider' => $providerLabel, 'http_status' => $httpCode]);
        return false;
    }

    return true;
}

function send_brevo_api_email(string $apiKey, string $from, string $fromName, string $to, string $subject, string $body): bool
{
    return send_json_api_email(
        'https://api.brevo.com/v3/smtp/email',
        [
            'api-key: ' . $apiKey,
            'Content-Type: application/json',
            'Accept: application/json',
        ],
        [
            'sender' => ['name' => $fromName, 'email' => $from],
            'to' => [['email' => $to]],
            'subject' => $subject,
            'textContent' => $body,
        ],
        'Brevo API'
    );
}

function send_resend_api_email(string $apiKey, string $from, string $to, string $subject, string $body): bool
{
    return send_json_api_email(
        'https://api.resend.com/emails',
        [
            'Authorization: Bearer ' . $apiKey,
            'Content-Type: application/json',
        ],
        [
            'from' => $from,
            'to' => [$to],
            'subject' => $subject,
            'text' => $body,
        ],
        'Resend API'
    );
}

function send_smtp_email(string $to, string $subject, string $body): bool {
    // Sanitize parameters against SMTP command and header injection (CWE-93 / CWE-88)
    $to = str_replace(["\r", "\n"], '', trim($to));
    $subject = str_replace(["\r", "\n"], '', trim($subject));

    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        log_json('error', 'smtp_invalid_recipient');
        return false;
    }

    $resendKey = trim((string) (app_config('smtp.resend_api_key') ?: getenv('RESEND_API_KEY') ?: ''));
    $brevoKey = trim((string) (app_config('smtp.brevo_api_key') ?: getenv('BREVO_API_KEY') ?: ''));
    $user = trim((string) app_config('smtp.user'));
    $from = str_replace(["\r", "\n"], '', trim((string) (app_config('smtp.from') ?: '')));
    if ($from === '' || str_ends_with($from, '@localhost')) {
        $from = ($user !== '' && filter_var($user, FILTER_VALIDATE_EMAIL)) ? $user : ((string) (app_config('app.support_email') ?: 'noreply@localhost'));
    }
    $from = str_replace(["\r", "\n"], '', $from);
    $fromName = str_replace(["\r", "\n"], '', trim((string) (app_config('smtp.from_name') ?: 'WhatsGateway')));

    if ($resendKey !== '') {
        $resendFrom = (str_contains($from, '@resend.dev') || !str_ends_with($from, '@gmail.com')) ? "{$fromName} <{$from}>" : "WhatsGateway <onboarding@resend.dev>";
        return send_resend_api_email($resendKey, $resendFrom, $to, $subject, $body);
    }

    if ($brevoKey !== '') {
        return send_brevo_api_email($brevoKey, $from, $fromName, $to, $subject, $body);
    }

    $host = app_config('smtp.host');
    $port = (int) (app_config('smtp.port') ?: 587);
    $pass = str_replace([' ', '-', "\t", "\r", "\n"], '', trim((string) app_config('smtp.pass')));

    if (!$host) {
        log_json('error', 'smtp_host_not_configured');
        return false;
    }

    $socket = @fsockopen($host, $port, $errno, $errstr, 10);
    if (!$socket) {
        log_json('error', 'smtp_connection_failed', ['errno' => $errno]);
        return false;
    }
    
    stream_set_timeout($socket, 10);
    fread($socket, 1024); // read greeting

    fwrite($socket, "EHLO localhost\r\n");
    fread($socket, 1024);

    if ($port === 587) {
        fwrite($socket, "STARTTLS\r\n");
        $tls = fread($socket, 1024);
        if (!str_starts_with($tls, '220')) {
            log_json('error', 'smtp_starttls_failed');
            fclose($socket);
            return false;
        }
        if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            log_json('error', 'smtp_tls_handshake_failed');
            fclose($socket);
            return false;
        }
        fwrite($socket, "EHLO localhost\r\n");
        fread($socket, 1024);
    }

    if ($user && $pass) {
        fwrite($socket, "AUTH LOGIN\r\n");
        fread($socket, 1024);
        fwrite($socket, base64_encode($user) . "\r\n");
        fread($socket, 1024);
        fwrite($socket, base64_encode($pass) . "\r\n");
        $passResponse = fread($socket, 1024);
        if (!str_starts_with($passResponse, '235')) {
            log_json('error', 'smtp_auth_failed');
            fclose($socket);
            return false;
        }
    }

    fwrite($socket, "MAIL FROM: <$from>\r\n");
    fread($socket, 1024);
    fwrite($socket, "RCPT TO: <$to>\r\n");
    fread($socket, 1024);
    fwrite($socket, "DATA\r\n");
    fread($socket, 1024);

    // Sanitize body: normalize line endings and apply dot-stuffing to prevent premature stream termination
    $normalizedBody = str_replace("\r\n", "\n", $body);
    $normalizedBody = preg_replace('/^\./m', '..', $normalizedBody);
    $normalizedBody = str_replace("\n", "\r\n", $normalizedBody);

    $headers = "From: $fromName <$from>\r\n";
    $headers .= "To: $to\r\n";
    $headers .= "Subject: $subject\r\n";
    $headers .= "Content-Type: text/plain; charset=UTF-8\r\n";
    $headers .= "\r\n";

    fwrite($socket, $headers . $normalizedBody . "\r\n.\r\n");
    $dataResponse = fread($socket, 1024);
    fwrite($socket, "QUIT\r\n");
    fclose($socket);

    return str_starts_with($dataResponse, '250');
}

/**
 * Supported Media Extensions & MIME Map for WhatsApp Messaging
 */
function get_allowed_media_types(): array
{
    return [
        // Images
        'jpg'  => ['type' => 'image', 'mime' => 'image/jpeg'],
        'jpeg' => ['type' => 'image', 'mime' => 'image/jpeg'],
        'png'  => ['type' => 'image', 'mime' => 'image/png'],
        'gif'  => ['type' => 'image', 'mime' => 'image/gif'],
        'webp' => ['type' => 'image', 'mime' => 'image/webp'],

        // Documents
        'pdf'  => ['type' => 'document', 'mime' => 'application/pdf'],
        'doc'  => ['type' => 'document', 'mime' => 'application/msword'],
        'docx' => ['type' => 'document', 'mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        'xls'  => ['type' => 'document', 'mime' => 'application/vnd.ms-excel'],
        'xlsx' => ['type' => 'document', 'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        'ppt'  => ['type' => 'document', 'mime' => 'application/vnd.ms-powerpoint'],
        'pptx' => ['type' => 'document', 'mime' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation'],
        'txt'  => ['type' => 'document', 'mime' => 'text/plain'],
        'csv'  => ['type' => 'document', 'mime' => 'text/csv'],
        'rtf'  => ['type' => 'document', 'mime' => 'application/rtf'],
        'zip'  => ['type' => 'document', 'mime' => 'application/zip'],

        // Videos
        'mp4'  => ['type' => 'video', 'mime' => 'video/mp4'],
        'mov'  => ['type' => 'video', 'mime' => 'video/quicktime'],
        '3gp'  => ['type' => 'video', 'mime' => 'video/3gpp'],

        // Audio
        'mp3'  => ['type' => 'audio', 'mime' => 'audio/mpeg'],
        'ogg'  => ['type' => 'audio', 'mime' => 'audio/ogg'],
        'wav'  => ['type' => 'audio', 'mime' => 'audio/wav'],
        'm4a'  => ['type' => 'audio', 'mime' => 'audio/mp4'],
        'aac'  => ['type' => 'audio', 'mime' => 'audio/aac'],
    ];
}

/**
 * Real MIME types finfo may report for each allowed extension.
 * Content must match the extension — a filename can never launder a
 * payload (e.g. PHP code named photo.jpg is rejected, not stored).
 */
function media_mime_aliases(): array
{
    return [
        'jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'],
        'png' => ['image/png'], 'gif' => ['image/gif'], 'webp' => ['image/webp'],
        'pdf' => ['application/pdf'],
        'doc' => ['application/msword', 'application/x-ole-storage'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
        'xls' => ['application/vnd.ms-excel', 'application/x-ole-storage'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
        'ppt' => ['application/vnd.ms-powerpoint', 'application/x-ole-storage'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip'],
        'txt' => ['text/plain'],
        'csv' => ['text/csv', 'text/plain'],
        'rtf' => ['application/rtf', 'text/rtf'],
        'zip' => ['application/zip', 'application/x-zip-compressed'],
        'mp4' => ['video/mp4'], 'mov' => ['video/quicktime'], '3gp' => ['video/3gpp'],
        'mp3' => ['audio/mpeg'], 'ogg' => ['audio/ogg', 'application/ogg'],
        'wav' => ['audio/wav', 'audio/x-wav'],
        'm4a' => ['audio/mp4', 'audio/x-m4a'], 'aac' => ['audio/aac', 'audio/x-aac'],
    ];
}

/** Extension whose allowed content matches this real MIME, or null. */
function media_ext_for_mime(string $realMime, ?string $preferredExt = null): ?string
{
    $realMime = strtolower(trim(explode(';', $realMime)[0]));
    $aliases = media_mime_aliases();
    if ($preferredExt !== null && in_array($realMime, $aliases[$preferredExt] ?? [], true)) {
        return $preferredExt;
    }
    // Office files are zip containers: never guess docx/xlsx/pptx/zip
    // from application/zip alone — the preferred extension must match.
    if ($realMime === 'application/zip' || $realMime === 'application/x-ole-storage') {
        return null;
    }
    foreach ($aliases as $ext => $mimes) {
        if (in_array($realMime, $mimes, true)) {
            return $ext;
        }
    }
    return null;
}

/** Images additionally pass dimension/pixel limits (decompression bombs). */
function assert_media_image_safe(string $path, string $ext, int $maxBytes): void
{
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
        return;
    }
    $binary = file_get_contents($path);
    if ($binary === false) {
        throw new RuntimeException('File upload failed.');
    }
    ImageUpload::validateBytes($binary, $maxBytes);
}

/**
 * SSRF Protection: Validate remote media URL and resolve IP safely
 */
function assert_safe_media_url(string $url): string
{
    assert_safe_outbound_url($url, false);
    return trim($url);
}

/**
 * Securely download remote media with timeouts, size bounds, and magic-byte inspection
 */
function whatsapp_session_dir(int $userId): string
{
    $envDir = getenv('WA_SESSION_DIR');
    if (is_string($envDir) && $envDir !== '' && !str_contains($envDir, '\\')) {
        $baseDir = rtrim($envDir, '/\\');
    } elseif (PHP_OS_FAMILY === 'Windows') {
        $winParent = dirname(__DIR__, 4) . DIRECTORY_SEPARATOR . 'whatsapp-api-data' . DIRECTORY_SEPARATOR . 'sessions';
        $repoLocal = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'whatsapp-api-data' . DIRECTORY_SEPARATOR . 'sessions';
        $baseDir = is_dir($winParent) ? $winParent : (is_dir($repoLocal) ? $repoLocal : $winParent);
    } else {
        $baseDir = dirname(__DIR__, 2) . '/whatsapp-api-data/sessions';
    }

    return rtrim($baseDir, '/\\') . '/user_' . $userId;
}

/**
 * Returns the sanitized, hardened upload directory for media attachments.
 */
function get_media_upload_dir(): string
{
    $custom = app_config('app.upload_dir');
    $uploadDir = $custom ? (string) $custom : (dirname(__DIR__, 2) . '/public/uploads/');
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0755, true);
    }
    return rtrim($uploadDir, '/\\') . DIRECTORY_SEPARATOR;
}

function media_signing_secret(): ?string
{
    $workerToken = trim((string) (app_config('security.worker_token') ?: ''));
    if ($workerToken !== '' && $workerToken !== 'change-this-worker-token-before-production') {
        return $workerToken;
    }

    $appKey = trim((string) (getenv('APP_KEY') ?: ($_ENV['APP_KEY'] ?? '')));
    if ($appKey !== '') {
        return $appKey;
    }

    $sysSecret = trim((string) (getenv('SYSTEM_API_SECRET') ?: ($_ENV['SYSTEM_API_SECRET'] ?? '')));
    if ($sysSecret !== '') {
        return $sysSecret;
    }

    return null;
}

/**
 * Generates a tamper-proof HMAC signature for short-lived private media access
 */
function generate_media_signature(string $filename, int $userId, int $expires): string
{
    $secret = media_signing_secret();
    if ($secret === null) {
        throw new \RuntimeException('Media signing requires a configured WORKER_TOKEN (or APP_KEY).');
    }
    return hash_hmac('sha256', "media:{$filename}:{$userId}:{$expires}", $secret);
}

/**
 * Verifies a time-limited HMAC media access signature
 */
function verify_media_signature(string $filename, int $userId, int $expires, string $signature): bool
{
    if (time() > $expires) {
        return false;
    }
    $secret = media_signing_secret();
    if ($secret === null) {
        return false;
    }
    $expected = hash_hmac('sha256', "media:{$filename}:{$userId}:{$expires}", $secret);
    return hash_equals($expected, $signature);
}

/**
 * Generates an authenticated, signed URL for secure media preview or download
 */
function media_secure_url(string $filePath, int $userId, int $ttlSeconds = 7200): string
{
    $filename = basename($filePath);
    $expires = time() + $ttlSeconds;
    $sig = generate_media_signature($filename, $userId, $expires);
    return public_url('media.php?' . http_build_query([
        'file' => $filename,
        'u' => $userId,
        'expires' => $expires,
        'sig' => $sig,
    ]));
}

function download_remote_media(string $url, int $maxBytes = 20971520): array
{
    $safeUrl = assert_safe_media_url($url);

    $uploadDir = get_media_upload_dir();

    $tmpPath = $uploadDir . 'tmp_' . bin2hex(random_bytes(12)) . '.bin';
    $fp = fopen($tmpPath, 'w+b');
    if (!$fp) {
        throw new RuntimeException('Unable to create temporary file for media download.');
    }

    $currentUrl = $safeUrl;
    $maxRedirects = 3;
    $redirectCount = 0;
    $success = false;
    $httpCode = 0;
    $contentType = '';
    $curlError = '';

    while (true) {
        $ch = curl_init($currentUrl);
        curl_setopt_array($ch, [
            CURLOPT_FILE => $fp,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_CONNECTTIMEOUT => 7,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'WhatsApp-API-Hub-MediaDownloader/1.0',
            CURLOPT_NOPROGRESS => false,
            CURLOPT_PROGRESSFUNCTION => static function ($resource, $downloadSize, $downloaded) use ($maxBytes): int {
                if ($downloaded > $maxBytes || $downloadSize > $maxBytes) {
                    return 1; // Abort download immediately if exceeded max bytes
                }
                return 0;
            },
        ]);

        $success = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $primaryIp = (string) curl_getinfo($ch, CURLINFO_PRIMARY_IP);
        $redirectUrl = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        $contentType = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        $curlError = curl_error($ch);

        // SEC-04: Defense against DNS rebinding / TOCTOU
        if ($primaryIp !== '' && is_private_ip($primaryIp)) {
            fclose($fp);
            if (file_exists($tmpPath)) {
                unlink($tmpPath);
            }
            throw new RuntimeException('Media URL resolved to a private or reserved network IP address during connection.');
        }

        // SEC-04: Validate redirect target URLs to prevent blind SSRF hopping
        if (in_array($httpCode, [301, 302, 303, 307, 308], true)) {
            if ($redirectCount >= $maxRedirects || empty($redirectUrl)) {
                fclose($fp);
                if (file_exists($tmpPath)) {
                    unlink($tmpPath);
                }
                throw new RuntimeException('Media download exceeded maximum allowed redirects or gave invalid redirect.');
            }
            $currentUrl = assert_safe_media_url($redirectUrl);
            $redirectCount++;
            ftruncate($fp, 0);
            rewind($fp);
            continue;
        }

        break;
    }
    fclose($fp);

    if (!$success || $httpCode < 200 || $httpCode >= 300) {
        if (file_exists($tmpPath)) {
            unlink($tmpPath);
        }
        throw new RuntimeException('Failed to download media from URL: ' . ($curlError ?: "HTTP {$httpCode}"));
    }

    $fileSize = (int) (file_exists($tmpPath) ? filesize($tmpPath) : 0);
    if ($fileSize <= 0 || $fileSize > $maxBytes) {
        if (file_exists($tmpPath)) {
            unlink($tmpPath);
        }
        throw new RuntimeException('Media file size invalid or exceeds limit (' . round($maxBytes / 1048576) . 'MB max).');
    }

    // Inspect real MIME type via finfo
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $realMime = finfo_file($finfo, $tmpPath) ?: 'application/octet-stream';

    // Never trust the remote Content-Type header: only finfo magic bytes
    // decide the stored type (application/octet-stream is rejected).

    $urlPath = parse_url($safeUrl, PHP_URL_PATH) ?? '';
    $finalized = finalize_temp_media_file(
        $tmpPath,
        $uploadDir,
        $realMime,
        $urlPath,
        null,
        "Unsupported media type ({$realMime}). Allowed: JPG, PNG, WEBP, GIF, PDF, MP4, MP3, DOCX, etc."
    );
    $originalName = basename($urlPath ?: ('file.' . $finalized['ext']));

    return [
        'path' => $finalized['path'],
        'name' => $originalName,
        'type' => $finalized['type'],
        'mime' => $finalized['mime'],
        'size' => $fileSize,
        'is_temp' => true,
    ];
}

/**
 * Securely decode and store Base64 or Data URI media payloads
 */
function save_base64_media(string $base64Data, ?string $filename = null, ?string $declaredType = null, int $maxBytes = 20971520): array
{
    $base64Data = trim($base64Data);
    $detectedMime = null;

    if (preg_match('/^data:([^;]+);base64,(.+)$/s', $base64Data, $matches)) {
        $detectedMime = strtolower(trim($matches[1]));
        $base64Data = $matches[2];
    }

    $base64Data = preg_replace('/\s+/', '', $base64Data) ?? '';
    // Reject oversized payloads before decoding (memory-exhaustion guard).
    if (strlen($base64Data) > (int) ceil($maxBytes * 4 / 3) + 4) {
        throw new InvalidArgumentException('Base64 media payload exceeds maximum allowed size (' . round($maxBytes / 1048576) . 'MB max).');
    }
    $binary = base64_decode($base64Data, true);
    if ($binary === false || strlen($binary) === 0) {
        throw new InvalidArgumentException('Invalid Base64 encoded media payload.');
    }

    if (strlen($binary) > $maxBytes) {
        throw new InvalidArgumentException('Base64 media payload exceeds maximum allowed size (' . round($maxBytes / 1048576) . 'MB max).');
    }

    $uploadDir = get_media_upload_dir();

    $tmpPath = $uploadDir . 'tmp_' . bin2hex(random_bytes(12)) . '.bin';
    file_put_contents($tmpPath, $binary);

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    // Declared data-URI mime is attacker-controlled; magic bytes only.
    $realMime = finfo_file($finfo, $tmpPath) ?: 'application/octet-stream';

    $finalized = finalize_temp_media_file($tmpPath, $uploadDir, $realMime, $filename, $declaredType, null, $maxBytes);
    $originalName = $filename ? basename($filename) : ('file_' . time() . '.' . $finalized['ext']);

    return [
        'path' => $finalized['path'],
        'name' => $originalName,
        'type' => $finalized['type'],
        'mime' => $finalized['mime'],
        'size' => strlen($binary),
        'is_temp' => true,
    ];
}

/**
 * Securely store uploaded files from multipart/form-data with verification
 */
function save_uploaded_media(array $fileInfo, ?string $declaredType = null, int $maxBytes = 20971520): array
{
    if (!isset($fileInfo['error']) || $fileInfo['error'] !== UPLOAD_ERR_OK) {
        $uploadErrors = [
            UPLOAD_ERR_INI_SIZE => 'File exceeds upload_max_filesize in php.ini.',
            UPLOAD_ERR_FORM_SIZE => 'File exceeds form MAX_FILE_SIZE.',
            UPLOAD_ERR_PARTIAL => 'File upload was incomplete.',
            UPLOAD_ERR_NO_FILE => 'No file was uploaded.',
            UPLOAD_ERR_NO_TMP_DIR => 'Missing temporary folder on server.',
            UPLOAD_ERR_CANT_WRITE => 'Failed to write file to disk.',
            UPLOAD_ERR_EXTENSION => 'Upload blocked by PHP extension.'
        ];
        throw new RuntimeException($uploadErrors[$fileInfo['error']] ?? 'File upload failed.');
    }

    $tmpName = (string) ($fileInfo['tmp_name'] ?? '');
    // Genuine HTTP uploads only (CLI allowance is for the test suite).
    if ($tmpName === '' || !(is_uploaded_file($tmpName) || (PHP_SAPI === 'cli' && is_file($tmpName)))) {
        throw new RuntimeException('File upload failed.');
    }
    // Trust the actual bytes on disk, never the client-reported size.
    $actualSize = filesize($tmpName);
    if ($actualSize === false || $actualSize === 0 || $actualSize > $maxBytes) {
        throw new RuntimeException('File exceeds maximum allowed size (' . round($maxBytes / 1048576) . 'MB max).');
    }

    $originalName = basename((string) ($fileInfo['name'] ?? 'file'));
    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

    $allowedMap = get_allowed_media_types();
    if (!isset($allowedMap[$ext])) {
        throw new RuntimeException("Unsupported file extension (.{$ext}). Allowed: JPG, PNG, WEBP, GIF, PDF, MP4, MP3, DOCX, etc.");
    }

    // Verify real MIME via finfo magic bytes; client type is ignored.
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $realMime = finfo_file($finfo, $tmpName) ?: 'application/octet-stream';

    $disallowedMimes = ['application/x-php', 'application/x-httpd-php', 'text/x-php', 'application/x-sh', 'application/x-executable', 'text/html', 'image/svg+xml'];
    if (in_array(strtolower($realMime), $disallowedMimes, true)) {
        throw new RuntimeException('Executable file uploads are strictly forbidden.');
    }
    // Content must match the claimed extension (no disguised payloads).
    if (!in_array(strtolower($realMime), media_mime_aliases()[$ext] ?? [], true)) {
        throw new RuntimeException('File content does not match its extension. Upload rejected.');
    }
    assert_media_image_safe($tmpName, $ext, $maxBytes);

    $uploadDir = get_media_upload_dir();

    // Random storage name; the user filename never reaches the disk path.
    $finalFilename = 'media_' . bin2hex(random_bytes(16)) . '.' . $ext;
    $target = $uploadDir . $finalFilename;

    $stored = is_uploaded_file($tmpName)
        ? move_uploaded_file($tmpName, $target)
        : copy($tmpName, $target); // CLI tests only; web SAPI checked above

    if (!$stored) {
        throw new RuntimeException('Failed to store uploaded file on server.');
    }

    return [
        'path' => $target,
        'name' => $originalName,
        'type' => $allowedMap[$ext]['type'] ?? ($declaredType ?: 'document'),
        'mime' => $allowedMap[$ext]['mime'] ?? $realMime,
        'size' => $actualSize,
        'is_temp' => true,
    ];
}

/**
 * Helper to resolve MIME type, validate against allowed media types, and atomically move temp file.
 */
function finalize_temp_media_file(
    string $tmpPath,
    string $uploadDir,
    string $realMime,
    ?string $fallbackPathOrName = null,
    ?string $declaredType = null,
    ?string $errorMessageOverride = null,
    int $maxBytes = 20971520
): array {
    $allowedMap = get_allowed_media_types();
    // Content (finfo magic bytes) decides the type. The filename only
    // disambiguates container formats (docx/xlsx/pptx/zip, csv/txt);
    // it can never turn a payload into an allowed type.
    $preferredExt = $fallbackPathOrName
        ? strtolower(pathinfo($fallbackPathOrName, PATHINFO_EXTENSION))
        : null;
    if ($preferredExt !== null && !isset($allowedMap[$preferredExt])) {
        $preferredExt = null;
    }
    $matchedExt = media_ext_for_mime($realMime, $preferredExt);
    $mediaType = $matchedExt !== null ? $allowedMap[$matchedExt]['type'] : 'document';
    if ($matchedExt !== null) {
        try {
            assert_media_image_safe($tmpPath, $matchedExt, $maxBytes);
        } catch (RuntimeException $e) {
            if (file_exists($tmpPath)) {
                unlink($tmpPath);
            }
            throw $e;
        }
    }

    if (!$matchedExt) {
        if (file_exists($tmpPath)) {
            unlink($tmpPath);
        }
        $msg = $errorMessageOverride ?? "Unsupported media type ({$realMime}).";
        throw new InvalidArgumentException($msg);
    }

    $finalFilename = 'media_' . bin2hex(random_bytes(16)) . '.' . $matchedExt;
    $finalPath = $uploadDir . $finalFilename;
    if (!rename($tmpPath, $finalPath)) {
        if (file_exists($tmpPath)) {
            unlink($tmpPath);
        }
        throw new RuntimeException('Failed to finalize media storage.');
    }

    return [
        'path' => $finalPath,
        'ext' => $matchedExt,
        'type' => $mediaType,
        'mime' => $allowedMap[$matchedExt]['mime'] ?? $realMime,
    ];
}

function resolve_media_from_object(array $mediaObj, string $forcedType): ?array
{
    $link = trim((string) ($mediaObj['link'] ?? $mediaObj['url'] ?? ''));
    $base64 = trim((string) ($mediaObj['base64'] ?? $mediaObj['data'] ?? ''));
    $filename = trim((string) ($mediaObj['filename'] ?? $mediaObj['name'] ?? ''));

    if ($link !== '') {
        $attachment = download_remote_media($link);
        if ($filename !== '') {
            $attachment['name'] = $filename;
        }
        $attachment['type'] = $forcedType;
        return $attachment;
    }

    if ($base64 !== '') {
        return save_base64_media($base64, $filename, $forcedType);
    }

    return null;
}

/**
 * Universal media detector: parses multipart uploads, Meta Cloud API objects, and Hub flat JSON
 */
function parse_api_media_payload(array $data, array $files = []): ?array
{
    // 1. Multipart file upload in $_FILES
    $fileKeys = ['file', 'attachment', 'image', 'document', 'video', 'audio', 'media'];
    foreach ($fileKeys as $k) {
        if (!empty($files[$k]['name']) && isset($files[$k]['error']) && $files[$k]['error'] === UPLOAD_ERR_OK) {
            $declaredType = in_array($k, ['image', 'document', 'video', 'audio'], true) ? $k : null;
            return save_uploaded_media($files[$k], $declaredType);
        }
    }

    // 2. Meta WhatsApp Cloud API format (explicit type or root object)
    $metaType = strtolower((string) ($data['type'] ?? ''));
    if (in_array($metaType, ['image', 'document', 'video', 'audio'], true) && !empty($data[$metaType]) && is_array($data[$metaType])) {
        $resolved = resolve_media_from_object($data[$metaType], $metaType);
        if ($resolved !== null) {
            return $resolved;
        }
    }

    foreach (['image', 'document', 'video', 'audio'] as $t) {
        if (!empty($data[$t]) && is_array($data[$t])) {
            $resolved = resolve_media_from_object($data[$t], $t);
            if ($resolved !== null) {
                return $resolved;
            }
        }
    }

    // 3. Standard Hub flat JSON: media_url, url, media, file_url, attachment_url
    $url = trim((string) ($data['media_url'] ?? $data['url'] ?? $data['media'] ?? $data['file_url'] ?? $data['attachment_url'] ?? ''));
    if ($url !== '' && filter_var($url, FILTER_VALIDATE_URL)) {
        $attachment = download_remote_media($url);
        if (!empty($data['filename'])) {
            $attachment['name'] = trim((string) $data['filename']);
        }
        if (!empty($data['type']) && in_array(strtolower((string) $data['type']), ['image', 'document', 'video', 'audio'], true)) {
            $attachment['type'] = strtolower((string) $data['type']);
        }
        return $attachment;
    }

    // 4. Base64 in flat JSON
    $base64 = trim((string) ($data['base64'] ?? $data['file_base64'] ?? ''));
    if ($base64 !== '') {
        $fn = !empty($data['filename']) ? trim((string) $data['filename']) : null;
        $t = !empty($data['type']) ? strtolower(trim((string) $data['type'])) : null;
        return save_base64_media($base64, $fn, $t);
    }

    return null;
}

// ---- Per-user timezone: thin wrappers over the reusable Timezone class ----
function ensure_user_timezone_column(?PDO $pdo = null): void { Timezone::ensureColumns($pdo); }
function user_timezone(?array $user = null): string { return Timezone::userTimezone($user); }
function format_user_time($value, string $format = 'M j, Y H:i:s T', ?array $user = null): string { return Timezone::format($value, $format, $user); }

// Queue list presentation filter (dashboard queue page + its polling
// endpoint). Read-only: builds a WHERE fragment for listing messages,
// never touches queue processing. Status groups match the filter pills:
// Queued = queued+processing, Sent = sent+delivered+read.
function queue_list_filter(int $userId, string $status, string $search): array {
    $groups = [
        'queued' => ['queued', 'processing'],
        'sent'   => ['sent', 'delivered', 'read'],
        'failed' => ['failed'],
    ];
    $where = 'message_queue.user_id = ?';
    $params = [$userId];
    if (isset($groups[$status])) {
        $where .= ' AND message_queue.status IN (' . implode(',', array_fill(0, count($groups[$status]), '?')) . ')';
        $params = array_merge($params, $groups[$status]);
    }
    $search = trim($search);
    if ($search !== '') {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';
        $where .= ' AND (message_queue.recipient LIKE ? OR message_queue.normalized_recipient LIKE ? OR message_queue.body LIKE ?)';
        $params = array_merge($params, [$like, $like, $like]);
    }
    return [$where, $params];
}

function queue_list_page(int $userId, string $status, string $search, int $page, int $perPage): array {
    [$where, $params] = queue_list_filter($userId, $status, $search);
    $pdo = Database::pdo();
    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM message_queue WHERE ' . $where);
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();
    $totalPages = max(1, (int) ceil($total / $perPage));
    $page = max(1, min($page, $totalPages));
    $offset = ($page - 1) * $perPage;
    $stmt = $pdo->prepare(
        'SELECT message_queue.*, api_keys.key_prefix
         FROM message_queue
         LEFT JOIN api_keys ON api_keys.id = message_queue.api_key_id
         WHERE ' . $where . '
         ORDER BY message_queue.id DESC
         LIMIT ' . (int) $perPage . ' OFFSET ' . (int) $offset
    );
    $stmt->execute($params);
    return [$stmt->fetchAll(), $total, $totalPages, $page];
}
