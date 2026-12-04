#!/usr/bin/env python3
"""Desktop/mobile regression smoke test for v1.2.5 customer and carrier tables."""
import os  # 2.3.0 (C2): CHROMIUM_PATH picks the browser; empty uses Playwright's own
from pathlib import Path
from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parents[1]
CSS = (ROOT / "public/assets/app.css").read_text()
html = f'''<!doctype html><html><head><meta charset="utf-8"><style>{CSS}</style></head><body>
<aside class="sidebar"></aside><div class="app-shell"><main>
<form class="searchbar customer-filters"><label>Search customer<input></label><label>Status<select><option>All</option></select></label><button class="btn-secondary">Search</button></form>
<table class="grid customers-table has-actions"><thead><tr>{''.join('<th>Header</th>' for _ in range(7))}</tr></thead><tbody>
{''.join(f'<tr><td>Customer {i}<form class="customer-verify-form"><button class="btn btn-secondary btn-sm">Verify</button></form></td><td>Long street and warehouse address that wraps into two lines at this width {i}</td><td>5657 Eindhoven industrial zone {i}</td><td>Netherlands</td><td>NL</td><td>Active</td><td><div class="row-actions"><a class="btn btn-secondary btn-sm">Edit</a><form class="inline"><button class="btn btn-sm btn-danger">Deactivate</button></form></div></td></tr>' for i in range(1,4))}
</tbody></table>
<form class="searchbar carrier-filters"><label>Search<input></label><button class="btn-secondary">Search</button></form>
<table class="grid carriers-table"><thead><tr>{''.join('<th>Header</th>' for _ in range(7))}</tr></thead><tbody>
{''.join(f'<tr><td>Carrier {i} Long Name</td><td>Contact {i}</td><td>+31 (0)10 428 2600</td><td>long.carrier.address@example.test</td><td>Long notes that should wrap to two lines to exercise row height and alignment {i}</td><td>Active</td><td><div class="row-actions"><a class="btn btn-secondary btn-sm">Edit</a><form class="inline"><button class="btn btn-sm btn-danger">Deactivate</button></form></div></td></tr>' for i in range(1,4))}
</tbody></table>
</main></div></body></html>'''

with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=os.environ.get('CHROMIUM_PATH') or None, headless=True, args=['--no-sandbox'])
    page = browser.new_page()
    for width in (1280, 1568):
        page.set_viewport_size({"width": width, "height": 900})
        page.set_content(html)
        for selector in (".customers-table .row-actions", ".carriers-table .row-actions"):
            metrics = page.locator(selector).evaluate_all("els => els.map(e => {const r=e.getBoundingClientRect(); const c=e.closest('td').getBoundingClientRect(); const buttons=[...e.querySelectorAll('.btn-sm')].map(b=>{const x=b.getBoundingClientRect();return {top:x.top,bottom:x.bottom,fontSize:getComputedStyle(b).fontSize}}); return {left:r.left, top:r.top, right:r.right, cellLeft:c.left, cellRight:c.right, height:r.height, buttons};})")
            assert len(metrics) == 3, (width, selector, metrics)
            assert max(m["right"] for m in metrics) <= min(m["cellRight"] for m in metrics) + 1, (width, selector, metrics)
            assert max(m["left"] for m in metrics) - min(m["left"] for m in metrics) <= 1, (width, selector, metrics)
            for m in metrics:
                assert len(m["buttons"]) == 2 and abs(m["buttons"][0]["top"] - m["buttons"][1]["top"]) <= 1, (width, selector, metrics)
            assert all(m["right"] <= m["cellRight"] + 1 for m in metrics), (width, selector, metrics)
    page.set_viewport_size({"width": 390, "height": 844})
    page.set_content(html)
    assert page.evaluate("document.documentElement.scrollWidth <= window.innerWidth"), "horizontal overflow at 390px"
    browser.close()
print("PASS Chromium: customer/carrier action buttons stay in one row with aligned left with same-row button baselines at 1280/1568px; mobile 390px has no horizontal overflow")
