<?php
// AI向け文書(SKILL.md / MANUAL.md / openapi.json)を、入れてあるツールの宣言から作る。
// 設定ページのボタンから、その場で生成する(ファイルには残さないので、実際の動きとずれない)。

function st_doc_tools(): array
{
    $out = [];
    foreach (st_enabled_ids() as $id) {
        $out[$id] = st_tool($id);
    }
    return $out;
}

function st_doc_param_table(array $actionDef): string
{
    $rows = "| 引数 | 必須 | 型 | 既定 | 内容 |\n|---|---|---|---|---|\n";
    foreach ((array)($actionDef['params'] ?? []) as $p) {
        $type = $p['type'] ?? 'string';
        if ($type === 'enum') {
            $type = implode('/', (array)$p['enum']);
        }
        if (isset($p['max'])) {
            $type .= '(最大' . $p['max'] . ')';
        }
        $def = array_key_exists('default', $p) ? (is_bool($p['default']) ? ($p['default'] ? '1' : '0') : (string)$p['default']) : '-';
        $rows .= '| `' . $p['name'] . '` | ' . (!empty($p['required']) ? '必須' : '任意') . ' | ' . $type . ' | ' . $def . ' | ' . ($p['desc'] ?? '') . " |\n";
    }
    return $rows;
}

function st_doc_tool_section(array $m, string $level): string
{
    $s = $level . ' ' . $m['name'] . " (`tool=" . $m['id'] . "`)\n\n" . $m['summary'] . "\n\n";
    if (!st_tool_configured($m['id'])) {
        $s .= "> このツールはまだ設定されていません。呼ぶと `not_configured`(503)が返ります。\n\n";
    }
    foreach ((array)$m['actions'] as $name => $a) {
        $s .= $level . '# `action=' . $name . '` — ' . $a['summary'] . '(消費: ' . ($a['cost'] ?? '-') . ")\n\n" . st_doc_param_table($a);
        if (!empty($a['example'])) {
            $s .= "\n例: `?tool=" . $m['id'] . '&' . $a['example'] . "`\n";
        }
        $s .= "\n";
    }
    $s .= "`action=quota` は消費0で、このツールの残り上限を返します。\n\n";
    return $s;
}

