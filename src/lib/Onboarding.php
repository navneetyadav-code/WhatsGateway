<?php

declare(strict_types=1);

/**
 * Onboarding decision logic, kept pure so it can be unit-tested without a
 * database or a live request.
 *
 * Safety rules encoded here:
 * - Customer Support mode is removed. It is not offered, a stale 'support'
 *   submission maps to the no-auto-reply API-only mode, missing/invalid
 *   input is an error, and skipping setup lands on API-only.
 * - OpenRouter is a Custom (OpenAI-compatible) provider pinned to the
 *   OpenRouter endpoint, matching worker/provider-keys.mjs and migration 027.
 */

const ONBOARDING_MODES = ['personal', 'api_only'];
const ONBOARDING_OPENROUTER_ENDPOINT = 'https://openrouter.ai/api/v1';
const ONBOARDING_OPENROUTER_MODEL = 'meta-llama/llama-3.3-70b-instruct:free';

/**
 * Resolve the workspace mode for an onboarding submission.
 *
 * Returns null when the submission must be rejected (missing/invalid mode
 * on a real submit). Skipping never selects Customer Support: it keeps an
 * already-chosen valid mode, otherwise it falls back to api_only, the only
 * mode with auto-replies disabled.
 */
function onboarding_resolve_mode(?string $rawMode, bool $skip, ?string $existingMode = null): ?string
{
    $rawMode = trim((string) $rawMode);
    if (in_array($rawMode, ONBOARDING_MODES, true)) {
        return $rawMode;
    }
    if ($rawMode === 'support') {
        // Removed mode submitted by a stale form/draft: land on api_only,
        // the mode with auto-replies disabled. Never honour support.
        return 'api_only';
    }
    if ($skip) {
        $existingMode = trim((string) $existingMode);
        // A pre-existing support value here is the old database default, not
        // a user choice, so it is not honoured on skip.
        if (in_array($existingMode, ['personal', 'api_only'], true)) {
            return $existingMode;
        }
        return 'api_only';
    }
    return null;
}

/** Agent mode + enable flags for a resolved workspace mode. */
function onboarding_agent_flags(string $workspaceMode): array
{
    return match ($workspaceMode) {
        'personal' => ['agent_mode' => 'personal', 'enabled' => 1, 'auto_reply_enabled' => 1],
        // API-only (and any legacy/unknown value): agent fully off.
        // agent_mode is parked on personal so a later accidental enable can
        // never start answering as support.
        default => ['agent_mode' => 'personal', 'enabled' => 0, 'auto_reply_enabled' => 0],
    };
}

/**
 * Normalise the optional AI provider choice.
 *
 * Returns null for an unknown provider. OpenRouter maps to the custom
 * provider with the OpenRouter endpoint and model, exactly as
 * worker/provider-keys.mjs (openrouter -> custom) and migration 027 store
 * it. The legacy settings column for OpenRouter/Custom is custom_api_key.
 */
function onboarding_provider_config(?string $rawProvider, ?string $rawEndpoint = null): ?array
{
    $provider = strtolower(trim((string) $rawProvider));
    $endpoint = trim((string) $rawEndpoint);

    return match ($provider) {
        'gemini' => [
            'provider' => 'gemini',
            'endpoint' => null,
            'model' => null,
            'settings_column' => 'gemini_api_key',
            'label' => 'Onboarding Gemini Key',
        ],
        'groq' => [
            'provider' => 'groq',
            'endpoint' => null,
            'model' => null,
            'settings_column' => 'groq_api_key',
            'label' => 'Onboarding Groq Key',
        ],
        'openrouter' => [
            'provider' => 'custom',
            'endpoint' => ONBOARDING_OPENROUTER_ENDPOINT,
            'model' => ONBOARDING_OPENROUTER_MODEL,
            'settings_column' => 'custom_api_key',
            'label' => 'Onboarding OpenRouter Key',
        ],
        'custom' => [
            'provider' => 'custom',
            'endpoint' => $endpoint !== '' ? $endpoint : 'https://api.openai.com/v1',
            'model' => null,
            'settings_column' => 'custom_api_key',
            'label' => 'Onboarding Custom Key',
        ],
        default => null,
    };
}

/**
 * Validate/normalise the display or organisation name.
 *
 * Returns [name, error]. Truncation is multibyte-safe. An empty name falls
 * back to the account name; only when there is no usable name at all and
 * the mode needs one is it an error.
 */
function onboarding_owner_name(?string $rawName, ?string $accountName, string $workspaceMode): array
{
    $name = trim((string) $rawName);
    if ($name === '') {
        $name = trim((string) $accountName);
    }
    if ($name === '') {
        if ($workspaceMode === 'api_only') {
            return ['', null];
        }
        return ['', 'Please enter your name or organisation name.'];
    }
    if (mb_strlen($name) > 100) {
        $name = rtrim(mb_substr($name, 0, 100));
    }
    return [$name, null];
}
