<p align="center">
  <a href="https://whatsgateway.duckdns.org">
    <img src="public/assets/social-preview.png" alt="WhatsGateway — Open-Source WhatsApp API and AI Agent Gateway" width="720">
  </a>
</p>

<p align="center">
  <strong>Self-hosted WhatsApp API, dashboard, and personal assistant — on your own server.</strong><br>
  Pair your number once, then send, automate, and track messages from your own stack. No per-message fees, no template approvals.
</p>

<p align="center">
  <a href="https://github.com/navneetyadav-code/WhatsGateway/stargazers"><img src="https://img.shields.io/github/stars/navneetyadav-code/WhatsGateway?style=flat-square&logo=github&color=gold" alt="GitHub Stars"></a>
  <a href="https://www.php.net/"><img src="https://img.shields.io/badge/PHP-8.4%2B-777BB4?style=flat-square&logo=php&logoColor=white" alt="PHP 8.4+"></a>
  <a href="https://nodejs.org/"><img src="https://img.shields.io/badge/Node.js-18%2B%20%7C%2020%2B-339933?style=flat-square&logo=node.js&logoColor=white" alt="Node.js"></a>
  <a href="https://github.com/WhiskeySockets/Baileys"><img src="https://img.shields.io/badge/Engine-Baileys%20v7-25D366?style=flat-square&logo=whatsapp&logoColor=white" alt="Baileys Engine"></a>
  <a href="Dockerfile"><img src="https://img.shields.io/badge/Docker-Ready-2496ED?style=flat-square&logo=docker&logoColor=white" alt="Docker Ready"></a>
  <a href="LICENSE"><img src="https://img.shields.io/badge/License-MIT-blue?style=flat-square" alt="MIT License"></a>
</p>

<p align="center">
  <a href="https://whatsgateway.duckdns.org"><strong>Live site</strong></a> ·
  <a href="#quick-start">Quick start</a> ·
  <a href="#send-your-first-message">API example</a> ·
  <a href="https://whatsgateway.duckdns.org/docs">API docs</a> ·
  <a href="quickstart/">Quickstart scripts</a>
</p>

---

## What it looks like

<table>
  <tr>
    <td width="50%">
      <img src="https://raw.githubusercontent.com/navneetyadav-code/WhatsGateway/private-deploy/public/assets/home/shot-api-1200.webp" alt="Creating a scoped API key with rate limits in the WhatsGateway dashboard">
      <br><sub><strong>Scoped API keys</strong> — send/read/contacts scopes with per-minute, per-hour, and per-day limits.</sub>
    </td>
    <td width="50%">
      <img src="https://raw.githubusercontent.com/navneetyadav-code/WhatsGateway/private-deploy/public/assets/home/shot-ai-1200.webp" alt="Personal AI assistant settings in the WhatsGateway dashboard">
      <br><sub><strong>Personal AI assistant</strong> — instructions, model settings, and guest screening on your own number.</sub>
    </td>
  </tr>
</table>

