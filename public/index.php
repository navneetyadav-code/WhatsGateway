<?php

declare(strict_types=1);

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
 *     campaigns (broadcasts), chatbot (auto-reply rules), webhooks (notifications), audit (logs)
 *   - POST handlers: credentials, api-key-rotate, api-key-status, api-key-limits, api-key-delete,
 *     message-send, message-retry, message-cancel, contact-create, contact-import,
 *     contact-delete, campaign-create, chatbot-create, chatbot-status, chatbot-delete, webhook, logout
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
    $page = current_user() !== null ? 'dashboard' : 'home';
}

// 301 Permanent Redirect for legacy /index.php?page=foo to professional /foo
if ($_SERVER['REQUEST_METHOD'] === 'GET'
    && !empty($_GET['page'])
    && str_contains($_SERVER['REQUEST_URI'] ?? '', 'index.php')
    && !isset($_GET['code'])
    && !isset($_GET['state'])
) {
    $targetPage = (string) $_GET['page'];
    $queryParams = $_GET;
    unset($queryParams['page']);
    $queryString = http_build_query($queryParams);
    $cleanTarget = ($targetPage === 'dashboard' ? '' : $targetPage) . ($queryString !== '' ? '?' . $queryString : '');
    header('HTTP/1.1 301 Moved Permanently');
    redirect_to($cleanTarget);
}

$publicPages = ['login', 'register', 'docs', 'forgot-password', 'google-auth', 'google-contacts', 'privacy', 'privacy-policy', 'terms', 'terms-of-service', 'tos', 'home', 'api', 'send', 'messages', 'api-contacts', 'contacts-api', 'api-contacts-batch', 'contacts-batch', 'api-contacts-delete', 'contacts-delete', 'api-groups', 'groups-api'];
$dashboardPages = ['dashboard', 'live-chat', 'message', 'groups', 'device', 'api-keys', 'queue', 'contacts', 'feedback', 'webhooks', 'campaigns', 'audit', 'bot-activity', 'chatbot', 'ai-agent', 'knowledge', 'tools', 'connectors', 'app-store', 'presets', 'escalations', 'security', 'ai-credentials', 'ai-keys', 'memory', 'training', 'settings'];

if ($page === 'logout' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    logout_user();
    redirect_to('index.php?page=login');
}

