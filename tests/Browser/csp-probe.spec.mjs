import { test, expect } from '@playwright/test';

test.use({ baseURL: 'http://127.0.0.1:8130' });

test('Shadow DOM の中の <link> の CSS は、厳しい CSP で止まらない', async ({ page }) => {
    await page.goto('/index.html');
    await page.waitForFunction(() => window.__probe?.loaded === true || window.__probe?.error === true);
    // 違反の知らせは非同期に届くので、少し待つ
    await page.waitForTimeout(300);

    const probe = await page.evaluate(() => window.__probe);
    expect(probe.error ?? false).toBe(false);

    const color = await page.evaluate(() => {
        const mark = document.querySelector('csp-probe').shadowRoot.querySelector('.mark');
        return getComputedStyle(mark).color;
    });
    expect(color).toBe('rgb(1, 2, 3)');

    // 比べ：nonce のない <style> は止まる（試験の CSP が効いている）
    const inlineColor = await page.evaluate(() => {
        const mark = document.querySelector('csp-probe-inline').shadowRoot.querySelector('.inline');
        return getComputedStyle(mark).color;
    });
    expect(inlineColor).not.toBe('rgb(9, 8, 7)');
    const styleViolations = probe.violations.filter((v) => v.directive.startsWith('style-src'));
    expect(styleViolations.length).toBe(1);
    expect(probe.violations.length).toBe(1);
});
