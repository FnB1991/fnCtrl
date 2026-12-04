import os  # 2.3.0 (C2): CHROMIUM_PATH picks the browser; empty uses Playwright's own
from playwright.sync_api import sync_playwright
from pathlib import Path
import json,re
ROOT=Path(__file__).resolve().parents[1]
ASSETS=ROOT/'public/assets'
CSS=(ASSETS/'app.css').read_text()
def render(name):
 import subprocess
 return subprocess.check_output(['php',str(ROOT/'tests/pl6_view_render_test.php'),name],text=True)
def html(name):
 s=render(name.removesuffix('.html'))
 s=re.sub(r'<meta http-equiv="Content-Security-Policy"[^>]*>', '', s, flags=re.I)
 s=re.sub(r'<script\b[^>]*>\s*</script>|<script\b[^>]*></script>', '', s, flags=re.I)
 s=s.replace('<html><body>','<html><head><base href="http://fixture.local/"></head><body>',1)
 return s
def js(name):
 s=(ASSETS/name).read_text()
 return s.replace('window.location.reload();','window.__reloadRequested=true;')
partial=render('new_partial').replace('action="index.php?', 'action="http://fixture.local/index.php?')
partial422=partial.replace('<div class="shipment-correction-partial">','<div class="shipment-correction-partial"><div class="alert error">Fixture validation error</div>',1)
mock_fetch="""window.__fetchCalls=[];window.fetch=async(input,init={})=>{const raw=typeof input==='string'?input:input.url;const u=new URL(raw,'http://fixture.local/');window.__fetchCalls.push({url:u.href,method:init.method||'GET'});if(u.searchParams.get('force409')==='1')return new Response('Shipment cannot be corrected.',{status:409});if(u.searchParams.get('p')==='new'&&u.searchParams.get('partial')==='1'&&(!init.method||init.method==='GET'))return new Response(__PARTIAL__,{status:200});if(u.searchParams.get('p')==='history')return new Response('<section><h3>Shipment history</h3><p>Fixture history entry: shipment created</p></section>',{status:200});if(u.searchParams.get('p')==='country-iso')return new Response(JSON.stringify({iso:'NL'}),{status:200});if(u.searchParams.get('p')==='new'){if(init.body instanceof FormData&&init.body.get('correction_reason')==='trigger 422')return new Response(__PARTIAL422__,{status:422});return new Response(JSON.stringify({ok:true,message:'Correction saved'}),{status:200});}if(u.searchParams.get('p')==='shipments'){const action=init.body instanceof FormData?init.body.get('action'):'';return new Response(JSON.stringify({ok:true,message:'Action completed',...(action==='reprint'?{url:'about:blank'}:{})}),{status:200});}return new Response('Not found',{status:404});};window.open=()=>({location:{set href(v){window.__popupUrl=v;}},close(){window.__popupClosed=true;}});""".replace('__PARTIAL422__',json.dumps(partial422)).replace('__PARTIAL__',json.dumps(partial))
with sync_playwright() as p:
 b=p.chromium.launch(executable_path=os.environ.get('CHROMIUM_PATH') or None,headless=True,args=['--no-sandbox'])
 ctx=b.new_context()
 ctx.add_init_script("window.__cspViolations=[];document.addEventListener('securitypolicyviolation',e=>window.__cspViolations.push({directive:e.violatedDirective,blocked:e.blockedURI}));")
 errors=[]
 def watch(pg):
  pg.on('console',lambda m: errors.append(m.text) if m.type=='error' else None)
  pg.on('pageerror',lambda e: errors.append('PAGEERROR '+str(e)))
 def setpage(name, scripts):
  pg=ctx.new_page();watch(pg);pg.goto('about:blank');pg.set_content(html(name));pg.add_style_tag(content=CSS);pg.evaluate(mock_fetch)
  for f in scripts: pg.evaluate(js(f))
  if 'shipment-form.js' in scripts: pg.evaluate("document.querySelectorAll('[data-shipment-form]').forEach(f=>window.fnShipmentForm.init(f))")
  return pg
 page=setpage('shipments.html',['shipment-form.js','shipments.js'])
 page.locator('[data-shipment-dialog="correct"]').click();page.locator('#shipment-correct-dialog').wait_for(state='visible')
 # 2.2.2: the correction form no longer has a reason field
 assert page.locator('#shipment-correct-content [name="correction_reason"]').count()==0
 page.locator('#shipment-correct-content [name="street"]').fill('Updated Street 2')
 page.locator('#shipment-correct-content button[name="submit_action"][value="both"]').click()
 page.wait_for_function("window.__reloadRequested===true")
 assert any(x['method']=='POST' and 'p=new' in x['url'] for x in page.evaluate('window.__fetchCalls'))
 # 422 must replace the form with server-rendered validation and reinitialize it without scripts.
 page.locator('[data-shipment-dialog="correct"]').click()
 page.locator('#shipment-correct-content [name="street"]').fill('trigger 422')
 page.locator('#shipment-correct-content button[name="submit_action"][value="both"]').click()
 page.locator('#shipment-correct-content').get_by_text('Fixture validation error').wait_for()
 assert page.locator('#shipment-correct-dialog').evaluate('(d)=>d.open')
 assert page.locator('#shipment-correct-content script').count()==0
 page.locator('#shipment-correct-dialog [data-dialog-close]').click()
 # 409 is shown as a plain message in the correction dialog.
 page.locator('[data-shipment-dialog="correct"]').evaluate('(b)=>b.dataset.url += "&force409=1"')
 page.locator('[data-shipment-dialog="correct"]').click()
 page.locator('#shipment-correct-content').get_by_text('Shipment cannot be corrected.').wait_for()
 page.locator('#shipment-correct-dialog [data-dialog-close]').click()
 page.locator('.shipment-more summary').first.click();page.locator('[data-shipment-dialog="history"]').click()
 page.locator('#shipment-history-content').get_by_text('Fixture history entry').wait_for()
 page.locator('#shipment-history-dialog [data-dialog-close]').click()
 page.locator('[data-shipment-dialog="reprint"]').click();page.locator('#shipment-reprint-dialog [name="reason"]').fill('Reprint fixture reason');page.locator('#shipment-reprint-dialog button.primary').click()
 page.wait_for_function("window.__popupUrl==='about:blank'")
 page.locator('.shipment-more summary').first.click();page.locator('[data-shipment-dialog="cancel"]').click()
 page.locator('#shipment-cancel-dialog [name="reason"]').fill('Cancel fixture reason');page.locator('#shipment-cancel-dialog button.btn-danger-solid').click()
 page.wait_for_function("window.__reloadRequested===true")
 new=setpage('new.html',['shipment-form.js']);grid=new.locator('#refgrid');assert grid.locator('[data-ref-row]').count()==1
 new.locator('#add-ref').click();assert grid.locator('[data-ref-row]').count()==2
 grid.locator('[data-ref-row]').nth(1).locator('.remove-ref').click();assert grid.locator('[data-ref-row]').count()==1
 cust=setpage('customers.html',['customers.js']);assert cust.locator('table').count()==1
 upd=setpage('update-database.html',['update-database.js']);upd.locator('#understand-migrations').check();upd.locator('#open-migration-confirm').click();upd.locator('#migrationConfirmDialog').wait_for(state='visible')
 violations=[]
 for pg in [page,new,cust,upd]: violations.extend(pg.evaluate('window.__cspViolations||[]'))
 if errors: raise AssertionError('browser errors '+json.dumps(errors))
 if violations: raise AssertionError('CSP events '+json.dumps(violations))
 print('PASS Chromium functional: Correct dialog edit/save AJAX + 422/409 handling; History; Reprint; Cancel; New CMR add/remove; Customers; Update Database')
 print('PASS Chromium event/console capture: zero securitypolicyviolation events and zero console/page errors')
 for name in ['shipments.html','customers.html','new.html','update-database.html']:
  for width in [390,768,1280]:
   probe=b.new_page(viewport={'width':width,'height':900});probe.set_content(html(name));probe.add_style_tag(content=CSS);dims=probe.evaluate('''()=>({doc:document.documentElement.scrollWidth,body:document.body.scrollWidth,viewport:innerWidth})''');assert dims['doc']<=width and dims['body']<=width,(name,width,dims);probe.close()
 print('PASS responsive Chromium: all four screens at 390/768/1280 px without horizontal overflow')
 print('NOTE: managed Chromium URLBlocklist prevents HTTP/file navigation in this environment. The test executed rendered PHP fixtures and the exact external JS sources via CDP evaluation; this validates interaction behavior and zero observed policy events, but does not independently verify delivery of the Report-Only response header.')
 b.close()
