<?php

declare(strict_types=1);

/**
 * Meta WhatsApp Cloud API (Graph-style) router.
 *
 * Reached via public/.htaccess rewrites:
 *   /v{version}/{phone_number_id}/messages          -> action=messages
 *   /v{version}/{phone_number_id}/media             -> action=media_upload
 *   /v{version}/{waba_id}/subscribed_apps           -> action=subscribed_apps
 *   /v{version}/{waba_id}/message_templates         -> action=templates
 *   /v{version}/app                                 -> action=app
 *   /v{version}/{app_id}/uploads                    -> action=uploads
 *   /v{version}/{object_id}                         -> action=object
 *   /v{version}/{media_id}/download                 -> action=media_download
 *   /meta/webhook                                   -> action=hub_verify
 *
 * Auth: Authorization: Bearer <WhatsGateway API key> (X-API-Key also works).
 * All errors use the exact Meta shape {error:{message,type,code,...}}.
 */

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

$action = (string) ($_GET['action'] ?? '');
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

/* Hub verification (Meta webhook registration handshake). The verify token
 * is the account's webhook secret, or META_WEBHOOK_VERIFY_TOKEN env if set. */
if ($action === 'hub_verify') {
    $mode = (string) ($_GET['hub_mode'] ?? $_GET['hub.mode'] ?? '');
    $token = (string) ($_GET['hub_verify_token'] ?? $_GET['hub.verify_token'] ?? '');
    $challenge = (string) ($_GET['hub_challenge'] ?? $_GET['hub.challenge'] ?? '');
    $expected = trim((string) (getenv('META_WEBHOOK_VERIFY_TOKEN') ?: ''));
    if ($expected === '') {
        // Fall back to any configured webhook secret (decrypted compare).
        try {
            $rows = Database::pdo()->query(
                'SELECT secret FROM webhooks WHERE enabled = 1 AND secret IS NOT NULL LIMIT 20'
            )->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $plain = decrypt_credential((string) $row['secret']);
                if ($plain !== '' && hash_equals($plain, $token)) {
                    $expected = $token;
                    break;
                }
            }
        } catch (Throwable) {
        }
    }
    if ($mode === 'subscribe' && $expected !== '' && hash_equals($expected, $token) && $challenge !== '') {
        http_response_code(200);
        header('Content-Type: text/plain');
        echo $challenge;
        exit;
    }
    meta_error_response('Webhook verification failed.', 403, 100);
}

$user = authenticate_api_request();
if (!$user) {
    log_api_request_unauthenticated('meta');
    meta_error_response('Invalid OAuth access token - Cannot parse access token', 401, 190);
}
$userId = (int) $user['user_id'];

function meta_require_scope(array $user, string $scope): void
{
    if (!api_key_has_scope($user, $scope)) {
        meta_error_response("(#200) API key lacks required scope: {$scope}", 403, 200);
    }
}

