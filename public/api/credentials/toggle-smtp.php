<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

$user = ApiHelper::requireSession(false);
verify_api_csrf();

$input = ApiHelper::jsonInput();
ApiHelper::toggleOwnedActiveRecord('user_smtp_credentials', (int) $user['id'], (int) ($input['id'] ?? 0), 'SMTP server');
