#!/bin/sh
set -e

cd /var/www/html

fail() {
    echo "❌ $1" >&2
    exit 1
}

echo "🚀 Starting GrocerEase v2 Container Initialization..."

# ── Environment ──────────────────────────────────────────────────────────────
# Final values first: "config:cache" below freezes them.

if [ "$APP_DEMO" = "true" ]; then
    echo "🧪 Demo mode: the SQLite database is recreated on every start."

    export APP_ENV="${APP_ENV:-production}"
    export APP_DEBUG="${APP_DEBUG:-false}"
    export LOG_CHANNEL="${LOG_CHANNEL:-stderr}"

    # Fixed on purpose. The database below is deleted, so it must never be one
    # that comes from the environment.
    unset DB_URL
    export DB_CONNECTION=sqlite
    export DB_DATABASE=/var/www/html/database/database.sqlite
    export SESSION_DRIVER=file
    export CACHE_STORE=file
    export QUEUE_CONNECTION=sync
    export RUN_QUEUE_WORKERS=false
    export MAIL_MAILER=log
    export FILESYSTEM_DISK=local

    export PHP_FPM_MAX_CHILDREN="${PHP_FPM_MAX_CHILDREN:-4}"
    export NGINX_WORKERS="${NGINX_WORKERS:-1}"

    # Koyeb sets KOYEB_PUBLIC_DOMAIN, and there the app is only reachable through
    # Koyeb's proxy. https://www.koyeb.com/docs/build-and-deploy/environment-variables
    if [ -n "$KOYEB_PUBLIC_DOMAIN" ]; then
        export APP_URL="${APP_URL:-https://$KOYEB_PUBLIC_DOMAIN}"
        export TRUSTED_PROXIES="${TRUSTED_PROXIES:-*}"
    fi
fi

if [ -z "$APP_KEY" ] && [ ! -f .env ]; then
    fail "APP_KEY is not set. Generate one with: echo \"base64:\$(openssl rand -base64 32)\""
fi

export PORT="${PORT:-8000}"
export NGINX_WORKERS="${NGINX_WORKERS:-auto}"
export PHP_FPM_MAX_CHILDREN="${PHP_FPM_MAX_CHILDREN:-5}"
# Supervisor reads this to decide whether to start the queue workers.
export RUN_QUEUE_WORKERS="${RUN_QUEUE_WORKERS:-true}"

if [ "$APP_ENV" = "production" ]; then
    export PHP_OPCACHE_VALIDATE_TIMESTAMPS=0
else
    export PHP_OPCACHE_VALIDATE_TIMESTAMPS=1
fi

# ── nginx ────────────────────────────────────────────────────────────────────
case "$PORT" in *[!0-9]*) fail "PORT must be a number." ;; esac
case "$NGINX_WORKERS" in auto) ;; *[!0-9]*) fail "NGINX_WORKERS must be a number or auto." ;; esac

sed -e "s/__PORT__/$PORT/g" -e "s/__WORKERS__/$NGINX_WORKERS/g" \
    /etc/nginx/nginx.conf.template > /etc/nginx/nginx.conf

# ── Laravel ──────────────────────────────────────────────────────────────────
mkdir -p storage/framework/cache/data \
         storage/framework/sessions \
         storage/framework/views \
         storage/logs

if [ "$APP_DEMO" = "true" ]; then
    rm -f "$DB_DATABASE" "$DB_DATABASE-journal" "$DB_DATABASE-wal" "$DB_DATABASE-shm"
    touch "$DB_DATABASE"
fi

# Create storage symlink if it doesn't exist
if [ ! -L public/storage ]; then
    echo "🔗 Creating storage symlink..."
    php artisan storage:link --no-interaction || true
fi

# Run production optimization caches if APP_ENV is production
if [ "$APP_ENV" = "production" ]; then
    echo "⚡ Optimizing Laravel performance for Production..."
    # Config, routes, views and events in one process: every artisan call boots
    # Laravel, which takes about 5 seconds on Koyeb's 0.1 vCPU.
    php artisan optimize
else
    echo "🔧 Running in development mode ($APP_ENV)..."
    php artisan config:clear
    php artisan route:clear
    php artisan view:clear
fi

if [ "$APP_DEMO" = "true" ]; then
    echo "🗄️ Creating and seeding the demo database..."
    php artisan migrate --force --seed --no-interaction
elif [ "$SKIP_MIGRATIONS" != "true" ]; then
    echo "🗄️ Running Database Migrations..."
    php artisan migrate --force --no-interaction
fi

# After the artisan commands above, which run as root and may create files.
chown -R www-data:www-data storage bootstrap/cache
chmod -R 775 storage bootstrap/cache
if [ "$APP_DEMO" = "true" ]; then
    chown www-data:www-data database "$DB_DATABASE"
fi

echo "✅ Initialization Complete! Handing over process control..."

exec "$@"
