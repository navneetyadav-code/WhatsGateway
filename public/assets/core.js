/**
 * WhatsGateway Shared Frontend Core Utilities
 * ------------------------------------------
 * Single source of truth for HTML escaping, Toast notifications,
 * clipboard helpers, CSRF-aware fetch, and WebAudio alerts.
 */
(function (window, document) {
  'use strict';

  function csrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.content || '';
  }

  function baseUrl(path = '') {
    const base = (document.querySelector('meta[name="app-base-url"]')?.content || '').replace(/\/+$/, '');
    const clean = String(path ?? '').replace(/^\/+/, '');
    if (!clean) return base || '/';
    return base ? `${base}/${clean}` : `/${clean}`;
  }

  async function parseJson(res) {
    const contentType = (res.headers?.get?.('content-type') || '').toLowerCase();
    if (contentType.includes('application/json')) {
      try {
        return await res.json();
      } catch (_) {
        return { ok: false, error: `Invalid JSON response (${res.status}).` };
      }
    }
    const text = await res.text().catch(() => '');
    try {
      return JSON.parse(text);
    } catch (_) {
      return {
        ok: false,
        error: res.status === 401
          ? 'Session expired. Please log in again.'
          : `Unexpected server response (${res.status || 'network'}).`,
      };
    }
  }

  function escapeHtml(str) {
    return String(str ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  }

  function showToast(message, type = 'info') {
    const existing = document.getElementById('toastContainer');
    if (existing) {
      const el = document.createElement('div');
      const colors = {
        success: 'bg-emerald-600 text-white',
        error: 'bg-rose-600 text-white',
        warning: 'bg-amber-600 text-white',
        info: 'bg-slate-800 text-white',
      };
      el.className = `px-4 py-2.5 rounded-lg text-xs font-semibold shadow-lg transition-all transform ${colors[type] || colors.info}`;
      el.textContent = String(message ?? '');
      existing.appendChild(el);
      setTimeout(() => {
        el.classList.add('opacity-0');
        setTimeout(() => el.remove(), 300);
      }, 3000);
      return;
    }

    const toast = document.createElement('div');
    const isError = type === 'error';
    const iconColor = isError ? 'text-rose-500 bg-rose-100' : 'text-emerald-500 bg-emerald-100';
    const svgIcon = isError
      ? '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>'
      : '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>';

    toast.className = 'fixed top-4 right-4 z-50 flex items-center w-full max-w-sm p-3.5 mb-3 text-slate-800 bg-white rounded-xl shadow-elevated border border-slate-200/90 transition-all duration-200 transform translate-y-[-8px] opacity-0';
    toast.innerHTML = `<div class="inline-flex items-center justify-center flex-shrink-0 w-8 h-8 rounded-lg ${iconColor}">${svgIcon}</div><div class="ml-3 text-[13px] font-medium text-slate-800">${escapeHtml(message)}</div>`;

    document.body.appendChild(toast);
    setTimeout(() => toast.classList.remove('translate-y-[-8px]', 'opacity-0'), 10);
    setTimeout(() => {
      toast.classList.add('translate-y-[-8px]', 'opacity-0');
      setTimeout(() => toast.remove(), 300);
    }, 4000);
  }

  async function copyText(text, triggerBtn = null, toastMessage = 'Copied to clipboard!') {
    try {
      await navigator.clipboard.writeText(String(text ?? ''));
      if (triggerBtn) {
        const origHtml = triggerBtn.innerHTML;
        triggerBtn.dataset.origHtml = origHtml;
        triggerBtn.innerHTML = '<svg class="w-3.5 h-3.5 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>';
        setTimeout(() => {
          triggerBtn.innerHTML = origHtml;
        }, 1400);
      }
      if (toastMessage) {
        showToast(toastMessage, 'success');
      }
      return true;
    } catch (_) {
      return false;
    }
  }

  async function apiFetch(url, options = {}) {
    const headers = Object.assign(
      {
        'Content-Type': 'application/json',
        'X-CSRF-Token': csrfToken(),
        'X-Requested-With': 'XMLHttpRequest',
      },
      options.headers || {}
    );
    const res = await fetch(url, Object.assign({}, options, { headers }));
    const data = await parseJson(res);
    return { res, data };
  }

  let sharedAudioCtx = null;

  function initAudioContext() {
    if (!sharedAudioCtx) {
      const AudioContextClass = window.AudioContext || window.webkitAudioContext;
      if (AudioContextClass) {
        sharedAudioCtx = new AudioContextClass();
      }
    }
    if (sharedAudioCtx && sharedAudioCtx.state === 'suspended') {
      sharedAudioCtx.resume().catch(() => {});
    }
    return sharedAudioCtx;
  }

  function playTone({ type = 'square', startHz = 880, endHz = 1320, jumpAt = 0.16, peakGain = 0.35, rampAt = 0.05, fadeAt = 0.38, stopAt = 0.40 } = {}) {
    try {
      const ctx = initAudioContext();
      if (!ctx || ctx.state !== 'running') return false;
      const now = ctx.currentTime;
      const osc = ctx.createOscillator();
      const gain = ctx.createGain();
      osc.type = type;
      osc.frequency.setValueAtTime(startHz, now);
      osc.frequency.setValueAtTime(endHz, now + jumpAt);
      gain.gain.setValueAtTime(0.001, now);
      gain.gain.exponentialRampToValueAtTime(peakGain, now + rampAt);
      gain.gain.exponentialRampToValueAtTime(0.001, now + fadeAt);
      osc.connect(gain);
      gain.connect(ctx.destination);
      osc.start(now);
      osc.stop(now + stopAt);
      return true;
    } catch (e) {
      console.warn('[WGCore Audio Error]:', e);
      return false;
    }
  }

  function playBuzzerTone(isMuted = false) {
    if (isMuted) return false;
    return playTone({ type: 'square', startHz: 880, endHz: 1320, jumpAt: 0.16, peakGain: 0.35, rampAt: 0.05, fadeAt: 0.38, stopAt: 0.40 });
  }

  function playMessageChime(isMuted = false) {
    if (isMuted) return false;
    return playTone({ type: 'sine', startHz: 523.25, endHz: 783.99, jumpAt: 0.10, peakGain: 0.20, rampAt: 0.04, fadeAt: 0.45, stopAt: 0.48 });
  }

  window.WGCore = {
    csrfToken,
    baseUrl,
    parseJson,
    escapeHtml,
    showToast,
    copyText,
    apiFetch,
    AudioAlerts: {
      initAudioContext,
      playBuzzerTone,
      playMessageChime,
    },
  };

  if (typeof window.showToast !== 'function') {
    window.showToast = showToast;
  }
})(window, document);
