<?php
/*
 * 試験写真をすべて読み、種類ごと・加工ごとの読めた数、誤読の数、1枚あたりの時間を出す。
 *
 *   php tests/read_cli.php [shots フォルダ（既定 outputs/shots）] [--formats=EAN_13,UPC_A]
 *        [--confirm=1] [--passes=plain,contrast] [--time=2.0] [--code39-check] [--debug] [--csv=結果.csv]
 *
 * 1枚ごとに kb_oned_read() を呼ぶ（JPEG の読み込み時間は別に数える）。
 */

declare(strict_types=1);

require_once __DIR__ . '/../public/lib/kb_oned.php';

$dir = __DIR__ . '/../outputs/shots';
$opts = [];
$formats = [];
$csvOut = null;
foreach (array_slice($argv, 1) as $a) {
    if (str_starts_with($a, '--formats=')) {
        $formats = explode(',', substr($a, 10));
    } elseif (str_starts_with($a, '--confirm=')) {
        $opts['confirm'] = (int)substr($a, 10);
    } elseif (str_starts_with($a, '--passes=')) {
        $opts['passes'] = explode(',', substr($a, 9));
    } elseif (str_starts_with($a, '--time=')) {
        $opts['time_limit'] = (float)substr($a, 7);
    } elseif ($a === '--debug') {
        $opts['debug'] = true;
    } elseif ($a === '--code39-check') {
        $opts['code39_check'] = true;
    } elseif (str_starts_with($a, '--csv=')) {
        $csvOut = substr($a, 6);
    } else {
        $dir = $a;
    }
}

$truthFile = "$dir/truth.csv";
if (!is_file($truthFile)) {
    fwrite(STDERR, "truth.csv がありません: $truthFile\n");
    exit(1);
}
$fh = fopen($truthFile, 'r');
fgetcsv($fh);
$rows = [];
while (($r = fgetcsv($fh)) !== false) {
    $rows[] = ['file' => $r[0], 'format' => $r[1], 'text' => $r[2], 'transform' => $r[3]];
}
fclose($fh);

$byFmt = [];
$byTr = [];
$tot = ['n' => 0, 'ok' => 0, 'wrong' => 0, 'none' => 0];
$times = [];
$timesMiss = [];
$loadTimes = [];
$wrongList = [];
$missList = [];
$out = [];
$passTally = [];
$timesNeg = [];
$neg = ['n' => 0, 'ok' => 0, 'wrong' => 0];
$negByKind = [];

foreach ($rows as $r) {
    $t0 = microtime(true);
    $im = imagecreatefromjpeg("$dir/{$r['file']}");
    $t1 = microtime(true);
    $res = kb_oned_read($im, $formats, $opts);
    $t2 = microtime(true);
    $loadTimes[] = $t1 - $t0;
    $times[] = $t2 - $t1;

    if ($r['format'] === 'NONE') {
        // バーコードの無い写真: 何も返さないのが正しい。何か返したら誤読
        $times = array_slice($times, 0, -1);
        $timesNeg[] = $t2 - $t1;
        if ($res === null) {
            $st = 'ok';
        } else {
            $st = 'wrong';
            $wrongList[] = "{$r['file']}: バーコード無し / 読んだ {$res['format']} {$res['text']}";
        }
        $neg[$st]++;
        $neg['n']++;
        $negByKind[$r['transform']] ??= ['n' => 0, 'ok' => 0, 'wrong' => 0];
        $negByKind[$r['transform']]['n']++;
        $negByKind[$r['transform']][$st]++;
    } else {
        if ($res === null) {
            $st = 'none';
            $timesMiss[] = $t2 - $t1;
            $missList[] = $r['file'];
        } elseif ($res['text'] === $r['text'] && $res['format'] === $r['format']) {
            $st = 'ok';
            if (isset($res['pass'])) {
                $passTally[$res['pass'] . '/rot' . $res['rot']] = ($passTally[$res['pass'] . '/rot' . $res['rot']] ?? 0) + 1;
            }
        } else {
            $st = 'wrong';
            $wrongList[] = "{$r['file']}: 正解 {$r['format']} {$r['text']} / 読んだ {$res['format']} {$res['text']}";
        }
        foreach ([&$byFmt[$r['format']], &$byTr[$r['transform']], &$tot] as &$b) {
            $b ??= ['n' => 0, 'ok' => 0, 'wrong' => 0, 'none' => 0];
            $b['n']++;
            $b[$st]++;
        }
        unset($b);
    }
    $out[] = [$r['file'], $r['format'], $r['transform'], $st, $res['format'] ?? '', $res['text'] ?? '', sprintf('%.3f', $t2 - $t1)];
    fprintf(STDERR, "%-28s %-5s %.2fs\n", $r['file'], $st, $t2 - $t1);
    imagedestroy($im);
}

