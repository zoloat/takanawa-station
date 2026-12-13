<?php
// YouTube ツールの API 処理(station の api/index.php から呼ばれる)。
// 入力の検査は station が紹介ファイル(tool.php)の宣言に従って済ませている。

function yt_api_video_view(array $v, bool $full, bool $thumbs = false): array
{
    $o = [
        'id' => $v['id'],
        'url' => $v['url'],
        'title' => $v['title'],
        'publishedAt' => $v['publishedAt'],
        'views' => $v['views'],
        'likes' => $v['likes'],
        'commentCount' => $v['comments'],
        'durationSeconds' => $v['seconds'],
    ];
    if ($full) {
        $o['channelId'] = $v['channelId'];
        $o['channelTitle'] = $v['channelTitle'];
        $o['description'] = $v['description'];
        $o['tags'] = $v['tags'];
        $o['categoryId'] = $v['categoryId'];
        $o['language'] = $v['language'];
    }
    if ($thumbs) {
        $o['thumbnails'] = $v['thumbnails'];
    }
    return $o;
}

/** @return array レスポンスの data 部分 */
function yt_api_handle(string $action, array $p): array
{
    $thumbs = !empty($p['thumbnails']);
    switch ($action) {
        case 'channel':
            $ch = yt_resolve_channel($p['q']);
            unset($ch['uploads'], $ch['subsHidden']);
            if (!$thumbs) {
                unset($ch['thumbnails']);
            }
            $ch['subscribers'] = $ch['subs'];
            $ch['subscribersHidden'] = $ch['subs'] === null;
            unset($ch['subs']);
            return $ch;

        case 'videos':
            $limit = $p['limit'];
            $full = ($p['detail'] ?? '') === 'full';
            $ch = yt_resolve_channel($p['q']);
            $videos = yt_fetch_videos($ch['uploads'], $limit);
            return [
                'channel' => ['id' => $ch['id'], 'url' => $ch['url'], 'title' => $ch['title'], 'handle' => $ch['handle']],
                'requestedLimit' => $limit,
                'count' => count($videos),
                'order' => 'newest_first',
                'videos' => array_map(static function ($v) use ($full, $thumbs) {
                    return yt_api_video_view($v, $full, $thumbs);
                }, $videos),
            ];

        case 'video':
            return yt_api_video_view(yt_fetch_video(yt_parse_video_input($p['q'])), true, $thumbs);

        case 'comments':
            $vid = yt_parse_video_input($p['q']);
            $comments = yt_fetch_comments($vid, $p['limit'], $p['order']);
            return [
                'videoId' => $vid,
                'requestedLimit' => $p['limit'],
                'order' => $p['order'],
                'count' => count($comments),
                'comments' => $comments,
            ];
    }
    throw new YtException('未対応の action です: ' . $action, 400, 'bad_request');
}

/** 設定ページの「動作確認」(YouTube公式チャンネルを1件引く = 1ユニット)。問題なければ空文字。 */
function yt_check_config(array $cfg): string
{
    $key = (string)($cfg['api_key'] ?? '');
    $base = isset($cfg['api_base']) && $cfg['api_base'] !== '' ? rtrim((string)$cfg['api_base'], '/') : YT_DEFAULT_BASE;
    $url = $base . '/channels?part=id&id=UC_x5XG1OV2P6uZZ5FSM9Ttw&key=' . rawurlencode($key);
    [$status, $body, $err] = yt_http($url);
    if ($err !== '') {
        return 'YouTube API に接続できませんでした(' . str_replace($key, '***', $err) . ')。サーバーの外部通信を確認するか、「動作確認をスキップ」にチェックしてください。';
    }
    $j = json_decode($body, true);
    if (is_array($j) && isset($j['items'])) {
        return '';
    }
    $msg = is_array($j) && isset($j['error']['message']) ? $j['error']['message'] : '不明な応答';
    return 'APIキーを確認できませんでした: ' . str_replace($key, '***', (string)$msg);
}
