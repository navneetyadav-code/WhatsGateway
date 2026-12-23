<p align="center">
  <a href="https://whatsgateway.onrender.com" target="_blank" rel="noopener noreferrer">
    <img src="public/assets/logo_white.png" alt="WhatsGateway Logo" width="112" style="border-radius: 50%;">
  </a>
</p>

<h1 align="center">WhatsGateway</h1>

<p align="center">
  <strong>🚀 Your Self-Hosted WhatsApp REST API &amp; Web Dashboard</strong><br>
  <em>Send OTPs, order alerts, PDFs, images, and automated replies via a simple HTTP API — zero per-message fees, zero template approvals, 100% under your control.</em>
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
  <a href="#quick-start">🚀 Quick Start</a> •
  <a href="#api-reference">📖 API Reference</a> •
  <a href="#webhooks--configuration">⚙️ Configuration</a> •
  <a href="#anti-ban-engine">🛡️ Anti-Ban</a> •
  <a href="https://whatsgateway.onrender.com" target="_blank">⚡ Live Demo</a>
</p>

---

## 📌 1. Overview

**WhatsGateway** turns any personal or Business WhatsApp number into a **self-hosted WhatsApp REST API**—complete with a web dashboard built on **PHP 8.4+**, **Node.js (Baileys)**, and **MySQL / MariaDB / TiDB**.

Scan a QR code once and plug WhatsApp messaging into any app in minutes:
- 🔐 **OTPs &amp; 2FA Verification** — Instant login codes without per-SMS or per-conversation charges
- 🛒 **E-Commerce &amp; SaaS Alerts** — Order confirmations, shipping updates, and payment receipts
- 📄 **Automated Document Delivery** — Send invoices (PDF), tickets, images, and voice notes via API
- 🤖 **24/7 Support &amp; Webhooks** — Receive incoming messages in real time and reply via AI or live chat

### ⚖️ Why WhatsGateway?

| Feature | 🟢 WhatsGateway | 🔵 Meta Cloud / Twilio |
| :--- | :--- | :--- |
| 💰 **Pricing** | **Free &amp; Open Source (MIT)** | Pay-per-conversation + markup |
| 💳 **Credit Card Needed** | **❌ None** | ✅ Required |
| ⏱️ **Setup Time** | **~2 minutes** (QR / pairing code, no templates) | Days/weeks (business verification &amp; template review) |
| 🔒 **Data &amp; Privacy** | **100% Self-Hosted** (your server &amp; database) | Hosted on third-party cloud |
| 🔌 **API Format** | **Flat JSON + Meta Drop-In** (`/v20.0/.../messages`) | Native / proprietary only |
| 📬 **Queue &amp; Anti-Ban** | **Built-in FIFO Queue + Typing Delays** (`humanize`) | Manual rate-limit &amp; retry handling |
| 🧰 **Admin Dashboard** | **Included** (Device, Contacts, Campaigns, Logs, Webhooks) | API only / basic logs |

---

## ✨ 2. Core Features

- ⚡ **1-Call WhatsApp REST API:** Send messages from **Python, Node.js, PHP, Go, Java, or cURL** using `X-API-Key` or `Authorization: Bearer`—supports both flat JSON and **Meta Cloud API (`/v20.0/.../messages`)** drop-in payloads.
- 📨 **Rich Media &amp; Voice API:** Dispatch formatted text, emojis, images, videos, PDFs/documents, multi-file attachments, and push-to-talk voice notes (`ptt: true`) via URL, Base64, or `multipart/form-data` (up to 20MB).
- 🔔 **Real-Time Inbound &amp; Delivery Webhooks:** Get instant HMAC-SHA256 signed HTTP callbacks for incoming messages and delivery status, plus a public `GET /api/health.php` probe.
- 👥 **Contacts, Campaigns &amp; Live Chat:** Import contacts (CSV, vCard, Google Contacts), schedule bulk broadcasts, and jump into live browser chat whenever a human needs to reply.
- 🤖 **AI Auto-Replies &amp; Custom Tools:** Connect Gemini, Groq, or OpenRouter for smart replies with contact memory, keyword rules, and custom REST/webhook tools.
- 📬 **Smart Queue &amp; Anti-Ban Pacing:** Messages are queued safely in the database, survive temporary disconnects, retry automatically, and mimic human typing delays (`humanize: true`).
- 🛡️ **Security &amp; Privacy Built In:** API keys are stored as SHA-256 hashes, phone numbers in URL query strings are blocked, webhook payloads are HMAC-signed, and media URLs are SSRF-filtered.

---

<a id="quick-start"></a>
## 🚀 3. Quick Start

