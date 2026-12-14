import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';
import alpineExpressions from './scripts/alpine-expressions.mjs';
import alpinePackage from 'alpinejs/package.json' with { type: 'json' };

// No external font provider is configured: the application uses the operating
// system's native font stack only, so nothing is fetched from a CDN at build
// time or at runtime.
export default defineConfig({
    define: { ALPINE_VERSION: JSON.stringify(alpinePackage.version) },
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js', 'resources/js/guest.js', 'resources/js/share.js'],
            refresh: true,
        }),
        alpineExpressions(),
        tailwindcss(),
    ],
    worker: { format: 'es' },
    build: {
        // Do not inject Vite's inline modulepreload-polyfill <script>: it would
        // violate our Content-Security-Policy (script-src has no 'unsafe-inline'
        // and the app ships no other inline scripts). Modern browsers support
        // <link rel="modulepreload"> natively, so the preload links still work.
        modulePreload: { polyfill: false },
    },
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
