<?php
// YouTube Data API ラッパー + 自前クォータ管理。PHP 7.4 以上。

const YT_DEFAULT_BASE = 'https://www.googleapis.com/youtube/v3';
const YT_MAX_VIDEOS = 50;      // 画面(人間用)の標準件数 = APIの1ページぶん
const YT_MAX_LIMIT = 500;      // limit の上限(画面・API共通)
const YT_DEFAULT_DAILY = 8000; // 自前の1日上限(Google本来の上限は10,000ユニット)

/** station 共通の例外を、このツール用の名前で使う */
class YtException extends StException
{
}

/** このツールの設定(APIキー・1日の上限など) */
function yt_config(): array
{
    $cfg = st_tool_cfg('yt');
    if (empty($cfg['api_key'])) {
        throw new YtException('YouTube ツールが未設定です(APIキーがありません)。設定ページで入力してください。', 503, 'not_configured');
    }
    return $cfg;
}

function yt_quota_status(): array
{
    return st_quota_status('yt');
}

function yt_quota_charge(int $n): void
{
    st_quota_charge('yt', $n);
}

// ---------- HTTP ----------

/** @return array{0:int,1:string,2:string} [HTTPステータス, 本文, 通信エラー] */
function yt_http(string $url): array
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);
        $body = curl_exec($ch);
        $err = $body === false ? curl_error($ch) : '';
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [$status, $body === false ? '' : (string)$body, $err];
    }
    $ctx = stream_context_create(['http' => ['timeout' => 20, 'ignore_errors' => true, 'header' => "Accept: application/json\r\n"]]);
    $body = @file_get_contents($url, false, $ctx);
    $status = 0;
    if (isset($http_response_header[0]) && preg_match('#\s(\d{3})\s#', $http_response_header[0], $m)) {
        $status = (int)$m[1];
    }
    return [$status, $body === false ? '' : (string)$body, $body === false ? '通信に失敗しました' : ''];
}

function yt_mask(string $s): string
{
    $cfg = yt_config();
    return str_replace((string)$cfg['api_key'], '***', $s);
}

function yt_request(string $endpoint, array $params): array
{
    $cfg = yt_config();
    $base = isset($cfg['api_base']) ? (string)$cfg['api_base'] : YT_DEFAULT_BASE;
    $params['key'] = $cfg['api_key'];
    $url = rtrim($base, '/') . '/' . $endpoint . '?' . http_build_query($params);

    yt_quota_charge(1); // list系は1ユニット。失敗した呼び出しもGoogle側では消費されるので先に数える
    [$status, $body, $err] = yt_http($url);
    if ($err !== '') {
        throw new YtException('YouTube API に接続できませんでした: ' . yt_mask($err), 502, 'upstream_unreachable');
    }
    $json = json_decode($body, true);
    if ($status >= 200 && $status < 300 && is_array($json)) {
        return $json;
    }

    $reason = is_array($json) && isset($json['error']['errors'][0]['reason']) ? (string)$json['error']['errors'][0]['reason'] : '';
    $message = is_array($json) && isset($json['error']['message']) ? (string)$json['error']['message'] : '';
    switch ($reason) {
        case 'quotaExceeded':
        case 'dailyLimitExceeded':
            throw new YtException('YouTube API の1日のクォータ上限に達しました。日付が変わる(太平洋時間0時)まで待ってから再度お試しください。', 429, 'google_quota_exceeded');
        case 'keyInvalid':
            throw new YtException('APIキーが無効です。設定ページでAPIキーを入れ直してください。', 502, 'api_key_invalid');
        case 'accessNotConfigured':
            throw new YtException('このAPIキーのプロジェクトで YouTube Data API v3 が有効になっていません。', 502, 'api_not_enabled');
        case 'ipRefererBlocked':
            throw new YtException('APIキーの制限(IP/リファラー)により拒否されました。キー側の制限設定を確認してください。', 502, 'api_key_restricted');
        case 'playlistNotFound':
            throw new YtException('playlistNotFound', 404, 'not_found');
        case 'commentsDisabled':
            throw new YtException('この動画はコメントが無効になっています。', 403, 'comments_disabled');
        case 'videoNotFound':
            throw new YtException('動画が見つかりませんでした。', 404, 'not_found');
    }
    throw new YtException(yt_mask('YouTube APIエラー (HTTP ' . $status . ')' . ($message !== '' ? ': ' . $message : '')), 502, 'upstream_error');
}

