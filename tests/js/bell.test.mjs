// <foundation-announcement-bell>（ベルと一覧）の試験
// 要素を assert.equal で比べない（失敗したとき、happy-dom の要素を文字にする処理が終わらない）。要素は === で比べて assert.ok に渡す
import { test, beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import { window, settle, cssFails, fakeFetch, json, item, summary, labels } from './setup.mjs';
import { createStore, setSharedStore, define, reset, AnnouncementBell, renderBody } from '../../resources/announcements/announcements.js';

const ENDPOINT = 'https://app.example/foundation/announcements';
let fetch;

function useItems(items) {
    fetch = fakeFetch((url, init) => (init.method === 'POST' ? new Response(null, { status: 204 }) : json(summary(items))));
    setSharedStore(createStore({ endpoint: ENDPOINT, fetch }));
}

async function mountBell() {
    const bell = document.createElement('foundation-announcement-bell');
    document.body.append(bell);
    await settle();
    return bell;
}

const $ = (el, selector) => el.shadowRoot.querySelector(selector);
const $$ = (el, selector) => [...el.shadowRoot.querySelectorAll(selector)];

beforeEach(() => {
    define();
    useItems([]);
});

afterEach(() => {
    document.body.innerHTML = '';
    cssFails(false);
});

test('define() を2回呼んでも例外にならず、要素を付け外ししても GET は1回', async () => {
    define();
    assert.ok(customElements.get('foundation-announcement-bell') === AnnouncementBell);
    useItems([item()]);
    const a = await mountBell();
    a.remove();
    await mountBell();
    await mountBell();
    assert.equal(fetch.gets().length, 1);
});

test('ボタン：type=button・aria-expanded・aria-controls、名前に未読の数、数の札は読み上げない', async () => {
    useItems([item({ id: 'A' }), item({ id: 'B' }), item({ id: 'C' }), item({ id: 'D', read: true })]);
    const bell = await mountBell();
    const button = $(bell, 'button');
    assert.equal(button.getAttribute('type'), 'button');
    assert.equal(button.getAttribute('aria-expanded'), 'false');
    const panel = $(bell, `#${button.getAttribute('aria-controls')}`);
    assert.ok(panel, 'aria-controls が枠を指す');
    assert.equal(button.getAttribute('aria-label'), 'お知らせ（未読 3 件）');
    const badge = $(bell, '[part~="badge"]');
    assert.equal(badge.textContent, '3');
    assert.equal(badge.getAttribute('aria-hidden'), 'true');
});

test('未読が0なら、名前は「お知らせ」で数の札を出さない', async () => {
    useItems([item({ read: true })]);
    const bell = await mountBell();
    assert.equal($(bell, 'button').getAttribute('aria-label'), 'お知らせ');
    assert.ok($(bell, '[part~="badge"]') === null);
});

test('読み込みに失敗しても、ベルは数なしで出て、例外を投げない', async () => {
    fetch = fakeFetch(() => json({ message: 'Unauthenticated.' }, 401));
    setSharedStore(createStore({ endpoint: ENDPOINT, fetch }));
    const bell = await mountBell();
    assert.equal($(bell, 'button').getAttribute('aria-label'), 'お知らせ');
    assert.ok($(bell, '[part~="badge"]') === null);
});

test('押すと枠が開き、焦点が枠の見出しへ移る。1件ごとに日付・題名・未読の点・本文、重要には札', async () => {
    useItems([
        item({ id: 'A', title: '保守の予告', important: true, date: '2026年12月13日', body: [{ t: 'text', v: '22時から止まります' }] }),
        item({ id: 'B', title: '新しい機能', read: true }),
    ]);
    const bell = await mountBell();
    $(bell, 'button').click();
    await settle();
    const button = $(bell, 'button');
    const panel = $(bell, '[part~="panel"]');
    assert.equal(button.getAttribute('aria-expanded'), 'true');
    assert.equal(panel.hidden, false);
    assert.equal(panel.getAttribute('role'), 'region');
    const heading = $(bell, `#${panel.getAttribute('aria-labelledby')}`);
    assert.equal(heading.textContent, 'お知らせ');
    assert.ok(bell.shadowRoot.activeElement === heading, '焦点');

    const items = $$(bell, '[part~="item"]');
    assert.equal(items.length, 2);
    assert.match(items[0].textContent, /2026年12月13日/);
    assert.match(items[0].textContent, /保守の予告/);
    assert.match(items[0].textContent, /22時から止まります/);
    assert.ok(items[0].querySelector('.dot'), '開いた時の未読の点');
    assert.equal(items[0].querySelector('.tag')?.textContent, '重要');
    assert.ok(items[1].querySelector('.dot') === null);
    assert.ok(items[1].querySelector('.tag') === null);
    assert.doesNotMatch(panel.textContent, /すべて/);
});

test('0件なら「お知らせはありません」', async () => {
    useItems([]);
    const bell = await mountBell();
    $(bell, 'button').click();
    await settle();
    assert.equal($$(bell, '[part~="item"]').length, 0);
    assert.match($(bell, '[part~="panel"]').textContent, /お知らせはありません/);
});

test('開いたとき、見えている全件の id で既読を1回送る。未読がなければ送らない', async () => {
    useItems([item({ id: 'A' }), item({ id: 'B', read: true }), item({ id: 'C' })]);
    const bell = await mountBell();
    $(bell, 'button').click();
    await settle();
    assert.equal(fetch.posts().length, 1);
    assert.deepEqual(JSON.parse(fetch.posts()[0].body), { ids: ['A', 'C'] });
    assert.equal($(bell, 'button').getAttribute('aria-label'), 'お知らせ');
    assert.ok($(bell, '[part~="badge"]') === null);
    // 開いている間は、開いた時に未読だったものに点を残す
    assert.equal($$(bell, '.dot').length, 2);

    $(bell, 'button').click();
    $(bell, 'button').click();
    await settle();
    assert.equal(fetch.posts().length, 1);
    assert.equal($$(bell, '.dot').length, 0);
});

/** 答えを試験が返すまで待たせる fetch。release(answer) で最も古い GET に答える */
function heldFetch() {
    const waiting = [];
    const fn = fakeFetch((url, init) => (init.method === 'POST'
        ? new Response(null, { status: 204 })
        : new Promise((resolve) => waiting.push(resolve))));
    fn.release = (answer) => waiting.shift()(answer);
    return fn;
}

test('答えが届く前に開くと「読み込んでいます」。届いたら一覧を出し、見えた未読を既読にして札を消す', async () => {
    fetch = heldFetch();
    setSharedStore(createStore({ endpoint: ENDPOINT, fetch }));
    const bell = await mountBell();
    $(bell, 'button').click();
    await settle();
    assert.match($(bell, '[part~="panel"]').textContent, /読み込んでいます/);
    assert.equal(fetch.posts().length, 0);

    fetch.release(json(summary([item({ id: 'A' }), item({ id: 'B', read: true })])));
    await settle();
    assert.equal($$(bell, '[part~="item"]').length, 2);
    assert.equal(fetch.posts().length, 1);
    assert.deepEqual(JSON.parse(fetch.posts()[0].body), { ids: ['A'] });
    assert.equal($(bell, 'button').getAttribute('aria-label'), 'お知らせ');
    assert.ok($(bell, '[part~="badge"]') === null);
    // 開いている間は、見えた時に未読だったものに点を残す
    assert.equal($$(bell, '.dot').length, 1);
});

test('読み込みに失敗した後に開くと「お知らせを読み込めませんでした」。空の枠にしない', async () => {
    fetch = fakeFetch(() => json({ message: 'Unauthenticated.' }, 401));
    setSharedStore(createStore({ endpoint: ENDPOINT, fetch }));
    const bell = await mountBell();
    $(bell, 'button').click();
    await settle();
    assert.match($(bell, '[part~="panel"]').textContent, /お知らせを読み込めませんでした/);
    assert.equal(fetch.posts().length, 0);
});

test('答えが届く前でも、英語の画面（<html lang="en">）では既定の文言が英語', async () => {
    document.documentElement.setAttribute('lang', 'en');
    try {
        fetch = heldFetch();
        setSharedStore(createStore({ endpoint: ENDPOINT, fetch }));
        const bell = await mountBell();
        assert.equal($(bell, 'button').getAttribute('aria-label'), 'Announcements');
        $(bell, 'button').click();
        await settle();
        assert.match($(bell, '[part~="panel"]').textContent, /Loading/);
    } finally {
        document.documentElement.removeAttribute('lang');
    }
});

test('一覧を開いている間に読み直しで新しく出た未読も既読にする', async () => {
    let answer = summary([item({ id: 'A' })]);
    fetch = fakeFetch((url, init) => (init.method === 'POST' ? new Response(null, { status: 204 }) : json(answer)));
    const store = createStore({ endpoint: ENDPOINT, fetch });
    setSharedStore(store);
    const bell = await mountBell();
    $(bell, 'button').click();
    await settle();
    assert.equal(fetch.posts().length, 1);

    answer = summary([item({ id: 'N', title: '新しいお知らせ' }), item({ id: 'A', read: true })]);
    await store.load({ force: true });
    await settle();
    assert.equal($$(bell, '[part~="item"]').length, 2);
    assert.equal(fetch.posts().length, 2);
    assert.deepEqual(JSON.parse(fetch.posts()[1].body), { ids: ['N'] });
    assert.ok($(bell, '[part~="badge"]') === null);
    assert.equal($$(bell, '.dot').length, 2);
});

test('利用者が入れ替わるとき：reset() で前の人の状態を捨て、次に付いた部品は GET し直す', async () => {
    useItems([item({ id: 'A' })]);
    const first = await mountBell();
    assert.equal($(first, 'button').getAttribute('aria-label'), 'お知らせ（未読 1 件）');
    reset();
    await settle();
    assert.equal($(first, 'button').getAttribute('aria-label'), 'お知らせ');
    assert.deepEqual(AnnouncementBell.current(), { unread: 0, banners: 0 });
    first.remove();
    await mountBell();
    assert.equal(fetch.gets().length, 2, '60秒の内でも読み直す');
});

test('document の foundation-announcements:reset の出来事でも状態を捨てる', async () => {
    useItems([item({ id: 'A' })]);
    const bell = await mountBell();
    document.dispatchEvent(new window.CustomEvent('foundation-announcements:reset'));
    await settle();
    assert.equal($(bell, 'button').getAttribute('aria-label'), 'お知らせ');
    // 開けば読み直す
    $(bell, 'button').click();
    await settle();
    assert.equal(fetch.gets().length, 2);
    assert.equal($$(bell, '[part~="item"]').length, 1);
});

test('ベルを開いたまま reset() すると、読み込みを始め、届いたら一覧を出す（「読み込んでいます」のまま残らない）', async () => {
    useItems([item({ id: 'A', read: true })]);
    const bell = await mountBell();
    $(bell, 'button').click();
    await settle();
    assert.equal(fetch.gets().length, 1);
    reset();
    await settle();
    assert.equal(fetch.gets().length, 2);
    assert.equal($$(bell, '[part~="item"]').length, 1);
    assert.doesNotMatch($(bell, '[part~="panel"]').textContent, /読み込んでいます/);
});

test('Esc で閉じ、焦点がボタンに戻る', async () => {
    const bell = await mountBell();
    $(bell, 'button').click();
    await settle();
    $(bell, '[part~="panel"] h2').dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, composed: true }));
    assert.equal($(bell, '[part~="panel"]').hidden, true);
    assert.equal($(bell, 'button').getAttribute('aria-expanded'), 'false');
    assert.ok(bell.shadowRoot.activeElement === $(bell, 'button'), '焦点');
});

