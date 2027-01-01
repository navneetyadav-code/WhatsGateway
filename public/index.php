<?php

declare(strict_types=1);

// Canonical-host redirect (opt-in): set CANONICAL_REDIRECT_URL only on a
// non-canonical deployment (e.g. the Render mirror) to permanently redirect
// page requests to the canonical host. Unset on the canonical host itself,
// so this is a no-op there. API and health paths are never redirected, so
// API clients and platform health checks keep working.
$canonicalRedirectUrl = trim((string) (getenv('CANONICAL_REDIRECT_URL') ?: ''));
if ($canonicalRedirectUrl !== '' && in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    $canonicalHost = parse_url($canonicalRedirectUrl, PHP_URL_HOST);
    $requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
    $isApiPath = str_starts_with($requestPath, '/api/')
        || str_starts_with($requestPath, '/meta/')
        || preg_match('#^/v[0-9.]+/#', $requestPath) === 1;
    if ($canonicalHost !== null && $canonicalHost !== ''
        && strcasecmp((string) ($_SERVER['HTTP_HOST'] ?? ''), $canonicalHost) !== 0
        && !$isApiPath) {
        $queryString = $_SERVER['QUERY_STRING'] ?? '';
        header('Location: ' . rtrim($canonicalRedirectUrl, '/') . $requestPath
            . ($queryString !== '' ? '?' . $queryString : ''), true, 301);
        exit;
    }
}

/**
 * WhatsApp API Hub — Web Front Controller & Application Entry Point
 *
 * Routes incoming web traffic to public landing pages, authentication flows,
 * or authenticated dashboard views. Handles clean URL rewrites and CSRF-protected
 * state mutations.
 *
 * Architecture & Routing:
 *   - Public routes: home, docs, login, register, forgot-password, google-auth, google-contacts, privacy, terms
 *   - Dashboard sections: dashboard (overview), device (Baileys pairing), message (composer),
 *     queue (delivery monitor), api-keys (credentials), contacts (address book),
 *     personal-assistant (AI agent), webhooks (notifications), audit (logs)
 *   - POST handlers: credentials, api-key-rotate, api-key-status, api-key-limits, api-key-delete,
 *     message-send, message-retry, message-cancel, contact-create, contact-import,
 *     contact-delete, ai-agent-save, webhook, logout
 */

// PERF-01: Persistent OPcache bytecode caching enabled (opcache_reset removed)

require_once dirname(__DIR__) . '/src/bootstrap.php';
send_http_security_headers(false);

if (!function_exists('index_is_ajax')) {
    function index_is_ajax(bool $includeContentType = true): bool
    {
        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower((string) $_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
            return true;
        }
        if (isset($_SERVER['HTTP_ACCEPT']) && str_contains((string) $_SERVER['HTTP_ACCEPT'], 'application/json')) {
            return true;
        }
        return $includeContentType
            && !empty($_SERVER['CONTENT_TYPE'])
            && str_contains((string) $_SERVER['CONTENT_TYPE'], 'application/json');
    }
}

if (!function_exists('index_is_fragment')) {
    function index_is_fragment(): bool
    {
        return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
            && ($_SERVER['HTTP_X_WG_FRAGMENT'] ?? '') === '1';
    }
}

if (!function_exists('index_fragment_allowlist')) {
    function index_fragment_allowlist(): array
    {
        // Must match ALLOWLIST in public/assets/nav-shell.js.
        return [
            'dashboard',
            'device',
            'audit',
            'webhooks',
            'bot-activity',
            'personal-assistant',
            'chatbot',
            'ai-agent',
            'api-keys',
            'queue',
            'groups',
            'settings',
            'crm',
            'crm-team',
            'crm-deals',
            'crm-tasks',
            'crm-campaigns',
            'crm-reports',
            'contacts',
            'message',
            'connectors',
            'tools',
            'ai-credentials',
            'app-store',
            'memory',
        ];
    }
}

if (!function_exists('index_dashboard_nav_label')) {
    function index_dashboard_nav_label(string $page): string
    {
        $labels = [
            'dashboard'          => 'Overview',
            'device'             => 'Connect WhatsApp',
            'api-keys'           => 'API Keys',
            'queue'              => 'Message Queue',
            'contacts'           => 'Contacts',
            'message'            => 'New Message',
            'groups'             => 'WhatsApp Groups',
            'chatbot'            => 'AI Assistant',
            'ai-agent'           => 'AI Assistant',
            'tools'              => 'Custom Tools',
            'connectors'         => 'Connectors',
            'app-store'          => 'Tools Store',
            'presets'            => 'Tools Store',
            'webhooks'           => 'Webhooks',
            'audit'              => 'Audit Logs',
            'bot-activity'       => 'Bot Activity',
            'security'           => 'Security',
            'ai-credentials'     => 'AI & Email',
            'ai-keys'            => 'AI & Email',
            'memory'             => 'Memory & Training',
            'training'           => 'Memory & Training',
            'settings'           => 'Settings',
            'crm'                => 'CRM Inbox',
            'crm-team'           => 'CRM Team',
            'crm-deals'          => 'Deals',
            'crm-tasks'          => 'Tasks',
            'crm-campaigns'      => 'Campaigns',
            'crm-reports'        => 'Reports',
            'personal-assistant' => 'Personal Assistant',
            'docs'               => 'API Docs',
            'onboarding'         => 'Setup',
        ];
        return $labels[$page] ?? 'Overview';
    }
}

if (!function_exists('index_format_api_key_row')) {
    function index_format_api_key_row(array $key): array
    {
        $isRevoked = !empty($key['revoked_at']) || ($key['status'] ?? '') !== 'active';
        $isExpired = !empty($key['expires_at']) && strtotime((string) $key['expires_at'] . ' UTC') <= time();
        $isActiveKey = !$isRevoked && !$isExpired;
        $statusLabel = $isExpired ? 'Expired' : (!empty($key['revoked_at']) ? 'Revoked' : ucfirst((string) ($key['status'] ?? '')));
        $rawScopes = trim((string) ($key['scopes'] ?? '*'));
        $scopeList = array_values(array_filter(array_map('trim', explode(',', $rawScopes))));
        $allScopes = ['send', 'read', 'chat', 'memory', 'tools', 'contacts', 'groups'];
        $hasAllScopes = $rawScopes === '*' || (count($scopeList) >= count($allScopes) && array_diff($allScopes, $scopeList) === []);
        $scopesText = $hasAllScopes ? 'all (*)' : $rawScopes;

        return [
            'id' => (int) $key['id'],
            'name' => (string) $key['name'],
            'key_prefix' => (string) $key['key_prefix'],
            'status' => (string) $key['status'],
            'status_label' => $statusLabel,
            'is_active' => $isActiveKey,
            'is_revoked' => !empty($key['revoked_at']),
            'scopes' => $scopesText,
            'expires_label' => !empty($key['expires_at']) ? date('M j, Y', strtotime((string) $key['expires_at'])) : 'Never',
            'rate_per_minute' => (int) ($key['rate_per_minute'] ?? 20),
            'rate_per_hour' => (int) ($key['rate_per_hour'] ?? 300),
            'rate_per_day' => (int) ($key['rate_per_day'] ?? 1000),
            'ip_allowlist' => (string) ($key['ip_allowlist'] ?? ''),
            'allow_humanize' => !empty($key['allow_humanize']),
        ];
    }
}

if (!function_exists('index_format_dlq_jobs')) {
    function index_format_dlq_jobs(int $userId, array $user): array
    {
        $counts = dead_letter_counts($userId);
        $count = (int) ($counts['webhook_dead_letter'] ?? 0);
        $jobs = $count > 0 ? dead_letter_webhooks($userId, 20) : [];
        $formatted = array_map(static fn (array $job): array => [
            'id' => (int) $job['id'],
            'event' => (string) ($job['event'] ?? ''),
            'attempts' => (int) ($job['attempts'] ?? 0),
            'max_attempts' => (int) ($job['max_attempts'] ?? 0),
            'last_error' => (string) ($job['last_error'] ?? ''),
            'created_at_display' => format_user_time($job['created_at'] ?? '', 'M j, Y H:i:s T', $user),
        ], $jobs);

        return [$count, $formatted];
    }
}

// Determine requested route from clean URL path or fallback to query parameter
$requestUri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
$basePath = rtrim((string) app_config('app.base_path'), '/');
if ($basePath !== '' && str_starts_with($requestUri, $basePath)) {
    $requestUri = substr($requestUri, strlen($basePath));
}
$path = trim($requestUri, '/');
if (str_starts_with($path, 'index.php')) {
    $path = trim(substr($path, 9), '/');
}

if ($path !== '') {
    $page = explode('/', $path)[0];
} elseif (!empty($_GET['page'])) {
    $page = (string) $_GET['page'];
} else {
    // Root is always the public homepage, even when signed in; the
    // dashboard Overview lives at its own /dashboard route.
    $page = 'home';
}

$isFragmentRequest = index_is_fragment();

// 301 Permanent Redirect for legacy /index.php?page=foo to professional /foo
if ($_SERVER['REQUEST_METHOD'] === 'GET'
    && !$isFragmentRequest
    && !empty($_GET['page'])
    && str_contains($_SERVER['REQUEST_URI'] ?? '', 'index.php')
    && !isset($_GET['code'])
    && !isset($_GET['state'])
) {
    $targetPage = (string) $_GET['page'];
    $queryParams = $_GET;
    unset($queryParams['page']);
    $queryString = http_build_query($queryParams);
    $cleanTarget = $targetPage . ($queryString !== '' ? '?' . $queryString : '');
    header('HTTP/1.1 301 Moved Permanently');
    redirect_to($cleanTarget);
}

$publicPages = ['login', 'register', 'docs', 'forgot-password', 'google-auth', 'google-contacts', 'privacy', 'privacy-policy', 'terms', 'terms-of-service', 'tos', 'home', 'api', 'send', 'messages', 'api-contacts', 'contacts-api', 'api-contacts-batch', 'contacts-batch', 'api-contacts-delete', 'contacts-delete', 'api-groups', 'groups-api'];
$dashboardPages = ['dashboard', 'message', 'groups', 'device', 'api-keys', 'queue', 'contacts', 'webhooks', 'audit', 'bot-activity', 'chatbot', 'ai-agent', 'personal-assistant', 'tools', 'connectors', 'app-store', 'presets', 'security', 'ai-credentials', 'ai-keys', 'memory', 'training', 'settings', 'crm-team', 'crm', 'crm-deals', 'crm-tasks', 'crm-campaigns', 'crm-reports'];

if ($page === 'logout' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    logout_user();
    redirect_to('index.php?page=login');
}

if ($page === 'credentials' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $isAjax = index_is_ajax(false);
    $reauth = verify_action_reauth((int) $user['id'], (string) ($user['email'] ?? ''), $_POST, $_SESSION);
    if (!$reauth['ok']) {
        if ($isAjax) {
            json_response(['ok' => false, 'requires_reauth' => true, 'error' => $reauth['error']], 403);
        }
        flash('error', $reauth['error']);
        redirect_to('index.php?page=api-keys');
    }
    $name = trim((string) ($_POST['name'] ?? 'API key'));
    $scopes = $_POST['scopes'] ?? [];
    $expiresAt = isset($_POST['expires_at']) ? trim((string) $_POST['expires_at']) : null;
    try {
        $creds = create_api_key((int) $user['id'], $name, $scopes, $expiresAt !== '' ? $expiresAt : null);
        if (isset($_POST['rate_per_minute']) || isset($_POST['rate_per_hour']) || isset($_POST['rate_per_day']) || isset($_POST['ip_allowlist']) || isset($_POST['allow_humanize'])) {
            update_api_key_limits((int) $user['id'], (int) $creds['id'], $_POST);
        }
        $msg = 'New API key generated successfully. Copy it now; the secret is shown once.';
        if ($isAjax) {
            $allKeys = list_api_keys((int) $user['id']);
            $activeCount = count(array_filter($allKeys, static fn (array $k): bool => ($k['status'] ?? '') === 'active'));
            $createdRow = null;
            foreach ($allKeys as $k) {
                if ((int) $k['id'] === (int) $creds['id']) {
                    $createdRow = index_format_api_key_row($k);
                    break;
                }
            }
            json_response([
                'ok' => true,
                'message' => $msg,
                'credentials' => $creds,
                'key' => $createdRow,
                'active_count' => $activeCount,
            ]);
        }
        $_SESSION['new_api_credentials'] = $creds;
        flash('success', $msg);
    } catch (InvalidArgumentException $e) {
        if ($isAjax) {
            json_response(['ok' => false, 'error' => $e->getMessage()], 422);
        }
        flash('error', $e->getMessage());
    }
    redirect_to('index.php?page=api-keys');
}

if ($page === 'api-key-regenerate' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $isAjax = index_is_ajax(false);
    $reauth = verify_action_reauth((int) $user['id'], (string) ($user['email'] ?? ''), $_POST, $_SESSION);
    if (!$reauth['ok']) {
        if ($isAjax) {
            json_response(['ok' => false, 'requires_reauth' => true, 'error' => $reauth['error']], 403);
        }
        flash('error', $reauth['error']);
        redirect_to('index.php?page=api-keys');
    }
    $scopes = $_POST['scopes'] ?? [];
    $expiresAt = isset($_POST['expires_at']) ? trim((string) $_POST['expires_at']) : null;
    try {
        $creds = regenerate_api_credentials((int) $user['id'], $scopes, $expiresAt !== '' ? $expiresAt : null);
        $msg = 'API key regenerated. All previous API keys have been revoked.';
        if ($isAjax) {
            $allKeys = list_api_keys((int) $user['id']);
            $activeCount = count(array_filter($allKeys, static fn (array $k): bool => ($k['status'] ?? '') === 'active'));
            json_response([
                'ok' => true,
                'message' => $msg,
                'credentials' => $creds,
                'keys' => array_map('index_format_api_key_row', $allKeys),
                'active_count' => $activeCount,
            ]);
        }
        $_SESSION['new_api_credentials'] = $creds;
        flash('success', $msg);
    } catch (InvalidArgumentException $e) {
        if ($isAjax) {
            json_response(['ok' => false, 'error' => $e->getMessage()], 422);
        }
        flash('error', $e->getMessage());
    }
    redirect_to('index.php?page=api-keys');
}

if ($page === 'api-key-rotate' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $isAjax = index_is_ajax(false);
    $reauth = verify_action_reauth((int) $user['id'], (string) ($user['email'] ?? ''), $_POST, $_SESSION);
    if (!$reauth['ok']) {
        if ($isAjax) {
            json_response(['ok' => false, 'requires_reauth' => true, 'error' => $reauth['error']], 403);
        }
        flash('error', $reauth['error']);
        redirect_to('index.php?page=api-keys');
    }
    $keyId = (int) ($_POST['id'] ?? 0);
    $creds = rotate_api_key((int) $user['id'], $keyId);
    if ($creds === null) {
        $errMsg = 'That API key could not be rotated. Only your own active keys can be rotated.';
        if ($isAjax) {
            json_response(['ok' => false, 'error' => $errMsg], 404);
        }
        flash('error', $errMsg);
    } else {
        $msg = 'API key rotated. The old secret no longer works; copy the new one now, it is shown once.';
        if ($isAjax) {
            $allKeys = list_api_keys((int) $user['id']);
            $activeCount = count(array_filter($allKeys, static fn (array $k): bool => ($k['status'] ?? '') === 'active'));
            $rotatedRow = null;
            foreach ($allKeys as $k) {
                if ((int) $k['id'] === (int) $creds['id']) {
                    $rotatedRow = index_format_api_key_row($k);
                    break;
                }
            }
            json_response([
                'ok' => true,
                'message' => $msg,
                'credentials' => $creds,
                'key' => $rotatedRow,
                'active_count' => $activeCount,
            ]);
        }
        $_SESSION['new_api_credentials'] = $creds;
        flash('success', $msg);
    }
    redirect_to('index.php?page=api-keys');
}

if ($page === 'api-key-revoke' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    revoke_api_key((int) $user['id'], (int) ($_POST['id'] ?? 0));
    respond_action(true, 'API key revoked.', 'index.php?page=api-keys');
}

if ($page === 'api-key-status' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $newStatus = (string) ($_POST['status'] ?? 'disabled');
    update_api_key_status((int) $user['id'], (int) ($_POST['id'] ?? 0), $newStatus);
    if (index_is_ajax()) {
        json_response(['ok' => true, 'status' => $newStatus, 'message' => 'API key status updated.']);
    }
    redirect_to('index.php?page=api-keys');
}

if ($page === 'api-key-limits' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    update_api_key_limits((int) $user['id'], (int) ($_POST['id'] ?? 0), $_POST);
    respond_action(true, 'API key limits updated.', 'index.php?page=api-keys');
}

if ($page === 'api-key-delete' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    delete_api_key((int) $user['id'], (int) ($_POST['id'] ?? 0));
    respond_action(true, 'API key deleted.', 'index.php?page=api-keys');
}

if ($page === 'message-retry' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    retry_message((int) $user['id'], (int) ($_POST['id'] ?? 0));
    respond_action(true, 'Message re-queued for retry.', 'index.php?page=queue', ['status' => 'queued']);
}

if ($page === 'webhook-replay' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $userId = (int) $user['id'];
    if (!empty($_POST['all'])) {
        $replayed = replay_all_webhook_dead_letters($userId, 100);
        $extra = ['replayed' => $replayed];
        if (is_ajax_request()) {
            [$dlqCount, $dlqJobs] = index_format_dlq_jobs($userId, $user);
            $extra['webhook_dead_letter_count'] = $dlqCount;
            $extra['dead_letter_webhooks'] = $dlqJobs;
        }
        respond_action(true, $replayed > 0 ? "Requeued {$replayed} dead-letter webhook job(s)." : 'No dead-letter webhook jobs to replay.', 'index.php?page=queue', $extra);
    }
    $jobId = (int) ($_POST['id'] ?? 0);
    $replayed = replay_webhook_dead_letter($userId, $jobId);
    $extra = ['replayed' => $replayed ? 1 : 0, 'id' => $jobId];
    if (is_ajax_request()) {
        [$dlqCount, $dlqJobs] = index_format_dlq_jobs($userId, $user);
        $extra['webhook_dead_letter_count'] = $dlqCount;
        $extra['dead_letter_webhooks'] = $dlqJobs;
    }
    respond_action($replayed, $replayed ? 'Dead-letter webhook job requeued.' : 'Dead-letter job not found.', 'index.php?page=queue', $extra, $replayed ? 200 : 404);
}

