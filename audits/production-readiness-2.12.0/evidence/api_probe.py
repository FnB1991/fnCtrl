#!/usr/bin/env python3
"""API token isolation probe (IDOR across tokens) on the audit harness."""
import re, sys, json, html
sys.path.insert(0, '/home/claude/auditscripts')
from authz_probe import session_for, csrf, BASE
import requests

admin = session_for('admin')

def post(q, data):
    d = dict(data); d['_csrf'] = csrf(admin)
    return admin.post(f'{BASE}/index.php?{q}', data=d, allow_redirects=False)

post('p=api-settings', {'action': 'settings', 'api_enabled': '1', 'webhook_url': ''})
tokens = {}
for name, scopes in [('A-own', ['shipments:write', 'shipments:read']), ('B-own', ['shipments:write', 'shipments:read']),
                     ('C-readall', ['shipments:read', 'shipments:read-all']), ('D-readonly', ['shipments:read'])]:
    post('p=api-settings', {'action': 'create_token', 'token_name': name, 'token_scopes[]': scopes, 'token_expires': '0'})
    page = admin.get(f'{BASE}/index.php?p=api-settings').text
    m = re.search(r'(fnc_live_[A-Za-z0-9_\-]+)', page)
    tokens[name] = m.group(1) if m else None
print('tokens created:', {k: (v[:13] + '…') if v else None for k, v in tokens.items()})

import uuid
def api(tok, method, path, body=None):
    h = {'Authorization': f'Bearer {tok}', 'Content-Type': 'application/json', 'Idempotency-Key': str(uuid.uuid4())}
    r = requests.request(method, BASE + '/api/v1' + path, headers=h, data=json.dumps(body) if body is not None else None, verify=False, proxies={'https': None, 'http': None})
    try:
        j = r.json()
    except Exception:
        j = {'_raw': r.headers.get('Content-Type')}
    return r.status_code, j

order = {'external_ref': 'AUDIT-1', 'consignee': {'company': 'Audit GmbH', 'street': 'Hauptstrasse 1', 'postcode_city': '10115 Berlin', 'country_iso': 'DE'},
         'pallets': 1, 'cartons': 2, 'gross_weight_kg': 10, 'goods_description': 'Parts', 'references': [{'crn': 'CRN-AUDIT-1', 'po': 'PO-1'}]}
st, j = api(tokens['A-own'], 'POST', '/shipments', order)
print('A creates order:', st, {k: j.get(k) for k in ('id', 'status', 'code', 'errors')})
oid = str(j.get('id'))
for name in ['A-own', 'B-own', 'C-readall', 'D-readonly']:
    st, j = api(tokens[name], 'GET', '/shipments/' + oid)
    print(f'{name} GET /shipments/{oid}:', st, j.get('code') or j.get('status'))
for name in ['B-own', 'C-readall', 'D-readonly', 'A-own']:
    st, j = api(tokens[name], 'POST', f'/shipments/{oid}/cancel', {'reason': 'audit isolation test'})
    print(f'{name} POST /shipments/{oid}/cancel:', st, j.get('code') or j.get('status'))
for name in ['A-own', 'B-own', 'C-readall']:
    st, j = api(tokens[name], 'GET', '/shipments')
    items = j.get('items') if isinstance(j, dict) else None
    print(f'{name} GET /shipments (list):', st, 'count=', len(items) if isinstance(items, list) else j)
# a UI-created shipment (no api_inbound row) must not be visible through the API
st, j = api(tokens['C-readall'], 'GET', '/shipments/NL2612-0002')
print('C-readall GET UI-created NL2612-0002:', st, j.get('code'))
st, j = api('fnc_live_invalidtoken', 'GET', '/ping')
print('invalid token /ping:', st, j.get('code'))
st, j = api(tokens['D-readonly'], 'POST', '/shipments', order)
print('D-readonly POST /shipments:', st, j.get('code'))
r = requests.get(BASE + '/api/v1/ping', headers={'Authorization': f"Bearer {tokens['A-own']}"}, verify=False, proxies={'https': None})
print('ping response headers set-cookie:', r.headers.get('Set-Cookie'))
