#!/usr/bin/env python3
import os  # 2.3.0 (C2): CHROMIUM_PATH picks the browser; empty uses Playwright's own
from pathlib import Path
from playwright.sync_api import sync_playwright
ROOT=Path(__file__).resolve().parents[1]
# ARC-02: the Customers page is setup (app/pages) + POST action (app/actions) + view (app/views)
VIEW=''.join((ROOT/f'app/{part}/customers.php').read_text() for part in ('pages','actions','views'))
JS=(ROOT/'public/assets/customers.js').read_text()
RETURN=(ROOT/'public/assets/return-highlight.js').read_text()
assert 'action="index.php?p=customers" class="customer-verify-form"' in VIEW
assert 'id="verification-review"' in VIEW
assert 'verify_result' in VIEW and 'verify_id' in VIEW
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path=os.environ.get('CHROMIUM_PATH') or None,headless=True,args=['--no-sandbox'])
    page=browser.new_page(viewport={'width':390,'height':844})
    html=f"""<!doctype html><html><body style="margin:0"><div style="height:1200px"></div>
      <script>history.replaceState(null,'',location.pathname+'#customer-77')</script>
      <form id="verify" method="post" action="index.php?p=customers"><input name="action" value="verify_existing"></form>
      <section id="verification-review" tabindex="-1" style="margin-top:30px"><button data-review-use-suggestion>Use suggestion</button></section>
      <div id="customer-77" style="margin-top:900px">Previous customer</div>
      <script>{RETURN}</script><script>{JS}</script></body></html>"""
    page.set_content(html)
    page.wait_for_timeout(100)
    assert page.locator('#verify').get_attribute('action')=='index.php?p=customers'
    assert page.evaluate("document.activeElement.matches('[data-review-use-suggestion]')")
    assert abs(page.evaluate("document.querySelector('#verification-review').getBoundingClientRect().top"))<5
    assert page.evaluate("document.querySelector('#customer-77').getBoundingClientRect().top>500")
    browser.close()
print('PASS Chromium: starting from stale #customer-77 fragment, review scroll/focus wins and the previous row is not targeted.')
