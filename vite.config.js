import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            // exam.*: halaman siswa (tanpa Tailwind, CSP ketat). app.*: halaman lain.
            input: [
                'resources/css/app.css',
                'resources/js/app.js',
                'resources/css/exam.css',
                'resources/js/exam.js',
                'resources/css/filament/guru/theme.css',
                'resources/js/guru-editor.js',
            ],
            refresh: true,
        }),
        tailwindcss(),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
