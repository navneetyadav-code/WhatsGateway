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
    makeAnchor('https://app.example.com/index.php?page=contacts-export-vcf'),
    makeAnchor('https://app.example.com/index.php?page=custom-tools-export'),
    makeAnchor('https://app.example.com/index.php?page=audit', { download: '' }),
    makeAnchor('https://app.example.com/index.php?page=settings-workspace-mode'),
    makeAnchor('https://app.example.com/index.php?page=onboarding'),
    makeAnchor('https://app.example.com/index.php?page=settings'),
    makeAnchor('https://app.example.com/index.php?page=crm'),
    makeAnchor('https://evil.example.com/audit'),
    makeAnchor('https://app.example.com/index.php?page=webhooks', { target: '_blank' }),
    makeAnchor('https://app.example.com/index.php?page=webhooks', { 'data-no-spa': '1' }),
  ];

  for (const a of excluded) {
    assert.equal(shell.shouldInterceptLink(a, { button: 0 }), false, `must exclude ${a.href}`);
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
});
