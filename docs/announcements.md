# 運営から利用者へのお知らせ

名前空間 `Miraqceed\Foundation\Announcements`。運営が書いたお知らせを、サービスの利用者全員に出す。重要なものは画面の上の帯で、ほかはヘッダーのベルの一覧で出す。利用者ごとに既読と、帯を閉じた印を持つ。運営が書く画面（Blade のページ）もパッケージが持つ。表・経路は有効にしたときだけ作る。

画面の部品（`<foundation-announcement-bell>`・`<foundation-announcement-banner>`）は別の変更で追加し、サーバー（表・見せる判定・利用者の API・運営の画面）と同じ版で公開する。この説明書の部品の節も、そのときに書く。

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
  "labels": {"bell": "お知らせ", "unread": "未読 :count 件", "empty": "お知らせはありません", "close": "「:title」を閉じる", "important": "重要", "more": "詳しく", "new_tab": "（別のタブで開きます）", "banner": "重要なお知らせ"}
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

## 運営の画面

`{admin.path}`（既定 `/foundation/announcements-admin`）の下の Blade のページ。JavaScript を使わず、CSS はパッケージの経路の `admin.css` を読む（インラインのスクリプト・style を使わないので、厳しい CSP の画面でも動く）。

| 画面 | 中身 |
|---|---|
| 一覧 `GET {admin.path}` | 題名・重要・状態（下書き／公開予定／公開中／終了）・期間・既読の人数。終了したものも残る |
| 作成・編集 `GET {admin.path}/create`・`{id}/edit` | 題名・本文・重要・開始・終了。日時は `foundation.announcements.timezone` の時刻で入力し、UTC で書く。終了の初期値は開始の30日後。「下書きで保存」か「公開する」 |
| プレビュー | 入力中の内容を、保存せずに利用者の画面の形で見せる |
| 今すぐ終える `POST {id}/end` | 公開中のお知らせの終了を今にする |
| 削除 `GET {id}/delete`（確認）・`DELETE {id}` | お知らせと、その既読の行を消す |

- 公開中のお知らせも編集できる。既読・閉じた印は残す（もう一度知らせることはしない）
- 公開から下書きへ戻すと、すぐに見えなくなる
- 見た目を替えるときは `php artisan vendor:publish --tag=foundation-announcement-views` で Blade をコピーする（`resources/views/vendor/foundation/announcements`）
- 保存・今すぐ終える・削除のたびに出来事を出す：`Events\AnnouncementSaved`（`announcement`・`actor`・`action` は `created`・`updated`・`ended`）、`Events\AnnouncementDeleted`（`publicId`・`actor`）。パッケージは書いた人を表に持たないので、監査の記録はアプリが出来事を聞いて書く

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
- 書いたお知らせを編集しても、読んだ人にもう一度知らせない
