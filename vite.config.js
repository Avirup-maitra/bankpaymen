import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js', 'resources/js/payment-dashboard.js', 'resources/js/job-cash-flow.js', 'resources/js/job-cash-flow-workspace.js', 'resources/js/ceo-dashboard.js'],
            refresh: true,
        }),
    ],
});
