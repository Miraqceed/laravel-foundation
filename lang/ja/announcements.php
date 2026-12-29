<?php

// お知らせ（Miraqceed\Foundation\Announcements）の文言。アプリは lang/vendor/foundation/ja/announcements.php で替えられる
return [
    // 画面の部品の文言（API の labels で部品に渡す）
    'labels' => [
        'bell' => 'お知らせ',
        'unread' => '未読 :count 件',
        // 未読があるときのベルのボタンの名前（読み上げ）
        'bell_unread' => 'お知らせ（未読 :count 件）',
        'empty' => 'お知らせはありません',
        'close' => '「:title」を閉じる',
        'important' => '重要',
        'more' => '詳しく',
        'new_tab' => '（別のタブで開きます）',
        'banner' => '重要なお知らせ',
    ],
    // 利用者に出す日付（開始の日）の形（PHP の date の形）
    'date_format' => 'Y年n月j日',
    // 運営が書く画面
    'admin' => [
        'title' => 'お知らせ',
        'new' => '新しいお知らせ',
        'edit' => 'お知らせを編集',
        'preview' => 'プレビュー',
        'delete_title' => 'お知らせを削除',
        'empty' => 'お知らせはまだありません',
        'columns' => [
            'title' => '題名',
            'important' => '重要',
            'state' => '状態',
            'period' => '期間',
            'reads' => '既読の人数',
            'actions' => '操作',
        ],
        'states' => [
            'draft' => '下書き',
            'scheduled' => '公開予定',
            'live' => '公開中',
            'ended' => '終了',
        ],
        'reads_count' => ':count人',
        'fields' => [
            'title' => '題名',
            'body' => '本文',
            'important' => '重要なお知らせ（画面の上の帯にも出す）',
            'starts_at' => '開始',
            'ends_at' => '終了',
        ],
        'timezone_note' => '日時は :timezone の時刻で入力します。',
        'body_help' => '改行はそのまま改行になります。リンクは [文字](https://…) と書くか、https://… をそのまま書きます（https:// で始まる URL か、/ で始まるこのサイトの道だけ）。',
        'save_draft' => '下書きで保存',
        'publish' => '公開する',
        'show_preview' => 'プレビューを見る',
        'edit_link' => '編集',
        'end_now' => '今すぐ終える',
        'delete' => '削除',
        'delete_confirm' => '「:title」を削除します。既読の記録も消えます。元に戻せません。',
        'delete_button' => '削除する',
        'back' => '一覧へ戻る',
        // 運営の画面の一番上の、アプリの管理画面へ戻る帯（設定 admin.back_label で替えられる）と、その帯の nav の名前（読み上げ）
        'back_to_app' => '管理画面へ戻る',
        'app_nav' => '管理画面',
        'preview_note' => 'まだ保存していません。利用者の画面での見え方です。',
        'preview_banner' => '重要な帯',
        'preview_item' => 'ベルの一覧の1件',
        'saved' => '保存しました。',
        'ended' => '終了しました。',
        'deleted' => '削除しました。',
        'errors' => '入力を確認してください。',
    ],
    // 入力の誤りの文
    'validation' => [
        'title_required' => '題名を入力してください。',
        'title_max' => '題名は100字までにしてください。',
        'too_long' => '本文は1,000字までにしてください。',
        'too_many_links' => 'リンクは5つまでにしてください。',
        'bad_link' => '本文のリンクの URL は、https:// で始まる URL か、/ で始まるこのサイトの道にしてください。',
        'starts_at' => '開始の日時を入力してください。',
        'ends_at' => '終了の日時を入力してください。',
        'ends_after' => '終了は開始より後にしてください。',
        'status' => '下書きか公開かを選んでください。',
        'missing_time' => 'この日時は、夏時間の切り替えのため設定の時間帯にありません。別の時刻にしてください。',
    ],
];
