#!/usr/bin/env python3
"""Browser regression for 1.1.1 admin pages at 390/768/1280 px."""
from pathlib import Path
import os, shutil, subprocess, sys, tempfile, json
try:
    from playwright.sync_api import sync_playwright
except Exception:
    print('SKIP: Playwright is not installed')
    raise SystemExit(0)
root=Path(__file__).resolve().parents[2]
render=Path(tempfile.gettempdir())/'fncontrol_111_render'
for case in ['users_view','users_view_attempts','matrix_view','user_dialog_create','user_dialog_edit','user_dialog_delete','database_view','database_view_pending','system_update_view','login_maintenance']:
    subprocess.run(['php',str(root/'tests/admin_view_action_test.php'),case],check=True,stdout=subprocess.DEVNULL)
css=(root/'public/assets/app.css').read_text()
js=(root/'public/assets/admin-users.js').read_text()
database_js=(root/'public/assets/update-database.js').read_text()
chromium=os.environ.get('CHROMIUM_PATH') or shutil.which('chromium') or shutil.which('chromium-browser') or shutil.which('google-chrome')
with sync_playwright() as p:
    launch={'headless':True,'args':['--no-sandbox']}
    if chromium: launch['executable_path']=chromium
    browser=p.chromium.launch(**launch)
    for name in ['users_view','users_view_attempts','matrix_view','database_view','database_view_pending','system_update_view','login_maintenance']:
        html=(render/f'{name}.html').read_text()
        for width in [1280,768,390]:
            page=browser.new_page(viewport={'width':width,'height':900})
            page.set_content(html,wait_until='domcontentloaded')
            page.add_style_tag(content=css)
            if name in ['users_view','matrix_view']: page.add_script_tag(content=js)
            if name=='database_view_pending': page.add_script_tag(content=database_js)
            metrics=page.evaluate('''() => ({doc:document.documentElement.scrollWidth,body:document.body.scrollWidth,viewport:innerWidth})''')
            assert metrics['doc']<=width and metrics['body']<=width,(name,width,metrics)
            if name in ['users_view','users_view_attempts'] and width<=899:
                assert page.locator('.users-table tbody tr').first.evaluate('(x)=>getComputedStyle(x).display')=='grid'
                heights=page.locator('.user-row-actions button').evaluate_all('(xs)=>xs.map(x=>getComputedStyle(x).height)')
                assert all(h=='44px' for h in heights),(width,heights)
            if name in ['users_view','users_view_attempts'] and width==1280:
                heights=page.locator('.user-row-actions button').evaluate_all('(xs)=>xs.map(x=>getComputedStyle(x).height)')
                assert all(h=='36px' for h in heights),heights
            if name=='users_view_attempts' and width<=899:
                assert page.locator('.login-attempts-table tbody tr').first.evaluate('(x)=>getComputedStyle(x).display')=='grid'
            if name=='matrix_view' and width==390:
                assert page.locator('.matrix-permission-label').first.evaluate('(x)=>getComputedStyle(x).position')=='sticky'
                assert page.locator('input[name="matrix[admin][]"]').first.is_checked() and page.locator('input[name="matrix[admin][]"]').first.is_disabled()
                wrap=page.locator('.role-matrix-wrap')
                dims=wrap.evaluate('(x)=>({client:x.clientWidth,scroll:x.scrollWidth})')
                assert dims['scroll']>dims['client'],dims
                page.locator('[data-role-dialog="create"]').click()
                assert page.locator('#roleDialog').evaluate('(d)=>d.open')
                page.keyboard.press('Escape')
                assert not page.locator('#roleDialog').evaluate('(d)=>d.open')
                page.locator('input[data-matrix-perm="shipments.print"]').nth(1).check()
                assert page.locator('input[data-matrix-perm="shipments.view"]').nth(1).is_checked()
                page.locator('input[data-matrix-perm="shipments.view"]').nth(1).uncheck()
                assert not page.locator('input[data-matrix-perm="shipments.print"]').nth(1).is_checked()
                centered=page.locator('input[name="matrix[operator][]"]').first.evaluate('''x=>{const a=x.getBoundingClientRect(),b=x.closest('td').getBoundingClientRect();return Math.abs((a.left+a.width/2)-(b.left+b.width/2))<2}''')
                assert centered,'matrix checkbox must be centered in its role column'
            if name=='database_view' and width==1280:
                button=page.locator('#open-migration-confirm')
                assert button.is_disabled()
                assert not page.locator('#migrationConfirmDialog').evaluate('(d)=>d.open')
            if name=='database_view_pending' and width==1280:
                button=page.locator('#open-migration-confirm')
                assert not button.is_disabled()
                assert not page.locator('#migrationConfirmDialog').evaluate('(d)=>d.open')
                page.locator('#understand-migrations').check();button.click()
                assert page.locator('#migrationConfirmDialog').evaluate('(d)=>d.open')
                page.keyboard.press('Escape')
                assert not page.locator('#migrationConfirmDialog').evaluate('(d)=>d.open')
            page.close()
    # User edit dialog is fetched on click; use the actual PHP-rendered fragment as fetch response.
    page=browser.new_page(viewport={'width':390,'height':900})
    page.set_content((render/'users_view.html').read_text(),wait_until='domcontentloaded')
    fragment=json.dumps((render/'user_dialog_edit.html').read_text())
    page.evaluate(f'''window.__saveRequest=null;window.fetch=async(url,opts={{}})=>{{
      if((opts.method||'GET').toUpperCase()==='POST'){{window.__saveRequest={{url:String(url),method:opts.method,body:opts.body}};return {{json:async()=>({{ok:false,error:'browser submit captured'}})}};}}
      return {{text:async()=>{fragment}}};
    }};''')
    page.add_style_tag(content=css);page.add_script_tag(content=js)
    page.locator('[data-user-dialog="edit"]').first.click();page.wait_for_timeout(50)
    assert page.locator('#userDialog').evaluate('(d)=>d.open')
    assert page.locator('[data-user-tab="permissions"]').count()==1
    # Click the actual Save button in the opened edit dialog. This exercises FormData,
    # form.getAttribute('action'), and the browser submit listener (not a direct POST).
    page.locator('.user-edit-form button[type="submit"]').click()
    page.wait_for_function('window.__saveRequest !== null')
    req=page.evaluate('''()=>({url:window.__saveRequest.url,method:window.__saveRequest.method,action:window.__saveRequest.body.get('action'),id:window.__saveRequest.body.get('id')})''')
    assert req['url']=='index.php?p=users' and req['method']=='POST' and req['action']=='edit_user' and req['id']=='2',req
    assert page.locator('.dialog-form-error').is_visible()
    # Exercise both tabs with real browser clicks and verify active/inactive visual states.
    data_tab=page.locator('[data-user-tab="data"]')
    permissions_tab=page.locator('[data-user-tab="permissions"]')
    data_tab.click()
    assert data_tab.get_attribute('aria-selected')=='true' and page.locator('#user-panel-data').is_visible()
    data_style=data_tab.evaluate('''x=>({border:getComputedStyle(x).borderBottomColor,bg:getComputedStyle(x).backgroundColor,color:getComputedStyle(x).color})''')
    permissions_tab.click()
    page.wait_for_timeout(220)
    assert permissions_tab.get_attribute('aria-selected')=='true'
    assert page.locator('#user-panel-permissions').is_visible()
    active_style=permissions_tab.evaluate('''x=>({border:getComputedStyle(x).borderBottomColor,borderWidth:getComputedStyle(x).borderBottomWidth,borderStyle:getComputedStyle(x).borderBottomStyle,bg:getComputedStyle(x).backgroundColor,color:getComputedStyle(x).color})''')
    inactive_style=data_tab.evaluate('''x=>({border:getComputedStyle(x).borderBottomColor,bg:getComputedStyle(x).backgroundColor,color:getComputedStyle(x).color})''')
    accent_color=page.evaluate('''()=>{const probe=document.createElement('span');probe.style.color='var(--accent)';document.body.append(probe);const c=getComputedStyle(probe).color;probe.remove();return c}''')
    assert active_style['border']==accent_color and active_style['borderWidth']=='2px' and active_style['borderStyle']=='solid',(active_style,accent_color)
    assert inactive_style['border']=='rgba(0, 0, 0, 0)',inactive_style
    assert active_style['border']!=inactive_style['border'],(active_style,inactive_style,data_style)
    assert active_style['bg']=='rgba(0, 0, 0, 0)' and inactive_style['bg']=='rgba(0, 0, 0, 0)',(active_style,inactive_style)
    headers=page.locator('.user-permission-table thead th').all_text_contents()
    assert len(headers)==3 and headers[0].strip() and headers[1].strip() and headers[2].strip(),headers
    td_displays=page.locator('.user-permission-table tbody tr:not(.permission-group) td').evaluate_all('(xs)=>xs.map(x=>getComputedStyle(x).display)')
    assert td_displays and all(x=='table-cell' for x in td_displays),td_displays
    sizes=page.locator('.user-permission-table input[type="checkbox"]').evaluate_all('(xs)=>xs.map(x=>({w:getComputedStyle(x).width,h:getComputedStyle(x).height,disabled:x.disabled}))')
    assert all(x['w']=='18px' and x['h']=='18px' for x in sizes),sizes
    # Each checkbox center must align with its own column header within 2 CSS pixels.
    alignment=page.locator('.user-permission-table tbody tr:not(.permission-group)').evaluate_all('''rows=>rows.map(row=>{const cells=[...row.querySelectorAll(':scope > td')];const headers=[...document.querySelectorAll('.user-permission-table thead th')];return cells.map((cell,i)=>{const input=cell.querySelector('input[type=checkbox]');const a=input.getBoundingClientRect(),b=headers[i+1].getBoundingClientRect();return {column:i+1,delta:Math.abs((a.left+a.width/2)-(b.left+b.width/2))}})})''')
    assert all(item['delta']<=2 for row in alignment for item in row),alignment
    # The Personalized pill stays on the same line, adjacent to the custom checkbox.
    badges=page.locator('.user-permission-table .personalized-badge').evaluate_all('''xs=>xs.map(b=>{const a=b.getBoundingClientRect(),c=b.parentElement.querySelector('input[type=checkbox]').getBoundingClientRect();return {badge:a.toJSON(),checkbox:c.toJSON(),gap:c.left-a.right,display:getComputedStyle(b).display,whiteSpace:getComputedStyle(b).whiteSpace}})''')
    assert badges and all(0<=b['gap']<=8 and b['whiteSpace']=='nowrap' for b in badges),badges
    assert all(page.locator('.readonly-permission input').evaluate_all('(xs)=>xs.map(x=>x.disabled)')),sizes
    assert all(not x for x in page.locator('.editable-permission input').evaluate_all('(xs)=>xs.map(x=>x.disabled)')),sizes
    dims=page.evaluate('''()=>({doc:document.documentElement.scrollWidth,body:document.body.scrollWidth,viewport:innerWidth})''')
    assert dims['doc']<=390 and dims['body']<=390,dims
    page.keyboard.press('Escape');assert not page.locator('#userDialog').evaluate('(d)=>d.open')
    # Add User opens the same shared dialog and loads the create form on demand.
    page.set_content((render/'users_view.html').read_text(),wait_until='domcontentloaded')
    create_fragment=json.dumps((render/'user_dialog_create.html').read_text())
    page.evaluate(f'window.fetch=async()=>({{text:async()=>{create_fragment}}});')
    page.add_script_tag(content=js)
    page.locator('[data-user-dialog="create"]').click();page.wait_for_timeout(50)
    assert page.locator('#userDialog').evaluate('(d)=>d.open')
    assert page.locator('.user-create-dialog-form').count()==1
    page.keyboard.press('Escape');assert not page.locator('#userDialog').evaluate('(d)=>d.open')
    # Dashboard Top-5 headings must not overlap at desktop and tablet widths in all locales.
    labels={'en':('CUSTOMER','SHIPMENTS','PALLETS'),'pt':('CLIENTE','ENVIOS','PALETES'),'nl':('KLANT','ZENDINGEN','PALLETS')}
    for lang,heads in labels.items():
        for width in [1280,768]:
            probe=browser.new_page(viewport={'width':width,'height':700})
            table=''.join(f'<th>{h}</th>' for h in heads)
            probe.set_content(f'<html lang="{lang}"><body><div class="dashboard-rankings"><section class="card"><table class="dashboard-ranking-table"><thead><tr>{table}</tr></thead><tbody><tr><td>Example Customer</td><td>123</td><td>456</td></tr></tbody></table></section><section class="card"></section></div></body></html>')
            probe.add_style_tag(content=css)
            metrics=probe.locator('.dashboard-ranking-table th').evaluate_all('''xs=>xs.map((x,i)=>{const range=document.createRange();range.selectNodeContents(x);const r=range.getBoundingClientRect();const n=xs[i+1]?.getBoundingClientRect();return {right:r.right,next:n?.left??Infinity}})''')
            assert all(m['right']<=m['next'] for m in metrics[:-1]),(lang,width,metrics)
            assert probe.evaluate('document.documentElement.scrollWidth')<=width,(lang,width)
            probe.close()
    # Delete confirmation enables only after the exact login is typed.
    page.set_content((render/'users_view.html').read_text(),wait_until='domcontentloaded')
    fragment=json.dumps((render/'user_dialog_delete.html').read_text())
    page.evaluate(f'window.fetch=async()=>({{text:async()=>{fragment}}});')
    page.add_script_tag(content=js)
    page.locator('[data-user-dialog="delete"]').first.click();page.wait_for_timeout(50)
    submit=page.locator('[data-delete-submit]');assert submit.is_disabled()
    page.locator('[data-delete-login]').fill('wrong');assert submit.is_disabled()
    page.locator('[data-delete-login]').fill('operator');assert not submit.is_disabled()
    page.close();browser.close()
print('PASS: 390/768/1280 responsive checks, mobile cards, button heights, matrix scrolling/dependencies, and dialog interactions')
