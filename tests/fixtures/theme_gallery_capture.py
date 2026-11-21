#!/usr/bin/env python3
"""1.7.0 DM-2 evidence capture (test/evidence tooling only; never used by the application).

Run through:  php tests/fixtures/theme_gallery_screens.php [OUTDIR] [--only=light]
Direct use:   python3 -I tests/fixtures/theme_gallery_capture.py BASE_URL OUTDIR [--only=light]

Needs python3 with playwright (Chromium), Pillow and numpy. Talks only to the
local router (BASE_URL on 127.0.0.1). Writes PNGs, report.json and report.md
into OUTDIR.

Checks (DM-2 technical plan, Revision 6, section 9):
  light  - reference stylesheet vs current app.css, viewport + full page: 0 px
  dark   - contrast audit (tests/fixtures/theme_contrast_audit.js): 0 below minimum
  paper  - document previews, light vs dark, 14 px inset: 0 px
  screen - dark with vs without the DM-2 @media print group: 0 px
  print  - Chromium print emulation, dark vs light outside the placeholder glyph
           mask (glyphs suppressed visually in capture B, field state unchanged),
           region-based fallback, and the measured placeholder contrast with the
           MEASURED - PASS / MEASURED - FAIL / NOT MEASURABLE statuses.
Every capture asserts window.innerWidth/innerHeight == the requested viewport.
Exit code: 0 all passed; 1 a check failed; 3 placeholder criterion INCOMPLETE
(manual review required); 2 setup error.
"""
from __future__ import annotations

import json
import os
import sys

import numpy as np
from PIL import Image
from playwright.sync_api import sync_playwright

VIEWPORTS = [(1440, 900), (390, 844)]
# Regression: the dark-print narrow-screen rule `@media print and (max-width:760px)` must apply at 760 and not at 761.
BOUNDARY_VIEWPORTS = [(760, 900), (761, 900)]
BOUNDARY_PAGE = 'index.html'
BOUNDARY_SEL = '.global-search input'
# Expected per width (dark theme, print): placeholder colour, top bar background, exact computed contrast ratio.
BOUNDARY_EXPECT = {760: {'placeholder': '#AFC0D0', 'muted': '#AFC0D0', 'topbar': '#14263D', 'ratio': 8.20},
                   761: {'placeholder': '#596C7F', 'muted': '#596C7F', 'topbar': '#FFFFFF', 'ratio': 5.42}}
BOUNDARY_SCREEN_PLACEHOLDER = '#A3B3C4'   # dark screen: unaffected by the print rule at both widths
BOUNDARY_JS = """(sel) => { const e = document.querySelector(sel); if (!e) return null; const cs = getComputedStyle(e);
  const r = e.getBoundingClientRect(); return { ph: getComputedStyle(e, '::placeholder').color, inputBg: cs.backgroundColor,
  topbar: getComputedStyle(document.querySelector('.topbar')).backgroundColor, muted: cs.getPropertyValue('--muted').trim(),
  rect: [r.left + scrollX, r.top + scrollY, r.width, r.height] }; }"""
HERE = os.path.dirname(os.path.abspath(__file__))
AUDIT_JS = open(os.path.join(HERE, 'theme_contrast_audit.js'), encoding='utf-8').read()
PAPER_ROOTS = ['.live-label', '.cmr-preview-paper', '.totp-qr']
PAPER_INSET = 14
SUPPRESS_CSS = (':root *::placeholder, *::placeholder '
                '{ color: transparent !important; -webkit-text-fill-color: transparent !important; }')
BG_TOL = 2          # per channel: "pixel equals background"
LINE_TOL = 6.0      # RGB units: max perpendicular distance from the background-to-colour line
K_FULL = 0.9        # minimum coverage for a fully covered pixel
MIN_VALID = 12      # minimum valid fully covered pixels
CONSIST_TOL = 8     # per channel: measured vs computed colour
MIN_RATIO = 4.5
# Deterministic rendering: identical input must give identical pixels between runs.
CHROMIUM_ARGS = ['--force-color-profile=srgb', '--font-render-hinting=none', '--disable-gpu', '--disable-lcd-text',
                 '--run-all-compositor-stages-before-draw', '--disable-threaded-animation', '--disable-threaded-scrolling',
                 '--disable-checker-imaging', '--disable-partial-raster', '--disable-skia-runtime-opts']

