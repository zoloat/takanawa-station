<?php
// takanawa-station 管理画面: ツールのタブ / 設定 / ヘルプ。Basic認証の内側(.htaccess)で動く。
require __DIR__ . '/core/core.php';
require __DIR__ . '/core/ui.php';
require __DIR__ . '/core/call.php';
require __DIR__ . '/core/docs.php';

date_default_timezone_set((string)st_config()['timezone']);
$p = isset($_GET['p']) && !is_array($_GET['p']) ? (string)$_GET['p'] : '';

/** 設定ページ(ウィザード)の次に行く先: wiz=1 のとき、$after の次の未設定ツール。なければ設定ページ */
function st_next_url(string $after, bool $wiz): string
{
    if ($wiz) {
        $ids = st_enabled_ids();
        $pos = array_search($after, $ids, true);
        foreach (array_slice($ids, $pos === false ? 0 : $pos + 1) as $id) {
            if (!st_tool_configured($id)) {
                return '?p=setup&t=' . rawurlencode($id) . '&wiz=1';
            }
        }
    }
    return '?p=settings';
}

// ---------- AI向け文書のダウンロード ----------
if ($p === 'docs') {
    $f = isset($_GET['f']) ? (string)$_GET['f'] : '';
    $base = st_base_url();
    $docs = [
        'SKILL.md' => ['text/markdown', 'st_doc_skill'],
        'MANUAL.md' => ['text/markdown', 'st_doc_manual'],
        'openapi.json' => ['application/json', 'st_doc_openapi'],
    ];
    if (!isset($docs[$f])) {
        http_response_code(404);
        exit('not found');
    }
    header('Content-Type: ' . $docs[$f][0] . '; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $f . '"');
    header('Cache-Control: no-store');
    echo call_user_func($docs[$f][1], $base);
    exit;
}

// ---------- ツールのページ ----------
if ($p === '' || $p === 'tool') {
    $id = isset($_GET['t']) ? (string)$_GET['t'] : '';
    if ($p === '') {
        $ids = st_enabled_ids();
        if (!$ids) {
            header('Location: ?p=settings');
            exit;
        }
        $id = $ids[0];
    }
    if (!st_tool_enabled($id)) {
        header('Location: ?p=settings');
        exit;
    }
    $m = st_tool($id);
    if (!st_tool_configured($id)) {
        st_render('tool:' . $id, ['title' => $m['name'], 'html' => '<h1>' . h($m['name']) . '</h1><div class="msg warn">このツールはまだ設定されていません。</div>'
            . '<p><a href="?p=setup&amp;t=' . h($id) . '">設定する</a> / <a href="?p=help#' . h($id) . '">ヘルプを見る</a></p>']);
        exit;
    }
    st_tool_load($id);
    $r = call_user_func($m['page'], []);
    st_render('tool:' . $id, ['title' => $m['name'] . ' - takanawa-station', 'html' => $r['html'], 'head' => $r['head'] ?? '', 'js' => $r['js'] ?? '', 'wide' => !empty($r['wide'])]);
    exit;
}

// ---------- 各ツールの設定ページ ----------
if ($p === 'setup') {
    $id = isset($_GET['t']) ? (string)$_GET['t'] : '';
    $wiz = !empty($_GET['wiz']);
    $m = st_tool($id);
    if ($m === null || !st_tool_enabled($id)) {
        header('Location: ?p=settings');
        exit;
    }
    $saved = (array)(st_config()['tools'][$id]['config'] ?? []);
    $errors = [];
    $in = [];
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!st_csrf_ok()) {
            $errors[] = '画面の有効期限が切れました。ページを再読み込みしてもう一度入力してください。';
        }
        $new = $saved;
        foreach ($m['config'] as $fld) {
            $k = $fld['key'];
            $raw = trim((string)($_POST['f_' . $k] ?? ''));
            $in[$k] = $raw;
            if ($raw === '') {
                if (!empty($fld['required']) && empty($saved[$k])) {
                    $errors[] = $fld['label'] . ' は必須です。';
                }
                continue; // 空欄 = 現在の設定を引き継ぐ(または既定値)
            }
            if (($fld['type'] ?? '') === 'int') {
                if (!preg_match('/^\d{1,9}$/', $raw) || (int)$raw < (int)($fld['min'] ?? 0) || (int)$raw > (int)($fld['max'] ?? PHP_INT_MAX)) {
                    $errors[] = $fld['label'] . ' は' . ($fld['min'] ?? 0) . '〜' . ($fld['max'] ?? '') . 'の整数で指定してください。';
                    continue;
                }
                $new[$k] = (int)$raw;
            } else {
                if (!empty($fld['pattern']) && !preg_match($fld['pattern'], $raw)) {
                    $errors[] = $fld['pattern_msg'] ?? ($fld['label'] . ' の形式が正しくありません。');
                    continue;
                }
                $new[$k] = $raw;
            }
        }
        if (!$errors && !empty($m['check_config']) && empty($_POST['skip_check']) && ($new['api_key'] ?? '') !== ($saved['api_key'] ?? null)) {
            st_tool_load($id);
            $msg = call_user_func($m['check_config'], $new);
            if ($msg !== '') {
                $errors[] = $msg;
            }
        }
        if (!$errors) {
            $cfg = st_config();
            $cfg['tools'][$id]['enabled'] = true;
            $cfg['tools'][$id]['config'] = $new;
            if (!st_save_config($cfg)) {
                $errors[] = 'config.php に書き込めませんでした。パーミッションを確認してください。';
            } else {
                header('Location: ' . st_next_url($id, $wiz));
                exit;
            }
        }
    }
    $f = '<h1>' . h($m['name']) . ' の設定</h1>';
    if ($wiz) {
        $f .= '<div class="note">初期設定の途中です。あとで設定する場合は、下の「スキップ」を押してください(未設定の間は、画面上部に赤いバーが出ます)。</div>';
    }
    if ($errors) {
        $f .= '<div class="msg err">' . implode('<br>', array_map('h', $errors)) . '</div>';
    }
    $f .= '<form method="post" autocomplete="off">' . st_csrf_field();
    foreach ($m['config'] as $fld) {
        $k = $fld['key'];
        $has = !empty($saved[$k]);
        $isSecret = ($fld['type'] ?? '') === 'secret';
        $val = $isSecret ? '' : (isset($in[$k]) ? $in[$k] : ($saved[$k] ?? ($fld['default'] ?? '')));
        $f .= '<label>' . h($fld['label']) . (!empty($fld['required']) ? '' : '(任意)') . ($has && $isSecret ? '(空欄=引き継ぐ)' : '') . '</label>'
            . '<input type="' . (($fld['type'] ?? '') === 'int' ? 'number' : 'text') . '" name="f_' . h($k) . '" value="' . h($val) . '" spellcheck="false"'
            . (($fld['type'] ?? '') === 'int' ? ' min="' . (int)($fld['min'] ?? 0) . '" max="' . (int)($fld['max'] ?? 0) . '"' : '') . '>'
            . (!empty($fld['help']) ? '<small>' . h($fld['help']) . '</small>' : '');
    }
    if (!empty($m['check_config'])) {
        $f .= '<label style="font-weight:normal;margin-top:16px"><input type="checkbox" name="skip_check" value="1"> キーの動作確認をスキップ</label>';
    }
    $f .= '<button type="submit">保存する</button>';
    if ($wiz) {
        $f .= ' <a class="btn" style="margin-left:10px" href="' . h(st_next_url($id, true)) . '">スキップ</a>';
    }
    $f .= '</form><p class="note"><a href="?p=help#' . h($id) . '">この設定のヘルプ</a></p>';
    st_render('settings', ['title' => $m['name'] . ' の設定', 'html' => $f]);
    exit;
}