// ---------- 入力の解釈 ----------

/** 入力(URL / ID / @handle)から検索条件を決める */
function yt_parse_channel_input(string $input): array
{
    $s = trim($input);
    if ($s === '') {
        throw new YtException('チャンネルURL・ID・@handle を入力してください。', 400, 'bad_request');
    }
    if (preg_match('/^UC[\w-]{22}$/', $s)) {
        return ['id', $s];
    }
    if ($s[0] === '@') {
        return ['forHandle', $s];
    }
    if (preg_match('#^(?:https?://)?(?:www\.|m\.)?youtube\.com/(.*)$#i', $s, $m)) {
        $path = parse_url('https://x/' . $m[1], PHP_URL_PATH);
        $path = rawurldecode((string)$path);
        if (preg_match('#^/channel/(UC[\w-]{22})#', $path, $p)) {
            return ['id', $p[1]];
        }
        if (preg_match('#^/(@[^/]+)#u', $path, $p)) {
            return ['forHandle', $p[1]];
        }
        if (preg_match('#^/user/([^/]+)#', $path, $p)) {
            return ['forUsername', $p[1]];
        }
        throw new YtException('このURL形式は対応していません。チャンネルID(UC…)・@handle・/channel/… のURLを使ってください。', 400, 'unsupported_input');
    }
    if (preg_match('/^[\w.\-]{3,30}$/', $s)) {
        return ['forHandle', '@' . $s];
    }
    throw new YtException('入力を解釈できませんでした。チャンネルID(UC…)・@handle・チャンネルURLのいずれかを入力してください。', 400, 'bad_request');
}

/** 動画URL / 動画ID から動画IDを取り出す */
function yt_parse_video_input(string $input): string
{
    $s = trim($input);
    if (preg_match('/^[\w-]{11}$/', $s)) {
        return $s;
    }
    if (preg_match('#^(?:https?://)?(?:www\.|m\.|music\.)?(?:youtube\.com|youtu\.be)/(.*)$#i', $s, $m)) {
        $url = parse_url('https://x/' . $m[1]);
        $path = (string)($url['path'] ?? '');
        parse_str((string)($url['query'] ?? ''), $q);
        if (isset($q['v']) && preg_match('/^[\w-]{11}$/', (string)$q['v'])) {
            return (string)$q['v'];
        }
        if (preg_match('#^/?(?:shorts/|live/|embed/|v/)?([\w-]{11})(?:/|$)#', $path, $p)) {
            return $p[1];
        }
    }
    throw new YtException('動画URLまたは動画ID(11文字)を指定してください。', 400, 'bad_request');
}

function yt_int($v): ?int
{
    return ($v === null || $v === '') ? null : (int)$v;
}

// ---------- 取得 ----------

function yt_resolve_channel(string $input): array
{
    [$kind, $value] = yt_parse_channel_input($input);
    $res = yt_request('channels', [
        'part' => 'snippet,statistics,contentDetails',
        $kind => $value,
    ]);
    if (empty($res['items'][0])) {
        throw new YtException('チャンネルが見つかりませんでした。入力を確認してください。', 404, 'not_found');
    }
    $it = $res['items'][0];
    $st = $it['statistics'] ?? [];
    return [
        'id' => (string)$it['id'],
        'url' => 'https://www.youtube.com/channel/' . $it['id'],
        'title' => (string)($it['snippet']['title'] ?? ''),
        'handle' => (string)($it['snippet']['customUrl'] ?? ''),
        'description' => (string)($it['snippet']['description'] ?? ''),
        'country' => isset($it['snippet']['country']) ? (string)$it['snippet']['country'] : null,
        'publishedAt' => (string)($it['snippet']['publishedAt'] ?? ''),
        'subs' => !empty($st['hiddenSubscriberCount']) ? null : yt_int($st['subscriberCount'] ?? null),
        'subsHidden' => !empty($st['hiddenSubscriberCount']),
        'views' => yt_int($st['viewCount'] ?? null),
        'videoCount' => yt_int($st['videoCount'] ?? null),
        'uploads' => (string)($it['contentDetails']['relatedPlaylists']['uploads'] ?? ''),
        'thumbnails' => yt_thumbs($it['snippet']['thumbnails'] ?? []),
    ];
}

