# Moving from the old Express app to the Laravel app

The old app runs on the server in **`/var/www/gmaps-scraper`** (PM2 name `gmaps-scraper`, SQLite in
`/var/www/gmaps-scraper/data/businesses.db`). It keeps running until the very last step, and no step here changes it.
If something goes wrong, you switch back (see **Rollback**).

The new app goes into a **separate folder, `/var/www/crm`**. Important: the old app's files have been deleted from
the git repository, so **never run `git pull` in `/var/www/gmaps-scraper`** once that deletion has been pushed:
it would delete the running old app. Use `/var/www/crm` for everything new.

Commands are for Ubuntu 24.04. The live domain is `datacollec.probaldip.com` (behind Cloudflare); change the paths if yours differ.

## A. Prepare the server (once)

```bash
sudo apt install nginx postgresql postgresql-client \
  php8.4-fpm php8.4-cli php8.4-pgsql php8.4-mbstring php8.4-xml php8.4-curl php8.4-zip php8.4-bcmath php8.4-intl
# No Composer needed: the PHP packages (vendor/) are in git.   Node 20+ and PM2 are already there for the old app.
```

No internet is needed for the app's own packages either: `npm ci` installs from `.npm-cache/` in git (`.npmrc`
sets `offline=true`), and Puppeteer does not download a Chrome. The Google Maps collector uses a Chrome on the server.

