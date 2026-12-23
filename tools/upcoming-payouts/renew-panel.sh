#!/bin/bash
set -euo pipefail
umask 077
store=$1
provider=$2
mode=$3
case "$store" in fiesta|terzioglu|vizyona) ;; *) exit 64;; esac
case "$provider" in
 ptt) session=omnigo-ptt-session@$store; task=omnigo-$store-ptt; account=omnigo-$store-ptt
      if [[ $store == fiesta ]]; then account=omnigo-ptt; fi ;;
 idefix) session=omnigo-idefix-session@$store; task=omnigo-idefix@$store; account=og-fin-$store ;;
 cicek) [[ $store == fiesta ]]; session=omnigo-cicek-session; task=omnigo-cicek; account=og-rpt-fiesta ;;
 *) exit 64 ;;
esac
[[ $(systemctl show "$session" -p User --value) == "$account" ]]
systemctl is-active --quiet "$task.timer"
systemctl is-active --quiet "$session"
if [[ $provider != idefix ]]; then
 pid=$(pgrep -x -u "$account" Xvfb)
 [[ $pid =~ ^[0-9]+$ ]]
 mapfile -d '' args < /proc/"$pid"/cmdline
 display=${args[1]}
 auth=${args[-1]}
 [[ $display =~ ^:[0-9]+$ && $auth =~ ^/tmp/xvfb-run\.[a-zA-Z0-9]+/Xauthority$ ]]
 run=(nsenter -t "$pid" -m -- runuser -u "$account" -- env DISPLAY="$display" XAUTHORITY="$auth")
 "${run[@]}" test -r "$auth"
else
 run=(runuser -u "$account" -- xvfb-run -a -s '-screen 0 1320x870x24 -nolisten tcp')
 test -d "/var/lib/$account/profile/Default"
fi
test -x /usr/bin/websockify
test -x /usr/bin/x11vnc
test -r /usr/share/novnc/vnc.html
if [[ $mode == check ]]; then echo OK; exit; fi
[[ $mode == renew ]]
if systemctl is-active --quiet omnigo-panel-renew; then exit 65; fi
[[ $(systemctl show "$task" -p ActiveState --value) == inactive ]]
[[ -z $(ss -H -ltn '( sport = :15901 or sport = :16080 )') ]]
# The interactive browser and the viewer run under the existing store account.
body=$(cat <<'VIEWER'
set -euo pipefail
cd "$HOME"
if [[ $1 == idefix ]]; then
 /usr/bin/google-chrome-stable --user-data-dir="$HOME/profile" --no-first-run --disable-sync --disable-background-mode --no-default-browser-check --disable-save-password-bubble --lang=tr --window-position=0,0 --window-size=1320,870 https://satici.idefix.com/finance/future-estimated-payments >/dev/null 2>&1 &
fi
websockify --web=/usr/share/novnc 127.0.0.1:16080 127.0.0.1:15901 >/dev/null 2>&1 &
ws=$!
sleep 1
kill -0 "$ws"
exec x11vnc -localhost -no6 -rfbport 15901 -passwdfile /run/omnigo-panel-renew/code -once -timeout 120 -noshared -dontdisconnect -nosel -noxdamage -quiet >/dev/null 2>&1
VIEWER
)
# systemd restores the schedule even if the workstation loses connectivity.
systemd-run --expand-environment=no --quiet --collect --unit=omnigo-panel-renew \
 -p RuntimeDirectory=omnigo-panel-renew -p RuntimeDirectoryMode=0711 \
 -p RuntimeMaxSec=600 -p TimeoutStopSec=20 -p LimitCORE=0 -p UMask=0077 \
 -p "ExecStopPost=/usr/bin/systemctl start $session.service $task.timer" \
 -p "ExecStopPost=/usr/bin/systemctl start --no-block $task.service" \
 /bin/bash -ec '
  systemctl stop "$1.timer"
  [[ $(systemctl show "$1" -p ActiveState --value) == inactive ]]
  if [[ $3 == idefix ]]; then systemctl stop "$2.service"; fi
  openssl rand -base64 6 >/run/omnigo-panel-renew/code
  chgrp "$4" /run/omnigo-panel-renew/code
  chmod 640 /run/omnigo-panel-renew/code
  shift 4
  exec "$@"
 ' bash "$task" "$session" "$provider" "$account" "${run[@]}" bash -c "$body" bash "$provider"
for i in {1..35}; do
 systemctl is-active --quiet omnigo-panel-renew || exit 66
 if curl --max-time 1 -sf http://127.0.0.1:16080/vnc.html >/dev/null && ss -H -ltn 'sport = :15901' | grep -q '127.0.0.1:15901'; then
  cat /run/omnigo-panel-renew/code
  exit
 fi
 sleep 1
done
exit 67
