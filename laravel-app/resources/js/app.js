import '../css/app.css';
import { createApp, h } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';
import { configureEcho } from '@laravel/echo-vue';
import { api } from '@/lib/http';

// Realtime (Laravel Reverb). Private channels are authorized with the same session + CSRF cookie as the rest.
configureEcho({
    broadcaster: 'reverb',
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
    title: (title) => (title ? `${title} · Business CRM` : 'Business CRM'),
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
