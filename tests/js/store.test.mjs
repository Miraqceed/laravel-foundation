// 部品の状態（読み込み・使い回し・既読と閉じる・知らせ）の試験
import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { window, settle, fakeFetch, json, item, summary } from './setup.mjs';
import { createStore } from '../../resources/announcements/announcements.js';

const ENDPOINT = 'https://app.example/foundation/announcements';

function clock(start = 1_000_000) {
    let t = start;
    const now = () => t;
    now.advance = (ms) => { t += ms; };
    return now;
}

function setVisibility(state) {
    Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => state });
    document.dispatchEvent(new window.Event('visibilitychange'));
}

beforeEach(() => {
    document.cookie = 'XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/';
    document.head.innerHTML = '';
    setVisibility('visible');
});

test('同時の load() は GET を1回にまとめる', async () => {
    const fetch = fakeFetch(() => json(summary([item()])));
    const store = createStore({ endpoint: ENDPOINT, fetch, now: clock() });
    // 2つ目の呼び出しも、1つ目の答えが届いてから終わる（後から付いた部品がすぐ描ける）
    const [, second] = await Promise.all([store.load(), store.load().then(() => store.state())]);
    assert.equal(fetch.gets().length, 1);
    assert.equal(fetch.gets()[0].url, ENDPOINT);
    assert.equal(second?.unread, 1);
});

test('読み込みの途中で読み直しを求めても、GET は重ねない', async () => {
    const fetch = fakeFetch(() => json(summary([item()])));
    const store = createStore({ endpoint: ENDPOINT, fetch, now: clock() });
    await Promise.all([store.load(), store.load({ force: true })]);
    assert.equal(fetch.gets().length, 1);
});

test('60秒の内の load() は GET しない。61秒後はする', async () => {
    const fetch = fakeFetch(() => json(summary([item()])));
    const now = clock();
    const store = createStore({ endpoint: ENDPOINT, fetch, now });
    await store.load();
    now.advance(59_000);
    await store.load();
    assert.equal(fetch.gets().length, 1);
    now.advance(2_000);
    await store.load();
    assert.equal(fetch.gets().length, 2);
});

test('タブに戻ったとき、5分を過ぎていれば読み直し、4分なら読み直さない', async () => {
    const fetch = fakeFetch(() => json(summary([item()])));
    const now = clock();
    const store = createStore({ endpoint: ENDPOINT, fetch, now });
    await store.load();

    setVisibility('hidden');
    now.advance(4 * 60_000);
    setVisibility('visible');
    await settle();
    assert.equal(fetch.gets().length, 1);

    setVisibility('hidden');
    now.advance(61_000);
    setVisibility('visible');
    await settle();
    assert.equal(fetch.gets().length, 2);
    store.destroy();
});

test('読み込む前のタブの切り替えでは読まない（部品がまだない）', async () => {
    const fetch = fakeFetch(() => json(summary([])));
    const now = clock();
    const store = createStore({ endpoint: ENDPOINT, fetch, now });
    now.advance(10 * 60_000);
    setVisibility('visible');
    await settle();
    assert.equal(fetch.gets().length, 0);
    store.destroy();
});

test('GET の要求は JSON を求め、同じオリジンのクッキーを送る', async () => {
    const fetch = fakeFetch(() => json(summary([])));
    const store = createStore({ endpoint: ENDPOINT, fetch, now: clock() });
    await store.load();
    const call = fetch.gets()[0];
    assert.equal(call.headers.Accept, 'application/json');
    assert.equal(call.credentials, 'same-origin');
});

test('markRead は状態をその場で変え、未読の id だけを POST で1回送る', async () => {
    const fetch = fakeFetch((url, init) => (init.method === 'POST' ? new Response(null, { status: 204 }) : json(summary([
        item({ id: 'A' }), item({ id: 'B', read: true }), item({ id: 'C' }),
    ]))));
    const store = createStore({ endpoint: ENDPOINT, fetch, now: clock() });
    const seen = [];
    document.addEventListener('foundation-announcements:change', (e) => seen.push(e.detail));
    await store.load();
    store.markRead(['A', 'B', 'C', 'X']);
    assert.equal(store.state().unread, 0);
    assert.ok(store.state().items.every((i) => i.read));
    await settle();
    assert.equal(fetch.posts().length, 1);
    assert.equal(fetch.posts()[0].url, `${ENDPOINT}/read`);
    assert.deepEqual(JSON.parse(fetch.posts()[0].body), { ids: ['A', 'C'] });
    assert.equal(fetch.posts()[0].headers['Content-Type'], 'application/json');
    assert.deepEqual(seen.at(-1), { unread: 0, banners: 0 });

    // もう未読がなければ送らない
    store.markRead(['A']);
    await settle();
    assert.equal(fetch.posts().length, 1);
});

