<?php

declare(strict_types=1);

$user = current_user();
$seoTitle = 'WhatsGateway — Open-Source Developer WhatsApp API Gateway & Automation Engine';
$seoDesc = 'Production-grade, self-hosted WhatsApp API gateway powered by Baileys & PHP 8.4. Dual REST API format, drop-in Meta Cloud API compatibility, queue engine, AI agent, HMAC webhooks, and Google Contacts sync.';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover" />
<meta name="color-scheme" content="light" />
<meta name="theme-color" content="#FBF3E1" />
<!-- LCP: hero photo is a CSS background (discovered late), so preload it at high priority -->
<link rel="preload" as="image" type="image/webp" fetchpriority="high" media="(max-width: 60rem)" href="<?= e(base_url('assets/home/hero-900.webp')) ?>?v=1" />
<link rel="preload" as="image" type="image/webp" fetchpriority="high" media="(min-width: 60.01rem)" href="<?= e(base_url('assets/home/hero-1600.webp')) ?>?v=1" />
<meta name="description" content="<?= e($seoDesc) ?>" />
<link rel="canonical" href="<?= e(public_url('')) ?>" />
<meta name="google-site-verification" content="P3hy5jAa7_Pr1e297_44DkPwCZ19osoAm7jTmSAnQIo" />
<meta property="og:type" content="website" />
<meta property="og:title" content="WhatsGateway — Your WhatsApp, your server, your rules" />
<meta property="og:description" content="A self-hosted WhatsApp REST API and dashboard. Pair your number once, then send, automate, and track messages from your own stack." />
<meta name="twitter:card" content="summary" />
<link rel="icon" type="image/png" sizes="32x32" href="<?= e(base_url('assets/favicon-32x32.png')) ?>" />
<link rel="apple-touch-icon" sizes="180x180" href="<?= e(base_url('assets/apple-touch-icon.png')) ?>" />
<meta property="og:image" content="<?= e(public_url('assets/social-preview.png')) ?>" />
<meta name="twitter:image" content="<?= e(public_url('assets/social-preview.png')) ?>" />
<title><?= e($seoTitle) ?></title>
<link rel="dns-prefetch" href="https://whatsgateway.onrender.com" />
<link rel="dns-prefetch" href="https://github.com" />
<link rel="preconnect" href="https://fonts.googleapis.com" />
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
<link href="https://fonts.googleapis.com/css2?family=Funnel+Display:wght@400;500&family=Funnel+Sans:wght@400;500;600&family=IBM+Plex+Mono:wght@400;500&display=swap" rel="stylesheet" />
<script>
/* Scroll-animation gate: hidden pre-reveal states exist only when JS runs
   and motion is welcome. Watchdog removes the gate if the main script
   never initialises, so content can never stay hidden. */
(function(){
  if (window.matchMedia("(prefers-reduced-motion: reduce)").matches) return;
  document.documentElement.classList.add("scroll-anim");
  window.__scrollAnimWatchdog = setTimeout(function(){
    if (!window.__scrollAnimReady) document.documentElement.classList.remove("scroll-anim");
  }, 4000);
})();
</script>
<style>
:root{
  --paper:#FBF3E1;
  --ink:#0B2233;
  --ink-soft:#33505F;
  --slate:#546A78;
  --green:#0E7A5F;
  --green-deep:#075E4A;
  --green-bright:#25D366;
  --lime:#8FE388;
  --pale:#E4F3E4;
  --hairline:rgba(11,34,51,.14);
  --shadow:0 24px 60px -18px rgba(7,60,80,.35),0 6px 18px -6px rgba(7,60,80,.22);
  --shadow-sm:0 14px 34px -12px rgba(7,60,80,.32),0 3px 10px -3px rgba(7,60,80,.18);
  --container:1360px;
  --gutter:clamp(16px,4.5vw,56px);
  --radius:26px;
}
*{box-sizing:border-box}
html{scroll-behavior:smooth;scroll-padding-top:96px;-webkit-text-size-adjust:100%;text-size-adjust:100%;overflow-x:clip}
body{
  margin:0;background:var(--paper);color:var(--ink);
  font-family:"Funnel Sans",system-ui,-apple-system,"Segoe UI",sans-serif;
  font-size:17px;line-height:1.55;-webkit-font-smoothing:antialiased;
  padding-bottom:max(env(safe-area-inset-bottom,0px),var(--bottom-padding,0px));
  overflow-x:clip;
}
img{display:block;max-width:100%;height:auto}
a{color:inherit}
a,button{-webkit-tap-highlight-color:transparent;touch-action:manipulation}
::selection{background:var(--lime);color:var(--ink)}
:focus-visible{outline:3px solid var(--green-deep);outline-offset:3px;border-radius:6px}
.skip{position:fixed;left:16px;top:-80px;z-index:200;background:var(--ink);color:#fff;
  padding:10px 18px;border-radius:999px;text-decoration:none;transition:top .2s}
.skip:focus{top:14px}
.wrap{max-width:var(--container);margin:0 auto;padding-inline:var(--gutter)}
.sr-only{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;
  clip:rect(0 0 0 0);white-space:nowrap;border:0}
h1,h2,h3{font-family:"Funnel Display","Funnel Sans",system-ui,sans-serif;font-weight:400;
  letter-spacing:-.032em;line-height:1.02;margin:0}
h2{font-size:clamp(2.4rem,5.2vw,3.9rem)}
.lead{font-size:clamp(1.08rem,1.6vw,1.3rem);color:var(--ink-soft);line-height:1.5}

/* ---------- floating pill nav ---------- */
.nav{position:fixed;inset:0 0 auto 0;z-index:100;pointer-events:none}
.nav-inner{max-width:var(--container);margin:0 auto;
  padding:max(14px,env(safe-area-inset-top,0px)) max(var(--gutter),env(safe-area-inset-right,0px)) 0 max(var(--gutter),env(safe-area-inset-left,0px));
  display:flex;justify-content:space-between;align-items:flex-start;gap:12px}
.pill{pointer-events:auto;display:flex;align-items:center;gap:6px;
  background:rgba(255,252,244,.72);backdrop-filter:blur(16px) saturate(1.4);
  -webkit-backdrop-filter:blur(16px) saturate(1.4);
  border:1px solid rgba(255,255,255,.75);border-radius:999px;padding:7px;
  box-shadow:0 10px 30px -12px rgba(7,60,80,.35)}
.brand{display:flex;align-items:center;gap:10px;text-decoration:none;padding:2px 14px 2px 3px;
  font-family:"Funnel Display",sans-serif;font-size:1.12rem;font-weight:500;letter-spacing:-.02em;min-height:44px}
.brand img{width:34px;height:34px;border-radius:10px;flex:none}
.nav-links{display:flex;align-items:center;gap:2px}
.nav-links a{text-decoration:none;font-weight:500;font-size:.98rem;padding:10px 14px;min-height:44px;
  display:inline-flex;align-items:center;border-radius:999px;position:relative}
.nav-links a:not(.cta)::after{content:"";position:absolute;left:14px;right:14px;bottom:7px;height:2px;
  background:var(--green);border-radius:2px;transform:scaleX(0);transform-origin:left;transition:transform .25s ease}
.nav-links a:not(.cta):hover::after{transform:scaleX(1)}
.cta{background:var(--green);color:#fff!important;padding-inline:20px!important;
  transition:background .2s,transform .2s}
.cta:hover{background:var(--green-deep);transform:translateY(-1px)}
/* nav deepens once the hero is behind you; thin scroll-progress line on top */
.pill{transition:background .45s ease,box-shadow .45s ease,border-color .45s ease}
.nav.scrolled .pill{background:rgba(255,252,244,.92);border-color:rgba(11,34,51,.1);
  box-shadow:0 18px 40px -14px rgba(7,60,80,.45),0 4px 14px -6px rgba(7,60,80,.25)}
.scroll-progress{position:fixed;top:0;left:0;right:0;height:3px;z-index:120;pointer-events:none;
  background:var(--green);
  transform:scaleX(0);transform-origin:left;opacity:0;transition:opacity .4s ease}
.scroll-progress.on{opacity:1}

/* ---------- buttons ---------- */
.btn{display:inline-flex;align-items:center;gap:9px;text-decoration:none;font-weight:600;
  font-size:1.02rem;padding:15px 28px;min-height:52px;border-radius:999px;border:1px solid transparent;
  transition:transform .2s,background .2s,box-shadow .2s;cursor:pointer}
