<?php
/*
 * Kurage バーコード照合（kbarcode）: 写真から 1次元バーコードを読む入口。
 *
 *   require_once __DIR__ . '/kb_oned.php';
 *   $im  = imagecreatefromjpeg($path);
 *   $hit = kb_oned_read($im);                    // 6種類すべて
 *   $hit = kb_oned_read($im, ['EAN_13', 'UPC_A']); // 種類をしぼる
 *   // => ['format' => 'EAN_13', 'text' => '4901234567894'] または null
 *
 * 読み取り本体は lib/oned/（ZXing の oned を PHP に移したもの・Apache-2.0）。
 * ここでは ZXing の OneDReader.doDecode / MultiFormatOneDReader と同じ考え方で
 *   ・中央の行から上下へ交互に広げて走査し、各行を正向き・逆向きで読む
 *   ・読めなければ 90度回した向き（＝列）で同じことをする
 * に、写真向けの工夫を足している:
 *   ・長辺 1600px まで縮める
 *   ・線に直交する向きに 5本を平均してノイズを減らし、線の中の明暗を引き伸ばす（暗い写真）
 *   ・明暗の調整（グレースケール＋コントラスト）をした画像でもう一度
 *   ・影・明暗むらに強い、行の局所平均による 2値化でもう一度
 *   ・ぼけ戻し（1次元のアンシャープマスク）でもう一度（ピンぼけ）
 *   ・中央を切り出して拡大した画像でもう一度（小さく写ったバーコード）
 *   ・時間が残っていれば、線の間隔を細かくして走査
 *   ・誤読を防ぐため、別の 2本の線で同じ結果が出たときだけ返す（別の番号も出ていたら 3本）。
 *     1本の線を正向き・逆向きで読んで違う番号が出たら、その線は捨てる
 *   ・時間の上限（既定 2秒）を超えたら、そこで打ち切って null
 *
 * 純粋な PHP（GD のみ）。exec・拡張の追加は要らない。
 */

declare(strict_types=1);

require_once __DIR__ . '/oned/Exceptions.php';
require_once __DIR__ . '/oned/BitArray.php';
require_once __DIR__ . '/oned/Result.php';
require_once __DIR__ . '/oned/GlobalHistogramRowBinarizer.php';
require_once __DIR__ . '/oned/OneDReader.php';
require_once __DIR__ . '/oned/UPCEANReader.php';
require_once __DIR__ . '/oned/EAN13Reader.php';
require_once __DIR__ . '/oned/EAN8Reader.php';
require_once __DIR__ . '/oned/UPCAReader.php';
require_once __DIR__ . '/oned/MultiFormatUPCEANReader.php';
require_once __DIR__ . '/oned/Code128Reader.php';
require_once __DIR__ . '/oned/Code39Reader.php';
require_once __DIR__ . '/oned/ITFReader.php';
require_once __DIR__ . '/oned/MultiFormatOneDReader.php';

use Kbarcode\OneD\BitArray;
use Kbarcode\OneD\GlobalHistogramRowBinarizer;
use Kbarcode\OneD\MultiFormatOneDReader;
use Kbarcode\OneD\ReaderException;

/**
 * 写真（GD 画像）から 1次元バーコードを 1つ読む。
 *
 * @param GdImage  $im      読む画像（変更しない）
 * @param string[] $formats 'EAN_13' 'EAN_8' 'UPC_A' 'CODE_128' 'CODE_39' 'ITF' から。空なら全部
 * @param array    $opts    任意:
 *                          'time_limit'  => 秒（既定 2.0）。超えたら打ち切って null
 *                          'max_side'    => 縮める長辺 px（既定 1600）
 *                          'code39_check'=> true なら CODE_39 の末尾を mod-43 チェック文字として検査し、外して返す
 *                          'confirm'     => 同じ結果が何本の線で出たら返すか（既定 2）
 *                          'passes'      => 試す段の名前の配列（試験用。既定は全部）
 *                          'debug'       => true なら結果に 'pass' 'rot' 'seconds' を足す
 * @return array{format:string,text:string}|null
 */
