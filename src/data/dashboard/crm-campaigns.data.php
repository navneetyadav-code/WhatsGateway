<?php

declare(strict_types=1);

if (!class_exists('CrmCampaignsRepository')) {
    require_once dirname(__DIR__, 2) . '/crm/CrmCampaignsRepository.php';
}

$user = $user ?? require_auth();
$actorUserId = (int) $user['id'];
$pdo = Database::pdo();

$crmCtx = CrmTeamRepository::resolveFromSession($pdo, $user, $_SESSION);
if (!CrmSettings::gateAllows($crmCtx !== null)) {
    flash('info', 'CRM is turned off. Enable it in Settings to manage campaigns.');
    redirect_to('index.php?page=settings');
}

$crmRole = (string) $crmCtx['role'];
$crmTenantUserId = (int) $crmCtx['tenant_user_id'];
$crmTenantName = (string) $crmCtx['tenant_name'];
$crmWorkspaces = $crmCtx['workspaces'];
$crmCanManageCampaigns = CrmCampaignsRepository::canManage($crmRole);

$crmCampaignsRepo = new CrmCampaignsRepository($pdo);
$crmCampaignsTableReady = CrmCampaignsRepository::tableExists($pdo);
$crmCampaigns = $crmCampaignsTableReady
    ? $crmCampaignsRepo->listCampaigns($crmTenantUserId, $crmRole)
    : [];
$crmCampaignTags = $crmCampaignsRepo->tagOptions($crmTenantUserId, $crmRole);
$crmCampaignContacts = $crmCanManageCampaigns
    ? $crmCampaignsRepo->selectableContacts($crmTenantUserId, $crmRole)
    : [];
$crmCampaignHasActive = false;
foreach ($crmCampaigns as $campaignRow) {
    if (in_array((string) $campaignRow['status'], ['sending', 'scheduled'], true)) {
        $crmCampaignHasActive = true;
        break;
    }
}
