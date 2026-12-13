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

const SCRIPT_SELECTOR = 'script[data-foundation-announcements]';
const SVG_NS = 'http://www.w3.org/2000/svg';
const Base = globalThis.HTMLElement ?? class {};

let shared = null;

/** 部品が分け合う状態を差し替える（試験用。ふつうはスクリプトのタグの data-endpoint から作る） */
export function setSharedStore(store) {
    shared?.destroy?.();
    shared = store;
}

function sharedStore() {
    if (shared === null) {
        const script = globalThis.document?.querySelector(SCRIPT_SELECTOR);
        shared = createStore({ endpoint: script?.getAttribute('data-endpoint') || null });
    }
    return shared;
}

/** 部品の CSS の URL：スクリプトのタグの data-css（中身のハッシュ付き）。なければこのモジュールの隣のファイル */
function cssUrl() {
    const fromTag = globalThis.document?.querySelector(`${SCRIPT_SELECTOR}[data-css]`)?.getAttribute('data-css');
    return fromTag || new URL('announcements.css', import.meta.url).href;
}

function el(tag, attrs = {}, ...children) {
    const node = document.createElement(tag);
    for (const [name, value] of Object.entries(attrs)) {
        if (value === false || value === null || value === undefined) {
            continue;
        }
        node.setAttribute(name, value === true ? '' : String(value));
    }
    node.append(...children.filter((c) => c !== null && c !== undefined));
    return node;
}

function format(template, values) {
    return String(template).replace(/:(\w+)/g, (match, key) => (key in values ? String(values[key]) : match));
}

/** 許す href：https: の絶対 URL と、/ で始まり // で始まらない同じサイトの道。制御文字・空白・逆斜線は断る（サーバーの判定と同じ。古いサーバーへの備え） */
function safeHref(href) {
    return typeof href === 'string' && (/^https:\/\/[^\s/]/i.test(href) || /^\/(?![/\\])/.test(href)) && !/[\u0000-\u0020\u007f\\]/.test(href);
}

/**
 * 本文の部分の並び（サーバーの Body::parse）を DOM にする。textContent と createElement だけで組む。
 * 外のリンクは別のタブで開き、読み上げ用の添え書きを付ける
 */
export function renderBody(segments, labels = {}) {
    const fragment = document.createDocumentFragment();
    for (const part of Array.isArray(segments) ? segments : []) {
        if (part === null || typeof part !== 'object') {
            continue;
        }
        if (part.t === 'br') {
            fragment.append(el('br'));
        } else if (part.t === 'link' && typeof part.v === 'string' && safeHref(part.href)) {
            const a = el('a', { href: part.href });
            a.textContent = part.v;
            if (part.external === true) {
                a.setAttribute('target', '_blank');
                a.setAttribute('rel', 'noopener noreferrer');
                if (labels.new_tab) {
                    const note = el('span', { class: 'visually-hidden' });
                    note.textContent = labels.new_tab;
                    a.append(note);
                }
            }
            fragment.append(a);
        } else if (typeof part.v === 'string') {
            fragment.append(document.createTextNode(part.v));
        }
    }
    return fragment;
}

/** 2つの部品の共通：Shadow DOM・CSS の読み込みを待つ・状態の購読。属性 preview なら子の JSON だけを描く */
class AnnouncementElement extends Base {
    _store = null;
    _ready = false;
    _unsubscribe = null;

    static current() {
        return shared === null ? { unread: 0, banners: 0 } : shared.counts();
    }

    connectedCallback() {
        if (!this.shadowRoot) {
            const root = this.attachShadow({ mode: 'open' });
            const link = el('link', { rel: 'stylesheet', href: cssUrl() });
            // CSS が読み込まれるまで中身を描かない（崩れた形を一瞬も見せない）
            link.addEventListener('load', () => {
                this._ready = true;
                this.render();
            }, { once: true });
            root.append(link);
        }
        this._store ??= this.hasAttribute('preview') ? this._previewStore() : sharedStore();
        this._unsubscribe?.();
        this._unsubscribe = this._store.subscribe(() => this.render());
        this._store.load();
        this.render();
    }

    disconnectedCallback() {
        this._unsubscribe?.();
        this._unsubscribe = null;
    }

    /** 運営の画面のプレビュー：子の <script type="application/json">（実行されない）の { items, labels } を描く。API を呼ばない */
    _previewStore() {
        let initial = { items: [], labels: {} };
        try {
            initial = JSON.parse(this.querySelector('script[type="application/json"]')?.textContent ?? '');
        } catch {
            // 読めなければ空
        }
        return createStore({ initial });
    }

