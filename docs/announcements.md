# 運営から利用者へのお知らせ

名前空間 `Miraqceed\Foundation\Announcements`。運営が書いたお知らせを、サービスの利用者全員に出す。重要なものは画面の上の帯で、ほかはヘッダーのベルの一覧で出す。利用者ごとに既読と、帯を閉じた印を持つ。運営が書く画面（Blade のページ）もパッケージが持つ。表・経路は有効にしたときだけ作る。

利用者の画面には、ブラウザ標準の Web Components の部品を2つ貼る（`<foundation-announcement-bell>`・`<foundation-announcement-banner>`。下の「画面の部品」）。Blade・Vue（Inertia）・Filament のどの画面にも同じタグで貼れる。

## いつ使うか・使わないか

使う：

- 運営から利用者全員への掲示（保守の予告・新しい機能・規約の変更の案内）。開始と終了の日時を決めて出す

使わない：

- **条件に達したときにメールを1回送る**（上限の80%・試用の終わり）：`docs/once-notices.md` を使う
- **運営への知らせ**（障害・失敗したジョブ）：見張り（`docs/monitoring.md`）を使う
- **利用者ごとに違う知らせ**（その人の請求・その人の操作の結果）：アプリの通知を使う。このお知らせは全員に同じものを出す

自分で書くと、次の穴を踏む：

- 本文を HTML で保存して `v-html`・`{!! !!}` で出す。運営の画面を奪われると、全員の画面でスクリプトが動く
- 見せる判定（公開・開始・終了）を、一覧・既読の書き込み・画面ごとに書く。下書きや終了したお知らせに既読を書ける・存在が答えで分かる
- 時刻を `timestamp` で保存し、DB の接続の時間帯やアプリの時間帯で境がずれる
- 既読の行を「読んでから書く」2段で書き、2つのタブから同時に押すと一意の索引の違反で 500 になる

## 有効にする

```php
// config/foundation.php
'announcements' => [
    'enabled' => true,                                      // 真のときだけ表のマイグレーションを読み込み、経路を登録する
    'path' => 'foundation/announcements',                   // 利用者の API と部品のファイルの経路の頭
    'middleware' => ['web', 'auth', 'throttle:120,1'],      // 利用者の API の中間処理
    'admin' => [
        'path' => 'foundation/announcements-admin',         // 運営の画面の経路の頭
        'middleware' => ['web', 'auth'],                    // 運営の画面の入口の守り（下の「運営の画面の守り」）
        'back_route' => null,                               // 運営の画面の上の帯から戻るアプリの管理画面のルート名（下の「管理画面へ戻る帯」）
        'back_url' => null,                                 // 同じく URL（https:// で始まる URL か / で始まる道）。back_route が優先
        'back_label' => null,                               // 帯の文字（null なら「管理画面へ戻る」）
    ],
    'timezone' => null,                                     // 運営が入力する日時と、利用者に出す日付の時間帯（null なら app.timezone）
    'keep_days' => 365,                                     // 終了してから消すまでの日数（null なら消さない）
],
```

```bash
php artisan migrate
# 表のマイグレーションをアプリにコピーして使うなら
php artisan vendor:publish --tag=foundation-announcement-migrations
```

古い行を消す `model:prune` を schedule に追加する（下の「消す決まり」）。

```php
// routes/console.php
use Illuminate\Support\Facades\Schedule;
use Miraqceed\Foundation\Announcements\Announcement;
use Miraqceed\Foundation\Announcements\AnnouncementRead;

Schedule::command('model:prune', ['--model' => [Announcement::class, AnnouncementRead::class]])->daily();
```

運営の画面を開ける人を Gate で決める（決めなければ誰も開けない）。

```php
// AppServiceProvider::boot()
use Illuminate\Support\Facades\Gate;

Gate::define('foundation.announcements.manage', fn ($admin) => $admin->is_operator);
```

