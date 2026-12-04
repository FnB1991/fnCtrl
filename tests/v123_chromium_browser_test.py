import os  # 2.3.0 (C2): CHROMIUM_PATH picks the browser; empty uses Playwright's own
from pathlib import Path
import subprocess
from playwright.sync_api import sync_playwright

ROOT=Path(__file__).resolve().parents[1]
ASSETS=ROOT/'public/assets'
CSS=(ASSETS/'app.css').read_text()
APP=(ASSETS/'app.js').read_text()
DASH=(ASSETS/'dashboard.js').read_text()
FORM=(ASSETS/'shipment-form.js').read_text()

def render(view):
    return subprocess.check_output(['php',str(ROOT/'tests/pl6_view_render_test.php'),view],text=True)

def fixture_html(view):
    html=render(view)
    html=html.replace('<html><body>',"<html><head><meta http-equiv=\"Content-Security-Policy\" content=\"default-src 'self' data:; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'\"></head><body>",1)
    html=html.replace('<script src="assets/dashboard.js?v=fixture" defer></script>','')
    html=html.replace('<script src="assets/shipment-form.js?v=fixture" defer></script>','')
    return html

failures=[]
with sync_playwright() as pw:
    browser=pw.chromium.launch(executable_path=os.environ.get('CHROMIUM_PATH') or None,headless=True,args=['--no-sandbox'])
    context=browser.new_context()
    for view in ['dashboard','loading','new']:
        page=context.new_page()
        page.add_init_script("window.__csp=[];document.addEventListener('securitypolicyviolation',e=>window.__csp.push(e.violatedDirective));")
        errors=[]
        page.on('console',lambda msg: errors.append(msg.text) if msg.type=='error' else None)
        page.on('pageerror',lambda err: errors.append(str(err)))
        page.set_content(fixture_html(view))
        page.add_style_tag(content=CSS)
        if view=='loading':
            page.evaluate(APP)
            page.evaluate("document.dispatchEvent(new Event('DOMContentLoaded'))")
            page.locator('.loading-open').first.click()
            field=page.locator('#loading-form [name="loaded_at_local"]')
            assert field.get_attribute('type')=='datetime-local'
            assert field.input_value()
            page.locator('#loading-form [name="carrier_choice"]').select_option('DHL')
            page.locator('#loading-review-button').click()
            assert page.locator('[data-review-loaded-at]').inner_text()==field.input_value().replace('T',' ')
        elif view=='dashboard':
            page.evaluate(DASH)
            assert page.locator('.dashboard-kpis a.stat[href*="period=loaded_today"]').count()==1
            assert page.locator('.dashboard-overdue-badge[data-scroll-target="dashboard-overdue-list"]').count()==1
            page.locator('.dashboard-overdue-badge').click()
        elif view=='new':
            page.evaluate(FORM)
            page.evaluate("document.dispatchEvent(new Event('DOMContentLoaded'))")
            city=page.locator('[data-cmr-bind="e_city"]')
            assert city.count()==1
            style=city.get_attribute('style')
            import re
            width_match=re.search(r'width:\s*([0-9.]+)%',style)
            assert width_match and abs(float(width_match.group(1))-13.8/210*100)<0.01, style
            assert city.get_attribute('data-base-font')=='4.64' and city.get_attribute('data-align')=='left'
        for width in [390,768,1280]:
            page.set_viewport_size({'width':width,'height':900})
            page.wait_for_timeout(100)
            overflow=page.evaluate('document.documentElement.scrollWidth>document.documentElement.clientWidth')
            if overflow: failures.append(f'{view}: horizontal overflow at {width}px')
        page.wait_for_timeout(100)
        if page.evaluate('window.__csp||[]'): failures.append(f'{view}: CSP violations {page.evaluate("window.__csp")}')
        if errors: failures.append(f'{view}: browser errors {errors}')
        page.close()
    browser.close()

if failures:
    print('\n'.join(failures));raise SystemExit(1)
print('PASS Chromium interaction smoke + CSP event monitor + 390/768/1280 px for dashboard, loading and CMR preview')
