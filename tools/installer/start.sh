#!/bin/sh
# fnCtrl installer panel: starts the panel on this computer only and opens it in the browser.
# Needs PHP 8.1 or newer (with the zip extension) and the OpenSSH client (ssh, scp).
cd "$(dirname "$0")" || exit 1
PORT="${PORT:-8090}"
FNCTRL_PANEL_STARTED="$(date +%s)"; export FNCTRL_PANEL_STARTED
command -v php >/dev/null 2>&1 || { echo "PHP is not installed (https://www.php.net/downloads)."; exit 1; }
command -v ssh >/dev/null 2>&1 || { echo "The OpenSSH client (ssh) is not installed."; exit 1; }
URL="http://127.0.0.1:$PORT/"
echo "fnCtrl Installer is running at $URL  (press Ctrl+C to stop)"
( sleep 1; if command -v open >/dev/null 2>&1; then open "$URL"; elif command -v xdg-open >/dev/null 2>&1; then xdg-open "$URL"; fi ) >/dev/null 2>&1 &
exec php -d upload_max_filesize=64M -d post_max_size=70M -d variables_order=EGPCS -S "127.0.0.1:$PORT" panel/index.php
