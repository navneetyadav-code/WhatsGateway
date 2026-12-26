<?php

declare(strict_types=1);

if (!class_exists('CrmDealsRepository')) {
    require_once dirname(__DIR__, 2) . '/crm/CrmDealsRepository.php';
}
if (!class_exists('CrmRoundRobinRepository')) {
    require_once dirname(__DIR__, 2) . '/crm/CrmRoundRobinRepository.php';
}
if (!class_exists('CrmReportsRepository')) {
    require_once dirname(__DIR__, 2) . '/crm/CrmReportsRepository.php';
}

$user = $user ?? require_auth();
$actorUserId = (int) $user['id'];
$pdo = Database::pdo();

$crmCtx = CrmTeamRepository::resolveFromSession($pdo, $user, $_SESSION);
if (!CrmSettings::gateAllows($crmCtx !== null)) {
    flash('info', 'CRM is turned off. Enable it in Settings to view reports.');
    redirect_to('index.php?page=settings');
}

$crmRole = (string) $crmCtx['role'];
$crmTenantUserId = (int) $crmCtx['tenant_user_id'];
$crmTenantName = (string) $crmCtx['tenant_name'];
$crmWorkspaces = $crmCtx['workspaces'];

$crmReportDays = CrmReportsRepository::normalizeDays($_GET['days'] ?? CrmReportsRepository::DEFAULT_DAYS);
$crmReportDayPresets = CrmReportsRepository::DAY_PRESETS;

$crmTeamRepo = new CrmTeamRepository($pdo);
$crmMemberLabels = $crmTeamRepo->memberLabels($crmTenantUserId);

$crmReportsRepo = new CrmReportsRepository($pdo);
$crmReport = $crmReportsRepo->summary($crmTenantUserId, $crmRole, $actorUserId, $crmReportDays);

$crmCanManageRoundRobin = CrmRoundRobinRepository::canManage($crmRole);
$crmRoundRobinRepo = new CrmRoundRobinRepository($pdo);
$crmRoundRobinTableReady = CrmRoundRobinRepository::tableExists($pdo);

if ($crmCanManageRoundRobin) {
    $crmRoundRobinSettings = $crmRoundRobinRepo->getSettings($crmTenantUserId);
    $crmRoundRobinPool = $crmRoundRobinRepo->eligibleAssignees($crmTenantUserId);
    $crmRoundRobinNext = $crmRoundRobinRepo->previewNextAssignee($crmTenantUserId);
} else {
    $crmRoundRobinSettings = null;
    $crmRoundRobinPool = ['pool_type' => 'none', 'user_ids' => [], 'members' => []];
    $crmRoundRobinNext = null;
}
