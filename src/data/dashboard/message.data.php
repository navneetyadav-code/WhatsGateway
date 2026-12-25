<?php
declare(strict_types=1);

['session' => $session, 'deviceSleeping' => $deviceSleeping, 'deviceHasIdentity' => $deviceHasIdentity, 'deviceConnected' => $deviceConnected] = DashboardContext::deviceSession((int) $user['id']);

// Bounded typeahead seed: first 20 contacts only; the composer search
// box queries api/contacts.php?limit=20&q= for the rest (previously the
// whole contacts table was rendered into the dropdown).
// Preselected recipient from /contacts "Send message" (?contact_id=).
// The id is only ever resolved against the signed-in tenant's own
// contacts; an unknown, deleted, or other-tenant id falls back to an
// empty recipient with no error and no data leak.
$selectedContactId = max(0, (int) ($_GET['contact_id'] ?? 0));
$selectedContact = null;
$dpCol = 'NULL AS profile_picture_url';
try {
    $dpCheck = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'contacts' AND COLUMN_NAME = 'profile_picture_url'");
    $dpCheck->execute();
    if ((int) $dpCheck->fetchColumn() > 0) {
        $dpCol = 'profile_picture_url';
    }
} catch (Throwable) {
}
$contactOptionsStmt = $pdo->prepare(
    "SELECT id, name, phone, {$dpCol} FROM contacts WHERE user_id = ? ORDER BY name ASC, id DESC LIMIT 20"
);
$contactOptionsStmt->execute([$user['id']]);
$contactOptions = $contactOptionsStmt->fetchAll();
if ($selectedContactId > 0) {
    foreach ($contactOptions as $option) {
        if ((int) $option['id'] === $selectedContactId) {
            $selectedContact = $option;
            break;
        }
    }
    if ($selectedContact === null) {
        $selectedStmt = $pdo->prepare("SELECT id, name, phone, {$dpCol} FROM contacts WHERE user_id = ? AND id = ? LIMIT 1");
        $selectedStmt->execute([$user['id'], $selectedContactId]);
        $selectedContact = $selectedStmt->fetch() ?: null;
        if ($selectedContact !== null) {
            array_unshift($contactOptions, $selectedContact);
        }
    }
    if ($selectedContact === null) {
        $selectedContactId = 0;
    }
}

$groupsStmt = $pdo->prepare(
    'SELECT group_jid, subject, participants_count FROM whatsapp_groups WHERE user_id = ? ORDER BY subject ASC, group_jid ASC LIMIT 100'
);
$groupsStmt->execute([$user['id']]);
$groups = $groupsStmt->fetchAll();

$userApiKeys = list_api_keys((int) $user['id']);
$primaryApiKey = !empty($userApiKeys) ? ($userApiKeys[0]['key_prefix'] . '••••••••••••••••' ?? 'YOUR_API_KEY') : 'YOUR_API_KEY';
$hasApiKey = !empty($userApiKeys);
$apiBaseUrl = base_url('api/send.php');
