<?php
/**
 * Kurage バーコード照合（kbarcode）
 *
 * スマホのブラウザでバーコード（JAN・CODE128・CODE39・ITF などの1次元と、QRコード）を撮ると、
 * サーバーが写真からバーコードを読み、登録してある番号と照合して YES / NO を出す。照合の記録が残る。
 *   照合する人: 「バーコードを撮って照合する」→ 撮影 → YES / NO → 続けて撮影する・終了する
 *   （設定 KB_PLACES を true にしたとき）移動を記録する人: 「移動する」→ 置き場所（棚・工程）のバーコード → 製品のバーコードを続けて撮る → どの製品をいつどこへ移したかが残る
 *   ?p=places で置き場所ごとに、いまある製品の一覧。製品を照合すると、いまの置き場所も出る
 *   管理する人: ?p=manage で番号の登録（1件ずつ・CSV で一括）、?p=records で照合の記録・CSV、?p=labels でラベルの印刷
 *
 * 置くもの: kbarcode.php / kbarcode_config.php（任意）/ lib/（バーコードの読み取りと作成）/ kbarcode-mascot.png
 * データ : kbarcode_data/（SQLite と、読めなかった写真。.htaccess で外から読めないようにする）
 * 必要  : PHP 8.1 以上・GD・PDO SQLite
 *
 * MIT License / (c) 株式会社エクスブリッジ
 */
declare(strict_types=1);
date_default_timezone_set('Asia/Tokyo');
if (is_file(__DIR__ . '/kbarcode_config.php')) require __DIR__ . '/kbarcode_config.php';
function kb_def(string $k, $v): void { if (!defined($k)) define($k, $v); }
kb_def('KB_ORG_NAME', 'サンプル株式会社');           // 画面の上に出す会社の名前
kb_def('KB_ADMIN_PASS', '');                         // 管理画面の合言葉（空のままでは管理画面に入れない）
kb_def('KB_PIN', '');                                // 照合する人の暗証（空なら暗証なしで照合できる）
kb_def('KB_DATA_DIR', __DIR__ . '/kbarcode_data');
kb_def('KB_DEMO', false);                            // デモ（訪問者ごとに別のデータを作り、2日で消す）
kb_def('KB_API_TOKEN', '');                          // AI（MCP）の窓口の合言葉（空なら窓口は閉じている）
kb_def('KB_KEEP_FAILS_DAYS', 14);                    // 読めなかった写真を残す日数（0 なら残さない）
kb_def('KB_BRAND_COLOR', '#0a7fa0');
kb_def('KB_YES_LABEL', 'YES');                       // 登録済みのときの表示（例: 「本物」「検品OK」）
kb_def('KB_NO_LABEL', 'NO');                         // 未登録のときの表示（例: 「登録なし」）
kb_def('KB_PLACES', false);                          // true で置き場所と移動の記録を使う（棚・工程のバーコード → 製品のバーコード）