if ($page === 'queue-list' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $user = require_auth();
    $userId = (int) $user['id'];
    require dirname(__DIR__) . '/src/data/dashboard/queue.data.php';

    $formattedMessages = array_map(static fn (array $m): array => [
        'id' => (int) $m['id'],
        'recipient' => (string) ($m['recipient'] ?? ''),
        'normalized_recipient' => (string) ($m['normalized_recipient'] ?? ''),
        'status' => (string) ($m['status'] ?? ''),
        'attempts' => (int) ($m['attempts'] ?? 0),
        'max_attempts' => (int) ($m['max_attempts'] ?? 0),
        'message_type' => (string) ($m['message_type'] ?? 'text'),
        'body' => (string) ($m['body'] ?? ''),
        'error_message' => (string) ($m['error_message'] ?? ''),
        'created_at_display' => format_user_time($m['created_at'] ?? '', 'M j, Y H:i:s T', $user),
    ], $queueMessages);

    $formattedDlq = array_map(static fn (array $job): array => [
        'id' => (int) $job['id'],
        'event' => (string) ($job['event'] ?? ''),
        'attempts' => (int) ($job['attempts'] ?? 0),
        'max_attempts' => (int) ($job['max_attempts'] ?? 0),
        'last_error' => (string) ($job['last_error'] ?? ''),
        'created_at_display' => format_user_time($job['created_at'] ?? '', 'M j, Y H:i:s T', $user),
    ], $deadLetterWebhooks);

    json_response([
        'ok' => true,
        'status' => $queueStatus,
        'q' => $queueSearch,
        'stats' => [
            'queued' => $queuedCount,
            'processing' => $processingCount,
            'failed' => $failedCount,
        ],
        'pagination' => [
            'current_page' => $queuePage,
            'per_page' => $queuePerPage,
            'total_messages' => $totalQueueMessages,
            'total_pages' => $totalPages,
        ],
        'messages' => $formattedMessages,
        'webhook_dead_letter_count' => $webhookDeadLetterCount,
        'dead_letter_webhooks' => $formattedDlq,
    ]);
}

if ($page === 'message-send' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();

    $type = $_POST['recipient_mode'] ?? 'number';
    $message = trim((string) ($_POST['message'] ?? ''));
    $isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest';
    
    // Normalize uploaded attachments (supports single or multiple file uploads)
    $uploadedFiles = [];
    if (!empty($_FILES['attachment'])) {
        $raw = $_FILES['attachment'];
        if (is_array($raw['name'])) {
            $fCount = count($raw['name']);
            for ($i = 0; $i < $fCount; $i++) {
                if (isset($raw['error'][$i]) && $raw['error'][$i] !== UPLOAD_ERR_NO_FILE) {
                    $uploadedFiles[] = [
                        'name'     => $raw['name'][$i],
                        'type'     => $raw['type'][$i] ?? '',
                        'tmp_name' => $raw['tmp_name'][$i],
                        'error'    => $raw['error'][$i],
                        'size'     => $raw['size'][$i],
                    ];
                }
            }
        } elseif (($raw['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $uploadedFiles[] = $raw;
        }
    }

    if ($message === '' && empty($uploadedFiles)) {
        if ($isAjax) {
            json_response(['ok' => false, 'error' => 'Please provide a message or attach at least one file.'], 400);
        }
        flash('error', 'Please provide a message or attach at least one file.');
        redirect_to('index.php?page=message');
    }

    // Secure media upload handling (supports images, pdf, docx, ppt, pptx, mp4, etc.)
    $savedAttachments = [];
    foreach ($uploadedFiles as $fileItem) {
        try {
            $saved = save_uploaded_media($fileItem);
            $savedAttachments[] = [
                'path' => $saved['path'],
                'name' => $saved['name'],
                'type' => $saved['type'],
                'mime' => $saved['mime'],
            ];
        } catch (Throwable $uploadException) {
            $uploadError = $uploadException->getMessage();
            if ($isAjax) {
                json_response(['ok' => false, 'error' => $uploadError], 422);
            }
            flash('error', $uploadError);
            redirect_to('index.php?page=message');
        }
    }

    $isHumanize = !empty($_POST['humanize']);

    try {
        // Optional reply buttons from the composer builder. Reuses the
        // existing worker interactive-button path (max 3, label <= 20).
        $buttons = [];
        $rawLabels = (array) ($_POST['button_label'] ?? []);
        $rawIds = (array) ($_POST['button_id'] ?? []);
        foreach ($rawLabels as $i => $rawLabel) {
            $label = trim((string) $rawLabel);
            if ($label === '') continue;
            if (mb_strlen($label) > 20) throw new Exception('Button labels can be at most 20 characters.');
            $btnId = trim((string) ($rawIds[$i] ?? ''));
            if ($btnId === '') {
                $btnId = 'btn_' . (count($buttons) + 1) . '_' . preg_replace('/[^a-z0-9]+/', '_', mb_strtolower($label));
                $btnId = trim(mb_substr($btnId, 0, 64), '_');
            }
            if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $btnId) !== 1) throw new Exception('Button IDs can use letters, numbers, dashes and underscores (max 64).');
            if (in_array($btnId, array_column($buttons, 'id'), true)) throw new Exception('Button IDs must be unique.');
            $buttons[] = ['id' => $btnId, 'text' => $label];
        }
        if (count($buttons) > 3) throw new Exception('You can add at most 3 buttons.');
        if ($buttons !== [] && $message === '') throw new Exception('Write a message before adding buttons.');
        if ($buttons !== [] && !empty($savedAttachments)) throw new Exception('Buttons cannot be sent with attachments. Remove the attachment or the buttons.');

        $queuedCount = 0;

        $enqueueForRecipient = static function (string $recipientPhone, string $recipientMessage) use ($user, $savedAttachments, $isHumanize, $buttons, &$queuedCount) {
            if (!empty($savedAttachments)) {
                $isFirst = true;
                foreach ($savedAttachments as $att) {
                    $payload = ['attachment' => $att];
                    if ($isHumanize) {
                        $payload['humanize'] = true;
                    }
                    $bodyText = $isFirst ? $recipientMessage : '';
                    enqueue_message((int) $user['id'], null, $recipientPhone, $bodyText, $payload);
                    $queuedCount++;
                    $isFirst = false;
                }
            } else {
                $payload = [];
                if ($isHumanize) {
                    $payload['humanize'] = true;
                }
                if ($buttons !== []) {
                    $payload['interactive'] = ['kind' => 'button', 'body' => $recipientMessage, 'buttons' => $buttons];
                }
                enqueue_message((int) $user['id'], null, $recipientPhone, $recipientMessage, $payload);
                $queuedCount++;
            }
        };

        if ($type === 'number') {
            $phone = trim((string) ($_POST['manual_number'] ?? ''));
            if (!$phone) throw new Exception('Phone number required');
            $phone = normalize_phone($phone);
            $enqueueForRecipient($phone, $message);
        } elseif ($type === 'contact') {
            $contactId = (int) ($_POST['contact_id'] ?? 0);
            $stmt = Database::pdo()->prepare('SELECT * FROM contacts WHERE id = ? AND user_id = ?');
            $stmt->execute([$contactId, $user['id']]);
            $contact = $stmt->fetch();
            if (!$contact) throw new Exception('Contact not found');
            
            $formattedMsg = apply_contact_template($message, $contact);
            $enqueueForRecipient($contact['phone'], $formattedMsg);
        } elseif ($type === 'group') {
            $groupId = trim((string) ($_POST['group_id'] ?? ''));
            if (!$groupId) throw new Exception('Group selection required');
            $groupStmt = Database::pdo()->prepare('SELECT group_jid FROM whatsapp_groups WHERE user_id = ? AND group_jid = ? LIMIT 1');
            $groupStmt->execute([$user['id'], $groupId]);
            if (!$groupStmt->fetch()) throw new Exception('Group not found');
            $enqueueForRecipient($groupId, $message);
        } else {
            throw new Exception('Invalid recipient mode');
        }
        
        if ($isAjax) {
            json_response(['ok' => true, 'message' => "Successfully queued $queuedCount message(s)."]);
        }
        flash('success', "Successfully queued $queuedCount message(s).");
        redirect_to('index.php?page=queue');
        
    } catch (Exception $e) {
        if ($isAjax) {
            json_response(['ok' => false, 'error' => $e->getMessage()], 400);
        }
        flash('error', $e->getMessage());
        redirect_to('index.php?page=message');
    }
}

if ($page === 'message-cancel' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    cancel_message((int) $user['id'], (int) ($_POST['id'] ?? 0));
    respond_action(true, 'Message cancelled.', 'index.php?page=queue', ['status' => 'cancelled']);
}

if ($page === 'contacts-list' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $user = require_auth();
    require dirname(__DIR__) . '/src/data/dashboard/contacts.data.php';

    $formattedContacts = array_map(static function (array $contact): array {
        $name = trim((string) ($contact['name'] ?? ''));
        $parts = explode(' ', $name);
        $initials = mb_substr($parts[0] ?? '', 0, 1) . (isset($parts[1]) ? mb_substr($parts[1], 0, 1) : '');
        $initials = strtoupper($initials ?: 'C');
        $dpUrl = trim((string) ($contact['profile_picture_url'] ?? ''));
        $hasDp = $dpUrl !== '' && preg_match('#^https://[^/]+\.whatsapp\.net/#', $dpUrl) === 1;

        return [
            'id' => (int) $contact['id'],
            'name' => $name,
            'phone' => (string) ($contact['phone'] ?? ''),
            'notes' => (string) ($contact['notes'] ?? ''),
            'opt_in' => !empty($contact['opt_in']) ? 1 : 0,
            'initials' => $initials,
            'profile_picture_url' => $hasDp ? $dpUrl : '',
            'message_url' => base_url('index.php?page=message&contact_id=' . (int) $contact['id']),
        ];
    }, $contacts);

    json_response([
        'ok' => true,
        'contacts' => $formattedContacts,
        'total' => $contactsTotal,
        'opted_in_count' => (int) $optedInCount,
        'page' => $contactsPage,
        'total_pages' => $contactsTotalPages,
        'offset' => $contactsOffset,
        'per_page' => $contactsPerPage,
        'q' => $contactsSearch,
        'opt_in' => $contactsOptIn,
        'tab' => $contactsTab,
    ]);
}

if ($page === 'contact-create' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $isAjax = index_is_ajax(false);
    try {
        $saved = ContactService::upsert((int) $user['id'], [
            'name' => trim((string) ($_POST['name'] ?? 'Contact')),
            'phone' => trim((string) ($_POST['phone'] ?? '')),
            'opt_in' => isset($_POST['opt_in']) ? 1 : 0,
            'notes' => trim((string) ($_POST['notes'] ?? '')) ?: null,
        ]);
        if ($isAjax) {
            json_response([
                'ok' => true,
                'message' => 'Contact saved.',
                'contact' => [
                    'id' => (int) ($saved['id'] ?? 0),
                    'name' => (string) ($saved['name'] ?? ''),
                    'phone' => (string) ($saved['phone'] ?? ''),
                    'opt_in' => !empty($saved['opt_in']) ? 1 : 0,
                    'notes' => (string) ($saved['notes'] ?? ''),
                ],
            ]);
        }
        flash('success', 'Contact saved.');
    } catch (Throwable $e) {
        if ($isAjax) {
            json_response(['ok' => false, 'error' => $e->getMessage()], 422);
        }
        flash('error', $e->getMessage());
    }
    redirect_to('index.php?page=contacts');
}

if ($page === 'contact-import' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();

    if (!isset($_FILES['contacts_csv']) || $_FILES['contacts_csv']['error'] !== UPLOAD_ERR_OK) {
        flash('error', 'Upload a valid CSV file.');
        redirect_to('index.php?page=contacts');
    }

    // SEC-09: Enforce maximum file size bound (5MB)
    $maxBytes = 5 * 1024 * 1024;
    if ((int) ($_FILES['contacts_csv']['size'] ?? 0) > $maxBytes) {
        flash('error', 'CSV file exceeds maximum limit of 5MB.');
        redirect_to('index.php?page=contacts');
    }

    $handle = fopen($_FILES['contacts_csv']['tmp_name'], 'r');
    if (!$handle) {
        flash('error', 'Could not read the CSV file.');
        redirect_to('index.php?page=contacts');
    }

    $imported = 0;
    $maxRows = 5000;
    $rowCount = 0;
    $rowsToInsert = [];

    while (($row = fgetcsv($handle)) !== false) {
        $rowCount++;
        if ($rowCount > $maxRows) {
            fclose($handle);
            flash('error', "CSV file exceeds maximum limit of {$maxRows} rows.");
            redirect_to('index.php?page=contacts');
        }

        if (count($row) < 2) {
            continue;
        }

        $name = mb_substr(trim((string) $row[0]), 0, 100);
        $phone = substr(preg_replace('/[^\d+]/', '', trim((string) $row[1])), 0, 32);
        if ($name === '' || $phone === '' || strcasecmp($name, 'name') === 0 || strcasecmp($phone, 'phone') === 0) {
            continue;
        }

        $rowsToInsert[] = [
            'name' => $name,
            'phone' => $phone,
            'opt_in' => isset($row[2]) ? ((int) $row[2] ? 1 : 0) : 1,
            'notes' => isset($row[3]) ? (mb_substr(trim((string) $row[3]), 0, 255) ?: null) : null,
        ];
    }
    fclose($handle);

    if (empty($rowsToInsert)) {
        flash('error', 'No valid contact records found in CSV file.');
        redirect_to('index.php?page=contacts');
    }

    $pdo = Database::pdo();
    $pdo->beginTransaction();
    try {
        // Chunked multi-row upsert inside the same all-or-nothing
        // transaction; duplicate phones keep last-row-wins order and
        // every CSV row still counts toward $imported.
        $result = ContactService::executeChunkedUpsert(
            $pdo,
            'INSERT INTO contacts (user_id, name, phone, opt_in, notes) VALUES',
            '(?, ?, ?, ?, ?)',
            array_map(
                static fn (array $record): array => [
                    (int) $user['id'],
                    $record['name'],
                    $record['phone'],
                    $record['opt_in'],
                    $record['notes'],
                ],
                $rowsToInsert
            ),
            'ON DUPLICATE KEY UPDATE name = VALUES(name), opt_in = VALUES(opt_in), notes = VALUES(notes)'
        );
        $imported = $result['executed'];
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash('error', 'Database error during contact import: ' . $e->getMessage());
        redirect_to('index.php?page=contacts');
    }

    flash('success', "Imported {$imported} contacts.");
    redirect_to('index.php?page=contacts');
}

if ($page === 'contacts-export-vcf') {
    $user = require_auth();
    $stmt = Database::pdo()->prepare('SELECT name, phone FROM contacts WHERE user_id = ? ORDER BY name ASC');
    $stmt->execute([(int) $user['id']]);

    header('Content-Type: text/vcard; charset=utf-8');
    header('Content-Disposition: attachment; filename="whatsapp-api-contacts.vcf"');
    foreach ($stmt->fetchAll() as $contact) {
        echo "BEGIN:VCARD\r\n";
        echo "VERSION:3.0\r\n";
        echo 'FN:' . str_replace(["\r", "\n"], '', (string) $contact['name']) . "\r\n";
        echo 'TEL;TYPE=CELL:' . preg_replace('/[^\d+]/', '', (string) $contact['phone']) . "\r\n";
        echo "END:VCARD\r\n";
    }
    exit;
}

if ($page === 'contact-delete' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $isAjax = index_is_ajax(false);
    $contactId = (int) ($_POST['id'] ?? 0);
    $stmt = Database::pdo()->prepare('DELETE FROM contacts WHERE id = ? AND user_id = ?');
    $stmt->execute([$contactId, (int) $user['id']]);
    if ($isAjax) {
        $deleted = $stmt->rowCount() > 0;
        json_response(
            $deleted
                ? ['ok' => true, 'message' => 'Contact deleted.', 'deleted_id' => $contactId]
                : ['ok' => false, 'error' => 'Contact not found.'],
            $deleted ? 200 : 404
        );
    }
    redirect_to('index.php?page=contacts');
}

if ($page === 'personal-assistant-exclusion' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    require_once dirname(__DIR__) . '/src/lib/PersonalAssistantExclusions.php';

    $phone = PersonalAssistantExclusions::normalizePhone($_POST['phone'] ?? null);
    $action = $_POST['exclusion_action'] ?? '';
    if ($phone === null || !in_array($action, ['add', 'remove'], true)) {
        flash('error', 'Enter a valid WhatsApp number with its country code.');
        redirect_to('index.php?page=personal-assistant');
    }

    try {
        $exclusions = new PersonalAssistantExclusions(Database::pdo());
        if ($action === 'add') {
            $exclusions->add((int) $user['id'], $phone);
            flash('success', 'Number excluded from personal-assistant replies.');
        } else {
            $exclusions->remove((int) $user['id'], $phone);
            flash('success', 'Number removed from personal-assistant exclusions.');
        }
    } catch (Throwable $e) {
        error_log('[Personal Assistant Exclusions] Failed to update exclusions: ' . get_class($e));
        flash('error', 'Could not update assistant exclusions. Please try again.');
    }
    redirect_to('index.php?page=personal-assistant');
}

