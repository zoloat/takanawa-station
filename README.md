# takanawa-station

自己展開インストーラを備えたAI用APIサービスゲートウェイツール。

自分のサーバー(PHP・レンタルサーバー可)に置く、**AIのための小さなAPI中継所**。
AIが直接読めない外部サービスのデータを、このサーバーを通して、安全に取得させる。
外部サービスのキーも、トークンも、作者のサーバーには送られない。

- PHP 7.4 以上 / 外部ライブラリなし / DBなし / Apache の `.htaccess`(Basic認証)
- 入口はインストーラー1ファイルだけ。使いたいツールにチェックを入れて展開する
- AI向けは JSON API(トークン認証・全ツール共通)。分析やレポート化はAI側の仕事

## 入っているツール

| ツール | 内容 |
|---|---|
| `yt` | YouTube のチャンネル・動画・コメントの公開データ。A4 1枚のレポートも作れる |

シリーズの規格(設置・認証・APIの形・返事の形・上限・AI向け文書3点)は共通。ツールが増えても、手順は変わらない。

## 設置

インストーラーは、2つの版から**選んで**使う(どちらも `dist/` にある。使うのは1つだけ)。

| ファイル | 展開先のフォルダ名 |
|---|---|
| `install-plain.php` | `station`(そのまま) |
| `install-random8.php` | `station-xxxxxxxx`(ランダムな8文字つき) |

ランダム文字列は、総当たりで管理画面を探されにくくするための**補助の防御策**(本当の鍵は、トークンと Basic認証)。どちらを選んでも、機能は同じ。迷ったら `install-random8.php`。管理画面のURLは、ブックマークしておく。

1. 選んだ版を、設置したいフォルダにアップロードして、**すぐに** `https://…/<ファイル名>` を開く(HTTPS でなければ先に進めない)。アップロード後すぐに開かないと、他人に先に設定される恐れがある。
2. 使いたいツール、Basic認証のID・パスワード(12文字以上)、APIトークンの名前を入力して展開する。
3. 完了画面に**APIトークンが1度だけ表示される。必ず控える**。管理画面のURLも、ブックマークする。
4. 管理画面を開き(Basic認証)、選んだツールの設定ページで外部サービスのキーなどを入れる。後回し(スキップ)もでき、その間は画面上部に赤いバーが出て、AIから呼ぶと `not_configured` が返る。
5. 「設定」タブの「AI連携用ファイル」から、`SKILL.md` / `MANUAL.md` / `openapi.json` をダウンロードして、AIに渡す。

設置後は、管理画面の「設定」で、ツールの追加・外し、キーの変更、トークンの発行・取り消し、Basic認証の変更ができる。`install.php` の再実行が要るのは、station 本体の更新のときだけ(設定とレポートは引き継ぐ)。

## API

`GET https://…/station-xxxxxxxx/api/?tool=<ツール名>&action=<操作>&<引数>`

| 呼び方 | 内容 |
|---|---|
| `?action=tools` | 入っているツールと、設定済みかどうか(消費0) |
| `?tool=<名前>&action=quota` | そのツールの残りの上限(消費0) |
| `?tool=<名前>&action=<操作>&...` | 各ツールの操作。引数は MANUAL.md を参照 |

- 認証: `Authorization: Bearer <token>`(予備: `X-Api-Token` / `?token=`)。HTTPS 必須。全ツール共通のトークン。
- 返事: `{ok, tool, action, data, fetchedAt, quota:{used,limit,resetAt,unit}}`。失敗は `{ok:false, tool, action, error:{code,message}}`。
- 未設定のツール: 503 `not_configured` / 入れていないツール: 404 `tool_not_enabled`。

## 構成

```
station/
  build.php             src/ と installer.tpl.php から dist/install.php を作る
  installer.tpl.php     インストーラーの雛形
  src/
    index.php           管理画面(ツールのタブ / 設定 / ヘルプ)
    api/index.php       AI向けAPIの入口(認証・振り分け・入力チェック)
    core/               共通部品(設定・ツール登録・自前上限・トークン・入力チェック・文書の生成・画面)
    tools/<id>/         ツール1つ分(tool.php が「紹介ファイル」)
```

## ツールの足し方(規格)

`src/tools/<id>/` に、次を置く。

- `tool.php`: 紹介ファイル。名前・説明・設定項目・自前上限の考え方・**操作と引数の宣言**(必須/任意・型・既定値・上限)・補足文・ヘルプを返す。
- 処理(`handler` で指す関数)と、人間用ページ(`page` で指す関数)。

station は、この宣言から、設定画面の入力欄、入力チェック、MANUAL.md、SKILL.md、openapi.json を作る。マニュアルと実際の動きがずれない。出力の見せ方(A4レポートなど)だけが、ツール専用。

## 開発

```
php build.php        # dist/install-plain.php と dist/install-random8.php を作り直す(src/ を変えたら必ず実行)
```

## 注意

- 管理画面は `.htaccess` の Basic認証で守る。`.htaccess` が効かないサーバーでは、認証の入力画面が出ない。
- フォルダ名のランダム文字列(`install-random8.php`)は「補助の壁」で、本当の鍵はトークンと Basic認証。
- トークンをチャットや GitHub に貼らない。漏れたら、設定画面で取り消して発行し直す。