function st_doc_manual(string $base): string
{
    $api = $base . '/api/';
    $o = "# takanawa-station API マニュアル(AI向け)\n\n"
        . "利用者が自分のサーバーに置いた takanawa-station 経由で、外部サービスの公開データを取得するための手引き。\n"
        . "AI は外部サービスを直接は読めないため、この API を呼んでデータを受け取り、**分析やレポート作成は AI 自身が行う**。\n\n"
        . '- エンドポイント: `' . $api . "`\n- メソッド: GET のみ\n- 返却: JSON(UTF-8)\n- 共通の引数: `tool`(ツール名)と `action`(操作)\n\n"
        . "## 認証\n\n"
        . "トークンを付けて呼ぶ。トークンは利用者から渡される(このマニュアルには書かない)。全ツール共通。\n"
        . "クラウド環境でトークンを「ネットワークシークレット」に登録してある場合は、プロキシが自動でヘッダーを付けるため、呼び出し側でヘッダーを付けなくてよい。\n\n"
        . "| 方法 | 書き方 | 備考 |\n|---|---|---|\n"
        . "| ヘッダー(推奨) | `X-Api-Token: <token>`(同じ意味で `X-Api-Key` / `X-Auth-Token` も可) | **どのサーバーでも届く。** ネットワークシークレットのヘッダー名も、これにするとよい(プレフィックスなし) |\n"
        . "| 標準 | `Authorization: Bearer <token>` | 一部のレンタルサーバーでは、サーバー側で捨てられて、PHP に届かない(その場合は 401 になる) |\n"
        . "| 最終手段 | URL に `&token=<token>` | ヘッダーを付けられないツール用。URL がログに残る |\n\n"
        . "- HTTPS 必須。HTTP は拒否される。\n"
        . "- トークンを間違え続けると、一定時間(15分)アクセスできなくなる。**推測や総当たりはしない。** 401 が返ったら止めて、利用者に確認する。\n"
        . "- トークンを会話の出力やレポートに書き出さない。\n\n"
        . "## MCP(Claude のチャットの「カスタムコネクタ」用)\n\n"
        . '- MCP エンドポイント: `' . $base . "/mcp/`(POST のみ。Streamable HTTP・ステートレス)\n"
        . "- 登録(ロリポップで動作確認済み): サインイン方法は「APIキー」、送り方は「カスタムヘッダー」の `x-api-token`、値はこの station で新しく発行したトークン。`Authorization: Bearer` は、サーバーによっては PHP に届かず 401 になる。`X-Api-Key` / `X-Auth-Token` も受ける。URL の `?token=` は MCP では受けない。トークンはチャットに貼らない。\n"
        . "- 保存した認証情報は claude.ai で再表示できない。変えるときは、コネクタを削除して追加し直す。\n"
        . "- 認証が必要なのは `tools/call` だけ。`initialize` / `ping` / `tools/list` / 通知 / 未対応のメソッドは、トークンなしで答える(データは返さない。失敗回数にも数えない)。\n"
        . "- 注意: コネクタが「接続済み」になっても、トークンが正しいとは限らない(接続の確認は、トークンなしで通るため)。トークンの確認は、`yt_quota` を呼んで行う。\n"
        . "- ツール名は `<ツール名>_<操作>`(例: `yt_channel` `yt_videos` `yt_video` `yt_comments` `yt_quota`)。引数と上限は、この API と同じ。\n"
        . "- 失敗は、結果の `isError` が true になり、本文に `{ok:false, error:{code,message}}` が入る。コードの意味は下の「エラーコード」と同じ。\n\n"
        . "## 共通の操作\n\n"
        . "| 呼び方 | 内容 |\n|---|---|\n"
        . "| `?action=tools` | 入っているツールと、設定済みかどうかの一覧(消費0) |\n"
        . "| `?tool=<名前>&action=quota` | そのツールの残りの上限(消費0) |\n\n"
        . "## 入っているツール\n\n";
    foreach (st_doc_tools() as $m) {
        $o .= st_doc_tool_section($m, '###');
        if (!empty($m['notes'])) {
            $o .= "補足:\n\n" . $m['notes'] . "\n\n";
        }
    }
    if (!st_doc_tools()) {
        $o .= "(まだツールが入っていません)\n\n";
    }
    $o .= "## レスポンス\n\n成功:\n\n```json\n"
        . "{\n  \"ok\": true,\n  \"tool\": \"yt\",\n  \"action\": \"videos\",\n  \"data\": { \"...\": \"action ごとの内容\" },\n"
        . "  \"fetchedAt\": \"2026-12-12T15:00:00+09:00\",\n"
        . "  \"quota\": { \"used\": 120, \"limit\": 8000, \"resetAt\": \"2026-12-13T17:00:00+09:00\", \"unit\": \"ユニット\" }\n}\n```\n\n"
        . "失敗:\n\n```json\n{ \"ok\": false, \"tool\": \"yt\", \"action\": \"videos\", \"error\": { \"code\": \"unauthorized\", \"message\": \"...\" }, \"quota\": { \"...\": \"取得できた場合のみ\" } }\n```\n\n"
        . "## 上限(重要)\n\n"
        . "- `quota` は**サーバーが自前で数えた目安**。外部サービスが残量を返さないため。\n"
        . "- `used` が `limit` に近づいたら、件数を絞るか、取得を止めて利用者に伝える。超えると `local_quota_exceeded`(429)で止まり、`resetAt` まで待つしかない。\n"
        . "- 同じデータを何度も取り直さない。一度取った結果は会話内で使い回す。\n\n"
        . "## エラーコード\n\n| HTTP | code | 意味・対応 |\n|---|---|---|\n"
        . "| 400 | `bad_request` / `unknown_tool` / `unknown_action` / `unsupported_input` | 入力が不正。`tool` `action` や引数を直す |\n"
        . "| 401 | `unauthorized` | トークン無効。**繰り返さず**利用者に確認 |\n"
        . "| 403 | `https_required` | HTTPS で呼ぶ |\n"
        . "| 404 | `tool_not_enabled` | そのツールは入れていない。利用者に伝える |\n"
        . "| 405 | `method_not_allowed` | GET で呼ぶ |\n"
        . "| 429 | `too_many_failures` | 認証失敗が続いた。15分待つ |\n"
        . "| 429 | `local_quota_exceeded` | 自前の上限。`resetAt` まで待つ |\n"
        . "| 503 | `not_configured` | そのツールが未設定。利用者に設定を依頼する |\n"
        . "| 500 | `internal_error` | サーバー側の不具合 |\n";
    $extra = [];
    foreach (st_doc_tools() as $m) {
        foreach ((array)($m['errors'] ?? []) as $e) {
            $extra[] = '| ' . $e[0] . ' | `' . $e[1] . '` | ' . $e[2] . '(' . $m['name'] . ") |\n";
        }
    }
    if ($extra) {
        $o .= implode('', $extra);
    }
    $o .= "\n## 分析・レポート作成のときの考え方\n\n"
        . "- 数値は API の値をそのまま使い、計算した値(平均・中央値・率)は計算式と母数を示す。\n"
        . "- 取得時刻(`fetchedAt`)と、取得範囲(件数・並び順)を、レポートに書く。\n";
    return $o;
}

