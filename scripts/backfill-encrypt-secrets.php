<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/src/bootstrap.php';

$pdo = Database::pdo();
$counts = backfill_encrypt_legacy_secrets($pdo);
fwrite(
    STDOUT,
    sprintf(
        "[backfill-encrypt-secrets] Encrypted legacy rows — ai_agent_settings: %d, ai_custom_tools: %d, webhooks: %d\n",
        $counts['ai_agent_settings'],
        $counts['ai_custom_tools'],
        $counts['webhooks']
    )
);
