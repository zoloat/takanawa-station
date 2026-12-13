<?php
// A4 1枚に収まるレポートの描画。

function rp_date(string $iso, string $tz): string
{
    if ($iso === '') {
        return '-';
    }
    $d = new DateTime($iso);
    $d->setTimezone(new DateTimeZone($tz));
    return $d->format('Y-m-d');
}

function rp_num(?float $n): string
{
    return $n === null ? '-' : number_format($n);
}

/** 1.2万 / 3.4億 の日本式表記 */
function rp_short(?float $n): string
{
    if ($n === null) {
        return '-';
    }
    if ($n >= 100000000) {
        return round($n / 100000000, 2) . '億';
    }
    if ($n >= 10000) {
        return round($n / 10000, 1) . '万';
    }
    return number_format($n);
}

function rp_pct(?float $r): string
{
    return $r === null ? '-' : number_format($r * 100, 2) . '%';
}

function rp_duration(int $sec): string
{
    $hh = intdiv($sec, 3600);
    $mm = intdiv($sec % 3600, 60);
    $ss = $sec % 60;
    return $hh > 0 ? sprintf('%d:%02d:%02d', $hh, $mm, $ss) : sprintf('%d:%02d', $mm, $ss);
}

function rp_cols_all(): array
{
    return ['date', 'title', 'views', 'likes', 'comments', 'length', 'url'];
}

function rp_copy_text(array $ch, array $videos, array $stats, string $tz, string $fetchedAt, array $cols): string
{
    $t = "チャンネル: {$ch['title']} ({$ch['id']}) https://www.youtube.com/channel/{$ch['id']}\n";
    $t .= '登録者数: ' . ($ch['subs'] === null ? '非公開' : $ch['subs']) . ' / 総再生数: ' . ($ch['views'] ?? '-') . ' / 動画数: ' . ($ch['videoCount'] ?? '-') . "\n";
    $t .= "取得日時: {$fetchedAt}\n";
    $t .= "最新{$stats['count']}本(新しい順)\n";
    $heads = ['date' => '投稿日', 'title' => 'タイトル', 'views' => '再生数', 'likes' => '高評価', 'comments' => 'コメント', 'length' => '長さ', 'url' => 'URL'];
    $sel = array_values(array_filter(rp_cols_all(), static function ($c) use ($cols) {
        return in_array($c, $cols, true);
    }));
    $t .= implode("\t", array_map(static function ($c) use ($heads) {
        return $heads[$c];
    }, $sel)) . "\n";
    foreach ($videos as $v) {
        $cells = [
            'date' => rp_date($v['publishedAt'], $tz),
            'title' => str_replace(["\t", "\r", "\n"], ' ', $v['title']),
            'views' => $v['views'] ?? '',
            'likes' => $v['likes'] ?? '',
            'comments' => $v['comments'] ?? '',
            'length' => rp_duration($v['seconds']),
            'url' => 'https://www.youtube.com/watch?v=' . $v['id'],
        ];
        $t .= implode("\t", array_map(static function ($c) use ($cells) {
            return $cells[$c];
        }, $sel)) . "\n";
    }
    return $t;
}

