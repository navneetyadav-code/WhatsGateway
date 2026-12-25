<?php
declare(strict_types=1);

['session' => $session, 'deviceSleeping' => $deviceSleeping, 'deviceHasIdentity' => $deviceHasIdentity, 'deviceConnected' => $deviceConnected] = DashboardContext::deviceSession((int) $user['id']);

// Bounded typeahead seed: first 20 contacts only; the composer search
// box queries api/contacts.php?limit=20&q= for the rest (previously the
// whole contacts table was rendered into the dropdown).
$selectedContactId = max(0, (int) ($_GET['contact_id'] ?? 0));
$contactOptionsStmt = $pdo->prepare(
    'SELECT id, name, phone FROM contacts WHERE user_id = ? ORDER BY name ASC, id DESC LIMIT 20'
);
$contactOptionsStmt->execute([$user['id']]);
$contactOptions = $contactOptionsStmt->fetchAll();
if ($selectedContactId > 0 && !in_array($selectedContactId, array_map(static fn ($c) => (int) $c['id'], $contactOptions), true)) {
    $selectedStmt = $pdo->prepare('SELECT id, name, phone FROM contacts WHERE user_id = ? AND id = ? LIMIT 1');
    $selectedStmt->execute([$user['id'], $selectedContactId]);
    $selectedContact = $selectedStmt->fetch();
    if ($selectedContact) {
        array_unshift($contactOptions, $selectedContact);
    }
}

$groupsStmt = $pdo->prepare(
    'SELECT group_jid, subject FROM whatsapp_groups WHERE user_id = ? ORDER BY subject ASC, group_jid ASC LIMIT 100'
);
$groupsStmt->execute([$user['id']]);
$groups = $groupsStmt->fetchAll();

$userApiKeys = list_api_keys((int) $user['id']);
$primaryApiKey = !empty($userApiKeys) ? ($userApiKeys[0]['key_prefix'] . '••••••••••••••••' ?? 'YOUR_API_KEY') : 'YOUR_API_KEY';
$hasApiKey = !empty($userApiKeys);
$apiBaseUrl = base_url('api/send.php');