function kb_oned_read(GdImage $im, array $formats = [], array $opts = []): ?array
{
    $t0 = microtime(true);
    $deadline = $t0 + (float)($opts['time_limit'] ?? 2.0);
    $maxSide = (int)($opts['max_side'] ?? 1600);
    $confirm = max(1, (int)($opts['confirm'] ?? 2));

    $formats = array_values(array_intersect(
        array_map('strtoupper', $formats),
        MultiFormatOneDReader::FORMATS
    ));
    $hints = [];
    if ($formats) {
        $hints['POSSIBLE_FORMATS'] = $formats;
    }
    if (!empty($opts['code39_check'])) {
        $hints['ASSUME_CODE_39_CHECK_DIGIT'] = true;
        // ZXing の MultiFormatOneDReader は種類の指定が無いとこの指定を見ないので、全部を指定する
        $hints['POSSIBLE_FORMATS'] ??= MultiFormatOneDReader::FORMATS;
    }
    $reader = new MultiFormatOneDReader($hints);

    // 試す段（上から順に、時間の上限まで）。
    // [名前, 画像, 2値化, 線の間隔の分母, 線の太さ（平均する本数）, ぼけ戻しの強さ]
    //   画像: full = 長辺 max_side まで縮めた全体 / contrast = それを明暗調整したもの /
    //         zoom = 中央の縦横半分を切り出して拡大したもの（小さく写ったバーコード向け）
    //   線の間隔の分母 32 は ZXing と同じ「1/32 ずつ 15本」。96 は時間が残ったときの細かい走査。
    $allPasses = [
        ['plain',    'full',     'global', 32, 1, 0.0],
        ['avg',      'full',     'global', 32, 5, 0.0],
        ['contrast', 'contrast', 'global', 32, 1, 0.0],
        ['local',    'full',     'local',  32, 5, 0.0],
        ['sharp',    'full',     'global', 32, 5, 2.5],
        ['zoom',     'zoom',     'global', 32, 1, 0.0],
        ['zoom_a',   'zoom',     'global', 32, 5, 0.0],
        ['zoom_s',   'zoom',     'global', 32, 5, 2.5],
        ['dense',    'full',     'global', 96, 1, 0.0],
        ['dense_a',  'full',     'global', 96, 5, 0.0],
        ['dense_s',  'full',     'global', 96, 5, 2.5],
        ['dense_l',  'full',     'local',  96, 5, 0.0],
        ['dense_z',  'zoom',     'global', 96, 5, 0.0],
    ];
    if (isset($opts['passes']) && is_array($opts['passes'])) {
        $allPasses = array_values(array_filter($allPasses, static fn($p) => in_array($p[0], $opts['passes'], true)));
    }

    $images = [];
    $seen = [];   // "format\ttext" => 何本の線で出たか
    $done = [];   // 同じ画像・線・処理を 2度読まない

    foreach ($allPasses as [$passName, $imgKind, $binKind, $div, $thick, $sharp]) {
        if (microtime(true) > $deadline) {
            return null;
        }
        if (!isset($images[$imgKind])) {
            if ($imgKind === 'full') {
                $images['full'] = kb_oned_prepare($im, $maxSide);
            } elseif ($imgKind === 'contrast') {
                $images['full'] ??= kb_oned_prepare($im, $maxSide);
                $images['contrast'] = kb_oned_contrast($images['full']);
            } else {
                $images['zoom'] = kb_oned_zoom($im, $maxSide);
            }
        }
        $img = $images[$imgKind];
        if ($img === null) {
            continue; // 拡大しても意味のない小さな画像
        }
        $w = imagesx($img);
        $h = imagesy($img);
        // 向き: 0 = 行（横に走査）, 1 = 列（90度回した画像の行。縦向きに写ったバーコード）
        foreach ([0, 1] as $rot) {
            $len = $rot === 0 ? $h : $w;
            $step = max(1, intdiv($len, $div));
            $maxLines = $div <= 32 ? 15 : intdiv($len, $step);
            $middle = intdiv($len, 2);
            for ($x = 0; $x < $maxLines; $x++) {
                if (microtime(true) > $deadline) {
                    return null;
                }
                // 中央から上下へ交互に（ZXing OneDReader.doDecode と同じ順）
                $stepsAboveOrBelow = intdiv($x + 1, 2);
                $isAbove = ($x & 1) === 0;
                $lineNo = $middle + $step * ($isAbove ? $stepsAboveOrBelow : -$stepsAboveOrBelow);
                if ($lineNo < 0 || $lineNo >= $len) {
                    break;
                }
                $key = "$imgKind/$binKind/$thick/$sharp/$rot/$lineNo";
                if (isset($done[$key])) {
                    continue;
                }
                $done[$key] = true;

                $lum = kb_oned_line($img, $rot, $lineNo, $thick);
                if ($sharp > 0) {
                    $lum = kb_oned_unsharp($lum, max(2, intdiv(count($lum), 240)), $sharp);
                }
                try {
                    $row = $binKind === 'global'
                        ? GlobalHistogramRowBinarizer::getBlackRow($lum)
                        : kb_oned_local_row($lum);
                } catch (ReaderException $e) {
                    continue;
                }
                // 正向き・逆向き（上下逆さに写ったバーコード）。両方を読み、
                // 向きによって違う番号が出た線は、どちらも信用しない（EAN-8 を逆から読むと
                // 別の番号でチェックディジットが合ってしまうことがある）
                $found = [];
                for ($attempt = 0; $attempt < 2; $attempt++) {
                    if ($attempt === 1) {
                        $row->reverse();
                    }
                    try {
                        $r = $reader->decodeRow($lineNo, $row, $hints);
                    } catch (ReaderException $e) {
                        continue;
                    }
                    $found[$r->format . "\t" . $r->text] = $r;
                }
                if (count($found) !== 1) {
                    continue;
                }
                $k = array_key_first($found);
                $r = $found[$k];
                $seen[$k] = ($seen[$k] ?? 0) + 1;
                // 同じ画像の中で別の番号も出ていたら、もう 1本多く一致を求める
                $need = $confirm + (count($seen) > 1 ? 1 : 0);
                if ($seen[$k] >= $need) {
                    $hit = ['format' => $r->format, 'text' => $r->text];
                    if (!empty($opts['debug'])) {
                        $hit['pass'] = $passName;
                        $hit['rot'] = $rot;
                        $hit['seconds'] = round(microtime(true) - $t0, 3);
                    }
                    return $hit;
                }
            }
        }
    }
    return null;
}