function st_doc_skill(string $base): string
{
    $api = $base . '/api/';
    $tools = st_doc_tools();
    $names = [];
    $trig = [];
    foreach ($tools as $m) {
        $names[] = $m['name'];
        $trig[] = $m['triggers'];
    }
    $desc = $tools
        ? '利用者が自分のサーバーに置いた takanawa-station の API 経由で、外部サービスの公開データを取得して分析・レポート化する。使えるツール: ' . implode('、', $names) . '。次のようなときに使う: ' . implode(' / ', $trig) . '。'
        : '利用者が自分のサーバーに置いた takanawa-station の API を使う(ツールが未設定)。';
    $o = "---\nname: takanawa-station\ndescription: " . str_replace("\n", ' ', $desc) . "\n---\n\n"
        . "# takanawa-station スキル\n\n"
        . "AI は外部サービスを直接読めない。このスキルは、利用者のサーバーの JSON API を呼んでデータを取得し、分析とレポート化は AI が行うための手順書。\n\n"
        . '- API: `' . $api . "`\n"
        . "- 詳細な仕様: 利用者から渡される `MANUAL.md`\n"
        . "- 認証トークン: ネットワークシークレット(プロキシが自動付与)、または環境変数 `TAKANAWA_TOKEN`\n\n"
        . "## 認証(環境によって2通り)\n\n"
        . "- **クラウド環境(claude.ai のクラウドセッション等):** トークンを環境の「ネットワークシークレット」に登録してある場合、このAPIのホストへのリクエストにプロキシがヘッダーを自動で付ける。この場合は**ヘッダーを付けずに呼ぶ**。環境変数 `TAKANAWA_TOKEN` が空でも、止まらない。登録するヘッダー名は **`X-Api-Token`(プレフィックスなし)** がおすすめ(`Authorization` は、サーバーによっては届かない)。\n"
        . "- **ローカルの Claude Code など:** プロキシが付けない環境では、環境変数 `TAKANAWA_TOKEN` にトークンを設定しておき、ヘッダーを付けて呼ぶ。\n\n"
        . "どちらか分からないときの確かめ方:\n\n"
        . "1. まずヘッダー無しで `action=tools` を呼ぶ(消費0)。`\"ok\":true` なら、そのまま進める。\n"
        . "2. `401`(`unauthorized`)が返ったら、`TAKANAWA_TOKEN` が設定されている場合に限り、ヘッダーを付けて**1回だけ**やり直す(`[ -n \"\$TAKANAWA_TOKEN\" ]` で有無だけ確認し、値は表示しない)。\n"
        . "3. それでも 401、または `TAKANAWA_TOKEN` が無い場合は、**止める**。利用者に「ネットワークシークレットへの登録(ヘッダー名 `X-Api-Token`)、または `TAKANAWA_TOKEN` の設定が必要」と伝える。ネットワークシークレットを `Authorization` で登録していて 401 が続く場合は、サーバーがそのヘッダーを渡していない可能性があるので、`X-Api-Token` に変えるよう伝える。認証失敗を重ねると15分ブロックされるので、繰り返さない。\n\n"
        . "トークンは、出力・ログ・レポートに書かない。トークンをチャット欄に貼らせない。\n\n"
        . "## 呼び方\n\n```\n"
        . "# プロキシがトークンを付ける環境(ヘッダー無し)\n"
        . 'curl -sS -G "' . $api . "\" \\\n  --data-urlencode \"tool=<ツール名>\" \\\n  --data-urlencode \"action=<操作>\" \\\n  --data-urlencode \"q=<対象>\"\n\n"
        . "# 環境変数 TAKANAWA_TOKEN を使う環境(ヘッダー付き。X-Api-Token はどのサーバーでも届く)\n"
        . 'curl -sS -G "' . $api . "\" \\\n  -H \"X-Api-Token: \$TAKANAWA_TOKEN\" \\\n  --data-urlencode \"tool=<ツール名>\" \\\n  --data-urlencode \"action=<操作>\" \\\n  --data-urlencode \"q=<対象>\"\n```\n\n"
        . "## 入っているツール\n\n";
    foreach ($tools as $m) {
        $o .= st_doc_tool_section($m, '###');
        if (!empty($m['skill_notes'])) {
            $o .= "分析の注意:\n\n" . $m['skill_notes'] . "\n\n";
        }
    }
    $o .= "## 進め方\n\n"
        . "1. まず `action=tools` で、使えるツールと設定状況を確認する(消費0)。`configured:false` のツールは使えない。利用者に伝える。\n"
        . "2. 次に、使うツールの `action=quota` で残りを確認する(消費0)。`limit - used` が少ないなら、取得量を絞るか、利用者に確認する。\n"
        . "3. 目的に合う最小の取得をする。同じものを取り直さない。\n"
        . "4. 応答の `ok` を必ず確認する。`ok:false` のときは `error.code` に従う(下記)。\n"
        . "5. 分析・レポートは AI が作る。レポートには**取得時刻(`fetchedAt`)・取得範囲(件数と並び順)**を必ず書く。\n\n"
        . "## エラー時の扱い\n\n"
        . "- `unauthorized`(401): **再試行しない。** 認証失敗が続くと15分ブロックされる。利用者に確認する。\n"
        . "- `not_configured`(503): そのツールが未設定。利用者に設定を依頼する。\n"
        . "- `tool_not_enabled`(404): そのツールは入っていない。\n"
        . "- `local_quota_exceeded`(429): 取得を止め、`quota.resetAt` を伝える。\n"
        . "- `https_required` / `upstream_*` / `api_key_*`: 設定側の問題。利用者に伝える。\n"
        . "- 出力のまとめ方に利用者の指定があればそれを優先する。無ければ、先に結論と主要な数値、次に根拠(表)の順で書く。\n";
    return $o;
}

