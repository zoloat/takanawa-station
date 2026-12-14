<?php
// takanawa-station 自己展開インストーラー(build.php が生成)。
// アップロードしてブラウザで開き、使うツール・Basic認証・APIトークンを選ぶと、本体一式を展開して自分自身を削除します。
// ツールごとのキー(YouTube の APIキーなど)は、展開後の管理画面で入力します。
// このファイルは生成物です。編集は src/ と installer.tpl.php に対して行い、build.php を実行してください。

$PAYLOAD = __PAYLOAD__;
$TOOLS = __TOOLS__;
$SUFFIX_LEN = __SUFFIX__; // 展開先フォルダ名に付けるランダム文字列の長さ(0=なし)。build.php が版ごとに差し込む

error_reporting(E_ALL);
ini_set('display_errors', '0');
header('Content-Type: text/html; charset=UTF-8');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

function h($s)
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// ---- Basic認証(.htpasswd)用の部品。core/htpasswd.php と同じもの ----
__HTPASSWD__
// ----

function rand_suffix($n)
{
    $chars = 'abcdefghijklmnopqrstuvwxyz0123456789';
    $s = '';
    for ($i = 0; $i < $n; $i++) {
        $s .= $chars[random_int(0, strlen($chars) - 1)];
    }
    return $s;
}

function page($title, $inner)
{
    echo '<!DOCTYPE html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="robots" content="noindex,nofollow"><title>' . h($title) . '</title><style>'
        . 'body{font-family:"Hiragino Kaku Gothic ProN","Yu Gothic",Meiryo,sans-serif;background:#f0f2f5;color:#1f2933;margin:0}'
        . '.box{max-width:640px;margin:30px auto;background:#fff;padding:20px 24px;border-radius:8px;box-shadow:0 1px 6px rgba(0,0,0,.15)}'
        . 'h1{font-size:18px;margin:0 0 12px}h2{font-size:15px;margin:22px 0 4px;border-top:1px solid #e4e7eb;padding-top:12px}'
        . 'label{display:block;margin-top:12px;font-weight:bold;font-size:14px}.plain{font-weight:normal;margin-top:6px}'
        . 'input[type=text],input[type=password]{width:100%;padding:8px;font-size:15px;box-sizing:border-box}'
        . 'small,.note{color:#52606d;font-size:12px}button{margin-top:16px;padding:9px 20px;font-size:15px;cursor:pointer}'
        . '.err{background:#fde8e8;color:#9b1c1c;padding:8px 10px;border-radius:4px;margin-bottom:10px}'
        . '.ok{background:#e3f7e8;color:#14532d;padding:8px 10px;border-radius:4px;margin-bottom:10px}'
        . '.warn{background:#fff4d6;color:#7a5200;padding:8px 10px;border-radius:4px;margin-bottom:10px}'
        . 'code{background:#eef1f4;padding:1px 4px;border-radius:3px;word-break:break-all}'
        . '.tok{margin:6px 0;padding:8px;background:#f7f9fb;border:1px solid #d5dbe1;border-radius:4px}'
        . '</style></head><body><div class="box">' . $inner . '</div></body></html>';
}

$dir = __DIR__;
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');

$problems = [];
if (version_compare(PHP_VERSION, '7.4.0', '<')) {
    $problems[] = 'PHP 7.4 以上が必要です(現在 ' . PHP_VERSION . ')。';
}
if (!is_writable($dir)) {
    $problems[] = 'このフォルダに書き込めません。パーミッションを確認してください。';
}
if (!$isHttps && !getenv('STATION_ALLOW_HTTP')) {
    $problems[] = 'HTTPS でアクセスしてください。パスワードとトークンをやり取りするため、HTTP のままでは先へ進めません。サーバーのSSL(HTTPS)設定を有効にして、https:// で開き直してください。';
}
if ($problems) {
    page('セットアップできません', '<h1>セットアップできません</h1><div class="err">' . implode('<br>', array_map('h', $problems)) . '</div>');
    exit;
}

