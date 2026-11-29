FROM php:8.2-apache

# Install system dependencies, Node.js 20, Supervisor, and MySQL PDO
RUN apt-get update && apt-get install -y \
    curl \
    git \
    supervisor \
    ca-certificates \
    libzip-dev \
    && curl -fsSL https://deb.nodesource.com/setup_20.x | bash - \
    && apt-get install -y nodejs \
    && docker-php-ext-install pdo pdo_mysql zip \
    && a2enmod rewrite \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

# Point Apache DocumentRoot to /var/www/html/public with .htaccess overrides enabled
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf
RUN sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf
RUN sed -i '/<Directory \${APACHE_DOCUMENT_ROOT}>/,/<\/Directory>/ s/AllowOverride None/AllowOverride All/' /etc/apache2/apache2.conf || true
RUN echo '<Directory /var/www/html/public>\n    AllowOverride All\n    Require all granted\n</Directory>' >> /etc/apache2/apache2.conf
RUN echo "ServerName localhost" >> /etc/apache2/apache2.conf

WORKDIR /var/www/html

# Copy repository files
COPY . /var/www/html

# Create session directory, dummy .env, and set permissions
RUN mkdir -p /var/www/html/whatsapp-api-data/sessions /var/log/supervisor \
    && touch /var/www/html/.env \
    && ln -sf /var/www/html/public /var/www/html/public/public \
    && chown -R www-data:www-data /var/www/html

# Install worker dependencies (npm ci honours package-lock.json exactly; plain
# `npm install` could resolve the ^ ranges to newer minors than the lockfile).
RUN cd /var/www/html/worker && npm ci --omit=dev --no-audit --no-fund

# Copy supervisor configuration and set entrypoint
COPY docker/supervisord.conf /etc/supervisor/conf.d/supervisord.conf
RUN chmod +x /var/www/html/docker/entrypoint.sh

EXPOSE 80

# Fail the container health status when PHP, the DB schema or the worker is
# down (health.php answers 503 in that case). Render uses the same endpoint
# as its health-check path; docker compose reports it via `docker compose ps`.
HEALTHCHECK --interval=30s --timeout=10s --retries=3 --start-period=60s \
  CMD curl -fsS http://127.0.0.1/api/health.php || exit 1

CMD ["/var/www/html/docker/entrypoint.sh"]