/* ================= 共通 ================= */
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function kb_self(): string { return strtok((string)($_SERVER['REQUEST_URI'] ?? '/kbarcode.php'), '?'); }
function kb_base(): string { return (kb_https() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . kb_self(); }
function kb_u(string $p = '', array $q = array()): string { $q = ($p !== '' ? array('p' => $p) : array()) + $q; return kb_self() . ($q ? '?' . http_build_query($q) : ''); }
function kb_cookie_path(): string { return rtrim(str_replace('\\', '/', dirname(kb_self())), '/') . '/'; }
function kb_https(): bool { return isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'; }
function kb_now(): string { return date('Y-m-d H:i:s'); }
/** 番号のそろえ方。前後の空白と、制御文字を落とす（中の空白・記号はそのまま）。 */
function kb_norm(string $s): string { return trim((string)preg_replace('/[\x00-\x1F\x7F]/u', '', $s)); }

/** デモのときの、訪問者ごとの置き場の記号。 */
function kb_sandbox(): string
{
    static $id = null;
    if ($id !== null) return $id;
    $id = '';
    if (!KB_DEMO) return $id;
    $g = (string)($_GET['d'] ?? ''); $c = (string)($_COOKIE['kb_d'] ?? '');
    if (preg_match('/^[a-f0-9]{16}$/', $g) && is_dir(KB_DATA_DIR . '/demo/' . $g)) $id = $g;
    elseif (preg_match('/^[a-f0-9]{16}$/', $c) && is_dir(KB_DATA_DIR . '/demo/' . $c)) $id = $c;
    elseif (preg_match('/bot|crawl|spider|slurp|preview|fetch|curl|python|http|monitor/i', (string)($_SERVER['HTTP_USER_AGENT'] ?? 'bot'))) return $id = '0000000000000000';
    else $id = bin2hex(random_bytes(8));
    if ($id !== $c) setcookie('kb_d', $id, array('expires' => time() + 86400 * 2, 'path' => kb_cookie_path(), 'secure' => kb_https(), 'httponly' => true, 'samesite' => 'Lax'));
    return $id;
}
function kb_dir(): string
{
    $d = KB_DATA_DIR . (KB_DEMO ? '/demo/' . kb_sandbox() : '');
    if (!is_dir($d)) {
        mkdir($d, 0700, true);
        if (KB_DEMO) kb_demo_sweep();
    }
    if (!is_file(KB_DATA_DIR . '/.htaccess')) @file_put_contents(KB_DATA_DIR . '/.htaccess', "Require all denied\n");
    return $d;
}
function kb_demo_sweep(): void
{
    foreach (glob(KB_DATA_DIR . '/demo/*', GLOB_ONLYDIR) ?: array() as $d) {
        if (filemtime($d) > time() - 86400 * 2) continue;
        foreach (glob($d . '/{*,fails/*}', GLOB_BRACE) ?: array() as $f) if (is_file($f)) @unlink($f);
        @rmdir($d . '/fails'); @rmdir($d);
    }
}
function kb_db(): PDO
{
    static $db = null;
    if ($db) return $db;
    $path = kb_dir() . '/kbarcode.sqlite'; $new = !is_file($path);
    $db = new PDO('sqlite:' . $path, null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
    $db->exec('PRAGMA journal_mode=' . (KB_DEMO ? 'DELETE' : 'WAL') . '; PRAGMA busy_timeout=5000;');
    $db->exec('CREATE TABLE IF NOT EXISTS codes (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT UNIQUE NOT NULL, name TEXT, note TEXT, active INTEGER NOT NULL DEFAULT 1, created_at TEXT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS checks (id INTEGER PRIMARY KEY AUTOINCREMENT, at TEXT NOT NULL, code TEXT, format TEXT, result TEXT NOT NULL, code_id INTEGER, who TEXT, how TEXT)');
    $db->exec('CREATE INDEX IF NOT EXISTS checks_at ON checks(at)');
    $db->exec('CREATE INDEX IF NOT EXISTS checks_code ON checks(code)');
    // 置き場所（棚・工程）も番号として登録し、kind = 'place' で区別する。移動は moves に1回1行で残す
    $cols = array_column($db->query('PRAGMA table_info(codes)')->fetchAll(), 'name');
    if (!in_array('kind', $cols, true)) $db->exec("ALTER TABLE codes ADD COLUMN kind TEXT NOT NULL DEFAULT 'item'");
    $db->exec('CREATE TABLE IF NOT EXISTS moves (id INTEGER PRIMARY KEY AUTOINCREMENT, at TEXT NOT NULL, code TEXT NOT NULL, code_id INTEGER, place_id INTEGER NOT NULL, from_place_id INTEGER, who TEXT, how TEXT)');
    $db->exec('CREATE INDEX IF NOT EXISTS moves_code ON moves(code, id)');
    $db->exec('CREATE INDEX IF NOT EXISTS moves_at ON moves(at)');
    if ($new && KB_DEMO) kb_demo_seed($db);
    if (KB_DEMO) @touch(kb_dir());
    return $db;
}
function kb_code_row(string $code): ?array { $s = kb_db()->prepare('SELECT * FROM codes WHERE code = ? AND active = 1'); $s->execute(array($code)); return $s->fetch() ?: null; }
function kb_place_row(int $id): ?array { $s = kb_db()->prepare("SELECT * FROM codes WHERE id = ? AND kind = 'place'"); $s->execute(array($id)); return $s->fetch() ?: null; }
/** 番号のいまの置き場所（最後の移動）。移動の記録がなければ null。 */
function kb_where(string $code): ?array
{
    $s = kb_db()->prepare('SELECT m.at, m.who, m.place_id, p.code place_code, p.name place_name FROM moves m LEFT JOIN codes p ON p.id = m.place_id WHERE m.code = ? ORDER BY m.id DESC LIMIT 1');
    $s->execute(array($code)); return $s->fetch() ?: null;
}
/** 置き場所に、いまある番号（最後の移動先がその置き場所のもの）。 */
function kb_place_items(int $place_id, int $limit = 500): array
{
    $s = kb_db()->prepare('SELECT m.code, m.at, m.who, k.name FROM moves m JOIN (SELECT code, MAX(id) mid FROM moves GROUP BY code) l ON l.mid = m.id LEFT JOIN codes k ON k.id = m.code_id WHERE m.place_id = ? ORDER BY m.id DESC LIMIT ' . $limit);
    $s->execute(array($place_id)); return $s->fetchAll();
}
function kb_place_counts(): array
{
    $r = array(); foreach (kb_db()->query('SELECT m.place_id, COUNT(*) n FROM moves m JOIN (SELECT code, MAX(id) mid FROM moves GROUP BY code) l ON l.mid = m.id GROUP BY m.place_id')->fetchAll() as $x) $r[(int)$x['place_id']] = (int)$x['n'];
    return $r;
}

/* ================= バーコードの読み取り（サーバー側） ================= */
/** 写真を読み、[形式, 中身] を返す。読めなければ null。1次元（lib/kb_oned.php）→ QR（lib/zxing）の順に試す。 */
function kb_read(string $file): ?array
{
    $im = @imagecreatefromstring((string)file_get_contents($file));
    if (!$im) return null;
    if (function_exists('exif_read_data')) { $ex = @exif_read_data($file); $deg = array(3 => 180, 6 => -90, 8 => 90)[(int)($ex['Orientation'] ?? 1)] ?? 0; if ($deg) $im = imagerotate($im, $deg, 0) ?: $im; }
    if (is_file(__DIR__ . '/lib/kb_oned.php')) {
        require_once __DIR__ . '/lib/kb_oned.php';
        $r = kb_oned_read($im);
        if ($r && ($r['text'] ?? '') !== '') return array((string)$r['format'], (string)$r['text']);
    }
    spl_autoload_register(function (string $c): void {
        if (strncmp($c, 'Zxing\\', 6) !== 0) return;
        $f = __DIR__ . '/lib/zxing/' . str_replace('\\', '/', substr($c, 6)) . '.php';
        if (is_file($f)) require $f;
    });
    require_once __DIR__ . '/lib/zxing/Common/customFunctions.php';
    foreach (array(800, 1200, 500) as $long) {
        $w = imagesx($im); $ht = imagesy($im); $k = $long / max($w, $ht);
        $s = $k >= 1 ? $im : imagescale($im, max(1, (int)round($w * $k)), max(1, (int)round($ht * $k)), IMG_BICUBIC);
        foreach (array(false, true) as $contrast) {
            $t = $s;
            if ($contrast) { $t = imagecreatetruecolor(imagesx($s), imagesy($s)); imagecopy($t, $s, 0, 0, 0, 0, imagesx($s), imagesy($s)); imagefilter($t, IMG_FILTER_GRAYSCALE); imagefilter($t, IMG_FILTER_CONTRAST, -40); }
            try { $r = (new Zxing\QrReader($t, Zxing\QrReader::SOURCE_TYPE_RESOURCE, false))->text(); if (is_string($r) && $r !== '') return array('QR_CODE', $r); } catch (Throwable $e) {}
        }
    }
    return null;
}
/** 読めなかった写真を、決めた日数だけ残す（読み取りの改善のため）。 */
function kb_keep_fail(string $tmp, int $check_id): void
{
    if (KB_KEEP_FAILS_DAYS <= 0 || KB_DEMO) return;
    $d = kb_dir() . '/fails'; if (!is_dir($d)) mkdir($d, 0700, true);
    @copy($tmp, $d . '/' . $check_id . '.jpg');
    foreach (glob($d . '/*.jpg') ?: array() as $f) if (filemtime($f) < time() - 86400 * KB_KEEP_FAILS_DAYS) @unlink($f);
}
/** 照合して記録する。返すのは画面に出すもの。 */
function kb_check(string $code, string $format, string $how): array
{
    $code = kb_norm($code); $db = kb_db();
    $row = $code === '' ? null : kb_code_row($code);
    if (KB_PLACES && $row && $row['kind'] === 'place') {   // 置き場所のバーコードを照合したら、そこにいまある製品を出す
        $items = kb_place_items((int)$row['id'], 30);
        return array('ok' => true, 'type' => 'place', 'result' => 'place', 'label' => '置き場所', 'code' => $code, 'format' => kb_format_name($format), 'name' => (string)$row['name'], 'note' => (string)$row['note'],
            'count' => count(kb_place_items((int)$row['id'], 100000)), 'items' => array_map(function ($i) { return array('code' => $i['code'], 'name' => (string)$i['name'], 'at' => substr((string)$i['at'], 5, 11)); }, $items));
    }
    $prev = $db->prepare("SELECT COUNT(*) n, MIN(at) first FROM checks WHERE code = ? AND result = 'yes'"); $prev->execute(array($code)); $pv = $prev->fetch();
    $who = trim(mb_substr((string)($_COOKIE['kb_who'] ?? ''), 0, 30));
    $db->prepare('INSERT INTO checks (at,code,format,result,code_id,who,how) VALUES (?,?,?,?,?,?,?)')->execute(array(kb_now(), $code, $format, $row ? 'yes' : 'no', $row['id'] ?? null, $who, $how));
    return array('ok' => true, 'result' => $row ? 'yes' : 'no', 'label' => $row ? KB_YES_LABEL : KB_NO_LABEL, 'code' => $code, 'format' => kb_format_name($format),
        'name' => (string)($row['name'] ?? ''), 'note' => (string)($row['note'] ?? ''), 'before' => $row ? (int)$pv['n'] : 0, 'first' => $row && $pv['first'] ? substr((string)$pv['first'], 0, 16) : '',
        'where' => KB_PLACES && ($w = kb_where($code)) ? array('name' => (string)($w['place_name'] ?? ''), 'at' => substr((string)$w['at'], 5, 11), 'who' => (string)$w['who']) : null);
}
/** 移動を記録する。置き場所のバーコードなら、その置き場所を選んだことにする（記録はしない）。 */
function kb_move(string $code, string $format, string $how, int $place_id): array
{
    $code = kb_norm($code); $db = kb_db();
    $row = $code === '' ? null : kb_code_row($code);
    if ($row && $row['kind'] === 'place') return array('ok' => true, 'type' => 'setplace', 'place' => (int)$row['id'], 'place_name' => (string)$row['name'], 'code' => $code, 'format' => kb_format_name($format));
    $place = $place_id ? kb_place_row($place_id) : null;
    if (!$place) return array('ok' => false, 'error' => '先に、移す先の置き場所のバーコードを撮ってください（「' . $code . '」は置き場所として登録されていません）。');
    $from = kb_where($code);
    $who = trim(mb_substr((string)($_COOKIE['kb_who'] ?? ''), 0, 30));
    $db->prepare('INSERT INTO moves (at,code,code_id,place_id,from_place_id,who,how) VALUES (?,?,?,?,?,?,?)')->execute(array(kb_now(), $code, $row['id'] ?? null, (int)$place['id'], $from['place_id'] ?? null, $who, $how));
    return array('ok' => true, 'type' => 'moved', 'code' => $code, 'format' => kb_format_name($format), 'registered' => (bool)$row, 'name' => (string)($row['name'] ?? ''),
        'place' => (int)$place['id'], 'place_name' => (string)$place['name'], 'from' => $from ? (string)$from['place_name'] : '', 'same' => $from && (int)$from['place_id'] === (int)$place['id']);
}
function kb_format_name(string $f): string
{
    return array('EAN_13' => 'JAN（EAN-13）', 'EAN_8' => 'JAN 短縮（EAN-8）', 'UPC_A' => 'UPC-A', 'UPC_E' => 'UPC-E', 'CODE_128' => 'CODE128', 'CODE_39' => 'CODE39', 'ITF' => 'ITF', 'QR_CODE' => 'QRコード', 'MANUAL' => '手入力')[$f] ?? $f;
}

/* ================= デモの見本データ ================= */
/** JAN（EAN-13）の12けたにチェックディジットを付ける。 */
function kb_ean13(string $d12): string { $s = 0; for ($i = 0; $i < 12; $i++) $s += (int)$d12[$i] * ($i % 2 ? 3 : 1); return $d12 . ((10 - $s % 10) % 10); }
/** GTIN-14（ITF-14 の外箱の番号）の13けたにチェックディジットを付ける。 */
function kb_gtin14(string $d13): string { $s = 0; for ($i = 0; $i < 13; $i++) $s += (int)$d13[$i] * ($i % 2 ? 1 : 3); return $d13 . ((10 - $s % 10) % 10); }
function kb_demo_rows(): array
{
    return array( // 番号, 名前, メモ
        array('KB-2026-000101', '見本の製品 A（1台目）', '12月入荷分'),
        array('KB-2026-000102', '見本の製品 A（2台目）', '12月入荷分'),
        array('KB-2026-000103', '見本の製品 A（3台目）', '12月入荷分'),
        array('KB-2026-000104', '見本の製品 B（1台目）', '12月入荷分'),
        array('KB-2026-000105', '見本の製品 B（2台目）', '12月入荷分'),
        array(kb_ean13('490000000001'), '見本の JAN 商品 1', 'JAN（EAN-13）の見本'),
        array(kb_ean13('490000000002'), '見本の JAN 商品 2', 'JAN（EAN-13）の見本'),
        array(kb_gtin14('1490000000001'), '見本の外箱（ITF-14）', 'ITF の見本'),
    );
}
/** デモの置き場所（CODE39）。 */
function kb_demo_places(): array
{
    return array(array('KB0001', '棚 A-01'), array('KB0002', '棚 A-02'), array('KB0003', '棚 B-01'), array('KB0004', '出荷待ち'));
}
function kb_demo_seed(PDO $db): void
{
    $ic = $db->prepare('INSERT INTO codes (code,name,note,created_at) VALUES (?,?,?,?)');
    foreach (kb_demo_rows() as $r) $ic->execute(array($r[0], $r[1], $r[2], date('Y-m-d H:i:s', strtotime('-30 days'))));
    if (KB_PLACES) kb_demo_seed_places($db);
    $ik = $db->prepare('INSERT INTO checks (at,code,format,result,code_id,who,how) VALUES (?,?,?,?,?,?,?)');
    $ik->execute(array(date('Y-m-d H:i:s', strtotime('-2 days 10:12')), 'KB-2026-000101', 'CODE_128', 'yes', 1, '田中', 'photo'));
    $ik->execute(array(date('Y-m-d H:i:s', strtotime('-2 days 10:14')), 'KB-2026-009999', 'CODE_128', 'no', null, '田中', 'photo'));
    $ik->execute(array(date('Y-m-d H:i:s', strtotime('-1 days 15:40')), kb_ean13('490000000001'), 'EAN_13', 'yes', 6, '鈴木', 'photo'));
}
function kb_demo_seed_places(PDO $db): void
{
    $ip = $db->prepare("INSERT INTO codes (code,name,note,kind,created_at) VALUES (?,?,'','place',?)"); $pid = array();
    foreach (kb_demo_places() as $r) { $ip->execute(array($r[0], $r[1], date('Y-m-d H:i:s', strtotime('-30 days')))); $pid[$r[0]] = (int)$db->lastInsertId(); }
    $im = $db->prepare('INSERT INTO moves (at,code,code_id,place_id,from_place_id,who,how) VALUES (?,?,?,?,?,?,?)');
    foreach (array(array('-3 days 09:05', 'KB-2026-000101', 1, 'KB0002', null), array('-3 days 09:06', 'KB-2026-000102', 2, 'KB0002', null), array('-3 days 09:07', 'KB-2026-000103', 3, 'KB0002', null),
                   array('-2 days 16:20', 'KB-2026-000103', 3, 'KB0004', 'KB0002'), array('-1 days 08:45', 'KB-2026-000104', 4, 'KB0003', null), array('-1 days 08:46', 'KB-2026-000105', 5, 'KB0001', null)) as $m)
        $im->execute(array(date('Y-m-d H:i:s', strtotime($m[0])), $m[1], $m[2], $pid[$m[3]], $m[4] ? $pid[$m[4]] : null, '田中', 'photo'));
}
/** ラベルの形式。13けたで JAN として正しければ EAN13、14けたの数字なら ITF14、それ以外は CODE128。 */
function kb_label_format(string $code): string
{
    if (preg_match('/^\d{13}$/', $code) && kb_ean13(substr($code, 0, 12)) === $code) return 'EAN13';
    if (preg_match('/^\d{14}$/', $code) && kb_gtin14(substr($code, 0, 13)) === $code) return 'ITF14';
    if (preg_match('/^\d+$/', $code) && strlen($code) % 2 === 0) return 'ITF';
    if (preg_match('/^[A-Z0-9]{1,10}$/', $code) && strlen($code) <= 6) return 'CODE39';
    return 'CODE128';
}

/* ================= 画面の共通部品 ================= */
function kb_head(string $title): void
{
    header('Content-Type: text/html; charset=utf-8'); header('X-Robots-Tag: noindex'); header('Cache-Control: no-store');
    $c = h(KB_BRAND_COLOR);
    echo '<!doctype html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">'
       . '<meta name="robots" content="noindex"><meta name="color-scheme" content="light only"><meta name="theme-color" content="' . $c . '"><title>' . h($title) . '</title><style>'
       . ':root{--b:' . $c . ';--bd:#075f78;--ink:#12202f;--mut:#5d6b7a;--line:#dbe5e9;--paper:#f4f8f9;--ng:#c62828;--warn:#b26a00;--ok:#0a8f5b}'
       . '*{box-sizing:border-box}html,body{overflow-x:hidden;max-width:100%}'
       . 'body{margin:0;background:var(--paper);color:var(--ink);font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","Hiragino Sans","Noto Sans JP",Meiryo,sans-serif;line-height:1.7;-webkit-text-size-adjust:100%}'
       . 'img{max-width:100%}.wrap{max-width:860px;margin:0 auto;padding:14px}'
       . 'header.top{background:#fff;border-bottom:3px solid var(--b)}header.top .wrap{display:flex;align-items:center;gap:10px;padding:9px 14px;flex-wrap:wrap}'
       . 'a.brand{display:flex;align-items:center;gap:8px;color:var(--ink);text-decoration:none;font-weight:900;font-size:17px;min-width:0}a.brand img{width:32px;height:36px;object-fit:contain;flex:0 0 auto}a.brand small{display:block;font-size:11px;font-weight:400;color:var(--mut);line-height:1.2}'
       . 'nav.tabs{display:flex;gap:6px;flex-wrap:wrap;margin-left:auto}nav.tabs a{font-size:13px;padding:5px 11px;border:1px solid var(--line);border-radius:99px;text-decoration:none;color:var(--mut);background:#fff;white-space:nowrap}nav.tabs a.on{border-color:var(--b);color:var(--bd);font-weight:800}'
       . '.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:16px;margin:12px 0;min-width:0}'
       . 'h1{font-size:20px;margin:2px 0 8px;line-height:1.4}h2{font-size:16.5px;margin:0 0 8px}p{margin:0 0 8px}.mut{color:var(--mut);font-size:13.5px}'
       . '.btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;background:var(--b);color:#fff;border:0;border-radius:14px;padding:13px 20px;font-size:16px;font-weight:800;cursor:pointer;text-decoration:none;font-family:inherit;-webkit-appearance:none}'
       . '.btn.big{width:100%;font-size:19px;padding:18px 12px}.btn.ghost{background:#fff;color:var(--bd);border:2px solid var(--b)}.btn.gray{background:#fff;color:var(--mut);border:2px solid #b9c7d2}.btn.sm{font-size:13.5px;padding:7px 13px;border-radius:10px;white-space:nowrap;flex:0 0 auto}.btn.red{background:var(--ng)}'
       . '.nums{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:8px}.nums div{border:1px solid var(--line);border-radius:12px;padding:9px 4px;text-align:center;font-size:12px;color:var(--mut);background:#fff;min-width:0}.nums b{display:block;font-size:24px;line-height:1.3;color:var(--ink)}'
       . '.nums .y b{color:var(--ok)}.nums .n b{color:var(--ng)}.nums .u b{color:var(--warn)}'
       . '.tag{display:inline-block;border-radius:99px;padding:1px 10px;font-size:12px;font-weight:800;color:#fff;white-space:nowrap}.tag.yes{background:var(--ok)}.tag.no{background:var(--ng)}.tag.unread{background:var(--warn)}'
       . 'input[type=text],input[type=password],input[type=search],select,textarea{width:100%;font-size:16px;font-family:inherit;border:2px solid var(--line);border-radius:11px;padding:10px 12px;background:#fff;color:var(--ink)}textarea{min-height:74px}'
       . 'label.f{display:block;font-size:13.5px;font-weight:800;margin:10px 0 4px}'
       . '.res{text-align:center;border-radius:18px;padding:22px 12px;color:#fff;margin:12px 0}.res b{display:block;font-size:44px;line-height:1.2;letter-spacing:.04em}.res .c{font-size:18px;font-weight:800;word-break:break-all}.res.yes{background:var(--ok)}.res.no{background:var(--ng)}'
       . '.cam{position:relative;border-radius:16px;overflow:hidden;background:#0d1a24;aspect-ratio:3/4;margin:0 0 12px}.cam video{position:absolute;inset:0;width:100%;height:100%;object-fit:cover}'
       . '.cam .guide{position:absolute;left:7%;right:7%;top:50%;height:30%;transform:translateY(-50%);border:3px solid rgba(255,255,255,.9);border-radius:12px;box-shadow:0 0 0 2000px rgba(0,0,0,.28)}.cam .guide:after{content:"";position:absolute;left:6%;right:6%;top:50%;border-top:2px solid rgba(255,80,80,.85)}'
       . '.cam .hint{position:absolute;left:0;right:0;bottom:10px;text-align:center;color:#fff;font-size:14px;font-weight:700;text-shadow:0 1px 3px #000;padding:0 8px}'
       . '.row{display:grid;gap:10px;margin-top:12px}.two{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:10px}.two>*{min-width:0}'
       . '.scroll-x{overflow-x:auto;-webkit-overflow-scrolling:touch;max-width:100%}table{border-collapse:collapse;width:100%;font-size:13.5px}th,td{border-bottom:1px solid var(--line);padding:8px 9px;text-align:left;vertical-align:top;word-break:break-word}th{background:#f1f6f7;white-space:nowrap}'
       . '.demo{background:#fff8e6;border:1px solid #e3b440;color:#6b4d00;border-radius:10px;padding:8px 12px;font-size:13px;margin:10px 0}.err{background:#fdeaea;border:1px solid #eab6b6;color:#8a2f2f;border-radius:10px;padding:8px 12px;font-size:14px;margin:10px 0}.ok-msg{background:#e7f6ee;border:1px solid #9ed3b6;color:#0a5c3b;border-radius:10px;padding:8px 12px;font-size:14px;margin:10px 0}'
       . '.labels{display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:12px}.labels>div{background:#fff;border:1.5px solid #333;border-radius:10px;padding:10px;text-align:center;min-width:0}.labels svg{max-width:100%;height:auto}.labels b{display:block;font-size:13px;line-height:1.4;word-break:break-word}.labels small{display:block;font-size:11px;color:var(--mut)}.labels .fake{border-style:dashed;border-color:var(--ng)}'
       . '[hidden]{display:none!important}'
       . 'footer{text-align:center;font-size:12px;color:var(--mut);padding:14px 0 calc(26px + env(safe-area-inset-bottom))}footer a{color:var(--mut)}'
       . '@media(max-width:520px){nav.tabs{margin-left:0;width:100%}.nums b{font-size:21px}}'
       . '@media screen and (max-width:600px){table.stack,table.stack tbody,table.stack tr,table.stack td{display:block;width:100%}table.stack tr:first-child{display:none}table.stack tr{border-bottom:1px solid var(--line);padding:9px 0}table.stack td{border:0;padding:1px 0}table.stack td:empty{display:none}table.stack td[data-l]:before{content:attr(data-l)"：";color:var(--mut);font-size:12px}table.stack td.main{font-weight:800;font-size:15px}}'
       . '@media print{header.top,.noprint,footer,.demo{display:none!important}body{background:#fff}.card{border:0;padding:0}.labels>div{break-inside:avoid}}'
       . '</style></head><body>';
}
function kb_top(string $on = ''): void
{
    $tabs = KB_PLACES ? array('' => '照合・移動', 'places' => '置き場所', 'records' => '記録', 'manage' => '番号・ラベル') : array('' => '照合する', 'records' => '記録', 'manage' => '番号・ラベル');
    echo '<header class="top"><div class="wrap"><a class="brand" href="' . h(kb_u()) . '"><img src="kbarcode-mascot.png" width="32" height="36" alt="Kurage"><span>Kurage バーコード照合<small>' . h(KB_ORG_NAME) . '</small></span></a><nav class="tabs">';
    foreach ($tabs as $p => $t) echo '<a class="' . ($p === $on ? 'on' : '') . '" href="' . h(kb_u($p)) . '">' . h($t) . '</a>';
    echo '</nav></div></header><div class="wrap">';
    if (KB_DEMO) echo '<div class="demo">これはデモです。見本のデータはあなた専用で、ほかの人には見えません。2日たつと消えます。</div>';
}
function kb_foot(): void
{
    echo '</div><footer>Kurage バーコード照合';
    if (KB_DEMO) echo '<p style="margin:6px 0">これはデモです。<a href="./#ref=kbarcode-demo-foot">製品の説明を見る</a></p><script src="https://kurage.exbridge.jp/partner-bar.js" defer></script>';
    echo '</footer></body></html>';
}
function kb_csrf(): string { if (empty($_SESSION['kb_csrf'])) $_SESSION['kb_csrf'] = bin2hex(random_bytes(16)); return '<input type="hidden" name="csrf" value="' . h($_SESSION['kb_csrf']) . '">'; }
function kb_csrf_ok(): bool { return isset($_SESSION['kb_csrf'], $_POST['csrf']) && hash_equals((string)$_SESSION['kb_csrf'], (string)$_POST['csrf']); }
function kb_is_admin(): bool { return KB_DEMO || !empty($_SESSION['kb_admin']); }
function kb_can_check(): bool { return KB_PIN === '' || !empty($_SESSION['kb_pin']) || kb_is_admin() && !KB_DEMO; }

/* ================= 入口 ================= */
session_name('kbarcode'); session_start();
$p = (string)($_GET['p'] ?? '');
if (($_GET['api'] ?? '') === 'mcp') { kb_api_mcp(); exit; }
if ($p === 'scan_api') { kb_api_scan(); exit; }
if ($p === 'pin' || (!kb_can_check() && in_array($p, array('', 'scan', 'places'), true))) { kb_page_pin($p); exit; }
if (in_array($p, array('manage', 'labels', 'records', 'csv', 'codes_csv', 'moves', 'moves_csv'), true) && !kb_is_admin()) { kb_page_login($p); exit; }
switch ($p) {
    case 'scan': kb_page_scan(); break;
    case 'records': kb_page_records(); break;
    case 'places': KB_PLACES ? kb_page_places() : kb_page_home(); break;
    case 'moves': KB_PLACES ? kb_page_moves() : kb_page_home(); break;
    case 'moves_csv': KB_PLACES ? kb_page_moves_csv() : kb_page_home(); break;
    case 'csv': kb_page_csv(); break;
    case 'codes_csv': kb_page_codes_csv(); break;
    case 'manage': kb_page_manage(); break;
    case 'labels': kb_page_labels(); break;
    case 'logout': $_SESSION = array(); header('Location: ' . kb_u()); break;
    default: kb_page_home();
}

/* ================= 画面 ================= */
function kb_page_home(): void
{
    $db = kb_db(); $today = date('Y-m-d');
    $n = array('yes' => 0, 'no' => 0, 'unread' => 0);
    $s = $db->prepare('SELECT result, COUNT(*) c FROM checks WHERE substr(at,1,10) = ? GROUP BY result'); $s->execute(array($today));
    foreach ($s->fetchAll() as $r) $n[$r['result']] = (int)$r['c'];
    $codes = (int)$db->query("SELECT COUNT(*) FROM codes WHERE active = 1 AND kind = 'item'")->fetchColumn();
    kb_head('Kurage バーコード照合｜' . KB_ORG_NAME); kb_top('');
    echo '<div class="card"><h1>' . (KB_PLACES ? 'バーコードを撮って、照合・移動を記録します' : 'バーコードを撮って、登録した番号と照合します') . '</h1>'
       . '<div class="row" style="margin-top:4px"><a class="btn big" href="' . h(kb_u('scan')) . '">バーコードを撮って照合する</a>' . (KB_PLACES ? '<a class="btn big ghost" href="' . h(kb_u('scan', array('mode' => 'move'))) . '">移動する（置き場所を記録）</a>' : '') . '</div>'
       . '<p class="mut" style="margin-top:10px">JAN・CODE128・CODE39・ITF などの1次元のバーコードと、QRコードを読みます。写真はサーバーで読み、登録した番号にあれば ' . h(KB_YES_LABEL) . '、なければ ' . h(KB_NO_LABEL) . ' を出します。' . (KB_PLACES ? 'いまの置き場所も出します。移動するときは、置き場所（棚・工程）のバーコードを撮ってから、移す製品のバーコードを続けて撮ります。' : '') . '</p></div>';
    if (KB_DEMO) echo kb_share();
    echo '<div class="nums"><div class="y"><b>' . $n['yes'] . '</b>今日の ' . h(KB_YES_LABEL) . '</div><div class="n"><b>' . $n['no'] . '</b>今日の ' . h(KB_NO_LABEL) . '</div><div class="u"><b>' . $n['unread'] . '</b>読めなかった</div><div><b>' . number_format($codes) . '</b>登録した番号</div></div>';
    $rows = $db->query('SELECT c.*, k.name FROM checks c LEFT JOIN codes k ON k.id = c.code_id ORDER BY c.id DESC LIMIT 10')->fetchAll();
    echo '<div class="card"><h2>最近の照合</h2>';
    if (!$rows) echo '<p class="mut">まだ照合の記録はありません。</p>';
    else { echo '<table class="stack"><tr><th>日時</th><th>結果</th><th>番号</th><th>名前</th></tr>'; foreach ($rows as $r) echo kb_check_tr($r); echo '</table>'; }
    if (kb_is_admin()) echo '<p style="margin:10px 0 0"><a href="' . h(kb_u('records')) . '">記録をすべて見る</a></p>';
    echo '</div>';
    if (KB_DEMO) {
        $u = kb_base() . '?d=' . kb_sandbox();
        echo '<div class="card noprint"><h2>このデモをスマホで開く</h2><p class="mut">下の QRコードをスマホで読むと、いま見ているのと同じ見本データがスマホで開きます。照合に使うバーコードは「番号・ラベル」→「ラベルを印刷する」にあります。パソコンの画面に出すか印刷して、スマホで撮ってください。</p>'
           . '<div id="selfqr" data-u="' . h($u) . '" style="width:170px"></div></div><script src="lib/qrcode.min.js"></script><script>document.querySelectorAll("[data-u]").forEach(function(el){var q=qrcode(0,"M");q.addData(el.dataset.u);q.make();el.innerHTML=q.createSvgTag({cellSize:5,margin:3})});</script>';
    }
    kb_foot();
}
function kb_check_tr(array $r): string
{
    $lab = array('yes' => KB_YES_LABEL, 'no' => KB_NO_LABEL, 'unread' => '読めない')[$r['result']] ?? $r['result'];
    return '<tr><td data-l="日時">' . h(substr((string)$r['at'], 5, 11)) . '</td><td><span class="tag ' . h($r['result']) . '">' . h($lab) . '</span></td><td class="main" style="word-break:break-all">' . h((string)$r['code']) . '</td><td data-l="名前">' . h((string)($r['name'] ?? '')) . '</td></tr>';
}
function kb_share(): string
{
    $u = dirname(kb_base()) . '/'; $t = '【Kurage バーコード照合】スマホのブラウザでバーコードを撮ると、登録した番号と照合して YES / NO を出すシステムのデモ。JAN・CODE128・ITF・QRコードを、アプリなしで読めます。';
    return '<p class="noprint" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin:0 0 12px"><a class="btn sm" style="background:#12202f" target="_blank" rel="noopener" href="https://x.com/intent/post?' . h(http_build_query(array('text' => $t, 'url' => $u . '#ref=x-share-kbarcode'))) . '">𝕏 Xで共有</a>'
         . '<button class="btn sm gray" type="button" id="kb-cp" data-copy="' . h($t . "\n" . $u . '#ref=copy-kbarcode') . '">紹介文とURLをコピー</button><span id="kb-cpok" class="mut" hidden>コピーしました</span></p>'
         . '<script>document.getElementById("kb-cp").onclick=function(){var t=this.dataset.copy,ok=document.getElementById("kb-cpok");function d(){ok.hidden=false;setTimeout(function(){ok.hidden=true},2500)}if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(t).then(d)}else{var a=document.createElement("textarea");a.value=t;document.body.appendChild(a);a.select();document.execCommand("copy");a.remove();d()}};</script>';
}

function kb_page_scan(): void
{
    $move = KB_PLACES && ($_GET['mode'] ?? '') === 'move';
    kb_head('バーコードを撮る｜Kurage バーコード照合'); kb_top('');
    echo (KB_PLACES ? '<div class="noprint" style="display:flex;gap:8px;margin:0 0 10px"><a class="btn sm ' . ($move ? 'ghost' : '') . '" href="' . h(kb_u('scan')) . '">照合する</a><a class="btn sm ' . ($move ? '' : 'ghost') . '" href="' . h(kb_u('scan', array('mode' => 'move'))) . '">移動する</a></div>' : '')
       . ($move ? '<div class="card" id="placebar" style="padding:10px 14px;border-color:var(--b)"><span class="mut">移す先：</span><b id="placename">まだ選んでいません。置き場所（棚・工程）のバーコードを撮ってください</b></div>' : '')
       . '<div id="s-cam"><div class="cam"><video id="video" playsinline muted autoplay></video><div class="guide"></div><div class="hint">バーコードを横向きにして、赤い線が縦の線を横切るように枠に入れてください</div></div>'
       . '<div class="row"><button class="btn big" id="b-shot">撮影する</button><div class="two"><button class="btn gray" type="button" id="b-type">番号を手で入れる</button><a class="btn gray" href="' . h(kb_u()) . '">終了する</a></div></div></div>'
       . '<div id="s-file" class="card" hidden><h1>バーコードを撮影してください</h1><p class="mut" id="file-why">この端末ではカメラの画面を直接表示できないため、端末のカメラを起動して撮影します。</p>'
       . '<input type="file" id="file" accept="image/*" capture="environment" hidden><div class="row"><button class="btn big" id="b-file">カメラを起動する</button><div class="two"><button class="btn gray" type="button" id="b-type2">番号を手で入れる</button><a class="btn gray" href="' . h(kb_u()) . '">終了する</a></div></div></div>'
       . '<div id="s-type" class="card" hidden><h1>番号を手で入れて照合する</h1><p class="mut">バーコードの下に印字された番号を入れてください。</p><input type="text" id="code" autocomplete="off" inputmode="text" placeholder="例: KB-2026-000101"><div class="row"><button class="btn big" id="b-send">照合する</button><button class="btn gray" type="button" id="b-back">カメラに戻る</button></div></div>'
       . '<div id="s-wait" class="card" hidden><p style="text-align:center;font-weight:800;padding:26px 0;margin:0">バーコードを読み取って照合しています…</p></div>'
       . '<div id="s-res" hidden><div class="res" id="res"></div><div class="card" id="resinfo"></div><div class="row"><button class="btn big" id="b-next">続けて撮影する</button><a class="btn gray" href="' . h(kb_u()) . '">終了する</a></div></div>'
       . '<div id="s-err" class="card" hidden><div class="err" id="errmsg"></div><div class="row"><button class="btn big" id="b-retry">もう一度撮る</button><div class="two"><button class="btn gray" type="button" id="b-type3">番号を手で入れる</button><a class="btn gray" href="' . h(kb_u()) . '">終了する</a></div></div></div><canvas id="cv" hidden></canvas>';
    echo '<script>(function(){var $=function(i){return document.getElementById(i)},ids=["s-cam","s-file","s-type","s-wait","s-res","s-err"],st=null,mode="cam",API=' . json_encode(kb_u('scan_api')) . ',MOVE=' . ($move ? 'true' : 'false') . ',PL=0;'
       . 'try{PL=parseInt(sessionStorage.getItem("kb_place")||"0",10)||0;if(MOVE&&PL)$("placename").textContent=sessionStorage.getItem("kb_place_name")||""}catch(e){}'
       . 'function show(i){ids.forEach(function(x){$(x).hidden=x!==i});window.scrollTo(0,0)}function stop(){if(st){st.getTracks().forEach(function(t){t.stop()});st=null}}'
       . 'function esc(s){return String(s).replace(/[&<>"]/g,function(c){return{"&":"&amp;","<":"&lt;",">":"&gt;","\\"":"&quot;"}[c]})}'
       . 'function open(){if(mode==="file"||!navigator.mediaDevices||!navigator.mediaDevices.getUserMedia){mode="file";show("s-file");return}'
       . 'navigator.mediaDevices.getUserMedia({audio:false,video:{facingMode:{ideal:"environment"},width:{ideal:1920},height:{ideal:1080}}}).then(function(s){st=s;$("video").srcObject=s;show("s-cam");return $("video").play()}).catch(function(e){mode="file";if(e&&e.name==="NotAllowedError")$("file-why").textContent="カメラの使用が許可されなかったため、写真を撮って送る方法に切り替えました。許可するには、ブラウザのサイトの設定でカメラを許可してください。";show("s-file")})}'
       . 'function lst(a){var s="";a.forEach(function(x){s+="<li><b style=\\"word-break:break-all\\">"+esc(x.code)+"</b> "+esc(x.name)+" <span class=\\"mut\\">"+esc(x.at)+"</span></li>"});return s?"<ul style=\\"margin:6px 0 0;padding-left:20px\\">"+s+"</ul>":""}'
       . 'function done(j){if(j.ok&&j.type==="setplace"){PL=j.place;try{sessionStorage.setItem("kb_place",String(PL));sessionStorage.setItem("kb_place_name",j.place_name)}catch(e){}$("placename").textContent=j.place_name;var r=$("res");r.className="res yes";r.innerHTML="<b style=\\"font-size:28px\\">移す先</b><span class=\\"c\\">"+esc(j.place_name)+"</span>";$("resinfo").innerHTML="<p style=\\"margin:0\\">続けて、ここへ移す製品のバーコードを撮ってください。</p>";show("s-res");return}'
       . 'if(j.ok&&j.type==="moved"){var r=$("res");r.className="res "+(j.registered?"yes":"no");r.innerHTML="<b style=\\"font-size:28px\\">移動しました</b><span class=\\"c\\">"+esc(j.code)+"</span>";$("resinfo").innerHTML="<p class=\\"mut\\" style=\\"margin:0\\">"+esc(j.format)+"</p><h2 style=\\"margin:4px 0\\">"+esc(j.name||"（名前の登録なし）")+"</h2><p style=\\"margin:0\\">"+(j.from?esc(j.from)+" → ":"")+"<b>"+esc(j.place_name)+"</b></p>"+(j.same?"<p class=\\"mut\\">前と同じ置き場所です。</p>":"")+(j.registered?"":"<div class=\\"err\\" style=\\"margin:8px 0 0\\">この番号は登録されていません。移動は記録しました。</div>");show("s-res");return}'
       . 'if(j.ok&&j.type==="place"){var r=$("res");r.className="res yes";r.innerHTML="<b style=\\"font-size:28px\\">置き場所</b><span class=\\"c\\">"+esc(j.name)+"</span>";$("resinfo").innerHTML="<p style=\\"margin:0\\">いまここにある製品：<b>"+j.count+"件</b>"+(j.count>j.items.length?"（新しい"+j.items.length+"件）":"")+"</p>"+lst(j.items);show("s-res");return}'
       . 'if(j.ok){var r=$("res");r.className="res "+j.result;r.innerHTML="<b>"+esc(j.label)+"</b><span class=\\"c\\">"+esc(j.code)+"</span>";'
       . 'var i="<p class=\\"mut\\" style=\\"margin:0\\">"+esc(j.format)+"</p>";if(j.result==="yes"){i+="<h2 style=\\"margin:4px 0\\">"+esc(j.name||"（名前の登録なし）")+"</h2>"+(j.note?"<p class=\\"mut\\">"+esc(j.note)+"</p>":"")+(j.before>0?"<div class=\\"err\\" style=\\"margin:8px 0 0\\">この番号は前にも照合しています（"+j.before+"回・初回 "+esc(j.first)+"）。同じラベルが複数ないか確かめてください。</div>":"<p class=\\"mut\\" style=\\"margin:8px 0 0\\">この番号の照合は初めてです。</p>")+(j.where?"<p style=\\"margin:8px 0 0\\">いまの置き場所：<b>"+esc(j.where.name)+"</b> <span class=\\"mut\\">（"+esc(j.where.at)+(j.where.who?" "+esc(j.where.who):"")+"）</span></p>":"")}'
       . 'else{i+="<p style=\\"margin:6px 0 0\\">この番号は登録されていません。</p>"}$("resinfo").innerHTML=i;show("s-res")}else{$("errmsg").textContent=j.error||"読み取れませんでした";show("s-err")}}'
       . 'function post(fd){if(MOVE){fd.append("mode","move");fd.append("place",String(PL))}show("s-wait");fetch(API,{method:"POST",body:fd}).then(function(r){return r.json()}).then(done).catch(function(){$("errmsg").textContent="通信できませんでした。電波の状態を確かめてください。";show("s-err")})}'
       . 'function send(src,w,h){var k=Math.min(1,1600/Math.max(w,h)),c=$("cv");c.width=Math.round(w*k);c.height=Math.round(h*k);c.getContext("2d").drawImage(src,0,0,c.width,c.height);stop();'
       . 'c.toBlob(function(b){var fd=new FormData();fd.append("image",b,"barcode.jpg");post(fd)},"image/jpeg",0.92)}'
       . 'function typ(){stop();show("s-type");$("code").value="";$("code").focus()}'
       . '$("b-shot").onclick=function(){var v=$("video");if(v.videoWidth)send(v,v.videoWidth,v.videoHeight)};$("b-file").onclick=function(){$("file").value="";$("file").click()};'
       . '$("file").onchange=function(){var f=this.files&&this.files[0];if(!f)return;var im=new Image();im.onload=function(){send(im,im.naturalWidth,im.naturalHeight)};im.src=URL.createObjectURL(f)};'
       . '["b-type","b-type2","b-type3"].forEach(function(x){$(x).onclick=typ});$("b-back").onclick=open;$("b-send").onclick=function(){var v=$("code").value.trim();if(!v)return;var fd=new FormData();fd.append("code",v);post(fd)};'
       . '$("code").onkeydown=function(e){if(e.key==="Enter")$("b-send").click()};$("b-next").onclick=open;$("b-retry").onclick=open;open()})();</script>';
    kb_foot();
}
function kb_api_scan(): void
{
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
    $out = function (int $c, array $a) { http_response_code($c); echo json_encode($a, JSON_UNESCAPED_UNICODE); };
    if (!kb_can_check()) { $out(403, array('ok' => false, 'error' => '暗証の入力が必要です')); return; }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { $out(405, array('ok' => false, 'error' => 'POST で送ってください')); return; }
    $move = KB_PLACES && ($_POST['mode'] ?? '') === 'move'; $place = (int)($_POST['place'] ?? 0);
    if (isset($_POST['code'])) {
        $c = kb_norm(mb_substr((string)$_POST['code'], 0, 100));
        if ($c === '') { $out(400, array('ok' => false, 'error' => '番号を入れてください')); return; }
        $out(200, $move ? kb_move($c, 'MANUAL', 'manual', $place) : kb_check($c, 'MANUAL', 'manual')); return;
    }
    $f = $_FILES['image'] ?? null;
    if (!$f || $f['error'] !== UPLOAD_ERR_OK) { $out(400, array('ok' => false, 'error' => '画像が届いていません')); return; }
    if ($f['size'] > 12 * 1024 * 1024 || !@getimagesize($f['tmp_name'])) { $out(415, array('ok' => false, 'error' => '画像を読めませんでした')); return; }
    if (!function_exists('imagecreatefromstring')) { $out(500, array('ok' => false, 'error' => 'サーバーに PHP の GD が入っていないため、バーコードを読めません。番号を手で入れて照合してください。')); return; }
    $r = kb_read($f['tmp_name']);
    if ($r === null) {
        if ($move) { $out(200, array('ok' => false, 'error' => 'バーコードを読み取れませんでした。バーコードを横向きにして枠いっぱいに、明るい場所で撮影してください。読めないときは、番号を手で入れられます。')); return; }
        $db = kb_db(); $who = trim(mb_substr((string)($_COOKIE['kb_who'] ?? ''), 0, 30));
        $db->prepare("INSERT INTO checks (at,code,format,result,who,how) VALUES (?,'','','unread',?,'photo')")->execute(array(kb_now(), $who));
        kb_keep_fail($f['tmp_name'], (int)$db->lastInsertId());
        $out(200, array('ok' => false, 'error' => 'バーコードを読み取れませんでした。バーコードを横向きにして枠いっぱいに、明るい場所で、光が反射しない角度で撮影してください。読めないときは、番号を手で入れて照合できます。')); return;
    }
    $out(200, $move ? kb_move($r[1], $r[0], 'photo', $place) : kb_check($r[1], $r[0], 'photo'));
}

/** AI の窓口。POST の JSON {cmd, args} を受けて、読むだけの結果を JSON で返す。 */
function kb_api_mcp(): void
{
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
    $out = function (int $c, array $a): void { http_response_code($c); echo json_encode($a, JSON_UNESCAPED_UNICODE); };
    $tok = (string)KB_API_TOKEN;
    if ($tok === '' || KB_DEMO) { $out(404, array('ok' => false, 'error' => 'AI の窓口は閉じています（KB_API_TOKEN が空）')); return; }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { $out(405, array('ok' => false, 'error' => 'POST で呼んでください')); return; }
    $ff = kb_dir() . '/mcp_fail.json'; $now = time(); $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $fails = is_file($ff) ? (json_decode((string)file_get_contents($ff), true) ?: array()) : array();
    $mine = array_values(array_filter($fails[$ip] ?? array(), function ($t) use ($now) { return $t > $now - 600; }));
    if (count($mine) >= 10) { $out(429, array('ok' => false, 'error' => '合言葉の間違いが続いたため、しばらく止めています')); return; }
    $sent = (string)($_SERVER['HTTP_X_KBARCODE_TOKEN'] ?? '');
    if ($sent === '' || !hash_equals($tok, $sent)) {
        $mine[] = $now; $fails[$ip] = $mine; @file_put_contents($ff, json_encode($fails), LOCK_EX);
        $out(401, array('ok' => false, 'error' => '合言葉（トークン）が違います')); return;
    }
    $in = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($in)) { $out(400, array('ok' => false, 'error' => '本文は JSON で送ってください')); return; }
    $cmd = (string)($in['cmd'] ?? ''); $a = is_array($in['args'] ?? null) ? $in['args'] : array(); $db = kb_db();
    try {
        if ($cmd === 'summary') {
            $ym = date('Y-m'); $s = $db->prepare('SELECT result, COUNT(*) c FROM checks WHERE substr(at,1,7) = ? GROUP BY result'); $s->execute(array($ym));
            $by = array(); foreach ($s->fetchAll() as $r) $by[$r['result']] = (int)$r['c'];
            $res = array('today' => date('Y-m-d'), 'codes' => (int)$db->query("SELECT COUNT(*) FROM codes WHERE active = 1 AND kind = 'item'")->fetchColumn(), 'checks_this_month' => $by,
                'repeated_codes_this_month' => (int)$db->query("SELECT COUNT(*) FROM (SELECT code FROM checks WHERE result = 'yes' AND substr(at,1,7) = '" . $ym . "' GROUP BY code HAVING COUNT(*) > 1)")->fetchColumn(),
                'places' => (int)$db->query("SELECT COUNT(*) FROM codes WHERE kind = 'place' AND active = 1")->fetchColumn(), 'moves_this_month' => (int)$db->query("SELECT COUNT(*) FROM moves WHERE substr(at,1,7) = '" . $ym . "'")->fetchColumn());
        } elseif ($cmd === 'lookup') {
            $c = kb_norm((string)($a['code'] ?? ''));
            if ($c === '') throw new InvalidArgumentException('code を指定してください');
            $s = $db->prepare('SELECT code,name,note,active,created_at FROM codes WHERE code = ?'); $s->execute(array($c)); $row = $s->fetch() ?: null;
            $k = $db->prepare('SELECT at,result,format,who FROM checks WHERE code = ? ORDER BY id DESC LIMIT 50'); $k->execute(array($c));
            $res = array('code' => $c, 'registered' => $row && (int)$row['active'] === 1, 'item' => $row, 'checks' => $k->fetchAll());
        } elseif ($cmd === 'checks') {
            $ym = (string)($a['month'] ?? date('Y-m'));
            if (!preg_match('/^\d{4}-\d{2}$/', $ym)) throw new InvalidArgumentException('month は YYYY-MM');
            $rs = (string)($a['result'] ?? '');
            $sql = 'SELECT c.at,c.code,c.format,c.result,c.who,k.name FROM checks c LEFT JOIN codes k ON k.id = c.code_id WHERE substr(c.at,1,7) = ?' . (in_array($rs, array('yes', 'no', 'unread'), true) ? ' AND c.result = ?' : '') . ' ORDER BY c.id DESC LIMIT 1000';
            $s = $db->prepare($sql); $s->execute(in_array($rs, array('yes', 'no', 'unread'), true) ? array($ym, $rs) : array($ym)); $res = $s->fetchAll();
        } elseif ($cmd === 'where') {
            $c = kb_norm((string)($a['code'] ?? ''));
            if ($c === '') throw new InvalidArgumentException('code を指定してください');
            $k = $db->prepare('SELECT m.at, p.name place, f.name from_place, m.who FROM moves m LEFT JOIN codes p ON p.id = m.place_id LEFT JOIN codes f ON f.id = m.from_place_id WHERE m.code = ? ORDER BY m.id DESC LIMIT 50'); $k->execute(array($c));
            $h = $k->fetchAll(); $res = array('code' => $c, 'now' => $h[0]['place'] ?? null, 'since' => $h[0]['at'] ?? null, 'moves' => $h);
        } elseif ($cmd === 'places') {
            $cnt = kb_place_counts(); $res = array();
            foreach ($db->query("SELECT id, code, name FROM codes WHERE kind = 'place' AND active = 1 ORDER BY id")->fetchAll() as $pl) {
                $one = array('code' => $pl['code'], 'name' => $pl['name'], 'count' => $cnt[(int)$pl['id']] ?? 0);
                if (($a['place'] ?? '') !== '' && ($a['place'] === $pl['code'] || $a['place'] === $pl['name'])) $one['items'] = kb_place_items((int)$pl['id'], 1000);
                $res[] = $one;
            }
        } elseif ($cmd === 'repeated') {
            $res = $db->query("SELECT code, COUNT(*) n, MIN(at) first, MAX(at) last FROM checks WHERE result = 'yes' GROUP BY code HAVING COUNT(*) > 1 ORDER BY n DESC LIMIT 200")->fetchAll();
        } else { $out(400, array('ok' => false, 'error' => '知らない cmd です: ' . $cmd)); return; }
    } catch (InvalidArgumentException $e) { $out(400, array('ok' => false, 'error' => $e->getMessage())); return; }
    $out(200, array('ok' => true, 'result' => $res));
}

function kb_month(): string { $m = (string)($_GET['m'] ?? date('Y-m')); return preg_match('/^\d{4}-\d{2}$/', $m) ? $m : date('Y-m'); }
function kb_page_records(): void
{
    $ym = kb_month(); $rs = (string)($_GET['r'] ?? '');
    $sql = 'SELECT c.*, k.name FROM checks c LEFT JOIN codes k ON k.id = c.code_id WHERE substr(c.at,1,7) = ?' . (in_array($rs, array('yes', 'no', 'unread'), true) ? ' AND c.result = ?' : '') . ' ORDER BY c.id DESC LIMIT 2000';
    $s = kb_db()->prepare($sql); $s->execute(in_array($rs, array('yes', 'no', 'unread'), true) ? array($ym, $rs) : array($ym)); $rows = $s->fetchAll();
    kb_head('照合の記録｜Kurage バーコード照合'); kb_top('records');
    $prev = date('Y-m', strtotime($ym . '-01 -1 month')); $next = date('Y-m', strtotime($ym . '-01 +1 month'));
    echo '<div class="card"><h1>照合の記録 ' . h(str_replace('-', '年', $ym)) . '月</h1><p class="noprint" style="display:flex;gap:8px;flex-wrap:wrap">'
       . '<a class="btn sm gray" href="' . h(kb_u('records', array('m' => $prev))) . '">前の月</a><a class="btn sm gray" href="' . h(kb_u('records', array('m' => $next))) . '">次の月</a>';
    foreach (array('' => 'すべて', 'yes' => KB_YES_LABEL, 'no' => KB_NO_LABEL, 'unread' => '読めない') as $k => $t) echo '<a class="btn sm ' . ($rs === $k ? '' : 'ghost') . '" href="' . h(kb_u('records', array('m' => $ym) + ($k ? array('r' => $k) : array()))) . '">' . h($t) . '</a>';
    echo '<a class="btn sm ghost" href="' . h(kb_u('csv', array('m' => $ym))) . '">CSV</a><button class="btn sm ghost" onclick="print()">印刷</button>' . (KB_PLACES ? '<a class="btn sm gray" href="' . h(kb_u('moves', array('m' => $ym))) . '">移動の記録へ</a>' : '') . '</p>';
    if (!$rows) echo '<p class="mut">この月の記録はありません。</p>';
    else { echo '<table class="stack"><tr><th>日時</th><th>結果</th><th>番号</th><th>名前</th><th>形式</th><th>照合した人</th></tr>'; foreach ($rows as $r) echo substr(kb_check_tr($r), 0, -5) . '<td data-l="形式">' . h(kb_format_name((string)$r['format'])) . '</td><td data-l="照合した人">' . h((string)$r['who']) . '</td></tr>'; echo '</table>'; }
    echo '</div>';
    kb_foot();
}
function kb_page_places(): void
{
    $db = kb_db(); $id = (int)($_GET['id'] ?? 0); $q = kb_norm((string)($_GET['q'] ?? ''));
    kb_head('置き場所｜Kurage バーコード照合'); kb_top('places');
    if ($id && ($pl = kb_place_row($id))) {
        $items = kb_place_items($id, 2000);
        echo '<div class="card"><p class="noprint" style="margin:0 0 6px"><a href="' . h(kb_u('places')) . '">← 置き場所の一覧</a></p><h1>' . h((string)$pl['name']) . '</h1><p class="mut">いまここにある製品 ' . count($items) . '件（最後に移した先がここのもの）。番号 ' . h($pl['code']) . '</p>';
        if (!$items) echo '<p class="mut">いまここにある製品はありません。</p>';
        else { echo '<table class="stack"><tr><th>番号</th><th>名前</th><th>移した日時</th><th>移した人</th></tr>'; foreach ($items as $r) echo '<tr><td class="main" style="word-break:break-all"><a href="' . h(kb_u('places', array('q' => $r['code']))) . '">' . h($r['code']) . '</a></td><td data-l="名前">' . h((string)$r['name']) . '</td><td data-l="移した日時">' . h(substr((string)$r['at'], 5, 11)) . '</td><td data-l="移した人">' . h((string)$r['who']) . '</td></tr>'; echo '</table>'; }
        echo '</div>'; kb_foot(); return;
    }
    echo '<div class="card"><h1>置き場所</h1><p class="mut">棚や工程などの置き場所ごとに、いまある製品の数です。製品の番号で探すと、いまの置き場所と移動の履歴が出ます。</p>'
       . '<form method="get" action="' . h(kb_self()) . '" style="display:flex;gap:8px"><input type="hidden" name="p" value="places"><input type="search" name="q" value="' . h($q) . '" placeholder="製品の番号で探す"><button class="btn sm">探す</button></form>';
    if ($q !== '') {
        $s = $db->prepare('SELECT m.at, m.who, p.name place, f.name from_place FROM moves m LEFT JOIN codes p ON p.id = m.place_id LEFT JOIN codes f ON f.id = m.from_place_id WHERE m.code = ? ORDER BY m.id DESC LIMIT 100'); $s->execute(array($q)); $h = $s->fetchAll();
        $row = kb_code_row($q);
        echo '<h2 style="margin-top:14px;word-break:break-all">' . h($q) . ($row ? ' <span class="mut">' . h((string)$row['name']) . '</span>' : '') . '</h2>';
        if (!$h) echo '<p class="mut">この番号の移動の記録はありません。</p>';
        else { echo '<p>いまの置き場所：<b>' . h((string)$h[0]['place']) . '</b></p><table class="stack"><tr><th>日時</th><th>移動</th><th>移した人</th></tr>'; foreach ($h as $r) echo '<tr><td data-l="日時">' . h(substr((string)$r['at'], 0, 16)) . '</td><td class="main">' . h(($r['from_place'] ? $r['from_place'] . ' → ' : '') . $r['place']) . '</td><td data-l="移した人">' . h((string)$r['who']) . '</td></tr>'; echo '</table>'; }
    }
    echo '</div>';
    $cnt = kb_place_counts(); $pls = $db->query("SELECT * FROM codes WHERE kind = 'place' AND active = 1 ORDER BY id")->fetchAll();
    echo '<div class="card">';
    if (!$pls) echo '<p class="mut">置き場所が登録されていません。「番号・ラベル」で種類を「置き場所」にして登録してください。</p>';
    else { echo '<table class="stack"><tr><th>置き場所</th><th>いまある製品</th><th>番号</th></tr>'; foreach ($pls as $pl) echo '<tr><td class="main"><a href="' . h(kb_u('places', array('id' => $pl['id']))) . '">' . h((string)$pl['name']) . '</a></td><td data-l="いまある製品"><b>' . number_format($cnt[(int)$pl['id']] ?? 0) . '</b>件</td><td data-l="番号" style="word-break:break-all">' . h($pl['code']) . '</td></tr>'; echo '</table>'; }
    echo '<p class="noprint" style="margin:12px 0 0"><a class="btn sm" href="' . h(kb_u('scan', array('mode' => 'move'))) . '">移動する</a></p></div>';
    kb_foot();
}
function kb_page_moves(): void
{
    $ym = kb_month();
    $s = kb_db()->prepare('SELECT m.*, k.name, p.name place, f.name from_place FROM moves m LEFT JOIN codes k ON k.id = m.code_id LEFT JOIN codes p ON p.id = m.place_id LEFT JOIN codes f ON f.id = m.from_place_id WHERE substr(m.at,1,7) = ? ORDER BY m.id DESC LIMIT 2000'); $s->execute(array($ym)); $rows = $s->fetchAll();
    kb_head('移動の記録｜Kurage バーコード照合'); kb_top('records');
    $prev = date('Y-m', strtotime($ym . '-01 -1 month')); $next = date('Y-m', strtotime($ym . '-01 +1 month'));
    echo '<div class="card"><h1>移動の記録 ' . h(str_replace('-', '年', $ym)) . '月</h1><p class="noprint" style="display:flex;gap:8px;flex-wrap:wrap">'
       . '<a class="btn sm gray" href="' . h(kb_u('moves', array('m' => $prev))) . '">前の月</a><a class="btn sm gray" href="' . h(kb_u('moves', array('m' => $next))) . '">次の月</a>'
       . '<a class="btn sm ghost" href="' . h(kb_u('moves_csv', array('m' => $ym))) . '">CSV</a><button class="btn sm ghost" onclick="print()">印刷</button><a class="btn sm gray" href="' . h(kb_u('records', array('m' => $ym))) . '">照合の記録へ</a></p>';
    if (!$rows) echo '<p class="mut">この月の移動の記録はありません。</p>';
    else { echo '<table class="stack"><tr><th>日時</th><th>番号</th><th>名前</th><th>移動</th><th>移した人</th></tr>'; foreach ($rows as $r) echo '<tr><td data-l="日時">' . h(substr((string)$r['at'], 5, 11)) . '</td><td class="main" style="word-break:break-all">' . h($r['code']) . '</td><td data-l="名前">' . h((string)$r['name']) . '</td><td data-l="移動">' . h(($r['from_place'] ? $r['from_place'] . ' → ' : '') . $r['place']) . '</td><td data-l="移した人">' . h((string)$r['who']) . '</td></tr>'; echo '</table>'; }
    echo '</div>';
    kb_foot();
}
function kb_page_moves_csv(): void
{
    $ym = kb_month(); $s = kb_db()->prepare('SELECT m.at, m.code, k.name, f.name from_place, p.name place, m.who, m.how FROM moves m LEFT JOIN codes k ON k.id = m.code_id LEFT JOIN codes p ON p.id = m.place_id LEFT JOIN codes f ON f.id = m.from_place_id WHERE substr(m.at,1,7) = ? ORDER BY m.id'); $s->execute(array($ym));
    $rows = array_map(function ($r) { return array($r['at'], $r['code'], $r['name'], $r['from_place'], $r['place'], $r['who'], $r['how'] === 'manual' ? '手入力' : '写真'); }, $s->fetchAll());
    kb_csv_out('kbarcode_moves_' . $ym . '.csv', array('日時', '番号', '名前', '移す前', '移した先', '移した人', '方法'), $rows);
}
function kb_csv_out(string $name, array $head, array $rows): void
{
    header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="' . $name . '"');
    $o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF"); fputcsv($o, $head);
    foreach ($rows as $r) fputcsv($o, array_map(function ($v) { $v = (string)$v; return preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v; }, $r));
    fclose($o);
}
function kb_page_csv(): void
{
    $ym = kb_month(); $s = kb_db()->prepare('SELECT c.at,c.result,c.code,k.name,c.format,c.who,c.how FROM checks c LEFT JOIN codes k ON k.id = c.code_id WHERE substr(c.at,1,7) = ? ORDER BY c.id'); $s->execute(array($ym));
    $rows = array_map(function ($r) { return array($r['at'], array('yes' => KB_YES_LABEL, 'no' => KB_NO_LABEL, 'unread' => '読めない')[$r['result']] ?? $r['result'], $r['code'], $r['name'], kb_format_name((string)$r['format']), $r['who'], $r['how'] === 'manual' ? '手入力' : '写真'); }, $s->fetchAll());
    kb_csv_out('kbarcode_checks_' . $ym . '.csv', array('日時', '結果', '番号', '名前', '形式', '照合した人', '方法'), $rows);
}
function kb_page_codes_csv(): void
{
    $rows = array_map(function ($r) { return array($r[0], $r[1], $r[2], $r[3] === 'place' ? '置き場所' : '製品', $r[4]); }, kb_db()->query('SELECT code,name,note,kind,created_at FROM codes WHERE active = 1 ORDER BY id')->fetchAll(PDO::FETCH_NUM));
    kb_csv_out('kbarcode_codes_' . date('Ymd') . '.csv', array('番号', '名前', 'メモ', '種類', '登録日時'), $rows);
}
/** CSV を読んで登録する。1列目=番号・2列目=名前・3列目=メモ・4列目=種類（「置き場所」なら置き場所、それ以外は製品）。同じ番号がすでにあれば上書きしない。 */
function kb_import_csv(string $tmp): array
{
    $raw = (string)file_get_contents($tmp);
    if (strncmp($raw, "\xEF\xBB\xBF", 3) === 0) $raw = substr($raw, 3);
    if (!mb_check_encoding($raw, 'UTF-8')) $raw = (string)mb_convert_encoding($raw, 'UTF-8', 'SJIS-win');
    $fp = fopen('php://temp', 'w+'); fwrite($fp, $raw); rewind($fp);
    $db = kb_db(); $ins = $db->prepare('INSERT OR IGNORE INTO codes (code,name,note,kind,created_at) VALUES (?,?,?,?,?)'); $now = kb_now();
    $added = 0; $dup = 0; $bad = 0; $line = 0;
    $db->beginTransaction();
    while (($r = fgetcsv($fp)) !== false) {
        $line++; $c = kb_norm((string)($r[0] ?? ''));
        if ($line === 1 && preg_match('/^(番号|code|コード|シリアル)/iu', $c)) continue;
        if ($c === '' || mb_strlen($c) > 100) { if ($c !== '') $bad++; continue; }
        $kind = KB_PLACES && preg_match('/^(置き場所|場所|place|location)$/iu', kb_norm((string)($r[3] ?? ''))) ? 'place' : 'item';
        $ins->execute(array($c, mb_substr(kb_norm((string)($r[1] ?? '')), 0, 200), mb_substr(kb_norm((string)($r[2] ?? '')), 0, 500), $kind, $now));
        if ($ins->rowCount()) $added++; else $dup++;
    }
    $db->commit(); fclose($fp);
    return array($added, $dup, $bad);
}
function kb_page_manage(): void
{
    $db = kb_db(); $msg = ''; $err = '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (!$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) $err = 'ファイルが大きすぎて受け取れませんでした（このサーバーで送れる大きさは ' . ini_get('post_max_size') . ' までです）。CSV をいくつかに分けて取り込んでください。';
        elseif (!kb_csrf_ok()) $err = '画面を開き直してから、もう一度送ってください。';
        elseif (($_POST['do'] ?? '') === 'add') {
            $c = kb_norm(mb_substr((string)($_POST['code'] ?? ''), 0, 100));
            if ($c === '') $err = '番号を入れてください。';
            else {
                $s = $db->prepare('INSERT OR IGNORE INTO codes (code,name,note,kind,created_at) VALUES (?,?,?,?,?)'); $s->execute(array($c, mb_substr(trim((string)($_POST['name'] ?? '')), 0, 200), mb_substr(trim((string)($_POST['note'] ?? '')), 0, 500), KB_PLACES && ($_POST['kind'] ?? '') === 'place' ? 'place' : 'item', kb_now()));
                if ($s->rowCount()) $msg = '「' . $c . '」を登録しました。';
                else { $db->prepare('UPDATE codes SET active = 1 WHERE code = ?')->execute(array($c)); $msg = '「' . $c . '」はすでに登録されています（止めていたものは使える状態に戻しました）。'; }
            }
        } elseif (($_POST['do'] ?? '') === 'csv') {
            $f = $_FILES['csv'] ?? null;
            if ($f && in_array($f['error'], array(UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE), true)) $err = 'ファイルが大きすぎます（このサーバーで送れる大きさは ' . ini_get('upload_max_filesize') . ' までです）。CSV をいくつかに分けて取り込んでください。';
            elseif (!$f || $f['error'] !== UPLOAD_ERR_OK) $err = 'CSV ファイルを選んでください。';
            else { $t0 = microtime(true); list($a, $d, $b) = kb_import_csv($f['tmp_name']); $msg = sprintf('%s件を登録しました。すでにあった %s件は上書きしていません。%s（%.1f秒）', number_format($a), number_format($d), $b ? '長すぎて登録しなかった行が ' . $b . '件あります。' : '', microtime(true) - $t0); }
        } elseif (($_POST['do'] ?? '') === 'off') {
            $db->prepare('UPDATE codes SET active = 0 WHERE id = ?')->execute(array((int)($_POST['id'] ?? 0))); $msg = '照合に使わないようにしました（記録は残ります）。';
        }
    }
    $q = trim((string)($_GET['q'] ?? '')); $pg = max(1, (int)($_GET['pg'] ?? 1)); $per = 100;
    $where = 'active = 1' . ($q !== '' ? ' AND (code LIKE :q OR name LIKE :q OR note LIKE :q)' : '');
    $cnt = $db->prepare('SELECT COUNT(*) FROM codes WHERE ' . $where); if ($q !== '') $cnt->bindValue(':q', '%' . $q . '%'); $cnt->execute(); $total = (int)$cnt->fetchColumn();
    $ls = $db->prepare('SELECT * FROM codes WHERE ' . $where . ' ORDER BY id DESC LIMIT ' . $per . ' OFFSET ' . (($pg - 1) * $per)); if ($q !== '') $ls->bindValue(':q', '%' . $q . '%'); $ls->execute(); $rows = $ls->fetchAll();
    kb_head('番号とラベル｜Kurage バーコード照合'); kb_top('manage');
    if ($msg) echo '<div class="ok-msg">' . h($msg) . '</div>'; if ($err) echo '<div class="err">' . h($err) . '</div>';
    echo '<div class="card"><h1>照合に使う番号</h1><p class="mut">登録した番号と、撮ったバーコードの中身が1字でも違えば ' . h(KB_NO_LABEL) . ' になります。製品ごとに違う番号（シリアル番号）を登録すると、同じ番号を何度も照合したことにも気づけます。' . (KB_PLACES ? '棚や工程は、種類を「置き場所」にして登録し、ラベルを貼ります。' : '') . '</p>'
       . '<p class="noprint" style="display:flex;gap:8px;flex-wrap:wrap"><a class="btn sm" href="' . h(kb_u('labels')) . '">ラベルを印刷する</a><a class="btn sm ghost" href="' . h(kb_u('codes_csv')) . '">番号の CSV</a>' . (!KB_DEMO ? '<a class="btn sm gray" href="' . h(kb_u('logout')) . '">管理を終わる</a>' : '') . '</p></div>';
    echo '<div class="two"><form class="card" method="post" action="' . h(kb_u('manage')) . '">' . kb_csrf() . '<input type="hidden" name="do" value="add"><h2>1件ずつ登録</h2>'
       . '<label class="f" for="code">番号（バーコードの中身）</label><input type="text" id="code" name="code" maxlength="100" required placeholder="例: KB-2026-000201">'
       . (KB_PLACES ? '<label class="f" for="kind">種類</label><select id="kind" name="kind"><option value="item">製品（照合・移動するもの）</option><option value="place">置き場所（棚・工程など）</option></select>' : '')
       . '<label class="f" for="name">名前（任意' . (KB_PLACES ? '・置き場所は必ず' : '') . '）</label><input type="text" id="name" name="name" maxlength="200" placeholder="例: 見本の製品 A"><label class="f" for="note">メモ（任意）</label><input type="text" id="note" name="note" maxlength="500">'
       . '<div class="row"><button class="btn">登録する</button></div></form>'
       . '<form class="card" method="post" enctype="multipart/form-data" action="' . h(kb_u('manage')) . '">' . kb_csrf() . '<input type="hidden" name="do" value="csv"><h2>CSV でまとめて登録</h2>'
       . '<p class="mut">1列目に番号、2列目に名前、3列目にメモ' . (KB_PLACES ? '、4列目に種類（置き場所の行だけ「置き場所」と書く。2列目から後はなくてもよい）' : '（2列目・3列目はなくてもよい）') . '。UTF-8 と Shift_JIS のどちらでも読めます。すでにある番号は上書きしません。このサーバーで一度に送れるのは ' . h(ini_get('upload_max_filesize')) . ' までです。</p>'
       . '<input type="file" name="csv" accept=".csv,text/csv" required style="font-size:15px;max-width:100%"><div class="row"><button class="btn">取り込む</button></div></form></div>';
    echo '<div class="card"><form method="get" action="' . h(kb_self()) . '" style="display:flex;gap:8px"><input type="hidden" name="p" value="manage"><input type="search" name="q" value="' . h($q) . '" placeholder="番号・名前・メモで探す"><button class="btn sm">探す</button></form>'
       . '<p class="mut" style="margin:8px 0">' . number_format($total) . '件' . ($total > $per ? '（' . $per . '件ずつ表示）' : '') . '</p>';
    if ($rows) {
        echo '<table class="stack"><tr><th>番号</th><th>名前</th><th>メモ</th><th></th></tr>';
        foreach ($rows as $r) echo '<tr><td class="main" style="word-break:break-all">' . h($r['code']) . '</td><td data-l="名前">' . ($r['kind'] === 'place' ? '<span class="tag" style="background:var(--bd)">置き場所</span> ' : '') . h((string)$r['name']) . '</td><td data-l="メモ">' . h((string)$r['note']) . '</td><td><form method="post" action="' . h(kb_u('manage', array('q' => $q, 'pg' => $pg))) . '" onsubmit="return confirm(\'この番号を照合に使わないようにしますか？\')">' . kb_csrf() . '<input type="hidden" name="do" value="off"><input type="hidden" name="id" value="' . (int)$r['id'] . '"><button class="btn sm gray">使わない</button></form></td></tr>';
        echo '</table>';
    }
    if ($total > $per) {
        echo '<p style="display:flex;gap:8px;margin-top:10px">';
        if ($pg > 1) echo '<a class="btn sm gray" href="' . h(kb_u('manage', array('q' => $q, 'pg' => $pg - 1))) . '">前へ</a>';
        if ($pg * $per < $total) echo '<a class="btn sm gray" href="' . h(kb_u('manage', array('q' => $q, 'pg' => $pg + 1))) . '">次へ</a>';
        echo '</p>';
    }
    echo '</div>';
    kb_foot();
}
function kb_page_labels(): void
{
    $q = trim((string)($_GET['q'] ?? ''));
    $s = kb_db()->prepare('SELECT * FROM codes WHERE active = 1' . ($q !== '' ? ' AND (code LIKE ? OR name LIKE ?)' : '') . ' ORDER BY id LIMIT 60'); $s->execute($q !== '' ? array('%' . $q . '%', '%' . $q . '%') : array());
    $rows = $s->fetchAll();
    if (KB_DEMO) { $rows[] = array('code' => 'KB-2026-009999', 'name' => '登録していない番号（NO の見本）', 'fake' => 1); $rows[] = array('code' => kb_ean13('490000000009'), 'name' => '登録していない JAN（NO の見本）', 'fake' => 1); }
    kb_head('ラベル｜Kurage バーコード照合'); kb_top('manage');
    echo '<div class="card noprint"><h1>バーコードのラベル</h1><p class="mut">登録した番号のバーコードです（最初の60件。番号や名前で絞り込めます）。印刷して貼るか、パソコンの画面に出してスマホで撮って試せます。JAN として正しい13けたは JAN、14けたの数字は ITF、6字までの英数字は CODE39、それ以外は CODE128 で作ります。</p>'
       . '<form method="get" action="' . h(kb_self()) . '" style="display:flex;gap:8px"><input type="hidden" name="p" value="labels"><input type="search" name="q" value="' . h($q) . '" placeholder="番号・名前で絞り込む"><button class="btn sm">絞り込む</button><button class="btn sm ghost" type="button" onclick="print()">印刷</button></form></div><div class="labels">';
    foreach ($rows as $r) echo '<div class="' . (!empty($r['fake']) ? 'fake' : '') . '"><svg class="bc" data-v="' . h($r['code']) . '" data-f="' . h(kb_label_format($r['code'])) . '"></svg><b>' . h((string)$r['name']) . '</b><small>' . h(kb_label_format($r['code'])) . '</small></div>';
    echo '</div><script src="lib/JsBarcode.all.min.js"></script><script>document.querySelectorAll("svg.bc").forEach(function(el){try{JsBarcode(el,el.dataset.v,{format:el.dataset.f,width:2,height:70,fontSize:15,margin:12,flat:true})}catch(e){JsBarcode(el,el.dataset.v,{format:"CODE128",width:2,height:70,fontSize:15,margin:12})}});</script>';
    kb_foot();
}
function kb_page_login(string $back): void
{
    $err = '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (KB_ADMIN_PASS === '') $err = '管理の合言葉が設定されていません。kbarcode_config.php に KB_ADMIN_PASS を書いてください。';
        elseif (!kb_csrf_ok()) $err = '画面を開き直してから、もう一度入れてください。';
        else {
            usleep(400000);
            if (hash_equals((string)KB_ADMIN_PASS, (string)($_POST['pass'] ?? ''))) { session_regenerate_id(true); $_SESSION['kb_admin'] = 1; header('Location: ' . kb_u($back ?: 'manage')); exit; }
            $err = '合言葉が違います。';
        }
    }
    kb_head('管理の入口｜Kurage バーコード照合'); kb_top($back);
    echo '<form class="card" method="post" action="' . h(kb_u($back)) . '" style="max-width:420px">' . kb_csrf() . '<h1>管理の入口</h1>' . ($err ? '<div class="err">' . h($err) . '</div>' : '')
       . '<label class="f" for="pass">合言葉</label><input type="password" id="pass" name="pass" autocomplete="current-password" required><div class="row"><button class="btn">入る</button></div></form>';
    kb_foot();
}
function kb_page_pin(string $back): void
{
    $err = '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (!kb_csrf_ok()) $err = '画面を開き直してから、もう一度入れてください。';
        else {
            usleep(400000);
            if (hash_equals((string)KB_PIN, (string)($_POST['pin'] ?? ''))) {
                $_SESSION['kb_pin'] = 1; $who = trim(mb_substr((string)($_POST['who'] ?? ''), 0, 30));
                if ($who !== '') setcookie('kb_who', $who, array('expires' => time() + 86400 * 365, 'path' => kb_cookie_path(), 'secure' => kb_https(), 'samesite' => 'Lax'));
                header('Location: ' . kb_u($back === 'pin' ? '' : $back)); exit;
            }
            $err = '暗証が違います。';
        }
    }
    kb_head('暗証｜Kurage バーコード照合'); kb_top('');
    echo '<form class="card" method="post" action="' . h(kb_u('pin', array())) . '" style="max-width:420px">' . kb_csrf() . '<h1>照合する人の暗証</h1>' . ($err ? '<div class="err">' . h($err) . '</div>' : '')
       . '<label class="f" for="pin">暗証</label><input type="password" id="pin" name="pin" inputmode="numeric" required><label class="f" for="who">名前（記録に残ります）</label><input type="text" id="who" name="who" maxlength="30" value="' . h((string)($_COOKIE['kb_who'] ?? '')) . '" placeholder="例: 田中">'
       . '<div class="row"><button class="btn">はじめる</button></div></form>';
    kb_foot();
}