test('枠の外のクリックで閉じ、焦点がボタンに戻る。枠の中のクリックでは閉じない', async () => {
    const bell = await mountBell();
    const outside = document.createElement('p');
    document.body.append(outside);
    $(bell, 'button').click();
    await settle();
    $(bell, '[part~="panel"] h2').click();
    assert.equal($(bell, '[part~="panel"]').hidden, false);
    outside.click();
    assert.equal($(bell, '[part~="panel"]').hidden, true);
    assert.ok(bell.shadowRoot.activeElement === $(bell, 'button'), '焦点');
});

test('本文の <script> は文字として出て、要素にならない', async () => {
    useItems([item({ body: [{ t: 'text', v: '<script>x</script><b onclick="x()">太字</b>' }] })]);
    const bell = await mountBell();
    $(bell, 'button').click();
    await settle();
    const body = $(bell, '[part~="item"] .body');
    assert.ok(body.querySelector('script') === null);
    assert.ok(body.querySelector('b') === null);
    assert.equal(body.textContent, '<script>x</script><b onclick="x()">太字</b>');
});

test('renderBody：外のリンクは別のタブ（rel と読み上げの添え書き）、同じサイトの道は同じタブ、改行は br', () => {
    const fragment = renderBody([
        { t: 'text', v: '詳しくは' },
        { t: 'link', v: '外', href: 'https://example.com/x', external: true },
        { t: 'br' },
        { t: 'link', v: '中', href: '/help', external: false },
    ], labels);
    const box = document.createElement('div');
    box.append(fragment);
    const [outside, inside] = box.querySelectorAll('a');
    assert.equal(outside.getAttribute('href'), 'https://example.com/x');
    assert.equal(outside.getAttribute('target'), '_blank');
    assert.equal(outside.getAttribute('rel'), 'noopener noreferrer');
    assert.equal(outside.textContent, '外（別のタブで開きます）');
    assert.equal(outside.querySelector('.visually-hidden')?.textContent, '（別のタブで開きます）');
    assert.equal(inside.getAttribute('href'), '/help');
    assert.equal(inside.hasAttribute('target'), false);
    assert.equal(box.querySelectorAll('br').length, 1);
});

