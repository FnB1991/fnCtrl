import os  # 2.3.0 (C2): CHROMIUM_PATH picks the browser; empty uses Playwright's own
from pathlib import Path
import subprocess
from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parents[1]
CSS = (ROOT / 'public/assets/app.css').read_text()


def render_loading() -> str:
    html = subprocess.check_output(
        ['php', str(ROOT / 'tests/pl6_view_render_test.php'), 'loading'], text=True
    )
    return html.replace(
        '<html><body>',
        '<html><head><meta name="viewport" content="width=device-width, initial-scale=1"></head><body>',
        1,
    )


html = render_loading()
failures = []

with sync_playwright() as pw:
    browser = pw.chromium.launch(executable_path=os.environ.get('CHROMIUM_PATH') or None, headless=True, args=['--no-sandbox'])

    mobile = browser.new_page(viewport={'width': 390, 'height': 844}, device_scale_factor=1)
    mobile.set_content(html)
    mobile.add_style_tag(content=CSS)
    mobile.wait_for_timeout(50)

    rows = mobile.locator('#loading-table tbody tr:not(.loading-empty)')
    if rows.count() < 2:
        failures.append(f'Loading: expected 2 real rows, got {rows.count()}')

    cells = mobile.locator('#loading-table tbody tr:not(.loading-empty) td')
    cell_info = cells.evaluate_all('(els)=>els.map(el=>({label:el.dataset.label,width:el.getBoundingClientRect().width,children:el.children.length,text:(el.innerText||el.textContent||"").trim()}))')
    if any(c['width'] < 150 for c in cell_info):
        failures.append(f'Loading: cell narrower than 150px: {cell_info}')
    if any(c['children'] != 1 for c in cell_info):
        failures.append(f'Loading: each data cell must have exactly one direct child: {cell_info}')

    names = mobile.locator('.loading-carrier-name')
    if names.count() < 2:
        failures.append('Loading: missing carrier name fixtures')
    else:
        for i, expected in enumerate(('A definir', 'International Freight and Logistics Transport Services BV')):
            name = names.nth(i)
            box = name.bounding_box()
            visible_text = name.inner_text().strip()
            if not box or box['width'] <= 50:
                failures.append(f'Loading: carrier name {i} width must be >50px: {box}')
            if expected not in visible_text:
                failures.append(f'Loading: carrier name {i} text not visible; expected {expected!r}, got {visible_text!r}')
            if not name.is_visible():
                failures.append(f'Loading: carrier name {i} is not visible')

    customer = mobile.locator('.loading-customer').first
    country = customer.locator('span.muted').first
    if customer.count() != 1 or country.count() != 1:
        failures.append('Loading: customer wrapper or GB country span missing')
    else:
        customer_left = customer.bounding_box()['x']
        country_left = country.bounding_box()['x']
        td = customer.locator('xpath=..')
        td_box = td.bounding_box()
        if country_left <= customer_left or country_left >= td_box['x'] + td_box['width']:
            failures.append(f'Loading: (GB) is not in the customer content column: customer={customer_left}, country={country_left}, cell={td_box}')
        if customer_left <= td_box['x'] + 40:
            failures.append(f'Loading: customer content appears in label column: td={td_box["x"]}, content={customer_left}')

    if mobile.evaluate('document.documentElement.scrollWidth > document.documentElement.clientWidth'):
        failures.append('Loading: horizontal page overflow at 390px')
    mobile.close()

    desktop = browser.new_page(viewport={'width': 1280, 'height': 900}, device_scale_factor=1)
    desktop.set_content(html)
    desktop.add_style_tag(content=CSS)
    desktop.wait_for_timeout(50)
    for i, expected in enumerate(('A definir', 'International Freight and Logistics Transport Services BV')):
        name = desktop.locator('.loading-carrier-name').nth(i)
        button = desktop.locator('.loading-open').nth(i)
        if expected not in name.get_attribute('title'):
            failures.append(f'Desktop: title missing full carrier name {expected!r}')
        style = name.evaluate('(el)=>getComputedStyle(el)')
        if style['textOverflow'] != 'ellipsis' or style['whiteSpace'] != 'nowrap' or style['overflow'] != 'hidden':
            failures.append(f'Desktop: carrier name should truncate with ellipsis: {style}')
        if i == 1 and not name.evaluate('(el)=>el.scrollWidth > el.clientWidth'):
            failures.append('Desktop: long carrier fixture is not actually truncated')
        name_box, button_box = name.bounding_box(), button.bounding_box()
        if not name_box or not button_box or abs((name_box['y'] + name_box['height']/2) - (button_box['y'] + button_box['height']/2)) > 2:
            failures.append(f'Desktop: carrier name and Load button are not on the same line: {name_box}, {button_box}')
    if desktop.evaluate('document.documentElement.scrollWidth > document.documentElement.clientWidth'):
        failures.append('Desktop: unexpected horizontal page overflow at 1280px')
    desktop.close()
    browser.close()

if failures:
    print('\n'.join(failures))
    raise SystemExit(1)
print('PASS Chromium: 390px real Loading rows (A definir + long carrier), visible carrier widths, aligned GB/customer, one child per cell, cells >=150px, no horizontal overflow; 1280px carrier and Load button remain inline with ellipsis/title')
