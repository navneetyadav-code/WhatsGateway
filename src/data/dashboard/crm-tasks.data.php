<?php

declare(strict_types=1);

if (!class_exists('CrmDealsRepository')) {
    require_once dirname(__DIR__, 2) . '/crm/CrmDealsRepository.php';
}
if (!class_exists('CrmTasksRepository')) {
    require_once dirname(__DIR__, 2) . '/crm/CrmTasksRepository.php';
}

$user = $user ?? require_auth();
$actorUserId = (int) $user['id'];
$pdo = Database::pdo();

$crmCtx = CrmTeamRepository::resolveFromSession($pdo, $user, $_SESSION);
if (!CrmSettings::gateAllows($crmCtx !== null)) {
    flash('info', 'CRM is turned off. Enable it in Settings to manage tasks.');
    redirect_to('index.php?page=settings');
}

$crmRole = (string) $crmCtx['role'];
$crmTenantUserId = (int) $crmCtx['tenant_user_id'];
$crmTenantName = (string) $crmCtx['tenant_name'];
$crmWorkspaces = $crmCtx['workspaces'];
$crmCanAssign = CrmTasksRepository::canAssign($crmRole);

$crmTeamRepo = new CrmTeamRepository($pdo);
$crmAssignableMembers = $crmTeamRepo->assignableMembers($crmTenantUserId);
$crmMemberLabels = $crmTeamRepo->memberLabels($crmTenantUserId);

$crmDealsRepo = new CrmDealsRepository($pdo);
$crmDealOptions = $crmDealsRepo->optionsForSelect($crmTenantUserId, $actorUserId, $crmRole);

$crmTasksRepo = new CrmTasksRepository($pdo);
$crmTasksTableReady = CrmTasksRepository::tableExists($pdo);

$crmTaskToday = date('Y-m-d');
$crmTaskFilters = [
    'status' => CrmTasksRepository::normalizeStatusFilter((string) ($_GET['status'] ?? 'all')),
    'priority' => trim((string) ($_GET['priority'] ?? '')),
    'assignee_user_id' => $crmCanAssign ? trim((string) ($_GET['assignee_user_id'] ?? '')) : '',
    'deal_id' => trim((string) ($_GET['deal_id'] ?? '')),
    'contact_phone' => trim((string) ($_GET['phone'] ?? $_GET['contact_phone'] ?? '')),
    'search' => trim((string) ($_GET['q'] ?? $_GET['search'] ?? '')),
];

$crmTasks = $crmTasksRepo->listTasks($crmTenantUserId, $actorUserId, $crmRole, $crmTaskFilters, $crmTaskToday);
$crmTaskStats = $crmTasksRepo->stats($crmTenantUserId, $actorUserId, $crmRole, $crmTaskToday);

$crmEditTaskId = (int) ($_GET['edit'] ?? 0);
$crmEditTask = ($crmEditTaskId > 0 && $crmTasksTableReady)
    ? $crmTasksRepo->getTask($crmTenantUserId, $crmEditTaskId, $actorUserId, $crmRole, $crmTaskToday)
    : null;