test('renderBody：許さない href（javascript: など）はリンクにせず文字で出す。知らない部分は文字だけ使う', () => {
    const fragment = renderBody([
        { t: 'link', v: 'a', href: 'javascript:alert(1)', external: true },
        { t: 'link', v: 'b', href: '//evil.example', external: true },
        { t: 'link', v: 'c', href: 'http://example.com', external: true },
        { t: 'link', v: 'e', href: 'https://example.com\\@evil.example', external: true },
        { t: 'link', v: 'f', href: 'https://exa mple.com', external: true },
        { t: 'video', v: 'd' },
        { t: 'video' },
    ], labels);
    const box = document.createElement('div');
    box.append(fragment);
    assert.equal(box.querySelectorAll('a').length, 0);
    assert.equal(box.textContent, 'abcefd');
});

test('Shadow DOM の中の CSS は <link rel="stylesheet">。<style> 要素と style 属性がない', async () => {
    useItems([item({ important: true })]);
    const bell = await mountBell();
    $(bell, 'button').click();
    await settle();
    const link = $(bell, 'link[rel="stylesheet"]');
    assert.match(link.getAttribute('href'), /\/announcements\.css$/);
    assert.ok($(bell, 'style') === null);
    assert.equal($$(bell, '[style]').length, 0);
    assert.equal(bell.hasAttribute('style'), false);
});

