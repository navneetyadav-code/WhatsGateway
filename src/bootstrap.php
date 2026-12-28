<?php

declare(strict_types=1);

$config = require dirname(__DIR__) . '/config/app.php';

require_once __DIR__ . '/lib/Database.php';
require_once __DIR__ . '/lib/Timezone.php';
require_once __DIR__ . '/lib/ImageUpload.php';
require_once __DIR__ . '/lib/Profile.php';
require_once __DIR__ . '/lib/RequestContext.php';
require_once __DIR__ . '/lib/Observability.php';
require_once __DIR__ . '/lib/Support.php';
require_once __DIR__ . '/lib/Crypto.php';
require_once __DIR__ . '/lib/DatabaseSessionHandler.php';

Database::configure($config['db']);

$sessionTtl = max(300, (int) (config_env('SESSION_LIFETIME') ?: 604800));
session_name($config['app']['session_name']);
if (PHP_SAPI !== 'cli' && session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', (string) $sessionTtl);
    session_set_cookie_params([
        'lifetime' => $sessionTtl,
        'path' => '/',
        'domain' => '',
        'secure' => (bool) $config['app']['secure_cookies'],
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    $sessionHandler = new DatabaseSessionHandler(
        static fn(): PDO => Database::pdo(),
        $sessionTtl,
        172800,
        300
    );
    session_set_save_handler($sessionHandler, true);
    session_start();
}

require_once __DIR__ . '/lib/I18n.php';
I18n::init();

require_once __DIR__ . '/lib/WorkspaceMode.php';
require_once __DIR__ . '/lib/Onboarding.php';
require_once __DIR__ . '/lib/PromptDefaults.php';
require_once __DIR__ . '/lib/Auth.php';
require_once __DIR__ . '/lib/ApiCredentials.php';
require_once __DIR__ . '/lib/MessageQueue.php';
require_once __DIR__ . '/lib/Idempotency.php';
require_once __DIR__ . '/lib/MetaApi.php';
require_once __DIR__ . '/lib/WorkerClient.php';
require_once __DIR__ . '/lib/Security.php';
require_once __DIR__ . '/lib/ContactService.php';
require_once __DIR__ . '/lib/Pagination.php';
require_once __DIR__ . '/lib/CurlImporter.php';
require_once __DIR__ . '/lib/AntiBotBypass.php';
require_once __DIR__ . '/lib/ToolsPackageService.php';
require_once __DIR__ . '/lib/ToolIsolation.php';
require_once __DIR__ . '/lib/OAuthConnectors.php';
require_once __DIR__ . '/lib/DatabaseMaintenance.php';
require_once __DIR__ . '/lib/BackupCipher.php';
require_once __DIR__ . '/lib/BackupRetention.php';
require_once __DIR__ . '/lib/BackupSchedule.php';
require_once __DIR__ . '/lib/BackupConfig.php';
require_once __DIR__ . '/lib/BackupOffsite.php';
require_once __DIR__ . '/lib/BackupAlerts.php';
require_once __DIR__ . '/lib/BackupManager.php';
require_once __DIR__ . '/lib/BackupRestore.php';
require_once __DIR__ . '/lib/ApiHelper.php';
require_once __DIR__ . '/lib/AiProviderClient.php';
require_once __DIR__ . '/lib/DashboardContext.php';
require_once __DIR__ . '/crm/CrmFormat.php';
require_once __DIR__ . '/crm/CrmPermissions.php';
require_once __DIR__ . '/crm/CrmTeamRepository.php';
require_once __DIR__ . '/crm/CrmSettings.php';
require_once __DIR__ . '/crm/CrmRepository.php';
require_once __DIR__ . '/crm/CrmService.php';
require_once __DIR__ . '/crm/CrmDealsRepository.php';
require_once __DIR__ . '/crm/CrmTasksRepository.php';
require_once __DIR__ . '/crm/CrmCampaignsRepository.php';
require_once __DIR__ . '/crm/CrmRoundRobinRepository.php';
require_once __DIR__ . '/crm/CrmReportsRepository.php';
