<?php
// takanawa-station 共通部品: 設定・ツール登録・データ置き場・自前の上限・トークン・入力チェック。PHP 7.4 以上。

const ST_VERSION = '0.1.0';

class StException extends RuntimeException
{
    public $http;
    public $errCode;

    public function __construct($message, $http = 400, $errCode = 'error')
    {
        parent::__construct($message);
        $this->http = $http;
        $this->errCode = $errCode;
    }
}

if (!function_exists('h')) {
    function h($s): string
    {
        return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

require_once __DIR__ . '/htpasswd.php';

function st_root(): string
{
    return dirname(__DIR__);
}

/** opcache が古い内容を返さないよう、設定ファイルは読む前に無効化する(トークン取り消しを即時反映するため) */
function st_fresh(string $file): void
{
    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate($file, true);
    }
}

function st_is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

/** このstationの基準URL(末尾スラッシュなし)。api/ の中から呼んでも同じ値になる。 */
function st_base_url(): string
{
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    if (!preg_match('/^[A-Za-z0-9.\-:\[\]]+$/', $host)) {
        $host = 'localhost';
    }
    $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '/index.php');
    $path = rtrim(dirname($script), '/');
    if (substr($path, -4) === '/api') {
        $path = substr($path, 0, -4);
    }
    return (st_is_https() ? 'https' : 'http') . '://' . $host . $path;
}

// ---------- 設定 ----------

function st_config(bool $reload = false): array
{
    static $cfg = null;
    if ($cfg === null || $reload) {
        $c = [];
        $f = st_root() . '/config.php';
        if (is_file($f)) {
            st_fresh($f);
            $r = @include $f;
            if (is_array($r)) {
                $c = $r;
            }
        }
        $cfg = $c + ['timezone' => 'Asia/Tokyo', 'allow_http' => false, 'tools' => []];
    }
    return $cfg;
}

function st_save_config(array $cfg): bool
{
    $f = st_root() . '/config.php';
    $ok = @file_put_contents($f, "<?php\nreturn " . var_export($cfg, true) . ";\n", LOCK_EX) !== false;
    @chmod($f, 0600);
    st_fresh($f);
    st_config(true);
    return $ok;
}

// ---------- ツールの登録 ----------

/** tools/<id>/tool.php が返す「紹介ファイル」を集める */
function st_tools(): array
{
    static $tools = null;
    if ($tools === null) {
        $tools = [];
        $files = glob(st_root() . '/tools/*/tool.php') ?: [];
        sort($files);
        foreach ($files as $f) {
            $m = require $f;
            if (is_array($m) && isset($m['id'])) {
                $m['dir'] = dirname($f);
                $tools[$m['id']] = $m;
            }
        }
    }
    return $tools;
}

function st_tool(string $id): ?array
{
    $t = st_tools();
    return $t[$id] ?? null;
}

/** ツール本体のファイルを読み込む(使うときだけ) */
function st_tool_load(string $id): array
{
    $m = st_tool($id);
    if ($m === null) {
        throw new StException('不明なツールです: ' . $id, 400, 'unknown_tool');
    }
    foreach ((array)($m['files'] ?? []) as $f) {
        require_once $m['dir'] . '/' . $f;
    }
    return $m;
}

function st_enabled_ids(): array
{
    $cfg = st_config();
    $ids = [];
    foreach (st_tools() as $id => $m) {
        if (!empty($cfg['tools'][$id]['enabled'])) {
            $ids[] = $id;
        }
    }
    return $ids;
}

function st_tool_enabled(string $id): bool
{
    return in_array($id, st_enabled_ids(), true);
}

/** 保存済みの設定に、紹介ファイルの既定値を足したもの */
function st_tool_cfg(string $id): array
{
    $m = st_tool($id);
    $saved = (array)(st_config()['tools'][$id]['config'] ?? []);
    $out = [];
    foreach ((array)($m['config'] ?? []) as $fld) {
        if (array_key_exists('default', $fld)) {
            $out[$fld['key']] = $fld['default'];
        }
    }
    $cfg = $saved + $out;
    foreach ($saved as $k => $v) {
        if ($v === '' || $v === null) {
            if (array_key_exists($k, $out)) {
                $cfg[$k] = $out[$k];
            }
        }
    }
    $cfg['timezone'] = st_config()['timezone'];
    return $cfg;
}

/** 未設定の必須項目名の一覧 */
function st_tool_missing(string $id): array
{
    $m = st_tool($id);
    $saved = (array)(st_config()['tools'][$id]['config'] ?? []);
    $missing = [];
    foreach ((array)($m['config'] ?? []) as $fld) {
        if (!empty($fld['required']) && (!isset($saved[$fld['key']]) || $saved[$fld['key']] === '')) {
            $missing[] = $fld['key'];
        }
    }
    return $missing;
}

function st_tool_configured(string $id): bool
{
    return st_tool($id) !== null && !st_tool_missing($id);
}

// ---------- データ置き場 ----------

function st_data_dir(): string
{
    $d = st_root() . '/data';
    if (!is_dir($d)) {
        @mkdir($d, 0755, true);
    }
    if (!is_file($d . '/.htaccess')) {
        @file_put_contents($d . '/.htaccess', st_deny_block());
    }
    return $d;
}

/** data/ 内のJSONを排他ロックして読み書きする。$fn(array &$data) の戻り値を返す。 */
function st_locked_json(string $name, callable $fn)
{
    $fp = @fopen(st_data_dir() . '/' . $name, 'c+');
    if (!$fp) {
        throw new StException('data/ フォルダに書き込めません。パーミッションを確認してください。', 500, 'data_not_writable');
    }
    flock($fp, LOCK_EX);
    $raw = stream_get_contents($fp);
    $data = json_decode($raw === false || $raw === '' ? '[]' : $raw, true);
    if (!is_array($data)) {
        $data = [];
    }
    $result = $fn($data);
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($data));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return $result;
}