function yt_duration_seconds(string $iso): int
{
    if (!preg_match('/^P(?:(\d+)D)?T?(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?$/', $iso, $m)) {
        return 0;
    }
    return ((int)($m[1] ?? 0)) * 86400 + ((int)($m[2] ?? 0)) * 3600 + ((int)($m[3] ?? 0)) * 60 + (int)($m[4] ?? 0);
}

/** snippet.thumbnails を { default, medium, high, standard, maxres } のURL付きで返す(httpsのみ) */
function yt_thumbs(array $t, string $videoId = ''): array
{
    $out = [];
    foreach (['default', 'medium', 'high', 'standard', 'maxres'] as $k) {
        if (!empty($t[$k]['url']) && strpos((string)$t[$k]['url'], 'https://') === 0) {
            $out[$k] = ['url' => (string)$t[$k]['url'], 'width' => yt_int($t[$k]['width'] ?? null), 'height' => yt_int($t[$k]['height'] ?? null)];
        }
    }
    if (!isset($out['medium']) && preg_match('/^[\w-]{11}$/', $videoId)) {
        $out['medium'] = ['url' => 'https://i.ytimg.com/vi/' . $videoId . '/mqdefault.jpg', 'width' => 320, 'height' => 180];
    }
    return $out;
}

function yt_normalize_video(array $it): array
{
    $st = $it['statistics'] ?? [];
    return [
        'id' => (string)$it['id'],
        'url' => 'https://www.youtube.com/watch?v=' . $it['id'],
        'title' => (string)($it['snippet']['title'] ?? ''),
        'description' => (string)($it['snippet']['description'] ?? ''),
        'publishedAt' => (string)($it['snippet']['publishedAt'] ?? ''),
        'channelId' => (string)($it['snippet']['channelId'] ?? ''),
        'channelTitle' => (string)($it['snippet']['channelTitle'] ?? ''),
        'tags' => array_values($it['snippet']['tags'] ?? []),
        'categoryId' => isset($it['snippet']['categoryId']) ? (string)$it['snippet']['categoryId'] : null,
        'language' => isset($it['snippet']['defaultAudioLanguage']) ? (string)$it['snippet']['defaultAudioLanguage'] : (isset($it['snippet']['defaultLanguage']) ? (string)$it['snippet']['defaultLanguage'] : null),
        'views' => yt_int($st['viewCount'] ?? null),
        'likes' => yt_int($st['likeCount'] ?? null),
        'comments' => yt_int($st['commentCount'] ?? null),
        'seconds' => yt_duration_seconds((string)($it['contentDetails']['duration'] ?? '')),
        'thumbnails' => yt_thumbs($it['snippet']['thumbnails'] ?? [], (string)$it['id']),
    ];
}

/** 動画ID(最大50個)をまとめて1回で取得し、渡した順に返す */
function yt_videos_by_ids(array $ids): array
{
    if (!$ids) {
        return [];
    }
    $res = yt_request('videos', [
        'part' => 'snippet,statistics,contentDetails',
        'id' => implode(',', $ids),
        'maxResults' => 50,
    ]);
    $byId = [];
    foreach ($res['items'] ?? [] as $it) {
        $byId[$it['id']] = yt_normalize_video($it);
    }
    $out = [];
    foreach ($ids as $id) {
        if (isset($byId[$id])) {
            $out[] = $byId[$id];
        }
    }
    return $out;
}