利用者の画面のレイアウトに、部品のスクリプトのタグと2つのタグを貼る（下の「画面の部品」）。

```blade
{{-- <head> の中で1回 --}}
@foundationAnnouncements
{{-- ヘッダー --}}
<foundation-announcement-bell></foundation-announcement-bell>
{{-- 本文の頭 --}}
<foundation-announcement-banner></foundation-announcement-banner>
```

## 表

- `foundation_announcements`：お知らせ。外へ出す id は `public_id`（ULID。連番を出さない）。題名（1〜100字）・本文（0〜1,000字）・重要・対象（今は `all` だけ）・状態（`draft`・`published`）・開始・終了。時刻は `dateTime` に UTC で書く
- `foundation_announcement_reads`：人ごとの既読（`read_at`）と閉じた印（`dismissed_at`）。お知らせは `public_id` の文字で、利用者は種類（`getMorphClass()`）と鍵の文字で持つ（int・uuid・ulid のどれでも）。行は既読にした・閉じたときにだけ作る。MySQL・MariaDB では鍵の列を字のとおりに比べる照合順序にする

## 見せる判定

利用者に見せるのは、次のすべてに当たるお知らせだけ（`Announcements::visible($now)` の1か所。API・既読の書き込みはすべてここを通る）。

- 状態が `published`
- 開始の時刻 ≤ 今（開始ちょうどから見せる）
- 今 < 終了の時刻（終了ちょうどからは見せない）
- 対象が `all`

並びは開始の新しい順、同じなら作った順の新しい方が先。一覧は最新の20件。利用者が登録する前に始まったお知らせも、期間の中なら見せる。比べは UTC で行い、アプリの時間帯・DB の接続の時間帯に左右されない。

## 利用者の API

経路はすべて `{path}` の下で、中間処理は `foundation.announcements.middleware`。答えは JSON だけで、どの答えにも `Cache-Control: no-store` を付ける。

| 要求 | 中身 | 答え |
|---|---|---|
| `GET {path}`（`foundation.announcements.index`） | 見せるお知らせの一覧と未読の数・この人の印 | 200 JSON（下） |
| `POST {path}/read`（`foundation.announcements.read`） | 本文 `{"ids": ["01J…"]}`（1〜50件）を既読にする | 204。見せていない id は飛ばす。全部が見せていない id なら 404。`ids` の形が違えば 422 |
| `POST {path}/{id}/dismiss`（`foundation.announcements.dismiss`） | 帯を閉じる（既読も書く） | 204。見せていない id は 404 |

```json
{
  "v": 1,
  "unread": 1,
  "items": [
    {
      "id": "01JF3Z…",
      "title": "12月20日の夜に、保守のため停止します",
      "body": [
        {"t": "text", "v": "22時から24時まで止まります。"},
        {"t": "br"},
        {"t": "link", "v": "詳しく", "href": "https://example.com/maintenance", "external": true}
      ],
      "important": true,
      "date": "2026年12月13日",
      "read": false,
      "dismissed": false
    }
  ],
  "labels": {"bell": "お知らせ", "unread": "未読 :count 件", "bell_unread": "お知らせ（未読 :count 件）", "empty": "お知らせはありません", "close": "「:title」を閉じる", "important": "重要", "more": "詳しく", "new_tab": "（別のタブで開きます）", "banner": "重要なお知らせ"}
}
```

- ログインしていなければ、ログインの画面へ転送せずに 401 の JSON を返す。CSRF の見出し（`X-XSRF-TOKEN` か `X-CSRF-TOKEN`）のない POST は 419
- 見せていない id（下書き・開始前・終了後・ない id）への既読・閉じるは、どれも同じ 404（下書きがあるかを答えで分からせない）
- 利用者は `$request->user()`（中間処理の `auth:<ガード>` が決めたガード）。種類は `getMorphClass()`、鍵は `(string) getAuthIdentifier()`
- `date` は `foundation.announcements.timezone`（null なら `app.timezone`）での開始の日。形は翻訳の `foundation::announcements.date_format`
- `labels` は翻訳（`foundation::announcements.labels`）。アプリは `lang/vendor/foundation/{locale}/announcements.php` で替えられる
- 未読の数は、既読にしていないお知らせの数（重要なものも、既読にするか閉じるまでカウントする）
- `v` は答えの形の版。部品は知らない鍵を無視する
- 2つのタブから同時に既読・閉じるを送っても、行は1つで、例外にならない（一意の索引の違反は更新でやり直す）

