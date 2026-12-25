<?php

declare(strict_types=1);

/**
 * Meta WhatsApp Cloud API compatibility layer.
 *
 * Lets any Meta Graph API client (e.g. a WhatsApp CRM) adopt WhatsGateway by
 * changing one base URL: WHATSAPP_GRAPH_BASE=https://<gateway> and using a
 * WhatsGateway API key as the Bearer token. Pure helpers here are unit-tested
 * offline; DB helpers take an optional PDO for testability.
 */

function meta_error_payload(string $message, int $code, ?int $subcode = null, string $type = 'OAuthException'): array
{
    $error = [
        'message' => $message,
        'type' => $type,
        'code' => $code,
    ];
    if ($subcode !== null) {
        $error['error_subcode'] = $subcode;
    }
    $error['fbtrace_id'] = 'wg' . bin2hex(random_bytes(8));
    return ['error' => $error];
}

function meta_error_response(string $message, int $httpStatus, int $code, ?int $subcode = null): never
{
    json_response(meta_error_payload($message, $code, $subcode), $httpStatus);
}

/** wamid-style ID for a queue row: stable, unique, Meta-shaped. */
function meta_wamid_for_queue(int $queueId): string
{
    return 'wamid.' . base64_encode(hash('sha256', 'whatsgateway:' . $queueId, true));
}

/** Normalise any provider ID to Meta wamid shape for webhooks. */
function meta_wamid(string $providerId): string
{
    $providerId = trim($providerId);
    if ($providerId === '') {
        return 'wamid.' . base64_encode(random_bytes(24));
    }
    if (str_starts_with($providerId, 'wamid.')) {
        return $providerId;
    }
    return 'wamid.' . base64_encode($providerId);
}

function meta_phone_number_id(int $userId): string
{
    // Stable per-account numeric ID (Meta IDs are numeric strings).
    return (string) (100000000000000 + $userId);
}

function meta_waba_id(int $userId): string
{
    return (string) (200000000000000 + $userId);
}

/**
 * Phone-number info in Meta shape. $session is the whatsapp_sessions row
 * (phone/push_name/status) or null; $userName is the account display name.
 */
function meta_phone_number_info(string $requestedId, ?array $session, string $userName): array
{
    $phone = preg_replace('/\D/', '', (string) ($session['phone'] ?? ''));
    $display = $phone !== '' ? '+' . $phone : '';
    return [
        'id' => $requestedId,
        'display_phone_number' => $display,
        'verified_name' => (string) ($session['push_name'] ?? '') !== ''
            ? (string) $session['push_name']
            : $userName,
        'quality_rating' => 'GREEN',
        'messaging_limit_tier' => 'TIER_1000',
        'code_verification_status' => 'VERIFIED',
        'platform_type' => 'CLOUD_API',
        'throughput' => ['level' => 'STANDARD'],
    ];
}

/* ------------------------------------------------------------------ media */

function meta_media_new_id(): string
{
    return bin2hex(random_bytes(16));
}

/**
 * Register a stored file as Meta media. Returns the media ID.
 * $attachment: {path, name, mime, size} as produced by Support media helpers.
 */
function meta_media_register(int $userId, array $attachment, string $source = 'upload', ?PDO $pdo = null): string
{
    $pdo ??= Database::pdo();
    $id = meta_media_new_id();
    $stmt = $pdo->prepare(
        'INSERT INTO meta_media (id, user_id, file_path, original_name, mime_type, file_size, source, expires_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 30 DAY))'
    );
    $stmt->execute([
        $id,
        $userId,
        (string) $attachment['path'],
        (string) ($attachment['name'] ?? ''),
        (string) ($attachment['mime'] ?? 'application/octet-stream'),
        (int) ($attachment['size'] ?? (is_file((string) $attachment['path']) ? filesize((string) $attachment['path']) : 0)),
        $source === 'inbound' ? 'inbound' : 'upload',
    ]);
    return $id;
}