function render_report(array $ch, array $videos, array $stats, DateTime $now, string $tz, ?array $cols = null): string
{
    $cols = $cols === null ? rp_cols_all() : $cols; // 保存用(null)はサムネイルを含めない
    $showThumbs = in_array('thumbs', $cols, true);
    $fetchedAt = $now->format('Y-m-d H:i');
    $max = max(1, (int)$stats['maxViews']);

    $o = '<article class="report">';
    $o .= '<header><h1>' . h($ch['title']) . '</h1>';
    $o .= '<p class="sub">' . ($ch['handle'] !== '' ? h($ch['handle']) . ' ・ ' : '') . h($ch['id'])
        . ' ・ 開設 ' . h(rp_date($ch['publishedAt'], $tz)) . ' ・ 取得 ' . h($fetchedAt)
        . ' <button type="button" id="copyBtn" class="no-print">一覧をコピー</button></p></header>';

    $kpi = static function (string $label, string $value): string {
        return '<div class="kpi"><span class="k">' . h($label) . '</span><span class="v">' . h($value) . '</span></div>';
    };
    $o .= '<div class="kpis">'
        . $kpi('登録者数', $ch['subs'] === null ? '非公開' : rp_short((float)$ch['subs']))
        . $kpi('総再生数', rp_short($ch['views'] === null ? null : (float)$ch['views']))
        . $kpi('動画数', rp_num($ch['videoCount'] === null ? null : (float)$ch['videoCount']))
        . $kpi('直近平均再生', rp_short($stats['avgViews']))
        . $kpi('直近中央値', rp_short($stats['medianViews'] === null ? null : (float)$stats['medianViews']))
        . $kpi('高評価率', rp_pct($stats['likeRate']))
        . $kpi('コメント率', rp_pct($stats['commentRate']))
        . $kpi('投稿頻度', $stats['perWeek'] === null ? '-' : '週' . number_format($stats['perWeek'], 1) . '本')
        . '</div>';

    if (!$videos) {
        $o .= '<p class="empty">公開されている動画がありません。</p>';
    } else {
        $defs = [
            'date' => ['投稿日', 'c-date'],
            'title' => ['タイトル', 'c-title'],
            'views' => ['再生数', 'c-views'],
            'likes' => ['高評価', 'c-n'],
            'comments' => ['コメ', 'c-n'],
            'length' => ['長さ', 'c-len'],
        ];
        $show = array_values(array_filter(array_keys($defs), static function ($c) use ($cols) {
            return in_array($c, $cols, true);
        }));
        $o .= '<table><colgroup><col class="c-no">';
        foreach ($show as $c) {
            $o .= '<col class="' . $defs[$c][1] . '">';
        }
        $o .= '</colgroup><thead><tr><th>#</th>';
        foreach ($show as $c) {
            $o .= '<th>' . h($defs[$c][0]) . '</th>';
        }
        $o .= '</tr></thead><tbody>';
        foreach ($videos as $i => $v) {
            $pct = $v['views'] === null ? 0 : round($v['views'] / $max * 100, 1);
            $cells = [
                'date' => '<td>' . h(rp_date($v['publishedAt'], $tz)) . '</td>',
                'title' => '<td class="t"><a href="https://www.youtube.com/watch?v=' . h($v['id']) . '" target="_blank" rel="noopener noreferrer">' . h($v['title']) . '</a></td>',
                'views' => '<td class="r bar" style="background-image:linear-gradient(90deg,#cfe0ff ' . $pct . '%,transparent ' . $pct . '%)">' . h(rp_num($v['views'] === null ? null : (float)$v['views'])) . '</td>',
                'likes' => '<td class="r">' . h(rp_num($v['likes'] === null ? null : (float)$v['likes'])) . '</td>',
                'comments' => '<td class="r">' . h(rp_num($v['comments'] === null ? null : (float)$v['comments'])) . '</td>',
                'length' => '<td class="r">' . h(rp_duration($v['seconds'])) . '</td>',
            ];
            $o .= '<tr><td class="r">' . ($i + 1) . '</td>';
            foreach ($show as $c) {
                $o .= $cells[$c];
            }
            $o .= '</tr>';
        }
        $o .= '</tbody></table>';
        if ($showThumbs) { // 画像だけの5列グリッド。リンクなし・Referer を送らない
            $o .= '<div class="thumbs">';
            foreach ($videos as $v) {
                $src = isset($v['thumbnails']['medium']['url']) ? $v['thumbnails']['medium']['url'] : 'https://i.ytimg.com/vi/' . $v['id'] . '/mqdefault.jpg';
                $o .= '<img src="' . h($src) . '" alt="' . h($v['title']) . '" referrerpolicy="no-referrer" decoding="async">';
            }
            $o .= '</div>';
        }
    }
    $o .= '<footer>最新' . (int)$stats['count'] . '本(新しい順)の集計。高評価率・コメント率は再生数に対する割合。非公開の項目は「-」。</footer>';
    $o .= '<textarea id="copyText" hidden>' . h(rp_copy_text($ch, $videos, $stats, $tz, $fetchedAt, $cols)) . '</textarea>';
    $o .= '</article>';
    return $o;
}