/** 最新の動画を最大 $limit 件(新しい順)。50件ごとに次ページを辿る(1ページ=2ユニット) */
function yt_fetch_videos(string $uploadsPlaylistId, int $limit = YT_MAX_VIDEOS): array
{
    if ($uploadsPlaylistId === '') {
        return [];
    }
    $limit = max(1, min(YT_MAX_LIMIT, $limit));
    $videos = [];
    $page = null;
    while (count($videos) < $limit) {
        $params = [
            'part' => 'contentDetails',
            'playlistId' => $uploadsPlaylistId,
            'maxResults' => min(50, $limit - count($videos)),
        ];
        if ($page) {
            $params['pageToken'] = $page;
        }
        try {
            $pl = yt_request('playlistItems', $params);
        } catch (YtException $e) {
            if ($e->getMessage() === 'playlistNotFound') {
                break;
            }
            throw $e;
        }
        $ids = [];
        foreach ($pl['items'] ?? [] as $item) {
            $vid = $item['contentDetails']['videoId'] ?? '';
            if (preg_match('/^[\w-]{11}$/', $vid)) {
                $ids[] = $vid;
            }
        }
        $videos = array_merge($videos, yt_videos_by_ids($ids));
        $page = $pl['nextPageToken'] ?? null;
        if (!$page) {
            break;
        }
    }
    return array_slice($videos, 0, $limit);
}

function yt_fetch_video(string $videoId): array
{
    $v = yt_videos_by_ids([$videoId]);
    if (!$v) {
        throw new YtException('動画が見つかりませんでした(非公開・削除済みの可能性があります)。', 404, 'not_found');
    }
    return $v[0];
}

/** トップレベルコメントを最大 $limit 件(100件ごとに次ページ=1ユニット) */
function yt_fetch_comments(string $videoId, int $limit, string $order): array
{
    $limit = max(1, min(YT_MAX_LIMIT, $limit));
    $out = [];
    $page = null;
    while (count($out) < $limit) {
        $params = [
            'part' => 'snippet',
            'videoId' => $videoId,
            'maxResults' => min(100, $limit - count($out)),
            'order' => $order,
            'textFormat' => 'plainText',
        ];
        if ($page) {
            $params['pageToken'] = $page;
        }
        $res = yt_request('commentThreads', $params);
        foreach ($res['items'] ?? [] as $it) {
            $s = $it['snippet']['topLevelComment']['snippet'] ?? [];
            $out[] = [
                'id' => (string)$it['id'],
                'author' => (string)($s['authorDisplayName'] ?? ''),
                'authorChannelId' => $s['authorChannelId']['value'] ?? null,
                'text' => (string)($s['textDisplay'] ?? ''),
                'likes' => yt_int($s['likeCount'] ?? null),
                'publishedAt' => (string)($s['publishedAt'] ?? ''),
                'updatedAt' => (string)($s['updatedAt'] ?? ''),
                'replyCount' => yt_int($it['snippet']['totalReplyCount'] ?? 0),
            ];
        }
        $page = $res['nextPageToken'] ?? null;
        if (!$page) {
            break;
        }
    }
    return array_slice($out, 0, $limit);
}

/** 直近動画の簡易集計 */
function yt_stats(array $videos): array
{
    $n = count($videos);
    $views = [];
    $sumViews = 0;
    $likeViews = 0;
    $likes = 0;
    $cmtViews = 0;
    $cmts = 0;
    foreach ($videos as $v) {
        if ($v['views'] !== null) {
            $views[] = $v['views'];
            $sumViews += $v['views'];
            if ($v['likes'] !== null) {
                $likes += $v['likes'];
                $likeViews += $v['views'];
            }
            if ($v['comments'] !== null) {
                $cmts += $v['comments'];
                $cmtViews += $v['views'];
            }
        }
    }
    sort($views);
    $cnt = count($views);
    $median = $cnt === 0 ? null : ($cnt % 2 ? $views[intdiv($cnt, 2)] : ($views[$cnt / 2 - 1] + $views[$cnt / 2]) / 2);

    $perWeek = null;
    if ($n >= 2) {
        $newest = strtotime($videos[0]['publishedAt']);
        $oldest = strtotime($videos[$n - 1]['publishedAt']);
        $days = ($newest - $oldest) / 86400;
        if ($days > 0) {
            $perWeek = ($n - 1) / $days * 7;
        }
    }
    return [
        'count' => $n,
        'avgViews' => $cnt ? $sumViews / $cnt : null,
        'medianViews' => $median,
        'likeRate' => $likeViews > 0 ? $likes / $likeViews : null,
        'commentRate' => $cmtViews > 0 ? $cmts / $cmtViews : null,
        'perWeek' => $perWeek,
        'latest' => $n ? $videos[0]['publishedAt'] : null,
        'maxViews' => $views ? max($views) : 0,
    ];
}
