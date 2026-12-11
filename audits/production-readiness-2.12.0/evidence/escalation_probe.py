#!/usr/bin/env python3
"""Targeted privilege-escalation probes (mgr1 = custom role with admin.users only; op1 = operator).
Each probe prints the HTTP result and the flash message shown on the next page."""
import re, sys, json, html
sys.path.insert(0, '/home/claude/auditscripts')
from authz_probe import session_for, csrf, BASE

def flash_after(s, r):
    loc = r.headers.get('Location')
    if not loc:
        return r.text[:200]
    page = s.get(loc if loc.startswith('http') else BASE + '/' + loc.lstrip('/'))
    m = re.findall(r'<div class="alert (ok|error|warn)[^"]*"[^>]*>(.*?)</div>', page.text, re.S)
    return ' | '.join(f'{t}:{html.unescape(re.sub("<[^>]+>", "", x)).strip()[:140]}' for t, x in m) or '(no flash)'

def post(s, q, data, accept='text/html'):
    d = dict(data); d['_csrf'] = csrf(s)
    return s.post(f'{BASE}/index.php?{q}', data=d, allow_redirects=False, headers={'Accept': accept})

def run():
    mgr = session_for('mgr1')
    probes = [
        ('mgr1 create_role (valid names)', 'p=users', {'action': 'create_role', 'name_en': 'Esc', 'name_pt': 'Esc', 'name_nl': 'Esc', 'copy_from': 'operator'}),
        ('mgr1 save_matrix (grant viewer admin.database)', 'p=users', {'action': 'save_matrix', 'matrix[viewer][]': ['dashboard.view', 'admin.database']}),
        ('mgr1 add user with role admin', 'p=users', {'action': 'add', 'login': 'esc-admin', 'display_name': 'Esc', 'role': 'admin', 'password': 'Esc-Pass-2026!xyz', 'language': 'en'}),
        ('mgr1 add user with role usermgr (holds admin.users)', 'p=users', {'action': 'add', 'login': 'esc-mgr', 'display_name': 'Esc', 'role': 'usermgr', 'password': 'Esc-Pass-2026!xyz', 'language': 'en'}),
        ('mgr1 edit_user admin (id 1): rename', 'p=users', {'action': 'edit_user', 'id': '1', 'login': 'admin', 'display_name': 'Pwned', 'language': 'en'}),
        ('mgr1 edit_user self (id 5) with role=admin', 'p=users', {'action': 'edit_user', 'id': '5', 'login': 'mgr1', 'display_name': 'User Manager', 'language': 'en', 'role': 'admin'}),
        ('mgr1 edit_user op2 (id 3) role -> admin', 'p=users', {'action': 'edit_user', 'id': '3', 'login': 'op2', 'display_name': 'Operator Two', 'language': 'en', 'role': 'admin', 'active': '1'}),
        ('mgr1 save_user_permissions op2 (+admin.settings, +reports.export, +shipments.email)', 'p=users', {'action': 'save_user_permissions', 'id': '3', 'perms[]': ['admin.settings', 'reports.view', 'reports.export', 'shipments.email', 'shipments.print', 'shipments.view', 'dashboard.view']}),
        ('mgr1 save_user_permissions self (id 5)', 'p=users', {'action': 'save_user_permissions', 'id': '5', 'perms[]': ['admin.settings']}),
        ('mgr1 temporary_password admin (id 1)', 'p=users', {'action': 'temporary_password', 'id': '1'}),
        ('mgr1 delete_user admin (id 1)', 'p=users', {'action': 'delete_user', 'id': '1', 'confirm_login': 'admin'}),
        ('mgr1 unblock_ip', 'p=users', {'action': 'unblock_ip', 'ip': '127.0.0.1'}),
    ]
    for label, q, data in probes:
        r = post(mgr, q, data)
        print(f'{label}\n   HTTP {r.status_code} -> {flash_after(mgr, r)}')
    # temporary password of a non-admin target (design check: account takeover of op2 by the user manager)
    r = post(mgr, 'p=users', {'action': 'temporary_password', 'id': '3'}, accept='application/json')
    j = r.json() if 'json' in r.headers.get('Content-Type', '') else {}
    print(f"mgr1 temporary_password op2 (id 3)\n   HTTP {r.status_code} -> ok={j.get('ok')} password_returned={'yes' if j.get('password') else 'no'}")

if __name__ == '__main__':
    run()