// ---------- 自前の1日上限(ツールごと) ----------

/** @return array{0:string,1:string} [リセット基準の日付, 次のリセット時刻(設定タイムゾーン, ISO8601)] */
function st_quota_day(string $id): array
{
    $m = st_tool($id);
    $cfg = st_config();
    $rtz = new DateTimeZone((string)(($m['quota']['reset_tz'] ?? '') ?: $cfg['timezone']));
    $today = (new DateTime('now', $rtz))->format('Y-m-d');
    $next = new DateTime('tomorrow midnight', $rtz);
    $next->setTimezone(new DateTimeZone($cfg['timezone']));
    return [$today, $next->format('c')];
}

function st_quota_limit(string $id): int
{
    $m = st_tool($id);
    $cfg = st_tool_cfg($id);
    $l = (int)($cfg['daily_limit'] ?? 0);
    if ($l < 1) {
        $l = (int)($m['quota']['default'] ?? 1000);
    }
    return max(1, min((int)($m['quota']['hard_max'] ?? PHP_INT_MAX), $l));
}

function st_quota_status(string $id): array
{
    [$day, $reset] = st_quota_day($id);
    $used = st_locked_json('quota_' . $id . '.json', function (array &$d) use ($day) {
        if (($d['day'] ?? '') !== $day) {
            $d = ['day' => $day, 'used' => 0];
        }
        return (int)$d['used'];
    });
    return ['used' => $used, 'limit' => st_quota_limit($id), 'resetAt' => $reset, 'unit' => (string)(st_tool($id)['quota']['unit'] ?? '回')];
}

/** 上限を超えるなら、外部を呼ぶ前に止める */
function st_quota_charge(string $id, int $n): void
{
    [$day] = st_quota_day($id);
    $limit = st_quota_limit($id);
    $ok = st_locked_json('quota_' . $id . '.json', function (array &$d) use ($day, $n, $limit) {
        if (($d['day'] ?? '') !== $day) {
            $d = ['day' => $day, 'used' => 0];
        }
        if ($d['used'] + $n > $limit) {
            return false;
        }
        $d['used'] += $n;
        return true;
    });
    if (!$ok) {
        throw new StException('自前の1日の上限(' . $limit . ')に達したため、外部サービスを呼ばずに停止しました。リセット時刻まで待ってください。', 429, 'local_quota_exceeded');
    }
}

// ---------- トークン(全ツール共通) ----------

function st_tokens(): array
{
    $f = st_root() . '/tokens.php';
    if (!is_file($f)) {
        return [];
    }
    st_fresh($f);
    $t = @include $f;
    return is_array($t) ? $t : [];
}

function st_save_tokens(array $tokens): bool
{
    $f = st_root() . '/tokens.php';
    $ok = @file_put_contents($f, "<?php\nreturn " . var_export($tokens, true) . ";\n", LOCK_EX) !== false;
    @chmod($f, 0600);
    st_fresh($f);
    return $ok;
}

/** 新しいトークンを作り、[平文, 保存用の情報] を返す(平文は保存しない) */
function st_new_token(): array
{
    $plain = 'tk_' . bin2hex(random_bytes(24));
    return [$plain, ['hash' => hash('sha256', $plain), 'created' => date('Y-m-d')]];
}

// ---------- 引数の宣言から入力を検査する ----------

/**
 * 紹介ファイルの actions[...]['params'] に従って、入力を検査して整える。
 * 型: string / int / bool / enum。不正なら 400 bad_request。
 * @return array 値(未指定で既定値なしの項目は含めない)
 */
function st_params(array $def, array $src): array
{
    $out = [];
    foreach ((array)($def['params'] ?? []) as $p) {
        $name = $p['name'];
        $type = $p['type'] ?? 'string';
        $raw = isset($src[$name]) && !is_array($src[$name]) ? trim((string)$src[$name]) : '';
        if ($raw === '') {
            if (!empty($p['required'])) {
                throw new StException($name . ' は必須です。', 400, 'bad_request');
            }
            if (array_key_exists('default', $p)) {
                $out[$name] = $p['default'];
            }
            continue;
        }
        switch ($type) {
            case 'int':
                if (!preg_match('/^\d{1,9}$/', $raw) || (int)$raw < (int)($p['min'] ?? 1)) {
                    throw new StException($name . ' は' . (int)($p['min'] ?? 1) . '以上の整数で指定してください。', 400, 'bad_request');
                }
                $out[$name] = isset($p['max']) ? min((int)$p['max'], (int)$raw) : (int)$raw;
                break;
            case 'bool':
                if (in_array($raw, ['1', 'true'], true)) {
                    $out[$name] = true;
                } elseif (in_array($raw, ['0', 'false'], true)) {
                    $out[$name] = false;
                } else {
                    throw new StException($name . ' は 1 か 0 で指定してください。', 400, 'bad_request');
                }
                break;
            case 'enum':
                if (!in_array($raw, (array)$p['enum'], true)) {
                    throw new StException($name . ' は ' . implode(' / ', (array)$p['enum']) . ' のいずれかを指定してください。', 400, 'bad_request');
                }
                $out[$name] = $raw;
                break;
            default:
                if (strlen($raw) > (int)($p['max'] ?? 300)) {
                    throw new StException($name . ' が長すぎます。', 400, 'bad_request');
                }
                $out[$name] = $raw;
        }
    }
    return $out;
}
