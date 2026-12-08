import { defineConfig } from '@playwright/test';

const port = process.env.PLAYWRIGHT_PORT ?? '8765';

export default defineConfig({
    testDir: './tests/e2e',
    fullyParallel: false,
    workers: 1,
    retries: 0,
    reporter: 'list',
    use: {
        baseURL: process.env.PLAYWRIGHT_BASE_URL ?? `http://127.0.0.1:${port}`,
        browserName: 'chromium',
        headless: true,
        trace: 'retain-on-failure',
    },
    webServer: {
        command: `DB_CONNECTION="\${DB_CONNECTION:-sqlite}" DB_DATABASE="\${DB_DATABASE:-database/database.sqlite}" php artisan serve --host=127.0.0.1 --port=${port}`,
        url: `http://127.0.0.1:${port}/api/health/live`,
        reuseExistingServer: !process.env.CI,
        timeout: 120_000,
    },
});
