<?php
declare(strict_types=1);

['session' => $session, 'deviceSleeping' => $deviceSleeping, 'deviceHasIdentity' => $deviceHasIdentity, 'deviceConnected' => $deviceConnected] = DashboardContext::deviceSession((int) $user['id']);

$contactOptionsStmt = $pdo->prepare('SELECT * FROM contacts WHERE user_id = ? ORDER BY name ASC, id DESC');
$contactOptionsStmt->execute([$user['id']]);
$contactOptions = $contactOptionsStmt->fetchAll();

// Preselected recipient from /contacts "Send message" (?contact_id=),
// resolved only against the signed-in tenant's own contacts above;
// unknown/deleted/other-tenant ids fall back to an empty recipient.
$selectedContactId = max(0, (int) ($_GET['contact_id'] ?? 0));
$selectedContact = null;
foreach ($contactOptions as $option) {
    if ((int) $option['id'] === $selectedContactId) { $selectedContact = $option; break; }
}
if ($selectedContact === null) { $selectedContactId = 0; }

$optedInCount = count(opted_in_contacts((int) $user['id']));
$campaigns = recent_campaigns((int) $user['id']);

$groupsStmt = $pdo->prepare('SELECT * FROM whatsapp_groups WHERE user_id = ? ORDER BY subject ASC');
$groupsStmt->execute([$user['id']]);
$groups = $groupsStmt->fetchAll();

$userApiKeys = list_api_keys((int) $user['id']);
$primaryApiKey = !empty($userApiKeys) ? ($userApiKeys[0]['key_prefix'] . '••••••••••••••••' ?? 'YOUR_API_KEY') : 'YOUR_API_KEY';
$hasApiKey = !empty($userApiKeys);
$apiBaseUrl = base_url('api/send.php');
