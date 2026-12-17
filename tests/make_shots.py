#!/usr/bin/env python3
"""1次元バーコードを「白い紙に印刷してスマホで撮った」ような写真にする試験画像を作る。

  /usr/bin/python3 tests/make_shots.py [出力フォルダ（既定 outputs/shots）] [乱数の種（既定 20261218）]

  バーコードの模様は python-barcode（MIT）の build() で作り、描画・加工は Pillow と numpy。
  6種類 × 3つの番号 × 9つの加工 = 162枚 ＋ バーコードの無い写真 24枚（誤って何か読まないかを見る）。
  写真は 1536x2048（縦長）。正解は <出力フォルダ>/truth.csv（file,format,text,transform）。
  バーコードの無い写真は format = NONE。
  乱数の種を変えると、同じ番号・同じ加工で別の写真ができる（調整に使っていない確かめ用）。
"""
import csv
import os
import random
import sys

import numpy as np
from PIL import Image, ImageDraw, ImageEnhance, ImageFilter, ImageFont

import barcode  # python-barcode (MIT)

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
OUT = sys.argv[1] if len(sys.argv) > 1 else os.path.join(ROOT, 'outputs', 'shots')
os.makedirs(OUT, exist_ok=True)

SEED = int(sys.argv[2]) if len(sys.argv) > 2 else 20261218
random.seed(SEED)
np.random.seed(SEED % (2 ** 32))

PW, PH = 1536, 2048  # 写真の大きさ（縦長・約3MP）

# (種類, python-barcode の名前, 入力, 作るときの引数)。正解の文字は get_fullcode() から。
CODES = [
    ('EAN_13', 'ean13', '490123456789', {}),
    ('EAN_13', 'ean13', '453012345678', {}),
    ('EAN_13', 'ean13', '498765432101', {}),
    ('EAN_8', 'ean8', '4901234', {}),
    ('EAN_8', 'ean8', '4512345', {}),
    ('EAN_8', 'ean8', '4987654', {}),
    ('UPC_A', 'upca', '03600029145', {}),
    ('UPC_A', 'upca', '88590995080', {}),
    ('UPC_A', 'upca', '72527273070', {}),
    ('CODE_128', 'code128', 'KB-2026-0001', {}),
    ('CODE_128', 'code128', 'Kurage7x', {}),
    ('CODE_128', 'code128', '20261218', {}),
    ('CODE_39', 'code39', 'KB2026A1', {'add_checksum': False}),
    ('CODE_39', 'code39', 'LOT-0042', {'add_checksum': False}),
    ('CODE_39', 'code39', 'X9 7/Z', {'add_checksum': False}),
    ('ITF', 'itf', '14901234567891', {}),
    ('ITF', 'itf', '0123456789', {}),
    ('ITF', 'itf', '987654321098', {}),
]

# 加工の名前 → バーコードの幅（写真の横幅に対する割合）ほか
TRANSFORMS = ['normal', 'tilt', 'persp', 'blur', 'dark', 'portrait', 'small', 'curve', 'jpeg_noise']

# 静かな領域（quiet zone）。単位はモジュール。ITF は細いバーが 2モジュールなので 10本分 = 20
QUIET = {'EAN_13': 11, 'EAN_8': 9, 'UPC_A': 11, 'CODE_128': 11, 'CODE_39': 11, 'ITF': 22}


def font(size):
    for p in ('/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
              '/usr/share/fonts/dejavu/DejaVuSans.ttf'):
        if os.path.exists(p):
            return ImageFont.truetype(p, size)
    return ImageFont.load_default()