.btn-primary{background:var(--green);color:#fff;box-shadow:0 14px 28px -12px rgba(14,122,95,.65)}
.btn-primary:hover{background:var(--green-deep);transform:translateY(-2px)}
.btn-ghost{background:rgba(255,252,244,.82);color:var(--ink);border-color:rgba(11,34,51,.16);
  backdrop-filter:blur(10px)}
.btn-ghost:hover{transform:translateY(-2px);background:#fffdf6}
.btn svg{flex:none}
.btn:active{transform:scale(.98)}

/* ---------- hero ---------- */
.hero{padding-top:92px}
.hero-panel{position:relative;border-radius:var(--radius);overflow:hidden;isolation:isolate;
  min-height:min(880px,calc(100svh - 108px));display:flex;align-items:center;
  box-shadow:var(--shadow-sm)}
.hero-panel::before{content:"";position:absolute;inset:0;z-index:-2;
background:url("<?= e(base_url('assets/home/hero-1600.webp')) ?>?v=1") center 38%/cover no-repeat;
  transform:scale(1.15) translateY(var(--hero-parallax,0px));will-change:transform}
.hero-panel::after{content:"";position:absolute;inset:0;z-index:-1;
  background:linear-gradient(96deg,rgba(251,243,225,.94) 0%,rgba(251,243,225,.78) 34%,
    rgba(251,243,225,.28) 58%,rgba(251,243,225,0) 78%),
    linear-gradient(to top,rgba(251,243,225,.55),rgba(251,243,225,0) 34%)}
/* ambient wind streaks drift over the photo, under the content */
.wind{position:absolute;inset:0;z-index:0;width:100%;height:100%;pointer-events:none;contain:strict}
.hero-grid{position:relative;z-index:1;transform:translateY(var(--hero-copy-y,0px));display:grid;grid-template-columns:minmax(0,5fr) minmax(0,7fr);
  gap:clamp(28px,4vw,64px);align-items:center;width:100%;
  padding:clamp(44px,6vw,84px) clamp(24px,4.5vw,68px) clamp(84px,7vw,96px)}
.hero h1{font-size:clamp(2.9rem,6.4vw,5.35rem);max-width:9.5ch}
.hero h1 .accent{color:var(--green-deep)}
.hero-line{display:block}
/* one-shot staged reveal (~3.5s), then a static end-state hold.
   Animations only exist under .is-playing so replay can restart them. */
.hero-panel.is-playing .hero-line{animation:heroLineIn .95s cubic-bezier(.22,.75,.25,1) both}
.hero-panel.is-playing .hero-line:nth-child(2){animation-delay:.18s}
.hero-panel.is-playing .hero-line:nth-child(3){animation-delay:.36s}
@keyframes heroLineIn{
  from{opacity:0;transform:translateY(22px);filter:blur(14px)}
  55%{opacity:1}
  to{opacity:1;transform:none;filter:blur(0)}}
.hero-panel.is-playing .hero-copy .lead,
.hero-panel.is-playing .hero-ctas,
.hero-panel.is-playing .microcopy{animation:heroFadeUp .85s cubic-bezier(.22,.75,.25,1) both}
.hero-panel.is-playing .hero-copy .lead{animation-delay:.5s}
.hero-panel.is-playing .hero-ctas{animation-delay:.66s}
.hero-panel.is-playing .microcopy{animation-delay:.82s}
@keyframes heroFadeUp{
  from{opacity:0;transform:translateY(16px);filter:blur(6px)}
  to{opacity:1;transform:none;filter:blur(0)}}
.hero .lead{margin:26px 0 0;max-width:42ch}
.hero-ctas{display:flex;flex-wrap:wrap;gap:12px;margin-top:36px}
.microcopy{margin:22px 0 0;color:var(--ink-soft);font-size:.94rem;display:flex;flex-wrap:wrap;gap:6px 18px}
.microcopy span{display:inline-flex;align-items:center;gap:7px}
.microcopy i{width:7px;height:7px;border-radius:50%;background:var(--green-bright);
  box-shadow:0 0 0 3px rgba(37,211,102,.25);flex:none}


/* staged demo: code types, cursor clicks Execute, message lands,
   editor leaves, phone takes the stage — then it loops.
   No-JS / reduced-motion shows the received end state. */
.demo{position:relative;min-width:0}
.demo-stack{position:relative;min-height:486px;container-type:inline-size}
.demo.sim-on .phone,.demo.sim-on .editor{will-change:transform,opacity}
.phone-glow{position:absolute;left:50%;top:46%;width:400px;height:400px;max-width:90%;
  transform:translate(-50%,-50%) scale(.8);border-radius:50%;pointer-events:none;opacity:0;
  background:radial-gradient(circle,rgba(37,211,102,.34),rgba(37,211,102,.1) 46%,transparent 68%);
  transition:opacity .9s ease,transform .9s ease}
.demo.phone-focus .phone-glow{opacity:1;transform:translate(-50%,-50%) scale(1)}

/* --- modern code editor card --- */
.editor{position:relative;z-index:1;width:min(82%,560px);margin-top:34px;
  background:#0E2A3D;color:#DCE9E4;border-radius:20px;
  box-shadow:var(--shadow),inset 0 1px 0 rgba(255,255,255,.12);
  border:1px solid rgba(255,255,255,.14);
  transition:opacity .85s ease,transform .85s cubic-bezier(.3,.7,.25,1),filter .85s ease;
  animation:editorIn 1s cubic-bezier(.22,.75,.25,1) .55s backwards}
@keyframes editorIn{from{opacity:0;transform:translate(-26px,20px) scale(.97);filter:blur(7px)}}
.editor.editor-gone{opacity:0;transform:translateX(-44px) scale(.95);filter:blur(6px);pointer-events:none}
/* editor chrome: one nowrap tab row — JS file tabs left, Execute
   right, at every width. Sizes scale with the demo column (cqw)
   so both filenames + Execute always fit on a single row. */
.editor-bar{display:flex;align-items:flex-end;flex-wrap:nowrap;
  gap:clamp(6px,1.6cqw,12px);padding:8px clamp(8px,1.8cqw,12px) 0;
  background:linear-gradient(#0A2233,#0B2638);
  border-bottom:1px solid rgba(255,255,255,.08);
  border-radius:20px 20px 0 0}
/* two endpoint files, switchable like editor tabs; the active tab
   merges into the editor body below, inactive tabs sit recessed */
.file-tabs{display:flex;gap:4px;min-width:0;flex:1 1 auto}
.file-tab{display:inline-flex;align-items:center;min-width:0;
  gap:clamp(4px,1.2cqw,8px);
  font-family:"Funnel Sans",system-ui,sans-serif;
  font-size:clamp(.72rem,2.15cqw,.88rem);font-weight:600;letter-spacing:.01em;
  color:#93ACB9;background:rgba(255,255,255,.04);cursor:pointer;
  border:1px solid rgba(255,255,255,.07);border-bottom:0;
  padding:8px clamp(7px,2cqw,14px) 10px;min-height:44px;
  border-radius:11px 11px 0 0;white-space:nowrap;
  transition:background .2s,color .2s,border-color .2s}
.file-tab:hover{color:#E8F4EE;background:rgba(255,255,255,.09)}
.file-tab:active{transform:scale(.98)}
.file-tab[aria-pressed="true"]{color:#F2F8F3;background:#0E2A3D;
  border-color:rgba(255,255,255,.12);
  box-shadow:inset 0 2px 0 var(--green-bright),0 1px 0 #0E2A3D}
/* the JS file symbol both tabs carry, like the old single file */
.js-badge{flex:none;display:inline-grid;place-items:center;
  width:clamp(15px,2.9cqw,19px);height:clamp(15px,2.9cqw,19px);
  border-radius:4px;background:#F7DF1E;color:#1A1A1A;
  font-size:clamp(7.5px,1.35cqw,9px);font-weight:800;letter-spacing:.02em;
  line-height:1;opacity:.68;filter:saturate(.75);
  transition:opacity .2s,filter .2s}
.file-tab:hover .js-badge{opacity:.9}
.file-tab[aria-pressed="true"] .js-badge{opacity:1;filter:none;
  box-shadow:0 2px 8px -2px rgba(247,223,30,.55)}
.file-name{white-space:nowrap}
.file-tab .file-kind{font-size:.68rem;font-weight:600;line-height:1;
  color:#8AA5B3;background:rgba(255,255,255,.07);
  border-radius:999px;padding:3px 7px}
.file-tab[aria-pressed="true"] .file-kind{color:var(--lime);
  background:rgba(37,211,102,.15)}
.file-tab:focus-visible{outline:3px solid var(--lime);outline-offset:-3px}
/* kind chips only where the column is wide enough for them */
@container (max-width:600px){
  .file-tab .file-kind{display:none}
}
.execute-wrap{position:relative;margin-left:auto;flex:none;margin-bottom:8px}
.execute{position:relative;display:inline-flex;align-items:center;justify-content:center;
  gap:clamp(5px,1.2cqw,8px);
  width:clamp(96px,19cqw,118px);min-height:44px;
  padding:8px clamp(10px,2.4cqw,16px);border:0;border-radius:999px;cursor:pointer;
  background:var(--green-bright);color:#06351F;font:inherit;
  font-weight:700;font-size:clamp(.8rem,2.2cqw,.92rem);
  transition:background .2s,transform .16s ease}
.execute:hover{background:#1EBE5A}
.execute.pressed{transform:scale(.92)}
.exec-icon{position:relative;width:12px;height:12px;flex:none}
.exec-icon svg{position:absolute;inset:0;transition:opacity .18s}
.spinner{position:absolute;inset:0;border-radius:50%;opacity:0;
  border:2.5px solid rgba(6,53,31,.25);border-top-color:#06351F;transition:opacity .18s}
.execute.is-sending .exec-icon svg{opacity:0}
.execute.is-sending .spinner{opacity:1;animation:spin .7s linear infinite}
@keyframes spin{to{transform:rotate(360deg)}}
.exec-labels{display:grid;text-align:left}
.exec-labels span{grid-area:1/1;white-space:nowrap;transition:opacity .18s}
.label-sending{opacity:0}
.execute.is-sending .label-run{opacity:0}
.execute.is-sending .label-sending{opacity:1}
.ring{position:absolute;inset:-7px;border:3px solid var(--green-bright);border-radius:999px;
  pointer-events:none;box-shadow:0 0 0 4px rgba(37,211,102,.22);
  opacity:0;transform:scale(.88);transition:opacity .35s ease,transform .45s cubic-bezier(.2,1.4,.35,1)}
.ring.show{opacity:1;transform:scale(1)}
.ring-tag{position:absolute;right:2px;bottom:calc(100% + 16px);z-index:5;pointer-events:none;
  background:var(--green-deep);color:#fff;font-weight:600;font-size:.88rem;line-height:1;
  padding:8px 14px;border-radius:999px;box-shadow:0 10px 22px -8px rgba(7,94,74,.65);
  white-space:nowrap;opacity:0;transform:translateY(8px) scale(.88);
  transition:opacity .35s ease,transform .45s cubic-bezier(.2,1.4,.35,1)}
.ring-tag::after{content:"";position:absolute;left:50%;bottom:-6px;transform:translateX(-50%);
  border:7px solid transparent;border-top:7px solid var(--green-deep);border-bottom:0}
.ring-tag.show{opacity:1;transform:none}
.code{margin:0;padding:14px 0 12px;font-family:"IBM Plex Mono",monospace;
  font-size:clamp(.68rem,1.95cqw,.8rem);line-height:1.58;overflow:hidden;min-height:25.3em}
.code-line{display:flex;gap:11px;padding-inline:14px;white-space:pre;min-height:1.58em}
.code-line::before{content:attr(data-line);width:1.7em;flex:none;text-align:right;
  padding-right:11px;border-right:1px solid rgba(255,255,255,.08);
  color:#74909E;user-select:none}
/* the line being typed, like an editor's current-line highlight */
.code-line.is-active{background:linear-gradient(90deg,
  rgba(37,211,102,.1),rgba(255,255,255,.03) 72%,transparent)}
.code-line.is-active::before{color:var(--lime)}
.tok-k{color:#8FE388}.tok-s{color:#FFD479}.tok-f{color:#7DD3FC}
.tok-p{color:#9FB6C0}.tok-v{color:#E8F4EE}.tok-c{color:#8AA5B3;font-style:italic}
.caret{display:inline-block;width:8px;height:1.05em;margin-left:2px;vertical-align:-.16em;
  background:var(--green-bright);border-radius:2px;animation:caretBlink .85s steps(1) infinite}
@keyframes caretBlink{0%,55%{opacity:1}56%,100%{opacity:0}}
.terminal{margin:0;padding:11px 16px 14px;border-top:1px solid rgba(255,255,255,.08);
  border-radius:0 0 20px 20px;background:rgba(0,0,0,.22);
  font-family:"IBM Plex Mono",monospace;font-size:.79rem;color:#9FB6C0;min-height:5.4em;position:relative}
.demo.sim-on .terminal:not(.has-lines)::before{content:"$ ready — waiting for execute";
  position:absolute;left:16px;top:13px;color:#74909E}
.term-line{display:flex;align-items:center;gap:9px;padding:2.5px 0;white-space:nowrap;
  opacity:0;transform:translateY(5px);transition:opacity .35s ease,transform .35s ease}
.term-line.show{opacity:1;transform:none}
.term-line .term-dot{width:7px;height:7px;border-radius:50%;background:var(--green-bright);flex:none;
  box-shadow:0 0 0 3px rgba(37,211,102,.2)}
.term-line b{color:#8FE388;font-weight:500}

/* --- fake cursor --- */
.fake-cursor{position:absolute;left:0;top:0;z-index:8;width:30px;height:30px;pointer-events:none;
  opacity:0;will-change:transform;filter:drop-shadow(0 4px 8px rgba(7,40,30,.4))}
.fake-cursor svg{display:block;transition:transform .14s ease;transform-origin:4px 3px}
.fake-cursor.clicking svg{transform:scale(.82)}
.click-ripple{position:absolute;z-index:7;width:14px;height:14px;margin:-7px 0 0 -7px;border-radius:50%;
  border:3px solid var(--green-bright);pointer-events:none;
  animation:rippleOut .65s ease-out forwards}
@keyframes rippleOut{from{opacity:.95;transform:scale(.5)}to{opacity:0;transform:scale(3.4)}}

/* --- modern phone --- */
.phone{position:absolute;z-index:2;right:-6px;bottom:0;width:min(37%,246px);
  background:#0B141A;border-radius:42px;padding:8px;box-shadow:var(--shadow);
  transform:rotate(1.4deg);
  transition:transform .95s cubic-bezier(.3,.75,.25,1);
  animation:phoneIn 1s cubic-bezier(.22,.75,.25,1) 1s backwards}
@keyframes phoneIn{from{opacity:0;transform:translate(30px,34px) rotate(4deg) scale(.96);filter:blur(7px)}}
/* centre via transform only (cqw = demo width); animating `right` forced layout every frame */
.demo.phone-focus .phone{transform:translateX(calc(-50cqw + 50% - 6px)) rotate(0) scale(1.07)}
.phone-screen{position:relative;border-radius:35px;overflow:hidden;background:#EFE9E1;
  display:flex;flex-direction:column;aspect-ratio:9/16.9}
.notch{position:absolute;top:7px;left:50%;transform:translateX(-50%);z-index:6;
  width:74px;height:20px;border-radius:999px;background:#0B141A}
.statusbar{display:flex;justify-content:space-between;align-items:center;
  background:#fff;color:#111B21;padding:8px 20px 2px;font-size:.54rem;font-weight:700;letter-spacing:.01em}
.status-icons{display:inline-flex;gap:5px;align-items:center}
.chat-head{display:flex;align-items:center;gap:6px;background:#fff;color:#111B21;
  padding:6px 10px 7px;box-shadow:0 1px 0 rgba(11,34,51,.07)}
.chat-head .avatar{width:22px;height:22px;border-radius:50%;object-fit:cover;background:#fff;flex:none;
  box-shadow:0 0 0 2px #D9FDD3}
.chat-who{flex:1;min-width:0;line-height:1.2}
.chat-name{display:block;font-size:.73rem;font-weight:600;letter-spacing:-.02em;white-space:nowrap;color:#111B21}
.chat-online{display:inline-flex;align-items:center;gap:3px;font-size:.54rem;color:#027A63;font-weight:600}
.chat-online i{width:5px;height:5px;border-radius:50%;background:#25D366;flex:none;
  box-shadow:0 0 0 3px rgba(37,211,102,.22)}
.notif{position:absolute;top:34px;left:8px;right:8px;z-index:5;display:flex;gap:8px;align-items:center;
  background:rgba(255,255,255,.94);color:#111B21;border-radius:16px;padding:8px 10px 9px;
  border:1px solid rgba(11,34,51,.07);
  box-shadow:0 18px 38px -12px rgba(11,34,51,.45),0 2px 8px rgba(11,34,51,.12);
  backdrop-filter:blur(16px) saturate(1.5);-webkit-backdrop-filter:blur(16px) saturate(1.5);
  opacity:0;transform:translateY(-135%) scale(.97);pointer-events:none;
  transition:opacity .4s ease,transform .6s cubic-bezier(.22,1.3,.32,1)}
.notif::after{content:"";position:absolute;left:50%;bottom:4px;transform:translateX(-50%);
  width:36px;height:4px;border-radius:999px;background:rgba(11,34,51,.16)}
.notif.show{opacity:1;transform:none}
.notif img{width:24px;height:24px;border-radius:8px;flex:none;box-shadow:0 2px 6px rgba(7,94,74,.3)}
.notif-main{flex:1;min-width:0}
.notif-top{display:flex;align-items:baseline;gap:8px}
.notif-top b{font-size:.63rem;font-weight:700;letter-spacing:-.01em;line-height:1.25;white-space:nowrap}
.notif-time{margin-left:auto;font-size:.52rem;color:#5F737E;flex:none}
.notif-text{display:block;font-size:.6rem;color:#3B4A54;line-height:1.32;white-space:nowrap;
  overflow:hidden;text-overflow:ellipsis}
.chat-body{flex:1;display:flex;flex-direction:column;gap:7px;padding:11px 10px;
  background-image:radial-gradient(rgba(11,34,51,.055) 1px,transparent 1.4px);
  background-size:18px 18px}
.day{align-self:center;background:rgba(255,255,255,.92);color:#54656F;font-size:.5rem;
  font-weight:700;padding:3px 10px;border-radius:999px;box-shadow:0 1px 2px rgba(0,0,0,.09)}
.enc{align-self:center;background:#FDF3C6;color:#5B4B12;font-size:.49rem;line-height:1.35;
  text-align:center;padding:5px 9px;border-radius:10px;max-width:92%;
  box-shadow:0 1px 1px rgba(0,0,0,.07)}
.bubble{max-width:88%;padding:6px 8px 4px;border-radius:11px;font-size:.66rem;
  line-height:1.4;color:#111B21;box-shadow:0 1px 2px rgba(11,34,51,.16)}
.bubble-in{position:relative;align-self:flex-start;background:#fff;border-top-left-radius:4px;margin-left:7px}
.bubble-in::before{content:"";position:absolute;top:0;left:-7px;width:8px;height:13px;
  background:#fff;clip-path:polygon(100% 0,0 0,100% 100%)}
.demo.sim-on .bubble-in{opacity:0;transform:translate(-24px,10px) scale(.9);transform-origin:left top;
  transition:opacity .4s ease,transform .6s cubic-bezier(.2,1.45,.35,1),box-shadow .55s ease}
.demo.sim-on .bubble-in.show{opacity:1;transform:none;
  box-shadow:0 10px 24px -10px rgba(11,34,51,.35),0 1px 2px rgba(11,34,51,.16)}
.bubble .b-time{display:flex;justify-content:flex-end;align-items:center;gap:4px;
  font-size:.49rem;color:#54656F;margin-top:2px}
.chat-input{display:flex;align-items:center;gap:7px;padding:8px;background:transparent}
.input-pill{flex:1;display:flex;align-items:center;gap:7px;background:#fff;border-radius:999px;
  padding:7px 10px;color:#5F737E;font-size:.64rem;white-space:nowrap;overflow:hidden;
  box-shadow:0 1px 3px rgba(11,34,51,.14)}
.input-pill svg{flex:none;color:#5F737E}
.input-pill .input-text{flex:1;min-width:0;overflow:hidden}
.send-fab{width:34px;height:34px;border-radius:50%;flex:none;
  background:#00A884;
  display:flex;align-items:center;justify-content:center}
.caption-row{display:flex;justify-content:center;width:100%;margin-top:24px}
.caption{margin:0;background:rgba(11,34,51,.9);color:#F4EFE0;border-radius:999px;
  padding:12px 24px;font-size:1rem;font-weight:600;text-align:center;
  backdrop-filter:blur(8px);min-height:44px;display:inline-flex;align-items:center;
  transition:opacity .5s ease,transform .55s cubic-bezier(.22,.75,.25,1)}
.caption b{color:var(--lime);font-weight:600}
.demo.sim-on .caption{opacity:0;transform:translateY(16px) scale(.96)}
.demo.sim-on .caption.show{opacity:1;transform:none}
/* demo controls: always visible so Pause is discoverable (WCAG 2.2.2) */
.hero-controls{position:absolute;z-index:5;right:clamp(16px,2.5vw,30px);
  bottom:max(clamp(16px,2.5vw,30px),env(safe-area-inset-bottom,0px));
  display:flex;gap:8px}
.replay{position:relative;z-index:5;display:inline-flex;align-items:center;gap:7px;min-height:44px;
  background:rgba(255,252,244,.88);border:1px solid rgba(11,34,51,.14);color:var(--ink);
  font:inherit;font-weight:600;font-size:.92rem;padding:9px 17px;border-radius:999px;cursor:pointer;
  backdrop-filter:blur(10px);transition:background .2s,transform .2s}
.replay .icon-play{display:none}
.replay[aria-pressed="true"] .icon-play{display:block}
.replay[aria-pressed="true"] .icon-pause{display:none}
.replay:hover{background:#fffdf6}
.replay:active{transform:scale(.97)}
.hero-panel.sim-paused .wind{opacity:.35}
.hero-panel.sim-paused .caret,.hero-panel.sim-paused .spinner{animation-play-state:paused}
.execute:disabled{cursor:default}

/* ---------- sections ---------- */
section{padding-block:clamp(76px,9.5vw,124px);overflow-x:clip}
footer{overflow-x:clip}
.section-tight{padding-top:0}
.section-head{display:grid;grid-template-columns:minmax(0,7fr) minmax(0,5fr);
  gap:clamp(18px,4vw,64px);align-items:end}
.section-head .lead{margin:0;max-width:46ch;padding-bottom:8px}
section[id]{scroll-margin-top:84px}
.split{display:grid;grid-template-columns:minmax(0,5fr) minmax(0,7fr);
  gap:clamp(32px,5vw,76px);align-items:start}
.split .lead{margin-top:22px;max-width:44ch}
/* Scroll reveals: fade + blur + rise, once, soft expo easing.
   Hidden state exists ONLY under .scroll-anim (added by JS in <head>,
   never under reduced motion, watchdog-removed if init fails), so
   no-JS / print / anchor renders always show real content. */
/* ghost pre-state: content is never fully invisible, even in a
   no-scroll full-page render; the reveal still reads as a full
   fade + de-blur + rise as it crosses the trigger line */
.scroll-anim .rise{opacity:.14;transform:translateY(38px);filter:blur(9px);
  transition:opacity .85s cubic-bezier(.16,1,.3,1),transform .85s cubic-bezier(.16,1,.3,1),
    filter .85s cubic-bezier(.16,1,.3,1)}
.scroll-anim .rise[data-anim="left"]{transform:translateX(-32px)}
.scroll-anim .rise[data-anim="right"]{transform:translateX(32px)}
.scroll-anim .rise[data-anim="scale"]{transform:translateY(30px) scale(.965);filter:blur(8px)}
.scroll-anim .rise.in{opacity:1;transform:none;filter:blur(0)}
/* already past the trigger (anchor jump, fast scroll, tall capture
   viewport): appear instantly, never mid-transition blank */
.scroll-anim .rise.in-now{transition:none!important}
.rise-d1{transition-delay:.1s!important}.rise-d2{transition-delay:.2s!important}
.rise-d3{transition-delay:.3s!important}.rise-d4{transition-delay:.4s!important}
/* auto-stagger inside grouped lists */
.scroll-anim .rows .row:nth-child(2),.scroll-anim .table .trow:nth-child(2),
.scroll-anim .tabs .tab:nth-child(3),.scroll-anim .band-list li:nth-child(2){transition-delay:.09s}
.scroll-anim .rows .row:nth-child(3),.scroll-anim .table .trow:nth-child(3),
.scroll-anim .tabs .tab:nth-child(4),.scroll-anim .band-list li:nth-child(3){transition-delay:.18s}
.scroll-anim .rows .row:nth-child(4),.scroll-anim .table .trow:nth-child(4),
.scroll-anim .tabs .tab:nth-child(5),.scroll-anim .band-list li:nth-child(4){transition-delay:.27s}
.scroll-anim .table .trow:nth-child(5){transition-delay:.36s}
/* tabs keep their colour transition alongside the reveal */
.scroll-anim .tab.rise{transition:color .25s,opacity .85s cubic-bezier(.16,1,.3,1),
  transform .85s cubic-bezier(.16,1,.3,1),filter .85s cubic-bezier(.16,1,.3,1)}
/* step hairline draws itself in */
.step{position:relative}
.step::before{content:"";position:absolute;top:-1px;left:0;right:0;height:2px;border-radius:2px;
  background:var(--green);
  transform:scaleX(0);transform-origin:left;transition:transform 1s cubic-bezier(.16,1,.3,1) .15s}
.step.in::before,.no-scroll-anim .step::before{transform:scaleX(1)}
html:not(.scroll-anim) .step::before{transform:scaleX(1)}

/* how it works: three numbered steps, hairline-topped */
.steps{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));
  gap:clamp(24px,4vw,56px);margin:52px 0 0;padding:0;list-style:none}
.step{border-top:1px solid var(--hairline);padding-top:22px}
.step-num{font-size:.95rem;font-weight:600;
  color:var(--green-deep);display:inline-flex;align-items:center;gap:10px}
.step-num::after{content:"";width:34px;height:1px;background:var(--green-bright)}
.step h3{font-size:clamp(1.35rem,2.2vw,1.65rem);font-weight:500;margin-top:14px}
.step p{margin:10px 0 0;color:var(--slate);max-width:38ch}

/* modes */
.tabs{position:relative;display:flex;flex-direction:column;gap:4px;margin-top:38px}
.tab-glow{position:absolute;left:0;right:0;top:0;height:0;border-radius:18px;
  background:#fffdf6;box-shadow:var(--shadow-sm);border:1px solid rgba(11,34,51,.06);
  transition:transform .38s cubic-bezier(.3,1.25,.35,1);z-index:0}
.tab{position:relative;z-index:1;text-align:left;background:none;border:0;cursor:pointer;
  font:inherit;color:var(--slate);padding:17px 20px;border-radius:18px;min-height:52px;
  transition:color .25s}
.tab .tab-title{display:block;font-family:"Funnel Display",sans-serif;font-size:1.45rem;
  font-weight:500;letter-spacing:-.02em;color:inherit}
.tab .tab-desc{display:block;margin-top:5px;font-size:.99rem;line-height:1.45;color:var(--slate);
  max-height:0;opacity:0;overflow:hidden;transition:max-height .42s ease,opacity .35s ease}
.tab[aria-selected="true"]{color:var(--ink)}
.tab[aria-selected="true"] .tab-desc{max-height:14rem;opacity:1}
.tab:hover{color:var(--ink)}
.mode-stage{position:relative;border-radius:var(--radius);overflow:hidden;isolation:isolate;
  padding:clamp(18px,3vw,38px);box-shadow:var(--shadow-sm);min-height:420px;
  display:flex;align-items:center}
.mode-stage::before{content:"";position:absolute;inset:0;z-index:-1;
  background:url("<?= e(base_url('assets/home/hero-900.webp')) ?>?v=1") center 82%/cover no-repeat;
  transform:scale(1.14) translateY(var(--mode-parallax,0px));will-change:transform}
.mode-stage::after{content:"";position:absolute;inset:0;z-index:-1;
  background:linear-gradient(160deg,rgba(251,243,225,.25),rgba(7,94,74,.18))}
.mode-panels{position:relative;width:100%;perspective:1200px}
.mode-panel{position:absolute;inset:0;opacity:0;transform:translateY(20px) scale(.98);
  filter:blur(7px);pointer-events:none;
  transition:opacity .6s cubic-bezier(.16,1,.3,1),transform .6s cubic-bezier(.16,1,.3,1),
    filter .6s cubic-bezier(.16,1,.3,1)}
.mode-panel.active{position:relative;opacity:1;transform:none;filter:blur(0);pointer-events:auto}
.mode-shot{display:block;border-radius:14px;overflow:hidden;cursor:zoom-in}
.mode-shot img{transition:transform .5s cubic-bezier(.2,.8,.25,1)}
@media (hover:hover){.mode-shot:hover img{transform:scale(1.015)}}
.mode-panel img{width:100%;height:auto;object-fit:cover;border-radius:14px;box-shadow:var(--shadow);background:#fff}
.mode-tag{pointer-events:none}
.mode-tag{position:absolute;left:14px;bottom:14px;z-index:2;background:rgba(11,34,51,.88);
  color:#F4EFE0;padding:8px 16px;border-radius:999px;font-size:.9rem;backdrop-filter:blur(8px)}

/* safety rows */
.rows{margin:56px 0 0;padding:0;list-style:none;border-top:1px solid var(--hairline)}
.row{display:grid;grid-template-columns:minmax(0,4fr) minmax(0,6fr) auto;gap:clamp(16px,4vw,56px);
  align-items:center;padding:30px 4px;border-bottom:1px solid var(--hairline)}
.row h3{font-size:clamp(1.4rem,2.4vw,1.8rem);font-weight:500}
.row p{margin:0;color:var(--slate);max-width:52ch}
.chip{font-family:"IBM Plex Mono",monospace;font-size:.85rem;font-weight:500;color:var(--green-deep);
  background:#fffdf6;border:1px solid var(--hairline);border-bottom-width:3px;border-radius:10px;
  padding:8px 13px;white-space:nowrap;box-shadow:0 2px 0 rgba(11,34,51,.05)}

/* privacy band */
.band{position:relative;border-radius:var(--radius);overflow:hidden;isolation:isolate;
  min-height:min(760px,92svh);display:flex;align-items:flex-end;box-shadow:var(--shadow-sm)}
.band::before{content:"";position:absolute;inset:0;z-index:-1;
background:url("<?= e(base_url('assets/home/band-1600.webp')) ?>?v=1") center 42%/cover no-repeat;
  transform:scale(1.14) translateY(var(--band-parallax,0px));will-change:transform}
.band-card{margin:clamp(18px,3.5vw,44px);max-width:600px;border-radius:22px;
  background:rgba(255,252,244,.78);backdrop-filter:blur(18px) saturate(1.35);
  -webkit-backdrop-filter:blur(18px) saturate(1.35);
  border:1px solid rgba(255,255,255,.8);padding:clamp(28px,4vw,46px);box-shadow:var(--shadow-sm)}
.band-card .lead{margin-top:18px;color:#24424F}
.band-list{display:flex;flex-wrap:wrap;gap:9px;margin-top:26px;padding:0;list-style:none}
.band-list li{font-weight:600;font-size:.95rem;background:rgba(255,255,255,.75);
  border:1px solid rgba(11,34,51,.1);border-radius:999px;padding:8px 16px}

/* endpoints */
.table{margin:52px 0 0;padding:0;list-style:none;border-top:1px solid var(--hairline)}
.trow{display:grid;grid-template-columns:minmax(0,5fr) minmax(0,7fr);gap:clamp(14px,4vw,56px);
  padding:21px 4px;border-bottom:1px solid var(--hairline);align-items:baseline}
.trow code{font-family:"IBM Plex Mono",monospace;font-size:clamp(.92rem,1.6vw,1.05rem);color:var(--ink);overflow-wrap:anywhere}
.trow code .verb{color:var(--green);font-weight:500}
.trow p{margin:0;color:var(--slate)}
.table-note{margin-top:20px;color:var(--slate);font-size:.95rem}



/* api section: compact */
#api{padding-bottom:clamp(48px,6vw,72px)}
#api .table{margin-top:32px}
#api .trow{padding:14px 4px}
#api .table-note{margin-top:14px}

/* comparison: light paper stage, seven rounds side by side.
   Scenes auto-advance in a continuous loop (01-07, finale, then
   back to 01); a chapter tab click lingers on that round, then
   the loop resumes on its own. No scoreboard, no play/pause. */
.cmp-stage{margin:44px 0 0;background:#FFFDF6;color:var(--ink);border-radius:var(--radius);
  border:1px solid var(--hairline);
  box-shadow:var(--shadow-sm);padding:clamp(22px,3.4vw,42px);overflow:hidden}
.cmp-top{display:flex;align-items:center;justify-content:space-between;gap:14px}
.cmp-label{margin:0;font-size:.95rem;font-weight:600;color:var(--slate)}
.cmp-replay{display:inline-flex;align-items:center;gap:8px;min-height:44px;cursor:pointer;
  background:#fff;border:1px solid var(--hairline);color:var(--ink);
  font:inherit;font-weight:600;font-size:.92rem;padding:9px 18px;border-radius:999px;
  transition:background .2s,transform .15s}
.cmp-replay:hover{background:var(--pale)}
.cmp-replay:active{transform:scale(.97)}
.cmp-replay:focus-visible,.cmp-tab:focus-visible{outline:3px solid var(--green-deep);outline-offset:2px}
.cmp-scenes{display:grid;margin-top:18px}
.cmp-scene{padding-bottom:6px;display:flex;flex-direction:column}
.cmp-js .cmp-scene{grid-area:1/1;visibility:hidden;opacity:0;transform:translateY(14px);
  transition:opacity .4s ease,transform .4s cubic-bezier(.16,1,.3,1),visibility 0s .4s}
.cmp-js .cmp-scene.active{visibility:visible;opacity:1;transform:none;
  transition:opacity .4s ease,transform .4s cubic-bezier(.16,1,.3,1)}
.cmp-scene-head{display:flex;align-items:baseline;justify-content:space-between;gap:14px;flex-wrap:wrap}
.cmp-scene-head h3{font-size:clamp(1.7rem,3.2vw,2.5rem);font-weight:500;color:var(--ink)}
.cmp-round{font-family:"IBM Plex Mono",monospace;font-size:.85rem;font-weight:500;
  letter-spacing:.14em;color:var(--green-deep);white-space:nowrap}
.cmp-cards{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));
  gap:clamp(12px,2vw,20px);margin-top:22px}
.cmp-card{background:#fff;color:var(--ink);border:1px solid var(--hairline);border-radius:20px;
  box-shadow:0 10px 28px -20px rgba(7,60,80,.35);
  padding:clamp(20px,2.4vw,30px);display:flex;flex-direction:column;min-height:238px}
.cmp-card-wg{background:#E9F5E9;border-color:rgba(14,122,95,.28);
  box-shadow:inset 0 3px 0 var(--green-bright),0 10px 28px -20px rgba(7,60,80,.35)}
.cmp-card .cmp-name{font-family:"Funnel Display",sans-serif;font-size:1.22rem;
  font-weight:500;letter-spacing:-.02em;line-height:1.15}
.cmp-card .cmp-sub{display:block;margin-top:3px;font-size:.88rem;font-weight:500;color:var(--slate)}
.cmp-card-wg .cmp-sub{color:var(--green-deep);font-weight:600}
.cmp-big{margin:auto 0;padding:22px 0 6px;font-family:"Funnel Display",sans-serif;
  font-size:clamp(1.65rem,2.9vw,2.35rem);font-weight:500;letter-spacing:-.025em;
  line-height:1.08;font-variant-numeric:tabular-nums;overflow-wrap:anywhere}
.cmp-card-wg .cmp-big{color:var(--green-deep)}
.cmp-big small{display:block;margin-top:6px;font-family:"Funnel Sans",sans-serif;
  font-size:.9rem;font-weight:600;letter-spacing:0;color:var(--slate)}
.cmp-card p{margin:8px 0 0;color:var(--ink-soft);line-height:1.45}
.cmp-code{font-family:"IBM Plex Mono",monospace;font-size:clamp(.78rem,1.3vw,.92rem);
  background:rgba(11,34,51,.06);border:1px solid var(--hairline);border-radius:10px;
  padding:10px 12px;margin:auto 0 4px;overflow-wrap:anywhere;line-height:1.5}
.cmp-verdict-word{font-family:"Funnel Display",sans-serif;font-size:1.3rem;font-weight:500}
.cmp-mini-chat{display:flex;flex-direction:column;gap:7px;margin:auto 0 4px;padding-top:18px}
.cmp-mini-chat span{max-width:88%;padding:8px 12px;border-radius:12px;font-size:.95rem;
  line-height:1.35;color:#111B21;box-shadow:0 1px 2px rgba(11,34,51,.16)}
.cmp-mini-chat .in{align-self:flex-start;background:#fff;border:1px solid var(--hairline);border-top-left-radius:4px}
.cmp-mini-chat .out{align-self:flex-end;background:#D9FDD3;border-top-right-radius:4px}
.cmp-mini-chat .out.muted{background:#E7E0D2;color:#5B4B12;font-weight:600}
/* cost slider row inside round 1 */
.cmp-cost-row{display:flex;align-items:center;gap:16px 26px;flex-wrap:wrap;margin-top:24px}
.cmp-cost-row label{font-weight:600;color:var(--ink-soft)}
.cmp-cost-row input[type="range"]{flex:1 1 220px;min-height:44px;cursor:pointer;
  accent-color:var(--green)}
.cmp-cost-row output{font-family:"Funnel Display",sans-serif;font-size:1.7rem;font-weight:500;
  color:var(--ink);font-variant-numeric:tabular-nums;min-width:3.6em;text-align:right}
.cmp-keep{background:var(--green-deep);color:#fff;font-weight:700;border-radius:999px;
  padding:11px 22px;font-variant-numeric:tabular-nums;white-space:nowrap}
.cmp-caption{display:flex;justify-content:center;margin-top:auto;padding-top:26px}
.cmp-caption span{background:#E9F5E9;border:1px solid rgba(14,122,95,.22);
  color:var(--ink);border-radius:999px;padding:11px 24px;font-weight:600;text-align:center;
  max-width:100%}
.cmp-caption code{font-family:"IBM Plex Mono",monospace;font-size:.88em;overflow-wrap:anywhere}
/* finale */
.cmp-finale{text-align:center;justify-content:center;padding:clamp(28px,5vw,64px) 12px clamp(18px,3vw,36px)}
.cmp-finale .cmp-fin-kicker{margin:0;font-weight:600;color:var(--slate)}
.cmp-finale h3{margin-top:14px;font-size:clamp(2.2rem,4.6vw,3.6rem);font-weight:500;color:var(--ink)}
.cmp-finale p{margin:18px auto 0;max-width:52ch;color:var(--ink-soft);font-size:1.08rem}
.cmp-finale .cmp-fin-btns{display:flex;justify-content:center;flex-wrap:wrap;gap:12px;margin-top:30px}
.cmp-fin-docs{display:inline-flex;align-items:center;min-height:52px;padding:13px 26px;
  border-radius:999px;border:1px solid var(--hairline);background:#fff;color:var(--ink);text-decoration:none;
  font-weight:600;transition:background .2s}
.cmp-fin-docs:hover{background:var(--pale)}
/* progress + chapter tabs */
.cmp-progress{height:5px;border-radius:99px;background:rgba(11,34,51,.12);margin-top:30px;overflow:hidden}
.cmp-progress span{display:block;height:100%;width:0;border-radius:99px;background:var(--green)}
.cmp-status{margin:12px 0 0;font-family:"IBM Plex Mono",monospace;font-size:.88rem;color:var(--slate)}
.cmp-tabs{display:flex;flex-wrap:wrap;gap:8px;margin-top:16px}
.cmp-tab{display:inline-flex;align-items:baseline;gap:8px;min-height:48px;cursor:pointer;
  background:#fff;border:1px solid var(--hairline);color:var(--ink-soft);
  font:inherit;font-weight:600;font-size:.95rem;padding:11px 18px;border-radius:999px;
  transition:background .2s,color .2s,transform .15s}
.cmp-tab .n{font-family:"IBM Plex Mono",monospace;font-size:.8rem;font-weight:500;color:var(--green-deep)}
.cmp-tab:hover{background:var(--pale);color:var(--ink)}
.cmp-tab:active{transform:scale(.97)}
.cmp-tab[aria-current="true"]{background:var(--green-deep);border-color:var(--green-deep);color:#fff}
.cmp-tab[aria-current="true"] .n{color:var(--lime)}
.cmp-note{margin:22px 4px 0;color:var(--slate);max-width:78ch}
@media (max-width:56rem){
  .cmp-cards{grid-template-columns:1fr}
  .cmp-card{min-height:0}
  .cmp-big{margin:0;padding-top:16px}
  .cmp-code,.cmp-mini-chat{margin:14px 0 2px}
  .cmp-cost-row output{text-align:left;min-width:0}
  .cmp-keep{flex:1 1 100%;text-align:center}
  .cmp-tab{flex:1 1 calc(33.333% - 8px);justify-content:center;padding-inline:10px}
}
@media (max-width:24rem){
  .cmp-tab{flex-basis:calc(50% - 8px)}
  .cmp-caption span{border-radius:18px}
}
@media print{
  .cmp-stage{box-shadow:none}
  .cmp-js .cmp-scene{visibility:visible;opacity:1;transform:none;grid-area:auto}
  .cmp-tabs,.cmp-replay,.cmp-progress,.cmp-status{display:none}
}
/* chat bubbles (media chat preview) */
.chat-bubble{max-width:88%;padding:9px 13px;border-radius:13px;font-size:.9rem;line-height:1.35;
  color:#111B21;box-shadow:0 2px 6px rgba(11,34,51,.14)}
.chat-in{align-self:flex-start;background:#fff;border-top-left-radius:4px}
.chat-out{align-self:flex-end;background:#D9FDD3;border-top-right-radius:4px}

/* ai agent depth: four editorial cards, mono tags, no icon squares */
.feature-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));
  gap:clamp(16px,2.5vw,26px);margin:52px 0 0;padding:0;list-style:none}
.feature-card{background:#fffdf6;border:1px solid var(--hairline);border-radius:22px;
  padding:clamp(24px,3vw,34px);box-shadow:0 10px 28px -18px rgba(7,60,80,.35);
  display:flex;flex-direction:column}
.feature-card .card-tag{font-family:"IBM Plex Mono",monospace;font-size:.82rem;font-weight:500;
  color:var(--green-deep);letter-spacing:.02em}
.feature-card h3{font-size:clamp(1.4rem,2.4vw,1.75rem);font-weight:500;margin-top:12px}
.feature-card p{margin:10px 0 0;color:var(--slate);max-width:46ch}
.card-foot{display:flex;flex-wrap:wrap;gap:8px;margin-top:auto;padding-top:22px}
.card-foot span{font-family:"IBM Plex Mono",monospace;font-size:.8rem;font-weight:500;
  color:var(--ink-soft);background:var(--pale);border:1px solid rgba(14,122,95,.16);
  border-radius:999px;padding:6px 13px;white-space:nowrap}

/* ai agent — two things only: a feature list that lights up in
   sync, and one clean WhatsApp chat. No workbench, plan, token
   meter, or proof strip. Compact: ~520px tall on desktop, chat
   first on phones with the list folded underneath. */
.agent-head{display:grid;grid-template-columns:minmax(0,7fr) minmax(0,5fr);
  gap:clamp(14px,4vw,56px);align-items:end}
.agent-head h2{font-size:clamp(2.1rem,4.4vw,3.4rem)}
.agent-head .lead{margin:0;max-width:42ch;padding-bottom:6px}
.agent-layout{display:grid;grid-template-columns:minmax(0,5fr) minmax(0,6fr);
  gap:clamp(28px,4.5vw,64px);align-items:center;
  margin-top:clamp(26px,3.5vw,40px)}
/* features */
.ag-features{list-style:none;margin:0;padding:0}
.ag-features li{border-top:1px solid var(--hairline)}
.ag-features li:last-child{border-bottom:1px solid var(--hairline)}
.ag-feature{display:flex;gap:16px;align-items:flex-start;width:100%;
  text-align:left;background:none;border:0;cursor:pointer;font:inherit;
  padding:15px 14px;min-height:52px;border-radius:14px;color:var(--slate);
  opacity:.55;transition:opacity .45s ease,background .45s ease,color .45s ease}
.ag-feature:hover{opacity:.85}
.ag-features li.active .ag-feature{opacity:1;color:var(--ink);background:#E9F5E9}
.ag-features li.done .ag-feature{opacity:.75}
.ag-f-dot{flex:none;width:26px;height:26px;border-radius:50%;margin-top:3px;
  border:2px solid rgba(11,34,51,.25);display:grid;place-items:center;
  color:#fff;transition:background .35s,border-color .35s}
.ag-f-dot svg{opacity:0;transform:scale(.5);transition:opacity .25s,transform .3s}
.ag-features li.active .ag-f-dot{background:#075E54;border-color:#075E54}
.ag-features li.done .ag-f-dot{background:var(--green-bright);border-color:var(--green-bright);color:#06351F}
.ag-features li.active .ag-f-dot svg,
.ag-features li.done .ag-f-dot svg{opacity:1;transform:none}
.ag-f-title{display:block;font-family:"Funnel Display",sans-serif;
  font-size:clamp(1.3rem,2.2vw,1.55rem);font-weight:500;letter-spacing:-.02em;line-height:1.15}
.ag-features li.active .ag-f-title{color:#075E54}
.ag-f-desc{display:block;margin-top:5px;font-size:1rem;line-height:1.45;color:var(--ink-soft)}
.agent-controls{display:flex;gap:10px;margin-top:18px}
.agent-btn{display:inline-flex;align-items:center;gap:8px;min-height:48px;cursor:pointer;
  background:#fffdf6;border:1px solid var(--hairline);color:var(--ink);
  font:inherit;font-weight:600;font-size:.98rem;padding:10px 20px;border-radius:999px;
  transition:background .2s,transform .15s}
.agent-btn:hover{background:#fff}
.agent-btn:active{transform:scale(.97)}
/* chat — one clean WhatsApp thread, nothing else */
.agent-chat{justify-self:center;width:min(100%,460px);height:500px;
  display:flex;flex-direction:column;background:#EFEAE2;border-radius:26px;
  overflow:hidden;border:1px solid rgba(11,34,51,.14);
  box-shadow:0 26px 54px -24px rgba(7,60,80,.45)}
.ag-chat-head{display:flex;align-items:center;gap:11px;padding:13px 16px;
  background:#F0EBE3;border-bottom:1px solid rgba(11,34,51,.08)}
.ag-chat-head img{width:40px;height:40px;border-radius:50%;object-fit:cover}
.ag-chat-head b{display:block;font-size:1.02rem;line-height:1.2;color:#111B21}
.ag-presence{display:block;font-size:.86rem;color:#54656F;line-height:1.3}
.ag-chat-body{flex:1;display:flex;flex-direction:column;gap:9px;
  padding:16px 14px;overflow-y:auto;scrollbar-width:none;
  background-image:radial-gradient(rgba(11,34,51,.055) 1px,transparent 1.4px);
  background-size:18px 18px}
.ag-chat-body::-webkit-scrollbar{display:none}
.ag-day{align-self:center;background:#fff;color:#54656F;font-size:.78rem;
  font-weight:600;padding:4px 13px;border-radius:8px;
  box-shadow:0 1px 1px rgba(11,34,51,.12)}
.ag-bubble{position:relative;max-width:86%;padding:10px 13px 6px;border-radius:11px;
  font-size:1.04rem;line-height:1.42;color:#111B21;
  box-shadow:0 1px 2px rgba(11,34,51,.16)}
.ag-in{align-self:flex-start;background:#fff;border-top-left-radius:3px;margin-left:7px}
.ag-in::before{content:"";position:absolute;top:0;left:-7px;width:8px;height:13px;
  background:#fff;clip-path:polygon(100% 0,0 0,100% 100%)}
.ag-out{align-self:flex-end;background:#D9FDD3;border-top-right-radius:3px;margin-right:7px}
.ag-out::before{content:"";position:absolute;top:0;right:-7px;width:8px;height:13px;
  background:#D9FDD3;clip-path:polygon(0 0,100% 0,0 100%)}
.ag-bubble .ag-meta{display:flex;justify-content:flex-end;align-items:center;gap:4px;
  font-size:.74rem;color:#54656F;margin-top:3px}
.ag-ticks{color:#8696A0;transition:color .4s}
.ag-ticks.read{color:#53BDEB}
/* tool-access check: a small system card from the bot side */
.ag-tool{align-self:flex-start;margin-left:7px;display:flex;align-items:center;gap:9px;
  background:#fff;border:1px solid rgba(11,34,51,.1);border-radius:11px;
  border-top-left-radius:3px;padding:9px 13px;font-size:.92rem;font-weight:600;
  color:#33505F;box-shadow:0 1px 2px rgba(11,34,51,.14)}
.ag-tool .ag-tool-spin{width:15px;height:15px;flex:none;border-radius:50%;
  border:2.5px solid rgba(7,94,84,.25);border-top-color:#075E54;
  animation:spin .7s linear infinite}
.ag-tool .ag-tool-check{display:none;width:19px;height:19px;flex:none;border-radius:50%;
  background:#25D366;color:#06351F;place-items:center}
.ag-tool.ready{color:#075E54}
.ag-tool.ready .ag-tool-spin{display:none}
.ag-tool.ready .ag-tool-check{display:grid}
/* email draft card: dashed until approved, solid once sent */
.ag-email{align-self:flex-start;margin-left:7px;width:min(92%,360px);
  background:#fff;border-radius:13px;border-top-left-radius:3px;overflow:hidden;
  outline:2px dashed rgba(7,94,84,.45);outline-offset:-2px;
  box-shadow:0 1px 2px rgba(11,34,51,.16);color:#111B21}
.ag-email-head{display:flex;align-items:center;gap:8px;padding:9px 13px;
  background:#E7F6EC;font-size:.84rem;font-weight:700;color:#075E54}
.ag-email-rows{padding:10px 13px 4px;font-size:.95rem;line-height:1.45}
.ag-email-rows p{margin:0 0 5px}
.ag-email-rows .ag-k{color:#54656F;font-weight:600}
.ag-email-body{display:block;margin-top:8px;padding-top:8px;
  border-top:1px solid rgba(11,34,51,.09);font-size:.98rem;line-height:1.45}
.ag-email-body[contenteditable="true"]{outline:2.5px solid #075E54;
  outline-offset:3px;border-radius:4px;background:#FFFDF6}
.ag-email-status{display:flex;align-items:center;gap:7px;padding:8px 13px 11px;
  font-size:.84rem;font-weight:700;color:#8A5A12}
.ag-email.sent{outline:1.5px solid rgba(7,94,84,.35)}
.ag-email.sent .ag-email-status{color:#075E54}
.ag-typing{align-self:flex-start;background:#fff;border-radius:11px;
  border-top-left-radius:3px;margin-left:7px;padding:13px 16px;
  display:inline-flex;gap:5px;box-shadow:0 1px 2px rgba(11,34,51,.16)}
.ag-typing i{width:8px;height:8px;border-radius:50%;background:#7E97A5}
.agent-js .ag-typing i{animation:agType .9s ease-in-out infinite;
  animation-delay:calc(var(--i,0)*.16s)}
@keyframes agType{0%,100%{transform:none;opacity:.5}40%{transform:translateY(-4px);opacity:1}}
.ag-note{align-self:center;background:#FDF3C6;color:#5B4B12;font-size:.86rem;
  line-height:1.4;text-align:center;padding:7px 13px;border-radius:10px;
  max-width:92%;box-shadow:0 1px 1px rgba(11,34,51,.1)}
/* approval bar replaces the input while a draft waits */
.ag-approve-bar{display:none;align-items:center;gap:10px;padding:12px 14px;
  background:#FFFDF6;border-top:1px solid rgba(11,34,51,.1)}
.ag-approve-bar.show{display:flex}
.ag-approve-bar p{flex:1;margin:0;font-size:.95rem;font-weight:600;color:var(--ink)}
.ag-approve{min-height:50px;border:0;cursor:pointer;background:#075E54;color:#fff;
  font:inherit;font-weight:700;font-size:1rem;padding:12px 26px;border-radius:999px;
  transition:background .2s,transform .15s}
.ag-approve:hover{background:#064A42}
.ag-approve:active{transform:scale(.97)}
.ag-edit{min-height:50px;cursor:pointer;background:none;
  border:1px solid rgba(11,34,51,.3);color:var(--ink);font:inherit;
  font-weight:600;font-size:1rem;padding:12px 20px;border-radius:999px}
.ag-edit:hover{background:#E9F5E9}
.ag-chat-input{display:flex;align-items:center;gap:9px;padding:11px 13px}
.ag-chat-input.hide{display:none}
.ag-input-pill{flex:1;background:#fff;border-radius:999px;padding:12px 17px;
  color:#667781;font-size:.98rem;box-shadow:0 1px 2px rgba(11,34,51,.14)}
.ag-send-fab{width:48px;height:48px;border-radius:50%;flex:none;
  display:grid;place-items:center;background:#00A884}
/* pieces appear one beat at a time (JS mode only). Hidden pieces
   leave the layout entirely so the chat grows and scrolls like a
   real thread; flex:none stops the column shrinking the email card. */
.ag-chat-body>*{flex:none}
.agent-js [data-ag]{display:none}
.agent-js [data-ag].on{display:block;animation:agIn .45s cubic-bezier(.16,1,.3,1)}
.agent-js .ag-tool.on{display:flex}
.agent-js .ag-typing.on{display:inline-flex}
.agent-js [data-ag].gone{display:none}
@keyframes agIn{from{opacity:0;transform:translateY(12px) scale(.97)}}
@media (max-width:56rem){
  .agent-head{grid-template-columns:1fr;gap:10px}
  .agent-layout{grid-template-columns:1fr;gap:22px;margin-top:24px}
  .agent-chat{order:-1;height:430px;width:min(100%,440px)}
  .ag-feature{padding:13px 12px}
  .ag-f-desc{display:none}
  .ag-features li.active .ag-f-desc{display:block}
  .agent-controls{margin-top:14px}
}
@media (max-width:24rem){
  .agent-chat{height:420px;border-radius:20px}
  .ag-bubble{font-size:1rem}
  .ag-approve-bar p{display:none}
  .ag-approve{flex:1}
}
@media (prefers-reduced-motion:reduce){
  .agent-controls{display:none}
}
@media print{
  .agent-controls,.ag-approve-bar{display:none!important}
  .ag-feature{opacity:1}
  .agent-chat{box-shadow:none;height:auto}
}

/* rich media + contacts: two big panels */
.duo{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));
  gap:clamp(16px,2.5vw,26px);margin-top:52px}
.panel-card{border-radius:var(--radius);padding:clamp(28px,3.5vw,44px);
  border:1px solid var(--hairline);display:flex;flex-direction:column}
.panel-media{background:#E4F3E4}
.panel-contacts{background:#fffdf6;box-shadow:0 10px 28px -18px rgba(7,60,80,.35)}
.panel-card h3{font-size:clamp(1.7rem,3vw,2.3rem);font-weight:500}
.panel-card>p{margin:14px 0 0;color:var(--ink-soft);max-width:44ch}
.file-tiles{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;margin-top:28px}
.file-tile{background:rgba(255,255,255,.82);border:1px solid rgba(14,122,95,.18);
  border-radius:16px;padding:16px 10px 13px;text-align:center}
.file-tile b{display:block;font-family:"IBM Plex Mono",monospace;font-weight:500;
  font-size:1.02rem;color:var(--green-deep);letter-spacing:.04em}
.file-tile span{display:block;margin-top:5px;font-size:.82rem;color:var(--slate);line-height:1.3}
.panel-note{margin-top:auto;padding-top:24px;font-family:"IBM Plex Mono",monospace;
  font-size:.86rem;color:var(--green-deep)}
.import-row{display:flex;flex-wrap:wrap;gap:9px;margin-top:28px}
.import-row span{font-weight:600;font-size:.95rem;background:var(--pale);
  border:1px solid rgba(14,122,95,.16);border-radius:999px;padding:9px 17px}
.livechat{margin-top:22px;background:#EFE9E1;border-radius:18px;padding:16px;
  display:flex;flex-direction:column;gap:9px}
.livechat .chat-bubble{font-size:.92rem}
.livechat .chat-meta{align-self:center;font-size:.78rem;font-weight:600;color:var(--slate)}

/* sdk strip inside the api section: each language opens a
   copy-ready code template in a dialog */
.sdk-strip{display:flex;flex-wrap:wrap;align-items:center;gap:10px 12px;margin-top:30px}
.sdk-strip .sdk-label{font-weight:600;margin-right:4px}
.sdk-chip{display:inline-flex;align-items:center;gap:8px;min-height:44px;cursor:pointer;
  font-family:"IBM Plex Mono",monospace;font-size:.88rem;font-weight:500;color:var(--ink);
  background:#fffdf6;border:1px solid var(--hairline);
  border-bottom-width:3px;border-radius:10px;padding:8px 14px;white-space:nowrap;
  box-shadow:0 2px 0 rgba(11,34,51,.05);
  transition:background .2s,border-color .2s,transform .15s}
.sdk-chip::after{content:"</>";font-size:.72rem;font-weight:600;color:var(--green)}
.sdk-chip:hover{background:var(--pale);border-color:rgba(14,122,95,.4);transform:translateY(-1px)}
.sdk-chip:active{transform:scale(.97)}
.sdk-chip:focus-visible{outline:3px solid var(--green-deep);outline-offset:2px}

/* code template dialog: same dark editor card as the hero */
.sdk-dialog{border:0;padding:0;background:transparent;color:#DCE9E4;
  width:min(680px,calc(100vw - 32px));max-width:none}
.sdk-dialog::backdrop{background:rgba(11,34,51,.55);
  backdrop-filter:blur(6px);-webkit-backdrop-filter:blur(6px)}
.sdk-dialog[open] .sdk-dialog-card{animation:sdkDialogIn .35s cubic-bezier(.22,.9,.3,1)}
@keyframes sdkDialogIn{from{opacity:0;transform:translateY(18px) scale(.97)}}
.sdk-dialog-card{display:flex;flex-direction:column;overflow:hidden;
  max-height:calc(100dvh - 48px - max(env(safe-area-inset-bottom,0px),var(--bottom-padding,0px)));
  background:#0E2A3D;border:1px solid rgba(255,255,255,.14);
  border-radius:22px;box-shadow:var(--shadow)}
.sdk-dialog-head{display:flex;align-items:center;gap:12px;
  padding:14px 14px 14px 22px;background:rgba(255,255,255,.05);
  border-bottom:1px solid rgba(255,255,255,.08)}
.sdk-dialog-head .sdk-file{font-family:"IBM Plex Mono",monospace;font-size:.92rem;
  font-weight:500;color:#E8F4EE;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.sdk-dialog-head .sdk-file::before{content:"";display:inline-block;width:7px;height:7px;
  border-radius:50%;background:var(--green-bright);margin-right:10px;vertical-align:2px;
  box-shadow:0 0 0 3px rgba(37,211,102,.22)}
.sdk-dialog-head .sdk-kind{font-size:.84rem;font-weight:600;color:var(--lime);white-space:nowrap}
.sdk-close{margin-left:auto;flex:none;width:44px;height:44px;border-radius:50%;cursor:pointer;
  display:grid;place-items:center;background:rgba(255,255,255,.08);
  border:1px solid rgba(255,255,255,.16);color:#E8F4EE;transition:background .2s,transform .15s}
.sdk-close:hover{background:rgba(255,255,255,.18)}
.sdk-close:active{transform:scale(.94)}
.sdk-close:focus-visible,.sdk-copy:focus-visible{outline:3px solid var(--lime);outline-offset:2px}
.sdk-code{margin:0;padding:20px 22px;overflow-y:auto;flex:1;min-height:0;
  font-family:"IBM Plex Mono",monospace;font-size:.86rem;line-height:1.65;color:#DCE9E4;
  white-space:pre-wrap;overflow-wrap:anywhere;user-select:text;-webkit-user-select:text}
.sdk-dialog-foot{display:flex;align-items:center;flex-wrap:wrap;gap:12px 16px;
  padding:14px 16px 16px 22px;border-top:1px solid rgba(255,255,255,.08);
  background:rgba(0,0,0,.22)}
.sdk-dialog-foot p{flex:1 1 220px;margin:0;font-size:.9rem;color:#9FB6C0}
.sdk-dialog-foot code{font-family:"IBM Plex Mono",monospace;font-size:.88em;color:var(--lime)}
.sdk-copy{display:inline-flex;align-items:center;justify-content:center;gap:8px;
  min-height:48px;min-width:148px;cursor:pointer;border:0;border-radius:999px;
  background:var(--green-bright);color:#06351F;font:inherit;font-weight:700;font-size:.98rem;
  padding:12px 24px;transition:background .2s,transform .15s}
.sdk-copy:hover{background:#1EBE5A}
.sdk-copy:active{transform:scale(.97)}
.sdk-copy.copied{background:var(--lime)}
@media (max-width:40rem){
  .sdk-dialog{width:calc(100vw - 24px)}
  .sdk-dialog-head{padding-left:16px}
  .sdk-code{padding:16px;font-size:.78rem}
  .sdk-dialog-foot{padding:12px 14px 14px 16px}
  .sdk-copy{flex:1 1 100%}
}
@media print{.sdk-dialog{display:none}}

/* use cases */
.use-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));
  gap:clamp(14px,2vw,22px);margin:48px 0 0;padding:0;list-style:none}
.use-card{border-top:2px solid var(--green);padding:20px 2px 0;display:flex;flex-direction:column}
.use-card h3{font-size:1.32rem;font-weight:500}
.use-card p{margin:9px 0 0;color:var(--slate);font-size:.98rem}
.use-card .use-eg{margin-top:auto;padding-top:18px;font-family:"IBM Plex Mono",monospace;
  font-size:.8rem;color:var(--green-deep);overflow-wrap:anywhere}

/* docker quick start inside the final panel */
.docker-box{width:min(660px,100%);margin-top:40px;text-align:left;
  background:#0E2A3D;color:#DCE9E4;border-radius:20px;
  border:1px solid rgba(255,255,255,.14);box-shadow:var(--shadow-sm);overflow:hidden}
.docker-bar{display:flex;align-items:center;justify-content:space-between;gap:14px;
  padding:12px 14px 12px 20px;background:rgba(255,255,255,.05);
  border-bottom:1px solid rgba(255,255,255,.08)}
.docker-bar span{font-family:"IBM Plex Mono",monospace;font-size:.8rem;color:#9FB6C0;white-space:nowrap}
.copy-btn{display:inline-flex;align-items:center;gap:7px;min-height:44px;cursor:pointer;
  background:rgba(255,255,255,.09);border:1px solid rgba(255,255,255,.18);color:#EAF3EE;
  font:inherit;font-weight:600;font-size:.88rem;padding:8px 16px;border-radius:999px;
  transition:background .2s,transform .15s}
.copy-btn:hover{background:rgba(255,255,255,.18)}
.copy-btn:active{transform:scale(.97)}
.copy-btn.copied{background:var(--green-bright);color:#06351F;border-color:var(--green-bright)}
.docker-box pre{margin:0;padding:18px 20px 20px;font-family:"IBM Plex Mono",monospace;
  font-size:clamp(.78rem,2.4vw,.92rem);line-height:1.75;white-space:pre-wrap;overflow-wrap:anywhere}
.docker-box .tok-prompt{color:var(--lime)}
.docker-note{margin:16px 0 0;color:var(--ink-soft);font-size:.94rem}

@media (max-width:62rem){
  .nav-links a[href="#ai"],.nav-links a[href="#media"]{display:none}
}
@media (max-width:68rem){
  .duo{grid-template-columns:1fr}
  .use-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:26px 20px}
}
@media (max-width:40rem){
  .feature-grid{grid-template-columns:1fr}
  .file-tiles{grid-template-columns:repeat(2,minmax(0,1fr))}
  .use-grid{gap:24px 16px}
  .use-card h3{font-size:1.16rem}
  .use-card p{font-size:.92rem}
  .docker-bar{padding-left:16px}
  .docker-box pre{padding:16px}
}

/* faq */
.faq{margin:52px 0 0;border-top:1px solid var(--hairline)}
.faq details{border-bottom:1px solid var(--hairline)}
.faq summary{list-style:none;cursor:pointer;display:flex;justify-content:space-between;align-items:center;gap:20px;
  padding:24px 4px;min-height:44px;font-family:"Funnel Display",sans-serif;font-size:clamp(1.25rem,2.4vw,1.7rem);
  font-weight:500;letter-spacing:-.02em}
.faq summary::-webkit-details-marker{display:none}
.faq summary .faq-icon{flex:none;width:34px;height:34px;border-radius:50%;border:1px solid var(--hairline);
  background:#fffdf6;display:flex;align-items:center;justify-content:center;transition:transform .35s ease,background .25s}
.faq details[open] summary .faq-icon{transform:rotate(45deg);background:var(--pale)}
.faq .faq-a{padding:0 4px 26px;color:var(--slate);max-width:74ch}
.faq .faq-a p{margin:0}
.faq .faq-a code{font-family:"IBM Plex Mono",monospace;font-size:.9em;color:var(--ink);
  background:#fffdf6;border:1px solid var(--hairline);border-radius:7px;padding:1px 7px;overflow-wrap:anywhere}
.foot-emails{display:flex;flex-wrap:wrap;gap:8px 30px;margin-top:22px}
.foot-emails a{text-decoration:none;font-weight:600;padding:8px 6px;min-height:44px;display:inline-flex;align-items:center;gap:8px;overflow-wrap:anywhere}
.foot-emails a:hover{color:var(--green-deep);text-decoration:underline;text-underline-offset:4px}
.foot-emails .mail-label{font-family:"IBM Plex Mono",monospace;font-size:.78rem;font-weight:500;color:var(--slate);text-transform:uppercase;letter-spacing:.06em}
@media (max-width:68rem){
}

/* final cta */
.final-panel{background-color:var(--pale);border-radius:var(--radius);overflow:hidden;
  background-image:radial-gradient(rgba(7,94,74,.08) 1px,transparent 1.4px);background-size:22px 22px;
  display:flex;flex-direction:column;align-items:center;text-align:center;
  padding:clamp(48px,6.5vw,84px) clamp(24px,4.5vw,64px)}
.final-panel .lead{margin-top:20px;max-width:52ch}
.final-panel .hero-ctas{justify-content:center}

/* footer */
footer{padding:clamp(60px,8vw,110px) 0 34px;overflow:hidden}
.wordmark{font-family:"Funnel Display",sans-serif;font-weight:500;letter-spacing:-.04em;
  font-size:clamp(1.95rem,11.9vw,11.5rem);line-height:.95;color:var(--ink);white-space:nowrap;
  display:flex}
.wordmark span{display:inline-block;will-change:transform,opacity}
.wordmark .dot{will-change:transform,opacity}
.wordmark .dot{color:var(--green-bright);margin-left:-.14em}
.foot-row{display:flex;flex-wrap:wrap;gap:14px 34px;align-items:center;
  border-top:1px solid var(--hairline);margin-top:44px;padding-top:26px}
.foot-row a{text-decoration:none;font-weight:600;padding:8px 6px;min-height:44px;
  display:inline-flex;align-items:center}
.foot-row a:hover{color:var(--green-deep);text-decoration:underline;text-underline-offset:4px}
.foot-note{margin:18px 0 0;color:var(--slate);font-size:.9rem;max-width:78ch}

/* ---------- responsive ---------- */
@media (max-width:60rem){
  .hero-panel::before{background-image:url("<?= e(base_url('assets/home/hero-900.webp')) ?>?v=1")}
  .band::before{background-image:url("<?= e(base_url('assets/home/band-900.webp')) ?>?v=1")}
}
@media (max-width:68rem){
  .hero-grid,.split{grid-template-columns:1fr}
  .hero-panel{min-height:0}
  .hero-panel::after{background:linear-gradient(to bottom,rgba(251,243,225,.9) 0%,
    rgba(251,243,225,.6) 38%,rgba(251,243,225,.16) 64%,rgba(251,243,225,.02) 100%)}
  .hero h1{max-width:12ch}
  .demo{max-width:660px;width:100%}
  .editor{width:min(82%,540px)}
  .phone{width:min(37%,246px)}
  .steps{grid-template-columns:1fr;gap:8px}
  .step{padding-block:20px 6px}
  .section-head{grid-template-columns:1fr}
  .section-head .lead{padding-bottom:0}
  .row{grid-template-columns:1fr;gap:8px;padding:24px 4px}
  .row .chip{justify-self:start}
  .trow{grid-template-columns:1fr;gap:4px}
  .band{min-height:640px}
  section{padding-block:72px}
}
@media (max-width:40rem){
  :root{--gutter:12px}
  .nav-links a:not(.cta){display:none}
  .brand{font-size:1rem;gap:8px;padding-right:10px}
  .brand img{width:32px;height:32px}
  .cta{padding-inline:16px!important}
  .hero{padding-top:80px}
  .hero-grid{padding:26px 12px 80px;gap:22px}
  .hero h1{font-size:clamp(2rem,10.2vw,2.85rem);max-width:none}
  .hero-line{white-space:nowrap}
  .hero-ctas .btn{flex:1 1 100%;justify-content:center}
  body{font-size:16px}
  .lead{font-size:1rem;line-height:1.48}
  .hero .lead{margin-top:16px;font-size:.97rem;line-height:1.45}
  .hero-ctas{margin-top:22px;gap:10px}
  .microcopy{margin-top:15px;font-size:.82rem;gap:5px 14px}
  .demo-stack{min-height:0}
  .editor{width:100%;margin-top:8px;max-height:660px;
    transition:opacity .7s ease,transform .7s cubic-bezier(.3,.7,.25,1),filter .7s ease,
      max-height .85s cubic-bezier(.3,.7,.25,1),margin-top .85s cubic-bezier(.3,.7,.25,1)}
  .editor.editor-gone{max-height:0;margin-top:0;overflow:hidden}
  /* tabs + Execute stay on one row; code scales with the column
     (cqw) so the longest line never clips, at a readable size */
  .editor-bar{padding-top:7px}
  .demo.phone-focus .phone{transform:rotate(0) scale(1.05)}
  .file-tabs{gap:3px}
  .file-tab{min-height:44px;padding-block:7px 9px}
  .execute{min-height:44px}
  .code{font-size:clamp(.62rem,3.35cqw,.78rem);line-height:1.56;padding:13px 0 10px;min-height:24.9em}
  .code-line{gap:9px;padding-inline:11px;min-height:1.56em}
  .code-line::before{padding-right:9px}
  .terminal{font-size:.72rem;padding:11px 12px 13px}
  .phone{position:relative;right:auto;bottom:auto;width:min(72vw,248px);
    margin:-18px auto 0;transform:rotate(1deg)}
  .chat-name{font-size:.73rem}
  .caption-row{width:100%;margin-top:20px}
  .caption{font-size:.88rem;padding:11px 18px}
  .ring-tag{font-size:.8rem;padding:7px 12px}
  .mode-stage{padding:14px;min-height:0}
  .mode-tag{left:10px;bottom:10px;font-size:.8rem;padding:7px 13px;max-width:calc(100% - 20px)}
  .band{min-height:560px}
  .band-card{margin:14px}
  .btn{padding:13px 21px;min-height:48px}
}
/* very narrow phones: both filenames + JS badges keep the row,
   Execute collapses to its play icon (aria-label unchanged) */
@media (max-width:22.5rem){
  .file-tab{font-size:.68rem;padding-inline:6px}
  .js-badge{width:14px;height:14px;font-size:7px}
  .execute{width:46px;padding-inline:0}
  .exec-labels{display:none}
  .code{font-size:clamp(.58rem,3.35cqw,.72rem)}
  .terminal{font-size:.66rem}
}
@media (hover:none){
  .hero-grid{padding-bottom:88px}
  .btn:hover,.cta:hover,.nav-links a:not(.cta):hover::after{transform:none}
  .btn:active,.cta:active{transform:scale(.97)}
}
@media (prefers-reduced-transparency:reduce){
  .pill,.band-card,.caption,.replay,.btn-ghost{
    background:#FFFDF6;color:var(--ink);backdrop-filter:none;-webkit-backdrop-filter:none}
  .caption b{color:var(--green-deep)}
}
@media (forced-colors:active){
  .hero-panel::before,.band::before,.mode-stage::before,.wind,.phone-glow{display:none}
  .btn,.cta,.chip,.tab,.replay,.execute,.band-list li,.js-badge,.file-tab{border:1px solid ButtonText}
  .tab[aria-selected="true"]{outline:2px solid Highlight;outline-offset:-2px}
}
@media print{
  .nav,.hero-controls,.wind,.fake-cursor{display:none!important}
  body{background:#fff}
  section{padding-block:36px}
  .hero-panel,.band,.mode-stage{box-shadow:none;min-height:0}
  .rise,.wordmark span,.scroll-anim .rise{opacity:1;transform:none;filter:none}
  .scroll-progress{display:none}
}
.hero-panel.save-data::before{animation:none}
@media (prefers-reduced-motion:reduce){
  html{scroll-behavior:auto}
  *,*::before,*::after{animation-duration:.001s!important;transition-duration:.001s!important}
  .rise,.wordmark span,.scroll-anim .rise{opacity:1!important;transform:none!important;filter:none!important}
  .scroll-progress{display:none}
  .hero-panel::before{animation:none}
  /* static received end state: no cursor, no loop, editor stays */
  .hero-panel.is-playing .hero-line,
  .hero-panel.is-playing .hero-copy .lead,
  .hero-panel.is-playing .hero-ctas,
  .hero-panel.is-playing .microcopy{animation:none!important;opacity:1;transform:none;filter:none}
  .editor,.phone{animation:none!important}
  .demo.sim-on .bubble-in,.demo.sim-on .caption{opacity:1;transform:none}
  .fake-cursor,.notif,.caret,.spinner,.phone-glow{display:none!important}
  .ring,.ring-tag{opacity:1;transform:none}
  .wind{display:none}
  .hero-controls{display:none}
}
</style>
<script type="application/ld+json">
{"@context":"https://schema.org","@type":"SoftwareApplication","name":"WhatsGateway",
"applicationCategory":"DeveloperApplication","operatingSystem":"Self-hosted (PHP, MySQL, Node.js)",
"description":"A self-hosted WhatsApp REST API and dashboard. Pair your number once, then send, automate, and track messages from your own stack.",
"url":"https://whatsgateway.onrender.com/"}
</script>
<noscript><style>
  .hero-controls{display:none}
  .file-tab[data-endpoint="send"]{display:none}
  .tab-glow{display:none}
  .tab .tab-desc{max-height:none;opacity:1}
  .mode-panel,.mode-panel[hidden]{position:relative;opacity:1;transform:none;pointer-events:auto;display:block;margin-bottom:18px}
  .rise,.wordmark span{opacity:1;transform:none;filter:none}
</style></noscript>
</head>
<body>
<a class="skip" href="#main">Skip to content</a>
<div class="scroll-progress" id="scrollProgress" aria-hidden="true"></div>

<header class="nav" id="siteNav">
  <div class="nav-inner">
    <div class="pill">
      <a class="brand" href="#top" aria-label="WhatsGateway home">
        <img src="<?= e(base_url('assets/home/logo-128.webp')) ?>?v=1" alt="" aria-hidden="true" width="34" height="34" decoding="async" fetchpriority="high" />
        <span>WhatsGateway</span>
      </a>
    </div>
    <nav class="pill nav-links" aria-label="Primary">
      <a href="#modes">Modes</a>
      <a href="#ai">AI agent</a>
      <a href="#media">Media</a>
      <a href="#privacy">Privacy</a>
      <a href="#api">API</a>
      <!-- Auth CTA: logged in -> "Open dashboard", logged out -> "Login".
           In the real PHP homepage this is rendered server-side from the
           session; this static prototype checks the wg_logged_in flag. -->
      <?php if ($user !== null): ?><a class="cta" href="/dashboard">Open dashboard</a><?php else: ?><a class="cta" href="/login">Login</a><?php endif; ?>
    </nav>
  </div>
</header>

<main id="main" tabindex="-1">
<!-- ================= HERO ================= -->
<div class="wrap hero" id="top">
  <div class="hero-panel is-playing" id="heroPanel">
    <canvas class="wind" id="windCanvas" aria-hidden="true"></canvas>
    <div class="hero-grid">
      <div class="hero-copy">
        <h1>
          <span class="hero-line">Your WhatsApp.</span>
          <span class="hero-line">Your server.</span>
          <span class="hero-line accent">Your rules.</span>
        </h1>
        <p class="lead">WhatsGateway is a self-hosted WhatsApp API and dashboard — pair your number once, then send, automate, and track messages from your own stack.</p>
        <div class="hero-ctas">
          <a class="btn btn-primary" href="#deploy">
            <svg width="19" height="19" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 3 4.5 7.2v9.6L12 21l7.5-4.2V7.2L12 3Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M4.8 7.4 12 11.4l7.2-4M12 11.4V21" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/></svg>
            Deploy with Docker
            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 5v14m-6-6 6 6 6-6" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
          </a>
          <a class="btn btn-ghost" href="/docs">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M5 4.5A1.5 1.5 0 0 1 6.5 3H19v15H6.7A1.7 1.7 0 0 0 5 19.7V4.5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M5 19.5A1.5 1.5 0 0 1 6.5 18H19v3H6.5A1.5 1.5 0 0 1 5 19.5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/></svg>
            Docs
            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M5 12h14m-6-6 6 6-6 6" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
          </a>
        </div>
        <p class="microcopy">
          <span><i aria-hidden="true"></i>Self-hosted</span>
          <span><i aria-hidden="true"></i>PHP + MySQL dashboard</span>
          <span><i aria-hidden="true"></i>Node / Baileys engine</span>
          <span><i aria-hidden="true"></i>No per-message fees</span>
        </p>
      </div>

      <div class="demo" id="demo">
        <p class="sr-only">Animated demo with two switchable endpoint files: send.php, the native flat REST endpoint, and messages.php, the Meta Cloud drop-in endpoint. Either one sends the same OTP, which is received in a WhatsApp chat as an incoming message from WhatsGateway. Use the Pause button to stop the animation.</p>
        <p class="sr-only" id="endpointStatus" aria-live="polite"></p>
        <div class="demo-stack" id="demoStack">
          <div class="phone-glow" aria-hidden="true"></div>
          <div class="editor" id="editorCard">
            <div class="editor-bar">
              <div class="file-tabs" role="group" aria-label="Choose an endpoint file">
                <button class="file-tab" type="button" data-endpoint="send" aria-pressed="false" tabindex="-1" aria-label="send.php — native flat REST endpoint"><span class="js-badge" aria-hidden="true">PHP</span><span class="file-name">send.php</span><span class="file-kind" aria-hidden="true">flat</span></button>
                <button class="file-tab" type="button" data-endpoint="messages" aria-pressed="true" aria-label="messages.php — Meta Cloud drop-in endpoint"><span class="js-badge" aria-hidden="true">PHP</span><span class="file-name">messages.php</span><span class="file-kind" aria-hidden="true">Meta</span></button>
              </div>
              <span class="execute-wrap">
                <button class="execute" id="executeBtn" type="button" aria-label="Execute the messages.php demo">
                  <span class="exec-icon" aria-hidden="true">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="currentColor"><path d="M7 4.5v15l13-7.5-13-7.5Z"/></svg>
                    <span class="spinner"></span>
                  </span>
                  <span class="exec-labels" aria-hidden="true">
                    <span class="label-run">Send test</span>
                    <span class="label-sending">Sending…</span>
                  </span>
                </button>
                <span class="ring" id="execRing" aria-hidden="true"></span>
                <span class="ring-tag" id="execTag" aria-hidden="true">Press send</span>
              </span>
            </div>
            <pre class="code" id="codeEl" aria-hidden="true"><span class="code-line" data-line="1"><span><span class="tok-c">// Meta Cloud drop-in — same payload</span></span></span><span class="code-line" data-line="2"><span><span class="tok-k">const</span> <span class="tok-v">res</span> <span class="tok-p">=</span> <span class="tok-k">await</span> <span class="tok-f">fetch</span><span class="tok-p">(</span></span></span><span class="code-line" data-line="3"><span>  <span class="tok-s">"https://whatsgateway.onrender.com"</span> <span class="tok-p">+</span></span></span><span class="code-line" data-line="4"><span>  <span class="tok-s">"/api/messages.php"</span><span class="tok-p">,</span> <span class="tok-p">{</span></span></span><span class="code-line" data-line="5"><span>  <span class="tok-v">method</span><span class="tok-p">:</span> <span class="tok-s">"POST"</span><span class="tok-p">,</span></span></span><span class="code-line" data-line="6"><span>  <span class="tok-v">headers</span><span class="tok-p">: {</span></span></span><span class="code-line" data-line="7"><span>    <span class="tok-s">"Authorization"</span><span class="tok-p">:</span></span></span><span class="code-line" data-line="8"><span>      <span class="tok-s">"Bearer wa_live_xxxx"</span><span class="tok-p">,</span></span></span><span class="code-line" data-line="9"><span>    <span class="tok-s">"Content-Type"</span><span class="tok-p">:</span> <span class="tok-s">"application/json"</span></span></span><span class="code-line" data-line="10"><span>  <span class="tok-p">},</span></span></span><span class="code-line" data-line="11"><span>  <span class="tok-v">body</span><span class="tok-p">:</span> <span class="tok-v">JSON</span><span class="tok-p">.</span><span class="tok-f">stringify</span><span class="tok-p">({</span></span></span><span class="code-line" data-line="12"><span>    <span class="tok-v">messaging_product</span><span class="tok-p">:</span> <span class="tok-s">"whatsapp"</span><span class="tok-p">,</span></span></span><span class="code-line" data-line="13"><span>    <span class="tok-v">to</span><span class="tok-p">:</span> <span class="tok-s">"919876543210"</span><span class="tok-p">,</span> <span class="tok-v">type</span><span class="tok-p">:</span> <span class="tok-s">"text"</span><span class="tok-p">,</span></span></span><span class="code-line" data-line="14"><span>    <span class="tok-v">text</span><span class="tok-p">: {</span> <span class="tok-v">body</span><span class="tok-p">:</span> <span class="tok-s">"Your OTP is 482913"</span> <span class="tok-p">}</span></span></span><span class="code-line" data-line="15"><span>  <span class="tok-p">})</span></span></span><span class="code-line" data-line="16"><span><span class="tok-p">});</span></span></span></pre>
            <div class="terminal" aria-hidden="true">
              <span class="term-line show" data-term="0"><span class="term-dot"></span><span class="term-text">$ fetch → POST /api/messages.php</span></span>
              <span class="term-line show" data-term="1"><span class="term-dot"></span><span class="term-text"><b>200 OK</b> · queued</span></span>
              <span class="term-line show" data-term="2"><span class="term-dot"></span><span class="term-text">delivered · received on WhatsApp</span></span>
            </div>
          </div>

          <div class="phone" role="img" aria-label="Phone chat showing the incoming message “Your OTP is 482913” received from WhatsGateway">
            <div class="phone-screen" aria-hidden="true">
              <span class="notch"></span>
              <div class="statusbar"><span>9:41</span>
                <span class="status-icons">
                  <svg width="15" height="10" viewBox="0 0 16 11" fill="currentColor"><rect x="0" y="7" width="3" height="4" rx="1"/><rect x="4.5" y="5" width="3" height="6" rx="1"/><rect x="9" y="2.5" width="3" height="8.5" rx="1"/><rect x="13" y="0" width="3" height="11" rx="1" opacity=".45"/></svg>
                  <svg width="22" height="10" viewBox="0 0 25 12" fill="none"><rect x=".7" y=".7" width="20" height="10.6" rx="3" stroke="currentColor" opacity=".5"/><rect x="2.2" y="2.2" width="14" height="7.6" rx="1.6" fill="currentColor"/><path d="M23.4 4v4a2.2 2.2 0 0 0 0-4Z" fill="currentColor" opacity=".5"/></svg>
                </span>
              </div>
              <div class="chat-head">
                <img class="avatar" src="<?= e(base_url('assets/home/logo-128.webp')) ?>?v=1" alt="" aria-hidden="true" width="26" height="26" decoding="async" />
                <span class="chat-who">
                  <span class="chat-name">WhatsGateway</span>
                  <span class="chat-online"><i aria-hidden="true"></i>online</span>
                </span>
              </div>
              <div class="notif" id="notif">
                <img src="<?= e(base_url('assets/home/logo-128.webp')) ?>?v=1" alt="" aria-hidden="true" width="28" height="28" decoding="async" />
                <span class="notif-main">
                  <span class="notif-top"><b>WhatsGateway</b><span class="notif-time">now</span></span>
                  <span class="notif-text">Your OTP is 482913</span>
                </span>
              </div>
              <div class="chat-body">
                <span class="day">Today</span>
                <span class="enc">Messages are end-to-end encrypted</span>
                <div class="bubble bubble-in" id="msgBubble">Your OTP is 482913
                  <span class="b-time">9:41 AM</span>
                </div>
              </div>
              <div class="chat-input">
                <span class="input-pill">
                  <svg width="17" height="17" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="1.8"/><circle cx="9" cy="10" r="1.25" fill="currentColor"/><circle cx="15" cy="10" r="1.25" fill="currentColor"/><path d="M8.2 14.2a5 5 0 0 0 7.6 0" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                  <span class="input-text">Message</span>
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none"><path d="m20.5 12.6-8.6 8.6a5.5 5.5 0 0 1-7.8-7.8l8.6-8.6a3.7 3.7 0 0 1 5.2 5.2l-8.5 8.5a1.85 1.85 0 0 1-2.6-2.6l7.6-7.6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                </span>
                <span class="send-fab">
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="#fff"><path d="M3.4 20.4 21.8 12 3.4 3.6l-.01 6.53L14 12 3.39 13.87l.01 6.53Z"/></svg>
                </span>
              </div>
            </div>
          </div>

          <div class="fake-cursor" id="fakeCursor" aria-hidden="true">
            <svg width="30" height="30" viewBox="0 0 24 24"><path d="M5 3l14 8.5-6.2 1.2L9.5 19 5 3Z" fill="#fff" stroke="#0B2233" stroke-width="1.7" stroke-linejoin="round"/></svg>
          </div>
        </div>
        <div class="caption-row">
          <p class="caption" id="demoCaption"><b>Meta payload, unchanged.</b>&nbsp;Received on WhatsApp.</p>
        </div>
      </div>
    </div>

    <div class="hero-controls">
      <button class="replay" id="pauseBtn" type="button" aria-pressed="false" aria-label="Pause demo animation">
        <svg class="icon-pause" width="13" height="13" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><rect x="5" y="4" width="5" height="16" rx="1.5"/><rect x="14" y="4" width="5" height="16" rx="1.5"/></svg>
        <svg class="icon-play" width="13" height="13" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M7 4.5v15l13-7.5-13-7.5Z"/></svg>
        <span class="pause-label">Pause</span></button>
      <button class="replay" id="replay" type="button">
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M3 12a9 9 0 1 0 2.6-6.4M3 4v5h5" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
        Play again</button>
    </div>
  </div>
</div>

<!-- ================= HOW IT WORKS ================= -->
<section id="how">
  <div class="wrap">
    <div class="section-head">
      <h2 class="rise">Live in three steps.</h2>
      <p class="lead rise rise-d1">No BSP contract, no per-message invoice. If you can run a PHP app and a Node process, you can run your own WhatsApp gateway.</p>
    </div>
    <ol class="steps">
      <li class="step rise">
        <span class="step-num">First</span>
        <h3>Pair your number</h3>
        <p>Connect your WhatsApp number once in the dashboard. The session lives on your server, under your keys.</p>
      </li>
      <li class="step rise rise-d1">
        <span class="step-num">Then</span>
        <h3>Create a scoped key</h3>
        <p>Pick what the key may do — send, read, contacts — and cap it with per-minute, per-hour, and per-day limits.</p>
      </li>
      <li class="step rise rise-d2">
        <span class="step-num">Finally</span>
        <h3>Send from your stack</h3>
        <p>One REST call from your app. Messages leave through a paced queue and are tracked until delivered and read.</p>
      </li>
    </ol>
  </div>
</section>

<!-- ================= MODES ================= -->
<section id="modes" class="section-tight">
  <div class="wrap split">
    <div>
      <h2 class="rise">API, chatbot, or webhooks?</h2>
      <div class="tabs" role="tablist" aria-label="WhatsGateway modes" aria-orientation="vertical">
        <div class="tab-glow" id="tabGlow" aria-hidden="true"></div>
        <button class="tab rise" role="tab" id="tab-api" aria-controls="panel-api" aria-selected="true" type="button">
          <span class="tab-title">API keys</span>
          <span class="tab-desc">Scoped keys with per-minute, per-hour, and per-day limits. Send from your app with one REST call.</span>
        </button>
        <button class="tab rise" role="tab" id="tab-chatbot" aria-controls="panel-chatbot" aria-selected="false" tabindex="-1" type="button">
          <span class="tab-title">AI chatbot</span>
          <span class="tab-desc">An agent that answers on your number — dual-tier memory, function calling, your model (Gemini, Groq, OpenRouter), guest screening for everyone else.</span>
        </button>
        <button class="tab rise" role="tab" id="tab-webhooks" aria-controls="panel-webhooks" aria-selected="false" tabindex="-1" type="button">
          <span class="tab-title">Webhooks</span>
          <span class="tab-desc">Signed events for sent, delivered, and failed — pushed to your endpoint the moment they happen.</span>
        </button>
      </div>
    </div>
    <div class="mode-stage rise" data-anim="right">
      <div class="mode-panels" id="modePanels">
        <div class="mode-panel active" role="tabpanel" id="panel-api" aria-labelledby="tab-api">
          <a class="mode-shot" href="<?= e(base_url('assets/home/shot-api-1200.webp')) ?>?v=1" target="_blank" rel="noopener" aria-label="Open larger screenshot: Create API Key dialog"><img src="<?= e(base_url('assets/home/shot-api-1200.webp')) ?>?v=1" srcset="<?= e(base_url('assets/home/shot-api-800.webp')) ?>?v=1 800w, <?= e(base_url('assets/home/shot-api-1200.webp')) ?>?v=1 1200w" sizes="(max-width: 68rem) 92vw, 720px" width="1200" height="750" loading="lazy" decoding="async" alt="Create API Key dialog with rate-limit presets, scopes for send, read, live chat and contacts, and an IP allowlist" loading="lazy" />
          <span class="mode-tag">Scoped keys · rate limits · IP allowlist</span></a>
        </div>
        <div class="mode-panel" role="tabpanel" id="panel-chatbot" aria-labelledby="tab-chatbot" hidden>
          <a class="mode-shot" href="<?= e(base_url('assets/home/shot-ai-1200.webp')) ?>?v=1" target="_blank" rel="noopener" aria-label="Open larger screenshot: AI assistant settings"><img src="<?= e(base_url('assets/home/shot-ai-1200.webp')) ?>?v=1" srcset="<?= e(base_url('assets/home/shot-ai-800.webp')) ?>?v=1 800w, <?= e(base_url('assets/home/shot-ai-1200.webp')) ?>?v=1 1200w" sizes="(max-width: 68rem) 92vw, 720px" width="1200" height="750" loading="lazy" decoding="async" alt="AI assistant settings with instructions, guest screening policy, and model controls" loading="lazy" fetchpriority="low" />
          <span class="mode-tag">Your instructions · your model</span></a>
        </div>
        <div class="mode-panel" role="tabpanel" id="panel-webhooks" aria-labelledby="tab-webhooks" hidden>
          <a class="mode-shot" href="<?= e(base_url('assets/home/shot-webhooks-1200.webp')) ?>?v=1" target="_blank" rel="noopener" aria-label="Open larger screenshot: Webhook configuration"><img src="<?= e(base_url('assets/home/shot-webhooks-1200.webp')) ?>?v=1" srcset="<?= e(base_url('assets/home/shot-webhooks-800.webp')) ?>?v=1 800w, <?= e(base_url('assets/home/shot-webhooks-1200.webp')) ?>?v=1 1200w" sizes="(max-width: 68rem) 92vw, 720px" width="1200" height="750" loading="lazy" decoding="async" alt="Webhook endpoint configuration with an HMAC signing secret and payload preview" loading="lazy" fetchpriority="low" />
          <span class="mode-tag">HMAC-signed · sent / delivered / failed</span></a>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- ================= AI AGENT ================= -->
<section id="ai" class="section-tight">
  <div class="wrap">
    <div class="agent-head">
      <h2 class="rise">An AI agent, not just a chatbot.</h2>
      <p class="lead rise rise-d1">Watch one email get sent from your business number — each feature lights up as it does its part.</p>
    </div>

    <div class="agent-layout">
      <div class="rise">
        <ol class="ag-features" id="agFeatures" aria-label="Agent features — tap one to jump to that moment">
          <li data-feature="1"><button type="button" class="ag-feature" data-jump="1">
            <span class="ag-f-dot" aria-hidden="true"><svg width="12" height="12" viewBox="0 0 24 24" fill="none"><path d="m4.5 12.5 5 5 10-11" stroke="currentColor" stroke-width="3.4" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
            <span><span class="ag-f-title">Memory</span>
            <span class="ag-f-desc">Greets you on your business number and holds the context of this chat — the 5 PM meeting, the recipient, the ask.</span></span>
          </button></li>
          <li data-feature="2"><button type="button" class="ag-feature" data-jump="2">
            <span class="ag-f-dot" aria-hidden="true"><svg width="12" height="12" viewBox="0 0 24 24" fill="none"><path d="m4.5 12.5 5 5 10-11" stroke="currentColor" stroke-width="3.4" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
            <span><span class="ag-f-title">Tools</span>
            <span class="ag-f-desc">Checks its access before promising anything. Email tool available — so it can actually send, not just talk.</span></span>
          </button></li>
          <li data-feature="3"><button type="button" class="ag-feature" data-jump="3">
            <span class="ag-f-dot" aria-hidden="true"><svg width="12" height="12" viewBox="0 0 24 24" fill="none"><path d="m4.5 12.5 5 5 10-11" stroke="currentColor" stroke-width="3.4" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
            <span><span class="ag-f-title">Approval</span>
            <span class="ag-f-desc">The email is drafted, not sent. Nothing leaves until you tap Approve — try it.</span></span>
          </button></li>
          <li data-feature="4"><button type="button" class="ag-feature" data-jump="4">
            <span class="ag-f-dot" aria-hidden="true"><svg width="12" height="12" viewBox="0 0 24 24" fill="none"><path d="m4.5 12.5 5 5 10-11" stroke="currentColor" stroke-width="3.4" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
            <span><span class="ag-f-title">Multi-model</span>
            <span class="ag-f-desc">Gemini drafted this one. Groq and OpenRouter stand by on your own keys if one goes down.</span></span>
          </button></li>
          <li data-feature="5"><button type="button" class="ag-feature" data-jump="5">
            <span class="ag-f-dot" aria-hidden="true"><svg width="12" height="12" viewBox="0 0 24 24" fill="none"><path d="m4.5 12.5 5 5 10-11" stroke="currentColor" stroke-width="3.4" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
            <span><span class="ag-f-title">Guardrails</span>
            <span class="ag-f-desc">Sending waits for a person, and the confirmation lands back in this same chat. Turn approval off per task when you trust it.</span></span>
          </button></li>
        </ol>
        <div class="agent-controls">
          <button class="agent-btn" id="agPause" type="button" aria-pressed="false">
            <svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><rect x="5" y="4" width="5" height="16" rx="1.4"/><rect x="14" y="4" width="5" height="16" rx="1.4"/></svg>
            <span id="agPauseLabel">Pause</span>
          </button>
          <button class="agent-btn" id="agReplay" type="button">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4.5 9a8 8 0 1 1-1 6" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"/><path d="M4 4v5h5" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
            Play again
          </button>
        </div>
      </div>

      <div class="agent-chat rise rise-d1" id="agentSim">
        <p class="sr-only">Simulation: on your business number, the bot greets you and you ask it to email example@example.com that the 5 PM meeting will be rescheduled. The bot checks its tool access, drafts the email and waits for approval, then sends it and confirms in the chat. Use the Pause button to stop the animation.</p>
        <div class="ag-chat-head">
          <img src="<?= e(base_url('assets/home/logo-128.webp')) ?>?v=1" alt="" aria-hidden="true" width="40" height="40" decoding="async" loading="lazy" />
          <span>
            <b>Your Business Number</b>
            <span class="ag-presence" id="agPresence">online</span>
          </span>
        </div>
        <div class="ag-chat-body" id="agChatBody">
          <span class="ag-day">Today</span>
          <div class="ag-bubble ag-in" data-ag="greet">
            Hii, How may I help you?
            <span class="ag-meta">10:42 AM</span>
          </div>
          <div class="ag-bubble ag-out" data-ag="ask">
            Send an email to example@example.com about our meeting that was scheduled at 5 PM — it will be rescheduled.
            <span class="ag-meta">10:42 AM
              <svg class="ag-ticks read" width="16" height="11" viewBox="0 0 18 12" fill="none" aria-hidden="true"><path d="m1 7.5 3.5 3.5L11 4.5M7.5 11 11 7.5 17.5 1" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
            </span>
          </div>
          <div class="ag-typing" data-ag="typing" aria-hidden="true">
            <i style="--i:0"></i><i style="--i:1"></i><i style="--i:2"></i>
          </div>
          <div class="ag-tool ready" data-ag="tool" id="agTool">
            <span class="ag-tool-spin" aria-hidden="true"></span>
            <span class="ag-tool-check" aria-hidden="true"><svg width="11" height="11" viewBox="0 0 24 24" fill="none"><path d="m4.5 12.5 5 5 10-11" stroke="currentColor" stroke-width="3.6" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
            <span id="agToolText">Email tool available</span>
          </div>
          <div class="ag-email sent" data-ag="reply" id="agReply">
            <div class="ag-email-head">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5.5" width="18" height="13" rx="2.5" stroke="currentColor" stroke-width="2"/><path d="m4 7 8 6 8-6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
              Email draft
            </div>
            <div class="ag-email-rows">
              <p><span class="ag-k">To:</span> example@example.com</p>
              <p><span class="ag-k">Subject:</span> Meeting rescheduled</p>
              <span class="ag-email-body" id="agReplyText">Hi, our meeting scheduled today at 5 PM will be rescheduled. I'll confirm the new time shortly.</span>
            </div>
            <div class="ag-email-status" id="agDraftStatus">Sent · 10:43 AM</div>
          </div>
          <div class="ag-bubble ag-in" data-ag="confirm">
            Email sent to example@example.com ✓ Meeting reschedule informed.
            <span class="ag-meta">10:43 AM</span>
          </div>
        </div>
        <div class="ag-approve-bar" id="agApproveBar">
          <p>Send this email?</p>
          <button class="ag-edit" id="agEdit" type="button">Edit</button>
          <button class="ag-approve" id="agApprove" type="button">Approve</button>
        </div>
        <div class="ag-chat-input" id="agChatInput" aria-hidden="true">
          <span class="ag-input-pill">Message</span>
          <span class="ag-send-fab">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="#fff"><path d="M3.4 20.4 21.8 12 3.4 3.6l-.01 6.53L14 12 3.39 13.87l.01 6.53Z"/></svg>
          </span>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- ================= SAFETY ================= -->
<section id="safety" class="section-tight">
  <div class="wrap">
    <div class="section-head">
      <h2 class="rise">How do I keep my number safe?</h2>
      <p class="lead rise rise-d1">WhatsGateway is built to behave like a careful human, not a blast cannon. The guardrails are on by default — and every one of them is yours to tune.</p>
    </div>
    <ul class="rows">
      <li class="row rise">
        <h3>Humanised delivery</h3>
        <p>Messages leave through a paced queue with natural gaps between sends, so sending reads like a person typing — not a script firing.</p>
        <span class="chip">queue · paced</span>
      </li>
      <li class="row rise">
        <h3>Rate limits you set</h3>
        <p>Every API key carries its own per-minute, per-hour, and per-day caps. Pick a preset or write your own numbers.</p>
        <span class="chip">20/min · 300/hr</span>
      </li>
      <li class="row rise">
        <h3>Pause anything, instantly</h3>
        <p>One switch stops the queue or the chatbot. Nothing sends until you say so again.</p>
        <span class="chip">kill-switch</span>
      </li>
      <li class="row rise">
        <h3>Keys hashed at rest</h3>
        <p>API keys are stored as SHA-256 hashes, never in plain text — a leaked database backup still doesn't hand anyone a working key.</p>
        <span class="chip">SHA-256</span>
      </li>
      <li class="row rise">
        <h3>Signed events, filtered media</h3>
        <p>Webhooks are HMAC-signed so your endpoint can trust every event, and media URLs are SSRF-filtered before the server fetches anything.</p>
        <span class="chip">HMAC · SSRF-filtered</span>
      </li>
    </ul>
  </div>
</section>

<!-- ================= PRIVACY ================= -->
<section id="privacy" class="section-tight">
  <div class="wrap">
    <div class="band rise" data-anim="scale">
      <div class="band-card rise" data-anim="left">
        <h2>Where do my messages go?</h2>
        <p class="lead">Through your server, into your database, under your keys. WhatsGateway runs where you put it — a VPS, a home server, your own cloud — so conversations, contacts, and API keys never sit on someone else’s platform.</p>
        <ul class="band-list">
          <li class="rise">Your server</li>
          <li class="rise">Your database</li>
          <li class="rise">Your keys</li>
          <li class="rise">No per-message fees</li>
        </ul>
      </div>
    </div>
  </div>
</section>

<!-- ================= MEDIA + CONTACTS ================= -->
<section id="media" class="section-tight">
  <div class="wrap">
    <div class="section-head">
      <h2 class="rise">More than text.</h2>
      <p class="lead rise rise-d1">Send the files your customers actually ask for, keep your address book current for the assistant and your sends.</p>
    </div>
    <div class="duo">
      <article class="panel-card panel-media rise" data-anim="left">
        <h3>Rich media, up to 20&nbsp;MB</h3>
        <p>Invoices, catalogues, product videos, voice notes — attach them to a send, with captions where they help.</p>
        <div class="file-tiles" aria-label="Supported media types">
          <div class="file-tile"><b>PDF</b><span>documents &amp; invoices</span></div>
          <div class="file-tile"><b>IMG</b><span>photos &amp; catalogues</span></div>
          <div class="file-tile"><b>VID</b><span>product videos</span></div>
          <div class="file-tile"><b>PTT</b><span>voice notes</span></div>
        </div>
        <p class="panel-note">via URL · Base64 · multipart upload</p>
      </article>
      <article class="panel-card panel-contacts rise" data-anim="right">
        <h3>Contacts that stay current</h3>
        <p>Import your contacts once and keep them in sync — CSV, vCard, or Google Contacts — so the assistant and your API sends always use fresh details.</p>
        <div class="import-row" aria-label="Contact import sources">
          <span>CSV import</span><span>vCard import</span><span>Google Contacts sync</span>
        </div>
        <div class="livechat" aria-hidden="true">
          <span class="chat-meta">Assistant · on your number</span>
          <span class="chat-bubble chat-in">Hi, is my order shipped?</span>
          <span class="chat-bubble chat-out">Yes — it left this morning, tracking is on its way.</span>
        </div>
        <p class="panel-note">contacts · sync · templates</p>
      </article>
    </div>
  </div>
</section>

<!-- ================= API TABLE ================= -->
<section id="api" class="section-tight">
  <div class="wrap">
    <div class="section-head">
      <h2 class="rise">What can I call?</h2>
      <p class="lead rise rise-d1">Two endpoints, one sender — flat REST, or your Meta Cloud payload unchanged.</p>
    </div>
    <ul class="table">
      <li class="trow rise"><code><span class="verb">POST</span> /api/send.php</code><p>Standard send — flat REST payload for text and media.</p></li>
      <li class="trow rise"><code><span class="verb">POST</span> /api/messages.php</code><p>Meta Cloud alias — same sender, messaging_product payload unchanged.</p></li>
      <li class="trow rise"><code><span class="verb">POST</span> /v20.0/{PHONE_NUMBER_ID}/messages</code><p>Graph-style rewrite onto messages.php — only the base URL changes.</p></li>
    </ul>
    <p class="table-note rise">Authenticate with X-API-Key or Authorization: Bearer and your wa_live_ key. Full shapes are in the <a href="/docs">docs</a>.</p>
    <div class="sdk-strip rise" aria-label="Quickstart languages">
      <span class="sdk-label">Call it from anywhere — tap a language for a copy-ready template:</span>
      <button class="sdk-chip" type="button" data-sdk="curl" aria-haspopup="dialog">cURL</button><button class="sdk-chip" type="button" data-sdk="php" aria-haspopup="dialog">PHP</button><button class="sdk-chip" type="button" data-sdk="node" aria-haspopup="dialog">Node.js</button><button class="sdk-chip" type="button" data-sdk="python" aria-haspopup="dialog">Python</button><button class="sdk-chip" type="button" data-sdk="go" aria-haspopup="dialog">Go</button><button class="sdk-chip" type="button" data-sdk="java" aria-haspopup="dialog">Java</button>
      <span class="sdk-label">plain HTTP JSON, zero SDK lock-in</span>
    </div>

    <dialog class="sdk-dialog" id="sdkDialog" aria-labelledby="sdkDialogFile">
      <div class="sdk-dialog-card">
        <div class="sdk-dialog-head">
          <span class="sdk-file" id="sdkDialogFile">send-otp.sh</span>
          <span class="sdk-kind" id="sdkDialogKind">cURL</span>
          <button class="sdk-close" id="sdkClose" type="button" aria-label="Close code template">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"/></svg>
          </button>
        </div>
        <pre class="sdk-code" id="sdkCode" tabindex="0" aria-label="Code template — select all to copy manually"></pre>
        <div class="sdk-dialog-foot">
          <p>Swap <code>wa_live_xxxx</code> for your key from the dashboard, change the number, run it.</p>
          <button class="sdk-copy" id="sdkCopy" type="button">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="9" y="9" width="11" height="11" rx="2.5" stroke="currentColor" stroke-width="2.2"/><path d="M5 15V6a2 2 0 0 1 2-2h9" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg>
            <span id="sdkCopyLabel">Copy code</span>
          </button>
          <span class="sr-only" id="sdkCopyStatus" aria-live="polite"></span>
        </div>
      </div>
    </dialog>
  </div>
</section>

<!-- ================= USE CASES ================= -->
<section id="use-cases" class="section-tight">
  <div class="wrap">
    <div class="section-head">
      <h2 class="rise">What people send with it.</h2>
      <p class="lead rise rise-d1">The jobs a self-hosted number does best — high-value messages to people who already know you.</p>
    </div>
    <ul class="use-grid">
      <li class="use-card rise">
        <h3>OTP &amp; 2FA</h3>
        <p>Login codes on the channel people actually read, from your own server — no per-code invoice.</p>
        <span class="use-eg">"Your OTP is 482913"</span>
      </li>
      <li class="use-card rise rise-d1">
        <h3>E-commerce alerts</h3>
        <p>Order confirmed, shipped, out for delivery — triggered straight from your store's webhooks.</p>
        <span class="use-eg">order #1042 · shipped</span>
      </li>
      <li class="use-card rise rise-d2">
        <h3>Invoice PDFs</h3>
        <p>Bills, receipts, and statements as real PDF attachments, not links that expire.</p>
        <span class="use-eg">invoice-1042.pdf · 20 MB max</span>
      </li>
      <li class="use-card rise rise-d3">
        <h3>AI assistant</h3>
        <p>The personal assistant answers on your number around the clock, with memory and your own tools.</p>
        <span class="use-eg">agent → your tools</span>
      </li>
    </ul>
  </div>
</section>


<!-- ================= COMPARISON ================= -->
<section id="compare" class="section-tight">
  <div class="wrap">
    <div class="section-head">
      <h2 class="rise">How does WhatsGateway compare?</h2>
      <p class="lead rise rise-d1">Same WhatsApp reach, three very different bills — seven rounds, side by side.</p>
    </div>

    <div class="cmp-stage rise" id="cmpStage">
      <div class="cmp-top">
        <p class="cmp-label">The comparison, round by round</p>
        <button class="cmp-replay" type="button" data-cmp-replay aria-label="Replay the comparison from round 1">
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 5v6h6M4.6 11a8 8 0 1 1-.4 4" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
          Replay</button>
      </div>
      <div class="cmp-scenes">
      <article class="cmp-scene" data-scene="1" aria-label="Round 1 of 7: Per-message cost"><div class="cmp-scene-head"><h3>Per-message cost</h3><span class="cmp-round">ROUND 1 / 7</span></div><div class="cmp-cards"><div class="cmp-card cmp-card-wg"><span class="cmp-name">WhatsGateway</span><span class="cmp-sub">Your server, your number</span><div class="cmp-big">$0.00<small>per message, always</small></div><p>$0.00 — no per-message fee, ever. Your only bill is your own server.</p></div><div class="cmp-card"><span class="cmp-name">Meta Cloud API</span><span class="cmp-sub">Official, hosted by Meta</span><div class="cmp-big" id="cmpMetaAmt">$125–$500<small>estimated / month</small></div><p>Per-conversation charges, by category and country. Illustrative estimate — actual Meta pricing varies.</p></div><div class="cmp-card"><span class="cmp-name">SaaS brokers</span><span class="cmp-sub">Commercial middlemen</span><div class="cmp-big" id="cmpBspAmt">$125–$1,250<small>markup / month, + Meta fees</small></div><p>$0.005–$0.05 per message, on top of Meta fees.</p></div></div><div class="cmp-cost-row">
          <label for="cmpSlider">Messages / month</label>
          <input type="range" id="cmpSlider" min="0" max="1000" step="1" value="518" aria-valuetext="25,000 messages per month" />
          <output id="cmpMsgOut" for="cmpSlider">25,000</output>
          <span class="cmp-keep" id="cmpKeep">You keep up to $1,750/mo</span>
        </div><p class="cmp-caption"><span>Drag the slider — WhatsGateway stays at $0.00.</span></p></article>
<article class="cmp-scene" data-scene="2" aria-label="Round 2 of 7: Setup &amp; linking"><div class="cmp-scene-head"><h3>Setup &amp; linking</h3><span class="cmp-round">ROUND 2 / 7</span></div><div class="cmp-cards"><div class="cmp-card cmp-card-wg"><span class="cmp-name">WhatsGateway</span><span class="cmp-sub">Your server, your number</span><div class="cmp-big">Minutes</div><p>QR scan or 8-digit pairing code, in minutes.</p></div><div class="cmp-card"><span class="cmp-name">Meta Cloud API</span><span class="cmp-sub">Official, hosted by Meta</span><div class="cmp-big">DAYS</div><p>Meta Business Verification and number approval first.</p></div><div class="cmp-card"><span class="cmp-name">SaaS brokers</span><span class="cmp-sub">Commercial middlemen</span><div class="cmp-big">Contracts</div><p>Complex onboarding, contracts, template approval.</p></div></div><p class="cmp-caption"><span>No Business Manager. No verification queue. No template approval.</span></p></article>
<article class="cmp-scene" data-scene="3" aria-label="Round 3 of 7: Database &amp; session control"><div class="cmp-scene-head"><h3>Database &amp; session control</h3><span class="cmp-round">ROUND 3 / 7</span></div><div class="cmp-cards"><div class="cmp-card cmp-card-wg"><span class="cmp-name">WhatsGateway</span><span class="cmp-sub">Your server, your number</span><div class="cmp-big">Your server</div><p>Your server — sessions and messages stay with you.</p></div><div class="cmp-card"><span class="cmp-name">Meta Cloud API</span><span class="cmp-sub">Official, hosted by Meta</span><div class="cmp-big">Meta&rsquo;s cloud</div><p>Meta&rsquo;s cloud, under Meta&rsquo;s retention rules.</p></div><div class="cmp-card"><span class="cmp-name">SaaS brokers</span><span class="cmp-sub">Commercial middlemen</span><div class="cmp-big">Their platform</div><p>Vendor lock-in; your data on their platform.</p></div></div><p class="cmp-caption"><span>If your server is off, your data is simply off with it.</span></p></article>
<article class="cmp-scene" data-scene="4" aria-label="Round 4 of 7: Payload compatibility"><div class="cmp-scene-head"><h3>Payload compatibility</h3><span class="cmp-round">ROUND 4 / 7</span></div><div class="cmp-cards"><div class="cmp-card cmp-card-wg"><span class="cmp-name">WhatsGateway</span><span class="cmp-sub">Your server, your number</span><div class="cmp-code">{ "messaging_product": "whatsapp" }</div><span class="cmp-verdict-word">unchanged</span><p>Flat REST and Meta Cloud drop-in.</p></div><div class="cmp-card"><span class="cmp-name">Meta Cloud API</span><span class="cmp-sub">Official, hosted by Meta</span><div class="cmp-code">{ "messaging_product": "whatsapp" }</div><span class="cmp-verdict-word">Graph API only</span><p>Graph API payloads only.</p></div><div class="cmp-card"><span class="cmp-name">SaaS brokers</span><span class="cmp-sub">Commercial middlemen</span><div class="cmp-code">{ "messaging_product": "whatsapp" }</div><span class="cmp-verdict-word">rewrite required</span><p>Proprietary SDKs and payloads.</p></div></div><p class="cmp-caption"><span><code>POST /v20.0/{PHONE_NUMBER_ID}/messages</code> — only the base URL changes.</span></p></article>
<article class="cmp-scene" data-scene="5" aria-label="Round 5 of 7: Inbound webhooks"><div class="cmp-scene-head"><h3>Inbound webhooks</h3><span class="cmp-round">ROUND 5 / 7</span></div><div class="cmp-cards"><div class="cmp-card cmp-card-wg"><span class="cmp-name">WhatsGateway</span><span class="cmp-sub">Your server, your number</span><div class="cmp-big">HMAC-signed</div><p>HMAC-signed events to your endpoint.</p></div><div class="cmp-card"><span class="cmp-name">Meta Cloud API</span><span class="cmp-sub">Official, hosted by Meta</span><div class="cmp-big">hub signature</div><p>Hub signature verification.</p></div><div class="cmp-card"><span class="cmp-name">SaaS brokers</span><span class="cmp-sub">Commercial middlemen</span><div class="cmp-big">varies by plan</div><p>Varies by vendor and plan.</p></div></div><p class="cmp-caption"><span>Verify the signature, trust the event.</span></p></article>
<article class="cmp-scene" data-scene="6" aria-label="Round 6 of 7: Keyword chatbots"><div class="cmp-scene-head"><h3>Keyword chatbots</h3><span class="cmp-round">ROUND 6 / 7</span></div><div class="cmp-cards"><div class="cmp-card cmp-card-wg"><span class="cmp-name">WhatsGateway</span><span class="cmp-sub">Your server, your number</span><div class="cmp-mini-chat"><span class="in">price?</span><span class="out">Here&rsquo;s our price list</span></div><p>Built in — rules and AI replies on your number.</p></div><div class="cmp-card"><span class="cmp-name">Meta Cloud API</span><span class="cmp-sub">Official, hosted by Meta</span><div class="cmp-mini-chat"><span class="in">price?</span><span class="out muted">your own bot server</span></div><p>Bring your own external bot server.</p></div><div class="cmp-card"><span class="cmp-name">SaaS brokers</span><span class="cmp-sub">Commercial middlemen</span><div class="cmp-mini-chat"><span class="in">price?</span><span class="out">Here&rsquo;s our price list</span></div><p>Paid add-on, per seat or per bot.</p></div></div><p class="cmp-caption"><span>Keyword rules and AI replies on your own number.</span></p></article>
<article class="cmp-scene" data-scene="7" aria-label="Round 7 of 7: Google Contacts sync"><div class="cmp-scene-head"><h3>Google Contacts sync</h3><span class="cmp-round">ROUND 7 / 7</span></div><div class="cmp-cards"><div class="cmp-card cmp-card-wg"><span class="cmp-name">WhatsGateway</span><span class="cmp-sub">Your server, your number</span><div class="cmp-big">Built in</div><p>Built in — audiences stay current.</p></div><div class="cmp-card"><span class="cmp-name">Meta Cloud API</span><span class="cmp-sub">Official, hosted by Meta</span><div class="cmp-big">Not offered</div><p>Not offered.</p></div><div class="cmp-card"><span class="cmp-name">SaaS brokers</span><span class="cmp-sub">Commercial middlemen</span><div class="cmp-big">third-party tool</div><p>Third-party tool, if at all.</p></div></div><p class="cmp-caption"><span>Sync once; sends always use fresh contacts.</span></p></article>
      <article class="cmp-scene cmp-finale" data-scene="8" aria-label="Comparison finale">
        <p class="cmp-fin-kicker">Same messages. Three very different bills.</p>
        <h3>Seven rounds. One flat bill.</h3>
        <p>Your number, your server, your data — and no per-message markup in between.</p>
        <div class="cmp-fin-btns">
          <button class="cmp-replay" type="button" data-cmp-replay>Back to round 1</button>
          <a class="cmp-fin-docs" href="/docs">Read the Docs</a>
        </div>
      </article>
      </div>
      <div class="cmp-progress" aria-hidden="true"><span id="cmpProgressBar"></span></div>
      <p class="cmp-status" id="cmpStatus">1 / 7 · Cost</p>
      <div class="cmp-tabs" role="group" aria-label="Comparison rounds">
        <button class="cmp-tab" type="button" data-cmp-tab="1" aria-current="true"><span class="n">01</span>Cost</button><button class="cmp-tab" type="button" data-cmp-tab="2" aria-current="false"><span class="n">02</span>Setup</button><button class="cmp-tab" type="button" data-cmp-tab="3" aria-current="false"><span class="n">03</span>Your data</button><button class="cmp-tab" type="button" data-cmp-tab="4" aria-current="false"><span class="n">04</span>Payload</button><button class="cmp-tab" type="button" data-cmp-tab="5" aria-current="false"><span class="n">05</span>Webhooks</button><button class="cmp-tab" type="button" data-cmp-tab="6" aria-current="false"><span class="n">06</span>Chatbot</button><button class="cmp-tab" type="button" data-cmp-tab="7" aria-current="false"><span class="n">07</span>Contacts</button>
      </div>
      <p class="sr-only" id="cmpLive" aria-live="polite"></p>
    </div>

    <div class="sr-only"><table>
      <caption>Comparison of WhatsGateway, Meta WhatsApp Cloud API, and commercial SaaS brokers</caption>
      <thead><tr><th scope="col">Feature</th><th scope="col">WhatsGateway — Your server, your number</th><th scope="col">Meta Cloud API — Official, hosted by Meta</th><th scope="col">SaaS brokers — Commercial middlemen</th></tr></thead>
      <tbody>
        <tr><th scope="row">Per-message markup</th><td>$0.00 — no per-message fee, ever</td><td>Per-conversation charges, by category and country</td><td>$0.005–$0.05 per message, on top of Meta fees</td></tr>
        <tr><th scope="row">Setup &amp; linking</th><td>QR scan or 8-digit pairing code, in minutes</td><td>Meta Business Verification and number approval</td><td>Complex onboarding, contracts, template approval</td></tr>
        <tr><th scope="row">Database &amp; session control</th><td>Your server — sessions and messages stay with you</td><td>Meta&rsquo;s cloud, under Meta&rsquo;s retention rules</td><td>Vendor lock-in; your data on their platform</td></tr>
        <tr><th scope="row">Payload compatibility</th><td>Flat REST and Meta Cloud drop-in</td><td>Graph API payloads only</td><td>Proprietary SDKs and payloads</td></tr>
        <tr><th scope="row">Inbound webhooks</th><td>HMAC-signed events to your endpoint</td><td>Hub signature verification</td><td>Varies by vendor and plan</td></tr>
        <tr><th scope="row">Keyword chatbots</th><td>Built in — rules and AI replies on your number</td><td>Bring your own external bot server</td><td>Paid add-on, per seat or per bot</td></tr>
        <tr><th scope="row">Google Contacts sync</th><td>Built in — audiences stay current</td><td>Not offered</td><td>Third-party tool, if at all</td></tr>
      </tbody>
    </table></div>
    <p class="cmp-note rise">WhatsGateway is not the official API — it runs your own number from your own server, which is exactly why there is no markup and no middleman holding your conversations.</p>
  </div>
</section>

<!-- ================= FAQ ================= -->
<section id="faq" class="section-tight">
  <div class="wrap">
    <div class="section-head">
      <h2 class="rise">Questions, answered straight.</h2>
      <p class="lead rise rise-d1">The things people ask before they pair a number — bans, keys, hardware, and how the Meta drop-in actually works.</p>
    </div>
    <div class="faq">
      <details class="rise">
        <summary>Will my number get banned?<span class="faq-icon" aria-hidden="true"><svg width="14" height="14" viewBox="0 0 24 24" fill="none"><path d="M12 5v14M5 12h14" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg></span></summary>
        <div class="faq-a"><p>No tool can promise that, and you should distrust one that does. WhatsGateway lowers the risk the honest way: sends are paced through a queue (<code>SEND_DELAY_MS</code>, 2500&nbsp;ms by default), typing presence is shown before a message lands, and per-key rate limits keep volume human. The rest is on you — message people who opted in and expect to hear from you.</p></div>
      </details>
      <details class="rise">
        <summary>Where are my session keys stored?<span class="faq-icon" aria-hidden="true"><svg width="14" height="14" viewBox="0 0 24 24" fill="none"><path d="M12 5v14M5 12h14" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg></span></summary>
        <div class="faq-a"><p>On your server, nowhere else. Pairing sessions live locally under <code>whatsapp-api-data/sessions/</code>, and your keys, contacts, and message log sit in your own MySQL or TiDB database. There is no WhatsGateway cloud holding a copy — if your server is off, your data is simply off with it.</p></div>
      </details>
      <details class="rise">
        <summary>What hardware do I need?<span class="faq-icon" aria-hidden="true"><svg width="14" height="14" viewBox="0 0 24 24" fill="none"><path d="M12 5v14M5 12h14" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg></span></summary>
        <div class="faq-a"><p>Very little: a <strong>1&nbsp;vCPU / 1&nbsp;GB RAM</strong> VPS — roughly $4–5 a month — comfortably runs the PHP dashboard, MySQL, and the Node engine for a connected number. Scale the box up only if you add numbers or heavy message volume.</p></div>
      </details>
      <details class="rise">
        <summary>Do I need Meta Business verification?<span class="faq-icon" aria-hidden="true"><svg width="14" height="14" viewBox="0 0 24 24" fill="none"><path d="M12 5v14M5 12h14" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg></span></summary>
        <div class="faq-a"><p>No. You pair your existing WhatsApp number by QR scan or 8-digit pairing code — no Business Manager, no verification queue, no template approval. That also means no official-API protections: it is your number, run responsibly.</p></div>
      </details>
      <details class="rise">
        <summary>How does the Meta Cloud drop-in work?<span class="faq-icon" aria-hidden="true"><svg width="14" height="14" viewBox="0 0 24 24" fill="none"><path d="M12 5v14M5 12h14" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg></span></summary>
        <div class="faq-a"><p>Point your existing code at your server instead of Meta’s: keep the <code>messaging_product</code> payload exactly as-is, POST it to <code>/v20.0/{PHONE_NUMBER_ID}/messages</code> (or <code>/api/messages.php</code>), and swap the access token for your <code>Authorization: Bearer wa_live_…</code> key. Prefer something simpler? <code>/api/send.php</code> takes a flat REST payload.</p></div>
      </details>
    </div>
  </div>
</section>

<!-- ================= FINAL CTA ================= -->
<section id="deploy" class="section-tight">
  <div class="wrap">
    <div class="final-panel rise" data-anim="scale">
      <div>
        <h2 class="rise">Ready when your queue is.</h2>
        <p class="lead rise rise-d1">Pair a number, create a key, send your first message — most people are through in a few minutes.</p>
        <div class="hero-ctas rise rise-d2">
          <a class="btn btn-primary" href="/docs">Docs
            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M5 12h14m-6-6 6 6-6 6" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
          </a>
          <a class="btn btn-ghost" href="https://github.com/navneetyadav-code/WhatsGateway">View on GitHub</a>
        </div>
        <div class="docker-box rise rise-d3">
          <div class="docker-bar">
            <span>deploy · docker compose</span>
            <button class="copy-btn" id="copyDocker" type="button" aria-label="Copy Docker quick-start commands">
              <svg width="15" height="15" viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="9" y="9" width="12" height="12" rx="2.5" stroke="currentColor" stroke-width="2"/><path d="M5 15H4.5A2.5 2.5 0 0 1 2 12.5v-8A2.5 2.5 0 0 1 4.5 2h8A2.5 2.5 0 0 1 15 4.5V5" stroke="currentColor" stroke-width="2"/></svg>
              <span id="copyDockerLabel">Copy</span>
            </button>
          </div>
          <pre id="dockerCmd"><span class="tok-prompt">$</span> git clone https://github.com/navneetyadav-code/WhatsGateway.git
<span class="tok-prompt">$</span> cd WhatsGateway &amp;&amp; docker compose up -d</pre>
        </div>
        <p class="docker-note rise rise-d3">PHP dashboard, Node engine, and MySQL — up in one command, on a 1&nbsp;vCPU / 1&nbsp;GB box.</p>
      </div>
    </div>
  </div>
</section>
</main>

<footer>
  <div class="wrap">
    <div class="wordmark" id="wordmark" role="img" aria-label="WhatsGateway">WhatsGateway<span class="dot">.</span></div>
    <div class="foot-row rise">
      <a href="/dashboard">Dashboard</a>
      <a href="/login">Login</a>
      <a href="https://github.com/navneetyadav-code/WhatsGateway">GitHub</a>
      <a href="#how">How it works</a>
      <a href="#modes">Modes</a>
      <a href="#ai">AI agent</a>
      <a href="#media">Media</a>
      <a href="#privacy">Privacy</a>
      <a href="#api">API</a>
      <a href="#compare">Compare</a>
      <a href="#faq">FAQ</a>
      <a href="/docs">Docs</a>
    </div>
    <div class="foot-emails rise rise-d1">
      <a href="mailto:info.assistgroupofficial@gmail.com"><span class="mail-label">Support</span>info.assistgroupofficial@gmail.com</a>
      <a href="mailto:navneetyadav.me@gmail.com"><span class="mail-label">Contact</span>navneetyadav.me@gmail.com</a>
    </div>
    <p class="foot-note rise rise-d1">© 2026 WhatsGateway. An independent, self-hosted project — not affiliated with, endorsed by, or connected to WhatsApp or Meta. Use it with numbers and audiences who expect to hear from you.</p>
  </div>
</footer>

<script>
(function(){
  "use strict";
  var reduced = window.matchMedia("(prefers-reduced-motion: reduce)").matches;

  /* ---------- hero: one-shot staged sequence + ambient wind ---------- */
  var heroPanel = document.getElementById("heroPanel"),
      replayBtn = document.getElementById("replay");
  if (navigator.connection && navigator.connection.saveData){
    heroPanel.classList.add("save-data");
  }

  /* ---------- looping code-to-phone simulation ----------
     code types -> cursor glides in and clicks Execute -> terminal
     renders -> message arrives on the phone -> editor leaves,
     phone takes the stage -> repeat. Pauses off-screen / hidden. */
  (function simulate(){
    var demo = document.getElementById("demo"),
        stack = document.getElementById("demoStack"),
        editor = document.getElementById("editorCard"),
        codeEl = document.getElementById("codeEl"),
        execBtn = document.getElementById("executeBtn"),
        ring = document.getElementById("execRing"),
        tag = document.getElementById("execTag"),
        cursor = document.getElementById("fakeCursor"),
        bubble = document.getElementById("msgBubble"),
        notif = document.getElementById("notif"),
        caption = document.getElementById("demoCaption"),
        terminal = demo.querySelector(".terminal"),
        termLines = Array.prototype.slice.call(demo.querySelectorAll(".term-line")),
        fileTabs = Array.prototype.slice.call(demo.querySelectorAll(".file-tab")),
        endpointStatus = document.getElementById("endpointStatus"),
        pauseBtn = document.getElementById("pauseBtn");

    /* Two endpoint files, one sender: send.php takes a flat REST
       payload, messages.php takes the Meta Cloud payload unchanged
       (the Graph-style /v20.0/... rewrite lands on the same file).
       Switching tabs retypes that file and replays the send. */
    var FILES = {
      send: {
        status: "Showing send.php — the native flat REST endpoint.",
        caption: "<b>Flat REST payload.</b>&nbsp;Received on WhatsApp.",
        term: ["$ fetch \u2192 POST /api/send.php",
               "<b>200 OK</b> \u00b7 queued",
               "delivered \u00b7 received on WhatsApp"],
        lines: [
          [["// Native endpoint \u2014 flat REST payload","tok-c"]],
          [["const","tok-k"],[" ",""],["res","tok-v"],[" = ","tok-p"],["await","tok-k"],[" ",""],["fetch","tok-f"],["(","tok-p"]],
          [["  ",""],["\"https://whatsgateway.onrender.com\"","tok-s"],[" +","tok-p"]],
          [["  ",""],["\"/api/send.php\"","tok-s"],[", {","tok-p"]],
          [["  ",""],["method","tok-v"],[": ","tok-p"],["\"POST\"","tok-s"],[",","tok-p"]],
          [["  ",""],["headers","tok-v"],[": {","tok-p"]],
          [["    ",""],["\"X-API-Key\"","tok-s"],[":","tok-p"]],
          [["      ",""],["\"wa_live_xxxx\"","tok-s"],[",","tok-p"]],
          [["    ",""],["\"Content-Type\"","tok-s"],[": ","tok-p"],["\"application/json\"","tok-s"]],
          [["  ",""],["},","tok-p"]],
          [["  ",""],["body","tok-v"],[": ","tok-p"],["JSON","tok-v"],[".","tok-p"],["stringify","tok-f"],["({","tok-p"]],
          [["    ",""],["to","tok-v"],[": ","tok-p"],["\"919876543210\"","tok-s"],[",","tok-p"]],
          [["    ",""],["message","tok-v"],[": ","tok-p"],["\"Your OTP is 482913\"","tok-s"],[",","tok-p"]],
          [["    ",""],["humanize","tok-v"],[": ","tok-p"],["true","tok-k"]],
          [["  ",""],["})","tok-p"]],
          [["});","tok-p"]]
        ]
      },
      messages: {
        status: "Showing messages.php — the Meta Cloud drop-in endpoint.",
        caption: "<b>Meta payload, unchanged.</b>&nbsp;Received on WhatsApp.",
        term: ["$ fetch \u2192 POST /api/messages.php",
               "<b>200 OK</b> \u00b7 queued",
               "delivered \u00b7 received on WhatsApp"],
        lines: [
          [["// Meta Cloud drop-in \u2014 same payload","tok-c"]],
          [["const","tok-k"],[" ",""],["res","tok-v"],[" = ","tok-p"],["await","tok-k"],[" ",""],["fetch","tok-f"],["(","tok-p"]],
          [["  ",""],["\"https://whatsgateway.onrender.com\"","tok-s"],[" +","tok-p"]],
          [["  ",""],["\"/api/messages.php\"","tok-s"],[", {","tok-p"]],
          [["  ",""],["method","tok-v"],[": ","tok-p"],["\"POST\"","tok-s"],[",","tok-p"]],
          [["  ",""],["headers","tok-v"],[": {","tok-p"]],
          [["    ",""],["\"Authorization\"","tok-s"],[":","tok-p"]],
          [["      ",""],["\"Bearer wa_live_xxxx\"","tok-s"],[",","tok-p"]],
          [["    ",""],["\"Content-Type\"","tok-s"],[": ","tok-p"],["\"application/json\"","tok-s"]],
          [["  ",""],["},","tok-p"]],
          [["  ",""],["body","tok-v"],[": ","tok-p"],["JSON","tok-v"],[".","tok-p"],["stringify","tok-f"],["({","tok-p"]],
          [["    ",""],["messaging_product","tok-v"],[": ","tok-p"],["\"whatsapp\"","tok-s"],[",","tok-p"]],
          [["    ",""],["to","tok-v"],[": ","tok-p"],["\"919876543210\"","tok-s"],[", ","tok-p"],["type","tok-v"],[": ","tok-p"],["\"text\"","tok-s"],[",","tok-p"]],
          [["    ",""],["text","tok-v"],[": { ","tok-p"],["body","tok-v"],[": ","tok-p"],["\"Your OTP is 482913\"","tok-s"],[" }","tok-p"]],
          [["  ",""],["})","tok-p"]],
          [["});","tok-p"]]
        ]
      }
    };
    var current = "messages", LINES = FILES[current].lines, TOTAL = 0, LINE_ENDS = [];
    function measure(){
      TOTAL = 0; LINE_ENDS = [];
      LINES.forEach(function(l){
        l.forEach(function(t){ TOTAL += t[0].length; });
        LINE_ENDS.push(TOTAL);
      });
    }
    measure();

    function selectEndpoint(key){
      current = key;
      LINES = FILES[key].lines;
      measure();
      fileTabs.forEach(function(tab){
        var active = tab.getAttribute("data-endpoint") === key;
        tab.setAttribute("aria-pressed", active ? "true" : "false");
        tab.tabIndex = active ? 0 : -1;
      });
      caption.innerHTML = FILES[key].caption;
      termLines.forEach(function(line, i){
        line.querySelector(".term-text").innerHTML = FILES[key].term[i];
      });
      execBtn.setAttribute("aria-label", "Execute the " + key + ".php demo");
      if (endpointStatus) endpointStatus.textContent = FILES[key].status;
      if (reduced){
        /* static end state: swap the file in place, no replay */
        renderCode(TOTAL, false);
        terminal.classList.add("has-lines");
        termLines.forEach(function(l){ l.classList.add("show"); });
        return;
      }
      if (paused) setPaused(false);
      restart(false);
    }
    function wireTabs(){
      fileTabs.forEach(function(tab, i){
        tab.addEventListener("click", function(){
          selectEndpoint(tab.getAttribute("data-endpoint"));
        });
        tab.addEventListener("keydown", function(e){
          var next = null;
          if (e.key === "ArrowRight" || e.key === "ArrowDown") next = fileTabs[(i + 1) % fileTabs.length];
          else if (e.key === "ArrowLeft" || e.key === "ArrowUp") next = fileTabs[(i + fileTabs.length - 1) % fileTabs.length];
          else if (e.key === "Home") next = fileTabs[0];
          else if (e.key === "End") next = fileTabs[fileTabs.length - 1];
          if (!next) return;
          e.preventDefault();
          selectEndpoint(next.getAttribute("data-endpoint"));
          next.focus();
        });
      });
    }
    wireTabs();

    if (reduced){ execBtn.disabled = true; return; } /* static received end state */
    demo.classList.add("sim-on");


    function esc(t){ return t.replace(/&/g,"&amp;").replace(/</g,"&lt;"); }
    function renderCode(count, caret){
      var left = count, html = "";
      for (var i = 0; i < LINES.length; i++){
        var active = caret && count > 0 && count <= LINE_ENDS[i] &&
          (i === 0 || count > LINE_ENDS[i - 1]);
        html += '<span class="code-line' + (active ? " is-active" : "") +
          '" data-line="' + (i + 1) + '"><span>';
        var lineLeft = left;
        for (var j = 0; j < LINES[i].length && lineLeft > 0; j++){
          var text = LINES[i][j][0], cls = LINES[i][j][1],
              take = Math.min(text.length, lineLeft);
          var piece = esc(text.slice(0, take));
          html += cls ? '<span class="' + cls + '">' + piece + "</span>" : piece;
          lineLeft -= take;
        }
        left = lineLeft;
        if (caret && left <= 0 && count > 0 && count <= LINE_ENDS[i]){
          html += '<span class="caret"></span>';
          caret = false;
        }
        html += "</span></span>";
      }
      codeEl.innerHTML = html;
    }

    var token = 0, paused = false, onScreen = true;
    function isPaused(){ return paused || !onScreen || document.hidden; }
    function wait(ms, tok){
      return new Promise(function(resolve, reject){
        var elapsed = 0, last = performance.now();
        (function tick(now){
          if (tok !== token) return reject("cancelled");
          if (!isPaused()) elapsed += now - last;
          last = now;
          if (elapsed >= ms) return resolve();
          /* poll slowly while paused/off-screen/hidden instead of waking every 30ms */
          setTimeout(function(){ tick(performance.now()); }, isPaused() ? 240 : 30);
        })(performance.now());
      });
    }
    function easeInOut(t){ return t < .5 ? 4*t*t*t : 1 - Math.pow(-2*t + 2, 3) / 2; }
    function placeCursor(x, y, opacity){
      cursor.style.transform = "translate(" + x + "px," + y + "px)";
      if (opacity !== undefined) cursor.style.opacity = opacity;
    }
    /* human glide: quadratic arc, eased, slight overshoot settle */
    function glide(from, to, ms, tok, fadeIn){
      return new Promise(function(resolve, reject){
        var ctrl = {
          x: (from.x + to.x) / 2 + (to.y - from.y) * .16,
          y: (from.y + to.y) / 2 - Math.abs(to.x - from.x) * .14 - 26
        };
        var elapsed = 0, last = performance.now();
        (function frame(now){
          if (tok !== token) return reject("cancelled");
          if (isPaused()){ last = now; setTimeout(function(){ frame(performance.now()); }, 200); return; }
          elapsed += now - last;
          last = now;
          var t = Math.min(elapsed / ms, 1), e = easeInOut(t), u = 1 - e;
          placeCursor(
            u*u*from.x + 2*u*e*ctrl.x + e*e*to.x,
            u*u*from.y + 2*u*e*ctrl.y + e*e*to.y,
            fadeIn ? Math.min(t * 3, 1) : undefined);
          if (t >= 1) return resolve();
          requestAnimationFrame(frame);
        })(performance.now());
      });
    }
    function execTarget(){
      var b = execBtn.getBoundingClientRect(), st = stack.getBoundingClientRect();
      return { x: b.left - st.left + b.width * .52, y: b.top - st.top + b.height * .55 };
    }
    function reset(){
      editor.inert = false;
      editor.classList.remove("editor-gone");
      demo.classList.remove("phone-focus");
      ring.classList.remove("show"); tag.classList.remove("show");
      bubble.classList.remove("show");
      notif.classList.remove("show"); caption.classList.remove("show");
      execBtn.classList.remove("is-sending", "pressed");
      cursor.classList.remove("clicking"); cursor.style.opacity = 0;
      termLines.forEach(function(l){ l.classList.remove("show"); });
      terminal.classList.remove("has-lines");
      renderCode(0, true);
    }

    async function cycle(tok, first){
      reset();
      await wait(first ? 650 : 350, tok);

      /* 1 — code types in, line by line, syntax highlighted */
var count = 0, lineEnds = LINE_ENDS;
      while (count < TOTAL){
        count = Math.min(count + 4, TOTAL);
        renderCode(count, true);
        await wait(lineEnds.indexOf(count) > -1 || lineEnds.some(function(e){ return count - 4 < e && e <= count; }) ? 105 : 17, tok);
      }
      renderCode(TOTAL, true);
      await wait(320, tok);

      /* 2 — ring + tag, then the cursor glides in and clicks.
         Read layout before writing classes to avoid a forced reflow. */
      var st = stack.getBoundingClientRect(),
          target = execTarget();
      ring.classList.add("show"); tag.classList.add("show");
      var start = { x: st.width * .7, y: Math.min(st.height * .92, target.y + 330) };
      placeCursor(start.x, start.y, 0);
      await wait(280, tok);
      await glide(start, target, 1150, tok, true);
      await wait(260, tok);
      cursor.classList.add("clicking");
      execBtn.classList.add("pressed");
      var ripple = document.createElement("span");
      ripple.className = "click-ripple";
      ripple.style.left = target.x + "px"; ripple.style.top = target.y + "px";
      stack.appendChild(ripple);
      setTimeout(function(){ ripple.remove(); }, 700);
      await wait(190, tok);
      cursor.classList.remove("clicking");
      execBtn.classList.remove("pressed");
      execBtn.classList.add("is-sending");
      ring.classList.remove("show"); tag.classList.remove("show");
      renderCode(TOTAL, false);

      /* cursor drifts away while it sends */
      var away = { x: target.x + 120, y: target.y + 96 };
      glide(target, away, 750, tok, false).catch(function(){});
      cursor.style.transition = "opacity .7s ease .25s";
      cursor.style.opacity = 0;
      setTimeout(function(){ cursor.style.transition = ""; }, 1100);

      /* 3 — terminal renders line by line */
      await wait(260, tok);
      terminal.classList.add("has-lines");
      termLines[0].classList.add("show");
      await wait(430, tok);
      termLines[1].classList.add("show");
      await wait(520, tok);
      execBtn.classList.remove("is-sending");

      /* 4 — message is received: notification banner, then the
         incoming bubble springs in from the left (no ticks) */
      notif.classList.add("show");
      await wait(900, tok);
      bubble.classList.add("show");
      await wait(1250, tok);
      notif.classList.remove("show");
      termLines[2].classList.add("show");
      await wait(940, tok);
      caption.classList.add("show");
      await wait(1650, tok);

      /* 5 — code card leaves, phone takes center stage */
      editor.classList.add("editor-gone");
      editor.inert = true;
      demo.classList.add("phone-focus");
      await wait(2350, tok);

      /* 6 — reset for the next loop */
      caption.classList.remove("show");
      await wait(420, tok);
    }

    async function loop(tok, first){
      try {
        while (tok === token){
          await cycle(tok, first);
          first = false;
        }
      } catch (e) { /* cancelled by restart */ }
    }
    function restart(replayHeadline){
      token++;
      if (replayHeadline){
        heroPanel.classList.remove("is-playing");
        void heroPanel.offsetWidth; /* restart the staged reveal */
        heroPanel.classList.add("is-playing");
      }
      loop(token, false);
    }
    replayBtn.addEventListener("click", function(){ restart(true); });
    execBtn.addEventListener("click", function(){ restart(false); });
    function setPaused(value){
      paused = value;
      heroPanel.classList.toggle("sim-paused", paused);
      pauseBtn.setAttribute("aria-pressed", paused ? "true" : "false");
      pauseBtn.setAttribute("aria-label", paused ? "Resume demo animation" : "Pause demo animation");
      pauseBtn.querySelector(".pause-label").textContent = paused ? "Play" : "Pause";
    }
    pauseBtn.addEventListener("click", function(){ setPaused(!paused); });

    if ("IntersectionObserver" in window){
      new IntersectionObserver(function(entries){
        onScreen = entries[0].isIntersecting;
      }, {threshold: .12}).observe(heroPanel);
    }
    loop(token, true);
  })();

  /* Thin white wind streaks drifting across the hero photo.
     Runs only while the hero is on screen; never under reduced motion. */
  (function wind(){
    if (reduced) return;
    if (navigator.connection && navigator.connection.saveData) return;
    var canvas = document.getElementById("windCanvas");
    if (!canvas || !canvas.getContext) return;
    var ctx = canvas.getContext("2d"),
        W = 0, H = 0, streaks = [], raf = null, last = 0, onScreen = true;

    function makeStreak(anywhere){
      return {
        x: anywhere ? Math.random() * W : -90 - Math.random() * 140,
        y: Math.random() * H,
        len: 26 + Math.random() * 70,
        speed: 38 + Math.random() * 70,
        alpha: .18 + Math.random() * .38,
        width: 1 + Math.random() * 1.1,
        slope: -(.1 + Math.random() * .15)
      };
    }
    function seed(){
      var count = Math.max(20, Math.min(56, Math.round(W * H / 24000)));
      streaks = [];
      for (var i = 0; i < count; i++) streaks.push(makeStreak(true));
    }
    function resize(){
      var r = heroPanel.getBoundingClientRect(),
          dpr = Math.min(window.devicePixelRatio || 1, 1.5);
      W = r.width; H = r.height;
      canvas.width = Math.round(W * dpr);
      canvas.height = Math.round(H * dpr);
      ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
      seed();
    }
    function frame(now){
      raf = requestAnimationFrame(frame);
      var dt = Math.min((now - last) / 1000, .05);
      last = now;
      ctx.clearRect(0, 0, W, H);
      ctx.lineCap = "round";
      for (var i = 0; i < streaks.length; i++){
        var s = streaks[i];
        s.x += s.speed * dt;
        s.y += s.speed * s.slope * dt;
        if (s.x - s.len > W || s.y < -24) streaks[i] = s = makeStreak(false);
        var tailX = s.x - s.len, tailY = s.y - s.len * s.slope;
        /* flat alpha instead of a fresh gradient per streak per frame (GC churn) */
        ctx.strokeStyle = "rgba(255,255,255," + (s.alpha * .55).toFixed(3) + ")";
        ctx.lineWidth = s.width;
        ctx.beginPath();
        ctx.moveTo(tailX, tailY);
        ctx.lineTo(s.x, s.y);
        ctx.stroke();
      }
    }
    function start(){
      if (raf !== null || !onScreen || document.hidden) return;
      last = performance.now();
      raf = requestAnimationFrame(frame);
    }
    function stop(){
      if (raf !== null) cancelAnimationFrame(raf);
      raf = null;
    }
    resize();
    var resizeQueued = false;
    window.addEventListener("resize", function(){
      if (resizeQueued) return;
      resizeQueued = true;
      requestAnimationFrame(function(){ resizeQueued = false; resize(); });
    }, {passive: true});
    document.addEventListener("visibilitychange", function(){
      if (document.hidden) stop(); else start();
    });
    var pauseBtnWind = document.getElementById("pauseBtn");
    if (pauseBtnWind) pauseBtnWind.addEventListener("click", function(){
      if (pauseBtnWind.getAttribute("aria-pressed") === "true") stop(); else start();
    });
    if ("IntersectionObserver" in window){
      new IntersectionObserver(function(entries){
        onScreen = entries[0].isIntersecting;
        if (onScreen) start(); else stop();
      }, {threshold: 0}).observe(heroPanel);
    } else { start(); }
  })();

  /* ---------- modes tabs ---------- */
  var tabs = Array.prototype.slice.call(document.querySelectorAll(".tab")),
      glow = document.getElementById("tabGlow");
  function moveGlow(tab){
    glow.style.height = tab.offsetHeight + "px";
    glow.style.transform = "translateY(" + tab.offsetTop + "px)";
  }
  function selectTab(tab, focus){
    tabs.forEach(function(t){
      var on = t === tab;
      t.setAttribute("aria-selected", on ? "true" : "false");
      t.tabIndex = on ? 0 : -1;
      var panel = document.getElementById(t.getAttribute("aria-controls"));
      if (on){ panel.hidden = false; requestAnimationFrame(function(){ panel.classList.add("active"); }); }
      else { panel.classList.remove("active"); panel.hidden = true; }
    });
    /* glow follows after the description expands */
    requestAnimationFrame(function(){ moveGlow(tab); });
    setTimeout(function(){ moveGlow(tab); }, 460);
    if (focus) tab.focus();
  }
  tabs.forEach(function(tab, i){
    tab.addEventListener("click", function(){ selectTab(tab, false); });
    tab.addEventListener("keydown", function(e){
      var next = null;
      if (e.key === "ArrowDown" || e.key === "ArrowRight") next = tabs[(i + 1) % tabs.length];
      else if (e.key === "ArrowUp" || e.key === "ArrowLeft") next = tabs[(i - 1 + tabs.length) % tabs.length];
      else if (e.key === "Home") next = tabs[0];
      else if (e.key === "End") next = tabs[tabs.length - 1];
      if (next){ e.preventDefault(); selectTab(next, true); }
    });
  });
  function initGlow(){ moveGlow(document.querySelector('.tab[aria-selected="true"]')); }
  window.addEventListener("resize", initGlow, {passive: true});
  if (document.fonts && document.fonts.ready) document.fonts.ready.then(initGlow);
  if ("ResizeObserver" in window){
    new ResizeObserver(initGlow).observe(document.querySelector(".tabs"));
  }
  initGlow();
  setTimeout(initGlow, 600);

  /* ---------- AI agent simulation ----------
     Two things only: five features light up in sync with one clean
     WhatsApp chat. Bot greets, owner asks for an email, bot checks
     tool access, drafts, waits for approval, sends, confirms.
     Approve/Edit are real and hold the run. Autoplays
     in view, pauses off-screen / hidden / on request. Reduced
     motion / no-JS keeps the finished chat. */
  (function agentSim(){
    var sim = document.getElementById("agentSim");
    if (!sim) return;
    var presence = document.getElementById("agPresence"),
        pauseBtn = document.getElementById("agPause"),
        pauseLabel = document.getElementById("agPauseLabel"),
        replayBtn = document.getElementById("agReplay"),
        approveBtn = document.getElementById("agApprove"),
        editBtn = document.getElementById("agEdit"),
        approveBar = document.getElementById("agApproveBar"),
        chatInput = document.getElementById("agChatInput"),
        reply = document.getElementById("agReply"),
        replyText = document.getElementById("agReplyText"),
        draftStatus = document.getElementById("agDraftStatus"),
        tool = document.getElementById("agTool"),
        toolText = document.getElementById("agToolText"),
        chatBody = document.getElementById("agChatBody"),
        features = Array.prototype.slice.call(
          document.querySelectorAll("#agFeatures li")),
        pieces = {};
    Array.prototype.forEach.call(sim.querySelectorAll("[data-ag]"), function(el){
      pieces[el.getAttribute("data-ag")] = el;
    });
    /* canonical draft body — reset() restores exactly this after
       every loop, Edit, or Play again (keep in sync with #agReplyText) */
    var DRAFT = "Hi, our meeting scheduled today at 5 PM will be rescheduled. I'll confirm the new time shortly.";
    var paused = false, onScreen = false, editing = false,
        approveFlag = false, token = 0;

    function suspended(){ return paused || !onScreen || document.hidden; }
    function wait(ms, tok, holdForEdit){
      return new Promise(function(resolve, reject){
        var elapsed = 0, last = performance.now();
        (function tick(now){
          if (tok !== token) return reject("cancelled");
          if (holdForEdit && approveFlag) return resolve();
          if (!suspended() && !(holdForEdit && editing)) elapsed += now - last;
          last = now;
          if (elapsed >= ms) return resolve();
          setTimeout(function(){ tick(performance.now()); }, 60);
        })(performance.now());
      });
    }
    function setFeature(n){ /* 1..5 active, 6 = all done */
      features.forEach(function(li, i){
        li.classList.toggle("active", i === n - 1);
        li.classList.toggle("done", i < n - 1 || n === 6);
      });
    }
    function scrollChat(){
      chatBody.scrollTo({ top: chatBody.scrollHeight, behavior: "smooth" });
    }
    function show(name){
      pieces[name].classList.add("on");
      requestAnimationFrame(scrollChat);
      setTimeout(scrollChat, 480);
    }
    function hide(name){
      pieces[name].classList.remove("on");
      pieces[name].classList.add("gone");
    }
    function toolChecking(){
      tool.classList.remove("ready");
      toolText.textContent = "Checking tool access…";
    }
    function toolReady(){
      tool.classList.add("ready");
      toolText.textContent = "Email tool available";
    }
    function draftState(){
      reply.classList.remove("sent");
      draftStatus.textContent = "Waiting for your approval";
      approveBar.classList.add("show");
      chatInput.classList.add("hide");
      presence.textContent = "online";
    }
    function sentState(){
      reply.classList.add("sent");
      draftStatus.textContent = "Sent · 10:43 AM";
      replyText.removeAttribute("contenteditable");
      approveBar.classList.remove("show");
      chatInput.classList.remove("hide");
      presence.textContent = "online";
      editBtn.textContent = "Edit";
    }
    function reset(){
      editing = false; approveFlag = false;
      Object.keys(pieces).forEach(function(k){
        pieces[k].classList.remove("on", "gone");
      });
      replyText.textContent = DRAFT;
      replyText.removeAttribute("contenteditable");
      editBtn.textContent = "Edit";
      toolChecking();
      sentState();
      chatBody.scrollTop = 0;
      setFeature(0);
    }
    /* instant state just before beat `b`, for feature jumps */
    function applyUpTo(b){
      reset();
      if (b >= 2){ show("greet"); show("ask"); }
      if (b >= 3){ toolReady(); show("tool"); }
      if (b >= 4){ show("reply"); draftState(); }
      if (b >= 5){ sentState(); }
    }
    async function run(tok, startBeat){
      var b = startBeat;
      if (b > 1) applyUpTo(b); else reset();
      if (b <= 1){
        await wait(600, tok);
        /* 1 — memory: bot greets on your number, you give the task */
        setFeature(1);
        show("greet");
        await wait(1900, tok);
        show("ask");
        await wait(3000, tok);
      }
      if (b <= 2){
        /* 2 — tools: checks access before promising anything */
        setFeature(2);
        presence.textContent = "typing…";
        show("typing");
        await wait(1500, tok);
        hide("typing");
        toolChecking();
        show("tool");
        await wait(1700, tok);
        toolReady();
        presence.textContent = "online";
        await wait(2400, tok);
      }
      if (b <= 3){
        /* 3 — approval: email drafted, nothing sent yet */
        setFeature(3);
        show("reply"); draftState();
        approveFlag = false;
        await wait(6500, tok, true);
        editing = false;
      }
      if (b <= 4){
        /* 4 — multi-model: approved, the email goes out */
        setFeature(4);
        sentState();
        scrollChat();
        await wait(3000, tok);
      }
      if (b <= 5){
        /* 5 — guardrails: confirmation back in the same chat */
        setFeature(5);
        show("confirm");
        await wait(4000, tok);
      }
      setFeature(6);
      await wait(1600, tok);
    }
    async function loop(tok, startBeat){
      var beat = startBeat || 1;
      try {
        while (tok === token){ await run(tok, beat); beat = 1; }
      } catch (e) { /* cancelled by replay / jump */ }
    }
    function restart(beat){
      paused = false;
      pauseBtn.setAttribute("aria-pressed", "false");
      pauseLabel.textContent = "Pause";
      token++; loop(token, beat || 1);
    }

    approveBtn.addEventListener("click", function(){
      editing = false;
      approveFlag = true;
      if (reduced){ sentState(); }
    });
    editBtn.addEventListener("click", function(){
      editing = true;
      replyText.setAttribute("contenteditable", "true");
      editBtn.textContent = "Editing…";
      replyText.focus();
      var sel = window.getSelection(), range = document.createRange();
      range.selectNodeContents(replyText); range.collapse(false);
      sel.removeAllRanges(); sel.addRange(range);
    });

    if (reduced){
      setFeature(6);
      Array.prototype.forEach.call(
        document.querySelectorAll("[data-jump]"), function(btn){
          btn.addEventListener("click", function(){
            setFeature(Number(btn.getAttribute("data-jump")));
          });
        });
      return;
    }
    sim.classList.add("agent-js");
    reset();
    pauseBtn.addEventListener("click", function(){
      paused = !paused;
      pauseBtn.setAttribute("aria-pressed", String(paused));
      pauseLabel.textContent = paused ? "Resume" : "Pause";
    });
    replayBtn.addEventListener("click", function(){ restart(1); });
    Array.prototype.forEach.call(
      document.querySelectorAll("[data-jump]"), function(btn){
        btn.addEventListener("click", function(){
          restart(Number(btn.getAttribute("data-jump")) || 1);
        });
      });
    if ("IntersectionObserver" in window){
      new IntersectionObserver(function(entries){
        onScreen = entries[0].isIntersecting;
      }, { threshold: .25 }).observe(sim);
    } else { onScreen = true; }
    loop(token, 1);
  })();

  /* ---------- comparison: seven rounds on a light paper stage ----------
     Scenes auto-advance in a continuous loop while on screen:
     01-07, the finale, then back to 01, forever. Clicking a
     chapter tab lingers longer on that round, then the loop
     resumes by itself; replay jumps to round 1. No scoreboard,
     no play/pause. Only actively using a control inside a scene
     (dragging/focusing the cost slider, focusing finale buttons)
     holds the current round; reduced motion never advances on
     its own. Round 1's slider (log scale, 1k-500k/mo) drives
     the Meta estimate ($0.005-$0.02/msg, illustrative) and the
     broker markup ($0.005-$0.05/msg); WhatsGateway stays $0.00. */
  (function comparison(){
    var stage = document.getElementById("cmpStage");
    if (!stage) return;
    var scenes = Array.prototype.slice.call(stage.querySelectorAll(".cmp-scene")),
        tabs = Array.prototype.slice.call(stage.querySelectorAll("[data-cmp-tab]")),
        status = document.getElementById("cmpStatus"),
        bar = document.getElementById("cmpProgressBar"),
        live = document.getElementById("cmpLive"),
        names = ["Cost","Setup","Your data","Payload","Webhooks","Chatbot","Contacts"],
        DUR = 3200, FINALE_DUR = 4600, TAB_DUR = 7500,
        current = 0, timer = null, started = null, remaining = DUR,
        holding = false, onScreen = false;
    stage.classList.add("cmp-js");

    function fmtUSD(v){
      return "$" + Math.round(v).toLocaleString("en-US");
    }
    /* cost slider */
    var slider = document.getElementById("cmpSlider"),
        msgOut = document.getElementById("cmpMsgOut"),
        metaAmt = document.getElementById("cmpMetaAmt"),
        bspAmt = document.getElementById("cmpBspAmt"),
        keep = document.getElementById("cmpKeep");
    function sliderMsgs(){
      var msgs = 1000 * Math.pow(500, Number(slider.value) / 1000);
      if (msgs < 10000) msgs = Math.round(msgs / 100) * 100;
      else if (msgs < 100000) msgs = Math.round(msgs / 1000) * 1000;
      else msgs = Math.round(msgs / 5000) * 5000;
      return msgs;
    }
    function paintCost(){
      var msgs = sliderMsgs(), label = msgs.toLocaleString("en-US");
      msgOut.textContent = label;
      slider.setAttribute("aria-valuetext", label + " messages per month");
      metaAmt.innerHTML = fmtUSD(msgs * .005) + "–" + fmtUSD(msgs * .02) +
        "<small>estimated / month</small>";
      bspAmt.innerHTML = fmtUSD(msgs * .005) + "–" + fmtUSD(msgs * .05) +
        "<small>markup / month, + Meta fees</small>";
      keep.textContent = "You keep up to " + fmtUSD(msgs * .07) + "/mo";
    }
    if (slider){
      slider.addEventListener("input", paintCost);
      slider.addEventListener("pointerdown", function(){ hold(true); });
      slider.addEventListener("pointerup", function(){ hold(false); });
      slider.addEventListener("pointercancel", function(){ hold(false); });
      paintCost();
    }

    function show(i, announce, dwell){
      current = i;
      scenes.forEach(function(sc, j){
        sc.classList.toggle("active", j === i);
        if (j === i) sc.removeAttribute("aria-hidden");
        else sc.setAttribute("aria-hidden", "true");
      });
      tabs.forEach(function(tab, j){
        tab.setAttribute("aria-current", j === i ? "true" : "false");
      });
      status.textContent = i < 7 ? (i + 1) + " / 7 · " + names[i] : "7 / 7 · Done";
      if (announce && live){
        live.textContent = i < 7
          ? "Round " + (i + 1) + " of 7: " + names[i]
          : "Comparison complete: seven rounds, one flat bill.";
      }
      remaining = dwell || (i >= 7 ? FINALE_DUR : DUR);
      restartBar(false);
      schedule();
    }
    function restartBar(keepWidth){
      if (!bar) return;
      bar.style.transition = "none";
      if (!keepWidth){
        bar.style.width = current < 7 ? (current / 7 * 100) + "%" : "100%";
      }
      void bar.offsetWidth;
      if (current < 7 && !holding && onScreen && !reduced){
        bar.style.transition = "width " + remaining + "ms linear";
        bar.style.width = ((current + 1) / 7 * 100) + "%";
      }
    }
    function schedule(){
      clearTimeout(timer); timer = null; started = null;
      if (holding || !onScreen || reduced) return;
      started = Date.now();
      /* continuous loop: after the finale, back to round 01 */
      timer = setTimeout(function(){
        show((current + 1) % scenes.length, false);
      }, remaining);
    }
    function pauseTimer(){
      if (started) remaining = Math.max(600, remaining - (Date.now() - started));
      clearTimeout(timer); timer = null; started = null;
      if (bar){
        var w = getComputedStyle(bar).width,
            pw = bar.parentNode.getBoundingClientRect().width;
        bar.style.transition = "none";
        bar.style.width = pw ? (parseFloat(w) / pw * 100) + "%" : "0%";
      }
    }
    function hold(on){
      if (on === holding) return;
      holding = on;
      if (on){ pauseTimer(); }
      else { restartBar(true); schedule(); }
    }
    tabs.forEach(function(tab){
      tab.addEventListener("click", function(){
        /* linger to read, then the loop carries on by itself */
        show(Number(tab.getAttribute("data-cmp-tab")) - 1, true, TAB_DUR);
      });
    });
    Array.prototype.forEach.call(stage.querySelectorAll("[data-cmp-replay]"),
      function(btn){
        btn.addEventListener("click", function(){ show(0, true); });
      });
    /* Hold only while a control inside a scene is in use (slider,
       finale buttons) so it never advances out from under the
       user. Tabs/replay sit outside the scenes: focusing or
       hovering them never stops the loop. */
    stage.addEventListener("focusin", function(e){
      if (e.target.closest && e.target.closest(".cmp-scene")) hold(true);
    });
    stage.addEventListener("focusout", function(e){
      var to = e.relatedTarget;
      if (!to || !(to.closest && to.closest(".cmp-scene"))) hold(false);
    });
    if ("IntersectionObserver" in window){
      new IntersectionObserver(function(entries){
        onScreen = entries[0].isIntersecting;
        if (onScreen){ restartBar(true); schedule(); }
        else if (!holding){ pauseTimer(); }
      }, { threshold: .2 }).observe(stage);
    } else { onScreen = true; }
    show(0, false);
  })();

  /* ---------- scroll animation system ----------
     Reveals (fade+blur+rise, once, ~88% viewport trigger), photo
     parallax scrubbed to scroll, footer wordmark letter scrub,
     nav deepen + progress line. Transform/opacity/filter only,
     one rAF-throttled scroll handler, no layout reads beyond
     getBoundingClientRect on a handful of tracked elements.
     Reduced motion / no IO: everything simply visible. */
  var riseEls = Array.prototype.slice.call(document.querySelectorAll(".rise"));
  var wm = document.getElementById("wordmark");
  var wmText = wm.firstChild.textContent;
  wm.firstChild.textContent = "";
  var wmLetters = [];
  wmText.split("").forEach(function(ch){
    var sp = document.createElement("span");
    sp.textContent = ch;
    wm.insertBefore(sp, wm.querySelector(".dot"));
    wmLetters.push(sp);
  });
  wmLetters.push(wm.querySelector(".dot"));

  if (reduced || !("IntersectionObserver" in window)){
    document.documentElement.classList.remove("scroll-anim");
    riseEls.forEach(function(el){ el.classList.add("in"); });
  } else {
    window.__scrollAnimReady = true;
    clearTimeout(window.__scrollAnimWatchdog);

    var pending = riseEls.slice();
    function reveal(el, instant){
      if (instant) el.classList.add("in-now");
      el.classList.add("in");
      var i = pending.indexOf(el);
      if (i > -1) pending.splice(i, 1);
    }
    /* anything already at/past the trigger line reveals immediately —
       covers anchor jumps, fast scrolls, and restored scroll position */
    function revealPast(){
      var vh = window.innerHeight, line = vh * .88;
      /* instant when already well into/past the viewport, or in a
         very tall viewport (full-page capture): no blank holes */
      var instantLine = vh > 1800 ? line : vh * .55;
      for (var i = pending.length - 1; i >= 0; i--){
        var top = pending[i].getBoundingClientRect().top;
        if (top < line) reveal(pending[i], top < instantLine);
      }
    }
    var io = new IntersectionObserver(function(entries){
      entries.forEach(function(e){
        if (e.isIntersecting){ reveal(e.target); io.unobserve(e.target); }
      });
    }, {threshold: .04, rootMargin: "0px 0px -12% 0px"});
    riseEls.forEach(function(el){ io.observe(el); });

    var nav = document.getElementById("siteNav"),
        progress = document.getElementById("scrollProgress"),
        band = document.querySelector(".band"),
        modeStage = document.querySelector(".mode-stage"),
        ticking = false;

    function clamp(v, a, b){ return Math.max(a, Math.min(b, v)); }
    function easeOut(t){ return 1 - Math.pow(1 - t, 3); }

    function onScrollFrame(){
      ticking = false;
      var vh = window.innerHeight, y = window.scrollY || 0;

      revealPast();

      /* progress line + nav deepen */
      var max = document.documentElement.scrollHeight - vh;
      var p = max > 0 ? clamp(y / max, 0, 1) : 0;
      progress.style.transform = "scaleX(" + p + ")";
      progress.classList.toggle("on", y > 24);
      nav.classList.toggle("scrolled", y > vh * .72);

      /* hero photo drifts slower than the page; copy floats a touch */
      var heroRect = heroPanel.getBoundingClientRect();
      if (heroRect.bottom > 0){
        var hp = clamp(-heroRect.top / Math.max(heroRect.height, 1), 0, 1);
        heroPanel.style.setProperty("--hero-parallax", (hp * 46).toFixed(1) + "px");
        heroPanel.style.setProperty("--hero-copy-y", (hp * 34).toFixed(1) + "px");
      }
      /* band + mode photos: gentle counter-drift through the viewport */
      [[band, "--band-parallax", 40], [modeStage, "--mode-parallax", 26]].forEach(function(cfg){
        var el = cfg[0]; if (!el) return;
        var r = el.getBoundingClientRect();
        if (r.bottom < -80 || r.top > vh + 80) return;
        var c = clamp(((r.top + r.height / 2) - vh / 2) / vh, -1, 1);
        el.style.setProperty(cfg[1], (-c * cfg[2]).toFixed(1) + "px");
      });

      /* footer wordmark: letters rise scrubbed to scroll position */
      var wr = wm.getBoundingClientRect();
      if (wr.top < vh + 40){
        var wp = clamp((vh * .96 - wr.top) / (vh * .52), 0, 1);
        wmLetters.forEach(function(sp, i){
          var local = clamp((wp - i * .045) / .55, 0, 1);
          var e = easeOut(local);
          sp.style.transform = "translateY(" + ((1 - e) * 58).toFixed(1) + "%) rotate(" + ((1 - e) * 3).toFixed(2) + "deg)";
          sp.style.opacity = (.12 + e * .88).toFixed(3);
        });
      }
    }
    function queueFrame(){
      if (!ticking){ ticking = true; requestAnimationFrame(onScrollFrame); }
    }
    window.addEventListener("scroll", queueFrame, {passive: true});
    window.addEventListener("resize", queueFrame, {passive: true});
    window.addEventListener("hashchange", function(){ requestAnimationFrame(revealPast); });
    window.addEventListener("beforeprint", function(){
      pending.slice().forEach(function(el){ reveal(el, true); });
    });
    onScrollFrame();
    /* late font/image layout shifts can move trigger points */
    setTimeout(onScrollFrame, 600);
    if (document.fonts && document.fonts.ready) document.fonts.ready.then(onScrollFrame);
  }
})();
</script>
<script>
/* Docker quick-start copy button (clipboard API with a select fallback) */
(function(){
  "use strict";
  var btn = document.getElementById("copyDocker"),
      label = document.getElementById("copyDockerLabel"),
      cmd = document.getElementById("dockerCmd");
  if (!btn || !cmd) return;
  var text = "git clone https://github.com/navneetyadav-code/WhatsGateway.git\n" +
             "cd WhatsGateway && docker compose up -d";
  var timer = null;
  function done(){
    btn.classList.add("copied");
    label.textContent = "Copied";
    clearTimeout(timer);
    timer = setTimeout(function(){
      btn.classList.remove("copied");
      label.textContent = "Copy";
    }, 2200);
  }
  btn.addEventListener("click", function(){
    if (navigator.clipboard && navigator.clipboard.writeText){
      navigator.clipboard.writeText(text).then(done, function(){ fallback(); });
    } else { fallback(); }
  });
  function fallback(){
    var range = document.createRange();
    range.selectNodeContents(cmd);
    var sel = window.getSelection();
    sel.removeAllRanges();
    sel.addRange(range);
    try { if (document.execCommand("copy")) done(); } catch (e) { /* text stays selected for manual copy */ }
  }
})();
</script>
<script>
/* SDK strip: each language chip opens a dialog with a ready-to-copy
   template for POST /api/send.php (flat REST, X-API-Key). Native
   <dialog> gives Esc, backdrop and focus trapping; a small fallback
   covers browsers without showModal. */
(function(){
  "use strict";
  var dialog = document.getElementById("sdkDialog"),
      fileEl = document.getElementById("sdkDialogFile"),
      kindEl = document.getElementById("sdkDialogKind"),
      codeEl = document.getElementById("sdkCode"),
      copyBtn = document.getElementById("sdkCopy"),
      copyLabel = document.getElementById("sdkCopyLabel"),
      copyStatus = document.getElementById("sdkCopyStatus"),
      closeBtn = document.getElementById("sdkClose"),
      chips = Array.prototype.slice.call(document.querySelectorAll("[data-sdk]"));
  if (!dialog || !chips.length) return;

  var TEMPLATES = {
    curl: { file: "send-otp.sh", kind: "cURL", code:
`curl -X POST "https://whatsgateway.onrender.com/api/send.php" \\
  -H "X-API-Key: wa_live_xxxx" \\
  -H "Content-Type: application/json" \\
  -d '{
    "to": "919876543210",
    "message": "Your OTP is 482913",
    "humanize": true
  }'` },
    php: { file: "send-otp.php", kind: "PHP", code:
`<\?php
$ch = curl_init("https://whatsgateway.onrender.com/api/send.php");

curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => [
        "X-API-Key: wa_live_xxxx",
        "Content-Type: application/json",
    ],
    CURLOPT_POSTFIELDS => json_encode([
        "to" => "919876543210",
        "message" => "Your OTP is 482913",
        "humanize" => true,
    ]),
]);

$response = curl_exec($ch);

echo $response;` },
    node: { file: "send-otp.js", kind: "Node.js", code:
`// Node.js 18+ — built-in fetch, no dependencies
const res = await fetch(
  "https://whatsgateway.onrender.com/api/send.php",
  {
    method: "POST",
    headers: {
      "X-API-Key": "wa_live_xxxx",
      "Content-Type": "application/json",
    },
    body: JSON.stringify({
      to: "919876543210",
      message: "Your OTP is 482913",
      humanize: true,
    }),
  }
);

console.log(await res.json());` },
    python: { file: "send-otp.py", kind: "Python", code:
`import requests

res = requests.post(
    "https://whatsgateway.onrender.com/api/send.php",
    headers={
        "X-API-Key": "wa_live_xxxx",
        "Content-Type": "application/json",
    },
    json={
        "to": "919876543210",
        "message": "Your OTP is 482913",
        "humanize": True,
    },
    timeout=30,
)

print(res.json())` },
    go: { file: "main.go", kind: "Go", code:
`package main

import (
	"bytes"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
)

func main() {
	body, _ := json.Marshal(map[string]any{
		"to":       "919876543210",
		"message":  "Your OTP is 482913",
		"humanize": true,
	})

	req, _ := http.NewRequest(
		"POST",
		"https://whatsgateway.onrender.com/api/send.php",
		bytes.NewBuffer(body),
	)
	req.Header.Set("X-API-Key", "wa_live_xxxx")
	req.Header.Set("Content-Type", "application/json")

	res, err := http.DefaultClient.Do(req)
	if err != nil {
		panic(err)
	}
	defer res.Body.Close()

	out, _ := io.ReadAll(res.Body)
	fmt.Println(string(out))
}` },
    java: { file: "SendOtp.java", kind: "Java", code:
`import java.net.URI;
import java.net.http.HttpClient;
import java.net.http.HttpRequest;
import java.net.http.HttpResponse;

public class SendOtp {
    public static void main(String[] args) throws Exception {
        String json = """
            {
              "to": "919876543210",
              "message": "Your OTP is 482913",
              "humanize": true
            }
            """;

        HttpRequest request = HttpRequest.newBuilder()
            .uri(URI.create(
                "https://whatsgateway.onrender.com/api/send.php"))
            .header("X-API-Key", "wa_live_xxxx")
            .header("Content-Type", "application/json")
            .POST(HttpRequest.BodyPublishers.ofString(json))
            .build();

        HttpResponse<String> response = HttpClient.newHttpClient()
            .send(request, HttpResponse.BodyHandlers.ofString());

        System.out.println(response.body());
    }
}` }
  };

  var opener = null, copyTimer = null, nativeModal = typeof dialog.showModal === "function";

  function resetCopy(){
    copyBtn.classList.remove("copied");
    copyLabel.textContent = "Copy code";
    copyStatus.textContent = "";
  }
  function open(key, chip){
    var tpl = TEMPLATES[key];
    if (!tpl) return;
    opener = chip;
    fileEl.textContent = tpl.file;
    kindEl.textContent = tpl.kind;
    codeEl.textContent = tpl.code;
    resetCopy();
    if (nativeModal){
      if (!dialog.open) dialog.showModal();
    } else {
      dialog.setAttribute("open", "");
    }
    copyBtn.focus();
  }
  function close(){
    if (nativeModal){ if (dialog.open) dialog.close(); }
    else { dialog.removeAttribute("open"); onClosed(); }
  }
  function onClosed(){
    resetCopy();
    if (opener) opener.focus();
    opener = null;
  }

  chips.forEach(function(chip){
    chip.addEventListener("click", function(){
      open(chip.getAttribute("data-sdk"), chip);
    });
  });
  closeBtn.addEventListener("click", close);
  dialog.addEventListener("close", onClosed);
  /* backdrop click: the click lands on <dialog> itself, outside the card */
  dialog.addEventListener("click", function(e){
    if (e.target !== dialog) return;
    var r = dialog.getBoundingClientRect();
    if (e.clientX < r.left || e.clientX > r.right ||
        e.clientY < r.top || e.clientY > r.bottom) close();
  });
  /* fallback only: Esc + Tab trap when showModal is unavailable
     (native modal handles both itself) */
  dialog.addEventListener("keydown", function(e){
    if (nativeModal) return;
    if (e.key === "Escape"){ e.preventDefault(); close(); return; }
    if (e.key !== "Tab") return;
    var focusables = [closeBtn, codeEl, copyBtn];
    var i = focusables.indexOf(document.activeElement);
    e.preventDefault();
    var next = e.shiftKey
      ? focusables[(i <= 0 ? focusables.length : i) - 1]
      : focusables[(i + 1) % focusables.length];
    next.focus();
  });

  function copied(){
    copyBtn.classList.add("copied");
    copyLabel.textContent = "Copied ✓";
    copyStatus.textContent = kindEl.textContent + " template copied to clipboard.";
    clearTimeout(copyTimer);
    copyTimer = setTimeout(resetCopy, 2400);
  }
  copyBtn.addEventListener("click", function(){
    var text = codeEl.textContent;
    if (navigator.clipboard && navigator.clipboard.writeText){
      navigator.clipboard.writeText(text).then(copied, function(){ fallback(); });
    } else { fallback(); }
    function fallback(){
      var range = document.createRange();
      range.selectNodeContents(codeEl);
      var sel = window.getSelection();
      sel.removeAllRanges();
      sel.addRange(range);
      try { if (document.execCommand("copy")) copied(); }
      catch (e) { /* code stays selected for manual copy */ }
    }
  });
})();
</script>
</body>
</html>
