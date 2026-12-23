/**
 * WhatsGateway Voice Transcription Engine (STT)
 * ---------------------------------------------
 * Provider-agnostic, explicit-configuration Speech-to-Text module.
 * Supports cloud API key providers (Groq, OpenAI, Gemini, Custom OpenAI-compatible)
 * as well as keyless self-hosted HTTP servers (faster-whisper / whisper.cpp / LocalAI)
 * and local CLI binaries.
 *
 * Design rules:
 * - Zero silent fallback ladders: only the explicitly configured provider runs.
 * - Zero hardcoded secrets, keys, endpoints, or personal details.
 * - Deterministic structured result: { ok, text, language, provider, model, durationMs, code, error }.
 */

import { execFile } from 'node:child_process';
import { writeFile, unlink } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { randomBytes } from 'node:crypto';
import { promisify } from 'node:util';
import { assertSafeWebhookUrl } from './ssrf-validator.mjs';

const execFileAsync = promisify(execFile);

export const VOICE_STT_PROVIDERS = Object.freeze([
  'groq',
  'openai',
  'gemini',
  'custom_openai',
  'local_http',
  'local_cli'
]);

const DEFAULT_ENDPOINTS = Object.freeze({
  groq: 'https://api.groq.com/openai/v1/audio/transcriptions',
  openai: 'https://api.openai.com/v1/audio/transcriptions'
});

const DEFAULT_MODELS = Object.freeze({
  groq: 'whisper-large-v3',
  openai: 'whisper-1',
  gemini: 'gemini-2.5-flash',
  custom_openai: 'whisper-1',
  local_http: 'whisper-1',
  local_cli: ''
});

// Generic guidance only: no domain vocabulary, so the model listens to the
// speech itself instead of expecting particular words.
export const TRANSCRIPTION_PROMPT = 'Listen carefully and transcribe the speech accurately and cleanly, in the language and script actually spoken. Preserve the exact meaning, names, numbers, dates and times as spoken. Do not translate, summarise, add or omit words.';

export const DEFAULT_VOICE_CONFIG = Object.freeze({
  enabled: false,
  provider: 'groq',
  model: '',
  endpoint: '',
  language: '',
  maxSeconds: 120,
  maxBytes: 25 * 1024 * 1024,
  timeoutMs: 25000
});

/**
 * Normalize raw DB/tools_config voice_stt object into an explicit, validated config.
 * Never falls back to a different provider if an invalid provider string is supplied.
 */
export function normalizeVoiceConfig(rawConfig) {
  const src = (rawConfig && typeof rawConfig === 'object') ? rawConfig : {};
  const enabled = src.enabled === true || src.enabled === 1 || src.enabled === '1';
  const provider = String(src.provider ?? DEFAULT_VOICE_CONFIG.provider).trim().toLowerCase();

  const maxSecondsRaw = Number(src.maxSeconds ?? src.max_seconds ?? DEFAULT_VOICE_CONFIG.maxSeconds);
  const maxBytesRaw = Number(src.maxBytes ?? src.max_bytes ?? DEFAULT_VOICE_CONFIG.maxBytes);
  const timeoutRaw = Number(src.timeoutMs ?? src.timeout_ms ?? DEFAULT_VOICE_CONFIG.timeoutMs);

  return {
    enabled,
    provider,
    model: String(src.model ?? '').trim(),
    endpoint: String(src.endpoint ?? '').trim(),
    language: String(src.language ?? '').trim(),
    maxSeconds: Number.isFinite(maxSecondsRaw) && maxSecondsRaw > 0 ? Math.min(maxSecondsRaw, 600) : DEFAULT_VOICE_CONFIG.maxSeconds,
    maxBytes: Number.isFinite(maxBytesRaw) && maxBytesRaw > 0 ? Math.min(maxBytesRaw, 50 * 1024 * 1024) : DEFAULT_VOICE_CONFIG.maxBytes,
    timeoutMs: Number.isFinite(timeoutRaw) && timeoutRaw >= 3000 ? Math.min(timeoutRaw, 120000) : DEFAULT_VOICE_CONFIG.timeoutMs
  };
}

/**
 * Map MIME types (including WhatsApp's "audio/ogg; codecs=opus") to file extension + clean MIME.
 */
