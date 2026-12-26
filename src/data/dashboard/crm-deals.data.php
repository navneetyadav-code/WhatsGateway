<?php

declare(strict_types=1);

if (!class_exists('CrmDealsRepository')) {
    require_once dirname(__DIR__, 2) . '/crm/CrmDealsRepository.php';
}

$user = $user ?? require_auth();
$actorUserId = (int) $user['id'];
$pdo = Database::pdo();

$crmCtx = CrmTeamRepository::resolveFromSession($pdo, $user, $_SESSION);
if (!CrmSettings::gateAllows($crmCtx !== null)) {
    flash('info', 'CRM is turned off. Enable it in Settings to manage deals.');
    redirect_to('index.php?page=settings');
}

$crmRole = (string) $crmCtx['role'];
$crmTenantUserId = (int) $crmCtx['tenant_user_id'];
$crmTenantName = (string) $crmCtx['tenant_name'];
$crmWorkspaces = $crmCtx['workspaces'];
$crmCanAssign = CrmDealsRepository::canAssign($crmRole);

$crmTeamRepo = new CrmTeamRepository($pdo);
$crmAssignableMembers = $crmTeamRepo->assignableMembers($crmTenantUserId);
$crmMemberLabels = $crmTeamRepo->memberLabels($crmTenantUserId);

$crmDealsRepo = new CrmDealsRepository($pdo);
$crmDealsTableReady = CrmDealsRepository::tableExists($pdo);

$crmDealFilters = [
    'search' => trim((string) ($_GET['q'] ?? $_GET['search'] ?? '')),
    'stage' => trim((string) ($_GET['stage'] ?? '')),
    'assignee_user_id' => $crmCanAssign ? trim((string) ($_GET['assignee_user_id'] ?? '')) : '',
    'contact_phone' => trim((string) ($_GET['phone'] ?? $_GET['contact_phone'] ?? '')),
];

$crmPipeline = $crmDealsRepo->pipeline($crmTenantUserId, $actorUserId, $crmRole, $crmDealFilters);
$crmDealStages = $crmPipeline['stages'];
$crmDealSummary = $crmPipeline['summary'];
$crmDealCurrencies = CrmDealsRepository::CURRENCIES;

$crmEditDealId = (int) ($_GET['edit'] ?? 0);
$crmEditDeal = ($crmEditDealId > 0 && $crmDealsTableReady)
    ? $crmDealsRepo->getDeal($crmTenantUserId, $crmEditDealId, $actorUserId, $crmRole)
    : null;
