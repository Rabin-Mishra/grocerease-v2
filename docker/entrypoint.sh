#!/bin/sh
set -e

echo "🚀 Starting GrocerEase v2 Container Initialization..."

# Supervisor reads this to decide whether to start the queue workers.
export RUN_QUEUE_WORKERS="${RUN_QUEUE_WORKERS:-true}"

# Ensure storage directories exist and have proper permissions
mkdir -p /var/www/html/storage/framework/cache/data \
         /var/www/html/storage/framework/sessions \
         /var/www/html/storage/framework/views \
         /var/www/html/storage/logs

chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache
chmod -R 775 /var/www/html/storage /var/www/html/bootstrap/cache

# Create storage symlink if it doesn't exist
if [ ! -L /var/www/html/public/storage ]; then
    echo "🔗 Creating storage symlink..."
    php artisan storage:link --no-interaction || true
fi

# Run production optimization caches if APP_ENV is production
if [ "$APP_ENV" = "production" ]; then
    echo "⚡ Optimizing Laravel performance for Production..."
    php artisan config:cache
    php artisan route:cache
    php artisan view:cache
    php artisan event:cache
else
    echo "🔧 Running in development mode ($APP_ENV)..."
    php artisan config:clear
    php artisan route:clear
    php artisan view:clear
fi

# Execute database migrations
if [ "$SKIP_MIGRATIONS" != "true" ]; then
    echo "🗄️ Running Database Migrations..."
    php artisan migrate --force --no-interaction
fi

echo "✅ Initialization Complete! Handing over process control..."

exec "$@"