export function resolveAudioFormat(mimetype) {
  const raw = String(mimetype || 'audio/ogg').split(';')[0].trim().toLowerCase();
  const extMap = {
    'audio/ogg': 'ogg',
    'audio/opus': 'ogg',
    'audio/mpeg': 'mp3',
    'audio/mp3': 'mp3',
    'audio/mp4': 'm4a',
    'audio/m4a': 'm4a',
    'audio/x-m4a': 'm4a',
    'audio/aac': 'aac',
    'audio/wav': 'wav',
    'audio/x-wav': 'wav',
    'audio/webm': 'webm',
    'audio/flac': 'flac',
    'audio/amr': 'amr'
  };
  return {
    mimeType: raw || 'audio/ogg',
    extension: extMap[raw] || 'ogg'
  };
}

/**
 * Resolve credentials/endpoint strictly for the chosen provider (no cross-provider fallback).
 */
export function resolveProviderTarget(voiceConfig, aiSettings, env = process.env) {
  const provider = voiceConfig.provider;
  if (!VOICE_STT_PROVIDERS.includes(provider)) {
    return { ok: false, code: 'INVALID_PROVIDER', error: `Unsupported STT provider: ${provider}` };
  }

  const model = voiceConfig.model || DEFAULT_MODELS[provider] || '';

  if (provider === 'groq') {
    const apiKey = String(aiSettings?.groq_api_key || '').trim();
    if (!apiKey) {
      return { ok: false, code: 'CONFIG_MISSING', error: 'Groq API key is not configured for voice transcription.' };
    }
    return { ok: true, adapter: 'multipart', provider, endpoint: DEFAULT_ENDPOINTS.groq, apiKey, model };
  }

  if (provider === 'openai') {
    const apiKey = String(aiSettings?.custom_api_key || '').trim();
    if (!apiKey) {
      return { ok: false, code: 'CONFIG_MISSING', error: 'OpenAI API key is not configured for voice transcription.' };
    }
    return { ok: true, adapter: 'multipart', provider, endpoint: DEFAULT_ENDPOINTS.openai, apiKey, model };
  }

  if (provider === 'custom_openai') {
    const endpoint = voiceConfig.endpoint || String(aiSettings?.custom_endpoint || '').trim();
    if (!endpoint) {
      return { ok: false, code: 'CONFIG_MISSING', error: 'Custom OpenAI-compatible STT endpoint is required.' };
    }
    const normalizedEndpoint = endpoint.endsWith('/audio/transcriptions')
      ? endpoint
      : `${endpoint.replace(/\/+$/, '')}/audio/transcriptions`;
    const apiKey = String(aiSettings?.custom_api_key || '').trim();
    return { ok: true, adapter: 'multipart', provider, endpoint: normalizedEndpoint, apiKey, model };
  }

  if (provider === 'local_http') {
    const operatorEndpoint = String(env?.VOICE_STT_LOCAL_ENDPOINT || '').trim();
    if (!operatorEndpoint) {
      return { ok: false, code: 'CONFIG_MISSING', error: 'Local HTTP STT endpoint is not configured.' };
    }
    const configuredEndpoint = String(voiceConfig.endpoint || '').trim();
    let endpoint = operatorEndpoint;
    if (configuredEndpoint) {
      let parsedOperator;
      let parsedTarget;
      try {
        parsedOperator = new URL(operatorEndpoint);
        parsedTarget = new URL(configuredEndpoint);
      } catch {
        return { ok: false, code: 'SSRF_BLOCKED', error: 'Local HTTP STT endpoint URL is invalid.' };
      }
      const effectivePort = (u) => u.port || (u.protocol === 'https:' ? '443' : '80');
      const normalizeHost = (h) => h.toLowerCase().replace(/^\[|\]$/g, '');
      if (
        parsedTarget.protocol !== parsedOperator.protocol ||
        normalizeHost(parsedTarget.hostname) !== normalizeHost(parsedOperator.hostname) ||
        effectivePort(parsedTarget) !== effectivePort(parsedOperator) ||
        parsedTarget.pathname !== parsedOperator.pathname ||
        parsedTarget.search !== ''
      ) {
        return {
          ok: false,
          code: 'SSRF_BLOCKED',
          error: 'Local HTTP STT endpoint host and port must match operator-configured VOICE_STT_LOCAL_ENDPOINT.'
        };
      }
      endpoint = configuredEndpoint;
    }
    const apiKey = String(aiSettings?.custom_api_key || env?.VOICE_STT_LOCAL_KEY || '').trim();
    return { ok: true, adapter: 'multipart', provider, endpoint, apiKey, model };
  }

  if (provider === 'gemini') {
    const apiKey = String(aiSettings?.gemini_api_key || '').trim();
    if (!apiKey) {
      return { ok: false, code: 'CONFIG_MISSING', error: 'Gemini API key is not configured for voice transcription.' };
    }
    return { ok: true, adapter: 'gemini', provider, apiKey, model };
  }

  // local_cli: strictly operator-controlled via VOICE_STT_CLI_BIN env var (never tenant-supplied endpoint)
  const binaryPath = String(env?.VOICE_STT_CLI_BIN || '').trim();
  if (!binaryPath) {
    return { ok: false, code: 'CONFIG_MISSING', error: 'Local CLI STT binary path (VOICE_STT_CLI_BIN) is not configured.' };
  }
  return { ok: true, adapter: 'local_cli', provider, binaryPath, model };
}

