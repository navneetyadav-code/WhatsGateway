<?php

declare(strict_types=1);

$user = $user ?? require_auth();
$actorUserId = (int) $user['id'];
$pdo = Database::pdo();

$crmCtx = CrmTeamRepository::resolveFromSession($pdo, $user, $_SESSION);
if (!CrmSettings::gateAllows($crmCtx !== null)) {
    flash('info', 'CRM is turned off. Enable it in Settings to manage your team.');
    redirect_to('index.php?page=settings');
}

$crmRole = (string) $crmCtx['role'];
if (!CrmPermissions::canViewTeam($crmRole)) {
    flash('error', 'Only owners and supervisors can view the CRM team page.');
    redirect_to('index.php?page=crm');
}

$crmTenantUserId = (int) $crmCtx['tenant_user_id'];
$crmTenantName = (string) $crmCtx['tenant_name'];
$crmIsPrimaryOwner = (bool) $crmCtx['is_primary_owner'];
$crmWorkspaces = $crmCtx['workspaces'];
$crmCanManageTeam = CrmPermissions::canManageTeam($crmRole);

$crmTeamRepo = new CrmTeamRepository($pdo);
$crmTeamTableReady = CrmTeamRepository::tableExists($pdo);
$crmTeamMembers = $crmTeamRepo->listMembers($crmTenantUserId);
$crmTeamStats = $crmTeamRepo->stats($crmTenantUserId);