if ($page === 'ai-agent-save' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $isAjax = index_is_ajax(false);
    $userId = (int) $user['id'];
    $pdo = Database::pdo();

    $enabled = isset($_POST['enabled']) ? 1 : 0;
    $autoReplyEnabled = isset($_POST['auto_reply_enabled']) ? 1 : 0;
    // Personal is the only agent mode.
    $agentMode = 'personal';
    $isAlwaysOn = isset($_POST['is_always_on']) ? 1 : 0;
    $ownerName = trim((string) ($_POST['owner_name'] ?? 'Boss')) ?: 'Boss';

    $rawPriority = (string) ($_POST['provider_priority'] ?? '');
    $providerPriority = in_array($rawPriority, ['gemini', 'groq', 'custom', 'openrouter'], true) ? $rawPriority : 'gemini';
    if ($providerPriority === 'openrouter') {
        $providerPriority = 'custom';
    }
    $systemPrompt = trim((string) ($_POST['system_prompt'] ?? ''));
    $temperature = max(0.0, min(1.0, (float) ($_POST['temperature'] ?? 0.4)));
    $maxTokens = max(50, min(2000, (int) ($_POST['max_tokens'] ?? 500)));

    $geminiKey = trim((string) ($_POST['gemini_api_key'] ?? ''));
    $groqKey = trim((string) ($_POST['groq_api_key'] ?? ''));
    $customKey = trim((string) ($_POST['custom_api_key'] ?? ($_POST['openrouter_api_key'] ?? '')));
    $customEndpoint = trim((string) ($_POST['custom_endpoint'] ?? ''));

    // Safe Key Masking: Never overwrite saved production keys with UI mask asterisks
    if ($geminiKey === '********' || preg_match('/^\*+$/', $geminiKey)) {
        $geminiKey = '';
    }
    if ($groqKey === '********' || preg_match('/^\*+$/', $groqKey)) {
        $groqKey = '';
    }
    if ($customKey === '********' || preg_match('/^\*+$/', $customKey)) {
        $customKey = '';
    }

    $geminiModel = preg_replace('/^models\//', '', trim((string) ($_POST['gemini_model'] ?? '')));
    $groqModel = trim((string) ($_POST['groq_model'] ?? ''));
    $customModel = trim((string) ($_POST['custom_model'] ?? ($_POST['openrouter_model'] ?? '')));

    // Preserve existing models and detect mode switches
    $currSettingsStmt = $pdo->prepare('SELECT agent_mode, gemini_model, groq_model, custom_model, custom_endpoint, openrouter_model FROM ai_agent_settings WHERE user_id = ? LIMIT 1');
    $currSettingsStmt->execute([$userId]);
    $currRow = $currSettingsStmt->fetch() ?: [];
    $previousAgentMode = (string) ($currRow['agent_mode'] ?? 'personal');

    $saveGeminiModel = $geminiModel !== '' ? $geminiModel : ($currRow['gemini_model'] ?? 'gemini-3.5-flash');
    $saveGroqModel = $groqModel !== '' ? $groqModel : ($currRow['groq_model'] ?? 'openai/gpt-oss-120b');
    $saveCustomModel = $customModel !== '' ? $customModel : ($currRow['custom_model'] ?? ($currRow['openrouter_model'] ?? 'gpt-4o'));
    $saveCustomEndpoint = $customEndpoint !== '' ? $customEndpoint : ($currRow['custom_endpoint'] ?? 'https://api.openai.com/v1');

    $stmt = $pdo->prepare(
        'INSERT INTO ai_agent_settings (user_id, enabled, provider_priority, gemini_api_key, groq_api_key, custom_api_key, openrouter_api_key, gemini_model, groq_model, custom_model, custom_endpoint, openrouter_model, system_prompt, temperature, max_tokens, auto_reply_enabled, agent_mode, is_always_on, owner_name)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
           enabled = VALUES(enabled),
           provider_priority = VALUES(provider_priority),
           gemini_api_key = IF(CHAR_LENGTH(VALUES(gemini_api_key)) > 0, VALUES(gemini_api_key), gemini_api_key),
           groq_api_key = IF(CHAR_LENGTH(VALUES(groq_api_key)) > 0, VALUES(groq_api_key), groq_api_key),
           custom_api_key = IF(CHAR_LENGTH(VALUES(custom_api_key)) > 0, VALUES(custom_api_key), custom_api_key),
           openrouter_api_key = IF(CHAR_LENGTH(VALUES(openrouter_api_key)) > 0, VALUES(openrouter_api_key), openrouter_api_key),
           gemini_model = IF(CHAR_LENGTH(VALUES(gemini_model)) > 0, VALUES(gemini_model), gemini_model),
           groq_model = IF(CHAR_LENGTH(VALUES(groq_model)) > 0, VALUES(groq_model), groq_model),
           custom_model = IF(CHAR_LENGTH(VALUES(custom_model)) > 0, VALUES(custom_model), custom_model),
           custom_endpoint = IF(CHAR_LENGTH(VALUES(custom_endpoint)) > 0, VALUES(custom_endpoint), custom_endpoint),
           openrouter_model = IF(CHAR_LENGTH(VALUES(openrouter_model)) > 0, VALUES(openrouter_model), openrouter_model),
           system_prompt = VALUES(system_prompt),
           temperature = VALUES(temperature),
           max_tokens = VALUES(max_tokens),
           auto_reply_enabled = VALUES(auto_reply_enabled),
           agent_mode = VALUES(agent_mode),
           is_always_on = VALUES(is_always_on),
           owner_name = VALUES(owner_name)'
    );
    $encGeminiKey = $geminiKey !== '' ? encrypt_credential($geminiKey) : '';
    $encGroqKey = $groqKey !== '' ? encrypt_credential($groqKey) : '';
    $encCustomKey = $customKey !== '' ? encrypt_credential($customKey) : '';

    $stmt->execute([
        $userId, $enabled, $providerPriority, $encGeminiKey, $encGroqKey, $encCustomKey, $encCustomKey,
        $saveGeminiModel, $saveGroqModel, $saveCustomModel, $saveCustomEndpoint, $saveCustomModel, $systemPrompt, $temperature, $maxTokens, $autoReplyEnabled,
        $agentMode, $isAlwaysOn, $ownerName
    ]);

    if ($previousAgentMode !== $agentMode) {
        // Rotate session_uuid on mode switch so prior-mode conversation history never leaks across modes
        $pdo->prepare("UPDATE chat_conversations SET session_uuid = CONCAT('SES-', DATE_FORMAT(NOW(), '%Y%m%d'), '-', UPPER(LEFT(REPLACE(UUID(), '-', ''), 6))), consecutive_bot_replies = 0 WHERE user_id = ?")
            ->execute([$userId]);
    }

    // Unpause conversations left paused by the removed legacy mode.
    $pdo->prepare("UPDATE chat_conversations SET status = 'open', bot_paused = 0 WHERE user_id = ? AND bot_paused = 1")
        ->execute([$userId]);

    // Persist tools_config updates (admin_phones, personal_system_prompt, internal prompts, screening_policy, voice_stt)
    if (isset($_POST['admin_phones']) || isset($_POST['personal_system_prompt']) || isset($_POST['personal_internal_prompt']) || isset($_POST['screening_policy']) || isset($_POST['voice_stt_submitted'])) {
        $cfgStmt = $pdo->prepare('SELECT tools_config FROM ai_agent_settings WHERE user_id = ? LIMIT 1');
        $cfgStmt->execute([$userId]);
        $existingCfg = json_decode((string) ($cfgStmt->fetchColumn() ?: '{}'), true) ?: [];

        if (isset($_POST['admin_phones'])) {
            $rawPhones = trim((string) $_POST['admin_phones']);
            $existingCfg['admin_phones'] = array_values(array_filter(array_map('trim', explode(',', $rawPhones))));
        }
        if (isset($_POST['personal_system_prompt'])) {
            $existingCfg['personal_system_prompt'] = trim((string) $_POST['personal_system_prompt']);
        }
        if (isset($_POST['personal_internal_prompt'])) {
            $existingCfg['personal_internal_prompt'] = trim((string) $_POST['personal_internal_prompt']);
        }
        if (isset($_POST['screening_policy'])) {
            $existingCfg['screening_policy'] = trim((string) $_POST['screening_policy']);
        }
        if (isset($_POST['voice_stt_submitted'])) {
            $allowedSttProviders = ['groq', 'openai', 'gemini', 'custom_openai', 'local_http', 'local_cli'];
            $sttProvider = strtolower(trim((string) ($_POST['voice_stt_provider'] ?? 'groq')));
            if (!in_array($sttProvider, $allowedSttProviders, true)) {
                $sttProvider = 'groq';
            }
            $sttMaxSec = max(10, min(600, (int) ($_POST['voice_stt_max_seconds'] ?? 120)));
            $existingCfg['voice_stt'] = [
                'enabled'    => isset($_POST['voice_stt_enabled']) && $_POST['voice_stt_enabled'] === '1',
                'provider'   => $sttProvider,
                'model'      => trim((string) ($_POST['voice_stt_model'] ?? '')),
                'endpoint'   => trim((string) ($_POST['voice_stt_endpoint'] ?? '')),
                'language'   => preg_replace('/[^a-zA-Z\-]/', '', trim((string) ($_POST['voice_stt_language'] ?? ''))),
                'maxSeconds' => $sttMaxSec,
            ];
        }

        $pdo->prepare('UPDATE ai_agent_settings SET tools_config = ? WHERE user_id = ?')
            ->execute([json_encode($existingCfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), $userId]);
    }

    if ($isAjax) {
        json_response([
            'ok' => true,
            'message' => 'Personal AI Assistant configuration updated successfully.',
            'settings' => [
                'enabled' => (bool) $enabled,
                'owner_name' => $ownerName,
                'provider_priority' => $providerPriority,
                'temperature' => $temperature,
                'max_tokens' => $maxTokens,
            ],
        ]);
    }
    flash('success', 'Personal AI Assistant configuration updated successfully.');
    redirect_to('index.php?page=personal-assistant');
}

if ($page === 'groups-list' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $user = require_auth();
    $pdo = Database::pdo();
    require dirname(__DIR__) . '/src/data/dashboard/groups.data.php';

    $formattedGroups = array_map(static function (array $grp): array {
        $profilePic = trim((string) ($grp['profile_picture'] ?? ''));
        $hasPic = $profilePic !== '' && preg_match('/^https?:\/\//i', $profilePic) === 1;
        return [
            'id' => (string) ($grp['group_jid'] ?? ''),
            'group_jid' => (string) ($grp['group_jid'] ?? ''),
            'subject' => (string) ($grp['subject'] ?? 'Unnamed Group'),
            'participants_count' => (int) ($grp['participants_count'] ?? 0),
            'is_admin' => !empty($grp['is_admin']),
            'announce' => !empty($grp['announce']),
            'description' => (string) ($grp['description'] ?? ''),
            'profile_picture' => $hasPic ? $profilePic : null,
        ];
    }, $groups);

    json_response([
        'ok' => true,
        'groups' => $formattedGroups,
        'total' => $groupsTotal,
        'page' => $groupsPage,
        'total_pages' => $groupsTotalPages,
        'offset' => $groupsOffset,
        'per_page' => $groupsPerPage,
        'q' => $groupsSearch,
    ]);
}

if ($page === 'bot-activity-list' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $user = require_auth();
    $ctx = DashboardContext::forUser($user);
    if (!$ctx['isPersonalMode']) {
        json_response(['ok' => false, 'error' => 'Personal Assistant is off in this workspace mode.'], 403);
    }
    $pdo = Database::pdo();
    require dirname(__DIR__) . '/src/data/dashboard/bot-activity.data.php';

    $activityEventLabels = [
        'bot_reply' => 'Bot Reply',
        'tool_call' => 'Tool Action',
    ];
    $formattedLogs = array_map(static function (array $log) use ($activityEventLabels, $user): array {
        $eventType = (string) ($log['event_type'] ?? '');
        $durationMs = isset($log['duration_ms']) && $log['duration_ms'] !== null ? (int) $log['duration_ms'] : null;
        $status = (string) ($log['status'] ?? 'ok');
        return [
            'id' => (int) ($log['id'] ?? 0),
            'created_at_display' => format_user_time($log['created_at'] ?? '', 'M j, Y H:i:s T', $user),
            'event_type' => $eventType,
            'event_label' => $activityEventLabels[$eventType] ?? $eventType,
            'summary' => (string) ($log['summary'] ?? ''),
            'duration_ms' => $durationMs,
            'status' => $status,
            'status_label' => ucfirst($status),
        ];
    }, $activityLogs);

    json_response([
        'ok' => true,
        'logs' => $formattedLogs,
        'total' => $activityTotal,
        'page' => $activityPage,
        'per_page' => $activityPerPage,
        'total_pages' => $activityTotalPages,
        'status' => $activityStatusFilter,
        'event' => $activityEventFilter,
        'q' => $activitySearch,
        'table_missing' => $activityTableMissing,
        'event_types' => array_map(static fn (string $t): array => [
            'value' => $t,
            'label' => $activityEventLabels[$t] ?? $t,
        ], $activityEventTypes),
        'stats' => [
            'last_24h' => $activityLast24hCount,
            'errors' => $activityErrorCount,
            'avg_tool_ms' => $activityAvgToolMs,
            'slowest_ms' => $activitySlowestMs,
        ],
    ]);
}

if ($page === 'custom-tool-save' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $userId = (int) $user['id'];
    $pdo = Database::pdo();
    $agentMode = resolve_user_active_agent_mode($userId, $pdo);

    $toolId = (int) ($_POST['tool_id'] ?? 0);
    $rawSlug = strtolower(trim((string) ($_POST['tool_slug'] ?? '')));
    $toolSlug = preg_replace('/[^a-z0-9_]/', '_', $rawSlug);
    $displayName = trim((string) ($_POST['display_name'] ?? ''));
    $category = trim((string) ($_POST['category'] ?? 'rest_api'));
    if (!in_array($category, ['rest_api', 'shared_env_api', 'webhook'], true)) {
        if ($category === 'builtin') {
            $errMsg = 'Built-in tools have been removed; use rest_api, shared_env_api, or webhook.';
            if (index_is_ajax()) {
                json_response(['ok' => false, 'error' => $errMsg], 400);
            }
            flash('error', $errMsg);
            redirect_to('index.php?page=tools');
        }
        $category = 'rest_api';
    }
    $description = trim((string) ($_POST['description'] ?? ''));

    if ($toolSlug === '' || $displayName === '' || $description === '') {
        respond_action(false, 'Tool identifier, display title, and AI prompt description are required.', 'index.php?page=tools', [], 422);
    }

    // Compile parameters schema from builder inputs or JSON
    $props = [];
    $req = [];
    $pNames = $_POST['param_names'] ?? $_POST['param_name'] ?? [];
    $pTypes = $_POST['param_types'] ?? $_POST['param_type'] ?? [];
    $pDescs = $_POST['param_descriptions'] ?? $_POST['param_desc'] ?? [];
    $pReqs = (array) ($_POST['param_requireds'] ?? $_POST['param_required'] ?? []);

    if (!empty($pNames) && is_array($pNames)) {
        foreach ($pNames as $idx => $pName) {
            $pName = trim((string) $pName);
            if ($pName === '') continue;
            $pType = strtoupper(trim((string) ($pTypes[$idx] ?? 'STRING')));
            $pDesc = trim((string) ($pDescs[$idx] ?? ''));
            $isReq = !empty($pReqs[$idx]) || in_array($pName, $pReqs, true) || in_array((string) $idx, $pReqs, true);
            $props[$pName] = [
                'type' => in_array($pType, ['STRING', 'NUMBER', 'INTEGER', 'BOOLEAN', 'OBJECT', 'ARRAY'], true) ? $pType : 'STRING',
                'description' => $pDesc
            ];
            if ($isReq) {
                $req[] = $pName;
            }
        }
    }
    $parametersSchema = [
        'type' => 'OBJECT',
        'properties' => (object) $props,
        'required' => array_values(array_unique($req))
    ];

    // Compile Execution Config by Category
    $executionConfig = [];
    if ($category === 'rest_api') {
        $executionConfig = [
            'url' => trim((string) ($_POST['rest_url'] ?? '')),
            'method' => strtoupper(trim((string) ($_POST['rest_method'] ?? 'GET'))),
            'headers' => ['Accept' => 'application/json'],
            'timeout_ms' => max(1000, min(30000, (int) ($_POST['rest_timeout_ms'] ?? 5000))),
            'response_path' => trim((string) ($_POST['rest_response_path'] ?? ''))
        ];

        // Process custom headers (JSON string or associative array)
        $rawHeaders = $_POST['headers_json'] ?? $_POST['rest_headers'] ?? null;
        if (!empty($rawHeaders)) {
            $parsedHeaders = is_string($rawHeaders) ? json_decode($rawHeaders, true) : $rawHeaders;
            if (is_array($parsedHeaders)) {
                $executionConfig['headers'] = array_merge($executionConfig['headers'], $parsedHeaders);
            }
        }

        // Process Authorization / API Key header
        if (!empty($_POST['rest_auth_header'])) {
            $authVal = trim((string) $_POST['rest_auth_header']);
            if (str_starts_with($authVal, 'wa_live_') || str_starts_with($authVal, 'wa_test_')) {
                $executionConfig['headers']['X-API-Key'] = $authVal;
            } else {
                $executionConfig['headers']['Authorization'] = $authVal;
            }
        }

        // Process Request Body Template (JSON string or array)
        $rawBodyTemplate = $_POST['body_template'] ?? $_POST['rest_body_template'] ?? null;
        if (!empty($rawBodyTemplate)) {
            if (is_string($rawBodyTemplate)) {
                $decoded = json_decode($rawBodyTemplate, true);
                $executionConfig['body_template'] = (json_last_error() === JSON_ERROR_NONE) ? $decoded : $rawBodyTemplate;
            } elseif (is_array($rawBodyTemplate)) {
                $executionConfig['body_template'] = $rawBodyTemplate;
            }
        }

        // Ensure Content-Type is set for write requests
        if (in_array($executionConfig['method'], ['POST', 'PUT', 'PATCH'], true) && !isset($executionConfig['headers']['Content-Type'])) {
            $executionConfig['headers']['Content-Type'] = 'application/json';
        }
    } elseif ($category === 'shared_env_api') {
        $executionConfig = [
            'active_env' => 'production',
            'base_url' => trim((string) ($_POST['shared_live_url'] ?? '')),
            'bearer_token' => trim((string) ($_POST['shared_live_token'] ?? '')),
            'timeout_ms' => max(1000, min(30000, (int) ($_POST['shared_timeout_ms'] ?? 8000)))
        ];
    } elseif ($category === 'webhook') {
        $executionConfig = [
            'target_url' => trim((string) ($_POST['webhook_url'] ?? '')),
            'timeout_ms' => max(1000, min(30000, (int) ($_POST['webhook_timeout_ms'] ?? 5000)))
        ];
    }

    // SEC-01: Validate target URLs against SSRF before persisting to database
    try {
        if ($category === 'rest_api') {
            $sampleUrl = (string) preg_replace('/\{[^}]+\}/', 'test', $executionConfig['url'] ?? '');
            if ($sampleUrl !== '') {
                assert_safe_outbound_url($sampleUrl);
            }
        } elseif ($category === 'webhook') {
            if (!empty($executionConfig['target_url'])) {
                assert_safe_outbound_url($executionConfig['target_url'], true);
            }
        } elseif ($category === 'shared_env_api') {
            if (!empty($executionConfig['base_url'])) {
                assert_safe_outbound_url($executionConfig['base_url']);
            }
        }
    } catch (InvalidArgumentException $e) {
        flash('error', 'Security constraint failed: ' . $e->getMessage());
        redirect_to('index.php?page=tools');
    }

    $existingConfig = null;
    if ($toolId > 0) {
        $existingStmt = $pdo->prepare('SELECT execution_config FROM ai_custom_tools WHERE id = ? AND user_id = ? AND agent_mode = ? LIMIT 1');
        $existingStmt->execute([$toolId, $userId, $agentMode]);
        $existingRow = $existingStmt->fetch();
        if ($existingRow && !empty($existingRow['execution_config'])) {
            $decodedExisting = json_decode((string) $existingRow['execution_config'], true);
            if (is_array($decodedExisting)) {
                $existingConfig = $decodedExisting;
                if (empty($executionConfig['body_template']) && !empty($decodedExisting['body_template'])) {
                    $executionConfig['body_template'] = $decodedExisting['body_template'];
                }
            }
        }
    }

    $executionConfig = encrypt_execution_config_secrets($executionConfig, $existingConfig);

    $rbacRoles = isset($_POST['roles']) && is_array($_POST['roles']) ? $_POST['roles'] : ['guest', 'customer', 'admin'];
    $isActive = isset($_POST['is_active']) ? 1 : 0;

    if (is_reserved_system_tool_slug($toolSlug)) {
        $errMsg = "Tool slug '{$toolSlug}' is reserved for a system tool.";
        if (index_is_ajax()) {
            json_response(['ok' => false, 'error' => $errMsg], 422);
        }
        flash('error', $errMsg);
        redirect_to('index.php?page=tools');
    }

    if (!is_tool_definition_allowed_for_mode($category, $executionConfig, $toolSlug, $agentMode)) {
        $errMsg = "Tool '{$toolSlug}' is not permitted in {$agentMode} mode.";
        if (index_is_ajax()) {
            json_response(['ok' => false, 'error' => $errMsg], 403);
        }
        flash('error', $errMsg);
        redirect_to('index.php?page=tools');
    }

    $isAjax = index_is_ajax();

    if ($toolId > 0) {
        $stmt = $pdo->prepare(
            'UPDATE ai_custom_tools 
             SET tool_slug = ?, display_name = ?, category = ?, description = ?, parameters_schema = ?, execution_config = ?, rbac_roles = ?, is_active = ?
             WHERE id = ? AND user_id = ? AND agent_mode = ?'
        );
        $stmt->execute([
            $toolSlug, $displayName, $category, $description,
            json_encode($parametersSchema, JSON_UNESCAPED_SLASHES),
            json_encode($executionConfig, JSON_UNESCAPED_SLASHES),
            json_encode(array_values($rbacRoles)),
            $isActive,
            $toolId,
            $userId,
            $agentMode
        ]);
        $flashMsg = 'Custom Tool "' . $displayName . '" updated successfully.';
        if (!$isAjax) {
            flash('success', $flashMsg);
        }
    } else {
        $stmt = $pdo->prepare(
            'INSERT INTO ai_custom_tools 
             (user_id, agent_mode, tool_slug, display_name, category, description, parameters_schema, execution_config, rbac_roles, is_active)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
             display_name = VALUES(display_name),
             category = VALUES(category),
             description = VALUES(description),
             parameters_schema = VALUES(parameters_schema),
             execution_config = VALUES(execution_config),
             rbac_roles = VALUES(rbac_roles),
             is_active = VALUES(is_active)'
        );
        $stmt->execute([
            $userId, $agentMode, $toolSlug, $displayName, $category, $description,
            json_encode($parametersSchema, JSON_UNESCAPED_SLASHES),
            json_encode($executionConfig, JSON_UNESCAPED_SLASHES),
            json_encode(array_values($rbacRoles)),
            $isActive
        ]);
        $flashMsg = 'Custom Tool "' . $displayName . '" registered and active.';
        if (!$isAjax) {
            flash('success', $flashMsg);
        }
    }

    if ($isAjax) {
        $fetchStmt = $pdo->prepare('SELECT * FROM ai_custom_tools WHERE tool_slug = ? AND user_id = ? AND agent_mode = ? LIMIT 1');
        $fetchStmt->execute([$toolSlug, $userId, $agentMode]);
        $savedTool = $fetchStmt->fetch(PDO::FETCH_ASSOC);
        if ($savedTool) {
            $savedTool['parameters_schema'] = json_decode($savedTool['parameters_schema'] ?? '{}', true);
            $decodedSavedExec = json_decode($savedTool['execution_config'] ?? '{}', true);
            $savedTool['execution_config'] = is_array($decodedSavedExec) ? mask_execution_config_secrets($decodedSavedExec) : [];
            $savedTool['rbac_roles'] = json_decode($savedTool['rbac_roles'] ?? '[]', true);
        }
        json_response([
            'ok' => true,
            'tool' => $savedTool,
            'message' => $flashMsg
        ]);
    }

    redirect_to('index.php?page=tools');
}