def render_label(fmt, modules, text, mod_px=6):
    """白い紙のラベル（バーコード＋人が読む文字）。インクは真っ黒ではなく、少しにじむ。"""
    q = QUIET[fmt]
    n = len(modules)
    bar_h = int(n * mod_px * 0.35) if fmt != 'ITF' else int(n * mod_px * 0.22)
    pad_top = int(bar_h * 0.35)
    text_h = int(mod_px * 14)
    w = (n + 2 * q) * mod_px + 40
    h = pad_top + bar_h + text_h + 40
    paper = random.randint(236, 250)
    a = np.full((h, w), paper, np.float32)
    ink = random.randint(25, 55)
    x0 = 20 + q * mod_px
    spread = random.choice([0, 1, 1, 2])  # インクのにじみ（px）
    for i, m in enumerate(modules):
        if m == '1':
            xa = x0 + i * mod_px - spread // 2
            a[pad_top:pad_top + bar_h, max(0, xa):xa + mod_px + spread] = ink
    im = Image.fromarray(a.astype('uint8')).convert('RGB')
    d = ImageDraw.Draw(im)
    f = font(int(mod_px * 9))
    tw = d.textlength(text, font=f) if hasattr(d, 'textlength') else len(text) * mod_px * 5
    d.text(((w - tw) / 2, pad_top + bar_h + mod_px * 2), text, fill=(ink,) * 3, font=f)
    d.text((24, 6), 'SAMPLE', fill=(ink + 40,) * 3, font=font(int(mod_px * 5)))
    return im, x0, (n * mod_px)


def perspective_coeffs(src, dst):
    A, B = [], []
    for (x, y), (u, v) in zip(dst, src):
        A.append([x, y, 1, 0, 0, 0, -u * x, -u * y]); B.append(u)
        A.append([0, 0, 0, x, y, 1, -v * x, -v * y]); B.append(v)
    return tuple(np.linalg.solve(np.array(A, float), np.array(B, float)))


def persp(im, mask, d):
    """四隅をばらばらに動かす（斜めから撮った遠近）。"""
    w, h = im.size
    src = [(0, 0), (w, 0), (w, h), (0, h)]
    if d > 0.05:  # 台形（片側が遠い）
        k = d
        side = random.choice([0, 1])
        if side == 0:
            dst = [(0, h * k), (w, 0), (w, h), (0, h * (1 - k))]
        else:
            dst = [(0, 0), (w, h * k), (w, h * (1 - k)), (0, h)]
        dst = [(x + random.uniform(-0.02, 0.02) * w, y + random.uniform(-0.02, 0.02) * h) for x, y in dst]
    else:
        dst = [(x + random.uniform(-d, d) * w, y + random.uniform(-d, d) * h) for x, y in src]
    c = perspective_coeffs(src, dst)
    im = im.transform((w, h), Image.PERSPECTIVE, c, Image.BICUBIC, fillcolor=(0, 0, 0))
    mask = mask.transform((w, h), Image.PERSPECTIVE, c, Image.BICUBIC, fillcolor=0)
    return im, mask


def curve(im, mask, strength):
    """円柱（ボトル・缶）に貼ったラベル: 端ほど横に縮み、暗くなる。"""
    a = np.asarray(im).astype(np.float32)
    m = np.asarray(mask).astype(np.float32)
    h, w = a.shape[:2]
    phi = strength  # 片側の角度（ラジアン）
    R = (w / 2) / phi
    out_w = int(2 * R * np.sin(phi))
    xs = np.arange(out_w) - out_w / 2
    u = R * np.arcsin(np.clip(xs / R, -1, 1)) + w / 2
    u = np.clip(u, 0, w - 1)
    ui = u.astype(int)
    res = a[:, ui, :]
    shade = 0.75 + 0.25 * np.cos(np.arcsin(np.clip(xs / R, -1, 1)))
    res = res * shade[None, :, None]
    mm = m[:, ui]
    # 少し弓なり（上下にたわむ）
    bow = (np.cos(np.arcsin(np.clip(xs / R, -1, 1))) - 1) * h * 0.03
    res2 = np.zeros_like(res); mm2 = np.zeros_like(mm)
    for xi in range(out_w):
        s = int(round(bow[xi]))
        res2[:, xi] = np.roll(res[:, xi], s, axis=0)
        mm2[:, xi] = np.roll(mm[:, xi], s, axis=0)
    return Image.fromarray(np.clip(res2, 0, 255).astype('uint8')), Image.fromarray(mm2.astype('uint8'))