function st_doc_openapi(string $base): string
{
    $tools = st_doc_tools();
    $toolIds = array_keys($tools);
    $actions = ['tools', 'quota'];
    $params = [];
    foreach ($tools as $m) {
        foreach ((array)$m['actions'] as $an => $a) {
            $actions[] = $an;
            foreach ((array)($a['params'] ?? []) as $p) {
                $n = $p['name'];
                if (!isset($params[$n])) {
                    $params[$n] = ['schema' => ['type' => 'string'], 'desc' => []];
                }
                $t = $p['type'] ?? 'string';
                if ($t === 'int') {
                    $params[$n]['schema'] = ['type' => 'integer'];
                } elseif ($t === 'bool') {
                    $params[$n]['schema'] = ['type' => 'string', 'enum' => ['1', '0']];
                } elseif ($t === 'enum') {
                    $params[$n]['schema'] = ['type' => 'string', 'enum' => array_values(array_unique(array_merge($params[$n]['schema']['enum'] ?? [], (array)$p['enum'])))];
                }
                $params[$n]['desc'][] = $m['id'] . '/' . $an . ': ' . ($p['desc'] ?? '') . (!empty($p['required']) ? '(必須)' : '');
            }
        }
    }
    $plist = [
        ['name' => 'tool', 'in' => 'query', 'required' => false, 'description' => 'ツール名。action が tools 以外のときは必須。', 'schema' => ['type' => 'string', 'enum' => $toolIds ?: ['none']]],
        ['name' => 'action', 'in' => 'query', 'required' => true, 'description' => '操作。tools は入っているツールの一覧、quota は残りの上限(どちらも消費0)。', 'schema' => ['type' => 'string', 'enum' => array_values(array_unique($actions))]],
    ];
    foreach ($params as $n => $p) {
        $plist[] = ['name' => $n, 'in' => 'query', 'required' => false, 'description' => implode("\n", $p['desc']), 'schema' => $p['schema']];
    }
    $doc = [
        'openapi' => '3.1.0',
        'info' => ['title' => 'takanawa-station API', 'version' => ST_VERSION, 'description' => '利用者が自分のサーバーに置いた、外部サービスの公開データ取得用API。トークン認証(全ツール共通)。'],
        'servers' => [['url' => $base]],
        'paths' => ['/api/' => ['get' => [
            'operationId' => 'stationCall',
            'summary' => 'tool と action を指定してデータを取得する',
            'parameters' => $plist,
            'responses' => [
                '200' => ['description' => '成功。{ok:true, tool, action, data, fetchedAt, quota}', 'content' => ['application/json' => ['schema' => ['type' => 'object']]]],
                'default' => ['description' => '失敗。{ok:false, error:{code,message}}', 'content' => ['application/json' => ['schema' => ['type' => 'object']]]],
            ],
            'security' => [['apiKeyAuth' => []], ['bearerAuth' => []]],
        ]]],
        'components' => ['securitySchemes' => [
            'apiKeyAuth' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Api-Token', 'description' => 'どのサーバーでも届く(推奨)。'],
            'bearerAuth' => ['type' => 'http', 'scheme' => 'bearer', 'description' => '一部のサーバーでは、サーバー側で捨てられて届かない。'],
        ]],
    ];
    return json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
}
