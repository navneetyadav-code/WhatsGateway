<?php
declare(strict_types=1);

$userId = (int) ($user['id'] ?? ($_SESSION['user_id'] ?? 1));

// 1. WhatsApp Connection Status
['session' => $waSession, 'deviceConnected' => $deviceConnected] = DashboardContext::deviceSession($userId);
$devicePhone = $waSession['phone'] ?? null;

// 2. Load Agent Mode
$agentMode = 'personal';
try {
    $modeStmt = $pdo->prepare('SELECT agent_mode, owner_name FROM ai_agent_settings WHERE user_id = ? LIMIT 1');
    $modeStmt->execute([$userId]);
    $agentSettings = $modeStmt->fetch() ?: [];
    $agentMode = (string) ($agentSettings['agent_mode'] ?? 'personal');
    if ($agentMode !== 'personal') {
        $agentMode = 'personal';
    }
    $ownerName = trim((string) ($agentSettings['owner_name'] ?? ''));
    if ($ownerName === '' || $ownerName === 'Boss') {
        $ownerName = trim((string) ($user['name'] ?? 'Boss')) ?: 'Boss';
    }
} catch (\Throwable $e) {
    $ownerName = trim((string) ($user['name'] ?? 'Boss')) ?: 'Boss';
}

// 3. Load All Memories with Performance Counts
$userMemories = [];
$totalMemories = 0;
$bossMemoriesCount = 0;
$customerMemoriesCount = 0;
$temporaryMemoriesCount = 0;

$memoryListLimit = 100;
try {
    $aggStmt = $pdo->prepare(
        "SELECT COUNT(*) AS total,
                COALESCE(SUM(contact_phone IS NULL OR contact_phone = ''), 0) AS boss,
                COALESCE(SUM(contact_phone IS NOT NULL AND contact_phone <> ''), 0) AS customer,
                COALESCE(SUM(expires_at IS NOT NULL), 0) AS temporary
         FROM ai_user_memory WHERE user_id = ?"
    );
    $aggStmt->execute([$userId]);
    $agg = $aggStmt->fetch() ?: [];
    $totalMemories = (int) ($agg['total'] ?? 0);
    $bossMemoriesCount = (int) ($agg['boss'] ?? 0);
    $customerMemoriesCount = (int) ($agg['customer'] ?? 0);
    $temporaryMemoriesCount = (int) ($agg['temporary'] ?? 0);

    $mStmt = $pdo->prepare(
        'SELECT id, contact_phone, memory_type, is_durable, expires_at, memory_key, memory_value, access_count, last_accessed_at, updated_at
         FROM ai_user_memory
         WHERE user_id = ?
         ORDER BY id DESC
         LIMIT ' . $memoryListLimit
    );
    $mStmt->execute([$userId]);
    $userMemories = $mStmt->fetchAll();
} catch (\Throwable $e) {
    $userMemories = [];
}
$memoriesTruncated = $totalMemories > count($userMemories);

// 4. Load Few-Shot Training Examples
$trainingExamples = [];
$totalTrainingCount = 0;
try {
    $tCountStmt = $pdo->prepare('SELECT COUNT(*) FROM ai_training_examples WHERE user_id = ?');
    $tCountStmt->execute([$userId]);
    $totalTrainingCount = (int) $tCountStmt->fetchColumn();

    $tStmt = $pdo->prepare(
        'SELECT id, category, user_query, ideal_response, negative_constraint, is_active, created_at
         FROM ai_training_examples
         WHERE user_id = ?
         ORDER BY id DESC
         LIMIT ' . $memoryListLimit
    );
    $tStmt->execute([$userId]);
    $trainingExamples = $tStmt->fetchAll();
} catch (\Throwable $e) {
    $trainingExamples = [];
}
$trainingTruncated = $totalTrainingCount > count($trainingExamples);
