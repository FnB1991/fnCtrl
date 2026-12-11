#!/usr/bin/env python3
"""Session / cookie probes on the audit harness."""
import re, sys, subprocess, requests, urllib3
urllib3.disable_warnings()
BASE = 'https://fnctrl.local'
PW = 'Audit-Pass-2026!'
CK = '__Host-fnc'

def new():
    s = requests.Session(); s.verify = False; s.trust_env = False
    return s

def login(s, user):
    r = s.get(BASE + '/login.php')
    tok = re.search(r'name="_csrf" value="([^"]+)"', r.text).group(1)
    return s.post(BASE + '/login.php', data={'_csrf': tok, 'login': user, 'password': PW}, allow_redirects=False)

def status_with_cookie(sid, path='/index.php?p=dashboard'):
    s = new(); s.cookies.set(CK, sid, domain='fnctrl.local', path='/')
    r = s.get(BASE + path, allow_redirects=False)
    return r.status_code, r.headers.get('Location', '')

print('== 1. Cookie attributes (raw Set-Cookie of login.php and of a successful login)')
s = new(); r = s.get(BASE + '/login.php')
print('  login.php GET  :', r.headers.get('Set-Cookie'))
pre = s.cookies.get(CK)
r = login(s, 'op1')
print('  login POST     :', r.headers.get('Set-Cookie'))
post = s.cookies.get(CK)
print(f'  pre-login id = {pre[:6]}… post-login id = {post[:6]}… changed={pre != post}')
print('  id length/charset:', len(post), 'chars,', 'charset', ''.join(sorted(set(re.sub(r"[a-z0-9]", "", post)))) or '[a-z0-9 only]')

print('== 2. Fixation: attacker-chosen id planted before login')
s = new(); s.cookies.set(CK, 'attackerchosen0123456789abcdef', domain='fnctrl.local', path='/')
r = s.get(BASE + '/login.php')
print('  server answer to unknown planted id: Set-Cookie =', r.headers.get('Set-Cookie'))
print('  planted id still in jar after GET? ', s.cookies.get(CK) == 'attackerchosen0123456789abcdef')
# variant: attacker obtains a VALID anonymous id and plants it in the victim's browser
a = new(); a.get(BASE + '/login.php'); valid_anon = a.cookies.get(CK)
v = new(); v.cookies.set(CK, valid_anon, domain='fnctrl.local', path='/')
login(v, 'op1')
print(f'  valid anonymous id planted, victim logs in: victim id changed = {v.cookies.get(CK) != valid_anon}')
print('  attacker replays planted id ->', status_with_cookie(valid_anon))

print('== 3. Logout invalidates server-side (old id replayed after logout)')
s = new(); login(s, 'op1'); sid = s.cookies.get(CK)
print('  before logout, replay id ->', status_with_cookie(sid))
tok = s.get(BASE + '/index.php?p=csrf-token').json()['token']
r = s.post(BASE + '/logout.php', data={'_csrf': tok}, allow_redirects=False)
print('  logout POST ->', r.status_code, r.headers.get('Location'), '| Set-Cookie:', r.headers.get('Set-Cookie'))
print('  after logout, replay old id ->', status_with_cookie(sid))
n = subprocess.run(['sudo', 'mariadb', 'fnctrl', '-N', '-e', "SELECT COUNT(*) FROM user_sessions WHERE session_hash=SHA2('%s',256)" % sid], capture_output=True, text=True).stdout.strip()
print('  user_sessions rows for old id (SHA2 guess of hash format):', n)

print('== 4. Logout via GET / cross-site (no token)')
s = new(); login(s, 'op1'); sid = s.cookies.get(CK)
r = s.get(BASE + '/logout.php', allow_redirects=False); print('  GET logout.php ->', r.status_code)
r = s.post(BASE + '/logout.php', data={}, allow_redirects=False); print('  POST logout.php without token ->', r.status_code)
print('  session still valid ->', status_with_cookie(sid))

print('== 5. Server-side revocation when an admin deactivates the user / issues a temporary password')
s = new(); login(s, 'op1'); sid = s.cookies.get(CK)
subprocess.run(['sudo', 'mariadb', 'fnctrl', '-e', "DELETE FROM user_sessions WHERE user_id=(SELECT id FROM users WHERE login='op1')"])
print('  after DELETE FROM user_sessions (what deactivate/temporary-password do, app/actions/users.php:118-119, 198) ->', status_with_cookie(sid))

print('== 6. Idle timeout enforced server-side (session_idle_minutes)')
s = new(); login(s, 'op1'); sid = s.cookies.get(CK)
# age the PHP session file: rewrite last_activity in the session file
path = f'/var/lib/php/sessions/sess_{sid}'
data = subprocess.run(['sudo', 'cat', path], capture_output=True, text=True).stdout
aged = re.sub(r'last_activity\|i:(\d+);', lambda m: f'last_activity|i:{int(m.group(1)) - 3700};', data)
subprocess.run(['sudo', 'tee', path], input=aged, capture_output=True, text=True)
print('  last_activity moved back 3700 s (> 60 min default) ->', status_with_cookie(sid))
