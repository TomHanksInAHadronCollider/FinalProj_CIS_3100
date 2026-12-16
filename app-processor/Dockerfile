# syntax=docker/dockerfile:1
# Build context is the repository root:
#   docker build -f app-processor/Dockerfile -t app-processor .

############ Stage 1: vendor - install Composer dependencies ############
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock* ./
# --ignore-platform-reqs: the composer image lacks pdo_pgsql; the runtime stage has it.
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist \
        --optimize-autoloader --no-scripts --ignore-platform-reqs

############ Stage 2: runtime - PHP 8.3 + Apache, non-root, no Composer ############
FROM php:8.3-apache AS runtime

# PostgreSQL PDO driver, opcache, and bcmath (needed by the Google protobuf runtime); build headers are removed after compiling.
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends libpq-dev; \
    docker-php-ext-install -j"$(nproc)" pdo_pgsql opcache bcmath; \
    apt-get purge -y --auto-remove libpq-dev; \
    apt-get install -y --no-install-recommends libpq5; \
    rm -rf /var/lib/apt/lists/*

# Apache on 8080: ports below 1024 need root; 8080 is also Cloud Run's default.
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-smart-asset.ini
COPY docker/entrypoint.sh /usr/local/bin/smart-asset-entrypoint
RUN sed -i 's/^Listen 80$/Listen 8080/' /etc/apache2/ports.conf \
    && a2enmod headers \
    && chmod 0755 /usr/local/bin/smart-asset-entrypoint

# Non-root user (UID 1000, same in ai-worker so both can share the upload volume).
RUN useradd --uid 1000 --user-group --no-create-home --shell /usr/sbin/nologin appuser \
    && mkdir -p /var/www/html/storage/uploads \
    && chown -R appuser:appuser /var/www/html /var/run/apache2 /var/lock/apache2 /var/log/apache2

WORKDIR /var/www/html
COPY --chown=appuser:appuser --from=vendor /app/vendor ./vendor
COPY --chown=appuser:appuser init.sql ./init.sql
COPY --chown=appuser:appuser shared ./shared
COPY --chown=appuser:appuser app-processor/public ./public

USER appuser
EXPOSE 8080
HEALTHCHECK --interval=15s --timeout=3s --start-period=30s --retries=5 \
    CMD php -r 'exit(@file_get_contents("http://127.0.0.1:8080/healthz.php") === false ? 1 : 0);'

ENTRYPOINT ["smart-asset-entrypoint"]
CMD ["apache2-foreground"]