async function runMultipartAdapter({ buffer, audioFormat, language, target, timeoutMs, fetchImpl }) {
  try {
    await assertSafeWebhookUrl(target.endpoint, {
      allowHttp: target.provider === 'local_http',
      allowLoopback: target.provider === 'local_http',
    });
  } catch (err) {
    return { ok: false, code: 'SSRF_BLOCKED', error: err?.message || 'STT endpoint failed SSRF validation.' };
  }

  const form = new FormData();
  const blob = new Blob([buffer], { type: audioFormat.mimeType });
  form.append('file', blob, `voice.${audioFormat.extension}`);
  if (target.model) {
    form.append('model', target.model);
  }
  if (language) {
    form.append('language', language);
  }
  form.append('prompt', TRANSCRIPTION_PROMPT);
  form.append('response_format', 'verbose_json');

  const headers = {};
  if (target.apiKey) {
    headers.Authorization = `Bearer ${target.apiKey}`;
  }

  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), timeoutMs);
  try {
    const response = await fetchImpl(target.endpoint, {
      method: 'POST',
      headers,
      body: form,
      redirect: 'error',
      signal: controller.signal
    });
    const rawBody = (await response.text()).slice(0, 1024 * 1024);
    let parsed = null;
    try {
      parsed = JSON.parse(rawBody);
    } catch {
      parsed = null;
    }

    if (!response.ok) {
      const code = response.status === 429 ? 'QUOTA' : `HTTP_${response.status}`;
      const detail = parsed?.error?.message || rawBody.slice(0, 240) || `HTTP ${response.status}`;
      return { ok: false, code, error: detail };
    }

    const text = String(parsed?.text ?? rawBody ?? '').trim().slice(0, 32000);
    if (!text) {
      return { ok: false, code: 'EMPTY_TRANSCRIPT', error: 'Transcription succeeded but returned empty text.' };
    }
    return {
      ok: true,
      text,
      language: parsed?.language ? String(parsed.language) : (language || null)
    };
  } catch (err) {
    if (err?.name === 'AbortError') {
      return { ok: false, code: 'TIMEOUT', error: `STT request timed out after ${timeoutMs}ms` };
    }
    return { ok: false, code: 'NETWORK_ERROR', error: err?.message || 'Unknown network error' };
  } finally {
    clearTimeout(timer);
  }
}

async function runGeminiAdapter({ buffer, audioFormat, language, target, timeoutMs, fetchImpl }) {
  const endpoint = `https://generativelanguage.googleapis.com/v1beta/models/${encodeURIComponent(target.model)}:generateContent`;
  const instruction = language
    ? `${TRANSCRIPTION_PROMPT} The spoken language is ${language}. Return only the spoken words without commentary or formatting.`
    : `${TRANSCRIPTION_PROMPT} Return only the spoken words without commentary or formatting.`;

  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), timeoutMs);
  try {
    const response = await fetchImpl(endpoint, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'x-goog-api-key': target.apiKey },
      redirect: 'error',
      body: JSON.stringify({
        contents: [{
          parts: [
            { text: instruction },
            { inlineData: { mimeType: audioFormat.mimeType, data: buffer.toString('base64') } }
          ]
        }],
        generationConfig: { temperature: 0 }
      }),
      signal: controller.signal
    });

    const data = await response.json().catch(() => null);
    if (!response.ok) {
      const code = response.status === 429 ? 'QUOTA' : `HTTP_${response.status}`;
      const detail = data?.error?.message || `HTTP ${response.status}`;
      return { ok: false, code, error: detail };
    }

    const text = (data?.candidates?.[0]?.content?.parts || [])
      .map((p) => p?.text || '')
      .join(' ')
      .trim()
      .slice(0, 32000);

    if (!text) {
      return { ok: false, code: 'EMPTY_TRANSCRIPT', error: 'Gemini returned empty transcript.' };
    }
    return { ok: true, text, language: language || null };
  } catch (err) {
    if (err?.name === 'AbortError') {
      return { ok: false, code: 'TIMEOUT', error: `Gemini STT timed out after ${timeoutMs}ms` };
    }
    return { ok: false, code: 'NETWORK_ERROR', error: err?.message || 'Unknown network error' };
  } finally {
    clearTimeout(timer);
  }
}