// 既に入っている station(再実行 = 更新)を探す
$folder = null;
foreach (glob($dir . '/station*', GLOB_ONLYDIR) ?: [] as $d) {
    if (preg_match('/^station(-[a-z0-9]{6,8})?$/', basename($d)) && is_file($d . '/config.php')) {
        $folder = basename($d);
        break;
    }
}
$existing = null;
$tokens = [];
if ($folder !== null) {
    $c = @include $dir . '/' . $folder . '/config.php';
    $existing = is_array($c) ? $c : [];
    if (is_file($dir . '/' . $folder . '/tokens.php')) {
        $t = @include $dir . '/' . $folder . '/tokens.php';
        $tokens = is_array($t) ? $t : [];
    }
}
$hasAuth = $folder !== null && is_file($dir . '/' . $folder . '/.htpasswd');

$host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost';
if (!preg_match('/^[A-Za-z0-9.\-:\[\]]+$/', $host)) {
    $host = 'localhost';
}
$basePath = rtrim(str_replace('\\', '/', dirname(isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '/')), '/');
$parentUrl = ($isHttps ? 'https' : 'http') . '://' . $host . $basePath;

// CSRF対策(ダブルサブミットCookie)
$csrf = isset($_COOKIE['stsetup']) && preg_match('/^[a-f0-9]{32}$/', $_COOKIE['stsetup']) ? $_COOKIE['stsetup'] : bin2hex(random_bytes(16));
setcookie('stsetup', $csrf, 0, '', '', $isHttps, true);

