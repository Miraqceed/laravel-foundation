// お知らせの画面の部品を、本物のブラウザと厳しい CSP（tests/Browser/app/server.php）で確かめる
import { test, expect } from '@playwright/test';

test.use({ baseURL: process.env.FOUNDATION_BROWSER_URL ?? 'http://127.0.0.1:8131' });

const API = '/foundation/announcements';
const isApiGet = (request) => request.method() === 'GET' && new URL(request.url()).pathname === API;

let problems;

test.beforeEach(async ({ page, request }) => {
    expect((await request.get('/__test/reset')).ok()).toBe(true);
    problems = [];
    // CSP の違反（止められた読み込み・インラインのスタイル）はコンソールにしか出ないので、知らせを記録する
    await page.addInitScript(() => {
        window.__violations = [];
        document.addEventListener('securitypolicyviolation', (e) => {
            window.__violations.push(`${e.violatedDirective} ${e.blockedURI}`);
        });
    });
    page.on('console', (message) => {
        if (message.type() === 'error') {
            problems.push(message.text());
        }
    });
    page.on('pageerror', (error) => problems.push(String(error)));
});

async function expectNoViolations(page) {
    // 違反の知らせは非同期に届くので、少し待つ
    await page.waitForTimeout(300);
    expect(await page.evaluate(() => window.__violations)).toEqual([]);
    expect(problems).toEqual([]);
}

function parts(page) {
    const bell = page.locator('foundation-announcement-bell');
    const banner = page.locator('foundation-announcement-banner');
    return {
        bell,
        banner,
        bellButton: bell.locator('[part~="bell-button"]'),
        badge: bell.locator('[part~="badge"]'),
        panel: bell.locator('[part~="panel"]'),
        rows: banner.locator('[part~="banner-item"]'),
    };
}

test('画面を開くと、ベルの数と重要な帯が出て、CSP の違反がない。色は CSS の変数の値', async ({ page }) => {
    await page.goto('/__test/page');
    const { badge, rows, bellButton } = parts(page);
    await expect(badge).toHaveText('3');
    await expect(bellButton).toHaveAttribute('aria-label', 'お知らせ（未読 3 件）');
    await expect(rows).toHaveCount(2);
    await expect(rows.first()).toContainText('保守のお知らせ（作り物）');
    // Shadow DOM の中の <link> の CSS が効き、アプリの CSS の変数が届いている
    expect(await badge.evaluate((el) => getComputedStyle(el).backgroundColor)).toBe('rgb(10, 120, 30)');
    expect(await bellButton.evaluate((el) => getComputedStyle(el).width)).toBe('40px');
    await expectNoViolations(page);
});

test('キーボードだけで、ベルを開いて閉じ、帯の「詳しく」を開閉し、× で閉じる', async ({ page, browserName }) => {
    await page.goto('/__test/page');
    const { bellButton, panel, rows, banner } = parts(page);
    await expect(rows).toHaveCount(2);
    // WebKit は既定で Tab がリンクを飛ばす（Alt+Tab で辿る）
    const tab = browserName === 'webkit' ? 'Alt+Tab' : 'Tab';

    await page.keyboard.press(tab); // ホームのリンク
    await page.keyboard.press(tab);
    await expect(bellButton).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(panel).toBeVisible();
    await expect(bellButton).toHaveAttribute('aria-expanded', 'true');
    await expect(panel.locator('h2')).toBeFocused();
    await expect(panel.locator('[part~="item"]')).toHaveCount(3);
    await page.keyboard.press('Escape');
    await expect(panel).toBeHidden();
    await expect(bellButton).toBeFocused();

    const more = banner.locator('button.more');
    await page.keyboard.press(tab);
    await expect(more).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(more).toHaveAttribute('aria-expanded', 'true');
    await expect(rows.first().locator('.body')).toBeVisible();
    await expect(rows.first().locator('.body a')).toHaveAttribute('target', '_blank');
    await page.keyboard.press('Enter');
    await expect(more).toHaveAttribute('aria-expanded', 'false');
    await expect(rows.first().locator('.body')).toBeHidden();

    await page.keyboard.press(tab);
    const firstClose = rows.first().locator('[part~="close"]');
    await expect(firstClose).toBeFocused();
    await expect(firstClose).toHaveAttribute('aria-label', '「保守のお知らせ（作り物）」を閉じる');
    await page.keyboard.press('Enter');
    await expect(rows).toHaveCount(1);
    await expect(rows.first().locator('[part~="close"]')).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(rows).toHaveCount(0);
    await expect(page.locator('#after')).toBeFocused();
    await expectNoViolations(page);
});

test('閉じた帯は読み直しても出ない。ベルを開いた後に読み直すと未読は0（<meta name="csrf-token"> なしで POST が通る）', async ({ page }) => {
    await page.goto('/__test/page');
    expect(await page.locator('meta[name="csrf-token"]').count()).toBe(0);
    const { rows, bellButton, badge } = parts(page);
    await expect(rows).toHaveCount(2);

    const dismissed = page.waitForResponse((r) => r.request().method() === 'POST' && r.url().endsWith('/dismiss'));
    await rows.first().locator('[part~="close"]').click();
    expect((await dismissed).status()).toBe(204);

    const read = page.waitForResponse((r) => r.request().method() === 'POST' && r.url().endsWith(`${API}/read`));
    await bellButton.click();
    expect((await read).status()).toBe(204);

    await page.reload();
    await expect(rows).toHaveCount(1);
    await expect(rows.first()).toContainText('2つ目の重要なお知らせ（作り物）');
    await expect(bellButton).toHaveAttribute('aria-label', 'お知らせ');
    await expect(badge).toHaveCount(0);
    await expectNoViolations(page);
});

test('部品の要素を消して作り直しても（画面の移動の代わり）、60秒の内は GET が増えない', async ({ page }) => {
    let gets = 0;
    page.on('request', (request) => {
        if (isApiGet(request)) {
            gets += 1;
        }
    });
    await page.goto('/__test/page');
    const { badge } = parts(page);
    await expect(badge).toHaveText('3');
    expect(gets).toBe(1);

    for (let i = 0; i < 3; i++) {
        await page.evaluate(() => {
            const header = document.querySelector('header.site');
            const main = document.querySelector('main');
            header.querySelector('foundation-announcement-bell').remove();
            main.querySelector('foundation-announcement-banner').remove();
            header.append(document.createElement('foundation-announcement-bell'));
            main.prepend(document.createElement('foundation-announcement-banner'));
        });
        await expect(badge).toHaveText('3');
        await expect(parts(page).rows).toHaveCount(2);
    }
    await page.waitForTimeout(300);
    expect(gets).toBe(1);
    await expectNoViolations(page);
});

test('スクリプトのタグが2つ（違う id）あっても、コンソールに誤りがなく、部品は1つずつ描かれる', async ({ page }) => {
    await page.goto('/__test/two-tags');
    expect(await page.locator('script[data-foundation-announcements]').count()).toBe(2);
    const { badge, rows } = parts(page);
    await expect(badge).toHaveText('3');
    await expect(rows).toHaveCount(2);
    await expectNoViolations(page);
});
