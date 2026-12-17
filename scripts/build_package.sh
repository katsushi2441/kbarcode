#!/usr/bin/env bash
# 配布用の zip を作る（設定の見本・説明書つき。合言葉・データ・デモの設定は入れない）
set -euo pipefail
cd "$(dirname "$0")/.."
out=outputs/kurage-barcode.zip; tmp=$(mktemp -d); d="$tmp/kurage-barcode"
mkdir -p "$d/docs"
cp -r public/kbarcode.php public/kbarcode_mcp.php public/kbarcode_config.php.example public/kbarcode-mascot.png public/.htaccess public/lib README.md LICENSE "$d/"
cp docs/01_setup.md docs/02_ai_mcp.md "$d/docs/"
[ ! -e "$d/kbarcode_config.php" ] && [ ! -e "$d/kbarcode_data" ] || { echo "設定かデータが混ざった。止める" >&2; exit 1; }
rm -f "$out"; (cd "$tmp" && zip -qr - kurage-barcode) > "$out"; rm -rf "$tmp"
unzip -l "$out" | tail -3