// ---------- ヘルプ ----------
if ($p === 'help') {
    $o = '<h1>ヘルプ</h1>'
        . '<h2 style="border:0;padding:0">takanawa-station とは</h2>'
        . '<p>あなた自身のサーバーに置く、AIのための小さな中継所です。AIが直接読めない外部サービスのデータを、このサーバーを通して、安全に取得します。外部サービスのキーも、トークンも、作者のサーバーには送られません。</p>'
        . '<h2>最初にやること</h2><ol>'
        . '<li>「設定」タブで、使うツールにチェックを入れる(あとから追加・外せます)。</li>'
        . '<li>ツールごとの設定ページで、外部サービスのキーなどを入れる(上部に赤いバーが出ているものが、未設定です)。</li>'
        . '<li>「設定」タブの「AI連携用ファイル」から <code>SKILL.md</code> などをダウンロードして、AIに渡す。</li>'
        . '<li>AIごとに、トークンを発行して渡す(ネットワークシークレットや環境変数。チャットには貼らない)。</li></ol>'
        . '<h2>トークンについて</h2><p>トークンは全ツール共通で、AIごとに発行できます。サーバーには、元に戻せない形(ハッシュ)でしか保存されません。発行直後の画面でしか値を見られないので、その場で控えてください。無くしたら、取り消して発行し直します。</p>'
        . '<h2>Claudeのチャット(claude.ai)から使う</h2><p>claude.ai の「カスタムコネクタ」に、設定ページの「サーバー情報」にある <b>MCP のURL</b>(<code>…/mcp/</code>)を登録します。追加の画面で、サインイン方法を「APIキー」、送り方を「カスタムヘッダー」の <code>x-api-token</code> にして、新しく発行したトークンを貼ってください(<code>Authorization: Bearer</code> は、サーバーによっては届きません)。トークンはその欄にだけ入れ、チャットには貼りません。保存した認証情報は再表示できないので、変えるときは、コネクタを削除して追加し直します。「接続済み」と出ても、トークンが正しいとは限りません。チャットで残りの上限(<code>yt_quota</code>)を呼んで、確かめてください。</p>'
        . '<p>トークンは、ヘッダー <code>X-Api-Token: &lt;トークン&gt;</code> で送るのがおすすめです(どのサーバーでも届きます)。標準の <code>Authorization: Bearer</code> は、一部のレンタルサーバーで、サーバー側に捨てられて届かないことがあります。AIの環境の「ネットワークシークレット」にも、ヘッダー名 <code>X-Api-Token</code>(プレフィックスなし)で登録してください。</p>';
    foreach (st_enabled_ids() as $id) {
        $m = st_tool($id);
        $o .= '<h2 id="' . h($id) . '">' . h($m['name']) . '</h2><p>' . h($m['summary']) . '</p>';
        foreach ((array)($m['help'] ?? []) as $para) {
            $o .= '<p>' . $para . '</p>';
        }
    }
    st_render('help', ['title' => 'ヘルプ', 'html' => $o]);
    exit;
}

