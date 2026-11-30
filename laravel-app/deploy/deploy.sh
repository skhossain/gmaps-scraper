#!/usr/bin/env bash
# Updates the CRM on the server after new code is pushed:   cd laravel-app && bash deploy/deploy.sh
# Safe to run again. Stops at the first error (set -e), leaving the running version in place.
set -euo pipefail
cd "$(dirname "$0")/.."

echo "== Pull the new code"
git -C .. pull --ff-only

echo "== PHP and JavaScript dependencies, build the pages"
composer install --no-dev --optimize-autoloader --no-interaction
npm ci
npm run build
(cd collector-worker && npm ci --omit=dev)

echo "== Database changes"
php artisan migrate --force

echo "== Cache config, routes, views"
php artisan optimize

echo "== Restart the background processes"
php artisan queue:restart   # queue workers finish their current job, then PM2 starts them on the new code
pm2 reload ecosystem.config.cjs --update-env || pm2 start ecosystem.config.cjs
pm2 save

echo "Done."