/**
 * 中央の縦横半分を切り出し、長辺 $maxSide を超えないように（縮めるときだけ）合わせる。
 * 縮めた全体より 1.25倍以上 細かく見えないなら null（意味がない）。
 */
function kb_oned_zoom(GdImage $im, int $maxSide): ?GdImage
{
    $w = imagesx($im);
    $h = imagesy($im);
    $fullScale = max($w, $h) > $maxSide ? $maxSide / max($w, $h) : 1.0;
    $cw = intdiv($w, 2);
    $ch = intdiv($h, 2);
    $scale = max($cw, $ch) > $maxSide ? $maxSide / max($cw, $ch) : 1.0;
    if ($scale < $fullScale * 1.25) {
        return null;
    }
    $nw = max(1, (int)round($cw * $scale));
    $nh = max(1, (int)round($ch * $scale));
    $out = imagecreatetruecolor($nw, $nh);
    imagecopyresampled($out, $im, 0, 0, intdiv($w - $cw, 2), intdiv($h - $ch, 2), $nw, $nh, $cw, $ch);
    return $out;
}

/**
 * ぼけ戻し（1次元のアンシャープマスク）: 周り（半径 $r）の平均との差を $k 倍して足す。
 *
 * @param int[] $lum
 * @return int[]
 */
function kb_oned_unsharp(array $lum, int $r, float $k): array
{
    $n = count($lum);
    $pre = [0];
    $s = 0;
    foreach ($lum as $v) {
        $s += $v;
        $pre[] = $s;
    }
    $out = [];
    for ($i = 0; $i < $n; $i++) {
        $a = $i - $r;
        $b = $i + $r + 1;
        if ($a < 0) {
            $a = 0;
        }
        if ($b > $n) {
            $b = $n;
        }
        $mean = ($pre[$b] - $pre[$a]) / ($b - $a);
        $x = (int)($lum[$i] + $k * ($lum[$i] - $mean));
        $out[] = $x < 0 ? 0 : ($x > 255 ? 255 : $x);
    }
    return $out;
}

