<?php
// デモのトップ：Kurage バーコード照合 の説明。照合の画面は kbarcode.php
$url = 'https://proto.exbridge.jp/kbarcode/';
$store = 'https://kappstore.exbridge.jp/app.php?id=__KAPPSTORE_ID__';
$title = 'バーコード照合システム｜スマホで撮って登録番号とYES/NO（Kurage バーコード照合）';
$desc = 'スマホのブラウザでバーコードを撮ると、サーバーが写真から読み取り、登録した番号と照合して YES / NO を出すシステムのデモです。JAN・CODE128・CODE39・ITF の1次元バーコードとQRコードを、アプリなしで読みます。入荷・出荷の検品や棚卸しに。';
$share = '【Kurage バーコード照合】スマホのブラウザでバーコードを撮ると、登録した番号と照合して YES / NO を出すシステムのデモ。JAN・CODE128・ITF・QRコードを、アプリなしで読めます。';
$faq = array(
    array('スマホにアプリを入れる必要がありますか？', 'いりません。iPhone・Android のブラウザで開き、画面の「バーコードを撮って照合する」で撮影します。カメラの画面を出せない端末では、端末のカメラを起動して撮った写真を送ります。'),
    array('どの種類のバーコードを読めますか？', '1次元のバーコードは JAN（EAN-13・EAN-8）、UPC-A、CODE128、CODE39、ITF を読みます。QRコードも読めます。写真はスマホでは読まず、サーバーの PHP で読みます。'),
    array('バーコードの読み取りは、スマホではなくサーバーでするのですか？', 'はい。スマホは撮影して写真を送るだけで、読み取りと照合はサーバーでします。読み方を直したり、読める種類を増やしたりしても、スマホ側は何も入れ直さずに済みます。'),
    array('本物か偽物かを見分けられますか？', '登録した番号にあるかどうかを照合します。製品ごとに違う番号（シリアル番号）を印刷して登録しておけば、登録のない番号は NO になり、同じ番号を何度も照合したときは画面で知らせます。JAN のように同じ品物に同じ番号が入るバーコードでは、本物と偽物の区別はできません。'),
    array('番号はどうやって登録しますか？', '管理画面で1件ずつ入れるか、CSV でまとめて取り込みます。CSV は UTF-8 と Shift_JIS のどちらでも読め、すでにある番号は上書きしません。'),
    array('読めなかったときはどうなりますか？', '撮り直すか、バーコードの下に印字された番号を手で入れて照合できます。読めなかった写真はサーバーに14日だけ残し、読み取りの改善に使えます（日数は設定で変えられます）。'),
    array('どこにデータが置かれますか？', '自社のサーバーやレンタルサーバーに置いた PHP と SQLite のファイルに入ります。外部のクラウドサービスへは送りません。'),
);
$ld = array('@context' => 'https://schema.org', '@graph' => array(
    array('@type' => 'WebPage', 'name' => $title, 'url' => $url, 'description' => $desc, 'inLanguage' => 'ja'),
    array('@type' => 'SoftwareApplication', 'name' => 'Kurage バーコード照合', 'applicationCategory' => 'BusinessApplication', 'operatingSystem' => 'Web（PHP）',
          'url' => $url, 'image' => $url . 'kbarcode-ogp.png', 'description' => $desc, 'publisher' => array('@type' => 'Organization', 'name' => '株式会社エクスブリッジ', 'url' => 'https://exbridge.jp/')),
    array('@type' => 'FAQPage', 'mainEntity' => array_map(fn($q) => array('@type' => 'Question', 'name' => $q[0], 'acceptedAnswer' => array('@type' => 'Answer', 'text' => $q[1])), $faq)),
    array('@type' => 'BreadcrumbList', 'itemListElement' => array(
        array('@type' => 'ListItem', 'position' => 1, 'name' => 'デモ一覧', 'item' => 'https://proto.exbridge.jp/'),
        array('@type' => 'ListItem', 'position' => 2, 'name' => 'Kurage バーコード照合', 'item' => $url))),
));
function e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
$results = is_file(__DIR__ . '/results.php') ? (include __DIR__ . '/results.php') : array();
?><!doctype html>
<html lang="ja"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= e($title) ?></title>
<meta name="description" content="<?= e($desc) ?>">
<link rel="canonical" href="<?= e($url) ?>">
<meta name="robots" content="index,follow,max-image-preview:large">
<meta name="color-scheme" content="light only">
<meta property="og:type" content="website"><meta property="og:site_name" content="株式会社エクスブリッジ">
<meta property="og:title" content="<?= e($title) ?>"><meta property="og:description" content="<?= e($desc) ?>">
<meta property="og:url" content="<?= e($url) ?>"><meta property="og:image" content="<?= e($url) ?>kbarcode-ogp.png"><meta property="og:image:width" content="1200"><meta property="og:image:height" content="630"><meta property="og:locale" content="ja_JP">
<meta name="twitter:card" content="summary_large_image"><meta name="twitter:image" content="<?= e($url) ?>kbarcode-ogp.png">
<script type="application/ld+json"><?= json_encode($ld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?></script>
<style>
:root{--b:#0a7fa0;--bd:#075f78;--ink:#12202f;--mut:#5d6b7a;--line:#dbe5e9;--paper:#f4f8f9}
*{box-sizing:border-box}html,body{overflow-x:hidden;max-width:100%}
body{margin:0;background:var(--paper);color:var(--ink);font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","Hiragino Sans","Noto Sans JP",sans-serif;line-height:1.8}
img{max-width:100%;height:auto}
.wrap{width:min(1060px,calc(100% - 32px));margin:0 auto}
header{background:#fff;border-bottom:1px solid var(--line)}
header .wrap{display:flex;align-items:center;gap:10px;padding:12px 0}
header a.brand{display:flex;align-items:center;gap:9px;color:var(--ink);text-decoration:none;font-weight:900}
.brand-mark{width:32px;height:32px;object-fit:contain}
.hero{display:grid;grid-template-columns:minmax(0,1.4fr) minmax(0,.8fr);gap:28px;align-items:center;padding:36px 0 18px}
.hero>*{min-width:0}
.eyebrow{display:inline-block;background:#e1f2f8;color:var(--bd);border-radius:99px;padding:4px 12px;font-size:12.5px;font-weight:900}
h1{font-size:clamp(25px,5.4vw,40px);line-height:1.35;margin:12px 0}
.lead{color:var(--mut);font-size:16.5px;margin:0 0 14px}
.mascot{width:240px;height:auto;object-fit:contain;justify-self:center}
.btns{display:flex;gap:10px;flex-wrap:wrap}
.btn{display:inline-flex;align-items:center;gap:6px;background:var(--b);color:#fff;font-weight:900;text-decoration:none;padding:13px 24px;border-radius:999px;border:0;font-size:16px;font-family:inherit;cursor:pointer}
.btn.ghost{background:#fff;color:var(--bd);border:1.5px solid var(--b)}
.pshare{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin:0 0 18px}
.pshare .btn{padding:7px 15px;font-size:13.5px;background:#fff;color:var(--ink);border:1.5px solid #b9c7d2}
.pshare .btn.xb{background:#12202f;color:#fff;border-color:#12202f}.pshare .ok{font-size:13px;color:var(--bd);font-weight:800}
.hint{font-size:13px;color:var(--mut);margin-top:8px}
section{padding:22px 0}
h2{font-size:23px;margin:0 0 12px}
.grid3{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}
.grid2{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}
.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:18px 20px;box-shadow:0 1px 2px rgba(18,32,47,.04);min-width:0}
.card h3{margin:0 0 6px;font-size:17px}.card p{margin:0;font-size:15px;color:#33454f}
.tag{display:inline-block;font-size:12px;font-weight:900;color:var(--bd);background:#e1f2f8;border-radius:99px;padding:2px 10px;margin-bottom:8px}
.rule{border-left:6px solid var(--b)}
.steps{counter-reset:s;display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}
.steps .card::before{counter-increment:s;content:counter(s);display:inline-flex;width:30px;height:30px;border-radius:50%;background:var(--b);color:#fff;font-weight:900;align-items:center;justify-content:center;margin-bottom:8px}
ul.res{margin:6px 0 0;padding-left:20px;font-size:15px;color:#33454f}
details{background:#fff;border:1px solid var(--line);border-radius:12px;padding:12px 16px;margin:0 0 10px}
summary{font-weight:800;cursor:pointer}details p{margin:8px 0 0;color:#33454f}
footer{padding:26px 0 36px;text-align:center;font-size:13px;color:var(--mut)}footer a{color:var(--mut)}
[hidden]{display:none!important}
@media(max-width:760px){.hero,.grid3,.grid2,.steps{grid-template-columns:minmax(0,1fr)}.mascot{width:170px}}
</style><script>(function(){var s=document.createElement("script");s.src="https://kurage.exbridge.jp/simpletrack.php?url="+encodeURIComponent(location.href)+"&ref="+encodeURIComponent(document.referrer);s.async=true;document.head.appendChild(s)})();</script></head><body>
<header><div class="wrap"><a class="brand" href="./"><img class="brand-mark" src="https://exbridge.jp/images/logo-mark-128.png" width="32" height="32" alt="株式会社エクスブリッジ">Kurage バーコード照合</a></div></header>
<main class="wrap">
<div class="hero">
  <div>
    <span class="eyebrow">入荷・出荷の検品、棚卸しに</span>
    <h1>バーコードを撮ると、登録した番号と照合して YES / NO。</h1>
    <p class="lead">倉庫や店舗、工場で使われている1次元のバーコードを、スマホのブラウザで撮るだけ。写真はサーバーで読み、登録した番号にあれば YES、なければ NO を大きく出します。JAN・CODE128・CODE39・ITF と QRコードに対応し、アプリのインストールはいりません。</p>
    <div class="pshare">
      <a class="btn xb" target="_blank" rel="noopener" href="https://x.com/intent/post?<?= e(http_build_query(array('text' => $share, 'url' => $url . '#ref=x-share-kbarcode'))) ?>">𝕏 Xで共有</a>
      <button class="btn cp" type="button" data-copy="<?= e($share . "\n" . $url . '#ref=copy-kbarcode') ?>">紹介文とURLをコピー</button>
      <span class="ok" hidden>コピーしました</span>
    </div>
    <div class="btns"><a class="btn" href="kbarcode.php">デモを開く</a><a class="btn ghost" href="kbarcode.php?p=labels">見本のバーコードを見る</a></div>
    <p class="hint">デモの会社は「くらげ製作所」です。見本の番号が8件入っています。パソコンで見本のバーコードを画面に出し、スマホで撮って試せます。登録していない番号の見本（NO になるもの）もあります。</p>
  </div>
  <img class="mascot" src="https://kurage.exbridge.jp/images/kurage-mascot-cutout.png" width="240" height="240" alt="Kurage のマスコット">
</div>

<section><h2>できること</h2><div class="grid3">
  <div class="card"><span class="tag">照合する人</span><h3>撮るだけで YES / NO</h3><p>画面の「バーコードを撮って照合する」で撮影。登録した番号にあれば YES と名前、なければ NO を大きく出します。そのまま続けて次を撮れます。</p></div>
  <div class="card"><span class="tag">照合する人</span><h3>1次元のバーコードと QRコード</h3><p>JAN（EAN-13・EAN-8）、UPC-A、CODE128、CODE39、ITF と QRコード。読めないときは、印字された番号を手で入れて照合できます。</p></div>
  <div class="card"><span class="tag">照合する人</span><h3>同じ番号の照合に気づく</h3><p>製品ごとに違う番号を登録しておくと、前にも照合した番号のときは回数と初回の日時を画面に出します。</p></div>
  <div class="card"><span class="tag">管理する人</span><h3>番号は CSV でまとめて登録</h3><p>1列目に番号、2列目に名前。UTF-8 と Shift_JIS のどちらでも読み、すでにある番号は上書きしません。数十万件でも検索は番号の索引で引きます。</p></div>
  <div class="card"><span class="tag">記録</span><h3>照合の記録を、印刷と CSV で</h3><p>いつ・どの番号を・誰が照合し、YES / NO / 読めないのどれだったか。月ごとに一覧で見て、印刷や CSV で Excel に渡せます。</p></div>
  <div class="card"><span class="tag">AI</span><h3>AI（MCP）から記録を読める</h3><p>Claude などの AI から、照合の記録・番号ごとの照合の履歴・何度も照合された番号を読めます（読むだけ。合言葉を設定したときだけ開きます）。</p></div>
</div></section>

<section><h2>使い方</h2><div class="steps">
  <div class="card"><h3>番号を登録する</h3><p>製品・ロット・箱などに付けたバーコードの番号を、CSV でまとめて取り込みます。名前を付けておくと、照合したときに画面に出ます。</p></div>
  <div class="card"><h3>バーコードを用意する</h3><p>いま使っているラベルのままで照合できます。新しく作るときは、管理画面からバーコードのラベルを印刷できます。</p></div>
  <div class="card"><h3>撮って、照合する</h3><p>スマホのブラウザで撮ると、その場で YES / NO。記録はすぐに一覧に入ります。</p></div>
</div></section>

<?php if ($results): ?>
<section><h2>どのくらい読めるか（当社の試験）</h2><div class="card">
<p><?= e($results['lead']) ?></p><ul class="res"><?php foreach ($results['items'] as $x): ?><li><?= e($x) ?></li><?php endforeach; ?></ul>
<p class="hint"><?= e($results['note']) ?></p></div></section>
<?php endif; ?>

<section><h2>できないこと</h2><div class="grid2">
  <div class="card rule"><h3>同じ番号が入るバーコードでは、1つ1つを区別できません</h3><p>JAN のように、同じ品物にはすべて同じ番号が入るバーコードは、登録の有無は分かっても、1つ1つの製品の照合の回数は分けられません。1つ1つを追うには、製品ごと（またはロットごと）に違う番号を印刷します。</p></div>
  <div class="card rule"><h3>ラベルそのものの写しは見抜けません</h3><p>照合するのは番号です。同じ番号のラベルを写したものは、最初の1回は YES になります。2回目からは「前にも照合した番号」として知らせます。</p></div>
</div></section>

<section><h2>よくあるご質問</h2>
<?php foreach ($faq as $q): ?><details><summary><?= e($q[0]) ?></summary><p><?= e($q[1]) ?></p></details>
<?php endforeach; ?>
</section>

<section><div class="card" style="text-align:center"><h2 style="margin-bottom:6px">自社のバーコードで使いたい方へ</h2>
<p>PHP が動くサーバーに置くだけで動くシステムです。ソースコードごとお渡しするので、月額はかかりません。いまお使いのバーコードで読めるかの確認、既存の番号の取り込み、設置までご相談いただけます。</p>
<p class="btns" style="justify-content:center;margin-top:12px"><a class="btn" href="<?= e($store) ?>#ref=kbarcode-demo">導入版を見る</a><a class="btn ghost" href="https://exbridge.jp/contact.php?ref=kbarcode-demo&amp;subject=<?= rawurlencode('「Kurage バーコード照合」の導入について') ?>#form">導入について相談する</a></p></div></section>
</main>
<footer><a href="https://proto.exbridge.jp/">デモ一覧</a>　｜　<a href="https://exbridge.jp/">株式会社エクスブリッジ</a>
<p style="margin:6px 0">これはデモです。</p><script src="https://kurage.exbridge.jp/partner-bar.js" defer></script></footer>
<script>document.querySelectorAll("[data-copy]").forEach(function(b){b.onclick=function(){var t=b.dataset.copy,ok=b.parentNode.querySelector(".ok");function done(){if(ok){ok.hidden=false;setTimeout(function(){ok.hidden=true},2500)}}
if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(t).then(done)}else{var a=document.createElement("textarea");a.value=t;document.body.appendChild(a);a.select();document.execCommand("copy");a.remove();done()}}});</script>
</body></html>
