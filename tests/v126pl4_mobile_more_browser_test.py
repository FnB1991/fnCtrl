#!/usr/bin/env python3
import os  # 2.3.0 (C2): CHROMIUM_PATH picks the browser; empty uses Playwright's own
from pathlib import Path
from playwright.sync_api import sync_playwright
ROOT=Path(__file__).resolve().parents[1]
CSS=(ROOT/'public/assets/app.css').read_text()
RENDER=(ROOT/'app/core/render.php').read_text()
assert 'mobile-language-segment' in RENDER and 'aria-current=' in RENDER
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path=os.environ.get('CHROMIUM_PATH') or None,headless=True,args=['--no-sandbox'])
    for lang in ['en','pt','nl']:
        page=browser.new_page(viewport={'width':390,'height':844})
        page.set_content(f'''<!doctype html><html lang="{lang}"><head><style>{CSS}</style></head><body><nav class="mobile-nav"><a>Dashboard</a><details class="mobile-more" open><summary>More</summary><div class="mobile-more-sheet"><div class="mobile-more-links"><a><span class="mobile-more-icon">◈</span><span>Customers</span></a><a><span class="mobile-more-icon">◈</span><span>Carriers</span></a></div><div class="mobile-sheet-language"><span>Language</span><div class="mobile-language-segment"><a>EN</a><a class="active" aria-current="true">PT</a><a>NL</a></div></div><a class="mobile-more-account"><span class="mobile-more-icon">◈</span><span>Change password</span></a><form><button class="mobile-logout"><span class="mobile-more-icon">↗</span><span>Log out</span></button></form></div></details></nav></body></html>''')
        buttons=page.locator('.mobile-language-segment a')
        assert buttons.count()==3
        boxes=[buttons.nth(i).bounding_box() for i in range(3)]
        assert all(b and b['height']==36 and b['width']==44 for b in boxes),f'{lang}: language button dimensions differ: {boxes}'
        assert len({round(b['y'],2) for b in boxes})==1,f'{lang}: language buttons are vertically misaligned'
        rows=page.locator('.mobile-more-links a,.mobile-more-account,.mobile-logout')
        for i in range(rows.count()):
            box=rows.nth(i).bounding_box();assert box and box['height']>=48
            assert rows.nth(i).evaluate("e=>getComputedStyle(e).flexDirection")=='row',f'{lang}: More item is not horizontal'
            assert rows.nth(i).evaluate("e=>getComputedStyle(e).justifyContent")=='flex-start'
            assert rows.nth(i).evaluate("e=>getComputedStyle(e).textAlign")=='left'
            assert rows.nth(i).evaluate("e=>{const icon=e.querySelector('.mobile-more-icon');const label=e.querySelector('span:not(.mobile-more-icon)');if(!icon||!label)return true;return icon.getBoundingClientRect().right<=label.getBoundingClientRect().left+0.5}",),f'{lang}: icon overlaps label'
            assert rows.nth(i).evaluate("e=>{const icon=e.querySelector('.mobile-more-icon');const label=e.querySelector('span:not(.mobile-more-icon)');if(!icon||!label)return true;const a=icon.getBoundingClientRect(),b=label.getBoundingClientRect();return Math.abs((a.top+a.bottom)/2-(b.top+b.bottom)/2)<=4}",),f'{lang}: icon and label not vertically aligned'
            assert rows.nth(i).evaluate("e=>e.scrollHeight<=e.clientHeight+1"),f'{lang}: text overflows its item'
            if i:
                prev=rows.nth(i-1).bounding_box();cur=rows.nth(i).bounding_box()
                assert prev['y']+prev['height']<=cur['y']+0.5,f'{lang}: consecutive More items overlap'
        page.close()
    browser.close()
print('PASS Chromium: mobile More rows horizontal, icon/label geometry valid, no overlap and EN/PT/NL controls equal at 390px.')