### 🐳 Option A: Docker Compose (Easiest)

Runs PHP, Apache, the Node.js worker, and MySQL together in one command:

```bash
# 1. Download the project
git clone https://github.com/navneetyadav-code/WhatsGateway.git
cd WhatsGateway

# 2. Start all services in the background
docker compose up -d
```

Open **`http://localhost:8080`** in your browser.

> 💡 **First-Time Login Tip:** Public sign-up is off by default. Before running `docker compose up -d`, add `INITIAL_ADMIN_EMAIL` and `INITIAL_ADMIN_PASSWORD` (12+ chars) under `app.environment` in `docker-compose.yml` so your admin account is created automatically.

---

### 💻 Option B: Local / Server Setup (XAMPP, VPS, etc.)

**What you need:** PHP 8.4+ (`pdo_mysql`, `curl`, `mbstring`, `openssl`, `fileinfo`, `zip`), Node.js 18/20+, MySQL 8.0+ / MariaDB 10.4+ / TiDB, and Apache or Nginx.

```bash
# 1. Clone the repo
git clone https://github.com/navneetyadav-code/WhatsGateway.git
cd WhatsGateway

# 2. Create your environment file
cp .env.example .env
```

> ⚠️ **Local Setup Note:** `.env.example` is pre-filled for production/TiDB. For local MySQL (like XAMPP), open `.env` and update:
> `APP_ENV=local`, `DB_HOST=127.0.0.1`, `DB_PORT=3306`, `DB_USER=root`, `DB_PASSWORD=`, `DB_SSL=false`, `APP_SECURE_COOKIES=false`, and set `APP_PUBLIC_URL` to your local URL.

```bash
# 3. Create the database tables
php scripts/migrate.php

# 4. Install & start the Node.js WhatsApp worker
cd worker && npm install && cd ..

# On Windows:
start-worker.bat start

# On Linux / macOS:
cd worker && npm start
```

### 📱 Connect Your WhatsApp Number

1. Log into the dashboard and go to **Device** (`/device`).
2. Click **Connect** and scan the QR code with **WhatsApp → Linked Devices** (or use **Pair with Phone Number**).
3. Once it says **`connected`**, go to **API Keys** (`/api-keys`) and generate your key.

---

<a id="api-reference"></a>
## 📖 4. API Reference

- **Primary Endpoint:** `POST /api/send.php` *(aliases: `/api/messages`, `/messages`)*
- **Meta Cloud Drop-In:** `POST /v20.0/{phone_number_id}/messages`
- **Auth Header:** `X-API-Key: wa_live_...` or `Authorization: Bearer wa_live_...`

### 🧪 Send Your First Message

```bash
curl -X POST "http://localhost:8080/api/send.php" \
  -H "Content-Type: application/json" \
  -H "X-API-Key: wa_live_YOUR_API_KEY_HERE" \
  -d '{
    "to": "919876543210",
    "message": "Hello from WhatsGateway! 🚀",
    "humanize": true
  }'
```

**Success Response (`200 OK`):**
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

### 🔗 Useful Endpoints

| Endpoint | Method | What It Does |
| :--- | :---: | :--- |
| 📤 `/api/send.php` | `POST` | Queue text, `media_url`, `base64`, or `multipart` file (`ptt`, `humanize`, `priority`) |
| 🌐 `/v20.0/{phone_number_id}/messages` | `POST` | Meta Cloud API drop-in: text/media/template/interactive/location/contacts/reaction + mark-read |
| 🌐 `/v20.0/{phone_number_id}` | `GET` | Meta number verify (display number, verified name, quality, tier) |
| 🌐 `/v20.0/{phone_number_id}/media` + `/v20.0/{media_id}` | `POST` / `GET` | Meta media upload by ID, download info + owner-only file |
| 🌐 `/v20.0/{waba_id}/message_templates` | `GET` / `POST` / `DELETE` | Meta templates (stored locally, auto-approved) |
| 🌐 `/v20.0/{waba_id}/subscribed_apps` | `POST` / `GET` | Meta webhook subscription (enables Meta-format webhooks) |
| 📇 `/api/contacts.php` | `GET` / `POST` / `DELETE` | List (`?id=` / `?search=`), single or batch upsert, or delete contacts *(phone in JSON body)* |
| ❤️ `/api/health.php` | `GET` | Check if PHP, database tables, and Node worker are healthy (no auth needed) |

👉 Copy-paste starter scripts for **Python, Node.js, PHP, Go, and Java** are in [`quickstart/`](quickstart/). Full route list: [`docs/endpoints.txt`](docs/endpoints.txt).

---

<a id="webhooks--configuration"></a>
## ⚙️ 5. Webhooks &amp; Configuration

