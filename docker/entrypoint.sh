#!/bin/sh
set -e

export PORT="${PORT:-10000}"
envsubst '${PORT}' < /etc/nginx/templates/default.conf.template > /etc/nginx/conf.d/default.conf

php artisan config:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan migrate --force

# Scoped to AdminUserSeeder only (not the full db:seed) — resets just the admin
# account to a known-good state on every deploy, without touching products/sales data.
php artisan db:seed --class=AdminUserSeeder --force

exec supervisord -c /etc/supervisor/conf.d/supervisord.conf
