# Phase 6 — Frontend / UX hardening

## Compression (persistent repo config)
- `docker/apache-performance.conf` is copied into the image and enabled
  with `a2enconf`; the Dockerfile enables `deflate headers expires` and
  tries `libapache2-mod-brotli` + `a2enmod brotli` guarded with `|| true`
  (no Docker was available in the build environment to verify the
  package, so every config block is `IfModule`-guarded and gzip is the
  fallback). `public/.htaccess` carries the same rules for non-Docker
  Apache (extending the Phase 5 block, not duplicating it).
- Brotli quality 5 / Deflate level 6 for text types only
  (html/css/js/json/xml/svg). Compressed media (png/jpeg/webp/avif/woff2)
  is deliberately excluded. `Vary: Accept-Encoding` is appended.
- Versioned static assets (`?v=<filemtime|n>`) get
  `Cache-Control: public, max-age=31536000, immutable`; unversioned
  images keep the 30-day `mod_expires` rule. Chart.js and Lucide are now
  versioned like `app.css`/`core.js`/`dashboard.js` already were.

### Size matrix (synthetic, local files; gzip-6 / brotli-5 estimates)
| Asset | Identity | gzip | brotli |
|---|---:|---:|---:|
| home.php before | 1,240,401 | 781,516 | 395,293 |
| home.php after | 175,160 | 42,827 | 40,303 |
| app.css | 43,786 | 8,262 | 8,009 |
| core.js | 8,259 | 3,005 | 2,807 |
| dashboard.js | 53,783 | 12,077 | 11,503 |
| chart.min.js (overview only now) | 205,889 | 69,884 | 66,706 |
| lucide.min.js | 357,796 | 83,135 | 78,770 |

These are file-size estimates, not live response measurements; no
authenticated/live check was performed. Verify after deploy with
`curl -sI -H 'Accept-Encoding: br' <url>` / `gzip` and confirm
`Content-Encoding` + `Vary` + immutable headers on `?v=` assets.

## Homepage images
All 24 data URIs (11 unique, 1,066,879 bytes of base64) were extracted
byte-identical to `public/assets/home/*.webp` (the 128px PNG logo became
lossless `logo-128.webp`, 17,068B). Hero preloads keep their exact
media queries (`max-width:60rem` → hero-900, `min-width:60.01rem` →
hero-1600) with `fetchpriority="high"`; CSS backgrounds, screenshot
`src`/`srcset` (800w/1200w + sizes) and avatars now reference the files
with `?v=1`. Screenshots are `loading="lazy"` (below fold); the brand
mark stays eager. HTML source is 175,160B (< 250KB budget, test-enforced,
no `data:image` > 2KB). The favicon link now uses the existing
`favicon-32x32.png` + apple-touch-icon, and og/twitter image points at
`social-preview.png` (home had none; docs pointed at the 512 favicon).

## Images / assets
- Logo slots already used the small `logo-bubble-click.svg` (Phase 5,
  verified, not duplicated); width/height added where missing.
- The 512×512 favicon `<link>` was dropped from every page (32px +
  apple-touch kept). `favicon.png`, `logo.jpg`, `logo-option-*.jpg`,
  `architecture*.png` have no code/README references (verified by grep;
  README uses `logo_white.png`) and are excluded from the Docker image
  via `.dockerignore` while staying in git.
- Asset-audit test: nothing displayed <64px exceeds 50KB.

## Loading behaviour
- `WGCore.debounce(fn, 110)` is the shared search debounce, wired into
  tools, app-store, docs, timezone search and contacts (instant filter
  of the visible page; server search on submit stays authoritative).
  `data-search` is precomputed for tool cards, app-store cards, contacts
  rows (queue rows already had it).
- Chart.js loads only on the overview (`page=dashboard`); intl-tel-input
  only on contacts/message (the pages with phone inputs). Connectors
  double-fetch verified: the two `google-config.php` POSTs are the two
  distinct forms (inline + modal), not a duplicate load fetch.
- Polling: status, queue and overview-stats polls now have sequence
  guards, in-flight guards, hidden-tab pause and failure backoff
  (queue 3s→24s cap, overview 4s→32s cap) with a visible
  stale/reconnecting indicator. Overview stats+telemetry were already
  one merged response; the recent-queue poll remains separate but
  backed off.
- Skeletons/reserved height: overview chart skeleton overlay removed on
  init, `wg-chart-reserved`/`wg-queue-reserved`/`wg-groups-reserved`
  min-heights, toast `aria-live` (polite; assertive for errors).
- Optimistic UI: connectors Gmail tool toggles flip immediately with
  rollback; AI/SMTP toggles dim the row + block duplicate flights with
  rollback; webhook enabled shows "(pending save)" while the save
  (secret/reauth) stays pessimistic; `WGCore.optimisticToggle` is the
  shared pattern. Destructive actions stay pessimistic.
- Critical first-paint CSS in the layout reserves sidebar geometry
  before the Tailwind Play CDN runs; global `prefers-reduced-motion`
  rule in `app.css` + layout. Compiled Tailwind remains deferred —
  trigger: visible FOUC/CLS complaints (Phase 8 list).

## Unverified
- No browser/screenshot matrix was available to this agent: responsive
  layouts, CLS and visual equivalence of the extracted homepage images
  are code-level only (byte-identical extraction) and need a real-phone
  / desktop visual pass. Sidebar layout cleanup and page transitions
  remain owner/deferred items in the tracker.
