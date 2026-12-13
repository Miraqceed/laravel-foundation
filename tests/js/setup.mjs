// 部品の単体の試験の準備：happy-dom の窓を1つ作り、部品が使うブラウザの名前を globalThis に置く。
// 部品のモジュール（resources/announcements/announcements.js）より先に読み込む
import { Window } from 'happy-dom';

export const window = new Window({
    url: 'https://app.example/dashboard',
    settings: {
        // 部品の CSS はファイルから読まない。読み込みは成功として load を起こす（失敗の確認は cssFails() で切り替える）
        disableCSSFileLoading: true,
        handleDisabledFileLoadingAsSuccess: true,
        disableJavaScriptFileLoading: true,
    },
});

for (const name of [
    'window', 'document', 'customElements', 'HTMLElement', 'Node', 'Element', 'DocumentFragment',
    'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'FocusEvent', 'ShadowRoot',
]) {
    globalThis[name] = name === 'window' ? window : window[name];
}

/** CSS の読み込みを失敗にする（戻すときは false） */
export function cssFails(fail = true) {
    window.happyDOM.settings.handleDisabledFileLoadingAsSuccess = !fail;
}

/** 部品の中の非同期の処理（fetch の約束・知らせ）が終わるのを待つ */
export async function settle() {
    for (let i = 0; i < 5; i++) {
        await new Promise((resolve) => setTimeout(resolve, 0));
    }
}

/** 呼ばれた要求を記録する作り物の fetch。answers は要求ごとの答え（関数なら要求を受けて答えを返す） */
export function fakeFetch(answer) {
    const calls = [];
    const fn = async (url, init = {}) => {
        calls.push({ url: String(url), method: init.method ?? 'GET', headers: { ...(init.headers ?? {}) }, body: init.body ?? null, credentials: init.credentials });
        const a = typeof answer === 'function' ? answer(String(url), init) : answer;
        if (a instanceof Error) {
            throw a;
        }
        return a;
    };
    fn.calls = calls;
    fn.gets = () => calls.filter((c) => c.method === 'GET');
    fn.posts = () => calls.filter((c) => c.method === 'POST');
    return fn;
}

export function json(body, status = 200) {
    return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

/** 明らかな作り物のお知らせ */
export function item(overrides = {}) {
    return {
        id: '01JTESTAAAAAAAAAAAAAAAAAA1',
        title: '作り物のお知らせ',
        body: [{ t: 'text', v: '作り物の本文' }],
        important: false,
        date: '2026年12月13日',
        read: false,
        dismissed: false,
        ...overrides,
    };
}

export const labels = {
    bell: 'お知らせ',
    unread: '未読 :count 件',
    bell_unread: 'お知らせ（未読 :count 件）',
    empty: 'お知らせはありません',
    close: '「:title」を閉じる',
    important: '重要',
    more: '詳しく',
    new_tab: '（別のタブで開きます）',
    banner: '重要なお知らせ',
};

export function summary(items, extra = {}) {
    return { v: 1, unread: items.filter((i) => !i.read).length, items, labels, ...extra };
}
