#!/usr/bin/env python3
import os  # 2.3.0 (C2): CHROMIUM_PATH picks the browser; empty uses Playwright's own
from pathlib import Path
from playwright.sync_api import sync_playwright
ROOT=Path(__file__).resolve().parents[1]
CSS=(ROOT/'public/assets/app.css').read_text()
JS=(ROOT/'public/assets/system-update.js').read_text()
with sync_playwright() as p:
 b=p.chromium.launch(executable_path=os.environ.get('CHROMIUM_PATH') or None,headless=True,args=['--no-sandbox'])
 page=b.new_page(viewport={'width':1280,'height':900})
 page.set_content(f'''<!doctype html><html><head><style>{CSS}</style></head><body>
 <button data-open-update-dialog>Apply</button>
 <dialog class="confirm-dialog" id="apply-update-dialog"><form class="confirm-dialog-form"><div class="dialog-head"><h2>Apply</h2><button type="button" data-close-confirm>×</button></div><input type="password" name="password"><label class="dialog-check"><input type="checkbox" name="understand">Understood</label><button type="submit" disabled>CONFIRM</button></form></dialog>
 <button data-open-update-dialog="rollback">Rollback</button>
 <dialog class="confirm-dialog" id="rollback-update-dialog"><form class="confirm-dialog-form"><input type="password" name="password"><input type="checkbox" name="understand"><button type="submit" disabled>CONFIRM</button></form></dialog>
 <section class="card global-results"><div class="global-results-head"><h2>Customers</h2><a>View all</a></div><div class="global-results-list"><a class="global-result"><span><b>Amazon</b><small>Address</small></span><em>Netherlands</em></a></div></section>
 <script>{JS}</script></body></html>''')
 page.locator('[data-open-update-dialog]').first.click()
 dlg=page.locator('#apply-update-dialog')
 assert dlg.evaluate('(e)=>e.open')
 submit=dlg.locator('button[type=submit]')
 assert submit.is_disabled()
 dlg.locator('input[name=password]').fill('secret')
 assert submit.is_disabled()
 dlg.locator('input[name=understand]').check()
 assert not submit.is_disabled()
 dlg.locator('[data-close-confirm]').click()
 assert not dlg.evaluate('(e)=>e.open')
 page.set_viewport_size({'width':390,'height':844})
 assert page.locator('.global-result').evaluate('(e)=>getComputedStyle(e).flexDirection')=='column'
 assert page.evaluate('document.documentElement.scrollWidth<=window.innerWidth')
 b.close()
print('PASS Chromium: update confirmation requires password and acknowledgement; search groups stack on mobile.')
