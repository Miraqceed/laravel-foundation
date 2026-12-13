import { defineConfig, devices } from '@playwright/test';

export default defineConfig({
    testDir: 'tests/Browser',
    testMatch: '*.spec.mjs',
    reporter: 'list',
    projects: [
        { name: 'chromium', use: { ...devices['Desktop Chrome'] } },
        { name: 'firefox', use: { ...devices['Desktop Firefox'] } },
        { name: 'webkit', use: { ...devices['Desktop Safari'] } },
    ],
    webServer: [
        { command: 'node tests/Browser/csp-probe/server.mjs', url: 'http://127.0.0.1:8130/index.html', reuseExistingServer: false },
    ],
});
