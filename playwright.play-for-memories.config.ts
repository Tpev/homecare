import { defineConfig } from '@playwright/test';
import { resolve } from 'node:path';
import { closeSync, openSync } from 'node:fs';

const baseURL = 'http://127.0.0.1:8038';
const database = resolve('database', 'memories-test.sqlite');
closeSync(openSync(database, 'a'));

export default defineConfig({
    testDir: './tests/e2e/specs',
    testMatch: 'play-for-memories.spec.ts',
    outputDir: './test-results/play-for-memories',
    use: { baseURL, screenshot: 'only-on-failure' },
    webServer: {
        stderr: 'ignore',
        command: 'php artisan migrate --quiet --no-interaction && php -S 127.0.0.1:8038 -t public tests/e2e/memories-server.php',
        url: baseURL + '/play-for-memories',
        env: {
            APP_ENV: 'playwright',
            APP_URL: baseURL,
            CACHE_STORE: 'file',
            CACHE_PREFIX: 'memories_e2e',
            SESSION_DRIVER: 'file',
            SESSION_COOKIE: 'memories_test_session',
            DB_CONNECTION: 'sqlite',
            DB_URL: '',
            DB_DATABASE: database,
            MAIL_MAILER: 'array',
            MEMORIES_PREVIEW_CODES: 'true',
        },
    },
});
