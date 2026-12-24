<?php

declare(strict_types=1);

$user = $user ?? require_auth();

if ((int) ($user['onboarding_completed'] ?? 0) === 1 && empty($_GET['preview'])) {
    redirect_to('index.php?page=dashboard');
}

// Non-secret input preserved across a validation error (never the API key).
$savedInput = $_SESSION['onboarding_input'] ?? [];
unset($_SESSION['onboarding_input']);
$savedMode = in_array($savedInput['workspace_mode'] ?? '', ONBOARDING_MODES, true)
    ? (string) $savedInput['workspace_mode']
    : '';
$savedProvider = in_array($savedInput['ai_provider'] ?? '', ['gemini', 'groq', 'openrouter'], true)
    ? (string) $savedInput['ai_provider']
    : 'gemini';
$defaultName = trim((string) ($savedInput['owner_name'] ?? ($user['name'] ?? '')));
$isPreview = !empty($_GET['preview']) && (int) ($user['onboarding_completed'] ?? 0) === 1;
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
    <title>Workspace Setup - WhatsGateway</title>
    <link rel="icon" type="image/png" sizes="32x32" href="<?= e(base_url('assets/favicon-32x32.png')) ?>">
    <link rel="icon" type="image/png" sizes="512x512" href="<?= e(base_url('assets/favicon.png')) ?>">
    <link rel="apple-touch-icon" sizes="180x180" href="<?= e(base_url('assets/apple-touch-icon.png')) ?>">
    <link rel="shortcut icon" href="<?= e(base_url('favicon.ico')) ?>">
    <style>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        body {
            margin: 0; background: #fbfbfc; color: #0f172a;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            font-size: 15px; line-height: 1.5;
            -webkit-font-smoothing: antialiased;
            min-height: 100vh; display: flex; flex-direction: column;
        }
        header {
            background: #fff; border-bottom: 1px solid #e2e8f0; min-height: 56px;
            padding: 8px 16px; display: flex; align-items: center; justify-content: space-between; gap: 12px;
        }
        .brand { display: flex; align-items: center; gap: 10px; min-width: 0; }
        .brand img { width: 32px; height: 32px; border-radius: 8px; }
        .brand strong { font-size: 15px; letter-spacing: -0.01em; }
        .brand span { color: #64748b; font-size: 13px; }
        .header-actions { display: flex; align-items: center; gap: 8px; }
        .header-email { color: #64748b; font-size: 13px; max-width: 220px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        main { flex: 1; display: flex; justify-content: center; padding: 32px 16px 48px; }
        .wrap { width: 100%; max-width: 672px; }
        .flash { padding: 12px 14px; font-size: 14px; border-radius: 10px; border: 1px solid; margin-bottom: 16px; }
        .flash-success { background: #ecfdf5; border-color: #a7f3d0; color: #065f46; }
        .flash-error { background: #fff1f2; border-color: #fecdd3; color: #9f1239; }
        .stepper { display: flex; gap: 8px; margin-bottom: 16px; padding: 0; list-style: none; }
        .stepper li { flex: 1; }
        .step-pill {
            width: 100%; min-height: 48px; display: flex; align-items: center; gap: 10px;
            padding: 10px 14px; border-radius: 10px; border: 1px solid #e2e8f0;
            background: #f8fafc; color: #64748b; font: inherit; font-size: 14px; font-weight: 600;
            text-align: left; cursor: pointer;
        }
        .step-pill[aria-current="step"] { background: #fff; border-color: #0f172a; color: #0f172a; }
        .step-pill.done { background: #ecfdf5; border-color: #a7f3d0; color: #065f46; }
        .step-pill:disabled { cursor: not-allowed; opacity: 0.65; }
        .step-num {
            width: 24px; height: 24px; border-radius: 999px; flex: none;
            display: inline-flex; align-items: center; justify-content: center;
            background: #e2e8f0; color: #475569; font-size: 13px; font-weight: 700;
        }
        .step-pill[aria-current="step"] .step-num { background: #0f172a; color: #fff; }
        .step-pill.done .step-num { background: #047857; color: #fff; }
        /* No overflow:hidden here: it breaks position:sticky on .actions. */
        .card { background: #fff; border: 1px solid #e2e8f0; border-radius: 14px; box-shadow: 0 1px 3px rgba(15,23,42,.05); }
        .panel { padding: 24px; }
        .panel[hidden] { display: none; }
        h1, h2 { font-size: 19px; margin: 0; letter-spacing: -0.01em; }
        h1:focus, h2:focus { outline: none; }
        .lede { color: #64748b; font-size: 14px; margin: 6px 0 0; }
        fieldset { border: 0; margin: 20px 0 0; padding: 0; }
        legend { font-weight: 700; font-size: 14px; margin-bottom: 10px; padding: 0; }
        .mode-card {
            display: flex; gap: 14px; align-items: flex-start; padding: 16px; margin-bottom: 12px;
            border: 2px solid #e2e8f0; border-radius: 12px; background: #fff; cursor: pointer; min-height: 56px;
        }
        .mode-card:hover { border-color: #cbd5e1; }
        .mode-card.selected { border-color: #047857; background: #ecfdf5; box-shadow: 0 0 0 3px rgba(4,120,87,.15); }
        .mode-card input { width: 20px; height: 20px; margin-top: 2px; accent-color: #047857; flex: none; }
        .mode-head { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
        .mode-title { font-weight: 700; }
        .badge { font-size: 12px; font-weight: 700; padding: 2px 8px; border-radius: 999px; background: #f1f5f9; color: #475569; }
        .badge-selected { background: #047857; color: #fff; display: none; }
        .mode-card.selected .badge-selected { display: inline-block; }
        .mode-desc { color: #475569; font-size: 14px; margin: 6px 0 0; }
        .field { margin-top: 20px; }
        .field label { display: block; font-size: 14px; font-weight: 600; margin-bottom: 6px; }
        .field input, .field select {
            width: 100%; min-height: 48px; padding: 10px 12px; font: inherit; font-size: 15px;
            border: 1px solid #cbd5e1; border-radius: 10px; background: #fff; color: #0f172a;
        }
        .field input:focus, .field select:focus, button:focus-visible, .mode-card:focus-within {
            outline: 3px solid rgba(4,120,87,.35); outline-offset: 1px;
        }
        .hint { color: #64748b; font-size: 13px; margin: 6px 0 0; }
        .key-row { position: relative; }
        .key-row input { padding-right: 76px; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 14px; }
        .key-toggle {
            position: absolute; right: 6px; top: 50%; transform: translateY(-50%);
            min-height: 40px; min-width: 60px; border: 0; border-radius: 8px; background: transparent;
            color: #475569; font: inherit; font-size: 13px; font-weight: 600; cursor: pointer;
        }
        .notice { padding: 14px; border-radius: 10px; background: #ecfdf5; border: 1px solid #a7f3d0; color: #064e3b; font-size: 14px; margin-top: 20px; }
        .notice[hidden] { display: none; }
        .actions {
            position: sticky; bottom: 0; z-index: 10; background: #fff; border-top: 1px solid #e2e8f0;
            border-radius: 0 0 14px 14px; box-shadow: 0 -6px 16px rgba(15,23,42,.06);
            padding: 14px 24px; display: flex; align-items: center; justify-content: space-between; gap: 12px;
        }
        .btn {
            min-height: 48px; padding: 10px 20px; border-radius: 10px; border: 1px solid transparent;
            font: inherit; font-size: 15px; font-weight: 600; cursor: pointer;
        }
        .btn-primary { background: #0f172a; color: #fff; }
        .btn-primary:hover:not(:disabled) { background: #1e293b; }
        .btn-primary:disabled { opacity: 0.45; cursor: not-allowed; }
        .btn-ghost { background: transparent; color: #475569; }
        .btn-ghost:hover { background: #f1f5f9; color: #0f172a; }
        .btn-danger-ghost:hover { background: #fff1f2; color: #be123c; }
        .sr-only { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
        @media (max-width: 640px) {
            main { padding: 20px 12px 32px; }
            .panel { padding: 18px; }
            .actions { padding: 12px 18px; }
            .header-email, .brand span { display: none; }
            .step-pill { padding: 10px; font-size: 13px; }
        }
    </style>
</head>
<body>
    <header>
        <div class="brand">
            <img src="<?= e(base_url('assets/logo-bubble-click.svg')) ?>" alt="" width="32" height="32">
            <strong>WhatsGateway</strong>
            <span>/ Initial Setup</span>
        </div>
        <div class="header-actions">
            <span class="header-email"><?= e((string) ($user['email'] ?? '')) ?></span>
            <form method="post" action="<?= e(base_url('index.php?page=onboarding-save')) ?>">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="skip" value="1">
                <button type="submit" class="btn btn-ghost" title="Skip setup. Auto-replies stay off (API-only mode).">Skip setup</button>
            </form>
            <form method="post" action="<?= e(base_url('index.php?page=logout')) ?>">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <button type="submit" class="btn btn-ghost btn-danger-ghost">Sign out</button>
            </form>
        </div>
    </header>

    <main>
        <div class="wrap">
            <?php foreach (flashes() as $flash): ?>
                <div class="flash flash-<?= $flash['type'] === 'success' ? 'success' : 'error' ?>" role="<?= $flash['type'] === 'success' ? 'status' : 'alert' ?>">
                    <?= e($flash['message']) ?>
                </div>
            <?php endforeach; ?>

            <?php if ($isPreview): ?>
                <div class="flash flash-success" role="status">
                    Preview only — this workspace is already set up, so saving here will not change your settings. Use Settings to change mode or AI keys.
                </div>
            <?php endif; ?>

            <p class="hint" style="margin:0 0 10px">2 short steps, about a minute. The AI provider step is optional.</p>
            <ol class="stepper" aria-label="Setup progress">
                <li>
                    <button type="button" class="step-pill" data-step-pill="1" aria-current="step">
                        <span class="step-num" aria-hidden="true">1</span> Workspace Mode
                    </button>
                </li>
                <li>
                    <button type="button" class="step-pill" data-step-pill="2" disabled>
                        <span class="step-num" aria-hidden="true">2</span> AI Provider <span class="badge">Optional</span>
                    </button>
                </li>
            </ol>

            <form id="onboardingForm" method="post" action="<?= e(base_url('index.php?page=onboarding-save')) ?>" class="card" novalidate>
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">

                <section class="panel" data-step="1" aria-labelledby="step1Heading">
                    <h1 id="step1Heading" tabindex="-1"><span class="sr-only">Step 1 of 2: </span>How do you plan to use this workspace?</h1>
                    <p class="lede">Choose one to continue. Nothing is pre-selected, and you can change this later in Settings — changing mode resets chat sessions, so pick the one that matches this number.</p>

                    <fieldset>
                        <legend>Workspace mode</legend>

                        <label class="mode-card" for="mode_personal">
                            <input type="radio" id="mode_personal" name="workspace_mode" value="personal" required <?= $savedMode === 'personal' ? 'checked' : '' ?>>
                            <span>
                                <span class="mode-head">
                                    <span class="mode-title">Personal Assistant</span>
                                    <span class="badge">Private Number</span>
                                    <span class="badge badge-selected">Selected</span>
                                </span>
                                <span class="mode-desc">For your own number. The assistant replies as your personal assistant, with reminders, memory and your personal tools. Customer queues stay hidden.</span>
                            </span>
                        </label>

                        <label class="mode-card" for="mode_support">
                            <input type="radio" id="mode_support" name="workspace_mode" value="support" required <?= $savedMode === 'support' ? 'checked' : '' ?>>
                            <span>
                                <span class="mode-head">
                                    <span class="mode-title">Customer Support Agent</span>
                                    <span class="badge">Business Number</span>
                                    <span class="badge badge-selected">Selected</span>
                                </span>
                                <span class="mode-desc">For a business number. Incoming customer messages get automatic AI replies from your knowledge base, with live-chat handover and escalation alerts. Only choose this for a number customers message.</span>
                            </span>
                        </label>

                        <label class="mode-card" for="mode_api_only">
                            <input type="radio" id="mode_api_only" name="workspace_mode" value="api_only" required <?= $savedMode === 'api_only' ? 'checked' : '' ?>>
                            <span>
                                <span class="mode-head">
                                    <span class="mode-title">REST API &amp; Webhooks Only</span>
                                    <span class="badge">No Auto-Reply</span>
                                    <span class="badge badge-selected">Selected</span>
                                </span>
                                <span class="mode-desc">No AI replies at all. Use the HTTP messaging API and webhook callbacks from your own code. This is also what Skip setup chooses.</span>
                            </span>
                        </label>
                    </fieldset>

                    <div class="field" id="ownerNameField">
                        <label for="ownerNameInput">Display or organisation name</label>
                        <input type="text" id="ownerNameInput" name="owner_name" maxlength="100"
                               value="<?= e($defaultName) ?>" autocomplete="organization"
                               placeholder="Your name or organisation name">
                        <p class="hint">Used to identify you or your organisation in automated conversations.</p>
                    </div>
                </section>

                <section class="panel" data-step="2" aria-labelledby="step2Heading" hidden>
                    <h2 id="step2Heading" tabindex="-1"><span class="sr-only">Step 2 of 2: </span>Configure an AI provider (optional)</h2>
                    <p class="lede">Add an API key now to enable automated responses, or leave it blank and configure it later in Settings.</p>

                    <div id="apiOnlyHint" class="notice" hidden>
                        <strong>Ready for REST API &amp; Webhooks.</strong>
                        You selected API-only mode, so AI agents and auto-replies stay disabled. Complete setup to generate your API keys.
                    </div>

                    <div id="aiKeyFields">
                        <div class="field">
                            <label for="aiProviderSelect">Provider</label>
                            <select id="aiProviderSelect" name="ai_provider">
                                <option value="gemini" <?= $savedProvider === 'gemini' ? 'selected' : '' ?>>Google Gemini</option>
                                <option value="groq" <?= $savedProvider === 'groq' ? 'selected' : '' ?>>Groq</option>
                                <option value="openrouter" <?= $savedProvider === 'openrouter' ? 'selected' : '' ?>>OpenRouter</option>
                            </select>
                        </div>

                        <div class="field">
                            <label for="aiApiKeyInput">API key <span class="hint">(optional)</span></label>
                            <div class="key-row">
                                <input type="password" id="aiApiKeyInput" name="ai_api_key"
                                       autocomplete="off" autocapitalize="off" spellcheck="false"
                                       placeholder="Paste API key or leave blank to skip">
                                <button type="button" id="toggleKeyVisibility" class="key-toggle"
                                        aria-pressed="false" aria-controls="aiApiKeyInput">Show</button>
                            </div>
                            <p class="hint">Keys are encrypted before storage and are never shown again. Messaging APIs, webhooks and WhatsApp pairing work without an AI key.</p>
                        </div>
                    </div>

                    <div class="notice" id="nextStepNotice">
                        <strong>Next, right after setup:</strong>
                        <span id="nextStepText">connect your WhatsApp number, then send yourself a test message to confirm everything works.</span>
                    </div>
                </section>

                <div class="actions">
                    <button type="button" id="backBtn" class="btn btn-ghost" hidden>Back</button>
                    <span id="actionsSpacer"></span>
                    <button type="button" id="continueBtn" class="btn btn-primary" disabled>Continue</button>
                    <button type="submit" id="completeBtn" class="btn btn-primary" hidden>Complete Setup</button>
                </div>
            </form>
        </div>
    </main>

    <script>
    (function () {
        'use strict';
        var currentStep = 1;
        var form = document.getElementById('onboardingForm');
        var continueBtn = document.getElementById('continueBtn');
        var completeBtn = document.getElementById('completeBtn');
        var backBtn = document.getElementById('backBtn');
        var ownerField = document.getElementById('ownerNameField');
        var ownerInput = document.getElementById('ownerNameInput');
        var apiHint = document.getElementById('apiOnlyHint');
        var aiFields = document.getElementById('aiKeyFields');

        var DRAFT_KEY = 'whatsgateway-onboarding-draft';
        function saveDraft() {
            try {
                sessionStorage.setItem(DRAFT_KEY, JSON.stringify({
                    workspace_mode: selectedMode(),
                    owner_name: ownerInput.value,
                    ai_provider: document.getElementById('aiProviderSelect').value
                }));
            } catch (e) { /* storage unavailable: draft is best-effort */ }
        }
        function restoreDraft() {
            // Server-preserved input (after a validation error) wins.
            if (selectedMode() !== '') { return; }
            try {
                var draft = JSON.parse(sessionStorage.getItem(DRAFT_KEY) || 'null');
                if (!draft) { return; }
                var radio = form.querySelector('input[name="workspace_mode"][value="' + draft.workspace_mode + '"]');
                if (radio) { radio.checked = true; }
                if (draft.owner_name && ownerInput.value.trim() === '') { ownerInput.value = draft.owner_name; }
                if (draft.ai_provider) { document.getElementById('aiProviderSelect').value = draft.ai_provider; }
            } catch (e) { /* ignore malformed draft */ }
        }

        function selectedMode() {
            var checked = form.querySelector('input[name="workspace_mode"]:checked');
            return checked ? checked.value : '';
        }

        function syncMode() {
            var mode = selectedMode();
            form.querySelectorAll('.mode-card').forEach(function (card) {
                var radio = card.querySelector('input[name="workspace_mode"]');
                card.classList.toggle('selected', !!(radio && radio.checked));
            });
            // Explicit choice required: no mode, no Continue.
            continueBtn.disabled = mode === '';
            ownerField.hidden = mode === 'api_only';
            apiHint.hidden = mode !== 'api_only';
            aiFields.hidden = mode === 'api_only';
            completeBtn.textContent = mode === 'api_only' ? 'Complete Setup (API Gateway)' : 'Complete Setup';
            document.getElementById('nextStepText').textContent = mode === 'api_only'
                ? 'generate an API key, then make one test API call to confirm the gateway responds.'
                : 'connect your WhatsApp number, then send yourself a test message to confirm everything works.';
            saveDraft();
        }

        function goToStep(step, focus) {
            // No jumping ahead: step 2 needs a chosen mode first.
            if (step === 2 && selectedMode() === '') {
                return;
            }
            currentStep = step;
            form.querySelectorAll('.panel').forEach(function (panel) {
                panel.hidden = Number(panel.getAttribute('data-step')) !== step;
            });
            document.querySelectorAll('.step-pill').forEach(function (pill) {
                var pillStep = Number(pill.getAttribute('data-step-pill'));
                pill.classList.toggle('done', pillStep < step);
                if (pillStep === step) {
                    pill.setAttribute('aria-current', 'step');
                } else {
                    pill.removeAttribute('aria-current');
                }
                // Future steps stay disabled until reached; past steps are
                // reachable to go back and change the choice.
                pill.disabled = pillStep > step;
                var num = pill.querySelector('.step-num');
                if (num) { num.textContent = pillStep < step ? '\u2713' : String(pillStep); }
            });
            backBtn.hidden = step === 1;
            continueBtn.hidden = step !== 1;
            completeBtn.hidden = step !== 2;
            if (focus !== false) {
                var heading = document.getElementById(step === 1 ? 'step1Heading' : 'step2Heading');
                if (heading) { heading.focus(); }
            }
        }

        form.querySelectorAll('input[name="workspace_mode"]').forEach(function (radio) {
            radio.addEventListener('change', syncMode);
        });
        ownerInput.addEventListener('input', saveDraft);
        document.getElementById('aiProviderSelect').addEventListener('change', saveDraft);
        document.querySelectorAll('.step-pill').forEach(function (pill) {
            pill.addEventListener('click', function () {
                goToStep(Number(pill.getAttribute('data-step-pill')));
            });
        });
        continueBtn.addEventListener('click', function () { goToStep(2); });
        backBtn.addEventListener('click', function () { goToStep(1); });

        var toggleBtn = document.getElementById('toggleKeyVisibility');
        var keyInput = document.getElementById('aiApiKeyInput');
        toggleBtn.addEventListener('click', function () {
            var show = keyInput.type === 'password';
            keyInput.type = show ? 'text' : 'password';
            toggleBtn.textContent = show ? 'Hide' : 'Show';
            toggleBtn.setAttribute('aria-pressed', show ? 'true' : 'false');
            keyInput.focus();
        });

        form.addEventListener('submit', function (event) {
            if (selectedMode() === '') {
                event.preventDefault();
                goToStep(1);
                return;
            }
            // Prevent double-submit / duplicate key rows.
            try { sessionStorage.removeItem(DRAFT_KEY); } catch (e) {}
            completeBtn.disabled = true;
            completeBtn.textContent = 'Saving…';
            continueBtn.disabled = true;
            backBtn.disabled = true;
        });

        restoreDraft();
        syncMode();
        goToStep(1, false);
    })();
    </script>
</body>
</html>
