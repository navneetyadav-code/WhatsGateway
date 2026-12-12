<?php

declare(strict_types=1);

$user = require_auth();
$userId = (int) $user['id'];
$sec = get_user_security($userId);

// Process POST security actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'change_password') {
        $currentPassword = (string) ($_POST['current_password'] ?? '');
        $newPassword = (string) ($_POST['new_password'] ?? '');
        $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

        $pwCheck = verify_user_current_password($userId, $currentPassword);
        if (!$pwCheck['has_password'] || !$pwCheck['valid']) {
            flash('error', 'Your current password was entered incorrectly.');
            redirect_to('index.php?page=security');
        }

        if (strlen($newPassword) < 8) {
            flash('error', 'The new password must be at least 8 characters long.');
            redirect_to('index.php?page=security');
        }

        if ($newPassword !== $confirmPassword) {
            flash('error', 'The new password confirmation does not match.');
            redirect_to('index.php?page=security');
        }

        update_user_password($userId, $newPassword);
        flash('success', 'Your account password has been updated.');
        redirect_to('index.php?page=security');
    }

    if ($action === 'set_password') {
        $currentPassword = (string) ($_POST['current_password'] ?? '');
        $newPassword = (string) ($_POST['new_password'] ?? '');
        $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

        $pwCheck = verify_user_current_password($userId, $currentPassword);
        if ($pwCheck['has_password'] && !$pwCheck['valid']) {
            flash('error', 'A password is already set. Enter your current password to update it.');
            redirect_to('index.php?page=security');
        }

        if (strlen($newPassword) < 8) {
            flash('error', 'The password must be at least 8 characters long.');
            redirect_to('index.php?page=security');
        }

        if ($newPassword !== $confirmPassword) {
            flash('error', 'The password confirmation does not match.');
            redirect_to('index.php?page=security');
        }

        update_user_password($userId, $newPassword);
        flash('success', 'Password set successfully. You can now use your password or Google to sign in.');
        redirect_to('index.php?page=security');
    }

    if ($action === 'confirm_totp') {
        $password = (string) ($_POST['current_password'] ?? ($_POST['password'] ?? ''));
        $code = trim((string) ($_POST['totp_code'] ?? ''));
        $secret = trim((string) ($_SESSION['pending_totp_secret'] ?? ''));

        $pwCheck = verify_user_current_password($userId, $password);
        if ($pwCheck['has_password'] && !$pwCheck['valid']) {
            flash('error', 'Current password confirmation failed. Enter your password to enable 2FA.');
            redirect_to('index.php?page=security&setup_2fa=1');
        }

        if ($secret === '' || !totp_verify($secret, $code)) {
            flash('error', 'Invalid 6-digit verification code. Please check your authenticator app and try again.');
            redirect_to('index.php?page=security&setup_2fa=1');
        }

        $backupCodes = enable_user_totp($userId, $secret);
        unset($_SESSION['pending_totp_secret']);
        $_SESSION['newly_generated_backup_codes'] = $backupCodes;
        flash('success', 'Two-factor authentication (TOTP) has been enabled.');
        redirect_to('index.php?page=security');
    }

    if ($action === 'disable_totp') {
        $password = (string) ($_POST['current_password'] ?? ($_POST['password'] ?? ''));
        $code = trim((string) ($_POST['totp_code'] ?? ''));

        $pwCheck = verify_user_current_password($userId, $password);
        $authorized = $pwCheck['has_password']
            ? $pwCheck['valid']
            : (!empty($sec['totp_secret']) && totp_verify($sec['totp_secret'], $code));

        if (!$authorized) {
            flash('error', 'Confirmation failed. Enter your current password to disable 2FA.');
            redirect_to('index.php?page=security');
        }

        disable_user_totp($userId);
        flash('success', 'Two-factor authentication has been disabled.');
        redirect_to('index.php?page=security');
    }

    if ($action === 'regenerate_backup_codes') {
        if (empty($sec['totp_enabled'])) {
            flash('error', 'Two-factor authentication must be enabled to generate backup codes.');
            redirect_to('index.php?page=security');
        }

        $password = (string) ($_POST['current_password'] ?? ($_POST['password'] ?? ''));
        $code = trim((string) ($_POST['totp_code'] ?? ''));

        $pwCheck = verify_user_current_password($userId, $password);
        $authorized = $pwCheck['has_password']
            ? $pwCheck['valid']
            : (!empty($sec['totp_secret']) && totp_verify($sec['totp_secret'], $code));

        if (!$authorized) {
            flash('error', 'Confirmation failed. Enter your current password to regenerate recovery codes.');
            redirect_to('index.php?page=security');
        }

        $backup = generate_backup_codes(8);
        $stmt = Database::pdo()->prepare('UPDATE user_security SET backup_codes = ? WHERE user_id = ?');
        $stmt->execute([json_encode($backup['hashed']), $userId]);
        $_SESSION['newly_generated_backup_codes'] = $backup['plain'];

        flash('success', 'New recovery backup codes generated. Previous codes have been invalidated.');
        redirect_to('index.php?page=security');
    }

    if ($action === 'unlink_google') {
        if (!can_unlink_google($userId)) {
            flash('error', 'Cannot disconnect Google account: You must set an account password first so you do not get locked out.');
            redirect_to('index.php?page=security');
        }

        $password = (string) ($_POST['current_password'] ?? ($_POST['password'] ?? ''));
        $pwCheck = verify_user_current_password($userId, $password);
        if (!$pwCheck['has_password'] || !$pwCheck['valid']) {
            flash('error', 'Confirmation failed. Enter your current password to disconnect Google sign-in.');
            redirect_to('index.php?page=security');
        }

        unlink_google_account($userId);
        flash('success', 'Google account disconnected successfully. You can now sign in using your email and password.');
        redirect_to('index.php?page=security');
    }

    redirect_to('index.php?page=security');
}

