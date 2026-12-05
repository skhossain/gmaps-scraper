# Business CRM – Laravel + Vue + PostgreSQL

The rewrite of the old Express app (its files are no longer in this repository; it keeps running on the server
until the switch-over, see `deploy/SWITCHOVER.md`): Google Maps collector, CRM,
WhatsApp inbox with calling, per-user permissions, activity log, mobile app.

The Google Maps collector itself stays a small **Node.js worker** (Puppeteer drives Chrome, which PHP
cannot do well). Laravel queues collector jobs and the worker writes businesses straight into PostgreSQL.

## Status

| Phase | What | State |
|---|---|---|
| 1 | PostgreSQL schema, models, import from the old SQLite database | **done** |
| 2 | Login, users & permissions, activity log (Vue 3 + Inertia) | **done** |
| 3 | Business list, CRM, templates, settings, CSV export, Node collector worker | **done** |
| 4 | WhatsApp webhook, inbox, bulk sending, Meta templates (database queue) | **done** |
| 5 | WhatsApp calls (Laravel Reverb realtime + WebRTC), web push + FCM, PWA / mobile app | **done** |
| 6 | Backups + call recordings to Cloudflare R2, PM2 + nginx setup, switch-over guide | **done** |

## Local setup

Needs PHP 8.3+, PostgreSQL 14+ (with the `pg_trgm` extension, part of the standard package). The PHP packages
(`vendor/`) are in git, so Composer is only needed to add or update packages (then commit `vendor/`, see `deploy/CI.md`).

```bash
cp .env.example .env && php artisan key:generate
# create the database (as the postgres superuser), then put the same values in .env (DB_*)
#   CREATE ROLE crm LOGIN PASSWORD '...';
#   CREATE DATABASE crm OWNER crm;
php artisan migrate
npm ci && npm run build      # offline, from .npm-cache; or `npm run dev` while working on the Vue pages
php artisan serve --port=8100     # http://localhost:8100
```

## Collector worker (Google Maps)

Starting a search on the Collector page only queues it (table `scrape_runs`). A separate Node.js process runs it:

```bash
cd collector-worker
npm ci --omit=dev                    # offline
node install-browser.cjs             # once: its browser, Chrome Headless Shell, into collector-worker/chrome/
node worker.js                       # keep it running (pm2 / systemd); `node worker.js --once` = one run, then exit
```

It reads the database settings from `../.env`, takes one run at a time, saves businesses straight into
PostgreSQL (skipping duplicates by map link or by the last 10 digits of the phone), and writes progress and
log lines the page shows. The Stop button takes effect within a second. If the page says the worker is
offline, this process is not running. `CHROME_PATH` picks the browser; `NICE` (default 15) keeps it gentle on
the CPU. Log lines older than 30 days are deleted automatically.

## WhatsApp (Cloud API)

Put the values in `.env` (`WHATSAPP_TOKEN`, `WHATSAPP_PHONE_NUMBER_ID`, `WHATSAPP_BUSINESS_ACCOUNT_ID`,
`WHATSAPP_VERIFY_TOKEN`, `WHATSAPP_APP_SECRET`; on the server the old app's `.env` has them). In Meta's app settings the
webhook URL is `https://<domain>/webhooks/whatsapp` with the same verify token, subscribed to `messages`.
Meta can only call one URL: switch it from the old app to this one on switch-over day.

**A queue worker must run** – incoming webhooks and bulk sends are processed by it:

```bash
php artisan queue:work --tries=5      # keep it running (supervisor / systemd / pm2); restart it after a deploy
```

- The webhook checks Meta's signature, answers at once, and queues the payload (retried on errors; a repeated
  delivery is ignored).
- Inbox: free text only inside the customer's 24-hour window, otherwise an approved template. Received photos,
  voice notes and files are fetched from Meta when opened. Messages to a saved business also go into its CRM log.
- Bulk: the recipient list is fixed at start; the job sends for 45 s, saves its position and queues its next part,
  so a long run never times out and a restarted worker continues without sending anyone a second message.
  Errors that would fail every message (expired token, ...) stop the run; "not on WhatsApp" marks the business.
- Templates page: "Submit to Meta" turns `{name}` into `{{1}}` and remembers which field each variable is.

## Calls, realtime and push (phase 5)

**Processes that must keep running** (production: supervisor / systemd / pm2):

