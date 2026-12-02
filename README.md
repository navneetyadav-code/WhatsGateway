<p align="center">
  <a href="https://whatsgateway.onrender.com" target="_blank" rel="noopener noreferrer">
    <img src="public/assets/logo_white.png" alt="WhatsGateway Logo" width="112" style="border-radius: 50%;">
  </a>
</p>

<h1 align="center">WhatsGateway</h1>

<p align="center">
  <strong>Your self-hosted WhatsApp API. Your infrastructure. Your control.</strong><br>
  An open-source WhatsApp REST API gateway and web dashboard for developers and teams —<br>
  no per-conversation fees, no template approvals, no credit card required.
</p>

<p align="center">
  <a href="https://github.com/navneetyadav-code/WhatsGateway/stargazers"><img src="https://img.shields.io/github/stars/navneetyadav-code/WhatsGateway?style=for-the-badge&logo=github&color=gold" alt="GitHub Stars"></a>
  <a href="https://github.com/navneetyadav-code/WhatsGateway/network/members"><img src="https://img.shields.io/github/forks/navneetyadav-code/WhatsGateway?style=for-the-badge&logo=github&color=blue" alt="GitHub Forks"></a>
  <a href="LICENSE"><img src="https://img.shields.io/badge/License-MIT-blue.svg?style=for-the-badge" alt="License: MIT"></a>
  <a href="https://www.php.net/"><img src="https://img.shields.io/badge/PHP-8.2%2B-777BB4.svg?style=flat-square&logo=php&logoColor=white" alt="PHP 8.2+"></a>
  <a href="https://nodejs.org/"><img src="https://img.shields.io/badge/Node.js-18%2B-339933.svg?style=flat-square&logo=node.js&logoColor=white" alt="Node.js 18+"></a>
  <a href="https://github.com/WhiskeySockets/Baileys"><img src="https://img.shields.io/badge/Engine-Baileys%20v7-25D366.svg?style=flat-square&logo=whatsapp&logoColor=white" alt="Baileys v7"></a>
  <a href="docker-compose.yml"><img src="https://img.shields.io/badge/Docker-Ready-2496ED.svg?style=flat-square&logo=docker&logoColor=white" alt="Docker Ready"></a>
</p>

<p align="center">
  <a href="#quick-start"><b>Quick Start</b></a> •
  <a href="#send-your-first-message"><b>First Message</b></a> •
  <a href="#api-reference"><b>API</b></a> •
  <a href="#webhooks"><b>Webhooks</b></a> •
  <a href="#ai-assistant-studio"><b>AI Studio</b></a> •
  <a href="#production"><b>Production</b></a> •
  <a href="#faq"><b>FAQ</b></a> •
  <a href="https://whatsgateway.onrender.com" target="_blank"><b>Live Site</b></a>
</p>

---

## What is WhatsGateway?

WhatsGateway is a self-hosted WhatsApp REST API gateway with a web management dashboard, built with **PHP 8.2+**, **Node.js (Baileys v7)**, and **MySQL / MariaDB / TiDB**.

Pair any WhatsApp number by scanning a QR code, then send texts, media, OTPs, and notifications from your own server. It accepts both a clean flat JSON format and official **Meta WhatsApp Cloud API payloads**, so existing Meta-based integrations can switch without code rewrites.

