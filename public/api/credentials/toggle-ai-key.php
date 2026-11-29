<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

$user = ApiHelper::requireSession(false);
verify_api_csrf();

$input = ApiHelper::jsonInput();
ApiHelper::toggleOwnedActiveRecord('ai_provider_keys', (int) $user['id'], (int) ($input['id'] ?? 0), 'AI API key');
