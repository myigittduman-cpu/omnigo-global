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
base=/opt/omnigo/panel-vault
key=/etc/credstore.encrypted/omnigo-$account.cred
runtime=omnigo-vault-$account
unit=$session.service.d
override=/etc/systemd/system/$unit/80-omnigo-vault.conf
candidate=/run/systemd/system/$unit/80-omnigo-vault.conf
control=/run/omnigo-panel-renew
start_reader(){
 systemctl stop "$session.service"
 cat >"$control/config" <<CONF
[Service]
RuntimeDirectory=$runtime
RuntimeDirectoryMode=0700
Environment=XDG_RUNTIME_DIR=/run/$runtime
LoadCredentialEncrypted=vault:$key
ExecStart=
ExecStart=/usr/bin/xvfb-run -a -s "-screen 0 1320x870x24 -nolisten tcp" $base/browser session $provider
CONF
 if [[ -e $override ]]; then
  cmp "$override" "$control/config"
 else
  [[ ! -e $candidate ]]
  install -Dm644 "$control/config" "$candidate"
  systemctl daemon-reload
 fi
 systemctl start "$session.service"
 home=$(getent passwd "$account"|cut -d: -f6)
 socket="$home/payout-reader.sock"
 if [[ $provider == ptt ]];then socket="$home/reader.sock";fi
 for i in {1..60}; do
  if [[ -S $socket && $socket -nt $control/config ]];then break;fi
  sleep 1
 done
 [[ -S $socket && $socket -nt $control/config ]]
 systemctl is-active --quiet "$session.service"
}
if [[ $mode == finish ]]; then
 # Avoid leaving the timer suspended if the connection is interrupted.
 systemctl stop omnigo-vault-viewer.service 2>/dev/null || true
 committed=0
 restore(){
  if [[ -f $candidate ]] && cmp -s "$candidate" "$control/config"; then
   if [[ $committed != 1 ]]; then systemctl stop "$session.service" || true; fi
   unlink "$candidate"
   systemctl daemon-reload
  fi
  systemctl start "$session.service" || true
  systemctl start "$task.timer"
  systemctl is-active --quiet "$session.service"
 }
 trap restore EXIT
 if [[ ! -f $control/completed ]]; then exit 0; fi
 # Test the new profile with the provider's normal seller and connection checks.
 systemctl stop "$task.timer"
 for i in {1..120};do
  [[ $(systemctl show "$task" -p ActiveState --value) != activating ]] && break
  sleep 1
 done
 [[ $(systemctl show "$task" -p ActiveState --value) =~ ^(inactive|failed)$ ]]
 if [[ $provider != cicek ]]; then start_reader; fi
 systemctl is-active --quiet "$session.service"
 if [[ $provider == cicek ]]; then
  cursor=$(journalctl -n 0 --show-cursor --no-pager | sed -n 's/^-- cursor: //p')
  [[ -n $cursor ]]
 fi
 systemctl start "$task.service"
 if [[ $provider == cicek ]]; then
  confirmed=0
  for attempt in {1..8}; do
   if journalctl -u "$task.service" --after-cursor="$cursor" -o cat --no-pager | grep -Ex 'received [0-9]+' >/dev/null; then
    confirmed=1
    break
   fi
   sleep 0.25
  done
  [[ $confirmed == 1 ]]
 fi
 [[ $(systemctl show "$task" -p Result --value) == success ]]
 if [[ ! -e $override ]];then install -Dm644 "$control/config" "$override"; fi
 committed=1
 exit 0
fi
if [[ $mode == open ]];then
 if [[ $provider == cicek || -f $override ]]; then
  systemctl stop "$task.timer"
  [[ $(systemctl show "$task" -p ActiveState --value) =~ ^(inactive|failed)$ ]]
  if [[ $provider != cicek ]]; then systemctl stop "$session.service"; fi
 fi
 openssl rand -base64 6 >"$control/code"
 chgrp "$account" "$control/code"
 chmod 640 "$control/code"
 if [[ $provider == cicek ]]; then
  # Keep the seller tab alive when its interactive viewer disconnects.
  if [[ ! -e $override || ! -s /run/$runtime/reader-display ]]; then
   start_reader
  else
   cp "$override" "$control/config"
   systemctl is-active --quiet "$session.service"
  fi
  systemd-run --unit=omnigo-vault-viewer --wait --quiet --collect \
   -p User="$account" -p Group="$account" -p RuntimeMaxSec=550 -p UMask=0077 \
   -p PrivateTmp=yes -p JoinsNamespaceOf="$session.service" -p BindsTo="$session.service" -p After="$session.service" \
   -p ProtectHome=yes -p ProtectSystem=strict -p NoNewPrivileges=yes -p LimitCORE=0 \
   -p ReadWritePaths="/run/$runtime" -p Environment="XDG_RUNTIME_DIR=/run/$runtime" "$base/browser" viewer cicek
  touch "$control/completed"
  exit 0
 fi
 systemd-run --unit=omnigo-vault-viewer --wait --quiet --collect \
  -p User="$account" -p Group="$account" -p RuntimeMaxSec=590 -p UMask=0077 \
  -p PrivateTmp=yes -p LimitCORE=0 -p ProtectHome=yes -p ProtectSystem=strict \
  -p ReadWritePaths="$(getent passwd "$account"|cut -d: -f6)" \
  -p RuntimeDirectory="$runtime" -p RuntimeDirectoryMode=0700 \
  -p Environment="XDG_RUNTIME_DIR=/run/$runtime" -p LoadCredentialEncrypted="vault:$key" \
  /usr/bin/xvfb-run -a -s '-screen 0 1320x870x24 -nolisten tcp' "$base/browser" login "$provider"
 touch "$control/completed"
 exit 0
fi
systemctl is-active --quiet "$task.timer"
systemctl is-active --quiet "$session"
test -s "$key"
test -x "$base/browser"
test -x /usr/bin/x11vnc
test -x /usr/bin/websockify
if [[ $mode == check ]];then echo OK;exit;fi
[[ $mode == renew && ! -e $control && ! -e $candidate ]]
[[ -z $(ss -H -ltn '( sport = :15901 or sport = :16080 )') ]]
systemd-run --quiet --collect --unit=omnigo-panel-renew \
 -p RuntimeDirectory=omnigo-panel-renew -p RuntimeDirectoryMode=0711 \
 -p RuntimeMaxSec=610 -p TimeoutStopSec=420 -p LimitCORE=0 -p UMask=0077 \
 -p "ExecStopPost=$base/manage $store $provider finish" "$base/manage" "$store" "$provider" open
for i in {1..80};do
 systemctl is-active --quiet omnigo-panel-renew || exit 66
 if curl --max-time 1 -sf http://127.0.0.1:16080/vnc.html >/dev/null && ss -H -ltn 'sport = :15901' |grep -q '127.0.0.1:15901';then
  cat "$control/code"
  exit
 fi
 sleep 1
done
exit 67
