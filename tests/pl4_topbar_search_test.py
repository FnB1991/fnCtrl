#!/usr/bin/env python3
"""PL4 topbar search, keyboard shortcut and responsive browser regression."""
from pathlib import Path
import os, re, shutil, subprocess, tempfile
from playwright.sync_api import sync_playwright
root=Path(__file__).resolve().parents[1]
subprocess.run(['php',str(root/'tests/pl4_topbar_render_test.php')],check=True)
html=(Path(tempfile.gettempdir())/'fncontrol-pl4-topbar.html').read_text()
css=(root/'public/assets/app.css').read_text()
js=(root/'public/assets/app.js').read_text()
assert '<kbd' not in html.lower()
assert 'kbd' not in css.lower()
for folder in ['app','public']:
    for source in (root/folder).rglob('*'):
        if source.is_file() and source.suffix in {'.php','.css','.js'}:
            assert 'kbd' not in source.read_text(errors='ignore').lower(), source
compact_js=re.sub(r'\s+','',js)  # layout-independent (the JS is Prettier-formatted)
assert "e.key.toLowerCase()==='k'" in compact_js and '(e.ctrlKey||e.metaKey)' in compact_js
chromium=os.environ.get('CHROMIUM_PATH') or shutil.which('chromium') or shutil.which('chromium-browser') or shutil.which('google-chrome')
with sync_playwright() as p:
    launch={'headless':True,'args':['--no-sandbox']}
    if chromium: launch['executable_path']=chromium
    browser=p.chromium.launch(**launch)
    for width in [390,768,1280]:
        page=browser.new_page(viewport={'width':width,'height':900})
        page.set_content(html,wait_until='domcontentloaded')
        page.add_style_tag(content=css)
        page.add_script_tag(content=js)
        assert page.evaluate("document.querySelector('.topbar kbd') === null")
        dims=page.evaluate('''()=>({doc:document.documentElement.scrollWidth,body:document.body.scrollWidth,viewport:innerWidth})''')
        assert dims['doc']<=width and dims['body']<=width,(width,dims)
        search=page.locator('#global-search-input')
        search.fill('search focus check')
        page.keyboard.press('Control+k')
        assert page.evaluate('document.activeElement.id')=='global-search-input',width
        assert page.evaluate('''()=>document.getElementById('global-search-input').selectionStart===0 && document.getElementById('global-search-input').selectionEnd===18'''),width
        # The search form flexes to the space before the action group.
        layout=page.evaluate('''()=>{const form=document.querySelector('.global-search'),input=document.querySelector('#global-search-input'),actions=document.querySelector('.top-actions'),f=form.getBoundingClientRect(),a=actions.getBoundingClientRect(),i=input.getBoundingClientRect();return {formRight:f.right,actionsLeft:a.left,inputRight:i.right,formGrow:getComputedStyle(form).flexGrow,inputGrow:getComputedStyle(input).flexGrow,viewport:innerWidth}}''')
        assert layout['formRight']<=layout['actionsLeft']+1,(width,layout)
        assert layout['inputRight']<=layout['formRight']+1,(width,layout)
        assert layout['formGrow']=='1' and layout['inputGrow']=='1',(width,layout)
        page.close()
    # Meta+K follows the same shortcut path on macOS-style keyboards.
    page=browser.new_page(viewport={'width':1280,'height':900})
    page.set_content(html,wait_until='domcontentloaded');page.add_script_tag(content=js)
    page.keyboard.press('Meta+k')
    assert page.evaluate('document.activeElement.id')=='global-search-input'
    page.close();browser.close()
print('PASS: topbar kbd absent; Ctrl+K and Meta+K focus/select search; no horizontal overflow at 390/768/1280 px.')