function report_css(): string
{
    return <<<'CSS'
*{box-sizing:border-box}
body{margin:0;background:#e9ecef;color:#1f2933;font-family:"Hiragino Kaku Gothic ProN","Hiragino Sans","Yu Gothic","Meiryo",sans-serif}
.report{width:210mm;min-height:297mm;margin:12px auto;padding:8mm;background:#fff;box-shadow:0 1px 6px rgba(0,0,0,.2);font-size:8pt;line-height:1.25;-webkit-print-color-adjust:exact;print-color-adjust:exact}
.report h1{margin:0 0 1mm;font-size:15pt;line-height:1.2}
.report .sub{margin:0 0 3mm;color:#52606d;font-size:7.5pt}
.kpis{display:grid;grid-template-columns:repeat(4,1fr);gap:1.6mm;margin-bottom:3mm}
.kpi{border:.2mm solid #d5dbe1;border-radius:1mm;padding:1.2mm 2mm;background:#f7f9fb}
.kpi .k{display:block;color:#52606d;font-size:6.5pt}
.kpi .v{display:block;font-size:11pt;font-weight:bold}
.report table{width:100%;border-collapse:collapse;table-layout:fixed}
.report th{background:#1f3a5f;color:#fff;font-weight:normal;padding:.7mm 1.2mm;text-align:left;font-size:7.5pt}
.report td{padding:.35mm 1.2mm;border-bottom:.15mm solid #e4e7eb;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.report .r{text-align:right;font-variant-numeric:tabular-nums}
.report .t a{color:inherit;text-decoration:none}
.report .bar{background-repeat:no-repeat}
.c-no{width:6mm}.c-date{width:18mm}.c-views{width:21mm}.c-n{width:14mm}.c-len{width:12mm}
.thumbs{display:grid;grid-template-columns:repeat(5,1fr);gap:1.5mm;margin-top:3mm}
.thumbs img{display:block;width:100%;aspect-ratio:16/9;object-fit:cover;background:#e4e7eb;border-radius:.6mm;break-inside:avoid}
.report footer{margin-top:2mm;color:#7b8794;font-size:6.5pt}
.report .empty{padding:6mm;text-align:center;color:#7b8794}
.no-print{font:inherit}
#copyBtn{margin-left:2mm;padding:.4mm 2.5mm;font-size:7.5pt;cursor:pointer}
@page{size:A4;margin:0}
@media print{body{background:#fff}.report{margin:0;box-shadow:none;width:210mm;min-height:296mm;height:auto;overflow:visible}.no-print{display:none!important}}
CSS;
}

function report_js(): string
{
    return <<<'JS'
(function(){
  var b=document.getElementById('copyBtn'),s=document.getElementById('copyText');
  if(!b||!s)return;
  b.addEventListener('click',function(){
    var t=s.value;
    function done(){var o=b.textContent;b.textContent='コピーしました';setTimeout(function(){b.textContent=o;},1500);}
    function fallback(){var a=document.createElement('textarea');a.value=t;a.style.position='fixed';a.style.opacity='0';document.body.appendChild(a);a.select();try{document.execCommand('copy');done();}catch(e){alert('コピーに失敗しました');}document.body.removeChild(a);}
    if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(t).then(done,fallback);}else{fallback();}
  });
})();
JS;
}

/** results/ に保存する単体HTML */
function report_document(string $title, string $body): string
{
    return "<!DOCTYPE html>\n<html lang=\"ja\"><head><meta charset=\"utf-8\">"
        . '<meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><meta name="referrer" content="no-referrer">'
        . '<title>' . h($title) . '</title><style>' . report_css() . '</style></head><body>'
        . $body . '<script>' . report_js() . '</script></body></html>';
}
