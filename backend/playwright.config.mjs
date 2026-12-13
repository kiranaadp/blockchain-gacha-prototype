import { defineConfig } from '@playwright/test';

export default defineConfig({
    testDir: './tests/e2e',
    timeout: 45_000,
    fullyParallel: false,
    workers: 1,
    reporter: [['list']],
    use: {
        baseURL: 'http://127.0.0.1:8011',
        trace: 'off',
    },
    webServer: {
        command: 'node tests/e2e/start-test-server.mjs',
        url: 'http://127.0.0.1:8011/up',
        reuseExistingServer: false,
        timeout: 30_000,
    },
});
