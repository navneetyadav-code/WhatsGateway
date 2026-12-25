FROM php:8.4-apache

# Install system dependencies, Node.js 20, Supervisor, and MySQL PDO
RUN apt-get update && apt-get install -y \
    curl \
    git \
    supervisor \
    ca-certificates \
    gnupg \
    libzip-dev \
    libpng-dev \
    libjpeg62-turbo-dev \
    libwebp-dev \
    libfreetype6-dev \
    && install -m 0755 -d /etc/apt/keyrings \
    && curl -fsSL https://deb.nodesource.com/gpgkey/nodesource-repo.gpg.key | gpg --dearmor -o /etc/apt/keyrings/nodesource.gpg \
    && echo "deb [signed-by=/etc/apt/keyrings/nodesource.gpg] https://deb.nodesource.com/node_20.x nodistro main" > /etc/apt/sources.list.d/nodesource.list \
    && apt-get update \
    && apt-get install -y nodejs \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install pdo pdo_mysql zip gd exif \
    && (apt-get install -y libapache2-mod-brotli || true) \
    && a2enmod rewrite deflate headers expires \
    && (a2enmod brotli || true) \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

# Point Apache DocumentRoot to /var/www/html/public with .htaccess overrides enabled
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf
RUN sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf
RUN sed -i '/<Directory \${APACHE_DOCUMENT_ROOT}>/,/<\/Directory>/ s/AllowOverride None/AllowOverride All/' /etc/apache2/apache2.conf || true
RUN echo '<Directory /var/www/html/public>\n    AllowOverride All\n    Require all granted\n</Directory>' >> /etc/apache2/apache2.conf
RUN echo "ServerName localhost" >> /etc/apache2/apache2.conf
# Hide version disclosure: no X-Powered-By, minimal Server header, no TRACE.
RUN printf 'expose_php = Off\n' > "$PHP_INI_DIR/conf.d/security.ini" \
    && printf 'ServerTokens Prod\nServerSignature Off\nTraceEnable Off\n' >> /etc/apache2/apache2.conf

WORKDIR /var/www/html

# Copy repository files
COPY . /var/www/html
COPY docker/php-uploads.ini $PHP_INI_DIR/conf.d/php-uploads.ini
COPY docker/apache-performance.conf /etc/apache2/conf-available/whatsgateway-performance.conf
RUN a2enconf whatsgateway-performance

# Create writable volume mount points, dummy .env, and set read-only code permissions (root:www-data)
RUN mkdir -p /var/www/html/whatsapp-api-data/sessions /var/www/html/public/uploads /var/www/html/storage/backups /var/log/supervisor \
    && touch /var/www/html/.env \
    && ln -sf /var/www/html/public /var/www/html/public/public \
    && chown -R root:www-data /var/www/html \
    && chmod -R u=rwX,g=rX,o= /var/www/html \
    && chown -R www-data:www-data /var/www/html/whatsapp-api-data/sessions /var/www/html/public/uploads /var/www/html/storage/backups \
    && chmod 0770 /var/www/html/whatsapp-api-data/sessions /var/www/html/public/uploads /var/www/html/storage/backups

# Install worker dependencies reproducibly from package-lock.json.
# --ignore-scripts: dependency lifecycle scripts (Baileys preinstall engine
# check, protobufjs postinstall) are not needed at runtime and must not
# execute during image build. Verified worker loads without them.
RUN cd /var/www/html/worker && npm ci --omit=dev --ignore-scripts && chown -R root:www-data /var/www/html/worker/node_modules && chmod -R u=rwX,g=rX,o= /var/www/html/worker/node_modules

# Copy supervisor configuration and set entrypoint
COPY docker/supervisord.conf /etc/supervisor/conf.d/supervisord.conf
RUN chmod +x /var/www/html/docker/entrypoint.sh

EXPOSE 80

CMD ["/var/www/html/docker/entrypoint.sh"]