test('dismiss は既読にもし、帯の数を減らし、POST を1回送る', async () => {
    const fetch = fakeFetch((url, init) => (init.method === 'POST' ? new Response(null, { status: 204 }) : json(summary([
        item({ id: '01JIMPORTANT00000000000001', important: true }), item({ id: 'N' }),
    ]))));
    const store = createStore({ endpoint: `${ENDPOINT}/`, fetch, now: clock() });
    const seen = [];
    const unsubscribe = store.subscribe(() => seen.push(store.counts()));
    await store.load();
    assert.deepEqual(store.counts(), { unread: 2, banners: 1 });
    store.dismiss('01JIMPORTANT00000000000001');
    assert.deepEqual(store.counts(), { unread: 1, banners: 0 });
    await settle();
    assert.equal(fetch.posts().length, 1);
    assert.equal(fetch.posts()[0].url, `${ENDPOINT}/01JIMPORTANT00000000000001/dismiss`);
    assert.deepEqual(seen, [{ unread: 2, banners: 1 }, { unread: 1, banners: 0 }]);
    unsubscribe();
    store.dismiss('N');
    assert.equal(seen.length, 2);
});

test('POST が失敗しても状態を戻さず、例外を投げない', async () => {
    const fetch = fakeFetch((url, init) => (init.method === 'POST' ? new Error('通信の失敗') : json(summary([item({ id: 'A', important: true })]))));
    const store = createStore({ endpoint: ENDPOINT, fetch, now: clock() });
    await store.load();
    store.dismiss('A');
    await settle();
    assert.deepEqual(store.counts(), { unread: 0, banners: 0 });
});

for (const [name, answer] of [
    ['401', () => json({ message: 'Unauthenticated.' }, 401)],
    ['419', () => json({ message: 'CSRF token mismatch.' }, 419)],
    ['500', () => new Response('<html>error</html>', { status: 500 })],
    ['JSON でない答え', () => new Response('<html>login</html>', { status: 200, headers: { 'Content-Type': 'text/html' } })],
    ['形の違う JSON', () => json({ items: 'x' })],
    ['通信の失敗', () => new Error('offline')],
]) {
    test(`${name} のとき、state() は null のままで例外を投げない`, async () => {
        const fetch = fakeFetch(answer);
        const store = createStore({ endpoint: ENDPOINT, fetch, now: clock() });
        await store.load();
        assert.equal(store.state(), null);
        assert.deepEqual(store.counts(), { unread: 0, banners: 0 });
    });
}

test('失敗した後も60秒は読み直さない（移動のたびに失敗の要求を重ねない）', async () => {
    const fetch = fakeFetch(() => json({}, 500));
    const now = clock();
    const store = createStore({ endpoint: ENDPOINT, fetch, now });
    await store.load();
    await store.load();
    assert.equal(fetch.gets().length, 1);
    now.advance(61_000);
    await store.load();
    assert.equal(fetch.gets().length, 2);
});

test('答えに知らない鍵があっても動く', async () => {
    const fetch = fakeFetch(() => json(summary([item({ extra: { a: 1 } }), item({ id: 'B', important: true, body: [{ t: 'video', v: 'x' }] })], { v: 2, future: true })));
    const store = createStore({ endpoint: ENDPOINT, fetch, now: clock() });
    await store.load();
    assert.deepEqual(store.counts(), { unread: 2, banners: 1 });
});

test('形の壊れたお知らせだけを除く', async () => {
    const fetch = fakeFetch(() => json({ v: 1, unread: 3, items: [item({ id: 'ok' }), { id: 1, title: 'x' }, null, item({ id: 'ok2', title: null })] }));
    const store = createStore({ endpoint: ENDPOINT, fetch, now: clock() });
    await store.load();
    assert.deepEqual(store.state().items.map((i) => i.id), ['ok']);
});