async function runLocalCliAdapter({ buffer, audioFormat, language, target, timeoutMs }) {
  const tempPath = join(tmpdir(), `wg-stt-${randomBytes(8).toString('hex')}.${audioFormat.extension}`);
  await writeFile(tempPath, buffer);
  try {
    const args = ['-f', tempPath, '--no-timestamps'];
    // Reject flag-injection via tenant-configured model/language values.
    if (target.model && /^[\w.\-/]+$/.test(target.model) && !target.model.startsWith('-')) {
      args.push('-m', target.model);
    }
    if (language && /^[a-zA-Z-]{2,12}$/.test(language)) {
      args.push('-l', language);
    }
    const { stdout } = await execFileAsync(target.binaryPath, args, {
      timeout: timeoutMs,
      maxBuffer: 2 * 1024 * 1024,
      windowsHide: true
    });
    const text = String(stdout || '').trim();
    if (!text) {
      return { ok: false, code: 'EMPTY_TRANSCRIPT', error: 'Local CLI STT produced empty output.' };
    }
    return { ok: true, text, language: language || null };
  } catch (err) {
    const code = err?.killed ? 'TIMEOUT' : 'CLI_ERROR';
    return { ok: false, code, error: err?.message || 'Local CLI STT execution failed' };
  } finally {
    await unlink(tempPath).catch(() => {});
  }
}

/**
 * Transcribe an inbound audio buffer using the explicitly configured provider.
 */
export async function transcribeAudio({
  buffer,
  mimetype = 'audio/ogg',
  seconds = null,
  voiceConfig,
  aiSettings,
  env = process.env,
  fetchImpl = fetch
}) {
  const startedAt = Date.now();
  const cfg = normalizeVoiceConfig(voiceConfig);

  if (!cfg.enabled) {
    return { ok: false, code: 'DISABLED', error: 'Voice transcription is disabled.', durationMs: Date.now() - startedAt };
  }
  if (!Buffer.isBuffer(buffer) || buffer.length === 0) {
    return { ok: false, code: 'EMPTY_AUDIO', error: 'Audio buffer is empty.', durationMs: Date.now() - startedAt };
  }
  if (buffer.length > cfg.maxBytes) {
    return { ok: false, code: 'FILE_TOO_LARGE', error: `Audio exceeds ${cfg.maxBytes} bytes limit.`, durationMs: Date.now() - startedAt };
  }
  if (seconds !== null && seconds !== undefined && (!Number.isFinite(Number(seconds)) || Number(seconds) < 0 || Number(seconds) > cfg.maxSeconds)) {
    return { ok: false, code: 'DURATION_TOO_LONG', error: `Audio exceeds ${cfg.maxSeconds}s limit.`, durationMs: Date.now() - startedAt };
  }

  const target = resolveProviderTarget(cfg, aiSettings, env);
  if (!target.ok) {
    return { ...target, provider: cfg.provider, durationMs: Date.now() - startedAt };
  }

  const audioFormat = resolveAudioFormat(mimetype);
  let result;
  if (target.adapter === 'multipart') {
    result = await runMultipartAdapter({ buffer, audioFormat, language: cfg.language, target, timeoutMs: cfg.timeoutMs, fetchImpl });
  } else if (target.adapter === 'gemini') {
    result = await runGeminiAdapter({ buffer, audioFormat, language: cfg.language, target, timeoutMs: cfg.timeoutMs, fetchImpl });
  } else {
    result = await runLocalCliAdapter({ buffer, audioFormat, language: cfg.language, target, timeoutMs: cfg.timeoutMs });
  }

  return {
    ...result,
    provider: target.provider,
    model: target.model,
    durationMs: Date.now() - startedAt
  };
}
