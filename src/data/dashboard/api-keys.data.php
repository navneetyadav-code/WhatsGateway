<?php
declare(strict_types=1);

$apiKeys = list_api_keys((int) $user['id']);
$activeApiKeyCount = count(array_filter($apiKeys, static fn (array $key): bool => ($key['status'] ?? '') === 'active'));

$newCredentials = $_SESSION['new_api_credentials'] ?? null;
['session' => $apiKeyDeviceSession] = DashboardContext::deviceSession((int) $user['id']);
$ownWhatsAppNumber = preg_replace('/\D+/', '', (string) ($apiKeyDeviceSession['phone'] ?? ''));
unset($_SESSION['new_api_credentials']);
