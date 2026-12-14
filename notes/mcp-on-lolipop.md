# ロリポップ(レンタルサーバー)に MCP を作る: 残置ハーケン

> **これは正解の手順書ではなく、通った道に残した目印です。**
> もっと良い方法や、正しい方法は、別にあると思います。同じところでつまずいた人が、「ここでこけた人がいる」「この症状はこれが原因だった」と分かるように、実際に通った道と、そこで見つけた穴を、そのまま残します。
> 書いてあることは、2026-12-14 に、ある1つの環境で実測した結果です。環境が違えば、結果も違うはずです(特に、`Authorization` の扱い、ヘッダー名の承認、サーバーの設定の許可範囲)。鵜呑みにせず、自分の環境で、確かめてください。

claude.ai の「カスタムコネクタ」から、自分のレンタルサーバー上の PHP を MCP サーバーとして使うための記録。
本番で動くところまで確認した内容(実測)と、推測で書いた部分を、分けて書く。

- 動作確認の環境: ロリポップ(共用サーバー・PHP・Apache)、claude.ai(ブラウザ)、Claude Code のクラウドセッション。
- 非公開の情報(ドメイン・フォルダ名・トークン)は、ここには書かない。

---

## 1. 全体の形

```
claude.ai(Anthropic のクラウド)
   │  HTTPS で POST(JSON-RPC 2.0)
   ▼
 …/station/mcp/   ← 入口。PHP 1枚(mcp/index.php)
   │  共通部品(core/call.php): 認証・失敗ブロック・呼び出し・入力検査
   ▼
 ツール(tools/<id>/)  → 外部サービス(YouTube など)
```

- 接続元は、利用者のブラウザではなく、**Anthropic のクラウド**。ログに残った接続元は `160.79.104.0/21` の範囲(公式に公開されている範囲)で、User-Agent は `python-httpx/…`(URLの確認)と `Claude-User`(本番の接続)。
- トランスポートは Streamable HTTP の、ステートレスな使い方。**POST の JSON に、JSON で1回答えるだけ**(SSE・常駐プロセス・セッションなし)。GET は 405。
- ツール名は `<ツール名>_<操作>`(例: `yt_channel`)。入力の型(`inputSchema`)は、各ツールの宣言(`tool.php` の params)から自動で作る。
- 既存の JSON API(`api/`)と、認証・上限・入力検査を共有する(`core/call.php`)。API の出力は変えない。

## 2. 認証の規則(ここがいちばん大事)

| メソッド | 認証 | 理由 |
|---|---|---|
| `tools/call` | **必要** | データを返す唯一の入口 |
| `initialize` / `ping` / `tools/list` | 不要 | 接続の確認が、トークンなしで来る。返すのはツール名と引数の形だけ |
| 通知(`notifications/*`)・クライアントからの応答 | 不要(202・本文なし) | 仕様どおり |
| 未対応のメソッド(例: `server/discover`) | 不要(-32601 を返す) | 401 にすると、後述の「サインインし直して」の道に入る |

- 認証なしで通した呼び出しは、**失敗回数に数えない**(数えると、claude.ai の事前の確認だけで、失敗が貯まる)。
- トークンの受け取り方(上から順に探す): `X-Api-Token` → `X-Api-Key` → `X-Auth-Token` → `Authorization: Bearer <token>` → `Authorization: <token>`(プレフィックスなし)。
- **MCP では、URL の `?token=` を受けない**(URL にトークンが残る。公式も禁止)。既存の API は、従来どおり受ける。
- トークンの保存は、元に戻せない形(SHA-256)のみ。発行時にしか値を見られない。
- 失敗の制限: 認証の失敗が10回続くと、15分間ブロック(接続元IPごと)。成功すると、記録は消える。

## 3. ロリポップで実測した事実

