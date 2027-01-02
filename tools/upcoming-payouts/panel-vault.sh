#!/bin/bash
set -euo pipefail
umask 077
mode=$1
provider=$2
account=$(id -un)
[[ $(id -u) != 0 && $XDG_RUNTIME_DIR == /run/omnigo-vault-"$account" ]]
viewer_port=16080
vnc_port=15901
viewer_code=/run/omnigo-panel-renew/code
standalone=0
case "$account:$provider" in
 omnigo-ptt:ptt|omnigo-vizyona-ptt:ptt|omnigo-terzioglu-ptt:ptt) url=https://merchant.pttavm.com/; worker=ptt-session ;;
 og-fin-fiesta:idefix|og-fin-terzioglu:idefix|og-fin-vizyona:idefix) url=https://satici.idefix.com/finance/future-estimated-payments; worker=payout-session ;;
 og-rpt-fiesta:cicek) url=https://seller.ciceksepeti.com/finansal-bilgiler/hakedis-raporlari; worker=payout-session ;;
 og-pay-vizyona-n11:n11) url=https://so.n11.com/settlement/futureSettlement; standalone=1 ;;
 og-pay-vizyona-koctas:koctas) url=https://satisortagim.koctas.com.tr/pazaryerisatici/odeme-ve-finans/odemeler/gelecek-odemelerim; standalone=1 ;;
 *) exit 64 ;;
esac
[[ $HOME == "$(getent passwd "$account" | cut -d: -f6)" ]]
[[ $(stat -c '%a:%U' "$XDG_RUNTIME_DIR") == 700:"$account" ]]
if [[ $standalone == 1 && $mode == login ]]; then touch "$XDG_RUNTIME_DIR/login-active"; fi
export LD_LIBRARY_PATH=/opt/omnigo/panel-vault/lib
export PATH=/opt/omnigo/panel-vault/bin:/usr/bin:/bin
show_viewer(){
if [[ $standalone == 1 ]]; then
 viewer_code="$XDG_RUNTIME_DIR/viewer-code"
 openssl rand -base64 6 >"$viewer_code"
fi
websockify --web=/usr/share/novnc "127.0.0.1:$viewer_port" "127.0.0.1:$vnc_port" >/dev/null 2>&1 &
ws=$!
sleep 1
kill -0 "$ws"
keyboard=/opt/omnigo/panel-vault/keyboard
keyboard_path="$keyboard/%N"
modifiers=(-nomodtweak)
if [[ $standalone == 1 ]]; then
 setxkbmap -model pc105 -layout tr -variant basic -option ''
 keyboard_path="$keyboard/%N-turkish:$keyboard/%N"
 modifiers=(-modtweak -xkb)
fi
XFILESEARCHPATH="$keyboard_path" "$keyboard/xvkbd" -secure -no-keypad -no-functionkey -geometry 880x180+220+682 >/dev/null 2>&1 &
x11vnc -localhost -no6 -rfbport "$vnc_port" -passwdfile "$viewer_code" -afteraccept 'touch "$XDG_RUNTIME_DIR/viewer-connected"' -input KMB -clear_mods -clear_keys "${modifiers[@]}" -add_keysyms -once -timeout 120 -noshared -dontdisconnect -nosel -noxdamage -quiet >/dev/null 2>&1
 [[ -f $XDG_RUNTIME_DIR/viewer-connected ]]
}
if [[ $mode == viewer ]]; then
 [[ $provider == cicek ]]
 { read -r DISPLAY; read -r XAUTHORITY; } < "$XDG_RUNTIME_DIR/reader-display"
 [[ $DISPLAY =~ ^:[0-9]+$ && $XAUTHORITY =~ ^/tmp/xvfb-run\.[a-zA-Z0-9]+/Xauthority$ ]]
 export DISPLAY XAUTHORITY
 [[ -O $XAUTHORITY && -f $XAUTHORITY && ! -L $XAUTHORITY ]]
 rm -f "$XDG_RUNTIME_DIR/viewer-connected"
 setxkbmap -layout tr -variant '' -option ''
 show_viewer
 exit 0