function meta_session_row(int $userId): ?array
{
    try {
        $stmt = Database::pdo()->prepare(
            'SELECT phone, push_name, status FROM whatsapp_sessions WHERE user_id = ? LIMIT 1'
        );
        $stmt->execute([$userId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable) {
        return null;
    }
}

switch ($action) {
    case 'object': {
        // GET /{id}: media info when id is a known media ID, else phone info.
        meta_require_scope($user, 'read');
        $objectId = trim((string) ($_GET['object_id'] ?? ''));
        if ($objectId === '') {
            meta_error_response('Invalid parameter: object id is required.', 400, 100);
        }
        $media = meta_media_find($userId, $objectId);
        if ($media !== null) {
            $version = (string) ($_GET['graph_version'] ?? 'v21.0');
            $downloadUrl = public_url('v' . preg_replace('/^v/', '', $version) . '/' . $objectId . '/download');
            json_response(meta_media_info_payload($media, $downloadUrl), 200);
        }
        if (!ctype_digit($objectId)) {
            meta_error_response('Unsupported get request. Object with ID ' . $objectId . ' does not exist.', 404, 100, 33);
        }
        json_response(meta_phone_number_info($objectId, meta_session_row($userId), (string) ($user['user_name'] ?? '')), 200);
    }

    case 'media_download': {
        meta_require_scope($user, 'read');
        $mediaId = trim((string) ($_GET['object_id'] ?? ''));
        $media = meta_media_find($userId, $mediaId);
        if ($media === null || !is_file((string) $media['file_path'])) {
            meta_error_response('Media not found.', 404, 100, 33);
        }
        $path = (string) $media['file_path'];
        header('Content-Type: ' . (string) $media['mime_type']);
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: attachment; filename="' . basename((string) ($media['original_name'] ?: $path)) . '"');
        readfile($path);
        exit;
    }

    case 'media_upload': {
        meta_require_scope($user, 'send');
        if ($method !== 'POST') {
            meta_error_response('Method not allowed.', 405, 100);
        }
        try {
            $attachment = parse_api_media_payload($_POST, $_FILES ?? []);
        } catch (Throwable $e) {
            meta_error_response($e->getMessage(), 400, 100);
        }
        if ($attachment === null) {
            meta_error_response('Invalid parameter: media file is required (multipart field "file").', 400, 100);
        }
        $mediaId = meta_media_register($userId, $attachment, 'upload');
        json_response(['id' => $mediaId], 200);
    }

    case 'subscribed_apps': {
        if ($method === 'POST') {
            meta_require_scope($user, 'send');
            // Record intent: enable Meta-format webhooks for this account if a
            // webhook row exists. The CRM registers its URL in the dashboard /
            // webhook settings; subscription itself is an acknowledgement.
            try {
                Database::pdo()->prepare(
                    "UPDATE webhooks SET format = 'meta' WHERE user_id = ?"
                )->execute([$userId]);
            } catch (Throwable) {
            }
            json_response(['success' => true], 200);
        }
        meta_require_scope($user, 'read');
        json_response([
            'data' => [[
                'whatsapp_business_api_data' => [
                    'id' => meta_waba_id($userId),
                    'name' => (string) ($user['user_name'] ?? 'WhatsGateway'),
                    'link' => public_url(''),
                ],
            ]],
        ], 200);
    }

    case 'templates': {
        if ($method === 'GET') {
            meta_require_scope($user, 'read');
            $limit = pagination_limit($_GET['limit'] ?? null, 100, 250);
            try {
                $page = meta_templates_page(
                    $userId,
                    $limit,
                    isset($_GET['after']) ? (string) $_GET['after'] : null,
                    isset($_GET['before']) ? (string) $_GET['before'] : null
                );
            } catch (InvalidArgumentException $e) {
                meta_error_response($e->getMessage(), 400, 100);
            }
            json_response($page, 200);
        }
        if ($method === 'POST') {
            meta_require_scope($user, 'send');
            try {
                $template = meta_template_create($userId, request_json());
            } catch (InvalidArgumentException $e) {
                meta_error_response($e->getMessage(), 400, 100);
            }
            json_response([
                'id' => $template['id'],
                'status' => $template['status'],
                'category' => $template['category'],
            ], 200);
        }
        if ($method === 'DELETE') {
            meta_require_scope($user, 'send');
            $name = trim((string) ($_GET['name'] ?? request_json()['name'] ?? ''));
            $hsmId = trim((string) ($_GET['hsm_id'] ?? ''));
            $target = $hsmId !== '' ? $hsmId : $name;
            if ($target === '') {
                meta_error_response('Invalid parameter: name or hsm_id is required.', 400, 100);
            }
            $deleted = meta_template_delete($userId, $target);
            json_response(['success' => $deleted], $deleted ? 200 : 404);
        }
        meta_error_response('Method not allowed.', 405, 100);
    }

    case 'app': {
        meta_require_scope($user, 'read');
        json_response([
            'id' => meta_waba_id($userId),
            'name' => 'WhatsGateway',
            'link' => public_url(''),
        ], 200);
    }

    case 'uploads': {
        // Resumable upload session start (template sample media). We accept a
        // single-shot upload and return a handle the template create can store.
        meta_require_scope($user, 'send');
        if ($method !== 'POST') {
            meta_error_response('Method not allowed.', 405, 100);
        }
        $fileName = trim((string) ($_GET['file_name'] ?? $_POST['file_name'] ?? 'sample'));
        $fileLength = (int) ($_GET['file_length'] ?? $_POST['file_length'] ?? 0);
        if ($fileLength <= 0) {
            meta_error_response('Invalid parameter: file_length is required.', 400, 100);
        }
        json_response(['id' => 'upload:' . bin2hex(random_bytes(12))], 200);
    }

    case 'messages': {
        meta_require_scope($user, 'send');
        if ($method !== 'POST') {
            meta_error_response('Method not allowed.', 405, 100);
        }
        $data = request_json();

        // Mark-read: {messaging_product, status:"read", message_id}
        if (strtolower((string) ($data['status'] ?? '')) === 'read') {
            $messageId = trim((string) ($data['message_id'] ?? ''));
            if ($messageId === '') {
                meta_error_response('Invalid parameter: message_id is required.', 400, 100);
            }
            $providerId = $messageId;
            if (str_starts_with($providerId, 'wamid.')) {
                $decoded = base64_decode(substr($providerId, 6), true);
                if (is_string($decoded) && $decoded !== '') {
                    $providerId = $decoded;
                }
            }
            $remoteJid = '';
            try {
                $stmt = Database::pdo()->prepare(
                    'SELECT remote_jid FROM inbound_messages WHERE user_id = ? AND message_id = ? LIMIT 1'
                );
                $stmt->execute([$userId, $providerId]);
                $remoteJid = (string) ($stmt->fetchColumn() ?: '');
            } catch (Throwable) {
            }
            $forwarded = false;
            if ($remoteJid !== '') {
                try {
                    $res = worker_request('POST', 'sessions/' . $userId . '/read', [
                        'remote_jid' => $remoteJid,
                        'message_id' => $providerId,
                    ], 5);
                    $forwarded = !empty($res['ok']);
                } catch (Throwable) {
                }
            }
            json_response(['success' => true, 'forwarded' => $forwarded], 200);
        }

        $rate = api_key_rate_status($user);
        if (!$rate['allowed']) {
            meta_error_response('Rate limit hit.', 429, 80007);
        }

        $rawTo = trim((string) ($data['to'] ?? ''));
        $to = normalize_phone($rawTo);
        if ($to === '') {
            meta_error_response('Invalid parameter: "to" is required.', 400, 100);
        }

        $type = strtolower(trim((string) ($data['type'] ?? 'text')));
        $body = '';
        $payload = ['source' => 'meta_compat_api', 'type' => $type, 'priority' => 5];
        $attachment = null;

        try {
            switch ($type) {
                case 'text':
                    $body = trim((string) ($data['text']['body'] ?? ''));
                    if ($body === '') {
                        meta_error_response('Invalid parameter: text.body is required.', 400, 100);
                    }
                    $payload['type'] = 'text';
                    break;

                case 'image':
                case 'document':
                case 'video':
                case 'audio':
                case 'sticker':
                    $mediaObj = is_array($data[$type] ?? null) ? $data[$type] : [];
                    $body = trim((string) ($mediaObj['caption'] ?? ''));
                    if (!empty($mediaObj['id'])) {
                        $media = meta_media_find($userId, (string) $mediaObj['id']);
                        if ($media === null) {
                            meta_error_response('Media ID not found for this account.', 404, 100, 33);
                        }
                        $attachment = [
                            'path' => (string) $media['file_path'],
                            'name' => (string) ($mediaObj['filename'] ?? $media['original_name']),
                            'type' => $type,
                            'mime' => (string) $media['mime_type'],
                            'size' => (int) $media['file_size'],
                            'is_temp' => false,
                            'meta_media_id' => (string) $media['id'],
                        ];
                    } else {
                        $attachment = parse_api_media_payload($data, $_FILES ?? []);
                        if ($attachment !== null) {
                            $attachment['type'] = $type;
                        }
                    }
                    if ($attachment === null) {
                        meta_error_response("Invalid parameter: {$type}.id or {$type}.link is required.", 400, 100);
                    }
                    $payload['attachment'] = $attachment;
                    if ($type === 'audio' && !empty($mediaObj['voice'])) {
                        $payload['ptt'] = true;
                    }
                    break;

                case 'template':
                    $tpl = is_array($data['template'] ?? null) ? $data['template'] : [];
                    $tplName = trim((string) ($tpl['name'] ?? ''));
                    if ($tplName === '') {
                        meta_error_response('Invalid parameter: template.name is required.', 400, 100);
                    }
                    $language = (string) ($tpl['language']['code'] ?? $tpl['language'] ?? '');
                    $stored = meta_template_find($userId, $tplName, $language);
                    if ($stored !== null) {
                        [$body, $buttons] = meta_template_render($stored, $tpl);
                        if ($buttons !== []) {
                            $payload['type'] = 'interactive';
                            $payload['interactive'] = [
                                'kind' => 'button',
                                'body' => $body,
                                'buttons' => $buttons,
                            ];
                        } else {
                            $payload['type'] = 'text';
                        }
                    } else {
                        // Unknown template: flatten params to text (legacy compat),
                        // never fake an approved-template send.
                        $params = [];
                        foreach ((array) ($tpl['components'] ?? []) as $component) {
                            foreach ((array) ($component['parameters'] ?? []) as $param) {
                                if (isset($param['text'])) {
                                    $params[] = (string) $param['text'];
                                }
                            }
                        }
                        $body = $params !== [] ? implode(' ', $params) : '[' . $tplName . ']';
                        $payload['type'] = 'text';
                        $payload['template_unresolved'] = $tplName;
                    }
                    if ($body === '') {
                        meta_error_response('Template rendered to empty body.', 400, 100);
                    }
                    break;

                case 'interactive':
                    $interactive = is_array($data['interactive'] ?? null) ? $data['interactive'] : [];
                    $kind = strtolower((string) ($interactive['type'] ?? ''));
                    $body = trim((string) ($interactive['body']['text'] ?? ''));
                    if ($body === '') {
                        meta_error_response('Invalid parameter: interactive.body.text is required.', 400, 100);
                    }
                    $header = is_array($interactive['header'] ?? null) ? $interactive['header'] : null;
                    $footer = trim((string) ($interactive['footer']['text'] ?? ''));
                    if ($kind === 'button') {
                        $buttons = [];
                        foreach ((array) ($interactive['action']['buttons'] ?? []) as $btn) {
                            $reply = is_array($btn['reply'] ?? null) ? $btn['reply'] : [];
                            $btnId = trim((string) ($reply['id'] ?? ''));
                            $btnTitle = trim((string) ($reply['title'] ?? ''));
                            if ($btnId === '' || $btnTitle === '') {
                                meta_error_response('Invalid parameter: each button needs reply.id and reply.title.', 400, 100);
                            }
                            $buttons[] = ['id' => $btnId, 'text' => mb_substr($btnTitle, 0, 20)];
                        }
                        if ($buttons === [] || count($buttons) > 3) {
                            meta_error_response('Invalid parameter: interactive button messages need 1-3 buttons.', 400, 100);
                        }
                        $payload['interactive'] = [
                            'kind' => 'button', 'body' => $body, 'footer' => $footer,
                            'header' => $header, 'buttons' => $buttons,
                        ];
                    } elseif ($kind === 'list') {
                        $sections = [];
                        $rowCount = 0;
                        foreach ((array) ($interactive['action']['sections'] ?? []) as $section) {
                            $rows = [];
                            foreach ((array) ($section['rows'] ?? []) as $row) {
                                $rows[] = [
                                    'id' => (string) ($row['id'] ?? ''),
                                    'title' => mb_substr((string) ($row['title'] ?? ''), 0, 24),
                                    'description' => mb_substr((string) ($row['description'] ?? ''), 0, 72),
                                ];
                                $rowCount++;
                            }
                            $sections[] = ['title' => (string) ($section['title'] ?? ''), 'rows' => $rows];
                        }
                        if ($sections === [] || $rowCount === 0 || $rowCount > 10) {
                            meta_error_response('Invalid parameter: interactive list needs 1-10 rows.', 400, 100);
                        }
                        $payload['interactive'] = [
                            'kind' => 'list', 'body' => $body, 'footer' => $footer,
                            'header' => $header,
                            'button_text' => mb_substr((string) ($interactive['action']['button'] ?? 'Select'), 0, 20),
                            'sections' => $sections,
                        ];
                    } elseif ($kind === 'cta_url') {
                        $params = is_array($interactive['action']['parameters'] ?? null)
                            ? $interactive['action']['parameters'] : [];
                        $url = trim((string) ($params['url'] ?? ''));
                        if ($url === '') {
                            meta_error_response('Invalid parameter: cta_url needs action.parameters.url.', 400, 100);
                        }
                        $payload['interactive'] = [
                            'kind' => 'cta_url', 'body' => $body, 'footer' => $footer,
                            'header' => $header,
                            'display_text' => mb_substr((string) ($params['display_text'] ?? 'Open'), 0, 20),
                            'url' => $url,
                        ];
                    } else {
                        meta_error_response("Unsupported interactive type: {$kind}. Supported: button, list, cta_url.", 400, 100);
                    }
                    $payload['type'] = 'interactive';
                    break;

                case 'location':
                    $loc = is_array($data['location'] ?? null) ? $data['location'] : [];
                    if (!isset($loc['latitude'], $loc['longitude'])) {
                        meta_error_response('Invalid parameter: location.latitude and location.longitude are required.', 400, 100);
                    }
                    $payload['location'] = [
                        'latitude' => (float) $loc['latitude'],
                        'longitude' => (float) $loc['longitude'],
                        'name' => (string) ($loc['name'] ?? ''),
                        'address' => (string) ($loc['address'] ?? ''),
                    ];
                    $body = trim((string) ($loc['name'] ?? 'Location'));
                    break;

                case 'contacts':
                    $contacts = is_array($data['contacts'] ?? null) ? $data['contacts'] : [];
                    if ($contacts === []) {
                        meta_error_response('Invalid parameter: contacts array is required.', 400, 100);
                    }
                    $payload['contacts'] = $contacts;
                    $body = 'Contact: ' . (string) ($contacts[0]['name']['formatted_name'] ?? 'Contact');
                    break;

                case 'reaction':
                    $reaction = is_array($data['reaction'] ?? null) ? $data['reaction'] : [];
                    $target = trim((string) ($reaction['message_id'] ?? ''));
                    if ($target === '') {
                        meta_error_response('Invalid parameter: reaction.message_id is required.', 400, 100);
                    }
                    if (str_starts_with($target, 'wamid.')) {
                        $decoded = base64_decode(substr($target, 6), true);
                        if (is_string($decoded) && $decoded !== '') {
                            $target = $decoded;
                        }
                    }
                    $payload['reaction'] = [
                        'message_id' => $target,
                        'emoji' => (string) ($reaction['emoji'] ?? ''),
                    ];
                    $body = (string) ($reaction['emoji'] ?? '');
                    break;

                default:
                    meta_error_response(
                        "Unsupported message type: {$type}. Supported: text, image, document, video, audio, sticker, template, interactive, location, contacts, reaction.",
                        400,
                        100
                    );
            }
        } catch (InvalidArgumentException $e) {
            meta_error_response($e->getMessage(), 400, 100);
        }

        if (!empty($data['context']['message_id'])) {
            $ctxId = (string) $data['context']['message_id'];
            if (str_starts_with($ctxId, 'wamid.')) {
                $decoded = base64_decode(substr($ctxId, 6), true);
                if (is_string($decoded) && $decoded !== '') {
                    $ctxId = $decoded;
                }
            }
            $payload['context_message_id'] = $ctxId;
        }

        $idempotencyKey = null;
        try {
            $idempotencyKey = normalize_idempotency_key($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? null);
        } catch (InvalidArgumentException $e) {
            meta_error_response($e->getMessage(), 400, 100);
        }

        $queueType = in_array($payload['type'], ['text', 'image', 'document', 'video', 'audio'], true)
            ? $payload['type'] : 'text';
        $payload['queue_type'] = $queueType;
        $wasReplay = false;
        $replayInfo = null;
        try {
            $messageId = enqueue_message(
                $userId,
                (int) $user['id'],
                $to,
                $body !== '' ? $body : '[' . $type . ']',
                $payload,
                5,
                $idempotencyKey,
                $wasReplay,
                $replayInfo
            );
        } catch (IdempotencyConflictException $e) {
            meta_error_response($e->getMessage(), 409, 100);
        }
        log_api_request($userId, (int) $user['id'], 'meta_messages', 200);

        $cleanTo = preg_replace('/\D/', '', $to);
        json_response([
            'messaging_product' => 'whatsapp',
            'contacts' => [['input' => $rawTo, 'wa_id' => $cleanTo]],
            'messages' => [[
                'id' => meta_wamid_for_queue($messageId),
                'message_status' => 'accepted',
                'status' => $wasReplay ? ($replayInfo['status'] ?? 'queued') : 'queued',
                'provider_message_id' => $wasReplay ? ($replayInfo['provider_message_id'] ?? null) : null,
            ]],
            'idempotent_replay' => $wasReplay,
        ], 200);
    }

    default:
        meta_error_response('Unknown Graph action.', 404, 100, 33);
}
