# Lovmi application image (PHP-FPM + CLI). Multi-arch: builds natively on Apple Silicon (arm64) and Intel (amd64).
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --ignore-platform-reqs
COPY . .
RUN composer dump-autoload --optimize --no-dev

FROM php:8.5-fpm-alpine
RUN apk add --no-cache postgresql-dev icu-dev libzip-dev oniguruma-dev linux-headers $PHPIZE_DEPS \
    && docker-php-ext-install pdo_pgsql intl pcntl bcmath zip opcache \
    && apk del $PHPIZE_DEPS linux-headers
COPY docker/php/php.ini /usr/local/etc/php/conf.d/lovmi.ini
WORKDIR /var/www/html
COPY --from=vendor /app /var/www/html
# Filament ships its own compiled assets; publish them into public/ (no Node build needed).
RUN php artisan filament:assets && chown -R www-data:www-data storage bootstrap/cache public
USER www-data
EXPOSE 9000
CMD ["php-fpm"]
