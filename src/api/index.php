<?php
// AI向け JSON API(全ツール共通の入口)。Basic認証の対象外で、代わりにトークン認証を行う。
// GET ?tool=<ツール名>&action=<操作>&<引数>...   /   GET ?action=tools
// 認証: X-Api-Token ヘッダー(推奨・どのサーバーでも届く) / Authorization: Bearer <token>(一部のサーバーでは届かない) / ?token=(ヘッダーを付けられないツール用)

require dirname(__DIR__) . '/core/core.php';
require dirname(__DIR__) . '/core/call.php';

@set_time_limit(90);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
// CORS は意図的に許可しない(他サイトのブラウザJSから読ませない)

$ctxTool = null;
$ctxAction = null;
st_comm_begin('api');

function api_out(int $http, array $body): void
{
    http_response_code($http);
    $j = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    st_comm_end($http, (string)$j);
    echo $j;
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

try {
    if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
        header('Allow: GET, HEAD');
        api_error(405, 'method_not_allowed', 'GET で呼び出してください。');
    }
    date_default_timezone_set((string)st_config()['timezone']);
    st_authenticate();

    // --- 以降は認証済み ---
    $tool = isset($_GET['tool']) && !is_array($_GET['tool']) ? trim((string)$_GET['tool']) : '';
    $action = isset($_GET['action']) && !is_array($_GET['action']) ? trim((string)$_GET['action']) : '';
    $ctxAction = $action !== '' ? $action : null;
    st_comm_set('req', ($tool !== '' ? $tool . ' / ' : '') . ($action !== '' ? $action : '-'));

    if ($action === 'tools' && $tool === '') {
        api_out(200, ['ok' => true, 'action' => 'tools', 'data' => ['tools' => st_tools_status()], 'fetchedAt' => date('c')]);
    }
    $ctxTool = $tool !== '' ? $tool : null;
    $r = st_call($tool, $action, $_GET);
    $out = ['ok' => true, 'tool' => $tool, 'action' => $action];
    if ($r['data'] !== null) {
        $out['data'] = $r['data'];
    }
    $out['fetchedAt'] = date('c');
    $out['quota'] = $r['quota'];
    api_out(200, $out);
} catch (StException $e) {
    // 呼び出し前の確認で弾いた失敗には、残りの上限を付けない(従来どおり)。tool 不明のときは tool も付けない
    if ($e->errCode === 'unknown_tool') {
        $ctxTool = null;
    }
    $pre = in_array($e->errCode, ['unknown_tool', 'tool_not_enabled', 'not_configured', 'unknown_action'], true);
    api_error($e->http, $e->errCode, $e->getMessage(), $pre ? null : st_quota_or_null($ctxTool));
} catch (Throwable $e) {
    api_error(500, 'internal_error', '予期しないエラーが発生しました。');
}
