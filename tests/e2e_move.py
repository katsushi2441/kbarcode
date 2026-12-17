#!/usr/bin/env python3
"""移動の画面の通しの試験（スマホの幅・写真を送る経路）。
ラベルの画面から置き場所と製品のラベルを撮り、?p=scan&mode=move で
置き場所 → 製品 の順に写真を送り、「移動しました」と置き場所の一覧に出ることを確かめる。
  /usr/bin/python3 tests/e2e_move.py http://127.0.0.1:18491/kbarcode.php
"""
import sys, os
from playwright.sync_api import sync_playwright

BASE = sys.argv[1]; OUT = "outputs/e2e_move"; os.makedirs(OUT, exist_ok=True)
UA = "Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) KurageCaptureBot/1.0 Mobile Safari"
with sync_playwright() as p:
    br = p.chromium.launch()
    pg = br.new_page(viewport={"width": 390, "height": 844}, user_agent=UA)
    pg.goto(BASE)
    pg.goto(BASE + "?p=labels"); pg.wait_for_timeout(600)
    def shot(code, name):
        el = pg.query_selector(f'.labels > div:has(svg[data-v="{code}"])')
        el.screenshot(path=f"{OUT}/{name}.png")
        return f"{OUT}/{name}.png"
    place = shot("KB0004", "label_place"); item = shot("KB-2026-000102", "label_item")
    pg.goto(BASE + "?p=scan&mode=move"); pg.wait_for_timeout(800)
    assert pg.is_visible("#s-file"), "カメラの無い端末で写真の経路に切り替わらない"
    for f, name in ((place, "1_place"), (item, "2_moved")):
        pg.set_input_files("#file", f)
        pg.wait_for_selector("#s-res:not([hidden]), #s-err:not([hidden])", timeout=30000)
        pg.screenshot(path=f"{OUT}/{name}.png", full_page=True)
        print(name, pg.inner_text("#res") if pg.is_visible("#s-res") else pg.inner_text("#errmsg"))
        if pg.is_visible("#s-res"): pg.click("#b-next"); pg.wait_for_timeout(300)
    print("移す先の表示:", pg.inner_text("#placename"))
    pg.goto(BASE + "?p=places"); pg.screenshot(path=f"{OUT}/3_places.png", full_page=True)
    print("横はみ出し:", pg.evaluate("document.documentElement.scrollWidth"))
    pg.goto(BASE + "?p=scan"); pg.set_input_files("#file", item)
    pg.wait_for_selector("#s-res:not([hidden])", timeout=30000); pg.screenshot(path=f"{OUT}/4_check.png", full_page=True)
    print("照合:", pg.inner_text("#resinfo").replace("\n", " / "))
    br.close()