    _labels() {
        return this._store?.state()?.labels ?? {};
    }

    render() {}
}

/** <foundation-announcement-bell>：ベルのボタンと未読の数の札。押すと最新20件の一覧の枠を開き、見えたものを既読にする */
export class AnnouncementBell extends AnnouncementElement {
    _open = false;
    _seen = new Set();
    _button = null;
    _panel = null;

    connectedCallback() {
        super.connectedCallback();
        if (this.hasAttribute('preview')) {
            // プレビューは枠を開いたまま、その場に描く
            this._open = true;
            this.render();
        }
        this._onKeydown ??= (event) => {
            if (event.key === 'Escape' && this._open && !this.hasAttribute('preview')) {
                const inside = event.composedPath().includes(this);
                this._close(inside);
            }
        };
        this._onClick ??= (event) => {
            if (this._open && !this.hasAttribute('preview') && !event.composedPath().includes(this)) {
                const focusWasInside = document.activeElement === this || document.activeElement === document.body || document.activeElement === null;
                this._close(focusWasInside);
            }
        };
        document.addEventListener('keydown', this._onKeydown);
        document.addEventListener('click', this._onClick);
    }

    disconnectedCallback() {
        super.disconnectedCallback();
        document.removeEventListener('keydown', this._onKeydown);
        document.removeEventListener('click', this._onClick);
    }

    _build() {
        const icon = document.createElementNS(SVG_NS, 'svg');
        icon.setAttribute('viewBox', '0 0 24 24');
        icon.setAttribute('aria-hidden', 'true');
        icon.setAttribute('focusable', 'false');
        icon.setAttribute('class', 'icon');
        const path = document.createElementNS(SVG_NS, 'path');
        path.setAttribute('d', 'M12 3a6 6 0 0 0-6 6v3.6L4.3 15.5A1 1 0 0 0 5.2 17h13.6a1 1 0 0 0 .9-1.5L18 12.6V9a6 6 0 0 0-6-6Zm-2.5 15a2.5 2.5 0 0 0 5 0Z');
        icon.append(path);

        this._button = el('button', { type: 'button', part: 'bell-button', class: 'bell', 'aria-expanded': 'false', 'aria-controls': 'panel' }, icon);
        this._button.addEventListener('click', () => (this._open ? this._close(true) : this._show()));
        this._heading = el('h2', { id: 'panel-heading', tabindex: '-1', class: 'heading' });
        this._list = el('div', { class: 'list' });
        this._panel = el('div', { id: 'panel', part: 'panel', class: 'panel', role: 'region', 'aria-labelledby': 'panel-heading', hidden: true }, this._heading, this._list);
        this.shadowRoot.append(el('div', { class: 'bell-root' }, this._button, this._panel));
    }

    _show() {
        const state = this._store.state();
        this._seen = new Set((state?.items ?? []).filter((i) => !i.read).map((i) => i.id));
        this._open = true;
        this.render();
        this._heading.focus();
        // 一覧で全文が読めるので、開いたときに見えたものを既読にする（未読がなければ送らない）
        if (this._seen.size > 0) {
            this._store.markRead((state?.items ?? []).map((i) => i.id));
        }
    }

    _close(returnFocus) {
        this._open = false;
        this._seen = new Set();
        this.render();
        if (returnFocus) {
            this._button.focus();
        }
    }

    render() {
        if (!this._ready) {
            return;
        }
        if (this._button === null) {
            this._build();
        }
        const labels = this._labels();
        const name = labels.bell || 'お知らせ';
        const { unread } = this._store.counts();

        this._button.setAttribute('aria-label', unread > 0 ? format(labels.bell_unread || `${name} (:count)`, { count: unread }) : name);
        this._button.setAttribute('aria-expanded', this._open ? 'true' : 'false');
        this._button.querySelector('.badge')?.remove();
        if (unread > 0) {
            const badge = el('span', { part: 'badge', class: 'badge', 'aria-hidden': 'true' });
            badge.textContent = unread > 99 ? '99+' : String(unread);
            this._button.append(badge);
        }

        this._panel.hidden = !this._open;
        this._heading.textContent = name;
        this._list.replaceChildren();
        if (!this._open) {
            return;
        }
        const items = this._store.state()?.items ?? [];
        if (items.length === 0) {
            const empty = el('p', { class: 'empty' });
            empty.textContent = labels.empty ?? '';
            this._list.append(empty);
            return;
        }
        const list = el('ul', { class: 'items' });
        for (const item of items) {
            const unreadMark = !item.read || this._seen.has(item.id);
            const date = el('span', { class: 'date' });
            date.textContent = item.date;
            const meta = el('p', { class: 'meta' }, date);
            if (unreadMark) {
                meta.append(el('span', { class: 'dot', 'aria-hidden': 'true' }));
            }
            const title = el('h3', { class: 'title' });
            if (item.important) {
                const tag = el('span', { class: 'tag' });
                tag.textContent = labels.important ?? '';
                title.append(tag, ' ');
            }
            title.append(document.createTextNode(item.title));
            const body = el('div', { class: 'body' }, renderBody(item.body, labels));
            list.append(el('li', { part: 'item', class: unreadMark ? 'item unread' : 'item' }, meta, title, body));
        }
        this._list.append(list);
    }
}

