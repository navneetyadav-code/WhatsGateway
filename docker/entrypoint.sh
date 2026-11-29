#!/bin/bash
set -e

# Keep the PHP health probe and Node listener on the same internal loopback port.
# Render may omit WORKER_URL; in that case use the actual WORKER_PORT default.
export WORKER_PORT="${WORKER_PORT:-3107}"
# This image runs PHP and Node in one container. Ignore an externally supplied
# URL here so PHP cannot accidentally probe the public site or another handler.
export WORKER_URL="http://127.0.0.1:${WORKER_PORT}"

# Pass defined environment variables to Apache mod_php cleanly without AH01506 warnings.
# APP_KEY is always passed (see the echo below); the Node worker does NOT need
# PassEnv — supervisord children inherit the container environment directly, so
# the worker-only vars (CUSTOM_*, GEMINI/GROQ/OPENROUTER keys,
# ALLOW_GLOBAL_AI_FALLBACK, DEFAULT_*_MODEL) are listed here only so that any
# future PHP reader sees them. Keep this list in sync with the variables PHP
# actually reads (config/app.php, src/lib/*) and with .env.example.
CANDIDATE_VARS="DB_HOST DB_PORT DB_USER DB_PASSWORD DB_NAME DB_DSN DB_SSL DB_SSL_CA APP_ENV WORKER_URL WORKER_PORT WORKER_TOKEN WA_SESSION_DIR DEFAULT_COUNTRY_CODE APP_PUBLIC_URL APP_URL APP_BASE_PATH APP_NAME APP_SESSION_NAME APP_SECURE_COOKIES APP_TIMEZONE APP_AUTHOR_NAME APP_SUPPORT_EMAIL APP_REPO_URL APP_RESTRICTED_NOTICE ENABLE_TEST_PAGE ENABLE_REGISTRATION DISABLE_PASSWORD_LOGIN ALLOW_NEW_DEVICES ALLOW_QUERY_AUTH ADMIN_EMAIL LOGIN_MAX_ATTEMPTS LOGIN_LOCKOUT_MINUTES OTP_VIA_EMAIL OTP_VIA_PHONE SYSTEM_API_KEY SYSTEM_API_SECRET SMTP_HOST SMTP_PORT SMTP_USER SMTP_PASS SMTP_FROM SMTP_FROM_NAME RESEND_API_KEY BREVO_API_KEY GOOGLE_CLIENT_ID GOOGLE_CLIENT_SECRET TRUSTED_PROXIES CUSTOM_API_KEY CUSTOM_MODEL CUSTOM_ENDPOINT GEMINI_API_KEY GROQ_API_KEY OPENROUTER_API_KEY ALLOW_GLOBAL_AI_FALLBACK INITIAL_ADMIN_EMAIL INITIAL_ADMIN_PASSWORD INITIAL_ADMIN_NAME"
ACTIVE_PASS_VARS=""
for VAR in $CANDIDATE_VARS; do
    if [ -n "${!VAR+x}" ]; then
        ACTIVE_PASS_VARS="${ACTIVE_PASS_VARS} ${VAR}"
    fi
done

mkdir -p /etc/apache2/conf-available
if [ -n "${ACTIVE_PASS_VARS}" ]; then
    echo "PassEnv APP_KEY${ACTIVE_PASS_VARS}" > /etc/apache2/conf-available/render-env.conf
else
    echo "PassEnv APP_KEY" > /etc/apache2/conf-available/render-env.conf
fi
a2enconf -q render-env 2>/dev/null || true

# Ensure persistent volume mount points exist and are owned by www-data
mkdir -p /var/www/html/public/uploads /var/www/html/storage/backups /var/www/html/whatsapp-api-data/sessions
chown -R www-data:www-data /var/www/html/public/uploads /var/www/html/storage/backups /var/www/html/whatsapp-api-data/sessions

# Run the idempotent, non-destructive schema migration before Supervisor can
# start Apache or the queue worker. `set -e` prevents workers starting on failure.
php /var/www/html/scripts/migrate.php

# Optional private first-account bootstrap. Credentials are read only from the
# deployment environment and are never written to logs or passed as arguments.
# Both values are required: create-initial-admin.php exits non-zero when either
# is missing, and with `set -e` that would abort container startup (restart
# loop) if only one of them were set, so do not start the bootstrap on a
# half-configured pair — warn and continue without an admin account instead.
if [[ -n "${INITIAL_ADMIN_EMAIL:-}" && -n "${INITIAL_ADMIN_PASSWORD:-}" ]]; then
    export INITIAL_ADMIN_EMAIL INITIAL_ADMIN_PASSWORD INITIAL_ADMIN_NAME
    php /var/www/html/scripts/create-initial-admin.php
elif [[ -n "${INITIAL_ADMIN_EMAIL:-}" || -n "${INITIAL_ADMIN_PASSWORD:-}" ]]; then
    echo "[entrypoint] WARNING: only one of INITIAL_ADMIN_EMAIL / INITIAL_ADMIN_PASSWORD is set; skipping initial-admin bootstrap (both are required)." >&2
fi

exec /usr/bin/supervisord -c /etc/supervisor/conf.d/supervisord.conf