## 本文の書き方と許す URL

本文は HTML にしない。運営は文字で書き、サーバーが部分の並び（文字・改行・リンク）に解いて返す（`Announcements\Body::parse()` の1か所）。

- 改行はそのまま改行になる（3つ以上続く改行は2つにまとめる）
- リンクは `[文字](URL)` と書くか、`https://…` をそのまま書く（文の後ろの句読点・対にならない閉じ括弧はリンクに含めない）
- 許す URL は `https:` の絶対 URL と、`/` で始まり `//` で始まらないこのサイトの道だけ。`http:`・`javascript:`・`data:`・相対の道・制御文字・空白・逆斜線・利用者名を含む URL はリンクにせず、文字のまま出す。運営の画面の保存でも断る
- サイトの外（`APP_URL` と違うホスト）へのリンクは `external: true`
- 上限：題名 100字・本文 1,000字・リンク 5つ
- `<`・`>`・`&` などはすべて文字。題名はリンクにしない

## 画面の部品

ビルドの道具を使わない手書きの ES モジュール（依存なし）。パッケージの経路が、中身のハッシュ付きの URL で返す（`{path}/assets/announcements.js?id=…`。中身が変われば URL が変わるので、版を上げても `vendor:publish` は要らず、古いファイルが残らない）。

| タグ | 置く所 | 中身 |
|---|---|---|
| `<foundation-announcement-bell>` | ヘッダー | ベルの丸いボタンと、右上の未読の数の札。押すと最新20件の一覧の枠を開く（1件ごとに日付・題名・未読の点・本文。重要なものに「重要」の札）。一覧を開いている間に見えたお知らせを既読にする（開いた後に届いた答えや、読み直しで出たものも） |
| `<foundation-announcement-banner>` | 画面の上・本文の頭 | 重要で、まだ閉じていないお知らせを1件1行で並べる（左の線・「重要」の札・題名・「詳しく」・×）。「詳しく」は行の中で本文を開閉する（本文が空なら出さない）。× で閉じると、サーバーに印を書き、別の端末でも出ない |

### 貼り方

スクリプトのタグは `<head>` に1回だけ置く。`@foundationAnnouncements`（Blade の命令）か、同じタグを返す `Announcements::scripts()`（Blade の命令を使えない所）。

```html
<script type="module" src="…/foundation/announcements/assets/announcements.js?id=…" data-foundation-announcements data-endpoint="https://app.example/foundation/announcements" data-css="…/announcements.css?id=…"></script>
```

- 無効（`foundation.announcements.enabled` が偽）なら何も出さない。命令はいつも登録するので、レイアウトに書いたままにできる
- アプリの CSP の nonce（`Vite::cspNonce()`。パッケージの CSP の中間処理 `foundation.security-headers` の要求では、その nonce）があれば `nonce` を付ける
- ログインしていない画面に置いても壊れない（API が 401 を返す。ベルは数なしで出て、押すと「お知らせを読み込めませんでした」の枠を開く。帯は出ない）。ただし読み込みの要求が1回増えるので、ログインしている画面のレイアウトにだけ置く
- **ログアウトのとき**：ログアウト・ログインで文書を読み直さない画面（Inertia など）では、ベルと帯に**利用者の印**（属性 `viewer`）を付ける（下の「利用者の印（viewer）」）。部品は、状態を読んだときの印と違う印の要素が付く・付いている要素の印が変わると、前の人の状態（既読・閉じた印）を捨てて読み直す。付けないと、同じタブで次にログインした人の画面を、最長で60秒（または次にタブへ戻るまで）前の人の印で描く。ログアウトで画面を読み直す作り（Blade のページ）では要らない

