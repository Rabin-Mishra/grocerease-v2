# ==========================================
# STAGE 1: Frontend Asset Builder
# ==========================================
FROM node:20-alpine AS frontend-builder

WORKDIR /app

# Install Node dependencies
COPY package.json package-lock.json* vite.config.js ./
RUN npm install --ignore-scripts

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

LABEL maintainer="Senior DevOps Engineer <devops@grocerease.com>"
LABEL description="GrocerEase v2 Production Application Container"

# Install system dependencies & PHP extension build tools
RUN apk add --no-linux-headers --no-cache \
    nginx \
    supervisor \
    bash \
    curl \
    git \
    libpng-dev \
    libjpeg-turbo-dev \
    freetype-dev \
    libzip-dev \
    libxml2-dev \
    icu-dev \
    oniguruma-dev \
    postgresql-dev \
    sqlite-dev \
    shadow \
    tzdata \
    fcgi

# Configure and install PHP extensions required by Laravel & Intervention Image
RUN docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) \
        pdo \
        pdo_pgsql \
        pdo_sqlite \
        gd \
        mbstring \
        zip \
        xml \
        intl \
        opcache \
        bcmath \
        exif \
        fileinfo

# Configure Production PHP settings
RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/nginx.conf /etc/nginx/nginx.conf
COPY docker/supervisord.conf /etc/supervisor/conf.d/supervisord.conf

# Set working directory
WORKDIR /var/www/html

# Copy application source code
COPY . .

# Copy built vendor dependencies from composer-builder stage
COPY --from=composer-builder /app/vendor ./vendor

# Copy built frontend assets from frontend-builder stage
COPY --from=frontend-builder /app/public/build ./public/build

# Set permissions for Nginx and PHP-FPM user
RUN chown -R www-data:www-data /var/www/html \
    && chmod -R 775 /var/www/html/storage /var/www/html/bootstrap/cache \
    && chmod +x /var/www/html/docker/entrypoint.sh

# Expose HTTP port
EXPOSE 80

# Configure health check endpoint
HEALTHCHECK --interval=30s --timeout=5s --start-period=15s --retries=3 \
    CMD curl -f http://localhost/ || exit 1

ENTRYPOINT ["/var/www/html/docker/entrypoint.sh"]

CMD ["/usr/bin/supervisord", "-c", "/etc/supervisor/conf.d/supervisord.conf"]
