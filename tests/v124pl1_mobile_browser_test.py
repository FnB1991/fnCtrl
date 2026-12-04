import os  # 2.3.0 (C2): CHROMIUM_PATH picks the browser; empty uses Playwright's own
from pathlib import Path
import subprocess
from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parents[1]
CSS = (ROOT / 'public/assets/app.css').read_text()


def render(view: str) -> str:
    html = subprocess.check_output(
        ['php', str(ROOT / 'tests/pl6_view_render_test.php'), view], text=True
    )
    html = html.replace('<html><body>', '<html><head><meta name="viewport" content="width=device-width, initial-scale=1"></head><body>', 1)
    return html


loading_html = render('loading')
shipments_html = render('shipments')
failures = []

with sync_playwright() as pw:
    browser = pw.chromium.launch(executable_path=os.environ.get('CHROMIUM_PATH') or None, headless=True, args=['--no-sandbox'])
    for label, html, table_selector in (
        ('Loading', loading_html, '#loading-table'),
        ('Shipments', shipments_html, '.shipments-table'),
    ):
        page = browser.new_page(viewport={'width': 390, 'height': 844}, device_scale_factor=1)
        page.set_content(html)
        page.add_style_tag(content=CSS)
        page.wait_for_timeout(30)
        rows = page.locator(f'{table_selector} tbody tr:not(.loading-empty)')
        if rows.count() < 1:
            failures.append(f'{label}: no real data row rendered at 390px')
        cells = page.locator(f'{table_selector} tbody tr:not(.loading-empty) td')
        if cells.count() == 0:
            failures.append(f'{label}: no data cells rendered at 390px')
        widths = cells.evaluate_all('(els)=>els.map(el=>({label:el.getAttribute("data-label"),width:el.getBoundingClientRect().width,text:(el.innerText||el.textContent||"").trim()}))')
        narrow = [cell for cell in widths if cell['width'] < 150]
        if narrow:
            failures.append(f'{label}: mobile data cells narrower than 150px: {narrow}')
        if label == 'Loading':
            crn = page.locator('#loading-table tbody tr:not(.loading-empty) td[data-label="CRN"]').first
            crn_text = crn.inner_text()
            if len([part for part in crn_text.split(',') if part.strip()]) < 2:
                failures.append(f'Loading: fixture does not contain 2+ references: {crn_text!r}')
            if page.locator('#loading-table').evaluate('(el)=>getComputedStyle(el).tableLayout') == 'fixed':
                failures.append('Loading: table-layout:fixed still applies on mobile')
        else:
            ref_list = page.locator('.shipment-ref-list').first
            if ref_list.count() != 1 or ref_list.locator('> span').count() < 2:
                failures.append('Shipments: reference wrapper does not contain 2+ individual references')
            for selector in ('.shipment-ref-list', '.shipment-qty-inline', '.shipment-date-stack'):
                cell = page.locator(f'td{selector}').first
                if cell.count() != 0:
                    failures.append(f'Shipments: {selector} should be a child wrapper, not a td class')
            for selector in ('.shipment-reference', '.shipment-quantity', '.shipment-date'):
                cell = page.locator(f'td{selector}').first
                if cell.count() and cell.locator(':scope > div').count() != 1:
                    failures.append(f'Shipments: {selector} does not have exactly one direct content div')
        if page.evaluate('document.documentElement.scrollWidth > document.documentElement.clientWidth'):
            failures.append(f'{label}: horizontal page overflow at 390px')
        page.close()
    browser.close()

if failures:
    print('\n'.join(failures))
    raise SystemExit(1)
print('PASS Chromium mobile: real Loading and Shipments rows at 390px; 2+ references; every data cell >=150px; content wrappers verified; no horizontal page overflow')
