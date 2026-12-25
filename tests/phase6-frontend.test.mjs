import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, existsSync, statSync, readdirSync } from 'node:fs';
import vm from 'node:vm';

const read = (p) => readFileSync(new URL('../' + p, import.meta.url), 'utf8');

function loadCore() {
  const window = {};
  const document = { querySelector: () => null, getElementById: () => null, createElement: () => ({}) };
  vm.runInNewContext(read('public/assets/core.js'), { window, document, setTimeout, clearTimeout, console });
  return window.WGCore;
}

test('Phase 6: WGCore.debounce coalesces rapid calls (110ms default pattern)', async () => {
  const { debounce } = loadCore();
  let calls = 0; let last = null;
  const fn = debounce((v) => { calls += 1; last = v; }, 20);
  fn(1); fn(2); fn(3);
  await new Promise((r) => setTimeout(r, 60));
  assert.equal(calls, 1);
  assert.equal(last, 3);
  const src = read('public/assets/core.js');
  assert.match(src, /function debounce\(fn, wait = 110\)/);
});

test('Phase 6: optimisticToggle applies, disables in flight, rolls back on failure', async () => {
  const { optimisticToggle } = loadCore();
  const control = { disabled: false };
  const states = [];
  const ok = await optimisticToggle({
    control,
    apply: (on) => states.push(on),
    request: async () => { assert.equal(control.disabled, true); throw new Error('boom'); },
    onError: () => {},
  });
  assert.equal(ok, false);
  assert.deepEqual(states, [true, false], 'optimistic apply then rollback');
  assert.equal(control.disabled, false, 're-enabled after flight');
});

