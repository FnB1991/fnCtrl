import os  # 2.3.0 (C2): CHROMIUM_PATH picks the browser; empty uses Playwright's own
from pathlib import Path
import re, subprocess
from playwright.sync_api import sync_playwright
ROOT=Path(__file__).resolve().parents[1]
CSS=(ROOT/'public/assets/app.css').read_text()
def render(mode):
    return subprocess.check_output(['php',str(ROOT/'tests/totp_view_render_test.php'),mode],text=True)
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path=os.environ.get('CHROMIUM_PATH') or None,headless=True,args=['--no-sandbox'])
    errors=[];violations=[]
    def page_for(mode,width=1280):
        page=browser.new_page(viewport={'width':width,'height':900})
        page.on('console',lambda m: errors.append(m.text) if m.type=='error' else None)
        page.on('pageerror',lambda e: errors.append('PAGEERROR '+str(e)))
        page.add_init_script("document.addEventListener('securitypolicyviolation',e=>window.__totpCsp=(window.__totpCsp||[]).concat([{directive:e.violatedDirective,blocked:e.blockedURI}]));")
        html=render(mode)
        html=re.sub(r'<script\b[^>]*src=[\"\'][^>]*></script>', '', html, flags=re.I)
        policy="default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self'; connect-src 'self'; frame-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'"
        html=html.replace('<head>', '<head><meta http-equiv=\"Content-Security-Policy\" content=\"'+policy+'\">', 1)
        page.set_content(html,wait_until='load')
        page.add_style_tag(content=CSS)
        return page
    normal=page_for('login_form')
    assert normal.locator('input[autocomplete="username"]').count()==1
    assert normal.locator('input[autocomplete="current-password"]').count()==1
    login=page_for('login')
    code=login.locator('input[name="code"]')
    assert code.get_attribute('inputmode')=='numeric'
    assert code.get_attribute('autocomplete')=='one-time-code'
    assert login.locator('input[name="remember_device"]').is_checked()
    assert login.locator('input[name="_csrf"]').count()==2
    assert login.locator('input[name="action"][value="verify_2fa"]').input_value()=='verify_2fa'
    assert login.locator('form').count()==2
    disabled=page_for('disabled')
    assert disabled.locator('input[name="action"][value="totp_start"]').count()==1
    assert disabled.locator('input[name="current"]').count()==2
    setup=page_for('setup')
    qr=setup.locator('img.totp-qr')
    qr.wait_for(state='visible')
    assert qr.get_attribute('src').startswith('data:image/png;base64,')
    assert qr.evaluate('(img)=>img.complete && img.naturalWidth>100')
    assert setup.locator('.totp-manual-key').count()==1
    assert setup.locator('input[name="action"]').input_value()=='totp_confirm'
    enabled=page_for('enabled')
    assert enabled.get_by_text('Chrome · Windows').count()==1
    assert enabled.locator('input[name="action"]').count()==3
    assert enabled.locator('input[name="action"][value="totp_disable"]').count()==1
    assert enabled.locator('input[name="code"]').count()==1
    assert enabled.locator('input[name="current"]').count()==2
    for pg in [normal,login,disabled,setup,enabled]:
        found=pg.evaluate('window.__totpCsp||[]');violations.extend(found)
    if errors: raise AssertionError('Chromium console/page errors: '+repr(errors))
    if violations: raise AssertionError('CSP violations: '+repr(violations))
    print('PASS Chromium TOTP UI: login challenge, default remember-device, CSRF POST, QR PNG data URI, manual key, trusted-device list, disable form')
    print('PASS Chromium CSP/console capture: zero securitypolicyviolation events and zero console/page errors')
    for mode in ['login_form','login','disabled','setup','enabled']:
        for width in [390,768,1280]:
            pg=page_for(mode,width)
            dims=pg.evaluate('''()=>({doc:document.documentElement.scrollWidth,body:document.body.scrollWidth,viewport:innerWidth})''')
            assert dims['doc']<=width and dims['body']<=width,(mode,width,dims)
            pg.close()
    print('PASS responsive Chromium: 2FA normal login, 2FA login and account TOTP states at 390/768/1280 px without horizontal overflow')
    browser.close()