**利用者の印（viewer）**：印は `Announcements::viewer($user)` で作る。既読の行と同じ利用者（種類 `getMorphClass()` と鍵）を、`APP_KEY` から導いた鍵の HMAC にした16進の32字で、メールアドレス・id を画面に出さない。同じ人ならいつも同じ値（`APP_KEY` を入れ替えると変わり、開いているタブで1回読み直す）。**ログインしていなければ空の文字 `''` を返し、null を返さない**。`APP_KEY` が空なら `RuntimeException`（鍵のないハッシュは id を総当たりで割り出せる）。

```php
// app/Http/Middleware/HandleInertiaRequests.php の share()
use Miraqceed\Foundation\Announcements\Announcements;

return [
    ...parent::share($request),
    // 最上位に置き、ログインしていない画面でも '' を渡す（ログインしている人の props の中に置くと、ログインの画面で値がなくなる）
    // 利用者は API の中間処理（foundation.announcements.middleware）と同じガードの人（例：$request->user('admin')）
    'announcementViewer' => fn () => app(Announcements::class)->viewer($request->user()),
];
```

```vue
<script setup>
import { usePage } from '@inertiajs/vue3'
const page = usePage()
</script>

<template>
  <foundation-announcement-bell :viewer="page.props.announcementViewer" />
  <foundation-announcement-banner :viewer="page.props.announcementViewer" />
</template>
```

- **共有の props の値は必ず文字列で渡す**（ログインしていなければ `''`）。Vue の `:viewer` は、値が `undefined`・`null` だと属性を外す。属性のない要素は印を比べない（今までの作り）ので、ログアウトの後の画面で前の人の状態が残る。共有の props がない画面（ログインの画面など）でも `''` になるように、共有の props の最上位に置き、`viewer()` の戻り値をそのまま渡す
- 印は、置いている**すべての**ベル・帯に付ける。空の印 `''` の要素も印として比べるので、ログアウトの後の画面に部品があれば、そこで前の人の状態を捨てる（その画面では API が 401 を返し、ベルは数なしで出る）。部品がない画面（ログインの画面）を挟むときは、次にログインした人の画面で付いた要素が捨てる
- 印のない要素が混ざっていても壊れない（印のない要素は比べず、分け合う状態に従う）。状態がまだだれのものか分からないときは、最初に付いた印を覚えるだけで、API を呼び直さない
- 持続するレイアウト（Inertia の `layout`）のように要素が作り直されず、属性だけが書き換わるときも、値が変わったときに比べる。ベルは、自分の印が変わったとき（同じ画面のほかの要素が先に状態を捨てたときも）、開いていた一覧を閉じる
- 部品は `viewer` の JS のプロパティを作らない。Vue はカスタム要素にプロパティがあればプロパティで渡すが、ないので属性で渡り、部品は属性の変化を聞ける
- Blade の要素に付けるなら `<foundation-announcement-bell viewer="{{ app(\Miraqceed\Foundation\Announcements\Announcements::class)->viewer(auth()->user()) }}">`（Blade のページは画面を読み直すので、ふつうは要らない）

印を付けられない画面では、ログアウトのときに `foundation-announcements:reset` の出来事を `document` に出しても、前の人の状態を捨てられる。部品は次に付いた部品・ベルを開いたとき（一覧を開いたままなら、捨てた直後）・タブに戻ったときに読み直す。印と一緒に使っても食い違わない（出来事で捨てても、覚えた印は残る。ログアウトの要求の前に前の人の答えを読み直しても、次の人の印で捨てる）。版を上げる前から開いていたタブは、読み直すまで古い部品のまま（印を知らない）なので、出来事を残しておくと、そのタブでも捨てられる。

