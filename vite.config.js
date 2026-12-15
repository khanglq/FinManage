import { defineConfig, loadEnv } from 'vite';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';

export default defineConfig(({ mode }) => {
    const env = loadEnv(mode, process.cwd(), 'FINMANAGE_VITE_BUILD_DIRECTORY');
    const buildDirectory = process.env.FINMANAGE_VITE_BUILD_DIRECTORY || env.FINMANAGE_VITE_BUILD_DIRECTORY || 'build';
    return {
    build: {
        chunkSizeWarningLimit: 750,
    },
    plugins: [
        laravel({
            input: ['resources/js/app.js'],
            buildDirectory,
            refresh: true,
        }),
        vue(),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
    };
});