test('CSRF：XSRF-TOKEN のクッキーがあれば X-XSRF-TOKEN（復号した値）を付ける', async () => {
    document.cookie = 'other=1; path=/';
    document.cookie = `XSRF-TOKEN=${encodeURIComponent('eyJ+abc=/x')}; path=/`;
    const meta = document.createElement('meta');
    meta.name = 'csrf-token';
    meta.content = 'meta-token';
    document.head.append(meta);
    const fetch = fakeFetch((url, init) => (init.method === 'POST' ? new Response(null, { status: 204 }) : json(summary([item({ id: 'A' })]))));
    const store = createStore({ endpoint: ENDPOINT, fetch, now: clock() });
    await store.load();
    store.markRead(['A']);
    await settle();
    const post = fetch.posts()[0];
    assert.equal(post.headers['X-XSRF-TOKEN'], 'eyJ+abc=/x');
    assert.equal(post.headers['X-CSRF-TOKEN'], undefined);
    assert.equal(post.headers.Accept, 'application/json');
    assert.equal(post.credentials, 'same-origin');
});

test('CSRF：クッキーがなければ <meta name="csrf-token"> を X-CSRF-TOKEN に付ける', async () => {
    const meta = document.createElement('meta');
    meta.name = 'csrf-token';
    meta.content = 'meta-token';
    document.head.append(meta);
    const fetch = fakeFetch((url, init) => (init.method === 'POST' ? new Response(null, { status: 204 }) : json(summary([item({ id: 'A' })]))));
    const store = createStore({ endpoint: ENDPOINT, fetch, now: clock() });
    await store.load();
    store.markRead(['A']);
    await settle();
    assert.equal(fetch.posts()[0].headers['X-CSRF-TOKEN'], 'meta-token');
    assert.equal(fetch.posts()[0].headers['X-XSRF-TOKEN'], undefined);
});

test('初めのデータを渡した状態（プレビュー）は GET も POST もしない', async () => {
    const fetch = fakeFetch(() => json(summary([])));
    const store = createStore({ initial: summary([item({ id: 'P', important: true })]), fetch });
    await store.load();
    store.markRead(['P']);
    store.dismiss('P');
    await settle();
    assert.equal(fetch.calls.length, 0);
    assert.deepEqual(store.counts(), { unread: 0, banners: 0 });
});

test('reset() は状態を捨てて知らせ、読み込み中だった答えは使わず、次の load() は60秒の内でも GET する', async () => {
    const waiting = [];
    const fetch = fakeFetch(() => new Promise((resolve) => waiting.push(resolve)));
    const now = clock();
    const store = createStore({ endpoint: ENDPOINT, fetch, now });
    let changes = 0;
    store.subscribe(() => { changes += 1; });

    const first = store.load();
    store.reset();
    assert.equal(changes, 1);
    assert.equal(store.state(), null);
    waiting.shift()(json(summary([item({ id: 'OLD' })])));
    await first;
    await settle();
    assert.equal(store.state(), null, '前の人の答えを使わない');

    const second = store.load();
    assert.equal(fetch.gets().length, 2);
    waiting.shift()(json(summary([item({ id: 'NEW' })])));
    await second;
    assert.deepEqual(store.state().items.map((i) => i.id), ['NEW']);
});

test('status()：読み込む前・読み込み中・読めた・失敗', async () => {
    const waiting = [];
    const fetch = fakeFetch(() => new Promise((resolve) => waiting.push(resolve)));
    const now = clock();
    const store = createStore({ endpoint: ENDPOINT, fetch, now });
    assert.equal(store.status(), 'idle');
    const p = store.load();
    assert.equal(store.status(), 'loading');
    waiting.shift()(json({ message: 'Server Error' }, 500));
    await p;
    assert.equal(store.status(), 'failed');
    now.advance(61_000);
    const q = store.load();
    waiting.shift()(json(summary([])));
    await q;
    assert.equal(store.status(), 'ready');
});

