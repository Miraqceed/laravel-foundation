import { defineConfig, devices } from '@playwright/test';

// 部品の試験のアプリ（tests/Browser/app/server.php）。FOUNDATION_BROWSER_URL を渡せば、別に起こしたアプリを使う（PHP のないところで実行するとき）
const appUrl = process.env.FOUNDATION_BROWSER_URL ?? 'http://127.0.0.1:8131';

export default defineConfig({
    testDir: 'tests/Browser',
    testMatch: '*.spec.mjs',
    reporter: 'list',
    // 試験のアプリは1つの DB を使い回すので、1つずつ実行する
    workers: 1,
    fullyParallel: false,
    projects: [
        { name: 'chromium', use: { ...devices['Desktop Chrome'] } },
        { name: 'firefox', use: { ...devices['Desktop Firefox'] } },
        { name: 'webkit', use: { ...devices['Desktop Safari'] } },
    ],
    webServer: [
        { command: 'node tests/Browser/csp-probe/server.mjs', url: 'http://127.0.0.1:8130/index.html', reuseExistingServer: false },
        ...(process.env.FOUNDATION_BROWSER_URL ? [] : [{
            command: 'php -S 127.0.0.1:8131 tests/Browser/app/server.php',
            url: `${appUrl}/__test/page.css`,
            env: { PHP_CLI_SERVER_WORKERS: '4' },
            reuseExistingServer: false,
        }]),
    ],
});
