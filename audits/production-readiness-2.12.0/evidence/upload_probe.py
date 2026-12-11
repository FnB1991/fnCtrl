#!/usr/bin/env python3
"""Upload probes (op1 adds loading photos to a Loaded/Pending shipment; admin uploads a logo; admin uploads an update ZIP)."""
import sys, re, html, subprocess
sys.path.insert(0, '/home/claude/auditscripts')
from authz_probe import session_for, csrf, BASE
def flash(s, r):
    loc = r.headers.get('Location')
    if not loc: return f'(no redirect, {r.status_code})'
    page = s.get(BASE + '/' + loc.lstrip('/')).text
    m = re.findall(r'<div class="alert (ok|error|warn)[^"]*"[^>]*>(.*?)</div>', page, re.S)
    return ' | '.join(f'{t}:{html.unescape(re.sub("<[^>]+>", "", x)).strip()[:120]}' for t, x in m) or '(no flash)'
subprocess.run(['sudo', 'mariadb', 'fnctrl', '-e', "UPDATE settings SET setting_value='1' WHERE setting_key='loading_photos_enabled'; INSERT IGNORE INTO settings(setting_key,setting_value) VALUES('loading_photos_enabled','1')"])
op = session_for('op1')
for label, fname, path, ctype in [('PHP source named .png', 'shell.png', '/tmp/evil.png', 'image/png'),
                                  ('GIF header + PHP named .php', 'shell.php', '/tmp/evil.php', 'image/gif'),
                                  ('real PNG + appended PHP named x.php', 'x.php', '/tmp/poly.png', 'image/png')]:
    r = op.post(f'{BASE}/index.php?p=detail&sh=NL2612-0001', data={'_csrf': csrf(op), 'action': 'add_loading_photos'},
                files={'loading_photos[]': (fname, open(path, 'rb'), ctype)}, allow_redirects=False)
    print(f'loading photo: {label:40} -> HTTP {r.status_code}: {flash(op, r)}')
print(subprocess.run(['sudo', 'mariadb', 'fnctrl', '-e', "SELECT id,sh,kind,file_path,mime FROM shipment_files ORDER BY id"], capture_output=True, text=True).stdout)
print(subprocess.run('sudo find /srv/fnctrl/storage/shipment-files -type f -newer /tmp/evil.png -printf "%p %m\\n"', shell=True, capture_output=True, text=True).stdout)
ad = session_for('admin')
r = ad.post(f'{BASE}/index.php?p=system-update', data={'_csrf': csrf(ad), 'action': 'upload'}, files={'update_zip': ('u.zip', open('/tmp/evil.php', 'rb'), 'application/zip')}, allow_redirects=False)
print('update upload (not a zip):', r.status_code, flash(ad, r))
