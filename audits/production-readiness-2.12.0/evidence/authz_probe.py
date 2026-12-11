#!/usr/bin/env python3
"""Authorization probe for the fnCtrl audit harness (https://fnctrl.local).
Logs in as each persona, requests every route/endpoint/action, classifies the answer.
Output: JSON lines + a markdown table on stdout."""
import json, re, sys, urllib3, requests
urllib3.disable_warnings()
BASE = 'https://fnctrl.local'
PW = 'Audit-Pass-2026!'
PERSONAS = ['anon', 'view1', 'mgr1', 'op1', 'admin']
SH = 'NL2612-0002'
DENY_TXT = 'You do not have permission for this action.'

def session_for(login):
    s = requests.Session(); s.verify = False; s.trust_env = False
    if login == 'anon':
        s.get(BASE + '/login.php')
        return s
    r = s.get(BASE + '/login.php')
    tok = re.search(r'name="_csrf" value="([^"]+)"', r.text).group(1)
    r = s.post(BASE + '/login.php', data={'_csrf': tok, 'login': login, 'password': PW}, allow_redirects=False)
    assert r.status_code == 302 and 'index.php' in r.headers.get('Location', ''), (login, r.status_code, r.headers)
    return s

def csrf(s):
    r = s.get(BASE + '/index.php?p=csrf-token', allow_redirects=False)
    try:
        return r.json()['token']
    except Exception:
        # anonymous: take the login page token (a real token of the anonymous session)
        r = s.get(BASE + '/login.php')
        m = re.search(r'name="_csrf" value="([^"]+)"', r.text)
        return m.group(1) if m else ''

def classify(r):
    loc = r.headers.get('Location', '')
    body = r.text if 'text' in r.headers.get('Content-Type', '') or 'json' in r.headers.get('Content-Type', '') else ''
    if r.status_code in (301, 302, 303):
        if 'login.php' in loc:
            return 'LOGIN'
        return 'REDIR->' + re.sub(r'^https://fnctrl\.local/', '', loc)[:60]
    if r.status_code == 403:
        if 'licence' in body.lower() or 'license' in body.lower() and DENY_TXT not in body:
            return '403-LICENCE'
        return 'DENY-403'
    if r.status_code == 401:
        return 'DENY-401'
    if r.status_code == 419:
        return 'CSRF-419'
    if r.status_code == 200 and DENY_TXT in body and '<div class="alert error">' + DENY_TXT in body:
        return 'DENY-200'
    ct = r.headers.get('Content-Type', '').split(';')[0]
    return f'{r.status_code} {ct}'

GET_ROUTES = [
    # (label, query)
    ('dashboard', 'p=dashboard'), ('setup', 'p=setup'), ('references', 'p=references'), ('license', 'p=license'),
    ('email-settings', 'p=email-settings'), ('api-settings', 'p=api-settings'), ('incoming-orders', 'p=incoming-orders'),
    ('shipment-templates', 'p=shipment-templates'), ('new', 'p=new'), ('new&edit', f'p=new&edit={SH}'),
    ('shipments', 'p=shipments'), ('shipments&export', 'p=shipments&export=csv'), ('view(alias)', 'p=view'),
    ('detail', f'p=detail&sh={SH}'), ('loading', 'p=loading'), ('loading-scan', f'p=loading-scan&sh={SH}'),
    ('print-docs', f'p=print-docs&sh={SH}'), ('customers', 'p=customers'), ('customers&export', 'p=customers&export=csv'),
    ('customers-review', 'p=customers-review'), ('carriers', 'p=carriers'), ('carriers&export', 'p=carriers&export=csv'),
    ('users', 'p=users'), ('settings', 'p=settings'), ('history', 'p=history'), ('reports', 'p=reports'),
    ('reports&export', 'p=reports&export=csv'), ('password', 'p=password'), ('update-database', 'p=update-database'),
    ('system-update', 'p=system-update'), ('integrity', 'p=integrity'), ('system-health', 'p=system-health'),
    ('page-setup', 'p=page-setup'), ('changelog', 'p=changelog'), ('search', f'p=search&q={SH}'),
    ('unknown-route', 'p=does-not-exist'),
    # endpoints (GET)
    ('label-test', 'p=label-test'), ('user-dialog', 'p=user-dialog&id=2'), ('session-status', 'p=session-status'),
    ('country-iso', 'p=country-iso&country=NL'), ('loading-data', 'p=loading-data'), ('csrf-token', 'p=csrf-token'),
    ('print-cmr', f'p=print-cmr&sh={SH}'), ('print-labels', f'p=print-labels&sh={SH}'), ('both', f'p=both&sh={SH}'),
    ('pdf-cmr', f'p=pdf-cmr&sh={SH}'), ('pdf-cmr-multi', f'p=pdf-cmr-multi&sh={SH},NL2612-0001'),
    ('shipment-file', 'p=shipment-file&id=1'), ('pod-signature', 'p=pod-signature&id=1'), ('pdf-pod', 'p=pdf-pod&sh=NL2612-0001'),
    ('pdf-labels', f'p=pdf-labels&sh={SH}'), ('calibration', 'p=calibration'), ('pdf-label-test', 'p=pdf-label-test'),
    ('label-test-pdf', 'p=label-test-pdf'), ('api-customers', 'p=api-customers&q=Ex'),
    # GET on POST-only endpoints
    ('GET print-event', 'p=print-event'), ('GET keepalive', 'p=keepalive'), ('GET loading-scan-api', 'p=loading-scan-api'),
    ('GET download-backup', 'p=download-backup&file=x'),
]

