# AI（Claude など）から Kurage バーコード照合を読む

Claude Code・Claude Desktop・Codex など、MCP に対応した AI から、登録した番号と照合の記録を読めます。「今月 NO になった照合をまとめて」「KB-2026-000101 はいまどこにある？」「出荷待ちに何が置いてある？」と聞くと、AI が Kurage バーコード照合を調べて答えます。

AI ができるのは読むことだけです。番号の登録・削除、照合や移動の記録の追加・修正はできません。

## サーバー側の準備

1. 合言葉を作ります。

   ```
   php -r "echo bin2hex(random_bytes(32));"
   ```

2. `kbarcode_config.php` に入れます。空のままなら、窓口は閉じています。

   ```php
   define('KB_API_TOKEN', '（作った文字列）');
   ```

## 手元のパソコンの準備

`kbarcode_mcp.php` を手元のパソコンに置きます（サーバーの公開フォルダには置きません）。PHP の curl が必要です。

Claude Code では次のように登録します。

```
claude mcp add kbarcode \
  -e KBARCODE_URL=https://（置いた場所）/kbarcode.php \
  -e KBARCODE_TOKEN=（サーバーに入れた合言葉） \
  -- php /path/to/kbarcode_mcp.php
```

## AI が使える道具

- `kb_summary`: 登録した番号の件数、今月の照合の結果ごとの件数、今月2回以上 YES になった番号の数
- `kb_lookup`: 1つの番号の登録の有無・名前・メモと、照合の履歴
- `kb_checks`: 月の照合の記録（YES・NO・読めなかった、で絞れる）
- `kb_where`（設定 `KB_PLACES` を true にしたとき）: 製品のいまの置き場所と、移動の履歴（移す前→移した先・日時・移した人）
- `kb_places`（同じく `KB_PLACES` のとき）: 置き場所ごとの、いまある製品の数（置き場所を指定すると、その中身の一覧）
- `kb_repeated`: 2回以上 YES になった番号（回数・初回・最後）。同じラベルの写しが出回っていないかを見るときに使います

## 守られること

- 合言葉が違う呼び出しは受け付けません。同じ接続元から10分に10回間違うと、しばらく止まります。
- 読めなかった写真そのものは渡しません。
- URL は `https://` で指定します。