/** 閉じた帯の後の要素へ焦点を移す（文書の順で、帯より後にある焦点を受けられる最初の要素） */
function focusAfter(host) {
    const doc = host.ownerDocument;
    const candidates = doc.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])');
    for (const candidate of candidates) {
        // 4 = Node.DOCUMENT_POSITION_FOLLOWING
        if (candidate !== host && !host.contains(candidate) && (host.compareDocumentPosition(candidate) & 4)) {
            candidate.focus();
            if (doc.activeElement === candidate) {
                return;
            }
        }
    }
}

/**
 * <foundation-announcement-banner>：重要で、まだ閉じていないお知らせを1件1行で並べる。
 * 行ごとに「重要」の札・題名・「詳しく」（本文を行の中で開閉する）・×（閉じる。サーバーに印を書く）
 */
export class AnnouncementBanner extends AnnouncementElement {
    _expanded = new Set();

    render() {
        if (!this._ready) {
            return;
        }
        this.shadowRoot.querySelector('section')?.remove();
        const labels = this._labels();
        const items = (this._store.state()?.items ?? []).filter((i) => i.important && !i.dismissed);
        if (items.length === 0) {
            return;
        }
        // role="alert" にしない（画面の移動のたびに読み上げを割り込ませない）
        const section = el('section', { part: 'banner', class: 'banner', 'aria-label': labels.banner || labels.important || null });
        items.forEach((item, index) => {
            const tag = el('span', { class: 'tag' });
            tag.textContent = labels.important ?? '';
            const title = el('span', { class: 'title' });
            title.textContent = item.title;
            const head = el('div', { class: 'head' }, tag, title);
            const row = el('div', { part: 'banner-item', class: 'row' }, head);

            if (item.body.length > 0) {
                const bodyId = `banner-body-${index}`;
                const open = this._expanded.has(item.id);
                const more = el('button', { type: 'button', class: 'more', 'aria-expanded': open ? 'true' : 'false', 'aria-controls': bodyId });
                more.textContent = labels.more ?? '';
                const body = el('div', { id: bodyId, class: 'body', hidden: !open }, renderBody(item.body, labels));
                more.addEventListener('click', () => {
                    const next = !this._expanded.has(item.id);
                    if (next) {
                        this._expanded.add(item.id);
                    } else {
                        this._expanded.delete(item.id);
                    }
                    more.setAttribute('aria-expanded', next ? 'true' : 'false');
                    body.hidden = !next;
                });
                head.append(more);
                row.append(body);
            }

            const close = el('button', { type: 'button', part: 'close', class: 'close', 'aria-label': format(labels.close ?? ':title', { title: item.title }) });
            const mark = el('span', { 'aria-hidden': 'true' });
            mark.textContent = '×';
            close.append(mark);
            close.addEventListener('click', () => this._dismiss(item.id, index));
            head.append(close);
            section.append(row);
        });
        this.shadowRoot.append(section);
    }

    /** 閉じる：印を書き、次の行の ×、なければ帯の後の要素へ焦点を移す */
    _dismiss(id, index) {
        this._store.dismiss(id);
        const next = this.shadowRoot.querySelectorAll('[part~="banner-item"]')[index]?.querySelector('[part~="close"]');
        if (next) {
            next.focus();
        } else {
            focusAfter(this);
        }
    }
}

/** 2つのタグを登録する。既に登録されていれば何もしない（違う版のスクリプトが2つ読まれても例外にしない） */
export function define() {
    const registry = globalThis.customElements;
    if (!registry) {
        return;
    }
    if (!registry.get('foundation-announcement-bell')) {
        registry.define('foundation-announcement-bell', AnnouncementBell);
    }
    if (!registry.get('foundation-announcement-banner')) {
        registry.define('foundation-announcement-banner', AnnouncementBanner);
    }
}

define();
