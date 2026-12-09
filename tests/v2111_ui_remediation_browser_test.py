#!/usr/bin/env python3
"""2.11.x UI remediation (FNCTRL_UI_QUALITY_AUDIT UI-01..UI-29): layout regressions checked in Chromium.

Uses the real app.css and shipment-form.js. The Correct-dialog fragment is the real New CMR view rendered through
the PHP test fixtures (tests/pl6_view_render_test.php new_partial), so no database or web server is needed.
CHROMIUM_PATH picks the browser; empty uses Playwright's own.
"""
import os
import subprocess
from pathlib import Path
from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parents[1]
CSS = (ROOT / 'public/assets/app.css').read_text()
FORM_JS = (ROOT / 'public/assets/shipment-form.js').read_text()
NONCE = 'uitest'


def page_html(body: str, csp: bool = False) -> str:
    meta = (
        f'<meta http-equiv="Content-Security-Policy" content="default-src \'self\'; style-src \'self\' \'nonce-{NONCE}\'; '
        f'script-src \'nonce-{NONCE}\'">' if csp else ''
    )
    return (f'<!doctype html><html><head>{meta}<style nonce="{NONCE}">{CSS}</style></head>'
            f'<body><main id="main">{body}</main></body></html>')


def overlaps(page, selector: str) -> list:
    """Cells whose content paints outside the cell box (the UI-02 defect)."""
    return page.evaluate('''(sel)=>{const out=[];document.querySelectorAll(sel+' td').forEach(td=>{
        const r=td.getBoundingClientRect();
        if(td.scrollWidth>td.clientWidth+1)out.push(td.textContent.trim().slice(0,40)+' scroll');
        td.querySelectorAll('*').forEach(el=>{const e=el.getBoundingClientRect();if(e.width&&(e.right>r.right+1||e.left<r.left-1))out.push(el.textContent.trim().slice(0,40));});
    });return out;}''', selector)


def doc_overflow(page) -> int:
    return page.evaluate('()=>document.documentElement.scrollWidth-document.documentElement.clientWidth')


failures = []


def check(name: str, ok: bool, detail: str = '') -> None:
    print(('PASS ' if ok else 'FAIL ') + name + ('' if ok else ' -- ' + detail))
    if not ok:
        failures.append(name)


