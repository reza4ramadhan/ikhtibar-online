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
    // Target browser lama: HP siswa bisa memakai Chrome/WebView/Samsung Internet versi lama.
    // Default Vite 8 (Chrome 111+) menulis media query sebagai (width<=900px); browser sebelum
    // Chrome 104 mengabaikan seluruh bloknya, sehingga halaman ujian tampil dua kolom di HP.
    build: {
        target: ['es2020', 'chrome87', 'edge88', 'firefox78', 'safari14'],
        cssTarget: ['chrome87', 'edge88', 'firefox78', 'safari14'],
    },
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
