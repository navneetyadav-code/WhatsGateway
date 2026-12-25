<?php
declare(strict_types=1);

$userId = (int) ($user['id'] ?? ($_SESSION['user_id'] ?? 1));
$agentMode = $agentMode ?? resolve_user_active_agent_mode($userId, $pdo);

// Load all installed tools for this user within the active assistant mode ONLY
$installedStmt = $pdo->prepare(
    'SELECT id, tool_slug, display_name, category, description, parameters_schema, execution_config, rbac_roles, is_active
     FROM ai_custom_tools
     WHERE user_id = ? AND agent_mode = ?
     ORDER BY id DESC LIMIT 250'
);
$installedStmt->execute([$userId, $agentMode]);
$installedRows = $installedStmt->fetchAll();
$installedMap = [];
foreach ($installedRows as $ir) {
    $installedMap[$ir['tool_slug']] = $ir;
}

// Preset Catalog Definition
$appStorePresets = [
    [
        'slug' => 'get_weather',
        'title' => 'Real-Time Weather Forecaster',
        'category' => 'rest_api',
        'category_label' => 'Normal REST API',
        'group' => 'Forecasting',
        'icon' => '☁️',
        'badge_color' => 'blue',
        'recommended_mode' => 'Personal & Support',
        'short_description' => 'Real-time temperature and forecast for any city or coordinates.',
        'description' => 'Fetches live weather reports, temperature (°C), relative humidity, and weather codes for any city or GPS coordinates via Open-Meteo.',
        'parameters' => [
            ['name' => 'latitude', 'type' => 'NUMBER', 'description' => 'Latitude coordinate (e.g. 28.6139 for Delhi)', 'required' => true],
            ['name' => 'longitude', 'type' => 'NUMBER', 'description' => 'Longitude coordinate (e.g. 77.2090 for Delhi)', 'required' => true]
        ],
        'execution_config' => [
            'method' => 'GET',
            'url' => 'https://api.open-meteo.com/v1/forecast?latitude={latitude}&longitude={longitude}&current=temperature_2m,relative_humidity_2m,weather_code'
        ],
        'rbac_roles' => ['guest', 'customer', 'admin'],
        'agent_modes' => ['personal', 'support']
    ]
];

// Strictly filter App Store presets to the active assistant mode
$appStorePresets = array_values(array_filter(
    $appStorePresets,
    static fn(array $preset): bool => app_store_preset_allowed_for_mode($preset, $agentMode)
));

$activeFilter = trim((string) ($_GET['filter'] ?? 'all'));
