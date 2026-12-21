import { defineConfig } from '@playwright/test';

const baseURL = 'http://127.0.0.1:8038';

export default defineConfig({
    testDir: './tests/e2e/specs',
    testMatch: 'play-for-memories.spec.ts',
    outputDir: './test-results/play-for-memories',
    use: { baseURL, screenshot: 'only-on-failure' },
    webServer: {
        command: 'php artisan serve --host=127.0.0.1 --port=8038 --tries=1 --no-reload',
        url: baseURL + '/play-for-memories',
        env: {
            APP_ENV: 'playwright',
            APP_URL: baseURL,
            CACHE_STORE: 'file',
            SESSION_DRIVER: 'file',
            SESSION_COOKIE: 'memories_test_session',
            DB_CONNECTION: 'sqlite',
            DB_DATABASE: ':memory:',
        },
    },
});
