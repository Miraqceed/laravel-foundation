// 運営から利用者へのお知らせの画面の部品（miraqceed/laravel-foundation。docs/announcements.md）。
// ビルドしない手書きの ES モジュール。依存なし。<script type="module"> で1回だけ読み込まれる（@foundationAnnouncements）。
// 本文は HTML にしない：サーバーが解いた部分の並びを textContent と createElement だけで組む（innerHTML を使わない）。
// CSS は Shadow DOM の中の <link rel="stylesheet">（同じオリジン）で読み、インラインの <style>・style 属性を使わない（CSP）。

/** 読み込んだ答えを使い回す時間（Inertia の画面の移動で部品が作り直されても API を呼ばない） */
const REUSE_MS = 60_000;
/** タブに戻ったときに読み直すまでの時間 */
const STALE_MS = 5 * 60_000;
const CHANGE_EVENT = 'foundation-announcements:change';

/**
 * 2つの部品が分け合う状態。GET は1回だけ（同時の呼び出しはまとめ、60秒は使い回す）。
 * 失敗（通信・401・419・5xx・JSON でない答え）は黙って何もしない（state() は null のまま）。
 * initial を渡すと、その中身だけを描く状態になり、GET も POST もしない（運営の画面のプレビュー）
 */
export function createStore({ endpoint = null, fetch: fetchImpl = globalThis.fetch?.bind(globalThis), now = () => Date.now(), doc = globalThis.document, initial = null } = {}) {
    const base = endpoint === null ? null : String(endpoint).replace(/\/+$/, '');
    const listeners = new Set();
    let data = initial === null ? null : normalize(initial);
    let attemptedAt = null;
    let pending = null;

    const counts = () => ({
        unread: data ? data.items.filter((i) => !i.read).length : 0,
        banners: data ? data.items.filter((i) => i.important && !i.dismissed).length : 0,
    });

    const emit = () => {
        for (const fn of [...listeners]) {
            try {
                fn();
            } catch {
                // 1つの部品の誤りで、ほかの部品の描画を止めない
            }
        }
        const View = doc?.defaultView;
        if (View?.CustomEvent) {
            doc.dispatchEvent(new View.CustomEvent(CHANGE_EVENT, { detail: counts() }));
        }
    };

    const fetchSummary = async () => {
        try {
            const response = await fetchImpl(base, { method: 'GET', headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (!response.ok) {
                return;
            }
            const next = normalize(await response.json());
            if (next !== null) {
                data = next;
                emit();
            }
        } catch {
            // 通信の失敗・JSON でない答え：何も出さない
        }
    };

    const load = ({ force = false } = {}) => {
        if (base === null || typeof fetchImpl !== 'function') {
            return Promise.resolve();
        }
        if (pending) {
            return pending;
        }
        if (!force && attemptedAt !== null && now() - attemptedAt < REUSE_MS) {
            return Promise.resolve();
        }
        attemptedAt = now();
        pending = fetchSummary().finally(() => { pending = null; });
        return pending;
    };

    const send = (path, body) => {
        if (base === null || typeof fetchImpl !== 'function') {
            return;
        }
        const headers = { Accept: 'application/json', 'Content-Type': 'application/json', ...csrfHeader(doc) };
        // 失敗しても画面の状態は戻さない（次の読み込みでサーバーの値に合わせる）
        Promise.resolve()
            .then(() => fetchImpl(`${base}/${path}`, { method: 'POST', headers, credentials: 'same-origin', body: JSON.stringify(body) }))
            .catch(() => {});
    };

    const onVisibility = () => {
        if (doc.visibilityState === 'visible' && attemptedAt !== null && now() - attemptedAt > STALE_MS) {
            load({ force: true });
        }
    };
    doc?.addEventListener?.('visibilitychange', onVisibility);

    return {
        load,
        state: () => (data === null ? null : { unread: counts().unread, items: data.items, labels: data.labels }),
        counts,
        subscribe(fn) {
            listeners.add(fn);
            return () => listeners.delete(fn);
        },
        markRead(ids) {
            if (!data) {
                return;
            }
            const wanted = new Set(ids);
            const unread = data.items.filter((i) => wanted.has(i.id) && !i.read);
            if (unread.length === 0) {
                return;
            }
            for (const i of unread) {
                i.read = true;
            }
            emit();
            send('read', { ids: unread.map((i) => i.id) });
        },
        dismiss(id) {
            const target = data?.items.find((i) => i.id === id);
            if (!target || target.dismissed) {
                return;
            }
            target.dismissed = true;
            target.read = true;
            emit();
            send(`${encodeURIComponent(id)}/dismiss`, {});
        },
        destroy() {
            doc?.removeEventListener?.('visibilitychange', onVisibility);
            listeners.clear();
        },
    };
}

/** 答えを部品が使う形にする。知らない鍵は無視し、形の壊れたお知らせは除く。答え全体の形が違えば null */
function normalize(raw) {
    if (raw === null || typeof raw !== 'object' || !Array.isArray(raw.items)) {
        return null;
    }
    const items = raw.items
        .filter((i) => i !== null && typeof i === 'object' && typeof i.id === 'string' && i.id !== '' && typeof i.title === 'string')
        .map((i) => ({
            id: i.id,
            title: i.title,
            body: Array.isArray(i.body) ? i.body : [],
            important: i.important === true,
            date: typeof i.date === 'string' ? i.date : '',
            read: i.read === true,
            dismissed: i.dismissed === true,
        }));
    const labels = {};
    if (raw.labels !== null && typeof raw.labels === 'object') {
        for (const [key, value] of Object.entries(raw.labels)) {
            if (typeof value === 'string') {
                labels[key] = value;
            }
        }
    }
    return { items, labels };
}

/** Laravel の CSRF：XSRF-TOKEN のクッキー（JavaScript から読める）を X-XSRF-TOKEN に。なければ <meta name="csrf-token"> を X-CSRF-TOKEN に */
function csrfHeader(doc) {
    const cookie = String(doc?.cookie ?? '')
        .split(';')
        .map((part) => part.trim())
        .find((part) => part.startsWith('XSRF-TOKEN='));
    if (cookie !== undefined) {
        try {
            const value = decodeURIComponent(cookie.slice('XSRF-TOKEN='.length));
            if (value !== '') {
                return { 'X-XSRF-TOKEN': value };
            }
        } catch {
            // 壊れたクッキーはメタの値に任せる
        }
    }
    const meta = doc?.querySelector?.('meta[name="csrf-token"]')?.getAttribute('content');
    return meta ? { 'X-CSRF-TOKEN': meta } : {};
}
