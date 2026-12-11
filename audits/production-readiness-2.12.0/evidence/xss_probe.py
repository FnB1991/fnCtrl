#!/usr/bin/env python3
"""Stored-XSS probe: payload '"><img src=x onerror=alert(1)>' planted in DB fields (customer, shipment, carrier,
user display name, history) and in reflected GET parameters; every page is fetched as admin and searched for the raw
payload. A hit means the value reached the HTML unescaped."""
import sys, re
sys.path.insert(0, '/home/claude/auditscripts')
from authz_probe import session_for, BASE
RAW = '<img src=x onerror=alert(1)>'
s = session_for('admin')
pages = ['p=dashboard', 'p=shipments', 'p=shipments&q=XSS2', 'p=detail&sh=NL2612-0002', 'p=loading', 'p=customers', 'p=customers&q=XSS1',
         'p=carriers', 'p=users', 'p=history', 'p=history&sh=NL2612-0002', 'p=search&q=XSS', 'p=new&edit=NL2612-0002', 'p=print-docs&sh=NL2612-0002',
         'p=user-dialog&id=3', 'p=reports', 'p=customers-review', 'p=loading-scan&sh=NL2612-0002', 'p=loading-data', 'p=api-customers&q=XSS1',
         # reflected
         'p=shipments&q=' + '%22%3E%3Cimg%20src%3Dx%20onerror%3Dalert(1)%3E', 'p=customers&q=%22%3E%3Cimg%20src%3Dx%20onerror%3Dalert(1)%3E',
         'p=history&sh=%22%3E%3Cimg%20src%3Dx%20onerror%3Dalert(1)%3E', 'p=search&q=%22%3E%3Cimg%20src%3Dx%20onerror%3Dalert(1)%3E',
         'p=reports&from=%22%3E%3Cimg%20src%3Dx%20onerror%3Dalert(1)%3E', 'p=detail&sh=%22%3E%3Cimg%20src%3Dx%20onerror%3Dalert(1)%3E',
         'p=does-not-exist%22%3E%3Cimg%20src%3Dx%20onerror%3Dalert(1)%3E']
for q in pages:
    r = s.get(f'{BASE}/index.php?{q}', allow_redirects=True)
    ct = r.headers.get('Content-Type', '')
    hits = r.text.count(RAW)
    esc = r.text.count('&lt;img src=x onerror=alert(1)&gt;') + r.text.count('\\u003Cimg') + r.text.count('\\u003cimg')
    print(f'{q[:70]:70} {r.status_code} {ct[:24]:24} raw_hits={hits} escaped_hits={esc}')
r = s.get(BASE + '/login.php?next=%22%3E%3Cimg%20src%3Dx%20onerror%3Dalert(1)%3E')
print('login.php?next=<payload>', r.status_code, 'raw_hits=', r.text.count(RAW))