test('CSS を読み込めるまで中身を描かない', async () => {
    cssFails();
    useItems([item()]);
    const bell = await mountBell();
    assert.ok($(bell, 'button') === null);
});

test('::part() の名前が付いている', async () => {
    useItems([item()]);
    const bell = await mountBell();
    $(bell, 'button').click();
    await settle();
    for (const name of ['bell-button', 'badge', 'panel', 'item']) {
        // 開くと未読の札は消えるので、札は開く前の名前で確認する
        if (name === 'badge') {
            continue;
        }
        assert.ok($(bell, `[part~="${name}"]`), name);
    }
    useItems([item({ id: 'Z' })]);
    const other = await mountBell();
    assert.ok($(other, '[part~="badge"]'));
});

test('静的な current() は今の未読と帯の数を返す', async () => {
    useItems([item({ id: 'A', important: true }), item({ id: 'B' })]);
    await mountBell();
    assert.deepEqual(AnnouncementBell.current(), { unread: 2, banners: 1 });
});

/** 利用者ごとに違う答え：A はすべて既読、B は未読2件。ほかの人（空の印）には 401 */
let signedIn = 'A';
function useUsers() {
    signedIn = 'A';
    fetch = fakeFetch((url, init) => {
        if (init.method === 'POST') {
            return new Response(null, { status: 204 });
        }
        if (signedIn === 'A') {
            return json(summary([item({ id: 'X', read: true }), item({ id: 'Y', read: true })]));
        }
        if (signedIn === 'B') {
            return json(summary([item({ id: 'X' }), item({ id: 'Y' })]));
        }
        return json({ message: 'Unauthenticated.' }, 401);
    });
    setSharedStore(createStore({ endpoint: ENDPOINT, fetch }));
}

async function mountBellAs(viewer) {
    const bell = document.createElement('foundation-announcement-bell');
    if (viewer !== undefined) {
        bell.setAttribute('viewer', viewer);
    }
    document.body.append(bell);
    await settle();
    return bell;
}

