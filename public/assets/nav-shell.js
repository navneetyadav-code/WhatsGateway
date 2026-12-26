/**
 * WhatsGateway Persistent Navigation Shell
 * ----------------------------------------
 * Intercepts same-origin sidebar/navbar link clicks between allowlisted safe
 * dashboard pages, fetches only the #workspaceContent fragment, updates
 * history/title/active nav, tears down page pollers safely, re-inits Lucide
 * icons and WGDashboard hooks, and falls back to full navigation on failure.
 */
(function (window, document) {
  'use strict';

  // Incremental allowlist of verified safe dashboard pages (must match
  // $fragmentAllowlist in public/index.php).
  const ALLOWLIST = new Set([
    'dashboard',
    'device',
    'audit',
    'webhooks',
    'bot-activity',
    'personal-assistant',
    'chatbot',
    'ai-agent',
    'api-keys',
    'queue',
    'groups',
    'settings',
    'crm',
    'crm-team',
    'crm-deals',
    'crm-tasks',
    'crm-campaigns',
    'crm-reports',
    'contacts',
    'message',
    'connectors',
    'tools',
    'ai-credentials',
    'app-store',
    'memory',
  ]);

  // Explicit hard exclusions: never intercepted even if somehow allowlisted.
  const EXCLUDED_PAGES = new Set([
    'logout',
    'docs',
    'documentation',
    'api-docs',
    'google-auth',
    'google-connect',
    'google-callback',
    'google-disconnect',
    'google-contacts',
    'contacts-export-vcf',
    'custom-tools-export',
    'settings-workspace-mode',
    'onboarding',
    'login',
    'register',
    'forgot-password',
    'privacy',
    'privacy-policy',
    'terms',
    'terms-of-service',
    'tos',
    'home',
  ]);

  const EXCLUDED_PATH_FRAGMENTS = [
    '/api/',
    '/media.php',
    '/session.php',
    'google-auth',
    'google-connect',
    'google-callback',
    'google-disconnect',
    'export',
    'download',
    'logout',
    'workspace-mode',
  ];

  // Alias groups so sidebar/navbar highlighting matches PHP $item['pages'].
  const PAGE_ALIASES = {
    'chatbot': ['chatbot', 'ai-agent', 'personal-assistant'],
    'ai-agent': ['chatbot', 'ai-agent', 'personal-assistant'],
    'personal-assistant': ['chatbot', 'ai-agent', 'personal-assistant'],
    'ai-keys': ['ai-credentials', 'ai-keys'],
    'ai-credentials': ['ai-credentials', 'ai-keys'],
    'presets': ['app-store', 'presets'],
    'app-store': ['app-store', 'presets'],
    'training': ['memory', 'training'],
    'memory': ['memory', 'training'],
    'security': ['settings', 'security'],
    'settings': ['settings', 'security'],
  };

  // Cleanup registry for pollers, timers, AbortControllers, and listeners.
  let cleanupCallbacks = [];
  let trackedIntervals = new Set();
  let trackedTimeouts = new Set();
  let trackedControllers = new Set();
  let loadedExternalScripts = new Set();
  let loadedExternalStyles = new Set();
  let activeNavController = null;
  let navSeq = 0;

  function registerCleanup(fn) {
    if (typeof fn === 'function' && !cleanupCallbacks.includes(fn)) {
      cleanupCallbacks.push(fn);
    }
    return fn;
  }

  function registerInterval(id) {
    if (id != null) trackedIntervals.add(id);
    return id;
  }

  function registerTimeout(id) {
    if (id != null) trackedTimeouts.add(id);
    return id;
  }

  function clearTrackedInterval(id) {
    if (id != null) {
      trackedIntervals.delete(id);
      clearInterval(id);
    }
  }

  function clearTrackedTimeout(id) {
    if (id != null) {
      trackedTimeouts.delete(id);
      clearTimeout(id);
    }
  }

  function registerAbortController(controller) {
    if (controller && typeof controller.abort === 'function') {
      trackedControllers.add(controller);
    }
    return controller;
  }

  function teardown() {
    const callbacks = cleanupCallbacks;
    cleanupCallbacks = [];
    for (let i = 0; i < callbacks.length; i += 1) {
      try {
        callbacks[i]();
      } catch (err) {
        if (window.console && typeof window.console.warn === 'function') {
          window.console.warn('[WGNavShell] cleanup error:', err);
        }
      }
    }

    trackedIntervals.forEach((id) => {
      try { clearInterval(id); } catch (_) {}
    });
    trackedIntervals.clear();

    trackedTimeouts.forEach((id) => {
      try { clearTimeout(id); } catch (_) {}
    });
    trackedTimeouts.clear();

    trackedControllers.forEach((ctrl) => {
      try { ctrl.abort(); } catch (_) {}
    });
    trackedControllers.clear();
  }

  function getBasePath() {
    try {
      const base = window.AppConfig?.baseUrl || '';
      if (!base) return '';
      const parsed = new URL(base, window.location.origin);
      return parsed.pathname.replace(/\/+$/, '');
    } catch (_) {
      return '';
    }
  }

  function resolvePageFromUrl(rawUrl) {
    if (!rawUrl) return null;
    let parsed;
    try {
      parsed = new URL(rawUrl, window.location.href);
    } catch (_) {
      return null;
    }
    if (parsed.origin !== window.location.origin) return null;
    if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') return null;

    const lowerHref = (parsed.pathname + parsed.search).toLowerCase();
    for (let i = 0; i < EXCLUDED_PATH_FRAGMENTS.length; i += 1) {
      if (lowerHref.includes(EXCLUDED_PATH_FRAGMENTS[i])) {
        return null;
      }
    }

    const basePath = getBasePath();
    let relPath = parsed.pathname;
    if (basePath && relPath.startsWith(basePath)) {
      relPath = relPath.slice(basePath.length);
    }
    relPath = relPath.replace(/^\/+|\/+$/g, '');

    let page = '';
    if (relPath === '' || relPath === 'index.php') {
      page = parsed.searchParams.get('page') || '';
    } else if (relPath.startsWith('index.php/')) {
      page = relPath.slice('index.php/'.length).split('/')[0] || '';
    } else {
      page = relPath.split('/')[0] || '';
    }

    page = String(page || '').trim();
    if (!page || EXCLUDED_PAGES.has(page)) return null;
    return page;
  }

  function canonicalizeUrl(rawUrl) {
    try {
      const parsed = new URL(rawUrl, window.location.href);
      const basePath = getBasePath();
      let relPath = parsed.pathname;
      if (basePath && relPath.startsWith(basePath)) {
        relPath = relPath.slice(basePath.length);
      }
      relPath = relPath.replace(/^\/+/, '');
      if ((relPath === 'index.php' || relPath === '') && parsed.searchParams.has('page')) {
        const page = parsed.searchParams.get('page');
        parsed.searchParams.delete('page');
        const qs = parsed.searchParams.toString();
        const cleanPath = (basePath || '') + '/' + encodeURIComponent(page);
        return parsed.origin + cleanPath + (qs ? '?' + qs : '') + parsed.hash;
      }
      return parsed.href;
    } catch (_) {
      return rawUrl;
    }
  }

  function getCurrentPage() {
    const bodyPage = document.body?.dataset?.currentPage || '';
    if (bodyPage) return bodyPage;
    return resolvePageFromUrl(window.location.href) || '';
  }

  function shouldInterceptLink(anchor, event) {
    if (!anchor || !anchor.href) return false;
    if (event) {
      if (event.defaultPrevented) return false;
      if (event.button !== 0) return false;
      if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return false;
    }
    if (anchor.hasAttribute('download')) return false;
    if (anchor.hasAttribute('data-no-spa') || anchor.hasAttribute('data-full-reload')) return false;
    if (anchor.closest('form[action*="logout"]')) return false;
    const target = (anchor.getAttribute('target') || '').trim().toLowerCase();
    if (target && target !== '_self') return false;

    const rawHref = anchor.getAttribute('href') || '';
    if (!rawHref || rawHref.startsWith('#') || /^(mailto:|tel:|javascript:)/i.test(rawHref)) {
      return false;
    }

    const currentPage = getCurrentPage();
    if (!ALLOWLIST.has(currentPage)) return false;

    const targetPage = resolvePageFromUrl(anchor.href);
    if (!targetPage || !ALLOWLIST.has(targetPage)) return false;

    return true;
  }

  function syncActiveNav(page, title, navTitle) {
    if (document.body) {
      document.body.dataset.currentPage = page;
    }
    if (title) {
      document.title = title;
    }
    if (navTitle) {
      const navTitleEl = document.querySelector('[data-navbar-title]');
      if (navTitleEl) {
        navTitleEl.textContent = navTitle;
      }
    }

    const matchingPages = new Set(PAGE_ALIASES[page] || [page]);
    const sidebar = document.getElementById('sidebar');
    if (!sidebar) return;

    sidebar.querySelectorAll('.sidebar-link[href], .sidebar-sublink[href], .sidebar-flyout-link[href]').forEach((link) => {
      const linkPage = resolvePageFromUrl(link.href);
      const isMatch = Boolean(linkPage && matchingPages.has(linkPage));
      link.classList.toggle('is-active', isMatch);
      if (isMatch) {
        link.setAttribute('aria-current', 'page');
      } else {
        link.removeAttribute('aria-current');
      }
    });

    // Update parent group highlight only; never force-open collapsed groups.
    sidebar.querySelectorAll('.sidebar-group').forEach((group) => {
      const btn = group.querySelector('.sidebar-group-btn');
      if (!btn) return;
      const hasActiveChild = Boolean(group.querySelector('.sidebar-sublink.is-active, .sidebar-flyout-link.is-active'));
      btn.classList.toggle('group-active', hasActiveChild);
    });
  }

  function closeMobileDrawer() {
    if (window.innerWidth >= 768) return;
    const sidebar = document.getElementById('sidebar');
    const overlay = document.getElementById('sidebarOverlay');
    if (sidebar && !sidebar.classList.contains('-translate-x-full')) {
      sidebar.classList.add('-translate-x-full');
    }
    if (overlay && !overlay.classList.contains('hidden')) {
      overlay.classList.add('hidden');
    }
  }

  function escapeFlashText(str) {
    if (window.WGCore && typeof window.WGCore.escapeHtml === 'function') {
      return window.WGCore.escapeHtml(str);
    }
    return String(str ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  }

  function renderFlashesHtml(flashes) {
    if (!Array.isArray(flashes) || flashes.length === 0) return '';
    return flashes.map((flash) => {
      const type = flash?.type || 'error';
      const styles = {
        success: ['bg-emerald-50/80 border-emerald-200/80 text-emerald-800', 'bg-emerald-500', 'status'],
        info: ['bg-sky-50/80 border-sky-200/80 text-sky-800', 'bg-sky-500', 'status'],
        warning: ['bg-amber-50/80 border-amber-200/80 text-amber-800', 'bg-amber-500', 'alert'],
      };
      const st = styles[type] || ['bg-red-50/80 border-red-200/80 text-red-800', 'bg-red-500', 'alert'];
      return `<div role="${st[2]}" class="p-3.5 mb-4 text-body-sm font-medium rounded-lg border flex items-center justify-between ${st[0]}"><div class="flex items-center gap-2"><span class="w-1.5 h-1.5 rounded-full ${st[1]}"></span>${escapeFlashText(flash?.message || '')}</div></div>`;
    }).join('');
  }

  function loadScriptOnce(src) {
    if (!src) return Promise.resolve();
    const absSrc = new URL(src, window.location.href).href;
    if (loadedExternalScripts.has(absSrc)) return Promise.resolve();
    const existing = Array.from(document.querySelectorAll('script[src]')).some((s) => s.src === absSrc);
    if (existing) {
      loadedExternalScripts.add(absSrc);
      return Promise.resolve();
    }
    return new Promise((resolve, reject) => {
      const el = document.createElement('script');
      el.src = absSrc;
      el.async = false;
      el.onload = () => {
        loadedExternalScripts.add(absSrc);
        resolve();
      };
      el.onerror = () => reject(new Error('Failed to load script: ' + absSrc));
      document.head.appendChild(el);
    });
  }

  function loadStylesheetOnce(href) {
    if (!href || !document.head) return Promise.resolve();
    const absHref = new URL(href, window.location.href).href;
    if (loadedExternalStyles.has(absHref)) return Promise.resolve();
    const existing = Array.from(document.querySelectorAll('link[rel="stylesheet"][href]')).some((l) => l.href === absHref);
    if (existing) {
      loadedExternalStyles.add(absHref);
      return Promise.resolve();
    }
    return new Promise((resolve) => {
      const el = document.createElement('link');
      el.rel = 'stylesheet';
      el.href = absHref;
      el.onload = () => {
        loadedExternalStyles.add(absHref);
        resolve();
      };
      // Stylesheet load failure should not block navigation; content remains usable.
      el.onerror = () => resolve();
      document.head.appendChild(el);
    });
  }

  async function ensurePageAssets(page) {
    if (page === 'dashboard' && typeof window.Chart === 'undefined') {
      const chartUrl = window.AppConfig?.chartJsUrl;
      if (chartUrl) {
        await loadScriptOnce(chartUrl);
      }
    }
    if (page === 'contacts' || page === 'message') {
      const cssUrl = window.AppConfig?.intlTelCssUrl;
      const jsUrl = window.AppConfig?.intlTelJsUrl;
      if (cssUrl) {
        await loadStylesheetOnce(cssUrl);
      }
      if (jsUrl && typeof window.intlTelInput !== 'function') {
        await loadScriptOnce(jsUrl);
      }
    }
  }

  async function executeFragmentScripts(container) {
    const scripts = Array.from(container.querySelectorAll('script'));
    for (let i = 0; i < scripts.length; i += 1) {
      const oldScript = scripts[i];
      const type = (oldScript.getAttribute('type') || '').trim().toLowerCase();
      if (type && type !== 'text/javascript' && type !== 'application/javascript' && type !== 'module') {
        // Leave non-executable data blocks (e.g. application/json) in place.
        continue;
      }
      if (oldScript.src) {
        await loadScriptOnce(oldScript.src);
        oldScript.remove();
        continue;
      }
      const newScript = document.createElement('script');
      Array.from(oldScript.attributes).forEach((attr) => {
        newScript.setAttribute(attr.name, attr.value);
      });
      newScript.textContent = oldScript.textContent;
      oldScript.parentNode.replaceChild(newScript, oldScript);
    }
  }

  function fallbackNavigate(url, replace) {
    if (replace) {
      window.location.replace(url);
    } else {
      window.location.assign(url);
    }
  }

  async function navigate(rawUrl, options = {}) {
    const { push = true, replace = false } = options;
    const targetUrl = canonicalizeUrl(rawUrl);
    const targetPage = resolvePageFromUrl(targetUrl);

    if (!targetPage || !ALLOWLIST.has(targetPage)) {
      fallbackNavigate(rawUrl, replace);
      return false;
    }

    const workspace = document.getElementById('workspaceContent');
    if (!workspace) {
      fallbackNavigate(targetUrl, replace);
      return false;
    }

    if (activeNavController) {
      try { activeNavController.abort(); } catch (_) {}
      activeNavController = null;
    }

    const controller = new AbortController();
    activeNavController = controller;
    const seq = ++navSeq;

    workspace.setAttribute('aria-busy', 'true');
    workspace.classList.add('opacity-80', 'transition-opacity', 'duration-100');

    try {
      const res = await fetch(targetUrl, {
        method: 'GET',
        credentials: 'same-origin',
        signal: controller.signal,
        headers: {
          'X-WG-Fragment': '1',
          'Accept': 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
        },
      });

      if (seq !== navSeq) return false;

      const contentType = String(res.headers.get('content-type') || '').toLowerCase();
      if (!res.ok || !contentType.includes('application/json')) {
        fallbackNavigate(targetUrl, replace);
        return false;
      }

      const data = await res.json();
      if (seq !== navSeq) return false;

      if (!data || data.ok !== true || typeof data.html !== 'string') {
        fallbackNavigate(data?.redirect || targetUrl, replace);
        return false;
      }

      // Ensure optional heavy assets (e.g. Chart.js on Overview) are ready
      // before tearing down the current view.
      await ensurePageAssets(data.page || targetPage);
      if (seq !== navSeq) return false;

      // Save sidebar scroll position before swapping.
      const sidebarNav = document.getElementById('sidebarNav');
      if (sidebarNav) {
        try { window.sessionStorage.setItem('sidebar_scroll_top', String(sidebarNav.scrollTop)); } catch (_) {}
      }

      // Safely tear down active pollers, timers, listeners, and charts.
      teardown();

      // Apply workspace container classes and inject fragment HTML.
      if (typeof data.workspace_class === 'string' && data.workspace_class) {
        workspace.className = data.workspace_class;
      }
      const innerClass = (typeof data.inner_class === 'string' && data.inner_class)
        ? data.inner_class
        : 'max-w-6xl mx-auto space-y-6';
      workspace.innerHTML = `<div class="${escapeFlashText(innerClass)}">${renderFlashesHtml(data.flashes)}${data.html}</div>`;
      if (push) {
        workspace.scrollTop = 0;
      }

      // Commit history state before running page scripts so scripts reading
      // window.location see the new URL and query parameters.
      const finalUrl = canonicalizeUrl(res.url || targetUrl);
      if (window.history) {
        if (replace && typeof window.history.replaceState === 'function') {
          window.history.replaceState({ wgNav: true, page: data.page || targetPage }, '', finalUrl);
        } else if (push && typeof window.history.pushState === 'function') {
          window.history.pushState({ wgNav: true, page: data.page || targetPage }, '', finalUrl);
        }
      }

      syncActiveNav(data.page || targetPage, data.title || '', data.nav_title || '');
      closeMobileDrawer();

      // Execute fragment scripts & re-initialize shared dashboard modules.
      await executeFragmentScripts(workspace);
      if (window.WGDashboard && typeof window.WGDashboard.init === 'function') {
        window.WGDashboard.init(workspace);
      }
      if (typeof window.refreshLucideIcons === 'function') {
        window.refreshLucideIcons(workspace);
      }

      return true;
    } catch (err) {
      if (err && err.name === 'AbortError') {
        return false;
      }
      fallbackNavigate(targetUrl, replace);
      return false;
    } finally {
      if (seq === navSeq) {
        activeNavController = null;
        workspace.removeAttribute('aria-busy');
        workspace.classList.remove('opacity-80', 'transition-opacity', 'duration-100');
      }
    }
  }

  function initShell() {
    if (window.__wgNavShellInitialized) return;
    window.__wgNavShellInitialized = true;

    const initialPage = getCurrentPage();
    if (initialPage && document.body && !document.body.dataset.currentPage) {
      document.body.dataset.currentPage = initialPage;
    }
    if (initialPage && ALLOWLIST.has(initialPage) && window.history && typeof window.history.replaceState === 'function') {
      try {
        window.history.replaceState(
          Object.assign({}, window.history.state || {}, { wgNav: true, page: initialPage }),
          '',
          window.location.href
        );
      } catch (_) {}
    }

    // Intercept sidebar and navbar page link clicks only.
    document.addEventListener('click', (event) => {
      const anchor = event.target?.closest?.('a[href]');
      if (!anchor) return;
      if (!anchor.closest('#sidebar') && !anchor.closest('header')) return;
      if (!shouldInterceptLink(anchor, event)) return;

      event.preventDefault();
      const targetUrl = canonicalizeUrl(anchor.href);
      if (targetUrl === window.location.href) {
        closeMobileDrawer();
        return;
      }
      navigate(targetUrl, { push: true });
    });

    // Capture-phase popstate handler: if the page KEY changed, swap via
    // fragment (or fall back to full reload for non-allowlisted pages).
    // If only query params changed on the same page, let the page's own
    // popstate handler update its list/filters without tearing it down.
    window.addEventListener('popstate', (event) => {
      const targetPage = resolvePageFromUrl(window.location.href);
      const currentPage = getCurrentPage();
      if (!targetPage || targetPage === currentPage) {
        return;
      }
      event.stopImmediatePropagation();
      if (ALLOWLIST.has(targetPage) && ALLOWLIST.has(currentPage)) {
        navigate(window.location.href, { push: false });
      } else {
        fallbackNavigate(window.location.href, true);
      }
    }, true);
  }

  window.WGNavShell = {
    ALLOWLIST,
    EXCLUDED_PAGES,
    registerCleanup,
    registerInterval,
    registerTimeout,
    clearTrackedInterval,
    clearTrackedTimeout,
    registerAbortController,
    teardown,
    resolvePageFromUrl,
    canonicalizeUrl,
    shouldInterceptLink,
    syncActiveNav,
    navigate,
    init: initShell,
  };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initShell);
  } else {
    initShell();
  }
})(window, document);
