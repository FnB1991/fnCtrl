from pathlib import Path
import socket, subprocess, time, urllib.request, urllib.error
ROOT=Path(__file__).resolve().parents[1]
with socket.socket() as sock:
    sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
server=subprocess.Popen(['php','-S',f'127.0.0.1:{port}','-t',str(ROOT)],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
try:
    for _ in range(40):
        try:
            urllib.request.urlopen(f'http://127.0.0.1:{port}/robots.txt',timeout=.2);break
        except Exception: time.sleep(.05)
    try:
        response=urllib.request.urlopen(f'http://127.0.0.1:{port}/bin/fncontrol-2fa-reset.php',timeout=2)
        status=response.status
    except urllib.error.HTTPError as e: status=e.code
    assert status==404, f'expected 404 outside CLI, got {status}'
    print('PASS CLI recovery endpoint refuses non-CLI SAPI before bootstrap')
finally:
    server.terminate();server.wait(timeout=3)
