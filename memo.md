# station 進捗・決定事項・保留(作業メモ)

2026-12-13 時点。takanawa-station は、シリーズ(YouTube=05、地図=06 など)の上位版。05 の経験を土台に、複数のツールを1か所にまとめる。

## 決定事項

- **構造**: 1リポジトリ+ツールごとにフォルダ(`src/tools/<id>/`)。単体で欲しい人は、そのツールのフォルダのインストーラーを持っていく形にする(単体用インストーラーは未作成)。
- **設置**: インストーラー1個(`install-plain.php` / `install-random8.php` の2版から選ぶ)。ツールはチェックで選ぶ(全ツールのファイルは展開され、有効・無効のフラグだけ切り替える)。ツールごとのキーは、展開後の管理画面で入力する(ウィザード。スキップ可)。
- **管理画面**: フレームなし・1ページ・JavaScript なし。上にタブ(ツール…・設定・ヘルプ)。未設定のツールがあれば、上部に赤バー。
- **フォルダ名**: 画面の選択欄ではなく、**インストーラーを2版に分けた**(なし=`station` / 8文字=`station-xxxxxxxx`)。補助の壁であり、本当の鍵はトークンと Basic認証。6文字は廃止。
- **認証**: トークンは全ツール共通(`tk_` + 48桁の16進、ハッシュのみ保存、AIごとに発行・個別に取り消し)。表示は発行直後の1回だけ。HTTPS でなければ設置を進めない。Basic認証のパスワードは12文字以上。
- **API**: `?tool=<ツール名>&action=<操作>`。`action=tools`(一覧)と `action=quota`(残り)は共通。返事と失敗の両方に `tool` と `action` を入れる。未設定は 503 `not_configured`、入れていないツールは 404 `tool_not_enabled`。
- **文書**: SKILL.md / MANUAL.md / openapi.json は、設定画面のボタンで、入れてあるツールに合わせて**その場で生成**する(ファイルに残さない)。スキルは station 全体で1つ。トークンはファイルに入れない。環境変数名は `TAKANAWA_TOKEN`。
- **入力チェック**: 各ツールが操作ごとの引数(必須/任意・型・既定値・上限)を `tool.php` で宣言し、station が検査する。

## 実装済み(2026-12-13)

- core(設定・ツール登録・自前の上限・トークン・入力チェック・文書の生成・画面)、インストーラー、管理画面、API。
- YT を1つ目のツールとして載せ替え(05 の機能は維持: 人間用レポート・サムネイル・API)。
- 動作確認(モックのYouTube APIで): インストール・更新(設定とレポートを引き継ぎ)・フォルダ名の選択・各ページ・設定ウィザードのスキップ・トークンの発行/取り消し・ツールの有効/無効・未設定時のエラー・Basic認証の変更・文書の生成・API の各 action とエラー。`.htpasswd` は `openssl passwd -apr1` と一致。

## 実サーバーでの確認(2026-12-14・ロリポップ)

- 設置・管理画面・設定・APIの呼び出しまで動いた(`action=tools` / `quota`)。
- **`Authorization` ヘッダーが PHP に届かなかった**(401)。`X-Api-Token` では通った。→ 対応: X-Api-Token を推奨に変更(マニュアル・スキル・openapi・ヘルプ・README)、API は getallheaders でも探す、`api/.htaccess` に `SetEnvIf Authorization` を追加(ロリポップで効くかは未確認。効かなくても X-Api-Token で動く)。
- 次の確認: 本物のYouTubeの取得、`.htaccess` の追加分が効くか。

## MCP の入口(2026-12-14)

