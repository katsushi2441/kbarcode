#!/usr/bin/env python3
"""ラベル印刷の画面（JsBarcode が描いたもの）を撮り、スマホで撮ったように崩して
撮影の窓口（?p=scan_api）へ送り、YES / NO と読めた番号が正しいかを確かめる通しの試験。

  /usr/bin/python3 tests/e2e_labels.py http://127.0.0.1:18490/kbarcode.php
（KB_DEMO の設定で置いたものに向ける。見本の番号が入っている）
"""
import io, json, random, sys, time, urllib.request, uuid
from PIL import Image, ImageFilter, ImageEnhance
from playwright.sync_api import sync_playwright

BASE = sys.argv[1]
OUT = "outputs/e2e_labels"
UA = "Mozilla/5.0 (compatible; KurageCaptureBot/1.0)"


def post(cookie, jpg):
    b = uuid.uuid4().hex
    body = (f"--{b}\r\nContent-Disposition: form-data; name=\"image\"; filename=\"a.jpg\"\r\nContent-Type: image/jpeg\r\n\r\n").encode() + jpg + f"\r\n--{b}--\r\n".encode()
    r = urllib.request.Request(BASE + "?p=scan_api", data=body, headers={"Content-Type": f"multipart/form-data; boundary={b}", "Cookie": cookie, "User-Agent": UA})
    t = time.time()
    j = json.loads(urllib.request.urlopen(r, timeout=60).read())
    return j, time.time() - t


def phone(img, rnd):
    """撮った写真らしく: 白い余白・縮小・少し傾け・ぼかし・明るさ・JPEG"""
    pad = rnd.randint(40, 160)
    canvas = Image.new("RGB", (img.width + pad * 2, img.height + pad * 2), (rnd.randint(200, 245),) * 3)
    canvas.paste(img, (pad, pad))
    canvas = canvas.rotate(rnd.uniform(-6, 6), expand=True, fillcolor=(220, 220, 220))
    s = rnd.uniform(1.6, 3.0)   # スマホの写真は大きい（ラベルが画面の一部に写る）
    canvas = canvas.resize((int(canvas.width * s), int(canvas.height * s)), Image.BICUBIC)
    canvas = canvas.filter(ImageFilter.GaussianBlur(rnd.uniform(0.3, 1.6)))
    canvas = ImageEnhance.Brightness(canvas).enhance(rnd.uniform(0.7, 1.15))
    canvas = ImageEnhance.Contrast(canvas).enhance(rnd.uniform(0.75, 1.1))
    bg = Image.new("RGB", (max(1600, canvas.width + 200), max(1200, canvas.height + 200)), (rnd.randint(120, 200),) * 3)
    bg.paste(canvas, (rnd.randint(0, bg.width - canvas.width), rnd.randint(0, bg.height - canvas.height)))
    bg.thumbnail((1600, 1600))   # 画面の撮影と同じく長い辺1600まで
    b = io.BytesIO(); bg.save(b, "JPEG", quality=rnd.randint(70, 90)); return b.getvalue()


def main():
    import os
    os.makedirs(OUT, exist_ok=True)
    rnd = random.Random(20261218)
    with sync_playwright() as p:
        br = p.chromium.launch()
        pg = br.new_page(viewport={"width": 1000, "height": 1400}, user_agent=UA)
        pg.goto(BASE)  # デモの見本と cookie を作る
        pg.goto(BASE + "?p=labels")
        pg.wait_for_timeout(800)
        cookie = "; ".join(f"{c['name']}={c['value']}" for c in pg.context.cookies())
        labels = pg.query_selector_all(".labels > div")
        rows = []
        for i, el in enumerate(labels):
            code = el.query_selector("svg.bc").get_attribute("data-v") or ""
            png = el.screenshot()
            img = Image.open(io.BytesIO(png)).convert("RGB")
            for k in range(3):
                jpg = phone(img, rnd)
                open(f"{OUT}/{i:02d}_{k}.jpg", "wb").write(jpg)
                j, sec = post(cookie, jpg)
                ok = j.get("code") == code
                rows.append((code, j.get("format"), j.get("result"), j.get("code"), ok, sec))
                print(f"{code:20s} {str(j.get('format')):10s} {str(j.get('result')):6s} 読んだ={str(j.get('code')):20s} {'OK' if ok else 'NG'} {sec:.2f}秒")
        br.close()
    n = len(rows); good = sum(r[4] for r in rows)
    wrong = sum(1 for r in rows if r[3] and not r[4])
    print(f"\n{n}枚: 正しく読めた {good}・読めなかった {n - good - wrong}・違う番号に読んだ {wrong}・平均 {sum(r[5] for r in rows)/n:.2f}秒")


main()