> The software is free under the MIT License. Hosting is yours — a VPS, local machine, or cloud database. WhatsGateway is an unofficial gateway built on the WhatsApp Web multi-device protocol; see the [disclaimer](#license--disclaimer).

## Why WhatsGateway?

|  | WhatsGateway | Meta Cloud API / Twilio |
| :--- | :--- | :--- |
| **Cost** | Free & open source (MIT) | Per-conversation / per-message fees |
| **Onboarding** | Scan a QR code, ~2 minutes | Business verification, days to weeks |
| **Templates** | Freeform text & media, instant | Strict template pre-approval |
| **Data** | 100% on your own servers | Hosted by the provider |
| **Meta payloads** | Drop-in: `POST /v20.0/{id}/messages` | Native (Meta) / proprietary (Twilio) |
| **Dashboard & AI** | Included: live chat, AI agent, memory | Not included |

## Features

- **Messaging** — Text with WhatsApp formatting, images, video, audio, documents (PDF, DOCX, XLSX…), multi-file attachments, and push-to-talk voice notes (`"ptt": true`). Media by URL, Base64, or multipart upload (up to 20 MB).
- **Developer API** — One REST endpoint, `X-API-Key` or Bearer auth, Meta Cloud API drop-in route, health probe (`GET /api/health.php`), and zero-dependency quickstarts in Python, Node.js, PHP, Go, and Java.
- **AI Assistant Studio** — Multi-model replies (Gemini, Groq, OpenRouter) with dual-tier memory, Top-K fact retrieval, few-shot training, negative guardrails, and custom function-calling tools with 1-click presets.
- **Live Chat** — Browser inbox at `/live-chat` with 1-click human takeover, urgency sound alerts, and CSAT surveys.
- **Reliable queue** — Async FIFO queue with retry backoff, dead-letter tracking, offline resilience, and humanized typing presence with randomized delays.
- **Security** — SHA-256 hashed API keys, per-key rate limits, SSRF protection on media/webhook URLs, HMAC-signed webhooks, rejection of phone numbers in query strings, and hardened uploads.

<a id="quick-start"></a>
## Quick Start

### Docker (recommended)

```bash
git clone https://github.com/navneetyadav-code/WhatsGateway.git
cd WhatsGateway
docker compose up -d
```

Open **http://localhost:8080**. On first launch, set `INITIAL_ADMIN_EMAIL` and `INITIAL_ADMIN_PASSWORD` in your environment to create the dashboard admin account.

### Pair your WhatsApp number

1. In the dashboard, open **Device** (`/device`) and click **Connect**.
2. On your phone: **WhatsApp → Linked Devices → Link a Device**.
3. Scan the QR code. When the session shows `connected`, you are ready.

<details>
<summary><b>Manual setup (PHP + Node.js + MySQL)</b></summary>

**Prerequisites:** PHP 8.2+ (`pdo_mysql`, `curl`, `mbstring`, `openssl`, `fileinfo`, `json`), Node.js 18+/20+, MySQL 8.0+ / MariaDB 10.4+ / TiDB Cloud, Apache 2.4+ (`mod_rewrite`, `mod_headers`) or Nginx.

```bash
git clone https://github.com/navneetyadav-code/WhatsGateway.git
cd WhatsGateway

cp .env.example .env
# Edit .env: database credentials, APP_PUBLIC_URL, WORKER_TOKEN

php scripts/migrate.php

cd worker && npm install && npm start
# Windows instead: start-worker.bat start
```

Schema source: [`schema.sql`](schema.sql). Migrations are non-destructive and safe to re-run.

</details>

<a id="send-your-first-message"></a>
## Send Your First Message

Create an API key in **API Keys** (`/api-keys`), then:

```bash
curl -X POST "http://localhost:8080/api/send.php" \
  -H "Content-Type: application/json" \
  -H "X-API-Key: wa_live_YOUR_API_KEY_HERE" \
  -d '{
    "to": "919876543210",
    "message": "Hello from WhatsGateway!",
    "humanize": true
  }'
```

`200 OK` means the message is **queued** for delivery:

```json
{
  "ok": true,
  "status": "queued",
  "message_id": 142,
  "request_id": "9d8e7a6b5c4f1e2d3c4b5a6f",
  "recipient": "919876543210",
  "type": "text",
  "has_media": false,
  "messaging_product": "whatsapp",
  "contacts": [{ "input": "919876543210", "wa_id": "919876543210" }],
  "messages": [{ "id": "142", "message_status": "accepted" }]
}
```

<a id="api-reference"></a>
## API Reference

**Endpoints**

- `POST /api/send.php` — primary send endpoint
- `POST /v20.0/{phone_number_id}/messages` — Meta Cloud API drop-in
- `GET /api/health.php` — health probe (no auth)
- Contacts: `GET|POST|DELETE /api/contacts.php`, `POST /api/contacts-batch.php`, `POST /api/contacts-delete.php`

**Auth:** `X-API-Key: wa_live_...` or `Authorization: Bearer wa_live_...`. Never put phone numbers in query strings — the API rejects them with `400` to keep PII out of server logs.

| Field | Required | Description |
| :--- | :---: | :--- |
| `to` | Yes | Recipient with country code, e.g. `919876543210` |
| `message` | If no media | Message text or media caption |
| `media_url` | No | Public HTTP/HTTPS media URL (SSRF-checked, 20 MB max) |
| `type` | No | `text`, `image`, `document`, `video`, or `audio` |
| `base64` | No | Base64 / Data URI file payload |
| `filename` | No | File name for documents, e.g. `Invoice_8492.pdf` |
| `ptt` | No | `true` sends audio as a voice note |
| `humanize` | No | Typing presence + human-like delay before sending |
| `priority` | No | `urgent`/`high`, `bulk`/`low`, or `1`–`100` |

<details>
<summary><b>Meta Cloud API format</b></summary>

```bash
curl -X POST "http://localhost:8080/v20.0/100012345/messages" \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer wa_live_YOUR_API_KEY_HERE" \
  -d '{
    "messaging_product": "whatsapp",
    "recipient_type": "individual",
    "to": "919876543210",
    "type": "text",
    "text": { "preview_url": false, "body": "Hello via Meta format!" }
  }'
```

</details>

<details>
<summary><b>Send a document</b></summary>

```bash
curl -X POST "http://localhost:8080/api/send.php" \
  -H "Content-Type: application/json" \
  -H "X-API-Key: wa_live_YOUR_API_KEY_HERE" \
  -d '{
    "to": "919876543210",
    "type": "document",
    "media_url": "https://example.com/Monthly_Statement.pdf",
    "caption": "Your monthly statement is ready.",
    "filename": "Monthly_Statement.pdf"
  }'
```

Multipart uploads also work: `-F "to=919876543210" -F "file=@brochure.jpg"`.

</details>

**Common responses:** `200` queued · `400` malformed request or phone in query string · `401` bad/missing API key · `409` device not connected · `422` missing recipient or message/media · `429` rate limit exceeded · `502` worker offline (start the worker).

**Quickstarts:** zero-dependency clients in [`quickstart/`](quickstart/) — [Python](quickstart/python/), [Node.js](quickstart/nodejs/), [PHP](quickstart/php/), [Go](quickstart/go/), [Java](quickstart/java/).

<a id="webhooks"></a>
## Webhooks

Set an HTTPS URL in **Webhooks** (`/webhooks`) to receive delivery and inbound-message events. Each dispatch is HMAC-SHA256 signed: `X-WA-Hub-Signature` carries the hex digest, and `X-Hub-Signature-256` carries `sha256=<digest>`.

```php
$payload  = file_get_contents('php://input');
$expected = hash_hmac('sha256', $payload, $yourWebhookSecret);

if (!hash_equals($expected, $_SERVER['HTTP_X_WA_HUB_SIGNATURE'] ?? '')) {
    http_response_code(403);
    exit('Invalid signature');
}
```

<a id="ai-assistant-studio"></a>
## AI Assistant Studio

- **Memory** — Short-term dialogue context (45-minute inactivity decay) plus a persistent per-contact fact notebook. Only the Top-3 relevant facts (< 120 tokens) are injected per reply. Users can say *"Remember that…"* or *"Forget my…"*.
- **Training** — Golden Q&A pairs and negative guardrails (e.g. *"never quote discounts above 15%"*) from the dashboard, no fine-tuning needed.
- **Tools** — Custom REST/webhook tools with RBAC, cURL import, and ZIP export/import with Zip-Slip, Zip-Bomb, and SSRF sandboxing. Presets: web search, math, weather, business hours, CRM leads, and two-phase email drafting with owner confirmation.

<a id="production"></a>
## Production

1. Set `APP_ENV=production`, a random `WORKER_TOKEN` (32+ chars), and `APP_SECURE_COOKIES=true` behind HTTPS.
2. Set `ENABLE_REGISTRATION=false` and `ENABLE_TEST_PAGE=false`.
3. Set `APP_PUBLIC_URL=https://your-domain.com` (leave `APP_BASE_PATH` empty at root).
4. Create the first admin with `INITIAL_ADMIN_EMAIL` / `INITIAL_ADMIN_PASSWORD` (12+ chars), then remove those variables.
5. Verify `GET /api/health.php` returns `"status": "healthy"`.

**Render / Railway + TiDB:** deploy the included [`Dockerfile`](Dockerfile), set `DB_HOST`, `DB_PORT=4000`, `DB_NAME`, `DB_USER`, `DB_PASSWORD`, `DB_SSL=true`, plus the variables above. Migrations run on startup.

**Keep the worker running:** `pm2 start worker/server.mjs --name whatsapp-worker` on Linux, or `start-worker.bat start|stop|restart|status` on Windows.

**Essential `.env` variables** — full template in [`.env.example`](.env.example):

| Variable | Purpose |
| :--- | :--- |
| `APP_ENV`, `APP_PUBLIC_URL`, `APP_BASE_PATH` | Environment and public URL |
| `APP_KEY`, `WORKER_TOKEN` | Encryption key and PHP↔worker shared secret |
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD`, `DB_SSL` | MySQL / MariaDB / TiDB connection |
| `ENABLE_REGISTRATION`, `ENABLE_TEST_PAGE` | Lock down sign-ups and test tools |
| `SEND_DELAY_MS`, `QUEUE_POLL_MS` | Anti-ban pacing and queue polling |
| `DEFAULT_COUNTRY_CODE` | Prefix for numbers without `+` |

### Anti-ban & limitations

- Keep `"humanize": true`, message only opted-in users, warm up new numbers gradually (start ~20–50/day), and set conservative per-key rate limits.
- Your paired phone must keep WhatsApp installed; if linked devices are logged out, re-scan the QR code.
- WhatsApp Web emulation covers text, media, and documents. Meta Catalog / WhatsApp Pay flows need Meta's official Cloud API.

<a id="faq"></a>
## FAQ

**Is it really free?** Yes — MIT-licensed software with no per-message fees. You only run your own host/server.

**Do I need Meta Business verification?** No. WhatsGateway pairs through WhatsApp Web multi-device (Baileys): scan a QR code with any personal or Business number. No developer account or credit card.

**Can I reuse Meta Cloud API code?** Yes — point it at `POST /v20.0/{phone_number_id}/messages` with your WhatsGateway key as the Bearer token.

**Can I run it with Docker?** Yes — `docker compose up -d` starts PHP 8.2, Node.js 20, and MySQL 8.0.

**Where is my data?** On your server: sessions in your session directory, messages and contacts in your MySQL/TiDB database.

## Contributing

Questions and ideas: [Discussions](https://github.com/navneetyadav-code/WhatsGateway/discussions). Bugs: [Issues](https://github.com/navneetyadav-code/WhatsGateway/issues). Pull requests: see [CONTRIBUTING.md](CONTRIBUTING.md), and run `php -l` on changed PHP files plus `node --check worker/server.mjs` before submitting.

If WhatsGateway saves you time or SaaS fees, a [star on GitHub](https://github.com/navneetyadav-code/WhatsGateway/stargazers) helps other developers find it.

<a id="license--disclaimer"></a>
## License & Disclaimer

Licensed under the [MIT License](LICENSE).

WhatsGateway is an independent, unofficial open-source gateway powered by [@whiskeysockets/baileys](https://github.com/WhiskeySockets/Baileys). It is **not affiliated with, authorized, or endorsed by Meta Platforms, Inc. or WhatsApp LLC**. "WhatsApp" and related marks are trademarks of WhatsApp LLC / Meta Platforms, Inc. Use it for personal, educational, and authorized business automation in compliance with applicable terms and local regulations.

---

<p align="center">
  <strong>WhatsGateway</strong> — built by <a href="https://github.com/navneetyadav-code">Navneet Kumar Yadav</a> and the open-source community.
</p>