/** 真色の複製を作り、長辺 $maxSide まで縮める。 */
function kb_oned_prepare(GdImage $im, int $maxSide): GdImage
{
    $w = imagesx($im);
    $h = imagesy($im);
    $scale = max($w, $h) > $maxSide ? $maxSide / max($w, $h) : 1.0;
    $nw = max(1, (int)round($w * $scale));
    $nh = max(1, (int)round($h * $scale));
    $out = imagecreatetruecolor($nw, $nh);
    imagecopyresampled($out, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
    return $out;
}

/** 明暗の調整: グレースケール＋コントラストを上げた複製。 */
function kb_oned_contrast(GdImage $src): GdImage
{
    $w = imagesx($src);
    $h = imagesy($src);
    $im = imagecreatetruecolor($w, $h);
    imagecopy($im, $src, 0, 0, 0, 0, $w, $h);
    imagefilter($im, IMG_FILTER_GRAYSCALE);
    imagefilter($im, IMG_FILTER_CONTRAST, -40); // GD では負の値でコントラストが上がる
    return $im;
}

/**
 * 1本の線の輝度（0-255）。$rot = 0 なら y = $lineNo の行、1 なら x = $lineNo の列
 * （画像を時計回りに 90度回した画像の行に当たる）。
 * $thick > 1 なら、線に直交する向きの $thick 本を平均し（バーの向きに沿って平均するので
 * バーはぼけず、ノイズだけが減る）、さらに線の中の明暗を 0-255 に引き伸ばす。
 *
 * @return int[]
 */
function kb_oned_line(GdImage $im, int $rot, int $lineNo, int $thick = 1): array
{
    $W = imagesx($im);
    $H = imagesy($im);
    $lim = $rot === 0 ? $H : $W;
    $r = intdiv($thick, 2);
    $from = max(0, $lineNo - $r);
    $to = min($lim - 1, $lineNo + $r);
    $k = $to - $from + 1;
    $n = $rot === 0 ? $W : $H;
    $sum = array_fill(0, $n, 0);
    for ($l = $from; $l <= $to; $l++) {
        if ($rot === 0) {
            for ($i = 0; $i < $n; $i++) {
                $c = imagecolorat($im, $i, $l);
                // ZXing RGBLuminanceSource と同じ (R + 2G + B) / 4
                $sum[$i] += ((($c >> 16) & 0xFF) + ((($c >> 8) & 0xFF) << 1) + ($c & 0xFF)) >> 2;
            }
        } else {
            for ($i = 0, $y = $n - 1; $y >= 0; $i++, $y--) {
                $c = imagecolorat($im, $l, $y);
                $sum[$i] += ((($c >> 16) & 0xFF) + ((($c >> 8) & 0xFF) << 1) + ($c & 0xFF)) >> 2;
            }
        }
    }
    if ($k === 1) {
        return $sum;
    }
    // 平均して、線の中の 2% 点〜98% 点を 0-255 に引き伸ばす（暗い写真・眠い写真向け）
    $sorted = $sum;
    sort($sorted);
    $lo = $sorted[intdiv($n * 2, 100)];
    $hi = $sorted[intdiv($n * 98, 100)];
    if ($hi - $lo < $k * 8) {
        return array_map(static fn($v) => intdiv($v, $k), $sum);
    }
    $scale = 255.0 / ($hi - $lo);
    $out = [];
    foreach ($sum as $v) {
        $x = (int)(($v - $lo) * $scale);
        $out[] = $x < 0 ? 0 : ($x > 255 ? 255 : $x);
    }
    return $out;
}

/**
 * 影・明暗むら向けの 2値化: 各画素を周りの平均（窓は行の長さの 1/12）と比べる。
 * 白地の上で濃さの差が小さすぎる所（紙の模様・ノイズ）は白にする。
 *
 * @param int[] $lum
 * @throws \Kbarcode\OneD\NotFoundException コントラストが無い行
 */
function kb_oned_local_row(array $lum): BitArray
{
    $n = count($lum);
    $min = min($lum);
    $max = max($lum);
    if ($max - $min < 24) {
        throw new \Kbarcode\OneD\NotFoundException();
    }
    $half = max(8, intdiv($n, 24));
    $pre = [0];
    $s = 0;
    foreach ($lum as $v) {
        $s += $v;
        $pre[] = $s;
    }
    $minDiff = max(4, intdiv($max - $min, 16));
    $bits = array_fill(0, $n, 0);
    for ($i = 0; $i < $n; $i++) {
        $a = $i - $half;
        $b = $i + $half + 1;
        if ($a < 0) {
            $a = 0;
        }
        if ($b > $n) {
            $b = $n;
        }
        $mean = ($pre[$b] - $pre[$a]) / ($b - $a);
        if ($lum[$i] < $mean - $minDiff) {
            $bits[$i] = 1;
        }
    }
    return new BitArray($bits);
}