```js
// 例：Inertia のログアウト（ログアウトの要求の前でも後でもよい）
router.post('/logout', {}, { onFinish: () => document.dispatchEvent(new CustomEvent('foundation-announcements:reset')) })
```

**Blade**：上の「有効にする」のとおり。`<meta name="csrf-token">` がないレイアウトでもよい（部品は Laravel の `XSRF-TOKEN` のクッキーから `X-XSRF-TOKEN` を送る。クッキーがなければ `<meta name="csrf-token">` を `X-CSRF-TOKEN` で送る）。

**Vue（Inertia）**：ルートの雛形（`resources/views/app.blade.php`）の `<head>` に `@foundationAnnouncements` を1回書き、Vue が知らない要素として警告しないように除外する。

```js
// vite.config.js
vue({ template: { compilerOptions: { isCustomElement: (tag) => tag.startsWith('foundation-') } } })
```

```vue
<!-- レイアウト。:viewer は上の「利用者の印（viewer）」 -->
<foundation-announcement-bell :viewer="page.props.announcementViewer" />
<foundation-announcement-banner :viewer="page.props.announcementViewer" />
```

- Vue は要素を作るだけで、中身は部品が描く。サーバーで描く画面（SSR）では空の要素（`viewer` の属性は付く）が出て、ブラウザで部品が描く
- 雛形のスクリプトは画面の移動で読み直されないので、モジュールは1回だけ評価される。レイアウトが移動のたびに作り直されても、作り直された要素は部品の状態から描き、60秒の内は API を呼ばない
- 同じ理由で、ベルと帯に利用者の印 `viewer` を付ける（上の「ログアウトのとき」）

**Filament のパネル**（render hook。Filament 5.12 で、ベルと帯が出ること・SPA の移動 `->spa()`（`wire:navigate`）で API の読み込みが増えないことを確かめた。**Filament 4 では確かめていない**）：

```php
use Filament\View\PanelsRenderHook;
use Illuminate\Support\HtmlString;
use Miraqceed\Foundation\Announcements\Announcements;

$panel
    ->renderHook(PanelsRenderHook::HEAD_END, fn () => app(Announcements::class)->scripts())
    ->renderHook(PanelsRenderHook::USER_MENU_BEFORE, fn () => new HtmlString('<foundation-announcement-bell></foundation-announcement-bell>'))
    ->renderHook(PanelsRenderHook::CONTENT_START, fn () => new HtmlString('<foundation-announcement-banner></foundation-announcement-banner>'));
```

- `CONTENT_START` を描かない画面（プロフィールなどの簡素な形のページ）には帯が出ない（ベルは出る）
- API の中間処理（`foundation.announcements.middleware`）のガードを、パネルのガードに合わせる（例：`['web', 'auth:admin', 'throttle:120,1']`）

### 振る舞い

- 2つの部品は1つの状態を分け合い、API の `GET` は1回だけ呼ぶ。読み込んだ答えは60秒使い回し（画面の移動で部品が作り直されても呼ばない）、ブラウザのタブに戻ったとき（`visibilitychange`）に5分を過ぎていれば読み直す（状態がない間は、読めなかった回から60秒を過ぎていれば、タブに戻ったときに読む）。定期の読み直し（ポーリング）はしない
- 既読・閉じるは画面をその場で変えてから送る。送信に失敗しても画面は戻さず、次の読み込みでサーバーの値に合わせる
- 失敗（通信・401・419・5xx・JSON でない答え）は例外にせず、ベルは数なし、帯なしで描く。ベルを押したとき、答えが届く前なら枠に「読み込んでいます」、読めなかったなら「お知らせを読み込めませんでした」を出す（空の枠にしない）
- 状態が変わるたびに `document` に `foundation-announcements:change` を出す（`detail: {unread, banners}`。`banners` は閉じていない重要なお知らせの数）。今の値は、部品のクラスの静的な `current()` でも読める。レイアウトが帯の有無で枠を出し分けるときに使う