FIELDS_JS = r"""
() => {
  const parse = (c) => { const m = /rgba?\(([^)]+)\)/.exec(c || ''); if (!m) return null;
    const p = m[1].split(/[\s,\/]+/).filter(Boolean).map(Number); return [p[0], p[1], p[2], p.length > 3 ? p[3] : 1]; };
  const over = (t, b) => { const a = t[3] + b[3] * (1 - t[3]); if (a === 0) return [0, 0, 0, 0];
    return [0, 1, 2].map(i => (t[i] * t[3] + b[i] * b[3] * (1 - t[3])) / a).concat([a]); };
  const effBg = (el) => { const st = []; for (let e = el; e && e.nodeType === 1; e = e.parentElement) {
      const b = parse(getComputedStyle(e).backgroundColor); if (b && b[3] > 0) { st.push(b); if (b[3] >= 1) break; } }
    let r = [255, 255, 255, 1]; for (let i = st.length - 1; i >= 0; i--) r = over(st[i], r); return r; };
  const props = ['background-color', 'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width',
    'border-top-color', 'border-right-color', 'border-bottom-color', 'border-left-color', 'border-top-style',
    'border-right-style', 'border-bottom-style', 'border-left-style', 'padding-top', 'padding-right', 'padding-bottom',
    'padding-left', 'font-family', 'font-size', 'font-weight', 'line-height', 'width', 'height', 'box-shadow',
    'outline-style', 'outline-width', 'outline-color'];
  const out = [];
  document.querySelectorAll('input[placeholder],textarea[placeholder]').forEach((el, idx) => {
    const r = el.getBoundingClientRect(); const cs = getComputedStyle(el);
    if (r.width === 0 || r.height === 0 || cs.visibility === 'hidden' || cs.display === 'none') return;
    const px = (p) => parseFloat(cs.getPropertyValue(p)) || 0;
    const x = r.left + scrollX, y = r.top + scrollY;
    const ph = getComputedStyle(el, '::placeholder');
    const snap = {}; props.forEach(p => snap[p] = cs.getPropertyValue(p));
    const name = el.tagName.toLowerCase() + (el.className ? '.' + String(el.className).split(/\s+/).join('.') : '')
      + (el.parentElement && el.parentElement.className ? ' in .' + String(el.parentElement.className).split(/\s+/)[0] : '');
    out.push({ idx, name, rect: [x, y, r.width, r.height],
      content: [x + px('border-left-width') + px('padding-left'), y + px('border-top-width') + px('padding-top'),
                r.width - px('border-left-width') - px('padding-left') - px('padding-right') - px('border-right-width'),
                r.height - px('border-top-width') - px('padding-top') - px('padding-bottom') - px('border-bottom-width')],
      padding: [x + px('border-left-width'), y + px('border-top-width'),
                r.width - px('border-left-width') - px('border-right-width'),
                r.height - px('border-top-width') - px('border-bottom-width')],
      shown: el.matches(':placeholder-shown'), phColor: ph.color, phFill: ph.webkitTextFillColor,
      bg: effBg(el), props: snap });
  });
  return out;
}
"""

GUARD_JS = r"""
() => {
  const bad = [];
  const walk = (rules) => { for (const r of rules) {
    if (r.cssRules && !r.selectorText) { walk(r.cssRules); continue; }
    if (!r.selectorText || !r.selectorText.includes('::placeholder')) continue;
    for (const p of ['color', '-webkit-text-fill-color']) {
      if (r.style.getPropertyValue(p) && r.style.getPropertyPriority(p) === 'important') bad.push(r.selectorText + ' {' + p + '}');
    } } };
  for (const s of document.styleSheets) { try { walk(s.cssRules); } catch (e) { bad.push('unreadable stylesheet'); } }
  return bad;
}
"""

RECTS_JS = """(sels) => { const o = {}; sels.forEach(s => { const e = document.querySelector(s); if (!e) return;
  const r = e.getBoundingClientRect(); o[s] = [Math.round(r.left + scrollX), Math.round(r.top + scrollY),
  Math.round(r.width), Math.round(r.height)]; }); return o; }"""


def lum(c):
    v = []
    for x in c[:3]:
        x = x / 255.0
        v.append(x / 12.92 if x <= 0.04045 else ((x + 0.055) / 1.055) ** 2.4)
    return 0.2126 * v[0] + 0.7152 * v[1] + 0.0722 * v[2]


def ratio(a, b):
    x, y = lum(a), lum(b)
    return (max(x, y) + 0.05) / (min(x, y) + 0.05)


def parse_rgba(s):
    import re
    m = re.search(r'rgba?\(([^)]+)\)', s or '')
    if not m:
        return None
    p = [float(t) for t in re.split(r'[\s,/]+', m.group(1).strip()) if t]
    return [p[0], p[1], p[2], p[3] if len(p) > 3 else 1.0]


def over(t, b):
    a = t[3]
    return [t[i] * a + b[i] * (1 - a) for i in range(3)]


def hexc(c):
    return '#' + ''.join('%02X' % int(round(max(0, min(255, v)))) for v in c[:3])


