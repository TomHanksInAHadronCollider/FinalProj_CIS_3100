# syntax=docker/dockerfile:1
# Build context is the repository root:
#   docker build -f ai-worker/Dockerfile -t ai-worker .
#
# Default command: Apache serving public/worker.php (Cloud Run, Pub/Sub push).
# docker-compose overrides it with: php /var/www/html/local_poller.php

############ Stage 1: vendor ############
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock* ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist \
        --optimize-autoloader --no-scripts --ignore-platform-reqs

############ Stage 2: runtime ############
FROM php:8.3-apache AS runtime

RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends libpq-dev; \
    docker-php-ext-install -j"$(nproc)" pdo_pgsql opcache bcmath; \
    apt-get purge -y --auto-remove libpq-dev; \
    apt-get install -y --no-install-recommends libpq5; \
    rm -rf /var/lib/apt/lists/*

COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-smart-asset.ini
COPY docker/entrypoint.sh /usr/local/bin/smart-asset-entrypoint
RUN sed -i 's/^Listen 80$/Listen 8080/' /etc/apache2/ports.conf \
    && a2enmod headers \
    && chmod 0755 /usr/local/bin/smart-asset-entrypoint

RUN useradd --uid 1000 --user-group --no-create-home --shell /usr/sbin/nologin appuser \
    && mkdir -p /var/www/html/storage/uploads \
    && chown -R appuser:appuser /var/www/html /var/run/apache2 /var/lock/apache2 /var/log/apache2

WORKDIR /var/www/html
COPY --chown=appuser:appuser --from=vendor /app/vendor ./vendor
COPY --chown=appuser:appuser init.sql ./init.sql
COPY --chown=appuser:appuser shared ./shared
COPY --chown=appuser:appuser ai-worker/AssetProcessor.php ai-worker/local_poller.php ./
COPY --chown=appuser:appuser ai-worker/public ./public

USER appuser
EXPOSE 8080

ENTRYPOINT ["smart-asset-entrypoint"]
CMD ["apache2-foreground"]
