# laravel-foundation を変更する人とエージェントへ

このリポジトリ自体を変更するときの指示です。パッケージをアプリで使用する場合は、[README.md](README.md) と `docs/` の説明書を参照してください。

## 作業の始めに

1. サブエージェントとして起動された場合は、起動した側の指示に従う。下の2と3は起動した側が行う。指示に2と3の結果が含まれていない場合は、ファイルを変更する前に、起動した側に確認する。
2. 保守担当者（このリポジトリに書き込みの権限がある人と、その人の指示で作業するエージェント）の作業かを確認する。

   ```sh
   gh api repos/Miraqceed/laravel-foundation --jq .permissions.push
   ```

   - `true`: 保守担当者の作業。3に進む。
   - `false`: 保守担当者の作業ではない。3は不要で、下の「すべての変更に適用する決まり」に従って進める。
   - そのほか（`gh` が無い、ログインしていない、エラーになるなど）: 保守担当者の作業かを、作業を依頼した人に確認する。確認できない場合は、保守担当者の作業ではないものとして進め、その旨を報告に書く。
3. 保守担当者の作業では、ファイルを変更する前に、保守用の手順（非公開のリポジトリ laravel-foundation-design の AGENTS.md）を読み、従う。

   ```sh
   gh api repos/Miraqceed/laravel-foundation-design/contents/AGENTS.md --jq .content | base64 -d
   ```

   何も表示されない場合やエラーになる場合は、推測で進めずに作業を中断し、作業を依頼した人に伝える。

## すべての変更に適用する決まり

- 対応する環境は、PHP 8.3 以上、Laravel 12〜13、PostgreSQL 16 以上、MySQL 8.4。SQLite はテストだけで使用する。Redis と常駐プロセスに依存しない。
- 部品は既定で無効にし、パッケージを導入・更新しただけでアプリの動作を変えない。変わる場合は、CHANGELOG の「未公開」の冒頭に書く。
- 不具合の修正には、修正前に失敗するテストを含める。
- PHP のテストは `composer update` の後に `vendor/bin/phpunit` で実行する（既定は SQLite のメモリー）。ほかの DB を使用する場合は、名前に `test` か `testing` を区切られた語として含む専用の DB（例: `foundation_test`。`latest` は不可）を使用する。
- 画面の部品のテストは、`composer update` と `npm ci` の後に、`npm test` と `npx playwright test --project=chromium` で実行する。Chromium のテストの前に、`npx playwright install chromium` でブラウザをインストールする。
- 使い方が変わる場合は、`docs/` の説明書と `resources/boost/guidelines/core.blade.php` も更新する。
- 利用者に影響する変更は、CHANGELOG の「未公開」に書く。リリース済みのバージョンの節は変更しない。
- テストと例には架空の値を使用し、ドメインは予約済みのもの（`example.com` など）にする。
- 公開の Issue・PR・コミットに、認証情報、個人情報、非公開の資料やサービスの内容を書かない。脆弱性は [SECURITY.md](SECURITY.md) の方法で報告する。
- PR の本文は [.github/pull_request_template.md](.github/pull_request_template.md) の見出しで書く。
