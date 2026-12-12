FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock* ./
RUN composer install --no-dev --no-scripts --no-interaction --prefer-dist --ignore-platform-reqs

FROM node:20-alpine AS frontend
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY . .
COPY --from=vendor /app/vendor ./vendor
RUN npm run build

FROM php:8.2-apache AS app
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN apt-get update && apt-get install -y --no-install-recommends \
        curl libfreetype6-dev libicu-dev libjpeg62-turbo-dev libonig-dev libpng-dev \
        libpq-dev libsodium-dev libwebp-dev libzip-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" bcmath gd intl mbstring opcache pdo_mysql pdo_pgsql sodium zip \
    && php -m | grep -qi '^sodium$' \
    && a2enmod headers rewrite \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY . .
COPY --from=frontend /app/public/build ./public/build
RUN sed -ri -e "s!/var/www/html!$APACHE_DOCUMENT_ROOT!g" /etc/apache2/sites-available/*.conf \
    && sed -ri -e "s!/var/www/!$APACHE_DOCUMENT_ROOT/!g" /etc/apache2/apache2.conf \
    && sed -ri -e "s/AllowOverride None/AllowOverride All/" /etc/apache2/apache2.conf \
    && composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist --no-scripts \
    && php artisan package:discover --ansi \
    && php artisan filament:assets --no-interaction \
    && php artisan filament:cache-components \
    && php artisan icons:cache \
    && php artisan storage:link \
    && chown -R www-data:www-data storage bootstrap/cache

COPY docker/entrypoint.sh /usr/local/bin/docker-entrypoint
RUN chmod +x /usr/local/bin/docker-entrypoint

EXPOSE 8080
ENTRYPOINT ["/usr/local/bin/docker-entrypoint"]