test('viewer の印が違うベルが付くと、前の人の状態を捨て、60秒の内でも GET し直して次の人の数を出す', async () => {
    useUsers();
    const first = await mountBellAs('A');
    assert.equal($(first, 'button').getAttribute('aria-label'), 'お知らせ');
    first.remove();

    signedIn = 'B';
    const second = await mountBellAs('B');
    assert.equal(fetch.gets().length, 2);
    assert.equal($(second, 'button').getAttribute('aria-label'), 'お知らせ（未読 2 件）');
});

test('同じ印のベルを付け直しても、60秒の内は GET しない', async () => {
    useUsers();
    (await mountBellAs('A')).remove();
    await mountBellAs('A');
    assert.equal(fetch.gets().length, 1);
});

test('付いているベルの印が変わると（持続するレイアウト）、状態を捨てて GET し、開いていた一覧を閉じる', async () => {
    useUsers();
    const bell = await mountBellAs('A');
    $(bell, 'button').click();
    await settle();
    assert.equal($(bell, 'button').getAttribute('aria-expanded'), 'true');

    signedIn = 'B';
    bell.setAttribute('viewer', 'B');
    await settle();
    assert.equal(fetch.gets().length, 2);
    assert.equal($(bell, 'button').getAttribute('aria-expanded'), 'false');
    assert.equal($(bell, '[part~="panel"]').hidden, true);
    assert.equal($(bell, 'button').getAttribute('aria-label'), 'お知らせ（未読 2 件）');
    assert.equal(fetch.posts().length, 0, '前の人の一覧で、次の人の既読を送らない');
});

test('ベルが2つあり両方の印が同時に変わっても、どちらの一覧も閉じ、次の人の既読を送らない', async () => {
    useUsers();
    const first = await mountBellAs('A');
    const second = await mountBellAs('A');
    // 枠の外のクリックで互いに閉じるので、押さずに開く
    first._show();
    second._show();
    await settle();
    assert.equal($(first, 'button').getAttribute('aria-expanded'), 'true');
    assert.equal($(second, 'button').getAttribute('aria-expanded'), 'true');

    signedIn = 'B';
    first.setAttribute('viewer', 'B');
    second.setAttribute('viewer', 'B');
    await settle();
    assert.equal(fetch.gets().length, 2);
    assert.equal($(first, 'button').getAttribute('aria-expanded'), 'false');
    assert.equal($(second, 'button').getAttribute('aria-expanded'), 'false');
    assert.equal(fetch.posts().length, 0, '前の人の一覧で、次の人の既読を送らない');
});

test('印のない要素は比べない（今までの作り）。属性を外しても捨てない', async () => {
    useUsers();
    const marked = await mountBellAs('A');
    signedIn = 'B';
    await mountBellAs();
    marked.removeAttribute('viewer');
    await settle();
    assert.equal(fetch.gets().length, 1);
});

test('前の人の後に空の印（ログインしていない）の要素が付くと、前の人の状態を捨てる', async () => {
    useUsers();
    signedIn = 'B';
    await mountBellAs('B');
    assert.deepEqual(AnnouncementBell.current(), { unread: 2, banners: 0 });

    signedIn = '';
    const guest = await mountBellAs('');
    assert.equal(fetch.gets().length, 2);
    assert.deepEqual(AnnouncementBell.current(), { unread: 0, banners: 0 });
    assert.equal($(guest, 'button').getAttribute('aria-label'), 'お知らせ');
});

test('付ける前に置いた印では比べず、付けたときに1回だけ比べる', async () => {
    useUsers();
    signedIn = 'B';
    await mountBellAs('B');
    const bell = document.createElement('foundation-announcement-bell');
    bell.setAttribute('viewer', 'A');
    await settle();
    assert.equal(fetch.gets().length, 1, '付ける前は比べない');
    assert.deepEqual(AnnouncementBell.current(), { unread: 2, banners: 0 });

    signedIn = 'A';
    document.body.append(bell);
    await settle();
    assert.equal(fetch.gets().length, 2);
    assert.deepEqual(AnnouncementBell.current(), { unread: 0, banners: 0 });
});

test('要素は viewer のプロパティを持たない（Vue の :viewer が属性で渡る）', async () => {
    const bell = await mountBellAs('A');
    assert.equal('viewer' in bell, false);
    assert.equal('viewer' in document.createElement('foundation-announcement-banner'), false);
});