| 事実 | 確かめ方 | 結果 |
|---|---|---|
| `Authorization` ヘッダーが PHP に届かない | 同じトークンで、`X-Api-Token` は 200、`Authorization: Bearer` は 401 | **届かない**。`.htaccess` の `SetEnvIf` や、書き換えでの受け渡しを入れたうえで、通信ログの Authorization の列は、ずっと「なし」だった(ローカルの Apache では、同じ設定で届く) |
| `X-Api-Token` ヘッダーは届く | 同上 | 届く。claude.ai の「カスタムヘッダー」からも、実際に届いた |
| WAF | 管理画面の WAF 設定 | この環境では「無効」だった。原因ではなかった |
| 海外からのアクセス | クラウド環境から、ヘッダーを変えて確認 | 通る(全面的な遮断はない) |
| アクセスログ | ロリポップの管理画面 | **当日分は見られない**(前日以前)。当日の切り分けには使えない |
| `/mcp`(末尾スラッシュなし) | POST を送る | 初期状態では **301 で `/mcp/` へ飛ばされる**(→ 4章) |

## 4. 落とし穴と、症状から原因へ

| 症状(claude.ai の画面) | 原因 | 対応 |
|---|---|---|
| URL を入れた時点で、赤字「MCP サーバーが見つかりません」 | (a) 認証なしの `initialize` に、401 を返していた。(b) 末尾スラッシュなしの URL で、301 → POST が GET に変わる → GET が 405 | (a) `initialize` などを認証なしで通す。(b) 次の「スラッシュなし」の対応 |
| 「接続済み」なのに、ツールを呼ぶと「サインインし直してください」 | `tools/call` が 401。claude.ai は、401 を「OAuth のサインインが必要」の合図として扱う。画面の文言からは、トークン違いか、ヘッダーが届いていないかを区別できない | **通信ログを見る**(ヘッダーの「あり/なし」と、認証の結果) |
| 「接続済み」だが、トークンは間違っている | 接続の確認(`initialize` / `tools/list`)は、トークンなしで通る設計 | **「接続済み」は、トークンが正しい証拠にならない。** `yt_quota` を呼んで確かめる |
| `Authorization: Bearer` を選ぶと、ずっと 401 | ロリポップが、`Authorization` を捨てる | 送り方を、カスタムヘッダー `x-api-token` にする |
| 接続のたびに、失敗回数が増える | claude.ai が最初に送る `server/discover`(未知のメソッド)に、401 を返して、失敗に数えていた | 未対応のメソッドは、認証なしで -32601。失敗に数えない |

### スラッシュなし(`/mcp`)を受ける

POST が 301 で GET に変わるのを防ぐ。**書き換え規則だけでは、効かない**(Apache 2.4 で実測。mod_dir の 301 が、書き換えの後に出る)。効いた構成:

- ルートの `.htaccess`(Basic 認証をかけている側)に、書き換え規則を**集約**する。
  ```
  <IfModule mod_rewrite.c>
    RewriteEngine On
    RewriteRule ^mcp$ mcp/index.php [L]
    RewriteCond %{REQUEST_METHOD} OPTIONS
    RewriteRule ^mcp/$ mcp/index.php [L]
    RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]
  </IfModule>
  ```
- `mcp/.htaccess` には、**書き換え(`RewriteEngine`)を置かない**(置くと、ルートの規則が引き継がれない)。代わりに `DirectorySlash Off` を置く。
  ```
  # Basic 認証の対象外にする(トークン認証)。Apache の設定では、行末にコメントは書けない
  <IfModule mod_authz_core.c>
    Require all granted
  </IfModule>
  Options -Indexes
  <IfModule mod_setenvif.c>
    SetEnvIf Authorization "(.+)" HTTP_AUTHORIZATION=$1
  </IfModule>
  DirectorySlash Off
  ```
- 本番(ロリポップ)で、スラッシュなしの URL でも「接続済み」になった。`DirectorySlash` は、500 にならずに使えた。
- **注意**: `DirectorySlash` は `AllowOverride Indexes` が要る。許されないサーバーでは、`mcp/` が 500 になる(その行を消せば戻る)。

### 他のメソッドを足すとき

- 認証が必要なのは `tools/call` だけ、という前提を崩さない。新しい「データを返す」メソッドを足すなら、`MCP_AUTH_METHODS` に入れる。
- 返すエラー: ツールの失敗は、HTTP 200 の `isError: true`(本文に `{ok:false, error:{code,message}}`)。未対応は JSON-RPC の -32601。トークン不正は、HTTP 401 + JSON-RPC エラー -32001。

## 5. claude.ai 側の登録(コネクタ追加)