test('状態がないとき（reset の後）は、部品が付いていればタブに戻ったときに読む。401 の後の60秒の内は読まない', async () => {
    let status = 200;
    const fetch = fakeFetch(() => (status === 200 ? json(summary([item()])) : json({ message: 'Unauthenticated.' }, status)));
    const now = clock();
    const store = createStore({ endpoint: ENDPOINT, fetch, now });
    store.subscribe(() => {});
    await store.load();
    assert.equal(fetch.gets().length, 1);

    store.reset();
    status = 401;
    setVisibility('hidden');
    setVisibility('visible');
    await settle();
    assert.equal(fetch.gets().length, 2, 'reset の後は、タブに戻ったら読む');
    assert.equal(store.status(), 'failed');

    now.advance(30_000);
    setVisibility('hidden');
    setVisibility('visible');
    await settle();
    assert.equal(fetch.gets().length, 2, '401 の後の60秒の内は読まない');

    now.advance(31_000);
    status = 200;
    setVisibility('hidden');
    setVisibility('visible');
    await settle();
    assert.equal(fetch.gets().length, 3, '60秒を過ぎ、状態がなければ読む');
    assert.equal(store.status(), 'ready');
});

test('claim()：初めての印は覚えるだけで、状態を捨てず GET も増やさない', async () => {
    const fetch = fakeFetch(() => json(summary([item()])));
    const store = createStore({ endpoint: ENDPOINT, fetch, now: clock() });
    await store.load();
    assert.equal(store.claim('A'), false);
    assert.equal(store.state().unread, 1);
    await store.load();
    assert.equal(fetch.gets().length, 1);
});

test('claim()：同じ印なら何もしない（60秒の使い回しが効く）', async () => {
    const fetch = fakeFetch(() => json(summary([item()])));
    const store = createStore({ endpoint: ENDPOINT, fetch, now: clock() });
    store.claim('A');
    await store.load();
    assert.equal(store.claim('A'), false);
    await store.load();
    assert.equal(fetch.gets().length, 1);
    assert.equal(store.state().unread, 1);
});

test('claim()：違う印なら状態を捨てて知らせ、読み込み中の答えを使わず、次の load() は60秒の内でも GET する', async () => {
    const waiting = [];
    const fetch = fakeFetch(() => new Promise((resolve) => waiting.push(resolve)));
    const store = createStore({ endpoint: ENDPOINT, fetch, now: clock() });
    let changes = 0;
    store.subscribe(() => { changes += 1; });
    store.claim('A');
    const first = store.load();
    waiting.shift()(json(summary([item({ id: 'A1' })])));
    await first;
    assert.deepEqual(store.state().items.map((i) => i.id), ['A1']);

    const pending = store.load({ force: true });
    const before = changes;
    assert.equal(store.claim('B'), true);
    assert.equal(changes, before + 1);
    assert.equal(store.state(), null);
    waiting.shift()(json(summary([item({ id: 'A2' })])));
    await pending;
    await settle();
    assert.equal(store.state(), null, '前の人の答えを使わない');

    const second = store.load();
    assert.equal(fetch.gets().length, 3);
    waiting.shift()(json(summary([item({ id: 'B1' })])));
    await second;
    assert.deepEqual(store.state().items.map((i) => i.id), ['B1']);
});

test('claim()：空の印（ログインしていない）も印として比べる', async () => {
    const fetch = fakeFetch(() => json(summary([item()])));
    const store = createStore({ endpoint: ENDPOINT, fetch, now: clock() });
    store.claim('A');
    await store.load();
    assert.equal(store.claim(''), true);
    assert.equal(store.state(), null);
    assert.equal(store.claim(''), false);
});

test('reset() の後も印は残る：出来事で捨てた後に前の人の答えを読み直しても、違う印が来れば捨てる', async () => {
    let who = 'A';
    const fetch = fakeFetch(() => json(summary([item({ id: who })])));
    const store = createStore({ endpoint: ENDPOINT, fetch, now: clock() });
    store.claim('A');
    await store.load();
    store.reset();
    // ログアウトの要求より先に読み直した（前の人の答え）
    await store.load();
    assert.deepEqual(store.state().items.map((i) => i.id), ['A']);

    who = 'B';
    assert.equal(store.claim('B'), true);
    assert.equal(store.state(), null);
    await store.load();
    assert.deepEqual(store.state().items.map((i) => i.id), ['B']);
});
