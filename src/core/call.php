<?php
// 認証とツール呼び出しの共通処理。API(api/)と MCP(mcp/)の両方が使う。

const ST_FAIL_MAX = 10;     // この回数失敗したら
const ST_FAIL_WINDOW = 900; // 15分間ブロック
const ST_COMMLOG_MAX = 20;  // 通信ログに残す件数

// ---------- 通信ログ(設定ページの最下部で見られる直近の記録。トークンの値は一切記録しない) ----------

/** リクエストの受付時に呼ぶ。$endpoint は 'api' か 'mcp' */
function st_comm_begin(string $endpoint): void
{
    $ua = preg_replace('/[^\x20-\x7E]/', '?', (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
    $GLOBALS['st_comm'] = [
        'ep' => $endpoint,
        'http' => (string)($_SERVER['REQUEST_METHOD'] ?? ''),
        'ua' => substr($ua, 0, 100),
        'ip' => (string)($_SERVER['REMOTE_ADDR'] ?? ''),
        'origin' => substr(preg_replace('/[^\x20-\x7E]/', '?', (string)($_SERVER['HTTP_ORIGIN'] ?? '')), 0, 80),
        // ヘッダー等が「あったか」だけ。値は記録しない
        'x_api_token' => st_header('X-Api-Token') !== '',
        'authorization' => st_header('Authorization') !== '' || !empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION']),
        'query_token' => isset($_GET['token']),
        'req' => '',
        'auth' => '-',
        // 要求の形(クエリは記録しない: ?token= を残さないため)
        'uri' => substr(preg_replace('/[^\x20-\x7E]/', '?', (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH)), 0, 120),
        'proto' => substr((string)($_SERVER['SERVER_PROTOCOL'] ?? ''), 0, 12),
        'accept' => substr(preg_replace('/[^\x20-\x7E]/', '?', (string)($_SERVER['HTTP_ACCEPT'] ?? '')), 0, 80),
        'ctype' => substr(preg_replace('/[^\x20-\x7E]/', '?', (string)($_SERVER['CONTENT_TYPE'] ?? '')), 0, 60),
        'clen' => substr((string)($_SERVER['CONTENT_LENGTH'] ?? ''), 0, 10),
    ];
}

function st_comm_set(string $key, string $value): void
{
    if (isset($GLOBALS['st_comm'])) {
        $GLOBALS['st_comm'][$key] = $value;
    }
}

/** 返事を出す直前に呼ぶ。ログの失敗で本処理を止めない */
function st_comm_end(int $status, string $response): void
{
    if (!isset($GLOBALS['st_comm'])) {
        return;
    }
    try {
        $e = $GLOBALS['st_comm'];
        unset($GLOBALS['st_comm']);
        $fails = 0;
        $rl = @json_decode((string)@file_get_contents(st_data_dir() . '/ratelimit.json'), true);
        $k = hash('sha256', $e['ip'] !== '' ? $e['ip'] : 'unknown');
        if (is_array($rl) && isset($rl[$k]['n'])) {
            $fails = (int)$rl[$k]['n'];
        }
        $e['t'] = (new DateTime('now', new DateTimeZone((string)st_config()['timezone'])))->format('Y-m-d H:i:s');
        $e['status'] = $status;
        $e['resp'] = mb_substr(preg_replace('/\s+/', ' ', $response), 0, 300);
        $e['fails'] = $fails;
        st_locked_json('commlog.json', function (array &$d) use ($e) {
            array_unshift($d, $e);
            $d = array_slice($d, 0, ST_COMMLOG_MAX);
        });
    } catch (Throwable $x) {
        // 記録できなくても、本処理は続ける
    }
}

/** 設定ページ用: 新しい順 */
function st_comm_read(): array
{
    $d = @json_decode((string)@file_get_contents(st_data_dir() . '/commlog.json'), true);
    return is_array($d) ? $d : [];
}

function st_comm_clear(): void
{
    @file_put_contents(st_data_dir() . '/commlog.json', '[]', LOCK_EX);
}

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

/** トークンを運ぶヘッダー名(上から順に探す)。X-Api-Key / X-Auth-Token は、claude.ai のコネクタで承認なしに使える名前 */
const ST_TOKEN_HEADERS = ['X-Api-Token', 'X-Api-Key', 'X-Auth-Token'];

/** @param bool $allowQuery URL の ?token= も受けるか(MCP は受けない: URL にトークンが残るため) */
function st_request_token(bool $allowQuery = true): string
{
    // 専用ヘッダーは、どのサーバーでも届く(推奨)。Authorization は、サーバーによっては PHP に届かない
    foreach (ST_TOKEN_HEADERS as $h) {
        $t = st_header($h);
        if ($t !== '') {
            return $t;
        }
    }
    $auth = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? st_header('Authorization');
    if (preg_match('/^Bearer\s+(\S+)$/i', $auth, $m)) {
        return $m[1];
    }
    if (preg_match('/^tk_[0-9a-f]{48}$/', $auth)) { // 「Authorization(プレフィックスなし)」の送り方
        return $auth;
    }
    return $allowQuery && isset($_GET['token']) && !is_array($_GET['token']) ? trim((string)$_GET['token']) : '';
}

/**
 * HTTPS の確認と、トークン認証(失敗が続けば一時ブロック)。成功したらトークン名を返す。
 * @throws StException 403 https_required / 429 too_many_failures / 401 unauthorized
 */
function st_authenticate(bool $allowQuery = true): string
{
    $cfg = st_config();
    if (!st_is_https() && empty($cfg['allow_http'])) {
        st_comm_set('auth', 'NG: https_required');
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
        st_comm_set('auth', 'NG: too_many_failures');
        throw new StException('認証の失敗が続いたため、しばらくアクセスを受け付けません。', 429, 'too_many_failures');
    }
    $given = st_request_token($allowQuery);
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
        st_comm_set('auth', 'NG: unauthorized');
        throw new StException('トークンが無効です。X-Api-Token(または X-Api-Key / X-Auth-Token)に、あるいは Authorization: Bearer に、トークンを付けてください(Authorization が届かないサーバーでは、専用ヘッダーを使います)。', 401, 'unauthorized');
    }
    st_locked_json('ratelimit.json', function (array &$d) use ($ipKey) {
        unset($d[$ipKey]);
    });
    st_comm_set('auth', 'OK');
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
