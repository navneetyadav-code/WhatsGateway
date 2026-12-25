<?php

declare(strict_types=1);

/**
 * Onboarding safety fixes (2026-12-25):
 * - Skip / missing / invalid mode must never select Customer Support.
 * - No session-storage question in onboarding; storage_driver is ignored.
 * - OpenRouter maps to custom provider on the OpenRouter endpoint.
 * - Duplicate onboarding key rows are prevented by deterministic label.
 * - Completed users cannot clobber settings by re-running onboarding.
 */

function onboarding_assert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

require_once dirname(__DIR__) . '/src/lib/Onboarding.php';

echo "Running Onboarding Fixes Suite...\n";

// 1. Mode resolution: support is never a default.
onboarding_assert(onboarding_resolve_mode(null, true) === 'api_only', 'Skip with no mode must land on api_only, not support');
onboarding_assert(onboarding_resolve_mode('', true, 'support') === 'api_only', 'Skip must not honour the old support database default');
onboarding_assert(onboarding_resolve_mode('garbage', true) === 'api_only', 'Skip with invalid mode must land on api_only');
onboarding_assert(onboarding_resolve_mode(null, true, 'personal') === 'personal', 'Skip keeps an already-chosen personal mode');
onboarding_assert(onboarding_resolve_mode(null, false) === null, 'Missing mode on submit must be rejected, not defaulted');
onboarding_assert(onboarding_resolve_mode('garbage', false) === null, 'Invalid mode on submit must be rejected, not defaulted to support');
onboarding_assert(onboarding_resolve_mode('support', false) === 'api_only', 'Removed support mode maps to api_only, never support');
onboarding_assert(onboarding_resolve_mode('support', true) === 'api_only', 'Support on skip maps to api_only');
onboarding_assert(ONBOARDING_MODES === ['personal', 'crm', 'api_only'], 'Onboarding offers personal, crm and api_only');
onboarding_assert(onboarding_resolve_mode('personal', false) === 'personal', 'Explicit personal choice is honoured');
onboarding_assert(onboarding_resolve_mode('api_only', false) === 'api_only', 'Explicit api_only choice is honoured');

// 2. Agent flags: api_only is fully off and never parked on support.
$apiFlags = onboarding_agent_flags('api_only');
onboarding_assert($apiFlags['enabled'] === 0 && $apiFlags['auto_reply_enabled'] === 0, 'api_only must disable the agent');
onboarding_assert($apiFlags['agent_mode'] !== 'support', 'api_only must not park agent_mode on support');
$supportFlags = onboarding_agent_flags('support');
onboarding_assert($supportFlags['agent_mode'] === 'personal' && $supportFlags['enabled'] === 0 && $supportFlags['auto_reply_enabled'] === 0, 'Legacy support value parks agent disabled on personal');
onboarding_assert(onboarding_agent_flags('personal')['agent_mode'] === 'personal', 'personal mode enables personal agent');

// 3. OpenRouter endpoint mapping.
$openRouter = onboarding_provider_config('openrouter');
onboarding_assert($openRouter !== null, 'OpenRouter must be a valid provider');
onboarding_assert($openRouter['provider'] === 'custom', 'OpenRouter stores as custom provider (migration 027 convention)');
onboarding_assert($openRouter['endpoint'] === 'https://openrouter.ai/api/v1', 'OpenRouter endpoint must be openrouter.ai, not api.openai.com');
onboarding_assert($openRouter['settings_column'] === 'custom_api_key', 'OpenRouter key goes to custom_api_key column');
onboarding_assert(!empty($openRouter['model']), 'OpenRouter model must be set');
onboarding_assert(onboarding_provider_config('gemini')['endpoint'] === null, 'Gemini has no custom endpoint');
onboarding_assert(onboarding_provider_config('groq')['settings_column'] === 'groq_api_key', 'Groq column unchanged');
onboarding_assert(onboarding_provider_config('nope') === null, 'Unknown provider must be rejected, not defaulted to Gemini');
// A user-supplied endpoint must not redirect an OpenRouter key elsewhere.
onboarding_assert(
    onboarding_provider_config('openrouter', 'https://evil.example/v1')['endpoint'] === 'https://openrouter.ai/api/v1',
    'OpenRouter endpoint is pinned regardless of submitted endpoint'
);