```js
document.addEventListener('foundation-announcements:change', (e) => { hasBanner.value = e.detail.banners > 0 })
// customElements.get('foundation-announcement-banner').current() → { unread: 2, banners: 1 }
```

- 文言は API の `labels`（翻訳。上の「利用者の API」）。答えが届く前と読めなかったときだけ、部品の既定の文言（ボタンの名前・「読み込んでいます」・「お知らせを読み込めませんでした」・「お知らせはありません」）を出す。既定は `<html lang>` が `en` で始まれば英語、ほかは日本語
- 部品の状態は、状態を読んだときと違う利用者の印（属性 `viewer`）の要素が付く・付いている要素の印が変わると捨てられる。`foundation-announcements:reset` の出来事でも捨てられる（上の「ログアウトのとき」）
- 答えの知らない鍵は無視する（開いたままのタブに古い部品が残っても動く）

### 見た目（CSS の変数と `::part()`）

部品は Shadow DOM を使い、アプリの CSS（リセットなど）と互いに影響しない。色・形は CSS の変数で渡す（Shadow DOM の境を越えて受け継がれる）。書体はアプリの `font-family` を受け継ぐ。

```css
:root {
    --foundation-announcement-accent: #0b6e4f;
}
```

| 変数 | 使う所 | 既定 |
|---|---|---|
| `--foundation-announcement-accent` | 未読の数の札・リンク・「重要」の札の地・未読の点・焦点の輪 | `#2457c5` |
| `--foundation-announcement-accent-ink` | アクセントの地の上の文字 | `#ffffff` |
| `--foundation-announcement-surface` | 一覧の枠とベルのボタンの地 | `#ffffff` |
| `--foundation-announcement-ink` | 文字 | `#1f2328` |
| `--foundation-announcement-ink-soft` | 補足の文字（日付） | `#59636e` |
| `--foundation-announcement-line` | 罫・枠の線 | `#d0d7de` |
| `--foundation-announcement-important-surface` | 重要な帯の地 | `#eef4ff` |
| `--foundation-announcement-important-ink` | 重要な帯の文字 | `#0b3a8c` |
| `--foundation-announcement-important-line` | 重要な帯の左の線の色 | アクセント |
| `--foundation-announcement-banner-line-width` | 重要な帯の左の線の太さ（`0` で消える） | `4px` |
| `--foundation-announcement-radius` | 一覧の枠の角 | `8px` |
| `--foundation-announcement-z` | 一覧の枠の重なり（`z-index`） | `40` |

既定の色の組は、文字と地のコントラストが 4.5 以上。変数で替えるときも、この比を保つ。細かい形は `::part()` で替える：`bell-button`（ベルのボタン）・`badge`（未読の数の札）・`panel`（一覧の枠）・`item`（一覧の1件）・`banner`（帯の全体）・`banner-item`（帯の1行）・`close`（× のボタン）。

```css
foundation-announcement-banner::part(banner-item) { border-radius: 0; }
```

- ボタンの押せる大きさは 40px 角以上。動き（アニメーション）を使わない
- 狭い画面（640px 未満）では、一覧の枠を画面の幅にする

### CSP

許す元の追加は要らない。部品は同じオリジンのスクリプト（`script-src 'self'`）と、Shadow DOM の中の `<link rel="stylesheet">`（`style-src 'self'`）だけを使い、インラインのスクリプト・`<style>`・`style` 属性・構築可能なスタイルシートを使わない。API は同じオリジン（`connect-src 'self'`）。`script-src 'self'; style-src 'self'; connect-src 'self'`（インラインなし・nonce なし）の画面で、Chromium・Firefox・WebKit とも違反が出ないことを確かめている（`tests/Browser`）。

### アクセシビリティ

