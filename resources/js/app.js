import '@/lib/backClose'; // must stay before Inertia (see the file)
import '../css/app.css';
import { createApp, h } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';
import { configureEcho } from '@laravel/echo-vue';
import { api } from '@/lib/http';
import { initFontSize } from '@/lib/fontSize';

initFontSize();

// Realtime (Laravel Reverb). Private channels are authorized with the same session + CSRF cookie as the rest.
// Opened through a proxy or tunnel under another name (e.g. the Android app testing via cloudflared)? Then reach
// Reverb through that same address; the proxy forwards /app to it, as nginx does on the server.
const env = import.meta.env;
const viaProxy = env.VITE_REVERB_HOST && location.hostname !== env.VITE_REVERB_HOST;
const https = location.protocol === 'https:';
configureEcho({
    broadcaster: 'reverb',
    ...(viaProxy ? { wsHost: location.hostname, wsPort: Number(location.port) || 80, wssPort: Number(location.port) || 443, forceTLS: https, enabledTransports: https ? ['wss'] : ['ws'] } : {}),
    authorizer: (channel) => ({
        authorize: (socketId, callback) =>
            api('POST', '/broadcasting/auth', { socket_id: socketId, channel_name: channel.name })
                .then((data) => callback(null, data))
                .catch((error) => callback(error)),
    }),
});

// Installable app + push notifications (public/sw.js).
if ('serviceWorker' in navigator) navigator.serviceWorker.register('/sw.js').catch(() => {});

createInertiaApp({
    title: (title) => (title ? `${title} · Probal CRM` : 'Probal CRM'),
    resolve: (name) => {
        const pages = import.meta.glob('./pages/**/*.vue', { eager: true });
        const page = pages[`./pages/${name}.vue`];
        if (!page) throw new Error(`Page not found: ${name}`);
        return page;
    },
    setup({ el, App, props, plugin }) {
        createApp({ render: () => h(App, props) }).use(plugin).mount(el);
    },
    progress: { color: '#0f766e' },
});