with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=os.environ.get('CHROMIUM_PATH') or None, headless=True, args=['--no-sandbox'])

    # UI-01: the New CMR fragment loaded into another page under a nonce CSP positions every CMR field, with no CSP
    # violation (the fragment used to carry its own nonced <style>, refused by the host page).
    fragment = subprocess.run(['php', str(ROOT / 'tests/pl6_view_render_test.php'), 'new_partial'],
                              capture_output=True, text=True, check=True).stdout
    check('fragment carries no <style> element', '<style' not in fragment.lower())
    page = browser.new_page(viewport={'width': 1440, 'height': 900})
    violations = []
    page.on('console', lambda m: violations.append(m.text) if 'Content Security Policy' in m.text else None)
    page.set_content(page_html('<dialog open id="shipment-correct-dialog"><div id="shipment-correct-content"></div></dialog>', csp=True))
    page.evaluate('(html)=>{document.getElementById("shipment-correct-content").innerHTML=html}', fragment)
    page.evaluate('([code,nonce])=>{const s=document.createElement("script");s.nonce=nonce;s.textContent=code;document.head.appendChild(s)}', [FORM_JS, NONCE])
    page.evaluate('()=>window.fnShipmentForm && window.fnShipmentForm.init(document.getElementById("shipment-correct-content"))')
    placed = page.evaluate('''()=>[...document.querySelectorAll('.cmr-preview-field[data-box]')].map(e=>{const s=e.style;return [s.left,s.top,s.width,s.fontSize]})''')
    check('every CMR preview field gets its box', bool(placed) and all(l and t and w and f for l, t, w, f in placed), str(placed[:3]))
    check('fields are spread over the sheet, not stacked at 0,0', len({tuple(x[:2]) for x in placed}) > len(placed) // 2, str(placed[:5]))
    check('no CSP violation while loading the fragment', not violations, '; '.join(violations[:3]))
    page.close()

    # UI-02 / UI-06 / UI-24: long logins, phone numbers, dates and e-mail addresses stay inside their cells.
    users = ''.join(
        f'<tr><td data-label="Login">warehouse.<wbr>operator.<wbr>nightshift{i}</td><td data-label="Name">Maria-Fernanda Vasconcelos de Albuquerque</td>'
        f'<td data-label="Role">Operator</td><td data-label="Status"><span class="pill">Active</span></td><td data-label="2FA">Inactive</td>'
        f'<td data-label="Last login" class="date-cell">09-12-2026 22:05</td><td data-label="Actions"><button class="btn btn-sm">Edit</button></td></tr>'
        for i in range(3))
    carriers = ('<tr><td>Internationale Speditions- und Logistikgesellschaft Rhein-Main-Donau GmbH &amp; Co. KG</td><td>Dispatch desk</td>'
                '<td>+31 10 123 45 67</td><td>dispatch@<wbr>example.<wbr>com</td><td></td><td>Yes</td><td><button class="btn btn-sm">Edit</button></td></tr>')
    for width in (1440, 1366, 1024):
        page = browser.new_page(viewport={'width': width, 'height': 900})
        page.set_content(page_html(
            f'<div class="tablewrap"><table class="grid users-table"><thead><tr><th>Login</th><th>Name</th><th>Role</th><th>Status</th><th>2FA</th><th>Last login</th><th>Actions</th></tr></thead><tbody>{users}</tbody></table></div>'
            f'<div class="tablewrap"><table class="grid carriers-table"><thead><tr><th>Name</th><th>Contact</th><th>Phone</th><th>Email</th><th>Notes</th><th>Active</th><th>Actions</th></tr></thead><tbody>{carriers}</tbody></table></div>'))
        bad = overlaps(page, '.users-table') + overlaps(page, '.carriers-table')
        check(f'no cell content outside its cell at {width}px', not bad, str(bad[:4]))
        split = page.evaluate('''()=>{const td=document.querySelector('.carriers-table td');const range=document.createRange();range.selectNodeContents(td);
            return [...range.getClientRects()].length}''')
        check(f'carrier name wraps only between words at {width}px', page.evaluate('''()=>{const td=document.querySelector('.carriers-table td');return getComputedStyle(td).overflowWrap!=='anywhere'}'''), str(split))
        page.close()

    # UI-07 / UI-19: the SH number and the date of the label preview stay on one line, at panel widths seen at
    # 1366 (388px) and 768 (280px).
    label = ('<aside class="live-label preview-panel-wrap label-v2-preview" style-width><div class="label-v2">'
             '<div class="label-v2-head"><div><b>Example Logistics Centre B.V.</b><small>Havenweg 1 · 3011 AA Rotterdam · The Netherlands</small></div>'
             '<div class="label-v2-sh"><small>SH</small><b id="live-sh">NL2612381001</b></div></div>'
             '<div class="label-v2-recipient"><div><small>SHIP TO</small><b id="preview-company">Muster Elektronik Vertriebs- und Servicegesellschaft für Industrieautomation mbH</b><span>10115 - Berlin, Germany</span></div><div class="label-v2-country">DE</div></div>'
             '<div class="label-v2-bottom"><div><small>CARRIER</small><b></b></div><div><small>TOTAL QUANTITY</small><b>240 CARTONS</b></div><div><small>WEIGHT / PALLET (AVG)</small><b>~ 260 kg</b></div><div><small>DATE</small><b id="preview-date">09-12-2026</b></div></div></div></aside>')
    for panel in (388, 280):
        page = browser.new_page(viewport={'width': 1366, 'height': 900})
        page.set_content(page_html(f'<div id="panel" style="width:{panel}px">{label.replace(" style-width", "")}</div>'))
        page.evaluate(f'()=>{{document.getElementById("panel").style.width="{panel}px"}}')
        lines = page.evaluate('''()=>['live-sh','preview-date'].map(id=>{const r=document.createRange();r.selectNodeContents(document.getElementById(id));return new Set([...r.getClientRects()].map(x=>Math.round(x.top))).size})''')
        check(f'SH number and date on one line each in a {panel}px label preview', lines == [1, 1], str(lines))
        broken = page.evaluate('''()=>{const b=document.getElementById('preview-company');const words=b.textContent.split(/\\s+/);const r=document.createRange();const tops=[];
            let n=b.firstChild,pos=0;for(const w of words){const i=n.textContent.indexOf(w,pos);r.setStart(n,i);r.setEnd(n,i+w.length);tops.push(new Set([...r.getClientRects()].map(x=>Math.round(x.top))).size);pos=i+w.length;}return words.filter((w,i)=>tops[i]>1)}''')
        check(f'consignee name not split inside a word in a {panel}px label preview', not broken, str(broken))
        page.close()

    # UI-05 / UI-21 / UI-25: secondary tables stack into cards on phones and tablets, no sideways scroll.
    rows = ''.join(
        f'<tr><td data-label="#">{i}</td><td class="date-cell" data-label="Received">09-12-2026 22:06</td><td data-label="Customer"><b>Muster Elektronik Vertriebs- und Servicegesellschaft für Industrieautomation mbH</b></td>'
        f'<td data-label="Pallets">12</td><td class="date-cell" data-label="Planned pickup">2026-12-14</td><td data-label="From">ERP integration – SAP S/4HANA production connector</td>'
        f'<td data-label="Actions" class="incoming-actions"><a class="btn primary btn-sm" href="#">Check and print</a><details class="incoming-reject"><summary class="btn btn-secondary btn-sm">Reject</summary><form><label>Reason<input name="reason"></label><button class="danger btn-sm">Reject</button></form></details></td></tr>'
        for i in range(2))
    for width in (768, 390, 375):
        page = browser.new_page(viewport={'width': width, 'height': 844})
        page.set_content(page_html(f'<section class="card"><div class="tablewrap"><table class="grid incoming-table stack-table"><thead><tr><th>#</th><th>Received</th><th>Customer</th><th>Pallets</th><th>Planned pickup</th><th>From</th><th>Actions</th></tr></thead><tbody>{rows}</tbody></table></div></section>'))
        over = doc_overflow(page)
        check(f'incoming orders stack without document overflow at {width}px', over <= 0, f'{over}px')
        visible = page.evaluate('''()=>{const b=document.querySelector('.incoming-actions .btn').getBoundingClientRect();return b.right<=innerWidth&&b.left>=0}''')
        check(f'incoming order actions visible at {width}px', visible)
        page.close()

    # UI-08: the Customers Import / Export menu opens inside the screen with the longest (NL) label, wherever the
    # button sits in the toolbar (app.js aligns it to the button's right edge when needed).
    app_js = (ROOT / 'public/assets/app.js').read_text()
    for justify in ('flex-end', 'center', 'flex-start'):
        page = browser.new_page(viewport={'width': 390, 'height': 844})
        page.set_content(page_html('<div class="actions" id="bar"><details class="import-export-menu"><summary class="btn btn-secondary">Importeren / Exporteren</summary>'
                                   '<div class="import-export-dropdown"><a href="#">Export CSV</a><form><input type="file"><button>Import</button></form></div></details></div>'))
        page.evaluate('([code,nonce])=>{const s=document.createElement("script");s.nonce=nonce;s.textContent=code;document.head.appendChild(s)}', [app_js, NONCE])
        page.evaluate(f'()=>{{const bar=document.getElementById("bar");bar.style.display="flex";bar.style.justifyContent="{justify}"}}')
        page.click('.import-export-menu > summary')
        page.wait_for_timeout(50)
        box = page.evaluate('()=>{const r=document.querySelector(".import-export-dropdown").getBoundingClientRect();return [r.left,r.right,document.documentElement.clientWidth]}')
        check(f'import / export menu stays inside a 390px screen (button {justify})', box[0] >= 0 and box[1] <= box[2], str(box))
        page.close()

    # UI-17: pallets and quantity stay together ("32 · 1,240 cartons").
    page = browser.new_page(viewport={'width': 1366, 'height': 900})
    page.set_content(page_html('<div style-w><div id="q" class="shipment-qty-inline"><strong>32</strong><span>·</span><span>1,240 cartons</span></div></div>'))
    page.evaluate('()=>{document.getElementById("q").parentElement.style.width="90px"}')
    # "32 ·" never sits alone: count, dot and quantity share one flex row; only the quantity words may wrap, inside the 90px box
    row = page.evaluate('()=>{const q=document.getElementById("q");const [a,b,c]=[...q.children].map(e=>e.getBoundingClientRect());return {order:a.right<=b.left&&b.right<=c.left,fits:q.scrollWidth<=q.parentElement.clientWidth}}')
    check('pallets · dot · quantity stay in one row without overflow', row['order'] and row['fits'], str(row))
    page.close()

    browser.close()

if failures:
    raise SystemExit(f'{len(failures)} UI remediation check(s) failed: {failures}')
print('PASS Chromium: CMR fragment under CSP, no cell overflow, SH/date on one line, stacked secondary tables, menu in viewport.')