- ベル：`<button type="button">` で `aria-expanded`・`aria-controls`。読み上げの名前は「お知らせ（未読 3 件）」（数の札は `aria-hidden`）。開くと一覧の見出しへ焦点を移し、Esc・枠の外のクリックで閉じてボタンへ焦点を戻す。一覧の枠は `role="region"` と名前を持ち、モーダルにしない（Tab で外へ出られる）
- 帯：`<section aria-label="重要なお知らせ">`。`role="alert"` にしない（画面の移動のたびに読み上げを割り込ませない）。「詳しく」は `aria-expanded`・`aria-controls` を持つボタン。× の名前は「「題名」を閉じる」で、閉じると次の行の ×、なければ帯の後の要素へ焦点を移す
- 外へのリンクは別のタブで開き（`rel="noopener noreferrer"`）、読み上げ用に「（別のタブで開きます）」を添える

### 対応するブラウザ

Custom Elements・Shadow DOM・ES2020 のモジュールが使える今のブラウザ（Chromium・Firefox・Safari の最近の版）。

## 運営の画面

`{admin.path}`（既定 `/foundation/announcements-admin`）の下の Blade のページ。CSS はパッケージの経路の `admin.css` を読み、インラインのスクリプト・style を使わない（厳しい CSP の画面でも動く）。スクリプトを読むのはプレビューだけで、ほかのページは JavaScript を使わない。

| 画面 | 中身 |
|---|---|
| 一覧 `GET {admin.path}` | 題名・重要・状態（下書き／公開予定／公開中／終了）・期間・既読の人数。終了したものも残る |
| 作成・編集 `GET {admin.path}/create`・`{id}/edit` | 題名・本文・重要・開始・終了。日時は `foundation.announcements.timezone` の時刻で入力し、UTC で書く。終了の初期値は開始の30日後。「下書きで保存」か「公開する」 |
| プレビュー | 入力中の内容を、保存せずに、利用者の画面と同じ部品（属性 `preview`）で描く。部品は API を呼ばず、ページの `<script type="application/json">`（実行されない）のデータだけを読む。スクリプトが動かない画面では、サーバーで描いた代わりの表示が出る |
| 今すぐ終える `POST {id}/end` | 公開中のお知らせの終了を今にする |
| 削除 `GET {id}/delete`（確認）・`DELETE {id}` | お知らせと、その既読の行を消す |

- 公開中のお知らせも編集できる。既読・閉じた印は残す（もう一度知らせることはしない）
- 公開から下書きへ戻すと、すぐに見えなくなる
- 見た目を替えるときは `php artisan vendor:publish --tag=foundation-announcement-views` で Blade をコピーする（`resources/views/vendor/foundation/announcements`）
- 保存・今すぐ終える・削除のたびに出来事を出す：`Events\AnnouncementSaved`（`announcement`・`actor`・`action` は `created`・`updated`・`ended`）、`Events\AnnouncementDeleted`（`publicId`・`actor`）。パッケージは書いた人を表に持たないので、監査の記録はアプリが出来事を聞いて書く

### 管理画面へ戻る帯

運営の画面（一覧・作成・編集・削除）の一番上に白い帯を出し、左に「‹ 管理画面へ戻る」のリンクを置ける。アプリの管理画面（Filament のパネルなど）のメニューから開いたときの戻り口で、画面の中の「一覧へ戻る」とは別。`back_route` と `back_url` がどちらも null（既定）なら帯を出さない。JavaScript とインラインの style は使わない。

```php
// config/foundation.php
'admin' => [
    // ...
    'back_route' => 'filament.admin.pages.dashboard',   // Filament のパネル（id が admin）のダッシュボード
    // または 'back_url' => '/admin',
    'back_label' => null,                               // 文字を替えるとき（例 '運営の画面へ戻る'）
],
```

