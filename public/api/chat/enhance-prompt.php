<?php

declare(strict_types=1);

require_once __DIR__ . '/_auth.php';

$user = get_chat_authenticated_user();
$userId = (int) $user['id'];
$pdo = Database::pdo();

$input = json_decode(file_get_contents('php://input'), true) ?? [];
$rawText = trim((string) ($input['raw_text'] ?? ''));
$tone = trim((string) ($input['tone'] ?? 'professional_warm'));
$agentMode = trim((string) ($input['agent_mode'] ?? ''));
$ownerName = trim((string) ($input['owner_name'] ?? ''));

if ($rawText === '') {
    json_response([
        'ok' => false,
        'error' => 'Please provide some rough notes or details first in the text box.'
    ], 422);
}

// 1. Fetch user's baseline AI settings
$stmt = $pdo->prepare('SELECT * FROM ai_agent_settings WHERE user_id = ? LIMIT 1');
$stmt->execute([$userId]);
$settings = $stmt->fetch() ?: [];

if ($agentMode === '') {
    $agentMode = (string) ($settings['agent_mode'] ?? 'support');
}
if ($ownerName === '') {
    $ownerName = trim((string) ($settings['owner_name'] ?? ''));
}

// 2. Fetch active AI credentials from dedicated table (configured in /ai-credentials)
$loadedKeys = AiProviderClient::loadUserKeysByProvider($pdo, $userId, $settings);
$keysByProvider = $loadedKeys['keys_by_provider'];

$hasKeys = !empty($keysByProvider['gemini']) || !empty($keysByProvider['groq']) || !empty($keysByProvider['openrouter']);
if (!$hasKeys) {
    json_response([
        'ok' => false,
        'needs_credentials' => true,
        'error' => 'No active AI API keys configured. Please add an API key under AI Provider Keys (/ai-credentials) first.'
    ], 400);
}

// 3. Tone instructions
$toneInstructions = match ($tone) {
    'friendly_hinglish' => 'Warm, conversational, and naturally bilingual in English and friendly everyday Hinglish. Welcoming with appropriate WhatsApp emojis.',
    'formal_authoritative' => 'Polished, courteous, and authoritative business vocabulary without unnecessary colloquialisms.',
    'concise_direct' => 'Crisp, ultra-concise, and straight to the point. No conversational filler; direct actionable points.',
    default => 'Professional yet warm, helpful, empathetic, and approachable with clean WhatsApp formatting.'
};

// 4. Salutation instruction using ONLY user-defined Owner Name / Salute
$targetOwner = ($ownerName !== '') ? $ownerName : 'the owner';
$addressDirective = ($ownerName !== '') ? "Address the owner directly as \"{$ownerName}\"." : "Address the owner respectfully.";

// 5. Build Meta-Prompt based on Operating Mode
if ($agentMode === 'personal') {
    $metaPrompt = <<<PROMPT
You are a professional prompt writer. Convert the user's raw notes into a clean, concise System Prompt for their WhatsApp Personal Assistant.

[USER NOTES]
{$rawText}

[OWNER NAME / SALUTE]
{$targetOwner} ({$addressDirective})

[TONE]
{$toneInstructions}

[TASK]
Write a high quality system prompt for the assistant based strictly on the user notes above.

Structure the prompt cleanly:
1. Persona statement: "You are the dedicated WhatsApp Personal Assistant for {$targetOwner}."
2. Responsibilities: Take ONLY the specific tasks from [USER NOTES] and format them into clear bullet points.
3. Guidelines & Style: Apply the requested tone and standard WhatsApp formatting (*bold* for emphasis, clean single-line bullets).

STRICT CONSTRAINTS:
- DO NOT invent or assume any extra tasks, services, or routines not found in [USER NOTES].
- DO NOT include meta-commentary, prompt engineering rules, or warnings (NEVER write phrases like "No Hard-Coded Names", "Anti-hallucination", "Scope enforcement", or warnings to the user).
- Output ONLY the final system prompt text. No markdown code blocks (no ```).
PROMPT;
} else {
    $metaPrompt = <<<PROMPT
You are a professional prompt writer. Convert the business owner's raw notes into a clean, concise System Prompt for their WhatsApp Customer Support Assistant.

[USER NOTES]
{$rawText}

[TONE]
{$toneInstructions}

[TASK]
Write a high quality system prompt for the support bot based strictly on the user notes above.

Structure the prompt cleanly:
1. Persona statement: State the assistant is the customer support assistant for the business.
2. Responsibilities: Structure ONLY the facts, policies, and instructions from [USER NOTES] into clear bullet points. If information is not covered in the notes, instruct the bot to politely offer human support.
3. Communication & Formatting: Apply the requested tone and standard WhatsApp formatting (*bold* for emphasis, clean single-line bullets).

STRICT CONSTRAINTS:
- DO NOT invent or assume products, prices, warranties, or services not found in [USER NOTES].
- DO NOT include meta-commentary, prompt engineering rules, or warnings (NEVER write phrases like "No Hard-Coded Names", "Zero hallucination", or prompt disclaimers).
- Output ONLY the final system prompt text. No markdown code blocks (no ```).
PROMPT;
}