// Read refreshed state
$sec = get_user_security($userId);
$userStmt = Database::pdo()->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
$userStmt->execute([$userId]);
$user = $userStmt->fetch();

$hasPassword = !empty($user['password_hash']) && !empty($sec['password_set']);
$isGoogleLinked = !empty($sec['google_linked']);
$isTotpEnabled = !empty($sec['totp_enabled']);

$existingBackupCodesCount = 0;
if (!empty($sec['backup_codes'])) {
    $existingCodes = json_decode((string) $sec['backup_codes'], true) ?: [];
    $existingBackupCodesCount = count($existingCodes);
}

$showSetup2FA = isset($_GET['setup_2fa']) && !$isTotpEnabled;
$pendingSecret = '';
$totpUri = '';

if ($showSetup2FA) {
    if (empty($_SESSION['pending_totp_secret'])) {
        $_SESSION['pending_totp_secret'] = totp_generate_secret(20);
    }
    $pendingSecret = (string) $_SESSION['pending_totp_secret'];
    $totpUri = totp_uri((string) $user['email'], $pendingSecret, 'WhatsGateway');
} else {
    unset($_SESSION['pending_totp_secret']);
}

$newlyGeneratedBackupCodes = $_SESSION['newly_generated_backup_codes'] ?? null;
unset($_SESSION['newly_generated_backup_codes']);
?>

<div class="space-y-6">
    <!-- Top Header -->
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 pb-2 border-b border-slate-200/80 mb-6">
        <div>
            <h1 class="text-xl sm:text-2xl font-bold tracking-tight text-slate-900">Security & Authentication</h1>
            <p class="text-[13px] text-slate-500 mt-0.5 font-medium">Configure two-factor authentication, manage sign-in providers, and monitor session integrity.</p>
        </div>

        <div class="flex items-center gap-2">
            <a href="<?= e(base_url('index.php?page=audit')) ?>" class="inline-flex items-center gap-2 px-3 py-2 text-xs font-semibold text-slate-700 bg-white border border-slate-200 rounded-lg shadow-sm hover:bg-slate-50 transition-colors">
                <svg class="w-4 h-4 text-slate-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                Audit Logs
            </a>
        </div>
    </div>

    <?php
    $securityEmail = (string) ($user['email'] ?? '');
    $securityFormAction = '';
    $securityCancelUrl = base_url('index.php?page=security');
    $securitySetupUrl = base_url('index.php?page=security&setup_2fa=1');
    require __DIR__ . '/components/security-panel.php';
    ?>
</div>
