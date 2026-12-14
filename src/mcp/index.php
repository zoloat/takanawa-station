<?php
// MCP(Model Context Protocol)の入口。claude.ai の「カスタムコネクタ」から使う。
// Streamable HTTP・ステートレス: POST の JSON-RPC 2.0 に JSON で1回答える(SSE・常駐なし)。GET は 405。
// 認証・上限・入力検査は API と同じ部品(core/call.php)を使う。
// 認証: コネクタの「APIキー」の送り方で設定する。ヘッダーは X-Api-Token / X-Api-Key / X-Auth-Token / Authorization: Bearer のいずれか。URL の ?token= は受けない。
// 認証が必要なのは tools/call だけ。initialize / ping / tools/list / 通知 / 未対応のメソッド(claude.ai が最初に送る server/discover など)は、
// トークンなしで答える(ツール名と引数の形が分かるだけで、データは返さない)。認証なしで通した呼び出しは、失敗回数に数えない。

require dirname(__DIR__) . '/core/core.php';
require dirname(__DIR__) . '/core/call.php';

@set_time_limit(90);
st_comm_begin('mcp');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
// CORS は意図的に許可しない

const MCP_VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];
const MCP_MAX_BODY = 1048576; // 1MB
// ブラウザ(claude.ai の画面)から直接確認されることがあるため、この Origin に限って CORS を許可する。他は許可しない
const MCP_CORS_ORIGINS = ['https://claude.ai', 'https://claude.com'];

function mcp_cors(): bool
{
    $o = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($o === '' || !in_array($o, MCP_CORS_ORIGINS, true)) {
        return false;
    }
    header('Access-Control-Allow-Origin: ' . $o);
    header('Vary: Origin');
    return true;
}
/** 認証が必要なメソッド。これ以外(initialize・ping・tools/list・通知・未対応のメソッドなど)は、認証なしで答える */
const MCP_AUTH_METHODS = ['tools/call'];

/** メッセージ(またはバッチ)に、認証が必要なメソッドが含まれるか */
function mcp_needs_auth(array $msgs): bool
{
    foreach ($msgs as $m) {
        if (is_array($m) && isset($m['method']) && is_string($m['method']) && in_array($m['method'], MCP_AUTH_METHODS, true)) {
            return true;
        }
    }
    return false;
}

function mcp_send($body, int $http = 200): void
{
    http_response_code($http);
    $j = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    st_comm_end($http, (string)$j);
    echo $j;
    exit;
}

/** ログ用の要約: メソッド名(tools/call は呼んだツール名つき)。引数の中身は記録しない */
function mcp_describe(array $msgs): string
{
    $o = [];
    foreach (array_slice($msgs, 0, 5) as $m) {
        $x = is_array($m) && isset($m['method']) && is_string($m['method']) ? substr($m['method'], 0, 40) : '?';
        if ($x === 'tools/call' && isset($m['params']['name']) && is_string($m['params']['name'])) {
            $x .= ' ' . substr($m['params']['name'], 0, 40);
        }
        $o[] = $x;
    }
    return implode(', ', $o);
}

function mcp_rpc_error($id, int $code, string $message, ?array $data = null): array
{
    $e = ['code' => $code, 'message' => $message];
    if ($data !== null) {
        $e['data'] = $data;
    }
    return ['jsonrpc' => '2.0', 'id' => $id, 'error' => $e];
}

/** 引数1個分の JSON Schema */
function mcp_param_schema(array $p): array
{
    $s = [];
    switch ($p['type'] ?? 'string') {
        case 'int':
            $s['type'] = 'integer';
            $s['minimum'] = (int)($p['min'] ?? 1);
            if (isset($p['max'])) {
                $s['maximum'] = (int)$p['max'];
            }
            break;
        case 'bool':
            $s['type'] = 'boolean';
            break;
        case 'enum':
            $s['type'] = 'string';
            $s['enum'] = array_values((array)$p['enum']);
            break;
        default:
            $s['type'] = 'string';
            $s['maxLength'] = (int)($p['max'] ?? 300);
    }
    if (!empty($p['desc'])) {
        $s['description'] = (string)$p['desc'];
    }
    if (array_key_exists('default', $p)) {
        $s['default'] = $p['default'];
    }
    return $s;
}