| Process | PM2 name (`ecosystem.config.cjs`) | Without it |
|---|---|---|
| Web | – php-fpm behind nginx (`deploy/nginx.conf`; dev: `php artisan serve`) | nothing works |
| Queue worker | `crm-queue` | no incoming messages, bulk, push, call time-outs, recordings to R2 |
| Realtime | `crm-reverb` | no ringing, no live inbox (pages fall back to slow refresh) |
| Scheduler | `crm-scheduler` | no automatic backups, recordings not swept |
| Collector | `crm-collector` | Google Maps searches wait in the queue |

`pm2 start ecosystem.config.cjs`, then `pm2 save && pm2 startup`. Updating: `bash deploy/deploy.sh`.
Moving from the old app: **`deploy/SWITCHOVER.md`**.

- **Calls:** an incoming WhatsApp call rings on every page for users with "Receive WhatsApp calls" (and as a push
  notification when the app is closed). The first to answer gets it (one atomic database update). Audio flows
  directly between the agent's browser/app and Meta (WebRTC); the server only relays the SDP offer/answer.
  Calling out needs the customer's call permission ("Ask call permission" in the inbox). A call keeps going while
  the agent moves between pages; closing or reloading the tab ends it (the browser warns first).
- **Calling must be switched on** for the number: Inbox → Calls tab → "Enable calling", and the Meta webhook must
  be subscribed to the `calls` field. Microphone and push need **HTTPS**.
- **Reverb behind nginx:** proxy `wss://<domain>/app` and `/apps` to `127.0.0.1:8080`, then set
  `VITE_REVERB_HOST=<domain>`, `VITE_REVERB_PORT=443`, `VITE_REVERB_SCHEME=https` and run `npm run build` again
  (these values are compiled into the JavaScript).
- **ICE_SERVERS:** a TURN server helps agents on strict office or mobile networks where audio would otherwise fail.
- **Push:** users tap "Enable alerts" once per device. Web push uses the VAPID keys already in the settings table
  (carried over from the old app, so existing subscriptions keep working). The Android app uses FCM (below).
- **Android app:** kept **outside this project** (the server does not need it), at
  `/media/shakhawat/E87B-7E6A/ProbalApps/business-crm-android/` - a Capacitor shell around this web app with a
  full-screen ringing screen for incoming calls. See its README. What it needs from this server: HTTPS, the
  Firebase service-account file in `FCM_SERVICE_ACCOUNT_FILE`, and the push code here (`app/Services/Push.php`
  sends call events to Android as FCM data messages).

## Call recording

On by default (Inbox → Calls → "Record calls"). The audio of a WhatsApp call never passes through the server
(WebRTC goes straight between the agent's device and Meta), so the **agent's device records** both voices and sends
10-second pieces during the call. They are joined into one file on the server (`storage/app/private/recordings/`),
and when the call ends a queue job uploads it to R2 (`<R2_PREFIX>recordings/YYYY/MM/`) and deletes the server copy.
If the phone dies mid-call, everything up to the last piece is kept; `crm:recordings` (scheduler) finishes such
recordings, uploads any left on the server (e.g. after R2 was configured), and deletes old ones if
`RECORDINGS_KEEP_DAYS` is set. Listening needs the permission "Listen to call recordings" and is written to the
activity log. Tell customers that calls may be recorded (local law).

## Database backups (R2)

`crm:backup` (scheduler, every `BACKUP_EVERY_MINUTES`, skipped when nothing changed, at least daily) uploads a
`pg_dump` to `<R2_PREFIX>backups/`; only the newest `BACKUP_KEEP_RECENT` (2) are kept, older ones are deleted automatically (optional extra: one per day for
`BACKUP_KEEP_DAYS`). Status and "Back up now": Templates & settings page. Restore: `php artisan crm:backup-restore`
(see `deploy/SWITCHOVER.md`). For backups more often than hourly with no data loss window, use PostgreSQL WAL
archiving (e.g. WAL-G or pgBackRest to R2) in addition.

## Incoming calls when the app is closed

The server sends a high-priority push (FCM / web push) the moment a call arrives, so the phone shows
"Incoming WhatsApp call" even when the app is closed or swiped away; tapping it opens the app, which can answer
while the call is still ringing (Meta allows 30-60 s). It is a notification with a sound, not a full-screen
ringing screen like WhatsApp's own: that needs native code (Android full-screen call notification; iPhone CallKit
with VoIP push) in the Capacitor app. Some Android phones (e.g. Xiaomi, Oppo) delay pushes for "battery saving":
allow the app to run in the background in the phone's settings.

