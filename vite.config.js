import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js'],
            refresh: true,
        }),
        vue({
            template: { transformAssetUrls: { base: null, includeAbsolute: false } },
        }),
        tailwindcss(),
    ],
    server: {
        // Only the app's own files need watching: vendor/ alone has thousands of folders and can hit the
        // system's file-watcher limit (ENOSPC).
        watch: { ignored: ['**/storage/**', '**/vendor/**', '**/collector-worker/node_modules/**', '**/tests/**'] },
    },
});
