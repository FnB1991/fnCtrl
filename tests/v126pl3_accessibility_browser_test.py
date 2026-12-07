#!/usr/bin/env python3
import os  # 2.3.0 (C2): CHROMIUM_PATH picks the browser; empty uses Playwright's own
from pathlib import Path
from playwright.sync_api import sync_playwright
ROOT=Path(__file__).resolve().parents[1]
CSS=(ROOT/'public/assets/app.css').read_text()

def contrast(fg,bg):
    import re
    def rgb(c):
        if c.startswith('#'):
            h=c[1:]
            if len(h)==3:h=''.join(ch*2 for ch in h)
            return [int(h[i:i+2],16) for i in (0,2,4)]
        vals=[float(x) for x in re.findall(r'[-+]?\d*\.?\d+',c)]
        if len(vals)<3: raise AssertionError(f'Unsupported computed color: {c}')
        return vals[:3]
    def lum(c):
        vals=[v/255 for v in rgb(c)]
        vals=[v/12.92 if v<=.04045 else ((v+.055)/1.055)**2.4 for v in vals]
        return .2126*vals[0]+.7152*vals[1]+.0722*vals[2]
    a,b=sorted([lum(fg),lum(bg)],reverse=True)
    return (a+.05)/(b+.05)
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path=os.environ.get('CHROMIUM_PATH') or None,headless=True,args=['--no-sandbox'])
    for theme in ['light','dark']:
     for lang in ['pt','en','nl']:
      for width in [1280,390]:
        page=browser.new_page(viewport={'width':width,'height':900})
        page.set_content(f'''<!doctype html><html lang="{lang}"{' data-theme="dark"' if theme=='dark' else ''}><head><style>{CSS}</style></head><body><a class="skip-link" href="#main">Skip</a><aside class="sidebar"><a class="sidebrand"><span class="brand-lockup"><b><span>fn</span><em>Ctrl</em></b><small>Precision in Every Operation.</small></span></a><nav class="sidenav"><a>Dashboard</a><a class="active">Shipments</a><a><span class="ico">▣</span>Customers</a><div class="navsection">ADMIN</div></nav><div class="sideuser"><b>Felipe</b><small>Warehouse</small></div></aside><header class="topbar"><a class="mobile-brand">fnCtrl</a><div class="top-actions"><div class="langs"><a>EN</a><a>PT</a><a>NL</a></div><a class="profile-link">Profile</a></div></header><main id="main"><label>Company<input id="test-input" value="Example"></label><button class="primary">Save</button><a href="#">Open details</a><footer>fnControl</footer></main><nav class="mobile-nav"><a>Dashboard</a><details class="mobile-more"><summary>More</summary><div class="mobile-more-sheet"><a>Customers</a></div></details></nav></body></html>''')
        data=page.evaluate(r'''()=>{const els=[...document.querySelectorAll('.sidebar a,.sidebar small,.navsection,.sidenav svg,.sideuser b,.mobile-nav a,.mobile-more summary,.mobile-more-sheet a,.top-actions a,.profile-link,.mobile-brand,main label,main button,main a,footer,input,.skip-link')].filter(e=>{const r=e.getBoundingClientRect(),s=getComputedStyle(e);return r.width&&r.height&&s.visibility!=='hidden'&&s.display!=='none'});return els.map(e=>{const s=getComputedStyle(e);let bg=s.backgroundColor;let p=e.parentElement;while((bg==='rgba(0, 0, 0, 0)'||bg==='transparent')&&p){bg=getComputedStyle(p).backgroundColor;p=p.parentElement}if(bg==='rgba(0, 0, 0, 0)'||bg==='transparent')bg='#F4F6F8';if(bg.startsWith('rgba(')){const n=bg.match(/[\d.]+/g).map(Number);const base='#F4F6F8';const b=base.match(/[\d.]+/g).map(Number);const a=n[3]??1;bg='rgb('+[0,1,2].map(i=>Math.round(n[i]*a+b[i]*(1-a))).join(',')+')'}return {tag:e.tagName,text:(e.innerText||e.value||'').trim().slice(0,30),fg:s.color,bg:bg,cls:e.className,fs:parseFloat(s.fontSize),fw:parseInt(s.fontWeight)||400}})}''')
        for item in data:
          bg=item['bg']
          if bg in ('rgba(0, 0, 0, 0)','transparent'):
            bg='#14263D' if 'sidebar' in str(item['cls']) else '#F4F6F8' if item['tag']=='FOOTER' else '#FFFFFF'
          ratio=contrast(item['fg'],bg)
          minimum=3 if item['fs']>=24 or (item['fs']>=18.66 and item['fw']>=700) else 4.5
          assert ratio>=minimum, f"{theme}/{lang}/{width}: {item} contrast={ratio:.2f}"
        assert page.locator('.skip-link').count()==1
        field=page.locator('#test-input').evaluate("e=>{const s=getComputedStyle(e);let bg=s.backgroundColor,p=e.parentElement;while((bg==='rgba(0, 0, 0, 0)'||bg==='transparent')&&p){bg=getComputedStyle(p).backgroundColor;p=p.parentElement}return {border:s.borderTopColor,bg:bg}}")
        assert contrast(field['border'],field['bg'])>=3, f"{theme}/{lang}/{width}: field border contrast below 3:1 {field}"
        page.locator('#test-input').focus()
        outline=page.locator('#test-input').evaluate('e=>getComputedStyle(e).outlineColor')
        expected='rgb(8, 127, 140)' if theme=='light' else 'rgb(43, 179, 190)'
        assert outline==expected,f'{theme}: focus outline not the theme Teal: {outline}'
        assert contrast(outline,field['bg'])>=3, f'{theme}: focus outline contrast below 3:1 against {field["bg"]}'
        page.close()
    browser.close()
print('PASS Chromium: visible navigation, links, labels and controls meet WCAG AA in EN/PT/NL at 1280 and 390 px, light and dark themes.')
