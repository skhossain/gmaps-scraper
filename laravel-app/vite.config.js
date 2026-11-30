import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js'],
            refresh: true,
            fonts: [bunny('Manrope', { weights: [400, 500, 600, 700] })],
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
