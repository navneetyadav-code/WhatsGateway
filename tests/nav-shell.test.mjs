import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const read = (p) => readFileSync(new URL('../' + p, import.meta.url), 'utf8');

function createMockShell({
  href = 'https://app.example.com/audit',
  currentPage = 'audit',
  baseUrl = 'https://app.example.com/',
  fetchImpl = async () => ({
    ok: true,
    url: 'https://app.example.com/webhooks',
    headers: { get: (k) => (k.toLowerCase() === 'content-type' ? 'application/json' : null) },
    json: async () => ({
      ok: true,
      page: 'webhooks',
      title: 'Webhooks | WhatsGateway',
      nav_title: 'Webhooks',
      workspace_class: 'flex-1 bg-[#FBFBFC]',
      inner_class: 'max-w-6xl mx-auto space-y-6',
      flashes: [],
      html: '<div id="webhooksFrag">Webhooks</div>',
    }),
  }),
} = {}) {
  const calls = {
    pushState: [],
    replaceState: [],
    assign: [],
    replace: [],
    lucide: 0,
    dashInit: 0,
    clearedIntervals: [],
    clearedTimeouts: [],
    aborted: 0,
  };

  const navTitleEl = { textContent: 'Audit Logs' };
  const workspace = {
    className: '',
    innerHTML: '',
    scrollTop: 42,
    attrs: {},
    classList: {
      add() {},
      remove() {},
    },
    setAttribute(k, v) { this.attrs[k] = v; },
    removeAttribute(k) { delete this.attrs[k]; },
    querySelectorAll: () => [],
  };

  const sidebarLinks = ['audit', 'webhooks', 'device'].map((p) => ({
    href: `https://app.example.com/index.php?page=${p}`,
    classList: {
      active: p === currentPage,
      toggle(cls, val) { if (cls === 'is-active') this.active = val; },
    },
    attrs: {},
    setAttribute(k, v) { this.attrs[k] = v; },
    removeAttribute(k) { delete this.attrs[k]; },
  }));

  const sidebar = {
    querySelectorAll(sel) {
      if (sel.includes('.sidebar-link')) return sidebarLinks;
      return [];
    },
  };

  const document = {
    readyState: 'complete',
    title: 'API Requests | WhatsGateway',
    body: { dataset: { currentPage } },
    addEventListener() {},
    getElementById(id) {
      if (id === 'workspaceContent') return workspace;
      if (id === 'sidebar') return sidebar;
      return null;
    },
    querySelector(sel) {
      if (sel === '[data-navbar-title]') return navTitleEl;
      return null;
    },
    querySelectorAll() { return []; },
    createElement() { return { setAttribute() {}, attributes: [], parentNode: { replaceChild() {} } }; },
  };

  const window = {
    innerWidth: 1280,
    location: {
      href,
      origin: 'https://app.example.com',
      assign: (u) => calls.assign.push(u),
      replace: (u) => calls.replace.push(u),
    },
    history: {
      state: null,
      pushState: (s, t, u) => calls.pushState.push({ s, t, u }),
      replaceState: (s, t, u) => calls.replaceState.push({ s, t, u }),
    },
    AppConfig: { baseUrl, chartJsUrl: 'https://app.example.com/assets/chart.min.js?v=1' },
    WGDashboard: { init: () => { calls.dashInit += 1; } },
    refreshLucideIcons: () => { calls.lucide += 1; },
    addEventListener() {},
    sessionStorage: { setItem() {}, getItem() { return null; } },
    console,
  };

  vm.runInNewContext(read('public/assets/nav-shell.js'), {
    window,
    document,
    URL,
    AbortController: class {
      constructor() { this.signal = {}; }
      abort() { calls.aborted += 1; }
    },
    fetch: fetchImpl,
    clearInterval: (id) => calls.clearedIntervals.push(id),
    clearTimeout: (id) => calls.clearedTimeouts.push(id),
    console,
  });

  return { shell: window.WGNavShell, window, document, workspace, navTitleEl, sidebarLinks, calls };
}

