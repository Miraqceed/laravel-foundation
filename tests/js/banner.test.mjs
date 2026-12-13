// <foundation-announcement-banner>（重要な帯）とプレビューの形の試験
// 要素を assert.equal で比べない（失敗したとき、happy-dom の要素を文字にする処理が終わらない）。要素は === で比べて assert.ok に渡す
import { test, beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import { settle, fakeFetch, json, item, summary, labels } from './setup.mjs';
import { createStore, setSharedStore, define, AnnouncementBanner, AnnouncementBell } from '../../resources/announcements/announcements.js';

const ENDPOINT = 'https://app.example/foundation/announcements';
let fetch;
let store;

function useItems(items) {
    fetch = fakeFetch((url, init) => (init.method === 'POST' ? new Response(null, { status: 204 }) : json(summary(items))));
    store = createStore({ endpoint: ENDPOINT, fetch });
    setSharedStore(store);
}

async function mount(tag = 'foundation-announcement-banner') {
    const node = document.createElement(tag);
    document.body.append(node);
    await settle();
    return node;
}

const $ = (el, selector) => el.shadowRoot.querySelector(selector);
const $$ = (el, selector) => [...el.shadowRoot.querySelectorAll(selector)];

beforeEach(() => {
    define();
    useItems([]);
});

afterEach(() => {
    document.body.innerHTML = '';
});

test('2つのタグを登録する', () => {
    assert.ok(customElements.get('foundation-announcement-banner') === AnnouncementBanner);
    assert.ok(customElements.get('foundation-announcement-bell') === AnnouncementBell);
});

test('重要で閉じていないものだけを、aria-label の section に並べる。role="alert" を使わない', async () => {
    useItems([
        item({ id: 'A', title: '保守の予告', important: true }),
        item({ id: 'B', title: 'ふつうの知らせ' }),
        item({ id: 'C', title: '閉じたもの', important: true, dismissed: true, read: true }),
        item({ id: 'D', title: 'もう1つ', important: true }),
    ]);
    const banner = await mount();
    const section = $(banner, 'section');
    assert.equal(section.getAttribute('aria-label'), '重要なお知らせ');
    assert.equal(section.getAttribute('part'), 'banner');
    const rows = $$(banner, '[part~="banner-item"]');
    assert.deepEqual(rows.map((r) => r.querySelector('.title').textContent), ['保守の予告', 'もう1つ']);
    assert.equal($$(banner, '[role="alert"]').length, 0);
    assert.equal(rows[0].querySelector('.tag').textContent, '重要');
});

test('帯がなければ何も描かない（section もない）', async () => {
    useItems([item({ id: 'B' })]);
    const banner = await mount();
    assert.ok($(banner, 'section') === null);
});

test('「詳しく」は aria-expanded・aria-controls を持つボタンで、押すと本文を開閉する。本文が空なら出さない', async () => {
    useItems([
        item({ id: 'A', important: true, body: [{ t: 'text', v: '22時から止まります' }] }),
        item({ id: 'B', important: true, body: [] }),
    ]);
    const banner = await mount();
    const [first, second] = $$(banner, '[part~="banner-item"]');
    const more = first.querySelector('button.more');
    assert.equal(more.textContent, '詳しく');
    assert.equal(more.getAttribute('aria-expanded'), 'false');
    const body = $(banner, `#${more.getAttribute('aria-controls')}`);
    assert.ok(body !== null, 'aria-controls が本文を指す');
    assert.equal(body.hidden, true);
    more.click();
    assert.equal($(banner, 'button.more').getAttribute('aria-expanded'), 'true');
    assert.equal($(banner, `#${more.getAttribute('aria-controls')}`).hidden, false);
    assert.match($(banner, `#${more.getAttribute('aria-controls')}`).textContent, /22時から止まります/);
    $(banner, 'button.more').click();
    assert.equal($(banner, 'button.more').getAttribute('aria-expanded'), 'false');
    assert.ok(second.querySelector('button.more') === null);
});

test('× の名前は「「題名」を閉じる」。押すと閉じる印を送り、行が消え、焦点が次の行の × へ移る', async () => {
    useItems([
        item({ id: 'A', title: '一つ目', important: true }),
        item({ id: 'B', title: '二つ目', important: true }),
    ]);
    const banner = await mount();
    const close = $(banner, '[part~="close"]');
    assert.equal(close.tagName, 'BUTTON');
    assert.equal(close.getAttribute('aria-label'), '「一つ目」を閉じる');
    close.click();
    await settle();
    assert.equal(fetch.posts().length, 1);
    assert.equal(fetch.posts()[0].url, `${ENDPOINT}/A/dismiss`);
    const rows = $$(banner, '[part~="banner-item"]');
    assert.equal(rows.length, 1);
    assert.ok(banner.shadowRoot.activeElement === rows[0].querySelector('[part~="close"]'), '焦点が次の行の ×');
});

test('最後の行を閉じると、焦点は帯の後の要素へ移る', async () => {
    useItems([item({ id: 'A', title: '一つ目', important: true })]);
    const before = document.createElement('a');
    before.href = '/before';
    document.body.append(before);
    const banner = await mount();
    const after = document.createElement('button');
    after.textContent = '後のボタン';
    document.body.append(after);
    $(banner, '[part~="close"]').click();
    await settle();
    assert.ok($(banner, 'section') === null);
    assert.ok(document.activeElement === after, '帯の後の要素へ焦点');
});

test('ベルで既読にしても帯は残る。閉じた行は状態を読み直しても出ない', async () => {
    useItems([item({ id: 'A', important: true })]);
    const banner = await mount();
    store.markRead(['A']);
    assert.equal($$(banner, '[part~="banner-item"]').length, 1);
    store.dismiss('A');
    assert.equal($$(banner, '[part~="banner-item"]').length, 0);
});

test('知らせの detail の banners は閉じていない重要なものの数', async () => {
    useItems([item({ id: 'A', important: true }), item({ id: 'B', important: true }), item({ id: 'C' })]);
    const seen = [];
    const listener = (e) => seen.push(e.detail);
    document.addEventListener('foundation-announcements:change', listener);
    const banner = await mount();
    $(banner, '[part~="close"]').click();
    document.removeEventListener('foundation-announcements:change', listener);
    assert.deepEqual(seen, [{ unread: 3, banners: 2 }, { unread: 2, banners: 1 }]);
    assert.deepEqual(AnnouncementBanner.current(), { unread: 2, banners: 1 });
});

test('帯の左の線は既定で引き、変数で消せる（CSS の中に変数がある）', async () => {
    const { readFile } = await import('node:fs/promises');
    const css = await readFile(new URL('../../resources/announcements/announcements.css', import.meta.url), 'utf8');
    assert.match(css, /--foundation-announcement-banner-line-width/);
    assert.match(css, /\.row\s*\{[^}]*border-inline-start:\s*var\(--_banner-line-width\)/);
});

function previewChild(data) {
    const script = document.createElement('script');
    script.type = 'application/json';
    script.textContent = JSON.stringify(data);
    return script;
}

test('preview の属性：GET しない。子の JSON を描き、× と「詳しく」は動くが POST しない', async () => {
    useItems([item({ id: 'SHARED', important: true })]);
    const banner = document.createElement('foundation-announcement-banner');
    banner.setAttribute('preview', '');
    banner.append(previewChild({ items: [item({ id: 'P', title: 'プレビューの題名', important: true, body: [{ t: 'text', v: '本文' }] })], labels }));
    document.body.append(banner);
    await settle();
    assert.equal(fetch.calls.length, 0);
    assert.equal($(banner, '.title').textContent, 'プレビューの題名');
    $(banner, 'button.more').click();
    assert.equal($(banner, 'button.more').getAttribute('aria-expanded'), 'true');
    $(banner, '[part~="close"]').click();
    await settle();
    assert.ok($(banner, 'section') === null);
    assert.equal(fetch.calls.length, 0);
});

test('ベルも preview の属性で GET せず、枠を開いたまま描き、既読を送らない', async () => {
    useItems([]);
    const bell = document.createElement('foundation-announcement-bell');
    bell.setAttribute('preview', '');
    bell.append(previewChild({ items: [item({ id: 'P', title: 'プレビューの1件' })], labels }));
    document.body.append(bell);
    await settle();
    assert.equal($(bell, '[part~="panel"]').hidden, false);
    assert.match($(bell, '[part~="item"]').textContent, /プレビューの1件/);
    assert.equal(fetch.calls.length, 0);
});

test('preview の JSON が読めなくても例外を投げず、何も描かない', async () => {
    const banner = document.createElement('foundation-announcement-banner');
    banner.setAttribute('preview', '');
    const script = document.createElement('script');
    script.type = 'application/json';
    script.textContent = '{壊れた';
    banner.append(script);
    document.body.append(banner);
    await settle();
    assert.ok($(banner, 'section') === null);
});

test('印のない帯と、印のあるベルを一緒に付けても、GET は1回', async () => {
    useItems([item({ id: 'I', important: true })]);
    await mount();
    const bell = document.createElement('foundation-announcement-bell');
    bell.setAttribute('viewer', 'A');
    document.body.append(bell);
    await settle();
    assert.equal(fetch.gets().length, 1);
    assert.equal(AnnouncementBanner.current().banners, 1);
});

test('前の人が閉じた帯は、印の違う帯が付くと、次の人の答えで出る', async () => {
    let dismissed = true;
    fetch = fakeFetch((url, init) => (init.method === 'POST' ? new Response(null, { status: 204 }) : json(summary([item({ id: 'I', important: true, read: dismissed, dismissed })]))));
    setSharedStore(createStore({ endpoint: ENDPOINT, fetch }));
    const first = document.createElement('foundation-announcement-banner');
    first.setAttribute('viewer', 'A');
    document.body.append(first);
    await settle();
    assert.equal($$(first, '[part~="banner-item"]').length, 0);
    first.remove();

    dismissed = false;
    const second = document.createElement('foundation-announcement-banner');
    second.setAttribute('viewer', 'B');
    document.body.append(second);
    await settle();
    assert.equal(fetch.gets().length, 2);
    assert.equal($$(second, '[part~="banner-item"]').length, 1);
});

test('preview の要素は印を見ない（分け合う状態を捨てない）', async () => {
    useItems([item({ id: 'I', important: true })]);
    const bell = document.createElement('foundation-announcement-bell');
    bell.setAttribute('viewer', 'A');
    document.body.append(bell);
    await settle();
    const preview = document.createElement('foundation-announcement-banner');
    preview.setAttribute('preview', '');
    preview.setAttribute('viewer', 'B');
    document.body.append(preview);
    await settle();
    preview.setAttribute('viewer', 'C');
    await settle();
    assert.equal(fetch.gets().length, 1);
    assert.equal(AnnouncementBanner.current().banners, 1);
});

test('preview のベルは印が変わっても、開いたままの枠を閉じない', async () => {
    useItems([]);
    const bell = document.createElement('foundation-announcement-bell');
    bell.setAttribute('preview', '');
    bell.setAttribute('viewer', 'A');
    document.body.append(bell);
    await settle();
    assert.equal($(bell, '[part~="panel"]').hidden, false);
    bell.setAttribute('viewer', 'B');
    await settle();
    assert.equal($(bell, '[part~="panel"]').hidden, false);
    assert.equal(fetch.calls.length, 0);
});