- `back_route` はルート名で、画面を描くときに `route()` で解く（設定のファイルに関数を書かないので `config:cache` できる）。引数の要らない経路だけ。あれば `back_url` は見ない
- `back_url` は、本文のリンクと同じ規則（上の「本文の書き方と許す URL」）を通るものだけ：`https:` の絶対 URL か、`/` で始まり `//` で始まらない道。`http:`・`javascript:`・相対の道などは使わない
- 不正な値（規則を通らない URL・ない経路・引数が要る経路・文字列でない値）なら、帯を出さずに `foundation.announcements.admin.back_url`（または `back_route`）の warning のログを残す。ログには鍵の名前と理由だけを書き、値は書かない。運営の画面は今までどおり使える。`back_route` が不正なときは `back_url` に替えない
- 文字は `back_label`。null か空なら翻訳 `foundation::announcements.admin.back_to_app`（ja「管理画面へ戻る」・en「Back to admin」）で、`lang/vendor` でも替えられる。帯の `<nav>` の名前（読み上げ）は `admin.app_nav`（ja「管理画面」）
- リンクの高さは 44px。帯の中の左端は本文と揃う
- Blade をコピーしたアプリ（`foundation-announcement-views`）は、コピーした `layout.blade.php` に帯がないので出ない。パッケージの `layout.blade.php` の帯の部分を写すか、`app(\Miraqceed\Foundation\Announcements\Announcements::class)->adminBackLink()`（`['url' => …, 'label' => …]` か null）で描く

### 運営の画面の守り

- パッケージは、`foundation.announcements.admin.middleware` の後に `can:foundation.announcements.manage` を必ず追加する（設定から解除できない）。Gate を定めていなければ、誰も開けない（403）
- 入口の守り（運営のガード・二段階認証・入口の認証）は、アプリが中間処理に並べる。例：`['web', 'auth:admin']` に、アプリの二段階認証の中間処理を続ける。`auth:admin` を並べると、Gate はそのガードの利用者で判定する
- 経路の頭は、利用者が推測しにくい名前にしてもよい（守りは Gate と中間処理で、名前に頼らない）

## 消す決まり

| 表 | 消し方 |
|---|---|
| `foundation_announcements` | `Announcement` の `model:prune`：終了から `keep_days`（既定 365）日を過ぎた行と、その既読の行。`keep_days` が null なら消さない |
| `foundation_announcement_reads` | `AnnouncementRead` の `model:prune`：お知らせのない行。持ち主を消したら、その人の行をすぐに消す |

- 消す決まりの台帳（`docs/retention.md`）を使うアプリは、何も書かなくてよい。パッケージの台帳の分に2つの表が入り、持ち主の消去（`Erasure`）でその人の既読の行が消える（`reader_type`・`reader_id`）。`DataMapAssertions::assertScheduled()` が上の `model:prune` を求める
- 台帳を使わないアプリは、利用者を消すときに `app(\Miraqceed\Foundation\Announcements\Announcements::class)->forgetReader($user)` を呼ぶ

## 限界

- 組織・プランでの出し分けはない（対象は全員だけ）
- メールは送らない
- 利用者への一覧は最新の20件
- 定期の読み直しはしない（開いたままの画面には、タブに戻ったときか画面を読み込んだときに出る）
- 画面ごとに読み込む作り（Blade のページ）では、画面を開くたびに API を1回呼ぶ（60秒の使い回しは、同じ文書の中で部品が作り直されたときに効く）
- 部品の状態はタブの中の1つで、利用者を知るのは要素の利用者の印（属性 `viewer`）からだけ。ログアウト・ログインで文書を読み直さない画面（Inertia など）は、ベルと帯に印を付ける（付けられなければ、ログアウトのときに `foundation-announcements:reset` を出す。「貼り方」の「ログアウトのとき」）。どちらもしないと、同じタブで次にログインした人の画面を、最長で60秒（または次にタブへ戻るまで）前の人の既読・閉じた印で描く（お知らせの中身は全員に同じ）
- 運営の画面のプレビューは、利用者の画面のアプリの CSS の変数を知らないので、パッケージの既定の色で描く
- 書いたお知らせを編集しても、読んだ人にもう一度知らせない