$errors = [];
$enabledNow = [];
foreach ($TOOLS as $id => $tm) {
    if ($existing !== null ? !empty($existing['tools'][$id]['enabled']) : true) {
        $enabledNow[] = $id;
    }
}
$in = ['user' => '', 'token_names' => $tokens ? '' : 'claude', 'enabled' => $enabledNow];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = trim((string)(isset($_POST['user']) ? $_POST['user'] : ''));
    $pass = (string)(isset($_POST['pass']) ? $_POST['pass'] : '');
    $pass2 = (string)(isset($_POST['pass2']) ? $_POST['pass2'] : '');
    $tokenNamesRaw = (string)(isset($_POST['token_names']) ? $_POST['token_names'] : '');
    $revoke = isset($_POST['revoke']) && is_array($_POST['revoke']) ? array_map('strval', $_POST['revoke']) : [];
    $enabled = isset($_POST['enabled']) && is_array($_POST['enabled']) ? array_values(array_intersect(array_map('strval', $_POST['enabled']), array_keys($TOOLS))) : [];
    $in = ['user' => $user, 'token_names' => $tokenNamesRaw, 'enabled' => $enabled];

    if (!isset($_POST['csrf']) || !hash_equals($csrf, (string)$_POST['csrf'])) {
        $errors[] = '画面の有効期限が切れました。ページを再読み込みしてもう一度入力してください。';
    }
    $keepAuth = $hasAuth && $user === '' && $pass === '';
    if (!$keepAuth) {
        if (!preg_match('/^[A-Za-z0-9_.\-]{1,32}$/', $user)) {
            $errors[] = 'Basic認証のIDは英数字と . _ - の1〜32文字で入力してください。';
        }
        if (!preg_match('/^[\x21-\x7E]{12,64}$/', $pass)) {
            $errors[] = 'Basic認証のパスワードは半角英数字・記号の12〜64文字(空白なし)で入力してください。';
        } elseif ($pass !== $pass2) {
            $errors[] = 'パスワード(確認)が一致しません。';
        }
    }
    $keptTokens = [];
    foreach ($tokens as $name => $info) {
        if (!in_array((string)$name, $revoke, true)) {
            $keptTokens[$name] = $info;
        }
    }
    $newNames = [];
    foreach (preg_split('/[\s,、]+/u', $tokenNamesRaw, -1, PREG_SPLIT_NO_EMPTY) as $nm) {
        if (!preg_match('/^[A-Za-z0-9_\-]{1,20}$/', $nm)) {
            $errors[] = 'トークン名は英数字・ハイフン・アンダースコアの1〜20文字にしてください: ' . $nm;
        } elseif (isset($keptTokens[$nm]) || in_array($nm, $newNames, true)) {
            $errors[] = 'トークン名が重複しています: ' . $nm;
        } else {
            $newNames[] = $nm;
        }
    }

    if (!$errors) {
        $failed = [];
        if ($folder === null) {
            $folder = $SUFFIX_LEN > 0 ? 'station-' . rand_suffix($SUFFIX_LEN) : 'station';
        }
        $target = $dir . '/' . $folder;
        if (!is_dir($target) && !@mkdir($target, 0755, true)) {
            page('セットアップ失敗', '<h1>フォルダを作れませんでした</h1><div class="err">' . h($folder) . '</div>');
            exit;
        }

        // 1) 本体ファイルを展開(results/ と data/ の中身は触らない)
        foreach ($PAYLOAD as $rel => $b64) {
            $path = $target . '/' . $rel;
            if (!is_dir(dirname($path))) {
                @mkdir(dirname($path), 0755, true);
            }
            if (@file_put_contents($path, base64_decode($b64)) === false) {
                $failed[] = $rel;
            }
        }
        foreach (['results', 'data'] as $d) {
            if (!is_dir($target . '/' . $d)) {
                @mkdir($target . '/' . $d, 0755, true);
            }
        }
        @file_put_contents($target . '/results/index.html', '');
        foreach (['data', 'core', 'tools'] as $d) {
            if (@file_put_contents($target . '/' . $d . '/.htaccess', st_deny_block()) === false) {
                $failed[] = $d . '/.htaccess';
            }
        }
        // APIフォルダはBasic認証の対象外(トークン認証)にする
        $baseHt = "# APIはトークン認証。Basic認証は外す(install.php が生成)\n"
            . "<IfModule mod_authz_core.c>\n  Require all granted\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\n  Satisfy any\n  Allow from all\n</IfModule>\n"
            . "Options -Indexes\n"
            . "<IfModule mod_setenvif.c>\n  SetEnvIf Authorization \"(.+)\" HTTP_AUTHORIZATION=\$1\n</IfModule>\n";
        $apiHt = $baseHt . "<IfModule mod_rewrite.c>\n  RewriteEngine On\n  RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]\n</IfModule>\n";
        // MCP の入口(claude.ai のカスタムコネクタ用)も、同じくトークン認証。
        // ここには書き換え規則(RewriteEngine)を置かない: 置くと、ルートの規則が引き継がれなくなる(ルートの .htaccess に集約している)。
        // DirectorySlash Off: /mcp(末尾スラッシュなし)を 301 で飛ばさない(飛ばすと POST が GET に変わって失敗する)
        $mcpHt = $baseHt . "DirectorySlash Off\n";
        foreach (['api', 'mcp'] as $d) {
            if (!is_dir($target . '/' . $d)) {
                @mkdir($target . '/' . $d, 0755, true);
            }
            if (@file_put_contents($target . '/' . $d . '/.htaccess', $d === 'mcp' ? $mcpHt : $apiHt) === false) {
                $failed[] = $d . '/.htaccess';
            }
        }

        // 2) 設定ファイル(既存のツール設定は引き継ぐ。チェックだけ更新)
        $cfg = $existing !== null ? $existing : [];
        $cfg += ['timezone' => 'Asia/Tokyo', 'allow_http' => false, 'tools' => []];
        foreach ($TOOLS as $id => $tm) {
            $cfg['tools'][$id]['enabled'] = in_array($id, $enabled, true);
        }
        if (@file_put_contents($target . '/config.php', "<?php\nreturn " . var_export($cfg, true) . ";\n", LOCK_EX) === false) {
            $failed[] = 'config.php';
        }
        @chmod($target . '/config.php', 0600);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($target . '/config.php', true);
        }

        // 3) トークン(平文は保存せず、ハッシュだけ保存。平文は完了画面で1度だけ表示)
        $issued = [];
        $finalTokens = $keptTokens;
        foreach ($newNames as $nm) {
            $plain = 'tk_' . bin2hex(random_bytes(24));
            $issued[$nm] = $plain;
            $finalTokens[$nm] = ['hash' => hash('sha256', $plain), 'created' => date('Y-m-d')];
        }
        if (@file_put_contents($target . '/tokens.php', "<?php\nreturn " . var_export($finalTokens, true) . ";\n", LOCK_EX) === false) {
            $failed[] = 'tokens.php';
        }
        @chmod($target . '/tokens.php', 0600);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($target . '/tokens.php', true);
        }

        // 4) Basic認証(.htpasswd を先に、.htaccess を最後に書く)
        if (!$keepAuth) {
            if (@file_put_contents($target . '/.htpasswd', $user . ':' . st_apr1_md5($pass, st_random_salt()) . "\n", LOCK_EX) === false) {
                $failed[] = '.htpasswd';
            }
            @chmod($target . '/.htpasswd', 0644); // Apache(別ユーザーの場合あり)が読めるように
        }
        $htaccess = "# takanawa-station(install.php が生成)\n"
            . "AuthType Basic\n"
            . "AuthName \"takanawa-station\"\n"
            . 'AuthUserFile ' . $target . "/.htpasswd\n"
            . "Require valid-user\n"
            . "Options -Indexes\n"
            . "<FilesMatch \"^(config|tokens)\\.php$|^\\.ht\">\n" . st_deny_block() . "</FilesMatch>\n"
            . "# MCP: /mcp(末尾スラッシュなし)をリダイレクトせずに受ける。OPTIONS(ブラウザの事前確認)も index.php に回す。\n"
            . "# mcp/.htaccess に DirectorySlash Off がある(両方そろって効く)。Authorization の予備の受け渡しもここ。\n"
            . "<IfModule mod_rewrite.c>\n  RewriteEngine On\n  RewriteRule ^mcp\$ mcp/index.php [L]\n  RewriteCond %{REQUEST_METHOD} OPTIONS\n  RewriteRule ^mcp/\$ mcp/index.php [L]\n  RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]\n</IfModule>\n";
        if (@file_put_contents($target . '/.htaccess', $htaccess, LOCK_EX) === false) {
            $failed[] = '.htaccess';
        }

        if ($failed) {
            page('セットアップ失敗', '<h1>一部のファイルを書き込めませんでした</h1><div class="err">' . h(implode(', ', $failed)) . '</div><p>フォルダのパーミッションを確認して、もう一度実行してください。</p>');
            exit;
        }

        // 5) 自己削除
        $deleted = @unlink(__FILE__);
        $url = $parentUrl . '/' . $folder . '/';
        $inner = '<h1>セットアップ完了</h1><div class="ok">本体を展開しました。</div>';
        if ($issued) {
            $inner .= '<div class="warn"><b>APIトークン(この画面で1度だけ表示します。今すぐ控えてください)</b>';
            foreach ($issued as $nm => $plain) {
                $inner .= '<div class="tok"><b>' . h($nm) . '</b><br><code>' . h($plain) . '</code></div>';
            }
            $inner .= '<small>全ツール共通のトークンです。サーバーにはハッシュしか残らないため、紛失したら再発行になります。AIごとに別のトークンを使うと、取り消しを個別にできます。</small></div>';
        }
        $inner .= '<div class="warn"><b>管理画面のURLを、ブックマークしてください:</b><br><a href="' . h($url) . '"><code>' . h($url) . '</code></a><br>'
            . '<small>フォルダ名に付いたランダムな文字は、推測されにくくするための補助です(本当の鍵はトークンとBasic認証)。</small></div>';
        $inner .= $deleted
            ? '<p>安全のため <code>install.php</code> は自動で削除しました。</p>'
            : '<div class="warn"><b>install.php を自動削除できませんでした。</b>必ずFTP等で手動削除してください(残すと他人に再設定される恐れがあります)。</div>';
        $inner .= '<p>次は、管理画面を開いてください(ID・パスワードを聞かれます)。選んだツールの設定ページに進みます。'
            . 'Basic認証の入力画面が出ない場合は、このサーバーが .htaccess による認証に対応していない可能性があります。README の「注意」を確認してください。</p>';
        page('セットアップ完了', $inner);
        exit;
    }
}

