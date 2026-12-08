#!/usr/bin/env python3
# 2.6.0 UI audit regression: tables fit their card at 1024/1280 px (no horizontal scroll that hides the Actions
# column), and Escape / an outside click close the phone "More" sheet and the language menu.
import os  # CHROMIUM_PATH picks the browser; empty uses Playwright's own
from pathlib import Path
from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parents[1]
CSS = (ROOT / 'public/assets/app.css').read_text()
JS = (ROOT / 'public/assets/app.js').read_text()
ROW = '<tr><td>Long Company Name Logistics B.V.</td><td>Industrieweg 120</td><td>1012 AB - Amsterdam</td><td>Netherlands</td><td>NL</td><td></td><td><span class="pill">Active</span></td><td class="row-actions"><a class="btn btn-secondary btn-sm" href="#">Edit</a></td></tr>'
TABLE = '<div class="tablewrap"><table class="grid customers-table has-actions"><thead><tr>' + ''.join(f'<th>{h}</th>' for h in ['Company', 'Street', 'Postcode/City', 'Country', 'ISO', 'Verified', 'Status', 'Actions']) + '</tr></thead><tbody>' + ROW * 3 + '</tbody></table></div>'
PAGE = f'''<!doctype html><html><head><style>{CSS}</style></head><body><div class="app-shell"><aside class="sidebar"></aside><main class="content">
<section class="card">{TABLE}</section>
<details class="mobile-more"><summary>More</summary><div class="mobile-more-sheet"><a href="#x">Item</a></div></details>
<details class="profile-menu"><summary>EN</summary><div><a href="#pt" hreflang="pt">PT</a></div></details>
<button id="outside">Outside</button></main></div><script>{JS}</script></body></html>'''

with sync_playwright() as p:
    b = p.chromium.launch(executable_path=os.environ.get('CHROMIUM_PATH') or None, headless=True, args=['--no-sandbox'])
    for width in (1024, 1280):
        page = b.new_page(viewport={'width': width, 'height': 900})
        errors = []
        page.on('pageerror', lambda e: errors.append(str(e)))
        page.set_content(PAGE)
        sw, cw = page.eval_on_selector('.tablewrap', 'e=>[e.scrollWidth,e.clientWidth]')
        assert sw <= cw + 1, f'table scrolls inside its card at {width}px: {sw} > {cw}'
        for sel in ('details.mobile-more', 'details.profile-menu'):
            page.evaluate(f"document.querySelector('{sel}').open=true")
            page.locator(f'{sel} > summary').focus()
            page.keyboard.press('Escape')
            assert not page.eval_on_selector(sel, 'e=>e.open'), f'Escape did not close {sel}'
            page.evaluate(f"document.querySelector('{sel}').open=true")
            page.locator('#outside').click()
            assert not page.eval_on_selector(sel, 'e=>e.open'), f'outside click did not close {sel}'
        assert not errors, errors
        page.close()
    b.close()
print('PASS Chromium: tables fit their card at 1024/1280 px; Escape and outside click close the More sheet and language menu.')