def background():
    base = random.randint(90, 190)
    a = np.full((PH, PW, 3), base, np.float32)
    # 机の色むら（ゆるいグラデーション）＋ 色味
    gy = np.linspace(-1, 1, PH)[:, None, None]
    gx = np.linspace(-1, 1, PW)[None, :, None]
    a += 25 * gy * random.uniform(-1, 1) + 20 * gx * random.uniform(-1, 1)
    a += np.array([random.uniform(-15, 15), random.uniform(-10, 10), random.uniform(-15, 5)])[None, None, :]
    a += np.random.normal(0, 5, (PH, PW, 1))
    return a


def make_shot(fmt, modules, text, tr):
    label, bx0, bw = render_label(fmt, modules, text)
    mask = Image.new('L', label.size, 255)

    frac = {'small': random.uniform(0.26, 0.30)}.get(tr, random.uniform(0.55, 0.70))
    if tr == 'portrait':
        frac = random.uniform(0.75, 0.85) * PH / PW * 0.75  # 縦長の写真の長い辺に沿わせる
    # 加工（ラベルの上で）
    if tr == 'curve':
        label, mask = curve(label, mask, random.uniform(0.75, 0.95))
        bw = int(bw * 0.85)
    if tr == 'persp':
        label, mask = persp(label, mask, random.uniform(0.10, 0.16))
    else:
        label, mask = persp(label, mask, 0.015)

    # 大きさ: バーコード部分の幅が 写真の横幅 × frac になるように
    s = (PW * frac) / bw
    label = label.resize((max(1, int(label.width * s)), max(1, int(label.height * s))), Image.BICUBIC)
    mask = mask.resize(label.size, Image.BILINEAR)

    if tr == 'tilt':
        ang = random.choice([-1, 1]) * random.uniform(6, 10)
    elif tr == 'portrait':
        ang = random.choice([90, -90]) + random.uniform(-5, 5)
    else:
        ang = random.uniform(-3, 3)
    label = label.rotate(ang, resample=Image.BICUBIC, expand=True, fillcolor=(0, 0, 0))
    mask = mask.rotate(ang, resample=Image.BICUBIC, expand=True, fillcolor=0)

    bg = background()
    canvas = Image.fromarray(np.clip(bg, 0, 255).astype('uint8'))
    cx = (PW - label.width) // 2 + random.randint(-60, 60)
    cy = (PH - label.height) // 2 + random.randint(-120, 120)
    canvas.paste(label, (cx, cy), mask)

    # 撮影のぼけ・明るさ・ノイズ・JPEG
    blur = {'blur': random.uniform(2.6, 3.2)}.get(tr, random.uniform(0.6, 1.2))
    canvas = canvas.filter(ImageFilter.GaussianBlur(blur))
    a = np.asarray(canvas).astype(np.float32)
    if tr == 'dark':
        a = a * random.uniform(0.35, 0.45)
        # 片側に影
        g = np.linspace(1.0, random.uniform(0.45, 0.6), PW)[None, :, None]
        if random.random() < 0.5:
            g = g[:, ::-1, :]
        a = a * g
        noise = random.uniform(7, 10)
    elif tr == 'jpeg_noise':
        noise = random.uniform(10, 14)
    else:
        noise = random.uniform(3, 6)
        a = a * random.uniform(0.85, 1.05)
    a += np.random.normal(0, noise, a.shape[:2])[:, :, None]
    canvas = Image.fromarray(np.clip(a, 0, 255).astype('uint8'))
    if tr == 'dark':
        canvas = ImageEnhance.Contrast(canvas).enhance(random.uniform(0.7, 0.8))
    q = random.randint(30, 40) if tr == 'jpeg_noise' else random.randint(80, 92)
    return canvas, q


NEGATIVES = ['text_label', 'random_bars', 'stripes', 'blocks', 'blank', 'text_page']