> **Try the interactive simulation** — the [live homepage](https://whatsgateway.duckdns.org) runs a looping code-to-phone simulation: an API call goes out, the message lands in a WhatsApp chat, and the AI assistant drafts, waits for approval, and confirms — all animated in your browser, no sign-up needed.

## What you can do with it

- **OTPs and alerts** — login codes, order confirmations, shipping updates, payment receipts, with no per-message invoice.
- **Documents and media** — invoices (PDF), images, videos, and voice notes up to 20 MB, via URL, Base64, or file upload.
- **Meta Cloud drop-in** — already using the official WhatsApp Cloud API payload? Point it here and keep the payload unchanged.
- **AI assistant on your number** — replies with contact memory, keyword rules, and custom REST/webhook tools (Gemini, Groq, or OpenRouter).
- **Webhooks** — HMAC-SHA256 signed callbacks for incoming messages and delivery status.

## Why self-hosted?

| | WhatsGateway | Meta Cloud / SaaS brokers |
| :--- | :--- | :--- |
| **Cost** | Free, MIT open source. Your only bill is your server | Per-conversation charges, plus broker markup |
| **Setup** | Minutes — QR scan or pairing code | Business verification and template approval first |
| **Your data** | Sessions, contacts, and keys stay on your server | Hosted on their platform |
| **API format** | Flat JSON **and** Meta Cloud drop-in (`/v20.0/.../messages`) | Native / proprietary only |
| **Dashboard** | Included — device, contacts, assistant, queue, webhooks | API only / basic logs |

Honest note: this is an unofficial API built on WhatsApp Web multi-device (Baileys). There is no Meta Business verification and no official-API protection — it is your number, so run it responsibly and message people who opted in.

## Features

- **One-call REST API** from Python, Node.js, PHP, Go, Java, or cURL — `X-API-Key` or `Authorization: Bearer` auth, flat JSON or Meta payload.
- **Rich media and voice notes** — text, images, video, PDF/documents, multi-file, push-to-talk (`ptt: true`), up to 20 MB.
- **Paced queue with anti-ban guardrails** — humanized typing presence, configurable send delays, per-key rate limits, opt-out checks, safe retries. See [Keeping your number safe](#keeping-your-number-safe).
- **Contacts and groups** — CSV, vCard, and Google Contacts import/sync; message contacts, groups, or direct numbers.
- **Security built in** — API keys stored as SHA-256 hashes, phone numbers blocked in URL query strings, HMAC-signed webhooks, SSRF-filtered media URLs.

---

<a id="quick-start"></a>
## Quick start

### Option A: Docker Compose (easiest)

Runs PHP, Apache, the Node.js worker, and MySQL together:

```bash
git clone https://github.com/navneetyadav-code/WhatsGateway.git
cd WhatsGateway
docker compose up -d
```

Open **http://localhost:8080**.

> **First-time login:** public sign-up is off by default. Before `docker compose up -d`, add `INITIAL_ADMIN_EMAIL` and `INITIAL_ADMIN_PASSWORD` (12+ characters) under `app.environment` in `docker-compose.yml` so your admin account is created automatically.

### Option B: Manual setup (VPS, XAMPP, etc.)

**You need:** PHP 8.4+ (`pdo_mysql`, `curl`, `mbstring`, `openssl`, `fileinfo`, `zip`), Node.js 18/20+, MySQL 8.0+ / MariaDB 10.4+ / TiDB, Apache or Nginx.

```bash
git clone https://github.com/navneetyadav-code/WhatsGateway.git
cd WhatsGateway
cp .env.example .env        # then edit .env for your setup
php scripts/migrate.php     # create the database tables
cd worker && npm install && cd ..
```

> **Local setup note:** `.env.example` is pre-filled for production/TiDB. For local MySQL (XAMPP), set `APP_ENV=local`, `DB_HOST=127.0.0.1`, `DB_PORT=3306`, `DB_USER=root`, `DB_PASSWORD=`, `DB_SSL=false`, `APP_SECURE_COOKIES=false`, and `APP_PUBLIC_URL` to your local URL.

Start the worker: `start-worker.bat start` on Windows, or `cd worker && npm start` on Linux/macOS.

### Connect your WhatsApp number

1. Log in and open **Device** (`/device`).
2. Click **Connect** and scan the QR code (WhatsApp → Linked Devices), or use **Pair with Phone Number**.
3. When it says **connected**, open **API Keys** (`/api-keys`) and generate a key.

---

<a id="send-your-first-message"></a>
## Send your first message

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

Response (`200 OK`) — the message is queued and tracked until delivered:

```json
{
  "ok": true,
  "status": "queued",
  "message_id": 142,
  "recipient": "919876543210",
  "type": "text",
  "messages": [{ "id": "wamid.2bad39f34245353e31eeeec923ce4aa5", "message_status": "accepted" }]
}
```

### Endpoints

| Endpoint | Method | What it does |
| :--- | :---: | :--- |
| `/api/send.php` | `POST` | Queue text, `media_url`, Base64, or multipart file (`ptt`, `humanize`, `priority`) |
| `/v20.0/{phone_number_id}/messages` | `POST` | Meta Cloud drop-in: text/media/template/interactive/location/contacts/reaction + mark-read |
| `/v20.0/{phone_number_id}` | `GET` | Meta number verify (display number, verified name, quality, tier) |
| `/v20.0/{phone_number_id}/media`, `/v20.0/{media_id}` | `POST` / `GET` | Meta media upload by ID, download info + owner-only file |
| `/v20.0/{waba_id}/message_templates` | `GET` / `POST` / `DELETE` | Meta templates (stored locally, auto-approved) |
| `/v20.0/{waba_id}/subscribed_apps` | `POST` / `GET` | Meta webhook subscription (Meta-format webhooks) |
| `/api/contacts.php` | `GET` / `POST` / `DELETE` | List, upsert (single/batch), or delete contacts — phone in JSON body |
| `/api/health.php` | `GET` | PHP, database, and worker health (no auth needed) |

Copy-paste starters for **Python, Node.js, PHP, Go, and Java** are in [`quickstart/`](quickstart/). Full route list: [`docs/endpoints.txt`](docs/endpoints.txt). Live reference: [whatsgateway.duckdns.org/docs](https://whatsgateway.duckdns.org/docs).

## How it works

```
Your app ──POST /api/send.php──▶ PHP gateway ──queue (MySQL)──▶ Node worker (Baileys) ──▶ WhatsApp
                                      │                              │
                                      └──── HMAC-signed webhooks ◀───┘  delivery + inbound events
```

The PHP side validates, rate-limits, and queues; the Node worker owns the WhatsApp session and paces delivery. A 1 vCPU / 1 GB VPS comfortably runs the dashboard, MySQL, and the worker for a connected number.

## Webhooks and configuration

Add your webhook URL under **Webhooks** (`/webhooks`) to receive delivery updates and incoming messages. Verify the `X-WA-Hub-Signature` header:

```php
$payload  = file_get_contents('php://input');
$expected = hash_hmac('sha256', $payload, $webhookSecret);

if (!hash_equals($expected, $_SERVER['HTTP_X_WA_HUB_SIGNATURE'] ?? '')) {
    http_response_code(403);
    exit('Invalid signature');
}
```

Key `.env` settings:

| Setting | Purpose |
| :--- | :--- |
| `APP_ENV`, `APP_KEY`, `APP_PUBLIC_URL` | Mode (`local`/`production`), encryption key, your site URL |
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD`, `DB_SSL` | MySQL / MariaDB / TiDB credentials |
| `WORKER_URL`, `WORKER_PORT`, `WORKER_TOKEN` | Worker address (default `http://127.0.0.1:3107`) and shared secret |
| `SEND_DELAY_MS`, `QUEUE_POLL_MS`, `DEFAULT_COUNTRY_CODE` | Send pacing (`2500` ms), queue polling, default dial code |
| `ENABLE_REGISTRATION`, `ENABLE_TEST_PAGE`, `APP_SECURE_COOKIES` | Public signup, test console, HTTPS-only cookies |

Run `php scripts/migrate.php` after updating to apply database changes safely.

## Keeping your number safe

No tool can promise your number will never be banned — distrust one that does. WhatsGateway lowers the risk the honest way:

- **Paced dispatch** — `SEND_DELAY_MS` (default 2500 ms) between sends; queue polling adapts (1s active, 5s idle).
- **Humanized presence** — with `"humanize": true`, typing/recording indicators show for a randomized 2–5 seconds before sending.
- **Pre-send checks** — numbers are verified on WhatsApp (`onWhatsApp`); opted-out contacts are skipped.
- **Per-key limits and safe retries** — minute/hour/day caps, exponential backoff with jitter, no duplicate sends after a receipt.

Best practices: keep `humanize` on, use conservative key limits (15–25 messages/minute), warm up new numbers gradually (20–50 messages/day), message opted-in recipients only, and keep WhatsApp active on the paired phone.

## FAQ

<details>
<summary><strong>Is it free? Do I need Meta Business verification?</strong></summary>

Yes — free under the MIT License, zero per-message fees. It connects via WhatsApp Web multi-device (`@whiskeysockets/baileys`), so no Meta Developer account, credit card, or template approvals. That also means no official-API protections.
</details>

<details>
<summary><strong>Can I use my existing Meta Cloud API code?</strong></summary>

Yes. Change the base URL (e.g. `WHATSAPP_GRAPH_BASE=https://your-gateway`) and use your WhatsGateway key as the Bearer token. Messages, number verify, media by ID, templates, subscribed_apps, and Meta-shaped errors are supported; set Webhooks → Payload Format to "Meta WhatsApp Cloud API" for `entry[].changes[]` webhooks signed with `X-Hub-Signature-256`. Honest limits (local auto-approved templates, no 24-hour window enforcement, native-flow buttons) are listed in [`docs/endpoints.txt`](docs/endpoints.txt).
</details>

<details>
<summary><strong>Where are my session keys and data stored?</strong></summary>

On your server, nowhere else. Pairing sessions live under `whatsapp-api-data/sessions/`; keys, contacts, and the message log sit in your MySQL/TiDB database. There is no WhatsGateway cloud holding a copy.
</details>

## Contributing

Contributions are welcome — see [CONTRIBUTING.md](CONTRIBUTING.md). Quick syntax checks before a PR:

```bash
php -l public/api/send.php && node --check worker/server.mjs
```

## License

[MIT](LICENSE). WhatsGateway is an unofficial API powered by `@whiskeysockets/baileys` and is not affiliated with, endorsed by, or connected to Meta Platforms, Inc. or WhatsApp LLC. Use responsibly, in compliance with applicable laws and terms.