/** 公開するツール一覧。名前 => [tool, action, 定義]。入れてあって有効なツールだけ。 */
function mcp_catalog(): array
{
    $cat = [];
    foreach (st_tools() as $id => $m) {
        if (!st_tool_enabled($id)) {
            continue;
        }
        foreach ((array)$m['actions'] as $action => $def) {
            $cat[$id . '_' . $action] = ['tool' => $id, 'action' => $action, 'def' => $def, 'm' => $m];
        }
        $cat[$id . '_quota'] = [
            'tool' => $id, 'action' => 'quota', 'm' => $m,
            'def' => ['summary' => '残りの上限(自前で数えた目安)を確認する', 'cost' => '0', 'params' => []],
        ];
    }
    return $cat;
}

function mcp_tools_list(): array
{
    $out = [];
    foreach (mcp_catalog() as $name => $c) {
        $props = [];
        $req = [];
        foreach ((array)($c['def']['params'] ?? []) as $p) {
            $props[$p['name']] = mcp_param_schema($p);
            if (!empty($p['required'])) {
                $req[] = $p['name'];
            }
        }
        $schema = ['type' => 'object', 'properties' => (object)$props, 'additionalProperties' => false];
        if ($req) {
            $schema['required'] = $req;
        }
        $desc = '[' . $c['m']['name'] . '] ' . $c['def']['summary'];
        if (isset($c['def']['cost'])) {
            $desc .= '(消費の目安: ' . $c['def']['cost'] . ')';
        }
        $out[] = [
            'name' => $name,
            'title' => $c['m']['name'] . ': ' . $c['action'],
            'description' => $desc,
            'inputSchema' => $schema,
            'annotations' => ['readOnlyHint' => true, 'destructiveHint' => false, 'openWorldHint' => true],
        ];
    }
    return $out;
}

/** tools/call の本体。結果は MCP の「ツール実行結果」(失敗も isError で返す) */
function mcp_tool_call(string $name, array $args): array
{
    $c = mcp_catalog()[$name];
    $src = [];
    foreach ($args as $k => $v) {
        if (is_bool($v)) {
            $src[$k] = $v ? '1' : '0';
        } elseif (is_int($v) || is_float($v)) {
            $src[$k] = (string)$v;
        } elseif (is_string($v)) {
            $src[$k] = $v;
        }
    }
    $body = ['ok' => true, 'tool' => $c['tool'], 'action' => $c['action']];
    $isError = false;
    try {
        $r = st_call($c['tool'], $c['action'], $src);
        if ($r['data'] !== null) {
            $body['data'] = $r['data'];
        }
        $body['fetchedAt'] = date('c');
        $body['quota'] = $r['quota'];
    } catch (StException $e) {
        $isError = true;
        $pre = in_array($e->errCode, ['unknown_tool', 'tool_not_enabled', 'not_configured', 'unknown_action'], true);
        $body = ['ok' => false, 'tool' => $c['tool'], 'action' => $c['action'], 'error' => ['code' => $e->errCode, 'message' => $e->getMessage()]];
        $q = $pre ? null : st_quota_or_null($c['tool']);
        if ($q !== null) {
            $body['quota'] = $q;
        }
    } catch (Throwable $e) {
        $isError = true;
        $body = ['ok' => false, 'tool' => $c['tool'], 'action' => $c['action'], 'error' => ['code' => 'internal_error', 'message' => '予期しないエラーが発生しました。']];
    }
    $text = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    return ['content' => [['type' => 'text', 'text' => $text]], 'isError' => $isError];
}

