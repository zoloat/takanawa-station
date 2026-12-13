<?php
// YouTube ツールの人間用ページ(station のタブの中身)。チャンネルを入れると A4 1枚のレポートを作る。

/** @return array{head:string,html:string,js:string,wide:bool} */
function yt_render_page(array $ctx): array
{
    $q = isset($_GET['q']) ? trim((string)$_GET['q']) : '';
    if (strlen($q) > 300) {
        $q = substr($q, 0, 300);
    }

    // 表示する項目(フォーム送信時は c=1 が付く。未送信なら全項目)
    $colLabels = ['date' => '投稿日', 'title' => 'タイトル', 'views' => '再生数', 'likes' => '高評価', 'comments' => 'コメント', 'length' => '長さ', 'url' => 'URL(コピー用)', 'thumbs' => 'サムネイル(表の下に5列)'];
    if (isset($_GET['c'])) {
        $cols = [];
        foreach ((array)($_GET['cols'] ?? []) as $c) {
            if (isset($colLabels[$c])) {
                $cols[] = $c;
            }
        }
    } else {
        $cols = array_values(array_diff(array_keys($colLabels), ['thumbs'])); // サムネイルは初期オフ
    }
    $limit = YT_MAX_VIDEOS;
    if (isset($_GET['limit']) && preg_match('/^\d{1,4}$/', (string)$_GET['limit']) && (int)$_GET['limit'] >= 1) {
        $limit = min(YT_MAX_LIMIT, (int)$_GET['limit']);
    }

    $error = '';
    $warn = '';
    $body = '';
    $savedName = '';
    $quotaLine = '';
    $resultsDir = st_root() . '/results/yt';

    try {
        $tz = st_config()['timezone'];
        if ($q !== '') {
            $ch = yt_resolve_channel($q);
            $videos = yt_fetch_videos($ch['uploads'], $limit);
            $stats = yt_stats($videos);
            $now = new DateTime('now', new DateTimeZone($tz));
            $body = render_report($ch, $videos, $stats, $now, $tz, $cols);

            // 保存するレポートは、後で見返したとき欠けがないよう常に全項目
            $savedName = $now->format('Ymd') . '_' . $ch['id'] . '.html';
            if (!is_dir($resultsDir)) {
                @mkdir($resultsDir, 0755, true);
            }
            $doc = report_document($ch['title'] . ' - YouTubeレポート ' . $now->format('Y-m-d'), render_report($ch, $videos, $stats, $now, $tz, null));
            if (@file_put_contents($resultsDir . '/' . $savedName, $doc, LOCK_EX) === false) {
                $warn = 'レポートを results/yt/ に保存できませんでした(フォルダの書き込み権限を確認してください)。';
                $savedName = '';
            }
        }
        $qs = yt_quota_status();
        $quotaLine = 'APIクォータ(自前集計): 今日 ' . $qs['used'] . ' / ' . $qs['limit'] . ' ユニット使用(リセット ' . substr($qs['resetAt'], 0, 16) . ')';
    } catch (StException $e) {
        $error = $e->getMessage();
    } catch (Throwable $e) {
        $error = '予期しないエラーが発生しました。';
    }

    // 保存済みレポート一覧
    $saved = [];
    foreach (glob($resultsDir . '/*.html') ?: [] as $path) {
        $name = basename($path);
        if (!preg_match('/^(\d{8})_(UC[\w-]{22})\.html$/', $name, $m)) {
            continue;
        }
        $label = $m[2];
        $head = (string)@file_get_contents($path, false, null, 0, 2048);
        if (preg_match('#<title>(.*?) - YouTubeレポート#su', $head, $t)) {
            $label = html_entity_decode($t[1], ENT_QUOTES, 'UTF-8');
        }
        $saved[$name] = [$m[1], $label];
    }
    krsort($saved);
    $saved = array_slice($saved, 0, 30, true);

    ob_start();
    ?>
<div class="tool no-print">
  <form method="get" action="">
    <input type="hidden" name="p" value="tool"><input type="hidden" name="t" value="yt">
    <div class="row">
      <input type="text" name="q" value="<?= h($q) ?>" placeholder="チャンネルURL / チャンネルID(UC…) / @handle" autofocus>
      <button type="submit">レポート作成</button>
    </div>
    <div class="opts">
      <input type="hidden" name="c" value="1">
      表示する項目:
      <?php foreach ($colLabels as $key => $label): ?>
        <label><input type="checkbox" name="cols[]" value="<?= h($key) ?>"<?= in_array($key, $cols, true) ? ' checked' : '' ?>> <?= h($label) ?></label>
      <?php endforeach; ?>
      <br>件数: <input type="number" name="limit" value="<?= (int)$limit ?>" min="1" max="<?= YT_MAX_LIMIT ?>"> 本(最大<?= YT_MAX_LIMIT ?>。50本を超えるとA4 1枚には収まりません)
    </div>
  </form>
  <?php if ($error !== ''): ?><div class="msg err"><?= h($error) ?></div><?php endif; ?>
  <?php if ($warn !== ''): ?><div class="msg warn"><?= h($warn) ?></div><?php endif; ?>
  <?php if ($savedName !== ''): ?><div class="ok">保存しました(全項目): <a href="results/yt/<?= h($savedName) ?>">results/yt/<?= h($savedName) ?></a></div><?php endif; ?>
  <?php if ($quotaLine !== ''): ?><div class="quota"><?= h($quotaLine) ?></div><?php endif; ?>
  <?php if ($saved): ?>
    <details style="margin-top:8px"><summary>保存済みレポート(新しい順・最大30件)</summary>
      <ul>
      <?php foreach ($saved as $name => $info): ?>
        <li><a href="results/yt/<?= h($name) ?>"><?= h(substr($info[0], 0, 4) . '-' . substr($info[0], 4, 2) . '-' . substr($info[0], 6, 2)) ?> <?= h($info[1]) ?></a></li>
      <?php endforeach; ?>
      </ul>
    </details>
  <?php endif; ?>
</div>
<?= $body ?>
    <?php
    $html = (string)ob_get_clean();

    $head = report_css()
        . '.tool{width:210mm;max-width:100%;margin:12px auto;padding:10px 14px;background:#fff;box-shadow:0 1px 6px rgba(0,0,0,.2);font-size:14px}'
        . '.tool .row{display:flex;gap:8px}.tool input[type=text]{flex:1;padding:8px;font-size:15px}.tool input[type=number]{width:5em;padding:4px}'
        . '.tool button[type=submit]{padding:8px 16px;font-size:15px;cursor:pointer}.tool .opts{margin-top:8px;font-size:13px;color:#3e4c59}'
        . '.tool .opts label{margin-right:10px;white-space:nowrap}.tool .msg{padding:8px 10px;margin-top:8px;border-radius:4px}'
        . '.tool .err{background:#fde8e8;color:#9b1c1c}.tool .warn{background:#fff4d6;color:#7a5200}.tool .ok,.tool .quota{color:#52606d;margin-top:8px;font-size:12px}'
        . '.tool ul{margin:6px 0 0;padding-left:1.2em}@media print{.tool{display:none}}@media (max-width:230mm){.report{width:100%}}';

    return ['head' => $head, 'html' => $html, 'js' => report_js(), 'wide' => true];
}