$e = $errors ? '<div class="err">' . implode('<br>', array_map('h', $errors)) . '</div>' : '';
$update = $folder !== null
    ? '<div class="warn">既存の station(<code>' . h($folder) . '</code>)を検出しました。空欄のままにした項目は<b>現在の設定を引き継ぎ</b>ます。ツールの設定とレポートは消しません。</div>'
    : '';
$toolBoxes = '';
foreach ($TOOLS as $id => $tm) {
    $toolBoxes .= '<label class="plain"><input type="checkbox" name="enabled[]" value="' . h($id) . '"' . (in_array($id, $in['enabled'], true) ? ' checked' : '') . '> <b>' . h($tm['name']) . '</b><br><small>' . h($tm['summary']) . '</small></label>';
}
$tokenList = '';
foreach ($tokens as $name => $info) {
    $tokenList .= '<label class="plain"><input type="checkbox" name="revoke[]" value="' . h($name) . '"> 取り消す: <b>' . h($name) . '</b>(発行 ' . h(isset($info['created']) ? $info['created'] : '-') . ')</label>';
}
$suffixBox = '';
if ($folder === null && $SUFFIX_LEN > 0) {
    $suffixBox = '<div class="note" style="margin-top:14px">この版は、展開先のフォルダ名にランダムな文字(' . (int)$SUFFIX_LEN . '文字)を付けます(<code>station-xxxxxxxx</code>)。管理画面を探されにくくするための補助の壁です。URLはブックマークしてください。</div>';
}
$form = '<h1>takanawa-station 設定</h1>' . $update . $e
    . '<form method="post" autocomplete="off"><input type="hidden" name="csrf" value="' . h($csrf) . '">'
    . '<h2 style="border:0;padding:0;margin-top:8px">使いたいツール</h2>' . $toolBoxes
    . '<small>あとから、設定ページで追加・変更できます。外部サービスのキーは、この次の管理画面で入力します。</small>'
    . $suffixBox
    . '<h2>管理画面の Basic認証</h2>'
    . '<label>ID' . ($hasAuth ? '(空欄=引き継ぐ)' : '') . '</label><input type="text" name="user" value="' . h($in['user']) . '" spellcheck="false">'
    . '<label>パスワード(半角12文字以上)</label><input type="password" name="pass">'
    . '<label>パスワード(確認)</label><input type="password" name="pass2">'
    . '<h2>AI用 APIトークン(全ツール共通)</h2>'
    . ($tokenList !== '' ? '<div class="note">発行済みトークン(値は保存していないため表示できません):</div>' . $tokenList : '')
    . '<label>新しく発行するトークンの名前(複数はカンマ区切り)</label>'
    . '<input type="text" name="token_names" value="' . h($in['token_names']) . '" spellcheck="false" placeholder="例: claude, gemini, chatgpt">'
    . '<small>AIごとに分けると、漏れた疑いのあるものだけ取り消せます。発行した値は完了画面で1度だけ表示します。</small>'
    . '<button type="submit">設定して展開する</button></form>';
page('設定', $form);
