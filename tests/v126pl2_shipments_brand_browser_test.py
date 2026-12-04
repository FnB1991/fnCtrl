#!/usr/bin/env python3
import os  # 2.3.0 (C2): CHROMIUM_PATH picks the browser; empty uses Playwright's own
from pathlib import Path
from playwright.sync_api import sync_playwright
ROOT=Path(__file__).resolve().parents[1]
CSS=(ROOT/'public/assets/app.css').read_text()
JS=(ROOT/'public/assets/shipments.js').read_text()
with sync_playwright() as p:
 b=p.chromium.launch(executable_path=os.environ.get('CHROMIUM_PATH') or None,headless=True,args=['--no-sandbox'])
 page=b.new_page(viewport={'width':1280,'height':900})
 page.set_content(f'''<!doctype html><html><head><style>{CSS}</style></head><body><div id="shipments-page">
 <details class="shipment-more"><summary class="icon-btn">⋯</summary><div class="shipment-more-menu">one</div></details>
 <details class="shipment-more"><summary class="icon-btn">⋯</summary><div class="shipment-more-menu">two</div></details>
 <details class="shipment-more"><summary class="icon-btn">⋯</summary><div class="shipment-more-menu">three</div></details>
 <button id="outside">Outside</button></div><button class="primary" id="contrast">Primary</button><a id="link" href="#">Link</a>
 <script>{JS}</script></body></html>''')
 menus=page.locator('.shipment-more')
 for i in range(3):
  menus.nth(i).locator('summary').click()
  page.wait_for_timeout(80)
  assert page.locator('.shipment-more[open]').count()==1
 page.keyboard.press('Escape')
 page.wait_for_timeout(80)
 assert page.locator('.shipment-more[open]').count()==0
 assert menus.nth(2).locator('summary').evaluate('(e)=>document.activeElement===e')
 menus.nth(0).locator('summary').click()
 page.locator('#outside').click()
 page.wait_for_timeout(80)
 assert page.locator('.shipment-more[open]').count()==0
 page.locator('#contrast').evaluate("""e=>{const c=getComputedStyle(e).backgroundColor;const rgb=c.match(/\\d+/g).map(Number);const L=v=>{v/=255;return v<=.04045?v/12.92:((v+.055)/1.055)**2.4};const lum=.2126*L(rgb[0])+.7152*L(rgb[1])+.0722*L(rgb[2]);const ratio=1.05/(lum+.05);if(ratio<4.5)throw new Error('primary contrast '+ratio)}""")
 page.locator('#link').evaluate("""e=>{const c=getComputedStyle(e).color;const rgb=c.match(/\\d+/g).map(Number);const L=v=>{v/=255;return v<=.04045?v/12.92:((v+.055)/1.055)**2.4};const lum=.2126*L(rgb[0])+.7152*L(rgb[1])+.0722*L(rgb[2]);const ratio=1.05/(lum+.05);if(ratio<4.5)throw new Error('link contrast '+ratio)}""")
 b.close()
print('PASS Chromium: only one shipment menu opens; outside click and Escape close it; primary/link contrast >= 4.5.')
