<?php
declare(strict_types=1);

require_once __DIR__ . '/chatbot.data.php';

$engineType = 'personal';
$toolsConfig = json_decode((string) ($aiSettings['tools_config'] ?? '{}'), true) ?: [];
$adminPhones = implode(', ', (array) ($toolsConfig['admin_phones'] ?? []));
$rawOwner = trim((string) ($aiSettings['owner_name'] ?? ''));
if ($rawOwner === '' || $rawOwner === 'Boss' || $rawOwner === 'the owner') {
    $userName = trim((string) ($user['name'] ?? ''));
    $ownerName = $userName !== '' ? $userName : (($rawOwner !== '' && $rawOwner !== 'the owner') ? $rawOwner : 'Boss');
} else {
    $ownerName = $rawOwner;
}

$defaultPersonalPersona = default_personal_system_prompt($ownerName);

$rawPersona = trim((string) ($toolsConfig['personal_system_prompt'] ?? ''));
// Guard against legacy support prompt contamination:
if ($rawPersona === '' || str_contains(strtolower($rawPersona), 'customer support assistant') || str_contains(strtolower($rawPersona), 'company knowledge base')) {
    $personalPersona = $defaultPersonalPersona;
} else {
    if (str_contains($rawPersona, 'to Boss.') && $ownerName !== 'Boss') {
        $rawPersona = str_replace('to Boss.', "to {$ownerName}.", $rawPersona);
    }
    $personalPersona = $rawPersona;
}

$defaultPersonalInternal = default_personal_internal_prompt($ownerName);

$personalInternalPrompt = trim((string) ($toolsConfig['personal_internal_prompt'] ?? '')) !== '' ? (string) $toolsConfig['personal_internal_prompt'] : $defaultPersonalInternal;

if (isset($toolsConfig['screening_policy'])) {
    $screeningPolicy = (string) $toolsConfig['screening_policy'];
    if (str_contains($screeningPolicy, 'reaching out to Boss.') && $ownerName !== 'Boss') {
        $screeningPolicy = str_replace('reaching out to Boss.', "reaching out to {$ownerName}.", $screeningPolicy);
    }
} else {
    $screeningPolicy = "Thank you for reaching out to " . $ownerName . ". I am their personal assistant. Please leave your name and a brief message, and I will ensure they receive it.";
}

try {
    $activeToolsStmt = $pdo->prepare("SELECT tool_slug, display_name, description FROM ai_custom_tools WHERE user_id = ? AND agent_mode = 'personal' AND is_active = 1 ORDER BY id ASC LIMIT 250");
    $activeToolsStmt->execute([$userId]);
    $activeToolsList = $activeToolsStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (\Throwable $e) {
    $activeToolsList = [];
}

require_once __DIR__ . '/../../lib/PersonalAssistantExclusions.php';
$assistantExclusions = [];
$assistantExclusionsAvailable = true;
try {
    $assistantExclusions = (new PersonalAssistantExclusions($pdo))->listForUser($userId);
} catch (Throwable $e) {
    $assistantExclusionsAvailable = false;
    error_log('[Personal Assistant Exclusions] Failed to load exclusions: ' . get_class($e));
}
