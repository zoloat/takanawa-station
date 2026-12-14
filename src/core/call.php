<?php
// 認証とツール呼び出しの共通処理。API(api/)と MCP(mcp/)の両方が使う。

const ST_FAIL_MAX = 10;     // この回数失敗したら
const ST_FAIL_WINDOW = 900; // 15分間ブロック

/** リクエストのヘッダーを、大文字小文字を区別せず取る(サーバーによって $_SERVER に出ないことがあるため、関数でも探す) */
function st_header(string $name): string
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

function st_request_token(): string
{
    // X-Api-Token は、どのサーバーでも届く(推奨)。Authorization は、サーバーによっては PHP に渡されない
    $t = st_header('X-Api-Token');
    if ($t !== '') {
        return $t;
    }
    $auth = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? st_header('Authorization');
    if (preg_match('/^Bearer\s+(\S+)$/i', $auth, $m)) {
        return $m[1];
    }
    return isset($_GET['token']) && !is_array($_GET['token']) ? trim((string)$_GET['token']) : '';
}

/**
 * HTTPS の確認と、トークン認証(失敗が続けば一時ブロック)。成功したらトークン名を返す。
 * @throws StException 403 https_required / 429 too_many_failures / 401 unauthorized
 */
function st_authenticate(): string
{
    $cfg = st_config();
    if (!st_is_https() && empty($cfg['allow_http'])) {
        throw new StException('HTTPS でアクセスしてください(トークンを平文で送らないため)。', 403, 'https_required');
    }
    $ipKey = hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
    $now = time();
    $blocked = st_locked_json('ratelimit.json', function (array &$d) use ($ipKey, $now) {
        foreach ($d as $k => $e) {
            if ($now - (int)($e['t'] ?? 0) > ST_FAIL_WINDOW) {
                unset($d[$k]);
            }
        }
        return isset($d[$ipKey]) && $d[$ipKey]['n'] >= ST_FAIL_MAX;
    });
    if ($blocked) {
        header('Retry-After: ' . ST_FAIL_WINDOW);
        throw new StException('認証の失敗が続いたため、しばらくアクセスを受け付けません。', 429, 'too_many_failures');
    }
    $given = st_request_token();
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
        throw new StException('トークンが無効です。X-Api-Token: <token> または Authorization: Bearer <token> を付けてください(Authorization が届かないサーバーでは、X-Api-Token を使います)。', 401, 'unauthorized');
    }
    st_locked_json('ratelimit.json', function (array &$d) use ($ipKey) {
        unset($d[$ipKey]);
    });
    return $tokenName;
}

/** 入っているツールと、設定済みかどうかの一覧(action=tools の中身) */
function st_tools_status(): array
{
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
    return $list;
}

/**
 * ツールの操作を1回呼ぶ(入力の検査つき)。
 * @param array $src 引数(文字列の連想配列。$_GET と同じ形)
 * @return array ['data' => 結果(quota のときは null), 'quota' => 残りの上限]
 * @throws StException
 */
function st_call(string $tool, string $action, array $src): array
{
    if ($tool === '' || !preg_match('/^[a-z0-9_-]{1,20}$/', $tool) || st_tool($tool) === null) {
        throw new StException('tool に有効なツール名を指定してください(action=tools で一覧を確認できます)。', 400, 'unknown_tool');
    }
    if (!st_tool_enabled($tool)) {
        throw new StException('このツールは入れていません(設定ページで有効にできます)。', 404, 'tool_not_enabled');
    }
    if (!st_tool_configured($tool)) {
        throw new StException('このツールは未設定です。設定ページで設定してください。', 503, 'not_configured');
    }
    $m = st_tool_load($tool);
    if ($action === 'quota') {
        return ['data' => null, 'quota' => st_quota_status($tool)];
    }
    if ($action === '' || !isset($m['actions'][$action])) {
        throw new StException('action は ' . implode(' / ', array_merge(array_keys($m['actions']), ['quota'])) . ' のいずれかを指定してください。', 400, 'unknown_action');
    }
    $p = st_params($m['actions'][$action], $src);
    $data = call_user_func($m['handler'], $action, $p);
    return ['data' => $data, 'quota' => st_quota_status($tool)];
}

/** 失敗のときに付ける、残りの上限(取れなければ null) */
function st_quota_or_null(?string $tool): ?array
{
    if ($tool === null || st_tool($tool) === null || !st_tool_enabled($tool) || !st_tool_configured($tool)) {
        return null;
    }
    try {
        return st_quota_status($tool);
    } catch (Throwable $e) {
        return null;
    }
}