fi
export DBUS_SESSION_BUS_ADDRESS=unix:path=$XDG_RUNTIME_DIR/bus
export GNOME_KEYRING_CONTROL=$XDG_RUNTIME_DIR/keyring
dbus-daemon --session --address="$DBUS_SESSION_BUS_ADDRESS" --fork --nopidfile
gnome-keyring-daemon --unlock --components=secrets <"$CREDENTIALS_DIRECTORY/vault" >/dev/null
if [[ $standalone == 1 && $mode == read ]]; then
 export OMNIGO_WORKER_CREDENTIALS="$CREDENTIALS_DIRECTORY" OMNIGO_PAYOUT_PROVIDER="$provider"
fi
unset CREDENTIALS_DIRECTORY
gnome-keyring-daemon --start --components=secrets >/dev/null
collection(){
 gdbus call --session --dest org.freedesktop.secrets --object-path /org/freedesktop/secrets/aliases/default --method org.freedesktop.DBus.Properties.Get org.freedesktop.Secret.Collection "$1"
}
[[ $(collection Locked) == '(<false>,)' ]]
cd /opt/omnigo/fiesta-ptt
profile="$HOME/secure-profile"
if [[ $standalone == 1 && $mode == read ]]; then
 [[ -d $profile/Default && ! -L $profile ]]
 export OMNIGO_VAULT=1
 exec /opt/omnigo/node24/bin/node /opt/omnigo/vizyona-payout/vizyona-worker.mjs
fi
start_worker(){
 if [[ $provider == cicek ]]; then
  printf '%s\n' "$DISPLAY" "$XAUTHORITY" >"$XDG_RUNTIME_DIR/reader-display"
 fi
 export OMNIGO_VAULT=1
 exec /opt/omnigo/node24/bin/node "$worker.mjs"
}
if [[ $mode == session && ( $provider != cicek || -d $profile/Default ) ]]; then start_worker; fi
[[ $mode == login || $mode == probe || $mode == session ]]
[[ ! -L $profile ]]
mkdir -p -m700 "$profile"
[[ $(stat -c '%a:%U' "$profile") == 700:"$account" ]]
# Start offline. A new vault must have a native Chrome key before a seller page is accessible.
chrome=(/usr/bin/google-chrome-stable --user-data-dir="$profile" --no-first-run --no-default-browser-check --password-store=gnome-libsecret --disable-sync --disable-background-mode --lang=tr --window-position=0,0 --window-size=1320,870)
"${chrome[@]}" about:blank >/dev/null 2>&1 &
browser=$!
for i in {1..25}; do
 kill -0 "$browser"
 if [[ $(collection Items) == *'/org/freedesktop/secrets/collection/'* ]]; then break; fi
 sleep 0.4
done
[[ $(collection Locked) == '(<false>,)' && $(collection Items) == *'/org/freedesktop/secrets/collection/'* ]]
[[ -d $profile/Default && ! -L $profile/Default ]]
chmod 700 "$profile/Default"
# Close the offline probe before starting the interactive process. A second
# foreground Chrome launch may not return until the seller window closes.
kill -TERM "$browser"
wait "$browser" || true
if [[ $mode == probe ]]; then exit 0; fi
if [[ $mode == session ]]; then start_worker; fi
# Keep the keyboard outside the login form. No clipboard or key logging.
setxkbmap -layout tr -variant '' -option ''
"${chrome[@]}" --window-size=1320,676 "$url" >/dev/null 2>&1 &
browser=$!
kill -0 "$browser"
show_viewer
kill -TERM "$browser" 2>/dev/null || true
wait "$browser" || true
[[ -f $XDG_RUNTIME_DIR/viewer-connected ]]
