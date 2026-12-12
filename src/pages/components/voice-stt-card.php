<?php
/**
 * Reusable Voice Note Transcription (STT) Settings Card
 * Expected variables:
 * - $toolsConfig (array): decoded tools_config JSON from ai_agent_settings
 * - $voiceAccent (string, optional): 'emerald' | 'blue' (defaults to 'emerald')
 */
$voiceAccent = ($voiceAccent ?? 'emerald') === 'blue' ? 'blue' : 'emerald';
$voiceCfg = is_array($toolsConfig['voice_stt'] ?? null) ? $toolsConfig['voice_stt'] : [];
$voiceEnabled = !empty($voiceCfg['enabled']);
$voiceProvider = (string) ($voiceCfg['provider'] ?? 'groq');
$voiceModel = (string) ($voiceCfg['model'] ?? '');
$voiceEndpoint = (string) ($voiceCfg['endpoint'] ?? '');
$voiceLanguage = (string) ($voiceCfg['language'] ?? '');
$voiceMaxSeconds = (int) ($voiceCfg['maxSeconds'] ?? ($voiceCfg['max_seconds'] ?? 120));
if ($voiceMaxSeconds <= 0) {
    $voiceMaxSeconds = 120;
}

$voiceProviders = [
    'groq'          => 'Groq Whisper (whisper-large-v3-turbo)',
    'openai'        => 'OpenAI Whisper (whisper-1)',
    'gemini'        => 'Gemini Multimodal Audio',
    'custom_openai' => 'Custom OpenAI-Compatible HTTP',
    'local_http'    => 'Self-Hosted HTTP (faster-whisper / LocalAI)',
    'local_cli'     => 'Local CLI Binary (whisper.cpp — No Key)',
];

$needsEndpoint = in_array($voiceProvider, ['custom_openai', 'local_http', 'local_cli'], true);
$peerBg = $voiceAccent === 'blue' ? 'peer-checked:bg-blue-600' : 'peer-checked:bg-emerald-600';
$ringCls = $voiceAccent === 'blue' ? 'focus:ring-blue-500/20 focus:border-blue-500' : 'focus:ring-emerald-500/20 focus:border-emerald-500';
?>
<div class="bg-white rounded-xl border border-slate-200/80 shadow-card p-4 sm:p-5 space-y-3.5">
    <input type="hidden" name="voice_stt_submitted" value="1">
    <div class="flex items-center justify-between pb-2.5 border-b border-slate-100">
        <div>
            <h2 class="text-[13px] font-bold text-slate-900">Voice Note Transcription (STT)</h2>
            <p class="text-[11px] text-slate-400">Transcribe incoming WhatsApp voice notes before AI reply</p>
        </div>
        <label class="relative inline-flex items-center cursor-pointer">
            <input type="checkbox" name="voice_stt_enabled" value="1" <?= $voiceEnabled ? 'checked' : '' ?> class="sr-only peer">
            <div class="w-9 h-5 bg-slate-200 peer-focus:outline-none rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-slate-300 after:border after:rounded-full after:h-4 after:w-4 after:transition-all duration-200 <?= $peerBg ?>"></div>
        </label>
    </div>

    <div class="space-y-2.5">
        <div>
            <label for="voiceSttProvider" class="block text-[11px] font-semibold text-slate-700 mb-1">STT Provider</label>
            <select id="voiceSttProvider"
                    name="voice_stt_provider"
                    onchange="toggleVoiceEndpointField(this.value)"
                    class="w-full text-[12px] font-medium rounded-lg border border-slate-200 bg-white p-2 focus:outline-none focus:ring-2 <?= $ringCls ?>">
                <?php foreach ($voiceProviders as $vpKey => $vpLabel): ?>
                    <option value="<?= e($vpKey) ?>" <?= $voiceProvider === $vpKey ? 'selected' : '' ?>><?= e($vpLabel) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="grid grid-cols-2 gap-2">
            <div>
                <label for="voiceSttModel" class="block text-[11px] font-semibold text-slate-700 mb-1">Model Override</label>
                <input type="text"
                       id="voiceSttModel"
                       name="voice_stt_model"
                       value="<?= e($voiceModel) ?>"
                       placeholder="Default for provider"
                       class="w-full text-[12px] placeholder:text-[11px] placeholder:text-slate-400 rounded-lg border border-slate-200 bg-white p-2 focus:outline-none focus:ring-2 <?= $ringCls ?>">
            </div>
            <div>
                <label for="voiceSttLanguage" class="block text-[11px] font-semibold text-slate-700 mb-1">Language Hint</label>
                <input type="text"
                       id="voiceSttLanguage"
                       name="voice_stt_language"
                       value="<?= e($voiceLanguage) ?>"
                       placeholder="Auto (e.g. hi, en)"
                       maxlength="10"
                       class="w-full text-[12px] placeholder:text-[11px] placeholder:text-slate-400 rounded-lg border border-slate-200 bg-white p-2 focus:outline-none focus:ring-2 <?= $ringCls ?>">
            </div>
        </div>

        <div id="voiceSttEndpointWrap" class="<?= $needsEndpoint ? '' : 'hidden' ?>">
            <label for="voiceSttEndpoint" class="block text-[11px] font-semibold text-slate-700 mb-1">Endpoint URL or CLI Binary</label>
            <input type="text"
                   id="voiceSttEndpoint"
                   name="voice_stt_endpoint"
                   value="<?= e($voiceEndpoint) ?>"
                   placeholder="http://127.0.0.1:8000/v1/audio/transcriptions"
                   class="w-full text-[12px] font-mono placeholder:text-[11px] placeholder:text-slate-400 rounded-lg border border-slate-200 bg-white p-2 focus:outline-none focus:ring-2 <?= $ringCls ?>">
        </div>

        <div>
            <label for="voiceSttMaxSeconds" class="block text-[11px] font-semibold text-slate-700 mb-1">Max Audio Duration (seconds)</label>
            <input type="number"
                   id="voiceSttMaxSeconds"
                   name="voice_stt_max_seconds"
                   value="<?= e((string) $voiceMaxSeconds) ?>"
                   min="10"
                   max="600"
                   step="10"
                   class="w-full text-[12px] rounded-lg border border-slate-200 bg-white p-2 focus:outline-none focus:ring-2 <?= $ringCls ?>">
        </div>
    </div>
</div>
<script>
function toggleVoiceEndpointField(provider) {
    var wrap = document.getElementById('voiceSttEndpointWrap');
    if (!wrap) return;
    var show = ['custom_openai', 'local_http', 'local_cli'].indexOf(provider) !== -1;
    wrap.classList.toggle('hidden', !show);
}
</script>