/** Fetch media owned by $userId only. Returns row or null (expired = null). */
function meta_media_find(int $userId, string $mediaId, ?PDO $pdo = null): ?array
{
    $pdo ??= Database::pdo();
    try {
        $stmt = $pdo->prepare(
            'SELECT * FROM meta_media WHERE id = ? AND user_id = ? LIMIT 1'
        );
        $stmt->execute([$mediaId, $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        if (!empty($row['expires_at']) && strtotime((string) $row['expires_at']) < time()) {
            return null;
        }
        return $row;
    } catch (Throwable) {
        return null;
    }
}

function meta_media_info_payload(array $row, string $downloadUrl): array
{
    return [
        'messaging_product' => 'whatsapp',
        'url' => $downloadUrl,
        'mime_type' => (string) $row['mime_type'],
        'sha256' => is_file((string) $row['file_path']) ? hash_file('sha256', (string) $row['file_path']) : '',
        'file_size' => (int) $row['file_size'],
        'id' => (string) $row['id'],
    ];
}

/* -------------------------------------------------------------- templates */

function meta_template_row_to_payload(array $row): array
{
    $components = [];
    if (!empty($row['components'])) {
        $decoded = json_decode((string) $row['components'], true);
        if (is_array($decoded)) {
            $components = $decoded;
        }
    }
    return [
        'id' => (string) $row['id'],
        'name' => (string) $row['name'],
        'language' => (string) $row['language'],
        'category' => (string) $row['category'],
        'status' => (string) $row['status'],
        'components' => $components,
    ];
}

function meta_templates_list(int $userId, int $limit = 100, ?PDO $pdo = null): array
{
    return meta_templates_page($userId, $limit, null, null, $pdo)['data'];
}

/** Opaque template cursor: base64url(JSON{created_at,id}). */
function meta_template_cursor_encode(string $createdAt, string $id): string
{
    return rtrim(strtr(base64_encode(json_encode(['c' => $createdAt, 'i' => $id])), '+/', '-_'), '=');
}

/** @return array{c:string,i:string}|null */
function meta_template_cursor_decode(?string $cursor): ?array
{
    $cursor = trim((string) $cursor);
    if ($cursor === '') {
        return null;
    }
    $json = base64_decode(strtr($cursor, '-_', '+/'), true);
    $decoded = is_string($json) ? json_decode($json, true) : null;
    if (!is_array($decoded) || !isset($decoded['c'], $decoded['i'])) {
        throw new InvalidArgumentException('Invalid paging cursor.');
    }
    return ['c' => (string) $decoded['c'], 'i' => (string) $decoded['i']];
}

/**
 * Cursor-paginated template list (stable order created_at,id).
 * `after` returns rows after the cursor, `before` the page ending
 * before it. Cursors are real (previously empty strings), so clients
 * can detect and walk truncation. Limit clamps to 250.
 *
 * @return array{data:array,paging:array{cursors:array{before:string,after:string},has_more:bool,has_previous:bool}}
 */
function meta_templates_page(int $userId, int $limit = 100, ?string $after = null, ?string $before = null, ?PDO $pdo = null): array
{
    $pdo ??= Database::pdo();
    $limit = max(1, min(250, $limit));
    $afterCursor = meta_template_cursor_decode($after);
    $beforeCursor = meta_template_cursor_decode($before);
    try {
        $where = 'user_id = ?';
        $params = [$userId];
        $reverse = false;
        if ($afterCursor !== null) {
            $where .= ' AND (created_at > ? OR (created_at = ? AND id > ?))';
            array_push($params, $afterCursor['c'], $afterCursor['c'], $afterCursor['i']);
        } elseif ($beforeCursor !== null) {
            $where .= ' AND (created_at < ? OR (created_at = ? AND id < ?))';
            array_push($params, $beforeCursor['c'], $beforeCursor['c'], $beforeCursor['i']);
            $reverse = true;
        }
        $order = $reverse ? 'created_at DESC, id DESC' : 'created_at ASC, id ASC';
        $stmt = $pdo->prepare(
            "SELECT * FROM meta_templates WHERE {$where} ORDER BY {$order} LIMIT " . ($limit + 1)
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (InvalidArgumentException $e) {
        throw $e;
    } catch (Throwable) {
        $rows = [];
    }
    $hasMore = count($rows) > $limit;
    if ($hasMore) {
        $rows = array_slice($rows, 0, $limit);
    }
    if ($reverse) {
        $rows = array_reverse($rows);
    }
    $first = $rows[0] ?? null;
    $last = $rows !== [] ? $rows[count($rows) - 1] : null;
    return [
        'data' => array_map('meta_template_row_to_payload', $rows),
        'paging' => [
            'cursors' => [
                'before' => $first ? meta_template_cursor_encode((string) $first['created_at'], (string) $first['id']) : '',
                'after' => $last ? meta_template_cursor_encode((string) $last['created_at'], (string) $last['id']) : '',
            ],
            // In `before` mode the extra row proves an earlier page exists.
            'has_more' => $reverse ? false : $hasMore,
            'has_previous' => $reverse ? $hasMore : ($afterCursor !== null),
        ],
    ];
}

/** Create/upsert a template. Returns payload row. Throws InvalidArgumentException on bad input. */
function meta_template_create(int $userId, array $data, ?PDO $pdo = null): array
{
    $pdo ??= Database::pdo();
    $name = strtolower(trim((string) ($data['name'] ?? '')));
    if ($name === '' || !preg_match('/^[a-z0-9_]+$/', $name)) {
        throw new InvalidArgumentException('Template name must contain only lowercase letters, numbers and underscores.');
    }
    $language = trim((string) ($data['language'] ?? 'en_US')) ?: 'en_US';
    $category = strtoupper(trim((string) ($data['category'] ?? 'UTILITY')));
    if (!in_array($category, ['UTILITY', 'MARKETING', 'AUTHENTICATION'], true)) {
        throw new InvalidArgumentException('Template category must be UTILITY, MARKETING or AUTHENTICATION.');
    }
    $components = is_array($data['components'] ?? null) ? $data['components'] : [];
    if ($components === []) {
        throw new InvalidArgumentException('Template components are required.');
    }

    $existing = null;
    try {
        $stmt = $pdo->prepare('SELECT id FROM meta_templates WHERE user_id = ? AND name = ? AND language = ? LIMIT 1');
        $stmt->execute([$userId, $name, $language]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable) {
        $existing = null;
    }
    $id = $existing ? (string) $existing['id'] : meta_media_new_id();

    $stmt = $pdo->prepare(
        'INSERT INTO meta_templates (id, user_id, name, language, category, status, components)
         VALUES (?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE category = VALUES(category), status = VALUES(status), components = VALUES(components)'
    );
    $stmt->execute([
        $id, $userId, $name, $language, $category, 'APPROVED',
        json_encode($components, JSON_UNESCAPED_SLASHES),
    ]);

    return meta_template_row_to_payload([
        'id' => $id, 'name' => $name, 'language' => $language,
        'category' => $category, 'status' => 'APPROVED',
        'components' => json_encode($components),
    ]);
}

function meta_template_delete(int $userId, string $nameOrId, ?PDO $pdo = null): bool
{
    $pdo ??= Database::pdo();
    $stmt = $pdo->prepare('DELETE FROM meta_templates WHERE user_id = ? AND (id = ? OR name = ?)');
    $stmt->execute([$userId, $nameOrId, strtolower(trim($nameOrId))]);
    return $stmt->rowCount() > 0;
}

function meta_template_find(int $userId, string $name, string $language = '', ?PDO $pdo = null): ?array
{
    $pdo ??= Database::pdo();
    try {
        if ($language !== '') {
            $stmt = $pdo->prepare('SELECT * FROM meta_templates WHERE user_id = ? AND name = ? AND language = ? LIMIT 1');
            $stmt->execute([$userId, strtolower(trim($name)), $language]);
        } else {
            $stmt = $pdo->prepare('SELECT * FROM meta_templates WHERE user_id = ? AND name = ? ORDER BY created_at ASC LIMIT 1');
            $stmt->execute([$userId, strtolower(trim($name))]);
        }
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? meta_template_row_to_payload($row) : null;
    } catch (Throwable) {
        return null;
    }
}

/**
 * Render a stored template with Meta send parameters into plain text +
 * optional reply buttons. Returns [bodyText, buttons[{id,text}]].
 */
function meta_template_render(array $template, array $sendTemplate): array
{
    $bodyText = '';
    $buttons = [];
    $bodyParams = [];
    $buttonParams = [];
    foreach ((array) ($sendTemplate['components'] ?? []) as $component) {
        if (!is_array($component)) {
            continue;
        }
        $type = strtolower((string) ($component['type'] ?? ''));
        if ($type === 'body') {
            foreach ((array) ($component['parameters'] ?? []) as $param) {
                $bodyParams[] = (string) ($param['text'] ?? $param['currency']['fallback_value'] ?? $param['date_time']['fallback_value'] ?? '');
            }
        } elseif ($type === 'button') {
            $index = (int) ($component['index'] ?? 0);
            foreach ((array) ($component['parameters'] ?? []) as $param) {
                $buttonParams[$index] = (string) ($param['payload'] ?? $param['text'] ?? '');
            }
        }
    }

    foreach ((array) ($template['components'] ?? []) as $component) {
        if (!is_array($component)) {
            continue;
        }
        $type = strtoupper((string) ($component['type'] ?? ''));
        if ($type === 'BODY') {
            $text = (string) ($component['text'] ?? '');
            foreach ($bodyParams as $i => $value) {
                $text = str_replace('{{' . ($i + 1) . '}}', $value, $text);
            }
            $bodyText = trim($text);
        } elseif ($type === 'BUTTONS') {
            foreach ((array) ($component['buttons'] ?? []) as $i => $button) {
                if (!is_array($button)) {
                    continue;
                }
                $btnType = strtoupper((string) ($button['type'] ?? 'QUICK_REPLY'));
                if ($btnType === 'QUICK_REPLY') {
                    $buttons[] = [
                        'id' => $buttonParams[$i] ?? (string) ($button['text'] ?? ('btn_' . $i)),
                        'text' => mb_substr((string) ($button['text'] ?? ''), 0, 20),
                    ];
                }
            }
        }
    }
    return [$bodyText, array_slice($buttons, 0, 3)];
}

/* -------------------------------------------------------- webhook payloads */

/**
 * Build a Meta-shaped webhook payload from a gateway event.
 * $event: message.received|message.sent|message.delivered|message.read|message.failed
 * $payload: gateway payload (message.* fields as emitted by the worker)
 * $meta: {user_id, display_phone_number, phone_number_id, waba_id}
 * Returns null for events Meta has no shape for.
 */
function meta_webhook_payload(string $event, array $payload, array $meta): ?array
{
    $value = [
        'messaging_product' => 'whatsapp',
        'metadata' => [
            'display_phone_number' => (string) ($meta['display_phone_number'] ?? ''),
            'phone_number_id' => (string) ($meta['phone_number_id'] ?? ''),
        ],
    ];

    if ($event === 'message.received') {
        $msg = is_array($payload['message'] ?? null) ? $payload['message'] : [];
        $from = preg_replace('/\D/', '', (string) ($msg['from'] ?? ''));
        $type = (string) ($msg['type'] ?? 'text');
        $timestamp = (string) ((int) ($msg['timestamp'] ?? time()));
        $message = [
            'from' => $from,
            'id' => meta_wamid((string) ($msg['id'] ?? '')),
            'timestamp' => $timestamp,
        ];

        switch ($type) {
            case 'image':
            case 'video':
            case 'audio':
            case 'document':
            case 'sticker':
                $message['type'] = $type;
                $media = is_array($msg['media'] ?? null) ? $msg['media'] : [];
                $message[$type] = array_filter([
                    'id' => (string) ($media['id'] ?? ''),
                    'mime_type' => (string) ($media['mimetype'] ?? ''),
                    'sha256' => (string) ($media['sha256'] ?? ''),
                    'caption' => $msg['caption'] ?? null,
                    'filename' => $media['fileName'] ?? null,
                    'voice' => $type === 'audio' ? (bool) ($media['ptt'] ?? false) : null,
                ], static fn ($v) => $v !== '' && $v !== null);
                if (empty($message[$type]['id'])) {
                    // No stored media ID: still deliver caption/text so CRM sees the message.
                    $message['type'] = 'text';
                    $message['text'] = ['body' => (string) ($msg['caption'] ?? $msg['text'] ?? '[' . $type . ']')];
                    unset($message[$type]);
                }
                break;
            case 'location':
                $media = is_array($msg['media'] ?? null) ? $msg['media'] : [];
                $message['type'] = 'location';
                $message['location'] = array_filter([
                    'latitude' => $media['latitude'] ?? null,
                    'longitude' => $media['longitude'] ?? null,
                    'name' => $media['name'] ?? null,
                    'address' => $media['address'] ?? null,
                ], static fn ($v) => $v !== null && $v !== '');
                break;
            case 'contact':
                $message['type'] = 'contacts';
                $message['contacts'] = [[
                    'name' => ['formatted_name' => (string) ($msg['text'] ?? 'Contact')],
                ]];
                break;
            case 'reaction':
                $media = is_array($msg['media'] ?? null) ? $msg['media'] : [];
                $message['type'] = 'reaction';
                $message['reaction'] = [
                    'message_id' => meta_wamid((string) ($media['target_id'] ?? '')),
                    'emoji' => (string) ($msg['text'] ?? ''),
                ];
                break;
            case 'button_reply':
                $message['type'] = 'interactive';
                $message['interactive'] = [
                    'type' => 'button_reply',
                    'button_reply' => [
                        'id' => (string) ($msg['reply_id'] ?? $msg['text'] ?? ''),
                        'title' => (string) ($msg['text'] ?? ''),
                    ],
                ];
                break;
            case 'list_reply':
                $message['type'] = 'interactive';
                $message['interactive'] = [
                    'type' => 'list_reply',
                    'list_reply' => [
                        'id' => (string) ($msg['reply_id'] ?? $msg['text'] ?? ''),
                        'title' => (string) ($msg['text'] ?? ''),
                        'description' => (string) ($msg['reply_description'] ?? ''),
                    ],
                ];
                break;
            default:
                $message['type'] = 'text';
                $message['text'] = ['body' => (string) ($msg['text'] ?? '')];
        }

        if (!empty($msg['quoted_id'])) {
            $message['context'] = ['from' => $from, 'id' => meta_wamid((string) $msg['quoted_id'])];
        }

        $value['contacts'] = [[
            'profile' => ['name' => (string) ($msg['sender_name'] ?? '')],
            'wa_id' => $from,
        ]];
        $value['messages'] = [$message];
    } elseif (in_array($event, ['message.sent', 'message.delivered', 'message.read', 'message.failed'], true)) {
        $statusMap = [
            'message.sent' => 'sent',
            'message.delivered' => 'delivered',
            'message.read' => 'read',
            'message.failed' => 'failed',
        ];
        $tsRaw = $payload['delivered_at'] ?? $payload['read_at'] ?? $payload['occurred_at'] ?? null;
        $ts = $tsRaw ? (string) strtotime((string) $tsRaw) : (string) time();
        $status = [
            'id' => meta_wamid((string) ($payload['provider_message_id'] ?? '')),
            'status' => $statusMap[$event],
            'timestamp' => $ts,
            'recipient_id' => preg_replace('/\D/', '', (string) ($payload['to'] ?? '')),
            'conversation' => [
                'id' => 'wg_conv_' . (int) ($meta['user_id'] ?? 0) . '_' . preg_replace('/\D/', '', (string) ($payload['to'] ?? '')),
                'origin' => ['type' => 'utility'],
            ],
            'pricing' => [
                'billable' => false,
                'pricing_model' => 'CBP',
                'category' => 'utility',
            ],
        ];
        if ($event === 'message.failed') {
            $status['errors'] = [[
                'code' => 131000,
                'title' => 'Message failed to send',
                'message' => (string) ($payload['error'] ?? 'Unknown error'),
                'error_data' => ['details' => (string) ($payload['error'] ?? '')],
            ]];
        }
        $value['statuses'] = [$status];
    } else {
        return null;
    }

    return [
        'object' => 'whatsapp_business_account',
        'entry' => [[
            'id' => (string) ($meta['waba_id'] ?? ''),
            'changes' => [[
                'field' => 'messages',
                'value' => $value,
            ]],
        ]],
    ];
}

/** Meta webhook signature: sha256=HMAC-SHA256(secret, raw body). */
function meta_webhook_signature(string $secret, string $rawBody): string
{
    return 'sha256=' . hash_hmac('sha256', $rawBody, $secret);
}
