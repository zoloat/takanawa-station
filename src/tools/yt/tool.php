<?php
// YouTube ツールの「紹介ファイル」。station はこの内容から、設定画面・入力チェック・マニュアル・スキル・APIの仕様書を作る。

return [
    'id' => 'yt',
    'name' => 'YouTube',
    'summary' => 'YouTube のチャンネル・動画・コメントの公開データを取得し、A4 1枚のレポートにまとめます。',
    'triggers' => 'YouTube のチャンネル・動画・コメントの公開データ(チャンネル統計、最新動画の一覧、動画の詳細、コメント)を調べたいとき、YouTube の URL や @handle が与えられたとき',

    'files' => ['lib.php', 'report.php', 'api.php', 'page.php'],
    'handler' => 'yt_api_handle',
    'page' => 'yt_render_page',
    'check_config' => 'yt_check_config',

    // 設定項目(設定ページの入力欄になる)
    'config' => [
        [
            'key' => 'api_key', 'label' => 'YouTube Data API v3 の APIキー', 'type' => 'secret', 'required' => true,
            'pattern' => '/^[A-Za-z0-9_\-]{20,80}$/',
            'pattern_msg' => 'APIキーの形式が正しくありません(英数字・ハイフン・アンダースコアの20〜80文字)。',
            'help' => 'キーはサーバー上の config.php にだけ保存し、画面やブラウザには出しません。取り方はヘルプを見てください。',
        ],
        [
            'key' => 'daily_limit', 'label' => '1日の自前上限(ユニット)', 'type' => 'int', 'default' => 8000, 'min' => 100, 'max' => 9500,
            'help' => 'Google本来の上限は10,000。それより低くしておくと、万一の使いすぎでも枯渇しません(既定 8000)。上限を超えても課金はされず、その日はエラーになるだけです。',
        ],
    ],

    // 自前の1日上限。リセットは Google に合わせて太平洋時間の0時。
    'quota' => ['unit' => 'ユニット', 'reset_tz' => 'America/Los_Angeles', 'hard_max' => 10000, 'default' => 8000],

    // 操作(action)と引数の宣言。q = 対象(チャンネルまたは動画)。
    'actions' => [
        'channel' => [
            'summary' => 'チャンネルの情報と統計',
            'cost' => '1',
            'params' => [
                ['name' => 'q', 'type' => 'string', 'required' => true, 'desc' => 'チャンネルのURL / ID(UC…) / @handle'],
                ['name' => 'thumbnails', 'type' => 'bool', 'default' => false, 'desc' => '1 でサムネイル画像の URL を含める'],
            ],
            'example' => 'action=channel&q=@handle',
        ],
        'videos' => [
            'summary' => '最新の動画の一覧(新しい順)',
            'cost' => '1 + 50件ごとに2',
            'params' => [
                ['name' => 'q', 'type' => 'string', 'required' => true, 'desc' => 'チャンネルのURL / ID(UC…) / @handle'],
                ['name' => 'limit', 'type' => 'int', 'default' => 50, 'min' => 1, 'max' => 500, 'desc' => '件数(既定50・最大500)'],
                ['name' => 'detail', 'type' => 'enum', 'enum' => ['full'], 'desc' => 'full で説明文・タグ・カテゴリ・言語も含める'],
                ['name' => 'thumbnails', 'type' => 'bool', 'default' => false, 'desc' => '1 でサムネイル画像の URL を含める'],
            ],
            'example' => 'action=videos&q=@handle&limit=100',
        ],
        'video' => [
            'summary' => '動画1本の詳細',
            'cost' => '1',
            'params' => [
                ['name' => 'q', 'type' => 'string', 'required' => true, 'desc' => '動画のURL(watch?v= / youtu.be / shorts)または動画ID(11文字)'],
                ['name' => 'thumbnails', 'type' => 'bool', 'default' => false, 'desc' => '1 でサムネイル画像の URL を含める'],
            ],
            'example' => 'action=video&q=https://youtu.be/XXXXXXXXXXX',
        ],
        'comments' => [
            'summary' => '動画のトップレベルのコメント',
            'cost' => '100件ごとに1',
            'params' => [
                ['name' => 'q', 'type' => 'string', 'required' => true, 'desc' => '動画のURLまたは動画ID'],
                ['name' => 'limit', 'type' => 'int', 'default' => 100, 'min' => 1, 'max' => 500, 'desc' => '件数(既定100・最大500)'],
                ['name' => 'order', 'type' => 'enum', 'enum' => ['relevance', 'time'], 'default' => 'relevance', 'desc' => 'relevance=人気順 / time=新しい順'],
            ],
            'example' => 'action=comments&q=https://youtu.be/XXXXXXXXXXX&limit=200&order=time',
        ],
    ],

    // マニュアルへ入れる補足(Markdown)
    'notes' => <<<'MD'
- `q` のチャンネル指定: `@handle` / チャンネルID(`UC…` 24文字) / `https://www.youtube.com/@handle` / `https://www.youtube.com/channel/UC…`(`/c/名前` 形式のカスタムURLは非対応)。
- `q` の動画指定: 動画URL(`watch?v=` / `youtu.be/` / `shorts/` 等)または動画ID(11文字)。
- `data` の中身:
  - `channel`: `id, url, title, handle, description, country, publishedAt, subscribers, subscribersHidden, views, videoCount`
  - `videos`: `channel{id,url,title,handle}, requestedLimit, count, order, videos[]`。各動画: `id, url, title, publishedAt, views, likes, commentCount, durationSeconds`(`detail=full` で `channelId, channelTitle, description, tags, categoryId, language` を追加)
  - `video`: 上記の全項目
  - `comments`: `videoId, requestedLimit, order, count, comments[]`。各コメント: `id, author, authorChannelId, text, likes, publishedAt, updatedAt, replyCount`
- `thumbnails`: `default`(120×90) / `medium`(320×180・16:9) / `high`(480×360) / `standard`(640×480) / `maxres`(1280×720。無い動画もある)の URL と大きさ。画像そのものではなく **URL だけ**が返る。AI が画像を見られるかは環境しだい。
- `null` は「非公開・無効・取得不可」を表す(登録者数の非公開、高評価数の非表示など)。0 とは区別する。
- 上限(`quota`)の単位は YouTube のユニット。サーバーが自前で数えた目安で、同じAPIキーを他で使っているとずれる。
MD,

    // スキルへ入れる分析の注意(Markdown)
    'skill_notes' => <<<'MD'
- `null` は「非公開・無効・取得不可」。0 とは別物として扱う。
- 平均再生数は外れ値に引きずられる。中央値も併記する。
- コメントは「何件・人気順か新しい順か」を明記する。上位100件を全体の意見として扱わない。
- 動画ごとに個別取得しない。詳細が要るなら `videos` に `detail=full` を付ける。
- 動画の長さが 180 秒以下のものは「ショート候補」(API に判別項目がない)。180 秒を超えるものは確実にロング。
MD,

    // このツール固有のエラー(共通のものはマニュアル側にある)
    'errors' => [
        [403, 'comments_disabled', 'その動画はコメントが無効'],
        [404, 'not_found', 'チャンネル/動画が存在しない・非公開'],
        [429, 'google_quota_exceeded', 'YouTube 側の1日の上限。`quota.resetAt` まで待つ'],
        [502, 'upstream_* / api_key_* / api_not_enabled', 'YouTube 側・キー設定の問題。利用者に伝える'],
    ],

    // 人間用ヘルプ(段落の配列。<b> と <code> と <a> だけ使える)
    'help' => [
        '<b>APIキーの取り方</b>: Google Cloud コンソールでプロジェクトを選び、「YouTube Data API v3」を有効にして、「認証情報」から APIキーを作ります。公開データの取得だけなので、OAuth は要りません。',
        '<b>キーの制限をおすすめします</b>: 作ったキーの「API の制限」で「YouTube Data API v3」だけにチェックし、可能ならサーバーのIPも制限してください。漏れても他のAPIに使われません。',
        '<b>料金</b>: YouTube Data API は無料です。1日10,000ユニットまでで、超えても課金はされず、その日はエラーになるだけです。このツールは、それより低い自前上限(既定 8000)で止まります。',
        '<b>人間用ページ</b>: チャンネルのURL・ID・@handle を入れると、A4 1枚のレポートを作ります。保存したレポートは <code>results/yt/</code> に残ります。',
    ],
];