if ($page === 'custom-tools-list' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $user = require_auth();
    $userId = (int) $user['id'];
    $agentMode = resolve_user_active_agent_mode($userId);
    $stmt = Database::pdo()->prepare('SELECT * FROM ai_custom_tools WHERE user_id = ? AND agent_mode = ? ORDER BY id ASC');
    $stmt->execute([$userId, $agentMode]);
    $tools = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($tools as &$t) {
        $t['parameters_schema'] = !empty($t['parameters_schema']) ? json_decode((string) $t['parameters_schema'], true) : [];
        $rawExec = !empty($t['execution_config']) ? json_decode((string) $t['execution_config'], true) : [];
        $t['execution_config'] = is_array($rawExec) ? mask_execution_config_secrets($rawExec) : [];
        $t['rbac_roles'] = !empty($t['rbac_roles']) ? json_decode((string) $t['rbac_roles'], true) : ['guest', 'customer', 'admin'];
    }
    unset($t);
    json_response(['ok' => true, 'tools' => $tools]);
}

if ($page === 'custom-tool-toggle' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $userId = (int) $user['id'];
    $agentMode = resolve_user_active_agent_mode($userId);
    $input = request_json();
    $toolId = (int) ($input['id'] ?? $_POST['id'] ?? 0);

    $stmt = Database::pdo()->prepare('UPDATE ai_custom_tools SET is_active = 1 - is_active WHERE id = ? AND user_id = ? AND agent_mode = ?');
    $stmt->execute([$toolId, $userId, $agentMode]);

    $stmtStatus = Database::pdo()->prepare('SELECT is_active, display_name FROM ai_custom_tools WHERE id = ? AND user_id = ? AND agent_mode = ?');
    $stmtStatus->execute([$toolId, $userId, $agentMode]);
    $row = $stmtStatus->fetch(PDO::FETCH_ASSOC);
    $isActive = (int) ($row['is_active'] ?? 0);
    $displayName = $row['display_name'] ?? 'Tool';

    $isAjax = index_is_ajax();

    if ($isAjax) {
        json_response([
            'ok' => true,
            'is_active' => $isActive,
            'message' => $isActive ? "Tool \"{$displayName}\" is now active." : "Tool \"{$displayName}\" has been deactivated."
        ]);
    }

    flash('success', 'Tool activation status updated.');
    redirect_to('index.php?page=tools');
}

if ($page === 'custom-tool-delete' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $userId = (int) $user['id'];
    $pdo = Database::pdo();

    $input = request_json();
    $rawIds = $input['ids'] ?? $_POST['ids'] ?? $_POST['id'] ?? [];
    if (is_string($rawIds)) {
        $rawIds = explode(',', $rawIds);
    }
    $ids = array_values(array_filter(array_map('intval', (array) $rawIds), fn($id) => $id > 0));

    if (empty($ids)) {
        $singleId = (int) ($input['id'] ?? $_POST['id'] ?? 0);
        if ($singleId > 0) {
            $ids = [$singleId];
        }
    }

    if (!empty($ids)) {
        $agentMode = resolve_user_active_agent_mode($userId, $pdo);
        $inClause = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("DELETE FROM ai_custom_tools WHERE id IN ($inClause) AND user_id = ? AND agent_mode = ?");
        $params = array_merge($ids, [$userId, $agentMode]);
        $stmt->execute($params);
    }

    $isAjax = index_is_ajax();

    $count = count($ids);
    $msg = $count === 1 ? 'Tool removed from account catalog.' : "Successfully deleted $count tools.";

    if ($isAjax) {
        json_response(['ok' => true, 'deleted_ids' => $ids, 'message' => $msg]);
    }

    flash('success', $msg);
    redirect_to('index.php?page=tools');
}

// Export custom tools to ZIP
if ($page === 'custom-tools-export' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $userId = (int) $user['id'];

    $rawIds = $_POST['tool_ids'] ?? [];
    if (is_string($rawIds)) {
        $rawIds = array_filter(array_map('trim', explode(',', $rawIds)));
    }
    $toolIds = array_values(array_filter(array_map('intval', (array) $rawIds), fn($id) => $id > 0));

    try {
        $exportResult = ToolsPackageService::exportToolsZip($userId, $toolIds);
        $zipPath = $exportResult['path'];
        $downloadFilename = $exportResult['filename'];

        if (!file_exists($zipPath)) {
            throw new RuntimeException('Generated export archive file was not found.');
        }

        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $downloadFilename . '"');
        header('Content-Length: ' . filesize($zipPath));
        header('Pragma: no-cache');
        header('Expires: 0');
        header('Cache-Control: must-revalidate, post-check=0, pre-check=0');

        // Flush any preceding output buffers
        while (ob_get_level()) {
            ob_end_clean();
        }

        readfile($zipPath);
        @unlink($zipPath);
        exit;
    } catch (Throwable $e) {
        flash('error', 'Export failed: ' . $e->getMessage());
        redirect_to('index.php?page=tools');
    }
}

// Inspect uploaded tools ZIP package (Stage 1 AJAX)
if ($page === 'custom-tools-import-inspect' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $userId = (int) $user['id'];

    if (!isset($_FILES['tools_zip']) || $_FILES['tools_zip']['error'] !== UPLOAD_ERR_OK) {
        json_response([
            'ok' => false,
            'error' => 'Please upload a valid ZIP package file.'
        ], 400);
    }

    $tmpPath = (string) $_FILES['tools_zip']['tmp_name'];

    try {
        $inspection = ToolsPackageService::inspectToolsZip($tmpPath, $userId);
        $importToken = bin2hex(random_bytes(16));

        $_SESSION['tools_import_staging'] = [
            'token' => $importToken,
            'tools' => $inspection['tools'],
            'created_at' => time(),
        ];

        json_response([
            'ok' => true,
            'import_token' => $importToken,
            'tools' => $inspection['tools'],
            'summary' => $inspection['summary'],
        ]);
    } catch (Throwable $e) {
        json_response([
            'ok' => false,
            'error' => $e->getMessage(),
        ], 400);
    }
}

// Commit selected tools from inspected package (Stage 2 AJAX)
if ($page === 'custom-tools-import-commit' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $userId = (int) $user['id'];

    $input = request_json();
    $importToken = trim((string) ($input['import_token'] ?? $_POST['import_token'] ?? ''));
    $selectedSlugs = (array) ($input['selected_slugs'] ?? $_POST['selected_slugs'] ?? []);
    $overwrite = !empty($input['overwrite_existing'] ?? $_POST['overwrite_existing'] ?? 1);

    $staging = $_SESSION['tools_import_staging'] ?? null;
    if (!$staging || !isset($staging['token']) || !hash_equals((string) $staging['token'], $importToken)) {
        json_response([
            'ok' => false,
            'error' => 'Import session expired or invalid. Please upload the ZIP package again.'
        ], 400);
    }

    if (empty($selectedSlugs)) {
        json_response([
            'ok' => false,
            'error' => 'Please select at least one tool to import.'
        ], 400);
    }

    $stagedTools = (array) ($staging['tools'] ?? []);
    $selectedSlugMap = array_flip(array_map('strtolower', array_map('strval', $selectedSlugs)));

    $toolsToImport = [];
    foreach ($stagedTools as $st) {
        $slug = strtolower((string) ($st['tool_slug'] ?? ''));
        if (isset($selectedSlugMap[$slug])) {
            $toolsToImport[] = $st;
        }
    }

    if (empty($toolsToImport)) {
        json_response([
            'ok' => false,
            'error' => 'None of the selected tools matched the verified package definitions.'
        ], 400);
    }

    try {
        $commitResult = ToolsPackageService::commitImportedTools($userId, $toolsToImport, $overwrite);
        unset($_SESSION['tools_import_staging']);

        flash('success', "Import complete: {$commitResult['imported_count']} tools imported ({$commitResult['new_count']} new, {$commitResult['updated_count']} updated).");

        json_response([
            'ok' => true,
            'imported_count' => $commitResult['imported_count'],
            'new_count' => $commitResult['new_count'],
            'updated_count' => $commitResult['updated_count'],
            'message' => "Successfully imported {$commitResult['imported_count']} tool(s)."
        ]);
    } catch (Throwable $e) {
        json_response([
            'ok' => false,
            'error' => $e->getMessage()
        ], 500);
    }
}

if ($page === 'app-store-install' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $userId = (int) $user['id'];
    $pdo = Database::pdo();
    $agentMode = resolve_user_active_agent_mode($userId, $pdo);
    $presetSlug = trim((string) ($_POST['preset_slug'] ?? ''));

    require_once dirname(__DIR__) . '/src/data/dashboard/app-store.data.php';

    $chosenPreset = null;
    foreach ($appStorePresets as $p) {
        if ($p['slug'] === $presetSlug) {
            $chosenPreset = $p;
            break;
        }
    }

    if (!$chosenPreset || !app_store_preset_allowed_for_mode($chosenPreset, $agentMode)) {
        flash('error', 'Preset is not available for the active assistant mode.');
        redirect_to('index.php?page=app-store');
    }

    // Convert parameters array to Gemini Schema format
    $properties = [];
    $required = [];
    foreach ($chosenPreset['parameters'] as $param) {
        $properties[$param['name']] = [
            'type' => strtolower($param['type'] ?? 'string'),
            'description' => $param['description'] ?? ''
        ];
        if (!empty($param['required'])) {
            $required[] = $param['name'];
        }
    }
    $parametersSchema = [
        'type' => 'OBJECT',
        'properties' => $properties,
        'required' => $required
    ];

    $stmt = $pdo->prepare(
        'INSERT INTO ai_custom_tools 
         (user_id, agent_mode, tool_slug, display_name, category, description, parameters_schema, execution_config, rbac_roles, is_active)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
         ON DUPLICATE KEY UPDATE
         display_name = VALUES(display_name),
         category = VALUES(category),
         description = VALUES(description),
         parameters_schema = VALUES(parameters_schema),
         execution_config = VALUES(execution_config),
         rbac_roles = VALUES(rbac_roles),
         is_active = 1'
    );
    $stmt->execute([
        $userId,
        $agentMode,
        $chosenPreset['slug'],
        $chosenPreset['title'],
        $chosenPreset['category'],
        $chosenPreset['description'],
        json_encode($parametersSchema, JSON_UNESCAPED_SLASHES),
        json_encode($chosenPreset['execution_config'], JSON_UNESCAPED_SLASHES),
        json_encode($chosenPreset['rbac_roles'])
    ]);

    $returnTo = !empty($_POST['return_to']) ? (string) $_POST['return_to'] : 'index.php?page=app-store';
    respond_action(true, 'Tool "' . $chosenPreset['title'] . '" installed and activated successfully!', $returnTo);
}

if ($page === 'app-store-uninstall' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $userId = (int) $user['id'];
    $pdo = Database::pdo();
    $toolSlug = trim((string) ($_POST['tool_slug'] ?? ''));

    $stmt = $pdo->prepare('DELETE FROM ai_custom_tools WHERE user_id = ? AND tool_slug = ?');
    $stmt->execute([$userId, $toolSlug]);

    $returnTo = !empty($_POST['return_to']) ? (string) $_POST['return_to'] : 'index.php?page=app-store';
    respond_action(true, 'Tool uninstalled from your dashboard.', $returnTo);
}