# (label, query, data) — benign/invalid targets so allowed personas do not change data
POSTS = [
    ('print-event', 'p=print-event', {'sh': SH, 'kind': 'cmr', 'ajax': '1'}),
    ('keepalive', 'p=keepalive', {}),
    ('language-save', 'p=language-save', {'lang': 'xx'}),
    ('loading-scan-api', 'p=loading-scan-api', {'sh': 'NOPE-0000', 'code': 'x', 'client_event_id': 'audit-1', 'expected_user': '__none__'}),
    ('loading-scan-reset', 'p=loading-scan-reset', {'sh': 'NOPE-0000'}),
    ('loading-save', 'p=loading-save', {'sh': 'NOPE-0000', 'carrier_choice': ''}),
    ('loading-save-batch', 'p=loading-save-batch', {'sh[]': 'NOPE-0000', 'carrier_choice': ''}),
    ('customers-verify-batch', 'p=customers-verify-batch', {'after_id': '999999', 'limit': '1'}),
    ('pdf-cmr-multi POST', 'p=pdf-cmr-multi', {'sh': 'NOPE-0000'}),
    ('download-backup', 'p=download-backup', {'file': 'nope.sql.gz', 'confirm_password': 'x'}),
    ('api-customer-match', 'p=api-customer-match', {'company': 'x'}),
    ('api-customer-verify', 'p=api-customer-verify', {'company': ''}),
    # page actions
    ('detail:loaded', f'p=detail&sh=NOPE-0000', {'action': 'loaded'}),
    ('detail:cancel', f'p=detail&sh=NOPE-0000', {'action': 'cancel'}),
    ('detail:email_cmr', f'p=detail&sh=NOPE-0000', {'action': 'email_cmr'}),
    ('detail:add_loading_photos', f'p=detail&sh=NOPE-0000', {'action': 'add_loading_photos'}),
    ('detail:record_pod', f'p=detail&sh=NOPE-0000', {'action': 'record_pod'}),
    ('detail:save_template', f'p=detail&sh=NOPE-0000', {'action': 'save_template', 'template_name': ''}),
    ('detail:revert', f'p=detail&sh=NOPE-0000', {'action': 'revert'}),
    ('shipments:reprint', 'p=shipments', {'action': 'reprint', 'sh': 'NOPE-0000'}),
    ('shipments:cancel', 'p=shipments', {'action': 'cancel', 'sh': 'NOPE-0000'}),
    ('shipments:revert', 'p=shipments', {'action': 'revert', 'sh': 'NOPE-0000'}),
    ('shipments:loaded', 'p=shipments', {'action': 'loaded', 'sh': 'NOPE-0000'}),
    ('new (create)', 'p=new', {'submit_action': 'cmr'}),
    ('new&edit (correct)', 'p=new&edit=NOPE-0000', {'submit_action': 'cmr'}),
    ('incoming-orders:reject', 'p=incoming-orders', {'action': 'reject', 'id': '999999'}),
    ('shipment-templates:delete', 'p=shipment-templates', {'action': 'delete', 'id': '999999'}),
    ('customers:toggle', 'p=customers', {'action': 'toggle', 'id': '999999'}),
    ('customers:import_cancel', 'p=customers', {'action': 'import_cancel'}),
    ('customers-review:resolve', 'p=customers-review', {'action': 'resolve', 'id': '999999'}),
    ('customers-review:merge_confirm', 'p=customers-review', {'action': 'merge_confirm'}),
    ('carriers:toggle', 'p=carriers', {'action': 'toggle', 'id': '999999'}),
    ('reports:save_filter', 'p=reports', {'action': 'save_filter', 'name': ''}),
    ('reports:delete_filter', 'p=reports', {'action': 'delete_filter', 'id': '999999'}),
    ('users:add', 'p=users', {'action': 'add', 'login': '!', 'display_name': ''}),
    ('users:edit_user', 'p=users', {'action': 'edit_user', 'id': '999999'}),
    ('users:save_user_permissions', 'p=users', {'action': 'save_user_permissions', 'id': '999999'}),
    ('users:temporary_password', 'p=users', {'action': 'temporary_password', 'id': '999999'}),
    ('users:delete_user', 'p=users', {'action': 'delete_user', 'id': '999999'}),
    ('users:save_matrix', 'p=users', {'action': 'save_matrix', '__probe_no_matrix': '1'}),
    ('users:create_role', 'p=users', {'action': 'create_role', 'name_en': ''}),
    ('users:delete_role', 'p=users', {'action': 'delete_role', 'role_key': 'nope'}),
    ('users:unblock_ip', 'p=users', {'action': 'unblock_ip', 'ip': 'bad'}),
    ('settings (save)', 'p=settings', {'__probe': '1'}),
    ('email-settings:test', 'p=email-settings', {'action': 'test', 'to': ''}),
    ('api-settings:revoke_token', 'p=api-settings', {'action': 'revoke_token', 'id': '999999'}),
    ('license:check', 'p=license', {'action': 'check'}),
    ('page-setup (save)', 'p=page-setup', {'__probe': '1'}),
    ('setup:skip', 'p=setup', {'action': 'skip'}),
    ('references (save)', 'p=references', {'__probe': '1'}),
    ('update-database:migrate', 'p=update-database', {'action': 'migrate'}),
    ('update-database:backup', 'p=update-database', {'action': 'backup'}),
    ('system-update:rollback', 'p=system-update', {'action': 'rollback'}),
    ('system-update:manual_maintenance_toggle', 'p=system-update', {'action': 'manual_maintenance_toggle'}),
    ('password:totp_remove_all', 'p=password', {'action': 'totp_remove_all'}),
]
# actions not executed as admin (would overwrite harness state); denied personas still get them
ADMIN_SKIP = {'settings (save)', 'page-setup (save)', 'references (save)', 'setup:skip', 'update-database:backup',
              'system-update:rollback', 'system-update:manual_maintenance_toggle', 'users:save_matrix', 'update-database:migrate',
              'license:check', 'email-settings:test', 'password:totp_remove_all'}

def main():
    results = {}
    sessions = {p: session_for(p) for p in PERSONAS}
    for p in PERSONAS:
        s = sessions[p]
        for label, q in GET_ROUTES:
            r = s.get(f'{BASE}/index.php?{q}', allow_redirects=False)
            results.setdefault(('GET', label, q), {})[p] = classify(r)
        for label, q, data in POSTS:
            if p == 'admin' and label in ADMIN_SKIP:
                results.setdefault(('POST', label, q), {})[p] = 'NOT-RUN'
                continue
            d = dict(data); d['_csrf'] = csrf(s)
            r = s.post(f'{BASE}/index.php?{q}', data=d, allow_redirects=False, headers={'Accept': 'text/html'})
            results.setdefault(('POST', label, q), {})[p] = classify(r)
    out = []
    for (m, label, q), row in results.items():
        out.append({'method': m, 'route': label, 'query': q, **row})
    json.dump(out, sys.stdout, indent=1)

if __name__ == '__main__':
    main()
