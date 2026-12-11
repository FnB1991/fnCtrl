#!/usr/bin/env python3
"""Does any GET route change the database? Logs in as admin FIRST, then CHECKSUM TABLE of every table, GET crawl of
every route, CHECKSUM again, and for changed tables the new rows (history) are printed."""
import sys, subprocess
sys.path.insert(0, '/home/claude/auditscripts')
from authz_probe import session_for, BASE, GET_ROUTES
def ck():
    t = subprocess.run(['sudo', 'mariadb', 'fnctrl', '-N', '-e', "SELECT GROUP_CONCAT(table_name) FROM information_schema.tables WHERE table_schema='fnctrl'"], capture_output=True, text=True).stdout.strip()
    out = subprocess.run(['sudo', 'mariadb', 'fnctrl', '-N', '-e', 'CHECKSUM TABLE ' + t.replace(',', ', ')], capture_output=True, text=True).stdout
    return dict(l.split('\t') for l in out.strip().splitlines())
s = session_for('admin')
s.get(BASE + '/index.php?p=dashboard')
maxh = subprocess.run(['sudo', 'mariadb', 'fnctrl', '-N', '-e', 'SELECT MAX(id) FROM history'], capture_output=True, text=True).stdout.strip()
a = ck()
for label, q in GET_ROUTES:
    s.get(f'{BASE}/index.php?{q}', allow_redirects=False)
for extra in ['/privacy.php', '/pod.php?sh=NL2612-0001&t=x', '/password-link.php', '/health.php', '/index.php?p=dashboard&lang=pt', '/index.php?p=dashboard&lang=en']:
    s.get(BASE + extra, allow_redirects=False)
b = ck()
changed = [k for k in a if a[k] != b.get(k)]
print('tables changed by the GET crawl:', changed or 'none')
print(subprocess.run(['sudo', 'mariadb', 'fnctrl', '-e', f'SELECT id,event_type,sh,details FROM history WHERE id>{maxh}'], capture_output=True, text=True).stdout)
