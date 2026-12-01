#!/usr/bin/env bash
# Updates the CRM on the server after new code is pushed:   cd /var/www/crm && bash deploy/deploy.sh
# Safe to run again. Stops at the first error (set -e), leaving the running version in place.
# PHP packages (vendor/) come from git, so the server needs no Composer.
set -euo pipefail
cd "$(dirname "$0")/.."

echo "== Pull the new code"
git pull --ff-only

echo "== Laravel's package list (vendor/ may have changed), JavaScript dependencies, build the pages"
php artisan package:discover
npm ci                                          # offline: from .npm-cache in git (see .npmrc)
npm run build
(cd collector-worker && npm ci --omit=dev)        # offline too; uses the system Chrome (no download)

echo "== Database changes"
php artisan migrate --force

echo "== Cache config, routes, views"
php artisan optimize

echo "== Restart the background processes"
php artisan queue:restart   # queue workers finish their current job, then PM2 starts them on the new code
pm2 reload ecosystem.config.cjs --update-env || pm2 start ecosystem.config.cjs
pm2 save

echo "Done."