class Run:
    def __init__(self, base, out, only):
        self.base, self.out, self.only = base.rstrip('/'), out, only
        self.report = {'viewport_asserted': [], 'light': [], 'dark_audit': [], 'paper': [], 'screen_print_group': [],
                       'print': [], 'placeholder': [], 'boundary': []}
        self.failures = []
        self.incomplete = False

    # ---------- browser helpers
    def open(self, browser, mode, page, w, h, dsf=1, media=None):
        ctx = browser.new_context(viewport={'width': w, 'height': h}, device_scale_factor=dsf, reduced_motion='reduce')
        pg = ctx.new_page()
        if media:
            pg.emulate_media(media=media)
        pg.goto(f'{self.base}/{mode}/{page}')
        pg.wait_for_load_state('networkidle')
        pg.evaluate('document.fonts.ready.then(() => true)')
        iw, ih = pg.evaluate('[innerWidth, innerHeight]')
        self.report['viewport_asserted'].append({'mode': mode, 'page': page, 'requested': [w, h], 'measured': [iw, ih], 'dsf': dsf})
        if iw != w or ih != h:
            raise SystemExit(f'VIEWPORT MISMATCH {mode}/{page}: requested {w}x{h}, measured {iw}x{ih}. Refusing to measure.')
        return ctx, pg

    def shot(self, pg, name, full=True, height=None):
        path = os.path.join(self.out, name)
        if height is not None:
            # exact viewport capture (the viewport was fixed to this height by full_height_viewport)
            pg.screenshot(path=path, full_page=False)
        else:
            pg.screenshot(path=path, full_page=full)
        return np.asarray(Image.open(path).convert('RGB')).astype(np.int16)

    @staticmethod
    def ndiff(a, b):
        if a.shape != b.shape:
            return -1
        return int(np.any(a != b, axis=2).sum())

    def save_diff(self, a, b, name):
        if a.shape != b.shape:
            return
        m = np.any(a != b, axis=2)
        img = (a // 3 + 170).clip(0, 255).astype(np.uint8)
        img[m] = [255, 0, 0]
        Image.fromarray(img).save(os.path.join(self.out, name))

    # ---------- checks
    def light(self, browser):
        for page in ('index.html', 'login.html', 'paper.html'):
            for w, h in VIEWPORTS:
                for full in (False, True):
                    tag = f"{page.split('.')[0]}-{w}-{'full' if full else 'view'}"
                    imgs = {}
                    for mode in ('ref', 'new'):
                        ctx, pg = self.open(browser, mode, page, w, h)
                        imgs[mode] = self.shot(pg, f'light-{tag}-{mode}.png', full)
                        ctx.close()
                    n = self.ndiff(imgs['ref'], imgs['new'])
                    self.save_diff(imgs['ref'], imgs['new'], f'light-{tag}-diff.png')
                    self.report['light'].append({'case': tag, 'size': list(imgs['ref'].shape[:2][::-1]), 'differing_px': n})
                    if n != 0:
                        self.failures.append(f'light {tag}: {n} px differ')

    def dark(self, browser):
        cats = {}
        for page in ('index.html', 'login.html'):
            for w, h in VIEWPORTS:
                for mode in ('new', 'dark'):
                    ctx, pg = self.open(browser, mode, page, w, h)
                    if mode == 'dark':
                        self.shot(pg, f"dark-{page.split('.')[0]}-{w}-view.png", False)
                        self.shot(pg, f"dark-{page.split('.')[0]}-{w}-full.png", True)
                    res = pg.evaluate(AUDIT_JS + '\n;fnThemeContrastAudit()')
                    ctx.close()
                    for x in res:
                        if x.get('dis'):
                            continue
                        key = (mode, x['k'] + (' large' if x['k'] == 'text' and x['need'] == 3 else ''))
                        c = cats.setdefault(key, {'checks': 0, 'min': 99.0, 'below': 0, 'below_items': []})
                        c['checks'] += 1
                        c['min'] = min(c['min'], x['r'])
                        if x['r'] < x['need']:
                            c['below'] += 1
                            if len(c['below_items']) < 20:
                                c['below_items'].append({k: x.get(k) for k in ('el', 'fg', 'bg', 'r', 'need', 't')} | {'page': page, 'w': w})
        for (mode, cat), c in sorted(cats.items()):
            self.report['dark_audit'].append({'theme': 'light' if mode == 'new' else 'dark', 'category': cat} | c)
            if mode == 'dark' and c['below']:
                self.failures.append(f'dark contrast {cat}: {c["below"]} below minimum')
        for page in ('paper.html',):
            for w, h in VIEWPORTS:
                ctx, pg = self.open(browser, 'dark', page, w, h)
                self.shot(pg, f'dark-paper-{w}-full.png', True)
                ctx.close()

    def paper(self, browser):
        for w, h in VIEWPORTS:
            imgs, rects = {}, {}
            for mode in ('new', 'dark'):
                ctx, pg = self.open(browser, mode, 'paper.html', w, h)
                rects[mode] = pg.evaluate(RECTS_JS, PAPER_ROOTS)
                imgs[mode] = self.shot(pg, f'paper-{w}-{mode}.png', True)
                ctx.close()
            for sel in PAPER_ROOTS:
                r1, r2 = rects['new'].get(sel), rects['dark'].get(sel)
                entry = {'w': w, 'root': sel, 'rect': r1}
                if not r1 or r1 != r2:
                    entry['error'] = f'rect mismatch {r1} vs {r2}'
                    self.failures.append(f'paper {sel} {w}: rect mismatch')
                else:
                    x, y, ww, hh = r1
                    a, b = imgs['new'], imgs['dark']
                    entry['full_box_px'] = self.ndiff(a[y:y + hh, x:x + ww], b[y:y + hh, x:x + ww])
                    i = PAPER_INSET
                    entry['inset_px'] = self.ndiff(a[y + i:y + hh - i, x + i:x + ww - i], b[y + i:y + hh - i, x + i:x + ww - i])
                    if entry['inset_px'] != 0:
                        self.failures.append(f'paper {sel} {w}: {entry["inset_px"]} px differ inside')
                self.report['paper'].append(entry)

    def screen_print_group(self, browser):
        cases = [(p, v) for p in ('index.html', 'login.html', 'paper.html') for v in VIEWPORTS]
        cases += [(BOUNDARY_PAGE, v) for v in BOUNDARY_VIEWPORTS]
        for page, (w, h) in cases:
            if True:
                imgs = {}
                for mode in ('dark', 'darknp'):
                    ctx, pg = self.open(browser, mode, page, w, h)
                    imgs[mode] = self.shot(pg, f"screen-{page.split('.')[0]}-{w}-{mode}.png", True)
                    ctx.close()
                n = self.ndiff(imgs['dark'], imgs['darknp'])
                self.report['screen_print_group'].append({'case': f"{page.split('.')[0]}-{w}", 'differing_px': n})
                if n != 0:
                    self.failures.append(f'dark screen changed by the print group: {page} {w}: {n} px')

    # ---------- print emulation
    @staticmethod
    def full_height_viewport(pg, w):
        # Print pairs are measured and captured in ONE fixed viewport state. The gallery's layout depends on the
        # viewport height (open dialogs), and Playwright's full-page capture resizes the viewport, which moved content
        # by 1 px between measurement and capture. So: resize once to the document height measured at the asserted
        # viewport, then measure and capture that exact viewport (no full-page resize) for A, B and both themes.
        height = pg.evaluate('document.documentElement.scrollHeight')
        pg.set_viewport_size({'width': w, 'height': height})
        pg.evaluate('new Promise(r => requestAnimationFrame(() => requestAnimationFrame(r)))')
        if pg.evaluate('innerWidth') != w or pg.evaluate('innerHeight') != height:
            raise SystemExit(f'VIEWPORT MISMATCH after the fixed full-height resize: {w}x{height}')
        return height

    def capture_ab(self, browser, mode, page, w, h, dsf, tag):
        ctx, pg = self.open(browser, mode, page, w, h, dsf=dsf, media='print')
        height = self.full_height_viewport(pg, w)
        height_a = pg.evaluate('document.documentElement.scrollHeight')
        guard = pg.evaluate(GUARD_JS)
        fa = pg.evaluate(FIELDS_JS)
        a = self.shot(pg, f'print-{tag}-A.png', height=height)
        pg.add_style_tag(content=SUPPRESS_CSS)
        pg.evaluate('new Promise(r => requestAnimationFrame(() => requestAnimationFrame(r)))')
        fb = pg.evaluate(FIELDS_JS)
        height_b = pg.evaluate('document.documentElement.scrollHeight')
        b = self.shot(pg, f'print-{tag}-B.png', height=height)
        ctx.close()
        return {'guard': guard, 'fa': fa, 'fb': fb, 'a': a, 'b': b, 'dsf': dsf, 'height': [height_a, height_b]}

    @staticmethod
    def box(r, dsf, shape):
        x0 = int(np.floor(r[0] * dsf)); y0 = int(np.floor(r[1] * dsf))
        x1 = int(np.ceil((r[0] + r[2]) * dsf)); y1 = int(np.ceil((r[1] + r[3]) * dsf))
        return max(0, x0), max(0, y0), min(shape[1], x1), min(shape[0], y1)

    def suppression_checks(self, cap):
        problems = []
        a, b, dsf = cap['a'], cap['b'], cap['dsf']
        if cap['guard']:
            problems.append('guard: !important placeholder rules found: ' + '; '.join(cap['guard']))
        if cap['height'][0] != cap['height'][1]:
            problems.append(f"document height changed between A and B: {cap['height']}")
        if a.shape != b.shape:
            return problems + ['A/B image size differs']
        if len(cap['fa']) != len(cap['fb']):
            return problems + ['A/B field count differs']
        content_mask = np.zeros(a.shape[:2], bool)
        for fa, fb in zip(cap['fa'], cap['fb']):
            if fa['rect'] != fb['rect']:
                problems.append(f"{fa['name']}: geometry changed")
            if not (fa['shown'] and fb['shown']):
                problems.append(f"{fa['name']}: :placeholder-shown not true in A and B")
            if fa['props'] != fb['props']:
                changed = [k for k in fa['props'] if fa['props'][k] != fb['props'][k]]
                problems.append(f"{fa['name']}: computed style changed: {changed}")
            col = parse_rgba(fb['phColor']); fill = parse_rgba(fb['phFill'])
            if not col or col[3] != 0 or (fill is not None and fill[3] != 0):
                problems.append(f"{fa['name']}: placeholder not transparent in B ({fb['phColor']} / {fb['phFill']})")
            x0, y0, x1, y1 = self.box(fa['content'], dsf, a.shape)
            content_mask[y0:y1, x0:x1] = True
            cb = b[y0:y1, x0:x1].reshape(-1, 3)
            ca = a[y0:y1, x0:x1].reshape(-1, 3)
            if cb.size == 0:
                problems.append(f"{fa['name']}: empty content box"); continue
            bgm = np.median(cb, axis=0)
            if np.any(np.abs(cb - bgm) > BG_TOL):
                problems.append(f"{fa['name']}: glyph pixels remain in B")
            if not np.any(np.abs(ca - bgm) > BG_TOL):
                problems.append(f"{fa['name']}: no visible glyphs in A (nothing to suppress)")
        diff = np.any(a != b, axis=2)
        outside = int((diff & ~content_mask).sum())
        if outside:
            problems.append(f'{outside} A/B differing px outside the content boxes')
        return problems

    def measure_colour(self, cap, i):
        fa = cap['fa'][i]
        a, b, dsf = cap['a'], cap['b'], cap['dsf']
        x0, y0, x1, y1 = self.box(fa['content'], dsf, a.shape)
        ca = a[y0:y1, x0:x1].astype(float); cb = b[y0:y1, x0:x1].astype(float)
        bgpx = cb.reshape(-1, 3)
        bgm = np.median(bgpx, axis=0)
        q1, q3 = np.percentile(bgpx, 25, axis=0), np.percentile(bgpx, 75, axis=0)
        bg_iqr = (q3 - q1).tolist()
        bg_comp = fa['bg'][:3]
        cc = parse_rgba(fa['phColor'])
        C = np.array(over(cc, bg_comp + [1]) if cc else [0, 0, 0], float)
        glyph = np.any(ca != cb, axis=2)
        interior = glyph.copy()
        interior[0, :] = interior[-1, :] = False
        interior[:, 0] = interior[:, -1] = False
        for dy in (-1, 0, 1):
            for dx in (-1, 0, 1):
                if dy == 0 and dx == 0:
                    continue
                interior &= np.roll(np.roll(glyph, dy, axis=0), dx, axis=1)
        D = C - bgm
        dd = float(D @ D)
        rej = {'not_interior': int((glyph & ~interior).sum()), 'k_lt_0': 0, 'k_gt_1': 0, 'k_lt_0_9': 0, 'd_gt_6': 0}
        valid = []
        for P in ca[interior]:
            v = P - bgm
            k = float(v @ D) / dd if dd > 0 else -1.0
            if k < 0:
                rej['k_lt_0'] += 1; continue
            if k > 1:
                rej['k_gt_1'] += 1; continue
            if k < K_FULL:
                rej['k_lt_0_9'] += 1; continue
            d = float(np.linalg.norm(v - k * D))
            if d > LINE_TOL:
                rej['d_gt_6'] += 1; continue
            valid.append(P)
        res = {'field': fa['name'], 'dsf': dsf, 'computed_colour': hexc(C), 'computed_raw': fa['phColor'],
               'bg_measured': hexc(bgm), 'bg_measured_iqr': bg_iqr, 'bg_computed': hexc(bg_comp),
               'glyph_px': int(glyph.sum()), 'interior_px': int(interior.sum()), 'rejected': rej, 'valid_px': len(valid)}
        if len(valid) >= MIN_VALID:
            V = np.array(valid)
            fg = np.median(V, axis=0)
            res['fg_measured'] = hexc(fg)
            res['fg_iqr'] = (np.percentile(V, 75, axis=0) - np.percentile(V, 25, axis=0)).tolist()
            res['consistency_delta'] = np.abs(fg - C).max().round(1).item()
            res['consistent'] = bool(np.abs(fg - C).max() <= CONSIST_TOL)
            r1, r2, r3 = ratio(fg, bgm), ratio(C, bgm), ratio(C, bg_comp)
            res['ratios'] = {'measured_fg_vs_measured_bg': round(r1, 2), 'computed_vs_measured_bg': round(r2, 2),
                             'computed_vs_computed_bg': round(r3, 2)}
            res['conservative_ratio'] = round(min(r1, r2, r3), 2)
        res['bg_uniform'] = bool(max(bg_iqr) <= BG_TOL)
        return res

    def print_check(self, browser):
        cases = [(p, v) for p in ('index.html', 'login.html') for v in VIEWPORTS]
        cases += [(BOUNDARY_PAGE, v) for v in BOUNDARY_VIEWPORTS]
        for page, (w, h) in cases:
            if True:
                tag = f"{page.split('.')[0]}-{w}"
                caps = {m: self.capture_ab(browser, m, page, w, h, 1, f'{tag}-{m}') for m in ('new', 'dark')}
                entry = {'case': tag, 'fields': len(caps['dark']['fa'])}
                probs = {m: self.suppression_checks(caps[m]) for m in caps}
                entry['suppression_problems'] = probs
                A_l, A_d = caps['new']['a'], caps['dark']['a']
                if A_l.shape != A_d.shape:
                    entry['error'] = 'light/dark print sizes differ'
                    self.failures.append(f'print {tag}: page size differs'); self.report['print'].append(entry); continue
                geo = [f['rect'] for f in caps['new']['fa']] == [f['rect'] for f in caps['dark']['fa']]
                entry['field_geometry_identical'] = geo
                if not geo:
                    self.failures.append(f'print {tag}: field geometry differs between themes')
                if not probs['new'] and not probs['dark']:
                    entry['method'] = 'glyph-mask'
                    mask = np.zeros(A_l.shape[:2], bool)
                    content = np.zeros(A_l.shape[:2], bool)
                    for m in caps:
                        mask |= np.any(caps[m]['a'] != caps[m]['b'], axis=2)
                    for f in caps['dark']['fa']:
                        x0, y0, x1, y1 = self.box(f['content'], 1, A_l.shape)
                        content[y0:y1, x0:x1] = True
                    grown = mask.copy()
                    for dy in (-1, 0, 1):
                        for dx in (-1, 0, 1):
                            grown |= np.roll(np.roll(mask, dy, axis=0), dx, axis=1)
                    grown &= content
                    diff = np.any(A_l != A_d, axis=2)
                    entry['mask_px'] = int(grown.sum())
                    entry['mask_pct'] = round(100.0 * grown.sum() / grown.size, 4)
                    entry['outside_mask_differing_px'] = int((diff & ~grown).sum())
                    entry['inside_mask_differing_px'] = int((diff & grown).sum())
                    if entry['outside_mask_differing_px']:
                        self.failures.append(f'print {tag}: {entry["outside_mask_differing_px"]} px differ outside the glyph mask')
                else:
                    entry['method'] = 'region-fallback'
                    diff = np.any(A_l != A_d, axis=2)
                    fields_mask = np.zeros(A_l.shape[:2], bool)
                    regions = []
                    for f in caps['dark']['fa']:
                        bx = self.box(f['rect'], 1, A_l.shape); pd = self.box(f['padding'], 1, A_l.shape)
                        ct = self.box(f['content'], 1, A_l.shape)
                        el = np.zeros(A_l.shape[:2], bool); el[bx[1]:bx[3], bx[0]:bx[2]] = True
                        padm = np.zeros_like(el); padm[pd[1]:pd[3], pd[0]:pd[2]] = True
                        ctm = np.zeros_like(el); ctm[ct[1]:ct[3], ct[0]:ct[2]] = True
                        bgc = np.median(A_l[ct[1]:ct[3], ct[0]:ct[2]].reshape(-1, 3), axis=0)
                        notbg = np.zeros_like(el)
                        for img in (A_l, A_d):
                            bgi = np.median(img[ct[1]:ct[3], ct[0]:ct[2]].reshape(-1, 3), axis=0)
                            notbg |= np.any(np.abs(img - bgi) > BG_TOL, axis=2)
                        glyph = ctm & notbg
                        r = {'field': f['name'], 'glyph_px': int((diff & glyph).sum()),
                             'field_background_px': int((diff & padm & ~notbg).sum()),
                             'field_border_px': int((diff & el & ~padm).sum()),
                             'remaining_element_px': int((diff & padm & notbg & ~glyph).sum())}
                        fields_mask |= el
                        regions.append(r)
                        for kname in ('field_background_px', 'field_border_px', 'remaining_element_px'):
                            if r[kname]:
                                self.failures.append(f'print {tag} {f["name"]}: {kname}={r[kname]}')
                    entry['regions'] = regions
                    entry['rest_of_page_px'] = int((diff & ~fields_mask).sum())
                    if entry['rest_of_page_px']:
                        self.failures.append(f'print {tag}: rest of page {entry["rest_of_page_px"]} px differ')
                self.report['print'].append(entry)
                # placeholder colour measurement (dark = requirement; light = reference)
                for m in ('dark', 'new'):
                    cap = caps[m]
                    if probs[m]:
                        for f in cap['fa']:
                            self.report['placeholder'].append({'theme': 'dark' if m == 'dark' else 'light', 'case': tag,
                                                               'field': f['name'], 'status': 'NOT MEASURABLE - MANUAL REVIEW REQUIRED',
                                                               'reason': 'suppression rejected: ' + '; '.join(probs[m])})
                            if m == 'dark':
                                self.incomplete = True
                        continue
                    cap2 = None
                    for i in range(len(cap['fa'])):
                        res = self.measure_colour(cap, i)
                        if res['valid_px'] < MIN_VALID:
                            if cap2 is None:
                                cap2 = self.capture_ab(browser, m, page, w, h, 2, f'{tag}-{m}-dsf2')
                            if not self.suppression_checks(cap2) and len(cap2['fa']) == len(cap['fa']):
                                res2 = self.measure_colour(cap2, i)
                                res2['dsf1_valid_px'] = res['valid_px']
                                res = res2
                        theme = 'dark' if m == 'dark' else 'light'
                        res |= {'theme': theme, 'case': tag}
                        if res['valid_px'] < MIN_VALID or 'conservative_ratio' not in res:
                            res['status'] = 'NOT MEASURABLE - MANUAL REVIEW REQUIRED'
                            cc = parse_rgba(res.get('computed_raw'))
                            if cc and res.get('bg_measured'):
                                bgl = [int(res['bg_measured'][j:j + 2], 16) for j in (1, 3, 5)]
                                res['informational_computed_only_ratio'] = round(ratio(over(cc, bgl), bgl), 2)
                                res['informational_label'] = 'computed colour only - rendered foreground not measured'
                            if theme == 'dark':
                                self.incomplete = True
                        elif res['conservative_ratio'] >= MIN_RATIO:
                            res['status'] = 'MEASURED - PASS'
                        else:
                            res['status'] = 'MEASURED - FAIL'
                            if theme == 'dark':
                                self.failures.append(f'placeholder contrast {tag} {res["field"]}: {res["conservative_ratio"]}')
                        if theme == 'light' and res['status'] == 'MEASURED - FAIL':
                            res['note'] = 'light theme: reference only, no requirement (frozen light theme)'
                        self.report['placeholder'].append(res)

    def boundary_check(self, browser):
        """Regression for the 760/761 px edge of `@media print and (max-width:760px)` (dark theme, global search)."""
        for w, h in BOUNDARY_VIEWPORTS:
            exp = BOUNDARY_EXPECT[w]
            tag = f'boundary-{w}'
            entry = {'width': w, 'expected': exp}
            fail = []
            vals = {}
            for mode, media in (('dark', 'print'), ('dark', 'screen'), ('new', 'print')):
                ctx, pg = self.open(browser, mode, BOUNDARY_PAGE, w, h, media=media)
                vals[f'{mode}-{media}'] = pg.evaluate(BOUNDARY_JS, BOUNDARY_SEL)
                ctx.close()
            entry['computed'] = vals
            dp, ds = vals['dark-print'], vals['dark-screen']
            if dp is None or ds is None:
                self.failures.append(f'{tag}: {BOUNDARY_SEL} not found'); self.report['boundary'].append(entry); continue
            ph = hexc(parse_rgba(dp['ph'])[:3])
            tb = hexc(parse_rgba(dp['topbar'])[:3])
            entry['dark_print'] = {'placeholder': ph, 'muted': dp['muted'].upper(), 'topbar': tb}
            if ph != exp['placeholder']:
                fail.append(f"dark print placeholder {ph} != {exp['placeholder']}")
            if dp['muted'].upper() != exp['muted']:
                fail.append(f"dark print --muted {dp['muted']} != {exp['muted']}")
            if tb != exp['topbar']:
                fail.append(f"dark print top bar {tb} != {exp['topbar']}")
            sph = hexc(parse_rgba(ds['ph'])[:3])
            entry['dark_screen_placeholder'] = sph
            if sph != BOUNDARY_SCREEN_PLACEHOLDER:
                fail.append(f'dark screen placeholder {sph} != {BOUNDARY_SCREEN_PLACEHOLDER} (screen affected)')
            # rendered pixels: glyph-mask measurement of the same field
            cap = self.capture_ab(browser, 'dark', BOUNDARY_PAGE, w, h, 1, f'{tag}-dark')
            probs = self.suppression_checks(cap)
            idx = next((i for i, f in enumerate(cap['fa'])
                        if all(abs(a - b) <= 0.5 for a, b in zip(f['rect'], dp['rect']))), None)
            if probs or idx is None:
                fail.append('rendered measurement not possible: ' + ('; '.join(probs) if probs else 'field not matched'))
                self.incomplete = True
            else:
                res = self.measure_colour(cap, idx)
                if res['valid_px'] < MIN_VALID:
                    cap2 = self.capture_ab(browser, 'dark', BOUNDARY_PAGE, w, h, 2, f'{tag}-dark-dsf2')
                    if not self.suppression_checks(cap2):
                        res = self.measure_colour(cap2, idx)
                entry['rendered'] = res
                if 'conservative_ratio' not in res:
                    fail.append(f"rendered: only {res['valid_px']} valid px"); self.incomplete = True
                else:
                    if not res['consistent']:
                        fail.append(f"rendered {res.get('fg_measured')} inconsistent with computed {res['computed_colour']}")
                    if res['bg_measured'] != exp['topbar'] or res['bg_computed'] != exp['topbar']:
                        fail.append(f"background {res['bg_measured']}/{res['bg_computed']} != {exp['topbar']}")
                    if res['ratios']['computed_vs_computed_bg'] != exp['ratio']:
                        fail.append(f"computed ratio {res['ratios']['computed_vs_computed_bg']} != {exp['ratio']}")
                    if res['conservative_ratio'] < MIN_RATIO:
                        fail.append(f"conservative ratio {res['conservative_ratio']} < {MIN_RATIO}")
            entry['result'] = 'PASS' if not fail else 'FAIL'
            entry['problems'] = fail
            self.failures += [f'{tag}: {p}' for p in fail]
            self.report['boundary'].append(entry)

    # ---------- main
    def run(self):
        with sync_playwright() as p:
            browser = p.chromium.launch(args=CHROMIUM_ARGS)
            self.report['chromium_args'] = CHROMIUM_ARGS
            self.report['chromium'] = browser.version
            self.light(browser)
            if self.only != 'light':
                self.dark(browser)
                self.paper(browser)
                self.screen_print_group(browser)
                self.print_check(browser)
                self.boundary_check(browser)
            browser.close()
        dark_ph = [r for r in self.report['placeholder'] if r.get('theme') == 'dark']
        if self.only != 'light':
            if any(r['status'] == 'MEASURED - FAIL' for r in dark_ph):
                crit = 'FAIL'
            elif dark_ph and all(r['status'] == 'MEASURED - PASS' for r in dark_ph):
                crit = 'PASS'
            else:
                crit = 'INCOMPLETE - MANUAL REVIEW REQUIRED'
                self.incomplete = True
            self.report['placeholder_criterion_8b2'] = crit
        self.report['failures'] = self.failures
        with open(os.path.join(self.out, 'report.json'), 'w', encoding='utf-8') as f:
            json.dump(self.report, f, indent=1, default=str)
        self.write_md()
        return 1 if self.failures else (3 if self.incomplete else 0)

    def write_md(self):
        r = self.report
        L = ['# DM-2 evidence report', '', f"Chromium {r.get('chromium')}; viewports asserted: {len(r['viewport_asserted'])} captures, all matched.", '',
             '## Light theme: reference vs current app.css', '', '| Case | Size | Differing px |', '|---|---|---|']
        L += [f"| {x['case']} | {x['size'][0]}x{x['size'][1]} | {x['differing_px']} |" for x in r['light']]
        if self.only != 'light':
            L += ['', '## Contrast audit (real cascade)', '', '| Theme | Category | Checks | Lowest | Below minimum |', '|---|---|---|---|---|']
            L += [f"| {x['theme']} | {x['category']} | {x['checks']} | {x['min']:.2f} | {x['below']} |" for x in r['dark_audit']]
            L += ['', '## Document previews (light vs dark)', '', '| Width | Root | Full box px | Inset 14 px |', '|---|---|---|---|']
            L += [f"| {x['w']} | {x['root']} | {x.get('full_box_px')} | {x.get('inset_px')} |" for x in r['paper']]
            L += ['', '## Dark screen with vs without the print group', '', '| Case | Differing px |', '|---|---|']
            L += [f"| {x['case']} | {x['differing_px']} |" for x in r['screen_print_group']]
            L += ['', '## Print emulation: dark vs light', '', '| Case | Fields | Method | Mask px | Outside mask px | Inside mask px |', '|---|---|---|---|---|---|']
            L += [f"| {x['case']} | {x['fields']} | {x.get('method')} | {x.get('mask_px', '-')} | {x.get('outside_mask_differing_px', '-')} | {x.get('inside_mask_differing_px', '-')} |" for x in r['print']]
            L += ['', f"## Placeholder contrast (criterion 8b2): **{r.get('placeholder_criterion_8b2')}**", '',
                  '| Theme | Case | Field | Status | Computed | Measured fg | Valid px | Measured bg | Conservative ratio |', '|---|---|---|---|---|---|---|---|---|']
            L += [f"| {x['theme']} | {x['case']} | {x['field']} | {x['status']} | {x.get('computed_colour', '-')} | {x.get('fg_measured', '-')} | {x.get('valid_px', '-')} (DSF {x.get('dsf', '-')}) | {x.get('bg_measured', '-')} | {x.get('conservative_ratio', '-')} |" for x in r['placeholder']]
        if self.only != 'light':
            L += ['', '## Boundary regression 760/761 px (dark print, global search placeholder)', '',
                  '| Width | Computed placeholder | Rendered fg | Valid px | Background (measured / computed) | Computed ratio | Conservative ratio | Dark screen placeholder | Result |',
                  '|---|---|---|---|---|---|---|---|---|']
            for x in r['boundary']:
                rd = x.get('rendered', {})
                L.append(f"| {x['width']} | {x.get('dark_print', {}).get('placeholder', '-')} | {rd.get('fg_measured', '-')} | {rd.get('valid_px', '-')} (DSF {rd.get('dsf', '-')}) | {rd.get('bg_measured', '-')} / {rd.get('bg_computed', '-')} | {rd.get('ratios', {}).get('computed_vs_computed_bg', '-')} | {rd.get('conservative_ratio', '-')} | {x.get('dark_screen_placeholder', '-')} | {x['result']} |")
        L += ['', '## Failures', ''] + ([f'- {f}' for f in self.failures] or ['none'])
        with open(os.path.join(self.out, 'report.md'), 'w', encoding='utf-8') as f:
            f.write('\n'.join(L) + '\n')
        print('\n'.join(L))


def main():
    args = [a for a in sys.argv[1:] if not a.startswith('--')]
    opts = dict(a[2:].split('=', 1) for a in sys.argv[1:] if a.startswith('--') and '=' in a)
    if len(args) != 2:
        print(__doc__)
        return 2
    os.makedirs(args[1], exist_ok=True)
    return Run(args[0], args[1], opts.get('only', '')).run()


if __name__ == '__main__':
    sys.exit(main())