def negative_label(kind, mod_px=6):
    """バーコードの無いラベル（文字だけ・でたらめな縦縞・等間隔の縞・2次元の模様・白紙・文字の多い紙）。"""
    w, h = 1100, 520
    paper = random.randint(236, 250)
    ink = random.randint(25, 55)
    im = Image.new('RGB', (w, h), (paper,) * 3)
    d = ImageDraw.Draw(im)
    if kind == 'text_label':
        d.text((40, 40), 'SAMPLE ITEM', fill=(ink,) * 3, font=font(70))
        d.text((40, 160), 'LOT 2026-12  EXP 2027-06', fill=(ink,) * 3, font=font(48))
        d.text((40, 260), 'MADE IN JAPAN  ' + str(random.randint(100000, 999999)), fill=(ink,) * 3, font=font(48))
    elif kind == 'random_bars':
        # バーコードに似たでたらめな縦縞（偶然どれかの形式に見えてしまわないかを見る）
        x = 120
        black = True
        while x < w - 120:
            m = random.choice([1, 1, 1, 2, 2, 3, 4]) * mod_px
            if black:
                d.rectangle([x, 60, x + m - 1, 380], fill=(ink,) * 3)
            x += m
            black = not black
        d.text((300, 400), str(random.randint(10 ** 11, 10 ** 12)), fill=(ink,) * 3, font=font(54))
    elif kind == 'stripes':
        pitch = random.choice([2, 3]) * mod_px
        for x in range(100, w - 100, pitch * 2):
            d.rectangle([x, 60, x + pitch - 1, 440], fill=(ink,) * 3)
    elif kind == 'blocks':
        cell = 22
        for yy in range(60, 460, cell):
            for xx in range(300, 700, cell):
                if random.random() < 0.5:
                    d.rectangle([xx, yy, xx + cell - 1, yy + cell - 1], fill=(ink,) * 3)
    elif kind == 'text_page':
        for i in range(9):
            line = ''.join(random.choice('ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789 ') for _ in range(34))
            d.text((30, 30 + i * 52), line, fill=(ink,) * 3, font=font(40))
    return im


def make_negative(kind):
    label = negative_label(kind)
    mask = Image.new('L', label.size, 255)
    label, mask = persp(label, mask, 0.02)
    s = PW * random.uniform(0.55, 0.75) / label.width
    label = label.resize((int(label.width * s), int(label.height * s)), Image.BICUBIC)
    mask = mask.resize(label.size, Image.BILINEAR)
    ang = random.uniform(-8, 8)
    label = label.rotate(ang, resample=Image.BICUBIC, expand=True, fillcolor=(0, 0, 0))
    mask = mask.rotate(ang, resample=Image.BICUBIC, expand=True, fillcolor=0)
    canvas = Image.fromarray(np.clip(background(), 0, 255).astype('uint8'))
    if kind != 'blank':
        canvas.paste(label, ((PW - label.width) // 2, (PH - label.height) // 2), mask)
    canvas = canvas.filter(ImageFilter.GaussianBlur(random.uniform(0.6, 1.5)))
    a = np.asarray(canvas).astype(np.float32) + np.random.normal(0, random.uniform(3, 9), (PH, PW))[:, :, None]
    return Image.fromarray(np.clip(a, 0, 255).astype('uint8')), random.randint(70, 92)


def main():
    rows = []
    counter = {}
    for fmt, name, data, kw in CODES:
        b = barcode.get_barcode_class(name)(data, **kw)
        modules = b.build()[0]
        text = b.get_fullcode()
        if fmt == 'ITF' and len(data) % 2 == 0:
            text = data  # python-barcode は奇数桁のときだけ先頭に 0 を足す
        counter[fmt] = counter.get(fmt, 0) + 1
        for tr in TRANSFORMS:
            im, q = make_shot(fmt, modules, text, tr)
            fn = f'{fmt}_{counter[fmt]}_{tr}.jpg'
            im.save(os.path.join(OUT, fn), quality=q)
            rows.append([fn, fmt, text, tr])
    for kind in NEGATIVES:
        for i in range(1, 5):
            im, q = make_negative(kind)
            fn = f'NONE_{i}_{kind}.jpg'
            im.save(os.path.join(OUT, fn), quality=q)
            rows.append([fn, 'NONE', '', kind])
    with open(os.path.join(OUT, 'truth.csv'), 'w', newline='') as f:
        w = csv.writer(f)
        w.writerow(['file', 'format', 'text', 'transform'])
        w.writerows(rows)
    print(f'{len(rows)} shots -> {OUT}')


if __name__ == '__main__':
    main()
