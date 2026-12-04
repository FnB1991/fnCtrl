#!/usr/bin/env python3
"""Localized customer/carrier action buttons must not clip at 1280px."""
import os  # 2.3.0 (C2): CHROMIUM_PATH picks the browser; empty uses Playwright's own
from pathlib import Path
from playwright.sync_api import sync_playwright
ROOT=Path(__file__).resolve().parents[1]
CSS=(ROOT/'public/assets/app.css').read_text()
LANGS={
 'en':('Edit','Deactivate','Activate'),
 'pt':('Editar','Desativar','Ativar'),
 'nl':('Bewerken','Deactiveren','Activeren'),
}
def html(labels):
 edit,deactivate,activate=labels
 return f'''<!doctype html><html><head><meta charset="utf-8"><style>{CSS}</style></head><body>
 <main style="width:100%;max-width:1200px;margin:20px auto">
 <table class="grid customers-table has-actions"><thead><tr>{''.join('<th>Column</th>' for _ in range(7))}</tr></thead><tbody>
 <tr><td><div class="customer-company-cell">7Digits B.V.<form class="customer-verify-form"><button class="btn btn-secondary btn-sm">Verify</button></form></div></td><td>Boezemweg 21A</td><td>2641 KG - Pijnacker</td><td>Netherlands</td><td>NL</td><td>Active</td><td><div class="row-actions"><a class="btn btn-secondary btn-sm">{edit}</a><form class="inline"><button class="btn btn-sm btn-danger">{deactivate}</button></form></div></td></tr>
 <tr><td>Inactive customer</td><td>Street</td><td>Postcode - City</td><td>Netherlands</td><td>NL</td><td>Inactive</td><td><div class="row-actions"><a class="btn btn-secondary btn-sm">{edit}</a><form class="inline"><button class="btn btn-sm btn-secondary">{activate}</button></form></div></td></tr>
 </tbody></table>
 <table class="grid carriers-table"><thead><tr>{''.join('<th>Column</th>' for _ in range(7))}</tr></thead><tbody>
 <tr><td>Carrier</td><td>Contact</td><td>+31 123456</td><td>carrier@example.test</td><td>Notes</td><td>Active</td><td><div class="row-actions"><a class="btn btn-secondary btn-sm">{edit}</a><form class="inline"><button class="btn btn-sm btn-danger">{deactivate}</button></form></div></td></tr>
 <tr><td>Inactive carrier</td><td>Contact</td><td>+31 123456</td><td>inactive@example.test</td><td>Notes</td><td>Inactive</td><td><div class="row-actions"><a class="btn btn-secondary btn-sm">{edit}</a><form class="inline"><button class="btn btn-sm btn-secondary">{activate}</button></form></div></td></tr>
 </tbody></table>
 </main></body></html>'''
with sync_playwright() as p:
 browser=p.chromium.launch(executable_path=os.environ.get('CHROMIUM_PATH') or None,headless=True,args=['--no-sandbox'])
 page=browser.new_page(viewport={'width':1280,'height':900})
 for lang,labels in LANGS.items():
  page.set_content(html(labels))
  assert page.evaluate('document.documentElement.scrollWidth <= window.innerWidth'), (lang,'page overflow')
  for selector in ('.customers-table td:last-child .row-actions .btn-sm','.carriers-table td:last-child .row-actions .btn-sm'):
   metrics=page.locator(selector).evaluate_all("els=>els.map(e=>({text:e.textContent.trim(),scrollWidth:e.scrollWidth,clientWidth:e.clientWidth,rect:e.getBoundingClientRect().width}))")
   assert len(metrics)==4,(lang,selector,metrics)
   clipped=[m for m in metrics if m['scrollWidth']>m['clientWidth']]
   assert not clipped,(lang,selector,clipped)
 browser.close()
print('PASS Chromium: Customers and Carriers action buttons have no text clipping in EN/PT/NL at 1280px (scrollWidth <= clientWidth).')
