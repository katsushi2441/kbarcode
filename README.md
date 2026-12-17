# Kurage バーコード照合（kbarcode）

スマホのブラウザでバーコードを撮ると、サーバーが写真から読み取り、登録した番号と照合して YES / NO を出すシステム。
入荷・出荷の検品や棚卸しの照合に使う。

- デモ: https://proto.exbridge.jp/kbarcode/
- 導入版（説明書つき・導入の相談）: https://kappstore.exbridge.jp/app.php?id=f2b31a618a2b66d9
- 置き方: [docs/01_setup.md](docs/01_setup.md)
- AI（Claude など）から読む: [docs/02_ai_mcp.md](docs/02_ai_mcp.md)
- MIT License / 株式会社エクスブリッジ

## できること

- 撮影して照合: 画面の「バーコードを撮って照合する」で撮ると、サーバーの PHP が写真からバーコードを読み、登録した番号なら YES、なければ NO
- 読める形式: JAN（EAN-13・EAN-8）、UPC-A、CODE128、CODE39、ITF（ITF-14 を含む）と QRコード
- 置き場所の記録（設定 `KB_PLACES` を true にしたときだけ）: 画面を「移動する」にして、置き場所（棚など）のバーコード → 製品のバーコードを続けて撮ると、移す前 → 移した先・日時・移した人が残る。製品を照合するといまの置き場所が出る
- 前にも照合した番号は「◯回目・初回は◯月◯日」と出す（同じラベルの写しが出回っていないかを見るため）
- 読めないときは番号を手で入れて照合できる。読めなかった写真は14日残る（撮り方の見直し用）
- 番号の登録は1件ずつか CSV でまとめて（UTF-8・Shift_JIS）。手元の試験で50万件の取り込みが2.2秒
- バーコードのラベルの印刷（番号に合わせて JAN・ITF-14・CODE39・CODE128 を選ぶ）
- 月ごとの照合の記録の一覧・印刷・CSV
- AI（MCP）の窓口。Claude などから、照合の記録・番号の履歴・何度も照合された番号を読める（読むだけ。合言葉を設定したときだけ開く）

## できないこと

- JAN のように同じ品物に同じ番号が入るバーコードでは、1つ1つを区別できない（1つ1つの照合の回数を追うには、製品ごと・ロットごとに違う番号が要る）
- ラベルそのものの偽造は見抜けない。照合するのは番号で、写しのラベルも最初の1回は YES になる（2回目から回数が出る）
- スマホの中では読まない（写真をサーバーへ送って読む）。電波の無い場所では使えない

## 置き方

必要: PHP 8.1 以上・GD・PDO SQLite。データベースサーバーは不要。HTTPS で開けること。
詳しくは [docs/01_setup.md](docs/01_setup.md)。

## 使っている部品

- 1次元のバーコードの読み取り: ZXing（Apache License 2.0）の oned を PHP に移したもの（`public/lib/oned/`）
- QRコードの読み取り: khanamiryan/php-qrcode-detector-decoder（MIT・ZXing の移植）（`public/lib/zxing/`）
- ラベルの描画: JsBarcode 3.12.3（MIT）、qrcode.js（MIT）
- 一覧は [public/lib/NOTICE.txt](public/lib/NOTICE.txt)