### 🔔 Outbound Webhooks (HMAC-SHA256)
Add your webhook URL in **Webhooks** (`/webhooks`) to receive delivery updates and incoming messages. Verify requests using the `X-WA-Hub-Signature` header:

```php
$payload  = file_get_contents('php://input');
$expected = hash_hmac('sha256', $payload, $webhookSecret);

if (!hash_equals($expected, $_SERVER['HTTP_X_WA_HUB_SIGNATURE'] ?? '')) {
    http_response_code(403);
    exit('Invalid signature');
}
```

### 🧩 Key `.env` Settings

| Setting | Purpose |
| :--- | :--- |
| `APP_ENV`, `APP_KEY`, `APP_PUBLIC_URL` | Mode (`local`/`production`), 32-char encryption key, and your site URL |
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD`, `DB_SSL` | MySQL / MariaDB / TiDB database credentials |
| `WORKER_URL`, `WORKER_PORT`, `WORKER_TOKEN` | Worker address (`http://127.0.0.1:3107`) and 32+ char shared secret |
| `SEND_DELAY_MS`, `QUEUE_POLL_MS`, `DEFAULT_COUNTRY_CODE` | Delay between sends (`2500` ms), queue poll rate (`3000` ms), default code (`91`) |
| `ENABLE_REGISTRATION`, `ENABLE_TEST_PAGE`, `APP_SECURE_COOKIES` | Toggle public signup, test console, and HTTPS-only cookies |

> 💡 Run `php scripts/migrate.php` anytime after updating to safely apply new database changes.

---

<a id="anti-ban-engine"></a>
## 🛡️ 6. Anti-Ban Engine V2

WhatsGateway includes a built-in pacing and delivery engine designed to reduce ban risks by behaving like a real user instead of a bursty bot:

- ⏱️ **Paced Dispatch &amp; Adaptive Polling:** Waits between outgoing messages (`SEND_DELAY_MS`, default `2500` ms) and adjusts queue polling automatically (`1s` when active, `5s` when idle).
- 💬 **Humanized Typing &amp; Recording Presence:** When `"humanize": true` is enabled, it sends realistic `typing` (`composing`) or `recording` indicators with a randomized **2–5 second** pause before sending.
- 🔍 **Pre-Send Number &amp; Opt-Out Checks:** Verifies numbers are registered on WhatsApp (`onWhatsApp`) and skips opted-out or suppressed contacts before dispatching.
- 🚦 **Per-Key Rate Limits &amp; Safe Retries:** Enforces minute/hour/day limits per API key and uses exponential backoff with jitter on transient errors (avoiding duplicate sends if a receipt already arrived).

### 🧯 Best Practices
- Keep `"humanize": true` enabled and configure conservative API key limits (e.g., 15–25 messages/minute).
- Warm up new numbers gradually (20–50 messages/day) and only message opted-in recipients.
- Keep WhatsApp active on your paired phone; if linked devices log out, re-pair in **Device** (`/device`).

---

## ❓ 7. FAQ, Contributing &amp; License

<details>
<summary><strong>💸 Is WhatsGateway free? Do I need Meta Business verification?</strong></summary>

Yes—100% free under the MIT License with zero per-message fees. Because it connects via WhatsApp Web multi-device (`@whiskeysockets/baileys`), you don't need a Meta Developer account, credit card, or template approvals.
</details>

<details>
<summary><strong>🔄 Can I use it with existing Meta Cloud API code?</strong></summary>

Yes! Change one base URL (e.g. `WHATSAPP_GRAPH_BASE=https://your-gateway`) and use your WhatsGateway API key as the Bearer token. Messages, number verify, media upload/download by ID, templates, subscribed_apps and Meta-shaped errors are supported; set Webhooks → Payload Format to "Meta WhatsApp Cloud API" for `entry[].changes[]` webhooks signed with `X-Hub-Signature-256`. Honest limits (local auto-approved templates, no 24-hour window enforcement, native-flow buttons) are listed in [`docs/endpoints.txt`](docs/endpoints.txt).
</details>

### 🤝 Contributing
Contributions are welcome! Check [CONTRIBUTING.md](CONTRIBUTING.md) and run quick syntax checks before opening a PR:
```bash
php -l public/api/send.php && node --check worker/server.mjs
```

### 📄 License &amp; Disclaimer
Open-source under the [MIT License](LICENSE). **Unofficial API:** WhatsGateway is powered by `@whiskeysockets/baileys` and is not affiliated with, endorsed by, or connected to Meta Platforms, Inc. or WhatsApp LLC. Use responsibly in compliance with applicable laws and terms.