// ---------- 設定ページ ----------
if ($p === 'settings') {
    $msgs = [];
    $issued = [];
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $do = (string)($_POST['do'] ?? '');
        if (!st_csrf_ok()) {
            $msgs[] = ['err', '画面の有効期限が切れました。ページを再読み込みしてもう一度操作してください。'];
        } elseif ($do === 'tools') {
            $cfg = st_config();
            $checked = isset($_POST['enabled']) && is_array($_POST['enabled']) ? array_map('strval', $_POST['enabled']) : [];
            $goSetup = null;
            foreach (st_tools() as $id => $m) {
                $was = !empty($cfg['tools'][$id]['enabled']);
                $now = in_array($id, $checked, true);
                $cfg['tools'][$id]['enabled'] = $now;
                if ($now && !$was && $goSetup === null && !st_tool_configured($id)) {
                    $goSetup = $id;
                }
            }
            if (st_save_config($cfg)) {
                header('Location: ' . ($goSetup !== null ? '?p=setup&t=' . rawurlencode($goSetup) . '&wiz=1' : '?p=settings'));
                exit;
            }
            $msgs[] = ['err', 'config.php に書き込めませんでした。'];
        } elseif ($do === 'token_new') {
            $tokens = st_tokens();
            foreach (preg_split('/[\s,、]+/u', (string)($_POST['token_names'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $nm) {
                if (!preg_match('/^[A-Za-z0-9_\-]{1,20}$/', $nm)) {
                    $msgs[] = ['err', 'トークン名は英数字・ハイフン・アンダースコアの1〜20文字にしてください: ' . $nm];
                } elseif (isset($tokens[$nm])) {
                    $msgs[] = ['err', 'トークン名が重複しています: ' . $nm];
                } else {
                    [$plain, $info] = st_new_token();
                    $tokens[$nm] = $info;
                    $issued[$nm] = $plain;
                }
            }
            if ($issued && !st_save_tokens($tokens)) {
                $issued = [];
                $msgs[] = ['err', 'tokens.php に書き込めませんでした。'];
            }
        } elseif ($do === 'token_revoke') {
            $tokens = st_tokens();
            $n = 0;
            foreach ((array)($_POST['revoke'] ?? []) as $nm) {
                if (isset($tokens[$nm])) {
                    unset($tokens[$nm]);
                    $n++;
                }
            }
            if ($n && st_save_tokens($tokens)) {
                header('Location: ?p=settings');
                exit;
            }
        } elseif ($do === 'log_clear') {
            st_comm_clear();
            $msgs[] = ['ok', '通信ログを消しました。'];
        } elseif ($do === 'basic') {
            $user = trim((string)($_POST['user'] ?? ''));
            $pass = (string)($_POST['pass'] ?? '');
            if (!preg_match('/^[A-Za-z0-9_.\-]{1,32}$/', $user)) {
                $msgs[] = ['err', 'Basic認証のIDは英数字と . _ - の1〜32文字で入力してください。'];
            } elseif (!preg_match('/^[\x21-\x7E]{12,64}$/', $pass)) {
                $msgs[] = ['err', 'Basic認証のパスワードは半角英数字・記号の12〜64文字(空白なし)で入力してください。'];
            } elseif ($pass !== (string)($_POST['pass2'] ?? '')) {
                $msgs[] = ['err', 'パスワード(確認)が一致しません。'];
            } elseif (@file_put_contents(st_root() . '/.htpasswd', $user . ':' . st_apr1_md5($pass, st_random_salt()) . "\n", LOCK_EX) === false) {
                $msgs[] = ['err', '.htpasswd に書き込めませんでした。'];
            } else {
                @chmod(st_root() . '/.htpasswd', 0644);
                $msgs[] = ['ok', 'Basic認証のID・パスワードを変更しました。次の画面から、新しいものを聞かれます。'];
            }
        }
    }

    $o = '<h1>設定</h1>';
    foreach ($msgs as $mm) {
        $o .= '<div class="msg ' . $mm[0] . '">' . h($mm[1]) . '</div>';
    }
    if ($issued) {
        $o .= '<div class="msg warn"><b>APIトークン(この画面で1度だけ表示します。今すぐ控えてください)</b>';
        foreach ($issued as $nm => $plain) {
            $o .= '<div class="tok"><b>' . h($nm) . '</b><br><code>' . h($plain) . '</code></div>';
        }
        $o .= '<small>サーバーにはハッシュしか残らないため、紛失したら再発行になります。この画面を再読み込みすると、同じ操作を繰り返してしまうので、リンクから移動してください。</small></div>';
    }

    // ツール
    $o .= '<h2 style="border:0;padding:0">ツール</h2><form method="post">' . st_csrf_field() . '<input type="hidden" name="do" value="tools">';
    foreach (st_tools() as $id => $m) {
        $on = st_tool_enabled($id);
        $o .= '<div class="row2"><label style="margin:0;font-weight:normal"><input type="checkbox" name="enabled[]" value="' . h($id) . '"' . ($on ? ' checked' : '') . '> <b>' . h($m['name']) . '</b>'
            . ($on ? (st_tool_configured($id) ? '<span class="tag g">設定済み</span>' : '<span class="tag r">未設定</span>') : '<span class="tag n">入れていない</span>')
            . '<br><small>' . h($m['summary']) . '</small></label>'
            . ($on ? '<a href="?p=setup&amp;t=' . h($id) . '">設定</a>' : '') . '</div>';
    }
    $o .= '<button type="submit">チェックを反映する</button></form>';

    // トークン
    $tokens = st_tokens();
    $o .= '<h2>AI用 APIトークン(全ツール共通)</h2>';
    if ($tokens) {
        $o .= '<form method="post">' . st_csrf_field() . '<input type="hidden" name="do" value="token_revoke"><div class="note">発行済み(値は保存していないため表示できません):</div>';
        foreach ($tokens as $nm => $info) {
            $o .= '<label style="font-weight:normal;margin-top:4px"><input type="checkbox" name="revoke[]" value="' . h($nm) . '"> 取り消す: <b>' . h($nm) . '</b>(発行 ' . h($info['created'] ?? '-') . ')</label>';
        }
        $o .= '<button type="submit">チェックしたトークンを取り消す</button></form>';
    } else {
        $o .= '<div class="note">発行済みのトークンはありません。</div>';
    }
    $o .= '<form method="post">' . st_csrf_field() . '<input type="hidden" name="do" value="token_new">'
        . '<label>新しく発行するトークンの名前(複数はカンマ区切り)</label><input type="text" name="token_names" placeholder="例: claude, gemini, chatgpt" spellcheck="false">'
        . '<small>AIごとに分けると、漏れた疑いのあるものだけ取り消せます。</small><button type="submit">発行する</button></form>';

    // AI連携用ファイル
    $o .= '<h2>AI連携用ファイル(いま入っているツールに合わせて、その場で作ります)</h2><ul>'
        . '<li><a href="?p=docs&amp;f=SKILL.md">SKILL.md</a>(Claude用スキル。<code>takanawa-station/SKILL.md</code> として配置)</li>'
        . '<li><a href="?p=docs&amp;f=MANUAL.md">MANUAL.md</a>(どのAIにも貼れる使い方マニュアル)</li>'
        . '<li><a href="?p=docs&amp;f=openapi.json">openapi.json</a>(ChatGPTのActions等に読み込ませるAPI仕様書)</li></ul>'
        . '<div class="note">ツールを足したり、設定を変えたら、もう一度ダウンロードしてください。トークンはファイルに含まれません。</div>';

    // Basic認証
    $o .= '<h2>この管理画面の Basic認証</h2><form method="post" autocomplete="off">' . st_csrf_field() . '<input type="hidden" name="do" value="basic">'
        . '<label>ID</label><input type="text" name="user" spellcheck="false"><label>パスワード(半角12文字以上)</label><input type="password" name="pass">'
        . '<label>パスワード(確認)</label><input type="password" name="pass2"><button type="submit">変更する</button></form>';

    // サーバー情報
    $o .= '<h2>サーバー情報</h2><table>'
        . '<tr><td>管理画面</td><td><code>' . h(st_base_url() . '/') . '</code></td></tr>'
        . '<tr><td>API</td><td><code>' . h(st_base_url() . '/api/') . '</code></td></tr>'
        . '<tr><td>MCP(Claudeのチャット用)</td><td><code>' . h(st_base_url() . '/mcp/') . '</code></td></tr>'
        . '<tr><td>PHP</td><td>' . h(PHP_VERSION) . '</td></tr><tr><td>HTTPS</td><td>' . (st_is_https() ? 'はい' : 'いいえ') . '</td></tr>'
        . '<tr><td>バージョン</td><td>' . h(ST_VERSION) . '</td></tr></table>';
    // 通信ログ(折りたたみ)
    $log = st_comm_read();
    $o .= '<h2>通信ログ(直近' . ST_COMMLOG_MAX . '件)</h2><details><summary>開く(' . count($log) . '件)</summary>'
        . '<div class="note">API と MCP に届いた通信の記録です。トークンの値は記録していません(ヘッダーが「あったか」だけ)。'
        . 'サーバーの手前(WAF・Basic認証など)で止められた通信は、ここには残りません。「届いているはずなのに無い」こと自体が手がかりになります。</div>';
    if (!$log) {
        $o .= '<p class="note">まだ記録がありません。</p>';
    } else {
        $o .= '<div style="overflow-x:auto"><table><tr><th>時刻</th><th>入口</th><th>要求</th><th>X-Api-Token</th><th>Authorization</th><th>認証</th><th>状態</th><th>失敗回数</th><th>応答(先頭)</th><th>要求の形</th><th>User-Agent / IP / Origin</th></tr>';
        foreach ($log as $e) {
            $o .= '<tr><td>' . h($e['t'] ?? '') . '</td><td>' . h(($e['ep'] ?? '') . ' ' . ($e['http'] ?? '')) . '</td><td>' . h($e['req'] ?? '')
                . '</td><td>' . (!empty($e['x_api_token']) ? 'あり' : 'なし') . '</td><td>' . (!empty($e['authorization']) ? 'あり' : 'なし')
                . (!empty($e['query_token']) ? ' / URL' : '') . '</td><td>' . h($e['auth'] ?? '') . '</td><td>' . h((string)($e['status'] ?? ''))
                . '</td><td>' . h((string)($e['fails'] ?? '')) . '</td><td style="word-break:break-all;max-width:22em">' . h($e['resp'] ?? '')
                . '</td><td style="word-break:break-all;max-width:16em">' . h($e['uri'] ?? '') . '<br>' . h($e['proto'] ?? '') . ' / Accept: ' . h($e['accept'] ?? '') . '<br>Content-Type: ' . h($e['ctype'] ?? '') . ' / 長さ: ' . h($e['clen'] ?? '')
                . '</td><td style="word-break:break-all;max-width:16em">' . h($e['ua'] ?? '') . '<br>' . h($e['ip'] ?? '') . (!empty($e['origin']) ? '<br>Origin: ' . h($e['origin']) : '') . '</td></tr>';
        }
        $o .= '</table></div><form method="post" style="margin-top:.6em">' . st_csrf_field() . '<input type="hidden" name="do" value="log_clear"><button type="submit">ログを消す</button></form>';
    }
    $o .= '</details>';
    st_render('settings', ['title' => '設定 - takanawa-station', 'html' => $o]);
    exit;
}

header('Location: ?p=settings');
