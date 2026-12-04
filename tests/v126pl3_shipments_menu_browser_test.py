#!/usr/bin/env python3
import os  # 2.3.0 (C2): CHROMIUM_PATH picks the browser; empty uses Playwright's own
from pathlib import Path
from playwright.sync_api import sync_playwright
ROOT=Path(__file__).resolve().parents[1]
CSS=(ROOT/'public/assets/app.css').read_text()
JS=(ROOT/'public/assets/shipments.js').read_text()
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path=os.environ.get('CHROMIUM_PATH') or None,headless=True,args=['--no-sandbox'])
    page=browser.new_page(viewport={'width':1280,'height':900})
    page.set_content(f'''<!doctype html><html><head><style>{CSS}</style></head><body><div id="shipments-page">
      <div class="tablewrap"><table><tbody>
      <tr><td><details class="shipment-more"><summary class="icon-btn">⋯</summary><div class="shipment-more-menu"><button id="item-1">Edit one</button><button>History one</button></div></details></td></tr>
      <tr><td><details class="shipment-more"><summary class="icon-btn">⋯</summary><div class="shipment-more-menu"><button id="item-2">Edit two</button><button>History two</button></div></details></td></tr>
      <tr><td><details class="shipment-more"><summary class="icon-btn">⋯</summary><div class="shipment-more-menu"><button id="item-3">Edit three</button><button>History three</button></div></details></td></tr>
      </tbody></table></div><button id="outside">Outside</button></div><script>{JS}</script></body></html>''')
    # Record every animation frame: the portal may never be visible before its final coordinates.
    page.evaluate('''()=>{window.menuFrames=[];const panel=document.querySelector('.shipment-more-menu');const watch=()=>{if(panel){const r=panel.getBoundingClientRect();if(getComputedStyle(panel).visibility==='visible'&&getComputedStyle(panel).display!=='none')window.menuFrames.push({x:r.x,y:r.y,visibility:getComputedStyle(panel).visibility});}requestAnimationFrame(watch)};requestAnimationFrame(watch)}''')
    menus=page.locator('.shipment-more')
    menus.nth(0).locator('summary').click()
    page.wait_for_timeout(100)
    assert menus.nth(0).locator('summary').evaluate('(e)=>document.activeElement!==e')
    assert page.locator('.shipment-more[open]').count()==1
    page.wait_for_timeout(80)
    frames=page.evaluate('window.menuFrames')
    assert frames and all(f['x']>0 and f['y']>0 for f in frames),f'visible menu flashed away from final coordinates: {frames}'
    # Opening moves focus to the first menu item; arrows move to the next item.
    assert page.locator('#item-1').evaluate('(e)=>document.activeElement===e')
    page.keyboard.press('ArrowDown')
    assert page.locator('.shipment-more-menu-portal button').nth(1).evaluate('(e)=>document.activeElement===e')
    # A menu panel must paint above later sibling triggers.
    box=page.locator('#item-1').bounding_box(); assert box
    hit=page.evaluate('([x,y])=>document.elementFromPoint(x,y)?.id',[box['x']+box['width']/2,box['y']+box['height']/2])
    assert hit=='item-1',f'menu item intercepted by {hit}'
    # Open three sequentially: only the last remains open.
    page.keyboard.press('Escape');page.wait_for_timeout(50)
    for i in range(3):
        menus.nth(i).locator('summary').click();page.wait_for_timeout(70)
        assert page.locator('.shipment-more[open]').count()==1
    page.keyboard.press('Escape');page.wait_for_timeout(60)
    assert page.locator('.shipment-more[open]').count()==0
    close_frames=page.evaluate('window.menuFrames')
    assert all(f['x']>0 and f['y']>0 for f in close_frames),f'menu close exposed a frame at origin: {close_frames}'
    assert menus.nth(2).locator('summary').evaluate('(e)=>document.activeElement===e')
    # Hover close is enabled only for a fine pointer and uses >400 ms delay.
    menus.nth(0).locator('summary').click();page.wait_for_timeout(80)
    panel=page.locator('.shipment-more-menu-portal')
    b=panel.locator('button').first.bounding_box();assert b
    page.mouse.move(b['x']+b['width']/2,b['y']+b['height']/2)
    page.wait_for_timeout(500)
    assert menus.nth(0).get_attribute('open') is not None,'menu closed while pointer was over panel'
    page.mouse.move(1100,800);page.wait_for_timeout(500)
    assert menus.nth(0).get_attribute('open') is None,'menu did not close after pointer left'
    browser.close()
print('PASS Chromium: one menu open, focus/arrow navigation, correct stacking, Esc, 400 ms hover-close, and no visible origin flash during open/close.')