## Tests

`php artisan test` runs against a **separate** database, `probal_crm_test` (see `phpunit.xml`); it is wiped on
every run, so never point it at real data. Create it once: `CREATE DATABASE probal_crm_test OWNER probal_crm;`

## Bringing the data over from the live server

**1. Take a consistent copy on the live server.** Do not copy `data/businesses.db` with `cp`/`scp`
directly: the app runs SQLite in WAL mode, so recent changes may sit in `businesses.db-wal`.
In the old app's folder on the server (e.g. `/var/www/gmaps-scraper`):

```bash
node -e "require('better-sqlite3')('data/businesses.db').backup('/tmp/businesses-backup.db').then(()=>console.log('done'))"
```

**2. Download it**

```bash
scp ubuntu@YOUR_SERVER:/tmp/businesses-backup.db ~/businesses-backup.db
```

**3. Try the import (changes nothing)**

```bash
php artisan crm:import-sqlite ~/businesses-backup.db --dry-run
```

It prints, per table, the rows in SQLite, imported, and skipped (with the reason, e.g. a message whose
business was deleted long ago).

**4. Import for real**

```bash
php artisan crm:import-sqlite ~/businesses-backup.db --fresh --temp-password='Choose-A-Temp-Password'
```

- Ids are kept, so links like `crm?business=123` keep working.
- Old passwords cannot be carried over (the old app hashed them with Node's scrypt, which Laravel
  cannot check). Every user gets the temporary password and must change it at first sign-in.
  Or set them one by one: `php artisan crm:set-password <username>`.
- `--fresh` empties PostgreSQL first. Without it the command refuses to run on a database with data.
- The whole import is one transaction: if anything fails, nothing is written.

On switch-over day: stop the old app, take the final copy, import, then point nginx/DNS and the Meta
webhook URL at the new app.

## Commands

| Command | Purpose |
|---|---|
| `php artisan crm:import-sqlite <file>` | Import from the old app (see above) |
| `php artisan crm:create-admin <username>` | First admin on an empty database |
| `php artisan crm:set-password <username>` | Set a password from the server (`--temporary` = must change at sign-in) |

## Where things are

- `database/migrations/` – schema. Notable: `businesses.phone_tail` (last 10 digits, generated) matches any
  phone format; trigram GIN indexes for substring search; a trigger keeps `businesses.last_activity` current.
- `config/permissions.php` – the 15 permission keys (same as the old app).
- `app/Models/` – Eloquent models. `User::hasPermission()`, `Business::findByPhone()`, `WaConversation::windowOpen()`.
- `app/Console/Commands/` – the commands above.
- `app/Http/Controllers/` – `AuthController` (login, throttled to 8 tries per 15 min), `PasswordController`
  (forced change after import/reset), `UserController` (who may grant what), `AuditLogController`.
- `app/Http/Middleware/` – `perm:a,b` route permission check, `password.changed`, Inertia shared props.
- `app/Support/Audit.php` – `Audit::log('action', [type, id], [details])` for the activity log.
- `resources/js/pages/` – Vue pages (Inertia), `resources/js/layouts/AppLayout.vue` – nav filtered by permission.
- `resources/js/components/` – `CollectorPanel` (search form + live progress), `DistrictPicker`, `BusinessTable`.
- `resources/js/lib/` – `http.js` (JSON + CSRF), `geo.js` (districts/thanas), `messaging.js` + `useMessaging.js` (templates, open WhatsApp/SMS).
- `app/Support/BusinessFilters.php` – the shared business filters/search; `AppSettings.php` – typed settings.
- `collector-worker/worker.js` – the Google Maps collector (Node + Puppeteer).
- `app/Services/WhatsApp/` – `WhatsAppClient` (Graph API), `Inbox`, `MetaTemplates`, `WebhookHandler`;
  `app/Jobs/` – `ProcessWhatsAppWebhook`, `ProcessBulkRun`, `ExpireCall`, `SendPush`.
- `app/Services/WhatsApp/Calls.php` – call signalling; `app/Services/Push.php` – web push + FCM;
  `app/Support/Realtime.php` + `app/Events/RealtimeEvent.php` – Reverb events; `routes/channels.php` – who hears what.
- `resources/js/lib/calls.js` – calls in the browser (WebRTC, ringing); `components/CallWidget.vue` – the call panel;
  `lib/push.js` – device registration; `lib/realtime.js` – live updates; `public/sw.js` – notifications + installable app.
