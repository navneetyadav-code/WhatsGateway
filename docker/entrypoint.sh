#!/bin/bash
set -e

# Keep the PHP health probe and Node listener on the same internal loopback port.
# Render may omit WORKER_URL; in that case use the actual WORKER_PORT default.
export WORKER_PORT="${WORKER_PORT:-3107}"
# This image runs PHP and Node in one container. Ignore an externally supplied
# URL here so PHP cannot accidentally probe the public site or another handler.
export WORKER_URL="http://127.0.0.1:${WORKER_PORT}"

# Pass defined environment variables to Apache mod_php cleanly without AH01506 warnings
CANDIDATE_VARS="DB_HOST DB_PORT DB_USER DB_PASSWORD DB_NAME DB_DSN DB_SSL DB_SSL_CA APP_ENV APP_KEY APP_KEY_PREVIOUS WORKER_URL WORKER_PORT WORKER_TOKEN WA_SESSION_DIR DEFAULT_COUNTRY_CODE APP_PUBLIC_URL APP_BASE_PATH CUSTOM_API_KEY CUSTOM_MODEL CUSTOM_ENDPOINT GEMINI_API_KEY GROQ_API_KEY ALLOW_GLOBAL_AI_FALLBACK INITIAL_ADMIN_EMAIL INITIAL_ADMIN_PASSWORD INITIAL_ADMIN_NAME BACKUP_ENABLED BACKUP_DIR BACKUP_ENCRYPTION_KEY BACKUP_ALLOW_PLAINTEXT BACKUP_INCLUDE_UPLOADS BACKUP_UPLOADS_DIR BACKUP_INCLUDE_SESSIONS BACKUP_SCHEDULE BACKUP_MAX_AGE_HOURS BACKUP_MIN_FREE_MB BACKUP_KEEP_DAILY BACKUP_KEEP_WEEKLY BACKUP_KEEP_MONTHLY BACKUP_OFFSITE_DRIVER BACKUP_OFFSITE_LOCAL_DIR BACKUP_OFFSITE_COMMAND BACKUP_S3_ENDPOINT BACKUP_S3_REGION BACKUP_S3_BUCKET BACKUP_S3_PREFIX BACKUP_S3_ACCESS_KEY BACKUP_S3_SECRET_KEY BACKUP_ALERT_EMAIL BACKUP_ALERT_WEBHOOK_URL"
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
if [[ -n "${INITIAL_ADMIN_EMAIL:-}" || -n "${INITIAL_ADMIN_PASSWORD:-}" ]]; then
    export INITIAL_ADMIN_EMAIL INITIAL_ADMIN_PASSWORD INITIAL_ADMIN_NAME
    php /var/www/html/scripts/create-initial-admin.php
fi

exec /usr/bin/supervisord -c /etc/supervisor/conf.d/supervisord.conf