test('nav-shell allowlist matches public/index.php $fragmentAllowlist', () => {
  const { shell } = createMockShell();
  const php = read('public/index.php');
  const m = php.match(/function index_fragment_allowlist\(\): array\s*\{\s*[\s\S]*?return \[([\s\S]*?)\];/);
  assert.ok(m, 'index_fragment_allowlist() exists in public/index.php');
  const phpList = Array.from(m[1].matchAll(/'([^']+)'/g)).map((x) => x[1]).sort();
  const jsList = Array.from(shell.ALLOWLIST).sort();
  assert.deepEqual(jsList, phpList);
});

test('nav-shell excludes logout, downloads, OAuth, docs, workspace-mode, and cross-origin links', () => {
  const { shell } = createMockShell({ currentPage: 'audit' });
  const makeAnchor = (href, attrs = {}) => ({
    href,
    getAttribute: (k) => (k === 'href' ? href : (attrs[k] ?? null)),
    hasAttribute: (k) => Object.prototype.hasOwnProperty.call(attrs, k),
    closest: (sel) => (attrs.inLogoutForm && sel.includes('logout') ? {} : null),
  });

  const excluded = [
    makeAnchor('https://app.example.com/index.php?page=logout'),
    makeAnchor('https://app.example.com/index.php?page=audit', { inLogoutForm: true }),
    makeAnchor('https://app.example.com/index.php?page=docs'),
    makeAnchor('https://app.example.com/docs'),
    makeAnchor('https://app.example.com/google-auth?action=link'),
    makeAnchor('https://app.example.com/api/connectors/google-connect.php'),
    makeAnchor('https://app.example.com/index.php?page=google-callback'),
    makeAnchor('https://app.example.com/index.php?page=google-disconnect'),
    makeAnchor('https://app.example.com/index.php?page=google-contacts'),
    makeAnchor('https://app.example.com/index.php?page=contacts-export-vcf'),
    makeAnchor('https://app.example.com/index.php?page=custom-tools-export'),
    makeAnchor('https://app.example.com/index.php?page=audit', { download: '' }),
    makeAnchor('https://app.example.com/index.php?page=settings-workspace-mode'),
    makeAnchor('https://app.example.com/index.php?page=onboarding'),
    makeAnchor('https://app.example.com/index.php?page=login'),
    makeAnchor('https://app.example.com/index.php?page=register'),
    makeAnchor('https://evil.example.com/audit'),
    makeAnchor('https://app.example.com/index.php?page=webhooks', { target: '_blank' }),
    makeAnchor('https://app.example.com/index.php?page=webhooks', { 'data-no-spa': '1' }),
  ];

  for (const a of excluded) {
    assert.equal(shell.shouldInterceptLink(a, { button: 0 }), false, `must exclude ${a.href}`);
  }

  const newlyEnabled = [
    'settings',
    'crm',
    'contacts',
    'message',
    'connectors',
    'tools',
    'ai-credentials',
    'app-store',
    'memory',
  ];
  for (const page of newlyEnabled) {
    assert.equal(
      shell.shouldInterceptLink(makeAnchor(`https://app.example.com/index.php?page=${page}`), { button: 0 }),
      true,
      `${page} link should be intercepted`
    );
  }

  assert.equal(
    shell.shouldInterceptLink(makeAnchor('https://app.example.com/index.php?page=webhooks'), { button: 0 }),
    true,
    'allowlisted link should be intercepted'
  );
  assert.equal(
    shell.shouldInterceptLink(makeAnchor('https://app.example.com/index.php?page=webhooks'), { button: 0, metaKey: true }),
    false,
    'modified click must not be intercepted'
  );
});

test('nav-shell swaps fragment, updates history/title/nav, re-inits lucide/dashboard, and tears down pollers', async () => {
  const { shell, document, workspace, navTitleEl, sidebarLinks, calls } = createMockShell();
  let cleaned = 0;
  let ctrlAborted = 0;
  shell.registerCleanup(() => { cleaned += 1; });
  shell.registerInterval(101);
  shell.registerTimeout(202);
  shell.registerAbortController({ abort: () => { ctrlAborted += 1; } });

  const ok = await shell.navigate('https://app.example.com/index.php?page=webhooks', { push: true });
  assert.equal(ok, true);
  assert.equal(cleaned, 1);
  assert.deepEqual(calls.clearedIntervals, [101]);
  assert.deepEqual(calls.clearedTimeouts, [202]);
  assert.equal(ctrlAborted, 1);
  assert.match(workspace.innerHTML, /webhooksFrag/);
  assert.equal(workspace.scrollTop, 0);
  assert.equal(document.title, 'Webhooks | WhatsGateway');
  assert.equal(navTitleEl.textContent, 'Webhooks');
  assert.equal(calls.pushState.length, 1);
  assert.equal(calls.pushState[0].u, 'https://app.example.com/webhooks');
  assert.equal(calls.lucide, 1);
  assert.equal(calls.dashInit, 1);
  assert.equal(sidebarLinks.find((l) => l.href.includes('webhooks')).classList.active, true);
  assert.equal(sidebarLinks.find((l) => l.href.includes('audit')).classList.active, false);
});

test('nav-shell falls back to full navigation on HTTP failure or non-JSON response', async () => {
  const htmlFallback = createMockShell({
    fetchImpl: async () => ({
      ok: true,
      url: 'https://app.example.com/login',
      headers: { get: () => 'text/html; charset=utf-8' },
    }),
  });
  const ok1 = await htmlFallback.shell.navigate('https://app.example.com/webhooks');
  assert.equal(ok1, false);
  assert.deepEqual(htmlFallback.calls.assign, ['https://app.example.com/webhooks']);

  const redirectFallback = createMockShell({
    fetchImpl: async () => ({
      ok: false,
      url: 'https://app.example.com/personal-assistant',
      headers: { get: () => 'application/json' },
      json: async () => ({ ok: false, redirect: 'https://app.example.com/index.php?page=api-keys' }),
    }),
  });
  const ok2 = await redirectFallback.shell.navigate('https://app.example.com/personal-assistant');
  assert.equal(ok2, false);
  assert.deepEqual(redirectFallback.calls.assign, ['https://app.example.com/personal-assistant']);
});

test('layout, navbar, dashboard, and dashboard.js wire persistent shell hooks safely', () => {
  const layout = read('src/pages/layout.php');
  assert.match(layout, /assets\/nav-shell\.js'\)\) \?>\?v=/);
  assert.match(layout, /data-current-page="/);
  assert.match(layout, /chartJsUrl:/);

  const navbar = read('src/pages/components/navbar.php');
  assert.match(navbar, /data-navbar-title/);

  const dashPhp = read('src/pages/dashboard.php');
  assert.match(dashPhp, /WG_FRAGMENT_REQUEST/);

  const dashJs = read('public/assets/dashboard.js');
  assert.match(dashJs, /window\.WGDashboard\s*=/);
  assert.match(dashJs, /teardownDashboardPage/);
  assert.match(dashJs, /registerCleanup\(teardownDashboardPage\)/);
  assert.match(dashJs, /input\._iti \|\| input\.dataset\.wgItiBound/);
});

test('nav-shell falls back to full nav when WGDashboard.init throws', async () => {
  const ctx = createMockShell();
  ctx.window.WGDashboard.init = () => {
    throw new Error('init boom');
  };
  const ok = await ctx.shell.navigate('https://app.example.com/webhooks');
  assert.equal(ok, false);
  assert.deepEqual(ctx.calls.assign, ['https://app.example.com/webhooks']);
});

test('nav-shell loads intl-tel-input on demand for contacts/message and falls back on asset error', async () => {
  const appended = [];
  const makeAssetCtx = ({ failScript = false } = {}) => {
    const ctx = createMockShell({
      fetchImpl: async () => ({
        ok: true,
        url: 'https://app.example.com/contacts',
        headers: { get: () => 'application/json' },
        json: async () => ({
          ok: true,
          page: 'contacts',
          title: 'Contacts | WhatsGateway',
          nav_title: 'Contacts',
          workspace_class: 'flex-1 bg-[#FBFBFC]',
          inner_class: 'max-w-6xl mx-auto space-y-6',
          flashes: [],
          html: '<div id="contactsFrag">Contacts</div>',
        }),
      }),
    });
    ctx.window.AppConfig.intlTelCssUrl = 'https://cdn.example.com/intlTelInput.css';
    ctx.window.AppConfig.intlTelJsUrl = 'https://cdn.example.com/intlTelInput.min.js';
    ctx.document.head = {
      appendChild(el) {
        appended.push({ tag: el.tagName, href: el.href || '', src: el.src || '' });
        if (el.tagName === 'SCRIPT' && failScript) {
          el.onerror?.(new Error('load fail'));
        } else {
          el.onload?.();
        }
      },
    };
    ctx.document.createElement = (tag) => ({
      tagName: tag.toUpperCase(),
      setAttribute() {},
      attributes: [],
      parentNode: { replaceChild() {} },
    });
    return ctx;
  };

  const okCtx = makeAssetCtx({ failScript: false });
  const ok = await okCtx.shell.navigate('https://app.example.com/index.php?page=contacts');
  assert.equal(ok, true);
  assert.equal(appended.some((a) => a.tag === 'LINK' && a.href.includes('intlTelInput.css')), true);
  assert.equal(appended.some((a) => a.tag === 'SCRIPT' && a.src.includes('intlTelInput.min.js')), true);

  appended.length = 0;
  const failCtx = makeAssetCtx({ failScript: true });
  const failed = await failCtx.shell.navigate('https://app.example.com/index.php?page=contacts');
  assert.equal(failed, false);
  assert.deepEqual(failCtx.calls.assign, ['https://app.example.com/contacts']);
});

test('nav-shell registerCleanup deduplicates identical callbacks', () => {
  const { shell } = createMockShell();
  let runs = 0;
  const cb = () => { runs += 1; };
  shell.registerCleanup(cb);
  shell.registerCleanup(cb);
  shell.teardown();
  assert.equal(runs, 1);
});

test('all 9 newly enabled pages wire teardown/init hooks and CRM keeps fragment gate', () => {
  const indexPhp = read('public/index.php');
  assert.match(indexPhp, /\$page === 'crm' && !CrmSettings::gateAllows/);

  const layout = read('src/pages/layout.php');
  assert.match(layout, /intlTelCssUrl:/);
  assert.match(layout, /intlTelJsUrl:/);

  assert.match(read('src/pages/dashboard/settings.php'), /registerCleanup/);
  assert.match(read('src/pages/dashboard/settings.php'), /removeEventListener\('popstate', onSettingsPopstate\)/);
  assert.match(read('src/pages/components/security-panel.php'), /window\.copyBackupCodes\s*=/);
  assert.match(read('src/pages/components/security-panel.php'), /initTotpQr/);

  const crm = read('src/pages/dashboard/crm.php');
  assert.match(crm, /teardownCrm/);
  assert.match(crm, /removeEventListener\('submit',onCrmSubmit\)/);
  assert.match(crm, /removeEventListener\('popstate',onCrmPopstate\)/);
  assert.match(crm, /registerCleanup\(teardownCrm\)/);

  const contacts = read('src/pages/dashboard/contacts.php');
  assert.match(contacts, /function initContactsPage\(\)/);
  assert.match(contacts, /removeEventListener\('popstate', onContactsPopstate\)/);
  assert.match(contacts, /activeListCtrl\.abort\(\)/);

  const message = read('src/pages/dashboard/message.php');
  assert.match(message, /registerCleanup/);
  assert.match(message, /clearTimeout\(resetTimer\)/);

  const connectors = read('src/pages/dashboard/connectors.php');
  assert.match(connectors, /removeEventListener\('message', onConnectorOAuthMessage\)/);
  assert.match(connectors, /removeEventListener\('keydown', onConnectorKeydown\)/);

  const appStore = read('src/pages/dashboard/app-store.php');
  assert.match(appStore, /<script>\s*\(function \(\)/);
  assert.match(appStore, /removeEventListener\('keydown', onAppStoreKeydown\)/);
  assert.match(appStore, /window\.openAppModal\s*=/);

  const memory = read('src/pages/dashboard/memory.php');
  assert.match(memory, /<script>\s*\(function \(\)/);
  assert.match(memory, /function initMemoryPage\(\)/);
  assert.match(memory, /removeEventListener\('keydown', onMemoryKeydown\)/);
  assert.match(memory, /window\.switchPageTab\s*=/);

  const toolsJs = read('public/assets/pages/tools.js');
  assert.match(toolsJs, /function teardownToolsPage\(\)/);
  assert.match(toolsJs, /function initToolsPage\(\)/);
  assert.match(toolsJs, /window\.ToolsPage\.init\s*=\s*initToolsPage/);
  assert.match(toolsJs, /window\.ToolsPage\.teardown\s*=\s*teardownToolsPage/);
  assert.match(read('src/pages/dashboard/tools.php'), /window\.ToolsPage\.init\(\)/);

  const credsJs = read('public/assets/pages/ai-credentials.js');
  assert.match(credsJs, /function teardownAiCredentialsPage\(\)/);
  assert.match(credsJs, /function initAiCredentialsPage\(\)/);
  assert.match(credsJs, /window\.AiCredentialsPage\s*=/);
  assert.match(read('src/pages/dashboard/ai-credentials.php'), /window\.AiCredentialsPage\.init\(\)/);
});