- 経緯: クラウド環境の「ネットワークシークレット」はクラウドセッション(Claude Code)でしか効かない。claude.ai のチャットから使うには、MCP をレンタルサーバー側(station)で受けるしかない。
- 追加: `src/mcp/index.php`(Streamable HTTP・ステートレス。POST の JSON-RPC 2.0 に JSON で1回答える。GET は 405。SSE・常駐なし)。メソッド: initialize / notifications/initialized(202) / ping / tools/list / tools/call(バッチ可)。
- ツール名は `<ツール名>_<操作>`(`yt_channel` `yt_videos` `yt_video` `yt_comments` `yt_quota`)。inputSchema は紹介ファイルの params から自動生成。失敗は `isError:true` の結果。
- 共通化: 認証・失敗ブロック・呼び出し・入力検査を `src/core/call.php` に切り出し、API と MCP で共有。**既存 API の出力は変えない**(旧版と新版に同じ19リクエストを送り、差分0を確認。途中で見つけた2件の差は、新版を旧版に合わせて解消)。
- 認証: `X-Api-Token`(推奨)と `Authorization: Bearer` の両方。ロリポップでは Authorization が届かないため、コネクタの「リクエストヘッダー」には X-Api-Token を使う想定。
- 追記(2026-12-14): コネクタ追加画面で「MCPサーバーが見つかりません」になった。トークンなしの initialize に 401 を返していたのが原因と推測し、`initialize` / `notifications/initialized` / `ping` / `tools/list` は認証なしで通すように変更(`tools/call`・不明メソッド・それらを含むバッチは認証必須。認証なしの呼び出しは失敗回数に数えない)。本番で GET は 405・認証なし POST は 401 だったことを確認済み。これで直るかは未確認。
- 通信ログ(2026-12-14): 設定ページの最下部に「通信ログ(直近20件・折りたたみ)」を追加。API と MCP の両方を `data/commlog.json` に記録(時刻・入口・要求・X-Api-Token/Authorization/URLトークンが「あったか」・認証結果・状態・失敗回数・応答の先頭300字・User-Agent・IP)。**トークンの値は記録しない**。サーバーの手前(WAF・Basic認証)で止まった通信は残らない。「ログを消す」ボタンあり。コネクタ追加の失敗原因の切り分け用。
- 切り分けメモ(コネクタ追加が失敗): 本番で認証なしの initialize / initialized / ping / tools/list は 200/202。User-Agent・Origin・Accept を変えても同じ。`/mcp`(スラッシュなし)の POST は 301。応答は0.3〜1秒。原因は未特定。通信ログで、リクエストが届いているかを見る。
- OPTIONS 対応(2026-12-14・仮説): ロリポップのアクセスログが当日分を見られず、本番の `/mcp/` への OPTIONS は Apache が PHP の手前で答える(通信ログに残らない)ことが分かった。ブラウザ発の確認(CORS)かもしれないため、`mcp/.htaccess` で OPTIONS を index.php に回し、`https://claude.ai` / `https://claude.com` の Origin にだけ CORS を許可して、通信ログに Origin も残す。原因かどうかは未確認(本番での `.htaccess` の効きも未確認)。
- 切り分けの結果(2026-12-14・通信ログより): Anthropic 側(User-Agent python-httpx、IPは Anthropic の範囲内と思われる)のリクエストはPHPまで届く。スラッシュなしの URL では、`/mcp` → 301 → `/mcp/` の途中で POST が GET に変わり、GET が 405 になって「見つかりません(ステータス405)」になる(原因は特定)。スラッシュありでは、POST がログに残らず、原因は未特定。
- 対応: ルートの `.htaccess` に `RewriteRule ^mcp$ mcp/index.php [L]` を足し、スラッシュなしでもリダイレクトせずに受ける(本番での効きは未確認)。通信ログに、パス・HTTPのバージョン・Accept・Content-Type・長さを追加(クエリは記録しない)。
- 監査(別の Claude による俯瞰監査・2026-12-14)の指摘3を、Apache 2.4 の実測で確認: 前の対応(ルートの `RewriteRule ^mcp$`)は **効かなかった**(`/mcp` の POST は 301 のまま)。原因は、`mcp/.htaccess` に独自の `RewriteEngine` があると、ルートの規則が引き継がれないことと、mod_dir の 301 が書き換えの後に出ること。実測で効いた構成: ルートに書き換え規則を集約(`^mcp$`、OPTIONS、Authorization の予備経路)し、`mcp/.htaccess` には書き換えを置かず `DirectorySlash Off` を置く。スラッシュあり・なし・OPTIONS・Authorization の受け渡し・Basic認証の免除/保護が、すべて期待どおり。ただしロリポップで `DirectorySlash`(AllowOverride Indexes が必要)が許されるかは未確認。許されないと mcp/ が 500 になる(その行を消せば戻る)。
- 認証ヘッダー(2026-12-14・実測): 本番で、同じトークンが `X-Api-Token` では 200、`Authorization: Bearer` では 401(ロリポップが Authorization を落とす)。監査によると、claude.ai のカスタムヘッダー名は承認制で、承認なしで使える標準名は `authorization` / `x-api-key` / `x-auth-token`(`X-Api-Token` は弾かれる可能性が高い)。→ 対応: `X-Api-Key` と `X-Auth-Token` も受け付ける。「Authorization(プレフィックスなし)」の送り方(`tk_…` だけ)も受ける。MCP では URL の `?token=` を受けない(公式が禁止)。API の `?token=` は従来どおり。
- **動いた構成(2026-12-14・本番ロリポップ + claude.ai のブラウザ)**: コネクタ追加で、サーバーURL → サインイン方法「APIキー」→ 送り方 `Authorization: Bearer` → 「接続済み」。URL の入力時の赤い警告も出なくなった。効いたのは、(1) 認証なしで initialize / tools/list を通すこと、(2) `.htaccess` の更新(ルートに書き換えを集約、`mcp/.htaccess` に `DirectorySlash Off`、Authorization の受け渡し)。以前は同じトークンで `Authorization: Bearer` が 401 だったが、更新後に通ったと思われる(通信ログの「Authorization: あり」で要確認)。
- 未確認: claude.ai のチャットで `yt_quota` / `yt_channel` を実際に呼んだ結果。Claude Code のセッションからは、このコネクタの認証が引き継がれず呼べなかった(別の認証情報のため)。
- 残り(監査の指摘): 認証が必要なのを `tools/call` だけにする(通知・不明メソッドは 202 / -32601)、`MCP-Protocol-Version` の形式検査、許可外 Origin の 403。
- 通信ログからの発見(2026-12-14): (1) 「接続済み」は、認証なしで通す initialize / tools/list だけで成立するので、トークンが通った証拠にならない。本当の証拠は `tools/call` の行。(2) claude.ai は、最初に未知のメソッド `server/discover` を送る。以前の実装はこれに 401 を返し、失敗回数に数えていた(接続のたびに失敗が貯まり、10回で15分ブロックになりかねなかった)。(3) カスタムヘッダー `X-Api-Token` は claude.ai から実際に送られた(承認エラーは出なかった)。「Authorization: Bearer」を選んだ後の接続では、X-Api-Token も Authorization も付いていなかった(Authorization が届いていない疑い)。
- 対応: 認証が必要なのを `tools/call` だけにした。未対応のメソッドは、認証なしで -32601 を返し、失敗回数に数えない。クライアントからの JSON-RPC 応答・通知は 202。
- **MCP が実際に動いた(2026-12-14・本番ロリポップ)**: claude.ai のコネクタを、サインイン方法「APIキー」・送り方 `x-api-token`(カスタムヘッダー)・新しく発行したトークンで追加し直したら、`yt_quota` と `yt_channel` が通り、実データ(@YuzunoTempura: 登録者1,940・動画810本)が返った。Claude Code のクラウドセッションからも、同じコネクタ経由で呼べた。`Authorization: Bearer` は、ロリポップで PHP に届かず(ログで Authorization がずっと「なし」)、tools/call が 401 になる。→ ロリポップでは、カスタムヘッダー `x-api-token` を使う。保存済みの認証情報は再表示できないので、変えるときは、コネクタを削除して追加し直す。
- 新しい `station/`(plain)の1日の上限は、既定の 8000(以前の別の設置先では 5000 に設定していた)。変えたいときは、YT の設定ページで。
- 確認用スクリプト: `notes/curl-check.sh`(claude.ai を触る前に、手元の curl で、MCP 入口の挙動を OK/NG の表で確かめる)。本番(旧版)に流したところ、`server/discover` などの未対応メソッドが 401 になり、サーバーの `mcp/index.php` が `23b4542` より前の版だと分かった。
- 別ノート: ロリポップに MCP を作るときの実装内容と注意点は、[notes/mcp-on-lolipop.md](notes/mcp-on-lolipop.md) にまとめた(症状→原因→対処の表、`.htaccess` の構成、切り分けの道具、未確認の項目)。
- インストーラーは `mcp/.htaccess` も作る(Basic認証の対象外。トークン認証)。
- テスト(ローカル・模擬YouTube API): 各メソッド・全5ツール・引数エラー・上限超過(`local_quota_exceeded`)・認証失敗10回で429・GET 405・不正JSON。
- **未確認**: 本物のロリポップ上での MCP、claude.ai のコネクタ画面での登録(プランや画面の表記)、claude.ai 側のヘッダー設定の挙動。