// 6. Determine Provider Order based on User Priority
$providerOrder = AiProviderClient::providerOrder((string) ($settings['provider_priority'] ?? 'gemini'));

$enhanced = null;
$usedProvider = null;
$lastError = null;

$defaultModels = [
    'gemini' => (string) (config_env('DEFAULT_GEMINI_MODEL') ?: 'gemini-2.5-flash'),
    'groq' => (string) (config_env('DEFAULT_GROQ_MODEL') ?: 'llama-3.3-70b-versatile'),
    'openrouter' => (string) (config_env('DEFAULT_OPENROUTER_MODEL') ?: 'meta-llama/llama-3.3-70b-instruct'),
];
$providerLabels = ['gemini' => 'Google Gemini', 'groq' => 'Groq', 'openrouter' => 'OpenRouter'];

foreach ($providerOrder as $prov) {
    if ($enhanced !== null) break;
    $keys = $keysByProvider[$prov] ?? [];
    if (empty($keys)) continue;

    foreach ($keys as $kRecord) {
        $apiKey = decrypt_credential(trim((string) ($kRecord['api_key'] ?? '')));
        if ($apiKey === '') continue;

        $settingModelKey = $prov === 'openrouter' ? ($settings['custom_model'] ?? ($settings['openrouter_model'] ?? '')) : ($settings["{$prov}_model"] ?? '');
        $candModel = trim((string) ($kRecord['model'] ?? $settingModelKey)) ?: $defaultModels[$prov];
        if ($prov === 'gemini') {
            $candModel = preg_replace('/^models\//', '', $candModel);
        }

        $opts = [
            'temperature' => 0.2,
            'max_tokens' => 1000,
            'timeout' => 20,
            'ssl_verify' => false,
            'endpoint' => (string) ($kRecord['endpoint'] ?? ''),
        ];
        if ($prov === 'openrouter' && empty($opts['endpoint'])) {
            $opts['extra_headers'] = [
                'HTTP-Referer: ' . base_url(''),
                'X-Title: WhatsGateway Prompt Enhancer',
            ];
        }

        try {
            $res = AiProviderClient::call($prov, $apiKey, $candModel, $metaPrompt, $opts);
            $keyId = !empty($kRecord['id']) ? (int) $kRecord['id'] : null;
            if ($res['ok'] && $res['text'] !== '') {
                $enhanced = $res['text'];
                $usedProvider = "{$providerLabels[$prov]} ({$candModel})";
                AiProviderClient::markKeyStatus($pdo, $keyId, $userId, true);
                break 2;
            }
            $lastError = "{$providerLabels[$prov]} [{$res['status']}]: " . ($res['error'] ?: 'Empty response');
            AiProviderClient::markKeyStatus($pdo, $keyId, $userId, false, $lastError);
        } catch (\Throwable $e) {
            $lastError = "{$providerLabels[$prov]} exception: " . $e->getMessage();
        }
    }
}

// 7. Failover or Format Output
if (empty($enhanced)) {
    json_response([
        'ok' => false,
        'error' => 'AI Rewrite request failed: ' . ($lastError ?: 'Rate limit or connection issue. Please verify your keys in /ai-credentials.')
    ], 502);
}

// Clean any accidental markdown fence wrappers
$enhanced = preg_replace('/^```(?:markdown|text)?\s*/i', '', $enhanced);
$enhanced = preg_replace('/\s*```$/', '', $enhanced);

// Filter out any leaked prompt-engineering warnings, meta-rules, or disclaimers
$enhanced = preg_replace('/^.*(?:no\s+hard[- ]?coded\s+names?|zero\s+task\s+hallucination|scope\s+enforcement|critical\s+rules|strict\s+constraints).*$/mi', '', $enhanced);
$enhanced = preg_replace('/^[ \t]*[\r\n]+/m', "\n", $enhanced);
$enhanced = trim($enhanced);

json_response([
    'ok' => true,
    'enhanced_prompt' => $enhanced,
    'provider' => $usedProvider
]);