**Chrome for the collector on the ARM64 server.** Google Chrome has no Linux ARM64 build, and the Chromium snap needs
about 1 GB (gnome, mesa, cups snaps). Use **Chrome Headless Shell** instead (the browser engine only, ~283 MB, from
Playwright's builds of Chrome for Testing). The collector finds it in `/opt` and starts it in Puppeteer's shell mode:

```bash
# on a PC (the server may not reach the download), then copy it over:
curl -LO https://cdn.playwright.dev/builds/cft/159.0.8154.6/linux-arm64/chrome-headless-shell-linux-arm64.zip
scp chrome-headless-shell-linux-arm64.zip <user>@<server>:/tmp/
# on the server:
sudo apt install --no-install-recommends unzip libnss3 libnspr4 libglib2.0-0t64 libatk1.0-0t64 libatspi2.0-0t64 \
  libdbus-1-3 libx11-6 libxcomposite1 libxdamage1 libxext6 libxfixes3 libxrandr2 libgbm1 libexpat1 libxcb1 \
  libxkbcommon0 libudev1 libasound2t64
sudo unzip -q /tmp/chrome-headless-shell-linux-arm64.zip -d /opt && rm /tmp/chrome-headless-shell-linux-arm64.zip
/opt/chrome-headless-shell-linux-arm64/chrome-headless-shell --version     # prints the version: it runs
pm2 restart crm-collector    # its log: "Chrome: /opt/chrome-headless-shell-linux-arm64/chrome-headless-shell"
```

Any other Chrome also works: `/usr/bin/google-chrome`, `/usr/bin/chromium`, `/snap/bin/chromium`, or `CHROME_PATH`
in `.env`.

Database:

```bash
sudo -u postgres psql -c "CREATE ROLE crm LOGIN PASSWORD 'choose-a-strong-password';"
sudo -u postgres psql -c "CREATE DATABASE crm OWNER crm;"
```

### Sharing the server with other projects

Nothing here touches another project's data or processes:

- **Redis**: not used (sessions, cache and queue are in PostgreSQL). Should it ever be, `.env` already gives this
  app its own Redis databases (10, 11) and key prefix (`probal_crm_`).
- **PostgreSQL**: its own role and database (`crm`).
- **PM2**: all names start with `crm-`; `pm2 reload ecosystem.config.cjs` only touches these.
- **Ports**: two Reverb ports, both set in `.env` (each project on the server needs its own):
  - `REVERB_SERVER_PORT` (+ the same in `REVERB_PORT`): where Reverb listens on `127.0.0.1`, default 8080. PM2 reads it
    from `.env`. Check it is free first: `ss -ltnp | grep :8080`. Use the same port in the `proxy_pass` lines of
    `deploy/nginx.conf`.
  - `VITE_REVERB_PORT`: the public port browsers connect to. 443 goes through the normal site. For a port of its own,
    enable the last server block in `deploy/nginx.conf` and open the port in the firewall. Behind Cloudflare only
    443, 2053, 2083, 2087, 2096 and 8443 work. Run `npm run build` after changing it (it is compiled into the pages).
- **nginx**: its own site file and `server_name`.

## B. Install the new app next to the old one

```bash
git clone -b dev git@github.com:skhossain/gmaps-scraper.git /var/www/crm   # the new app (branch dev); a new folder: the old app is untouched
cd /var/www/crm
cp deploy/env.production.example .env        # fill in: DB_PASSWORD, WhatsApp (copy from /var/www/gmaps-scraper/.env), R2, Reverb keys
php artisan key:generate
php artisan package:discover                 # vendor/ comes from git, no composer install
npm ci && npm run build
(cd collector-worker && npm ci --omit=dev)   # npm ci needs no internet: packages come from .npm-cache in git
php artisan migrate --force
php artisan optimize
sudo chown -R www-data:www-data storage bootstrap/cache
```

nginx: copy `deploy/nginx.conf` (it is commented). **Test first on a second name**, e.g. `newcrm.probaldip.com`, so
the old app stays on the real domain: `certbot --nginx -d newcrm.probaldip.com`.
For that test, `APP_URL` and `VITE_REVERB_HOST` must be the test name (then `npm run build` and `php artisan optimize`).

## C. Trial run with a copy of the live data (changes nothing in the old app)

```bash
cd /var/www/gmaps-scraper        # the old app's folder (it has better-sqlite3 installed)
node -e "require('better-sqlite3')('data/businesses.db').backup('/tmp/live-copy.db').then(()=>console.log('done'))"
cd /var/www/crm
php artisan crm:import-sqlite /tmp/live-copy.db --dry-run         # read the table it prints
php artisan crm:import-sqlite /tmp/live-copy.db --fresh --temp-password='Temp-Pass-2026'
pm2 start ecosystem.config.cjs
```

Check on the test name: sign in (you are asked for a new password), Collector list and a small search, CRM,
Templates, Users, Activity log, Settings → "Back up now" (needs R2). The inbox stays empty: Meta still sends
WhatsApp to the old app. Fix anything now; you can repeat the import as often as you like (`--fresh`).

## D. Switch-over (about 15–30 minutes; pick a quiet time)

1. Tell the users. Stop the old app: `pm2 stop gmaps-scraper`.
   From now on WhatsApp webhooks fail; Meta keeps retrying them for a while, so keep this window short.
2. Final copy and import:
   ```bash
   cd /var/www/gmaps-scraper
   node -e "require('better-sqlite3')('data/businesses.db').backup('/tmp/final-copy.db').then(()=>console.log('done'))"
   cd /var/www/crm
   php artisan crm:import-sqlite /tmp/final-copy.db --fresh --temp-password='<tell users this>' --no-interaction
   ```
3. nginx: point the real domain `datacollec.probaldip.com` at `/var/www/crm/public` (the `server_name` in `deploy/nginx.conf`),
   set `APP_URL` / `VITE_REVERB_HOST` back to the real domain, `npm run build && php artisan optimize`,
   `nginx -t && systemctl reload nginx`.
4. Meta → your app → WhatsApp → Configuration → Webhook: URL `https://datacollec.probaldip.com/webhooks/whatsapp`,
   the same verify token (`WHATSAPP_VERIFY_TOKEN`), subscribe **messages** and **calls**.
   (If the URL is the same as before, only the fields need checking.)
5. `pm2 reload ecosystem.config.cjs && pm2 save && pm2 startup` (the last one prints a command to run once,
   so everything starts again after a reboot).
6. Inbox → Calls tab → "Enable calling". Send the number a WhatsApp message and call it from a phone: it should
   ring in the app.
7. Every user signs in with the temporary password and picks their own. On each phone: "Enable alerts".

## Rollback (if something is wrong after the switch)

```bash
pm2 stop ecosystem.config.cjs            # new app's background processes
# nginx: point datacollec.probaldip.com back to the old app (proxy to 127.0.0.1:3000), reload nginx
pm2 start gmaps-scraper
```

Set the Meta webhook URL back if you changed it. The old app continues with its own SQLite data; anything done
in the new app in the meantime is not in it.

## After a week without problems

```bash
pm2 delete gmaps-scraper && pm2 save
```

Keep `/var/www/gmaps-scraper/data/businesses.db` as an archive (or upload a copy to R2), then the old folder can go. The new app's database backups and call
recordings are in R2 under `R2_PREFIX` (`crm/backups/`, `crm/recordings/`).

## Restoring the new app from an R2 backup

```bash
pm2 stop ecosystem.config.cjs && php artisan down
php artisan crm:backup-restore --list
php artisan crm:backup-restore                    # newest; or --key=<one from the list>
php artisan migrate --force && php artisan up && pm2 start ecosystem.config.cjs
```
