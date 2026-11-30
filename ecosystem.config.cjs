// PM2: the background processes of the CRM. The website itself runs in php-fpm behind nginx (deploy/nginx.conf).
//
//   pm2 start ecosystem.config.cjs      first time        pm2 save && pm2 startup     start again after a reboot
//   pm2 reload ecosystem.config.cjs     after a deploy    pm2 logs crm-queue           see what a process does
//   pm2 status
module.exports = {
    apps: [
        {
            // Incoming WhatsApp messages, bulk sending, push notifications, call time-outs, recordings to R2, backups.
            name: 'crm-queue',
            script: 'artisan',
            interpreter: 'php',
            args: 'queue:work --tries=5 --sleep=1 --max-time=3600', // exits every hour; PM2 starts it fresh (no memory creep)
            cwd: __dirname,
            autorestart: true,
            kill_timeout: 60000, // a bulk slice runs at most ~45 s: let it finish on stop/reload
            max_memory_restart: '400M',
        },
        {
            // Realtime (Laravel Reverb WebSockets): ringing calls, live inbox. nginx forwards wss://<domain>/app here.
            name: 'crm-reverb',
            script: 'artisan',
            interpreter: 'php',
            args: 'reverb:start --host=127.0.0.1', // port: REVERB_SERVER_PORT in .env (default 8080)
            cwd: __dirname,
            autorestart: true,
            kill_timeout: 10000,
        },
        {
            // Scheduled tasks: database backups to R2, recording upload/clean-up, housekeeping.
            name: 'crm-scheduler',
            script: 'artisan',
            interpreter: 'php',
            args: 'schedule:work',
            cwd: __dirname,
            autorestart: true,
        },
        {
            // Google Maps collector (Node + Puppeteer/Chrome).
            name: 'crm-collector',
            script: 'collector-worker/worker.js',
            cwd: __dirname,
            autorestart: true,
            kill_timeout: 90000, // on stop it finishes the current listing and marks the run "stopped"
            max_memory_restart: '700M', // Node only; Chrome is a separate process
            env: { NICE: 15 }, // CPU priority: yields to the website when the server is busy
        },
    ],
};
