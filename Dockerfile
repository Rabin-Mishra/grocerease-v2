# ==========================================
# STAGE 1: Frontend Asset Builder
# ==========================================
FROM node:20-alpine AS frontend-builder

WORKDIR /app

# Install Node dependencies
COPY package.json package-lock.json vite.config.js ./
RUN npm ci --ignore-scripts

# Copy source code required for asset bundling
COPY resources/ ./resources/
COPY public/ ./public/

# Build production assets
RUN npm run build

# ==========================================
# STAGE 2: Composer Dependency Installer
# ==========================================
FROM composer:2 AS composer-builder

WORKDIR /app

COPY composer.json composer.lock ./

RUN composer install \
    --no-dev \
    --no-interaction \
    --prefer-dist \
    --optimize-autoloader \
    --no-scripts

# ==========================================
# STAGE 3: Final Production Runtime Image
# ==========================================
FROM php:8.3-fpm-alpine AS runtime

LABEL maintainer="Rabin Mishra <contact@rabinmishra.com.np>"
LABEL description="GrocerEase v2 Production Application Container"

# Runtime packages only; the -dev packages are removed again below.
RUN apk add --no-cache \
    nginx \
    supervisor \
    bash \
    curl \
    freetype \
    icu-libs \
    libjpeg-turbo \
    libpng \
    libpq \
    libwebp \
    libzip \
    tzdata

# PHP extensions not already compiled into the base image, plus phpredis, which
# the Compose stack needs for cache, sessions and queues.
RUN apk add --no-cache --virtual .build-deps \
        $PHPIZE_DEPS \
        freetype-dev \
        icu-dev \
        libjpeg-turbo-dev \
        libpng-dev \
        libwebp-dev \
        libzip-dev \
        postgresql-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j$(nproc) \
        pdo_pgsql \
        gd \
        zip \
        intl \
        opcache \
        bcmath \
        exif \
    && pecl install redis-6.4.0 \
    && docker-php-ext-enable redis \
    && apk del --no-network .build-deps \
    && rm -rf /tmp/pear

# Configure Production PHP settings
RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/php.ini "$PHP_INI_DIR/conf.d/zz-grocerease.ini"
COPY docker/php-fpm.conf /usr/local/etc/php-fpm.d/zz-grocerease.conf
COPY docker/nginx.conf.template /etc/nginx/nginx.conf.template
COPY docker/nginx-security-headers.conf /etc/nginx/security-headers.conf
COPY docker/supervisord.conf /etc/supervisor/conf.d/supervisord.conf

# Set working directory
WORKDIR /var/www/html

# Copy application source code
COPY --chown=www-data:www-data . .

# Copy built vendor dependencies from composer-builder stage
COPY --chown=www-data:www-data --from=composer-builder /app/vendor ./vendor

# Copy built frontend assets from frontend-builder stage
COPY --chown=www-data:www-data --from=frontend-builder /app/public/build ./public/build

# Set permissions for Nginx and PHP-FPM user
RUN chown www-data:www-data /var/www/html \
    && chmod -R 775 /var/www/html/storage /var/www/html/bootstrap/cache \
    && ln -s /var/www/html/storage/app/public /var/www/html/public/storage \
    && chmod +x /var/www/html/docker/entrypoint.sh

# nginx listens on $PORT (default 8000)
EXPOSE 8000

# Configure health check endpoint
HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 \
    CMD curl -fsS -o /dev/null http://localhost:${PORT:-8000}/up || exit 1

ENTRYPOINT ["/var/www/html/docker/entrypoint.sh"]

CMD ["/usr/bin/supervisord", "-c", "/etc/supervisor/conf.d/supervisord.conf"]