- **サーバーURL**: MCP の入口(末尾の `/` は、あってもなくても可)。
- **サインイン方法**: 「APIキー」。
- **送り方**: 「カスタムヘッダー」の `x-api-token`。値は、その station で新しく発行したトークン。トークンは、チャットに貼らず、この欄にだけ入れる。
- 承認エラーは出なかった(この環境では)。カスタムヘッダー名が承認制になる場合に備えて、標準的な名前(`X-Api-Key` / `X-Auth-Token`)も受け付けている。
- **保存した認証情報は、再表示できない。** 変えるときは、コネクタを削除して追加し直す。トークンは、パスワード管理ツールに控える。
- 新しいトークンで設定し直したあと、Claude Code のクラウドセッションからも、同じコネクタを呼べた。

## 6. 切り分けの道具

- **通信ログ**(管理画面の設定ページの最下部。直近20件・折りたたみ): 時刻・入口・要求(メソッド名)・`X-Api-Token` / `Authorization` が「あったか」・認証の結果・状態・失敗回数・応答の先頭・要求の形(パス・Accept・Content-Type)・User-Agent・IP・Origin。**トークンの値と、URL のクエリは記録しない。**
  - サーバーの手前(WAF・Basic 認証・Apache の 301 など)で止まった通信は、PHP に届かないので残らない。「届いているはずなのに無い」こと自体が手がかり。
- **ローカルの Apache で `.htaccess` を試す**: `.htaccess` の挙動は、PHP の内蔵サーバー(`php -S`)では再現できない。`apt install apache2` で入れて、PHP の代わりに、受けたメソッドと環境変数を表示するだけの CGI を置くと、書き換え・リダイレクト・Basic 認証・`Authorization` の受け渡しを、実測できる。`LogLevel rewrite:trace3` で、書き換えの過程が見える。
- **最低限の動作確認**(本番に対して。トークンは、手元の変数から渡し、画面に出さない):
  1. 認証なしの `initialize` → 200。
  2. GET → 405。
  3. スラッシュなしの POST → 301 にならず 200。
  4. 認証なしの `tools/call` → 401。
  5. `x-api-token` ヘッダー付きの `tools/call`(`yt_quota`)→ 200。

## 6.5. claude.ai を触る前に、手元の curl で確かめる(いちばん楽だった)

> 所感: **コネクタの設定を、いちいち触って試すのは、とても大変だった。** コネクタは編集できず、削除して作り直しになる。認証情報は、再表示できない。試している間は、チャット画面も、見えなくなる。
> サーバーに、手元から curl で、claude.ai と同じ順番のリクエストを送って、応答を一覧で見るほうが、はるかに早い。claude.ai の登録は、**curl が全部通ってから、1回だけ**にする。

claude.ai が実際に送ってきた順番(通信ログより): `server/discover`(未知のメソッド)→ `initialize` → `notifications/initialized` → `tools/list` → ツールを呼ぶとき `tools/call`。これを、そのまま真似する。

**そのまま実行できるスクリプトを置いた: [`curl-check.sh`](curl-check.sh)**(`bash notes/curl-check.sh https://<自分のホスト>/<パス>/station/mcp`)。下の手書きの例と同じ確認を、OK / NG の表で出す。トークンは、聞かれたら入力する(表示されない。画面にも、履歴にも、プロセス一覧にも出ない)。空のままなら、認証つきの確認を飛ばす。わざと認証に失敗させるのは、1回だけ。以下は、同じ内容を手で打つ場合。

トークンは、画面にも履歴にも出さない(変数に入れて、渡すだけ)。認証の失敗は、10回で15分ブロックになるので、間違ったトークンでの試行は、少なめにする。

**bash(Linux / Mac / WSL)**