if ($page === 'ai-tools-config-save' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $userId = (int) $user['id'];
    $pdo = Database::pdo();

    $stmt = $pdo->prepare('SELECT tools_config FROM ai_agent_settings WHERE user_id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $existing = json_decode((string) ($stmt->fetchColumn() ?: '{}'), true) ?: [];

    $rawPhones = trim((string) ($_POST['admin_phones'] ?? ''));
    $adminPhones = array_values(array_filter(array_map('trim', explode(',', $rawPhones))));

    $existing['admin_phones'] = $adminPhones;

    $updateStmt = $pdo->prepare('UPDATE ai_agent_settings SET tools_config = ? WHERE user_id = ?');
    $updateStmt->execute([json_encode($existing, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), $userId]);

    $isAjax = index_is_ajax();

    if ($isAjax) {
        json_response([
            'ok' => true,
            'message' => 'Admin whitelisted phone numbers saved successfully.',
            'admin_phones' => $adminPhones
        ]);
    }

    flash('success', 'Admin whitelisted phone numbers saved successfully.');
    redirect_to('index.php?page=tools');
}

if ($page === 'session-auto-sleep' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $isAjax = index_is_ajax(false);
    $enabled = isset($_POST['auto_sleep_enabled']) ? 1 : 0;
    $rawTimeout = (int) ($_POST['auto_sleep_timeout_seconds'] ?? 60);
    $timeout = max(15, min(86400, $rawTimeout));

    $stmt = Database::pdo()->prepare(
        'UPDATE whatsapp_sessions
         SET auto_sleep_enabled = ?, auto_sleep_timeout_seconds = ?, updated_at = NOW()
         WHERE user_id = ?'
    );
    $stmt->execute([$enabled, $timeout, (int) $user['id']]);

    if (!$enabled) {
        $wakeStmt = Database::pdo()->prepare(
            'UPDATE whatsapp_sessions
             SET sleeping = 0, updated_at = NOW()
             WHERE user_id = ?'
        );
        $wakeStmt->execute([(int) $user['id']]);
    }

    try {
        worker_request('POST', "sessions/{$user['id']}/auto-sleep", [
            'auto_sleep_enabled' => (bool) $enabled,
            'auto_sleep_timeout_seconds' => $timeout,
        ], 5);
        if (!$enabled) {
            worker_request('POST', "sessions/{$user['id']}/wake", [], 5);
        }
    } catch (\Throwable $e) {}

    if ($isAjax) {
        json_response([
            'ok' => true,
            'message' => 'Auto-Sleep settings updated successfully.',
            'auto_sleep_enabled' => (bool) $enabled,
            'auto_sleep_timeout_seconds' => $timeout,
        ]);
    }
    flash('success', 'Auto-Sleep settings updated successfully.');
    $returnTo = ($_POST['return_to'] ?? '') === 'settings' ? 'settings' : 'device';
    redirect_to("index.php?page={$returnTo}");
}

function apply_storage_driver_change(int $userId, string $driver): array
{
    $normalized = ($driver === 'persistent_disk') ? 'persistent_disk' : 'database_encrypted';
    $res = worker_request('POST', "sessions/{$userId}/storage-driver", [
        'storage_driver' => $normalized,
    ], 5);

    if (!is_array($res) || empty($res['ok'])) {
        $msg = is_array($res) && !empty($res['error'])
            ? (string) $res['error']
            : 'Worker failed to apply storage driver change.';
        throw new \RuntimeException($msg);
    }

    return $res;
}

if ($page === 'settings-storage-driver' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $isAjax = index_is_ajax(false);
    $rawDriver = trim((string) ($_POST['storage_driver'] ?? 'database_encrypted'));
    $driver = ($rawDriver === 'persistent_disk') ? 'persistent_disk' : 'database_encrypted';

    try {
        $res = apply_storage_driver_change((int) $user['id'], $driver);
        $driverName = $driver === 'persistent_disk' ? 'Persistent Disk' : 'Encrypted Database';
        $warning = !empty($res['warning']) ? (string) $res['warning'] : null;
        $msg = $warning !== null
            ? "Storage driver updated to {$driverName}. Warning: {$warning}"
            : "Session memory storage driver updated to {$driverName}.";
        if ($isAjax) {
            $keysStmt = Database::pdo()->prepare('SELECT COUNT(*) FROM whatsapp_auth_keys WHERE user_id = ?');
            $keysStmt->execute([(int) $user['id']]);
            $storedKeyCount = (int) $keysStmt->fetchColumn();
            json_response([
                'ok' => true,
                'message' => $msg,
                'warning' => $warning,
                'storage_driver' => $driver,
                'driver_label' => $driverName,
                'badge_label' => $driver === 'database_encrypted' ? 'Database' : 'Disk',
                'stored_key_count' => $storedKeyCount,
            ]);
        }
        if ($warning !== null) {
            flash('warning', $msg);
        } else {
            flash('success', $msg);
        }
    } catch (\Throwable $e) {
        if ($isAjax) {
            json_response(['ok' => false, 'error' => 'Failed to update storage driver: ' . $e->getMessage()], 500);
        }
        flash('error', 'Failed to update storage driver: ' . $e->getMessage());
    }

    redirect_to('index.php?page=settings');
}

if ($page === 'settings-profile' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $isAjax = index_is_ajax(false);
    $pdo = Database::pdo();
    Profile::ensureColumn($pdo);
    $name = trim((string) ($_POST['name'] ?? ''));
    if ($name === '' || mb_strlen($name) > 80) {
        if ($isAjax) {
            json_response(['ok' => false, 'error' => 'Please enter a display name (80 characters max).'], 422);
        }
        flash('error', 'Please enter a display name (80 characters max).');
        redirect_to('index.php?page=settings');
    }
    try {
        $avatarResult = null;
        if (!empty($_POST['remove_photo'])) {
            $pdo->prepare('UPDATE users SET name = ?, avatar_data = NULL WHERE id = ?')->execute([$name, (int) $user['id']]);
            $avatarResult = '';
        } elseif (!empty($_POST['photo_data'])) {
            // Browser-canvas cropped 256px JPEG (works without GD/Imagick);
            // fully re-validated + metadata-stripped server-side.
            $avatar = Profile::processClientData((string) $_POST['photo_data']);
            $pdo->prepare('UPDATE users SET name = ?, avatar_data = ? WHERE id = ?')->execute([$name, $avatar, (int) $user['id']]);
            $avatarResult = Profile::avatarDataUri(['avatar_data' => $avatar]);
        } elseif (!empty($_FILES['photo']) && ($_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $avatar = Profile::processUpload($_FILES['photo']);
            $pdo->prepare('UPDATE users SET name = ?, avatar_data = ? WHERE id = ?')->execute([$name, $avatar, (int) $user['id']]);
            $avatarResult = Profile::avatarDataUri(['avatar_data' => $avatar]);
        } else {
            $pdo->prepare('UPDATE users SET name = ? WHERE id = ?')->execute([$name, (int) $user['id']]);
        }
        if ($isAjax) {
            if ($avatarResult === null) {
                $avStmt = $pdo->prepare('SELECT avatar_data FROM users WHERE id = ? LIMIT 1');
                $avStmt->execute([(int) $user['id']]);
                $avatarResult = Profile::avatarDataUri(['avatar_data' => (string) ($avStmt->fetchColumn() ?: '')]);
            }
            $parts = preg_split('/\s+/', $name) ?: [];
            $initials = strtoupper(substr($parts[0] ?? 'A', 0, 1) . substr($parts[1] ?? 'D', 0, 1));
            json_response([
                'ok' => true,
                'message' => 'Profile updated.',
                'profile' => [
                    'name' => $name,
                    'initials' => $initials,
                    'avatar_data' => $avatarResult,
                    'has_avatar' => $avatarResult !== '',
                ],
            ]);
        }
        flash('success', 'Profile updated.');
    } catch (Throwable $e) {
        if ($isAjax) {
            json_response(['ok' => false, 'error' => $e->getMessage()], 422);
        }
        flash('error', $e->getMessage());
    }
    redirect_to('index.php?page=settings');
}

if ($page === 'settings-timezone' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $isAjax = index_is_ajax(false);
    $tz = trim((string) ($_POST['timezone'] ?? 'Asia/Kolkata'));
    if (!Timezone::isValid($tz)) {
        $tz = 'Asia/Kolkata';
    }
    $pdo = Database::pdo();
    ensure_user_timezone_column($pdo);
    Timezone::save((int) $user['id'], $tz);
    $msg = "Timezone updated to {$tz}. All timestamps now show in your local time.";
    if ($isAjax) {
        json_response([
            'ok' => true,
            'message' => $msg,
            'timezone' => $tz,
        ]);
    }
    flash('success', $msg);
    redirect_to('index.php?page=settings');
}

if ($page === 'settings-reply-language' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $isAjax = index_is_ajax(false);
    $replyLanguage = I18n::normalizeReplyLanguage((string) ($_POST['reply_language'] ?? 'auto'));
    $pdo = Database::pdo();
    I18n::ensureReplyLanguageColumn($pdo);
    $pdo->prepare(
        'INSERT INTO ai_agent_settings (user_id, reply_language) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE reply_language = VALUES(reply_language)'
    )->execute([(int) $user['id'], $replyLanguage]);
    $msg = 'AI reply language updated to ' . I18n::REPLY_LANGUAGE_OPTIONS[$replyLanguage] . '.';
    if ($isAjax) {
        json_response(['ok' => true, 'message' => $msg, 'reply_language' => $replyLanguage]);
    }
    flash('success', $msg);
    redirect_to('index.php?page=settings');
}

if ($page === 'settings-timezone-auto' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $tz = trim((string) ($_POST['timezone'] ?? ''));
    $pdo = Database::pdo();
    ensure_user_timezone_column($pdo);
    if (empty($user['timezone_set'])) {
        Timezone::save((int) $user['id'], $tz, onlyIfUnset: true);
    }
    json_response(['ok' => true, 'timezone' => user_timezone($user)]);
}


// CRM (Phase 1): opt-in per tenant. Every CRM route checks the toggle
// first; disabled tenants get no CRM data and no sidebar section.
if ($page === 'settings-crm' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    try {
        CrmSettings::setEnabled(Database::pdo(), (int) $user['id'], !empty($_POST['crm_enabled']));
        flash('success', !empty($_POST['crm_enabled']) ? 'CRM mode on. Personal Assistant is off; REST API stays on.' : 'CRM mode off. REST API stays on.');
    } catch (Throwable $e) {
        flash('error', $e->getMessage());
    }
    redirect_to('index.php?page=settings');
}

if (in_array($page, ['crm-team-list', 'crm-team-invite', 'crm-team-role', 'crm-team-status', 'crm-team-remove', 'crm-team-switch'], true)) {
    $user = require_auth();
    $pdo = Database::pdo();
    $actorUserId = (int) $user['id'];
    $teamRepo = new CrmTeamRepository($pdo);
    $isTeamAjax = index_is_ajax(false);

    if ($page === 'crm-team-switch' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf();
        $targetTenantId = (int) ($_POST['tenant_user_id'] ?? 0);
        $workspaces = $teamRepo->accessibleWorkspaces($actorUserId, (string) ($user['email'] ?? ''));
        $allowed = false;
        foreach ($workspaces as $ws) {
            if ((int) $ws['tenant_user_id'] === $targetTenantId) {
                $allowed = true;
                break;
            }
        }
        $destPage = in_array((string) ($_POST['redirect'] ?? 'crm'), ['crm', 'crm-team', 'crm-deals', 'crm-tasks', 'crm-campaigns', 'crm-reports'], true) ? (string) $_POST['redirect'] : 'crm';
        $dest = 'index.php?page=' . $destPage;
        if (!$allowed) {
            if ($isTeamAjax) {
                json_response(['ok' => false, 'error' => 'You do not have access to that workspace.'], 403);
            }
            flash('error', 'You do not have access to that workspace.');
            redirect_to('index.php?page=crm');
        }
        $_SESSION['crm_tenant_user_id'] = $targetTenantId;
        if ($isTeamAjax) {
            json_response(['ok' => true, 'tenant_user_id' => $targetTenantId, 'redirect' => base_url($dest)]);
        }
        redirect_to($dest);
    }

    $crmCtx = CrmTeamRepository::resolveFromSession($pdo, $user, $_SESSION);
    if (!CrmSettings::gateAllows($crmCtx !== null)) {
        if ($page === 'crm-team-list' || $isTeamAjax) {
            json_response(['ok' => false, 'error' => 'CRM is turned off.'], 403);
        }
        flash('info', 'CRM is off in this workspace mode.');
        redirect_to('index.php?page=settings');
    }
    $tenantUserId = (int) $crmCtx['tenant_user_id'];
    $crmRole = (string) $crmCtx['role'];

    if ($page === 'crm-team-list' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        if (!CrmPermissions::canViewTeam($crmRole)) {
            json_response(['ok' => false, 'error' => 'Only owners and supervisors can view the team roster.'], 403);
        }
        $members = $teamRepo->listMembers($tenantUserId);
        json_response([
            'ok' => true,
            'role' => $crmRole,
            'can_manage' => CrmPermissions::canManageTeam($crmRole),
            'members' => $members,
            'stats' => $teamRepo->stats($tenantUserId),
        ]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        redirect_to('index.php?page=crm-team');
    }
    verify_csrf();
    if (!CrmPermissions::canManageTeam($crmRole)) {
        if ($isTeamAjax) {
            json_response(['ok' => false, 'error' => 'Only workspace owners can manage team members.'], 403);
        }
        flash('error', 'Only workspace owners can manage team members.');
        redirect_to('index.php?page=crm-team');
    }

    try {
        if ($page === 'crm-team-invite') {
            $email = (string) ($_POST['email'] ?? '');
            $role = (string) ($_POST['role'] ?? 'agent');
            $displayName = isset($_POST['display_name']) ? (string) $_POST['display_name'] : null;
            $result = $teamRepo->inviteByEmail($tenantUserId, $actorUserId, $email, $role, $displayName);
            $outcome = $result['outcome'];
            $msg = match ($outcome) {
                'added' => 'Existing user added to the CRM team.',
                'reactivated' => 'Team member reactivated with updated role.',
                'invite_refreshed' => 'Pending invite refreshed with a new 7-day token.',
                default => 'Pending invite created for ' . $result['member']['email'] . '.',
            };
            $inviteUrl = !empty($result['invite_token']) ? base_url('index.php?page=register') : null;
            if ($isTeamAjax) {
                $payload = [
                    'ok' => true,
                    'action' => 'crm-team-invite',
                    'outcome' => $outcome,
                    'message' => $msg,
                    'member' => $result['member'],
                    'members' => $teamRepo->listMembers($tenantUserId),
                    'stats' => $teamRepo->stats($tenantUserId),
                ];
                if ($inviteUrl !== null) {
                    $payload['invite_url'] = $inviteUrl;
                    $payload['invite_token'] = $result['invite_token'];
                }
                json_response($payload);
            }
            flash('success', $msg);
        } elseif ($page === 'crm-team-role') {
            $memberId = (int) ($_POST['member_id'] ?? 0);
            $newRole = (string) ($_POST['role'] ?? '');
            $updated = $teamRepo->updateRole($tenantUserId, $memberId, $newRole);
            if ($updated === null) {
                if ($isTeamAjax) {
                    json_response(['ok' => false, 'error' => 'Team member not found.'], 404);
                }
                flash('error', 'Team member not found.');
            } else {
                $msg = 'Role updated to ' . $updated['role_label'] . '.';
                if ($isTeamAjax) {
                    json_response([
                        'ok' => true,
                        'action' => 'crm-team-role',
                        'message' => $msg,
                        'member' => $updated,
                        'members' => $teamRepo->listMembers($tenantUserId),
                        'stats' => $teamRepo->stats($tenantUserId),
                    ]);
                }
                flash('success', $msg);
            }
        } elseif ($page === 'crm-team-status') {
            $memberId = (int) ($_POST['member_id'] ?? 0);
            $newStatus = (string) ($_POST['status'] ?? '');
            $updated = $teamRepo->setMemberStatus($tenantUserId, $memberId, $newStatus, $actorUserId);
            if ($updated === null) {
                if ($isTeamAjax) {
                    json_response(['ok' => false, 'error' => 'Team member not found.'], 404);
                }
                flash('error', 'Team member not found.');
            } else {
                $msg = $updated['status'] === 'deactivated' ? 'Member deactivated.' : 'Member reactivated.';
                if ($isTeamAjax) {
                    json_response([
                        'ok' => true,
                        'action' => 'crm-team-status',
                        'message' => $msg,
                        'member' => $updated,
                        'members' => $teamRepo->listMembers($tenantUserId),
                        'stats' => $teamRepo->stats($tenantUserId),
                    ]);
                }
                flash('success', $msg);
            }
        } elseif ($page === 'crm-team-remove') {
            $memberId = (int) ($_POST['member_id'] ?? 0);
            $removed = $teamRepo->removeMember($tenantUserId, $memberId, $actorUserId);
            if ($removed === null) {
                if ($isTeamAjax) {
                    json_response(['ok' => false, 'error' => 'Team member not found.'], 404);
                }
                flash('error', 'Team member not found.');
            } else {
                $msg = $removed['status'] === 'pending' ? 'Pending invite revoked.' : 'Member removed from the team.';
                if ($isTeamAjax) {
                    json_response([
                        'ok' => true,
                        'action' => 'crm-team-remove',
                        'message' => $msg,
                        'removed_id' => $memberId,
                        'members' => $teamRepo->listMembers($tenantUserId),
                        'stats' => $teamRepo->stats($tenantUserId),
                    ]);
                }
                flash('success', $msg);
            }
        }
    } catch (Throwable $e) {
        if ($isTeamAjax) {
            if ($e instanceof InvalidArgumentException || ($e instanceof RuntimeException && !($e instanceof PDOException))) {
                json_response(['ok' => false, 'error' => $e->getMessage()], 422);
            }
            error_log('[crm-team] ' . $page . ' failed: ' . $e->getMessage());
            json_response(['ok' => false, 'error' => 'Could not complete that team action.'], 500);
        }
        flash('error', $e->getMessage());
    }
    redirect_to('index.php?page=crm-team');
}

// CRM Phase 3 step 1 endpoints: saved replies, priority, bulk actions
// (Muse half) and deals/tasks (Antigravity half). All tenant + role
// scoped through the resolved CRM workspace context.
if (in_array($page, [
    'crm-saved-replies-list', 'crm-saved-replies-create', 'crm-saved-replies-update', 'crm-saved-replies-delete',
    'crm-priority', 'crm-bulk',
    'crm-deals-list', 'crm-deals-create', 'crm-deals-update', 'crm-deals-stage', 'crm-deals-delete',
    'crm-tasks-list', 'crm-tasks-create', 'crm-tasks-update', 'crm-tasks-status', 'crm-tasks-delete',
    'crm-campaigns-list', 'crm-campaigns-preview', 'crm-campaigns-create', 'crm-campaigns-update',
    'crm-campaigns-start', 'crm-campaigns-pause', 'crm-campaigns-cancel', 'crm-campaigns-delete', 'crm-campaigns-dispatch',
    'crm-round-robin', 'crm-round-robin-assign',
], true)) {
    $user = require_auth();
    $pdo = Database::pdo();
    $crmCtx = CrmTeamRepository::resolveFromSession($pdo, $user, $_SESSION);
    $isCrmAjax = index_is_ajax(false);
    if (!CrmSettings::gateAllows($crmCtx !== null)) {
        if ($isCrmAjax || str_ends_with($page, '-list')) {
            json_response(['ok' => false, 'error' => 'CRM is turned off.'], 403);
        }
        flash('info', 'CRM is off in this workspace mode. Switch to CRM mode in Settings to use the inbox.');
        redirect_to('index.php?page=settings');
    }
    $tenantUserId = (int) $crmCtx['tenant_user_id'];
    $actorUserId = (int) $crmCtx['actor_user_id'];
    $crmRole = (string) $crmCtx['role'];
    $crmRepo = new CrmRepository($pdo);
    $crmTeamRepo = new CrmTeamRepository($pdo);
    $dealsRepo = new CrmDealsRepository($pdo);
    $tasksRepo = new CrmTasksRepository($pdo);
    $campaignsRepo = new CrmCampaignsRepository($pdo);
    $roundRobinRepo = new CrmRoundRobinRepository($pdo);
    $backPage = str_starts_with($page, 'crm-deals') ? 'crm-deals'
        : (str_starts_with($page, 'crm-tasks') ? 'crm-tasks'
        : (str_starts_with($page, 'crm-campaigns') ? 'crm-campaigns'
        : (str_starts_with($page, 'crm-round-robin') ? 'crm-reports' : 'crm')));

    $dealFilters = [
        'search' => trim((string) ($_GET['search'] ?? $_GET['q'] ?? '')),
        'stage' => trim((string) ($_GET['stage'] ?? '')),
        'assignee_user_id' => trim((string) ($_GET['assignee_user_id'] ?? '')),
        'contact_phone' => trim((string) ($_GET['contact_phone'] ?? $_GET['phone'] ?? '')),
    ];
    $taskFilters = [
        'status' => trim((string) ($_GET['status'] ?? '')),
        'priority' => trim((string) ($_GET['priority'] ?? '')),
        'assignee_user_id' => trim((string) ($_GET['assignee_user_id'] ?? '')),
        'deal_id' => trim((string) ($_GET['deal_id'] ?? '')),
        'contact_phone' => trim((string) ($_GET['contact_phone'] ?? $_GET['phone'] ?? '')),
        'search' => trim((string) ($_GET['search'] ?? $_GET['q'] ?? '')),
    ];
    $dealPayload = static function (?array $deal, string $message) use ($dealsRepo, $tenantUserId, $actorUserId, $crmRole, $dealFilters): array {
        $pipeline = $dealsRepo->pipeline($tenantUserId, $actorUserId, $crmRole, $dealFilters);
        return ['ok' => true, 'message' => $message, 'deal' => $deal, 'stages' => $pipeline['stages'], 'summary' => $pipeline['summary']];
    };
    $taskPayload = static function (?array $task, string $message) use ($tasksRepo, $tenantUserId, $actorUserId, $crmRole, $taskFilters): array {
        return [
            'ok' => true, 'message' => $message, 'task' => $task,
            'tasks' => $tasksRepo->listTasks($tenantUserId, $actorUserId, $crmRole, $taskFilters),
            'stats' => $tasksRepo->stats($tenantUserId, $actorUserId, $crmRole),
        ];
    };

    try {
        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            if ($page === 'crm-saved-replies-list') {
                json_response(['ok' => true, 'saved_replies' => $crmRepo->listSavedReplies($tenantUserId, trim((string) ($_GET['q'] ?? '')))]);
            }
            if ($page === 'crm-deals-list') {
                $pipeline = $dealsRepo->pipeline($tenantUserId, $actorUserId, $crmRole, $dealFilters);
                json_response(['ok' => true, 'stages' => $pipeline['stages'], 'summary' => $pipeline['summary']]);
            }
            if ($page === 'crm-tasks-list') {
                json_response([
                    'ok' => true,
                    'tasks' => $tasksRepo->listTasks($tenantUserId, $actorUserId, $crmRole, $taskFilters),
                    'stats' => $tasksRepo->stats($tenantUserId, $actorUserId, $crmRole),
                ]);
            }
            if ($page === 'crm-campaigns-list') {
                json_response(['ok' => true, 'campaigns' => $campaignsRepo->listCampaigns($tenantUserId, $crmRole)]);
            }
            redirect_to('index.php?page=' . $backPage);
        }

        verify_csrf();
        $result = null;
        $message = 'Saved.';
        $notFound = false;

        if (str_starts_with($page, 'crm-saved-replies-')) {
            if (!in_array($crmRole, ['owner', 'supervisor'], true)) {
                if ($isCrmAjax) {
                    json_response(['ok' => false, 'error' => 'Only owners and supervisors can manage saved replies.'], 403);
                }
                flash('error', 'Only owners and supervisors can manage saved replies.');
                redirect_to('index.php?page=crm');
            }
            $title = (string) ($_POST['title'] ?? '');
            $body = (string) ($_POST['body'] ?? '');
            $shortcut = trim((string) ($_POST['shortcut'] ?? '')) ?: null;
            if ($page === 'crm-saved-replies-create') {
                $crmRepo->createSavedReply($tenantUserId, $actorUserId, $crmRole, $title, $body, $shortcut);
                $message = 'Saved reply created.';
            } elseif ($page === 'crm-saved-replies-update') {
                $notFound = $crmRepo->updateSavedReply($tenantUserId, $crmRole, (int) ($_POST['reply_id'] ?? 0), $title, $body, $shortcut) === null;
                $message = 'Saved reply updated.';
            } else {
                $notFound = !$crmRepo->deleteSavedReply($tenantUserId, $crmRole, (int) ($_POST['reply_id'] ?? 0));
                $message = 'Saved reply deleted.';
            }
            $result = ['ok' => true, 'message' => $message, 'saved_replies' => $crmRepo->listSavedReplies($tenantUserId)];
        } elseif ($page === 'crm-priority') {
            if (CrmRepository::normalizePriority((string) ($_POST['priority'] ?? '')) === null) {
                throw new InvalidArgumentException('Choose a valid priority: Low, Normal, High or Urgent.');
            }
            $conversationId = (int) ($_POST['conversation_id'] ?? 0);
            $conversation = $crmRepo->conversation($tenantUserId, $conversationId);
            $assigneeId = $conversation !== null && !empty($conversation['crm_assignee_user_id']) ? (int) $conversation['crm_assignee_user_id'] : null;
            if ($conversation === null || !CrmPermissions::canAccessConversation($crmRole, $actorUserId, $assigneeId)) {
                $notFound = true;
            } else {
                $saved = $crmRepo->setPriority($tenantUserId, $conversationId, (string) ($_POST['priority'] ?? ''));
                $notFound = $saved === null;
                $result = [
                    'ok' => true, 'message' => 'Priority updated.',
                    'crm_priority' => $saved, 'crm_priority_label' => CrmRepository::priorityLabel($saved),
                ];
            }
        } elseif ($page === 'crm-bulk') {
            $action = (string) ($_POST['action'] ?? '');
            if ($action === 'assign' && !in_array($crmRole, ['owner', 'supervisor'], true)) {
                if ($isCrmAjax) {
                    json_response(['ok' => false, 'error' => 'Only owners and supervisors can bulk assign.'], 403);
                }
                flash('error', 'Only owners and supervisors can bulk assign.');
                redirect_to('index.php?page=crm');
            }
            $ids = array_map('intval', (array) ($_POST['conversation_ids'] ?? []));
            $bulk = $crmRepo->bulkUpdate(
                $tenantUserId, $ids, $action, (string) ($_POST['value'] ?? ''),
                $actorUserId, $crmRole, $crmTeamRepo->assignableUserIds($tenantUserId)
            );
            $result = ['ok' => true, 'updated' => $bulk['updated'], 'skipped' => $bulk['skipped'],
                'message' => $bulk['updated'] . ' conversation(s) updated' . ($bulk['skipped'] > 0 ? ', ' . $bulk['skipped'] . ' skipped.' : '.')];
        } elseif (str_starts_with($page, 'crm-deals-')) {
            $data = [
                'title' => (string) ($_POST['title'] ?? ''),
                'contact_name' => (string) ($_POST['contact_name'] ?? ''),
                'contact_phone' => (string) ($_POST['contact_phone'] ?? ''),
                'value' => $_POST['value'] ?? '',
                'currency' => (string) ($_POST['currency'] ?? 'INR'),
                'stage' => (string) ($_POST['stage'] ?? 'new'),
                'expected_close_date' => (string) ($_POST['expected_close_date'] ?? ''),
                'assignee_user_id' => $_POST['assignee_user_id'] ?? '',
                'notes' => (string) ($_POST['notes'] ?? ''),
            ];
            if ($page === 'crm-deals-create') {
                $result = $dealPayload($dealsRepo->createDeal($tenantUserId, $actorUserId, $crmRole, $data), 'Deal created.');
            } elseif ($page === 'crm-deals-update') {
                $deal = $dealsRepo->updateDeal($tenantUserId, (int) ($_POST['deal_id'] ?? 0), $actorUserId, $crmRole, $data);
                $notFound = $deal === null;
                $result = $dealPayload($deal, 'Deal updated.');
            } elseif ($page === 'crm-deals-stage') {
                $deal = $dealsRepo->moveStage($tenantUserId, (int) ($_POST['deal_id'] ?? 0), (string) ($_POST['stage'] ?? ''), $actorUserId, $crmRole);
                $notFound = $deal === null;
                $result = $dealPayload($deal, 'Deal stage updated.');
            } else {
                $deal = $dealsRepo->deleteDeal($tenantUserId, (int) ($_POST['deal_id'] ?? 0), $actorUserId, $crmRole);
                $notFound = $deal === null;
                $result = $dealPayload(null, 'Deal deleted.');
            }
        } elseif (str_starts_with($page, 'crm-tasks-')) {
            $data = [
                'title' => (string) ($_POST['title'] ?? ''),
                'deal_id' => $_POST['deal_id'] ?? '',
                'contact_phone' => (string) ($_POST['contact_phone'] ?? ''),
                'due_date' => (string) ($_POST['due_date'] ?? ''),
                'priority' => (string) ($_POST['priority'] ?? 'normal'),
                'status' => (string) ($_POST['status'] ?? 'open'),
                'assignee_user_id' => $_POST['assignee_user_id'] ?? '',
                'notes' => (string) ($_POST['notes'] ?? ''),
            ];
            if ($page === 'crm-tasks-create') {
                $result = $taskPayload($tasksRepo->createTask($tenantUserId, $actorUserId, $crmRole, $data), 'Task created.');
            } elseif ($page === 'crm-tasks-update') {
                $task = $tasksRepo->updateTask($tenantUserId, (int) ($_POST['task_id'] ?? 0), $actorUserId, $crmRole, $data);
                $notFound = $task === null;
                $result = $taskPayload($task, 'Task updated.');
            } elseif ($page === 'crm-tasks-status') {
                $task = $tasksRepo->setStatus($tenantUserId, (int) ($_POST['task_id'] ?? 0), (string) ($_POST['status'] ?? ''), $actorUserId, $crmRole);
                $notFound = $task === null;
                $result = $taskPayload($task, 'Task updated.');
            } else {
                $task = $tasksRepo->deleteTask($tenantUserId, (int) ($_POST['task_id'] ?? 0), $actorUserId, $crmRole);
                $notFound = $task === null;
                $result = $taskPayload(null, 'Task deleted.');
            }
        } elseif (str_starts_with($page, 'crm-campaigns-')) {
            $campaignPayload = static function (?array $campaign, string $message) use ($campaignsRepo, $tenantUserId, $crmRole): array {
                return ['ok' => true, 'message' => $message, 'campaign' => $campaign,
                    'campaigns' => $campaignsRepo->listCampaigns($tenantUserId, $crmRole)];
            };
            $campaignData = [
                'name' => (string) ($_POST['name'] ?? ''),
                'message_body' => (string) ($_POST['message_body'] ?? ''),
                'audience_type' => (string) ($_POST['audience_type'] ?? $_GET['audience_type'] ?? 'all_opted_in'),
                'tag_id' => $_POST['tag_id'] ?? $_GET['tag_id'] ?? null,
                'contact_ids' => array_map('intval', (array) ($_POST['contact_ids'] ?? [])),
                'scheduled_at' => (string) ($_POST['scheduled_at'] ?? ''),
                'rate_per_minute' => $_POST['rate_per_minute'] ?? null,
            ];
            if ($page === 'crm-campaigns-preview') {
                $preview = $campaignsRepo->resolveAudience(
                    $tenantUserId, $crmRole, $campaignData['audience_type'],
                    $campaignData['tag_id'] !== null && $campaignData['tag_id'] !== '' ? (int) $campaignData['tag_id'] : null,
                    $campaignData['contact_ids']
                );
                $result = ['ok' => true, 'preview' => [
                    'eligible' => $preview['eligible'] ?? count($preview['recipients'] ?? []),
                    'skipped_optout' => $preview['skipped_optout'] ?? 0,
                    'skipped_duplicate' => $preview['skipped_duplicate'] ?? 0,
                    'candidates' => $preview['candidates'] ?? 0,
                ]];
            } elseif ($page === 'crm-campaigns-create') {
                $result = $campaignPayload($campaignsRepo->createCampaign($tenantUserId, $actorUserId, $crmRole, $campaignData), 'Campaign created.');
            } elseif ($page === 'crm-campaigns-update') {
                $campaign = $campaignsRepo->updateCampaign($tenantUserId, (int) ($_POST['campaign_id'] ?? 0), $crmRole, $campaignData);
                $notFound = $campaign === null;
                $result = $campaignPayload($campaign, 'Campaign updated.');
            } elseif ($page === 'crm-campaigns-start') {
                $result = $campaignPayload($campaignsRepo->startCampaign($tenantUserId, (int) ($_POST['campaign_id'] ?? 0), $crmRole), 'Campaign started.');
            } elseif ($page === 'crm-campaigns-pause') {
                $result = $campaignPayload($campaignsRepo->pauseCampaign($tenantUserId, (int) ($_POST['campaign_id'] ?? 0), $crmRole), 'Campaign paused.');
            } elseif ($page === 'crm-campaigns-cancel') {
                $result = $campaignPayload($campaignsRepo->cancelCampaign($tenantUserId, (int) ($_POST['campaign_id'] ?? 0), $crmRole), 'Campaign cancelled.');
            } elseif ($page === 'crm-campaigns-delete') {
                $notFound = !$campaignsRepo->deleteCampaign($tenantUserId, (int) ($_POST['campaign_id'] ?? 0), $crmRole);
                $result = $campaignPayload(null, 'Campaign deleted.');
            } else { // crm-campaigns-dispatch
                $dispatch = $campaignsRepo->dispatchDueCampaigns($tenantUserId, $crmRole);
                $result = ['ok' => true, 'message' => 'Campaigns dispatched.', 'dispatch' => $dispatch,
                    'campaigns' => $campaignsRepo->listCampaigns($tenantUserId, $crmRole)];
            }
        } elseif ($page === 'crm-round-robin' || $page === 'crm-round-robin-assign') {
            if (!in_array($crmRole, ['owner', 'supervisor'], true)) {
                if ($isCrmAjax) {
                    json_response(['ok' => false, 'error' => 'Only owners and supervisors can manage round-robin assignment.'], 403);
                }
                flash('error', 'Only owners and supervisors can manage round-robin assignment.');
                redirect_to('index.php?page=crm-reports');
            }
            if ($page === 'crm-round-robin') {
                $enabled = filter_var($_POST['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $settings = $roundRobinRepo->updateSettings($tenantUserId, $enabled, $crmRole);
                $result = ['ok' => true, 'message' => $enabled ? 'Round-robin assignment on.' : 'Round-robin assignment off.',
                    'settings' => $settings,
                    'next_assignee' => $roundRobinRepo->previewNextAssignee($tenantUserId),
                    'eligible_members' => $roundRobinRepo->eligibleAssignees($tenantUserId)];
            } else {
                $conversationId = (int) ($_POST['conversation_id'] ?? 0);
                $assignedId = $roundRobinRepo->assignConversation($tenantUserId, $conversationId, $actorUserId, $crmRole);
                if ($assignedId === null) {
                    throw new InvalidArgumentException('Round-robin is off or no eligible team member is available.');
                }
                $labels = $crmTeamRepo->memberLabels($tenantUserId);
                $result = ['ok' => true, 'assigned_user_id' => $assignedId,
                    'assigned_user_name' => $labels[$assignedId] ?? ('User ' . $assignedId),
                    'message' => 'Conversation assigned to ' . ($labels[$assignedId] ?? ('User ' . $assignedId)) . '.',
                    'settings' => $roundRobinRepo->getSettings($tenantUserId),
                    'next_assignee' => $roundRobinRepo->previewNextAssignee($tenantUserId),
                    'eligible_members' => $roundRobinRepo->eligibleAssignees($tenantUserId)];
            }
        }

        if ($notFound) {
            if ($isCrmAjax) {
                json_response(['ok' => false, 'error' => 'Not found or not accessible.'], 404);
            }
            flash('error', 'Not found or not accessible.');
            redirect_to('index.php?page=' . $backPage);
        }
        if ($isCrmAjax) {
            json_response($result ?? ['ok' => true, 'message' => $message]);
        }
        flash('success', (string) ($result['message'] ?? $message));
        redirect_to('index.php?page=' . $backPage);
    } catch (InvalidArgumentException $e) {
        if ($isCrmAjax || str_ends_with($page, '-list')) {
            json_response(['ok' => false, 'error' => $e->getMessage()], 422);
        }
        flash('error', $e->getMessage());
        redirect_to('index.php?page=' . $backPage);
    } catch (Throwable $e) {
        error_log('[crm-phase3] ' . $page . ' failed: ' . $e->getMessage());
        if ($isCrmAjax || str_ends_with($page, '-list')) {
            json_response(['ok' => false, 'error' => 'Something went wrong. Please try again.'], 500);
        }
        flash('error', 'Something went wrong. Please try again.');
        redirect_to('index.php?page=' . $backPage);
    }
}

if (in_array($page, ['crm-send', 'crm-note', 'crm-note-delete', 'crm-tag', 'crm-tag-remove', 'crm-assign', 'crm-status', 'crm-poll', 'crm-search', 'crm-live'], true)) {
    $user = require_auth();
    $pdo = Database::pdo();
    $crmCtx = CrmTeamRepository::resolveFromSession($pdo, $user, $_SESSION);
    if (!CrmSettings::gateAllows($crmCtx !== null)) {
        if ($page === 'crm-poll' || $page === 'crm-search' || $page === 'crm-live' || index_is_ajax()) {
            json_response(['ok' => false, 'error' => 'CRM is turned off.'], 403);
        }
        flash('info', 'CRM is off in this workspace mode. Switch to CRM mode in Settings to use the inbox.');
        redirect_to('index.php?page=settings');
    }
    $crmRepo = new CrmRepository($pdo);
    $crmTeamRepo = new CrmTeamRepository($pdo);
    $actorUserId = (int) $crmCtx['actor_user_id'];
    $userId = (int) $crmCtx['tenant_user_id'];
    $crmRole = (string) $crmCtx['role'];
    $crmCanViewAll = CrmPermissions::canViewAllConversations($crmRole);
    $crmMemberLabels = $crmTeamRepo->memberLabels($userId);

    if ($page === 'crm-poll') {
        json_response(['ok' => true, 'unread_total' => $crmRepo->unreadTotal($userId, $actorUserId, $crmRole)]);
    }

    $formatCrmHistory = static fn(array $rows): array => array_map(static fn(array $h): array => [
        'id' => (int) $h['id'],
        'event_type' => (string) $h['event_type'],
        'summary' => CrmFormat::historySummary($h, $actorUserId, $crmMemberLabels),
        'actor' => CrmFormat::historyActorLabel($h, $actorUserId, $crmMemberLabels),
        'time' => CrmFormat::activityTime($h['created_at'] ?? null) ?: CrmFormat::relativeTime($h['created_at'] ?? null),
    ], $rows);

    $formatAssigneeBadge = static function (?int $assigneeId) use ($actorUserId, $crmMemberLabels): ?string {
        if ($assigneeId === null || $assigneeId <= 0) return null;
        if ($assigneeId === $actorUserId) return 'Assigned to you';
        return $crmMemberLabels[$assigneeId] ?? 'Assigned';
    };

    if ($page === 'crm-search') {
        $q = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);
        $fRaw = (string) ($_GET['f'] ?? 'all');
        $f = in_array($fRaw, ['all', 'unread', 'assigned'], true) ? $fRaw : 'all';
        $s = CrmRepository::normalizeStatusFilter((string) ($_GET['s'] ?? 'all'));
        $a = $crmCanViewAll ? CrmRepository::normalizeAssignmentFilter((string) ($_GET['a'] ?? 'all')) : 'all';
        $m = ($crmCanViewAll && isset($_GET['m']) && is_numeric($_GET['m']) && (int) $_GET['m'] > 0) ? (int) $_GET['m'] : null;
        $pr = CrmRepository::normalizePriorityFilter((string) ($_GET['pr'] ?? 'all'));
        $result = $crmRepo->conversations($userId, $q, 1, $f, $s, $a, $actorUserId, $crmRole, $m, $pr);
        $rows = [];
        foreach ($result['rows'] as $row) {
            $name = CrmFormat::displayName($row);
            $hrefParams = !empty($row['is_contact_only'])
                ? ['page' => 'crm', 'phone' => (string) $row['phone']]
                : ['page' => 'crm', 'c' => (int) $row['id']];
            if ($q !== '') $hrefParams['q'] = $q;
            if ($f !== 'all') $hrefParams['f'] = $f;
            if ($s !== 'all') $hrefParams['s'] = $s;
            if ($a !== 'all') $hrefParams['a'] = $a;
            if ($pr !== 'all') $hrefParams['pr'] = $pr;
            $crmStatus = CrmFormat::normalizeStatus($row['crm_status'] ?? 'open');
            $assigneeId = !empty($row['crm_assignee_user_id']) ? (int) $row['crm_assignee_user_id'] : null;
            $rows[] = [
                'id' => (int) $row['id'],
                'name' => $name,
                'initials' => CrmFormat::initials($name),
                'color' => CrmFormat::avatarColor((string) $row['phone']),
                'dp' => !empty($row['profile_picture_url']) ? (string) $row['profile_picture_url'] : null,
                'preview' => !empty($row['is_contact_only']) ? 'Start chat' : CrmFormat::conversationPreview($row),
                'time' => CrmFormat::relativeTime($row['last_message_at'] ?? null),
                'unread' => (int) $row['unread_count'],
                'tags' => array_values(array_filter(array_map('trim', explode(', ', (string) ($row['tag_names'] ?? ''))))),
                'assigned' => $assigneeId !== null,
                'assignee_label' => $formatAssigneeBadge($assigneeId),
                'crm_status' => $crmStatus,
                'crm_status_label' => CrmFormat::statusLabel($crmStatus),
                'crm_priority' => CrmRepository::normalizePriority($row['crm_priority'] ?? 'normal') ?? 'normal',
                'crm_priority_label' => CrmRepository::priorityLabel($row['crm_priority'] ?? 'normal'),
                'is_contact_only' => !empty($row['is_contact_only']),
                'href' => base_url('index.php?' . http_build_query($hrefParams)),
            ];
        }
        json_response(['ok' => true, 'q' => $q, 'filter' => $f, 'status' => $s, 'assign' => $a, 'total' => $result['total'], 'rows' => $rows]);
    }

    $formatCrmMessage = static function (array $msg) use ($userId): ?array {
        if (CrmFormat::isEmptyMessage($msg['body'] ?? null, $msg['message_type'] ?? null, $msg['media_url'] ?? null)) {
            return null;
        }
        $secureUrl = null;
        $mediaPath = trim((string) ($msg['media_file_path'] ?? ''));
        $expired = !empty($msg['media_expires_at']) && strtotime((string) $msg['media_expires_at']) < time();
        if ($mediaPath !== '' && !$expired && is_file($mediaPath)) {
            try { $secureUrl = media_secure_url($mediaPath, $userId); } catch (Throwable) { $secureUrl = null; }
        }
        return [
            'id' => (int) $msg['id'],
            'day' => CrmFormat::dayLabel($msg['created_at'] ?? null),
            'html' => CrmFormat::renderBubble($msg, $secureUrl, (string) $msg['sender_type'] === 'bot'),
        ];
    };

    if ($page === 'crm-live') {
        // Bounded polling realtime (SSE would pin an Apache/PHP worker
        // per inbox): tenant-scoped, role-scoped, customers only.
        $q = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);
        $fRaw = (string) ($_GET['f'] ?? 'all');
        $f = in_array($fRaw, ['all', 'unread', 'assigned'], true) ? $fRaw : 'all';
        $s = CrmRepository::normalizeStatusFilter((string) ($_GET['s'] ?? 'all'));
        $a = $crmCanViewAll ? CrmRepository::normalizeAssignmentFilter((string) ($_GET['a'] ?? 'all')) : 'all';
        $livePage = max(1, min(1000, (int) ($_GET['p'] ?? 1)));
        $m = ($crmCanViewAll && isset($_GET['m']) && is_numeric($_GET['m']) && (int) $_GET['m'] > 0) ? (int) $_GET['m'] : null;
        $pr = CrmRepository::normalizePriorityFilter((string) ($_GET['pr'] ?? 'all'));
        $result = $crmRepo->conversations($userId, $q, $livePage, $f, $s, $a, $actorUserId, $crmRole, $m, $pr);
        $rows = [];
        foreach ($result['rows'] as $row) {
            $name = CrmFormat::displayName($row);
            $hrefParams = !empty($row['is_contact_only'])
                ? ['page' => 'crm', 'phone' => (string) $row['phone']]
                : ['page' => 'crm', 'c' => (int) $row['id']];
            if ($q !== '') $hrefParams['q'] = $q;
            if ($f !== 'all') $hrefParams['f'] = $f;
            if ($s !== 'all') $hrefParams['s'] = $s;
            if ($a !== 'all') $hrefParams['a'] = $a;
            if ($pr !== 'all') $hrefParams['pr'] = $pr;
            $crmStatus = CrmFormat::normalizeStatus($row['crm_status'] ?? 'open');
            $assigneeId = !empty($row['crm_assignee_user_id']) ? (int) $row['crm_assignee_user_id'] : null;
            $rows[] = [
                'id' => (int) $row['id'], 'name' => $name,
                'initials' => CrmFormat::initials($name),
                'color' => CrmFormat::avatarColor((string) $row['phone']),
                'dp' => !empty($row['profile_picture_url']) ? (string) $row['profile_picture_url'] : null,
                'preview' => !empty($row['is_contact_only']) ? 'Start chat' : CrmFormat::conversationPreview($row),
                'time' => CrmFormat::relativeTime($row['last_message_at'] ?? null),
                'unread' => (int) $row['unread_count'],
                'tags' => array_values(array_filter(array_map('trim', explode(', ', (string) ($row['tag_names'] ?? ''))))),
                'assigned' => $assigneeId !== null,
                'assignee_label' => $formatAssigneeBadge($assigneeId),
                'crm_status' => $crmStatus,
                'crm_status_label' => CrmFormat::statusLabel($crmStatus),
                'crm_priority' => CrmRepository::normalizePriority($row['crm_priority'] ?? 'normal') ?? 'normal',
                'crm_priority_label' => CrmRepository::priorityLabel($row['crm_priority'] ?? 'normal'),
                'is_contact_only' => !empty($row['is_contact_only']),
                'href' => base_url('index.php?' . http_build_query($hrefParams)),
            ];
        }
        $convId = (int) ($_GET['c'] ?? 0);
        $afterId = max(0, (int) ($_GET['after'] ?? 0));
        $newMessages = [];
        $statuses = [];
        $activeStatus = null;
        $activeStatusLabel = null;
        $activePriority = null;
        $activePriorityLabel = null;
        $activeHistory = null;
        $activeConv = $convId > 0 ? $crmRepo->conversation($userId, $convId) : null;
        if ($activeConv !== null) {
            $activeAssignee = isset($activeConv['crm_assignee_user_id']) && $activeConv['crm_assignee_user_id'] !== null ? (int) $activeConv['crm_assignee_user_id'] : null;
            if (!CrmPermissions::canAccessConversation($crmRole, $actorUserId, $activeAssignee)) {
                $activeConv = null;
            }
        }
        if ($activeConv !== null) {
            foreach ($crmRepo->messages($userId, $convId, 100, $afterId) as $msg) {
                $formatted = $formatCrmMessage($msg);
                if ($formatted !== null) {
                    $newMessages[] = $formatted;
                }
            }
            foreach ($crmRepo->messageStatuses($userId, $convId) as $st) {
                $statuses[] = ['id' => (int) $st['id'], 'status' => (string) $st['status'], 'ticks' => CrmFormat::ticks($st['status'] ?? null)];
            }
            $activeStatus = CrmFormat::normalizeStatus($activeConv['crm_status'] ?? 'open');
            $activeStatusLabel = CrmFormat::statusLabel($activeStatus);
            $activePriority = CrmRepository::normalizePriority($activeConv['crm_priority'] ?? 'normal') ?? 'normal';
            $activePriorityLabel = CrmRepository::priorityLabel($activePriority);
            $activeHistory = $formatCrmHistory($crmRepo->historyForConversation($userId, $convId));
        }
        json_response([
            'ok' => true, 'unread_total' => $crmRepo->unreadTotal($userId, $actorUserId, $crmRole),
            'total' => $result['total'], 'rows' => $rows,
            'messages' => $newMessages, 'statuses' => $statuses,
            'crm_status' => $activeStatus, 'crm_status_label' => $activeStatusLabel,
            'crm_priority' => $activePriority, 'crm_priority_label' => $activePriorityLabel,
            'history' => $activeHistory,
        ]);
    }

    $isCrmAjax = index_is_ajax(false);
    verify_csrf();
    $conversationId = (int) ($_POST['conversation_id'] ?? 0);
    $conv = $crmRepo->conversation($userId, $conversationId);
    if ($conv === null) {
        if ($isCrmAjax) {
            json_response(['ok' => false, 'error' => 'Conversation not found.'], 404);
        }
        flash('error', 'Conversation not found.');
        redirect_to('index.php?page=crm');
    }
    $convAssignee = isset($conv['crm_assignee_user_id']) && $conv['crm_assignee_user_id'] !== null ? (int) $conv['crm_assignee_user_id'] : null;
    if (!CrmPermissions::canAccessConversation($crmRole, $actorUserId, $convAssignee)) {
        if ($isCrmAjax) {
            json_response(['ok' => false, 'error' => 'You can only access conversations assigned to you.'], 403);
        }
        flash('error', 'You can only access conversations assigned to you.');
        redirect_to('index.php?page=crm');
    }
    $phone = (string) $conv['phone'];
    $back = 'index.php?page=crm&c=' . $conversationId;

    $formatCrmTags = static fn(array $tags): array => array_map(static fn(array $t): array => [
        'id' => (int) $t['id'],
        'name' => (string) $t['name'],
        'color' => $t['color'] ?? null,
    ], $tags);
    $formatCrmNotes = static fn(array $notes): array => array_map(static fn(array $n): array => [
        'id' => (int) $n['id'],
        'body' => (string) $n['body'],
        'time' => CrmFormat::relativeTime($n['created_at'] ?? null),
    ], $notes);

    try {
        if ($page === 'crm-send') {
            $attachment = null;
            if (!empty($_FILES['attachment']) && ($_FILES['attachment']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $attachment = save_uploaded_media($_FILES['attachment']);
            }
            $senderLabel = trim((string) ($user['name'] ?? '')) ?: 'CRM';
            $queueId = CrmService::make($pdo)->sendReply($userId, $conversationId, trim((string) ($_POST['message'] ?? '')), $attachment, $senderLabel);
            if ($isCrmAjax) {
                $hasAfterId = isset($_POST['after_id']) && is_numeric($_POST['after_id']);
                $afterId = $hasAfterId ? max(0, (int) $_POST['after_id']) : 0;
                $rawMessages = $hasAfterId && $afterId > 0
                    ? $crmRepo->messages($userId, $conversationId, 50, $afterId)
                    : $crmRepo->messages($userId, $conversationId, 1, 0);
                $newMessages = [];
                foreach ($rawMessages as $msg) {
                    $formatted = $formatCrmMessage($msg);
                    if ($formatted !== null) {
                        $newMessages[] = $formatted;
                    }
                }
                $act = $crmRepo->activity($userId, $conversationId);
                json_response([
                    'ok' => true,
                    'action' => 'crm-send',
                    'message' => 'Reply queued.',
                    'queue_id' => $queueId,
                    'conversation_id' => $conversationId,
                    'bot_paused' => 1,
                    'unread_total' => $crmRepo->unreadTotal($userId, $actorUserId, $crmRole),
                    'messages' => $newMessages,
                    'activity' => [
                        'total_messages' => (int) ($act['total_messages'] ?? 0),
                        'inbound_count' => (int) ($act['inbound_count'] ?? 0),
                        'outbound_count' => (int) ($act['outbound_count'] ?? 0),
                        'first_at' => CrmFormat::activityTime($act['first_at'] ?? null) ?: '—',
                        'last_inbound_at' => CrmFormat::activityTime($act['last_inbound_at'] ?? ($conv['last_inbound_at'] ?? null)) ?: '—',
                        'last_outbound_at' => CrmFormat::activityTime($act['last_outbound_at'] ?? null) ?: '—',
                    ],
                ]);
            }
            flash('success', 'Reply queued.');
        } elseif ($page === 'crm-note') {
            $noteId = $crmRepo->addNote($userId, $phone, (string) ($_POST['body'] ?? ''), $actorUserId);
            if ($noteId === null) {
                throw new InvalidArgumentException('Write a note first.');
            }
            if ($isCrmAjax) {
                $notes = $formatCrmNotes($crmRepo->notesForPhone($userId, $phone));
                json_response([
                    'ok' => true,
                    'action' => 'crm-note',
                    'message' => 'Note saved.',
                    'conversation_id' => $conversationId,
                    'note_id' => $noteId,
                    'notes' => $notes,
                    'notes_count' => count($notes),
                ]);
            }
            flash('success', 'Note saved.');
        } elseif ($page === 'crm-note-delete') {
            $noteId = (int) ($_POST['note_id'] ?? 0);
            $crmRepo->deleteNote($userId, $noteId, $phone);
            if ($isCrmAjax) {
                $notes = $formatCrmNotes($crmRepo->notesForPhone($userId, $phone));
                json_response([
                    'ok' => true,
                    'action' => 'crm-note-delete',
                    'message' => 'Note deleted.',
                    'conversation_id' => $conversationId,
                    'note_id' => $noteId,
                    'notes' => $notes,
                    'notes_count' => count($notes),
                ]);
            }
            flash('success', 'Note deleted.');
        } elseif ($page === 'crm-tag') {
            $tag = $crmRepo->addTag($userId, $phone, (string) ($_POST['tag'] ?? ''));
            if ($tag === null) {
                throw new InvalidArgumentException('Enter a tag name.');
            }
            if ($isCrmAjax) {
                $tags = $formatCrmTags($crmRepo->tagsForPhone($userId, $phone));
                json_response([
                    'ok' => true,
                    'action' => 'crm-tag',
                    'message' => 'Tag added.',
                    'conversation_id' => $conversationId,
                    'tag' => $tag,
                    'tags' => $tags,
                    'tags_count' => count($tags),
                ]);
            }
            flash('success', 'Tag added.');
        } elseif ($page === 'crm-tag-remove') {
            $tagId = (int) ($_POST['tag_id'] ?? 0);
            $crmRepo->removeTag($userId, $phone, $tagId);
            if ($isCrmAjax) {
                $tags = $formatCrmTags($crmRepo->tagsForPhone($userId, $phone));
                json_response([
                    'ok' => true,
                    'action' => 'crm-tag-remove',
                    'message' => 'Tag removed.',
                    'conversation_id' => $conversationId,
                    'tag_id' => $tagId,
                    'tags' => $tags,
                    'tags_count' => count($tags),
                ]);
            }
            flash('success', 'Tag removed.');
        } elseif ($page === 'crm-assign') {
            if (!CrmPermissions::canAssign($crmRole)) {
                if ($isCrmAjax) {
                    json_response(['ok' => false, 'error' => 'Only owners and supervisors can assign conversations.'], 403);
                }
                flash('error', 'Only owners and supervisors can assign conversations.');
                redirect_to($back);
            }
            $assignee = (int) ($_POST['assignee'] ?? 0);
            $allowedAssigneeIds = $crmTeamRepo->assignableUserIds($userId);
            if (!$crmRepo->assign($userId, $conversationId, $assignee > 0 ? $assignee : null, $actorUserId, $allowedAssigneeIds)) {
                throw new InvalidArgumentException('That assignee is not available.');
            }
            if ($isCrmAjax) {
                $history = $formatCrmHistory($crmRepo->historyForConversation($userId, $conversationId));
                json_response([
                    'ok' => true,
                    'action' => 'crm-assign',
                    'message' => 'Assignment saved.',
                    'conversation_id' => $conversationId,
                    'assignee' => $assignee > 0 ? $assignee : null,
                    'history' => $history,
                    'history_count' => count($history),
                ]);
            }
            flash('success', 'Assignment saved.');
        } elseif ($page === 'crm-status') {
            $newStatus = CrmRepository::normalizeStatus((string) ($_POST['status'] ?? ''));
            if ($newStatus === null) {
                throw new InvalidArgumentException('Choose a valid status: Open, Pending or Resolved.');
            }
            $savedStatus = $crmRepo->setStatus($userId, $conversationId, $newStatus, 'user', $actorUserId);
            if ($savedStatus === null) {
                throw new InvalidArgumentException('Could not update conversation status.');
            }
            if ($isCrmAjax) {
                $history = $formatCrmHistory($crmRepo->historyForConversation($userId, $conversationId));
                json_response([
                    'ok' => true,
                    'action' => 'crm-status',
                    'message' => 'Status updated to ' . CrmFormat::statusLabel($savedStatus) . '.',
                    'conversation_id' => $conversationId,
                    'crm_status' => $savedStatus,
                    'crm_status_label' => CrmFormat::statusLabel($savedStatus),
                    'history' => $history,
                    'history_count' => count($history),
                ]);
            }
            flash('success', 'Status updated to ' . CrmFormat::statusLabel($savedStatus) . '.');
        }
    } catch (Throwable $e) {
        if ($isCrmAjax) {
            if ($e instanceof InvalidArgumentException || ($e instanceof RuntimeException && !($e instanceof PDOException))) {
                json_response(['ok' => false, 'error' => $e->getMessage()], 422);
            }
            error_log('[crm] ' . $page . ' failed: ' . $e->getMessage());
            json_response(['ok' => false, 'error' => 'Could not complete that action. Please try again.'], 500);
        }
        flash('error', $e->getMessage());
    }
    redirect_to($back);
}

if ($page === 'settings-workspace-mode' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $userId = (int) $user['id'];
    // Modes are mutually exclusive: personal / crm / api_only.
    // Legacy 'support'/invalid submissions land on api_only.
    $rawMode = WorkspaceMode::normalize(trim((string) ($_POST['workspace_mode'] ?? 'api_only')));

    $pdo = Database::pdo();
    $pdo->prepare('UPDATE users SET workspace_mode = ?, crm_enabled = ? WHERE id = ?')
        ->execute([$rawMode, $rawMode === 'crm' ? 1 : 0, $userId]);

    // Agent mode is always parked on personal; only an explicit personal
    // workspace enables auto-replies.
    $agentMode = 'personal';
    $aiEnabled = $rawMode === 'personal' ? 1 : 0;
    $autoReplyEnabled = $rawMode === 'personal' ? 1 : 0;

    $prevModeStmt = $pdo->prepare('SELECT agent_mode FROM ai_agent_settings WHERE user_id = ? LIMIT 1');
    $prevModeStmt->execute([$userId]);
    $previousAgentMode = (string) ($prevModeStmt->fetchColumn() ?: 'personal');

    $ownerName = trim((string) ($user['name'] ?? 'Boss')) ?: 'Boss';
    $pdo->prepare(
        'INSERT INTO ai_agent_settings (user_id, enabled, auto_reply_enabled, provider_priority, agent_mode, owner_name)
         VALUES (?, ?, ?, "gemini", ?, ?)
         ON DUPLICATE KEY UPDATE
           enabled = VALUES(enabled),
           auto_reply_enabled = VALUES(auto_reply_enabled),
           agent_mode = VALUES(agent_mode)'
    )->execute([$userId, $aiEnabled, $autoReplyEnabled, $agentMode, $ownerName]);

    if ($previousAgentMode !== $agentMode) {
        $pdo->prepare("UPDATE chat_conversations SET session_uuid = CONCAT('SES-', DATE_FORMAT(NOW(), '%Y%m%d'), '-', UPPER(LEFT(REPLACE(UUID(), '-', ''), 6))), consecutive_bot_replies = 0 WHERE user_id = ?")
            ->execute([$userId]);
    }
    if ($agentMode === 'personal' || $previousAgentMode === 'support') {
        $pdo->prepare("UPDATE chat_conversations SET status = 'open', bot_paused = 0 WHERE user_id = ? AND bot_paused = 1")
            ->execute([$userId]);
    }

    $modeLabels = [
        'api_only' => 'REST API & Webhooks Only',
        'personal' => 'Personal AI Assistant',
        'crm' => 'CRM',
    ];
    flash('success', "Workspace mode switched to {$modeLabels[$rawMode]}.");
    redirect_to('index.php?page=settings');
}

if ($page === 'onboarding-save' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $userId = (int) $user['id'];
    $pdo = Database::pdo();

    // Already-onboarded users manage mode/keys in Settings. Re-running
    // onboarding (e.g. via ?preview) must not clobber existing settings.
    if ((int) ($user['onboarding_completed'] ?? 0) === 1) {
        flash('success', 'Workspace is already set up. Change mode or AI keys anytime in Settings.');
        redirect_to('index.php?page=settings');
    }

    $skip = isset($_POST['skip']) && (string) $_POST['skip'] === '1';
    $existingMode = isset($user['workspace_mode']) ? (string) $user['workspace_mode'] : null;
    $rawMode = onboarding_resolve_mode(
        isset($_POST['workspace_mode']) ? (string) $_POST['workspace_mode'] : null,
        $skip,
        $existingMode
    );

    // Preserve non-secret input across a validation error. The API key is
    // never stored in the session or echoed back.
    $preserveInput = static function () use ($rawMode): void {
        $_SESSION['onboarding_input'] = [
            'workspace_mode' => $rawMode ?? '',
            'owner_name' => trim((string) ($_POST['owner_name'] ?? '')),
            'ai_provider' => trim((string) ($_POST['ai_provider'] ?? 'gemini')),
        ];
    };

    if ($rawMode === null) {
        $preserveInput();
        flash('error', 'Please choose how you plan to use this workspace.');
        redirect_to('index.php?page=onboarding');
    }

    $flags = onboarding_agent_flags($rawMode);

    if ($skip) {
        // Safe skip: api_only (or an already-chosen personal/api_only mode),
        // agent disabled. Never Customer Support, never auto-reply.
        $pdo->beginTransaction();
        try {
            $pdo->prepare('UPDATE users SET onboarding_completed = 1, workspace_mode = ?, crm_enabled = ? WHERE id = ?')
                ->execute([$rawMode, $rawMode === 'crm' ? 1 : 0, $userId]);
            $pdo->prepare(
                'INSERT INTO ai_agent_settings (user_id, enabled, auto_reply_enabled, agent_mode, owner_name)
                 VALUES (?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                   enabled = VALUES(enabled),
                   auto_reply_enabled = VALUES(auto_reply_enabled),
                   agent_mode = VALUES(agent_mode)'
            )->execute([
                $userId,
                $flags['enabled'],
                $flags['auto_reply_enabled'],
                $flags['agent_mode'],
                trim((string) ($user['name'] ?? '')),
            ]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            flash('error', 'Failed to save workspace setup. Please try again.');
            redirect_to('index.php?page=onboarding');
        }
        unset($_SESSION['onboarding_input']);
        flash('success', 'Setup skipped. Auto-replies are off; generate or manage your API keys below.');
        redirect_to('index.php?page=api-keys');
    }

    [$ownerName, $ownerError] = onboarding_owner_name(
        isset($_POST['owner_name']) ? (string) $_POST['owner_name'] : null,
        isset($user['name']) ? (string) $user['name'] : null,
        $rawMode
    );
    if ($ownerError !== null) {
        $preserveInput();
        flash('error', $ownerError);
        redirect_to('index.php?page=onboarding');
    }

    // Session storage is a server/deployment decision, not an onboarding
    // question. Any storage_driver input is ignored; the encrypted-database
    // default stays, and the worker is never asked to switch drivers here.

    $aiApiKey = trim((string) ($_POST['ai_api_key'] ?? ''));
    $providerConfig = null;
    if ($aiApiKey !== '' && $rawMode === 'personal') {
        $providerConfig = onboarding_provider_config(
            isset($_POST['ai_provider']) ? (string) $_POST['ai_provider'] : null,
            isset($_POST['ai_endpoint']) ? (string) $_POST['ai_endpoint'] : null
        );
        if ($providerConfig === null) {
            $preserveInput();
            flash('error', 'Please choose a valid AI provider, or leave the API key blank to configure it later.');
            redirect_to('index.php?page=onboarding');
        }
    }

    $pdo->beginTransaction();
    try {
        if ($providerConfig !== null) {
            // Only an explicitly supplied key changes provider priority and
            // endpoint; otherwise existing settings are preserved as-is.
            $pdo->prepare(
                'INSERT INTO ai_agent_settings (user_id, enabled, auto_reply_enabled, provider_priority, agent_mode, owner_name, custom_endpoint, custom_model)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                   enabled = VALUES(enabled),
                   auto_reply_enabled = VALUES(auto_reply_enabled),
                   provider_priority = VALUES(provider_priority),
                   agent_mode = VALUES(agent_mode),
                   owner_name = VALUES(owner_name),
                   custom_endpoint = IF(CHAR_LENGTH(VALUES(custom_endpoint)) > 0, VALUES(custom_endpoint), custom_endpoint),
                   custom_model = IF(CHAR_LENGTH(VALUES(custom_model)) > 0, VALUES(custom_model), custom_model)'
            )->execute([
                $userId,
                $flags['enabled'],
                $flags['auto_reply_enabled'],
                $providerConfig['provider'],
                $flags['agent_mode'],
                $ownerName,
                $providerConfig['endpoint'] ?? '',
                $providerConfig['model'] ?? '',
            ]);
        } else {
            $pdo->prepare(
                'INSERT INTO ai_agent_settings (user_id, enabled, auto_reply_enabled, agent_mode, owner_name)
                 VALUES (?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                   enabled = VALUES(enabled),
                   auto_reply_enabled = VALUES(auto_reply_enabled),
                   agent_mode = VALUES(agent_mode),
                   owner_name = VALUES(owner_name)'
            )->execute([
                $userId,
                $flags['enabled'],
                $flags['auto_reply_enabled'],
                $flags['agent_mode'],
                $ownerName,
            ]);
        }

        if ($providerConfig !== null) {
            $encryptedKey = encrypt_credential($aiApiKey);
            // Dedupe: the deterministic onboarding label identifies the key
            // this flow owns, so a resubmit/double-click updates it instead
            // of inserting another row. Other keys for the same provider
            // (failover keys added later) are untouched.
            $existingStmt = $pdo->prepare(
                'SELECT id FROM ai_provider_keys WHERE user_id = ? AND provider = ? AND label = ? ORDER BY id ASC LIMIT 1'
            );
            $existingStmt->execute([$userId, $providerConfig['provider'], $providerConfig['label']]);
            $existingKeyId = $existingStmt->fetchColumn();
            if ($existingKeyId !== false) {
                $pdo->prepare(
                    'UPDATE ai_provider_keys
                     SET api_key = ?, model = ?, endpoint = ?, priority = 1, is_active = 1, status = "active", fail_count = 0, last_error = NULL
                     WHERE id = ? AND user_id = ?'
                )->execute([
                    $encryptedKey,
                    $providerConfig['model'],
                    $providerConfig['endpoint'],
                    (int) $existingKeyId,
                    $userId,
                ]);
            } else {
                $pdo->prepare(
                    'INSERT INTO ai_provider_keys (user_id, provider, label, api_key, model, endpoint, priority, is_active, status)
                     VALUES (?, ?, ?, ?, ?, ?, 1, 1, "active")'
                )->execute([
                    $userId,
                    $providerConfig['provider'],
                    $providerConfig['label'],
                    $encryptedKey,
                    $providerConfig['model'],
                    $providerConfig['endpoint'],
                ]);
            }

            $col = $providerConfig['settings_column'];
            $pdo->prepare("UPDATE ai_agent_settings SET {$col} = ? WHERE user_id = ?")
                ->execute([$encryptedKey, $userId]);
        }

        $pdo->prepare('UPDATE users SET onboarding_completed = 1, workspace_mode = ?, crm_enabled = ? WHERE id = ?')->execute([$rawMode, $rawMode === 'crm' ? 1 : 0, $userId]);
        $pdo->commit();
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $preserveInput();
        flash('error', 'Failed to save workspace setup. Please try again.');
        redirect_to('index.php?page=onboarding');
    }

    unset($_SESSION['onboarding_input']);
    if ($rawMode === 'api_only') {
        flash('success', 'REST API & Webhooks gateway configured. Generate or manage your API keys below.');
        redirect_to('index.php?page=api-keys');
    } else {
        flash('success', 'Workspace configured. Connect your WhatsApp number to get started.');
        redirect_to('index.php?page=device');
    }
}

if (($page === 'settings-security' || $page === 'security' || ($page === 'settings' && isset($_POST['action']))) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $result = handle_security_post_action(
        (int) $user['id'],
        (string) ($user['email'] ?? ''),
        (string) ($_POST['action'] ?? ''),
        $_POST,
        $_SESSION
    );
    if ($result['message'] !== '') {
        flash($result['status'], $result['message']);
    }
    redirect_to($result['redirect']);
}

if ($page === 'webhook' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $isAjax = index_is_ajax(false);
    $reauth = verify_action_reauth((int) $user['id'], (string) ($user['email'] ?? ''), $_POST, $_SESSION);
    if (!$reauth['ok']) {
        if ($isAjax) {
            json_response(['ok' => false, 'requires_reauth' => true, 'error' => $reauth['error']], 403);
        }
        flash('error', $reauth['error']);
        redirect_to('index.php?page=webhooks');
    }
    try {
        $targetUrl = validate_webhook_url($_POST['target_url'] ?? null);
    } catch (InvalidArgumentException $exception) {
        if ($isAjax) {
            json_response(['ok' => false, 'error' => $exception->getMessage()], 422);
        }
        flash('error', $exception->getMessage());
        redirect_to('index.php?page=webhooks');
    }

    $stmtOld = Database::pdo()->prepare('SELECT secret, secret_alt FROM webhooks WHERE user_id = ? LIMIT 1');
    $stmtOld->execute([(int) $user['id']]);
    $current = $stmtOld->fetch() ?: [];

    $rawSecret = trim((string) ($_POST['secret'] ?? ''));
    $secretAlt = !empty($current['secret_alt']) ? encrypt_credential_if_plain((string) $current['secret_alt']) : null;
    $secretRotatedAt = null;
    $generatedNewSecret = null;

    if (isset($_POST['rotate_secret']) || (isset($_POST['enabled']) && $targetUrl && is_masked_secret_value($rawSecret) && empty($current['secret']))) {
        $newSecret = bin2hex(random_bytes(32));
        if (!empty($current['secret'])) {
            $secretAlt = encrypt_credential_if_plain((string) $current['secret']);
            $secretRotatedAt = date('Y-m-d H:i:s');
        }
        $secretToStore = encrypt_credential($newSecret);
        $generatedNewSecret = $newSecret;
        if (!$isAjax) {
            $_SESSION['new_webhook_secret'] = $newSecret;
        }
    } elseif (is_masked_secret_value($rawSecret)) {
        $secretToStore = !empty($current['secret']) ? encrypt_credential_if_plain((string) $current['secret']) : null;
    } else {
        $secretToStore = encrypt_credential($rawSecret);
    }

    $webhookFormat = (($_POST['format'] ?? 'gateway') === 'meta') ? 'meta' : 'gateway';
    $webhookEnabledSave = isset($_POST['enabled']) && $targetUrl ? 1 : 0;
    $stmt = Database::pdo()->prepare(
        'INSERT INTO webhooks (user_id, target_url, secret, secret_alt, secret_rotated_at, enabled, format) VALUES (?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE target_url = VALUES(target_url), secret = VALUES(secret), secret_alt = VALUES(secret_alt), secret_rotated_at = COALESCE(VALUES(secret_rotated_at), secret_rotated_at), enabled = VALUES(enabled), format = VALUES(format)'
    );
    $stmt->execute([
        (int) $user['id'],
        $targetUrl,
        $secretToStore,
        $secretAlt,
        $secretRotatedAt,
        $webhookEnabledSave,
        $webhookFormat,
    ]);
    if ($isAjax) {
        json_response([
            'ok' => true,
            'message' => 'Webhook settings saved.',
            'webhook' => [
                'target_url' => (string) ($targetUrl ?? ''),
                'format' => $webhookFormat,
                'enabled' => (bool) $webhookEnabledSave,
                'has_secret' => !empty($secretToStore),
            ],
            'new_secret' => $generatedNewSecret,
        ]);
    }
    flash('success', 'Webhook settings saved.');
    redirect_to('index.php?page=webhooks');
}

if ($page === 'google-auth') {
    require dirname(__DIR__) . '/src/pages/google-auth.php';
    exit;
}

if ($page === 'google-contacts') {
    require dirname(__DIR__) . '/src/pages/google-contacts.php';
    exit;
}

if ($page === 'forgot-password') {
    require dirname(__DIR__) . '/src/pages/forgot-password.php';
    exit;
}

if ($page === 'privacy' || $page === 'privacy-policy') {
    require dirname(__DIR__) . '/src/pages/privacy.php';
    exit;
}

if ($page === 'terms' || $page === 'terms-of-service' || $page === 'tos') {
    require dirname(__DIR__) . '/src/pages/terms.php';
    exit;
}

if ($page === 'docs' || $page === 'documentation' || $page === 'api-docs') {
    require dirname(__DIR__) . '/src/pages/docs.php';
    exit;
}

if ($page === 'home') {
    require dirname(__DIR__) . '/src/pages/home.php';
    exit;
}

if ($page === 'api' || $page === 'messages' || $page === 'send') {
    require __DIR__ . '/api/send.php';
    exit;
}

if ($page === 'api-contacts' || $page === 'contacts-api') {
    require __DIR__ . '/api/contacts.php';
    exit;
}

if ($page === 'api-contacts-batch' || $page === 'contacts-batch') {
    require __DIR__ . '/api/contacts-batch.php';
    exit;
}

if ($page === 'api-groups' || $page === 'groups-api') {
    require __DIR__ . '/api/groups.php';
    exit;
}

if ($page === 'api-contacts-delete' || $page === 'contacts-delete') {
    require __DIR__ . '/api/contacts-delete.php';
    exit;
}

if ($page === 'security') {
    $qs = !empty($_GET['setup_2fa']) ? '&tab=security&setup_2fa=1' : '&tab=security';
    redirect_to('index.php?page=settings' . $qs);
}

if ($page === 'onboarding') {
    $user = require_auth();
    require dirname(__DIR__) . '/src/pages/onboarding.php';
    exit;
}

if ($isFragmentRequest) {
    header('Vary: X-WG-Fragment');
    header('Cache-Control: no-store, private');

    if (!in_array($page, index_fragment_allowlist(), true) || !in_array($page, $dashboardPages, true)) {
        json_response(['ok' => false, 'fallback' => true, 'error' => 'Page not enabled for fragment navigation.'], 400);
    }

    $user = current_user();
    if (!$user) {
        json_response(['ok' => false, 'redirect' => base_url('index.php?page=login'), 'error' => 'Authentication required.'], 401);
    }

    if ((int) ($user['onboarding_completed'] ?? 1) === 0) {
        json_response(['ok' => false, 'redirect' => base_url('index.php?page=onboarding')], 409);
    }

    $ctx = DashboardContext::forUser($user);
    if (!$ctx['isPersonalMode'] && in_array($page, ['chatbot', 'ai-agent', 'personal-assistant', 'tools', 'connectors', 'memory', 'app-store', 'presets', 'ai-credentials', 'ai-keys', 'bot-activity'], true)) {
        flash('info', 'Personal Assistant is off in this workspace mode. You can switch your workspace mode in Settings.');
        json_response(['ok' => false, 'redirect' => base_url('index.php?page=api-keys')], 403);
    }

    if ($page === 'crm' && !CrmSettings::gateAllows(CrmTeamRepository::resolveFromSession(Database::pdo(), $user, $_SESSION) !== null)) {
        flash('info', 'CRM is turned off. Enable it in Settings to use the inbox.');
        json_response(['ok' => false, 'redirect' => base_url('index.php?page=settings')], 403);
    }

    if ($page === 'crm-team') {
        $teamFragCtx = CrmTeamRepository::resolveFromSession(Database::pdo(), $user, $_SESSION);
        if (!CrmSettings::gateAllows($teamFragCtx !== null)) {
            flash('info', 'CRM is turned off. Enable it in Settings to manage your team.');
            json_response(['ok' => false, 'redirect' => base_url('index.php?page=settings')], 403);
        }
        if (!CrmPermissions::canViewTeam((string) $teamFragCtx['role'])) {
            flash('error', 'Only owners and supervisors can view the CRM team page.');
            json_response(['ok' => false, 'redirect' => base_url('index.php?page=crm')], 403);
        }
    }

    if (!defined('WG_FRAGMENT_REQUEST')) {
        define('WG_FRAGMENT_REQUEST', true);
    }

    $view = dirname(__DIR__) . '/src/pages/dashboard.php';
    ob_start();
    require $view;
    $content = ob_get_clean();

    $seo = seo_meta($page);
    $isCrmPage = $page === 'crm';
    $workspaceClass = 'flex-1 ' . ($isCrmPage ? 'overflow-hidden min-h-0' : 'overflow-y-auto overflow-x-hidden custom-scrollbar p-4 md:p-6 lg:p-7 overscroll-contain') . ' bg-[#FBFBFC]';
    $innerClass = $isCrmPage ? 'h-full flex flex-col min-h-0' : 'max-w-6xl mx-auto space-y-6';

    json_response([
        'ok'              => true,
        'page'            => $page,
        'title'           => $seo['title'],
        'nav_title'       => index_dashboard_nav_label($page),
        'workspace_class' => $workspaceClass,
        'inner_class'     => $innerClass,
        'flashes'         => flashes(),
        'html'            => $content,
    ]);
}

if (!in_array($page, $publicPages, true)) {
    $user = require_auth();
    if ((int) ($user['onboarding_completed'] ?? 1) === 0 && in_array($page, $dashboardPages, true)) {
        redirect_to('index.php?page=onboarding');
    }
}

if (in_array($page, $dashboardPages, true)) {
    header('Vary: X-WG-Fragment');
}

$view = match (true) {
    $page === 'login' => dirname(__DIR__) . '/src/pages/login.php',
    $page === 'register' => dirname(__DIR__) . '/src/pages/register.php',
    $page === 'docs' => dirname(__DIR__) . '/src/pages/docs.php',
    in_array($page, $dashboardPages, true) => dirname(__DIR__) . '/src/pages/dashboard.php',
    default => dirname(__DIR__) . '/src/pages/dashboard.php',
};

ob_start();
require $view;
$content = ob_get_clean();

require dirname(__DIR__) . '/src/pages/layout.php';