if ($page === 'credentials' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $reauth = verify_action_reauth((int) $user['id'], (string) ($user['email'] ?? ''), $_POST, $_SESSION);
    if (!$reauth['ok']) {
        if (index_is_ajax()) {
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
        $_SESSION['new_api_credentials'] = $creds;
        flash('success', 'New API key generated successfully. Copy it now; the secret is shown once.');
    } catch (InvalidArgumentException $e) {
        flash('error', $e->getMessage());
    }
    redirect_to('index.php?page=api-keys');
}

if ($page === 'api-key-regenerate' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $reauth = verify_action_reauth((int) $user['id'], (string) ($user['email'] ?? ''), $_POST, $_SESSION);
    if (!$reauth['ok']) {
        flash('error', $reauth['error']);
        redirect_to('index.php?page=api-keys');
    }
    $scopes = $_POST['scopes'] ?? [];
    $expiresAt = isset($_POST['expires_at']) ? trim((string) $_POST['expires_at']) : null;
    try {
        $creds = regenerate_api_credentials((int) $user['id'], $scopes, $expiresAt !== '' ? $expiresAt : null);
        $_SESSION['new_api_credentials'] = $creds;
        flash('success', 'API key regenerated. All previous API keys have been revoked.');
    } catch (InvalidArgumentException $e) {
        flash('error', $e->getMessage());
    }
    redirect_to('index.php?page=api-keys');
}

if ($page === 'api-key-rotate' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $reauth = verify_action_reauth((int) $user['id'], (string) ($user['email'] ?? ''), $_POST, $_SESSION);
    if (!$reauth['ok']) {
        flash('error', $reauth['error']);
        redirect_to('index.php?page=api-keys');
    }
    $creds = rotate_api_key((int) $user['id'], (int) ($_POST['id'] ?? 0));
    if ($creds === null) {
        flash('error', 'That API key could not be rotated. Only your own active keys can be rotated.');
    } else {
        $_SESSION['new_api_credentials'] = $creds;
        flash('success', 'API key rotated. The old secret no longer works; copy the new one now, it is shown once.');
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
        $queuedCount = 0;

        $enqueueForRecipient = static function (string $recipientPhone, string $recipientMessage) use ($user, $savedAttachments, $isHumanize, &$queuedCount) {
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
            if (!$groupId) throw new Exception('Group selection or Group JID required');
            $groupId = normalize_phone($groupId);
            $enqueueForRecipient($groupId, $message);
        } elseif ($type === 'campaign') {
            $campaignId = (int) ($_POST['campaign_id'] ?? 0);
            $contacts = campaign_contacts((int) $user['id'], $campaignId);
            foreach ($contacts as $contact) {
                $formattedMsg = apply_contact_template($message, $contact);
                $enqueueForRecipient($contact['phone'], $formattedMsg);
            }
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

if ($page === 'contact-create' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    try {
        ContactService::upsert((int) $user['id'], [
            'name' => trim((string) ($_POST['name'] ?? 'Contact')),
            'phone' => trim((string) ($_POST['phone'] ?? '')),
            'opt_in' => isset($_POST['opt_in']) ? 1 : 0,
            'notes' => trim((string) ($_POST['notes'] ?? '')) ?: null,
        ]);
        flash('success', 'Contact saved.');
    } catch (Throwable $e) {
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
        $stmt = $pdo->prepare(
            'INSERT INTO contacts (user_id, name, phone, opt_in, notes) VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE name = VALUES(name), opt_in = VALUES(opt_in), notes = VALUES(notes)'
        );

        foreach ($rowsToInsert as $record) {
            $stmt->execute([
                (int) $user['id'],
                $record['name'],
                $record['phone'],
                $record['opt_in'],
                $record['notes'],
            ]);
            $imported++;
        }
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
    $stmt = Database::pdo()->prepare('DELETE FROM contacts WHERE id = ? AND user_id = ?');
    $stmt->execute([(int) ($_POST['id'] ?? 0), (int) $user['id']]);
    redirect_to('index.php?page=contacts');
}

if ($page === 'campaign-create' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $name = trim((string) ($_POST['name'] ?? 'Campaign'));
    $template = trim((string) ($_POST['message_template'] ?? ''));

    if ($template === '') {
        flash('error', 'Campaign message cannot be empty.');
        redirect_to('index.php?page=campaigns');
    }

    $scheduledAt = null;
    $scheduleInput = trim((string) ($_POST['scheduled_at'] ?? ''));
    if ($scheduleInput !== '') {
        $timestamp = strtotime($scheduleInput);
        if ($timestamp !== false && $timestamp > time()) {
            $scheduledAt = date('Y-m-d H:i:s', $timestamp);
        }
    }

    $attachment = null;
    if (!empty($_FILES['attachment']) && $_FILES['attachment']['error'] !== UPLOAD_ERR_NO_FILE) {
        try {
            $saved = save_uploaded_media($_FILES['attachment']);
            $attachment = [
                'path' => $saved['path'],
                'name' => $saved['name'],
                'type' => $saved['type'],
                'mime' => $saved['mime'],
            ];
        } catch (Throwable $uploadException) {
            flash('error', $uploadException->getMessage());
            redirect_to('index.php?page=campaigns');
        }
    }

    $campaignId = create_campaign((int) $user['id'], $name, $template, $scheduledAt, $attachment);
    if ($scheduledAt) {
        flash('success', "Campaign #{$campaignId} scheduled for " . date('M j, Y g:i A', strtotime($scheduledAt)) . ".");
    } else {
        flash('success', "Campaign #{$campaignId} queued for opted-in contacts.");
    }
    redirect_to('index.php?page=campaigns&tab=ledger');
}

if ($page === 'campaign-pause' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $campaignId = (int) ($_POST['campaign_id'] ?? 0);
    if ($campaignId > 0) {
        pause_campaign((int) $user['id'], $campaignId);
        flash('success', "Campaign #{$campaignId} has been paused.");
    }
    redirect_to('index.php?page=campaigns&tab=ledger');
}

if ($page === 'campaign-resume' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $campaignId = (int) ($_POST['campaign_id'] ?? 0);
    if ($campaignId > 0) {
        resume_campaign((int) $user['id'], $campaignId);
        try {
            worker_request('POST', 'queue/notify', ['user_id' => (int) $user['id']], 1);
        } catch (\Throwable $e) {}
        flash('success', "Campaign #{$campaignId} has been resumed.");
    }
    redirect_to('index.php?page=campaigns&tab=ledger');
}

if ($page === 'campaign-cancel' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $campaignId = (int) ($_POST['campaign_id'] ?? 0);
    if ($campaignId > 0) {
        cancel_campaign((int) $user['id'], $campaignId);
        flash('success', "Campaign #{$campaignId} and all pending dispatches were cancelled.");
    }
    redirect_to('index.php?page=campaigns&tab=ledger');
}

if ($page === 'campaign-resend' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $campaignId = (int) ($_POST['campaign_id'] ?? 0);
    if ($campaignId > 0) {
        $newId = resend_campaign((int) $user['id'], $campaignId);
        if ($newId) {
            flash('success', "Campaign duplicated and queued as #{$newId}.");
        } else {
            flash('error', "Could not resend campaign #{$campaignId}.");
        }
    }
    redirect_to('index.php?page=campaigns&tab=ledger');
}

if ($page === 'campaign-test-send' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $phone = trim((string) ($_POST['test_phone'] ?? ''));
    $testName = trim((string) ($_POST['test_name'] ?? 'Preview Contact'));
    $template = trim((string) ($_POST['message_template'] ?? ''));

    if ($phone === '') {
        flash('error', 'Test recipient phone number is required.');
        redirect_to('index.php?page=campaigns&tab=test');
    }
    if ($template === '') {
        flash('error', 'Message template cannot be empty.');
        redirect_to('index.php?page=campaigns&tab=test');
    }

    $phone = normalize_phone($phone);
    $formattedMsg = apply_contact_template($template, ['name' => $testName, 'phone' => $phone]);

    $payload = [
        'source' => 'campaign_test',
        'type' => 'text',
    ];

    if (!empty($_FILES['attachment']) && $_FILES['attachment']['error'] !== UPLOAD_ERR_NO_FILE) {
        try {
            $saved = save_uploaded_media($_FILES['attachment']);
            $payload['attachment'] = [
                'path' => $saved['path'],
                'name' => $saved['name'],
                'type' => $saved['type'],
                'mime' => $saved['mime'],
            ];
            $payload['type'] = $saved['type'];
        } catch (Throwable $uploadException) {
            flash('error', $uploadException->getMessage());
            redirect_to('index.php?page=campaigns&tab=test');
        }
    }

    try {
        enqueue_message((int) $user['id'], null, $phone, $formattedMsg, $payload, 10);
        try {
            worker_request('POST', 'queue/notify', ['user_id' => (int) $user['id']], 1);
        } catch (\Throwable $e) {}
        flash('success', "Test message dispatched to {$phone} with priority queue.");
    } catch (\Throwable $e) {
        flash('error', 'Failed to dispatch test message: ' . $e->getMessage());
    }
    redirect_to('index.php?page=campaigns&tab=test');
}

if ($page === 'ai-agent-save' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $userId = (int) $user['id'];
    $pdo = Database::pdo();

    $enabled = isset($_POST['enabled']) ? 1 : 0;
    $autoReplyEnabled = isset($_POST['auto_reply_enabled']) ? 1 : 0;
    // Customer Support mode is removed. Personal is the only agent mode; a
    // stale support form submission parks the agent disabled on personal so
    // it can never start auto-replying (as support or as personal).
    $submittedAgentMode = trim((string) ($_POST['agent_mode'] ?? ''));
    $agentMode = 'personal';
    if ($submittedAgentMode === 'support') {
        $enabled = 0;
        $autoReplyEnabled = 0;
    }
    // Feedback surveys were a support feature; always off now.
    $feedbackEnabled = 0;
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
        'INSERT INTO ai_agent_settings (user_id, enabled, provider_priority, gemini_api_key, groq_api_key, custom_api_key, openrouter_api_key, gemini_model, groq_model, custom_model, custom_endpoint, openrouter_model, system_prompt, temperature, max_tokens, auto_reply_enabled, agent_mode, feedback_enabled, is_always_on, owner_name)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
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
           feedback_enabled = VALUES(feedback_enabled),
           is_always_on = VALUES(is_always_on),
           owner_name = VALUES(owner_name)'
    );
    $encGeminiKey = $geminiKey !== '' ? encrypt_credential($geminiKey) : '';
    $encGroqKey = $groqKey !== '' ? encrypt_credential($groqKey) : '';
    $encCustomKey = $customKey !== '' ? encrypt_credential($customKey) : '';

    $stmt->execute([
        $userId, $enabled, $providerPriority, $encGeminiKey, $encGroqKey, $encCustomKey, $encCustomKey,
        $saveGeminiModel, $saveGroqModel, $saveCustomModel, $saveCustomEndpoint, $saveCustomModel, $systemPrompt, $temperature, $maxTokens, $autoReplyEnabled,
        $agentMode, $feedbackEnabled, $isAlwaysOn, $ownerName
    ]);

    if ($previousAgentMode !== $agentMode) {
        // Rotate session_uuid on mode switch so prior-mode conversation history never leaks across modes
        $pdo->prepare("UPDATE chat_conversations SET session_uuid = CONCAT('SES-', DATE_FORMAT(NOW(), '%Y%m%d'), '-', UPPER(LEFT(REPLACE(UUID(), '-', ''), 6))), consecutive_bot_replies = 0, awaiting_feedback = 0 WHERE user_id = ?")
            ->execute([$userId]);
    }

    if ($agentMode === 'personal') {
        // STRICT ISOLATION: Unpause conversations and auto-resolve any active escalations
        $pdo->prepare("UPDATE chat_conversations SET status = 'open', bot_paused = 0, escalation_reason = NULL, awaiting_feedback = 0 WHERE user_id = ? AND (status = 'escalated' OR bot_paused = 1)")
            ->execute([$userId]);
        $pdo->prepare("UPDATE chat_escalations SET status = 'resolved', resolved_at = NOW(), resolved_by = 'Switched to Personal Mode' WHERE user_id = ? AND status = 'active'")
            ->execute([$userId]);
    }

    // Persist tools_config updates (admin_phones, personal_system_prompt, internal prompts, screening_policy, voice_stt)
    if (isset($_POST['admin_phones']) || isset($_POST['personal_system_prompt']) || isset($_POST['support_internal_prompt']) || isset($_POST['personal_internal_prompt']) || isset($_POST['screening_policy']) || isset($_POST['voice_stt_submitted'])) {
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
        if (isset($_POST['support_internal_prompt'])) {
            $existingCfg['support_internal_prompt'] = trim((string) $_POST['support_internal_prompt']);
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

    flash('success', 'Personal AI Assistant configuration updated successfully.');
    redirect_to('index.php?page=personal-assistant');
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

if ($page === 'ai-knowledge-create' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $userId = (int) $user['id'];
    $pdo = Database::pdo();

    $title = trim((string) ($_POST['title'] ?? ''));
    $content = trim((string) ($_POST['content'] ?? ''));

    if ($title === '' || $content === '') {
        flash('error', 'Title and content are required.');
        redirect_to('index.php?page=knowledge');
    }

    $stmt = $pdo->prepare('INSERT INTO ai_knowledge_chunks (user_id, title, content, is_active) VALUES (?, ?, ?, 1)');
    $stmt->execute([$userId, $title, $content]);

    flash('success', 'Knowledge chunk added to RAG database.');
    redirect_to('index.php?page=knowledge');
}

if ($page === 'ai-knowledge-delete' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $userId = (int) $user['id'];
    $id = (int) ($_POST['id'] ?? 0);

    $stmt = Database::pdo()->prepare('DELETE FROM ai_knowledge_chunks WHERE id = ? AND user_id = ?');
    $stmt->execute([$id, $userId]);

    flash('success', 'Knowledge chunk deleted.');
    redirect_to('index.php?page=knowledge');
}

if ($page === 'ai-knowledge-update' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $userId = (int) $user['id'];
    $id = (int) ($_POST['id'] ?? 0);
    $title = trim((string) ($_POST['title'] ?? ''));
    $content = trim((string) ($_POST['content'] ?? ''));

    $isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
              || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');

    if ($id <= 0 || $title === '' || $content === '') {
        if ($isAjax) {
            json_response(['success' => false, 'error' => 'Title and content are required.'], 422);
        }
        flash('error', 'Title and content are required.');
        redirect_to('index.php?page=knowledge');
    }

    $stmt = Database::pdo()->prepare(
        'UPDATE ai_knowledge_chunks 
         SET title = ?, content = ?, embedding = NULL, updated_at = NOW() 
         WHERE id = ? AND user_id = ?'
    );
    $stmt->execute([$title, $content, $id, $userId]);

    if ($isAjax) {
        json_response([
            'success' => true,
            'message' => 'Knowledge document updated successfully.',
            'chunk' => [
                'id' => $id,
                'title' => $title,
                'content' => $content,
                'char_count' => mb_strlen($content),
            ]
        ]);
    }

    flash('success', 'Knowledge document updated successfully.');
    redirect_to('index.php?page=knowledge');
}

if ($page === 'escalation-resolve' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $userId = (int) $user['id'];
    $id = (int) ($_POST['id'] ?? 0);
    $pdo = Database::pdo();

    $stmt = $pdo->prepare("UPDATE chat_escalations SET status = 'resolved', resolved_at = NOW(), resolved_by = ? WHERE id = ? AND user_id = ?");
    $stmt->execute([$user['name'] ?? 'Admin', $id, $userId]);

    flash('success', 'Escalation incident marked as resolved.');
    redirect_to('index.php?page=escalations');
}

if ($page === 'session-auto-sleep' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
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
    $rawDriver = trim((string) ($_POST['storage_driver'] ?? 'database_encrypted'));
    $driver = ($rawDriver === 'persistent_disk') ? 'persistent_disk' : 'database_encrypted';

    try {
        $res = apply_storage_driver_change((int) $user['id'], $driver);
        $driverName = $driver === 'persistent_disk' ? 'Persistent Disk' : 'Encrypted Database';
        if (!empty($res['warning'])) {
            flash('warning', "Storage driver updated to {$driverName}. Warning: {$res['warning']}");
        } else {
            flash('success', "Session memory storage driver updated to {$driverName}.");
        }
    } catch (\Throwable $e) {
        flash('error', 'Failed to update storage driver: ' . $e->getMessage());
    }

    redirect_to('index.php?page=settings');
}

if ($page === 'settings-profile' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $pdo = Database::pdo();
    Profile::ensureColumn($pdo);
    $name = trim((string) ($_POST['name'] ?? ''));
    if ($name === '' || mb_strlen($name) > 80) {
        flash('error', 'Please enter a display name (80 characters max).');
        redirect_to('index.php?page=settings');
    }
    try {
        if (!empty($_POST['remove_photo'])) {
            $pdo->prepare('UPDATE users SET name = ?, avatar_data = NULL WHERE id = ?')->execute([$name, (int) $user['id']]);
        } elseif (!empty($_POST['photo_data'])) {
            // Browser-canvas cropped 256px JPEG (works without GD/Imagick);
            // fully re-validated + metadata-stripped server-side.
            $avatar = Profile::processClientData((string) $_POST['photo_data']);
            $pdo->prepare('UPDATE users SET name = ?, avatar_data = ? WHERE id = ?')->execute([$name, $avatar, (int) $user['id']]);
        } elseif (!empty($_FILES['photo']) && ($_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $avatar = Profile::processUpload($_FILES['photo']);
            $pdo->prepare('UPDATE users SET name = ?, avatar_data = ? WHERE id = ?')->execute([$name, $avatar, (int) $user['id']]);
        } else {
            $pdo->prepare('UPDATE users SET name = ? WHERE id = ?')->execute([$name, (int) $user['id']]);
        }
        flash('success', 'Profile updated.');
    } catch (Throwable $e) {
        flash('error', $e->getMessage());
    }
    redirect_to('index.php?page=settings');
}

if ($page === 'settings-timezone' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $tz = trim((string) ($_POST['timezone'] ?? 'Asia/Kolkata'));
    if (!Timezone::isValid($tz)) {
        $tz = 'Asia/Kolkata';
    }
    $pdo = Database::pdo();
    ensure_user_timezone_column($pdo);
    Timezone::save((int) $user['id'], $tz);
    flash('success', "Timezone updated to {$tz}. All timestamps now show in your local time.");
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

if ($page === 'settings-workspace-mode' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = require_auth();
    verify_csrf();
    $userId = (int) $user['id'];
    // Customer Support mode is removed: missing, invalid, and legacy
    // 'support' submissions all land on api_only (no auto-reply).
    $rawMode = trim((string) ($_POST['workspace_mode'] ?? 'api_only'));
    if (!in_array($rawMode, ['personal', 'api_only'], true)) {
        $rawMode = 'api_only';
    }

    $pdo = Database::pdo();
    $pdo->prepare('UPDATE users SET workspace_mode = ? WHERE id = ?')->execute([$rawMode, $userId]);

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
        $pdo->prepare("UPDATE chat_conversations SET session_uuid = CONCAT('SES-', DATE_FORMAT(NOW(), '%Y%m%d'), '-', UPPER(LEFT(REPLACE(UUID(), '-', ''), 6))), consecutive_bot_replies = 0, awaiting_feedback = 0 WHERE user_id = ?")
            ->execute([$userId]);
    }
    if ($agentMode === 'personal' || $previousAgentMode === 'support') {
        $pdo->prepare("UPDATE chat_conversations SET status = 'open', bot_paused = 0, escalation_reason = NULL, awaiting_feedback = 0 WHERE user_id = ? AND (status = 'escalated' OR bot_paused = 1)")
            ->execute([$userId]);
        $pdo->prepare("UPDATE chat_escalations SET status = 'resolved', resolved_at = NOW(), resolved_by = 'Switched to Personal Mode' WHERE user_id = ? AND status = 'active'")
            ->execute([$userId]);
    }

    $modeLabels = [
        'api_only' => 'REST API & Webhooks Only',
        'personal' => 'Personal AI Assistant',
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
            $pdo->prepare('UPDATE users SET onboarding_completed = 1, workspace_mode = ? WHERE id = ?')
                ->execute([$rawMode, $userId]);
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
    if ($aiApiKey !== '' && $rawMode !== 'api_only') {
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

        $pdo->prepare('UPDATE users SET onboarding_completed = 1, workspace_mode = ? WHERE id = ?')->execute([$rawMode, $userId]);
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
    $reauth = verify_action_reauth((int) $user['id'], (string) ($user['email'] ?? ''), $_POST, $_SESSION);
    if (!$reauth['ok']) {
        flash('error', $reauth['error']);
        redirect_to('index.php?page=webhooks');
    }
    try {
        $targetUrl = validate_webhook_url($_POST['target_url'] ?? null);
    } catch (InvalidArgumentException $exception) {
        flash('error', $exception->getMessage());
        redirect_to('index.php?page=webhooks');
    }

    $stmtOld = Database::pdo()->prepare('SELECT secret, secret_alt FROM webhooks WHERE user_id = ? LIMIT 1');
    $stmtOld->execute([(int) $user['id']]);
    $current = $stmtOld->fetch() ?: [];

    $rawSecret = trim((string) ($_POST['secret'] ?? ''));
    $secretAlt = !empty($current['secret_alt']) ? encrypt_credential_if_plain((string) $current['secret_alt']) : null;
    $secretRotatedAt = null;

    if (isset($_POST['rotate_secret']) || (isset($_POST['enabled']) && $targetUrl && is_masked_secret_value($rawSecret) && empty($current['secret']))) {
        $newSecret = bin2hex(random_bytes(32));
        if (!empty($current['secret'])) {
            $secretAlt = encrypt_credential_if_plain((string) $current['secret']);
            $secretRotatedAt = date('Y-m-d H:i:s');
        }
        $secretToStore = encrypt_credential($newSecret);
        $_SESSION['new_webhook_secret'] = $newSecret;
    } elseif (is_masked_secret_value($rawSecret)) {
        $secretToStore = !empty($current['secret']) ? encrypt_credential_if_plain((string) $current['secret']) : null;
    } else {
        $secretToStore = encrypt_credential($rawSecret);
    }

    $webhookFormat = (($_POST['format'] ?? 'gateway') === 'meta') ? 'meta' : 'gateway';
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
        isset($_POST['enabled']) && $targetUrl ? 1 : 0,
        $webhookFormat,
    ]);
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

if (!in_array($page, $publicPages, true)) {
    $user = require_auth();
    if ((int) ($user['onboarding_completed'] ?? 1) === 0 && in_array($page, $dashboardPages, true)) {
        redirect_to('index.php?page=onboarding');
    }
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


