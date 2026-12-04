import os  # 2.3.0 (C2): CHROMIUM_PATH picks the browser; empty uses Playwright's own
from pathlib import Path
import re
import subprocess
from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parents[1]
CSS = (ROOT / 'public/assets/app.css').read_text()
SHIPMENTS_JS = (ROOT / 'public/assets/shipments.js').read_text()

html = subprocess.check_output(
    ['php', str(ROOT / 'tests/pl6_view_render_test.php'), 'shipments'], text=True
)
html = re.sub(r'<script\b[^>]*src="[^"]+"[^>]*></script>', '', html)
row_match = re.search(r'(<tr class="[^"]*">.*?</tr>)', html, re.S)
assert row_match, 'shipments fixture row missing'
row = row_match.group(1)
# Exercise the action menu repeatedly, not just the first visible row.
html = html.replace(row, row * 60, 1)
html = html.replace('<html><body>', '<html><head><meta http-equiv="Content-Security-Policy" content="default-src \'self\' data:; script-src \'self\'; style-src \'self\' \'unsafe-inline\'; img-src \'self\' data:; font-src \'self\'"></head><body><div class="sidebar"></div><div class="app-shell"><main>', 1)
html = html.replace('</body></html>', '</main></div></body></html>')

failures = []
with sync_playwright() as pw:
    browser = pw.chromium.launch(executable_path=os.environ.get('CHROMIUM_PATH') or None, headless=True, args=['--no-sandbox'])
    for width in (1280, 1366, 1920):
        page = browser.new_page(viewport={'width': width, 'height': 900})
        errors = []
        page.on('pageerror', lambda error: errors.append(str(error)))
        page.set_content(html)
        page.add_style_tag(content=CSS)
        page.evaluate(SHIPMENTS_JS)
        page.evaluate("document.dispatchEvent(new Event('DOMContentLoaded'))")
        page.wait_for_timeout(80)
        table = page.locator('.shipments-table')
        if table.evaluate('(el)=>getComputedStyle(el).tableLayout') != 'fixed':
            failures.append(f'{width}px: shipment table is not fixed-layout')
        if page.locator('.shipment-more').count() != 60:
            failures.append(f'{width}px: expected 60 action menus')
        for index in range(60):
            details = page.locator('.shipment-more').nth(index)
            summary = details.locator('summary')
            summary.scroll_into_view_if_needed()
            summary.click()
            page.wait_for_timeout(5)
            if not details.evaluate('(el)=>el.open'):
                failures.append(f'{width}px row {index+1}: menu did not open')
                continue
            panel = details.locator('.shipment-more-menu')
            rect = panel.evaluate('(el)=>{const r=el.getBoundingClientRect();return {left:r.left,right:r.right,top:r.top,bottom:r.bottom,width:r.width,height:r.height,position:getComputedStyle(el).position}}')
            if rect['position'] != 'fixed' or rect['left'] < 0 or rect['right'] > width or rect['top'] < 0 or rect['bottom'] > 900:
                failures.append(f'{width}px row {index+1}: menu outside viewport {rect}')
            if index == 0:
                panel.locator('[data-shipment-dialog="reprint"]').click()
                if not page.locator('#shipment-reprint-dialog[open]').count():
                    failures.append(f'{width}px: Reprint menu item was not clickable')
                page.locator('#shipment-reprint-dialog [data-dialog-close]').click()
            else:
                summary.click()
        # Desktop filter controls must remain on one line.
        button_box = page.locator('#shipments-filterbar button').bounding_box()
        label_boxes = [item.bounding_box() for item in page.locator('#shipments-filterbar label').all()]
        if button_box and label_boxes:
            if any(abs(box['y'] - label_boxes[0]['y']) > 3 for box in label_boxes[1:]):
                failures.append(f'{width}px: shipment filter labels wrapped unexpectedly')
            last_label_bottom=max(box['y']+box['height'] for box in label_boxes)
            if abs((button_box['y']+button_box['height'])-last_label_bottom)>4:
                failures.append(f'{width}px: Search button is not aligned with filter fields')
        if errors:
            failures.append(f'{width}px: browser errors {errors}')
        page.close()
    # The shipment list must become the existing stacked-card layout on mobile.
    page = browser.new_page(viewport={'width': 390, 'height': 844})
    page.set_content(html)
    page.add_style_tag(content=CSS)
    page.evaluate(SHIPMENTS_JS)
    page.evaluate("document.dispatchEvent(new Event('DOMContentLoaded'))")
    if page.evaluate('document.documentElement.scrollWidth>document.documentElement.clientWidth'):
        failures.append('390px: shipment list has horizontal page overflow')
    first_menu=page.locator('.shipment-more').first
    first_menu.locator('summary').click()
    mobile_rect=first_menu.locator('.shipment-more-menu').evaluate('(el)=>{const r=el.getBoundingClientRect();return [r.left,r.right,r.top,r.bottom]}')
    if mobile_rect[0]<0 or mobile_rect[1]>390 or mobile_rect[2]<0 or mobile_rect[3]>844:
        failures.append(f'390px: action menu outside viewport {mobile_rect}')
    page.close()
    # Checkbox geometry regression at desktop and mobile widths.
    for width in (390, 1280):
        page = browser.new_page(viewport={'width': width, 'height': 900})
        page.set_content('<html><body><label><input type="checkbox"> Active</label><label><input type="radio"> Option</label></body></html>')
        page.add_style_tag(content=CSS)
        sizes = page.locator('input[type=checkbox],input[type=radio]').evaluate_all('(els)=>els.map(el=>{const r=el.getBoundingClientRect();return [r.width,r.height]})')
        if any(w > 20.5 or h > 20.5 for w, h in sizes):
            failures.append(f'{width}px: checkbox/radio dimensions exceed 20px: {sizes}')
        page.close()
    browser.close()

if failures:
    print('\n'.join(failures))
    raise SystemExit(1)
print('PASS Chromium: 60/60 shipment action menus visible/clickable at 1280/1366/1920; filters stay on one line; checkbox/radio geometry <=20px at 390/1280')