```bash
URL='https://<自分のホスト>/<パス>/station/mcp'   # 自分のURLに替える
read -rs TK; echo                                    # トークンを入力(表示されない)
call(){ printf '%-34s' "$1"; shift; curl -s -o /tmp/r.txt -w '%{http_code}  ' -X POST -H 'Content-Type: application/json' "$@" "$URL"; head -c 90 /tmp/r.txt; echo; }

call 'discover(認証なし→-32601のはず)' -d '{"jsonrpc":"2.0","id":1,"method":"server/discover"}'
call 'initialize(認証なし→200)'        -d '{"jsonrpc":"2.0","id":2,"method":"initialize","params":{"protocolVersion":"2025-06-18"}}'
call 'tools/list(認証なし→200)'        -d '{"jsonrpc":"2.0","id":3,"method":"tools/list"}'
CALL='{"jsonrpc":"2.0","id":4,"method":"tools/call","params":{"name":"yt_quota","arguments":{}}}'
call 'tools/call トークンなし(→401)'   -d "$CALL"
call 'tools/call x-api-token(→200)'    -H "x-api-token: $TK" -d "$CALL"
call 'tools/call Authorization Bearer' -H "Authorization: Bearer $TK" -d "$CALL"
curl -s -o /dev/null -w 'GET(→405): %{http_code}\n' "$URL"
curl -s -o /dev/null -w 'スラッシュなしPOST(→200・301ならNG): %{http_code}\n' -X POST -d '{}' "${URL%/}"
```

**PowerShell(Windows)**: 同じ内容を、次の形で送る。`-MaximumRedirection 0` を付けると、301 のときに「オブジェクトの現在の状態に問題があるため、操作は有効ではありません」というエラーになる(= **リダイレクトされている**、という意味)。

```powershell
function T($label, $u, $h, $b) {
  try { $r = Invoke-WebRequest -Uri $u -Method Post -ContentType 'application/json' -Headers $h -Body $b -MaximumRedirection 0 -UseBasicParsing -ErrorAction Stop; "$label : $($r.StatusCode)" }
  catch { if ($_.Exception.Response) { "$label : $([int]$_.Exception.Response.StatusCode)" } else { "$label : エラー $($_.Exception.Message)" } }
}
```

**見方(実測で、この表のとおりだった)**

| 結果 | 意味 |
|---|---|
| `x-api-token` は 200 なのに、`Authorization: Bearer` は 401 | サーバーが `Authorization` を捨てている。claude.ai では、カスタムヘッダーを選ぶ |
| どちらも 401 | トークンの値が違う(古い・取り消し済み・貼り間違い) |
| スラッシュなしが 301(PowerShell ではエラー) | `DirectorySlash` と書き換えの設定が効いていない(4章) |
| 認証なしの `initialize` が 401 | 認証なしで通す設計が入っていない |
| 全部 200 / 想定どおりなのに、claude.ai が失敗する | サーバーの外(claude.ai 側・ヘッダー名の承認・プラン)を疑う。管理画面の通信ログを見る |

通信ログは、curl でも記録される。**自分の curl の行が、ログに出ていれば、そのサーバーまでは届いている**ことの確認にもなる(その後に claude.ai の行が出なければ、claude.ai が送っていない)。

## 7. 試していない、別の道

通った道は1本だけで、他にも道はあるはず。ただし、どれも**試していない**ので、期待の書き方をしておく。

- **OAuth を実装する**(DCR・PKCE・メタデータの配信)。claude.ai が本来想定している認証。ヘッダーの落ち方や、ヘッダー名の承認制に左右されない可能性がある。規模は大きい。
- **`Authorization` が届くサーバーなら、`Authorization: Bearer` で足りる**。この道は、標準の送り方のはず。ロリポップでは、届かなかっただけ。
- **別のカスタムヘッダー名**(`X-Api-Key` / `X-Auth-Token`)。承認制の場合に備えて受け付けるようにしてあるが、実際に使った結果は、まだ無い。
- **認証をURLの推測しにくさに頼る**。安全性が下がるので、おすすめしない。
- **claude.ai を使わず、ヘッダーを自分で付けられるクライアント(Claude Code など)だけで使う**。

## 8. 未確認・残り

- MCP の `MCP-Protocol-Version` ヘッダーの形式検査と、許可外の Origin の拒否(仕様の MUST。実害は小さいので、後回しにした)。
- `tools/call` の認証失敗を、401 ではなく、200 のエラー結果で返す案(claude.ai が「サインインし直して」と出さず、原因をそのまま表示できる)。
- 他の Anthropic 側のクライアント(Claude Desktop など)での動作。
- カスタムヘッダー名の承認制が、利用者の組織・プランによって違うか。
