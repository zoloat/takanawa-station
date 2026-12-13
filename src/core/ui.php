<?php
// 管理画面の共通レイアウト(タブ・赤バー)と CSRF 対策。フレームなし・1ページ・JavaScript なし。

function st_csrf(): string
{
    static $t = null;
    if ($t === null) {
        $t = isset($_COOKIE['stcsrf']) && preg_match('/^[a-f0-9]{32}$/', $_COOKIE['stcsrf']) ? $_COOKIE['stcsrf'] : bin2hex(random_bytes(16));
        if (!headers_sent()) {
            setcookie('stcsrf', $t, 0, '', '', st_is_https(), true);
        }
    }
    return $t;
}

function st_csrf_ok(): bool
{
    return isset($_POST['csrf'], $_COOKIE['stcsrf']) && hash_equals((string)$_COOKIE['stcsrf'], (string)$_POST['csrf']);
}

function st_csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h(st_csrf()) . '">';
}

/** 画面共通のCSS */
function st_base_css(): string
{
    return 'body{font-family:"Hiragino Kaku Gothic ProN","Yu Gothic",Meiryo,sans-serif;background:#f0f2f5;color:#1f2933;margin:0}'
        . '.top{background:#1f3a5f;color:#fff;padding:0 12px;display:flex;flex-wrap:wrap;align-items:flex-end;gap:2px}'
        . '.top .brand{font-weight:bold;padding:10px 14px 10px 4px;font-size:14px;opacity:.9}'
        . '.top a{color:#dbe5f1;text-decoration:none;padding:9px 14px;font-size:14px;border-radius:6px 6px 0 0}'
        . '.top a.on{background:#f0f2f5;color:#1f2933;font-weight:bold}.top a.sp{margin-left:auto}'
        . '.redbar{background:#c62828;color:#fff;padding:8px 14px;font-size:14px}.redbar a{color:#fff;font-weight:bold;margin-left:8px}'
        . '.box{max-width:680px;margin:22px auto;background:#fff;padding:18px 24px;border-radius:8px;box-shadow:0 1px 6px rgba(0,0,0,.15)}'
        . '.box h1{font-size:18px;margin:0 0 10px}.box h2{font-size:15px;margin:22px 0 6px;border-top:1px solid #e4e7eb;padding-top:12px}'
        . '.box label{display:block;margin-top:12px;font-weight:bold;font-size:14px}'
        . '.box input[type=text],.box input[type=password],.box input[type=number]{width:100%;padding:8px;font-size:15px;box-sizing:border-box}'
        . '.box small,.note{color:#52606d;font-size:12px}.box button,.btn{margin-top:14px;padding:8px 18px;font-size:14px;cursor:pointer}'
        . '.msg{padding:8px 10px;border-radius:4px;margin:10px 0}.msg.err{background:#fde8e8;color:#9b1c1c}.msg.ok{background:#e3f7e8;color:#14532d}.msg.warn{background:#fff4d6;color:#7a5200}'
        . '.box code{background:#eef1f4;padding:1px 4px;border-radius:3px;word-break:break-all}'
        . '.tok{margin:6px 0;padding:8px;background:#f7f9fb;border:1px solid #d5dbe1;border-radius:4px}'
        . '.row2{display:flex;gap:10px;align-items:center;justify-content:space-between;padding:6px 0;border-bottom:1px solid #eef1f4}'
        . '.tag{display:inline-block;font-size:12px;padding:1px 8px;border-radius:10px;margin-left:6px}.tag.g{background:#e3f7e8;color:#14532d}.tag.r{background:#fde8e8;color:#9b1c1c}.tag.n{background:#e4e7eb;color:#52606d}'
        . '.box table{border-collapse:collapse;width:100%;font-size:13px}.box td,.box th{border-bottom:1px solid #e4e7eb;padding:4px 6px;text-align:left}';
}

/**
 * 管理画面を出力する。
 * @param string $active 光らせるタブ('tool:yt' / 'settings' / 'help')
 * @param array  $page   ['title'=>..., 'html'=>..., 'head'=>追加CSS, 'js'=>追加JS, 'wide'=>true なら枠なし]
 */
function st_render(string $active, array $page): void
{
    header('Content-Type: text/html; charset=UTF-8');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store');

    $tabs = '';
    foreach (st_enabled_ids() as $id) {
        $m = st_tool($id);
        $tabs .= '<a href="?p=tool&amp;t=' . h($id) . '"' . ($active === 'tool:' . $id ? ' class="on"' : '') . '>' . h($m['name']) . '</a>';
    }
    $tabs .= '<a class="sp' . ($active === 'settings' ? ' on' : '') . '" href="?p=settings">設定</a>'
        . '<a' . ($active === 'help' ? ' class="on"' : '') . ' href="?p=help">ヘルプ</a>';

    $bars = '';
    foreach (st_enabled_ids() as $id) {
        if (!st_tool_configured($id)) {
            $bars .= '<div class="redbar">「' . h(st_tool($id)['name']) . '」は未設定です。AIから呼ぶと「設定がありません」のエラーになります。'
                . '<a href="?p=setup&amp;t=' . h($id) . '">設定する</a><a href="?p=help#' . h($id) . '">ヘルプ</a></div>';
        }
    }
    if (!st_is_https()) {
        $bars .= '<div class="redbar" style="background:#8a5a00">HTTPS でアクセスしていません。APIは安全のため HTTPS でしか動きません。サーバーのSSL(HTTPS)設定を確認してください。</div>';
    }

    $inner = !empty($page['wide']) ? $page['html'] : '<div class="box">' . $page['html'] . '</div>';
    echo '<!DOCTYPE html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="robots" content="noindex,nofollow"><meta name="referrer" content="no-referrer"><title>' . h($page['title'] ?? 'takanawa-station') . '</title><style>'
        . st_base_css() . ($page['head'] ?? '') . '@media print{.top,.redbar{display:none}}'
        . '</style></head><body><div class="top no-print"><span class="brand">takanawa-station</span>' . $tabs . '</div>'
        . '<div class="no-print">' . $bars . '</div>' . $inner
        . (!empty($page['js']) ? '<script>' . $page['js'] . '</script>' : '')
        . '</body></html>';
}
