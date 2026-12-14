<?php
// AI向け JSON API(全ツール共通の入口)。Basic認証の対象外で、代わりにトークン認証を行う。
// GET ?tool=<ツール名>&action=<操作>&<引数>...   /   GET ?action=tools
// 認証: X-Api-Token ヘッダー(推奨・どのサーバーでも届く) / Authorization: Bearer <token>(一部のサーバーでは届かない) / ?token=(ヘッダーを付けられないツール用)

require dirname(__DIR__) . '/core/core.php';

@set_time_limit(90);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
// CORS は意図的に許可しない(他サイトのブラウザJSから読ませない)

const API_FAIL_MAX = 10;     // この回数失敗したら
const API_FAIL_WINDOW = 900; // 15分間ブロック

$ctxTool = null;
$ctxAction = null;

function api_out(int $http, array $body): void
{
    http_response_code($http);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

function api_error(int $http, string $code, string $message, ?array $quota = null): void
{
    global $ctxTool, $ctxAction;
    $b = ['ok' => false];
    if ($ctxTool !== null) {
        $b['tool'] = $ctxTool;
    }
    if ($ctxAction !== null) {
        $b['action'] = $ctxAction;
    }
    $b['error'] = ['code' => $code, 'message' => $message];
    if ($quota !== null) {
        $b['quota'] = $quota;
    }
    api_out($http, $b);
}

/** リクエストのヘッダーを、大文字小文字を区別せず取る(サーバーによって $_SERVER に出ないことがあるため、関数でも探す) */
function api_header(string $name): string
{
    $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    if (!empty($_SERVER[$key])) {
        return trim((string)$_SERVER[$key]);
    }
    $all = function_exists('getallheaders') ? getallheaders() : (function_exists('apache_request_headers') ? apache_request_headers() : []);
    foreach ((array)$all as $k => $v) {
        if (strcasecmp((string)$k, $name) === 0) {
            return trim((string)$v);
        }
    }
    return '';
}

function api_request_token(): string
{
    // X-Api-Token は、どのサーバーでも届く(推奨)。Authorization は、サーバーによっては PHP に渡されない
    $t = api_header('X-Api-Token');
    if ($t !== '') {
        return $t;
    }
    $auth = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? api_header('Authorization');
    if (preg_match('/^Bearer\s+(\S+)$/i', $auth, $m)) {
        return $m[1];
    }
    return isset($_GET['token']) && !is_array($_GET['token']) ? trim((string)$_GET['token']) : '';
}

try {
    if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
        header('Allow: GET, HEAD');
        api_error(405, 'method_not_allowed', 'GET で呼び出してください。');
    }

    $cfg = st_config();
    date_default_timezone_set((string)$cfg['timezone']);
    if (!st_is_https() && empty($cfg['allow_http'])) {
        api_error(403, 'https_required', 'HTTPS でアクセスしてください(トークンを平文で送らないため)。');
    }

    // --- 失敗回数による一時ブロック(IP単位) ---
    $ipKey = hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
    $now = time();
    $blocked = st_locked_json('ratelimit.json', function (array &$d) use ($ipKey, $now) {
        foreach ($d as $k => $e) {
            if ($now - (int)($e['t'] ?? 0) > API_FAIL_WINDOW) {
                unset($d[$k]);
            }
        }
        return isset($d[$ipKey]) && $d[$ipKey]['n'] >= API_FAIL_MAX;
    });
    if ($blocked) {
        header('Retry-After: ' . API_FAIL_WINDOW);
        api_error(429, 'too_many_failures', '認証の失敗が続いたため、しばらくアクセスを受け付けません。');
    }

    // --- トークン認証(全ツール共通) ---
    $given = api_request_token();
    $givenHash = hash('sha256', $given);
    $tokenName = null;
    if ($given !== '') {
        foreach (st_tokens() as $name => $info) {
            if (isset($info['hash']) && hash_equals((string)$info['hash'], $givenHash)) {
                $tokenName = (string)$name;
            }
        }
    }
    if ($tokenName === null) {
        st_locked_json('ratelimit.json', function (array &$d) use ($ipKey, $now) {
            $n = isset($d[$ipKey]['n']) ? (int)$d[$ipKey]['n'] : 0;
            $d[$ipKey] = ['n' => $n + 1, 't' => $now];
        });
        api_error(401, 'unauthorized', 'トークンが無効です。X-Api-Token: <token> または Authorization: Bearer <token> を付けてください(Authorization が届かないサーバーでは、X-Api-Token を使います)。');
    }
    st_locked_json('ratelimit.json', function (array &$d) use ($ipKey) {
        unset($d[$ipKey]);
    });

    // --- 以降は認証済み ---
    $tool = isset($_GET['tool']) && !is_array($_GET['tool']) ? trim((string)$_GET['tool']) : '';
    $action = isset($_GET['action']) && !is_array($_GET['action']) ? trim((string)$_GET['action']) : '';
    $ctxAction = $action !== '' ? $action : null;

    if ($action === 'tools' && $tool === '') {
        $list = [];
        foreach (st_tools() as $id => $m) {
            $on = st_tool_enabled($id);
            $list[] = [
                'tool' => $id,
                'name' => $m['name'],
                'enabled' => $on,
                'configured' => $on && st_tool_configured($id),
                'actions' => array_merge(array_keys((array)$m['actions']), ['quota']),
            ];
        }
        api_out(200, ['ok' => true, 'action' => 'tools', 'data' => ['tools' => $list], 'fetchedAt' => date('c')]);
    }

    if ($tool === '' || !preg_match('/^[a-z0-9_-]{1,20}$/', $tool) || st_tool($tool) === null) {
        api_error(400, 'unknown_tool', 'tool に有効なツール名を指定してください(action=tools で一覧を確認できます)。');
    }
    $ctxTool = $tool;
    if (!st_tool_enabled($tool)) {
        api_error(404, 'tool_not_enabled', 'このツールは入れていません(設定ページで有効にできます)。');
    }
    if (!st_tool_configured($tool)) {
        api_error(503, 'not_configured', 'このツールは未設定です。設定ページで設定してください。');
    }
    $m = st_tool_load($tool);

    if ($action === 'quota') {
        api_out(200, ['ok' => true, 'tool' => $tool, 'action' => 'quota', 'fetchedAt' => date('c'), 'quota' => st_quota_status($tool)]);
    }
    if ($action === '' || !isset($m['actions'][$action])) {
        api_error(400, 'unknown_action', 'action は ' . implode(' / ', array_merge(array_keys($m['actions']), ['quota'])) . ' のいずれかを指定してください。');
    }

    $p = st_params($m['actions'][$action], $_GET);
    $data = call_user_func($m['handler'], $action, $p);
    api_out(200, [
        'ok' => true,
        'tool' => $tool,
        'action' => $action,
        'data' => $data,
        'fetchedAt' => date('c'),
        'quota' => st_quota_status($tool),
    ]);
} catch (StException $e) {
    $quota = null;
    if ($ctxTool !== null && st_tool_enabled($ctxTool) && st_tool_configured($ctxTool)) {
        try {
            $quota = st_quota_status($ctxTool);
        } catch (Throwable $ignored) {
            $quota = null;
        }
    }
    api_error($e->http, $e->errCode, $e->getMessage(), $quota);
} catch (Throwable $e) {
    api_error(500, 'internal_error', '予期しないエラーが発生しました。');
}