test('Phase 6: homepage HTML budget, no large data URIs, extracted assets exist', () => {
  const home = read('src/pages/home.php');
  assert.ok(Buffer.byteLength(home) < 250_000, `home.php ${Buffer.byteLength(home)}B must stay <250KB`);
  for (const m of home.matchAll(/data:image\/[a-z+]+;base64,([A-Za-z0-9+/=]+)/g)) {
    assert.ok(m[1].length < 2048, 'no data:image payload over 2KB');
  }
  assert.match(home, /rel="preload" as="image"[^>]*fetchpriority="high"[^>]*media="\(max-width: 60rem\)"/);
  assert.match(home, /rel="preload" as="image"[^>]*fetchpriority="high"[^>]*media="\(min-width: 60\.01rem\)"/);
  assert.match(home, /shot-api-800\.webp[^"]* 800w/);
  assert.match(home, /loading="lazy"/);
  const assets = readdirSync(new URL('../public/assets/home/', import.meta.url));
  assert.ok(assets.length >= 10, 'extracted home images present');
  for (const name of assets) {
    assert.ok(statSync(new URL('../public/assets/home/' + name, import.meta.url)).size > 0);
    assert.ok(home.includes('assets/home/' + name), `${name} is referenced`);
  }
});

test('Phase 6: asset audit — small displayed images are not heavyweight files', () => {
  // Logo slots use the small SVG (Phase 5), favicon is 32px, home logo is
  // the extracted 128px webp: nothing displayed <64px may exceed 50KB.
  assert.ok(statSync(new URL('../public/assets/logo-bubble-click.svg', import.meta.url)).size < 50_000);
  assert.ok(statSync(new URL('../public/assets/favicon-32x32.png', import.meta.url)).size < 50_000);
  assert.ok(statSync(new URL('../public/assets/home/logo-128.webp', import.meta.url)).size < 50_000);
  for (const page of ['layout', 'docs', 'login', 'onboarding', 'privacy', 'register', 'terms']) {
    const src = read(`src/pages/${page}.php`);
    assert.doesNotMatch(src, /sizes="512x512"/, `${page} must not link the 512 favicon`);
    assert.match(src, /favicon-32x32\.png/);
    assert.match(src, /apple-touch-icon\.png/);
  }
  assert.match(read('src/pages/docs.php'), /og:image" content="<\?= e\(public_url\('assets\/social-preview\.png'\)\)/);
  const ignore = read('.dockerignore');
  for (const f of ['logo-option-1.jpg', 'logo-option-2.jpg', 'architecture.png', 'architecture-dark.png']) {
    assert.ok(ignore.includes('public/assets/' + f), `${f} excluded from image`);
  }
});

test('Phase 6: persistent compression config (docker + htaccess), guarded', () => {
  const conf = read('docker/apache-performance.conf');
  assert.match(conf, /BrotliCompressionQuality 5/);
  assert.match(conf, /DeflateCompressionLevel 6/);
  assert.match(conf, /Header append Vary Accept-Encoding/);
  assert.match(conf, /max-age=31536000, immutable/);
  assert.doesNotMatch(conf, /BROTLI_COMPRESS[^\\n]*image\/(png|jpeg|webp)/, 'compressed media excluded');
  const docker = read('Dockerfile');
  assert.match(docker, /a2enmod rewrite deflate headers expires/);
  assert.match(docker, /a2enmod brotli \|\| true/);
  assert.match(docker, /apache-performance\.conf/);
  const ht = read('public/.htaccess');
  // Quality/level directives are server-context only; in .htaccess
  // Apache 500s every request. They must stay in the server conf.
  assert.doesNotMatch(ht, /BrotliCompressionQuality/);
  assert.doesNotMatch(ht, /DeflateCompressionLevel/);
  assert.match(ht, /AddOutputFilterByType BROTLI_COMPRESS/);
  assert.match(ht, /Vary Accept-Encoding/);
});

test('Phase 6: conditional heavy JS, versioned chart/lucide, critical CSS, reduced motion', () => {
  const layout = read('src/pages/layout.php');
  assert.match(layout, /if \(\$currentPage === 'dashboard'\)[\s\S]{0,400}chart\.min\.js'\)\) \?>\?v=/, 'chart only on overview, versioned');
  assert.match(layout, /in_array\(\$currentPage, \['contacts', 'message'\][\s\S]{0,300}intlTelInput/, 'intl-tel only on phone pages');
  assert.match(layout, /lucide\.min\.js'\)\) \?>\?v=/);
  assert.match(layout, /Critical first-paint CSS/);
  assert.match(read('public/assets/app.css'), /@media \(prefers-reduced-motion: reduce\)/);
  assert.match(layout, /prefers-reduced-motion: reduce/);
});

test('Phase 6: search debounce wired on tools/app-store/docs/tz/contacts', () => {
  assert.match(read('public/assets/pages/tools.js'), /WGCore\?\.debounce/);
  assert.match(read('public/assets/pages/tools.js'), /dataset\.search/);
  assert.match(read('src/pages/dashboard/app-store.php'), /WGCore\?\.debounce[\s\S]{0,200}110/);
  assert.match(read('src/pages/docs.php'), /debouncedDocSearch/);
  assert.match(read('src/pages/dashboard/settings.php'), /wgDebounce/);
  assert.match(read('src/pages/dashboard/contacts.php'), /WGCore\.debounce/);
  assert.match(read('src/pages/dashboard/contacts.php'), /data-search=/);
});

test('Phase 6: poll guards, skeletons, stale indicator, toast aria-live, optimistic toggles', () => {
  const dash = read('public/assets/dashboard.js');
  assert.match(dash, /queuePollSeq/);
  assert.match(dash, /document\.hidden/);
  assert.match(dash, /queueStaleIndicator|setQueueStale/);
  assert.match(dash, /Math\.min\(24000/, 'queue poll backoff cap');
  const overview = read('src/pages/dashboard/overview.php');
  assert.match(overview, /chartSkeleton/);
  assert.match(overview, /livePollSeq/);
  assert.match(overview, /Reconnecting/);
  assert.match(read('src/pages/dashboard/queue.php'), /queueStaleIndicator/);
  assert.match(read('src/pages/dashboard/groups.php'), /wg-groups-reserved/);
  assert.match(read('public/assets/core.js'), /aria-live/);
  assert.match(read('src/pages/dashboard/connectors.php'), /Optimistic: flip now/);
  assert.match(read('public/assets/pages/ai-credentials.js'), /toggleInFlight/);
  assert.match(read('src/pages/dashboard/webhooks.php'), /pending save/);
  assert.ok(existsSync(new URL('../docs/PHASE6_FRONTEND.md', import.meta.url)));
});
