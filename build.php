<?php
// src/ と installer.tpl.php から、配布用の自己展開インストーラー dist/install.php を生成する。
// 使い方: php build.php

$root = __DIR__;
$src = $root . '/src';

$payload = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    if (!$file->isFile()) {
        continue;
    }
    $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($src) + 1));
    $payload[$rel] = base64_encode(file_get_contents($file->getPathname()));
}
ksort($payload);

// ツール一覧(インストーラーのチェック欄用)
$tools = [];
foreach (glob($src . '/tools/*/tool.php') ?: [] as $f) {
    $m = require $f;
    $tools[$m['id']] = ['name' => $m['name'], 'summary' => $m['summary']];
}
ksort($tools);

// htpasswd 用の部品(core/htpasswd.php)をそのまま差し込む
$ht = preg_replace('/^<\?php\s*/', '', file_get_contents($src . '/core/htpasswd.php'));

$tpl = file_get_contents($root . '/installer.tpl.php');
if (!is_dir($root . '/dist')) {
    mkdir($root . '/dist', 0755, true);
}
// 2つの版を作る: フォルダ名のランダム文字列「なし」と「8文字」
$variants = ['install-plain.php' => 0, 'install-random8.php' => 8];
foreach (glob($root . '/dist/*.php') ?: [] as $old) {
    unlink($old);
}
foreach ($variants as $name => $len) {
    $out = str_replace(['__PAYLOAD__', '__TOOLS__', '__HTPASSWD__', '__SUFFIX__'], [var_export($payload, true), var_export($tools, true), $ht, (string)$len], $tpl);
    file_put_contents($root . '/dist/' . $name, $out);
    echo 'built dist/' . $name . ' (' . strlen($out) . " bytes, suffix=$len)\n";
}
