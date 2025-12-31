FROM php:8.2-cli-alpine

# ---------- System packages
RUN apk add --no-cache \
    git \
    unzip \
    libpq \
    libzip \
    freetype \
    libjpeg-turbo \
    libpng \
    libstdc++ \
    bash

# ---------- Build deps
RUN apk add --no-cache --virtual .build-deps \
    $PHPIZE_DEPS \
    libpq-dev \
    libzip-dev \
    freetype-dev \
    libjpeg-turbo-dev \
    libpng-dev \
    linux-headers

# ---------- PHP extensions
RUN docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install \
        pdo \
        pdo_pgsql \
        sockets \
        pcntl \
        zip \
        gd

# ---------- Swoole (PINNED)
RUN pecl install swoole-5.1.2 \
    && docker-php-ext-enable swoole

# ---------- Cleanup
RUN apk del .build-deps

# ---------- Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# ---------- Create non-root user FIRST (خیلی مهم)
RUN addgroup -g 1000 app \
    && adduser -D -G app -u 1000 app

# ---------- Composer install
COPY composer.json composer.lock ./
RUN composer install \
    --no-dev \
    --optimize-autoloader \
    --no-interaction \
    --no-progress

# ---------- Copy project
COPY . .

# ---------- Runtime dirs (بعد از COPY)
RUN mkdir -p \
        storage/logs \
        storage/framework/cache \
        storage/framework/sessions \
        storage/framework/views \
        bootstrap/cache \
    && chown -R app:app /var/www/html \
    && chmod -R 775 storage bootstrap/cache

# ---------- Switch user
USER app

EXPOSE 9501

CMD ["php", "server.php"]