// 4. Owner name: multibyte-safe truncation and fallback.
[$name, $error] = onboarding_owner_name(str_repeat('é', 150), 'Account', 'personal');
onboarding_assert($error === null && mb_strlen($name) === 100, 'Owner name truncates to 100 multibyte chars');
[$name, $error] = onboarding_owner_name('', 'Navneet', 'personal');
onboarding_assert($name === 'Navneet' && $error === null, 'Empty owner name falls back to account name');
[$name, $error] = onboarding_owner_name('', '', 'personal');
onboarding_assert($error !== null, 'No usable name in personal mode is a validation error');
[$name, $error] = onboarding_owner_name('', '', 'api_only');
onboarding_assert($error === null, 'api_only does not require a display name');

// 5. Source-level guards for the handler and page.
$indexSource = (string) file_get_contents(dirname(__DIR__) . '/public/index.php');
$onboardingSave = substr(
    $indexSource,
    (int) strpos($indexSource, "if (\$page === 'onboarding-save'"),
    (int) strpos($indexSource, "if ((\$page === 'settings-security'") - (int) strpos($indexSource, "if (\$page === 'onboarding-save'")
);
onboarding_assert(!str_contains($onboardingSave, "\$_POST['storage_driver']"), 'onboarding-save must ignore storage_driver input');
onboarding_assert(!str_contains($onboardingSave, 'apply_storage_driver_change'), 'onboarding-save must not switch storage drivers');
onboarding_assert(!str_contains($onboardingSave, "?? 'support'"), 'onboarding-save must not default mode to support');
onboarding_assert(str_contains($onboardingSave, 'onboarding_resolve_mode'), 'onboarding-save must use the tested mode resolver');
onboarding_assert(str_contains($onboardingSave, "onboarding_completed"), 'onboarding-save must guard already-completed users');
onboarding_assert(str_contains($onboardingSave, 'SELECT id FROM ai_provider_keys WHERE user_id = ? AND provider = ? AND label = ?'), 'onboarding key insert must dedupe by deterministic label');

$pageSource = (string) file_get_contents(dirname(__DIR__) . '/src/pages/onboarding.php');
onboarding_assert(!str_contains($pageSource, 'storage_driver'), 'Onboarding page must not ask about session storage/database');
onboarding_assert(!str_contains($pageSource, 'cdn.tailwindcss.com'), 'Onboarding page must not load Tailwind from CDN');
onboarding_assert(!str_contains($pageSource, 'onclick='), 'Onboarding page must not use inline handlers');
onboarding_assert(!str_contains($pageSource, 'text-body-sm') && !str_contains($pageSource, 'text-meta'), 'Onboarding page must not use undefined app.css-only classes');
onboarding_assert(!str_contains($pageSource, 'value="support"'), 'Onboarding must not offer a Customer Support mode card');
onboarding_assert(!str_contains($pageSource, 'Customer Support Agent'), 'Onboarding must not show Customer Support copy');
onboarding_assert(str_contains($pageSource, 'logo-bubble-click.svg'), 'Onboarding must use the locked Bubble Click logo');
onboarding_assert(str_contains($pageSource, 'aria-current'), 'Stepper must expose aria-current');
onboarding_assert(str_contains($pageSource, 'aria-pressed'), 'Show/Hide toggle must expose aria-pressed');
// Sticky footer: .actions sticks, and no ancestor may break it with overflow:hidden.
onboarding_assert(
    (bool) preg_match('/\.actions\s*\{[^}]*position:\s*sticky;[^}]*bottom:\s*0;/s', $pageSource),
    'Onboarding actions footer must be sticky at bottom: 0'
);
onboarding_assert(
    !(bool) preg_match('/\.card\s*\{[^}]*overflow:\s*hidden/s', $pageSource),
    'Card must not use overflow:hidden (it breaks the sticky footer)'
);

echo "Onboarding Fixes Suite: all assertions passed.\n";