function line(string $name, array $b): string
{
    return sprintf("%-12s 読めた %3d / %3d (%5.1f%%)  誤読 %d  読めず %d",
        $name, $b['ok'], $b['n'], 100 * $b['ok'] / max(1, $b['n']), $b['wrong'], $b['none']);
}

sort($times);
$avg = array_sum($times) / max(1, count($times));
$p50 = $times[intdiv(count($times), 2)] ?? 0;
$max = end($times) ?: 0;
$avgMiss = $timesMiss ? array_sum($timesMiss) / count($timesMiss) : 0;
$maxMiss = $timesMiss ? max($timesMiss) : 0;

echo "PHP " . PHP_VERSION . " / " . count($rows) . "枚（バーコードあり " . $tot['n'] . "・無し " . $neg['n'] . "） / " . basename(realpath($dir)) . " / " . date('Y-m-d H:i') . "\n";
echo "設定: formats=" . ($formats ? implode(',', $formats) : '全部') . " opts=" . json_encode($opts) . "\n\n";
echo "== 種類ごと ==\n";
foreach ($byFmt as $k => $b) {
    echo line($k, $b) . "\n";
}
echo "\n== 加工ごと ==\n";
foreach ($byTr as $k => $b) {
    echo line($k, $b) . "\n";
}
echo "\n" . line('合計', $tot) . "\n";
if ($neg['n']) {
    echo "\n== バーコードの無い写真 ==\n";
    foreach ($negByKind as $k => $b) {
        printf("%-12s 何も返さなかった %d / %d  誤って読んだ %d\n", $k, $b['ok'], $b['n'], $b['wrong']);
    }
    printf("%-12s 何も返さなかった %d / %d  誤って読んだ %d\n", '合計', $neg['ok'], $neg['n'], $neg['wrong']);
    printf("  時間: 平均 %.3fs  最大 %.3fs\n", array_sum($timesNeg) / count($timesNeg), max($timesNeg));
}
echo "\n";
printf("時間（kb_oned_read のみ）: 平均 %.3fs  中央 %.3fs  最大 %.3fs\n", $avg, $p50, $max);
printf("  読めなかった写真: 平均 %.3fs  最大 %.3fs\n", $avgMiss, $maxMiss);
printf("JPEG の読み込み（imagecreatefromjpeg・1536x2048）: 平均 %.3fs\n", array_sum($loadTimes) / max(1, count($loadTimes)));
if ($passTally) {
    ksort($passTally);
    echo "\n== 読めた段（--debug）==\n";
    foreach ($passTally as $k => $v) {
        echo "$k: $v\n";
    }
}
if ($wrongList) {
    echo "\n== 誤読 ==\n" . implode("\n", $wrongList) . "\n";
}
if ($missList) {
    echo "\n== 読めなかった ==\n" . implode("\n", $missList) . "\n";
}
if ($csvOut) {
    $f = fopen($csvOut, 'w');
    fputcsv($f, ['file', 'format', 'transform', 'status', 'read_format', 'read_text', 'seconds']);
    foreach ($out as $o) {
        fputcsv($f, $o);
    }
    fclose($f);
}