## 未実装・保留

- 実サーバーでの確認の残り(Basic認証が効くか、実際のYouTube APIでの取得)。
- 設置時の合言葉(任意)。設置直後は、URLを知っていれば誰でも設定を始められる(ファイル名の変更を案内)。
- 認証失敗の回数制限が、Basic認証には無い(強いパスワードで補う)。
- 単体用インストーラー(1ツールだけを展開する版)。
- 05 の残り: ショート判定(3分超=ロング確定、3分以下=候補)、トークン入りスキルのダウンロード(保留)。
- 06(地図: 距離・時間)。方針は別メモ(GitHub に入れない版)にある。
- API の呼び名: `tool` + `action` で実装済み(推奨案のとおり)。見直す場合は、ここに書く。

## 経緯

- 元は、別のリポジトリ(複数プログラムをフォルダで管理しているもの)の `05/`(YouTube)と、その上位版として作った `station/`。2026-12-13 に、このリポジトリへ切り出した。05 の履歴は、元のリポジトリに残っている(ここには引き継いでいない)。

## ライセンス

- 2026-12-13: 公開直後は MIT。商用利用をさせたくないため、PolyForm Noncommercial 1.0.0 に変更(非商用なら使用・改造・再配布が自由)。連絡先はメールを出さず、GitHub の Issues に誘導。