/** 1件のメッセージを処理する。返事が要らない(通知)ときは null */
function mcp_handle($msg): ?array
{
    if (is_array($msg) && !isset($msg['method']) && (array_key_exists('result', $msg) || array_key_exists('error', $msg)) && isset($msg['id'])) {
        return null; // クライアントからの応答。受け取るだけ(202)
    }
    if (!is_array($msg) || ($msg['jsonrpc'] ?? '') !== '2.0' || !isset($msg['method']) || !is_string($msg['method'])
        || (isset($msg['params']) && !is_array($msg['params']))) {
        $id = is_array($msg) && isset($msg['id']) && (is_int($msg['id']) || is_string($msg['id'])) ? $msg['id'] : null;
        return mcp_rpc_error($id, -32600, 'Invalid Request');
    }
    $isNotification = !array_key_exists('id', $msg);
    $id = $msg['id'] ?? null;
    if (!$isNotification && !is_int($id) && !is_string($id)) {
        return mcp_rpc_error(null, -32600, 'Invalid Request');
    }
    $method = $msg['method'];
    $params = $msg['params'] ?? [];

    if ($isNotification) {
        return null; // notifications/initialized など。何もしない
    }
    switch ($method) {
        case 'initialize':
            $want = isset($params['protocolVersion']) && is_string($params['protocolVersion']) ? $params['protocolVersion'] : '';
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => [
                'protocolVersion' => in_array($want, MCP_VERSIONS, true) ? $want : MCP_VERSIONS[0],
                'capabilities' => ['tools' => ['listChanged' => false]],
                'serverInfo' => ['name' => 'takanawa-station', 'version' => ST_VERSION],
                'instructions' => '外部サービスの公開データを取得する読み取り専用のツール群。データは取得するだけで、分析や要約は呼び出し側が行う。'
                    . '各ツールの結果の quota は、自前で数えた1日の上限の目安。近づいたら件数を絞るか、取得を止めて利用者に伝える。同じデータを何度も取り直さない。',
            ]];
        case 'ping':
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => (object)[]];
        case 'tools/list':
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['tools' => mcp_tools_list()]];
        case 'tools/call':
            $name = isset($params['name']) && is_string($params['name']) ? $params['name'] : '';
            $args = $params['arguments'] ?? [];
            if (!is_array($args) || ($args && array_keys($args) === range(0, count($args) - 1))) {
                return mcp_rpc_error($id, -32602, 'arguments はオブジェクトで指定してください。');
            }
            if (!isset(mcp_catalog()[$name])) {
                return mcp_rpc_error($id, -32602, 'Unknown tool: ' . substr(preg_replace('/[^\w.-]/', '?', $name), 0, 60));
            }
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => mcp_tool_call($name, $args)];
        default:
            return mcp_rpc_error($id, -32601, 'Method not found');
    }
}

try {
    $cors = mcp_cors();
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        // 事前確認(プリフライト)。許可する Origin にだけ、許可の内容を返す
        if ($cors) {
            header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
            header('Access-Control-Allow-Headers: Content-Type, Accept, X-Api-Token, Authorization, Mcp-Protocol-Version, Mcp-Session-Id');
            header('Access-Control-Max-Age: 600');
        }
        header('Allow: POST, GET, OPTIONS');
        http_response_code(204);
        st_comm_end(204, $cors ? '(CORS許可: ' . $_SERVER['HTTP_ORIGIN'] . ')' : '(CORS不許可)');
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        mcp_send(mcp_rpc_error(null, -32000, 'POST で呼び出してください(このサーバーはストリームを持ちません)。'), 405);
    }
    date_default_timezone_set((string)st_config()['timezone']);

    $raw = (string)file_get_contents('php://input', false, null, 0, MCP_MAX_BODY + 1);
    if (strlen($raw) > MCP_MAX_BODY) {
        mcp_send(mcp_rpc_error(null, -32600, 'リクエストが大きすぎます。'), 413);
    }
    $json = json_decode($raw, true);
    if ($json === null || !is_array($json) || $json === []) {
        mcp_send(mcp_rpc_error(null, $json === null ? -32700 : -32600, $json === null ? 'Parse error' : 'Invalid Request'), 400);
    }

    $isBatch = array_keys($json) === range(0, count($json) - 1);
    // 認証が要るのは、tools/call が含まれるときだけ。それ以外は、認証を行わず、失敗にも数えない
    st_comm_set('req', mcp_describe($isBatch ? $json : [$json]));
    if (mcp_needs_auth($isBatch ? $json : [$json])) {
        try {
            st_authenticate(false); // ?token= は受けない
        } catch (StException $e) {
            mcp_send(mcp_rpc_error(null, -32001, $e->getMessage(), ['code' => $e->errCode]), $e->http);
        }
    } else {
        st_comm_set('auth', '不要');
    }
    $replies = [];
    foreach ($isBatch ? $json : [$json] as $m) {
        $r = mcp_handle($m);
        if ($r !== null) {
            $replies[] = $r;
        }
    }
    if (!$replies) {
        http_response_code(202); // 通知だけのとき: 本文なし
        st_comm_end(202, '(本文なし)');
        exit;
    }
    mcp_send($isBatch ? $replies : $replies[0]);
} catch (Throwable $e) {
    mcp_send(mcp_rpc_error(null, -32603, 'Internal error'), 500);
}
