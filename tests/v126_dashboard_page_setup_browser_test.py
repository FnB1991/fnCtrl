#!/usr/bin/env python3
"""Chromium layout regression for Dashboard recent shipments and v1.2.6 mobile panels."""
import os  # 2.3.0 (C2): CHROMIUM_PATH picks the browser; empty uses Playwright's own
from pathlib import Path
from playwright.sync_api import sync_playwright
ROOT=Path(__file__).resolve().parents[1]
CSS=(ROOT/'public/assets/app.css').read_text()
rows=''.join(f'<li><a href="#">NL2611M000{i}</a><span class="pill pending">Pending</span><span class="dashboard-recent-customer" title="{name}">{name}</span><b>1 pallet · 4 cartons</b></li>' for i,name in enumerate(['Mobile Business Distribution Europe BV','Punch Technologies International BV','Example Logistics and Supply Chain BV'],1))
HTML=f'''<!doctype html><html><head><meta charset="utf-8"><style>{CSS}</style></head><body><aside class="sidebar"></aside><div class="app-shell"><main>
<section class="card dashboard-recent"><div class="dashboard-section-heading"><h2>Recent shipments</h2></div><ul class="dashboard-recent-list">{rows}</ul></section>
<div class="page-setup-tabs"><a class="active">CMR</a><a>Label</a></div><section class="card verification-review"><div class="verification-columns"><div>Entered address and company</div><div>Found address and company</div></div></section>
<footer class="app-footer">fnControl v1.2.6-pl1 · <a>Novidades</a> · Desenvolvido por FNB · © 2026 FNB</footer>
</main></div></body></html>'''
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path=os.environ.get('CHROMIUM_PATH') or None,headless=True,args=['--no-sandbox'])
    page=browser.new_page()
    page.set_viewport_size({'width':1280,'height':900});page.set_content(HTML)
    metrics=page.locator('.dashboard-recent-customer').evaluate_all("els=>els.map(e=>{const r=e.getBoundingClientRect();return {left:r.left,width:r.width}})")
    assert len(metrics)==3 and max(x['left'] for x in metrics)-min(x['left'] for x in metrics)<=1,metrics
    assert all(x['width']>300 for x in metrics),metrics
    assert page.locator('.dashboard-recent-customer').first.evaluate('(e)=>getComputedStyle(e).textOverflow')=='clip'
    page.set_viewport_size({'width':390,'height':844});page.set_content(HTML)
    assert page.evaluate('document.documentElement.scrollWidth<=window.innerWidth'), 'horizontal overflow at 390px'
    assert page.locator('.verification-columns').evaluate('(e)=>getComputedStyle(e).gridTemplateColumns').count(' ')==0
    browser.close()
print('PASS Chromium: Dashboard customer starts aligned and has >300px at 1280px; page setup and verification panels fit 390px without horizontal overflow')
